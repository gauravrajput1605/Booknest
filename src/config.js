const path = require('path');
const fs = require('fs');
const dotenv = require('dotenv');

const ROOT_PATH = path.resolve(__dirname, '..');

function loadEnvFile() {
  const envPath = path.join(ROOT_PATH, '.env');
  if (fs.existsSync(envPath)) {
    dotenv.config({ path: envPath, override: false });
  }
}
loadEnvFile();

function env(key, fallback = '') {
  const v = process.env[key];
  return v !== undefined && v !== null && String(v).trim() !== '' ? String(v).trim() : fallback;
}

const UPLOAD_ROOT = path.join(ROOT_PATH, 'uploads');

module.exports = {
  ROOT_PATH,
  PORT: Number(process.env.PORT) || 4009,
  APP_NAME: 'BookNest',
  APP_TAGLINE: 'Book Publication & Selling Platform',
  CURRENCY_CODE: 'INR',
  CURRENCY_SYMBOL: '₹',
  BLUE_DART_TRACKING_URL: 'https://www.bluedart.com/tracking',
  COURIER_PARTNERS: {
    'Blue Dart': 'https://www.bluedart.com/tracking',
    'India Post (Speed Post)': 'https://www.indiapost.gov.in/_layouts/15/dop.portal.tracking/trackconsignment.aspx',
    'Delhivery': 'https://www.delhivery.com/tracking',
    'DTDC': 'https://www.dtdc.in/tracking.asp',
    'Ecom Express': 'https://ecomexpress.in/tracking/',
    'Xpressbees': 'https://www.xpressbees.com/track',
    'Shadowfax': 'https://tracker.shadowfax.in/',
  },
  DB_PATH: env('SQLITE_DB_PATH', path.join(ROOT_PATH, 'database', 'booknest.sqlite')),
  UPLOAD_COVERS_PATH: path.join(UPLOAD_ROOT, 'covers'),
  UPLOAD_EBOOKS_PATH: path.join(UPLOAD_ROOT, 'ebooks'),
  UPLOAD_SCREENSHOTS_PATH: path.join(UPLOAD_ROOT, 'payment_screenshots'),
  UPLOAD_SUBSCRIPTION_PROOFS_PATH: path.join(UPLOAD_ROOT, 'subscription_proofs'),
  UPLOAD_AUTHOR_QRS_PATH: path.join(UPLOAD_ROOT, 'author_qrs'),
  UPLOAD_SHIPPING_RECEIPTS_PATH: path.join(UPLOAD_ROOT, 'shipping_receipts'),
  MAX_COVER_SIZE: 5 * 1024 * 1024,
  MAX_SCREENSHOT_SIZE: 5 * 1024 * 1024,
  MAX_RECEIPT_SIZE: 5 * 1024 * 1024,
  MAX_EBOOK_SIZE: 25 * 1024 * 1024,
  SESSION_SECRET: env('SESSION_SECRET', 'booknest-vinland-sqlite-session-key-change-me'),
  CASHFREE_MAX_VENDORS_PER_ORDER: 5,
  CASHFREE_SANDBOX_API_BASE: 'https://sandbox.cashfree.com/pg',
  CASHFREE_PRODUCTION_API_BASE: 'https://api.cashfree.com/pg',
  getBooknestUpiId: () => env('BOOKNEST_SUBSCRIPTION_UPI_ID', 'booknest.subscriptions@upi'),
  getBooknestAccountName: () => env('BOOKNEST_SUBSCRIPTION_ACCOUNT_NAME', 'BookNest Publications'),
  getMailConfig() {
    const host = env('SMTP_HOST', 'smtp.gmail.com');
    const port = Number(env('SMTP_PORT', '587')) || 587;
    const secure = env('SMTP_SECURE', 'false').toLowerCase() === 'true';
    const user = env('SMTP_USER', '');
    // Google displays 16-char App Passwords in groups of 4 separated by spaces; strip whitespace safely.
    const pass = env('SMTP_PASS', '').replace(/\s+/g, '');
    const defaultFrom = user ? `BookNest Publications <${user}>` : 'BookNest Publications <support@booknest.local>';
    let from = env('SMTP_FROM', defaultFrom);
    if (user && /@booknest\.local\b/i.test(from)) {
      from = `BookNest Publications <${user}>`;
    }
    return {
      host,
      port,
      secure,
      user,
      pass,
      from,
      isConfigured: host !== '' && user !== '' && pass !== '',
    };
  },
  getCashfreeConfig() {
    const cfEnv = env('CASHFREE_ENV', 'sandbox').toLowerCase() === 'production' ? 'production' : 'sandbox';
    const appId = env('CASHFREE_APP_ID', '');
    const secretKey = env('CASHFREE_SECRET_KEY', '');
    const apiVersion = env('CASHFREE_API_VERSION', '2025-01-01');
    const delFee = Math.max(0, Math.round((Number(env('CASHFREE_DELIVERY_CHARGE', '0')) || 0) * 100) / 100);
    const prodEnabled = env('CASHFREE_PROD_ENABLED', 'false').toLowerCase() === 'true';
    return {
      env: cfEnv,
      appId,
      secretKey,
      apiVersion,
      deliveryCharge: delFee,
      prodEnabled,
      isSandboxConfigured: cfEnv === 'sandbox' && appId !== '' && secretKey !== '',
    };
  },
  reloadEnvFile() {
    const envPath = path.join(ROOT_PATH, '.env');
    if (fs.existsSync(envPath)) {
      const parsed = dotenv.parse(fs.readFileSync(envPath));
      for (const [k, v] of Object.entries(parsed)) {
        process.env[k] = v;
      }
    }
  },
};
