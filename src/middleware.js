const crypto = require('crypto');
const fs = require('fs');
const os = require('os');
const path = require('path');
const multer = require('multer');
const config = require('./config');
const db = require('./db');
const h = require('./helpers');

const upload = multer({
  dest: path.join(os.tmpdir(), 'booknest_uploads'),
  limits: { fileSize: config.MAX_EBOOK_SIZE },
});

function setFlash(req, type, message) {
  if (!req.session) return;
  if (!Array.isArray(req.session.flash_messages)) {
    req.session.flash_messages = [];
  }
  req.session.flash_messages.push({ type, message });
}

function consumeFlashes(req) {
  if (!req.session || !Array.isArray(req.session.flash_messages)) return [];
  const msgs = req.session.flash_messages;
  req.session.flash_messages = [];
  return msgs;
}

function ensureCsrfToken(req) {
  if (!req.session) return '';
  if (!req.session.csrf_token) {
    req.session.csrf_token = crypto.randomBytes(32).toString('hex');
  }
  return req.session.csrf_token;
}

function verifyCsrf(req, res) {
  const token = String((req.body && req.body.csrf_token) || '');
  const expected = req.session && req.session.csrf_token ? String(req.session.csrf_token) : '';
  const a = Buffer.from(token);
  const b = Buffer.from(expected);
  if (!token || !expected || a.length !== b.length || !crypto.timingSafeEqual(a, b)) {
    setFlash(req, 'danger', 'Security check failed (invalid or expired form token). Please try again.');
    const back = req.get('Referer') || '/index.php';
    res.redirect(back);
    return false;
  }
  return true;
}

function getCurrentUser(req) {
  if (!req.session || !req.session.user_id) return null;
  if (req._cachedUser) return req._cachedUser;
  const user = db.get(
    'SELECT id, name, email, role, phone, address, city, state, pincode, status, created_at FROM users WHERE id = ? LIMIT 1',
    [req.session.user_id]
  );
  if (!user || user.status !== 'active') {
    req.session.user_id = null;
    req.session.user_role = null;
    return null;
  }
  req._cachedUser = user;
  return user;
}

function dashboardUrlForRole(role) {
  if (role === 'admin') return '/admin/dashboard.php';
  if (role === 'author') return '/author/dashboard.php';
  return '/customer/dashboard.php';
}

function requireLogin(req, res) {
  const user = getCurrentUser(req);
  if (!user) {
    setFlash(req, 'warning', 'Please log in to continue.');
    const redirectBack = req.originalUrl ? '?redirect=' + encodeURIComponent(req.originalUrl) : '';
    res.redirect('/login.php' + redirectBack);
    return null;
  }
  return user;
}

function requireRole(roles) {
  const allowed = Array.isArray(roles) ? roles : [roles];
  return (req, res, next) => {
    const user = requireLogin(req, res);
    if (!user) return;
    if (!allowed.includes(user.role)) {
      setFlash(req, 'danger', 'Access denied. You do not have permission to view that page.');
      res.status(403).redirect(dashboardUrlForRole(user.role));
      return;
    }
    req.currentUser = user;
    next();
  };
}

function requireActiveAuthorSubscription(req, res, authorId) {
  const state = h.getAuthorSellingState(authorId);
  if (!state.canPublishBooks) {
    const latest = h.getLatestSubscription(authorId);
    if (latest && latest.status === 'pending') {
      setFlash(req, 'warning', 'Your subscription payment is currently pending Admin verification. You can publish or edit books once approved.');
    } else if (state.trialCompleted) {
      setFlash(req, 'danger', 'Your Free Trial ended after your first successful order, and new orders are temporarily disabled. Purchase a subscription plan below to continue selling and publishing.');
    } else if (latest && latest.status === 'expired') {
      setFlash(req, 'danger', 'Your author subscription has expired. Please renew a subscription plan to upload, edit, or publish books.');
    } else if (latest && latest.status === 'suspended') {
      setFlash(req, 'danger', 'Your author subscription is suspended. Please contact BookNest Admin.');
    } else {
      setFlash(req, 'warning', 'An active author subscription is required to upload, edit, or publish books. Select a plan below.');
    }
    res.redirect('/author/subscription.php');
    return null;
  }
  return state.activeSub || { is_trial: true, plan_name: 'Free Trial (First Book & Sale)', status: 'active' };
}

let cssVer = 1;
let jsVer = 1;
try {
  cssVer = Math.floor(fs.statSync(path.join(config.ROOT_PATH, 'assets', 'css', 'style.css')).mtimeMs);
  jsVer = Math.floor(fs.statSync(path.join(config.ROOT_PATH, 'assets', 'js', 'main.js')).mtimeMs);
} catch (_) {}

function attachGlobals(req, res, next) {
  const currentUser = getCurrentUser(req);
  if (currentUser && !res.headersSent) {
    res.set('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
    res.set('Pragma', 'no-cache');
  }
  const csrfToken = ensureCsrfToken(req);
  const reqPath = (req.path || '/index.php').replace(/^\/+/, '');
  const scriptName = reqPath ? path.basename(reqPath) : 'index.php';

  res.locals.APP_NAME = config.APP_NAME;
  res.locals.APP_TAGLINE = config.APP_TAGLINE;
  res.locals.CURRENCY_SYMBOL = config.CURRENCY_SYMBOL;
  res.locals.CURRENCY_CODE = config.CURRENCY_CODE;
  res.locals.BLUE_DART_TRACKING_URL = config.BLUE_DART_TRACKING_URL;
  res.locals.COURIER_PARTNERS = config.COURIER_PARTNERS;
  res.locals.resolveCourierTrackingUrl = h.resolveCourierTrackingUrl;
  res.locals.BOOKNEST_SUBSCRIPTION_UPI_ID = config.getBooknestUpiId();
  res.locals.url = h.url;
  res.locals.formatPrice = h.formatPrice;
  res.locals.formatDate = h.formatDate;
  res.locals.coverUrl = h.coverUrl;
  res.locals.statusBadgeClass = h.statusBadgeClass;
  res.locals.statusLabel = h.statusLabel;
  res.locals.formatBadgeLabel = h.formatBadgeLabel;
  res.locals.dashboardUrlForRole = dashboardUrlForRole;
  res.locals.currentUser = currentUser;
  res.locals.cartCount = currentUser && currentUser.role === 'customer' ? h.getCartCount(currentUser.id) : 0;
  res.locals.csrfToken = csrfToken;
  res.locals.csrfField = () => `<input type="hidden" name="csrf_token" value="${csrfToken}">`;
  res.locals.consumeFlashes = () => consumeFlashes(req);
  res.locals.currentScript = scriptName;
  res.locals.currentYear = new Date().getFullYear();
  res.locals.query = req.query || {};
  res.locals.cssVer = cssVer;
  res.locals.jsVer = jsVer;

  next();
}

function getSidebarMenus(role, userId) {
  if (role === 'customer') {
    const cartCount = h.getCartCount(userId);
    const unreadNotifs = h.getUnreadNotificationsCount(userId);
    return [
      { key: 'dashboard', label: 'Dashboard', icon: 'bi-speedometer2', href: '/customer/dashboard.php' },
      { key: 'browse', label: 'Browse Books', icon: 'bi-search', href: '/books.php' },
      { key: 'cart', label: 'My Cart', badge: cartCount, icon: 'bi-cart3', href: '/customer/cart.php' },
      { key: 'orders', label: 'My Orders', icon: 'bi-bag-check', href: '/customer/orders.php' },
      { key: 'notifications', label: 'Notifications', badge: unreadNotifs, icon: 'bi-bell', href: '/customer/notifications.php' },
      { key: 'ebooks', label: 'Purchased eBooks', icon: 'bi-file-earmark-pdf', href: '/customer/ebooks.php' },
      { key: 'profile', label: 'My Profile', icon: 'bi-person-gear', href: '/customer/profile.php' },
    ];
  }
  if (role === 'author') {
    const authRow = h.getAuthorByUser(userId);
    const unreadNotifs = h.getUnreadNotificationsCount(userId);
    let pendingOrderCount = 0;
    let readyToShipCount = 0;
    if (authRow) {
      h.syncExpiredSubscriptions();
      pendingOrderCount = Number(db.scalar(
        `SELECT COUNT(*) FROM order_items oi INNER JOIN books b ON b.id = oi.book_id
         WHERE b.author_id = ? AND oi.author_approval_status = 'pending_author'`,
        [authRow.id]
      ) || 0);
      readyToShipCount = Number(db.scalar(
        `SELECT COUNT(*) FROM order_items oi
         INNER JOIN orders o ON o.id = oi.order_id
         INNER JOIN books b ON b.id = oi.book_id
         LEFT JOIN order_shipments os ON os.order_item_id = oi.id
         WHERE b.author_id = ? AND oi.format_type = 'physical' AND oi.author_approval_status = 'approved'
           AND o.order_status != 'cancelled' AND os.id IS NULL`,
        [authRow.id]
      ) || 0);
    }
    return [
      { key: 'dashboard', label: 'Dashboard', icon: 'bi-speedometer2', href: '/author/dashboard.php' },
      { key: 'notifications', label: 'Notifications', badge: unreadNotifs, icon: 'bi-bell', href: '/author/notifications.php' },
      { key: 'subscription', label: 'Subscription', icon: 'bi-award', href: '/author/subscription.php' },
      { key: 'orders', label: 'Customer Orders', badge: pendingOrderCount, icon: 'bi-box-seam', href: '/author/orders.php' },
      { key: 'shipping', label: 'Shipping & Courier', badge: readyToShipCount, icon: 'bi-truck', href: '/author/shipping.php' },
      { key: 'submit_book', label: 'Submit New Book', icon: 'bi-plus-square', href: '/author/submit_book.php' },
      { key: 'books', label: 'My Books & Prices', icon: 'bi-journal-bookmark', href: '/author/books.php' },
      { key: 'sales', label: 'Sales History', icon: 'bi-graph-up', href: '/author/sales.php' },
      { key: 'profile', label: 'Author Profile & Bank', icon: 'bi-person-badge', href: '/author/profile.php' },
    ];
  }
  h.syncExpiredSubscriptions();
  const pendingCount = Number(db.scalar("SELECT COUNT(*) FROM book_submissions WHERE submission_status = 'pending'") || 0);
  const flaggedPayCount = Number(db.scalar("SELECT COUNT(*) FROM payments WHERE verification_status = 'flagged'") || 0);
  const pendingSubCount = Number(db.scalar("SELECT COUNT(*) FROM author_subscriptions WHERE status = 'pending'") || 0);
  return [
    { key: 'dashboard', label: 'Dashboard', icon: 'bi-speedometer2', href: '/admin/dashboard.php' },
    { key: 'cashfree', label: 'Cashfree Easy Split', icon: 'bi-qr-code-scan', href: '/admin/cashfree.php' },
    { key: 'reports', label: 'Subscriptions & Reports', badge: pendingSubCount, icon: 'bi-award', href: '/admin/reports.php' },
    { key: 'submissions', label: 'Book Approvals', badge: pendingCount, icon: 'bi-check2-square', href: '/admin/submissions.php' },
    { key: 'books', label: 'Manage Books & Stock', icon: 'bi-book', href: '/admin/books.php' },
    { key: 'categories', label: 'Categories', icon: 'bi-tags', href: '/admin/categories.php' },
    { key: 'orders', label: 'Orders', icon: 'bi-box-seam', href: '/admin/orders.php' },
    { key: 'shipping', label: 'Courier Shipments', icon: 'bi-truck', href: '/admin/shipping.php' },
    { key: 'payments', label: 'Customer Payments', badge: flaggedPayCount, icon: 'bi-credit-card', href: '/admin/payments.php' },
    { key: 'customers', label: 'Customers', icon: 'bi-people', href: '/admin/customers.php' },
    { key: 'authors', label: 'Authors', icon: 'bi-pen', href: '/admin/authors.php' },
    { key: 'reviews', label: 'Reviews', icon: 'bi-chat-square-text', href: '/admin/reviews.php' },
    { key: 'messages', label: 'Contact Messages', icon: 'bi-envelope', href: '/admin/messages.php' },
  ];
}

function getBaseAppUrl(req) {
  const proto = (req.get('x-forwarded-proto') || req.protocol || 'http').split(',')[0].trim();
  const host = req.get('host') || `localhost:${config.PORT}`;
  return `${proto}://${host}`;
}

module.exports = {
  upload,
  setFlash,
  consumeFlashes,
  ensureCsrfToken,
  verifyCsrf,
  getCurrentUser,
  dashboardUrlForRole,
  requireLogin,
  requireRole,
  requireActiveAuthorSubscription,
  attachGlobals,
  getSidebarMenus,
  getBaseAppUrl,
};
