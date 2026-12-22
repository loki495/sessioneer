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
 *  - H1: a YAML block scalar (| or >, chomping/indent, comment) under a secret key
 *    loses every content line, blank lines included; the next less-indented line stays.
 *  - H2: dotted property names (fs.s3a.secret.key=, app.api.key:) are secret keys.
 *  - H3: XML <name>secret</name><value>..</value> pairs and keyword-named elements.
 *  - H4: a keyword as a whole segment inside a quoted key with a quoted value
 *    (SecretString, ApiKeyValue); token counts and similar keys stay.
 *  - H5: PHP concatenation after =>, a function argument or = is redacted.
 *  - H6: a value-first unquoted value holding a comma, and a numeric JSON value.
 *  - H7: 58000-character adversarial inputs for H1 to H6 finish under 2 s, unwiped.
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

echo "6b helpers\n";
/** Checks that $secrets are gone from redact() and clean(), a marker is present, and redact is idempotent. */
function check_redacted(string $label, string $input, array $secrets, bool $needMarker = true): void
{
    $out = (string) hredact($input);
    $viaClean = (string) (clean($input, 4000)['text'] ?? '');
    foreach ($secrets as $s) {
        assert_true(!str_contains($out, $s), "6b redact: '{$s}' is gone from {$label}");
        assert_true(!str_contains($viaClean, $s), "6b clean: '{$s}' is gone from {$label}");
    }
    if ($needMarker) {
        assert_true(str_contains($out, '[redacted]'), "6b redact: a marker is present for {$label}");
        assert_true(str_contains($viaClean, '[redacted]'), "6b clean: a marker is present for {$label}");
    }
    assert_equal($out, hredact($out), "6b redact is idempotent for {$label}");
}

function check_unchanged(string $label, string $input): void
{
    assert_equal($input, hredact($input), "6b redact leaves {$label} unchanged");
    assert_equal($input, clean($input, 4000)['text'] ?? null, "6b clean leaves {$label} unchanged");
}

/** Replaces § with the quote form: a plain quote, \" or \\" or \\\". */
function qf(string $tpl, int $backslashes): string
{
    return str_replace('§', str_repeat(chr(92), $backslashes) . '"', $tpl);
}

$S = 'Zq7mW2xR8v';

echo "N1: name/value pairs, secret-like names, every shape\n";
$names = ['DB_PASSWORD', 'DB_PASSWORD_PROD', 'github_token', 'API_KEY', 'APIKEY', 'my_key', 'DB_PWD', 'APP_SECRET', 'DB_PASSWD', 'AWS_CREDENTIALS', 'Password'];
$jsonShapes = [
    'compact name-first' => '{§name§:§@N§,§value§:§@S§}',
    'compact value-first' => '{§Value§:§@S§,§Name§:§@N§}',
    'pretty name-first' => "{\n  §name§: §@N§,\n  §value§: §@S§\n}",
    'pretty value-first' => "{\n    §value§: §@S§,\n    §name§: §@N§\n}",
    'spaced' => '{§name§: §@N§, §value§: §@S§}',
    'upper-case fields' => '{§NAME§:§@N§,§VALUE§:§@S§}',
    'gap fields' => '{§name§:§@N§,§type§:§SecureString§,§value§:§@S§}',
    'gap fields value-first' => '{§value§:§@S§,§type§:§SecureString§,§name§:§@N§}',
    'key/value' => '{§key§:§@N§,§value§:§@S§}',
    'cloudformation' => '{§ParameterKey§: §@N§, §ParameterValue§: §@S§}',
    'parametername' => '{§ParameterName§: §@N§, §ParameterValue§: §@S§}',
    'in a list' => '[{§name§:§LOG_LEVEL§,§value§:§debug§},{§name§:§@N§,§value§:§@S§}]',
];
foreach ($jsonShapes as $shape => $tpl) {
    foreach ([0 => 'plain', 1 => 'escaped once', 2 => 'escaped twice', 3 => 'escaped thrice'] as $bs => $esc) {
        foreach ($names as $n) {
            if ($shape === 'cloudformation' && $n !== 'Password' && $n !== 'DB_PASSWORD') {
                continue;
            }
            if ($bs > 0 && !in_array($n, ['DB_PASSWORD', 'github_token'], true)) {
                continue;
            }
            $in = str_replace(['@N', '@S'], [$n, $S], $tpl);
            $in = $bs === 0 ? str_replace('§', '"', $in) : qf($in, $bs);
            check_redacted("{$shape} ({$esc}) name {$n}", $in, [$S]);
            assert_true(str_contains((string) hredact($in), $n), "6b the name {$n} stays in {$shape} ({$esc})");
        }
    }
}
$cf = '{"ParameterKey": "DbPassword", "ParameterValue": "' . $S . '"}';
check_redacted('CloudFormation DbPassword', $cf, [$S]);

$yaml = [
    'block name-first' => "- name: DB_PASSWORD\n  value: {$S}",
    'block value-first' => "- value: {$S}\n  name: DB_PASSWORD",
    'block quoted' => "- name: \"DB_PASSWORD\"\n  value: \"{$S}\"",
    'block with gap' => "- name: DB_PASSWORD\n  type: SecureString\n  value: {$S}",
    'block value-first gap' => "- value: {$S}\n  type: x\n  name: github_token",
    'flow' => "- {name: DB_PASSWORD, value: {$S}}",
    'flow bare' => "{name: DB_PASSWORD, value: {$S}}",
    'flow value-first' => "{value: {$S}, name: DB_PASSWORD}",
    'indented block' => "    env:\n      - name: API_KEY\n        value: {$S}",
];
foreach ($yaml as $shape => $in) {
    check_redacted("YAML {$shape}", $in, [$S]);
}

echo "N1: ordinary names keep their values\n";
$plainNames = ['LOG_LEVEL', 'PORT', 'APP_ENV', 'Name'];
foreach ($plainNames as $n) {
    foreach ([0, 1, 2, 3] as $bs) {
        foreach (['{§name§:§@N§,§value§:§debug§}', '{§value§:§debug§,§name§:§@N§}', "{\n  §name§: §@N§,\n  §value§: §debug§\n}", '{§name§:§@N§,§type§:§String§,§value§:§debug§}'] as $tpl) {
            $in = str_replace('@N', $n, $tpl);
            $in = $bs === 0 ? str_replace('§', '"', $in) : qf($in, $bs);
            check_unchanged("JSON pair `{$n}` (bs {$bs}) `" . str_replace("\n", '\\n', $in) . '`', $in);
        }
    }
}
check_unchanged('YAML block ordinary name-first', "- name: LOG_LEVEL\n  value: debug");
check_unchanged('YAML block ordinary value-first', "- value: debug\n  name: LOG_LEVEL");
check_unchanged('YAML flow ordinary name', '{name: LOG_LEVEL, value: debug}');
check_unchanged('YAML flow ordinary value-first', '{value: debug, name: LOG_LEVEL}');
check_unchanged('CloudFormation ordinary', '{"ParameterKey": "LogLevel", "ParameterValue": "debug"}');

echo "N1: the pair does not cross objects, lists or YAML items\n";
check_unchanged('secret name in one object, value in the next', '{"name":"DB_PASSWORD"},{"value":"debug"}');
check_unchanged('secret name then a list close then a value', '["name":"DB_PASSWORD"],{"value":"debug"}');
check_unchanged('YAML secret item then a different item value', "- name: DB_PASSWORD\n- value: debug");
$far = '{"name":"DB_PASSWORD","note":"' . str_repeat('a', 400) . '","value":"debug"}';
assert_true(str_contains((string) hredact($far), 'debug'), '6b a value more than 300 characters after the name is not paired');

echo "N1: the pair rule runs before the keyword rule\n";
$spaced = '{"name": "DB_PASSWORD", "value": "' . $S . '"}';
assert_true(!str_contains((string) hredact($spaced), $S), '6b the spaced pair does not keep the value');

echo "N2: unquoted values run to whitespace\n";
$unq = [
    'password: pa;ss(word)' => [';ss', 'ss(word)', '(word)'],
    'DB_PASSWORD=ab,cd;ef(gh)' => ['cd', 'ef(gh)', ';ef'],
    'api_key:x(y)z' => ['(y)z', 'y)z'],
    'secret_token=a,b;c' => ['b;c', ';c'],
    'password: a,b;c(d)e next' => ['b;c', '(d)e'],
];
foreach ($unq as $in => $gone) {
    check_redacted("`{$in}`", (string) $in, $gone);
}
assert_true(str_contains((string) hredact('password: pa;ss(word) and more'), 'and more'), '6b text after the whitespace is kept');
check_redacted('PHP array with env()', "'password' => env('DB_PASSWORD', '{$S}'),", [$S]);
check_redacted('PHP define()', "define('DB_PASSWORD', '{$S}');", [$S]);
check_redacted('PHP array double-quoted', "\"password\" => \"{$S}\",", [$S]);

echo "N2: a comma before a quoted key and a colon is not a separator\n";
$keep = [
    '{"token", "user": "bobby"}' => 'bobby',
    '{\\"token\\", \\"user\\": \\"bobby\\"}' => 'bobby',
    "{'token', 'user': 'bobby'}" => 'bobby',
];
foreach ($keep as $in => $stay) {
    assert_true(str_contains((string) hredact((string) $in), $stay), "6b `{$in}` keeps the next key's value");
    assert_equal($stay === 'bobby' ? true : false, str_contains((string) (clean((string) $in, 4000)['text'] ?? ''), $stay), "6b clean keeps the next key's value in `{$in}`");
}

echo "N3: escaped quoting\n";
$esc = [
    'once' => '{\\"password\\":\\"' . $S . '\\"}',
    'twice' => '{' . qf('§password§:§' . $S . '§', 3) . '}',
    'twice, two backslashes' => '{' . qf('§password§:§' . $S . '§', 2) . '}',
    'spaced DB_PASSWORD' => '{\\"DB_PASSWORD\\": \\"' . $S . '\\"}',
    'JSON string holding JSON' => '{"stdout":"{\\"token\\":\\"' . $S . '\\",\\"x\\":1}"}',
    'deeper JSON string' => '{"stdout":"{' . qf('§token§:§' . $S . '§', 3) . ',' . qf('§x§:1', 3) . '}"}',
];
foreach ($esc as $label => $in) {
    check_redacted("escaped {$label}", $in, [$S]);
}
echo "N3: escape-aware quoted values\n";
$aware = [
    '{"password":"ab\\"cd' . $S . '"}' => ['cd' . $S, $S],
    '{\\"password\\":\\"ab\\\\\\"cd' . $S . '\\"}' => ['cd' . $S, $S],
    "'password' => 'ab\\'cd{$S}'," => ['cd' . $S, $S],
    '"password": "ab\\"cd' . $S . '", "x": 1' => ['cd' . $S, $S],
];
foreach ($aware as $in => $gone) {
    check_redacted("`{$in}`", (string) $in, $gone);
}
echo "N3: a quoted value with no closing quote\n";
foreach (['password: "' . $S, 'password: \'' . $S, "password=\"{$S}\nnext line", 'password: \\"' . $S] as $in) {
    check_redacted('unclosed `' . str_replace("\n", '\\n', $in) . '`', $in, [$S]);
}

echo "N4: markers and idempotency\n";
foreach (['password=[redacted]', 'password: [redacted]', '{\\"password\\":\\"[redacted]\\"}', 'DB_PASSWORD=[redacted] next', '{"name":"DB_PASSWORD","value":"[redacted]"}'] as $in) {
    check_unchanged("already redacted `{$in}`", $in);
}
// TranscriptRedactor's own keyword rule rewrites a quoted marker to a bare one and may eat a closing brace; that is accepted.
foreach (['password: "[redacted]"', "password: '[redacted]'", 'password: \\"[redacted]\\"', '{"password":"[redacted]"}'] as $in) {
    $out = (string) hredact($in);
    $bare = str_replace(['\\"[redacted]\\"', '"[redacted]"', "'[redacted]'"], '[redacted]', $in);
    $allowed = [$in, $bare, rtrim($bare, '}')];
    assert_true(str_contains($out, '[redacted]'), "6b marker kept for quoted marker `{$in}`");
    assert_equal($out, hredact($out), "6b idempotent for quoted marker `{$in}`");
    assert_true(in_array($out, $allowed, true), "6b only the marker quotes or trailing brace change for `{$in}` (got `{$out}`)");
}
check_redacted('marker prefix', 'password=[redacted]' . $S, [$S]);
check_redacted('quoted marker prefix', 'password: "[redacted]' . $S . '"', [$S]);
check_redacted('pair marker prefix', '{"name":"DB_PASSWORD","value":"[redacted]' . $S . '"}', [$S]);
foreach (['{"password":"' . $S . '"}', "- name: DB_PASSWORD\n  value: {$S}", 'password=' . $S . ' x', '{\\"token\\":\\"' . $S . '\\"}'] as $in) {
    $once = (string) hredact($in);
    assert_equal($once, hredact($once), '6b idempotent: ' . str_replace("\n", '\\n', $in));
    assert_equal($once, hredact(hredact($once)), '6b stable after three passes');
}

echo "N5: structured tool input\n";
$sv = '[redacted]';
assert_equal(['name' => 'DB_PASSWORD', 'value' => $sv], rin(['name' => 'DB_PASSWORD', 'value' => $S]), 'a secret name redacts its value field');
assert_equal(['value' => $sv, 'name' => 'DB_PASSWORD'], rin(['value' => $S, 'name' => 'DB_PASSWORD']), 'value-first order');
assert_equal(['Name' => 'DB_PASSWORD', 'Value' => $sv], rin(['Name' => 'DB_PASSWORD', 'Value' => $S]), 'field names compare case-insensitively');
assert_equal(['ParameterKey' => 'DbPassword', 'ParameterValue' => $sv], rin(['ParameterKey' => 'DbPassword', 'ParameterValue' => $S]), 'CloudFormation shape');
assert_equal(['ParameterName' => 'github_token', 'ParameterValue' => $sv], rin(['ParameterName' => 'github_token', 'ParameterValue' => $S]), 'ParameterName shape');
assert_equal(['key' => 'API_KEY', 'value' => $sv], rin(['key' => 'API_KEY', 'value' => $S]), 'key/value shape');
assert_equal(['name' => 'DB_PASSWORD', 'value' => $sv], rin(['name' => 'DB_PASSWORD', 'value' => 12345]), 'a number under a secret name is replaced');
assert_equal(['name' => 'DB_PASSWORD', 'value' => $sv], rin(['name' => 'DB_PASSWORD', 'value' => ['a', 'b']]), 'a non-empty array under a secret name is replaced');
assert_equal(['name' => 'DB_PASSWORD', 'type' => 'SecureString', 'value' => $sv], rin(['name' => 'DB_PASSWORD', 'type' => 'SecureString', 'value' => $S]), 'other fields stay');
foreach ([true, false, null, '', []] as $keepVal) {
    assert_equal(['name' => 'DB_PASSWORD', 'value' => $keepVal], rin(['name' => 'DB_PASSWORD', 'value' => $keepVal]), 'an empty or boolean value stays: ' . json_encode($keepVal));
}
assert_equal(['name' => 'LOG_LEVEL', 'value' => 'debug'], rin(['name' => 'LOG_LEVEL', 'value' => 'debug']), 'an ordinary name keeps its value');
assert_equal(['name' => 'PORT', 'value' => 8080], rin(['name' => 'PORT', 'value' => 8080]), 'an ordinary name keeps a numeric value');
assert_equal(['name' => 'DB_PASSWORD'], rin(['name' => 'DB_PASSWORD']), 'a name with no value field is unchanged');
assert_equal(['value' => $S . 'x'], ['value' => rin($S . 'x')], 'sanity: a bare string passes through');
assert_equal(
    ['env' => [['name' => 'DB_PASSWORD', 'value' => $sv], ['name' => 'LOG_LEVEL', 'value' => 'debug']]],
    rin(['env' => [['name' => 'DB_PASSWORD', 'value' => $S], ['name' => 'LOG_LEVEL', 'value' => 'debug']]]),
    'nested lists recurse'
);
assert_equal(
    ['a' => ['b' => ['env' => [['Name' => 'API_TOKEN', 'Value' => $sv]]]]],
    rin(['a' => ['b' => ['env' => [['Name' => 'API_TOKEN', 'Value' => 'Wp3kL9sD2f']]]]]),
    'deep nesting recurses'
);
$enc = json_encode(rin(['command' => "echo '{\"password\":\"{$S}\"}'", 'env' => [['name' => 'API_TOKEN', 'value' => 'Wp3kL9sD2f']]]));
assert_true(is_string($enc) && !str_contains($enc, $S) && !str_contains($enc, 'Wp3kL9sD2f'), '6b a string field holding escaped JSON and a structured env list are both redacted');

echo "N6: performance on adversarial shapes\n";
$bsl = chr(92);
$fill = static fn (string $unit): string => substr(str_repeat($unit, intdiv(58000, max(1, strlen($unit))) + 1), 0, 58000);
$adv = [
    'name DB_PASSWORD repeated' => $fill('"name":"DB_PASSWORD",'),
    'value x repeated' => $fill('"value": "x", '),
    'escaped password then a' => '\\"password\\":\\"' . str_repeat('a', 58000),
    'password:\\" repeated' => $fill('password:' . $bsl . '"'),
    'password: backslashes quote' => 'password:' . str_repeat($bsl, 58000) . '"',
    'password= semicolons' => 'password=' . str_repeat(';', 58000),
    'JSON pairs with commas' => $fill('{"name": "A", "value": "b"},' . "\n"),
    'YAML item with secret name' => $fill("- name: DB_PASSWORD\n  x: y\n"),
];
foreach ($adv as $label => $payload) {
    $b64 = base64_encode($payload);
    $load = '$x = base64_decode(' . var_export($b64, true) . ');';
    foreach (['clean' => 'HistoryText::clean($x, HistoryText::TEXT_MAX_CHARS);', 'redact_input' => 'HistoryText::redact_input(["content" => $x]);'] as $via => $call) {
        $secs = child_seconds($load . ' ' . $call);
        assert_true($secs !== null, "6b {$label} via {$via}: finished without error inside the 20 s cap");
        assert_true($secs !== null && $secs < 2.0, sprintf('6b %s via %s: took %s s (limit 2.0 s)', $label, $via, $secs === null ? 'over 20' : sprintf('%.3f', $secs)));
    }
}

echo "N7: multi-line quoted values and key blocks\n";
$ml = [
    'double-quoted, raw newline' => ["password: \"Zq7m\nW2xR8v\" tail", ['Zq7m', 'W2xR8v']],
    'single-quoted, raw newline' => ["password: 'Zq7m\nW2xR8v' tail", ['Zq7m', 'W2xR8v']],
    'DB_PASSWORD with several lines' => ["DB_PASSWORD=\"Zq7m\nHj4nB6tY1u\nW2xR8v\" tail", ['Zq7m', 'Hj4nB6tY1u', 'W2xR8v']],
];
foreach ($ml as $label => [$in, $gone]) {
    check_redacted($label, $in, $gone);
    assert_true(str_contains((string) hredact($in), 'tail'), "6b text after the closed quote is kept: {$label}");
    assert_true(str_contains((string) (clean($in, 4000)['text'] ?? ''), 'tail'), "6b clean keeps text after the closed quote: {$label}");
}
$body = "MIIEvQIBADANBgkqhkiG9w0BAQEFAASC\nHj4nB6tY1uKcwggSjAgEAAoIBAQC\nZq7mW2xR8v";
$pem = [
    'keyword with quoted block' => "private_key: \"-----BEGIN PRIVATE KEY-----\n{$body}\n-----END PRIVATE KEY-----\" tail",
    'name/value pair with RSA block' => "{\"name\":\"SIGNING_KEY\",\"value\":\"-----BEGIN RSA PRIVATE KEY-----\n{$body}\n-----END RSA PRIVATE KEY-----\"}",
    'bare block' => "x\n-----BEGIN EC PRIVATE KEY-----\n{$body}\n-----END EC PRIVATE KEY-----\ntail",
    'unclosed block' => "x\n-----BEGIN PRIVATE KEY-----\n{$body}",
    'unclosed block as quoted value' => "private_key: \"-----BEGIN PRIVATE KEY-----\n{$body}",
];
foreach ($pem as $label => $in) {
    check_redacted("PEM {$label}", $in, ['MIIEvQ', 'Hj4nB6tY1u', 'Zq7mW2xR8v', 'KcwggSj', 'BEGIN PRIVATE KEY', 'BEGIN RSA PRIVATE KEY', 'BEGIN EC PRIVATE KEY']);
}
assert_true(str_contains((string) hredact($pem['keyword with quoted block']), 'tail'), '6b text after a closed PEM block is kept');
assert_true(str_contains((string) hredact($pem['bare block']), 'tail'), '6b text after a bare PEM block is kept');

echo "N7: performance, unclosed quote with raw newlines\n";
$nlPayload = 'password: "' . substr(str_repeat("abcdefgh ijklmno\n", 4000), 0, 58000);
$load = '$x = base64_decode(' . var_export(base64_encode($nlPayload), true) . ');';
foreach (['clean' => 'HistoryText::clean($x, HistoryText::TEXT_MAX_CHARS);', 'redact_input' => 'HistoryText::redact_input(["content" => $x]);'] as $via => $call) {
    $secs = child_seconds($load . ' ' . $call);
    assert_true($secs !== null, "6b unclosed multi-line quote via {$via}: finished without error inside the 20 s cap");
    assert_true($secs !== null && $secs < 2.0, sprintf('6b unclosed multi-line quote via %s: took %s s (limit 2.0 s)', $via, $secs === null ? 'over 20' : sprintf('%.3f', $secs)));
}

echo "N8a: wider secret names in pairs\n";
$n8 = [
    '{"Name":"/prod/db/password","Type":"SecureString","Value":"@S"}' => '/prod/db/password',
    '{"name":"app:db_password","value":"@S"}' => 'app:db_password',
    '{"name":"DB PASSWORD","value":"@S"}' => 'DB PASSWORD',
    '{"value":"@S","key":"X-API-KEY"}' => 'X-API-KEY',
    '{"name":"client~secret","value":"@S"}' => 'client~secret',
    '{"name":"Api Key","value":"@S"}' => 'Api Key',
    "- name: /prod/db/password\n  value: @S" => '/prod/db/password',
    '{"key":"Authorization","value":"Basic @S"}' => 'Authorization',
];
foreach ($n8 as $tpl => $name) {
    $in = str_replace('@S', $S, (string) $tpl);
    check_redacted('wide name `' . str_replace("\n", '\\n', $in) . '`', $in, [$S]);
    assert_true(str_contains((string) hredact($in), $name), "6b the name {$name} is kept");
}
foreach (['{"name":"HOST","value":"db1"}', '{"name":"region","value":"us east 1"}', '{"name":"/prod/db/host","value":"db1"}'] as $in) {
    check_unchanged("ordinary wide name `{$in}`", $in);
}

echo "N8b: redact_input with wide names\n";
assert_equal(
    [['key' => 'X-API-KEY', 'value' => '[redacted]'], ['name' => 'Api Key', 'value' => '[redacted]'], ['name' => 'Authorization', 'value' => '[redacted]'], ['name' => 'HOST', 'value' => 'db1']],
    rin([['key' => 'X-API-KEY', 'value' => $S], ['name' => 'Api Key', 'value' => $S], ['name' => 'Authorization', 'value' => $S], ['name' => 'HOST', 'value' => 'db1']]),
    'wide secret names redact their value, HOST keeps it'
);

echo "N8c: PGP private key block\n";
$pgp = "-----BEGIN PGP PRIVATE KEY BLOCK-----\n{$S}\n-----END PGP PRIVATE KEY BLOCK----- tail";
check_redacted('PGP block', $pgp, [$S, 'BEGIN PGP']);
assert_true(str_contains((string) hredact($pgp), 'tail'), '6b text after the PGP block is kept');

echo "N8d: malformed escaping\n";
check_redacted('malformed escaped quote', 'password => \\"Zq7m\\"' . 'W2xR8v\\";', ['Zq7m', 'W2xR8v']);

echo "N8e: ordinary minified text is not lost\n";
$ordinary = [
    'query string' => str_repeat('?value=1&other=2', 4000),
    'dotted assignments' => str_repeat('a.value=b;c.value=d;', 3000),
    'azure list' => str_repeat('{"value":[{"id":"/subscriptions/abc/resourceGroups/rg1","name":"vm1","location":"eastus"}]},', 600),
    'value pairs' => str_repeat('"value":"x",', 5000),
    'value quote' => str_repeat('value:"', 9000),
];
foreach ($ordinary as $label => $x) {
    $text = (string) (clean($x, HistoryText::TEXT_MAX_CHARS)['text'] ?? '');
    assert_true($text !== '[redacted]', "6b {$label}: the entry is not replaced whole");
    assert_true(str_starts_with($text, substr($x, 0, 100)), "6b {$label}: the start of the text is kept");
    $secs = child_seconds('$x = base64_decode(' . var_export(base64_encode($x), true) . '); HistoryText::clean($x, HistoryText::TEXT_MAX_CHARS);');
    assert_true($secs !== null && $secs < 2.0, sprintf('6b %s: took %s s (limit 2.0 s)', $label, $secs === null ? 'over 20' : sprintf('%.3f', $secs)));
}

echo "N9: a quoted value followed directly by non-delimiter text\n";
$n9 = [
    '<user password="correct horse battery"/>' => ['correct', 'horse', 'battery'],
    '$password = "correct horse battery".$x;' => ['correct', 'horse', 'battery'],
    'password="Zq7m"W2xR8v' => ['Zq7m', 'W2xR8v'],
];
foreach ($n9 as $in => $gone) {
    check_redacted("`{$in}`", (string) $in, $gone);
}

echo "N10: escaped slashes, long names, YAML comments, timing\n";
$bs1 = chr(92);
$n10 = [
    'escaped slashes' => '{"name":"' . $bs1 . '/prod' . $bs1 . '/db' . $bs1 . '/password","value":"' . $S . '"}',
    'escaped slashes pretty value-first' => "{\n  \"value\": \"{$S}\",\n  \"name\": \"" . $bs1 . '/prod' . $bs1 . '/db' . $bs1 . "/password\"\n}",
    'escaped slashes, escaped once' => '{' . $bs1 . '"name' . $bs1 . '":' . $bs1 . '"' . $bs1 . '/prod' . $bs1 . '/db' . $bs1 . '/password' . $bs1 . '",' . $bs1 . '"value' . $bs1 . '":' . $bs1 . '"' . $S . $bs1 . '"}',
    'name with 150 characters before the keyword' => '{"name":"' . str_repeat('a', 150) . '_PASSWORD","value":"' . $S . '"}',
    'YAML name with a space and a comment' => "- name: DB PASSWORD # c\n  value: {$S}",
];
foreach ($n10 as $label => $in) {
    check_redacted($label, $in, [$S]);
}
$slow = [
    'name: password repeated' => str_repeat('name: password ', 3866),
    'key: token token repeated' => str_repeat('key: token token ', 3411),
    'name: a b c d e f pass repeated' => str_repeat('name: a b c d e f pass ', 2500),
];
foreach ($slow as $label => $payload) {
    $load = '$x = base64_decode(' . var_export(base64_encode($payload), true) . ');';
    foreach (['clean' => 'HistoryText::clean($x, HistoryText::TEXT_MAX_CHARS);', 'redact_input' => 'HistoryText::redact_input(["content" => $x]);'] as $via => $call) {
        $secs = child_seconds($load . ' ' . $call);
        assert_true($secs !== null, "6b {$label} via {$via}: finished without error inside the 20 s cap");
        assert_true($secs !== null && $secs < 2.0, sprintf('6b %s via %s: took %s s (limit 2.0 s)', $label, $via, $secs === null ? 'over 20' : sprintf('%.3f', $secs)));
    }
}

echo "N11: a name does not run on into the value key\n";
foreach (['name=DB_PASSWORD value=' . $S, 'name: DB_PASSWORD value: ' . $S, '- name: DB_PASSWORD' . chr(92) . 'n  value: ' . $S] as $in) {
    check_redacted("`{$in}`", $in, [$S]);
}
check_unchanged('ordinary name then value key', 'name: LOG value: debug');
$n11 = str_repeat('name: password value ', 2700);
foreach (['clean' => 'HistoryText::clean($x, HistoryText::TEXT_MAX_CHARS);', 'redact_input' => 'HistoryText::redact_input(["content" => $x]);'] as $via => $call) {
    $secs = child_seconds('$x = base64_decode(' . var_export(base64_encode($n11), true) . '); ' . $call);
    assert_true($secs !== null && $secs < 2.0, sprintf('6b name: password value repeated via %s: took %s s (limit 2.0 s)', $via, $secs === null ? 'over 20' : sprintf('%.3f', $secs)));
}

echo "N12 helpers\n";
/** Like check_redacted(), but clean() runs with TEXT_MAX_CHARS and every $keep string must stay in both outputs. */
function n12_redacted(string $label, string $input, array $secrets, array $keep = []): void
{
    $out = (string) hredact($input);
    $viaClean = (string) (clean($input, HistoryText::TEXT_MAX_CHARS)['text'] ?? '');
    foreach ($secrets as $s) {
        assert_true(!str_contains($out, $s), "N12 redact: '{$s}' is gone from {$label}");
        assert_true(!str_contains($viaClean, $s), "N12 clean: '{$s}' is gone from {$label}");
    }
    assert_true(str_contains($out, '[redacted]'), "N12 redact: a marker is present for {$label}");
    assert_true(str_contains($viaClean, '[redacted]'), "N12 clean: a marker is present for {$label}");
    foreach ($keep as $k) {
        assert_true(str_contains($out, $k), "N12 redact: '{$k}' stays in {$label}");
        assert_true(str_contains($viaClean, $k), "N12 clean: '{$k}' stays in {$label}");
    }
    assert_equal($out, hredact($out), "N12 redact is idempotent for {$label}");
}

/** The value stays, no marker is added, and redact is idempotent. */
function n12_kept(string $label, string $input, array $keep): void
{
    $out = (string) hredact($input);
    $viaClean = (string) (clean($input, HistoryText::TEXT_MAX_CHARS)['text'] ?? '');
    foreach ($keep as $k) {
        assert_true(str_contains($out, $k), "N12 redact: '{$k}' stays in {$label}");
        assert_true(str_contains($viaClean, $k), "N12 clean: '{$k}' stays in {$label}");
    }
    assert_true(!str_contains($out, '[redacted]'), "N12 redact: no marker in {$label}");
    assert_true(!str_contains($viaClean, '[redacted]'), "N12 clean: no marker in {$label}");
    assert_equal($out, hredact($out), "N12 redact is idempotent for {$label}");
}

/**
 * Runs $code in a child php (same 20 s hard cap as child_seconds()) after $x is loaded;
 * $code must leave its result text in $t. Returns [seconds or null when killed or failed, stdout].
 */
function n12_child(string $payload, string $code): array
{
    $script = 'require ' . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . '; use HostAgent\\History\\HistoryText; '
        . '$x = base64_decode(' . var_export(base64_encode($payload), true) . '); '
        . $code . ' echo json_encode(["wiped" => $t === "[redacted]", "text" => mb_substr((string) $t, 0, 400)]);';
    $t = hrtime(true);
    $proc = proc_open(['timeout', '-k', '1', '20', 'php', '-r', $script], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) {
        return [null, ''];
    }
    fclose($pipes[0]);
    $stdout = (string) stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    $exit = proc_close($proc);
    $secs = (hrtime(true) - $t) / 1e9;

    return [$exit === 0 ? $secs : null, $stdout];
}

function n12_fill(string $unit, int $len = 58000): string
{
    return substr(str_repeat($unit, intdiv($len, max(1, strlen($unit))) + 1), 0, $len);
}

echo "N12a: performance and no fail-safe wipe\n";
$b = chr(92);
$sp = static fn (int $n): string => str_repeat(' ', $n);
// label => [timed input, short inspectable variant, words that must survive in the short variant, words that must survive in the timed one]
$n12a = [
    'B1 "x":" 50 backslashes "value":" repeated' => [
        n12_fill('"x":"' . str_repeat($b, 50) . '"value":"'),
        '"x":"' . str_repeat($b, 50) . '"value":"' . ' tail_marker_word',
        ['"x":"', 'value', 'tail_marker_word'],
        ['value'],
    ],
    'B2 50 backslashes "value": "x", repeated' => [
        n12_fill(str_repeat($b, 50) . '"value": "x", '),
        str_repeat($b, 50) . '"value": "x", tail_marker_word',
        ['value', 'tail_marker_word'],
        ['value'],
    ],
    'B3 200 backslashes "value":" repeated' => [
        n12_fill(str_repeat($b, 200) . '"value":"'),
        str_repeat($b, 200) . '"value":"' . ' tail_marker_word',
        ['value', 'tail_marker_word'],
        ['value'],
    ],
    'B4 before name: 120 spaces ! after' => [
        'before name:' . $sp(120) . '! after',
        'before name:' . $sp(120) . '! after',
        ['before', 'name', '!', 'after'],
        ['before', 'name', '!', 'after'],
    ],
    'B4 before name: 300 spaces ! after' => [
        'before name:' . $sp(300) . '! after',
        'before name:' . $sp(300) . '! after',
        ['before', 'name', '!', 'after'],
        ['before', 'name', '!', 'after'],
    ],
    'B5 name: 250 spaces ! repeated' => [
        n12_fill('name:' . $sp(250) . '!'),
        'name:' . $sp(250) . '! tail_marker_word',
        ['name', '!', 'tail_marker_word'],
        ['name', '!'],
    ],
    'B6 value: x name: 250 spaces ! repeated' => [
        n12_fill('value: x name:' . $sp(250) . '!'),
        'value: x name:' . $sp(250) . '! tail_marker_word',
        ['value', 'name', '!', 'tail_marker_word'],
        ['value', 'name', '!'],
    ],
    'B7 name: a 250 spaces ! repeated' => [
        n12_fill('name: a' . $sp(250) . '!'),
        'name: a' . $sp(250) . '! tail_marker_word',
        ['name', '!', 'tail_marker_word'],
        ['name', '!'],
    ],
    'B8 key= 250 spaces x repeated' => [
        n12_fill('key=' . $sp(250) . 'x'),
        'key=' . $sp(250) . "x\ntail_marker_word",
        ['key', 'tail_marker_word'],
        ['key'],
    ],
];
foreach ($n12a as $label => [$timed, $short, $shortWords, $timedWords]) {
    if (str_contains($label, 'repeated')) {
        assert_equal(58000, strlen($timed), "N12 precondition: {$label} has 58000 characters");
    }
    $calls = [
        'clean' => '$t = HistoryText::clean($x, HistoryText::TEXT_MAX_CHARS)["text"];',
        'redact_input' => '$t = HistoryText::redact_input(["input" => $x])["input"];',
    ];
    foreach ($calls as $via => $call) {
        [$secs, $stdout] = n12_child($timed, $call);
        assert_true($secs !== null, "N12 {$label} via {$via}: finished without error inside the 20 s cap");
        assert_true($secs !== null && $secs < 2.0, sprintf('N12 %s via %s: took %s s (limit 2.0 s)', $label, $via, $secs === null ? 'over 20' : sprintf('%.3f', $secs)));
        $res = json_decode($stdout, true);
        assert_true(is_array($res) && ($res['wiped'] ?? true) === false, "N12 {$label} via {$via}: the result is not just [redacted]");
        foreach ($timedWords as $w) {
            assert_true(is_array($res) && str_contains((string) ($res['text'] ?? ''), $w), "N12 {$label} via {$via}: '{$w}' survives");
        }
    }
    foreach (['redact' => (string) hredact($short), 'clean' => (string) (clean($short, HistoryText::TEXT_MAX_CHARS)['text'] ?? ''), 'redact_input' => (string) (guarded(static fn () => HistoryText::redact_input(['input' => $short]))['input'] ?? '')] as $via => $out) {
        assert_true($out !== '[redacted]', "N12 {$label} (short) via {$via}: the result is not just [redacted]");
        foreach ($shortWords as $w) {
            assert_true(str_contains($out, $w), "N12 {$label} (short) via {$via}: '{$w}' survives");
        }
    }
    $once = (string) hredact($short);
    assert_equal($once, hredact($once), "N12 {$label} (short): redact is idempotent");
}

echo "N12b: quoted names with any character but a quote, backslash, newline, brace or bracket\n";
$S12 = 's3cr3tVal9Q';
$forms = [0 => 'plain', 1 => 'escaped once', 3 => 'escaped twice'];
$b12Shapes = [
    'compact name-first' => '{§name§:§@N§,§value§:§@S§}',
    'pretty name-first' => "{\n  §name§: §@N§,\n  §value§: §@S§\n}",
];
$b12Names = ['$DB_PASSWORD', '#DB_PASSWORD', 'db+password', 'app(prod)_password', 'contraseña_password', 'x=y!credentials?', 'a@b.api_key', 'my*token%'];
$long = '$' . str_repeat('a(', 125) . 'x' . 'PASSWORD';
assert_equal(260, mb_strlen($long), 'N12 precondition: the long name has 260 characters');
$b12Names[] = $long;
foreach ($b12Shapes as $shape => $tpl) {
    foreach ($forms as $bs => $esc) {
        foreach ($b12Names as $n) {
            $in = qf(str_replace(['@N', '@S'], [$n, $S12], $tpl), $bs);
            $shown = strlen($n) > 40 ? '260-character name' : $n;
            n12_redacted("{$shape} ({$esc}) name `{$shown}`", $in, [$S12], [$n]);
        }
    }
}
$valueFirst = [
    'compact value-first' => '{§value§:§@S§,§name§:§@N§}',
    'pretty value-first' => "{\n  §value§: §@S§,\n  §name§: §@N§\n}",
];
foreach ($valueFirst as $shape => $tpl) {
    foreach ($forms as $bs => $esc) {
        $in = qf(str_replace(['@N', '@S'], ['$DB_PASSWORD', $S12], $tpl), $bs);
        n12_redacted("{$shape} ({$esc}) name `\$DB_PASSWORD`", $in, [$S12], ['$DB_PASSWORD']);
    }
}
$otherFields = [
    'key' => '{§key§:§$DB_PASSWORD§,§value§:§@S§}',
    'ParameterKey' => '{§ParameterKey§:§app(prod)_password§,§ParameterValue§:§@S§}',
    'ParameterName' => '{§ParameterName§: §db+password§, §ParameterValue§: §@S§}',
    'parameterkey lower-case' => '{§parameterkey§:§#DB_PASSWORD§,§parametervalue§:§@S§}',
];
foreach ($otherFields as $field => $tpl) {
    foreach ($forms as $bs => $esc) {
        $in = qf(str_replace('@S', $S12, $tpl), $bs);
        n12_redacted("name field {$field} ({$esc})", $in, [$S12]);
    }
}
$twoSecrets = '[{"name":"$DB_PASSWORD","value":"s3cr3tVal9R"},{"name":"#API_TOKEN","value":"s3cr3tVal9S"},{"name":"$LOG_LEVEL","value":"debug"}]';
n12_redacted('a list with two odd secret names and an ordinary one', $twoSecrets, ['s3cr3tVal9R', 's3cr3tVal9S'], ['$DB_PASSWORD', '#API_TOKEN', 'debug']);
foreach (['{§name§:§$LOG_LEVEL§,§value§:§debug§}', '{§name§:§app(prod)_mode§,§value§:§debug§}', '{§value§:§debug§,§name§:§$LOG_LEVEL§}', "{\n  §name§: §app(prod)_mode§,\n  §value§: §debug§\n}"] as $tpl) {
    foreach ($forms as $bs => $esc) {
        $in = qf($tpl, $bs);
        n12_kept('ordinary `' . str_replace("\n", '\\n', $in) . '`', $in, ['debug']);
    }
}

echo "N12c: a secret-like value in the field just before a value field\n";
$c12 = [
    '{§label§:§API token§,§value§:§@S§}' => 'API token',
    '{§field§:§password§,§value§:§@S§}' => 'password',
    '{§type§:§password§,§value§:§@S§}' => 'password',
    '{§title§:§db_password§,§value§:§@S§}' => 'db_password',
    '{§variable§:§DB_PASSWORD§,§value§:§@S§}' => 'DB_PASSWORD',
    '{§env_var§:§GITHUB_TOKEN§,§value§:§@S§}' => 'GITHUB_TOKEN',
    '{§display name§:§Client Secret§,§value§:§@S§}' => 'Client Secret',
    '{§field-2§:§my credentials§,§value§:§@S§}' => 'my credentials',
    '{§' . str_repeat('k', 60) . '§:§Api_Key§,§value§:§@S§}' => 'Api_Key',
    '{§label§:§API token§ ,  §value§:§@S§}' => 'API token',
    "{§label§:§DB passwd§\n  ,\n  §value§:§@S§}" => 'DB passwd',
];
foreach ($c12 as $tpl => $own) {
    $tpls = ['compact' => (string) $tpl, 'pretty' => str_replace(['{§', ',§', '§}'], ["{\n  §", ",\n  §", "§\n}"], (string) $tpl)];
    foreach ($tpls as $layout => $t) {
        foreach ($forms as $bs => $esc) {
            $in = qf(str_replace('@S', $S12, $t), $bs);
            n12_redacted('generic field (' . $layout . ', ' . $esc . ') `' . str_replace("\n", '\\n', $in) . '`', $in, [$S12], [$own]);
        }
    }
}
$c12keep = [
    '{§label§:§Log level§,§value§:§debug§}' => ['Log level', 'debug'],
    '{§type§:§text§,§value§:§hello§}' => ['text', 'hello'],
];
foreach ($c12keep as $tpl => $keep) {
    $tpls = ['compact' => (string) $tpl, 'pretty' => str_replace(['{§', ',§', '§}'], ["{\n  §", ",\n  §", "§\n}"], (string) $tpl)];
    foreach ($tpls as $layout => $t) {
        foreach ($forms as $bs => $esc) {
            $in = qf($t, $bs);
            n12_kept('ordinary generic field (' . $layout . ', ' . $esc . ') `' . str_replace("\n", '\\n', $in) . '`', $in, $keep);
        }
    }
}

echo "N13: quoted names holding backslash escapes\n";
$b13 = chr(92);
/** JSON-escapes a whole text once, as it appears inside another JSON string: backslash first, then the quote. */
$esc13 = static fn (string $s): string => str_replace([$b13, '"'], [$b13 . $b13, $b13 . '"'], $s);
$n13Names = [
    'unicode escape' => ['contrase' . $b13 . 'u00f1a_password', 's3cr3tVal9Q'],
    'windows path' => ['C:' . $b13 . $b13 . 'vault' . $b13 . $b13 . 'db_password', 's3cr3tVal9R'],
    'tab escape' => ['db' . $b13 . 'tpassword', 's3cr3tVal9S'],
];
foreach ($n13Names as $label => [$n, $sec]) {
    $shapes = [
        'compact name-first' => '{"name":"' . $n . '","value":"' . $sec . '"}',
        'pretty name-first' => "{\n  \"name\": \"{$n}\",\n  \"value\": \"{$sec}\"\n}",
    ];
    if ($label === 'unicode escape') {
        $shapes['compact value-first'] = '{"value":"' . $sec . '","name":"' . $n . '"}';
        $shapes['pretty value-first'] = "{\n  \"value\": \"{$sec}\",\n  \"name\": \"{$n}\"\n}";
    }
    foreach ($shapes as $shape => $plain) {
        n12_redacted("N13 {$label} {$shape} (plain) `" . str_replace("\n", '\\n', $plain) . '`', $plain, [$sec], [$n]);
        $once = $esc13($plain);
        n12_redacted("N13 {$label} {$shape} (escaped once) `" . str_replace("\n", '\\n', $once) . '`', $once, [$sec], [$esc13($n)]);
    }
}
$n13Plain = [
    'escaped slashes' => '{"name":"' . $b13 . '/var' . $b13 . '/log","value":"debug"}',
    'unicode escape' => '{"name":"LOG' . $b13 . 'u00f1","value":"debug"}',
    'windows path' => '{"name":"C:' . $b13 . $b13 . 'logs' . $b13 . $b13 . 'level","value":"debug"}',
];
foreach ($n13Plain as $label => $plain) {
    n12_kept("N13 ordinary {$label} (plain) `{$plain}`", $plain, ['debug']);
    $once = $esc13($plain);
    n12_kept("N13 ordinary {$label} (escaped once) `{$once}`", $once, ['debug']);
    $pretty = str_replace(['{"', '","', '"}', '":"'], ["{\n  \"", "\",\n  \"", "\"\n}", '": "'], $plain);
    n12_kept('N13 ordinary ' . $label . ' (pretty) `' . str_replace("\n", '\\n', $pretty) . '`', $pretty, ['debug']);
}

echo "N13: performance on escaped names\n";
$n13Timed = [
    'value x 120 times then a name of 43 \\u00f1 escapes, repeated' => [n12_fill(str_repeat('"value":"x"', 120) . ' "name":"' . str_repeat($b13 . 'u00f1', 43) . 'x"'), ['value']],
    'name of 300 backslashes, repeated' => [n12_fill('"name":"' . str_repeat($b13, 300) . 'x",'), ['name']],
];
foreach ($n13Timed as $label => [$timed, $words]) {
    assert_equal(58000, strlen($timed), "N13 precondition: {$label} has 58000 characters");
    $calls = [
        'clean' => '$t = HistoryText::clean($x, HistoryText::TEXT_MAX_CHARS)["text"];',
        'redact_input' => '$t = HistoryText::redact_input(["input" => $x])["input"];',
    ];
    foreach ($calls as $via => $call) {
        [$secs, $stdout] = n12_child($timed, $call);
        assert_true($secs !== null, "N13 {$label} via {$via}: finished without error inside the 20 s cap");
        assert_true($secs !== null && $secs < 2.0, sprintf('N13 %s via %s: took %s s (limit 2.0 s)', $label, $via, $secs === null ? 'over 20' : sprintf('%.3f', $secs)));
        $res = json_decode($stdout, true);
        assert_true(is_array($res) && ($res['wiped'] ?? true) === false, "N13 {$label} via {$via}: the result is not just [redacted]");
        foreach ($words as $w) {
            assert_true(is_array($res) && str_contains((string) ($res['text'] ?? ''), $w), "N13 {$label} via {$via}: '{$w}' survives");
        }
    }
}

$S = 'Zq7mW2xR8v';
$bH = chr(92);
$nl = static fn (string $s): string => str_replace("\n", '\\n', $s);

echo "H1: YAML block scalars\n";
$h1 = [
    'literal block, two lines' => ["password: |\n  {$S}\n  more2{$S}\nnext: ok", [$S], ['next: ok', 'password:']],
    'folded strip block' => ["password: >-\n  {$S}\nother: keep", [$S], ['other: keep']],
    'indicator with a comment' => ["password: |  # the db pass\n  {$S}\nnext: ok", [$S], ['next: ok']],
    'blank line inside the block' => ["db:\n  password: |\n    {$S}\n\n    S2line\n  user: app", [$S, 'S2line'], ['user: app', 'db:']],
    'keep chomping' => ["password: >+\n  {$S}\nnext: ok", [$S], ['next: ok']],
    'indent digit' => ["password: |2\n  {$S}\nnext: ok", [$S], ['next: ok']],
    'name/value, name first' => ["- name: DB_PASSWORD\n  value: |\n    {$S}\n  other: keep", [$S], ['name: DB_PASSWORD', 'other: keep']],
    'name/value, value first' => ["- value: |\n    {$S}\n  name: DB_PASSWORD", [$S], ['name: DB_PASSWORD']],
    // TranscriptRedactor's keyword rule takes `[redacted]\nnext:` as one value (an escaped \n is not whitespace), so only ` ok"}` of the next line stays.
    'escaped newlines in a JSON string' => ['{"content":"password: |' . $bH . 'n  ' . $S . $bH . 'nnext: ok"}', [$S], ['content', ' ok"}']],
    'escaped newlines, name/value' => ['{"content":"- name: DB_PASSWORD' . $bH . 'n  value: |' . $bH . 'n    ' . $S . $bH . 'n  other: keep"}', [$S], ['name: DB_PASSWORD', 'other: keep']],
];
foreach ($h1 as $label => [$in, $secrets, $keep]) {
    n12_redacted("H1 {$label} `" . $nl($in) . '`', $in, $secrets, $keep);
}
assert_true(str_contains($h1['escaped newlines in a JSON string'][0], $bH . 'n') && !str_contains($h1['escaped newlines in a JSON string'][0], "\n"), 'H1 precondition: the escaped form holds a literal backslash-n and no raw newline');
check_unchanged('H1 an ordinary block scalar `log_format: |\n  %h %l\nlevel: info`', "log_format: |\n  %h %l\nlevel: info");
$pipe = 'password: | grep x';
$pipeOut = hredact($pipe);
assert_true(is_string($pipeOut), "H1 `{$pipe}` does not crash");
assert_true(str_contains((string) $pipeOut, '[redacted]'), "H1 `{$pipe}` is still redacted by the plain key rule");
assert_equal($pipeOut, hredact((string) $pipeOut), "H1 redact is idempotent for `{$pipe}`");

echo "H2: dotted property names\n";
$h2 = [
    "fs.s3a.secret.key={$S}" => 'fs.s3a.secret.key',
    "fs.s3a.secret.key: {$S}" => 'fs.s3a.secret.key',
    "app.api.key = {$S}" => 'app.api.key',
];
foreach ($h2 as $in => $name) {
    n12_redacted("H2 `{$in}`", (string) $in, [$S], [$name]);
}
foreach (['app.log.level=debug', 'spring.main.banner-mode=off'] as $plain) {
    check_unchanged("H2 `{$plain}`", $plain);
}

echo "H3: XML name/value pairs and keyword elements\n";
$h3 = [
    'name/value pair' => ["<name>fs.s3a.secret.key</name><value>{$S}</value>", [$S], ['<name>fs.s3a.secret.key</name>', '</value>']],
    'Hadoop property, pretty' => ["<property>\n  <name>fs.s3a.secret.key</name>\n  <value>{$S}</value>\n</property>", [$S], ['<name>fs.s3a.secret.key</name>', '</property>']],
    'value with a space' => ['<name>db.password</name><value>Zq7m W2xR8v</value>', ['Zq7m', 'W2xR8v'], ['<name>db.password</name>']],
    'password element' => ["<password>{$S}</password>", [$S], ['</password>']],
    'dotted element' => ["<db.password>{$S}</db.password>", [$S], ['</db.password>']],
    'camelCase element' => ["<secretKey>{$S}</secretKey>", [$S], ['</secretKey>']],
];
foreach ($h3 as $label => [$in, $secrets, $keep]) {
    n12_redacted("H3 {$label} `" . $nl($in) . '`', $in, $secrets, $keep);
}
foreach (['<name>log.level</name><value>debug</value>', '<compass>north</compass>', 'replace <token> with your value'] as $plain) {
    check_unchanged("H3 `{$plain}`", $plain);
}

echo "H4: a keyword segment inside a quoted key\n";
$h4 = [
    '{"SecretString":"' . $S . '"}' => 'SecretString',
    '{"clientSecretValue": "' . $S . '"}' => 'clientSecretValue',
    '{"DB_PASSWORD_FILE_CONTENT":"' . $S . '"}' => 'DB_PASSWORD_FILE_CONTENT',
    "['ApiKeyValue' => '{$S}']" => 'ApiKeyValue',
    qf('{§SecretString§:§' . $S . '§}', 1) => 'SecretString',
];
assert_true(str_contains(qf('{§SecretString§:§x§}', 1), $bH . '"SecretString' . $bH . '"'), 'H4 precondition: the escaped form holds backslash-quote');
foreach ($h4 as $in => $name) {
    n12_redacted("H4 `{$in}`", (string) $in, [$S], [$name]);
}
foreach (['{"input_tokens": 1234, "output_tokens": 56}', '{"max_tokens":"4096"}', '{"tokenizer":"bpe"}', '{"passed":"5"}', '{"tokenCount": 12}', '{"bypassCache": true}', 'tests passed: 5'] as $plain) {
    check_unchanged("H4 `{$plain}`", $plain);
}

echo "H5: PHP concatenation in a secret value\n";
$h5 = [
    "'password' => \$x . '{$S}'",
    "'password' => 'pre' . '{$S}',",
    "define('DB_PASSWORD', \$a . '{$S}');",
    "\$password = \$x . '{$S}';",
];
foreach ($h5 as $in) {
    n12_redacted("H5 `{$in}`", $in, [$S]);
}

echo "H6: value-first values holding a comma\n";
n12_redacted('H6 `' . $nl("- value: ab,cd{$S}\n  name: DB_PASSWORD") . '`', "- value: ab,cd{$S}\n  name: DB_PASSWORD", ['ab', 'cd' . $S], ['name: DB_PASSWORD']);
n12_redacted('H6 `{"value":123,"name":"DB_PASSWORD"}`', '{"value":123,"name":"DB_PASSWORD"}', ['123'], ['"name"', 'DB_PASSWORD']);

echo "H7: performance on the new shapes\n";
$h7 = [
    'a) password: | then indented lines' => ['password: |' . "\n" . n12_fill("  line\n", 58000 - 12), 'password'],
    'b)  value: | repeated' => [n12_fill(" value: |\n"), 'value'],
    'c) <name>secret</name><value>x repeated' => [n12_fill('<name>secret</name><value>x'), 'name'],
    'd) "aSecretB": repeated' => [n12_fill('"aSecretB":'), 'aSecretB'],
    "e) 'password' => \$x .  repeated" => [n12_fill("'password' => \$x . "), 'password'],
    'f) value: then a, repeated' => ['value: ' . n12_fill('a,', 58000 - 7), 'value'],
    'g) name/value block scalar repeated' => [n12_fill("- name: DB_PASSWORD\n  value: |\n    x\n"), 'name'],
    'h) <password>x repeated' => [n12_fill('<password>x'), 'password'],
    'i) escaped block indicator then 58000 a, no closing quote' => ['{"content":"password: |' . $bH . 'n  ' . str_repeat('a', 58000), 'content'],
    'j) escaped block scalar repeated' => [n12_fill('password: |' . $bH . 'n  x' . $bH . 'n'), 'password'],
];
foreach ($h7 as $label => [$timed, $word]) {
    assert_true(strlen($timed) >= 58000, "H7 precondition: {$label} has at least 58000 characters");
    $calls = [
        'clean' => '$t = HistoryText::clean($x, HistoryText::TEXT_MAX_CHARS)["text"];',
        'redact_input' => '$t = HistoryText::redact_input(["input" => $x])["input"];',
    ];
    foreach ($calls as $via => $call) {
        [$secs, $stdout] = n12_child($timed, $call);
        assert_true($secs !== null, "H7 {$label} via {$via}: finished without error inside the 20 s cap");
        assert_true($secs !== null && $secs < 2.0, sprintf('H7 %s via %s: took %s s (limit 2.0 s)', $label, $via, $secs === null ? 'over 20' : sprintf('%.3f', $secs)));
        $res = json_decode($stdout, true);
        assert_true(is_array($res) && ($res['wiped'] ?? true) === false, "H7 {$label} via {$via}: the result is not just [redacted]");
        assert_true(is_array($res) && str_contains((string) ($res['text'] ?? ''), $word), "H7 {$label} via {$via}: '{$word}' survives in the first 400 characters");
    }
}

echo "H8: gutters, XML siblings and attributes, value-first commas, PHP newline concat, mid-key words\n";
$ar = "\u{2192}";
$bT = $bH . 't';
$gut = static fn (string $s): string => str_replace(["\n", "\t"], [$bH . 'n', $bT], $s);
$h8 = [
    'F1 arrow gutter raw' => ["     3{$ar}  password: |\n     4{$ar}    {$S}\n     5{$ar}  user: app", [$S], ['user: app']],
    'F1 tab gutter raw' => ["     1\tpassword: |\n     2\t  {$S}\n     3\tuser: app", [$S], ['user: app']],
    'F1 arrow gutter escaped' => ['{"content":"' . $gut("     3{$ar}  password: |\n     4{$ar}    {$S}\n     5{$ar}  user: app") . '"}', [$S], ['user: app']],
    'F1 tab gutter escaped' => ['{"content":"' . $gut("     1\tpassword: |\n     2\t  {$S}\n     3\tuser: app") . '"}', [$S], ['user: app']],
    'F1 gutter name/value pair' => ["     1{$ar}  - name: DB_PASSWORD\n     2{$ar}    value: |\n     3{$ar}      {$S}\n     4{$ar}    other: keep", [$S], ['name: DB_PASSWORD', 'other: keep']],
    'F1 tab gutter name/value pair' => ["     1\t- name: DB_PASSWORD\n     2\t  value: |\n     3\t    {$S}\n     4\t  other: keep", [$S], ['name: DB_PASSWORD', 'other: keep']],
    'F2 sibling element' => ["<property>\n  <name>fs.s3a.secret.key</name>\n  <description>x</description>\n  <value>{$S}</value>\n</property>", [$S], ['<description>x</description>', '<name>fs.s3a.secret.key</name>']],
    'F2 three siblings' => ["<name>fs.s3a.secret.key</name><description>a</description><final>true</final><source>b</source><value>{$S}</value>", [$S], ['<description>a</description>', '<source>b</source>']],
    'F2 sibling, escaped newlines' => ['{"content":"' . $gut("<property>\n  <name>fs.s3a.secret.key</name>\n  <description>x</description>\n  <value>{$S}</value>\n</property>") . '"}', [$S], ['<description>x</description>']],
    'F3 value-first, comma then more' => ["- value: ab,cd={$S}\n  name: DB_PASSWORD", [$S], ['name: DB_PASSWORD']],
    'F4 PHP concat across a newline, array' => ["'password' => \$x\n    . '{$S}',", [$S], []],
    'F4 PHP concat across a newline, define' => ["define('DB_PASSWORD', \$a\n  . '{$S}');", [$S], []],
    'F5 attribute element' => ["<password type=\"plain\">{$S}</password>", [$S], ['</password>']],
    'F5 dotted attribute element' => ["<db.password encrypted=\"false\">{$S}</db.password>", [$S], ['</db.password>']],
    'F6 SecretString' => ['{"SecretString":"' . $S . '"}', [$S], ['SecretString']],
    'F6 clientSecretValue' => ['{"clientSecretValue":"' . $S . '"}', [$S], ['clientSecretValue']],
];
foreach ($h8 as $label => [$in, $secrets, $keep]) {
    n12_redacted("H8 {$label} `" . $nl(str_replace("\t", '\\t', $in)) . '`', $in, $secrets, $keep);
}
assert_true(!str_contains($h8['F1 arrow gutter escaped'][0], "\n") && str_contains($h8['F1 arrow gutter escaped'][0], $bH . 'n'), 'H8 precondition: the escaped gutter form has literal backslash-n and no raw newline');
assert_true(!str_contains($h8['F1 tab gutter escaped'][0], "\t") && str_contains($h8['F1 tab gutter escaped'][0], $bT), 'H8 precondition: the escaped tab form has literal backslash-t and no raw tab');
$h8Kept = [
    'F2 plain name/description/value' => ['<name>log.level</name><description>d</description><value>debug</value>', ['debug', '<description>d</description>']],
    'F5 passwordless' => ['<passwordless mode="x">hello</passwordless>', ['hello', '<passwordless mode="x">']],
    'F6 token_type' => ['{"token_type":"bearer"}', ['bearer']],
    'F6 secretName' => ['{"secretName":"prod-db"}', ['prod-db']],
    'F6 secretArn' => ['{"secretArn":"arn:aws:x"}', ['arn:aws:x']],
    'F6 PasswordPolicy' => ['{"PasswordPolicy":"strict"}', ['strict']],
    'F6 camel SecretId' => ['{"SecretId":"prod-db"}', ['prod-db']],
];
foreach ($h8Kept as $label => [$in, $keep]) {
    n12_kept("H8 {$label} `{$in}`", $in, $keep);
}

n12_redacted('H8 secret_id (a Vault credential) stays redacted', '{"secret_id":"6a174c20-f6de-a53c-74d2-6018fcceff64"}', ['6a174c20-f6de-a53c-74d2-6018fcceff64'], []);
n12_redacted('H8 api_key_id stays redacted', '{"api_key_id":"Zq7mW2xR8v"}', ['Zq7mW2xR8v'], []);

foreach (["password: x\n. Next sentence" => "\n. Next sentence", "password: foo\n.env is ignored" => "\n.env is ignored", "api_key = abc\n.gitignore lists" => "\n.gitignore lists"] as $in => $tail) {
    assert_true(str_contains(HistoryText::redact($in), $tail), 'H8 a dot line after a value is kept: ' . json_encode($in));
}

foreach (["\$password = \"firstHalf\" .\n    \"Zq7mW2xR8v\";", "'password' => \$x\n.\n'Zq7mW2xR8v',"] as $in) {
    n12_redacted('H8 concat with a newline after the dot ' . json_encode($in), $in, ['Zq7mW2xR8v'], []);
}

echo "H8: performance\n";
$h8t = [
    'arrow gutter lines repeated' => [n12_fill("     3{$ar}  password: |\n     4{$ar}    x\n"), 'password'],
    'tab gutter lines repeated' => [n12_fill("     1\tpassword: |\n     2\t  x\n"), 'password'],
    'escaped gutter lines repeated' => [n12_fill('     3' . $ar . '  password: |' . $bH . 'n     4' . $ar . '    x' . $bH . 'n'), 'password'],
    'gutter name/value repeated' => [n12_fill("     1{$ar}  - name: DB_PASSWORD\n     2{$ar}    value: |\n     3{$ar}      x\n"), 'name'],
    '<name>secret</name><description> repeated' => [n12_fill('<name>secret</name><description>'), 'name'],
];
foreach ($h8t as $label => [$timed, $word]) {
    assert_true(strlen($timed) >= 58000, "H8 precondition: {$label} has at least 58000 characters");
    $calls = [
        'clean' => '$t = HistoryText::clean($x, HistoryText::TEXT_MAX_CHARS)["text"];',
        'redact_input' => '$t = HistoryText::redact_input(["input" => $x])["input"];',
    ];
    foreach ($calls as $via => $call) {
        [$secs, $stdout] = n12_child($timed, $call);
        assert_true($secs !== null, "H8 {$label} via {$via}: finished without error inside the 20 s cap");
        assert_true($secs !== null && $secs < 2.0, sprintf('H8 %s via %s: took %s s (limit 2.0 s)', $label, $via, $secs === null ? 'over 20' : sprintf('%.3f', $secs)));
        $res = json_decode($stdout, true);
        assert_true(is_array($res) && ($res['wiped'] ?? true) === false, "H8 {$label} via {$via}: the result is not just [redacted]");
        assert_true(is_array($res) && str_contains((string) ($res['text'] ?? ''), $word), "H8 {$label} via {$via}: '{$word}' survives in the first 400 characters");
    }
}

echo "H9: escaped consecutive block scalars, diff prefixes, node properties, dotted key words\n";
$S2 = 'Zq7mW2xR8w';
$e = static fn (string $s): string => '{"content":"' . str_replace("\n", $bH . 'n', $s) . '"}';
$h9 = [
    'G1 raw two pairs (guard)' => ["- name: DB_PASSWORD\n  value: |\n    {$S}\n- name: API_TOKEN\n  value: |\n    {$S2}\n", [$S, $S2], ['name: DB_PASSWORD', '- name: API_TOKEN']],
    'G1 escaped two pairs' => ['{"c":"' . $nl("- name: DB_PASSWORD\n  value: |\n    {$S}\n- name: API_TOKEN\n  value: |\n    {$S2}\n") . '"}', [$S, $S2], ['name: DB_PASSWORD', '- name: API_TOKEN']],
    'G1 escaped three pairs' => ['{"c":"' . $nl("- name: DB_PASSWORD\n  value: |\n    {$S}\n- name: API_TOKEN\n  value: |\n    {$S2}\n- name: AUTH_SECRET\n  value: |\n    {$S}\n") . '"}', [$S, $S2], ['name: DB_PASSWORD', '- name: API_TOKEN', '- name: AUTH_SECRET']],
    'G2 plus prefix' => ["+password: |\n+  {$S}\n+user: app\n", [$S], ['+user: app']],
    'G2 minus prefix' => ["-password: |\n-  {$S}\n-user: app\n", [$S], ['-user: app']],
    'G2 context prefix' => [" password: |\n   {$S}\n user: app\n", [$S], ['user: app']],
    'G2 plus escaped' => [$e("+password: |\n+  {$S}\n+user: app\n"), [$S], ['app']],
    'G2 minus escaped' => [$e("-password: |\n-  {$S}\n-user: app\n"), [$S], ['app']],
    'G2 context escaped' => [$e(" password: |\n   {$S}\n user: app\n"), [$S], ['user: app']],
    'G3 !!str' => ["password: !!str |\n  {$S}\nuser: app\n", [$S], ['user: app']],
    'G3 anchor' => ["password: &a |\n  {$S}\nuser: app\n", [$S], ['user: app']],
    'G3 tag anchor folded strip' => ["password: !!str &a >-\n  {$S}\nuser: app\n", [$S], ['user: app']],
    'G3 name/value pair' => ["- name: DB_PASSWORD\n  value: !!str |\n    {$S}\n  other: keep\n", [$S], ['name: DB_PASSWORD', 'other: keep']],
    'G3 !!str escaped' => [$e("password: !!str |\n  {$S}\nuser: app\n"), [$S], ['app']],
    'G3 anchor escaped' => [$e("password: &a |\n  {$S}\nuser: app\n"), [$S], ['app']],
    'G3 tag anchor folded strip escaped' => [$e("password: !!str &a >-\n  {$S}\nuser: app\n"), [$S], ['app']],
    'G3 name/value pair escaped' => [$e("- name: DB_PASSWORD\n  value: !!str |\n    {$S}\n  other: keep\n"), [$S], ['name: DB_PASSWORD', 'other: keep']],
    'G4 json app.api.key' => ['{"name":"app.api.key","value":"' . $S . '"}', [$S], ['app.api.key']],
    'G4 json aws.access.key' => ['{"name":"aws.access.key","value":"' . $S . '"}', [$S], ['aws.access.key']],
    'G4 xml app.api.key' => ["<name>app.api.key</name><value>{$S}</value>", [$S], ['<name>app.api.key</name>']],
];
foreach ($h9 as $label => [$in, $secrets, $keep]) {
    n12_redacted("H9 {$label} `" . $nl($in) . '`', $in, $secrets, $keep);
}
foreach ([
    'name/value app.api.key' => [['name' => 'app.api.key', 'value' => $S]],
    'api.key' => [['api.key' => $S]],
    'access.key' => [['access.key' => $S]],
] as $label => [$input]) {
    assert_true(!str_contains(json_encode(HistoryText::redact_input($input)), $S), "H9 redact_input: '{$S}' is gone for {$label}");
}
$h9k = HistoryText::redact_input(['name' => 'app.log.level', 'value' => 'debug']);
assert_true(str_contains(json_encode($h9k), 'debug'), 'H9 redact_input: app.log.level keeps debug');
assert_equal(['key' => 'x'], HistoryText::redact_input(['key' => 'x']), 'H9 redact_input: a plain key is unaffected');

echo "H9: performance\n";
$h9t = [
    'node properties without indicator' => [n12_fill('password: !!str &a '), 'password'],
    'plus prefixed block scalar repeated' => [n12_fill("+password: |\n+  x\n"), 'password'],
    'escaped name/value block scalars repeated' => [n12_fill('- name: DB_PASSWORD' . $bH . 'n  value: |' . $bH . 'n    x' . $bH . 'n'), 'name'],
];
foreach ($h9t as $label => [$timed, $word]) {
    assert_true(strlen($timed) >= 58000, "H9 precondition: {$label} has at least 58000 characters");
    $calls = [
        'clean' => '$t = HistoryText::clean($x, HistoryText::TEXT_MAX_CHARS)["text"];',
        'redact_input' => '$t = HistoryText::redact_input(["input" => $x])["input"];',
    ];
    foreach ($calls as $via => $call) {
        [$secs, $stdout] = n12_child($timed, $call);
        assert_true($secs !== null, "H9 {$label} via {$via}: finished without error inside the 20 s cap");
        assert_true($secs !== null && $secs < 2.0, sprintf('H9 %s via %s: took %s s (limit 2.0 s)', $label, $via, $secs === null ? 'over 20' : sprintf('%.3f', $secs)));
        $res = json_decode($stdout, true);
        assert_true(is_array($res) && ($res['wiped'] ?? true) === false, "H9 {$label} via {$via}: the result is not just [redacted]");
        assert_true(is_array($res) && str_contains((string) ($res['text'] ?? ''), $word), "H9 {$label} via {$via}: '{$word}' survives in the first 400 characters");
    }
}

echo "H10: per-line diff prefixes\n";
$OLD = 'Zq7mW2xR8o';
$h10 = [
    'a context header, -/+ body' => [" password: |\n-  {$OLD}\n+  {$S}\n user: app\n", [$OLD, $S], ['user: app']],
    'b plus header, context body' => ["+password: |\n   {$S}\n+user: app\n", [$S], ['+user: app']],
    'b minus header, context body' => ["-password: |\n   {$S}\n-user: app\n", [$S], ['-user: app']],
    'c full unified hunk' => ["@@ -1,3 +1,3 @@\n db:\n-  password: |\n-    {$OLD}\n+  password: |\n+    {$S}\n   user: app\n", [$OLD, $S], ['user: app']],
    'a context header, -/+ body escaped' => [$e(" password: |\n-  {$OLD}\n+  {$S}\n user: app\n"), [$OLD, $S], []],
    'b plus header, context body escaped' => [$e("+password: |\n   {$S}\n+user: app\n"), [$S], []],
    'b minus header, context body escaped' => [$e("-password: |\n   {$S}\n-user: app\n"), [$S], []],
    'c full unified hunk escaped' => [$e("@@ -1,3 +1,3 @@\n db:\n-  password: |\n-    {$OLD}\n+  password: |\n+    {$S}\n   user: app\n"), [$OLD, $S], []],
    'd plain guard' => ["password: |\n  {$S}\nuser: app\n", [$S], ['user: app']],
    'd number gutter guard' => ["     3{$ar}  password: |\n     4{$ar}    {$S}\n     5{$ar}  user: app", [$S], ['user: app']],
    'd list item guard' => ["- value: |\n    {$S}\n  name: DB_PASSWORD", [$S], ['name: DB_PASSWORD']],
];
foreach ($h10 as $label => [$in, $secrets, $keep]) {
    n12_redacted("H10 {$label} `" . $nl($in) . '`', $in, $secrets, $keep);
}

echo "H10: performance\n";
$timed = n12_fill(" password: |\n-  x\n+  x\n");
assert_true(strlen($timed) >= 58000, 'H10 precondition: the mixed-prefix input has at least 58000 characters');
foreach ([
    'clean' => '$t = HistoryText::clean($x, HistoryText::TEXT_MAX_CHARS)["text"];',
    'redact_input' => '$t = HistoryText::redact_input(["input" => $x])["input"];',
] as $via => $call) {
    [$secs, $stdout] = n12_child($timed, $call);
    assert_true($secs !== null, "H10 mixed prefixes via {$via}: finished without error inside the 20 s cap");
    assert_true($secs !== null && $secs < 2.0, sprintf('H10 mixed prefixes via %s: took %s s (limit 2.0 s)', $via, $secs === null ? 'over 20' : sprintf('%.3f', $secs)));
    $res = json_decode($stdout, true);
    assert_true(is_array($res) && ($res['wiped'] ?? true) === false, "H10 mixed prefixes via {$via}: the result is not just [redacted]");
    assert_true(is_array($res) && str_contains((string) ($res['text'] ?? ''), 'password'), "H10 mixed prefixes via {$via}: 'password' survives in the first 400 characters");
}

echo "H11: passphrase keyword and long XML values\n";
$h11 = [
    'P passphrase=' => ["passphrase={$S}", [$S], []],
    'P PASSPHRASE:' => ["PASSPHRASE: {$S}", [$S], []],
    'P export SSH_PASSPHRASE' => ["export SSH_PASSPHRASE={$S}", [$S], []],
    'P PHP array' => ["'passphrase' => '{$S}'", [$S], []],
    'P define' => ["define('DB_PASSPHRASE', '{$S}');", [$S], []],
    'P JSON' => ['{"passphrase":"' . $S . '"}', [$S], ['"passphrase"']],
    'P YAML' => ["passphrase: {$S}\nuser: app\n", [$S], ['user: app']],
    'P XML' => ["<passphrase>{$S}</passphrase>", [$S], ['</passphrase>']],
];
foreach ($h11 as $label => [$in, $secrets, $keep]) {
    n12_redacted("H11 {$label} `" . $nl($in) . '`', $in, $secrets, $keep);
}
foreach (['tests passed: 5' => ['tests passed: 5'], 'enter a passphrase to continue' => ['enter a passphrase to continue']] as $in => $keep) {
    n12_kept("H11 prose `{$in}`", $in, $keep);
}
foreach ([2001, 5000, 10000] as $len) {
    $val = $S . substr(str_repeat('lorem ipsum dolor ', intdiv($len, 18) + 1), 0, $len) . $S;
    $x11 = [
        "X {$len} password" => ["<password>{$val}</password>", []],
        "X {$len} name/value" => ["<name>fs.s3a.secret.key</name><value>{$val}</value>", ['<name>fs.s3a.secret.key</name>']],
        "X {$len} password CDATA" => ["<password><![CDATA[{$val}]]></password>", []],
        "X {$len} name/value CDATA" => ["<name>secret</name><value><![CDATA[{$val}]]></value>", ['<name>secret</name>']],
    ];
    foreach ($x11 as $label => [$in, $keep]) {
        n12_redacted("H11 {$label}", $in, [$S], $keep);
    }
}

echo "H11: performance\n";
$h11t = [
    'unclosed password CDATA repeated' => [n12_fill('<password><![CDATA['), 'password'],
    'password with long text between repeated' => [n12_fill('<password>' . str_repeat('lorem ipsum ', 200)), 'password'],
    'name/value CDATA repeated' => [n12_fill('<name>secret</name><value><![CDATA['), 'name'],
];
foreach ($h11t as $label => [$timed, $word]) {
    assert_true(strlen($timed) >= 58000, "H11 precondition: {$label} has at least 58000 characters");
    foreach ([
        'clean' => '$t = HistoryText::clean($x, HistoryText::TEXT_MAX_CHARS)["text"];',
        'redact_input' => '$t = HistoryText::redact_input(["input" => $x])["input"];',
    ] as $via => $call) {
        [$secs, $stdout] = n12_child($timed, $call);
        assert_true($secs !== null, "H11 {$label} via {$via}: finished without error inside the 20 s cap");
        assert_true($secs !== null && $secs < 2.0, sprintf('H11 %s via %s: took %s s (limit 2.0 s)', $label, $via, $secs === null ? 'over 20' : sprintf('%.3f', $secs)));
        $res = json_decode($stdout, true);
        assert_true(is_array($res) && ($res['wiped'] ?? true) === false, "H11 {$label} via {$via}: the result is not just [redacted]");
        assert_true(is_array($res) && str_contains((string) ($res['text'] ?? ''), $word), "H11 {$label} via {$via}: '{$word}' survives in the first 400 characters");
    }
}

$bigStart = hrtime(true);
HistoryText::redact(n12_fill('<password><![CDATA[a]b]', 232000));
$bigSecs = (hrtime(true) - $bigStart) / 1e9;
assert_true($bigSecs < 1.5, sprintf('H11 unclosed CDATA repeated to 232000 characters through redact(): took %.3f s (limit 1.5 s; an unbounded scan took 1.8 s)', $bigSecs));

foreach ([
    'two CDATA sections' => ['<password><![CDATA[x]]><![CDATA[Zq7mW2xR8v]]></password>', '<password>'],
    'a closer inside the body' => ['<password><![CDATA[a]]>Zq7mW2xR8v]]></password>', '<password>'],
    'CDATA then text' => ['<password><![CDATA[x]]>Zq7mW2xR8v</password>', '<password>'],
    'name/value two CDATA sections' => ['<name>secret</name><value><![CDATA[x]]><![CDATA[Zq7mW2xR8v]]></value>', '<name>secret</name>'],
] as $label => [$in, $keep]) {
    n12_redacted("H11 {$label}", $in, ['Zq7mW2xR8v'], [$keep]);
}

$ansiE = "\x1b[33m";
$ansiR = "\x1b[0m";
foreach ([
    'ANSI coloured key' => ["{$ansiE}password:{$ansiR} |\n  Zq7mW2xR8v\nuser: app\n", 'user: app'],
    'ANSI coloured diff' => ["{$ansiE}+password: |{$ansiR}\n+  Zq7mW2xR8v\n+user: app\n", '+user: app'],
] as $label => [$in, $keep]) {
    n12_redacted("H12 {$label}", $in, ['Zq7mW2xR8v'], [$keep]);
}

test_exit();
