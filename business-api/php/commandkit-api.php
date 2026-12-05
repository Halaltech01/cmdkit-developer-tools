<?php
/* ==========================================================================
 *  commandkit-api.php — the CommandKit Business API, PHP example
 *
 *  Put this file anywhere on your website (for example /api/commandkit.php),
 *  connect it to YOUR OWN code (the TODO parts), then paste its address on
 *  your CommandKit Business Assistant page and tap Test.
 *
 *  Try it locally first (SQLite demo database, no MySQL needed):
 *    php demo/seed.php
 *    CK_API_KEY=your-test-key CK_CONFIG=demo/config.php php -S 127.0.0.1:8789 commandkit-api.php
 *    CK_API_KEY=your-test-key node ../tester/ck-test.mjs http://127.0.0.1:8789 --phone 08031234567
 *
 *  CommandKit never touches your database. It only calls this API, and your
 *  own code decides everything: your own refund logic, your own wallet
 *  ledger, your own receipts.
 *
 *  Every request from CommandKit:
 *    POST, JSON body {"action": "...", ...}
 *    Authorization: Bearer <your key>
 *    X-CK-Timestamp + X-CK-Signature: sha256=hmac_sha256("<timestamp>.<body>", key)
 *  Every answer:
 *    {"ok": true,  "data": {...}}
 *    {"ok": false, "error": {"code": "not_found", "message": "No such transaction"}}
 *
 *  Status values are always: success, failed, pending, refunded.
 *  Dates are ISO 8601 with your time zone, e.g. 2026-12-02T09:15:00+01:00.
 *  Amounts are numbers in naira (not text).
 *
 *  You don't need every action. Required: ping, customer.find, transaction.get.
 *  The actions that only have sample data answer "not_implemented" until you
 *  replace them with your own code — then add them to the list in ping.
 * ========================================================================== */

// From your Business Assistant page — keep it private. Prefer an environment variable / your .env.
define('CK_KEY', getenv('CK_API_KEY') ?: 'paste-your-key-here');
const CK_CHECK_SIGNATURE = true;    // also check X-CK-Signature (recommended)

header('Content-Type: application/json');
function ck_ok($data = []) { echo json_encode(['ok' => true, 'data' => $data]); exit; }
function ck_err($code, $message, $http = 200) { http_response_code($http); echo json_encode(['ok' => false, 'error' => ['code' => $code, 'message' => $message]]); exit; }

// ── 1. Is this really CommandKit? ───────────────────────────
$raw = file_get_contents('php://input');
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
if (strlen(CK_KEY) < 16 || !hash_equals('Bearer ' . CK_KEY, $auth)) ck_err('unauthorized', 'Wrong key', 401);
if (CK_CHECK_SIGNATURE) {
    $ts = $_SERVER['HTTP_X_CK_TIMESTAMP'] ?? '';
    $sig = $_SERVER['HTTP_X_CK_SIGNATURE'] ?? '';
    if (abs(time() - (int)$ts) > 300 || !hash_equals('sha256=' . hash_hmac('sha256', $ts . '.' . $raw, CK_KEY), $sig)) ck_err('unauthorized', 'Bad signature', 401);
}
$in = json_decode($raw, true) ?: [];
$action = $in['action'] ?? '';

// ── 2. Your database / your code ────────────────────────────
// TODO: use your site's own connection and functions here.
require_once getenv('CK_CONFIG') ?: __DIR__ . '/../config.php';   // e.g. gives you $pdo
// $pdo = new PDO('mysql:host=localhost;dbname=...', '...', '...');

// Turn one of YOUR transaction rows into the CommandKit shape.
function ck_txn($t, $withCustomer = false) {
    $x = [
        'reference'   => $t['transref'],                       // TODO: your reference column
        'product'     => $t['product_name'],                   // short name, e.g. "MTN 1GB SME 30 Days"
        'service'     => $t['service'],                        // data | airtime | cable | electricity | exam | funding
        'amount'      => (float)$t['amount'],                  // what the customer paid
        'profit'      => isset($t['profit']) ? (float)$t['profit'] : null,
        'status'      => ck_status($t['status']),              // success | failed | pending | refunded
        'recipient'   => $t['phone'] ?? null,                  // the number / meter / IUC it went to
        'customer_id' => $t['user_id'],
        'created_at'  => date(DATE_ATOM, strtotime($t['date'])),
        'provider_response' => $t['api_response'] ?? null,     // the provider's reply — shown when an order fails
    ];
    if ($withCustomer) $x['customer'] = ck_customer(ck_get_user($t['user_id']));
    return $x;
}
function ck_status($s) {  // TODO: map YOUR status values
    $map = ['0' => 'success', '1' => 'failed', '2' => 'pending', 'successful' => 'success', 'failed' => 'failed', 'processing' => 'pending', 'reversed' => 'refunded'];
    return $map[strtolower((string)$s)] ?? 'pending';
}
function ck_customer($u) {
    if (!$u) return null;
    return [
        'id' => $u['id'], 'name' => trim($u['first_name'] . ' ' . $u['last_name']),
        'phone' => $u['phone'], 'email' => $u['email'], 'username' => $u['username'] ?? null,
        'balance' => (float)$u['wallet_balance'], 'level' => $u['level'] ?? null,
        'status' => $u['status'] ?? 'active', 'joined_at' => date(DATE_ATOM, strtotime($u['created_at'])),
    ];
}
function ck_get_user($id) { global $pdo; $s = $pdo->prepare("SELECT * FROM users WHERE id = ?"); $s->execute([$id]); return $s->fetch(PDO::FETCH_ASSOC); }
function ck_user_txns($id, $n) { global $pdo; $n = max(0, min(20, (int)$n)); if (!$n) return [];
    $s = $pdo->prepare("SELECT * FROM transactions WHERE user_id = ? ORDER BY id DESC LIMIT $n"); $s->execute([$id]); return array_map('ck_txn', $s->fetchAll(PDO::FETCH_ASSOC)); }

// The same idempotency_key twice must not move money twice.
function ck_seen($key) { global $pdo;
    $pdo->exec("CREATE TABLE IF NOT EXISTS commandkit_requests (k VARCHAR(64) PRIMARY KEY, result TEXT, at DATETIME)");
    $s = $pdo->prepare("SELECT result FROM commandkit_requests WHERE k = ?"); $s->execute([$key]); $r = $s->fetchColumn();
    return $r === false ? null : json_decode($r, true); }
function ck_remember($key, $result) { global $pdo;
    try { $pdo->prepare("INSERT INTO commandkit_requests (k, result, at) VALUES (?, ?, ?)")->execute([$key, json_encode($result), date('Y-m-d H:i:s')]); }
    catch (PDOException $e) { /* already saved by a parallel request with the same key */ } }

// ── 3. The actions ──────────────────────────────────────────
switch ($action) {

    case 'ping':
        ck_ok([
            'name' => 'My VTU Website', 'timezone' => 'Africa/Lagos', 'version' => '1.0',
            // List ONLY what you've built. Add each one here after you've finished its case below:
            //   'sales.summary', 'wallet.credit', 'wallet.debit', 'transaction.refund', 'transaction.mark_success',
            //   'plans.list', 'plan.update_price', 'plan.set_active', 'switches.list', 'switch.set', 'providers.balances',
            //   'customer.block', 'customer.unblock', 'customer.upgrade', 'blacklist.add', 'blacklist.remove', 'blacklist.list'
            'actions' => ['ping', 'customer.find', 'customer.get', 'transaction.get', 'transactions.list'],
            // Your customer levels, exactly as you name them (used by customer.upgrade):
            'levels' => ['Subscriber', 'Agent', 'Vendor'],
        ]);

    case 'customer.find':    // {q: phone | email | username, transactions: n}
        $q = trim($in['q'] ?? '');
        $digits = preg_replace('/\D/', '', $q);
        $phone = strlen($digits) >= 10 ? '0' . substr($digits, -10) : null;
        $s = $pdo->prepare("SELECT * FROM users WHERE phone = ? OR email = ? OR username = ? LIMIT 5");
        $s->execute([$phone ?? $q, $q, $q]);
        $out = [];
        foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $u) { $c = ck_customer($u); $c['transactions'] = ck_user_txns($u['id'], $in['transactions'] ?? 3); $out[] = $c; }
        ck_ok(['customers' => $out]);   // empty list when nobody matches

    case 'customer.get':     // {id, transactions: n}
        $u = ck_get_user($in['id'] ?? 0);
        if (!$u) ck_err('not_found', 'No such customer');
        $c = ck_customer($u); $c['transactions'] = ck_user_txns($u['id'], $in['transactions'] ?? 3);
        ck_ok(['customer' => $c]);

    case 'transaction.get':  // {reference}
        $s = $pdo->prepare("SELECT * FROM transactions WHERE transref = ?"); $s->execute([$in['reference'] ?? '']);
        $t = $s->fetch(PDO::FETCH_ASSOC);
        if (!$t) ck_err('not_found', 'No such transaction');
        ck_ok(['transaction' => ck_txn($t, true)]);

    case 'transactions.list': // {status?, from, to, limit}  → newest first, and the total count
        $w = 'date >= ? AND date < ?'; $p = [date('Y-m-d H:i:s', strtotime($in['from'])), date('Y-m-d H:i:s', strtotime($in['to']))];
        if (!empty($in['status'])) {   // success / failed / pending / refunded → YOUR status values
            $yours = array_keys(array_filter(['0' => 'success', '1' => 'failed', '2' => 'pending', 'reversed' => 'refunded'], fn($v) => $v === $in['status']));
            $w .= ' AND status IN (' . (implode(',', array_fill(0, count($yours), '?')) ?: 'NULL') . ')'; $p = array_merge($p, $yours);
        }
        $limit = max(1, min(500, (int)($in['limit'] ?? 20)));
        $total = $pdo->prepare("SELECT COUNT(*) FROM transactions WHERE $w"); $total->execute($p);
        $s = $pdo->prepare("SELECT * FROM transactions WHERE $w ORDER BY id DESC LIMIT $limit"); $s->execute($p);
        ck_ok(['total' => (int)$total->fetchColumn(), 'transactions' => array_map('ck_txn', $s->fetchAll(PDO::FETCH_ASSOC))]);

    case 'sales.summary':    // {from, to}
        ck_err('not_implemented', 'Not built yet');   // TODO: delete this line once the code below is yours
        // TODO: count from YOUR tables. Leave wallet funding out of sales; put it in "funding".
        ck_ok([
            'sales'    => ['count' => 47, 'amount' => 25876.55],   // successful purchases
            'failed'   => ['count' => 6,  'amount' => 1568.50],
            'pending'  => ['count' => 1,  'amount' => 450],
            'refunded' => ['count' => 2,  'amount' => 700],
            'funding'  => ['count' => 36, 'amount' => 20594.22],
            'profit'   => 3420.00,                                  // null if you don't track it
            'new_customers' => 1,
            'top_products' => [['product' => 'MTN 1GB SME 30 Days', 'count' => 5, 'amount' => 2300, 'profit' => 150]],
        ]);

    case 'wallet.credit':    // {customer_id, amount, note, idempotency_key, by}
    case 'wallet.debit':
        ck_err('not_implemented', 'Not built yet');   // TODO: delete this line once the code below is yours
        if ($done = ck_seen($in['idempotency_key'] ?? '')) ck_ok($done);
        // TODO: call YOUR OWN wallet function so your ledger / history / notifications all happen as usual.
        // $r = yourWallet->credit($in['customer_id'], $in['amount'], 'CommandKit: ' . $in['note'] . ' by ' . $in['by']);
        // For a debit with too little money: ck_err('insufficient_balance', 'Not enough balance') — add data.balance if you like.
        $result = ['balance_before' => 1240.00, 'balance_after' => 6240.00];
        ck_remember($in['idempotency_key'], $result);
        ck_ok($result);

    case 'transaction.refund':        // {reference, idempotency_key, by}
        ck_err('not_implemented', 'Not built yet');   // TODO: delete this line once the code below is yours
        if ($done = ck_seen($in['idempotency_key'] ?? '')) ck_ok($done);
        // TODO: YOUR refund logic. Already refunded? ck_err('already_refunded', 'This order was already refunded');
        $result = ['transaction' => null, 'balance_after' => 6800.00];
        ck_remember($in['idempotency_key'], $result);
        ck_ok($result);

    case 'transaction.mark_success':  // {reference, idempotency_key, by}
        ck_err('not_implemented', 'Not built yet');   // TODO: delete this line once the code below is yours
        // TODO: YOUR logic for marking an order delivered
        ck_ok(['transaction' => null]);

    case 'plans.list':        // {q}  → plans whose name / network / type match the words in q
        ck_err('not_implemented', 'Not built yet');   // TODO: delete this line once the code below is yours
        // prices: one entry per customer level, named the way you'll type them on WhatsApp
        ck_ok(['plans' => [['id' => 7, 'name' => '1GB', 'network' => 'MTN', 'type' => 'SME', 'prices' => ['user' => 285, 'agent' => 275, 'vendor' => 270], 'active' => true]]]);

    case 'plan.update_price': // {id, level, price}
        ck_err('not_implemented', 'Not built yet');   // TODO: delete this line once the code below is yours
        ck_ok(['old_price' => 285, 'new_price' => (float)$in['price']]);

    case 'plan.set_active':   // {ids: [...], active: true|false}
        ck_err('not_implemented', 'Not built yet');   // TODO: delete this line once the code below is yours
        ck_ok(['changed' => count($in['ids'] ?? [])]);

    case 'switches.list':     // services, networks and data types that can be turned on/off
        ck_err('not_implemented', 'Not built yet');   // TODO: delete this line once the code below is yours
        ck_ok(['switches' => [
            ['id' => 'mtn-sme', 'service' => 'Data', 'network' => 'MTN', 'type' => 'SME', 'on' => true],
            ['id' => 'mtn-gifting', 'service' => 'Data', 'network' => 'MTN', 'type' => 'Gifting', 'on' => true],
            ['id' => 'glo-airtime', 'service' => 'Airtime', 'network' => 'GLO', 'type' => 'VTU', 'on' => true],
            ['id' => 'dstv', 'service' => 'Cable TV', 'network' => 'DSTV', 'type' => '', 'on' => true],
        ]]);

    case 'switch.set':        // {ids: [...], on: true|false}
        ck_err('not_implemented', 'Not built yet');   // TODO: delete this line once the code below is yours
        ck_ok(['changed' => count($in['ids'] ?? []), 'ids' => $in['ids'] ?? []]);

    case 'providers.balances':
        ck_err('not_implemented', 'Not built yet');   // TODO: delete this line once the code below is yours
        ck_ok(['providers' => [['name' => 'Husmodata', 'balance' => 412000.50, 'low_at' => 50000]]]);

    case 'customer.block':    // {customer_id, reason, idempotency_key, by}
    case 'customer.unblock':  // {customer_id, idempotency_key, by}
        ck_err('not_implemented', 'Not built yet');   // TODO: delete this line once the code below is yours
        if ($done = ck_seen($in['idempotency_key'] ?? '')) ck_ok($done);
        // TODO: YOUR block logic. A blocked customer can't log in or buy; also end their open sessions.
        // Send "status": "blocked" for blocked customers everywhere you return a customer.
        // $pdo->prepare("UPDATE users SET status = ? WHERE id = ?")->execute([$action === 'customer.block' ? 'blocked' : 'active', $in['customer_id']]);
        $result = ['customer' => ck_customer(ck_get_user($in['customer_id']))];
        ck_remember($in['idempotency_key'], $result);
        ck_ok($result);

    case 'customer.upgrade':  // {customer_id, level (one of the names in ping "levels"), idempotency_key, by}
        ck_err('not_implemented', 'Not built yet');   // TODO: delete this line once the code below is yours
        if ($done = ck_seen($in['idempotency_key'] ?? '')) ck_ok($done);
        // TODO: YOUR level change (and any upgrade fee or rule you have).
        // Refuse with your own reason, e.g. ck_err('not_allowed', 'Vendors need ₦5,000 in their wallet');
        $result = ['old_level' => 'Subscriber', 'new_level' => $in['level']];
        ck_remember($in['idempotency_key'], $result);
        ck_ok($result);

    case 'blacklist.add':     // {number: "08031234567", service: null | data | airtime | cable | electricity | exam, reason, idempotency_key, by}
    case 'blacklist.remove':  // {number, idempotency_key, by}
        ck_err('not_implemented', 'Not built yet');   // TODO: delete this line once the code below is yours
        if ($done = ck_seen($in['idempotency_key'] ?? '')) ck_ok($done);
        // TODO: save it in YOUR blacklist, and make your buy endpoints refuse that number
        // (for the service given, or for everything when service is null).
        // Removing a number that isn't there: ck_err('not_found', 'That number isn’t on the blacklist');
        $result = ['number' => $in['number']];
        ck_remember($in['idempotency_key'], $result);
        ck_ok($result);

    case 'blacklist.list':    // {q}  → newest first
        ck_err('not_implemented', 'Not built yet');   // TODO: delete this line once the code below is yours
        ck_ok(['total' => 1, 'numbers' => [
            ['number' => '08035551234', 'service' => 'data', 'reason' => 'fraud', 'by' => 'Owner', 'added_at' => date(DATE_ATOM)],
        ]]);

    default:
        ck_err('unknown_action', 'Not supported: ' . $action);
}
