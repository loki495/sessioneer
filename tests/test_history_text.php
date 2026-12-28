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
 *  - H13: block scalars and concatenation under JSON-in-JSON, grep/ripgrep prefixes, JSON-escaped ANSI,
 *    value-first long bodies and an echoed escaped string; idempotence and linear time.
 *  - H19 (C1): grep output with a secret block scalar at JSON depth 2 and 3, and its variants.
 *  - H20 (C2): a ' or b' lead, at the start or after a raw LF, before one-level-escaped grep or diff text.
 *  - H21 (C3): a raw CR not followed by LF becomes LF; block scalars with lone CR line ends.
 *  - H22 (C4): a block-head comment with backslash escapes after an unmatched quote, gutters, and the pinned
 *    accepted sibling loss with an `out: ` lead.
 *  - H23: timing of the H19 to H22 shapes at 58000 and 116000 bytes, bounded growth.
 *  - H24 (C3a): a lone CR inside a secret block body line (plain, grep, diff `+`, `cat -n`, list item, `>-`) does
 *    not let the text after it escape redaction; non-secret controls change only CR to LF; timing.
 *  - H25 (C3b): a block-head comment on a lone-CR-separated head ends at the first CR or LF, so text after it up
 *    to a later LF is not over-redacted; prefixes, comments, grep, long runs, controls and timing.
 *  - H26 (C3c): inside JSON-encoded text (depth 1 and 2) a head comment holding an escaped lone `\r` still ends at
 *    the escaped `\n`, so the escaped body is redacted; controls and timing.
 *  - H27: a raw lone CR right before a secret block head (after a `- ` list item, before a grep-prefixed head,
 *    before an indented head) does not let the block body escape; siblings stay, controls, idempotence, timing.
 *    B1: a prefix before the CR; P1: a `+`/`-` lead before the CR and a gutter- or diff-prefixed head after it;
 *    S1: a gutter before the CR and a head indented with plain spaces whose body lines carry the gutter;
 *    R3: a `+`/`-` lead (spinner frame, diff-like) before the CR does not eat a column of a minimally indented body;
 *    R4: the same lead with a `|1` indicator and a more-indented first line, and long blank-line runs after the head.
 *  - H28 (accepted limit, pinned): a plain-comment block head inside an escaped fragment with no JSON string
 *    (`$ printf 'password: | # c\\n  S\\nuser: app\\n' > f && cat f`, or bare text) followed by a raw line break
 *    is redacted from the head to that raw break, so the escaped siblings and the rest of the raw line are lost; the
 *    secret is always removed and later raw lines stay. Comment-free forms, double-quoted printf forms, the form with
 *    no trailing raw break, raw comments holding `\\n` and plain YAML keep their exact outputs. Also the
 *    `pass:|#pass:|#"pass:` idempotence family, a seeded idempotence fuzz and an advisory 1 s guard at 200 and
 *    400 KB. A fix that defers the head to keep the tail leaked in review, so test any fix against: a bare quote in
 *    a body line, an indentation indicator, later heads on the same raw line, a grep-lead-only line, a regex error
 *    read as no body, quadratic time on lone-CR lines, and the H28b shapes.
 *  - H28b: fail closed for the same commented escaped head after leading spaces or a lone CR (B1), and with blank
 *    raw lines between the head line and an indented secret line (B2): the secret is gone, a marker stays.
 *  - H29: fail closed for the comment-free forms of the H28b shapes. H29a: an escaped block body after spaces
 *    before the quote or head (`  $ printf '`, `    printf '`, `  x = '`, `  - '`, `  - `, 1, 2 or 4 spaces) or
 *    after spaces and a lone CR (`  \rpassword: |\\n  S`, ` \rsecret:>\\n S`) loses its secret; matrix members
 *    already redacted keep their exact output. H29b: blank raw lines (LF, CRLF, lone CR, grep `f.yml-2-`, diff,
 *    gutter, space-only) between an escaped-break head line and an indented raw line do not let the secret through;
 *    H29b3 the same after a head indented by spaces (`  password: |\\n  b\\n\n\n  S\n`, LF, CRLF, lone CR).
 *    H29c: ordinary text (prose, code, shell, YAML, diffs, grep, `cat -n`, CRLF) and near-miss controls keep their
 *    exact output. H29d: 200 KB of these shapes finishes in under 1 s and 400 KB in under 2 s, with no secret.
 *    Still leaking, outside the contract: an arrow gutter at a raw line start (`1→password: |\\n  S`), a raw body
 *    after an escaped head with no escaped break before it (`password: |\\n  b\n  S`), and escaped grep blocks whose
 *    body lines carry the grep prefix, one or two backslashes deep, which have no raw extension
 *    (`f.yml:1:password: |\\nf.yml-2-  b\\n\nf.yml-3-  S\n`). Also leaking at 342d943: a raw-tab `cat -n` gutter
 *    before an escaped second head and its body (`  password: |\\n b\\n  12\tpassword: |\\n13\t  S\\nuser: x\\n\n`,
 *    `1\t- password: |\\n12\t  password: |\\n13\t-  S\\nuser: x\\n\n`, `\t` a raw tab); CRLF endings of the escaped
 *    shape (`  password: |\\n  S\r\n`, ` password: |\\n S\r\n`); a raw head, a blank line, then a body line starting
 *    with a lone CR (`pass:|\n\r S`); a head after an escaped break with a raw-line body (`-\\napikey:|\n S`); and a
 *    tab-indented escaped body (`apikey:|\\n\tS`).
 *    Accepted limits: A2 after a secret escaped block whose last escaped break meets a raw break, the raw lines that
 *    follow are read as body and removed: column-0 `- item` and `+ added` lines, grep context and gutter lines, later
 *    indented paragraphs, and a same-indent sibling (`  password: |\\n    x\\n  user: app\n` loses `user: app`).
 *    A3 beyond about 150K to 200K blank lines pcre.backtrack_limit makes redact() return only the marker (fail
 *    closed); an escaped head followed by many short raw lines reaches it from about 200 KB (blank lines) to 335 KB
 *    (short indented lines), where 342d943 stayed past 450 KB. Callers cap input near 58K.
 *    A5 a lone CR inside a raw line after the raw tail leaks a second head's body, which 342d943 redacted: the raw
 *    tail treats a lone CR as a line separator, so the first pass ends mid-line and the second head has no start
 *    anchor; after CR becomes LF the body is under-indented (`password: |\\n\n a\rtoken: |\\n  \rS`,
 *    `password: |\\n\n -\rtoken: |\\n- S`, the same with `+`, the two-backslash form
 *    `password: |\\\\n\n a\rtoken: |\\\\n  \rS` and the escaped-CRLF form `password: |\\r\\n\r\n a\rtoken: |\\r\\n  \rS`).
 *  - H30: fail closed for a second head after an escaped block, the sentinel (first) head always redacted. H30a: a second head ended
 *    by a lone CR, then a blank or space-only line ending in LF or CRLF, then a raw body; the pure CRLF form stays
 *    redacted. H30b: a second head whose body carries a `+`/`-` column the first block lacks.
 *    H30c: spaces or tabs after the final escaped break before the raw break (one or two backslashes, LF, CRLF,
 *    with or without a blank line). H30d: siblings after those shapes that 342d943 kept stay. H30e: near-miss and
 *    ordinary texts keep their exact 342d943 output. H30f: 200 KB in under 1 s and 400 KB in under 2 s, no secret.
 *  - Accepted limits, deliberately not tested: C2 any other lead text (`out: `, `['`, `= '`) before escaped grep
 *    or diff text; C3 a JSON-escaped lone `\r`; C5 a head decoded one level too deep (R1); C6 text holding a
 *    foreign `[redacted]|#` loses its comment (no leak); B2 an under-indented list-item head after a lone CR
 *    (`x\r- password: |\n  S\nuser: app\n`, `x\r  - password: |\n    S\n  user: app\n`) leaks like its LF form,
 *    which is invalid YAML, also after a gutter (`12\tx\r  - password: |\n13\t    S\n14\t  user: app\n`). A3 a
 *    gutter lead, a lone CR and a diff `+` head whose body lines carry the gutter
 *    (`12\tx\r+  password: |\n13\t+    S\n14\t+  user: app\n`) leaks like its LF form. P1 after a lone CR: a grep
 *    prefix at the raw start and a head with the same grep prefix loses its sibling, as before; diff-context-space
 *    leads and under-indented bodies behave like their LF forms (`" x\rpassword: |\n   S\n user: app\n"`,
 *    `"f.yml:3:x\r  password: |\nf.yml-4-  S\n"`), as do the fuzz inputs `"password:\r |\n S\n"` and
 *    `"[redacted]\r\n \r4-password: |- \n- S\n"`.
 *    Also accepted after a lone CR, each over-redacting or matching its CR-as-LF form:
 *    - A padded `cat -n` gutter lead with an empty-body head (`"     1\tx\rpassword: |\n- user: app\n"`): the diff lead
 *      takes a padding space, so later lines starting with a space, `+` or `-` are read as body and erased; no leak.
 *    - An empty body after a gutter lead loses the gutter siblings
 *      (`"     1\tx\rpassword: |\n     2\tuser: app\n     3\thost: db\n"`), exactly like its CR-as-LF form.
 *    - An outer empty-body head followed by a line starting with a lone CR and an inner head
 *      (`"password: |\n\r  token: |\n  Zq7mW2xR8v\nuser: app\n"`) leaks: a body line starting with a lone CR ends
 *      the block in the first pass.
 *    - A sibling with whitespace before a lone CR is read as body (`"\t\rtoken:|\n \ruser: app"`); over-redaction.
 *    - The fail-closed fallback to the bare `[redacted]`: space-only or CRLF blank lines after a CR-path head with
 *      no body from about 90000 lines, and gutter blank lines after a gutter CR-path head from about 37000 lines.
 *    - The list-marker give-up over-redacts (`"-\r- password: |\n-  user: app\n"`), as do a whitespace-only lead
 *      (`"+  \r+ password: |"`) and a line indented exactly one space after a `+`/`-` lead and a CR-path head,
 *      which is read as body.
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

echo "H13: long tail\n";
$S13 = 'Zq7mW2xR8v';
$j1 = static fn (string $t): string => json_encode($t);
$j2 = static fn (string $t): string => json_encode(json_encode($t));
$filler15 = str_repeat("    line of filler text here\n", 15);
$filler150 = str_repeat("    line of filler text here\n", 150);
$h13 = [
    'C1 json in json' => [$j2("password: |\n  {$S13}\nuser: app\n"), 'user: app'],
    'C1 three levels' => [json_encode(json_encode(json_encode("password: |\n  {$S13}\nuser: app\n"))), 'user: app'],
    'C1 crlf' => [$j2("password: |\r\n  {$S13}\r\nuser: app\r\n"), 'user: app'],
    'C1 cat -n gutter' => [$j2("     3\tpassword: |\n     4\t  {$S13}\n     5\tuser: app\n"), 'user: app'],
    'C2 grep context raw' => ["f.yml-3-password: |\nf.yml-4-  {$S13}\nf.yml-5-user: app\n", 'f.yml-5-user: app'],
    'C2 grep context json' => [$j1("f.yml-3-password: |\nf.yml-4-  {$S13}\nf.yml-5-user: app\n"), 'f.yml-5-user: app'],
    'C2 grep match line raw' => ["f.yml:3:password: |\nf.yml-4-  {$S13}\n", null],
    'C2 grep match line json' => [$j1("f.yml:3:password: |\nf.yml-4-  {$S13}\n"), null],
    'C2 no line numbers raw' => ["f.yml:password: |\nf.yml-  {$S13}\nf.yml-user: app\n", 'f.yml-user: app'],
    'C2 no line numbers json' => [$j1("f.yml:password: |\nf.yml-  {$S13}\nf.yml-user: app\n"), 'f.yml-user: app'],
    'C2 ripgrep raw' => ["3:password: |\n4-  {$S13}\n5-user: app\n", '5-user: app'],
    'C2 ripgrep json' => [$j1("3:password: |\n4-  {$S13}\n5-user: app\n"), '5-user: app'],
    'C2 dashed filename raw' => ["my-app2.yml-3-password: |\nmy-app2.yml-4-  {$S13}\nmy-app2.yml-5-user: app\n", 'my-app2.yml-5-user: app'],
    'C2 dashed filename json' => [$j1("my-app2.yml-3-password: |\nmy-app2.yml-4-  {$S13}\nmy-app2.yml-5-user: app\n"), 'my-app2.yml-5-user: app'],
    'C2 blank context line raw' => ["f.yml:3:password: |\nf.yml-4-\nf.yml-5-  {$S13}\nf.yml-6-user: app\n", 'f.yml-6-user: app'],
    'C2 blank context line json' => [$j1("f.yml:3:password: |\nf.yml-4-\nf.yml-5-  {$S13}\nf.yml-6-user: app\n"), 'f.yml-6-user: app'],
    'C2 two-line body raw' => ["f.yml-3-password: |\nf.yml-4-  abc\nf.yml-5-  {$S13}\nf.yml-6-user: app\n", 'f.yml-6-user: app'],
    'C2 two-line body json' => [$j1("f.yml-3-password: |\nf.yml-4-  abc\nf.yml-5-  {$S13}\nf.yml-6-user: app\n"), 'f.yml-6-user: app'],
    'C3 escaped ANSI key' => [$j1("\x1b[33mpassword:\x1b[0m |\n  {$S13}\nuser: app\n"), 'user: app'],
    'C3 escaped ANSI diff' => [$j1("\x1b[33m+password: |\x1b[0m\n+  {$S13}\n+user: app\n"), '+user: app'],
    'C3 doubly escaped ANSI' => [$j2("\x1b[33mpassword:\x1b[0m |\n  {$S13}\nuser: app\n"), 'user: app'],
    'C4 array concat' => [$j1("'password' => 'abc' .\n    '{$S13}',\n'user' => 'app',\n"), "'user' => 'app'"],
    'C4 variable concat' => [$j1("\$password = \$a .\n  '{$S13}';\n\$next = 1;\n"), '$next = 1'],
    'C4 define concat' => [$j1("define('DB_PASSWORD', 'a'\n . '{$S13}');"), 'define('],
    'C4 crlf tab concat' => [$j1("'password' => \$a\r\n\t. \"{$S13}\","), "'password'"],
    'C4 escaped double-quoted terms' => [$j1("'token' => \"a\" . \"{$S13}\""), "'token'"],
    'C5 value-first raw 15' => ["- value: |\n" . $filler15 . "    {$S13}\n  name: DB_PASSWORD\n", 'name: DB_PASSWORD'],
    'C5 value-first json 15' => [$j1("- value: |\n" . $filler15 . "    {$S13}\n  name: DB_PASSWORD\n"), 'name: DB_PASSWORD'],
    'C5 value-first raw 150' => ["- value: |\n" . $filler150 . "    {$S13}\n  name: DB_PASSWORD\n", 'name: DB_PASSWORD'],
    'C5 value-first json 150' => [$j1("- value: |\n" . $filler150 . "    {$S13}\n  name: DB_PASSWORD\n"), 'name: DB_PASSWORD'],
    'C6 echoed escaped string' => ["foo\necho 'password: |\\n  {$S13}\\nuser: app'", 'foo'],
];
foreach ($h13 as $label => [$in, $keep]) {
    n12_redacted("H13 {$label}", $in, [$S13], $keep === null ? [] : [$keep]);
    $once = HistoryText::redact($in);
    assert_true(HistoryText::redact($once) === $once, "H13 {$label}: redact(redact(x)) equals redact(x)");
}

$ansiOk = $j1("\x1b[32mok\x1b[0m build passed");
$ansiOut = (string) hredact($ansiOk);
assert_true(str_contains($ansiOut, 'ok') && str_contains($ansiOut, 'build passed'), 'H13 C3 escaped ANSI around ordinary text keeps its words');

foreach ([
    'grep context non-secret YAML' => "f.yml-3-description: |\nf.yml-4-  some text\nf.yml-5-user: app\n",
    'value-first body, name: username' => "- value: |\n" . $filler15 . "  name: username\n",
    'prose with " . "' => 'Use a . b to join, then c . d here.',
    'doubly encoded plain block scalar' => $j2("note: |\n  plain text\nuser: app\n"),
] as $label => $in) {
    n12_kept("H13 {$label}", $in, [$in]);
}

$unitTrim = static fn (string $encoded): string => substr($encoded, 1, -1);
$h13t = [
    'grep head repeated' => [n12_fill("f.yml-3-password: |\n"), 'password'],
    'doubly escaped head repeated' => [n12_fill($unitTrim($j2("\npassword: |\n  x"))), 'password'],
    'value-first heads with bodies repeated' => [n12_fill("- value: |\n    filler line\n"), 'filler'],
    'escaped concat chain repeated' => [n12_fill("'password' => \$a .\\n  "), 'password'],
    'escaped ANSI repeated' => [n12_fill('\u001b[33mok '), 'ok'],
    'many escaped quotes, one escaped block last' => [str_repeat('\"a', 20000) . '\npassword: |\n  Zq7mW2xR8v\nuser: app', 'a'],
    'three-level quotes, one doubly escaped block last' => [str_repeat('\\\\\"a', 12000) . '\\\\npassword: |\\\\n  Zq7mW2xR8v\\\\nuser: app', 'a'],
    'value-first block with 8000 body lines' => ["  value: |\n" . str_repeat("    line\n", 8000) . "  name: DB_PASSWORD\n", 'value'],
    'deep quoted heads' => [str_repeat('\"password: |\\\\n  x\"', 3000), 'password'],
];
foreach ($h13t as $label => [$timed, $word]) {
    assert_true(strlen($timed) >= 58000, "H13 precondition: {$label} has at least 58000 characters");
    foreach ([
        'clean' => '$t = HistoryText::clean($x, HistoryText::TEXT_MAX_CHARS)["text"];',
        'redact_input' => '$t = HistoryText::redact_input(["input" => $x])["input"];',
    ] as $via => $call) {
        [$secs, $stdout] = n12_child($timed, $call);
        assert_true($secs !== null, "H13 {$label} via {$via}: finished without error inside the 20 s cap");
        assert_true($secs !== null && $secs < 2.0, sprintf('H13 %s via %s: took %s s (limit 2.0 s)', $label, $via, $secs === null ? 'over 20' : sprintf('%.3f', $secs)));
        $res = json_decode($stdout, true);
        assert_true(is_array($res) && ($res['wiped'] ?? true) === false, "H13 {$label} via {$via}: the result is not just [redacted]");
        assert_true(is_array($res) && str_contains((string) ($res['text'] ?? ''), $word), "H13 {$label} via {$via}: '{$word}' survives in the first 400 characters");
    }
}


foreach (['many escaped quotes, one escaped block last', 'three-level quotes, one doubly escaped block last'] as $label) {
    $direct = (string) (HistoryText::clean($h13t[$label][0], HistoryText::TEXT_MAX_CHARS)['text'] ?? '');
    assert_true(!str_contains($direct, 'Zq7mW2xR8v'), "H13 {$label}: the secret is gone from a direct clean() call");
    assert_true(!str_contains((string) HistoryText::redact($h13t[$label][0]), 'Zq7mW2xR8v'), "H13 {$label}: the secret is gone from a direct redact() call");
}
$bodyOut = (string) HistoryText::redact($h13t['value-first block with 8000 body lines'][0]);
assert_true(str_contains($bodyOut, 'name: DB_PASSWORD'), 'H13 value-first 8000-line body: name: DB_PASSWORD stays in redact() output');
assert_true(!str_contains($bodyOut, "    line\n"), 'H13 value-first 8000-line body: the body lines are gone from redact() output');

echo "H14: review regression shapes\n";
$h14 = [];
foreach (['newline' => '\\n', 'crlf' => '\\r\\n', 'tab' => '\\t'] as $spaceLabel => $space) {
    $h14["arrow {$spaceLabel}"] = ["'password' =>{$space}  'a' . '{$S13}'; user: app", 'user: app'];
    $h14["equals {$spaceLabel}"] = ["\$password ={$space}  'a' . '{$S13}'; user: app", 'user: app'];
    $h14["argument {$spaceLabel}"] = ["define('DB_PASSWORD',{$space}  'a' . '{$S13}'); user: app", 'user: app'];
}
$long14 = str_repeat('a', 330);
foreach (['name' => 'name: ordinary', 'value' => 'value: ordinary', 'quoted' => 'text "ordinary" here', 'literal backslash n' => 'text \\n literal'] as $label => $bodyLine) {
    $raw = "- value: |\n    {$long14}\n    {$bodyLine}\n    {$S13}\n  name: DB_PASSWORD\n  user: app\n";
    $h14["long body {$label} raw"] = [$raw, 'name: DB_PASSWORD'];
    $h14["long body {$label} json"] = [$j1($raw), 'name: DB_PASSWORD'];
}
foreach ([2, 3] as $depth) {
    $encode14 = static function (string $s) use ($depth): string {
        for ($i = 0; $i < $depth; $i++) {
            $s = (string) json_encode($s);
        }
        return $s;
    };
    $h14["quoted diff depth {$depth}"] = [$encode14("+\"password\": |\n+  {$S13}\n+user: app\n"), '+user: app'];
    $h14["quoted indentation depth {$depth}"] = [$encode14("  \"password\": |\n    {$S13}\n  user: app\n"), 'user: app'];
    $h14["unquoted diff depth {$depth}"] = [$encode14("+password: |\n+  {$S13}\n+user: app\n"), '+user: app'];
    $h14["unquoted indentation depth {$depth}"] = [$encode14("  password: |\n    {$S13}\n  user: app\n"), 'user: app'];
    $h14["tab depth {$depth}"] = [$encode14("password: |\t\n  {$S13}\nuser: app\n"), 'user: app'];
    $h14["comment depth {$depth}"] = [$encode14("password: | # note\n  {$S13}\nuser: app\n"), 'user: app'];
    $h14["tab and comment diff depth {$depth}"] = [$encode14("+password: |\t # note\n+  {$S13}\n+user: app\n"), '+user: app'];
    $h14["tab and comment quoted indentation depth {$depth}"] = [$encode14("  \"password\": |\t # note\n    {$S13}\n  user: app\n"), 'user: app'];
}
$grep14 = "my app-2.yml:3:password: |\nmy app-2.yml-4-  {$S13}\nmy app-2.yml-5-user: app\n";
$h14['grep spaced path raw'] = [$grep14, 'my app-2.yml-5-user: app'];
$h14['grep spaced path json'] = [$j1($grep14), 'my app-2.yml-5-user: app'];
foreach (["\n" => 'LF', "\r\n" => 'CRLF'] as $newline => $ending) {
    foreach (['double comment' => '# "context', 'single comment' => "# 'context", 'double prose' => 'ordinary "context', 'single prose' => "ordinary 'context"] as $label => $prefix) {
        $encoded = "{$prefix}{$newline}password: | # literal \\n more{$newline}  {$S13}{$newline}user: app{$newline}";
        foreach (range(0, 3) as $depth) {
            if ($depth > 0) {
                $encoded = (string) json_encode($encoded);
            }
            $h14["unmatched prior quote {$label} {$ending} depth {$depth}"] = [$encoded, 'user: app'];
        }
    }
}
foreach (["\n" => 'LF', "\r\n" => 'CRLF'] as $newline => $ending) {
    foreach ([
        'same head quote' => "password: | # \"context \\n more{$newline}  {$S13}{$newline}user: app{$newline}",
        'invalid escape' => "\"context\\q{$newline}password: | # literal \\n more{$newline}  {$S13}{$newline}user: app{$newline}",
        'invalid unicode' => "\"context\\u12xz{$newline}password: | # literal \\n more{$newline}  {$S13}{$newline}user: app{$newline}",
        'unescaped control' => "\"context\x01{$newline}password: | # literal \\n more{$newline}  {$S13}{$newline}user: app{$newline}",
        'closed double quote' => "ordinary \"context\"{$newline}password: | # literal \\n more{$newline}  {$S13}{$newline}user: app{$newline}",
        'closed single quote' => "ordinary 'context'{$newline}password: | # literal \\n more{$newline}  {$S13}{$newline}user: app{$newline}",
    ] as $label => $raw) {
        $encoded = $raw;
        foreach (range(0, 3) as $depth) {
            if ($depth > 0) {
                $encoded = (string) json_encode($encoded);
                assert_true(json_decode($encoded) !== null && json_last_error() === JSON_ERROR_NONE, "H14 {$label} {$ending} depth {$depth}: valid JSON wrapper");
            }
            $h14["boundary {$label} {$ending} depth {$depth}"] = [$encoded, 'user: app'];
        }
    }
}
$mapping14 = "password: | # café \"snow 雪\" \\n note\n  {$S13}\nuser: app\n";
$encodedMapping14 = $mapping14;
foreach (range(1, 3) as $depth) {
    $encodedMapping14 = (string) json_encode($encodedMapping14);
    assert_true(json_decode($encodedMapping14) !== null && json_last_error() === JSON_ERROR_NONE, "H14 mapping wrapper depth {$depth} is valid JSON");
    $h14["boundary valid escaped quotes and unicode depth {$depth}"] = [$encodedMapping14, 'user: app'];
}
$surrogate14 = '"password: | # music \\ud834\\udd1e \\\\n note\\n  ' . $S13 . '\\nuser: app\\n"';
assert_true(json_decode($surrogate14) !== null && json_last_error() === JSON_ERROR_NONE, 'H14 surrogate pair wrapper is valid JSON');
$h14['boundary valid surrogate pair'] = [$surrogate14, 'user: app'];
$sameLine14 = '"ordinary [redacted]| # \\\\n text" password: | # literal \\n more' . "\n  {$S13}\nuser: app\n";
$h14['boundary valid interval then outside marker'] = [$sameLine14, 'user: app'];
assert_true(str_contains((string) HistoryText::redact($sameLine14), 'ordinary [redacted]| # \\\\n text'), 'H14 boundary valid interval then outside marker: inside quoted text stays');
$prefix14 = substr((string) json_encode("password: | # literal \\n more\n  {$S13}\nuser: app\nordinary "), 0, -1);
foreach (['unfinished slash' => '\\', 'unfinished unicode' => '\\u12'] as $label => $tail) {
    $h14["boundary EOF {$label}"] = [$prefix14 . $tail, 'user: app'];
}
foreach (['literal n' => '\\n', 'literal r' => '\\r'] as $label => $literal) {
    foreach ([
        'plain' => ["password: | # example {$literal} here\n  {$S13}\nuser: app\n", 'user: app'],
        'quoted comment' => ["password: | # example \"ordinary {$literal} text\" here\n  {$S13}\nuser: app\n", 'user: app'],
        'diff' => ["+password: | # example {$literal} here\n+  {$S13}\n+user: app\n", '+user: app'],
        'quoted key' => ["  \"password\": | # example {$literal} here\n    {$S13}\n  user: app\n", 'user: app'],
    ] as $shape => [$raw, $keep]) {
        $h14["head comment {$label} {$shape} raw"] = [$raw, $keep];
        $encoded = $raw;
        foreach ([1, 2, 3] as $depth) {
            $encoded = (string) json_encode($encoded);
            $h14["head comment {$label} {$shape} depth {$depth}"] = [$encoded, $keep];
        }
    }
}
foreach (["\n" => 'LF', "\r\n" => 'CRLF'] as $newline => $ending) {
    $raw = "password: | # café \\n note{$newline}  {$S13}{$newline}user: app{$newline}token: | # 雪 \\r note{$newline}  {$S2}{$newline}after: done{$newline}";
    $encoded = $raw;
    foreach (range(0, 3) as $depth) {
        if ($depth > 0) {
            $encoded = (string) json_encode($encoded, JSON_UNESCAPED_UNICODE);
        }
        n12_redacted("H14 multiple commented blocks {$ending} depth {$depth}", $encoded, [$S13, $S2], ['user: app', 'after: done']);
        $inputOut = (string) (HistoryText::redact_input(['input' => $encoded])['input'] ?? '');
        assert_true(!str_contains($inputOut, $S13) && !str_contains($inputOut, $S2), "H14 multiple commented blocks {$ending} depth {$depth}: redact_input removes secrets");
        assert_true(str_contains($inputOut, 'user: app') && str_contains($inputOut, 'after: done'), "H14 multiple commented blocks {$ending} depth {$depth}: redact_input preserves siblings");
        assert_equal($inputOut, HistoryText::redact_input(['input' => $inputOut])['input'], "H14 multiple commented blocks {$ending} depth {$depth}: redact_input is idempotent");
    }
}
foreach ($h14 as $label => [$in, $keep]) {
    n12_redacted("H14 {$label}", $in, [$S13], [$keep]);
    $inputOut = (string) (HistoryText::redact_input(['input' => $in])['input'] ?? '');
    assert_true(!str_contains($inputOut, $S13), "H14 {$label}: redact_input removes the secret");
    assert_true(str_contains($inputOut, $keep), "H14 {$label}: redact_input preserves the sibling");
    assert_equal($inputOut, HistoryText::redact_input(['input' => $inputOut])['input'], "H14 {$label}: redact_input is idempotent");
}
foreach ([
    'long non-secret raw' => "- value: |\n    {$long14}\n    name: ordinary\n    value: ordinary\n  name: username\n  user: app\n",
    'long non-secret json' => $j1("- value: |\n    {$long14}\n    name: ordinary\n    value: ordinary\n  name: username\n  user: app\n"),
    'spaced grep non-secret' => "my app-2.yml:3:description: |\nmy app-2.yml-4-  ordinary\nmy app-2.yml-5-user: app\n",
    'deep non-secret quoted block' => $j2("+\"description\": |\n+  ordinary\n+user: app\n"),
    'ordinary concatenation' => "'description' =>\\n  'a' . 'ordinary'; user: app",
] as $label => $in) {
    n12_kept("H14 {$label}", $in, [$in]);
    assert_equal($in, HistoryText::redact_input(['input' => $in])['input'], "H14 {$label}: redact_input preserves ordinary content");
}
foreach (['\\n', '\\r'] as $literal) {
    $ordinary = "description: | # café {$literal} note\n  ordinary text\nuser: app\n";
    foreach (range(0, 3) as $depth) {
        if ($depth > 0) {
            $ordinary = (string) json_encode($ordinary, JSON_UNESCAPED_UNICODE);
        }
        assert_equal($ordinary, HistoryText::redact($ordinary), "H14 non-secret head comment {$literal} depth {$depth}: redact preserves bytes");
        assert_equal($ordinary, HistoryText::clean($ordinary, HistoryText::TEXT_MAX_CHARS)['text'], "H14 non-secret head comment {$literal} depth {$depth}: clean preserves bytes");
        assert_equal($ordinary, HistoryText::redact_input(['input' => $ordinary])['input'], "H14 non-secret head comment {$literal} depth {$depth}: redact_input preserves bytes");
    }
}
foreach (['# "context', "# 'context", 'ordinary "context', "ordinary 'context"] as $prefix) {
    $ordinary = "{$prefix}\ndescription: | # literal \\n more\n  ordinary text\nuser: app\n";
    foreach (range(0, 3) as $depth) {
        if ($depth > 0) {
            $ordinary = (string) json_encode($ordinary);
        }
        assert_equal($ordinary, HistoryText::redact($ordinary), "H14 unmatched prior quote non-secret depth {$depth}: redact preserves bytes");
        assert_equal($ordinary, HistoryText::clean($ordinary, HistoryText::TEXT_MAX_CHARS)['text'], "H14 unmatched prior quote non-secret depth {$depth}: clean preserves bytes");
        assert_equal($ordinary, HistoryText::redact_input(['input' => $ordinary])['input'], "H14 unmatched prior quote non-secret depth {$depth}: redact_input preserves bytes");
    }
}
$longCommentRaw14 = "password: | # example \\n here\n  {$S13}\nuser: app\n" . str_repeat('ordinary filler ', 5000);
$longCommentEncoded14 = (string) json_encode($longCommentRaw14);
assert_true(strlen($longCommentEncoded14) > 58000, 'H14 long encoded comment input exceeds 58000 characters');
foreach ([
    'clean' => (string) (HistoryText::clean($longCommentEncoded14, HistoryText::TEXT_MAX_CHARS)['text'] ?? ''),
    'redact_input' => (string) (HistoryText::redact_input(['input' => $longCommentEncoded14])['input'] ?? ''),
    'redact' => (string) HistoryText::redact($longCommentEncoded14),
] as $via => $out) {
    assert_true(!str_contains($out, $S13), "H14 long encoded comment via {$via}: secret is gone");
    assert_true(str_contains($out, 'user: app'), "H14 long encoded comment via {$via}: sibling survives");
    assert_equal($out, HistoryText::redact($out), "H14 long encoded comment via {$via}: output is idempotent");
}
$unmatchedLong14 = (string) json_encode("# \"context\npassword: | # literal \\n more\n  {$S13}\nuser: app\n" . str_repeat('ordinary filler ', 5000));
assert_true(strlen($unmatchedLong14) > 58000, 'H14 unmatched prior quote long encoded input exceeds 58000 characters');
foreach ([
    'clean' => (string) (HistoryText::clean($unmatchedLong14, HistoryText::TEXT_MAX_CHARS)['text'] ?? ''),
    'redact_input' => (string) (HistoryText::redact_input(['input' => $unmatchedLong14])['input'] ?? ''),
    'redact' => (string) HistoryText::redact($unmatchedLong14),
] as $via => $out) {
    assert_true(!str_contains($out, $S13), "H14 unmatched prior quote long encoded via {$via}: secret is gone");
    assert_true(str_contains($out, 'user: app'), "H14 unmatched prior quote long encoded via {$via}: sibling survives");
    assert_equal($out, HistoryText::redact($out), "H14 unmatched prior quote long encoded via {$via}: output is idempotent");
}
foreach ([
    'long bodies with misleading fields' => [n12_fill("- value: |\n    name: ordinary\n    value: ordinary\n"), 'ordinary'],
    'deep quoted diff heads' => [n12_fill(substr($j2("+\"password\": |\n+  x\n"), 1, -1)), 'password'],
    'spaced grep heads' => [n12_fill("my app-2.yml:3:password: |\n"), 'password'],
    'escaped separator' => [n12_fill("'password' =>\\n  'a' . "), 'password'],
    'deep literal comment heads' => [n12_fill(substr((string) json_encode(json_encode(json_encode("password: | # \\n \\r note\n  x\nuser: app\n"))), 1, -1)), 'password'],
] as $label => [$timed, $word]) {
    assert_true(strlen($timed) >= 58000, "H14 {$label}: at least 58000 characters");
    foreach ([
        'clean' => '$t = HistoryText::clean($x, HistoryText::TEXT_MAX_CHARS)["text"];',
        'redact_input' => '$t = HistoryText::redact_input(["input" => $x])["input"];',
    ] as $via => $call) {
        [$secs, $stdout] = n12_child($timed, $call);
        assert_true($secs !== null && $secs < 2.0, sprintf('H14 %s via %s: took %s s (limit 2.0 s)', $label, $via, $secs === null ? 'over 20' : sprintf('%.3f', $secs)));
        $result = json_decode($stdout, true);
        assert_true(is_array($result) && ($result['wiped'] ?? true) === false && str_contains((string) ($result['text'] ?? ''), $word), "H14 {$label} via {$via}: useful content survives");
    }
}

foreach (['EOF' => '[redacted]| # ', 'near miss' => '[redacted]| ? ', 'quoted' => '"[redacted]| # " '] as $shape => $unit) {
    $previous = [];
    foreach ([58000, 87000] as $size) {
        $timed = 'ordinary ' . n12_fill($unit, $size - 9);
        assert_true(strlen($timed) >= 58000, "H14 boundary {$shape} {$size}: input is at least 58000 bytes");
        foreach ([
            'clean' => '$t = HistoryText::clean($x, HistoryText::TEXT_MAX_CHARS)["text"];',
            'redact_input' => '$t = HistoryText::redact_input(["input" => $x])["input"];',
        ] as $via => $call) {
            [$secs, $stdout] = n12_child($timed, $call);
            assert_true($secs !== null && $secs < 2.0, "H14 boundary {$shape} {$size} via {$via}: under 2 seconds");
            $result = json_decode($stdout, true);
            assert_true(is_array($result) && ($result['wiped'] ?? true) === false && str_contains((string) ($result['text'] ?? ''), 'ordinary'), "H14 boundary {$shape} {$size} via {$via}: useful text survives");
            if (isset($previous[$via]) && $secs !== null) {
                assert_true($secs < 4 * $previous[$via] + 0.25, "H14 boundary {$shape} via {$via}: bounded growth from 58000 to 87000 bytes");
            }
            $previous[$via] = $secs;
        }
    }
}

foreach (['|', '>'] as $indicator) {
    foreach (['plain' => ' comment', 'slash run' => ' \\\\', 'escaped r and slash run' => ' \\r\\\\'] as $ending => $tail) {
        $raw = "ordinary useful [redacted]{$indicator}#{$tail}";
        foreach (['clean', 'redact_input'] as $via) {
            try {
                $out = $via === 'clean'
                    ? (string) (HistoryText::clean($raw, HistoryText::TEXT_MAX_CHARS)['text'] ?? '')
                    : (string) (HistoryText::redact_input(['input' => $raw])['input'] ?? '');
                assert_true(str_contains($out, 'ordinary useful'), "H14 compact marker {$indicator} {$ending} via {$via}: ordinary text survives");
                assert_equal($out, HistoryText::redact($out), "H14 compact marker {$indicator} {$ending} via {$via}: output is idempotent");
            } catch (Throwable $e) {
                assert_true(false, "H14 compact marker {$indicator} {$ending} via {$via}: returns without an exception");
            }
        }
    }
    foreach (['EOF' => "[redacted]{$indicator}# ", 'near miss' => "[redacted]{$indicator}? "] as $shape => $unit) {
        $previous = [];
        foreach ([58000, 87000] as $size) {
            $timed = 'ordinary useful ' . n12_fill($unit, $size - 16);
            assert_true(strlen($timed) >= 58000, "H14 compact marker {$indicator} {$shape} {$size}: input is at least 58000 bytes");
            foreach ([
                'clean' => '$t = HistoryText::clean($x, HistoryText::TEXT_MAX_CHARS)["text"];',
                'redact_input' => '$t = HistoryText::redact_input(["input" => $x])["input"];',
            ] as $via => $call) {
                [$secs, $stdout] = n12_child($timed, $call);
                assert_true($secs !== null, "H14 compact marker {$indicator} {$shape} {$size} via {$via}: returns without an exception");
                assert_true($secs !== null && $secs < 2.0, "H14 compact marker {$indicator} {$shape} {$size} via {$via}: under 2 seconds");
                $result = json_decode($stdout, true);
                assert_true(is_array($result) && ($result['wiped'] ?? true) === false && str_contains((string) ($result['text'] ?? ''), 'ordinary useful'), "H14 compact marker {$indicator} {$shape} {$size} via {$via}: useful text survives");
                if (isset($previous[$via]) && $secs !== null) {
                    assert_true($secs < 4 * $previous[$via] + 0.25, "H14 compact marker {$indicator} {$shape} via {$via}: bounded growth");
                }
                $previous[$via] = $secs;
            }
        }
    }
}

echo "H15: unattributed block heads\n";
// Intent: a marked head whose trailing `# comment` sits in an escaped fragment that is not a valid
// double-quoted JSON string must still lose its body (the secret), keep the sibling `user: app`, and be
// idempotent through redact(), clean() and redact_input(). The same shapes under `description` stay
// byte for byte. R1 (head inside a quoted YAML string on its own line) is an accepted limit and is not tested.
$esc15 = static fn (string $s): string => substr((string) json_encode($s), 1, -1);
$bs15 = chr(92);
$lit15 = $bs15 . 'n';
$litR15 = $bs15 . 'r';
$comments15 = [
    'P1 P2 P4b P8 P17 literal n' => 'see ' . $lit15 . ' docs',
    'P18 escaped quote' => 'it"s',
    'P20 two literal n' => 'a ' . $lit15 . ' b ' . $lit15 . ' c',
    'P15 literal r' => 'a ' . $litR15 . ' b',
    'R2 literal r before break' => 'ends ' . $litR15,
    'R3 path escapes' => 'C:' . $bs15 . 'new' . $bs15 . 'a' . $bs15 . 'b' . $bs15 . 'c' . $bs15 . 'd' . $bs15 . 'e' . $bs15 . 'f' . $bs15 . 'g',
    'R3 20 non-break escapes after early literal n' => 'early ' . $lit15 . ' ' . str_repeat('"' . "\t" . $bs15, 7),
];
$wrappers15 = [
    'P1 py-repr' => static fn (string $raw): string => "'" . $esc15($raw) . "'",
    'P2 unquoted' => static fn (string $raw): string => 'out: ' . $esc15($raw),
    'P4b json broken by backslash-quote' => static fn (string $raw): string => '"x ' . $bs15 . "' y " . $esc15($raw) . '"',
    'P8 depth 2 unquoted' => static fn (string $raw): string => $esc15($esc15($raw)),
    'P17 depth 2 py-repr' => static fn (string $raw): string => "'" . $esc15($esc15($raw)) . "'",
];
$keys15 = ['plain' => ['', '  ', ''], 'indented' => ['  ', '    ', '  '], 'list item' => ['- ', '    ', '  ']];
$build15 = static function (string $key, string $head, string $nl, string $ind, string $comment, string $body) use ($keys15): string {
    [$pre, $bodyPad, $sibPad] = $keys15[$head];
    return "{$pre}{$key}: {$ind} # {$comment}{$nl}{$bodyPad}{$body}{$nl}{$sibPad}user: app{$nl}";
};
$h15 = [];
$h15ok = [];
$h15keep = [];
foreach ($comments15 as $cLabel => $comment) {
    $isMulti = $cLabel === 'P1 P2 P4b P8 P17 literal n';
    foreach (['LF' => "\n", 'CRLF' => "\r\n"] as $nlLabel => $nl) {
        foreach (['|' => '|', '>' => '>'] as $ind) {
            foreach (array_keys($keys15) as $head) {
                $rawSecret = $build15('password', $head, $nl, $ind, $comment, $S13);
                $rawOrdinary = $build15('description', $head, $nl, $ind, $comment, 'ordinary text');
                foreach ($wrappers15 as $wLabel => $wrap) {
                    if (!$isMulti && !in_array($wLabel, ['P2 unquoted', 'P1 py-repr'], true)) {
                        continue;
                    }
                    $name = "{$cLabel} / {$wLabel} / {$nlLabel} / {$ind} / {$head}";
                    $h15[$name] = $wrap($rawSecret);
                    $h15ok[$name] = $wrap($rawOrdinary);
                    // An indented or list-item head sits after the wrapper's prefix on its physical line, so the
                    // sibling's indentation no longer says whether it belongs to the block: only a column-0 head keeps it.
                    $h15keep[$name] = $head === 'plain' ? ['user: app'] : [];
                }
            }
        }
    }
}
// R3 plain and P15/P18/P20 also as direct, unwrapped depth-2 escaped text
foreach (['P18 escaped quote', 'P20 two literal n', 'R2 literal r before break', 'R3 path escapes'] as $cLabel) {
    $raw = $build15('password', 'plain', "\n", '|', $comments15[$cLabel], $S13);
    $h15["{$cLabel} / depth 2 / LF / | / plain"] = $esc15($esc15($raw));
    $h15ok["{$cLabel} / depth 2 / LF / | / plain"] = $esc15($esc15($build15('description', 'plain', "\n", '|', $comments15[$cLabel], 'ordinary text')));
    $h15keep["{$cLabel} / depth 2 / LF / | / plain"] = ['user: app'];
}
// R2 variant: a literal \r in the comment right before an escaped CRLF break
foreach (['unquoted' => 'out: ', 'py-repr' => "'"] as $wLabel => $pre) {
    foreach (['|', '>'] as $ind) {
        foreach (['password' => [&$h15, $S13], 'description' => [&$h15ok, 'ordinary text']] as $key => [&$bucket, $bodyText]) {
            $raw = "{$key}: {$ind} # ends {$litR15}\r\n  {$bodyText}\r\nuser: app\r\n";
            $bucket["R2 literal r before escaped CRLF / {$wLabel} / {$ind}"] = $pre . $esc15($raw) . ($pre === "'" ? "'" : '');
            $h15keep["R2 literal r before escaped CRLF / {$wLabel} / {$ind}"] = ['user: app'];
        }
        unset($bucket);
    }
}
assert_true(count($h15) === count($h15ok) && count($h15) > 100, 'H15 precondition: the case matrix is built');
foreach ($h15 as $label => $in) {
    n12_redacted("H15 {$label}", $in, [$S13], $h15keep[$label]);
    $inputOut = (string) (HistoryText::redact_input(['input' => $in])['input'] ?? '');
    assert_true(!str_contains($inputOut, $S13), "H15 {$label}: redact_input removes the secret");
    foreach ($h15keep[$label] as $keep15) {
        assert_true(str_contains($inputOut, $keep15), "H15 {$label}: redact_input preserves the sibling");
    }
    assert_equal($inputOut, HistoryText::redact_input(['input' => $inputOut])['input'], "H15 {$label}: redact_input is idempotent");
}
foreach ($h15ok as $label => $in) {
    assert_equal($in, HistoryText::redact($in), "H15 non-secret {$label}: redact preserves bytes");
    assert_equal($in, HistoryText::clean($in, HistoryText::TEXT_MAX_CHARS)['text'], "H15 non-secret {$label}: clean preserves bytes");
    assert_equal($in, HistoryText::redact_input(['input' => $in])['input'], "H15 non-secret {$label}: redact_input preserves bytes");
}

// Timing: at least 58000 bytes, each under 2 s, useful text kept.
$bs300 = str_repeat($bs15, 300);
foreach ([
    'a many unquoted heads, literal n, one physical line' => 'password: | # see ' . $bs15 . $lit15 . ' docs ',
    'a many unquoted heads, literal n and escaped break, one physical line' => 'out: password: | # see ' . $bs15 . $lit15 . ' docs' . $lit15 . '  x' . $lit15 . 'user: app' . $lit15,
    'b comments with 300 backslash runs then n' => 'password: | # ' . $bs300 . 'n x ',
    'b comments with 300 backslash runs then x' => 'password: | # ' . $bs300 . 'x ',
    'b 300 backslash runs then an escaped break' => 'password: | # ' . $bs300 . 'n x' . $lit15 . '  y' . $lit15,
    'c many non-break escapes, single n-run between heads' => 'password: | # ' . str_repeat($bs15 . '"' . $bs15 . 't', 40) . $lit15 . ' ',
    'c many path escapes, single n-run between heads' => 'password: | # C:' . str_repeat($bs15 . $bs15 . 'a', 40) . $lit15 . ' ',
    'd one head then no line break before EOF' => 'password: | # ' . str_repeat('word ' . $bs15 . '" ', 400),
    'd heads with no line break before EOF' => 'password: | # x ' . $bs15 . $lit15 . ' y ',
] as $label => $unit) {
    $timed = 'ordinary useful ' . ($label[0] === 'd' && str_starts_with($label, 'd one') ? $unit . n12_fill($unit, 58000 - 16 - strlen($unit)) : n12_fill($unit, 58000 - 16));
    assert_true(strlen($timed) >= 58000, "H15 timing {$label}: input is at least 58000 bytes");
    foreach ([
        'clean' => '$t = HistoryText::clean($x, HistoryText::TEXT_MAX_CHARS)["text"];',
        'redact_input' => '$t = HistoryText::redact_input(["input" => $x])["input"];',
    ] as $via => $call) {
        [$secs, $stdout] = n12_child($timed, $call);
        assert_true($secs !== null, "H15 timing {$label} via {$via}: finished without error inside the 20 s cap");
        assert_true($secs !== null && $secs < 2.0, sprintf('H15 timing %s via %s: took %s s (limit 2.0 s)', $label, $via, $secs === null ? 'over 20' : sprintf('%.3f', $secs)));
        $result = json_decode($stdout, true);
        assert_true(is_array($result) && ($result['wiped'] ?? true) === false && str_contains((string) ($result['text'] ?? ''), 'ordinary useful'), "H15 timing {$label} via {$via}: useful text survives");
    }
}

echo "H16: block-head comment with many literal escaped line breaks\n";
// Intent: a `password: | # comment` head inside an escaped fragment the JSON string reader cannot place may
// carry any number of literal escaped breaks (one escape level above the real break) in its comment. The
// real break ends the comment even when 8 or more literal breaks precede it, so the secret body is
// removed and the `user: app` sibling stays; unfinished runs fail closed (more removed, never a leak).
// The same text under a non-secret key stays byte for byte. Fewer than 8 literal breaks keep working as before.
$lit16 = $bs15 . 'n';
$litCR16 = $bs15 . 'r' . $bs15 . 'n';
$wrap16 = [
    'unquoted' => static fn (string $s): string => 'out: ' . $s,
    'py-repr' => static fn (string $s): string => "'" . $s . "'",
    'broken string' => static fn (string $s): string => '"x ' . $bs15 . 'q ' . $s . '"',
];
// $comment16 builds a comment from K literal breaks; $nl is the real break; $depth is how often the text is JSON-escaped.
$raw16 = static function (string $key, string $ind, string $comment, string $nl, string $body): string {
    return "{$key}: {$ind} # {$comment}{$nl}  {$body}{$nl}user: app{$nl}";
};
$escN16 = static function (string $s, int $depth) use ($esc15): string {
    for ($i = 0; $i < $depth; $i++) {
        $s = $esc15($s);
    }
    return $s;
};
// Precondition: the generic builder reproduces the Contract's literal reproducer for K = 9.
$repro16 = "out: password: | # " . str_repeat("\\\\n ", 9) . "\\n  Zq7mW2xR8v\\nuser: app\\n";
assert_equal($repro16, 'out: ' . $escN16($raw16('password', '|', str_repeat($lit16 . ' ', 9), "\n", $S13), 1), 'H16 precondition: the builder equals the Contract reproducer (K=9, depth 1)');
assert_true(substr_count($repro16, "\\\\n") === 9 && substr_count($repro16, 'Zq7mW2xR8v') === 1, 'H16 precondition: the reproducer has 9 literal breaks and the secret');

$h16 = [];
$h16ok = [];
$add16 = static function (string $name, string $secretIn, string $okIn) use (&$h16, &$h16ok): void {
    $h16[$name] = $secretIn;
    $h16ok[$name] = $okIn;
};
// 1. Depth 1: K literal breaks, every wrapper, both indicators, LF and CRLF.
foreach ([1, 3, 7, 8, 9, 12, 40, 200] as $k16) {
    foreach ($wrap16 as $wl => $w) {
        foreach (['|', '>'] as $ind) {
            foreach (['LF' => ["\n", $lit16], 'CRLF' => ["\r\n", $litCR16]] as $nll => [$nl, $litBreak]) {
                if ($ind === '>' && !in_array($k16, [8, 9, 12, 40], true)) {
                    continue;
                }
                $comment = str_repeat($litBreak . ' ', $k16);
                $add16("K={$k16} / {$wl} / {$nll} / {$ind} / depth 1",
                    $w($escN16($raw16('password', $ind, $comment, $nl, $S13), 1)),
                    $w($escN16($raw16('description', $ind, $comment, $nl, 'ordinary text'), 1)));
            }
        }
    }
}
// 2. Depths 2 and 3: the real break is \\n, \\\\n; the literal break is one escape level above it.
foreach ([2, 3] as $depth16) {
    foreach ([8, 9, 12] as $k16) {
        foreach ($wrap16 as $wl => $w) {
            foreach (['|', '>'] as $ind) {
                foreach (['LF' => ["\n", $lit16], 'CRLF' => ["\r\n", $litCR16]] as $nll => [$nl, $litBreak]) {
                    $comment = str_repeat($litBreak . ' ', $k16);
                    $add16("K={$k16} / {$wl} / {$nll} / {$ind} / depth {$depth16}",
                        $w($escN16($raw16('password', $ind, $comment, $nl, $S13), $depth16)),
                        $w($escN16($raw16('description', $ind, $comment, $nl, 'ordinary text'), $depth16)));
                }
            }
        }
    }
}
// 3. A literal \r mixed into the comment, with and without spaces between the breaks.
foreach ([8, 9, 12, 40] as $k16) {
    foreach ($wrap16 as $wl => $w) {
        foreach (['LF' => ["\n", $lit16], 'CRLF' => ["\r\n", $litCR16]] as $nll => [$nl, $litBreak]) {
            foreach (['literal r mix' => str_repeat($bs15 . 'r ' . $litBreak . ' ', $k16), 'literal r then breaks' => $bs15 . 'r ' . str_repeat($litBreak, $k16), 'no spaces' => str_repeat($litBreak, $k16)] as $mixLabel => $comment) {
                $add16("K={$k16} / {$wl} / {$nll} / | / {$mixLabel}",
                    $w($escN16($raw16('password', '|', $comment, $nl, $S13), 1)),
                    $w($escN16($raw16('description', '|', $comment, $nl, 'ordinary text'), 1)));
            }
        }
    }
}
// 4. Eight or more non-break escapes, alone and mixed with 9 literal breaks.
foreach ($wrap16 as $wl => $w) {
    foreach (['|', '>'] as $ind) {
        foreach ([
            'non-break escapes only' => str_repeat($bs15 . '"' . ' ' . $bs15 . 't ', 10),
            'non-break escapes with 9 breaks' => str_repeat($bs15 . '" ' . $bs15 . 't ' . $lit16 . ' ', 9),
            'non-break escapes then 9 breaks' => str_repeat($bs15 . '"' . $bs15 . 't', 8) . str_repeat(' ' . $lit16, 9),
        ] as $escLabel => $comment) {
            $add16("{$escLabel} / {$wl} / LF / {$ind} / depth 1",
                $w($escN16($raw16('password', $ind, $comment, "\n", $S13), 1)),
                $w($escN16($raw16('description', $ind, $comment, "\n", 'ordinary text'), 1)));
        }
    }
}
// The Contract's literal reproducer family in plain PHP strings.
foreach ([7, 8, 9, 12, 40, 200] as $k16) {
    $secretIn = "out: password: | # " . str_repeat("\\\\n ", $k16) . "\\n  Zq7mW2xR8v\\nuser: app\\n";
    $add16("reproducer K={$k16} literal text", $secretIn, str_replace('password', 'description', str_replace('Zq7mW2xR8v', 'ordinary text', $secretIn)));
    $add16("reproducer K={$k16} literal text, single-quoted", "'" . $secretIn . "'", "'" . str_replace('password', 'description', str_replace('Zq7mW2xR8v', 'ordinary text', $secretIn)) . "'");
    $add16("reproducer K={$k16} literal text, >", str_replace('| #', '> #', $secretIn), str_replace('password: | #', 'description: > #', str_replace('Zq7mW2xR8v', 'ordinary text', $secretIn)));
}
assert_true(count($h16) === count($h16ok) && count($h16) > 200, 'H16 precondition: the case matrix is built (' . count($h16) . ' cases)');
foreach ($h16 as $label => $in) {
    assert_true(str_contains($in, $S13), "H16 {$label}: precondition: the input holds the secret");
    n12_redacted("H16 {$label}", $in, [$S13], ['user: app']);
    $inputOut = (string) (HistoryText::redact_input(['input' => $in])['input'] ?? '');
    assert_true(!str_contains($inputOut, $S13), "H16 {$label}: redact_input removes the secret");
    assert_true(str_contains($inputOut, 'user: app'), "H16 {$label}: redact_input preserves the sibling");
    assert_equal($inputOut, HistoryText::redact_input(['input' => $inputOut])['input'], "H16 {$label}: redact_input is idempotent");
}
foreach ($h16ok as $label => $in) {
    assert_equal($in, HistoryText::redact($in), "H16 non-secret {$label}: redact preserves bytes");
    assert_equal($in, HistoryText::clean($in, HistoryText::TEXT_MAX_CHARS)['text'], "H16 non-secret {$label}: clean preserves bytes");
    assert_equal($in, HistoryText::redact_input(['input' => $in])['input'], "H16 non-secret {$label}: redact_input preserves bytes");
}

/** Like n12_child(), but hands the payload over on stdin so it may exceed the argument-size limit (doubled inputs). */
function h16_child(string $payload, string $code): array
{
    $script = 'require ' . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . '; use HostAgent\\History\\HistoryText; '
        . '$x = stream_get_contents(STDIN); ' . $code . ' echo json_encode(["wiped" => $t === "[redacted]", "text" => mb_substr((string) $t, 0, 400)]);';
    $t = hrtime(true);
    $proc = proc_open(['timeout', '-k', '1', '20', 'php', '-r', $script], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) {
        return [null, ''];
    }
    fwrite($pipes[0], $payload);
    fclose($pipes[0]);
    $stdout = (string) stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    $exit = proc_close($proc);
    $secs = (hrtime(true) - $t) / 1e9;

    return [$exit === 0 ? $secs : null, $stdout];
}

// Timing: at least 58000 bytes, each under 2 s, useful prefix text kept (not reduced to the marker).
$eq9 = str_repeat($bs15 . $lit16 . ' ', 9);
$real16 = $lit16 . '  x' . $lit16 . 'user: app' . $lit16;
$h16timing = [
    'a many heads, 9 equal literal breaks, no shorter break before EOF' => n12_fill('password: | # ' . $eq9, 58000 - 16),
    'a many unquoted heads, 9 equal literal breaks, no shorter break' => n12_fill('out: password: | # ' . $eq9, 58000 - 16),
    'b one head, 20000 equal literal breaks, then the real break' => 'out: password: | # ' . str_repeat($bs15 . $lit16 . ' ', 20000) . $real16,
    'b one head, 20000 equal literal breaks, no real break' => 'out: password: | # ' . str_repeat($bs15 . $lit16 . ' ', 20000),
    'c heads each with 9 literal breaks and a real break' => n12_fill('password: | # ' . $eq9 . $real16, 58000 - 16),
    'c unquoted heads each with 9 literal breaks and a real break' => n12_fill('out: password: | # ' . $eq9 . $real16, 58000 - 16),
];
foreach ($h16timing as $label => $body) {
    $timed = 'ordinary useful ' . $body;
    assert_true(strlen($timed) >= 58000, "H16 timing {$label}: input is at least 58000 bytes");
    foreach ([
        'clean' => '$t = HistoryText::clean($x, HistoryText::TEXT_MAX_CHARS)["text"];',
        'redact_input' => '$t = HistoryText::redact_input(["input" => $x])["input"];',
    ] as $via => $call) {
        [$secs, $stdout] = n12_child($timed, $call);
        assert_true($secs !== null, "H16 timing {$label} via {$via}: finished without error inside the 20 s cap");
        assert_true($secs !== null && $secs < 2.0, sprintf('H16 timing %s via %s: took %s s (limit 2.0 s)', $label, $via, $secs === null ? 'over 20' : sprintf('%.3f', $secs)));
        $result = json_decode($stdout, true);
        assert_true(is_array($result) && ($result['wiped'] ?? true) === false && str_contains((string) ($result['text'] ?? ''), 'ordinary useful'), "H16 timing {$label} via {$via}: useful text survives");
    }
}
// Growth under 4x when the (a) input doubles.
foreach (['a many heads, 9 equal literal breaks, no shorter break before EOF' => 'password: | # ', 'a many unquoted heads, 9 equal literal breaks, no shorter break' => 'out: password: | # '] as $label => $head) {
    $previous = [];
    foreach ([58000, 116000] as $size) {
        $timed = 'ordinary useful ' . n12_fill($head . $eq9, $size - 16);
        foreach ([
            'clean' => '$t = HistoryText::clean($x, HistoryText::TEXT_MAX_CHARS)["text"];',
            'redact_input' => '$t = HistoryText::redact_input(["input" => $x])["input"];',
        ] as $via => $call) {
            [$secs, $stdout] = h16_child($timed, $call);
            assert_true($secs !== null && $secs < 2.0, "H16 growth {$label} {$size} via {$via}: under 2 seconds");
            $result = json_decode($stdout, true);
            assert_true(is_array($result) && ($result['wiped'] ?? true) === false && str_contains((string) ($result['text'] ?? ''), 'ordinary useful'), "H16 growth {$label} {$size} via {$via}: useful text survives");
            if (isset($previous[$via]) && $secs !== null) {
                assert_true($secs < 4 * $previous[$via] + 0.25, "H16 growth {$label} via {$via}: bounded growth when the input doubles");
            }
            $previous[$via] = $secs;
        }
    }
}

echo "H17: block-head comment ends at the first break with the shortest backslash run\n";
// Intent: in an escaped fragment the JSON string reader cannot place, the comment of `password: | # ...` ends at the
// FIRST line break having the SHORTEST run of backslashes among all escaped breaks up to the end of the physical
// line. (A) A plain comment (no literal escapes) followed by body and many sibling lines must lose only the secret
// body: everything after the block stays, also with 5 and 1500 heads on one physical line. (B) A comment whose
// first break run is longer than the later literal breaks (one escape level above the real break) must not leak:
// the real, shortest-run break ends it, whatever the number of literal breaks. The same texts under `description`
// stay byte for byte. Timing covers one physical line of 58000+ bytes through clean() and redact_input().
$a17 = static function (string $key, string $ind, string $nl, string $body): string {
    return "{$key}: {$ind} # note{$nl}  {$body}{$nl}user: app{$nl}" . str_repeat("k: v{$nl}", 10) . "tail: end{$nl}";
};
// Precondition: the generic builder reproduces the Contract's (A) reproducer.
$reproA17 = "out: " . substr((string) json_encode("password: | # note\n  Zq7mW2xR8v\nuser: app\n" . str_repeat("k: v\n", 10) . "tail: end\n"), 1, -1);
assert_equal($reproA17, 'out: ' . $escN16($a17('password', '|', "\n", $S13), 1), 'H17 precondition: the (A) builder equals the Contract reproducer');
$expectA17 = "out: password: [redacted]\\nuser: app\\n" . str_repeat("k: v\\n", 10) . "tail: end\\n";
assert_equal($expectA17, HistoryText::redact($reproA17), 'H17 A reproducer: redact() removes only the secret body and keeps every sibling');

$h17 = [];
$h17ok = [];
$h17keep = [];
$add17 = static function (string $name, string $secretIn, string $okIn, array $keep) use (&$h17, &$h17ok, &$h17keep): void {
    $h17[$name] = $secretIn;
    $h17ok[$name] = $okIn;
    $h17keep[$name] = $keep;
};
// (A) plain comment, ten siblings after the block: every wrapper, indicator, line ending and depth 1 and 2.
foreach ($wrap16 as $wl => $w) {
    foreach (['|', '>'] as $ind) {
        foreach (['LF' => "\n", 'CRLF' => "\r\n"] as $nll => $nl) {
            foreach ([1, 2] as $depth17) {
                $add17("A plain comment / {$wl} / {$nll} / {$ind} / depth {$depth17}",
                    $w($escN16($a17('password', $ind, $nl, $S13), $depth17)),
                    $w($escN16($a17('description', $ind, $nl, 'ordinary text'), $depth17)),
                    ['user: app', 'tail: end']);
            }
        }
    }
}
// (A) many heads on one physical line, literal backslash-n text.
foreach ([5, 40, 1500] as $n17) {
    $unit17 = "password: | # x\\n  Zq7mW2xR8v\\nuser: app\\n";
    $add17("A {$n17} repeated heads / unquoted", 'out: ' . str_repeat($unit17, $n17), 'out: ' . str_repeat("description: | # x\\n  ordinary text\\nuser: app\\n", $n17), ['user: app']);
}
// (B) Contract reproducers in plain PHP strings: a 4-backslash first break, K 2-backslash literals, the real 1-backslash break.
$b17 = static fn (int $k, string $key = 'password', string $body = 'Zq7mW2xR8v'): string => "out: {$key}: | # a\\\\\\\\n " . str_repeat("\\\\n ", $k) . "\\n  {$body}\\nuser: app\\n";
$reproB17 = "out: password: | # a\\\\\\\\n " . str_repeat("\\\\n ", 7) . "\\n  Zq7mW2xR8v\\nuser: app\\n";
assert_equal($reproB17, $b17(7), 'H17 precondition: the (B) helper equals the Contract reproducer');
assert_true(substr_count($reproB17, $bs15 . $bs15 . $bs15 . $bs15 . 'n') === 1 && substr_count($reproB17, $bs15 . $bs15 . 'n') === 8 && substr_count($reproB17, 'Zq7mW2xR8v') === 1, 'H17 precondition: the reproducer has a 4-run break, 7 two-run literal breaks (plus the 4-run counted once more) and the secret');
foreach ([7, 8, 20] as $k17) {
    $add17("B reproducer K={$k17} literal text", $b17($k17), $b17($k17, 'description', 'ordinary text'), ['user: app']);
    $add17("B reproducer K={$k17} literal text, single-quoted", "'" . $b17($k17) . "'", "'" . $b17($k17, 'description', 'ordinary text') . "'", ['user: app']);
    $add17("B reproducer K={$k17} literal text, >", str_replace('| #', '> #', $b17($k17)), str_replace('| #', '> #', $b17($k17, 'description', 'ordinary text')), ['user: app']);
}
// (B) generated: raw first break is \\n (escapes to a 4-run), later literals are \n (2-run), the real break is the 1-run.
$bRaw17 = static function (string $key, string $ind, int $k, string $nl, string $body, string $firstComment = 'a'): string {
    $cr = $nl === "\r\n";
    $first = $cr ? $GLOBALS['bs15'] . $GLOBALS['bs15'] . 'r' . $GLOBALS['bs15'] . $GLOBALS['bs15'] . 'n' : $GLOBALS['bs15'] . $GLOBALS['bs15'] . 'n';
    $lit = $cr ? $GLOBALS['bs15'] . 'r' . $GLOBALS['bs15'] . 'n' : $GLOBALS['bs15'] . 'n';
    return "{$key}: {$ind} # {$firstComment}{$first} " . str_repeat($lit . ' ', $k) . "{$nl}  {$body}{$nl}user: app{$nl}";
};
assert_equal($reproB17, 'out: ' . $escN16($bRaw17('password', '|', 7, "\n", $S13), 1), 'H17 precondition: the generated (B) builder equals the Contract reproducer at depth 1');
foreach ([7, 8, 20] as $k17) {
    foreach ($wrap16 as $wl => $w) {
        foreach (['|', '>'] as $ind) {
            foreach (['LF' => "\n", 'CRLF' => "\r\n"] as $nll => $nl) {
                foreach ([1, 2, 3] as $depth17) {
                    if ($depth17 === 3 && ($k17 === 20 || $ind === '>')) {
                        continue;
                    }
                    $add17("B longer first run K={$k17} / {$wl} / {$nll} / {$ind} / depth {$depth17}",
                        $w($escN16($bRaw17('password', $ind, $k17, $nl, $S13), $depth17)),
                        $w($escN16($bRaw17('description', $ind, $k17, $nl, 'ordinary text'), $depth17)),
                        ['user: app']);
                }
            }
        }
    }
}
// (B) a Windows path as the first escape (4-run before n and x), then 7, 8 or 20 literal breaks, then the real break.
foreach ([7, 8, 20] as $k17) {
    foreach ($wrap16 as $wl => $w) {
        foreach ([1, 2] as $depth17) {
            $mk = static fn (string $key, string $body): string => "{$key}: | # C:" . $GLOBALS['bs15'] . $GLOBALS['bs15'] . 'new' . $GLOBALS['bs15'] . $GLOBALS['bs15'] . 'x ' . str_repeat($GLOBALS['bs15'] . 'n ', $k17) . "\n  {$body}\nuser: app\n";
            $add17("B windows path first escape K={$k17} / {$wl} / depth {$depth17}",
                $w($escN16($mk('password', $S13), $depth17)),
                $w($escN16($mk('description', 'ordinary text'), $depth17)),
                []);
        }
    }
    $pathSrc = "out: password: | # C:\\\\\\\\new\\\\\\\\x " . str_repeat("\\\\n ", $k17) . "\\n  Zq7mW2xR8v\\nuser: app\\n";
    $add17("B windows path first escape K={$k17} literal text", $pathSrc, str_replace('password', 'description', str_replace('Zq7mW2xR8v', 'ordinary text', $pathSrc)), []);
}
assert_true(count($h17) === count($h17ok) && count($h17) > 120, 'H17 precondition: the case matrix is built (' . count($h17) . ' cases)');
foreach ($h17 as $label => $in) {
    assert_true(str_contains($in, $S13), "H17 {$label}: precondition: the input holds the secret");
    $viaRedact = HistoryText::redact($in);
    $viaClean = (string) (HistoryText::clean($in, 50000)['text'] ?? '');
    $viaInput = (string) (HistoryText::redact_input(['input' => $in])['input'] ?? '');
    foreach (['redact' => $viaRedact, 'clean' => $viaClean, 'redact_input' => $viaInput] as $via => $out) {
        assert_true(!str_contains($out, $S13), "H17 {$label}: {$via} removes the secret");
        assert_true(str_contains($out, '[redacted]'), "H17 {$label}: {$via} leaves a marker");
        foreach ($h17keep[$label] as $keep17) {
            assert_true(str_contains($out, $keep17), "H17 {$label}: {$via} keeps '{$keep17}'");
        }
        if (str_starts_with($label, 'A plain comment')) {
            assert_equal(10, substr_count($out, 'k: v'), "H17 {$label}: {$via} keeps all ten sibling lines");
        }
    }
    assert_equal($viaRedact, HistoryText::redact($viaRedact), "H17 {$label}: redact is idempotent");
    assert_equal($viaInput, HistoryText::redact_input(['input' => $viaInput])['input'], "H17 {$label}: redact_input is idempotent");
}
foreach ([5, 40, 1500] as $n17) {
    $in = $h17["A {$n17} repeated heads / unquoted"];
    foreach (['redact' => HistoryText::redact($in), 'redact_input' => (string) HistoryText::redact_input(['input' => $in])['input'], 'clean' => (string) HistoryText::clean($in, 50000)['text']] as $via => $out) {
        if ($via === 'clean' && $n17 === 1500) {
            assert_true(strlen($out) > 40000 && $out !== '[redacted]', "H17 A {$n17} repeated heads via {$via}: output is not wiped");
            continue;
        }
        assert_equal($n17, substr_count($out, 'user: app'), "H17 A {$n17} repeated heads via {$via}: every sibling stays");
        assert_equal($n17, substr_count($out, 'password: [redacted]'), "H17 A {$n17} repeated heads via {$via}: every head keeps its marker");
        if ($n17 === 1500) {
            assert_true(strlen($out) > 40000, "H17 A {$n17} repeated heads via {$via}: output stays above 40000 bytes");
        }
    }
}
foreach ($h17ok as $label => $in) {
    assert_equal($in, HistoryText::redact($in), "H17 non-secret {$label}: redact preserves bytes");
    if (strlen($in) <= 50000) {
        assert_equal($in, HistoryText::clean($in, 50000)['text'], "H17 non-secret {$label}: clean preserves bytes");
    }
    if (strlen($in) <= 50000) {
        assert_equal($in, HistoryText::redact_input(['input' => $in])['input'], "H17 non-secret {$label}: redact_input preserves bytes");
    }
}

/** Like h16_child(), but reports counts so a timing case can check leak and preserved siblings. */
function h17_child(string $payload, string $code): array
{
    $script = 'require ' . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . '; use HostAgent\\History\\HistoryText; '
        . '$x = stream_get_contents(STDIN); ' . $code
        . ' echo json_encode(["wiped" => $t === "[redacted]", "text" => mb_substr((string) $t, 0, 400), "leak" => str_contains((string) $t, "Zq7mW2xR8v"), "sib" => substr_count((string) $t, "user: app"), "heads" => substr_count((string) $t, "password: [redacted]")]);';
    $t = hrtime(true);
    $proc = proc_open(['timeout', '-k', '1', '20', 'php', '-r', $script], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) {
        return [null, ''];
    }
    fwrite($pipes[0], $payload);
    fclose($pipes[0]);
    $stdout = (string) stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    $exit = proc_close($proc);
    $secs = (hrtime(true) - $t) / 1e9;

    return [$exit === 0 ? $secs : null, $stdout];
}

// Whole units only, so that every head in the input is complete and countable.
$fullUnits17 = static fn (string $prefix, string $unit, int $size): array => [$prefix . str_repeat($unit, intdiv($size - strlen($prefix), strlen($unit)) + 1), intdiv($size - strlen($prefix), strlen($unit)) + 1];
$unitA17 = "password: | # plain note\\n  Zq7mW2xR8v\\nuser: app\\n";
$unitB17 = "password: | # a\\\\\\\\n " . str_repeat("\\\\n ", 7) . "\\n  Zq7mW2xR8v\\nuser: app\\n";
[$timedA17, $headsA17] = $fullUnits17('ordinary useful out: ', $unitA17, 58000);
[$timedB17, $headsB17] = $fullUnits17('ordinary useful out: ', $unitB17, 58000);
[$timedBu17] = $fullUnits17('ordinary useful ', $unitB17, 58000);
$timing17 = [
    'a many heads, plain comment and real break, one physical line' => [$timedA17, $headsA17],
    'b many heads, longer first run, 7 literal breaks, real break, unquoted' => [$timedB17, null],
    'b many heads, longer first run, 7 literal breaks, real break, no prefix' => [$timedBu17, null],
    'c one head, 4-run first break, 20000 literal breaks, real break' => ['ordinary useful out: password: | # a\\\\\\\\n ' . str_repeat("\\\\n ", 20000) . "\\n  Zq7mW2xR8v\\nuser: app\\n", 1],
];
foreach ($timing17 as $label => [$timed, $heads17]) {
    assert_true(strlen($timed) >= 58000, "H17 timing {$label}: input is at least 58000 bytes");
    foreach ([
        'clean' => '$t = HistoryText::clean($x, HistoryText::TEXT_MAX_CHARS)["text"];',
        'redact_input' => '$t = HistoryText::redact_input(["input" => $x])["input"];',
    ] as $via => $call) {
        [$secs, $stdout] = h17_child($timed, $call);
        assert_true($secs !== null, "H17 timing {$label} via {$via}: finished without error inside the 20 s cap");
        assert_true($secs !== null && $secs < 2.0, sprintf('H17 timing %s via %s: took %s s (limit 2.0 s)', $label, $via, $secs === null ? 'over 20' : sprintf('%.3f', $secs)));
        $result = json_decode($stdout, true);
        assert_true(is_array($result) && ($result['wiped'] ?? true) === false && str_contains((string) ($result['text'] ?? ''), 'ordinary useful'), "H17 timing {$label} via {$via}: useful text survives");
        assert_true(is_array($result) && ($result['leak'] ?? true) === false, "H17 timing {$label} via {$via}: no secret in the output");
        if ($heads17 !== null && str_starts_with($label, 'a ') && $via === 'redact_input') {
            assert_equal($heads17, $result['sib'] ?? -1, "H17 timing {$label} via {$via}: every sibling stays (one per head)");
        }
    }
}
// Growth under 4x (plus 0.25 s) when the (a) input doubles.
$previous17 = [];
foreach ([58000, 116000] as $size17) {
    [$timed] = $fullUnits17('ordinary useful out: ', $unitA17, $size17);
    foreach ([
        'clean' => '$t = HistoryText::clean($x, HistoryText::TEXT_MAX_CHARS)["text"];',
        'redact_input' => '$t = HistoryText::redact_input(["input" => $x])["input"];',
    ] as $via => $call) {
        [$secs, $stdout] = h16_child($timed, $call);
        assert_true($secs !== null && $secs < 2.0, "H17 growth a many heads, plain comment {$size17} via {$via}: under 2 seconds");
        $result = json_decode($stdout, true);
        assert_true(is_array($result) && ($result['wiped'] ?? true) === false && str_contains((string) ($result['text'] ?? ''), 'ordinary useful'), "H17 growth a many heads, plain comment {$size17} via {$via}: useful text survives");
        if (isset($previous17[$via]) && $secs !== null) {
            assert_true($secs < 4 * $previous17[$via] + 0.25, "H17 growth a many heads, plain comment via {$via}: bounded growth when the input doubles");
        }
        $previous17[$via] = $secs;
    }
}

echo "H18: raw block head after an unmatched quote, with a quote in its comment\n";
// An unmatched " earlier on the line pairs with a " in the comment into a valid-looking JSON string around the head.
// The JSON string reader skips the head, the decoded string holds no newline, and the line has no escaped break, so
// the comment must still end at the raw line break that BLOCK_HEAD itself required.
$S18 = 'Zq7mW2xR8v';
$h18 = [];
foreach (['x" ', 'say "hi ', 'a: "b" c" ', 'echo "a\\" '] as $pre18) {
    foreach (['# see "doc"', '# "q"', '# a "b" c "d"', '#"', '# it"s'] as $com18) {
        foreach (['LF' => "\n", 'CRLF' => "\r\n"] as $eol18 => $nl18) {
            foreach (['|', '>-'] as $ind18) {
                $doc18 = "{$pre18}password: {$ind18} {$com18}{$nl18}  {$S18}{$nl18}user: app{$nl18}";
                // The head line's CR goes with the block, as for a plain "password: |" head.
                $h18["raw {$pre18}{$com18} {$ind18} {$eol18}"] = [$doc18, "{$pre18}password: [redacted]\nuser: app{$nl18}"];
                $h18["json {$pre18}{$com18} {$ind18} {$eol18}"] = [json_encode($doc18), null];
                $h18["json2 {$pre18}{$com18} {$ind18} {$eol18}"] = [json_encode(json_encode($doc18)), null];
            }
        }
    }
}
foreach ($h18 as $label => [$in, $expected]) {
    $viaRedact = HistoryText::redact($in);
    $viaInput = HistoryText::redact_input(['input' => $in])['input'];
    foreach (['redact' => $viaRedact, 'clean' => HistoryText::clean($in, 50000)['text'], 'redact_input' => $viaInput] as $via => $out) {
        assert_true(!str_contains($out, $S18), "H18 {$label}: {$via} removes the secret");
        assert_true(str_contains($out, 'user: app'), "H18 {$label}: {$via} keeps the sibling");
    }
    if ($expected !== null) {
        assert_equal($expected, $viaRedact, "H18 {$label}: redact removes only the comment and the body");
    }
    assert_equal($viaRedact, HistoryText::redact($viaRedact), "H18 {$label}: redact is idempotent");
    assert_equal($viaInput, HistoryText::redact_input(['input' => $viaInput])['input'], "H18 {$label}: redact_input is idempotent");
}
foreach ([
    'non-secret key' => "x\" note: | # see \"doc\"\n  plain text\nuser: app\n",
    'marker-free comment line' => "x\" password is set # see \"doc\"\n  indented\nuser: app\n",
] as $label => $in) {
    assert_equal($in, HistoryText::redact($in), "H18 non-secret {$label}: redact preserves bytes");
}
$timed18 = 'ordinary useful ' . str_repeat("x\" password: | # see \"doc\"\n  {$S18}\nuser: app\n", 1300);
assert_true(strlen($timed18) >= 58000, 'H18 timing: input is at least 58000 bytes');
foreach ([
    'clean' => '$t = HistoryText::clean($x, HistoryText::TEXT_MAX_CHARS)["text"];',
    'redact_input' => '$t = HistoryText::redact_input(["input" => $x])["input"];',
] as $via => $call) {
    [$secs, $stdout] = h16_child($timed18, $call);
    assert_true($secs !== null && $secs < 2.0, "H18 timing via {$via}: under 2 seconds");
    $result = json_decode($stdout, true);
    assert_true(is_array($result) && ($result['wiped'] ?? true) === false && str_contains((string) ($result['text'] ?? ''), 'ordinary useful'), "H18 timing via {$via}: useful text survives");
}

echo "H19 to H23 helpers\n";
/**
 * A FIX case: S is gone and every $keep string stays via redact(), clean(TEXT_MAX_CHARS) and redact_input();
 * redact and redact_input are idempotent; when $expected is given, redact's output is exactly that.
 */
function h19_fix(string $label, string $in, ?string $expected, array $keep = ['user: app']): void
{
    $secret = 'Zq7mW2xR8v';
    $viaRedact = hredact($in);
    $viaInput = rin(['input' => $in]);
    $outs = [
        'redact' => is_string($viaRedact) ? $viaRedact : null,
        'clean' => (clean($in, HistoryText::TEXT_MAX_CHARS)['text'] ?? null),
        'redact_input' => is_array($viaInput) && is_string($viaInput['input'] ?? null) ? $viaInput['input'] : null,
    ];
    foreach ($outs as $via => $out) {
        assert_true(is_string($out), "{$label}: {$via} returns a string");
        assert_true(is_string($out) && !str_contains($out, $secret), "{$label}: {$via} removes the secret");
        foreach ($keep as $k) {
            assert_true(is_string($out) && str_contains($out, $k), "{$label}: {$via} keeps '{$k}'");
        }
    }
    if ($expected !== null) {
        assert_equal($expected, $viaRedact, "{$label}: redact gives the exact output");
    }
    assert_equal($viaRedact, hredact((string) $outs['redact']), "{$label}: redact is idempotent");
    assert_equal($viaInput, rin(['input' => (string) $outs['redact_input']]), "{$label}: redact_input is idempotent");
}

/** A control: redact(), clean(TEXT_MAX_CHARS) and redact_input() all return $expected (the input itself by default). */
function h19_control(string $label, string $in, ?string $expected = null): void
{
    $expected ??= $in;
    assert_equal($expected, hredact($in), "{$label}: redact preserves bytes");
    assert_equal($expected, clean($in, HistoryText::TEXT_MAX_CHARS)['text'] ?? null, "{$label}: clean preserves bytes");
    assert_equal(['input' => $expected], rin(['input' => $in]), "{$label}: redact_input preserves bytes");
}

$S19 = 'Zq7mW2xR8v';
$g19 = "f.yml:3:password: |\nf.yml-4-  {$S19}\nf.yml-5-user: app\n";
$gx19 = "f.yml:3:password: [redacted]\nf.yml-5-user: app\n";
$e19 = static fn (string $s): string => substr((string) json_encode($s), 1, -1);
$enc19 = static function (string $s, int $depth): string {
    for ($i = 0; $i < $depth; $i++) {
        $s = (string) json_encode($s);
    }

    return $s;
};
assert_equal("f.yml:3:password: |\\nf.yml-4-  {$S19}\\nf.yml-5-user: app\\n", $e19($g19), 'H19 precondition: $e escapes one level without the outer quotes');

echo "H19: grep output at JSON depth 2 and 3 (C1)\n";
// Intent: grep/ripgrep output (`file:N:` match line, `file-N-` context lines) holding a secret block scalar must
// lose the body when the whole text is JSON-encoded twice or three times, keep `user: app`, and be idempotent via
// redact(), clean() and redact_input(). The base shape has an exact output (the depth-0 $gx encoded the same way);
// the variants (no filename, CRLF, list item, nested key with a blank context line, a `# see "doc"` comment, a
// quoted key, a content/out wrapper) are checked by the FIX invariants. The same texts under `description` with a
// `hello` body stay byte for byte.
foreach ([2, 3] as $d19) {
    h19_fix("H19 base depth {$d19}", $enc19($g19, $d19), $enc19($gx19, $d19));
}
$variants19 = [
    'no filename' => static fn (string $k, string $b): string => "3:{$k}: |\n4-  {$b}\n5-user: app\n",
    'CRLF' => static fn (string $k, string $b): string => "f.yml:3:{$k}: |\r\nf.yml-4-  {$b}\r\nf.yml-5-user: app\r\n",
    'list item' => static fn (string $k, string $b): string => "f.yml:3:- {$k}: |\nf.yml-4-    {$b}\nf.yml-5-  user: app\n",
    'nested key, blank context line' => static fn (string $k, string $b): string => "f.yml-2-db:\nf.yml:3:  {$k}: |\nf.yml-4-    {$b}\nf.yml-5-\nf.yml-6-  user: app\n",
    'comment with quotes' => static fn (string $k, string $b): string => "f.yml:3:{$k}: | # see \"doc\"\nf.yml-4-  {$b}\nf.yml-5-user: app\n",
    'quoted key' => static fn (string $k, string $b): string => "f.yml:3:\"{$k}\": |\nf.yml-4-  {$b}\nf.yml-5-user: app\n",
];
foreach ($variants19 as $vLabel => $build) {
    foreach ([2, 3] as $d19) {
        h19_fix("H19 {$vLabel} depth {$d19}", $enc19($build('password', $S19), $d19), null);
        h19_control("H19 non-secret {$vLabel} depth {$d19}", $enc19($build('description', 'hello'), $d19));
    }
}
h19_fix('H19 content/out wrapper', (string) json_encode(['content' => json_encode(['out' => $g19])]), null);
$gOk19 = "f.yml:3:description: |\nf.yml-4-  hello\nf.yml-5-user: app\n";
foreach ([2, 3] as $d19) {
    h19_control("H19 non-secret base depth {$d19}", $enc19($gOk19, $d19));
}
h19_control('H19 non-secret content/out wrapper', (string) json_encode(['content' => json_encode(['out' => $gOk19])]));

echo "H20: a ' or b' lead before escaped grep or diff text (C2)\n";
// Intent: a py-repr (`'...'`) or bytes-repr (`b'...'`) fragment of one-level-escaped grep or diff-gutter text
// whose lead quote sits at the start of the text or right after a raw LF must lose the secret body and keep
// `user: app`, with the exact output being the redacted text escaped the same way. Any other lead (`out: `, `['`,
// `= '`) is an accepted limit and is deliberately not tested here.
$diff20 = " password: |\n+  {$S19}\n user: app\n";
$diffx20 = " password: [redacted]\n user: app\n";
$diffOk20 = " description: |\n+  hello\n user: app\n";
$leads20 = ['start' => "'", 'b start' => "b'", 'after LF' => "x\n'", 'b after LF' => "x\nb'"];
foreach ($leads20 as $lLabel => $lead) {
    h19_fix("H20 grep / {$lLabel}", $lead . $e19($g19) . "'", $lead . $e19($gx19) . "'");
    h19_fix("H20 diff gutter / {$lLabel}", $lead . $e19($diff20) . "'", $lead . $e19($diffx20) . "'");
    h19_control("H20 non-secret grep / {$lLabel}", $lead . $e19($gOk19) . "'");
    h19_control("H20 non-secret diff gutter / {$lLabel}", $lead . $e19($diffOk20) . "'");
}

echo "H21: raw lone CR (C3)\n";
// Intent: redact() turns every CR not followed by LF (after ANSI stripping) into LF, so a block scalar whose
// lines end in a lone CR loses its body like an LF one and keeps `user: app`. A CRLF pair is never touched, and a
// non-secret control comes back with only its lone CRs turned into LF. A JSON-escaped lone `\r` is an accepted
// limit and is not tested.
h19_fix('H21 unmatched quote and comment', "x\" password: | # see \"doc\"\r  {$S19}\ruser: app\r", "x\" password: [redacted]\nuser: app\n");
h19_fix('H21 no prefix, no comment', "password: |\r  {$S19}\ruser: app\r", "password: [redacted]\nuser: app\n");
h19_fix('H21 no prefix', "password: | # see \"doc\"\r  {$S19}\ruser: app\r", "password: [redacted]\nuser: app\n");
h19_fix('H21 no comment', "x\" password: |\r  {$S19}\ruser: app\r", "x\" password: [redacted]\nuser: app\n");
assert_equal("a\nb", hredact("a\rb"), 'H21 redact turns a lone CR into LF');
assert_equal("a\n\nb", hredact("a\r\rb"), 'H21 redact turns each of two lone CRs into LF');
assert_equal("a\n", hredact("a\r"), 'H21 redact turns a trailing lone CR into LF');
assert_equal("a\r\nb", hredact("a\r\nb"), 'H21 redact leaves CRLF alone');
assert_equal("a\r\nb", hredact("a\r\e[0m\nb"), 'H21 a CR followed by LF once ANSI codes are stripped stays a CR');
h19_control('H21 non-secret lone CR', "description: |\r  hello\ruser: app\r", "description: |\n  hello\nuser: app\n");
h19_control('H21 non-secret quoted lone CR', "x\" description: | # see \"doc\"\r  hello\ruser: app\r", "x\" description: | # see \"doc\"\n  hello\nuser: app\n");

echo "H22: block-head comment with backslash escapes after an unmatched quote (C4)\n";
// Intent: `x" password: | # <comment>` where the comment holds backslash escapes inside quotes (`"C:\new"`,
// `"a\nb"`, `x "C:\new\a" y`, all literal backslashes) must lose the comment and the body and keep `user: app`,
// also for `>-`, CRLF and grep, diff `+` and `cat -n` gutters (fail closed). The pinned sibling loss: with an
// `out: ` lead and literal `\n` breaks, the redaction runs to the raw line break, so `user: app` is lost while
// `next` on the following raw line stays. Non-secret controls stay byte for byte.
$bs22 = chr(92);
$comments22 = [
    'C:\\new' => '# see "C:' . $bs22 . 'new"',
    'a\\nb' => '# see "a' . $bs22 . 'nb"',
    'C:\\new\\a in words' => '# x "C:' . $bs22 . 'new' . $bs22 . 'a" y',
];
assert_equal("x\" password: | # see \"C:\\new\"\n  {$S19}\nuser: app\n", "x\" password: | {$comments22['C:\\new']}\n  {$S19}\nuser: app\n", 'H22 precondition: the builder reproduces the Contract input');
foreach ($comments22 as $cLabel => $com22) {
    foreach (['|', '>-'] as $ind22) {
        h19_fix("H22 {$cLabel} / {$ind22}", "x\" password: {$ind22} {$com22}\n  {$S19}\nuser: app\n", "x\" password: [redacted]\nuser: app\n");
        h19_control("H22 non-secret {$cLabel} / {$ind22}", "x\" description: {$ind22} {$com22}\n  hello\nuser: app\n");
    }
}
$com22 = $comments22['C:\\new'];
$shapes22 = [
    'CRLF' => static fn (string $k, string $b): string => "x\" {$k}: | {$com22}\r\n  {$b}\r\nuser: app\r\n",
    'raw grep gutter' => static fn (string $k, string $b): string => "f.yml:3:x\" {$k}: | {$com22}\nf.yml-4-  {$b}\nf.yml-5-user: app\n",
    'diff + gutter' => static fn (string $k, string $b): string => "+x\" {$k}: | {$com22}\n+  {$b}\n+user: app\n",
    'cat -n gutter' => static fn (string $k, string $b): string => "     1\tx\" {$k}: | {$com22}\n     2\t  {$b}\n     3\tuser: app\n",
];
foreach ($shapes22 as $sLabel => $build) {
    h19_fix("H22 {$sLabel}", $build('password', $S19), null);
    h19_control("H22 non-secret {$sLabel}", $build('description', 'hello'));
}
// Accepted sibling loss, pinned: single quotes, so the first three breaks are literal backslash-n.
$pin22 = 'out: x" password: | # see "doc"\n  ' . $S19 . '\nuser: app\n' . "\nnext\n";
h19_fix('H22 pinned sibling loss', $pin22, 'out: x" password: [redacted]' . "\nnext\n", ['next']);
h19_control('H22 non-secret pinned shape', 'out: x" description: | # see "doc"\n  hello\nuser: app\n' . "\nnext\n");

echo "H23: performance of the H19 to H22 shapes\n";
// Intent: each FIX shape repeated (whole units after a useful prefix) to 58000 and 116000 bytes finishes under 2 s
// via clean() and redact_input(), is not wiped to the marker, keeps the prefix, leaks no secret, and grows less
// than 4x (plus 0.25 s of process noise) when the input doubles.
$units23 = [
    'C1 depth 2' => $enc19($g19, 2) . "\n",
    'C1 depth 3' => $enc19($g19, 3) . "\n",
    'C2 quote lead after LF' => "'" . $e19($g19) . "'\n",
    'C2 b quote lead, diff gutter' => "b'" . $e19($diff20) . "'\n",
    'C3 lone CR' => "x\" password: | # see \"doc\"\r  {$S19}\ruser: app\r",
    'C4 escaped comment' => "x\" password: | {$com22}\n  {$S19}\nuser: app\n",
    'C4 pinned shape' => $pin22,
];
foreach ($units23 as $label => $unit) {
    $previous23 = [];
    foreach ([58000, 116000] as $size23) {
        $prefix23 = "ordinary useful\n";
        $timed = $prefix23 . str_repeat($unit, intdiv($size23 - strlen($prefix23), strlen($unit)) + 1);
        assert_true(strlen($timed) >= $size23, "H23 {$label} {$size23}: input is at least {$size23} bytes");
        foreach ([
            'clean' => '$t = HistoryText::clean($x, HistoryText::TEXT_MAX_CHARS)["text"];',
            'redact_input' => '$t = HistoryText::redact_input(["input" => $x])["input"];',
        ] as $via => $call) {
            [$secs, $stdout] = h17_child($timed, $call);
            assert_true($secs !== null && $secs < 2.0, sprintf('H23 %s %d via %s: took %s s (limit 2.0 s)', $label, $size23, $via, $secs === null ? 'over 20 or failed' : sprintf('%.3f', $secs)));
            $result = json_decode($stdout, true);
            assert_true(is_array($result) && ($result['wiped'] ?? true) === false && str_contains((string) ($result['text'] ?? ''), 'ordinary useful'), "H23 {$label} {$size23} via {$via}: not wiped, useful text survives");
            assert_true(is_array($result) && ($result['leak'] ?? true) === false, "H23 {$label} {$size23} via {$via}: no secret in the output");
            if (isset($previous23[$via]) && $secs !== null) {
                assert_true($secs < 4 * $previous23[$via] + 0.25, "H23 {$label} via {$via}: bounded growth when the input doubles");
            }
            $previous23[$via] = $secs;
        }
    }
}

echo "H24: a lone CR inside a secret block body line (C3a)\n";
// Intent: C3 turns a lone CR into LF, and that must not split a secret block body line so that the text after
// the CR escapes redaction (fail closed). For a body line holding a lone CR (secret after the CR, unindented or
// indented; secret before the CR; several CRs), under no gutter, grep, diff `+` and `cat -n` gutters, a `- ` list
// item key, `>-`, and with more normal body lines after it, S is gone and the sibling stays via redact(), clean()
// and redact_input(), idempotently. The main raw shape has an exact output. The same texts under `description`
// with `hello` change only by each lone CR becoming LF. Accepted limits, not tested: a ' or b' lead with an
// under-indented body, a JSON-escaped lone `\r`, the C5 family.
h19_fix('H24 main shape', "password: |\n  part1\r{$S19}\nuser: app\n", "password: [redacted]\nuser: app\n");
h19_fix('H24 grep gutter, Contract input', "f.yml:3:password: |\nf.yml-4-  part1\r  {$S19}\nf.yml-5-user: app\n", null, ['f.yml-5-user: app']);
$bodies24 = [
    'secret after CR, unindented' => static fn (string $v): string => "part1\r{$v}",
    'secret after CR, two spaces' => static fn (string $v): string => "part1\r  {$v}",
    'secret after CR, four spaces' => static fn (string $v): string => "part1\r    {$v}",
    'secret before CR' => static fn (string $v): string => "{$v}\rpart2",
    'several CRs' => static fn (string $v): string => "part1\rpart2\r{$v}\rpart3",
];
$shapes24 = [
    'no gutter' => [static fn (string $k, string $b): string => "{$k}: |\n  {$b}\nuser: app\n", 'user: app'],
    'grep gutter' => [static fn (string $k, string $b): string => "f.yml:3:{$k}: |\nf.yml-4-  {$b}\nf.yml-5-user: app\n", 'f.yml-5-user: app'],
    'diff + gutter' => [static fn (string $k, string $b): string => " {$k}: |\n+  {$b}\n user: app\n", ' user: app'],
    'cat -n gutter' => [static fn (string $k, string $b): string => "     1\t{$k}: |\n     2\t  {$b}\n     3\tuser: app\n", "     3\tuser: app"],
    'list item key' => [static fn (string $k, string $b): string => "- {$k}: |\n    {$b}\n  user: app\n", '  user: app'],
    '>- indicator' => [static fn (string $k, string $b): string => "{$k}: >-\n  {$b}\nuser: app\n", 'user: app'],
    'more body lines after' => [static fn (string $k, string $b): string => "{$k}: |\n  {$b}\n  part8\n  part9\nuser: app\n", 'user: app'],
];
$lf24 = static fn (string $s): string => (string) preg_replace('/\r(?!\n)/', "\n", $s);
foreach ($shapes24 as $sLabel => [$build, $keep24]) {
    foreach ($bodies24 as $bLabel => $body) {
        h19_fix("H24 {$sLabel} / {$bLabel}", $build('password', $body($S19)), null, [$keep24]);
        $ok24 = $build('description', $body('hello'));
        h19_control("H24 non-secret {$sLabel} / {$bLabel}", $ok24, $lf24($ok24));
    }
}
$ctl24 = "description: |\n  part1\rhello\nuser: app\n";
h19_control('H24 non-secret Contract control', $ctl24, "description: |\n  part1\nhello\nuser: app\n");
$units24 = [
    'main shape' => "password: |\n  part1\r{$S19}\nuser: app\n",
    'grep gutter' => "f.yml:3:password: |\nf.yml-4-  part1\r  {$S19}\nf.yml-5-user: app\n",
];
foreach ($units24 as $label => $unit) {
    $previous24 = [];
    foreach ([58000, 116000] as $size24) {
        $prefix24 = "ordinary useful\n";
        $timed = $prefix24 . str_repeat($unit, intdiv($size24 - strlen($prefix24), strlen($unit)) + 1);
        assert_true(strlen($timed) >= $size24, "H24 timing {$label} {$size24}: input is at least {$size24} bytes");
        foreach ([
            'clean' => '$t = HistoryText::clean($x, HistoryText::TEXT_MAX_CHARS)["text"];',
            'redact_input' => '$t = HistoryText::redact_input(["input" => $x])["input"];',
        ] as $via => $call) {
            [$secs, $stdout] = h17_child($timed, $call);
            assert_true($secs !== null && $secs < 2.0, sprintf('H24 timing %s %d via %s: took %s s (limit 2.0 s)', $label, $size24, $via, $secs === null ? 'over 20 or failed' : sprintf('%.3f', $secs)));
            $result = json_decode($stdout, true);
            assert_true(is_array($result) && ($result['wiped'] ?? true) === false && str_contains((string) ($result['text'] ?? ''), 'ordinary useful'), "H24 timing {$label} {$size24} via {$via}: not wiped, useful text survives");
            assert_true(is_array($result) && ($result['leak'] ?? true) === false, "H24 timing {$label} {$size24} via {$via}: no secret in the output");
            if (isset($previous24[$via]) && $secs !== null) {
                assert_true($secs < 4 * $previous24[$via] + 0.25, "H24 timing {$label} via {$via}: bounded growth when the input doubles");
            }
            $previous24[$via] = $secs;
        }
    }
}

echo "H25: a block-head comment ends at the first CR or LF (C3b)\n";
// Intent: in a C3 shape (lone CR as the only separator) a block-head comment ends at the first CR or LF, so a later
// LF does not pull the sibling and following lines into the redaction. Exact outputs follow C3's forms: the head
// becomes `password: [redacted]`, lone CRs become LF, CRLF stays. Covered: with and without the `x" ` prefix, no
// comment, `# c` and `# see "doc"`, endings `\r\n` and `\rmore\n`, a grep-prefixed head, a C3 unit followed by an
// LF-separated YAML block, and a 2000-line lone-CR run that must not collapse. Non-secret controls change only by
// lone CRs becoming LF. Timing as H23.
$lf25 = static fn (string $s): string => (string) preg_replace('/\r(?!\n)/', "\n", $s);
$ends25 = ['CRLF end' => ["\r\n", "\r\n"], 'CR more LF end' => ["\rmore\n", "\nmore\n"]];
foreach (['x" prefix' => 'x" ', 'no prefix' => ''] as $pLabel => $pre25) {
    foreach (['no comment' => '', 'plain comment' => ' # c', 'quoted comment' => ' # see "doc"'] as $cLabel => $com25) {
        foreach ($ends25 as $eLabel => [$endIn25, $endOut25]) {
            $keep25 = $eLabel === 'CR more LF end' ? ['user: app', 'more'] : ['user: app'];
            h19_fix("H25 {$pLabel} / {$cLabel} / {$eLabel}", "{$pre25}password: |{$com25}\r  {$S19}\ruser: app{$endIn25}", "{$pre25}password: [redacted]\nuser: app{$endOut25}", $keep25);
            $ok25 = "{$pre25}description: |{$com25}\r  hello\ruser: app{$endIn25}";
            h19_control("H25 non-secret {$pLabel} / {$cLabel} / {$eLabel}", $ok25, $lf25($ok25));
        }
    }
}
foreach (['plain comment' => ' # c', 'quoted comment' => ' # see "doc"'] as $cLabel => $com25) {
    foreach ($ends25 as $eLabel => [$endIn25, $endOut25]) {
        $in25 = "f.yml:3:password: |{$com25}\rf.yml-4-  {$S19}\rf.yml-5-user: app{$endIn25}";
        h19_fix("H25 grep head / {$cLabel} / {$eLabel}", $in25, "f.yml:3:password: [redacted]\nf.yml-5-user: app{$endOut25}", ['f.yml-5-user: app']);
        $ok25 = "f.yml:3:description: |{$com25}\rf.yml-4-  hello\rf.yml-5-user: app{$endIn25}";
        h19_control("H25 non-secret grep head / {$cLabel} / {$eLabel}", $ok25, $lf25($ok25));
    }
}
$follow25 = static fn (string $k, string $b): string => "x\" {$k}: | # see \"doc\"\r  {$b}\ruser: app\r\nnext\n{$k}: |\n  {$b}\nhost: db1\n";
h19_fix('H25 C3 unit then LF YAML block', $follow25('password', $S19), "x\" password: [redacted]\nuser: app\r\nnext\npassword: [redacted]\nhost: db1\n", ['user: app', 'next', 'host: db1']);
h19_control('H25 non-secret C3 unit then LF YAML block', $follow25('description', 'hello'), $lf25($follow25('description', 'hello')));
$long25 = static fn (string $k, string $b): string => "{$k}: | # c\r  {$b}\r" . str_repeat("line of useful output\r", 2000) . "end\n";
$longIn25 = $long25('password', $S19);
h19_fix('H25 long lone-CR run', $longIn25, "password: [redacted]\n" . str_repeat("line of useful output\n", 2000) . "end\n", ['line of useful output', 'end']);
$longRin25 = rin(['input' => $longIn25]);
foreach ([
    'redact' => hredact($longIn25),
    'clean' => clean($longIn25, HistoryText::TEXT_MAX_CHARS)['text'] ?? null,
    'redact_input' => is_array($longRin25) ? ($longRin25['input'] ?? null) : null,
] as $via => $out25) {
    assert_true(is_string($out25) && strlen($out25) > 1000, "H25 long lone-CR run: {$via} output is well over 1000 bytes (not collapsed)");
    assert_true(is_string($out25) && substr_count($out25, 'line of useful output') === 2000, "H25 long lone-CR run: {$via} keeps all 2000 useful lines");
}
h19_control('H25 non-secret long lone-CR run', $long25('description', 'hello'), $lf25($long25('description', 'hello')));
$unit25 = "x\" password: | # see \"doc\"\r  {$S19}\ruser: app\r\n";
$previous25 = [];
foreach ([58000, 116000] as $size25) {
    $prefix25 = "ordinary useful\n";
    $count25 = intdiv($size25 - strlen($prefix25), strlen($unit25)) + 1;
    $timed = $prefix25 . str_repeat($unit25, $count25);
    assert_true(strlen($timed) >= $size25, "H25 timing {$size25}: input is at least {$size25} bytes");
    foreach ([
        'clean' => '$t = HistoryText::clean($x, HistoryText::TEXT_MAX_CHARS)["text"];',
        'redact_input' => '$t = HistoryText::redact_input(["input" => $x])["input"];',
    ] as $via => $call) {
        [$secs, $stdout] = h17_child($timed, $call);
        assert_true($secs !== null && $secs < 2.0, sprintf('H25 timing %d via %s: took %s s (limit 2.0 s)', $size25, $via, $secs === null ? 'over 20 or failed' : sprintf('%.3f', $secs)));
        $result = json_decode($stdout, true);
        assert_true(is_array($result) && ($result['wiped'] ?? true) === false && str_contains((string) ($result['text'] ?? ''), 'ordinary useful'), "H25 timing {$size25} via {$via}: not wiped, useful text survives");
        assert_true(is_array($result) && ($result['leak'] ?? true) === false, "H25 timing {$size25} via {$via}: no secret in the output");
        assert_true(is_array($result) && str_contains((string) ($result['text'] ?? ''), 'user: app'), "H25 timing {$size25} via {$via}: user: app kept");
        // At 116000 the redacted text (~78 KB) is over TEXT_MAX_CHARS, so redact_input trims it by design; the
        // over-redaction check then covers the kept part only (below, in process).
        if ($via === 'redact_input' && $size25 === 58000) {
            assert_true(is_array($result) && ($result['sib'] ?? 0) === $count25, "H25 timing {$size25} via redact_input: every unit keeps its user: app");
        }
        if (isset($previous25[$via]) && $secs !== null) {
            assert_true($secs < 4 * $previous25[$via] + 0.25, "H25 timing via {$via}: bounded growth when the input doubles");
        }
        $previous25[$via] = $secs;
    }
    if ($size25 === 116000) {
        $big25 = rin(['input' => $timed]);
        $bigOut25 = is_array($big25) && is_string($big25['input'] ?? null) ? $big25['input'] : '';
        $markerAt25 = strpos($bigOut25, "\n\u{2026}[trimmed: ");
        assert_true($markerAt25 !== false, 'H25 timing 116000 via redact_input: the output is trimmed (over TEXT_MAX_CHARS)');
        $kept25 = $markerAt25 === false ? $bigOut25 : substr($bigOut25, 0, $markerAt25);
        $head25 = 'x" password: [redacted]' . "\n";
        $sibling25 = "user: app\r\n";
        $heads25 = 0;
        $bad25 = 0;
        for ($at25 = strpos($kept25, $head25); $at25 !== false; $at25 = strpos($kept25, $head25, $at25 + 1)) {
            $heads25++;
            $after25 = substr($kept25, $at25 + strlen($head25), strlen($sibling25));
            if ($after25 !== substr($sibling25, 0, strlen($after25))) {
                $bad25++;
            }
        }
        assert_true($heads25 > 1000, "H25 timing 116000 via redact_input: the kept part holds over 1000 redacted heads ({$heads25})");
        assert_equal(0, $bad25, 'H25 timing 116000 via redact_input: every redacted head in the kept part is followed by its user: app');
    }
}

echo "H26: an escaped lone CR inside a head comment in JSON-encoded text (C3c)\n";
// Intent: in JSON-encoded text (depth 1 and 2), a block-head comment holding an escaped lone `\r` (a raw CR only in
// the decoded view) must still end at the escaped `\n`, so the escaped body is redacted and `user: app` kept, via
// redact(), clean() and redact_input(), idempotently. The base example has exact outputs (depth 1 from the Contract,
// depth 2 the same redacted text encoded twice). The escaped CR-ended api_key shape is the escaped lone-`\r`
// accepted limit for siblings, so only S gone and idempotence are asserted there. Non-secret controls stay byte for
// byte. Accepted limit, not tested: raw lone-CR line ends plus a lone CR inside a body line with unindented text.
$builders26 = [
    'base' => [static fn (string $k, string $b): string => "{$k}: | # a\rb\n  {$b}\nuser: app\n", 'user: app'],
    'x" lead' => [static fn (string $k, string $b): string => "x\" {$k}: | # a\rb\n  {$b}\nuser: app\n", 'user: app'],
    'plain comment with CR' => [static fn (string $k, string $b): string => "{$k}: | # c\rd\n  {$b}\nuser: app\n", 'user: app'],
    'quoted comment, CR after quotes' => [static fn (string $k, string $b): string => "{$k}: | # see \"doc\"\rmore\n  {$b}\nuser: app\n", 'user: app'],
    'quoted comment, CR inside quotes' => [static fn (string $k, string $b): string => "{$k}: | # see \"do\rc\"\n  {$b}\nuser: app\n", 'user: app'],
    'x" lead, quoted comment with CR' => [static fn (string $k, string $b): string => "x\" {$k}: | # see \"doc\"\rmore\n  {$b}\nuser: app\n", 'user: app'],
    'grep head, comment with CR' => [static fn (string $k, string $b): string => "f.yml:3:{$k}: | # c\rd\nf.yml-4-  {$b}\nf.yml-5-user: app\n", 'f.yml-5-user: app'],
];
assert_equal('"password: | # a\\rb\\n  ' . $S19 . '\\nuser: app\\n"', $enc19($builders26['base'][0]('password', $S19), 1), 'H26 precondition: depth 1 is the Contract input');
h19_fix('H26 base depth 1, Contract example', $enc19($builders26['base'][0]('password', $S19), 1), "\"password: [redacted]\\nuser: app\\n\"");
h19_fix('H26 base depth 2', $enc19($builders26['base'][0]('password', $S19), 2), $enc19("password: [redacted]\nuser: app\n", 2));
foreach ($builders26 as $bLabel => [$build, $keep26]) {
    foreach ([1, 2] as $d26) {
        if ($bLabel !== 'base') {
            h19_fix("H26 {$bLabel} depth {$d26}", $enc19($build('password', $S19), $d26), null, [$keep26]);
        }
        h19_control("H26 non-secret {$bLabel} depth {$d26}", $enc19($build('description', 'hello'), $d26));
    }
    h19_fix("H26 {$bLabel} content/out wrapper", (string) json_encode(['content' => json_encode(['out' => $build('password', $S19)])]), null, [$keep26]);
    h19_control("H26 non-secret {$bLabel} content/out wrapper", (string) json_encode(['content' => json_encode(['out' => $build('description', 'hello')])]));
}
// Accepted sibling limit (escaped lone `\r` line ends): only S gone and idempotence.
$crEnded26 = static fn (string $k, string $b): string => (string) json_encode("x\" - {$k}: | # see \"C:\\new\"\r    {$b}\r  user: app\r\rmore\n");
h19_fix('H26 escaped CR-ended api_key shape', $crEnded26('api_key', $S19), null, []);
h19_control('H26 non-secret escaped CR-ended shape', $crEnded26('description', 'hello'));
$unit26 = $enc19($builders26['base'][0]('password', $S19), 1) . "\n";
$previous26 = [];
foreach ([58000, 116000] as $size26) {
    $prefix26 = "ordinary useful\n";
    $count26 = intdiv($size26 - strlen($prefix26), strlen($unit26)) + 1;
    $timed = $prefix26 . str_repeat($unit26, $count26);
    assert_true(strlen($timed) >= $size26, "H26 timing {$size26}: input is at least {$size26} bytes");
    foreach ([
        'clean' => '$t = HistoryText::clean($x, HistoryText::TEXT_MAX_CHARS)["text"];',
        'redact_input' => '$t = HistoryText::redact_input(["input" => $x])["input"];',
    ] as $via => $call) {
        [$secs, $stdout] = h17_child($timed, $call);
        assert_true($secs !== null && $secs < 2.0, sprintf('H26 timing %d via %s: took %s s (limit 2.0 s)', $size26, $via, $secs === null ? 'over 20 or failed' : sprintf('%.3f', $secs)));
        $result = json_decode($stdout, true);
        assert_true(is_array($result) && ($result['wiped'] ?? true) === false && str_contains((string) ($result['text'] ?? ''), 'ordinary useful'), "H26 timing {$size26} via {$via}: not wiped, useful text survives");
        assert_true(is_array($result) && ($result['leak'] ?? true) === false, "H26 timing {$size26} via {$via}: no secret in the output");
        assert_true(is_array($result) && str_contains((string) ($result['text'] ?? ''), 'user: app'), "H26 timing {$size26} via {$via}: user: app kept");
        // Above TEXT_MAX_CHARS the output is trimmed by design, so the exact sibling count is checked at 58000 only.
        if ($via === 'redact_input' && $size26 === 58000) {
            assert_true(is_array($result) && ($result['sib'] ?? 0) === $count26, "H26 timing {$size26} via redact_input: every unit keeps its user: app");
        }
        if (isset($previous26[$via]) && $secs !== null) {
            assert_true($secs < 4 * $previous26[$via] + 0.25, "H26 timing via {$via}: bounded growth when the input doubles");
        }
        $previous26[$via] = $secs;
    }
}

echo "H27: a raw lone CR right before a secret block head\n";
// Intent: when the only separator between earlier text and a secret block head is a raw lone CR, the block body
// (S) is still removed and the following sibling line is kept, via redact(), clean() and redact_input(),
// idempotently. Probes: a `- item` lead, a grep-prefixed head after a progress line, an indented head whose
// indented sibling must survive, and a `  50%` lead (a probe, not a control). Variants cover other leads,
// indicators and several CRs. B1: a prefix (grep `file:N:`/`N:`, `cat -n` gutter, diff `+`) at the raw line start,
// before the lone CR, belongs to that line, so the body lines carrying the same prefix are still content to remove
// and the prefixed sibling stays.
// Controls: the `Progress` lead loses S, keeps the sibling and keeps its exact output; texts with no lone CR keep
// their pinned output byte for byte; the same texts under `description` change only by each lone CR becoming LF.
// Timing allows less than 4x the 58000 time plus 0.25 s when the input doubles. A JSON-escaped `\r` is out of scope.
$lf27 = static fn (string $s): string => (string) preg_replace('/\r(?!\n)/', "\n", $s);
$probes27 = [
    'list item lead' => [static fn (string $k, string $b): string => "- item\r{$k}: |\n  {$b}\nuser: app\n", ['user: app', '[redacted]']],
    'grep head after progress' => [static fn (string $k, string $b): string => "Progress\rf.yml:3:{$k}: |\nf.yml-4-  {$b}\nf.yml-5-user: app\n", ['f.yml-5-user: app']],
    'indented head' => [static fn (string $k, string $b): string => "x\r  {$k}: |\n    {$b}\n  user: app\n", ['  user: app']],
    '50% lead' => [static fn (string $k, string $b): string => "  50%\r{$k}: |\n  {$b}\nuser: app\n", ['user: app']],
];
$variants27 = [
    'list item lead, | then >-' => static fn (string $k, string $b): string => "- item\r{$k}: >-\n  {$b}\nuser: app\n",
    'list item lead, |- with comment' => static fn (string $k, string $b): string => "- item\r{$k}: |- # c\n  {$b}\nuser: app\n",
    'star item lead' => static fn (string $k, string $b): string => "* item\r{$k}: |\n  {$b}\nuser: app\n",
    'several lone CRs before the head' => static fn (string $k, string $b): string => "- a\r- b\r- c\r{$k}: |\n  {$b}\nuser: app\n",
    'list item lead, two body lines' => static fn (string $k, string $b): string => "- item\r{$k}: |\n  {$b}\n  {$b}\nuser: app\n",
    'grep head after list item' => static fn (string $k, string $b): string => "- item\rf.yml:3:{$k}: |\nf.yml-4-  {$b}\nf.yml-5-user: app\n",
    'indented head after list item' => static fn (string $k, string $b): string => "- item\r  {$k}: |\n    {$b}\n  user: app\n",
    'indented list-item head' => static fn (string $k, string $b): string => "x\r- {$k}: |\n    {$b}\n  user: app\n",
];
$b1Probes27 = [
    'B1a grep prefix before the CR' => ["f.yml:3:x\rpassword: |\nf.yml-4-  {$S19}\nf.yml-5-user: app\n", 'f.yml-5-user: app'],
    'B1b N: prefix before the CR' => ["3:x\rpassword: |\n4-  {$S19}\n5-user: app\n", '5-user: app'],
    'B1c cat -n gutter before the CR' => ["1\tx\rpassword: |\n2\t  {$S19}\n3\tuser: app\n", "3\tuser: app"],
    'B1d diff + before the CR' => ["+x\rpassword: |\n+  {$S19}\n+user: app\n", '+user: app'],
    'B1e grep prefix, indented head' => ["f.yml:3:x\r  password: |\nf.yml-4-    {$S19}\nf.yml-5-  user: app\n", 'f.yml-5-  user: app'],
    'B1f grep prefix, list-item heads' => ["f.yml:3:  - x\r  - password: |\nf.yml-4-      {$S19}\nf.yml-5-    user: app\n", 'f.yml-5-    user: app'],
];
foreach ($b1Probes27 as $label => [$in27, $keep27]) {
    h19_fix("H27 {$label}", $in27, null, [$keep27]);
}
// P1: a `+`/`-` lead (diff-like) before the lone CR must not hide a head that carries its own gutter or diff prefix
// after the CR; the result matches the LF form: body removed, prefixed sibling kept.
$a27 = "\xE2\x86\x92";
$p1Probes27 = [
    'P1a - lead, cat -n head' => ["-\r   1\tpassword: |\n   2\t  {$S19}\n   3\tuser: app\n", "   3\tuser: app"],
    'P1b --x lead, cat -n head' => ["--x\r   1\tpassword: |\n   2\t  {$S19}\n   3\tuser: app\n", "   3\tuser: app"],
    'P1c ++x lead, cat -n head' => ["++x\r   1\tpassword: |\n   2\t  {$S19}\n   3\tuser: app\n", "   3\tuser: app"],
    'P1d -- x lead, diff + head' => ["-- x\r+  password: |\n+    {$S19}\n+  user: app\n", '+  user: app'],
    'P1e - lead, arrow gutter head' => ["-\r1{$a27}password: |\n2{$a27}  {$S19}\n3{$a27}user: app\n", "3{$a27}user: app"],
    'P1f ++x lead, space-tab gutter head' => ["++x\r \tpassword: |\n \t  {$S19}\n \tuser: app\n", " \tuser: app"],
    'P1g +x lead, diff + head' => ["+x\r+  password: |\n+    {$S19}\n+  user: app\n", '+  user: app'],
    'P1h cat -n lead, cat -n indented head' => ["1\tx\r2\t  password: |\n3\t    {$S19}\n4\t  user: app\n", "4\t  user: app"],
];
foreach ($p1Probes27 as $label => [$in27, $keep27]) {
    h19_fix("H27 {$label}", $in27, null, [$keep27]);
}
// S1: a gutter (`cat -n` `12\t`/`   1\t`, arrow) at the raw line start, then a lone CR, then a head indented with plain
// spaces: the gutter still belongs to the head's line, so the body lines carrying that gutter are the head's body.
// S is removed and a marker left via redact(), clean() and redact_input(), idempotently. The sibling at the head's
// own indent stays, as in the same text with the gutter on the head line, also for a list-item head whose body is
// deeper than the item content. S1f: the same lead with body lines carrying no gutter redacts like its CR-as-LF
// form, sibling kept. Control: a `+` lead with a plain head (S gone).
$s1Probes27 = [
    'S1a cat -n lead, spaced head, repeated gutter number' => ["12\tprogress\r  password: |\n13\t    {$S19}\n13\t  user: app\n", ['[redacted]', "13\t  user: app"]],
    'S1b cat -n lead, spaced head' => ["12\tprogress\r  password: |\n13\t    {$S19}\n14\t  user: app\n", ['[redacted]', "14\t  user: app"]],
    'S1c space-tab gutter lead, spaced head' => ["   1\tprogress\r  password: |\n   2\t    {$S19}\n   3\t  user: app\n", ['[redacted]', "   3\t  user: app"]],
    'S1d arrow gutter lead, spaced head' => ["1{$a27}progress\r  password: |\n2{$a27}    {$S19}\n3{$a27}  user: app\n", ['[redacted]', "3{$a27}  user: app"]],
    'S1e cat -n lead, spaced list-item head, deeper body' => ["12\tprogress\r  - password: |\n13\t      {$S19}\n14\t  user: app\n", ['[redacted]', "14\t  user: app"]],
    'S1f cat -n lead, spaced head, body without gutter' => ["12\tprogress\r  password: |\n    {$S19}\n  user: app\n", ['[redacted]', "\n  user: app\n"]],
    'S1f arrow gutter lead, spaced head, body without gutter' => ["1{$a27}progress\r  password: |\n    {$S19}\n  user: app\n", ['[redacted]', "\n  user: app\n"]],
    'S1f space-tab gutter lead, spaced head, body without gutter' => ["   1\tprogress\r  password: |\n    {$S19}\n  user: app\n", ['[redacted]', "\n  user: app\n"]],
    'S1 control + lead, spaced head' => ["+progress\r  password: |\n+    {$S19}\n+  user: app\n", []],
];
foreach ($s1Probes27 as $label => [$in27, $keep27]) {
    h19_fix("H27 {$label}", $in27, null, $keep27);
}
// R3: a `+`/`-` at the raw line start (a spinner frame or a diff-like lead, alone or after a gutter) before a lone CR
// is not a diff marker for the head's body: a minimally indented body is still removed with a marker left, idempotently.
// The sibling stays where it is a plain line after the body; after a gutter lead the gutter-prefixed sibling stays.
$r3Probes27 = [
    'R3a - spinner frame, list-item head' => ["-\r- password: |\n   {$S19}\nuser: app\n", ['[redacted]', "\nuser: app\n"]],
    'R3b +x lead, list-item head' => ["+x\r- password: |\n   {$S19}\nuser: app\n", ['[redacted]', "\nuser: app\n"]],
    'R3c several spinner frames, list-item head' => ["-\r\\\r|\r/\r- password: |\n   {$S19}\nuser: app\n", ['[redacted]', "\nuser: app\n"]],
    'R3d space-tab gutter and + lead, one-space head' => ["   1\t+\r db_password: |\n   2\t  {$S19}\n   2\tuser: app\n", ['[redacted]', "   2\tuser: app"]],
    'R3e cat -n gutter and + lead, one-space head' => ["12\t+\r password: |\n13\t  {$S19}\n14\tuser: app\n", ['[redacted]', "14\tuser: app"]],
    'R3f gutter, space lead, marker line, |- head' => ["   1\t \r[redacted]\rtoken: |-\n   1\t {$S19}\n   1\t more\n   1\t user: app\n", ['[redacted]']],
];
foreach ($r3Probes27 as $label => [$in27, $keep27]) {
    h19_fix("H27 {$label}", $in27, null, $keep27);
}
// R4: an explicit indentation indicator (`|1`) with a more-indented first line after a `-` lead (alone or after a
// gutter) and a lone CR: every body line is removed with a marker left, idempotently, and the sibling stays where the
// CR-as-LF form keeps it. Control: the same head with no lone CR loses S.
$r4Probes27 = [
    'R4a - spinner frame, list-item head, |1' => ["-\r- password: |1\n    {$S19}\n   {$S19}\n  user: app\n", ['[redacted]', "\n  user: app\n"]],
    'R4b cat -n gutter and - lead, spaced head, |1' => ["   3\t-\r  password: |1\n   4\t    {$S19}\n   5\t   {$S19}\n   6\t  user: app\n", ['[redacted]']],
    'R4 control list-item head, |1, no lone CR' => ["- password: |1\n    {$S19}\n   {$S19}\n  user: app\n", []],
];
foreach ($r4Probes27 as $label => [$in27, $keep27]) {
    h19_fix("H27 {$label}", $in27, null, $keep27);
}
// R4c: a long run of blank (or space-only) lines after a head that follows a `-` lead and a lone CR must not exhaust
// the regex limits: redact(), clean() and redact_input() each finish under 2 s, are not reduced to the bare marker,
// keep `user: app` and leak no secret.
$r4cInputs27 = [
    'R4c 95000 blank lines, no body' => "-\rpassword: |\n" . str_repeat("\n", 95000) . "user: app\n",
    'R4c 95000 blank lines, then a body' => "-\rpassword: |\n" . str_repeat("\n", 95000) . "  {$S19}\nuser: app\n",
    'R4c 50000 space-only lines, list-item head, then a body' => "-\r- password: |\n" . str_repeat(" \n", 50000) . "   {$S19}\nuser: app\n",
];
foreach ($r4cInputs27 as $label => $in27) {
    foreach ([
        'redact' => '$t = HistoryText::redact($x);',
        'clean' => '$t = HistoryText::clean($x, HistoryText::TEXT_MAX_CHARS)["text"];',
        'redact_input' => '$t = HistoryText::redact_input(["input" => $x])["input"];',
    ] as $via => $call) {
        [$secs, $stdout] = h17_child($in27, $call);
        $result = json_decode($stdout, true);
        assert_true($secs !== null && $secs < 2.0, sprintf('H27 %s via %s: took %s s (limit 2.0 s)', $label, $via, $secs === null ? 'over 20 or failed' : sprintf('%.3f', $secs)));
        assert_true(is_array($result) && ($result['wiped'] ?? true) === false, "H27 {$label} via {$via}: not reduced to the bare marker");
        assert_true(is_array($result) && ($result['sib'] ?? 0) >= 1, "H27 {$label} via {$via}: keeps 'user: app'");
        assert_true(is_array($result) && ($result['leak'] ?? true) === false, "H27 {$label} via {$via}: no secret in the output");
    }
}
foreach ($probes27 as $label => [$build, $keep27]) {
    h19_fix("H27 {$label}", $build('password', $S19), null, $keep27);
    $ok27 = $build('description', 'hello');
    h19_control("H27 non-secret {$label}", $ok27, $lf27($ok27));
    assert_equal(hredact($ok27), hredact((string) hredact($ok27)), "H27 non-secret {$label}: redact is idempotent");
}
foreach ($variants27 as $label => $build) {
    $keep27 = str_contains($build('k', 'v'), 'f.yml-5-') ? 'f.yml-5-user: app' : 'user: app';
    h19_fix("H27 variant {$label}", $build('password', $S19), null, [$keep27]);
    $ok27 = $build('description', 'hello');
    h19_control("H27 non-secret variant {$label}", $ok27, $lf27($ok27));
}
// The only lone-CR control: S gone, sibling kept, idempotent, exact output unchanged.
h19_fix('H27 control Progress lead', "Progress\rpassword: |\n  {$S19}\nuser: app\n", null);
assert_equal("Progress\npassword: [redacted]\nuser: app\n", hredact("Progress\rpassword: |\n  {$S19}\nuser: app\n"), 'H27 control Progress lead: redact output is unchanged');
// No lone CR: pinned outputs, byte for byte, and idempotent.
$pinned27 = [
    'list item lead, LF' => ["- item\npassword: |\n  {$S19}\nuser: app\n", "- item\npassword: [redacted]\nuser: app\n"],
    'list item lead, CRLF' => ["- item\r\npassword: |\n  {$S19}\nuser: app\n", "- item\r\npassword: [redacted]\nuser: app\n"],
    'indented head, LF' => ["x\n  password: |\n    {$S19}\n  user: app\n", "x\n  password: [redacted]\n  user: app\n"],
    'list item key' => ["- password: |\n    {$S19}\n  user: app\n", "- password: [redacted]\n  user: app\n"],
    'grep head' => ["f.yml:3:password: |\nf.yml-4-  {$S19}\nf.yml-5-user: app\n", "f.yml:3:password: [redacted]\nf.yml-5-user: app\n"],
];
foreach ($pinned27 as $label => [$in27, $out27]) {
    assert_equal($out27, hredact($in27), "H27 no lone CR {$label}: redact output is unchanged");
    assert_equal($out27, clean($in27, HistoryText::TEXT_MAX_CHARS)['text'] ?? null, "H27 no lone CR {$label}: clean output is unchanged");
    assert_equal(['input' => $out27], rin(['input' => $in27]), "H27 no lone CR {$label}: redact_input output is unchanged");
    assert_equal($out27, hredact($out27), "H27 no lone CR {$label}: redact is idempotent");
    $ok27 = str_replace([$S19, 'password'], ['hello', 'description'], $in27);
    h19_control("H27 non-secret no lone CR {$label}", $ok27);
}
// Timing: each probe repeated after a useful prefix to 58000 and 116000 bytes; each run under 2 s, the 116000 run
// under 4 times the 58000 run plus 0.25 s, not wiped to the marker, no secret in the output.
$timedUnits27 = array_map(static fn (array $p): string => $p[0]('password', $S19), $probes27)
    + array_map(static fn (array $p): string => $p[0], $b1Probes27)
    + array_map(static fn (array $p): string => $p[0], $p1Probes27);
$timedBuilders27 = array_map(
    static fn (string $unit27): Closure => static fn (string $prefix27, int $size27): string => $prefix27 . str_repeat($unit27, intdiv($size27 - strlen($prefix27), strlen($unit27)) + 1),
    $timedUnits27,
);
// One long run of lone CRs between a gutter and a head, the CR count scaling with the size.
$timedBuilders27['P1 run of lone CRs after a 1\\t gutter'] = static fn (string $prefix27, int $size27): string => $prefix27 . "1\t" . str_repeat("\r", $size27) . "password: |\n2\t  {$S19}\n3\tuser: app\n";
foreach ($timedBuilders27 as $label => $builder27) {
    $previous27 = [];
    foreach ([58000, 116000] as $size27) {
        $prefix27 = "ordinary useful\n";
        $timed = $builder27($prefix27, $size27);
        assert_true(strlen($timed) >= $size27, "H27 timing {$label} {$size27}: input is at least {$size27} bytes");
        foreach ([
            'clean' => '$t = HistoryText::clean($x, HistoryText::TEXT_MAX_CHARS)["text"];',
            'redact_input' => '$t = HistoryText::redact_input(["input" => $x])["input"];',
        ] as $via => $call) {
            [$secs, $stdout] = h17_child($timed, $call);
            assert_true($secs !== null && $secs < 2.0, sprintf('H27 timing %s %d via %s: took %s s (limit 2.0 s)', $label, $size27, $via, $secs === null ? 'over 20 or failed' : sprintf('%.3f', $secs)));
            $result = json_decode($stdout, true);
            assert_true(is_array($result) && ($result['wiped'] ?? true) === false && str_contains((string) ($result['text'] ?? ''), 'ordinary useful'), "H27 timing {$label} {$size27} via {$via}: not wiped, useful text survives");
            assert_true(is_array($result) && ($result['leak'] ?? true) === false, "H27 timing {$label} {$size27} via {$via}: no secret in the output");
            if (isset($previous27[$via]) && $secs !== null) {
                assert_true($secs < 4 * $previous27[$via] + 0.25, sprintf('H27 timing %s via %s: bounded growth when the input doubles (%.3f s vs %.3f s)', $label, $via, $secs, $previous27[$via]));
            }
            $previous27[$via] = $secs;
        }
    }
}

echo "H28: a plain-comment block head in an escaped fragment before a raw line break\n";
// Intent: pins the accepted limit for `password: | # <plain comment>` inside an escaped fragment with no JSON string
// (a single-quoted `$ printf '...'`, or bare text), whose escaped breaks are one or two literal backslashes plus `n`,
// followed by a raw line break: the redaction runs from the head to that raw break, so the escaped siblings and the
// rest of the raw line are lost, while the secret is always removed and later raw lines stay. The Contract example
// has its exact output pinned; the other commented forms (`# generated`, a comment with a bare `#`, a comment holding
// a second secret) assert only the secret gone, a marker and idempotence, never the lost tail. A future fix must
// update these pins deliberately. Fully kept, with exact outputs: every comment-free form, the double-quoted printf
// forms with a comment, the form with no trailing raw newline, a raw comment holding a literal `\\n` and a raw YAML
// block with a trailing comment; non-secret texts stay byte for byte. All via redact(), clean() and redact_input().
/** redact(), clean(TEXT_MAX_CHARS) and redact_input() all give $expected; no $secrets; every $keep stays; idempotent. */
function h28_fix(string $label, string $in, string $expected, array $secrets, array $keep): void
{
    $viaInput = rin(['input' => $in]);
    $outs = [
        'redact' => hredact($in),
        'clean' => clean($in, HistoryText::TEXT_MAX_CHARS)['text'] ?? null,
        'redact_input' => is_array($viaInput) ? ($viaInput['input'] ?? null) : null,
    ];
    foreach ($outs as $via => $out) {
        assert_equal($expected, $out, "{$label}: {$via} gives the exact output");
        foreach ($secrets as $s) {
            assert_true(is_string($out) && !str_contains($out, $s), "{$label}: {$via} removes '{$s}'");
        }
        foreach ($keep as $k) {
            assert_true(is_string($out) && str_contains($out, $k), "{$label}: {$via} keeps '{$k}'");
        }
    }
    assert_equal($outs['redact'], hredact((string) $outs['redact']), "{$label}: redact is idempotent");
    assert_equal($viaInput, rin(['input' => (string) $outs['redact_input']]), "{$label}: redact_input is idempotent");
}

/** The secret is gone from redact(), clean(TEXT_MAX_CHARS) and redact_input(); a marker is left; both are idempotent. */
function h28_gone(string $label, string $in, string $secret): void
{
    assert_true(str_contains($in, $secret), "{$label}: precondition: the input holds '{$secret}'");
    $viaInput = rin(['input' => $in]);
    $outs = [
        'redact' => hredact($in),
        'clean' => clean($in, HistoryText::TEXT_MAX_CHARS)['text'] ?? null,
        'redact_input' => is_array($viaInput) ? ($viaInput['input'] ?? null) : null,
    ];
    foreach ($outs as $via => $out) {
        assert_true(is_string($out) && !str_contains($out, $secret), "{$label}: {$via} removes '{$secret}'");
        assert_true(is_string($out) && str_contains($out, '[redacted]'), "{$label}: {$via} leaves a marker");
    }
    assert_equal($outs['redact'], hredact((string) $outs['redact']), "{$label}: redact is idempotent");
    assert_equal($viaInput, rin(['input' => (string) $outs['redact_input']]), "{$label}: redact_input is idempotent");
}

$S28 = 'Zq7mW2xR8v';
$T28 = 'Tk9pQ4wL2m';
$two28 = '\\\\n';
$one28 = '\\n';
assert_equal(3, strlen($two28), 'H28 precondition: the two-level escaped break is two backslashes and n');
assert_equal(2, strlen($one28), 'H28 precondition: the one-level escaped break is one backslash and n');

// The Contract example, verbatim.
$in28 = "$ printf 'password: | # generated\\\\n  S3cretValue\\\\nuser: app\\\\n' > config.yml && cat config.yml\nnext line stays\n";
$free28 = "$ printf 'password: |\\\\n  S3cretValue\\\\nuser: app\\\\n' > config.yml && cat config.yml\nnext line stays\n";
$out28 = "$ printf 'password: [redacted]\\\\nuser: app\\\\n' > config.yml && cat config.yml\nnext line stays\n";
assert_true(substr_count($in28, $two28) === 3 && !str_contains($in28, '\\\\\\'), 'H28 precondition: the Contract input holds three two-backslash escaped breaks and no longer backslash run');
h28_fix('H28 Contract example, comment-free form (pinned)', $free28, $out28, ['S3cretValue'], ['user: app', "' > config.yml && cat config.yml\n", "\nnext line stays\n"]);
h28_fix('H28 accepted limit, Contract example, plain comment (pinned loss of the raw line tail)', $in28, "$ printf 'password: [redacted]\nnext line stays\n", ['S3cretValue'], []);
$noLf28 = "$ printf 'password: | # generated\\\\n  S3cretValue\\\\nuser: app\\\\n' > config.yml && cat config.yml";
h28_fix('H28 Contract example, plain comment, no trailing raw newline', $noLf28, "$ printf 'password: [redacted]\\\\nuser: app\\\\n' > config.yml && cat config.yml", ['S3cretValue'], ['user: app', 'cat config.yml']);

// label => [builder taking the comment text ('' for the comment-free form), pinned d738305 output of that form, keep].
$shapes28 = [
    'printf single-quoted, two backslashes' => [
        static fn (string $c): string => "$ printf 'password: |{$c}{$two28}  {$S28}{$two28}user: app{$two28}' > config.yml && cat config.yml\nnext line stays\n",
        "$ printf 'password: [redacted]\\\\nuser: app\\\\n' > config.yml && cat config.yml\nnext line stays\n",
        ['user: app', 'cat config.yml', 'next line stays'],
    ],
    'printf single-quoted, one backslash' => [
        static fn (string $c): string => "$ printf 'password: |{$c}{$one28}  {$S28}{$one28}user: app{$one28}' > config.yml && cat config.yml\nnext line stays\n",
        "$ printf 'password: [redacted]\\nuser: app\\n' > config.yml && cat config.yml\nnext line stays\n",
        ['user: app', 'cat config.yml', 'next line stays'],
    ],
    'printf double-quoted, two backslashes' => [
        static fn (string $c): string => "$ printf \"password: |{$c}{$two28}  {$S28}{$two28}user: app{$two28}\" > config.yml && cat config.yml\nnext line stays\n",
        "$ printf \"password: [redacted]\\\\nuser: app\\\\n\" > config.yml && cat config.yml\nnext line stays\n",
        ['user: app', 'cat config.yml', 'next line stays'],
    ],
    'printf double-quoted, one backslash' => [
        static fn (string $c): string => "$ printf \"password: |{$c}{$one28}  {$S28}{$one28}user: app{$one28}\" > config.yml && cat config.yml\nnext line stays\n",
        "$ printf \"password: [redacted]\\nuser: app\\n\" > config.yml && cat config.yml\nnext line stays\n",
        ['user: app', 'cat config.yml', 'next line stays'],
    ],
    'bare fragment, two backslashes' => [
        static fn (string $c): string => "password: |{$c}{$two28}  {$S28}{$two28}user: app{$two28} then more\nnext line stays\n",
        "password: [redacted]\\\\nuser: app\\\\n then more\nnext line stays\n",
        ['user: app', 'then more', 'next line stays'],
    ],
    'bare fragment, one backslash' => [
        static fn (string $c): string => "password: |{$c}{$one28}  {$S28}{$one28}user: app{$one28} then more\nnext line stays\n",
        "password: [redacted]\\nuser: app\\n then more\nnext line stays\n",
        ['user: app', 'then more', 'next line stays'],
    ],
    'several siblings' => [
        static fn (string $c): string => "$ printf 'password: |{$c}{$two28}  {$S28}{$two28}user: app{$two28}host: db{$two28}port: 5432{$two28}' > config.yml && cat config.yml\nnext line stays\n",
        "$ printf 'password: [redacted]\\\\nuser: app\\\\nhost: db\\\\nport: 5432\\\\n' > config.yml && cat config.yml\nnext line stays\n",
        ['user: app', 'host: db', 'port: 5432', 'next line stays'],
    ],
    'several body lines' => [
        static fn (string $c): string => "$ printf 'password: |{$c}{$two28}  {$S28}{$two28}  {$S28}{$two28}user: app{$two28}' > config.yml && cat config.yml\nnext line stays\n",
        "$ printf 'password: [redacted]\\\\nuser: app\\\\n' > config.yml && cat config.yml\nnext line stays\n",
        ['user: app', 'next line stays'],
    ],
    'more raw lines after' => [
        static fn (string $c): string => "$ printf 'password: |{$c}{$two28}  {$S28}{$two28}user: app{$two28}' > config.yml && cat config.yml\nnext line stays\nand another\n",
        "$ printf 'password: [redacted]\\\\nuser: app\\\\n' > config.yml && cat config.yml\nnext line stays\nand another\n",
        ['user: app', 'next line stays', 'and another'],
    ],
    'CRLF raw line end' => [
        static fn (string $c): string => "$ printf 'password: |{$c}{$two28}  {$S28}{$two28}user: app{$two28}' > config.yml && cat config.yml\r\nnext line stays\r\n",
        "$ printf 'password: [redacted]\\\\nuser: app\\\\n' > config.yml && cat config.yml\r\nnext line stays\r\n",
        ['user: app', 'cat config.yml', 'next line stays'],
    ],
    '>- indicator' => [
        static fn (string $c): string => "$ printf 'password: >-{$c}{$two28}  {$S28}{$two28}user: app{$two28}' > config.yml && cat config.yml\nnext line stays\n",
        "$ printf 'password: [redacted]\\\\nuser: app\\\\n' > config.yml && cat config.yml\nnext line stays\n",
        ['user: app', 'cat config.yml', 'next line stays'],
    ],
    'another token value after the fragment' => [
        static fn (string $c): string => "$ printf 'password: |{$c}{$two28}  {$S28}{$two28}user: app{$two28}' > config.yml && echo 'token: {$T28}'\nnext line stays\n",
        "$ printf 'password: [redacted]\\\\nuser: app\\\\n' > config.yml && echo 'token: [redacted]\nnext line stays\n",
        ['user: app', 'token: [redacted]', 'next line stays'],
    ],
    'another block head after the fragment' => [
        static fn (string $c): string => "$ printf 'password: |{$c}{$two28}  {$S28}{$two28}user: app{$two28}' > a.yml && printf 'password: |{$two28}  {$T28}{$two28}host: db{$two28}' > b.yml\nnext line stays\n",
        "$ printf 'password: [redacted]\\\\nuser: app\\\\n' > a.yml && printf 'password: [redacted]\\\\nhost: db\\\\n' > b.yml\nnext line stays\n",
        ['user: app', 'host: db', '> b.yml', 'next line stays'],
    ],
    'another commented block head after the fragment' => [
        static fn (string $c): string => "$ printf 'password: |{$c}{$two28}  {$S28}{$two28}user: app{$two28}' > a.yml && printf 'password: |{$c}{$two28}  {$T28}{$two28}host: db{$two28}' > b.yml\nnext line stays\n",
        "$ printf 'password: [redacted]\\\\nuser: app\\\\n' > a.yml && printf 'password: [redacted]\\\\nhost: db\\\\n' > b.yml\nnext line stays\n",
        ['user: app', 'host: db', '> b.yml', 'next line stays'],
    ],
    'a raw YAML block head on the next line' => [
        static fn (string $c): string => "$ printf 'password: |{$c}{$two28}  {$S28}{$two28}user: app{$two28}' > config.yml\npassword: |{$c}\n  {$T28}\nhost: db\n",
        "$ printf 'password: [redacted]\\\\nuser: app\\\\n' > config.yml\npassword: [redacted]\nhost: db\n",
        ['user: app', '> config.yml', 'host: db'],
    ],
];
$comments28 = [
    'plain comment' => ' # generated',
    'comment with a bare #' => ' # gen # by tool',
    'secret on the head line, in the comment' => " # {$T28} note",
];
foreach ($shapes28 as $sLabel => [$build28, $pinned28, $keep28]) {
    h28_fix("H28 {$sLabel} / comment-free form (pinned)", $build28(''), $pinned28, [$S28, $T28], $keep28);
    foreach ($comments28 as $cLabel => $com28) {
        $withComment28 = $build28($com28);
        assert_true(str_contains($withComment28, $com28) && str_contains($withComment28, $S28), "H28 {$sLabel} / {$cLabel}: precondition: the input holds the comment and the secret");
        if (str_contains($sLabel, 'double-quoted')) {
            h28_fix("H28 {$sLabel} / {$cLabel}", $withComment28, $pinned28, [$S28, $T28], $keep28);
            continue;
        }
        foreach (str_contains($withComment28, $T28) ? [$S28, $T28] : [$S28] as $secret28) {
            h28_gone("H28 accepted limit {$sLabel} / {$cLabel}", $withComment28, $secret28);
        }
    }
    $ok28 = str_replace([$S28, $T28, 'password', 'token'], ['hello', 'world', 'description', 'note'], $build28(' # generated'));
    h19_control("H28 non-secret {$sLabel}", $ok28);
}

// Must not change: a raw comment holding a literal backslash-n, and a raw YAML block with a trailing comment.
h28_fix('H28 raw comment holding a literal \\\\n', "# C:\\\\new\npassword: | # c:\\\\new\n  S3cret\nuser: app\n", "# C:\\\\new\npassword: [redacted]\nuser: app\n", ['S3cret'], ['# C:\\\\new', 'user: app']);
h28_fix('H28 raw YAML block with a trailing comment', "password: | # c\n  S\nuser: app\nnext\n", "password: [redacted]\nuser: app\nnext\n", [], ['user: app', 'next']);
h28_fix('H28 raw YAML block with a trailing comment, real secret', "password: | # c\n  {$S28}\nuser: app\nnext\n", "password: [redacted]\nuser: app\nnext\n", [$S28], ['user: app', 'next']);
foreach ([
    'shell comment' => "$ echo 'hello' # say hi\nnext line stays\n",
    'escaped comment in prose' => "run: make # build\\nnext: x\nlater\n",
    'non-secret printf block head' => "$ printf 'notes: | # generated\\\\n  hello\\\\nuser: app\\\\n' > notes.yml && cat notes.yml\nnext line stays\n",
    'markdown heading and list comment' => "# heading\n- item # note\n  more text\n",
    'URL fragment' => "see https://example.test/page#anchor\nok\n",
    'windows path comment' => "# C:\\\\new\nnotes: | # c:\\\\new\n  hello\nuser: app\n",
] as $pLabel => $prose28) {
    h19_control("H28 non-secret prose {$pLabel}", $prose28);
}

echo "H28: idempotence of the pass:|#pass:|#\"pass: family\n";
// Intent: nested `pass:|#` heads with a quote before the last `pass:` and a raw or escaped break before `r`, in six
// quoting variants, come back the same from a second redact() and redact_input(), hold a marker, and keep no
// `|#` comment text (the value of the first `pass:` is gone). Regression pins: idempotent at d738305.
foreach ([
    "pass:|#pass:|#\"pass:\nr",
    "\"pass:|#pass:|#\"pass:\nr",
    "\"pass:|#pass:|#\\\"pass:\\nr\"",
    "pass:|#pass:|#\\\"pass:\\nr",
    "pass:|#pass:|#\"pass:\\nr",
    "\"pass:|#pass:|#\"pass:\\nr",
] as $x28) {
    $label28 = 'H28 pass family ' . json_encode($x28);
    $once28 = hredact($x28);
    assert_true(is_string($once28), "{$label28}: redact returns a string");
    assert_equal($once28, hredact((string) $once28), "{$label28}: redact is idempotent");
    $rinOnce28 = rin(['input' => $x28]);
    assert_equal($rinOnce28, rin(['input' => is_array($rinOnce28) ? (string) ($rinOnce28['input'] ?? '') : '']), "{$label28}: redact_input is idempotent");
    assert_true(is_string($once28) && str_contains($once28, '[redacted]'), "{$label28}: a marker is present");
    assert_true(is_string($once28) && !str_contains($once28, '|#') && substr_count($once28, 'pass:') === 1, "{$label28}: no comment text of the first head survives");
}

echo "H28: seeded idempotence fuzz\n";
// Intent: 3000 deterministic short strings (length 1 to 24) over the characters and tokens of the head-comment
// shapes never make redact() or redact_input() throw or return a non-string, and a second pass changes nothing.
// A failure message lists the five shortest counterexamples.
mt_srand(3081);
$alphabet28 = ['p', 'a', 's', ':', '|', '#', '"', '\\', 'n', 'r', "\n", "\r", "\t", '-', ' ', 'pass:', 'password:', 'token:', '|', '#'];
$crash28 = [];
$notIdem28 = [];
for ($i28 = 0; $i28 < 3000; $i28++) {
    $len28 = mt_rand(1, 24);
    $f28 = '';
    for ($j28 = 0; $j28 < $len28; $j28++) {
        $f28 .= $alphabet28[mt_rand(0, count($alphabet28) - 1)];
    }
    $a28 = hredact($f28);
    $r28 = rin(['input' => $f28]);
    if (!is_string($a28) || !is_array($r28) || !is_string($r28['input'] ?? null)) {
        $crash28[$f28] = true;
        continue;
    }
    if ($a28 !== hredact($a28) || $r28 !== rin(['input' => $r28['input']])) {
        $notIdem28[$f28] = true;
    }
}
$shortest28 = static function (array $set): string {
    $keys = array_map('strval', array_keys($set));
    usort($keys, static fn (string $x, string $y): int => strlen($x) <=> strlen($y) ?: strcmp($x, $y));

    return implode(', ', array_map(static fn (string $k): string => (string) json_encode($k), array_slice($keys, 0, 5)));
};
assert_equal(0, count($crash28), 'H28 fuzz: no input makes redact() or redact_input() fail (' . $shortest28($crash28) . ')');
assert_equal(0, count($notIdem28), 'H28 fuzz: redact() and redact_input() are idempotent on every input (' . $shortest28($notIdem28) . ')');

echo "H28: advisory timing at 200 KB and 400 KB\n";
// Intent (a guard only): repeated `password: | # x` blocks and an unbroken `password:|#` run of 200 KB and 400 KB
// each finish in under 1 s via redact() and redact_input(), measured inside a child process around the call alone,
// and never return an empty string.
/** Times one call on the stdin payload inside a 20 s capped child; returns [seconds or null, output length]. */
function h28_child(string $payload, string $code): array
{
    $script = 'require ' . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . '; use HostAgent\\History\\HistoryText; '
        . '$x = stream_get_contents(STDIN); $s = hrtime(true); ' . $code . ' $e = (hrtime(true) - $s) / 1e9;'
        . ' echo json_encode(["secs" => $e, "len" => is_string($t) ? strlen($t) : -1]);';
    $proc = proc_open(['timeout', '-k', '1', '20', 'php', '-r', $script], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) {
        return [null, -1];
    }
    fwrite($pipes[0], $payload);
    fclose($pipes[0]);
    $result = json_decode((string) stream_get_contents($pipes[1]), true);
    stream_get_contents($pipes[2]);
    $exit = proc_close($proc);

    return $exit === 0 && is_array($result) ? [(float) $result['secs'], (int) $result['len']] : [null, -1];
}

foreach (['repeated commented blocks' => "password: | # x\n  S\nuser: app\n", 'unbroken password:|# run' => 'password:|#'] as $label28 => $unit28) {
    foreach ([200000, 400000] as $size28) {
        $timed28 = str_repeat($unit28, intdiv($size28, strlen($unit28)) + 1);
        foreach ([
            'redact' => '$t = HistoryText::redact($x);',
            'redact_input' => '$t = HistoryText::redact_input(["input" => $x])["input"];',
        ] as $via => $call) {
            [$secs28, $len28] = h28_child($timed28, $call);
            assert_true($secs28 !== null && $secs28 < 1.0, sprintf('H28 timing %s %d via %s: took %s s (limit 1.0 s)', $label28, $size28, $via, $secs28 === null ? 'over 20 or failed' : sprintf('%.3f', $secs28)));
            assert_true($len28 > 0, "H28 timing {$label28} {$size28} via {$via}: the output is not empty ({$len28} bytes)");
        }
    }
}

echo "H28b: a commented escaped head after leading spaces or a lone CR, and blank raw lines before the body\n";
// Intent: fail closed. B1: when spaces (2 or 4) or spaces and a lone CR come before the quote or the head
// (`  $ printf '`, `    printf '`, `  x = '`, `  - '`, `  \r$ printf '`, a bare `\r` head), a commented escaped
// block head must still lose its body secret. B2: blank raw lines (LF, CRLF, lone CR, two or three, a grep
// context line, a diff `+`/`-`/space lead, a space-only line) between an escaped-break head line and an indented
// secret line must not let the secret through. Only the secret's absence, a marker and idempotence are asserted
// (via redact(), clean() and redact_input()), not the text kept after the head. These shapes guard any fix of the
// H28 accepted limit that defers the head instead of redacting to the raw break. The comment-free forms of the B1 and
// B2 cases are tested in H29.

$b1Cases28 = [
    'B1 two spaces, $ printf, two backslashes' => "  \$ printf 'password: | # generated\\\\n  ZqK\\\\nuser: app\\\\n' > c.yml\nnext line\n",
    'B1 four spaces, printf, one backslash' => "    printf 'password: | # generated\\n    ZqK\\nuser: app\\n' > c.yml\nnext line\n",
    'B1 space and lone CR, secret:>#' => " \rsecret:>#\\n ZqK\\n\n",
    'B1 two spaces and lone CR, bare head' => "  \rpassword: | # generated\\n  ZqK\\nuser: app\\n\nnext line\n",
];
foreach (['x = \'' => "x = '", '- \'' => "- '", 'lone CR, $ printf \'' => "\r\$ printf '"] as $pLabel28 => $pre28) {
    foreach ([2, 4] as $lead28) {
        foreach ([2, 4] as $indent28) {
            foreach (['two backslashes' => $two28, 'one backslash' => $one28] as $bLabel28 => $br28) {
                $b1Cases28["B1 {$lead28} spaces, {$pLabel28}, body indent {$indent28}, {$bLabel28}"] = str_repeat(' ', $lead28) . $pre28
                    . "password: | # generated{$br28}" . str_repeat(' ', $indent28) . "ZqK{$br28}user: app{$br28}' > c.yml\nnext line\n";
            }
        }
    }
}
foreach ($b1Cases28 as $label28 => $in28) {
    h28_gone("H28b {$label28}", $in28, 'ZqK');
}
$b2Cases28 = [
    'B2 one blank LF line' => "password: | # a\\n  b\\n\n\n  S3cret\n",
    'B2 one blank line, two backslashes' => "password: | # a\\\\n  b\\\\n\n\n  S3cret\n",
    'B2 CRLF blank line' => "password: | # a\\n  b\\n\r\n\r\n  S3cret\r\n",
    'B2 lone CR blank line' => "password: | # a\\n  b\\n\r\r  S3cret\r",
    'B2 grep context blank line' => "f.yml:1:password: | # a\\n  b\\n\nf.yml-2-\nf.yml-3-  S3cret\n",
    'B2 grep context blank line, CRLF' => "f.yml:1:password: | # a\\n  b\\n\r\nf.yml-2-\r\nf.yml-3-  S3cret\r\n",
    'B2 two blank lines' => "password: | # a\\n  b\\n\n\n\n  S3cret\n",
    'B2 three blank lines' => "password: | # a\\n  b\\n\n\n\n\n  S3cret\n",
    'B2 diff + blank line' => "+password: | # a\\n  b\\n\n+\n+  S3cret\n",
    'B2 diff + blank line, CRLF' => "+password: | # a\\n  b\\n\r\n+\r\n+  S3cret\r\n",
    'B2 diff - blank line' => "-password: | # a\\n  b\\n\n-\n-  S3cret\n",
    'B2 diff context-space blank line' => " password: | # a\\n  b\\n\n \n   S3cret\n",
    'B2 space-only blank line' => "password: | # a\\n  b\\n\n  \n  S3cret\n",
];
foreach ($b2Cases28 as $label28 => $in28) {
    h28_gone("H28b {$label28}", $in28, 'S3cret');
}

echo "H29: comment-free escaped block bodies after an indented lead or a lone CR, and blank raw lines before a raw body\n";
// Intent: fail closed for the comment-free forms of the H28b shapes. H29a (group 1): spaces before the quote or the
// head (`  $ printf '`, `    printf '`, `  x = '`, `  - '`, `  - `), or spaces and a lone CR before it, must not
// make an escaped body line count as text outside the block: the secret `ZqK` is gone. H29b (group 2): blank raw
// lines (LF, CRLF, lone CR, a grep context line and the other H28b B2 blank shapes) between an escaped-break head line
// and an indented raw line must not let the secret `S3cret` through; H29b3 does the same with the head indented by
// spaces. Both via redact(), clean() and redact_input(), a marker left, idempotent (h28_gone). Members of the H29a
// matrix already redacted at 342d943 keep their exact output (body gone, escaped sibling and raw tail kept). H29c: a
// corpus of ordinary text and near-miss controls keeps its exact 342d943 output. H29d: 200 KB of these shapes finishes
// in under 1 s and 400 KB in under 2 s, with no secret and, via redact(), a marker. Only the secret's absence is
// required of the leaking shapes, not which text after the head is kept. H29a3 (`- ` with no quote) is required even
// though its raw-LF form stays the accepted limit B2.
$S29 = 'ZqK';
$T29 = 'S3cret';

// H29a1: the reported repros, verbatim.
$a1Cases29 = [
    'H29a1 two spaces, $ printf, two backslashes' => "  \$ printf 'password: |\\\\n  ZqK\\\\nuser: app\\\\n' > c.yml\nnext line\n",
    'H29a1 four spaces, printf, two backslashes' => "    printf 'password: |\\\\n  ZqK\\\\nuser: app\\\\n' > c.yml\nnext line\n",
    'H29a1 two spaces, x = quote, two backslashes' => "  x = 'password: |\\\\n  ZqK\\\\nuser: app\\\\n' > c.yml\nnext line\n",
    'H29a1 two spaces, list item, two backslashes' => "  - password: |\\\\n  ZqK\\\\nuser: app\\\\n\nnext line\n",
    'H29a1 space and lone CR, secret:>' => " \rsecret:>\\n ZqK\n",
    'H29a1 two spaces and lone CR, bare head' => "  \rpassword: |\\n  ZqK\\nuser: app\\n\nnext line\n",
];
assert_equal(3, substr_count($a1Cases29['H29a1 two spaces, $ printf, two backslashes'], $two28), 'H29a1 precondition: the printf repro holds three two-backslash escaped breaks');
assert_true(!str_contains($a1Cases29['H29a1 two spaces, $ printf, two backslashes'], '\\\\\\'), 'H29a1 precondition: the printf repro holds no longer backslash run');
foreach ($a1Cases29 as $label29 => $in29) {
    h28_gone($label29, $in29, $S29);
}

// H29a2: lead width 1, 2 or 4 spaces x quote or CR prefix x body indent 1, 2 or 4 x one or two backslashes.
// H29a3: the same lead widths with a list-item head and no quote (`  - password: |\n  ZqK...`).
$prefixes29 = [
    '$ printf \'' => "\$ printf '",
    'printf \'' => "printf '",
    'x = \'' => "x = '",
    '- \'' => "- '",
    'lone CR, $ printf \'' => "\r\$ printf '",
    'lone CR, bare head' => "\r",
    'list item, no quote' => '- ',
];
$breaks29 = ['two backslashes' => $two28, 'one backslash' => $one28];
$build29 = static function (int $lead, string $pre, int $indent, string $br) use ($S29): string {
    $tail = str_contains($pre, "'") ? "' > c.yml\nnext line\n" : "\nnext line\n";

    return str_repeat(' ', $lead) . $pre . "password: |{$br}" . str_repeat(' ', $indent) . "{$S29}{$br}user: app{$br}" . $tail;
};
// Already redacted at 342d943 (prefix label => [lead, indent] pairs): exact output, body gone, everything else kept.
$kept29 = [
    '$ printf \'' => [[1, 2], [1, 4], [2, 4]],
    'printf \'' => [[1, 2], [1, 4], [2, 4]],
    'x = \'' => [[1, 2], [1, 4], [2, 4]],
    '- \'' => [[1, 4]],
    'lone CR, $ printf \'' => [[1, 2], [1, 4], [2, 4]],
    'lone CR, bare head' => [[1, 2], [1, 4], [2, 4]],
    'list item, no quote' => [[1, 4]],
];
foreach ($prefixes29 as $pLabel29 => $pre29) {
    $group29 = $pLabel29 === 'list item, no quote' ? 'H29a3' : 'H29a2';
    foreach ([1, 2, 4] as $lead29) {
        foreach ([1, 2, 4] as $indent29) {
            foreach ($breaks29 as $bLabel29 => $br29) {
                $in29 = $build29($lead29, $pre29, $indent29, $br29);
                $label29 = "{$group29} {$lead29} spaces, {$pLabel29}, body indent {$indent29}, {$bLabel29}";
                h28_gone($label29, $in29, $S29);
                if (in_array([$lead29, $indent29], $kept29[$pLabel29], true)) {
                    $expected29 = str_replace(['|' . $br29 . str_repeat(' ', $indent29) . $S29 . $br29, "\r"], ['[redacted]' . $br29, "\n"], $in29);
                    h28_fix("{$label29} (already redacted, pinned)", $in29, $expected29, [$S29], ['user: app', 'next line']);
                }
            }
        }
    }
}

// H29a4: more lone-CR leads: several CRs, other indicators and keys, a tab before the CR.
$a4Cases29 = [
    'H29a4 space and lone CR, secret:>, two backslashes' => " \rsecret:>\\\\n ZqK\\\\n\n",
    'H29a4 space and lone CR, secret:>-' => " \rsecret:>-\\n ZqK\\n\n",
    'H29a4 two spaces and lone CR, |-' => "  \rpassword: |-\\n  ZqK\\nuser: app\\n\nnext line\n",
    'H29a4 two spaces and lone CR, token key' => "  \rtoken: |\\n  ZqK\\nuser: app\\n\nnext line\n",
    'H29a4 two spaces and lone CR, api_key key' => "  \rapi_key: >\\n  ZqK\\nuser: app\\n\nnext line\n",
    'H29a4 two spaces and lone CR, two body lines' => "  \rpassword: |\\n  ZqK\\n  ZqK\\nuser: app\\n\nnext line\n",
    'H29a4 two spaces and lone CR, no sibling' => "  \rpassword: |\\n  ZqK\\n\nnext line\n",
    'H29a4 several space-and-CR runs' => "  \r  \r  \rpassword: |\\n  ZqK\\nuser: app\\n\nnext line\n",
    'H29a4 four spaces, lone CR, then two spaces before the head' => "    \r  password: |\\n    ZqK\\n  user: app\\n\nnext line\n",
    'H29a4 two spaces, lone CR, CRLF raw end' => "  \rpassword: |\\n  ZqK\\nuser: app\\n\r\nnext line\r\n",
    'H29a4 two spaces, lone CR, no raw end' => "  \rpassword: |\\n  ZqK\\nuser: app\\n",
];
foreach ($a4Cases29 as $label29 => $in29) {
    h28_gone($label29, $in29, $S29);
}

// H29b: blank raw lines before an indented raw body line.
$b1Cases29 = [
    'H29b1 one blank LF line' => "password: |\\n  b\\n\n\n  S3cret\n",
    'H29b1 CRLF blank line' => "password: |\\n  b\\n\r\n\r\n  S3cret\r\n",
    'H29b1 lone CR blank line' => "password: |\\n  b\\n\r\r  S3cret\r",
    'H29b1 grep context blank line' => "f.yml:1:password: |\\n  b\\n\nf.yml-2-\nf.yml-3-  S3cret\n",
];
$b2Cases29 = [
    'H29b2 one blank line, two backslashes' => "password: |\\\\n  b\\\\n\n\n  S3cret\n",
    'H29b2 two blank lines' => "password: |\\n  b\\n\n\n\n  S3cret\n",
    'H29b2 three blank lines' => "password: |\\n  b\\n\n\n\n\n  S3cret\n",
    'H29b2 two CRLF blank lines' => "password: |\\n  b\\n\r\n\r\n\r\n  S3cret\r\n",
    'H29b2 two lone CR blank lines' => "password: |\\n  b\\n\r\r\r  S3cret\r",
    'H29b2 grep context blank line, CRLF' => "f.yml:1:password: |\\n  b\\n\r\nf.yml-2-\r\nf.yml-3-  S3cret\r\n",
    'H29b2 diff + blank line' => "+password: |\\n  b\\n\n+\n+  S3cret\n",
    'H29b2 diff + blank line, CRLF' => "+password: |\\n  b\\n\r\n+\r\n+  S3cret\r\n",
    'H29b2 diff - blank line' => "-password: |\\n  b\\n\n-\n-  S3cret\n",
    'H29b2 diff context-space blank line' => " password: |\\n  b\\n\n \n   S3cret\n",
    'H29b2 space-only blank line' => "password: |\\n  b\\n\n  \n  S3cret\n",
    'H29b2 cat -n gutter blank line' => "1\tpassword: |\\n  b\\n\n2\t\n3\t  S3cret\n",
    'H29b2 body indent 4' => "password: |\\n    b\\n\n\n    S3cret\n",
    'H29b2 > indicator' => "password: >\\n  b\\n\n\n  S3cret\n",
    'H29b2 >- indicator' => "password: >-\\n  b\\n\n\n  S3cret\n",
    'H29b2 token key' => "token: |\\n  b\\n\n\n  S3cret\n",
    'H29b2 empty escaped body' => "password: |\\n\n\n  S3cret\n",
];
// H29b3: the head indented with spaces, escaped body at the same indent, then blank raw lines and the raw body.
$b3Cases29 = [
    'H29b3 indented head, LF blank line' => "  password: |\\n  b\\n\n\n  S3cret\n",
    'H29b3 indented head, CRLF blank line' => "  password: |\\n  b\\n\r\n\r\n  S3cret\r\n",
    'H29b3 indented head, lone CR blank line' => "  password: |\\n  b\\n\r\r  S3cret\r",
];
foreach ($b1Cases29 + $b2Cases29 + $b3Cases29 as $label29 => $in29) {
    h28_gone($label29, $in29, $T29);
}

// H29c: ordinary text and near-miss controls keep their exact 342d943 output (null: the input itself).
$corpus29 = [
    'prose' => ["The deploy finished in 3 minutes.\nNo errors were reported.\n", null],
    'prose, indented paragraphs and blank lines' => ["  Indented note\n\n\n  continues here\n", null],
    'PHP code' => ["<?php\nfunction f(\$a) {\n    return \$a . \"\\n\";\n}\n", null],
    'shell printf without a key' => ["  \$ printf 'hello\\\\nworld\\\\n' > out.txt\n  \$ cat out.txt\nhello\nworld\n", null],
    'indented printf, non-secret block head' => ["  \$ printf 'notes: |\\\\n  hello\\\\nuser: app\\\\n' > c.yml\nnext line\n", null],
    'indented x = quote, non-secret block head' => ["  x = 'description: |\\n  hello\\nuser: app\\n'\nnext line\n", null],
    'indented list item, non-secret block head' => ["  - description: |\\n  hello\\nuser: app\\n\nnext line\n", null],
    'indented list item quote, non-secret block head' => ["  - 'notes: |\\n  hi\\nuser: app\\n'\n", null],
    'spaces and lone CR, non-secret block head' => ["  \rdescription: |\\n  hello\\nuser: app\\n\nnext line\n", "  \ndescription: |\\n  hello\\nuser: app\\n\nnext line\n"],
    'raw YAML non-secret block with blank lines' => ["notes: |\n  a\n\n\n  b\nuser: app\n", null],
    'escaped non-secret block, blank raw line, indented raw line' => ["notes: |\\n  b\\n\n\n  hello\n", null],
    'escaped non-secret block, CRLF blank line' => ["notes: |\\n  b\\n\r\n\r\n  hello\r\n", null],
    'escaped non-secret block, lone CR blank line' => ["notes: |\\n  b\\n\r\r  hello\r", "notes: |\\n  b\\n\n\n  hello\n"],
    'grep output' => ["src/a.php:12:    \$x = 1;\nsrc/a.php-13-\nsrc/a.php-14-    return \$x;\n", null],
    'grep, escaped non-secret block, context blank line' => ["f.yml:1:notes: |\\n  b\\n\nf.yml-2-\nf.yml-3-  hello\n", null],
    'unified diff' => ["diff --git a/x b/x\n--- a/x\n+++ b/x\n@@ -1,3 +1,3 @@\n-old line\n+new line\n context\n", null],
    'diff of a non-secret YAML block' => ["+notes: |\n+  a\n+\n+  b\n", null],
    'cat -n gutter' => ["     1\t<?php\n     2\t\n     3\techo 'hi';\n", null],
    'CRLF text' => ["line one\r\nline two\r\n\r\n  indented\r\n", null],
    'progress bar with lone CRs' => ["  10%\r  50%\r 100%\rdone\n", "  10%\n  50%\n 100%\ndone\n"],
    'JSON with an escaped printf' => ["{\"cmd\":\"printf 'a\\\\nb'\",\"ok\":true}", null],
    'markdown' => ["# Title\n\n- item one\n  - nested\n\n```\ncode\n```\n", null],
    'shell pipes' => ["    a | b\n    c || d\n", null],
    'compose-style YAML with blank lines' => ["  - name: web\n    image: nginx\n\n\n    ports:\n      - 80\n", null],
    'raw YAML secret block, blank lines, deeper line' => ["password: |\n  b\n\n\n  S3cret\n", "password: [redacted]"],
    'raw YAML secret block, sibling' => ["password: |\n  S3cret\nuser: app\n", "password: [redacted]\nuser: app\n"],
    'raw YAML secret block, CRLF' => ["password: |\r\n  S3cret\r\nuser: app\r\n", "password: [redacted]\nuser: app\r\n"],
    'escaped secret printf, no lead, two backslashes' => ["\$ printf 'password: |\\\\n  ZqK\\\\nuser: app\\\\n' > c.yml\nnext line\n", "\$ printf 'password: [redacted]\\\\nuser: app\\\\n' > c.yml\nnext line\n"],
    'escaped secret printf, no lead, one backslash' => ["\$ printf 'password: |\\n  ZqK\\nuser: app\\n' > c.yml\nnext line\n", "\$ printf 'password: [redacted]\\nuser: app\\n' > c.yml\nnext line\n"],
    'escaped secret printf, tab lead' => ["\t\$ printf 'password: |\\\\n  ZqK\\\\nuser: app\\\\n' > c.yml\nnext line\n", "\t\$ printf 'password: [redacted]\\\\nuser: app\\\\n' > c.yml\nnext line\n"],
    'escaped secret block, sibling, blank raw lines, indented raw line' => ["password: |\\n  b\\nuser: app\\n\n\n  more text\n", "password: [redacted]\\nuser: app\\n\n\n  more text\n"],
    'escaped secret block, blank raw lines, unindented raw line' => ["password: |\\n  b\\n\n\nuser: app\n", "password: [redacted]\\n\n\nuser: app\n"],
    'one-line escaped password value' => ["\"password: hunter2\\nuser: app\"", "\"password: [redacted] app\""],
];
foreach ($corpus29 as $cLabel29 => [$in29, $out29]) {
    if ($out29 === null) {
        h19_control("H29c {$cLabel29}", $in29);
        continue;
    }
    h28_fix("H29c {$cLabel29}", $in29, $out29, [], []);
}

echo "H29d: timing at 200 KB and 400 KB\n";
/** Times one call on the stdin payload inside a 20 s capped child; returns [seconds or null, length, has marker, holds ZqK or S3cret]. */
function h29_child(string $payload, string $code): array
{
    $script = 'require ' . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . '; use HostAgent\\History\\HistoryText; '
        . '$x = stream_get_contents(STDIN); $s = hrtime(true); ' . $code . ' $e = (hrtime(true) - $s) / 1e9;'
        . ' echo json_encode(["secs" => $e, "len" => is_string($t) ? strlen($t) : -1, "marker" => is_string($t) && str_contains($t, "[redacted]"),'
        . ' "leak" => !is_string($t) || str_contains($t, "ZqK") || str_contains($t, "S3cret")]);';
    $proc = proc_open(['timeout', '-k', '1', '20', 'php', '-r', $script], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) {
        return [null, -1, false, true];
    }
    fwrite($pipes[0], $payload);
    fclose($pipes[0]);
    $result = json_decode((string) stream_get_contents($pipes[1]), true);
    stream_get_contents($pipes[2]);
    $exit = proc_close($proc);

    return $exit === 0 && is_array($result) ? [(float) $result['secs'], (int) $result['len'], (bool) $result['marker'], (bool) $result['leak']] : [null, -1, false, true];
}

$repeat29 = static fn (string $unit): Closure => static fn (int $size): string => str_repeat($unit, intdiv($size, strlen($unit)) + 1);
$timed29 = [
    'repeated indented printf units' => $repeat29($a1Cases29['H29a1 two spaces, $ printf, two backslashes']),
    'repeated list-item units' => $repeat29($a1Cases29['H29a1 two spaces, list item, two backslashes']),
    'repeated space-and-CR units' => $repeat29($a1Cases29['H29a1 two spaces and lone CR, bare head']),
    'repeated blank-line units' => $repeat29($b1Cases29['H29b1 one blank LF line']),
    'repeated grep blank-line units' => $repeat29($b1Cases29['H29b1 grep context blank line']),
    'one space run before the quote' => static fn (int $size): string => str_repeat(' ', $size) . "\$ printf 'password: |\\\\n  ZqK\\\\nuser: app\\\\n' > c.yml\nnext line\n",
    'one run of space-and-CR leads' => static fn (int $size): string => str_repeat("  \r", intdiv($size, 3) + 1) . "password: |\\n  ZqK\\nuser: app\\n\nnext line\n",
    'one run of lone CRs after spaces' => static fn (int $size): string => '  ' . str_repeat("\r", $size) . "password: |\\n  ZqK\\nuser: app\\n\nnext line\n",
    'one LF blank-line run before the body' => static fn (int $size): string => "password: |\\n  b\\n" . str_repeat("\n", $size) . "  S3cret\n",
    'one CRLF blank-line run before the body' => static fn (int $size): string => "password: |\\n  b\\n" . str_repeat("\r\n", intdiv($size, 2) + 1) . "  S3cret\r\n",
    'one lone-CR blank-line run before the body' => static fn (int $size): string => "password: |\\n  b\\n" . str_repeat("\r", $size) . "  S3cret\r",
    'one grep blank-line run before the body' => static fn (int $size): string => "f.yml:1:password: |\\n  b\\n\n" . str_repeat("f.yml-2-\n", intdiv($size, 9) + 1) . "f.yml-3-  S3cret\n",
];
foreach ($timed29 as $label29 => $builder29) {
    foreach ([200000, 400000] as $size29) {
        $payload29 = $builder29($size29);
        assert_true(strlen($payload29) >= $size29, "H29d {$label29} {$size29}: the input is at least {$size29} bytes");
        foreach ([
            'redact' => '$t = HistoryText::redact($x);',
            'redact_input' => '$t = HistoryText::redact_input(["input" => $x])["input"];',
        ] as $via => $call) {
            [$secs29, $len29, $marker29, $leak29] = h29_child($payload29, $call);
            $limit29 = $size29 === 200000 ? 1.0 : 2.0;
            assert_true($secs29 !== null && $secs29 < $limit29, sprintf('H29d %s %d via %s: took %s s (limit %.1f s)', $label29, $size29, $via, $secs29 === null ? 'over 20 or failed' : sprintf('%.3f', $secs29), $limit29));
            assert_true($len29 > 0, "H29d {$label29} {$size29} via {$via}: the output is not empty ({$len29} bytes)");
            if ($via === 'redact') {
                // redact_input trims a long string, which can cut the head off, so only redact() must keep a marker.
                assert_true($marker29, "H29d {$label29} {$size29} via redact: the output holds a marker");
            }
            assert_true(!$leak29, "H29d {$label29} {$size29} via {$via}: no secret in the output");
        }
    }
}

echo "H30: a second head after a lone CR, a gutter or diff column on a second head's body, whitespace before the raw break\n";
// Intent: fail closed for a second head after an escaped block. H30a: a second escaped head ended by a lone CR, then a blank or
// space-only line ending in LF or CRLF, then a raw body; all redacted at 342d943, the pure CRLF ending must stay
// redacted. H30b: a second head whose body carries a `+`/`-` column that the first block lacks (one or two
// backslashes, escaped CRLF); the raw-tab `cat -n` gutter forms leak at 342d943 too and are listed in the header. H30c: spaces or tabs after the final escaped break, before the raw break
// (one or two backslashes, LF, CRLF or lone CR, with or without a blank raw line, an indented head, another key).
// Each: every secret is gone, the sentinel (first) head stays redacted, a marker is left, via redact(), clean() and
// redact_input(), both idempotent. Which other text survives is not required, except H30d: a sibling or later raw
// line that 342d943 kept after these shapes stays. H30e: near-misses of these shapes (non-secret keys, siblings at a
// shallower indent, a `- item` after a sibling, gutter or diff text with no secret head, whitespace after an escaped
// break in a non-secret block) and ordinary lone-CR text keep their exact 342d943 output. H30f: timing guard.
/** No $secrets and $first in redact(), clean(TEXT_MAX_CHARS) and redact_input(); every $keep stays; a marker; idempotent. */
function h30_gone(string $label, string $in, array $secrets, string $first, array $keep = []): void
{
    foreach ($secrets as $s) {
        assert_true(str_contains($in, $s), "{$label}: precondition: the input holds '{$s}'");
    }
    $viaInput = rin(['input' => $in]);
    $outs = [
        'redact' => hredact($in),
        'clean' => clean($in, HistoryText::TEXT_MAX_CHARS)['text'] ?? null,
        'redact_input' => is_array($viaInput) ? ($viaInput['input'] ?? null) : null,
    ];
    foreach ($outs as $via => $out) {
        foreach ($secrets as $s) {
            assert_true(is_string($out) && !str_contains($out, $s), "{$label}: {$via} removes '{$s}'");
        }
        assert_true(is_string($out) && str_contains($out, $first), "{$label}: {$via} keeps the first head redacted (" . json_encode($first) . ')');
        foreach ($keep as $k) {
            assert_true(is_string($out) && str_contains($out, $k), "{$label}: {$via} keeps '{$k}'");
        }
    }
    assert_equal($outs['redact'], hredact((string) $outs['redact']), "{$label}: redact is idempotent");
    assert_equal($viaInput, rin(['input' => (string) $outs['redact_input']]), "{$label}: redact_input is idempotent");
}

// H30a: label => [input, sentinel head as redacted, secret].
$a30 = [
    'H30a 1 lone CR, CRLF blank line, CRLF body' => ["  password: |\\n    a\\n  token: |\r\r\n    ZqK\r\n", '  password: [redacted]', 'ZqK'],
    'H30a 2 lone CR, space-only LF line' => ["  password: |\\n    a\\n  token: |\r \n    ZqK\n", '  password: [redacted]', 'ZqK'],
    'H30a 3 two lone CRs, CRLF' => ["  password: |\\n    a\\n  token: |\r\r\r\n    ZqK\r\n", '  password: [redacted]', 'ZqK'],
    'H30a 4 two backslashes, lone CR, CRLF' => ["  password: |\\\\n    a\\\\n  token: |\r\r\n    ZqK\r\n", '  password: [redacted]', 'ZqK'],
    'H30a 5 fuzz minimum' => [" apikey:|\\n secret:|\r\r\n  ZQ2Q", ' apikey:[redacted]', 'ZQ2Q'],
    'H30a pure CRLF ending (regression)' => ["  password: |\\n    a\\n  token: |\r\n    ZqK\r\n", '  password: [redacted]', 'ZqK'],
];
foreach ($a30 as $label30 => [$in30, $first30, $secret30]) {
    h30_gone($label30, $in30, [$secret30], $first30);
}

// H30b: label => [input, sentinel head as redacted, secret].
$b30 = [
    'H30b 2 - column on the second body' => ["- password: |\\n    a\\n  password: |\\n-  ZqK\\n", '- password: [redacted]', 'ZqK'],
    'H30b 4 two backslashes, folded, + column' => ["- secret: >\\\\n  b\\\\n  password: >\\\\n+    ZQ1Q'\n", '- secret: [redacted]', 'ZQ1Q'],
    'H30b 5 escaped CRLF, |+, - column' => ["- + secret: |+\\r\\n +user: app\\r\\n +secret: |+\\r\\n-  ZQ1Q\\r\\n'", '- + secret: [redacted]', 'ZQ1Q'],
];
foreach ($b30 as $label30 => [$in30, $first30, $secret30]) {
    h30_gone($label30, $in30, [$secret30], $first30);
}

// H30c: whitespace between the final escaped break and the raw break.
$c30 = [
    'H30c space, blank line' => "password: |\\n  b\\n \n\n  S3cret\n",
    'H30c tab, blank line' => "password: |\\n  b\\n\t\n\n  S3cret\n",
    'H30c spaces and tabs, blank line' => "password: |\\n  b\\n \t  \t\n\n  S3cret\n",
    'H30c two backslashes, space and tab' => "password: |\\\\n  b\\\\n \t\n\n  S3cret\n",
    'H30c two backslashes, space' => "password: |\\\\n  b\\\\n \n\n  S3cret\n",
    'H30c space, CRLF' => "password: |\\n  b\\n \r\n\r\n  S3cret\r\n",
    'H30c space, lone CR (regression)' => "password: |\\n  b\\n \r\r  S3cret\r",
    'H30c space, no blank line' => "password: |\\n  b\\n \n  S3cret\n",
    'H30c tab, no blank line' => "password: |\\n  b\\n\t\n  S3cret\n",
    'H30c space, two blank lines' => "password: |\\n  b\\n \n\n\n  S3cret\n",
    'H30c space, then a space-only line' => "password: |\\n  b\\n \n  \n  S3cret\n",
    'H30c indented head, space' => "  password: |\\n  b\\n \n\n  S3cret\n",
    'H30c token key, tab' => "token: |\\n  b\\n\t\n\n  S3cret\n",
];
foreach ($c30 as $label30 => $in30) {
    $first30 = str_starts_with(ltrim($in30), 'token') ? 'token: [redacted]' : 'password: [redacted]';
    h30_gone($label30, $in30, ['S3cret'], $first30);
}

// H30d: label => [input, sentinel head as redacted, secrets, kept text (kept at 342d943)].
$d30 = [
    'H30d empty second head, lone CR, column-0 sibling' => ["  password: |\\n    a\\n  token: |\r\r\nuser: app\n", '  password: [redacted]', [], ['user: app']],
    'H30d empty second head, lone CR, CRLF blank, sibling' => ["  password: |\\n    a\\n  token: |\r\r\n\r\nuser: app\r\n", '  password: [redacted]', [], ["user: app\r\n"]],
    'H30d CRLF second head, body, sibling' => ["  password: |\\n    a\\n  token: |\r\n    ZqK\r\nuser: app\r\n", '  password: [redacted]', ['ZqK'], ["user: app\r\n"]],
    'H30d lone CR second head, body, sibling' => ["  password: |\\n    a\\n  token: |\r\r\n    ZqK\r\nuser: app\r\n", '  password: [redacted]', ['ZqK'], ["user: app\r\n"]],
    'H30d lone CR second head, body, later line' => ["  password: |\\n    a\\n  token: |\r\r\n    ZqK\r\n\r\nnext line\r\n", '  password: [redacted]', ['ZqK'], ["next line\r\n"]],
    'H30d - column body, escaped sibling' => ["- password: |\\n    a\\n  password: |\\n-  ZqK\\nuser: app\\n", '- password: [redacted]', ['ZqK'], ['user: app']],
    'H30d + column body, two backslashes, later raw line' => ["- secret: >\\\\n  b\\\\n  password: >\\\\n+    ZQ1Q'\nnext line\n", '- secret: [redacted]', ['ZQ1Q'], ["\nnext line\n"]],
];
foreach ($d30 as $label30 => [$in30, $first30, $secrets30, $keep30]) {
    h30_gone($label30, $in30, $secrets30, $first30, $keep30);
}

// H30e: label => [input, exact 342d943 output (null: the input itself)].
$e30 = [
    'two heads, lone CR, non-secret keys' => ["  notes: |\\n    a\\n  title: |\r\r\n    hello\r\n", "  notes: |\\n    a\\n  title: |\n\r\n    hello\r\n"],
    'two heads, lone CR, non-secret keys, two backslashes' => ["  notes: |\\\\n    a\\\\n  title: |\r\r\n    hello\r\n", "  notes: |\\\\n    a\\\\n  title: |\n\r\n    hello\r\n"],
    'two heads, lone CR and space, non-secret keys' => ["  notes: |\\n    a\\n  title: |\r \n    hello\n", "  notes: |\\n    a\\n  title: |\n \n    hello\n"],
    'two bare heads, lone CR, non-secret keys' => [" notes:|\\n title:|\r\r\n  hello", " notes:|\\n title:|\n\r\n  hello"],
    'secret head, sibling, then lone CR before CRLF' => ["  password: |\\n    a\\nuser: app\\n\r\r\nnext\n", "  password: [redacted]\\nuser: app\\n\n\r\nnext\n"],
    'secret head, sibling, lone CR, indented raw line' => ["password: |\\n  a\\nuser: app\\n\r\r\n  indented later\n", "password: [redacted]\\nuser: app\\n\n\r\n  indented later\n"],
    'secret head, lone CR before a column-0 sibling' => ["  password: |\\n    a\\n\ruser: app\n", "  password: [redacted]\\n\nuser: app\n"],
    'secret head, sibling, inline token value, lone CR' => ["  password: |\\n    a\\nuser: app\\n  token: x\r\r\n    more\r\n", "  password: [redacted]\\nuser: app\\n  token: [redacted]\n\r\n    more\r\n"],
    'list secret head, column-0 sibling, - item' => ["- password: |\\n    a\\nuser: app\\n-  item\\n", "- password: [redacted]\\nuser: app\\n-  item\\n"],
    'list secret head, sibling, second head, - item' => ["- password: |\\n    a\\nuser: app\\n  password: |\\n-  item\\n", "- password: [redacted]\\nuser: app\\n  password: [redacted]"],
    'list head, non-secret second head, - body' => ["- notes: |\\n    a\\n  description: |\\n-  hello\\n", null],
    'gutter, list head, non-secret second head, - body' => ["1\t- notes: |\\n12\t  title: |\\n13\t-  hello\\nuser: x\\n\n", null],
    'gutter on a non-secret head line' => ["  notes: |\\n b\\n  12\ttitle: |\\n13\t  hello\\nuser: x\\n\n", null],
    'indented gutter, non-secret head' => ["  12\tnotes: |\\n13\t  hello\\nuser: x\\n\n", null],
    'folded heads, two backslashes, + body, non-secret' => ["- notes: >\\\\n  b\\\\n  title: >\\\\n+    hello'\n", null],
    'diff |+ heads, escaped CRLF, non-secret' => ["- + notes: |+\\r\\n +user: app\\r\\n +title: |+\\r\\n-  hello\\r\\n'", null],
    'non-secret escaped block, space before the raw break' => ["notes: |\\n  b\\n \n\n  hello\n", null],
    'non-secret escaped block, tab before the raw break' => ["notes: |\\n  b\\n\t\n\n  hello\n", null],
    'non-secret escaped block, two backslashes, space and tab' => ["notes: |\\\\n  b\\\\n \t\n\n  hello\n", null],
    'escaped sibling, space before the raw break' => ["user: app\\n \n\n  plain text\n", null],
    'progress with a lone CR before CRLF' => ["  50%\r\r\n  done\r\n", "  50%\n\r\n  done\r\n"],
    'build log, lone CRs before CRLF' => ["Building...\r\r\nDone\r\n", "Building...\n\r\nDone\r\n"],
    'token count text, lone CR' => ["  token count: 12\r\r\n  next\r\n", "  token count: 12\n\r\n  next\r\n"],
    'markdown list, lone CR' => ["- item\r\r\n  - nested\r\n", "- item\n\r\n  - nested\r\n"],
    'cat -n gutter with a - item' => ["12\tline\n13\t-  item\n", null],
    'diff of a non-secret block head' => ["+ notes: |\n+  text\n user: app\n", null],
    'trailing spaces after escaped breaks in prose' => ["Line one\\n \nLine two\\n\t\n\n  Line three\n", null],
];
foreach ($e30 as $eLabel30 => [$in30, $out30]) {
    if ($out30 === null) {
        h19_control("H30e {$eLabel30}", $in30);
        continue;
    }
    h28_fix("H30e {$eLabel30}", $in30, $out30, [], []);
}

echo "H30f: timing at 200 KB and 400 KB\n";
// Intent (a guard): repeated H30a, H30b and H30c units, and one long whitespace run before the raw break, finish in
// under 1 s at 200 KB and 2 s at 400 KB inside a capped child, with no secret and, via redact(), a marker.
$timed30 = [
    'repeated lone-CR second-head units' => $repeat29($a30['H30a 1 lone CR, CRLF blank line, CRLF body'][0]),
    'repeated - column units' => $repeat29($b30['H30b 2 - column on the second body'][0]),
    'repeated whitespace-before-break units' => $repeat29($c30['H30c two backslashes, space and tab']),
    'one whitespace run before the raw break' => static fn (int $size): string => "password: |\\n  b\\n" . str_repeat(" \t", intdiv($size, 2) + 1) . "\n\n  S3cret\n",
    'one lone-CR run after a second head' => static fn (int $size): string => "  password: |\\n    a\\n  token: |" . str_repeat("\r", $size) . "\r\n    ZqK\r\n",
];
foreach ($timed30 as $label30 => $builder30) {
    foreach ([200000, 400000] as $size30) {
        $payload30 = $builder30($size30);
        assert_true(strlen($payload30) >= $size30, "H30f {$label30} {$size30}: the input is at least {$size30} bytes");
        foreach ([
            'redact' => '$t = HistoryText::redact($x);',
            'redact_input' => '$t = HistoryText::redact_input(["input" => $x])["input"];',
        ] as $via => $call) {
            [$secs30, $len30, $marker30, $leak30] = h29_child($payload30, $call);
            $limit30 = $size30 === 200000 ? 1.0 : 2.0;
            assert_true($secs30 !== null && $secs30 < $limit30, sprintf('H30f %s %d via %s: took %s s (limit %.1f s)', $label30, $size30, $via, $secs30 === null ? 'over 20 or failed' : sprintf('%.3f', $secs30), $limit30));
            assert_true($len30 > 0, "H30f {$label30} {$size30} via {$via}: the output is not empty ({$len30} bytes)");
            if ($via === 'redact') {
                assert_true($marker30, "H30f {$label30} {$size30} via redact: the output holds a marker");
            }
            assert_true(!$leak30, "H30f {$label30} {$size30} via {$via}: no secret in the output");
        }
    }
}

test_exit();
