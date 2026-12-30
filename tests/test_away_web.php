<?php

declare(strict_types=1);

/**
 * Phase 4 (away, back and digest), the web layer's actions against the recording fake host agent
 * (tests/fixtures/inbox_agent.php): `away_set`, `away_clear` and `digest` of POST /action (Contract 6, 11.9). Written
 * before the implementation, from the Contract only. Intent notes per group:
 *  - away_set: the browser computes the return time in its own zone and posts `until` (unix seconds, or empty for none)
 *    with `note`; the web side validates `until` as the host does (later than now, at most 30 days),
 *    forwards {action, until, note} and returns the host's reply (success or refusal) unchanged; it does not read `choice`;
 *  - bad input: a past, far, non-numeric or array `until` is a handled ok false and never reaches the host (the web layer
 *    validates, assumption: the host's own check is a second line); a note that is not a string is not forwarded as one;
 *  - away_clear and digest: thin forwarders; the host sends nothing the client posted (no `since`);
 *  - guards: the same CSRF, same-origin and verb rules as every other action, and none of the refusals reaches the host;
 *  - degrade: an unreachable host agent is a handled JSON answer.
 */

require __DIR__ . '/lib/assert.php';
require __DIR__ . '/lib/http.php';
require __DIR__ . '/lib/away.php';

$scratch = sys_get_temp_dir() . '/sessioneer-test-away-web-' . getmypid();
$rows = [inbox_ui_row('web-a', 'needs_prompt'), inbox_ui_row('web-b', 'idle')];
$stack = inbox_start_stack($scratch, ['rows' => $rows]);
$down = inbox_start_stack($scratch . '-down', [], false);
$base = $stack['base'];
$jar = tempnam(sys_get_temp_dir(), 'sessioneer-away-web');
$logPath = $stack['log_path'];

register_shutdown_function(static function () use ($stack, $down, $jar): void {
    ($stack['stop'])();
    ($down['stop'])();
    @unlink($jar);
});

$page = curl_request('GET', "{$base}/", [], $jar);
$csrf = preg_match('/id="ui-app" data-csrf="([^"]+)"/', $page['body'], $m) === 1 ? $m[1] : '';
assert_equal(200, $page['status'], 'GET /: 200');
assert_true($csrf !== '', 'GET /: page embeds a CSRF token');

/** @param array<string, string|list<string>> $fields @return array{int, mixed, string} */
$post = static function (array $fields, bool $withCsrf = true, array $extra = []) use ($base, $csrf, $jar): array {
    $reply = curl_request('POST', $base . '/action', array_merge($extra, ['-d', http_build_query($fields + ($withCsrf ? ['csrf_token' => $csrf] : []))]), $jar);

    return [$reply['status'], json_decode($reply['body'], true), $reply['body']];
};
$sent = static fn (string $action): array => inbox_requests($logPath, $action);
$clean = static fn (array $request): array => array_diff_key($request, ['_t' => 1]);
$set = static function (array $state) use ($stack, $rows): void {
    ($stack['state'])($state + ['rows' => $rows]);
};

inbox_group('away_set: the return time the browser computed is forwarded as a unix time (Contract 11.9)', static function () use ($post, $sent, $clean, $logPath): void {
    foreach (['1 hour' => 3600, '4 hours' => 14400, 'a day' => 86400, 'just under 30 days' => 30 * 86400 - 120] as $label => $seconds) {
        @unlink($logPath);
        $until = time() + $seconds;
        [$status, $body] = $post(['action' => 'away_set', 'until' => (string)$until, 'note' => 'fixing the importer']);
        $request = $clean($sent('away_set')[0] ?? []);
        assert_equal([200, true], [$status, $body['ok'] ?? null], "until {$label}: ok" . (($body['ok'] ?? false) === true ? '' : ' - got ' . json_encode($body)));
        assert_equal(1, count($sent('away_set')), "until {$label}: one host call");
        assert_equal('fixing the importer', $request['note'] ?? null, "until {$label}: the note is forwarded");
        assert_equal($until, $request['until'] ?? null, "until {$label}: the posted time reaches the host as the same integer");
        assert_equal('away_set', $request['action'] ?? null, "until {$label}: the host action is away_set");
        assert_true(isset($body['away']['since']), "until {$label}: the host reply comes back with its away record");
        $post(['action' => 'away_clear']);
    }

    foreach (['an empty until' => ['until' => ''], 'no until' => []] as $label => $fields) {
        @unlink($logPath);
        [, $body] = $post(['action' => 'away_set'] + $fields);
        $request = $clean($sent('away_set')[0] ?? []);
        assert_equal(true, $body['ok'] ?? null, "{$label}: ok, no return time");
        assert_equal([null, null], [$request['until'] ?? null, $request['note'] ?? null], "{$label} and no note: no return time and no note are forwarded");
        $post(['action' => 'away_clear']);
    }

    @unlink($logPath);
    $post(['action' => 'away_set', 'until' => '', 'note' => '   ']);
    assert_equal(null, $clean($sent('away_set')[0] ?? [])['note'] ?? null, 'a blank note is not a note');
    $post(['action' => 'away_clear']);
    @unlink($logPath);
    $post(['action' => 'away_set', 'choice' => '4h']);
    assert_equal(null, $clean($sent('away_set')[0] ?? [])['until'] ?? null, 'a posted choice is not read any more: with no until there is no return time');
    $post(['action' => 'away_clear']);
});

inbox_group('away_set: a bad until or note never leaves the web layer wrong', static function () use ($post, $sent, $logPath, $set): void {
    $bad = ['in the past' => (string)(time() - 3600), 'negative' => '-5', 'over 30 days' => (string)(time() + 31 * 86400), 'text' => 'tomorrow', 'a choice name' => '2h', 'digits and text' => '12abc', 'a path' => '../etc'];

    foreach ($bad as $label => $until) {
        @unlink($logPath);
        [$status, $body] = $post(['action' => 'away_set', 'until' => $until]);
        assert_true($status < 500 && is_array($body) && ($body['ok'] ?? null) === false && is_string($body['message'] ?? null) && $body['message'] !== '', "until {$label}: a handled ok false with a message (status {$status})");
        assert_equal([], $sent('away_set'), "until {$label}: nothing reached the host");
    }

    @unlink($logPath);
    [$status, $body] = $post(['action' => 'away_set', 'until' => ['1', '2']]);
    assert_true($status < 500 && ($body['ok'] ?? null) === false, 'an array until: a handled ok false');
    assert_equal([], $sent('away_set'), 'and it did not reach the host');
    [$status, $body] = $post(['action' => 'away_set', 'until' => (string)(time() + 3600), 'note' => ['a', 'b']]);
    assert_true($status < 500 && is_array($body), 'an array note is handled, not a 500 (status ' . $status . ')');

    foreach ($sent('away_set') as $request) {
        assert_true(!isset($request['note']) || is_string($request['note']), 'and a note is never forwarded as a non-string');
    }

    $set(['replies' => ['away_set' => ['ok' => false, 'message' => 'A host refusal']]]);
    [$status, $body] = $post(['action' => 'away_set', 'until' => (string)(time() + 3600)]);
    assert_equal([200, ['ok' => false, 'message' => 'A host refusal']], [$status, $body], 'a host refusal comes back unchanged');
    $set([]);
});

inbox_group('away_clear and digest: thin forwarders', static function () use ($post, $sent, $clean, $logPath, $set): void {
    $digest = away_digest(['needs_prompt' => [away_item('web-a', ['headline' => 'Title web-a'])]], ['idle_count' => 1]);
    $set(['digest' => $digest]);
    $post(['action' => 'away_set', 'until' => (string)(time() + 3600), 'note' => 'back soon']);
    @unlink($logPath);
    [$status, $body] = $post(['action' => 'away_clear']);
    assert_equal([200, true], [$status, $body['ok'] ?? null], 'away_clear: ok');
    assert_equal(['action' => 'away_clear'], $clean($sent('away_clear')[0] ?? []), 'away_clear: the host gets only {action}');
    assert_equal('back soon', $body['away']['note'] ?? null, 'away_clear: the host\'s away record comes back');
    assert_equal('web-a', $body['digest']['groups']['needs_prompt'][0]['name'] ?? null, 'away_clear: and the digest');
    [, $body] = $post(['action' => 'away_clear']);
    assert_equal(['ok' => false, 'message' => 'Not away'], $body, 'away_clear while not away: the host refusal comes back unchanged');
    @unlink($logPath);
    [$status, $body] = $post(['action' => 'digest']);
    assert_equal([200, true], [$status, $body['ok'] ?? null], 'digest: ok');
    assert_equal(['action' => 'digest'], $clean($sent('digest')[0] ?? []), 'digest: the host gets only {action}');
    assert_equal('web-a', $body['digest']['groups']['needs_prompt'][0]['name'] ?? null, 'digest: the host digest comes back');
    assert_equal(1, $body['digest']['idle_count'] ?? null, 'with its idle count');
    @unlink($logPath);
    $post(['action' => 'digest', 'since' => '5', 'session' => 'web-a']);
    assert_equal(['action' => 'digest'], $clean($sent('digest')[0] ?? []), 'digest: a client that also posts a since or a session has them dropped');
    $set([]);
});

inbox_group('guards: CSRF, origin and verb', static function () use ($base, $csrf, $jar, $sent, $logPath): void {
    @unlink($logPath);
    $cases = ['away_set' => 'action=away_set&until=' . (time() + 3600) . '&note=x', 'away_clear' => 'action=away_clear', 'digest' => 'action=digest'];

    foreach ($cases as $action => $fields) {
        assert_equal(403, curl_request('POST', $base . '/action', ['-d', $fields], $jar)['status'], "{$action} without a CSRF token: 403");
        assert_equal(403, curl_request('POST', $base . '/action', ['-d', 'csrf_token=nope&' . $fields], $jar)['status'], "{$action} with a wrong CSRF token: 403");
        assert_equal(403, curl_request('POST', $base . '/action', ['-H', 'Origin: http://attacker.example', '-d', 'csrf_token=' . urlencode($csrf) . '&' . $fields], $jar)['status'], "{$action} from another origin: 403");
        assert_equal(405, curl_request('GET', $base . '/action?' . $fields, [], $jar)['status'], "GET {$action}: 405, a state change is never a link");
        assert_equal([], $sent($action), "no refused {$action} reached the host");
    }
});

inbox_group('degrade: no host agent', static function () use ($down): void {
    $jar = tempnam(sys_get_temp_dir(), 'sessioneer-away-down');
    $page = curl_request('GET', $down['base'] . '/', [], $jar);
    $csrf = preg_match('/id="ui-app" data-csrf="([^"]+)"/', $page['body'], $m) === 1 ? $m[1] : '';
    assert_equal(200, $page['status'], 'GET / with the agent down: still renders');

    foreach (['away_set' => 'action=away_set&until=' . (time() + 3600), 'away_clear' => 'action=away_clear', 'digest' => 'action=digest'] as $action => $fields) {
        $reply = curl_request('POST', $down['base'] . '/action', ['-d', 'csrf_token=' . urlencode($csrf) . '&' . $fields], $jar);
        $body = json_decode($reply['body'], true);
        assert_true($reply['status'] < 500 && is_array($body) && ($body['ok'] ?? null) === false && is_string($body['message'] ?? null), "{$action} with the agent down: a handled ok false with a message (status {$reply['status']})");
    }

    @unlink($jar);
});

test_exit();
