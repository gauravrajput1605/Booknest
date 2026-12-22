<?php
require_once __DIR__ . '/../includes/init.php';

$user = require_role('customer');
$pdo = get_db();

$stmt = $pdo->prepare("
    SELECT c.id AS cart_id, c.book_id, c.format_type, c.quantity,
           b.title, b.cover_image, b.status AS book_status,
           a.pen_name AS author_name,
           bp.price AS unit_price,
           bf.is_available,
           COALESCE(inv.stock_quantity, 0) AS stock_quantity
    FROM cart c
    INNER JOIN books b ON b.id = c.book_id
    INNER JOIN authors a ON a.id = b.author_id
    LEFT JOIN book_formats bf ON bf.book_id = c.book_id AND bf.format_type = c.format_type
    LEFT JOIN book_prices bp ON bp.book_id = c.book_id AND bp.format_type = c.format_type
    LEFT JOIN inventory inv ON inv.book_id = c.book_id
    WHERE c.user_id = ?
    ORDER BY c.added_at DESC
");
$stmt->execute([$user['id']]);
$cartItems = $stmt->fetchAll();

$subtotal = 0.0;
$hasCheckoutIssue = false;

foreach ($cartItems as $item) {
    $linePrice = (float)($item['unit_price'] ?? 0);
    $subtotal += $linePrice * (int)$item['quantity'];

    if ($item['book_status'] !== 'approved' || (int)$item['is_available'] !== 1 || $linePrice <= 0) {
        $hasCheckoutIssue = true;
    }
    if ($item['format_type'] === 'physical' && (int)$item['stock_quantity'] < (int)$item['quantity']) {
        $hasCheckoutIssue = true;
    }
}

$pageTitle = 'My Cart - ' . APP_NAME;
$activeMenu = 'cart';
require_once __DIR__ . '/../includes/dashboard_sidebar.php';
?>

<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4">
    <div>
        <h1 class="h4 fw-bold mb-0">Shopping Cart</h1>
        <p class="small text-muted mb-0">Review your selected eBooks and printed books before checkout.</p>
    </div>
    <a href="<?= e(url('books.php')) ?>" class="btn btn-outline-primary btn-sm">Continue Browsing</a>
</div>

<?php if ($cartItems): ?>
    <div class="row g-4">
        <div class="col-lg-8">
            <div class="bn-table-wrap">
                <div class="table-responsive">
                    <table class="table align-middle">
                        <thead>
                            <tr>
                                <th>Book</th>
                                <th>Format</th>
                                <th>Price</th>
                                <th>Quantity</th>
                                <th>Total</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($cartItems as $item): ?>
                                <?php
                                $unitPrice = (float)($item['unit_price'] ?? 0);
                                $lineTotal = $unitPrice * (int)$item['quantity'];
                                $stockIssue = ($item['format_type'] === 'physical' && (int)$item['stock_quantity'] < (int)$item['quantity']);
                                ?>
                                <tr>
                                    <td>
                                        <div class="d-flex align-items-center gap-2">
                                            <img src="<?= e(cover_url($item['cover_image'])) ?>" alt="" style="width: 42px; height: 56px; object-fit: cover; border-radius: 4px;">
                                            <div>
                                                <a href="<?= e(url('book_details.php?id=' . (int)$item['book_id'])) ?>" class="fw-semibold text-decoration-none text-navy">
                                                    <?= e($item['title']) ?>
                                                </a>
                                                <div class="small text-muted">by <?= e($item['author_name']) ?></div>
                                                <?php if ($stockIssue): ?>
                                                    <div class="small text-danger">Only <?= (int)$item['stock_quantity'] ?> left in stock.</div>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                    </td>
                                    <td>
                                        <span class="bn-format-pill"><?= e(format_badge_label($item['format_type'])) ?></span>
                                    </td>
                                    <td><?= e(format_price($unitPrice)) ?></td>
                                    <td>
                                        <?php if ($item['format_type'] === 'ebook'): ?>
                                            <span class="small text-muted">1 (Digital)</span>
                                        <?php else: ?>
                                            <form method="POST" action="<?= e(url('cart_action.php')) ?>" class="d-flex align-items-center gap-1" style="max-width: 130px;">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="action" value="update">
                                                <input type="hidden" name="cart_id" value="<?= (int)$item['cart_id'] ?>">
                                                <input type="number" name="quantity" value="<?= (int)$item['quantity'] ?>" min="1" max="<?= max(1, (int)$item['stock_quantity']) ?>" class="form-control form-control-sm">
                                                <button type="submit" class="btn btn-outline-primary btn-sm">Set</button>
                                            </form>
                                        <?php endif; ?>
                                    </td>
                                    <td class="fw-semibold"><?= e(format_price($lineTotal)) ?></td>
                                    <td>
                                        <form method="POST" action="<?= e(url('cart_action.php')) ?>">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="remove">
                                            <input type="hidden" name="cart_id" value="<?= (int)$item['cart_id'] ?>">
                                            <button type="submit" class="btn btn-outline-danger btn-sm" title="Remove">
                                                <i class="bi bi-trash"></i>
                                            </button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <div class="col-lg-4">
            <div class="bn-form-box">
                <h2 class="h6 fw-semibold mb-3">Order Summary</h2>
                <div class="d-flex justify-content-between mb-2 small">
                    <span class="text-muted">Items Subtotal</span>
                    <span><?= e(format_price($subtotal)) ?></span>
                </div>
                <div class="d-flex justify-content-between mb-3 small">
                    <span class="text-muted">Shipping</span>
                    <span class="text-success">Free</span>
                </div>
                <hr class="bn-divider">
                <div class="d-flex justify-content-between fw-bold mb-3">
                    <span>Total Payable</span>
                    <span><?= e(format_price($subtotal)) ?></span>
                </div>

                <?php if ($hasCheckoutIssue): ?>
                    <div class="alert alert-warning small mb-3">
                        Please adjust item quantities or remove unavailable books before checkout.
                    </div>
                    <button class="btn btn-primary w-100" disabled>Proceed to Checkout</button>
                <?php else: ?>
                    <a href="<?= e(url('customer/checkout.php')) ?>" class="btn btn-primary w-100">
                        Proceed to Checkout
                    </a>
                <?php endif; ?>
            </div>
        </div>
    </div>
<?php else: ?>
    <div class="bn-form-box text-center py-5">
        <p class="fw-semibold mb-2">Your cart is empty.</p>
        <p class="small text-muted mb-3">Explore published eBooks and physical books to add items to your cart.</p>
        <a href="<?= e(url('books.php')) ?>" class="btn btn-primary btn-sm">Browse Books</a>
    </div>
<?php endif; ?>

<?php require_once __DIR__ . '/../includes/dashboard_footer.php'; ?>
