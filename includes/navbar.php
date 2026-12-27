<?php
/**
 * Reusable Public Header & Navigation Bar
 * Expected optional variables: $pageTitle (string)
 */
$pageTitle = $pageTitle ?? APP_NAME . ' - ' . APP_TAGLINE;
$currentUser = current_user();
$cartCount = $currentUser ? get_cart_count(get_db(), (int)$currentUser['id']) : 0;
$currentScript = basename($_SERVER['SCRIPT_NAME'] ?? 'index.php');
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
<body class="d-flex flex-column min-vh-100">

<?php $isHomePage = ($currentScript === 'index.php'); ?>
<nav class="navbar navbar-expand-lg bg-white border-bottom sticky-top bn-navbar">
    <div class="container">
        <a class="navbar-brand d-flex align-items-center gap-2 fw-bold" href="<?= e(url('index.php')) ?>">
            <span class="bn-logo-mark"><i class="bi bi-book-half"></i></span>
            <span>BookNest</span>
        </a>

        <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#mainNavbar" aria-controls="mainNavbar" aria-expanded="false" aria-label="Toggle navigation">
            <span class="navbar-toggler-icon"></span>
        </button>

        <div class="collapse navbar-collapse gap-2" id="mainNavbar">
            <ul class="navbar-nav me-auto mb-2 mb-lg-0 ms-lg-2">
                <li class="nav-item">
                    <a class="nav-link <?= $currentScript === 'index.php' ? 'active' : '' ?>" href="<?= e(url('index.php')) ?>">Home</a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?= $currentScript === 'books.php' || $currentScript === 'book_details.php' ? 'active' : '' ?>" href="<?= e(url('books.php')) ?>">Browse Books</a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?= $currentScript === 'about.php' ? 'active' : '' ?>" href="<?= e(url('about.php')) ?>">About</a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?= $currentScript === 'contact.php' ? 'active' : '' ?>" href="<?= e(url('contact.php')) ?>">Contact</a>
                </li>
            </ul>

            <form method="GET" action="<?= e(url('books.php')) ?>"
                  id="bnNavSearchForm"
                  class="d-none d-xl-flex align-items-center me-1 bn-nav-search">
                <div class="input-group input-group-sm">
                    <input type="text" name="q" class="form-control" placeholder="Search title, author, or ISBN..." value="<?= e($_GET['q'] ?? '') ?>">
                    <button type="submit" class="btn btn-outline-secondary" aria-label="Search"><i class="bi bi-search"></i></button>
                </div>
            </form>

            <div class="d-flex flex-wrap flex-lg-nowrap align-items-center gap-2 bn-nav-actions">
                <?php if (!$currentUser || $currentUser['role'] === 'customer'): ?>
                    <a href="<?= e(url('customer/cart.php')) ?>" class="btn btn-outline-primary btn-sm">
                        <i class="bi bi-cart3 me-1"></i>Cart <span class="badge bg-primary ms-1" data-bn-cart-badge data-cart-count-url="<?= e(url('cart_action.php?action=count')) ?>"><?= $cartCount ?></span>
                    </a>
                <?php endif; ?>

                <button type="button" id="bnThemeToggle" class="btn btn-outline-secondary btn-sm bn-theme-toggle" title="Switch to Dark Mode" aria-label="Toggle dark mode">
                    <i class="bi bi-moon-stars" id="bnThemeIcon"></i>
                </button>

                <?php if ($currentUser): ?>
                    <div class="dropdown">
                        <button class="btn btn-primary btn-sm dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                            <i class="bi bi-person-circle me-1"></i><?= e($currentUser['name']) ?>
                        </button>
                        <ul class="dropdown-menu dropdown-menu-end shadow-sm">
                            <li class="dropdown-header small text-uppercase"><?= e($currentUser['role']) ?> Account</li>
                            <li>
                                <a class="dropdown-item small" href="<?= e(dashboard_url_for_role($currentUser['role'])) ?>">
                                    <i class="bi bi-speedometer2 me-2"></i><?= e(ucfirst($currentUser['role'])) ?> Dashboard
                                </a>
                            </li>
                            <?php if ($currentUser['role'] === 'customer'): ?>
                                <li><a class="dropdown-item small" href="<?= e(url('customer/orders.php')) ?>"><i class="bi bi-bag-check me-2"></i>My Orders</a></li>
                                <li><a class="dropdown-item small" href="<?= e(url('customer/notifications.php')) ?>"><i class="bi bi-bell me-2"></i>Notifications</a></li>
                                <li><a class="dropdown-item small" href="<?= e(url('customer/ebooks.php')) ?>"><i class="bi bi-file-earmark-pdf me-2"></i>My eBooks</a></li>
                            <?php elseif ($currentUser['role'] === 'author'): ?>
                                <li><a class="dropdown-item small" href="<?= e(url('author/subscription.php')) ?>"><i class="bi bi-award me-2"></i>Subscription</a></li>
                                <li><a class="dropdown-item small" href="<?= e(url('author/orders.php')) ?>"><i class="bi bi-box-seam me-2"></i>Customer Orders</a></li>
                                <li><a class="dropdown-item small" href="<?= e(url('author/shipping.php')) ?>"><i class="bi bi-truck me-2"></i>India Post Shipping</a></li>
                                <li><a class="dropdown-item small" href="<?= e(url('author/submit_book.php')) ?>"><i class="bi bi-plus-square me-2"></i>Submit a Book</a></li>
                                <li><a class="dropdown-item small" href="<?= e(url('author/sales.php')) ?>"><i class="bi bi-graph-up me-2"></i>Sales History</a></li>
                            <?php elseif ($currentUser['role'] === 'admin'): ?>
                                <li><a class="dropdown-item small" href="<?= e(url('admin/cashfree.php')) ?>"><i class="bi bi-qr-code-scan me-2"></i>Cashfree Easy Split</a></li>
                                <li><a class="dropdown-item small" href="<?= e(url('admin/demo_payments.php')) ?>"><i class="bi bi-qr-code me-2"></i>Demo Payments</a></li>
                                <li><a class="dropdown-item small" href="<?= e(url('admin/reports.php')) ?>"><i class="bi bi-award me-2"></i>Subscriptions &amp; Reports</a></li>
                                <li><a class="dropdown-item small" href="<?= e(url('admin/shipping.php')) ?>"><i class="bi bi-truck me-2"></i>India Post Shipments</a></li>
                                <li><a class="dropdown-item small" href="<?= e(url('admin/submissions.php')) ?>"><i class="bi bi-check2-square me-2"></i>Book Approvals</a></li>
                            <?php endif; ?>
                            <li><hr class="dropdown-divider"></li>
                            <li><a class="dropdown-item small text-danger" href="<?= e(url('logout.php')) ?>"><i class="bi bi-box-arrow-right me-2"></i>Logout</a></li>
                        </ul>
                    </div>
                <?php else: ?>
                    <a href="<?= e(url('login.php')) ?>" class="bn-nav-login">Login</a>
                    <a href="<?= e(url('register_author.php')) ?>" class="btn btn-outline-secondary btn-sm">Become an Author</a>
                    <a href="<?= e(url('register_customer.php')) ?>" class="btn btn-primary btn-sm">Register</a>
                <?php endif; ?>
            </div>
        </div>
    </div>
</nav>

<main class="flex-grow-1">
<?php
$flashHtml = render_flashes();
if ($flashHtml !== ''): ?>
    <div class="container mt-3">
        <?= $flashHtml ?>
    </div>
<?php endif; ?>
