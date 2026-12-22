<?php
require_once __DIR__ . '/includes/init.php';

$pdo = get_db();
$errors = [];
$old = [
    'name'    => '',
    'email'   => '',
    'subject' => '',
    'message' => '',
];

$user = current_user();
if ($user && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $old['name'] = $user['name'];
    $old['email'] = $user['email'];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    foreach ($old as $key => $_) {
        $old[$key] = trim((string)($_POST[$key] ?? ''));
    }

    if ($old['name'] === '') {
        $errors[] = 'Your name is required.';
    }
    if (!filter_var($old['email'], FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Please provide a valid email address.';
    }
    if ($old['subject'] === '') {
        $errors[] = 'Please enter a subject.';
    }
    if ($old['message'] === '') {
        $errors[] = 'Please enter your message.';
    }

    if (!$errors) {
        $stmt = $pdo->prepare("
            INSERT INTO contact_messages (name, email, subject, message)
            VALUES (?, ?, ?, ?)
        ");
        $stmt->execute([$old['name'], $old['email'], $old['subject'], $old['message']]);
        set_flash('success', 'Thank you for contacting BookNest! Our team has received your message.');
        redirect(url('contact.php'));
    }
}

$pageTitle = 'Contact Us - ' . APP_NAME;
require_once __DIR__ . '/includes/navbar.php';
?>

<section class="bg-baby-blue border-bottom py-4">
    <div class="container">
        <h1 class="h3 fw-bold mb-1">Contact Us</h1>
        <p class="text-muted mb-0">Questions about orders, publishing your book, or author payouts? Reach out below.</p>
    </div>
</section>

<section class="bn-section">
    <div class="container">
        <div class="row g-4">
            <div class="col-lg-7">
                <div class="bn-form-box">
                    <h2 class="h5 fw-semibold mb-3">Send Us a Message</h2>

                    <?php if ($errors): ?>
                        <div class="alert alert-danger small">
                            <ul class="mb-0 ps-3">
                                <?php foreach ($errors as $err): ?>
                                    <li><?= e($err) ?></li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    <?php endif; ?>

                    <form method="POST" action="<?= e(url('contact.php')) ?>">
                        <?= csrf_field() ?>

                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold">Full Name *</label>
                                <input type="text" name="name" class="form-control" value="<?= e($old['name']) ?>" required>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold">Email Address *</label>
                                <input type="email" name="email" class="form-control" value="<?= e($old['email']) ?>" required>
                            </div>
                            <div class="col-12">
                                <label class="form-label small fw-semibold">Subject *</label>
                                <input type="text" name="subject" class="form-control" value="<?= e($old['subject']) ?>" required>
                            </div>
                            <div class="col-12">
                                <label class="form-label small fw-semibold">Message *</label>
                                <textarea name="message" rows="5" class="form-control" required><?= e($old['message']) ?></textarea>
                            </div>
                        </div>

                        <div class="mt-3">
                            <button type="submit" class="btn btn-primary px-4">Send Message</button>
                        </div>
                    </form>
                </div>
            </div>

            <div class="col-lg-5">
                <div class="bn-form-box bg-subtle-blue">
                    <h2 class="h5 fw-semibold mb-3">BookNest Publishing Office</h2>
                    <p class="small text-muted mb-3">
                        For manuscript inquiries, physical book delivery support, or author partnership details:
                    </p>
                    <ul class="list-unstyled small mb-0">
                        <li class="mb-3 d-flex gap-2">
                            <i class="bi bi-geo-alt text-primary mt-1"></i>
                            <div>
                                <strong>Address</strong><br>
                                BookNest Publishing House, 2nd Floor, MG Road, Pune, Maharashtra 411001
                            </div>
                        </li>
                        <li class="mb-3 d-flex gap-2">
                            <i class="bi bi-envelope text-primary mt-1"></i>
                            <div>
                                <strong>Email</strong><br>
                                support@booknest.local
                            </div>
                        </li>
                        <li class="mb-3 d-flex gap-2">
                            <i class="bi bi-telephone text-primary mt-1"></i>
                            <div>
                                <strong>Phone</strong><br>
                                +91 20 2450 1122
                            </div>
                        </li>
                        <li class="d-flex gap-2">
                            <i class="bi bi-clock text-primary mt-1"></i>
                            <div>
                                <strong>Support Hours</strong><br>
                                Monday to Saturday, 9:30 AM - 6:00 PM IST
                            </div>
                        </li>
                    </ul>
                </div>
            </div>
        </div>
    </div>
</section>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
