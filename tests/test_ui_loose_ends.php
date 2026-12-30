<?php
declare(strict_types=1);

/**
 * The web side of the Loose ends page, against a fake host agent (tests/fixtures/loose_ends_ui_agent.php, scenario
 * replies written by this test; never a real agent, ledger, Dibs or tmux): GET /loose-ends makes one `loose_ends` host
 * call (with `days` only when given and valid, an invalid value shows an error and makes no call), renders a group
 * per case with its count and the contract headings, links archived conversations to /archived-session and live or
 * unknown ones to /session, escapes every host-supplied field, shows banners for a host failure, an unreachable agent,
 * dibs off or failed and wakes failed, keeps embed=1, and the dashboard's Archived panel links "Loose ends" to /loose-ends.
 */

require __DIR__ . '/lib/assert.php';
require __DIR__ . '/lib/harness.php';
require __DIR__ . '/lib/http.php';
require __DIR__ . '/lib/free_port.php';

/** @return array{process: resource, port: int}|null */
function leui_start_server(string $agentSocket): ?array
{
    $port = test_free_port();
    $process = proc_open(
        ['php', '-S', "127.0.0.1:{$port}", '-t', dirname(__DIR__) . '/public', dirname(__DIR__) . '/public/index.php'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        null,
        array_merge(getenv(), ['SESSIONEER_AGENT_SOCKET' => $agentSocket])
    );
    if (!is_resource($process)) {
        return null;
    }
    fclose($pipes[0]);
    $deadline = microtime(true) + 3.0;
    while (microtime(true) < $deadline) {
        $conn = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
        if ($conn !== false) {
            fclose($conn);

            return ['process' => $process, 'port' => $port];
        }
        usleep(50000);
    }
    proc_terminate($process);
    proc_close($process);

    return null;
}

/** @return list<array<string, mixed>> */
function leui_requests(string $log): array
{
    return array_map(static fn (string $l): array => json_decode($l, true), array_values(array_filter(explode("\n", (string)@file_get_contents($log)))));
}

/** @param array<string, mixed> $over @return array<string, mixed> */
function leui_conv(string $case, array $over = []): array
{
    return $over + ['case' => $case, 'detail' => 'Detail text', 'agent' => 'claude', 'conversation_id' => 'conv-live-1', 'session_name' => 'claude-headless-1', 'title' => 'Alpha',
        'workdir' => '/w/a', 'archived' => true, 'last_seen_at' => 1766400000, 'end_state' => null, 'status_line' => null, 'task_id' => 3046, 'plan_id' => null,
        'comment_id' => null, 'handoff_at' => null, 'receiver' => null];
}

/** @param array<string, mixed> $over @return array<string, mixed> */
function leui_plan(array $over = []): array
{
    return $over + ['case' => 'handoff_not_started', 'detail' => 'Detail text', 'agent' => null, 'conversation_id' => null, 'session_name' => null, 'title' => 'The plan title',
        'workdir' => null, 'archived' => null, 'last_seen_at' => null, 'end_state' => null, 'status_line' => null, 'task_id' => 2997, 'plan_id' => 2996,
        'comment_id' => 8000, 'handoff_at' => 1766400100, 'receiver' => 'recv-1'];
}

/** @param list<array<string, mixed>> $items @return array<string, mixed> */
function leui_reply(array $items, string $dibs = 'ok', string $wakes = 'ok', int $days = 14): array
{
    return ['ok' => true, 'days' => $days, 'since' => 1765000000, 'dibs' => $dibs, 'wakes' => $wakes, 'items' => $items];
}

function leui_text(string $html): string
{
    return trim((string)preg_replace('/\s+/', ' ', html_entity_decode(strip_tags((string)preg_replace('#<(script|style)\b.*?</\1>#s', '', $html)))));
}

$agentSocket = sys_get_temp_dir() . '/sessioneer-test-ui-loose-ends-agent.sock';
$log = sys_get_temp_dir() . '/sessioneer-test-ui-loose-ends.log';
$scenarioFile = sys_get_temp_dir() . '/sessioneer-test-ui-loose-ends-scenario.json';
@unlink($log);
putenv('LE_UI_LOG=' . $log);
putenv('LE_UI_SCENARIO=' . $scenarioFile);
/** @param array<string, mixed> $reply */
$scenario = static function (array $reply) use ($scenarioFile): void {
    file_put_contents($scenarioFile, json_encode($reply));
};
$scenario(leui_reply([]));

$agentHarness = start_harness(['php', __DIR__ . '/fixtures/loose_ends_ui_agent.php'], $agentSocket);
$server = leui_start_server($agentSocket);
$downServer = leui_start_server(sys_get_temp_dir() . '/sessioneer-test-ui-loose-ends-no-such-agent.sock');

if ($server === null || $downServer === null) {
    fwrite(STDERR, "loose ends: could not start php -S\n");
    stop_harness($agentHarness, $agentSocket);
    exit(1);
}

$base = "http://127.0.0.1:{$server['port']}";
$downBase = "http://127.0.0.1:{$downServer['port']}";
$stripFrom = static function (array $r): array {
    unset($r['from']);
    ksort($r);

    return $r;
};
$headings = ['unfinished_on_open_plan' => 'Unfinished on an open plan', 'no_task' => 'No task or plan', 'waiting_without_wake' => 'Waiting with nothing to wake it',
    'handoff_not_started' => 'Handoff not picked up', 'continue_without_launch' => 'Continue elsewhere, never launched'];

try {
    echo "The page and the one host call\n";
    $scenario(leui_reply([
        leui_conv('unfinished_on_open_plan', ['conversation_id' => 'conv/a&b c', 'archived' => true, 'title' => 'Archived one']),
        leui_conv('unfinished_on_open_plan', ['conversation_id' => 'conv-two', 'title' => 'Archived two']),
        leui_conv('no_task', ['conversation_id' => 'conv-live-1', 'archived' => false, 'title' => 'Live one', 'task_id' => null]),
        leui_conv('waiting_without_wake', ['conversation_id' => 'conv-bare', 'archived' => null, 'title' => null, 'session_name' => 'bare-session']),
        leui_plan(),
        leui_conv('continue_without_launch', ['conversation_id' => 'conv-five', 'title' => 'Five', 'detail' => 'Five detail']),
    ]));
    @unlink($log);
    $r = curl_request('GET', "{$base}/loose-ends");
    $html = $r['body'];
    $text = leui_text($html);
    assert_equal(200, $r['status'], 'GET /loose-ends: 200');
    assert_contains('<title>', $html, 'a full page with a title');
    assert_true(stripos($text, 'Loose ends') !== false, 'the page names itself');
    assert_equal([['action' => 'loose_ends']], array_map($stripFrom, leui_requests($log)), 'exactly one host call, with no days when none is given');
    foreach ($headings as $heading) {
        assert_contains($heading, $text, "the group heading \"{$heading}\" is shown");
    }
    assert_equal(1, preg_match('/Unfinished on an open plan\W{0,8}2\b/', $text), 'the first group shows its count of 2');
    foreach (['No task or plan', 'Waiting with nothing to wake it', 'Handoff not picked up', 'Continue elsewhere, never launched'] as $heading) {
        assert_equal(1, preg_match('/' . preg_quote($heading, '/') . '\W{0,8}1\b/', $text), "the \"{$heading}\" group shows its count of 1");
    }
    $order = array_map(static fn (string $h): int|false => strpos($text, $h), array_values($headings));
    $sorted = $order;
    sort($sorted);
    assert_equal($sorted, $order, 'groups appear in the contract order');
    assert_contains('href="/archived-session?agent_session_id=' . urlencode('conv/a&b c') . '"', $html, 'an archived row links to /archived-session with the urlencoded id');
    assert_contains('href="/archived-session?agent_session_id=conv-two"', $html, 'a second archived row links to /archived-session');
    assert_contains('href="/session?agent_session_id=conv-live-1"', $html, 'a live row links to /session');
    assert_contains('href="/session?agent_session_id=conv-bare"', $html, 'a row with an unknown archived state links to /session');
    assert_contains('href="/archived-session?agent_session_id=conv-five"', $html, 'a case 5 row links like the others');
    assert_equal(3, substr_count($html, '/archived-session?agent_session_id='), 'only the archived rows link to the archived page');
    assert_true(!str_contains($html, 'agent_session_id=2996') && !str_contains($html, 'agent_session_id=null') && !str_contains($html, 'agent_session_id="'), 'a plan item makes no conversation link');
    foreach (['Archived one', 'Live one', 'Five detail', 'The plan title', 'bare-session'] as $shown) {
        assert_contains($shown, $text, "\"{$shown}\" is shown");
    }
    assert_contains('2996', $text, 'the plan id is shown for the plan item');
    assert_equal(0, preg_match('/class="ui-embed"|<body class/', $html), 'a plain visit has no embed class');
    assert_true(preg_match('#<(input|select)[^>]*name="days"#', $html) === 1, 'the page has a days field');

    echo "Empty result\n";
    $scenario(leui_reply([]));
    $r = curl_request('GET', "{$base}/loose-ends");
    assert_equal(200, $r['status'], 'an empty reply renders');
    $text = leui_text($r['body']);
    assert_true(preg_match('/(Unfinished on an open plan|No task or plan|Waiting with nothing to wake it|Handoff not picked up|Continue elsewhere, never launched)\W{0,8}[1-9]/', $text) !== 1, 'no group shows a non-zero count');
    assert_true(!str_contains($r['body'], '/session?agent_session_id=') && !str_contains($r['body'], '/archived-session?agent_session_id='), 'no conversation links');

    echo "Escaping\n";
    $evil = '<script>alert(1)</script>';
    $scenario(leui_reply([leui_conv('no_task', ['title' => $evil, 'detail' => $evil, 'workdir' => $evil, 'session_name' => $evil, 'agent' => $evil, 'conversation_id' => '"><script>x</script>', 'archived' => false, 'status_line' => $evil, 'end_state' => $evil]),
        leui_plan(['title' => $evil, 'detail' => $evil, 'receiver' => $evil])]));
    $r = curl_request('GET', "{$base}/loose-ends");
    $html = $r['body'];
    assert_true(!str_contains($html, '<script>alert(1)</script>') && !str_contains($html, '<script>x</script>'), 'no host-supplied script tag appears raw');
    assert_contains('&lt;script&gt;alert(1)&lt;/script&gt;', $html, 'it appears escaped');
    assert_equal(0, preg_match('#href="[^"]*"><script#', $html), 'a hostile id cannot break out of its link');

    echo "Banners\n";
    $item = [leui_conv('no_task', ['archived' => false])];
    $scenario(leui_reply($item));
    $plain = str_replace($headings, '', leui_text(curl_request('GET', "{$base}/loose-ends")['body']));
    assert_true(stripos($plain, 'dibs') === false && stripos($plain, 'wake') === false, 'no Dibs or wake notice when both are ok');
    $scenario(leui_reply($item, 'off'));
    $r = curl_request('GET', "{$base}/loose-ends");
    assert_equal(200, $r['status'], 'dibs off: 200');
    assert_true(stripos(leui_text($r['body']), 'dibs') !== false, 'dibs off: a banner mentions Dibs');
    assert_contains('Detail text', $r['body'], 'dibs off: the items still show');
    $scenario(leui_reply($item, 'failed'));
    $text = leui_text(curl_request('GET', "{$base}/loose-ends")['body']);
    assert_true(stripos($text, 'dibs') !== false, 'dibs failed: a banner mentions Dibs');
    $scenario(leui_reply($item, 'ok', 'failed'));
    $text = str_replace($headings, '', leui_text(curl_request('GET', "{$base}/loose-ends")['body']));
    assert_true(stripos($text, 'wake') !== false, 'wakes failed: a banner mentions the wake queue');
    assert_true(stripos($text, 'dibs') === false, 'wakes failed: and not Dibs');
    $scenario(['ok' => false, 'message' => 'days must be <i>x</i>']);
    $r = curl_request('GET', "{$base}/loose-ends");
    assert_equal(200, $r['status'], 'a host refusal still renders the page');
    assert_contains('days must be &lt;i&gt;x&lt;/i&gt;', $r['body'], 'the host message is shown, escaped');
    $text = leui_text($r['body']);
    assert_true(stripos($text, 'No loose ends') === false, 'a refusal is not shown as an empty result');
    foreach ($headings as $heading) {
        assert_true(!str_contains($text, $heading), "a refusal shows no \"{$heading}\" group");
    }
    $r = curl_request('GET', "{$downBase}/loose-ends");
    assert_equal(200, $r['status'], 'an unreachable agent still renders the page');
    $text = leui_text($r['body']);
    assert_true(stripos($text, 'No loose ends') === false, 'an unreachable agent is not an empty result');
    assert_true(stripos($text, 'unavailable') !== false || stripos($text, 'unreachable') !== false || stripos($text, 'could not') !== false || stripos($text, 'failed') !== false, 'it shows a failure message');

    echo "days\n";
    $scenario(leui_reply([], 'ok', 'ok', 30));
    foreach (['7', '1', '365', '30'] as $days) {
        @unlink($log);
        $r = curl_request('GET', "{$base}/loose-ends?days={$days}");
        assert_equal(200, $r['status'], "days={$days}: 200");
        $sent = array_map($stripFrom, leui_requests($log));
        assert_equal([['action' => 'loose_ends', 'days' => (int)$days]], $sent, "days={$days}: one call carrying days as an integer");
        assert_true(is_int(($sent[0] ?? [])['days'] ?? null), "days={$days}: sent as an integer");
        assert_equal(1, preg_match('#<(input|select)[^>]*name="days"[^>]*value="' . $days . '"|<(input|select)[^>]*value="' . $days . '"[^>]*name="days"#', $r['body']), "days={$days}: the form keeps the value");
    }
    foreach (['0', '366', 'abc', '7x', '-1', '1.5', '1e2', '0007x'] as $bad) {
        @unlink($log);
        $r = curl_request('GET', "{$base}/loose-ends?days={$bad}");
        assert_equal(200, $r['status'], "days={$bad}: the page renders");
        assert_equal([], leui_requests($log), "days={$bad}: no host call is made");
        assert_true(stripos(leui_text($r['body']), 'days') !== false, "days={$bad}: an error mentions days");
        assert_true(stripos(leui_text($r['body']), 'No loose ends') === false, "days={$bad}: not shown as an empty result");
    }
    @unlink($log);
    curl_request('GET', "{$base}/loose-ends?days[]=7");
    assert_equal([], leui_requests($log), 'an array days makes no host call');

    echo "Embed and routing\n";
    $embed = curl_request('GET', "{$base}/loose-ends?embed=1")['body'];
    assert_contains('<body class="ui-embed">', $embed, 'embed=1 marks the body');
    assert_equal(0, preg_match('/<body class="ui-embed"/', curl_request('GET', "{$base}/loose-ends")['body']), 'a plain visit does not');
    assert_contains('name="embed"', $embed, 'the embed flag survives a days change (hidden field)');
    $scenario(leui_reply([leui_conv('no_task', ['conversation_id' => 'conv-embed', 'archived' => false])]));
    $embedLinks = curl_request('GET', "{$base}/loose-ends?embed=1")['body'];
    assert_contains('/session?agent_session_id=conv-embed', $embedLinks, 'embed: conversation links are still present');
    assert_equal(404, curl_request('POST', "{$base}/loose-ends")['status'], 'POST /loose-ends: not routed');
    $dash = curl_request('GET', "{$base}/")['body'];
    preg_match('#<section[^>]*id="ui-panel-archived".*?</section>#s', $dash, $m);
    $panel = $m[0] ?? '';
    assert_true($panel !== '', 'the Archived panel is found on the dashboard');
    assert_true(preg_match('#<a[^>]*href="/loose-ends"[^>]*>[^<]*Loose ends#', $panel) === 1, 'the Archived panel has a "Loose ends" link to /loose-ends');
    assert_true(preg_match('#<a[^>]*href="/history-search"[^>]*>[^<]*Search history#', $panel) === 1, 'beside the existing "Search history" link');
} finally {
    foreach ([$server, $downServer] as $s) {
        if ($s !== null) {
            proc_terminate($s['process']);
            proc_close($s['process']);
        }
    }
    stop_harness($agentHarness, $agentSocket);
    @unlink($log);
    @unlink($scenarioFile);
}

test_exit();
