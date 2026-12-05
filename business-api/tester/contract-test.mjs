#!/usr/bin/env node
// Contract test: runs every action (including the ones that change data) against a
// FRESH demo server and checks the answers. Used in CI for the Node and Python demos.
// Never point it at a real website: it refunds, blocks and changes prices.
//
//   CK_API_KEY=… node contract-test.mjs http://127.0.0.1:8787
import crypto from 'node:crypto';
import assert from 'node:assert/strict';

const url = process.argv[2];
const KEY = process.env.CK_API_KEY;
let n = 0;

async function call(action, params = {}) {
  const body = JSON.stringify({ action, ...params, request_id: crypto.randomBytes(8).toString('hex') });
  const ts = String(Math.floor(Date.now() / 1000));
  const sig = 'sha256=' + crypto.createHmac('sha256', KEY).update(`${ts}.${body}`).digest('hex');
  const res = await fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json', Authorization: `Bearer ${KEY}`, 'X-CK-Timestamp': ts, 'X-CK-Signature': sig }, body });
  return { status: res.status, ...(await res.json()) };
}
const key = () => crypto.randomBytes(8).toString('hex');
async function check(name, fn) {
  try { await fn(); n++; console.log(`✓ ${name}`); } catch (e) { console.error(`✗ ${name}\n  ${e.message}`); process.exitCode = 1; }
}
const week = { from: new Date(Date.now() - 7 * 864e5).toISOString(), to: new Date(Date.now() + 60e3).toISOString() };

await check('a tampered body fails the signature check', async () => {
  const body = JSON.stringify({ action: 'ping' });
  const ts = String(Math.floor(Date.now() / 1000));
  const sig = 'sha256=' + crypto.createHmac('sha256', KEY).update(`${ts}.${body}`).digest('hex');
  const res = await fetch(url, { method: 'POST', headers: { Authorization: `Bearer ${KEY}`, 'X-CK-Timestamp': ts, 'X-CK-Signature': sig }, body: body.replace('ping', 'ping ') });
  assert.equal(res.status, 401);
});
await check('ping lists all 22 actions and the levels', async () => {
  const r = await call('ping');
  assert.equal(r.data.actions.length, 22);
  assert.deepEqual(r.data.levels, ['Subscriber', 'Agent', 'Vendor']);
});
await check('unknown action → unknown_action', async () => assert.equal((await call('nope')).error.code, 'unknown_action'));
await check('customer.find by +234 number, email and username', async () => {
  for (const q of ['+234 803 123 4567', 'ada@example.com', 'ada']) assert.equal((await call('customer.find', { q })).data.customers[0].id, 2);
  assert.deepEqual((await call('customer.find', { q: '08000000000' })).data.customers, []);
});
await check('customer.get with recent transactions', async () => {
  const r = await call('customer.get', { id: 1, transactions: 2 });
  assert.equal(r.data.customer.transactions.length, 2);
  assert.equal((await call('customer.get', { id: 999 })).error.code, 'not_found');
});
await check('transaction.get includes the customer and provider reply', async () => {
  const t = (await call('transaction.get', { reference: 'DM-10002' })).data.transaction;
  assert.equal(t.status, 'failed');
  assert.equal(t.customer.name, 'Ada Okafor');
  assert.match(t.provider_response, /Insufficient/);
});
await check('transactions.list filters by status, newest first', async () => {
  const r = await call('transactions.list', { ...week, status: 'pending', limit: 10 });
  assert.equal(r.data.total, 1);
  assert.equal(r.data.transactions[0].reference, 'DM-10003');
});
await check('sales.summary counts sales, failures, funding and profit', async () => {
  const d = (await call('sales.summary', week)).data;
  assert.equal(d.sales.count, 2);
  assert.equal(d.failed.count, 1);
  assert.equal(d.funding.amount, 5000);
  assert.equal(d.profit, 25);
  assert.equal(d.top_products.length, 2);
});
await check('wallet.credit: the same key twice credits once', async () => {
  const k = key();
  const a = await call('wallet.credit', { customer_id: 1, amount: 500, idempotency_key: k });
  const b = await call('wallet.credit', { customer_id: 1, amount: 500, idempotency_key: k });
  assert.equal(a.data.balance_after, 1740);
  assert.deepEqual(a.data, b.data);
});
await check('wallet.debit refuses more than the balance', async () => {
  const r = await call('wallet.debit', { customer_id: 3, amount: 100, idempotency_key: key() });
  assert.equal(r.error.code, 'insufficient_balance');
  assert.equal(r.data.balance, 0);
});
await check('transaction.refund, then already_refunded', async () => {
  const r = await call('transaction.refund', { reference: 'DM-10002', idempotency_key: key() });
  assert.equal(r.data.transaction.status, 'refunded');
  assert.equal(r.data.balance_after, 29070);
  assert.equal((await call('transaction.refund', { reference: 'DM-10002', idempotency_key: key() })).error.code, 'already_refunded');
});
await check('transaction.mark_success', async () => {
  assert.equal((await call('transaction.mark_success', { reference: 'DM-10003', idempotency_key: key() })).data.transaction.status, 'success');
});
await check('plans.list, plan.update_price, plan.set_active', async () => {
  assert.equal((await call('plans.list', { q: 'mtn sme' })).data.plans.length, 2);
  assert.deepEqual((await call('plan.update_price', { id: 7, level: 'agent', price: 278 })).data, { old_price: 275, new_price: 278 });
  assert.equal((await call('plan.update_price', { id: 7, level: 'boss', price: 1 })).error.code, 'bad_level');
  assert.equal((await call('plan.set_active', { ids: [7, 8], active: false })).data.changed, 2);
});
await check('switches.list and switch.set', async () => {
  assert.equal((await call('switch.set', { ids: ['mtn-sme'], on: false })).data.changed, 1);
  assert.equal((await call('switches.list')).data.switches.find((s) => s.id === 'mtn-sme').on, false);
});
await check('providers.balances', async () => assert.equal((await call('providers.balances')).data.providers[0].low_at, 50000));
await check('customer.block / unblock', async () => {
  assert.equal((await call('customer.block', { customer_id: 1, reason: 'test', idempotency_key: key() })).data.customer.status, 'blocked');
  assert.equal((await call('customer.unblock', { customer_id: 1, idempotency_key: key() })).data.customer.status, 'active');
});
await check('customer.upgrade, and the site’s own refusal', async () => {
  assert.deepEqual((await call('customer.upgrade', { customer_id: 1, level: 'agent', idempotency_key: key() })).data, { old_level: 'Subscriber', new_level: 'Agent' });
  assert.equal((await call('customer.upgrade', { customer_id: 3, level: 'Vendor', idempotency_key: key() })).error.code, 'not_allowed');
});
await check('blacklist add → list → remove', async () => {
  assert.equal((await call('blacklist.add', { number: '+234 803 555 1234', service: 'data', reason: 'fraud', idempotency_key: key() })).data.number, '08035551234');
  const l = (await call('blacklist.list', { q: '' })).data;
  assert.equal(l.total, 1);
  assert.equal(l.numbers[0].service, 'data');
  assert.equal((await call('blacklist.remove', { number: '08035551234', idempotency_key: key() })).ok, true);
  assert.equal((await call('blacklist.remove', { number: '08035551234', idempotency_key: key() })).error.code, 'not_found');
});

console.log(process.exitCode ? 'Some checks failed.' : `All ${n} contract checks passed.`);
