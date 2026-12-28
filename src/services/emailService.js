const nodemailer = require('nodemailer');
const config = require('../config');
const db = require('../db');
const h = require('../helpers');

let cachedTransporter = null;
let cachedTransportKey = '';

function escapeHtml(str) {
  return String(str || '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;');
}

function getTransporter(mailCfg) {
  const key = `${mailCfg.host}|${mailCfg.port}|${mailCfg.secure}|${mailCfg.user}|${mailCfg.pass}`;
  if (cachedTransporter && cachedTransportKey === key) return cachedTransporter;
  cachedTransporter = nodemailer.createTransport({
    host: mailCfg.host,
    port: mailCfg.port,
    secure: mailCfg.secure,
    requireTLS: mailCfg.port === 587 && !mailCfg.secure,
    family: 4,
    connectionTimeout: 10000,
    greetingTimeout: 10000,
    socketTimeout: 15000,
    auth: {
      user: mailCfg.user,
      pass: mailCfg.pass,
    },
  });
  cachedTransportKey = key;
  return cachedTransporter;
}

async function verifySmtpConnection() {
  const mailCfg = config.getMailConfig();
  if (!mailCfg.isConfigured) {
    console.warn('[BookNest Email] SMTP is NOT configured yet (missing SMTP_USER or SMTP_PASS in environment).');
    return { ok: false, configured: false };
  }
  try {
    const transporter = getTransporter(mailCfg);
    await transporter.verify();
    console.log(`[BookNest Email] SMTP ready (${mailCfg.host}:${mailCfg.port}, secure=${mailCfg.secure}, from=${mailCfg.from})`);
    return { ok: true, configured: true };
  } catch (err) {
    const msg = String(err && err.message ? err.message : 'SMTP verify error');
    console.error(`[BookNest Email] SMTP check failed (${mailCfg.host}:${mailCfg.port}): ${msg}`);
    return { ok: false, configured: true, error: msg };
  }
}

function wrapEmailLayout(title, bodyHtml) {
  return `<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<title>${escapeHtml(title)}</title>
</head>
<body style="margin:0;padding:16px;background-color:#F4F7FB;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#162A45;">
  <table role="presentation" cellpadding="0" cellspacing="0" width="100%" style="max-width:600px;margin:0 auto;background:#FFFFFF;border:1px solid #DCE4EF;border-radius:12px;overflow:hidden;">
    <tr>
      <td style="background:#162A45;color:#FFFFFF;padding:18px 24px;">
        <table role="presentation" cellpadding="0" cellspacing="0" width="100%">
          <tr>
            <td style="vertical-align:middle;">
              <div style="display:inline-block;background:#F59E0B;color:#0F1E33;font-weight:800;font-size:13px;padding:4px 8px;border-radius:5px;letter-spacing:0.04em;margin-bottom:6px;">BN</div>
              <div style="font-size:19px;font-weight:700;line-height:1.2;">BookNest Publications</div>
              <div style="font-size:12px;color:#CBD5E1;margin-top:3px;">${escapeHtml(title)}</div>
            </td>
          </tr>
        </table>
      </td>
    </tr>
    <tr>
      <td style="padding:24px;font-size:14px;line-height:1.6;color:#162A45;">
        ${bodyHtml}
      </td>
    </tr>
    <tr>
      <td style="background:#FAFBFD;border-top:1px solid #DCE4EF;padding:14px 24px;font-size:12px;color:#4E5F75;line-height:1.5;">
        <strong>BookNest Publications</strong> &bull; MG Road, Pune, Maharashtra 411001<br>
        Support: <a href="mailto:support@booknest.local" style="color:#1E4E8C;text-decoration:none;">support@booknest.local</a> &bull; Mon&ndash;Sat, 9:30 AM &ndash; 6:00 PM IST
      </td>
    </tr>
  </table>
</body>
</html>`;
}

async function sendMail({
  to,
  subject,
  html,
  text,
  emailType = 'general',
  eventKey = null,
  orderNumber = null,
  previewNote = null,
  storeRetryBody = true,
}) {
  if (!to || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(String(to).trim())) {
    return { ok: false, status: 'failed', error: 'Invalid recipient email.' };
  }

  // Duplicate prevention when eventKey is provided
  if (eventKey) {
    const existingSent = db.get("SELECT id FROM email_logs WHERE event_key = ? AND status = 'sent' LIMIT 1", [eventKey]);
    if (existingSent) {
      return { ok: true, status: 'sent', duplicate: true };
    }
  }

  const mailCfg = config.getMailConfig();
  let status = 'logged';
  let errorMsg = null;
  const now = h.nowSql();

  if (mailCfg.isConfigured) {
    try {
      const transporter = getTransporter(mailCfg);
      await transporter.sendMail({
        from: mailCfg.from,
        to: String(to).trim(),
        subject,
        html,
        text,
      });
      status = 'sent';
      console.log(`[BookNest Email] Sent (${emailType}) -> ${String(to).trim()}`);
    } catch (err) {
      status = 'failed';
      errorMsg = String(err && err.message ? err.message : 'SMTP delivery failed');
      console.error(`[BookNest Email] Failed (${emailType}) -> ${to}: ${errorMsg}`);
    }
  } else {
    status = 'not_configured';
    errorMsg = 'Gmail SMTP credentials (SMTP_USER / SMTP_PASS) are not configured in .env.';
    console.warn(`[BookNest Email] Skipped (${emailType}) -> ${to}: ${errorMsg}`);
  }

  const savedHtml = storeRetryBody && status !== 'sent' ? html : null;
  const savedText = storeRetryBody && status !== 'sent' ? text : null;

  try {
    if (eventKey) {
      const prevRow = db.get('SELECT id, retry_count FROM email_logs WHERE event_key = ? LIMIT 1', [eventKey]);
      if (prevRow) {
        db.run(
          `UPDATE email_logs SET status = ?, error_message = ?, last_attempt_at = ?, retry_count = retry_count + 1,
           html_body = COALESCE(?, html_body), text_body = COALESCE(?, text_body) WHERE id = ?`,
          [status, errorMsg, now, savedHtml, savedText, prevRow.id]
        );
      } else {
        db.run(
          `INSERT INTO email_logs (recipient_email, subject, email_type, event_key, order_number, html_body, text_body, status, retry_count, last_attempt_at, error_message, preview_note)
           VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?)`,
          [String(to).trim(), String(subject), String(emailType), eventKey, orderNumber || null, savedHtml, savedText, status, now, errorMsg, previewNote || null]
        );
      }
    } else {
      db.run(
        `INSERT INTO email_logs (recipient_email, subject, email_type, event_key, order_number, html_body, text_body, status, retry_count, last_attempt_at, error_message, preview_note)
         VALUES (?, ?, ?, NULL, ?, ?, ?, ?, 1, ?, ?, ?)`,
        [String(to).trim(), String(subject), String(emailType), orderNumber || null, savedHtml, savedText, status, now, errorMsg, previewNote || null]
      );
    }
  } catch (_) {}

  return { ok: status === 'sent', status, smtpConfigured: mailCfg.isConfigured, error: errorMsg };
}

async function retryFailedEmails(limit = 10) {
  const mailCfg = config.getMailConfig();
  if (!mailCfg.isConfigured) return { retried: 0, sent: 0 };

  const rows = db.all(
    `SELECT * FROM email_logs
     WHERE status IN ('failed', 'not_configured')
       AND html_body IS NOT NULL
       AND retry_count < 3
       AND email_type NOT IN ('password_reset', 'email_verification')
     ORDER BY id ASC LIMIT ?`,
    [limit]
  );

  let retried = 0;
  let sent = 0;
  for (const row of rows) {
    retried++;
    const now = h.nowSql();
    try {
      const transporter = getTransporter(mailCfg);
      await transporter.sendMail({
        from: mailCfg.from,
        to: row.recipient_email,
        subject: row.subject,
        html: row.html_body,
        text: row.text_body || undefined,
      });
      db.run(
        "UPDATE email_logs SET status = 'sent', error_message = NULL, retry_count = retry_count + 1, last_attempt_at = ?, html_body = NULL, text_body = NULL WHERE id = ?",
        [now, row.id]
      );
      sent++;
    } catch (err) {
      db.run(
        'UPDATE email_logs SET error_message = ?, retry_count = retry_count + 1, last_attempt_at = ? WHERE id = ?',
        [String(err && err.message ? err.message : 'Retry failed'), now, row.id]
      );
    }
  }
  return { retried, sent };
}

// Customer Email 1: Email Verification (never store raw verifyUrl token in retry body)
async function sendVerificationEmail(user, verifyUrl) {
  const subject = 'Verify Your Email Address - BookNest Publications';
  const html = wrapEmailLayout('Email Verification', `
    <p>Hello <strong>${escapeHtml(user.name)}</strong>,</p>
    <p>Welcome to BookNest Publications. Please verify your email address by clicking the button below (valid for 24 hours):</p>
    <p style="margin:20px 0;">
      <a href="${escapeHtml(verifyUrl)}" style="display:inline-block;background:#1E4E8C;color:#FFFFFF;text-decoration:none;font-weight:600;padding:11px 22px;border-radius:6px;">Verify Email Address</a>
    </p>
    <p style="font-size:12px;color:#4E5F75;">If the button does not work, copy and paste this link:<br><a href="${escapeHtml(verifyUrl)}">${escapeHtml(verifyUrl)}</a></p>
    <p style="font-size:12px;color:#64748B;">If you did not register an account on BookNest, please ignore this email.</p>
  `);
  const text = `Hello ${user.name},\n\nVerify your BookNest Publications email address (expires in 24 hours):\n${verifyUrl}\n`;
  return sendMail({
    to: user.email,
    subject,
    html,
    text,
    emailType: 'email_verification',
    storeRetryBody: false,
  });
}

// Customer Email 2: Password Reset Link (never log or store token link publicly)
async function sendPasswordResetEmail(user, resetUrl) {
  const subject = 'Password Reset Request - BookNest Publications';
  const html = wrapEmailLayout('Password Reset Request', `
    <p>Hello <strong>${escapeHtml(user.name)}</strong>,</p>
    <p>We received a request to reset your BookNest Publications password. Click below to create a new password (this link expires in <strong>30 minutes</strong>):</p>
    <p style="margin:20px 0;">
      <a href="${escapeHtml(resetUrl)}" style="display:inline-block;background:#1E4E8C;color:#FFFFFF;text-decoration:none;font-weight:600;padding:11px 22px;border-radius:6px;">Reset Password</a>
    </p>
    <p style="font-size:12px;color:#4E5F75;">Or paste this link into your browser:<br><a href="${escapeHtml(resetUrl)}">${escapeHtml(resetUrl)}</a></p>
    <p style="font-size:12px;color:#64748B;">If you did not request a password reset, ignore this message and your password will stay unchanged.</p>
  `);
  const text = `Hello ${user.name},\n\nReset your BookNest Publications password (expires in 30 minutes):\n${resetUrl}\n`;
  return sendMail({
    to: user.email,
    subject,
    html,
    text,
    emailType: 'password_reset',
    storeRetryBody: false,
  });
}

// Customer Email 3: Successful Order Placement & Confirmation
async function sendOrderConfirmationEmail(orderId, baseAppUrl = '') {
  const order = db.get(
    `SELECT o.*, u.name AS customer_name, u.email AS customer_email,
            p.payment_method, p.status AS payment_tx_status, p.transaction_id
     FROM orders o
     INNER JOIN users u ON u.id = o.user_id
     LEFT JOIN payments p ON p.order_id = o.id
     WHERE o.id = ? LIMIT 1`,
    [orderId]
  );
  if (!order || !order.customer_email) return { ok: false, skipped: true, reason: 'Order not found' };

  const isCod = order.payment_method === 'cod';
  const isPaid = order.payment_status === 'paid';

  // Never send confirmation while online payment is pending or failed
  if (!isPaid && !isCod) {
    return { ok: false, skipped: true, reason: 'Online payment pending or unverified' };
  }
  if (['failed', 'rejected', 'refunded'].includes(order.payment_status) || order.order_status === 'cancelled') {
    return { ok: false, skipped: true, reason: 'Order failed or cancelled' };
  }

  const items = db.all(
    `SELECT oi.*, b.title, a.pen_name AS author_name,
            os.id AS shipment_id, os.courier_service, os.consignment_number, os.tracking_url
     FROM order_items oi
     INNER JOIN books b ON b.id = oi.book_id
     INNER JOIN authors a ON a.id = b.author_id
     LEFT JOIN order_shipments os ON os.order_item_id = oi.id
     WHERE oi.order_id = ?`,
    [orderId]
  );
  if (!items.length) return { ok: false, skipped: true, reason: 'No order items' };

  const itemsSubtotal = Math.round(items.reduce((s, it) => s + Number(it.subtotal || 0), 0) * 100) / 100;
  const deliveryCharges = Math.max(0, Math.round((Number(order.total_amount || 0) - itemsSubtotal) * 100) / 100);
  const paymentMethodLabel = isCod ? 'Cash on Delivery' : 'Cashfree Online Payment';
  const paymentStatusLabel = isPaid ? 'Paid (Verified)' : 'Pending (Pay upon Delivery)';
  const orderStatusLabel = h.statusLabel(order.order_status || 'placed');

  const cleanBase = String(baseAppUrl || '').replace(/\/+$/, '');
  const ordersLink = cleanBase ? `${cleanBase}/customer/orders.php` : '/customer/orders.php';

  const hasPhysical = items.some((it) => it.format_type === 'physical');
  const addrParts = [
    order.shipping_house || '',
    order.shipping_street || '',
    !order.shipping_house && !order.shipping_street ? (order.shipping_address || '') : '',
  ].filter(Boolean);
  const fullStreet = addrParts.join(', ');
  const fullAddressHtml = hasPhysical
    ? `<strong>${escapeHtml(order.shipping_name || order.customer_name)}</strong> (${escapeHtml(order.shipping_phone || '-')})<br>${escapeHtml(fullStreet)}<br>${escapeHtml(order.shipping_city || '')}, ${escapeHtml(order.shipping_state || '')} - ${escapeHtml(order.shipping_pincode || '')}<br>${escapeHtml(order.shipping_country || 'India')}`
    : 'Digital eBook Delivery (Unlocked in your Purchased eBooks library)';

  const itemsHtml = items.map((it) => `
    <tr>
      <td style="padding:8px 6px;border-bottom:1px solid #EAEFF6;">
        <strong>${escapeHtml(it.title)}</strong><br>
        <span style="font-size:12px;color:#4E5F75;">${escapeHtml(h.formatBadgeLabel(it.format_type))} &bull; by ${escapeHtml(it.author_name)}</span>
      </td>
      <td style="padding:8px 6px;border-bottom:1px solid #EAEFF6;text-align:center;">${Number(it.quantity)}</td>
      <td style="padding:8px 6px;border-bottom:1px solid #EAEFF6;text-align:right;">${escapeHtml(h.formatPrice(it.unit_price))}</td>
      <td style="padding:8px 6px;border-bottom:1px solid #EAEFF6;text-align:right;font-weight:600;">${escapeHtml(h.formatPrice(it.subtotal))}</td>
    </tr>
  `).join('');

  const subject = `Order Confirmation #${order.order_number} - BookNest Publications`;
  const html = wrapEmailLayout(`Order Confirmation #${order.order_number}`, `
    <p>Hello <strong>${escapeHtml(order.customer_name)}</strong>,</p>
    <p>Thank you for your order with BookNest Publications! Your order has been placed successfully.</p>
    <div style="background:#F4F7FB;border:1px solid #DCE4EF;border-radius:8px;padding:12px 16px;margin:14px 0;font-size:13px;">
      <div><strong>Order ID:</strong> ${escapeHtml(order.order_number)}</div>
      <div><strong>Order Status:</strong> ${escapeHtml(orderStatusLabel)}</div>
      <div><strong>Payment Method:</strong> ${escapeHtml(paymentMethodLabel)}</div>
      <div><strong>Payment Status:</strong> ${escapeHtml(paymentStatusLabel)}</div>
    </div>
    <table cellpadding="0" cellspacing="0" width="100%" style="border-collapse:collapse;font-size:13px;margin:12px 0;">
      <thead>
        <tr style="background:#EAF1FA;text-align:left;">
          <th style="padding:8px 6px;">Book</th>
          <th style="padding:8px 6px;text-align:center;">Qty</th>
          <th style="padding:8px 6px;text-align:right;">Price</th>
          <th style="padding:8px 6px;text-align:right;">Subtotal</th>
        </tr>
      </thead>
      <tbody>${itemsHtml}</tbody>
      <tfoot>
        <tr>
          <td colspan="3" style="padding:6px;text-align:right;color:#4E5F75;">Items Subtotal</td>
          <td style="padding:6px;text-align:right;">${escapeHtml(h.formatPrice(itemsSubtotal))}</td>
        </tr>
        <tr>
          <td colspan="3" style="padding:6px;text-align:right;color:#4E5F75;">Delivery Charges</td>
          <td style="padding:6px;text-align:right;">${deliveryCharges > 0 ? escapeHtml(h.formatPrice(deliveryCharges)) : 'Free'}</td>
        </tr>
        <tr>
          <td colspan="3" style="padding:8px 6px;text-align:right;font-weight:700;font-size:14px;border-top:1px solid #DCE4EF;">Total Amount</td>
          <td style="padding:8px 6px;text-align:right;font-weight:700;font-size:14px;border-top:1px solid #DCE4EF;">${escapeHtml(h.formatPrice(order.total_amount))}</td>
        </tr>
      </tfoot>
    </table>
    <div style="margin:14px 0;font-size:13px;">
      <strong>Delivery Address:</strong><br>
      <div style="color:#4E5F75;margin-top:4px;">${fullAddressHtml}</div>
    </div>
    <p style="margin:18px 0;">
      <a href="${escapeHtml(ordersLink)}" style="display:inline-block;background:#1E4E8C;color:#FFFFFF;text-decoration:none;font-weight:600;padding:10px 18px;border-radius:6px;">View Order Details</a>
    </p>
  `);

  const text = `BookNest Publications - Order Confirmation\nCustomer: ${order.customer_name}\nOrder ID: ${order.order_number}\nOrder Status: ${orderStatusLabel}\nPayment Method: ${paymentMethodLabel}\nPayment Status: ${paymentStatusLabel}\nDelivery Charges: ${deliveryCharges > 0 ? h.formatPrice(deliveryCharges) : 'Free'}\nTotal Amount: ${h.formatPrice(order.total_amount)}\n`;

  const res = await sendMail({
    to: order.customer_email,
    subject,
    html,
    text,
    emailType: 'order_confirmation',
    eventKey: `cust_order_confirm_${orderId}`,
    orderNumber: order.order_number,
  });

  if (res.ok && !order.confirmation_email_sent_at) {
    db.run('UPDATE orders SET confirmation_email_sent_at = ? WHERE id = ?', [h.nowSql(), orderId]);
  }
  return res;
}

// Customer Email 4: Order Approved by Author
async function sendOrderApprovedEmail(orderItemId, baseAppUrl = '') {
  const row = db.get(
    `SELECT oi.id AS order_item_id, oi.format_type, oi.quantity, oi.subtotal,
            o.order_number, u.name AS customer_name, u.email AS customer_email,
            b.title AS book_title, a.pen_name AS author_name
     FROM order_items oi
     INNER JOIN orders o ON o.id = oi.order_id
     INNER JOIN users u ON u.id = o.user_id
     INNER JOIN books b ON b.id = oi.book_id
     INNER JOIN authors a ON a.id = b.author_id
     WHERE oi.id = ? LIMIT 1`,
    [orderItemId]
  );
  if (!row || !row.customer_email) return { ok: false, skipped: true };

  const cleanBase = String(baseAppUrl || '').replace(/\/+$/, '');
  const ctaLink = row.format_type === 'ebook'
    ? (cleanBase ? `${cleanBase}/customer/ebooks.php` : '/customer/ebooks.php')
    : (cleanBase ? `${cleanBase}/customer/orders.php` : '/customer/orders.php');

  const subject = `Order Approved by Author #${row.order_number} - BookNest Publications`;
  const html = wrapEmailLayout(`Order Approved #${row.order_number}`, `
    <p>Hello <strong>${escapeHtml(row.customer_name)}</strong>,</p>
    <p>Author <strong>${escapeHtml(row.author_name)}</strong> has approved your order <strong>#${escapeHtml(row.order_number)}</strong> for <strong>${escapeHtml(row.book_title)}</strong> (${escapeHtml(h.formatBadgeLabel(row.format_type))} &times; ${Number(row.quantity)}).</p>
    <p>${row.format_type === 'ebook' ? 'Your eBook PDF is now unlocked and ready to download.' : 'Your physical book is now being prepared for courier dispatch.'}</p>
    <p style="margin:18px 0;">
      <a href="${escapeHtml(ctaLink)}" style="display:inline-block;background:#1E4E8C;color:#FFFFFF;text-decoration:none;font-weight:600;padding:10px 18px;border-radius:6px;">${row.format_type === 'ebook' ? 'Download eBook' : 'View My Order'}</a>
    </p>
  `);
  const text = `Hello ${row.customer_name},\n\nAuthor ${row.author_name} approved Order #${row.order_number} for "${row.book_title}".\nView here: ${ctaLink}\n`;

  return sendMail({
    to: row.customer_email,
    subject,
    html,
    text,
    emailType: 'order_approved',
    eventKey: `cust_order_approved_${orderItemId}`,
    orderNumber: row.order_number,
  });
}

// Customer Email 5: Order Shipped with Courier Name & Tracking Link
async function sendOrderShippedEmail(shipmentId, baseAppUrl = '') {
  const sh = db.get(
    `SELECT s.*, o.order_number, u.name AS customer_name, u.email AS customer_email,
            b.title AS book_title, a.pen_name AS author_name
     FROM order_shipments s
     INNER JOIN orders o ON o.id = s.order_id
     INNER JOIN users u ON u.id = o.user_id
     INNER JOIN order_items oi ON oi.id = s.order_item_id
     INNER JOIN books b ON b.id = oi.book_id
     INNER JOIN authors a ON a.id = b.author_id
     WHERE s.id = ? LIMIT 1`,
    [shipmentId]
  );
  if (!sh || !sh.customer_email) return { ok: false, skipped: true };

  const cleanBase = String(baseAppUrl || '').replace(/\/+$/, '');
  const inAppTrack = cleanBase ? `${cleanBase}/customer/track_order.php?shipment_id=${Number(sh.id)}` : `/customer/track_order.php?shipment_id=${Number(sh.id)}`;
  const extTrack = h.resolveCourierTrackingUrl(sh.courier_service, sh.tracking_url, sh.consignment_number);
  const courier = sh.courier_service || 'Courier Partner';

  const subject = `Order Shipped via ${courier} #${sh.order_number} - BookNest Publications`;
  const html = wrapEmailLayout(`Order Shipped #${sh.order_number}`, `
    <p>Hello <strong>${escapeHtml(sh.customer_name)}</strong>,</p>
    <p>Great news! Your book <strong>${escapeHtml(sh.book_title)}</strong> (Order <strong>#${escapeHtml(sh.order_number)}</strong>) has been dispatched by ${escapeHtml(sh.author_name)}.</p>
    <div style="background:#F4F7FB;border:1px solid #DCE4EF;border-radius:8px;padding:12px 16px;margin:14px 0;font-size:13px;">
      <div><strong>Courier Partner:</strong> ${escapeHtml(courier)}</div>
      <div><strong>Tracking / AWB Number:</strong> <code>${escapeHtml(sh.consignment_number)}</code></div>
      <div><strong>Dispatch Date:</strong> ${escapeHtml(h.formatDate(sh.dispatch_date))}</div>
      ${extTrack ? `<div><strong>Courier Tracking Link:</strong> <a href="${escapeHtml(extTrack)}">${escapeHtml(extTrack)}</a></div>` : ''}
    </div>
    <p style="margin:18px 0;">
      <a href="${escapeHtml(inAppTrack)}" style="display:inline-block;background:#1E4E8C;color:#FFFFFF;text-decoration:none;font-weight:600;padding:10px 18px;border-radius:6px;">Track My Order</a>
    </p>
  `);
  const text = `Hello ${sh.customer_name},\n\nYour order #${sh.order_number} ("${sh.book_title}") was shipped via ${courier}.\nTracking Number: ${sh.consignment_number}\nTrack Order: ${inAppTrack}\n${extTrack ? `Courier Link: ${extTrack}\n` : ''}`;

  return sendMail({
    to: sh.customer_email,
    subject,
    html,
    text,
    emailType: 'order_shipped',
    eventKey: `cust_order_shipped_${shipmentId}_${sh.consignment_number}`,
    orderNumber: sh.order_number,
  });
}

// Customer Email 6: Order Delivered
async function sendOrderDeliveredEmail(shipmentId, baseAppUrl = '') {
  const sh = db.get(
    `SELECT s.*, o.order_number, u.name AS customer_name, u.email AS customer_email,
            b.title AS book_title, b.id AS book_id
     FROM order_shipments s
     INNER JOIN orders o ON o.id = s.order_id
     INNER JOIN users u ON u.id = o.user_id
     INNER JOIN order_items oi ON oi.id = s.order_item_id
     INNER JOIN books b ON b.id = oi.book_id
     WHERE s.id = ? LIMIT 1`,
    [shipmentId]
  );
  if (!sh || !sh.customer_email) return { ok: false, skipped: true };

  const cleanBase = String(baseAppUrl || '').replace(/\/+$/, '');
  const ordersLink = cleanBase ? `${cleanBase}/customer/orders.php` : '/customer/orders.php';

  const subject = `Order Delivered #${sh.order_number} - BookNest Publications`;
  const html = wrapEmailLayout(`Order Delivered #${sh.order_number}`, `
    <p>Hello <strong>${escapeHtml(sh.customer_name)}</strong>,</p>
    <p>Your physical book order <strong>#${escapeHtml(sh.order_number)}</strong> for <strong>${escapeHtml(sh.book_title)}</strong> (Tracking: <code>${escapeHtml(sh.consignment_number)}</code>) has been marked as <strong>Delivered</strong>.</p>
    <p>We hope you enjoy reading it! Feel free to leave a review on the book page.</p>
    <p style="margin:18px 0;">
      <a href="${escapeHtml(ordersLink)}" style="display:inline-block;background:#166534;color:#FFFFFF;text-decoration:none;font-weight:600;padding:10px 18px;border-radius:6px;">View Order Summary</a>
    </p>
  `);
  const text = `Hello ${sh.customer_name},\n\nYour Order #${sh.order_number} ("${sh.book_title}") has been delivered.\nView orders: ${ordersLink}\n`;

  return sendMail({
    to: sh.customer_email,
    subject,
    html,
    text,
    emailType: 'order_delivered',
    eventKey: `cust_order_delivered_${shipmentId}`,
    orderNumber: sh.order_number,
  });
}

// Author Email 1 & 2: New Order Received + Order Details & Customer Information
async function sendAuthorNewOrderEmails(orderId, paymentLabel = 'Confirmed Order', baseAppUrl = '') {
  const order = db.get(
    `SELECT o.*, u.name AS account_customer_name, u.email AS account_customer_email, p.payment_method
     FROM orders o
     INNER JOIN users u ON u.id = o.user_id
     LEFT JOIN payments p ON p.order_id = o.id
     WHERE o.id = ? LIMIT 1`,
    [orderId]
  );
  if (!order) return [];

  const isCod = order.payment_method === 'cod';
  if (order.payment_status !== 'paid' && !isCod) {
    return [];
  }

  const rows = db.all(
    `SELECT oi.*, b.title, a.id AS author_id, a.pen_name, au.email AS author_email, au.name AS author_user_name
     FROM order_items oi
     INNER JOIN books b ON b.id = oi.book_id
     INNER JOIN authors a ON a.id = b.author_id
     INNER JOIN users au ON au.id = a.user_id
     WHERE oi.order_id = ?`,
    [orderId]
  );

  const byAuthor = new Map();
  for (const r of rows) {
    if (!byAuthor.has(r.author_id)) byAuthor.set(r.author_id, []);
    byAuthor.get(r.author_id).push(r);
  }

  const cleanBase = String(baseAppUrl || '').replace(/\/+$/, '');
  const ordersUrl = cleanBase ? `${cleanBase}/author/orders.php` : '/author/orders.php';
  const shipUrl = cleanBase ? `${cleanBase}/author/shipping.php` : '/author/shipping.php';

  const results = [];
  for (const [authorId, items] of byAuthor.entries()) {
    const first = items[0];
    if (!first.author_email) continue;
    const hasPhysical = items.some((it) => it.format_type === 'physical');
    const authorTotal = items.reduce((s, it) => s + Number(it.subtotal || 0), 0);

    const itemsRowsHtml = items.map((it) => `
      <tr>
        <td style="padding:7px 6px;border-bottom:1px solid #EAEFF6;"><strong>${escapeHtml(it.title)}</strong> (${escapeHtml(h.formatBadgeLabel(it.format_type))})</td>
        <td style="padding:7px 6px;border-bottom:1px solid #EAEFF6;text-align:center;">${Number(it.quantity)}</td>
        <td style="padding:7px 6px;border-bottom:1px solid #EAEFF6;text-align:right;font-weight:600;">${escapeHtml(h.formatPrice(it.subtotal))}</td>
      </tr>
    `).join('');

    const addrParts = [order.shipping_house, order.shipping_street, !order.shipping_house && !order.shipping_street ? order.shipping_address : ''].filter(Boolean);
    const customerInfoHtml = `
      <div><strong>Customer Name:</strong> ${escapeHtml(order.shipping_name || order.account_customer_name)}</div>
      <div><strong>Customer Email:</strong> ${escapeHtml(order.account_customer_email)}</div>
      ${order.shipping_phone ? `<div><strong>Phone:</strong> ${escapeHtml(order.shipping_phone)}</div>` : ''}
      ${hasPhysical ? `<div><strong>Delivery Address:</strong> ${escapeHtml(addrParts.join(', '))}, ${escapeHtml(order.shipping_city || '')}, ${escapeHtml(order.shipping_state || '')} - ${escapeHtml(order.shipping_pincode || '')}, ${escapeHtml(order.shipping_country || 'India')}</div>` : ''}
    `;

    const subject = `New Order Received #${order.order_number} - BookNest Publications`;
    const html = wrapEmailLayout(`New Order Received #${order.order_number}`, `
      <p>Hello <strong>${escapeHtml(first.pen_name || first.author_user_name)}</strong>,</p>
      <p>You have received a new customer order on BookNest Publications (<strong>0% commission</strong>)!</p>
      <div style="background:#F4F7FB;border:1px solid #DCE4EF;border-radius:8px;padding:12px 16px;margin:12px 0;font-size:13px;">
        <div><strong>Order ID:</strong> ${escapeHtml(order.order_number)}</div>
        <div><strong>Payment Info:</strong> ${escapeHtml(paymentLabel)}</div>
        <div><strong>Your Sale Total:</strong> ${escapeHtml(h.formatPrice(authorTotal))}</div>
      </div>
      <table cellpadding="0" cellspacing="0" width="100%" style="border-collapse:collapse;font-size:13px;margin:12px 0;">
        <thead>
          <tr style="background:#EAF1FA;text-align:left;">
            <th style="padding:7px 6px;">Book</th>
            <th style="padding:7px 6px;text-align:center;">Qty</th>
            <th style="padding:7px 6px;text-align:right;">Subtotal</th>
          </tr>
        </thead>
        <tbody>${itemsRowsHtml}</tbody>
      </table>
      <div style="background:#FAFBFD;border:1px solid #DCE4EF;border-radius:8px;padding:12px 16px;margin:12px 0;font-size:13px;">
        <div style="font-weight:700;margin-bottom:4px;">Customer Information</div>
        ${customerInfoHtml}
      </div>
      <p style="margin:18px 0;">
        <a href="${escapeHtml(hasPhysical ? shipUrl : ordersUrl)}" style="display:inline-block;background:#1E4E8C;color:#FFFFFF;text-decoration:none;font-weight:600;padding:10px 18px;border-radius:6px;">${hasPhysical ? 'Open Shipping & Courier' : 'View Author Orders'}</a>
      </p>
    `);
    const text = `Hello ${first.pen_name},\n\nNew Order #${order.order_number} received (${paymentLabel}). Total: ${h.formatPrice(authorTotal)}.\nCustomer: ${order.shipping_name || order.account_customer_name} (${order.account_customer_email})\nManage: ${hasPhysical ? shipUrl : ordersUrl}\n`;

    results.push(await sendMail({
      to: first.author_email,
      subject,
      html,
      text,
      emailType: 'author_new_order',
      eventKey: `author_new_order_${orderId}_${authorId}`,
      orderNumber: order.order_number,
    }));
  }
  return results;
}

// Author Email 3: Subscription Activation
async function sendAuthorSubscriptionActivatedEmail(subscriptionId, baseAppUrl = '') {
  const sub = db.get(
    `SELECT s.*, sp.name AS plan_name, sp.price AS plan_price, sp.duration_days,
            a.pen_name, u.name AS user_name, u.email AS author_email
     FROM author_subscriptions s
     INNER JOIN subscription_plans sp ON sp.id = s.plan_id
     INNER JOIN authors a ON a.id = s.author_id
     INNER JOIN users u ON u.id = a.user_id
     WHERE s.id = ? LIMIT 1`,
    [subscriptionId]
  );
  if (!sub || !sub.author_email || sub.status !== 'active') return { ok: false, skipped: true };

  const cleanBase = String(baseAppUrl || '').replace(/\/+$/, '');
  const subUrl = cleanBase ? `${cleanBase}/author/subscription.php` : '/author/subscription.php';

  const subject = `Author Subscription Activated (${sub.plan_name}) - BookNest Publications`;
  const html = wrapEmailLayout('Author Subscription Activated', `
    <p>Hello <strong>${escapeHtml(sub.pen_name || sub.user_name)}</strong>,</p>
    <p>Your BookNest Author Subscription is now <strong>Active</strong>! You can publish books/eBooks and accept unlimited customer orders with <strong>0% sales commission</strong>.</p>
    <div style="background:#F4F7FB;border:1px solid #DCE4EF;border-radius:8px;padding:12px 16px;margin:14px 0;font-size:13px;">
      <div><strong>Plan:</strong> ${escapeHtml(sub.plan_name)}</div>
      <div><strong>Price:</strong> ${escapeHtml(h.formatPrice(sub.plan_price))} (${Number(sub.duration_days)} days)</div>
      <div><strong>Start Date:</strong> ${escapeHtml(h.formatDate(sub.start_date))}</div>
      <div><strong>Expiry Date:</strong> ${escapeHtml(h.formatDate(sub.expiry_date))}</div>
    </div>
    <p style="margin:18px 0;">
      <a href="${escapeHtml(subUrl)}" style="display:inline-block;background:#166534;color:#FFFFFF;text-decoration:none;font-weight:600;padding:10px 18px;border-radius:6px;">Open Author Subscription</a>
    </p>
  `);
  const text = `Hello ${sub.pen_name || sub.user_name},\n\nYour ${sub.plan_name} subscription is now active until ${h.formatDate(sub.expiry_date)}.\nView details: ${subUrl}\n`;

  return sendMail({
    to: sub.author_email,
    subject,
    html,
    text,
    emailType: 'author_sub_activated',
    eventKey: `author_sub_active_${subscriptionId}_${sub.expiry_date}`,
  });
}

// Author Email 4: Subscription Expiry Reminder (<= 7 days remaining or recently expired)
async function sendAuthorSubscriptionExpiryReminders(baseAppUrl = '') {
  h.syncExpiredSubscriptions();
  const rows = db.all(
    `SELECT s.*, sp.name AS plan_name, a.pen_name, u.name AS user_name, u.email AS author_email
     FROM author_subscriptions s
     INNER JOIN subscription_plans sp ON sp.id = s.plan_id
     INNER JOIN authors a ON a.id = s.author_id
     INNER JOIN users u ON u.id = a.user_id
     WHERE s.status = 'active'
       AND s.expiry_date IS NOT NULL
       AND s.expiry_date > datetime('now', 'localtime')
       AND s.expiry_date <= datetime('now', 'localtime', '+7 days')`
  );
  const cleanBase = String(baseAppUrl || '').replace(/\/+$/, '');
  const renewUrl = cleanBase ? `${cleanBase}/author/subscription.php#renewSection` : '/author/subscription.php#renewSection';

  const sentResults = [];
  for (const sub of rows) {
    if (!sub.author_email) continue;
    const remDays = h.getSubscriptionRemainingDays(sub.expiry_date);
    const subject = `Subscription Expiry Reminder (${remDays} ${remDays === 1 ? 'day' : 'days'} left) - BookNest Publications`;
    const html = wrapEmailLayout('Subscription Expiry Reminder', `
      <p>Hello <strong>${escapeHtml(sub.pen_name || sub.user_name)}</strong>,</p>
      <p>Your <strong>${escapeHtml(sub.plan_name)}</strong> subscription will expire in <strong>${remDays} ${remDays === 1 ? 'day' : 'days'}</strong> (on <strong>${escapeHtml(h.formatDate(sub.expiry_date))}</strong>).</p>
      <p>Renew before expiry to keep your books open for customer orders without interruption.</p>
      <p style="margin:18px 0;">
        <a href="${escapeHtml(renewUrl)}" style="display:inline-block;background:#B45309;color:#FFFFFF;text-decoration:none;font-weight:600;padding:10px 18px;border-radius:6px;">Renew Subscription Now</a>
      </p>
    `);
    const text = `Hello ${sub.pen_name || sub.user_name},\n\nReminder: Your ${sub.plan_name} expires in ${remDays} days (${h.formatDate(sub.expiry_date)}). Renew here: ${renewUrl}\n`;

    sentResults.push(await sendMail({
      to: sub.author_email,
      subject,
      html,
      text,
      emailType: 'author_sub_expiry_reminder',
      eventKey: `author_sub_exp7d_${sub.id}_${sub.expiry_date}`,
    }));
  }
  return sentResults;
}

module.exports = {
  sendMail,
  verifySmtpConnection,
  retryFailedEmails,
  sendVerificationEmail,
  sendPasswordResetEmail,
  sendOrderConfirmationEmail,
  sendOrderApprovedEmail,
  sendOrderShippedEmail,
  sendOrderDeliveredEmail,
  sendAuthorNewOrderEmails,
  sendAuthorSubscriptionActivatedEmail,
  sendAuthorSubscriptionExpiryReminders,
};
