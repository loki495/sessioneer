<?php

declare(strict_types=1);

/**
 * MCP write tools, OAuth half (App\Mcp\McpConfig + OAuthServer): the MCP_WRITE_ENABLED gate
 * (exactly "1" and MCP enabled, re-read on every call), the sessions:write scope in discovery,
 * the consent decision bound to the code (grant_write exactly "1" AND the gate on at submit time),
 * the token response scope, refresh keeping but never adding sessions:write, authenticate()
 * returning the granted scope, and token rows written by the pre-write schema reading as
 * sessions:read only. Time and state are injected: no network, no host agent, and every SQLite
 * file lives in a fresh temp dir removed on shutdown.
 */

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/lib/assert.php';

use App\Mcp\McpConfig;
use App\Mcp\OAuthServer;

function b64url(string $bytes): string
{
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

function redirect_query(array $r): array
{
    parse_str(parse_url((string)($r['_location'] ?? ''), PHP_URL_QUERY) ?? '', $out);

    return $out;
}

// ---- fixtures -------------------------------------------------------------------------------

$passphrase = 'the-correct-passphrase';
$passHash = password_hash($passphrase, PASSWORD_BCRYPT, ['cost' => 4]);
$base = 'https://sessioneer.example';
$redirectUri = 'https://client.example/callback';

$root = sys_get_temp_dir() . '/sessioneer-test-mcp-write-oauth-' . getmypid();
$stateDir = $root . '/state';
if (!str_starts_with($stateDir, sys_get_temp_dir() . '/')) {
    fwrite(STDERR, "REFUSING TO RUN: the MCP state dir is not under the temp dir.\n");
    exit(1);
}
mkdir($root, 0700, true);
register_shutdown_function(static function () use ($root): void { exec('rm -rf ' . escapeshellarg($root)); });

$read = 'sessions:read';
$write = 'sessions:read sessions:write';

$env = static function (string $writeValue = '1', ?string $dir = null) use ($base, $passHash, $redirectUri, $stateDir): void {
    putenv('MCP_ENABLED=1');
    putenv('MCP_PUBLIC_BASE_URL=' . $base);
    putenv('MCP_AUTHORIZE_PASSPHRASE_HASH=' . $passHash);
    putenv('MCP_ALLOWED_REDIRECT_URIS=' . $redirectUri);
    putenv('MCP_STATE_DIR=' . ($dir ?? $stateDir));
    putenv('MCP_ACCESS_TOKEN_TTL=300');
    putenv('MCP_REFRESH_TOKEN_TTL=3600');
    putenv('MCP_RATE_LIMIT=600');
    putenv('QUICK_PROMPT_STATE_DIR');
    putenv('SESSIONEER_DEBUG');
    putenv('MCP_WRITE_ENABLED=' . $writeValue);
};
$gate = static function (?string $value): void {
    putenv($value === null ? 'MCP_WRITE_ENABLED' : 'MCP_WRITE_ENABLED=' . $value);
};
$env();

$now = 1700000000;
$oauth = new OAuthServer(static function () use (&$now): int { return $now; });
$serverJson = ['CONTENT_TYPE' => 'application/json'];
$serverForm = ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'];

$verifier = 'verifier-ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-._~';
$challenge = b64url(hash('sha256', $verifier, true));

$reg = $oauth->register((string)json_encode(['redirect_uris' => [$redirectUri], 'client_name' => 'Writer']), $serverJson);
$clientId = (string)($reg['client_id'] ?? '');
if ($clientId === '') {
    fwrite(STDERR, "precondition: client registration failed: " . json_encode($reg) . "\n");
    exit(1);
}

$query = [
    'client_id' => $clientId,
    'redirect_uri' => $redirectUri,
    'response_type' => 'code',
    'code_challenge_method' => 'S256',
    'code_challenge' => $challenge,
    'state' => 'st1',
];

/**
 * One consent: render the form (with optional extra query and gate), switch the gate for the
 * submit, approve with the optional grant_write value, return the code ('' on failure).
 *
 * @param array<string, mixed> $extraQuery
 */
$issueCode = static function (mixed $grantWrite, ?string $gateAtForm = '1', ?string $gateAtSubmit = '1', array $extraQuery = []) use (&$oauth, $query, $passphrase, $gate): string {
    $gate($gateAtForm);
    $form = $oauth->authorize_form($query + $extraQuery);
    $rid = (string)($form['_view']['request_id'] ?? '');
    $gate($gateAtSubmit);
    $post = ['request_id' => $rid, 'passphrase' => $passphrase, 'decision' => 'approve'];
    if ($grantWrite !== null) {
        $post['grant_write'] = $grantWrite;
    }
    $r = $oauth->authorize_submit($post, []);
    $gate('1');

    return (string)(redirect_query($r)['code'] ?? '');
};

/** @param array<string, string> $extra */
$exchange = static function (string $code, array $extra = []) use (&$oauth, $serverForm, $redirectUri, $clientId, $verifier): array {
    return $oauth->token(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $redirectUri, 'client_id' => $clientId, 'code_verifier' => $verifier] + $extra, $serverForm);
};

/** @param array<string, string> $extra */
$refresh = static function (string $refreshToken, array $extra = []) use (&$oauth, $serverForm, $clientId): array {
    return $oauth->token(['grant_type' => 'refresh_token', 'refresh_token' => $refreshToken, 'client_id' => $clientId] + $extra, $serverForm);
};

$scopeOf = static function (?array $identity): mixed {
    return is_array($identity) ? ($identity['scope'] ?? null) : null;
};

// ---- gate -----------------------------------------------------------------------------------

echo "Gate: McpConfig::write_enabled()\n";
$hasMethod = method_exists(McpConfig::class, 'write_enabled');
assert_true($hasMethod, 'McpConfig::write_enabled() exists');
$we = static fn (): mixed => $hasMethod ? McpConfig::write_enabled() : null;

$gate('1');
assert_equal(true, $we(), 'on when MCP_WRITE_ENABLED is exactly 1 and MCP is enabled');
foreach ([[null, 'unset'], ['', 'empty'], ['0', '0'], ['true', 'true'], [' 1', 'leading space'], ['1 ', 'trailing space'], ['yes', 'yes'], ['on', 'on'], ['01', '01'], ['2', '2'], ['TRUE', 'TRUE']] as [$value, $label]) {
    $gate($value);
    assert_equal(false, $we(), "off when MCP_WRITE_ENABLED is {$label}");
}
$gate('1');
putenv('MCP_ENABLED=0');
assert_equal(false, $we(), 'off when MCP itself is disabled, even with MCP_WRITE_ENABLED=1');
putenv('MCP_ENABLED=1');
putenv('MCP_AUTHORIZE_PASSPHRASE_HASH=');
assert_equal(false, $we(), 'off when MCP is not enabled for a missing passphrase hash');
$env();
assert_equal(true, $we(), 're-read on every call: on again');
$gate('0');
assert_equal(false, $we(), 're-read on every call: off');
$gate('1');
assert_equal(true, $we(), 're-read on every call: on once more');

// ---- discovery ------------------------------------------------------------------------------

echo "Discovery: scopes_supported\n";
$gate('1');
assert_equal(['sessions:read', 'sessions:write'], $oauth->protected_resource_metadata()['scopes_supported'] ?? null, 'protected resource metadata lists read and write when the gate is on');
assert_equal(['sessions:read', 'sessions:write'], $oauth->authorization_server_metadata()['scopes_supported'] ?? null, 'authorization server metadata lists read and write when the gate is on');
foreach (['0', null, ' 1', 'true'] as $value) {
    $gate($value);
    $label = $value === null ? 'unset' : "'{$value}'";
    assert_equal(['sessions:read'], $oauth->protected_resource_metadata()['scopes_supported'] ?? null, "protected resource metadata lists only read when the gate is {$label}");
    assert_equal(['sessions:read'], $oauth->authorization_server_metadata()['scopes_supported'] ?? null, "authorization server metadata lists only read when the gate is {$label}");
}
$gate('1');

// ---- authorize form: the scope query parameter never fails the request -----------------------

echo "Authorize form: scope parameter accepted and ignored\n";
foreach (['1', '0'] as $g) {
    $gate($g);
    foreach (['sessions:read', 'sessions:read sessions:write', 'sessions:write', 'bogus', 'sessions:admin openid', ''] as $scope) {
        $form = $oauth->authorize_form($query + ['scope' => $scope]);
        assert_equal(200, $form['_http'] ?? null, "gate {$g}: scope '{$scope}' renders the form (200)");
        assert_true(is_string($form['_view']['request_id'] ?? null) && $form['_view']['request_id'] !== '', "gate {$g}: scope '{$scope}' still yields a request_id");
    }
}
$gate('1');

// ---- consent -> code -> token scope ---------------------------------------------------------

echo "Consent: granted scope\n";
$tokW = $exchange($issueCode('1'));
assert_equal(200, $tokW['_http'] ?? null, 'gate on + grant_write=1: token exchange 200');
assert_equal($write, $tokW['scope'] ?? null, 'gate on + grant_write=1: token scope is read then write');
$accessW = (string)($tokW['access_token'] ?? '');
$refreshW = (string)($tokW['refresh_token'] ?? '');
assert_equal(['client_id' => $clientId, 'scope' => $write], $oauth->authenticate('Bearer ' . $accessW), 'authenticate returns client_id and the granted write scope');

$tokR = $exchange($issueCode(null));
assert_equal($read, $tokR['scope'] ?? null, 'deny 3: gate on, grant_write absent: token scope sessions:read');
assert_equal(['client_id' => $clientId, 'scope' => $read], $oauth->authenticate('Bearer ' . (string)($tokR['access_token'] ?? '')), 'authenticate returns the read scope for a read token');
$accessR = (string)($tokR['access_token'] ?? '');
$refreshR = (string)($tokR['refresh_token'] ?? '');

foreach (['0', 'true', 'on', 'yes', ' 1', '1 ', '', '01', '2'] as $value) {
    $tok = $exchange($issueCode($value));
    assert_equal($read, $tok['scope'] ?? null, "grant_write '{$value}' (not exactly 1) grants only sessions:read");
}
$tok = $exchange($issueCode(['1']));
assert_equal($read, $tok['scope'] ?? null, 'grant_write as an array grants only sessions:read');

$tok = $exchange($issueCode('1', '1', '0'));
assert_equal($read, $tok['scope'] ?? null, 'gate on at form time but off at submit: grant_write=1 grants only sessions:read');
$tok = $exchange($issueCode('1', '0', '0'));
assert_equal($read, $tok['scope'] ?? null, 'deny 2: gate off, grant_write=1 grants only sessions:read');
$tok = $exchange($issueCode('1', null, null));
assert_equal($read, $tok['scope'] ?? null, 'gate unset, grant_write=1 grants only sessions:read');
$tok = $exchange($issueCode('1', '0', '1'));
assert_equal($write, $tok['scope'] ?? null, 'the gate is judged at submit time: off at form, on at submit, grant_write=1 grants write');

$tok = $exchange($issueCode(null, '1', '1', ['scope' => 'sessions:read sessions:write']));
assert_equal($read, $tok['scope'] ?? null, 'a scope query parameter asking for write never grants it without grant_write');
$tok = $exchange($issueCode('1', '1', '1', ['scope' => 'sessions:read']));
assert_equal($write, $tok['scope'] ?? null, 'a scope query parameter asking for read only does not stop grant_write=1');
$tok = $exchange($issueCode('1', '1', '1', ['scope' => 'bogus']));
assert_equal($write, $tok['scope'] ?? null, 'an unknown scope value is ignored');

echo "Consent: the scope is bound to the code\n";
$codeWrite = $issueCode('1');
$codeRead = $issueCode(null);
$tokFromRead = $exchange($codeRead);
$tokFromWrite = $exchange($codeWrite);
assert_equal($read, $tokFromRead['scope'] ?? null, 'the read code, exchanged first, yields read');
assert_equal($write, $tokFromWrite['scope'] ?? null, 'the write code, exchanged second, still yields write');
$tok = $exchange($issueCode(null), ['scope' => 'sessions:read sessions:write']);
assert_equal($read, $tok['scope'] ?? null, 'a scope parameter on the token request never adds write to a read code');
assert_equal($read, $scopeOf($oauth->authenticate('Bearer ' . (string)($tok['access_token'] ?? ''))), 'and the token it issued holds only read');

// ---- refresh --------------------------------------------------------------------------------

echo "Refresh: keeps the scope, never adds write\n";
$r1 = $refresh($refreshW);
assert_equal(200, $r1['_http'] ?? null, 'refresh of a write token succeeds');
assert_equal($write, $r1['scope'] ?? null, 'deny 4: refresh of a write token keeps sessions:write');
assert_equal($write, $scopeOf($oauth->authenticate('Bearer ' . (string)($r1['access_token'] ?? ''))), 'the refreshed write access token holds write');
$r2 = $refresh((string)($r1['refresh_token'] ?? ''));
assert_equal($write, $r2['scope'] ?? null, 'a second rotation still keeps write');

$r3 = $refresh($refreshR);
assert_equal(200, $r3['_http'] ?? null, 'refresh of a read token succeeds');
assert_equal($read, $r3['scope'] ?? null, 'deny 4: refresh of a read token yields sessions:read');
assert_equal($read, $scopeOf($oauth->authenticate('Bearer ' . (string)($r3['access_token'] ?? ''))), 'the refreshed read access token holds only read');
$r4 = $refresh((string)($r3['refresh_token'] ?? ''), ['scope' => 'sessions:read sessions:write']);
assert_equal($read, $r4['scope'] ?? null, 'refresh with a scope parameter asking for write still yields only read');
assert_equal($read, $scopeOf($oauth->authenticate('Bearer ' . (string)($r4['access_token'] ?? ''))), 'and its access token holds only read');

echo "Authenticate: the granted scope, independent of the gate\n";
$tokR2 = $exchange($issueCode(null));
$tokG = $exchange($issueCode('1'));
$gate('0');
assert_equal(['client_id' => $clientId, 'scope' => $write], $oauth->authenticate('Bearer ' . (string)($tokG['access_token'] ?? '')), 'with the gate off, authenticate still reports the granted scope (the gate is applied per request elsewhere)');
$rG = $refresh((string)($tokG['refresh_token'] ?? ''));
assert_equal(200, $rG['_http'] ?? null, 'a write token refreshes with the gate off');
assert_equal($write, $rG['scope'] ?? null, 'the token endpoint reports the stored write scope with the gate off');
assert_equal($write, $scopeOf($oauth->authenticate('Bearer ' . (string)($rG['access_token'] ?? ''))), 'a refresh with the gate off carries the rotated token\'s scope');
$gate('1');
$codeBeforeOff = $issueCode('1');
$gate('0');
$tokOff = $exchange($codeBeforeOff);
assert_equal($write, $tokOff['scope'] ?? null, 'exchanging a write code with the gate off reports the stored write scope');
assert_equal($write, $scopeOf($oauth->authenticate('Bearer ' . (string)($tokOff['access_token'] ?? ''))), 'and authenticate returns the stored write scope');
$rRead = $refresh((string)($tokR2['refresh_token'] ?? ''));
assert_equal($read, $rRead['scope'] ?? null, 'a read token refreshed with the gate off reports sessions:read');
$gate('1');

// ---- tokens written before this change ------------------------------------------------------

echo "Pre-existing token rows without a scope\n";
$legacyDir = $root . '/legacy';
mkdir($legacyDir, 0700, true);
$legacy = new PDO('sqlite:' . $legacyDir . '/mcp.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
// The schema exactly as it was before write support existed.
$legacy->exec('CREATE TABLE IF NOT EXISTS clients (client_id TEXT PRIMARY KEY, client_name TEXT, redirect_uris TEXT NOT NULL, issued_at INTEGER NOT NULL)');
$legacy->exec('CREATE TABLE IF NOT EXISTS auth_requests (request_id_hash TEXT PRIMARY KEY, client_id TEXT NOT NULL, redirect_uri TEXT NOT NULL, code_challenge TEXT NOT NULL, state TEXT, resource TEXT, expires_at INTEGER NOT NULL, used INTEGER NOT NULL DEFAULT 0, attempts INTEGER NOT NULL DEFAULT 0)');
$legacy->exec('CREATE TABLE IF NOT EXISTS codes (id INTEGER PRIMARY KEY AUTOINCREMENT, code_hash TEXT NOT NULL UNIQUE, client_id TEXT NOT NULL, redirect_uri TEXT NOT NULL, code_challenge TEXT NOT NULL, expires_at INTEGER NOT NULL, used INTEGER NOT NULL DEFAULT 0)');
$legacy->exec('CREATE TABLE IF NOT EXISTS tokens (token_hash TEXT PRIMARY KEY, kind TEXT NOT NULL, client_id TEXT NOT NULL, family_id INTEGER NOT NULL, expires_at INTEGER NOT NULL, revoked INTEGER NOT NULL DEFAULT 0, used INTEGER NOT NULL DEFAULT 0)');
$legacy->exec('CREATE TABLE IF NOT EXISTS failures (at INTEGER NOT NULL)');
$legacy->exec('CREATE TABLE IF NOT EXISTS registrations (at INTEGER NOT NULL)');
$legacy->exec('CREATE TABLE IF NOT EXISTS rate (at REAL NOT NULL)');
$legacyClient = 'legacyClientIdABCDEFGHIJ';
$legacyAccess = 'legacy-access-token-0123456789abcdefghijklmnop';
$legacyRefresh = 'legacy-refresh-token-0123456789abcdefghijklmno';
$legacy->prepare('INSERT INTO clients (client_id, client_name, redirect_uris, issued_at) VALUES (?, ?, ?, ?)')->execute([$legacyClient, 'Old connector', json_encode([$redirectUri]), $now]);
$legacy->prepare("INSERT INTO codes (code_hash, client_id, redirect_uri, code_challenge, expires_at, used) VALUES (?, ?, ?, ?, ?, 1)")->execute([hash('sha256', 'legacy-used-code'), $legacyClient, $redirectUri, $challenge, $now + 60]);
$legacy->prepare("INSERT INTO codes (code_hash, client_id, redirect_uri, code_challenge, expires_at, used) VALUES (?, ?, ?, ?, ?, 0)")->execute([hash('sha256', 'legacy-fresh-code'), $legacyClient, $redirectUri, $challenge, $now + 60]);
$stmt = $legacy->prepare('INSERT INTO tokens (token_hash, kind, client_id, family_id, expires_at, revoked, used) VALUES (?, ?, ?, 1, ?, 0, 0)');
$stmt->execute([hash('sha256', $legacyAccess), 'access', $legacyClient, $now + 300]);
$stmt->execute([hash('sha256', $legacyRefresh), 'refresh', $legacyClient, $now + 3600]);
$legacy = null;

$env('1', $legacyDir);
$oauthLegacy = new OAuthServer(static function () use (&$now): int { return $now; });
assert_equal(['client_id' => $legacyClient, 'scope' => $read], $oauthLegacy->authenticate('Bearer ' . $legacyAccess), 'deny 5: a pre-existing access token row is sessions:read only (gate on)');
$rl = $oauthLegacy->token(['grant_type' => 'refresh_token', 'refresh_token' => $legacyRefresh, 'client_id' => $legacyClient], $serverForm);
assert_equal(200, $rl['_http'] ?? null, 'a pre-existing refresh token still rotates');
assert_equal($read, $rl['scope'] ?? null, 'and its rotation yields sessions:read only');
assert_equal(['client_id' => $legacyClient, 'scope' => $read], $oauthLegacy->authenticate('Bearer ' . (string)($rl['access_token'] ?? '')), 'the rotated pair is read-only');
$lc = $oauthLegacy->token(['grant_type' => 'authorization_code', 'code' => 'legacy-fresh-code', 'redirect_uri' => $redirectUri, 'client_id' => $legacyClient, 'code_verifier' => $verifier], $serverForm);
assert_equal(200, $lc['_http'] ?? null, 'a pre-existing unexchanged code still exchanges');
assert_equal($read, $lc['scope'] ?? null, 'a pre-existing code with no stored scope yields sessions:read only');
assert_equal(['client_id' => $legacyClient, 'scope' => $read], $oauthLegacy->authenticate('Bearer ' . (string)($lc['access_token'] ?? '')), 'and its token is read-only');
$env();

test_exit();
