<?php

declare(strict_types=1);

/**
 * The MCP/OAuth gateway over real HTTP: php -S with public/index.php as the router, driven by
 * curl, exactly like tests/test_quick_prompt_transport.php. Covers the front-controller gate that
 * the unit suites cannot: disabled 404 on every MCP/OAuth path, /mcp transport gating (Origin,
 * bearer 401 with the resource-metadata challenge, wrong-token invalid_token, 415, 413, 429 with
 * Retry-After, 405 with Allow), the Host allowlist 421 as JSON, the security response headers, and
 * one full OAuth 2.1 / PKCE S256 flow ending in a bearer-authenticated JSON-RPC initialize and
 * tools/list plus a tools/call against an absent host-agent socket. The server stderr is captured
 * so the assertions can prove the MCP/OAuth request paths are logged and that no secret ever lands
 * in the log. Everything is in a fresh temp dir and every php -S is killed on shutdown.
 */

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/lib/assert.php';
require __DIR__ . '/lib/http.php';
require __DIR__ . '/lib/free_port.php';

/** base64url without padding, for the PKCE S256 challenge. */
function b64url(string $bytes): string
{
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

/** Parse the `_location` of a 302 into its query parameters. */
function redirect_query(array $r): array
{
    parse_str(parse_url($r['headers']['location'] ?? '', PHP_URL_QUERY) ?? '', $out);

    return $out;
}

// ---- fixtures -------------------------------------------------------------------------------

$passphrase = 'the-correct-passphrase';
$passHash = password_hash($passphrase, PASSWORD_BCRYPT, ['cost' => 4]);

$root = sys_get_temp_dir() . '/sessioneer-test-mcp-http-' . getmypid();
$stateDir = $root . '/state';
mkdir($stateDir, 0700, true);

$redirectUri = 'https://client.example/callback';
$redirectUri2 = 'https://client.example/cb2';

// One passphrase hash and state dir serve every php -S below; the opaque access tokens are looked
// up by sha256 in the shared mcp.sqlite, so a token issued on one server authenticates on another
// that shares the state dir (the rate-limit server reuses the flow server's state).
$baseEnv = static function (string $base, array $extra = []) use ($stateDir, $redirectUri, $redirectUri2, $passHash): array {
    return array_merge([
        'MCP_ENABLED' => '1',
        'MCP_PUBLIC_BASE_URL' => $base,
        'MCP_AUTHORIZE_PASSPHRASE_HASH' => $passHash,
        'MCP_ALLOWED_REDIRECT_URIS' => $redirectUri . ',' . $redirectUri2,
        'MCP_STATE_DIR' => $stateDir,
        'MCP_ACCESS_TOKEN_TTL' => '300',
        'MCP_REFRESH_TOKEN_TTL' => '3600',
        'MCP_RATE_LIMIT' => '60',
        'SESSIONEER_ALLOWED_HOSTS' => '',
        'SESSIONEER_BIND_ADDR' => '',
        'SESSIONEER_AGENT_SOCKET' => $stateDir . '/absent-agent.sock',
    ], $extra);
};

/** @var array<int, resource> */
$servers = [];
/** @var array<int, array{proc: resource, log: string}> */
$serverHandles = [];
register_shutdown_function(static function () use (&$serverHandles, $root): void {
    foreach ($serverHandles as $handle) {
        if (is_resource($handle['proc'])) {
            proc_terminate($handle['proc']);
            proc_close($handle['proc']);
        }
    }
    exec('rm -rf ' . escapeshellarg($root));
});

$startServer = static function (string $label, callable $envBuilder) use (&$serverHandles, $root): array {
    $port = test_free_port();
    $base = 'http://127.0.0.1:' . $port;
    $env = $envBuilder($base);
    $log = $root . '/' . $label . '.log';
    $proc = proc_open(
        [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', dirname(__DIR__) . '/public', dirname(__DIR__) . '/public/index.php'],
        [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
        $pipes,
        null,
        $env,
    );
    if (!is_resource($proc)) {
        fwrite(STDERR, "failed to start php -S for {$label}\n");
        exit(1);
    }
    fclose($pipes[0]);
    $serverHandles[] = ['proc' => $proc, 'log' => $log];
    $ready = static function () use ($port): bool {
        $socket = @fsockopen('127.0.0.1', $port, $errno, $error, 0.1);
        if ($socket === false) {
            return false;
        }
        fclose($socket);

        return true;
    };
    $deadline = microtime(true) + 5.0;
    while (!$ready()) {
        if (microtime(true) > $deadline) {
            fwrite(STDERR, "php -S for {$label} never became ready\n");
            exit(1);
        }
        usleep(30000);
    }

    return ['base' => $base, 'log' => $log];
};

$jsonHeaders = ['-H', 'Content-Type: application/json'];

$mcpCall = static function (string $base, string $bearer, string $body, array $extra = []): array {
    $args = array_merge(
        ['-H', 'Authorization: Bearer ' . $bearer, '-H', 'Content-Type: application/json'],
        $extra,
        ['--data-binary', $body],
    );

    return curl_request('POST', $base . '/mcp', $args);
};

// Asserts the security headers every MCP/OAuth response must carry, and that none sets a cookie.
$assertHeaders = static function (array $r, string $label): void {
    assert_contains('no-store', $r['headers']['cache-control'] ?? '', "{$label} Cache-Control no-store");
    assert_equal('nosniff', $r['headers']['x-content-type-options'] ?? '', "{$label} X-Content-Type-Options nosniff");
    assert_true(!array_key_exists('set-cookie', $r['headers']), "{$label} sets no cookie");
};

// A full authorization-code / PKCE S256 flow against one server. Returns
// [access_token|null, clientId|null, form, submit, tokenResp, verifier]; when the MCP/OAuth routes
// are not yet implemented the register step 404s and every downstream value is null, so the caller
// asserts against the token and fails with a clear missing-route message instead of a TypeError.
$bootstrap = static function (string $base, string $clientName = 'client') use ($redirectUri, $passphrase): array {
    $verifier = 'verifier-ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-._~';
    $challenge = b64url(hash('sha256', $verifier, true));

    $reg = curl_request('POST', $base . '/oauth/register', ['-H', 'Content-Type: application/json', '--data-binary', json_encode(['redirect_uris' => [$redirectUri], 'client_name' => $clientName])]);
    if ($reg['status'] !== 201) {
        return [null, null, $reg, $reg, $reg, $verifier];
    }
    $regBody = json_decode($reg['body'], true);
    $clientId = is_array($regBody) ? ($regBody['client_id'] ?? null) : null;
    if (!is_string($clientId)) {
        return [null, null, $reg, $reg, $reg, $verifier];
    }

    $q = http_build_query([
        'client_id' => $clientId,
        'redirect_uri' => $redirectUri,
        'response_type' => 'code',
        'code_challenge_method' => 'S256',
        'code_challenge' => $challenge,
        'state' => 'st1',
    ]);
    $form = curl_request('GET', $base . '/oauth/authorize?' . $q);
    preg_match('/name="request_id"[^>]*value="([^"]+)"/', $form['body'], $m);
    if (!isset($m[1])) {
        preg_match('/value="([^"]+)"[^>]*name="request_id"/', $form['body'], $m);
    }
    $requestId = $m[1] ?? '';

    $submit = curl_request('POST', $base . '/oauth/authorize', [
        '--data-urlencode', 'request_id=' . $requestId,
        '--data-urlencode', 'passphrase=' . $passphrase,
        '--data-urlencode', 'decision=approve',
    ]);
    $code = redirect_query($submit)['code'] ?? '';

    $tok = curl_request('POST', $base . '/oauth/token', [
        '--data-urlencode', 'grant_type=authorization_code',
        '--data-urlencode', 'code=' . $code,
        '--data-urlencode', 'redirect_uri=' . $redirectUri,
        '--data-urlencode', 'client_id=' . $clientId,
        '--data-urlencode', 'code_verifier=' . $verifier,
    ]);
    $tokBody = json_decode($tok['body'], true);
    $accessToken = is_array($tokBody) ? ($tokBody['access_token'] ?? null) : null;

    return [$accessToken, $clientId, $form, $submit, $tok, $verifier];
};

// ---- disabled: every MCP/OAuth path is a 404 JSON not_found ---------------------------------

echo "Disabled\n";
$disabled = $startServer('disabled', static fn (string $base): array => array_merge($baseEnv($base), ['MCP_ENABLED' => '0']));
$disabledBase = $disabled['base'];
foreach ([
    ['GET', '/.well-known/oauth-protected-resource'],
    ['GET', '/.well-known/oauth-protected-resource/mcp'],
    ['GET', '/.well-known/oauth-authorization-server'],
    ['POST', '/oauth/register'],
    ['GET', '/oauth/authorize'],
    ['POST', '/oauth/authorize'],
    ['POST', '/oauth/token'],
    ['POST', '/mcp'],
    ['GET', '/mcp'],
] as [$method, $path]) {
    $r = curl_request($method, $disabledBase . $path);
    assert_equal(404, $r['status'], "disabled {$method} {$path} is 404");
    assert_equal(['error' => 'not_found'], json_decode($r['body'], true), "disabled {$method} {$path} body is JSON not_found");
    $assertHeaders($r, "disabled {$method} {$path}");
}
assert_true(!file_exists($stateDir . '/mcp.sqlite'), 'disabled server writes no mcp.sqlite');

// ---- enabled server: the /mcp gate and the full flow ----------------------------------------

echo "MCP gate\n";
$main = $startServer('main', static fn (string $base): array => $baseEnv($base));
$base = $main['base'];

[$token, $clientId, $formHtml, $submitR, $tokR] = $bootstrap($base, '<script>alert(1)</script>');
$clientId = is_string($clientId) ? $clientId : '';
$tokBody = json_decode($tokR['body'], true);
$refreshToken = is_array($tokBody) ? ($tokBody['refresh_token'] ?? null) : null;
$code = is_string(redirect_query($submitR)['code'] ?? null) ? redirect_query($submitR)['code'] : '';
$token = is_string($token) ? $token : '';

// Origin -> 403
$r = curl_request('POST', $base . '/mcp', array_merge(['-H', 'Origin: https://evil.example'], $jsonHeaders, ['--data-binary', '{"jsonrpc":"2.0","id":1,"method":"ping"}']));
assert_equal(403, $r['status'], 'Origin on /mcp is 403');
$assertHeaders($r, 'Origin /mcp');

// no Authorization -> 401 with a resource_metadata challenge and no error=
$r = curl_request('POST', $base . '/mcp', array_merge($jsonHeaders, ['--data-binary', '{"jsonrpc":"2.0","id":1,"method":"ping"}']));
assert_equal(401, $r['status'], 'missing Authorization is 401');
$www = $r['headers']['www-authenticate'] ?? '';
assert_contains('Bearer', $www, 'WWW-Authenticate scheme is Bearer');
assert_contains('resource_metadata="' . $base . '/.well-known/oauth-protected-resource"', $www, 'WWW-Authenticate carries the resource_metadata');
assert_true(!str_contains($www, 'error='), 'missing bearer has no error= in WWW-Authenticate');
$assertHeaders($r, 'missing bearer /mcp');

// wrong bearer -> 401 with error="invalid_token"
$r = curl_request('POST', $base . '/mcp', array_merge(['-H', 'Authorization: Bearer not-a-real-token'], $jsonHeaders, ['--data-binary', '{"jsonrpc":"2.0","id":1,"method":"ping"}']));
assert_equal(401, $r['status'], 'wrong bearer is 401');
assert_contains('error="invalid_token"', $r['headers']['www-authenticate'] ?? '', 'wrong bearer adds error=invalid_token');
$assertHeaders($r, 'wrong bearer /mcp');

// content type not JSON -> 415 (single Content-Type, no application/json from mcpCall)
$r = curl_request('POST', $base . '/mcp', ['-H', 'Authorization: Bearer ' . $token, '-H', 'Content-Type: text/plain', '--data-binary', '{"jsonrpc":"2.0","id":1,"method":"ping"}']);
assert_equal(415, $r['status'], 'text/plain on /mcp is 415');
$assertHeaders($r, 'text/plain /mcp');

// body over 65536 bytes -> 413
$r = $mcpCall($base, $token, str_repeat('a', 65537));
assert_equal(413, $r['status'], 'body over 65536 bytes is 413');
$assertHeaders($r, 'oversized /mcp');

// any other verb -> 405 with Allow: POST
foreach (['GET', 'DELETE'] as $verb) {
    $r = curl_request($verb, $base . '/mcp');
    assert_equal(405, $r['status'], "{$verb} /mcp is 405");
    assert_contains('POST', $r['headers']['allow'] ?? '', "{$verb} /mcp Allow: POST");
    $assertHeaders($r, "{$verb} /mcp");
}

// ---- Host allowlist -> 421 JSON -------------------------------------------------------------

echo "Host allowlist\n";
foreach (['/mcp', '/oauth/token'] as $path) {
    $r = curl_request('POST', $base . $path, ['-H', 'Host: evil.example', '-H', 'Content-Type: application/json', '--data-binary', '{}']);
    assert_equal(421, $r['status'], "bad Host on {$path} is 421");
    assert_true(is_array(json_decode($r['body'], true)), "bad Host on {$path} body is JSON");
    $assertHeaders($r, "bad Host {$path}");
}

// ---- full flow over HTTP --------------------------------------------------------------------

echo "Full flow\n";
assert_equal(200, $tokR['status'], 'token exchange is 200');
assert_true(is_string($token) && $token !== '', 'access_token present');
assert_true(is_string($refreshToken) && $refreshToken !== '', 'refresh_token present');

$meta = curl_request('GET', $base . '/.well-known/oauth-protected-resource');
assert_equal(200, $meta['status'], 'protected resource metadata 200');
$metaBody = json_decode($meta['body'], true);
assert_equal($base . '/mcp', is_array($metaBody) ? ($metaBody['resource'] ?? null) : null, 'resource is base + /mcp');
$assertHeaders($meta, 'protected resource metadata');

$am = curl_request('GET', $base . '/.well-known/oauth-authorization-server');
assert_equal(200, $am['status'], 'authorization server metadata 200');
$amBody = json_decode($am['body'], true);
assert_equal($base, is_array($amBody) ? ($amBody['issuer'] ?? null) : null, 'issuer is base');
assert_equal($base . '/oauth/authorize', is_array($amBody) ? ($amBody['authorization_endpoint'] ?? null) : null, 'authorization endpoint');
assert_equal($base . '/oauth/token', is_array($amBody) ? ($amBody['token_endpoint'] ?? null) : null, 'token endpoint');
$assertHeaders($am, 'authorization server metadata');

// authorize form: HTML with a form and the request_id, anti-framing headers, and escaped client_name
assert_equal(200, $formHtml['status'], 'authorize form is 200');
assert_contains('<form', $formHtml['body'], 'authorize form has a form');
assert_true(str_contains($formHtml['body'], 'request_id'), 'authorize form has request_id');
assert_equal('DENY', $formHtml['headers']['x-frame-options'] ?? '', 'authorize form X-Frame-Options DENY');
assert_contains("frame-ancestors 'none'", $formHtml['headers']['content-security-policy'] ?? '', 'authorize form CSP frame-ancestors none');
assert_contains('&lt;script&gt;alert(1)&lt;/script&gt;', $formHtml['body'], 'client_name appears HTML-escaped');
assert_true(!str_contains($formHtml['body'], '<script>alert(1)</script>'), 'raw script tag never rendered');
$assertHeaders($formHtml, 'authorize form');

// authorize submit -> 302 with code, state, iss
assert_equal(302, $submitR['status'], 'authorize submit is 302');
$location = $submitR['headers']['location'] ?? '';
assert_true($code !== '' && is_string($code), 'code present in redirect');
assert_contains('state=st1', $location, 'state echoed in redirect');
assert_contains('iss=' . urlencode($base), $location, 'iss echoed in redirect');
assert_contains($redirectUri . '?code=', $location, 'redirect goes to the registered redirect_uri');

// /mcp initialize and tools/list with the bearer
$init = $mcpCall($base, $token, '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-11-25"}}');
assert_equal(200, $init['status'], 'initialize over HTTP is 200');
$initBody = json_decode($init['body'], true);
assert_equal('2025-11-25', is_array($initBody) ? ($initBody['result']['protocolVersion'] ?? null) : null, 'initialize echoes the protocolVersion');
assert_equal('sessioneer', is_array($initBody) ? ($initBody['result']['serverInfo']['name'] ?? null) : null, 'initialize serverInfo name');
$assertHeaders($init, 'initialize');

$list = $mcpCall($base, $token, '{"jsonrpc":"2.0","id":2,"method":"tools/list"}');
assert_equal(200, $list['status'], 'tools/list over HTTP is 200');
$listBody = json_decode($list['body'], true);
$tools = is_array($listBody) ? ($listBody['result']['tools'] ?? []) : [];
$names = array_column($tools, 'name');
assert_equal(['list_sessions', 'get_session', 'digest', 'quota_resets', 'list_ai_docs', 'get_ai_doc', 'get_cli_usage', 'get_usage', 'get_next', 'list_wakes', 'list_dropped', 'list_peers'], $names, 'tools/list returns the twelve read tool names (write gate off)');
$assertHeaders($list, 'tools/list');
assert_equal(false, str_contains($list['body'], '"properties":[]'), 'tools/list: no inputSchema carries "properties":[] (must be an object)');
assert_equal(true, str_contains($list['body'], '"properties":{}'), 'tools/list: a tool without arguments sends "properties":{}');

// tools/call with no host agent reachable -> isError with the unavailable text
$call = $mcpCall($base, $token, '{"jsonrpc":"2.0","id":3,"method":"tools/call","params":{"name":"list_sessions","arguments":{}}}');
assert_equal(200, $call['status'], 'tools/call with absent host is 200');
$callBody = json_decode($call['body'], true);
assert_equal(true, is_array($callBody) ? ($callBody['result']['isError'] ?? null) : null, 'tools/call isError true with absent host');
assert_equal('Sessioneer host agent is unavailable', is_array($callBody) ? ($callBody['result']['content'][0]['text'] ?? null) : null, 'absent host text');
$assertHeaders($call, 'tools/call');

// ---- rate limit: the 3rd request in the window is 429 with Retry-After: 60 -------------------

echo "Rate limit\n";
$rateStateDir = $root . '/rate-state';
$rate = $startServer('rate', static fn (string $base): array => $baseEnv($base, ['MCP_RATE_LIMIT' => '2', 'MCP_STATE_DIR' => $rateStateDir]));
$rateBase = $rate['base'];
[$rateToken] = $bootstrap($rateBase, 'rate client');
$rateToken = is_string($rateToken) ? $rateToken : '';
for ($i = 1; $i <= 3; $i++) {
    $r = $mcpCall($rateBase, $rateToken, '{"jsonrpc":"2.0","id":' . $i . ',"method":"ping"}');
    if ($i <= 2) {
        assert_equal(200, $r['status'], "rate-limited request {$i} is 200");
    } else {
        assert_equal(429, $r['status'], 'the 3rd request in the window is 429');
        assert_equal('60', $r['headers']['retry-after'] ?? '', '429 carries Retry-After: 60');
        $assertHeaders($r, 'rate-limited /mcp');
    }
}

// ---- the log never leaks a secret -----------------------------------------------------------

echo "Log\n";
foreach ($serverHandles as $handle) {
    if (is_resource($handle['proc'])) {
        proc_terminate($handle['proc']);
        proc_close($handle['proc']);
    }
}
$mainLog = (string)file_get_contents($main['log']);
assert_contains(substr($clientId, 0, 8), $mainLog, 'log carries the client_id prefix (8 chars)');
foreach (array_filter([$token, $refreshToken, $code, $passphrase], 'is_string') as $secret) {
    assert_true(!str_contains($mainLog, $secret), 'log never contains a secret');
}

test_exit();
