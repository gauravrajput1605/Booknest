<?php
require_once __DIR__ . '/../includes/init.php';

$user = require_role('customer');
$pdo = get_db();

$sessionToken = trim((string)($_GET['session'] ?? $_POST['session_token'] ?? ''));
if ($sessionToken === '') {
    set_flash('warning', 'Missing demo payment session token.');
    redirect(url('customer/orders.php'));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $simulateAction = trim((string)($_POST['simulate_action'] ?? ''));
    $postedMethod = trim((string)($_POST['payment_method'] ?? 'demo_upi'));

    try {
        $result = demo_process_payment_simulation($pdo, $sessionToken, (int)$user['id'], $simulateAction, $postedMethod);
        if ($result['outcome'] === 'success') {
            set_flash('success', 'Demo Payment Successful! Your books are now available.');
        } elseif ($result['outcome'] === 'failed') {
            set_flash('danger', 'Simulated Demo Payment Failed. No real money was charged and eBooks remain locked.');
        } else {
            set_flash('warning', 'Demo payment cancelled. Order was marked cancelled and stock was released.');
        }
    } catch (Throwable $e) {
        set_flash('danger', $e->getMessage());
    }

    redirect(url('customer/demo_payment.php?session=' . urlencode($sessionToken)));
}

$details = demo_get_session_details($pdo, $sessionToken, (int)$user['id']);
if (!$details) {
    set_flash('danger', 'Demo payment session not found.');
    redirect(url('customer/orders.php'));
}

$session = $details['session'];
$items = $details['items'];
$authorSplit = $details['author_split'];
$allocations = $details['allocations'];

$pageTitle = 'Demo Payment Mode - ' . APP_NAME;
$activeMenu = 'orders';
require_once __DIR__ . '/../includes/dashboard_sidebar.php';
?>

<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4">
    <div>
        <div class="d-flex align-items-center gap-2 mb-1">
            <span class="badge bg-info">DEMO PAYMENT MODE</span>
            <span class="small text-muted">Order #<?= e($session['order_number']) ?></span>
        </div>
        <h1 class="h4 fw-bold mb-0">BookNest Simulated Payment Gateway</h1>
        <p class="small text-muted mb-0">Academic presentation simulator &mdash; No real money is transferred and Cashfree live gateway is not connected.</p>
    </div>
    <a href="<?= e(url('customer/orders.php')) ?>" class="btn btn-outline-secondary btn-sm">My Orders</a>
</div>

<div class="alert alert-info small mb-4">
    <strong><i class="bi bi-info-circle me-1"></i>DEMO MODE ACTIVE:</strong>
    This screen simulates a single unified payment for your entire cart across multiple authors. No real bank transfer or Cashfree charge takes place.
</div>

<?php if ($session['status'] === 'paid'): ?>
    <div class="bn-form-box mb-4">
        <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 pb-3 border-bottom mb-3">
            <div>
                <span class="badge bg-success me-1">PAID (DEMO)</span>
                <span class="badge bg-info">DEMO</span>
                <h2 class="h5 fw-bold mt-2 mb-1 text-success">Demo Payment Successful! Your books are now available.</h2>
                <div class="small text-muted">
                    Transaction ID: <code><?= e($session['transaction_id']) ?></code> &bull;
                    Payment Method: <strong>Demo UPI</strong> &bull;
                    Paid Amount: <strong><?= e(format_price($session['amount'])) ?></strong>
                </div>
            </div>
            <div class="d-flex flex-wrap gap-2">
                <a href="<?= e(url('customer/ebooks.php')) ?>" class="btn btn-success btn-sm">
                    <i class="bi bi-file-earmark-pdf me-1"></i>Open My eBooks
                </a>
                <a href="<?= e(url('customer/orders.php')) ?>" class="btn btn-outline-primary btn-sm">View My Orders</a>
            </div>
        </div>

        <h3 class="h6 fw-semibold mb-2">Purchased Items &amp; Instant eBook Access</h3>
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
                                    <a href="<?= e(url('download_ebook.php?book_id=' . (int)$it['book_id'] . '&order_id=' . (int)$session['order_id'])) ?>" class="btn btn-success btn-sm">
                                        <i class="bi bi-download me-1"></i>Download PDF
                                    </a>
                                <?php elseif ($it['format_type'] === 'ebook'): ?>
                                    <span class="badge bg-success">Unlocked</span>
                                <?php else: ?>
                                    <span class="badge bg-primary">Order Processing (Print)</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <h3 class="h6 fw-semibold mb-2">Multi-Author Ledger Allocation (0% BookNest Commission)</h3>
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
                <thead>
                    <tr>
                        <th>Author</th>
                        <th>Book</th>
                        <th>Gross</th>
                        <th>BookNest Commission</th>
                        <th>Allocated to Author</th>
                        <th>Mode</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($allocations as $al): ?>
                        <tr>
                            <td class="fw-semibold"><?= e($al['author_name']) ?></td>
                            <td class="small"><?= e($al['book_title']) ?></td>
                            <td><?= e(format_price($al['gross_amount'])) ?></td>
                            <td class="small text-muted"><?= e(format_price($al['platform_commission'])) ?> (0%)</td>
                            <td class="fw-bold text-success"><?= e(format_price($al['allocated_amount'])) ?></td>
                            <td><span class="badge bg-info">DEMO</span></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

<?php elseif ($session['status'] === 'failed' || $session['status'] === 'cancelled'): ?>
    <div class="bn-form-box mb-4">
        <span class="badge bg-danger me-1"><?= e(strtoupper($session['status'])) ?> (DEMO)</span>
        <span class="badge bg-info">DEMO</span>
        <h2 class="h5 fw-bold mt-2 mb-1">
            <?= $session['status'] === 'failed' ? 'Simulated Demo Payment Failed' : 'Demo Payment Cancelled' ?>
        </h2>
        <p class="small text-muted mb-3">
            Transaction ID: <code><?= e($session['transaction_id']) ?></code> &bull;
            No real money was charged, purchased eBooks remain locked, physical stock was restored, and no author allocations were created.
        </p>
        <div class="d-flex flex-wrap gap-2">
            <a href="<?= e(url('books.php')) ?>" class="btn btn-primary btn-sm">Browse Books</a>
            <a href="<?= e(url('customer/orders.php')) ?>" class="btn btn-outline-secondary btn-sm">View My Orders</a>
        </div>
    </div>

<?php else: ?>
    <div class="row g-4">
        <!-- Left: Simulated Demo QR & Action Buttons -->
        <div class="col-lg-6">
            <div class="bn-form-box text-center">
                <span class="badge bg-info mb-2">DEMO PAYMENT MODE</span>
                <h2 class="h5 fw-bold mb-1">Payment Amount: <?= e(format_price($session['amount'])) ?></h2>
                <p class="small text-muted mb-3">
                    Payment Method: <strong>Demo UPI</strong> &bull; Order #<?= e($session['order_number']) ?>
                </p>

                <!-- Non-scannable Simulated Demo QR-Style Display -->
                <div class="p-3 rounded border bg-subtle-blue d-inline-block mb-3" style="max-width: 260px;">
                    <div class="small fw-bold text-danger mb-2">SIMULATED DEMO QR &mdash; NOT FOR REAL PAYMENT</div>
                    <svg width="170" height="170" viewBox="0 0 170 170" xmlns="http://www.w3.org/2000/svg" role="img" aria-label="Simulated non-scannable demo QR" style="background:#FFFFFF;border:2px dashed #5284C9;border-radius:8px;padding:8px;">
                        <rect x="10" y="10" width="38" height="38" fill="none" stroke="#162A45" stroke-width="5"/>
                        <rect x="20" y="20" width="18" height="18" fill="#162A45"/>
                        <rect x="122" y="10" width="38" height="38" fill="none" stroke="#162A45" stroke-width="5"/>
                        <rect x="132" y="20" width="18" height="18" fill="#162A45"/>
                        <rect x="10" y="122" width="38" height="38" fill="none" stroke="#162A45" stroke-width="5"/>
                        <rect x="20" y="132" width="18" height="18" fill="#162A45"/>
                        <rect x="62" y="16" width="12" height="12" fill="#1E4E8C"/>
                        <rect x="86" y="16" width="18" height="12" fill="#162A45"/>
                        <rect x="64" y="40" width="42" height="10" fill="#5284C9"/>
                        <rect x="16" y="64" width="24" height="12" fill="#162A45"/>
                        <rect x="126" y="64" width="28" height="12" fill="#1E4E8C"/>
                        <rect x="16" y="90" width="30" height="12" fill="#5284C9"/>
                        <rect x="120" y="92" width="34" height="12" fill="#162A45"/>
                        <rect x="64" y="126" width="14" height="28" fill="#1E4E8C"/>
                        <rect x="92" y="132" width="20" height="20" fill="#162A45"/>
                        <rect x="126" y="126" width="28" height="28" fill="#5284C9"/>
                        <rect x="40" y="66" width="90" height="38" rx="6" fill="#EBF2FB" stroke="#1E4E8C" stroke-width="2"/>
                        <text x="85" y="83" text-anchor="middle" font-family="sans-serif" font-size="11" font-weight="bold" fill="#162A45">DEMO MODE</text>
                        <text x="85" y="97" text-anchor="middle" font-family="sans-serif" font-size="9" font-weight="bold" fill="#B91C1C">NON-SCANNABLE</text>
                    </svg>
                    <div class="text-muted mt-2" style="font-size: 0.74rem;">
                        Session: <code><?= e($session['session_token']) ?></code>
                    </div>
                </div>

                <form method="POST" action="<?= e(url('customer/demo_payment.php')) ?>" class="d-grid gap-2">
                    <?= csrf_field() ?>
                    <input type="hidden" name="session_token" value="<?= e($session['session_token']) ?>">
                    <input type="hidden" name="payment_method" value="demo_upi">

                    <button type="submit" name="simulate_action" value="success" class="btn btn-success py-2 fw-semibold">
                        <i class="bi bi-check-circle me-2"></i>Simulate Successful Payment
                    </button>
                    <button type="submit" name="simulate_action" value="fail" class="btn btn-danger py-2 fw-semibold">
                        <i class="bi bi-x-circle me-2"></i>Simulate Failed Payment
                    </button>
                    <button type="submit" name="simulate_action" value="cancel" class="btn btn-outline-secondary btn-sm mt-1">
                        Cancel Payment
                    </button>
                </form>
            </div>
        </div>

        <!-- Right: Order Details & Multi-Author Allocation Breakdown -->
        <div class="col-lg-6">
            <div class="bn-form-box mb-4">
                <h2 class="h6 fw-semibold mb-3">Order Details (<?= count($items) ?> <?= count($items) === 1 ? 'item' : 'items' ?>)</h2>
                <?php foreach ($items as $it): ?>
                    <div class="d-flex justify-content-between align-items-start small mb-2 pb-2 border-bottom">
                        <div>
                            <div class="fw-semibold"><?= e($it['title']) ?></div>
                            <div class="text-muted">by <?= e($it['author_name']) ?> &bull; <?= e(format_badge_label($it['format_type'])) ?> &times; <?= (int)$it['quantity'] ?></div>
                        </div>
                        <div class="fw-semibold"><?= e(format_price($it['subtotal'])) ?></div>
                    </div>
                <?php endforeach; ?>
                <div class="d-flex justify-content-between fw-bold fs-5 mt-3">
                    <span>Total Amount</span>
                    <span><?= e(format_price($session['amount'])) ?></span>
                </div>
            </div>

            <div class="bn-form-box">
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <h2 class="h6 fw-semibold mb-0">Simulated Author-Wise Split</h2>
                    <span class="badge bg-success">0% Commission</span>
                </div>
                <p class="small text-muted mb-3">Upon successful demo payment, one payment automatically allocates earnings to each author:</p>
                <?php foreach ($authorSplit as $sp): ?>
                    <div class="d-flex justify-content-between align-items-center small py-2 border-bottom">
                        <div>
                            <div class="fw-semibold"><?= e($sp['author_name']) ?></div>
                            <div class="text-muted"><?= e(implode(', ', $sp['books'])) ?></div>
                        </div>
                        <span class="fw-bold text-navy"><?= e(format_price($sp['amount'])) ?></span>
                    </div>
                <?php endforeach; ?>
                <div class="d-flex justify-content-between small pt-2 fw-bold">
                    <span>Total Author Allocation</span>
                    <span class="text-success"><?= e(format_price($session['amount'])) ?></span>
                </div>
            </div>
        </div>
    </div>
<?php endif; ?>

<?php require_once __DIR__ . '/../includes/dashboard_footer.php'; ?>
