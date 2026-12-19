<?php

declare(strict_types=1);

/**
 * OAuthServer::authorize_submit() passphrase lockout (App\Mcp\OAuthServer + OAuthStore), observed only
 * through authorize_form() and authorize_submit(). Covers: the global cap of 5 failed passphrase checks
 * per 900 s holding across truly concurrent processes (pcntl_fork on one shared state dir, bcrypt cost
 * 10, a start barrier), a refused submission never checking the passphrase, the per-request cap of 3
 * failed attempts (including concurrent submits for one request), a success not counting toward the cap,
 * a non-approve decision counting as a failure, deny reserving nothing (but still getting 429 during a
 * lockout), the lockout clearing after the window, and an mcp.sqlite created by the older code
 * (auth_requests without an attempts column) upgrading in place. Time is injected; the state lives in a
 * fresh temp dir removed by the parent on shutdown (children end with SIGKILL so they never clean up).
 * No network, host agent or paid call. The fail-closed-on-crash case is not tested: it cannot be
 * triggered without reaching into internals.
 */

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/lib/assert.php';

use App\Mcp\OAuthServer;

if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
    fwrite(STDOUT, "SKIP: pcntl/posix not available\n");
    exit(0);
}

function b64url_l(string $bytes): string
{
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

// ---- fixtures -------------------------------------------------------------------------------

$passphrase = 'the-correct-passphrase';
$passHash = password_hash($passphrase, PASSWORD_BCRYPT, ['cost' => 10]);
$base = 'https://sessioneer.example';
$redirectUri = 'https://client.example/callback';
$challenge = b64url_l(hash('sha256', 'verifier-ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-._~', true));

$root = sys_get_temp_dir() . '/sessioneer-test-mcp-lockout-' . getmypid();
mkdir($root, 0700, true);
$parentPid = getmypid();
register_shutdown_function(static function () use ($root, $parentPid): void {
    if (getmypid() === $parentPid) {
        exec('rm -rf ' . escapeshellarg($root));
    }
});

$now = 1700000000;
$clock = static function () use (&$now): int { return $now; };

putenv('MCP_ENABLED=1');
putenv('MCP_PUBLIC_BASE_URL=' . $base);
putenv('MCP_AUTHORIZE_PASSPHRASE_HASH=' . $passHash);
putenv('MCP_ALLOWED_REDIRECT_URIS=' . $redirectUri);
putenv('MCP_RATE_LIMIT=600');
putenv('QUICK_PROMPT_STATE_DIR');

$dirCount = 0;
/** Point the environment at a fresh state dir and return its path. */
$freshDir = static function () use ($root, &$dirCount): string {
    $dir = $root . '/s' . (++$dirCount);
    putenv('MCP_STATE_DIR=' . $dir);
    return $dir;
};

$queryFor = static fn (string $clientId): array => [
    'client_id' => $clientId,
    'redirect_uri' => $redirectUri,
    'response_type' => 'code',
    'code_challenge_method' => 'S256',
    'code_challenge' => $challenge,
    'state' => 'st',
];

/** Register a client against the current MCP_STATE_DIR and return its client_id. */
$registerClient = static function () use ($clock, $redirectUri): string {
    $oauth = new OAuthServer($clock);
    $reg = $oauth->register(json_encode(['redirect_uris' => [$redirectUri]]), ['CONTENT_TYPE' => 'application/json']);
    if ($reg['_http'] !== 201) {
        throw new RuntimeException('fixture: client registration failed');
    }
    return $reg['client_id'];
};

/** Open $n fresh authorize requests and return their request ids (the server is released on return). */
$openRequests = static function (string $clientId, int $n) use ($clock, $queryFor): array {
    $oauth = new OAuthServer($clock);
    $ids = [];
    for ($i = 0; $i < $n; $i++) {
        $form = $oauth->authorize_form($queryFor($clientId));
        if ($form['_http'] !== 200) {
            throw new RuntimeException('fixture: authorize form failed');
        }
        $ids[] = $form['_view']['request_id'];
    }
    return $ids;
};

$submit = static function (OAuthServer $oauth, string $rid, string $pass, string $decision = 'approve'): array {
    return $oauth->authorize_submit(['request_id' => $rid, 'passphrase' => $pass, 'decision' => $decision], []);
};

$isWrong = static fn (array $r): bool => $r['_http'] === 200 && ($r['_view']['error'] ?? null) === 'Wrong passphrase';
$locked = ['_http' => 429, 'error' => 'temporarily_unavailable'];
$invalid = ['_http' => 400, 'error' => 'invalid_request'];

/**
 * Fork one child per $jobs entry [request_id, passphrase]; all start at the same moment (barrier file)
 * and each returns its authorize_submit() result. Children die with SIGKILL so no shutdown code runs.
 */
$runConcurrent = static function (array $jobs, string $dir) use ($clock, $root): array {
    $go = $root . '/go-' . bin2hex(random_bytes(4));
    $pids = [];
    foreach ($jobs as $i => [$rid, $pass]) {
        $pid = pcntl_fork();
        if ($pid === -1) {
            throw new RuntimeException('fork failed');
        }
        if ($pid === 0) {
            try {
                $oauth = new OAuthServer($clock);
                file_put_contents($go . '.ready' . $i, '1');
                while (!file_exists($go)) {
                    clearstatcache(true, $go);
                    usleep(100);
                }
                $out = $oauth->authorize_submit(['request_id' => $rid, 'passphrase' => $pass, 'decision' => 'approve'], []);
            } catch (Throwable $e) {
                $out = ['_http' => 0, 'exception' => get_class($e) . ': ' . $e->getMessage()];
            }
            file_put_contents($go . '.out' . $i, json_encode($out));
            posix_kill(getmypid(), SIGKILL);
            exit(1);
        }
        $pids[$i] = $pid;
    }
    $deadline = microtime(true) + 20;
    while (microtime(true) < $deadline) {
        $ready = 0;
        foreach ($jobs as $i => $_) {
            $ready += file_exists($go . '.ready' . $i) ? 1 : 0;
        }
        if ($ready === count($jobs)) {
            break;
        }
        usleep(1000);
    }
    file_put_contents($go, '1');
    $results = [];
    foreach ($pids as $i => $pid) {
        pcntl_waitpid($pid, $status);
        $raw = @file_get_contents($go . '.out' . $i);
        $results[$i] = $raw === false ? ['_http' => 0, 'exception' => 'no result'] : json_decode($raw, true);
    }
    return $results;
};

// ---- (a) global cap under concurrency -------------------------------------------------------

echo "Concurrent submissions share one global cap\n";
$dir = $freshDir();
$cid = $registerClient();
$rids = $openRequests($cid, 10);
gc_collect_cycles();
$results = $runConcurrent(array_map(static fn (string $rid): array => [$rid, 'wrong-passphrase'], $rids), $dir);
$exceptions = array_filter($results, static fn (array $r): bool => isset($r['exception']));
assert_equal([], array_values($exceptions), 'no child threw');
$wrong = count(array_filter($results, $isWrong));
$refused = count(array_filter($results, static fn (array $r): bool => $r === ['_http' => 429, 'error' => 'temporarily_unavailable']));
assert_true($wrong <= 5, "at most 5 of 10 simultaneous wrong passphrases are checked (got {$wrong})");
assert_equal(5, $wrong, 'exactly 5 are checked: every reservation stays a failure');
assert_equal(10 - $wrong, $refused, 'every other simultaneous submission is 429');

$oauth = new OAuthServer($clock);
$fresh = $oauth->authorize_form($queryFor($cid))['_view']['request_id'];
assert_equal($locked, $submit($oauth, $fresh, $passphrase), 'after the burst a correct passphrase is refused with 429');
$now += 901;
$fresh = $oauth->authorize_form($queryFor($cid))['_view']['request_id'];
$r = $submit($oauth, $fresh, $passphrase);
assert_equal(302, $r['_http'], 'the lockout clears after the 900 s window');
unset($oauth);

// ---- (b) per-request cap --------------------------------------------------------------------

echo "Per-request cap\n";
$now = 1700100000;
$dir = $freshDir();
$cid = $registerClient();
$oauth = new OAuthServer($clock);
$rid = $oauth->authorize_form($queryFor($cid))['_view']['request_id'];
assert_true($isWrong($submit($oauth, $rid, 'bad-1')), 'first wrong attempt is the 200 form');
assert_true($isWrong($submit($oauth, $rid, 'bad-2')), 'second wrong attempt is the 200 form');
assert_true($isWrong($submit($oauth, $rid, 'bad-3')), 'third wrong attempt is still the 200 form');
assert_equal($invalid, $submit($oauth, $rid, $passphrase), 'a 4th submit with the right passphrase is 400 invalid_request');
assert_equal($invalid, $submit($oauth, $rid, 'bad-4'), 'a 4th wrong submit is 400 invalid_request');
$other = $oauth->authorize_form($queryFor($cid))['_view']['request_id'];
$r = $submit($oauth, $other, $passphrase);
assert_equal(302, $r['_http'], 'a fresh request still works under the global cap');
parse_str(parse_url($r['_location'], PHP_URL_QUERY) ?? '', $q);
assert_true(isset($q['code']) && $q['code'] !== '', 'the fresh request gets an authorization code');
unset($oauth);

echo "Per-request cap holds for concurrent submits of one request\n";
$now = 1700200000;
$dir = $freshDir();
$cid = $registerClient();
[$one] = $openRequests($cid, 1);
gc_collect_cycles();
$results = $runConcurrent(array_map(static fn (int $i): array => [$one, 'wrong-' . $i], range(1, 6)), $dir);
$exceptions = array_filter($results, static fn (array $r): bool => isset($r['exception']));
assert_equal([], array_values($exceptions), 'no child threw');
$wrong = count(array_filter($results, $isWrong));
assert_true($wrong <= 3, "at most 3 concurrent attempts on one request are checked (got {$wrong})");
assert_equal(3, $wrong, 'exactly 3 are checked');
$bad = count(array_filter($results, static fn (array $r): bool => $r === ['_http' => 400, 'error' => 'invalid_request']));
assert_equal(6 - $wrong, $bad, 'the others get 400 invalid_request');
$oauth = new OAuthServer($clock);
assert_equal($invalid, $submit($oauth, $one, $passphrase), 'the request is then used: right passphrase is 400');
unset($oauth);

// ---- global cap, sequential -----------------------------------------------------------------

echo "Global cap\n";
$now = 1700300000;
$dir = $freshDir();
$cid = $registerClient();
$rids = $openRequests($cid, 7);
$oauth = new OAuthServer($clock);
$all = true;
for ($i = 0; $i < 5; $i++) {
    $all = $all && $isWrong($submit($oauth, $rids[$i], 'wrong-' . $i));
}
assert_true($all, 'five wrong passphrases are checked');
assert_equal($locked, $submit($oauth, $rids[5], 'wrong-6'), 'the sixth wrong passphrase is 429');
assert_equal($locked, $submit($oauth, $rids[6], $passphrase), 'a correct passphrase is refused at the cap too');
$now += 400;
assert_equal($locked, $submit($oauth, $rids[6], $passphrase), 'still locked inside the 900 s window');
$now += 501;
$later = $oauth->authorize_form($queryFor($cid))['_view']['request_id'];
assert_equal(302, $submit($oauth, $later, $passphrase)['_http'], 'unlocked after the window');
unset($oauth);

// ---- (c) a success does not count -----------------------------------------------------------

echo "A success frees its reservation\n";
$now = 1700400000;
$dir = $freshDir();
$cid = $registerClient();
[$a, $b, $c, $d, $e] = $openRequests($cid, 5);
$oauth = new OAuthServer($clock);
$ok = $isWrong($submit($oauth, $a, 'x1')) && $isWrong($submit($oauth, $a, 'x2')) && $isWrong($submit($oauth, $a, 'x3'))
    && $isWrong($submit($oauth, $b, 'x4'));
assert_true($ok, 'four failures recorded (three on one request, one on another)');
assert_equal(302, $submit($oauth, $c, $passphrase)['_http'], 'a correct approval at 4 failures succeeds');
assert_true($isWrong($submit($oauth, $d, 'x5')), 'the success did not count: one more failure is still the 200 form, not 429');
assert_equal($locked, $submit($oauth, $e, 'x6'), 'exactly five failures stand: the next submission is 429');
unset($oauth);

echo "A non-approve decision stays a failure\n";
$now = 1700500000;
$dir = $freshDir();
$cid = $registerClient();
$rids = $openRequests($cid, 6);
$oauth = new OAuthServer($clock);
$all = true;
for ($i = 0; $i < 5; $i++) {
    $all = $all && $isWrong($submit($oauth, $rids[$i], $passphrase, 'maybe'));
}
assert_true($all, 'five submissions with a right passphrase but decision != approve show Wrong passphrase');
assert_equal($locked, $submit($oauth, $rids[5], $passphrase), 'and they counted toward the cap');
unset($oauth);

// ---- (d) deny reserves nothing --------------------------------------------------------------

echo "Deny\n";
$now = 1700600000;
$dir = $freshDir();
$cid = $registerClient();
$rids = $openRequests($cid, 20);
$oauth = new OAuthServer($clock);
$allDenied = true;
for ($i = 0; $i < 8; $i++) {
    $r = $submit($oauth, $rids[$i], '', 'deny');
    parse_str(parse_url($r['_location'] ?? '', PHP_URL_QUERY) ?? '', $q);
    $allDenied = $allDenied && $r['_http'] === 302 && ($q['error'] ?? null) === 'access_denied';
}
assert_true($allDenied, 'eight denies all redirect with access_denied');
$all = true;
for ($i = 8; $i < 13; $i++) {
    $all = $all && $isWrong($submit($oauth, $rids[$i], 'wrong-' . $i));
}
assert_true($all, 'after eight denies five wrong passphrases are still all checked');
assert_equal($locked, $submit($oauth, $rids[13], 'wrong'), 'the sixth failure is 429');
assert_equal($locked, $submit($oauth, $rids[14], '', 'deny'), 'during a lockout a deny is 429 too');
$now += 901;
$later = $oauth->authorize_form($queryFor($cid))['_view']['request_id'];
$r = $submit($oauth, $later, '', 'deny');
parse_str(parse_url($r['_location'] ?? '', PHP_URL_QUERY) ?? '', $q);
assert_true($r['_http'] === 302 && ($q['error'] ?? null) === 'access_denied', 'a deny works again after the window');
unset($oauth);

// ---- (e) existing database upgrades ---------------------------------------------------------

echo "Upgrade of an mcp.sqlite from the older code\n";
$now = 1700700000;
$dir = $freshDir();
mkdir($dir, 0700, true);
$old = new PDO('sqlite:' . $dir . '/mcp.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$old->exec('PRAGMA journal_mode=WAL');
$old->exec('CREATE TABLE clients (client_id TEXT PRIMARY KEY, client_name TEXT, redirect_uris TEXT NOT NULL, issued_at INTEGER NOT NULL)');
$old->exec('CREATE TABLE auth_requests (request_id_hash TEXT PRIMARY KEY, client_id TEXT NOT NULL, redirect_uri TEXT NOT NULL, code_challenge TEXT NOT NULL, state TEXT, resource TEXT, expires_at INTEGER NOT NULL, used INTEGER NOT NULL DEFAULT 0)');
$old->exec('CREATE TABLE failures (at INTEGER NOT NULL)');
$old->prepare('INSERT INTO clients (client_id, client_name, redirect_uris, issued_at) VALUES (?, ?, ?, ?)')
    ->execute(['legacy-client', 'Legacy', json_encode([$redirectUri]), $now - 10]);
$legacyRid = 'legacy-request-id-0123456789';
$old->prepare('INSERT INTO auth_requests (request_id_hash, client_id, redirect_uri, code_challenge, state, resource, expires_at, used) VALUES (?, ?, ?, ?, ?, ?, ?, 0)')
    ->execute([hash('sha256', $legacyRid), 'legacy-client', $redirectUri, $challenge, 'st', null, $now + 600]);
$old->exec('INSERT INTO failures (at) VALUES (' . ($now - 5) . ')');
$cols = array_column($old->query('PRAGMA table_info(auth_requests)')->fetchAll(PDO::FETCH_ASSOC), 'name');
assert_true(!in_array('attempts', $cols, true), 'fixture: the old auth_requests has no attempts column');
unset($old);

$oauth = new OAuthServer($clock);
$form = $oauth->authorize_form($queryFor('legacy-client'));
assert_equal(200, $form['_http'], 'the authorize form works on the old database');
$new = $form['_view']['request_id'];
assert_true($isWrong($submit($oauth, $legacyRid, 'bad-1')), 'a request stored by the old code accepts a first wrong attempt');
assert_true($isWrong($submit($oauth, $legacyRid, 'bad-2')), 'and a second');
assert_true($isWrong($submit($oauth, $legacyRid, 'bad-3')), 'and a third');
assert_equal($invalid, $submit($oauth, $legacyRid, $passphrase), 'the per-request cap then applies to it');
$r = $submit($oauth, $new, $passphrase);
assert_equal(302, $r['_http'], 'a new request on the upgraded database can be approved');
unset($oauth);
$chk = new PDO('sqlite:' . $dir . '/mcp.sqlite');
$cols = array_column($chk->query('PRAGMA table_info(auth_requests)')->fetchAll(PDO::FETCH_ASSOC), 'name');
assert_true(in_array('attempts', $cols, true), 'the attempts column was added');
unset($chk);

test_exit();
