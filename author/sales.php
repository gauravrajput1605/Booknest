<?php
require_once __DIR__ . '/../includes/init.php';

$user = require_role('author');
$pdo = get_db();
$author = get_author_by_user($pdo, (int)$user['id']);
$authorId = (int)$author['id'];

$summaryStmt = $pdo->prepare("
    SELECT COALESCE(SUM(oi.quantity), 0) AS total_units,
           COALESCE(SUM(oi.subtotal), 0) AS total_sales,
           COALESCE(SUM(CASE WHEN oi.format_type = 'ebook' THEN oi.subtotal ELSE 0 END), 0) AS ebook_sales,
           COALESCE(SUM(CASE WHEN oi.format_type = 'physical' THEN oi.subtotal ELSE 0 END), 0) AS physical_sales
    FROM order_items oi
    INNER JOIN orders o ON o.id = oi.order_id
    INNER JOIN books b ON b.id = oi.book_id
    WHERE b.author_id = ? AND o.payment_status = 'paid'
");
$summaryStmt->execute([$authorId]);
$summary = $summaryStmt->fetch();

$historyStmt = $pdo->prepare("
    SELECT oi.format_type, oi.quantity, oi.unit_price, oi.subtotal,
           o.order_number, o.order_status, o.payment_status, o.is_demo, o.created_at AS order_date,
           b.title AS book_title,
           p.utr_number, p.transaction_id, p.payment_method, p.verification_status
    FROM order_items oi
    INNER JOIN orders o ON o.id = oi.order_id
    INNER JOIN books b ON b.id = oi.book_id
    LEFT JOIN payments p ON p.order_id = o.id
    WHERE b.author_id = ? AND o.payment_status != 'rejected' AND o.order_status != 'cancelled'
    ORDER BY o.created_at DESC
");
$historyStmt->execute([$authorId]);
$salesHistory = $historyStmt->fetchAll();

$pageTitle = 'Sales History - ' . APP_NAME;
$activeMenu = 'sales';
require_once __DIR__ . '/../includes/dashboard_sidebar.php';
?>

<div class="mb-4">
    <h1 class="h4 fw-bold mb-0">Direct Book Sales History</h1>
    <p class="small text-muted mb-0">BookNest charges <strong>0% sales commission</strong>. You keep 100% of your book sales revenue.</p>
</div>

<div class="row g-3 mb-4">
    <div class="col-sm-6 col-xl-3">
        <div class="bn-stat-box">
            <div class="small text-muted">Total Copies Sold (Verified)</div>
            <div class="bn-stat-value"><?= (int)$summary['total_units'] ?></div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="bn-stat-box">
            <div class="small text-muted">eBook Sales (100% Yours)</div>
            <div class="bn-stat-value"><?= e(format_price($summary['ebook_sales'])) ?></div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="bn-stat-box">
            <div class="small text-muted">Physical Sales (100% Yours)</div>
            <div class="bn-stat-value"><?= e(format_price($summary['physical_sales'])) ?></div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="bn-stat-box">
            <div class="small text-muted">Total Verified Revenue</div>
            <div class="bn-stat-value"><?= e(format_price($summary['total_sales'])) ?></div>
        </div>
    </div>
</div>

<div class="bn-table-wrap">
    <div class="p-3 border-bottom">
        <h2 class="h6 fw-semibold mb-0">Order-by-Order Sales Breakdown</h2>
    </div>
    <div class="table-responsive">
        <table class="table align-middle">
            <thead>
                <tr>
                    <th>Order #</th>
                    <th>Date</th>
                    <th>Book</th>
                    <th>Format</th>
                    <th>Qty</th>
                    <th>Amount (100% Author)</th>
                    <th>Payment</th>
                    <th>Order Status</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($salesHistory): ?>
                    <?php foreach ($salesHistory as $row): ?>
                        <tr>
                            <td class="small fw-semibold">
                                <?= e($row['order_number']) ?>
                                <?php if ((int)($row['is_demo'] ?? 0) === 1): ?>
                                    <span class="badge bg-info ms-1">DEMO</span>
                                <?php endif; ?>
                            </td>
                            <td class="small text-muted"><?= e(date('d M Y', strtotime($row['order_date']))) ?></td>
                            <td class="fw-semibold"><?= e($row['book_title']) ?></td>
                            <td><span class="bn-format-pill"><?= e(format_badge_label($row['format_type'])) ?></span></td>
                            <td><?= (int)$row['quantity'] ?></td>
                            <td class="fw-semibold text-success"><?= e(format_price($row['subtotal'])) ?></td>
                            <td class="small">
                                <?php if ((int)($row['is_demo'] ?? 0) === 1 && $row['payment_status'] === 'paid'): ?>
                                    <span class="badge bg-success">PAID (DEMO)</span>
                                <?php else: ?>
                                    <span class="badge bg-<?= e(status_badge_class($row['verification_status'] ?: $row['payment_status'])) ?>">
                                        <?= e(status_label($row['verification_status'] ?: $row['payment_status'])) ?>
                                    </span>
                                <?php endif; ?>
                            </td>
                            <td class="small">
                                <span class="badge bg-<?= e(status_badge_class($row['order_status'])) ?>">
                                    <?= e(status_label($row['order_status'])) ?>
                                </span>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr>
                        <td colspan="8" class="text-center text-muted py-4">No sales recorded yet.</td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/dashboard_footer.php'; ?>
