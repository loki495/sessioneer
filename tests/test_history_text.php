<?php

declare(strict_types=1);

/**
 * HostAgent\History\HistoryText::clean() and the three history Config getters
 * (history store step 6).
 *
 * Groups:
 *  - Config getters: defaults, env override, and the fallback for a
 *    non-integer or too-small value (history_tool_output_max_chars < 200,
 *    history_import_max_bytes < 4096).
 *  - clean() shape and counting: full_chars is the length of the ORIGINAL,
 *    multibyte-safe, no marker when the text fits (boundary at maxChars).
 *  - clean() trimming: the exact "\n…[trimmed: N chars]" marker, trimmed true
 *    exactly when the marker is appended, including the case where only the
 *    pre-redaction cut (maxChars + 8192) trips it.
 *  - clean() redaction: real secret shapes never survive, and redaction runs
 *    before the trim so a secret straddling the boundary is never half kept.
 *  - clean() invalid UTF-8 comes out as "[unreadable]".
 *
 * Only pure functions and env; no database, no tmux, no network.
 */

require __DIR__ . '/lib/session_state.php';

use HostAgent\History\HistoryText;
use HostAgent\Services\Config;

state_env('history-text');
putenv('SESSIONEER_DEBUG');

/** @return mixed the call's result, or a marker array when it threw (a missing class shows as failed assertions). */
function guarded(callable $fn): mixed
{
    try {
        return $fn();
    } catch (Throwable $e) {
        return ['<error>' => $e->getMessage()];
    }
}

function clean(string $text, int $max): array
{
    return guarded(static fn () => HistoryText::clean($text, $max));
}

function marker(int $fullChars): string
{
    return "\n\u{2026}[trimmed: {$fullChars} chars]";
}

function cfg(string $getter, ?string $env, string $key): mixed
{
    putenv($env === null ? $key : "{$key}={$env}");

    return guarded(static fn () => Config::$getter());
}

echo "Config: history_sqlite_path\n";
putenv('HISTORY_SQLITE_FILE');
assert_equal(Config::sessioneer_repo_root() . '/host-agent/state/history.sqlite', guarded(static fn () => Config::history_sqlite_path()), 'default is <repo>/host-agent/state/history.sqlite');
putenv('HISTORY_SQLITE_FILE=/tmp/custom-history.sqlite');
assert_equal('/tmp/custom-history.sqlite', guarded(static fn () => Config::history_sqlite_path()), 'HISTORY_SQLITE_FILE overrides the path');
putenv('HISTORY_SQLITE_FILE');

echo "Config: history_tool_output_max_chars\n";
$k = 'HISTORY_TOOL_OUTPUT_MAX_CHARS';
assert_equal(4000, cfg('history_tool_output_max_chars', null, $k), 'default 4000');
assert_equal(5000, cfg('history_tool_output_max_chars', '5000', $k), 'env 5000 is used');
assert_equal(200, cfg('history_tool_output_max_chars', '200', $k), '200 is the smallest accepted value');
assert_equal(4000, cfg('history_tool_output_max_chars', '199', $k), '199 falls back to 4000');
assert_equal(4000, cfg('history_tool_output_max_chars', '0', $k), '0 falls back to 4000');
assert_equal(4000, cfg('history_tool_output_max_chars', '-300', $k), 'negative falls back to 4000');
assert_equal(4000, cfg('history_tool_output_max_chars', 'abc', $k), 'non-numeric falls back to 4000');
assert_equal(4000, cfg('history_tool_output_max_chars', '12.5', $k), 'a decimal falls back to 4000');
assert_equal(4000, cfg('history_tool_output_max_chars', '', $k), 'empty falls back to 4000');
putenv($k);

echo "Config: history_import_max_bytes\n";
$k = 'HISTORY_IMPORT_MAX_BYTES';
assert_equal(8388608, cfg('history_import_max_bytes', null, $k), 'default 8388608');
assert_equal(1000000, cfg('history_import_max_bytes', '1000000', $k), 'env value is used');
assert_equal(4096, cfg('history_import_max_bytes', '4096', $k), '4096 is the smallest accepted value');
assert_equal(8388608, cfg('history_import_max_bytes', '4095', $k), '4095 falls back to the default');
assert_equal(8388608, cfg('history_import_max_bytes', '-1', $k), 'negative falls back to the default');
assert_equal(8388608, cfg('history_import_max_bytes', 'lots', $k), 'non-numeric falls back to the default');
assert_equal(8388608, cfg('history_import_max_bytes', '1e6', $k), 'scientific notation is not an integer');
putenv($k);

echo "HistoryText: constants and shape\n";
assert_equal(50000, guarded(static fn () => HistoryText::TEXT_MAX_CHARS), 'TEXT_MAX_CHARS is 50000');
assert_equal(['text' => 'hello', 'full_chars' => 5, 'trimmed' => false], clean('hello', 200), 'short text is returned unchanged');
assert_equal(['text' => '', 'full_chars' => 0, 'trimmed' => false], clean('', 200), 'empty text stays empty');
$exact = str_repeat('a', 200);
assert_equal(['text' => $exact, 'full_chars' => 200, 'trimmed' => false], clean($exact, 200), 'text of exactly maxChars is not trimmed');
$over = str_repeat('a', 201);
assert_equal(['text' => str_repeat('a', 200) . marker(201), 'full_chars' => 201, 'trimmed' => true], clean($over, 200), 'maxChars + 1 is trimmed with the exact marker');

echo "HistoryText: trimming\n";
assert_equal(['text' => str_repeat('b', 200) . marker(1000), 'full_chars' => 1000, 'trimmed' => true], clean(str_repeat('b', 1000), 200), '1000 chars cut to 200 and marked');
$r = clean(str_repeat('b ', 10000), 200);
assert_equal(['text' => str_repeat('b ', 100) . marker(20000), 'full_chars' => 20000, 'trimmed' => true], $r, 'a text longer than maxChars + 8192 reports its full length in the marker');
assert_true(is_bool($r['trimmed'] ?? null), 'trimmed is a bool');
assert_true(is_int($r['full_chars'] ?? null), 'full_chars is an int');
$r = clean(str_repeat('word ', 1000), 4000);
assert_equal(4000, mb_strlen(substr((string) ($r['text'] ?? ''), 0, strlen((string) ($r['text'] ?? '')) - strlen(marker(5000)))), 'the kept part is exactly maxChars characters');
assert_equal(5000, $r['full_chars'] ?? null, 'full_chars counts the original');

// Redaction shrinks the text below maxChars but the original was cut at maxChars + 8192: still trimmed, marker appended.
$shrunk = 'sk-ant-' . str_repeat('A', 9000);
assert_equal(['text' => '[redacted]', 'full_chars' => 9007, 'trimmed' => false], clean($shrunk, 200), 'when the grown window covers the whole text and the redacted text fits, nothing was cut: no marker, full_chars is the original length');
$justFits = 'sk-ant-' . str_repeat('A', 8192 + 200 - 7);
$r = clean($justFits, 200);
assert_equal(['text' => '[redacted]', 'full_chars' => 8392, 'trimmed' => false], $r, 'an original of exactly maxChars + 8192 that redacts below maxChars is not trimmed');

echo "HistoryText: multibyte\n";
$mb = str_repeat("\u{e9}", 500);
$r = clean($mb, 200);
assert_equal(str_repeat("\u{e9}", 200) . marker(500), $r['text'] ?? null, 'multibyte text is cut by characters, not bytes');
assert_equal(500, $r['full_chars'] ?? null, 'full_chars is the character count');
assert_true(preg_match('//u', (string) ($r['text'] ?? '')) === 1, 'the output is valid UTF-8');
$emoji = str_repeat("\u{1F600} ", 4500);
$r = clean($emoji, 200);
assert_equal(str_repeat("\u{1F600} ", 100) . marker(9000), $r['text'] ?? null, 'four-byte characters beyond the pre-cut survive intact');
assert_equal(['text' => "caf\u{e9} \u{2026}", 'full_chars' => 6, 'trimmed' => false], clean("caf\u{e9} \u{2026}", 200), 'short multibyte text is unchanged');

echo "HistoryText: invalid UTF-8\n";
$r = clean("bad \xff\xfe bytes", 200);
assert_equal('[unreadable]', $r['text'] ?? null, 'invalid UTF-8 comes out as [unreadable]');
assert_equal(false, $r['trimmed'] ?? null, 'unreadable text is not marked trimmed');
$r = clean("\xff" . str_repeat('a', 5000), 200);
assert_equal(true, str_starts_with((string) ($r['text'] ?? ''), '[unreadable]'), 'invalid UTF-8 inside a long text is still unreadable');
assert_true(!str_contains((string) ($r['text'] ?? ''), 'aaaa'), 'none of the unreadable text is kept');

echo "HistoryText: redaction\n";
$secrets = [
    'sk-ant key' => ['use sk-ant-api03-ABCDEF1234567890abcdef now', 'sk-ant-api03'],
    'github token' => ['export ghp_abcdefghij1234567890 done', 'ghp_abcdefghij'],
    'json password' => ['{"password": "hunter2pass", "user": "bob"}', 'hunter2pass'],
    'authorization bearer' => ["Authorization: Bearer abc123def456ghi789\nnext", 'abc123def456ghi789'],
    'env line' => ["DB_PASSWORD=supersecretvalue123\nOTHER=1", 'supersecretvalue123'],
    'api key env' => ['STRIPE_API_KEY=live-abcdef123456', 'live-abcdef123456'],
    'url credentials' => ['clone https://deploy:s3cr3tpass@example.com/repo.git', 's3cr3tpass'],
    'private key' => ["-----BEGIN RSA PRIVATE KEY-----\nMIIBOgIBAAJBAKj34GkxFhD90vcNLYLInFEX6Ppy1tPf9\n-----END RSA PRIVATE KEY-----", 'MIIBOgIBAAJBAKj34'],
];
foreach ($secrets as $label => [$input, $needle]) {
    $r = clean($input, 4000);
    assert_true(!str_contains((string) ($r['text'] ?? ''), $needle), "{$label}: the secret does not appear in the cleaned text");
    assert_true(str_contains((string) ($r['text'] ?? ''), '[redacted]'), "{$label}: the redaction marker is present");
    assert_equal(mb_strlen($input), $r['full_chars'] ?? null, "{$label}: full_chars is the length of the original, not the redacted text");
}
assert_equal('use [redacted] now', clean('use sk-ant-api03-ABCDEF1234567890abcdef now', 200)['text'] ?? null, 'redaction output matches TranscriptRedactor (exact text)');

echo "HistoryText: redact before trim\n";
$token = 'sk-ant-api03-SECRETSECRETSECRET';
// Token starts just before maxChars: redact-then-trim leaves the placeholder, never part of the token.
foreach ([189, 190, 194, 195, 199] as $pad) {
    $input = str_repeat('x', $pad) . ' ' . $token . ' tail text after the token';
    $r = clean($input, 200);
    $text = (string) ($r['text'] ?? '');
    assert_true(!str_contains($text, 'sk-ant'), "token at {$pad}: no 'sk-ant' prefix leaks");
    assert_true(!str_contains($text, 'SECRET'), "token at {$pad}: no token body leaks");
    assert_true(!str_contains($text, 'api03'), "token at {$pad}: no token middle leaks");
    assert_equal(true, $r['trimmed'] ?? null, "token at {$pad}: text is trimmed");
    assert_true(str_starts_with($text, str_repeat('x', $pad) . ' '), "token at {$pad}: the text before the token is kept");
    assert_true(str_ends_with($text, marker(mb_strlen($input))), "token at {$pad}: the marker carries the original length");
}
// Straddle the pre-redaction cut (maxChars + 8192) as well.
$cutAt = 200 + 8192;
$input = str_repeat('y', $cutAt - 10) . ' ' . $token . ' tail';
$r = clean($input, 200);
assert_true(!str_contains((string) ($r['text'] ?? ''), 'SECRET') && !str_contains((string) ($r['text'] ?? ''), 'sk-ant'), 'a token straddling maxChars + 8192 leaves no characters of itself');
$r = clean(str_repeat('z', $cutAt - 3) . ' ' . $token, 200);
assert_true(!str_contains((string) ($r['text'] ?? ''), 'sk-ant') && !str_contains((string) ($r['text'] ?? ''), 'SECRET'), 'a token cut in half by the pre-redaction cut leaves no token characters');

echo "A1: a token cut by the pre-redaction window never survives\n";
$limit = 4000;
$window = $limit + 8192;
$ansi = str_repeat("\x1b[0m", 3000);
$pemBody = 'MIIBOgIBAAJBAKj34GkxFhD90vcNLYLInFEX6Ppy1' . str_repeat('A', 3880);
$pem = "-----BEGIN RSA PRIVATE KEY-----\n{$pemBody}\n-----END RSA PRIVATE KEY-----\n";
$padders = ['ansi' => $ansi, 'pem' => str_repeat($pem, 3)];
$tokens = [
    'ghp' => ['ghp_QRSTUVWXYZ1234567890abcdefghij', ['ghp_Q', 'RSTUVW']],
    'akia' => ['AKIAIOSFODNN7EXAMPLE', ['AKIAIOSFODNN7', 'IOSFODN']],
    'sk-proj' => ['sk-proj-abcdefghijklmnopqrstuvwxyz0123456789', ['sk-proj-abc', 'proj-ab']],
];
foreach ($padders as $padLabel => $pad) {
    foreach ($tokens as $tokenLabel => [$token, $fragments]) {
        // The original is 'pad' (shrinks away on redaction) + dots + token, so the token starts a few characters before the window edge.
        $prefix = $pad . str_repeat('.', max(0, ($window - 12) - mb_strlen($pad)));
        $input = $prefix . $token . ' and the rest of the text that is beyond the window';
        assert_true(mb_strlen($prefix) === $window - 12, "{$padLabel}/{$tokenLabel}: precondition, the token starts 12 characters before the window edge");
        $r = clean($input, $limit);
        $text = (string) ($r['text'] ?? '');
        foreach ($fragments as $fragment) {
            assert_true(!str_contains($text, $fragment), "{$padLabel}/{$tokenLabel}: '{$fragment}' does not survive");
        }
        assert_true(!str_contains($text, 'MIIBOgIBAAJBAKj34'), "{$padLabel}/{$tokenLabel}: no key material survives");
        assert_equal(false, $r['trimmed'] ?? null, "{$padLabel}/{$tokenLabel}: the grown window covered the text and it fits, so nothing was cut");
        assert_true(!str_contains($text, '[trimmed'), "{$padLabel}/{$tokenLabel}: no marker");
        assert_equal(mb_strlen($input), $r['full_chars'] ?? null, "{$padLabel}/{$tokenLabel}: full_chars is the original length");
    }
}
$grown = $ansi . str_repeat('.', 40000);
$r = clean($grown, 4000);
assert_equal(true, $r['trimmed'] ?? null, 'a grown window that still cuts: trimmed');
assert_equal(12000 + 40000, $r['full_chars'] ?? null, 'a grown window that still cuts: full_chars');
assert_equal(str_repeat('.', 4000) . marker(52000), $r['text'] ?? null, 'a grown window that still cuts keeps exactly 4000 characters plus the marker');
$r = clean(str_repeat('a b ', 5000) . 'word', 200);
assert_equal(true, $r['trimmed'] ?? null, 'ordinary words: trimmed');
assert_true(str_starts_with((string) ($r['text'] ?? ''), 'a b a b '), 'ordinary words: the start of the text is kept');
$r = clean('short text with trailing word', 200);
assert_equal('short text with trailing word', $r['text'] ?? null, 'text never cut by the window keeps its trailing word');

$unbroken = str_repeat('{"a":1}', 5000);
$r = clean($unbroken, 4000);
assert_equal(35000, $r['full_chars'] ?? null, 'unbroken run: full_chars');
assert_equal(true, $r['trimmed'] ?? null, 'unbroken run: trimmed');
assert_equal(substr($unbroken, 0, 4000) . marker(35000), $r['text'] ?? null, 'a 35000-character unbroken run keeps exactly 4000 characters plus the marker');
$r = clean(str_repeat("\u{1F600}", 9000), 200);
assert_equal(str_repeat("\u{1F600}", 200) . marker(9000), $r['text'] ?? null, 'a long unbroken run of 4-byte characters keeps maxChars characters');
$r = clean(str_repeat('x', 12000) . ' ' . str_repeat('y', 200), 4000);
assert_equal(str_repeat('x', 4000) . marker(12201), $r['text'] ?? null, 'a long unbroken run of x keeps maxChars characters');

echo "A2: HistoryText::redact\n";
function hredact(string $text): mixed
{
    return guarded(static fn () => HistoryText::redact($text));
}

$redactCases = [
    "define('DB_PASSWORD', 'hunter2pass');" => 'hunter2pass',
    "'password' => 'hunter2pass'," => 'hunter2pass',
    'DB_PASSWORD: "x1x1x1"' => 'x1x1x1',
    'db_password: hunter2pass' => 'hunter2pass',
    "SECRET_KEY = 'abcd1234efgh'" => 'abcd1234efgh',
    'aws_secret_access_key = wJalrXUtnFEMIK7MDENGbPxRfiCYEXAMPLEKEY' => 'wJalrXUtnFEMIK7MDENG',
    'DB_PASS=hunter2pass' => 'hunter2pass',
    'MAIL_PASS=hunter2pass' => 'hunter2pass',
    'mysql -uroot -phunter2pass db' => 'hunter2pass',
    'curl -u user:hunter2pass https://x' => 'hunter2pass',
    'key sk_live_abcdefgh12345678 end' => 'abcdefgh12345678',
    // AIza followed by exactly 35 characters.
    'key AIzaSyA1234567890abcdefghijklmnopqrstuv end' => 'SyA1234567890abcdefghijklmnopqrstuv',
    'token glpat-abcdefghij1234567890 end' => 'abcdefghij1234567890',
    'token npm_' . 'a1B2c3D4e5F6g7H8i9J0k1L2m3N4o5P6q7R8' . ' end' => 'a1B2c3D4e5F6g7H8i9J0k1L2m3N4o5P6q7R8',
    'Cookie: session=abc123def' => 'abc123def',
    'Set-Cookie: sid=xyz789' => 'xyz789',
];
assert_equal(36, strlen('a1B2c3D4e5F6g7H8i9J0k1L2m3N4o5P6q7R8'), 'precondition: the npm_ test token has 36 characters');
assert_equal(35, strlen('SyA1234567890abcdefghijklmnopqrstuv'), 'precondition: the AIza test key has 35 characters after the prefix');
foreach ($redactCases as $input => $secret) {
    $out = hredact((string) $input);
    $outText = is_string($out) ? $out : '<error>';
    assert_true(!str_contains($outText, $secret), "redact: '{$secret}' is gone from `{$input}`");
    assert_true(str_contains($outText, '[redacted]'), "redact: a marker replaces it in `{$input}`");
    assert_equal($out, hredact($outText), "redact is idempotent for `{$input}`");
    $viaClean = clean((string) $input, 4000);
    assert_true(!str_contains((string) ($viaClean['text'] ?? ''), $secret), "clean uses it: '{$secret}' is gone from the cleaned `{$input}`");
}
foreach (['mkdir -p /tmp/x', 'tests passed: 5', "git commit -m 'fix'", 'curl https://example.com', 'ls -la /home/user/project', 'cp -r a b', 'passed: 12 failed: 0'] as $plain) {
    assert_equal($plain, hredact($plain), "redact leaves `{$plain}` intact");
}
$known = 'use sk-ant-api03-ABCDEF1234567890abcdef now';
assert_true(!str_contains((string) hredact($known), 'ABCDEF1234567890'), 'redact still covers what TranscriptRedactor covers');
assert_equal(hredact('x'), hredact(hredact('x')), 'idempotent on plain text');
assert_equal('[unreadable]', hredact("bad \xff"), 'invalid UTF-8 is unreadable here too');

echo "A3: HistoryText::redact_input\n";
function rin(mixed $input): mixed
{
    return guarded(static fn () => HistoryText::redact_input($input));
}

assert_equal(['password' => '[redacted]'], rin(['password' => ['a1', 'hunter2pass']]), 'a non-empty array under a secret key is replaced whole');
assert_equal(['secrets' => '[redacted]'], rin(['secrets' => ['hunter2pass']]), "'secrets' matches the secret pattern");
assert_equal(['db_password' => '[redacted]'], rin(['db_password' => 987654321]), 'a number under a secret key is replaced');
assert_equal(['db_password' => '[redacted]'], rin(['db_password' => 12.5]), 'a float under a secret key is replaced');
assert_equal(['env' => ['DB_PASS' => '[redacted]']], rin(['env' => ['DB_PASS' => 'hunter2pass']]), 'nested secret keys are redacted');
assert_equal(['headers' => ['Cookie' => '[redacted]']], rin(['headers' => ['Cookie' => 'sid=abc']]), 'a Cookie header is redacted');
assert_equal(['verbose' => true, 'token' => null], rin(['verbose' => true, 'token' => null]), 'booleans and null stay, even under a secret key');
assert_equal(['token' => false], rin(['token' => false]), 'false under a secret key stays');
assert_equal(['token' => ''], rin(['token' => '']), 'an empty string under a secret key stays empty');
assert_equal(['token' => []], rin(['token' => []]), 'an empty array under a secret key stays empty');
foreach (['pass', 'pwd', 'secret', 'token', 'api_key', 'api-key', 'apikey', 'access_key', 'authorization', 'credential', 'credentials', 'cookie', 'my_key', 'API_KEY'] as $keyName) {
    assert_equal([$keyName => '[redacted]'], rin([$keyName => 'value1234']), "key '{$keyName}' is a secret key");
}
assert_equal(['file_path' => '/tmp/x', 'count' => 5, 'flag' => true], rin(['file_path' => '/tmp/x', 'count' => 5, 'flag' => true]), 'ordinary keys, strings, numbers and booleans pass through');
assert_equal(['monkey' => 'banana'], rin(['monkey' => 'banana']), "'monkey' is not a secret key (the key rule needs the _key suffix)");
assert_equal(['cmd' => 'echo [redacted]'], rin(['cmd' => 'echo ghp_abcdefghij1234567890']), 'an ordinary string value goes through redact()');
assert_equal(['args' => ['echo [redacted]', 'ok']], rin(['args' => ['echo ghp_abcdefghij1234567890', 'ok']]), 'lists recurse and redact their strings');
assert_equal([['password' => '[redacted]', 'name' => 'a'], ['name' => 'b']], rin([['password' => 'p1', 'name' => 'a'], ['name' => 'b']]), 'a list of objects recurses');
assert_equal(['a' => ['b' => ['c' => ['password' => '[redacted]']]]], rin(['a' => ['b' => ['c' => ['password' => 'deep']]]]), 'deep nesting recurses');
$keyed = rin(['x' => ["line\nAKIAIOSFODNN7EXAMPLE" => true]]);
$encoded = json_encode($keyed);
assert_true(is_string($encoded) && !str_contains($encoded, 'AKIAIOSFODNN7EXAMPLE'), 'a secret in a KEY is redacted');
assert_true(is_array($keyed['x'] ?? null) && array_values($keyed['x'])[0] === true, 'the value under a redacted key is kept');
assert_equal(7, rin(7), 'a bare number passes through');
assert_equal(null, rin(null), 'null passes through');

echo "R1: performance\n";
/** Runs one call in a child php with a hard 20 s cap, so a catastrophic regex cannot hang the suite; returns seconds, or null when it was killed. */
function child_seconds(string $code): ?float
{
    $script = 'require ' . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . '; use HostAgent\\History\\HistoryText; ' . $code;
    $t = hrtime(true);
    $proc = proc_open(['timeout', '-k', '1', '20', 'php', '-r', $script], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) {
        return null;
    }
    fclose($pipes[0]);
    stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    $exit = proc_close($proc);
    $secs = (hrtime(true) - $t) / 1e9;

    return $exit === 0 ? $secs : null;
}

$perf = [
    'clean 58000 underscores' => 'HistoryText::clean(str_repeat("_", 58000), HistoryText::TEXT_MAX_CHARS);',
    'clean _pass x 12000' => 'HistoryText::clean(str_repeat("_pass", 12000), HistoryText::TEXT_MAX_CHARS);',
    'redact_input 60000 underscores' => 'HistoryText::redact_input(["content" => str_repeat("_", 60000)]);',
    'clean mysql -x p x 5300' => 'HistoryText::clean(str_repeat("mysql -x p ", 5300), HistoryText::TEXT_MAX_CHARS);',
    'redact_input 600000 underscores' => 'HistoryText::redact_input(["content" => str_repeat("_", 600000)]);',
];
foreach ($perf as $label => $code) {
    $secs = child_seconds($code);
    assert_true($secs !== null, "{$label}: finished without error inside the 20 s cap");
    assert_true($secs !== null && $secs < 2.0, sprintf('%s: took %s s (limit 2.0 s)', $label, $secs === null ? 'over 20' : sprintf('%.3f', $secs)));
}
foreach (['DB_PASSWORD=x', 'my_db_password: x', 'define("DB_PASSWORD", "x")', 'aws_secret_access_key = x', '_password=x', 'x__token: x'] as $case) {
    $out = (string) hredact($case);
    $stripped = preg_replace('/\[redacted\]/', '', $out);
    assert_true(str_contains($out, '[redacted]'), "correctness kept: `{$case}` is redacted");
    assert_true(!preg_match('/[=:,]\s*"?x"?\)?\s*$/', $stripped), "correctness kept: the value x is gone from `{$case}` (got `{$out}`)");
}

echo "R2: redact_input value limit\n";
$big = str_repeat('lorem ipsum ', 50000);
$v = rin(['content' => $big]);
$text = (string) ($v['content'] ?? '');
$mk = marker(mb_strlen($big));
assert_true(mb_strlen($text) <= HistoryText::TEXT_MAX_CHARS + mb_strlen($mk), 'a 600000-character value comes back at most TEXT_MAX_CHARS + marker long');
assert_true(str_ends_with($text, "\n\u{2026}[trimmed: 600000 chars]"), 'with the exact marker carrying 600000');
assert_equal(600000, mb_strlen($big), 'precondition: the value has 600000 characters');
$v = guarded(static fn () => HistoryText::redact_input(['content' => $big, 'short' => 'tiny'], 500));
$text = (string) ($v['content'] ?? '');
assert_equal(mb_substr($big, 0, 500) . marker(600000), $text, 'an explicit valueMaxChars of 500 cuts to 500 plus the marker');
assert_equal('tiny', $v['short'] ?? null, 'a short value is kept');
$v = guarded(static fn () => HistoryText::redact_input(['a' => str_repeat('b', 500), 'c' => 'ghp_abcdefghij1234567890'], 500));
assert_equal(str_repeat('b', 500), $v['a'] ?? null, 'a value of exactly valueMaxChars is not trimmed');
assert_equal('[redacted]', $v['c'] ?? null, 'a short value still goes through redact()');
$v = guarded(static fn () => HistoryText::redact_input(['n' => ['deep' => str_repeat('z ', 1000)]], 100));
assert_equal(str_repeat('z ', 50) . marker(2000), $v['n']['deep'] ?? null, 'the limit applies to nested values too');
$v = guarded(static fn () => HistoryText::redact_input(['content' => str_repeat('x', 300) . ' sk-ant-api03-SECRETSECRETSECRET ' . str_repeat('y', 300)], 310));
assert_true(!str_contains(json_encode($v), 'SECRETSECRET') && !str_contains(json_encode($v), 'sk-ant'), 'a secret near the cut of a long value never survives');

echo "R3: tokens right after a backslash escape\n";
$escaped = [
    'x\\nsk-ant-api03-SECRETSECRET' => 'SECRETSECRET',
    'x\\nghp_abcdefghij1234567890' => 'abcdefghij1234567890',
    'x\\tAKIAIOSFODNN7EXAMPLE' => 'AKIAIOSFODNN7EXAMPLE',
    'x\\nsk_live_abcdefghij123456' => 'abcdefghij123456',
    'x\\nglpat-abcdefghij1234567890' => 'abcdefghij1234567890',
    'x\\nxoxb-1234-abcd' => '1234-abcd',
    'x\\rgithub_pat_abcdefghij12' => 'abcdefghij12',
];
foreach ($escaped as $input => $secret) {
    assert_true(str_contains((string) $input, '\\'), 'precondition: the text holds a real backslash');
    $out = (string) hredact((string) $input);
    assert_true(!str_contains($out, $secret), "redact: '{$secret}' is gone after a backslash escape in `{$input}`");
    $c = clean((string) $input, 4000);
    assert_true(!str_contains((string) ($c['text'] ?? ''), $secret), "clean: '{$secret}' is gone after a backslash escape in `{$input}`");
}

echo "R4 to R6: more shapes\n";
$more = [
    "'password' => env('DB_PASSWORD', 'hunter2pass')," => 'hunter2pass',
    "- name: DB_PASSWORD\n  value: hunter2pass" => 'hunter2pass',
    'sshpass -p hunter2pass ssh host' => 'hunter2pass',
    'redis-cli -a hunter2pass' => 'hunter2pass',
    'docker login -u me -p hunter2pass' => 'hunter2pass',
    'docker login --password hunter2pass' => 'hunter2pass',
];
foreach ($more as $input => $secret) {
    $out = (string) hredact((string) $input);
    $label = str_replace("\n", '\\n', (string) $input);
    assert_true(!str_contains($out, $secret), "redact: '{$secret}' is gone from `{$label}`");
    assert_equal($out, hredact($out), "redact is idempotent for `{$label}`");
    assert_true(!str_contains((string) (clean((string) $input, 4000)['text'] ?? ''), $secret), "clean: '{$secret}' is gone from `{$label}`");
}
$k8s = "- name: LOG_LEVEL\n  value: debug";
assert_equal($k8s, hredact($k8s), 'a Kubernetes pair with an ordinary name keeps its value');
assert_equal('ssh -p 2222 host', hredact('ssh -p 2222 host'), 'ssh -p keeps the port');

echo "R7: header-ish keys\n";
$h = rin(['headers' => ['X-Auth' => 'hunter2pass', 'auth' => 'tok123', 'Author' => 'Jane']]);
assert_equal('[redacted]', $h['headers']['X-Auth'] ?? null, 'X-Auth is redacted');
assert_equal('[redacted]', $h['headers']['auth'] ?? null, 'auth is redacted');
assert_equal('Jane', $h['headers']['Author'] ?? null, 'Author keeps its value');

echo "Quoted command-line passwords and flow-style YAML\n";
$quoted = [
    "mysql -u root -p'S3cret!' db" => 'S3cret',
    'mysql -u root -p"S3cret!" db' => 'S3cret',
    "sshpass -p 'S3cret!' ssh h" => 'S3cret',
    "redis-cli -a 'hunter2pass'" => 'hunter2pass',
    "docker login -p 'S3cret!'" => 'S3cret',
    '- {name: DB_PASSWORD, value: hunter2pass}' => 'hunter2pass',
];
foreach ($quoted as $input => $secret) {
    $out = (string) hredact((string) $input);
    assert_true(!str_contains($out, $secret), "redact: '{$secret}' is gone from `{$input}`");
    assert_true(str_contains($out, '[redacted]'), "redact: a marker replaces it in `{$input}`");
    assert_equal($out, hredact($out), "redact is idempotent for `{$input}`");
    assert_true(!str_contains((string) (clean((string) $input, 4000)['text'] ?? ''), $secret), "clean: '{$secret}' is gone from `{$input}`");
}
foreach (['- {name: LOG_LEVEL, value: debug}', 'mkdir -p /tmp/x'] as $plain) {
    assert_equal($plain, hredact($plain), "redact leaves `{$plain}` intact");
}

echo "Values that contain 'word:'\n";
$colon = [
    'APP_KEY: base64:Zm9vYmFyYmF6' => ['Zm9vYmFyYmF6', 'base64:'],
    'APP_KEY = base64:Zm9vYmFy' => ['Zm9vYmFy', 'base64:'],
    'secret_key: abc:hunter2pass' => ['hunter2pass', 'abc'],
    'DB_PASSWORD: pass:word99' => ['word99', 'pass:'],
    '- {name: DB_PASSWORD, value: hunter2pass}' => ['hunter2pass'],
];
foreach ($colon as $input => $gone) {
    $out = (string) hredact((string) $input);
    $viaClean = (string) (clean((string) $input, 4000)['text'] ?? '');
    foreach ($gone as $piece) {
        assert_true(!str_contains($out, $piece), "redact: '{$piece}' is gone from `{$input}`");
        assert_true(!str_contains($viaClean, $piece), "clean: '{$piece}' is gone from `{$input}`");
    }
    assert_true(str_contains($out, '[redacted]'), "redact: a marker replaces the value in `{$input}`");
    assert_equal($out, hredact($out), "redact is idempotent for `{$input}`");
}
