<?php
require_once __DIR__ . '/../includes/init.php';

$user = require_role('admin');
$pdo = get_db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = trim((string)($_POST['action'] ?? ''));

    try {
        if ($action === 'approve_withdrawal' || $action === 'reject_withdrawal') {
            $wdId = (int)($_POST['withdrawal_id'] ?? 0);
            $remarks = trim((string)($_POST['admin_remarks'] ?? ''));
            $decision = $action === 'approve_withdrawal' ? 'approved' : 'rejected';
            demo_review_withdrawal($pdo, $wdId, (int)$user['id'], $decision, $remarks);
            set_flash('success', 'Demo withdrawal request #' . $wdId . ' marked as ' . strtoupper($decision) . ' (simulated).');
        } elseif ($action === 'reset_demo_transactions') {
            $deletedCount = demo_reset_transactions($pdo, (int)$user['id']);
            set_flash('success', 'Reset complete: Removed ' . $deletedCount . ' demo order(s) and all simulated sessions, allocations, and withdrawal requests. Real/manual orders were preserved.');
        }
    } catch (Throwable $e) {
        set_flash('danger', $e->getMessage());
    }

    redirect(url('admin/demo_payments.php'));
}

$overview = demo_get_admin_overview($pdo);

$pageTitle = 'Demo Payment Management - ' . APP_NAME;
$activeMenu = 'demo_payments';
require_once __DIR__ . '/../includes/dashboard_sidebar.php';
?>

<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4">
    <div>
        <div class="d-flex align-items-center gap-2 mb-1">
            <span class="badge bg-info">DEMO PAYMENT MODE</span>
            <span class="small text-muted">Simulated Ledger &amp; Settlements</span>
        </div>
        <h1 class="h4 fw-bold mb-0">Demo Payment Management</h1>
        <p class="small text-muted mb-0">Monitor simulated multi-author demo orders, author allocations, and demo withdrawal requests.</p>
    </div>
    <form method="POST" action="<?= e(url('admin/demo_payments.php')) ?>" onsubmit="return confirm('Reset ALL simulated demo orders, transactions, author allocations, and withdrawal requests? Real/manual orders are NOT deleted.');">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="reset_demo_transactions">
        <button type="submit" class="btn btn-outline-danger btn-sm">
            <i class="bi bi-arrow-counterclockwise me-1"></i>Reset Demo Transactions
        </button>
    </form>
</div>

<div class="alert alert-info small mb-4">
    <strong><i class="bi bi-shield-check me-1"></i>DEMO ISOLATION ACTIVE:</strong>
    All records below carry <code>is_demo = 1</code> and represent simulated academic presentation transactions only. Cashfree live gateway is not connected and no real money transfers occur.
</div>

<!-- Demo Payment KPI Cards -->
<div class="row g-3 mb-4">
    <div class="col-sm-6 col-xl-3">
        <div class="bn-stat-box">
            <div class="small text-muted">Total Demo Orders</div>
            <div class="bn-stat-value"><?= $overview['total_demo_orders'] ?></div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="bn-stat-box">
            <div class="small text-muted">Successful Payments</div>
            <div class="bn-stat-value"><?= $overview['successful_count'] ?></div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="bn-stat-box">
            <div class="small text-muted">Failed / Cancelled Payments</div>
            <div class="bn-stat-value"><?= $overview['failed_count'] ?></div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="bn-stat-box">
            <div class="small text-muted">Total Demo Sales</div>
            <div class="bn-stat-value"><?= e(format_price($overview['total_demo_sales'])) ?></div>
        </div>
    </div>
</div>

<!-- Demo Withdrawal Requests -->
<div class="bn-table-wrap mb-4" id="demoWithdrawals">
    <div class="p-3 border-bottom d-flex justify-content-between align-items-center">
        <h2 class="h6 fw-semibold mb-0">Author Demo Withdrawal Requests</h2>
        <span class="small text-muted">Approve or reject simulated payout requests</span>
    </div>
    <div class="table-responsive">
        <table class="table align-middle">
            <thead>
                <tr>
                    <th>Request Ref</th>
                    <th>Author</th>
                    <th>Amount</th>
                    <th>Note</th>
                    <th>Status</th>
                    <th>Action / Remarks</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($overview['withdrawals']): ?>
                    <?php foreach ($overview['withdrawals'] as $wd): ?>
                        <tr>
                            <td class="small">
                                <span class="badge bg-info me-1">DEMO</span>
                                <code><?= e($wd['request_ref']) ?></code>
                                <div class="text-muted"><?= e(date('d M Y, h:i A', strtotime($wd['created_at']))) ?></div>
                            </td>
                            <td class="small">
                                <div class="fw-semibold"><?= e($wd['author_name']) ?></div>
                                <div class="text-muted"><?= e($wd['author_email']) ?></div>
                            </td>
                            <td class="fw-bold"><?= e(format_price($wd['amount'])) ?></td>
                            <td class="small text-muted"><?= e($wd['payout_note'] ?: '-') ?></td>
                            <td>
                                <span class="badge bg-<?= e($wd['status'] === 'approved' ? 'success' : ($wd['status'] === 'rejected' ? 'danger' : 'warning')) ?>">
                                    <?= e(ucfirst($wd['status'])) ?>
                                </span>
                            </td>
                            <td>
                                <?php if ($wd['status'] === 'pending'): ?>
                                    <form method="POST" action="<?= e(url('admin/demo_payments.php')) ?>" class="d-flex flex-wrap gap-1 align-items-center">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="withdrawal_id" value="<?= (int)$wd['id'] ?>">
                                        <input type="text" name="admin_remarks" class="form-control form-control-sm" placeholder="Remarks" style="max-width: 150px;">
                                        <button type="submit" name="action" value="approve_withdrawal" class="btn btn-success btn-sm">Approve</button>
                                        <button type="submit" name="action" value="reject_withdrawal" class="btn btn-outline-danger btn-sm">Reject</button>
                                    </form>
                                <?php else: ?>
                                    <div class="small text-muted">
                                        <?= e($wd['admin_remarks'] ?: 'Reviewed') ?>
                                        <?php if (!empty($wd['reviewed_at'])): ?>
                                            <div><?= e(date('d M Y, h:i A', strtotime($wd['reviewed_at']))) ?></div>
                                        <?php endif; ?>
                                    </div>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr>
                        <td colspan="6" class="text-center text-muted py-4">No demo withdrawal requests submitted yet.</td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Author-Wise Allocation Summary -->
<div class="bn-table-wrap mb-4">
    <div class="p-3 border-bottom d-flex justify-content-between align-items-center">
        <h2 class="h6 fw-semibold mb-0">Author-Wise Demo Allocations (0% Commission)</h2>
        <span class="badge bg-success">100% Author Payout</span>
    </div>
    <div class="table-responsive">
        <table class="table align-middle">
            <thead>
                <tr>
                    <th>Author</th>
                    <th>Items Allocated</th>
                    <th>Total Allocated</th>
                    <th>Pending Settlement</th>
                    <th>Settled (Demo Approved)</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($overview['author_allocs']): ?>
                    <?php foreach ($overview['author_allocs'] as $al): ?>
                        <tr>
                            <td class="small">
                                <div class="fw-semibold"><?= e($al['author_name']) ?></div>
                                <div class="text-muted"><?= e($al['author_email']) ?></div>
                            </td>
                            <td><?= (int)$al['items_count'] ?></td>
                            <td class="fw-bold"><?= e(format_price($al['total_allocated'])) ?></td>
                            <td class="fw-semibold"><?= e(format_price($al['pending_amount'])) ?></td>
                            <td class="text-success fw-semibold"><?= e(format_price($al['settled_amount'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr>
                        <td colspan="5" class="text-center text-muted py-4">No demo author allocations recorded yet.</td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Demo Transaction History -->
<div class="bn-table-wrap">
    <div class="p-3 border-bottom">
        <h2 class="h6 fw-semibold mb-0">Demo Transaction History</h2>
    </div>
    <div class="table-responsive">
        <table class="table align-middle">
            <thead>
                <tr>
                    <th>Order ID</th>
                    <th>Customer</th>
                    <th>Transaction ID</th>
                    <th>Amount</th>
                    <th>Author Allocation Split</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($overview['transactions']): ?>
                    <?php foreach ($overview['transactions'] as $tx): ?>
                        <tr>
                            <td class="small">
                                <span class="badge bg-info me-1">DEMO</span>
                                <div class="fw-semibold mt-1">#<?= e($tx['order_number']) ?></div>
                                <div class="text-muted"><?= e(date('d M Y, h:i A', strtotime($tx['created_at']))) ?></div>
                            </td>
                            <td class="small">
                                <div class="fw-semibold"><?= e($tx['customer_name']) ?></div>
                                <div class="text-muted"><?= e($tx['customer_email']) ?></div>
                            </td>
                            <td class="small">
                                <?php if (!empty($tx['transaction_id'])): ?>
                                    <code><?= e($tx['transaction_id']) ?></code>
                                <?php else: ?>
                                    <span class="text-muted">Pending Simulation</span>
                                <?php endif; ?>
                                <div class="text-muted"><?= e($tx['payment_method'] ?: 'demo_upi') ?></div>
                            </td>
                            <td class="fw-bold"><?= e(format_price($tx['total_amount'])) ?></td>
                            <td class="small">
                                <?= !empty($tx['author_breakdown']) ? e($tx['author_breakdown']) : '<span class="text-muted">No allocation (not paid)</span>' ?>
                            </td>
                            <td>
                                <?php if ($tx['payment_status'] === 'paid'): ?>
                                    <span class="badge bg-success">PAID (DEMO)</span>
                                <?php elseif ($tx['payment_status'] === 'failed'): ?>
                                    <span class="badge bg-danger">FAILED (DEMO)</span>
                                <?php else: ?>
                                    <span class="badge bg-warning">PENDING (DEMO)</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr>
                        <td colspan="6" class="text-center text-muted py-4">No demo transactions recorded yet.</td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/dashboard_footer.php'; ?>
