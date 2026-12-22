<?php
require_once __DIR__ . '/../includes/init.php';

$user = require_role('admin');
$pdo = get_db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $customerId = (int)($_POST['user_id'] ?? 0);
    $status = trim((string)($_POST['status'] ?? ''));

    if ($customerId > 0 && in_array($status, ['active', 'blocked'], true)) {
        $pdo->prepare("UPDATE users SET status = ? WHERE id = ? AND role = 'customer'")
            ->execute([$status, $customerId]);
        set_flash('success', 'Customer account status updated.');
    }
    redirect(url('admin/customers.php'));
}

$customers = $pdo->query("
    SELECT u.*,
           COUNT(DISTINCT o.id) AS order_count,
           COALESCE(SUM(CASE WHEN o.payment_status = 'paid' THEN o.total_amount ELSE 0 END), 0) AS total_spent
    FROM users u
    LEFT JOIN orders o ON o.user_id = u.id
    WHERE u.role = 'customer'
    GROUP BY u.id
    ORDER BY u.created_at DESC
")->fetchAll();

$pageTitle = 'Manage Customers - ' . APP_NAME;
$activeMenu = 'customers';
require_once __DIR__ . '/../includes/dashboard_sidebar.php';
?>

<div class="mb-4">
    <h1 class="h4 fw-bold mb-0">Manage Customers</h1>
    <p class="small text-muted mb-0">View registered readers, order counts, and account status.</p>
</div>

<div class="bn-table-wrap">
    <div class="table-responsive">
        <table class="table align-middle">
            <thead>
                <tr>
                    <th>Customer</th>
                    <th>Location</th>
                    <th>Orders</th>
                    <th>Total Spent</th>
                    <th>Status</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($customers): ?>
                    <?php foreach ($customers as $cust): ?>
                        <tr>
                            <td>
                                <div class="fw-semibold"><?= e($cust['name']) ?></div>
                                <div class="small text-muted"><?= e($cust['email']) ?> &bull; <?= e($cust['phone'] ?: 'No phone') ?></div>
                            </td>
                            <td class="small text-muted">
                                <?= e(trim(($cust['city'] ?? '') . ', ' . ($cust['state'] ?? ''), ', ') ?: 'Not set') ?>
                            </td>
                            <td><?= (int)$cust['order_count'] ?></td>
                            <td class="fw-semibold"><?= e(format_price($cust['total_spent'])) ?></td>
                            <td>
                                <span class="badge bg-<?= e(status_badge_class($cust['status'])) ?>">
                                    <?= e(ucfirst($cust['status'])) ?>
                                </span>
                            </td>
                            <td>
                                <form method="POST" action="<?= e(url('admin/customers.php')) ?>">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="user_id" value="<?= (int)$cust['id'] ?>">
                                    <?php if ($cust['status'] === 'active'): ?>
                                        <button type="submit" name="status" value="blocked" class="btn btn-outline-danger btn-sm">Block</button>
                                    <?php else: ?>
                                        <button type="submit" name="status" value="active" class="btn btn-outline-success btn-sm">Activate</button>
                                    <?php endif; ?>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr><td colspan="6" class="text-center text-muted py-4">No customers registered yet.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/dashboard_footer.php'; ?>
