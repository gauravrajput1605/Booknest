const fs = require('fs');
const path = require('path');
const express = require('express');
const config = require('../config');
const db = require('../db');
const h = require('../helpers');
const mw = require('../middleware');
const cashfree = require('../services/cashfreeSandbox');
const emailService = require('../services/emailService');

const router = express.Router();
router.use(mw.requireRole('admin'));

function renderAdmin(req, res, view, data) {
  res.render(view, {
    ...data,
    user: req.currentUser,
    menus: mw.getSidebarMenus('admin', req.currentUser.id),
  });
}

router.get(['/dashboard.php', '/dashboard', '/'], (req, res) => {
  h.syncExpiredSubscriptions();
  const totalCustomers = Number(db.scalar("SELECT COUNT(*) FROM users WHERE role = 'customer'") || 0);
  const totalAuthors = Number(db.scalar('SELECT COUNT(*) FROM authors') || 0);
  const activeSubs = Number(db.scalar("SELECT COUNT(DISTINCT author_id) FROM author_subscriptions WHERE status = 'active' AND expiry_date > ?", [h.nowSql()]) || 0);
  const pendingSubs = Number(db.scalar("SELECT COUNT(*) FROM author_subscriptions WHERE status = 'pending'") || 0);
  const subRevenue = Number(db.scalar("SELECT COALESCE(SUM(amount), 0) FROM subscription_payments WHERE payment_status = 'approved'") || 0);
  const totalPublished = Number(db.scalar("SELECT COUNT(*) FROM books WHERE status = 'approved'") || 0);
  const totalPending = Number(db.scalar("SELECT COUNT(*) FROM book_submissions WHERE submission_status = 'pending'") || 0);
  const totalOrders = Number(db.scalar('SELECT COUNT(*) FROM orders') || 0);
  const flaggedPayments = Number(db.scalar("SELECT COUNT(*) FROM payments WHERE verification_status = 'flagged'") || 0);

  const pendingBooks = db.all(
    `SELECT bs.id AS submission_id, bs.submitted_at, b.id AS book_id, b.title, a.pen_name AS author_name, c.name AS category_name
     FROM book_submissions bs INNER JOIN books b ON b.id = bs.book_id INNER JOIN authors a ON a.id = bs.author_id INNER JOIN categories c ON c.id = b.category_id
     WHERE bs.submission_status = 'pending' ORDER BY bs.submitted_at DESC LIMIT 5`
  );
  const recentOrders = db.all(
    `SELECT o.order_number, o.total_amount, o.payment_status, o.order_status, o.created_at, u.name AS customer_name
     FROM orders o INNER JOIN users u ON u.id = o.user_id ORDER BY o.created_at DESC LIMIT 5`
  );

  renderAdmin(req, res, 'admin/dashboard', {
    pageTitle: `Admin Dashboard - ${config.APP_NAME}`,
    activeMenu: 'dashboard',
    totalCustomers,
    totalAuthors,
    activeSubs,
    pendingSubs,
    subRevenue,
    totalPublished,
    totalPending,
    totalOrders,
    flaggedPayments,
    pendingBooks,
    recentOrders,
  });
});

router.all(['/submissions.php', '/submissions'], (req, res) => {
  const user = req.currentUser;
  if (req.method === 'POST') {
    if (!mw.verifyCsrf(req, res)) return;
    const submissionId = parseInt(req.body.submission_id || '0', 10) || 0;
    const bookId = parseInt(req.body.book_id || '0', 10) || 0;
    const decision = String(req.body.decision || '').trim();
    const remarks = String(req.body.admin_remarks || '').trim();
    if (submissionId > 0 && bookId > 0 && ['approved', 'rejected'].includes(decision)) {
      const now = h.nowSql();
      db.transaction(() => {
        db.run('UPDATE book_submissions SET submission_status = ?, admin_remarks = ?, reviewed_by = ?, reviewed_at = ? WHERE id = ? AND book_id = ?', [decision, remarks || null, user.id, now, submissionId, bookId]);
        db.run("UPDATE books SET status = ?, published_at = CASE WHEN ? = 'approved' THEN COALESCE(published_at, ?) ELSE published_at END WHERE id = ?", [decision, decision, now, bookId]);
      });
      mw.setFlash(req, 'success', `Book submission marked as ${h.statusLabel(decision)}.`);
    }
    return res.redirect('/admin/submissions.php');
  }

  let filter = String(req.query.status || 'pending').trim();
  if (!['pending', 'approved', 'rejected', 'all'].includes(filter)) filter = 'pending';
  const where = filter === 'all' ? '' : 'WHERE bs.submission_status = ?';
  const submissions = db.all(
    `SELECT bs.*, b.title, b.isbn, b.description, b.cover_image, b.ebook_file, b.language, b.pages,
            a.pen_name AS author_name, c.name AS category_name,
            MAX(CASE WHEN bf.format_type = 'ebook' AND bf.is_available = 1 THEN bp.price END) AS ebook_price,
            MAX(CASE WHEN bf.format_type = 'physical' AND bf.is_available = 1 THEN bp.price END) AS physical_price,
            COALESCE(inv.stock_quantity, 0) AS stock_quantity
     FROM book_submissions bs INNER JOIN books b ON b.id = bs.book_id INNER JOIN authors a ON a.id = bs.author_id
     INNER JOIN categories c ON c.id = b.category_id LEFT JOIN book_formats bf ON bf.book_id = b.id
     LEFT JOIN book_prices bp ON bp.book_id = b.id AND bp.format_type = bf.format_type LEFT JOIN inventory inv ON inv.book_id = b.id
     ${where} GROUP BY bs.id ORDER BY bs.submitted_at DESC`,
    filter === 'all' ? [] : [filter]
  );

  renderAdmin(req, res, 'admin/submissions', {
    pageTitle: `Book Approvals - ${config.APP_NAME}`,
    activeMenu: 'submissions',
    filter,
    submissions,
  });
});

router.all(['/books.php', '/books'], (req, res) => {
  if (req.method === 'POST') {
    if (!mw.verifyCsrf(req, res)) return;
    const bookId = parseInt(req.body.book_id || '0', 10) || 0;
    const ebookPrice = String(req.body.ebook_price || '').trim();
    const physicalPrice = String(req.body.physical_price || '').trim();
    const stockQty = Math.max(0, parseInt(req.body.stock_quantity || '0', 10) || 0);
    const isFeatured = req.body.is_featured !== undefined ? 1 : 0;
    const status = String(req.body.status || 'approved').trim();
    if (bookId > 0 && ['approved', 'pending', 'rejected', 'archived'].includes(status)) {
      db.transaction(() => {
        db.run('UPDATE books SET is_featured = ?, status = ? WHERE id = ?', [isFeatured, status, bookId]);
        if (ebookPrice && Number(ebookPrice) > 0) {
          db.run("INSERT INTO book_prices (book_id, format_type, price) VALUES (?, 'ebook', ?) ON CONFLICT(book_id, format_type) DO UPDATE SET price = excluded.price", [bookId, Math.round(Number(ebookPrice) * 100) / 100]);
        }
        if (physicalPrice && Number(physicalPrice) > 0) {
          db.run("INSERT INTO book_prices (book_id, format_type, price) VALUES (?, 'physical', ?) ON CONFLICT(book_id, format_type) DO UPDATE SET price = excluded.price", [bookId, Math.round(Number(physicalPrice) * 100) / 100]);
        }
        db.run('INSERT INTO inventory (book_id, stock_quantity, low_stock_threshold) VALUES (?, ?, 5) ON CONFLICT(book_id) DO UPDATE SET stock_quantity = excluded.stock_quantity', [bookId, stockQty]);
      });
      mw.setFlash(req, 'success', 'Book pricing, stock, and status updated.');
    }
    return res.redirect('/admin/books.php');
  }

  const books = db.all(
    `SELECT b.*, a.pen_name AS author_name, c.name AS category_name,
            MAX(CASE WHEN bf.format_type = 'ebook' AND bf.is_available = 1 THEN bp.price END) AS ebook_price,
            MAX(CASE WHEN bf.format_type = 'physical' AND bf.is_available = 1 THEN bp.price END) AS physical_price,
            COALESCE(inv.stock_quantity, 0) AS stock_quantity
     FROM books b INNER JOIN authors a ON a.id = b.author_id INNER JOIN categories c ON c.id = b.category_id
     LEFT JOIN book_formats bf ON bf.book_id = b.id LEFT JOIN book_prices bp ON bp.book_id = b.id AND bp.format_type = bf.format_type
     LEFT JOIN inventory inv ON inv.book_id = b.id GROUP BY b.id ORDER BY b.created_at DESC`
  );
  renderAdmin(req, res, 'admin/books', { pageTitle: `Manage Books & Stock - ${config.APP_NAME}`, activeMenu: 'books', books });
});

router.all(['/categories.php', '/categories'], (req, res) => {
  if (req.method === 'POST') {
    if (!mw.verifyCsrf(req, res)) return;
    const action = String(req.body.action || '').trim();
    if (action === 'create') {
      const name = String(req.body.name || '').trim();
      const desc = String(req.body.description || '').trim();
      if (!name) mw.setFlash(req, 'danger', 'Category name is required.');
      else {
        db.run('INSERT INTO categories (name, slug, description) VALUES (?, ?, ?)', [name, h.makeSlug(name, 'categories'), desc || null]);
        mw.setFlash(req, 'success', 'Category added successfully.');
      }
    } else if (action === 'update') {
      const id = parseInt(req.body.id || '0', 10) || 0;
      const name = String(req.body.name || '').trim();
      const desc = String(req.body.description || '').trim();
      if (id > 0 && name) {
        db.run('UPDATE categories SET name = ?, slug = ?, description = ? WHERE id = ?', [name, h.makeSlug(name, 'categories', id), desc || null, id]);
        mw.setFlash(req, 'success', 'Category updated.');
      }
    } else if (action === 'delete') {
      const id = parseInt(req.body.id || '0', 10) || 0;
      const cnt = Number(db.scalar('SELECT COUNT(*) FROM books WHERE category_id = ?', [id]) || 0);
      if (cnt > 0) mw.setFlash(req, 'danger', 'Cannot delete this category because books are assigned to it.');
      else { db.run('DELETE FROM categories WHERE id = ?', [id]); mw.setFlash(req, 'info', 'Category deleted.'); }
    }
    return res.redirect('/admin/categories.php');
  }

  const categories = db.all('SELECT c.*, COUNT(b.id) AS book_count FROM categories c LEFT JOIN books b ON b.category_id = c.id GROUP BY c.id ORDER BY c.name ASC');
  renderAdmin(req, res, 'admin/categories', { pageTitle: `Manage Categories - ${config.APP_NAME}`, activeMenu: 'categories', categories });
});

router.all(['/orders.php', '/orders'], (req, res) => {
  const user = req.currentUser;
  if (req.method === 'POST') {
    if (!mw.verifyCsrf(req, res)) return;
    const orderId = parseInt(req.body.order_id || '0', 10) || 0;
    const newStatus = String(req.body.order_status || '').trim();
    if (orderId > 0 && ['placed', 'processing', 'shipped', 'delivered', 'completed', 'cancelled'].includes(newStatus)) {
      if (['processing', 'shipped', 'delivered', 'completed'].includes(newStatus)) {
        const unapproved = Number(db.scalar("SELECT COUNT(*) FROM order_items WHERE order_id = ? AND format_type = 'physical' AND author_approval_status != 'approved'", [orderId]) || 0);
        if (unapproved > 0) {
          mw.setFlash(req, 'danger', 'Physical Book Rule: Author approval is compulsory before processing or shipping physical books.');
          return res.redirect('/admin/orders.php');
        }
      }
      db.transaction(() => {
        db.run('UPDATE orders SET order_status = ? WHERE id = ?', [newStatus, orderId]);
        if (['delivered', 'completed'].includes(newStatus)) {
          const payRow = db.get('SELECT id, payment_method, status FROM payments WHERE order_id = ? LIMIT 1', [orderId]);
          const now = h.nowSql();
          if (payRow && payRow.payment_method === 'cod' && payRow.status !== 'success') {
            db.run("UPDATE orders SET payment_status = 'paid' WHERE id = ?", [orderId]);
            db.run("UPDATE payments SET status = 'success', verification_status = 'verified', verified_by = ?, verified_at = ?, paid_at = ?, verification_remarks = 'Cash collected on delivery (0% commission)' WHERE id = ?", [user.id, now, now, payRow.id]);
            h.logPaymentAudit(payRow.id, orderId, user.id, 'admin', 'cod_payment_collected', `COD cash collected upon delivery for Order #${orderId}`, req.ip);
          }
          if (newStatus === 'delivered') {
            db.run("UPDATE order_shipments SET shipping_status = 'delivered', delivered_at = COALESCE(delivered_at, ?) WHERE order_id = ? AND shipping_status != 'delivered'", [now, orderId]);
            const oRow = db.get('SELECT user_id, order_number FROM orders WHERE id = ? LIMIT 1', [orderId]);
            if (oRow) h.createBooknestNotification(oRow.user_id, orderId, null, 'order_delivered', 'Order Delivered', `Your order #${oRow.order_number} has been confirmed delivered.`);
          }
        }
      });
      mw.setFlash(req, 'success', `Order status updated to ${h.statusLabel(newStatus)}.`);
    }
    return res.redirect('/admin/orders.php');
  }

  const orders = db.all(
    `SELECT o.*, u.name AS customer_name, u.email AS customer_email,
            p.id AS payment_id, p.utr_number, p.verification_status, p.is_suspicious,
            SUM(CASE WHEN oi.format_type = 'physical' THEN 1 ELSE 0 END) AS physical_count,
            SUM(CASE WHEN oi.format_type = 'physical' AND oi.author_approval_status = 'pending_author' THEN 1 ELSE 0 END) AS pending_author_count,
            SUM(CASE WHEN oi.format_type = 'physical' AND oi.author_approval_status = 'rejected' THEN 1 ELSE 0 END) AS rejected_author_count,
            GROUP_CONCAT(b.title || ' (' || oi.format_type || ' x' || oi.quantity || ')', '; ') AS items_summary
     FROM orders o INNER JOIN users u ON u.id = o.user_id
     LEFT JOIN payments p ON p.order_id = o.id LEFT JOIN order_items oi ON oi.order_id = o.id LEFT JOIN books b ON b.id = oi.book_id
     GROUP BY o.id ORDER BY o.created_at DESC`
  );
  renderAdmin(req, res, 'admin/orders', { pageTitle: `Manage Orders - ${config.APP_NAME}`, activeMenu: 'orders', orders });
});

router.all(['/shipping.php', '/shipping'], async (req, res) => {
  const user = req.currentUser;
  if (req.method === 'POST') {
    if (!mw.verifyCsrf(req, res)) return;
    const action = String(req.body.action || '').trim();
    const shipmentId = parseInt(req.body.shipment_id || '0', 10) || 0;
    if (shipmentId > 0 && ['approve_correction', 'reject_correction', 'confirm_delivered'].includes(action)) {
      try {
        let shouldSendDeliveredEmail = false;
        db.transaction(() => {
          const ship = db.get(
            `SELECT s.*, o.order_number, o.user_id AS customer_id, b.title AS book_title
             FROM order_shipments s INNER JOIN orders o ON o.id = s.order_id INNER JOIN order_items oi ON oi.id = s.order_item_id INNER JOIN books b ON b.id = oi.book_id
             WHERE s.id = ? LIMIT 1`,
            [shipmentId]
          );
          if (!ship) throw new Error('Shipment record not found.');
          const now = h.nowSql();
          if (action === 'approve_correction') {
            db.run("UPDATE order_shipments SET is_locked = 0, correction_status = 'approved', correction_unlocked_by = ?, correction_unlocked_at = ? WHERE id = ?", [user.id, now, shipmentId]);
            mw.setFlash(req, 'success', `Unlocked tracking number for Shipment #${shipmentId}.`);
          } else if (action === 'reject_correction') {
            db.run("UPDATE order_shipments SET is_locked = 1, correction_requested = 0, correction_status = 'rejected' WHERE id = ?", [shipmentId]);
            mw.setFlash(req, 'info', 'Tracking correction request rejected.');
          } else if (action === 'confirm_delivered') {
            if (ship.shipping_status !== 'delivered') {
              db.run("UPDATE order_shipments SET shipping_status = 'delivered', delivered_at = ? WHERE id = ?", [now, shipmentId]);
              const rem = Number(db.scalar("SELECT COUNT(*) FROM order_items oi LEFT JOIN order_shipments os ON os.order_item_id = oi.id WHERE oi.order_id = ? AND oi.format_type = 'physical' AND COALESCE(os.shipping_status, 'pending') != 'delivered'", [ship.order_id]) || 0);
              if (rem === 0) {
                db.run("UPDATE orders SET order_status = 'delivered' WHERE id = ?", [ship.order_id]);
                const payRow = db.get('SELECT id, payment_method, status FROM payments WHERE order_id = ? LIMIT 1', [ship.order_id]);
                if (payRow && payRow.payment_method === 'cod' && payRow.status !== 'success') {
                  db.run("UPDATE orders SET payment_status = 'paid' WHERE id = ?", [ship.order_id]);
                  db.run("UPDATE payments SET status = 'success', verification_status = 'verified', verified_by = ?, verified_at = ?, paid_at = ?, verification_remarks = 'Cash collected on delivery' WHERE id = ?", [user.id, now, now, payRow.id]);
                  h.logPaymentAudit(payRow.id, ship.order_id, user.id, 'admin', 'cod_payment_collected', `COD cash collected for Order #${ship.order_number}`, req.ip);
                }
              }
              h.createBooknestNotification(ship.customer_id, ship.order_id, ship.order_item_id, 'order_delivered', 'Order Delivered', `Your physical book "${ship.book_title}" (Order #${ship.order_number}, Consignment ${ship.consignment_number}) has been confirmed delivered.`);
              shouldSendDeliveredEmail = true;
            }
            mw.setFlash(req, 'success', `Shipment #${shipmentId} marked as Delivered and customer notified.`);
          }
        });
        if (shouldSendDeliveredEmail) {
          await emailService.sendOrderDeliveredEmail(shipmentId, mw.getBaseAppUrl(req));
        }
      } catch (err) {
        mw.setFlash(req, 'danger', err.message);
      }
    }
    return res.redirect('/admin/shipping.php');
  }

  let filter = String(req.query.filter || 'all').trim();
  if (!['all', 'shipped', 'delivered', 'corrections'].includes(filter)) filter = 'all';
  let where = '';
  if (filter === 'shipped') where = "WHERE s.shipping_status = 'shipped'";
  else if (filter === 'delivered') where = "WHERE s.shipping_status = 'delivered'";
  else if (filter === 'corrections') where = "WHERE s.correction_status = 'pending_admin'";

  const shipments = db.all(
    `SELECT s.*, o.order_number, u.name AS customer_name, a.pen_name AS author_name, b.title AS book_title
     FROM order_shipments s INNER JOIN orders o ON o.id = s.order_id INNER JOIN users u ON u.id = o.user_id
     INNER JOIN authors a ON a.id = s.author_id INNER JOIN order_items oi ON oi.id = s.order_item_id INNER JOIN books b ON b.id = oi.book_id
     ${where} ORDER BY (s.correction_status = 'pending_admin') DESC, s.dispatch_date DESC, s.id DESC`
  );
  const pendingCorr = Number(db.scalar("SELECT COUNT(*) FROM order_shipments WHERE correction_status = 'pending_admin'") || 0);
  renderAdmin(req, res, 'admin/shipping', { pageTitle: `Courier Shipments - ${config.APP_NAME}`, activeMenu: 'shipping', filter, shipments, pendingCorr });
});

router.all(['/payments.php', '/payments'], (req, res) => {
  const user = req.currentUser;
  if (req.method === 'POST') {
    if (!mw.verifyCsrf(req, res)) return;
    const paymentId = parseInt(req.body.payment_id || '0', 10) || 0;
    const action = String(req.body.action || '').trim();
    const remarks = String(req.body.verification_remarks || '').trim();

    if (paymentId > 0 && ['verify', 'reject_revoke', 'revoke_ebook', 'restore_ebook'].includes(action)) {
      try {
        db.transaction(() => {
          const pay = db.get('SELECT p.*, o.order_number, o.order_status FROM payments p INNER JOIN orders o ON o.id = p.order_id WHERE p.id = ? LIMIT 1', [paymentId]);
          if (!pay) throw new Error('Payment record not found.');
          const orderId = pay.order_id;
          const orderItems = db.all('SELECT oi.*, b.author_id FROM order_items oi INNER JOIN books b ON b.id = oi.book_id WHERE oi.order_id = ?', [orderId]);
          const now = h.nowSql();

          if (action === 'verify') {
            db.run("UPDATE payments SET verification_status = 'verified', status = 'success', is_suspicious = 0, verified_by = ?, verified_at = ?, paid_at = COALESCE(paid_at, ?), verification_remarks = ? WHERE id = ?", [user.id, now, now, remarks || 'Verified by Admin', paymentId]);
            db.run("UPDATE orders SET payment_status = 'paid' WHERE id = ?", [orderId]);
            let physPending = false;
            let physAny = false;
            for (const it of orderItems) {
              if (it.format_type === 'ebook') {
                db.run("UPDATE order_items SET ebook_access = 'unlocked', author_approval_status = 'approved', author_reviewed_by = ?, author_reviewed_at = ? WHERE id = ?", [user.id, now, it.id]);
              } else {
                physAny = true;
                if (it.author_approval_status === 'pending_author') physPending = true;
              }
            }
            if (!physPending) {
              db.run("UPDATE orders SET order_status = CASE WHEN order_status = 'placed' THEN ? ELSE order_status END WHERE id = ?", [physAny ? 'processing' : 'completed', orderId]);
            }
            h.logPaymentAudit(paymentId, orderId, user.id, 'admin', 'admin_verified_payment', `Admin verified Payment #${paymentId}`, req.ip);
            mw.setFlash(req, 'success', `Payment #${paymentId} marked as Verified.`);
          } else if (action === 'reject_revoke') {
            db.run("UPDATE payments SET verification_status = 'rejected', status = 'failed', verified_by = ?, verified_at = ?, verification_remarks = ? WHERE id = ?", [user.id, now, remarks || 'Rejected by Admin', paymentId]);
            db.run("UPDATE orders SET payment_status = 'rejected', order_status = 'cancelled' WHERE id = ?", [orderId]);
            for (const it of orderItems) {
              if (it.format_type === 'ebook') db.run("UPDATE order_items SET ebook_access = 'revoked' WHERE id = ?", [it.id]);
              else if (it.author_approval_status !== 'rejected') {
                db.run('UPDATE inventory SET stock_quantity = stock_quantity + ? WHERE book_id = ?', [it.quantity, it.book_id]);
                db.run("UPDATE order_items SET author_approval_status = 'rejected', author_remarks = 'Rejected by Admin' WHERE id = ?", [it.id]);
              }
            }
            h.logPaymentAudit(paymentId, orderId, user.id, 'admin', 'admin_rejected_payment', `Admin rejected Payment #${paymentId}`, req.ip);
            mw.setFlash(req, 'warning', 'Payment rejected and access updated.');
          } else if (action === 'revoke_ebook') {
            db.run("UPDATE order_items SET ebook_access = 'revoked' WHERE order_id = ? AND format_type = 'ebook'", [orderId]);
            db.run('UPDATE payments SET verification_remarks = ? WHERE id = ?', [remarks || 'eBook access revoked by Admin', paymentId]);
            h.logPaymentAudit(paymentId, orderId, user.id, 'admin', 'ebook_access_revoked', `Revoked eBook access for Order ${pay.order_number}`, req.ip);
            mw.setFlash(req, 'warning', `eBook access revoked for Order #${pay.order_number}.`);
          } else if (action === 'restore_ebook') {
            db.run("UPDATE order_items SET ebook_access = 'unlocked' WHERE order_id = ? AND format_type = 'ebook'", [orderId]);
            h.logPaymentAudit(paymentId, orderId, user.id, 'admin', 'ebook_access_restored', `Restored eBook access for Order ${pay.order_number}`, req.ip);
            mw.setFlash(req, 'success', `eBook access restored for Order #${pay.order_number}.`);
          }
        });
      } catch (err) {
        mw.setFlash(req, 'danger', err.message);
      }
    }
    return res.redirect('/admin/payments.php');
  }

  let filter = String(req.query.filter || 'all').trim();
  if (!['all', 'flagged', 'pending_author', 'auto_unlocked', 'verified', 'rejected'].includes(filter)) filter = 'all';
  const where = filter === 'all' ? '' : 'WHERE p.verification_status = ?';
  const payments = db.all(
    `SELECT p.*, o.order_number, o.order_status, u.name AS customer_name, u.email AS customer_email, a.pen_name AS primary_author_name,
            SUM(CASE WHEN oi.format_type = 'ebook' THEN 1 ELSE 0 END) AS ebook_items,
            SUM(CASE WHEN oi.format_type = 'ebook' AND oi.ebook_access = 'revoked' THEN 1 ELSE 0 END) AS revoked_ebooks,
            SUM(CASE WHEN oi.format_type = 'physical' THEN 1 ELSE 0 END) AS physical_items
     FROM payments p INNER JOIN orders o ON o.id = p.order_id INNER JOIN users u ON u.id = p.user_id
     LEFT JOIN authors a ON a.id = p.author_id LEFT JOIN order_items oi ON oi.order_id = o.id
     ${where} GROUP BY p.id ORDER BY (p.verification_status = 'flagged') DESC, p.created_at DESC`,
    filter === 'all' ? [] : [filter]
  );
  const auditLogs = db.all(
    `SELECT l.*, o.order_number, u.name AS actor_name FROM payment_audit_logs l
     LEFT JOIN orders o ON o.id = l.order_id LEFT JOIN users u ON u.id = l.actor_user_id
     ORDER BY l.created_at DESC, l.id DESC LIMIT 40`
  );
  renderAdmin(req, res, 'admin/payments', { pageTitle: `Payment Proofs & Verification - ${config.APP_NAME}`, activeMenu: 'payments', filter, payments, auditLogs });
});

router.all(['/reports.php', '/reports'], async (req, res) => {
  const user = req.currentUser;
  h.syncExpiredSubscriptions();

  if (req.method === 'POST') {
    if (!mw.verifyCsrf(req, res)) return;
    const action = String(req.body.action || '').trim();

    if (action === 'create_plan') {
      const name = String(req.body.name || '').trim();
      const price = Number(req.body.price || 0);
      const duration = parseInt(req.body.duration_days || '0', 10) || 0;
      const desc = String(req.body.description || '').trim();
      const isActive = req.body.is_active !== undefined ? 1 : 0;
      if (!name || price <= 0 || duration <= 0) mw.setFlash(req, 'danger', 'Plan name, positive price, and positive duration days are required.');
      else {
        db.run('INSERT INTO subscription_plans (name, slug, price, duration_days, description, is_active) VALUES (?, ?, ?, ?, ?, ?)',
          [name, h.makeSlug(name, 'subscription_plans'), Math.round(price * 100) / 100, duration, desc || null, isActive]);
        mw.setFlash(req, 'success', `Subscription plan "${name}" created.`);
      }
      return res.redirect('/admin/reports.php#plansSection');
    }

    if (action === 'update_plan') {
      const planId = parseInt(req.body.plan_id || '0', 10) || 0;
      const name = String(req.body.name || '').trim();
      const price = Number(req.body.price || 0);
      const duration = parseInt(req.body.duration_days || '0', 10) || 0;
      const desc = String(req.body.description || '').trim();
      const isActive = req.body.is_active !== undefined ? 1 : 0;
      if (planId <= 0 || !name || price <= 0 || duration <= 0) mw.setFlash(req, 'danger', 'Valid plan name, price, and duration days are required.');
      else {
        db.run('UPDATE subscription_plans SET name = ?, slug = ?, price = ?, duration_days = ?, description = ?, is_active = ? WHERE id = ?',
          [name, h.makeSlug(name, 'subscription_plans', planId), Math.round(price * 100) / 100, duration, desc || null, isActive, planId]);
        mw.setFlash(req, 'success', `Subscription plan "${name}" updated.`);
      }
      return res.redirect('/admin/reports.php#plansSection');
    }

    if (['approve_sub', 'reject_sub', 'extend_sub', 'suspend_sub'].includes(action)) {
      const subscriptionId = parseInt(req.body.subscription_id || '0', 10) || 0;
      const remarks = String(req.body.admin_remarks || '').trim();
      if (subscriptionId > 0) {
        try {
          let sendActivatedEmail = false;
          db.transaction(() => {
            const sub = db.get(
              `SELECT s.*, p.duration_days, p.name AS plan_name, sp.id AS sub_payment_id
               FROM author_subscriptions s INNER JOIN subscription_plans p ON p.id = s.plan_id
               LEFT JOIN subscription_payments sp ON sp.subscription_id = s.id WHERE s.id = ? LIMIT 1`,
              [subscriptionId]
            );
            if (!sub) throw new Error('Subscription record not found.');
            const now = h.nowSql();
            const days = Math.max(1, Number(sub.duration_days));
            if (action === 'approve_sub') {
              const curActive = db.get("SELECT id, start_date, expiry_date FROM author_subscriptions WHERE author_id = ? AND status = 'active' AND id != ? AND expiry_date > ? ORDER BY expiry_date DESC LIMIT 1", [sub.author_id, subscriptionId, now]);
              let startDate = now;
              let expiryDate = h.addDaysSql(null, days);
              if (curActive) {
                startDate = curActive.start_date || now;
                expiryDate = h.addDaysSql(curActive.expiry_date, days);
                db.run("UPDATE author_subscriptions SET status = 'expired' WHERE author_id = ? AND status = 'active' AND id != ?", [sub.author_id, subscriptionId]);
              }
              db.run("UPDATE author_subscriptions SET status = 'active', start_date = ?, expiry_date = ?, admin_remarks = ?, reviewed_by = ?, reviewed_at = ? WHERE id = ?", [startDate, expiryDate, remarks || 'Approved after bank UTR verification', user.id, now, subscriptionId]);
              if (sub.sub_payment_id) db.run("UPDATE subscription_payments SET payment_status = 'approved', rejection_reason = NULL, verified_by = ?, verified_at = ? WHERE id = ?", [user.id, now, sub.sub_payment_id]);
              h.markAuthorTrialCompletedOnSubscribe(sub.author_id, sub.plan_name);
              sendActivatedEmail = true;
              mw.setFlash(req, 'success', `Subscription #${subscriptionId} approved until ${h.formatDate(expiryDate)}.`);
            } else if (action === 'reject_sub') {
              const reason = remarks || 'Payment could not be verified in bank records.';
              db.run("UPDATE author_subscriptions SET status = 'rejected', admin_remarks = ?, reviewed_by = ?, reviewed_at = ? WHERE id = ?", [reason, user.id, now, subscriptionId]);
              if (sub.sub_payment_id) db.run("UPDATE subscription_payments SET payment_status = 'rejected', rejection_reason = ?, verified_by = ?, verified_at = ? WHERE id = ?", [reason, user.id, now, sub.sub_payment_id]);
              mw.setFlash(req, 'warning', `Subscription #${subscriptionId} rejected.`);
            } else if (action === 'extend_sub') {
              const extraDays = Math.max(1, Math.min(3650, parseInt(req.body.extend_days || '30', 10) || 30));
              const base = sub.expiry_date && new Date(sub.expiry_date.replace(' ', 'T')).getTime() > Date.now() ? sub.expiry_date : null;
              const newExpiry = h.addDaysSql(base, extraDays);
              const startDate = sub.start_date || now;
              db.run("UPDATE author_subscriptions SET status = 'expired' WHERE author_id = ? AND status = 'active' AND id != ?", [sub.author_id, subscriptionId]);
              db.run("UPDATE author_subscriptions SET status = 'active', start_date = ?, expiry_date = ?, admin_remarks = ?, reviewed_by = ?, reviewed_at = ? WHERE id = ?", [startDate, newExpiry, remarks || `Extended by +${extraDays} days`, user.id, now, subscriptionId]);
              h.markAuthorTrialCompletedOnSubscribe(sub.author_id, sub.plan_name);
              sendActivatedEmail = true;
              mw.setFlash(req, 'success', `Subscription #${subscriptionId} extended by ${extraDays} days.`);
            } else if (action === 'suspend_sub') {
              db.run("UPDATE author_subscriptions SET status = 'suspended', admin_remarks = ?, reviewed_by = ?, reviewed_at = ? WHERE id = ?", [remarks || 'Suspended by Admin', user.id, now, subscriptionId]);
              mw.setFlash(req, 'warning', `Subscription #${subscriptionId} suspended.`);
            }
          });
          if (sendActivatedEmail) {
            await emailService.sendAuthorSubscriptionActivatedEmail(subscriptionId, mw.getBaseAppUrl(req));
          }
        } catch (err) {
          mw.setFlash(req, 'danger', err.message);
        }
      }
      return res.redirect('/admin/reports.php#subscriptionsSection');
    }
  }

  const totalAuthors = Number(db.scalar('SELECT COUNT(*) FROM authors') || 0);
  const activeSubscribers = Number(db.scalar("SELECT COUNT(DISTINCT author_id) FROM author_subscriptions WHERE status = 'active' AND expiry_date > ?", [h.nowSql()]) || 0);
  const pendingSubsCount = Number(db.scalar("SELECT COUNT(*) FROM author_subscriptions WHERE status = 'pending'") || 0);
  const expiredSubsCount = Number(db.scalar("SELECT COUNT(*) FROM author_subscriptions WHERE status = 'expired'") || 0);
  const subRevenue = Number(db.scalar("SELECT COALESCE(SUM(amount), 0) FROM subscription_payments WHERE payment_status = 'approved'") || 0);

  const bookStats = db.get(
    `SELECT COUNT(DISTINCT o.id) AS total_orders,
            COALESCE(SUM(oi.quantity), 0) AS total_books_sold,
            COALESCE(SUM(CASE WHEN oi.format_type = 'ebook' THEN oi.quantity ELSE 0 END), 0) AS ebook_units,
            COALESCE(SUM(CASE WHEN oi.format_type = 'ebook' THEN oi.subtotal ELSE 0 END), 0) AS ebook_revenue,
            COALESCE(SUM(CASE WHEN oi.format_type = 'physical' THEN oi.quantity ELSE 0 END), 0) AS physical_units,
            COALESCE(SUM(CASE WHEN oi.format_type = 'physical' THEN oi.subtotal ELSE 0 END), 0) AS physical_revenue
     FROM order_items oi INNER JOIN orders o ON o.id = oi.order_id WHERE o.payment_status = 'paid'`
  ) || { total_orders: 0, total_books_sold: 0, ebook_units: 0, ebook_revenue: 0, physical_units: 0, physical_revenue: 0 };

  let subFilter = String(req.query.sub_status || 'all').trim();
  if (!['all', 'pending', 'active', 'expired', 'rejected', 'suspended'].includes(subFilter)) subFilter = 'all';
  const subWhere = subFilter === 'all' ? '' : 'WHERE s.status = ?';
  const subscriptions = db.all(
    `SELECT s.*, p.name AS plan_name, p.price AS plan_price, p.duration_days,
            a.pen_name AS author_name, u.email AS author_email,
            sp.id AS sub_payment_id, sp.amount AS paid_amount, sp.utr_number, sp.payment_date, sp.payment_status, sp.rejection_reason
     FROM author_subscriptions s INNER JOIN authors a ON a.id = s.author_id INNER JOIN users u ON u.id = a.user_id
     INNER JOIN subscription_plans p ON p.id = s.plan_id LEFT JOIN subscription_payments sp ON sp.subscription_id = s.id
     ${subWhere} ORDER BY (s.status = 'pending') DESC, s.created_at DESC`,
    subFilter === 'all' ? [] : [subFilter]
  );

  const plans = db.all('SELECT * FROM subscription_plans ORDER BY price ASC');
  const subPayments = db.all(
    `SELECT sp.*, p.name AS plan_name, a.pen_name AS author_name, u.email AS author_email
     FROM subscription_payments sp INNER JOIN subscription_plans p ON p.id = sp.plan_id INNER JOIN authors a ON a.id = sp.author_id INNER JOIN users u ON u.id = a.user_id
     ORDER BY sp.payment_date DESC`
  );
  const salesByBook = db.all(
    `SELECT b.title, a.pen_name AS author_name,
            COALESCE(SUM(oi.quantity), 0) AS units_sold,
            COALESCE(SUM(CASE WHEN oi.format_type = 'ebook' THEN oi.quantity ELSE 0 END), 0) AS ebook_units,
            COALESCE(SUM(CASE WHEN oi.format_type = 'physical' THEN oi.quantity ELSE 0 END), 0) AS physical_units,
            COALESCE(SUM(oi.subtotal), 0) AS gross_sales
     FROM order_items oi INNER JOIN orders o ON o.id = oi.order_id INNER JOIN books b ON b.id = oi.book_id INNER JOIN authors a ON a.id = b.author_id
     WHERE o.payment_status = 'paid' GROUP BY b.id ORDER BY gross_sales DESC`
  );
  const salesByAuthor = db.all(
    `SELECT a.pen_name AS author_name,
            COALESCE(SUM(oi.quantity), 0) AS units_sold,
            COALESCE(SUM(oi.subtotal), 0) AS direct_sales
     FROM order_items oi INNER JOIN orders o ON o.id = oi.order_id INNER JOIN books b ON b.id = oi.book_id INNER JOIN authors a ON a.id = b.author_id
     WHERE o.payment_status = 'paid' GROUP BY a.id ORDER BY direct_sales DESC`
  );

  renderAdmin(req, res, 'admin/reports', {
    pageTitle: `Subscription & Business Reports - ${config.APP_NAME}`,
    activeMenu: 'reports',
    totalAuthors, activeSubscribers, pendingSubsCount, expiredSubsCount, subRevenue,
    bookStats, subFilter, subscriptions, plans, subPayments, salesByBook, salesByAuthor,
  });
});

router.all(['/customers.php', '/customers'], (req, res) => {
  if (req.method === 'POST') {
    if (!mw.verifyCsrf(req, res)) return;
    const customerId = parseInt(req.body.user_id || '0', 10) || 0;
    const status = String(req.body.status || '').trim();
    if (customerId > 0 && ['active', 'blocked'].includes(status)) {
      db.run("UPDATE users SET status = ? WHERE id = ? AND role = 'customer'", [status, customerId]);
      mw.setFlash(req, 'success', 'Customer account status updated.');
    }
    return res.redirect('/admin/customers.php');
  }
  const customers = db.all(
    `SELECT u.*, COUNT(DISTINCT o.id) AS order_count,
            COALESCE(SUM(CASE WHEN o.payment_status = 'paid' THEN o.total_amount ELSE 0 END), 0) AS total_spent
     FROM users u LEFT JOIN orders o ON o.user_id = u.id WHERE u.role = 'customer' GROUP BY u.id ORDER BY u.created_at DESC`
  );
  renderAdmin(req, res, 'admin/customers', { pageTitle: `Manage Customers - ${config.APP_NAME}`, activeMenu: 'customers', customers });
});

router.all(['/authors.php', '/authors'], (req, res) => {
  h.syncExpiredSubscriptions();
  if (req.method === 'POST') {
    if (!mw.verifyCsrf(req, res)) return;
    const authorId = parseInt(req.body.author_id || '0', 10) || 0;
    const userId = parseInt(req.body.user_id || '0', 10) || 0;
    const verified = req.body.verified !== undefined ? 1 : 0;
    const status = String(req.body.status || 'active').trim();
    if (authorId > 0 && userId > 0 && ['active', 'blocked'].includes(status)) {
      db.transaction(() => {
        db.run('UPDATE authors SET verified = ? WHERE id = ?', [verified, authorId]);
        db.run("UPDATE users SET status = ? WHERE id = ? AND role = 'author'", [status, userId]);
      });
      mw.setFlash(req, 'success', 'Author account settings updated.');
    }
    return res.redirect('/admin/authors.php');
  }
  const authors = db.all(
    `SELECT a.*, u.name, u.email, u.status AS user_status, COUNT(DISTINCT b.id) AS total_books
     FROM authors a INNER JOIN users u ON u.id = a.user_id LEFT JOIN books b ON b.author_id = a.id
     GROUP BY a.id ORDER BY a.created_at DESC`
  ).map((a) => {
    const sub = h.getLatestSubscription(a.id);
    return { ...a, subStatus: sub ? sub.status : 'none', subPlan: sub ? sub.plan_name : '', subExpiry: sub && sub.expiry_date ? h.formatDate(sub.expiry_date) : '' };
  });
  renderAdmin(req, res, 'admin/authors', { pageTitle: `Manage Authors - ${config.APP_NAME}`, activeMenu: 'authors', authors });
});

router.all(['/reviews.php', '/reviews'], (req, res) => {
  if (req.method === 'POST') {
    if (!mw.verifyCsrf(req, res)) return;
    const reviewId = parseInt(req.body.review_id || '0', 10) || 0;
    const action = String(req.body.action || '').trim();
    if (reviewId > 0) {
      if (action === 'hide' || action === 'visible') {
        db.run('UPDATE reviews SET status = ? WHERE id = ?', [action === 'hide' ? 'hidden' : 'visible', reviewId]);
        mw.setFlash(req, 'success', 'Review visibility updated.');
      } else if (action === 'delete') {
        db.run('DELETE FROM reviews WHERE id = ?', [reviewId]);
        mw.setFlash(req, 'info', 'Review deleted.');
      }
    }
    return res.redirect('/admin/reviews.php');
  }
  const reviews = db.all(
    `SELECT r.*, b.title AS book_title, u.name AS customer_name
     FROM reviews r INNER JOIN books b ON b.id = r.book_id INNER JOIN users u ON u.id = r.user_id ORDER BY r.created_at DESC`
  );
  renderAdmin(req, res, 'admin/reviews', { pageTitle: `Manage Reviews - ${config.APP_NAME}`, activeMenu: 'reviews', reviews });
});

router.all(['/messages.php', '/messages'], (req, res) => {
  if (req.method === 'POST') {
    if (!mw.verifyCsrf(req, res)) return;
    const msgId = parseInt(req.body.message_id || '0', 10) || 0;
    if (msgId > 0) {
      db.run('UPDATE contact_messages SET is_read = 1 WHERE id = ?', [msgId]);
      mw.setFlash(req, 'success', 'Message marked as read.');
    }
    return res.redirect('/admin/messages.php');
  }
  const messages = db.all('SELECT * FROM contact_messages ORDER BY created_at DESC');
  renderAdmin(req, res, 'admin/messages', { pageTitle: `Contact Messages - ${config.APP_NAME}`, activeMenu: 'messages', messages });
});

router.all(['/cashfree.php', '/cashfree'], async (req, res) => {
  const user = req.currentUser;
  for (const a of db.all('SELECT id FROM authors ORDER BY id ASC')) {
    cashfree.ensureVendorRow(a.id);
  }

  if (req.method === 'POST') {
    if (!mw.verifyCsrf(req, res)) return;
    const action = String(req.body.action || '').trim();
    try {
      if (action === 'enable_easy_split') {
        const r = await cashfree.enableEasySplit(user.id);
        if (r.ok && r.status === 'ACTIVE') {
          const b = await cashfree.retryAllVendors();
          mw.setFlash(req, 'success', `Easy Split ACTIVE. Auto-onboarded ${b.succeeded}/${b.total} authors.`);
        } else mw.setFlash(req, 'warning', `Easy Split Status: ${r.status} — ${r.message}`);
      } else if (action === 'check_easy_split') {
        const r = await cashfree.fetchEasySplitStatus(user.id);
        if (r.ok && r.status === 'ACTIVE') {
          const b = await cashfree.retryAllVendors();
          mw.setFlash(req, 'success', `Easy Split ACTIVE. Auto-onboarded ${b.succeeded}/${b.total} authors.`);
        } else mw.setFlash(req, 'warning', `Easy Split Status: ${r.status} — ${r.message}`);
      } else if (action === 'onboard_vendor') {
        const r = await cashfree.onboardVendor(parseInt(req.body.author_id || '0', 10));
        mw.setFlash(req, r.ok ? 'success' : 'danger', r.message);
      } else if (action === 'retry_all_vendors') {
        const b = await cashfree.retryAllVendors();
        const lines = b.results.map((r) => `${r.vendor_id} (${r.author_name}): ${r.ok ? `SUCCESS [${r.status}]` : `FAILED [${r.message}]`}`);
        mw.setFlash(req, b.ok ? 'success' : (b.succeeded > 0 ? 'warning' : 'danger'), `Vendor Retry Summary (${b.succeeded}/${b.total} Active) — ${lines.join(' | ')}`);
      } else if (action === 'sync_vendor') {
        const r = await cashfree.syncVendor(parseInt(req.body.author_id || '0', 10));
        mw.setFlash(req, r.ok ? 'success' : 'warning', r.message);
      } else if (action === 'simulate_settlement') {
        const r = await cashfree.simulateSettlement(String(req.body.merchant_order_id || ''), parseInt(req.body.author_id || '0', 10), String(req.body.entity_status || 'SUCCESS'), user.id, String(req.body.error_reason || ''));
        mw.setFlash(req, 'success', `Simulated settlement ${r.entity_status} (Ref: ${r.settlement_ref}) for ${h.formatPrice(r.amount)}`);
      } else if (action === 'create_refund') {
        const r = await cashfree.createRefund(parseInt(req.body.order_id || '0', 10), Number(req.body.refund_amount || 0), String(req.body.refund_note || 'SUCCESS'), user.id);
        mw.setFlash(req, 'success', `Cashfree Sandbox Refund created: ${r.refund_id} (Status: ${r.refund_status})`);
      } else if (action === 'save_sandbox_env') {
        const appId = String(req.body.cashfree_app_id || '').replace(/[\r\n"']/g, '').trim();
        const secretKey = String(req.body.cashfree_secret_key || '').replace(/[\r\n"']/g, '').trim();
        const deliveryCharge = Math.max(0, Math.round((Number(req.body.cashfree_delivery_charge || 0) || 0) * 100) / 100);
        if (!appId || !secretKey) throw new Error('Both Sandbox App ID and Sandbox Secret Key are required.');
        if (secretKey.toLowerCase().includes('_prod_')) throw new Error('Production keys are blocked here. Enter SANDBOX credentials only.');
        const cfg = config.getCashfreeConfig();
        const envContent = `# Cashfree Payment Gateway Configuration (Sandbox Only)\nCASHFREE_ENV=sandbox\nCASHFREE_APP_ID=${appId}\nCASHFREE_SECRET_KEY=${secretKey}\nCASHFREE_API_VERSION=${cfg.apiVersion}\nCASHFREE_DELIVERY_CHARGE=${deliveryCharge.toFixed(2)}\nCASHFREE_PROD_ENABLED=false\n`;
        fs.writeFileSync(path.join(config.ROOT_PATH, '.env'), envContent, 'utf8');
        config.reloadEnvFile();
        const b = await cashfree.retryAllVendors();
        mw.setFlash(req, b.ok ? 'success' : 'warning', `Sandbox credentials saved! Auto-onboarded ${b.succeeded}/${b.total} authors.`);
      } else if (action === 'verify_cf_order') {
        const r = await cashfree.verifyOrderPayment(String(req.body.merchant_order_id || ''), user.id);
        mw.setFlash(req, r.status === 'PAID' ? 'success' : 'info', r.message);
      }
    } catch (err) {
      mw.setFlash(req, 'danger', err.message);
    }
    return res.redirect('/admin/cashfree.php');
  }

  const cfCfg = config.getCashfreeConfig();
  if (cfCfg.isSandboxConfigured) {
    const pendCnt = Number(db.scalar("SELECT COUNT(*) FROM author_vendors WHERE onboarding_status = 'PENDING'") || 0);
    if (pendCnt > 0) try { await cashfree.retryAllVendors(); } catch (_) {}
  }

  const esConfig = cashfree.getCachedEasySplitStatus();
  const serverOutboundIp = await cashfree.detectOutboundIp();
  const vendors = db.all('SELECT av.*, a.pen_name, u.email FROM author_vendors av INNER JOIN authors a ON a.id = av.author_id INNER JOIN users u ON u.id = a.user_id ORDER BY av.cashfree_vendor_id ASC');
  const totalTestOrders = Number(db.scalar("SELECT COUNT(*) FROM cashfree_orders WHERE environment = 'sandbox'") || 0);
  const successTestPays = Number(db.scalar("SELECT COUNT(*) FROM cashfree_orders co INNER JOIN orders o ON o.id=co.order_id WHERE co.environment='sandbox' AND o.payment_status='paid'") || 0);
  const failedTestPays = Number(db.scalar("SELECT COUNT(*) FROM cashfree_orders co INNER JOIN orders o ON o.id=co.order_id WHERE co.environment='sandbox' AND o.payment_status='failed'") || 0);

  const cfOrders = db.all(
    `SELECT co.*, o.id AS bn_order_id, o.order_number, o.payment_status, o.order_status AS bn_order_status, u.name AS customer_name, u.email AS customer_email
     FROM cashfree_orders co INNER JOIN orders o ON o.id = co.order_id INNER JOIN users u ON u.id = o.user_id
     WHERE co.environment = 'sandbox' ORDER BY co.created_at DESC`
  );
  const allocations = db.all(
    `SELECT va.order_id, o.order_number, o.payment_status, va.author_id, a.pen_name AS author_name, va.cashfree_vendor_id,
            SUM(va.allocated_amount) AS vendor_total, MIN(va.settlement_status) AS settlement_status, MAX(va.settlement_ref) AS settlement_ref
     FROM cashfree_vendor_allocations va INNER JOIN orders o ON o.id = va.order_id INNER JOIN authors a ON a.id = va.author_id
     WHERE va.environment = 'sandbox' GROUP BY va.order_id, va.author_id ORDER BY o.created_at DESC`
  );
  const settlements = db.all(
    `SELECT cs.*, o.order_number, a.pen_name AS author_name
     FROM cashfree_settlements cs INNER JOIN authors a ON a.id = cs.author_id LEFT JOIN orders o ON o.id = cs.order_id
     WHERE cs.environment = 'sandbox' ORDER BY cs.created_at DESC LIMIT 25`
  );
  const webhookLogs = db.all('SELECT * FROM cashfree_webhook_logs ORDER BY created_at DESC LIMIT 25');

  renderAdmin(req, res, 'admin/cashfree', {
    pageTitle: `Cashfree Sandbox & Easy Split - ${config.APP_NAME}`,
    activeMenu: 'cashfree',
    cfCfg,
    esConfig,
    serverOutboundIp,
    vendors,
    totalTestOrders,
    successTestPays,
    failedTestPays,
    cfOrders,
    allocations,
    settlements,
    webhookLogs,
  });
});

module.exports = router;
