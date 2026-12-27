<?php
require_once __DIR__ . '/../includes/init.php';

$user = require_role('customer');
$pdo = get_db();

$stmt = $pdo->prepare("
    SELECT o.id AS order_id, o.order_number, o.is_demo, o.payment_status, o.created_at AS purchased_at,
           oi.ebook_access,
           p.verification_status, p.transaction_id,
           b.id AS book_id, b.title, b.cover_image, b.ebook_file,
           a.pen_name AS author_name,
           COALESCE(d.download_count, 0) AS download_count,
           d.last_downloaded_at
    FROM orders o
    INNER JOIN order_items oi ON oi.order_id = o.id
    INNER JOIN books b ON b.id = oi.book_id
    INNER JOIN authors a ON a.id = b.author_id
    LEFT JOIN payments p ON p.order_id = o.id
    LEFT JOIN downloads d ON d.order_id = o.id AND d.book_id = b.id AND d.user_id = o.user_id
    WHERE o.user_id = ? AND oi.format_type = 'ebook'
    ORDER BY o.created_at DESC
");
$stmt->execute([$user['id']]);
$ebooks = $stmt->fetchAll();

$pageTitle = 'Purchased eBooks - ' . APP_NAME;
$activeMenu = 'ebooks';
require_once __DIR__ . '/../includes/dashboard_sidebar.php';
?>

<div class="mb-4">
    <h1 class="h4 fw-bold mb-0">My Purchased eBooks</h1>
    <p class="small text-muted mb-0">Download your eBook PDFs once the Author or Admin verifies your payment.</p>
</div>

<div class="bn-table-wrap">
    <div class="table-responsive">
        <table class="table align-middle">
            <thead>
                <tr>
                    <th>Book</th>
                    <th>Order #</th>
                    <th>Status</th>
                    <th>Downloads</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($ebooks): ?>
                    <?php foreach ($ebooks as $eb): ?>
                        <?php $canDownload = ($eb['ebook_access'] === 'unlocked' && $eb['verification_status'] !== 'rejected' && !empty($eb['ebook_file'])); ?>
                        <tr>
                            <td>
                                <div class="d-flex align-items-center gap-2">
                                    <img src="<?= e(cover_url($eb['cover_image'])) ?>" alt="" style="width: 40px; height: 54px; object-fit: cover; border-radius: 4px;">
                                    <div>
                                        <div class="fw-semibold"><?= e($eb['title']) ?></div>
                                        <div class="small text-muted">by <?= e($eb['author_name']) ?></div>
                                    </div>
                                </div>
                            </td>
                            <td class="small">
                                <?= e($eb['order_number']) ?>
                                <?php if ((int)($eb['is_demo'] ?? 0) === 1): ?>
                                    <span class="badge bg-info ms-1">DEMO</span>
                                <?php endif; ?>
                                <div class="text-muted"><?= e(date('d M Y', strtotime($eb['purchased_at']))) ?></div>
                            </td>
                            <td>
                                <span class="badge bg-<?= e(status_badge_class($eb['ebook_access'])) ?>">
                                    <?= e(status_label($eb['ebook_access'])) ?>
                                </span>
                                <?php if ($eb['verification_status'] === 'flagged'): ?>
                                    <span class="badge bg-warning text-dark">Under Review</span>
                                <?php endif; ?>
                            </td>
                            <td class="small">
                                <?= (int)$eb['download_count'] ?> times
                                <?php if (!empty($eb['last_downloaded_at'])): ?>
                                    <div class="text-muted" style="font-size: 0.75rem;">Last: <?= e(date('d M Y', strtotime($eb['last_downloaded_at']))) ?></div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($canDownload): ?>
                                    <a href="<?= e(url('download_ebook.php?book_id=' . (int)$eb['book_id'] . '&order_id=' . (int)$eb['order_id'])) ?>" class="btn btn-success btn-sm">
                                        <i class="bi bi-download me-1"></i>Download PDF
                                    </a>
                                <?php elseif ($eb['ebook_access'] === 'revoked' || $eb['verification_status'] === 'rejected'): ?>
                                    <span class="small text-danger fw-semibold">Access Revoked</span>
                                <?php elseif ($eb['payment_status'] === 'failed'): ?>
                                    <span class="badge bg-danger">Payment Failed (Locked)</span>
                                <?php else: ?>
                                    <span class="badge bg-warning text-dark">Pending Payment</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr>
                        <td colspan="5" class="text-center text-muted py-4">
                            You have not purchased any eBooks yet.
                            <a href="<?= e(url('books.php?format=ebook')) ?>">Browse eBooks</a>
                        </td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/dashboard_footer.php'; ?>
