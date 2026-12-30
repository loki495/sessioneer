<?php

declare(strict_types=1);

/**
 * McpConfig + OAuthServer (App\Mcp): the OAuth 2.1 / PKCE S256 authorization-code flow the MCP
 * gateway exposes. Covers metadata, client registration (RFC 7591), the authorize form and submit,
 * the token endpoint (PKCE S256 with a real verifier/challenge pair, code reuse revocation, refresh
 * rotation and reuse revocation), expiry via an injected clock, global lockout, bearer
 * authentication, "only hashes stored" in mcp.sqlite, and the disabled (MCP_ENABLED != 1 etc.)
 * 404 for every entry point. Time and state are injected: no real network or host agent, and the
 * SQLite file lives in a fresh temp dir removed on shutdown.
 */

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/lib/assert.php';

use App\Mcp\McpConfig;
use App\Mcp\OAuthServer;

/** base64url without padding. */
function b64url(string $bytes): string
{
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

/** Parse the `_location` of a 302 response into its query parameters (error/state/iss/code). */
function redirect_query(array $r): array
{
    parse_str(parse_url($r['_location'], PHP_URL_QUERY) ?? '', $out);

    return $out;
}

// ---- fixtures -------------------------------------------------------------------------------

$passphrase = 'the-correct-passphrase';
$passHash = password_hash($passphrase, PASSWORD_BCRYPT, ['cost' => 4]);

$base = 'https://sessioneer.example';
$redirectUri = 'https://client.example/callback';
$redirectUri2 = 'https://client.example/cb2';
$redirectUriQ = 'https://client.example/callback?x=1';

$root = sys_get_temp_dir() . '/sessioneer-test-mcp-' . getmypid();
$stateDir = $root . '/state';
mkdir($root, 0700, true);
register_shutdown_function(static function () use ($root): void { exec('rm -rf ' . escapeshellarg($root)); });

$now = 1700000000;
$oauth = new OAuthServer(static function () use (&$now): int { return $now; });

$goodEnv = static function () use ($base, $passHash, $redirectUri, $redirectUri2, $redirectUriQ, $stateDir): void {
    putenv('MCP_ENABLED=1');
    putenv('MCP_PUBLIC_BASE_URL=' . $base);
    putenv('MCP_AUTHORIZE_PASSPHRASE_HASH=' . $passHash);
    putenv('MCP_ALLOWED_REDIRECT_URIS=' . $redirectUri . ',' . $redirectUri2 . ',' . $redirectUriQ);
    putenv('MCP_STATE_DIR=' . $stateDir);
    putenv('MCP_ACCESS_TOKEN_TTL=300');
    putenv('MCP_REFRESH_TOKEN_TTL=3600');
    putenv('MCP_RATE_LIMIT=60');
    putenv('QUICK_PROMPT_STATE_DIR');
};
$goodEnv();

$serverJson = ['CONTENT_TYPE' => 'application/json'];
$serverForm = ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'];

// ---- config ---------------------------------------------------------------------------------

echo "Config\n";
assert_true(McpConfig::enabled(), 'enabled when the three required vars are valid');
assert_equal($base, McpConfig::base_url(), 'base_url is MCP_PUBLIC_BASE_URL');
assert_equal($base . '/mcp', McpConfig::resource(), 'resource is base + /mcp');
assert_equal([$redirectUri, $redirectUri2, $redirectUriQ], McpConfig::allowed_redirect_uris(), 'allowed redirect uris from env');
assert_equal(300, McpConfig::access_ttl(), 'access ttl from env');
assert_equal(3600, McpConfig::refresh_ttl(), 'refresh ttl from env');
assert_equal(60, McpConfig::rate_limit(), 'rate limit from env');
assert_equal($stateDir, McpConfig::state_dir(), 'state dir from MCP_STATE_DIR');

putenv('MCP_PUBLIC_BASE_URL=https://example.com/');
assert_equal('https://example.com', McpConfig::base_url(), 'trailing slash trimmed');
assert_true(McpConfig::enabled(), 'trailing slash still enabled');
$goodEnv();

putenv('MCP_ALLOWED_REDIRECT_URIS');
assert_equal(['https://claude.ai/api/mcp/auth_callback', 'https://claude.com/api/mcp/auth_callback'], McpConfig::allowed_redirect_uris(), 'default redirect uris');
putenv('MCP_ACCESS_TOKEN_TTL');
assert_equal(3600, McpConfig::access_ttl(), 'default access ttl');
putenv('MCP_REFRESH_TOKEN_TTL');
assert_equal(2592000, McpConfig::refresh_ttl(), 'default refresh ttl');
putenv('MCP_RATE_LIMIT');
assert_equal(60, McpConfig::rate_limit(), 'default rate limit');
$goodEnv();

putenv('MCP_ACCESS_TOKEN_TTL=10');
assert_equal(60, McpConfig::access_ttl(), 'access ttl clamped low');
putenv('MCP_ACCESS_TOKEN_TTL=999999');
assert_equal(86400, McpConfig::access_ttl(), 'access ttl clamped high');
putenv('MCP_REFRESH_TOKEN_TTL=10');
assert_equal(3600, McpConfig::refresh_ttl(), 'refresh ttl clamped low');
putenv('MCP_REFRESH_TOKEN_TTL=99999999');
assert_equal(7776000, McpConfig::refresh_ttl(), 'refresh ttl clamped high');
putenv('MCP_RATE_LIMIT=0');
assert_equal(1, McpConfig::rate_limit(), 'rate limit clamped low');
putenv('MCP_RATE_LIMIT=99999');
assert_equal(600, McpConfig::rate_limit(), 'rate limit clamped high');
$goodEnv();

putenv('MCP_STATE_DIR');
putenv('QUICK_PROMPT_STATE_DIR=' . $root . '/qp');
assert_equal($root . '/qp', McpConfig::state_dir(), 'falls back to QUICK_PROMPT_STATE_DIR');
putenv('QUICK_PROMPT_STATE_DIR');
assert_equal(sys_get_temp_dir() . '/sessioneer-mcp', McpConfig::state_dir(), 'falls back to sys temp dir');
$goodEnv();

putenv('MCP_ENABLED=0');
assert_true(!McpConfig::enabled(), 'disabled when MCP_ENABLED != 1');
putenv('MCP_ENABLED=true');
assert_true(!McpConfig::enabled(), 'disabled when MCP_ENABLED is "true" (must be exactly 1)');
putenv('MCP_ENABLED=1');
putenv('MCP_PUBLIC_BASE_URL=https://example.com/path');
assert_true(!McpConfig::enabled(), 'disabled for a base URL with a path');
putenv('MCP_PUBLIC_BASE_URL=https://example.com?q=1');
assert_true(!McpConfig::enabled(), 'disabled for a base URL with a query');
putenv('MCP_PUBLIC_BASE_URL=https://example.com#f');
assert_true(!McpConfig::enabled(), 'disabled for a base URL with a fragment');
putenv('MCP_PUBLIC_BASE_URL=example.com');
assert_true(!McpConfig::enabled(), 'disabled for a base URL with no scheme');
putenv('MCP_PUBLIC_BASE_URL=http://example.com');
assert_true(!McpConfig::enabled(), 'disabled for http to a non-local host');
putenv('MCP_PUBLIC_BASE_URL=http://localhost');
assert_true(McpConfig::enabled(), 'http://localhost allowed');
putenv('MCP_PUBLIC_BASE_URL=http://127.0.0.1');
assert_true(McpConfig::enabled(), 'http://127.0.0.1 allowed');
putenv('MCP_PUBLIC_BASE_URL=' . $base);
putenv('MCP_AUTHORIZE_PASSPHRASE_HASH=no-dollar');
assert_true(!McpConfig::enabled(), 'disabled for a hash not starting with $');
putenv('MCP_AUTHORIZE_PASSPHRASE_HASH=');
assert_true(!McpConfig::enabled(), 'disabled for an empty hash');
$goodEnv();

// ---- disabled -> 404 ------------------------------------------------------------------------

echo "Disabled 404\n";
putenv('MCP_ENABLED=0');
foreach ([
    'protected_resource_metadata' => fn (): array => $oauth->protected_resource_metadata(),
    'authorization_server_metadata' => fn (): array => $oauth->authorization_server_metadata(),
    'register' => fn (): array => $oauth->register('{}', []),
    'authorize_form' => fn (): array => $oauth->authorize_form(['client_id' => 'x']),
    'authorize_submit' => fn (): array => $oauth->authorize_submit(['request_id' => 'x'], []),
    'token' => fn (): array => $oauth->token([], []),
] as $label => $call) {
    assert_equal(['_http' => 404, 'error' => 'not_found'], $call(), "{$label} 404 when disabled");
}
assert_true(!file_exists($stateDir . '/mcp.sqlite'), 'disabled writes nothing (no mcp.sqlite)');
$goodEnv();

// ---- metadata -------------------------------------------------------------------------------

echo "Metadata\n";
$meta = $oauth->protected_resource_metadata();
assert_equal(200, $meta['_http'], 'protected resource metadata 200');
assert_equal($base . '/mcp', $meta['resource'], 'resource');
assert_equal([$base], $meta['authorization_servers'], 'authorization_servers is [issuer]');
assert_equal(['sessions:read'], $meta['scopes_supported'], 'scopes');
assert_equal(['header'], $meta['bearer_methods_supported'], 'bearer methods');

$am = $oauth->authorization_server_metadata();
assert_equal(200, $am['_http'], 'authorization server metadata 200');
assert_equal($base, $am['issuer'], 'issuer');
assert_equal($base . '/oauth/authorize', $am['authorization_endpoint'], 'authorization endpoint');
assert_equal($base . '/oauth/token', $am['token_endpoint'], 'token endpoint');
assert_equal($base . '/oauth/register', $am['registration_endpoint'], 'registration endpoint');
assert_equal(['code'], $am['response_types_supported'], 'response types');
assert_equal(['authorization_code', 'refresh_token'], $am['grant_types_supported'], 'grant types');
assert_equal(['S256'], $am['code_challenge_methods_supported'], 'code challenge methods');
assert_equal(['none'], $am['token_endpoint_auth_methods_supported'], 'token endpoint auth methods');
assert_equal(['sessions:read'], $am['scopes_supported'], 'scopes');

// ---- register -------------------------------------------------------------------------------

echo "Register\n";
$reg = $oauth->register(json_encode(['redirect_uris' => [$redirectUri], 'client_name' => '  My Client  ']), $serverJson);
assert_equal(201, $reg['_http'], 'register 201');
$clientId = $reg['client_id'];
assert_true(is_string($clientId) && strlen($clientId) >= 22, 'client_id is >= 128 bits');
assert_equal(1, preg_match('/^[A-Za-z0-9_-]+$/', $clientId), 'client_id is URL-safe');
assert_equal($now, $reg['client_id_issued_at'], 'client_id_issued_at is now');
assert_equal('My Client', $reg['client_name'], 'client_name stored trimmed');
assert_equal([$redirectUri], $reg['redirect_uris'], 'redirect_uris echoed');
assert_equal(['authorization_code', 'refresh_token'], $reg['grant_types'], 'default grant types');
assert_equal(['code'], $reg['response_types'], 'default response types');
assert_equal('none', $reg['token_endpoint_auth_method'], 'default auth method none');

$regNoName = $oauth->register(json_encode(['redirect_uris' => [$redirectUri]]), $serverJson);
assert_equal(201, $regNoName['_http'], 'register without client_name');
assert_true(!array_key_exists('client_name', $regNoName), 'client_name omitted from response when absent');

$regFull = $oauth->register(json_encode(['redirect_uris' => [$redirectUri], 'client_name' => 'Full', 'token_endpoint_auth_method' => 'none', 'grant_types' => ['authorization_code', 'refresh_token'], 'response_types' => ['code']]), $serverJson);
assert_equal(201, $regFull['_http'], 'explicit valid metadata accepted');

$regSubset = $oauth->register(json_encode(['redirect_uris' => [$redirectUri], 'grant_types' => ['refresh_token']]), $serverJson);
assert_equal(201, $regSubset['_http'], 'grant_types subset accepted');
assert_equal(['authorization_code', 'refresh_token'], $regSubset['grant_types'], 'response still lists the full default grant types');

// content type and size
assert_equal(415, $oauth->register('{}', ['CONTENT_TYPE' => 'text/plain'])['_http'], 'non-JSON content type is 415');
assert_equal(415, $oauth->register('{}', [])['_http'], 'missing content type is 415');
assert_equal(201, $oauth->register(json_encode(['redirect_uris' => [$redirectUri]]), ['CONTENT_TYPE' => 'application/json; charset=utf-8'])['_http'], 'content type with charset allowed');
assert_equal(413, $oauth->register(json_encode(['redirect_uris' => [$redirectUri], 'pad' => str_repeat('a', 9000)]), $serverJson)['_http'], 'body over 8192 bytes is 413');

// malformed / not an object
assert_equal(['_http' => 400, 'error' => 'invalid_client_metadata'], $oauth->register('{nope', $serverJson), 'malformed JSON');
assert_equal(['_http' => 400, 'error' => 'invalid_client_metadata'], $oauth->register('[1,2]', $serverJson), 'JSON list not object');
assert_equal(['_http' => 400, 'error' => 'invalid_client_metadata'], $oauth->register('"str"', $serverJson), 'JSON scalar not object');

// redirect_uris
assert_equal(['_http' => 400, 'error' => 'invalid_redirect_uri'], $oauth->register(json_encode([]), $serverJson), 'missing redirect_uris');
assert_equal(['_http' => 400, 'error' => 'invalid_redirect_uri'], $oauth->register(json_encode(['redirect_uris' => []]), $serverJson), 'empty redirect_uris');
assert_equal(['_http' => 400, 'error' => 'invalid_redirect_uri'], $oauth->register(json_encode(['redirect_uris' => ['https://evil.example/cb']]), $serverJson), 'redirect_uri not allowlisted');
assert_equal(['_http' => 400, 'error' => 'invalid_redirect_uri'], $oauth->register(json_encode(['redirect_uris' => [123]]), $serverJson), 'non-string redirect_uri');

// client metadata
assert_equal(['_http' => 400, 'error' => 'invalid_client_metadata'], $oauth->register(json_encode(['redirect_uris' => [$redirectUri], 'client_name' => str_repeat('a', 201)]), $serverJson), 'client_name over 200');
assert_equal(['_http' => 400, 'error' => 'invalid_client_metadata'], $oauth->register(json_encode(['redirect_uris' => [$redirectUri], 'client_name' => 123]), $serverJson), 'non-string client_name');
assert_equal(['_http' => 400, 'error' => 'invalid_client_metadata'], $oauth->register(json_encode(['redirect_uris' => [$redirectUri], 'token_endpoint_auth_method' => 'client_secret_basic']), $serverJson), 'bad token_endpoint_auth_method');
assert_equal(['_http' => 400, 'error' => 'invalid_client_metadata'], $oauth->register(json_encode(['redirect_uris' => [$redirectUri], 'grant_types' => ['authorization_code', 'password']]), $serverJson), 'grant_types not a subset');
assert_equal(['_http' => 400, 'error' => 'invalid_client_metadata'], $oauth->register(json_encode(['redirect_uris' => [$redirectUri], 'response_types' => ['token']]), $serverJson), 'response_types not a subset');

// second client, registered without a name, for the "other client" cases
$regB = $oauth->register(json_encode(['redirect_uris' => [$redirectUri]]), $serverJson);
$clientIdB = $regB['client_id'];

// ---- register limits ------------------------------------------------------------------------

echo "Register limits\n";
$body = static fn (): string => json_encode(['redirect_uris' => [$redirectUri]]);

putenv('MCP_STATE_DIR=' . $root . '/limits');
$t = 1700000000;
$lo = new OAuthServer(static function () use (&$t): int { return $t; });
$all201 = true;
for ($i = 0; $i < 20; $i++) {
    $all201 = $all201 && $lo->register($body(), $serverJson)['_http'] === 201;
}
assert_true($all201, '20 registrations in the hour all succeed');
assert_equal(['_http' => 429, 'error' => 'temporarily_unavailable'], $lo->register($body(), $serverJson), 'the 21st registration in the hour is 429');
$t += 3601;
assert_equal(201, $lo->register($body(), $serverJson)['_http'], 'after the hour rolls, a registration is allowed again');

putenv('MCP_STATE_DIR=' . $root . '/cap');
$t = 1700000000;
$co = new OAuthServer(static function () use (&$t): int { return $t; });
$all201 = true;
for ($i = 0; $i < 100; $i++) {
    if ($i > 0 && $i % 20 === 0) {
        $t += 3601; // reset the rolling hour every 20 clients
    }
    $all201 = $all201 && $co->register($body(), $serverJson)['_http'] === 201;
}
assert_true($all201, '100 clients can be stored');
$t += 7200; // clear the last batch out of the rolling hour, so only the stored-client cap applies
assert_equal(['_http' => 429, 'error' => 'temporarily_unavailable'], $co->register($body(), $serverJson), 'the 101st client is 429');

putenv('MCP_STATE_DIR=' . $stateDir);

// ---- authorize form -------------------------------------------------------------------------

echo "Authorize form\n";
$verifier = 'verifier-ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-._~';
$challenge = b64url(hash('sha256', $verifier, true));
$query = [
    'client_id' => $clientId,
    'redirect_uri' => $redirectUri,
    'response_type' => 'code',
    'code_challenge_method' => 'S256',
    'code_challenge' => $challenge,
    'state' => 'st1',
];

$form = $oauth->authorize_form($query);
assert_equal(200, $form['_http'], 'authorize form 200');
assert_true(is_string($form['_view']['request_id']) && $form['_view']['request_id'] !== '', 'request_id present');
assert_equal('My Client', $form['_view']['client_name'], 'client_name in view');
assert_equal('client.example', $form['_view']['redirect_host'], 'redirect_host in view');
assert_equal(null, $form['_view']['error'], 'error null in view');
assert_equal('DENY', $form['_headers']['X-Frame-Options'], 'X-Frame-Options DENY');
assert_contains("frame-ancestors 'none'", $form['_headers']['Content-Security-Policy'], 'CSP frame-ancestors none');

$form2 = $oauth->authorize_form(array_diff_key($query, ['state' => 1]));
assert_equal(200, $form2['_http'], 'authorize form without state');
$form3 = $oauth->authorize_form($query + ['resource' => $base . '/mcp/']);
assert_equal(200, $form3['_http'], 'resource with a trailing slash is ignored');
$form4 = $oauth->authorize_form(array_replace($query, ['client_id' => $clientIdB]));
assert_equal(null, $form4['_view']['client_name'], 'client_name null for a nameless client');

// no-redirect errors
assert_equal(['_http' => 400, 'error' => 'invalid_client'], $oauth->authorize_form([]), 'missing client_id');
assert_equal(['_http' => 400, 'error' => 'invalid_client'], $oauth->authorize_form(['client_id' => 'unknown-id']), 'unknown client_id');
assert_equal(['_http' => 400, 'error' => 'invalid_redirect_uri'], $oauth->authorize_form(['client_id' => $clientId]), 'missing redirect_uri');
assert_equal(['_http' => 400, 'error' => 'invalid_redirect_uri'], $oauth->authorize_form(['client_id' => $clientId, 'redirect_uri' => 'https://evil.example/cb']), 'redirect_uri not registered');

// redirecting errors
$r = $oauth->authorize_form(array_replace($query, ['response_type' => 'token']));
assert_equal([302, 'unsupported_response_type'], [$r['_http'], redirect_query($r)['error']], 'response_type != code');
assert_equal('st1', redirect_query($r)['state'], 'state echoed in redirect');
assert_equal($base, redirect_query($r)['iss'], 'iss echoed (url-decoded from location)');

$r = $oauth->authorize_form(array_diff_key($query, ['code_challenge_method' => 1]));
assert_equal([302, 'invalid_request'], [$r['_http'], redirect_query($r)['error']], 'missing code_challenge_method');
$r = $oauth->authorize_form(array_replace($query, ['code_challenge_method' => 'plain']));
assert_equal([302, 'invalid_request'], [$r['_http'], redirect_query($r)['error']], 'plain method is not S256');
$r = $oauth->authorize_form(array_replace($query, ['code_challenge' => 'short']));
assert_equal([302, 'invalid_request'], [$r['_http'], redirect_query($r)['error']], 'code_challenge wrong length');
$r = $oauth->authorize_form(array_replace($query, ['code_challenge' => str_repeat('!', 43)]));
assert_equal([302, 'invalid_request'], [$r['_http'], redirect_query($r)['error']], 'code_challenge bad charset');
$r = $oauth->authorize_form(array_replace($query, ['resource' => 'https://other.example/mcp']));
assert_equal([302, 'invalid_target'], [$r['_http'], redirect_query($r)['error']], 'resource mismatch');

// query-bearing redirect_uri appends with &
$regQ = $oauth->register(json_encode(['redirect_uris' => [$redirectUriQ]]), $serverJson);
$r = $oauth->authorize_form(['client_id' => $regQ['client_id'], 'redirect_uri' => $redirectUriQ, 'response_type' => 'code', 'code_challenge_method' => 'S256', 'code_challenge' => $challenge, 'state' => 'st1', 'resource' => 'https://other/mcp']);
assert_equal('invalid_target', redirect_query($r)['error'], 'error on a query-bearing redirect_uri');
assert_contains($redirectUriQ . '&error=', $r['_location'], '& used because redirect_uri already has ?');

// ---- authorize submit -----------------------------------------------------------------------

echo "Authorize submit\n";
$issueCode = static function () use (&$oauth, $query, $passphrase): string {
    $form = $oauth->authorize_form($query);
    $rid = $form['_view']['request_id'];
    $r = $oauth->authorize_submit(['request_id' => $rid, 'passphrase' => $passphrase, 'decision' => 'approve'], []);

    return redirect_query($r)['code'];
};

$form = $oauth->authorize_form($query);
$rid = $form['_view']['request_id'];
assert_equal(['_http' => 403, 'error' => 'origin_not_allowed'], $oauth->authorize_submit(['request_id' => $rid, 'passphrase' => $passphrase, 'decision' => 'approve'], ['HTTP_ORIGIN' => 'https://evil.example']), 'wrong origin is 403');
assert_equal(['_http' => 400, 'error' => 'invalid_request'], $oauth->authorize_submit(['request_id' => 'nope', 'passphrase' => $passphrase, 'decision' => 'approve'], ['HTTP_ORIGIN' => $base]), 'a matching origin is allowed past the origin check');
assert_equal(['_http' => 400, 'error' => 'invalid_request'], $oauth->authorize_submit(['request_id' => 'nope', 'passphrase' => $passphrase, 'decision' => 'approve'], []), 'unknown request_id');

// deny
$r = $oauth->authorize_submit(['request_id' => $rid, 'passphrase' => '', 'decision' => 'deny'], []);
assert_equal([302, 'access_denied'], [$r['_http'], redirect_query($r)['error']], 'deny redirects with access_denied');
assert_equal('st1', redirect_query($r)['state'], 'deny echoes state');
assert_equal(['_http' => 400, 'error' => 'invalid_request'], $oauth->authorize_submit(['request_id' => $rid, 'passphrase' => $passphrase, 'decision' => 'approve'], []), 'denied request is consumed');

// wrong passphrase
$form = $oauth->authorize_form($query);
$rid = $form['_view']['request_id'];
$r = $oauth->authorize_submit(['request_id' => $rid, 'passphrase' => 'wrong-passphrase', 'decision' => 'approve'], []);
assert_equal(200, $r['_http'], 'wrong passphrase re-renders the form');
assert_equal($rid, $r['_view']['request_id'], 'same request_id re-rendered');
assert_equal('Wrong passphrase', $r['_view']['error'], 'error message');
$r2 = $oauth->authorize_submit(['request_id' => $rid, 'passphrase' => $passphrase, 'decision' => 'approve'], []);
assert_equal(302, $r2['_http'], 'the request stays usable after a wrong passphrase');

// expired request_id
$form = $oauth->authorize_form($query);
$rid = $form['_view']['request_id'];
$now += 601;
assert_equal(['_http' => 400, 'error' => 'invalid_request'], $oauth->authorize_submit(['request_id' => $rid, 'passphrase' => $passphrase, 'decision' => 'approve'], []), 'expired request_id');

// approve -> code
$form = $oauth->authorize_form($query);
$rid = $form['_view']['request_id'];
$r = $oauth->authorize_submit(['request_id' => $rid, 'passphrase' => $passphrase, 'decision' => 'approve'], []);
assert_equal(302, $r['_http'], 'approve redirects');
$code = redirect_query($r)['code'];
assert_true(is_string($code) && $code !== '', 'code in redirect');
assert_equal('st1', redirect_query($r)['state'], 'approve echoes state');
assert_equal($base, redirect_query($r)['iss'], 'approve echoes iss');
assert_equal(['_http' => 400, 'error' => 'invalid_request'], $oauth->authorize_submit(['request_id' => $rid, 'passphrase' => $passphrase, 'decision' => 'approve'], []), 'approved request is consumed');

// ---- lockout --------------------------------------------------------------------------------

echo "Lockout\n";
$now += 901; // clear the single earlier wrong-passphrase failure
$rid = $oauth->authorize_form($query)['_view']['request_id'];
$allWrong = true;
for ($i = 0; $i < 5; $i++) {
    if ($i === 3) {
        // one request allows 3 failed attempts, so the last two failures come from a fresh request
        $rid = $oauth->authorize_form($query)['_view']['request_id'];
    }
    $r = $oauth->authorize_submit(['request_id' => $rid, 'passphrase' => 'wrong-' . $i, 'decision' => 'approve'], []);
    $allWrong = $allWrong && $r['_http'] === 200 && ($r['_view']['error'] ?? null) === 'Wrong passphrase';
}
assert_true($allWrong, 'five wrong passphrases are counted');
assert_equal(['_http' => 429, 'error' => 'temporarily_unavailable'], $oauth->authorize_submit(['request_id' => $rid, 'passphrase' => $passphrase, 'decision' => 'approve'], []), 'locked out: the passphrase is not checked');
$now += 901;
assert_equal(302, $oauth->authorize_submit(['request_id' => $oauth->authorize_form($query)['_view']['request_id'], 'passphrase' => $passphrase, 'decision' => 'approve'], [])['_http'], 'the lockout clears after 900s');

// ---- token: content type and grant_type ------------------------------------------------------

echo "Token\n";
$r = $oauth->token(['grant_type' => 'authorization_code'], ['CONTENT_TYPE' => 'application/json']);
assert_equal(400, $r['_http'], 'token non-form content type is 400');
assert_equal('invalid_request', $r['error'], 'error code');
assert_equal('no-store', $r['_headers']['Cache-Control'], 'Cache-Control no-store');
assert_equal('no-cache', $r['_headers']['Pragma'], 'Pragma no-cache');
$r = $oauth->token(['grant_type' => 'authorization_code'], []);
assert_equal([400, 'invalid_request'], [$r['_http'], $r['error']], 'missing content type');
$r = $oauth->token([], $serverForm);
assert_equal([400, 'invalid_request'], [$r['_http'], $r['error']], 'missing grant_type');
$r = $oauth->token(['grant_type' => 'client_credentials'], $serverForm);
assert_equal([400, 'unsupported_grant_type'], [$r['_http'], $r['error']], 'unsupported grant_type');

// ---- token: authorization_code --------------------------------------------------------------

$exchange = static function (string $code, string $client = '') use (&$oauth, $serverForm, $redirectUri, $clientId, $verifier): array {
    return $oauth->token(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $redirectUri, 'client_id' => $client === '' ? $clientId : $client, 'code_verifier' => $verifier], $serverForm);
};

$tok = $exchange($issueCode());
assert_equal(200, $tok['_http'], 'token exchange 200');
assert_true(is_string($tok['access_token']) && $tok['access_token'] !== '', 'access_token present');
assert_equal('Bearer', $tok['token_type'], 'token_type Bearer');
assert_equal(300, $tok['expires_in'], 'expires_in is the access ttl');
assert_true(is_string($tok['refresh_token']) && $tok['refresh_token'] !== '', 'refresh_token present');
assert_equal('sessions:read', $tok['scope'], 'scope');
assert_equal('no-store', $tok['_headers']['Cache-Control'], 'token Cache-Control');
assert_equal('no-cache', $tok['_headers']['Pragma'], 'token Pragma');
$accessToken = $tok['access_token'];
$refreshToken = $tok['refresh_token'];

// error cases
$r = $oauth->token(['grant_type' => 'authorization_code', 'code' => $issueCode(), 'redirect_uri' => $redirectUri, 'client_id' => 'unknown-client', 'code_verifier' => $verifier], $serverForm);
assert_equal([401, 'invalid_client'], [$r['_http'], $r['error']], 'unknown client is 401');
$r = $oauth->token(['grant_type' => 'authorization_code', 'code' => $issueCode(), 'redirect_uri' => $redirectUri2, 'client_id' => $clientId, 'code_verifier' => $verifier], $serverForm);
assert_equal([400, 'invalid_grant'], [$r['_http'], $r['error']], 'other redirect_uri');
$r = $oauth->token(['grant_type' => 'authorization_code', 'code' => $issueCode(), 'redirect_uri' => $redirectUri, 'client_id' => $clientId, 'code_verifier' => 'a-different-verifier-that-does-not-match-xxxxx'], $serverForm);
assert_equal([400, 'invalid_grant'], [$r['_http'], $r['error']], 'wrong verifier');
$r = $oauth->token(['grant_type' => 'authorization_code', 'code' => $issueCode(), 'redirect_uri' => $redirectUri, 'client_id' => $clientIdB, 'code_verifier' => $verifier], $serverForm);
assert_equal([400, 'invalid_grant'], [$r['_http'], $r['error']], 'code issued to another client');
$r = $oauth->token(['grant_type' => 'authorization_code', 'code' => $issueCode(), 'redirect_uri' => $redirectUri, 'client_id' => $clientId, 'code_verifier' => $verifier, 'resource' => 'https://other.example/mcp'], $serverForm);
assert_equal([400, 'invalid_target'], [$r['_http'], $r['error']], 'resource mismatch');
$r = $oauth->token(['grant_type' => 'authorization_code', 'code' => $issueCode(), 'redirect_uri' => $redirectUri, 'client_id' => $clientId], $serverForm);
assert_equal([400, 'invalid_request'], [$r['_http'], $r['error']], 'missing code_verifier');

// expired code
$codeExp = $issueCode();
$now += 61;
$r = $exchange($codeExp);
assert_equal([400, 'invalid_grant'], [$r['_http'], $r['error']], 'expired code');

// code reuse revokes every token from that code
$codeReuse = $issueCode();
$tokA = $exchange($codeReuse);
assert_equal(200, $tokA['_http'], 'first use succeeds');
$reuse = $exchange($codeReuse);
assert_equal([400, 'invalid_grant'], [$reuse['_http'], $reuse['error']], 'code reuse');
assert_equal(null, $oauth->authenticate('Bearer ' . $tokA['access_token']), 'access token from a reused code is revoked');
$r = $oauth->token(['grant_type' => 'refresh_token', 'refresh_token' => $tokA['refresh_token'], 'client_id' => $clientId], $serverForm);
assert_equal([400, 'invalid_grant'], [$r['_http'], $r['error']], 'refresh token from a reused code is revoked');

// ---- token: refresh_token --------------------------------------------------------------------

echo "Refresh\n";
$refresh = static function (string $refreshToken, string $client = '') use (&$oauth, $serverForm, $clientId): array {
    return $oauth->token(['grant_type' => 'refresh_token', 'refresh_token' => $refreshToken, 'client_id' => $client === '' ? $clientId : $client], $serverForm);
};

$codeR = $issueCode();
$tok1 = $exchange($codeR);
$access1 = $tok1['access_token'];
$refresh1 = $tok1['refresh_token'];

$tok2 = $refresh($refresh1);
assert_equal(200, $tok2['_http'], 'refresh succeeds');
assert_true($tok2['access_token'] !== $access1, 'new access token issued');
assert_true($tok2['refresh_token'] !== $refresh1, 'refresh token rotated');
assert_equal('sessions:read', $tok2['scope'], 'refresh scope');
$access2 = $tok2['access_token'];
$refresh2 = $tok2['refresh_token'];

assert_true($oauth->authenticate('Bearer ' . $access1) !== null, 'access1 still live after rotation');
assert_true($oauth->authenticate('Bearer ' . $access2) !== null, 'access2 live after rotation');
$r = $refresh($refresh1);
assert_equal([400, 'invalid_grant'], [$r['_http'], $r['error']], 'presenting the already-rotated token is dead');
assert_equal(null, $oauth->authenticate('Bearer ' . $access1), 'presenting the rotated token revokes access1');
assert_equal(null, $oauth->authenticate('Bearer ' . $access2), 'presenting the rotated token revokes access2');
$r = $refresh($refresh2);
assert_equal([400, 'invalid_grant'], [$r['_http'], $r['error']], 'the whole family is revoked');

// refresh error cases
$r = $refresh('unknown-refresh-token');
assert_equal([400, 'invalid_grant'], [$r['_http'], $r['error']], 'unknown refresh token');
$tokE = $exchange($issueCode());
$r = $refresh($tokE['refresh_token'], $clientIdB);
assert_equal([400, 'invalid_grant'], [$r['_http'], $r['error']], 'refresh with another client');

// expired refresh token
$tokX = $exchange($issueCode());
$now += 3601;
$r = $refresh($tokX['refresh_token']);
assert_equal([400, 'invalid_grant'], [$r['_http'], $r['error']], 'expired refresh token');

// ---- authenticate ---------------------------------------------------------------------------

echo "Authenticate\n";
$tokAuth = $exchange($issueCode());
$accessAuth = $tokAuth['access_token'];
$refreshAuth = $tokAuth['refresh_token'];

assert_equal(['client_id' => $clientId, 'scope' => 'sessions:read'], $oauth->authenticate('Bearer ' . $accessAuth), 'valid bearer authenticates');
assert_equal(['client_id' => $clientId, 'scope' => 'sessions:read'], $oauth->authenticate('bearer ' . $accessAuth), 'scheme is case-insensitive');
assert_equal(null, $oauth->authenticate('Bearer not-a-token'), 'unknown token is null');
assert_equal(null, $oauth->authenticate('Basic ' . $accessAuth), 'non-bearer scheme is null');
assert_equal(null, $oauth->authenticate($accessAuth), 'missing Bearer is null');
assert_equal(null, $oauth->authenticate(''), 'empty header is null');
assert_equal(null, $oauth->authenticate(null), 'null header is null');
assert_equal(null, $oauth->authenticate('Bearer ' . $refreshAuth), 'a refresh token is not a valid access token');

$now += 301;
assert_equal(null, $oauth->authenticate('Bearer ' . $accessAuth), 'expired access token is null');

// ---- only hashes stored ---------------------------------------------------------------------

echo "Only hashes stored\n";
$form = $oauth->authorize_form($query);
$ridHash = $form['_view']['request_id'];
$r = $oauth->authorize_submit(['request_id' => $ridHash, 'passphrase' => $passphrase, 'decision' => 'approve'], []);
$codeHash = redirect_query($r)['code'];
$tokHash = $exchange($codeHash);
$accessHash = $tokHash['access_token'];
$refreshHash = $tokHash['refresh_token'];

$db = $stateDir . '/mcp.sqlite';
assert_true(file_exists($db), 'mcp.sqlite created');
assert_equal(0600, fileperms($db) & 0777, 'mcp.sqlite is 0600');
assert_equal(0700, fileperms($stateDir) & 0777, 'state dir is 0700');

$pdo = new PDO('sqlite:' . $db);
$tables = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
assert_true(count($tables) > 0, 'tables exist');
$dump = '';
foreach ($tables as $table) {
    foreach ($pdo->query('SELECT * FROM "' . $table . '"') as $row) {
        $dump .= implode('|', array_map('strval', $row)) . "\n";
    }
}
foreach (['code' => $codeHash, 'access_token' => $accessHash, 'refresh_token' => $refreshHash, 'request_id' => $ridHash, 'passphrase' => $passphrase] as $label => $plain) {
    assert_true(!str_contains($dump, $plain), "{$label} plaintext is never stored");
}
assert_contains(hash('sha256', $codeHash), $dump, 'code stored as sha256');
assert_contains(hash('sha256', $accessHash), $dump, 'access token stored as sha256');
assert_contains(hash('sha256', $refreshHash), $dump, 'refresh token stored as sha256');
assert_contains(hash('sha256', $ridHash), $dump, 'request id stored as sha256');

test_exit();
