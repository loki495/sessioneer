<?php

declare(strict_types=1);

/**
 * Step 17, dashboard side: the New Session form can bind a Dibs task or give a reason for having none, and a host
 * warning reaches the page as a notice. Written from the Contract only. Real HTTP/CSRF and controller against the fake
 * host of tests/fixtures/reviewer_launch_host.php (per-action canned replies, request log); no agent is started.
 *
 * Intent per group:
 *  - Form markup: inside a `data-agent-field` element, `input#ui-new-task` (name task_id, inputmode numeric) and
 *    `input#ui-new-no-task` (name no_task_reason, maxlength 200), both optional.
 *  - Client script: public/js/ui.js sends task_id and no_task_reason from those inputs (pinned at source level; the
 *    browser flow is out of scope here) and stays ES5.
 *  - POST /action action=new: a task id of 1-10 digits (no leading zero) is forwarded as task_id, a reason as
 *    no_task_reason (trimmed); blank or absent fields send neither key; a malformed task id is refused with
 *    "Dibs task must be a Dibs id, digits only" and never reaches the host.
 *  - Warning: a host `warning` on the create reply becomes `notice` in the JSON reply, appended after an existing
 *    notice (the first message failing to send) with a space; no warning means no notice from this source.
 *  - Reviewer launches (action=reviewer_new) never surface the host warning.
 */

require __DIR__ . '/lib/assert.php';
require __DIR__ . '/lib/harness.php';
require __DIR__ . '/lib/http.php';
require __DIR__ . '/lib/free_port.php';

const HOST_WARNING = 'No Dibs task or plan is bound to this session: give a task id (--task) or a reason for having none (--no-task).';

$root = sys_get_temp_dir() . '/sessioneer-ui-new-task-' . getmypid() . '-' . bin2hex(random_bytes(4));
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
$base = "http://127.0.0.1:{$port}";
$jar = $root . '/cookies';
$deadline = microtime(true) + 5;
do {
    $page = curl_request('GET', $base . '/', [], $jar);
    if ($page['status'] === 200) {
        break;
    }
    usleep(50000);
} while (microtime(true) < $deadline);
$csrf = preg_match('/id="ui-app" data-csrf="([^"]+)"/', $page['body'], $match) === 1 ? $match[1] : '';
assert_true($csrf !== '', 'isolated dashboard provides a CSRF token');

$post = static function (array $fields) use ($base, $jar, $csrf): array {
    $response = curl_request('POST', $base . '/action', ['-d', http_build_query($fields + ['csrf_token' => $csrf])], $jar);

    return ['status' => $response['status'], 'body' => json_decode($response['body'], true)];
};
$configure = static function (string $create, string $send = '{"ok":true}') use ($responses, $log): void {
    file_put_contents($responses, json_encode(['create' => $create, 'send_message' => $send]));
    file_put_contents($log, '');
};
$requests = static function () use ($log): array {
    if (!is_file($log)) {
        return [];
    }

    return array_values(array_filter(array_map(static fn (string $line): mixed => json_decode($line, true), file($log, FILE_IGNORE_NEW_LINES) ?: []), 'is_array'));
};
$creates = static fn (): array => array_values(array_filter($requests(), static fn (array $r): bool => ($r['action'] ?? null) === 'create'));
$new = ['action' => 'new', 'agent' => 'claude', 'workdir' => '/tmp'];

try {
    echo "Form markup\n";
    $doc = new DOMDocument();
    libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="utf-8"?>' . $page['body']);
    $x = new DOMXPath($doc);
    foreach (['ui-new-task' => ['task_id', 'numeric', null], 'ui-new-no-task' => ['no_task_reason', null, '200']] as $id => [$name, $inputmode, $maxlength]) {
        $inputs = $x->query("//*[@id='ui-new-form']//input[@id='{$id}']");
        assert_equal(1, $inputs->length, "the New Session form has input#{$id}");
        $input = $inputs->item(0);
        assert_true($input instanceof DOMElement, "{$id} is an input element");
        if (!$input instanceof DOMElement) {
            continue;
        }
        assert_equal($name, $input->getAttribute('name'), "{$id}: name {$name}");
        assert_true(!$input->hasAttribute('required'), "{$id}: optional");
        assert_true(in_array($input->getAttribute('type'), ['', 'text', 'number', 'tel'], true), "{$id}: a plain text-like input");
        if ($inputmode !== null) {
            assert_equal($inputmode, $input->getAttribute('inputmode'), "{$id}: inputmode {$inputmode}");
        }
        if ($maxlength !== null) {
            assert_equal($maxlength, $input->getAttribute('maxlength'), "{$id}: maxlength {$maxlength}");
        }
        $inside = $x->query("//*[@id='{$id}']/ancestor-or-self::*[@data-agent-field]");
        assert_true($inside->length >= 1, "{$id}: inside a data-agent-field element (hidden for agents that cannot use it)");
    }

    echo "Client script\n";
    $js = (string)file_get_contents($public . '/js/ui.js');
    assert_true(str_contains($js, 'ui-new-task') && preg_match('/\bp\.task_id\s*=/', $js) === 1, 'ui.js reads #ui-new-task into p.task_id');
    assert_true(str_contains($js, 'ui-new-no-task') && preg_match('/\bp\.no_task_reason\s*=/', $js) === 1, 'ui.js reads #ui-new-no-task into p.no_task_reason');
    assert_true(preg_match('/\.disabled/', $js) === 1, 'ui.js still skips disabled inputs');

    echo "Forwarding to the host create action\n";
    $configure('{"ok":true,"name":"cc-new"}');
    $result = $post($new + ['task_id' => '2882']);
    assert_equal(true, $result['body']['ok'] ?? null, 'a create with a task id succeeds');
    $entries = $creates();
    assert_equal(1, count($entries), 'one create call');
    assert_equal('2882', (string)($entries[0]['task_id'] ?? ''), 'task_id is forwarded');
    assert_true(!array_key_exists('no_task_reason', $entries[0]), 'and no reason key');
    assert_true(!str_contains((string)($result['body']['notice'] ?? ''), 'No Dibs'), 'no warning notice when the host sent none');

    foreach (['1', '1234567890', '9999999999', ' 77 '] as $id) {
        $configure('{"ok":true,"name":"cc-new"}');
        $result = $post($new + ['task_id' => $id]);
        assert_equal(true, $result['body']['ok'] ?? null, "task id '{$id}' is accepted");
        assert_equal(trim($id), (string)($creates()[0]['task_id'] ?? ''), "task id '{$id}' is forwarded as its digits");
    }

    $configure('{"ok":true,"name":"cc-new"}');
    $result = $post($new + ['no_task_reason' => '  quick experiment ']);
    assert_equal(true, $result['body']['ok'] ?? null, 'a create with a reason succeeds');
    $entries = $creates();
    assert_equal('quick experiment', $entries[0]['no_task_reason'] ?? null, 'the trimmed reason is forwarded as no_task_reason');
    assert_true(!array_key_exists('task_id', $entries[0]), 'and no task_id key');

    foreach (['absent' => [], 'blank' => ['task_id' => '', 'no_task_reason' => ''], 'spaces' => ['task_id' => '  ', 'no_task_reason' => '   ']] as $label => $extra) {
        $configure('{"ok":true,"name":"cc-new"}');
        $result = $post($new + $extra);
        assert_equal(true, $result['body']['ok'] ?? null, "{$label} fields: still creates");
        $entries = $creates();
        assert_equal(1, count($entries), "{$label} fields: one create call");
        assert_true(!array_key_exists('task_id', $entries[0]) && !array_key_exists('no_task_reason', $entries[0]), "{$label} fields: neither key is sent");
    }

    echo "A malformed task id never reaches the host\n";
    foreach (['letters' => 'abc', 'zero' => '0', 'leading zero' => '007', 'plus sign' => '+5', 'minus sign' => '-5', 'decimal' => '5.0', 'digits then text' => '12ab', '11 digits' => '12345678901', 'a list' => '1,2', 'inner space' => '1 2'] as $label => $id) {
        $configure('{"ok":true,"name":"cc-new"}');
        $result = $post($new + ['task_id' => $id, 'prompt' => 'hello']);
        assert_equal(false, $result['body']['ok'] ?? null, "{$label}: refused");
        assert_equal('Dibs task must be a Dibs id, digits only', $result['body']['message'] ?? null, "{$label}: with the exact message");
        assert_equal([], $requests(), "{$label}: nothing reached the host (no create, no send)");
    }

    echo "A host warning becomes the notice\n";
    $configure('{"ok":true,"name":"cc-new","warning":"' . HOST_WARNING . '"}');
    $result = $post($new);
    assert_equal(true, $result['body']['ok'] ?? null, 'a create with a warning still succeeds');
    assert_equal(HOST_WARNING, $result['body']['notice'] ?? null, 'the warning is the notice');
    assert_equal('/session?session=cc-new', $result['body']['redirect'] ?? null, 'and the redirect is unchanged');

    $configure('{"ok":true,"name":"cc-new","warning":"' . HOST_WARNING . '"}', '{"ok":true}');
    $result = $post($new + ['prompt' => 'hello']);
    assert_equal(['create', 'send_message'], array_column($requests(), 'action'), 'with a first message: create then send');
    assert_equal(HOST_WARNING, $result['body']['notice'] ?? null, 'a warning with a delivered first message: still the notice');

    $configure('{"ok":true,"name":"cc-new","warning":"' . HOST_WARNING . '"}', '{"ok":false,"message":"send refused"}');
    $result = $post($new + ['prompt' => 'hello']);
    $notice = (string)($result['body']['notice'] ?? '');
    assert_true(str_contains($notice, 'send refused'), 'a failed first message keeps its notice');
    assert_true(str_ends_with($notice, ' ' . HOST_WARNING), 'the warning is appended after it with a space (got ' . var_export($notice, true) . ')');
    assert_equal(1, substr_count($notice, HOST_WARNING), 'exactly once');

    $configure('{"ok":true,"name":"cc-new","warning":""}');
    $result = $post($new);
    assert_true(!isset($result['body']['notice']) || $result['body']['notice'] === '', 'an empty warning gives no notice');
    $configure('{"ok":true,"name":"cc-new","warning":["x"]}');
    $result = $post($new);
    assert_true(!isset($result['body']['notice']) || $result['body']['notice'] === '', 'a non-string warning gives no notice');

    $configure('{"ok":false,"message":"create refused","warning":"' . HOST_WARNING . '"}');
    $result = $post($new);
    assert_equal(false, $result['body']['ok'] ?? null, 'a refused create is a failure');
    assert_equal('create refused', $result['body']['message'] ?? null, 'with the host message');
    assert_true(!str_contains((string)($result['body']['notice'] ?? ''), 'No Dibs'), 'and no warning notice');

    echo "Reviewer launches never surface the warning\n";
    $configure('{"ok":true,"name":"review-w","warning":"' . HOST_WARNING . '"}', '{"ok":true,"message":"sent"}');
    $reviewer = $post(['action' => 'reviewer_new', 'workdir' => '/tmp', 'agent' => 'claude', 'prompt' => "Review sessions.\nKeep this exact message."]);
    assert_equal(true, $reviewer['body']['ok'] ?? null, 'the reviewer launch succeeds' . (($reviewer['body']['ok'] ?? false) === true ? '' : ' - got ' . json_encode($reviewer['body'])));
    assert_true(!str_contains((string)json_encode($reviewer['body']), 'No Dibs'), 'the reply carries no trace of the no-task warning');
    assert_true(!isset($reviewer['body']['notice']) || $reviewer['body']['notice'] === '', 'and no notice');
    $post(['action' => 'reviewer_reset', 'confirmed' => '1']);
} finally {
    if (is_resource($web)) {
        proc_terminate($web);
        proc_close($web);
    }
    stop_harness($host, $socket);
    exec('rm -rf ' . escapeshellarg($root));
}

test_exit();
