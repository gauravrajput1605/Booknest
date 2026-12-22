<?php
require_once __DIR__ . '/../includes/init.php';

$user = require_role('author');
$pdo = get_db();
$author = get_author_by_user($pdo, (int)$user['id']);
require_active_subscription($pdo, (int)$author['id']);
$bookId = (int)($_GET['id'] ?? 0);

$stmt = $pdo->prepare("
    SELECT b.*,
           MAX(CASE WHEN bf.format_type = 'ebook' AND bf.is_available = 1 THEN 1 ELSE 0 END) AS has_ebook,
           MAX(CASE WHEN bf.format_type = 'physical' AND bf.is_available = 1 THEN 1 ELSE 0 END) AS has_physical,
           MAX(CASE WHEN bp.format_type = 'ebook' THEN bp.price END) AS ebook_price,
           MAX(CASE WHEN bp.format_type = 'physical' THEN bp.price END) AS physical_price,
           COALESCE(inv.stock_quantity, 0) AS stock_quantity
    FROM books b
    LEFT JOIN book_formats bf ON bf.book_id = b.id
    LEFT JOIN book_prices bp ON bp.book_id = b.id
    LEFT JOIN inventory inv ON inv.book_id = b.id
    WHERE b.id = ? AND b.author_id = ?
    GROUP BY b.id
    LIMIT 1
");
$stmt->execute([$bookId, $author['id']]);
$book = $stmt->fetch();

if (!$book) {
    set_flash('danger', 'Book not found in your author account.');
    redirect(url('author/books.php'));
}

$categories = $pdo->query("SELECT id, name FROM categories ORDER BY name ASC")->fetchAll();

$currentMode = 'both';
if ((int)$book['has_ebook'] === 1 && (int)$book['has_physical'] === 0) {
    $currentMode = 'ebook';
} elseif ((int)$book['has_ebook'] === 0 && (int)$book['has_physical'] === 1) {
    $currentMode = 'physical';
}

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $title = trim((string)($_POST['title'] ?? ''));
    $categoryId = (int)($_POST['category_id'] ?? 0);
    $isbn = trim((string)($_POST['isbn'] ?? ''));
    $language = trim((string)($_POST['language'] ?? 'English'));
    $pages = trim((string)($_POST['pages'] ?? ''));
    $year = trim((string)($_POST['publication_year'] ?? ''));
    $description = trim((string)($_POST['description'] ?? ''));
    $formatMode = trim((string)($_POST['format_mode'] ?? 'both'));
    $ebookPrice = (float)($_POST['ebook_price'] ?? 0);
    $physicalPrice = (float)($_POST['physical_price'] ?? 0);
    $stockQty = (int)($_POST['stock_quantity'] ?? 0);
    $resubmit = isset($_POST['resubmit_review']);

    $needEbook = in_array($formatMode, ['ebook', 'both'], true);
    $needPhysical = in_array($formatMode, ['physical', 'both'], true);

    if ($title === '') $errors[] = 'Title is required.';
    if ($categoryId <= 0) $errors[] = 'Category is required.';
    if ($description === '') $errors[] = 'Description is required.';
    if ($needEbook && $ebookPrice <= 0) $errors[] = 'eBook price must be greater than 0.';
    if ($needPhysical && $physicalPrice <= 0) $errors[] = 'Physical book price must be greater than 0.';
    if ($needPhysical && $stockQty < 0) $errors[] = 'Stock quantity cannot be negative.';

    $coverFile = $book['cover_image'];
    if (isset($_FILES['cover_image']) && $_FILES['cover_image']['error'] !== UPLOAD_ERR_NO_FILE) {
        $res = upload_cover_image($_FILES['cover_image']);
        if (!$res['ok']) {
            $errors[] = $res['error'];
        } else {
            $coverFile = $res['filename'];
        }
    }

    $ebookFile = $book['ebook_file'];
    if (isset($_FILES['ebook_file']) && $_FILES['ebook_file']['error'] !== UPLOAD_ERR_NO_FILE) {
        $res = upload_ebook_pdf($_FILES['ebook_file']);
        if (!$res['ok']) {
            $errors[] = $res['error'];
        } else {
            $ebookFile = $res['filename'];
        }
    }

    if ($needEbook && empty($ebookFile)) {
        $errors[] = 'Please upload an eBook PDF file when eBook format is enabled.';
    }

    if (!$errors) {
        try {
            $pdo->beginTransaction();

            $newStatus = $book['status'];
            if ($resubmit && $book['status'] === 'rejected') {
                $newStatus = 'pending';
            }

            $upd = $pdo->prepare("
                UPDATE books
                SET category_id = ?, title = ?, isbn = ?, description = ?,
                    language = ?, pages = ?, publication_year = ?,
                    cover_image = ?, ebook_file = ?, status = ?
                WHERE id = ? AND author_id = ?
            ");
            $upd->execute([
                $categoryId,
                $title,
                $isbn ?: null,
                $description,
                $language ?: 'English',
                $pages !== '' ? (int)$pages : null,
                $year !== '' ? (int)$year : null,
                $coverFile,
                $ebookFile,
                $newStatus,
                $bookId,
                $author['id'],
            ]);

            $fmtUpsert = $pdo->prepare("
                INSERT INTO book_formats (book_id, format_type, is_available)
                VALUES (?, ?, ?)
                ON DUPLICATE KEY UPDATE is_available = VALUES(is_available)
            ");
            $fmtUpsert->execute([$bookId, 'ebook', $needEbook ? 1 : 0]);
            $fmtUpsert->execute([$bookId, 'physical', $needPhysical ? 1 : 0]);

            $priceUpsert = $pdo->prepare("
                INSERT INTO book_prices (book_id, format_type, price)
                VALUES (?, ?, ?)
                ON DUPLICATE KEY UPDATE price = VALUES(price)
            ");
            if ($needEbook) {
                $priceUpsert->execute([$bookId, 'ebook', round($ebookPrice, 2)]);
            }
            if ($needPhysical) {
                $priceUpsert->execute([$bookId, 'physical', round($physicalPrice, 2)]);
            }

            $invUpsert = $pdo->prepare("
                INSERT INTO inventory (book_id, stock_quantity, low_stock_threshold)
                VALUES (?, ?, 5)
                ON DUPLICATE KEY UPDATE stock_quantity = VALUES(stock_quantity)
            ");
            $invUpsert->execute([$bookId, $needPhysical ? $stockQty : 0]);

            if ($resubmit && $book['status'] === 'rejected') {
                $pdo->prepare("UPDATE book_submissions SET submission_status = 'pending', reviewed_at = NULL WHERE book_id = ?")
                    ->execute([$bookId]);
            }

            $pdo->commit();
            set_flash('success', 'Book details, independent prices, and stock updated successfully.');
            redirect(url('author/books.php'));
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $errors[] = 'Could not update book. Please try again.';
        }
    }
}

$pageTitle = 'Edit Book & Pricing - ' . APP_NAME;
$activeMenu = 'books';
require_once __DIR__ . '/../includes/dashboard_sidebar.php';
?>

<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4">
    <div>
        <h1 class="h4 fw-bold mb-0">Edit Book &amp; Manage Prices</h1>
        <p class="small text-muted mb-0">
            Status:
            <span class="badge bg-<?= e(status_badge_class($book['status'])) ?>"><?= e(ucfirst($book['status'])) ?></span>
        </p>
    </div>
    <a href="<?= e(url('author/books.php')) ?>" class="btn btn-outline-primary btn-sm">Back to My Books</a>
</div>

<?php if ($errors): ?>
    <div class="alert alert-danger small">
        <ul class="mb-0 ps-3">
            <?php foreach ($errors as $err): ?>
                <li><?= e($err) ?></li>
            <?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>

<form method="POST" action="<?= e(url('author/edit_book.php?id=' . $bookId)) ?>" enctype="multipart/form-data" class="bn-form-box">
    <?= csrf_field() ?>

    <div class="row g-3">
        <div class="col-md-8">
            <label class="form-label small fw-semibold">Book Title *</label>
            <input type="text" name="title" class="form-control" value="<?= e($book['title']) ?>" required>
        </div>

        <div class="col-md-4">
            <label class="form-label small fw-semibold">Category *</label>
            <select name="category_id" class="form-select" required>
                <?php foreach ($categories as $cat): ?>
                    <option value="<?= (int)$cat['id'] ?>" <?= (int)$book['category_id'] === (int)$cat['id'] ? 'selected' : '' ?>>
                        <?= e($cat['name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="col-md-3">
            <label class="form-label small fw-semibold">ISBN <span class="text-muted fw-normal">(Optional)</span></label>
            <input type="text" name="isbn" class="form-control" placeholder="Leave blank if not assigned" value="<?= e($book['isbn'] ?? '') ?>">
            <div class="form-text">Enter only if you already have an ISBN.</div>
        </div>

        <div class="col-md-3">
            <label class="form-label small fw-semibold">Language</label>
            <input type="text" name="language" class="form-control" value="<?= e($book['language']) ?>">
        </div>

        <div class="col-md-3">
            <label class="form-label small fw-semibold">Pages</label>
            <input type="number" name="pages" class="form-control" value="<?= e((string)($book['pages'] ?? '')) ?>">
        </div>

        <div class="col-md-3">
            <label class="form-label small fw-semibold">Publication Year</label>
            <input type="number" name="publication_year" class="form-control" value="<?= e((string)($book['publication_year'] ?? '')) ?>">
        </div>

        <div class="col-12">
            <label class="form-label small fw-semibold">Description *</label>
            <textarea name="description" rows="4" class="form-control" required><?= e($book['description']) ?></textarea>
        </div>

        <div class="col-md-6">
            <label class="form-label small fw-semibold">Replace Cover Image (optional)</label>
            <input type="file" name="cover_image" class="form-control" accept=".jpg,.jpeg,.png,.webp">
            <?php if (!empty($book['cover_image'])): ?>
                <div class="small text-muted mt-1">Current cover: <?= e($book['cover_image']) ?></div>
            <?php endif; ?>
        </div>

        <div class="col-md-6">
            <label class="form-label small fw-semibold">Enabled Formats *</label>
            <select id="publishFormatMode" name="format_mode" class="form-select">
                <option value="both" <?= $currentMode === 'both' ? 'selected' : '' ?>>Both eBook and Physical Book</option>
                <option value="ebook" <?= $currentMode === 'ebook' ? 'selected' : '' ?>>eBook Only (PDF)</option>
                <option value="physical" <?= $currentMode === 'physical' ? 'selected' : '' ?>>Physical Book Only</option>
            </select>
        </div>

        <div id="ebookFieldsSection" class="col-12">
            <div class="p-3 rounded bg-subtle-blue border">
                <h2 class="h6 fw-semibold mb-3">Independent eBook Price &amp; PDF</h2>
                <div class="row g-3">
                    <div class="col-md-4">
                        <label class="form-label small fw-semibold">eBook Price (<?= CURRENCY_SYMBOL ?>) *</label>
                        <input type="number" step="0.01" min="1" id="ebookPriceInput" name="ebook_price" class="form-control"
                               value="<?= e((string)($book['ebook_price'] ?? '199')) ?>">
                    </div>
                    <div class="col-md-8">
                        <label class="form-label small fw-semibold">Replace eBook PDF (optional)</label>
                        <input type="file" name="ebook_file" class="form-control" accept=".pdf">
                        <?php if (!empty($book['ebook_file'])): ?>
                            <div class="small text-muted mt-1">Current PDF uploaded: <?= e($book['ebook_file']) ?></div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>

        <div id="physicalFieldsSection" class="col-12">
            <div class="p-3 rounded bg-subtle-blue border">
                <h2 class="h6 fw-semibold mb-3">Independent Physical Book Price &amp; Stock</h2>
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold">Physical Book Price (<?= CURRENCY_SYMBOL ?>) *</label>
                        <input type="number" step="0.01" min="1" id="physicalPriceInput" name="physical_price" class="form-control"
                               value="<?= e((string)($book['physical_price'] ?? '399')) ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold">Stock Quantity *</label>
                        <input type="number" min="0" id="physicalStockInput" name="stock_quantity" class="form-control"
                               value="<?= (int)$book['stock_quantity'] ?>">
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="d-flex justify-content-end gap-2 mt-4">
        <?php if ($book['status'] === 'rejected'): ?>
            <button type="submit" name="resubmit_review" value="1" class="btn btn-primary px-4">Save &amp; Resubmit for Approval</button>
        <?php else: ?>
            <button type="submit" class="btn btn-primary px-4">Save Changes</button>
        <?php endif; ?>
    </div>
</form>

<?php require_once __DIR__ . '/../includes/dashboard_footer.php'; ?>
