<?php
require_once __DIR__ . '/../includes/init.php';

$user = require_role('admin');
$pdo = get_db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = trim((string)($_POST['action'] ?? ''));
    $shipmentId = (int)($_POST['shipment_id'] ?? 0);

    if ($shipmentId > 0 && in_array($action, ['approve_correction', 'reject_correction', 'confirm_delivered'], true)) {
        try {
            $pdo->beginTransaction();

            $sStmt = $pdo->prepare("
                SELECT s.*, o.order_number, o.user_id AS customer_id, b.title AS book_title
                FROM order_shipments s
                INNER JOIN orders o ON o.id = s.order_id
                INNER JOIN order_items oi ON oi.id = s.order_item_id
                INNER JOIN books b ON b.id = oi.book_id
                WHERE s.id = ?
                FOR UPDATE
            ");
            $sStmt->execute([$shipmentId]);
            $ship = $sStmt->fetch();

            if (!$ship) {
                throw new RuntimeException('Shipment record not found.');
            }

            if ($action === 'approve_correction') {
                $pdo->prepare("
                    UPDATE order_shipments
                    SET is_locked = 0, correction_status = 'approved',
                        correction_unlocked_by = ?, correction_unlocked_at = NOW()
                    WHERE id = ?
                ")->execute([$user['id'], $shipmentId]);
                set_flash('success', 'Unlocked tracking number for Shipment #' . $shipmentId . ' so the Author can submit a one-time correction.');
            } elseif ($action === 'reject_correction') {
                $pdo->prepare("
                    UPDATE order_shipments
                    SET is_locked = 1, correction_requested = 0, correction_status = 'rejected'
                    WHERE id = ?
                ")->execute([$shipmentId]);
                set_flash('info', 'Tracking correction request rejected.');
            } elseif ($action === 'confirm_delivered') {
                if ($ship['shipping_status'] !== 'delivered') {
                    $pdo->prepare("
                        UPDATE order_shipments
                        SET shipping_status = 'delivered', delivered_at = NOW()
                        WHERE id = ?
                    ")->execute([$shipmentId]);

                    $remStmt = $pdo->prepare("
                        SELECT COUNT(*)
                        FROM order_items oi
                        LEFT JOIN order_shipments os ON os.order_item_id = oi.id
                        WHERE oi.order_id = ? AND oi.format_type = 'physical' AND COALESCE(os.shipping_status, 'pending') != 'delivered'
                    ");
                    $remStmt->execute([$ship['order_id']]);
                    if ((int)$remStmt->fetchColumn() === 0) {
                        $pdo->prepare("UPDATE orders SET order_status = 'delivered' WHERE id = ?")->execute([$ship['order_id']]);
                        $payStmt = $pdo->prepare("SELECT id, payment_method, status FROM payments WHERE order_id = ? LIMIT 1");
                        $payStmt->execute([$ship['order_id']]);
                        $payRow = $payStmt->fetch();
                        if ($payRow && $payRow['payment_method'] === 'cod' && $payRow['status'] !== 'success') {
                            $pdo->prepare("UPDATE orders SET payment_status = 'paid' WHERE id = ?")->execute([$ship['order_id']]);
                            $pdo->prepare("
                                UPDATE payments
                                SET status = 'success', verification_status = 'verified', verified_by = ?, verified_at = NOW(), paid_at = NOW(),
                                    verification_remarks = 'Cash collected on delivery'
                                WHERE id = ?
                            ")->execute([$user['id'], $payRow['id']]);
                            log_payment_audit($pdo, (int)$payRow['id'], (int)$ship['order_id'], (int)$user['id'], 'admin', 'cod_payment_collected', 'COD cash collected on confirmed delivery for Order #' . $ship['order_number']);
                        }
                    }

                    create_booknest_notification(
                        $pdo,
                        (int)$ship['customer_id'],
                        (int)$ship['order_id'],
                        (int)$ship['order_item_id'],
                        'order_delivered',
                        'Order Delivered',
                        'Your physical book "' . $ship['book_title'] . '" (Order #' . $ship['order_number'] . ', Consignment ' . $ship['consignment_number'] . ') has been confirmed delivered.'
                    );
                }
                set_flash('success', 'Shipment #' . $shipmentId . ' marked as Delivered and customer notified.');
            }

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            set_flash('danger', $e->getMessage());
        }
    }
    redirect(url('admin/shipping.php'));
}

$filter = trim((string)($_GET['filter'] ?? 'all'));
if (!in_array($filter, ['all', 'shipped', 'delivered', 'corrections'], true)) {
    $filter = 'all';
}

$where = '';
if ($filter === 'shipped') {
    $where = "WHERE s.shipping_status = 'shipped'";
} elseif ($filter === 'delivered') {
    $where = "WHERE s.shipping_status = 'delivered'";
} elseif ($filter === 'corrections') {
    $where = "WHERE s.correction_status = 'pending_admin'";
}

$sql = "
    SELECT s.*, o.order_number, u.name AS customer_name,
           a.pen_name AS author_name, b.title AS book_title
    FROM order_shipments s
    INNER JOIN orders o ON o.id = s.order_id
    INNER JOIN users u ON u.id = o.user_id
    INNER JOIN authors a ON a.id = s.author_id
    INNER JOIN order_items oi ON oi.id = s.order_item_id
    INNER JOIN books b ON b.id = oi.book_id
    {$where}
    ORDER BY (s.correction_status = 'pending_admin') DESC, s.dispatch_date DESC, s.id DESC
";
$shipments = $pdo->query($sql)->fetchAll();

$pendingCorr = (int)$pdo->query("SELECT COUNT(*) FROM order_shipments WHERE correction_status = 'pending_admin'")->fetchColumn();

$pageTitle = 'Blue Dart Shipments - ' . APP_NAME;
$activeMenu = 'shipping';
require_once __DIR__ . '/../includes/dashboard_sidebar.php';
?>

<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4">
    <div>
        <h1 class="h4 fw-bold mb-0">Blue Dart Parcel Shipments</h1>
        <p class="small text-muted mb-0">Monitor author-dispatched Blue Dart parcels, AWB tracking numbers, receipts, and correction requests.</p>
    </div>
    <div class="btn-group btn-group-sm">
        <a href="?filter=all" class="btn <?= $filter === 'all' ? 'btn-primary' : 'btn-outline-primary' ?>">All</a>
        <a href="?filter=shipped" class="btn <?= $filter === 'shipped' ? 'btn-primary' : 'btn-outline-primary' ?>">Shipped</a>
        <a href="?filter=delivered" class="btn <?= $filter === 'delivered' ? 'btn-primary' : 'btn-outline-primary' ?>">Delivered</a>
        <a href="?filter=corrections" class="btn <?= $filter === 'corrections' ? 'btn-primary' : 'btn-outline-primary' ?>">Corrections (<?= $pendingCorr ?>)</a>
    </div>
</div>

<div class="bn-table-wrap">
    <div class="table-responsive">
        <table class="table align-middle">
            <thead>
                <tr>
                    <th>Order ID</th>
                    <th>Author &amp; Book</th>
                    <th>Consignment No</th>
                    <th>Dispatch Date</th>
                    <th>Receipt Image</th>
                    <th>Shipping Status</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($shipments): ?>
                    <?php foreach ($shipments as $sh): ?>
                        <tr>
                            <td class="small">
                                <div class="fw-semibold">#<?= e($sh['order_number']) ?></div>
                                <div class="text-muted"><?= e($sh['customer_name']) ?></div>
                            </td>
                            <td class="small">
                                <div class="fw-semibold"><?= e($sh['author_name']) ?></div>
                                <div class="text-muted"><?= e($sh['book_title']) ?></div>
                            </td>
                            <td class="small">
                                <code><?= e($sh['consignment_number']) ?></code>
                                <div class="text-muted"><?= e($sh['courier_service']) ?></div>
                                <?php if (!empty($sh['shipping_notes'])): ?>
                                    <div class="text-muted mt-1" style="max-width: 240px; white-space: normal;"><?= nl2br(e($sh['shipping_notes'])) ?></div>
                                <?php endif; ?>
                                <?php if ($sh['correction_status'] === 'pending_admin'): ?>
                                    <div class="text-primary fw-semibold mt-1">Correction requested: <?= e($sh['correction_reason']) ?></div>
                                <?php elseif ((int)$sh['is_locked'] === 0): ?>
                                    <div class="text-info fw-semibold mt-1">Unlocked for Author Edit</div>
                                <?php endif; ?>
                            </td>
                            <td class="small"><?= e(date('d M Y', strtotime($sh['dispatch_date']))) ?></td>
                            <td>
                                <?php if (!empty($sh['receipt_image'])): ?>
                                    <a href="<?= e(url('view_shipping_receipt.php?shipment_id=' . (int)$sh['id'])) ?>" target="_blank" class="btn btn-outline-primary btn-sm">
                                        <i class="bi bi-receipt me-1"></i>Receipt
                                    </a>
                                <?php else: ?>
                                    <span class="small text-muted">N/A</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <span class="badge bg-<?= e(status_badge_class($sh['shipping_status'])) ?>">
                                    <?= e(ucfirst($sh['shipping_status'])) ?>
                                </span>
                            </td>
                            <td class="text-nowrap">
                                <div class="d-flex flex-wrap gap-1">
                                    <a href="<?= e(!empty($sh['tracking_url']) ? $sh['tracking_url'] : BLUE_DART_TRACKING_URL) ?>" target="_blank" rel="noopener noreferrer" class="btn btn-outline-secondary btn-sm">Track</a>
                                    <?php if ($sh['shipping_status'] === 'shipped'): ?>
                                        <form method="POST" action="<?= e(url('admin/shipping.php')) ?>" class="d-inline">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="shipment_id" value="<?= (int)$sh['id'] ?>">
                                            <button type="submit" name="action" value="confirm_delivered" class="btn btn-success btn-sm">Mark Delivered</button>
                                        </form>
                                    <?php endif; ?>
                                    <?php if ($sh['correction_status'] === 'pending_admin'): ?>
                                        <form method="POST" action="<?= e(url('admin/shipping.php')) ?>" class="d-inline">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="shipment_id" value="<?= (int)$sh['id'] ?>">
                                            <button type="submit" name="action" value="approve_correction" class="btn btn-primary btn-sm">Unlock</button>
                                            <button type="submit" name="action" value="reject_correction" class="btn btn-outline-danger btn-sm">Deny</button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr><td colspan="7" class="text-center text-muted py-4">No Blue Dart shipments found.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/dashboard_footer.php'; ?>
