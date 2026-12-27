<?php
require_once __DIR__ . '/../includes/init.php';

$user = require_role('admin');
$pdo = get_db();

// Ensure BN_AUTHOR_001..003 vendor mappings exist in author_vendors
foreach ($pdo->query("SELECT id FROM authors ORDER BY id ASC")->fetchAll() as $aRow) {
    cashfree_sandbox_ensure_vendor_row($pdo, (int)$aRow['id']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = trim((string)($_POST['action'] ?? ''));

    try {
        if ($action === 'enable_easy_split') {
            $res = cashfree_sandbox_enable_easy_split($pdo, (int)$user['id']);
            if ($res['ok'] && $res['status'] === 'ACTIVE') {
                $batch = cashfree_sandbox_retry_all_vendors($pdo);
                set_flash('success', 'Easy Split ACTIVE. Auto-onboarded ' . $batch['succeeded'] . '/' . $batch['total'] . ' authors.');
            } else {
                set_flash('warning', 'Easy Split Status: ' . $res['status'] . ' — ' . $res['message']);
            }
        } elseif ($action === 'check_easy_split') {
            $res = cashfree_sandbox_fetch_easy_split_status($pdo, (int)$user['id']);
            if ($res['ok'] && $res['status'] === 'ACTIVE') {
                $batch = cashfree_sandbox_retry_all_vendors($pdo);
                set_flash('success', 'Easy Split ACTIVE. Auto-onboarded ' . $batch['succeeded'] . '/' . $batch['total'] . ' authors.');
            } else {
                set_flash('warning', 'Easy Split Status: ' . $res['status'] . ' — ' . $res['message']);
            }
        } elseif ($action === 'onboard_vendor') {
            $authorId = (int)($_POST['author_id'] ?? 0);
            $res = cashfree_sandbox_onboard_vendor($pdo, $authorId);
            set_flash($res['ok'] ? 'success' : 'danger', $res['message']);
        } elseif ($action === 'retry_all_vendors') {
            $batch = cashfree_sandbox_retry_all_vendors($pdo);
            $lines = [];
            foreach ($batch['results'] as $r) {
                $tag = !empty($r['ok']) ? ('SUCCESS [' . $r['status'] . ']') : ('FAILED [' . $r['message'] . ']');
                $lines[] = $r['vendor_id'] . ' (' . $r['author_name'] . '): ' . $tag;
            }
            $summary = 'Vendor Retry Summary (' . $batch['succeeded'] . '/' . $batch['total'] . ' Active) — ' . implode(' | ', $lines);
            set_flash($batch['ok'] ? 'success' : ($batch['succeeded'] > 0 ? 'warning' : 'danger'), $summary);
        } elseif ($action === 'sync_vendor') {
            $authorId = (int)($_POST['author_id'] ?? 0);
            $res = cashfree_sandbox_sync_vendor($pdo, $authorId);
            set_flash($res['ok'] ? 'success' : 'warning', $res['message']);
        } elseif ($action === 'simulate_settlement') {
            $merchantOrderId = trim((string)($_POST['merchant_order_id'] ?? ''));
            $authorId = (int)($_POST['author_id'] ?? 0);
            $entityStatus = trim((string)($_POST['entity_status'] ?? 'SUCCESS'));
            $errorReason = trim((string)($_POST['error_reason'] ?? ''));
            $res = cashfree_sandbox_simulate_settlement($pdo, $merchantOrderId, $authorId, $entityStatus, (int)$user['id'], $errorReason);
            set_flash('success', 'Simulated settlement ' . $res['entity_status'] . ' (Ref: ' . $res['settlement_ref'] . ') for ' . format_price($res['amount']));
        } elseif ($action === 'create_refund') {
            $orderId = (int)($_POST['order_id'] ?? 0);
            $refundAmount = (float)($_POST['refund_amount'] ?? 0);
            $refundNote = trim((string)($_POST['refund_note'] ?? 'SUCCESS'));
            $res = cashfree_sandbox_create_refund($pdo, $orderId, $refundAmount, $refundNote, (int)$user['id']);
            set_flash('success', 'Cashfree Sandbox Refund created: ' . $res['refund_id'] . ' (Status: ' . $res['refund_status'] . ')');
        } elseif ($action === 'save_sandbox_env') {
            $appId = trim(str_replace(["\r", "\n", '"', "'"], '', (string)($_POST['cashfree_app_id'] ?? '')));
            $secretKey = trim(str_replace(["\r", "\n", '"', "'"], '', (string)($_POST['cashfree_secret_key'] ?? '')));
            $deliveryCharge = max(0.0, round((float)($_POST['cashfree_delivery_charge'] ?? 0), 2));

            if ($appId === '' || $secretKey === '') {
                throw new InvalidArgumentException('Both Sandbox App ID (x-client-id) and Sandbox Secret Key (x-client-secret) are required.');
            }
            if (stripos($secretKey, '_prod_') !== false) {
                throw new InvalidArgumentException('Production keys are blocked here. Enter Cashfree SANDBOX credentials only.');
            }

            $envContent = "# Cashfree Payment Gateway Configuration (Sandbox Only)\n"
                . "CASHFREE_ENV=sandbox\n"
                . "CASHFREE_APP_ID=" . $appId . "\n"
                . "CASHFREE_SECRET_KEY=" . $secretKey . "\n"
                . "CASHFREE_API_VERSION=" . CASHFREE_API_VERSION . "\n"
                . "CASHFREE_DELIVERY_CHARGE=" . number_format($deliveryCharge, 2, '.', '') . "\n"
                . "CASHFREE_PROD_ENABLED=false\n";

            $envPath = dirname(__DIR__) . '/.env';
            if (file_put_contents($envPath, $envContent, LOCK_EX) === false) {
                throw new RuntimeException('Failed to write .env file. Check file permissions.');
            }
            // Auto-check Easy Split & auto-onboard pending authors right after saving keys
            $batch = cashfree_sandbox_retry_all_vendors($pdo);
            if ($batch['ok']) {
                set_flash('success', 'Sandbox credentials saved to .env and all ' . $batch['succeeded'] . '/' . $batch['total'] . ' authors auto-onboarded!');
            } else {
                set_flash('warning', 'Sandbox credentials saved to .env. Auto-onboard completed ' . $batch['succeeded'] . '/' . $batch['total'] . ' authors (check IP whitelist notice below if blocked).');
            }
        } elseif ($action === 'verify_cf_order') {
            $merchantOrderId = trim((string)($_POST['merchant_order_id'] ?? ''));
            $res = cashfree_sandbox_verify_order_payment($pdo, $merchantOrderId, (int)$user['id']);
            set_flash($res['status'] === 'PAID' ? 'success' : 'info', $res['message']);
        }
    } catch (Throwable $e) {
        set_flash('danger', $e->getMessage());
    }

    redirect(url('admin/cashfree.php'));
}

$isConfigured = cashfree_sandbox_is_configured();
// Auto-onboard any PENDING authors once when keys are configured
if ($isConfigured && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $pendingVendorCount = (int)$pdo->query("SELECT COUNT(*) FROM author_vendors WHERE onboarding_status = 'PENDING'")->fetchColumn();
    if ($pendingVendorCount > 0) {
        cashfree_sandbox_retry_all_vendors($pdo);
    }
}
$esConfig = cashfree_sandbox_get_cached_easy_split_status($pdo);
$serverOutboundIp = cashfree_sandbox_detect_outbound_ip();

$vendors = $pdo->query("
    SELECT av.*, a.pen_name, u.email
    FROM author_vendors av
    INNER JOIN authors a ON a.id = av.author_id
    INNER JOIN users u ON u.id = a.user_id
    ORDER BY av.cashfree_vendor_id ASC
")->fetchAll();

$totalTestOrders = (int)$pdo->query("SELECT COUNT(*) FROM cashfree_orders WHERE environment = 'sandbox'")->fetchColumn();
$successTestPays = (int)$pdo->query("SELECT COUNT(*) FROM cashfree_orders co INNER JOIN orders o ON o.id=co.order_id WHERE co.environment='sandbox' AND o.payment_status='paid'")->fetchColumn();
$failedTestPays  = (int)$pdo->query("SELECT COUNT(*) FROM cashfree_orders co INNER JOIN orders o ON o.id=co.order_id WHERE co.environment='sandbox' AND o.payment_status='failed'")->fetchColumn();

$cfOrders = $pdo->query("
    SELECT co.*, o.id AS bn_order_id, o.order_number, o.payment_status, o.order_status AS bn_order_status,
           u.name AS customer_name, u.email AS customer_email
    FROM cashfree_orders co
    INNER JOIN orders o ON o.id = co.order_id
    INNER JOIN users u ON u.id = o.user_id
    WHERE co.environment = 'sandbox'
    ORDER BY co.created_at DESC
")->fetchAll();

$allocations = $pdo->query("
    SELECT va.order_id, o.order_number, o.payment_status, va.author_id, a.pen_name AS author_name, va.cashfree_vendor_id,
           SUM(va.allocated_amount) AS vendor_total, MIN(va.settlement_status) AS settlement_status, MAX(va.settlement_ref) AS settlement_ref
    FROM cashfree_vendor_allocations va
    INNER JOIN orders o ON o.id = va.order_id
    INNER JOIN authors a ON a.id = va.author_id
    WHERE va.environment = 'sandbox'
    GROUP BY va.order_id, va.author_id
    ORDER BY o.created_at DESC
")->fetchAll();

$settlements = $pdo->query("
    SELECT cs.*, o.order_number, a.pen_name AS author_name
    FROM cashfree_settlements cs
    INNER JOIN authors a ON a.id = cs.author_id
    LEFT JOIN orders o ON o.id = cs.order_id
    WHERE cs.environment = 'sandbox'
    ORDER BY cs.created_at DESC
    LIMIT 25
")->fetchAll();

$webhookLogs = $pdo->query("SELECT * FROM cashfree_webhook_logs ORDER BY created_at DESC LIMIT 25")->fetchAll();

$pageTitle = 'Cashfree Sandbox & Easy Split - ' . APP_NAME;
$activeMenu = 'cashfree';
require_once __DIR__ . '/../includes/dashboard_sidebar.php';
?>

<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4">
    <div>
        <div class="d-flex align-items-center gap-2 mb-1">
            <span class="badge bg-info">CASHFREE SANDBOX ONLY</span>
            <span class="badge bg-<?= $esConfig['status'] === 'ACTIVE' ? 'success' : 'warning' ?>">Easy Split: <?= e($esConfig['status']) ?></span>
        </div>
        <h1 class="h4 fw-bold mb-0">Cashfree Sandbox &amp; Easy Split Management</h1>
        <p class="small text-muted mb-0">Official Cashfree Sandbox integration, Easy Split activation, vendor onboarding, settlement simulation, and webhook logs.</p>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <form method="POST" action="<?= e(url('admin/cashfree.php')) ?>">
            <?= csrf_field() ?>
            <button type="submit" name="action" value="check_easy_split" class="btn btn-outline-primary btn-sm">Refresh Easy Split Status</button>
        </form>
        <form method="POST" action="<?= e(url('admin/cashfree.php')) ?>">
            <?= csrf_field() ?>
            <button type="submit" name="action" value="enable_easy_split" class="btn btn-primary btn-sm">Enable Easy Split (Sandbox API)</button>
        </form>
    </div>
</div>

<!-- Sandbox Connection & Easy Split Status -->
<div class="row g-3 mb-4">
    <div class="col-lg-6">
        <div class="bn-form-box h-100">
            <h2 class="h6 fw-semibold mb-2">Sandbox Connection &amp; Environment</h2>
            <div class="small mb-2">
                <strong>Environment:</strong> <code><?= e(CASHFREE_ENV) ?></code> &bull;
                <strong>API Version:</strong> <code><?= e(CASHFREE_API_VERSION) ?></code>
            </div>
            <div class="small mb-2">
                <strong>Connection Status:</strong>
                <?php if ($isConfigured): ?>
                    <span class="badge bg-success">Sandbox Keys Loaded (App ID: <?= e(substr(CASHFREE_APP_ID, 0, 6)) ?>***)</span>
                <?php else: ?>
                    <span class="badge bg-danger">Missing Sandbox Credentials</span>
                <?php endif; ?>
            </div>
            <div class="small mb-2">
                <strong>Production Mode:</strong>
                <span class="badge bg-secondary"><?= cashfree_production_is_authorized() ? 'Authorized' : 'Disabled (Sandbox Only)' ?></span>
                &bull; <strong>Delivery Fee:</strong> <?= e(format_price(CASHFREE_DELIVERY_CHARGE)) ?>
            </div>
            <?php if (!$isConfigured): ?>
                <div class="alert alert-warning small mb-2 mt-2">
                    Enter your Cashfree <strong>Sandbox</strong> API keys below (from Cashfree Merchant Dashboard &rarr; Test/Sandbox &rarr; Developers &rarr; API Keys). Secret keys are stored only in backend <code>.env</code> and never exposed to the browser.
                </div>
            <?php endif; ?>
            <form method="POST" action="<?= e(url('admin/cashfree.php')) ?>" class="row g-2 mt-2 pt-2 border-top" autocomplete="off">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="save_sandbox_env">
                <div class="col-md-5">
                    <label class="form-label small fw-semibold mb-1">Sandbox App ID</label>
                    <input type="text" name="cashfree_app_id" class="form-control form-control-sm" placeholder="TEST..." value="<?= e($isConfigured ? CASHFREE_APP_ID : '') ?>" required>
                </div>
                <div class="col-md-5">
                    <label class="form-label small fw-semibold mb-1">Sandbox Secret Key</label>
                    <input type="password" name="cashfree_secret_key" class="form-control form-control-sm" placeholder="<?= $isConfigured ? 'Enter new key to replace' : 'cfsk_ma_test_...' ?>" value="" required>
                </div>
                <div class="col-md-2">
                    <label class="form-label small fw-semibold mb-1">Delivery (₹)</label>
                    <input type="number" step="0.01" min="0" name="cashfree_delivery_charge" class="form-control form-control-sm" value="<?= e(number_format((float)CASHFREE_DELIVERY_CHARGE, 2, '.', '')) ?>">
                </div>
                <div class="col-12 d-flex justify-content-end">
                    <button type="submit" class="btn btn-dark btn-sm">Save Sandbox Keys to .env</button>
                </div>
            </form>
        </div>
    </div>

    <div class="col-lg-6">
        <div class="bn-form-box h-100">
            <h2 class="h6 fw-semibold mb-2">Easy Split Activation Status (Sandbox API)</h2>
            <div class="mb-2">
                <span class="badge bg-<?= $esConfig['status'] === 'ACTIVE' ? 'success' : ($esConfig['status'] === 'RISK_REJECTED' || $esConfig['status'] === 'API_ERROR' ? 'danger' : 'warning') ?> fs-6">
                    <?= e($esConfig['status']) ?>
                </span>
                <?php if (!empty($esConfig['last_checked_at'])): ?>
                    <span class="small text-muted ms-2">Checked: <?= e(date('d M Y, h:i A', strtotime($esConfig['last_checked_at']))) ?></span>
                <?php endif; ?>
            </div>
            <p class="small text-muted mb-2">
                Only when status is <strong>ACTIVE</strong> are multi-author <code>order_splits</code> allowed (max <?= CASHFREE_MAX_VENDORS_PER_ORDER ?> vendors/order).
                Statuses handled: <code>ACTIVE</code>, <code>HOLD</code>, <code>NOT_ACTIVE</code>, <code>RISK_APPROVAL_PENDING</code>, <code>RISK_REJECTED</code>.
            </p>
            <?php if (!empty($esConfig['last_error'])): ?>
                <div class="alert alert-danger small py-2 mb-0"><?= e($esConfig['last_error']) ?></div>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- Test Order KPIs -->
<div class="row g-3 mb-4">
    <div class="col-sm-4">
        <div class="bn-stat-box">
            <div class="small text-muted">Total Sandbox Orders</div>
            <div class="bn-stat-value"><?= $totalTestOrders ?></div>
        </div>
    </div>
    <div class="col-sm-4">
        <div class="bn-stat-box">
            <div class="small text-muted">Successful Test Payments</div>
            <div class="bn-stat-value"><?= $successTestPays ?></div>
        </div>
    </div>
    <div class="col-sm-4">
        <div class="bn-stat-box">
            <div class="small text-muted">Failed / Unpaid Orders</div>
            <div class="bn-stat-value"><?= $failedTestPays ?></div>
        </div>
    </div>
</div>

<!-- Author Vendor Onboarding -->
<div class="bn-table-wrap mb-4">
    <div class="p-3 border-bottom d-flex justify-content-between align-items-center flex-wrap gap-2">
        <div>
            <h2 class="h6 fw-semibold mb-0">Cashfree Easy Split Author Vendors (Sandbox Test Details Only)</h2>
            <div class="small text-muted">
                Checks existing registration (<code>GET /pg/easy-split/vendors/{id}</code>) before creating (<code>POST /pg/easy-split/vendors</code>).
                <?php if ($serverOutboundIp !== null): ?>
                    &bull; Server Public Outbound IP: <code id="bnOutboundIpText"><?= e($serverOutboundIp) ?></code>
                    <button type="button" class="btn btn-outline-secondary btn-sm py-0 px-2 ms-1" onclick="navigator.clipboard && navigator.clipboard.writeText(document.getElementById('bnOutboundIpText').textContent); this.textContent='Copied';">Copy IP</button>
                <?php endif; ?>
            </div>
        </div>
        <form method="POST" action="<?= e(url('admin/cashfree.php')) ?>">
            <?= csrf_field() ?>
            <button type="submit" name="action" value="retry_all_vendors" class="btn btn-primary btn-sm">
                <i class="bi bi-arrow-repeat me-1"></i>Verify &amp; Auto-Onboard All Authors
            </button>
        </form>
    </div>
    <?php
        $hasWhitelistErr = false;
        foreach ($vendors as $vr) {
            if ($vr['onboarding_status'] === 'API_ERROR' && stripos((string)$vr['last_api_response'], 'whitelist') !== false) {
                $hasWhitelistErr = true;
                break;
            }
        }
    ?>
    <?php if ($hasWhitelistErr): ?>
        <div class="alert alert-warning small m-3 mb-0">
            <strong>Cashfree IP Whitelist Notice (Easy Split Vendor API):</strong>
            Cashfree requires individual static public IPv4 addresses (no CIDR ranges, and cannot be disabled on Vendor/Easy Split endpoints) under <strong>Cashfree Dashboard &rarr; Payment Gateway &rarr; Developers &rarr; IP Whitelisting</strong>.
            Your connection may be using a rotating ISP/mobile IP<?= $serverOutboundIp ? ' (current: <code>' . e($serverOutboundIp) . '</code>)' : '' ?> that changes between requests.
            <br><strong>Important:</strong> Standard <strong>Customer Cashfree Checkout (<code>/pg/orders</code> &amp; UPI QR)</strong> still works right now without IP whitelisting! For Vendor Auto-Onboarding &amp; Easy Split API calls, connect via a static-IP network (or whitelist your current static IP above, wait 10s, and click <strong>Verify &amp; Auto-Onboard All Authors</strong>).
        </div>
    <?php endif; ?>
    <div class="table-responsive">
        <table class="table align-middle">
            <thead>
                <tr>
                    <th>Author ID</th>
                    <th>Author</th>
                    <th>Cashfree Vendor ID</th>
                    <th>Onboarding Status</th>
                    <th>Test Settlement Config</th>
                    <th>Created</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($vendors as $v): ?>
                    <tr>
                        <td class="small">#<?= (int)$v['author_id'] ?></td>
                        <td class="small">
                            <div class="fw-semibold"><?= e($v['pen_name']) ?></div>
                            <div class="text-muted"><?= e($v['email']) ?></div>
                        </td>
                        <td><code><?= e($v['cashfree_vendor_id']) ?></code></td>
                        <td>
                            <span class="badge bg-<?= $v['onboarding_status'] === 'ACTIVE' ? 'success' : ($v['onboarding_status'] === 'API_ERROR' ? 'danger' : 'warning') ?>">
                                <?= e($v['onboarding_status']) ?>
                            </span>
                            <?php if ($v['onboarding_status'] === 'API_ERROR' && !empty($v['last_api_response'])): ?>
                                <?php $shortErr = trim(explode('|', (string)$v['last_api_response'], 2)[0]); ?>
                                <div class="small text-danger mt-1" style="max-width:260px; white-space:normal;"><?= e($shortErr) ?></div>
                            <?php endif; ?>
                        </td>
                        <td class="small"><code>success@upi</code> (Sandbox Test)</td>
                        <td class="small text-muted"><?= e(date('d M Y', strtotime($v['created_at']))) ?></td>
                        <td class="text-nowrap">
                            <form method="POST" action="<?= e(url('admin/cashfree.php')) ?>" class="d-inline">
                                <?= csrf_field() ?>
                                <input type="hidden" name="author_id" value="<?= (int)$v['author_id'] ?>">
                                <button type="submit" name="action" value="onboard_vendor" class="btn btn-primary btn-sm">Onboard</button>
                                <button type="submit" name="action" value="sync_vendor" class="btn btn-outline-secondary btn-sm">Sync</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Vendor-Wise Allocations & Settlement Simulation -->
<div class="bn-table-wrap mb-4">
    <div class="p-3 border-bottom d-flex justify-content-between align-items-center">
        <h2 class="h6 fw-semibold mb-0">Vendor-Wise Order Allocations &amp; Settlement Simulation</h2>
        <span class="small text-muted"><code>POST /pg/simulate/settlement/vendor</code></span>
    </div>
    <div class="table-responsive">
        <table class="table align-middle">
            <thead>
                <tr>
                    <th>Order #</th>
                    <th>Vendor / Author</th>
                    <th>Allocated</th>
                    <th>Order Payment</th>
                    <th>Settlement Status</th>
                    <th>Simulate Settlement (Sandbox API)</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($allocations): ?>
                    <?php foreach ($allocations as $al): ?>
                        <tr>
                            <td class="small fw-semibold">#<?= e($al['order_number']) ?></td>
                            <td class="small">
                                <div class="fw-semibold"><?= e($al['author_name']) ?></div>
                                <code><?= e($al['cashfree_vendor_id']) ?></code>
                            </td>
                            <td class="fw-bold"><?= e(format_price($al['vendor_total'])) ?></td>
                            <td><span class="badge bg-<?= e(status_badge_class($al['payment_status'])) ?>"><?= e(ucfirst($al['payment_status'])) ?></span></td>
                            <td>
                                <span class="badge bg-<?= e(status_badge_class($al['settlement_status'])) ?>"><?= e(ucfirst($al['settlement_status'])) ?></span>
                                <?php if (!empty($al['settlement_ref'])): ?>
                                    <div class="small mt-1"><code><?= e($al['settlement_ref']) ?></code></div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($al['payment_status'] === 'paid'): ?>
                                    <form method="POST" action="<?= e(url('admin/cashfree.php')) ?>" class="d-flex flex-wrap gap-1">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="simulate_settlement">
                                        <input type="hidden" name="merchant_order_id" value="<?= e($al['order_number']) ?>">
                                        <input type="hidden" name="author_id" value="<?= (int)$al['author_id'] ?>">
                                        <button type="submit" name="entity_status" value="INITIATED" class="btn btn-outline-primary btn-sm">Initiated</button>
                                        <button type="submit" name="entity_status" value="SUCCESS" class="btn btn-success btn-sm">Success</button>
                                        <button type="submit" name="entity_status" value="FAILED" class="btn btn-outline-danger btn-sm">Failed</button>
                                    </form>
                                <?php else: ?>
                                    <span class="small text-muted">Requires PAID order</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr><td colspan="6" class="text-center text-muted py-4">No Cashfree Sandbox allocations yet.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Sandbox Orders & Refund Controls -->
<div class="bn-table-wrap mb-4">
    <div class="p-3 border-bottom">
        <h2 class="h6 fw-semibold mb-0">Cashfree Sandbox Orders &amp; Refund Simulation</h2>
    </div>
    <div class="table-responsive">
        <table class="table align-middle">
            <thead>
                <tr>
                    <th>Order #</th>
                    <th>Customer</th>
                    <th>CF Order / Payment</th>
                    <th>Amount</th>
                    <th>Status</th>
                    <th>Verify / Refund (Sandbox API)</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($cfOrders): ?>
                    <?php foreach ($cfOrders as $co): ?>
                        <tr>
                            <td class="small fw-semibold">#<?= e($co['merchant_order_id']) ?></td>
                            <td class="small">
                                <div><?= e($co['customer_name']) ?></div>
                                <div class="text-muted"><?= e($co['customer_email']) ?></div>
                            </td>
                            <td class="small">
                                <div>Order: <code><?= e($co['cf_order_id'] ?: '-') ?></code></div>
                                <div>Pay: <code><?= e($co['cf_payment_id'] ?: '-') ?></code></div>
                            </td>
                            <td class="fw-bold"><?= e(format_price($co['order_amount'])) ?></td>
                            <td><span class="badge bg-<?= e(status_badge_class($co['payment_status'])) ?>"><?= e(ucfirst($co['payment_status'])) ?></span></td>
                            <td>
                                <div class="d-flex flex-wrap gap-1">
                                    <form method="POST" action="<?= e(url('admin/cashfree.php')) ?>">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="merchant_order_id" value="<?= e($co['merchant_order_id']) ?>">
                                        <button type="submit" name="action" value="verify_cf_order" class="btn btn-outline-primary btn-sm">Verify</button>
                                    </form>
                                    <?php if ($co['payment_status'] === 'paid'): ?>
                                        <form method="POST" action="<?= e(url('admin/cashfree.php')) ?>" class="d-flex gap-1">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="create_refund">
                                            <input type="hidden" name="order_id" value="<?= (int)$co['bn_order_id'] ?>">
                                            <input type="hidden" name="refund_amount" value="<?= e((string)$co['order_amount']) ?>">
                                            <button type="submit" name="refund_note" value="SUCCESS" class="btn btn-outline-danger btn-sm">Refund (SUCCESS)</button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr><td colspan="6" class="text-center text-muted py-4">No Cashfree Sandbox orders placed yet.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Webhook Event Logs -->
<div class="bn-table-wrap">
    <div class="p-3 border-bottom d-flex justify-content-between align-items-center">
        <h2 class="h6 fw-semibold mb-0">Webhook Event Logs</h2>
        <span class="small text-muted">Endpoint: <code><?= e(url('cashfree_webhook.php')) ?></code></span>
    </div>
    <div class="table-responsive">
        <table class="table align-middle">
            <thead>
                <tr>
                    <th>Event ID</th>
                    <th>Type</th>
                    <th>Order #</th>
                    <th>Signature</th>
                    <th>Processing Note</th>
                    <th>Time</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($webhookLogs): ?>
                    <?php foreach ($webhookLogs as $wl): ?>
                        <tr>
                            <td class="small"><code><?= e($wl['event_id']) ?></code></td>
                            <td class="small fw-semibold"><?= e($wl['event_type']) ?></td>
                            <td class="small"><?= e($wl['merchant_order_id'] ?: '-') ?></td>
                            <td>
                                <span class="badge bg-<?= (int)$wl['signature_valid'] === 1 ? 'success' : 'danger' ?>">
                                    <?= (int)$wl['signature_valid'] === 1 ? 'Verified' : 'Invalid' ?>
                                </span>
                            </td>
                            <td class="small text-muted"><?= e($wl['processing_note'] ?: '-') ?></td>
                            <td class="small text-muted"><?= e(date('d M Y, h:i A', strtotime($wl['created_at']))) ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr><td colspan="6" class="text-center text-muted py-4">No webhook events logged yet.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/dashboard_footer.php'; ?>
