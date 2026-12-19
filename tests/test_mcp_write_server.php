<?php

declare(strict_types=1);

/**
 * MCP write tools, web half, over real HTTP: php -S with public/index.php as the router (as in
 * test_mcp_http.php) and a stub host agent (tests/fixtures/mcp_write_host_stub.php behind
 * tests/lib/socket_harness.php) that logs every request it receives and answers by target. Covers
 * discovery and the consent checkbox per gate, the granted scope, tools/list and tools/call per
 * token and gate, every schema violation and boundary of send_message and answer_prompt, the order
 * of checks (unknown tool, arguments, write rate limit, host call), the result envelope, the
 * write_audit rows (columns, outcomes, 90-day pruning, no message text, the pending row written
 * before the host call, an insert failure refusing the write, an update failure not blocking the
 * result), the write rate limit, the host-unavailable and unconfirmed-write cases, the 30 s write
 * bound, control characters and blank values, expected_fingerprint, and that no secret or message
 * text reaches mcp.sqlite or the server log. Every php -S, the stub harness and the temp dir are
 * removed on shutdown; nothing reaches a real session, tmux or model.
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

/** Same value with every object's keys sorted, so === compares shapes without depending on key order. */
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

/** A row column's value, or '(no such column)' when the key is absent, so NULL and missing differ. */
function col(array $row, string $key): mixed
{
    return array_key_exists($key, $row) ? $row[$key] : '(no such column)';
}

// ---- fixtures -------------------------------------------------------------------------------

$passphrase = 'the-correct-passphrase';
$passHash = password_hash($passphrase, PASSWORD_BCRYPT, ['cost' => 4]);
$redirectUri = 'https://client.example/callback';

$root = sys_get_temp_dir() . '/sessioneer-test-mcp-write-http-' . getmypid();
if (!str_starts_with($root, sys_get_temp_dir() . '/')) {
    fwrite(STDERR, "REFUSING TO RUN: the test root is not under the temp dir.\n");
    exit(1);
}
$stateOn = $root . '/state-on';
$stateRate = $root . '/state-rate';
$stateDown = $root . '/state-down';
foreach ([$stateOn, $stateRate, $stateDown] as $dir) {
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
        'MCP_RATE_LIMIT' => '600',
        'MCP_WRITE_RATE_LIMIT' => '100',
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

/** @return list<array<string, mixed>> every request the stub host received, in order */
$hostRequests = static function () use ($hostLog): array {
    $out = [];
    foreach (@file($hostLog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $decoded = json_decode($line, true);
        $out[] = is_array($decoded) ? $decoded : ['_raw' => $line];
    }

    return $out;
};

/** @return list<array<string, mixed>> write_audit rows in insert order; [] when the table does not exist yet */
$audit = static function (string $stateDir): array {
    $path = $stateDir . '/mcp.sqlite';
    if (!file_exists($path)) {
        return [];
    }
    $pdo = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('PRAGMA busy_timeout=2000');
    $exists = $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'write_audit'")->fetchColumn();
    if ((int)$exists === 0) {
        return [];
    }

    return $pdo->query('SELECT * FROM write_audit ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
};

$verifier = 'verifier-ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-._~';

/**
 * One full registration + consent + token exchange. $grantWrite null omits the field.
 *
 * @param array<string, string> $extraQuery
 * @return array{token: string, refresh: string, client: string, form: array, submit: array, tok: array, tokBody: array}
 */
$bootstrap = static function (string $base, ?string $grantWrite, array $extraQuery = []) use ($redirectUri, $passphrase, $verifier): array {
    $empty = ['token' => '', 'refresh' => '', 'client' => '', 'form' => [], 'submit' => [], 'tok' => [], 'tokBody' => []];
    $reg = curl_request('POST', $base . '/oauth/register', ['-H', 'Content-Type: application/json', '--data-binary', (string)json_encode(['redirect_uris' => [$redirectUri], 'client_name' => 'Writer'])]);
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
    ] + $extraQuery);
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
        'refresh' => is_string($tokBody['refresh_token'] ?? null) ? $tokBody['refresh_token'] : '',
        'client' => $clientId,
        'form' => $form,
        'submit' => $submit,
        'tok' => $tok,
        'tokBody' => $tokBody,
    ];
};

/** @return array{status: int, body: array<string, mixed>, raw: string} */
$post = static function (string $base, string $token, string $body): array {
    $r = curl_request('POST', $base . '/mcp', ['-H', 'Authorization: Bearer ' . $token, '-H', 'Content-Type: application/json', '--data-binary', $body]);
    $decoded = json_decode($r['body'], true);

    return ['status' => $r['status'], 'body' => is_array($decoded) ? $decoded : [], 'raw' => $r['body']];
};

$rpcId = 0;
/** tools/call with the arguments given as a raw JSON fragment. */
$callRaw = static function (string $base, string $token, string $name, ?string $argsJson) use ($post, &$rpcId): array {
    $rpcId++;
    $params = '"name":' . json_encode($name) . ($argsJson === null ? '' : ',"arguments":' . $argsJson);

    return $post($base, $token, '{"jsonrpc":"2.0","id":' . $rpcId . ',"method":"tools/call","params":{' . $params . '}}');
};
/** @param array<string, mixed> $args */
$call = static function (string $base, string $token, string $name, array $args) use ($callRaw): array {
    return $callRaw($base, $token, $name, (string)json_encode($args === [] ? new stdClass() : $args, JSON_UNESCAPED_UNICODE));
};
$method = static function (string $base, string $token, string $m, string $paramsJson = '{}') use ($post, &$rpcId): array {
    $rpcId++;

    return $post($base, $token, '{"jsonrpc":"2.0","id":' . $rpcId . ',"method":' . json_encode($m) . ',"params":' . $paramsJson . '}');
};
$toolNames = static fn (array $r): array => array_column($r['body']['result']['tools'] ?? [], 'name');

$readTools = ['list_sessions', 'get_session', 'digest', 'quota_resets', 'list_ai_docs', 'get_ai_doc', 'get_cli_usage', 'get_usage', 'get_next', 'list_wakes', 'list_dropped', 'list_peers'];
$runTools = ['launch_session', 'resume_session', 'kill_session', 'schedule_wake', 'cancel_wake', 'schedule_reset', 'rotate_session', 'offer_rotation'];
// Carried by the malformed-reply, rate-limited and down calls, so every log and database can be scanned for them.
$runMarker = 'RUNMARK' . bin2hex(random_bytes(8));
$runSecret = 'sk-ant-api03-' . bin2hex(random_bytes(20));
$markedMessage = "hi {$runMarker} {$runSecret}";
$rateText = 'Write rate limit reached; try again later';
$instructions = 'Use the sessioneer tools to read tracked agent sessions, the sessioneer CLI reference and the AI workflow docs; when allowed, message, answer, start, resume, wake, rotate and stop sessions.';
$checkboxLabel = 'Also allow this client to send messages to your sessions, answer their prompts, and start, resume, wake, rotate and stop sessions. Answering can approve a permission prompt, which lets that session run the command it asked for.';

// ---- servers --------------------------------------------------------------------------------

$on = $startServer('on', static fn (string $base): array => $env($base, $stateOn));
$off = $startServer('off', static fn (string $base): array => $env($base, $stateOn, ['MCP_WRITE_ENABLED' => '0']));
$offOdd = $startServer('off-odd', static fn (string $base): array => $env($base, $stateOn, ['MCP_WRITE_ENABLED' => 'true']));

// ---- discovery ------------------------------------------------------------------------------

echo "Discovery\n";
foreach (['/.well-known/oauth-protected-resource', '/.well-known/oauth-authorization-server'] as $path) {
    $body = json_decode(curl_request('GET', $on['base'] . $path)['body'], true);
    assert_equal(['sessions:read', 'sessions:write'], is_array($body) ? ($body['scopes_supported'] ?? null) : null, "gate on: {$path} lists read and write");
    $body = json_decode(curl_request('GET', $off['base'] . $path)['body'], true);
    assert_equal(['sessions:read'], is_array($body) ? ($body['scopes_supported'] ?? null) : null, "deny 2: gate off: {$path} lists only read");
    $body = json_decode(curl_request('GET', $offOdd['base'] . $path)['body'], true);
    assert_equal(['sessions:read'], is_array($body) ? ($body['scopes_supported'] ?? null) : null, "gate 'true': {$path} lists only read");
}

// ---- consent page and granted scope ---------------------------------------------------------

echo "Consent page\n";
$w = $bootstrap($on['base'], '1', ['scope' => 'sessions:read sessions:write bogus']);
$writeToken = $w['token'];
$writeClient8 = substr($w['client'], 0, 8);
$formOn = (string)($w['form']['body'] ?? '');
assert_equal(200, $w['form']['status'] ?? null, 'gate on: the consent page renders with a scope query parameter carrying an unknown value');
$inputOk = preg_match('/<input\b[^>]*\bname=["\']grant_write["\'][^>]*>/i', $formOn, $input) === 1;
assert_true($inputOk, 'gate on: the consent page has a grant_write input');
$tag = $input[0] ?? '';
assert_true(preg_match('/\btype=["\']checkbox["\']/i', $tag) === 1, 'the grant_write input is a checkbox');
assert_true(preg_match('/\bvalue=["\']1["\']/', $tag) === 1, 'the grant_write checkbox posts value 1');
assert_true($inputOk && preg_match('/\bchecked\b/i', $tag) === 0, 'the grant_write checkbox is unchecked by default');
assert_contains($checkboxLabel, (string)preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($formOn), ENT_QUOTES | ENT_HTML5)), 'the checkbox carries the exact label');
assert_equal(1, preg_match_all('/<input\b[^>]*\btype=["\']checkbox["\']/i', $formOn), 'exactly one checkbox on the consent page');

assert_equal(200, $w['tok']['status'] ?? null, 'gate on + grant_write=1: token exchange 200');
assert_equal('sessions:read sessions:write', $w['tokBody']['scope'] ?? null, 'gate on + grant_write=1: token scope is read then write');
assert_true($writeToken !== '', 'precondition: a write token was issued');

$r = $bootstrap($on['base'], null);
$readToken = $r['token'];
assert_true($readToken !== '', 'precondition: a read token was issued');
$readClient = $r['client'];
assert_equal('sessions:read', $r['tokBody']['scope'] ?? null, 'deny 3: gate on, checkbox unchecked (field absent): scope sessions:read');
$r0 = $bootstrap($on['base'], '0');
assert_equal('sessions:read', $r0['tokBody']['scope'] ?? null, 'gate on, grant_write=0: scope sessions:read');

$o = $bootstrap($off['base'], '1');
$formOff = (string)($o['form']['body'] ?? '');
assert_equal(200, $o['form']['status'] ?? null, 'gate off: the consent page renders');
assert_true(!str_contains($formOff, 'grant_write'), 'deny 2: gate off: the consent page has no grant_write field');
assert_true(!str_contains((string)preg_replace('/\s+/', ' ', strip_tags($formOff)), 'Also allow this client'), 'deny 2: gate off: the consent page has no write label');
assert_equal(0, preg_match_all('/<input\b[^>]*\btype=["\']checkbox["\']/i', $formOff), 'gate off: no checkbox at all');
assert_equal('sessions:read', $o['tokBody']['scope'] ?? null, 'deny 2: gate off, approving with grant_write=1 grants only sessions:read');

$oo = $bootstrap($offOdd['base'], '1');
assert_true(!str_contains((string)($oo['form']['body'] ?? ''), 'grant_write'), "gate 'true': no checkbox");
assert_equal('sessions:read', $oo['tokBody']['scope'] ?? null, "gate 'true': grant_write=1 grants only sessions:read");

echo "Refresh over HTTP\n";
$rf = curl_request('POST', $on['base'] . '/oauth/token', ['--data-urlencode', 'grant_type=refresh_token', '--data-urlencode', 'refresh_token=' . $r0['refresh'], '--data-urlencode', 'client_id=' . $r0['client'], '--data-urlencode', 'scope=sessions:read sessions:write']);
assert_equal('sessions:read', json_decode($rf['body'], true)['scope'] ?? null, 'deny 4: refreshing a read token (asking for write) stays sessions:read');
$refreshedReadToken = (string)(json_decode($rf['body'], true)['access_token'] ?? '');
assert_equal($readTools, $toolNames($method($on['base'], $refreshedReadToken, 'tools/list')), 'deny 4: the refreshed read token still lists no write tools');

// ---- initialize -----------------------------------------------------------------------------

echo "Initialize\n";
assert_equal($instructions, $method($on['base'], $writeToken, 'initialize', '{"protocolVersion":"2025-06-18"}')['body']['result']['instructions'] ?? null, 'gate on, write token: instructions');
assert_equal($instructions, $method($on['base'], $readToken, 'initialize', '{"protocolVersion":"2025-06-18"}')['body']['result']['instructions'] ?? null, 'gate on, read token: instructions');
$instructionsToday = 'Use the sessioneer tools to read tracked agent sessions, the sessioneer CLI reference and the AI workflow docs.';
foreach (['off' => $off, "'true'" => $offOdd] as $label => $srv) {
    foreach (['write' => $writeToken, 'read' => $readToken] as $kind => $tokenValue) {
        assert_equal($instructionsToday, $method($srv['base'], $tokenValue, 'initialize', '{"protocolVersion":"2025-06-18"}')['body']['result']['instructions'] ?? null, "gate {$label}, {$kind} token: the amendment-4 gate-off instructions");
    }
}

// ---- tools/list -----------------------------------------------------------------------------

echo "tools/list\n";
$listRead = $method($on['base'], $readToken, 'tools/list');
assert_equal($readTools, $toolNames($listRead), 'deny 1: read token, gate on: only the twelve read tools');
$listWrite = $method($on['base'], $writeToken, 'tools/list');
$writeNames = $toolNames($listWrite);
assert_equal($readTools, array_slice($writeNames, 0, 12), 'success 3: write token, gate on: the twelve read tools come first');
$writeTail = array_slice($writeNames, 12);
sort($writeTail);
$writeExpected = array_merge(['send_message', 'answer_prompt'], $runTools);
sort($writeExpected);
assert_equal($writeExpected, $writeTail, 'success 3: write token, gate on: then exactly send_message, answer_prompt and the eight run tools (22 in all)');
assert_equal(
    canonical(array_slice($listRead['body']['result']['tools'] ?? [], 0, 12)),
    canonical(array_slice($listWrite['body']['result']['tools'] ?? [], 0, 12)),
    'the read tool definitions are identical for both tokens'
);

$defs = [];
foreach ($listWrite['body']['result']['tools'] ?? [] as $d) {
    $defs[$d['name'] ?? ''] = $d;
}
$annotations = ['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => false, 'openWorldHint' => false];
$descriptions = [
    'send_message' => ['Send message', 'Send a message to a tracked session. It arrives as a peer message from the MCP connector, never as the user\'s own input, so the session will not treat it as approval.'],
    'answer_prompt' => ['Answer prompt', 'Answer a session\'s blocked prompt (a permission request or a question). Read the prompt with get_session first; give the option number with its exact label, or the answers to a multi-question prompt.'],
];
foreach ($descriptions as $name => [$title, $description]) {
    $d = $defs[$name] ?? [];
    assert_equal($title, $d['title'] ?? null, "{$name} title");
    assert_equal($description, $d['description'] ?? null, "{$name} description");
    assert_equal(canonical($annotations), canonical($d['annotations'] ?? null), "{$name} destructive annotations");
    assert_equal('object', $d['inputSchema']['type'] ?? null, "{$name} schema type object");
    assert_equal(false, $d['inputSchema']['additionalProperties'] ?? null, "{$name} schema additionalProperties false");
}
$sm = $defs['send_message']['inputSchema'] ?? [];
$smProps = array_keys($sm['properties'] ?? []);
sort($smProps);
assert_equal(['message', 'target'], $smProps, 'send_message properties are target and message');
$smReq = $sm['required'] ?? [];
sort($smReq);
assert_equal(['message', 'target'], $smReq, 'send_message requires target and message');
assert_equal(canonical(['type' => 'string', 'minLength' => 1, 'maxLength' => 200, 'pattern' => '^[A-Za-z0-9._:-]+$']), canonical(array_intersect_key($sm['properties']['target'] ?? [], array_flip(['type', 'minLength', 'maxLength', 'pattern']))), 'send_message target: string 1-200 with the session pattern');
assert_equal(canonical(['type' => 'string', 'minLength' => 1, 'maxLength' => 4000]), canonical(array_intersect_key($sm['properties']['message'] ?? [], array_flip(['type', 'minLength', 'maxLength']))), 'send_message message: string 1-4000');

$ap = $defs['answer_prompt']['inputSchema'] ?? [];
$apProps = array_keys($ap['properties'] ?? []);
sort($apProps);
assert_equal(['answers', 'expected_fingerprint', 'expected_label', 'expected_request_id', 'option', 'target', 'text'], $apProps, 'answer_prompt properties');
assert_true(in_array('target', $ap['required'] ?? [], true), 'answer_prompt requires target');
assert_equal(canonical(['type' => 'string', 'minLength' => 1, 'maxLength' => 200, 'pattern' => '^[A-Za-z0-9._:-]+$']), canonical(array_intersect_key($ap['properties']['target'] ?? [], array_flip(['type', 'minLength', 'maxLength', 'pattern']))), 'answer_prompt target: string 1-200 with the session pattern');
assert_equal(canonical(['type' => 'integer', 'minimum' => 1, 'maximum' => 20]), canonical(array_intersect_key($ap['properties']['option'] ?? [], array_flip(['type', 'minimum', 'maximum']))), 'answer_prompt option: integer 1-20');
assert_equal(canonical(['type' => 'string', 'minLength' => 1, 'maxLength' => 200]), canonical(array_intersect_key($ap['properties']['expected_label'] ?? [], array_flip(['type', 'minLength', 'maxLength']))), 'answer_prompt expected_label: string 1-200');
assert_equal(canonical(['type' => 'string', 'minLength' => 1, 'maxLength' => 2000]), canonical(array_intersect_key($ap['properties']['text'] ?? [], array_flip(['type', 'minLength', 'maxLength']))), 'answer_prompt text: string 1-2000');
assert_equal(canonical(['type' => 'array', 'minItems' => 1, 'maxItems' => 10]), canonical(array_intersect_key($ap['properties']['answers'] ?? [], array_flip(['type', 'minItems', 'maxItems']))), 'answer_prompt answers: array of 1-10');
assert_equal(canonical(['type' => 'string', 'minLength' => 1, 'maxLength' => 200, 'pattern' => '^[A-Za-z0-9._:-]+$']), canonical(array_intersect_key($ap['properties']['expected_request_id'] ?? [], array_flip(['type', 'minLength', 'maxLength', 'pattern']))), 'answer_prompt expected_request_id: string 1-200 with the id pattern');
assert_equal(canonical(['type' => 'string', 'pattern' => '^[0-9a-f]{64}$']), canonical(array_intersect_key($ap['properties']['expected_fingerprint'] ?? [], array_flip(['type', 'pattern']))), 'answer_prompt expected_fingerprint: string matching 64 lowercase hex');
assert_true(!in_array('expected_fingerprint', $ap['required'] ?? [], true), 'answer_prompt expected_fingerprint is optional in the schema');

// ---- deny 1: read-only token, gate on --------------------------------------------------------

echo "Deny 1: read-only token\n";
$hostBefore = count($hostRequests());
foreach (['send_message' => ['target' => 'cc-a', 'message' => 'hi'], 'answer_prompt' => ['target' => 'cc-a', 'option' => 1, 'expected_label' => 'Yes']] as $name => $args) {
    $res = $call($on['base'], $readToken, $name, $args);
    assert_equal(-32602, $res['body']['error']['code'] ?? null, "read token: {$name} is -32602");
    assert_equal('Unknown tool', $res['body']['error']['message'] ?? null, "read token: {$name} says Unknown tool");
}
assert_equal($hostBefore, count($hostRequests()), 'read token: the host is never called');
assert_equal([], $audit($stateOn), 'read token: no audit row');

// ---- deny 2: gate off, write token -----------------------------------------------------------

echo "Deny 2: gate off with a write token\n";
foreach (['off' => $off, "'true'" => $offOdd] as $label => $srv) {
    $listOffW = $method($srv['base'], $writeToken, 'tools/list');
    $listOffR = $method($srv['base'], $readToken, 'tools/list');
    assert_equal($readTools, $toolNames($listOffW), "gate {$label}: a write token lists only the twelve read tools");
    $sameId = static fn (string $raw): string => (string)preg_replace('/"id":\d+/', '"id":0', $raw);
    assert_equal($sameId($listOffR['raw']), $sameId($listOffW['raw']), "gate {$label}: tools/list is byte-for-byte the read token's (ids aside)");
    foreach (['send_message' => ['target' => 'cc-a', 'message' => 'hi'], 'answer_prompt' => ['target' => 'cc-a', 'option' => 1, 'expected_label' => 'Yes']] as $name => $args) {
        $res = $call($srv['base'], $writeToken, $name, $args);
        assert_equal(-32602, $res['body']['error']['code'] ?? null, "gate {$label}: {$name} with a write token is -32602");
        assert_equal('Unknown tool', $res['body']['error']['message'] ?? null, "gate {$label}: {$name} says Unknown tool");
    }
}
assert_equal($hostBefore, count($hostRequests()), 'gate off: the host is never called');
assert_equal([], $audit($stateOn), 'gate off: no audit row');

// ---- "Unknown tool" is decided before argument validation ------------------------------------

echo "Unknown tool precedes argument validation\n";
$unknownCases = [
    ['read token, invalid send args', $on, $readToken, 'send_message', '{"target":"cc-a","message":""}'],
    ['read token, invalid answer args', $on, $readToken, 'answer_prompt', '{"target":"cc-a","option":1}'],
    ['gate off, write token, invalid send args', $off, $writeToken, 'send_message', '{"target":"cc-a","message":""}'],
    ['gate off, write token, invalid answer args', $off, $writeToken, 'answer_prompt', '{"target":"has space"}'],
    ['write token, gate on, kill', $on, $writeToken, 'kill', '{"session":"cc-a"}'],
    ['write token, gate on, send_message with a trailing space', $on, $writeToken, 'send_message ', '{"target":"cc-a","message":"hi"}'],
    ['write token, gate on, get_sessions', $on, $writeToken, 'get_sessions', '{}'],
];
foreach ($unknownCases as [$label, $srv, $tokenValue, $name, $argsJson]) {
    $hostAt = count($hostRequests());
    $auditAt = count($audit($stateOn));
    $res = $callRaw($srv['base'], $tokenValue, $name, $argsJson);
    assert_equal(['code' => -32602, 'message' => 'Unknown tool'], $res['body']['error'] ?? null, "{$label}: exactly -32602 Unknown tool");
    assert_true(count($hostRequests()) === $hostAt && count($audit($stateOn)) === $auditAt, "{$label}: no host call, no audit row");
}

// ---- deny 6: schema violations ---------------------------------------------------------------

echo "Deny 6: schema violations\n";
$t200 = str_repeat('a', 200);
$invalid = [
    // send_message
    ['send_message', null, 'arguments missing'],
    ['send_message', '{}', 'empty arguments'],
    ['send_message', '[]', 'arguments as a list'],
    ['send_message', '"cc-a"', 'arguments as a string'],
    ['send_message', '{"message":"hi"}', 'missing target'],
    ['send_message', '{"target":"cc-a"}', 'missing message'],
    ['send_message', '{"target":"","message":"hi"}', 'empty target'],
    ['send_message', '{"target":"' . $t200 . 'a","message":"hi"}', 'target of 201 chars'],
    ['send_message', '{"target":"has space","message":"hi"}', 'target with a space'],
    ['send_message', '{"target":"a/b","message":"hi"}', 'target with a slash'],
    ['send_message', '{"target":"a\nb","message":"hi"}', 'target with a newline'],
    ['send_message', '{"target":"cc-é","message":"hi"}', 'target with a non-ASCII letter'],
    ['send_message', '{"target":5,"message":"hi"}', 'integer target'],
    ['send_message', '{"target":["cc-a"],"message":"hi"}', 'list target'],
    ['send_message', '{"target":"cc-a","message":""}', 'empty message'],
    ['send_message', '{"target":"cc-a","message":"   "}', 'message of spaces'],
    ['send_message', '{"target":"cc-a","message":" \n\t \r\n"}', 'message of mixed whitespace'],
    ['send_message', '{"target":"cc-a","message":"' . str_repeat('x', 4001) . '"}', 'message of 4001 chars'],
    ['send_message', '{"target":"cc-a","message":"' . str_repeat('é', 4001) . '"}', 'message of 4001 multibyte chars'],
    ['send_message', '{"target":"cc-a","message":42}', 'integer message'],
    ['send_message', '{"target":"cc-a","message":null}', 'null message'],
    ['send_message', '{"target":"cc-a","message":["hi"]}', 'list message'],
    ['send_message', '{"target":"cc-a","message":"hi","as_user":true}', 'unknown property as_user'],
    ['send_message', '{"target":"cc-a","message":"hi","from":"cc-b"}', 'unknown property from'],
    // answer_prompt
    ['answer_prompt', null, 'arguments missing'],
    ['answer_prompt', '{"option":1,"expected_label":"Yes"}', 'missing target'],
    ['answer_prompt', '{"target":"cc-a"}', 'neither option nor answers'],
    ['answer_prompt', '{"target":"cc-a","expected_label":"Yes"}', 'label without option'],
    ['answer_prompt', '{"target":"cc-a","option":1}', 'option without expected_label'],
    ['answer_prompt', '{"target":"cc-a","option":1,"expected_label":"Yes","answers":[1]}', 'option and answers together'],
    ['answer_prompt', '{"target":"cc-a","option":1,"answers":[1]}', 'option and answers, no label'],
    ['answer_prompt', '{"target":"cc-a","answers":[1],"expected_label":"Yes"}', 'expected_label with answers'],
    ['answer_prompt', '{"target":"cc-a","answers":[1],"text":"why"}', 'text with answers'],
    ['answer_prompt', '{"target":"cc-a","text":"why"}', 'text alone'],
    ['answer_prompt', '{"target":"cc-a","option":0,"expected_label":"Yes"}', 'option 0'],
    ['answer_prompt', '{"target":"cc-a","option":21,"expected_label":"Yes"}', 'option 21'],
    ['answer_prompt', '{"target":"cc-a","option":-1,"expected_label":"Yes"}', 'negative option'],
    ['answer_prompt', '{"target":"cc-a","option":"1","expected_label":"Yes"}', 'numeric-string option'],
    ['answer_prompt', '{"target":"cc-a","option":1.5,"expected_label":"Yes"}', 'fractional option'],
    ['answer_prompt', '{"target":"cc-a","option":true,"expected_label":"Yes"}', 'boolean option'],
    ['answer_prompt', '{"target":"cc-a","option":null,"expected_label":"Yes"}', 'null option'],
    ['answer_prompt', '{"target":"cc-a","option":1,"expected_label":""}', 'empty expected_label'],
    ['answer_prompt', '{"target":"cc-a","option":1,"expected_label":"' . $t200 . 'a"}', 'expected_label of 201 chars'],
    ['answer_prompt', '{"target":"cc-a","option":1,"expected_label":1}', 'integer expected_label'],
    ['answer_prompt', '{"target":"cc-a","option":1,"expected_label":"Yes","text":""}', 'empty text'],
    ['answer_prompt', '{"target":"cc-a","option":1,"expected_label":"Yes","text":"' . str_repeat('t', 2001) . '"}', 'text of 2001 chars'],
    ['answer_prompt', '{"target":"cc-a","option":1,"expected_label":"Yes","text":5}', 'integer text'],
    ['answer_prompt', '{"target":"cc-a","answers":[]}', 'empty answers'],
    ['answer_prompt', '{"target":"cc-a","answers":[1,2,3,4,5,6,7,8,9,10,11]}', 'eleven answers'],
    ['answer_prompt', '{"target":"cc-a","answers":{"a":1}}', 'answers as an object'],
    ['answer_prompt', '{"target":"cc-a","answers":"1"}', 'answers as a string'],
    ['answer_prompt', '{"target":"cc-a","answers":[0]}', 'answer integer 0'],
    ['answer_prompt', '{"target":"cc-a","answers":[-2]}', 'negative answer integer'],
    ['answer_prompt', '{"target":"cc-a","answers":[1.5]}', 'fractional answer'],
    ['answer_prompt', '{"target":"cc-a","answers":[true]}', 'boolean answer'],
    ['answer_prompt', '{"target":"cc-a","answers":[null]}', 'null answer'],
    ['answer_prompt', '{"target":"cc-a","answers":[""]}', 'empty label answer'],
    ['answer_prompt', '{"target":"cc-a","answers":["' . $t200 . 'a"]}', 'label answer of 201 chars'],
    ['answer_prompt', '{"target":"cc-a","answers":[{}]}', 'answer object without text'],
    ['answer_prompt', '{"target":"cc-a","answers":[{"text":""}]}', 'answer object with empty text'],
    ['answer_prompt', '{"target":"cc-a","answers":[{"text":"' . str_repeat('t', 2001) . '"}]}', 'answer object text of 2001 chars'],
    ['answer_prompt', '{"target":"cc-a","answers":[{"text":5}]}', 'answer object with integer text'],
    ['answer_prompt', '{"target":"cc-a","answers":[{"text":"x","other":1}]}', 'answer object with another key'],
    ['answer_prompt', '{"target":"cc-a","answers":[{"label":"x"}]}', 'answer object with only another key'],
    ['answer_prompt', '{"target":"cc-a","answers":[[]]}', 'empty multi-select'],
    ['answer_prompt', '{"target":"cc-a","answers":[[0]]}', 'multi-select with 0'],
    ['answer_prompt', '{"target":"cc-a","answers":[[""]]}', 'multi-select with an empty label'],
    ['answer_prompt', '{"target":"cc-a","answers":[["' . $t200 . 'a"]]}', 'multi-select label of 201 chars'],
    ['answer_prompt', '{"target":"cc-a","answers":[[1,2,3,4,5,6,7,8,9,10,11,12,13,14,15,16,17,18,19,20,21]]}', 'multi-select of 21 items'],
    ['answer_prompt', '{"target":"cc-a","answers":[[[1]]]}', 'nested multi-select'],
    ['answer_prompt', '{"target":"cc-a","answers":[[{"text":"x"}]]}', 'multi-select holding a text object'],
    ['answer_prompt', '{"target":"cc-a","answers":[[null]]}', 'multi-select with null'],
    ['answer_prompt', '{"target":"cc-a","option":1,"expected_label":"Yes","expected_request_id":""}', 'empty expected_request_id'],
    ['answer_prompt', '{"target":"cc-a","option":1,"expected_label":"Yes","expected_request_id":"' . $t200 . 'a"}', 'expected_request_id of 201 chars'],
    ['answer_prompt', '{"target":"cc-a","option":1,"expected_label":"Yes","expected_request_id":"bad id!"}', 'expected_request_id with bad characters'],
    ['answer_prompt', '{"target":"cc-a","option":1,"expected_label":"Yes","expected_request_id":"req-1\n"}', 'expected_request_id with a trailing newline'],
    ['send_message', '{"target":"cc-a\n","message":"hi"}', 'target with a trailing newline'],
    ['answer_prompt', '{"target":"cc-a\n","option":1,"expected_label":"Yes"}', 'target with a trailing newline'],
    ['answer_prompt', '{"target":"cc-a","option":1,"expected_label":"Yes","expected_request_id":7}', 'integer expected_request_id'],
    ['answer_prompt', '{"target":"has space","option":1,"expected_label":"Yes"}', 'target with a space'],
    ['answer_prompt', '{"target":"' . $t200 . 'a","option":1,"expected_label":"Yes"}', 'target of 201 chars'],
    ['answer_prompt', '{"target":"cc-a","option":1,"expected_label":"Yes","from":"cc-b"}', 'unknown property from'],
    ['answer_prompt', '{"target":"cc-a","option":1,"expected_label":"Yes","session":"cc-b"}', 'unknown property session'],
    // amendment 3, R1: C0 controls other than \n and \t, DEL and C1 controls
    ['send_message', '{"target":"cc-a","message":"hi\u0000there"}', 'R1: message with NUL'],
    ['send_message', '{"target":"cc-a","message":"hi\u0001"}', 'R1: message with SOH (0x01)'],
    ['send_message', '{"target":"cc-a","message":"hi\u001b[31mred"}', 'R1: message with ESC'],
    ['send_message', '{"target":"cc-a","message":"hi\rthere"}', 'R1: message with CR'],
    ['send_message', '{"target":"cc-a","message":"hi\u000bthere"}', 'R1: message with VT (0x0B)'],
    ['send_message', '{"target":"cc-a","message":"hi\u001f"}', 'R1: message with US (0x1F)'],
    ['send_message', '{"target":"cc-a","message":"hi\u007f"}', 'R1: message with DEL'],
    ['send_message', '{"target":"cc-a","message":"hi\u0080"}', 'R1: message with U+0080'],
    ['send_message', '{"target":"cc-a","message":"hi\u009b2J"}', 'R1: message with CSI (U+009B)'],
    ['send_message', '{"target":"cc-a","message":"hi\u009f"}', 'R1: message with U+009F'],
    ['answer_prompt', '{"target":"cc-a","option":1,"expected_label":"Yes\u001b"}', 'R1: expected_label with ESC'],
    ['answer_prompt', '{"target":"cc-a","option":1,"expected_label":"Yes\u0085"}', 'R1: expected_label with NEL (U+0085)'],
    ['answer_prompt', '{"target":"cc-a","option":3,"expected_label":"No","text":"why\u0007"}', 'R1: text with BEL'],
    ['answer_prompt', '{"target":"cc-a","option":3,"expected_label":"No","text":"why\u007f"}', 'R1: text with DEL'],
    ['answer_prompt', '{"target":"cc-a","answers":["B\u0000"]}', 'R1: answers label with NUL'],
    ['answer_prompt', '{"target":"cc-a","answers":[1,"B\u0090"]}', 'R1: answers label with a C1 control'],
    ['answer_prompt', '{"target":"cc-a","answers":[{"text":"own\u001b[2J"}]}', 'R1: answers free text with ESC'],
    ['answer_prompt', '{"target":"cc-a","answers":[["A","B\u0090"]]}', 'R1: multi-select label with a C1 control'],
    ['answer_prompt', '{"target":"cc-a","answers":[1,["A","x\ry"]]}', 'R1: multi-select label with CR'],
    // amendment 3, R3: blank values
    ['send_message', '{"target":"cc-a","message":"\t\n"}', 'R3: message of tab and newline'],
    ['answer_prompt', '{"target":"cc-a","option":1,"expected_label":"   "}', 'R3: expected_label of spaces'],
    ['answer_prompt', '{"target":"cc-a","option":1,"expected_label":" \n\t "}', 'R3: expected_label of mixed whitespace'],
    ['answer_prompt', '{"target":"cc-a","option":3,"expected_label":"No","text":"   "}', 'R3: text of spaces'],
    ['answer_prompt', '{"target":"cc-a","option":3,"expected_label":"No","text":"\n\t"}', 'R3: text of newline and tab'],
    // amendment 3, R2: expected_fingerprint
    ['answer_prompt', '{"target":"cc-a","option":1,"expected_label":"Yes","expected_fingerprint":"' . str_repeat('A', 64) . '"}', 'R2: uppercase hex expected_fingerprint'],
    ['answer_prompt', '{"target":"cc-a","option":1,"expected_label":"Yes","expected_fingerprint":"' . str_repeat('aB', 32) . '"}', 'R2: mixed-case hex expected_fingerprint'],
    ['answer_prompt', '{"target":"cc-a","option":1,"expected_label":"Yes","expected_fingerprint":"' . str_repeat('a', 63) . '"}', 'R2: expected_fingerprint of 63 chars'],
    ['answer_prompt', '{"target":"cc-a","option":1,"expected_label":"Yes","expected_fingerprint":"' . str_repeat('a', 65) . '"}', 'R2: expected_fingerprint of 65 chars'],
    ['answer_prompt', '{"target":"cc-a","option":1,"expected_label":"Yes","expected_fingerprint":"' . str_repeat('g', 64) . '"}', 'R2: non-hex expected_fingerprint'],
    ['answer_prompt', '{"target":"cc-a","option":1,"expected_label":"Yes","expected_fingerprint":"' . str_repeat('a', 64) . '\n"}', 'R2: expected_fingerprint with a trailing newline'],
    ['answer_prompt', '{"target":"cc-a","option":1,"expected_label":"Yes","expected_fingerprint":""}', 'R2: empty expected_fingerprint'],
    ['answer_prompt', '{"target":"cc-a","option":1,"expected_label":"Yes","expected_fingerprint":12345}', 'R2: integer expected_fingerprint'],
    ['answer_prompt', '{"target":"cc-a","option":1,"expected_label":"Yes","expected_fingerprint":null}', 'R2: null expected_fingerprint'],
    ['answer_prompt', '{"target":"cc-a","answers":[1],"expected_fingerprint":["' . str_repeat('a', 64) . '"]}', 'R2: list expected_fingerprint with answers'],
];
$hostBefore = count($hostRequests());
$auditBefore = count($audit($stateOn));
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

// ---- schema boundaries that are valid --------------------------------------------------------

echo "Valid boundaries reach the host verbatim\n";
$valid = [
    ['send_message', ['target' => 'a', 'message' => 'x'], 'one-char target and message'],
    ['send_message', ['target' => $t200, 'message' => 'hello'], 'target of 200 chars'],
    ['send_message', ['target' => 'cc-A.b_c:9-z', 'message' => 'hello'], 'target using every allowed punctuation'],
    ['send_message', ['target' => 'cc-a', 'message' => str_repeat('x', 4000)], 'message of 4000 chars'],
    ['send_message', ['target' => 'cc-a', 'message' => str_repeat('é', 4000)], 'message of 4000 multibyte chars (8000 bytes)'],
    ['send_message', ['target' => 'cc-a', 'message' => "  padded\n"], 'message with surrounding whitespace'],
    ['answer_prompt', ['target' => 'cc-a', 'option' => 1, 'expected_label' => 'Yes'], 'option 1 with a label'],
    ['answer_prompt', ['target' => 'cc-a', 'option' => 20, 'expected_label' => $t200], 'option 20 with a 200-char label'],
    ['answer_prompt', ['target' => 'cc-a', 'option' => 3, 'expected_label' => 'No', 'text' => str_repeat('t', 2000)], 'option with 2000-char text'],
    ['answer_prompt', ['target' => 'cc-a', 'option' => 1, 'expected_label' => 'Yes', 'expected_request_id' => 'req_01.ab:cd-9'], 'option with an expected_request_id'],
    ['answer_prompt', ['target' => 'cc-a', 'answers' => [1]], 'one integer answer'],
    ['answer_prompt', ['target' => 'cc-a', 'answers' => ['Yes']], 'one label answer'],
    ['answer_prompt', ['target' => 'cc-a', 'answers' => [['text' => str_repeat('t', 2000)]]], 'one free-text answer of 2000 chars'],
    ['answer_prompt', ['target' => 'cc-a', 'answers' => [[1, 2]]], 'one multi-select of integers'],
    ['answer_prompt', ['target' => 'cc-a', 'answers' => [['A', 'B']]], 'one multi-select of labels'],
    ['answer_prompt', ['target' => 'cc-a', 'answers' => [range(1, 20)]], 'a multi-select of 20 items'],
    ['answer_prompt', ['target' => 'cc-a', 'answers' => [1, 'B', ['text' => 'c'], [1, 2], ['x'], 2, 3, 4, 5, $t200]], 'ten mixed answers'],
    ['answer_prompt', ['target' => 'cc-a', 'answers' => [2], 'expected_request_id' => 'req-1'], 'answers with an expected_request_id'],
    // amendment 3: \n and \t stay allowed, U+00A0 is past the C1 range
    ['send_message', ['target' => 'cc-a', 'message' => "line one\nline two\tindented"], 'R1: message with newline and tab'],
    ['send_message', ['target' => 'cc-a', 'message' => "nbsp\u{00A0}here"], 'R1: message with U+00A0 (just past the C1 range)'],
    ['answer_prompt', ['target' => 'cc-a', 'option' => 3, 'expected_label' => 'No', 'text' => "first\n\tsecond"], 'R1: text with newline and tab'],
    ['answer_prompt', ['target' => 'cc-a', 'option' => 1, 'expected_label' => "Yes\tplease"], 'R1: expected_label with a tab'],
    ['answer_prompt', ['target' => 'cc-a', 'answers' => [['text' => "a\nb"], ["x\ty"]]], 'R1: answers strings with newline and tab'],
    ['answer_prompt', ['target' => 'cc-a', 'option' => 1, 'expected_label' => 'Yes', 'expected_fingerprint' => str_repeat('0123456789abcdef', 4)], 'R2: option with an expected_fingerprint'],
    ['answer_prompt', ['target' => 'cc-a', 'answers' => [2], 'expected_fingerprint' => str_repeat('f', 64)], 'R2: answers with an expected_fingerprint'],
    ['answer_prompt', ['target' => 'cc-a', 'option' => 1, 'expected_label' => 'Yes', 'expected_request_id' => 'req-1', 'expected_fingerprint' => str_repeat('a', 64)], 'R2: both expected ids'],
];
foreach ($valid as [$name, $args, $label]) {
    $hostAt = count($hostRequests());
    $res = $call($on['base'], $writeToken, $name, $args);
    $sent = array_slice($hostRequests(), $hostAt);
    assert_true(!isset($res['body']['error']), "{$name}, {$label}: accepted (no JSON-RPC error)" . (isset($res['body']['error']) ? ' - got ' . json_encode($res['body']['error']) : ''));
    assert_equal(
        [canonical(['action' => 'mcp_write', 'tool' => $name, 'args' => $args, 'client' => $writeClient8])],
        canonical($sent),
        "{$name}, {$label}: the host receives exactly one mcp_write with the args and the 8-char client"
    );
    assert_equal(false, $res['body']['result']['isError'] ?? null, "{$name}, {$label}: isError false");
}

// ---- success cases and the result envelope --------------------------------------------------

echo "Success: send_message\n";
$before = time();
$msg = 'Héllo from the phone ✓';
$res = $call($on['base'], $writeToken, 'send_message', ['target' => 'claude-headless-20260101-1200', 'message' => $msg]);
$after = time();
$stub = ['ok' => true, 'name' => 'claude-headless-20260101-1200', 'action' => 'sent', 'message' => 'Sent'];
assert_equal(200, $res['status'], 'tools/call 200');
assert_equal(false, $res['body']['result']['isError'] ?? null, 'success 1: isError false');
assert_equal($stub, $res['body']['result']['structuredContent'] ?? null, 'success 1: structuredContent is the host reply');
assert_equal('text', $res['body']['result']['content'][0]['type'] ?? null, 'success 1: one text block');
assert_equal($stub, json_decode((string)($res['body']['result']['content'][0]['text'] ?? ''), true), 'success 1: the text block is the JSON of the host reply');
$rows = $audit($stateOn);
$row = end($rows) ?: [];
$cols = array_keys($row);
sort($cols);
$expectedCols = ['answers', 'at', 'client', 'detail', 'id', 'label', 'option', 'outcome', 'params', 'target', 'text_chars', 'tool'];
assert_equal($expectedCols, $cols, 'write_audit has exactly the contract columns');
assert_true((int)($row['at'] ?? 0) >= $before && (int)($row['at'] ?? 0) <= $after, 'audit at is the unix time of the call');
assert_equal($writeClient8, $row['client'] ?? null, 'audit client is the first 8 chars of the client id');
assert_equal('send_message', $row['tool'] ?? null, 'audit tool');
assert_equal('claude-headless-20260101-1200', $row['target'] ?? null, 'audit target');
assert_equal(mb_strlen($msg), (int)($row['text_chars'] ?? -1), 'audit text_chars is the message character count, not bytes');
assert_true(($row['text_chars'] ?? null) !== null && (int)$row['text_chars'] !== strlen($msg), 'text_chars counts characters (the message has multibyte ones)');
assert_equal(null, col($row, 'option'), 'audit option null for a send');
assert_equal(null, col($row, 'label'), 'audit label null for a send');
assert_equal(null, col($row, 'answers'), 'audit answers null for a send');
assert_equal(null, col($row, 'params'), 'amendment 4: audit params NULL for a send');
assert_equal('ok', $row['outcome'] ?? null, 'success 1: audit outcome ok');
assert_equal('Sent', $row['detail'] ?? null, 'success 1: audit detail is the host message');
assert_true(!in_array($msg, array_map('strval', $row), true), 'the message text is not stored');

echo "Success: answer_prompt\n";
$res = $call($on['base'], $writeToken, 'answer_prompt', ['target' => 'claude-headless-20260101-1300', 'option' => 2, 'expected_label' => 'Yes, and allow edits']);
assert_equal(false, $res['body']['result']['isError'] ?? null, 'success 2: isError false');
assert_equal('Answered', $res['body']['result']['structuredContent']['message'] ?? null, 'success 2: message Answered');
$rows = $audit($stateOn);
$row = end($rows) ?: [];
assert_equal('answer_prompt', $row['tool'] ?? null, 'audit tool answer_prompt');
assert_equal(2, (int)($row['option'] ?? 0), 'success 2: audit option');
assert_equal('Yes, and allow edits', $row['label'] ?? null, 'success 2: audit label is expected_label');
assert_equal('ok', $row['outcome'] ?? null, 'success 2: audit outcome ok');
assert_equal('Answered', $row['detail'] ?? null, 'success 2: audit detail is the host message');
assert_equal(null, col($row, 'text_chars'), 'audit text_chars NULL when no text is sent');
assert_equal(null, col($row, 'answers'), 'audit answers NULL for an option call');
assert_equal(null, col($row, 'params'), 'amendment 4: audit params NULL for an answer');

$res = $call($on['base'], $writeToken, 'answer_prompt', ['target' => 'cc-q', 'option' => 3, 'expected_label' => 'No', 'text' => 'not that file ✗']);
$rows = $audit($stateOn);
$row = end($rows) ?: [];
assert_equal(mb_strlen('not that file ✗'), (int)($row['text_chars'] ?? -1), 'audit text_chars counts the free text sent with an option');

$res = $call($on['base'], $writeToken, 'answer_prompt', ['target' => 'cc-q', 'answers' => [1, 'B', ['text' => 'own words']]]);
$rows = $audit($stateOn);
$row = end($rows) ?: [];
assert_equal(3, (int)($row['answers'] ?? 0), 'audit answers is the count of answers entries');
assert_equal(null, col($row, 'option'), 'audit option null for an answers call');
assert_equal(null, col($row, 'label'), 'audit label null for an answers call');
assert_equal(null, col($row, 'text_chars'), 'audit text_chars NULL for an answers call (no message or text field)');

$res = $call($on['base'], $writeToken, 'send_message', ['target' => 'quiet-session', 'message' => 'hi']);
assert_equal(false, $res['body']['result']['isError'] ?? null, 'an ok host reply without a message is a success');
$rows = $audit($stateOn);
$row = end($rows) ?: [];
assert_equal('ok', $row['outcome'] ?? null, 'audit outcome ok without a host message');
assert_equal(null, col($row, 'detail'), 'audit detail NULL when the host reply has no message');

// ---- deny 7-10: host refusals ----------------------------------------------------------------

echo "Deny 7-10: host refusals\n";
foreach ([
    ['send_message', ['target' => 'unknown-session', 'message' => 'hi'], "No tracked session found for 'unknown-session'", 'deny 7: unknown session (send)'],
    ['answer_prompt', ['target' => 'unknown-session', 'option' => 1, 'expected_label' => 'Yes'], "No tracked session found for 'unknown-session'", 'deny 7: unknown session (answer)'],
    ['answer_prompt', ['target' => 'stale-session', 'option' => 1, 'expected_label' => 'Yes', 'expected_request_id' => 'req-old'], 'The prompt is not the one you read; read it again with get_session.', 'deny 8: stale expected_request_id'],
    ['answer_prompt', ['target' => 'label-session', 'option' => 1, 'expected_label' => 'No'], "Option 1 is 'Yes', not 'No'; read the prompt again.", 'deny 9: label mismatch'],
    ['answer_prompt', ['target' => 'offmenu-session', 'option' => 9, 'expected_label' => 'Yes'], 'Option 9 is not offered; read the prompt again.', 'deny 9: option not offered'],
    ['answer_prompt', ['target' => 'idle-session', 'option' => 1, 'expected_label' => 'Yes'], 'Session idle-session has no prompt waiting', 'deny 10: no waiting prompt'],
] as [$name, $args, $message, $label]) {
    $res = $call($on['base'], $writeToken, $name, $args);
    $reply = ['ok' => false, 'message' => $message];
    assert_equal(true, $res['body']['result']['isError'] ?? null, "{$label}: isError true");
    assert_equal($reply, $res['body']['result']['structuredContent'] ?? null, "{$label}: structuredContent is the host reply");
    assert_equal($reply, json_decode((string)($res['body']['result']['content'][0]['text'] ?? ''), true), "{$label}: the text block is the host reply");
    $rows = $audit($stateOn);
    $row = end($rows) ?: [];
    assert_equal('refused', $row['outcome'] ?? null, "{$label}: audit outcome refused");
    assert_equal($message, $row['detail'] ?? null, "{$label}: audit detail is the host message");
    assert_equal($args['target'], $row['target'] ?? null, "{$label}: audit target");
}
$res = $call($on['base'], $writeToken, 'send_message', ['target' => 'long-refusal', 'message' => 'hi']);
$rows = $audit($stateOn);
$row = end($rows) ?: [];
assert_equal('refused', $row['outcome'] ?? null, 'a long refusal is audited as refused');
assert_equal(mb_substr('L' . str_repeat('x', 499), 0, 200), $row['detail'] ?? null, 'audit detail is the first 200 characters of the host message');
assert_equal(200, is_string($row['detail'] ?? null) ? mb_strlen($row['detail']) : null, 'audit detail is exactly 200 characters long');

echo "Malformed host replies are the unconfirmed-write envelope\n";
$unconfirmed = 'The host did not confirm the write; it may have happened. Check get_session before retrying.';
$unavailable = 'Sessioneer host agent is unavailable';
foreach (['garbled', 'bare-false'] as $target) {
    $res = $call($on['base'], $writeToken, 'send_message', ['target' => $target, 'message' => $markedMessage]);
    assert_equal(true, $res['body']['result']['isError'] ?? null, "{$target}: isError true");
    assert_equal($unconfirmed, $res['body']['result']['content'][0]['text'] ?? null, "R5: {$target}: the unconfirmed-write text");
    assert_equal(['ok' => false, 'message' => $unconfirmed], $res['body']['result']['structuredContent'] ?? null, "R5: {$target}: structuredContent {ok:false, message}");
    $rows = $audit($stateOn);
    $row = end($rows) ?: [];
    assert_equal([$target, 'unavailable'], [$row['target'] ?? null, $row['outcome'] ?? null], "{$target}: audit outcome unavailable");
    assert_equal(null, col($row, 'detail'), "{$target}: audit detail NULL");
}

// ---- redaction case -------------------------------------------------------------------------

echo "Redaction: no message text, secret or free text in storage or logs\n";
$marker = 'MARKER' . bin2hex(random_bytes(8));
$secret = 'sk-ant-api03-' . bin2hex(random_bytes(20));
$secretMsg = "Deploy with {$secret} and note {$marker} ünïcode";
$res = $call($on['base'], $writeToken, 'send_message', ['target' => 'cc-redact', 'message' => $secretMsg]);
assert_equal(false, $res['body']['result']['isError'] ?? null, 'the secret-bearing send is delivered');
$rows = $audit($stateOn);
$row = end($rows) ?: [];
assert_equal(mb_strlen($secretMsg), (int)($row['text_chars'] ?? -1), 'audit text_chars equals the message character count');
$textMarker = 'TEXTMARK' . bin2hex(random_bytes(6));
$answerMarker = 'ANSMARK' . bin2hex(random_bytes(6));
$call($on['base'], $writeToken, 'answer_prompt', ['target' => 'cc-redact', 'option' => 3, 'expected_label' => 'No', 'text' => "because {$textMarker}"]);
$call($on['base'], $writeToken, 'answer_prompt', ['target' => 'cc-redact', 'answers' => [['text' => "own {$answerMarker}"]]]);

// ---- 90-day pruning -------------------------------------------------------------------------

echo "Audit rows older than 90 days are pruned on insert\n";
$auditTable = static function (string $stateDir): bool {
    if (!file_exists($stateDir . '/mcp.sqlite')) {
        return false;
    }
    $pdo = new PDO('sqlite:' . $stateDir . '/mcp.sqlite');

    return (int)$pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'write_audit'")->fetchColumn() === 1;
};
assert_true($auditTable($stateOn), 'precondition: the write_audit table exists in mcp.sqlite');
if ($auditTable($stateOn)) {
    $pdo = new PDO('sqlite:' . $stateOn . '/mcp.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('PRAGMA busy_timeout=2000');
    $ins = $pdo->prepare('INSERT INTO write_audit (at, client, tool, target, outcome) VALUES (?, ?, ?, ?, ?)');
    $ins->execute([time() - 91 * 86400, 'oldclien', 'send_message', 'prune-old-target', 'ok']);
    $ins->execute([time() - 89 * 86400, 'oldclien', 'send_message', 'prune-keep-target', 'ok']);
    $pdo = null;
    $call($on['base'], $writeToken, 'send_message', ['target' => 'cc-prune', 'message' => 'tick']);
    $targets = array_column($audit($stateOn), 'target');
    assert_true(!in_array('prune-old-target', $targets, true), 'a row 91 days old is deleted by the next insert');
    assert_true(in_array('prune-keep-target', $targets, true), 'a row 89 days old is kept');
    assert_true(in_array('cc-prune', $targets, true), 'the new row is written');
}

// ---- audit failure does not block the result ------------------------------------------------

echo "R8: the pending audit row is written before the host call\n";
// The stub answers 'audit-peek' with the outcome of the newest write_audit row it can see in state-on.
$res = $call($on['base'], $writeToken, 'send_message', ['target' => 'audit-peek', 'message' => 'peek']);
assert_equal(false, $res['body']['result']['isError'] ?? null, 'the audit-peek write succeeds');
assert_equal('seen:pending', $res['body']['result']['structuredContent']['message'] ?? null, 'R8: while the host runs, the newest audit row is committed with outcome pending');
$rows = $audit($stateOn);
$row = end($rows) ?: [];
assert_equal(['audit-peek', 'ok', 'seen:pending'], [$row['target'] ?? null, $row['outcome'] ?? null, $row['detail'] ?? null], 'R8: afterwards that row holds the final outcome and detail');
assert_equal(1, count(array_filter($rows, static fn (array $r): bool => ($r['target'] ?? null) === 'audit-peek')), 'R8: the pending row is updated in place, not duplicated');
assert_equal([], array_values(array_filter($rows, static fn (array $r): bool => ($r['outcome'] ?? null) === 'pending')), 'R8: after normal calls no audit row is left pending');

echo "R8: an audit insert failure refuses the write\n";
if ($auditTable($stateOn)) {
    $pdo = new PDO('sqlite:' . $stateOn . '/mcp.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('PRAGMA busy_timeout=2000');
    $pdo->exec("CREATE TRIGGER test_audit_fail BEFORE INSERT ON write_audit BEGIN SELECT RAISE(ABORT, 'audit-trigger-detail-xyz'); END");
    $hostAt = count($hostRequests());
    foreach (['send_message' => ['target' => 'cc-auditfail', 'message' => 'never delivered'], 'answer_prompt' => ['target' => 'cc-auditfail', 'option' => 1, 'expected_label' => 'Yes']] as $name => $args) {
        $res = $call($on['base'], $writeToken, $name, $args);
        assert_equal(200, $res['status'], "R8: {$name}: the request still answers 200 (not debug mode)");
        assert_true(!isset($res['body']['error']), "R8: {$name}: a tool result, not a JSON-RPC error");
        assert_equal(true, $res['body']['result']['isError'] ?? null, "R8: {$name}: isError true when the audit row cannot be written");
        assert_equal('Write audit unavailable; nothing was sent', $res['body']['result']['content'][0]['text'] ?? null, "R8: {$name}: the audit-unavailable text");
    }
    assert_equal($hostAt, count($hostRequests()), 'R8: the host is never called when the audit insert fails');
    $pdo->exec('DROP TRIGGER test_audit_fail');
    $pdo = null;
}

echo "R8: an audit update failure does not block the tool result\n";
if ($auditTable($stateOn)) {
    $pdo = new PDO('sqlite:' . $stateOn . '/mcp.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('PRAGMA busy_timeout=2000');
    $pdo->exec("CREATE TRIGGER test_audit_update_fail BEFORE UPDATE ON write_audit BEGIN SELECT RAISE(ABORT, 'audit-trigger-detail-xyz'); END");
    $logBefore = strlen((string)file_get_contents($on['log']));
    $hostAt = count($hostRequests());
    $res = $call($on['base'], $writeToken, 'send_message', ['target' => 'cc-auditfail', 'message' => 'still delivered']);
    assert_equal(200, $res['status'], 'the request still answers 200 (not debug mode)');
    assert_equal(false, $res['body']['result']['isError'] ?? null, 'R8: the tool result is still returned when the final update fails');
    assert_equal(['ok' => true, 'name' => 'cc-auditfail', 'action' => 'sent', 'message' => 'Sent'], $res['body']['result']['structuredContent'] ?? null, 'R8: and it is the host reply, unchanged');
    assert_equal(1, count(array_slice($hostRequests(), $hostAt)), 'the host was called once');
    $logAfter = substr((string)file_get_contents($on['log']), $logBefore);
    assert_true(preg_match('/Exception/', $logAfter) === 1, 'R8: the update failure is error_logged');
    assert_true(!str_contains($logAfter, 'audit-trigger-detail-xyz'), 'R8: the log carries the class name only, not the exception message');
    $rows = $audit($stateOn);
    $row = end($rows) ?: [];
    assert_equal(['cc-auditfail', 'pending'], [$row['target'] ?? null, $row['outcome'] ?? null], 'R8: the row whose update failed stays pending');
    $pdo->exec('DROP TRIGGER test_audit_update_fail');
    $pdo = null;
}

// ---- storage and log never hold the secret or any free text ---------------------------------

$raw = '';
foreach (['', '-wal', '-shm'] as $suffix) {
    $raw .= (string)@file_get_contents($stateOn . '/mcp.sqlite' . $suffix);
}
$dump = json_encode($audit($stateOn));
$logs = (string)file_get_contents($on['log']) . (string)file_get_contents($off['log']) . (string)file_get_contents($offOdd['log']);
foreach (['marker' => $marker, 'secret' => $secret, 'option text' => $textMarker, 'answers free text' => $answerMarker, 'long message' => str_repeat('x', 4000), 'message' => 'still delivered'] as $label => $needle) {
    assert_true(!str_contains($raw, $needle), "redaction: the {$label} never appears in mcp.sqlite (or its WAL)");
    assert_true(!str_contains((string)$dump, $needle), "redaction: the {$label} never appears in write_audit");
    assert_true(!str_contains($logs, $needle), "redaction: the {$label} never appears in the server log");
}
foreach (['write access token' => $writeToken, 'read access token' => $readToken, 'refresh token' => $w['refresh'], 'passphrase' => $passphrase] as $label => $needle) {
    assert_true($needle !== '' && !str_contains($dump, $needle) && !str_contains($logs, $needle), "the {$label} never appears in write_audit or the server log");
}
assert_equal(0600, fileperms($stateOn . '/mcp.sqlite') & 0777, 'mcp.sqlite is still 0600');
assert_equal(0700, fileperms($stateOn) & 0777, 'the state dir is still 0700');

// ---- deny 11: the write rate limit ----------------------------------------------------------

echo "Deny 11: write rate limit\n";
$rate = $startServer('rate', static fn (string $base): array => $env($base, $stateRate, ['MCP_WRITE_RATE_LIMIT' => '2']));
$rw = $bootstrap($rate['base'], '1');
$rr = $bootstrap($rate['base'], null);
assert_true($rw['token'] !== '' && $rr['token'] !== '', 'precondition: tokens on the rate server');
// None of these pass steps 1-2, so none may be counted.
foreach (range(1, 4) as $i) {
    $callRaw($rate['base'], $rw['token'], 'send_message', '{"target":"cc-a","message":""}');
    $callRaw($rate['base'], $rw['token'], 'answer_prompt', '{"target":"cc-a","option":1}');
    $call($rate['base'], $rr['token'], 'send_message', ['target' => 'cc-a', 'message' => 'hi']);
}
assert_equal([], $audit($stateRate), 'invalid and read-token write calls leave no audit row');
$hostAt = count($hostRequests());
$first = $call($rate['base'], $rw['token'], 'send_message', ['target' => 'unknown-session', 'message' => 'one']);
$second = $call($rate['base'], $rw['token'], 'answer_prompt', ['target' => 'cc-rate', 'option' => 1, 'expected_label' => 'Yes']);
assert_equal(true, $first['body']['result']['isError'] ?? null, 'write 1 (a host refusal) went to the host');
assert_equal(false, $second['body']['result']['isError'] ?? null, 'write 2 succeeds: invalid calls were not counted');
assert_equal(2, count(array_slice($hostRequests(), $hostAt)), 'the first two writes reach the host');
$third = $call($rate['base'], $rw['token'], 'send_message', ['target' => 'cc-rate', 'message' => $markedMessage]);
assert_equal(200, $third['status'], 'the rate-limited write is still HTTP 200');
assert_true(!isset($third['body']['error']), 'the rate-limited write is a tool result, not a JSON-RPC error');
assert_equal(true, $third['body']['result']['isError'] ?? null, 'the 3rd write in 600 s is isError true');
assert_equal($rateText, $third['body']['result']['content'][0]['text'] ?? null, 'the 3rd write carries the rate-limit text');
assert_equal(['ok' => false, 'message' => $rateText], $third['body']['result']['structuredContent'] ?? null, 'the 3rd write structuredContent');
assert_equal(2, count(array_slice($hostRequests(), $hostAt)), 'the rate-limited write never reaches the host');
$rows = $audit($stateRate);
$last = end($rows) ?: [];
assert_equal('send_message', $last['tool'] ?? null, 'the rate_limited row names the tool');
assert_equal('cc-rate', $last['target'] ?? null, 'the rate_limited row names the target');
assert_equal(mb_strlen($markedMessage), (int)($last['text_chars'] ?? -1), 'the rate_limited row records text_chars');
assert_equal($rateText, $last['detail'] ?? null, 'the rate_limited row detail is the rate-limit text');
$fourth = $call($rate['base'], $rw['token'], 'answer_prompt', ['target' => 'cc-rate', 'option' => 1, 'expected_label' => 'Yes', 'text' => $markedMessage]);
assert_equal(['ok' => false, 'message' => $rateText], $fourth['body']['result']['structuredContent'] ?? null, 'the 4th write is rate-limited too');
assert_equal(2, count(array_slice($hostRequests(), $hostAt)), 'the 4th write never reaches the host');
assert_equal(['refused', 'ok', 'rate_limited', 'rate_limited'], array_column($audit($stateRate), 'outcome'), 'audit outcomes: refused (counted anyway), ok, rate_limited, rate_limited');

// Move the two counted calls back in time; a rate-limited call is not counted, so only they matter.
$backdate = static function (int $seconds) use ($stateRate): int {
    $pdo = new PDO('sqlite:' . $stateRate . '/mcp.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('PRAGMA busy_timeout=2000');
    if ((int)$pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'write_rate'")->fetchColumn() === 0) {
        return 0;
    }
    $changed = 0;
    foreach ($pdo->query('PRAGMA table_info(write_rate)')->fetchAll(PDO::FETCH_ASSOC) as $col) {
        $c = '"' . str_replace('"', '""', (string)$col['name']) . '"';
        $changed += (int)$pdo->exec("UPDATE write_rate SET {$c} = {$c} - {$seconds} WHERE typeof({$c}) IN ('integer', 'real') AND {$c} > 1000000000");
    }

    return $changed > 0 ? (int)$pdo->query('SELECT COUNT(*) FROM write_rate')->fetchColumn() : 0;
};
assert_equal(2, $backdate(300), 'precondition: write_rate holds exactly the two counted calls, with a timestamp column');
$fifth = $call($rate['base'], $rw['token'], 'send_message', ['target' => 'cc-rate', 'message' => $markedMessage]);
assert_equal(['ok' => false, 'message' => $rateText], $fifth['body']['result']['structuredContent'] ?? null, 'calls 300 s old still count: the window is 600 s, not shorter');
$backdate(301);
$hostAt = count($hostRequests());
$sixth = $call($rate['base'], $rw['token'], 'send_message', ['target' => 'cc-rate', 'message' => 'six']);
assert_equal(false, $sixth['body']['result']['isError'] ?? null, 'once the counted calls are over 600 s old, a write is accepted again');
assert_equal(1, count(array_slice($hostRequests(), $hostAt)), 'and reaches the host');
$read = $call($rate['base'], $rw['token'], 'list_sessions', []);
assert_equal(false, $read['body']['result']['isError'] ?? null, 'read tools are not affected by the write rate limit');
$invalidAfter = $callRaw($rate['base'], $rw['token'], 'send_message', '{"target":"cc-a"}');
assert_equal(-32602, $invalidAfter['body']['error']['code'] ?? null, 'invalid arguments are still -32602 and not audited');
assert_equal(6, count($audit($stateRate)), 'and are still not audited');

// ---- deny 14: host unavailable --------------------------------------------------------------

echo "Deny 14: host unavailable\n";
$down = $startServer('down', static fn (string $base): array => $env($base, $stateDown, ['SESSIONEER_AGENT_SOCKET' => $stateDown . '/absent-agent.sock']));
$dw = $bootstrap($down['base'], '1');
assert_true($dw['token'] !== '', 'precondition: a write token on the down server');
foreach (['send_message' => ['target' => 'cc-a', 'message' => $markedMessage], 'answer_prompt' => ['target' => 'cc-a', 'option' => 1, 'expected_label' => 'Yes', 'text' => $markedMessage]] as $name => $args) {
    $res = $call($down['base'], $dw['token'], $name, $args);
    assert_equal(true, $res['body']['result']['isError'] ?? null, "{$name}: isError true");
    assert_equal($unconfirmed, $res['body']['result']['content'][0]['text'] ?? null, "R5: {$name}: the unconfirmed-write text");
    assert_equal(['ok' => false, 'message' => $unconfirmed], $res['body']['result']['structuredContent'] ?? null, "R5: {$name}: structuredContent {ok:false, message}");
    $rows = $audit($stateDown);
    $row = end($rows) ?: [];
    assert_equal('unavailable', $row['outcome'] ?? null, "{$name}: audit outcome unavailable");
    assert_equal($name, $row['tool'] ?? null, "{$name}: audit tool");
    assert_equal(null, col($row, 'detail'), "{$name}: audit detail NULL for unavailable");
}
foreach (['list_sessions' => [], 'get_session' => ['target' => 'cc-a']] as $name => $args) {
    $res = $call($down['base'], $dw['token'], $name, $args);
    assert_equal(true, $res['body']['result']['isError'] ?? null, "R5: read {$name} on the down host: isError true");
    assert_equal($unavailable, $res['body']['result']['content'][0]['text'] ?? null, "R5: read {$name} keeps the old unavailable text");
}

echo "R5: a write gets a 30 s bound, a read keeps the old one\n";
// The stub sleeps 12 s before answering 'slow-write' and 'slow-read': past the 10 s read bound, inside the 30 s write bound.
// curl_request's own 5 s limit is lifted for these two calls (a later --max-time wins).
$callSlow = static function (string $base, string $token, string $name, array $args) use (&$rpcId): array {
    $rpcId++;
    $r = curl_request('POST', $base . '/mcp', ['--max-time', '45', '-H', 'Authorization: Bearer ' . $token, '-H', 'Content-Type: application/json', '--data-binary', (string)json_encode(['jsonrpc' => '2.0', 'id' => $rpcId, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => $args]])]);
    $decoded = json_decode($r['body'], true);

    return ['status' => $r['status'], 'body' => is_array($decoded) ? $decoded : [], 'raw' => $r['body']];
};
$res = $callSlow($on['base'], $writeToken, 'send_message', ['target' => 'slow-write', 'message' => 'slow']);
assert_equal(false, $res['body']['result']['isError'] ?? null, 'R5: a write whose host takes 12 s is still confirmed');
assert_equal('Sent', $res['body']['result']['structuredContent']['message'] ?? null, 'R5: with the host reply');
$rows = $audit($stateOn);
$row = end($rows) ?: [];
assert_equal(['slow-write', 'ok'], [$row['target'] ?? null, $row['outcome'] ?? null], 'R5: and audited ok');
$res = $callSlow($on['base'], $writeToken, 'get_session', ['target' => 'slow-read']);
assert_equal(true, $res['body']['result']['isError'] ?? null, 'R5: a read whose host takes 12 s times out');
assert_equal($unavailable, $res['body']['result']['content'][0]['text'] ?? null, 'R5: with the old unavailable text');
// The stub serves one connection at a time; let the abandoned slow one finish before the next host call.
sleep(4);

// ---- write rate limit: default and clamp ----------------------------------------------------

$limitServer = static function (string $label, ?string $limit, array $extra = []) use ($startServer, $env, $root, $bootstrap): array {
    $stateDir = $root . '/state-' . $label;
    mkdir($stateDir, 0700, true);
    $srv = $startServer($label, static function (string $base) use ($env, $stateDir, $limit, $extra): array {
        $e = $env($base, $stateDir, $extra);
        unset($e['MCP_WRITE_RATE_LIMIT']);
        if ($limit !== null) {
            $e['MCP_WRITE_RATE_LIMIT'] = $limit;
        }

        return $e;
    });
    $boot = $bootstrap($srv['base'], '1');

    return $srv + ['state' => $stateDir, 'token' => $boot['token'], 'client' => $boot['client']];
};
$isLimited = static fn (array $res): bool => ($res['body']['result']['structuredContent'] ?? null) === ['ok' => false, 'message' => $rateText];

echo "Write rate limit: default and clamp\n";
foreach ([['h1-unset', null, 10], ['h1-abc', 'abc', 10], ['h1-zero', '0', 1], ['h1-big', '1000', 100]] as [$label, $limit, $expected]) {
    $srv = $limitServer($label, $limit);
    assert_true($srv['token'] !== '', "precondition: {$label}: a write token");
    $accepted = 0;
    for ($i = 0; $i < $expected; $i++) {
        $res = $call($srv['base'], $srv['token'], 'send_message', ['target' => 'cc-h1', 'message' => "n{$i}"]);
        $accepted += ($res['body']['result']['isError'] ?? null) === false ? 1 : 0;
    }
    $desc = $limit === null ? 'unset' : "'{$limit}'";
    assert_equal($expected, $accepted, "MCP_WRITE_RATE_LIMIT {$desc}: {$expected} writes are accepted");
    assert_true($isLimited($call($srv['base'], $srv['token'], 'send_message', ['target' => 'cc-h1', 'message' => 'over'])), "MCP_WRITE_RATE_LIMIT {$desc}: write " . ($expected + 1) . ' is rate_limited');
}

// ---- the write rate limit is global across clients ------------------------------------------

echo "Write rate limit: global across clients\n";
$g = $limitServer('h2-global', '2');
$gB = $bootstrap($g['base'], '1');
assert_true($g['token'] !== '' && $gB['token'] !== '' && $gB['client'] !== $g['client'], 'precondition: two write clients');
$call($g['base'], $g['token'], 'send_message', ['target' => 'cc-h2', 'message' => 'a1']);
$call($g['base'], $g['token'], 'send_message', ['target' => 'cc-h2', 'message' => 'a2']);
$hostAt = count($hostRequests());
$resB = $call($g['base'], $gB['token'], 'send_message', ['target' => 'cc-h2', 'message' => 'b1']);
assert_true($isLimited($resB), "client B's first valid write is rate_limited once client A filled the limit");
assert_equal($hostAt, count($hostRequests()), "client B's write never reaches the host");
$rows = $audit($g['state']);
$last = end($rows) ?: [];
assert_equal(['rate_limited', substr($gB['client'], 0, 8)], [$last['outcome'] ?? null, $last['client'] ?? null], "the rate_limited row carries client B's own prefix");
assert_equal([substr($g['client'], 0, 8), substr($g['client'], 0, 8)], array_column(array_slice($rows, 0, 2), 'client'), "the two accepted rows carry client A's prefix");

// ---- the write rate limit is atomic across PHP workers --------------------------------------

echo "Write rate limit: atomic across parallel workers\n";
$par = $limitServer('m1-parallel', '2', ['PHP_CLI_SERVER_WORKERS' => '4']);
assert_true($par['token'] !== '', 'precondition: a write token on the parallel server');
$multi = curl_multi_init();
$handlesM = [];
for ($i = 0; $i < 6; $i++) {
    $ch = curl_init($par['base'] . '/mcp');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $par['token'], 'Content-Type: application/json'],
        CURLOPT_POSTFIELDS => (string)json_encode(['jsonrpc' => '2.0', 'id' => 900 + $i, 'method' => 'tools/call', 'params' => ['name' => 'send_message', 'arguments' => ['target' => 'cc-m1', 'message' => "p{$i}"]]]),
    ]);
    curl_multi_add_handle($multi, $ch);
    $handlesM[] = $ch;
}
do {
    $status = curl_multi_exec($multi, $running);
    if ($running) {
        curl_multi_select($multi, 0.5);
    }
} while ($running && $status === CURLM_OK);
$parResults = [];
foreach ($handlesM as $ch) {
    $parResults[] = [(int)curl_getinfo($ch, CURLINFO_HTTP_CODE), json_decode((string)curl_multi_getcontent($ch), true)];
    curl_multi_remove_handle($multi, $ch);
}
curl_multi_close($multi);
assert_equal(array_fill(0, 6, 200), array_column($parResults, 0), 'all six parallel writes answer 200');
assert_equal(2, count(array_filter($hostRequests(), static fn (array $r): bool => ($r['args']['target'] ?? null) === 'cc-m1')), 'exactly two parallel writes reach the host');
$outcomes = array_count_values(array_column($audit($par['state']), 'outcome'));
ksort($outcomes);
assert_equal(['ok' => 2, 'rate_limited' => 4], $outcomes, 'audit: two ok, four rate_limited');
$rateRows = null;
if (file_exists($par['state'] . '/mcp.sqlite')) {
    $pdo = new PDO('sqlite:' . $par['state'] . '/mcp.sqlite');
    if ((int)$pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'write_rate'")->fetchColumn() === 1) {
        $rateRows = (int)$pdo->query('SELECT COUNT(*) FROM write_rate')->fetchColumn();
    }
    $pdo = null;
}
assert_equal(2, $rateRows, 'write_rate holds exactly two counted calls');

// ---- no marker or secret anywhere the app writes --------------------------------------------

echo "Markers and secrets never reach any log or database\n";
$everything = '';
foreach ($handles as $handle) {
    $everything .= (string)@file_get_contents($handle['log']);
}
foreach (glob($root . '/state-*/mcp.sqlite*') ?: [] as $file) {
    $everything .= (string)@file_get_contents($file);
}
assert_true($everything !== '', 'precondition: there are logs and databases to scan');
foreach (['run marker' => $runMarker, 'run secret' => $runSecret, 'redaction marker' => $marker, 'redaction secret' => $secret] as $label => $needle) {
    assert_true(!str_contains($everything, $needle), "the {$label} appears in no server log, mcp.sqlite or WAL file (on, off, rate, down and limit servers)");
}

test_exit();
