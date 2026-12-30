const { BrevoClient } = require('@getbrevo/brevo');
const config = require('../config');
const db = require('../db');
const h = require('../helpers');

function escapeHtml(str) {
  return String(str || '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;');
}

function wrapEmailLayout(title, bodyHtml) {
  return `<!DOCTYPE html>
<html lang="en">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1.0"></head>
<body style="margin:0;padding:24px;background:#F4F7FB;font-family:Inter,-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;color:#162A45;">
  <div style="max-width:600px;margin:0 auto;background:#FFFFFF;border:1px solid #DCE4EF;border-radius:12px;overflow:hidden;">
    <div style="background:#162A45;color:#FFFFFF;padding:18px 24px;">
      <div style="font-size:18px;font-weight:700;">BookNest Publications</div>
      <div style="font-size:12px;color:#CBD5E1;margin-top:2px;">${escapeHtml(title)}</div>
    </div>
    <div style="padding:24px;line-height:1.6;font-size:14px;">
      ${bodyHtml}
    </div>
    <div style="background:#FAFBFD;border-top:1px solid #DCE4EF;padding:14px 24px;font-size:12px;color:#64748B;">
      BookNest Publications &bull; Support: support@booknest.local &bull; 24 Hours Support (24/7)
    </div>
  </div>
</body>
</html>`;
}

function extractBrevoError(err) {
  if (!err) return 'Unexpected Brevo API error.';
  if (err.body && typeof err.body === 'object') {
    if (err.body.message) return String(err.body.message);
    if (err.body.code) return String(err.body.code);
  }
  return err.message ? String(err.message) : 'Unexpected Brevo API error.';
}

async function sendMail({ to, toName = '', subject, html, text, emailType = 'general', orderNumber = null, previewNote = null }) {
  const mailCfg = config.getMailConfig();
  const cleanTo = String(to || '').trim();
  let status = 'logged';
  let errorMsg = null;
  let messageId = null;

  if (!cleanTo) {
    return {
      ok: false,
      delivered: false,
      status: 'failed',
      messageId: null,
      configured: mailCfg.isConfigured,
      error: 'Recipient email address is required.',
    };
  }

  if (mailCfg.isConfigured) {
    try {
      const brevo = new BrevoClient({ apiKey: mailCfg.apiKey });
      const payload = {
        sender: { email: mailCfg.fromEmail, name: mailCfg.fromName },
        to: [toName ? { email: cleanTo, name: String(toName).trim() } : { email: cleanTo }],
        subject: String(subject),
        htmlContent: html,
        textContent: text,
      };
      const result = await brevo.transactionalEmails.sendTransacEmail(payload);
      const returnedId = result && result.messageId ? String(result.messageId).trim() : '';
      if (returnedId) {
        status = 'sent';
        messageId = returnedId;
      } else {
        status = 'failed';
        errorMsg = 'Brevo API did not return a confirmed messageId.';
        console.error('[BookNest Brevo Error]', { emailType, to: cleanTo, error: errorMsg });
      }
    } catch (err) {
      status = 'failed';
      errorMsg = extractBrevoError(err);
      console.error('[BookNest Brevo Error]', { emailType, to: cleanTo, statusCode: err && err.statusCode, error: errorMsg });
    }
  }

  const finalNote = messageId
    ? `${previewNote ? `${previewNote} | ` : ''}Brevo ID: ${messageId}`
    : (previewNote || null);

  try {
    db.run(
      'INSERT INTO email_logs (recipient_email, subject, email_type, order_number, status, error_message, preview_note) VALUES (?, ?, ?, ?, ?, ?, ?)',
      [cleanTo, String(subject), String(emailType), orderNumber || null, status, errorMsg, finalNote]
    );
  } catch (_) {}

  return {
    ok: status !== 'failed',
    delivered: status === 'sent',
    status,
    messageId,
    configured: mailCfg.isConfigured,
    error: errorMsg,
  };
}

function resolveAdminRecipients() {
  const seen = new Map();
  const dbAdmins = db.all(
    "SELECT name, email FROM users WHERE role = 'admin' AND status = 'active' AND LOWER(email) NOT LIKE '%@booknest.local' ORDER BY id ASC"
  );
  for (const adm of dbAdmins) {
    const email = String(adm.email || '').trim();
    if (email && /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
      seen.set(email.toLowerCase(), { email, name: String(adm.name || 'BookNest Admin').trim() });
    }
  }
  for (const envEmail of config.getAdminNotificationEmails()) {
    const key = envEmail.toLowerCase();
    if (!seen.has(key)) {
      seen.set(key, { email: envEmail, name: 'BookNest Admin' });
    }
  }
  return Array.from(seen.values());
}

async function sendVerificationEmail(user, verifyUrl) {
  const subject = 'Verify Your Email Address - BookNest Publications';
  const html = wrapEmailLayout('Email Verification', `
    <p>Hello <strong>${escapeHtml(user.name)}</strong>,</p>
    <p>Thank you for registering with BookNest Publications. Please verify your email address by clicking the button below (valid for 24 hours):</p>
    <p style="margin:20px 0;">
      <a href="${escapeHtml(verifyUrl)}" style="display:inline-block;background:#1E4E8C;color:#FFFFFF;text-decoration:none;font-weight:600;padding:10px 20px;border-radius:6px;">Verify Email Address</a>
    </p>
    <p style="font-size:12px;color:#4E5F75;">Or copy this link into your browser:<br><a href="${escapeHtml(verifyUrl)}">${escapeHtml(verifyUrl)}</a></p>
    <p style="font-size:12px;color:#64748B;">If you did not create this account, you can safely ignore this email.</p>
  `);
  const text = `Hello ${user.name},\n\nVerify your BookNest Publications email address using this link (expires in 24 hours):\n${verifyUrl}\n`;
  return sendMail({ to: user.email, toName: user.name, subject, html, text, emailType: 'email_verification', previewNote: 'Verification link generated' });
}

async function sendRegistrationConfirmationEmail(user, { role = 'customer', actionUrl = '' } = {}) {
  const isAuthor = role === 'author';
  const subject = isAuthor
    ? 'Author Registration Confirmed - BookNest Publications'
    : 'Welcome to BookNest Publications - Registration Confirmed';
  const ctaLabel = isAuthor ? 'Open Author Dashboard' : 'Start Browsing Books';
  const bodyNote = isAuthor
    ? 'Your BookNest author account is ready! Complete your author profile, publish your first book or eBook for free, and make your first customer sale with 0% sales commission.'
    : 'Your email address is verified and your BookNest Publications reader account is active. You can now purchase eBooks, printed paperbacks, and track orders anytime.';
  const btnHtml = actionUrl
    ? `<p style="margin:20px 0;"><a href="${escapeHtml(actionUrl)}" style="display:inline-block;background:#1E4E8C;color:#FFFFFF;text-decoration:none;font-weight:600;padding:10px 20px;border-radius:6px;">${escapeHtml(ctaLabel)}</a></p>`
    : '';
  const html = wrapEmailLayout('Registration Confirmed', `
    <p>Hello <strong>${escapeHtml(user.name)}</strong>,</p>
    <p>${escapeHtml(bodyNote)}</p>
    ${btnHtml}
    <p style="font-size:12px;color:#64748B;">Thank you for joining BookNest Publications.</p>
  `);
  const text = `Hello ${user.name},\n\n${bodyNote}${actionUrl ? `\n${ctaLabel}: ${actionUrl}\n` : '\n'}`;
  return sendMail({
    to: user.email,
    toName: user.name,
    subject,
    html,
    text,
    emailType: 'registration_confirmation',
    previewNote: `Registration confirmed (${role})`,
  });
}

async function sendPasswordResetEmail(user, resetUrl) {
  const subject = 'Reset Your Password - BookNest Publications';
  const html = wrapEmailLayout('Password Reset Request', `
    <p>Hello <strong>${escapeHtml(user.name)}</strong>,</p>
    <p>We received a request to reset the password for your BookNest Publications account. Click below to set a new password (this link expires in <strong>30 minutes</strong>):</p>
    <p style="margin:20px 0;">
      <a href="${escapeHtml(resetUrl)}" style="display:inline-block;background:#1E4E8C;color:#FFFFFF;text-decoration:none;font-weight:600;padding:10px 20px;border-radius:6px;">Reset Password</a>
    </p>
    <p style="font-size:12px;color:#4E5F75;">Or paste this link into your browser:<br><a href="${escapeHtml(resetUrl)}">${escapeHtml(resetUrl)}</a></p>
    <p style="font-size:12px;color:#64748B;">If you did not request a password reset, please ignore this message. Your existing password remains unchanged.</p>
  `);
  const text = `Hello ${user.name},\n\nReset your BookNest Publications password using this link (expires in 30 minutes):\n${resetUrl}\n`;
  return sendMail({ to: user.email, toName: user.name, subject, html, text, emailType: 'password_reset', previewNote: 'Password reset link generated' });
}

async function sendPasswordResetConfirmationEmail(user, loginUrl = '') {
  const subject = 'Your BookNest Password Was Updated';
  const btnHtml = loginUrl
    ? `<p style="margin:20px 0;"><a href="${escapeHtml(loginUrl)}" style="display:inline-block;background:#1E4E8C;color:#FFFFFF;text-decoration:none;font-weight:600;padding:10px 20px;border-radius:6px;">Login to BookNest</a></p>`
    : '';
  const html = wrapEmailLayout('Password Updated', `
    <p>Hello <strong>${escapeHtml(user.name || user.email)}</strong>,</p>
    <p>Your BookNest Publications account password was successfully changed.</p>
    ${btnHtml}
    <p style="font-size:12px;color:#64748B;">If you did not make this change, contact support@booknest.local immediately.</p>
  `);
  const text = `Hello ${user.name || user.email},\n\nYour BookNest Publications account password was successfully changed.${loginUrl ? `\nLogin: ${loginUrl}\n` : '\n'}`;
  return sendMail({
    to: user.email,
    toName: user.name,
    subject,
    html,
    text,
    emailType: 'password_reset_confirmation',
    previewNote: 'Password changed confirmation',
  });
}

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
  if (order.confirmation_email_sent_at) return { ok: true, skipped: true, reason: 'Already sent' };

  const isCod = order.payment_method === 'cod';
  const isPaid = order.payment_status === 'paid';

  // Never send order/payment confirmation while online payment is pending or failed
  if (!isPaid && !isCod) {
    return { ok: false, skipped: true, reason: 'Payment not confirmed yet' };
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

  const paymentLabel = isPaid
    ? 'Paid (Verified)'
    : 'Cash on Delivery (Pay upon delivery)';
  const cleanBase = String(baseAppUrl || '').replace(/\/+$/, '');
  const ordersLink = cleanBase ? `${cleanBase}/customer/orders.php` : '/customer/orders.php';

  const hasPhysical = items.some((it) => it.format_type === 'physical');
  const addrParts = [
    order.shipping_house || '',
    order.shipping_street || '',
    !order.shipping_house && !order.shipping_street ? (order.shipping_address || '') : '',
  ].filter(Boolean);
  const fullStreet = addrParts.join(', ');
  const fullAddress = hasPhysical
    ? `${order.shipping_name || order.customer_name} (${order.shipping_phone || '-'})<br>${escapeHtml(fullStreet)}<br>${escapeHtml(order.shipping_city || '')}, ${escapeHtml(order.shipping_state || '')} - ${escapeHtml(order.shipping_pincode || '')}<br>${escapeHtml(order.shipping_country || 'India')}`
    : 'Digital Delivery (Unlocked in your Purchased eBooks library)';

  const itemsHtml = items.map((it) => {
    const trackUrl = it.shipment_id && cleanBase
      ? `${cleanBase}/customer/track_order.php?shipment_id=${Number(it.shipment_id)}`
      : (it.consignment_number ? h.resolveCourierTrackingUrl(it.courier_service, it.tracking_url, it.consignment_number) : '');
    const trackLine = it.consignment_number
      ? `<div style="font-size:12px;color:#1E4E8C;margin-top:2px;">Courier: ${escapeHtml(it.courier_service || 'Courier')} &bull; Tracking: <code>${escapeHtml(it.consignment_number)}</code>${trackUrl ? ` &bull; <a href="${escapeHtml(trackUrl)}">Track Order</a>` : ''}</div>`
      : '';
    return `<tr>
      <td style="padding:8px 6px;border-bottom:1px solid #EAEFF6;">
        <strong>${escapeHtml(it.title)}</strong><br>
        <span style="font-size:12px;color:#4E5F75;">${escapeHtml(h.formatBadgeLabel(it.format_type))} &bull; by ${escapeHtml(it.author_name)}</span>
        ${trackLine}
      </td>
      <td style="padding:8px 6px;border-bottom:1px solid #EAEFF6;text-align:center;">${Number(it.quantity)}</td>
      <td style="padding:8px 6px;border-bottom:1px solid #EAEFF6;text-align:right;font-weight:600;">${escapeHtml(h.formatPrice(it.subtotal))}</td>
    </tr>`;
  }).join('');

  const subject = isPaid
    ? `Order Confirmed #${order.order_number} - BookNest Publications`
    : `COD Order Confirmed #${order.order_number} - BookNest Publications`;

  const html = wrapEmailLayout(`Order Confirmation #${order.order_number}`, `
    <p>Hello <strong>${escapeHtml(order.customer_name)}</strong>,</p>
    <p>Thank you for ordering from BookNest Publications! Here are your confirmed order details:</p>
    <div style="background:#F4F7FB;border:1px solid #DCE4EF;border-radius:8px;padding:12px 16px;margin:14px 0;font-size:13px;">
      <div><strong>Order ID:</strong> ${escapeHtml(order.order_number)}</div>
      <div><strong>Payment Status:</strong> ${escapeHtml(paymentLabel)}</div>
      <div><strong>Total Amount:</strong> ${escapeHtml(h.formatPrice(order.total_amount))}</div>
    </div>
    <table style="width:100%;border-collapse:collapse;font-size:13px;margin:12px 0;">
      <thead>
        <tr style="background:#EAF1FA;text-align:left;">
          <th style="padding:8px 6px;">Book</th>
          <th style="padding:8px 6px;text-align:center;">Qty</th>
          <th style="padding:8px 6px;text-align:right;">Subtotal</th>
        </tr>
      </thead>
      <tbody>${itemsHtml}</tbody>
    </table>
    <div style="margin:14px 0;font-size:13px;">
      <strong>Delivery Information:</strong><br>
      <div style="color:#4E5F75;margin-top:4px;">${fullAddress}</div>
    </div>
    <p style="margin:18px 0;">
      <a href="${escapeHtml(ordersLink)}" style="display:inline-block;background:#1E4E8C;color:#FFFFFF;text-decoration:none;font-weight:600;padding:10px 18px;border-radius:6px;">View Order &amp; Tracking</a>
    </p>
  `);

  const text = `BookNest Publications - Order Confirmation\nOrder ID: ${order.order_number}\nPayment Status: ${paymentLabel}\nTotal: ${h.formatPrice(order.total_amount)}\nBooks:\n${items.map((it) => `- ${it.title} (${h.formatBadgeLabel(it.format_type)}) x${it.quantity} = ${h.formatPrice(it.subtotal)}`).join('\n')}\nView Orders: ${ordersLink}\n`;

  const res = await sendMail({
    to: order.customer_email,
    toName: order.customer_name,
    subject,
    html,
    text,
    emailType: 'order_confirmation',
    orderNumber: order.order_number,
    previewNote: `Sent for ${paymentLabel}`,
  });

  if (res.delivered) {
    db.run('UPDATE orders SET confirmation_email_sent_at = ? WHERE id = ?', [h.nowSql(), orderId]);
  }
  return res;
}

async function sendAdminNotificationEmail({
  subject,
  title,
  summary,
  details = [],
  actionUrl = '',
  actionLabel = 'Open Admin Dashboard',
  emailType = 'admin_notification',
  orderNumber = null,
  dedupeKey = '',
}) {
  const recipients = resolveAdminRecipients();
  if (!recipients.length) {
    return { ok: false, delivered: false, skipped: true, reason: 'No active admin email recipients configured', results: [] };
  }

  const detailHtml = Array.isArray(details) && details.length
    ? `<div style="background:#F4F7FB;border:1px solid #DCE4EF;border-radius:8px;padding:12px 16px;margin:14px 0;font-size:13px;">${details.map(([k, v]) => `<div><strong>${escapeHtml(k)}:</strong> ${escapeHtml(v)}</div>`).join('')}</div>`
    : '';
  const btnHtml = actionUrl
    ? `<p style="margin:18px 0;"><a href="${escapeHtml(actionUrl)}" style="display:inline-block;background:#1E4E8C;color:#FFFFFF;text-decoration:none;font-weight:600;padding:10px 18px;border-radius:6px;">${escapeHtml(actionLabel)}</a></p>`
    : '';
  const html = wrapEmailLayout(title || 'Admin Notification', `
    <p>Hello BookNest Administrator,</p>
    <p>${escapeHtml(summary)}</p>
    ${detailHtml}
    ${btnHtml}
  `);
  const textDetails = Array.isArray(details) && details.length
    ? `\n${details.map(([k, v]) => `${k}: ${v}`).join('\n')}\n`
    : '';
  const text = `BookNest Admin Notification - ${title || subject}\n\n${summary}\n${textDetails}${actionUrl ? `\n${actionLabel}: ${actionUrl}\n` : ''}`;

  const notePrefix = dedupeKey ? `[${dedupeKey}]` : 'Admin alert';
  const results = [];
  for (const rec of recipients) {
    if (dedupeKey) {
      const alreadySent = db.get(
        "SELECT id FROM email_logs WHERE LOWER(recipient_email) = LOWER(?) AND email_type = ? AND status = 'sent' AND preview_note LIKE ? LIMIT 1",
        [rec.email, String(emailType), `${notePrefix}%`]
      );
      if (alreadySent) {
        results.push({ email: rec.email, ok: true, delivered: false, skipped: true, reason: 'Already sent' });
        continue;
      }
    }
    const r = await sendMail({
      to: rec.email,
      toName: rec.name,
      subject,
      html,
      text,
      emailType,
      orderNumber,
      previewNote: notePrefix,
    });
    results.push({ email: rec.email, ...r });
  }

  const anyDelivered = results.some((r) => r.delivered);
  return { ok: results.some((r) => r.ok), delivered: anyDelivered, results };
}

async function sendOrderAdminNotification(orderId, baseAppUrl = '') {
  const order = db.get(
    `SELECT o.*, u.name AS customer_name, u.email AS customer_email, p.payment_method
     FROM orders o
     INNER JOIN users u ON u.id = o.user_id
     LEFT JOIN payments p ON p.order_id = o.id
     WHERE o.id = ? LIMIT 1`,
    [orderId]
  );
  if (!order) return { ok: false, skipped: true, reason: 'Order not found' };

  const isCod = order.payment_method === 'cod';
  const isPaid = order.payment_status === 'paid';
  if (!isPaid && !isCod) return { ok: false, skipped: true, reason: 'Order payment not confirmed' };

  const cleanBase = String(baseAppUrl || '').replace(/\/+$/, '');
  const adminOrdersUrl = cleanBase ? `${cleanBase}/admin/orders.php` : '/admin/orders.php';
  const paymentMode = isPaid ? 'Paid via Cashfree' : 'Cash on Delivery (COD)';

  return sendAdminNotificationEmail({
    subject: `Admin Alert: New Order #${order.order_number} (${h.formatPrice(order.total_amount)})`,
    title: `New Customer Order #${order.order_number}`,
    summary: `A new ${paymentMode} order was placed on BookNest Publications.`,
    details: [
      ['Order Number', order.order_number],
      ['Customer', `${order.customer_name} (${order.customer_email})`],
      ['Payment Method', paymentMode],
      ['Total Amount', h.formatPrice(order.total_amount)],
    ],
    actionUrl: adminOrdersUrl,
    actionLabel: 'View Order in Admin Panel',
    emailType: 'admin_order_alert',
    orderNumber: order.order_number,
    dedupeKey: `admin_order:${order.order_number}`,
  });
}

module.exports = {
  sendMail,
  sendVerificationEmail,
  sendRegistrationConfirmationEmail,
  sendPasswordResetEmail,
  sendPasswordResetConfirmationEmail,
  sendOrderConfirmationEmail,
  sendAdminNotificationEmail,
  sendOrderAdminNotification,
};
