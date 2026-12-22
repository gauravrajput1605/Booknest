<?php
require_once __DIR__ . '/../includes/init.php';

$user = require_role('admin');
$pdo = get_db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $submissionId = (int)($_POST['submission_id'] ?? 0);
    $bookId = (int)($_POST['book_id'] ?? 0);
    $decision = trim((string)($_POST['decision'] ?? ''));
    $remarks = trim((string)($_POST['admin_remarks'] ?? ''));

    if ($submissionId > 0 && $bookId > 0 && in_array($decision, ['approved', 'rejected'], true)) {
        try {
            $pdo->beginTransaction();

            $subUpd = $pdo->prepare("
                UPDATE book_submissions
                SET submission_status = ?, admin_remarks = ?, reviewed_by = ?, reviewed_at = NOW()
                WHERE id = ? AND book_id = ?
            ");
            $subUpd->execute([$decision, $remarks ?: null, $user['id'], $submissionId, $bookId]);

            $bookUpd = $pdo->prepare("
                UPDATE books
                SET status = ?, published_at = CASE WHEN ? = 'approved' THEN COALESCE(published_at, NOW()) ELSE published_at END
                WHERE id = ?
            ");
            $bookUpd->execute([$decision, $decision, $bookId]);

            $pdo->commit();
            set_flash('success', 'Book submission marked as ' . ucfirst($decision) . '.');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            set_flash('danger', 'Could not process review decision.');
        }
    }
    redirect(url('admin/submissions.php'));
}

$filter = trim((string)($_GET['status'] ?? 'pending'));
if (!in_array($filter, ['pending', 'approved', 'rejected', 'all'], true)) {
    $filter = 'pending';
}

$where = $filter === 'all' ? '' : 'WHERE bs.submission_status = ?';
$sql = "
    SELECT bs.*, b.title, b.isbn, b.description, b.cover_image, b.ebook_file, b.language, b.pages,
           a.pen_name AS author_name,
           c.name AS category_name,
           MAX(CASE WHEN bf.format_type = 'ebook' AND bf.is_available = 1 THEN bp.price END) AS ebook_price,
           MAX(CASE WHEN bf.format_type = 'physical' AND bf.is_available = 1 THEN bp.price END) AS physical_price,
           COALESCE(inv.stock_quantity, 0) AS stock_quantity
    FROM book_submissions bs
    INNER JOIN books b ON b.id = bs.book_id
    INNER JOIN authors a ON a.id = bs.author_id
    INNER JOIN categories c ON c.id = b.category_id
    LEFT JOIN book_formats bf ON bf.book_id = b.id
    LEFT JOIN book_prices bp ON bp.book_id = b.id AND bp.format_type = bf.format_type
    LEFT JOIN inventory inv ON inv.book_id = b.id
    {$where}
    GROUP BY bs.id
    ORDER BY bs.submitted_at DESC
";
$stmt = $pdo->prepare($sql);
$stmt->execute($filter === 'all' ? [] : [$filter]);
$submissions = $stmt->fetchAll();

$pageTitle = 'Book Approvals - ' . APP_NAME;
$activeMenu = 'submissions';
require_once __DIR__ . '/../includes/dashboard_sidebar.php';
?>

<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4">
    <div>
        <h1 class="h4 fw-bold mb-0">Book Publication Approvals</h1>
        <p class="small text-muted mb-0">Review submitted books before they become visible in the public bookstore.</p>
    </div>
    <div class="btn-group btn-group-sm">
        <a href="?status=pending" class="btn <?= $filter === 'pending' ? 'btn-primary' : 'btn-outline-primary' ?>">Pending</a>
        <a href="?status=approved" class="btn <?= $filter === 'approved' ? 'btn-primary' : 'btn-outline-primary' ?>">Approved</a>
        <a href="?status=rejected" class="btn <?= $filter === 'rejected' ? 'btn-primary' : 'btn-outline-primary' ?>">Rejected</a>
        <a href="?status=all" class="btn <?= $filter === 'all' ? 'btn-primary' : 'btn-outline-primary' ?>">All</a>
    </div>
</div>

<?php if ($submissions): ?>
    <?php foreach ($submissions as $sub): ?>
        <div class="bn-form-box mb-4 p-3 p-md-4">
            <div class="row g-3 align-items-start">
                <div class="col-md-2 text-center">
                    <img src="<?= e(cover_url($sub['cover_image'])) ?>" alt="" style="max-height: 150px; max-width: 100%; border-radius: 4px; border: 1px solid #d6e6f5;">
                </div>
                <div class="col-md-6">
                    <div class="d-flex align-items-center gap-2 mb-1">
                        <h2 class="h6 fw-bold mb-0"><?= e($sub['title']) ?></h2>
                        <span class="badge bg-<?= e(status_badge_class($sub['submission_status'])) ?>">
                            <?= e(ucfirst($sub['submission_status'])) ?>
                        </span>
                    </div>
                    <div class="small text-muted mb-2">
                        Author: <strong><?= e($sub['author_name']) ?></strong> &bull;
                        Category: <?= e($sub['category_name']) ?> &bull;
                        ISBN: <?= e($sub['isbn'] ?: 'N/A') ?>
                    </div>
                    <p class="small mb-2"><?= nl2br(e($sub['description'])) ?></p>
                    <div class="small text-muted">
                        <strong>eBook:</strong> <?= $sub['ebook_price'] !== null ? e(format_price($sub['ebook_price'])) : 'Not enabled' ?> |
                        <strong>Physical:</strong> <?= $sub['physical_price'] !== null ? e(format_price($sub['physical_price'])) . ' (Stock: ' . (int)$sub['stock_quantity'] . ')' : 'Not enabled' ?>
                    </div>
                    <?php if (!empty($sub['ebook_file'])): ?>
                        <div class="mt-2">
                            <a href="<?= e(url('download_ebook.php?book_id=' . (int)$sub['book_id'])) ?>" class="btn btn-outline-primary btn-sm">
                                <i class="bi bi-file-earmark-pdf me-1"></i>Inspect Submitted PDF
                            </a>
                        </div>
                    <?php endif; ?>
                </div>
                <div class="col-md-4">
                    <form method="POST" action="<?= e(url('admin/submissions.php')) ?>" class="p-3 bg-subtle-blue border rounded">
                        <?= csrf_field() ?>
                        <input type="hidden" name="submission_id" value="<?= (int)$sub['id'] ?>">
                        <input type="hidden" name="book_id" value="<?= (int)$sub['book_id'] ?>">

                        <label class="form-label small fw-semibold">Admin Remarks</label>
                        <textarea name="admin_remarks" rows="2" class="form-control form-control-sm mb-2" placeholder="Optional feedback for author..."><?= e($sub['admin_remarks'] ?? '') ?></textarea>

                        <div class="d-flex gap-2">
                            <button type="submit" name="decision" value="approved" class="btn btn-success btn-sm flex-fill">Approve</button>
                            <button type="submit" name="decision" value="rejected" class="btn btn-danger btn-sm flex-fill">Reject</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
<?php else: ?>
    <div class="bn-form-box text-center py-5 text-muted">
        No submissions found for this filter.
    </div>
<?php endif; ?>

<?php require_once __DIR__ . '/../includes/dashboard_footer.php'; ?>
