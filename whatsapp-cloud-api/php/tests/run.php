<?php
declare(strict_types=1);
// php tests/run.php — no PHPUnit needed. Uses the openssl command line to play Meta's side.

require __DIR__ . '/../FlowCrypto.php';
require __DIR__ . '/../Signature.php';
require __DIR__ . '/../WebhookParser.php';
require __DIR__ . '/../WhatsApp.php';

$pass = 0; $fail = 0;
function check(string $name, bool $ok, $detail = null): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "✓ $name\n"; return; }
    $fail++; echo "✗ $name\n" . ($detail !== null ? '  ' . json_encode($detail, JSON_UNESCAPED_UNICODE) . "\n" : '');
}

// ── Flow encryption, with Meta's side done by `openssl pkeyutl` (RSA-OAEP-SHA256) ──
$dir = sys_get_temp_dir() . '/flowtest-' . bin2hex(random_bytes(4));
mkdir($dir);
$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
openssl_pkey_export($key, $pem);
file_put_contents("$dir/private.pem", $pem);
file_put_contents("$dir/public.pem", openssl_pkey_get_details($key)['key']);

/** Build a request exactly like WhatsApp does. */
function metaRequest(string $dir, array $payload, string $publicPem = 'public.pem'): array {
    $aes = random_bytes(16); $iv = random_bytes(16);
    file_put_contents("$dir/aes.bin", $aes);
    exec(sprintf('openssl pkeyutl -encrypt -pubin -inkey %s -in %s -out %s -pkeyopt rsa_padding_mode:oaep -pkeyopt rsa_oaep_md:sha256 -pkeyopt rsa_mgf1_md:sha256 2>&1',
        escapeshellarg("$dir/$publicPem"), escapeshellarg("$dir/aes.bin"), escapeshellarg("$dir/key.enc")), $o, $code);
    if ($code !== 0) throw new RuntimeException('openssl failed: ' . implode("\n", $o));
    $tag = '';
    $cipher = openssl_encrypt(json_encode($payload), 'aes-128-gcm', $aes, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
    return [[
        'encrypted_aes_key' => base64_encode(file_get_contents("$dir/key.enc")),
        'encrypted_flow_data' => base64_encode($cipher . $tag),
        'initial_vector' => base64_encode($iv),
    ], $aes, $iv];
}

[$body, $aes, $iv] = metaRequest($dir, ['version' => '3.0', 'action' => 'ping']);
[$req, $gotKey, $gotIv] = FlowCrypto::decryptRequest($body, $pem);
check('decrypts a request encrypted with RSA-OAEP-SHA256 + AES-128-GCM', $req['action'] === 'ping' && $gotKey === $aes && $gotIv === $iv, $req);

$out = base64_decode(FlowCrypto::encryptResponse(['data' => ['status' => 'active']], $gotKey, $gotIv));
$plain = openssl_decrypt(substr($out, 0, -16), 'aes-128-gcm', $aes, OPENSSL_RAW_DATA, FlowCrypto::flip($iv), substr($out, -16));
check('the response decrypts with the flipped IV (as WhatsApp does it)', json_decode((string)$plain, true) === ['data' => ['status' => 'active']], $plain);
check('flip() inverts every bit', FlowCrypto::flip("\x00\xff\x0f") === "\xff\x00\xf0");

$other = openssl_pkey_new(['private_key_bits' => 2048]);
file_put_contents("$dir/other.pem", openssl_pkey_get_details($other)['key']);
[$wrong] = metaRequest($dir, ['action' => 'ping'], 'other.pem');
try { FlowCrypto::decryptRequest($wrong, $pem); check('a request for another key is refused', false); }
catch (FlowDecryptError $e) { check('a request for another key is refused (→ HTTP 421)', str_contains($e->getMessage(), 'doesn’t match'), $e->getMessage()); }

$tampered = $body; $d = base64_decode($tampered['encrypted_flow_data']); $d[0] = chr(ord($d[0]) ^ 1);
$tampered['encrypted_flow_data'] = base64_encode($d);
try { FlowCrypto::decryptRequest($tampered, $pem); check('tampered data is refused', false); }
catch (FlowDecryptError $e) { check('tampered data is refused (GCM tag)', true); }

// The endpoint itself, over HTTP: ping, INIT, a validation error, then the confirm screen
$port = 8790 + random_int(0, 50);
$secret = 'test-app-secret';
$env = ['FLOW_PRIVATE_KEY_FILE' => "$dir/private.pem", 'META_APP_SECRET' => $secret, 'PATH' => getenv('PATH')];
$proc = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", __DIR__ . '/../flow-endpoint.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, $env);
usleep(400000);
$post = function (array $payload, ?string $sig = null) use ($dir, $port, $secret) {
    [$b, $aes, $iv] = metaRequest($dir, $payload);
    $raw = json_encode($b);
    $ctx = stream_context_create(['http' => ['method' => 'POST', 'ignore_errors' => true, 'content' => $raw,
        'header' => "Content-Type: application/json\r\nX-Hub-Signature-256: " . ($sig ?? 'sha256=' . hash_hmac('sha256', $raw, $secret))]]);
    $res = file_get_contents("http://127.0.0.1:$port/", false, $ctx);
    $code = (int)explode(' ', $http_response_header[0])[1];
    if ($code !== 200) return ['http' => $code];
    $o = base64_decode((string)$res);
    return json_decode((string)openssl_decrypt(substr($o, 0, -16), 'aes-128-gcm', $aes, OPENSSL_RAW_DATA, FlowCrypto::flip($iv), substr($o, -16)), true);
};
check('endpoint: ping → active', ($post(['action' => 'ping'])['data']['status'] ?? '') === 'active');
check('endpoint: wrong signature → 432', ($post(['action' => 'ping'], 'sha256=00')['http'] ?? 0) === 432);
$r = $post(['action' => 'INIT', 'flow_token' => 't1']);
check('endpoint: INIT → BUY screen with networks', ($r['screen'] ?? '') === 'BUY' && count($r['data']['networks']) === 4, $r);
$r = $post(['action' => 'data_exchange', 'screen' => 'BUY', 'flow_token' => 't1', 'data' => ['network' => 'mtn', 'amount' => 10, 'phone' => '08031234567']]);
check('endpoint: bad amount → stays on BUY with an error', ($r['screen'] ?? '') === 'BUY' && str_contains($r['data']['error'], '₦50'), $r);
$r = $post(['action' => 'data_exchange', 'screen' => 'BUY', 'flow_token' => 't1', 'data' => ['network' => 'mtn', 'amount' => 500, 'phone' => '0803 123 4567']]);
check('endpoint: valid → CONFIRM summary', ($r['data']['summary'] ?? '') === '₦500 MTN airtime to 08031234567', $r);
proc_terminate($proc);
array_map('unlink', glob("$dir/*")); rmdir($dir);

// ── Signatures ──
check('signature: valid', Signature::valid('{"a":1}', 'sha256=' . hash_hmac('sha256', '{"a":1}', 's'), 's'));
check('signature: body changed → invalid', !Signature::valid('{"a":2}', 'sha256=' . hash_hmac('sha256', '{"a":1}', 's'), 's'));
check('signature: no secret configured → invalid', !Signature::valid('x', 'sha256=' . hash_hmac('sha256', 'x', ''), ''));

// ── Webhook parsing ──
$wrap = fn(array $value) => ['object' => 'whatsapp_business_account', 'entry' => [['changes' => [['field' => 'messages', 'value' => $value + ['metadata' => ['phone_number_id' => '1234']]]]]]];
$ev = WebhookParser::events($wrap(['contacts' => [['wa_id' => '2348031234567', 'profile' => ['name' => 'Ada']]], 'messages' => [
    ['from' => '2348031234567', 'id' => 'wamid.1', 'timestamp' => '1764900000', 'type' => 'text', 'text' => ['body' => 'menu']],
    ['from' => '2348031234567', 'id' => 'wamid.2', 'type' => 'interactive', 'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => 'buy_data', 'title' => 'Buy data']]],
    ['from' => '2348031234567', 'id' => 'wamid.3', 'type' => 'interactive', 'interactive' => ['type' => 'list_reply', 'list_reply' => ['id' => 'plan:7', 'title' => 'MTN 1GB']]],
    ['from' => '2348031234567', 'id' => 'wamid.4', 'type' => 'interactive', 'interactive' => ['type' => 'nfm_reply', 'nfm_reply' => ['response_json' => '{"order":"ORD-1","flow_token":"t1"}', 'body' => 'Sent']]],
    ['from' => '2348031234567', 'id' => 'wamid.5', 'type' => 'image', 'image' => ['id' => 'media-9', 'mime_type' => 'image/jpeg', 'caption' => 'receipt']],
]]));
check('webhook: text with the sender’s name', $ev[0]['type'] === 'text' && $ev[0]['text'] === 'menu' && $ev[0]['name'] === 'Ada' && $ev[0]['phone_number_id'] === '1234', $ev[0]);
check('webhook: button reply id', $ev[1]['type'] === 'button' && $ev[1]['reply_id'] === 'buy_data');
check('webhook: list reply id', $ev[2]['type'] === 'list' && $ev[2]['reply_id'] === 'plan:7');
check('webhook: Flow response decoded', $ev[3]['type'] === 'flow' && $ev[3]['flow']['order'] === 'ORD-1');
check('webhook: media with caption', $ev[4]['type'] === 'media' && $ev[4]['media']['id'] === 'media-9' && $ev[4]['text'] === 'receipt');
$st = WebhookParser::events($wrap(['statuses' => [['id' => 'wamid.9', 'status' => 'failed', 'recipient_id' => '234', 'timestamp' => '1',
    'errors' => [['code' => 131026, 'title' => 'Message undeliverable', 'error_data' => ['details' => 'Receiver is incapable of receiving this message']]]]]]));
check('webhook: failed status with Meta’s reason', $st[0]['type'] === 'status' && str_contains($st[0]['errors'][0], '131026 Message undeliverable: Receiver'), $st);

// ── Message builders: the limits that make Meta reject a whole message ──
$long = str_repeat('Data plan 😀 ', 500);
$p = WhatsApp::textPayload('+234 803 123 4567', $long);
check('text: cut on a character boundary, still valid JSON', json_encode($p) !== false && mb_strlen($p['text']['body']) <= 4096 && str_ends_with($p['text']['body'], '…') && $p['to'] === '2348031234567');
$b = WhatsApp::buttonsPayload('234', 'Pick one', ['a' => 'Buy data for my phone today', 'a2' => 'Balance', 'a3' => 'Help', 'a4' => 'Fourth']);
check('buttons: at most 3, titles ≤ 20 characters', count($b['interactive']['action']['buttons']) === 3 && mb_strlen($b['interactive']['action']['buttons'][0]['reply']['title']) === 20);
$rows = [];
for ($i = 0; $i < 14; $i++) $rows[] = ['id' => 'r' . ($i % 12), 'title' => $i === 3 ? '' : "Row $i with a very long title here", 'description' => str_repeat('d', 100)];
$l = WhatsApp::listPayload('234', 'Choose', 'Plans', [['title' => 'Plans', 'rows' => $rows]]);
$lr = $l['interactive']['action']['sections'][0]['rows'];
check('list: ≤ 10 rows, unique ids, no empty titles, descriptions ≤ 72',
    count($lr) === 10 && count(array_unique(array_column($lr, 'id'))) === 10 && !in_array('', array_column($lr, 'title'), true)
    && max(array_map(fn($r) => mb_strlen($r['description']), $lr)) <= 72 && max(array_map(fn($r) => mb_strlen($r['title']), $lr)) <= 24);
check('cut(): never splits an emoji', mb_check_encoding(WhatsApp::cut('ab😀', 4), 'UTF-8') && WhatsApp::cut('ab😀', 4) === 'ab');
$broken = substr('Hello 😀', 0, 8); // a byte-cut emoji from somewhere else
check('broken UTF-8 is repaired before sending', json_encode(WhatsApp::textPayload('1', $broken)) !== false);
$sent = null;
$wa = new WhatsApp('555', 'token', 'v21.0', function ($url, $payload) use (&$sent) { $sent = [$url, $payload]; return ['messages' => [['id' => 'wamid.X']]]; });
$wa->sendTemplate('2348031234567', 'order_update', 'en', ['Ada', 'ORD-1']);
check('template with body parameters, sent to the right URL', $sent[0] === 'https://graph.facebook.com/v21.0/555/messages'
    && $sent[1]['template']['components'][0]['parameters'][1]['text'] === 'ORD-1');
try { WhatsApp::ctaUrlPayload('1', 'x', 'Open', 'javascript:alert(1)'); check('cta_url: refuses non-http links', false); }
catch (InvalidArgumentException) { check('cta_url: refuses non-http links', true); }

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
