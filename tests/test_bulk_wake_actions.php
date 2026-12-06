<?php

declare(strict_types=1);

/**
 * Selected-session wake actions through the real host and HTTP front controller.
 * WakeRig supplies an isolated fake at queue, and ms_env isolates every session store.
 * No test starts a real agent or schedules a real job.
 */
require __DIR__ . '/lib/multi_send.php';
require __DIR__ . '/lib/wake_fixture.php';
require __DIR__ . '/lib/http.php';
require __DIR__ . '/lib/harness.php';
require __DIR__ . '/lib/free_port.php';

$rig = new WakeRig('bulk-wake-actions', 'UTC');
$root = ms_env('bulk-wake-actions');
// The scheduler may verify atd; do not inspect or invoke the host's service.
putenv('SESSIONEER_ATD_CHECK_CMD=true');
require_once dirname(__DIR__) . '/host-agent/lib/Sessions.php';

use HostAgent\Stores\SidecarStore;

$socket = $root . '/agent.sock';
$harness = start_harness([PHP_BINARY, dirname(__DIR__) . '/host-agent/agent.php'], $socket);
$GLOBALS['__ms_processes'][] = $harness;
$port = test_free_port();
$public = dirname(__DIR__) . '/public';
$web = proc_open(
    [PHP_BINARY, '-d', 'session.save_path=' . $root, '-S', "127.0.0.1:{$port}", '-t', $public, $public . '/index.php'],
    [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', $root . '/web.log', 'w']],
    $pipes,
    null,
    array_merge(getenv(), ['SESSIONEER_AGENT_SOCKET' => $socket])
);
$GLOBALS['__ms_processes'][] = $web;
wait_until(static function () use ($port): bool {
    $c = @fsockopen('127.0.0.1', $port, $errno, $error, 0.2);
    return is_resource($c) && fclose($c);
}, 3.0);
$base = "http://127.0.0.1:{$port}";
$jar = $root . '/cookies';
$page = curl_request('GET', $base . '/', ['--max-time', '20'], $jar);
$csrf = preg_match('/id="ui-app" data-csrf="([^"]+)"/', $page['body'], $matches) === 1 ? $matches[1] : '';
assert_true($page['status'] === 200 && $csrf !== '', 'web dashboard supplies a CSRF token');

/** @return array{status:int, body:mixed} */
$post = static function (array $fields, bool $token = true) use ($base, $jar, $csrf): array {
    $reply = curl_request('POST', $base . '/action', ['--max-time', '30', '-d', http_build_query($fields + ($token ? ['csrf_token' => $csrf] : []))], $jar);
    return ['status' => $reply['status'], 'body' => json_decode($reply['body'], true)];
};
$creates = static fn (): int => count(array_filter($rig->calls(), static fn (string $call): bool => str_starts_with($call, '-t ')));
$when = intdiv(time(), 60) * 60 + 7200;
$idle = ms_claude($root, ['status' => 'idle']);
$working = ms_claude($root, ['status' => 'working']);
$noConversation = ms_claude($root, ['status' => 'idle'], ['agent_session_id' => null]);
$idleId = (string)(SidecarStore::read_sidecar($idle)['agent_session_id'] ?? '');
$workingId = (string)(SidecarStore::read_sidecar($working)['agent_session_id'] ?? '');
assert_true(isset(inbox_listed()[$idle], inbox_listed()[$working]), 'isolated fixture exposes the two selected sessions');
$missing = 'claude-headless-missing';
$check = static fn (mixed $names): array => dispatch_action(['action' => 'bulk_wake_check', 'sessions' => $names]);
$schedule = static fn (array $fields): array => dispatch_action(['action' => 'bulk_wake_schedule'] + $fields);
$valid = ['session' => $idle, 'conversation' => $idleId, 'at' => $when, 'text' => "Continue the work.\nThen report."];

try {
    inbox_group('wake check validates input and never creates jobs', static function () use ($check, $creates): void {
        foreach ([null, 'invalid', [], [''], ['ok', 4], array_fill(0, 21, 'name')] as $value) {
            $reply = $check($value);
            assert_equal(false, $reply['ok'] ?? null, 'invalid check input is refused');
        }
        assert_equal(0, $creates(), 'checking never creates an at job');
    });

    inbox_group('wake check preserves recipients and checks the fresh conversation', static function () use ($check, $idle, $working, $missing, $idleId, $workingId, $creates, $noConversation): void {
        $reply = $check([$working, $missing, $idle, $noConversation]);
        assert_equal(true, $reply['ok'] ?? null, 'the selected sessions are checked');
        assert_equal([$working, $missing, $idle, $noConversation], array_column($reply['rows'] ?? [], 'session'), 'every requested recipient appears in order, including gone');
        $rows = array_column($reply['rows'] ?? [], null, 'session');
        assert_equal($idleId, $rows[$idle]['conversation'] ?? null, 'the idle conversation ID is returned');
        assert_equal($workingId, $rows[$working]['conversation'] ?? null, 'the working conversation ID is returned');
        assert_equal(true, $rows[$working]['eligible'] ?? null, 'a working selected session can be scheduled');
        assert_equal(false, $rows[$missing]['eligible'] ?? null, 'the missing session is unavailable');
        assert_equal(false, $rows[$noConversation]['eligible'] ?? null, 'a session with no conversation is unavailable');
        assert_true(empty($rows[$noConversation]['conversation']), 'the session without a conversation carries no usable ID');
        assert_equal(0, $creates(), 'fresh checking alone does not schedule');
    });

    inbox_group('wake scheduling rejects bad input and stale identities', static function () use ($schedule, $valid, $idle, $when, $creates): void {
        foreach ([
            'no session' => array_diff_key($valid, ['session' => 1]),
            'empty session' => ['session' => ''] + $valid,
            'null session' => ['session' => null] + $valid,
            'numeric session' => ['session' => 1] + $valid,
            'array session' => ['session' => ['not-a-name']] + $valid,
            'boolean session' => ['session' => true] + $valid,
            'no conversation' => array_diff_key($valid, ['conversation' => 1]),
            'empty conversation' => ['conversation' => ''] + $valid,
            'null conversation' => ['conversation' => null] + $valid,
            'numeric conversation' => ['conversation' => 1] + $valid,
            'array conversation' => ['conversation' => ['invalid']] + $valid,
            'boolean conversation' => ['conversation' => true] + $valid,
            'wrong conversation' => ['conversation' => 'old-conversation'] + $valid,
            'gone session' => ['session' => 'claude-headless-gone'] + $valid,
            'no prompt' => ['text' => ''] + $valid,
            'non-string prompt' => ['text' => ['invalid']] + $valid,
            'oversize prompt' => ['text' => str_repeat('x', \HostAgent\Services\SessionWakeService::MAX_PROMPT_CHARS + 1)] + $valid,
            'no timestamp' => array_diff_key($valid, ['at' => 1]),
            'bad timestamp' => ['at' => 'not-a-time'] + $valid,
            'array timestamp' => ['at' => [time() + 3600]] + $valid,
            'float timestamp' => ['at' => (float)$when + 0.5] + $valid,
            'scientific timestamp' => ['at' => '1.8e9'] + $valid,
            'true timestamp' => ['at' => true] + $valid,
            'false timestamp' => ['at' => false] + $valid,
            'past timestamp' => ['at' => time() - 60] + $valid,
            'timestamp outside the supported window' => ['at' => time() + 31 * 86400] + $valid,
        ] as $label => $fields) {
            assert_equal(false, $schedule($fields)['ok'] ?? null, "{$label}: refused");
        }
        $old = SidecarStore::read_sidecar($idle);
        SidecarStore::write_sidecar($idle, ['agent_session_id' => 'bbbbbbbb-0000-4000-8000-000000000001'] + $old);
        assert_equal(false, $schedule($valid)['ok'] ?? null, 'reusing the same session name for a new conversation is refused');
        SidecarStore::write_sidecar($idle, $old);
        assert_equal(0, $creates(), 'invalid and stale requests create no jobs');
        assert_true($idle !== '' && $when > time(), 'fixture has a real selected name and future time');
    });

    inbox_group('HTTP guards reject unconfirmed requests', static function () use ($post, $valid, $creates, $base, $jar, $csrf): void {
        foreach (['bulk_wake_check' => ['sessions' => [$valid['session']]], 'bulk_wake_schedule' => $valid] as $action => $fields) {
            $reply = $post(['action' => $action] + $fields, false);
            assert_equal(403, $reply['status'], "{$action}: no CSRF token is refused");
            $encoded = http_build_query(['action' => $action, 'csrf_token' => $csrf] + $fields);
            assert_equal(403, curl_request('POST', $base . '/action', ['-H', 'Origin: http://attacker.example', '-d', $encoded], $jar)['status'], "{$action}: cross-origin request is refused");
            assert_equal(405, curl_request('GET', $base . '/action?' . $encoded, [], $jar)['status'], "{$action}: GET is refused");
        }
        assert_equal(0, $creates(), 'refused HTTP requests create no jobs');
    });

    inbox_group('HTTP rejects malformed schedule fields without creating jobs', static function () use ($post, $valid, $creates): void {
        foreach ([
            'missing session' => array_diff_key($valid, ['session' => 1]),
            'array session' => ['session' => ['unexpected']] + $valid,
            'missing conversation' => array_diff_key($valid, ['conversation' => 1]),
            'invalid timestamp' => ['at' => '123not-a-timestamp'] + $valid,
            'missing timestamp' => array_diff_key($valid, ['at' => 1]),
            'array timestamp' => ['at' => [$valid['at']]] + $valid,
            'floating point timestamp' => ['at' => '1800000000.5'] + $valid,
            'scientific timestamp' => ['at' => '1.8e9'] + $valid,
            'array conversation' => ['conversation' => ['unexpected']] + $valid,
            'array message' => ['text' => ['unexpected']] + $valid,
            'oversize message' => ['text' => str_repeat('x', \HostAgent\Services\SessionWakeService::MAX_PROMPT_CHARS + 1)] + $valid,
        ] as $label => $fields) {
            $reply = $post(['action' => 'bulk_wake_schedule'] + $fields);
            assert_true($reply['status'] < 500, "{$label}: handled without server error");
            assert_equal(false, $reply['body']['ok'] ?? null, "{$label}: refused");
        }
        assert_equal(0, $creates(), 'malformed HTTP fields create no jobs');
    });

    inbox_group('a previously checked recipient that disappears is not scheduled', static function () use ($root, $check, $schedule, $when, $creates): void {
        $name = ms_claude($root);
        $old = SidecarStore::read_sidecar($name);
        $conversation = (string)($old['agent_session_id'] ?? '');
        $checked = $check([$name]);
        assert_equal($conversation, $checked['rows'][0]['conversation'] ?? null, 'the conversation is captured in the earlier check');
        // An isolated tmux socket has no such session, but the sidecar remains in the test store.
        SidecarStore::write_sidecar($name, ['runtime' => 'tmux'] + $old);
        assert_true(SidecarStore::read_sidecar($name) !== null, 'the stale sidecar remains');
        assert_true(!isset(inbox_listed()[$name]), 'the session no longer appears in the live listing');
        $reply = $schedule(['session' => $name, 'conversation' => $conversation, 'at' => $when, 'text' => 'continue']);
        assert_equal(false, $reply['ok'] ?? null, 'the disappeared session is refused despite its sidecar');
        assert_equal(0, $creates(), 'the disappeared session creates no job');
    });

    inbox_group('a fresh check cannot trust a cached listing after a session disappears', static function () use ($root, $check, $creates): void {
        $name = ms_claude($root);
        $sidecar = SidecarStore::read_sidecar($name);
        $listing = inbox_listed();
        assert_true(isset($listing[$name]), 'the selected session initially appears in the real isolated listing');
        if (!isset($listing[$name]) || !is_array($sidecar)) { return; }
        // Prime the same cache used for a tracked listing, with the current row,
        // then make that row stale while leaving its conversation sidecar intact.
        putenv('SESSION_LIST_CACHE_TTL_SECONDS=60');
        try {
            \HostAgent\Stores\SessionListCacheStore::write(['sessions' => [$listing[$name]], 'bare' => []]);
            SidecarStore::write_sidecar($name, ['runtime' => 'tmux'] + $sidecar);
            assert_true(SidecarStore::read_sidecar($name) !== null, 'the stale sidecar is still present');
            assert_true(isset(inbox_listed()[$name]), 'the ordinary listing is demonstrably served stale from cache');
            $result = $check([$name]);
            assert_equal(true, $result['ok'] ?? null, 'the confirmation check returns a result');
            assert_equal(false, $result['rows'][0]['eligible'] ?? null, 'the freshly checked recipient is unavailable');
            assert_true(empty($result['rows'][0]['conversation']), 'the stale cached conversation is not offered for scheduling');
            assert_equal(0, $creates(), 'checking the stale selection creates no job');
        } finally {
            \HostAgent\Stores\SessionListCacheStore::clear();
            putenv('SESSION_LIST_CACHE_TTL_SECONDS=0');
        }
    });

    inbox_group('a tracked session cannot schedule user-voiced wake messages', static function () use ($schedule, $valid, $working, $creates): void {
        $result = $schedule(['from' => $working] + $valid);
        assert_equal(false, $result['ok'] ?? null, 'a request identifying a tracked sender is refused');
        assert_equal(0, $creates(), 'the tracked sender creates no job');
        // The following HTTP test proves the same request without from succeeds.
    });

    inbox_group('HTTP maps check and schedule fields; repeats return the existing job', static function () use ($post, $valid, $idle, $idleId, $when, $creates): void {
        $check = $post(['action' => 'bulk_wake_check', 'sessions' => [$idle]]);
        assert_equal(200, $check['status'], 'check returns JSON over HTTP');
        assert_equal($idleId, $check['body']['rows'][0]['conversation'] ?? null, 'check returns the selected conversation ID over HTTP');
        assert_equal(0, $creates(), 'the HTTP check still creates nothing');
        $created = $post(['action' => 'bulk_wake_schedule'] + $valid);
        assert_equal(200, $created['status'], 'scheduling returns JSON over HTTP');
        assert_equal(true, $created['body']['ok'] ?? null, 'a confirmed request schedules the wake');
        assert_true(is_int($created['body']['job'] ?? null), 'it returns a job number');
        assert_equal($when, $created['body']['at'] ?? null, 'it returns the scheduled minute');
        assert_equal(1, $creates(), 'one fake at job was created');
        $repeat = $post(['action' => 'bulk_wake_schedule'] + $valid);
        assert_equal(true, $repeat['body']['ok'] ?? null, 'an identical confirmed repeat succeeds');
        assert_equal(true, $repeat['body']['existing'] ?? null, 'the repeat reports an existing wake');
        assert_equal($created['body']['job'] ?? null, $repeat['body']['job'] ?? null, 'the same job is returned');
        assert_equal(1, $creates(), 'the repeat does not create another job');
    });

    inbox_group('different prompts for the same conversation and minute remain distinct', static function () use ($post, $valid, $creates): void {
        $before = $creates();
        $reply = $post(['action' => 'bulk_wake_schedule', 'text' => 'A distinct message'] + $valid);
        assert_equal(true, $reply['body']['ok'] ?? null, 'a different prompt can be scheduled');
        assert_true(($reply['body']['existing'] ?? false) !== true, 'a different prompt is not mistaken for the earlier job');
        assert_equal($before + 1, $creates(), 'the distinct prompt creates its own fake job');
    });

    inbox_group('stopped atd health refuses scheduling without creating a job', static function () use ($schedule, $valid, $creates): void {
        $before = $creates();
        // This shell builtin is an isolated fake health check, never systemctl.
        putenv('SESSIONEER_ATD_CHECK_CMD=false');
        try {
            $reply = $schedule(['text' => 'No job while the fake daemon is stopped'] + $valid);
            assert_equal(false, $reply['ok'] ?? null, 'a stopped daemon is reported as a refusal');
            assert_equal($before, $creates(), 'a stopped daemon creates no at job');
        } finally {
            putenv('SESSIONEER_ATD_CHECK_CMD=true');
        }
    });

    inbox_group('at failure after creating a job is unknown and is not replayed', static function () use ($schedule, $valid, $rig, $creates): void {
        $wrapper = $rig->root . '/at-creates-then-fails';
        file_put_contents($wrapper, "#!/bin/sh\n" . escapeshellarg($rig->dir . '/at') . ' "$@"' . "\nstatus=\$?\nif [ \"\$1\" = -t ]; then exit 1; fi\nexit \"\$status\"\n");
        chmod($wrapper, 0700);
        putenv('AT_BIN=' . $wrapper);
        $before = $creates();
        try {
            $reply = $schedule(['text' => 'A job whose fake at process fails after creation'] + $valid);
            assert_true(($reply['noReply'] ?? false) === true || ($reply['unknown'] ?? false) === true, 'failure after a possibly successful create is unknown');
            assert_equal($before + 1, $creates(), 'the create was attempted once and not replayed');
        } finally {
            putenv('AT_BIN=' . $rig->dir . '/at');
        }
    });

    inbox_group('a failed queue inspection is a handled refusal', static function () use ($post, $valid, $rig, $creates): void {
        file_put_contents($rig->dir . '/fail-l', '');
        $before = $creates();
        $reply = $post(['action' => 'bulk_wake_schedule', 'text' => 'A different prompt'] + $valid);
        assert_true($reply['status'] < 500, 'queue failure is a handled HTTP result');
        assert_equal(false, $reply['body']['ok'] ?? null, 'queue failure is not reported as scheduled');
        assert_equal($before, $creates(), 'queue failure creates no job');
    });

    inbox_group('lost and malformed host replies remain unknown over HTTP', static function () use ($root, $valid): void {
        $replyFile = $root . '/fake-wake-reply';
        $log = $root . '/fake-wake-requests';
        file_put_contents($replyFile, '');
        $fakeSocket = $root . '/fake-replies.sock';
        $fake = start_harness([PHP_BINARY, __DIR__ . '/fixtures/bulk_wake_bad_reply.php', $replyFile, $log], $fakeSocket);
        $GLOBALS['__ms_processes'][] = $fake;
        $fakePort = test_free_port();
        $public = dirname(__DIR__) . '/public';
        $web = proc_open(
            [PHP_BINARY, '-d', 'session.save_path=' . $root, '-S', "127.0.0.1:{$fakePort}", '-t', $public, $public . '/index.php'],
            [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', $root . '/web-fake.log', 'w']],
            $pipes,
            null,
            array_merge(getenv(), ['SESSIONEER_AGENT_SOCKET' => $fakeSocket])
        );
        $GLOBALS['__ms_processes'][] = $web;
        wait_until(static function () use ($fakePort): bool {
            $c = @fsockopen('127.0.0.1', $fakePort, $errno, $error, 0.2);
            return is_resource($c) && fclose($c);
        }, 3.0);
        $base = "http://127.0.0.1:{$fakePort}";
        $jar = $root . '/cookies-fake';
        $page = curl_request('GET', $base . '/', ['--max-time', '20'], $jar);
        $csrf = preg_match('/id="ui-app" data-csrf="([^"]+)"/', $page['body'], $m) === 1 ? $m[1] : '';
        assert_true($page['status'] === 200 && $csrf !== '', 'fake-reply web server provides a valid CSRF token');
        foreach ([
            'connection closed without a reply' => '',
            'non-JSON reply' => 'not json',
            'success missing its job' => '{"ok":true}',
            'success missing existing' => json_encode(['ok' => true, 'job' => 101, 'at' => $valid['at']]),
            'success with non-boolean existing' => json_encode(['ok' => true, 'job' => 101, 'at' => $valid['at'], 'existing' => 'false']),
            'success with a different scheduled minute' => json_encode(['ok' => true, 'job' => 101, 'at' => $valid['at'] + 60, 'existing' => false]),
            'failure missing its reason' => '{"ok":false}',
        ] as $label => $payload) {
            file_put_contents($replyFile, $payload);
            $response = curl_request('POST', $base . '/action', ['--max-time', '30', '-d', http_build_query(['action' => 'bulk_wake_schedule', 'csrf_token' => $csrf] + $valid)], $jar);
            $body = json_decode($response['body'], true);
            assert_equal(200, $response['status'], "{$label}: the web response is handled");
            assert_equal(true, $body['noReply'] ?? null, "{$label}: the outcome is unknown");
        }
        $requests = @file($log, FILE_IGNORE_NEW_LINES) ?: [];
        assert_equal(7, count($requests), 'each uncertain response causes exactly one host request, with no replay');
        file_put_contents($replyFile, '{"ok":false,"message":"The host refused this request"}');
        $response = curl_request('POST', $base . '/action', ['--max-time', '30', '-d', http_build_query(['action' => 'bulk_wake_schedule', 'csrf_token' => $csrf] + $valid)], $jar);
        $body = json_decode($response['body'], true);
        assert_equal(false, $body['ok'] ?? null, 'an explicit host refusal stays a refusal');
        assert_true(($body['noReply'] ?? false) !== true, 'an explicit host refusal is not reported as unknown');
    });
} finally {
    $rig->cleanup();
}

test_exit();
