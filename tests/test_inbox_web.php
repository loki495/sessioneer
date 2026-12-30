<?php

declare(strict_types=1);

/**
 * Phase 3 (dashboard Inbox), the web layer's endpoints against the recording fake host agent
 * (tests/fixtures/inbox_agent.php): POST /session_seen.php, POST /session_summary.php, the `mark_all_seen` and
 * `ask_context` actions of POST /action, and POST /answer_prompt.php forwarding `expected_request_id`. Written before the
 * implementation, from the Contract only. Intent notes per group:
 *  - session_seen: the page sends only the session name; what reaches the host is exactly {action: mark_seen, session}
 *    (never a conversation id, line or time from the client) and the host's reply comes back unchanged;
 *  - summary / ask_context / mark_all_seen: thin forwarders, host replies (success and every refusal reason) pass through;
 *  - answer_prompt: expected_request_id is forwarded when posted and, when it is not, the request to the host is exactly
 *    what it was before Phase 3;
 *  - guards: every new POST endpoint has the same CSRF, same-origin and verb rules as the existing ones, and none of the
 *    refusals reaches the host;
 *  - config and counts: the host list reply's `inbox_config` reaches the page as data-interactive-limit,
 *    data-summary-enabled (1/0) and data-task-url (absent when null) on #ui-app, and /fragment's `counts` gains
 *    needs_you, interactive and interactive_limit next to the old keys (Contract 11.5);
 *  - degrade: an unreachable host agent is a handled JSON answer, and a host that does not annotate its rows yet still
 *    renders the dashboard.
 */

require __DIR__ . '/lib/assert.php';
require __DIR__ . '/lib/http.php';
require __DIR__ . '/lib/inbox.php';

$scratch = sys_get_temp_dir() . '/sessioneer-test-inbox-web-' . getmypid();
$rows = [inbox_ui_row('web-a', 'needs_prompt'), inbox_ui_row('web-b', 'needs_decide'), inbox_ui_row('web-c', 'idle')];
$stack = inbox_start_stack($scratch, ['rows' => $rows]);
$down = inbox_start_stack($scratch . '-down', [], false);
$downBase = $down['base'];

$base = $stack['base'];
$jar = tempnam(sys_get_temp_dir(), 'sessioneer-inbox-web');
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

/** POSTs a form with the CSRF token and returns [status, decoded body, raw body]. @param array<string, string|list<string>> $fields */
$post = static function (string $path, array $fields, bool $withCsrf = true, array $extra = []) use ($base, $csrf, $jar): array {
    $query = http_build_query($fields + ($withCsrf ? ['csrf_token' => $csrf] : []));
    $reply = curl_request('POST', $base . $path, array_merge($extra, ['-d', $query]), $jar);

    return [$reply['status'], json_decode($reply['body'], true), $reply['body']];
};
$sent = static fn (string $action, ?string $session = null): array => inbox_requests($logPath, $action, $session);
$replies = static function (array $replies) use ($stack, $rows): void {
    ($stack['state'])(['rows' => $rows, 'replies' => $replies]);
};

inbox_group('POST /session_seen.php: only the session name goes to the host', static function () use ($post, $sent, $logPath): void {
    @unlink($logPath);
    [$status, $body] = $post('/session_seen.php', ['session' => 'web-a']);
    assert_equal(200, $status, 'status 200');
    assert_equal(true, $body['ok'] ?? null, 'ok true');
    assert_true(is_int($body['at'] ?? null) && array_key_exists('line', $body), 'with at and line from the host');
    $requests = $sent('mark_seen');
    assert_equal(1, count($requests), 'exactly one host call');
    assert_equal(['action' => 'mark_seen', 'session' => 'web-a'], array_diff_key($requests[0] ?? [], ['_t' => 1]), 'and it is exactly {action, session}');
    @unlink($logPath);
    $post('/session_seen.php', ['session' => 'web-a', 'line' => '999', 'agent_session_id' => 'evil', 'conversation_id' => 'evil', 'at' => '5']);
    $requests = $sent('mark_seen');
    assert_equal(['action' => 'mark_seen', 'session' => 'web-a'], array_diff_key($requests[0] ?? [], ['_t' => 1]), 'a client that also posts line, at and a conversation id has them dropped');
});

inbox_group('POST /session_seen.php: the host decides, its refusal comes back', static function () use ($post, $replies, $sent, $logPath, $rows): void {
    [, $unknown] = $post('/session_seen.php', ['session' => 'no-such-session']);
    assert_equal(false, $unknown['ok'] ?? null, 'an unknown session: ok false');
    assert_true(is_string($unknown['message'] ?? null) && $unknown['message'] !== '', 'with the host message');
    $replies(['mark_seen' => ['ok' => false, 'message' => 'This session has no conversation yet']]);
    [$status, $body] = $post('/session_seen.php', ['session' => 'web-a']);
    assert_equal(200, $status, 'a host refusal is still a 200');
    assert_equal(['ok' => false, 'message' => 'This session has no conversation yet'], $body, 'and its body is the host reply unchanged');
    @unlink($logPath);
    foreach (['a missing session' => [], 'an empty session' => ['session' => ''], 'a blank session' => ['session' => '   ']] as $label => $fields) {
        [$status, $body] = $post('/session_seen.php', $fields);
        assert_true($status < 500 && is_array($body) && ($body['ok'] ?? null) === false, "{$label}: a handled ok false, never a 500 (status {$status})");
    }
    [$status, $body] = $post('/session_seen.php', ['session' => ['a', 'b']]);
    assert_true($status < 500 && is_array($body) && ($body['ok'] ?? null) === false, 'an array session: a handled ok false (status ' . $status . ')');
    $replies([]);
});

inbox_group('POST /action mark_all_seen and ask_context', static function () use ($post, $sent, $logPath): void {
    @unlink($logPath);
    [$status, $body] = $post('/action', ['action' => 'mark_all_seen']);
    assert_equal([200, true, 3], [$status, $body['ok'] ?? null, $body['marked'] ?? null], 'mark_all_seen: ok with the host count');
    $requests = $sent('mark_all_seen');
    assert_equal(1, count($requests), 'one host call');
    assert_equal(['action' => 'mark_all_seen'], array_diff_key($requests[0] ?? [], ['_t' => 1]), 'carrying nothing else');
    [$status, $body] = $post('/action', ['action' => 'ask_context', 'session' => 'web-b']);
    assert_equal([200, true], [$status, $body['ok'] ?? null], 'ask_context: ok');
    assert_equal(['action' => 'ask_context', 'session' => 'web-b'], array_diff_key($sent('ask_context')[0] ?? [], ['_t' => 1]), 'ask_context reaches the host with the session only');
    [, $refused] = $post('/action', ['action' => 'ask_context', 'session' => 'no-such-session']);
    assert_equal(false, $refused['ok'] ?? null, 'ask_context for an unknown session: refused');
    assert_true(($refused['message'] ?? 'Unknown action') !== 'Unknown action' && is_string($refused['message'] ?? null), 'with the host\'s own message');
    $count = count($sent('ask_context'));
    [$status, $body] = $post('/action', ['action' => 'ask_context']);
    assert_true($status < 500 && ($body['ok'] ?? null) === false, 'ask_context with no session: a handled ok false');
    assert_equal('Unknown action', $post('/action', ['action' => 'rm_rf'])[1]['message'] ?? null, 'an unknown action is still refused as before');
});

inbox_group('POST /session_summary.php', static function () use ($post, $replies, $sent, $logPath, $stack): void {
    @unlink($logPath);
    [$status, $body] = $post('/session_summary.php', ['session' => 'web-b']);
    assert_equal(200, $status, 'status 200');
    assert_equal(true, $body['ok'] ?? null, 'ok');
    foreach (['summary', 'model', 'generated_at', 'length', 'cached'] as $key) {
        assert_true(array_key_exists($key, $body ?? []), "the reply has {$key}");
    }
    assert_equal(['action' => 'session_summary', 'session' => 'web-b'], array_diff_key($sent('session_summary')[0] ?? [], ['_t' => 1]), 'the host gets {action, session}');
    foreach (['disabled', 'busy', 'unavailable', 'timeout', 'failed', 'not_found'] as $reason) {
        $replies(['session_summary' => ['ok' => false, 'reason' => $reason, 'message' => "Host says {$reason}"]]);
        [$status, $body] = $post('/session_summary.php', ['session' => 'web-b']);
        assert_equal([200, ['ok' => false, 'reason' => $reason, 'message' => "Host says {$reason}"]], [$status, $body], "reason {$reason} passes through unchanged");
    }
    $replies(['session_summary' => ['ok' => true, 'summary' => 'Slow but fine', 'model' => 'haiku', 'generated_at' => 1, 'length' => 2, 'cached' => true]]);
    ($stack['state'])(['rows' => [inbox_ui_row('web-b', 'needs_decide')], 'delay_ms' => ['session_summary' => 1500], 'replies' => ['session_summary' => ['ok' => true, 'summary' => 'Slow but fine', 'model' => 'haiku', 'generated_at' => 1, 'length' => 2, 'cached' => true]]]);
    $started = microtime(true);
    [, $slow] = $post('/session_summary.php', ['session' => 'web-b']);
    assert_equal('Slow but fine', $slow['summary'] ?? null, 'a host that takes 1.5 s still answers (a model call is slow)');
    assert_true(microtime(true) - $started >= 1.4, 'and the endpoint waited for it');
    $replies([]);
    foreach (['a missing session' => [], 'an empty session' => ['session' => '']] as $label => $fields) {
        [$status, $body] = $post('/session_summary.php', $fields);
        assert_true($status < 500 && is_array($body) && ($body['ok'] ?? null) === false, "{$label}: a handled ok false (status {$status})");
    }
});

inbox_group('POST /answer_prompt.php: expected_request_id', static function () use ($post, $sent, $logPath, $replies): void {
    $replies([]);
    @unlink($logPath);
    [$status, $body] = $post('/answer_prompt.php', ['session' => 'web-a', 'option' => '1', 'expected_label' => 'Yes', 'expected_request_id' => 'req-web-a']);
    assert_equal([200, true], [$status, $body['ok'] ?? null], 'an answer with a request id succeeds');
    $request = array_diff_key($sent('answer_prompt')[0] ?? [], ['_t' => 1]);
    assert_equal(['action' => 'answer_prompt', 'session' => 'web-a', 'option' => 1, 'expected_label' => 'Yes', 'expected_request_id' => 'req-web-a'], $request, 'the host gets the request id next to the label');
    @unlink($logPath);
    $post('/answer_prompt.php', ['session' => 'web-a', 'option' => '1', 'expected_label' => 'Yes']);
    assert_equal(['action' => 'answer_prompt', 'session' => 'web-a', 'option' => 1, 'expected_label' => 'Yes'], array_diff_key($sent('answer_prompt')[0] ?? [], ['_t' => 1]), 'without it the host request is exactly what it was before (no key at all)');
    @unlink($logPath);
    $post('/answer_prompt.php', ['session' => 'web-a', 'option' => '3', 'text' => 'my own answer', 'expected_request_id' => 'req-web-a']);
    $request = array_diff_key($sent('answer_prompt_with_text')[0] ?? [], ['_t' => 1]);
    assert_equal('my own answer', $request['text'] ?? null, 'a typed answer still goes as answer_prompt_with_text');
    assert_equal('req-web-a', $request['expected_request_id'] ?? null, 'and carries the request id too');
    @unlink($logPath);
    $post('/answer_prompt.php', ['session' => 'web-a', 'option' => '3', 'text' => 'my own answer']);
    assert_true(!array_key_exists('expected_request_id', $sent('answer_prompt_with_text')[0] ?? []), 'a typed answer without one carries none');
    $replies(['answer_prompt' => ['ok' => false, 'message' => 'The prompt is not the one you read']]);
    [, $refused] = $post('/answer_prompt.php', ['session' => 'web-a', 'option' => '1', 'expected_label' => 'Yes', 'expected_request_id' => 'req-old']);
    assert_equal(['ok' => false, 'message' => 'The prompt is not the one you read'], $refused, 'a host refusal of a stale request id comes back unchanged');
    $replies([]);
    [$status, $weird] = $post('/answer_prompt.php', ['session' => 'web-a', 'option' => '1', 'expected_label' => 'Yes', 'expected_request_id' => ['a', 'b']]);
    assert_true($status < 500 && is_array($weird), 'a request id that is an array is handled, not a 500 (status ' . $status . ')');
    $forwarded = $sent('answer_prompt');
    $last = $forwarded[count($forwarded) - 1] ?? [];
    assert_true(!isset($last['expected_request_id']) || is_string($last['expected_request_id']), 'and never forwarded as a non-string');
});

inbox_group('guards on the new endpoints', static function () use ($base, $csrf, $jar, $sent, $logPath, $replies): void {
    $replies([]);
    @unlink($logPath);
    $cases = [
        '/session_seen.php' => 'session=web-a',
        '/session_summary.php' => 'session=web-a',
        '/action' => 'action=mark_all_seen',
        '/action ask_context' => 'action=ask_context&session=web-a',
        '/answer_prompt.php' => 'session=web-a&option=1&expected_label=Yes&expected_request_id=req-web-a',
    ];

    foreach ($cases as $label => $fields) {
        $path = explode(' ', $label)[0];
        assert_equal(403, curl_request('POST', $base . $path, ['-d', $fields], $jar)['status'], "POST {$label} without a CSRF token: 403");
        assert_equal(403, curl_request('POST', $base . $path, ['-d', 'csrf_token=nope&' . $fields], $jar)['status'], "POST {$label} with a wrong CSRF token: 403");
        assert_equal(403, curl_request('POST', $base . $path, ['-H', 'Origin: http://attacker.example', '-d', 'csrf_token=' . urlencode($csrf) . '&' . $fields], $jar)['status'], "POST {$label} from another origin: 403");
    }

    foreach (['/session_seen.php' => 'session=web-a', '/session_summary.php' => 'session=web-a', '/action' => 'action=mark_all_seen'] as $path => $query) {
        assert_equal(405, curl_request('GET', $base . $path . '?' . $query, [], $jar)['status'], "GET {$path}: 405, a state change is never a link");
    }

    foreach (['mark_seen', 'mark_all_seen', 'ask_context', 'session_summary', 'answer_prompt'] as $action) {
        assert_equal([], $sent($action), "no refused request reached the host as {$action}");
    }
});

inbox_group('degrade: no host agent, and a host that has not annotated its rows', static function () use ($downBase, $stack, $rows, $csrf): void {
    $down = curl_request('GET', "{$downBase}/");
    assert_equal(200, $down['status'], 'GET / with the agent down: still renders');
    $downJar = tempnam(sys_get_temp_dir(), 'sessioneer-inbox-down');
    $downPage = curl_request('GET', "{$downBase}/", [], $downJar);
    $downCsrf = preg_match('/id="ui-app" data-csrf="([^"]+)"/', $downPage['body'], $m) === 1 ? $m[1] : '';

    foreach (['/session_seen.php' => 'session=x', '/session_summary.php' => 'session=x', '/action' => 'action=ask_context&session=x'] as $path => $fields) {
        $reply = curl_request('POST', $downBase . $path, ['-d', 'csrf_token=' . urlencode($downCsrf) . '&' . $fields], $downJar);
        $body = json_decode($reply['body'], true);
        assert_true($reply['status'] < 500 && is_array($body) && ($body['ok'] ?? null) === false && is_string($body['message'] ?? null), "POST {$path} with the agent down: a handled ok false with a message (status {$reply['status']})");
    }
    @unlink($downJar);

    $plain = array_map(static fn (array $r): array => array_diff_key($r, ['record' => 1, 'seen' => 1, 'inbox' => 1]), $rows);
    ($stack['state'])(['rows' => $plain]);
    $page = curl_request('GET', $stack['base'] . '/');
    assert_equal(200, $page['status'], 'GET / with rows that have no record, seen or inbox: 200');
    assert_contains('Title web-a', $page['body'], 'and the sessions still render');
    $fragment = curl_request('GET', $stack['base'] . '/fragment');
    assert_true($fragment['status'] === 200 && (json_decode($fragment['body'], true)['ok'] ?? null) === true, 'GET /fragment likewise');
    ($stack['state'])(['rows' => $rows]);
});

inbox_group('inbox_config becomes data attributes on #ui-app', static function () use ($base, $jar, $stack, $rows): void {
    $appTag = static function (string $body): string {
        return preg_match('/<[^>]*\bid="ui-app"[^>]*>/', $body, $m) === 1 ? $m[0] : '';
    };
    ($stack['state'])(['rows' => $rows, 'list_extra' => ['inbox_config' => ['interactive_limit' => 5, 'summary_enabled' => false, 'task_url_template' => 'https://tasks.example/task/{id}']]]);
    $tag = $appTag(curl_request('GET', "{$base}/", [], $jar)['body']);
    assert_true($tag !== '', 'the page has #ui-app');
    assert_contains('data-interactive-limit="5"', $tag, 'the interactive limit is on it');
    assert_contains('data-summary-enabled="0"', $tag, 'summary_enabled false is 0');
    assert_true(str_contains($tag, 'data-task-url="https://tasks.example/task/{id}"') || str_contains($tag, 'data-task-url="https://tasks.example/task/&#123;id&#125;"') || str_contains($tag, 'data-task-url="https://tasks.example/task/%7Bid%7D"'), 'the task url template is data-task-url');
    ($stack['state'])(['rows' => $rows, 'list_extra' => ['inbox_config' => ['interactive_limit' => 3, 'summary_enabled' => true, 'task_url_template' => null]]]);
    $tag = $appTag(curl_request('GET', "{$base}/", [], $jar)['body']);
    assert_contains('data-interactive-limit="3"', $tag, 'a limit of 3');
    assert_contains('data-summary-enabled="1"', $tag, 'summary_enabled true is 1');
    assert_true(!str_contains($tag, 'data-task-url'), 'a null template leaves data-task-url out');
    assert_contains('data-csrf="', $tag, 'and #ui-app keeps its CSRF token');
    ($stack['state'])(['rows' => $rows]);
    $plain = $appTag(curl_request('GET', "{$base}/", [], $jar)['body']);
    assert_true($plain !== '' && !str_contains($plain, 'data-task-url'), 'a host that sends no inbox_config still renders the page, with no task url');
});

inbox_group('/fragment counts: needs_you, interactive, interactive_limit', static function () use ($base, $jar, $stack): void {
    $fixture = [
        inbox_ui_row('c-1', 'needs_prompt'), inbox_ui_row('c-2', 'needs_decide'), inbox_ui_row('c-3', 'running'), inbox_ui_row('c-4', 'problem'), inbox_ui_row('c-5', 'your_move'),
        inbox_ui_row('c-6', 'waiting'), inbox_ui_row('c-7', 'idle'), inbox_ui_row('c-8', 'needs_run'), inbox_ui_row('c-9', 'needs_review'), inbox_ui_row('c-w', 'running', ['kind' => 'worker']),
    ];
    ($stack['state'])(['rows' => $fixture, 'list_extra' => ['inbox_config' => ['interactive_limit' => 4, 'summary_enabled' => true, 'task_url_template' => null]]]);
    $reply = json_decode(curl_request('GET', "{$base}/fragment", [], $jar)['body'], true);
    assert_equal(true, $reply['ok'] ?? null, '/fragment is ok');
    $counts = (array)($reply['counts'] ?? []);
    assert_equal(10, $counts['total'] ?? null, 'the old total is still there');
    assert_equal(1, $counts['blocked'] ?? null, 'and so is blocked, with its old meaning (a pending prompt: c-1 only)');
    assert_equal(4, $counts['needs_you'] ?? null, 'needs_you counts all four needs_* buckets: c-1, c-2, c-8 and c-9');
    assert_equal(7, $counts['interactive'] ?? null, 'interactive counts non-worker needs you, running, problem and ready (c-1 to c-5, c-8 and c-9; the worker, waiting and idle are out)');
    assert_equal(4, $counts['interactive_limit'] ?? null, 'interactive_limit is the host config');
    ($stack['state'])(['rows' => $fixture]);
});

inbox_group('unchanged: session_detail and session_send still pass straight through', static function () use ($base, $post, $jar, $sent, $logPath, $replies): void {
    $replies([]);
    @unlink($logPath);
    $detail = json_decode(curl_request('GET', "{$base}/session_detail.php?session=web-a", [], $jar)['body'], true);
    assert_equal(true, $detail['ok'] ?? null, 'GET /session_detail.php: ok');
    assert_equal('req-web-a', $detail['prompt_request_id'] ?? null, 'with the prompt request id the round needs');
    [, $send] = $post('/session_send.php', ['session' => 'web-b', 'message' => 'a reply']);
    assert_equal(true, $send['ok'] ?? null, 'POST /session_send.php: ok');
    assert_equal(['action' => 'send_message', 'session' => 'web-b', 'text' => 'a reply', 'attachment_paths' => []], array_diff_key($sent('send_message')[0] ?? [], ['_t' => 1]), 'and reaches the host as before');
});

test_exit();
