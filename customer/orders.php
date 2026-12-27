<?php
require_once __DIR__ . '/../includes/init.php';

$user = require_role('customer');
$pdo = get_db();

$ordersStmt = $pdo->prepare("
    SELECT o.*,
           p.id AS payment_id, p.payment_gateway, p.transaction_id, p.utr_number, p.payment_method,
           p.verification_status, p.screenshot_path, p.is_suspicious, p.verification_remarks,
           dps.session_token AS demo_session_token, dps.status AS demo_session_status,
           co.merchant_order_id AS cf_merchant_order_id, co.cf_order_id, co.order_status AS cf_order_status
    FROM orders o
    LEFT JOIN payments p ON p.order_id = o.id
    LEFT JOIN demo_payment_sessions dps ON dps.order_id = o.id
    LEFT JOIN cashfree_orders co ON co.order_id = o.id
    WHERE o.user_id = ?
    ORDER BY o.created_at DESC
");
$ordersStmt->execute([$user['id']]);
$orders = $ordersStmt->fetchAll();

$itemsByOrder = [];
if ($orders) {
    $orderIds = array_column($orders, 'id');
    $placeholders = implode(',', array_fill(0, count($orderIds), '?'));
    $itemsStmt = $pdo->prepare("
        SELECT oi.*, b.title, b.ebook_file, a.pen_name AS author_name,
               os.id AS shipment_id, os.courier_service, os.consignment_number, os.tracking_url, os.shipping_notes,
               os.receipt_image, os.dispatch_date, os.shipping_status, os.delivered_at
        FROM order_items oi
        INNER JOIN books b ON b.id = oi.book_id
        INNER JOIN authors a ON a.id = b.author_id
        LEFT JOIN order_shipments os ON os.order_item_id = oi.id
        WHERE oi.order_id IN ($placeholders)
    ");
    $itemsStmt->execute($orderIds);
    foreach ($itemsStmt->fetchAll() as $row) {
        $itemsByOrder[$row['order_id']][] = $row;
    }
}

$pageTitle = 'My Orders & Tracking - ' . APP_NAME;
$activeMenu = 'orders';
require_once __DIR__ . '/../includes/dashboard_sidebar.php';
?>

<div class="mb-4">
    <h1 class="h4 fw-bold mb-0">My Orders</h1>
    <p class="small text-muted mb-0">View your placed orders, delivery addresses, and download unlocked eBooks.</p>
</div>

<?php if ($orders): ?>
    <?php foreach ($orders as $order): ?>
        <?php
        $items = $itemsByOrder[$order['id']] ?? [];
        $hasPhysical = false;
        $allPhysicalApproved = true;
        foreach ($items as $it) {
            if ($it['format_type'] === 'physical') {
                $hasPhysical = true;
                if ($it['author_approval_status'] !== 'approved') {
                    $allPhysicalApproved = false;
                }
            }
        }
        ?>
        <div class="bn-form-box mb-4 p-3 p-md-4">
            <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 pb-3 border-bottom">
                <div>
                    <div class="fw-bold">
                        Order #<?= e($order['order_number']) ?>
                        <?php if ((int)($order['is_demo'] ?? 0) === 1): ?>
                            <span class="badge bg-info ms-1">DEMO</span>
                        <?php elseif (!empty($order['cf_merchant_order_id'])): ?>
                            <span class="badge bg-info ms-1">CASHFREE SANDBOX</span>
                        <?php endif; ?>
                    </div>
                    <div class="small text-muted">
                        Placed on <?= e(date('d M Y, h:i A', strtotime($order['created_at']))) ?>
                        <?php if ((int)($order['is_demo'] ?? 0) === 1): ?>
                            &bull; <span class="fw-semibold text-navy">Demo UPI</span>
                            <?php if (!empty($order['transaction_id'])): ?>
                                &bull; Txn: <code><?= e($order['transaction_id']) ?></code>
                            <?php endif; ?>
                        <?php elseif (!empty($order['cf_merchant_order_id'])): ?>
                            &bull; <span class="fw-semibold text-navy">Cashfree Easy Split QR</span>
                            <?php if (!empty($order['cf_order_id'])): ?>
                                &bull; CF Order: <code><?= e($order['cf_order_id']) ?></code>
                            <?php endif; ?>
                        <?php elseif (($order['payment_method'] ?? '') === 'cod'): ?>
                            &bull; <span class="fw-semibold text-navy">Cash on Delivery</span>
                        <?php elseif (!empty($order['utr_number'])): ?>
                            &bull; UTR: <code><?= e($order['utr_number']) ?></code> (<?= e(strtoupper($order['payment_method'])) ?>)
                        <?php endif; ?>
                    </div>
                    <?php if (!empty($order['cf_merchant_order_id']) && $order['payment_status'] === 'pending'): ?>
                        <div class="mt-2">
                            <a href="<?= e(url('customer/cashfree_pay.php?order_id=' . urlencode($order['cf_merchant_order_id']))) ?>" class="btn btn-primary btn-sm">
                                <i class="bi bi-qr-code-scan me-1"></i>Pay / Verify Cashfree Sandbox QR
                            </a>
                        </div>
                    <?php elseif (!empty($order['cf_merchant_order_id'])): ?>
                        <div class="mt-1">
                            <a href="<?= e(url('customer/cashfree_pay.php?order_id=' . urlencode($order['cf_merchant_order_id']))) ?>" class="small text-decoration-none">
                                <i class="bi bi-receipt me-1"></i>View Cashfree Receipt
                            </a>
                        </div>
                    <?php endif; ?>
                    <?php if (!empty($order['payment_id']) && !empty($order['screenshot_path'])): ?>
                        <div class="mt-1">
                            <a href="<?= e(url('view_screenshot.php?payment_id=' . (int)$order['payment_id'])) ?>" target="_blank" class="small text-decoration-none">
                                <i class="bi bi-image me-1"></i>View My Payment Screenshot
                            </a>
                        </div>
                    <?php endif; ?>
                </div>
                <div class="text-md-end">
                    <div class="fw-bold fs-6 mb-1"><?= e(format_price($order['total_amount'])) ?></div>
                    <?php
                    $isVerified = ($order['verification_status'] === 'verified'
                        || $order['payment_status'] === 'paid'
                        || ($hasPhysical && $allPhysicalApproved && in_array($order['order_status'], ['processing', 'shipped', 'delivered', 'completed'], true) && $order['verification_status'] !== 'rejected'));
                    $displayOrderStatus = $order['order_status'];
                    if ($isVerified && $hasPhysical && $displayOrderStatus === 'processing') {
                        $hasAnyShipment = false;
                        foreach ($items as $itCheck) {
                            if (!empty($itCheck['shipment_id'])) {
                                $hasAnyShipment = true;
                                break;
                            }
                        }
                        if (!$hasAnyShipment) {
                            $displayOrderStatus = 'placed';
                        }
                    }
                    ?>
                    <?php if ($isVerified): ?>
                        <span class="badge bg-success"><?= (int)($order['is_demo'] ?? 0) === 1 ? 'PAID (DEMO)' : 'Payment Verified' ?></span>
                    <?php elseif ($order['verification_status'] === 'rejected' || $order['payment_status'] === 'failed'): ?>
                        <span class="badge bg-danger">Payment Failed</span>
                    <?php elseif (!$hasPhysical): ?>
                        <span class="badge bg-<?= e(status_badge_class($order['verification_status'] ?: $order['payment_status'])) ?>">
                            Verification: <?= e(status_label($order['verification_status'] ?: $order['payment_status'])) ?>
                        </span>
                    <?php endif; ?>
                    <span class="badge bg-<?= e(status_badge_class($displayOrderStatus)) ?>">
                        <?php
                        if ($displayOrderStatus === 'placed') {
                            echo 'Order Placed';
                        } elseif ($displayOrderStatus === 'processing') {
                            echo 'Order Processing';
                        } else {
                            echo 'Order: ' . e(status_label($displayOrderStatus));
                        }
                        ?>
                    </span>
                </div>
            </div>

            <?php if (!empty($order['verification_remarks'])): ?>
                <div class="alert alert-secondary small py-2 mt-3 mb-0">
                    <strong>Verification Note:</strong> <?= e($order['verification_remarks']) ?>
                </div>
            <?php endif; ?>

            <?php if ($hasPhysical && !empty($order['shipping_address']) && $order['order_status'] !== 'cancelled' && $order['verification_status'] !== 'rejected'): ?>
                <div class="small text-muted mt-3">
                    <strong>Deliver to:</strong>
                    <?= e($order['shipping_name']) ?> (<?= e($order['shipping_phone']) ?>) —
                    <?= e($order['shipping_address']) ?>, <?= e($order['shipping_city']) ?>, <?= e($order['shipping_state']) ?> - <?= e($order['shipping_pincode']) ?>
                </div>
            <?php endif; ?>

            <div class="table-responsive mt-3">
                <table class="table table-sm align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Book</th>
                            <th>Format</th>
                            <th>Qty</th>
                            <th>Price</th>
                            <th>Subtotal</th>
                            <th>Status / Access</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($items as $item): ?>
                            <tr>
                                <td>
                                    <a href="<?= e(url('book_details.php?id=' . (int)$item['book_id'])) ?>" class="fw-semibold text-decoration-none">
                                        <?= e($item['title']) ?>
                                    </a>
                                    <div class="small text-muted">by <?= e($item['author_name']) ?></div>
                                </td>
                                <td><span class="bn-format-pill"><?= e(format_badge_label($item['format_type'])) ?></span></td>
                                <td><?= (int)$item['quantity'] ?></td>
                                <td><?= e(format_price($item['unit_price'])) ?></td>
                                <td class="fw-semibold"><?= e(format_price($item['subtotal'])) ?></td>
                                <td>
                                    <?php if ($item['format_type'] === 'ebook'): ?>
                                        <?php if ($item['ebook_access'] === 'unlocked' && $order['verification_status'] !== 'rejected' && !empty($item['ebook_file'])): ?>
                                            <a href="<?= e(url('download_ebook.php?book_id=' . (int)$item['book_id'] . '&order_id=' . (int)$order['id'])) ?>" class="btn btn-success btn-sm">
                                                <i class="bi bi-download me-1"></i>Download PDF
                                            </a>
                                        <?php elseif ($item['ebook_access'] === 'revoked' || $order['verification_status'] === 'rejected' || $order['payment_status'] === 'failed'): ?>
                                            <span class="badge bg-danger">Locked (Payment Failed)</span>
                                        <?php else: ?>
                                            <span class="badge bg-warning text-dark">Pending Payment Verification</span>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <?php if ($item['author_approval_status'] === 'rejected' || $order['verification_status'] === 'rejected'): ?>
                                            <span class="badge bg-danger">Rejected</span>
                                        <?php elseif ($isVerified || $item['author_approval_status'] === 'approved'): ?>
                                            <span class="badge bg-success">Payment Verified</span>
                                            <span class="badge bg-<?= e(status_badge_class($displayOrderStatus)) ?>">
                                                <?php
                                                if ($displayOrderStatus === 'placed') {
                                                    echo 'Order Placed';
                                                } elseif ($displayOrderStatus === 'processing') {
                                                    echo 'Order Processing';
                                                } else {
                                                    echo e(status_label($displayOrderStatus));
                                                }
                                                ?>
                                            </span>
                                        <?php else: ?>
                                            <span class="badge bg-<?= e(status_badge_class($order['order_status'])) ?>">
                                                <?= $order['order_status'] === 'placed' ? 'Order Placed' : e(status_label($order['order_status'])) ?>
                                            </span>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php if ($item['format_type'] === 'physical' && !empty($item['shipment_id']) && !empty($item['consignment_number'])): ?>
                                <?php $isShippedOrLater = in_array($displayOrderStatus, ['shipped', 'delivered', 'completed'], true); ?>
                                <tr class="bg-subtle-blue">
                                    <td colspan="6" class="small py-3 px-3">
                                        <?php if ($isShippedOrLater): ?>
                                            <div class="d-flex flex-column flex-md-row justify-content-between align-items-start align-items-md-center gap-3">
                                                <div>
                                                    <div class="fw-semibold text-navy mb-1">
                                                        <i class="bi bi-truck me-1 text-primary"></i>Courier: Blue Dart
                                                        <span class="badge bg-<?= e(status_badge_class($item['shipping_status'])) ?> ms-2"><?= e(ucfirst($item['shipping_status'])) ?></span>
                                                    </div>
                                                    <div class="text-navy mb-1">Your book has been shipped. Track your parcel using your Blue Dart tracking number.</div>
                                                    <div class="text-muted">
                                                        <strong>Dispatch Date:</strong> <?= e(date('d M Y', strtotime($item['dispatch_date']))) ?> &bull;
                                                        <strong>Blue Dart AWB / Tracking Number:</strong> <code><?= e($item['consignment_number']) ?></code>
                                                    </div>
                                                    <?php if (!empty($item['shipping_notes'])): ?>
                                                        <div class="mt-2 p-2 rounded bg-white border">
                                                            <strong class="text-navy">Shipped Order Details:</strong>
                                                            <div class="text-muted mt-1"><?= nl2br(e($item['shipping_notes'])) ?></div>
                                                        </div>
                                                    <?php endif; ?>
                                                </div>
                                                <div class="d-flex flex-wrap align-items-center gap-2">
                                                    <?php if (!empty($item['receipt_image'])): ?>
                                                        <a href="<?= e(url('view_shipping_receipt.php?shipment_id=' . (int)$item['shipment_id'])) ?>" target="_blank" rel="noopener noreferrer" class="btn btn-outline-primary btn-sm">
                                                            <i class="bi bi-receipt me-1"></i>Shipping Receipt
                                                        </a>
                                                    <?php endif; ?>
                                                    <?php $custTrackUrl = !empty($item['tracking_url']) ? $item['tracking_url'] : BLUE_DART_TRACKING_URL; ?>
                                                    <a href="<?= e($custTrackUrl) ?>" target="_blank" rel="noopener noreferrer" class="btn btn-primary btn-sm">
                                                        <i class="bi bi-box-arrow-up-right me-1"></i>Track My Order
                                                    </a>
                                                </div>
                                            </div>
                                        <?php else: ?>
                                            <div class="text-muted">
                                                <i class="bi bi-truck me-1 text-primary"></i><strong>Courier:</strong> Blue Dart &bull; Dispatch details recorded (tracking activates once Shipped).
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php endforeach; ?>
<?php else: ?>
    <div class="bn-form-box text-center py-5">
        <p class="fw-semibold mb-2">No orders found.</p>
        <a href="<?= e(url('books.php')) ?>" class="btn btn-primary btn-sm">Browse Books</a>
    </div>
<?php endif; ?>

<?php require_once __DIR__ . '/../includes/dashboard_footer.php'; ?>
