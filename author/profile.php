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

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $name = trim((string)($_POST['name'] ?? ''));
    $penName = trim((string)($_POST['pen_name'] ?? ''));
    $phone = trim((string)($_POST['phone'] ?? ''));
    $qualification = trim((string)($_POST['qualification'] ?? ''));
    $website = trim((string)($_POST['website'] ?? ''));
    $upiId = trim((string)($_POST['upi_id'] ?? ''));
    $bankDetails = trim((string)($_POST['bank_details'] ?? ''));
    $bio = trim((string)($_POST['bio'] ?? ''));

    if ($name === '' || $penName === '') {
        set_flash('danger', 'Full name and Pen name are required.');
    } else {
        $pdo->beginTransaction();
        try {
            $uStmt = $pdo->prepare("UPDATE users SET name = ?, phone = ? WHERE id = ?");
            $uStmt->execute([$name, $phone ?: null, $user['id']]);

            $aStmt = $pdo->prepare("
                UPDATE authors
                SET pen_name = ?, bio = ?, qualification = ?, website = ?, upi_id = ?, bank_details = ?
                WHERE id = ?
            ");
            $aStmt->execute([
                $penName,
                $bio ?: null,
                $qualification ?: null,
                $website ?: null,
                $upiId ?: null,
                $bankDetails ?: null,
                $author['id'],
            ]);

            $pdo->commit();
            $_SESSION['user_name'] = $name;
            set_flash('success', 'Author profile & payout details updated successfully.');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            set_flash('danger', 'Could not update profile.');
        }
    }
    redirect(url('author/profile.php'));
}

$pageTitle = 'Author Profile & Payout Details - ' . APP_NAME;
$activeMenu = 'profile';
require_once __DIR__ . '/../includes/dashboard_sidebar.php';
?>

<div class="mb-4">
    <h1 class="h4 fw-bold mb-0">Author Profile &amp; Payout Details</h1>
    <p class="small text-muted mb-0">BookNest takes 0% commission. Keep your author bio, UPI ID, and bank details up to date.</p>
</div>

<div class="row g-4">
    <div class="col-lg-8">
        <div class="bn-form-box">
            <form method="POST" action="<?= e(url('author/profile.php')) ?>">
                <?= csrf_field() ?>
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold">Account Name *</label>
                        <input type="text" name="name" class="form-control" value="<?= e($user['name']) ?>" required>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold">Author / Pen Name *</label>
                        <input type="text" name="pen_name" class="form-control" value="<?= e($author['pen_name']) ?>" required>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold">Email</label>
                        <input type="email" class="form-control" value="<?= e($user['email']) ?>" disabled>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold">Phone</label>
                        <input type="text" name="phone" class="form-control" value="<?= e($user['phone'] ?? '') ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold">Qualification</label>
                        <input type="text" name="qualification" class="form-control" value="<?= e($author['qualification'] ?? '') ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold">Website / Portfolio URL</label>
                        <input type="url" name="website" class="form-control" placeholder="https://" value="<?= e($author['website'] ?? '') ?>">
                    </div>

                    <div class="col-12 pt-2 border-top">
                        <h2 class="h6 fw-semibold mb-2">Direct Customer Payment Details (0% Commission)</h2>
                    </div>

                    <div class="col-12">
                        <label class="form-label small fw-semibold">Your UPI ID (for Direct Customer / Settlement Reference)</label>
                        <input type="text" name="upi_id" class="form-control" placeholder="e.g., yourname@upi" value="<?= e($author['upi_id'] ?? '') ?>">
                    </div>
                    <div class="col-12">
                        <label class="form-label small fw-semibold">Your Bank Account Details (for IMPS / NEFT / NetBanking)</label>
                        <input type="text" name="bank_details" class="form-control" placeholder="e.g., SBI - A/C 12345678901 - IFSC SBIN0000123" value="<?= e($author['bank_details'] ?? '') ?>">
                    </div>
                    <div class="col-12">
                        <label class="form-label small fw-semibold">Author Biography</label>
                        <textarea name="bio" rows="4" class="form-control"><?= e($author['bio'] ?? '') ?></textarea>
                    </div>
                </div>

                <div class="d-flex justify-content-between align-items-center mt-4">
                    <span class="small text-muted">
                        Account Verification: <strong><?= (int)$author['verified'] === 1 ? 'Verified Author' : 'Verification Pending' ?></strong>
                    </span>
                    <button type="submit" class="btn btn-primary btn-sm px-4">Save Profile &amp; Payout Details</button>
                </div>
            </form>
        </div>
    </div>

    <div class="col-lg-4">
        <div class="bn-form-box">
            <h2 class="h6 fw-semibold mb-2">Payout &amp; Account Summary</h2>
            <p class="small text-muted mb-3">BookNest charges <strong>0% sales commission</strong>. Book earnings from Demo Checkout are allocated automatically to your Author Ledger.</p>
            <div class="small mb-2"><strong>Pen Name:</strong> <?= e($author['pen_name']) ?></div>
            <div class="small mb-2"><strong>UPI ID:</strong> <code><?= e($author['upi_id'] ?: 'Not set') ?></code></div>
            <div class="small mb-3"><strong>Bank Details:</strong> <span class="text-muted"><?= e($author['bank_details'] ?: 'Not set') ?></span></div>
            <a href="<?= e(url('author/dashboard.php#demoEarningsSection')) ?>" class="btn btn-outline-primary btn-sm w-100">
                <i class="bi bi-wallet2 me-1"></i>View Demo Earnings &amp; Withdrawals
            </a>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/dashboard_footer.php'; ?>
