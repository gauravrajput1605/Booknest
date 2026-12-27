<?php
require_once __DIR__ . '/includes/init.php';

/**
 * Secure Subscription Payment Proof Viewer
 * - Only Admin or the owning Author can view the uploaded subscription screenshot.
 */

$user = require_role(['admin', 'author']);
release_session_lock();
$pdo = get_db();
$subPayId = (int)($_GET['payment_id'] ?? 0);

if ($subPayId <= 0) {
    http_response_code(400);
    exit('Invalid subscription payment ID.');
}

$stmt = $pdo->prepare("
    SELECT sp.id, sp.author_id, spp.screenshot_path, spp.mime_type
    FROM subscription_payments sp
    INNER JOIN subscription_payment_proofs spp ON spp.subscription_payment_id = sp.id
    WHERE sp.id = ?
    LIMIT 1
");
$stmt->execute([$subPayId]);
$proof = $stmt->fetch();

if (!$proof || empty($proof['screenshot_path'])) {
    http_response_code(404);
    exit('Subscription payment proof not found.');
}

if ($user['role'] === 'author') {
    $author = get_author_by_user($pdo, (int)$user['id']);
    if (!$author || (int)$author['id'] !== (int)$proof['author_id']) {
        http_response_code(403);
        exit('Access denied. You cannot view another author\'s subscription payment proof.');
    }
}

$filePath = UPLOAD_SUBSCRIPTION_PROOFS_PATH . '/' . basename($proof['screenshot_path']);
if (!is_file($filePath)) {
    http_response_code(404);
    exit('Proof file missing on server.');
}

$finfo = new finfo(FILEINFO_MIME_TYPE);
$mime = $finfo->file($filePath) ?: ($proof['mime_type'] ?: 'image/png');

header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($filePath));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=300');
readfile($filePath);
exit;
