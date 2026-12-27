<?php
require_once __DIR__ . '/../includes/init.php';

$user = require_role('admin');
$pdo = get_db();

sync_expired_subscriptions($pdo);

$totalCustomers  = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'customer'")->fetchColumn();
$totalAuthors    = (int)$pdo->query("SELECT COUNT(*) FROM authors")->fetchColumn();
$activeSubs      = (int)$pdo->query("SELECT COUNT(DISTINCT author_id) FROM author_subscriptions WHERE status = 'active' AND expiry_date > NOW()")->fetchColumn();
$pendingSubs     = (int)$pdo->query("SELECT COUNT(*) FROM author_subscriptions WHERE status = 'pending'")->fetchColumn();
$subRevenue      = (float)$pdo->query("SELECT COALESCE(SUM(amount), 0) FROM subscription_payments WHERE payment_status = 'approved'")->fetchColumn();
$totalPublished  = (int)$pdo->query("SELECT COUNT(*) FROM books WHERE status = 'approved'")->fetchColumn();
$totalPending    = (int)$pdo->query("SELECT COUNT(*) FROM book_submissions WHERE submission_status = 'pending'")->fetchColumn();
$totalOrders     = (int)$pdo->query("SELECT COUNT(*) FROM orders")->fetchColumn();
$flaggedPayments = (int)$pdo->query("SELECT COUNT(*) FROM payments WHERE verification_status = 'flagged'")->fetchColumn();
$demoOverview    = demo_get_admin_overview($pdo);
$pendingDemoWd   = (int)$pdo->query("SELECT COUNT(*) FROM demo_withdrawal_requests WHERE status = 'pending' AND is_demo = 1")->fetchColumn();
$cfEsCached      = cashfree_sandbox_get_cached_easy_split_status($pdo);
$cfOrderCount    = (int)$pdo->query("SELECT COUNT(*) FROM cashfree_orders WHERE environment = 'sandbox'")->fetchColumn();
$cfVendors       = $pdo->query("
    SELECT av.author_id, av.cashfree_vendor_id, av.onboarding_status, av.last_api_response, a.pen_name
    FROM author_vendors av
    INNER JOIN authors a ON a.id = av.author_id
    ORDER BY av.cashfree_vendor_id ASC
")->fetchAll();

$pendingBooks = $pdo->query("
    SELECT bs.id AS submission_id, bs.submitted_at, b.id AS book_id, b.title, a.pen_name AS author_name, c.name AS category_name
    FROM book_submissions bs
    INNER JOIN books b ON b.id = bs.book_id
    INNER JOIN authors a ON a.id = bs.author_id
    INNER JOIN categories c ON c.id = b.category_id
    WHERE bs.submission_status = 'pending'
    ORDER BY bs.submitted_at DESC
    LIMIT 5
")->fetchAll();

$recentOrders = $pdo->query("
    SELECT o.order_number, o.total_amount, o.payment_status, o.order_status, o.created_at, u.name AS customer_name
    FROM orders o
    INNER JOIN users u ON u.id = o.user_id
    ORDER BY o.created_at DESC
    LIMIT 5
")->fetchAll();

$pageTitle = 'Admin Dashboard - ' . APP_NAME;
$activeMenu = 'dashboard';
require_once __DIR__ . '/../includes/dashboard_sidebar.php';
?>

<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4">
    <div>
        <h1 class="h4 fw-bold mb-0">Admin Dashboard</h1>
        <p class="small text-muted mb-0">Platform overview of customers, authors, book approvals, orders, and revenue.</p>
    </div>
    <div class="d-flex gap-2">
        <a href="<?= e(url('admin/reports.php#subscriptionsSection')) ?>" class="btn btn-outline-primary btn-sm">
            Pending Subscriptions (<?= $pendingSubs ?>)
        </a>
        <a href="<?= e(url('admin/submissions.php')) ?>" class="btn btn-primary btn-sm">
            Review Pending Books (<?= $totalPending ?>)
        </a>
    </div>
</div>

<?php if ($pendingSubs > 0): ?>
    <div class="alert alert-warning d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
        <div>
            <i class="bi bi-award me-1"></i>
            <strong><?= $pendingSubs ?></strong> author subscription <?= $pendingSubs === 1 ? 'payment' : 'payments' ?> awaiting Admin bank verification.
        </div>
        <a href="<?= e(url('admin/reports.php?sub_status=pending#subscriptionsSection')) ?>" class="btn btn-primary btn-sm fw-semibold">Verify Subscriptions</a>
    </div>
<?php endif; ?>

<?php if ($flaggedPayments > 0): ?>
    <div class="alert alert-danger d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4">
        <div>
            <i class="bi bi-exclamation-triangle me-1"></i>
            <strong><?= $flaggedPayments ?></strong> suspicious payment <?= $flaggedPayments === 1 ? 'submission' : 'submissions' ?> flagged for Admin review.
        </div>
        <a href="<?= e(url('admin/payments.php?filter=flagged')) ?>" class="btn btn-danger btn-sm">Inspect Flagged Payments</a>
    </div>
<?php endif; ?>

<div class="row g-3 mb-4">
    <div class="col-sm-6 col-xl-3">
        <div class="bn-stat-box">
            <div class="small text-muted">Total Customers</div>
            <div class="bn-stat-value"><?= $totalCustomers ?></div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="bn-stat-box">
            <div class="small text-muted">Total Authors</div>
            <div class="bn-stat-value"><?= $totalAuthors ?></div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="bn-stat-box">
            <div class="small text-muted">Active Subscribers</div>
            <div class="bn-stat-value"><?= $activeSubs ?></div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="bn-stat-box">
            <div class="small text-muted">Subscription Revenue</div>
            <div class="bn-stat-value"><?= e(format_price($subRevenue)) ?></div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="bn-stat-box">
            <div class="small text-muted">Published Books</div>
            <div class="bn-stat-value"><?= $totalPublished ?></div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="bn-stat-box">
            <div class="small text-muted">Pending Book Approvals</div>
            <div class="bn-stat-value"><?= $totalPending ?></div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="bn-stat-box">
            <div class="small text-muted">Pending Subscriptions</div>
            <div class="bn-stat-value"><?= $pendingSubs ?></div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="bn-stat-box">
            <div class="small text-muted">Total Book Orders</div>
            <div class="bn-stat-value"><?= $totalOrders ?></div>
        </div>
    </div>
</div>

<?php if ($pendingDemoWd > 0): ?>
    <div class="alert alert-info d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4">
        <div>
            <span class="badge bg-info me-1">DEMO MODE</span>
            <strong><?= $pendingDemoWd ?></strong> author demo withdrawal <?= $pendingDemoWd === 1 ? 'request' : 'requests' ?> awaiting simulated review.
        </div>
        <a href="<?= e(url('admin/demo_payments.php#demoWithdrawals')) ?>" class="btn btn-primary btn-sm">Review Demo Withdrawals</a>
    </div>
<?php endif; ?>

<div class="bn-form-box mb-4">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
        <div>
            <span class="badge bg-info me-1">DEMO MODE</span>
            <h2 class="h6 fw-bold d-inline mb-0">Demo Payment Simulator Summary</h2>
        </div>
        <a href="<?= e(url('admin/demo_payments.php')) ?>" class="btn btn-outline-primary btn-sm">Manage Demo Payments &amp; Withdrawals</a>
    </div>
    <div class="row g-3">
        <div class="col-6 col-md-3">
            <div class="bn-meta-tile">
                <div class="small text-muted">Demo Orders</div>
                <div class="fw-bold fs-5 text-navy"><?= $demoOverview['total_demo_orders'] ?></div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="bn-meta-tile">
                <div class="small text-muted">Successful Demo</div>
                <div class="fw-bold fs-5 text-success"><?= $demoOverview['successful_count'] ?></div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="bn-meta-tile">
                <div class="small text-muted">Failed Demo</div>
                <div class="fw-bold fs-5 text-danger"><?= $demoOverview['failed_count'] ?></div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="bn-meta-tile">
                <div class="small text-muted">Total Demo Sales</div>
                <div class="fw-bold fs-5 text-navy"><?= e(format_price($demoOverview['total_demo_sales'])) ?></div>
            </div>
        </div>
    </div>
</div>

<div class="bn-form-box mb-4">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
        <div>
            <span class="badge bg-info me-1">CASHFREE SANDBOX</span>
            <h2 class="h6 fw-bold d-inline mb-0">Easy Split Status: <code><?= e($cfEsCached['status']) ?></code></h2>
            <span class="small text-muted ms-2">&bull; Sandbox Orders: <strong><?= $cfOrderCount ?></strong></span>
        </div>
        <a href="<?= e(url('admin/cashfree.php')) ?>" class="btn btn-primary btn-sm">Open Cashfree Sandbox &amp; Easy Split</a>
    </div>
    <?php if ($cfVendors): ?>
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
                <thead>
                    <tr>
                        <th>Vendor ID</th>
                        <th>Author</th>
                        <th>Onboarding Status</th>
                        <th>API Note</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($cfVendors as $cv): ?>
                        <?php $cvErr = $cv['onboarding_status'] === 'API_ERROR' ? trim(explode('|', (string)$cv['last_api_response'], 2)[0]) : 'Verified in Cashfree Sandbox'; ?>
                        <tr>
                            <td><code><?= e($cv['cashfree_vendor_id']) ?></code></td>
                            <td class="small fw-semibold"><?= e($cv['pen_name']) ?></td>
                            <td>
                                <span class="badge bg-<?= $cv['onboarding_status'] === 'ACTIVE' ? 'success' : ($cv['onboarding_status'] === 'API_ERROR' ? 'danger' : 'warning') ?>">
                                    <?= e($cv['onboarding_status']) ?>
                                </span>
                            </td>
                            <td class="small text-muted"><?= e($cvErr ?: $cv['onboarding_status']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<div class="row g-4">
    <div class="col-lg-6">
        <div class="bn-table-wrap">
            <div class="p-3 border-bottom d-flex justify-content-between align-items-center">
                <h2 class="h6 fw-semibold mb-0">Pending Book Approvals</h2>
                <a href="<?= e(url('admin/submissions.php')) ?>" class="small text-decoration-none">View All</a>
            </div>
            <div class="table-responsive">
                <table class="table align-middle">
                    <thead>
                        <tr>
                            <th>Book</th>
                            <th>Author</th>
                            <th>Submitted</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if ($pendingBooks): ?>
                            <?php foreach ($pendingBooks as $pb): ?>
                                <tr>
                                    <td>
                                        <div class="fw-semibold"><?= e($pb['title']) ?></div>
                                        <div class="small text-muted"><?= e($pb['category_name']) ?></div>
                                    </td>
                                    <td class="small"><?= e($pb['author_name']) ?></td>
                                    <td class="small text-muted"><?= e(date('d M Y', strtotime($pb['submitted_at']))) ?></td>
                                    <td>
                                        <a href="<?= e(url('admin/submissions.php')) ?>" class="btn btn-outline-primary btn-sm">Review</a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="4" class="text-center text-muted py-4">No pending book submissions.</td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="col-lg-6">
        <div class="bn-table-wrap">
            <div class="p-3 border-bottom d-flex justify-content-between align-items-center">
                <h2 class="h6 fw-semibold mb-0">Recent Orders</h2>
                <a href="<?= e(url('admin/orders.php')) ?>" class="small text-decoration-none">Manage Orders</a>
            </div>
            <div class="table-responsive">
                <table class="table align-middle">
                    <thead>
                        <tr>
                            <th>Order #</th>
                            <th>Customer</th>
                            <th>Amount</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if ($recentOrders): ?>
                            <?php foreach ($recentOrders as $ro): ?>
                                <tr>
                                    <td class="small fw-semibold"><?= e($ro['order_number']) ?></td>
                                    <td class="small"><?= e($ro['customer_name']) ?></td>
                                    <td><?= e(format_price($ro['total_amount'])) ?></td>
                                    <td>
                                        <span class="badge bg-<?= e(status_badge_class($ro['order_status'])) ?>">
                                            <?= e(ucfirst($ro['order_status'])) ?>
                                        </span>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="4" class="text-center text-muted py-4">No orders yet.</td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/dashboard_footer.php'; ?>
