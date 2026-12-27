<?php
require_once __DIR__ . '/includes/init.php';

/**
 * Secure eBook PDF Download Endpoint
 * - Unlocks eBook automatically once mandatory screenshot + UTR are submitted (ebook_access = 'unlocked')
 * - Denies download immediately if access was revoked or payment rejected by Admin
 */

$user = require_login($_SERVER['REQUEST_URI'] ?? '');
$pdo = get_db();

$bookId = (int)($_GET['book_id'] ?? 0);
$orderId = (int)($_GET['order_id'] ?? 0);

if ($bookId <= 0) {
    http_response_code(400);
    exit('Invalid book request.');
}

$bookStmt = $pdo->prepare("SELECT id, title, slug, ebook_file, author_id FROM books WHERE id = ? LIMIT 1");
$bookStmt->execute([$bookId]);
$book = $bookStmt->fetch();

if (!$book || empty($book['ebook_file'])) {
    http_response_code(404);
    exit('eBook file is not available.');
}

$authorized = false;
$verifiedOrderId = 0;

if ($user['role'] === 'admin') {
    $authorized = true;
} elseif ($user['role'] === 'author') {
    $author = get_author_by_user($pdo, (int)$user['id']);
    if ($author && (int)$author['id'] === (int)$book['author_id']) {
        $authorized = true;
    }
}

if (!$authorized) {
    $sql = "
        SELECT o.id, oi.ebook_access, COALESCE(p.verification_status, 'verified') AS verification_status
        FROM orders o
        INNER JOIN order_items oi ON oi.order_id = o.id
        LEFT JOIN payments p ON p.order_id = o.id
        WHERE o.user_id = ?
          AND oi.book_id = ?
          AND oi.format_type = 'ebook'
          AND o.payment_status NOT IN ('failed', 'rejected', 'refunded')
    ";
    $params = [$user['id'], $bookId];

    if ($orderId > 0) {
        $sql .= " AND o.id = ?";
        $params[] = $orderId;
    }
    $sql .= " ORDER BY o.id DESC LIMIT 1";

    $check = $pdo->prepare($sql);
    $check->execute($params);
    $row = $check->fetch();

    if ($row) {
        if ($row['ebook_access'] === 'revoked' || $row['verification_status'] === 'rejected') {
            http_response_code(403);
            set_flash('danger', 'Your eBook access for this order has been revoked by the administrator.');
            redirect(url('customer/ebooks.php'));
        }
        if ($row['ebook_access'] === 'unlocked') {
            $authorized = true;
            $verifiedOrderId = (int)$row['id'];
        }
    }
}

if (!$authorized) {
    http_response_code(403);
    set_flash('danger', 'Unauthorized download attempt. Only customers with unlocked eBook access can download this PDF.');
    redirect(url('book_details.php?id=' . $bookId));
}

release_session_lock();

$safeFileName = basename($book['ebook_file']);
$filePath = UPLOAD_EBOOKS_PATH . '/' . $safeFileName;

if (!is_file($filePath)) {
    http_response_code(404);
    exit('The PDF file could not be found on the server.');
}

if ($verifiedOrderId > 0) {
    $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
    $logStmt = $pdo->prepare("
        INSERT INTO downloads (user_id, book_id, order_id, download_count, last_downloaded_at, ip_address)
        VALUES (?, ?, ?, 1, NOW(), ?)
        ON DUPLICATE KEY UPDATE
            download_count = download_count + 1,
            last_downloaded_at = NOW(),
            ip_address = VALUES(ip_address)
    ");
    $logStmt->execute([$user['id'], $bookId, $verifiedOrderId, $ip]);
}

$downloadName = ($book['slug'] ?: 'booknest-ebook') . '.pdf';

header('Content-Description: File Transfer');
header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="' . $downloadName . '"');
header('Content-Length: ' . filesize($filePath));
header('Cache-Control: private, max-age=0, must-revalidate');
header('Pragma: public');

readfile($filePath);
exit;
