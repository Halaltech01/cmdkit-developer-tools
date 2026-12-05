<?php
declare(strict_types=1);

/**
 * A WhatsApp Flow data endpoint (the URL you set as the Flow's endpoint in WhatsApp Manager).
 *
 * Handles the four request types Meta sends:
 *   ping           health check from WhatsApp Manager → {"data": {"status": "active"}}
 *   INIT           the Flow opened                    → the first screen and its data
 *   data_exchange  the customer tapped a footer       → the next screen (or close the Flow)
 *   (error)        Meta reports a client-side error   → acknowledge it
 *
 * Environment:
 *   FLOW_PRIVATE_KEY_FILE   PEM private key whose public half you uploaded to Meta
 *   FLOW_PRIVATE_KEY_PASS   its passphrase, if any
 *   META_APP_SECRET         to check X-Hub-Signature-256 (recommended)
 *
 * The screens below are a small VTU example: choose a network and amount, then confirm.
 */
require __DIR__ . '/FlowCrypto.php';
require __DIR__ . '/Signature.php';

$raw = file_get_contents('php://input') ?: '';
$secret = getenv('META_APP_SECRET') ?: '';
if ($secret !== '' && !Signature::valid($raw, $_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? '', $secret)) {
    http_response_code(432); // Meta's code for "the request signature didn't match"
    exit;
}

$keyFile = getenv('FLOW_PRIVATE_KEY_FILE') ?: '';
try {
    [$req, $aesKey, $iv] = FlowCrypto::decryptRequest(json_decode($raw, true) ?: [], (string)@file_get_contents($keyFile), getenv('FLOW_PRIVATE_KEY_PASS') ?: '');
} catch (FlowDecryptError $e) {
    error_log('[flow] ' . $e->getMessage());
    http_response_code(421); // tells WhatsApp to re-fetch your public key and retry
    exit;
}

$response = handleFlow($req);
header('Content-Type: text/plain');           // the raw base64, not JSON
echo FlowCrypto::encryptResponse($response, $aesKey, $iv);

/** Your logic: decide the next screen from the request. */
function handleFlow(array $req): array
{
    $action = $req['action'] ?? '';
    if ($action === 'ping') return ['data' => ['status' => 'active']];
    if (isset($req['data']['error'])) return ['data' => ['acknowledged' => true]];

    $networks = [['id' => 'mtn', 'title' => 'MTN'], ['id' => 'glo', 'title' => 'GLO'], ['id' => 'airtel', 'title' => 'Airtel'], ['id' => '9mobile', 'title' => '9mobile']];
    if ($action === 'INIT') {
        return ['screen' => 'BUY', 'data' => ['networks' => $networks, 'error' => '']];
    }
    if ($action === 'data_exchange' && ($req['screen'] ?? '') === 'BUY') {
        $d = $req['data'] ?? [];
        $amount = (int)($d['amount'] ?? 0);
        $phone = preg_replace('/\D/', '', (string)($d['phone'] ?? ''));
        if ($amount < 50 || $amount > 50000) {
            return ['screen' => 'BUY', 'data' => ['networks' => $networks, 'error' => 'Enter an amount from ₦50 to ₦50,000']];
        }
        if (strlen($phone) !== 11) {
            return ['screen' => 'BUY', 'data' => ['networks' => $networks, 'error' => 'Enter an 11-digit phone number']];
        }
        return ['screen' => 'CONFIRM', 'data' => [
            'summary' => sprintf('₦%s %s airtime to %s', number_format($amount), strtoupper((string)$d['network']), $phone),
            'network' => (string)$d['network'], 'amount' => $amount, 'phone' => $phone,
        ]];
    }
    if ($action === 'data_exchange' && ($req['screen'] ?? '') === 'CONFIRM') {
        // Place the order with your own code here, then close the Flow.
        // The params come back to your webhook in the nfm_reply message.
        return ['screen' => 'SUCCESS', 'data' => ['extension_message_response' => ['params' => [
            'flow_token' => $req['flow_token'] ?? '',
            'order' => 'ORD-' . strtoupper(bin2hex(random_bytes(4))),
        ]]]];
    }
    return ['screen' => 'BUY', 'data' => ['networks' => $networks, 'error' => 'Something changed. Please start again.']];
}
