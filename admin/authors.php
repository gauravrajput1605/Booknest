<?php
require_once __DIR__ . '/../includes/init.php';

$user = require_role('admin');
$pdo = get_db();

sync_expired_subscriptions($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $authorId = (int)($_POST['author_id'] ?? 0);
    $userId = (int)($_POST['user_id'] ?? 0);
    $verified = isset($_POST['verified']) ? 1 : 0;
    $status = trim((string)($_POST['status'] ?? 'active'));

    if ($authorId > 0 && $userId > 0 && in_array($status, ['active', 'blocked'], true)) {
        $pdo->prepare("UPDATE authors SET verified = ? WHERE id = ?")
            ->execute([$verified, $authorId]);
        $pdo->prepare("UPDATE users SET status = ? WHERE id = ? AND role = 'author'")
            ->execute([$status, $userId]);
        set_flash('success', 'Author account settings updated.');
    }
    redirect(url('admin/authors.php'));
}

$authors = $pdo->query("
    SELECT a.*, u.name, u.email, u.status AS user_status,
           COUNT(DISTINCT b.id) AS total_books,
           (
               SELECT CONCAT(s.status, '|', COALESCE(p.name, ''), '|', COALESCE(DATE_FORMAT(s.expiry_date, '%d %b %Y'), ''))
               FROM author_subscriptions s
               LEFT JOIN subscription_plans p ON p.id = s.plan_id
               WHERE s.author_id = a.id
               ORDER BY (s.status = 'active') DESC, s.created_at DESC
               LIMIT 1
           ) AS sub_info
    FROM authors a
    INNER JOIN users u ON u.id = a.user_id
    LEFT JOIN books b ON b.author_id = a.id
    GROUP BY a.id
    ORDER BY a.created_at DESC
")->fetchAll();

$pageTitle = 'Manage Authors - ' . APP_NAME;
$activeMenu = 'authors';
require_once __DIR__ . '/../includes/dashboard_sidebar.php';
?>

<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4">
    <div>
        <h1 class="h4 fw-bold mb-0">Manage Authors</h1>
        <p class="small text-muted mb-0">Verify authors, view subscription status, and manage account access (0% sales commission).</p>
    </div>
    <a href="<?= e(url('admin/reports.php#subscriptionsSection')) ?>" class="btn btn-outline-primary btn-sm">Manage Subscriptions</a>
</div>

<div class="bn-table-wrap">
    <div class="table-responsive">
        <table class="table align-middle">
            <thead>
                <tr>
                    <th>Author</th>
                    <th>Books</th>
                    <th>Subscription</th>
                    <th>Verified</th>
                    <th>Account Status</th>
                    <th>Save</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($authors): ?>
                    <?php foreach ($authors as $auth): ?>
                        <?php
                        $subParts = explode('|', (string)($auth['sub_info'] ?? ''));
                        $subStatus = $subParts[0] ?: 'none';
                        $subPlan = $subParts[1] ?? '';
                        $subExpiry = $subParts[2] ?? '';
                        ?>
                        <tr>
                            <form method="POST" action="<?= e(url('admin/authors.php')) ?>">
                                <?= csrf_field() ?>
                                <input type="hidden" name="author_id" value="<?= (int)$auth['id'] ?>">
                                <input type="hidden" name="user_id" value="<?= (int)$auth['user_id'] ?>">
                                <td>
                                    <div class="fw-semibold"><?= e($auth['pen_name']) ?></div>
                                    <div class="small text-muted"><?= e($auth['email']) ?></div>
                                </td>
                                <td><?= (int)$auth['total_books'] ?></td>
                                <td class="small">
                                    <?php if ($subStatus !== 'none'): ?>
                                        <span class="badge bg-<?= e(status_badge_class($subStatus)) ?>"><?= e(ucfirst($subStatus)) ?></span>
                                        <div class="text-muted mt-1"><?= e($subPlan) ?><?= $subExpiry !== '' ? ' &bull; Exp: ' . e($subExpiry) : '' ?></div>
                                    <?php else: ?>
                                        <span class="badge bg-secondary">Not Subscribed</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center">
                                    <input type="checkbox" name="verified" value="1" class="form-check-input" <?= (int)$auth['verified'] === 1 ? 'checked' : '' ?>>
                                </td>
                                <td style="width: 130px;">
                                    <select name="status" class="form-select form-select-sm">
                                        <option value="active" <?= $auth['user_status'] === 'active' ? 'selected' : '' ?>>Active</option>
                                        <option value="blocked" <?= $auth['user_status'] === 'blocked' ? 'selected' : '' ?>>Blocked</option>
                                    </select>
                                </td>
                                <td>
                                    <button type="submit" class="btn btn-primary btn-sm">Update</button>
                                </td>
                            </form>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr><td colspan="6" class="text-center text-muted py-4">No authors registered yet.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/dashboard_footer.php'; ?>
