<?php
/**
 * BookNest Application Configuration
 * Database settings, base URL detection, upload paths, and payment mode.
 */

// Load project .env file if present (gitignored) without overwriting system env vars
$envFilePath = dirname(__DIR__) . '/.env';
if (is_file($envFilePath) && is_readable($envFilePath)) {
    $envLines = file($envFilePath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($envLines !== false) {
        foreach ($envLines as $envLine) {
            $trimmed = trim($envLine);
            if ($trimmed === '' || $trimmed[0] === '#' || strpos($trimmed, '=') === false) {
                continue;
            }
            [$k, $v] = explode('=', $trimmed, 2);
            $k = trim($k);
            $v = trim($v, " \t\n\r\0\x0B\"'");
            if ($k !== '' && getenv($k) === false) {
                putenv($k . '=' . $v);
                $_ENV[$k] = $v;
                $_SERVER[$k] = $v;
            }
        }
    }
}

/**
 * Resolve an environment variable across getenv(), $_ENV, and $_SERVER.
 */
function booknest_env(string $key, ?string $default = null): ?string
{
    $val = getenv($key);
    if ($val !== false && $val !== '') {
        return (string)$val;
    }
    if (isset($_ENV[$key]) && $_ENV[$key] !== '') {
        return (string)$_ENV[$key];
    }
    if (isset($_SERVER[$key]) && $_SERVER[$key] !== '') {
        return (string)$_SERVER[$key];
    }
    return $default;
}

// Parse connection URL (MYSQL_URL / DATABASE_URL / DB_URL) if provided by PaaS
$parsedDbUrl = [];
$dbUrlRaw = booknest_env('MYSQL_URL') ?: (booknest_env('DATABASE_URL') ?: booknest_env('DB_URL'));
if ($dbUrlRaw && strpos($dbUrlRaw, 'mysql://') === 0) {
    $parts = parse_url($dbUrlRaw);
    if (is_array($parts)) {
        $parsedDbUrl = [
            'host' => $parts['host'] ?? null,
            'port' => isset($parts['port']) ? (string)$parts['port'] : null,
            'name' => isset($parts['path']) ? ltrim($parts['path'], '/') : null,
            'user' => isset($parts['user']) ? urldecode($parts['user']) : null,
            'pass' => isset($parts['pass']) ? urldecode($parts['pass']) : null,
        ];
    }
}

// Optional local/production override (gitignored)
if (file_exists(__DIR__ . '/config.local.php')) {
    require_once __DIR__ . '/config.local.php';
}

define('APP_NAME', 'BookNest');
define('APP_TAGLINE', 'Book Publication & Selling Platform');

// MySQL Database Credentials (supports ENV vars, URLs, config.local.php, or XAMPP defaults)
if (!defined('DB_HOST')) {
    define('DB_HOST', booknest_env('DB_HOST') ?: (booknest_env('MYSQLHOST') ?: ($parsedDbUrl['host'] ?? '127.0.0.1')));
}
if (!defined('DB_PORT')) {
    define('DB_PORT', booknest_env('DB_PORT') ?: (booknest_env('MYSQLPORT') ?: ($parsedDbUrl['port'] ?? '3306')));
}
if (!defined('DB_NAME')) {
    define('DB_NAME', booknest_env('DB_NAME') ?: (booknest_env('MYSQLDATABASE') ?: ($parsedDbUrl['name'] ?? 'booknest_db')));
}
if (!defined('DB_USER')) {
    define('DB_USER', booknest_env('DB_USER') ?: (booknest_env('MYSQLUSER') ?: ($parsedDbUrl['user'] ?? 'root')));
}
if (!defined('DB_PASS')) {
    $envPass = getenv('DB_PASS');
    if ($envPass === false && isset($_ENV['DB_PASS'])) {
        $envPass = (string)$_ENV['DB_PASS'];
    }
    if ($envPass === false) {
        $envPass = booknest_env('MYSQLPASSWORD');
    }
    if ($envPass === null || $envPass === false) {
        $envPass = $parsedDbUrl['pass'] ?? '';
    }
    define('DB_PASS', (string)$envPass);
}
if (!defined('DB_CHARSET')) define('DB_CHARSET', 'utf8mb4');

// Filesystem Paths
define('ROOT_PATH', str_replace('\\', '/', dirname(__DIR__)));
define('UPLOAD_COVERS_PATH', ROOT_PATH . '/uploads/covers');
define('UPLOAD_EBOOKS_PATH', ROOT_PATH . '/uploads/ebooks');
define('UPLOAD_SCREENSHOTS_PATH', ROOT_PATH . '/uploads/payment_screenshots');
define('UPLOAD_SUBSCRIPTION_PROOFS_PATH', ROOT_PATH . '/uploads/subscription_proofs');
define('UPLOAD_AUTHOR_QRS_PATH', ROOT_PATH . '/uploads/author_qrs');
define('UPLOAD_SHIPPING_RECEIPTS_PATH', ROOT_PATH . '/uploads/shipping_receipts');

// Official Blue Dart Courier Tracking URL (No invented API / no scraping)
define('BLUE_DART_TRACKING_URL', 'https://www.bluedart.com/tracking');

// BookNest Subscription Payment Account (separate from author book-sale accounts)
if (!defined('BOOKNEST_SUBSCRIPTION_UPI_ID')) {
    define('BOOKNEST_SUBSCRIPTION_UPI_ID', getenv('BOOKNEST_SUBSCRIPTION_UPI_ID') ?: 'booknest.subscriptions@upi');
}
if (!defined('BOOKNEST_SUBSCRIPTION_ACCOUNT_NAME')) {
    define('BOOKNEST_SUBSCRIPTION_ACCOUNT_NAME', getenv('BOOKNEST_SUBSCRIPTION_ACCOUNT_NAME') ?: 'BookNest Publications');
}

// Upload Limits
define('MAX_COVER_SIZE', 5 * 1024 * 1024);       // 5 MB
define('MAX_SCREENSHOT_SIZE', 5 * 1024 * 1024);  // 5 MB
define('MAX_EBOOK_SIZE', 25 * 1024 * 1024);      // 25 MB

// Payment Mode Configuration
// Set PAYMENT_MODE to 'demo' for local testing, or 'razorpay' once API keys are configured.
define('PAYMENT_MODE', 'demo');
define('CURRENCY_CODE', 'INR');
define('CURRENCY_SYMBOL', '₹');

// Automatic Base URL Detection (works in htdocs/booknest or virtual host root)
if (!defined('BASE_URL')) {
    $docRoot = isset($_SERVER['DOCUMENT_ROOT']) ? str_replace('\\', '/', realpath($_SERVER['DOCUMENT_ROOT'])) : '';
    $appRoot = str_replace('\\', '/', realpath(ROOT_PATH));
    if ($docRoot && $appRoot && stripos($appRoot, $docRoot) === 0) {
        $base = substr($appRoot, strlen($docRoot));
        $base = '/' . trim($base, '/');
        define('BASE_URL', $base === '/' ? '' : $base);
    } else {
        $scriptDir = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/'));
        $scriptDir = preg_replace('#/(customer|author|admin)$#', '', $scriptDir);
        $scriptDir = rtrim($scriptDir, '/');
        define('BASE_URL', $scriptDir);
    }
}
