#!/usr/bin/env node
// Test your CommandKit Business API before you connect it — the same checks
// the "Test" button on the Business Assistant page runs, plus an optional
// money round-trip that proves your idempotency works.
//
//   CK_API_KEY=your-key node ck-test.mjs https://yoursite.com/api/commandkit
//   CK_API_KEY=your-key node ck-test.mjs http://127.0.0.1:8787 --phone 08031234567
//   CK_API_KEY=your-key node ck-test.mjs http://127.0.0.1:8787 --write --customer 2
//
// --phone     a real customer's phone, so customer.find has someone to find
// --write     also credit ₦1 and debit it back (twice each, same key) on --customer
// --customer  the customer id used by --write
//
// Read-only by default: it never credits, refunds or changes anything unless you pass --write.
import crypto from 'node:crypto';

const args = process.argv.slice(2);
const url = args.find((a) => !a.startsWith('--') && !/^\d+$/.test(a) && /^https?:\/\//.test(a));
const opt = (name) => { const i = args.indexOf(name); return i >= 0 ? args[i + 1] : undefined; };
const KEY = process.env.CK_API_KEY || '';
if (!url || !KEY) {
  console.error('Usage: CK_API_KEY=your-key node ck-test.mjs <your API address> [--phone 080…] [--write --customer <id>]');
  process.exit(2);
}

const STATUSES = ['success', 'failed', 'pending', 'refunded'];
let failed = 0;
const line = (ok, action, msg) => {
  if (!ok) failed++;
  console.log(`${ok ? '\x1b[32m✓\x1b[0m' : '\x1b[31m✗\x1b[0m'} ${action.padEnd(26)} ${msg}`);
};

/** One signed request, exactly as CommandKit sends it. */
async function call(action, params = {}) {
  const body = JSON.stringify({ action, ...params, request_id: crypto.randomBytes(8).toString('hex') });
  const ts = String(Math.floor(Date.now() / 1000));
  const sig = 'sha256=' + crypto.createHmac('sha256', KEY).update(`${ts}.${body}`).digest('hex');
  let res;
  try {
    res = await fetch(url, {
      method: 'POST',
      redirect: 'manual',
      signal: AbortSignal.timeout(25000),
      headers: { 'Content-Type': 'application/json', Accept: 'application/json', Authorization: `Bearer ${KEY}`, 'X-CK-Timestamp': ts, 'X-CK-Signature': sig },
      body,
    });
  } catch (e) {
    return { ok: false, code: 'unreachable', message: `Couldn’t reach it: ${e.cause?.code || e.message}` };
  }
  if (res.status >= 300 && res.status < 400) return { ok: false, code: 'redirect', message: `It redirects (${res.status}) to ${res.headers.get('location')}. Use the final address.` };
  const text = await res.text();
  let j;
  try { j = JSON.parse(text); } catch { return { ok: false, code: 'bad_answer', message: `HTTP ${res.status}, not JSON: ${text.slice(0, 120)}` }; }
  if (res.status === 401 || res.status === 403) return { ok: false, code: 'bad_key', message: j?.error?.message || `HTTP ${res.status}` };
  if (typeof j?.ok !== 'boolean') return { ok: false, code: 'bad_answer', message: 'The answer has no "ok": true/false' };
  return j.ok ? { ok: true, data: j.data ?? {} } : { ok: false, code: j.error?.code || 'error', message: j.error?.message || 'No message' };
}

const isoOk = (s) => typeof s === 'string' && /^\d{4}-\d\d-\d\dT\d\d:\d\d(:\d\d)?([+-]\d\d:\d\d|Z)$/.test(s);
function checkTxn(t) {
  const miss = ['reference', 'product', 'amount', 'status', 'created_at'].filter((k) => t?.[k] === undefined || t?.[k] === null);
  if (miss.length) return `missing ${miss.join(', ')}`;
  if (typeof t.amount !== 'number') return 'amount must be a number, not text';
  if (!STATUSES.includes(t.status)) return `status "${t.status}" must be one of ${STATUSES.join(' / ')}`;
  if (!isoOk(t.created_at)) return `created_at "${t.created_at}" must be ISO 8601 with a time zone`;
  return null;
}
const week = () => {
  const to = new Date(), from = new Date(to.getTime() - 7 * 864e5);
  return { from: from.toISOString(), to: to.toISOString() };
};

// ── ping ───────────────────────────────────────────────────────────────
const ping = await call('ping');
if (!ping.ok) {
  line(false, 'ping', `${ping.code}: ${ping.message}`);
  process.exit(1);
}
const actions = new Set(Array.isArray(ping.data.actions) ? ping.data.actions : []);
line(actions.size > 0, 'ping', `${ping.data.name || '(no name)'} · ${ping.data.timezone || 'no timezone'} · ${actions.size} actions`);
for (const a of ['ping', 'customer.find', 'transaction.get']) if (!actions.has(a)) line(false, a, 'required, but not in ping’s actions list');

// ── read-only checks ───────────────────────────────────────────────────
let sampleRef = null;
if (actions.has('customer.find')) {
  const r = await call('customer.find', { q: opt('--phone') || '08000000000', transactions: 3 });
  if (!r.ok) line(false, 'customer.find', `${r.code}: ${r.message}`);
  else if (!Array.isArray(r.data.customers)) line(false, 'customer.find', 'data.customers must be a list (empty when nobody matches)');
  else {
    const c = r.data.customers[0];
    const bad = c && (typeof c.balance !== 'number' ? 'balance must be a number' : c.id === undefined ? 'customer has no id' : null);
    line(!bad, 'customer.find', bad || (c ? `found ${c.name || c.id}` : 'answers correctly (nobody with that number)'));
    sampleRef = c?.transactions?.[0]?.reference ?? null;
  }
}
if (actions.has('transactions.list')) {
  const r = await call('transactions.list', { ...week(), limit: 3 });
  if (!r.ok) line(false, 'transactions.list', `${r.code}: ${r.message}`);
  else if (!Array.isArray(r.data.transactions)) line(false, 'transactions.list', 'data.transactions must be a list');
  else {
    const bad = r.data.transactions.map(checkTxn).find(Boolean);
    line(!bad, 'transactions.list', bad || `${r.data.total ?? r.data.transactions.length} transaction(s) in the last 7 days`);
    sampleRef = sampleRef ?? r.data.transactions[0]?.reference ?? null;
  }
}
if (actions.has('transaction.get')) {
  const fake = await call('transaction.get', { reference: 'CK-TEST-NOT-REAL' });
  if (fake.ok) line(false, 'transaction.get', 'A made-up reference must answer ok:false with code not_found');
  else if (sampleRef) {
    const r = await call('transaction.get', { reference: sampleRef });
    const bad = !r.ok ? `${r.code}: ${r.message}` : checkTxn(r.data.transaction);
    line(!bad, 'transaction.get', bad || `${sampleRef} · ${r.data.transaction.status}`);
  } else line(true, 'transaction.get', 'answers not_found for a made-up reference (no real order to try)');
}
if (actions.has('sales.summary')) {
  const r = await call('sales.summary', week());
  const bad = !r.ok ? `${r.code}: ${r.message}` : ['sales', 'failed', 'pending'].find((k) => typeof r.data[k]?.count !== 'number') && 'sales / failed / pending must be {count, amount}';
  line(!bad, 'sales.summary', bad || `${r.data.sales.count} sales · ₦${r.data.sales.amount}${r.data.profit != null ? ` · profit ₦${r.data.profit}` : ''}`);
}
for (const [a, key, label] of [['plans.list', 'plans', 'plan(s)'], ['switches.list', 'switches', 'switch(es)'], ['providers.balances', 'providers', 'provider(s)'], ['blacklist.list', 'numbers', 'number(s) on the blacklist']]) {
  if (!actions.has(a)) continue;
  const r = await call(a, a.endsWith('.list') ? { q: '' } : {});
  const bad = !r.ok ? `${r.code}: ${r.message}` : !Array.isArray(r.data[key]) && `data.${key} must be a list`;
  line(!bad, a, bad || `${r.data[key].length} ${label}`);
}
for (const a of ['wallet.credit', 'wallet.debit', 'transaction.refund', 'transaction.mark_success', 'plan.update_price', 'plan.set_active', 'switch.set', 'customer.block', 'customer.unblock', 'customer.upgrade', 'blacklist.add', 'blacklist.remove']) {
  if (actions.has(a) && !args.includes('--write')) console.log(`  ${a.padEnd(26)} listed · not called (it would change something)`);
}

// ── --write: ₦1 in and out, each sent twice with the same key ──────────
if (args.includes('--write')) {
  const id = opt('--customer');
  if (!id) line(false, 'wallet', '--write needs --customer <id>');
  else if (!actions.has('wallet.credit') || !actions.has('wallet.debit')) line(false, 'wallet', 'wallet.credit and wallet.debit aren’t in ping’s actions list');
  else {
    const k = 'cktest-' + crypto.randomBytes(6).toString('hex');
    const c1 = await call('wallet.credit', { customer_id: id, amount: 1, note: 'ck-test', by: 'ck-test', idempotency_key: k + '-c' });
    const c2 = await call('wallet.credit', { customer_id: id, amount: 1, note: 'ck-test', by: 'ck-test', idempotency_key: k + '-c' });
    const same = c1.ok && c2.ok && c1.data.balance_after === c2.data.balance_after;
    line(same, 'wallet.credit', same ? `₦1 in once (balance ${c1.data.balance_after}), repeat key ignored` : `repeat key changed the balance: ${JSON.stringify([c1, c2])}`);
    const d1 = await call('wallet.debit', { customer_id: id, amount: 1, note: 'ck-test', by: 'ck-test', idempotency_key: k + '-d' });
    const d2 = await call('wallet.debit', { customer_id: id, amount: 1, note: 'ck-test', by: 'ck-test', idempotency_key: k + '-d' });
    const back = d1.ok && d2.ok && d1.data.balance_after === d2.data.balance_after && d1.data.balance_after === c1.data.balance_before;
    line(back, 'wallet.debit', back ? `₦1 back out once (balance ${d1.data.balance_after})` : `unexpected: ${JSON.stringify([d1, d2])}`);
    const big = await call('wallet.debit', { customer_id: id, amount: 1e12, note: 'ck-test', by: 'ck-test', idempotency_key: k + '-big' });
    line(!big.ok && big.code === 'insufficient_balance', 'wallet.debit (too much)', big.ok ? 'debited ₦1,000,000,000,000 — it should refuse' : `refused: ${big.code}`);
  }
}

console.log(failed ? `\n${failed} check(s) failed.` : '\nAll checks passed. Paste this address on your Business Assistant page.');
process.exit(failed ? 1 : 0);
