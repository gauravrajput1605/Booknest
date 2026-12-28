const fs = require('fs');
const path = require('path');
const crypto = require('crypto');
const config = require('./config');
const db = require('./db');

function url(p = '') {
  const clean = String(p || '').replace(/^\/+/, '');
  return clean !== '' ? '/' + clean : '/';
}

function formatPrice(amount) {
  const num = Number(amount || 0);
  if (Math.floor(num) === num) {
    return config.CURRENCY_SYMBOL + Math.round(num).toLocaleString('en-IN');
  }
  return config.CURRENCY_SYMBOL + num.toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

function formatDate(dateStr, includeTime = false) {
  if (!dateStr) return '-';
  const iso = String(dateStr).includes('T') ? String(dateStr) : String(dateStr).replace(' ', 'T');
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return String(dateStr);
  const months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  const day = String(d.getDate()).padStart(2, '0');
  const mon = months[d.getMonth()];
  const yr = d.getFullYear();
  if (!includeTime) return `${day} ${mon} ${yr}`;
  let hrs = d.getHours();
  const mins = String(d.getMinutes()).padStart(2, '0');
  const ampm = hrs >= 12 ? 'PM' : 'AM';
  hrs = hrs % 12 || 12;
  return `${day} ${mon} ${yr}, ${String(hrs).padStart(2, '0')}:${mins} ${ampm}`;
}

function nowSql() {
  const d = new Date();
  const pad = (n) => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())} ${pad(d.getHours())}:${pad(d.getMinutes())}:${pad(d.getSeconds())}`;
}

function addDaysSql(baseDateStr, days) {
  const base = baseDateStr ? new Date(String(baseDateStr).replace(' ', 'T')) : new Date();
  const target = new Date(base.getTime() + Number(days) * 86400 * 1000);
  const pad = (n) => String(n).padStart(2, '0');
  return `${target.getFullYear()}-${pad(target.getMonth() + 1)}-${pad(target.getDate())} ${pad(target.getHours())}:${pad(target.getMinutes())}:${pad(target.getSeconds())}`;
}

function coverUrl(filename) {
  if (filename) {
    const safe = path.basename(filename);
    if (fs.existsSync(path.join(config.UPLOAD_COVERS_PATH, safe))) {
      return '/uploads/covers/' + encodeURIComponent(safe);
    }
  }
  return '/assets/img/default-cover.png';
}

function makeSlug(text, table = 'books', ignoreId = 0) {
  let slug = String(text || '').toLowerCase().trim().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '');
  if (!slug) slug = 'item';
  const allowed = ['books', 'categories', 'subscription_plans'];
  if (!allowed.includes(table)) return slug;

  const base = slug;
  let counter = 1;
  while (true) {
    const sql = ignoreId > 0
      ? `SELECT id FROM ${table} WHERE slug = ? AND id != ? LIMIT 1`
      : `SELECT id FROM ${table} WHERE slug = ? LIMIT 1`;
    const row = ignoreId > 0 ? db.get(sql, [slug, ignoreId]) : db.get(sql, [slug]);
    if (!row) return slug;
    counter++;
    slug = `${base}-${counter}`;
  }
}

function statusBadgeClass(status) {
  const map = {
    approved: 'success',
    verified: 'success',
    unlocked: 'success',
    paid: 'success',
    success: 'success',
    delivered: 'success',
    completed: 'success',
    active: 'success',
    visible: 'success',
    auto_unlocked: 'info',
    cod_pending: 'info',
    proof_submitted: 'info',
    submitted: 'info',
    pending: 'warning text-dark',
    pending_author: 'warning text-dark',
    flagged: 'danger',
    revoked: 'danger',
    placed: 'info',
    processing: 'primary',
    shipped: 'info',
    rejected: 'danger',
    expired: 'danger',
    suspended: 'dark',
    failed: 'danger',
    cancelled: 'danger',
    blocked: 'danger',
    locked: 'secondary',
    not_required: 'secondary',
    hidden: 'secondary',
    archived: 'secondary',
    refunded: 'secondary',
  };
  return map[String(status || '').toLowerCase()] || 'secondary';
}

function statusLabel(status) {
  return String(status || '')
    .split('_')
    .map((w) => (w ? w[0].toUpperCase() + w.slice(1) : ''))
    .join(' ');
}

function formatBadgeLabel(format) {
  return format === 'ebook' ? 'eBook (PDF)' : 'Physical Book';
}

function getCartCount(userId) {
  if (!userId || userId <= 0) return 0;
  return Number(db.scalar('SELECT COALESCE(SUM(quantity), 0) FROM cart WHERE user_id = ?', [userId]) || 0);
}

function getGuestCart(req) {
  if (!req || !req.session) return [];
  if (!Array.isArray(req.session.guest_cart)) req.session.guest_cart = [];
  return req.session.guest_cart;
}

function getGuestCartCount(req) {
  return getGuestCart(req).reduce((sum, it) => sum + Math.max(0, Number(it.quantity || 0)), 0);
}

function getCartCountForRequest(req, currentUser) {
  if (currentUser && currentUser.role === 'customer') return getCartCount(currentUser.id);
  if (!currentUser) return getGuestCartCount(req);
  return 0;
}

function addToGuestCart(req, bookId, formatType, qty = 1, maxStock = 999) {
  const cart = getGuestCart(req);
  const existing = cart.find((it) => Number(it.book_id) === Number(bookId) && it.format_type === formatType);
  if (formatType === 'ebook') {
    if (existing) existing.quantity = 1;
    else cart.push({ book_id: Number(bookId), format_type: 'ebook', quantity: 1 });
    return { qty: 1, adjusted: false };
  }
  const cur = existing ? Number(existing.quantity || 0) : 0;
  let next = cur + Math.max(1, Number(qty || 1));
  let adjusted = false;
  if (next > maxStock) {
    next = Math.max(1, maxStock);
    adjusted = true;
  }
  if (existing) existing.quantity = next;
  else cart.push({ book_id: Number(bookId), format_type: 'physical', quantity: next });
  return { qty: next, adjusted };
}

function setGuestCartQty(req, bookId, formatType, nextQty, maxStock = 999) {
  const cart = getGuestCart(req);
  const idx = cart.findIndex((it) => Number(it.book_id) === Number(bookId) && it.format_type === formatType);
  if (idx === -1) return { found: false };
  if (formatType === 'ebook') {
    cart[idx].quantity = 1;
    return { found: true, qty: 1, adjusted: false };
  }
  if (nextQty <= 0) {
    cart.splice(idx, 1);
    return { found: true, removed: true };
  }
  let q = Math.max(1, Number(nextQty || 1));
  let adjusted = false;
  if (maxStock > 0 && q > maxStock) {
    q = maxStock;
    adjusted = true;
  }
  cart[idx].quantity = q;
  return { found: true, qty: q, adjusted };
}

function removeFromGuestCart(req, bookId, formatType) {
  const cart = getGuestCart(req);
  const before = cart.length;
  req.session.guest_cart = cart.filter((it) => !(Number(it.book_id) === Number(bookId) && it.format_type === formatType));
  return req.session.guest_cart.length < before;
}

function mergeGuestCartIntoUser(req, userId) {
  const guestItems = getGuestCart(req);
  if (!guestItems.length || !userId || userId <= 0) return 0;
  let merged = 0;
  db.transaction(() => {
    for (const g of guestItems) {
      const bookId = parseInt(g.book_id || '0', 10) || 0;
      const fmt = String(g.format_type || '').trim();
      if (bookId <= 0 || !['ebook', 'physical'].includes(fmt)) continue;
      const row = db.get(
        `SELECT b.id, b.author_id, COALESCE(inv.stock_quantity, 0) AS stock_quantity
         FROM books b
         INNER JOIN book_formats bf ON bf.book_id = b.id AND bf.format_type = ? AND bf.is_available = 1
         INNER JOIN book_prices bp ON bp.book_id = b.id AND bp.format_type = ?
         LEFT JOIN inventory inv ON inv.book_id = b.id
         WHERE b.id = ? AND b.status = 'approved' LIMIT 1`,
        [fmt, fmt, bookId]
      );
      if (!row || !getAuthorSellingState(row.author_id).canAcceptNewOrders) continue;
      if (fmt === 'ebook') {
        db.run(
          "INSERT INTO cart (user_id, book_id, format_type, quantity) VALUES (?, ?, 'ebook', 1) ON CONFLICT(user_id, book_id, format_type) DO UPDATE SET quantity = 1",
          [userId, bookId]
        );
        merged++;
      } else {
        const stock = Number(row.stock_quantity || 0);
        if (stock <= 0) continue;
        const existingQty = Number(db.scalar("SELECT quantity FROM cart WHERE user_id = ? AND book_id = ? AND format_type = 'physical'", [userId, bookId]) || 0);
        const targetQty = Math.min(stock, existingQty + Math.max(1, Number(g.quantity || 1)));
        db.run(
          "INSERT INTO cart (user_id, book_id, format_type, quantity) VALUES (?, ?, 'physical', ?) ON CONFLICT(user_id, book_id, format_type) DO UPDATE SET quantity = excluded.quantity",
          [userId, bookId, targetQty]
        );
        merged++;
      }
    }
  });
  req.session.guest_cart = [];
  return merged;
}

function fetchCartViewItems(req, currentUser) {
  let rawItems = [];
  if (currentUser && currentUser.role === 'customer') {
    rawItems = db.all(
      `SELECT c.id AS cart_id, c.book_id, c.format_type, c.quantity,
              b.title, b.author_id, b.cover_image, b.status AS book_status,
              a.pen_name AS author_name, bp.price AS unit_price, bf.is_available,
              COALESCE(inv.stock_quantity, 0) AS stock_quantity
       FROM cart c
       INNER JOIN books b ON b.id = c.book_id
       INNER JOIN authors a ON a.id = b.author_id
       LEFT JOIN book_formats bf ON bf.book_id = c.book_id AND bf.format_type = c.format_type
       LEFT JOIN book_prices bp ON bp.book_id = c.book_id AND bp.format_type = c.format_type
       LEFT JOIN inventory inv ON inv.book_id = c.book_id
       WHERE c.user_id = ? ORDER BY c.added_at DESC`,
      [currentUser.id]
    );
  } else if (!currentUser) {
    for (const g of getGuestCart(req)) {
      const row = db.get(
        `SELECT b.id AS book_id, b.title, b.author_id, b.cover_image, b.status AS book_status,
                a.pen_name AS author_name, bp.price AS unit_price, bf.is_available,
                COALESCE(inv.stock_quantity, 0) AS stock_quantity
         FROM books b
         INNER JOIN authors a ON a.id = b.author_id
         LEFT JOIN book_formats bf ON bf.book_id = b.id AND bf.format_type = ?
         LEFT JOIN book_prices bp ON bp.book_id = b.id AND bp.format_type = ?
         LEFT JOIN inventory inv ON inv.book_id = b.id
         WHERE b.id = ? LIMIT 1`,
        [g.format_type, g.format_type, g.book_id]
      );
      if (row) {
        rawItems.push({
          cart_id: 0,
          book_id: Number(g.book_id),
          format_type: g.format_type,
          quantity: g.format_type === 'ebook' ? 1 : Math.max(1, Number(g.quantity || 1)),
          title: row.title,
          author_id: row.author_id,
          cover_image: row.cover_image,
          book_status: row.book_status,
          author_name: row.author_name,
          unit_price: row.unit_price,
          is_available: row.is_available,
          stock_quantity: row.stock_quantity,
        });
      }
    }
  }

  let subtotal = 0;
  let hasPhysical = false;
  let hasCheckoutIssue = false;
  for (const item of rawItems) {
    const unitPrice = Number(item.unit_price || 0);
    const qty = Number(item.quantity || 1);
    subtotal += unitPrice * qty;
    if (item.format_type === 'physical') hasPhysical = true;
    item.authorCanSell = getAuthorSellingState(item.author_id).canAcceptNewOrders;
    if (!item.authorCanSell || item.book_status !== 'approved' || Number(item.is_available) !== 1 || unitPrice <= 0) {
      hasCheckoutIssue = true;
    }
    if (item.format_type === 'physical' && Number(item.stock_quantity) < qty) {
      hasCheckoutIssue = true;
    }
  }
  const cfCfg = config.getCashfreeConfig();
  const deliveryCharge = hasPhysical && cfCfg.deliveryCharge > 0 ? cfCfg.deliveryCharge : 0;
  const finalTotal = Math.round((subtotal + deliveryCharge) * 100) / 100;
  return {
    cartItems: rawItems,
    subtotal: Math.round(subtotal * 100) / 100,
    deliveryCharge,
    finalTotal,
    hasPhysical,
    hasCheckoutIssue,
  };
}

function hashToken(raw) {
  return crypto.createHash('sha256').update(String(raw || '')).digest('hex');
}

function addMinutesSql(minutes) {
  const target = new Date(Date.now() + Number(minutes) * 60 * 1000);
  const pad = (n) => String(n).padStart(2, '0');
  return `${target.getFullYear()}-${pad(target.getMonth() + 1)}-${pad(target.getDate())} ${pad(target.getHours())}:${pad(target.getMinutes())}:${pad(target.getSeconds())}`;
}

function issueEmailVerificationToken(userId) {
  const rawToken = crypto.randomBytes(32).toString('hex');
  const tokenHash = hashToken(rawToken);
  const expiresAt = addMinutesSql(24 * 60);
  db.run(
    'UPDATE users SET email_verification_token_hash = ?, email_verification_expires_at = ? WHERE id = ?',
    [tokenHash, expiresAt, userId]
  );
  return rawToken;
}

function issuePasswordResetToken(userId) {
  const rawToken = crypto.randomBytes(32).toString('hex');
  const tokenHash = hashToken(rawToken);
  const expiresAt = addMinutesSql(30);
  db.run(
    'UPDATE users SET reset_token_hash = ?, reset_token_expires_at = ? WHERE id = ?',
    [tokenHash, expiresAt, userId]
  );
  return rawToken;
}

function validateIndianPincode(raw) {
  const clean = String(raw || '').trim();
  return /^[1-9]\d{5}$/.test(clean);
}

function validateMobilePhone(raw) {
  const digits = String(raw || '').replace(/[^\d]/g, '');
  return digits.length >= 10 && digits.length <= 15;
}

function getAuthorByUser(userId) {
  return db.get('SELECT * FROM authors WHERE user_id = ? LIMIT 1', [userId]);
}

function detectImageType(filePath) {
  const fd = fs.openSync(filePath, 'r');
  try {
    const buf = Buffer.alloc(16);
    const bytesRead = fs.readSync(fd, buf, 0, 16, 0);
    if (bytesRead < 4) return null;
    if (buf[0] === 0xFF && buf[1] === 0xD8 && buf[2] === 0xFF) return 'image/jpeg';
    if (buf[0] === 0x89 && buf[1] === 0x50 && buf[2] === 0x4E && buf[3] === 0x47) return 'image/png';
    if (bytesRead >= 12 && buf.toString('ascii', 0, 4) === 'RIFF' && buf.toString('ascii', 8, 12) === 'WEBP') return 'image/webp';
    return null;
  } finally {
    fs.closeSync(fd);
  }
}

function sha256File(filePath) {
  const hash = crypto.createHash('sha256');
  hash.update(fs.readFileSync(filePath));
  return hash.digest('hex');
}

function saveImageUpload(file, destDir, prefix, maxBytes = config.MAX_COVER_SIZE) {
  if (!file) return { ok: false, filename: null, error: 'No image file uploaded.' };
  try {
    if (file.size <= 0 || file.size > maxBytes) {
      return { ok: false, filename: null, error: `Image must be smaller than ${Math.round(maxBytes / 1048576)} MB.` };
    }
    const ext = path.extname(file.originalname || '').toLowerCase().replace('.', '');
    if (!['jpg', 'jpeg', 'png', 'webp'].includes(ext)) {
      return { ok: false, filename: null, error: 'Image must be JPG, PNG, or WEBP format.' };
    }
    const mime = detectImageType(file.path);
    if (!mime) {
      return { ok: false, filename: null, error: 'Uploaded file is not a valid image.' };
    }
    if (!fs.existsSync(destDir)) fs.mkdirSync(destDir, { recursive: true });
    const sha256 = sha256File(file.path);
    const filename = `${prefix}${crypto.randomBytes(8).toString('hex')}.${ext}`;
    fs.renameSync(file.path, path.join(destDir, filename));
    return { ok: true, filename, ext, mime, sha256, size: file.size, error: null };
  } finally {
    if (file && file.path && fs.existsSync(file.path)) {
      try { fs.unlinkSync(file.path); } catch (_) {}
    }
  }
}

function savePdfUpload(file, destDir) {
  if (!file) return { ok: false, filename: null, error: 'No eBook PDF file selected.' };
  try {
    if (file.size <= 0 || file.size > config.MAX_EBOOK_SIZE) {
      return { ok: false, filename: null, error: 'eBook PDF must be smaller than 25 MB.' };
    }
    const ext = path.extname(file.originalname || '').toLowerCase();
    if (ext !== '.pdf') {
      return { ok: false, filename: null, error: 'eBook file must be a PDF document (.pdf).' };
    }
    const fd = fs.openSync(file.path, 'r');
    const hdr = Buffer.alloc(5);
    fs.readSync(fd, hdr, 0, 5, 0);
    fs.closeSync(fd);
    if (hdr.toString('ascii') !== '%PDF-') {
      return { ok: false, filename: null, error: 'Invalid PDF header detected.' };
    }
    if (!fs.existsSync(destDir)) fs.mkdirSync(destDir, { recursive: true });
    const filename = `ebook_${crypto.randomBytes(8).toString('hex')}.pdf`;
    fs.renameSync(file.path, path.join(destDir, filename));
    return { ok: true, filename, error: null };
  } finally {
    if (file && file.path && fs.existsSync(file.path)) {
      try { fs.unlinkSync(file.path); } catch (_) {}
    }
  }
}

function saveReceiptUpload(file, destDir, prefix = 'receipt_', maxBytes = config.MAX_RECEIPT_SIZE) {
  if (!file) return { ok: false, filename: null, error: 'No receipt file uploaded.' };
  try {
    const limitMb = Math.round(maxBytes / 1048576);
    if (file.size <= 0 || file.size > maxBytes) {
      return { ok: false, filename: null, error: `Receipt file must be ${limitMb} MB or smaller.` };
    }
    const ext = path.extname(file.originalname || '').toLowerCase().replace('.', '');
    if (ext === 'pdf') {
      const fd = fs.openSync(file.path, 'r');
      const hdr = Buffer.alloc(5);
      fs.readSync(fd, hdr, 0, 5, 0);
      fs.closeSync(fd);
      if (hdr.toString('ascii') !== '%PDF-') {
        return { ok: false, filename: null, error: 'Uploaded PDF receipt has an invalid header.' };
      }
      if (!fs.existsSync(destDir)) fs.mkdirSync(destDir, { recursive: true });
      const sha256 = sha256File(file.path);
      const filename = `${prefix}${crypto.randomBytes(8).toString('hex')}.pdf`;
      fs.renameSync(file.path, path.join(destDir, filename));
      return { ok: true, filename, ext: 'pdf', mime: 'application/pdf', sha256, size: file.size, error: null };
    }
    if (!['jpg', 'jpeg', 'png', 'webp'].includes(ext)) {
      return { ok: false, filename: null, error: 'Receipt must be JPG, PNG, WEBP, or PDF (max 5 MB).' };
    }
    const mime = detectImageType(file.path);
    if (!mime) {
      return { ok: false, filename: null, error: 'Uploaded receipt file is not a valid image or PDF.' };
    }
    if (!fs.existsSync(destDir)) fs.mkdirSync(destDir, { recursive: true });
    const sha256 = sha256File(file.path);
    const filename = `${prefix}${crypto.randomBytes(8).toString('hex')}.${ext}`;
    fs.renameSync(file.path, path.join(destDir, filename));
    return { ok: true, filename, ext, mime, sha256, size: file.size, error: null };
  } finally {
    if (file && file.path && fs.existsSync(file.path)) {
      try { fs.unlinkSync(file.path); } catch (_) {}
    }
  }
}

function normalizeUtr(utr) {
  return String(utr || '').toUpperCase().trim().replace(/\s+/g, '');
}

function validateUtrByMethod(utr, method) {
  if (!utr) return { ok: false, error: 'UTR / Transaction Reference Number is mandatory.', suspiciousReasons: [] };
  if (method === 'upi') {
    if (!/^\d{12}$/.test(utr)) {
      return { ok: false, error: 'For UPI payments, enter a valid 12-digit numeric UTR / Reference Number.', suspiciousReasons: [] };
    }
    if (/^(\d)\1{11}$/.test(utr)) {
      return { ok: false, error: 'The entered UPI UTR appears invalid (repeated identical digits).', suspiciousReasons: [] };
    }
  } else if (!/^[A-Z0-9_-]{8,30}$/.test(utr)) {
    return { ok: false, error: 'Enter a valid transaction reference ID.', suspiciousReasons: [] };
  }
  return { ok: true, error: null, suspiciousReasons: [] };
}

function normalizeConsignmentNumber(raw) {
  return String(raw || '').toUpperCase().trim().replace(/\s+/g, '');
}

function validateTrackingNumber(awb) {
  if (!awb) return { ok: false, error: 'Tracking / Consignment Number is mandatory.' };
  const alnumOnly = awb.replace(/-/g, '');
  if (/^(.)\1+$/.test(alnumOnly)) return { ok: false, error: 'The tracking / consignment number appears invalid.' };
  if (!/^(?=.*\d)[A-Z0-9-]{6,30}$/.test(awb)) {
    return { ok: false, error: 'Invalid tracking number format. Enter 6-30 alphanumeric characters (including at least one digit).' };
  }
  return { ok: true, error: null };
}

function resolveCourierTrackingUrl(courierService, existingUrl = '', consignmentNumber = '') {
  const courier = String(courierService || '').trim();
  const awb = normalizeConsignmentNumber(consignmentNumber);
  const presets = config.COURIER_PARTNERS || {};
  const cleanUrl = String(existingUrl || '').trim();
  const isGenericBlueDart = cleanUrl === 'https://www.bluedart.com/tracking' || cleanUrl === 'https://www.bluedart.com/tracking/';
  const isGenericDelhivery = cleanUrl === 'https://www.delhivery.com/tracking' || cleanUrl === 'https://www.delhivery.com/tracking/';

  if (cleanUrl && !isGenericBlueDart && !isGenericDelhivery) {
    return cleanUrl;
  }
  if (awb) {
    if (courier === 'Blue Dart' || isGenericBlueDart) {
      return `https://www.bluedart.com/trackdartresult?trackFor=0&trackNo=${encodeURIComponent(awb)}`;
    }
    if (courier === 'Delhivery' || isGenericDelhivery) {
      return `https://www.delhivery.com/track/awb/${encodeURIComponent(awb)}`;
    }
  }
  if (cleanUrl) return cleanUrl;
  return presets[courier] || '';
}

function validateTrackingUrl(rawUrl, defaultUrl = '') {
  const clean = String(rawUrl || '').trim();
  if (!clean) return { ok: true, url: defaultUrl || null, error: null };
  if (clean.length > 500) return { ok: false, url: '', error: 'Tracking link must be 500 characters or fewer.' };
  try {
    const parsed = new URL(clean);
    if (!['http:', 'https:'].includes(parsed.protocol)) {
      return { ok: false, url: '', error: 'Order Tracking Link must start with https:// or http://.' };
    }
    return { ok: true, url: clean, error: null };
  } catch (_) {
    return { ok: false, url: '', error: 'Please enter a valid Order Tracking Link (starting with https:// or http://).' };
  }
}

function syncExpiredSubscriptions() {
  try {
    const now = nowSql();
    const expired = db.scalar(
      "SELECT 1 FROM author_subscriptions WHERE status = 'active' AND expiry_date IS NOT NULL AND expiry_date <= ? LIMIT 1",
      [now]
    );
    if (expired) {
      db.run(
        "UPDATE author_subscriptions SET status = 'expired' WHERE status = 'active' AND expiry_date IS NOT NULL AND expiry_date <= ?",
        [now]
      );
    }
  } catch (_) {}
}

function getActiveSubscription(authorId) {
  syncExpiredSubscriptions();
  return db.get(
    `SELECT s.*, p.name AS plan_name, p.price AS plan_price, p.duration_days
     FROM author_subscriptions s
     INNER JOIN subscription_plans p ON p.id = s.plan_id
     WHERE s.author_id = ? AND s.status = 'active' AND s.expiry_date > ?
     ORDER BY s.expiry_date DESC LIMIT 1`,
    [authorId, nowSql()]
  );
}

function getPendingSubscription(authorId) {
  return db.get(
    `SELECT s.*, p.name AS plan_name, p.price AS plan_price, p.duration_days,
            sp.utr_number, sp.amount AS paid_amount, sp.payment_date
     FROM author_subscriptions s
     INNER JOIN subscription_plans p ON p.id = s.plan_id
     LEFT JOIN subscription_payments sp ON sp.subscription_id = s.id
     WHERE s.author_id = ? AND s.status = 'pending'
     ORDER BY s.created_at DESC LIMIT 1`,
    [authorId]
  );
}

function getLatestSubscription(authorId) {
  const active = getActiveSubscription(authorId);
  if (active) return active;
  return db.get(
    `SELECT s.*, p.name AS plan_name, p.price AS plan_price, p.duration_days,
            sp.rejection_reason
     FROM author_subscriptions s
     INNER JOIN subscription_plans p ON p.id = s.plan_id
     LEFT JOIN subscription_payments sp ON sp.subscription_id = s.id
     WHERE s.author_id = ?
     ORDER BY s.created_at DESC, s.id DESC LIMIT 1`,
    [authorId]
  );
}

function getSubscriptionRemainingDays(expiryDate) {
  if (!expiryDate) return 0;
  const ts = new Date(String(expiryDate).replace(' ', 'T')).getTime();
  if (Number.isNaN(ts)) return 0;
  const diff = ts - Date.now();
  return diff <= 0 ? 0 : Math.ceil(diff / 86400000);
}

function getAuthorSellingState(authorId) {
  const activeSub = getActiveSubscription(authorId);
  const author = db.get(
    'SELECT id, user_id, pen_name, trial_status, trial_ended_at, first_order_id FROM authors WHERE id = ? LIMIT 1',
    [authorId]
  );
  const hasActiveSub = !!activeSub;
  const trialStatus = author && author.trial_status ? author.trial_status : 'active';
  const trialActive = !hasActiveSub && trialStatus === 'active';
  const trialCompleted = !hasActiveSub && trialStatus === 'completed';
  return {
    activeSub,
    author,
    hasActiveSub,
    trialActive,
    trialCompleted,
    canPublishBooks: hasActiveSub || trialActive,
    canAcceptNewOrders: hasActiveSub || trialActive,
    mode: hasActiveSub ? 'subscribed' : (trialActive ? 'free_trial' : 'subscription_required'),
  };
}

function consumeAuthorFreeTrialOnOrder(orderId, orderNumber) {
  const authorsInOrder = db.all(
    `SELECT DISTINCT a.id AS author_id, a.user_id, a.pen_name, a.trial_status
     FROM order_items oi
     INNER JOIN books b ON b.id = oi.book_id
     INNER JOIN authors a ON a.id = b.author_id
     WHERE oi.order_id = ?`,
    [orderId]
  );
  const now = nowSql();
  for (const row of authorsInOrder) {
    if (getActiveSubscription(row.author_id)) continue;
    if (row.trial_status === 'active') {
      const upd = db.run(
        "UPDATE authors SET trial_status = 'completed', trial_ended_at = ?, first_order_id = COALESCE(first_order_id, ?) WHERE id = ? AND trial_status = 'active'",
        [now, orderId, row.author_id]
      );
      if (upd.changes > 0) {
        const itemId = Number(db.scalar(
          'SELECT oi.id FROM order_items oi INNER JOIN books b ON b.id = oi.book_id WHERE oi.order_id = ? AND b.author_id = ? LIMIT 1',
          [orderId, row.author_id]
        ) || 0) || null;
        createBooknestNotification(
          row.user_id,
          orderId,
          itemId,
          'order_accepted',
          `Free Trial Ended — Subscription Required (#${orderNumber})`,
          `Congratulations! You received your first successful customer order (#${orderNumber}). Your Free Trial has automatically ended and new orders for your books are temporarily disabled. Purchase an Author Subscription plan to continue selling.`
        );
      }
    }
  }
}

function markAuthorTrialCompletedOnSubscribe(authorId, planName = '') {
  const author = db.get('SELECT id, user_id, trial_status FROM authors WHERE id = ? LIMIT 1', [authorId]);
  if (!author) return;
  db.run(
    "UPDATE authors SET trial_status = 'completed', trial_ended_at = COALESCE(trial_ended_at, ?) WHERE id = ? AND trial_status = 'active'",
    [nowSql(), authorId]
  );
  createBooknestNotification(
    author.user_id,
    null,
    null,
    'order_accepted',
    'Subscription Activated — Selling Enabled',
    `Your ${planName || 'Author Subscription'} is now active! You can upload/manage books and accept unlimited customer orders with 0% commission.`
  );
}

function createBooknestNotification(userId, orderId, orderItemId, eventType, title, message) {
  const allowed = ['order_accepted', 'book_dispatched', 'tracking_added', 'order_delivered'];
  if (!allowed.includes(eventType)) return;
  db.run(
    'INSERT INTO notifications (user_id, order_id, order_item_id, event_type, title, message) VALUES (?, ?, ?, ?, ?, ?)',
    [userId, orderId, orderItemId, eventType, title, message]
  );
}

function notifyAuthorsForOrder(orderId, customerName, orderNumber, paymentLabel = 'New Order') {
  const rows = db.all(
    `SELECT oi.id AS order_item_id, oi.format_type, oi.quantity, b.title, a.user_id AS author_user_id
     FROM order_items oi
     INNER JOIN books b ON b.id = oi.book_id
     INNER JOIN authors a ON a.id = b.author_id
     WHERE oi.order_id = ?`,
    [orderId]
  );
  if (!rows.length) return;
  const byAuthor = new Map();
  for (const r of rows) {
    if (!byAuthor.has(r.author_user_id)) byAuthor.set(r.author_user_id, []);
    byAuthor.get(r.author_user_id).push(r);
  }
  for (const [authorUserId, items] of byAuthor.entries()) {
    const summary = items
      .map((it) => `"${it.title}" (${it.format_type === 'ebook' ? 'eBook' : 'Physical'} x${Number(it.quantity)})`)
      .join(', ');
    const hasPhysical = items.some((it) => it.format_type === 'physical');
    const title = `New Order Received #${orderNumber}`;
    const msg = `${customerName || 'A customer'} ordered ${summary} (${paymentLabel}). ${hasPhysical ? 'Please prepare and dispatch it from Shipping & Courier.' : 'eBook access has been unlocked for the customer.'}`;
    createBooknestNotification(authorUserId, orderId, items[0].order_item_id, 'order_accepted', title, msg);
  }
}

function getUnreadNotificationsCount(userId) {
  if (!userId || userId <= 0) return 0;
  return Number(db.scalar('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0', [userId]) || 0);
}

function logPaymentAudit(paymentId, orderId, actorUserId, actorRole, action, details, ipAddress = '127.0.0.1') {
  db.run(
    'INSERT INTO payment_audit_logs (payment_id, order_id, actor_user_id, actor_role, action, details, ip_address) VALUES (?, ?, ?, ?, ?, ?, ?)',
    [paymentId || null, orderId, actorUserId || null, actorRole || 'system', action, details || null, ipAddress]
  );
}

module.exports = {
  url,
  formatPrice,
  formatDate,
  nowSql,
  addDaysSql,
  coverUrl,
  makeSlug,
  statusBadgeClass,
  statusLabel,
  formatBadgeLabel,
  getCartCount,
  getGuestCart,
  getGuestCartCount,
  getCartCountForRequest,
  addToGuestCart,
  setGuestCartQty,
  removeFromGuestCart,
  mergeGuestCartIntoUser,
  fetchCartViewItems,
  hashToken,
  issueEmailVerificationToken,
  issuePasswordResetToken,
  validateIndianPincode,
  validateMobilePhone,
  getAuthorByUser,
  saveImageUpload,
  savePdfUpload,
  saveReceiptUpload,
  normalizeUtr,
  validateUtrByMethod,
  normalizeConsignmentNumber,
  validateTrackingNumber,
  validateBlueDartAwb: validateTrackingNumber,
  resolveCourierTrackingUrl,
  validateTrackingUrl,
  syncExpiredSubscriptions,
  getActiveSubscription,
  getPendingSubscription,
  getLatestSubscription,
  getSubscriptionRemainingDays,
  getAuthorSellingState,
  consumeAuthorFreeTrialOnOrder,
  markAuthorTrialCompletedOnSubscribe,
  createBooknestNotification,
  notifyAuthorsForOrder,
  getUnreadNotificationsCount,
  logPaymentAudit,
};
