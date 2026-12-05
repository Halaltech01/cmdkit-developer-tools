# Business API — reference implementations

The CommandKit Business Assistant talks to a VTU website through one endpoint that the website hosts. The full contract is in [docs/business-api.md](../docs/business-api.md).

| Folder | What it is | Run it |
|---|---|---|
| [`php/`](php/commandkit-api.php) | Drop-in PHP file for a typical VTU site (`users` + `transactions` tables). The three required actions and the lists are written; the rest are guided TODOs that answer `not_implemented` until you build them. | `php demo/seed.php` then `CK_API_KEY=… CK_CONFIG=demo/config.php php -S 127.0.0.1:8789 commandkit-api.php` |
| [`node/`](node/server.mjs) | Every action, no dependencies, in-memory demo store. | `CK_API_KEY=… node server.mjs` (port 8787) |
| [`python/`](python/server.py) | Every action, standard library only, same demo store. | `CK_API_KEY=… python3 server.py` (port 8788) |
| [`tester/ck-test.mjs`](tester/ck-test.mjs) | Checks any implementation, including yours on a live site. Read-only unless you pass `--write`. | `CK_API_KEY=… node tester/ck-test.mjs <url>` |
| [`tester/contract-test.mjs`](tester/contract-test.mjs) | Runs all 22 actions against a fresh demo server (CI). Changes data: never point it at a real site. | `CK_API_KEY=… node tester/contract-test.mjs <url>` |

Use a key of at least 16 random characters, e.g. `openssl rand -hex 24`.
