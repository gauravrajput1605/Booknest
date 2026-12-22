<?php
require_once __DIR__ . '/../includes/init.php';

$user = require_role('admin');
$pdo = get_db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $msgId = (int)($_POST['message_id'] ?? 0);
    if ($msgId > 0) {
        $pdo->prepare("UPDATE contact_messages SET is_read = 1 WHERE id = ?")->execute([$msgId]);
        set_flash('success', 'Message marked as read.');
    }
    redirect(url('admin/messages.php'));
}

$messages = $pdo->query("SELECT * FROM contact_messages ORDER BY created_at DESC")->fetchAll();

$pageTitle = 'Contact Messages - ' . APP_NAME;
$activeMenu = 'messages';
require_once __DIR__ . '/../includes/dashboard_sidebar.php';
?>

<div class="mb-4">
    <h1 class="h4 fw-bold mb-0">Contact Us Messages</h1>
    <p class="small text-muted mb-0">Inquiries submitted via the public Contact Us page.</p>
</div>

<div class="bn-table-wrap">
    <div class="table-responsive">
        <table class="table align-middle">
            <thead>
                <tr>
                    <th>From</th>
                    <th>Subject</th>
                    <th>Message</th>
                    <th>Date</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($messages): ?>
                    <?php foreach ($messages as $m): ?>
                        <tr>
                            <td class="small">
                                <div class="fw-semibold"><?= e($m['name']) ?></div>
                                <div class="text-muted"><?= e($m['email']) ?></div>
                            </td>
                            <td class="small fw-semibold"><?= e($m['subject']) ?></td>
                            <td class="small" style="max-width: 320px;"><?= nl2br(e($m['message'])) ?></td>
                            <td class="small text-muted"><?= e(date('d M Y', strtotime($m['created_at']))) ?></td>
                            <td>
                                <?php if ((int)$m['is_read'] === 1): ?>
                                    <span class="badge bg-secondary">Read</span>
                                <?php else: ?>
                                    <form method="POST" action="<?= e(url('admin/messages.php')) ?>">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="message_id" value="<?= (int)$m['id'] ?>">
                                        <button type="submit" class="btn btn-outline-primary btn-sm">Mark Read</button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr><td colspan="5" class="text-center text-muted py-4">No contact messages yet.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/dashboard_footer.php'; ?>
