<?php
require_once __DIR__ . '/../includes/init.php';

$user = require_role('author');
$pdo = get_db();

$author = get_author_by_user($pdo, (int)$user['id']);
if (!$author) {
    set_flash('danger', 'Author profile not found.');
    redirect(url('author/subscription.php'));
}
$authorId = (int)$author['id'];

$merchantOrderId = trim((string)($_GET['order_id'] ?? $_POST['merchant_order_id'] ?? ''));
if ($merchantOrderId === '') {
    set_flash('warning', 'Missing Cashfree subscription order reference.');
    redirect(url('author/subscription.php'));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = trim((string)($_POST['action'] ?? ''));
    try {
        if ($action === 'verify_payment') {
            $res = cashfree_sandbox_verify_subscription_payment($pdo, $merchantOrderId, $authorId);
            $flashType = $res['status'] === 'PAID' ? 'success' : ($res['status'] === 'FAILED' ? 'danger' : 'info');
            set_flash($flashType, $res['message']);
        }
    } catch (Throwable $e) {
        set_flash('danger', $e->getMessage());
    }
    redirect(url('author/subscription_pay.php?order_id=' . urlencode($merchantOrderId)));
}

$stmt = $pdo->prepare("
    SELECT cso.*, sp.name AS plan_name, sp.duration_days,
           s.start_date, s.expiry_date, s.status AS subscription_status
    FROM cashfree_subscription_orders cso
    INNER JOIN subscription_plans sp ON sp.id = cso.plan_id
    LEFT JOIN author_subscriptions s ON s.id = cso.subscription_id
    WHERE cso.merchant_order_id = ? AND cso.author_id = ? AND cso.environment = 'sandbox'
    LIMIT 1
");
$stmt->execute([$merchantOrderId, $authorId]);
$cfSub = $stmt->fetch();

if (!$cfSub) {
    set_flash('danger', 'Cashfree subscription order not found.');
    redirect(url('author/subscription.php'));
}

// Auto-verify with Cashfree backend on return_url / page load while payment is still pending
if ($cfSub['payment_status'] === 'pending') {
    try {
        cashfree_sandbox_verify_subscription_payment($pdo, $merchantOrderId, $authorId);
        $stmt->execute([$merchantOrderId, $authorId]);
        $cfSub = $stmt->fetch();
    } catch (Throwable $e) {
        // Leave pending silently so author can complete modal payment or click Refresh Status
    }
}

$qrSrc = '';
if (!empty($cfSub['qr_code_base64'])) {
    $rawQr = trim((string)$cfSub['qr_code_base64']);
    $qrSrc = (strpos($rawQr, 'data:image') === 0) ? $rawQr : ('data:image/png;base64,' . $rawQr);
}

$pageTitle = 'Complete Subscription Payment - ' . APP_NAME;
$activeMenu = 'subscription';
require_once __DIR__ . '/../includes/dashboard_sidebar.php';
?>

<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4">
    <div>
        <div class="d-flex align-items-center gap-2 mb-1">
            <span class="badge bg-info">CASHFREE SANDBOX MODE</span>
            <span class="small text-muted">Ref #<?= e($cfSub['merchant_order_id']) ?></span>
        </div>
        <h1 class="h4 fw-bold mb-0">Complete Subscription Payment</h1>
    </div>
    <a href="<?= e(url('author/subscription.php')) ?>" class="btn btn-outline-secondary btn-sm">Back to Subscription</a>
</div>

<?php if ($cfSub['payment_status'] === 'paid'): ?>
    <div class="bn-form-box mb-4">
        <span class="badge bg-success mb-2">PAID &amp; ACTIVE</span>
        <h2 class="h5 fw-bold text-success mb-1">Subscription Activated Successfully!</h2>
        <p class="small text-muted mb-3">
            Your <strong><?= e($cfSub['plan_name']) ?></strong> plan is now active until
            <strong><?= !empty($cfSub['expiry_date']) ? e(date('d M Y, H:i', strtotime($cfSub['expiry_date']))) : '-' ?></strong>.
            BookNest charges <strong>0% sales commission</strong> on all your book sales.
        </p>
        <div class="d-flex flex-wrap gap-2">
            <a href="<?= e(url('author/submit_book.php')) ?>" class="btn btn-primary btn-sm">Submit New Book</a>
            <a href="<?= e(url('author/subscription.php')) ?>" class="btn btn-outline-primary btn-sm">View Subscription Details</a>
        </div>
    </div>

<?php elseif ($cfSub['payment_status'] === 'failed'): ?>
    <div class="bn-form-box mb-4">
        <span class="badge bg-danger mb-2">PAYMENT FAILED</span>
        <h2 class="h5 fw-bold mb-1">Subscription Payment Not Completed</h2>
        <p class="small text-muted mb-3">No amount was charged. Please select a plan again to retry payment.</p>
        <a href="<?= e(url('author/subscription.php')) ?>" class="btn btn-primary btn-sm">Choose Plan &amp; Retry</a>
    </div>

<?php else: ?>
    <div class="row g-4">
        <div class="col-lg-6">
            <div class="bn-form-box text-center">
                <span class="badge bg-info mb-2">CASHFREE SANDBOX CHECKOUT</span>
                <h2 class="h4 fw-bold mb-1">Pay <?= e(format_price($cfSub['order_amount'])) ?></h2>
                <p class="small text-muted mb-3">
                    Order Ref: <code><?= e($cfSub['cf_order_id'] ?: $cfSub['merchant_order_id']) ?></code>
                </p>

                <?php if ($qrSrc !== ''): ?>
                    <div class="p-3 rounded border bg-subtle-blue d-inline-block mb-3">
                        <img src="<?= e($qrSrc) ?>" alt="Cashfree Subscription UPI QR" style="width: 195px; height: 195px; background: #fff; border-radius: 8px; padding: 6px;">
                        <div class="small text-muted mt-2">Scan with any UPI App or click Pay below</div>
                    </div>
                <?php endif; ?>

                <div class="d-grid gap-2">
                    <?php if (!empty($cfSub['payment_session_id'])): ?>
                        <button type="button" id="cfSubDropBtn" class="btn btn-primary py-2 fw-semibold">
                            <i class="bi bi-lock-fill me-2"></i>Pay <?= e(format_price($cfSub['order_amount'])) ?>
                        </button>
                    <?php endif; ?>

                    <form method="POST" action="<?= e(url('author/subscription_pay.php')) ?>" class="d-grid mt-1">
                        <?= csrf_field() ?>
                        <input type="hidden" name="merchant_order_id" value="<?= e($cfSub['merchant_order_id']) ?>">
                        <input type="hidden" name="action" value="verify_payment">
                        <button type="submit" class="btn btn-outline-secondary btn-sm">
                            <i class="bi bi-arrow-clockwise me-1"></i>Refresh Payment Status
                        </button>
                    </form>
                </div>
            </div>
        </div>

        <div class="col-lg-6">
            <div class="bn-form-box">
                <h2 class="h6 fw-semibold mb-3">Subscription Plan Summary</h2>
                <div class="d-flex justify-content-between small py-2 border-bottom">
                    <span class="text-muted">Author</span>
                    <span class="fw-semibold"><?= e($author['pen_name']) ?></span>
                </div>
                <div class="d-flex justify-content-between small py-2 border-bottom">
                    <span class="text-muted">Selected Plan</span>
                    <span class="fw-semibold"><?= e($cfSub['plan_name']) ?></span>
                </div>
                <div class="d-flex justify-content-between small py-2 border-bottom">
                    <span class="text-muted">Validity</span>
                    <span class="fw-semibold"><?= (int)$cfSub['duration_days'] ?> days</span>
                </div>
                <div class="d-flex justify-content-between small py-2 border-bottom">
                    <span class="text-muted">Commission on Book Sales</span>
                    <span class="badge bg-success">0% BookNest Commission</span>
                </div>
                <div class="d-flex justify-content-between fw-bold fs-5 mt-3">
                    <span>Total Payable</span>
                    <span><?= e(format_price($cfSub['order_amount'])) ?></span>
                </div>
            </div>
        </div>
    </div>

    <?php if (!empty($cfSub['payment_session_id'])): ?>
        <script src="https://sdk.cashfree.com/js/v3/cashfree.js"></script>
        <script>
            document.addEventListener('DOMContentLoaded', function () {
                var btn = document.getElementById('cfSubDropBtn');
                if (btn && typeof Cashfree === 'function') {
                    var cashfree = Cashfree({ mode: "sandbox" });
                    btn.addEventListener('click', function () {
                        cashfree.checkout({
                            paymentSessionId: <?= json_encode($cfSub['payment_session_id']) ?>,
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
