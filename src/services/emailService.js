const { Resend } = require('resend');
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

async function sendMail({ to, subject, html, text, emailType = 'general', orderNumber = null, previewNote = null }) {
  const mailCfg = config.getMailConfig();
  let status = 'logged';
  let errorMsg = null;
  let messageId = null;

  if (mailCfg.isConfigured) {
    try {
      const resend = new Resend(mailCfg.apiKey);
      const { data, error } = await resend.emails.send({
        from: mailCfg.from,
        to: [String(to).trim()],
        subject: String(subject),
        html,
        text,
      });
      if (!error && data && data.id) {
        status = 'sent';
        messageId = String(data.id);
      } else {
        status = 'failed';
        errorMsg = (error && (error.message || error.name))
          ? String(error.message || error.name)
          : 'Resend API did not confirm delivery.';
        console.error('[BookNest Resend Error]', { emailType, to, error: errorMsg });
      }
    } catch (err) {
      status = 'failed';
      errorMsg = err && err.message ? String(err.message) : 'Unexpected Resend API error.';
      console.error('[BookNest Resend Exception]', { emailType, to, error: errorMsg });
    }
  }

  const finalNote = messageId
    ? `${previewNote ? `${previewNote} | ` : ''}Resend ID: ${messageId}`
    : (previewNote || null);

  try {
    db.run(
      'INSERT INTO email_logs (recipient_email, subject, email_type, order_number, status, error_message, preview_note) VALUES (?, ?, ?, ?, ?, ?, ?)',
      [String(to), String(subject), String(emailType), orderNumber || null, status, errorMsg, finalNote]
    );
  } catch (_) {}

  return {
    ok: status !== 'failed',
    delivered: status === 'sent',
    status,
    messageId,
    configured: mailCfg.isConfigured,
    smtpConfigured: mailCfg.isConfigured,
    error: errorMsg,
  };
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
  return sendMail({ to: user.email, subject, html, text, emailType: 'email_verification', previewNote: 'Verification link generated' });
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
  return sendMail({ to: user.email, subject, html, text, emailType: 'password_reset', previewNote: 'Password reset link generated' });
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

module.exports = {
  sendMail,
  sendVerificationEmail,
  sendRegistrationConfirmationEmail,
  sendPasswordResetEmail,
  sendPasswordResetConfirmationEmail,
  sendOrderConfirmationEmail,
};
