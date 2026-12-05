<?php
declare(strict_types=1);

/**
 * A small WhatsApp Cloud API client: text, reply buttons, lists, CTA URL buttons,
 * templates, read receipts and typing indicators.
 *
 * It enforces WhatsApp's limits before sending, because one bad field makes Meta
 * reject the whole message (#131009 "Parameter value is not valid"):
 *   - every text is cut on a UTF-8 boundary (mb_strcut), never through an emoji;
 *     a byte-cut emoji makes json_encode() fail and the API answers
 *     "(#100) The parameter messaging_product is required" because the body was empty
 *   - button titles ≤ 20 characters, at most 3 buttons, unique ids
 *   - list rows ≤ 10 in all, titles ≤ 24, descriptions ≤ 72, unique ids, no empty titles
 *   - interactive body ≤ 1024 characters, plain text ≤ 4096
 */
final class WhatsApp
{
    public function __construct(
        private string $phoneNumberId,
        private string $token,
        private string $version = 'v21.0',
        private ?Closure $transport = null, // for tests: fn(string $url, array $payload): array
    ) {}

    // ── Builders (public so you can test them without sending) ───────────
    public static function textPayload(string $to, string $body, bool $preview = false): array
    {
        return self::base($to) + ['type' => 'text', 'text' => ['body' => self::fit($body, 4096), 'preview_url' => $preview]];
    }

    /** @param array<string,string> $buttons id => title (1 to 3) */
    public static function buttonsPayload(string $to, string $body, array $buttons, ?string $header = null, ?string $footer = null): array
    {
        $btns = [];
        foreach ($buttons as $id => $title) {
            $id = (string)$id;
            if ($id === '' || isset($btns[$id])) continue;
            $btns[$id] = ['type' => 'reply', 'reply' => ['id' => self::cut($id, 256), 'title' => self::fit((string)$title ?: '…', 20)]];
            if (count($btns) === 3) break;
        }
        if (!$btns) throw new InvalidArgumentException('At least one button is needed');
        $i = ['type' => 'button', 'body' => ['text' => self::fit($body ?: '…', 1024)], 'action' => ['buttons' => array_values($btns)]];
        if ($header) $i['header'] = ['type' => 'text', 'text' => self::fit($header, 60)];
        if ($footer) $i['footer'] = ['text' => self::fit($footer, 60)];
        return self::base($to) + ['type' => 'interactive', 'interactive' => $i];
    }

    /**
     * @param array<int, array{title: string, rows: array<int, array{id: string, title: string, description?: string}>}> $sections
     */
    public static function listPayload(string $to, string $body, string $button, array $sections): array
    {
        $seen = [];
        $total = 0;
        $clean = [];
        foreach ($sections as $s) {
            $rows = [];
            foreach ($s['rows'] ?? [] as $r) {
                $id = self::cut((string)($r['id'] ?? ''), 200);
                $title = trim((string)($r['title'] ?? ''));
                if ($id === '' || isset($seen[$id]) || $total >= 10) continue;
                $seen[$id] = true;
                $row = ['id' => $id, 'title' => self::fit($title !== '' ? $title : '—', 24)];
                if (trim((string)($r['description'] ?? '')) !== '') $row['description'] = self::fit((string)$r['description'], 72);
                $rows[] = $row;
                $total++;
            }
            if ($rows) $clean[] = ['title' => self::fit((string)($s['title'] ?? 'Choose'), 24), 'rows' => $rows];
        }
        if (!$clean) throw new InvalidArgumentException('A list needs at least one row');
        return self::base($to) + ['type' => 'interactive', 'interactive' => [
            'type' => 'list', 'body' => ['text' => self::fit($body ?: '…', 1024)],
            'action' => ['button' => self::fit($button ?: 'Choose', 20), 'sections' => $clean],
        ]];
    }

    public static function ctaUrlPayload(string $to, string $body, string $label, string $url): array
    {
        if (!preg_match('~^https?://~i', $url)) throw new InvalidArgumentException('The URL must start with http:// or https://');
        return self::base($to) + ['type' => 'interactive', 'interactive' => [
            'type' => 'cta_url', 'body' => ['text' => self::fit($body, 1024)],
            'action' => ['name' => 'cta_url', 'parameters' => ['display_text' => self::fit($label, 20), 'url' => $url]],
        ]];
    }

    /** @param string[] $bodyParams values for {{1}}, {{2}} … in the template body */
    public static function templatePayload(string $to, string $name, string $lang = 'en', array $bodyParams = []): array
    {
        $t = ['name' => $name, 'language' => ['code' => $lang]];
        if ($bodyParams) {
            $t['components'] = [['type' => 'body', 'parameters' => array_map(fn($v) => ['type' => 'text', 'text' => self::fit((string)$v, 1024)], array_values($bodyParams))]];
        }
        return self::base($to) + ['type' => 'template', 'template' => $t];
    }

    // ── Sending ──────────────────────────────────────────────────────────
    public function sendText(string $to, string $body): array { return $this->send(self::textPayload($to, $body)); }
    public function sendButtons(string $to, string $body, array $buttons, ?string $header = null, ?string $footer = null): array
    { return $this->send(self::buttonsPayload($to, $body, $buttons, $header, $footer)); }
    public function sendList(string $to, string $body, string $button, array $sections): array { return $this->send(self::listPayload($to, $body, $button, $sections)); }
    public function sendCtaUrl(string $to, string $body, string $label, string $url): array { return $this->send(self::ctaUrlPayload($to, $body, $label, $url)); }
    public function sendTemplate(string $to, string $name, string $lang = 'en', array $params = []): array { return $this->send(self::templatePayload($to, $name, $lang, $params)); }

    /** Blue ticks, and optionally the "typing…" indicator while your bot works. */
    public function markRead(string $messageId, bool $typing = false): array
    {
        $p = ['messaging_product' => 'whatsapp', 'status' => 'read', 'message_id' => $messageId];
        if ($typing) $p['typing_indicator'] = ['type' => 'text'];
        return $this->send($p);
    }

    /** @return array Meta's answer (messages[0].id is the new message id) */
    public function send(array $payload): array
    {
        $url = "https://graph.facebook.com/{$this->version}/{$this->phoneNumberId}/messages";
        if ($this->transport) return ($this->transport)($url, $payload);

        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) throw new RuntimeException('Could not encode the message: ' . json_last_error_msg());
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_POSTFIELDS => $json,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $this->token],
        ]);
        $res = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($res === false) throw new RuntimeException("WhatsApp API unreachable: $err");
        $j = json_decode((string)$res, true) ?: [];
        if ($code >= 400 || isset($j['error'])) {
            $e = $j['error'] ?? [];
            throw new RuntimeException(sprintf('WhatsApp API error (%d): (#%s) %s%s', $code, $e['code'] ?? '?', $e['message'] ?? 'unknown',
                isset($e['error_data']['details']) ? ' — ' . $e['error_data']['details'] : ''));
        }
        return $j;
    }

    // ── Helpers ──────────────────────────────────────────────────────────
    private static function base(string $to): array
    {
        return ['messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => preg_replace('/\D/', '', $to)];
    }

    /** At most $chars characters, ending with "…" when cut. Never splits a character. */
    public static function fit(string $s, int $chars): string
    {
        $s = self::utf8($s);
        return mb_strlen($s, 'UTF-8') <= $chars ? $s : rtrim(mb_substr($s, 0, $chars - 1, 'UTF-8')) . '…';
    }

    /** At most $bytes bytes, cut on a UTF-8 boundary (for ids and byte-limited fields). */
    public static function cut(string $s, int $bytes): string
    {
        return mb_strcut(self::utf8($s), 0, $bytes, 'UTF-8');
    }

    /** Invalid UTF-8 (e.g. from a byte-cut elsewhere) would make json_encode() fail: repair it. */
    private static function utf8(string $s): string
    {
        return mb_check_encoding($s, 'UTF-8') ? $s : mb_convert_encoding($s, 'UTF-8', 'UTF-8');
    }
}
