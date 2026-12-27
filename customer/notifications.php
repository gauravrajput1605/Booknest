<?php
require_once __DIR__ . '/../includes/init.php';

$user = require_role('customer');
$pdo = get_db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = trim((string)($_POST['action'] ?? ''));

    if ($action === 'mark_all_read') {
        $pdo->prepare("UPDATE notifications SET is_read = 1 WHERE user_id = ?")->execute([$user['id']]);
        set_flash('success', 'All notifications marked as read.');
    } elseif ($action === 'mark_read') {
        $nid = (int)($_POST['notification_id'] ?? 0);
        if ($nid > 0) {
            $pdo->prepare("UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ?")->execute([$nid, $user['id']]);
        }
    }
    redirect(url('customer/notifications.php'));
}

$stmt = $pdo->prepare("
    SELECT n.*, o.order_number,
           os.id AS shipment_id, os.consignment_number, os.tracking_url
    FROM notifications n
    LEFT JOIN orders o ON o.id = n.order_id
    LEFT JOIN order_shipments os ON os.order_item_id = n.order_item_id
    WHERE n.user_id = ?
    ORDER BY n.created_at DESC, n.id DESC
");
$stmt->execute([$user['id']]);
$notifications = $stmt->fetchAll();

$pageTitle = 'Notifications - ' . APP_NAME;
$activeMenu = 'notifications';
require_once __DIR__ . '/../includes/dashboard_sidebar.php';
?>

<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4">
    <div>
        <h1 class="h4 fw-bold mb-0">BookNest Notifications</h1>
        <p class="small text-muted mb-0">Order acceptance, Blue Dart dispatch, tracking updates, and delivery confirmations.</p>
    </div>
    <?php if ($notifications): ?>
        <form method="POST" action="<?= e(url('customer/notifications.php')) ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="mark_all_read">
            <button type="submit" class="btn btn-outline-primary btn-sm">Mark All Read</button>
        </form>
    <?php endif; ?>
</div>

<div class="alert alert-info small mb-4">
    <strong><i class="bi bi-info-circle me-1"></i>About Tracking &amp; Alerts:</strong>
    BookNest provides in-app order and tracking notifications here. You can track dispatched physical book parcels directly on Blue Dart using your AWB tracking number.
</div>

<?php if ($notifications): ?>
    <div class="d-flex flex-column gap-3">
        <?php foreach ($notifications as $n): ?>
            <div class="bn-form-box p-3 <?= (int)$n['is_read'] === 0 ? 'border-primary bg-subtle-blue' : '' ?>">
                <div class="d-flex justify-content-between align-items-start flex-wrap gap-2">
                    <div>
                        <div class="d-flex align-items-center gap-2 mb-1">
                            <span class="bn-format-pill"><?= e(status_label($n['event_type'])) ?></span>
                            <span class="fw-semibold"><?= e($n['title']) ?></span>
                            <?php if ((int)$n['is_read'] === 0): ?>
                                <span class="badge bg-primary">New</span>
                            <?php endif; ?>
                        </div>
                        <p class="small mb-2"><?= e($n['message']) ?></p>
                        <div class="d-flex flex-wrap gap-2 align-items-center">
                            <span class="small text-muted"><?= e(date('d M Y, h:i A', strtotime($n['created_at']))) ?></span>
                            <?php if (!empty($n['order_id'])): ?>
                                <a href="<?= e(url('customer/orders.php')) ?>" class="btn btn-outline-primary btn-sm">View Order</a>
                            <?php endif; ?>
                            <?php if (!empty($n['consignment_number'])): ?>
                                <a href="<?= e(!empty($n['tracking_url']) ? $n['tracking_url'] : BLUE_DART_TRACKING_URL) ?>" target="_blank" rel="noopener noreferrer" class="btn btn-primary btn-sm">
                                    <i class="bi bi-box-arrow-up-right me-1"></i>Track My Order
                                </a>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php if ((int)$n['is_read'] === 0): ?>
                        <form method="POST" action="<?= e(url('customer/notifications.php')) ?>">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="mark_read">
                            <input type="hidden" name="notification_id" value="<?= (int)$n['id'] ?>">
                            <button type="submit" class="btn btn-outline-secondary btn-sm">Mark Read</button>
                        </form>
                    <?php endif; ?>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
<?php else: ?>
    <div class="bn-form-box text-center py-5 text-muted">
        No notifications yet.
    </div>
<?php endif; ?>

<?php require_once __DIR__ . '/../includes/dashboard_footer.php'; ?>
