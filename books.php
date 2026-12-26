<?php
require_once __DIR__ . '/includes/init.php';

$pdo = get_db();

$q = trim((string)($_GET['q'] ?? ''));
$categoryId = (int)($_GET['category'] ?? 0);
$format = trim((string)($_GET['format'] ?? ''));
$sort = trim((string)($_GET['sort'] ?? 'newest'));
$maxPrice = isset($_GET['max_price']) && (float)$_GET['max_price'] > 0 ? (float)$_GET['max_price'] : 0;

if (!in_array($format, ['', 'ebook', 'physical', 'both'], true)) {
    $format = '';
}

$categories = $pdo->query("SELECT id, name FROM categories ORDER BY name ASC")->fetchAll();

$where = ["b.status = 'approved'"];
$params = [];

if ($q !== '') {
    $where[] = "(b.title LIKE ? OR a.pen_name LIKE ? OR c.name LIKE ?)";
    $like = '%' . $q . '%';
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
}

if ($categoryId > 0) {
    $where[] = "b.category_id = ?";
    $params[] = $categoryId;
}

$havingClauses = [];
if ($format === 'ebook') {
    $havingClauses[] = "ebook_price IS NOT NULL";
} elseif ($format === 'physical') {
    $havingClauses[] = "physical_price IS NOT NULL";
} elseif ($format === 'both') {
    $havingClauses[] = "(ebook_price IS NOT NULL AND physical_price IS NOT NULL)";
}
if ($maxPrice > 0) {
    $havingClauses[] = "(COALESCE(ebook_price, 999999) <= " . (float)$maxPrice . " OR COALESCE(physical_price, 999999) <= " . (float)$maxPrice . ")";
}
$having = $havingClauses ? ('HAVING ' . implode(' AND ', $havingClauses)) : '';

$orderBy = "ORDER BY b.published_at DESC, b.id DESC";
if ($sort === 'title_asc') {
    $orderBy = "ORDER BY b.title ASC";
} elseif ($sort === 'price_low') {
    $orderBy = "ORDER BY MIN(bp.price) ASC";
} elseif ($sort === 'price_high') {
    $orderBy = "ORDER BY MAX(bp.price) DESC";
}

$sql = "
    SELECT b.id, b.title, b.slug, b.description, b.isbn, b.language, b.pages, b.publication_year,
           b.cover_image, b.published_at, b.category_id,
           a.pen_name AS author_name,
           c.name AS category_name,
           MAX(CASE WHEN bf.format_type = 'ebook' AND bf.is_available = 1 THEN bp.price END) AS ebook_price,
           MAX(CASE WHEN bf.format_type = 'physical' AND bf.is_available = 1 THEN bp.price END) AS physical_price,
           COALESCE(inv.stock_quantity, 0) AS stock_quantity,
           COALESCE(rev.avg_rating, 0) AS avg_rating,
           COALESCE(rev.review_count, 0) AS review_count
    FROM books b
    INNER JOIN authors a ON a.id = b.author_id
    INNER JOIN categories c ON c.id = b.category_id
    LEFT JOIN book_formats bf ON bf.book_id = b.id
    LEFT JOIN book_prices bp ON bp.book_id = b.id AND bp.format_type = bf.format_type
    LEFT JOIN inventory inv ON inv.book_id = b.id
    LEFT JOIN (
        SELECT book_id, AVG(rating) AS avg_rating, COUNT(*) AS review_count
        FROM reviews
        WHERE status = 'visible'
        GROUP BY book_id
    ) rev ON rev.book_id = b.id
    WHERE " . implode(' AND ', $where) . "
    GROUP BY b.id
    {$having}
    {$orderBy}
";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$books = $stmt->fetchAll();

$pageTitle = 'Browse Books - ' . APP_NAME;
require_once __DIR__ . '/includes/navbar.php';
?>

<section class="bg-baby-blue border-bottom py-4">
    <div class="container d-flex justify-content-between align-items-center flex-wrap gap-2">
        <div>
            <h1 class="h3 fw-bold mb-1">Browse Books</h1>
            <p class="text-muted small mb-0">Search by title, author, or category and filter by eBook or Physical Book.</p>
        </div>
        <div class="btn-group btn-group-sm">
            <a href="<?= e(url('books.php' . ($q !== '' || $categoryId > 0 ? '?q=' . urlencode($q) . '&category=' . $categoryId : ''))) ?>" class="btn <?= $format === '' ? 'btn-primary' : 'btn-outline-primary bg-white' ?>">All Formats</a>
            <a href="<?= e(url('books.php?format=ebook' . ($q !== '' ? '&q=' . urlencode($q) : '') . ($categoryId > 0 ? '&category=' . $categoryId : ''))) ?>" class="btn <?= $format === 'ebook' ? 'btn-primary' : 'btn-outline-primary bg-white' ?>">eBooks</a>
            <a href="<?= e(url('books.php?format=physical' . ($q !== '' ? '&q=' . urlencode($q) : '') . ($categoryId > 0 ? '&category=' . $categoryId : ''))) ?>" class="btn <?= $format === 'physical' ? 'btn-primary' : 'btn-outline-primary bg-white' ?>">Physical Books</a>
        </div>
    </div>
</section>

<section class="py-5">
    <div class="container">
        <form method="GET" action="<?= e(url('books.php')) ?>" class="bn-form-box mb-4 p-3">
            <div class="row g-2 align-items-end">
                <div class="col-lg-3 col-md-6">
                    <label for="searchInput" class="form-label small fw-semibold mb-1">Search</label>
                    <div class="input-group input-group-sm">
                        <span class="input-group-text"><i class="bi bi-search"></i></span>
                        <input type="text" id="searchInput" name="q" class="form-control"
                               placeholder="Title, author, or category..." value="<?= e($q) ?>">
                    </div>
                </div>

                <div class="col-lg-3 col-md-6">
                    <label for="categorySelect" class="form-label small fw-semibold mb-1">Category</label>
                    <select id="categorySelect" name="category" class="form-select form-select-sm">
                        <option value="0">All Categories</option>
                        <?php foreach ($categories as $cat): ?>
                            <option value="<?= (int)$cat['id'] ?>" <?= $categoryId === (int)$cat['id'] ? 'selected' : '' ?>>
                                <?= e($cat['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-lg-2 col-md-4">
                    <label for="formatSelect" class="form-label small fw-semibold mb-1">Format</label>
                    <select id="formatSelect" name="format" class="form-select form-select-sm">
                        <option value="" <?= $format === '' ? 'selected' : '' ?>>All Formats</option>
                        <option value="ebook" <?= $format === 'ebook' ? 'selected' : '' ?>>eBook (PDF)</option>
                        <option value="physical" <?= $format === 'physical' ? 'selected' : '' ?>>Physical Book</option>
                        <option value="both" <?= $format === 'both' ? 'selected' : '' ?>>Print + eBook Bundle</option>
                    </select>
                </div>

                <div class="col-lg-2 col-md-4">
                    <label for="sortSelect" class="form-label small fw-semibold mb-1">Sort By</label>
                    <select id="sortSelect" name="sort" class="form-select form-select-sm">
                        <option value="newest" <?= $sort === 'newest' ? 'selected' : '' ?>>Newest First</option>
                        <option value="title_asc" <?= $sort === 'title_asc' ? 'selected' : '' ?>>Title (A-Z)</option>
                        <option value="price_low" <?= $sort === 'price_low' ? 'selected' : '' ?>>Price: Low to High</option>
                        <option value="price_high" <?= $sort === 'price_high' ? 'selected' : '' ?>>Price: High to Low</option>
                    </select>
                </div>

                <div class="col-lg-2 col-md-4 d-flex gap-2">
                    <button type="submit" class="btn btn-primary btn-sm flex-grow-1">Apply</button>
                    <?php if ($q !== '' || $categoryId > 0 || $format !== '' || $sort !== 'newest'): ?>
                        <a href="<?= e(url('books.php')) ?>" class="btn btn-outline-secondary btn-sm">Reset</a>
                    <?php endif; ?>
                </div>
            </div>
        </form>

        <div class="d-flex justify-content-between align-items-center mb-3 small text-muted flex-wrap gap-2">
            <span>
                Showing <strong><?= count($books) ?></strong> published <?= count($books) === 1 ? 'book' : 'books' ?>
                <?php if ($maxPrice > 0): ?>
                    under <strong><?= e(format_price($maxPrice)) ?></strong>
                <?php endif; ?>
            </span>
            <?php if ($q !== '' || $categoryId > 0 || $format !== '' || $maxPrice > 0): ?>
                <a href="<?= e(url('books.php')) ?>" class="text-decoration-none">Clear Filters</a>
            <?php endif; ?>
        </div>

        <?php if ($books): ?>
            <div class="row g-4">
                <?php foreach ($books as $book): ?>
                    <?php include __DIR__ . '/includes/book_card.php'; ?>
                <?php endforeach; ?>
            </div>
        <?php else: ?>
            <div class="bn-form-box text-center py-5">
                <p class="mb-2 fw-semibold">No matching books found.</p>
                <p class="small text-muted mb-3">Try clearing your search or choosing a different category or format.</p>
                <a href="<?= e(url('books.php')) ?>" class="btn btn-outline-primary btn-sm">Show All Books</a>
            </div>
        <?php endif; ?>
    </div>
</section>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
