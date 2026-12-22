<?php
require_once __DIR__ . '/../includes/init.php';

$user = require_role('customer');
$pdo = get_db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    if (isset($_POST['update_profile'])) {
        $name = trim((string)($_POST['name'] ?? ''));
        $phone = trim((string)($_POST['phone'] ?? ''));
        $address = trim((string)($_POST['address'] ?? ''));
        $city = trim((string)($_POST['city'] ?? ''));
        $state = trim((string)($_POST['state'] ?? ''));
        $pincode = trim((string)($_POST['pincode'] ?? ''));

        if ($name === '') {
            set_flash('danger', 'Name cannot be empty.');
        } else {
            $stmt = $pdo->prepare("
                UPDATE users
                SET name = ?, phone = ?, address = ?, city = ?, state = ?, pincode = ?
                WHERE id = ?
            ");
            $stmt->execute([$name, $phone ?: null, $address ?: null, $city ?: null, $state ?: null, $pincode ?: null, $user['id']]);
            $_SESSION['user_name'] = $name;
            set_flash('success', 'Profile updated successfully.');
        }
        redirect(url('customer/profile.php'));
    }

    if (isset($_POST['change_password'])) {
        $currentPassword = (string)($_POST['current_password'] ?? '');
        $newPassword = (string)($_POST['new_password'] ?? '');
        $confirmPassword = (string)($_POST['confirm_password'] ?? '');

        $pwStmt = $pdo->prepare("SELECT password_hash FROM users WHERE id = ?");
        $pwStmt->execute([$user['id']]);
        $currentHash = (string)$pwStmt->fetchColumn();

        if (!password_verify($currentPassword, $currentHash)) {
            set_flash('danger', 'Current password is incorrect.');
        } elseif (strlen($newPassword) < 6) {
            set_flash('danger', 'New password must be at least 6 characters.');
        } elseif ($newPassword !== $confirmPassword) {
            set_flash('danger', 'New passwords do not match.');
        } else {
            $newHash = password_hash($newPassword, PASSWORD_DEFAULT);
            $upd = $pdo->prepare("UPDATE users SET password_hash = ? WHERE id = ?");
            $upd->execute([$newHash, $user['id']]);
            set_flash('success', 'Password changed successfully.');
        }
        redirect(url('customer/profile.php'));
    }
}

$pageTitle = 'My Profile - ' . APP_NAME;
$activeMenu = 'profile';
require_once __DIR__ . '/../includes/dashboard_sidebar.php';
?>

<div class="mb-4">
    <h1 class="h4 fw-bold mb-0">My Profile</h1>
    <p class="small text-muted mb-0">Manage your contact details, default delivery address, and password.</p>
</div>

<div class="row g-4">
    <div class="col-lg-7">
        <div class="bn-form-box">
            <h2 class="h6 fw-semibold mb-3">Personal &amp; Delivery Information</h2>
            <form method="POST" action="<?= e(url('customer/profile.php')) ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="update_profile" value="1">

                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold">Full Name *</label>
                        <input type="text" name="name" class="form-control" value="<?= e($user['name']) ?>" required>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold">Email Address</label>
                        <input type="email" class="form-control" value="<?= e($user['email']) ?>" disabled>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold">Phone</label>
                        <input type="text" name="phone" class="form-control" value="<?= e($user['phone'] ?? '') ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold">Pincode</label>
                        <input type="text" name="pincode" class="form-control" value="<?= e($user['pincode'] ?? '') ?>">
                    </div>
                    <div class="col-12">
                        <label class="form-label small fw-semibold">Address</label>
                        <input type="text" name="address" class="form-control" value="<?= e($user['address'] ?? '') ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold">City</label>
                        <input type="text" name="city" class="form-control" value="<?= e($user['city'] ?? '') ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold">State</label>
                        <input type="text" name="state" class="form-control" value="<?= e($user['state'] ?? '') ?>">
                    </div>
                </div>

                <button type="submit" class="btn btn-primary btn-sm mt-3">Save Changes</button>
            </form>
        </div>
    </div>

    <div class="col-lg-5">
        <div class="bn-form-box">
            <h2 class="h6 fw-semibold mb-3">Change Password</h2>
            <form method="POST" action="<?= e(url('customer/profile.php')) ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="change_password" value="1">

                <div class="mb-3">
                    <label class="form-label small fw-semibold">Current Password</label>
                    <input type="password" name="current_password" class="form-control" required>
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-semibold">New Password</label>
                    <input type="password" name="new_password" class="form-control" minlength="6" required>
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-semibold">Confirm New Password</label>
                    <input type="password" name="confirm_password" class="form-control" minlength="6" required>
                </div>

                <button type="submit" class="btn btn-outline-primary btn-sm">Update Password</button>
            </form>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/dashboard_footer.php'; ?>
