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
$hasEbook = !empty($book['ebook_price']);
$hasPhysical = !empty($book['physical_price']);
$formatTag = ($hasEbook && $hasPhysical) ? 'Bundle' : ($hasEbook ? 'PDF' : 'Paperback');
$bookPages = !empty($book['pages']) ? (int)$book['pages'] : 0;
$bookDesc = trim((string)($book['description'] ?? 'Comprehensive guide prepared by an independent BookNest author.'));
$priceParts = [];
if ($hasEbook) {
    $priceParts[] = 'eBook ' . format_price($book['ebook_price']);
}
if ($hasPhysical) {
    $priceParts[] = 'Paperback ' . format_price($book['physical_price']);
}
$previewPriceNote = implode(' • ', $priceParts);
$previewMeta = ($bookPages > 0 ? $bookPages . ' pages • ' : '')
    . (!empty($book['language']) ? $book['language'] : 'English')
    . (!empty($book['isbn']) ? ' • ISBN: ' . $book['isbn'] : '');
?>
<div class="col-sm-6 col-lg-3 bn-catalog-item" data-category-id="<?= (int)($book['category_id'] ?? 0) ?>">
    <div class="bn-book-card">
        <div class="bn-book-cover-wrap">
            <button type="button"
                    class="bn-card-save-btn"
                    data-book-id="<?= (int)$book['id'] ?>"
                    title="Save book for later"
                    aria-label="Save book">
                <i class="bi bi-bookmark"></i>
            </button>
            <span class="bn-cover-tag"><?= e($formatTag) ?></span>
            <a href="<?= e($detailsUrl) ?>" class="d-flex align-items-center justify-content-center h-100 w-100 text-decoration-none">
                <img src="<?= e(cover_url($book['cover_image'] ?? null)) ?>"
                     alt="<?= e($book['title']) ?>"
                     class="bn-book-cover">
            </a>
        </div>
        <div class="bn-book-body">
            <div class="bn-book-category"><?= e($book['category_name']) ?></div>
            <h3 class="bn-book-title">
                <a href="<?= e($detailsUrl) ?>"><?= e($book['title']) ?></a>
            </h3>
            <p class="small text-muted mb-2 text-truncate">by <?= e($book['author_name']) ?></p>

            <div class="bn-rating-row d-flex justify-content-between align-items-center gap-1">
                <span>
                    <?php if ($reviewCount > 0): ?>
                        <span class="bn-star-color">
                            <?php for ($i = 1; $i <= 5; $i++): ?>
                                <i class="bi <?= $i <= round($avgRating) ? 'bi-star-fill' : 'bi-star' ?>"></i>
                            <?php endfor; ?>
                        </span>
                        <span class="ms-1 fw-semibold text-navy"><?= number_format($avgRating, 1) ?></span>
                        <span>(<?= $reviewCount ?>)</span>
                    <?php else: ?>
                        <span class="small text-muted">New Release</span>
                    <?php endif; ?>
                </span>
                <?php if ($bookPages > 0): ?>
                    <span class="small text-muted"><?= $bookPages ?>p</span>
                <?php endif; ?>
            </div>

            <div class="bn-price-row mt-auto">
                <?php if ($hasEbook): ?>
                    <div class="bn-price-chip">
                        <span class="bn-price-chip-label">eBook (PDF)</span>
                        <span class="bn-price-chip-val"><?= e(format_price($book['ebook_price'])) ?></span>
                    </div>
                <?php endif; ?>
                <?php if ($hasPhysical): ?>
                    <div class="bn-price-chip">
                        <span class="bn-price-chip-label">Paperback</span>
                        <span class="bn-price-chip-val"><?= e(format_price($book['physical_price'])) ?></span>
                    </div>
                <?php endif; ?>
            </div>

            <div class="d-flex gap-2">
                <a href="<?= e($detailsUrl) ?>" class="btn btn-primary btn-sm flex-grow-1">View Book</a>
                <button type="button"
                        class="btn btn-outline-secondary btn-sm bn-look-inside-btn"
                        data-bs-toggle="modal"
                        data-bs-target="#bnPreviewModal"
                        data-title="<?= e($book['title']) ?>"
                        data-author="<?= e($book['author_name']) ?>"
                        data-category="<?= e($book['category_name']) ?>"
                        data-cover="<?= e(cover_url($book['cover_image'] ?? null)) ?>"
                        data-desc="<?= e($bookDesc) ?>"
                        data-meta="<?= e($previewMeta) ?>"
                        data-price-note="<?= e($previewPriceNote) ?>"
                        data-url="<?= e($detailsUrl) ?>"
                        title="Look Inside Sample Preview">
                    <i class="bi bi-eye"></i>
                </button>
            </div>
        </div>
    </div>
</div>
