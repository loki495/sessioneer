<?php

declare(strict_types=1);

/** Real HTTP/CSRF and controller with a fake host socket; no agents are started. */
require __DIR__ . '/lib/assert.php';
require __DIR__ . '/lib/harness.php';
require __DIR__ . '/lib/http.php';
require __DIR__ . '/lib/free_port.php';

$root = sys_get_temp_dir() . '/sessioneer-review-launch-' . getmypid() . '-' . bin2hex(random_bytes(4));
mkdir($root, 0700, true);
$socket = $root . '/host.sock';
$responses = $root . '/responses.json';
$log = $root . '/requests.jsonl';
file_put_contents($responses, '{}');
$host = start_harness([PHP_BINARY, __DIR__ . '/fixtures/reviewer_launch_host.php', $responses, $log], $socket);
$port = test_free_port();
$public = dirname(__DIR__) . '/public';
$web = proc_open(
    [PHP_BINARY, '-d', 'session.save_path=' . $root, '-S', "127.0.0.1:{$port}", '-t', $public, $public . '/index.php'],
    [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', $root . '/web.log', 'w']],
    $pipes,
    null,
    array_merge(getenv(), ['SESSIONEER_AGENT_SOCKET' => $socket])
);
if (!is_resource($web)) {
    stop_harness($host, $socket);
    throw new RuntimeException('Could not start isolated HTTP server');
}
fclose($pipes[0]);
$port2 = test_free_port();
$web2 = proc_open(
    [PHP_BINARY, '-d', 'session.save_path=' . $root, '-S', "127.0.0.1:{$port2}", '-t', $public, $public . '/index.php'],
    [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', $root . '/web2.log', 'w']],
    $pipes2,
    null,
    array_merge(getenv(), ['SESSIONEER_AGENT_SOCKET' => $socket])
);
if (!is_resource($web2)) {
    proc_terminate($web); proc_close($web); stop_harness($host, $socket);
    throw new RuntimeException('Could not start second isolated HTTP server');
}
fclose($pipes2[0]);
$base = "http://127.0.0.1:{$port}";
$base2 = "http://127.0.0.1:{$port2}";
$jar = $root . '/cookies';
$deadline = microtime(true) + 5;
do {
    $page = curl_request('GET', $base . '/', [], $jar);
    if ($page['status'] === 200) { break; }
    usleep(50000);
} while (microtime(true) < $deadline);
$csrf = preg_match('/id="ui-app" data-csrf="([^"]+)"/', $page['body'], $match) === 1 ? $match[1] : '';
assert_true($csrf !== '', 'isolated dashboard provides a CSRF token');

$launch = ['action' => 'reviewer_new', 'workdir' => '/tmp', 'agent' => 'claude', 'profile' => 'work',
    'model' => 'sonnet', 'model_provider' => 'test-provider', 'tags' => 'review, audit', 'enable_task_tools' => '1',
    'starting_mode' => 'plan', 'prompt' => "Review sessions.\nKeep this exact message."];
$postTo = static function (string $target, array $fields, bool $token = true) use ($jar, $csrf): array {
    $response = curl_request('POST', $target . '/action', ['-d', http_build_query($fields + ($token ? ['csrf_token' => $csrf] : []))], $jar);
    return ['status' => $response['status'], 'body' => json_decode($response['body'], true)];
};
$post = static fn (array $fields, bool $token = true): array => $postTo($base, $fields, $token);
$configure = static function (string $create, string $send, string $holdAction = '') use ($responses, $log): void {
    file_put_contents($responses, json_encode(['create' => $create, 'send_message' => $send, 'hold_action' => $holdAction]));
    file_put_contents($log, '');
};
$requests = static function () use ($log): array {
    if (!is_file($log)) { return []; }
    return array_values(array_filter(array_map(static fn (string $line): mixed => json_decode($line, true), file($log, FILE_IGNORE_NEW_LINES) ?: []), 'is_array'));
};
$status = static fn (): array => $post(['action' => 'reviewer_status'])['body'] ?? [];
$reset = static function () use ($post, $status): void {
    $reply = $post(['action' => 'reviewer_reset', 'confirmed' => '1']);
    assert_equal(true, $reply['body']['ok'] ?? null, 'explicit acknowledgement resets the reservation');
    assert_equal(null, $status()['launch'] ?? null, 'reset leaves no saved launch');
};

try {
    echo "HTTP guards and invalid input do not launch\n";
    $configure('{"ok":true,"name":"review-1"}', '{"ok":true}');
    assert_equal(403, $post($launch, false)['status'], 'missing CSRF is refused');
    $cross = curl_request('POST', $base . '/action', ['-H', 'Origin: http://attacker.example', '-d', http_build_query($launch + ['csrf_token' => $csrf])], $jar);
    assert_equal(403, $cross['status'], 'cross-origin submission is refused');
    $get = curl_request('GET', $base . '/action?' . http_build_query($launch), [], $jar);
    assert_equal(405, $get['status'], 'GET cannot launch a reviewer');
    foreach (['reviewer_status', 'reviewer_reset'] as $action) {
        assert_equal(403, $post(['action' => $action], false)['status'], "{$action}: missing CSRF is refused");
        assert_equal(405, curl_request('GET', $base . '/action?action=' . $action, [], $jar)['status'], "{$action}: GET is refused");
    }
    assert_equal([], $requests(), 'guarded requests do not reach create or send');
    foreach ([['workdir' => ''], ['workdir' => ['bad']], ['agent' => ['bad']], ['prompt' => ['bad']], ['prompt' => '']] as $invalid) {
        $result = $post($invalid + $launch);
        assert_true($result['status'] < 500 && ($result['body']['ok'] ?? null) === false, 'malformed or missing field is handled');
    }
    assert_equal([], $requests(), 'invalid inputs do not reach the host');
    assert_equal(null, $status()['launch'] ?? null, 'invalid inputs leave no reservation');

    echo "Successful launch creates and sends once\n";
    $configure('{"ok":true,"name":"review & one"}', '{"ok":true,"message":"sent"}');
    $result = $post($launch);
    assert_equal(true, $result['body']['ok'] ?? null, 'successful create and send return success');
    assert_equal('/session?session=' . urlencode('review & one'), $result['body']['redirect'] ?? null, 'created session link is URL encoded');
    $entries = $requests();
    assert_equal(['create', 'send_message'], array_column($entries, 'action'), 'exactly one create and one send, in order');
    assert_equal('review & one', $entries[1]['session'] ?? null, 'send targets the created session');
    assert_equal($launch['prompt'], $entries[1]['text'] ?? null, 'user-reviewed prompt is sent exactly');
    foreach (['workdir', 'agent', 'profile', 'model', 'model_provider', 'tags', 'starting_mode'] as $key) {
        assert_equal($launch[$key], $entries[0][$key] ?? null, "create preserves chosen {$key}");
    }
    assert_equal(true, $entries[0]['enable_task_tools'] ?? null, 'create forwards the task-tools checkbox as a boolean');
    $saved = $status();
    assert_equal(true, $saved['ok'] ?? null, 'status is available in a new HTTP request');
    assert_equal('sent', $saved['launch']['state'] ?? null, 'successful launch is recoverable as sent');
    assert_equal('/session?session=' . urlencode('review & one'), $saved['launch']['redirect'] ?? null, 'status preserves the created session link');
    $post($launch);
    assert_equal(['create', 'send_message'], array_column($requests(), 'action'), 'repeated launch cannot dispatch while the success is unacknowledged');
    assert_equal(false, $post(['action' => 'reviewer_reset'])['body']['ok'] ?? null, 'reset without confirmation is refused');
    assert_equal(false, $post(['action' => 'reviewer_reset', 'confirmed' => '0'])['body']['ok'] ?? null, 'reset with a false confirmation is refused');
    assert_equal('sent', $status()['launch']['state'] ?? null, 'unconfirmed reset preserves the saved launch');
    $otherJar = $root . '/other-cookies';
    $otherPage = curl_request('GET', $base . '/', [], $otherJar);
    $otherCsrf = preg_match('/id="ui-app" data-csrf="([^"]+)"/', $otherPage['body'], $otherMatch) === 1 ? $otherMatch[1] : '';
    $otherReply = curl_request('POST', $base . '/action', ['-d', http_build_query(['action' => 'reviewer_status', 'csrf_token' => $otherCsrf])], $otherJar);
    $otherStatus = json_decode($otherReply['body'], true);
    assert_equal(true, $otherStatus['ok'] ?? null, 'a separate browser can query its own launch status');
    assert_equal(null, $otherStatus['launch'] ?? null, 'the first browser reservation is not shared with another browser session');
    $reset();

    echo "Uncertain creation is not replayed and no message is sent\n";
    foreach (['closed connection' => '', 'malformed reply' => 'not-json', 'missing name' => '{"ok":true}',
        'empty name' => '{"ok":true,"name":""}', 'array name' => '{"ok":true,"name":["bad"]}',
        'nonboolean ok' => '{"ok":"true","name":"review-1"}',
        'host create refusal' => '{"ok":false,"message":"runtime failed"}'] as $label => $reply) {
        $configure($reply, '{"ok":true}');
        $result = $post($launch);
        assert_equal(false, $result['body']['ok'] ?? null, "{$label}: no success claimed");
        assert_equal(true, $result['body']['unknown'] ?? null, "{$label}: creation remains unknown after dispatch");
        assert_equal(['create'], array_column($requests(), 'action'), "{$label}: no automatic retry or send");
        assert_equal('unknown', $status()['launch']['state'] ?? null, "{$label}: uncertain creation survives a new request");
        if ($label === 'closed connection') {
            curl_request('GET', $base . '/', [], $jar);
            assert_equal('unknown', $status()['launch']['state'] ?? null, 'uncertain creation survives dashboard reload');
        }
        $post($launch);
        assert_equal(['create'], array_column($requests(), 'action'), "{$label}: another launch is not dispatched");
        $reset();
    }

    echo "A known session from a failed create remains accessible\n";
    $configure('{"ok":false,"name":"review & known","message":"spawn outcome uncertain"}', '{"ok":true}');
    $result = $post($launch);
    assert_equal(false, $result['body']['ok'] ?? null, 'create failure with a session name is not complete success');
    assert_equal(true, $result['body']['unknown'] ?? null, 'create failure with a session name stays uncertain');
    assert_equal('/session?session=' . urlencode('review & known'), $result['body']['redirect'] ?? null, 'known session link is retained and encoded');
    assert_equal(['create'], array_column($requests(), 'action'), 'an uncertain create never automatically sends or retries');
    assert_equal('/session?session=' . urlencode('review & known'), $status()['launch']['redirect'] ?? null, 'saved uncertain creation retains its known link');
    $reset();

    echo "Known session survives failed or uncertain first-message delivery\n";
    foreach (['closed connection' => '', 'malformed reply' => 'not-json', 'nonboolean ok' => '{"ok":"true"}',
        'missing ok' => '{"message":"possibly sent"}', 'explicit refusal' => '{"ok":false,"message":"delivery refused"}'] as $label => $reply) {
        $configure('{"ok":true,"name":"review & one"}', $reply);
        $result = $post($launch);
        assert_equal(false, $result['body']['ok'] ?? null, "{$label}: complete success is not claimed");
        assert_equal(true, $result['body']['unknown'] ?? null, "{$label}: delivery is not assumed successful or safely retryable");
        assert_equal('/session?session=' . urlencode('review & one'), $result['body']['redirect'] ?? null, "{$label}: known session link is retained");
        assert_true(is_string($result['body']['message'] ?? null) && $result['body']['message'] !== '', "{$label}: explanation is returned");
        assert_equal(['create', 'send_message'], array_column($requests(), 'action'), "{$label}: no automatic replay");
        $saved = $status();
        assert_equal('unknown', $saved['launch']['state'] ?? null, "{$label}: uncertain delivery survives a new request");
        assert_equal('/session?session=' . urlencode('review & one'), $saved['launch']['redirect'] ?? null, "{$label}: saved state retains the session link");
        $post($launch);
        assert_equal(['create', 'send_message'], array_column($requests(), 'action'), "{$label}: unresolved launch cannot be replayed");
        $reset();
    }

    echo "Reservation and known link survive a lost outer response\n";
    $configure('{"ok":true,"name":"review & one"}', '{"ok":true,"message":"sent"}', 'send_message');
    $curlPipes = [];
    $curl = proc_open(['curl', '-sS', '--max-time', '10', '-X', 'POST', '-b', $jar,
        '-d', http_build_query($launch + ['csrf_token' => $csrf]), $base . '/action'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $curlPipes);
    if (!is_resource($curl)) {
        assert_true(false, 'background HTTP request starts');
    } else {
        fclose($curlPipes[0]);
        $limit = microtime(true) + 5;
        while (!is_file($root . '/send-entered') && microtime(true) < $limit) { usleep(20000); }
        try {
            assert_true(is_file($root . '/send-entered'), 'the fake host has received the first-message request');
            $concurrent = $postTo($base2, ['action' => 'reviewer_status']);
            assert_equal(true, $concurrent['body']['ok'] ?? null, 'another HTTP worker can read the reservation while delivery waits');
            assert_true(in_array($concurrent['body']['launch']['state'] ?? null, ['created', 'pending'], true), 'reservation exists before the send reply');
            assert_equal('/session?session=' . urlencode('review & one'), $concurrent['body']['launch']['redirect'] ?? null, 'known session link is stored before the send reply');
            $postTo($base2, $launch);
            assert_equal(['create', 'send_message'], array_column($requests(), 'action'), 'a concurrent second launch cannot dispatch');
            proc_terminate($curl);
            foreach ([$curlPipes[1], $curlPipes[2]] as $pipe) { if (is_resource($pipe)) { fclose($pipe); } }
            proc_close($curl);
            $curl = null;
        } finally {
            touch($root . '/release-send');
            if (is_resource($curl)) {
                proc_terminate($curl);
                foreach ($curlPipes as $pipe) { if (is_resource($pipe)) { fclose($pipe); } }
                proc_close($curl);
            }
        }
        $limit = microtime(true) + 5;
        do {
            $saved = $postTo($base2, ['action' => 'reviewer_status'])['body'] ?? [];
            if (($saved['launch']['state'] ?? null) === 'sent') { break; }
            usleep(50000);
        } while (microtime(true) < $limit);
        assert_equal('sent', $saved['launch']['state'] ?? null, 'successful completion survives the lost outer HTTP response');
        assert_equal('/session?session=' . urlencode('review & one'), $saved['launch']['redirect'] ?? null, 'lost response still leaves the session link available');
        assert_equal(['create', 'send_message'], array_column($requests(), 'action'), 'lost response causes no automatic replay');
        $reset();
    }

    echo "Reset fences a delayed creation worker\n";
    $configure('{"ok":true,"name":"review-late"}', '{"ok":true,"message":"sent"}', 'create');
    $curlPipes = [];
    $curl = proc_open(['curl', '-sS', '--max-time', '10', '-X', 'POST', '-b', $jar,
        '-d', http_build_query($launch + ['csrf_token' => $csrf]), $base . '/action'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $curlPipes);
    if (!is_resource($curl)) {
        assert_true(false, 'delayed-create HTTP request starts');
    } else {
        fclose($curlPipes[0]);
        $limit = microtime(true) + 5;
        while (!is_file($root . '/create-entered') && microtime(true) < $limit) { usleep(20000); }
        try {
            assert_true(is_file($root . '/create-entered'), 'first create reaches the fake host');
            $pending = $postTo($base2, ['action' => 'reviewer_status'])['body'] ?? [];
            assert_equal('pending', $pending['launch']['state'] ?? null, 'reservation is visible before create returns');
            assert_equal(true, $postTo($base2, ['action' => 'reviewer_reset', 'confirmed' => '1'])['body']['ok'] ?? null, 'user can explicitly reset the waiting attempt');
            touch($root . '/release-create');
            $output = stream_get_contents($curlPipes[1]);
            $error = stream_get_contents($curlPipes[2]);
            fclose($curlPipes[1]); fclose($curlPipes[2]);
            assert_equal(0, proc_close($curl), 'delayed request exits: ' . $error);
            $curl = null;
            assert_equal(['create'], array_column($requests(), 'action'), 'old worker does not send after its reservation was reset');
            assert_equal(null, $postTo($base2, ['action' => 'reviewer_status'])['body']['launch'] ?? null, 'old worker does not recreate the cleared reservation');
        } finally {
            touch($root . '/release-create');
            if (is_resource($curl)) {
                proc_terminate($curl);
                foreach ($curlPipes as $pipe) { if (is_resource($pipe)) { fclose($pipe); } }
                proc_close($curl);
            }
        }
        $configure('{"ok":true,"name":"review-new"}', '{"ok":true}');
        $fresh = $post($launch);
        assert_equal(true, $fresh['body']['ok'] ?? null, 'a deliberate launch after reset can succeed');
        assert_equal(['create', 'send_message'], array_column($requests(), 'action'), 'new launch dispatches once after reset');
        $reset();
    }

    echo "Failure to connect before dispatch is definite\n";
    $configure('{"ok":true,"name":"review-1"}', '{"ok":true}');
    stop_harness($host, $socket);
    $host = null;
    $result = $post($launch);
    assert_equal(false, $result['body']['ok'] ?? null, 'connection failure does not claim success');
    assert_true(($result['body']['unknown'] ?? false) !== true, 'failure before any host connection is not an uncertain dispatch');
    assert_equal([], $requests(), 'no create or send reached the stopped fake host');
    assert_equal(null, $status()['launch'] ?? null, 'a definite pre-connection failure does not leave an unresolved reservation');
} finally {
    proc_terminate($web);
    proc_close($web);
    proc_terminate($web2);
    proc_close($web2);
    if (is_resource($host)) { stop_harness($host, $socket); }
    foreach (glob($root . '/*') ?: [] as $file) { if (is_file($file) || is_link($file)) { unlink($file); } }
    rmdir($root);
}

test_exit();
