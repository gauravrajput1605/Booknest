<?php
/**
 * Blue Dart Shipping Validation, Protected Receipt Storage & BookNest Notifications
 */

function normalize_consignment_number(string $raw): string
{
    $clean = strtoupper(trim($raw));
    return (string)preg_replace('/\s+/', '', $clean);
}

/**
 * Validate India Post Speed Post and other valid India Post article-number formats.
 * Returns ['ok' => bool, 'error' => ?string, 'format_note' => string]
 */
function validate_india_post_consignment(string $consignment): array
{
    if ($consignment === '') {
        return ['ok' => false, 'error' => 'India Post consignment / tracking number is mandatory.', 'format_note' => ''];
    }

    // Reject repeated identical digits/characters
    if (preg_match('/^(.)\1+$/', $consignment)) {
        return ['ok' => false, 'error' => 'The consignment number appears invalid.', 'format_note' => ''];
    }

    // Standard 13-char UPU S10 India Post format (e.g., EE123456789IN for Speed Post, RM..IN, CP..IN)
    if (preg_match('/^[A-Z]{2}\d{9}IN$/', $consignment)) {
        $note = strpos($consignment, 'E') === 0
            ? 'Standard India Post Speed Post format (13-char S10)'
            : 'Valid India Post registered/parcel article format (13-char S10)';
        return ['ok' => true, 'error' => null, 'format_note' => $note];
    }

    // Other valid India Post domestic / BNPL / bulk barcode article formats (11-18 alphanumeric/numeric)
    if (preg_match('/^(?:[A-Z]{1,2}\d{10,15}|\d{12,18})$/', $consignment)) {
        return ['ok' => true, 'error' => null, 'format_note' => 'Valid India Post domestic article format'];
    }

    return [
        'ok' => false,
        'error' => 'Invalid India Post consignment format. Enter a standard 13-character Speed Post number (e.g., EE123456789IN) or a valid 12-18 digit India Post article number.',
        'format_note' => '',
    ];
}

/**
 * Validate Blue Dart AWB / Tracking Number format (no API calls).
 * Returns ['ok' => bool, 'error' => ?string, 'format_note' => string]
 */
function validate_blue_dart_awb(string $awb): array
{
    if ($awb === '') {
        return ['ok' => false, 'error' => 'Blue Dart AWB / Tracking Number is mandatory.', 'format_note' => ''];
    }
    if (preg_match('/^(.)\1+$/', $awb)) {
        return ['ok' => false, 'error' => 'The Blue Dart AWB tracking number appears invalid.', 'format_note' => ''];
    }
    if (preg_match('/^(?=.*\d)[A-Z0-9]{8,20}$/', $awb)) {
        return ['ok' => true, 'error' => null, 'format_note' => 'Valid Blue Dart AWB / tracking format'];
    }

    return [
        'ok' => false,
        'error' => 'Invalid Blue Dart AWB format. Enter an 8-20 character alphanumeric or numeric Blue Dart tracking number (e.g., 12345678901).',
        'format_note' => '',
    ];
}

/**
 * Dispatch Blue Dart tracking number validation.
 */
function validate_courier_tracking(string $courierService, string $trackingNumber): array
{
    return validate_blue_dart_awb($trackingNumber);
}

/**
 * Validate optional author-provided order tracking link (defaults to official Blue Dart URL).
 * Returns ['ok' => bool, 'url' => string, 'error' => ?string]
 */
function validate_tracking_url(string $rawUrl): array
{
    $url = trim($rawUrl);
    if ($url === '') {
        return ['ok' => true, 'url' => BLUE_DART_TRACKING_URL, 'error' => null];
    }
    if (strlen($url) > 500 || filter_var($url, FILTER_VALIDATE_URL) === false) {
        return ['ok' => false, 'url' => '', 'error' => 'Please enter a valid Order Tracking Link (starting with https:// or http://).'];
    }
    $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
    if (!in_array($scheme, ['http', 'https'], true)) {
        return ['ok' => false, 'url' => '', 'error' => 'Order Tracking Link must start with https:// or http://.'];
    }
    return ['ok' => true, 'url' => $url, 'error' => null];
}

/**
 * Validate uploaded shipping booking receipt image (optional for Blue Dart).
 */
function validate_shipping_receipt_upload(array $file): array
{
    if (!isset($file['error']) || $file['error'] === UPLOAD_ERR_NO_FILE) {
        return ['ok' => false, 'error' => 'Booking receipt image file is missing.'];
    }
    if ($file['error'] !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'error' => 'Booking receipt upload failed (error code ' . $file['error'] . ').'];
    }
    if ($file['size'] <= 0 || $file['size'] > MAX_SCREENSHOT_SIZE) {
        return ['ok' => false, 'error' => 'Booking receipt image must be smaller than 5 MB.'];
    }

    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
        return ['ok' => false, 'error' => 'Booking receipt must be JPG, PNG, or WEBP format.'];
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($file['tmp_name']);
    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
        return ['ok' => false, 'error' => 'Uploaded receipt file is not a valid image.'];
    }

    $imgInfo = @getimagesize($file['tmp_name']);
    if (!$imgInfo || empty($imgInfo[0]) || empty($imgInfo[1])) {
        return ['ok' => false, 'error' => 'Uploaded booking receipt image is corrupted or unreadable.'];
    }
    if ((int)$imgInfo[0] < 100 || (int)$imgInfo[1] < 100) {
        return ['ok' => false, 'error' => 'Booking receipt image resolution is too small (minimum 100x100 px).'];
    }

    // Verify image decodability via System.Drawing helper if available
    $tempCopy = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bn_rcpt_' . bin2hex(random_bytes(6)) . '.' . $ext;
    if (@copy($file['tmp_name'], $tempCopy)) {
        $psScript = __DIR__ . '/image_verify.ps1';
        if (is_file($psScript)) {
            $cmd = 'powershell -NoProfile -ExecutionPolicy Bypass -File ' . escapeshellarg($psScript) . ' -ImgPath ' . escapeshellarg($tempCopy);
            $output = [];
            @exec($cmd, $output);
            $decoded = json_decode(trim(implode("\n", $output)), true);
            if (is_array($decoded) && empty($decoded['valid'])) {
                @unlink($tempCopy);
                return ['ok' => false, 'error' => 'Uploaded booking receipt failed image integrity verification.'];
            }
        }
        @unlink($tempCopy);
    }

    return [
        'ok'     => true,
        'ext'    => $ext,
        'mime'   => $mime,
        'sha256' => hash_file('sha256', $file['tmp_name']),
    ];
}

function save_shipping_receipt_file(string $tmpPath, string $ext): string
{
    if (!is_dir(UPLOAD_SHIPPING_RECEIPTS_PATH)) {
        mkdir(UPLOAD_SHIPPING_RECEIPTS_PATH, 0755, true);
    }
    $filename = 'receipt_' . date('Ymd_His') . '_' . bin2hex(random_bytes(6)) . '.' . $ext;
    $dest = UPLOAD_SHIPPING_RECEIPTS_PATH . '/' . $filename;
    if (!move_uploaded_file($tmpPath, $dest)) {
        throw new RuntimeException('Could not save shipping booking receipt securely.');
    }
    return $filename;
}

function create_booknest_notification(
    PDO $pdo,
    int $userId,
    ?int $orderId,
    ?int $orderItemId,
    string $eventType,
    string $title,
    string $message
): void {
    $allowed = ['order_accepted', 'book_dispatched', 'tracking_added', 'order_delivered'];
    if (!in_array($eventType, $allowed, true)) {
        return;
    }
    $stmt = $pdo->prepare("
        INSERT INTO notifications (user_id, order_id, order_item_id, event_type, title, message)
        VALUES (?, ?, ?, ?, ?, ?)
    ");
    $stmt->execute([$userId, $orderId, $orderItemId, $eventType, $title, $message]);
}

function get_unread_notifications_count(PDO $pdo, int $userId): int
{
    if ($userId <= 0) {
        return 0;
    }
    try {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0");
        $stmt->execute([$userId]);
        return (int)$stmt->fetchColumn();
    } catch (Throwable $e) {
        return 0;
    }
}
