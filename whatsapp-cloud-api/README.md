# WhatsApp Cloud API — PHP examples

Small, dependency-free pieces that CommandKit is built from, cleaned up to stand on their own.

| File | What it does |
|---|---|
| [`webhook.php`](php/webhook.php) | Webhook endpoint: the `hub.challenge` check, the `X-Hub-Signature-256` check, a fast 200, then a reply. |
| [`WebhookParser.php`](php/WebhookParser.php) | Turns Meta's nested payload into flat events: text, button and list replies, Flow responses, media, location, reactions, and delivery statuses with Meta's error reason. |
| [`WhatsApp.php`](php/WhatsApp.php) | Sends text, reply buttons, lists, CTA URL buttons and templates, plus read receipts with the typing indicator. It enforces Meta's field limits first (see below). |
| [`FlowCrypto.php`](php/FlowCrypto.php) | WhatsApp Flows encryption: RSA-OAEP-**SHA256** + AES-128-GCM in, flipped-IV AES-GCM out. |
| [`flow-endpoint.php`](php/flow-endpoint.php) | A working Flow data endpoint (`ping`, `INIT`, `data_exchange`, error notifications) for a small airtime purchase. |
| [`tests/run.php`](php/tests/run.php) | 26 checks. Meta's side of the encryption is played by the `openssl` command line, so the crypto is tested against an independent implementation. |

```bash
cd php && php tests/run.php
```

## Things that cost us time, so they don't cost you

- **`openssl_private_decrypt()` can't decrypt Flow requests.** With `OPENSSL_PKCS1_OAEP_PADDING` PHP always uses SHA-1, but Meta encrypts the AES key with OAEP-SHA256. `FlowCrypto` decrypts the raw RSA block (`OPENSSL_NO_PADDING`) and removes the OAEP-SHA256 padding itself (RFC 8017 §7.1.2).
- **The Flow response is the bare base64 string**, sent as `text/plain`: ciphertext plus tag, encrypted with the request IV with every bit flipped. Don't JSON-encode it, because `json_encode` escapes `/` and corrupts the base64. Answer **421** when you can't decrypt, so WhatsApp re-fetches your public key, and **432** when the signature is wrong.
- **"(#100) The parameter messaging_product is required"** usually means your JSON body was empty: `json_encode` failed on invalid UTF-8, typically an emoji cut in half by `substr()`. `WhatsApp.php` cuts with `mb_strcut` / `mb_substr` and repairs broken UTF-8 before encoding.
- **"(#131009) Parameter value is not valid"** on a list or buttons: one empty row title, one repeated row id, a title over 24 characters or a description over 72 is enough to reject the whole message. The builders drop or trim those instead.
- **Answer the webhook within a few seconds.** Meta retries anything that doesn't get a 200, so reply first (`fastcgi_finish_request()`), then work.

## Environment

| Variable | Used by |
|---|---|
| `WA_VERIFY_TOKEN` | `webhook.php`, the string you also type in the Meta app |
| `META_APP_SECRET` | webhook and Flow signature checks |
| `WA_TOKEN`, `WA_PHONE_NUMBER_ID` | sending messages |
| `FLOW_PRIVATE_KEY_FILE`, `FLOW_PRIVATE_KEY_PASS` | `flow-endpoint.php` |
