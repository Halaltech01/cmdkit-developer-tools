# CommandKit developer tools

Open-source examples, specs and test tools from **[CommandKit](https://cmdkit.im)**, a platform for building and running WhatsApp, Telegram and web chat bots. It is used mainly by Nigerian VTU, fintech and service businesses.

This repository holds the parts that are useful outside CommandKit itself: the **Business API** that VTU websites implement to be run from WhatsApp, the **WhatsApp Cloud API** building blocks (webhooks, messages, Flows encryption), and a small **bot flow runner**. Everything here runs, and everything is tested in CI.

[![CI](https://github.com/Halaltech01/cmdkit-developer-tools/actions/workflows/ci.yml/badge.svg)](https://github.com/Halaltech01/cmdkit-developer-tools/actions/workflows/ci.yml)

## What's inside

| | |
|---|---|
| **[Business API spec](docs/business-api.md)** | The contract between the CommandKit Business Assistant and a VTU website: 22 actions, signed requests, idempotent money actions. |
| **[Business API servers](business-api/)** | Reference implementations in **PHP** (MySQL/SQLite), **Node.js** and **Python**, plus a tester that checks any implementation, live sites included. |
| **[WhatsApp Cloud API](whatsapp-cloud-api/)** | Webhook verification and parsing, a message client that respects Meta's field limits, and WhatsApp Flows encryption (RSA-OAEP-SHA256 + AES-128-GCM) in plain PHP. |
| **[Bot automation](bot-automation/)** | A pure JSON flow runner (`send_buttons`, `wait`, `http_post`, `route` …) with a terminal simulator. |

## Quick start

```bash
git clone https://github.com/Halaltech01/cmdkit-developer-tools && cd cmdkit-developer-tools
export CK_API_KEY=$(openssl rand -hex 24)

# A Business API server with demo data, and the tester against it
node business-api/node/server.mjs &
node business-api/tester/ck-test.mjs http://127.0.0.1:8787 --phone 08031234567

# WhatsApp Cloud API tests (webhook parsing, message limits, Flow encryption)
php whatsapp-cloud-api/php/tests/run.php

# Chat with the example VTU bot in your terminal
php bot-automation/simulate.php
```

Requirements: Node.js 18+, Python 3.9+, PHP 8.1+ with `mbstring`, `openssl` and `pdo_sqlite`. There are no packages to install.

## How CommandKit fits together

```text
 Customers / owners                    CommandKit                                 Your systems
 ──────────────────           ─────────────────────────────────            ─────────────────────
 WhatsApp  ──webhook──▶  PHP API ─▶ flow engine (JSON actions)  ──http_post──▶  your APIs
 Telegram  ──webhook──▶     │        ├─ WhatsApp Cloud API client                 │
 Web chat / app ─HTTPS─▶    │        ├─ Flows endpoint (encrypted)                │
                            │        └─ Business Assistant ──signed POST──▶  Business API on
                            ▼                                                 the VTU website
                      MySQL · React dashboard · Flutter app builder
```

- **Backend:** PHP 8 (own MVC framework), MySQL, cron workers for alerts and scheduled messages.
- **Dashboard:** React, with a visual flow builder that compiles to the JSON action format.
- **Channels:** WhatsApp Cloud API (messages, interactive messages, Flows, templates), Telegram Bot API, website chat widget, and native Android apps built from a Flutter template through GitHub Actions.
- **Business Assistant:** VTU owners run their website from WhatsApp, through the [Business API](docs/business-api.md) their site exposes. CommandKit never touches their database.

## Contributing

Issues and pull requests are welcome, especially implementations of the Business API for other stacks (Laravel, Django, Express, Go). Run the tester against yours and paste its output in the pull request.

## License

[MIT](LICENSE) © HalalTech
