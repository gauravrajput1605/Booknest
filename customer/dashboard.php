<?php
require_once __DIR__ . '/../includes/init.php';

$user = require_role('customer');
$pdo = get_db();

$totalOrdersStmt = $pdo->prepare("SELECT COUNT(*) FROM orders WHERE user_id = ?");
$totalOrdersStmt->execute([$user['id']]);
$totalOrders = (int)$totalOrdersStmt->fetchColumn();

$totalSpentStmt = $pdo->prepare("SELECT COALESCE(SUM(total_amount), 0) FROM orders WHERE user_id = ? AND payment_status IN ('paid', 'proof_submitted')");
$totalSpentStmt->execute([$user['id']]);
$totalSpent = (float)$totalSpentStmt->fetchColumn();

$ebooksCountStmt = $pdo->prepare("
    SELECT COUNT(DISTINCT oi.book_id)
    FROM order_items oi
    INNER JOIN orders o ON o.id = oi.order_id
    LEFT JOIN payments p ON p.order_id = o.id
    WHERE o.user_id = ? AND oi.format_type = 'ebook' AND oi.ebook_access = 'unlocked' AND COALESCE(p.verification_status, 'verified') != 'rejected'
");
$ebooksCountStmt->execute([$user['id']]);
$ebooksCount = (int)$ebooksCountStmt->fetchColumn();

$cartCount = get_cart_count($pdo, (int)$user['id']);
$unreadNotifs = get_unread_notifications_count($pdo, (int)$user['id']);

$recentStmt = $pdo->prepare("
    SELECT o.*, p.transaction_id
    FROM orders o
    LEFT JOIN payments p ON p.order_id = o.id
    WHERE o.user_id = ?
    ORDER BY o.created_at DESC
    LIMIT 5
");
$recentStmt->execute([$user['id']]);
$recentOrders = $recentStmt->fetchAll();

$pageTitle = 'Customer Dashboard - ' . APP_NAME;
$activeMenu = 'dashboard';
require_once __DIR__ . '/../includes/dashboard_sidebar.php';
?>

<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4">
    <div>
        <h1 class="h4 fw-bold mb-0">Customer Dashboard</h1>
        <p class="small text-muted mb-0">Welcome back, <?= e($user['name']) ?>. Manage your orders, cart, and eBooks.</p>
    </div>
    <div class="d-flex gap-2">
        <a href="<?= e(url('customer/notifications.php')) ?>" class="btn btn-outline-primary btn-sm">
            <i class="bi bi-bell me-1"></i>Notifications<?= $unreadNotifs > 0 ? ' (' . $unreadNotifs . ')' : '' ?>
        </a>
        <a href="<?= e(url('books.php')) ?>" class="btn btn-primary btn-sm">
            <i class="bi bi-book me-1"></i>Browse Bookstore
        </a>
    </div>
</div>

<?php if ($unreadNotifs > 0): ?>
    <div class="alert alert-info d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4 small">
        <div>
            <i class="bi bi-bell me-1"></i>
            You have <strong><?= $unreadNotifs ?></strong> unread BookNest order / shipping <?= $unreadNotifs === 1 ? 'notification' : 'notifications' ?>.
        </div>
        <a href="<?= e(url('customer/notifications.php')) ?>" class="btn btn-primary btn-sm">View Notifications</a>
    </div>
<?php endif; ?>

<div class="row g-3 mb-4">
    <div class="col-sm-6 col-xl-3">
        <div class="bn-stat-box">
            <div class="small text-muted">Total Orders</div>
            <div class="bn-stat-value"><?= $totalOrders ?></div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="bn-stat-box">
            <div class="small text-muted">Purchased eBooks</div>
            <div class="bn-stat-value"><?= $ebooksCount ?></div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="bn-stat-box">
            <div class="small text-muted">Items in Cart</div>
            <div class="bn-stat-value"><?= $cartCount ?></div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="bn-stat-box">
            <div class="small text-muted">Total Spent</div>
            <div class="bn-stat-value"><?= e(format_price($totalSpent)) ?></div>
        </div>
    </div>
</div>

<div class="bn-table-wrap">
    <div class="p-3 border-bottom d-flex justify-content-between align-items-center">
        <h2 class="h6 fw-semibold mb-0">Recent Orders</h2>
        <a href="<?= e(url('customer/orders.php')) ?>" class="small text-decoration-none">View All Orders</a>
    </div>
    <div class="table-responsive">
        <table class="table align-middle">
            <thead>
                <tr>
                    <th>Order #</th>
                    <th>Date</th>
                    <th>Amount</th>
                    <th>Payment</th>
                    <th>Order Status</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($recentOrders): ?>
                    <?php foreach ($recentOrders as $order): ?>
                        <tr>
                            <td class="fw-semibold"><?= e($order['order_number']) ?></td>
                            <td class="small text-muted"><?= e(date('d M Y', strtotime($order['created_at']))) ?></td>
                            <td><?= e(format_price($order['total_amount'])) ?></td>
                            <td>
                                <span class="badge bg-<?= e(status_badge_class($order['payment_status'])) ?>">
                                    <?= e(status_label($order['payment_status'])) ?>
                                </span>
                            </td>
                            <td>
                                <span class="badge bg-<?= e(status_badge_class($order['order_status'])) ?>">
                                    <?= e(ucfirst($order['order_status'])) ?>
                                </span>
                            </td>
                            <td>
                                <a href="<?= e(url('customer/orders.php')) ?>" class="btn btn-outline-primary btn-sm">Details</a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr>
                        <td colspan="6" class="text-center text-muted py-4">You have not placed any orders yet.</td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/dashboard_footer.php'; ?>
