<?php
/**
 * Payment Screenshot, UTR Validation, OCR Comparison, Duplicate Detection & Audit Logging
 *
 * IMPORTANT: Format-valid UTRs, OCR matches, and uploaded screenshots do NOT prove
 * bank or NPCI settlement. They serve as submitted payment proof for verification.
 */

/**
 * Normalize UTR / transaction reference for consistent validation and uniqueness checks.
 */
function normalize_utr(string $utr): string
{
    $clean = strtoupper(trim($utr));
    $clean = preg_replace('/\s+/', '', $clean);
    return (string)$clean;
}

/**
 * Validate UTR format according to the selected payment method.
 * Returns ['ok' => bool, 'error' => ?string, 'suspicious_reasons' => array]
 */
function validate_utr_by_method(string $utr, string $method): array
{
    $reasons = [];

    if ($utr === '') {
        return ['ok' => false, 'error' => 'UTR / Transaction Reference Number is mandatory.', 'suspicious_reasons' => []];
    }

    switch ($method) {
        case 'upi':
            if (!preg_match('/^\d{12}$/', $utr)) {
                return [
                    'ok' => false,
                    'error' => 'For UPI payments, enter a valid 12-digit numeric UTR / Reference Number (e.g., 412345678901).',
                    'suspicious_reasons' => [],
                ];
            }
            if (preg_match('/^(\d)\1{11}$/', $utr)) {
                return [
                    'ok' => false,
                    'error' => 'The entered UPI UTR appears invalid (repeated identical digits). Please enter your real 12-digit UTR.',
                    'suspicious_reasons' => [],
                ];
            }
            if (in_array($utr, ['123456789012', '012345678901', '987654321098'], true)) {
                $reasons[] = 'Sequential digit pattern detected in UPI UTR';
            }
            break;

        case 'imps':
            if (!preg_match('/^(?:\d{12}|[A-Z0-9]{10,20})$/', $utr)) {
                return [
                    'ok' => false,
                    'error' => 'For IMPS, enter a valid 12-digit RRN or 10-20 character alphanumeric reference.',
                    'suspicious_reasons' => [],
                ];
            }
            break;

        case 'neft_rtgs':
            if (!preg_match('/^[A-Z]{4}[A-Z0-9]{8,18}$/', $utr)) {
                return [
                    'ok' => false,
                    'error' => 'For NEFT/RTGS, enter a valid UTR starting with a 4-letter bank code (12-22 alphanumeric characters).',
                    'suspicious_reasons' => [],
                ];
            }
            break;

        case 'netbanking':
            if (!preg_match('/^[A-Z0-9_-]{8,30}$/', $utr)) {
                return [
                    'ok' => false,
                    'error' => 'Enter a valid 8-30 character NetBanking transaction reference ID.',
                    'suspicious_reasons' => [],
                ];
            }
            break;

        default:
            return ['ok' => false, 'error' => 'Unsupported payment method selected.', 'suspicious_reasons' => []];
    }

    return ['ok' => true, 'error' => null, 'suspicious_reasons' => $reasons];
}

/**
 * Validate uploaded payment screenshot by size, extension, MIME, image dimensions,
 * actual image decodability, SHA-256 hash, perceptual dHash, and Windows OCR extraction.
 */
function validate_and_analyze_screenshot(array $file): array
{
    if (!isset($file['error']) || $file['error'] === UPLOAD_ERR_NO_FILE) {
        return ['ok' => false, 'error' => 'Payment screenshot upload is compulsory.'];
    }
    if ($file['error'] !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'error' => 'Screenshot upload failed (error code ' . $file['error'] . ').'];
    }
    if ($file['size'] <= 0 || $file['size'] > MAX_SCREENSHOT_SIZE) {
        return ['ok' => false, 'error' => 'Payment screenshot must be between 1 byte and 5 MB.'];
    }

    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    $allowedExts = ['jpg', 'jpeg', 'png', 'webp'];
    if (!in_array($ext, $allowedExts, true)) {
        return ['ok' => false, 'error' => 'Payment screenshot must be a JPG, PNG, or WEBP image.'];
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($file['tmp_name']);
    $allowedMimes = ['image/jpeg', 'image/png', 'image/webp'];
    if (!in_array($mime, $allowedMimes, true)) {
        return ['ok' => false, 'error' => 'Uploaded file content is not a valid image (' . $mime . ').'];
    }

    $imgInfo = @getimagesize($file['tmp_name']);
    if (!$imgInfo || empty($imgInfo[0]) || empty($imgInfo[1])) {
        return ['ok' => false, 'error' => 'Uploaded payment screenshot is corrupted or unreadable.'];
    }
    if ((int)$imgInfo[0] < 100 || (int)$imgInfo[1] < 100) {
        return ['ok' => false, 'error' => 'Payment screenshot resolution is too small (minimum 100x100 px).'];
    }

    $sha256 = hash_file('sha256', $file['tmp_name']);
    $dhash = null;
    $ocrText = '';

    // Copy to temp path with proper extension so System.Drawing / Windows OCR handles it cleanly
    $tempCopy = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bn_sc_' . bin2hex(random_bytes(6)) . '.' . $ext;
    if (@copy($file['tmp_name'], $tempCopy)) {
        $psScript = __DIR__ . '/image_verify.ps1';
        if (is_file($psScript)) {
            $cmd = 'powershell -NoProfile -ExecutionPolicy Bypass -File ' . escapeshellarg($psScript) . ' -ImgPath ' . escapeshellarg($tempCopy);
            $output = [];
            $exitCode = 0;
            @exec($cmd, $output, $exitCode);
            $jsonStr = trim(implode("\n", $output));
            $decoded = json_decode($jsonStr, true);

            if (is_array($decoded)) {
                if (empty($decoded['valid'])) {
                    @unlink($tempCopy);
                    return ['ok' => false, 'error' => 'Uploaded file failed image decoding verification. Please upload a valid screenshot.'];
                }
                $dhash = !empty($decoded['dhash']) ? (string)$decoded['dhash'] : null;
                $ocrText = (string)($decoded['ocr_text'] ?? '');
            }
        }
        @unlink($tempCopy);
    }

    return [
        'ok'       => true,
        'ext'      => $ext,
        'mime'     => $mime,
        'width'    => (int)$imgInfo[0],
        'height'   => (int)$imgInfo[1],
        'sha256'   => $sha256,
        'dhash'    => $dhash,
        'ocr_text' => $ocrText,
    ];
}

/**
 * Move verified screenshot to non-public protected directory.
 */
function save_payment_screenshot_file(string $tmpPath, string $ext): string
{
    if (!is_dir(UPLOAD_SCREENSHOTS_PATH)) {
        mkdir(UPLOAD_SCREENSHOTS_PATH, 0755, true);
    }
    $filename = 'sc_' . date('Ymd_His') . '_' . bin2hex(random_bytes(6)) . '.' . $ext;
    $dest = UPLOAD_SCREENSHOTS_PATH . '/' . $filename;
    if (!move_uploaded_file($tmpPath, $dest)) {
        throw new RuntimeException('Failed to store uploaded payment screenshot securely.');
    }
    return $filename;
}

/**
 * Compute Hamming distance between two 16-char hex 64-bit perceptual dHashes.
 */
function dhash_hamming_distance(?string $hex1, ?string $hex2): int
{
    if (!$hex1 || !$hex2 || strlen($hex1) !== 16 || strlen($hex2) !== 16) {
        return 64;
    }
    $dist = 0;
    for ($i = 0; $i < 16; $i++) {
        $xor = hexdec($hex1[$i]) ^ hexdec($hex2[$i]);
        while ($xor > 0) {
            $dist += ($xor & 1);
            $xor >>= 1;
        }
    }
    return $dist;
}

/**
 * Compare entered UTR and order amount against OCR-extracted screenshot text.
 */
function compare_ocr_with_submission(string $ocrText, string $utr, float $orderAmount): array
{
    $cleanOcr = strtoupper($ocrText);
    $compactOcr = preg_replace('/[^A-Z0-9]/', '', $cleanOcr);
    $compactUtr = preg_replace('/[^A-Z0-9]/', '', strtoupper($utr));

    $utrMatched = ($compactUtr !== '' && strpos($compactOcr, $compactUtr) !== false);

    // Match order amount in OCR text (handles commas like 1,299 or decimals like 399.00)
    $amountInt = (string)(int)round($orderAmount);
    $amountDec = number_format($orderAmount, 2, '.', '');
    $amountNoCommasOcr = str_replace(',', '', $cleanOcr);

    $amountMatched = false;
    if ($orderAmount > 0) {
        $patterns = [
            '/(?:RS\.?|INR|₹|\b)' . preg_quote($amountDec, '/') . '(?:\b|$)/i',
            '/(?:RS\.?|INR|₹|\b)' . preg_quote($amountInt, '/') . '(?:\.00)?(?:\b|$)/i',
        ];
        foreach ($patterns as $pat) {
            if (preg_match($pat, $amountNoCommasOcr)) {
                $amountMatched = true;
                break;
            }
        }
    }

    $reasons = [];
    if (trim($ocrText) === '') {
        $reasons[] = 'OCR could not extract readable text from the screenshot';
    } else {
        if (!$utrMatched) {
            $reasons[] = 'Entered UTR (' . $utr . ') was not found in OCR screenshot text';
        }
        if (!$amountMatched) {
            $reasons[] = 'Order amount (' . format_price($orderAmount) . ') was not detected in OCR screenshot text';
        }
    }

    return [
        'utr_matched'    => $utrMatched,
        'amount_matched' => $amountMatched,
        'reasons'        => $reasons,
    ];
}

/**
 * Record immutable payment verification audit log entry.
 */
function log_payment_audit(
    PDO $pdo,
    ?int $paymentId,
    ?int $orderId,
    ?int $actorUserId,
    string $actorRole,
    string $action,
    string $details
): void {
    $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
    $stmt = $pdo->prepare("
        INSERT INTO payment_audit_logs (payment_id, order_id, actor_user_id, actor_role, action, details, ip_address)
        VALUES (?, ?, ?, ?, ?, ?, ?)
    ");
    $stmt->execute([$paymentId, $orderId, $actorUserId, $actorRole, $action, $details, $ip]);
}
