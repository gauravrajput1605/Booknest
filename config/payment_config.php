<?php
/**
 * Payment Gateway Configuration & Adapter
 *
 * Currently operates in clearly labelled DEMO PAYMENT MODE for academic/local testing.
 * Structured so Razorpay (or another gateway) can be plugged in cleanly later by
 * setting PAYMENT_MODE = 'razorpay' and configuring RAZORPAY_KEY_ID / RAZORPAY_KEY_SECRET.
 */

define('RAZORPAY_KEY_ID', 'rzp_test_REPLACE_WITH_YOUR_KEY');
define('RAZORPAY_KEY_SECRET', 'REPLACE_WITH_YOUR_SECRET');

/**
 * Create a payment gateway order reference before payment capture.
 */
function gateway_create_order(string $orderNumber, float $amountInInr): array
{
    if (PAYMENT_MODE === 'razorpay') {
        // Integration point: Call Razorpay Orders API (https://api.razorpay.com/v1/orders)
        // with amount in paise (int)($amountInInr * 100) and currency = 'INR'.
        throw new RuntimeException('Razorpay live/test API keys are not configured yet. Switch PAYMENT_MODE to demo.');
    }

    return [
        'gateway'          => 'demo_mode',
        'gateway_order_id' => 'demo_ord_' . strtoupper(bin2hex(random_bytes(5))),
        'amount'           => $amountInInr,
        'currency'         => CURRENCY_CODE,
        'receipt'          => $orderNumber,
    ];
}

/**
 * Simulate or verify a payment completion.
 * In demo mode, generates a clearly labelled simulated transaction ID.
 */
function gateway_capture_payment(array $gatewayOrder, string $paymentMethod, string $demoOutcome = 'success'): array
{
    if (PAYMENT_MODE === 'razorpay') {
        // Integration point: Verify razorpay_signature using hash_hmac('sha256', ...)
        throw new RuntimeException('Razorpay signature verification is not enabled in local mode.');
    }

    $allowedMethods = ['demo_upi', 'demo_card', 'demo_netbanking'];
    if (!in_array($paymentMethod, $allowedMethods, true)) {
        $paymentMethod = 'demo_upi';
    }

    if ($demoOutcome === 'fail') {
        return [
            'status'           => 'failed',
            'gateway'          => 'demo_mode',
            'gateway_order_id' => $gatewayOrder['gateway_order_id'],
            'transaction_id'   => 'DEMO_FAIL_' . strtoupper(bin2hex(random_bytes(4))),
            'payment_method'   => $paymentMethod,
            'gateway_response' => json_encode([
                'mode'    => 'demo',
                'status'  => 'failed',
                'message' => 'Simulated payment failure triggered in Demo Payment Mode.',
            ]),
        ];
    }

    return [
        'status'           => 'success',
        'gateway'          => 'demo_mode',
        'gateway_order_id' => $gatewayOrder['gateway_order_id'],
        'transaction_id'   => 'DEMO_TXN_' . strtoupper(bin2hex(random_bytes(5))),
        'payment_method'   => $paymentMethod,
        'gateway_response' => json_encode([
            'mode'    => 'demo',
            'status'  => 'success',
            'message' => 'Simulated demo payment (no real money charged).',
        ]),
    ];
}
