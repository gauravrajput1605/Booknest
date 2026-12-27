<?php
/**
 * Cashfree Sandbox & Production Configuration (Strictly Isolated)
 *
 * Reads credentials exclusively from environment variables / .env on the backend.
 * Secret Keys are NEVER exposed in HTML, JavaScript, or frontend responses.
 */

require_once __DIR__ . '/config.php';

// Active Cashfree Environment: Sandbox Only by default
if (!defined('CASHFREE_ENV')) {
    $envVal = strtolower(trim((string)booknest_env('CASHFREE_ENV', 'sandbox')));
    define('CASHFREE_ENV', $envVal === 'production' ? 'production' : 'sandbox');
}

// Sandbox Credentials & Base URL
if (!defined('CASHFREE_APP_ID')) {
    define('CASHFREE_APP_ID', trim((string)booknest_env('CASHFREE_APP_ID', '')));
}
if (!defined('CASHFREE_SECRET_KEY')) {
    define('CASHFREE_SECRET_KEY', trim((string)booknest_env('CASHFREE_SECRET_KEY', '')));
}
if (!defined('CASHFREE_API_VERSION')) {
    define('CASHFREE_API_VERSION', trim((string)booknest_env('CASHFREE_API_VERSION', '2025-01-01')));
}
define('CASHFREE_SANDBOX_API_BASE', 'https://sandbox.cashfree.com/pg');
define('CASHFREE_MAX_VENDORS_PER_ORDER', 5); // Official Cashfree Easy Split limit per order

if (!defined('CASHFREE_DELIVERY_CHARGE')) {
    $delFee = (float)booknest_env('CASHFREE_DELIVERY_CHARGE', '0');
    define('CASHFREE_DELIVERY_CHARGE', max(0.0, round($delFee, 2)));
}

// Production Guardrail (Isolated & Disabled by Default)
if (!defined('CASHFREE_PROD_ENABLED')) {
    $prodFlag = strtolower(trim((string)booknest_env('CASHFREE_PROD_ENABLED', 'false')));
    define('CASHFREE_PROD_ENABLED', $prodFlag === 'true');
}
if (!defined('CASHFREE_PROD_APP_ID')) {
    define('CASHFREE_PROD_APP_ID', trim((string)booknest_env('CASHFREE_PROD_APP_ID', '')));
}
if (!defined('CASHFREE_PROD_SECRET_KEY')) {
    define('CASHFREE_PROD_SECRET_KEY', trim((string)booknest_env('CASHFREE_PROD_SECRET_KEY', '')));
}
define('CASHFREE_PRODUCTION_API_BASE', 'https://api.cashfree.com/pg');

/**
 * Helper to verify Sandbox credentials exist without leaking secret key.
 */
function cashfree_sandbox_is_configured(): bool
{
    return CASHFREE_ENV === 'sandbox' && CASHFREE_APP_ID !== '' && CASHFREE_SECRET_KEY !== '';
}
