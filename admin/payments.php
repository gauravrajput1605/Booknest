<?php
require_once __DIR__ . '/../includes/init.php';

$user = require_role('admin');
$pdo = get_db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $paymentId = (int)($_POST['payment_id'] ?? 0);
    $action = trim((string)($_POST['action'] ?? ''));
    $remarks = trim((string)($_POST['verification_remarks'] ?? ''));

    if ($paymentId > 0 && in_array($action, ['verify', 'reject_revoke', 'revoke_ebook', 'restore_ebook'], true)) {
        try {
            $pdo->beginTransaction();

            $pStmt = $pdo->prepare("
                SELECT p.*, o.order_number, o.order_status
                FROM payments p
                INNER JOIN orders o ON o.id = p.order_id
                WHERE p.id = ?
                FOR UPDATE
            ");
            $pStmt->execute([$paymentId]);
            $pay = $pStmt->fetch();

            if (!$pay) {
                throw new RuntimeException('Payment record not found.');
            }

            $orderId = (int)$pay['order_id'];
            $itemsStmt = $pdo->prepare("
                SELECT oi.*, b.author_id
                FROM order_items oi
                INNER JOIN books b ON b.id = oi.book_id
                WHERE oi.order_id = ?
                FOR UPDATE
            ");
            $itemsStmt->execute([$orderId]);
            $orderItems = $itemsStmt->fetchAll();

            if ($action === 'verify') {
                $pdo->prepare("
                    UPDATE payments
                    SET verification_status = 'verified', status = 'success', is_suspicious = 0,
                        verified_by = ?, verified_at = NOW(), paid_at = COALESCE(paid_at, NOW()),
                        verification_remarks = ?
                    WHERE id = ?
                ")->execute([$user['id'], $remarks ?: 'Verified by Admin', $paymentId]);

                $pdo->prepare("UPDATE orders SET payment_status = 'paid' WHERE id = ?")->execute([$orderId]);

                // Unlock eBooks on verified payment (0% commission)
                $hasPhysicalPending = false;
                $hasPhysicalAny = false;
                foreach ($orderItems as $it) {
                    if ($it['format_type'] === 'ebook') {
                        $pdo->prepare("UPDATE order_items SET ebook_access = 'unlocked', author_approval_status = 'approved', author_reviewed_by = ?, author_reviewed_at = NOW() WHERE id = ?")
                            ->execute([$user['id'], $it['id']]);
                    } else {
                        $hasPhysicalAny = true;
                        if ($it['author_approval_status'] === 'pending_author') {
                            $hasPhysicalPending = true;
                        }
                    }
                }

                if (!$hasPhysicalPending) {
                    $targetOrderStatus = $hasPhysicalAny ? 'processing' : 'completed';
                    $pdo->prepare("
                        UPDATE orders
                        SET order_status = CASE WHEN order_status = 'placed' THEN ? ELSE order_status END
                        WHERE id = ?
                    ")->execute([$targetOrderStatus, $orderId]);
                }

                log_payment_audit(
                    $pdo,
                    $paymentId,
                    $orderId,
                    (int)$user['id'],
                    'admin',
                    'admin_verified_payment',
                    'Admin verified Payment #' . $paymentId . ' (UTR ' . $pay['utr_number'] . '). Remarks: ' . ($remarks ?: 'None')
                );
                set_flash('success', 'Payment #' . $paymentId . ' marked as Verified.');
            } elseif ($action === 'reject_revoke') {
                $pdo->prepare("
                    UPDATE payments
                    SET verification_status = 'rejected', status = 'failed',
                        verified_by = ?, verified_at = NOW(),
                        verification_remarks = ?
                    WHERE id = ?
                ")->execute([$user['id'], $remarks ?: 'Rejected by Admin after payment verification review', $paymentId]);

                $pdo->prepare("UPDATE orders SET payment_status = 'rejected', order_status = 'cancelled' WHERE id = ?")
                    ->execute([$orderId]);

                $hadEbook = false;
                foreach ($orderItems as $it) {
                    if ($it['format_type'] === 'ebook') {
                        $hadEbook = true;
                        $pdo->prepare("UPDATE order_items SET ebook_access = 'revoked' WHERE id = ?")->execute([$it['id']]);
                    } elseif ($it['author_approval_status'] !== 'rejected') {
                        // Restore physical stock if not already restored by author rejection
                        $pdo->prepare("UPDATE inventory SET stock_quantity = stock_quantity + ? WHERE book_id = ?")
                            ->execute([(int)$it['quantity'], $it['book_id']]);
                        $pdo->prepare("UPDATE order_items SET author_approval_status = 'rejected', author_remarks = ? WHERE id = ?")
                            ->execute(['Rejected by Admin', $it['id']]);
                    }
                }

                log_payment_audit(
                    $pdo,
                    $paymentId,
                    $orderId,
                    (int)$user['id'],
                    'admin',
                    'admin_rejected_payment',
                    'Admin rejected Payment #' . $paymentId . ' (UTR ' . $pay['utr_number'] . '). Remarks: ' . ($remarks ?: 'None')
                );

                if ($hadEbook) {
                    log_payment_audit(
                        $pdo,
                        $paymentId,
                        $orderId,
                        (int)$user['id'],
                        'admin',
                        'ebook_access_revoked',
                        'Revoked eBook access for Order ' . $pay['order_number'] . ' due to payment rejection'
                    );
                }
                set_flash('warning', 'Payment rejected' . ($hadEbook ? ' and eBook access revoked' : '') . '.');
            } elseif ($action === 'revoke_ebook') {
                $pdo->prepare("UPDATE order_items SET ebook_access = 'revoked' WHERE order_id = ? AND format_type = 'ebook'")
                    ->execute([$orderId]);
                $pdo->prepare("UPDATE payments SET verification_remarks = ? WHERE id = ?")
                    ->execute([$remarks ?: 'eBook access revoked by Admin', $paymentId]);

                log_payment_audit(
                    $pdo,
                    $paymentId,
                    $orderId,
                    (int)$user['id'],
                    'admin',
                    'ebook_access_revoked',
                    'Admin manually revoked eBook access for Order ' . $pay['order_number'] . '. Reason: ' . ($remarks ?: 'None')
                );
                set_flash('warning', 'eBook access revoked for Order #' . $pay['order_number'] . '.');
            } elseif ($action === 'restore_ebook') {
                $pdo->prepare("UPDATE order_items SET ebook_access = 'unlocked' WHERE order_id = ? AND format_type = 'ebook'")
                    ->execute([$orderId]);
                log_payment_audit(
                    $pdo,
                    $paymentId,
                    $orderId,
                    (int)$user['id'],
                    'admin',
                    'ebook_access_restored',
                    'Admin restored eBook access for Order ' . $pay['order_number'] . '. Reason: ' . ($remarks ?: 'None')
                );
                set_flash('success', 'eBook access restored for Order #' . $pay['order_number'] . '.');
            }

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            set_flash('danger', $e->getMessage());
        }
    }
    redirect(url('admin/payments.php'));
}

$filter = trim((string)($_GET['filter'] ?? 'all'));
if (!in_array($filter, ['all', 'flagged', 'pending_author', 'auto_unlocked', 'verified', 'rejected'], true)) {
    $filter = 'all';
}

$where = $filter === 'all' ? '' : 'WHERE p.verification_status = ?';
$sql = "
    SELECT p.*, o.order_number, o.order_status,
           u.name AS customer_name, u.email AS customer_email,
           a.pen_name AS primary_author_name,
           SUM(CASE WHEN oi.format_type = 'ebook' THEN 1 ELSE 0 END) AS ebook_items,
           SUM(CASE WHEN oi.format_type = 'ebook' AND oi.ebook_access = 'revoked' THEN 1 ELSE 0 END) AS revoked_ebooks,
           SUM(CASE WHEN oi.format_type = 'physical' THEN 1 ELSE 0 END) AS physical_items
    FROM payments p
    INNER JOIN orders o ON o.id = p.order_id
    INNER JOIN users u ON u.id = p.user_id
    LEFT JOIN authors a ON a.id = p.author_id
    LEFT JOIN order_items oi ON oi.order_id = o.id
    {$where}
    GROUP BY p.id
    ORDER BY (p.verification_status = 'flagged') DESC, p.created_at DESC
";
$stmt = $pdo->prepare($sql);
$stmt->execute($filter === 'all' ? [] : [$filter]);
$payments = $stmt->fetchAll();

// Fetch recent audit logs
$auditLogs = $pdo->query("
    SELECT l.*, o.order_number, u.name AS actor_name
    FROM payment_audit_logs l
    LEFT JOIN orders o ON o.id = l.order_id
    LEFT JOIN users u ON u.id = l.actor_user_id
    ORDER BY l.created_at DESC, l.id DESC
    LIMIT 40
")->fetchAll();

$pageTitle = 'Payment Proofs & Verification - ' . APP_NAME;
$activeMenu = 'payments';
require_once __DIR__ . '/../includes/dashboard_sidebar.php';
?>

<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4">
    <div>
        <h1 class="h4 fw-bold mb-0">Payment Proofs, OCR &amp; Audit Review</h1>
        <p class="small text-muted mb-0">Inspect UTR numbers, uploaded screenshots, OCR comparison matches, suspicious flags, and revoke access if needed.</p>
    </div>
    <div class="btn-group btn-group-sm flex-wrap">
        <a href="?filter=all" class="btn <?= $filter === 'all' ? 'btn-primary' : 'btn-outline-primary' ?>">All</a>
        <a href="?filter=flagged" class="btn <?= $filter === 'flagged' ? 'btn-primary' : 'btn-outline-primary' ?>">Flagged</a>
        <a href="?filter=auto_unlocked" class="btn <?= $filter === 'auto_unlocked' ? 'btn-primary' : 'btn-outline-primary' ?>">Auto-Unlocked eBooks</a>
        <a href="?filter=pending_author" class="btn <?= $filter === 'pending_author' ? 'btn-primary' : 'btn-outline-primary' ?>">Pending Author</a>
        <a href="?filter=verified" class="btn <?= $filter === 'verified' ? 'btn-primary' : 'btn-outline-primary' ?>">Verified</a>
        <a href="?filter=rejected" class="btn <?= $filter === 'rejected' ? 'btn-primary' : 'btn-outline-primary' ?>">Rejected</a>
    </div>
</div>

<?php if ($payments): ?>
    <?php foreach ($payments as $pay): ?>
        <div class="bn-form-box mb-3 p-3 p-md-4 <?= (int)$pay['is_suspicious'] === 1 ? 'border-danger' : '' ?>">
            <div class="row g-3 align-items-start">
                <div class="col-lg-8">
                    <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                        <span class="fw-bold">Payment #<?= (int)$pay['id'] ?> &bull; Order <?= e($pay['order_number']) ?></span>
                        <span class="badge bg-<?= e(status_badge_class($pay['verification_status'])) ?>">
                            <?= e(status_label($pay['verification_status'])) ?>
                        </span>
                        <?php if ((int)$pay['is_suspicious'] === 1): ?>
                            <span class="badge bg-danger"><i class="bi bi-exclamation-triangle me-1"></i>Suspicious</span>
                        <?php endif; ?>
                        <?php if ((int)$pay['revoked_ebooks'] > 0): ?>
                            <span class="badge bg-dark">eBook Access Revoked</span>
                        <?php endif; ?>
                    </div>

                    <div class="row g-2 small mb-2">
                        <div class="col-sm-6">
                            <strong>Customer:</strong> <?= e($pay['customer_name']) ?> (<?= e($pay['customer_email']) ?>)
                        </div>
                        <div class="col-sm-6">
                            <strong>Primary Author:</strong> <?= e($pay['primary_author_name'] ?: 'N/A') ?>
                        </div>
                        <div class="col-sm-6">
                            <strong>UTR:</strong>
                            <?php if ($pay['payment_method'] === 'cod'): ?>
                                <span class="badge bg-info text-dark">Cash on Delivery</span>
                            <?php else: ?>
                                <code><?= e($pay['utr_number'] ?: 'N/A') ?></code> (<?= e(strtoupper($pay['payment_method'])) ?>)
                            <?php endif; ?>
                        </div>
                        <div class="col-sm-6">
                            <strong>Amount:</strong> <span class="fw-bold"><?= e(format_price($pay['amount'])) ?></span>
                            &bull; <strong>Submitted:</strong> <?= e(date('d M Y, H:i', strtotime($pay['submitted_at']))) ?>
                        </div>
                    </div>

                    <?php if ($pay['payment_method'] !== 'cod'): ?>
                        <div class="p-2 rounded bg-subtle-blue border small mb-2">
                            <div>
                                <strong>OCR Comparison:</strong>
                                UTR <?= (int)$pay['ocr_utr_matched'] === 1 ? '<span class="text-success fw-semibold">Matched</span>' : '<span class="text-danger fw-semibold">Not Found</span>' ?> |
                                Amount <?= (int)$pay['ocr_amount_matched'] === 1 ? '<span class="text-success fw-semibold">Matched</span>' : '<span class="text-danger fw-semibold">Not Found</span>' ?>
                            </div>
                            <?php if (!empty($pay['ocr_raw_text'])): ?>
                                <div class="text-muted mt-1" style="font-size: 0.78rem;">
                                    <strong>OCR Text:</strong> <?= e(mb_strimwidth($pay['ocr_raw_text'], 0, 220, '...')) ?>
                                </div>
                            <?php endif; ?>
                            <?php if (!empty($pay['suspicion_reasons'])): ?>
                                <div class="text-danger mt-1">
                                    <strong>Flag Reasons:</strong> <?= e($pay['suspicion_reasons']) ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>

                    <div class="d-flex flex-wrap gap-2 align-items-center">
                        <?php if (!empty($pay['screenshot_path'])): ?>
                            <a href="<?= e(url('view_screenshot.php?payment_id=' . (int)$pay['id'])) ?>" target="_blank" class="btn btn-outline-primary btn-sm">
                                <i class="bi bi-image me-1"></i>View Protected Screenshot
                            </a>
                        <?php endif; ?>
                        <span class="small text-muted">
                            Items: <?= (int)$pay['ebook_items'] ?> eBook, <?= (int)$pay['physical_items'] ?> Physical
                        </span>
                    </div>
                </div>

                <div class="col-lg-4">
                    <form method="POST" action="<?= e(url('admin/payments.php')) ?>" class="p-3 rounded bg-subtle-blue border">
                        <?= csrf_field() ?>
                        <input type="hidden" name="payment_id" value="<?= (int)$pay['id'] ?>">

                        <label class="form-label small fw-semibold">Admin Review Remarks</label>
                        <textarea name="verification_remarks" rows="2" class="form-control form-control-sm mb-2" placeholder="Remarks for audit log..."><?= e($pay['verification_remarks'] ?? '') ?></textarea>

                        <div class="d-grid gap-2">
                            <button type="submit" name="action" value="verify" class="btn btn-success btn-sm">
                                Verify &amp; Clear Payment
                            </button>
                            <button type="submit" name="action" value="reject_revoke" class="btn btn-danger btn-sm" onclick="return confirm('Reject this payment and revoke any eBook access?');">
                                Reject Payment &amp; Revoke Access
                            </button>
                            <?php if ((int)$pay['ebook_items'] > 0): ?>
                                <?php if ((int)$pay['revoked_ebooks'] === 0): ?>
                                    <button type="submit" name="action" value="revoke_ebook" class="btn btn-outline-danger btn-sm">
                                        Revoke eBook Access Only
                                    </button>
                                <?php else: ?>
                                    <button type="submit" name="action" value="restore_ebook" class="btn btn-outline-primary btn-sm">
                                        Restore eBook Access
                                    </button>
                                <?php endif; ?>
                            <?php endif; ?>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
<?php else: ?>
    <div class="bn-form-box text-center py-4 text-muted mb-4">No payment records match this filter.</div>
<?php endif; ?>

<!-- Audit Logs Table -->
<div class="bn-table-wrap mt-4">
    <div class="p-3 border-bottom">
        <h2 class="h6 fw-semibold mb-0">Payment Verification &amp; Access Audit Log</h2>
    </div>
    <div class="table-responsive">
        <table class="table align-middle">
            <thead>
                <tr>
                    <th>Timestamp</th>
                    <th>Action</th>
                    <th>Actor</th>
                    <th>Order #</th>
                    <th>Details</th>
                    <th>IP</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($auditLogs): ?>
                    <?php foreach ($auditLogs as $log): ?>
                        <tr>
                            <td class="small text-muted text-nowrap"><?= e(date('d M Y, H:i:s', strtotime($log['created_at']))) ?></td>
                            <td><span class="bn-format-pill"><?= e($log['action']) ?></span></td>
                            <td class="small">
                                <?= e($log['actor_name'] ?: 'System') ?>
                                <div class="text-muted"><?= e(ucfirst($log['actor_role'])) ?></div>
                            </td>
                            <td class="small fw-semibold"><?= e($log['order_number'] ?: '-') ?></td>
                            <td class="small"><?= e($log['details']) ?></td>
                            <td class="small text-muted"><?= e($log['ip_address'] ?: '-') ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr><td colspan="6" class="text-center text-muted py-4">No audit events recorded yet.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/dashboard_footer.php'; ?>
