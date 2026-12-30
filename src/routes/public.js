const fs = require('fs');
const path = require('path');
const express = require('express');
const bcrypt = require('bcryptjs');
const config = require('../config');
const db = require('../db');
const h = require('../helpers');
const mw = require('../middleware');
const cashfree = require('../services/cashfreeSandbox');
const emailService = require('../services/emailService');

const router = express.Router();

const BOOK_SELECT = `
  SELECT b.id, b.title, b.slug, b.description, b.isbn, b.language, b.pages, b.publication_year,
         b.cover_image, b.published_at, b.category_id,
         a.pen_name AS author_name,
         c.name AS category_name,
         MAX(CASE WHEN bf.format_type = 'ebook' AND bf.is_available = 1 THEN bp.price END) AS ebook_price,
         MAX(CASE WHEN bf.format_type = 'physical' AND bf.is_available = 1 THEN bp.price END) AS physical_price,
         COALESCE(inv.stock_quantity, 0) AS stock_quantity,
         COALESCE(rev.avg_rating, 0) AS avg_rating,
         COALESCE(rev.review_count, 0) AS review_count,
         CASE
           WHEN EXISTS (
             SELECT 1 FROM author_subscriptions asub
             WHERE asub.author_id = a.id AND asub.status = 'active' AND asub.expiry_date > datetime('now', 'localtime')
           ) OR a.trial_status = 'active'
           THEN 1 ELSE 0
         END AS author_can_sell
  FROM books b
  INNER JOIN authors a ON a.id = b.author_id
  INNER JOIN categories c ON c.id = b.category_id
  LEFT JOIN book_formats bf ON bf.book_id = b.id
  LEFT JOIN book_prices bp ON bp.book_id = b.id AND bp.format_type = bf.format_type
  LEFT JOIN inventory inv ON inv.book_id = b.id
  LEFT JOIN (
      SELECT book_id, AVG(rating) AS avg_rating, COUNT(*) AS review_count
      FROM reviews WHERE status = 'visible' GROUP BY book_id
  ) rev ON rev.book_id = b.id
`;

router.get(['/health', '/health.php'], (req, res) => {
  res.json({ ok: true, service: 'booknest', db: 'sqlite' });
});

router.get(['/', '/index.php', '/index'], (req, res) => {
  const featuredBooks = db.all(
    `${BOOK_SELECT} WHERE b.status = 'approved' GROUP BY b.id ORDER BY b.is_featured DESC, b.published_at DESC LIMIT 8`
  );
  const recentBooks = db.all(
    `${BOOK_SELECT} WHERE b.status = 'approved' GROUP BY b.id ORDER BY b.published_at DESC, b.id DESC LIMIT 4`
  );
  const categories = db.all(`
    SELECT c.id, c.name, c.slug, c.description, COUNT(b.id) AS book_count
    FROM categories c
    LEFT JOIN books b ON b.category_id = c.id AND b.status = 'approved'
    GROUP BY c.id ORDER BY book_count DESC, c.name ASC LIMIT 6
  `);
  const spotlightBook = featuredBooks[0] || recentBooks[0] || null;
  res.render('public/index', {
    pageTitle: 'BookNest - Discover Books. Support Authors. Share Stories.',
    featuredBooks,
    recentBooks,
    categories,
    spotlightBook,
  });
});

router.get(['/books.php', '/books'], (req, res) => {
  const q = String(req.query.q || '').trim();
  const categoryId = parseInt(req.query.category || '0', 10) || 0;
  let format = String(req.query.format || '').trim();
  if (!['', 'ebook', 'physical', 'both'].includes(format)) format = '';
  const sort = String(req.query.sort || 'newest').trim();
  const maxPriceRaw = Number(req.query.max_price || 0);
  const maxPrice = maxPriceRaw > 0 ? maxPriceRaw : 0;

  const categories = db.all('SELECT id, name FROM categories ORDER BY name ASC');
  const where = ["b.status = 'approved'"];
  const params = [];

  if (q) {
    where.push('(b.title LIKE ? OR a.pen_name LIKE ? OR c.name LIKE ? OR COALESCE(b.isbn, \'\') LIKE ?)');
    const like = `%${q}%`;
    params.push(like, like, like, like);
  }
  if (categoryId > 0) {
    where.push('b.category_id = ?');
    params.push(categoryId);
  }

  const havingClauses = [];
  if (format === 'ebook') havingClauses.push('ebook_price IS NOT NULL');
  else if (format === 'physical') havingClauses.push('physical_price IS NOT NULL');
  else if (format === 'both') havingClauses.push('(ebook_price IS NOT NULL AND physical_price IS NOT NULL)');
  if (maxPrice > 0) {
    havingClauses.push(`(COALESCE(ebook_price, 999999) <= ${maxPrice} OR COALESCE(physical_price, 999999) <= ${maxPrice})`);
  }
  const having = havingClauses.length ? `HAVING ${havingClauses.join(' AND ')}` : '';

  let orderBy = 'ORDER BY b.published_at DESC, b.id DESC';
  if (sort === 'title_asc') orderBy = 'ORDER BY b.title ASC';
  else if (sort === 'price_low') orderBy = 'ORDER BY MIN(bp.price) ASC';
  else if (sort === 'price_high') orderBy = 'ORDER BY MAX(bp.price) DESC';

  const books = db.all(
    `${BOOK_SELECT} WHERE ${where.join(' AND ')} GROUP BY b.id ${having} ${orderBy}`,
    params
  );

  res.render('public/books', {
    pageTitle: `Browse Books - ${config.APP_NAME}`,
    categories,
    books,
    q,
    categoryId,
    format,
    sort,
    maxPrice,
  });
});

router.all(['/book_details.php', '/book_details'], (req, res) => {
  const bookId = parseInt(req.query.id || '0', 10) || 0;
  if (bookId <= 0) {
    mw.setFlash(req, 'warning', 'Book not specified.');
    return res.redirect('/books.php');
  }

  const book = db.get(
    `SELECT b.*, a.pen_name, a.bio AS author_bio, a.qualification AS author_qualification, a.verified AS author_verified,
            c.name AS category_name, COALESCE(inv.stock_quantity, 0) AS stock_quantity
     FROM books b
     INNER JOIN authors a ON a.id = b.author_id
     INNER JOIN categories c ON c.id = b.category_id
     LEFT JOIN inventory inv ON inv.book_id = b.id
     WHERE b.id = ? AND b.status = 'approved' LIMIT 1`,
    [bookId]
  );
  if (!book) {
    mw.setFlash(req, 'danger', 'This book could not be found or is not currently published.');
    return res.redirect('/books.php');
  }

  if (req.method === 'POST' && req.body && req.body.submit_review !== undefined) {
    if (!mw.verifyCsrf(req, res)) return;
    const user = mw.requireLogin(req, res);
    if (!user) return;
    const rating = parseInt(req.body.rating || '0', 10) || 0;
    const comment = String(req.body.comment || '').trim();
    if (rating < 1 || rating > 5 || !comment) {
      mw.setFlash(req, 'danger', 'Please select a star rating (1-5) and write a review comment.');
    } else {
      db.run(
        `INSERT INTO reviews (book_id, user_id, rating, comment, status)
         VALUES (?, ?, ?, ?, 'visible')
         ON CONFLICT(book_id, user_id) DO UPDATE SET rating = excluded.rating, comment = excluded.comment, status = 'visible'`,
        [bookId, user.id, rating, comment]
      );
      mw.setFlash(req, 'success', 'Thank you! Your review has been saved.');
    }
    return res.redirect(`/book_details.php?id=${bookId}#reviews`);
  }

  const formatRows = db.all(
    `SELECT bf.format_type, bp.price
     FROM book_formats bf
     INNER JOIN book_prices bp ON bp.book_id = bf.book_id AND bp.format_type = bf.format_type
     WHERE bf.book_id = ? AND bf.is_available = 1
     ORDER BY CASE bf.format_type WHEN 'ebook' THEN 1 WHEN 'physical' THEN 2 ELSE 3 END`,
    [bookId]
  );
  const formats = {};
  formatRows.forEach((r) => { formats[r.format_type] = Number(r.price); });

  const reviews = db.all(
    `SELECT r.*, u.name AS reviewer_name
     FROM reviews r INNER JOIN users u ON u.id = r.user_id
     WHERE r.book_id = ? AND r.status = 'visible' ORDER BY r.created_at DESC`,
    [bookId]
  );
  const avgRating = reviews.length ? reviews.reduce((s, r) => s + Number(r.rating), 0) / reviews.length : 0;

  let purchasedEbookOrderId = 0;
  if (res.locals.currentUser) {
    purchasedEbookOrderId = Number(
      db.scalar(
        `SELECT o.id FROM orders o
         INNER JOIN order_items oi ON oi.order_id = o.id
         LEFT JOIN payments p ON p.order_id = o.id
         WHERE o.user_id = ? AND oi.book_id = ? AND oi.format_type = 'ebook'
           AND oi.ebook_access = 'unlocked' AND COALESCE(p.verification_status, 'verified') != 'rejected'
         ORDER BY o.id DESC LIMIT 1`,
        [res.locals.currentUser.id, bookId]
      ) || 0
    );
  }

  const authorSellingState = h.getAuthorSellingState(book.author_id);

  res.render('public/book_details', {
    pageTitle: `${book.title} - ${config.APP_NAME}`,
    book,
    formats,
    reviews,
    avgRating,
    purchasedEbookOrderId,
    authorCanSell: authorSellingState.canAcceptNewOrders,
  });
});

router.get(['/about.php', '/about'], (req, res) => {
  res.render('public/about', { pageTitle: `About Us - ${config.APP_NAME}` });
});

router.get(['/policies.php', '/policies'], (req, res) => {
  const plans = db.all('SELECT * FROM subscription_plans WHERE is_active = 1 ORDER BY price ASC');
  res.render('public/policies', {
    pageTitle: `Legal Policies & Support - ${config.APP_NAME}`,
    plans,
    supportEmail: 'support@booknest.local',
    lastUpdated: '28 Dec 2026',
    baseAppUrl: mw.getBaseAppUrl(req),
  });
});

router.get(['/terms.php', '/terms'], (_req, res) => res.redirect('/policies.php#terms'));
router.get(['/privacy.php', '/privacy'], (_req, res) => res.redirect('/policies.php#privacy'));
router.get(['/refund_policy.php', '/refund_policy'], (_req, res) => res.redirect('/policies.php#refund'));
router.get(['/shipping_policy.php', '/shipping_policy'], (_req, res) => res.redirect('/policies.php#shipping'));
router.get(['/author_agreement.php', '/author_agreement'], (_req, res) => res.redirect('/policies.php#author-agreement'));
router.get(['/copyright.php', '/copyright'], (_req, res) => res.redirect('/policies.php#copyright'));
router.get(['/faq.php', '/faq'], (_req, res) => res.redirect('/policies.php#faq'));

router.all(['/contact.php', '/contact'], async (req, res) => {
  const user = res.locals.currentUser;
  const old = {
    name: user && req.method === 'GET' ? user.name : '',
    email: user && req.method === 'GET' ? user.email : '',
    subject: '',
    message: '',
  };
  const errors = [];

  if (req.method === 'POST') {
    if (!mw.verifyCsrf(req, res)) return;
    old.name = String(req.body.name || '').trim();
    old.email = String(req.body.email || '').trim();
    old.subject = String(req.body.subject || '').trim();
    old.message = String(req.body.message || '').trim();

    if (!old.name) errors.push('Your name is required.');
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(old.email)) errors.push('Please provide a valid email address.');
    if (!old.subject) errors.push('Please enter a subject.');
    if (!old.message) errors.push('Please enter your message.');

    if (!errors.length) {
      const msgIns = db.run('INSERT INTO contact_messages (name, email, subject, message) VALUES (?, ?, ?, ?)', [old.name, old.email, old.subject, old.message]);
      try {
        await emailService.sendAdminNotificationEmail({
          subject: `Admin Alert: New Contact Message - ${old.subject}`,
          title: 'New Support Inquiry Received',
          summary: `${old.name} (${old.email}) submitted a contact message on BookNest Publications.`,
          details: [
            ['From', `${old.name} (${old.email})`],
            ['Subject', old.subject],
            ['Message', old.message],
          ],
          actionUrl: `${mw.getBaseAppUrl(req)}/admin/messages.php`,
          actionLabel: 'Open Contact Messages',
          emailType: 'admin_contact_inquiry',
          dedupeKey: `contact:${msgIns.lastInsertRowid}`,
        });
      } catch (_) {}
      mw.setFlash(req, 'success', 'Thank you for contacting BookNest! Our team has received your message.');
      return res.redirect('/contact.php');
    }
  }

  res.render('public/contact', { pageTitle: `Contact Us - ${config.APP_NAME}`, old, errors });
});

router.all(['/login.php', '/login'], (req, res) => {
  if (res.locals.currentUser) {
    return res.redirect(mw.dashboardUrlForRole(res.locals.currentUser.role));
  }
  let error = '';
  let email = '';
  const redirectTarget = String(req.query.redirect || (req.body && req.body.redirect) || '').trim();

  if (req.method === 'POST') {
    if (!mw.verifyCsrf(req, res)) return;
    email = String(req.body.email || '').trim();
    const password = String(req.body.password || '');

    if (!email || !password) {
      error = 'Please enter both your email address and password.';
    } else {
      const user = db.get('SELECT * FROM users WHERE email = ? LIMIT 1', [email]);
      if (!user || !bcrypt.compareSync(password, String(user.password_hash).replace(/^\$2y\$/, '$2b$'))) {
        error = 'Invalid email address or password.';
      } else if (user.status !== 'active') {
        error = 'Your account has been suspended. Please contact support.';
      } else {
        req.session.user_id = Number(user.id);
        req.session.user_name = user.name;
        req.session.user_email = user.email;
        req.session.user_role = user.role;
        if (user.role === 'customer') {
          h.mergeGuestCartIntoUser(req, Number(user.id));
        }
        mw.setFlash(req, 'success', `Welcome back, ${user.name}!`);
        if (redirectTarget && redirectTarget.startsWith('/') && !redirectTarget.startsWith('//')) {
          return res.redirect(redirectTarget);
        }
        return res.redirect(mw.dashboardUrlForRole(user.role));
      }
    }
  }

  res.render('public/login', { pageTitle: `Login - ${config.APP_NAME}`, error, email, redirectTarget });
});

router.get(['/logout.php', '/logout'], (req, res) => {
  req.session.destroy(() => {
    res.redirect('/login.php');
  });
});

router.all(['/register_customer.php', '/register_customer'], async (req, res) => {
  if (res.locals.currentUser) {
    return res.redirect(mw.dashboardUrlForRole(res.locals.currentUser.role));
  }
  const errors = [];
  const old = { name: '', email: '', phone: '' };
  const redirectTarget = String(req.query.redirect || (req.body && req.body.redirect) || '').trim();

  if (req.method === 'POST') {
    if (!mw.verifyCsrf(req, res)) return;
    for (const k of Object.keys(old)) old[k] = String(req.body[k] || '').trim();
    const password = String(req.body.password || '');
    const confirm = String(req.body.confirm_password || '');

    if (!old.name) errors.push('Full name is required.');
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(old.email)) errors.push('Please enter a valid email address.');
    if (password.length < 6) errors.push('Password must be at least 6 characters long.');
    if (password !== confirm) errors.push('Passwords do not match.');

    if (!errors.length) {
      if (db.get('SELECT id FROM users WHERE email = ? LIMIT 1', [old.email])) {
        errors.push('An account with this email already exists.');
      } else {
        const hash = bcrypt.hashSync(password, 10);
        const ins = db.run(
          "INSERT INTO users (name, email, password_hash, role, phone, status, email_verified_at) VALUES (?, ?, ?, 'customer', ?, 'active', NULL)",
          [old.name, old.email, hash, old.phone || null]
        );
        const newUserId = Number(ins.lastInsertRowid);
        const rawVerifyToken = h.issueEmailVerificationToken(newUserId);
        const verifyUrl = `${mw.getBaseAppUrl(req)}/verify_email.php?token=${encodeURIComponent(rawVerifyToken)}`;
        const mailRes = await emailService.sendVerificationEmail({ name: old.name, email: old.email }, verifyUrl);

        req.session.user_id = newUserId;
        req.session.user_name = old.name;
        req.session.user_email = old.email;
        req.session.user_role = 'customer';
        h.mergeGuestCartIntoUser(req, newUserId);

        if (mailRes && mailRes.delivered) {
          mw.setFlash(req, 'success', 'Customer account created! A verification link has been sent to your email.');
        } else if (mailRes && mailRes.configured) {
          mw.setFlash(req, 'warning', 'Customer account created, but the verification email could not be delivered right now. Please try "Resend Verification Email" from your dashboard.');
        } else {
          mw.setFlash(req, 'success', `Customer account created! Email verification link (local preview): ${verifyUrl}`);
        }
        if (redirectTarget && redirectTarget.startsWith('/') && !redirectTarget.startsWith('//')) {
          return res.redirect(redirectTarget);
        }
        return res.redirect('/customer/dashboard.php');
      }
    }
  }

  res.render('public/register_customer', { pageTitle: `Customer Registration - ${config.APP_NAME}`, errors, old, redirectTarget });
});

router.get(['/verify_email.php', '/verify_email'], async (req, res) => {
  const token = String(req.query.token || '').trim();
  if (!token) {
    mw.setFlash(req, 'danger', 'Verification token is missing.');
    return res.redirect(res.locals.currentUser ? mw.dashboardUrlForRole(res.locals.currentUser.role) : '/login.php');
  }
  const tokenHash = h.hashToken(token);
  const user = db.get(
    'SELECT id, name, email, role, email_verified_at, email_verification_expires_at FROM users WHERE email_verification_token_hash = ? LIMIT 1',
    [tokenHash]
  );
  if (!user) {
    mw.setFlash(req, 'danger', 'Invalid or already used email verification link.');
    return res.redirect(res.locals.currentUser ? mw.dashboardUrlForRole(res.locals.currentUser.role) : '/login.php');
  }
  if (!user.email_verification_expires_at || user.email_verification_expires_at <= h.nowSql()) {
    mw.setFlash(req, 'danger', 'This email verification link has expired. Please request a new verification email.');
    return res.redirect(res.locals.currentUser ? mw.dashboardUrlForRole(res.locals.currentUser.role) : '/login.php');
  }
  db.run(
    'UPDATE users SET email_verified_at = ?, email_verification_token_hash = NULL, email_verification_expires_at = NULL WHERE id = ?',
    [h.nowSql(), user.id]
  );
  await emailService.sendRegistrationConfirmationEmail(
    { name: user.name, email: user.email },
    { role: user.role, actionUrl: `${mw.getBaseAppUrl(req)}${mw.dashboardUrlForRole(user.role)}` }
  );
  mw.setFlash(req, 'success', `Your email (${user.email}) is now verified!`);
  return res.redirect(res.locals.currentUser ? mw.dashboardUrlForRole(res.locals.currentUser.role) : '/login.php');
});

router.post(['/resend_verification.php', '/resend_verification'], async (req, res) => {
  if (!mw.verifyCsrf(req, res)) return;
  const user = mw.requireLogin(req, res);
  if (!user) return;
  if (user.email_verified_at) {
    mw.setFlash(req, 'info', 'Your email address is already verified.');
    return res.redirect(mw.dashboardUrlForRole(user.role));
  }
  const rawToken = h.issueEmailVerificationToken(user.id);
  const verifyUrl = `${mw.getBaseAppUrl(req)}/verify_email.php?token=${encodeURIComponent(rawToken)}`;
  const mailRes = await emailService.sendVerificationEmail(user, verifyUrl);
  if (mailRes && mailRes.delivered) {
    mw.setFlash(req, 'success', `A fresh verification link has been sent to ${user.email}.`);
  } else if (mailRes && mailRes.configured) {
    mw.setFlash(req, 'warning', `Verification email could not be delivered to ${user.email} right now. Please check email logs or try again later.`);
  } else {
    mw.setFlash(req, 'success', `Verification email generated (local preview): ${verifyUrl}`);
  }
  const back = req.get('Referer') || mw.dashboardUrlForRole(user.role);
  return res.redirect(back);
});

router.all(['/forgot_password.php', '/forgot_password'], async (req, res) => {
  if (res.locals.currentUser) {
    return res.redirect(mw.dashboardUrlForRole(res.locals.currentUser.role));
  }
  let email = '';
  let error = '';
  let infoMessage = '';
  let devResetUrl = '';

  if (req.method === 'POST') {
    if (!mw.verifyCsrf(req, res)) return;
    email = String(req.body.email || '').trim();
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
      error = 'Please enter a valid registered email address.';
    } else {
      const user = db.get("SELECT id, name, email, status FROM users WHERE email = ? AND status = 'active' LIMIT 1", [email]);
      infoMessage = 'If an active account exists for that email address, a secure password reset link (valid for 30 minutes) has been sent.';
      if (user) {
        const rawToken = h.issuePasswordResetToken(user.id);
        const resetUrl = `${mw.getBaseAppUrl(req)}/reset_password.php?token=${encodeURIComponent(rawToken)}`;
        const mailRes = await emailService.sendPasswordResetEmail(user, resetUrl);
        if (!mailRes.configured) {
          devResetUrl = resetUrl;
        } else if (!mailRes.delivered) {
          infoMessage = '';
          error = 'We could not deliver the password reset email right now. Please try again later or verify your email domain settings.';
        }
      }
    }
  }

  res.render('public/forgot_password', {
    pageTitle: `Forgot Password - ${config.APP_NAME}`,
    email,
    error,
    infoMessage,
    devResetUrl,
  });
});

router.all(['/reset_password.php', '/reset_password'], async (req, res) => {
  if (res.locals.currentUser) {
    return res.redirect(mw.dashboardUrlForRole(res.locals.currentUser.role));
  }
  const token = String(req.query.token || (req.body && req.body.token) || '').trim();
  const tokenHash = token ? h.hashToken(token) : '';
  const user = tokenHash
    ? db.get('SELECT id, name, email, reset_token_expires_at FROM users WHERE reset_token_hash = ? LIMIT 1', [tokenHash])
    : null;
  const tokenValid = !!(user && user.reset_token_expires_at && user.reset_token_expires_at > h.nowSql());
  let error = tokenValid ? '' : 'This password reset link is invalid or has expired. Please request a new one.';

  if (req.method === 'POST') {
    if (!mw.verifyCsrf(req, res)) return;
    if (!tokenValid) {
      error = 'This password reset link is invalid or has expired. Please request a new one.';
    } else {
      const password = String(req.body.password || '');
      const confirm = String(req.body.confirm_password || '');
      if (password.length < 6) error = 'Password must be at least 6 characters long.';
      else if (password !== confirm) error = 'Passwords do not match.';
      else {
        const hash = bcrypt.hashSync(password, 10);
        db.run(
          'UPDATE users SET password_hash = ?, reset_token_hash = NULL, reset_token_expires_at = NULL WHERE id = ?',
          [hash, user.id]
        );
        await emailService.sendPasswordResetConfirmationEmail(
          { name: user.name, email: user.email },
          `${mw.getBaseAppUrl(req)}/login.php`
        );
        mw.setFlash(req, 'success', 'Your password has been updated securely. Please log in with your new password.');
        return res.redirect('/login.php');
      }
    }
  }

  res.render('public/reset_password', {
    pageTitle: `Reset Password - ${config.APP_NAME}`,
    token,
    tokenValid,
    error,
  });
});

router.all(['/register_author.php', '/register_author'], async (req, res) => {
  if (res.locals.currentUser) {
    return res.redirect(mw.dashboardUrlForRole(res.locals.currentUser.role));
  }
  const errors = [];
  const old = { name: '', pen_name: '', email: '', phone: '', qualification: '', bank_details: '', bio: '' };

  if (req.method === 'POST') {
    if (!mw.verifyCsrf(req, res)) return;
    for (const k of Object.keys(old)) old[k] = String(req.body[k] || '').trim();
    const password = String(req.body.password || '');
    const confirm = String(req.body.confirm_password || '');
    const acceptAuthorAgreement = req.body.accept_author_agreement !== undefined;

    if (!old.name) errors.push('Full name is required.');
    if (!old.pen_name) old.pen_name = old.name;
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(old.email)) errors.push('Please enter a valid email address.');
    if (password.length < 6) errors.push('Password must be at least 6 characters long.');
    if (password !== confirm) errors.push('Passwords do not match.');
    if (!acceptAuthorAgreement) errors.push('Please read and accept the Author Agreement, Terms & Conditions, and Copyright Policy.');

    if (!errors.length) {
      if (db.get('SELECT id FROM users WHERE email = ? LIMIT 1', [old.email])) {
        errors.push('An account with this email already exists.');
      } else {
        try {
          const authorId = db.transaction(() => {
            const hash = bcrypt.hashSync(password, 10);
            const uIns = db.run(
              "INSERT INTO users (name, email, password_hash, role, phone, status) VALUES (?, ?, ?, 'author', ?, 'active')",
              [old.name, old.email, hash, old.phone || null]
            );
            const aIns = db.run(
              'INSERT INTO authors (user_id, pen_name, bio, qualification, bank_details, verified) VALUES (?, ?, ?, ?, ?, 0)',
              [uIns.lastInsertRowid, old.pen_name, old.bio || null, old.qualification || null, old.bank_details || null]
            );
            return aIns.lastInsertRowid;
          });
          try {
            cashfree.ensureVendorRow(authorId);
            if (config.getCashfreeConfig().isSandboxConfigured) {
              await cashfree.onboardVendor(authorId);
            }
          } catch (_) {}
          const mailRes = await emailService.sendRegistrationConfirmationEmail(
            { name: old.name, email: old.email },
            { role: 'author', actionUrl: `${mw.getBaseAppUrl(req)}/login.php` }
          );
          const trialMsg = 'Author account registered! Your Free Trial is active — complete your profile, publish your first book for free, and make your first sale (0% commission).';
          mw.setFlash(
            req,
            'success',
            mailRes && mailRes.delivered
              ? `${trialMsg} A registration confirmation email has been sent to ${old.email}.`
              : trialMsg
          );
          return res.redirect('/login.php');
        } catch (_) {
          errors.push('Registration could not be completed. Please try again.');
        }
      }
    }
  }

  res.render('public/register_author', { pageTitle: `Author Registration - ${config.APP_NAME}`, errors, old });
});

router.get(['/cart.php', '/cart'], (req, res) => {
  const user = res.locals.currentUser;
  if (user && user.role !== 'customer') {
    mw.setFlash(req, 'info', 'Cart is available for Customer or Guest browsing.');
    return res.redirect(mw.dashboardUrlForRole(user.role));
  }
  const cartSummary = h.fetchCartViewItems(req, user);
  res.render('public/cart', {
    pageTitle: `Shopping Cart - ${config.APP_NAME}`,
    isCustomerPanel: false,
    ...cartSummary,
  });
});

router.get(['/cart_action.php', '/cart_action'], (req, res) => {
  if (req.query.action === 'count') {
    res.set('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
    const count = h.getCartCountForRequest(req, res.locals.currentUser);
    return res.json({ count });
  }
  return res.redirect('/cart.php');
});

router.post(['/cart_action.php', '/cart_action'], (req, res) => {
  if (!mw.verifyCsrf(req, res)) return;
  const user = res.locals.currentUser;
  if (user && user.role !== 'customer') {
    mw.setFlash(req, 'warning', 'Please log in with a Customer account or browse as a guest to add books to cart.');
    return res.redirect(req.get('Referer') || '/books.php');
  }
  const isLoggedCustomer = !!(user && user.role === 'customer');
  const cartRedirect = isLoggedCustomer ? '/customer/cart.php' : '/cart.php';
  const action = String(req.body.action || '').trim();

  if (action === 'add') {
    const bookId = parseInt(req.body.book_id || '0', 10) || 0;
    const format = String(req.body.format_type || '').trim();
    let qty = Math.max(1, parseInt(req.body.quantity || '1', 10) || 1);
    if (bookId <= 0 || !['ebook', 'physical', 'both'].includes(format)) {
      mw.setFlash(req, 'danger', 'Invalid book or format selected.');
      return res.redirect('/books.php');
    }
    if (format === 'both') {
      const bookInfo = db.get(
        `SELECT b.id, b.author_id, b.title, COALESCE(inv.stock_quantity, 0) AS stock_quantity,
                MAX(CASE WHEN bf.format_type = 'ebook' AND bf.is_available = 1 THEN bp.price END) AS ebook_price,
                MAX(CASE WHEN bf.format_type = 'physical' AND bf.is_available = 1 THEN bp.price END) AS physical_price
         FROM books b
         LEFT JOIN book_formats bf ON bf.book_id = b.id
         LEFT JOIN book_prices bp ON bp.book_id = b.id AND bp.format_type = bf.format_type
         LEFT JOIN inventory inv ON inv.book_id = b.id
         WHERE b.id = ? AND b.status = 'approved'
         GROUP BY b.id LIMIT 1`,
        [bookId]
      );
      if (!bookInfo || bookInfo.ebook_price == null || bookInfo.physical_price == null) {
        mw.setFlash(req, 'danger', 'Both eBook and Physical formats are not enabled for this book.');
        return res.redirect(`/book_details.php?id=${bookId}`);
      }
      if (!h.getAuthorSellingState(bookInfo.author_id).canAcceptNewOrders) {
        mw.setFlash(req, 'warning', `New orders for "${bookInfo.title}" are temporarily disabled until the author activates a subscription.`);
        return res.redirect(`/book_details.php?id=${bookId}`);
      }
      if (Number(bookInfo.stock_quantity) <= 0) {
        mw.setFlash(req, 'danger', 'The physical edition is out of stock. You can still buy the eBook edition.');
        return res.redirect(`/book_details.php?id=${bookId}`);
      }
      if (isLoggedCustomer) {
        const existingPhysQty = Number(db.scalar("SELECT quantity FROM cart WHERE user_id = ? AND book_id = ? AND format_type = 'physical'", [user.id, bookId]) || 0);
        qty = existingPhysQty + qty;
        if (qty > Number(bookInfo.stock_quantity)) {
          qty = Number(bookInfo.stock_quantity);
          mw.setFlash(req, 'warning', `Physical copy quantity adjusted to maximum available stock (${qty}).`);
        }
        db.transaction(() => {
          db.run(
            "INSERT INTO cart (user_id, book_id, format_type, quantity) VALUES (?, ?, 'ebook', 1) ON CONFLICT(user_id, book_id, format_type) DO UPDATE SET quantity = 1",
            [user.id, bookId]
          );
          db.run(
            "INSERT INTO cart (user_id, book_id, format_type, quantity) VALUES (?, ?, 'physical', ?) ON CONFLICT(user_id, book_id, format_type) DO UPDATE SET quantity = excluded.quantity",
            [user.id, bookId, qty]
          );
        });
      } else {
        h.addToGuestCart(req, bookId, 'ebook', 1, 1);
        const gRes = h.addToGuestCart(req, bookId, 'physical', qty, Number(bookInfo.stock_quantity));
        if (gRes.adjusted) mw.setFlash(req, 'warning', `Physical copy quantity adjusted to maximum available stock (${gRes.qty}).`);
      }
      mw.setFlash(req, 'success', `"${bookInfo.title}" (eBook + Physical Book) added to your cart.`);
      return res.redirect(cartRedirect);
    }

    const book = db.get(
      `SELECT b.id, b.author_id, b.title, bp.price, COALESCE(inv.stock_quantity, 0) AS stock_quantity
       FROM books b
       INNER JOIN book_formats bf ON bf.book_id = b.id AND bf.format_type = ? AND bf.is_available = 1
       INNER JOIN book_prices bp ON bp.book_id = b.id AND bp.format_type = ?
       LEFT JOIN inventory inv ON inv.book_id = b.id
       WHERE b.id = ? AND b.status = 'approved' LIMIT 1`,
      [format, format, bookId]
    );
    if (!book) {
      mw.setFlash(req, 'danger', 'This book or selected format is no longer available.');
      return res.redirect('/books.php');
    }
    if (!h.getAuthorSellingState(book.author_id).canAcceptNewOrders) {
      mw.setFlash(req, 'warning', `New orders for "${book.title}" are temporarily disabled until the author activates a subscription.`);
      return res.redirect(`/book_details.php?id=${bookId}`);
    }
    if (format === 'ebook') {
      if (isLoggedCustomer) {
        db.run(
          "INSERT INTO cart (user_id, book_id, format_type, quantity) VALUES (?, ?, 'ebook', 1) ON CONFLICT(user_id, book_id, format_type) DO UPDATE SET quantity = 1",
          [user.id, bookId]
        );
      } else {
        h.addToGuestCart(req, bookId, 'ebook', 1, 1);
      }
    } else {
      if (Number(book.stock_quantity) <= 0) {
        mw.setFlash(req, 'danger', 'Sorry, the physical edition of this book is currently out of stock.');
        return res.redirect(`/book_details.php?id=${bookId}`);
      }
      if (isLoggedCustomer) {
        const existingQty = Number(db.scalar("SELECT quantity FROM cart WHERE user_id = ? AND book_id = ? AND format_type = 'physical'", [user.id, bookId]) || 0);
        qty = existingQty + qty;
        if (qty > Number(book.stock_quantity)) {
          qty = Number(book.stock_quantity);
          mw.setFlash(req, 'warning', `Cart quantity adjusted to maximum available stock (${qty}).`);
        }
        db.run(
          "INSERT INTO cart (user_id, book_id, format_type, quantity) VALUES (?, ?, 'physical', ?) ON CONFLICT(user_id, book_id, format_type) DO UPDATE SET quantity = excluded.quantity",
          [user.id, bookId, qty]
        );
      } else {
        const gRes = h.addToGuestCart(req, bookId, 'physical', qty, Number(book.stock_quantity));
        if (gRes.adjusted) mw.setFlash(req, 'warning', `Cart quantity adjusted to maximum available stock (${gRes.qty}).`);
      }
    }
    mw.setFlash(req, 'success', `"${book.title}" (${h.formatBadgeLabel(format)}) added to your cart.`);
    return res.redirect(cartRedirect);
  }

  if (['update', 'inc', 'dec'].includes(action)) {
    const cartId = parseInt(req.body.cart_id || '0', 10) || 0;
    const bookId = parseInt(req.body.book_id || '0', 10) || 0;
    const fmt = String(req.body.format_type || '').trim();

    if (isLoggedCustomer) {
      const item = cartId > 0
        ? db.get(
            `SELECT c.id, c.format_type, c.quantity, COALESCE(inv.stock_quantity, 0) AS stock_quantity
             FROM cart c LEFT JOIN inventory inv ON inv.book_id = c.book_id
             WHERE c.id = ? AND c.user_id = ? LIMIT 1`,
            [cartId, user.id]
          )
        : db.get(
            `SELECT c.id, c.format_type, c.quantity, COALESCE(inv.stock_quantity, 0) AS stock_quantity
             FROM cart c LEFT JOIN inventory inv ON inv.book_id = c.book_id
             WHERE c.book_id = ? AND c.format_type = ? AND c.user_id = ? LIMIT 1`,
            [bookId, fmt, user.id]
          );
      if (!item) {
        mw.setFlash(req, 'danger', 'Cart item not found.');
        return res.redirect(cartRedirect);
      }
      let nextQty = Number(item.quantity || 1);
      if (action === 'inc') nextQty += 1;
      else if (action === 'dec') nextQty -= 1;
      else nextQty = Math.max(1, parseInt(req.body.quantity || '1', 10) || 1);

      if (item.format_type === 'ebook') nextQty = 1;
      if (nextQty <= 0) {
        db.run('DELETE FROM cart WHERE id = ? AND user_id = ?', [item.id, user.id]);
        mw.setFlash(req, 'info', 'Item removed from cart.');
      } else {
        if (item.format_type === 'physical' && nextQty > Number(item.stock_quantity)) {
          nextQty = Math.max(1, Number(item.stock_quantity));
          mw.setFlash(req, 'warning', `Quantity capped to available stock (${nextQty}).`);
        } else {
          mw.setFlash(req, 'success', 'Cart updated.');
        }
        db.run('UPDATE cart SET quantity = ? WHERE id = ? AND user_id = ?', [nextQty, item.id, user.id]);
      }
    } else {
      const gItem = h.getGuestCart(req).find((it) => Number(it.book_id) === bookId && it.format_type === fmt);
      if (!gItem) {
        mw.setFlash(req, 'danger', 'Cart item not found.');
        return res.redirect(cartRedirect);
      }
      const stock = Number(db.scalar('SELECT stock_quantity FROM inventory WHERE book_id = ?', [bookId]) || 0);
      let nextQty = Number(gItem.quantity || 1);
      if (action === 'inc') nextQty += 1;
      else if (action === 'dec') nextQty -= 1;
      else nextQty = Math.max(1, parseInt(req.body.quantity || '1', 10) || 1);
      const r = h.setGuestCartQty(req, bookId, fmt, nextQty, stock);
      if (r.removed) mw.setFlash(req, 'info', 'Item removed from cart.');
      else if (r.adjusted) mw.setFlash(req, 'warning', `Quantity capped to available stock (${r.qty}).`);
      else mw.setFlash(req, 'success', 'Cart updated.');
    }
    return res.redirect(cartRedirect);
  }

  if (action === 'remove') {
    const cartId = parseInt(req.body.cart_id || '0', 10) || 0;
    const bookId = parseInt(req.body.book_id || '0', 10) || 0;
    const fmt = String(req.body.format_type || '').trim();
    if (isLoggedCustomer) {
      if (cartId > 0) db.run('DELETE FROM cart WHERE id = ? AND user_id = ?', [cartId, user.id]);
      else if (bookId > 0 && fmt) db.run('DELETE FROM cart WHERE book_id = ? AND format_type = ? AND user_id = ?', [bookId, fmt, user.id]);
    } else {
      h.removeFromGuestCart(req, bookId, fmt);
    }
    mw.setFlash(req, 'info', 'Item removed from cart.');
  }

  return res.redirect(cartRedirect);
});

router.get(['/download_ebook.php', '/download_ebook'], (req, res) => {
  const user = mw.requireLogin(req, res);
  if (!user) return;
  const bookId = parseInt(req.query.book_id || '0', 10) || 0;
  const orderId = parseInt(req.query.order_id || '0', 10) || 0;
  if (bookId <= 0) return res.status(400).send('Invalid book request.');

  const book = db.get('SELECT id, title, slug, ebook_file, author_id FROM books WHERE id = ? LIMIT 1', [bookId]);
  if (!book || !book.ebook_file) return res.status(404).send('eBook file is not available.');

  let authorized = false;
  let verifiedOrderId = 0;

  if (user.role === 'admin') authorized = true;
  else if (user.role === 'author') {
    const author = h.getAuthorByUser(user.id);
    if (author && Number(author.id) === Number(book.author_id)) authorized = true;
  }

  if (!authorized) {
    let sql = `
      SELECT o.id, oi.ebook_access, COALESCE(p.verification_status, 'verified') AS verification_status
      FROM orders o INNER JOIN order_items oi ON oi.order_id = o.id
      LEFT JOIN payments p ON p.order_id = o.id
      WHERE o.user_id = ? AND oi.book_id = ? AND oi.format_type = 'ebook'
        AND o.payment_status NOT IN ('failed', 'rejected', 'refunded')`;
    const params = [user.id, bookId];
    if (orderId > 0) { sql += ' AND o.id = ?'; params.push(orderId); }
    sql += ' ORDER BY o.id DESC LIMIT 1';
    const row = db.get(sql, params);
    if (row) {
      if (row.ebook_access === 'revoked' || row.verification_status === 'rejected') {
        mw.setFlash(req, 'danger', 'Your eBook access for this order has been revoked by the administrator.');
        return res.status(403).redirect('/customer/ebooks.php');
      }
      if (row.ebook_access === 'unlocked') {
        authorized = true;
        verifiedOrderId = Number(row.id);
      }
    }
  }

  if (!authorized) {
    mw.setFlash(req, 'danger', 'Unauthorized download attempt. Only customers with unlocked eBook access can download this PDF.');
    return res.status(403).redirect(`/book_details.php?id=${bookId}`);
  }

  const safeName = path.basename(book.ebook_file);
  const filePath = path.join(config.UPLOAD_EBOOKS_PATH, safeName);
  if (!fs.existsSync(filePath)) return res.status(404).send('The PDF file could not be found on the server.');

  if (verifiedOrderId > 0) {
    db.run(
      `INSERT INTO downloads (user_id, book_id, order_id, download_count, last_downloaded_at, ip_address)
       VALUES (?, ?, ?, 1, ?, ?)
       ON CONFLICT(user_id, book_id, order_id) DO UPDATE SET download_count = download_count + 1, last_downloaded_at = excluded.last_downloaded_at, ip_address = excluded.ip_address`,
      [user.id, bookId, verifiedOrderId, h.nowSql(), req.ip || '127.0.0.1']
    );
  }

  res.download(filePath, `${book.slug || 'booknest-ebook'}.pdf`);
});

router.get(['/view_screenshot.php', '/view_screenshot'], (req, res) => {
  const user = mw.requireLogin(req, res);
  if (!user) return;
  const paymentId = parseInt(req.query.payment_id || '0', 10) || 0;
  if (paymentId <= 0) return res.status(400).send('Invalid payment ID.');
  const payment = db.get('SELECT * FROM payments WHERE id = ? LIMIT 1', [paymentId]);
  if (!payment || !payment.screenshot_path) return res.status(404).send('Payment screenshot not found.');

  let authorized = user.role === 'admin' || (user.role === 'customer' && Number(payment.user_id) === Number(user.id));
  if (!authorized && user.role === 'author') {
    const author = h.getAuthorByUser(user.id);
    if (author) {
      const cnt = Number(db.scalar('SELECT COUNT(*) FROM order_items oi INNER JOIN books b ON b.id=oi.book_id WHERE oi.order_id=? AND b.author_id=?', [payment.order_id, author.id]) || 0);
      if (cnt > 0) authorized = true;
    }
  }
  if (!authorized) return res.status(403).send('Access denied.');
  const filePath = path.join(config.UPLOAD_SCREENSHOTS_PATH, path.basename(payment.screenshot_path));
  if (!fs.existsSync(filePath)) return res.status(404).send('Screenshot file missing on server.');
  res.setHeader('X-Content-Type-Options', 'nosniff');
  res.sendFile(filePath);
});

router.get(['/view_shipping_receipt.php', '/view_shipping_receipt'], (req, res) => {
  const user = mw.requireLogin(req, res);
  if (!user) return;
  const shipmentId = parseInt(req.query.shipment_id || '0', 10) || 0;
  if (shipmentId <= 0) return res.status(400).send('Invalid shipment ID.');
  const sh = db.get(
    'SELECT s.*, o.user_id AS customer_id FROM order_shipments s INNER JOIN orders o ON o.id=s.order_id WHERE s.id=? LIMIT 1',
    [shipmentId]
  );
  if (!sh || !sh.receipt_image) return res.status(404).send('Booking receipt not found.');

  let authorized = user.role === 'admin' || (user.role === 'customer' && Number(sh.customer_id) === Number(user.id));
  if (!authorized && user.role === 'author') {
    const author = h.getAuthorByUser(user.id);
    if (author && Number(author.id) === Number(sh.author_id)) authorized = true;
  }
  if (!authorized) return res.status(403).send('Access denied.');
  const filePath = path.join(config.UPLOAD_SHIPPING_RECEIPTS_PATH, path.basename(sh.receipt_image));
  if (!fs.existsSync(filePath)) return res.status(404).send('Receipt image missing on server.');
  res.setHeader('X-Content-Type-Options', 'nosniff');
  res.sendFile(filePath);
});

router.get(['/view_subscription_proof.php', '/view_subscription_proof'], mw.requireRole(['admin', 'author']), (req, res) => {
  const user = req.currentUser;
  const subPayId = parseInt(req.query.payment_id || '0', 10) || 0;
  if (subPayId <= 0) return res.status(400).send('Invalid subscription payment ID.');
  const proof = db.get(
    `SELECT sp.id, sp.author_id, spp.screenshot_path
     FROM subscription_payments sp INNER JOIN subscription_payment_proofs spp ON spp.subscription_payment_id = sp.id
     WHERE sp.id = ? LIMIT 1`,
    [subPayId]
  );
  if (!proof || !proof.screenshot_path) return res.status(404).send('Subscription payment proof not found.');
  if (user.role === 'author') {
    const author = h.getAuthorByUser(user.id);
    if (!author || Number(author.id) !== Number(proof.author_id)) return res.status(403).send('Access denied.');
  }
  const filePath = path.join(config.UPLOAD_SUBSCRIPTION_PROOFS_PATH, path.basename(proof.screenshot_path));
  if (!fs.existsSync(filePath)) return res.status(404).send('Proof file missing on server.');
  res.setHeader('X-Content-Type-Options', 'nosniff');
  res.sendFile(filePath);
});

router.all(['/cashfree_webhook.php', '/cashfree_webhook'], (req, res) => {
  if (req.method !== 'POST') return res.status(405).json({ ok: false, message: 'Method Not Allowed' });
  const rawBody = typeof req.rawBody === 'string' ? req.rawBody : JSON.stringify(req.body || {});
  if (!rawBody || !rawBody.trim()) return res.status(400).json({ ok: false, message: 'Empty webhook payload' });
  try {
    const result = cashfree.handleWebhook(req.headers, rawBody);
    return res.status(result.http_code).json(result);
  } catch (_) {
    return res.status(500).json({ ok: false, message: 'Webhook processing error' });
  }
});

module.exports = router;
