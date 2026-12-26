<?php
require_once __DIR__ . '/../includes/init.php';

$user = require_role('admin');
$pdo = get_db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $bookId = (int)($_POST['book_id'] ?? 0);
    $ebookPrice = trim((string)($_POST['ebook_price'] ?? ''));
    $physicalPrice = trim((string)($_POST['physical_price'] ?? ''));
    $stockQty = (int)($_POST['stock_quantity'] ?? 0);
    $isFeatured = isset($_POST['is_featured']) ? 1 : 0;
    $status = trim((string)($_POST['status'] ?? 'approved'));

    if ($bookId > 0 && in_array($status, ['approved', 'pending', 'rejected', 'archived'], true)) {
        try {
            $pdo->beginTransaction();

            $updBook = $pdo->prepare("UPDATE books SET is_featured = ?, status = ? WHERE id = ?");
            $updBook->execute([$isFeatured, $status, $bookId]);

            $priceUpsert = $pdo->prepare("
                INSERT INTO book_prices (book_id, format_type, price)
                VALUES (?, ?, ?)
                ON DUPLICATE KEY UPDATE price = VALUES(price)
            ");
            if ($ebookPrice !== '' && (float)$ebookPrice > 0) {
                $priceUpsert->execute([$bookId, 'ebook', round((float)$ebookPrice, 2)]);
            }
            if ($physicalPrice !== '' && (float)$physicalPrice > 0) {
                $priceUpsert->execute([$bookId, 'physical', round((float)$physicalPrice, 2)]);
            }

            $invUpsert = $pdo->prepare("
                INSERT INTO inventory (book_id, stock_quantity, low_stock_threshold)
                VALUES (?, ?, 5)
                ON DUPLICATE KEY UPDATE stock_quantity = VALUES(stock_quantity)
            ");
            $invUpsert->execute([$bookId, max(0, $stockQty)]);

            $pdo->commit();
            set_flash('success', 'Book pricing, stock, and status updated.');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            set_flash('danger', 'Failed to update book.');
        }
    }
    redirect(url('admin/books.php'));
}

$books = $pdo->query("
    SELECT b.*, a.pen_name AS author_name, c.name AS category_name,
           MAX(CASE WHEN bf.format_type = 'ebook' AND bf.is_available = 1 THEN bp.price END) AS ebook_price,
           MAX(CASE WHEN bf.format_type = 'physical' AND bf.is_available = 1 THEN bp.price END) AS physical_price,
           COALESCE(inv.stock_quantity, 0) AS stock_quantity
    FROM books b
    INNER JOIN authors a ON a.id = b.author_id
    INNER JOIN categories c ON c.id = b.category_id
    LEFT JOIN book_formats bf ON bf.book_id = b.id
    LEFT JOIN book_prices bp ON bp.book_id = b.id AND bp.format_type = bf.format_type
    LEFT JOIN inventory inv ON inv.book_id = b.id
    GROUP BY b.id
    ORDER BY b.created_at DESC
")->fetchAll();

$pageTitle = 'Manage Books & Stock - ' . APP_NAME;
$activeMenu = 'books';
require_once __DIR__ . '/../includes/dashboard_sidebar.php';
?>

<div class="mb-4">
    <h1 class="h4 fw-bold mb-0">Manage Published Books, Prices &amp; Stock</h1>
    <p class="small text-muted mb-0">Adjust eBook and physical book prices, update inventory stock, and feature books on the homepage.</p>
</div>

<div class="bn-table-wrap">
    <div class="table-responsive">
        <table class="table align-middle">
            <thead>
                <tr>
                    <th>Book</th>
                    <th>eBook (<?= CURRENCY_SYMBOL ?>)</th>
                    <th>Physical (<?= CURRENCY_SYMBOL ?>)</th>
                    <th>Stock</th>
                    <th>Status</th>
                    <th>Featured</th>
                    <th>Save</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($books as $bk): ?>
                    <tr>
                        <form method="POST" action="<?= e(url('admin/books.php')) ?>">
                            <?= csrf_field() ?>
                            <input type="hidden" name="book_id" value="<?= (int)$bk['id'] ?>">

                            <td>
                                <div class="d-flex align-items-center gap-2">
                                    <img src="<?= e(cover_url($bk['cover_image'] ?? null)) ?>" alt="" class="bn-thumb-sm">
                                    <div>
                                        <div class="fw-semibold"><?= e($bk['title']) ?></div>
                                        <div class="small text-muted">by <?= e($bk['author_name']) ?> &bull; <?= e($bk['category_name']) ?></div>
                                    </div>
                                </div>
                            </td>
                            <td style="width: 115px;">
                                <?php if ($bk['ebook_price'] !== null): ?>
                                    <input type="number" step="0.01" min="1" name="ebook_price" class="form-control form-control-sm" value="<?= e((string)$bk['ebook_price']) ?>">
                                <?php else: ?>
                                    <span class="small text-muted">N/A</span>
                                <?php endif; ?>
                            </td>
                            <td style="width: 115px;">
                                <?php if ($bk['physical_price'] !== null): ?>
                                    <input type="number" step="0.01" min="1" name="physical_price" class="form-control form-control-sm" value="<?= e((string)$bk['physical_price']) ?>">
                                <?php else: ?>
                                    <span class="small text-muted">N/A</span>
                                <?php endif; ?>
                            </td>
                            <td style="width: 90px;">
                                <input type="number" min="0" name="stock_quantity" class="form-control form-control-sm" value="<?= (int)$bk['stock_quantity'] ?>">
                            </td>
                            <td style="width: 130px;">
                                <select name="status" class="form-select form-select-sm">
                                    <?php foreach (['approved', 'pending', 'rejected', 'archived'] as $st): ?>
                                        <option value="<?= $st ?>" <?= $bk['status'] === $st ? 'selected' : '' ?>><?= ucfirst($st) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                            <td class="text-center">
                                <input type="checkbox" name="is_featured" value="1" class="form-check-input" <?= (int)$bk['is_featured'] === 1 ? 'checked' : '' ?>>
                            </td>
                            <td>
                                <button type="submit" class="btn btn-primary btn-sm">Update</button>
                            </td>
                        </form>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/dashboard_footer.php'; ?>
