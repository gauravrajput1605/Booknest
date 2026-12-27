<?php
/**
 * Payment Gateway Configuration & Environment Isolation
 *
 * Strictly isolates:
 *   1) Demo Mode (BOOKNEST_PAYMENT_MODE = 'demo') - No real money, no Cashfree API calls.
 *   2) Cashfree Sandbox ('cashfree_sandbox') - Sandbox test credentials only.
 *   3) Cashfree Production ('cashfree_production') - Live credentials only (never mixed with demo).
 */

if (!defined('BOOKNEST_PAYMENT_MODE')) {
    define('BOOKNEST_PAYMENT_MODE', 'demo'); // 'demo' | 'cashfree_sandbox' | 'cashfree_production'
}

// Cashfree Sandbox Configuration (Only used when BOOKNEST_PAYMENT_MODE === 'cashfree_sandbox')
if (!defined('CASHFREE_SANDBOX_APP_ID')) {
    define('CASHFREE_SANDBOX_APP_ID', getenv('CASHFREE_SANDBOX_APP_ID') ?: '');
}
if (!defined('CASHFREE_SANDBOX_SECRET_KEY')) {
    define('CASHFREE_SANDBOX_SECRET_KEY', getenv('CASHFREE_SANDBOX_SECRET_KEY') ?: '');
}
define('CASHFREE_SANDBOX_BASE_URL', 'https://sandbox.cashfree.com/pg');

// Cashfree Production Configuration (Only used when BOOKNEST_PAYMENT_MODE === 'cashfree_production')
if (!defined('CASHFREE_PROD_APP_ID')) {
    define('CASHFREE_PROD_APP_ID', getenv('CASHFREE_PROD_APP_ID') ?: '');
}
if (!defined('CASHFREE_PROD_SECRET_KEY')) {
    define('CASHFREE_PROD_SECRET_KEY', getenv('CASHFREE_PROD_SECRET_KEY') ?: '');
}
define('CASHFREE_PROD_BASE_URL', 'https://api.cashfree.com/pg');

/**
 * Legacy helper wrapper preserved for backwards compatibility.
 */
function gateway_create_order(string $orderNumber, float $amountInInr): array
{
    if (BOOKNEST_PAYMENT_MODE === 'cashfree_production') {
        return cashfree_production_create_order($orderNumber, $amountInInr, []);
    }
    if (BOOKNEST_PAYMENT_MODE === 'cashfree_sandbox') {
        return cashfree_sandbox_create_order($orderNumber, $amountInInr, []);
    }

    return [
        'gateway'          => 'demo_mode',
        'gateway_order_id' => 'DEMO_ORD_' . strtoupper(bin2hex(random_bytes(5))),
        'amount'           => $amountInInr,
        'currency'         => CURRENCY_CODE,
        'receipt'          => $orderNumber,
    ];
}
