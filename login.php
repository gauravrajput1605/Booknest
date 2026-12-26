<?php
require_once __DIR__ . '/includes/init.php';

if (is_logged_in()) {
    redirect(dashboard_url_for_role(current_role()));
}

$pdo = get_db();
$error = '';
$email = '';
$redirectTarget = trim((string)($_GET['redirect'] ?? $_POST['redirect'] ?? ''));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $email = trim((string)($_POST['email'] ?? ''));
    $password = (string)($_POST['password'] ?? '');

    if ($email === '' || $password === '') {
        $error = 'Please enter both your email address and password.';
    } else {
        $stmt = $pdo->prepare("SELECT * FROM users WHERE email = ? LIMIT 1");
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if (!$user || !password_verify($password, $user['password_hash'])) {
            $error = 'Invalid email address or password.';
        } elseif ($user['status'] !== 'active') {
            $error = 'Your account has been suspended. Please contact support.';
        } else {
            login_user_session($user);
            set_flash('success', 'Welcome back, ' . $user['name'] . '!');

            // Allow local relative redirect only (prevent open redirect)
            if ($redirectTarget !== '' && strpos($redirectTarget, '/') === 0 && strpos($redirectTarget, '//') !== 0) {
                redirect($redirectTarget);
            }
            redirect(dashboard_url_for_role($user['role']));
        }
    }
}

$pageTitle = 'Login - ' . APP_NAME;
require_once __DIR__ . '/includes/navbar.php';
?>

<section class="py-5 bg-subtle-blue">
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-md-6 col-lg-5">
                <div class="bn-form-box">
                    <div class="bn-auth-icon"><i class="bi bi-person-lock"></i></div>
                    <h1 class="h4 fw-bold mb-1">Account Login</h1>
                    <p class="small text-muted mb-4">Sign in as a Customer, Author, or Administrator.</p>

                    <?php if ($error !== ''): ?>
                        <div class="alert alert-danger small"><?= e($error) ?></div>
                    <?php endif; ?>

                    <form method="POST" action="<?= e(url('login.php')) ?>">
                        <?= csrf_field() ?>
                        <input type="hidden" name="redirect" value="<?= e($redirectTarget) ?>">

                        <div class="mb-3">
                            <label for="loginEmail" class="form-label small fw-semibold">Email Address</label>
                            <input type="email" id="loginEmail" name="email" class="form-control" value="<?= e($email) ?>" required autofocus>
                        </div>

                        <div class="mb-3">
                            <label for="loginPassword" class="form-label small fw-semibold">Password</label>
                            <input type="password" id="loginPassword" name="password" class="form-control" required>
                        </div>

                        <div class="d-grid">
                            <button type="submit" class="btn btn-primary">Login</button>
                        </div>
                    </form>

                    <div class="text-center small text-muted mt-3">
                        New reader? <a href="<?= e(url('register_customer.php')) ?>">Customer Register</a> &bull;
                        <a href="<?= e(url('register_author.php')) ?>">Become an Author</a>
                    </div>

                    <!-- Demo Accounts Box for Project Evaluation -->
                    <div class="mt-4 p-3 rounded bg-subtle-blue border small">
                        <div class="fw-semibold mb-1">Demo Accounts (for Testing)</div>
                        <div><strong>Admin:</strong> admin@booknest.local / Admin@123</div>
                        <div><strong>Author:</strong> aarav@booknest.local / Author@123</div>
                        <div><strong>Customer:</strong> priya@booknest.local / Customer@123</div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</section>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
