<?php
/**
 * Cashfree Sandbox Webhook Receiver Endpoint
 * Verifies HMAC-SHA256 signature (x-webhook-timestamp + '.' + rawBody)
 * and prevents duplicate webhook event processing.
 */

require_once __DIR__ . '/includes/init.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'message' => 'Method Not Allowed']);
    exit;
}

$rawBody = file_get_contents('php://input');
if ($rawBody === false || trim($rawBody) === '') {
    http_response_code(400);
    echo json_encode(['ok' => false, 'message' => 'Empty webhook payload']);
    exit;
}

$headers = function_exists('getallheaders') ? getallheaders() : [];
if (!$headers) {
    foreach ($_SERVER as $k => $v) {
        if (strpos($k, 'HTTP_') === 0) {
            $hName = str_replace('_', '-', strtolower(substr($k, 5)));
            $headers[$hName] = $v;
        }
    }
}

try {
    $pdo = get_db();
    $res = cashfree_sandbox_handle_webhook($pdo, $headers, $rawBody);
    http_response_code((int)$res['http_code']);
    echo json_encode($res);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'message' => 'Webhook processing error']);
}
