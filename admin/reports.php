<?php
require_once __DIR__ . '/../includes/init.php';

$user = require_role('admin');
$pdo = get_db();

sync_expired_subscriptions($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = trim((string)($_POST['action'] ?? ''));

    // 1. Subscription Plan Management (Create / Update)
    if ($action === 'create_plan') {
        $name = trim((string)($_POST['name'] ?? ''));
        $price = (float)($_POST['price'] ?? 0);
        $duration = (int)($_POST['duration_days'] ?? 0);
        $desc = trim((string)($_POST['description'] ?? ''));
        $isActive = isset($_POST['is_active']) ? 1 : 0;

        if ($name === '' || $price <= 0 || $duration <= 0) {
            set_flash('danger', 'Plan name, positive price, and positive duration days are required.');
        } else {
            $slug = make_slug($name, $pdo, 'subscription_plans');
            $pdo->prepare("
                INSERT INTO subscription_plans (name, slug, price, duration_days, description, is_active)
                VALUES (?, ?, ?, ?, ?, ?)
            ")->execute([$name, $slug, round($price, 2), $duration, $desc ?: null, $isActive]);
            set_flash('success', 'Subscription plan "' . $name . '" created.');
        }
        redirect(url('admin/reports.php#plansSection'));
    }

    if ($action === 'update_plan') {
        $planId = (int)($_POST['plan_id'] ?? 0);
        $name = trim((string)($_POST['name'] ?? ''));
        $price = (float)($_POST['price'] ?? 0);
        $duration = (int)($_POST['duration_days'] ?? 0);
        $desc = trim((string)($_POST['description'] ?? ''));
        $isActive = isset($_POST['is_active']) ? 1 : 0;

        if ($planId <= 0 || $name === '' || $price <= 0 || $duration <= 0) {
            set_flash('danger', 'Valid plan name, price, and duration days are required.');
        } else {
            $slug = make_slug($name, $pdo, 'subscription_plans', $planId);
            $pdo->prepare("
                UPDATE subscription_plans
                SET name = ?, slug = ?, price = ?, duration_days = ?, description = ?, is_active = ?
                WHERE id = ?
            ")->execute([$name, $slug, round($price, 2), $duration, $desc ?: null, $isActive, $planId]);
            set_flash('success', 'Subscription plan "' . $name . '" updated.');
        }
        redirect(url('admin/reports.php#plansSection'));
    }

    // 2. Author Subscription Actions (Approve, Reject, Extend, Suspend)
    if (in_array($action, ['approve_sub', 'reject_sub', 'extend_sub', 'suspend_sub'], true)) {
        $subscriptionId = (int)($_POST['subscription_id'] ?? 0);
        $remarks = trim((string)($_POST['admin_remarks'] ?? ''));

        if ($subscriptionId > 0) {
            try {
                $pdo->beginTransaction();

                $sStmt = $pdo->prepare("
                    SELECT s.*, p.duration_days, p.name AS plan_name,
                           sp.id AS sub_payment_id, sp.utr_number, sp.payment_status
                    FROM author_subscriptions s
                    INNER JOIN subscription_plans p ON p.id = s.plan_id
                    LEFT JOIN subscription_payments sp ON sp.subscription_id = s.id
                    WHERE s.id = ?
                    FOR UPDATE
                ");
                $sStmt->execute([$subscriptionId]);
                $sub = $sStmt->fetch();

                if (!$sub) {
                    throw new RuntimeException('Subscription record not found.');
                }

                $authorId = (int)$sub['author_id'];
                $days = max(1, (int)$sub['duration_days']);

                if ($action === 'approve_sub') {
                    // Check if author already has another active subscription; extend from its remaining expiry
                    $curStmt = $pdo->prepare("
                        SELECT id, start_date, expiry_date
                        FROM author_subscriptions
                        WHERE author_id = ? AND status = 'active' AND id != ? AND expiry_date > NOW()
                        ORDER BY expiry_date DESC
                        LIMIT 1
                        FOR UPDATE
                    ");
                    $curStmt->execute([$authorId, $subscriptionId]);
                    $curActive = $curStmt->fetch();

                    if ($curActive) {
                        $baseTs = strtotime($curActive['expiry_date']);
                        $startDate = $curActive['start_date'] ?: date('Y-m-d H:i:s');
                        $expiryDate = date('Y-m-d H:i:s', strtotime('+' . $days . ' days', $baseTs));
                        // Mark previous active row expired so only ONE active subscription exists at a time
                        $pdo->prepare("UPDATE author_subscriptions SET status = 'expired' WHERE author_id = ? AND status = 'active' AND id != ?")
                            ->execute([$authorId, $subscriptionId]);
                    } else {
                        $startDate = date('Y-m-d H:i:s');
                        $expiryDate = date('Y-m-d H:i:s', strtotime('+' . $days . ' days'));
                    }

                    $pdo->prepare("
                        UPDATE author_subscriptions
                        SET status = 'active', start_date = ?, expiry_date = ?,
                            admin_remarks = ?, reviewed_by = ?, reviewed_at = NOW()
                        WHERE id = ?
                    ")->execute([$startDate, $expiryDate, $remarks ?: 'Approved after bank UTR verification', $user['id'], $subscriptionId]);

                    if (!empty($sub['sub_payment_id'])) {
                        $pdo->prepare("
                            UPDATE subscription_payments
                            SET payment_status = 'approved', rejection_reason = NULL,
                                verified_by = ?, verified_at = NOW()
                            WHERE id = ?
                        ")->execute([$user['id'], $sub['sub_payment_id']]);
                    }

                    set_flash('success', 'Subscription #' . $subscriptionId . ' approved and activated until ' . date('d M Y', strtotime($expiryDate)) . '.');
                } elseif ($action === 'reject_sub') {
                    $reason = $remarks !== '' ? $remarks : 'Payment could not be verified in bank records.';
                    $pdo->prepare("
                        UPDATE author_subscriptions
                        SET status = 'rejected', admin_remarks = ?, reviewed_by = ?, reviewed_at = NOW()
                        WHERE id = ?
                    ")->execute([$reason, $user['id'], $subscriptionId]);

                    if (!empty($sub['sub_payment_id'])) {
                        $pdo->prepare("
                            UPDATE subscription_payments
                            SET payment_status = 'rejected', rejection_reason = ?,
                                verified_by = ?, verified_at = NOW()
                            WHERE id = ?
                        ")->execute([$reason, $user['id'], $sub['sub_payment_id']]);
                    }
                    set_flash('warning', 'Subscription #' . $subscriptionId . ' rejected.');
                } elseif ($action === 'extend_sub') {
                    $extraDays = max(1, min(3650, (int)($_POST['extend_days'] ?? 30)));
                    $baseTs = (!empty($sub['expiry_date']) && strtotime($sub['expiry_date']) > time())
                        ? strtotime($sub['expiry_date'])
                        : time();
                    $newExpiry = date('Y-m-d H:i:s', strtotime('+' . $extraDays . ' days', $baseTs));
                    $startDate = $sub['start_date'] ?: date('Y-m-d H:i:s');

                    // Ensure no other active subscription exists for this author
                    $pdo->prepare("UPDATE author_subscriptions SET status = 'expired' WHERE author_id = ? AND status = 'active' AND id != ?")
                        ->execute([$authorId, $subscriptionId]);

                    $pdo->prepare("
                        UPDATE author_subscriptions
                        SET status = 'active', start_date = ?, expiry_date = ?,
                            admin_remarks = ?, reviewed_by = ?, reviewed_at = NOW()
                        WHERE id = ?
                    ")->execute([$startDate, $newExpiry, $remarks ?: ('Extended by +' . $extraDays . ' days by Admin'), $user['id'], $subscriptionId]);

                    set_flash('success', 'Subscription #' . $subscriptionId . ' extended by ' . $extraDays . ' days (new expiry: ' . date('d M Y', strtotime($newExpiry)) . ').');
                } elseif ($action === 'suspend_sub') {
                    $pdo->prepare("
                        UPDATE author_subscriptions
                        SET status = 'suspended', admin_remarks = ?, reviewed_by = ?, reviewed_at = NOW()
                        WHERE id = ?
                    ")->execute([$remarks ?: 'Suspended by Admin', $user['id'], $subscriptionId]);
                    set_flash('warning', 'Subscription #' . $subscriptionId . ' suspended.');
                }

                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                set_flash('danger', $e->getMessage());
            }
        }
        redirect(url('admin/reports.php#subscriptionsSection'));
    }
}

// Business & Subscription Statistics
$totalAuthors = (int)$pdo->query("SELECT COUNT(*) FROM authors")->fetchColumn();
$activeSubscribers = (int)$pdo->query("SELECT COUNT(DISTINCT author_id) FROM author_subscriptions WHERE status = 'active' AND expiry_date > NOW()")->fetchColumn();
$pendingSubsCount = (int)$pdo->query("SELECT COUNT(*) FROM author_subscriptions WHERE status = 'pending'")->fetchColumn();
$expiredSubsCount = (int)$pdo->query("SELECT COUNT(*) FROM author_subscriptions WHERE status = 'expired'")->fetchColumn();
$subRevenue = (float)$pdo->query("SELECT COALESCE(SUM(amount), 0) FROM subscription_payments WHERE payment_status = 'approved'")->fetchColumn();

$bookStats = $pdo->query("
    SELECT COUNT(DISTINCT o.id) AS total_orders,
           COALESCE(SUM(oi.quantity), 0) AS total_books_sold,
           COALESCE(SUM(CASE WHEN oi.format_type = 'ebook' THEN oi.quantity ELSE 0 END), 0) AS ebook_units,
           COALESCE(SUM(CASE WHEN oi.format_type = 'ebook' THEN oi.subtotal ELSE 0 END), 0) AS ebook_revenue,
           COALESCE(SUM(CASE WHEN oi.format_type = 'physical' THEN oi.quantity ELSE 0 END), 0) AS physical_units,
           COALESCE(SUM(CASE WHEN oi.format_type = 'physical' THEN oi.subtotal ELSE 0 END), 0) AS physical_revenue
    FROM order_items oi
    INNER JOIN orders o ON o.id = oi.order_id
    WHERE o.payment_status = 'paid'
")->fetch();

// Subscriptions List
$subFilter = trim((string)($_GET['sub_status'] ?? 'all'));
if (!in_array($subFilter, ['all', 'pending', 'active', 'expired', 'rejected', 'suspended'], true)) {
    $subFilter = 'all';
}
$subWhere = $subFilter === 'all' ? '' : 'WHERE s.status = ?';
$subStmt = $pdo->prepare("
    SELECT s.*, p.name AS plan_name, p.price AS plan_price, p.duration_days,
           a.pen_name AS author_name, u.email AS author_email,
           sp.id AS sub_payment_id, sp.amount AS paid_amount, sp.utr_number, sp.payment_date, sp.payment_status, sp.rejection_reason
    FROM author_subscriptions s
    INNER JOIN authors a ON a.id = s.author_id
    INNER JOIN users u ON u.id = a.user_id
    INNER JOIN subscription_plans p ON p.id = s.plan_id
    LEFT JOIN subscription_payments sp ON sp.subscription_id = s.id
    {$subWhere}
    ORDER BY (s.status = 'pending') DESC, s.created_at DESC
");
$subStmt->execute($subFilter === 'all' ? [] : [$subFilter]);
$subscriptions = $subStmt->fetchAll();

// Subscription Plans
$plans = $pdo->query("SELECT * FROM subscription_plans ORDER BY price ASC")->fetchAll();

// Subscription Payment History
$subPayments = $pdo->query("
    SELECT sp.*, p.name AS plan_name, a.pen_name AS author_name, u.email AS author_email
    FROM subscription_payments sp
    INNER JOIN subscription_plans p ON p.id = sp.plan_id
    INNER JOIN authors a ON a.id = sp.author_id
    INNER JOIN users u ON u.id = a.user_id
    ORDER BY sp.payment_date DESC
")->fetchAll();

// Sales by Book (0% Commission)
$salesByBook = $pdo->query("
    SELECT b.title, a.pen_name AS author_name,
           COALESCE(SUM(oi.quantity), 0) AS units_sold,
           COALESCE(SUM(CASE WHEN oi.format_type = 'ebook' THEN oi.quantity ELSE 0 END), 0) AS ebook_units,
           COALESCE(SUM(CASE WHEN oi.format_type = 'physical' THEN oi.quantity ELSE 0 END), 0) AS physical_units,
           COALESCE(SUM(oi.subtotal), 0) AS gross_sales
    FROM order_items oi
    INNER JOIN orders o ON o.id = oi.order_id
    INNER JOIN books b ON b.id = oi.book_id
    INNER JOIN authors a ON a.id = b.author_id
    WHERE o.payment_status = 'paid'
    GROUP BY b.id
    ORDER BY gross_sales DESC
")->fetchAll();

// Sales by Author (0% Commission)
$salesByAuthor = $pdo->query("
    SELECT a.pen_name AS author_name, u.email,
           COUNT(DISTINCT o.id) AS total_orders,
           COALESCE(SUM(oi.quantity), 0) AS units_sold,
           COALESCE(SUM(CASE WHEN oi.format_type = 'ebook' THEN oi.subtotal ELSE 0 END), 0) AS ebook_sales,
           COALESCE(SUM(CASE WHEN oi.format_type = 'physical' THEN oi.subtotal ELSE 0 END), 0) AS physical_sales,
           COALESCE(SUM(oi.subtotal), 0) AS total_sales
    FROM authors a
    INNER JOIN users u ON u.id = a.user_id
    LEFT JOIN books b ON b.author_id = a.id
    LEFT JOIN order_items oi ON oi.book_id = b.id
    LEFT JOIN orders o ON o.id = oi.order_id AND o.payment_status = 'paid'
    GROUP BY a.id
    ORDER BY total_sales DESC
")->fetchAll();

// Order Status & Verification Breakdown
$orderBreakdown = $pdo->query("
    SELECT o.order_number, o.total_amount, o.order_status, o.payment_status, o.created_at,
           u.name AS customer_name,
           p.verification_status, p.payment_method
    FROM orders o
    INNER JOIN users u ON u.id = o.user_id
    LEFT JOIN payments p ON p.order_id = o.id
    ORDER BY o.created_at DESC
    LIMIT 15
")->fetchAll();

$pageTitle = 'Subscription & Business Reports - ' . APP_NAME;
$activeMenu = 'reports';
require_once __DIR__ . '/../includes/dashboard_sidebar.php';
?>

<div class="mb-4">
    <h1 class="h4 fw-bold mb-0">Subscription &amp; Business Reports</h1>
    <p class="small text-muted mb-0">
        BookNest earns revenue exclusively through Author Subscriptions (<strong>0% commission</strong> on author book sales).
    </p>
</div>

<!-- 8 Required KPI Statistics -->
<div class="row g-3 mb-4">
    <div class="col-sm-6 col-xl-3">
        <div class="bn-stat-box">
            <div class="small text-muted">Total Registered Authors</div>
            <div class="bn-stat-value"><?= $totalAuthors ?></div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="bn-stat-box">
            <div class="small text-muted">Active Subscribers</div>
            <div class="bn-stat-value"><?= $activeSubscribers ?></div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="bn-stat-box">
            <div class="small text-muted">Pending Subscriptions</div>
            <div class="bn-stat-value"><?= $pendingSubsCount ?></div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="bn-stat-box">
            <div class="small text-muted">Expired Subscriptions</div>
            <div class="bn-stat-value"><?= $expiredSubsCount ?></div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="bn-stat-box">
            <div class="small text-muted">BookNest Subscription Revenue</div>
            <div class="bn-stat-value"><?= e(format_price($subRevenue)) ?></div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="bn-stat-box">
            <div class="small text-muted">Total Books Sold (Verified)</div>
            <div class="bn-stat-value"><?= (int)$bookStats['total_books_sold'] ?></div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="bn-stat-box">
            <div class="small text-muted">eBook Sales (Author Direct)</div>
            <div class="bn-stat-value"><?= (int)$bookStats['ebook_units'] ?> <span class="fs-6 fw-normal text-muted">(<?= e(format_price($bookStats['ebook_revenue'])) ?>)</span></div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="bn-stat-box">
            <div class="small text-muted">Physical Sales (Author Direct)</div>
            <div class="bn-stat-value"><?= (int)$bookStats['physical_units'] ?> <span class="fs-6 fw-normal text-muted">(<?= e(format_price($bookStats['physical_revenue'])) ?>)</span></div>
        </div>
    </div>
</div>

<!-- Subscription Management Section -->
<div id="subscriptionsSection" class="mb-5">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
        <div>
            <h2 class="h5 fw-bold mb-0">Subscription Management</h2>
            <p class="small text-muted mb-0">Verify author UPI transactions against actual bank records before approving subscriptions.</p>
        </div>
        <div class="btn-group btn-group-sm flex-wrap">
            <a href="?sub_status=all#subscriptionsSection" class="btn <?= $subFilter === 'all' ? 'btn-primary' : 'btn-outline-primary' ?>">All</a>
            <a href="?sub_status=pending#subscriptionsSection" class="btn <?= $subFilter === 'pending' ? 'btn-primary' : 'btn-outline-primary' ?>">Pending (<?= $pendingSubsCount ?>)</a>
            <a href="?sub_status=active#subscriptionsSection" class="btn <?= $subFilter === 'active' ? 'btn-primary' : 'btn-outline-primary' ?>">Active</a>
            <a href="?sub_status=expired#subscriptionsSection" class="btn <?= $subFilter === 'expired' ? 'btn-primary' : 'btn-outline-primary' ?>">Expired</a>
            <a href="?sub_status=rejected#subscriptionsSection" class="btn <?= $subFilter === 'rejected' ? 'btn-primary' : 'btn-outline-primary' ?>">Rejected</a>
            <a href="?sub_status=suspended#subscriptionsSection" class="btn <?= $subFilter === 'suspended' ? 'btn-primary' : 'btn-outline-primary' ?>">Suspended</a>
        </div>
    </div>

    <?php if ($subscriptions): ?>
        <?php foreach ($subscriptions as $sub): ?>
            <div class="bn-form-box mb-3 p-3 p-md-4 <?= $sub['status'] === 'pending' ? 'border-primary' : '' ?>">
                <div class="row g-3 align-items-start">
                    <div class="col-lg-8">
                        <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                            <span class="fw-bold"><?= e($sub['author_name']) ?></span>
                            <span class="small text-muted">(<?= e($sub['author_email']) ?>)</span>
                            <span class="badge bg-<?= e(status_badge_class($sub['status'])) ?>">
                                <?= e(ucfirst($sub['status'])) ?>
                            </span>
                            <?php if ((int)$sub['is_renewal'] === 1): ?>
                                <span class="bn-format-pill">Renewal</span>
                            <?php endif; ?>
                        </div>

                        <div class="row g-2 small mb-2">
                            <div class="col-sm-4">
                                <strong>Plan:</strong> <?= e($sub['plan_name']) ?> (<?= (int)$sub['duration_days'] ?> days)
                            </div>
                            <div class="col-sm-4">
                                <strong>Amount:</strong> <span class="fw-bold"><?= e(format_price($sub['paid_amount'] ?? $sub['plan_price'])) ?></span>
                            </div>
                            <div class="col-sm-4">
                                <strong>Payment Date:</strong> <?= !empty($sub['payment_date']) ? e(date('d M Y, H:i', strtotime($sub['payment_date']))) : '-' ?>
                            </div>
                            <div class="col-sm-4">
                                <strong>UTR:</strong> <code><?= e($sub['utr_number'] ?: '-') ?></code>
                            </div>
                            <div class="col-sm-4">
                                <strong>Start Date:</strong> <?= !empty($sub['start_date']) ? e(date('d M Y', strtotime($sub['start_date']))) : '-' ?>
                            </div>
                            <div class="col-sm-4">
                                <strong>Expiry Date:</strong> <?= !empty($sub['expiry_date']) ? e(date('d M Y', strtotime($sub['expiry_date']))) : '-' ?>
                            </div>
                        </div>

                        <?php if (!empty($sub['rejection_reason'])): ?>
                            <div class="small text-danger mb-2"><strong>Rejection Reason:</strong> <?= e($sub['rejection_reason']) ?></div>
                        <?php elseif (!empty($sub['admin_remarks'])): ?>
                            <div class="small text-muted mb-2"><strong>Admin Note:</strong> <?= e($sub['admin_remarks']) ?></div>
                        <?php endif; ?>

                        <?php if (!empty($sub['sub_payment_id'])): ?>
                            <a href="<?= e(url('view_subscription_proof.php?payment_id=' . (int)$sub['sub_payment_id'])) ?>" target="_blank" class="btn btn-outline-primary btn-sm">
                                <i class="bi bi-image me-1"></i>View Payment Proof
                            </a>
                        <?php endif; ?>
                    </div>

                    <div class="col-lg-4">
                        <form method="POST" action="<?= e(url('admin/reports.php')) ?>" class="p-3 rounded bg-subtle-blue border">
                            <?= csrf_field() ?>
                            <input type="hidden" name="subscription_id" value="<?= (int)$sub['id'] ?>">

                            <label class="form-label small fw-semibold">Admin Remarks / Rejection Reason</label>
                            <textarea name="admin_remarks" rows="2" class="form-control form-control-sm mb-2" placeholder="Remarks or rejection reason..."></textarea>

                            <div class="d-flex flex-wrap gap-2 mb-2">
                                <?php if ($sub['status'] === 'pending'): ?>
                                    <button type="submit" name="action" value="approve_sub" class="btn btn-success btn-sm flex-fill">Approve Subscription</button>
                                    <button type="submit" name="action" value="reject_sub" class="btn btn-danger btn-sm flex-fill">Reject Subscription</button>
                                <?php endif; ?>
                            </div>

                            <?php if (in_array($sub['status'], ['active', 'expired', 'suspended'], true)): ?>
                                <div class="input-group input-group-sm mb-2">
                                    <input type="number" name="extend_days" class="form-control" value="30" min="1" max="3650">
                                    <button type="submit" name="action" value="extend_sub" class="btn btn-outline-primary">Extend Days</button>
                                </div>
                            <?php endif; ?>

                            <?php if ($sub['status'] === 'active'): ?>
                                <button type="submit" name="action" value="suspend_sub" class="btn btn-outline-danger btn-sm w-100" onclick="return confirm('Suspend this author subscription?');">
                                    Suspend Subscription
                                </button>
                            <?php endif; ?>
                        </form>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    <?php else: ?>
        <div class="bn-form-box text-center py-4 text-muted">No subscriptions match this filter.</div>
    <?php endif; ?>
</div>

<!-- Subscription Plans Management Section -->
<div id="plansSection" class="mb-5">
    <h2 class="h5 fw-bold mb-1">Subscription Plans Management</h2>
    <p class="small text-muted mb-3">Edit plan names, prices, duration days, and availability, or add new plans.</p>

    <div class="row g-4">
        <div class="col-lg-8">
            <div class="bn-table-wrap">
                <div class="table-responsive">
                    <table class="table align-middle">
                        <thead>
                            <tr>
                                <th>Plan Name</th>
                                <th>Price (<?= CURRENCY_SYMBOL ?>)</th>
                                <th>Days</th>
                                <th>Description</th>
                                <th>Active</th>
                                <th>Save</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($plans as $pl): ?>
                                <tr>
                                    <form method="POST" action="<?= e(url('admin/reports.php')) ?>">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="update_plan">
                                        <input type="hidden" name="plan_id" value="<?= (int)$pl['id'] ?>">
                                        <td><input type="text" name="name" class="form-control form-control-sm" value="<?= e($pl['name']) ?>" required></td>
                                        <td style="width: 105px;"><input type="number" step="0.01" min="1" name="price" class="form-control form-control-sm" value="<?= e((string)$pl['price']) ?>" required></td>
                                        <td style="width: 85px;"><input type="number" min="1" name="duration_days" class="form-control form-control-sm" value="<?= (int)$pl['duration_days'] ?>" required></td>
                                        <td><input type="text" name="description" class="form-control form-control-sm" value="<?= e($pl['description'] ?? '') ?>"></td>
                                        <td class="text-center"><input type="checkbox" name="is_active" value="1" class="form-check-input" <?= (int)$pl['is_active'] === 1 ? 'checked' : '' ?>></td>
                                        <td><button type="submit" class="btn btn-primary btn-sm">Update</button></td>
                                    </form>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <div class="col-lg-4">
            <div class="bn-form-box">
                <h3 class="h6 fw-semibold mb-3">Add New Plan</h3>
                <form method="POST" action="<?= e(url('admin/reports.php')) ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="create_plan">
                    <div class="mb-2">
                        <label class="form-label small fw-semibold">Plan Name *</label>
                        <input type="text" name="name" class="form-control form-control-sm" placeholder="e.g., Half-Yearly Plan" required>
                    </div>
                    <div class="row g-2 mb-2">
                        <div class="col-6">
                            <label class="form-label small fw-semibold">Price (<?= CURRENCY_SYMBOL ?>) *</label>
                            <input type="number" step="0.01" min="1" name="price" class="form-control form-control-sm" required>
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-semibold">Duration (Days) *</label>
                            <input type="number" min="1" name="duration_days" class="form-control form-control-sm" required>
                        </div>
                    </div>
                    <div class="mb-2">
                        <label class="form-label small fw-semibold">Description</label>
                        <input type="text" name="description" class="form-control form-control-sm">
                    </div>
                    <div class="form-check mb-3">
                        <input type="checkbox" id="newPlanActive" name="is_active" value="1" class="form-check-input" checked>
                        <label for="newPlanActive" class="form-check-label small">Available to Authors</label>
                    </div>
                    <button type="submit" class="btn btn-primary btn-sm w-100">Create Plan</button>
                </form>
            </div>
        </div>
    </div>
</div>

<!-- Subscription Payment History -->
<div class="bn-table-wrap mb-5">
    <div class="p-3 border-bottom">
        <h2 class="h6 fw-semibold mb-0">Subscription Payment History (BookNest Revenue)</h2>
    </div>
    <div class="table-responsive">
        <table class="table align-middle">
            <thead>
                <tr>
                    <th>Author</th>
                    <th>Plan</th>
                    <th>Amount</th>
                    <th>UTR</th>
                    <th>Payment Date</th>
                    <th>Status</th>
                    <th>Proof</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($subPayments): ?>
                    <?php foreach ($subPayments as $sp): ?>
                        <tr>
                            <td class="small">
                                <div class="fw-semibold"><?= e($sp['author_name']) ?></div>
                                <div class="text-muted"><?= e($sp['author_email']) ?></div>
                            </td>
                            <td class="small"><?= e($sp['plan_name']) ?></td>
                            <td class="fw-semibold"><?= e(format_price($sp['amount'])) ?></td>
                            <td><code><?= e($sp['utr_number']) ?></code></td>
                            <td class="small text-muted"><?= e(date('d M Y, H:i', strtotime($sp['payment_date']))) ?></td>
                            <td>
                                <span class="badge bg-<?= e(status_badge_class($sp['payment_status'])) ?>">
                                    <?= e(ucfirst($sp['payment_status'])) ?>
                                </span>
                                <?php if (!empty($sp['rejection_reason'])): ?>
                                    <div class="small text-danger"><?= e($sp['rejection_reason']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if (($sp['payment_method'] ?? '') === 'cashfree_sandbox'): ?>
                                    <span class="badge bg-info">Cashfree</span>
                                <?php else: ?>
                                    <a href="<?= e(url('view_subscription_proof.php?payment_id=' . (int)$sp['id'])) ?>" target="_blank" class="btn btn-outline-primary btn-sm">View</a>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr><td colspan="7" class="text-center text-muted py-4">No subscription payments yet.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Sales Reports (0% Commission — Separate from Subscription Revenue) -->
<div class="mb-3">
    <h2 class="h5 fw-bold mb-1">Book Sales Analytics (0% Commission)</h2>
    <p class="small text-muted mb-0">
        Total Verified Orders: <strong><?= (int)$bookStats['total_orders'] ?></strong> &bull;
        Author Direct Book Sales Volume: <strong><?= e(format_price((float)$bookStats['ebook_revenue'] + (float)$bookStats['physical_revenue'])) ?></strong>
        (goes 100% directly to Authors; BookNest Subscription Revenue: <strong><?= e(format_price($subRevenue)) ?></strong>).
    </p>
</div>

<div class="row g-4 mb-4">
    <div class="col-lg-6">
        <div class="bn-table-wrap">
            <div class="p-3 border-bottom">
                <h3 class="h6 fw-semibold mb-0">Sales by Book</h3>
            </div>
            <div class="table-responsive">
                <table class="table align-middle">
                    <thead>
                        <tr>
                            <th>Book</th>
                            <th>eBook</th>
                            <th>Physical</th>
                            <th>Total Units</th>
                            <th>Direct Sales</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if ($salesByBook): ?>
                            <?php foreach ($salesByBook as $sb): ?>
                                <tr>
                                    <td class="small">
                                        <div class="fw-semibold"><?= e($sb['title']) ?></div>
                                        <div class="text-muted">by <?= e($sb['author_name']) ?></div>
                                    </td>
                                    <td class="small"><?= (int)$sb['ebook_units'] ?></td>
                                    <td class="small"><?= (int)$sb['physical_units'] ?></td>
                                    <td class="fw-semibold"><?= (int)$sb['units_sold'] ?></td>
                                    <td class="fw-semibold text-success"><?= e(format_price($sb['gross_sales'])) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr><td colspan="5" class="text-center text-muted py-4">No verified book sales yet.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="col-lg-6">
        <div class="bn-table-wrap">
            <div class="p-3 border-bottom">
                <h3 class="h6 fw-semibold mb-0">Sales by Author (0% Commission)</h3>
            </div>
            <div class="table-responsive">
                <table class="table align-middle">
                    <thead>
                        <tr>
                            <th>Author</th>
                            <th>Orders</th>
                            <th>Units</th>
                            <th>eBook</th>
                            <th>Physical</th>
                            <th>Total (100%)</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($salesByAuthor as $sa): ?>
                            <tr>
                                <td class="small">
                                    <div class="fw-semibold"><?= e($sa['author_name']) ?></div>
                                    <div class="text-muted"><?= e($sa['email']) ?></div>
                                </td>
                                <td><?= (int)$sa['total_orders'] ?></td>
                                <td><?= (int)$sa['units_sold'] ?></td>
                                <td class="small"><?= e(format_price($sa['ebook_sales'])) ?></td>
                                <td class="small"><?= e(format_price($sa['physical_sales'])) ?></td>
                                <td class="fw-semibold text-success"><?= e(format_price($sa['total_sales'])) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<!-- Order Status & Payment Verification Overview -->
<div class="bn-table-wrap">
    <div class="p-3 border-bottom">
        <h3 class="h6 fw-semibold mb-0">Recent Orders &amp; Payment Verification Status</h3>
    </div>
    <div class="table-responsive">
        <table class="table align-middle">
            <thead>
                <tr>
                    <th>Order #</th>
                    <th>Customer</th>
                    <th>Amount</th>
                    <th>Order Status</th>
                    <th>Payment Verification</th>
                    <th>Date</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($orderBreakdown): ?>
                    <?php foreach ($orderBreakdown as $ob): ?>
                        <tr>
                            <td class="small fw-semibold"><?= e($ob['order_number']) ?></td>
                            <td class="small"><?= e($ob['customer_name']) ?></td>
                            <td><?= e(format_price($ob['total_amount'])) ?></td>
                            <td><span class="badge bg-<?= e(status_badge_class($ob['order_status'])) ?>"><?= e(status_label($ob['order_status'])) ?></span></td>
                            <td><span class="badge bg-<?= e(status_badge_class($ob['verification_status'] ?: $ob['payment_status'])) ?>"><?= e(status_label($ob['verification_status'] ?: $ob['payment_status'])) ?></span></td>
                            <td class="small text-muted"><?= e(date('d M Y', strtotime($ob['created_at']))) ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr><td colspan="6" class="text-center text-muted py-4">No orders yet.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/dashboard_footer.php'; ?>
