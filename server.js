const path = require('path');
const fs = require('fs');
const express = require('express');
const session = require('express-session');

const config = require('./src/config');
const db = require('./src/db');
const SqliteSessionStore = require('./src/sessionStore');
const mw = require('./src/middleware');

const publicRoutes = require('./src/routes/public');
const customerRoutes = require('./src/routes/customer');
const authorRoutes = require('./src/routes/author');
const adminRoutes = require('./src/routes/admin');

async function createApp() {
  await db.initDb();

  // Ensure upload folders exist on boot
  for (const dir of [
    config.UPLOAD_COVERS_PATH,
    config.UPLOAD_EBOOKS_PATH,
    config.UPLOAD_SCREENSHOTS_PATH,
    config.UPLOAD_SUBSCRIPTION_PROOFS_PATH,
    config.UPLOAD_AUTHOR_QRS_PATH,
    config.UPLOAD_SHIPPING_RECEIPTS_PATH,
  ]) {
    if (!fs.existsSync(dir)) {
      fs.mkdirSync(dir, { recursive: true });
    }
  }

  const app = express();
  app.set('trust proxy', 1);
  app.set('view engine', 'ejs');
  app.set('views', path.join(config.ROOT_PATH, 'views'));

  // Preserve raw JSON body for Cashfree HMAC webhook verification
  app.use(express.json({
    limit: '2mb',
    verify: (req, _res, buf) => {
      req.rawBody = buf.toString('utf8');
    },
  }));
  app.use(express.urlencoded({ extended: true, limit: '2mb' }));

  app.use(session({
    store: new SqliteSessionStore(),
    secret: config.SESSION_SECRET,
    resave: false,
    saveUninitialized: false,
    cookie: {
      httpOnly: true,
      sameSite: 'lax',
      secure: 'auto',
      maxAge: 24 * 60 * 60 * 1000,
    },
  }));

  // Public static assets (never serve private uploads like ebooks, screenshots, proofs, or receipts publicly)
  app.use('/assets', express.static(path.join(config.ROOT_PATH, 'assets'), { maxAge: '1h' }));
  app.use('/uploads/covers', express.static(config.UPLOAD_COVERS_PATH, { maxAge: '1h' }));
  app.use('/uploads/author_qrs', express.static(config.UPLOAD_AUTHOR_QRS_PATH, { maxAge: '1h' }));

  app.use(mw.attachGlobals);

  app.use('/', publicRoutes);
  app.use('/customer', customerRoutes);
  app.use('/author', authorRoutes);
  app.use('/admin', adminRoutes);

  app.use((req, res) => {
    res.status(404).send(`
      <!doctype html><html><head><title>404 - BookNest</title></head>
      <body style="font-family:sans-serif;padding:40px;text-align:center;">
        <h2>404 - Page Not Found</h2>
        <p><a href="/index.php">Return to BookNest Home</a></p>
      </body></html>
    `);
  });

  app.use((err, req, res, _next) => {
    console.error('Unhandled BookNest error:', err);
    res.status(500).send('Internal Server Error');
  });

  return app;
}

if (require.main === module) {
  const emailService = require('./src/services/emailService');
  createApp()
    .then((app) => {
      app.listen(config.PORT, '0.0.0.0', () => {
        console.log(`BookNest Node.js + SQLite server listening on http://0.0.0.0:${config.PORT}`);
        emailService.verifySmtpConnection().catch(() => {});
      });
      const retryTimer = setInterval(() => {
        emailService.retryFailedEmails(10).catch(() => {});
      }, 10 * 60 * 1000);
      if (retryTimer.unref) retryTimer.unref();

      const reminderTimer = setInterval(() => {
        emailService.sendAuthorSubscriptionExpiryReminders().catch(() => {});
      }, 6 * 60 * 60 * 1000);
      if (reminderTimer.unref) reminderTimer.unref();
    })
    .catch((err) => {
      console.error('Failed to start BookNest:', err);
      process.exit(1);
    });
}

module.exports = { createApp };
