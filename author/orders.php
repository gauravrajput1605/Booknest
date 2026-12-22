<?php
require_once __DIR__ . '/../includes/init.php';

$user = require_role('author');
$pdo = get_db();
$author = get_author_by_user($pdo, (int)$user['id']);
$authorId = (int)$author['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $orderItemId = (int)($_POST['order_item_id'] ?? 0);
    $decision = trim((string)($_POST['decision'] ?? ''));
    $remarks = trim((string)($_POST['author_remarks'] ?? ''));

    if ($orderItemId > 0 && in_array($decision, ['approved', 'rejected'], true)) {
        try {
            $pdo->beginTransaction();

            $itemStmt = $pdo->prepare("
                SELECT oi.*, o.order_number, o.order_status, o.user_id AS customer_id, b.author_id, b.title,
                       p.id AS payment_id, p.utr_number, p.is_suspicious
                FROM order_items oi
                INNER JOIN orders o ON o.id = oi.order_id
                INNER JOIN books b ON b.id = oi.book_id
                LEFT JOIN payments p ON p.order_id = o.id
                WHERE oi.id = ? AND b.author_id = ?
                FOR UPDATE
            ");
            $itemStmt->execute([$orderItemId, $authorId]);
            $item = $itemStmt->fetch();

            if (!$item) {
                throw new RuntimeException('Order item not found.');
            }
            if ($item['author_approval_status'] !== 'pending_author') {
                throw new RuntimeException('This order item has already been reviewed.');
            }

            if ($decision === 'approved') {
                $newEbookAccess = ($item['format_type'] === 'ebook') ? 'unlocked' : $item['ebook_access'];
                $pdo->prepare("
                    UPDATE order_items
                    SET author_approval_status = 'approved',
                        ebook_access = ?,
                        author_reviewed_by = ?,
                        author_reviewed_at = NOW(),
                        author_remarks = ?
                    WHERE id = ?
                ")->execute([$newEbookAccess, $user['id'], $remarks ?: null, $orderItemId]);

                // Check if any items in this order still await approval or were rejected
                $remStmt = $pdo->prepare("
                    SELECT COUNT(*) FROM order_items
                    WHERE order_id = ? AND author_approval_status IN ('pending_author', 'rejected')
                ");
                $remStmt->execute([$item['order_id']]);
                if ((int)$remStmt->fetchColumn() === 0) {
                    $physChk = $pdo->prepare("SELECT COUNT(*) FROM order_items WHERE order_id = ? AND format_type = 'physical'");
                    $physChk->execute([$item['order_id']]);
                    $targetStatus = ((int)$physChk->fetchColumn() > 0) ? 'processing' : 'completed';

                    $pdo->prepare("
                        UPDATE orders
                        SET order_status = CASE WHEN order_status = 'placed' THEN ? ELSE order_status END,
                            payment_status = 'paid'
                        WHERE id = ?
                    ")->execute([$targetStatus, $item['order_id']]);

                    if ((int)$item['is_suspicious'] === 0 && !empty($item['payment_id'])) {
                        $pdo->prepare("
                            UPDATE payments
                            SET verification_status = 'verified', status = 'success',
                                verified_by = ?, verified_at = NOW(), paid_at = NOW(),
                                verification_remarks = COALESCE(verification_remarks, ?)
                            WHERE id = ? AND verification_status != 'rejected'
                        ")->execute([$user['id'], $remarks ?: 'Approved by Author after payment verification', $item['payment_id']]);
                    }
                }

                log_payment_audit(
                    $pdo,
                    $item['payment_id'] ? (int)$item['payment_id'] : null,
                    (int)$item['order_id'],
                    (int)$user['id'],
                    'author',
                    'author_approved_payment',
                    'Author ' . $author['pen_name'] . ' approved ' . $item['format_type'] . ' book "' . $item['title'] . '" (Order ' . $item['order_number'] . ', UTR ' . ($item['utr_number'] ?? 'N/A') . '). Remarks: ' . ($remarks ?: 'None')
                );
                if ($item['format_type'] === 'physical') {
                    create_booknest_notification(
                        $pdo,
                        (int)$item['customer_id'],
                        (int)$item['order_id'],
                        $orderItemId,
                        'order_accepted',
                        'Order Accepted by Author',
                        'Author ' . $author['pen_name'] . ' accepted Order #' . $item['order_number'] . ' for "' . $item['title'] . '" and is preparing it for India Post Speed Post dispatch.'
                    );
                }
                set_flash('success', $item['format_type'] === 'ebook' ? 'Payment verified and eBook unlocked for customer.' : 'Physical book order approved. You can now enter India Post Speed Post tracking in India Post Shipping.');
            } else {
                $newEbookAccess = ($item['format_type'] === 'ebook') ? 'revoked' : $item['ebook_access'];
                $pdo->prepare("
                    UPDATE order_items
                    SET author_approval_status = 'rejected',
                        ebook_access = ?,
                        author_reviewed_by = ?,
                        author_reviewed_at = NOW(),
                        author_remarks = ?
                    WHERE id = ?
                ")->execute([$newEbookAccess, $user['id'], $remarks ?: null, $orderItemId]);

                if ($item['format_type'] === 'physical') {
                    $pdo->prepare("UPDATE inventory SET stock_quantity = stock_quantity + ? WHERE book_id = ?")
                        ->execute([(int)$item['quantity'], $item['book_id']]);
                }

                $pdo->prepare("UPDATE orders SET payment_status = 'rejected', order_status = 'cancelled' WHERE id = ?")
                    ->execute([$item['order_id']]);

                if (!empty($item['payment_id'])) {
                    $pdo->prepare("
                        UPDATE payments
                        SET verification_status = 'rejected', status = 'failed',
                            verified_by = ?, verified_at = NOW(), verification_remarks = ?
                        WHERE id = ?
                    ")->execute([$user['id'], 'Rejected by Author: ' . ($remarks ?: 'Payment proof not verified'), $item['payment_id']]);
                }

                log_payment_audit(
                    $pdo,
                    $item['payment_id'] ? (int)$item['payment_id'] : null,
                    (int)$item['order_id'],
                    (int)$user['id'],
                    'author',
                    'author_rejected_payment',
                    'Author ' . $author['pen_name'] . ' rejected ' . $item['format_type'] . ' book "' . $item['title'] . '" (Order ' . $item['order_number'] . '). Remarks: ' . ($remarks ?: 'None')
                );
                set_flash('warning', 'Customer order payment rejected.');
            }

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            set_flash('danger', $e->getMessage());
        }
    }
    redirect(url('author/orders.php'));
}

$filter = trim((string)($_GET['status'] ?? 'pending_author'));
if (!in_array($filter, ['pending_author', 'approved', 'rejected', 'all'], true)) {
    $filter = 'pending_author';
}

$whereExtra = $filter === 'all' ? '' : ' AND oi.author_approval_status = ?';
$sql = "
    SELECT oi.*, o.order_number, o.order_status, o.total_amount AS order_total,
           o.shipping_name, o.shipping_phone, o.shipping_address, o.shipping_city, o.shipping_state, o.shipping_pincode,
           b.title AS book_title,
           u.name AS customer_name,
           p.id AS payment_id, p.utr_number, p.payment_method, p.screenshot_path, p.submitted_at,
           p.ocr_utr_matched, p.ocr_amount_matched, p.is_suspicious, p.suspicion_reasons, p.verification_status
    FROM order_items oi
    INNER JOIN orders o ON o.id = oi.order_id
    INNER JOIN books b ON b.id = oi.book_id
    INNER JOIN users u ON u.id = o.user_id
    LEFT JOIN payments p ON p.order_id = o.id
    WHERE b.author_id = ? {$whereExtra}
    ORDER BY o.created_at DESC
";
$params = [$authorId];
if ($filter !== 'all') {
    $params[] = $filter;
}
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$orders = $stmt->fetchAll();

$pageTitle = 'Customer Orders & Payment Verification - ' . APP_NAME;
$activeMenu = 'orders';
require_once __DIR__ . '/../includes/dashboard_sidebar.php';
?>

<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4">
    <div>
        <h1 class="h4 fw-bold mb-0">Customer Orders &amp; Payment Verification</h1>
        <p class="small text-muted mb-0">Verify customer payments made to your UPI QR / bank account to unlock eBooks or approve physical shipments.</p>
    </div>
    <div class="btn-group btn-group-sm">
        <a href="?status=pending_author" class="btn <?= $filter === 'pending_author' ? 'btn-primary' : 'btn-outline-primary' ?>">Pending Approval</a>
        <a href="?status=approved" class="btn <?= $filter === 'approved' ? 'btn-primary' : 'btn-outline-primary' ?>">Approved</a>
        <a href="?status=rejected" class="btn <?= $filter === 'rejected' ? 'btn-primary' : 'btn-outline-primary' ?>">Rejected</a>
        <a href="?status=all" class="btn <?= $filter === 'all' ? 'btn-primary' : 'btn-outline-primary' ?>">All</a>
    </div>
</div>

<?php if ($orders): ?>
    <?php foreach ($orders as $ord): ?>
        <div class="bn-form-box mb-4 p-3 p-md-4">
            <div class="row g-3 align-items-start">
                <div class="col-lg-8">
                    <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
                        <span class="fw-bold">Order #<?= e($ord['order_number']) ?></span>
                        <span class="bn-format-pill"><?= e(format_badge_label($ord['format_type'])) ?></span>
                        <span class="badge bg-<?= e(status_badge_class($ord['author_approval_status'])) ?>">
                            <?= e(status_label($ord['author_approval_status'])) ?>
                        </span>
                        <?php if ((int)$ord['is_suspicious'] === 1): ?>
                            <span class="badge bg-danger"><i class="bi bi-exclamation-triangle me-1"></i>Flagged Suspicious</span>
                        <?php endif; ?>
                    </div>

                    <div class="small text-muted mb-2">
                        Book: <strong class="text-navy"><?= e($ord['book_title']) ?></strong> &bull;
                        Qty: <strong><?= (int)$ord['quantity'] ?></strong> &bull;
                        Direct Sale Amount: <strong class="text-success"><?= e(format_price($ord['subtotal'])) ?> (100% Yours)</strong>
                    </div>

                    <div class="p-2 rounded bg-subtle-blue border small mb-2">
                        <div>
                            <strong>Customer:</strong> <?= e($ord['customer_name']) ?> &bull;
                            <strong>Submitted:</strong> <?= e(date('d M Y, H:i', strtotime($ord['submitted_at'] ?? 'now'))) ?>
                        </div>
                        <div>
                            <?php if (($ord['payment_method'] ?? '') === 'cod'): ?>
                                <strong>Payment Mode:</strong> <span class="badge bg-info text-dark">Cash on Delivery (Pay on Delivery)</span>
                            <?php else: ?>
                                <strong>UTR / Ref:</strong> <code><?= e($ord['utr_number'] ?: 'N/A') ?></code>
                                (<?= e(strtoupper((string)$ord['payment_method'])) ?>) &bull;
                                <strong>OCR Check:</strong>
                                UTR <?= (int)$ord['ocr_utr_matched'] === 1 ? '<span class="text-success fw-semibold">Matched</span>' : '<span class="text-danger fw-semibold">Unconfirmed</span>' ?>,
                                Amount <?= (int)$ord['ocr_amount_matched'] === 1 ? '<span class="text-success fw-semibold">Matched</span>' : '<span class="text-danger fw-semibold">Unconfirmed</span>' ?>
                            <?php endif; ?>
                        </div>
                        <?php if (!empty($ord['suspicion_reasons'])): ?>
                            <div class="text-danger mt-1">
                                <strong>Flags:</strong> <?= e($ord['suspicion_reasons']) ?>
                            </div>
                        <?php endif; ?>
                        <?php if (!empty($ord['payment_id']) && !empty($ord['screenshot_path'])): ?>
                            <div class="mt-2">
                                <a href="<?= e(url('view_screenshot.php?payment_id=' . (int)$ord['payment_id'])) ?>" target="_blank" class="btn btn-outline-primary btn-sm">
                                    <i class="bi bi-image me-1"></i>Inspect Payment Screenshot
                                </a>
                            </div>
                        <?php endif; ?>
                    </div>

                    <?php if ($ord['format_type'] === 'physical' && !empty($ord['shipping_address'])): ?>
                        <div class="small text-muted">
                            <strong>Shipping To:</strong> <?= e($ord['shipping_name']) ?> (<?= e($ord['shipping_phone']) ?>) —
                            <?= e($ord['shipping_address']) ?>, <?= e($ord['shipping_city']) ?>, <?= e($ord['shipping_state']) ?> - <?= e($ord['shipping_pincode']) ?>
                        </div>
                    <?php endif; ?>
                </div>

                <div class="col-lg-4">
                    <?php if ($ord['author_approval_status'] === 'pending_author'): ?>
                        <form method="POST" action="<?= e(url('author/orders.php')) ?>" class="p-3 rounded bg-subtle-blue border">
                            <?= csrf_field() ?>
                            <input type="hidden" name="order_item_id" value="<?= (int)$ord['id'] ?>">
                            <label class="form-label small fw-semibold">Author Verification Remarks</label>
                            <textarea name="author_remarks" rows="2" class="form-control form-control-sm mb-2" placeholder="Optional note after verifying UTR & screenshot..."></textarea>
                            <div class="d-flex gap-2">
                                <button type="submit" name="decision" value="approved" class="btn btn-success btn-sm flex-fill">
                                    <?= $ord['format_type'] === 'ebook' ? 'Approve & Unlock eBook' : 'Approve for Shipping' ?>
                                </button>
                                <button type="submit" name="decision" value="rejected" class="btn btn-danger btn-sm flex-fill" onclick="return confirm('Reject this payment proof and cancel the order item?');">
                                    Reject
                                </button>
                            </div>
                        </form>
                    <?php else: ?>
                        <div class="p-3 rounded bg-subtle-blue border small">
                            <div><strong>Decision:</strong> <?= e(status_label($ord['author_approval_status'])) ?></div>
                            <?php if (!empty($ord['author_reviewed_at'])): ?>
                                <div class="text-muted">Reviewed: <?= e(date('d M Y, H:i', strtotime($ord['author_reviewed_at']))) ?></div>
                            <?php endif; ?>
                            <?php if (!empty($ord['author_remarks'])): ?>
                                <div class="mt-1">Note: <?= e($ord['author_remarks']) ?></div>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
<?php else: ?>
    <div class="bn-form-box text-center py-5 text-muted">
        No customer orders found in this view.
    </div>
<?php endif; ?>

<?php require_once __DIR__ . '/../includes/dashboard_footer.php'; ?>
