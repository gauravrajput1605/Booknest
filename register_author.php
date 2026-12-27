<?php
require_once __DIR__ . '/includes/init.php';

if (is_logged_in()) {
    redirect(dashboard_url_for_role(current_role()));
}

$pdo = get_db();
$errors = [];
$old = [
    'name'          => '',
    'pen_name'      => '',
    'email'         => '',
    'phone'         => '',
    'qualification' => '',
    'bank_details'  => '',
    'bio'           => '',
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
    if ($old['pen_name'] === '') {
        $old['pen_name'] = $old['name'];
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
            try {
                $pdo->beginTransaction();

                $hash = password_hash($password, PASSWORD_DEFAULT);
                $userStmt = $pdo->prepare("
                    INSERT INTO users (name, email, password_hash, role, phone, status)
                    VALUES (?, ?, ?, 'author', ?, 'active')
                ");
                $userStmt->execute([
                    $old['name'],
                    $old['email'],
                    $hash,
                    $old['phone'] ?: null,
                ]);
                $userId = (int)$pdo->lastInsertId();

                $authorStmt = $pdo->prepare("
                    INSERT INTO authors (user_id, pen_name, bio, qualification, bank_details, verified)
                    VALUES (?, ?, ?, ?, ?, 0)
                ");
                $authorStmt->execute([
                    $userId,
                    $old['pen_name'],
                    $old['bio'] ?: null,
                    $old['qualification'] ?: null,
                    $old['bank_details'] ?: null,
                ]);
                $authorId = (int)$pdo->lastInsertId();
                $pdo->commit();

                try {
                    cashfree_sandbox_ensure_vendor_row($pdo, $authorId);
                    if (cashfree_sandbox_is_configured()) {
                        cashfree_sandbox_onboard_vendor($pdo, $authorId);
                    }
                } catch (Throwable $e) {
                    // Non-blocking: vendor ID BN_AUTHOR_00X created and retries automatically at checkout/admin
                }
                set_flash('success', 'Author account registered! Please log in and choose a subscription plan to start publishing books (0% sales commission).');
                redirect(url('login.php'));
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $errors[] = 'Registration could not be completed. Please try again.';
            }
        }
    }
}

$pageTitle = 'Author Registration - ' . APP_NAME;
require_once __DIR__ . '/includes/navbar.php';
?>

<section class="py-5 bg-subtle-blue">
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-md-8 col-lg-7">
                <div class="bn-form-box">
                    <div class="bn-auth-icon"><i class="bi bi-pen"></i></div>
                    <h1 class="h4 fw-bold mb-1">Author Registration</h1>
                    <p class="small text-muted mb-4">Publish eBooks and physical books on BookNest and manage your own pricing.</p>

                    <?php if ($errors): ?>
                        <div class="alert alert-danger small">
                            <ul class="mb-0 ps-3">
                                <?php foreach ($errors as $err): ?>
                                    <li><?= e($err) ?></li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    <?php endif; ?>

                    <form method="POST" action="<?= e(url('register_author.php')) ?>">
                        <?= csrf_field() ?>

                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold">Full Name *</label>
                                <input type="text" name="name" class="form-control" value="<?= e($old['name']) ?>" required>
                            </div>

                            <div class="col-md-6">
                                <label class="form-label small fw-semibold">Author / Pen Name *</label>
                                <input type="text" name="pen_name" class="form-control" placeholder="Displayed on book pages" value="<?= e($old['pen_name']) ?>" required>
                            </div>

                            <div class="col-md-6">
                                <label class="form-label small fw-semibold">Email Address *</label>
                                <input type="email" name="email" class="form-control" value="<?= e($old['email']) ?>" required>
                            </div>

                            <div class="col-md-6">
                                <label class="form-label small fw-semibold">Phone Number</label>
                                <input type="text" name="phone" class="form-control" value="<?= e($old['phone']) ?>">
                            </div>

                            <div class="col-md-6">
                                <label class="form-label small fw-semibold">Qualification / Background</label>
                                <input type="text" name="qualification" class="form-control" placeholder="e.g., M.Tech Computer Science / Independent Novelist" value="<?= e($old['qualification']) ?>">
                            </div>

                            <div class="col-md-6">
                                <label class="form-label small fw-semibold">Bank Account Details (Optional)</label>
                                <input type="text" name="bank_details" class="form-control" placeholder="e.g., SBI - A/C 12345678901 - IFSC SBIN0000123" value="<?= e($old['bank_details']) ?>">
                            </div>

                            <div class="col-12">
                                <label class="form-label small fw-semibold">Short Author Bio</label>
                                <textarea name="bio" rows="3" class="form-control" placeholder="Tell readers a bit about yourself..."><?= e($old['bio']) ?></textarea>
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
                            <button type="submit" class="btn btn-primary">Register as Author</button>
                        </div>
                    </form>

                    <div class="text-center small text-muted mt-3">
                        Already registered? <a href="<?= e(url('login.php')) ?>">Login here</a>
                    </div>
                </div>
            </div>
        </div>
    </div>
</section>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
