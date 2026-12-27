<?php
/**
 * Cashfree Payment Gateway & Easy Split — PRODUCTION Service (Isolated & Disabled)
 *
 * Completely separated from Sandbox credentials and Sandbox simulation APIs.
 * Remains disabled until CASHFREE_ENV=production, CASHFREE_PROD_ENABLED=true,
 * and live Production App ID / Secret Key are explicitly configured and authorized.
 */

require_once __DIR__ . '/../config/cashfree_config.php';

function cashfree_production_is_authorized(): bool
{
    return CASHFREE_ENV === 'production'
        && CASHFREE_PROD_ENABLED === true
        && CASHFREE_PROD_APP_ID !== ''
        && CASHFREE_PROD_SECRET_KEY !== '';
}

function cashfree_production_http_request(string $method, string $path, ?array $payload = null): array
{
    if (!cashfree_production_is_authorized()) {
        throw new RuntimeException('Cashfree Production mode is disabled. Configure production credentials and set CASHFREE_PROD_ENABLED=true only after Cashfree approval.');
    }

    $url = rtrim(CASHFREE_PRODUCTION_API_BASE, '/') . '/' . ltrim($path, '/');
    $ch = curl_init($url);
    $headers = [
        'Content-Type: application/json',
        'Accept: application/json',
        'x-api-version: ' . CASHFREE_API_VERSION,
        'x-client-id: ' . CASHFREE_PROD_APP_ID,
        'x-client-secret: ' . CASHFREE_PROD_SECRET_KEY,
    ];

    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, strtoupper($method));
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    curl_setopt($ch, CURLOPT_TIMEOUT, 25);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);

    if ($payload !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload, JSON_UNESCAPED_SLASHES));
    }

    $raw = curl_exec($ch);
    $err = curl_error($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($raw === false || $err !== '') {
        return ['ok' => false, 'http_code' => $code, 'data' => [], 'raw' => '', 'error' => $err];
    }
    $decoded = json_decode((string)$raw, true);
    return [
        'ok'        => ($code >= 200 && $code < 300),
        'http_code' => $code,
        'data'      => is_array($decoded) ? $decoded : [],
        'raw'       => (string)$raw,
        'error'     => ($code >= 200 && $code < 300) ? '' : (string)($decoded['message'] ?? ('HTTP ' . $code)),
    ];
}

function cashfree_production_create_split_order(array $orderPayload): array
{
    if (!cashfree_production_is_authorized()) {
        throw new RuntimeException('Cashfree Production orders are disabled during development.');
    }
    return cashfree_production_http_request('POST', '/orders', $orderPayload);
}

function cashfree_production_verify_webhook_signature(string $timestamp, string $rawBody, string $signature): bool
{
    if (!cashfree_production_is_authorized() || $timestamp === '' || $signature === '') {
        return false;
    }
    $expected = base64_encode(hash_hmac('sha256', $timestamp . '.' . $rawBody, CASHFREE_PROD_SECRET_KEY, true));
    return hash_equals($expected, $signature);
}
