<?php
declare(strict_types=1);

/**
 * Turns a WhatsApp Cloud API webhook body into a flat list of simple events,
 * so the rest of your bot doesn't dig through entry[].changes[].value.
 *
 * Each event: ['type' => text|button|list|flow|media|location|reaction|unsupported|status, ...]
 *   from, name, id, phone_number_id   — who sent it, to which of your numbers
 *   text                              — text, the tapped button / row title, or a caption
 *   reply_id                          — the id you gave the button / list row
 *   flow                              — the Flow's response_json, decoded
 *   media                             — ['kind' => image|audio|…, 'id' => media id, 'mime' => …]
 *   status                            — sent|delivered|read|failed (with errors) for type=status
 */
final class WebhookParser
{
    public static function events(array $body): array
    {
        $out = [];
        foreach ($body['entry'] ?? [] as $entry) {
            foreach ($entry['changes'] ?? [] as $change) {
                if (($change['field'] ?? '') !== 'messages') continue;
                $v = $change['value'] ?? [];
                $pnid = $v['metadata']['phone_number_id'] ?? '';
                $names = [];
                foreach ($v['contacts'] ?? [] as $c) $names[$c['wa_id'] ?? ''] = $c['profile']['name'] ?? '';
                foreach ($v['messages'] ?? [] as $m) $out[] = self::message($m, $pnid, $names[$m['from'] ?? ''] ?? '');
                foreach ($v['statuses'] ?? [] as $s) {
                    $out[] = [
                        'type' => 'status', 'phone_number_id' => $pnid, 'id' => $s['id'] ?? '', 'to' => $s['recipient_id'] ?? '',
                        'status' => $s['status'] ?? '', 'at' => (int)($s['timestamp'] ?? 0),
                        'errors' => array_map(fn($e) => ($e['code'] ?? '') . ' ' . ($e['title'] ?? '') . (isset($e['error_data']['details']) ? ': ' . $e['error_data']['details'] : ''), $s['errors'] ?? []),
                    ];
                }
            }
        }
        return $out;
    }

    private static function message(array $m, string $pnid, string $name): array
    {
        $e = ['from' => $m['from'] ?? '', 'name' => $name, 'id' => $m['id'] ?? '', 'phone_number_id' => $pnid,
              'at' => (int)($m['timestamp'] ?? 0), 'context_id' => $m['context']['id'] ?? null, 'text' => '', 'reply_id' => null];
        $type = $m['type'] ?? '';
        switch ($type) {
            case 'text':
                return ['type' => 'text', 'text' => (string)($m['text']['body'] ?? '')] + $e;
            case 'button': // a quick-reply button on a template
                return ['type' => 'button', 'text' => (string)($m['button']['text'] ?? ''), 'reply_id' => $m['button']['payload'] ?? null] + $e;
            case 'interactive':
                $i = $m['interactive'] ?? [];
                if (($i['type'] ?? '') === 'button_reply') return ['type' => 'button', 'text' => (string)$i['button_reply']['title'], 'reply_id' => $i['button_reply']['id']] + $e;
                if (($i['type'] ?? '') === 'list_reply') return ['type' => 'list', 'text' => (string)$i['list_reply']['title'], 'reply_id' => $i['list_reply']['id']] + $e;
                if (($i['type'] ?? '') === 'nfm_reply') {
                    $flow = json_decode((string)($i['nfm_reply']['response_json'] ?? '{}'), true) ?: [];
                    return ['type' => 'flow', 'flow' => $flow, 'text' => (string)($i['nfm_reply']['body'] ?? '')] + $e;
                }
                return ['type' => 'unsupported', 'raw' => $m] + $e;
            case 'image': case 'video': case 'audio': case 'document': case 'sticker':
                $md = $m[$type] ?? [];
                return ['type' => 'media', 'text' => (string)($md['caption'] ?? ''),
                        'media' => ['kind' => $type, 'id' => $md['id'] ?? '', 'mime' => $md['mime_type'] ?? '', 'filename' => $md['filename'] ?? null]] + $e;
            case 'location':
                return ['type' => 'location', 'lat' => $m['location']['latitude'] ?? null, 'lng' => $m['location']['longitude'] ?? null] + $e;
            case 'reaction':
                return ['type' => 'reaction', 'text' => (string)($m['reaction']['emoji'] ?? ''), 'context_id' => $m['reaction']['message_id'] ?? null] + $e;
            default:
                return ['type' => 'unsupported', 'raw' => $m] + $e;
        }
    }
}
