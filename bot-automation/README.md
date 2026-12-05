# Bot automation — a JSON flow runner

CommandKit bots are defined as steps of actions, edited in a visual builder and stored as JSON. This is a small, self-contained version of that idea (about 150 lines).

```bash
php simulate.php                 # chat with examples/vtu-bot.json in the terminal (#id taps a button)
php simulate.php --test          # scripted conversations: buy data, cancel, balance, unknown input
```

```text
you  hi
🤖 Hi Ada 👋 What would you like to do?   [Buy data] [My balance] [Talk to us]
you  #buy_data
🤖 Choose a plan:   • MTN SME 1GB — ₦285 · 30 days   • MTN SME 2GB — ₦570 · 30 days
you  #plan:7
🤖 Which number should get it? (e.g. 08031234567)
you  08031234567
🤖 Send *plan:7* to 08031234567?   [Yes, buy] [Cancel]
you  #yes
🤖 ✅ Done! Order ORD-a0cce3 · ₦285. New balance: ₦1240
```

## Actions

| Action | Does |
|---|---|
| `send_text`, `send_buttons`, `send_list` | Messages, with `{{placeholders}}` (`{{order.reference}}`, `{{plans.rows}}` …) |
| `wait` | Pauses until the customer answers; `match` validates it with a regex and `retry` re-asks |
| `http_post` | Calls your API and saves the JSON answer for later steps |
| `set`, `route`, `goto`, `end` | Variables and branching |

`FlowRunner::run($state, $message)` is pure: it returns the new state and the messages to send. You store the state (session, database, Redis) and send the messages with [`WhatsApp.php`](../whatsapp-cloud-api/php/WhatsApp.php), so the same bot works on WhatsApp, Telegram or a web chat.
