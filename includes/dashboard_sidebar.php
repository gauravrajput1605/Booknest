<?php
/**
 * Reusable Dashboard Layout Header & Sidebar for Customer, Author, and Admin Panels.
 *
 * Expected variables before including:
 *   $pageTitle (string)
 *   $activeMenu (string) - key of active sidebar item
 *   $user (array) - authenticated user row
 */

$pageTitle = $pageTitle ?? APP_NAME . ' Dashboard';
$activeMenu = $activeMenu ?? 'dashboard';
$user = $user ?? current_user();
$role = $user['role'] ?? 'customer';
$pdo = get_db();

$menus = [];
if ($role === 'customer') {
    $cartCount = get_cart_count($pdo, (int)$user['id']);
    $unreadNotifs = get_unread_notifications_count($pdo, (int)$user['id']);
    $menus = [
        ['key' => 'dashboard',     'label' => 'Dashboard', 'icon' => 'bi-speedometer2', 'href' => url('customer/dashboard.php')],
        ['key' => 'browse',        'label' => 'Browse Books', 'icon' => 'bi-search', 'href' => url('books.php')],
        ['key' => 'cart',          'label' => 'My Cart', 'badge' => $cartCount, 'icon' => 'bi-cart3', 'href' => url('customer/cart.php')],
        ['key' => 'orders',        'label' => 'My Orders', 'icon' => 'bi-bag-check', 'href' => url('customer/orders.php')],
        ['key' => 'notifications', 'label' => 'Notifications', 'badge' => $unreadNotifs, 'icon' => 'bi-bell', 'href' => url('customer/notifications.php')],
        ['key' => 'ebooks',        'label' => 'Purchased eBooks', 'icon' => 'bi-file-earmark-pdf', 'href' => url('customer/ebooks.php')],
        ['key' => 'profile',       'label' => 'My Profile', 'icon' => 'bi-person-gear', 'href' => url('customer/profile.php')],
    ];
} elseif ($role === 'author') {
    $authRow = get_author_by_user($pdo, (int)$user['id']);
    $pendingOrderCount = 0;
    if ($authRow) {
        sync_expired_subscriptions($pdo);
        $pStmt = $pdo->prepare("
            SELECT COUNT(*)
            FROM order_items oi
            INNER JOIN books b ON b.id = oi.book_id
            WHERE b.author_id = ? AND oi.author_approval_status = 'pending_author'
        ");
        $pStmt->execute([$authRow['id']]);
        $pendingOrderCount = (int)$pStmt->fetchColumn();

        $sStmt = $pdo->prepare("
            SELECT COUNT(*)
            FROM order_items oi
            INNER JOIN orders o ON o.id = oi.order_id
            INNER JOIN books b ON b.id = oi.book_id
            LEFT JOIN order_shipments os ON os.order_item_id = oi.id
            WHERE b.author_id = ? AND oi.format_type = 'physical' AND oi.author_approval_status = 'approved'
              AND o.order_status != 'cancelled' AND os.id IS NULL
        ");
        $sStmt->execute([$authRow['id']]);
        $readyToShipCount = (int)$sStmt->fetchColumn();
    } else {
        $readyToShipCount = 0;
    }
    $menus = [
        ['key' => 'dashboard',    'label' => 'Dashboard', 'icon' => 'bi-speedometer2', 'href' => url('author/dashboard.php')],
        ['key' => 'subscription', 'label' => 'Subscription', 'icon' => 'bi-award', 'href' => url('author/subscription.php')],
        ['key' => 'orders',       'label' => 'Customer Orders', 'badge' => $pendingOrderCount, 'icon' => 'bi-box-seam', 'href' => url('author/orders.php')],
        ['key' => 'shipping',     'label' => 'India Post Shipping', 'badge' => $readyToShipCount, 'icon' => 'bi-truck', 'href' => url('author/shipping.php')],
        ['key' => 'submit_book',  'label' => 'Submit New Book', 'icon' => 'bi-plus-square', 'href' => url('author/submit_book.php')],
        ['key' => 'books',        'label' => 'My Books & Prices', 'icon' => 'bi-journal-bookmark', 'href' => url('author/books.php')],
        ['key' => 'sales',        'label' => 'Sales History', 'icon' => 'bi-graph-up', 'href' => url('author/sales.php')],
        ['key' => 'profile',      'label' => 'Author Profile & Bank', 'icon' => 'bi-person-badge', 'href' => url('author/profile.php')],
    ];
} elseif ($role === 'admin') {
    sync_expired_subscriptions($pdo);
    $pendingCount = (int)$pdo->query("SELECT COUNT(*) FROM book_submissions WHERE submission_status = 'pending'")->fetchColumn();
    $flaggedPayCount = (int)$pdo->query("SELECT COUNT(*) FROM payments WHERE verification_status = 'flagged'")->fetchColumn();
    $pendingSubCount = (int)$pdo->query("SELECT COUNT(*) FROM author_subscriptions WHERE status = 'pending'")->fetchColumn();
    $pendingDemoWdCount = (int)$pdo->query("SELECT COUNT(*) FROM demo_withdrawal_requests WHERE status = 'pending' AND is_demo = 1")->fetchColumn();
    $menus = [
        ['key' => 'dashboard',     'label' => 'Dashboard', 'icon' => 'bi-speedometer2', 'href' => url('admin/dashboard.php')],
        ['key' => 'cashfree',      'label' => 'Cashfree Easy Split', 'icon' => 'bi-qr-code-scan', 'href' => url('admin/cashfree.php')],
        ['key' => 'demo_payments', 'label' => 'Demo Payments', 'badge' => $pendingDemoWdCount, 'icon' => 'bi-qr-code', 'href' => url('admin/demo_payments.php')],
        ['key' => 'reports',     'label' => 'Subscriptions & Reports', 'badge' => $pendingSubCount, 'icon' => 'bi-award', 'href' => url('admin/reports.php')],
        ['key' => 'submissions', 'label' => 'Book Approvals', 'badge' => $pendingCount, 'icon' => 'bi-check2-square', 'href' => url('admin/submissions.php')],
        ['key' => 'books',       'label' => 'Manage Books & Stock', 'icon' => 'bi-book', 'href' => url('admin/books.php')],
        ['key' => 'categories',  'label' => 'Categories', 'icon' => 'bi-tags', 'href' => url('admin/categories.php')],
        ['key' => 'orders',      'label' => 'Orders', 'icon' => 'bi-box-seam', 'href' => url('admin/orders.php')],
        ['key' => 'shipping',    'label' => 'India Post Shipments', 'icon' => 'bi-truck', 'href' => url('admin/shipping.php')],
        ['key' => 'payments',    'label' => 'Customer Payments', 'badge' => $flaggedPayCount, 'icon' => 'bi-credit-card', 'href' => url('admin/payments.php')],
        ['key' => 'customers',   'label' => 'Customers', 'icon' => 'bi-people', 'href' => url('admin/customers.php')],
        ['key' => 'authors',     'label' => 'Authors', 'icon' => 'bi-pen', 'href' => url('admin/authors.php')],
        ['key' => 'reviews',     'label' => 'Reviews', 'icon' => 'bi-chat-square-text', 'href' => url('admin/reviews.php')],
        ['key' => 'messages',    'label' => 'Contact Messages', 'icon' => 'bi-envelope', 'href' => url('admin/messages.php')],
    ];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($pageTitle) ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&family=Poppins:wght@500;600;700&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <script>
        (function () {
            try {
                var t = localStorage.getItem('bn_theme') === 'dark' ? 'dark' : 'light';
                document.documentElement.setAttribute('data-bn-theme', t);
                document.documentElement.setAttribute('data-bs-theme', t);
            } catch (e) {}
        })();
    </script>
    <link href="<?= e(url('assets/css/style.css')) ?>?v=<?= @filemtime(ROOT_PATH . '/assets/css/style.css') ?: 1 ?>" rel="stylesheet">
</head>
<body class="bn-dashboard-body">

<header class="navbar bg-white border-bottom sticky-top bn-navbar">
    <div class="container-fluid px-3 px-lg-4">
        <div class="d-flex align-items-center gap-2">
            <button class="btn btn-outline-secondary btn-sm d-lg-none" type="button" data-bs-toggle="offcanvas" data-bs-target="#dashboardSidebar" aria-controls="dashboardSidebar">
                <i class="bi bi-list"></i>
            </button>
            <a class="navbar-brand d-flex align-items-center gap-2 fw-bold mb-0" href="<?= e(url('index.php')) ?>">
                <span class="bn-logo-mark"><i class="bi bi-book-half"></i></span>
                <span>BookNest</span>
            </a>
            <span class="bn-format-pill ms-1 d-none d-sm-inline"><?= e(ucfirst($role)) ?> Panel</span>
        </div>

        <div class="d-flex align-items-center gap-2">
            <button type="button" id="bnThemeToggle" class="btn btn-outline-secondary btn-sm bn-theme-toggle" title="Switch to Dark Mode" aria-label="Toggle dark mode">
                <i class="bi bi-moon-stars" id="bnThemeIcon"></i>
            </button>
            <a href="<?= e(url('index.php')) ?>" class="btn btn-outline-primary btn-sm d-none d-md-inline-block">
                <i class="bi bi-shop me-1"></i>Storefront
            </a>
            <span class="small text-muted d-none d-md-inline me-1">Hi, <?= e($user['name']) ?></span>
            <a href="<?= e(url('logout.php')) ?>" class="btn btn-outline-secondary btn-sm">Logout</a>
        </div>
    </div>
</header>

<div class="container-fluid">
    <div class="row">
        <!-- Sidebar (Desktop persistent, Mobile offcanvas) -->
        <aside class="col-lg-2 col-md-3 p-0 bn-sidebar-col">
            <div class="offcanvas-lg offcanvas-start bn-sidebar" tabindex="-1" id="dashboardSidebar" aria-labelledby="dashboardSidebarLabel">
                <div class="offcanvas-header border-bottom d-lg-none">
                    <h6 class="offcanvas-title fw-semibold" id="dashboardSidebarLabel"><?= e(ucfirst($role)) ?> Menu</h6>
                    <button type="button" class="btn-close" data-bs-dismiss="offcanvas" data-bs-target="#dashboardSidebar" aria-label="Close"></button>
                </div>
                <div class="offcanvas-body flex-column p-3">
                    <div class="bn-sidebar-user">
                        <div class="fw-semibold small text-navy text-truncate"><?= e($user['name']) ?></div>
                        <div class="text-muted text-truncate" style="font-size: 0.77rem;"><?= e($user['email']) ?></div>
                    </div>
                    <nav class="nav flex-column gap-1 w-100">
                        <?php foreach ($menus as $item): ?>
                            <a href="<?= e($item['href']) ?>"
                               class="nav-link bn-sidebar-link <?= $activeMenu === $item['key'] ? 'active' : '' ?>">
                                <span class="bn-sidebar-link-main">
                                    <i class="bi <?= e($item['icon']) ?> me-2"></i>
                                    <span class="text-truncate"><?= e($item['label']) ?></span>
                                </span>
                                <?php if ($item['key'] === 'cart'): ?>
                                    <span class="bn-sidebar-badge<?= (int)($item['badge'] ?? 0) <= 0 ? ' d-none' : '' ?>" data-bn-cart-badge data-cart-count-url="<?= e(url('cart_action.php?action=count')) ?>"><?= (int)($item['badge'] ?? 0) ?></span>
                                <?php elseif (!empty($item['badge']) && (int)$item['badge'] > 0): ?>
                                    <span class="bn-sidebar-badge"><?= (int)$item['badge'] ?></span>
                                <?php endif; ?>
                            </a>
                        <?php endforeach; ?>
                    </nav>
                </div>
            </div>
        </aside>

        <!-- Main Dashboard Content Area -->
        <main class="col-lg-10 bn-main-col px-3 px-md-4 py-4">
            <?= render_flashes() ?>
