<?php
/**
 * Author Subscription Management, Expiry Enforcement & Direct QR Helpers
 */

/**
 * Mark any active subscriptions past their expiry_date as expired.
 */
function sync_expired_subscriptions(PDO $pdo): void
{
    static $synced = false;
    if ($synced) {
        return;
    }
    $synced = true;

    try {
        // Fast read-only check before issuing an InnoDB UPDATE under concurrent load
        $hasExpired = $pdo->query("
            SELECT 1 FROM author_subscriptions
            WHERE status = 'active' AND expiry_date IS NOT NULL AND expiry_date <= NOW()
            LIMIT 1
        ")->fetchColumn();
        if (!$hasExpired) {
            return;
        }
        $pdo->exec("
            UPDATE author_subscriptions
            SET status = 'expired'
            WHERE status = 'active' AND expiry_date IS NOT NULL AND expiry_date <= NOW()
        ");
    } catch (Throwable $e) {
        // Ignore if table not ready
    }
}

/**
 * Return the author's currently active subscription (or null).
 */
function get_active_subscription(PDO $pdo, int $authorId): ?array
{
    sync_expired_subscriptions($pdo);

    $stmt = $pdo->prepare("
        SELECT s.*, p.name AS plan_name, p.price AS plan_price, p.duration_days
        FROM author_subscriptions s
        INNER JOIN subscription_plans p ON p.id = s.plan_id
        WHERE s.author_id = ? AND s.status = 'active' AND s.expiry_date > NOW()
        ORDER BY s.expiry_date DESC
        LIMIT 1
    ");
    $stmt->execute([$authorId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/**
 * Return any pending subscription payment request for the author.
 */
function get_pending_subscription(PDO $pdo, int $authorId): ?array
{
    $stmt = $pdo->prepare("
        SELECT s.*, p.name AS plan_name, p.price AS plan_price, p.duration_days,
               sp.utr_number, sp.amount AS paid_amount, sp.payment_date
        FROM author_subscriptions s
        INNER JOIN subscription_plans p ON p.id = s.plan_id
        LEFT JOIN subscription_payments sp ON sp.subscription_id = s.id
        WHERE s.author_id = ? AND s.status = 'pending'
        ORDER BY s.created_at DESC
        LIMIT 1
    ");
    $stmt->execute([$authorId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/**
 * Return the author's most relevant subscription (active first, otherwise latest).
 */
function get_latest_subscription(PDO $pdo, int $authorId): ?array
{
    $active = get_active_subscription($pdo, $authorId);
    if ($active) {
        return $active;
    }

    $stmt = $pdo->prepare("
        SELECT s.*, p.name AS plan_name, p.price AS plan_price, p.duration_days,
               sp.rejection_reason
        FROM author_subscriptions s
        INNER JOIN subscription_plans p ON p.id = s.plan_id
        LEFT JOIN subscription_payments sp ON sp.subscription_id = s.id
        WHERE s.author_id = ?
        ORDER BY s.created_at DESC, s.id DESC
        LIMIT 1
    ");
    $stmt->execute([$authorId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function get_subscription_remaining_days(?string $expiryDate): int
{
    if (!$expiryDate) {
        return 0;
    }
    $diff = strtotime($expiryDate) - time();
    if ($diff <= 0) {
        return 0;
    }
    return (int)ceil($diff / 86400);
}

/**
 * Enforce active author subscription on restricted author pages (upload/edit/publish books).
 */
function require_active_subscription(PDO $pdo, int $authorId): array
{
    $active = get_active_subscription($pdo, $authorId);
    if (!$active) {
        $latest = get_latest_subscription($pdo, $authorId);
        if ($latest && $latest['status'] === 'pending') {
            set_flash('warning', 'Your subscription payment is currently pending Admin verification. You can publish or edit books once approved.');
        } elseif ($latest && $latest['status'] === 'expired') {
            set_flash('danger', 'Your author subscription has expired. Please renew a subscription plan to upload, edit, or publish books.');
        } elseif ($latest && $latest['status'] === 'suspended') {
            set_flash('danger', 'Your author subscription is suspended. Please contact BookNest Admin.');
        } else {
            set_flash('warning', 'An active author subscription is required to upload, edit, or publish books. Select a plan below.');
        }
        redirect(url('author/subscription.php'));
    }
    return $active;
}

function save_subscription_proof_file(string $tmpPath, string $ext): string
{
    if (!is_dir(UPLOAD_SUBSCRIPTION_PROOFS_PATH)) {
        mkdir(UPLOAD_SUBSCRIPTION_PROOFS_PATH, 0755, true);
    }
    $filename = 'sub_proof_' . date('Ymd_His') . '_' . bin2hex(random_bytes(6)) . '.' . $ext;
    $dest = UPLOAD_SUBSCRIPTION_PROOFS_PATH . '/' . $filename;
    if (!move_uploaded_file($tmpPath, $dest)) {
        throw new RuntimeException('Could not save subscription payment screenshot securely.');
    }
    return $filename;
}

function upload_author_qr_image(array $file): array
{
    if (!isset($file['error']) || $file['error'] === UPLOAD_ERR_NO_FILE) {
        return ['ok' => false, 'filename' => null, 'error' => 'No QR code image selected.'];
    }
    if ($file['error'] !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'filename' => null, 'error' => 'QR code upload failed (code ' . $file['error'] . ').'];
    }
    if ($file['size'] <= 0 || $file['size'] > MAX_COVER_SIZE) {
        return ['ok' => false, 'filename' => null, 'error' => 'QR code image must be under 5 MB.'];
    }

    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
        return ['ok' => false, 'filename' => null, 'error' => 'QR code image must be JPG, PNG, or WEBP format.'];
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($file['tmp_name']);
    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
        return ['ok' => false, 'filename' => null, 'error' => 'Uploaded QR file is not a valid image.'];
    }

    $imgInfo = @getimagesize($file['tmp_name']);
    if (!$imgInfo || empty($imgInfo[0]) || empty($imgInfo[1])) {
        return ['ok' => false, 'filename' => null, 'error' => 'Uploaded QR code image is corrupted.'];
    }

    if (!is_dir(UPLOAD_AUTHOR_QRS_PATH)) {
        mkdir(UPLOAD_AUTHOR_QRS_PATH, 0755, true);
    }

    $filename = 'qr_' . bin2hex(random_bytes(8)) . '.' . $ext;
    $dest = UPLOAD_AUTHOR_QRS_PATH . '/' . $filename;
    if (!move_uploaded_file($file['tmp_name'], $dest)) {
        return ['ok' => false, 'filename' => null, 'error' => 'Could not save uploaded QR code image.'];
    }

    return ['ok' => true, 'filename' => $filename, 'error' => null];
}

function author_qr_url(?string $filename): ?string
{
    if ($filename && is_file(UPLOAD_AUTHOR_QRS_PATH . '/' . basename($filename))) {
        return url('uploads/author_qrs/' . rawurlencode(basename($filename)));
    }
    return null;
}
