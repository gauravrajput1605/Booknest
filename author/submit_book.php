<?php
require_once __DIR__ . '/../includes/init.php';

$user = require_role('author');
$pdo = get_db();

$author = get_author_by_user($pdo, (int)$user['id']);
if (!$author) {
    $pdo->prepare("INSERT INTO authors (user_id, pen_name) VALUES (?, ?)")->execute([$user['id'], $user['name']]);
    $author = get_author_by_user($pdo, (int)$user['id']);
}
require_active_subscription($pdo, (int)$author['id']);
$categories = $pdo->query("SELECT id, name FROM categories ORDER BY name ASC")->fetchAll();

$errors = [];
$old = [
    'title'            => '',
    'isbn'             => '',
    'category_id'      => '',
    'language'         => 'English',
    'pages'            => '',
    'publication_year' => date('Y'),
    'description'      => '',
    'format_mode'      => 'both',
    'ebook_price'      => '199',
    'physical_price'   => '399',
    'stock_quantity'   => '20',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    foreach ($old as $key => $_) {
        $old[$key] = trim((string)($_POST[$key] ?? ''));
    }

    $needEbook = in_array($old['format_mode'], ['ebook', 'both'], true);
    $needPhysical = in_array($old['format_mode'], ['physical', 'both'], true);

    if ($old['title'] === '') {
        $errors[] = 'Book title is required.';
    }
    if ((int)$old['category_id'] <= 0) {
        $errors[] = 'Please select a book category.';
    }
    if ($old['description'] === '') {
        $errors[] = 'Book description is required.';
    }
    if (!in_array($old['format_mode'], ['ebook', 'physical', 'both'], true)) {
        $errors[] = 'Please select a valid book format.';
    }

    $ebookPrice = (float)$old['ebook_price'];
    $physicalPrice = (float)$old['physical_price'];
    $stockQty = (int)$old['stock_quantity'];

    if ($needEbook && $ebookPrice <= 0) {
        $errors[] = 'Please enter a valid eBook price greater than 0.';
    }
    if ($needPhysical && $physicalPrice <= 0) {
        $errors[] = 'Please enter a valid Physical Book price greater than 0.';
    }
    if ($needPhysical && $stockQty < 0) {
        $errors[] = 'Physical stock quantity cannot be negative.';
    }

    // Validate uploads
    $coverResult = ['ok' => true, 'filename' => null];
    if (isset($_FILES['cover_image']) && $_FILES['cover_image']['error'] !== UPLOAD_ERR_NO_FILE) {
        $coverResult = upload_cover_image($_FILES['cover_image']);
        if (!$coverResult['ok']) {
            $errors[] = $coverResult['error'];
        }
    }

    $ebookResult = ['ok' => true, 'filename' => null];
    if ($needEbook) {
        $ebookResult = upload_ebook_pdf($_FILES['ebook_file'] ?? []);
        if (!$ebookResult['ok']) {
            $errors[] = $ebookResult['error'];
        }
    }

    if (!$errors) {
        try {
            $pdo->beginTransaction();

            $slug = make_slug($old['title'], $pdo, 'books');
            $bookStmt = $pdo->prepare("
                INSERT INTO books (
                    author_id, category_id, title, slug, isbn, description,
                    language, pages, publication_year, cover_image, ebook_file, status
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending')
            ");
            $bookStmt->execute([
                $author['id'],
                (int)$old['category_id'],
                $old['title'],
                $slug,
                $old['isbn'] ?: null,
                $old['description'],
                $old['language'] ?: 'English',
                $old['pages'] !== '' ? (int)$old['pages'] : null,
                $old['publication_year'] !== '' ? (int)$old['publication_year'] : (int)date('Y'),
                $coverResult['filename'],
                $ebookResult['filename'],
            ]);
            $bookId = (int)$pdo->lastInsertId();

            $fmtStmt = $pdo->prepare("INSERT INTO book_formats (book_id, format_type, is_available) VALUES (?, ?, ?)");
            $priceStmt = $pdo->prepare("INSERT INTO book_prices (book_id, format_type, price) VALUES (?, ?, ?)");

            if ($needEbook) {
                $fmtStmt->execute([$bookId, 'ebook', 1]);
                $priceStmt->execute([$bookId, 'ebook', round($ebookPrice, 2)]);
            }
            if ($needPhysical) {
                $fmtStmt->execute([$bookId, 'physical', 1]);
                $priceStmt->execute([$bookId, 'physical', round($physicalPrice, 2)]);
            }

            $invStmt = $pdo->prepare("INSERT INTO inventory (book_id, stock_quantity, low_stock_threshold) VALUES (?, ?, 5)");
            $invStmt->execute([$bookId, $needPhysical ? $stockQty : 0]);

            $subStmt = $pdo->prepare("
                INSERT INTO book_submissions (book_id, author_id, submission_status)
                VALUES (?, ?, 'pending')
            ");
            $subStmt->execute([$bookId, $author['id']]);

            $pdo->commit();
            set_flash('success', 'Book submitted for admin review! Once approved, it will appear in the public bookstore.');
            redirect(url('author/books.php'));
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $errors[] = 'Failed to submit book. Please check your inputs and try again.';
        }
    }
}

$pageTitle = 'Submit New Book - ' . APP_NAME;
$activeMenu = 'submit_book';
require_once __DIR__ . '/../includes/dashboard_sidebar.php';
?>

<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4">
    <div>
        <h1 class="h4 fw-bold mb-0">Submit New Book for Publication</h1>
        <p class="small text-muted mb-0">Choose your formats, upload files, and set independent eBook and physical book prices.</p>
    </div>
    <a href="<?= e(url('author/books.php')) ?>" class="btn btn-outline-primary btn-sm">My Books</a>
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

<form method="POST" action="<?= e(url('author/submit_book.php')) ?>" enctype="multipart/form-data" class="bn-form-box">
    <?= csrf_field() ?>

    <div class="row g-3">
        <div class="col-md-8">
            <label class="form-label small fw-semibold">Book Title *</label>
            <input type="text" name="title" class="form-control" value="<?= e($old['title']) ?>" required>
        </div>

        <div class="col-md-4">
            <label class="form-label small fw-semibold">Category *</label>
            <select name="category_id" class="form-select" required>
                <option value="">Select Category</option>
                <?php foreach ($categories as $cat): ?>
                    <option value="<?= (int)$cat['id'] ?>" <?= (int)$old['category_id'] === (int)$cat['id'] ? 'selected' : '' ?>>
                        <?= e($cat['name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="col-md-3">
            <label class="form-label small fw-semibold">ISBN <span class="text-muted fw-normal">(Optional)</span></label>
            <input type="text" name="isbn" class="form-control" placeholder="e.g., 978-93-... (leave blank if none)" value="<?= e($old['isbn']) ?>">
            <div class="form-text">Enter only if you already have an ISBN.</div>
        </div>

        <div class="col-md-3">
            <label class="form-label small fw-semibold">Language</label>
            <input type="text" name="language" class="form-control" value="<?= e($old['language']) ?>">
        </div>

        <div class="col-md-3">
            <label class="form-label small fw-semibold">Total Pages</label>
            <input type="number" name="pages" class="form-control" min="1" value="<?= e($old['pages']) ?>">
        </div>

        <div class="col-md-3">
            <label class="form-label small fw-semibold">Publication Year</label>
            <input type="number" name="publication_year" class="form-control" min="1900" max="2100" value="<?= e($old['publication_year']) ?>">
        </div>

        <div class="col-12">
            <label class="form-label small fw-semibold">Book Description *</label>
            <textarea name="description" rows="4" class="form-control" placeholder="Write a clear summary for readers..." required><?= e($old['description']) ?></textarea>
        </div>

        <div class="col-md-6">
            <label class="form-label small fw-semibold">Book Cover Image (JPG, PNG, WEBP - max 5 MB)</label>
            <input type="file" name="cover_image" class="form-control" accept=".jpg,.jpeg,.png,.webp">
        </div>

        <div class="col-md-6">
            <label class="form-label small fw-semibold">Book Format *</label>
            <select id="publishFormatMode" name="format_mode" class="form-select" required>
                <option value="both" <?= $old['format_mode'] === 'both' ? 'selected' : '' ?>>Both eBook and Physical Book</option>
                <option value="ebook" <?= $old['format_mode'] === 'ebook' ? 'selected' : '' ?>>eBook Only (PDF)</option>
                <option value="physical" <?= $old['format_mode'] === 'physical' ? 'selected' : '' ?>>Physical Book Only</option>
            </select>
        </div>

        <!-- Independent eBook Pricing & PDF Upload -->
        <div id="ebookFieldsSection" class="col-12">
            <div class="p-3 rounded bg-subtle-blue border">
                <h2 class="h6 fw-semibold mb-3">eBook Settings</h2>
                <div class="row g-3">
                    <div class="col-md-4">
                        <label class="form-label small fw-semibold">eBook Price (<?= CURRENCY_SYMBOL ?>) *</label>
                        <input type="number" step="0.01" min="1" id="ebookPriceInput" name="ebook_price" class="form-control" value="<?= e($old['ebook_price']) ?>">
                    </div>
                    <div class="col-md-8">
                        <label class="form-label small fw-semibold">Upload eBook PDF File (.pdf - max 25 MB) *</label>
                        <input type="file" name="ebook_file" class="form-control" accept=".pdf">
                    </div>
                </div>
            </div>
        </div>

        <!-- Independent Physical Book Pricing & Stock -->
        <div id="physicalFieldsSection" class="col-12">
            <div class="p-3 rounded bg-subtle-blue border">
                <h2 class="h6 fw-semibold mb-3">Physical Book Settings</h2>
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold">Physical Book Price (<?= CURRENCY_SYMBOL ?>) *</label>
                        <input type="number" step="0.01" min="1" id="physicalPriceInput" name="physical_price" class="form-control" value="<?= e($old['physical_price']) ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold">Initial Stock Quantity *</label>
                        <input type="number" min="0" id="physicalStockInput" name="stock_quantity" class="form-control" value="<?= e($old['stock_quantity']) ?>">
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="d-flex justify-content-between align-items-center mt-4">
        <span class="small text-muted">Submitted books remain hidden from the store until approved by an Admin.</span>
        <button type="submit" class="btn btn-primary px-4">Submit Book for Approval</button>
    </div>
</form>

<?php require_once __DIR__ . '/../includes/dashboard_footer.php'; ?>
