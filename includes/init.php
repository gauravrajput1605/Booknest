<?php
/**
 * Core Bootstrap & Security Initialization
 * Configures secure sessions, CSRF tokens, flash messages, and role-based access helpers.
 */

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/payment_verification.php';
require_once __DIR__ . '/payment_service.php';
require_once __DIR__ . '/cashfree_sandbox_service.php';
require_once __DIR__ . '/cashfree_production_service.php';
require_once __DIR__ . '/subscription_helpers.php';
require_once __DIR__ . '/shipping_helpers.php';

if (session_status() === PHP_SESSION_NONE) {
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443)
        || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string)$_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https');

    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');

    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'domain'   => '',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    session_start();
}

// Prevent browsers (Chrome bfcache) from displaying stale cart counts or logged-in pages on Back navigation
if (PHP_SAPI !== 'cli' && !headers_sent() && !empty($_SESSION['user_id'])) {
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
}

// One-time initialization of seeded demo user passwords using PHP's native password_hash().
initialize_demo_passwords();

/**
 * Replace any 'NEEDS_PASSWORD_INIT' seed markers with real bcrypt hashes.
 */
function initialize_demo_passwords(): void
{
    static $checked = false;
    if ($checked || !empty($_SESSION['bn_pw_done'])) {
        return;
    }
    $checked = true;

    $flagFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bn_demo_pw_done.flag';
    if (is_file($flagFile)) {
        $_SESSION['bn_pw_done'] = 1;
        return;
    }

    try {
        $pdo = get_db();
        $stmt = $pdo->query("SELECT id, email FROM users WHERE password_hash = 'NEEDS_PASSWORD_INIT'");
        $rows = $stmt->fetchAll();
        if (!$rows) {
            @file_put_contents($flagFile, '1', LOCK_EX);
            $_SESSION['bn_pw_done'] = 1;
            return;
        }

        $demoPasswords = [
            'admin@booknest.local' => 'Admin@123',
            'aarav@booknest.local'  => 'Author@123',
            'meera@booknest.local'  => 'Author@123',
            'vikram@booknest.local' => 'Author@123',
            'priya@booknest.local'  => 'Customer@123',
        ];

        $update = $pdo->prepare("UPDATE users SET password_hash = ? WHERE id = ?");
        foreach ($rows as $row) {
            $plain = $demoPasswords[$row['email']] ?? 'BookNest@123';
            $hash = password_hash($plain, PASSWORD_DEFAULT);
            $update->execute([$hash, $row['id']]);
        }
    } catch (Throwable $e) {
        // Ignore silently if tables are not imported yet.
    }
}

/* --------------------------------------------------------------------------
 * CSRF Protection Helpers
 * -------------------------------------------------------------------------- */

function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/**
 * Release PHP's exclusive session file lock once session writes are finished,
 * preventing concurrent tabs/AJAX/downloads from queuing behind one another.
 */
function release_session_lock(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">';
}

function verify_csrf(): void
{
    $token = $_POST['csrf_token'] ?? '';
    if (!is_string($token) || empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $token)) {
        http_response_code(403);
        set_flash('danger', 'Security check failed (invalid or expired form token). Please try again.');
        $referer = $_SERVER['HTTP_REFERER'] ?? url('index.php');
        header('Location: ' . $referer);
        exit;
    }
}

/* --------------------------------------------------------------------------
 * Flash Messaging Helpers
 * -------------------------------------------------------------------------- */

function set_flash(string $type, string $message): void
{
    $_SESSION['flash_messages'][] = [
        'type'    => $type,
        'message' => $message,
    ];
}

function get_flashes(): array
{
    $messages = $_SESSION['flash_messages'] ?? [];
    unset($_SESSION['flash_messages']);
    return $messages;
}

function render_flashes(): string
{
    $flashes = get_flashes();
    if (!$flashes) {
        return '';
    }

    $allowed = ['success', 'danger', 'warning', 'info', 'primary', 'secondary'];
    $html = '';
    foreach ($flashes as $flash) {
        $type = in_array($flash['type'], $allowed, true) ? $flash['type'] : 'info';
        $html .= '<div class="alert alert-' . e($type) . ' alert-dismissible fade show" role="alert">';
        $html .= e($flash['message']);
        $html .= '<button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>';
        $html .= '</div>';
    }
    return $html;
}

/* --------------------------------------------------------------------------
 * Authentication & Role-Based Access Control
 * -------------------------------------------------------------------------- */

function is_logged_in(): bool
{
    return !empty($_SESSION['user_id']) && !empty($_SESSION['user_role']);
}

function current_user_id(): int
{
    return (int)($_SESSION['user_id'] ?? 0);
}

function current_role(): string
{
    return (string)($_SESSION['user_role'] ?? '');
}

function current_user(): ?array
{
    static $cachedUser = null;
    if (!is_logged_in()) {
        return null;
    }
    if ($cachedUser !== null && (int)$cachedUser['id'] === current_user_id()) {
        return $cachedUser;
    }

    $pdo = get_db();
    $stmt = $pdo->prepare("SELECT id, name, email, role, phone, address, city, state, pincode, status, created_at FROM users WHERE id = ? LIMIT 1");
    $stmt->execute([current_user_id()]);
    $user = $stmt->fetch();

    if (!$user || $user['status'] !== 'active') {
        $_SESSION = [];
        session_destroy();
        return null;
    }

    $cachedUser = $user;
    return $cachedUser;
}

function login_user_session(array $user): void
{
    session_regenerate_id(true);
    $_SESSION['user_id'] = (int)$user['id'];
    $_SESSION['user_name'] = $user['name'];
    $_SESSION['user_email'] = $user['email'];
    $_SESSION['user_role'] = $user['role'];
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function require_login(string $redirectBack = ''): array
{
    $user = current_user();
    if (!$user) {
        set_flash('warning', 'Please log in to continue.');
        $loginUrl = url('login.php');
        if ($redirectBack !== '') {
            $loginUrl .= '?redirect=' . urlencode($redirectBack);
        }
        redirect($loginUrl);
    }
    return $user;
}

/**
 * Require the logged-in user to have one of the specified roles.
 * Protects admin, author, and customer pages from unauthorized access.
 */
function require_role($allowedRoles): array
{
    $user = require_login($_SERVER['REQUEST_URI'] ?? '');
    $roles = is_array($allowedRoles) ? $allowedRoles : [$allowedRoles];

    if (!in_array($user['role'], $roles, true)) {
        http_response_code(403);
        set_flash('danger', 'Access denied. You do not have permission to view that page.');
        redirect(dashboard_url_for_role($user['role']));
    }

    return $user;
}

function dashboard_url_for_role(string $role): string
{
    switch ($role) {
        case 'admin':
            return url('admin/dashboard.php');
        case 'author':
            return url('author/dashboard.php');
        default:
            return url('customer/dashboard.php');
    }
}
