<?php
/**
 * Shared Utility Functions
 */

function e(?string $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function url(string $path = ''): string
{
    $clean = ltrim($path, '/');
    return BASE_URL . ($clean !== '' ? '/' . $clean : '/');
}

function redirect(string $targetUrl): void
{
    header('Location: ' . $targetUrl);
    exit;
}

function format_price($amount): string
{
    $num = (float)$amount;
    if (floor($num) == $num) {
        return CURRENCY_SYMBOL . number_format($num, 0);
    }
    return CURRENCY_SYMBOL . number_format($num, 2);
}

function cover_url(?string $filename): string
{
    if ($filename && is_file(UPLOAD_COVERS_PATH . '/' . basename($filename))) {
        return url('uploads/covers/' . rawurlencode(basename($filename)));
    }
    return url('assets/img/default-cover.png');
}

function make_slug(string $text, PDO $pdo = null, string $table = 'books', int $ignoreId = 0): string
{
    $slug = strtolower(trim($text));
    $slug = preg_replace('/[^a-z0-9]+/', '-', $slug);
    $slug = trim((string)$slug, '-');
    if ($slug === '') {
        $slug = 'item';
    }

    if ($pdo === null) {
        return $slug;
    }

    $allowedTables = ['books', 'categories', 'subscription_plans'];
    if (!in_array($table, $allowedTables, true)) {
        return $slug;
    }

    $baseSlug = $slug;
    $counter = 1;
    while (true) {
        $sql = "SELECT id FROM {$table} WHERE slug = ?";
        $params = [$slug];
        if ($ignoreId > 0) {
            $sql .= " AND id != ?";
            $params[] = $ignoreId;
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        if (!$stmt->fetch()) {
            return $slug;
        }
        $counter++;
        $slug = $baseSlug . '-' . $counter;
    }
}

/**
 * Validate and store an uploaded book cover image.
 * Returns ['ok' => bool, 'filename' => ?string, 'error' => ?string]
 */
function upload_cover_image(array $file): array
{
    if (!isset($file['error']) || $file['error'] === UPLOAD_ERR_NO_FILE) {
        return ['ok' => false, 'filename' => null, 'error' => 'No cover image selected.'];
    }
    if ($file['error'] !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'filename' => null, 'error' => 'Cover image upload failed (code ' . $file['error'] . ').'];
    }
    if ($file['size'] > MAX_COVER_SIZE) {
        return ['ok' => false, 'filename' => null, 'error' => 'Cover image must be smaller than 5 MB.'];
    }

    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    $allowedExts = ['jpg', 'jpeg', 'png', 'webp'];
    if (!in_array($ext, $allowedExts, true)) {
        return ['ok' => false, 'filename' => null, 'error' => 'Cover image must be JPG, PNG, or WEBP format.'];
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($file['tmp_name']);
    $allowedMimes = ['image/jpeg', 'image/png', 'image/webp'];
    if (!in_array($mime, $allowedMimes, true)) {
        return ['ok' => false, 'filename' => null, 'error' => 'Uploaded file is not a valid image.'];
    }

    if (!is_dir(UPLOAD_COVERS_PATH)) {
        mkdir(UPLOAD_COVERS_PATH, 0755, true);
    }

    $newName = 'cover_' . bin2hex(random_bytes(8)) . '.' . $ext;
    $dest = UPLOAD_COVERS_PATH . '/' . $newName;
    if (!move_uploaded_file($file['tmp_name'], $dest)) {
        return ['ok' => false, 'filename' => null, 'error' => 'Could not save uploaded cover image.'];
    }

    return ['ok' => true, 'filename' => $newName, 'error' => null];
}

/**
 * Validate and store an uploaded eBook PDF file.
 * Returns ['ok' => bool, 'filename' => ?string, 'error' => ?string]
 */
function upload_ebook_pdf(array $file): array
{
    if (!isset($file['error']) || $file['error'] === UPLOAD_ERR_NO_FILE) {
        return ['ok' => false, 'filename' => null, 'error' => 'No eBook PDF file selected.'];
    }
    if ($file['error'] !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'filename' => null, 'error' => 'eBook PDF upload failed (code ' . $file['error'] . ').'];
    }
    if ($file['size'] > MAX_EBOOK_SIZE) {
        return ['ok' => false, 'filename' => null, 'error' => 'eBook PDF must be smaller than 25 MB.'];
    }

    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if ($ext !== 'pdf') {
        return ['ok' => false, 'filename' => null, 'error' => 'eBook file must be a PDF document (.pdf).'];
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($file['tmp_name']);
    if ($mime !== 'application/pdf') {
        return ['ok' => false, 'filename' => null, 'error' => 'Uploaded file is not a valid PDF document.'];
    }

    // Verify PDF magic header (%PDF-)
    $handle = fopen($file['tmp_name'], 'rb');
    $header = $handle ? fread($handle, 5) : '';
    if ($handle) {
        fclose($handle);
    }
    if ($header !== '%PDF-') {
        return ['ok' => false, 'filename' => null, 'error' => 'Invalid PDF header detected.'];
    }

    if (!is_dir(UPLOAD_EBOOKS_PATH)) {
        mkdir(UPLOAD_EBOOKS_PATH, 0755, true);
    }

    $newName = 'ebook_' . bin2hex(random_bytes(8)) . '.pdf';
    $dest = UPLOAD_EBOOKS_PATH . '/' . $newName;
    if (!move_uploaded_file($file['tmp_name'], $dest)) {
        return ['ok' => false, 'filename' => null, 'error' => 'Could not save uploaded eBook PDF.'];
    }

    return ['ok' => true, 'filename' => $newName, 'error' => null];
}

function get_cart_count(PDO $pdo, int $userId): int
{
    if ($userId <= 0) {
        return 0;
    }
    $stmt = $pdo->prepare("SELECT COALESCE(SUM(quantity), 0) FROM cart WHERE user_id = ?");
    $stmt->execute([$userId]);
    return (int)$stmt->fetchColumn();
}

function get_author_by_user(PDO $pdo, int $userId): ?array
{
    $stmt = $pdo->prepare("SELECT * FROM authors WHERE user_id = ? LIMIT 1");
    $stmt->execute([$userId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function status_badge_class(string $status): string
{
    $map = [
        'approved'        => 'success',
        'verified'        => 'success',
        'unlocked'        => 'success',
        'paid'            => 'success',
        'success'         => 'success',
        'delivered'       => 'success',
        'completed'       => 'success',
        'active'          => 'success',
        'visible'         => 'success',
        'auto_unlocked'   => 'info',
        'cod_pending'     => 'info',
        'proof_submitted' => 'info',
        'submitted'       => 'info',
        'pending'         => 'warning',
        'pending_author'  => 'warning',
        'flagged'         => 'danger',
        'revoked'         => 'danger',
        'placed'          => 'info',
        'processing'      => 'primary',
        'shipped'         => 'info',
        'rejected'        => 'danger',
        'expired'         => 'danger',
        'suspended'       => 'dark',
        'failed'          => 'danger',
        'cancelled'       => 'danger',
        'blocked'         => 'danger',
        'locked'          => 'secondary',
        'not_required'    => 'secondary',
        'hidden'          => 'secondary',
        'archived'        => 'secondary',
        'refunded'        => 'secondary',
    ];
    return $map[strtolower($status)] ?? 'secondary';
}

function status_label(string $status): string
{
    return ucwords(str_replace('_', ' ', $status));
}

function format_badge_label(string $format): string
{
    return $format === 'ebook' ? 'eBook (PDF)' : 'Physical Book';
}
