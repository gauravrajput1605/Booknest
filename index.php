<?php
require_once __DIR__ . '/includes/init.php';

$pdo = get_db();

// Base SQL helper to retrieve approved books along with eBook/physical prices and rating summary
$bookSelect = "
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
    WHERE b.status = 'approved'
";

// Featured / Merchandising Catalog (up to 8 books for category tab filtering)
$featuredStmt = $pdo->query($bookSelect . " GROUP BY b.id ORDER BY b.is_featured DESC, b.published_at DESC LIMIT 8");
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

$spotlightBook = $featuredBooks[0] ?? $recentBooks[0] ?? null;

$pageTitle = 'BookNest - Discover Books. Support Authors. Share Stories.';
require_once __DIR__ . '/includes/navbar.php';
?>

<!-- Hero Section (Buyer-focused positioning + Spotlight) -->
<section class="bn-hero">
    <div class="container">
        <div class="row align-items-center g-4 g-lg-5">
            <div class="col-lg-7">
                <span class="bn-hero-eyebrow"><i class="bi bi-bookmark-star"></i> Handpicked Launch Catalog &bull; eBooks &amp; Print</span>
                <h1 class="bn-hero-title mb-3">Discover Handbooks, Textbooks &amp; Stories Worth Keeping.</h1>
                <p class="bn-hero-lead mb-4">
                    Download instant study PDFs right after verification, or order printed paperback editions tracked pan-India through India Post Speed Post.
                </p>

                <!-- Quick Catalog Search -->
                <form method="GET" action="<?= e(url('books.php')) ?>" class="bn-hero-search d-flex align-items-center gap-2 mb-3">
                    <i class="bi bi-search text-muted ms-2"></i>
                    <input type="text" name="q" class="form-control" placeholder="Search by book title, author, or subject...">
                    <button type="submit" class="btn btn-primary btn-sm px-3 py-2">Search Books</button>
                </form>

                <!-- Quick Filter Chips -->
                <div class="bn-filter-chips mb-4">
                    <a href="<?= e(url('books.php?q=Programming')) ?>" class="bn-filter-chip"><i class="bi bi-code-square text-primary"></i>Exam Prep &amp; Handbooks</a>
                    <a href="<?= e(url('books.php?q=Fiction')) ?>" class="bn-filter-chip"><i class="bi bi-book text-primary"></i>Fiction &amp; Stories</a>
                    <a href="<?= e(url('books.php?max_price=199')) ?>" class="bn-filter-chip"><i class="bi bi-tag text-success"></i>Under <?= CURRENCY_SYMBOL ?>199</a>
                    <a href="<?= e(url('books.php?format=both')) ?>" class="bn-filter-chip"><i class="bi bi-layers text-primary"></i>Print + eBook</a>
                </div>

                <div class="d-flex flex-wrap align-items-center gap-3">
                    <a href="<?= e(url('books.php')) ?>" class="btn btn-primary px-4 py-2">
                        <i class="bi bi-book me-2"></i>Explore All Books
                    </a>
                    <a href="#publish-band" class="small fw-semibold text-decoration-none">
                        Are you an author? Keep 100% of sales <i class="bi bi-arrow-down-short"></i>
                    </a>
                </div>
            </div>

            <div class="col-lg-5">
                <div class="bn-hero-panel">
                    <?php if ($spotlightBook): ?>
                        <?php
                        $spotHasEbook = !empty($spotlightBook['ebook_price']);
                        $spotHasPrint = !empty($spotlightBook['physical_price']);
                        $spotDefaultFormat = $spotHasEbook ? 'ebook' : 'physical';
                        $spotDefaultPrice = $spotHasEbook ? $spotlightBook['ebook_price'] : $spotlightBook['physical_price'];
                        $spotPreviewUrl = url('book_details.php?id=' . (int)$spotlightBook['id']);
                        $spotPriceNote = trim(($spotHasEbook ? 'eBook ' . format_price($spotlightBook['ebook_price']) : '') . ($spotHasEbook && $spotHasPrint ? ' • ' : '') . ($spotHasPrint ? 'Paperback ' . format_price($spotlightBook['physical_price']) : ''));
                        $spotMeta = (!empty($spotlightBook['pages']) ? (int)$spotlightBook['pages'] . ' pages • ' : '') . ($spotlightBook['language'] ?: 'English') . (!empty($spotlightBook['isbn']) ? ' • ISBN: ' . $spotlightBook['isbn'] : '');
                        ?>
                        <div class="d-flex justify-content-between align-items-center mb-3">
                            <span class="bn-badge-amber"><i class="bi bi-star-fill"></i> Featured Spotlight</span>
                            <span class="small text-muted">
                                <?php if ((int)$spotlightBook['review_count'] > 0): ?>
                                    <span class="bn-star-color"><i class="bi bi-star-fill"></i></span>
                                    <strong class="text-navy"><?= number_format((float)$spotlightBook['avg_rating'], 1) ?></strong>
                                    (<?= (int)$spotlightBook['review_count'] ?>)
                                <?php else: ?>
                                    Editor&apos;s Pick
                                <?php endif; ?>
                                <?php if (!empty($spotlightBook['pages'])): ?>
                                    &bull; <?= (int)$spotlightBook['pages'] ?> pages
                                <?php endif; ?>
                            </span>
                        </div>

                        <div class="d-flex gap-3 align-items-start mb-3">
                            <a href="<?= e($spotPreviewUrl) ?>" class="bn-book-3d-wrap">
                                <img src="<?= e(cover_url($spotlightBook['cover_image'] ?? null)) ?>"
                                     alt="<?= e($spotlightBook['title']) ?>"
                                     class="bn-spotlight-cover">
                            </a>
                            <div class="min-w-0 flex-grow-1">
                                <div class="bn-book-category mb-1"><?= e($spotlightBook['category_name']) ?></div>
                                <h2 class="h6 fw-bold mb-1">
                                    <a href="<?= e($spotPreviewUrl) ?>" class="text-decoration-none text-navy">
                                        <?= e($spotlightBook['title']) ?>
                                    </a>
                                </h2>
                                <div class="small text-muted mb-2">by <?= e($spotlightBook['author_name']) ?></div>

                                <!-- Spotlight Format Toggle -->
                                <div class="bn-spot-format-group mb-2">
                                    <?php if ($spotHasEbook): ?>
                                        <button type="button"
                                                class="bn-spot-format-btn <?= $spotDefaultFormat === 'ebook' ? 'active' : '' ?>"
                                                data-format="ebook"
                                                data-price="<?= e(format_price($spotlightBook['ebook_price'])) ?>">
                                            eBook <?= e(format_price($spotlightBook['ebook_price'])) ?>
                                        </button>
                                    <?php endif; ?>
                                    <?php if ($spotHasPrint): ?>
                                        <button type="button"
                                                class="bn-spot-format-btn <?= $spotDefaultFormat === 'physical' ? 'active' : '' ?>"
                                                data-format="physical"
                                                data-price="<?= e(format_price($spotlightBook['physical_price'])) ?>">
                                            Print <?= e(format_price($spotlightBook['physical_price'])) ?>
                                        </button>
                                    <?php endif; ?>
                                </div>

                                <div class="d-flex flex-wrap gap-2">
                                    <?php if ($currentUser && $currentUser['role'] === 'customer'): ?>
                                        <form method="POST" action="<?= e(url('cart_action.php')) ?>" class="d-inline flex-grow-1">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="add">
                                            <input type="hidden" name="book_id" value="<?= (int)$spotlightBook['id'] ?>">
                                            <input type="hidden" name="format_type" id="bnSpotFormatInput" value="<?= e($spotDefaultFormat) ?>">
                                            <input type="hidden" name="quantity" value="1">
                                            <button type="submit" class="btn btn-primary btn-sm w-100">
                                                <i class="bi bi-cart-plus me-1"></i>Add (<span id="bnSpotPriceText"><?= e(format_price($spotDefaultPrice)) ?></span>)
                                            </button>
                                        </form>
                                    <?php else: ?>
                                        <a href="<?= e($spotPreviewUrl) ?>" class="btn btn-primary btn-sm flex-grow-1">
                                            <i class="bi bi-bag me-1"></i>Buy (<span id="bnSpotPriceText"><?= e(format_price($spotDefaultPrice)) ?></span>)
                                        </a>
                                    <?php endif; ?>
                                    <button type="button"
                                            class="btn btn-outline-secondary btn-sm bn-look-inside-btn"
                                            data-bs-toggle="modal"
                                            data-bs-target="#bnPreviewModal"
                                            data-title="<?= e($spotlightBook['title']) ?>"
                                            data-author="<?= e($spotlightBook['author_name']) ?>"
                                            data-category="<?= e($spotlightBook['category_name']) ?>"
                                            data-cover="<?= e(cover_url($spotlightBook['cover_image'] ?? null)) ?>"
                                            data-desc="<?= e($spotlightBook['description']) ?>"
                                            data-meta="<?= e($spotMeta) ?>"
                                            data-price-note="<?= e($spotPriceNote) ?>"
                                            data-url="<?= e($spotPreviewUrl) ?>">
                                        Look Inside
                                    </button>
                                </div>
                            </div>
                        </div>
                    <?php endif; ?>

                    <div class="row text-center pt-3 border-top g-2" style="font-size: 0.78rem;">
                        <div class="col-4">
                            <strong class="d-block text-navy"><i class="bi bi-lightning-charge text-primary me-1"></i>Instant PDF</strong>
                            <span class="text-muted">eBook Delivery</span>
                        </div>
                        <div class="col-4 border-start border-end">
                            <strong class="d-block text-navy"><i class="bi bi-geo-alt text-primary me-1"></i>Pan-India</strong>
                            <span class="text-muted">Speed Post</span>
                        </div>
                        <div class="col-4">
                            <strong class="d-block text-navy"><i class="bi bi-shield-check text-success me-1"></i>100% Payout</strong>
                            <span class="text-muted">Direct to Author</span>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</section>

<!-- Platform Benefits Strip -->
<section class="bn-trust-strip">
    <div class="container">
        <div class="row g-3">
            <div class="col-6 col-lg-3">
                <div class="d-flex align-items-center gap-3">
                    <span class="bn-feature-icon"><i class="bi bi-file-earmark-pdf"></i></span>
                    <div>
                        <div class="fw-semibold" style="font-size: 0.9rem;">Instant eBook</div>
                        <div class="text-muted" style="font-size: 0.78rem;">Verified PDF downloads anytime</div>
                    </div>
                </div>
            </div>
            <div class="col-6 col-lg-3">
                <div class="d-flex align-items-center gap-3">
                    <span class="bn-feature-icon"><i class="bi bi-truck"></i></span>
                    <div>
                        <div class="fw-semibold" style="font-size: 0.9rem;">India Post Tracked</div>
                        <div class="text-muted" style="font-size: 0.78rem;">Consignment &amp; receipt proof</div>
                    </div>
                </div>
            </div>
            <div class="col-6 col-lg-3">
                <div class="d-flex align-items-center gap-3">
                    <span class="bn-feature-icon bn-feature-icon-amber"><i class="bi bi-qr-code-scan"></i></span>
                    <div>
                        <div class="fw-semibold" style="font-size: 0.9rem;">Direct UPI / COD</div>
                        <div class="text-muted" style="font-size: 0.78rem;">Pay online or Cash on Delivery</div>
                    </div>
                </div>
            </div>
            <div class="col-6 col-lg-3">
                <div class="d-flex align-items-center gap-3">
                    <span class="bn-feature-icon bn-feature-icon-forest"><i class="bi bi-patch-check"></i></span>
                    <div>
                        <div class="fw-semibold" style="font-size: 0.9rem;">0% Commission</div>
                        <div class="text-muted" style="font-size: 0.78rem;">Authors keep 100% of every sale</div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</section>

<!-- Featured Books & Category Tabs Section -->
<section class="bn-section">
    <div class="container">
        <div class="d-flex justify-content-between align-items-end mb-3 flex-wrap gap-2">
            <div>
                <h2 class="bn-section-heading">Featured &amp; Handpicked Books</h2>
                <p class="bn-section-sub mb-0">Filter by subject, inspect sample contents with Look Inside, or save favorites.</p>
            </div>
            <a href="<?= e(url('books.php')) ?>" class="btn btn-outline-primary btn-sm">View All Books <i class="bi bi-arrow-right ms-1"></i></a>
        </div>

        <?php if ($categories): ?>
            <div class="bn-cat-tabs mb-4" id="bnHomeCatTabs">
                <button type="button" class="bn-cat-tab active" data-cat="all">All Books</button>
                <?php foreach (array_slice($categories, 0, 5) as $tabCat): ?>
                    <button type="button" class="bn-cat-tab" data-cat="<?= (int)$tabCat['id'] ?>"><?= e($tabCat['name']) ?></button>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <?php if ($featuredBooks): ?>
            <div class="row g-4" id="bnHomeCatalogGrid">
                <?php foreach ($featuredBooks as $book): ?>
                    <?php include __DIR__ . '/includes/book_card.php'; ?>
                <?php endforeach; ?>
            </div>
            <div id="bnHomeCatEmpty" class="bn-form-box text-center py-4 text-muted d-none mt-3">
                No featured books in this category yet. <a href="<?= e(url('books.php')) ?>">Browse the full catalog</a>.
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
                        <div class="d-flex align-items-center gap-3 min-w-0">
                            <span class="bn-feature-icon"><i class="bi bi-journal-bookmark"></i></span>
                            <div class="min-w-0">
                                <div class="fw-semibold text-truncate"><?= e($cat['name']) ?></div>
                                <div class="small text-muted text-truncate"><?= e($cat['description'] ?? '') ?></div>
                            </div>
                        </div>
                        <span class="badge bg-primary ms-2"><?= (int)$cat['book_count'] ?></span>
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
            <a href="<?= e(url('books.php?sort=newest')) ?>" class="btn btn-outline-primary btn-sm">Browse Latest <i class="bi bi-arrow-right ms-1"></i></a>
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

<!-- Dedicated Author Publishing & 0% Commission Band -->
<section id="publish-band" class="bn-author-band">
    <div class="container">
        <div class="row g-4 align-items-center">
            <div class="col-lg-6">
                <span class="bn-badge-forest mb-3"><i class="bi bi-patch-check-fill"></i> For Authors &amp; Educators &bull; 0% Commission</span>
                <h2 class="h3 fw-bold text-white mb-2">Publish Your Book &amp; Keep 100% of Every Sale</h2>
                <p class="mb-4" style="color: #CBD7E8;">
                    Forget 30%–45% marketplace cuts. Subscribe to a simple BookNest plan starting at ₹199/month, collect payments directly to your UPI QR or via Cash on Delivery, and dispatch print orders via India Post.
                </p>

                <div class="row g-3 small mb-4">
                    <div class="col-sm-4">
                        <div class="p-3 rounded" style="background: rgba(255,255,255,0.06); border: 1px solid rgba(255,255,255,0.14);">
                            <div class="fw-bold mb-1" style="color: #FBBF6A;">01. Upload</div>
                            <div style="color: #CBD7E8;">Set separate eBook &amp; paperback prices + optional ISBN.</div>
                        </div>
                    </div>
                    <div class="col-sm-4">
                        <div class="p-3 rounded" style="background: rgba(255,255,255,0.06); border: 1px solid rgba(255,255,255,0.14);">
                            <div class="fw-bold mb-1" style="color: #FBBF6A;">02. Review</div>
                            <div style="color: #CBD7E8;">Editorial approval lists your book across the catalog.</div>
                        </div>
                    </div>
                    <div class="col-sm-4">
                        <div class="p-3 rounded" style="background: rgba(255,255,255,0.06); border: 1px solid rgba(255,255,255,0.14);">
                            <div class="fw-bold mb-1" style="color: #6EE7B7;">03. Keep 100%</div>
                            <div style="color: #CBD7E8;">Direct UPI QR payouts with zero sales commission.</div>
                        </div>
                    </div>
                </div>

                <a href="<?= e(url('register_author.php')) ?>" class="btn btn-light fw-semibold px-4">
                    <i class="bi bi-pen me-2"></i>Register as an Author
                </a>
            </div>

            <div class="col-lg-6">
                <div class="bn-payout-card">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h3 class="h6 fw-bold text-white mb-0"><i class="bi bi-calculator me-2"></i>Author Payout Calculator</h3>
                        <span class="small" style="color: #6EE7B7;">vs 30% Store Commission</span>
                    </div>

                    <div class="row g-3 mb-3">
                        <div class="col-6">
                            <label for="bnCalcPrice" class="form-label small mb-1" style="color: #DCE6F2;">Book Price (<?= CURRENCY_SYMBOL ?>)</label>
                            <input type="number" id="bnCalcPrice" class="form-control form-control-sm" value="250" min="50" max="5000" step="10">
                        </div>
                        <div class="col-6">
                            <label for="bnCalcCopies" class="form-label small mb-1" style="color: #DCE6F2;">Monthly Copies Sold</label>
                            <input type="number" id="bnCalcCopies" class="form-control form-control-sm" value="40" min="1" max="5000" step="5">
                        </div>
                    </div>

                    <div class="row g-2 text-center">
                        <div class="col-6">
                            <div class="p-3 rounded" style="background: rgba(255,255,255,0.06); border: 1px solid rgba(255,255,255,0.12);">
                                <div class="small" style="color: #CBD7E8;">Typical Store (70%)</div>
                                <div class="fs-5 fw-bold text-white" id="bnCalcOtherNet">₹7,000</div>
                            </div>
                        </div>
                        <div class="col-6">
                            <div class="p-3 rounded" style="background: rgba(16, 185, 129, 0.16); border: 1px solid rgba(110, 231, 183, 0.4);">
                                <div class="small" style="color: #6EE7B7;">BookNest Net (After ₹199 plan)</div>
                                <div class="fs-5 fw-bold text-white" id="bnCalcBnNet">₹9,801</div>
                            </div>
                        </div>
                    </div>

                    <div class="mt-3 text-center small" style="color: #FBBF6A;">
                        You keep <strong id="bnCalcSaved">₹2,801</strong> extra every month on BookNest.
                    </div>
                </div>
            </div>
        </div>
    </div>
</section>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
