<?php
require_once __DIR__ . '/../includes/init.php';

$user = require_role('author');
$pdo = get_db();

$author = get_author_by_user($pdo, (int)$user['id']);
if (!$author) {
    $pdo->prepare("INSERT INTO authors (user_id, pen_name) VALUES (?, ?)")
        ->execute([$user['id'], $user['name']]);
    $author = get_author_by_user($pdo, (int)$user['id']);
}
$authorId = (int)$author['id'];

sync_expired_subscriptions($pdo);
$activeSub = get_active_subscription($pdo, $authorId);
$pendingSub = get_pending_subscription($pdo, $authorId);
$latestSub = get_latest_subscription($pdo, $authorId);
$plans = $pdo->query("SELECT * FROM subscription_plans WHERE is_active = 1 ORDER BY price ASC")->fetchAll();

$errors = [];
$selectedPlanId = (int)($_POST['plan_id'] ?? ($plans[0]['id'] ?? 0));
$enteredUtr = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['pay_subscription_cashfree'])) {
    verify_csrf();
    $planId = (int)($_POST['plan_id'] ?? 0);
    try {
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
        $baseAppUrl = $scheme . '://' . $host . BASE_URL;
        $cfSubRes = cashfree_sandbox_create_subscription_order($pdo, $user, $authorId, $planId, $baseAppUrl);
        redirect(url('author/subscription_pay.php?order_id=' . urlencode($cfSubRes['merchant_order_id'])));
    } catch (Throwable $e) {
        $errors[] = $e->getMessage();
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_subscription_payment'])) {
    verify_csrf();

    if ($pendingSub) {
        $errors[] = 'You already have a pending subscription payment awaiting Admin verification.';
    }

    $planStmt = $pdo->prepare("SELECT * FROM subscription_plans WHERE id = ? AND is_active = 1 LIMIT 1");
    $planStmt->execute([$selectedPlanId]);
    $plan = $planStmt->fetch();
    if (!$plan) {
        $errors[] = 'Please select an available subscription plan.';
    }

    $enteredUtr = normalize_utr((string)($_POST['utr_number'] ?? ''));
    // Validate UPI UTR (12 digits numeric or 10-20 char UPI ref)
    $utrCheck = validate_utr_by_method($enteredUtr, 'upi');
    if (!$utrCheck['ok']) {
        $errors[] = $utrCheck['error'];
    }

    // Validate compulsory screenshot
    $scResult = validate_and_analyze_screenshot($_FILES['payment_screenshot'] ?? []);
    if (!$scResult['ok']) {
        $errors[] = $scResult['error'];
    }

    // Prevent duplicate UTR across subscription payments AND customer payments
    if (!$errors) {
        $dupSub = $pdo->prepare("SELECT id FROM subscription_payments WHERE utr_number = ? LIMIT 1");
        $dupSub->execute([$enteredUtr]);
        $dupCust = $pdo->prepare("SELECT id FROM payments WHERE utr_number = ? LIMIT 1");
        $dupCust->execute([$enteredUtr]);
        if ($dupSub->fetch() || $dupCust->fetch()) {
            $errors[] = 'Duplicate UTR detected: "' . $enteredUtr . '" has already been used.';
        }
    }

    // Prevent duplicate screenshot reuse
    if (!$errors) {
        $dupProof = $pdo->prepare("SELECT id FROM subscription_payment_proofs WHERE screenshot_sha256 = ? LIMIT 1");
        $dupProof->execute([$scResult['sha256']]);
        if ($dupProof->fetch()) {
            $errors[] = 'This payment screenshot has already been uploaded. Please upload a genuine screenshot for this payment.';
        }
    }

    if (!$errors) {
        $savedFile = null;
        try {
            $pdo->beginTransaction();

            $savedFile = save_subscription_proof_file($_FILES['payment_screenshot']['tmp_name'], $scResult['ext']);
            $isRenewal = $activeSub ? 1 : 0;

            $subIns = $pdo->prepare("
                INSERT INTO author_subscriptions (author_id, plan_id, status, is_renewal)
                VALUES (?, ?, 'pending', ?)
            ");
            $subIns->execute([$authorId, $plan['id'], $isRenewal]);
            $subscriptionId = (int)$pdo->lastInsertId();

            $payIns = $pdo->prepare("
                INSERT INTO subscription_payments (subscription_id, author_id, plan_id, amount, utr_number, payment_method, payment_status, payment_date)
                VALUES (?, ?, ?, ?, ?, 'upi_qr', 'pending', NOW())
            ");
            $payIns->execute([
                $subscriptionId,
                $authorId,
                $plan['id'],
                (float)$plan['price'],
                $enteredUtr,
            ]);
            $subPaymentId = (int)$pdo->lastInsertId();

            $proofIns = $pdo->prepare("
                INSERT INTO subscription_payment_proofs (subscription_payment_id, author_id, screenshot_path, screenshot_sha256, file_size, mime_type)
                VALUES (?, ?, ?, ?, ?, ?)
            ");
            $proofIns->execute([
                $subPaymentId,
                $authorId,
                $savedFile,
                $scResult['sha256'],
                (int)($_FILES['payment_screenshot']['size'] ?? 0),
                $scResult['mime'],
            ]);

            $pdo->commit();
            set_flash('success', 'Subscription payment proof (UTR: ' . $enteredUtr . ') submitted with Pending status. Admin will verify the bank transaction and activate your plan.');
            redirect(url('author/subscription.php'));
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($savedFile && is_file(UPLOAD_SUBSCRIPTION_PROOFS_PATH . '/' . $savedFile)) {
                @unlink(UPLOAD_SUBSCRIPTION_PROOFS_PATH . '/' . $savedFile);
            }
            if ($e->getCode() === '23000') {
                $errors[] = 'Duplicate UTR or screenshot detected. Please use a unique UTR and screenshot.';
            } else {
                $errors[] = 'Could not submit subscription payment proof. Please try again.';
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($savedFile && is_file(UPLOAD_SUBSCRIPTION_PROOFS_PATH . '/' . $savedFile)) {
                @unlink(UPLOAD_SUBSCRIPTION_PROOFS_PATH . '/' . $savedFile);
            }
            $errors[] = $e->getMessage();
        }
    }
}

// Fetch author's subscription payment history
$historyStmt = $pdo->prepare("
    SELECT sp.*, p.name AS plan_name, p.duration_days,
           s.status AS subscription_status, s.start_date, s.expiry_date
    FROM subscription_payments sp
    INNER JOIN subscription_plans p ON p.id = sp.plan_id
    INNER JOIN author_subscriptions s ON s.id = sp.subscription_id
    WHERE sp.author_id = ?
    ORDER BY sp.created_at DESC
");
$historyStmt->execute([$authorId]);
$paymentHistory = $historyStmt->fetchAll();

$remainingDays = $activeSub ? get_subscription_remaining_days($activeSub['expiry_date']) : 0;

$pageTitle = 'Author Subscription - ' . APP_NAME;
$activeMenu = 'subscription';
require_once __DIR__ . '/../includes/dashboard_sidebar.php';
?>

<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4">
    <div>
        <h1 class="h4 fw-bold mb-0">Author Subscription</h1>
        <p class="small text-muted mb-0">BookNest charges <strong>0% commission</strong> on your book sales. Subscribe to publish and sell books.</p>
    </div>
    <?php if ($activeSub): ?>
        <a href="<?= e(url('author/submit_book.php')) ?>" class="btn btn-primary btn-sm">
            <i class="bi bi-plus-lg me-1"></i>Submit New Book
        </a>
    <?php endif; ?>
</div>

<?php if ($activeSub && $remainingDays <= 7): ?>
    <div class="alert alert-warning small">
        <strong><i class="bi bi-bell me-1"></i>Renewal Reminder:</strong>
        Your subscription expires in <strong><?= $remainingDays ?> <?= $remainingDays === 1 ? 'day' : 'days' ?></strong> (<?= e(date('d M Y', strtotime($activeSub['expiry_date']))) ?>). Renew below to keep uninterrupted publishing access.
    </div>
<?php endif; ?>

<!-- Current Subscription Status Card -->
<div class="bn-form-box mb-4">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 pb-3 border-bottom mb-3">
        <h2 class="h6 fw-semibold mb-0">Current Subscription Status</h2>
        <?php if ($latestSub): ?>
            <?php
            $st = $latestSub['status'];
            $badgeStyle = $st === 'active' ? 'success' : ($st === 'pending' ? 'warning text-dark' : ($st === 'suspended' ? 'dark' : 'danger'));
            ?>
            <span class="badge bg-<?= $badgeStyle ?> fs-6 px-3 py-1"><?= e(ucfirst($st)) ?></span>
        <?php else: ?>
            <span class="badge bg-danger fs-6 px-3 py-1">No Active Plan</span>
        <?php endif; ?>
    </div>

    <?php if ($latestSub): ?>
        <div class="row g-3 small">
            <div class="col-sm-6 col-md-2">
                <div class="text-muted">Current Plan</div>
                <div class="fw-semibold"><?= e($latestSub['plan_name']) ?></div>
            </div>
            <div class="col-sm-6 col-md-2">
                <div class="text-muted">Price</div>
                <div class="fw-semibold"><?= e(format_price($latestSub['plan_price'])) ?></div>
            </div>
            <div class="col-sm-6 col-md-3">
                <div class="text-muted">Start Date</div>
                <div class="fw-semibold"><?= !empty($latestSub['start_date']) ? e(date('d M Y, H:i', strtotime($latestSub['start_date']))) : 'Awaiting Activation' ?></div>
            </div>
            <div class="col-sm-6 col-md-3">
                <div class="text-muted">Expiry Date</div>
                <div class="fw-semibold"><?= !empty($latestSub['expiry_date']) ? e(date('d M Y, H:i', strtotime($latestSub['expiry_date']))) : '-' ?></div>
            </div>
            <div class="col-sm-6 col-md-2">
                <div class="text-muted">Remaining Days</div>
                <div class="fw-bold <?= $remainingDays > 7 ? 'text-success' : ($remainingDays > 0 ? 'text-primary' : 'text-danger') ?>">
                    <?= $activeSub ? $remainingDays . ' days' : '0 days' ?>
                </div>
            </div>
        </div>

        <?php if ($latestSub['status'] === 'rejected' && !empty($latestSub['rejection_reason'])): ?>
            <div class="alert alert-danger small mt-3 mb-0">
                <strong>Rejection Reason:</strong> <?= e($latestSub['rejection_reason']) ?>
            </div>
        <?php endif; ?>
    <?php else: ?>
        <p class="small text-muted mb-0">You have not subscribed to a publishing plan yet. Choose a plan below and pay via BookNest's UPI QR code to activate your author account.</p>
    <?php endif; ?>
</div>

<?php if ($errors): ?>
    <div class="alert alert-danger small">
        <ul class="mb-0 ps-3">
            <?php foreach ($errors as $err): ?>
                <li><?= e($err) ?></li>
            <?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>

<!-- Subscription Plan Selection & Cashfree / Manual UPI Payment -->
<div id="renewSection" class="bn-form-box mb-4">
    <h2 class="h6 fw-semibold mb-1">
        <?= $activeSub ? 'Renew / Extend Subscription' : 'Choose Subscription Plan & Pay' ?>
    </h2>
    <p class="small text-muted mb-3">
        Pay directly through <strong>Cashfree Payment Gateway</strong> for instant subscription activation, or use BookNest's manual UPI QR proof below.
    </p>

    <?php if ($pendingSub): ?>
        <div class="alert alert-warning small mb-0">
            <strong>Pending Verification:</strong> You already submitted payment proof for <strong><?= e($pendingSub['plan_name']) ?></strong> (<?= e(format_price($pendingSub['paid_amount'])) ?>, UTR: <code><?= e($pendingSub['utr_number']) ?></code>) on <?= e(date('d M Y, H:i', strtotime($pendingSub['payment_date']))) ?>. Please wait for Admin approval.
        </div>
    <?php elseif ($plans): ?>
        <div class="row g-4 align-items-start">
            <div class="col-lg-8">
                <form method="POST" action="<?= e(url('author/subscription.php')) ?>" id="cfSubPlanForm">
                    <?= csrf_field() ?>
                    <input type="hidden" name="pay_subscription_cashfree" value="1">

                    <label class="form-label small fw-semibold">1. Select a Plan *</label>
                    <div class="row g-2 mb-3">
                        <?php foreach ($plans as $idx => $p): ?>
                            <?php $checked = ($selectedPlanId > 0 ? $selectedPlanId === (int)$p['id'] : $idx === 0); ?>
                            <div class="col-md-4">
                                <label class="bn-format-option d-block h-100 <?= $checked ? 'selected' : '' ?>">
                                    <div class="d-flex align-items-center justify-content-between mb-1">
                                        <input type="radio"
                                               name="plan_id"
                                               value="<?= (int)$p['id'] ?>"
                                               data-plan-name="<?= e($p['name']) ?>"
                                               data-plan-price="<?= e(format_price($p['price'])) ?>"
                                               class="form-check-input sub-plan-radio me-2"
                                               <?= $checked ? 'checked' : '' ?>>
                                        <span class="fw-bold"><?= e(format_price($p['price'])) ?></span>
                                    </div>
                                    <div class="fw-semibold small"><?= e($p['name']) ?></div>
                                    <div class="text-muted" style="font-size: 0.78rem;"><?= (int)$p['duration_days'] ?> days validity</div>
                                </label>
                            </div>
                        <?php endforeach; ?>
                    </div>

                    <?php if (cashfree_sandbox_is_configured()): ?>
                        <button type="submit" id="subCashfreePayBtn" class="btn btn-primary px-4 py-2 fw-semibold">
                            <i class="bi bi-lock-fill me-2"></i>Pay <?= e(format_price($plans[0]['price'])) ?> via Cashfree
                        </button>
                    <?php else: ?>
                        <div class="alert alert-warning small">Cashfree Sandbox credentials are not configured in <code>.env</code>. Use manual UPI proof below or ask Admin to configure Cashfree.</div>
                    <?php endif; ?>
                </form>

                <details class="mt-4 pt-3 border-top">
                    <summary class="small fw-semibold text-muted" style="cursor: pointer;">Alternative: Manual BookNest UPI QR + Screenshot Proof (Admin Verified)</summary>
                    <form method="POST" action="<?= e(url('author/subscription.php')) ?>" enctype="multipart/form-data" class="mt-3">
                        <?= csrf_field() ?>
                        <input type="hidden" name="submit_subscription_payment" value="1">
                        <div class="mb-3">
                            <label for="manualSubPlanSelect" class="form-label small fw-semibold">Plan *</label>
                            <select id="manualSubPlanSelect" name="plan_id" class="form-select form-select-sm">
                                <?php foreach ($plans as $p): ?>
                                    <option value="<?= (int)$p['id'] ?>" <?= $selectedPlanId === (int)$p['id'] ? 'selected' : '' ?>>
                                        <?= e($p['name']) ?> &mdash; <?= e(format_price($p['price'])) ?> (<?= (int)$p['duration_days'] ?> days)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="mb-3">
                            <label for="subUtrInput" class="form-label small fw-semibold">UTR / UPI Reference Number (12 digits) *</label>
                            <input type="text" id="subUtrInput" name="utr_number" class="form-control"
                                   placeholder="e.g., 412345678901" value="<?= e($enteredUtr) ?>" required>
                            <div class="form-text">Mandatory. Duplicate UTR numbers are blocked across the platform.</div>
                        </div>

                        <div class="mb-3">
                            <label for="subScreenshotInput" class="form-label small fw-semibold">Upload Payment Screenshot (JPG, PNG, WEBP — max 5 MB) *</label>
                            <input type="file" id="subScreenshotInput" name="payment_screenshot" class="form-control"
                                   accept=".jpg,.jpeg,.png,.webp" required>
                            <div class="form-text">Mandatory. Stored securely for Admin verification against actual bank transactions.</div>
                        </div>

                        <button type="submit" class="btn btn-outline-primary btn-sm px-3">
                            <i class="bi bi-upload me-1"></i>Submit Manual Payment Proof
                        </button>
                    </form>
                </details>
            </div>

            <div class="col-lg-4">
                <div class="p-3 rounded bg-subtle-blue border text-center">
                    <div class="small fw-semibold mb-1">Selected Plan Summary</div>
                    <div class="small text-muted mb-2">
                        <strong id="selectedPlanLabel"><?= e($plans[0]['name']) ?></strong> &bull;
                        Payable: <strong id="selectedPlanPriceLabel" class="text-navy"><?= e(format_price($plans[0]['price'])) ?></strong>
                    </div>
                    <div class="small text-success fw-semibold mb-2">
                        <i class="bi bi-check-circle me-1"></i>0% Sales Commission on Books
                    </div>
                    <details class="text-start mt-2">
                        <summary class="small text-muted" style="cursor: pointer;">Show Manual BookNest UPI QR</summary>
                        <div class="text-center mt-2">
                            <img src="<?= e(url('assets/img/booknest-upi-qr.png')) ?>" alt="BookNest Subscription UPI QR"
                                 style="max-width: 180px; border-radius: 6px; border: 1px solid #C5DDF5;">
                            <div class="small mt-2">
                                <strong>UPI ID:</strong> <code><?= e(BOOKNEST_SUBSCRIPTION_UPI_ID) ?></code>
                            </div>
                        </div>
                    </details>
                </div>
            </div>
        </div>
    <?php else: ?>
        <div class="alert alert-info small mb-0">No subscription plans are currently available. Please contact Admin.</div>
    <?php endif; ?>
</div>

<!-- Subscription Payment History -->
<div class="bn-table-wrap">
    <div class="p-3 border-bottom">
        <h2 class="h6 fw-semibold mb-0">Subscription Payment History</h2>
    </div>
    <div class="table-responsive">
        <table class="table align-middle">
            <thead>
                <tr>
                    <th>Plan</th>
                    <th>Amount</th>
                    <th>UTR</th>
                    <th>Payment Date</th>
                    <th>Validity</th>
                    <th>Status</th>
                    <th>Proof</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($paymentHistory): ?>
                    <?php foreach ($paymentHistory as $ph): ?>
                        <tr>
                            <td class="fw-semibold"><?= e($ph['plan_name']) ?></td>
                            <td><?= e(format_price($ph['amount'])) ?></td>
                            <td><code><?= e($ph['utr_number']) ?></code></td>
                            <td class="small text-muted"><?= e(date('d M Y, H:i', strtotime($ph['payment_date']))) ?></td>
                            <td class="small">
                                <?php if (!empty($ph['start_date']) && !empty($ph['expiry_date'])): ?>
                                    <?= e(date('d M Y', strtotime($ph['start_date']))) ?> &ndash; <?= e(date('d M Y', strtotime($ph['expiry_date']))) ?>
                                <?php else: ?>
                                    <span class="text-muted">-</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <span class="badge bg-<?= e(status_badge_class($ph['payment_status'])) ?>">
                                    <?= e(ucfirst($ph['payment_status'])) ?>
                                </span>
                                <?php if (!empty($ph['rejection_reason'])): ?>
                                    <div class="small text-danger mt-1"><?= e($ph['rejection_reason']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if (($ph['payment_method'] ?? '') === 'cashfree_sandbox'): ?>
                                    <span class="badge bg-info">Cashfree</span>
                                <?php else: ?>
                                    <a href="<?= e(url('view_subscription_proof.php?payment_id=' . (int)$ph['id'])) ?>" target="_blank" class="btn btn-outline-primary btn-sm">
                                        View Proof
                                    </a>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr><td colspan="7" class="text-center text-muted py-4">No subscription payments submitted yet.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/dashboard_footer.php'; ?>
