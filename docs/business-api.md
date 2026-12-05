# CommandKit Business API — specification

The CommandKit Business Assistant lets a VTU website owner and their staff run the website from WhatsApp: find customers, credit wallets, refund orders, see sales and profit, change prices, switch services off and on, block customers and blacklist numbers.

CommandKit never reads or writes the website's database. The website exposes **one HTTPS endpoint**, and its own code does every lookup and every change. This page is the contract that endpoint implements.

- [Requests](#requests) · [Answers](#answers) · [Security](#security) · [Data shapes](#data-shapes) · [Actions](#actions) · [Errors](#error-codes) · [Testing](#testing)

## Requests

Every call is an HTTPS `POST` with a JSON body:

```http
POST /api/commandkit HTTP/1.1
Content-Type: application/json
Authorization: Bearer <API key>
X-CK-Timestamp: 1767225600
X-CK-Signature: sha256=3f6c…
X-CK-Site: ck42

{"action":"customer.find","q":"08031234567","transactions":3,"request_id":"9f2c4b1e0a7d3c55"}
```

| Field | Meaning |
|---|---|
| `action` | Which action to run (see [Actions](#actions)). |
| `request_id` | Random, for your logs. |
| other fields | The action's parameters. |

CommandKit waits up to 25 seconds, does not follow redirects, and treats anything that isn't JSON as a failed call.

## Answers

Always HTTP 200 with one of:

```json
{ "ok": true,  "data": { … } }
{ "ok": false, "error": { "code": "not_found", "message": "No customer with that phone" } }
```

`message` is shown to the owner on WhatsApp as it is, so write it for a person: *"Vendors need at least ₦5,000 in their wallet"*. Use HTTP 401 only for a wrong key or signature.

## Security

1. **Key.** Reject any request whose `Authorization` isn't exactly `Bearer <your key>`. Compare in constant time (`hash_equals`, `crypto.timingSafeEqual`, `hmac.compare_digest`).
2. **Signature (recommended).** `X-CK-Signature` is `sha256=` + hex HMAC-SHA256 of `"<X-CK-Timestamp>.<raw body>"` with the key. Recompute it over the **raw** body (before JSON parsing) and refuse timestamps more than 5 minutes old, which stops replays.
3. **Idempotency.** Every action that changes something carries an `idempotency_key`. If you see the same key again, don't do the work twice; return the first result. Store keys in a table with a unique index:

   ```sql
   CREATE TABLE commandkit_requests (k VARCHAR(64) PRIMARY KEY, result TEXT, at DATETIME);
   ```
4. **Your rules still apply.** CommandKit asks; your code decides. Refuse anything your own business rules don't allow, with a clear message.
5. Keep the key in your `.env`, not in code that's committed.

## Data shapes

**Customer**

```json
{ "id": 41, "name": "Musa Bello", "username": "musa", "phone": "08031234567", "email": "musa@example.com",
  "balance": 1250.5, "level": "Agent", "status": "active", "joined_at": "2026-03-14T10:05:00+01:00",
  "transactions": [ … ] }
```

`status` is `active` or `blocked` (`banned`, `suspended` and `disabled` are also understood). `level` is one of the names your `ping` returns in `levels`.

**Transaction**

```json
{ "reference": "WP-88213", "product": "MTN SME 1GB", "service": "data",
  "amount": 285, "profit": 15, "status": "failed",
  "recipient": "08031234567", "customer_id": 41,
  "created_at": "2026-11-27T14:05:00+01:00",
  "provider_response": "{\"error\":\"Insufficient balance\"}" }
```

| Field | Rule |
|---|---|
| `status` | Always one of `success`, `failed`, `pending`, `refunded`. Map your own values to these. |
| `service` | `data`, `airtime`, `cable`, `electricity`, `exam`, or `funding` for wallet top-ups. |
| `amount`, `profit` | Numbers in naira, not text. `profit` may be `null` if you don't track it. |
| `created_at` | ISO 8601 **with** your time zone offset. |
| `provider_response` | Your provider's raw reply. Shown in failure alerts so the owner sees why an order failed. |

## Actions

Only three are required. Each extra action switches on one more tool in the assistant; `ping` tells CommandKit which ones you have.

| Action | Level | Parameters | `data` |
|---|---|---|---|
| `ping` | Required | — | `{name, timezone, actions: [...], levels?: [...]}` |
| `customer.find` | Required | `q` (phone, email or username), `transactions` (0–20) | `{customers: [Customer]}`, empty list when nobody matches |
| `transaction.get` | Required | `reference` | `{transaction: Transaction + customer}` |
| `customer.get` | Recommended | `id`, `transactions` | `{customer}` |
| `transactions.list` | Recommended | `from`, `to` (ISO), `status?`, `limit` (≤ 500) | `{total, transactions}`, newest first |
| `sales.summary` | Recommended | `from`, `to` | see below |
| `wallet.credit` | Recommended | `customer_id`, `amount`, `note`, `by`, `idempotency_key` | `{balance_before, balance_after}` |
| `wallet.debit` | Recommended | same | same; `insufficient_balance` when too little |
| `transaction.refund` | Recommended | `reference`, `by`, `idempotency_key` | `{transaction, balance_after}`; `already_refunded` |
| `transaction.mark_success` | Recommended | `reference`, `by`, `idempotency_key` | `{transaction}` |
| `plans.list` | Optional | `q` (words to match) | `{plans: [{id, name, network, type, prices: {level: price}, active}]}` |
| `plan.update_price` | Optional | `id`, `level`, `price` | `{old_price, new_price}` |
| `plan.set_active` | Optional | `ids`, `active` | `{changed}` |
| `switches.list` | Optional | — | `{switches: [{id, service, network, type, on}]}` |
| `switch.set` | Optional | `ids`, `on` | `{changed, ids}` |
| `providers.balances` | Optional | — | `{providers: [{name, balance, low_at?}]}` |
| `customer.block` | Optional | `customer_id`, `reason`, `by`, `idempotency_key` | `{customer}` |
| `customer.unblock` | Optional | `customer_id`, `by`, `idempotency_key` | `{customer}` |
| `customer.upgrade` | Optional | `customer_id`, `level`, `by`, `idempotency_key` | `{old_level, new_level}` |
| `blacklist.add` | Optional | `number`, `service` (`null` = everything), `reason`, `by`, `idempotency_key` | `{number}` |
| `blacklist.remove` | Optional | `number`, `by`, `idempotency_key` | `{number}`; `not_found` if absent |
| `blacklist.list` | Optional | `q` | `{total, numbers: [{number, service, reason, by, added_at}]}` |

`sales.summary`:

```json
{ "sales":    { "count": 47, "amount": 25876.55 },
  "failed":   { "count": 6,  "amount": 1568.5 },
  "pending":  { "count": 1,  "amount": 450 },
  "refunded": { "count": 2,  "amount": 700 },
  "funding":  { "count": 36, "amount": 20594.22 },
  "profit": 3420, "new_customers": 3,
  "top_products": [ { "product": "MTN SME 1GB", "count": 5, "amount": 1425, "profit": 75 } ] }
```

Wallet funding is not a sale: count it only in `funding`.

## Error codes

| Code | When |
|---|---|
| `unauthorized` | Wrong key or signature (HTTP 401). |
| `unknown_action` / `not_implemented` | You don't support it (yet). The tool stays off. |
| `not_found` | No such customer, transaction, plan or blacklisted number. |
| `insufficient_balance` | Debit larger than the balance. Add `"data": {"balance": …}` if you like. |
| `already_refunded` | Refund of a refunded order. |
| `not_allowed`, `bad_level`, `bad_number`, `bad_amount` | Your own rules, with a message for the owner. |

## Testing

```bash
CK_API_KEY=your-key node business-api/tester/ck-test.mjs https://yoursite.com/api/commandkit --phone 08031234567
```

It runs the same read-only checks as the **Test** button on the Business Assistant page. Add `--write --customer <id>` to credit ₦1 and debit it back, each sent twice with the same key, which proves idempotency.

Reference implementations: [PHP](../business-api/php/commandkit-api.php) (MySQL or SQLite) · [Node.js](../business-api/node/server.mjs) · [Python](../business-api/python/server.py).
