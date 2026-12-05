<?php
declare(strict_types=1);

/**
 * WhatsApp Cloud API webhook: the URL you set under WhatsApp → Configuration in your Meta app.
 *
 *   GET   Meta checks the URL once: answer hub.challenge when hub.verify_token matches.
 *   POST  Every message and status. Check X-Hub-Signature-256, answer 200 fast,
 *         then handle the events (Meta retries anything that doesn't get a 200).
 *
 * Environment:
 *   WA_VERIFY_TOKEN     any string; type the same one in the Meta app
 *   META_APP_SECRET     App settings → Basic → App secret
 *   WA_TOKEN            a system-user access token with whatsapp_business_messaging
 *   WA_PHONE_NUMBER_ID  the number's id (not the phone number itself)
 *
 * This example replies to "menu" with buttons and echoes everything else.
 */
require __DIR__ . '/Signature.php';
require __DIR__ . '/WebhookParser.php';
require __DIR__ . '/WhatsApp.php';

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $ok = ($_GET['hub_mode'] ?? '') === 'subscribe'   // PHP turns "hub.mode" into "hub_mode"
        && hash_equals((string)getenv('WA_VERIFY_TOKEN'), (string)($_GET['hub_verify_token'] ?? ''));
    http_response_code($ok ? 200 : 403);
    echo $ok ? (string)($_GET['hub_challenge'] ?? '') : 'Wrong verify token';
    exit;
}

$raw = file_get_contents('php://input') ?: '';
if (!Signature::valid($raw, $_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? '', (string)getenv('META_APP_SECRET'))) {
    http_response_code(401);
    exit;
}

// Answer Meta now; the work below continues after the response is sent (PHP-FPM).
http_response_code(200);
echo 'OK';
if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();

$wa = new WhatsApp((string)getenv('WA_PHONE_NUMBER_ID'), (string)getenv('WA_TOKEN'));
foreach (WebhookParser::events(json_decode($raw, true) ?: []) as $e) {
    try {
        handle($wa, $e);
    } catch (Throwable $t) {
        error_log('[webhook] ' . $t->getMessage());
    }
}

function handle(WhatsApp $wa, array $e): void
{
    if ($e['type'] === 'status') {
        if ($e['status'] === 'failed') error_log('[webhook] message ' . $e['id'] . ' failed: ' . implode('; ', $e['errors']));
        return;
    }
    $wa->markRead($e['id'], true); // blue ticks + "typing…"

    $text = strtolower(trim($e['text']));
    if ($e['type'] === 'text' && in_array($text, ['menu', 'hi', 'hello', 'start'], true)) {
        $wa->sendButtons($e['from'], 'Hi ' . ($e['name'] ?: 'there') . ' 👋 What would you like to do?', [
            'buy_data' => 'Buy data', 'balance' => 'My balance', 'help' => 'Talk to us',
        ]);
        return;
    }
    if ($e['type'] === 'button' || $e['type'] === 'list') {
        $wa->sendText($e['from'], "You chose *{$e['text']}* (id: {$e['reply_id']}).");
        return;
    }
    if ($e['type'] === 'flow') {
        $wa->sendText($e['from'], '✅ Got your order ' . ($e['flow']['order'] ?? '') . '. We’ll confirm in a moment.');
        return;
    }
    $wa->sendText($e['from'], 'Send *menu* to see what I can do.');
}
