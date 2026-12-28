const crypto = require('crypto');
const config = require('../config');
const db = require('../db');
const h = require('../helpers');
const emailService = require('./emailService');

let ipCache = { ip: null, ts: 0 };

async function httpRequest(method, apiPath, payload = null) {
  const cfg = config.getCashfreeConfig();
  if (cfg.env !== 'sandbox') {
    return { ok: false, httpCode: 0, data: {}, raw: '', error: 'Cashfree Sandbox service refused to run while CASHFREE_ENV is not sandbox.' };
  }
  if (!cfg.isSandboxConfigured) {
    return { ok: false, httpCode: 0, data: {}, raw: '', error: 'Cashfree Sandbox credentials are not configured. Set CASHFREE_APP_ID and CASHFREE_SECRET_KEY in Environment or Admin panel.' };
  }

  const url = `${config.CASHFREE_SANDBOX_API_BASE}/${String(apiPath).replace(/^\/+/, '')}`;
  const headers = {
    'Content-Type': 'application/json',
    Accept: 'application/json',
    'x-api-version': cfg.apiVersion,
    'x-client-id': cfg.appId,
    'x-client-secret': cfg.secretKey,
  };

  try {
    const opts = {
      method: method.toUpperCase(),
      headers,
      signal: AbortSignal.timeout(10000),
    };
    if (payload !== null && method.toUpperCase() !== 'GET') {
      opts.body = JSON.stringify(payload);
    }
    const resp = await fetch(url, opts);
    const raw = await resp.text();
    let decoded = {};
    try { decoded = JSON.parse(raw); } catch (_) {}
    const ok = resp.status >= 200 && resp.status < 300;
    const error = ok ? '' : String(decoded.message || decoded.error_description || `Cashfree Sandbox API returned HTTP ${resp.status}`);
    return { ok, httpCode: resp.status, data: decoded, raw, error };
  } catch (err) {
    return { ok: false, httpCode: 0, data: {}, raw: '', error: `Cashfree Sandbox connection error: ${err.message}` };
  }
}

function getCachedEasySplitStatus() {
  const cfg = config.getCashfreeConfig();
  const row = db.get("SELECT * FROM cashfree_easy_split_config WHERE environment = 'sandbox' LIMIT 1");
  if (!row) {
    return { status: cfg.isSandboxConfigured ? 'NOT_CHECKED' : 'NOT_CONFIGURED', last_checked_at: null, last_error: null };
  }
  return row;
}

async function fetchEasySplitStatus(adminUserId = null) {
  const cfg = config.getCashfreeConfig();
  const res = await httpRequest('GET', '/simulate/easy-split/status');
  const now = h.nowSql();
  if (!res.ok) {
    const st = cfg.isSandboxConfigured ? 'API_ERROR' : 'NOT_CONFIGURED';
    db.run(
      `INSERT INTO cashfree_easy_split_config (environment, status, last_checked_at, last_error, raw_response, updated_by)
       VALUES ('sandbox', ?, ?, ?, ?, ?)
       ON CONFLICT(environment) DO UPDATE SET status=excluded.status, last_checked_at=excluded.last_checked_at,
       last_error=excluded.last_error, raw_response=excluded.raw_response, updated_by=excluded.updated_by`,
      [st, now, res.error, res.raw, adminUserId]
    );
    return { ok: false, status: st, message: res.error, data: res.data };
  }
  const status = String(res.data.status || res.data.easy_split_status || 'UNKNOWN').trim().toUpperCase();
  const notes = {
    ACTIVE: 'Easy Split is ACTIVE in Cashfree Sandbox. Multi-author order_splits are enabled.',
    HOLD: 'Easy Split is currently on HOLD in Cashfree Sandbox.',
    NOT_ACTIVE: 'Easy Split is NOT_ACTIVE in Cashfree Sandbox. Click Enable Easy Split to activate it.',
    RISK_APPROVAL_PENDING: 'Easy Split activation is RISK_APPROVAL_PENDING in Sandbox.',
    RISK_REJECTED: 'Easy Split activation returned RISK_REJECTED in Sandbox.',
  };
  db.run(
    `INSERT INTO cashfree_easy_split_config (environment, status, last_checked_at, last_error, raw_response, updated_by)
     VALUES ('sandbox', ?, ?, NULL, ?, ?)
     ON CONFLICT(environment) DO UPDATE SET status=excluded.status, last_checked_at=excluded.last_checked_at,
     last_error=NULL, raw_response=excluded.raw_response, updated_by=excluded.updated_by`,
    [status, now, res.raw, adminUserId]
  );
  return { ok: true, status, message: notes[status] || `Easy Split returned status: ${status}`, data: res.data };
}

async function enableEasySplit(adminUserId = null) {
  const cfg = config.getCashfreeConfig();
  const enableRes = await httpRequest('POST', '/simulate/easy-split/enable', {});
  if (!enableRes.ok) {
    const errSt = cfg.isSandboxConfigured ? 'API_ERROR' : 'NOT_CONFIGURED';
    db.run(
      `INSERT INTO cashfree_easy_split_config (environment, status, last_checked_at, last_error, raw_response, updated_by)
       VALUES ('sandbox', ?, ?, ?, ?, ?)
       ON CONFLICT(environment) DO UPDATE SET status=excluded.status, last_checked_at=excluded.last_checked_at,
       last_error=excluded.last_error, raw_response=excluded.raw_response, updated_by=excluded.updated_by`,
      [errSt, h.nowSql(), enableRes.error, enableRes.raw, adminUserId]
    );
    return { ok: false, status: errSt, message: enableRes.error, data: enableRes.data };
  }
  return fetchEasySplitStatus(adminUserId);
}

function ensureVendorRow(authorId) {
  let row = db.get('SELECT * FROM author_vendors WHERE author_id = ? LIMIT 1', [authorId]);
  if (row) return row;

  const count = Number(db.scalar('SELECT COUNT(*) FROM author_vendors') || 0);
  let seq = count + 1;
  let candidateId = '';
  while (true) {
    candidateId = 'BN_AUTHOR_' + String(seq).padStart(3, '0');
    const exists = db.get('SELECT id FROM author_vendors WHERE cashfree_vendor_id = ? LIMIT 1', [candidateId]);
    if (!exists) break;
    seq++;
  }
  const testInfo = JSON.stringify({ sandbox_upi: 'success@upi', schedule_option: 1, mode: 'sandbox_test_only' });
  db.run(
    "INSERT INTO author_vendors (author_id, cashfree_vendor_id, onboarding_status, test_settlement_info, environment) VALUES (?, ?, 'PENDING', ?, 'sandbox')",
    [authorId, candidateId, testInfo]
  );
  return db.get('SELECT * FROM author_vendors WHERE author_id = ? LIMIT 1', [authorId]);
}

async function detectOutboundIp() {
  if (ipCache.ip && Date.now() - ipCache.ts < 60000) return ipCache.ip;
  for (const probeUrl of ['https://api.ipify.org', 'https://ifconfig.me/ip']) {
    try {
      const r = await fetch(probeUrl, { signal: AbortSignal.timeout(2000) });
      if (r.ok) {
        const ip = (await r.text()).trim();
        if (/^[0-9a-fA-F:.]+$/.test(ip)) {
          ipCache = { ip, ts: Date.now() };
          return ip;
        }
      }
    } catch (_) {}
  }
  return null;
}

function isIpWhitelistError(msg) {
  if (!String(msg || '').toLowerCase().includes('whitelist')) return { isWhitelist: false, blockedIp: null };
  const m = String(msg).match(/\b(\d{1,3}(?:\.\d{1,3}){3})\b/);
  return { isWhitelist: true, blockedIp: m ? m[1] : null };
}

async function onboardVendor(authorId) {
  const author = db.get(
    `SELECT a.id, a.pen_name, u.name, u.email, u.phone
     FROM authors a INNER JOIN users u ON u.id = a.user_id WHERE a.id = ? LIMIT 1`,
    [authorId]
  );
  if (!author) throw new Error('Author record not found.');
  const vendorRow = ensureVendorRow(authorId);
  const vendorId = vendorRow.cashfree_vendor_id;

  const existingRes = await httpRequest('GET', `/easy-split/vendors/${encodeURIComponent(vendorId)}`);
  let res = null;
  let alreadyExists = false;

  if (existingRes.ok) {
    res = existingRes;
    alreadyExists = true;
  } else if (
    existingRes.httpCode !== 404 &&
    !existingRes.error.toLowerCase().includes('does not exist') &&
    !existingRes.error.toLowerCase().includes('not found') &&
    existingRes.error
  ) {
    res = existingRes;
  } else {
    const digits = String(author.phone || '').replace(/\D+/g, '');
    const phone = digits.length >= 10 ? digits.slice(-10) : '9876543210';
    const payload = {
      vendor_id: vendorId,
      status: 'ACTIVE',
      name: author.pen_name,
      email: author.email,
      phone,
      verify_account: true,
      dashboard_access: false,
      schedule_option: 1,
      upi: { vpa: 'success@upi', account_holder: author.pen_name },
      kyc_details: {
        account_type: 'BUSINESS',
        business_type: 'Education',
        uidai: '753624181019',
        gst: '11AAAAA1111A1Z0',
        cin: 'L00000Aa0000AaA000000',
        pan: 'BIAPA2934N',
      },
    };
    res = await httpRequest('POST', '/easy-split/vendors', payload);
    if (!res.ok && res.httpCode === 409) {
      res = await httpRequest('GET', `/easy-split/vendors/${encodeURIComponent(vendorId)}`);
      alreadyExists = res.ok;
    }
  }

  if (!res.ok) {
    const { isWhitelist, blockedIp } = isIpWhitelistError(res.error);
    db.run(
      "UPDATE author_vendors SET onboarding_status = 'API_ERROR', last_api_response = ? WHERE id = ?",
      [res.error + (res.raw ? ` | ${res.raw}` : ''), vendorRow.id]
    );
    return { ok: false, vendor_id: vendorId, author_name: author.pen_name, status: 'API_ERROR', ip_whitelist_blocked: isWhitelist, blocked_ip: blockedIp, message: res.error };
  }

  const cfStatus = String(res.data.status || 'ACTIVE').trim().toUpperCase();
  db.run(
    `UPDATE author_vendors
     SET onboarding_status = ?, test_settlement_info = ?, last_api_response = ?,
         onboarded_at = COALESCE(onboarded_at, ?)
     WHERE id = ?`,
    [
      cfStatus,
      JSON.stringify({ sandbox_upi: 'success@upi', schedule_option: 1, mode: 'sandbox_test_only' }),
      res.raw,
      h.nowSql(),
      vendorRow.id,
    ]
  );

  return {
    ok: true,
    vendor_id: vendorId,
    author_name: author.pen_name,
    status: cfStatus,
    already_exists: alreadyExists,
    message: `Vendor ${vendorId} ${alreadyExists ? 'already registered and verified' : 'registered and activated'} in Cashfree Sandbox (Status: ${cfStatus}).`,
  };
}

async function retryAllVendors() {
  const authors = db.all('SELECT id FROM authors ORDER BY id ASC');
  let succeeded = 0;
  const results = [];
  for (const a of authors) {
    const r = await onboardVendor(a.id);
    if (r.ok) succeeded++;
    results.push(r);
  }
  return { ok: succeeded === authors.length, total: authors.length, succeeded, results };
}

async function syncVendor(authorId) {
  const vendorRow = ensureVendorRow(authorId);
  const res = await httpRequest('GET', `/easy-split/vendors/${encodeURIComponent(vendorRow.cashfree_vendor_id)}`);
  if (!res.ok) {
    return { ok: false, message: `Sync failed (${vendorRow.cashfree_vendor_id}): ${res.error}` };
  }
  const cfStatus = String(res.data.status || vendorRow.onboarding_status || 'ACTIVE').trim().toUpperCase();
  db.run('UPDATE author_vendors SET onboarding_status = ?, last_api_response = ? WHERE id = ?', [cfStatus, res.raw, vendorRow.id]);
  return { ok: true, status: cfStatus, message: `Synced ${vendorRow.cashfree_vendor_id}: Status is ${cfStatus}.` };
}

function fetchCartItems(userId) {
  return db.all(
    `SELECT c.id AS cart_id, c.book_id, c.format_type, c.quantity,
            b.title, b.author_id, b.status AS book_status,
            a.pen_name AS author_name, a.upi_id AS author_upi_id, a.upi_qr_image AS author_upi_qr, a.bank_details AS author_bank_details,
            bf.is_available,
            bp.price AS unit_price,
            COALESCE(inv.stock_quantity, 0) AS stock_quantity
     FROM cart c
     INNER JOIN books b ON b.id = c.book_id
     INNER JOIN authors a ON a.id = b.author_id
     LEFT JOIN book_formats bf ON bf.book_id = c.book_id AND bf.format_type = c.format_type
     LEFT JOIN book_prices bp ON bp.book_id = c.book_id AND bp.format_type = c.format_type
     LEFT JOIN inventory inv ON inv.book_id = c.book_id
     WHERE c.user_id = ?`,
    [userId]
  );
}

async function createSplitOrder(user, shipping, baseAppUrl) {
  const cfg = config.getCashfreeConfig();
  if (!cfg.isSandboxConfigured) {
    throw new Error('Cashfree Sandbox credentials are not configured in .env or Environment variables.');
  }
  const preItems = fetchCartItems(user.id);
  if (!preItems.length) throw new Error('Your cart is empty.');

  const cachedEs = getCachedEasySplitStatus();
  const esCheck = cachedEs.status === 'ACTIVE'
    ? { ok: true, status: 'ACTIVE', message: 'Easy Split is ACTIVE' }
    : await fetchEasySplitStatus(null);
  const esActive = !!(esCheck.ok && esCheck.status === 'ACTIVE');

  if (esActive) {
    const seen = new Set();
    for (const pItem of preItems) {
      if (seen.has(pItem.author_id)) continue;
      seen.add(pItem.author_id);
      const pv = ensureVendorRow(pItem.author_id);
      if (pv.onboarding_status !== 'ACTIVE') {
        try { await onboardVendor(pItem.author_id); } catch (_) {}
      }
    }
  }

  let itemsTotal = 0;
  let hasPhysical = false;
  const authorBuckets = new Map();
  let allAuthorsActive = true;

  for (const item of preItems) {
    if (!h.getAuthorSellingState(item.author_id).canAcceptNewOrders) {
      throw new Error(`New orders for "${item.title}" are temporarily disabled until the author activates a subscription.`);
    }
    if (item.book_status !== 'approved' || Number(item.is_available) !== 1) {
      throw new Error(`"${item.title}" is no longer available for purchase.`);
    }
    const unitPrice = Number(item.unit_price || 0);
    if (unitPrice <= 0) throw new Error(`Invalid price for "${item.title}".`);
    const qty = item.format_type === 'ebook' ? 1 : Number(item.quantity || 0);
    if (item.format_type === 'physical') {
      hasPhysical = true;
      const stock = Number(db.scalar('SELECT stock_quantity FROM inventory WHERE book_id = ?', [item.book_id]) || 0);
      if (stock < qty) throw new Error(`Insufficient stock for "${item.title}". Available: ${stock}`);
    }
    const sub = Math.round(unitPrice * qty * 100) / 100;
    itemsTotal += sub;
    if (!authorBuckets.has(item.author_id)) {
      const vr = ensureVendorRow(item.author_id);
      const isAct = vr.onboarding_status === 'ACTIVE';
      if (!isAct) allAuthorsActive = false;
      authorBuckets.set(item.author_id, {
        author_id: item.author_id,
        author_name: item.author_name,
        vendor_id: vr.cashfree_vendor_id,
        amount: 0,
      });
    }
    const bucket = authorBuckets.get(item.author_id);
    bucket.amount = Math.round((bucket.amount + sub) * 100) / 100;
  }

  if (authorBuckets.size > config.CASHFREE_MAX_VENDORS_PER_ORDER) {
    throw new Error(`Cashfree Easy Split supports a maximum of ${config.CASHFREE_MAX_VENDORS_PER_ORDER} authors per order.`);
  }
  const isSingleAuthor = authorBuckets.size === 1;
  const esStatus = String(esCheck.status || 'UNKNOWN').toUpperCase();
  if (!isSingleAuthor && ['HOLD', 'RISK_REJECTED'].includes(esStatus)) {
    throw new Error(`Cashfree Easy Split is gated in Sandbox (Status: ${esStatus}).`);
  }
  const applyEasySplit = esActive && allAuthorsActive;

  if (hasPhysical) {
    for (const k of ['shipping_name', 'shipping_phone', 'shipping_city', 'shipping_state', 'shipping_pincode']) {
      if (!String(shipping[k] || '').trim()) throw new Error('Please fill in all delivery address fields for physical books.');
    }
    if (!String(shipping.shipping_address || '').trim() && (!String(shipping.shipping_house || '').trim() || !String(shipping.shipping_street || '').trim())) {
      throw new Error('Please enter House/Flat Number and Street address for physical delivery.');
    }
    if (!h.validateIndianPincode(shipping.shipping_pincode)) {
      throw new Error('Please enter a valid 6-digit PIN code.');
    }
  }

  const deliveryCharge = hasPhysical && cfg.deliveryCharge > 0 ? cfg.deliveryCharge : 0;
  const orderAmount = Math.round((itemsTotal + deliveryCharge) * 100) / 100;
  if (deliveryCharge > 0) {
    for (const it of preItems) {
      if (it.format_type === 'physical') {
        const b = authorBuckets.get(it.author_id);
        b.amount = Math.round((b.amount + deliveryCharge) * 100) / 100;
        break;
      }
    }
  }

  const orderSplits = Array.from(authorBuckets.values()).map((b) => ({ vendor_id: b.vendor_id, amount: b.amount }));
  const d = new Date();
  const ymd = `${d.getFullYear()}${String(d.getMonth() + 1).padStart(2, '0')}${String(d.getDate()).padStart(2, '0')}`;
  const merchantOrderId = `BN-CF-${ymd}-${crypto.randomBytes(3).toString('hex').toUpperCase()}`;
  const phoneDigits = String((shipping && shipping.shipping_phone) || user.phone || '').replace(/\D+/g, '');
  const customerPhone = phoneDigits.length >= 10 ? phoneDigits.slice(-10) : '9876543210';
  const cleanBase = baseAppUrl.replace(/\/+$/, '');

  const orderPayload = {
    order_id: merchantOrderId,
    order_amount: orderAmount,
    order_currency: config.CURRENCY_CODE,
    customer_details: {
      customer_id: `cust_${user.id}`,
      customer_name: String(user.name || 'BookNest Customer').trim(),
      customer_email: String(user.email || '').trim(),
      customer_phone: customerPhone,
    },
    order_meta: {
      return_url: `${cleanBase}/customer/cashfree_pay.php?order_id={order_id}`,
      notify_url: `${cleanBase}/cashfree_webhook.php`,
    },
    order_note: applyEasySplit
      ? 'BookNest Easy Split Sandbox Order'
      : isSingleAuthor
        ? 'BookNest Direct Single-Author Sandbox Order (0% Commission)'
        : 'BookNest Combined Sandbox Order (0% Commission)',
  };
  if (applyEasySplit) orderPayload.order_splits = orderSplits;

  const cfOrderRes = await httpRequest('POST', '/orders', orderPayload);
  if (!cfOrderRes.ok) throw new Error(`Cashfree Create Order failed: ${cfOrderRes.error}`);
  const cfOrderData = cfOrderRes.data;
  const cfOrderId = String(cfOrderData.cf_order_id || '');
  const paymentSessionId = String(cfOrderData.payment_session_id || '');
  if (!paymentSessionId) throw new Error('Cashfree Create Order succeeded but did not return payment_session_id.');

  const cfSessRes = await httpRequest('POST', '/orders/sessions', {
    payment_session_id: paymentSessionId,
    payment_method: { upi: { channel: 'qrcode' } },
  });
  const cfPaymentId = cfSessRes.ok ? String(cfSessRes.data.cf_payment_id || '') : '';
  const qrBase64 = cfSessRes.ok ? String((cfSessRes.data.data && cfSessRes.data.data.payload && cfSessRes.data.data.payload.qrcode) || '') : '';

  const result = db.transaction(() => {
    const items = fetchCartItems(user.id);
    if (!items.length) throw new Error('Your cart is empty.');

    const combinedAddr = hasPhysical
      ? (String(shipping.shipping_address || '').trim() || [shipping.shipping_house, shipping.shipping_street].filter(Boolean).join(', '))
      : null;
    const ordIns = db.run(
      `INSERT INTO orders (order_number, user_id, total_amount, payment_status, order_status, is_demo,
        shipping_name, shipping_phone, shipping_house, shipping_street, shipping_address, shipping_city, shipping_state, shipping_pincode, shipping_country)
       VALUES (?, ?, ?, 'pending', 'placed', 0, ?, ?, ?, ?, ?, ?, ?, ?, ?)`,
      [
        merchantOrderId,
        user.id,
        orderAmount,
        hasPhysical ? shipping.shipping_name.trim() : user.name || null,
        hasPhysical ? shipping.shipping_phone.trim() : user.phone || null,
        hasPhysical ? String(shipping.shipping_house || '').trim() || null : null,
        hasPhysical ? String(shipping.shipping_street || '').trim() || null : null,
        combinedAddr,
        hasPhysical ? shipping.shipping_city.trim() : null,
        hasPhysical ? shipping.shipping_state.trim() : null,
        hasPhysical ? shipping.shipping_pincode.trim() : null,
        hasPhysical ? String(shipping.shipping_country || 'India').trim() : 'India',
      ]
    );
    const orderId = ordIns.lastInsertRowid;

    let deliveryAssigned = false;
    for (const it of items) {
      const qty = it.format_type === 'ebook' ? 1 : Number(it.quantity);
      const unitPrice = Number(it.unit_price);
      const sub = Math.round(unitPrice * qty * 100) / 100;
      const itemIns = db.run(
        "INSERT INTO order_items (order_id, book_id, format_type, quantity, unit_price, subtotal, ebook_access, author_approval_status) VALUES (?, ?, ?, ?, ?, ?, 'locked', 'not_required')",
        [orderId, it.book_id, it.format_type, qty, unitPrice, sub]
      );
      if (it.format_type === 'physical') {
        const dec = db.run('UPDATE inventory SET stock_quantity = stock_quantity - ? WHERE book_id = ? AND stock_quantity >= ?', [qty, it.book_id, qty]);
        if (dec.changes === 0) throw new Error(`Stock update failed for "${it.title}".`);
      }
      let allocAmt = sub;
      if (!deliveryAssigned && deliveryCharge > 0 && it.format_type === 'physical') {
        allocAmt = Math.round((allocAmt + deliveryCharge) * 100) / 100;
        deliveryAssigned = true;
      }
      db.run(
        "INSERT INTO cashfree_vendor_allocations (order_id, order_item_id, author_id, cashfree_vendor_id, allocated_amount, commission_amount, settlement_status, environment) VALUES (?, ?, ?, ?, ?, 0.00, 'pending', 'sandbox')",
        [orderId, itemIns.lastInsertRowid, it.author_id, authorBuckets.get(it.author_id).vendor_id, allocAmt]
      );
    }

    db.run(
      `INSERT INTO cashfree_orders (order_id, merchant_order_id, cf_order_id, payment_session_id, cf_payment_id, qr_code_base64, order_amount, delivery_charge, order_status, environment, easy_split_applied, raw_response)
       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'sandbox', ?, ?)`,
      [
        orderId,
        merchantOrderId,
        cfOrderId || null,
        paymentSessionId,
        cfPaymentId || null,
        qrBase64 || null,
        orderAmount,
        deliveryCharge,
        String(cfOrderData.order_status || 'ACTIVE'),
        applyEasySplit ? 1 : 0,
        JSON.stringify({ order: cfOrderData, session: cfSessRes.data }),
      ]
    );

    h.logPaymentAudit(null, orderId, user.id, 'customer', 'cashfree_sandbox_order_created', `Created Cashfree Sandbox order ${merchantOrderId}`);
    db.run('DELETE FROM cart WHERE user_id = ?', [user.id]);
    return { order_id: orderId, merchant_order_id: merchantOrderId };
  });

  return result;
}

function applyVerifiedPaymentState(merchantOrderId, cfOrderData, cfPaymentsList, actorUserId = 0) {
  return db.transaction(() => {
    const cfOrder = db.get(
      `SELECT co.*, o.id AS bn_order_id, o.user_id AS customer_id, o.payment_status AS bn_payment_status, o.order_status AS bn_order_status
       FROM cashfree_orders co INNER JOIN orders o ON o.id = co.order_id
       WHERE co.merchant_order_id = ? AND co.environment = 'sandbox' LIMIT 1`,
      [merchantOrderId]
    );
    if (!cfOrder) throw new Error(`Cashfree Sandbox order not found: ${merchantOrderId}`);

    const orderId = cfOrder.bn_order_id;
    const customerId = cfOrder.customer_id;
    const orderItems = db.all('SELECT * FROM order_items WHERE order_id = ?', [orderId]);

    const cfOrderStatus = String(cfOrderData.order_status || cfOrder.order_status || '').trim().toUpperCase();
    const latestPayment = Array.isArray(cfPaymentsList) && cfPaymentsList.length ? cfPaymentsList[0] : null;
    const cfPayStatus = latestPayment ? String(latestPayment.payment_status || 'PENDING').trim().toUpperCase() : (cfOrderStatus === 'PAID' ? 'SUCCESS' : 'PENDING');
    const cfPayId = latestPayment ? String(latestPayment.cf_payment_id || cfOrder.cf_payment_id || '') : String(cfOrder.cf_payment_id || '');
    const bankRef = latestPayment ? String(latestPayment.bank_reference || '') : '';

    if (latestPayment && cfPayId) {
      db.run(
        `INSERT INTO cashfree_payment_transactions (cashfree_order_id, order_id, cf_payment_id, payment_status, payment_method, payment_amount, bank_reference, payment_time, raw_response)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
         ON CONFLICT(cf_payment_id) DO UPDATE SET payment_status=excluded.payment_status, bank_reference=excluded.bank_reference, raw_response=excluded.raw_response`,
        [cfOrder.id, orderId, cfPayId, cfPayStatus, String(latestPayment.payment_group || 'upi_qrcode'), Number(latestPayment.payment_amount || cfOrder.order_amount), bankRef || null, h.nowSql(), JSON.stringify(latestPayment)]
      );
    }

    db.run('UPDATE cashfree_orders SET order_status = ?, cf_payment_id = COALESCE(?, cf_payment_id) WHERE id = ?', [cfOrderStatus, cfPayId || null, cfOrder.id]);

    if (cfOrderStatus === 'PAID' || cfPayStatus === 'SUCCESS') {
      if (cfOrder.bn_payment_status === 'paid') {
        return { status: 'PAID', message: 'Payment already verified earlier (idempotent).' };
      }
      const txnRef = cfPayId ? `CF_SBX_${cfPayId}` : `CF_SBX_${merchantOrderId}`;
      const hasPhysical = orderItems.some((it) => it.format_type === 'physical');
      const hasEbook = orderItems.some((it) => it.format_type === 'ebook');
      const primaryAuthorId = Number(db.scalar('SELECT b.author_id FROM order_items oi INNER JOIN books b ON b.id=oi.book_id WHERE oi.order_id=? LIMIT 1', [orderId]) || 0) || null;

      if (!db.get('SELECT id FROM payments WHERE order_id = ? LIMIT 1', [orderId])) {
        const now = h.nowSql();
        db.run(
          `INSERT INTO payments (order_id, author_id, user_id, payment_gateway, gateway_order_id, transaction_id, amount, currency, payment_method, is_demo, payment_mode, verification_status, verified_by, verified_at, verification_remarks, submitted_at, status, gateway_response, paid_at)
           VALUES (?, ?, ?, 'cashfree_sandbox', ?, ?, ?, 'INR', 'cashfree_upi_qr', 0, 'cashfree_sandbox', 'verified', ?, ?, ?, ?, 'success', ?, ?)`,
          [orderId, primaryAuthorId, customerId, String(cfOrder.cf_order_id || merchantOrderId), txnRef, cfOrder.order_amount, actorUserId > 0 ? actorUserId : customerId, now, `Cashfree Sandbox payment verified (${txnRef}).`, now, JSON.stringify({ order: cfOrderData, payment: latestPayment }), now]
        );
      }

      const targetStatus = hasPhysical ? 'placed' : 'completed';
      db.run("UPDATE orders SET payment_status = 'paid', order_status = ? WHERE id = ?", [targetStatus, orderId]);
      const now = h.nowSql();
      for (const it of orderItems) {
        const newAccess = it.format_type === 'ebook' && it.ebook_access === 'locked' ? 'unlocked' : it.ebook_access;
        db.run(
          "UPDATE order_items SET ebook_access = ?, author_approval_status = 'approved', author_reviewed_at = COALESCE(author_reviewed_at, ?), author_remarks = 'Cashfree Sandbox Easy Split Verified' WHERE id = ?",
          [newAccess, now, it.id]
        );
      }

      h.createBooknestNotification(
        customerId,
        orderId,
        null,
        'order_accepted',
        `Cashfree Sandbox Payment Confirmed #${merchantOrderId}`,
        `Your Cashfree Sandbox payment was verified. ${hasEbook ? 'eBooks are unlocked in Purchased eBooks. ' : ''}${hasPhysical ? 'Physical books are ready for author dispatch.' : ''}`
      );
      const custName = String(db.scalar('SELECT name FROM users WHERE id = ?', [customerId]) || 'Customer');
      h.notifyAuthorsForOrder(orderId, custName, merchantOrderId, 'Paid via Cashfree');
      h.consumeAuthorFreeTrialOnOrder(orderId, merchantOrderId);
      return { status: 'PAID', orderId, message: 'Cashfree Sandbox payment verified! eBooks unlocked and vendor allocations confirmed.' };
    }

    if (['FAILED', 'CANCELLED', 'USER_DROPPED'].includes(cfPayStatus) || ['EXPIRED', 'TERMINATED'].includes(cfOrderStatus)) {
      if (!['failed', 'paid'].includes(cfOrder.bn_payment_status)) {
        db.run("UPDATE orders SET payment_status = 'failed', order_status = 'cancelled' WHERE id = ?", [orderId]);
        for (const it of orderItems) {
          if (it.format_type === 'physical') {
            db.run('UPDATE inventory SET stock_quantity = stock_quantity + ? WHERE book_id = ?', [it.quantity, it.book_id]);
          } else {
            db.run("UPDATE order_items SET ebook_access = 'locked' WHERE id = ?", [it.id]);
          }
        }
        db.run("UPDATE cashfree_vendor_allocations SET settlement_status = 'failed' WHERE order_id = ?", [orderId]);
      }
      return { status: 'FAILED', message: 'Cashfree Sandbox payment failed. eBooks remain locked and reserved stock was restored.' };
    }

    return { status: 'PENDING', message: 'Payment is still PENDING in Cashfree Sandbox.' };
  });
}

async function verifyOrderPayment(merchantOrderId, actorUserId = 0) {
  const ordRes = await httpRequest('GET', `/orders/${encodeURIComponent(merchantOrderId)}`);
  if (!ordRes.ok) throw new Error(`Unable to verify Cashfree order: ${ordRes.error}`);
  const payRes = await httpRequest('GET', `/orders/${encodeURIComponent(merchantOrderId)}/payments`);
  let list = [];
  if (payRes.ok) {
    if (Array.isArray(payRes.data)) list = payRes.data;
    else if (payRes.data && payRes.data.cf_payment_id) list = [payRes.data];
  }
  const state = applyVerifiedPaymentState(merchantOrderId, ordRes.data, list, actorUserId);
  if (state && state.status === 'PAID' && state.orderId) {
    try {
      await emailService.sendOrderConfirmationEmail(state.orderId);
      await emailService.sendAuthorNewOrderEmails(state.orderId, 'Paid via Cashfree');
    } catch (_) {}
  }
  return state;
}

function verifyWebhookSignature(timestamp, rawBody, signature) {
  const cfg = config.getCashfreeConfig();
  if (!cfg.secretKey || !timestamp || !signature) return false;
  const expected = crypto.createHmac('sha256', cfg.secretKey).update(`${timestamp}.${rawBody}`).digest('base64');
  const a = Buffer.from(expected);
  const b = Buffer.from(signature);
  return a.length === b.length && crypto.timingSafeEqual(a, b);
}

function handleWebhook(headers, rawBody) {
  const norm = {};
  for (const [k, v] of Object.entries(headers || {})) {
    norm[k.toLowerCase()] = Array.isArray(v) ? String(v[0]) : String(v);
  }
  const timestamp = (norm['x-webhook-timestamp'] || '').trim();
  const signature = (norm['x-webhook-signature'] || '').trim();
  const sigValid = verifyWebhookSignature(timestamp, rawBody, signature);

  let payload;
  try { payload = JSON.parse(rawBody); } catch (_) {
    return { http_code: 400, ok: false, message: 'Invalid JSON webhook payload.' };
  }
  if (!payload || typeof payload !== 'object') {
    return { http_code: 400, ok: false, message: 'Invalid webhook payload.' };
  }

  const eventType = String(payload.type || payload.event || 'UNKNOWN').trim().toUpperCase();
  const dataNode = payload.data || {};
  const merchantOrderId = String((dataNode.order && dataNode.order.order_id) || dataNode.merchant_order_id || '');
  const eventId = String(payload.event_id || `${eventType}_${merchantOrderId || 'no_ord'}_${timestamp}`).trim();
  const payloadHash = crypto.createHash('sha256').update(rawBody).digest('hex');

  if (!sigValid) {
    const invId = (`INVALID_${crypto.randomBytes(4).toString('hex')}_${eventId}`).slice(0, 120);
    const invHash = crypto.createHash('sha256').update(`INVALID_${Date.now()}_${crypto.randomBytes(4).toString('hex')}_${rawBody}`).digest('hex');
    db.run(
      'INSERT INTO cashfree_webhook_logs (event_id, event_type, merchant_order_id, signature_valid, payload_hash, raw_payload, processed, processing_note) VALUES (?, ?, ?, 0, ?, ?, 0, ?)',
      [invId, eventType, merchantOrderId || null, invHash, rawBody, 'Rejected: Invalid webhook signature']
    );
    return { http_code: 401, ok: false, message: 'Invalid webhook signature.' };
  }

  const dup = db.get('SELECT id FROM cashfree_webhook_logs WHERE (event_id = ? OR payload_hash = ?) AND signature_valid = 1 LIMIT 1', [eventId, payloadHash]);
  if (dup) {
    return { http_code: 200, ok: true, duplicate: true, message: 'Duplicate webhook ignored safely.' };
  }

  const ins = db.run(
    'INSERT INTO cashfree_webhook_logs (event_id, event_type, merchant_order_id, signature_valid, payload_hash, raw_payload, processed, processing_note) VALUES (?, ?, ?, 1, ?, ?, 0, ?)',
    [eventId, eventType, merchantOrderId || null, payloadHash, rawBody, 'Signature verified; processing']
  );

  let note = `Logged webhook event ${eventType}`;
  if (['PAYMENT_SUCCESS_WEBHOOK', 'PAYMENT_FAILED_WEBHOOK', 'PAYMENT_USER_DROPPED_WEBHOOK'].includes(eventType) && merchantOrderId) {
    const ordNode = dataNode.order || { order_status: eventType === 'PAYMENT_SUCCESS_WEBHOOK' ? 'PAID' : 'ACTIVE' };
    const payNode = dataNode.payment || null;
    if (merchantOrderId.startsWith('BN-SUB-')) {
      const r = applySubscriptionPaymentState(merchantOrderId, ordNode, payNode ? [payNode] : []);
      note = `Subscription ${merchantOrderId} -> ${r.status}`;
      if (r && r.status === 'PAID' && r.subscriptionId) {
        emailService.sendAuthorSubscriptionActivatedEmail(r.subscriptionId).catch(() => {});
      }
    } else {
      const r = applyVerifiedPaymentState(merchantOrderId, ordNode, payNode ? [payNode] : [], 0);
      note = `Order ${merchantOrderId} -> ${r.status}`;
      if (r && r.status === 'PAID' && r.orderId) {
        emailService.sendOrderConfirmationEmail(r.orderId).catch(() => {});
        emailService.sendAuthorNewOrderEmails(r.orderId, 'Paid via Cashfree').catch(() => {});
      }
    }
  } else if (['VENDOR_SETTLEMENT_INITIATED', 'VENDOR_SETTLEMENT_SUCCESS', 'VENDOR_SETTLEMENT_FAILED'].includes(eventType)) {
    const vId = String(dataNode.vendor_id || dataNode.merchant_vendor_id || '');
    const vOrdId = String(dataNode.order_id || merchantOrderId);
    const targetSettle = eventType === 'VENDOR_SETTLEMENT_SUCCESS' ? 'settled' : (eventType === 'VENDOR_SETTLEMENT_FAILED' ? 'failed' : 'initiated');
    if (vId && vOrdId) {
      db.run(
        `UPDATE cashfree_vendor_allocations SET settlement_status = ?
         WHERE cashfree_vendor_id = ? AND order_id IN (SELECT id FROM orders WHERE order_number = ?)`,
        [targetSettle, vId, vOrdId]
      );
      note = `Vendor ${vId} settlement updated to ${targetSettle}`;
    }
  }

  db.run('UPDATE cashfree_webhook_logs SET processed = 1, processing_note = ? WHERE id = ?', [note, ins.lastInsertRowid]);
  return { http_code: 200, ok: true, duplicate: false, message: note };
}

async function simulateSettlement(merchantOrderId, authorId, entityStatus, adminUserId, errorReason = '') {
  const st = String(entityStatus || '').trim().toUpperCase();
  if (!['INITIATED', 'SUCCESS', 'FAILED'].includes(st)) {
    throw new Error('Invalid settlement simulation status (must be INITIATED, SUCCESS, or FAILED).');
  }
  const rows = db.all(
    `SELECT va.*, o.id AS bn_order_id, o.payment_status
     FROM cashfree_vendor_allocations va INNER JOIN orders o ON o.id = va.order_id
     WHERE o.order_number = ? AND va.author_id = ? AND va.environment = 'sandbox'`,
    [merchantOrderId, authorId]
  );
  if (!rows.length) throw new Error(`No Cashfree vendor allocation found for order ${merchantOrderId}.`);
  if (rows[0].payment_status !== 'paid') throw new Error('Cannot simulate settlement until payment is PAID.');

  const vendorId = rows[0].cashfree_vendor_id;
  const totalAmt = rows.reduce((acc, r) => acc + Number(r.allocated_amount || 0), 0);
  const payload = { merchant_vendor_id: vendorId, entity_status: st, merchant_order_ids: [merchantOrderId] };
  if (st === 'FAILED' && errorReason.trim()) payload.error_reason = errorReason.trim();

  const res = await httpRequest('POST', '/simulate/settlement/vendor', payload);
  if (!res.ok) throw new Error(`Cashfree Simulate Vendor Settlement failed: ${res.error}`);

  const settleRef = String(res.data.settlement_id || `CF_STL_${crypto.randomBytes(5).toString('hex').toUpperCase()}`);
  const mappedStatus = st === 'SUCCESS' ? 'settled' : (st === 'FAILED' ? 'failed' : 'initiated');

  db.transaction(() => {
    db.run(
      `INSERT INTO cashfree_settlements (settlement_ref, order_id, author_id, cashfree_vendor_id, amount, entity_status, error_reason, environment, raw_response, simulated_by)
       VALUES (?, ?, ?, ?, ?, ?, ?, 'sandbox', ?, ?)`,
      [settleRef, rows[0].bn_order_id, authorId, vendorId, totalAmt, st, errorReason || null, res.raw, adminUserId]
    );
    db.run(
      "UPDATE cashfree_vendor_allocations SET settlement_status = ?, settlement_ref = ? WHERE order_id = ? AND author_id = ? AND environment = 'sandbox'",
      [mappedStatus, settleRef, rows[0].bn_order_id, authorId]
    );
  });

  return { ok: true, settlement_ref: settleRef, entity_status: st, amount: totalAmt };
}

async function createRefund(orderId, refundAmount, refundNote, adminUserId) {
  let note = String(refundNote || 'SUCCESS').trim().toUpperCase();
  if (!['SUCCESS', 'FAILED', 'PENDING'].includes(note)) note = 'SUCCESS';

  const cfOrder = db.get(
    `SELECT co.*, o.total_amount, o.payment_status
     FROM cashfree_orders co INNER JOIN orders o ON o.id = co.order_id
     WHERE o.id = ? AND co.environment = 'sandbox' LIMIT 1`,
    [orderId]
  );
  if (!cfOrder) throw new Error('Cashfree Sandbox order not found.');
  if (cfOrder.payment_status !== 'paid') throw new Error('Only PAID orders can be refunded.');
  if (refundAmount <= 0 || refundAmount > Number(cfOrder.total_amount)) throw new Error('Invalid refund amount.');

  const refundId = `BN_REF_${Date.now()}_${crypto.randomBytes(2).toString('hex').toUpperCase()}`;
  const res = await httpRequest('POST', `/orders/${encodeURIComponent(cfOrder.merchant_order_id)}/refunds`, {
    refund_amount: Math.round(refundAmount * 100) / 100,
    refund_id: refundId,
    refund_note: note,
  });
  if (!res.ok) throw new Error(`Cashfree Refund API failed: ${res.error}`);

  const cfRefundId = String(res.data.cf_refund_id || '');
  const refundStatus = String(res.data.refund_status || note).trim().toUpperCase();

  db.transaction(() => {
    db.run(
      "INSERT INTO cashfree_refunds (refund_id, order_id, cf_refund_id, refund_amount, refund_status, refund_note, environment, raw_response, created_by) VALUES (?, ?, ?, ?, ?, ?, 'sandbox', ?, ?)",
      [refundId, orderId, cfRefundId || null, refundAmount, refundStatus, note, res.raw, adminUserId]
    );
    if (refundStatus === 'SUCCESS') {
      db.run("UPDATE orders SET payment_status = 'refunded', order_status = 'cancelled' WHERE id = ?", [orderId]);
      db.run("UPDATE order_items SET ebook_access = 'revoked' WHERE order_id = ? AND format_type = 'ebook'", [orderId]);
      db.run("UPDATE cashfree_vendor_allocations SET settlement_status = 'refunded' WHERE order_id = ?", [orderId]);
    }
  });

  return { refund_id: refundId, cf_refund_id: cfRefundId, refund_status: refundStatus };
}

function getAuthorDashboard(authorId) {
  const vendor = ensureVendorRow(authorId);
  const stats = db.get(
    `SELECT COALESCE(SUM(CASE WHEN o.payment_status = 'paid' THEN oi.quantity ELSE 0 END), 0) AS books_sold,
            COALESCE(SUM(CASE WHEN o.payment_status = 'paid' THEN va.allocated_amount ELSE 0 END), 0) AS total_allocated,
            COALESCE(SUM(CASE WHEN o.payment_status = 'paid' AND va.settlement_status IN ('pending', 'initiated') THEN va.allocated_amount ELSE 0 END), 0) AS pending_settlement,
            COALESCE(SUM(CASE WHEN va.settlement_status = 'settled' THEN va.allocated_amount ELSE 0 END), 0) AS successful_settlement,
            COALESCE(SUM(CASE WHEN va.settlement_status = 'failed' THEN va.allocated_amount ELSE 0 END), 0) AS failed_settlement
     FROM cashfree_vendor_allocations va
     INNER JOIN orders o ON o.id = va.order_id
     INNER JOIN order_items oi ON oi.id = va.order_item_id
     WHERE va.author_id = ? AND va.environment = 'sandbox'`,
    [authorId]
  ) || { books_sold: 0, total_allocated: 0, pending_settlement: 0, successful_settlement: 0, failed_settlement: 0 };

  const allocations = db.all(
    `SELECT va.*, o.order_number, o.payment_status, o.order_status, o.created_at AS order_date,
            b.title AS book_title, oi.format_type, oi.quantity,
            co.cf_order_id, co.cf_payment_id, pt.bank_reference
     FROM cashfree_vendor_allocations va
     INNER JOIN orders o ON o.id = va.order_id
     INNER JOIN order_items oi ON oi.id = va.order_item_id
     INNER JOIN books b ON b.id = oi.book_id
     LEFT JOIN cashfree_orders co ON co.order_id = o.id
     LEFT JOIN cashfree_payment_transactions pt ON pt.order_id = o.id
     WHERE va.author_id = ? AND va.environment = 'sandbox'
     ORDER BY o.created_at DESC`,
    [authorId]
  );
  return { vendor, stats, allocations };
}

async function createSubscriptionOrder(user, authorId, planId, baseAppUrl) {
  const cfg = config.getCashfreeConfig();
  if (!cfg.isSandboxConfigured) throw new Error('Cashfree Sandbox credentials are not configured.');
  const plan = db.get('SELECT * FROM subscription_plans WHERE id = ? AND is_active = 1 LIMIT 1', [planId]);
  if (!plan) throw new Error('Selected subscription plan is not available.');
  const amount = Math.round(Number(plan.price) * 100) / 100;
  if (amount <= 0) throw new Error('Invalid subscription plan price.');

  const d = new Date();
  const ymd = `${d.getFullYear()}${String(d.getMonth() + 1).padStart(2, '0')}${String(d.getDate()).padStart(2, '0')}`;
  const merchantOrderId = `BN-SUB-${ymd}-${crypto.randomBytes(3).toString('hex').toUpperCase()}`;
  const phoneDigits = String(user.phone || '').replace(/\D+/g, '');
  const phone = phoneDigits.length >= 10 ? phoneDigits.slice(-10) : '9876543210';
  const cleanBase = baseAppUrl.replace(/\/+$/, '');

  const cfOrderRes = await httpRequest('POST', '/orders', {
    order_id: merchantOrderId,
    order_amount: amount,
    order_currency: config.CURRENCY_CODE,
    customer_details: {
      customer_id: `author_${authorId}`,
      customer_name: String(user.name || 'BookNest Author').trim(),
      customer_email: String(user.email || '').trim(),
      customer_phone: phone,
    },
    order_meta: {
      return_url: `${cleanBase}/author/subscription_pay.php?order_id={order_id}`,
      notify_url: `${cleanBase}/cashfree_webhook.php`,
    },
    order_note: `BookNest Author Subscription: ${plan.name} (${plan.duration_days} days)`,
  });
  if (!cfOrderRes.ok) throw new Error(`Cashfree Subscription Order failed: ${cfOrderRes.error}`);
  const cfOrderData = cfOrderRes.data;
  const cfOrderId = String(cfOrderData.cf_order_id || '');
  const paymentSessionId = String(cfOrderData.payment_session_id || '');
  if (!paymentSessionId) throw new Error('Cashfree did not return a payment session for this subscription.');

  const cfSessRes = await httpRequest('POST', '/orders/sessions', {
    payment_session_id: paymentSessionId,
    payment_method: { upi: { channel: 'qrcode' } },
  });
  const cfPaymentId = cfSessRes.ok ? String(cfSessRes.data.cf_payment_id || '') : '';
  const qrBase64 = cfSessRes.ok ? String((cfSessRes.data.data && cfSessRes.data.data.payload && cfSessRes.data.data.payload.qrcode) || '') : '';

  db.run(
    `INSERT INTO cashfree_subscription_orders (merchant_order_id, author_id, user_id, plan_id, cf_order_id, payment_session_id, cf_payment_id, qr_code_base64, order_amount, payment_status, environment, raw_response)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', 'sandbox', ?)`,
    [merchantOrderId, authorId, user.id, planId, cfOrderId || null, paymentSessionId, cfPaymentId || null, qrBase64 || null, amount, JSON.stringify({ order: cfOrderData, session: cfSessRes.data })]
  );

  return { merchant_order_id: merchantOrderId, cf_order_id: cfOrderId, payment_session_id: paymentSessionId, cf_payment_id: cfPaymentId, order_amount: amount };
}

function applySubscriptionPaymentState(merchantOrderId, cfOrderData, cfPaymentsList) {
  const latestPayment = Array.isArray(cfPaymentsList) && cfPaymentsList.length ? cfPaymentsList[0] : {};
  const cfOrderStatus = String(cfOrderData.order_status || '').trim().toUpperCase();
  const cfPayStatus = String(latestPayment.payment_status || '').trim().toUpperCase();

  return db.transaction(() => {
    const row = db.get(
      `SELECT cso.*, sp.duration_days, sp.name AS plan_name
       FROM cashfree_subscription_orders cso INNER JOIN subscription_plans sp ON sp.id = cso.plan_id
       WHERE cso.merchant_order_id = ? AND cso.environment = 'sandbox' LIMIT 1`,
      [merchantOrderId]
    );
    if (!row) throw new Error('Cashfree subscription order not found.');

    const authorId = row.author_id;
    const cfPayId = String(latestPayment.cf_payment_id || row.cf_payment_id || '');
    const bankRef = String(latestPayment.bank_reference || '');

    if (cfOrderStatus === 'PAID' || cfPayStatus === 'SUCCESS') {
      if (row.payment_status === 'paid' && row.subscription_id) {
        return { status: 'PAID', message: 'Your subscription is active!' };
      }
      const days = Math.max(1, Number(row.duration_days));
      const now = h.nowSql();
      const curActive = db.get(
        "SELECT id, start_date, expiry_date FROM author_subscriptions WHERE author_id = ? AND status = 'active' AND expiry_date > ? ORDER BY expiry_date DESC LIMIT 1",
        [authorId, now]
      );

      let isRenewal = 0;
      let startDate = now;
      let expiryDate = h.addDaysSql(null, days);
      if (curActive) {
        isRenewal = 1;
        startDate = curActive.start_date || now;
        expiryDate = h.addDaysSql(curActive.expiry_date, days);
        db.run("UPDATE author_subscriptions SET status = 'expired' WHERE author_id = ? AND status = 'active'", [authorId]);
      }

      const subIns = db.run(
        "INSERT INTO author_subscriptions (author_id, plan_id, status, start_date, expiry_date, is_renewal, admin_remarks, reviewed_at) VALUES (?, ?, 'active', ?, ?, ?, 'Activated via Cashfree Payment Gateway (Sandbox)', ?)",
        [authorId, row.plan_id, startDate, expiryDate, isRenewal, now]
      );
      const subscriptionId = subIns.lastInsertRowid;

      let utrRef = `CF-${bankRef || cfPayId || merchantOrderId}`;
      if (db.get('SELECT id FROM subscription_payments WHERE utr_number = ? LIMIT 1', [utrRef])) {
        utrRef = `CF-${merchantOrderId}`;
      }
      db.run(
        "INSERT INTO subscription_payments (subscription_id, author_id, plan_id, amount, utr_number, payment_method, payment_status, payment_date, verified_at) VALUES (?, ?, ?, ?, ?, 'cashfree_sandbox', 'approved', ?, ?)",
        [subscriptionId, authorId, row.plan_id, row.order_amount, utrRef, now, now]
      );
      db.run(
        "UPDATE cashfree_subscription_orders SET payment_status = 'paid', subscription_id = ?, cf_payment_id = COALESCE(NULLIF(?, ''), cf_payment_id), bank_reference = NULLIF(?, ''), raw_response = ? WHERE id = ?",
        [subscriptionId, cfPayId, bankRef, JSON.stringify({ order: cfOrderData, payment: latestPayment }), row.id]
      );
      h.markAuthorTrialCompletedOnSubscribe(authorId, row.plan_name);
      return { status: 'PAID', subscriptionId, message: `Subscription activated until ${h.formatDate(expiryDate)}!` };
    }

    if (['FAILED', 'CANCELLED', 'USER_DROPPED'].includes(cfPayStatus) || ['EXPIRED', 'TERMINATED'].includes(cfOrderStatus)) {
      db.run("UPDATE cashfree_subscription_orders SET payment_status = 'failed', raw_response = ? WHERE id = ?", [JSON.stringify({ order: cfOrderData, payment: latestPayment }), row.id]);
      return { status: 'FAILED', message: 'Subscription payment was not completed. Please try again.' };
    }

    return { status: 'PENDING', message: 'Subscription payment is still pending with Cashfree.' };
  });
}

async function verifySubscriptionPayment(merchantOrderId, authorId) {
  const chk = db.get("SELECT id FROM cashfree_subscription_orders WHERE merchant_order_id = ? AND author_id = ? AND environment = 'sandbox' LIMIT 1", [merchantOrderId, authorId]);
  if (!chk) throw new Error('Subscription payment session not found.');
  const ordRes = await httpRequest('GET', `/orders/${encodeURIComponent(merchantOrderId)}`);
  if (!ordRes.ok) throw new Error(`Unable to verify subscription status: ${ordRes.error}`);
  const payRes = await httpRequest('GET', `/orders/${encodeURIComponent(merchantOrderId)}/payments`);
  let list = [];
  if (payRes.ok) {
    if (Array.isArray(payRes.data)) list = payRes.data;
    else if (payRes.data && payRes.data.cf_payment_id) list = [payRes.data];
  }
  const state = applySubscriptionPaymentState(merchantOrderId, ordRes.data, list);
  if (state && state.status === 'PAID' && state.subscriptionId) {
    try { await emailService.sendAuthorSubscriptionActivatedEmail(state.subscriptionId); } catch (_) {}
  }
  return state;
}

module.exports = {
  httpRequest,
  getCachedEasySplitStatus,
  fetchEasySplitStatus,
  enableEasySplit,
  ensureVendorRow,
  detectOutboundIp,
  isIpWhitelistError,
  onboardVendor,
  retryAllVendors,
  syncVendor,
  createSplitOrder,
  applyVerifiedPaymentState,
  verifyOrderPayment,
  verifyWebhookSignature,
  handleWebhook,
  simulateSettlement,
  createRefund,
  getAuthorDashboard,
  createSubscriptionOrder,
  applySubscriptionPaymentState,
  verifySubscriptionPayment,
};
