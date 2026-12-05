<?php
declare(strict_types=1);

/**
 * A small bot engine in the style of CommandKit's action JSON.
 *
 * A bot is a list of named steps. Each step is one action:
 *   send_text      {"text": "Hi {{name}}"}
 *   send_buttons   {"text": "...", "buttons": {"id": "Title", ...}}         (≤ 3)
 *   send_list      {"text": "...", "button": "Plans", "rows": [{"id","title","description"}]}  or "rows_from": "var"
 *   wait           {"save_as": "phone", "match": "^0\\d{10}$", "retry": "That isn't a phone number"}
 *   http_post      {"url": "...", "body": {...}, "save_as": "order"}         (placeholders inside body)
 *   set            {"values": {"total": "{{plan.price}}"}}
 *   route          {"on": "{{choice}}", "cases": {"buy_data": "ask_phone"}, "default": "menu"}
 *   goto           {"step": "menu"}
 *   end            {}
 * Every step goes to "next" (or the step after it in the file) unless it routes, waits or ends.
 *
 * It is pure: run() takes the conversation state and the customer's message and returns
 * [new state, messages to send]. You store the state (session, DB, Redis) and send the
 * messages with WhatsApp.php — so the engine is easy to test and channel-agnostic.
 */
final class FlowRunner
{
    private array $steps = [];
    private array $order = [];

    /** @param callable(string $url, array $body): array $http  posts JSON and returns the decoded answer */
    public function __construct(array $bot, private $http)
    {
        foreach ($bot['steps'] ?? [] as $s) {
            if (!isset($s['id'], $s['action'])) throw new InvalidArgumentException('Every step needs an id and an action');
            if (isset($this->steps[$s['id']])) throw new InvalidArgumentException("Duplicate step id: {$s['id']}");
            $this->steps[$s['id']] = $s;
            $this->order[] = $s['id'];
        }
        if (!$this->order) throw new InvalidArgumentException('The bot has no steps');
        $this->start = (string)($bot['start'] ?? $this->order[0]);
    }
    private string $start;

    /**
     * @param array  $state  [] for a new conversation, else what run() returned last time
     * @param array  $in     ['text' => what they typed or the tapped title, 'reply_id' => button/row id or null, 'name' => their name]
     * @return array{0: array, 1: array<int, array>} [state, outgoing messages]
     */
    public function run(array $state, array $in): array
    {
        $vars = $state['vars'] ?? [];
        $vars['name'] = $vars['name'] ?? ($in['name'] ?? '');
        $out = [];
        $at = $state['at'] ?? null;

        if ($at !== null) {
            // We were waiting for an answer: check it and save it
            $w = $this->steps[$at] ?? null;
            if ($w && $w['action'] === 'wait') {
                $answer = (string)($in['reply_id'] ?? $in['text'] ?? '');
                $answer = trim($answer);
                if (isset($w['match']) && !preg_match('/' . str_replace('/', '\/', $w['match']) . '/u', $answer)) {
                    $out[] = ['type' => 'text', 'text' => $this->fill($w['retry'] ?? 'Please try again.', $vars)];
                    return [['at' => $at, 'vars' => $vars], $out];
                }
                $vars[$w['save_as'] ?? 'answer'] = $answer;
                $at = $this->next($at);
            }
        } else {
            $at = $this->start;
        }

        for ($guard = 0; $at !== null; $guard++) {
            if ($guard > 50) throw new RuntimeException('The bot looped more than 50 steps without waiting');
            $s = $this->steps[$at] ?? throw new RuntimeException("No step called $at");
            switch ($s['action']) {
                case 'send_text':
                    $out[] = ['type' => 'text', 'text' => $this->fill($s['text'], $vars)];
                    break;
                case 'send_buttons':
                    $out[] = ['type' => 'buttons', 'text' => $this->fill($s['text'], $vars),
                              'buttons' => array_map(fn($t) => $this->fill($t, $vars), $s['buttons'])];
                    break;
                case 'send_list':
                    $rows = isset($s['rows_from']) ? (array)$this->get($vars, $s['rows_from']) : $s['rows'];
                    $out[] = ['type' => 'list', 'text' => $this->fill($s['text'], $vars), 'button' => $s['button'] ?? 'Choose',
                              'rows' => array_map(fn($r) => ['id' => (string)$r['id'], 'title' => (string)$r['title'], 'description' => (string)($r['description'] ?? '')], $rows)];
                    break;
                case 'wait':
                    return [['at' => $at, 'vars' => $vars], $out];
                case 'http_post':
                    $vars[$s['save_as'] ?? 'response'] = ($this->http)($this->fill($s['url'], $vars), $this->fillDeep($s['body'] ?? [], $vars));
                    break;
                case 'set':
                    foreach ($s['values'] as $k => $v) $vars[$k] = is_string($v) ? $this->fill($v, $vars) : $v;
                    break;
                case 'route':
                    $on = $this->fill($s['on'], $vars);
                    $at = $s['cases'][$on] ?? ($s['default'] ?? null);
                    continue 2;
                case 'goto':
                    $at = $s['step'];
                    continue 2;
                case 'end':
                    return [[], $out];
                default:
                    throw new RuntimeException("Unknown action {$s['action']} in step $at");
            }
            $at = $s['next'] ?? $this->next($at);
        }
        return [[], $out];
    }

    private function next(string $id): ?string
    {
        $i = array_search($id, $this->order, true);
        return $this->steps[$id]['next'] ?? ($this->order[$i + 1] ?? null);
    }

    /** {{var}} and {{var.path.0.field}}; unknown placeholders become empty. Numbers keep their value. */
    public function fill(string $text, array $vars): string
    {
        return preg_replace_callback('/\{\{\s*([\w.]+)\s*\}\}/', function ($m) use ($vars) {
            $v = $this->get($vars, $m[1]);
            return is_scalar($v) ? (string)$v : '';
        }, $text);
    }

    private function fillDeep($v, array $vars)
    {
        if (is_array($v)) return array_map(fn($x) => $this->fillDeep($x, $vars), $v);
        if (is_string($v) && preg_match('/^\{\{\s*([\w.]+)\s*\}\}$/', $v, $m)) return $this->get($vars, $m[1]); // keep numbers / arrays as they are
        return is_string($v) ? $this->fill($v, $vars) : $v;
    }

    private function get(array $vars, string $path)
    {
        $v = $vars;
        foreach (explode('.', $path) as $k) {
            if (!is_array($v) || !array_key_exists($k, $v)) return null;
            $v = $v[$k];
        }
        return $v;
    }
}
