<?php
/**
 * Reusable Book Card Component
 * Expects $book array with:
 *   id, title, cover_image, author_name, category_name,
 *   ebook_price, physical_price, stock_quantity, avg_rating, review_count
 */
$detailsUrl = url('book_details.php?id=' . (int)$book['id']);
$avgRating = isset($book['avg_rating']) ? (float)$book['avg_rating'] : 0.0;
$reviewCount = isset($book['review_count']) ? (int)$book['review_count'] : 0;
?>
<div class="col-sm-6 col-lg-3">
    <div class="bn-book-card">
        <a href="<?= e($detailsUrl) ?>" class="bn-book-cover-wrap text-decoration-none">
            <img src="<?= e(cover_url($book['cover_image'] ?? null)) ?>"
                 alt="<?= e($book['title']) ?>"
                 class="bn-book-cover">
        </a>
        <div class="bn-book-body">
            <div class="bn-book-category"><?= e($book['category_name']) ?></div>
            <h3 class="bn-book-title">
                <a href="<?= e($detailsUrl) ?>"><?= e($book['title']) ?></a>
            </h3>
            <p class="small text-muted mb-1">by <?= e($book['author_name']) ?></p>

            <div class="bn-rating-row">
                <?php if ($reviewCount > 0): ?>
                    <span class="text-warning">
                        <?php for ($i = 1; $i <= 5; $i++): ?>
                            <i class="bi <?= $i <= round($avgRating) ? 'bi-star-fill' : 'bi-star' ?>"></i>
                        <?php endfor; ?>
                    </span>
                    <span class="ms-1 fw-medium text-navy"><?= number_format($avgRating, 1) ?></span>
                    <span>(<?= $reviewCount ?>)</span>
                <?php else: ?>
                    <span>New Release</span>
                <?php endif; ?>
            </div>

            <div class="bn-price-row mt-auto">
                <?php if (!empty($book['ebook_price'])): ?>
                    <div class="d-flex justify-content-between align-items-center small mb-1">
                        <span class="text-muted">eBook (PDF)</span>
                        <span class="fw-semibold text-navy"><?= e(format_price($book['ebook_price'])) ?></span>
                    </div>
                <?php endif; ?>
                <?php if (!empty($book['physical_price'])): ?>
                    <div class="d-flex justify-content-between align-items-center small">
                        <span class="text-muted">Paperback</span>
                        <span class="fw-semibold text-navy"><?= e(format_price($book['physical_price'])) ?></span>
                    </div>
                <?php endif; ?>
            </div>

            <a href="<?= e($detailsUrl) ?>" class="btn btn-outline-primary btn-sm w-100">View Book</a>
        </div>
    </div>
</div>
