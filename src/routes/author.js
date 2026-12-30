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
router.use(mw.requireRole('author'));

function getOrCreateAuthor(user) {
  let author = h.getAuthorByUser(user.id);
  if (!author) {
    db.run('INSERT INTO authors (user_id, pen_name) VALUES (?, ?)', [user.id, user.name]);
    author = h.getAuthorByUser(user.id);
  }
  return author;
}

function renderAuthor(req, res, view, data) {
  res.render(view, {
    ...data,
    user: req.currentUser,
    menus: mw.getSidebarMenus('author', req.currentUser.id),
  });
}

function cleanupTempFiles(filesObj) {
  if (!filesObj) return;
  const list = Array.isArray(filesObj) ? filesObj : Object.values(filesObj).flat();
  for (const f of list) {
    if (f && f.path && fs.existsSync(f.path)) {
      try { fs.unlinkSync(f.path); } catch (_) {}
    }
  }
}

router.get(['/dashboard.php', '/dashboard', '/'], (req, res) => {
  const user = req.currentUser;
  const author = getOrCreateAuthor(user);
  const authorId = author.id;
  const cfAuthorDash = cashfree.getAuthorDashboard(authorId);

  h.syncExpiredSubscriptions();
  const sellingState = h.getAuthorSellingState(authorId);
  const activeSub = sellingState.activeSub;
  const latestSub = h.getLatestSubscription(authorId);
  const remainingDays = activeSub ? h.getSubscriptionRemainingDays(activeSub.expiry_date) : 0;

  const publishedCount = Number(db.scalar("SELECT COUNT(*) FROM books WHERE author_id = ? AND status = 'approved'", [authorId]) || 0);
  const pendingCount = Number(db.scalar("SELECT COUNT(*) FROM books WHERE author_id = ? AND status = 'pending'", [authorId]) || 0);
  const salesStats = db.get(
    `SELECT COALESCE(SUM(oi.quantity), 0) AS units_sold, COALESCE(SUM(oi.subtotal), 0) AS total_sales
     FROM order_items oi INNER JOIN orders o ON o.id = oi.order_id INNER JOIN books b ON b.id = oi.book_id
     WHERE b.author_id = ? AND o.payment_status = 'paid'`,
    [authorId]
  ) || { units_sold: 0, total_sales: 0 };

  const recentBooks = db.all(
    `SELECT b.id, b.title, b.status, b.created_at, c.name AS category_name,
            MAX(CASE WHEN bf.format_type = 'ebook' AND bf.is_available = 1 THEN bp.price END) AS ebook_price,
            MAX(CASE WHEN bf.format_type = 'physical' AND bf.is_available = 1 THEN bp.price END) AS physical_price
     FROM books b
     INNER JOIN categories c ON c.id = b.category_id
     LEFT JOIN book_formats bf ON bf.book_id = b.id
     LEFT JOIN book_prices bp ON bp.book_id = b.id AND bp.format_type = bf.format_type
     WHERE b.author_id = ? GROUP BY b.id ORDER BY b.created_at DESC LIMIT 5`,
    [authorId]
  );

  const pendingCustomerOrders = Number(db.scalar(
    "SELECT COUNT(*) FROM order_items oi INNER JOIN books b ON b.id = oi.book_id WHERE b.author_id = ? AND oi.author_approval_status = 'pending_author'",
    [authorId]
  ) || 0);
  const unreadNotifs = h.getUnreadNotificationsCount(user.id);
  const latestUnreadNotif = db.get(
    'SELECT title, message, created_at FROM notifications WHERE user_id = ? AND is_read = 0 ORDER BY created_at DESC, id DESC LIMIT 1',
    [user.id]
  );

  renderAuthor(req, res, 'author/dashboard', {
    pageTitle: `Author Dashboard - ${config.APP_NAME}`,
    activeMenu: 'dashboard',
    author,
    cfAuthorDash,
    activeSub,
    latestSub,
    remainingDays,
    publishedCount,
    pendingCount,
    salesStats,
    recentBooks,
    pendingCustomerOrders,
    unreadNotifs,
    latestUnreadNotif,
    sellingState,
  });
});

router.all(['/notifications.php', '/notifications'], (req, res) => {
  const uid = req.currentUser.id;
  if (req.method === 'POST') {
    if (!mw.verifyCsrf(req, res)) return;
    const action = String(req.body.action || '').trim();
    if (action === 'mark_all_read') {
      db.run('UPDATE notifications SET is_read = 1 WHERE user_id = ?', [uid]);
      mw.setFlash(req, 'success', 'All notifications marked as read.');
    } else if (action === 'mark_read') {
      const nid = parseInt(req.body.notification_id || '0', 10) || 0;
      if (nid > 0) db.run('UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ?', [nid, uid]);
    }
    return res.redirect('/author/notifications.php');
  }
  const notifications = db.all(
    `SELECT n.*, o.order_number, o.shipping_name, o.shipping_city
     FROM notifications n
     LEFT JOIN orders o ON o.id = n.order_id
     WHERE n.user_id = ?
     ORDER BY n.created_at DESC, n.id DESC`,
    [uid]
  );
  renderAuthor(req, res, 'author/notifications', {
    pageTitle: `Author Notifications - ${config.APP_NAME}`,
    activeMenu: 'notifications',
    notifications,
  });
});

router.all(['/subscription.php', '/subscription'], mw.upload.single('payment_screenshot'), async (req, res) => {
  const user = req.currentUser;
  const author = getOrCreateAuthor(user);
  const authorId = author.id;

  h.syncExpiredSubscriptions();
  const sellingState = h.getAuthorSellingState(authorId);
  const activeSub = sellingState.activeSub;
  const pendingSub = h.getPendingSubscription(authorId);
  const latestSub = h.getLatestSubscription(authorId);
  const plans = db.all('SELECT * FROM subscription_plans WHERE is_active = 1 ORDER BY price ASC');

  const errors = [];
  const selectedPlanId = parseInt((req.body && req.body.plan_id) || (plans[0] && plans[0].id) || '0', 10) || 0;
  let enteredUtr = '';

  if (req.method === 'POST') {
    if (!mw.verifyCsrf(req, res)) {
      cleanupTempFiles(req.file);
      return;
    }

    if (req.body.pay_subscription_cashfree !== undefined) {
      cleanupTempFiles(req.file);
      const planId = parseInt(req.body.plan_id || '0', 10) || 0;
      try {
        const cfSub = await cashfree.createSubscriptionOrder(user, authorId, planId, mw.getBaseAppUrl(req));
        return res.redirect(`/author/subscription_pay.php?order_id=${encodeURIComponent(cfSub.merchant_order_id)}`);
      } catch (err) {
        errors.push(err.message);
      }
    } else if (req.body.submit_subscription_payment !== undefined) {
      if (pendingSub) errors.push('You already have a pending subscription payment awaiting Admin verification.');
      const plan = db.get('SELECT * FROM subscription_plans WHERE id = ? AND is_active = 1 LIMIT 1', [selectedPlanId]);
      if (!plan) errors.push('Please select an available subscription plan.');

      enteredUtr = h.normalizeUtr(req.body.utr_number || '');
      const utrCheck = h.validateUtrByMethod(enteredUtr, 'upi');
      if (!utrCheck.ok) errors.push(utrCheck.error);

      let scResult = { ok: false, error: 'Payment screenshot upload is compulsory.' };
      if (req.file) {
        if (errors.length) {
          cleanupTempFiles(req.file);
        } else {
          scResult = h.saveImageUpload(req.file, config.UPLOAD_SUBSCRIPTION_PROOFS_PATH, `sub_proof_${Date.now()}_`, config.MAX_SCREENSHOT_SIZE);
          if (!scResult.ok) errors.push(scResult.error);
        }
      } else {
        errors.push('Payment screenshot upload is compulsory.');
      }

      if (!errors.length) {
        const dupSub = db.get('SELECT id FROM subscription_payments WHERE utr_number = ? LIMIT 1', [enteredUtr]);
        const dupCust = db.get('SELECT id FROM payments WHERE utr_number = ? LIMIT 1', [enteredUtr]);
        const dupProof = db.get('SELECT id FROM subscription_payment_proofs WHERE screenshot_sha256 = ? LIMIT 1', [scResult.sha256]);
        if (dupSub || dupCust) errors.push(`Duplicate UTR detected: "${enteredUtr}" has already been used.`);
        if (dupProof) errors.push('This payment screenshot has already been uploaded. Please upload a genuine screenshot.');
      }

      if (!errors.length) {
        try {
          db.transaction(() => {
            const isRenewal = activeSub ? 1 : 0;
            const subIns = db.run("INSERT INTO author_subscriptions (author_id, plan_id, status, is_renewal) VALUES (?, ?, 'pending', ?)", [authorId, plan.id, isRenewal]);
            const payIns = db.run(
              "INSERT INTO subscription_payments (subscription_id, author_id, plan_id, amount, utr_number, payment_method, payment_status, payment_date) VALUES (?, ?, ?, ?, ?, 'upi_qr', 'pending', ?)",
              [subIns.lastInsertRowid, authorId, plan.id, Number(plan.price), enteredUtr, h.nowSql()]
            );
            db.run(
              'INSERT INTO subscription_payment_proofs (subscription_payment_id, author_id, screenshot_path, screenshot_sha256, file_size, mime_type) VALUES (?, ?, ?, ?, ?, ?)',
              [payIns.lastInsertRowid, authorId, scResult.filename, scResult.sha256, scResult.size || 0, scResult.mime]
            );
          });
          try {
            await emailService.sendAdminNotificationEmail({
              subject: `Admin Alert: Author Subscription Proof Submitted (UTR ${enteredUtr})`,
              title: 'Subscription Payment Verification Needed',
              summary: `Author ${author.pen_name} submitted a subscription payment proof for verification.`,
              details: [
                ['Author', `${author.pen_name} (${user.email})`],
                ['Plan', `${plan.name} (${h.formatPrice(plan.price)})`],
                ['UTR Reference', enteredUtr],
              ],
              actionUrl: `${mw.getBaseAppUrl(req)}/admin/subscriptions.php`,
              actionLabel: 'Review Subscription Proofs',
              emailType: 'admin_subscription_proof',
              dedupeKey: `sub_utr:${enteredUtr}`,
            });
          } catch (_) {}
          mw.setFlash(req, 'success', `Subscription payment proof (UTR: ${enteredUtr}) submitted with Pending status. Admin will verify and activate your plan.`);
          return res.redirect('/author/subscription.php');
        } catch (err) {
          if (scResult && scResult.filename) {
            const p = path.join(config.UPLOAD_SUBSCRIPTION_PROOFS_PATH, scResult.filename);
            if (fs.existsSync(p)) try { fs.unlinkSync(p); } catch (_) {}
          }
          errors.push('Could not submit subscription payment proof. Duplicate UTR or database error.');
        }
      } else if (scResult && scResult.filename) {
        const p = path.join(config.UPLOAD_SUBSCRIPTION_PROOFS_PATH, scResult.filename);
        if (fs.existsSync(p)) try { fs.unlinkSync(p); } catch (_) {}
      }
    } else {
      cleanupTempFiles(req.file);
    }
  }

  const paymentHistory = db.all(
    `SELECT sp.*, p.name AS plan_name, p.duration_days, s.status AS subscription_status, s.start_date, s.expiry_date
     FROM subscription_payments sp
     INNER JOIN subscription_plans p ON p.id = sp.plan_id
     INNER JOIN author_subscriptions s ON s.id = sp.subscription_id
     WHERE sp.author_id = ? ORDER BY sp.created_at DESC`,
    [authorId]
  );
  const remainingDays = activeSub ? h.getSubscriptionRemainingDays(activeSub.expiry_date) : 0;

  renderAuthor(req, res, 'author/subscription', {
    pageTitle: `Author Subscription - ${config.APP_NAME}`,
    activeMenu: 'subscription',
    author,
    activeSub,
    sellingState,
    pendingSub,
    latestSub,
    plans,
    errors,
    selectedPlanId,
    enteredUtr,
    paymentHistory,
    remainingDays,
    cfSandboxConfigured: config.getCashfreeConfig().isSandboxConfigured,
  });
});

router.all(['/subscription_pay.php', '/subscription_pay'], async (req, res) => {
  const user = req.currentUser;
  const author = getOrCreateAuthor(user);
  const merchantOrderId = String(req.query.order_id || (req.body && req.body.merchant_order_id) || '').trim();
  if (!merchantOrderId) {
    mw.setFlash(req, 'warning', 'Missing Cashfree subscription order reference.');
    return res.redirect('/author/subscription.php');
  }

  if (req.method === 'POST') {
    if (!mw.verifyCsrf(req, res)) return;
    if (req.body.action === 'verify_payment') {
      try {
        const r = await cashfree.verifySubscriptionPayment(merchantOrderId, author.id);
        const type = r.status === 'PAID' ? 'success' : (r.status === 'FAILED' ? 'danger' : 'info');
        mw.setFlash(req, type, r.message);
      } catch (err) {
        mw.setFlash(req, 'danger', err.message);
      }
    }
    return res.redirect(`/author/subscription_pay.php?order_id=${encodeURIComponent(merchantOrderId)}`);
  }

  const sql = `SELECT cso.*, sp.name AS plan_name, sp.duration_days, s.start_date, s.expiry_date, s.status AS subscription_status
               FROM cashfree_subscription_orders cso
               INNER JOIN subscription_plans sp ON sp.id = cso.plan_id
               LEFT JOIN author_subscriptions s ON s.id = cso.subscription_id
               WHERE cso.merchant_order_id = ? AND cso.author_id = ? AND cso.environment = 'sandbox' LIMIT 1`;
  let cfSub = db.get(sql, [merchantOrderId, author.id]);
  if (!cfSub) {
    mw.setFlash(req, 'danger', 'Cashfree subscription order not found.');
    return res.redirect('/author/subscription.php');
  }
  if (cfSub.payment_status === 'pending') {
    try {
      await cashfree.verifySubscriptionPayment(merchantOrderId, author.id);
      cfSub = db.get(sql, [merchantOrderId, author.id]);
    } catch (_) {}
  }

  let qrSrc = '';
  if (cfSub.qr_code_base64) {
    const raw = String(cfSub.qr_code_base64).trim();
    qrSrc = raw.startsWith('data:image') ? raw : `data:image/png;base64,${raw}`;
  }

  renderAuthor(req, res, 'author/subscription_pay', {
    pageTitle: `Complete Subscription Payment - ${config.APP_NAME}`,
    activeMenu: 'subscription',
    author,
    cfSub,
    qrSrc,
  });
});

router.get(['/books.php', '/books'], (req, res) => {
  const author = getOrCreateAuthor(req.currentUser);
  const sellingState = h.getAuthorSellingState(author.id);
  const activeSub = sellingState.activeSub;
  const books = db.all(
    `SELECT b.*, c.name AS category_name, bs.admin_remarks, bs.reviewed_at,
            MAX(CASE WHEN bf.format_type = 'ebook' AND bf.is_available = 1 THEN bp.price END) AS ebook_price,
            MAX(CASE WHEN bf.format_type = 'physical' AND bf.is_available = 1 THEN bp.price END) AS physical_price,
            COALESCE(inv.stock_quantity, 0) AS stock_quantity
     FROM books b
     INNER JOIN categories c ON c.id = b.category_id
     LEFT JOIN book_submissions bs ON bs.book_id = b.id
     LEFT JOIN book_formats bf ON bf.book_id = b.id
     LEFT JOIN book_prices bp ON bp.book_id = b.id AND bp.format_type = bf.format_type
     LEFT JOIN inventory inv ON inv.book_id = b.id
     WHERE b.author_id = ? GROUP BY b.id ORDER BY b.created_at DESC`,
    [author.id]
  );
  renderAuthor(req, res, 'author/books', {
    pageTitle: `My Books & Prices - ${config.APP_NAME}`,
    activeMenu: 'books',
    activeSub,
    sellingState,
    books,
  });
});

router.all(['/submit_book.php', '/submit_book'], mw.upload.fields([{ name: 'cover_image', maxCount: 1 }, { name: 'ebook_file', maxCount: 1 }]), async (req, res) => {
  const author = getOrCreateAuthor(req.currentUser);
  if (!mw.requireActiveAuthorSubscription(req, res, author.id)) {
    cleanupTempFiles(req.files);
    return;
  }
  const categories = db.all('SELECT id, name FROM categories ORDER BY name ASC');
  const errors = [];
  const old = {
    title: '', isbn: '', category_id: '', language: 'English', pages: '',
    publication_year: String(new Date().getFullYear()), description: '', format_mode: 'both',
    ebook_price: '199', physical_price: '399', stock_quantity: '20',
  };

  if (req.method === 'POST') {
    if (!mw.verifyCsrf(req, res)) {
      cleanupTempFiles(req.files);
      return;
    }
    for (const k of Object.keys(old)) old[k] = String(req.body[k] || '').trim();
    const needEbook = ['ebook', 'both'].includes(old.format_mode);
    const needPhysical = ['physical', 'both'].includes(old.format_mode);

    if (!old.title) errors.push('Book title is required.');
    if (!(parseInt(old.category_id, 10) > 0)) errors.push('Please select a book category.');
    if (!old.description) errors.push('Book description is required.');
    if (!['ebook', 'physical', 'both'].includes(old.format_mode)) errors.push('Please select a valid book format.');

    const ebookPrice = Number(old.ebook_price || 0);
    const physicalPrice = Number(old.physical_price || 0);
    const stockQty = parseInt(old.stock_quantity || '0', 10) || 0;
    if (needEbook && ebookPrice <= 0) errors.push('Please enter a valid eBook price greater than 0.');
    if (needPhysical && physicalPrice <= 0) errors.push('Please enter a valid Physical Book price greater than 0.');
    if (needPhysical && stockQty < 0) errors.push('Physical stock quantity cannot be negative.');

    const coverFile = req.files && req.files.cover_image && req.files.cover_image[0];
    const ebookFile = req.files && req.files.ebook_file && req.files.ebook_file[0];

    let coverFilename = null;
    if (coverFile) {
      if (errors.length) cleanupTempFiles([coverFile]);
      else {
        const cr = h.saveImageUpload(coverFile, config.UPLOAD_COVERS_PATH, 'cover_', config.MAX_COVER_SIZE);
        if (!cr.ok) errors.push(cr.error);
        else coverFilename = cr.filename;
      }
    }

    let ebookFilename = null;
    if (needEbook) {
      if (!ebookFile) errors.push('No eBook PDF file selected.');
      else if (errors.length) cleanupTempFiles([ebookFile]);
      else {
        const er = h.savePdfUpload(ebookFile, config.UPLOAD_EBOOKS_PATH);
        if (!er.ok) errors.push(er.error);
        else ebookFilename = er.filename;
      }
    } else if (ebookFile) {
      cleanupTempFiles([ebookFile]);
    }

    if (!errors.length) {
      try {
        const submittedBookId = db.transaction(() => {
          const slug = h.makeSlug(old.title, 'books');
          const bIns = db.run(
            `INSERT INTO books (author_id, category_id, title, slug, isbn, description, language, pages, publication_year, cover_image, ebook_file, status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending')`,
            [
              author.id, parseInt(old.category_id, 10), old.title, slug, old.isbn || null, old.description,
              old.language || 'English', old.pages ? parseInt(old.pages, 10) : null,
              old.publication_year ? parseInt(old.publication_year, 10) : new Date().getFullYear(),
              coverFilename, ebookFilename,
            ]
          );
          const bookId = bIns.lastInsertRowid;
          if (needEbook) {
            db.run('INSERT INTO book_formats (book_id, format_type, is_available) VALUES (?, ?, 1)', [bookId, 'ebook']);
            db.run('INSERT INTO book_prices (book_id, format_type, price) VALUES (?, ?, ?)', [bookId, 'ebook', Math.round(ebookPrice * 100) / 100]);
          }
          if (needPhysical) {
            db.run('INSERT INTO book_formats (book_id, format_type, is_available) VALUES (?, ?, 1)', [bookId, 'physical']);
            db.run('INSERT INTO book_prices (book_id, format_type, price) VALUES (?, ?, ?)', [bookId, 'physical', Math.round(physicalPrice * 100) / 100]);
          }
          db.run('INSERT INTO inventory (book_id, stock_quantity, low_stock_threshold) VALUES (?, ?, 5)', [bookId, needPhysical ? stockQty : 0]);
          db.run("INSERT INTO book_submissions (book_id, author_id, submission_status) VALUES (?, ?, 'pending')", [bookId, author.id]);
          return bookId;
        });
        try {
          await emailService.sendAdminNotificationEmail({
            subject: `Admin Alert: New Book Submission "${old.title}"`,
            title: 'New Book Submission Awaiting Review',
            summary: `Author ${author.pen_name} submitted a new book for admin approval.`,
            details: [
              ['Book Title', old.title],
              ['Author', author.pen_name],
              ['Format', old.format_mode],
            ],
            actionUrl: `${mw.getBaseAppUrl(req)}/admin/submissions.php`,
            actionLabel: 'Review Book Submissions',
            emailType: 'admin_book_submission',
            dedupeKey: `book_sub:${submittedBookId}`,
          });
        } catch (_) {}
        mw.setFlash(req, 'success', 'Book submitted for admin review! Once approved, it will appear in the public bookstore.');
        return res.redirect('/author/books.php');
      } catch (_) {
        errors.push('Failed to submit book. Please check your inputs and try again.');
      }
    }
  }

  renderAuthor(req, res, 'author/submit_book', {
    pageTitle: `Submit New Book - ${config.APP_NAME}`,
    activeMenu: 'submit_book',
    categories,
    errors,
    old,
  });
});

router.all(['/edit_book.php', '/edit_book'], mw.upload.fields([{ name: 'cover_image', maxCount: 1 }, { name: 'ebook_file', maxCount: 1 }]), (req, res) => {
  const author = getOrCreateAuthor(req.currentUser);
  if (!mw.requireActiveAuthorSubscription(req, res, author.id)) {
    cleanupTempFiles(req.files);
    return;
  }
  const bookId = parseInt(req.query.id || '0', 10) || 0;
  const book = db.get(
    `SELECT b.*,
            MAX(CASE WHEN bf.format_type = 'ebook' AND bf.is_available = 1 THEN 1 ELSE 0 END) AS has_ebook,
            MAX(CASE WHEN bf.format_type = 'physical' AND bf.is_available = 1 THEN 1 ELSE 0 END) AS has_physical,
            MAX(CASE WHEN bp.format_type = 'ebook' THEN bp.price END) AS ebook_price,
            MAX(CASE WHEN bp.format_type = 'physical' THEN bp.price END) AS physical_price,
            COALESCE(inv.stock_quantity, 0) AS stock_quantity
     FROM books b LEFT JOIN book_formats bf ON bf.book_id = b.id LEFT JOIN book_prices bp ON bp.book_id = b.id LEFT JOIN inventory inv ON inv.book_id = b.id
     WHERE b.id = ? AND b.author_id = ? GROUP BY b.id LIMIT 1`,
    [bookId, author.id]
  );
  if (!book) {
    cleanupTempFiles(req.files);
    mw.setFlash(req, 'danger', 'Book not found in your author account.');
    return res.redirect('/author/books.php');
  }
  const categories = db.all('SELECT id, name FROM categories ORDER BY name ASC');
  let currentMode = 'both';
  if (Number(book.has_ebook) === 1 && Number(book.has_physical) === 0) currentMode = 'ebook';
  else if (Number(book.has_ebook) === 0 && Number(book.has_physical) === 1) currentMode = 'physical';

  const errors = [];
  if (req.method === 'POST') {
    if (!mw.verifyCsrf(req, res)) {
      cleanupTempFiles(req.files);
      return;
    }
    const title = String(req.body.title || '').trim();
    const categoryId = parseInt(req.body.category_id || '0', 10) || 0;
    const isbn = String(req.body.isbn || '').trim();
    const language = String(req.body.language || 'English').trim();
    const pages = String(req.body.pages || '').trim();
    const year = String(req.body.publication_year || '').trim();
    const description = String(req.body.description || '').trim();
    const formatMode = String(req.body.format_mode || 'both').trim();
    const ebookPrice = Number(req.body.ebook_price || 0);
    const physicalPrice = Number(req.body.physical_price || 0);
    const stockQty = parseInt(req.body.stock_quantity || '0', 10) || 0;
    const resubmit = req.body.resubmit_review !== undefined;

    const needEbook = ['ebook', 'both'].includes(formatMode);
    const needPhysical = ['physical', 'both'].includes(formatMode);
    if (!title) errors.push('Title is required.');
    if (categoryId <= 0) errors.push('Category is required.');
    if (!description) errors.push('Description is required.');
    if (needEbook && ebookPrice <= 0) errors.push('eBook price must be greater than 0.');
    if (needPhysical && physicalPrice <= 0) errors.push('Physical book price must be greater than 0.');
    if (needPhysical && stockQty < 0) errors.push('Stock quantity cannot be negative.');

    let coverFile = book.cover_image;
    let ebookFile = book.ebook_file;
    const upCover = req.files && req.files.cover_image && req.files.cover_image[0];
    const upEbook = req.files && req.files.ebook_file && req.files.ebook_file[0];

    if (upCover) {
      if (errors.length) cleanupTempFiles([upCover]);
      else {
        const r = h.saveImageUpload(upCover, config.UPLOAD_COVERS_PATH, 'cover_', config.MAX_COVER_SIZE);
        if (!r.ok) errors.push(r.error); else coverFile = r.filename;
      }
    }
    if (upEbook) {
      if (errors.length) cleanupTempFiles([upEbook]);
      else {
        const r = h.savePdfUpload(upEbook, config.UPLOAD_EBOOKS_PATH);
        if (!r.ok) errors.push(r.error); else ebookFile = r.filename;
      }
    }
    if (needEbook && !ebookFile) errors.push('Please upload an eBook PDF file when eBook format is enabled.');

    if (!errors.length) {
      try {
        db.transaction(() => {
          const newStatus = resubmit && book.status === 'rejected' ? 'pending' : book.status;
          db.run(
            `UPDATE books SET category_id = ?, title = ?, isbn = ?, description = ?, language = ?, pages = ?,
             publication_year = ?, cover_image = ?, ebook_file = ?, status = ? WHERE id = ? AND author_id = ?`,
            [categoryId, title, isbn || null, description, language || 'English', pages ? parseInt(pages, 10) : null, year ? parseInt(year, 10) : null, coverFile, ebookFile, newStatus, bookId, author.id]
          );
          db.run('INSERT INTO book_formats (book_id, format_type, is_available) VALUES (?, ?, ?) ON CONFLICT(book_id, format_type) DO UPDATE SET is_available = excluded.is_available', [bookId, 'ebook', needEbook ? 1 : 0]);
          db.run('INSERT INTO book_formats (book_id, format_type, is_available) VALUES (?, ?, ?) ON CONFLICT(book_id, format_type) DO UPDATE SET is_available = excluded.is_available', [bookId, 'physical', needPhysical ? 1 : 0]);
          if (needEbook) db.run('INSERT INTO book_prices (book_id, format_type, price) VALUES (?, ?, ?) ON CONFLICT(book_id, format_type) DO UPDATE SET price = excluded.price', [bookId, 'ebook', Math.round(ebookPrice * 100) / 100]);
          if (needPhysical) db.run('INSERT INTO book_prices (book_id, format_type, price) VALUES (?, ?, ?) ON CONFLICT(book_id, format_type) DO UPDATE SET price = excluded.price', [bookId, 'physical', Math.round(physicalPrice * 100) / 100]);
          db.run('INSERT INTO inventory (book_id, stock_quantity, low_stock_threshold) VALUES (?, ?, 5) ON CONFLICT(book_id) DO UPDATE SET stock_quantity = excluded.stock_quantity', [bookId, needPhysical ? stockQty : 0]);
          if (resubmit && book.status === 'rejected') {
            db.run("UPDATE book_submissions SET submission_status = 'pending', reviewed_at = NULL WHERE book_id = ?", [bookId]);
          }
        });
        mw.setFlash(req, 'success', 'Book details, independent prices, and stock updated successfully.');
        return res.redirect('/author/books.php');
      } catch (_) {
        errors.push('Could not update book. Please try again.');
      }
    }
  }

  renderAuthor(req, res, 'author/edit_book', {
    pageTitle: `Edit Book & Pricing - ${config.APP_NAME}`,
    activeMenu: 'books',
    book,
    categories,
    currentMode,
    errors,
  });
});

router.all(['/orders.php', '/orders'], (req, res) => {
  const user = req.currentUser;
  const author = getOrCreateAuthor(user);
  const authorId = author.id;

  if (req.method === 'POST') {
    if (!mw.verifyCsrf(req, res)) return;
    const orderItemId = parseInt(req.body.order_item_id || '0', 10) || 0;
    const decision = String(req.body.decision || '').trim();
    const remarks = String(req.body.author_remarks || '').trim();

    if (orderItemId > 0 && ['approved', 'rejected'].includes(decision)) {
      try {
        db.transaction(() => {
          const item = db.get(
            `SELECT oi.*, o.order_number, o.order_status, o.user_id AS customer_id, b.author_id, b.title,
                    p.id AS payment_id, p.utr_number, p.is_suspicious
             FROM order_items oi INNER JOIN orders o ON o.id = oi.order_id INNER JOIN books b ON b.id = oi.book_id
             LEFT JOIN payments p ON p.order_id = o.id WHERE oi.id = ? AND b.author_id = ? LIMIT 1`,
            [orderItemId, authorId]
          );
          if (!item) throw new Error('Order item not found.');
          if (item.author_approval_status !== 'pending_author') throw new Error('This order item has already been reviewed.');

          const now = h.nowSql();
          if (decision === 'approved') {
            const newAccess = item.format_type === 'ebook' ? 'unlocked' : item.ebook_access;
            db.run(
              "UPDATE order_items SET author_approval_status = 'approved', ebook_access = ?, author_reviewed_by = ?, author_reviewed_at = ?, author_remarks = ? WHERE id = ?",
              [newAccess, user.id, now, remarks || null, orderItemId]
            );
            const rem = Number(db.scalar("SELECT COUNT(*) FROM order_items WHERE order_id = ? AND author_approval_status IN ('pending_author', 'rejected')", [item.order_id]) || 0);
            if (rem === 0) {
              const physCount = Number(db.scalar("SELECT COUNT(*) FROM order_items WHERE order_id = ? AND format_type = 'physical'", [item.order_id]) || 0);
              const target = physCount > 0 ? 'processing' : 'completed';
              db.run("UPDATE orders SET order_status = CASE WHEN order_status = 'placed' THEN ? ELSE order_status END, payment_status = 'paid' WHERE id = ?", [target, item.order_id]);
              if (Number(item.is_suspicious) === 0 && item.payment_id) {
                db.run(
                  "UPDATE payments SET verification_status = 'verified', status = 'success', verified_by = ?, verified_at = ?, paid_at = ?, verification_remarks = COALESCE(verification_remarks, ?) WHERE id = ? AND verification_status != 'rejected'",
                  [user.id, now, now, remarks || 'Approved by Author after payment verification', item.payment_id]
                );
              }
            }
            h.logPaymentAudit(item.payment_id, item.order_id, user.id, 'author', 'author_approved_payment', `Author ${author.pen_name} approved ${item.format_type} book "${item.title}"`, req.ip);
            if (item.format_type === 'physical') {
              h.createBooknestNotification(item.customer_id, item.order_id, orderItemId, 'order_accepted', 'Order Accepted by Author', `Author ${author.pen_name} accepted Order #${item.order_number} for "${item.title}" and is preparing it for courier dispatch.`);
            }
            mw.setFlash(req, 'success', item.format_type === 'ebook' ? 'Payment verified and eBook unlocked for customer.' : 'Physical book order approved. You can now enter courier & tracking details in Shipping & Courier.');
          } else {
            const newAccess = item.format_type === 'ebook' ? 'revoked' : item.ebook_access;
            db.run(
              "UPDATE order_items SET author_approval_status = 'rejected', ebook_access = ?, author_reviewed_by = ?, author_reviewed_at = ?, author_remarks = ? WHERE id = ?",
              [newAccess, user.id, now, remarks || null, orderItemId]
            );
            if (item.format_type === 'physical') {
              db.run('UPDATE inventory SET stock_quantity = stock_quantity + ? WHERE book_id = ?', [item.quantity, item.book_id]);
            }
            db.run("UPDATE orders SET payment_status = 'rejected', order_status = 'cancelled' WHERE id = ?", [item.order_id]);
            if (item.payment_id) {
              db.run("UPDATE payments SET verification_status = 'rejected', status = 'failed', verified_by = ?, verified_at = ?, verification_remarks = ? WHERE id = ?", [user.id, now, `Rejected by Author: ${remarks || 'Payment proof not verified'}`, item.payment_id]);
            }
            h.logPaymentAudit(item.payment_id, item.order_id, user.id, 'author', 'author_rejected_payment', `Author ${author.pen_name} rejected "${item.title}"`, req.ip);
            mw.setFlash(req, 'warning', 'Customer order payment rejected.');
          }
        });
      } catch (err) {
        mw.setFlash(req, 'danger', err.message);
      }
    }
    return res.redirect('/author/orders.php');
  }

  let filter = String(req.query.status || 'pending_author').trim();
  if (!['pending_author', 'approved', 'rejected', 'all'].includes(filter)) filter = 'pending_author';
  const whereExtra = filter === 'all' ? '' : ' AND oi.author_approval_status = ?';
  const params = filter === 'all' ? [authorId] : [authorId, filter];

  const orders = db.all(
    `SELECT oi.*, o.order_number, o.order_status, o.total_amount AS order_total,
            o.shipping_name, o.shipping_phone, o.shipping_address, o.shipping_city, o.shipping_state, o.shipping_pincode,
            b.title AS book_title, u.name AS customer_name,
            p.id AS payment_id, p.utr_number, p.payment_method, p.screenshot_path, p.submitted_at,
            p.ocr_utr_matched, p.ocr_amount_matched, p.is_suspicious, p.suspicion_reasons, p.verification_status
     FROM order_items oi INNER JOIN orders o ON o.id = oi.order_id INNER JOIN books b ON b.id = oi.book_id
     INNER JOIN users u ON u.id = o.user_id LEFT JOIN payments p ON p.order_id = o.id
     WHERE b.author_id = ?${whereExtra} ORDER BY o.created_at DESC`,
    params
  );

  renderAuthor(req, res, 'author/orders', {
    pageTitle: `Customer Orders & Payment Verification - ${config.APP_NAME}`,
    activeMenu: 'orders',
    filter,
    orders,
  });
});

router.all(['/shipping.php', '/shipping'], mw.upload.single('receipt_image'), (req, res) => {
  const user = req.currentUser;
  const author = getOrCreateAuthor(user);
  const authorId = author.id;

  if (req.method === 'POST') {
    if (!mw.verifyCsrf(req, res)) {
      cleanupTempFiles(req.file);
      return;
    }
    const action = String(req.body.action || '').trim();

    if (action === 'dispatch_shipment') {
      const orderItemId = parseInt(req.body.order_item_id || '0', 10) || 0;
      const courierChoice = String(req.body.courier_partner || req.body.courier_service || 'Blue Dart').trim();
      const customCourier = String(req.body.custom_courier_name || '').trim();
      const presets = config.COURIER_PARTNERS || {};
      let courierService = '';
      if (courierChoice === 'Other') {
        courierService = customCourier;
      } else if (presets[courierChoice]) {
        courierService = courierChoice;
      } else if (courierChoice.length >= 2 && courierChoice.length <= 80) {
        courierService = courierChoice;
      }

      const consignment = h.normalizeConsignmentNumber(req.body.consignment_number || '');
      const dispatchDate = String(req.body.dispatch_date || '').trim();
      const trackingUrlRaw = String(req.body.tracking_url || '').trim();
      const shippingNotes = String(req.body.shipping_notes || '').trim();
      const confirmCourier = req.body.confirm_speed_post !== undefined || req.body.confirm_courier !== undefined;

      const errors = [];
      if (!courierService || courierService.length < 2 || courierService.length > 80) {
        errors.push('Please select a delivery partner or enter a valid delivery partner name (2-80 characters).');
      }
      if (!confirmCourier) errors.push('Please confirm that the parcel was dispatched via the selected delivery partner.');
      const consCheck = h.validateTrackingNumber(consignment);
      if (!consCheck.ok) errors.push(consCheck.error);
      const defaultTrackingUrl = presets[courierService] || '';
      const urlCheck = h.validateTrackingUrl(trackingUrlRaw, defaultTrackingUrl);
      if (!urlCheck.ok) errors.push(urlCheck.error);
      if (shippingNotes.length > 2000) errors.push('Shipped order information must be 2000 characters or fewer.');
      if (!/^\d{4}-\d{2}-\d{2}$/.test(dispatchDate)) errors.push('Please enter a valid dispatch date (YYYY-MM-DD).');
      if (orderItemId <= 0) errors.push('Invalid order item.');

      if (errors.length) {
        cleanupTempFiles(req.file);
        mw.setFlash(req, 'danger', errors.join(' '));
        return res.redirect('/author/shipping.php');
      }

      let newlySavedReceipt = null;
      try {
        db.transaction(() => {
          const item = db.get(
            `SELECT oi.*, o.id AS order_id, o.order_number, o.user_id AS customer_id, b.title AS book_title, b.author_id
             FROM order_items oi INNER JOIN orders o ON o.id = oi.order_id INNER JOIN books b ON b.id = oi.book_id
             WHERE oi.id = ? AND b.author_id = ? AND oi.format_type = 'physical' LIMIT 1`,
            [orderItemId, authorId]
          );
          if (!item) throw new Error('Physical book order item not found in your account.');
          if (item.author_approval_status !== 'approved') throw new Error('Order payment must be approved before entering shipping details.');

          const existingShip = db.get('SELECT * FROM order_shipments WHERE order_item_id = ? LIMIT 1', [orderItemId]);
          if (existingShip && Number(existingShip.is_locked) === 1) {
            throw new Error('Tracking details are locked after dispatch. Request an Admin-authorized correction if you need to fix a typo.');
          }

          let savedReceipt = existingShip ? existingShip.receipt_image : '';
          let receiptSha = existingShip ? existingShip.receipt_sha256 : '';
          if (req.file) {
            const rcpt = h.saveReceiptUpload(req.file, config.UPLOAD_SHIPPING_RECEIPTS_PATH, `receipt_${Date.now()}_`, config.MAX_RECEIPT_SIZE);
            if (!rcpt.ok) throw new Error(rcpt.error);
            savedReceipt = rcpt.filename;
            receiptSha = rcpt.sha256;
            newlySavedReceipt = rcpt.filename;
          }

          if (existingShip) {
            db.run(
              `UPDATE order_shipments SET courier_service=?, consignment_number=?, tracking_url=?, shipping_notes=?,
               receipt_image=?, receipt_sha256=?, dispatch_date=?, is_locked=1, correction_requested=0, correction_status='none' WHERE id=?`,
              [courierService, consignment, urlCheck.url, shippingNotes || null, savedReceipt, receiptSha, dispatchDate, existingShip.id]
            );
          } else {
            db.run(
              `INSERT INTO order_shipments (order_id, order_item_id, author_id, courier_service, consignment_number, tracking_url, shipping_notes, receipt_image, receipt_sha256, dispatch_date, shipping_status, is_locked)
               VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'shipped', 1)`,
              [item.order_id, orderItemId, authorId, courierService, consignment, urlCheck.url, shippingNotes || null, savedReceipt, receiptSha, dispatchDate]
            );
          }

          const unshipped = Number(db.scalar(
            "SELECT COUNT(*) FROM order_items oi LEFT JOIN order_shipments os ON os.order_item_id = oi.id WHERE oi.order_id = ? AND oi.format_type = 'physical' AND os.id IS NULL",
            [item.order_id]
          ) || 0);
          if (unshipped === 0) {
            db.run("UPDATE orders SET order_status = CASE WHEN order_status IN ('placed', 'processing') THEN 'shipped' ELSE order_status END WHERE id = ?", [item.order_id]);
          }

          h.createBooknestNotification(item.customer_id, item.order_id, orderItemId, 'book_dispatched', `Book Dispatched via ${courierService}`, `Your book "${item.book_title}" (Order #${item.order_number}) was dispatched by ${author.pen_name} on ${h.formatDate(dispatchDate)} via ${courierService}.`);
          h.createBooknestNotification(item.customer_id, item.order_id, orderItemId, 'tracking_added', `Tracking Number Added: ${consignment}`, `${courierService} tracking number ${consignment} was added for Order #${item.order_number}. Track your order from My Orders.`);
        });
        mw.setFlash(req, 'success', `${courierService} shipping details saved (Tracking: ${consignment}). Order marked Shipped and customer notified.`);
      } catch (err) {
        cleanupTempFiles(req.file);
        if (newlySavedReceipt) {
          const p = path.join(config.UPLOAD_SHIPPING_RECEIPTS_PATH, newlySavedReceipt);
          if (fs.existsSync(p)) try { fs.unlinkSync(p); } catch (_) {}
        }
        mw.setFlash(req, 'danger', err.message);
      }
      return res.redirect('/author/shipping.php');
    }

    cleanupTempFiles(req.file);

    if (action === 'request_correction') {
      const shipmentId = parseInt(req.body.shipment_id || '0', 10) || 0;
      const reason = String(req.body.correction_reason || '').trim();
      if (shipmentId <= 0 || !reason) {
        mw.setFlash(req, 'danger', 'Please enter a valid reason for requesting a tracking number correction.');
      } else {
        const u = db.run("UPDATE order_shipments SET correction_requested = 1, correction_reason = ?, correction_status = 'pending_admin' WHERE id = ? AND author_id = ? AND is_locked = 1", [reason, shipmentId, authorId]);
        mw.setFlash(req, u.changes > 0 ? 'info' : 'warning', u.changes > 0 ? 'Tracking correction request submitted to Admin for authorization.' : 'Could not submit correction request.');
      }
      return res.redirect('/author/shipping.php');
    }

    if (action === 'confirm_delivered') {
      const shipmentId = parseInt(req.body.shipment_id || '0', 10) || 0;
      if (shipmentId > 0) {
        try {
          db.transaction(() => {
            const ship = db.get(
              `SELECT s.*, o.order_number, o.user_id AS customer_id, b.title AS book_title
               FROM order_shipments s INNER JOIN orders o ON o.id = s.order_id INNER JOIN order_items oi ON oi.id = s.order_item_id INNER JOIN books b ON b.id = oi.book_id
               WHERE s.id = ? AND s.author_id = ? LIMIT 1`,
              [shipmentId, authorId]
            );
            if (!ship) throw new Error('Shipment not found.');
            if (ship.shipping_status === 'delivered') throw new Error('This shipment is already marked delivered.');

            const now = h.nowSql();
            db.run("UPDATE order_shipments SET shipping_status = 'delivered', delivered_at = ? WHERE id = ?", [now, shipmentId]);
            const rem = Number(db.scalar(
              "SELECT COUNT(*) FROM order_items oi LEFT JOIN order_shipments os ON os.order_item_id = oi.id WHERE oi.order_id = ? AND oi.format_type = 'physical' AND COALESCE(os.shipping_status, 'pending') != 'delivered'",
              [ship.order_id]
            ) || 0);
            if (rem === 0) {
              db.run("UPDATE orders SET order_status = 'delivered' WHERE id = ?", [ship.order_id]);
              const payRow = db.get('SELECT id, payment_method, status FROM payments WHERE order_id = ? LIMIT 1', [ship.order_id]);
              if (payRow && payRow.payment_method === 'cod' && payRow.status !== 'success') {
                db.run("UPDATE orders SET payment_status = 'paid' WHERE id = ?", [ship.order_id]);
                db.run("UPDATE payments SET status = 'success', verification_status = 'verified', verified_by = ?, verified_at = ?, paid_at = ?, verification_remarks = 'Cash collected on delivery' WHERE id = ?", [user.id, now, now, payRow.id]);
                h.logPaymentAudit(payRow.id, ship.order_id, user.id, 'author', 'cod_payment_collected', `COD payment collected for Order #${ship.order_number}`, req.ip);
              }
            }
            h.createBooknestNotification(ship.customer_id, ship.order_id, ship.order_item_id, 'order_delivered', 'Order Delivered', `Your physical book "${ship.book_title}" (Order #${ship.order_number}, Consignment ${ship.consignment_number}) has been confirmed delivered.`);
          });
          mw.setFlash(req, 'success', 'Delivery confirmed and customer notified.');
        } catch (err) {
          mw.setFlash(req, 'danger', err.message);
        }
      }
      return res.redirect('/author/shipping.php');
    }
  }

  let filter = String(req.query.status || 'ready').trim();
  if (!['ready', 'shipped', 'delivered', 'all'].includes(filter)) filter = 'ready';
  let whereExtra = '';
  if (filter === 'ready') whereExtra = ' AND os.id IS NULL';
  else if (filter === 'shipped') whereExtra = " AND os.shipping_status = 'shipped'";
  else if (filter === 'delivered') whereExtra = " AND os.shipping_status = 'delivered'";

  const shipments = db.all(
    `SELECT oi.id AS order_item_id, oi.order_id, oi.quantity, oi.subtotal, oi.author_remarks,
            o.order_number, o.shipping_name, o.shipping_phone, o.shipping_address, o.shipping_city, o.shipping_state, o.shipping_pincode, o.created_at AS order_date,
            b.title AS book_title, p.payment_method,
            os.id AS shipment_id, os.courier_service, os.consignment_number, os.tracking_url, os.shipping_notes,
            os.receipt_image, os.dispatch_date, os.shipping_status, os.is_locked, os.correction_requested, os.correction_reason, os.correction_status, os.delivered_at
     FROM order_items oi INNER JOIN orders o ON o.id = oi.order_id INNER JOIN books b ON b.id = oi.book_id
     LEFT JOIN payments p ON p.order_id = o.id LEFT JOIN order_shipments os ON os.order_item_id = oi.id
     WHERE b.author_id = ? AND oi.format_type = 'physical' AND oi.author_approval_status = 'approved' AND o.order_status != 'cancelled' ${whereExtra}
     ORDER BY o.created_at DESC`,
    [authorId]
  );

  const todayYmd = new Date().toISOString().slice(0, 10);
  renderAuthor(req, res, 'author/shipping', {
    pageTitle: `Shipping & Courier - ${config.APP_NAME}`,
    activeMenu: 'shipping',
    filter,
    shipments,
    todayYmd,
  });
});

router.get(['/sales.php', '/sales'], (req, res) => {
  const author = getOrCreateAuthor(req.currentUser);
  const summary = db.get(
    `SELECT COALESCE(SUM(oi.quantity), 0) AS total_units, COALESCE(SUM(oi.subtotal), 0) AS total_sales,
            COALESCE(SUM(CASE WHEN oi.format_type = 'ebook' THEN oi.subtotal ELSE 0 END), 0) AS ebook_sales,
            COALESCE(SUM(CASE WHEN oi.format_type = 'physical' THEN oi.subtotal ELSE 0 END), 0) AS physical_sales
     FROM order_items oi INNER JOIN orders o ON o.id = oi.order_id INNER JOIN books b ON b.id = oi.book_id
     WHERE b.author_id = ? AND o.payment_status = 'paid'`,
    [author.id]
  ) || { total_units: 0, total_sales: 0, ebook_sales: 0, physical_sales: 0 };

  const salesHistory = db.all(
    `SELECT oi.format_type, oi.quantity, oi.unit_price, oi.subtotal,
            o.order_number, o.order_status, o.payment_status, o.is_demo, o.created_at AS order_date,
            b.title AS book_title, p.utr_number, p.transaction_id, p.payment_method, p.verification_status
     FROM order_items oi INNER JOIN orders o ON o.id = oi.order_id INNER JOIN books b ON b.id = oi.book_id
     LEFT JOIN payments p ON p.order_id = o.id
     WHERE b.author_id = ? AND o.payment_status != 'rejected' AND o.order_status != 'cancelled'
     ORDER BY o.created_at DESC`,
    [author.id]
  );

  renderAuthor(req, res, 'author/sales', {
    pageTitle: `Sales History - ${config.APP_NAME}`,
    activeMenu: 'sales',
    summary,
    salesHistory,
  });
});

router.all(['/profile.php', '/profile'], (req, res) => {
  const user = req.currentUser;
  const author = getOrCreateAuthor(user);

  if (req.method === 'POST') {
    if (!mw.verifyCsrf(req, res)) return;
    const name = String(req.body.name || '').trim();
    const penName = String(req.body.pen_name || '').trim();
    const phone = String(req.body.phone || '').trim();
    const qualification = String(req.body.qualification || '').trim();
    const website = String(req.body.website || '').trim();
    const bankDetails = String(req.body.bank_details || '').trim();
    const bio = String(req.body.bio || '').trim();

    if (!name || !penName) {
      mw.setFlash(req, 'danger', 'Full name and Pen name are required.');
    } else {
      db.transaction(() => {
        db.run('UPDATE users SET name = ?, phone = ? WHERE id = ?', [name, phone || null, user.id]);
        db.run('UPDATE authors SET pen_name = ?, bio = ?, qualification = ?, website = ?, bank_details = ? WHERE id = ?',
          [penName, bio || null, qualification || null, website || null, bankDetails || null, author.id]);
      });
      req.session.user_name = name;
      mw.setFlash(req, 'success', 'Author profile & bank details updated successfully.');
    }
    return res.redirect('/author/profile.php');
  }

  renderAuthor(req, res, 'author/profile', {
    pageTitle: `Author Profile & Bank Details - ${config.APP_NAME}`,
    activeMenu: 'profile',
    author,
  });
});

module.exports = router;
