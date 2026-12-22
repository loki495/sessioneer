<?php
declare(strict_types=1);
require __DIR__ . '/lib/retention.php';
require __DIR__ . '/lib/harness.php';
require __DIR__ . '/lib/http.php';
require __DIR__ . '/lib/free_port.php';

$socket = "$RET_ROOT/ui.sock";
$log = "$RET_ROOT/ui.log";
$scenario = "$RET_ROOT/ui.json";
$jar = "$RET_ROOT/cookies";
putenv('RET_UI_LOG=' . $log);
putenv('RET_UI_SCENARIO=' . $scenario);

function rui_requests(): array
{
    return array_map(static function (string $line): array {
        $r = json_decode($line, true); unset($r['from']); return $r;
    }, array_values(array_filter(explode("\n", (string)@file_get_contents($GLOBALS['log'])))));
}
function rui_row(string $id, string $status, ?int $approved = null): array
{
    return ['agent' => 'claude', 'conversation_id' => $id, 'session_name' => 'test-' . $id,
        'title' => '<script>unsafe()</script>', 'workdir' => '/tmp/<unsafe>', 'task_id' => 1,
        'archived_at' => 1900000000, 'last_seen_at' => 1900000000, 'pinned' => $status === 'pinned',
        'status' => $status, 'eligible_at' => 2000000000, 'task_state' => 'OPEN', 'parent_state' => null,
        'approved_at' => $approved, 'entries' => 2, 'snapshots' => 1];
}
function rui_scenario(string $dibs = 'ok'): void
{
    file_put_contents($GLOBALS['scenario'], json_encode(['ok' => true, 'days' => 30, 'dibs' => $dibs,
        'conversations' => [rui_row('approve-me', 'needs_approval'), rui_row('approved', 'needs_approval', 2000000000),
            rui_row('eligible', 'eligible'), rui_row('waiting', 'waiting'), rui_row('unknown', 'unknown'), rui_row('pinned', 'pinned')],
        'cleaned' => [['agent' => 'claude', 'conversation_id' => 'cleaned-one', 'reason' => 'closed', 'entries_removed' => 2, 'snapshots_removed' => 1, 'cleaned_at' => 1900000000]],
    ]));
}
rui_scenario();
$harness = start_harness([PHP_BINARY, __DIR__ . '/fixtures/retention_ui_agent.php'], $socket);
$port = test_free_port();
mkdir("$RET_ROOT/php-sessions", 0700);
$server = proc_open([PHP_BINARY, '-d', "session.save_path=$RET_ROOT/php-sessions", '-S', "127.0.0.1:$port", '-t', dirname(__DIR__) . '/public', dirname(__DIR__) . '/public/index.php'],
    [0 => ['file', '/dev/null', 'r'], 1 => ['file', "$RET_ROOT/web.log", 'a'], 2 => ['file', "$RET_ROOT/web.log", 'a']], $pipes, null,
    array_merge(getenv(), ['SESSIONEER_AGENT_SOCKET' => $socket]));
if (!is_resource($server)) { stop_harness($harness, $socket); throw new RuntimeException('Cannot start isolated web server'); }
$base = "http://127.0.0.1:$port";
$deadline = microtime(true) + 3;
do {
    $conn = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
    if (is_resource($conn)) { fclose($conn); break; }
    usleep(20000);
} while (microtime(true) < $deadline);
try {
    ret_case('Retention GET renders all groups, escaped fields, controls and one host call', static function () use ($base, $jar, $log): void {
        @unlink($log);
        $r = curl_request('GET', "$base/history-retention?embed=1", [], $jar);
        assert_equal(200, $r['status'], 'retention route');
        $html = $r['body'];
        foreach (['Needs approval', 'Eligible', 'Waiting', 'Dibs unreadable', 'Kept', 'Recently cleaned', 'Approve cleanup', 'Revoke approval', 'Keep', 'Unkeep', 'cleaned-one'] as $label) assert_contains($label, $html, "page includes $label");
        assert_contains('&lt;script&gt;unsafe()&lt;/script&gt;', $html, 'host title escaped');
        assert_true(!str_contains($html, '<script>unsafe()'), 'host cannot inject script');
        assert_contains('<body class="ui-embed">', $html, 'embed body');
        preg_match_all('#<form\b[^>]*>.*?</form>#si', $html, $forms);
        assert_true(count($forms[0]) >= 6, 'conversation action forms exist');
        foreach ($forms[0] as $form) {
            assert_true(preg_match('/method=["\x27]post["\x27]/i', $form) === 1, 'form POST');
            foreach (['csrf_token', 'agent', 'conversation_id', 'embed'] as $field) assert_contains('name="' . $field . '"', $form, "form includes $field");
        }
        assert_true(str_contains($html, '2033') || str_contains($html, '2000000000'), 'waiting displays eligible date');
        assert_equal([['action' => 'retention_list']], rui_requests(), 'one list call on GET');
        $search = curl_request('GET', "$base/history-search")['body'];
        assert_true(preg_match('#<a[^>]*href="/history-retention[^"\s]*"[^>]*>\s*Retention\s*</a>#', $search) === 1, 'history search links Retention');
    });

    ret_case('POST requires both session CSRF and same origin before any host call', static function () use ($base, $jar, $log): void {
        $html = curl_request('GET', "$base/history-retention", [], $jar)['body'];
        preg_match('/name="csrf_token"[^>]*value="([^"]+)"/', $html, $m);
        $token = html_entity_decode($m[1] ?? '');
        assert_true($token !== '', 'CSRF token available');
        foreach ([['op' => 'approve'], ['op' => 'approve', 'csrf_token' => 'wrong'], ['op' => 'approve', 'csrf_token' => $token, 'cross' => true]] as $fields) {
            @unlink($log);
            $headers = isset($fields['cross']) ? ['-H', 'Origin: https://evil.example'] : [];
            unset($fields['cross']);
            $r = curl_request('POST', "$base/history-retention", array_merge($headers, ['-d', http_build_query($fields + ['agent' => 'claude', 'conversation_id' => 'approve-me'])]), $jar);
            assert_equal(403, $r['status'], 'CSRF/origin refusal is 403');
            assert_equal([], rui_requests(), 'no host call for rejected POST');
        }
    });

    ret_case('POST operations map to host actions and refresh once, preserving embed', static function () use ($base, $jar, $log): void {
        $html = curl_request('GET', "$base/history-retention", [], $jar)['body'];
        preg_match('/name="csrf_token"[^>]*value="([^"]+)"/', $html, $m);
        $token = html_entity_decode($m[1] ?? '');
        foreach (['approve' => ['action' => 'retention_approve'], 'revoke' => ['action' => 'retention_revoke'], 'keep' => ['action' => 'retention_pin', 'pinned' => true], 'unkeep' => ['action' => 'retention_pin', 'pinned' => false]] as $op => $expected) {
            @unlink($log);
            $r = curl_request('POST', "$base/history-retention", ['-d', http_build_query(['op' => $op, 'agent' => 'claude', 'conversation_id' => 'approve-me', 'csrf_token' => $token, 'embed' => '1'])], $jar);
            assert_equal(200, $r['status'], "$op renders result");
            $calls = rui_requests();
            $first = $calls[0] ?? []; ksort($first);
            $expected += ['agent' => 'claude', 'conversation_id' => 'approve-me']; ksort($expected);
            assert_equal($expected, $first, "$op request shape");
            assert_equal([['action' => 'retention_list']], array_slice($calls, 1), "$op fetches fresh list once");
            assert_contains('<body class="ui-embed">', $r['body'], "$op retains embed");
        }
        @unlink($log);
        $r = curl_request('POST', "$base/history-retention", ['-d', http_build_query(['op' => 'delete-all', 'csrf_token' => $token])], $jar);
        assert_equal(200, $r['status'], 'unknown op handled');
        assert_equal([], array_values(array_filter(rui_requests(), static fn (array $r): bool => $r['action'] !== 'retention_list')), 'unknown op makes no write call');
        assert_true((bool)preg_match('/unknown|invalid|unsupported/i', $r['body']), 'unknown op displays error');
    });

    ret_case('Off/failed Dibs and host errors are visible without 500', static function () use ($base, $scenario): void {
        foreach (['off', 'failed'] as $state) {
            rui_scenario($state);
            $r = curl_request('GET', "$base/history-retention");
            assert_equal(200, $r['status'], "$state renders");
            assert_true((bool)preg_match('/Dibs[^<]*(off|failed|unavailable|unreadable|configured)|not configured/i', $r['body']), "$state banner explains Dibs");
        }
        file_put_contents($scenario, json_encode(['ok' => false, 'message' => 'Retention unavailable <b>safe</b>']));
        $r = curl_request('GET', "$base/history-retention");
        assert_equal(200, $r['status'], 'host refusal page');
        assert_contains('Retention unavailable &lt;b&gt;safe&lt;/b&gt;', $r['body'], 'host error escaped');
    });
} finally {
    proc_terminate($server); proc_close($server);
    stop_harness($harness, $socket);
}
test_exit();
