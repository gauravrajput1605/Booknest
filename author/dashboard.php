<?php
require_once __DIR__ . '/../includes/init.php';

$user = require_role('author');
$pdo = get_db();

$author = get_author_by_user($pdo, (int)$user['id']);
if (!$author) {
    $pdo->prepare("INSERT INTO authors (user_id, pen_name) VALUES (?, ?)")
        ->execute([$user['id'], $user['name']]);
    $author = get_author_by_user($pdo, (int)$user['id']);
}
$authorId = (int)$author['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'request_demo_withdrawal') {
    verify_csrf();
    try {
        $wdNote = trim((string)($_POST['payout_note'] ?? ''));
        $wdRes = demo_request_author_withdrawal($pdo, $authorId, $wdNote);
        set_flash('success', 'Demo Withdrawal Request ' . $wdRes['request_ref'] . ' submitted for ' . format_price($wdRes['amount']) . ' (Simulated — no real money transferred).');
    } catch (Throwable $e) {
        set_flash('danger', $e->getMessage());
    }
    redirect(url('author/dashboard.php#demoEarningsSection'));
}

$demoSummary = demo_get_author_summary($pdo, $authorId);
$cfAuthorDash = cashfree_sandbox_get_author_dashboard($pdo, $authorId);

sync_expired_subscriptions($pdo);
$activeSub = get_active_subscription($pdo, $authorId);
$latestSub = get_latest_subscription($pdo, $authorId);
$remainingDays = $activeSub ? get_subscription_remaining_days($activeSub['expiry_date']) : 0;

$publishedStmt = $pdo->prepare("SELECT COUNT(*) FROM books WHERE author_id = ? AND status = 'approved'");
$publishedStmt->execute([$authorId]);
$publishedCount = (int)$publishedStmt->fetchColumn();

$pendingStmt = $pdo->prepare("SELECT COUNT(*) FROM books WHERE author_id = ? AND status = 'pending'");
$pendingStmt->execute([$authorId]);
$pendingCount = (int)$pendingStmt->fetchColumn();

// Author keeps 100% of verified book sales (0% commission)
$salesStatsStmt = $pdo->prepare("
    SELECT COALESCE(SUM(oi.quantity), 0) AS units_sold,
           COALESCE(SUM(oi.subtotal), 0) AS total_sales
    FROM order_items oi
    INNER JOIN orders o ON o.id = oi.order_id
    INNER JOIN books b ON b.id = oi.book_id
    WHERE b.author_id = ? AND o.payment_status = 'paid'
");
$salesStatsStmt->execute([$authorId]);
$salesStats = $salesStatsStmt->fetch();

$booksStmt = $pdo->prepare("
    SELECT b.id, b.title, b.status, b.created_at,
           c.name AS category_name,
           MAX(CASE WHEN bf.format_type = 'ebook' AND bf.is_available = 1 THEN bp.price END) AS ebook_price,
           MAX(CASE WHEN bf.format_type = 'physical' AND bf.is_available = 1 THEN bp.price END) AS physical_price
    FROM books b
    INNER JOIN categories c ON c.id = b.category_id
    LEFT JOIN book_formats bf ON bf.book_id = b.id
    LEFT JOIN book_prices bp ON bp.book_id = b.id AND bp.format_type = bf.format_type
    WHERE b.author_id = ?
    GROUP BY b.id
    ORDER BY b.created_at DESC
    LIMIT 5
");
$booksStmt->execute([$authorId]);
$recentBooks = $booksStmt->fetchAll();

$ordPendingStmt = $pdo->prepare("
    SELECT COUNT(*)
    FROM order_items oi
    INNER JOIN books b ON b.id = oi.book_id
    WHERE b.author_id = ? AND oi.author_approval_status = 'pending_author'
");
$ordPendingStmt->execute([$authorId]);
$pendingCustomerOrders = (int)$ordPendingStmt->fetchColumn();

$pageTitle = 'Author Dashboard - ' . APP_NAME;
$activeMenu = 'dashboard';
require_once __DIR__ . '/../includes/dashboard_sidebar.php';
?>

<?php if (!$activeSub): ?>
    <div class="alert alert-danger d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
        <div>
            <i class="bi bi-exclamation-octagon me-1"></i>
            <strong>Subscription Required / Expired:</strong> Activate or renew your BookNest Author Subscription to upload, edit, or publish books.
        </div>
        <a href="<?= e(url('author/subscription.php')) ?>" class="btn btn-danger btn-sm">Manage Subscription</a>
    </div>
<?php elseif ($remainingDays <= 7): ?>
    <div class="alert alert-warning d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
        <div>
            <i class="bi bi-bell me-1"></i>
            <strong>Renewal Reminder:</strong> Your subscription expires in <?= $remainingDays ?> <?= $remainingDays === 1 ? 'day' : 'days' ?>.
        </div>
        <a href="<?= e(url('author/subscription.php#renewSection')) ?>" class="btn btn-primary btn-sm fw-semibold">Renew Subscription</a>
    </div>
<?php endif; ?>

<?php if ($pendingCustomerOrders > 0): ?>
    <div class="alert alert-warning d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
        <div>
            <i class="bi bi-box-seam me-1"></i>
            You have <strong><?= $pendingCustomerOrders ?></strong> customer book <?= $pendingCustomerOrders === 1 ? 'order' : 'orders' ?> awaiting your payment verification.
        </div>
        <a href="<?= e(url('author/orders.php')) ?>" class="btn btn-primary btn-sm fw-semibold">Review Customer Orders</a>
    </div>
<?php endif; ?>

<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4">
    <div>
        <h1 class="h4 fw-bold mb-0">Author Dashboard</h1>
        <p class="small text-muted mb-0">
            Pen Name: <strong><?= e($author['pen_name']) ?></strong> &bull;
            <strong>0% Sales Commission</strong> (Keep 100% of your book sales)
        </p>
    </div>
    <?php if ($activeSub): ?>
        <a href="<?= e(url('author/submit_book.php')) ?>" class="btn btn-primary btn-sm">
            <i class="bi bi-plus-lg me-1"></i>Submit New Book
        </a>
    <?php else: ?>
        <a href="<?= e(url('author/subscription.php')) ?>" class="btn btn-primary btn-sm">
            <i class="bi bi-award me-1"></i>Subscribe Now
        </a>
    <?php endif; ?>
</div>

<!-- Subscription Status Section -->
<div class="bn-form-box mb-4 p-3 p-md-4">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 pb-2 border-bottom mb-3">
        <h2 class="h6 fw-semibold mb-0"><i class="bi bi-award me-1 text-primary"></i>Subscription Status</h2>
        <div class="d-flex gap-2 align-items-center">
            <?php if ($latestSub): ?>
                <?php
                $st = $latestSub['status'];
                $badgeStyle = $st === 'active' ? 'success' : ($st === 'pending' ? 'warning text-dark' : ($st === 'suspended' ? 'dark' : 'danger'));
                ?>
                <span class="badge bg-<?= $badgeStyle ?>"><?= e(ucfirst($st)) ?></span>
            <?php else: ?>
                <span class="badge bg-danger">Not Subscribed</span>
            <?php endif; ?>
            <a href="<?= e(url('author/subscription.php#renewSection')) ?>" class="btn btn-outline-primary btn-sm">
                <?= $activeSub ? 'Renew Subscription' : 'Select Plan' ?>
            </a>
            <a href="<?= e(url('author/subscription.php')) ?>" class="btn btn-outline-secondary btn-sm">Payment History</a>
        </div>
    </div>

    <?php if ($latestSub): ?>
        <div class="row g-3 small">
            <div class="col-6 col-md-3">
                <div class="text-muted">Current Plan</div>
                <div class="fw-semibold"><?= e($latestSub['plan_name']) ?> (<?= e(format_price($latestSub['plan_price'])) ?>)</div>
            </div>
            <div class="col-6 col-md-3">
                <div class="text-muted">Start Date</div>
                <div class="fw-semibold"><?= !empty($latestSub['start_date']) ? e(date('d M Y', strtotime($latestSub['start_date']))) : 'Pending Approval' ?></div>
            </div>
            <div class="col-6 col-md-3">
                <div class="text-muted">Expiry Date</div>
                <div class="fw-semibold"><?= !empty($latestSub['expiry_date']) ? e(date('d M Y', strtotime($latestSub['expiry_date']))) : '-' ?></div>
            </div>
            <div class="col-6 col-md-3">
                <div class="text-muted">Remaining Days</div>
                <div class="fw-bold <?= $remainingDays > 7 ? 'text-success' : ($remainingDays > 0 ? 'text-primary' : 'text-danger') ?>">
                    <?= $activeSub ? $remainingDays . ' days' : '0 days' ?>
                </div>
            </div>
        </div>
    <?php else: ?>
        <p class="small text-muted mb-0">No subscription found. Purchase a plan via UPI QR to unlock book publishing.</p>
    <?php endif; ?>
</div>

<div class="row g-3 mb-4">
    <div class="col-sm-6 col-xl-3">
        <div class="bn-stat-box">
            <div class="small text-muted">Published Books</div>
            <div class="bn-stat-value"><?= $publishedCount ?></div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="bn-stat-box">
            <div class="small text-muted">Pending Book Approvals</div>
            <div class="bn-stat-value"><?= $pendingCount ?></div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="bn-stat-box">
            <div class="small text-muted">Total Books Sold</div>
            <div class="bn-stat-value"><?= (int)$salesStats['units_sold'] ?></div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="bn-stat-box">
            <div class="small text-muted">Direct Sales Revenue (100%)</div>
            <div class="bn-stat-value"><?= e(format_price($salesStats['total_sales'])) ?></div>
        </div>
    </div>
</div>

<div class="bn-table-wrap mb-4">
    <div class="p-3 border-bottom d-flex justify-content-between align-items-center">
        <h2 class="h6 fw-semibold mb-0">Your Recent Book Submissions</h2>
        <a href="<?= e(url('author/books.php')) ?>" class="small text-decoration-none">Manage All Books</a>
    </div>
    <div class="table-responsive">
        <table class="table align-middle">
            <thead>
                <tr>
                    <th>Title</th>
                    <th>Category</th>
                    <th>eBook Price</th>
                    <th>Physical Price</th>
                    <th>Approval Status</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($recentBooks): ?>
                    <?php foreach ($recentBooks as $bk): ?>
                        <tr>
                            <td class="fw-semibold"><?= e($bk['title']) ?></td>
                            <td class="small text-muted"><?= e($bk['category_name']) ?></td>
                            <td><?= $bk['ebook_price'] !== null ? e(format_price($bk['ebook_price'])) : '<span class="text-muted">-</span>' ?></td>
                            <td><?= $bk['physical_price'] !== null ? e(format_price($bk['physical_price'])) : '<span class="text-muted">-</span>' ?></td>
                            <td>
                                <span class="badge bg-<?= e(status_badge_class($bk['status'])) ?>">
                                    <?= e(ucfirst($bk['status'])) ?>
                                </span>
                            </td>
                            <td>
                                <?php if ($activeSub): ?>
                                    <a href="<?= e(url('author/edit_book.php?id=' . (int)$bk['id'])) ?>" class="btn btn-outline-primary btn-sm">
                                        Edit / Prices
                                    </a>
                                <?php else: ?>
                                    <span class="small text-muted">Renew to edit</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr>
                        <td colspan="6" class="text-center text-muted py-4">
                            You have not submitted any books yet.
                        </td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Demo Payment & Earnings Section -->
<div id="demoEarningsSection" class="bn-form-box mb-4">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 pb-3 border-bottom mb-3">
        <div>
            <div class="d-flex align-items-center gap-2 mb-1">
                <span class="badge bg-info">DEMO MODE</span>
                <h2 class="h6 fw-bold mb-0">Demo Payments &amp; Earnings Ledger</h2>
            </div>
            <p class="small text-muted mb-0">Simulated earnings allocated to your account from Demo Checkout orders (0% BookNest commission; no real bank transfer).</p>
        </div>
        <form method="POST" action="<?= e(url('author/dashboard.php')) ?>" class="d-flex flex-wrap align-items-center gap-2">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="request_demo_withdrawal">
            <input type="text" name="payout_note" class="form-control form-control-sm" placeholder="Optional note (e.g., Demo settlement)" style="max-width: 220px;">
            <button type="submit" class="btn btn-primary btn-sm" <?= $demoSummary['available_to_request'] <= 0 ? 'disabled' : '' ?>>
                <i class="bi bi-wallet2 me-1"></i>Request Demo Withdrawal (<?= e(format_price($demoSummary['available_to_request'])) ?>)
            </button>
        </form>
    </div>

    <div class="row g-3 mb-4">
        <div class="col-sm-6 col-xl-3">
            <div class="bn-stat-box">
                <div class="small text-muted">Total Demo Sales</div>
                <div class="bn-stat-value"><?= $demoSummary['total_demo_items'] ?> <span class="fs-6 fw-normal text-muted">items</span></div>
            </div>
        </div>
        <div class="col-sm-6 col-xl-3">
            <div class="bn-stat-box">
                <div class="small text-muted">Total Allocated Earnings</div>
                <div class="bn-stat-value"><?= e(format_price($demoSummary['total_allocated'])) ?></div>
            </div>
        </div>
        <div class="col-sm-6 col-xl-3">
            <div class="bn-stat-box">
                <div class="small text-muted">Pending Demo Settlement</div>
                <div class="bn-stat-value"><?= e(format_price($demoSummary['pending_settlement'])) ?></div>
            </div>
        </div>
        <div class="col-sm-6 col-xl-3">
            <div class="bn-stat-box">
                <div class="small text-muted">Settled (Demo Approved)</div>
                <div class="bn-stat-value"><?= e(format_price($demoSummary['settled_amount'])) ?></div>
            </div>
        </div>
    </div>

    <h3 class="h6 fw-semibold mb-2">Demo Transaction History</h3>
    <div class="table-responsive mb-4">
        <table class="table table-sm align-middle">
            <thead>
                <tr>
                    <th>Order ID</th>
                    <th>Book Name</th>
                    <th>Customer Order Details</th>
                    <th>Allocated (100%)</th>
                    <th>Settlement</th>
                    <th>Payment Status</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($demoSummary['transactions']): ?>
                    <?php foreach ($demoSummary['transactions'] as $dt): ?>
                        <tr>
                            <td class="small">
                                <span class="badge bg-info me-1">DEMO</span>
                                <div class="fw-semibold mt-1">#<?= e($dt['order_number']) ?></div>
                                <div class="text-muted"><?= e(date('d M Y, h:i A', strtotime($dt['order_date']))) ?></div>
                            </td>
                            <td>
                                <div class="fw-semibold"><?= e($dt['book_title']) ?></div>
                                <span class="bn-format-pill"><?= e(format_badge_label($dt['format_type'])) ?> &times; <?= (int)$dt['quantity'] ?></span>
                            </td>
                            <td class="small">
                                <div class="fw-semibold"><?= e($dt['customer_name']) ?></div>
                                <div class="text-muted"><?= e($dt['customer_email']) ?></div>
                                <?php if (!empty($dt['transaction_id'])): ?>
                                    <div><code><?= e($dt['transaction_id']) ?></code></div>
                                <?php endif; ?>
                            </td>
                            <td class="fw-bold text-success"><?= e(format_price($dt['allocated_amount'])) ?></td>
                            <td>
                                <span class="badge bg-<?= e($dt['settlement_status'] === 'settled' ? 'success' : 'warning') ?>">
                                    <?= e(ucfirst($dt['settlement_status'])) ?>
                                </span>
                            </td>
                            <td>
                                <span class="badge bg-success">PAID (DEMO)</span>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr>
                        <td colspan="6" class="text-center text-muted py-3">No demo transactions allocated to your account yet.</td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <?php if ($demoSummary['withdrawals']): ?>
        <h3 class="h6 fw-semibold mb-2">Demo Withdrawal Requests</h3>
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
                <thead>
                    <tr>
                        <th>Request Ref</th>
                        <th>Amount</th>
                        <th>Note</th>
                        <th>Status</th>
                        <th>Admin Remarks</th>
                        <th>Date</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($demoSummary['withdrawals'] as $wd): ?>
                        <tr>
                            <td class="small">
                                <span class="badge bg-info me-1">DEMO</span>
                                <code><?= e($wd['request_ref']) ?></code>
                            </td>
                            <td class="fw-semibold"><?= e(format_price($wd['amount'])) ?></td>
                            <td class="small text-muted"><?= e($wd['payout_note'] ?: '-') ?></td>
                            <td>
                                <span class="badge bg-<?= e($wd['status'] === 'approved' ? 'success' : ($wd['status'] === 'rejected' ? 'danger' : 'warning')) ?>">
                                    <?= e(ucfirst($wd['status'])) ?>
                                </span>
                            </td>
                            <td class="small text-muted"><?= e($wd['admin_remarks'] ?: '-') ?></td>
                            <td class="small text-muted"><?= e(date('d M Y, h:i A', strtotime($wd['created_at']))) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<!-- Cashfree Sandbox & Easy Split Settlements Section -->
<div id="cashfreeSandboxSection" class="bn-form-box mb-4">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 pb-3 border-bottom mb-3">
        <div>
            <div class="d-flex align-items-center gap-2 mb-1">
                <span class="badge bg-info">CASHFREE SANDBOX TRANSACTIONS ONLY</span>
                <span class="badge bg-<?= ($cfAuthorDash['vendor']['onboarding_status'] ?? '') === 'ACTIVE' ? 'success' : 'warning' ?>">
                    Vendor <?= e($cfAuthorDash['vendor']['cashfree_vendor_id']) ?>: <?= e($cfAuthorDash['vendor']['onboarding_status']) ?>
                </span>
            </div>
            <h2 class="h6 fw-bold mb-0">Cashfree Easy Split Sales &amp; Settlements (Sandbox)</h2>
            <p class="small text-muted mb-0">Order-wise multi-vendor allocations processed through Cashfree Sandbox Easy Split (test environment — no real transfers).</p>
        </div>
    </div>

    <div class="row g-3 mb-4">
        <div class="col-6 col-xl">
            <div class="bn-stat-box">
                <div class="small text-muted">Books Sold (Sandbox)</div>
                <div class="bn-stat-value"><?= (int)$cfAuthorDash['stats']['books_sold'] ?></div>
            </div>
        </div>
        <div class="col-6 col-xl">
            <div class="bn-stat-box">
                <div class="small text-muted">Total Allocated Sales</div>
                <div class="bn-stat-value"><?= e(format_price($cfAuthorDash['stats']['total_allocated'])) ?></div>
            </div>
        </div>
        <div class="col-6 col-xl">
            <div class="bn-stat-box">
                <div class="small text-muted">Pending Settlement</div>
                <div class="bn-stat-value"><?= e(format_price($cfAuthorDash['stats']['pending_settlement'])) ?></div>
            </div>
        </div>
        <div class="col-6 col-xl">
            <div class="bn-stat-box">
                <div class="small text-muted">Successful Settlements</div>
                <div class="bn-stat-value text-success"><?= e(format_price($cfAuthorDash['stats']['successful_settlement'])) ?></div>
            </div>
        </div>
        <div class="col-6 col-xl">
            <div class="bn-stat-box">
                <div class="small text-muted">Failed Settlements</div>
                <div class="bn-stat-value text-danger"><?= e(format_price($cfAuthorDash['stats']['failed_settlement'])) ?></div>
            </div>
        </div>
    </div>

    <div class="table-responsive">
        <table class="table table-sm align-middle mb-0">
            <thead>
                <tr>
                    <th>Order ID</th>
                    <th>Book</th>
                    <th>Allocated</th>
                    <th>Transaction IDs (Sandbox)</th>
                    <th>Settlement Ref</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($cfAuthorDash['allocations']): ?>
                    <?php foreach ($cfAuthorDash['allocations'] as $ca): ?>
                        <tr>
                            <td class="small">
                                <span class="badge bg-info me-1">SANDBOX</span>
                                <div class="fw-semibold mt-1">#<?= e($ca['order_number']) ?></div>
                                <div class="text-muted"><?= e(date('d M Y', strtotime($ca['order_date']))) ?></div>
                            </td>
                            <td class="small">
                                <div class="fw-semibold"><?= e($ca['book_title']) ?></div>
                                <span class="bn-format-pill"><?= e(format_badge_label($ca['format_type'])) ?> &times; <?= (int)$ca['quantity'] ?></span>
                            </td>
                            <td class="fw-bold"><?= e(format_price($ca['allocated_amount'])) ?></td>
                            <td class="small">
                                <div>CF Pay: <code><?= e($ca['cf_payment_id'] ?: '-') ?></code></div>
                                <?php if (!empty($ca['bank_reference'])): ?>
                                    <div class="text-muted">Ref: <code><?= e($ca['bank_reference']) ?></code></div>
                                <?php endif; ?>
                            </td>
                            <td class="small">
                                <?= !empty($ca['settlement_ref']) ? '<code>' . e($ca['settlement_ref']) . '</code>' : '<span class="text-muted">-</span>' ?>
                            </td>
                            <td class="small">
                                <span class="badge bg-<?= e(status_badge_class($ca['payment_status'])) ?>"><?= e(ucfirst($ca['payment_status'])) ?></span>
                                <span class="badge bg-<?= e(status_badge_class($ca['settlement_status'])) ?>"><?= e(ucfirst($ca['settlement_status'])) ?></span>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr>
                        <td colspan="6" class="text-center text-muted py-3">No Cashfree Sandbox allocations recorded yet.</td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/dashboard_footer.php'; ?>
