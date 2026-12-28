const crypto = require('crypto');
const express = require('express');
const bcrypt = require('bcryptjs');
const config = require('../config');
const db = require('../db');
const h = require('../helpers');
const mw = require('../middleware');
const cashfree = require('../services/cashfreeSandbox');
const emailService = require('../services/emailService');

const router = express.Router();
router.use(mw.requireRole('customer'));

function renderDash(req, res, view, data) {
  res.render(view, {
    ...data,
    user: req.currentUser,
    menus: mw.getSidebarMenus('customer', req.currentUser.id),
  });
}

router.get(['/dashboard.php', '/dashboard', '/'], (req, res) => {
  const uid = req.currentUser.id;
  const totalOrders = Number(db.scalar('SELECT COUNT(*) FROM orders WHERE user_id = ?', [uid]) || 0);
  const totalSpent = Number(db.scalar("SELECT COALESCE(SUM(total_amount), 0) FROM orders WHERE user_id = ? AND payment_status IN ('paid', 'proof_submitted')", [uid]) || 0);
  const ebooksCount = Number(db.scalar(
    `SELECT COUNT(DISTINCT oi.book_id) FROM order_items oi
     INNER JOIN orders o ON o.id = oi.order_id LEFT JOIN payments p ON p.order_id = o.id
     WHERE o.user_id = ? AND oi.format_type = 'ebook' AND oi.ebook_access = 'unlocked'
       AND COALESCE(p.verification_status, 'verified') != 'rejected'`,
    [uid]
  ) || 0);
  const cartCount = h.getCartCount(uid);
  const unreadNotifs = h.getUnreadNotificationsCount(uid);
  const recentOrders = db.all(
    `SELECT o.*, p.transaction_id FROM orders o LEFT JOIN payments p ON p.order_id = o.id
     WHERE o.user_id = ? ORDER BY o.created_at DESC LIMIT 5`,
    [uid]
  );
  renderDash(req, res, 'customer/dashboard', {
    pageTitle: `Customer Dashboard - ${config.APP_NAME}`,
    activeMenu: 'dashboard',
    totalOrders,
    totalSpent,
    ebooksCount,
    cartCount,
    unreadNotifs,
    recentOrders,
  });
});

router.get(['/cart.php', '/cart'], (req, res) => {
  const cartSummary = h.fetchCartViewItems(req, req.currentUser);
  renderDash(req, res, 'public/cart', {
    pageTitle: `My Cart - ${config.APP_NAME}`,
    activeMenu: 'cart',
    isCustomerPanel: true,
    ...cartSummary,
  });
});

function fetchCheckoutItems(userId) {
  return db.all(
    `SELECT c.id AS cart_id, c.book_id, c.format_type, c.quantity,
            b.title, b.author_id, b.status AS book_status,
            a.pen_name AS author_name, a.upi_id AS author_upi_id, a.upi_qr_image AS author_upi_qr, a.bank_details AS author_bank_details,
            bf.is_available, bp.price AS unit_price, COALESCE(inv.stock_quantity, 0) AS stock_quantity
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

router.all(['/checkout.php', '/checkout'], async (req, res) => {
  const user = req.currentUser;
  const items = fetchCheckoutItems(user.id);
  if (!items.length) {
    mw.setFlash(req, 'warning', 'Your cart is empty.');
    return res.redirect('/customer/cart.php');
  }

  let hasPhysical = false;
  let hasEbook = false;
  let subtotalAmount = 0;
  const authorMap = new Map();

  for (const item of items) {
    if (item.format_type === 'physical') hasPhysical = true;
    else hasEbook = true;
    const lineAmt = Number(item.unit_price || 0) * Number(item.quantity);
    subtotalAmount += lineAmt;
    if (!authorMap.has(item.author_id)) {
      authorMap.set(item.author_id, { author_name: item.author_name, amount: 0 });
    }
    authorMap.get(item.author_id).amount += lineAmt;
  }

  subtotalAmount = Math.round(subtotalAmount * 100) / 100;
  const cfCfg = config.getCashfreeConfig();
  const deliveryCharge = hasPhysical && cfCfg.deliveryCharge > 0 ? cfCfg.deliveryCharge : 0;
  const totalAmount = Math.round((subtotalAmount + deliveryCharge) * 100) / 100;

  const authorPayees = Array.from(authorMap.values());
  const errors = [];
  for (const item of items) {
    if (!h.getAuthorSellingState(item.author_id).canAcceptNewOrders) {
      errors.push(`New orders for "${item.title}" are temporarily disabled until the author activates a subscription.`);
    }
  }
  const existingAddrParts = String(user.address || '').split(',');
  const shipping = {
    shipping_name: user.name || '',
    shipping_phone: user.phone || '',
    shipping_house: existingAddrParts[0] ? existingAddrParts[0].trim() : '',
    shipping_street: existingAddrParts.slice(1).join(',').trim(),
    shipping_city: user.city || '',
    shipping_state: user.state || '',
    shipping_pincode: user.pincode || '',
    shipping_country: 'India',
  };

  const cfEsCached = cashfree.getCachedEasySplitStatus();
  const cfInactiveVendors = [];
  for (const [aid, info] of authorMap.entries()) {
    const vRow = cashfree.ensureVendorRow(aid);
    if ((vRow.onboarding_status || 'PENDING') !== 'ACTIVE') {
      cfInactiveVendors.push({ author_name: info.author_name, cashfree_vendor_id: vRow.cashfree_vendor_id, onboarding_status: vRow.onboarding_status });
    }
  }
  let selectedMethod = (cfCfg.isSandboxConfigured || !hasPhysical || hasEbook) ? 'cashfree_sandbox' : 'cod';

  if (req.method === 'POST') {
    if (!mw.verifyCsrf(req, res)) return;
    for (const k of Object.keys(shipping)) shipping[k] = String(req.body[k] || '').trim();
    if (!shipping.shipping_country) shipping.shipping_country = 'India';
    const combinedAddress = [shipping.shipping_house, shipping.shipping_street].filter(Boolean).join(', ');
    shipping.shipping_address = combinedAddress;

    selectedMethod = String(req.body.payment_method || 'cashfree_sandbox').trim();
    const isCf = selectedMethod === 'cashfree_sandbox';
    const isCod = selectedMethod === 'cod';

    if (!isCf && !isCod) errors.push('Please select Cashfree Payment Gateway or Cash on Delivery.');
    if (!shipping.shipping_name) errors.push('Full Name is required.');
    if (!h.validateMobilePhone(shipping.shipping_phone)) errors.push('Please enter a valid 10-digit mobile number.');
    if (hasPhysical) {
      if (!shipping.shipping_house) errors.push('House / Flat Number is required for physical delivery.');
      if (!shipping.shipping_street) errors.push('Street / Area is required for physical delivery.');
      if (!shipping.shipping_city) errors.push('City is required for physical delivery.');
      if (!shipping.shipping_state) errors.push('State is required for physical delivery.');
      if (!h.validateIndianPincode(shipping.shipping_pincode)) errors.push('Please enter a valid 6-digit PIN code (e.g., 411045).');
      if (!shipping.shipping_country) errors.push('Country is required for physical delivery.');
    }

    if (isCf && !errors.length) {
      try {
        const cfRes = await cashfree.createSplitOrder(user, shipping, mw.getBaseAppUrl(req));
        return res.redirect(`/customer/cashfree_pay.php?order_id=${encodeURIComponent(cfRes.merchant_order_id)}`);
      } catch (err) {
        errors.push(err.message);
      }
    } else if (isCod) {
      if (!hasPhysical || hasEbook) {
        errors.push('Cash on Delivery is available only for Physical Book-only orders.');
      }
      if (!errors.length) {
        try {
          const orderResult = db.transaction(() => {
            const freshItems = fetchCheckoutItems(user.id);
            if (!freshItems.length) throw new Error('Your cart is empty.');
            let serverItemsTotal = 0;
            let primaryAuthorId = null;
            for (const it of freshItems) {
              if (!primaryAuthorId) primaryAuthorId = it.author_id;
              if (!h.getAuthorSellingState(it.author_id).canAcceptNewOrders) {
                throw new Error(`New orders for "${it.title}" are temporarily disabled until the author activates a subscription.`);
              }
              if (it.book_status !== 'approved' || Number(it.is_available) !== 1) throw new Error(`"${it.title}" is no longer available.`);
              if (it.format_type !== 'physical') throw new Error('Cash on Delivery is valid for Physical Book-only orders.');
              const stock = Number(db.scalar('SELECT stock_quantity FROM inventory WHERE book_id = ?', [it.book_id]) || 0);
              if (stock < Number(it.quantity)) throw new Error(`Insufficient stock for "${it.title}". Available: ${stock}`);
              serverItemsTotal += Number(it.unit_price) * Number(it.quantity);
            }
            const codDelivery = cfCfg.deliveryCharge > 0 ? cfCfg.deliveryCharge : 0;
            const serverTotal = Math.round((serverItemsTotal + codDelivery) * 100) / 100;

            const d = new Date();
            const ymd = `${d.getFullYear()}${String(d.getMonth() + 1).padStart(2, '0')}${String(d.getDate()).padStart(2, '0')}`;
            const ordNum = `BN-${ymd}-${crypto.randomBytes(2).toString('hex').toUpperCase()}${Math.floor(10 + Math.random() * 89)}`;

            const ordIns = db.run(
              `INSERT INTO orders (order_number, user_id, total_amount, payment_status, order_status, shipping_name, shipping_phone, shipping_house, shipping_street, shipping_address, shipping_city, shipping_state, shipping_pincode, shipping_country)
               VALUES (?, ?, ?, 'pending', 'placed', ?, ?, ?, ?, ?, ?, ?, ?, ?)`,
              [ordNum, user.id, serverTotal, shipping.shipping_name, shipping.shipping_phone, shipping.shipping_house, shipping.shipping_street, combinedAddress, shipping.shipping_city, shipping.shipping_state, shipping.shipping_pincode, shipping.shipping_country]
            );
            const orderId = ordIns.lastInsertRowid;

            for (const it of freshItems) {
              const sub = Math.round(Number(it.unit_price) * Number(it.quantity) * 100) / 100;
              db.run(
                "INSERT INTO order_items (order_id, book_id, format_type, quantity, unit_price, subtotal, ebook_access, author_approval_status, author_remarks) VALUES (?, ?, 'physical', ?, ?, ?, 'locked', 'approved', 'Cash on Delivery - Pay on delivery')",
                [orderId, it.book_id, it.quantity, it.unit_price, sub]
              );
              const dec = db.run('UPDATE inventory SET stock_quantity = stock_quantity - ? WHERE book_id = ? AND stock_quantity >= ?', [it.quantity, it.book_id, it.quantity]);
              if (dec.changes === 0) throw new Error(`Stock update failed for "${it.title}".`);
            }

            const payIns = db.run(
              `INSERT INTO payments (order_id, author_id, user_id, payment_gateway, gateway_order_id, transaction_id, amount, currency, payment_method, verification_status, submitted_at, status, gateway_response)
               VALUES (?, ?, ?, 'cash_on_delivery', ?, ?, ?, ?, 'cod', 'cod_pending', ?, 'pending', ?)`,
              [orderId, primaryAuthorId, user.id, ordNum, `COD-${ordNum}`, serverTotal, config.CURRENCY_CODE, h.nowSql(), JSON.stringify({ mode: 'cod' })]
            );

            db.run('UPDATE users SET phone = ?, address = ?, city = ?, state = ?, pincode = ? WHERE id = ?', [
              shipping.shipping_phone, combinedAddress, shipping.shipping_city, shipping.shipping_state, shipping.shipping_pincode, user.id,
            ]);

            h.logPaymentAudit(payIns.lastInsertRowid, orderId, user.id, 'customer', 'cod_order_placed', `Cash on Delivery order placed for Order ${ordNum}`, req.ip);
            h.createBooknestNotification(user.id, orderId, null, 'order_accepted', 'Cash on Delivery Order Accepted', `Your Cash on Delivery order #${ordNum} has been accepted and queued with the author for courier dispatch.`);
            h.notifyAuthorsForOrder(orderId, shipping.shipping_name || user.name, ordNum, 'Cash on Delivery');
            h.consumeAuthorFreeTrialOnOrder(orderId, ordNum);
            db.run('DELETE FROM cart WHERE user_id = ?', [user.id]);
            return { orderId, ordNum, serverTotal };
          });
          await emailService.sendOrderConfirmationEmail(orderResult.orderId, mw.getBaseAppUrl(req));
          await emailService.sendAuthorNewOrderEmails(orderResult.orderId, 'Cash on Delivery', mw.getBaseAppUrl(req));
          mw.setFlash(req, 'success', `Cash on Delivery order ${orderResult.ordNum} placed! Pay ${h.formatPrice(orderResult.serverTotal)} upon delivery.`);
          return res.redirect(`/customer/order_confirmation.php?order_id=${orderResult.orderId}`);
        } catch (err) {
          errors.push(err.message);
        }
      }
    }
  }

  renderDash(req, res, 'customer/checkout', {
    pageTitle: `Checkout - ${config.APP_NAME}`,
    activeMenu: 'cart',
    items,
    hasPhysical,
    hasEbook,
    subtotalAmount,
    deliveryCharge,
    totalAmount,
    authorPayees,
    errors,
    shipping,
    cfSandboxConfigured: cfCfg.isSandboxConfigured,
    cfDeliveryCharge: cfCfg.deliveryCharge,
    cfEsCached,
    cfInactiveVendors,
    selectedMethod,
  });
});

router.get(['/order_confirmation.php', '/order_confirmation'], (req, res) => {
  const orderId = parseInt(req.query.order_id || '0', 10) || 0;
  const order = orderId > 0
    ? db.get(
        `SELECT o.*, p.payment_method, p.status AS payment_tx_status
         FROM orders o LEFT JOIN payments p ON p.order_id = o.id
         WHERE o.id = ? AND o.user_id = ? LIMIT 1`,
        [orderId, req.currentUser.id]
      )
    : null;
  if (!order) {
    mw.setFlash(req, 'warning', 'Order not found.');
    return res.redirect('/customer/orders.php');
  }
  const items = db.all(
    `SELECT oi.*, b.title, a.pen_name AS author_name
     FROM order_items oi INNER JOIN books b ON b.id = oi.book_id INNER JOIN authors a ON a.id = b.author_id
     WHERE oi.order_id = ?`,
    [orderId]
  );
  const hasPhysical = items.some((it) => it.format_type === 'physical');
  renderDash(req, res, 'customer/order_confirmation', {
    pageTitle: `Order Confirmed #${order.order_number} - ${config.APP_NAME}`,
    activeMenu: 'orders',
    order,
    items,
    hasPhysical,
  });
});

router.all(['/cashfree_pay.php', '/cashfree_pay'], async (req, res) => {
  const user = req.currentUser;
  const merchantOrderId = String(req.query.order_id || (req.body && req.body.merchant_order_id) || '').trim();
  if (!merchantOrderId) {
    mw.setFlash(req, 'warning', 'Missing Cashfree order reference.');
    return res.redirect('/customer/orders.php');
  }

  if (req.method === 'POST') {
    if (!mw.verifyCsrf(req, res)) return;
    if (req.body.action === 'verify_payment') {
      try {
        const r = await cashfree.verifyOrderPayment(merchantOrderId, user.id);
        const type = r.status === 'PAID' ? 'success' : (r.status === 'FAILED' ? 'danger' : 'info');
        mw.setFlash(req, type, r.message);
      } catch (err) {
        mw.setFlash(req, 'danger', err.message);
      }
    }
    return res.redirect(`/customer/cashfree_pay.php?order_id=${encodeURIComponent(merchantOrderId)}`);
  }

  const sql = `SELECT co.*, o.id AS bn_order_id, o.order_number, o.total_amount, o.payment_status AS bn_payment_status,
                      o.order_status AS bn_order_status, o.created_at AS order_created_at
               FROM cashfree_orders co INNER JOIN orders o ON o.id = co.order_id
               WHERE co.merchant_order_id = ? AND o.user_id = ? AND co.environment = 'sandbox' LIMIT 1`;
  let cfOrder = db.get(sql, [merchantOrderId, user.id]);
  if (!cfOrder) {
    mw.setFlash(req, 'danger', 'Cashfree Sandbox order not found.');
    return res.redirect('/customer/orders.php');
  }

  if (['pending', 'initiated'].includes(cfOrder.bn_payment_status)) {
    try {
      await cashfree.verifyOrderPayment(merchantOrderId, user.id);
      cfOrder = db.get(sql, [merchantOrderId, user.id]);
    } catch (_) {}
  }
  if (cfOrder && cfOrder.bn_payment_status === 'paid') {
    await emailService.sendOrderConfirmationEmail(cfOrder.bn_order_id, mw.getBaseAppUrl(req));
    await emailService.sendAuthorNewOrderEmails(cfOrder.bn_order_id, 'Paid via Cashfree', mw.getBaseAppUrl(req));
  }

  const items = db.all(
    `SELECT oi.*, b.title, b.ebook_file, a.pen_name AS author_name
     FROM order_items oi INNER JOIN books b ON b.id = oi.book_id INNER JOIN authors a ON a.id = b.author_id
     WHERE oi.order_id = ? ORDER BY oi.id ASC`,
    [cfOrder.bn_order_id]
  );
  const allocations = db.all(
    `SELECT va.*, a.pen_name AS author_name, b.title AS book_title
     FROM cashfree_vendor_allocations va INNER JOIN authors a ON a.id = va.author_id
     INNER JOIN order_items oi ON oi.id = va.order_item_id INNER JOIN books b ON b.id = oi.book_id
     WHERE va.order_id = ? ORDER BY va.id ASC`,
    [cfOrder.bn_order_id]
  );
  const latestTx = db.get('SELECT * FROM cashfree_payment_transactions WHERE order_id = ? ORDER BY id DESC LIMIT 1', [cfOrder.bn_order_id]);
  let qrSrc = '';
  if (cfOrder.qr_code_base64) {
    const rawQr = String(cfOrder.qr_code_base64).trim();
    qrSrc = rawQr.startsWith('data:image') ? rawQr : `data:image/png;base64,${rawQr}`;
  }

  renderDash(req, res, 'customer/cashfree_pay', {
    pageTitle: `Complete Payment - ${config.APP_NAME}`,
    activeMenu: 'orders',
    cfOrder,
    items,
    allocations,
    latestTx,
    qrSrc,
  });
});

router.get(['/orders.php', '/orders'], (req, res) => {
  const orders = db.all(
    `SELECT o.*, p.id AS payment_id, p.payment_gateway, p.transaction_id, p.utr_number, p.payment_method,
            p.verification_status, p.screenshot_path, p.is_suspicious, p.verification_remarks,
            co.merchant_order_id AS cf_merchant_order_id, co.cf_order_id, co.order_status AS cf_order_status
     FROM orders o
     LEFT JOIN payments p ON p.order_id = o.id
     LEFT JOIN cashfree_orders co ON co.order_id = o.id
     WHERE o.user_id = ? ORDER BY o.created_at DESC`,
    [req.currentUser.id]
  );
  const itemsByOrder = {};
  if (orders.length) {
    const ids = orders.map((o) => o.id);
    const placeholders = ids.map(() => '?').join(',');
    const items = db.all(
      `SELECT oi.*, b.title, b.ebook_file, a.pen_name AS author_name,
              os.id AS shipment_id, os.courier_service, os.consignment_number, os.tracking_url, os.shipping_notes,
              os.receipt_image, os.dispatch_date, os.shipping_status, os.delivered_at
       FROM order_items oi INNER JOIN books b ON b.id = oi.book_id INNER JOIN authors a ON a.id = b.author_id
       LEFT JOIN order_shipments os ON os.order_item_id = oi.id
       WHERE oi.order_id IN (${placeholders})`,
      ids
    );
    for (const it of items) {
      if (!itemsByOrder[it.order_id]) itemsByOrder[it.order_id] = [];
      itemsByOrder[it.order_id].push(it);
    }
  }
  renderDash(req, res, 'customer/orders', {
    pageTitle: `My Orders & Tracking - ${config.APP_NAME}`,
    activeMenu: 'orders',
    orders,
    itemsByOrder,
  });
});

router.get(['/track_order.php', '/track_order'], (req, res) => {
  const uid = req.currentUser.id;
  const shipmentId = parseInt(req.query.shipment_id || '0', 10) || 0;
  const orderId = parseInt(req.query.order_id || '0', 10) || 0;

  let shipment = null;
  if (shipmentId > 0) {
    shipment = db.get(
      `SELECT os.*, o.order_number, o.order_status, o.created_at AS order_created_at,
              o.shipping_name, o.shipping_phone, o.shipping_address, o.shipping_city, o.shipping_state, o.shipping_pincode,
              oi.quantity, oi.subtotal, oi.author_approval_status, oi.author_reviewed_at,
              b.id AS book_id, b.title AS book_title, b.cover_image,
              a.pen_name AS author_name, p.payment_method
       FROM order_shipments os
       INNER JOIN order_items oi ON oi.id = os.order_item_id
       INNER JOIN orders o ON o.id = os.order_id
       INNER JOIN books b ON b.id = oi.book_id
       INNER JOIN authors a ON a.id = b.author_id
       LEFT JOIN payments p ON p.order_id = o.id
       WHERE os.id = ? AND o.user_id = ? LIMIT 1`,
      [shipmentId, uid]
    );
  } else if (orderId > 0) {
    shipment = db.get(
      `SELECT os.*, o.order_number, o.order_status, o.created_at AS order_created_at,
              o.shipping_name, o.shipping_phone, o.shipping_address, o.shipping_city, o.shipping_state, o.shipping_pincode,
              oi.quantity, oi.subtotal, oi.author_approval_status, oi.author_reviewed_at,
              b.id AS book_id, b.title AS book_title, b.cover_image,
              a.pen_name AS author_name, p.payment_method
       FROM order_shipments os
       INNER JOIN order_items oi ON oi.id = os.order_item_id
       INNER JOIN orders o ON o.id = os.order_id
       INNER JOIN books b ON b.id = oi.book_id
       INNER JOIN authors a ON a.id = b.author_id
       LEFT JOIN payments p ON p.order_id = o.id
       WHERE os.order_id = ? AND o.user_id = ? ORDER BY os.id DESC LIMIT 1`,
      [orderId, uid]
    );
  }

  if (!shipment) {
    mw.setFlash(req, 'warning', 'Shipment tracking details are not available yet for that order.');
    return res.redirect('/customer/orders.php');
  }

  const courierName = shipment.courier_service || 'Courier Partner';
  const externalTrackUrl = h.resolveCourierTrackingUrl(courierName, shipment.tracking_url, shipment.consignment_number);

  renderDash(req, res, 'customer/track_order', {
    pageTitle: `Track Order #${shipment.order_number} - ${config.APP_NAME}`,
    activeMenu: 'orders',
    shipment,
    courierName,
    externalTrackUrl,
  });
});

router.get(['/ebooks.php', '/ebooks'], (req, res) => {
  const ebooks = db.all(
    `SELECT o.id AS order_id, o.order_number, o.is_demo, o.payment_status, o.created_at AS purchased_at,
            oi.ebook_access, p.verification_status, p.transaction_id,
            b.id AS book_id, b.title, b.cover_image, b.ebook_file, a.pen_name AS author_name,
            COALESCE(d.download_count, 0) AS download_count, d.last_downloaded_at
     FROM orders o
     INNER JOIN order_items oi ON oi.order_id = o.id
     INNER JOIN books b ON b.id = oi.book_id
     INNER JOIN authors a ON a.id = b.author_id
     LEFT JOIN payments p ON p.order_id = o.id
     LEFT JOIN downloads d ON d.order_id = o.id AND d.book_id = b.id AND d.user_id = o.user_id
     WHERE o.user_id = ? AND oi.format_type = 'ebook' ORDER BY o.created_at DESC`,
    [req.currentUser.id]
  );
  renderDash(req, res, 'customer/ebooks', {
    pageTitle: `Purchased eBooks - ${config.APP_NAME}`,
    activeMenu: 'ebooks',
    ebooks,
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
    return res.redirect('/customer/notifications.php');
  }
  const notifications = db.all(
    `SELECT n.*, o.order_number, os.id AS shipment_id, os.courier_service, os.consignment_number, os.tracking_url
     FROM notifications n LEFT JOIN orders o ON o.id = n.order_id LEFT JOIN order_shipments os ON os.order_item_id = n.order_item_id
     WHERE n.user_id = ? ORDER BY n.created_at DESC, n.id DESC`,
    [uid]
  );
  renderDash(req, res, 'customer/notifications', {
    pageTitle: `Notifications - ${config.APP_NAME}`,
    activeMenu: 'notifications',
    notifications,
  });
});

router.all(['/profile.php', '/profile'], (req, res) => {
  const user = req.currentUser;
  if (req.method === 'POST') {
    if (!mw.verifyCsrf(req, res)) return;
    if (req.body.update_profile !== undefined) {
      const name = String(req.body.name || '').trim();
      const phone = String(req.body.phone || '').trim();
      const address = String(req.body.address || '').trim();
      const city = String(req.body.city || '').trim();
      const state = String(req.body.state || '').trim();
      const pincode = String(req.body.pincode || '').trim();
      if (!name) mw.setFlash(req, 'danger', 'Name cannot be empty.');
      else {
        db.run('UPDATE users SET name = ?, phone = ?, address = ?, city = ?, state = ?, pincode = ? WHERE id = ?',
          [name, phone || null, address || null, city || null, state || null, pincode || null, user.id]);
        req.session.user_name = name;
        mw.setFlash(req, 'success', 'Profile updated successfully.');
      }
      return res.redirect('/customer/profile.php');
    }
    if (req.body.change_password !== undefined) {
      const currentPw = String(req.body.current_password || '');
      const newPw = String(req.body.new_password || '');
      const confirmPw = String(req.body.confirm_password || '');
      const currentHash = String(db.scalar('SELECT password_hash FROM users WHERE id = ?', [user.id]) || '');
      if (!bcrypt.compareSync(currentPw, currentHash.replace(/^\$2y\$/, '$2b$'))) mw.setFlash(req, 'danger', 'Current password is incorrect.');
      else if (newPw.length < 6) mw.setFlash(req, 'danger', 'New password must be at least 6 characters.');
      else if (newPw !== confirmPw) mw.setFlash(req, 'danger', 'New passwords do not match.');
      else {
        db.run('UPDATE users SET password_hash = ? WHERE id = ?', [bcrypt.hashSync(newPw, 10), user.id]);
        mw.setFlash(req, 'success', 'Password changed successfully.');
      }
      return res.redirect('/customer/profile.php');
    }
  }
  renderDash(req, res, 'customer/profile', {
    pageTitle: `My Profile - ${config.APP_NAME}`,
    activeMenu: 'profile',
  });
});

module.exports = router;
