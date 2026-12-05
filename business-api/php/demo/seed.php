<?php
// Creates demo/demo.sqlite with a typical VTU schema (users + transactions) and a few rows,
// so commandkit-api.php can be tried without touching a real database.
//   php demo/seed.php
require __DIR__ . '/config.php';
@unlink(__DIR__ . '/demo.sqlite');
require __DIR__ . '/config.php';

$pdo->exec("CREATE TABLE users (id INTEGER PRIMARY KEY, first_name TEXT, last_name TEXT, username TEXT, phone TEXT, email TEXT,
            wallet_balance REAL, level TEXT, status TEXT, created_at TEXT)");
$pdo->exec("CREATE TABLE transactions (id INTEGER PRIMARY KEY, transref TEXT UNIQUE, user_id INTEGER, product_name TEXT, service TEXT,
            amount REAL, profit REAL, status TEXT, phone TEXT, api_response TEXT, date TEXT)");

$u = $pdo->prepare("INSERT INTO users VALUES (?,?,?,?,?,?,?,?,?,?)");
foreach ([
    [1, 'Musa', 'Bello', 'musa', '08167564907', 'musa@example.com', 1240, 'Subscriber', 'active', '2026-03-14 10:05:00'],
    [2, 'Ada', 'Okafor', 'ada', '08031234567', 'ada@example.com', 28500, 'Agent', 'active', '2026-05-02 08:40:00'],
] as $row) $u->execute($row);

// status uses the site's OWN values ('0' success, '1' failed, '2' pending, 'reversed'); ck_status() maps them
$t = $pdo->prepare("INSERT INTO transactions (transref, user_id, product_name, service, amount, profit, status, phone, api_response, date) VALUES (?,?,?,?,?,?,?,?,?,?)");
$ago = fn($m) => date('Y-m-d H:i:s', time() - $m * 60);
foreach ([
    ['DM-10001', 1, 'MTN SME 1GB', 'data', 285, 15, '0', '08167564907', '{"status":"successful"}', $ago(30)],
    ['DM-10002', 2, 'MTN SME 2GB', 'data', 570, 30, '1', '09118189710', '{"error":"Insufficient balance on provider wallet"}', $ago(55)],
    ['DM-10003', 2, 'GLO 1.5GB Gifting', 'data', 460, 20, '2', '08051112222', null, $ago(40)],
    ['DM-10006', 1, 'DSTV Padi', 'cable', 3600, 50, 'reversed', '7023456789', '{"error":"Invalid IUC"}', $ago(1500)],
] as $row) $t->execute($row);

$pdo->exec("CREATE TABLE commandkit_requests (k VARCHAR(64) PRIMARY KEY, result TEXT, at DATETIME)");
echo "Seeded demo/demo.sqlite\n";
