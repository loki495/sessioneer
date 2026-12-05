<?php

declare(strict_types=1);

/**
 * Multi-send and saved messages at the web level: `POST /action` through the real front controller, to the real host
 * agent (host-agent/agent.php behind tests/lib/socket_harness.php) and a real headless manager driving
 * tests/fixtures/fake_claude_stream. Written before the implementation, from the Contract only. Intent notes per group:
 *  - guards: the six actions need the CSRF token, the same origin and POST; a refused request sends and stores nothing;
 *  - bulk_check / bulk_send: form encoding maps to the host's types (`include_working` is `1` or absent, an absent
 *    roster is empty) and the host reply comes back unchanged;
 *  - saved messages: `include_recipients` is `1` or absent, `id` arrives as a string and acts on that entry only;
 *  - malformed input: a handled ok false, never a 5xx, nothing sent or stored; `1abc` is not id 1;
 *  - slow send: the web layer outlasts a hook that answers after 3 s on a dormant session;
 *  - degrade: an unreachable host agent is a handled JSON answer.
 */

require __DIR__ . '/lib/multi_send.php';
require __DIR__ . '/lib/http.php';
require __DIR__ . '/lib/harness.php';
require __DIR__ . '/lib/free_port.php';

$root = ms_env('ms-web');
require_once dirname(__DIR__) . '/host-agent/lib/Sessions.php';

use HostAgent\Stores\SessionStatusStore;

$m = start_manager($root, 'mgr', ['CLAUDE_HEADLESS_MAX_CHILDREN' => '30']);
ms_proxy($root, $m);
$socket = $root . '/agent.sock';
$harness = start_harness([PHP_BINARY, dirname(__DIR__) . '/host-agent/agent.php'], $socket);
$GLOBALS['__ms_processes'][] = $harness;

/** Starts the web app against $agentSocket and returns [base url, cookie jar, csrf token]. @return array{string, string, string} */
function web_start(string $root, string $agentSocket, string $label): array
{
    $port = test_free_port();
    $public = dirname(__DIR__) . '/public';
    $proc = proc_open(
        [PHP_BINARY, '-d', 'session.save_path=' . $root, '-S', "127.0.0.1:{$port}", '-t', $public, $public . '/index.php'],
        [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', "{$root}/web-{$label}.log", 'w']],
        $pipes,
        null,
        array_merge(getenv(), ['SESSIONEER_AGENT_SOCKET' => $agentSocket])
    );
    $GLOBALS['__ms_processes'][] = $proc;
    wait_until(static function () use ($port): bool {
        $c = @fsockopen('127.0.0.1', $port, $errno, $error, 0.2);

        return is_resource($c) && fclose($c);
    }, 3.0);
    $base = "http://127.0.0.1:{$port}";
    $jar = "{$root}/jar-{$label}";
    $page = curl_request('GET', "{$base}/", ['--max-time', '20'], $jar);
    $csrf = preg_match('/id="ui-app" data-csrf="([^"]+)"/', $page['body'], $match) === 1 ? $match[1] : '';
    assert_true($page['status'] === 200 && $csrf !== '', "web {$label}: the page renders with a CSRF token");

    return [$base, $jar, $csrf];
}

[$base, $jar, $csrf] = web_start($root, $socket, 'up');

/** @param array<string, mixed> $fields @return array{int, mixed} */
$post = static function (array $fields) use ($base, $jar, $csrf): array {
    $reply = curl_request('POST', $base . '/action', ['--max-time', '30', '-d', http_build_query($fields + ['csrf_token' => $csrf])], $jar);

    return [$reply['status'], json_decode($reply['body'], true)];
};
$ok = static function (array $fields) use ($post): array {
    [$status, $body] = $post($fields);
    assert_true($status === 200 && ($body['ok'] ?? null) === true, "{$fields['action']}: ok" . (($body['ok'] ?? null) === true ? '' : " - status {$status} " . substr((string)json_encode($body), 0, 200)));

    return is_array($body) ? $body : [];
};
$bad = static function (array $fields, string $label) use ($post): void {
    [$status, $body] = $post($fields);
    assert_true($status < 500, "{$label}: not a server error (status {$status})");
    ms_refused($body, $label);
};
$stored = static fn (): array => (array)(dispatch_action(['action' => 'canned_list'])['items'] ?? []);

inbox_group('guards: CSRF, origin and verb for the six actions', static function () use ($base, $jar, $csrf, $root, $m, $stored): void {
    $name = ms_claude($root);
    $before = $stored();
    $id = (int)($before[0]['id'] ?? 1);
    $cases = [
        'bulk_check' => ['sessions' => [$name]],
        'bulk_send' => ['session' => $name, 'text' => 'ZZGUARD note'],
        'canned_list' => [],
        'canned_save' => ['text' => 'ZZGUARD entry'],
        'canned_move' => ['id' => $id, 'direction' => 'down'],
        'canned_delete' => ['id' => $id],
    ];

    foreach ($cases as $action => $extra) {
        $fields = http_build_query(['action' => $action] + $extra);
        assert_equal(403, curl_request('POST', $base . '/action', ['-d', $fields], $jar)['status'], "{$action} without a CSRF token: 403");
        assert_equal(403, curl_request('POST', $base . '/action', ['-d', 'csrf_token=nope&' . $fields], $jar)['status'], "{$action} with a wrong CSRF token: 403");
        assert_equal(403, curl_request('POST', $base . '/action', ['-H', 'Origin: http://attacker.example', '-d', 'csrf_token=' . urlencode($csrf) . '&' . $fields], $jar)['status'], "{$action} from another origin: 403");
        assert_equal(405, curl_request('GET', $base . '/action?' . $fields, [], $jar)['status'], "GET {$action}: 405");
    }

    assert_equal([], ms_sends($root, $name), 'no refused request sent anything');
    assert_equal([], ms_delivered($m, 'ZZGUARD'), 'nothing reached Claude');
    assert_equal($before, $stored(), 'and the saved messages are unchanged');
});

inbox_group('bulk_check over the web', static function () use ($ok, $root): void {
    $a = ms_claude($root);
    $b = ms_claude($root, ['status' => 'working']);
    $body = $ok(['action' => 'bulk_check', 'sessions' => [$b, $a, 'claude-headless-nope', $b]]);
    assert_equal([$b, $a, 'claude-headless-nope'], array_column($body['rows'] ?? [], 'session'), 'request order, duplicates collapsed');
    assert_equal(['working', 'idle', 'gone'], array_column($body['rows'] ?? [], 'state'), 'states');
    assert_equal(dispatch_action(['action' => 'bulk_check', 'sessions' => [$b, $a, 'claude-headless-nope']]), $body, 'the host reply comes back unchanged');
});

inbox_group('bulk_send over the web: field mapping', static function () use ($ok, $post, $root, $m): void {
    $name = ms_running($root, $m);
    $other = ms_claude($root);
    $text = "ZZWEB first\nsecond <b> & \"q\" 100% + \u{e9}";
    ms_outcome($ok(['action' => 'bulk_send', 'session' => $name, 'text' => $text]), 'sent', null, false, 'no roster, no include_working');
    assert_user_line($m, 'ZZWEB', false, $text, 'the text arrives exactly');
    ms_wait_process($m, $name, 'idle');
    $ok(['action' => 'bulk_send', 'session' => $name, 'text' => 'ZZWEBROSTER hi', 'roster' => [$name, $other]]);
    assert_equal(ms_block('ZZWEBROSTER hi', [ms_roster_line($other)]), ms_first_delivered($m, 'ZZWEBROSTER'), 'roster[] reaches the host');

    $busy = ms_working($root, $m);
    [, $body] = $post(['action' => 'bulk_send', 'session' => $busy, 'text' => 'ZZWEBBUSY1 note']);
    ms_outcome($body, 'skipped', 'working', false, 'include_working absent is false');

    foreach (['0', '', 'no', 'false'] as $value) {
        [$status, $body] = $post(['action' => 'bulk_send', 'session' => $busy, 'text' => 'ZZWEBBUSY2 note', 'include_working' => $value]);
        assert_true($status < 500 && ($body['ok'] ?? null) === false && ($body['message'] ?? '') !== 'Unknown action', "include_working '{$value}': not sent");
    }

    assert_equal([], ms_sends($root, $busy), 'nothing reached the manager yet');
    ms_outcome($ok(['action' => 'bulk_send', 'session' => $busy, 'text' => 'ZZWEBBUSY3 note', 'include_working' => '1']), 'queued', null, false, 'include_working 1');
    dispatch_action(['action' => 'kill', 'session' => $busy]);

    [, $body] = $post(['action' => 'bulk_send', 'session' => 'claude-headless-nope', 'text' => 'ZZWEBGONE']);
    ms_outcome($body, 'skipped', 'gone', false, 'a gone session over the web');
});

inbox_group('bulk actions: malformed input over the web', static function () use ($bad, $root, $m): void {
    $name = ms_claude($root);
    $twentyOne = array_map(static fn (int $i): string => "claude-headless-nope-{$i}", range(1, 21));

    foreach ([
        'no sessions' => [],
        'sessions is a string' => ['sessions' => $name],
        '21 sessions' => ['sessions' => $twentyOne],
        'a nested array' => ['sessions' => [[$name]]],
        'an empty name' => ['sessions' => ['']],
    ] as $label => $extra) {
        $bad(['action' => 'bulk_check'] + $extra, "bulk_check, {$label}");
    }

    foreach ([
        'no session' => ['text' => 'ZZWEBBAD'],
        'array session' => ['session' => [$name], 'text' => 'ZZWEBBAD'],
        'no text' => ['session' => $name],
        'blank text' => ['session' => $name, 'text' => "  \r\n "],
        'array text' => ['session' => $name, 'text' => ['ZZWEBBAD']],
        '4001 characters' => ['session' => $name, 'text' => 'ZZWEBBAD' . str_repeat('a', 3993)],
        'roster as a string' => ['session' => $name, 'text' => 'ZZWEBBAD', 'roster' => 'x'],
        'a nested roster' => ['session' => $name, 'text' => 'ZZWEBBAD', 'roster' => [['x']]],
        '21 roster names' => ['session' => $name, 'text' => 'ZZWEBBAD', 'roster' => $twentyOne],
        'include_working as an array' => ['session' => $name, 'text' => 'ZZWEBBAD', 'include_working' => ['1']],
    ] as $label => $extra) {
        $bad(['action' => 'bulk_send'] + $extra, "bulk_send, {$label}");
    }

    assert_equal([], ms_sends($root, $name), 'nothing was sent');
    assert_equal([], ms_delivered($m, 'ZZWEBBAD'), 'nothing reached Claude');
});

inbox_group('saved messages over the web: list, save, move, delete', static function () use ($ok, $post, $stored): void {
    $list = $ok(['action' => 'canned_list'])['items'] ?? [];
    assert_equal(['Continue', 'Coordinate'], array_column($list, 'name'), 'the presets');
    assert_equal($stored(), $list, 'the host reply comes back unchanged');

    $made = $ok(['action' => 'canned_save', 'text' => "Web entry\nsecond line", 'include_recipients' => '1'])['item'] ?? [];
    assert_equal(['Web entry', "Web entry\nsecond line", true], [$made['name'] ?? null, $made['text'] ?? null, $made['include_recipients'] ?? null], 'created: default name, flag 1 is true');
    assert_true(is_int($made['id'] ?? null), 'with an integer id');
    $plain = $ok(['action' => 'canned_save', 'text' => 'No flag', 'name' => 'Plain'])['item'] ?? [];
    assert_equal(['Plain', false], [$plain['name'] ?? null, $plain['include_recipients'] ?? null], 'absent flag is false');

    $id = (string)($made['id'] ?? '');
    $edited = $ok(['action' => 'canned_save', 'id' => $id, 'name' => 'Renamed', 'text' => 'Changed'])['item'] ?? [];
    assert_equal([$made['id'] ?? null, 'Renamed', 'Changed', false], [$edited['id'] ?? null, $edited['name'] ?? null, $edited['text'] ?? null, $edited['include_recipients'] ?? null], 'edit by id; the absent flag switches it off');
    assert_equal(['Continue', 'Coordinate', 'Renamed', 'Plain'], array_column($stored(), 'name'), 'position kept');

    $moved = $ok(['action' => 'canned_move', 'id' => $id, 'direction' => 'up'])['items'] ?? [];
    assert_equal(['Continue', 'Renamed', 'Coordinate', 'Plain'], array_column($moved, 'name'), 'moved up');
    assert_equal(['ok' => true], $ok(['action' => 'canned_delete', 'id' => $id]), 'delete replies ok only');
    assert_equal(['Continue', 'Coordinate', 'Plain'], array_column($stored(), 'name'), 'and it is gone');
    [, $body] = $post(['action' => 'canned_delete', 'id' => $id]);
    ms_refused($body, 'deleting it again');
});

inbox_group('saved messages: malformed input over the web', static function () use ($bad, $post, $stored): void {
    $before = $stored();
    $id = (string)($before[0]['id'] ?? '1');

    foreach ([
        'no text' => ['action' => 'canned_save'],
        'blank text' => ['action' => 'canned_save', 'text' => '   '],
        'array text' => ['action' => 'canned_save', 'text' => ['x']],
        '4001 characters' => ['action' => 'canned_save', 'text' => str_repeat('a', 4001)],
        '61 character name' => ['action' => 'canned_save', 'text' => 'fine', 'name' => str_repeat('n', 61)],
        'array name' => ['action' => 'canned_save', 'text' => 'fine', 'name' => ['x']],
        'array flag' => ['action' => 'canned_save', 'text' => 'fine', 'include_recipients' => ['1']],
        'edit without a name' => ['action' => 'canned_save', 'id' => $id, 'text' => 'fine'],
        'edit of an unknown id' => ['action' => 'canned_save', 'id' => '999999', 'name' => 'n', 'text' => 'fine'],
        'move without direction' => ['action' => 'canned_move', 'id' => $id],
        'move sideways' => ['action' => 'canned_move', 'id' => $id, 'direction' => 'left'],
    ] as $label => $fields) {
        $bad($fields, $label);
    }

    foreach (['a word' => 'abc', 'digits then text' => $id . 'abc', 'zero' => '0', 'negative' => '-1', 'a fraction' => $id . '.5', 'an array' => [$id], 'empty' => ''] as $label => $value) {
        $bad(['action' => 'canned_delete', 'id' => $value], "delete, id {$label}");
        $bad(['action' => 'canned_move', 'id' => $value, 'direction' => 'down'], "move, id {$label}");
        $bad(['action' => 'canned_save', 'id' => $value, 'name' => 'n', 'text' => 'changed'], "save, id {$label}");
    }

    assert_equal($before, $stored(), 'nothing was stored, moved or deleted');

    foreach (['0', 'no'] as $value) {
        $post(['action' => 'canned_save', 'text' => "flag {$value}", 'include_recipients' => $value]);
    }

    foreach ($stored() as $item) {
        if (str_starts_with((string)$item['text'], 'flag ')) {
            assert_true($item['include_recipients'] === false, "{$item['text']}: a value other than 1 never switches the flag on");
        }
    }

    assert_true(count($stored()) >= count($before), 'precondition of the flag check: the list is readable');
});

inbox_group('slow send: a dormant session whose hook refuses after 5 s', static function () use ($ok, $root): void {
    $name = ms_claude($root);
    $body = $ok(['action' => 'bulk_send', 'session' => $name, 'text' => 'ZZWEBLATE HOOKDELAY=5000 HOOKONCE note']);
    ms_outcome($body, 'sent', null, true, 'the late refusal is reported and resent');
});

inbox_group('degrade: no host agent', static function () use ($root): void {
    [$down, $jar, $csrf] = web_start($root, $root . '/nobody.sock', 'down');

    foreach ([
        'bulk_check' => ['sessions' => ['x']],
        'bulk_send' => ['session' => 'x', 'text' => 'y'],
        'canned_list' => [],
        'canned_save' => ['text' => 'y'],
        'canned_move' => ['id' => '1', 'direction' => 'up'],
        'canned_delete' => ['id' => '1'],
    ] as $action => $extra) {
        $reply = curl_request('POST', $down . '/action', ['-d', http_build_query(['action' => $action, 'csrf_token' => $csrf] + $extra)], $jar);
        $body = json_decode($reply['body'], true);
        assert_true($reply['status'] < 500, "{$action} with the agent down: not a server error (status {$reply['status']})");
        ms_refused($body, "{$action} with the agent down");
    }
});

test_exit();
