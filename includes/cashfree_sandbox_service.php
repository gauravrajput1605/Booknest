<?php
/**
 * Cashfree Payment Gateway & Easy Split — SANDBOX Service
 *
 * Strictly uses Cashfree Sandbox APIs (https://sandbox.cashfree.com/pg).
 * Never stores or exposes Secret Keys in frontend responses.
 * Never activates Production / Live mode.
 */

require_once __DIR__ . '/../config/cashfree_config.php';

/**
 * Execute an authenticated server-to-server HTTP request to Cashfree Sandbox API.
 * Uses official headers: x-client-id, x-client-secret, x-api-version.
 *
 * @return array{ok:bool, http_code:int, data:array, raw:string, error:string}
 */
function cashfree_sandbox_http_request(string $method, string $path, ?array $payload = null): array
{
    if (PHP_SAPI === 'cli' && isset($GLOBALS['__cashfree_test_http_transport']) && is_callable($GLOBALS['__cashfree_test_http_transport'])) {
        return call_user_func($GLOBALS['__cashfree_test_http_transport'], $method, $path, $payload);
    }

    if (CASHFREE_ENV !== 'sandbox') {
        return [
            'ok'        => false,
            'http_code' => 0,
            'data'      => [],
            'raw'       => '',
            'error'     => 'Cashfree Sandbox service refused to run while CASHFREE_ENV is not sandbox.',
        ];
    }

    if (!cashfree_sandbox_is_configured()) {
        return [
            'ok'        => false,
            'http_code' => 0,
            'data'      => [],
            'raw'       => '',
            'error'     => 'Cashfree Sandbox credentials are not configured. Set CASHFREE_APP_ID and CASHFREE_SECRET_KEY in .env.',
        ];
    }

    $url = rtrim(CASHFREE_SANDBOX_API_BASE, '/') . '/' . ltrim($path, '/');
    $ch = curl_init($url);

    $headers = [
        'Content-Type: application/json',
        'Accept: application/json',
        'x-api-version: ' . CASHFREE_API_VERSION,
        'x-client-id: ' . CASHFREE_APP_ID,
        'x-client-secret: ' . CASHFREE_SECRET_KEY,
    ];

    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, strtoupper($method));
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 4);
    curl_setopt($ch, CURLOPT_TIMEOUT, 10);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);

    if ($payload !== null) {
        $jsonBody = json_encode($payload, JSON_UNESCAPED_SLASHES);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $jsonBody);
    }

    $raw = curl_exec($ch);
    $curlErr = curl_error($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($raw === false || $curlErr !== '') {
        return [
            'ok'        => false,
            'http_code' => $httpCode,
            'data'      => [],
            'raw'       => '',
            'error'     => 'Cashfree Sandbox connection error: ' . ($curlErr ?: 'Empty response'),
        ];
    }

    $decoded = json_decode((string)$raw, true);
    if (!is_array($decoded)) {
        $decoded = [];
    }

    $ok = ($httpCode >= 200 && $httpCode < 300);
    $errMsg = '';
    if (!$ok) {
        $errMsg = (string)($decoded['message'] ?? $decoded['error_description'] ?? ('Cashfree Sandbox API returned HTTP ' . $httpCode));
    }

    return [
        'ok'        => $ok,
        'http_code' => $httpCode,
        'data'      => $decoded,
        'raw'       => (string)$raw,
        'error'     => $errMsg,
    ];
}

/* ==========================================================================
   1. EASY SPLIT SANDBOX ACTIVATION & STATUS
   ========================================================================== */

/**
 * Fetch current Easy Split Sandbox status via official GET /simulate/easy-split/status.
 * Handles ACTIVE, HOLD, NOT_ACTIVE, RISK_APPROVAL_PENDING, RISK_REJECTED, and API errors.
 */
function cashfree_sandbox_fetch_easy_split_status(PDO $pdo, ?int $adminUserId = null): array
{
    $res = cashfree_sandbox_http_request('GET', '/simulate/easy-split/status');

    if (!$res['ok']) {
        $statusVal = cashfree_sandbox_is_configured() ? 'API_ERROR' : 'NOT_CONFIGURED';
        $stmt = $pdo->prepare("
            INSERT INTO cashfree_easy_split_config (environment, status, last_checked_at, last_error, raw_response, updated_by)
            VALUES ('sandbox', ?, NOW(), ?, ?, ?)
            ON DUPLICATE KEY UPDATE status = VALUES(status), last_checked_at = NOW(),
                last_error = VALUES(last_error), raw_response = VALUES(raw_response), updated_by = VALUES(updated_by)
        ");
        $stmt->execute([$statusVal, $res['error'], $res['raw'], $adminUserId]);
        return [
            'ok'      => false,
            'status'  => $statusVal,
            'message' => $res['error'],
            'data'    => $res['data'],
        ];
    }

    $status = strtoupper(trim((string)($res['data']['status'] ?? $res['data']['easy_split_status'] ?? 'UNKNOWN')));
    $statusNotes = [
        'ACTIVE'                => 'Easy Split is ACTIVE in Cashfree Sandbox. Multi-author order_splits are enabled.',
        'HOLD'                  => 'Easy Split is currently on HOLD in Cashfree Sandbox. Split orders are blocked until status becomes ACTIVE.',
        'NOT_ACTIVE'            => 'Easy Split is NOT_ACTIVE in Cashfree Sandbox. Click Enable Easy Split to activate it.',
        'RISK_APPROVAL_PENDING' => 'Easy Split activation is RISK_APPROVAL_PENDING in Sandbox. Poll status shortly or check Cashfree Sandbox merchant settings.',
        'RISK_REJECTED'         => 'Easy Split activation returned RISK_REJECTED in Sandbox. Contact Cashfree support / check Sandbox account compliance.',
    ];
    $message = $statusNotes[$status] ?? ('Easy Split returned status: ' . $status);

    $stmt = $pdo->prepare("
        INSERT INTO cashfree_easy_split_config (environment, status, last_checked_at, last_error, raw_response, updated_by)
        VALUES ('sandbox', ?, NOW(), NULL, ?, ?)
        ON DUPLICATE KEY UPDATE status = VALUES(status), last_checked_at = NOW(),
            last_error = NULL, raw_response = VALUES(raw_response), updated_by = VALUES(updated_by)
    ");
    $stmt->execute([$status, $res['raw'], $adminUserId]);

    return [
        'ok'      => true,
        'status'  => $status,
        'message' => $message,
        'data'    => $res['data'],
    ];
}

/**
 * Enable Easy Split in Cashfree Sandbox via official POST /simulate/easy-split/enable,
 * then immediately query GET /simulate/easy-split/status to confirm real status.
 */
function cashfree_sandbox_enable_easy_split(PDO $pdo, ?int $adminUserId = null): array
{
    $enableRes = cashfree_sandbox_http_request('POST', '/simulate/easy-split/enable', []);
    if (!$enableRes['ok']) {
        $stmt = $pdo->prepare("
            INSERT INTO cashfree_easy_split_config (environment, status, last_checked_at, last_error, raw_response, updated_by)
            VALUES ('sandbox', ?, NOW(), ?, ?, ?)
            ON DUPLICATE KEY UPDATE status = VALUES(status), last_checked_at = NOW(),
                last_error = VALUES(last_error), raw_response = VALUES(raw_response), updated_by = VALUES(updated_by)
        ");
        $errStatus = cashfree_sandbox_is_configured() ? 'API_ERROR' : 'NOT_CONFIGURED';
        $stmt->execute([$errStatus, $enableRes['error'], $enableRes['raw'], $adminUserId]);
        return [
            'ok'      => false,
            'status'  => $errStatus,
            'message' => $enableRes['error'],
            'data'    => $enableRes['data'],
        ];
    }

    // Confirm actual status from Cashfree status endpoint (never assume ACTIVE without checking)
    return cashfree_sandbox_fetch_easy_split_status($pdo, $adminUserId);
}

/**
 * Get cached Easy Split status record for Admin/Checkout display.
 */
function cashfree_sandbox_get_cached_easy_split_status(PDO $pdo): array
{
    $row = $pdo->query("SELECT * FROM cashfree_easy_split_config WHERE environment = 'sandbox' LIMIT 1")->fetch();
    if (!$row) {
        return [
            'status'          => cashfree_sandbox_is_configured() ? 'NOT_CHECKED' : 'NOT_CONFIGURED',
            'last_checked_at' => null,
            'last_error'      => null,
        ];
    }
    return $row;
}

/* ==========================================================================
   2. SANDBOX AUTHOR VENDOR ONBOARDING (POST /pg/easy-split/vendors)
   ========================================================================== */

/**
 * Ensure an author_vendors record exists with BN_AUTHOR_001..N format.
 */
function cashfree_sandbox_ensure_vendor_row(PDO $pdo, int $authorId): array
{
    $stmt = $pdo->prepare("SELECT * FROM author_vendors WHERE author_id = ? LIMIT 1");
    $stmt->execute([$authorId]);
    $row = $stmt->fetch();
    if ($row) {
        return $row;
    }

    $count = (int)$pdo->query("SELECT COUNT(*) FROM author_vendors")->fetchColumn();
    $seq = $count + 1;
    do {
        $candidateId = 'BN_AUTHOR_' . str_pad((string)$seq, 3, '0', STR_PAD_LEFT);
        $chk = $pdo->prepare("SELECT id FROM author_vendors WHERE cashfree_vendor_id = ? LIMIT 1");
        $chk->execute([$candidateId]);
        $exists = (bool)$chk->fetch();
        $seq++;
    } while ($exists);

    $testInfo = json_encode([
        'sandbox_upi'     => 'success@upi',
        'schedule_option' => 1,
        'mode'            => 'sandbox_test_only',
    ]);
    $ins = $pdo->prepare("
        INSERT INTO author_vendors (author_id, cashfree_vendor_id, onboarding_status, test_settlement_info, environment)
        VALUES (?, ?, 'PENDING', ?, 'sandbox')
    ");
    $ins->execute([$authorId, $candidateId, $testInfo]);

    $stmt->execute([$authorId]);
    return $stmt->fetch();
}

/**
 * Detect this PHP/XAMPP server's current public outbound IPv4/IPv6 address (never localhost/private LAN IPs).
 * Used strictly for admin diagnostics when Cashfree reports IP-whitelisting rejections.
 */
function cashfree_sandbox_detect_outbound_ip(): ?string
{
    $cacheFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bn_outbound_ip.json';
    if (is_file($cacheFile)) {
        $cached = json_decode((string)@file_get_contents($cacheFile), true);
        if (is_array($cached) && !empty($cached['ip']) && isset($cached['ts']) && (time() - (int)$cached['ts']) < 60) {
            return (string)$cached['ip'];
        }
    }

    foreach (['https://api.ipify.org', 'https://ifconfig.me/ip'] as $probeUrl) {
        $ch = curl_init($probeUrl);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 2);
        curl_setopt($ch, CURLOPT_TIMEOUT, 2);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($code === 200 && is_string($raw)) {
            $ip = trim($raw);
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false) {
                @file_put_contents($cacheFile, json_encode(['ip' => $ip, 'ts' => time()]), LOCK_EX);
                return $ip;
            }
        }
    }
    return null;
}

/**
 * Check whether a Cashfree API error is an IP-whitelisting rejection and extract the rejected IP.
 */
function cashfree_sandbox_is_ip_whitelist_error(string $message, ?string &$blockedIp = null): bool
{
    $blockedIp = null;
    if (stripos($message, 'whitelist') === false) {
        return false;
    }
    if (preg_match('/\b(\d{1,3}(?:\.\d{1,3}){3})\b/', $message, $m)) {
        if (filter_var($m[1], FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false) {
            $blockedIp = $m[1];
        }
    }
    return true;
}

/**
 * Onboard a BookNest author to Cashfree Easy Split Sandbox using official Cashfree test details.
 * Checks GET /pg/easy-split/vendors/{vendor_id} first to prevent duplicate vendor creation.
 * Never sends real bank credentials in Sandbox and never bypasses Cashfree IP whitelisting.
 */
function cashfree_sandbox_onboard_vendor(PDO $pdo, int $authorId): array
{
    $aStmt = $pdo->prepare("
        SELECT a.id, a.pen_name, u.name, u.email, u.phone
        FROM authors a
        INNER JOIN users u ON u.id = a.user_id
        WHERE a.id = ?
        LIMIT 1
    ");
    $aStmt->execute([$authorId]);
    $author = $aStmt->fetch();
    if (!$author) {
        throw new RuntimeException('Author record not found.');
    }

    $vendorRow = cashfree_sandbox_ensure_vendor_row($pdo, $authorId);
    $vendorId = $vendorRow['cashfree_vendor_id'];

    // 1. Check existing vendor registration on Cashfree BEFORE creating (prevents duplicate vendors)
    $existingRes = cashfree_sandbox_http_request('GET', '/easy-split/vendors/' . rawurlencode($vendorId));
    $res = null;
    $alreadyExists = false;

    if ($existingRes['ok']) {
        $res = $existingRes;
        $alreadyExists = true;
    } elseif ($existingRes['http_code'] !== 404
        && stripos($existingRes['error'], 'does not exist') === false
        && stripos($existingRes['error'], 'not found') === false
        && !empty($existingRes['error'])) {
        // Stop immediately on auth / IP-whitelisting / network error instead of firing duplicate POSTs
        $res = $existingRes;
    } else {
        // Vendor does not exist yet on Cashfree (404 / "vendor does not exist") -> create once with Sandbox test details
        $digits = preg_replace('/\D+/', '', (string)($author['phone'] ?? ''));
        $phone = strlen($digits) >= 10 ? substr($digits, -10) : '9876543210';

        $payload = [
            'vendor_id'        => $vendorId,
            'status'           => 'ACTIVE',
            'name'             => $author['pen_name'],
            'email'            => $author['email'],
            'phone'            => $phone,
            'verify_account'   => true,
            'dashboard_access' => false,
            'schedule_option'  => 1,
            'upi'              => [
                'vpa'            => 'success@upi',
                'account_holder' => $author['pen_name'],
            ],
            'kyc_details'      => [
                'account_type'  => 'BUSINESS',
                'business_type' => 'Education',
                'uidai'         => '753624181019',
                'gst'           => '11AAAAA1111A1Z0',
                'cin'           => 'L00000Aa0000AaA000000',
                'pan'           => 'BIAPA2934N',
            ],
        ];

        $res = cashfree_sandbox_http_request('POST', '/easy-split/vendors', $payload);

        // Race-condition safety: if Cashfree reports 409 conflict, fetch the existing vendor record
        if (!$res['ok'] && $res['http_code'] === 409) {
            $res = cashfree_sandbox_http_request('GET', '/easy-split/vendors/' . rawurlencode($vendorId));
            $alreadyExists = $res['ok'];
        }
    }

    if (!$res['ok']) {
        $blockedIp = null;
        $isWhitelistErr = cashfree_sandbox_is_ip_whitelist_error($res['error'], $blockedIp);
        $pdo->prepare("
            UPDATE author_vendors
            SET onboarding_status = 'API_ERROR', last_api_response = ?
            WHERE id = ?
        ")->execute([$res['error'] . ($res['raw'] !== '' ? ' | ' . $res['raw'] : ''), $vendorRow['id']]);
        return [
            'ok'                   => false,
            'vendor_id'            => $vendorId,
            'author_name'          => $author['pen_name'],
            'status'               => 'API_ERROR',
            'ip_whitelist_blocked' => $isWhitelistErr,
            'blocked_ip'           => $blockedIp,
            'message'              => $res['error'],
        ];
    }

    $cfStatus = strtoupper(trim((string)($res['data']['status'] ?? 'ACTIVE')));
    $pdo->prepare("
        UPDATE author_vendors
        SET onboarding_status = ?,
            test_settlement_info = ?,
            last_api_response = ?,
            onboarded_at = COALESCE(onboarded_at, NOW())
        WHERE id = ?
    ")->execute([
        $cfStatus,
        json_encode(['sandbox_upi' => 'success@upi', 'schedule_option' => 1, 'mode' => 'sandbox_test_only']),
        $res['raw'],
        $vendorRow['id'],
    ]);

    $actionWord = $alreadyExists ? 'already registered and verified' : 'registered and activated';
    return [
        'ok'             => true,
        'vendor_id'      => $vendorId,
        'author_name'    => $author['pen_name'],
        'status'         => $cfStatus,
        'already_exists' => $alreadyExists,
        'message'        => 'Vendor ' . $vendorId . ' ' . $actionWord . ' in Cashfree Sandbox (Status: ' . $cfStatus . ').',
        'data'           => $res['data'],
    ];
}

/**
 * Safely check & retry onboarding for all BookNest authors (BN_AUTHOR_001..003),
 * reporting individual success or failure per author without creating duplicate vendors.
 */
function cashfree_sandbox_retry_all_vendors(PDO $pdo): array
{
    $authors = $pdo->query("SELECT id FROM authors ORDER BY id ASC")->fetchAll();
    foreach ($authors as $a) {
        cashfree_sandbox_ensure_vendor_row($pdo, (int)$a['id']);
    }

    $rows = $pdo->query("
        SELECT av.author_id, av.cashfree_vendor_id
        FROM author_vendors av
        ORDER BY av.cashfree_vendor_id ASC
    ")->fetchAll();

    $results = [];
    $succeeded = 0;
    $failed = 0;
    $blockedIps = [];

    foreach ($rows as $row) {
        $res = cashfree_sandbox_onboard_vendor($pdo, (int)$row['author_id']);
        $results[] = $res;
        if (!empty($res['ok'])) {
            $succeeded++;
        } else {
            $failed++;
            if (!empty($res['blocked_ip'])) {
                $blockedIps[$res['blocked_ip']] = true;
            }
            // If Cashfree rejected due to IP whitelisting, stop probing more authors on rotating NAT IPs
            if (!empty($res['ip_whitelist_blocked'])) {
                $ipLabel = $res['blocked_ip'] ?: 'current outbound IP';
                $msg = 'The IP address ' . $ipLabel . ' is not on the whitelist of your Cashfree merchant account. Easy Split vendor APIs require a static public IPv4 in Cashfree Dashboard -> Payment Gateway -> Developers -> IP Whitelisting.';
                foreach ($rows as $remRow) {
                    if ((int)$remRow['author_id'] === (int)$row['author_id']) {
                        continue;
                    }
                    $pdo->prepare("
                        UPDATE author_vendors
                        SET onboarding_status = 'API_ERROR', last_api_response = ?
                        WHERE cashfree_vendor_id = ? AND onboarding_status != 'ACTIVE'
                    ")->execute([$msg, $remRow['cashfree_vendor_id']]);
                }
                break;
            }
        }
    }

    return [
        'ok'                   => ($failed === 0 && $succeeded > 0),
        'total'                => count($results),
        'succeeded'            => $succeeded,
        'failed'               => $failed,
        'ip_whitelist_blocked' => count($blockedIps) > 0,
        'blocked_ips'          => array_keys($blockedIps),
        'results'              => $results,
    ];
}

/**
 * Fetch current vendor status from Cashfree Sandbox GET /pg/easy-split/vendors/{vendor_id}.
 */
function cashfree_sandbox_sync_vendor(PDO $pdo, int $authorId): array
{
    $vendorRow = cashfree_sandbox_ensure_vendor_row($pdo, $authorId);
    $vendorId = $vendorRow['cashfree_vendor_id'];

    $res = cashfree_sandbox_http_request('GET', '/easy-split/vendors/' . rawurlencode($vendorId));
    if (!$res['ok']) {
        return [
            'ok'        => false,
            'vendor_id' => $vendorId,
            'status'    => $vendorRow['onboarding_status'],
            'message'   => $res['error'],
        ];
    }

    $cfStatus = strtoupper(trim((string)($res['data']['status'] ?? $vendorRow['onboarding_status'])));
    $pdo->prepare("
        UPDATE author_vendors
        SET onboarding_status = ?, last_api_response = ?, onboarded_at = COALESCE(onboarded_at, NOW())
        WHERE id = ?
    ")->execute([$cfStatus, $res['raw'], $vendorRow['id']]);

    return [
        'ok'        => true,
        'vendor_id' => $vendorId,
        'status'    => $cfStatus,
        'message'   => 'Vendor ' . $vendorId . ' status is ' . $cfStatus . '.',
        'data'      => $res['data'],
    ];
}

/* ==========================================================================
   3. ONE ORDER – ONE QR – MULTIPLE AUTHORS (order_splits + /orders/sessions)
   ========================================================================== */

/**
 * Create ONE Cashfree Sandbox order with Easy Split order_splits across all cart authors
 * and generate ONE UPI QR payment session via POST /pg/orders/sessions.
 */
function cashfree_sandbox_create_split_order(PDO $pdo, array $user, array $shipping, string $baseAppUrl): array
{
    if (!cashfree_sandbox_is_configured()) {
        throw new RuntimeException('Cashfree Sandbox credentials are not configured in .env. Please add CASHFREE_APP_ID and CASHFREE_SECRET_KEY first.');
    }

    // Attempt automatic vendor onboarding for pending cart authors only when Easy Split API isn't already known to be IP-blocked
    $preItems = demo_fetch_cart_items($pdo, (int)$user['id']);
    if (!$preItems) {
        throw new RuntimeException('Your cart is empty.');
    }
    $cachedEs = cashfree_sandbox_get_cached_easy_split_status($pdo);
    $esCheck = ($cachedEs['status'] === 'ACTIVE')
        ? ['ok' => true, 'status' => 'ACTIVE', 'message' => 'Easy Split is ACTIVE']
        : cashfree_sandbox_fetch_easy_split_status($pdo, null);
    $esActive = ($esCheck['ok'] && ($esCheck['status'] ?? '') === 'ACTIVE');

    if ($esActive) {
        $preSeenAuthors = [];
        foreach ($preItems as $pItem) {
            $pAid = (int)$pItem['author_id'];
            if (isset($preSeenAuthors[$pAid])) {
                continue;
            }
            $preSeenAuthors[$pAid] = true;
            $preVendor = cashfree_sandbox_ensure_vendor_row($pdo, $pAid);
            if (($preVendor['onboarding_status'] ?? 'PENDING') !== 'ACTIVE') {
                try {
                    cashfree_sandbox_onboard_vendor($pdo, $pAid);
                } catch (Throwable $e) {
                    // Non-blocking: direct PG + author ledger handles checkout
                }
            }
        }
    }

    $pdo->beginTransaction();
    try {
        $items = demo_fetch_cart_items($pdo, (int)$user['id']);
        if (!$items) {
            throw new RuntimeException('Your cart is empty.');
        }

        $itemsTotal = 0.0;
        $hasPhysical = false;
        $authorBuckets = [];
        $allAuthorsActive = true;

        foreach ($items as $item) {
            if ($item['book_status'] !== 'approved' || (int)$item['is_available'] !== 1) {
                throw new RuntimeException('"' . $item['title'] . '" is no longer available for purchase.');
            }
            $unitPrice = (float)$item['unit_price'];
            if ($unitPrice <= 0) {
                throw new RuntimeException('Invalid server price for "' . $item['title'] . '".');
            }
            $qty = ($item['format_type'] === 'ebook') ? 1 : (int)$item['quantity'];

            if ($item['format_type'] === 'physical') {
                $hasPhysical = true;
                $lockStmt = $pdo->prepare("SELECT stock_quantity FROM inventory WHERE book_id = ? FOR UPDATE");
                $lockStmt->execute([$item['book_id']]);
                $currentStock = (int)$lockStmt->fetchColumn();
                if ($currentStock < $qty) {
                    throw new RuntimeException('Insufficient stock for "' . $item['title'] . '". Available: ' . $currentStock);
                }
            }

            $lineSubtotal = round($unitPrice * $qty, 2);
            $itemsTotal += $lineSubtotal;

            $aid = (int)$item['author_id'];
            if (!isset($authorBuckets[$aid])) {
                $vendorRow = cashfree_sandbox_ensure_vendor_row($pdo, $aid);
                $isActiveVendor = (($vendorRow['onboarding_status'] ?? 'PENDING') === 'ACTIVE');
                if (!$isActiveVendor) {
                    $allAuthorsActive = false;
                }
                $authorBuckets[$aid] = [
                    'author_id'   => $aid,
                    'author_name' => $item['author_name'],
                    'vendor_id'   => $vendorRow['cashfree_vendor_id'],
                    'is_active'   => $isActiveVendor,
                    'amount'      => 0.0,
                ];
            }
            $authorBuckets[$aid]['amount'] = round($authorBuckets[$aid]['amount'] + $lineSubtotal, 2);
        }

        $authorCount = count($authorBuckets);
        if ($authorCount > CASHFREE_MAX_VENDORS_PER_ORDER) {
            throw new RuntimeException('Cashfree Easy Split supports a maximum of ' . CASHFREE_MAX_VENDORS_PER_ORDER . ' authors/vendors per order. Please split your cart into smaller orders.');
        }

        $isSingleAuthor = ($authorCount === 1);

        // Block multi-author split orders ONLY on explicit Cashfree compliance holds (HOLD / RISK_REJECTED).
        // When Easy Split vendor/status APIs fail due to rotating ISP IP whitelisting (API_ERROR / NOT_ACTIVE),
        // proceed via direct Cashfree PG order + exact 0%-commission per-author allocation ledger.
        $esStatus = strtoupper((string)($esCheck['status'] ?? 'UNKNOWN'));
        if (!$isSingleAuthor && in_array($esStatus, ['HOLD', 'RISK_REJECTED'], true)) {
            throw new RuntimeException('Cashfree Easy Split is gated in Sandbox (Status: ' . $esStatus . ' — ' . ($esCheck['message'] ?? '') . ').');
        }
        $applyEasySplit = ($esActive && $allAuthorsActive);

        if ($hasPhysical) {
            $reqShip = ['shipping_name', 'shipping_phone', 'shipping_address', 'shipping_city', 'shipping_state', 'shipping_pincode'];
            foreach ($reqShip as $rk) {
                if (trim((string)($shipping[$rk] ?? '')) === '') {
                    throw new RuntimeException('Please fill in all delivery address fields for physical books.');
                }
            }
        }

        $deliveryCharge = ($hasPhysical && CASHFREE_DELIVERY_CHARGE > 0) ? CASHFREE_DELIVERY_CHARGE : 0.00;
        $orderAmount = round($itemsTotal + $deliveryCharge, 2);

        // Allocate optional configurable delivery fee to the primary physical author cleanly so SUM(order_splits) == orderAmount
        if ($deliveryCharge > 0) {
            foreach ($items as $it) {
                if ($it['format_type'] === 'physical') {
                    $physAid = (int)$it['author_id'];
                    $authorBuckets[$physAid]['amount'] = round($authorBuckets[$physAid]['amount'] + $deliveryCharge, 2);
                    break;
                }
            }
        }

        $orderSplits = [];
        $splitCheckSum = 0.0;
        foreach ($authorBuckets as $bucket) {
            $orderSplits[] = [
                'vendor_id' => $bucket['vendor_id'],
                'amount'    => round((float)$bucket['amount'], 2),
            ];
            $splitCheckSum += (float)$bucket['amount'];
        }
        if (abs($splitCheckSum - $orderAmount) > 0.01) {
            throw new RuntimeException('Vendor split allocation total does not match order amount.');
        }

        $merchantOrderId = 'BN-CF-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
        $phoneDigits = preg_replace('/\D+/', '', (string)($shipping['shipping_phone'] ?: ($user['phone'] ?? '')));
        $customerPhone = strlen($phoneDigits) >= 10 ? substr($phoneDigits, -10) : '9876543210';

        $cleanBase = rtrim($baseAppUrl, '/');
        $createOrderPayload = [
            'order_id'         => $merchantOrderId,
            'order_amount'     => $orderAmount,
            'order_currency'   => CURRENCY_CODE,
            'customer_details' => [
                'customer_id'    => 'cust_' . (int)$user['id'],
                'customer_name'  => trim((string)($user['name'] ?: 'BookNest Customer')),
                'customer_email' => trim((string)$user['email']),
                'customer_phone' => $customerPhone,
            ],
            'order_meta'       => [
                'return_url' => $cleanBase . '/customer/cashfree_pay.php?order_id={order_id}',
                'notify_url' => $cleanBase . '/cashfree_webhook.php',
            ],
            'order_note'       => $applyEasySplit
                ? 'BookNest Easy Split Sandbox Order'
                : ($isSingleAuthor ? 'BookNest Direct Single-Author Sandbox Order (0% Commission)' : 'BookNest Combined Sandbox Order (Author Allocation Ledger, Easy Split Pending)'),
        ];
        if ($applyEasySplit) {
            $createOrderPayload['order_splits'] = $orderSplits;
        }

        $cfOrderRes = cashfree_sandbox_http_request('POST', '/orders', $createOrderPayload);
        if (!$cfOrderRes['ok']) {
            throw new RuntimeException('Cashfree Create Order failed: ' . $cfOrderRes['error']);
        }

        $cfOrderData = $cfOrderRes['data'];
        $cfOrderId = (string)($cfOrderData['cf_order_id'] ?? '');
        $paymentSessionId = (string)($cfOrderData['payment_session_id'] ?? '');
        if ($paymentSessionId === '') {
            throw new RuntimeException('Cashfree Create Order succeeded but did not return payment_session_id.');
        }

        // Request ONE unified UPI QR session via POST /pg/orders/sessions
        $sessionPayload = [
            'payment_session_id' => $paymentSessionId,
            'payment_method'     => [
                'upi' => [
                    'channel' => 'qrcode',
                ],
            ],
        ];
        $cfSessRes = cashfree_sandbox_http_request('POST', '/orders/sessions', $sessionPayload);
        $cfPaymentId = null;
        $qrBase64 = null;
        if ($cfSessRes['ok']) {
            $cfPaymentId = (string)($cfSessRes['data']['cf_payment_id'] ?? '');
            $qrBase64 = (string)($cfSessRes['data']['data']['payload']['qrcode'] ?? '');
        }

        // Save unified BookNest order + order_items + cashfree_orders + vendor allocations atomically
        $ordStmt = $pdo->prepare("
            INSERT INTO orders (
                order_number, user_id, total_amount, payment_status, order_status, is_demo,
                shipping_name, shipping_phone, shipping_address, shipping_city, shipping_state, shipping_pincode
            ) VALUES (?, ?, ?, 'pending', 'placed', 0, ?, ?, ?, ?, ?, ?)
        ");
        $ordStmt->execute([
            $merchantOrderId,
            $user['id'],
            $orderAmount,
            $hasPhysical ? trim((string)$shipping['shipping_name']) : ($user['name'] ?? null),
            $hasPhysical ? trim((string)$shipping['shipping_phone']) : ($user['phone'] ?? null),
            $hasPhysical ? trim((string)$shipping['shipping_address']) : null,
            $hasPhysical ? trim((string)$shipping['shipping_city']) : null,
            $hasPhysical ? trim((string)$shipping['shipping_state']) : null,
            $hasPhysical ? trim((string)$shipping['shipping_pincode']) : null,
        ]);
        $orderId = (int)$pdo->lastInsertId();

        $itemInsert = $pdo->prepare("
            INSERT INTO order_items (order_id, book_id, format_type, quantity, unit_price, subtotal, ebook_access, author_approval_status)
            VALUES (?, ?, ?, ?, ?, ?, 'locked', 'not_required')
        ");
        $stockDec = $pdo->prepare("UPDATE inventory SET stock_quantity = stock_quantity - ? WHERE book_id = ? AND stock_quantity >= ?");
        $allocInsert = $pdo->prepare("
            INSERT INTO cashfree_vendor_allocations (
                order_id, order_item_id, author_id, cashfree_vendor_id, allocated_amount, commission_amount, settlement_status, environment
            ) VALUES (?, ?, ?, ?, ?, 0.00, 'pending', 'sandbox')
        ");

        $deliveryAssigned = false;
        foreach ($items as $item) {
            $qty = ($item['format_type'] === 'ebook') ? 1 : (int)$item['quantity'];
            $unitPrice = (float)$item['unit_price'];
            $lineSubtotal = round($unitPrice * $qty, 2);

            $itemInsert->execute([$orderId, $item['book_id'], $item['format_type'], $qty, $unitPrice, $lineSubtotal]);
            $orderItemId = (int)$pdo->lastInsertId();

            if ($item['format_type'] === 'physical') {
                $stockDec->execute([$qty, $item['book_id'], $qty]);
                if ($stockDec->rowCount() === 0) {
                    throw new RuntimeException('Stock update failed for "' . $item['title'] . '".');
                }
            }

            $allocAmt = $lineSubtotal;
            if (!$deliveryAssigned && $deliveryCharge > 0 && $item['format_type'] === 'physical') {
                $allocAmt = round($allocAmt + $deliveryCharge, 2);
                $deliveryAssigned = true;
            }
            $aid = (int)$item['author_id'];
            $allocInsert->execute([
                $orderId,
                $orderItemId,
                $aid,
                $authorBuckets[$aid]['vendor_id'],
                $allocAmt,
            ]);
        }

        $cfOrdStmt = $pdo->prepare("
            INSERT INTO cashfree_orders (
                order_id, merchant_order_id, cf_order_id, payment_session_id, cf_payment_id,
                qr_code_base64, order_amount, delivery_charge, order_status, environment, easy_split_applied, raw_response
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'sandbox', ?, ?)
        ");
        $cfOrdStmt->execute([
            $orderId,
            $merchantOrderId,
            $cfOrderId !== '' ? $cfOrderId : null,
            $paymentSessionId,
            $cfPaymentId !== '' ? $cfPaymentId : null,
            $qrBase64 !== '' ? $qrBase64 : null,
            $orderAmount,
            $deliveryCharge,
            (string)($cfOrderData['order_status'] ?? 'ACTIVE'),
            $applyEasySplit ? 1 : 0,
            json_encode(['order' => $cfOrderData, 'session' => $cfSessRes['data']]),
        ]);

        $auditNote = $applyEasySplit
            ? 'Created Cashfree Sandbox order ' . $merchantOrderId . ' (' . format_price($orderAmount) . ') with ' . count($orderSplits) . ' Easy Split vendor(s).'
            : 'Created Cashfree Sandbox order ' . $merchantOrderId . ' (' . format_price($orderAmount) . ') allocated across ' . count($authorBuckets) . ' author(s) (0% commission).';
        log_payment_audit(
            $pdo,
            null,
            $orderId,
            (int)$user['id'],
            'customer',
            'cashfree_sandbox_order_created',
            $auditNote
        );

        $pdo->prepare("DELETE FROM cart WHERE user_id = ?")->execute([$user['id']]);
        $pdo->commit();

        return [
            'order_id'           => $orderId,
            'merchant_order_id'  => $merchantOrderId,
            'cf_order_id'        => $cfOrderId,
            'payment_session_id' => $paymentSessionId,
            'cf_payment_id'      => $cfPaymentId,
            'qr_code_base64'     => $qrBase64,
            'order_amount'       => $orderAmount,
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/* ==========================================================================
   4. PAYMENT VERIFICATION, SANDBOX QR SIMULATION & WEBHOOKS
   ========================================================================== */

/**
 * Shared atomic fulfillment processor used by backend payment verification AND verified webhooks.
 * Never trusts frontend state and enforces idempotency against duplicate transactions/unlocks.
 */
function cashfree_sandbox_apply_verified_payment_state(PDO $pdo, string $merchantOrderId, array $cfOrderData, array $cfPaymentsList, int $actorUserId = 0): array
{
    $pdo->beginTransaction();
    try {
        $coStmt = $pdo->prepare("
            SELECT co.*, o.id AS bn_order_id, o.user_id AS customer_id, o.payment_status AS bn_payment_status, o.order_status AS bn_order_status
            FROM cashfree_orders co
            INNER JOIN orders o ON o.id = co.order_id
            WHERE co.merchant_order_id = ? AND co.environment = 'sandbox'
            FOR UPDATE
        ");
        $coStmt->execute([$merchantOrderId]);
        $cfOrder = $coStmt->fetch();
        if (!$cfOrder) {
            throw new RuntimeException('Cashfree Sandbox order not found: ' . $merchantOrderId);
        }

        $orderId = (int)$cfOrder['bn_order_id'];
        $customerId = (int)$cfOrder['customer_id'];

        $itemsStmt = $pdo->prepare("SELECT * FROM order_items WHERE order_id = ? FOR UPDATE");
        $itemsStmt->execute([$orderId]);
        $orderItems = $itemsStmt->fetchAll();

        $cfOrderStatus = strtoupper(trim((string)($cfOrderData['order_status'] ?? $cfOrder['order_status'])));
        $latestPayment = $cfPaymentsList[0] ?? null;
        $cfPayStatus = $latestPayment ? strtoupper(trim((string)($latestPayment['payment_status'] ?? 'PENDING'))) : ($cfOrderStatus === 'PAID' ? 'SUCCESS' : 'PENDING');
        $cfPayId = $latestPayment ? (string)($latestPayment['cf_payment_id'] ?? $cfOrder['cf_payment_id'] ?? '') : (string)($cfOrder['cf_payment_id'] ?? '');
        $bankRef = $latestPayment ? (string)($latestPayment['bank_reference'] ?? '') : '';

        if ($latestPayment && $cfPayId !== '') {
            $txUpsert = $pdo->prepare("
                INSERT INTO cashfree_payment_transactions (
                    cashfree_order_id, order_id, cf_payment_id, payment_status, payment_method, payment_amount, bank_reference, payment_time, raw_response
                ) VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), ?)
                ON DUPLICATE KEY UPDATE payment_status = VALUES(payment_status), bank_reference = VALUES(bank_reference), raw_response = VALUES(raw_response)
            ");
            $txUpsert->execute([
                $cfOrder['id'],
                $orderId,
                $cfPayId,
                $cfPayStatus,
                (string)($latestPayment['payment_group'] ?? 'upi_qrcode'),
                (float)($latestPayment['payment_amount'] ?? $cfOrder['order_amount']),
                $bankRef !== '' ? $bankRef : null,
                json_encode($latestPayment),
            ]);
        }

        $pdo->prepare("UPDATE cashfree_orders SET order_status = ?, cf_payment_id = COALESCE(?, cf_payment_id) WHERE id = ?")
            ->execute([$cfOrderStatus, $cfPayId !== '' ? $cfPayId : null, $cfOrder['id']]);

        // 1. Payment Verified SUCCESS / PAID
        if ($cfOrderStatus === 'PAID' || $cfPayStatus === 'SUCCESS') {
            if ($cfOrder['bn_payment_status'] === 'paid') {
                // Idempotent safeguard: already processed
                $pdo->commit();
                return ['status' => 'PAID', 'message' => 'Payment already verified earlier (idempotent).'];
            }

            $txnRef = $cfPayId !== '' ? ('CF_SBX_' . $cfPayId) : ('CF_SBX_' . $merchantOrderId);
            $hasPhysical = false;
            $hasEbook = false;
            foreach ($orderItems as $it) {
                if ($it['format_type'] === 'physical') {
                    $hasPhysical = true;
                } else {
                    $hasEbook = true;
                }
            }

            $primaryAuthorStmt = $pdo->prepare("SELECT b.author_id FROM order_items oi INNER JOIN books b ON b.id=oi.book_id WHERE oi.order_id=? LIMIT 1");
            $primaryAuthorStmt->execute([$orderId]);
            $primaryAuthorId = (int)$primaryAuthorStmt->fetchColumn();

            $payCheck = $pdo->prepare("SELECT id FROM payments WHERE order_id = ? LIMIT 1 FOR UPDATE");
            $payCheck->execute([$orderId]);
            if (!$payCheck->fetch()) {
                $pdo->prepare("
                    INSERT INTO payments (
                        order_id, author_id, user_id, payment_gateway, gateway_order_id, transaction_id,
                        amount, currency, payment_method, is_demo, payment_mode,
                        verification_status, verified_by, verified_at, verification_remarks,
                        submitted_at, status, gateway_response, paid_at
                    ) VALUES (?, ?, ?, 'cashfree_sandbox', ?, ?, ?, 'INR', 'cashfree_upi_qr', 0, 'cashfree_sandbox', 'verified', ?, NOW(), ?, NOW(), 'success', ?, NOW())
                ")->execute([
                    $orderId,
                    $primaryAuthorId,
                    $customerId,
                    (string)($cfOrder['cf_order_id'] ?: $merchantOrderId),
                    $txnRef,
                    $cfOrder['order_amount'],
                    $actorUserId > 0 ? $actorUserId : $customerId,
                    'Cashfree Sandbox payment verified (' . $txnRef . ').',
                    json_encode(['order' => $cfOrderData, 'payment' => $latestPayment]),
                ]);
            }

            $targetOrderStatus = $hasPhysical ? 'placed' : 'completed';
            $pdo->prepare("UPDATE orders SET payment_status = 'paid', order_status = ? WHERE id = ?")
                ->execute([$targetOrderStatus, $orderId]);

            // Unlock eBooks idempotently and approve physical order items for India Post dispatch
            $unlockStmt = $pdo->prepare("
                UPDATE order_items
                SET ebook_access = CASE WHEN format_type = 'ebook' AND ebook_access = 'locked' THEN 'unlocked' ELSE ebook_access END,
                    author_approval_status = 'approved',
                    author_reviewed_at = COALESCE(author_reviewed_at, NOW()),
                    author_remarks = 'Cashfree Sandbox Easy Split Verified'
                WHERE id = ?
            ");
            foreach ($orderItems as $it) {
                $unlockStmt->execute([$it['id']]);
            }

            create_booknest_notification(
                $pdo,
                $customerId,
                $orderId,
                null,
                'order_accepted',
                'Cashfree Sandbox Payment Confirmed #' . $merchantOrderId,
                'Your Cashfree Sandbox UPI QR payment was verified. ' . ($hasEbook ? 'eBooks are unlocked in Purchased eBooks. ' : '') . ($hasPhysical ? 'Physical books are ready for author dispatch.' : '')
            );

            $pdo->commit();
            return ['status' => 'PAID', 'message' => 'Cashfree Sandbox payment verified! eBooks unlocked and vendor allocations confirmed.'];
        }

        // 2. Payment FAILED / EXPIRED / CANCELLED / USER_DROPPED
        if (in_array($cfPayStatus, ['FAILED', 'CANCELLED', 'USER_DROPPED'], true) || in_array($cfOrderStatus, ['EXPIRED', 'TERMINATED'], true)) {
            if ($cfOrder['bn_payment_status'] !== 'failed' && $cfOrder['bn_payment_status'] !== 'paid') {
                $pdo->prepare("UPDATE orders SET payment_status = 'failed', order_status = 'cancelled' WHERE id = ?")
                    ->execute([$orderId]);

                $stockRestore = $pdo->prepare("UPDATE inventory SET stock_quantity = stock_quantity + ? WHERE book_id = ?");
                foreach ($orderItems as $it) {
                    if ($it['format_type'] === 'physical') {
                        $stockRestore->execute([(int)$it['quantity'], $it['book_id']]);
                    } else {
                        $pdo->prepare("UPDATE order_items SET ebook_access = 'locked' WHERE id = ?")->execute([$it['id']]);
                    }
                }
                $pdo->prepare("UPDATE cashfree_vendor_allocations SET settlement_status = 'failed' WHERE order_id = ?")
                    ->execute([$orderId]);
            }
            $pdo->commit();
            return ['status' => 'FAILED', 'message' => 'Cashfree Sandbox payment failed. eBooks remain locked and reserved physical stock was restored.'];
        }

        // 3. PENDING
        $pdo->commit();
        return ['status' => 'PENDING', 'message' => 'Payment is still PENDING in Cashfree Sandbox.'];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Backend verification via official GET /pg/orders/{order_id} and GET /pg/orders/{order_id}/payments.
 */
function cashfree_sandbox_verify_order_payment(PDO $pdo, string $merchantOrderId, int $actorUserId = 0): array
{
    $ordRes = cashfree_sandbox_http_request('GET', '/orders/' . rawurlencode($merchantOrderId));
    if (!$ordRes['ok']) {
        throw new RuntimeException('Unable to verify Cashfree order: ' . $ordRes['error']);
    }

    $payRes = cashfree_sandbox_http_request('GET', '/orders/' . rawurlencode($merchantOrderId) . '/payments');
    $paymentsList = ($payRes['ok'] && is_array($payRes['data'])) ? $payRes['data'] : [];
    if (isset($paymentsList['cf_payment_id'])) {
        $paymentsList = [$paymentsList];
    }

    return cashfree_sandbox_apply_verified_payment_state($pdo, $merchantOrderId, $ordRes['data'], $paymentsList, $actorUserId);
}

/**
 * Simulate UPI QR Payment status via official POST /pg/simulate,
 * then immediately verify via GET /orders/{order_id}/payments (never trusts simulation request alone).
 */
function cashfree_sandbox_simulate_qr_payment(PDO $pdo, string $merchantOrderId, int $customerUserId, string $targetStatus): array
{
    $allowed = ['SUCCESS', 'FAILED', 'PENDING'];
    $targetStatus = strtoupper(trim($targetStatus));
    if (!in_array($targetStatus, $allowed, true)) {
        throw new InvalidArgumentException('Invalid Cashfree Sandbox simulation status.');
    }

    $stmt = $pdo->prepare("
        SELECT co.*
        FROM cashfree_orders co
        INNER JOIN orders o ON o.id = co.order_id
        WHERE co.merchant_order_id = ? AND o.user_id = ? AND co.environment = 'sandbox'
        LIMIT 1
    ");
    $stmt->execute([$merchantOrderId, $customerUserId]);
    $cfOrder = $stmt->fetch();
    if (!$cfOrder) {
        throw new RuntimeException('Cashfree order not found.');
    }
    if (empty($cfOrder['cf_payment_id'])) {
        throw new RuntimeException('Missing cf_payment_id from Cashfree Order Pay QR session.');
    }

    $simPayload = [
        'entity'            => 'PAYMENTS',
        'entity_id'         => (string)$cfOrder['cf_payment_id'],
        'entity_simulation' => [
            'payment_status' => $targetStatus,
        ],
    ];
    $simRes = cashfree_sandbox_http_request('POST', '/simulate', $simPayload);
    if (!$simRes['ok']) {
        throw new RuntimeException('Cashfree Simulate Payment failed: ' . $simRes['error']);
    }

    // Cashfree Sandbox transitions simulated payment state asynchronously (~0.5-1.5s); poll briefly if still PENDING
    $verifyRes = cashfree_sandbox_verify_order_payment($pdo, $merchantOrderId, $customerUserId);
    if ($targetStatus !== 'PENDING' && ($verifyRes['status'] ?? '') === 'PENDING' && !(PHP_SAPI === 'cli' && isset($GLOBALS['__cashfree_test_http_transport']))) {
        for ($try = 0; $try < 3; $try++) {
            usleep(800000);
            $verifyRes = cashfree_sandbox_verify_order_payment($pdo, $merchantOrderId, $customerUserId);
            if (($verifyRes['status'] ?? '') !== 'PENDING') {
                break;
            }
        }
    }
    return $verifyRes;
}

/**
 * Verify Cashfree Webhook HMAC-SHA256 Base64 signature:
 * expected = base64_encode(hash_hmac('sha256', timestamp + '.' + rawBody, CASHFREE_SECRET_KEY, true))
 */
function cashfree_sandbox_verify_webhook_signature(string $timestamp, string $rawBody, string $signature): bool
{
    if (CASHFREE_SECRET_KEY === '' || $timestamp === '' || $signature === '') {
        return false;
    }
    $signedPayload = $timestamp . '.' . $rawBody;
    $expected = base64_encode(hash_hmac('sha256', $signedPayload, CASHFREE_SECRET_KEY, true));
    return hash_equals($expected, $signature);
}

/**
 * Process incoming Cashfree Sandbox Webhook with duplicate-event & signature verification.
 */
function cashfree_sandbox_handle_webhook(PDO $pdo, array $headers, string $rawBody): array
{
    $normHeaders = [];
    foreach ($headers as $hk => $hv) {
        $normHeaders[strtolower($hk)] = is_array($hv) ? (string)reset($hv) : (string)$hv;
    }

    $timestamp = trim($normHeaders['x-webhook-timestamp'] ?? '');
    $signature = trim($normHeaders['x-webhook-signature'] ?? '');
    $sigValid = cashfree_sandbox_verify_webhook_signature($timestamp, $rawBody, $signature);

    $payload = json_decode($rawBody, true);
    if (!is_array($payload)) {
        return ['http_code' => 400, 'ok' => false, 'message' => 'Invalid JSON webhook payload.'];
    }

    $eventType = strtoupper(trim((string)($payload['type'] ?? $payload['event'] ?? 'UNKNOWN')));
    $dataNode = $payload['data'] ?? [];
    $merchantOrderId = (string)($dataNode['order']['order_id'] ?? $dataNode['merchant_order_id'] ?? '');
    $eventId = trim((string)($payload['event_id'] ?? ($eventType . '_' . ($merchantOrderId ?: 'no_ord') . '_' . $timestamp)));
    $payloadHash = hash('sha256', $rawBody);

    $logIns = $pdo->prepare("
        INSERT INTO cashfree_webhook_logs (event_id, event_type, merchant_order_id, signature_valid, payload_hash, raw_payload, processed, processing_note)
        VALUES (?, ?, ?, ?, ?, ?, 0, ?)
    ");

    if (!$sigValid) {
        $invalidEventId = substr('INVALID_' . bin2hex(random_bytes(4)) . '_' . $eventId, 0, 120);
        $invalidHash = hash('sha256', 'INVALID_' . microtime(true) . '_' . bin2hex(random_bytes(4)) . '_' . $rawBody);
        $logIns->execute([$invalidEventId, $eventType, $merchantOrderId ?: null, 0, $invalidHash, $rawBody, 'Rejected: Invalid webhook signature']);
        return ['http_code' => 401, 'ok' => false, 'message' => 'Invalid webhook signature.'];
    }

    // Duplicate webhook check (only verified-signature events count as processed duplicates)
    $dupChk = $pdo->prepare("SELECT id, processed FROM cashfree_webhook_logs WHERE (event_id = ? OR payload_hash = ?) AND signature_valid = 1 LIMIT 1");
    $dupChk->execute([$eventId, $payloadHash]);
    if ($dupChk->fetch()) {
        return ['http_code' => 200, 'ok' => true, 'duplicate' => true, 'message' => 'Duplicate webhook ignored safely.'];
    }

    $logIns->execute([$eventId, $eventType, $merchantOrderId ?: null, 1, $payloadHash, $rawBody, 'Signature verified; processing']);
    $logId = (int)$pdo->lastInsertId();

    $note = 'Logged webhook event ' . $eventType;
    if (in_array($eventType, ['PAYMENT_SUCCESS_WEBHOOK', 'PAYMENT_FAILED_WEBHOOK', 'PAYMENT_USER_DROPPED_WEBHOOK'], true) && $merchantOrderId !== '') {
        $ordNode = $dataNode['order'] ?? ['order_status' => ($eventType === 'PAYMENT_SUCCESS_WEBHOOK' ? 'PAID' : 'ACTIVE')];
        $payNode = $dataNode['payment'] ?? [];
        if (str_starts_with($merchantOrderId, 'BN-SUB-')) {
            $res = cashfree_sandbox_apply_subscription_payment_state($pdo, $merchantOrderId, $ordNode, $payNode ? [$payNode] : []);
            $note = 'Subscription ' . $merchantOrderId . ' -> ' . $res['status'];
        } else {
            $res = cashfree_sandbox_apply_verified_payment_state($pdo, $merchantOrderId, $ordNode, $payNode ? [$payNode] : [], 0);
            $note = 'Order ' . $merchantOrderId . ' -> ' . $res['status'];
        }
    } elseif (in_array($eventType, ['VENDOR_SETTLEMENT_INITIATED', 'VENDOR_SETTLEMENT_SUCCESS', 'VENDOR_SETTLEMENT_FAILED'], true)) {
        $vId = (string)($dataNode['vendor_id'] ?? $dataNode['merchant_vendor_id'] ?? '');
        $vOrdId = (string)($dataNode['order_id'] ?? $merchantOrderId);
        $targetSettle = $eventType === 'VENDOR_SETTLEMENT_SUCCESS' ? 'settled' : ($eventType === 'VENDOR_SETTLEMENT_FAILED' ? 'failed' : 'initiated');
        if ($vId !== '' && $vOrdId !== '') {
            $pdo->prepare("
                UPDATE cashfree_vendor_allocations va
                INNER JOIN orders o ON o.id = va.order_id
                SET va.settlement_status = ?
                WHERE o.order_number = ? AND va.cashfree_vendor_id = ?
            ")->execute([$targetSettle, $vOrdId, $vId]);
            $note = 'Vendor ' . $vId . ' settlement updated to ' . $targetSettle;
        }
    }

    $pdo->prepare("UPDATE cashfree_webhook_logs SET processed = 1, processing_note = ? WHERE id = ?")
        ->execute([$note, $logId]);

    return ['http_code' => 200, 'ok' => true, 'duplicate' => false, 'message' => $note];
}

/* ==========================================================================
   5. SETTLEMENT SIMULATION & REFUNDS (SANDBOX APIs)
   ========================================================================== */

/**
 * Simulate Vendor Settlement via official POST /pg/simulate/settlement/vendor.
 */
function cashfree_sandbox_simulate_settlement(PDO $pdo, string $merchantOrderId, int $authorId, string $entityStatus, int $adminUserId, string $errorReason = ''): array
{
    $allowed = ['INITIATED', 'SUCCESS', 'FAILED'];
    $entityStatus = strtoupper(trim($entityStatus));
    if (!in_array($entityStatus, $allowed, true)) {
        throw new InvalidArgumentException('Invalid settlement simulation status (must be INITIATED, SUCCESS, or FAILED).');
    }

    $allocStmt = $pdo->prepare("
        SELECT va.*, o.id AS bn_order_id, o.payment_status
        FROM cashfree_vendor_allocations va
        INNER JOIN orders o ON o.id = va.order_id
        WHERE o.order_number = ? AND va.author_id = ? AND va.environment = 'sandbox'
    ");
    $allocStmt->execute([$merchantOrderId, $authorId]);
    $rows = $allocStmt->fetchAll();
    if (!$rows) {
        throw new RuntimeException('No Cashfree vendor allocation found for order ' . $merchantOrderId . ' and author #' . $authorId);
    }
    if ($rows[0]['payment_status'] !== 'paid') {
        throw new RuntimeException('Cannot simulate settlement until the order payment is verified as PAID.');
    }

    $vendorId = $rows[0]['cashfree_vendor_id'];
    $totalAmt = array_sum(array_column($rows, 'allocated_amount'));

    $payload = [
        'merchant_vendor_id' => $vendorId,
        'entity_status'      => $entityStatus,
        'merchant_order_ids' => [$merchantOrderId],
    ];
    if ($entityStatus === 'FAILED' && trim($errorReason) !== '') {
        $payload['error_reason'] = trim($errorReason);
    }

    $res = cashfree_sandbox_http_request('POST', '/simulate/settlement/vendor', $payload);
    if (!$res['ok']) {
        throw new RuntimeException('Cashfree Simulate Vendor Settlement failed: ' . $res['error']);
    }

    $settleRef = (string)($res['data']['settlement_id'] ?? ('CF_STL_' . strtoupper(bin2hex(random_bytes(5)))));
    $mappedStatus = $entityStatus === 'SUCCESS' ? 'settled' : ($entityStatus === 'FAILED' ? 'failed' : 'initiated');

    $pdo->beginTransaction();
    try {
        $pdo->prepare("
            INSERT INTO cashfree_settlements (
                settlement_ref, order_id, author_id, cashfree_vendor_id, amount, entity_status, error_reason, environment, raw_response, simulated_by
            ) VALUES (?, ?, ?, ?, ?, ?, ?, 'sandbox', ?, ?)
        ")->execute([
            $settleRef,
            $rows[0]['bn_order_id'],
            $authorId,
            $vendorId,
            $totalAmt,
            $entityStatus,
            $errorReason !== '' ? $errorReason : null,
            $res['raw'],
            $adminUserId,
        ]);

        $pdo->prepare("
            UPDATE cashfree_vendor_allocations
            SET settlement_status = ?, settlement_ref = ?
            WHERE order_id = ? AND author_id = ? AND environment = 'sandbox'
        ")->execute([$mappedStatus, $settleRef, $rows[0]['bn_order_id'], $authorId]);

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    return [
        'ok'             => true,
        'settlement_ref' => $settleRef,
        'entity_status'  => $entityStatus,
        'amount'         => $totalAmt,
    ];
}

/**
 * Create a Sandbox Refund via official POST /pg/orders/{order_id}/refunds.
 */
function cashfree_sandbox_create_refund(PDO $pdo, int $orderId, float $refundAmount, string $refundNote, int $adminUserId): array
{
    $allowedNotes = ['SUCCESS', 'FAILED', 'PENDING'];
    $refundNote = strtoupper(trim($refundNote));
    if (!in_array($refundNote, $allowedNotes, true)) {
        $refundNote = 'SUCCESS';
    }

    $coStmt = $pdo->prepare("
        SELECT co.*, o.total_amount, o.payment_status
        FROM cashfree_orders co
        INNER JOIN orders o ON o.id = co.order_id
        WHERE o.id = ? AND co.environment = 'sandbox'
        LIMIT 1
    ");
    $coStmt->execute([$orderId]);
    $cfOrder = $coStmt->fetch();
    if (!$cfOrder) {
        throw new RuntimeException('Cashfree Sandbox order not found.');
    }
    if ($cfOrder['payment_status'] !== 'paid') {
        throw new RuntimeException('Only PAID orders can be refunded.');
    }
    if ($refundAmount <= 0 || $refundAmount > (float)$cfOrder['total_amount']) {
        throw new RuntimeException('Invalid refund amount.');
    }

    $refundId = 'BN_REF_' . date('YmdHis') . '_' . strtoupper(bin2hex(random_bytes(2)));
    $payload = [
        'refund_amount' => round($refundAmount, 2),
        'refund_id'     => $refundId,
        'refund_note'   => $refundNote,
    ];

    $res = cashfree_sandbox_http_request('POST', '/orders/' . rawurlencode($cfOrder['merchant_order_id']) . '/refunds', $payload);
    if (!$res['ok']) {
        throw new RuntimeException('Cashfree Refund API failed: ' . $res['error']);
    }

    $cfRefundId = (string)($res['data']['cf_refund_id'] ?? '');
    $refundStatus = strtoupper(trim((string)($res['data']['refund_status'] ?? $refundNote)));

    $pdo->beginTransaction();
    try {
        $pdo->prepare("
            INSERT INTO cashfree_refunds (refund_id, order_id, cf_refund_id, refund_amount, refund_status, refund_note, environment, raw_response, created_by)
            VALUES (?, ?, ?, ?, ?, ?, 'sandbox', ?, ?)
        ")->execute([$refundId, $orderId, $cfRefundId ?: null, $refundAmount, $refundStatus, $refundNote, $res['raw'], $adminUserId]);

        if ($refundStatus === 'SUCCESS') {
            $pdo->prepare("UPDATE orders SET payment_status = 'refunded', order_status = 'cancelled' WHERE id = ?")
                ->execute([$orderId]);
            $pdo->prepare("UPDATE order_items SET ebook_access = 'revoked' WHERE order_id = ? AND format_type = 'ebook'")
                ->execute([$orderId]);
            $pdo->prepare("UPDATE cashfree_vendor_allocations SET settlement_status = 'refunded' WHERE order_id = ?")
                ->execute([$orderId]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    return [
        'refund_id'     => $refundId,
        'cf_refund_id'  => $cfRefundId,
        'refund_status' => $refundStatus,
    ];
}

/**
 * Author Cashfree Sandbox stats & allocations for Author Dashboard.
 */
function cashfree_sandbox_get_author_dashboard(PDO $pdo, int $authorId): array
{
    $vendorRow = cashfree_sandbox_ensure_vendor_row($pdo, $authorId);

    $aggStmt = $pdo->prepare("
        SELECT COALESCE(SUM(CASE WHEN o.payment_status = 'paid' THEN oi.quantity ELSE 0 END), 0) AS books_sold,
               COALESCE(SUM(CASE WHEN o.payment_status = 'paid' THEN va.allocated_amount ELSE 0 END), 0) AS total_allocated,
               COALESCE(SUM(CASE WHEN o.payment_status = 'paid' AND va.settlement_status IN ('pending', 'initiated') THEN va.allocated_amount ELSE 0 END), 0) AS pending_settlement,
               COALESCE(SUM(CASE WHEN va.settlement_status = 'settled' THEN va.allocated_amount ELSE 0 END), 0) AS successful_settlement,
               COALESCE(SUM(CASE WHEN va.settlement_status = 'failed' THEN va.allocated_amount ELSE 0 END), 0) AS failed_settlement
        FROM cashfree_vendor_allocations va
        INNER JOIN orders o ON o.id = va.order_id
        INNER JOIN order_items oi ON oi.id = va.order_item_id
        WHERE va.author_id = ? AND va.environment = 'sandbox'
    ");
    $aggStmt->execute([$authorId]);
    $stats = $aggStmt->fetch() ?: [
        'books_sold' => 0, 'total_allocated' => 0, 'pending_settlement' => 0,
        'successful_settlement' => 0, 'failed_settlement' => 0,
    ];

    $ordersStmt = $pdo->prepare("
        SELECT va.*, o.order_number, o.payment_status, o.order_status, o.created_at AS order_date,
               b.title AS book_title, oi.format_type, oi.quantity,
               co.cf_order_id, co.cf_payment_id,
               pt.bank_reference
        FROM cashfree_vendor_allocations va
        INNER JOIN orders o ON o.id = va.order_id
        INNER JOIN order_items oi ON oi.id = va.order_item_id
        INNER JOIN books b ON b.id = oi.book_id
        LEFT JOIN cashfree_orders co ON co.order_id = o.id
        LEFT JOIN cashfree_payment_transactions pt ON pt.order_id = o.id
        WHERE va.author_id = ? AND va.environment = 'sandbox'
        ORDER BY o.created_at DESC
    ");
    $ordersStmt->execute([$authorId]);

    return [
        'vendor'       => $vendorRow,
        'stats'        => $stats,
        'allocations'  => $ordersStmt->fetchAll(),
    ];
}

/* ==========================================================================
   8. AUTHOR SUBSCRIPTION CASHFREE GATEWAY (BOOKNEST PLATFORM REVENUE)
   ========================================================================== */

/**
 * Create a Cashfree Sandbox order for an Author Subscription Plan.
 * Kept strictly separate from customer book-sale Easy Split orders (no order_splits).
 */
function cashfree_sandbox_create_subscription_order(PDO $pdo, array $user, int $authorId, int $planId, string $baseAppUrl): array
{
    if (!cashfree_sandbox_is_configured()) {
        throw new RuntimeException('Cashfree Sandbox credentials are not configured in .env. Contact BookNest Admin.');
    }

    $planStmt = $pdo->prepare("SELECT * FROM subscription_plans WHERE id = ? AND is_active = 1 LIMIT 1");
    $planStmt->execute([$planId]);
    $plan = $planStmt->fetch();
    if (!$plan) {
        throw new RuntimeException('Selected subscription plan is not available.');
    }

    $amount = round((float)$plan['price'], 2);
    if ($amount <= 0) {
        throw new RuntimeException('Invalid subscription plan price.');
    }

    $merchantOrderId = 'BN-SUB-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
    $digits = preg_replace('/\D+/', '', (string)($user['phone'] ?? ''));
    $phone = strlen($digits) >= 10 ? substr($digits, -10) : '9876543210';
    $cleanBase = rtrim($baseAppUrl, '/');

    $orderPayload = [
        'order_id'         => $merchantOrderId,
        'order_amount'     => $amount,
        'order_currency'   => CURRENCY_CODE,
        'customer_details' => [
            'customer_id'    => 'author_' . $authorId,
            'customer_name'  => trim((string)($user['name'] ?: 'BookNest Author')),
            'customer_email' => trim((string)$user['email']),
            'customer_phone' => $phone,
        ],
        'order_meta'       => [
            'return_url' => $cleanBase . '/author/subscription_pay.php?order_id={order_id}',
            'notify_url' => $cleanBase . '/cashfree_webhook.php',
        ],
        'order_note'       => 'BookNest Author Subscription: ' . $plan['name'] . ' (' . (int)$plan['duration_days'] . ' days)',
    ];

    $cfOrderRes = cashfree_sandbox_http_request('POST', '/orders', $orderPayload);
    if (!$cfOrderRes['ok']) {
        throw new RuntimeException('Cashfree Subscription Order failed: ' . $cfOrderRes['error']);
    }

    $cfOrderData = $cfOrderRes['data'];
    $cfOrderId = (string)($cfOrderData['cf_order_id'] ?? '');
    $paymentSessionId = (string)($cfOrderData['payment_session_id'] ?? '');
    if ($paymentSessionId === '') {
        throw new RuntimeException('Cashfree did not return a payment session for this subscription.');
    }

    $sessionPayload = [
        'payment_session_id' => $paymentSessionId,
        'payment_method'     => ['upi' => ['channel' => 'qrcode']],
    ];
    $cfSessRes = cashfree_sandbox_http_request('POST', '/orders/sessions', $sessionPayload);
    $cfPaymentId = $cfSessRes['ok'] ? (string)($cfSessRes['data']['cf_payment_id'] ?? '') : '';
    $qrBase64 = $cfSessRes['ok'] ? (string)($cfSessRes['data']['data']['payload']['qrcode'] ?? '') : '';

    $ins = $pdo->prepare("
        INSERT INTO cashfree_subscription_orders (
            merchant_order_id, author_id, user_id, plan_id, cf_order_id, payment_session_id,
            cf_payment_id, qr_code_base64, order_amount, payment_status, environment, raw_response
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', 'sandbox', ?)
    ");
    $ins->execute([
        $merchantOrderId,
        $authorId,
        (int)$user['id'],
        $planId,
        $cfOrderId !== '' ? $cfOrderId : null,
        $paymentSessionId,
        $cfPaymentId !== '' ? $cfPaymentId : null,
        $qrBase64 !== '' ? $qrBase64 : null,
        $amount,
        json_encode(['order' => $cfOrderData, 'session' => $cfSessRes['data']]),
    ]);

    return [
        'merchant_order_id'  => $merchantOrderId,
        'cf_order_id'        => $cfOrderId,
        'payment_session_id' => $paymentSessionId,
        'cf_payment_id'      => $cfPaymentId,
        'order_amount'       => $amount,
    ];
}

/**
 * Apply Cashfree-verified payment state for an Author Subscription order and activate/extend cleanly.
 */
function cashfree_sandbox_apply_subscription_payment_state(PDO $pdo, string $merchantOrderId, array $cfOrderData, array $cfPaymentsList): array
{
    $latestPayment = $cfPaymentsList[0] ?? [];
    $cfOrderStatus = strtoupper(trim((string)($cfOrderData['order_status'] ?? '')));
    $cfPayStatus = strtoupper(trim((string)($latestPayment['payment_status'] ?? '')));

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("
            SELECT cso.*, sp.duration_days, sp.name AS plan_name
            FROM cashfree_subscription_orders cso
            INNER JOIN subscription_plans sp ON sp.id = cso.plan_id
            WHERE cso.merchant_order_id = ? AND cso.environment = 'sandbox'
            LIMIT 1
            FOR UPDATE
        ");
        $stmt->execute([$merchantOrderId]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new RuntimeException('Cashfree subscription order not found.');
        }

        $authorId = (int)$row['author_id'];
        $cfPayId = (string)($latestPayment['cf_payment_id'] ?? $row['cf_payment_id'] ?? '');
        $bankRef = (string)($latestPayment['bank_reference'] ?? '');

        if ($cfOrderStatus === 'PAID' || $cfPayStatus === 'SUCCESS') {
            if ($row['payment_status'] === 'paid' && !empty($row['subscription_id'])) {
                $pdo->commit();
                return ['status' => 'PAID', 'message' => 'Your subscription is active!'];
            }

            $days = max(1, (int)$row['duration_days']);
            $curStmt = $pdo->prepare("
                SELECT id, start_date, expiry_date
                FROM author_subscriptions
                WHERE author_id = ? AND status = 'active' AND expiry_date > NOW()
                ORDER BY expiry_date DESC
                LIMIT 1
                FOR UPDATE
            ");
            $curStmt->execute([$authorId]);
            $curActive = $curStmt->fetch();

            $isRenewal = 0;
            if ($curActive) {
                $isRenewal = 1;
                $baseTs = strtotime($curActive['expiry_date']);
                $startDate = $curActive['start_date'] ?: date('Y-m-d H:i:s');
                $expiryDate = date('Y-m-d H:i:s', strtotime('+' . $days . ' days', $baseTs));
                $pdo->prepare("UPDATE author_subscriptions SET status = 'expired' WHERE author_id = ? AND status = 'active'")
                    ->execute([$authorId]);
            } else {
                $startDate = date('Y-m-d H:i:s');
                $expiryDate = date('Y-m-d H:i:s', strtotime('+' . $days . ' days'));
            }

            $subIns = $pdo->prepare("
                INSERT INTO author_subscriptions (author_id, plan_id, status, start_date, expiry_date, is_renewal, admin_remarks, reviewed_at)
                VALUES (?, ?, 'active', ?, ?, ?, 'Activated via Cashfree Payment Gateway (Sandbox)', NOW())
            ");
            $subIns->execute([$authorId, $row['plan_id'], $startDate, $expiryDate, $isRenewal]);
            $subscriptionId = (int)$pdo->lastInsertId();

            $utrRef = 'CF-' . ($bankRef !== '' ? $bankRef : ($cfPayId !== '' ? $cfPayId : $merchantOrderId));
            // Guarantee uniqueness if bank_reference repeats in Cashfree Sandbox simulation
            $dupChk = $pdo->prepare("SELECT id FROM subscription_payments WHERE utr_number = ? LIMIT 1");
            $dupChk->execute([$utrRef]);
            if ($dupChk->fetch()) {
                $utrRef = 'CF-' . $merchantOrderId;
            }

            $pdo->prepare("
                INSERT INTO subscription_payments (subscription_id, author_id, plan_id, amount, utr_number, payment_method, payment_status, payment_date, verified_at)
                VALUES (?, ?, ?, ?, ?, 'cashfree_sandbox', 'approved', NOW(), NOW())
            ")->execute([$subscriptionId, $authorId, $row['plan_id'], $row['order_amount'], $utrRef]);

            $pdo->prepare("
                UPDATE cashfree_subscription_orders
                SET payment_status = 'paid',
                    subscription_id = ?,
                    cf_payment_id = COALESCE(NULLIF(?, ''), cf_payment_id),
                    bank_reference = NULLIF(?, ''),
                    raw_response = ?
                WHERE id = ?
            ")->execute([$subscriptionId, $cfPayId, $bankRef, json_encode(['order' => $cfOrderData, 'payment' => $latestPayment]), $row['id']]);

            $pdo->commit();
            return ['status' => 'PAID', 'message' => 'Subscription activated until ' . date('d M Y', strtotime($expiryDate)) . '!'];
        }

        if (in_array($cfPayStatus, ['FAILED', 'CANCELLED', 'USER_DROPPED'], true) || in_array($cfOrderStatus, ['EXPIRED', 'TERMINATED'], true)) {
            $pdo->prepare("UPDATE cashfree_subscription_orders SET payment_status = 'failed', raw_response = ? WHERE id = ?")
                ->execute([json_encode(['order' => $cfOrderData, 'payment' => $latestPayment]), $row['id']]);
            $pdo->commit();
            return ['status' => 'FAILED', 'message' => 'Subscription payment was not completed. Please try again.'];
        }

        $pdo->commit();
        return ['status' => 'PENDING', 'message' => 'Subscription payment is still pending with Cashfree. Complete payment and click Refresh Status.'];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Fetch and verify an Author Subscription payment directly from Cashfree Sandbox APIs.
 */
function cashfree_sandbox_verify_subscription_payment(PDO $pdo, string $merchantOrderId, int $authorId): array
{
    $chk = $pdo->prepare("SELECT id FROM cashfree_subscription_orders WHERE merchant_order_id = ? AND author_id = ? AND environment = 'sandbox' LIMIT 1");
    $chk->execute([$merchantOrderId, $authorId]);
    if (!$chk->fetch()) {
        throw new RuntimeException('Subscription payment session not found.');
    }

    $ordRes = cashfree_sandbox_http_request('GET', '/orders/' . rawurlencode($merchantOrderId));
    if (!$ordRes['ok']) {
        throw new RuntimeException('Unable to verify subscription status with Cashfree: ' . $ordRes['error']);
    }

    $payRes = cashfree_sandbox_http_request('GET', '/orders/' . rawurlencode($merchantOrderId) . '/payments');
    $paymentsList = ($payRes['ok'] && is_array($payRes['data'])) ? $payRes['data'] : [];
    if (isset($paymentsList['cf_payment_id'])) {
        $paymentsList = [$paymentsList];
    }

    return cashfree_sandbox_apply_subscription_payment_state($pdo, $merchantOrderId, $ordRes['data'], $paymentsList);
}
