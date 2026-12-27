<?php
require_once __DIR__ . '/includes/init.php';

/**
 * Secure Payment Screenshot Viewer
 * - Screenshots are stored outside public HTTP access in uploads/payment_screenshots/.
 * - Only Admin, the owning Customer, or an Author whose book is in the order can view.
 */

$user = require_login($_SERVER['REQUEST_URI'] ?? '');
release_session_lock();
$pdo = get_db();
$paymentId = (int)($_GET['payment_id'] ?? 0);

if ($paymentId <= 0) {
    http_response_code(400);
    exit('Invalid payment ID.');
}

$stmt = $pdo->prepare("SELECT * FROM payments WHERE id = ? LIMIT 1");
$stmt->execute([$paymentId]);
$payment = $stmt->fetch();

if (!$payment || empty($payment['screenshot_path'])) {
    http_response_code(404);
    exit('Payment screenshot not found.');
}

$authorized = false;

if ($user['role'] === 'admin') {
    $authorized = true;
} elseif ($user['role'] === 'customer') {
    // Strictly prevent customers from accessing other customers' payment records
    if ((int)$payment['user_id'] === (int)$user['id']) {
        $authorized = true;
    }
} elseif ($user['role'] === 'author') {
    $author = get_author_by_user($pdo, (int)$user['id']);
    if ($author) {
        $chk = $pdo->prepare("
            SELECT COUNT(*)
            FROM order_items oi
            INNER JOIN books b ON b.id = oi.book_id
            WHERE oi.order_id = ? AND b.author_id = ?
        ");
        $chk->execute([$payment['order_id'], $author['id']]);
        if ((int)$chk->fetchColumn() > 0) {
            $authorized = true;
        }
    }
}

if (!$authorized) {
    http_response_code(403);
    exit('Access denied. You are not authorized to view this payment screenshot.');
}

$filePath = UPLOAD_SCREENSHOTS_PATH . '/' . basename($payment['screenshot_path']);
if (!is_file($filePath)) {
    http_response_code(404);
    exit('Screenshot file missing on server.');
}

$finfo = new finfo(FILEINFO_MIME_TYPE);
$mime = $finfo->file($filePath) ?: 'image/png';

header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($filePath));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=300');
readfile($filePath);
exit;
