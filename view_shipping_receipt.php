<?php
require_once __DIR__ . '/includes/init.php';

/**
 * Secure Shipping Booking Receipt Viewer
 * - Receipts are stored outside public HTTP access in uploads/shipping_receipts/.
 * - Only Admin, the owning Customer, or the shipping Author can view.
 */

$user = require_login($_SERVER['REQUEST_URI'] ?? '');
release_session_lock();
$pdo = get_db();
$shipmentId = (int)($_GET['shipment_id'] ?? 0);

if ($shipmentId <= 0) {
    http_response_code(400);
    exit('Invalid shipment ID.');
}

$stmt = $pdo->prepare("
    SELECT s.*, o.user_id AS customer_id
    FROM order_shipments s
    INNER JOIN orders o ON o.id = s.order_id
    WHERE s.id = ?
    LIMIT 1
");
$stmt->execute([$shipmentId]);
$shipment = $stmt->fetch();

if (!$shipment || empty($shipment['receipt_image'])) {
    http_response_code(404);
    exit('Booking receipt not found.');
}

$authorized = false;
if ($user['role'] === 'admin') {
    $authorized = true;
} elseif ($user['role'] === 'customer') {
    if ((int)$shipment['customer_id'] === (int)$user['id']) {
        $authorized = true;
    }
} elseif ($user['role'] === 'author') {
    $author = get_author_by_user($pdo, (int)$user['id']);
    if ($author && (int)$author['id'] === (int)$shipment['author_id']) {
        $authorized = true;
    }
}

if (!$authorized) {
    http_response_code(403);
    exit('Access denied. You are not authorized to view this shipping booking receipt.');
}

$filePath = UPLOAD_SHIPPING_RECEIPTS_PATH . '/' . basename($shipment['receipt_image']);
if (!is_file($filePath)) {
    http_response_code(404);
    exit('Receipt image missing on server.');
}

$finfo = new finfo(FILEINFO_MIME_TYPE);
$mime = $finfo->file($filePath) ?: 'image/png';

header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($filePath));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=300');
readfile($filePath);
exit;
