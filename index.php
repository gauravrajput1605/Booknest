<?php
require_once __DIR__ . '/includes/init.php';

$pdo = get_db();

// Base SQL helper to retrieve approved books along with eBook/physical prices and rating summary
$bookSelect = "
    SELECT b.id, b.title, b.slug, b.cover_image, b.published_at,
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
    WHERE b.status = 'approved'
";

// Featured Books
$featuredStmt = $pdo->query($bookSelect . " AND b.is_featured = 1 GROUP BY b.id ORDER BY b.published_at DESC LIMIT 4");
$featuredBooks = $featuredStmt->fetchAll();

// Recently Published Books
$recentStmt = $pdo->query($bookSelect . " GROUP BY b.id ORDER BY b.published_at DESC, b.id DESC LIMIT 4");
$recentBooks = $recentStmt->fetchAll();

// Popular Categories (ordered by number of approved books)
$catStmt = $pdo->query("
    SELECT c.id, c.name, c.slug, c.description, COUNT(b.id) AS book_count
    FROM categories c
    LEFT JOIN books b ON b.category_id = c.id AND b.status = 'approved'
    GROUP BY c.id
    ORDER BY book_count DESC, c.name ASC
    LIMIT 6
");
$categories = $catStmt->fetchAll();

// Platform overview counts
$stats = [
    'books'      => (int)$pdo->query("SELECT COUNT(*) FROM books WHERE status = 'approved'")->fetchColumn(),
    'authors'    => (int)$pdo->query("SELECT COUNT(*) FROM authors")->fetchColumn(),
    'categories' => (int)$pdo->query("SELECT COUNT(*) FROM categories")->fetchColumn(),
];

$pageTitle = 'BookNest - Discover Books. Support Authors. Share Stories.';
require_once __DIR__ . '/includes/navbar.php';
?>

<!-- Hero Section -->
<section class="bn-hero">
    <div class="container">
        <div class="row align-items-center g-4">
            <div class="col-lg-7">
                <span class="bn-hero-eyebrow">BookNest Publishing &amp; Online Bookstore</span>
                <h1 class="bn-hero-title mb-3">Discover Books. Support Authors. Share Stories.</h1>
                <p class="bn-hero-lead mb-4">
                    Read independent textbooks, technical handbooks, and contemporary fiction. Choose instant PDF eBooks or printed paperback editions, or publish your own book directly on BookNest.
                </p>

                <!-- Quick Catalog Search -->
                <form method="GET" action="<?= e(url('books.php')) ?>" class="bn-hero-search d-flex align-items-center gap-2 mb-4">
                    <i class="bi bi-search text-muted ms-2"></i>
                    <input type="text" name="q" class="form-control" placeholder="Search by book title, author, or category...">
                    <button type="submit" class="btn btn-primary btn-sm px-3 py-2">Search</button>
                </form>

                <div class="d-flex flex-wrap gap-2">
                    <a href="<?= e(url('books.php')) ?>" class="btn btn-primary px-4 py-2">
                        <i class="bi bi-book me-2"></i>Browse Books
                    </a>
                    <a href="<?= e(url('register_author.php')) ?>" class="btn btn-outline-primary bg-white px-4 py-2">
                        <i class="bi bi-pen me-2"></i>Become an Author
                    </a>
                </div>
            </div>

            <div class="col-lg-5">
                <div class="bn-hero-panel">
                    <h2 class="h6 fw-semibold mb-3">Why Readers &amp; Authors Choose BookNest</h2>
                    <ul class="list-unstyled mb-3 small text-muted">
                        <li class="mb-2 d-flex gap-2">
                            <i class="bi bi-check2-circle text-primary mt-1"></i>
                            <span>Instant eBook PDF access in your library right after order confirmation.</span>
                        </li>
                        <li class="mb-2 d-flex gap-2">
                            <i class="bi bi-check2-circle text-primary mt-1"></i>
                            <span>Printed physical copies with live inventory and step-by-step order tracking.</span>
                        </li>
                        <li class="mb-0 d-flex gap-2">
                            <i class="bi bi-check2-circle text-primary mt-1"></i>
                            <span>Authors manage their own eBook &amp; print prices and track royalties transparently.</span>
                        </li>
                    </ul>
                    <div class="row text-center pt-3 border-top g-2 small">
                        <div class="col-4">
                            <strong class="d-block fs-5"><?= $stats['books'] ?></strong>
                            <span class="text-muted">Published Books</span>
                        </div>
                        <div class="col-4 border-start border-end">
                            <strong class="d-block fs-5"><?= $stats['authors'] ?></strong>
                            <span class="text-muted">Authors</span>
                        </div>
                        <div class="col-4">
                            <strong class="d-block fs-5"><?= $stats['categories'] ?></strong>
                            <span class="text-muted">Categories</span>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</section>

<!-- Featured Books Section -->
<section class="bn-section">
    <div class="container">
        <div class="d-flex justify-content-between align-items-end mb-4 flex-wrap gap-2">
            <div>
                <h2 class="bn-section-heading">Featured Books</h2>
                <p class="bn-section-sub mb-0">Handpicked titles recommended by our editorial team.</p>
            </div>
            <a href="<?= e(url('books.php')) ?>" class="btn btn-outline-primary btn-sm">View All Books</a>
        </div>

        <?php if ($featuredBooks): ?>
            <div class="row g-4">
                <?php foreach ($featuredBooks as $book): ?>
                    <?php include __DIR__ . '/includes/book_card.php'; ?>
                <?php endforeach; ?>
            </div>
        <?php else: ?>
            <p class="text-muted">No featured books are available yet.</p>
        <?php endif; ?>
    </div>
</section>

<!-- Popular Categories Section -->
<section class="bn-section bn-section-alt">
    <div class="container">
        <div class="mb-4">
            <h2 class="bn-section-heading">Popular Categories</h2>
            <p class="bn-section-sub mb-0">Explore books across academic, technical, and literary genres.</p>
        </div>

        <div class="row g-3">
            <?php foreach ($categories as $cat): ?>
                <div class="col-md-6 col-lg-4">
                    <a href="<?= e(url('books.php?category=' . (int)$cat['id'])) ?>" class="bn-category-link">
                        <div>
                            <div class="fw-semibold"><?= e($cat['name']) ?></div>
                            <div class="small text-muted"><?= e($cat['description'] ?? '') ?></div>
                        </div>
                        <span class="badge bg-baby-blue text-navy border ms-2"><?= (int)$cat['book_count'] ?></span>
                    </a>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
</section>

<!-- Recently Published Books Section -->
<section class="bn-section">
    <div class="container">
        <div class="d-flex justify-content-between align-items-end mb-4 flex-wrap gap-2">
            <div>
                <h2 class="bn-section-heading">Recently Published Books</h2>
                <p class="bn-section-sub mb-0">Fresh releases approved for readers in eBook and paperback formats.</p>
            </div>
            <a href="<?= e(url('books.php?sort=newest')) ?>" class="btn btn-outline-primary btn-sm">Browse Latest</a>
        </div>

        <?php if ($recentBooks): ?>
            <div class="row g-4">
                <?php foreach ($recentBooks as $book): ?>
                    <?php include __DIR__ . '/includes/book_card.php'; ?>
                <?php endforeach; ?>
            </div>
        <?php else: ?>
            <p class="text-muted">No books published yet.</p>
        <?php endif; ?>
    </div>
</section>

<!-- Simple Publishing Overview Strip (Clean typography, no card clutter) -->
<section class="bn-section bn-section-alt">
    <div class="container">
        <div class="d-flex justify-content-between align-items-end mb-4 flex-wrap gap-2">
            <div>
                <h2 class="bn-section-heading">Publish Your Book With BookNest</h2>
                <p class="bn-section-sub mb-0">From manuscript upload to reader delivery in three clear steps.</p>
            </div>
            <a href="<?= e(url('register_author.php')) ?>" class="btn btn-primary btn-sm">Start Publishing</a>
        </div>

        <div class="row g-4">
            <div class="col-md-4">
                <div class="bn-step-item">
                    <div class="bn-step-num">Step 01</div>
                    <h3 class="h6 fw-semibold mb-1">Upload &amp; Set Pricing</h3>
                    <p class="small text-muted mb-0">Submit your cover, PDF manuscript, stock count, and set separate prices for eBook and paperback editions.</p>
                </div>
            </div>
            <div class="col-md-4">
                <div class="bn-step-item">
                    <div class="bn-step-num">Step 02</div>
                    <h3 class="h6 fw-semibold mb-1">Editorial Review</h3>
                    <p class="small text-muted mb-0">Our publishing admins verify metadata and manuscript quality before listing your book in the store.</p>
                </div>
            </div>
            <div class="col-md-4">
                <div class="bn-step-item">
                    <div class="bn-step-num">Step 03</div>
                    <h3 class="h6 fw-semibold mb-1">Sell Direct With 0% Commission</h3>
                    <p class="small text-muted mb-0">Subscribe to a simple plan and keep 100% of your book sales revenue directly via your own UPI QR or Cash on Delivery.</p>
                </div>
            </div>
        </div>
    </div>
</section>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
