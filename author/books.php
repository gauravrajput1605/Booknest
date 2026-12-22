<?php
require_once __DIR__ . '/../includes/init.php';

$user = require_role('author');
$pdo = get_db();
$author = get_author_by_user($pdo, (int)$user['id']);
$authorId = (int)$author['id'];
$activeSub = get_active_subscription($pdo, $authorId);

$stmt = $pdo->prepare("
    SELECT b.*, c.name AS category_name,
           bs.admin_remarks, bs.reviewed_at,
           MAX(CASE WHEN bf.format_type = 'ebook' AND bf.is_available = 1 THEN bp.price END) AS ebook_price,
           MAX(CASE WHEN bf.format_type = 'physical' AND bf.is_available = 1 THEN bp.price END) AS physical_price,
           COALESCE(inv.stock_quantity, 0) AS stock_quantity
    FROM books b
    INNER JOIN categories c ON c.id = b.category_id
    LEFT JOIN book_submissions bs ON bs.book_id = b.id
    LEFT JOIN book_formats bf ON bf.book_id = b.id
    LEFT JOIN book_prices bp ON bp.book_id = b.id AND bp.format_type = bf.format_type
    LEFT JOIN inventory inv ON inv.book_id = b.id
    WHERE b.author_id = ?
    GROUP BY b.id
    ORDER BY b.created_at DESC
");
$stmt->execute([$authorId]);
$books = $stmt->fetchAll();

$pageTitle = 'My Books & Prices - ' . APP_NAME;
$activeMenu = 'books';
require_once __DIR__ . '/../includes/dashboard_sidebar.php';
?>

<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4">
    <div>
        <h1 class="h4 fw-bold mb-0">My Books &amp; Pricing</h1>
        <p class="small text-muted mb-0">Update eBook and physical book prices, manage stock, and check approval status.</p>
    </div>
    <?php if ($activeSub): ?>
        <a href="<?= e(url('author/submit_book.php')) ?>" class="btn btn-primary btn-sm">
            <i class="bi bi-plus-lg me-1"></i>Submit New Book
        </a>
    <?php else: ?>
        <a href="<?= e(url('author/subscription.php')) ?>" class="btn btn-danger btn-sm">
            <i class="bi bi-award me-1"></i>Renew Subscription to Publish
        </a>
    <?php endif; ?>
</div>

<?php if (!$activeSub): ?>
    <div class="alert alert-warning small mb-4">
        <strong>Subscription Inactive / Expired:</strong> Your existing books remain safely preserved, but uploading new books or editing book details is disabled until you <a href="<?= e(url('author/subscription.php')) ?>" class="fw-semibold">activate or renew your subscription</a>.
    </div>
<?php endif; ?>

<div class="bn-table-wrap">
    <div class="table-responsive">
        <table class="table align-middle">
            <thead>
                <tr>
                    <th>Book</th>
                    <th>Category</th>
                    <th>eBook Price</th>
                    <th>Physical Price</th>
                    <th>Stock</th>
                    <th>Approval Status</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($books): ?>
                    <?php foreach ($books as $bk): ?>
                        <tr>
                            <td>
                                <div class="d-flex align-items-center gap-2">
                                    <img src="<?= e(cover_url($bk['cover_image'])) ?>" alt="" style="width: 40px; height: 54px; object-fit: cover; border-radius: 4px;">
                                    <div>
                                        <div class="fw-semibold"><?= e($bk['title']) ?></div>
                                        <div class="small text-muted">ISBN: <?= e($bk['isbn'] ?: 'N/A') ?></div>
                                        <?php if (!empty($bk['admin_remarks'])): ?>
                                            <div class="small text-muted">Note: <?= e($bk['admin_remarks']) ?></div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </td>
                            <td class="small"><?= e($bk['category_name']) ?></td>
                            <td><?= $bk['ebook_price'] !== null ? e(format_price($bk['ebook_price'])) : '<span class="text-muted">Disabled</span>' ?></td>
                            <td><?= $bk['physical_price'] !== null ? e(format_price($bk['physical_price'])) : '<span class="text-muted">Disabled</span>' ?></td>
                            <td><?= $bk['physical_price'] !== null ? (int)$bk['stock_quantity'] : '<span class="text-muted">-</span>' ?></td>
                            <td>
                                <span class="badge bg-<?= e(status_badge_class($bk['status'])) ?>">
                                    <?= e(ucfirst($bk['status'])) ?>
                                </span>
                            </td>
                            <td>
                                <?php if ($activeSub): ?>
                                    <a href="<?= e(url('author/edit_book.php?id=' . (int)$bk['id'])) ?>" class="btn btn-outline-primary btn-sm">
                                        Edit / Manage Price
                                    </a>
                                <?php else: ?>
                                    <span class="small text-muted">Subscription Required</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr>
                        <td colspan="7" class="text-center text-muted py-4">No books submitted yet.</td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/dashboard_footer.php'; ?>
