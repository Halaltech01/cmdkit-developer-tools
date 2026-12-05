<?php
declare(strict_types=1);
/**
 * Chat with a bot JSON in the terminal, with a fake API behind http_post.
 *   php simulate.php examples/vtu-bot.json            (interactive: type, or "#id" to tap a button/row)
 *   php simulate.php --test                           (runs the scripted conversations and checks the replies)
 */
require __DIR__ . '/FlowRunner.php';

$fakeApi = function (string $url, array $body): array {
    return match (true) {
        str_ends_with($url, '/plans') => ['rows' => [
            ['id' => 'plan:7', 'title' => 'MTN SME 1GB', 'description' => '₦285 · 30 days'],
            ['id' => 'plan:8', 'title' => 'MTN SME 2GB', 'description' => '₦570 · 30 days'],
        ]],
        str_ends_with($url, '/buy') => ['reference' => 'ORD-' . substr(md5(json_encode($body)), 0, 6), 'amount' => $body['plan'] === 'plan:7' ? 285 : 570, 'balance' => 1240],
        str_ends_with($url, '/balance') => ['balance' => 1525],
        default => [],
    };
};

function show(array $m): string {
    $s = $m['text'];
    if ($m['type'] === 'buttons') foreach ($m['buttons'] as $id => $t) $s .= "\n   [$t] #$id";
    if ($m['type'] === 'list') foreach ($m['rows'] as $r) $s .= "\n   • {$r['title']} — {$r['description']} #{$r['id']}";
    return $s;
}
/** "#id" taps a button or row; anything else is typed text. */
function input(string $line): array {
    return str_starts_with($line, '#') ? ['reply_id' => substr($line, 1), 'text' => substr($line, 1), 'name' => 'Ada'] : ['text' => $line, 'name' => 'Ada'];
}

$bot = new FlowRunner(json_decode(file_get_contents(__DIR__ . '/examples/vtu-bot.json'), true), $fakeApi);

if (in_array('--test', $argv, true)) {
    $scripts = [
        'buy data' => [['hi', 'Hi Ada'], ['#buy_data', 'Choose a plan'], ['hello', 'Tap a plan'], ['#plan:7', 'Which number'],
                       ['12345', 'isn’t a Nigerian phone number'], ['08031234567', 'Send *plan:7* to 08031234567?'], ['#yes', '✅ Done! Order ORD-'], ['hi', 'Hi Ada']],
        'cancel'   => [['hi', 'What would you like'], ['#buy_data', 'Choose'], ['#plan:8', 'Which number'], ['09012345678', 'Send'], ['#no', 'Cancelled. Nothing was charged.']],
        'balance'  => [['hi', 'Hi'], ['#balance', 'Your balance is ₦1525.']],
        'unknown'  => [['hi', 'Hi'], ['what?', 'What would you like to do?']],
    ];
    $fail = 0;
    foreach ($scripts as $name => $turns) {
        $state = [];
        foreach ($turns as [$say, $expect]) {
            [$state, $msgs] = $bot->run($state, input($say));
            $got = implode("\n", array_map('show', $msgs));
            if (!str_contains($got, $expect)) { $fail++; echo "✗ $name: after “$say” expected “$expect”, got:\n$got\n"; continue 2; }
        }
        echo "✓ $name\n";
    }
    $receipt = $bot->run(['at' => 'answer', 'vars' => ['name' => 'Ada', 'plan_id' => 'plan:7', 'phone' => '08031234567']], input('#yes'))[1][0]['text'];
    if (!preg_match('/^✅ Done! Order ORD-\w{6} · ₦285\. New balance: ₦1240$/u', $receipt)) { $fail++; echo "✗ receipt placeholders: $receipt\n"; } else echo "✓ receipt placeholders\n";
    exit($fail ? 1 : 0);
}

echo "Type a message (or #id to tap). Ctrl+C to quit.\n";
$state = [];
while (($line = fgets(STDIN)) !== false) {
    [$state, $msgs] = $bot->run($state, input(trim($line)));
    foreach ($msgs as $m) echo "🤖 " . show($m) . "\n";
    if (!$state) echo "   (conversation ended — the next message starts again)\n";
}
