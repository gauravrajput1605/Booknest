const session = require('express-session');
const db = require('./db');

class SqliteSessionStore extends session.Store {
  get(sid, cb) {
    try {
      const now = Date.now();
      const row = db.get('SELECT sess, expires_at FROM sessions WHERE sid = ? LIMIT 1', [sid]);
      if (!row) return cb(null, null);
      if (Number(row.expires_at) <= now) {
        db.run('DELETE FROM sessions WHERE sid = ?', [sid]);
        return cb(null, null);
      }
      return cb(null, JSON.parse(row.sess));
    } catch (err) {
      return cb(err);
    }
  }

  set(sid, sessData, cb) {
    try {
      const maxAge = (sessData && sessData.cookie && sessData.cookie.maxAge) ? Number(sessData.cookie.maxAge) : 24 * 60 * 60 * 1000;
      const expiresAt = Date.now() + maxAge;
      const json = JSON.stringify(sessData);
      db.run(
        'INSERT INTO sessions (sid, sess, expires_at) VALUES (?, ?, ?) ON CONFLICT(sid) DO UPDATE SET sess = excluded.sess, expires_at = excluded.expires_at',
        [sid, json, expiresAt]
      );
      if (Math.random() < 0.05) {
        db.run('DELETE FROM sessions WHERE expires_at <= ?', [Date.now()]);
      }
      return cb && cb(null);
    } catch (err) {
      return cb && cb(err);
    }
  }

  destroy(sid, cb) {
    try {
      db.run('DELETE FROM sessions WHERE sid = ?', [sid]);
      return cb && cb(null);
    } catch (err) {
      return cb && cb(err);
    }
  }

  touch(sid, sessData, cb) {
    return this.set(sid, sessData, cb);
  }
}

module.exports = SqliteSessionStore;
