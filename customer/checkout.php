<?php
require_once __DIR__ . '/../includes/init.php';

$user = require_role('customer');
$pdo = get_db();

function fetch_checkout_items(PDO $pdo, int $userId): array
{
    $stmt = $pdo->prepare("
        SELECT c.id AS cart_id, c.book_id, c.format_type, c.quantity,
               b.title, b.author_id, b.status AS book_status,
               a.pen_name AS author_name, a.upi_id AS author_upi_id, a.upi_qr_image AS author_upi_qr, a.bank_details AS author_bank_details,
               bf.is_available,
               bp.price AS unit_price,
               COALESCE(inv.stock_quantity, 0) AS stock_quantity
        FROM cart c
        INNER JOIN books b ON b.id = c.book_id
        INNER JOIN authors a ON a.id = b.author_id
        LEFT JOIN book_formats bf ON bf.book_id = c.book_id AND bf.format_type = c.format_type
        LEFT JOIN book_prices bp ON bp.book_id = c.book_id AND bp.format_type = c.format_type
        LEFT JOIN inventory inv ON inv.book_id = c.book_id
        WHERE c.user_id = ?
    ");
    $stmt->execute([$userId]);
    return $stmt->fetchAll();
}

$items = fetch_checkout_items($pdo, (int)$user['id']);
if (!$items) {
    set_flash('warning', 'Your cart is empty.');
    redirect(url('customer/cart.php'));
}

$hasPhysical = false;
$hasEbook = false;
$totalAmount = 0.0;
$authorPayees = [];
foreach ($items as $item) {
    if ($item['format_type'] === 'physical') {
        $hasPhysical = true;
    } else {
        $hasEbook = true;
    }
    $lineAmt = (float)$item['unit_price'] * (int)$item['quantity'];
    $totalAmount += $lineAmt;

    $aid = (int)$item['author_id'];
    if (!isset($authorPayees[$aid])) {
        $authorPayees[$aid] = [
            'author_name'  => $item['author_name'],
            'upi_id'       => $item['author_upi_id'],
            'upi_qr_image' => $item['author_upi_qr'],
            'bank_details' => $item['author_bank_details'],
            'amount'       => 0.0,
        ];
    }
    $authorPayees[$aid]['amount'] += $lineAmt;
}

$errors = [];
$shipping = [
    'shipping_name'    => $user['name'] ?? '',
    'shipping_phone'   => $user['phone'] ?? '',
    'shipping_address' => $user['address'] ?? '',
    'shipping_city'    => $user['city'] ?? '',
    'shipping_state'   => $user['state'] ?? '',
    'shipping_pincode' => $user['pincode'] ?? '',
];
$cfSandboxConfigured = cashfree_sandbox_is_configured();
$cfEsCached = cashfree_sandbox_get_cached_easy_split_status($pdo);
$cfInactiveVendors = [];
foreach ($authorPayees as $aid => $apInfo) {
    $vRow = cashfree_sandbox_ensure_vendor_row($pdo, (int)$aid);
    if (($vRow['onboarding_status'] ?? 'PENDING') !== 'ACTIVE') {
        $cfInactiveVendors[] = [
            'author_name'       => $apInfo['author_name'],
            'cashfree_vendor_id'=> $vRow['cashfree_vendor_id'],
            'onboarding_status' => $vRow['onboarding_status'] ?? 'PENDING',
        ];
    }
}
$selectedMethod = 'cashfree_sandbox';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    foreach ($shipping as $k => $_) {
        $shipping[$k] = trim((string)($_POST[$k] ?? ''));
    }

    $selectedMethod = trim((string)($_POST['payment_method'] ?? 'cashfree_sandbox'));
    $isCashfreeSandbox = ($selectedMethod === 'cashfree_sandbox');
    $isCod = ($selectedMethod === 'cod');

    if (!$isCashfreeSandbox && !$isCod) {
        $errors[] = 'Please select Cashfree Payment Gateway or Cash on Delivery.';
    }

    if ($hasPhysical) {
        if ($shipping['shipping_name'] === '' || $shipping['shipping_phone'] === '' || $shipping['shipping_address'] === '' || $shipping['shipping_city'] === '' || $shipping['shipping_state'] === '' || $shipping['shipping_pincode'] === '') {
            $errors[] = 'Please fill in all delivery address fields for physical book shipping.';
        }
    }

    if ($isCashfreeSandbox) {
        if (!$errors) {
            try {
                $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
                $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
                $baseAppUrl = $scheme . '://' . $host . BASE_URL;
                $cfRes = cashfree_sandbox_create_split_order($pdo, $user, $shipping, $baseAppUrl);
                redirect(url('customer/cashfree_pay.php?order_id=' . urlencode($cfRes['merchant_order_id'])));
            } catch (Throwable $e) {
                $errors[] = $e->getMessage();
            }
        }
    } elseif ($isCod) {
        if (!$hasPhysical || $hasEbook) {
            $errors[] = 'Cash on Delivery is available only for Physical Book-only orders. Please pay online using Cashfree Payment Gateway for eBooks.';
        }
    }

    if (!$errors && $isCod) {
        try {
            $pdo->beginTransaction();

            // Re-fetch authoritative cart items inside transaction
            $freshItems = fetch_checkout_items($pdo, (int)$user['id']);
            if (!$freshItems) {
                throw new RuntimeException('Your cart is empty.');
            }

            $serverTotal = 0.0;
            $orderHasPhysical = false;
            $orderHasEbook = false;
            $primaryAuthorId = null;

            foreach ($freshItems as $item) {
                if ($primaryAuthorId === null) {
                    $primaryAuthorId = (int)$item['author_id'];
                }
                if ($item['book_status'] !== 'approved' || (int)$item['is_available'] !== 1) {
                    throw new RuntimeException('"' . $item['title'] . '" is no longer available for purchase.');
                }
                $unitPrice = (float)$item['unit_price'];
                if ($unitPrice <= 0) {
                    throw new RuntimeException('Invalid server price for "' . $item['title'] . '".');
                }
                $qty = ($item['format_type'] === 'ebook') ? 1 : (int)$item['quantity'];
                if ($qty <= 0) {
                    throw new RuntimeException('Invalid quantity for "' . $item['title'] . '".');
                }

                if ($item['format_type'] === 'physical') {
                    $orderHasPhysical = true;
                    $lockStmt = $pdo->prepare("SELECT stock_quantity FROM inventory WHERE book_id = ? FOR UPDATE");
                    $lockStmt->execute([$item['book_id']]);
                    $currentStock = (int)$lockStmt->fetchColumn();
                    if ($currentStock < $qty) {
                        throw new RuntimeException('Insufficient stock for "' . $item['title'] . '". Available: ' . $currentStock);
                    }
                } else {
                    $orderHasEbook = true;
                }

                $serverTotal += $unitPrice * $qty;
            }

            if ($isCod && ($orderHasEbook || !$orderHasPhysical)) {
                throw new RuntimeException('Cash on Delivery is valid for Physical Book-only orders.');
            }

            $orderNumber = 'BN-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(2))) . rand(10, 99);

            if ($isCod) {
                $orderStmt = $pdo->prepare("
                    INSERT INTO orders (
                        order_number, user_id, total_amount, payment_status, order_status,
                        shipping_name, shipping_phone, shipping_address, shipping_city, shipping_state, shipping_pincode
                    ) VALUES (?, ?, ?, 'pending', 'placed', ?, ?, ?, ?, ?, ?)
                ");
                $orderStmt->execute([
                    $orderNumber,
                    $user['id'],
                    $serverTotal,
                    $shipping['shipping_name'],
                    $shipping['shipping_phone'],
                    $shipping['shipping_address'],
                    $shipping['shipping_city'],
                    $shipping['shipping_state'],
                    $shipping['shipping_pincode'],
                ]);
                $orderId = (int)$pdo->lastInsertId();

                $itemInsert = $pdo->prepare("
                    INSERT INTO order_items (order_id, book_id, format_type, quantity, unit_price, subtotal, ebook_access, author_approval_status, author_remarks)
                    VALUES (?, ?, 'physical', ?, ?, ?, 'locked', 'approved', 'Cash on Delivery - Pay on delivery')
                ");
                $stockDecrement = $pdo->prepare("
                    UPDATE inventory SET stock_quantity = stock_quantity - ? WHERE book_id = ? AND stock_quantity >= ?
                ");

                foreach ($freshItems as $item) {
                    $qty = (int)$item['quantity'];
                    $unitPrice = (float)$item['unit_price'];
                    $lineSubtotal = round($unitPrice * $qty, 2);
                    $itemInsert->execute([$orderId, $item['book_id'], $qty, $unitPrice, $lineSubtotal]);
                    $stockDecrement->execute([$qty, $item['book_id'], $qty]);
                    if ($stockDecrement->rowCount() === 0) {
                        throw new RuntimeException('Stock update failed for "' . $item['title'] . '".');
                    }
                }

                $payStmt = $pdo->prepare("
                    INSERT INTO payments (
                        order_id, author_id, user_id, payment_gateway, gateway_order_id, transaction_id,
                        utr_number, screenshot_path, screenshot_sha256, screenshot_dhash,
                        amount, currency, payment_method,
                        ocr_utr_matched, ocr_amount_matched, is_suspicious, verification_status,
                        submitted_at, status, gateway_response
                    ) VALUES (?, ?, ?, 'cash_on_delivery', ?, ?, NULL, NULL, NULL, NULL, ?, ?, 'cod', 0, 0, 0, 'cod_pending', NOW(), 'pending', ?)
                ");
                $payStmt->execute([
                    $orderId,
                    $primaryAuthorId,
                    $user['id'],
                    $orderNumber,
                    'COD-' . $orderNumber,
                    $serverTotal,
                    CURRENCY_CODE,
                    json_encode(['mode' => 'cod', 'note' => 'Cash on Delivery selected for physical books']),
                ]);
                $paymentId = (int)$pdo->lastInsertId();

                log_payment_audit(
                    $pdo,
                    $paymentId,
                    $orderId,
                    (int)$user['id'],
                    'customer',
                    'cod_order_placed',
                    'Cash on Delivery order placed for Order ' . $orderNumber . ' (' . format_price($serverTotal) . ')'
                );
                create_booknest_notification(
                    $pdo,
                    (int)$user['id'],
                    $orderId,
                    null,
                    'order_accepted',
                    'Cash on Delivery Order Accepted',
                    'Your Cash on Delivery order #' . $orderNumber . ' has been accepted and queued with the author for India Post Speed Post dispatch.'
                );

                $pdo->prepare("DELETE FROM cart WHERE user_id = ?")->execute([$user['id']]);
                $pdo->commit();

                set_flash('success', 'Cash on Delivery order ' . $orderNumber . ' placed! Pay ' . format_price($serverTotal) . ' upon delivery.');
                redirect(url('customer/orders.php'));
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $errors[] = $e->getMessage();
        }
    }
}

$pageTitle = 'Checkout - ' . APP_NAME;
$activeMenu = 'cart';
require_once __DIR__ . '/../includes/dashboard_sidebar.php';
?>

<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4">
    <div>
        <h1 class="h4 fw-bold mb-0">Checkout</h1>
        <p class="small text-muted mb-0">Choose Cashfree Payment Gateway or Cash on Delivery (Physical Books Only).</p>
    </div>
    <a href="<?= e(url('customer/cart.php')) ?>" class="btn btn-outline-primary btn-sm">Back to Cart</a>
</div>

<div class="alert alert-info small mb-4">
    <strong><i class="bi bi-shield-check me-1"></i>BookNest 0% Commission Checkout:</strong>
    BookNest charges <strong>0% sales commission</strong>. Online payments go through Cashfree Easy Split, while physical-only book orders can also use Cash on Delivery.
</div>

<?php if ($errors): ?>
    <div class="alert alert-danger small">
        <ul class="mb-0 ps-3">
            <?php foreach ($errors as $err): ?>
                <li><?= e($err) ?></li>
            <?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>

<form method="POST" action="<?= e(url('customer/checkout.php')) ?>">
    <?= csrf_field() ?>
    <div class="row g-4">
        <div class="col-lg-7">
            <?php if ($hasPhysical): ?>
                <div class="bn-form-box mb-4">
                    <h2 class="h6 fw-semibold mb-3">Delivery Address (Required for Physical Books)</h2>
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Recipient Name *</label>
                            <input type="text" name="shipping_name" class="form-control" value="<?= e($shipping['shipping_name']) ?>" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Phone Number *</label>
                            <input type="text" name="shipping_phone" class="form-control" value="<?= e($shipping['shipping_phone']) ?>" required>
                        </div>
                        <div class="col-12">
                            <label class="form-label small fw-semibold">Full Street Address *</label>
                            <input type="text" name="shipping_address" class="form-control" value="<?= e($shipping['shipping_address']) ?>" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-semibold">City *</label>
                            <input type="text" name="shipping_city" class="form-control" value="<?= e($shipping['shipping_city']) ?>" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-semibold">State *</label>
                            <input type="text" name="shipping_state" class="form-control" value="<?= e($shipping['shipping_state']) ?>" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-semibold">Pincode *</label>
                            <input type="text" name="shipping_pincode" class="form-control" value="<?= e($shipping['shipping_pincode']) ?>" required>
                        </div>
                    </div>
                </div>
            <?php else: ?>
                <div class="bn-form-box mb-4">
                    <h2 class="h6 fw-semibold mb-1">Digital Delivery (eBook Only)</h2>
                    <p class="small text-muted mb-0">No shipping address is required. Pay using Cashfree Payment Gateway below to automatically unlock your eBooks.</p>
                </div>
            <?php endif; ?>

            <div class="bn-form-box">
                <h2 class="h6 fw-semibold mb-3">Payment Method</h2>

                <div class="mb-3">
                    <label for="paymentMethodSelect" class="form-label small fw-semibold">Payment Method *</label>
                    <select id="paymentMethodSelect" name="payment_method" class="form-select" required>
                        <option value="cashfree_sandbox" <?= $selectedMethod === 'cashfree_sandbox' ? 'selected' : '' ?>>
                            Cashfree Payment Gateway (UPI QR + Easy Split) <?= $cfSandboxConfigured ? '' : '(Configure .env Keys)' ?>
                        </option>
                        <?php if ($hasPhysical && !$hasEbook): ?>
                            <option value="cod" <?= $selectedMethod === 'cod' ? 'selected' : '' ?>>Cash on Delivery (Physical Books Only)</option>
                        <?php elseif ($hasPhysical && $hasEbook): ?>
                            <option value="cod" disabled>Cash on Delivery (Unavailable when cart includes eBooks)</option>
                        <?php endif; ?>
                    </select>
                </div>

                <div id="cashfreeSandboxNoticeBox" class="alert alert-info small <?= $selectedMethod === 'cashfree_sandbox' ? '' : 'd-none' ?> mb-0">
                    <?php $isSingleCartAuthor = (count($authorPayees) === 1); ?>
                    <div class="d-flex align-items-center gap-2 mb-1">
                        <span class="badge bg-info"><?= $isSingleCartAuthor ? 'CASHFREE DIRECT AUTHOR PAYMENT' : 'CASHFREE SANDBOX + EASY SPLIT' ?></span>
                        <strong>
                            <?php if ($isSingleCartAuthor): ?>
                                <?php $singleAuthor = reset($authorPayees); ?>
                                One Order &rarr; One QR &rarr; Direct to Author <?= e($singleAuthor['author_name']) ?>
                            <?php else: ?>
                                One Cart &rarr; One Order &rarr; One QR &rarr; <?= count($authorPayees) ?> Authors
                            <?php endif; ?>
                        </strong>
                    </div>
                    <?php if (!$cfSandboxConfigured): ?>
                        <div class="text-danger fw-semibold">Sandbox credentials are not configured yet in <code>.env</code> (Admin must add <code>CASHFREE_APP_ID</code> &amp; <code>CASHFREE_SECRET_KEY</code>).</div>
                    <?php elseif ($isSingleCartAuthor): ?>
                        <div>100% of this payment (<?= e(format_price($totalAmount)) ?><?= CASHFREE_DELIVERY_CHARGE > 0 && $hasPhysical ? ' + ' . format_price(CASHFREE_DELIVERY_CHARGE) . ' delivery fee' : '' ?>) directs to <strong><?= e($singleAuthor['author_name']) ?></strong> with <strong>0% BookNest commission</strong> via Cashfree Payment Gateway.</div>
                    <?php elseif (($cfEsCached['status'] ?? '') !== 'ACTIVE'): ?>
                        <div class="text-danger fw-semibold">Easy Split Sandbox status is <code><?= e($cfEsCached['status'] ?? 'NOT_CHECKED') ?></code>. Admin must activate Easy Split before multi-author split checkout.</div>
                    <?php elseif ($cfInactiveVendors): ?>
                        <div class="text-danger fw-semibold">
                            Multi-author split checkout requires every cart author to be <code>ACTIVE</code> in Cashfree Sandbox:
                            <?php foreach ($cfInactiveVendors as $iv): ?>
                                <div>&bull; <?= e($iv['author_name']) ?> (<code><?= e($iv['cashfree_vendor_id']) ?></code>): <code><?= e($iv['onboarding_status']) ?></code></div>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        Creates one Cashfree Sandbox order with Easy Split <code>order_splits</code> across <?= count($authorPayees) ?> authors (<?= CASHFREE_DELIVERY_CHARGE > 0 && $hasPhysical ? 'incl. ' . format_price(CASHFREE_DELIVERY_CHARGE) . ' delivery fee' : '0% BookNest commission' ?>) and generates one UPI QR checkout session.
                    <?php endif; ?>
                </div>

                <div id="codNoticeBox" class="alert alert-info small <?= $selectedMethod === 'cod' ? '' : 'd-none' ?> mb-0">
                    <strong><i class="bi bi-cash-coin me-1"></i>Cash on Delivery Selected:</strong>
                    You will pay <strong><?= e(format_price($totalAmount)) ?></strong> in cash when your physical book is delivered. Your order goes straight to the author for India Post Speed Post dispatch.
                </div>
            </div>
        </div>

        <div class="col-lg-5">
            <div class="bn-form-box">
                <h2 class="h6 fw-semibold mb-3">Order Review</h2>
                <?php foreach ($items as $item): ?>
                    <div class="d-flex justify-content-between align-items-start small mb-2 pb-2 border-bottom">
                        <div>
                            <div class="fw-semibold"><?= e($item['title']) ?></div>
                            <div class="text-muted"><?= e(format_badge_label($item['format_type'])) ?> &times; <?= (int)$item['quantity'] ?></div>
                        </div>
                        <div class="fw-semibold"><?= e(format_price((float)$item['unit_price'] * (int)$item['quantity'])) ?></div>
                    </div>
                <?php endforeach; ?>

                <div class="d-flex justify-content-between fw-bold fs-5 mt-3 mb-3">
                    <span>Total Payable</span>
                    <span><?= e(format_price($totalAmount)) ?></span>
                </div>

                <button type="submit" id="checkoutSubmitBtn" class="btn btn-primary w-100 py-2" data-pay-amount="<?= e(format_price($totalAmount)) ?>">
                    <i class="bi bi-lock-fill me-2"></i>Pay <?= e(format_price($totalAmount)) ?>
                </button>
            </div>
        </div>
    </div>
</form>

<?php require_once __DIR__ . '/../includes/dashboard_footer.php'; ?>
