const fs = require('fs');
const path = require('path');
const initSqlJs = require('sql.js');
const bcrypt = require('bcryptjs');
const config = require('./config');

let dbInstance = null;
let initPromise = null;
let txDepth = 0;

function persistToDisk() {
  if (!dbInstance || txDepth > 0) return;
  const dir = path.dirname(config.DB_PATH);
  if (!fs.existsSync(dir)) {
    fs.mkdirSync(dir, { recursive: true });
  }
  const data = Buffer.from(dbInstance.export());
  const tmpPath = config.DB_PATH + '.tmp.' + process.pid;
  fs.writeFileSync(tmpPath, data);
  fs.renameSync(tmpPath, config.DB_PATH);
}

function seedDemoPasswordsIfNeeded() {
  const rows = all("SELECT id, email FROM users WHERE password_hash = 'NEEDS_PASSWORD_INIT'");
  if (!rows.length) return false;

  const demoPasswords = {
    'admin@booknest.local': 'Admin@123',
    'aarav@booknest.local': 'Author@123',
    'meera@booknest.local': 'Author@123',
    'vikram@booknest.local': 'Author@123',
    'priya@booknest.local': 'Customer@123',
  };

  for (const row of rows) {
    const plain = demoPasswords[row.email] || 'BookNest@123';
    const hash = bcrypt.hashSync(plain, 10);
    const stmt = dbInstance.prepare('UPDATE users SET password_hash = ? WHERE id = ?');
    stmt.run([hash, row.id]);
    stmt.free();
  }
  return true;
}

async function initDb() {
  if (dbInstance) return dbInstance;
  if (initPromise) return initPromise;

  initPromise = (async () => {
    const SQL = await initSqlJs();
    const dbDir = path.dirname(config.DB_PATH);
    if (!fs.existsSync(dbDir)) {
      fs.mkdirSync(dbDir, { recursive: true });
    }

    const exists = fs.existsSync(config.DB_PATH) && fs.statSync(config.DB_PATH).size > 0;
    if (exists) {
      const fileBuf = fs.readFileSync(config.DB_PATH);
      dbInstance = new SQL.Database(fileBuf);
    } else {
      dbInstance = new SQL.Database();
    }

    dbInstance.run('PRAGMA foreign_keys = ON;');

    const hasUsers = scalar("SELECT name FROM sqlite_master WHERE type='table' AND name='users'");
    if (!hasUsers) {
      const schemaSql = fs.readFileSync(path.join(config.ROOT_PATH, 'database', 'schema.sqlite.sql'), 'utf8');
      dbInstance.exec(schemaSql);
      seedDemoPasswordsIfNeeded();
      persistToDisk();
    } else {
      // Ensure sessions table exists even on an existing SQLite DB
      dbInstance.run(
        'CREATE TABLE IF NOT EXISTS sessions (sid TEXT PRIMARY KEY, sess TEXT NOT NULL, expires_at INTEGER NOT NULL);'
      );
      let migrated = false;
      const authorCols = all('PRAGMA table_info(authors)').map((c) => c.name);
      if (!authorCols.includes('trial_status')) {
        dbInstance.run("ALTER TABLE authors ADD COLUMN trial_status TEXT NOT NULL DEFAULT 'active';");
        dbInstance.run('ALTER TABLE authors ADD COLUMN trial_ended_at TEXT DEFAULT NULL;');
        dbInstance.run('ALTER TABLE authors ADD COLUMN first_order_id INTEGER DEFAULT NULL;');
        dbInstance.run('UPDATE authors SET trial_status = \'completed\' WHERE id IN (SELECT DISTINCT author_id FROM author_subscriptions)');
        migrated = true;
      }
      if (seedDemoPasswordsIfNeeded() || migrated) {
        persistToDisk();
      }
    }

    return dbInstance;
  })();

  return initPromise;
}

function getDb() {
  if (!dbInstance) {
    throw new Error('SQLite database not initialized yet. Call await initDb() first.');
  }
  return dbInstance;
}

function bindParams(params) {
  if (!params || !params.length) return [];
  return params.map((p) => {
    if (p === undefined) return null;
    if (typeof p === 'boolean') return p ? 1 : 0;
    return p;
  });
}

function all(sql, params = []) {
  const db = getDb();
  const stmt = db.prepare(sql);
  try {
    stmt.bind(bindParams(params));
    const rows = [];
    while (stmt.step()) {
      rows.push(stmt.getAsObject());
    }
    return rows;
  } finally {
    stmt.free();
  }
}

function get(sql, params = []) {
  const rows = all(sql, params);
  return rows.length ? rows[0] : null;
}

function scalar(sql, params = []) {
  const db = getDb();
  const stmt = db.prepare(sql);
  try {
    stmt.bind(bindParams(params));
    if (!stmt.step()) return null;
    const row = stmt.get();
    return row && row.length ? row[0] : null;
  } finally {
    stmt.free();
  }
}

function run(sql, params = []) {
  const db = getDb();
  const stmt = db.prepare(sql);
  try {
    stmt.run(bindParams(params));
  } finally {
    stmt.free();
  }
  const changes = db.getRowsModified();
  const lastRowId = scalar('SELECT last_insert_rowid()') || 0;
  persistToDisk();
  return { changes, lastInsertRowid: Number(lastRowId) };
}

function exec(sql) {
  const db = getDb();
  db.exec(sql);
  persistToDisk();
}

function transaction(fn) {
  const db = getDb();
  const isOuter = txDepth === 0;
  if (isOuter) {
    db.run('BEGIN IMMEDIATE;');
  } else {
    db.run(`SAVEPOINT sp_${txDepth};`);
  }
  txDepth++;

  try {
    const result = fn();
    txDepth--;
    if (isOuter) {
      db.run('COMMIT;');
      persistToDisk();
    } else {
      db.run(`RELEASE SAVEPOINT sp_${txDepth};`);
    }
    return result;
  } catch (err) {
    txDepth--;
    try {
      if (isOuter) {
        db.run('ROLLBACK;');
      } else {
        db.run(`ROLLBACK TO SAVEPOINT sp_${txDepth};`);
      }
    } catch (_) {}
    throw err;
  }
}

module.exports = {
  initDb,
  getDb,
  all,
  get,
  scalar,
  run,
  exec,
  transaction,
  persistToDisk,
};
