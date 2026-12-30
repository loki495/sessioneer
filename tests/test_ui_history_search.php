<?php
declare(strict_types=1);

/**
 * The web side of the History search page, against a fake host agent (tests/fixtures/history_search_ui_agent.php,
 * scenario replies written by this test; never a real agent, history database or tmux): GET /history-search with no
 * query (the form only, no host call), with results (every field escaped, archived rows link to /archived-session,
 * live and unknown ones to /session, the conversation id urlencoded), the exact request the host sees for every form
 * field (dates as YYYY-MM-DD with until covering the whole day, task as an integer, empty fields left out), no
 * results, a truncated reply, a host refusal, the agent down, the embed=1 variant, routing (POST not routed), and the
 * dashboard's Archived panel link "Search history" to /history-search.
 */

require __DIR__ . '/lib/assert.php';
require __DIR__ . '/lib/harness.php';
require __DIR__ . '/lib/http.php';
require __DIR__ . '/lib/free_port.php';

/** @return array{process: resource, port: int}|null */
function hsui_start_server(string $agentSocket): ?array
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
function hsui_requests(string $log): array
{
    return array_map(static fn (string $l): array => json_decode($l, true), array_values(array_filter(explode("\n", (string)@file_get_contents($log)))));
}

/** @param array<string, mixed> $over @return array<string, mixed> */
function hsui_match(array $over = []): array
{
    return $over + ['agent' => 'claude', 'conversation_id' => 'conv-live-1', 'entry_id' => 7, 'role' => 'user', 'kind' => 'text', 'tool_name' => null, 'at' => 1766400000,
        'snippet' => 'deploy the zebra service', 'session_name' => 'claude-headless-1', 'title' => 'Alpha', 'workdir' => '/w/a', 'task_id' => 3036, 'archived' => false];
}

$agentSocket = sys_get_temp_dir() . '/sessioneer-test-ui-history-search-agent.sock';
$log = sys_get_temp_dir() . '/sessioneer-test-ui-history-search.log';
$scenarioFile = sys_get_temp_dir() . '/sessioneer-test-ui-history-search-scenario.json';
@unlink($log);
putenv('HS_UI_LOG=' . $log);
putenv('HS_UI_SCENARIO=' . $scenarioFile);
/** @param array<string, mixed> $reply */
$scenario = static function (array $reply) use ($scenarioFile): void {
    file_put_contents($scenarioFile, json_encode($reply));
};
$scenario(['ok' => true, 'matches' => [], 'truncated' => false]);

$agentHarness = start_harness(['php', __DIR__ . '/fixtures/history_search_ui_agent.php'], $agentSocket);
$server = hsui_start_server($agentSocket);
$downServer = hsui_start_server(sys_get_temp_dir() . '/sessioneer-test-ui-history-search-no-such-agent.sock');

if ($server === null || $downServer === null) {
    fwrite(STDERR, "history search: could not start php -S\n");
    stop_harness($agentHarness, $agentSocket);
    exit(1);
}

$base = "http://127.0.0.1:{$server['port']}";
$downBase = "http://127.0.0.1:{$downServer['port']}";

try {
    echo "Empty query: the form only\n";
    @unlink($log);
    $r = curl_request('GET', "{$base}/history-search");
    $html = $r['body'];
    assert_equal(200, $r['status'], 'GET /history-search: 200');
    assert_contains('<title>', $html, 'a full page with a title');
    assert_true(stripos($html, 'History search') !== false, 'the page names itself');
    assert_true(preg_match('#<form[^>]*method="get"#i', $html) === 1, 'a GET form');
    foreach (['q', 'agent', 'workdir', 'task', 'since', 'until'] as $field) {
        assert_true(preg_match('#<(input|select)[^>]*name="' . $field . '"#', $html) === 1, "the form has a {$field} field");
    }
    assert_equal([], hsui_requests($log), 'no host call without a query');
    assert_true(!str_contains($html, 'No history matches') && !str_contains($html, '/archived-session?'), 'no results area content');
    foreach (['?q=', '?q=%20%20', '?q=+&agent=claude'] as $blank) {
        $r = curl_request('GET', "{$base}/history-search{$blank}");
        assert_equal(200, $r['status'], "{$blank}: 200");
        assert_true(!str_contains($r['body'], 'No history matches'), "{$blank}: a blank query shows the form only");
    }
    assert_equal([], hsui_requests($log), 'a blank query never reaches the host');
    assert_equal(0, preg_match('/class="ui-embed"|<body class/', $html), 'a plain visit has no embed class');

    echo "Results\n";
    $scenario(['ok' => true, 'truncated' => false, 'matches' => [
        hsui_match(['conversation_id' => 'conv/a&b c', 'archived' => true, 'title' => 'Archived one', 'snippet' => 'found <b>zebra</b> here']),
        hsui_match(['conversation_id' => 'conv-live-1', 'archived' => false, 'agent' => 'codex', 'role' => 'assistant']),
        hsui_match(['conversation_id' => 'conv-bare', 'archived' => null, 'session_name' => null, 'title' => null, 'workdir' => null, 'task_id' => null, 'at' => null]),
    ]]);
    @unlink($log);
    $r = curl_request('GET', "{$base}/history-search?q=zebra");
    $html = $r['body'];
    assert_equal(200, $r['status'], 'results: 200');
    assert_contains('href="/archived-session?agent_session_id=' . urlencode('conv/a&b c') . '"', $html, 'an archived row links to /archived-session with the urlencoded id');
    assert_contains('href="/session?agent_session_id=conv-live-1"', $html, 'a live row links to /session');
    assert_contains('href="/session?agent_session_id=conv-bare"', $html, 'a row with unknown archived state links to /session');
    assert_equal(1, substr_count($html, '/archived-session?agent_session_id='), 'only the archived row links to the archived page');
    assert_contains('Archived one', $html, 'the title is shown');
    assert_contains('deploy the zebra service', $html, 'the snippet is shown');
    assert_contains('&lt;b&gt;zebra&lt;/b&gt;', $html, 'markup in a snippet is escaped');
    assert_true(!str_contains($html, '<b>zebra</b>'), '... and never rendered');
    assert_contains('value="zebra"', $html, 'the query stays in the form');
    assert_true(!str_contains($html, 'No history matches'), 'no empty message when there are results');
    assert_equal([['action' => 'history_search', 'q' => 'zebra']], array_map(static function (array $r): array { unset($r['from']); return $r; }, hsui_requests($log)), 'the host got q and nothing else');

    echo "Escaping\n";
    $evil = '<script>alert(1)</script>';
    $scenario(['ok' => true, 'truncated' => false, 'matches' => [hsui_match([
        'title' => $evil, 'snippet' => $evil, 'workdir' => $evil, 'session_name' => $evil, 'agent' => $evil, 'role' => $evil, 'conversation_id' => '"><script>x</script>', 'archived' => false,
    ])]]);
    $r = curl_request('GET', "{$base}/history-search?q=" . urlencode($evil));
    $html = $r['body'];
    assert_true(!str_contains($html, '<script>alert(1)</script>') && !str_contains($html, '<script>x</script>'), 'no host-supplied or query-supplied script tag appears raw');
    assert_contains('&lt;script&gt;alert(1)&lt;/script&gt;', $html, 'it appears escaped');
    assert_equal(0, preg_match('#href="[^"]*"><script#', $html), 'a hostile id cannot break out of its link');
    assert_contains('value="&lt;script&gt;alert(1)&lt;/script&gt;"', $html, 'the query is escaped in the form field');

    echo "No results, truncated, refusal\n";
    $scenario(['ok' => true, 'matches' => [], 'truncated' => false]);
    assert_contains('No history matches', curl_request('GET', "{$base}/history-search?q=zebra")['body'], 'an empty reply says so');
    $scenario(['ok' => true, 'truncated' => true, 'matches' => [hsui_match()]]);
    $html = curl_request('GET', "{$base}/history-search?q=zebra")['body'];
    assert_true(stripos($html, 'more') !== false || stripos($html, 'truncated') !== false || stripos($html, 'narrow') !== false, 'a truncated reply tells the reader there is more');
    $scenario(['ok' => false, 'message' => 'since must be an integer >= 0 <i>x</i>']);
    $r = curl_request('GET', "{$base}/history-search?q=zebra");
    assert_equal(200, $r['status'], 'a host refusal still renders the page');
    assert_contains('since must be an integer &gt;= 0 &lt;i&gt;x&lt;/i&gt;', $r['body'], 'the host message is shown, escaped');
    assert_true(!str_contains($r['body'], 'No history matches'), 'a refusal is not shown as an empty result');
    assert_true(preg_match('#<(input|select)[^>]*name="q"#', $r['body']) === 1, '... and the form stays');

    echo "The request each field produces\n";
    $scenario(['ok' => true, 'matches' => [], 'truncated' => false]);
    $stripFrom = static function (array $r): array { unset($r['from']); ksort($r); return $r; };
    @unlink($log);
    curl_request('GET', "{$base}/history-search?q=zebra+giraffe&agent=codex&workdir=%2Fw%2Fa&task=3036");
    assert_equal([['action' => 'history_search', 'agent' => 'codex', 'q' => 'zebra giraffe', 'task_id' => 3036, 'workdir' => '/w/a']], array_map($stripFrom, hsui_requests($log)), 'agent, workdir and task are passed on, task as an integer');
    @unlink($log);
    curl_request('GET', "{$base}/history-search?q=zebra&agent=&workdir=&task=&since=&until=");
    assert_equal([['action' => 'history_search', 'q' => 'zebra']], array_map($stripFrom, hsui_requests($log)), 'empty fields are left out of the request');
    @unlink($log);
    curl_request('GET', "{$base}/history-search?q=zebra&since=2026-12-01&until=2026-12-01");
    $sent = hsui_requests($log)[0] ?? [];
    $utc = strtotime('2026-12-01 00:00:00 UTC');
    assert_true(is_int($sent['since'] ?? null) && abs($sent['since'] - $utc) <= 86400, 'since is the start of its day (got ' . json_encode($sent['since'] ?? null) . ')');
    assert_true(is_int($sent['until'] ?? null) && ($sent['until'] - ($sent['since'] ?? 0)) >= 86399 && ($sent['until'] - ($sent['since'] ?? 0)) <= 86400, 'until is the end of the same day: it covers the whole day');
    @unlink($log);
    curl_request('GET', "{$base}/history-search?q=zebra&until=2026-12-01");
    $sent = hsui_requests($log)[0] ?? [];
    assert_true(!array_key_exists('since', $sent) && is_int($sent['until'] ?? null) && $sent['until'] >= $utc + 86399 - 86400, 'until alone sends only until');
    foreach (['since=notadate', 'until=2026-13-45', 'since=12/01/2026', 'task=abc', 'task=0', 'task=-3', 'task=1.5'] as $bad) {
        @unlink($log);
        $r = curl_request('GET', "{$base}/history-search?q=zebra&{$bad}");
        assert_equal(200, $r['status'], "{$bad}: the page renders");
        $sentBad = hsui_requests($log);
        assert_true($sentBad === [] || (!isset($sentBad[0]['task_id']) || $sentBad[0]['task_id'] >= 1), "{$bad}: nothing invalid is sent to the host as a number");
        assert_true(preg_match('/\d{10}/', json_encode($sentBad[0] ?? [])) === 0 || !str_starts_with($bad, 'since=notadate'), "{$bad}: not turned into a timestamp");
    }
    @unlink($log);
    curl_request('GET', "{$base}/history-search?q=" . urlencode(str_repeat('a', 201)));
    $sentLong = hsui_requests($log);
    assert_true($sentLong === [] || strlen((string)($sentLong[0]['q'] ?? '')) <= 200, 'an over-long query is not sent as it is');

    echo "Agent down and embed\n";
    $r = curl_request('GET', "{$downBase}/history-search?q=zebra");
    assert_equal(200, $r['status'], 'an unreachable agent still renders the page');
    assert_true(!str_contains($r['body'], 'No history matches'), 'an unreachable agent is not an empty result');
    assert_true(stripos($r['body'], 'unavailable') !== false || stripos($r['body'], 'unreachable') !== false || stripos($r['body'], 'could not') !== false || stripos($r['body'], 'failed') !== false, 'it shows a failure message');
    $embed = curl_request('GET', "{$base}/history-search?q=zebra&embed=1")['body'];
    assert_contains('<body class="ui-embed">', $embed, 'embed=1 marks the body');
    assert_equal(0, preg_match('/<body class="ui-embed"/', curl_request('GET', "{$base}/history-search?q=zebra")['body']), 'a plain visit does not');
    assert_contains('name="embed"', curl_request('GET', "{$base}/history-search?embed=1")['body'], 'the embed flag survives a new search (hidden field)');

    echo "Routing and links\n";
    assert_equal(404, curl_request('POST', "{$base}/history-search")['status'], 'POST /history-search: not routed');
    $dash = curl_request('GET', "{$base}/")['body'];
    preg_match('#<section[^>]*id="ui-panel-archived".*?</section>#s', $dash, $m);
    $panel = $m[0] ?? '';
    assert_true($panel !== '', 'the Archived panel is found on the dashboard');
    assert_true(preg_match('#<a[^>]*href="/history-search"[^>]*>[^<]*Search history#', $panel) === 1, 'the Archived panel has a "Search history" link to /history-search');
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
