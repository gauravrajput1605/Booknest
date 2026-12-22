<?php
require_once __DIR__ . '/../includes/init.php';

$user = require_role('author');
$pdo = get_db();
$author = get_author_by_user($pdo, (int)$user['id']);
$authorId = (int)$author['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = trim((string)($_POST['action'] ?? ''));

    // 1. Dispatch parcel via India Post Speed Post (or update after Admin correction unlock)
    if ($action === 'dispatch_shipment') {
        $orderItemId = (int)($_POST['order_item_id'] ?? 0);
        $consignment = normalize_consignment_number((string)($_POST['consignment_number'] ?? ''));
        $dispatchDate = trim((string)($_POST['dispatch_date'] ?? ''));
        $confirmSpeedPost = isset($_POST['confirm_speed_post']);

        $errors = [];
        if (!$confirmSpeedPost) {
            $errors[] = 'Please confirm that the parcel was booked via India Post Speed Post.';
        }

        $consCheck = validate_india_post_consignment($consignment);
        if (!$consCheck['ok']) {
            $errors[] = $consCheck['error'];
        }

        $dtObj = DateTime::createFromFormat('Y-m-d', $dispatchDate);
        if (!$dtObj || $dtObj->format('Y-m-d') !== $dispatchDate) {
            $errors[] = 'Please enter a valid dispatch date (YYYY-MM-DD).';
        }

        if ($orderItemId <= 0) {
            $errors[] = 'Invalid order item.';
        }

        $savedReceipt = null;
        if (!$errors) {
            try {
                $pdo->beginTransaction();

                $itemStmt = $pdo->prepare("
                    SELECT oi.*, o.id AS order_id, o.order_number, o.user_id AS customer_id,
                           b.title AS book_title, b.author_id
                    FROM order_items oi
                    INNER JOIN orders o ON o.id = oi.order_id
                    INNER JOIN books b ON b.id = oi.book_id
                    WHERE oi.id = ? AND b.author_id = ? AND oi.format_type = 'physical'
                    FOR UPDATE
                ");
                $itemStmt->execute([$orderItemId, $authorId]);
                $item = $itemStmt->fetch();

                if (!$item) {
                    throw new RuntimeException('Physical book order item not found in your account.');
                }
                if ($item['author_approval_status'] !== 'approved') {
                    throw new RuntimeException('Order payment must be approved before entering shipping details.');
                }

                // Check if shipment already exists
                $shipStmt = $pdo->prepare("SELECT * FROM order_shipments WHERE order_item_id = ? FOR UPDATE");
                $shipStmt->execute([$orderItemId]);
                $existingShip = $shipStmt->fetch();

                if ($existingShip && (int)$existingShip['is_locked'] === 1) {
                    throw new RuntimeException('Tracking details are locked after dispatch. Request an Admin-authorized correction if you need to fix a typo.');
                }

                // Validate uploaded booking receipt (mandatory on initial dispatch; optional only if updating after correction unlock)
                $hasNewFile = isset($_FILES['receipt_image']) && $_FILES['receipt_image']['error'] !== UPLOAD_ERR_NO_FILE;
                if (!$existingShip || $hasNewFile) {
                    $rcptCheck = validate_shipping_receipt_upload($_FILES['receipt_image'] ?? []);
                    if (!$rcptCheck['ok']) {
                        throw new RuntimeException($rcptCheck['error']);
                    }
                    $savedReceipt = save_shipping_receipt_file($_FILES['receipt_image']['tmp_name'], $rcptCheck['ext']);
                    $receiptSha = $rcptCheck['sha256'];
                } else {
                    $savedReceipt = $existingShip['receipt_image'];
                    $receiptSha = $existingShip['receipt_sha256'];
                }

                if ($existingShip) {
                    // Admin-authorized correction update, then immediately re-lock
                    $pdo->prepare("
                        UPDATE order_shipments
                        SET courier_service = 'India Post Speed Post',
                            consignment_number = ?,
                            receipt_image = ?,
                            receipt_sha256 = ?,
                            dispatch_date = ?,
                            is_locked = 1,
                            correction_requested = 0,
                            correction_status = 'none'
                        WHERE id = ?
                    ")->execute([$consignment, $savedReceipt, $receiptSha, $dispatchDate, $existingShip['id']]);
                } else {
                    $pdo->prepare("
                        INSERT INTO order_shipments (
                            order_id, order_item_id, author_id, courier_service,
                            consignment_number, receipt_image, receipt_sha256,
                            dispatch_date, shipping_status, is_locked
                        ) VALUES (?, ?, ?, 'India Post Speed Post', ?, ?, ?, ?, 'shipped', 1)
                    ")->execute([
                        $item['order_id'],
                        $orderItemId,
                        $authorId,
                        $consignment,
                        $savedReceipt,
                        $receiptSha,
                        $dispatchDate,
                    ]);
                }

                // Check if all physical items in this order now have shipments -> mark order Shipped
                $unshippedStmt = $pdo->prepare("
                    SELECT COUNT(*)
                    FROM order_items oi
                    LEFT JOIN order_shipments os ON os.order_item_id = oi.id
                    WHERE oi.order_id = ? AND oi.format_type = 'physical' AND os.id IS NULL
                ");
                $unshippedStmt->execute([$item['order_id']]);
                if ((int)$unshippedStmt->fetchColumn() === 0) {
                    $pdo->prepare("
                        UPDATE orders
                        SET order_status = CASE WHEN order_status IN ('placed', 'processing') THEN 'shipped' ELSE order_status END
                        WHERE id = ?
                    ")->execute([$item['order_id']]);
                }

                // Notify customer inside their BookNest account
                $formattedDate = date('d M Y', strtotime($dispatchDate));
                create_booknest_notification(
                    $pdo,
                    (int)$item['customer_id'],
                    (int)$item['order_id'],
                    $orderItemId,
                    'book_dispatched',
                    'Book Dispatched via India Post Speed Post',
                    'Your book "' . $item['book_title'] . '" (Order #' . $item['order_number'] . ') was dispatched by ' . $author['pen_name'] . ' on ' . $formattedDate . ' via India Post Speed Post.'
                );
                create_booknest_notification(
                    $pdo,
                    (int)$item['customer_id'],
                    (int)$item['order_id'],
                    $orderItemId,
                    'tracking_added',
                    'Tracking Number Added: ' . $consignment,
                    'India Post Speed Post consignment number ' . $consignment . ' was added for Order #' . $item['order_number'] . '. View your booking receipt and click Track My Book in My Orders.'
                );

                $pdo->commit();
                set_flash('success', 'India Post Speed Post details saved (Consignment: ' . $consignment . '). Order marked Shipped and customer notified in BookNest.');
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                if ($savedReceipt && (!isset($existingShip) || $savedReceipt !== ($existingShip['receipt_image'] ?? ''))) {
                    $p = UPLOAD_SHIPPING_RECEIPTS_PATH . '/' . $savedReceipt;
                    if (is_file($p)) {
                        @unlink($p);
                    }
                }
                set_flash('danger', $e->getMessage());
            }
        } else {
            set_flash('danger', implode(' ', $errors));
        }
        redirect(url('author/shipping.php'));
    }

    // 2. Request Admin-Authorized Tracking Correction
    if ($action === 'request_correction') {
        $shipmentId = (int)($_POST['shipment_id'] ?? 0);
        $reason = trim((string)($_POST['correction_reason'] ?? ''));

        if ($shipmentId <= 0 || $reason === '') {
            set_flash('danger', 'Please enter a valid reason for requesting a tracking number correction.');
        } else {
            $upd = $pdo->prepare("
                UPDATE order_shipments
                SET correction_requested = 1, correction_reason = ?, correction_status = 'pending_admin'
                WHERE id = ? AND author_id = ? AND is_locked = 1
            ");
            $upd->execute([$reason, $shipmentId, $authorId]);
            if ($upd->rowCount() > 0) {
                set_flash('info', 'Tracking correction request submitted to Admin for authorization.');
            } else {
                set_flash('warning', 'Could not submit correction request for this shipment.');
            }
        }
        redirect(url('author/shipping.php'));
    }

    // 3. Confirm Delivery (Author confirms parcel delivered -> notifies customer)
    if ($action === 'confirm_delivered') {
        $shipmentId = (int)($_POST['shipment_id'] ?? 0);
        if ($shipmentId > 0) {
            try {
                $pdo->beginTransaction();

                $sStmt = $pdo->prepare("
                    SELECT s.*, o.order_number, o.user_id AS customer_id, b.title AS book_title
                    FROM order_shipments s
                    INNER JOIN orders o ON o.id = s.order_id
                    INNER JOIN order_items oi ON oi.id = s.order_item_id
                    INNER JOIN books b ON b.id = oi.book_id
                    WHERE s.id = ? AND s.author_id = ?
                    FOR UPDATE
                ");
                $sStmt->execute([$shipmentId, $authorId]);
                $ship = $sStmt->fetch();

                if (!$ship) {
                    throw new RuntimeException('Shipment not found.');
                }
                if ($ship['shipping_status'] === 'delivered') {
                    throw new RuntimeException('This shipment is already marked delivered.');
                }

                $pdo->prepare("
                    UPDATE order_shipments
                    SET shipping_status = 'delivered', delivered_at = NOW()
                    WHERE id = ?
                ")->execute([$shipmentId]);

                // If all physical items in this order are now delivered, update order_status & collect COD if COD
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
                        log_payment_audit($pdo, (int)$payRow['id'], (int)$ship['order_id'], (int)$user['id'], 'author', 'cod_payment_collected', 'COD payment collected on confirmed delivery for Order #' . $ship['order_number']);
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

                $pdo->commit();
                set_flash('success', 'Delivery confirmed and customer notified.');
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                set_flash('danger', $e->getMessage());
            }
        }
        redirect(url('author/shipping.php'));
    }
}

$filter = trim((string)($_GET['status'] ?? 'ready'));
if (!in_array($filter, ['ready', 'shipped', 'delivered', 'all'], true)) {
    $filter = 'ready';
}

$whereExtra = '';
if ($filter === 'ready') {
    $whereExtra = " AND os.id IS NULL";
} elseif ($filter === 'shipped') {
    $whereExtra = " AND os.shipping_status = 'shipped'";
} elseif ($filter === 'delivered') {
    $whereExtra = " AND os.shipping_status = 'delivered'";
}

$sql = "
    SELECT oi.id AS order_item_id, oi.order_id, oi.quantity, oi.subtotal, oi.author_remarks,
           o.order_number, o.shipping_name, o.shipping_phone, o.shipping_address, o.shipping_city, o.shipping_state, o.shipping_pincode, o.created_at AS order_date,
           b.title AS book_title,
           p.payment_method,
           os.id AS shipment_id, os.courier_service, os.consignment_number, os.dispatch_date, os.shipping_status,
           os.is_locked, os.correction_requested, os.correction_reason, os.correction_status, os.delivered_at
    FROM order_items oi
    INNER JOIN orders o ON o.id = oi.order_id
    INNER JOIN books b ON b.id = oi.book_id
    LEFT JOIN payments p ON p.order_id = o.id
    LEFT JOIN order_shipments os ON os.order_item_id = oi.id
    WHERE b.author_id = ?
      AND oi.format_type = 'physical'
      AND oi.author_approval_status = 'approved'
      AND o.order_status != 'cancelled'
      {$whereExtra}
    ORDER BY o.created_at DESC
";
$stmt = $pdo->prepare($sql);
$stmt->execute([$authorId]);
$shipments = $stmt->fetchAll();

$pageTitle = 'India Post Shipping - ' . APP_NAME;
$activeMenu = 'shipping';
require_once __DIR__ . '/../includes/dashboard_sidebar.php';
?>

<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4">
    <div>
        <h1 class="h4 fw-bold mb-0">India Post Speed Post Shipping</h1>
        <p class="small text-muted mb-0">Pack and dispatch your physical books independently through India Post. BookNest charges 0% delivery commission.</p>
    </div>
    <div class="btn-group btn-group-sm">
        <a href="?status=ready" class="btn <?= $filter === 'ready' ? 'btn-primary' : 'btn-outline-primary' ?>">Ready to Ship</a>
        <a href="?status=shipped" class="btn <?= $filter === 'shipped' ? 'btn-primary' : 'btn-outline-primary' ?>">Shipped</a>
        <a href="?status=delivered" class="btn <?= $filter === 'delivered' ? 'btn-primary' : 'btn-outline-primary' ?>">Delivered</a>
        <a href="?status=all" class="btn <?= $filter === 'all' ? 'btn-primary' : 'btn-outline-primary' ?>">All</a>
    </div>
</div>

<div class="alert alert-info small mb-4">
    <strong><i class="bi bi-info-circle me-1"></i>Dispatch &amp; SMS Policy:</strong>
    BookNest notifies customers inside their BookNest account when you submit your India Post consignment number and receipt. India Post's own SMS alerts depend on India Post's post office booking system and the customer mobile number recorded at booking.
</div>

<?php if ($shipments): ?>
    <?php foreach ($shipments as $row): ?>
        <?php $canSubmitForm = (empty($row['shipment_id']) || (int)$row['is_locked'] === 0); ?>
        <div class="bn-form-box mb-4 p-3 p-md-4">
            <div class="row g-4 align-items-start">
                <div class="col-lg-6">
                    <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
                        <span class="fw-bold">Order #<?= e($row['order_number']) ?></span>
                        <?php if (!empty($row['shipment_id'])): ?>
                            <span class="badge bg-<?= e(status_badge_class($row['shipping_status'])) ?>">
                                <?= e(ucfirst($row['shipping_status'])) ?>
                            </span>
                        <?php else: ?>
                            <span class="badge bg-warning text-dark">Pending Dispatch</span>
                        <?php endif; ?>
                        <?php if (($row['payment_method'] ?? '') === 'cod'): ?>
                            <span class="bn-format-pill">Cash on Delivery</span>
                        <?php endif; ?>
                    </div>

                    <div class="small mb-2">
                        <strong>Book:</strong> <?= e($row['book_title']) ?> &bull;
                        <strong>Qty:</strong> <?= (int)$row['quantity'] ?> &bull;
                        <strong>Amount:</strong> <?= e(format_price($row['subtotal'])) ?>
                    </div>

                    <div class="p-2 rounded bg-subtle-blue border small mb-2">
                        <div class="fw-semibold mb-1">Customer Delivery Address:</div>
                        <div><?= e($row['shipping_name']) ?> &bull; Mobile: <strong><?= e($row['shipping_phone']) ?></strong></div>
                        <div class="text-muted">
                            <?= e($row['shipping_address']) ?>, <?= e($row['shipping_city']) ?>, <?= e($row['shipping_state']) ?> - <?= e($row['shipping_pincode']) ?>
                        </div>
                    </div>

                    <?php if (!empty($row['shipment_id'])): ?>
                        <div class="small">
                            <div><strong>Courier:</strong> <?= e($row['courier_service']) ?></div>
                            <div><strong>Consignment No:</strong> <code><?= e($row['consignment_number']) ?></code></div>
                            <div><strong>Dispatch Date:</strong> <?= e(date('d M Y', strtotime($row['dispatch_date']))) ?></div>
                            <?php if (!empty($row['delivered_at'])): ?>
                                <div class="text-success"><strong>Delivered On:</strong> <?= e(date('d M Y, H:i', strtotime($row['delivered_at']))) ?></div>
                            <?php endif; ?>
                            <div class="d-flex flex-wrap gap-2 mt-2">
                                <a href="<?= e(url('view_shipping_receipt.php?shipment_id=' . (int)$row['shipment_id'])) ?>" target="_blank" class="btn btn-outline-primary btn-sm">
                                    <i class="bi bi-receipt me-1"></i>View Booking Receipt
                                </a>
                                <a href="<?= e(INDIA_POST_TRACKING_URL) ?>" target="_blank" rel="noopener noreferrer" class="btn btn-outline-secondary btn-sm">
                                    <i class="bi bi-box-arrow-up-right me-1"></i>India Post Track &amp; Trace
                                </a>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>

                <div class="col-lg-6">
                    <?php if ($canSubmitForm): ?>
                        <form method="POST" action="<?= e(url('author/shipping.php')) ?>" enctype="multipart/form-data" class="p-3 rounded bg-subtle-blue border">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="dispatch_shipment">
                            <input type="hidden" name="order_item_id" value="<?= (int)$row['order_item_id'] ?>">

                            <h2 class="h6 fw-semibold mb-3">
                                <?= !empty($row['shipment_id']) ? 'Update Corrected Tracking Details (Admin Unlocked)' : 'Enter India Post Speed Post Dispatch Details' ?>
                            </h2>

                            <div class="mb-2">
                                <label class="form-label small fw-semibold">India Post Consignment / Tracking Number *</label>
                                <input type="text" name="consignment_number" class="form-control form-control-sm"
                                       placeholder="e.g., EE123456789IN"
                                       value="<?= e($row['consignment_number'] ?? '') ?>" required>
                                <div class="form-text">Standard 13-character Speed Post format (e.g., EE123456789IN) or valid India Post article number.</div>
                            </div>

                            <div class="row g-2 mb-2">
                                <div class="col-md-6">
                                    <label class="form-label small fw-semibold">Dispatch Date *</label>
                                    <input type="date" name="dispatch_date" class="form-control form-control-sm"
                                           value="<?= e($row['dispatch_date'] ?? date('Y-m-d')) ?>" required>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label small fw-semibold">Booking Receipt Image (JPG/PNG/WEBP) <?= empty($row['shipment_id']) ? '*' : '' ?></label>
                                    <input type="file" name="receipt_image" class="form-control form-control-sm" accept=".jpg,.jpeg,.png,.webp" <?= empty($row['shipment_id']) ? 'required' : '' ?>>
                                </div>
                            </div>

                            <div class="form-check mb-3">
                                <input type="checkbox" id="spd<?= (int)$row['order_item_id'] ?>" name="confirm_speed_post" value="1" class="form-check-input" required>
                                <label for="spd<?= (int)$row['order_item_id'] ?>" class="form-check-label small">
                                    I confirm this book was dispatched via <strong>India Post Speed Post</strong>.
                                </label>
                            </div>

                            <button type="submit" class="btn btn-primary btn-sm w-100">
                                <i class="bi bi-send me-1"></i><?= !empty($row['shipment_id']) ? 'Save Corrected Tracking & Re-Lock' : 'Submit Dispatch & Mark Shipped' ?>
                            </button>
                        </form>
                    <?php else: ?>
                        <div class="p-3 rounded bg-subtle-blue border small">
                            <div class="fw-semibold mb-1"><i class="bi bi-lock me-1"></i>Tracking Locked After Dispatch</div>
                            <p class="text-muted mb-2">Consignment number <code><?= e($row['consignment_number']) ?></code> is locked to prevent unauthorized changes.</p>

                            <?php if ($row['shipping_status'] === 'shipped'): ?>
                                <form method="POST" action="<?= e(url('author/shipping.php')) ?>" class="mb-3">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="confirm_delivered">
                                    <input type="hidden" name="shipment_id" value="<?= (int)$row['shipment_id'] ?>">
                                    <button type="submit" class="btn btn-success btn-sm w-100" onclick="return confirm('Confirm that this India Post parcel has been delivered to the customer?');">
                                        <i class="bi bi-check2-circle me-1"></i>Confirm Order Delivered
                                    </button>
                                </form>

                                <?php if ($row['correction_status'] === 'pending_admin'): ?>
                                    <div class="alert alert-warning py-2 mb-0">
                                        Correction request pending Admin approval (Reason: <?= e($row['correction_reason']) ?>).
                                    </div>
                                <?php else: ?>
                                    <form method="POST" action="<?= e(url('author/shipping.php')) ?>" class="border-top pt-2">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="request_correction">
                                        <input type="hidden" name="shipment_id" value="<?= (int)$row['shipment_id'] ?>">
                                        <label class="form-label fw-semibold mb-1">Need to correct a typo? Request Admin Unlock:</label>
                                        <div class="input-group input-group-sm">
                                            <input type="text" name="correction_reason" class="form-control" placeholder="Reason for correction..." required>
                                            <button type="submit" class="btn btn-outline-primary">Request Correction</button>
                                        </div>
                                    </form>
                                <?php endif; ?>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
<?php else: ?>
    <div class="bn-form-box text-center py-5 text-muted">
        No physical book shipments found for this filter.
    </div>
<?php endif; ?>

<?php require_once __DIR__ . '/../includes/dashboard_footer.php'; ?>
