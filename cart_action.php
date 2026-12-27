<?php
require_once __DIR__ . '/includes/init.php';

if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['action'] ?? '') === 'count') {
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    $u = current_user();
    release_session_lock();
    $cnt = ($u && $u['role'] === 'customer') ? get_cart_count(get_db(), (int)$u['id']) : 0;
    echo json_encode(['count' => $cnt]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect(url('books.php'));
}

verify_csrf();
$user = require_role('customer');
$pdo = get_db();

$action = trim((string)($_POST['action'] ?? ''));

if ($action === 'add') {
    $bookId = (int)($_POST['book_id'] ?? 0);
    $format = trim((string)($_POST['format_type'] ?? ''));
    $qty = max(1, (int)($_POST['quantity'] ?? 1));

    if ($bookId <= 0 || !in_array($format, ['ebook', 'physical'], true)) {
        set_flash('danger', 'Invalid book or format selected.');
        redirect(url('books.php'));
    }

    // Verify book is approved, format is available, and price exists
    $stmt = $pdo->prepare("
        SELECT b.id, b.title, bp.price, COALESCE(inv.stock_quantity, 0) AS stock_quantity
        FROM books b
        INNER JOIN book_formats bf ON bf.book_id = b.id AND bf.format_type = ? AND bf.is_available = 1
        INNER JOIN book_prices bp ON bp.book_id = b.id AND bp.format_type = ?
        LEFT JOIN inventory inv ON inv.book_id = b.id
        WHERE b.id = ? AND b.status = 'approved'
        LIMIT 1
    ");
    $stmt->execute([$format, $format, $bookId]);
    $book = $stmt->fetch();

    if (!$book) {
        set_flash('danger', 'This book or selected format is no longer available.');
        redirect(url('books.php'));
    }

    if ($format === 'ebook') {
        $qty = 1;
    } else {
        if ((int)$book['stock_quantity'] <= 0) {
            set_flash('danger', 'Sorry, the physical edition of this book is currently out of stock.');
            redirect(url('book_details.php?id=' . $bookId));
        }
        // Check existing cart quantity for this physical book
        $existingStmt = $pdo->prepare("SELECT quantity FROM cart WHERE user_id = ? AND book_id = ? AND format_type = 'physical'");
        $existingStmt->execute([$user['id'], $bookId]);
        $existingQty = (int)$existingStmt->fetchColumn();
        $newQty = $existingQty + $qty;
        if ($newQty > (int)$book['stock_quantity']) {
            $newQty = (int)$book['stock_quantity'];
            set_flash('warning', 'Cart quantity adjusted to maximum available stock (' . $newQty . ').');
        }
        $qty = $newQty;
    }

    if ($format === 'ebook') {
        $upsert = $pdo->prepare("
            INSERT INTO cart (user_id, book_id, format_type, quantity)
            VALUES (?, ?, 'ebook', 1)
            ON DUPLICATE KEY UPDATE quantity = 1
        ");
        $upsert->execute([$user['id'], $bookId]);
    } else {
        $upsert = $pdo->prepare("
            INSERT INTO cart (user_id, book_id, format_type, quantity)
            VALUES (?, ?, 'physical', ?)
            ON DUPLICATE KEY UPDATE quantity = VALUES(quantity)
        ");
        $upsert->execute([$user['id'], $bookId, $qty]);
    }

    set_flash('success', '"' . $book['title'] . '" (' . format_badge_label($format) . ') added to your cart.');
    redirect(url('customer/cart.php'));
}

if ($action === 'update') {
    $cartId = (int)($_POST['cart_id'] ?? 0);
    $qty = max(1, (int)($_POST['quantity'] ?? 1));

    $stmt = $pdo->prepare("
        SELECT c.id, c.format_type, COALESCE(inv.stock_quantity, 0) AS stock_quantity
        FROM cart c
        LEFT JOIN inventory inv ON inv.book_id = c.book_id
        WHERE c.id = ? AND c.user_id = ?
        LIMIT 1
    ");
    $stmt->execute([$cartId, $user['id']]);
    $item = $stmt->fetch();

    if (!$item) {
        set_flash('danger', 'Cart item not found.');
        redirect(url('customer/cart.php'));
    }

    if ($item['format_type'] === 'ebook') {
        $qty = 1;
    } elseif ($qty > (int)$item['stock_quantity']) {
        $qty = max(1, (int)$item['stock_quantity']);
        set_flash('warning', 'Quantity capped to available stock (' . $qty . ').');
    } else {
        set_flash('success', 'Cart updated.');
    }

    $upd = $pdo->prepare("UPDATE cart SET quantity = ? WHERE id = ? AND user_id = ?");
    $upd->execute([$qty, $cartId, $user['id']]);
    redirect(url('customer/cart.php'));
}

if ($action === 'remove') {
    $cartId = (int)($_POST['cart_id'] ?? 0);
    $del = $pdo->prepare("DELETE FROM cart WHERE id = ? AND user_id = ?");
    $del->execute([$cartId, $user['id']]);
    set_flash('info', 'Item removed from cart.');
    redirect(url('customer/cart.php'));
}

redirect(url('customer/cart.php'));
