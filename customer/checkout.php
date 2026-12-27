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
$selectedMethod = ($cfSandboxConfigured && ($cfEsCached['status'] ?? '') === 'ACTIVE' && !$cfInactiveVendors)
    ? 'cashfree_sandbox'
    : (BOOKNEST_PAYMENT_MODE === 'demo' ? 'demo_upi' : 'upi');
$enteredUtr = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    foreach ($shipping as $k => $_) {
        $shipping[$k] = trim((string)($_POST[$k] ?? ''));
    }

    $selectedMethod = trim((string)($_POST['payment_method'] ?? 'cashfree_sandbox'));
    $isCashfreeSandbox = ($selectedMethod === 'cashfree_sandbox');
    $isDemoMode = ($selectedMethod === 'demo_upi');
    $isCod = ($selectedMethod === 'cod');
    $enteredUtr = ($isCod || $isDemoMode || $isCashfreeSandbox) ? '' : normalize_utr((string)($_POST['utr_number'] ?? ''));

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
    } elseif ($isDemoMode) {
        if (BOOKNEST_PAYMENT_MODE !== 'demo') {
            $errors[] = 'Demo Payment Mode is currently disabled.';
        }
        if (!$errors) {
            try {
                $demoRes = demo_create_order_and_session($pdo, $user, $shipping, 'demo_upi');
                redirect(url('customer/demo_payment.php?session=' . urlencode($demoRes['session_token'])));
            } catch (Throwable $e) {
                $errors[] = $e->getMessage();
            }
        }
    } elseif ($isCod) {
        if (!$hasPhysical || $hasEbook) {
            $errors[] = 'Cash on Delivery is available only for Physical Book-only orders. Please pay online with UTR & screenshot for eBooks.';
        }
    } else {
        // 1. Validate UTR format according to payment method (compulsory for online payments)
        $utrCheck = validate_utr_by_method($enteredUtr, $selectedMethod);
        if (!$utrCheck['ok']) {
            $errors[] = $utrCheck['error'];
        }

        // 2. Validate payment screenshot upload (compulsory for online payments)
        $scResult = validate_and_analyze_screenshot($_FILES['payment_screenshot'] ?? []);
        if (!$scResult['ok']) {
            $errors[] = $scResult['error'];
        }

        // 3. Check duplicate UTR across ALL existing orders and authors
        if (!$errors) {
            $dupUtr = $pdo->prepare("SELECT id, order_id FROM payments WHERE utr_number = ? LIMIT 1");
            $dupUtr->execute([$enteredUtr]);
            $existingUtr = $dupUtr->fetch();
            if ($existingUtr) {
                log_payment_audit(
                    $pdo,
                    (int)$existingUtr['id'],
                    (int)$existingUtr['order_id'],
                    (int)$user['id'],
                    'customer',
                    'duplicate_utr_blocked',
                    'Blocked duplicate UTR submission: ' . $enteredUtr . ' by customer #' . $user['id']
                );
                $errors[] = 'Duplicate UTR detected: Transaction reference "' . $enteredUtr . '" has already been submitted for another order.';
            }
        }

        // 4. Check exact reused screenshot via SHA-256 hash
        if (!$errors) {
            $dupSha = $pdo->prepare("SELECT id, order_id FROM payments WHERE screenshot_sha256 = ? LIMIT 1");
            $dupSha->execute([$scResult['sha256']]);
            $existingSha = $dupSha->fetch();
            if ($existingSha) {
                log_payment_audit(
                    $pdo,
                    (int)$existingSha['id'],
                    (int)$existingSha['order_id'],
                    (int)$user['id'],
                    'customer',
                    'reused_screenshot_blocked',
                    'Blocked exact duplicate payment screenshot (SHA-256: ' . $scResult['sha256'] . ') by customer #' . $user['id']
                );
                $errors[] = 'This exact payment screenshot has already been uploaded for another order. Please upload the genuine receipt for this payment.';
            }
        }
    }

    if (!$errors) {
        $savedScreenshotName = null;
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

            // Online Payment Verification Flow (Compulsory SC + UTR)
            $suspicionReasons = $utrCheck['suspicious_reasons'] ?? [];

            // Perceptual dHash comparison against prior screenshots
            if (!empty($scResult['dhash'])) {
                $hashStmt = $pdo->query("SELECT id, screenshot_dhash FROM payments WHERE screenshot_dhash IS NOT NULL AND screenshot_dhash != '0000000000000000'");
                foreach ($hashStmt->fetchAll() as $prev) {
                    $dist = dhash_hamming_distance($scResult['dhash'], $prev['screenshot_dhash']);
                    if ($dist <= 6) {
                        $suspicionReasons[] = 'Visually similar screenshot detected (dHash distance ' . $dist . '/64 matches Payment #' . (int)$prev['id'] . ')';
                        break;
                    }
                }
            }

            // OCR comparison of entered UTR and expected amount
            $ocrText = (string)($scResult['ocr_text'] ?? '');
            $ocrCheck = compare_ocr_with_submission($ocrText, $enteredUtr, $serverTotal);
            if (!empty($ocrCheck['reasons'])) {
                $suspicionReasons = array_merge($suspicionReasons, $ocrCheck['reasons']);
            }

            $isSuspicious = count($suspicionReasons) > 0 ? 1 : 0;
            $verificationStatus = $isSuspicious ? 'flagged' : 'pending_author';

            // Save screenshot to non-public directory
            $savedScreenshotName = save_payment_screenshot_file($_FILES['payment_screenshot']['tmp_name'], $scResult['ext']);

            $orderStmt = $pdo->prepare("
                INSERT INTO orders (
                    order_number, user_id, total_amount, payment_status, order_status,
                    shipping_name, shipping_phone, shipping_address, shipping_city, shipping_state, shipping_pincode
                ) VALUES (?, ?, ?, 'proof_submitted', 'placed', ?, ?, ?, ?, ?, ?)
            ");
            $orderStmt->execute([
                $orderNumber,
                $user['id'],
                $serverTotal,
                $orderHasPhysical ? $shipping['shipping_name'] : $user['name'],
                $orderHasPhysical ? $shipping['shipping_phone'] : ($user['phone'] ?: null),
                $orderHasPhysical ? $shipping['shipping_address'] : null,
                $orderHasPhysical ? $shipping['shipping_city'] : null,
                $orderHasPhysical ? $shipping['shipping_state'] : null,
                $orderHasPhysical ? $shipping['shipping_pincode'] : null,
            ]);
            $orderId = (int)$pdo->lastInsertId();

            $itemInsert = $pdo->prepare("
                INSERT INTO order_items (order_id, book_id, format_type, quantity, unit_price, subtotal, ebook_access, author_approval_status)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stockDecrement = $pdo->prepare("
                UPDATE inventory SET stock_quantity = stock_quantity - ? WHERE book_id = ? AND stock_quantity >= ?
            ");

            foreach ($freshItems as $item) {
                $qty = ($item['format_type'] === 'ebook') ? 1 : (int)$item['quantity'];
                $unitPrice = (float)$item['unit_price'];
                $lineSubtotal = round($unitPrice * $qty, 2);

                // Both eBooks and online Physical Books require Author/Admin payment verification.
                // After approval, eBooks unlock for download and Physical Books proceed to shipping.
                $ebookAccess = 'locked';
                $authorApproval = 'pending_author';

                $itemInsert->execute([
                    $orderId,
                    $item['book_id'],
                    $item['format_type'],
                    $qty,
                    $unitPrice,
                    $lineSubtotal,
                    $ebookAccess,
                    $authorApproval,
                ]);

                if ($item['format_type'] === 'physical') {
                    $stockDecrement->execute([$qty, $item['book_id'], $qty]);
                    if ($stockDecrement->rowCount() === 0) {
                        throw new RuntimeException('Stock update failed for "' . $item['title'] . '".');
                    }
                }
            }

            $payStmt = $pdo->prepare("
                INSERT INTO payments (
                    order_id, author_id, user_id, payment_gateway, gateway_order_id, transaction_id,
                    utr_number, screenshot_path, screenshot_sha256, screenshot_dhash,
                    amount, currency, payment_method,
                    ocr_raw_text, ocr_utr_matched, ocr_amount_matched,
                    is_suspicious, suspicion_reasons, verification_status,
                    submitted_at, status, gateway_response
                ) VALUES (?, ?, ?, 'manual_utr_proof', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), 'submitted', ?)
            ");
            $payStmt->execute([
                $orderId,
                $primaryAuthorId,
                $user['id'],
                $orderNumber,
                $enteredUtr,
                $enteredUtr,
                $savedScreenshotName,
                $scResult['sha256'],
                $scResult['dhash'],
                $serverTotal,
                CURRENCY_CODE,
                $selectedMethod,
                $ocrText !== '' ? $ocrText : null,
                $ocrCheck['utr_matched'] ? 1 : 0,
                $ocrCheck['amount_matched'] ? 1 : 0,
                $isSuspicious,
                $suspicionReasons ? implode('; ', $suspicionReasons) : null,
                $verificationStatus,
                json_encode([
                    'notice' => 'Format-valid UTR and screenshot submitted; bank settlement not verified automatically.',
                    'ocr_utr_matched' => $ocrCheck['utr_matched'],
                    'ocr_amount_matched' => $ocrCheck['amount_matched'],
                ]),
            ]);
            $paymentId = (int)$pdo->lastInsertId();

            log_payment_audit(
                $pdo,
                $paymentId,
                $orderId,
                (int)$user['id'],
                'customer',
                'proof_submitted',
                'UTR ' . $enteredUtr . ' (' . strtoupper($selectedMethod) . ') and screenshot submitted for Order ' . $orderNumber
            );

            if ($isSuspicious) {
                log_payment_audit(
                    $pdo,
                    $paymentId,
                    $orderId,
                    (int)$user['id'],
                    'system',
                    'flagged_suspicious',
                    'Flagged for admin review: ' . implode('; ', $suspicionReasons)
                );
            }

            $pdo->prepare("DELETE FROM cart WHERE user_id = ?")->execute([$user['id']]);
            $pdo->commit();

            $msg = 'Order ' . $orderNumber . ' placed successfully!';
            if ($orderHasEbook) {
                $msg .= ' Your eBook will unlock for download once the Author or Admin verifies your payment.';
            }
            set_flash('success', $msg);
            redirect(url('customer/orders.php'));
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($savedScreenshotName && is_file(UPLOAD_SCREENSHOTS_PATH . '/' . $savedScreenshotName)) {
                @unlink(UPLOAD_SCREENSHOTS_PATH . '/' . $savedScreenshotName);
            }
            if ($e->getCode() === '23000') {
                $errors[] = 'Duplicate UTR or screenshot detected. Please use a unique transaction reference and screenshot.';
            } else {
                $errors[] = 'Could not save order payment proof. Please try again.';
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($savedScreenshotName && is_file(UPLOAD_SCREENSHOTS_PATH . '/' . $savedScreenshotName)) {
                @unlink(UPLOAD_SCREENSHOTS_PATH . '/' . $savedScreenshotName);
            }
            $errors[] = $e->getMessage();
        }
    }
}

$pageTitle = 'Checkout & Payment Proof - ' . APP_NAME;
$activeMenu = 'cart';
require_once __DIR__ . '/../includes/dashboard_sidebar.php';
?>

<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4">
    <div>
        <h1 class="h4 fw-bold mb-0">Checkout &amp; Payment Verification</h1>
        <p class="small text-muted mb-0">Complete payment and submit your compulsory UTR number and payment screenshot.</p>
    </div>
    <a href="<?= e(url('customer/cart.php')) ?>" class="btn btn-outline-primary btn-sm">Back to Cart</a>
</div>

<div class="alert alert-info small mb-4">
    <strong><i class="bi bi-shield-exclamation me-1"></i>Direct Author Payment &amp; Verification Policy:</strong>
    BookNest charges <strong>0% sales commission</strong>. Online payments go directly to the Author's UPI / bank account (never BookNest's subscription account).
    Uploading a payment screenshot and format-valid UTR is compulsory for online orders, and Author/Admin verification unlocks eBooks and approves physical shipments.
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

<form method="POST" action="<?= e(url('customer/checkout.php')) ?>" enctype="multipart/form-data">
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
                    <p class="small text-muted mb-0">No shipping address is required. Scan the Author's UPI QR below, submit your UTR and screenshot, and download your eBook once payment is verified.</p>
                </div>
            <?php endif; ?>

            <div class="bn-form-box">
                <h2 class="h6 fw-semibold mb-3">Payment Method &amp; Verification</h2>

                <div class="mb-3">
                    <label for="paymentMethodSelect" class="form-label small fw-semibold">Payment Method *</label>
                    <select id="paymentMethodSelect" name="payment_method" class="form-select" required>
                        <option value="cashfree_sandbox" <?= $selectedMethod === 'cashfree_sandbox' ? 'selected' : '' ?>>
                            Cashfree Sandbox UPI QR + Easy Split <?= $cfSandboxConfigured ? '' : '(Configure .env Keys)' ?>
                        </option>
                        <?php if (BOOKNEST_PAYMENT_MODE === 'demo'): ?>
                            <option value="demo_upi" <?= $selectedMethod === 'demo_upi' ? 'selected' : '' ?>>Demo UPI Payment (DEMO MODE &mdash; Instant Multi-Author Split)</option>
                        <?php endif; ?>
                        <option value="upi" <?= $selectedMethod === 'upi' ? 'selected' : '' ?>>Manual Author UPI (12-digit numeric UTR / RRN + Screenshot)</option>
                        <option value="imps" <?= $selectedMethod === 'imps' ? 'selected' : '' ?>>IMPS (12-digit RRN or 10-20 char Ref)</option>
                        <option value="neft_rtgs" <?= $selectedMethod === 'neft_rtgs' ? 'selected' : '' ?>>NEFT / RTGS (Bank Code + Ref, e.g. HDFCR5202612081234)</option>
                        <option value="netbanking" <?= $selectedMethod === 'netbanking' ? 'selected' : '' ?>>NetBanking (8-30 char Reference ID)</option>
                        <?php if ($hasPhysical && !$hasEbook): ?>
                            <option value="cod" <?= $selectedMethod === 'cod' ? 'selected' : '' ?>>Cash on Delivery (Physical Books Only)</option>
                        <?php elseif ($hasPhysical && $hasEbook): ?>
                            <option value="cod" disabled>Cash on Delivery (Unavailable when cart includes eBooks)</option>
                        <?php endif; ?>
                    </select>
                    <div id="paymentMethodRefGuide" class="mt-2 p-2 rounded bg-subtle-blue border small">
                        <div class="fw-semibold mb-1">Accepted Payment &amp; Reference Formats:</div>
                        <ul class="mb-0 ps-3 text-muted">
                            <li><strong>UPI:</strong> 12 digits only (e.g., <code>412345678901</code>)</li>
                            <li><strong>IMPS:</strong> 12-digit RRN or 10–20 alphanumeric chars (e.g., <code>IMPS4123998811</code>)</li>
                            <li><strong>NEFT / RTGS:</strong> 4-letter bank code + reference, 12–22 chars (e.g., <code>HDFCR5202612081234</code>)</li>
                            <li><strong>NetBanking:</strong> 8–30 character bank transaction / reference ID (e.g., <code>NB20261208884120</code>, <code>HDFC-NB-991024</code>)</li>
                            <?php if ($hasPhysical && !$hasEbook): ?>
                                <li><strong>Cash on Delivery (COD):</strong> Pay cash on delivery for Physical Books (online UTR &amp; screenshot not required; online physical orders go to Author verification).</li>
                            <?php endif; ?>
                        </ul>
                    </div>
                </div>

                <div id="cashfreeSandboxNoticeBox" class="alert alert-info small <?= $selectedMethod === 'cashfree_sandbox' ? '' : 'd-none' ?> mb-0">
                    <div class="d-flex align-items-center gap-2 mb-1">
                        <span class="badge bg-info">CASHFREE SANDBOX + EASY SPLIT</span>
                        <strong>One Cart &rarr; One Order &rarr; One QR &rarr; <?= count($authorPayees) ?> Author(s)</strong>
                    </div>
                    <?php if (!$cfSandboxConfigured): ?>
                        <div class="text-danger fw-semibold">Sandbox credentials are not configured yet in <code>.env</code> (Admin must add <code>CASHFREE_APP_ID</code> &amp; <code>CASHFREE_SECRET_KEY</code>).</div>
                    <?php elseif (($cfEsCached['status'] ?? '') !== 'ACTIVE'): ?>
                        <div class="text-danger fw-semibold">Easy Split Sandbox status is <code><?= e($cfEsCached['status'] ?? 'NOT_CHECKED') ?></code>. Admin must activate Easy Split before split checkout.</div>
                    <?php elseif ($cfInactiveVendors): ?>
                        <div class="text-danger fw-semibold">
                            Cashfree split checkout requires every cart author to be <code>ACTIVE</code> in Cashfree Sandbox:
                            <?php foreach ($cfInactiveVendors as $iv): ?>
                                <div>&bull; <?= e($iv['author_name']) ?> (<code><?= e($iv['cashfree_vendor_id']) ?></code>): <code><?= e($iv['onboarding_status']) ?></code></div>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        Creates one Cashfree Sandbox order with Easy Split <code>order_splits</code> across <?= count($authorPayees) ?> <?= count($authorPayees) === 1 ? 'author' : 'authors' ?> (<?= CASHFREE_DELIVERY_CHARGE > 0 && $hasPhysical ? 'incl. ' . format_price(CASHFREE_DELIVERY_CHARGE) . ' delivery fee' : '0% BookNest commission' ?>) and generates one UPI QR checkout session.
                    <?php endif; ?>
                </div>

                <div id="demoPaymentNoticeBox" class="alert alert-info small <?= $selectedMethod === 'demo_upi' ? '' : 'd-none' ?> mb-0">
                    <div class="d-flex align-items-center gap-2 mb-1">
                        <span class="badge bg-info">DEMO PAYMENT MODE</span>
                        <strong>Simulated Checkout (No Real Money Transferred)</strong>
                    </div>
                    Click below to create one unified order (<strong><?= e(format_price($totalAmount)) ?></strong>) across <?= count($authorPayees) ?> <?= count($authorPayees) === 1 ? 'author' : 'authors' ?> and open the Demo UPI Simulator screen. eBooks unlock immediately after simulated success.
                </div>

                <div id="codNoticeBox" class="alert alert-info small d-none mb-0">
                    <strong><i class="bi bi-cash-coin me-1"></i>Cash on Delivery Selected:</strong>
                    You will pay <strong><?= e(format_price($totalAmount)) ?></strong> in cash when your physical book is delivered. No online UTR or screenshot is required.
                </div>

                <div id="onlinePaymentProofFields">
                    <div class="p-3 rounded bg-subtle-blue border small mb-3">
                        <div class="fw-semibold mb-2">Pay Directly to the Author (0% BookNest Commission)</div>
                        <div class="row g-3">
                            <?php foreach ($authorPayees as $ap): ?>
                                <div class="col-md-<?= count($authorPayees) > 1 ? '6' : '12' ?>">
                                    <div class="p-2 bg-white border rounded">
                                        <div class="fw-semibold"><?= e($ap['author_name']) ?></div>
                                        <div><strong>Amount Due:</strong> <span class="fw-bold text-navy"><?= e(format_price($ap['amount'])) ?></span></div>
                                        <div><strong>Author UPI ID:</strong> <code><?= e($ap['upi_id'] ?: 'Contact Author / Use Bank A/C') ?></code></div>
                                        <?php if (!empty($ap['bank_details'])): ?>
                                            <div class="text-muted"><strong>Bank:</strong> <?= e($ap['bank_details']) ?></div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        <div class="text-muted mt-2">
                            Send <strong><?= e(format_price($totalAmount)) ?></strong> using the Author's UPI ID or bank account details above, then enter the exact UTR and upload your payment screenshot below.
                        </div>
                    </div>

                    <div class="mb-3">
                        <label for="utrNumberInput" class="form-label small fw-semibold">UTR / Transaction Reference Number *</label>
                        <input type="text" id="utrNumberInput" name="utr_number" class="form-control"
                               placeholder="e.g., 412345678901" value="<?= e($enteredUtr) ?>" required>
                        <div id="utrFormatHint" class="form-text">Enter the 12-digit UPI UTR / RRN. Duplicate UTRs are blocked across all orders and authors.</div>
                    </div>

                    <div class="mb-0">
                        <label for="paymentScreenshotInput" class="form-label small fw-semibold">Payment Screenshot (JPG, PNG, WEBP — max 5 MB) *</label>
                        <input type="file" id="paymentScreenshotInput" name="payment_screenshot" class="form-control"
                               accept=".jpg,.jpeg,.png,.webp" required>
                        <div class="form-text">Screenshot is validated for image integrity, checked against duplicate hashes, and compared with OCR against your UTR and amount.</div>
                    </div>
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

                <button type="submit" id="checkoutSubmitBtn" class="btn btn-primary w-100 py-2">
                    <i class="bi bi-shield-check me-2"></i>Proceed to Checkout
                </button>
            </div>
        </div>
    </div>
</form>

<?php require_once __DIR__ . '/../includes/dashboard_footer.php'; ?>
