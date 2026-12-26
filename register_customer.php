<?php
require_once __DIR__ . '/includes/init.php';

if (is_logged_in()) {
    redirect(dashboard_url_for_role(current_role()));
}

$pdo = get_db();
$errors = [];
$old = [
    'name'    => '',
    'email'   => '',
    'phone'   => '',
    'address' => '',
    'city'    => '',
    'state'   => '',
    'pincode' => '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    foreach ($old as $key => $_) {
        $old[$key] = trim((string)($_POST[$key] ?? ''));
    }
    $password = (string)($_POST['password'] ?? '');
    $confirmPassword = (string)($_POST['confirm_password'] ?? '');

    if ($old['name'] === '') {
        $errors[] = 'Full name is required.';
    }
    if (!filter_var($old['email'], FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Please enter a valid email address.';
    }
    if (strlen($password) < 6) {
        $errors[] = 'Password must be at least 6 characters long.';
    }
    if ($password !== $confirmPassword) {
        $errors[] = 'Passwords do not match.';
    }

    if (!$errors) {
        $check = $pdo->prepare("SELECT id FROM users WHERE email = ? LIMIT 1");
        $check->execute([$old['email']]);
        if ($check->fetch()) {
            $errors[] = 'An account with this email already exists.';
        } else {
            $hash = password_hash($password, PASSWORD_DEFAULT);
            $stmt = $pdo->prepare("
                INSERT INTO users (name, email, password_hash, role, phone, address, city, state, pincode, status)
                VALUES (?, ?, ?, 'customer', ?, ?, ?, ?, ?, 'active')
            ");
            $stmt->execute([
                $old['name'],
                $old['email'],
                $hash,
                $old['phone'] ?: null,
                $old['address'] ?: null,
                $old['city'] ?: null,
                $old['state'] ?: null,
                $old['pincode'] ?: null,
            ]);

            set_flash('success', 'Customer account created successfully. You can now log in.');
            redirect(url('login.php'));
        }
    }
}

$pageTitle = 'Customer Registration - ' . APP_NAME;
require_once __DIR__ . '/includes/navbar.php';
?>

<section class="py-5 bg-subtle-blue">
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-md-8 col-lg-6">
                <div class="bn-form-box">
                    <div class="bn-auth-icon"><i class="bi bi-person-plus"></i></div>
                    <h1 class="h4 fw-bold mb-1">Customer Registration</h1>
                    <p class="small text-muted mb-4">Create a reader account to buy eBooks and physical books.</p>

                    <?php if ($errors): ?>
                        <div class="alert alert-danger small">
                            <ul class="mb-0 ps-3">
                                <?php foreach ($errors as $err): ?>
                                    <li><?= e($err) ?></li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    <?php endif; ?>

                    <form method="POST" action="<?= e(url('register_customer.php')) ?>">
                        <?= csrf_field() ?>

                        <div class="row g-3">
                            <div class="col-12">
                                <label class="form-label small fw-semibold">Full Name *</label>
                                <input type="text" name="name" class="form-control" value="<?= e($old['name']) ?>" required>
                            </div>

                            <div class="col-md-6">
                                <label class="form-label small fw-semibold">Email Address *</label>
                                <input type="email" name="email" class="form-control" value="<?= e($old['email']) ?>" required>
                            </div>

                            <div class="col-md-6">
                                <label class="form-label small fw-semibold">Phone Number</label>
                                <input type="text" name="phone" class="form-control" value="<?= e($old['phone']) ?>">
                            </div>

                            <div class="col-12">
                                <label class="form-label small fw-semibold">Delivery Address</label>
                                <input type="text" name="address" class="form-control" placeholder="Street / Flat / Building" value="<?= e($old['address']) ?>">
                            </div>

                            <div class="col-md-4">
                                <label class="form-label small fw-semibold">City</label>
                                <input type="text" name="city" class="form-control" value="<?= e($old['city']) ?>">
                            </div>

                            <div class="col-md-4">
                                <label class="form-label small fw-semibold">State</label>
                                <input type="text" name="state" class="form-control" value="<?= e($old['state']) ?>">
                            </div>

                            <div class="col-md-4">
                                <label class="form-label small fw-semibold">Pincode</label>
                                <input type="text" name="pincode" class="form-control" value="<?= e($old['pincode']) ?>">
                            </div>

                            <div class="col-md-6">
                                <label class="form-label small fw-semibold">Password *</label>
                                <input type="password" name="password" class="form-control" minlength="6" required>
                            </div>

                            <div class="col-md-6">
                                <label class="form-label small fw-semibold">Confirm Password *</label>
                                <input type="password" name="confirm_password" class="form-control" minlength="6" required>
                            </div>
                        </div>

                        <div class="d-grid mt-4">
                            <button type="submit" class="btn btn-primary">Create Customer Account</button>
                        </div>
                    </form>

                    <div class="text-center small text-muted mt-3">
                        Already have an account? <a href="<?= e(url('login.php')) ?>">Login here</a> &bull;
                        Want to publish books? <a href="<?= e(url('register_author.php')) ?>">Register as Author</a>
                    </div>
                </div>
            </div>
        </div>
    </div>
</section>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
