<?php
require_once __DIR__ . '/../includes/init.php';

$user = require_role('customer');
$pdo = get_db();

$merchantOrderId = trim((string)($_GET['order_id'] ?? $_POST['merchant_order_id'] ?? ''));
if ($merchantOrderId === '') {
    set_flash('warning', 'Missing Cashfree order reference.');
    redirect(url('customer/orders.php'));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = trim((string)($_POST['action'] ?? ''));

    try {
        if ($action === 'verify_payment') {
            $res = cashfree_sandbox_verify_order_payment($pdo, $merchantOrderId, (int)$user['id']);
            $flashType = $res['status'] === 'PAID' ? 'success' : ($res['status'] === 'FAILED' ? 'danger' : 'info');
            set_flash($flashType, $res['message']);
        }
    } catch (Throwable $e) {
        set_flash('danger', $e->getMessage());
    }

    redirect(url('customer/cashfree_pay.php?order_id=' . urlencode($merchantOrderId)));
}

$ordStmt = $pdo->prepare("
    SELECT co.*, o.id AS bn_order_id, o.order_number, o.total_amount, o.payment_status AS bn_payment_status,
           o.order_status AS bn_order_status, o.created_at AS order_created_at
    FROM cashfree_orders co
    INNER JOIN orders o ON o.id = co.order_id
    WHERE co.merchant_order_id = ? AND o.user_id = ? AND co.environment = 'sandbox'
    LIMIT 1
");
$ordStmt->execute([$merchantOrderId, $user['id']]);
$cfOrder = $ordStmt->fetch();

if (!$cfOrder) {
    set_flash('danger', 'Cashfree Sandbox order not found.');
    redirect(url('customer/orders.php'));
}

// Auto-verify with Cashfree backend whenever returning from Cashfree Modal / return_url while order is still pending
if (in_array($cfOrder['bn_payment_status'], ['pending', 'initiated'], true)) {
    try {
        cashfree_sandbox_verify_order_payment($pdo, $merchantOrderId, (int)$user['id']);
        $ordStmt->execute([$merchantOrderId, $user['id']]);
        $cfOrder = $ordStmt->fetch();
    } catch (Throwable $e) {
        // Leave pending silently so customer can still complete payment or click Refresh Status
    }
}

$itemsStmt = $pdo->prepare("
    SELECT oi.*, b.title, b.ebook_file, a.pen_name AS author_name
    FROM order_items oi
    INNER JOIN books b ON b.id = oi.book_id
    INNER JOIN authors a ON a.id = b.author_id
    WHERE oi.order_id = ?
    ORDER BY oi.id ASC
");
$itemsStmt->execute([$cfOrder['bn_order_id']]);
$items = $itemsStmt->fetchAll();

$allocStmt = $pdo->prepare("
    SELECT va.*, a.pen_name AS author_name, b.title AS book_title
    FROM cashfree_vendor_allocations va
    INNER JOIN authors a ON a.id = va.author_id
    INNER JOIN order_items oi ON oi.id = va.order_item_id
    INNER JOIN books b ON b.id = oi.book_id
    WHERE va.order_id = ?
    ORDER BY va.id ASC
");
$allocStmt->execute([$cfOrder['bn_order_id']]);
$allocations = $allocStmt->fetchAll();

$txStmt = $pdo->prepare("SELECT * FROM cashfree_payment_transactions WHERE order_id = ? ORDER BY id DESC LIMIT 1");
$txStmt->execute([$cfOrder['bn_order_id']]);
$latestTx = $txStmt->fetch();

$qrSrc = '';
if (!empty($cfOrder['qr_code_base64'])) {
    $rawQr = trim((string)$cfOrder['qr_code_base64']);
    $qrSrc = (strpos($rawQr, 'data:image') === 0) ? $rawQr : ('data:image/png;base64,' . $rawQr);
}

$pageTitle = 'Complete Payment - ' . APP_NAME;
$activeMenu = 'orders';
require_once __DIR__ . '/../includes/dashboard_sidebar.php';
?>

<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4">
    <div>
        <div class="d-flex align-items-center gap-2 mb-1">
            <span class="badge bg-success"><?= !empty($cfOrder['easy_split_applied']) ? 'EASY SPLIT' : (count($allocations) > 1 ? 'MULTI-AUTHOR ALLOCATION' : 'DIRECT TO AUTHOR') ?></span>
            <span class="small text-muted">Order #<?= e($cfOrder['merchant_order_id']) ?></span>
        </div>
        <h1 class="h4 fw-bold mb-0">Complete Payment</h1>
    </div>
    <a href="<?= e(url('customer/orders.php')) ?>" class="btn btn-outline-secondary btn-sm">My Orders</a>
</div>

<?php if ($cfOrder['bn_payment_status'] === 'paid'): ?>
    <div class="bn-form-box mb-4">
        <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 pb-3 border-bottom mb-3">
            <div>
                <span class="badge bg-success me-1">PAID (SANDBOX)</span>
                <span class="badge bg-info"><?= !empty($cfOrder['easy_split_applied']) ? 'CASHFREE EASY SPLIT' : '0% BOOKNEST COMMISSION' ?></span>
                <h2 class="h5 fw-bold mt-2 mb-1 text-success">Cashfree Sandbox Payment Verified! Your books are unlocked.</h2>
                <div class="small text-muted">
                    CF Order ID: <code><?= e($cfOrder['cf_order_id'] ?: '-') ?></code> &bull;
                    CF Payment ID: <code><?= e($cfOrder['cf_payment_id'] ?: ($latestTx['cf_payment_id'] ?? '-')) ?></code>
                    <?php if (!empty($latestTx['bank_reference'])): ?>
                        &bull; Bank Ref: <code><?= e($latestTx['bank_reference']) ?></code>
                    <?php endif; ?>
                </div>
            </div>
            <div class="d-flex gap-2">
                <a href="<?= e(url('customer/ebooks.php')) ?>" class="btn btn-success btn-sm">Open My eBooks</a>
                <a href="<?= e(url('customer/orders.php')) ?>" class="btn btn-outline-primary btn-sm">My Orders</a>
            </div>
        </div>

        <h3 class="h6 fw-semibold mb-2">Purchased Books &amp; eBook Access</h3>
        <div class="table-responsive mb-4">
            <table class="table table-sm align-middle">
                <thead>
                    <tr>
                        <th>Book</th>
                        <th>Author</th>
                        <th>Format</th>
                        <th>Subtotal</th>
                        <th>Access / Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($items as $it): ?>
                        <tr>
                            <td class="fw-semibold"><?= e($it['title']) ?></td>
                            <td class="small"><?= e($it['author_name']) ?></td>
                            <td><span class="bn-format-pill"><?= e(format_badge_label($it['format_type'])) ?></span></td>
                            <td class="fw-semibold"><?= e(format_price($it['subtotal'])) ?></td>
                            <td>
                                <?php if ($it['format_type'] === 'ebook' && $it['ebook_access'] === 'unlocked' && !empty($it['ebook_file'])): ?>
                                    <a href="<?= e(url('download_ebook.php?book_id=' . (int)$it['book_id'] . '&order_id=' . (int)$cfOrder['bn_order_id'])) ?>" class="btn btn-success btn-sm">
                                        <i class="bi bi-download me-1"></i>Download PDF
                                    </a>
                                <?php elseif ($it['format_type'] === 'ebook'): ?>
                                    <span class="badge bg-success">Unlocked</span>
                                <?php else: ?>
                                    <span class="badge bg-info"><?= $cfOrder['bn_order_status'] === 'shipped' ? 'Order Shipped' : ($cfOrder['bn_order_status'] === 'delivered' ? 'Order Delivered' : 'Order Placed') ?></span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <h3 class="h6 fw-semibold mb-2">Cashfree Easy Split Vendor Allocations (0% Commission Default)</h3>
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
                <thead>
                    <tr>
                        <th>Vendor ID</th>
                        <th>Author</th>
                        <th>Book</th>
                        <th>Allocated</th>
                        <th>Settlement Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($allocations as $al): ?>
                        <tr>
                            <td><code><?= e($al['cashfree_vendor_id']) ?></code></td>
                            <td class="fw-semibold"><?= e($al['author_name']) ?></td>
                            <td class="small"><?= e($al['book_title']) ?></td>
                            <td class="fw-bold text-success"><?= e(format_price($al['allocated_amount'])) ?></td>
                            <td><span class="badge bg-<?= e(status_badge_class($al['settlement_status'])) ?>"><?= e(ucfirst($al['settlement_status'])) ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

<?php elseif ($cfOrder['bn_payment_status'] === 'failed' || $cfOrder['bn_payment_status'] === 'refunded'): ?>
    <div class="bn-form-box mb-4">
        <span class="badge bg-danger mb-2"><?= e(strtoupper($cfOrder['bn_payment_status'])) ?> (SANDBOX)</span>
        <h2 class="h5 fw-bold mb-1">Cashfree Sandbox Order <?= e(ucfirst($cfOrder['bn_payment_status'])) ?></h2>
        <p class="small text-muted mb-3">
            CF Order ID: <code><?= e($cfOrder['cf_order_id'] ?: '-') ?></code> &bull;
            No eBooks are unlocked and physical stock was restored if payment failed.
        </p>
        <a href="<?= e(url('books.php')) ?>" class="btn btn-primary btn-sm">Browse Books</a>
    </div>

<?php else: ?>
    <div class="row g-4">
        <div class="col-lg-6">
            <div class="bn-form-box text-center">
                <span class="badge bg-info mb-2">CASHFREE SANDBOX CHECKOUT</span>
                <h2 class="h4 fw-bold mb-1">Pay <?= e(format_price($cfOrder['order_amount'])) ?></h2>
                <p class="small text-muted mb-3">
                    Order Ref: <code><?= e($cfOrder['cf_order_id'] ?: $cfOrder['merchant_order_id']) ?></code>
                </p>

                <?php if ($qrSrc !== ''): ?>
                    <div class="p-3 rounded border bg-subtle-blue d-inline-block mb-3">
                        <img src="<?= e($qrSrc) ?>" alt="Cashfree UPI QR" style="width: 195px; height: 195px; background: #fff; border-radius: 8px; padding: 6px;">
                        <div class="small text-muted mt-2">Scan with any UPI App or click Pay below</div>
                    </div>
                <?php endif; ?>

                <div class="d-grid gap-2">
                    <?php if (!empty($cfOrder['payment_session_id'])): ?>
                        <button type="button" id="cfSandboxDropBtn" class="btn btn-primary py-2 fw-semibold">
                            <i class="bi bi-lock-fill me-2"></i>Pay <?= e(format_price($cfOrder['order_amount'])) ?>
                        </button>
                    <?php endif; ?>

                    <form method="POST" action="<?= e(url('customer/cashfree_pay.php')) ?>" class="d-grid mt-1">
                        <?= csrf_field() ?>
                        <input type="hidden" name="merchant_order_id" value="<?= e($cfOrder['merchant_order_id']) ?>">
                        <input type="hidden" name="action" value="verify_payment">
                        <button type="submit" class="btn btn-outline-secondary btn-sm">
                            <i class="bi bi-arrow-clockwise me-1"></i>Refresh Payment Status
                        </button>
                    </form>
                </div>
            </div>
        </div>

        <div class="col-lg-6">
            <div class="bn-form-box mb-4">
                <h2 class="h6 fw-semibold mb-3">Combined Order Summary</h2>
                <?php foreach ($items as $it): ?>
                    <div class="d-flex justify-content-between align-items-start small mb-2 pb-2 border-bottom">
                        <div>
                            <div class="fw-semibold"><?= e($it['title']) ?></div>
                            <div class="text-muted">by <?= e($it['author_name']) ?> &bull; <?= e(format_badge_label($it['format_type'])) ?> &times; <?= (int)$it['quantity'] ?></div>
                        </div>
                        <span class="fw-semibold"><?= e(format_price($it['subtotal'])) ?></span>
                    </div>
                <?php endforeach; ?>
                <?php if ((float)$cfOrder['delivery_charge'] > 0): ?>
                    <div class="d-flex justify-content-between small mb-2">
                        <span class="text-muted">Delivery Charge</span>
                        <span><?= e(format_price($cfOrder['delivery_charge'])) ?></span>
                    </div>
                <?php endif; ?>
                <div class="d-flex justify-content-between fw-bold fs-5 mt-3">
                    <span>Total Order Amount</span>
                    <span><?= e(format_price($cfOrder['order_amount'])) ?></span>
                </div>
            </div>

            <div class="bn-form-box">
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <h2 class="h6 fw-semibold mb-0"><?= !empty($cfOrder['easy_split_applied']) ? 'Easy Split Vendor Allocations' : (count($allocations) > 1 ? 'Author Payment Allocations (0% Commission)' : 'Direct Author Payment Allocation (Single Author)') ?></h2>
                    <span class="badge bg-success">0% BookNest Commission</span>
                </div>
                <?php foreach ($allocations as $al): ?>
                    <div class="d-flex justify-content-between align-items-center small py-2 border-bottom">
                        <div>
                            <div class="fw-semibold"><?= e($al['author_name']) ?> <code><?= e($al['cashfree_vendor_id']) ?></code></div>
                            <div class="text-muted"><?= e($al['book_title']) ?></div>
                        </div>
                        <span class="fw-bold text-navy"><?= e(format_price($al['allocated_amount'])) ?></span>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>

    <?php if (!empty($cfOrder['payment_session_id'])): ?>
        <script src="https://sdk.cashfree.com/js/v3/cashfree.js"></script>
        <script>
            document.addEventListener('DOMContentLoaded', function () {
                var btn = document.getElementById('cfSandboxDropBtn');
                if (btn && typeof Cashfree === 'function') {
                    var cashfree = Cashfree({ mode: "sandbox" });
                    btn.addEventListener('click', function () {
                        cashfree.checkout({
                            paymentSessionId: <?= json_encode($cfOrder['payment_session_id']) ?>,
                            redirectTarget: "_modal"
                        }).then(function () {
                            window.location.reload();
                        });
                    });
                }
            });
        </script>
    <?php endif; ?>
<?php endif; ?>

<?php require_once __DIR__ . '/../includes/dashboard_footer.php'; ?>
