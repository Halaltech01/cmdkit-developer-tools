// CommandKit Business API — a complete, runnable Node.js server (no dependencies).
//
// It answers all 22 actions from an in-memory demo store, so you can see exactly
// what CommandKit expects, then swap the store for your own database calls.
//
//   CK_API_KEY=your-key node server.mjs            # listens on :8787
//   PORT=9000 CK_API_KEY=your-key node server.mjs
//
// Every request: POST JSON {"action": "...", ...}
//   Authorization: Bearer <key>
//   X-CK-Timestamp: <unix seconds>
//   X-CK-Signature: sha256=<hex hmac_sha256("<timestamp>.<raw body>", key)>
import http from 'node:http';
import crypto from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const KEY = process.env.CK_API_KEY || '';
const PORT = Number(process.env.PORT || 8787);
const CHECK_SIGNATURE = process.env.CK_CHECK_SIGNATURE !== '0';
if (KEY.length < 16) {
  console.error('Set CK_API_KEY (at least 16 characters) — the key from your Business Assistant page.');
  process.exit(1);
}

// ── Demo store (replace with your database) ─────────────────────────────
const here = path.dirname(fileURLToPath(import.meta.url));
const store = JSON.parse(fs.readFileSync(path.join(here, '../demo-data/store.json'), 'utf8'));
const OFFSET_MIN = 60; // Africa/Lagos is UTC+1 all year

/** ISO 8601 in the store's time zone, e.g. 2026-12-02T09:15:00+01:00 */
function iso(d) {
  const local = new Date(d.getTime() + OFFSET_MIN * 60000);
  return local.toISOString().slice(0, 19) + '+01:00';
}
const now = Date.now();
for (const t of store.transactions) t.created_at = iso(new Date(now - t.minutes_ago * 60000));
const blacklist = new Map(); // number -> {number, service, reason, by, added_at}
const done = new Map();      // idempotency_key -> result

// ── Helpers ─────────────────────────────────────────────────────────────
class ApiError extends Error {
  constructor(code, message, data) { super(message); this.code = code; this.data = data; }
}
const localPhone = (s) => {
  let d = String(s || '').replace(/\D/g, '');
  if (d.length === 13 && d.startsWith('234')) d = '0' + d.slice(3);
  if (d.length === 10 && !d.startsWith('0')) d = '0' + d;
  return d;
};
const customer = (id) => store.customers.find((c) => String(c.id) === String(id));
const txn = (t, withCustomer = false) => {
  const { minutes_ago, ...x } = t;
  return withCustomer ? { ...x, customer: customer(t.customer_id) ?? null } : x;
};
const recentFor = (id, n) => store.transactions
  .filter((t) => String(t.customer_id) === String(id))
  .sort((a, b) => a.minutes_ago - b.minutes_ago)
  .slice(0, Math.max(0, Math.min(20, Number(n ?? 3))))
  .map((t) => txn(t));
const inRange = (t, from, to) => {
  const at = new Date(t.created_at).getTime();
  return at >= new Date(from).getTime() && at < new Date(to).getTime();
};
/** Money actions: the same idempotency_key twice does the work once and returns the first result. */
function once(key, work) {
  if (!key) throw new ApiError('bad_request', 'idempotency_key is required');
  if (done.has(key)) return done.get(key);
  const r = work();
  done.set(key, r);
  return r;
}

// ── The actions ─────────────────────────────────────────────────────────
const actions = {
  ping: () => ({ name: store.name, timezone: store.timezone, version: '1.0', actions: Object.keys(actions), levels: store.levels }),

  'customer.find': ({ q = '', transactions = 3 }) => {
    const query = String(q).trim().toLowerCase();
    const phone = localPhone(query);
    const found = store.customers.filter((c) =>
      (phone.length >= 10 && c.phone === phone) || c.email.toLowerCase() === query || c.username.toLowerCase() === query || String(c.id) === query);
    return { customers: found.slice(0, 5).map((c) => ({ ...c, transactions: recentFor(c.id, transactions) })) };
  },

  'customer.get': ({ id, transactions = 3 }) => {
    const c = customer(id);
    if (!c) throw new ApiError('not_found', 'No such customer');
    return { customer: { ...c, transactions: recentFor(c.id, transactions) } };
  },

  'transaction.get': ({ reference }) => {
    const t = store.transactions.find((x) => x.reference === reference);
    if (!t) throw new ApiError('not_found', 'No such transaction');
    return { transaction: txn(t, true) };
  },

  'transactions.list': ({ status, from, to, limit = 20 }) => {
    const list = store.transactions
      .filter((t) => inRange(t, from, to) && (!status || t.status === status))
      .sort((a, b) => a.minutes_ago - b.minutes_ago);
    return { total: list.length, transactions: list.slice(0, Math.max(1, Math.min(500, Number(limit)))).map((t) => txn(t)) };
  },

  'sales.summary': ({ from, to }) => {
    const box = () => ({ count: 0, amount: 0 });
    const out = { sales: box(), failed: box(), pending: box(), refunded: box(), funding: box(), profit: 0, new_customers: 0, top_products: [] };
    const top = new Map();
    for (const t of store.transactions.filter((x) => inRange(x, from, to))) {
      const k = t.service === 'funding' ? 'funding' : t.status === 'success' ? 'sales' : t.status;
      out[k].count++;
      out[k].amount += t.amount;
      if (k !== 'sales') continue;
      out.profit += t.profit ?? 0;
      const p = top.get(t.product) ?? { product: t.product, count: 0, amount: 0, profit: 0 };
      p.count++; p.amount += t.amount; p.profit += t.profit ?? 0;
      top.set(t.product, p);
    }
    out.top_products = [...top.values()].sort((a, b) => b.count - a.count).slice(0, 5);
    out.new_customers = store.customers.filter((c) => inRange({ created_at: c.joined_at }, from, to)).length;
    return out;
  },

  'wallet.credit': (p) => money(p, +1),
  'wallet.debit': (p) => money(p, -1),

  'transaction.refund': ({ reference, idempotency_key }) => once(idempotency_key, () => {
    const t = store.transactions.find((x) => x.reference === reference);
    if (!t) throw new ApiError('not_found', 'No such transaction');
    if (t.status === 'refunded') throw new ApiError('already_refunded', 'This order was already refunded');
    const c = customer(t.customer_id);
    c.balance += t.amount;
    t.status = 'refunded';
    t.profit = 0;
    return { transaction: txn(t), balance_after: c.balance };
  }),

  'transaction.mark_success': ({ reference, idempotency_key }) => once(idempotency_key, () => {
    const t = store.transactions.find((x) => x.reference === reference);
    if (!t) throw new ApiError('not_found', 'No such transaction');
    t.status = 'success';
    return { transaction: txn(t) };
  }),

  'plans.list': ({ q = '' }) => {
    const words = String(q).toLowerCase().split(/\s+/).filter(Boolean);
    return { plans: store.plans.filter((p) => words.every((w) => `${p.network} ${p.type} ${p.name}`.toLowerCase().includes(w))) };
  },

  'plan.update_price': ({ id, level, price }) => {
    const p = store.plans.find((x) => String(x.id) === String(id));
    if (!p) throw new ApiError('not_found', 'No such plan');
    const lv = String(level).toLowerCase();
    if (!(lv in p.prices)) throw new ApiError('bad_level', `Unknown price level: ${level}`);
    const old = p.prices[lv];
    p.prices[lv] = Number(price);
    return { old_price: old, new_price: p.prices[lv] };
  },

  'plan.set_active': ({ ids = [], active }) => {
    let changed = 0;
    for (const p of store.plans) if (ids.map(String).includes(String(p.id))) { p.active = !!active; changed++; }
    return { changed };
  },

  'switches.list': () => ({ switches: store.switches }),

  'switch.set': ({ ids = [], on }) => {
    let changed = 0;
    for (const s of store.switches) if (ids.includes(s.id)) { s.on = !!on; changed++; }
    return { changed, ids };
  },

  'providers.balances': () => ({ providers: store.providers }),

  'customer.block': (p) => setStatus(p, 'blocked'),
  'customer.unblock': (p) => setStatus(p, 'active'),

  'customer.upgrade': ({ customer_id, level, idempotency_key }) => once(idempotency_key, () => {
    const c = customer(customer_id);
    if (!c) throw new ApiError('not_found', 'No such customer');
    const lv = store.levels.find((l) => l.toLowerCase() === String(level).toLowerCase());
    if (!lv) throw new ApiError('bad_level', `We don’t have a level called ${level}`);
    if (lv === 'Vendor' && c.balance < 1000) throw new ApiError('not_allowed', 'Vendors need at least ₦1,000 in their wallet');
    const old = c.level;
    c.level = lv;
    return { old_level: old, new_level: lv };
  }),

  'blacklist.add': ({ number, service = null, reason = '', by = '', idempotency_key }) => once(idempotency_key, () => {
    const n = localPhone(number);
    if (n.length < 10) throw new ApiError('bad_number', 'That isn’t a phone number');
    blacklist.set(n, { number: n, service, reason, by, added_at: iso(new Date()) });
    return { number: n };
  }),

  'blacklist.remove': ({ number, idempotency_key }) => once(idempotency_key, () => {
    const n = localPhone(number);
    if (!blacklist.delete(n)) throw new ApiError('not_found', 'That number isn’t on the blacklist');
    return { number: n };
  }),

  'blacklist.list': () => {
    const numbers = [...blacklist.values()].reverse();
    return { total: numbers.length, numbers };
  },
};

function money({ customer_id, amount, idempotency_key }, sign) {
  return once(idempotency_key, () => {
    const c = customer(customer_id);
    if (!c) throw new ApiError('not_found', 'No such customer');
    const amt = Number(amount);
    if (!(amt > 0)) throw new ApiError('bad_amount', 'Amount must be more than 0');
    if (sign < 0 && amt > c.balance) throw new ApiError('insufficient_balance', 'Not enough balance', { balance: c.balance });
    const before = c.balance;
    c.balance = Math.round((c.balance + sign * amt) * 100) / 100;
    return { balance_before: before, balance_after: c.balance };
  });
}

function setStatus({ customer_id, idempotency_key }, status) {
  return once(idempotency_key, () => {
    const c = customer(customer_id);
    if (!c) throw new ApiError('not_found', 'No such customer');
    c.status = status;
    return { customer: c };
  });
}

// ── HTTP: check the key and signature, then answer ──────────────────────
function verify(req, raw) {
  const auth = req.headers.authorization || '';
  const a = Buffer.from(auth), b = Buffer.from(`Bearer ${KEY}`);
  if (a.length !== b.length || !crypto.timingSafeEqual(a, b)) return 'Wrong key';
  if (!CHECK_SIGNATURE) return null;
  const ts = String(req.headers['x-ck-timestamp'] || '');
  if (Math.abs(Date.now() / 1000 - Number(ts)) > 300) return 'Old or missing timestamp';
  const want = 'sha256=' + crypto.createHmac('sha256', KEY).update(`${ts}.${raw}`).digest('hex');
  const got = String(req.headers['x-ck-signature'] || '');
  if (want.length !== got.length || !crypto.timingSafeEqual(Buffer.from(want), Buffer.from(got))) return 'Bad signature';
  return null;
}

const send = (res, code, body) => {
  res.writeHead(code, { 'Content-Type': 'application/json' });
  res.end(JSON.stringify(body));
};

http.createServer((req, res) => {
  if (req.method !== 'POST') return send(res, 405, { ok: false, error: { code: 'method', message: 'Use POST' } });
  let raw = '';
  req.on('data', (c) => { raw += c; if (raw.length > 1e6) req.destroy(); });
  req.on('end', () => {
    const bad = verify(req, raw);
    if (bad) return send(res, 401, { ok: false, error: { code: 'unauthorized', message: bad } });
    let input;
    try { input = JSON.parse(raw || '{}'); } catch { return send(res, 400, { ok: false, error: { code: 'bad_json', message: 'Body is not JSON' } }); }
    const fn = actions[input.action];
    if (!fn) return send(res, 200, { ok: false, error: { code: 'unknown_action', message: `Not supported: ${input.action}` } });
    try {
      send(res, 200, { ok: true, data: fn(input) });
    } catch (e) {
      if (e instanceof ApiError) return send(res, 200, { ok: false, error: { code: e.code, message: e.message }, ...(e.data ? { data: e.data } : {}) });
      console.error(e);
      send(res, 500, { ok: false, error: { code: 'server_error', message: 'Something went wrong' } });
    }
  });
}).listen(PORT, () => console.log(`CommandKit Business API (demo) on http://127.0.0.1:${PORT}`));
