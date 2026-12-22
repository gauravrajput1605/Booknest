<?php
require_once __DIR__ . '/../includes/init.php';

$user = require_role('admin');
$pdo = get_db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $orderId = (int)($_POST['order_id'] ?? 0);
    $newStatus = trim((string)($_POST['order_status'] ?? ''));

    $allowed = ['placed', 'processing', 'shipped', 'delivered', 'completed', 'cancelled'];
    if ($orderId > 0 && in_array($newStatus, $allowed, true)) {
        // PHYSICAL BOOK RULE: Block processing/shipping/delivery until Author approves physical items
        if (in_array($newStatus, ['processing', 'shipped', 'delivered', 'completed'], true)) {
            $unapprovedStmt = $pdo->prepare("
                SELECT COUNT(*)
                FROM order_items
                WHERE order_id = ? AND format_type = 'physical' AND author_approval_status != 'approved'
            ");
            $unapprovedStmt->execute([$orderId]);
            if ((int)$unapprovedStmt->fetchColumn() > 0) {
                set_flash('danger', 'Physical Book Rule: Author approval is compulsory before processing or shipping physical books.');
                redirect(url('admin/orders.php'));
            }
        }

        $upd = $pdo->prepare("UPDATE orders SET order_status = ? WHERE id = ?");
        $upd->execute([$newStatus, $orderId]);

        // If a Cash on Delivery order is marked delivered/completed, mark payment collected
        if (in_array($newStatus, ['delivered', 'completed'], true)) {
            $payStmt = $pdo->prepare("SELECT id, payment_method, status FROM payments WHERE order_id = ? LIMIT 1");
            $payStmt->execute([$orderId]);
            $payRow = $payStmt->fetch();
            if ($payRow && $payRow['payment_method'] === 'cod' && $payRow['status'] !== 'success') {
                $pdo->prepare("UPDATE orders SET payment_status = 'paid' WHERE id = ?")->execute([$orderId]);
                $pdo->prepare("
                    UPDATE payments
                    SET status = 'success', verification_status = 'verified', verified_by = ?, verified_at = NOW(), paid_at = NOW(),
                        verification_remarks = 'Cash collected on delivery (0% commission)'
                    WHERE id = ?
                ")->execute([$user['id'], $payRow['id']]);
                log_payment_audit($pdo, (int)$payRow['id'], $orderId, (int)$user['id'], 'admin', 'cod_payment_collected', 'COD cash collected upon delivery for Order #' . $orderId);
            }

            if ($newStatus === 'delivered') {
                $shipUpd = $pdo->prepare("UPDATE order_shipments SET shipping_status = 'delivered', delivered_at = COALESCE(delivered_at, NOW()) WHERE order_id = ? AND shipping_status != 'delivered'");
                $shipUpd->execute([$orderId]);
                $ordInfo = $pdo->prepare("SELECT user_id, order_number FROM orders WHERE id = ? LIMIT 1");
                $ordInfo->execute([$orderId]);
                $oRow = $ordInfo->fetch();
                if ($oRow) {
                    create_booknest_notification(
                        $pdo,
                        (int)$oRow['user_id'],
                        $orderId,
                        null,
                        'order_delivered',
                        'Order Delivered',
                        'Your order #' . $oRow['order_number'] . ' has been confirmed delivered.'
                    );
                }
            }
        }

        set_flash('success', 'Order status updated to ' . ucfirst($newStatus) . '.');
    }
    redirect(url('admin/orders.php'));
}

$orders = $pdo->query("
    SELECT o.*, u.name AS customer_name, u.email AS customer_email,
           p.id AS payment_id, p.utr_number, p.verification_status, p.is_suspicious,
           SUM(CASE WHEN oi.format_type = 'physical' THEN 1 ELSE 0 END) AS physical_count,
           SUM(CASE WHEN oi.format_type = 'physical' AND oi.author_approval_status = 'pending_author' THEN 1 ELSE 0 END) AS pending_author_count,
           SUM(CASE WHEN oi.format_type = 'physical' AND oi.author_approval_status = 'rejected' THEN 1 ELSE 0 END) AS rejected_author_count,
           GROUP_CONCAT(CONCAT(b.title, ' (', oi.format_type, ' x', oi.quantity, ')') SEPARATOR '; ') AS items_summary
    FROM orders o
    INNER JOIN users u ON u.id = o.user_id
    LEFT JOIN payments p ON p.order_id = o.id
    LEFT JOIN order_items oi ON oi.order_id = o.id
    LEFT JOIN books b ON b.id = oi.book_id
    GROUP BY o.id
    ORDER BY o.created_at DESC
")->fetchAll();

$pageTitle = 'Manage Orders - ' . APP_NAME;
$activeMenu = 'orders';
require_once __DIR__ . '/../includes/dashboard_sidebar.php';
?>

<div class="mb-4">
    <h1 class="h4 fw-bold mb-0">Customer Orders</h1>
    <p class="small text-muted mb-0">Physical book orders require Author approval before processing and shipping.</p>
</div>

<div class="bn-table-wrap">
    <div class="table-responsive">
        <table class="table align-middle">
            <thead>
                <tr>
                    <th>Order #</th>
                    <th>Customer &amp; Shipping</th>
                    <th>Items</th>
                    <th>Total &amp; UTR</th>
                    <th>Verification</th>
                    <th>Order Status</th>
                    <th>Update</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($orders): ?>
                    <?php foreach ($orders as $ord): ?>
                        <?php $awaitingAuthor = ((int)$ord['physical_count'] > 0 && ((int)$ord['pending_author_count'] > 0 || (int)$ord['rejected_author_count'] > 0)); ?>
                        <tr>
                            <td>
                                <div class="fw-semibold small"><?= e($ord['order_number']) ?></div>
                                <div class="small text-muted"><?= e(date('d M Y', strtotime($ord['created_at']))) ?></div>
                            </td>
                            <td class="small">
                                <div class="fw-semibold"><?= e($ord['customer_name']) ?></div>
                                <div class="text-muted"><?= e($ord['customer_email']) ?></div>
                                <?php if (!empty($ord['shipping_address'])): ?>
                                    <div class="text-muted mt-1">
                                        <?= e($ord['shipping_address']) ?>, <?= e($ord['shipping_city']) ?> - <?= e($ord['shipping_pincode']) ?>
                                    </div>
                                <?php endif; ?>
                            </td>
                            <td class="small" style="max-width: 220px;"><?= e($ord['items_summary']) ?></td>
                            <td class="small">
                                <div class="fw-semibold"><?= e(format_price($ord['total_amount'])) ?></div>
                                <?php if (!empty($ord['utr_number'])): ?>
                                    <div class="text-muted">UTR: <code><?= e($ord['utr_number']) ?></code></div>
                                <?php endif; ?>
                            </td>
                            <td class="small">
                                <span class="badge bg-<?= e(status_badge_class($ord['verification_status'] ?: $ord['payment_status'])) ?>">
                                    <?= e(status_label($ord['verification_status'] ?: $ord['payment_status'])) ?>
                                </span>
                                <?php if ((int)$ord['pending_author_count'] > 0): ?>
                                    <div class="text-primary fw-semibold mt-1">Awaiting Author Approval</div>
                                <?php endif; ?>
                                <?php if (!empty($ord['payment_id'])): ?>
                                    <div class="mt-1">
                                        <a href="<?= e(url('admin/payments.php')) ?>" class="small text-decoration-none">Review Proof</a>
                                    </div>
                                <?php endif; ?>
                            </td>
                            <form method="POST" action="<?= e(url('admin/orders.php')) ?>">
                                <?= csrf_field() ?>
                                <input type="hidden" name="order_id" value="<?= (int)$ord['id'] ?>">
                                <td style="width: 150px;">
                                    <select name="order_status" class="form-select form-select-sm">
                                        <?php foreach (['placed', 'processing', 'shipped', 'delivered', 'completed', 'cancelled'] as $st): ?>
                                            <option value="<?= $st ?>"
                                                    <?= $ord['order_status'] === $st ? 'selected' : '' ?>
                                                    <?= ($awaitingAuthor && in_array($st, ['processing', 'shipped', 'delivered', 'completed'], true)) ? 'disabled' : '' ?>>
                                                <?= ucfirst($st) ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </td>
                                <td>
                                    <button type="submit" class="btn btn-primary btn-sm">Save</button>
                                </td>
                            </form>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr>
                        <td colspan="7" class="text-center text-muted py-4">No orders placed yet.</td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/dashboard_footer.php'; ?>
