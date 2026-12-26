<?php
require_once __DIR__ . '/includes/init.php';

$pdo = get_db();
$bookId = (int)($_GET['id'] ?? 0);

if ($bookId <= 0) {
    set_flash('warning', 'Book not specified.');
    redirect(url('books.php'));
}

// Fetch approved book with author & category
$stmt = $pdo->prepare("
    SELECT b.*,
           a.pen_name, a.bio AS author_bio, a.qualification AS author_qualification, a.verified AS author_verified,
           c.name AS category_name,
           COALESCE(inv.stock_quantity, 0) AS stock_quantity
    FROM books b
    INNER JOIN authors a ON a.id = b.author_id
    INNER JOIN categories c ON c.id = b.category_id
    LEFT JOIN inventory inv ON inv.book_id = b.id
    WHERE b.id = ? AND b.status = 'approved'
    LIMIT 1
");
$stmt->execute([$bookId]);
$book = $stmt->fetch();

if (!$book) {
    set_flash('danger', 'This book could not be found or is not currently published.');
    redirect(url('books.php'));
}

// Handle Review Submission (POST)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_review'])) {
    verify_csrf();
    $user = require_login(url('book_details.php?id=' . $bookId));

    $rating = (int)($_POST['rating'] ?? 0);
    $comment = trim((string)($_POST['comment'] ?? ''));

    if ($rating < 1 || $rating > 5 || $comment === '') {
        set_flash('danger', 'Please select a star rating (1-5) and write a review comment.');
    } else {
        $revStmt = $pdo->prepare("
            INSERT INTO reviews (book_id, user_id, rating, comment, status)
            VALUES (?, ?, ?, ?, 'visible')
            ON DUPLICATE KEY UPDATE rating = VALUES(rating), comment = VALUES(comment), status = 'visible'
        ");
        $revStmt->execute([$bookId, $user['id'], $rating, $comment]);
        set_flash('success', 'Thank you! Your review has been saved.');
    }
    redirect(url('book_details.php?id=' . $bookId . '#reviews'));
}

// Fetch available formats & prices
$priceStmt = $pdo->prepare("
    SELECT bf.format_type, bp.price
    FROM book_formats bf
    INNER JOIN book_prices bp ON bp.book_id = bf.book_id AND bp.format_type = bf.format_type
    WHERE bf.book_id = ? AND bf.is_available = 1
    ORDER BY FIELD(bf.format_type, 'ebook', 'physical')
");
$priceStmt->execute([$bookId]);
$formats = [];
foreach ($priceStmt->fetchAll() as $row) {
    $formats[$row['format_type']] = (float)$row['price'];
}

// Fetch visible reviews & rating summary
$reviewsStmt = $pdo->prepare("
    SELECT r.*, u.name AS reviewer_name
    FROM reviews r
    INNER JOIN users u ON u.id = r.user_id
    WHERE r.book_id = ? AND r.status = 'visible'
    ORDER BY r.created_at DESC
");
$reviewsStmt->execute([$bookId]);
$reviews = $reviewsStmt->fetchAll();

$avgRating = 0.0;
if ($reviews) {
    $avgRating = array_sum(array_column($reviews, 'rating')) / count($reviews);
}

// Check if current logged-in customer already purchased the eBook
$currentUser = current_user();
$purchasedEbookOrderId = 0;
if ($currentUser) {
    $dlCheck = $pdo->prepare("
        SELECT o.id
        FROM orders o
        INNER JOIN order_items oi ON oi.order_id = o.id
        LEFT JOIN payments p ON p.order_id = o.id
        WHERE o.user_id = ? AND oi.book_id = ? AND oi.format_type = 'ebook'
          AND oi.ebook_access = 'unlocked' AND COALESCE(p.verification_status, 'verified') != 'rejected'
        ORDER BY o.id DESC
        LIMIT 1
    ");
    $dlCheck->execute([$currentUser['id'], $bookId]);
    $purchasedEbookOrderId = (int)$dlCheck->fetchColumn();
}

$pageTitle = $book['title'] . ' - ' . APP_NAME;
require_once __DIR__ . '/includes/navbar.php';
?>

<section class="py-4 border-bottom bg-subtle-blue">
    <div class="container">
        <nav aria-label="breadcrumb" class="small">
            <ol class="breadcrumb mb-0">
                <li class="breadcrumb-item"><a href="<?= e(url('index.php')) ?>">Home</a></li>
                <li class="breadcrumb-item"><a href="<?= e(url('books.php')) ?>">Browse Books</a></li>
                <li class="breadcrumb-item"><a href="<?= e(url('books.php?category=' . (int)$book['category_id'])) ?>"><?= e($book['category_name']) ?></a></li>
                <li class="breadcrumb-item active" aria-current="page"><?= e($book['title']) ?></li>
            </ol>
        </nav>
    </div>
</section>

<section class="py-5">
    <div class="container">
        <div class="row g-4 align-items-start">
            <!-- Cover Column -->
            <div class="col-md-4 text-center">
                <div class="bn-book-stage">
                    <img src="<?= e(cover_url($book['cover_image'])) ?>" alt="<?= e($book['title']) ?>" class="bn-book-cover-lg">
                </div>
            </div>

            <!-- Book Details & Purchase Options -->
            <div class="col-md-8">
                <span class="bn-format-pill mb-2"><?= e($book['category_name']) ?></span>
                <h1 class="h2 fw-bold mb-1"><?= e($book['title']) ?></h1>
                <p class="text-muted mb-2">
                    By <strong><?= e($book['pen_name']) ?></strong>
                    <?php if ((int)$book['author_verified'] === 1): ?>
                        <span class="badge bg-baby-blue text-navy border ms-1"><i class="bi bi-patch-check me-1"></i>Verified Author</span>
                    <?php endif; ?>
                </p>

                <?php if ($reviews): ?>
                    <div class="small mb-3">
                        <span class="bn-star-color me-1">
                            <?php for ($i = 1; $i <= 5; $i++): ?>
                                <i class="bi <?= $i <= round($avgRating) ? 'bi-star-fill' : 'bi-star' ?>"></i>
                            <?php endfor; ?>
                        </span>
                        <strong><?= number_format($avgRating, 1) ?></strong>
                        <span class="text-muted">(<?= count($reviews) ?> <?= count($reviews) === 1 ? 'review' : 'reviews' ?>)</span>
                    </div>
                <?php endif; ?>

                <p class="mb-4"><?= nl2br(e($book['description'])) ?></p>

                <!-- Metadata Row -->
                <div class="row g-2 small text-muted mb-4">
                    <div class="col-6 col-sm-3"><div class="bn-meta-tile"><strong class="text-navy">ISBN</strong><div class="mt-1"><?= e($book['isbn'] ?: 'N/A') ?></div></div></div>
                    <div class="col-6 col-sm-3"><div class="bn-meta-tile"><strong class="text-navy">Language</strong><div class="mt-1"><?= e($book['language']) ?></div></div></div>
                    <div class="col-6 col-sm-3"><div class="bn-meta-tile"><strong class="text-navy">Pages</strong><div class="mt-1"><?= $book['pages'] ? (int)$book['pages'] : 'N/A' ?></div></div></div>
                    <div class="col-6 col-sm-3"><div class="bn-meta-tile"><strong class="text-navy">Published</strong><div class="mt-1"><?= $book['publication_year'] ? (int)$book['publication_year'] : date('Y') ?></div></div></div>
                </div>

                <?php if ($purchasedEbookOrderId > 0 && !empty($book['ebook_file'])): ?>
                    <div class="alert alert-success d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
                        <div>
                            <i class="bi bi-check-circle me-1"></i>
                            You own the eBook edition of this book.
                        </div>
                        <a href="<?= e(url('download_ebook.php?book_id=' . $bookId . '&order_id=' . $purchasedEbookOrderId)) ?>" class="btn btn-success btn-sm">
                            <i class="bi bi-download me-1"></i>Download PDF
                        </a>
                    </div>
                <?php endif; ?>

                <!-- Choose Format & Add to Cart -->
                <?php if ($formats): ?>
                    <form method="POST" action="<?= e(url('cart_action.php')) ?>" class="bn-form-box p-3">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="add">
                        <input type="hidden" name="book_id" value="<?= $bookId ?>">

                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <span class="fw-semibold">Select Format</span>
                            <span id="selectedFormatPrice" class="fs-5 fw-bold text-navy">
                                <?= e(format_price(reset($formats))) ?>
                            </span>
                        </div>

                        <div class="row g-2">
                            <?php $first = true; ?>
                            <?php foreach ($formats as $fmtKey => $fmtPrice): ?>
                                <div class="col-sm-6">
                                    <label class="bn-format-option d-block w-100 <?= $first ? 'selected' : '' ?>">
                                        <div class="d-flex justify-content-between align-items-center">
                                            <div>
                                                <input type="radio"
                                                       name="format_type"
                                                       value="<?= e($fmtKey) ?>"
                                                       data-price="<?= e(format_price($fmtPrice)) ?>"
                                                       data-stock="<?= (int)$book['stock_quantity'] ?>"
                                                       class="form-check-input me-2"
                                                       <?= $first ? 'checked' : '' ?>>
                                                <span class="fw-semibold">
                                                    <?= $fmtKey === 'ebook' ? 'eBook (PDF)' : 'Physical Book' ?>
                                                </span>
                                            </div>
                                            <span class="fw-bold"><?= e(format_price($fmtPrice)) ?></span>
                                        </div>
                                        <div class="small text-muted ps-4 mt-1">
                                            <?= $fmtKey === 'ebook' ? 'Instant download' : ((int)$book['stock_quantity'] > 0 ? 'Paperback delivery' : 'Out of stock') ?>
                                        </div>
                                    </label>
                                </div>
                                <?php $first = false; ?>
                            <?php endforeach; ?>
                        </div>

                        <div id="selectedFormatStock" class="small text-muted mt-2"></div>

                        <div class="d-flex flex-wrap align-items-end gap-3 mt-3">
                            <div id="physicalQtyGroup" class="d-none" style="width: 110px;">
                                <label for="bookQuantityInput" class="form-label small mb-1">Quantity</label>
                                <input type="number" id="bookQuantityInput" name="quantity" value="1" min="1" max="<?= max(1, (int)$book['stock_quantity']) ?>" class="form-control">
                            </div>

                            <?php if ($currentUser && $currentUser['role'] !== 'customer'): ?>
                                <div class="small text-muted">
                                    Log in with a Customer account to purchase books.
                                </div>
                            <?php else: ?>
                                <button type="submit" id="addToCartBtn" class="btn btn-primary px-4">
                                    <i class="bi bi-cart-plus me-2"></i>Add to Cart
                                </button>
                            <?php endif; ?>
                        </div>
                    </form>
                <?php else: ?>
                    <div class="alert alert-warning">No purchase formats are currently enabled for this book.</div>
                <?php endif; ?>

                <!-- About the Author -->
                <div class="mt-4 pt-3 border-top">
                    <h2 class="h5 fw-semibold mb-1">About the Author: <?= e($book['pen_name']) ?></h2>
                    <?php if (!empty($book['author_qualification'])): ?>
                        <div class="small text-muted mb-2"><?= e($book['author_qualification']) ?></div>
                    <?php endif; ?>
                    <p class="small text-muted mb-0"><?= e($book['author_bio'] ?: 'Independent author publishing with BookNest.') ?></p>
                </div>
            </div>
        </div>

        <!-- Reviews & Ratings Section -->
        <div id="reviews" class="mt-5 pt-4 border-top">
            <div class="row g-4">
                <div class="col-lg-7">
                    <h2 class="h5 fw-semibold mb-3">Reader Reviews (<?= count($reviews) ?>)</h2>
                    <?php if ($reviews): ?>
                        <?php foreach ($reviews as $rev): ?>
                            <div class="border-bottom pb-3 mb-3">
                                <div class="d-flex justify-content-between align-items-center mb-1">
                                    <strong><?= e($rev['reviewer_name']) ?></strong>
                                    <span class="small text-muted"><?= e(date('d M Y', strtotime($rev['created_at']))) ?></span>
                                </div>
                                <div class="bn-star-color small mb-1">
                                    <?php for ($i = 1; $i <= 5; $i++): ?>
                                        <i class="bi <?= $i <= (int)$rev['rating'] ? 'bi-star-fill' : 'bi-star' ?>"></i>
                                    <?php endfor; ?>
                                </div>
                                <p class="small mb-0"><?= nl2br(e($rev['comment'])) ?></p>
                            </div>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <p class="text-muted small">No reviews yet. Be the first reader to share your feedback.</p>
                    <?php endif; ?>
                </div>

                <div class="col-lg-5">
                    <div class="bn-form-box">
                        <h3 class="h6 fw-semibold mb-3">Write a Review</h3>
                        <?php if ($currentUser): ?>
                            <form method="POST" action="<?= e(url('book_details.php?id=' . $bookId)) ?>">
                                <?= csrf_field() ?>
                                <input type="hidden" name="submit_review" value="1">

                                <div class="mb-3">
                                    <label for="ratingSelect" class="form-label small fw-semibold">Rating</label>
                                    <select id="ratingSelect" name="rating" class="form-select" required>
                                        <option value="5">5 - Excellent</option>
                                        <option value="4">4 - Very Good</option>
                                        <option value="3">3 - Good</option>
                                        <option value="2">2 - Fair</option>
                                        <option value="1">1 - Needs Improvement</option>
                                    </select>
                                </div>

                                <div class="mb-3">
                                    <label for="reviewComment" class="form-label small fw-semibold">Your Review</label>
                                    <textarea id="reviewComment" name="comment" rows="3" class="form-control" placeholder="Share what you liked about this book..." required></textarea>
                                </div>

                                <button type="submit" class="btn btn-primary btn-sm">Submit Review</button>
                            </form>
                        <?php else: ?>
                            <p class="small text-muted mb-2">Please log in to submit a rating and review for this book.</p>
                            <a href="<?= e(url('login.php?redirect=' . urlencode(url('book_details.php?id=' . $bookId)))) ?>" class="btn btn-outline-primary btn-sm">Login to Review</a>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>
</section>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
