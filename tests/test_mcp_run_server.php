<?php

declare(strict_types=1);

/**
 * MCP control and reference tools (contract amendment 4), web half, over real HTTP: php -S with
 * public/index.php as the router and the stub host agent of test_mcp_write_server.php
 * (tests/fixtures/mcp_write_host_stub.php behind tests/lib/socket_harness.php), which logs every
 * request and answers ok. Intent notes:
 *  - discovery: with the gate on the consent checkbox carries the new exact label; initialize gives
 *    the new gate-off / gate-on instructions;
 *  - tools/list: 12 read tools (the four originals then section A, in order) whenever MCP is on,
 *    22 tools with write effective; titles, annotations and input schema property/required sets per
 *    tool; a read token or gate off lists no run tool and calling one is -32602 "Unknown tool" with
 *    no host call and no audit row (deny 1), while the section A tools are listed and work;
 *  - schema validation: every free-text field (prompt, message, title) refuses blanks and control
 *    characters, ids follow `^[A-Za-z0-9._:-]+$` (1-200, no trailing newline), the profile/model/
 *    effort/agent/mode/title/task_id rules, "exactly one of" for get_next/schedule_reset/
 *    rotate_session/offer_rotation, and every never-forwarded key is -32602 (additionalProperties
 *    false); a valid call reaches the host verbatim as mcp_read or mcp_write (+ the 8-char client);
 *  - audit (section C): write_audit gains `params` (JSON of the non-free-text args only, never
 *    prompt/message/title), text_chars counts the prompt or message, the target column follows the
 *    fallback order, send_message/answer_prompt rows have params NULL;
 *  - deny 11/12: one shared write rate limit for every write tool; a marker and a secret in
 *    prompts, messages and titles reach neither mcp.sqlite nor the server log.
 * Every php -S, the stub harness and the temp dir are removed on shutdown; nothing reaches a real
 * session, tmux, `at` or model.
 */

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/lib/assert.php';
require __DIR__ . '/lib/http.php';
require __DIR__ . '/lib/free_port.php';

function b64url(string $bytes): string
{
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

function redirect_query(array $r): array
{
    parse_str(parse_url($r['headers']['location'] ?? '', PHP_URL_QUERY) ?? '', $out);

    return $out;
}

function canonical(mixed $value): mixed
{
    if (!is_array($value)) {
        return $value;
    }
    $value = array_map('canonical', $value);
    if (!array_is_list($value)) {
        ksort($value);
    }

    return $value;
}

function col(array $row, string $key): mixed
{
    return array_key_exists($key, $row) ? $row[$key] : '(no such column)';
}

function sorted(array $values): array
{
    sort($values);

    return $values;
}

// ---- fixtures -------------------------------------------------------------------------------

$passphrase = 'the-correct-passphrase';
$passHash = password_hash($passphrase, PASSWORD_BCRYPT, ['cost' => 4]);
$redirectUri = 'https://client.example/callback';

$root = sys_get_temp_dir() . '/sessioneer-test-mcp-run-http-' . getmypid();
if (!str_starts_with($root, sys_get_temp_dir() . '/')) {
    fwrite(STDERR, "REFUSING TO RUN: the test root is not under the temp dir.\n");
    exit(1);
}
$stateOn = $root . '/state-on';
$stateRate = $root . '/state-rate';
foreach ([$stateOn, $stateRate] as $dir) {
    mkdir($dir, 0700, true);
}
$hostSock = $root . '/host.sock';
$hostLog = $root . '/host-requests.log';
touch($hostLog);

/** @var list<array{proc: resource, log: string}> $handles */
$handles = [];
register_shutdown_function(static function () use (&$handles, $root): void {
    foreach ($handles as $handle) {
        if (is_resource($handle['proc'])) {
            proc_terminate($handle['proc'], SIGKILL);
            proc_close($handle['proc']);
        }
    }
    exec('rm -rf ' . escapeshellarg($root));
});

$harness = proc_open(
    [PHP_BINARY, __DIR__ . '/lib/socket_harness.php', $hostSock, PHP_BINARY, __DIR__ . '/fixtures/mcp_write_host_stub.php', $hostLog],
    [0 => ['pipe', 'r'], 1 => ['file', $root . '/harness.log', 'a'], 2 => ['file', $root . '/harness.log', 'a']],
    $harnessPipes,
);
if (!is_resource($harness)) {
    fwrite(STDERR, "cannot start the stub host harness\n");
    exit(1);
}
$handles[] = ['proc' => $harness, 'log' => $root . '/harness.log'];
$deadline = microtime(true) + 5.0;
while (!file_exists($hostSock)) {
    if (microtime(true) > $deadline) {
        fwrite(STDERR, "the stub host socket never appeared\n");
        exit(1);
    }
    usleep(30000);
}

$env = static function (string $base, string $stateDir, array $extra = []) use ($passHash, $redirectUri, $hostSock): array {
    return array_merge([
        'MCP_ENABLED' => '1',
        'MCP_WRITE_ENABLED' => '1',
        'MCP_PUBLIC_BASE_URL' => $base,
        'MCP_AUTHORIZE_PASSPHRASE_HASH' => $passHash,
        'MCP_ALLOWED_REDIRECT_URIS' => $redirectUri,
        'MCP_STATE_DIR' => $stateDir,
        'MCP_ACCESS_TOKEN_TTL' => '3600',
        'MCP_REFRESH_TOKEN_TTL' => '7200',
        'MCP_RATE_LIMIT' => '2000',
        'MCP_WRITE_RATE_LIMIT' => '1000',
        'SESSIONEER_ALLOWED_HOSTS' => '',
        'SESSIONEER_BIND_ADDR' => '',
        'SESSIONEER_DEBUG' => '',
        'SESSIONEER_AGENT_SOCKET' => $hostSock,
    ], $extra);
};

$startServer = static function (string $label, callable $envBuilder) use (&$handles, $root): array {
    $port = test_free_port();
    $base = 'http://127.0.0.1:' . $port;
    $log = $root . '/' . $label . '.log';
    $proc = proc_open(
        [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', dirname(__DIR__) . '/public', dirname(__DIR__) . '/public/index.php'],
        [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
        $pipes,
        null,
        $envBuilder($base),
    );
    if (!is_resource($proc)) {
        fwrite(STDERR, "failed to start php -S for {$label}\n");
        exit(1);
    }
    fclose($pipes[0]);
    $handles[] = ['proc' => $proc, 'log' => $log];
    $deadline = microtime(true) + 5.0;
    while (true) {
        $socket = @fsockopen('127.0.0.1', $port, $errno, $error, 0.1);
        if ($socket !== false) {
            fclose($socket);
            break;
        }
        if (microtime(true) > $deadline) {
            fwrite(STDERR, "php -S for {$label} never became ready\n");
            exit(1);
        }
        usleep(30000);
    }

    return ['base' => $base, 'log' => $log];
};

$hostRequests = static function () use ($hostLog): array {
    $out = [];
    foreach (@file($hostLog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $decoded = json_decode($line, true);
        $out[] = is_array($decoded) ? $decoded : ['_raw' => $line];
    }

    return $out;
};

$audit = static function (string $stateDir): array {
    $path = $stateDir . '/mcp.sqlite';
    if (!file_exists($path)) {
        return [];
    }
    $pdo = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('PRAGMA busy_timeout=2000');
    if ((int)$pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'write_audit'")->fetchColumn() === 0) {
        return [];
    }

    return $pdo->query('SELECT * FROM write_audit ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
};

$verifier = 'verifier-ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-._~';

$bootstrap = static function (string $base, ?string $grantWrite) use ($redirectUri, $passphrase, $verifier): array {
    $empty = ['token' => '', 'client' => '', 'form' => [], 'tokBody' => []];
    $reg = curl_request('POST', $base . '/oauth/register', ['-H', 'Content-Type: application/json', '--data-binary', (string)json_encode(['redirect_uris' => [$redirectUri], 'client_name' => 'Runner'])]);
    $clientId = json_decode($reg['body'], true)['client_id'] ?? null;
    if (!is_string($clientId)) {
        return $empty;
    }
    $q = http_build_query([
        'client_id' => $clientId,
        'redirect_uri' => $redirectUri,
        'response_type' => 'code',
        'code_challenge_method' => 'S256',
        'code_challenge' => b64url(hash('sha256', $verifier, true)),
        'state' => 'st1',
    ]);
    $form = curl_request('GET', $base . '/oauth/authorize?' . $q);
    preg_match('/name="request_id"[^>]*value="([^"]+)"/', $form['body'], $m);
    if (!isset($m[1])) {
        preg_match('/value="([^"]+)"[^>]*name="request_id"/', $form['body'], $m);
    }
    $post = ['--data-urlencode', 'request_id=' . ($m[1] ?? ''), '--data-urlencode', 'passphrase=' . $passphrase, '--data-urlencode', 'decision=approve'];
    if ($grantWrite !== null) {
        $post[] = '--data-urlencode';
        $post[] = 'grant_write=' . $grantWrite;
    }
    $submit = curl_request('POST', $base . '/oauth/authorize', $post);
    $tok = curl_request('POST', $base . '/oauth/token', [
        '--data-urlencode', 'grant_type=authorization_code',
        '--data-urlencode', 'code=' . (redirect_query($submit)['code'] ?? ''),
        '--data-urlencode', 'redirect_uri=' . $redirectUri,
        '--data-urlencode', 'client_id=' . $clientId,
        '--data-urlencode', 'code_verifier=' . $verifier,
    ]);
    $tokBody = json_decode($tok['body'], true);
    $tokBody = is_array($tokBody) ? $tokBody : [];

    return [
        'token' => is_string($tokBody['access_token'] ?? null) ? $tokBody['access_token'] : '',
        'client' => $clientId,
        'form' => $form,
        'tokBody' => $tokBody,
    ];
};

$post = static function (string $base, string $token, string $body): array {
    $r = curl_request('POST', $base . '/mcp', ['-H', 'Authorization: Bearer ' . $token, '-H', 'Content-Type: application/json', '--data-binary', $body]);
    $decoded = json_decode($r['body'], true);

    return ['status' => $r['status'], 'body' => is_array($decoded) ? $decoded : [], 'raw' => $r['body']];
};
$rpcId = 0;
$callRaw = static function (string $base, string $token, string $name, ?string $argsJson) use ($post, &$rpcId): array {
    $rpcId++;
    $params = '"name":' . json_encode($name) . ($argsJson === null ? '' : ',"arguments":' . $argsJson);

    return $post($base, $token, '{"jsonrpc":"2.0","id":' . $rpcId . ',"method":"tools/call","params":{' . $params . '}}');
};
$call = static function (string $base, string $token, string $name, array $args) use ($callRaw): array {
    return $callRaw($base, $token, $name, (string)json_encode($args === [] ? new stdClass() : $args, JSON_UNESCAPED_UNICODE));
};
$method = static function (string $base, string $token, string $m, string $paramsJson = '{}') use ($post, &$rpcId): array {
    $rpcId++;

    return $post($base, $token, '{"jsonrpc":"2.0","id":' . $rpcId . ',"method":' . json_encode($m) . ',"params":' . $paramsJson . '}');
};
$toolNames = static fn (array $r): array => array_column($r['body']['result']['tools'] ?? [], 'name');

$readTools = ['list_sessions', 'get_session', 'digest', 'quota_resets', 'list_ai_docs', 'get_ai_doc', 'get_cli_usage', 'get_usage', 'get_next', 'list_wakes', 'list_dropped', 'list_peers'];
$newReadTools = array_slice($readTools, 4);
$runTools = ['launch_session', 'resume_session', 'kill_session', 'schedule_wake', 'cancel_wake', 'schedule_reset', 'rotate_session', 'offer_rotation'];
$writeTools = array_merge(['send_message', 'answer_prompt'], $runTools);
$checkboxLabel = 'Also allow this client to send messages to your sessions, answer their prompts, and start, resume, wake, rotate and stop sessions. Answering can approve a permission prompt, which lets that session run the command it asked for.';
$instructionsOff = 'Use the sessioneer tools to read tracked agent sessions, the sessioneer CLI reference and the AI workflow docs.';
$instructionsOn = 'Use the sessioneer tools to read tracked agent sessions, the sessioneer CLI reference and the AI workflow docs; when allowed, message, answer, start, resume, wake, rotate and stop sessions.';
$rateText = 'Write rate limit reached; try again later';

// One valid argument set per tool.
$validArgs = [
    'list_ai_docs' => [],
    'get_ai_doc' => ['path' => 'skills/run.sh'],
    'get_cli_usage' => ['section' => 'Launch'],
    'get_usage' => [],
    'get_next' => ['target' => 'cc-a'],
    'list_wakes' => ['target' => 'cc-a'],
    'list_dropped' => [],
    'list_peers' => ['target' => 'cc-a'],
    'launch_session' => ['agent' => 'claude', 'workdir' => '/srv/work', 'prompt' => 'hi'],
    'resume_session' => ['agent' => 'claude', 'conversation_id' => 'conv-1'],
    'kill_session' => ['target' => 'cc-a'],
    'schedule_wake' => ['target' => 'cc-a', 'at' => 1900000000, 'message' => 'go'],
    'cancel_wake' => ['job' => 3],
    'schedule_reset' => ['agent' => 'claude', 'expected_reset_at' => 1900000000, 'wake_target' => 'cc-a'],
    'rotate_session' => ['target' => 'cc-a', 'handoff_id' => 5],
    'offer_rotation' => ['target' => 'cc-a', 'clear' => true],
];

// ---- servers --------------------------------------------------------------------------------

$on = $startServer('on', static fn (string $base): array => $env($base, $stateOn));
$off = $startServer('off', static fn (string $base): array => $env($base, $stateOn, ['MCP_WRITE_ENABLED' => '0']));

// ---- consent page and initialize ------------------------------------------------------------

echo "Consent page and initialize\n";
$w = $bootstrap($on['base'], '1');
$writeToken = $w['token'];
$writeClient8 = substr($w['client'], 0, 8);
assert_true($writeToken !== '' && ($w['tokBody']['scope'] ?? null) === 'sessions:read sessions:write', 'success 9: the full OAuth flow with the write box ticked issues a write token');
$formText = (string)preg_replace('/\s+/', ' ', html_entity_decode(strip_tags((string)($w['form']['body'] ?? '')), ENT_QUOTES | ENT_HTML5));
assert_contains($checkboxLabel, $formText, 'D: gate on, the write checkbox carries the exact new label');
$r = $bootstrap($on['base'], null);
$readToken = $r['token'];
assert_true($readToken !== '' && ($r['tokBody']['scope'] ?? null) === 'sessions:read', 'precondition: a read token');
$o = $bootstrap($off['base'], '1');
assert_true(!str_contains((string)($o['form']['body'] ?? ''), 'start, resume, wake'), 'gate off: no write label on the consent page');

foreach (['write' => $writeToken, 'read' => $readToken] as $kind => $tokenValue) {
    assert_equal($instructionsOn, $method($on['base'], $tokenValue, 'initialize', '{"protocolVersion":"2025-06-18"}')['body']['result']['instructions'] ?? null, "D: gate on, {$kind} token: the gate-on instructions");
    assert_equal($instructionsOff, $method($off['base'], $tokenValue, 'initialize', '{"protocolVersion":"2025-06-18"}')['body']['result']['instructions'] ?? null, "D: gate off, {$kind} token: the gate-off instructions");
}

// ---- tools/list -----------------------------------------------------------------------------

echo "tools/list\n";
$listRead = $method($on['base'], $readToken, 'tools/list');
assert_equal($readTools, $toolNames($listRead), 'D: read token, gate on: exactly the 12 read tools, in order');
$listOffW = $method($off['base'], $writeToken, 'tools/list');
assert_equal($readTools, $toolNames($listOffW), 'D: gate off, write token: exactly the 12 read tools, in order');
$listOffR = $method($off['base'], $readToken, 'tools/list');
$sameId = static fn (string $raw): string => (string)preg_replace('/"id":\d+/', '"id":0', $raw);
assert_equal($sameId($listOffR['raw']), $sameId($listOffW['raw']), 'gate off: tools/list is the same for both tokens (ids aside)');
$listWrite = $method($on['base'], $writeToken, 'tools/list');
$names = $toolNames($listWrite);
assert_equal(22, count($names), 'success 9: write effective: 22 tools');
assert_equal($readTools, array_slice($names, 0, 12), 'success 9: the 12 read tools come first, in order');
assert_equal(sorted($writeTools), sorted(array_slice($names, 12)), 'success 9: then exactly the ten write tools');
assert_equal(canonical(array_slice($listRead['body']['result']['tools'] ?? [], 0, 12)), canonical(array_slice($listWrite['body']['result']['tools'] ?? [], 0, 12)), 'the read tool definitions are identical for both tokens');

$defs = [];
foreach ($listWrite['body']['result']['tools'] ?? [] as $d) {
    $defs[$d['name'] ?? ''] = $d;
}
$titles = [
    'list_ai_docs' => 'List AI workflow docs',
    'get_ai_doc' => 'Read an AI workflow doc',
    'get_cli_usage' => 'Read the sessioneer CLI reference',
    'get_usage' => 'Usage and quota',
    'get_next' => 'What a session should do next',
    'list_wakes' => 'Scheduled wake-ups',
    'list_dropped' => 'Dropped work',
    'list_peers' => 'Peers of a session',
    'launch_session' => 'Launch a session',
    'resume_session' => 'Resume a session',
    'kill_session' => 'Stop a session',
    'schedule_wake' => 'Schedule a wake-up',
    'cancel_wake' => 'Cancel a wake-up',
    'schedule_reset' => 'Act after a quota reset',
    'rotate_session' => 'Rotate a session',
    'offer_rotation' => 'Offer a rotation',
];
$props = [
    'list_ai_docs' => [],
    'get_ai_doc' => ['path'],
    'get_cli_usage' => ['section'],
    'get_usage' => [],
    'get_next' => ['all', 'target'],
    'list_wakes' => ['target'],
    'list_dropped' => [],
    'list_peers' => ['target'],
    'launch_session' => ['agent', 'effort', 'mode', 'model', 'no_task_reason', 'profile', 'prompt', 'task_id', 'title', 'workdir'],
    'resume_session' => ['agent', 'conversation_id', 'effort', 'model', 'profile', 'prompt', 'workdir'],
    'kill_session' => ['target'],
    'schedule_wake' => ['at', 'message', 'target'],
    'cancel_wake' => ['job'],
    'schedule_reset' => ['agent', 'expected_reset_at', 'handoff_id', 'plan_id', 'profile', 'wake_target', 'workdir'],
    'rotate_session' => ['agent', 'effort', 'handoff_id', 'model', 'plan_id', 'profile', 'prompt', 'target', 'title', 'workdir'],
    'offer_rotation' => ['clear', 'handoff_id', 'plan_id', 'prompt', 'target'],
];
$required = [
    'get_ai_doc' => ['path'],
    'list_peers' => ['target'],
    'launch_session' => ['agent', 'prompt', 'workdir'],
    'resume_session' => ['agent', 'conversation_id'],
    'kill_session' => ['target'],
    'schedule_wake' => ['at', 'message', 'target'],
    'cancel_wake' => ['job'],
    'schedule_reset' => ['agent', 'expected_reset_at'],
    'rotate_session' => ['target'],
    'offer_rotation' => ['target'],
];
$readAnn = ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false];
foreach ($titles as $name => $title) {
    $d = $defs[$name] ?? [];
    assert_equal($title, $d['title'] ?? null, "{$name}: title");
    assert_true(is_string($d['description'] ?? null) && $d['description'] !== '', "{$name}: a non-empty description");
    $isRun = in_array($name, $runTools, true);
    $ann = $isRun ? ['readOnlyHint' => false, 'destructiveHint' => in_array($name, ['kill_session', 'rotate_session', 'cancel_wake'], true), 'idempotentHint' => false, 'openWorldHint' => false] : $readAnn;
    assert_equal(canonical($ann), canonical($d['annotations'] ?? null), "success 9: {$name}: annotations");
    assert_equal('object', $d['inputSchema']['type'] ?? null, "{$name}: schema type object");
    assert_equal(false, $d['inputSchema']['additionalProperties'] ?? null, "{$name}: additionalProperties false");
    assert_equal($props[$name], sorted(array_keys((array)($d['inputSchema']['properties'] ?? []))), "{$name}: exactly the contract properties");
    assert_equal($required[$name] ?? [], sorted((array)($d['inputSchema']['required'] ?? [])), "{$name}: exactly the contract required properties");
}
foreach (['send_message', 'answer_prompt'] as $name) {
    assert_equal(true, $defs[$name]['annotations']['destructiveHint'] ?? null, "{$name}: still destructive (unchanged)");
}

// ---- deny 1: read token or gate off ---------------------------------------------------------

echo "Deny 1: no run tool without write\n";
$hostAt = count($hostRequests());
foreach ([['read token, gate on', $on, $readToken], ['write token, gate off', $off, $writeToken], ['read token, gate off', $off, $readToken]] as [$label, $srv, $tokenValue]) {
    foreach ($runTools as $name) {
        $auditAt = count($audit($stateOn));
        $res = $call($srv['base'], $tokenValue, $name, $validArgs[$name]);
        assert_equal(['code' => -32602, 'message' => 'Unknown tool'], $res['body']['error'] ?? null, "deny 1: {$label}: {$name} is -32602 Unknown tool");
        assert_equal($auditAt, count($audit($stateOn)), "deny 1: {$label}: {$name}: no audit row");
    }
}
assert_equal($hostAt, count($hostRequests()), 'deny 1: no run tool call reached the host');

echo "Deny 1: section A read tools are listed and work without write\n";
foreach ([['read token, gate on', $on, $readToken], ['write token, gate off', $off, $writeToken]] as [$label, $srv, $tokenValue]) {
    foreach ($newReadTools as $name) {
        $hostAt = count($hostRequests());
        $res = $call($srv['base'], $tokenValue, $name, $validArgs[$name]);
        assert_equal(false, $res['body']['result']['isError'] ?? null, "deny 1: {$label}: {$name} works" . (isset($res['body']['error']) ? ' - got ' . json_encode($res['body']['error']) : ''));
        assert_equal([canonical(['action' => 'mcp_read', 'tool' => $name, 'args' => $validArgs[$name]])], canonical(array_slice($hostRequests(), $hostAt)), "{$label}: {$name} reaches the host as exactly one mcp_read with the args");
    }
}

// ---- schema violations ----------------------------------------------------------------------

echo "Schema violations are -32602 with no host call and no audit row\n";
$s200 = str_repeat('s', 200);
$p4001 = str_repeat('p', 4001);
$l = '"agent":"claude","workdir":"/srv/work"';
$rs = '"agent":"claude","conversation_id":"conv-1"';
$sr = '"agent":"claude","expected_reset_at":1900000000';
$neverForwarded = ['from' => '"cc-b"', 'force' => 'true', 'as_user' => 'true', 'allowed_tools' => '["Bash"]', 'disallowed_tools' => '["Read"]', 'no_tools' => 'true', 'enable_task_tools' => 'true', 'caller_config_dir' => '"/home/x/.claude-work"', 'runtime' => '"tmux"', 'post' => 'true', 'intent' => '"park"', 'no_gates' => 'true', 'dry_run' => 'true', 'tags' => '["x"]', 'include_prompt' => 'true'];
$invalid = [
    // section A
    ['list_ai_docs', '{"x":1}', 'an unknown property'],
    ['list_ai_docs', '[1]', 'arguments as a non-empty list'],
    ['get_ai_doc', '{}', 'no path'],
    ['get_ai_doc', '{"path":""}', 'empty path'],
    ['get_ai_doc', '{"path":".."}', '..'],
    ['get_ai_doc', '{"path":"../top.md"}', '../top.md'],
    ['get_ai_doc', '{"path":"./x"}', './x'],
    ['get_ai_doc', '{"path":"skills/./run.sh"}', 'a . segment'],
    ['get_ai_doc', '{"path":"skills/../guide.md"}', 'a .. segment'],
    ['get_ai_doc', '{"path":"skills/."}', 'a trailing . segment'],
    ['get_ai_doc', '{"path":"skills//run.sh"}', 'an empty segment'],
    ['get_ai_doc', '{"path":"/etc/passwd"}', 'an absolute path'],
    ['get_ai_doc', '{"path":"has space.md"}', 'a space'],
    ['get_ai_doc', '{"path":"guide.md\n"}', 'a trailing newline'],
    ['get_ai_doc', '{"path":"' . str_repeat('a', 301) . '"}', 'a path of 301 characters'],
    ['get_ai_doc', '{"path":5}', 'an integer path'],
    ['get_ai_doc', '{"path":"guide.md","root":"/etc"}', 'an unknown property root'],
    ['get_cli_usage', '{"section":""}', 'an empty section'],
    ['get_cli_usage', '{"section":"' . $s200 . 's"}', 'a section of 201 characters'],
    ['get_cli_usage', '{"section":5}', 'an integer section'],
    ['get_cli_usage', '{"path":"/etc/passwd"}', 'a path property'],
    ['get_usage', '{"x":1}', 'an unknown property'],
    ['get_next', '{}', 'neither target nor all'],
    ['get_next', '{"target":"cc-a","all":true}', 'both target and all'],
    ['get_next', '{"all":false}', 'all false'],
    ['get_next', '{"all":"true"}', 'all as a string'],
    ['get_next', '{"target":"cc a"}', 'a target with a space'],
    ['get_next', '{"target":"cc-a","post":true}', 'deny 5: a post key'],
    ['get_next', '{"target":"cc-a","intent":"park"}', 'an intent key'],
    ['get_next', '{"target":"cc-a","handoff_id":5}', 'a handoff_id key'],
    ['get_next', '{"target":"cc-a","no_gates":true}', 'a no_gates key'],
    ['list_wakes', '{"target":""}', 'an empty target'],
    ['list_wakes', '{"target":"a/b"}', 'a target with a slash'],
    ['list_wakes', '{"include_prompt":false}', 'an include_prompt key'],
    ['list_dropped', '{"x":1}', 'an unknown property'],
    ['list_peers', '{}', 'no target'],
    ['list_peers', '{"target":"cc-a\n"}', 'a target with a trailing newline'],
    ['list_peers', '{"target":"cc-a","from":"cc-b"}', 'a from key'],
    // launch_session
    ['launch_session', null, 'arguments missing'],
    ['launch_session', '{' . $l . '}', 'no prompt'],
    ['launch_session', '{"workdir":"/srv/work","prompt":"hi"}', 'no agent'],
    ['launch_session', '{"agent":"claude","prompt":"hi"}', 'no workdir'],
    ['launch_session', '{"agent":"gemini","workdir":"/srv/work","prompt":"hi"}', 'unknown agent'],
    ['launch_session', '{"agent":"Claude","workdir":"/srv/work","prompt":"hi"}', 'agent in the wrong case'],
    ['launch_session', '{"agent":"antigravity","workdir":"/srv/work","prompt":"hi"}', 'agent antigravity'],
    ['launch_session', '{"agent":5,"workdir":"/srv/work","prompt":"hi"}', 'integer agent'],
    ['launch_session', '{' . $l . ',"prompt":"hi","mode":"bypassPermissions"}', 'unknown mode'],
    ['launch_session', '{' . $l . ',"prompt":"hi","mode":"Plan"}', 'mode in the wrong case'],
    ['launch_session', '{"agent":"claude","workdir":5,"prompt":"hi"}', 'integer workdir'],
    ['launch_session', '{' . $l . ',"prompt":""}', 'empty prompt'],
    ['launch_session', '{' . $l . ',"prompt":"   "}', 'prompt of spaces'],
    ['launch_session', '{' . $l . ',"prompt":"\t\n"}', 'prompt of tab and newline'],
    ['launch_session', '{' . $l . ',"prompt":"' . $p4001 . '"}', 'prompt of 4001 characters'],
    ['launch_session', '{' . $l . ',"prompt":"hi\u001b[2J"}', 'prompt with ESC'],
    ['launch_session', '{' . $l . ',"prompt":"hi\u0000"}', 'prompt with NUL'],
    ['launch_session', '{' . $l . ',"prompt":"hi\rthere"}', 'prompt with CR'],
    ['launch_session', '{' . $l . ',"prompt":"hi\u007f"}', 'prompt with DEL'],
    ['launch_session', '{' . $l . ',"prompt":"hi\u0085"}', 'prompt with NEL'],
    ['launch_session', '{' . $l . ',"prompt":["hi"]}', 'list prompt'],
    ['launch_session', '{' . $l . ',"prompt":"hi","title":""}', 'empty title'],
    ['launch_session', '{' . $l . ',"prompt":"hi","title":"  "}', 'title of spaces'],
    ['launch_session', '{' . $l . ',"prompt":"hi","title":"' . $s200 . 's"}', 'title of 201 characters'],
    ['launch_session', '{' . $l . ',"prompt":"hi","title":"t\u001b"}', 'title with ESC'],
    ['launch_session', '{' . $l . ',"prompt":"hi","title":"t\u009b"}', 'title with a C1 control'],
    ['launch_session', '{' . $l . ',"prompt":"hi","profile":"my profile"}', 'profile with a space'],
    ['launch_session', '{' . $l . ',"prompt":"hi","profile":"' . str_repeat('p', 65) . '"}', 'profile of 65 characters'],
    ['launch_session', '{' . $l . ',"prompt":"hi","profile":"a/b"}', 'profile with a slash'],
    ['launch_session', '{' . $l . ',"prompt":"hi","profile":""}', 'empty profile'],
    ['launch_session', '{' . $l . ',"prompt":"hi","model":"opus;rm"}', 'model with a semicolon'],
    ['launch_session', '{' . $l . ',"prompt":"hi","model":"' . str_repeat('m', 101) . '"}', 'model of 101 characters'],
    ['launch_session', '{' . $l . ',"prompt":"hi","model":"a b"}', 'model with a space'],
    ['launch_session', '{' . $l . ',"prompt":"hi","model":""}', 'empty model'],
    ['launch_session', '{' . $l . ',"prompt":"hi","effort":"HIGH"}', 'effort in upper case'],
    ['launch_session', '{' . $l . ',"prompt":"hi","effort":"' . str_repeat('e', 21) . '"}', 'effort of 21 letters'],
    ['launch_session', '{' . $l . ',"prompt":"hi","effort":"x-high"}', 'effort with a hyphen'],
    ['launch_session', '{' . $l . ',"prompt":"hi","effort":""}', 'empty effort'],
    ['launch_session', '{' . $l . ',"prompt":"hi","task_id":0}', 'task_id 0'],
    ['launch_session', '{' . $l . ',"prompt":"hi","task_id":10000000000}', 'task_id over 9999999999'],
    ['launch_session', '{' . $l . ',"prompt":"hi","task_id":"12"}', 'task_id as a string'],
    ['launch_session', '{' . $l . ',"prompt":"hi","task_id":1.5}', 'fractional task_id'],
    ['launch_session', '{' . $l . ',"prompt":"hi","no_task_reason":""}', 'empty no_task_reason'],
    ['launch_session', '{' . $l . ',"prompt":"hi","no_task_reason":"   "}', 'no_task_reason of spaces'],
    ['launch_session', '{' . $l . ',"prompt":"hi","no_task_reason":"' . $s200 . 's"}', 'no_task_reason of 201 characters'],
    ['launch_session', '{' . $l . ',"prompt":"hi","no_task_reason":"r\u001b[2J"}', 'no_task_reason with ESC'],
    ['launch_session', '{' . $l . ',"prompt":"hi","no_task_reason":"r\u0000"}', 'no_task_reason with NUL'],
    ['launch_session', '{' . $l . ',"prompt":"hi","no_task_reason":"r\u009b"}', 'no_task_reason with a C1 control'],
    ['launch_session', '{' . $l . ',"prompt":"hi","no_task_reason":5}', 'integer no_task_reason'],
    ['launch_session', '{' . $l . ',"prompt":"hi","no_task_reason":["r"]}', 'list no_task_reason'],
    ['resume_session', '{"agent":"claude","conversation_id":"conv-1","no_task_reason":"r"}', 'no_task_reason on resume_session (unknown property)'],
    ['launch_session', '{' . $l . ',"prompt":"hi","agent_session_id":"conv-1"}', 'an agent_session_id key'],
    ['launch_session', '{' . $l . ',"prompt":"hi","target":"cc-a"}', 'a target key'],
    // resume_session
    ['resume_session', '{"agent":"claude"}', 'no conversation_id'],
    ['resume_session', '{"conversation_id":"conv-1"}', 'no agent'],
    ['resume_session', '{"agent":"gemini","conversation_id":"conv-1"}', 'unknown agent'],
    ['resume_session', '{"agent":"claude","conversation_id":""}', 'empty conversation_id'],
    ['resume_session', '{"agent":"claude","conversation_id":"a/b"}', 'conversation_id with a slash'],
    ['resume_session', '{"agent":"claude","conversation_id":"a b"}', 'conversation_id with a space'],
    ['resume_session', '{"agent":"claude","conversation_id":"conv-1\n"}', 'conversation_id with a trailing newline'],
    ['resume_session', '{"agent":"claude","conversation_id":"' . $s200 . 's"}', 'conversation_id of 201 characters'],
    ['resume_session', '{"agent":"claude","conversation_id":5}', 'integer conversation_id'],
    ['resume_session', '{' . $rs . ',"prompt":""}', 'empty prompt'],
    ['resume_session', '{' . $rs . ',"prompt":" "}', 'blank prompt'],
    ['resume_session', '{' . $rs . ',"prompt":"x\u0001"}', 'prompt with SOH'],
    ['resume_session', '{' . $rs . ',"prompt":"' . $p4001 . '"}', 'prompt of 4001 characters'],
    ['resume_session', '{' . $rs . ',"mode":"plan"}', 'a mode key (not a resume property)'],
    ['resume_session', '{' . $rs . ',"title":"x"}', 'a title key (not a resume property)'],
    ['resume_session', '{' . $rs . ',"target":"cc-a"}', 'a target key'],
    ['resume_session', '{' . $rs . ',"profile":"a b"}', 'profile with a space'],
    // kill_session
    ['kill_session', '{}', 'no target'],
    ['kill_session', '{"target":""}', 'empty target'],
    ['kill_session', '{"target":"a b"}', 'target with a space'],
    ['kill_session', '{"target":"cc-a\n"}', 'target with a trailing newline'],
    ['kill_session', '{"target":"' . $s200 . 's"}', 'target of 201 characters'],
    ['kill_session', '{"target":"cc-é"}', 'target with a non-ASCII letter'],
    // schedule_wake
    ['schedule_wake', '{"at":1900000000,"message":"go"}', 'no target'],
    ['schedule_wake', '{"target":"cc-a","message":"go"}', 'no at'],
    ['schedule_wake', '{"target":"cc-a","at":1900000000}', 'no message'],
    ['schedule_wake', '{"target":"cc-a","at":"1900000000","message":"go"}', 'at as a string'],
    ['schedule_wake', '{"target":"cc-a","at":1900000000.5,"message":"go"}', 'fractional at'],
    ['schedule_wake', '{"target":"cc-a","at":1900000000,"message":""}', 'empty message'],
    ['schedule_wake', '{"target":"cc-a","at":1900000000,"message":" \n"}', 'blank message'],
    ['schedule_wake', '{"target":"cc-a","at":1900000000,"message":"go\u001b"}', 'message with ESC'],
    ['schedule_wake', '{"target":"cc-a","at":1900000000,"message":"go\u0090"}', 'message with a C1 control'],
    ['schedule_wake', '{"target":"cc-a","at":1900000000,"message":"' . $p4001 . '"}', 'message of 4001 characters'],
    ['schedule_wake', '{"target":"cc-a","at":1900000000,"message":"go","prompt":"x"}', 'a prompt key'],
    // cancel_wake
    ['cancel_wake', '{}', 'no job'],
    ['cancel_wake', '{"job":0}', 'job 0'],
    ['cancel_wake', '{"job":-3}', 'negative job'],
    ['cancel_wake', '{"job":"3"}', 'job as a string'],
    ['cancel_wake', '{"job":3.5}', 'fractional job'],
    ['cancel_wake', '{"job":true}', 'boolean job'],
    ['cancel_wake', '{"job":3,"target":"cc-a"}', 'a target key'],
    // schedule_reset
    ['schedule_reset', '{"expected_reset_at":1900000000,"wake_target":"cc-a"}', 'no agent'],
    ['schedule_reset', '{"agent":"claude","wake_target":"cc-a"}', 'no expected_reset_at'],
    ['schedule_reset', '{"agent":"Claude","expected_reset_at":1900000000,"wake_target":"cc-a"}', 'agent with an upper-case letter'],
    ['schedule_reset', '{"agent":"","expected_reset_at":1900000000,"wake_target":"cc-a"}', 'empty agent'],
    ['schedule_reset', '{"agent":"' . str_repeat('a', 41) . '","expected_reset_at":1900000000,"wake_target":"cc-a"}', 'agent of 41 letters'],
    ['schedule_reset', '{"agent":"open-code","expected_reset_at":1900000000,"wake_target":"cc-a"}', 'agent with a hyphen'],
    ['schedule_reset', '{"agent":"claude","expected_reset_at":"1900000000","wake_target":"cc-a"}', 'expected_reset_at as a string'],
    ['schedule_reset', '{' . $sr . '}', 'deny 9: none of wake_target, handoff_id, plan_id'],
    ['schedule_reset', '{' . $sr . ',"wake_target":"cc-a","handoff_id":5}', 'deny 9: wake_target and handoff_id'],
    ['schedule_reset', '{' . $sr . ',"handoff_id":5,"plan_id":6}', 'deny 9: handoff_id and plan_id'],
    ['schedule_reset', '{' . $sr . ',"wake_target":"cc-a","handoff_id":5,"plan_id":6}', 'deny 9: all three'],
    ['schedule_reset', '{' . $sr . ',"wake_target":"cc-a","workdir":"/srv/work"}', 'deny 9: workdir with wake_target'],
    ['schedule_reset', '{' . $sr . ',"handoff_id":0}', 'handoff_id 0'],
    ['schedule_reset', '{' . $sr . ',"plan_id":"6"}', 'plan_id as a string'],
    ['schedule_reset', '{' . $sr . ',"wake_target":"a b"}', 'wake_target with a space'],
    ['schedule_reset', '{' . $sr . ',"wake_target":"cc-a","profile":"my profile"}', 'profile with a space'],
    ['schedule_reset', '{' . $sr . ',"wake_target":"cc-a","prompt":"x"}', 'a prompt key (no free text)'],
    ['schedule_reset', '{' . $sr . ',"wake_target":"cc-a","message":"x"}', 'a message key (no free text)'],
    ['schedule_reset', '{' . $sr . ',"wake_target":"cc-a","approved":true}', 'an approved key'],
    ['schedule_reset', '{' . $sr . ',"session":"cc-a"}', 'a session key'],
    // rotate_session
    ['rotate_session', '{"handoff_id":5}', 'no target'],
    ['rotate_session', '{"target":"cc-a"}', 'deny 10: no source'],
    ['rotate_session', '{"target":"cc-a","handoff_id":5,"plan_id":6}', 'deny 10: handoff_id and plan_id'],
    ['rotate_session', '{"target":"cc-a","handoff_id":5,"prompt":"x"}', 'deny 10: handoff_id and prompt'],
    ['rotate_session', '{"target":"cc-a","plan_id":6,"prompt":"x"}', 'deny 10: plan_id and prompt'],
    ['rotate_session', '{"target":"cc-a","handoff_id":0}', 'handoff_id 0'],
    ['rotate_session', '{"target":"cc-a","handoff_id":"5"}', 'handoff_id as a string'],
    ['rotate_session', '{"target":"cc-a","prompt":""}', 'empty prompt'],
    ['rotate_session', '{"target":"cc-a","prompt":"  "}', 'blank prompt'],
    ['rotate_session', '{"target":"cc-a","prompt":"x\u001b"}', 'prompt with ESC'],
    ['rotate_session', '{"target":"cc-a","prompt":"' . $p4001 . '"}', 'prompt of 4001 characters'],
    ['rotate_session', '{"target":"cc-a","handoff_id":5,"title":""}', 'empty title'],
    ['rotate_session', '{"target":"cc-a","handoff_id":5,"title":"t\u0007"}', 'title with BEL'],
    ['rotate_session', '{"target":"cc-a","handoff_id":5,"agent":"gemini"}', 'unknown agent'],
    ['rotate_session', '{"target":"cc-a","handoff_id":5,"mode":"plan"}', 'a mode key'],
    ['rotate_session', '{"target":"cc a","handoff_id":5}', 'target with a space'],
    // offer_rotation
    ['offer_rotation', '{"clear":true}', 'no target'],
    ['offer_rotation', '{"target":"cc-a"}', 'deny 10: no source'],
    ['offer_rotation', '{"target":"cc-a","clear":false}', 'clear false'],
    ['offer_rotation', '{"target":"cc-a","clear":"true"}', 'clear as a string'],
    ['offer_rotation', '{"target":"cc-a","prompt":"x","clear":true}', 'deny 10: prompt and clear'],
    ['offer_rotation', '{"target":"cc-a","handoff_id":5,"plan_id":6}', 'deny 10: handoff_id and plan_id'],
    ['offer_rotation', '{"target":"cc-a","handoff_id":5,"prompt":"x"}', 'deny 10: handoff_id and prompt'],
    ['offer_rotation', '{"target":"cc-a","prompt":"\n"}', 'blank prompt'],
    ['offer_rotation', '{"target":"cc-a","prompt":"x\u009f"}', 'prompt with a C1 control'],
    ['offer_rotation', '{"target":"cc-a","prompt":"x","title":"t"}', 'a title key'],
];
foreach ($runTools as $name) {
    $base = (string)json_encode($validArgs[$name]);
    foreach ($neverForwarded as $key => $json) {
        $invalid[] = [$name, substr($base, 0, -1) . ',"' . $key . '":' . $json . '}', "deny 6: never-forwarded key {$key}"];
    }
}
foreach ($invalid as [$name, $argsJson, $label]) {
    $hostAt = count($hostRequests());
    $auditAt = count($audit($stateOn));
    $res = $callRaw($on['base'], $writeToken, $name, $argsJson);
    $err = $res['body']['error'] ?? [];
    assert_equal(-32602, $err['code'] ?? null, "{$name}, {$label}: -32602");
    assert_true(
        is_string($err['message'] ?? null) && $err['message'] !== '' && strlen($err['message']) <= 300 && ($err['message'] ?? '') !== 'Unknown tool'
            && count($hostRequests()) === $hostAt && count($audit($stateOn)) === $auditAt,
        "{$name}, {$label}: a short validation message, no host call, no audit row"
    );
}

// ---- valid calls reach the host verbatim ----------------------------------------------------

echo "Valid calls reach the host verbatim\n";
$t200 = str_repeat('t', 200);
$valid = [
    ['list_ai_docs', []],
    ['get_ai_doc', ['path' => 'guide.md']],
    ['get_ai_doc', ['path' => '.hidden/notes_v1.2-final.md']],
    ['get_ai_doc', ['path' => str_repeat('a', 300)]],
    ['get_cli_usage', []],
    ['get_cli_usage', ['section' => $t200]],
    ['get_usage', []],
    ['get_next', ['target' => 'cc-A.b_c:9-z']],
    ['get_next', ['all' => true]],
    ['list_wakes', []],
    ['list_wakes', ['target' => 'conv-1']],
    ['list_dropped', []],
    ['list_peers', ['target' => $t200]],
    ['launch_session', ['agent' => 'claude', 'workdir' => '/srv/work', 'prompt' => 'x']],
    ['launch_session', ['agent' => 'codex', 'workdir' => '/srv/work', 'prompt' => str_repeat('p', 4000), 'model' => 'org/model:tag', 'effort' => 'high', 'mode' => 'plan', 'profile' => 'work_1.x-y', 'title' => $t200, 'task_id' => 9999999999]],
    ['launch_session', ['agent' => 'claude', 'workdir' => '/srv/work', 'prompt' => 'x', 'no_task_reason' => 'quick experiment ✓']],
    ['launch_session', ['agent' => 'codex', 'workdir' => '/srv/work', 'prompt' => 'x', 'no_task_reason' => $t200]],
    ['launch_session', ['agent' => 'claude', 'workdir' => '/srv/work', 'prompt' => 'x', 'no_task_reason' => 'r']],
    ['launch_session', ['agent' => 'ollama', 'workdir' => '/srv/work', 'prompt' => "line one\n\tline two", 'model' => 'claude-opus-4-5[1m]', 'mode' => 'acceptEdits', 'task_id' => 1]],
    ['launch_session', ['agent' => 'opencode', 'workdir' => '/srv/work', 'prompt' => 'é' . str_repeat('x', 3999), 'model' => str_repeat('m', 100), 'effort' => str_repeat('e', 20), 'profile' => str_repeat('p', 64), 'mode' => 'auto']],
    ['launch_session', ['agent' => 'claude', 'workdir' => '/srv/work', 'prompt' => 'x', 'mode' => 'default']],
    ['launch_session', ['agent' => 'claude', 'workdir' => '/srv/work', 'prompt' => 'x', 'mode' => 'dontAsk']],
    ['resume_session', ['agent' => 'claude', 'conversation_id' => '11111111-2222-4333-8444-555555555555']],
    ['resume_session', ['agent' => 'codex', 'conversation_id' => $t200, 'prompt' => 'carry on', 'model' => 'gpt-5', 'effort' => 'low', 'profile' => 'default', 'workdir' => '/srv/work']],
    ['kill_session', ['target' => $t200]],
    ['schedule_wake', ['target' => 'cc-a', 'at' => 1900000000, 'message' => str_repeat('w', 4000)]],
    ['cancel_wake', ['job' => 1]],
    ['schedule_reset', ['agent' => 'claude', 'expected_reset_at' => 1900000000, 'profile' => 'work', 'wake_target' => 'cc-a']],
    ['schedule_reset', ['agent' => 'codex', 'expected_reset_at' => 1900000000, 'handoff_id' => 5, 'workdir' => '/srv/work']],
    ['schedule_reset', ['agent' => str_repeat('a', 40), 'expected_reset_at' => 1900000000, 'plan_id' => 1]],
    ['rotate_session', ['target' => 'cc-a', 'plan_id' => 7, 'agent' => 'codex', 'model' => 'gpt-5', 'effort' => 'medium', 'profile' => 'default', 'workdir' => '/srv/work', 'title' => 'Next']],
    ['rotate_session', ['target' => 'cc-a', 'prompt' => 'finish it']],
    ['offer_rotation', ['target' => 'cc-a', 'prompt' => 'take over']],
    ['offer_rotation', ['target' => 'cc-a', 'handoff_id' => 9]],
    ['offer_rotation', ['target' => 'cc-a', 'plan_id' => 9]],
];
foreach ($valid as $i => [$name, $args]) {
    $hostAt = count($hostRequests());
    $res = $call($on['base'], $writeToken, $name, $args);
    $sent = array_slice($hostRequests(), $hostAt);
    $label = "{$name} valid #{$i}";
    assert_true(!isset($res['body']['error']), "{$label}: accepted" . (isset($res['body']['error']) ? ' - got ' . json_encode($res['body']['error']) : ''));
    $expected = in_array($name, $runTools, true)
        ? ['action' => 'mcp_write', 'tool' => $name, 'args' => $args, 'client' => $writeClient8]
        : ['action' => 'mcp_read', 'tool' => $name, 'args' => $args];
    assert_equal([canonical($expected)], canonical($sent), "{$label}: the host receives exactly one request with the args verbatim");
    assert_equal(false, $res['body']['result']['isError'] ?? null, "{$label}: isError false");
}

// ---- audit (section C) ----------------------------------------------------------------------

echo "Audit: params, target and text_chars per run tool\n";
$lastRow = static function () use ($audit, $stateOn): array {
    $rows = $audit($stateOn);

    return end($rows) ?: [];
};
$cols = array_keys($lastRow());
assert_true(in_array('params', $cols, true), 'C: write_audit has a params column');
$auditCases = [
    ['launch_session', ['agent' => 'claude', 'workdir' => '/srv/work', 'prompt' => 'Héllo ✓ there', 'model' => 'opus', 'effort' => 'high', 'mode' => 'plan', 'profile' => 'work', 'title' => 'Named ✓', 'task_id' => 42], '/srv/work', ['agent' => 'claude', 'workdir' => '/srv/work', 'model' => 'opus', 'effort' => 'high', 'mode' => 'plan', 'profile' => 'work', 'task_id' => 42], mb_strlen('Héllo ✓ there')],
    ['launch_session', ['agent' => 'claude', 'workdir' => '/srv/work', 'prompt' => 'abc', 'no_task_reason' => 'free text reason'], '/srv/work', ['agent' => 'claude', 'workdir' => '/srv/work'], 3],
    ['resume_session', ['agent' => 'claude', 'conversation_id' => 'conv-9', 'prompt' => 'abc', 'workdir' => '/srv/work'], 'conv-9', ['agent' => 'claude', 'conversation_id' => 'conv-9', 'workdir' => '/srv/work'], 3],
    ['resume_session', ['agent' => 'codex', 'conversation_id' => 'conv-10'], 'conv-10', ['agent' => 'codex', 'conversation_id' => 'conv-10'], null],
    ['schedule_wake', ['target' => 'cc-w', 'at' => 1900000000, 'message' => 'wake ✓ up'], 'cc-w', ['at' => 1900000000], mb_strlen('wake ✓ up')],
    ['cancel_wake', ['job' => 7], 'job:7', ['job' => 7], null],
    ['schedule_reset', ['agent' => 'claude', 'profile' => 'work', 'expected_reset_at' => 1900000123, 'handoff_id' => 5, 'workdir' => '/srv/work'], 'claude:work', ['agent' => 'claude', 'profile' => 'work', 'expected_reset_at' => 1900000123, 'handoff_id' => 5, 'workdir' => '/srv/work'], null],
    ['schedule_reset', ['agent' => 'codex', 'expected_reset_at' => 1900000123, 'wake_target' => 'cc-a'], 'codex', ['agent' => 'codex', 'expected_reset_at' => 1900000123, 'wake_target' => 'cc-a'], null],
    ['rotate_session', ['target' => 'cc-r', 'prompt' => 'go on', 'agent' => 'claude', 'title' => 'Next one'], 'cc-r', ['agent' => 'claude'], 5],
    ['offer_rotation', ['target' => 'cc-o', 'clear' => true], 'cc-o', ['clear' => true], null],
    ['offer_rotation', ['target' => 'cc-o', 'plan_id' => 8], 'cc-o', ['plan_id' => 8], null],
];
foreach ($auditCases as [$name, $args, $target, $params, $chars]) {
    $res = $call($on['base'], $writeToken, $name, $args);
    assert_equal(false, $res['body']['result']['isError'] ?? null, "C: {$name} succeeds against the stub");
    $row = $lastRow();
    $label = "C: {$name} " . json_encode(array_keys($args));
    assert_equal($name, $row['tool'] ?? null, "{$label}: audit tool");
    assert_equal($target, $row['target'] ?? null, "{$label}: audit target");
    assert_equal('ok', $row['outcome'] ?? null, "{$label}: audit outcome ok");
    $decoded = is_string($row['params'] ?? null) ? json_decode($row['params'], true) : null;
    assert_equal(canonical($params), canonical($decoded), "{$label}: params is the JSON of the non-free-text args only");
    assert_equal($chars, ($row['text_chars'] ?? null) === null ? null : (int)$row['text_chars'], "{$label}: text_chars");
    foreach (['prompt', 'message', 'title', 'no_task_reason'] as $free) {
        assert_true(!is_array($decoded) || !array_key_exists($free, $decoded), "{$label}: params never holds {$free}");
    }
}
$res = $call($on['base'], $writeToken, 'rotate_session', ['target' => 'cc-r', 'handoff_id' => 5]);
$row = $lastRow();
assert_equal(['cc-r', null], [$row['target'] ?? null, $row['text_chars'] ?? null], 'C: rotate_session from a handoff: target, text_chars NULL');
assert_equal(['handoff_id' => 5], is_string($row['params'] ?? null) ? json_decode($row['params'], true) : null, 'C: rotate_session from a handoff: params holds handoff_id');
$res = $call($on['base'], $writeToken, 'kill_session', ['target' => 'cc-k']);
$row = $lastRow();
assert_equal(['kill_session', 'cc-k', null], [$row['tool'] ?? null, $row['target'] ?? null, $row['text_chars'] ?? null], 'C: kill_session: target, no text_chars');
$killParams = is_string($row['params'] ?? null) ? json_decode($row['params'], true) : null;
assert_true($killParams === null || $killParams === [], 'C: kill_session has no non-free-text args besides target: params is empty or NULL');
$call($on['base'], $writeToken, 'send_message', ['target' => 'cc-s', 'message' => 'plain']);
$row = $lastRow();
assert_equal(['send_message', null], [$row['tool'] ?? null, col($row, 'params')], 'C: a send_message row has params NULL');
$call($on['base'], $writeToken, 'answer_prompt', ['target' => 'cc-s', 'option' => 1, 'expected_label' => 'Yes']);
$row = $lastRow();
assert_equal(['answer_prompt', null], [$row['tool'] ?? null, col($row, 'params')], 'C: an answer_prompt row has params NULL');

// ---- deny 12: redaction ---------------------------------------------------------------------

echo "Deny 12: no prompt, message or title text reaches storage or logs\n";
$marker = 'RUNMARK' . bin2hex(random_bytes(8));
$secret = 'sk-ant-api03-' . bin2hex(random_bytes(20));
$text = "do it {$marker} with {$secret} ✓";
foreach ([
    ['launch_session', ['agent' => 'claude', 'workdir' => '/srv/work', 'prompt' => $text, 'title' => "T {$marker}"], mb_strlen($text)],
    ['schedule_wake', ['target' => 'cc-red', 'at' => 1900000000, 'message' => $text], mb_strlen($text)],
    ['rotate_session', ['target' => 'cc-red', 'prompt' => $text, 'title' => "T {$marker}"], mb_strlen($text)],
    ['offer_rotation', ['target' => 'cc-red', 'prompt' => $text], mb_strlen($text)],
] as [$name, $args, $chars]) {
    $res = $call($on['base'], $writeToken, $name, $args);
    assert_equal(false, $res['body']['result']['isError'] ?? null, "deny 12: {$name} with a marked prompt succeeds against the stub");
    $row = $lastRow();
    assert_equal($name, $row['tool'] ?? null, "deny 12: {$name} is audited");
    assert_equal($chars, ($row['text_chars'] ?? null) === null ? null : (int)$row['text_chars'], "deny 12: {$name}: text_chars is the character count");
    $decoded = is_string($row['params'] ?? null) ? json_decode($row['params'], true) : [];
    foreach (['prompt', 'message', 'title', 'no_task_reason'] as $free) {
        assert_true(!is_array($decoded) || !array_key_exists($free, $decoded), "deny 12: {$name}: params holds no {$free}");
    }
}
$raw = '';
foreach (['', '-wal', '-shm'] as $suffix) {
    $raw .= (string)@file_get_contents($stateOn . '/mcp.sqlite' . $suffix);
}
$dump = (string)json_encode($audit($stateOn));
$logs = (string)file_get_contents($on['log']) . (string)file_get_contents($off['log']);
foreach (['marker' => $marker, 'secret' => $secret] as $label => $needle) {
    assert_true(!str_contains($raw, $needle), "deny 12: the {$label} never appears in mcp.sqlite (or its WAL)");
    assert_true(!str_contains($dump, $needle), "deny 12: the {$label} never appears in write_audit");
    assert_true(!str_contains($logs, $needle), "deny 12: the {$label} never appears in the server log");
}

// ---- deny 11: one shared write rate limit ----------------------------------------------------

echo "Deny 11: the write rate limit is shared by every write tool\n";
$rate = $startServer('rate', static fn (string $base): array => $env($base, $stateRate, ['MCP_WRITE_RATE_LIMIT' => '2']));
$rw = $bootstrap($rate['base'], '1');
assert_true($rw['token'] !== '', 'precondition: a write token on the rate server');
$callRaw($rate['base'], $rw['token'], 'launch_session', '{"agent":"claude","workdir":"/srv/work"}');
$callRaw($rate['base'], $rw['token'], 'kill_session', '{"target":"a b"}');
assert_equal([], $audit($stateRate), 'invalid run tool calls are not audited (and not counted)');
$hostAt = count($hostRequests());
$first = $call($rate['base'], $rw['token'], 'send_message', ['target' => 'cc-rate', 'message' => 'one']);
$second = $call($rate['base'], $rw['token'], 'launch_session', ['agent' => 'claude', 'workdir' => '/srv/work', 'prompt' => 'two']);
assert_equal([false, false], [$first['body']['result']['isError'] ?? null, $second['body']['result']['isError'] ?? null], 'deny 11: a send_message and a launch_session are both accepted');
assert_equal(2, count(array_slice($hostRequests(), $hostAt)), 'and both reach the host');
foreach ($runTools as $name) {
    $res = $call($rate['base'], $rw['token'], $name, $validArgs[$name]);
    assert_equal(['ok' => false, 'message' => $rateText], $res['body']['result']['structuredContent'] ?? null, "deny 11: a third write ({$name}) is rate_limited");
    assert_equal(true, $res['body']['result']['isError'] ?? null, "deny 11: {$name}: isError true");
}
assert_equal(2, count(array_slice($hostRequests(), $hostAt)), 'deny 11: no rate-limited call reached the host');
$rows = $audit($stateRate);
assert_equal(array_merge(['ok', 'ok'], array_fill(0, count($runTools), 'rate_limited')), array_column($rows, 'outcome'), 'deny 11: audit outcomes ok, ok, then rate_limited for every run tool');
$cancelRow = array_values(array_filter($rows, static fn (array $row): bool => ($row['tool'] ?? null) === 'cancel_wake'))[0] ?? [];
assert_equal(['job:3', ['job' => 3]], [$cancelRow['target'] ?? null, is_string($cancelRow['params'] ?? null) ? json_decode($cancelRow['params'], true) : null], 'deny 11: a rate_limited row still carries its target and params');
$read = $call($rate['base'], $rw['token'], 'list_ai_docs', []);
assert_equal(false, $read['body']['result']['isError'] ?? null, 'read tools are not affected by the write rate limit');

test_exit();
