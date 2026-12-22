<?php
require_once __DIR__ . '/../includes/init.php';

$user = require_role('admin');
$pdo = get_db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $reviewId = (int)($_POST['review_id'] ?? 0);
    $action = trim((string)($_POST['action'] ?? ''));

    if ($reviewId > 0) {
        if ($action === 'hide' || $action === 'visible') {
            $newStatus = $action === 'hide' ? 'hidden' : 'visible';
            $pdo->prepare("UPDATE reviews SET status = ? WHERE id = ?")->execute([$newStatus, $reviewId]);
            set_flash('success', 'Review visibility updated.');
        } elseif ($action === 'delete') {
            $pdo->prepare("DELETE FROM reviews WHERE id = ?")->execute([$reviewId]);
            set_flash('info', 'Review deleted.');
        }
    }
    redirect(url('admin/reviews.php'));
}

$reviews = $pdo->query("
    SELECT r.*, b.title AS book_title, u.name AS customer_name
    FROM reviews r
    INNER JOIN books b ON b.id = r.book_id
    INNER JOIN users u ON u.id = r.user_id
    ORDER BY r.created_at DESC
")->fetchAll();

$pageTitle = 'Manage Reviews - ' . APP_NAME;
$activeMenu = 'reviews';
require_once __DIR__ . '/../includes/dashboard_sidebar.php';
?>

<div class="mb-4">
    <h1 class="h4 fw-bold mb-0">Manage Book Reviews</h1>
    <p class="small text-muted mb-0">Moderate customer ratings and reviews shown on book pages.</p>
</div>

<div class="bn-table-wrap">
    <div class="table-responsive">
        <table class="table align-middle">
            <thead>
                <tr>
                    <th>Book</th>
                    <th>Reviewer</th>
                    <th>Rating</th>
                    <th>Comment</th>
                    <th>Status</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($reviews): ?>
                    <?php foreach ($reviews as $rev): ?>
                        <tr>
                            <td class="small fw-semibold"><?= e($rev['book_title']) ?></td>
                            <td class="small"><?= e($rev['customer_name']) ?></td>
                            <td class="text-warning small text-nowrap"><?= (int)$rev['rating'] ?> / 5</td>
                            <td class="small" style="max-width: 300px;"><?= e($rev['comment']) ?></td>
                            <td>
                                <span class="badge bg-<?= e(status_badge_class($rev['status'])) ?>">
                                    <?= e(ucfirst($rev['status'])) ?>
                                </span>
                            </td>
                            <td class="text-nowrap">
                                <form method="POST" action="<?= e(url('admin/reviews.php')) ?>" class="d-inline">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="review_id" value="<?= (int)$rev['id'] ?>">
                                    <?php if ($rev['status'] === 'visible'): ?>
                                        <button type="submit" name="action" value="hide" class="btn btn-outline-secondary btn-sm">Hide</button>
                                    <?php else: ?>
                                        <button type="submit" name="action" value="visible" class="btn btn-outline-success btn-sm">Show</button>
                                    <?php endif; ?>
                                    <button type="submit" name="action" value="delete" class="btn btn-outline-danger btn-sm" onclick="return confirm('Delete this review?');">Delete</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr><td colspan="6" class="text-center text-muted py-4">No reviews submitted yet.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/dashboard_footer.php'; ?>
