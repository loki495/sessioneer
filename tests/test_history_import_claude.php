<?php

declare(strict_types=1);

/**
 * HostAgent\History\HistoryStore and ClaudeHistoryImporter (history store step 6).
 *
 * Groups, each against isolated HOME_ROOT / HISTORY_SQLITE_FILE roots and the
 * hand-built tests/fixtures/claude_history_basic.jsonl (18 lines, 10 entries):
 *  - Import of the fixture: result shape, one row per produced entry with the
 *    right kind/role/tool fields/source_key/seq/position/at, skipped line types.
 *  - Redaction and trimming in stored text: secrets of every shape never reach
 *    the database file, exact trim marker, per-kind limits.
 *  - Cursor: shape, unchanged file skipped without touching it, appended lines
 *    imported incrementally, partial trailing line waits, maxBytes and a huge
 *    single line still progress, HISTORY_IMPORT_MAX_BYTES is honoured.
 *  - Reset: truncation, inode change (rewrite), path change; old rows kept; the
 *    same uuids after a reset do not duplicate.
 *  - Failure: unreadable/missing/invalid names throw and write nothing; a
 *    failing insert rolls back entries and cursor together.
 *  - Storage: file mode 0600, schema, UNIQUE key, FTS5 kept in sync.
 *  - HistoryStore read API: ordering, clamping, afterId, isolation, types.
 *  - Profiles, import_conversation() and import_all() (isolation of errors).
 *
 * No tmux, no claude, no network, no real ~/.claude or history file.
 */

require __DIR__ . '/lib/session_state.php';

use HostAgent\History\ClaudeHistoryImporter;
use HostAgent\History\HistoryStore;
use HostAgent\Services\Config;
use HostAgent\Services\TranscriptRedactor;

putenv('SESSIONEER_DEBUG');
putenv('HISTORY_TOOL_OUTPUT_MAX_CHARS');
putenv('HISTORY_IMPORT_MAX_BYTES');
ini_set('error_log', sys_get_temp_dir() . '/sessioneer-history-test-' . getmypid() . '.log');

const FIXTURE = __DIR__ . '/fixtures/claude_history_basic.jsonl';
const NL = "\n";
$SECRETS = ['sk-ant-api03-ABCDEF', 'ghp_abcdefghij', 'hunter2pass', 's3cr3tvalue', 'supersecretvalue123', 'MIIBOgIBAAJBAKj34', 'abc.def.ghi'];

function new_root(string $label): string
{
    $root = state_env($label);
    putenv('HISTORY_SQLITE_FILE=' . $root . '/history.sqlite');

    return $root;
}

function db(): PDO
{
    return new PDO('sqlite:' . getenv('HISTORY_SQLITE_FILE'));
}

function guarded(callable $fn): mixed
{
    try {
        return $fn();
    } catch (Throwable $e) {
        return ['<error>' => get_class($e) . ': ' . $e->getMessage()];
    }
}

function uuid(int $n): string
{
    return sprintf('%08x-1111-4222-8333-%012x', $n, $n);
}

function project_dir(?string $configDir = null): string
{
    $dir = ($configDir ?? Config::home_root() . '/.claude') . '/projects/-home-user-proj';
    if (!is_dir($dir)) {
        mkdir($dir, 0700, true);
    }

    return $dir;
}

function place(string $uuid, string $content, ?string $configDir = null): string
{
    $path = project_dir($configDir) . '/' . $uuid . '.jsonl';
    file_put_contents($path, $content);

    return $path;
}

function place_fixture(string $uuid, ?string $configDir = null): string
{
    return place($uuid, (string) file_get_contents(FIXTURE), $configDir);
}

/** @return array<string, mixed> the importer result, or ['<error>' => ...] */
function imp(string $path, ?string $profile = null, ?int $maxBytes = null): array
{
    $r = guarded(static fn () => ClaudeHistoryImporter::import_file($path, $profile, $maxBytes));

    return is_array($r) ? $r : ['<error>' => 'not an array'];
}

function thrown(callable $fn): string
{
    try {
        $fn();
    } catch (Throwable $e) {
        return get_class($e);
    }

    return 'none';
}

function thrown_message(callable $fn): string
{
    try {
        $fn();
    } catch (Throwable $e) {
        return $e->getMessage();
    }

    return '<none>';
}

/** @return list<array<string, mixed>> */
function rows(string $uuid, string $agent = 'claude'): array
{
    $r = guarded(static fn () => HistoryStore::entries($agent, $uuid, 5000));

    return isset($r['<error>']) ? [['<error>' => $r['<error>']]] : $r;
}

function cnt(string $uuid): mixed
{
    return guarded(static fn () => HistoryStore::count('claude', $uuid));
}

function cur(string $uuid): mixed
{
    return guarded(static fn () => HistoryStore::cursor('claude', $uuid));
}

function jl(array $line): string
{
    return json_encode($line, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
}

function user_line(string $uuid, string $text, ?string $ts = null): string
{
    return jl(['type' => 'user', 'uuid' => $uuid, 'timestamp' => $ts, 'message' => ['role' => 'user', 'content' => $text]]);
}

function assistant_line(string $uuid, string $text): string
{
    return jl(['type' => 'assistant', 'uuid' => $uuid, 'message' => ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => $text]]]]);
}

function db_bytes(): string
{
    $file = (string) getenv('HISTORY_SQLITE_FILE');
    $all = '';
    foreach ([$file, $file . '-wal', $file . '-journal'] as $f) {
        if (is_file($f)) {
            $all .= (string) file_get_contents($f);
        }
    }

    return $all;
}

/** A column value, with a missing key shown as a marker so a real null still compares equal to null. */
function col(mixed $row, string $key): mixed
{
    return is_array($row) && array_key_exists($key, $row) ? $row[$key] : '<missing>';
}

function slim(array $r): array
{
    return [$r['kind'] ?? null, $r['role'] ?? null, $r['tool_name'] ?? null, $r['tool_use_id'] ?? null, $r['source_key'] ?? null, $r['seq'] ?? null, $r['position'] ?? null];
}

// ---------------------------------------------------------------- root A
$root = new_root('history-import');
$U1 = uuid(1);
$path1 = place_fixture($U1);
$fileSize = (int) filesize($path1);

echo "Import of the fixture transcript\n";
$r = imp($path1);
assert_equal(['conversation_id', 'generation', 'imported', 'lines', 'more', 'offset', 'reset', 'skipped'], (static function (array $r): array { $k = array_keys($r); sort($k); return $k; })($r), 'result has exactly the contract keys');
assert_equal($U1, $r['conversation_id'] ?? null, 'conversation_id is the file basename');
assert_equal(10, $r['imported'] ?? null, 'ten entries imported');
assert_equal(18, $r['lines'] ?? null, 'eighteen complete lines consumed (blank, invalid and skipped ones count)');
assert_equal($fileSize, $r['offset'] ?? null, 'offset is the end of the file');
assert_equal(1, $r['generation'] ?? null, 'first import is generation 1');
assert_equal(false, $r['reset'] ?? null, 'first import is not a reset');
assert_equal(false, $r['more'] ?? null, 'nothing left');
assert_equal(false, $r['skipped'] ?? null, 'not skipped');

$entries = rows($U1);
assert_equal(10, count($entries), 'ten stored rows');
assert_equal(10, cnt($U1), 'HistoryStore::count agrees');
assert_equal(
    [
        ['prompt', 'user', null, null, 'u-0001', 0, 2],
        ['reply', 'assistant', null, null, 'a-0001', 0, 3],
        ['tool_call', 'assistant', 'Bash', 'toolu_01', 'a-0001', 1, 3],
        ['tool_output', 'user', null, 'toolu_01', 'u-0002', 0, 4],
        ['summary', 'user', null, null, 'u-sum', 0, 9],
        ['prompt', 'user', null, null, 'q-0001', 0, 10],
        ['prompt', 'user', null, null, 'q-0002', 0, 11],
        ['prompt', 'user', null, null, 'u-0003', 0, 14],
        ['reply', 'assistant', null, null, 'g1:l15', 0, 15],
        ['tool_output', 'user', null, 'toolu_02', 'u-0004', 0, 16],
    ],
    array_map('slim', $entries),
    'kinds, roles, tool fields, source keys, seq and position per row, in id order'
);
$ids = array_column($entries, 'id');
$sorted = $ids;
sort($sorted);
assert_equal($sorted, $ids, 'rows come back in id order');
assert_equal(['claude'], array_values(array_unique(array_column($entries, 'agent'))), 'agent is claude');
assert_equal([$U1], array_values(array_unique(array_column($entries, 'conversation_id'))), 'conversation_id on every row');
assert_equal([1], array_values(array_unique(array_column($entries, 'generation'))), 'generation 1 on every row');
assert_equal(strtotime('2026-01-02T03:04:05Z'), $entries[0]['at'] ?? '?', 'at is the ISO timestamp as unix seconds');
assert_equal(null, col($entries[8] ?? null, 'at'), 'a line without a timestamp has at null');
assert_equal(null, col($entries[0] ?? null, 'tool_name'), 'tool_name is null for a prompt');
assert_equal('Please deploy with [redacted] now', $entries[0]['text'] ?? null, 'prompt text is redacted');
assert_equal(mb_strlen('Please deploy with sk-ant-api03-ABCDEF1234567890abcdef now'), $entries[0]['full_chars'] ?? null, 'full_chars is the original length');
assert_equal(false, $entries[0]['trimmed'] ?? null, 'trimmed is a false bool');
assert_true(is_int($entries[0]['id'] ?? null) && is_int($entries[0]['seq'] ?? null) && is_int($entries[0]['position'] ?? null) && is_int($entries[0]['generation'] ?? null) && is_int($entries[0]['full_chars'] ?? null), 'integer columns are ints');
assert_true(is_int($entries[0]['imported_at'] ?? null) && abs(($entries[0]['imported_at'] ?? 0) - time()) < 60, 'imported_at is the import time');
assert_equal('Deploying now. [redacted] is the token in use', $entries[1]['text'] ?? null, 'reply text is redacted; the thinking block adds nothing');
assert_equal('Summary of earlier work', $entries[4]['text'] ?? null, 'isCompactSummary becomes a summary entry');
assert_equal('queued prompt one', $entries[5]['text'] ?? null, 'queued_command prompt string is imported as a user prompt');
assert_contains('queued block text', (string) ($entries[6]['text'] ?? ''), 'queued_command prompt block list contributes its text');
assert_equal('second prompt', $entries[7]['text'] ?? null, 'text blocks import, the image block adds nothing');
assert_equal('no uuid reply', $entries[8]['text'] ?? null, 'a line with no uuid is imported with a generated source key');
assert_equal('listed output', $entries[9]['text'] ?? null, 'a tool_result block list is flattened to text');
$all = implode("\n", array_column($entries, 'text'));
foreach (['sidechain text', 'meta text', 'attachment text must not import', 'system text must not import', 'bash mode must not import', 'hidden reasoning'] as $absent) {
    assert_true(!str_contains($all, $absent), "'{$absent}' is not stored");
}

echo "Tool calls and outputs\n";
$input = ['command' => "curl -H 'Authorization: Bearer abc.def.ghi' https://user:hunter2pass@example.com/x", 'api_key' => 's3cr3tvalue', 'description' => 'run it'];
$expectedCall = guarded(static fn () => HostAgent\History\HistoryText::clean((string) json_encode(HostAgent\History\HistoryText::redact_input($input), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 4000));
assert_equal($expectedCall['text'] ?? '<missing>', $entries[2]['text'] ?? null, 'tool_call text is HistoryText::clean(json(redact_input(input)))');
assert_true(str_starts_with((string) ($entries[2]['text'] ?? ''), '{"command":"curl -H '), 'tool_call text is compact JSON of the input');
assert_contains('[redacted]', (string) ($entries[2]['text'] ?? ''), 'tool_call text carries the redaction marker');
assert_true(!str_contains((string) ($entries[2]['text'] ?? ''), 's3cr3tvalue'), 'the api_key value is absent from the tool_call text');
$UTc = uuid(81);
imp(place($UTc, jl(['type' => 'assistant', 'uuid' => 'tc-1', 'message' => ['role' => 'assistant', 'content' => [['type' => 'tool_use', 'id' => 'tu-c', 'name' => 'Bash', 'input' => ['description' => 'run it', 'api_key' => 's3cr3tvalue', 'command' => "curl -H 'Authorization: Bearer abc.def.ghi'"]]]]])));
$tc = (string) (rows($UTc)[0]['text'] ?? '');
assert_contains('run it', $tc, 'an ordinary field is kept (put before the Authorization line, which the second redaction pass runs to the end of the line)');
assert_contains('[redacted]', $tc, 'a redaction marker is present');
assert_true(!str_contains($tc, 's3cr3tvalue') && !str_contains($tc, 'abc.def.ghi'), 'neither secret value is present');
$out = "API_KEY=supersecretvalue123\n-----BEGIN RSA PRIVATE KEY-----\nMIIBOgIBAAJBAKj34GkxFhD90vcNLYLInFEX6Ppy1tPf9Cnzj4p4WGeKLs1Pt8Qu\n-----END RSA PRIVATE KEY-----\ndone";
assert_equal(TranscriptRedactor::redact($out), $entries[3]['text'] ?? null, 'tool_output text is the redacted flattened result');
assert_equal(mb_strlen($out), $entries[3]['full_chars'] ?? null, 'tool_output full_chars is the original length');

echo "Secrets never reach the database\n";
foreach ($SECRETS as $secret) {
    assert_true(!str_contains($all, $secret), "'{$secret}' is not in any stored text");
    assert_true(!str_contains(db_bytes(), $secret), "'{$secret}' is not in the database file");
}

echo "Unchanged file and cursor\n";
$c = cur($U1);
assert_true(is_array($c), 'a cursor exists after the import');
$c = is_array($c) ? $c : [];
foreach (['path', 'profile', 'inode', 'offset', 'line', 'generation', 'size', 'mtime', 'updated_at'] as $key) {
    assert_true(array_key_exists($key, $c), "cursor has {$key}");
}
assert_equal(realpath($path1), $c['path'] ?? null, 'cursor path is the realpath');
assert_equal(null, col($c, 'profile'), 'default profile is stored as null');
assert_equal(fileinode($path1), $c['inode'] ?? null, 'cursor inode');
assert_equal($fileSize, $c['offset'] ?? null, 'cursor offset is the byte offset after the last complete line');
assert_equal(18, $c['line'] ?? null, 'cursor line is the running line count');
assert_equal(1, $c['generation'] ?? null, 'cursor generation');
assert_equal($fileSize, $c['size'] ?? null, 'cursor size');
assert_equal(filemtime($path1), $c['mtime'] ?? null, 'cursor mtime');
assert_equal(null, guarded(static fn () => HistoryStore::cursor('claude', uuid(99))), 'no cursor for an unknown conversation');

db()->exec('UPDATE history_cursors SET updated_at = 1');
$r = imp($path1);
assert_equal(true, $r['skipped'] ?? null, 'an unchanged file is skipped');
assert_equal(0, $r['imported'] ?? null, 'nothing imported on a rerun');
assert_equal(0, $r['lines'] ?? null, 'no lines consumed on a rerun');
assert_equal(1, (cur($U1)['updated_at'] ?? null), 'a skipped run leaves the cursor untouched');
assert_equal(10, cnt($U1), 'no duplicate rows after a rerun');
assert_equal($ids, array_column(rows($U1), 'id'), 'row ids are unchanged by a rerun');

echo "Appended lines\n";
file_put_contents($path1, user_line('u-0005', 'appended prompt') . assistant_line('a-0005', 'appended reply'), FILE_APPEND);
$r = imp($path1);
assert_equal(2, $r['imported'] ?? null, 'only the new lines are imported');
assert_equal(2, $r['lines'] ?? null, 'two lines consumed');
assert_equal(false, $r['reset'] ?? null, 'appending is not a reset');
assert_equal(1, $r['generation'] ?? null, 'generation unchanged');
assert_equal(12, cnt($U1), 'twelve rows now');
$after = rows($U1);
assert_equal([19, 20], [$after[10]['position'] ?? null, $after[11]['position'] ?? null], 'positions continue from the running line count');
assert_equal(array_slice($ids, 0, 10), array_slice(array_column($after, 'id'), 0, 10), 'the old rows keep their ids');
assert_equal(20, cur($U1)['line'] ?? null, 'cursor line advanced');
assert_equal((int) filesize($path1), cur($U1)['offset'] ?? null, 'cursor offset advanced to the end');
assert_true((cur($U1)['updated_at'] ?? 0) > 1, 'the cursor updated_at moved');

echo "Partial trailing line\n";
$U2 = uuid(2);
$first = user_line('p-1', 'first line') . assistant_line('p-2', 'second line');
$partialPath = place($U2, $first . '{"type":"user","uuid":"p-3","message":{"role":"user","content":"third li');
$r = imp($partialPath);
assert_equal(2, $r['imported'] ?? null, 'only complete lines import');
assert_equal(2, $r['lines'] ?? null, 'two lines consumed');
assert_equal(strlen($first), $r['offset'] ?? null, 'offset stays at the start of the partial line');
assert_equal(strlen($first), cur($U2)['offset'] ?? null, 'the cursor offset stays at the start of the partial line');
assert_equal(false, $r['more'] ?? null, 'a partial line is not "more"');
$r = imp($partialPath);
assert_equal(0, $r['imported'] ?? null, 'nothing new until the line completes');
file_put_contents($partialPath, 'ne"}}' . "\n", FILE_APPEND);
$r = imp($partialPath);
assert_equal(1, $r['imported'] ?? null, 'the completed line imports');
assert_equal('third line', rows($U2)[2]['text'] ?? null, 'the whole line was read, not a fragment');
assert_equal(3, rows($U2)[2]['position'] ?? null, 'its position is 3');
$U2b = uuid(22);
$noNewline = place($U2b, rtrim(user_line('n-1', 'valid json without newline')));
$r = imp($noNewline);
assert_equal(0, $r['imported'] ?? null, 'a complete JSON object without its newline still waits');
assert_equal(0, $r['offset'] ?? null, 'offset stays 0');

echo "maxBytes and huge lines\n";
$U3 = uuid(3);
$lineOf100 = static function (string $uuid): string {
    $base = jl(['type' => 'user', 'uuid' => $uuid, 'message' => ['role' => 'user', 'content' => '']]);
    $pad = 100 - strlen($base);
    return jl(['type' => 'user', 'uuid' => $uuid, 'message' => ['role' => 'user', 'content' => str_repeat('p', $pad)]]);
};
$content = '';
for ($i = 1; $i <= 10; $i++) {
    $content .= $lineOf100(sprintf('m-%04d', $i));
}
assert_equal(1000, strlen($content), 'fixture of ten 100-byte lines');
$p3 = place($U3, $content);
$r = imp($p3, null, 250);
assert_equal(3, $r['lines'] ?? null, 'stops once maxBytes are consumed, after finishing the line it is in');
assert_equal(300, $r['offset'] ?? null, 'offset is at the end of the third line');
assert_equal(true, $r['more'] ?? null, 'more is true while complete data remains');
assert_equal(3, $r['imported'] ?? null, 'three rows imported');
$guard = 0;
do {
    $r = imp($p3, null, 250);
    $guard++;
} while (($r['more'] ?? false) === true && $guard < 20);
assert_equal(false, $r['more'] ?? null, 'repeated calls drain the file');
assert_equal(10, cnt($U3), 'every line imported exactly once across the chunks');
assert_equal(10, cur($U3)['line'] ?? null, 'cursor line is the full count');
assert_equal(1000, cur($U3)['offset'] ?? null, 'cursor offset at end of file');
assert_equal(range(1, 10), array_column(rows($U3), 'position'), 'positions are continuous across chunks');

$U4 = uuid(4);
$huge = user_line('h-1', str_repeat('lorem ipsum ', 3000)) . user_line('h-2', 'after the huge line');
$p4 = place($U4, $huge);
$r = imp($p4, null, 100);
assert_equal(1, $r['lines'] ?? null, 'a line larger than maxBytes is still consumed whole');
assert_equal(1, $r['imported'] ?? null, 'and its entry is stored');
assert_equal(strlen(user_line('h-1', str_repeat('lorem ipsum ', 3000))), $r['offset'] ?? null, 'offset is exactly the end of the huge line');
assert_equal(true, $r['more'] ?? null, 'the second line is still pending');
$r = imp($p4, null, 100);
assert_equal(1, $r['imported'] ?? null, 'the next call makes progress too');
assert_equal(false, $r['more'] ?? null, 'done');

$U5 = uuid(5);
$content = '';
for ($i = 1; $i <= 100; $i++) {
    $content .= $lineOf100(sprintf('e-%04d', $i));
}
$p5 = place($U5, $content);
putenv('HISTORY_IMPORT_MAX_BYTES=4096');
$r = imp($p5);
assert_equal(true, $r['more'] ?? null, 'HISTORY_IMPORT_MAX_BYTES bounds a call with no explicit maxBytes');
assert_true(($r['lines'] ?? 0) >= 40 && ($r['lines'] ?? 0) <= 42, 'about 4096 bytes of lines were consumed');
putenv('HISTORY_IMPORT_MAX_BYTES');
$r = imp($p5);
assert_equal(false, $r['more'] ?? null, 'the default limit takes the rest');
assert_equal(100, cnt($U5), 'all 100 lines imported once');

echo "Trimming in stored text\n";
$U6 = uuid(6);
putenv('HISTORY_TOOL_OUTPUT_MAX_CHARS=300');
$bigOut = str_repeat('o', 1000);
$bigIn = ['note' => str_repeat('n', 1000)];
$bigPrompt = str_repeat('lorem ipsum ', 5000);
$p6 = place($U6, user_line('t-1', $bigPrompt)
    . jl(['type' => 'assistant', 'uuid' => 't-2', 'message' => ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => str_repeat('r', 60000)], ['type' => 'tool_use', 'id' => 'tu-1', 'name' => 'Write', 'input' => $bigIn]]]])
    . jl(['type' => 'user', 'uuid' => 't-3', 'message' => ['role' => 'user', 'content' => [['type' => 'tool_result', 'tool_use_id' => 'tu-1', 'content' => $bigOut]]]]));
imp($p6);
$t = rows($U6);
$mk = static fn (int $n): string => "\n\u{2026}[trimmed: {$n} chars]";
assert_equal(4, count($t), 'prompt, reply, tool_call and tool_output stored');
assert_equal(mb_substr($bigPrompt, 0, 50000) . $mk(mb_strlen($bigPrompt)), $t[0]['text'] ?? null, 'a prompt is trimmed at 50000 chars with the exact marker');
assert_equal(true, $t[0]['trimmed'] ?? null, 'prompt trimmed flag');
assert_equal(60000, $t[1]['full_chars'] ?? null, 'a reply keeps its full length in full_chars');
assert_equal(str_repeat('r', 50000) . $mk(60000), $t[1]['text'] ?? null, 'a reply is also limited to 50000 chars');
$callJson = (string) json_encode($bigIn, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
assert_equal(substr($callJson, 0, 300) . $mk(mb_strlen($callJson)), $t[2]['text'] ?? null, 'a tool_call uses the tool output limit (300 here)');
assert_equal(true, $t[2]['trimmed'] ?? null, 'tool_call trimmed flag');
assert_equal(str_repeat('o', 300) . $mk(1000), $t[3]['text'] ?? null, 'a tool_output is cut to the tool output limit with the exact marker');
assert_equal(1000, $t[3]['full_chars'] ?? null, 'tool_output full_chars');
assert_equal(true, $t[3]['trimmed'] ?? null, 'tool_output trimmed flag');
putenv('HISTORY_TOOL_OUTPUT_MAX_CHARS');
$U6b = uuid(66);
$p6b = place($U6b, jl(['type' => 'user', 'uuid' => 'x-3', 'message' => ['role' => 'user', 'content' => [['type' => 'tool_result', 'tool_use_id' => 'tu-9', 'content' => str_repeat('o', 3999)]]]]));
imp($p6b);
assert_equal(false, rows($U6b)[0]['trimmed'] ?? null, 'under the default 4000 limit nothing is trimmed');
$U6c = uuid(67);
place($U6c, jl(['type' => 'user', 'uuid' => 'x-4', 'message' => ['role' => 'user', 'content' => [['type' => 'tool_result', 'tool_use_id' => 'tu-9', 'content' => str_repeat('o', 4001)]]]]));
imp(project_dir() . '/' . $U6c . '.jsonl');
assert_equal(true, rows($U6c)[0]['trimmed'] ?? null, 'the default tool output limit is 4000');

echo "Secrets straddling the limit and in other shapes\n";
$U7 = uuid(7);
$secretLines = user_line('s-1', str_repeat('x', 3990) . ' ' . 'sk-ant-api03-STRADDLESECRETSECRET tail')
    . jl(['type' => 'user', 'uuid' => 's-2', 'message' => ['role' => 'user', 'content' => [['type' => 'tool_result', 'tool_use_id' => 'tu-s', 'content' => str_repeat('y', 3990) . ' ghp_STRADDLETOKEN123456789 tail']]]])
    . jl(['type' => 'assistant', 'uuid' => 's-3', 'message' => ['role' => 'assistant', 'content' => [['type' => 'tool_use', 'id' => 'tu-t', 'name' => 'Edit', 'input' => ['file' => '/tmp/x', 'content' => 'DB_PASSWORD=hunter2hunter2 and https://u:pw0rdpw0rd@host/x', 'password' => 'plainsecretvalue']]]]]);
$p7 = place($U7, $secretLines);
imp($p7);
$bytes = db_bytes();
foreach (['STRADDLESECRET', 'sk-ant-api03', 'STRADDLETOKEN', 'hunter2hunter2', 'pw0rdpw0rd', 'plainsecretvalue'] as $needle) {
    assert_true(!str_contains($bytes, $needle), "'{$needle}' never reaches the database file");
}

echo "Storage: mode, schema, unique key\n";
clearstatcache();
assert_equal('0600', sprintf('%04o', fileperms((string) getenv('HISTORY_SQLITE_FILE')) & 0777), 'the history database file is mode 0600');
$pdo = db();
$cols = array_column($pdo->query('PRAGMA table_info(history_entries)')->fetchAll(PDO::FETCH_ASSOC), 'name');
sort($cols);
$expected = ['agent', 'at', 'conversation_id', 'full_chars', 'generation', 'id', 'imported_at', 'kind', 'position', 'role', 'seq', 'source_key', 'text', 'tool_name', 'tool_use_id', 'trimmed'];
assert_equal($expected, $cols, 'history_entries has the contract columns');
$cols = array_column($pdo->query('PRAGMA table_info(history_cursors)')->fetchAll(PDO::FETCH_ASSOC), 'name');
foreach (['agent', 'conversation_id', 'path', 'profile', 'inode', 'offset', 'line', 'generation', 'size', 'mtime', 'updated_at'] as $name) {
    assert_true(in_array($name, $cols, true), "history_cursors has {$name}");
}
$sql = (string) $pdo->query("SELECT sql FROM sqlite_master WHERE name='history_entries'")->fetchColumn();
assert_true(stripos($sql, 'AUTOINCREMENT') !== false, 'history_entries.id is AUTOINCREMENT');
$dup = false;
try {
    $pdo->exec("INSERT INTO history_entries (agent, conversation_id, source_key, seq, position, generation, role, kind, text, full_chars, trimmed, imported_at) SELECT agent, conversation_id, source_key, seq, 1, 1, role, kind, 'dup', 3, 0, 1 FROM history_entries WHERE conversation_id = '" . $U1 . "' LIMIT 1");
} catch (Throwable) {
    $dup = true;
}
assert_true($dup, 'UNIQUE(agent, conversation_id, source_key, seq) refuses a duplicate row');
$curPk = array_column(array_filter($pdo->query('PRAGMA table_info(history_cursors)')->fetchAll(PDO::FETCH_ASSOC), static fn (array $c): bool => (int) $c['pk'] > 0), 'name');
sort($curPk);
assert_equal(['agent', 'conversation_id'], $curPk, 'the cursor primary key is agent + conversation_id');

echo "FTS5\n";
$fts = guarded(static fn () => HistoryStore::fts_available());
assert_equal(true, $fts, 'fts_available() is true on this machine');
$has = (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE name='history_fts'")->fetchColumn();
assert_equal(1, $has, 'the history_fts table exists');
$match = static function (string $q) use ($pdo): array {
    $st = $pdo->prepare('SELECT e.conversation_id, e.source_key FROM history_fts f JOIN history_entries e ON e.id = f.rowid WHERE history_fts MATCH ? ORDER BY e.id');
    $st->execute([$q]);

    return $st->fetchAll(PDO::FETCH_NUM);
};
assert_equal([[$U1, 'u-0001']], $match('deploy'), 'FTS finds the prompt by a word');
assert_equal([[$U1, 'q-0001'], [$U1, 'q-0002']], $match('queued'), 'FTS finds both queued prompts');
assert_equal([[$U1, 'u-0005']], $match('appended AND prompt'), 'FTS has the rows appended later');
assert_equal([], $match('hunter2pass'), 'FTS holds only redacted text');
assert_equal((int) $pdo->query('SELECT COUNT(*) FROM history_entries')->fetchColumn(), (int) $pdo->query('SELECT COUNT(*) FROM history_fts')->fetchColumn(), 'FTS row count equals the entries row count');

echo "HistoryStore read API\n";
$all12 = rows($U1);
assert_equal(12, count($all12), 'entries() with a large limit returns every row');
assert_equal(3, count(guarded(static fn () => HistoryStore::entries('claude', $U1, 3))), 'limit caps the rows');
assert_equal(1, count(guarded(static fn () => HistoryStore::entries('claude', $U1, 0))), 'limit 0 is clamped to 1');
assert_equal(1, count(guarded(static fn () => HistoryStore::entries('claude', $U1, -5))), 'a negative limit is clamped to 1');
assert_equal(12, count(guarded(static fn () => HistoryStore::entries('claude', $U1, 999999))), 'a huge limit is clamped to 5000 and still returns the rows');
$default = guarded(static fn () => HistoryStore::entries('claude', $U1));
assert_equal(12, count($default), 'the default limit covers a small conversation');
$afterThird = guarded(static fn () => HistoryStore::entries('claude', $U1, 500, (int) $all12[2]['id']));
assert_equal(array_slice(array_column($all12, 'id'), 3), array_column($afterThird, 'id'), 'afterId returns only later rows');
assert_equal([], guarded(static fn () => HistoryStore::entries('claude', $U1, 500, (int) end($all12)['id'])), 'afterId at the last row returns nothing');
assert_equal([], rows(uuid(98)), 'an unknown conversation has no entries');
assert_equal([], rows($U1, 'codex'), 'another agent sees none of these rows');
assert_equal(0, guarded(static fn () => HistoryStore::count('codex', $U1)), 'count is per agent');
assert_equal(0, cnt(uuid(98)), 'count of an unknown conversation is 0');
assert_equal(false, method_exists(HistoryStore::class, 'delete'), 'the store has no delete method');
assert_true(is_array(rows($U1)[0] ?? null) && array_key_exists('trimmed', rows($U1)[0]) && is_bool(rows($U1)[0]['trimmed']), 'trimmed comes back as a bool');
$bulk = place(uuid(8), implode('', array_map(static fn (int $i): string => user_line("b-{$i}", "bulk {$i}"), range(1, 5100))));
imp($bulk);
assert_equal(5000, count(guarded(static fn () => HistoryStore::entries('claude', uuid(8), 999999))), 'the clamp is exactly 5000 rows');
assert_equal(5100, cnt(uuid(8)), 'count sees every row');

echo "Reset: truncation, rewrite, path change\n";
$U9 = uuid(9);
$p9 = place_fixture($U9);
imp($p9);
$ids9 = array_column(rows($U9), 'id');
assert_equal(10, count($ids9), 'fixture imported');
$lines = file($p9);
file_put_contents($p9, implode('', array_slice($lines, 0, 3)));
$r = imp($p9);
assert_equal(true, $r['reset'] ?? null, 'a file smaller than the stored offset resets');
assert_equal(2, $r['generation'] ?? null, 'generation increments');
assert_equal(3, $r['lines'] ?? null, 'the reset import counts lines from zero');
assert_equal(strlen(implode('', array_slice($lines, 0, 3))), $r['offset'] ?? null, 'result offset is the end of the truncated file');
assert_equal(0, $r['imported'] ?? null, 'the same uuids after a reset add nothing');
assert_equal(10, cnt($U9), 'the old rows are kept');
assert_equal($ids9, array_column(rows($U9), 'id'), 'and are untouched');
assert_equal(2, cur($U9)['generation'] ?? null, 'cursor generation is 2');
assert_equal(3, cur($U9)['line'] ?? null, 'cursor line restarted');
assert_equal(strlen(implode('', array_slice($lines, 0, 3))), cur($U9)['offset'] ?? null, 'cursor offset restarted');

$tmp = $p9 . '.tmp';
file_put_contents($tmp, user_line('rw-1', 'rewritten prompt one') . assistant_line('rw-2', 'rewritten reply two') . str_repeat(' ', 0));
$oldInode = fileinode($p9);
rename($tmp, $p9);
clearstatcache();
assert_true(fileinode($p9) !== $oldInode, 'the rewrite changed the inode (test precondition)');
$r = imp($p9);
assert_equal(true, $r['reset'] ?? null, 'an inode change resets');
assert_equal(3, $r['generation'] ?? null, 'generation 3');
assert_equal(2, $r['imported'] ?? null, 'the new rows are added');
assert_equal(12, cnt($U9), 'old rows kept and new ones added');
$new = array_slice(rows($U9), 10);
assert_equal([3, 3], array_column($new, 'generation'), 'new rows carry the new generation');
assert_equal([1, 2], array_column($new, 'position'), 'positions restart within the new generation');

$U9b = uuid(10);
$p9b = place_fixture($U9b);
imp($p9b);
$moved = project_dir() . '-moved';
mkdir($moved, 0700, true);
$movedPath = $moved . '/' . $U9b . '.jsonl';
rename($p9b, $movedPath);
$r = imp($movedPath);
assert_equal(true, $r['reset'] ?? null, 'a different path resets');
assert_equal(2, $r['generation'] ?? null, 'generation 2');
assert_equal(1, $r['imported'] ?? null, 'only the line without a uuid gets a new source key (g2:l15)');
assert_equal(11, cnt($U9b), 'the old rows were kept');
assert_equal($movedPath, cur($U9b)['path'] ?? null, 'the cursor follows the new path');
assert_true(in_array('g2:l15', array_column(rows($U9b), 'source_key'), true), 'the generated key carries the generation and line');

echo "Reset keeps old rows when the same file is re-imported from nothing\n";
$U9c = uuid(11);
$p9c = place_fixture($U9c);
imp($p9c);
file_put_contents($p9c, '');
$r = imp($p9c);
assert_equal(true, $r['reset'] ?? null, 'an emptied file resets');
assert_equal(0, $r['imported'] ?? null, 'nothing to import');
assert_equal(10, cnt($U9c), 'the old rows are kept');
file_put_contents($p9c, (string) file_get_contents(FIXTURE));
$r = imp($p9c);
assert_equal(1, $r['imported'] ?? null, 'the fixture again: uuids dedupe, only the uuid-less line gets a new generation-keyed row');
$r2 = cnt($U9c);
assert_equal(11, $r2, 'ten original rows plus the uuid-less line under its new generation key');

echo "Failures write nothing\n";
assert_equal('RuntimeException', thrown(static fn () => ClaudeHistoryImporter::import_file($root . '/nowhere/' . uuid(12) . '.jsonl')), 'a missing file throws RuntimeException');
assert_equal(null, cur(uuid(12)), 'no cursor after a missing file');
assert_equal(0, cnt(uuid(12)), 'no rows after a missing file');
$bad = project_dir() . '/not-a-uuid.jsonl';
file_put_contents($bad, user_line('z-1', 'ignored'));
assert_equal('InvalidArgumentException', thrown(static fn () => ClaudeHistoryImporter::import_file($bad)), 'a non-UUID file name throws InvalidArgumentException');
assert_equal(0, cnt('not-a-uuid'), 'nothing stored for it');
$notJsonl = project_dir() . '/' . uuid(13) . '.txt';
file_put_contents($notJsonl, user_line('z-2', 'ignored'));
assert_equal('InvalidArgumentException', thrown(static fn () => ClaudeHistoryImporter::import_file($notJsonl)), 'a UUID name without .jsonl is refused');
if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
    $locked = place(uuid(14), user_line('l-1', 'locked'));
    chmod($locked, 0000);
    assert_equal('RuntimeException', thrown(static fn () => ClaudeHistoryImporter::import_file($locked)), 'an unreadable file throws RuntimeException');
    assert_equal(0, cnt(uuid(14)), 'nothing stored for an unreadable file');
    assert_equal(null, cur(uuid(14)), 'no cursor for an unreadable file');
    chmod($locked, 0600);
}

echo "Transaction rollback\n";
$U15 = uuid(15);
$p15 = place_fixture($U15);
db()->exec("CREATE TRIGGER fail_tool_output BEFORE INSERT ON history_entries WHEN NEW.kind = 'tool_output' BEGIN SELECT RAISE(ABORT, 'forced failure'); END");
$cls = thrown(static fn () => ClaudeHistoryImporter::import_file($p15));
assert_true($cls !== 'none', 'a failing insert rethrows');
db()->exec('DROP TRIGGER fail_tool_output');
db()->exec("CREATE TRIGGER fail_tool_output BEFORE INSERT ON history_entries WHEN NEW.kind = 'tool_output' BEGIN SELECT RAISE(ABORT, 'forced failure'); END");
assert_contains('forced failure', thrown_message(static fn () => ClaudeHistoryImporter::import_file($p15)), 'the original exception reaches the caller (a rollback problem never masks it)');
assert_equal(0, cnt($U15), 'a first import that fails leaves no entries (earlier rows rolled back)');
assert_equal(null, cur($U15), 'and no cursor');
db()->exec('DROP TRIGGER fail_tool_output');
$r = imp($p15);
assert_equal(10, $r['imported'] ?? null, 'after the fault is gone the import succeeds in full');
$beforeCursor = cur($U15);
$beforeIds = array_column(rows($U15), 'id');
file_put_contents($p15, user_line('f-1', 'new prompt') . jl(['type' => 'user', 'uuid' => 'f-2', 'message' => ['role' => 'user', 'content' => [['type' => 'tool_result', 'tool_use_id' => 'tu-f', 'content' => 'output']]]]), FILE_APPEND);
db()->exec("CREATE TRIGGER fail_tool_output BEFORE INSERT ON history_entries WHEN NEW.kind = 'tool_output' BEGIN SELECT RAISE(ABORT, 'forced failure'); END");
assert_true(thrown(static fn () => ClaudeHistoryImporter::import_file($p15)) !== 'none', 'an incremental failure rethrows');
assert_equal($beforeIds, array_column(rows($U15), 'id'), 'the entries are unchanged after a failed incremental import');
assert_equal($beforeCursor, cur($U15), 'the cursor is unchanged after a failed incremental import');
db()->exec('DROP TRIGGER fail_tool_output');
$r = imp($p15);
assert_equal(2, $r['imported'] ?? null, 'the retry imports the pending lines');
assert_equal(12, cnt($U15), 'twelve rows after the retry');


echo "A4: realpath, tail hash, mtime fast path\n";
$UT = uuid(41);
$pt = place_fixture($UT);
imp($pt);
$ct = cur($UT);
$bytesT = (string) file_get_contents($pt);
assert_true(array_key_exists('tail_hash', is_array($ct) ? $ct : []), 'the cursor has a tail_hash');
assert_equal(sha1(substr($bytesT, (int) ($ct['offset'] ?? 0) - 64, 64)), col($ct, 'tail_hash'), 'tail_hash is sha1 of the 64 bytes before the offset');
$UT0 = uuid(42);
$p0 = place($UT0, '{"type":"user","uuid":"nl","message":{"content":"waiting"}}');
imp($p0);
assert_equal('', col(cur($UT0), 'tail_hash'), "tail_hash is '' at offset 0");
$UTs = uuid(43);
$shortLine = '{"type":"user","message":{"content":"s"}}' . "\n";
$pts = place($UTs, $shortLine);
imp($pts);
assert_true(strlen($shortLine) < 64, 'precondition: the line is shorter than 64 bytes');
assert_equal(sha1($shortLine), col(cur($UTs), 'tail_hash'), 'with fewer than 64 bytes consumed the hash covers what exists');

// mtime must match for the skip fast path
$mt = (int) filemtime($pt);
touch($pt, $mt + 100);
clearstatcache();
$r = imp($pt);
assert_equal(false, $r['skipped'] ?? null, 'same size but a different mtime is not the skip fast path');
assert_equal(false, $r['reset'] ?? null, 'and not a reset either when the bytes still match');
assert_equal(0, $r['imported'] ?? null, 'nothing new imported');
assert_equal(10, cnt($UT), 'rows unchanged');
touch($pt, $mt);

// Same inode rewritten LARGER with different content: the tail hash notices.
$UR = uuid(44);
$pr = place($UR, user_line('old-1', 'old content one') . user_line('old-2', 'old content two'));
imp($pr);
$oldInode = fileinode($pr);
$oldSize = (int) filesize($pr);
$newContent = '';
for ($i = 1; $i <= 6; $i++) {
    $newContent .= user_line("new-{$i}", "entirely different replacement prompt number {$i} padded to be larger");
}
file_put_contents($pr, $newContent);
clearstatcache();
assert_equal($oldInode, fileinode($pr), 'precondition: same inode');
assert_true(strlen($newContent) > $oldSize, 'precondition: the new file is larger');
$r = imp($pr);
assert_equal(true, $r['reset'] ?? null, 'a rewrite to a larger size with different bytes before the offset resets');
assert_equal(2, $r['generation'] ?? null, 'new generation');
assert_equal(6, $r['imported'] ?? null, 'every new line is imported');
assert_equal(8, cnt($UR), 'the old rows are kept');
assert_equal(['new-1', 'new-2', 'new-3', 'new-4', 'new-5', 'new-6'], array_slice(array_column(rows($UR), 'source_key'), 2), 'nothing was lost from the rewritten file');

// Duplicate transcript: the same conversation in a second project dir
$UD = uuid(45);
$first = place_fixture($UD);
$otherDir = Config::home_root() . '/.claude/projects/-home-user-copy';
mkdir($otherDir, 0700, true);
$second = $otherDir . '/' . $UD . '.jsonl';
copy($first, $second);
$r = imp($first);
assert_equal(10, $r['imported'] ?? null, 'the first copy imports');
$cursorBefore = cur($UD);
$idsBefore = array_column(rows($UD), 'id');
for ($pass = 1; $pass <= 3; $pass++) {
    assert_equal('RuntimeException', thrown(static fn () => ClaudeHistoryImporter::import_file($second)), "pass {$pass}: a copy under another path throws RuntimeException while the first still exists");
    $again = imp($first);
    assert_equal(true, $again['skipped'] ?? null, "pass {$pass}: the original is still skipped, unchanged");
}
assert_equal($cursorBefore, cur($UD), 'the cursor is unchanged by the refused copies');
assert_equal($idsBefore, array_column(rows($UD), 'id'), 'no rows added by the refused copies');
assert_equal(1, col(cur($UD), 'generation'), 'generation never advanced');
assert_equal(realpath($first), col(cur($UD), 'path'), 'the cursor still names the first file');
unlink($first);
$r = imp($second);
assert_equal(true, $r['reset'] ?? null, 'once the stored file is gone the other path resets as before');

echo "A6: invalid unicode in JSON\n";
$U6u = uuid(46);
$bad = '{"type":"user","uuid":"s1","message":{"content":"half \ud83d emoji"}}' . "\n"
    . '{"type":"user","uuid":"s2","message":{"content":"bad ' . "\xff" . ' byte ok"}}' . "\n"
    . '{"type":"user","uuid":"s3","message":{"content":"lone \udc00 low"}}' . "\n"
    . '{"type":"user","uuid":"s4","message":{"content":"pair 😀 fine"}}' . "\n"
    . '{"type":"user","uuid":"s5","message":{"content":"broken json' . "\n";
$pu = place($U6u, $bad);
$r = imp($pu);
assert_equal(5, $r['lines'] ?? null, 'five lines consumed');
assert_equal(4, $r['imported'] ?? null, 'the three malformed-unicode lines and the valid pair import; the broken JSON does not');
$ur = rows($U6u);
assert_contains('half', (string) ($ur[0]['text'] ?? ''), 'a lone high surrogate escape: text kept (half)');
assert_contains('emoji', (string) ($ur[0]['text'] ?? ''), 'a lone high surrogate escape: text kept (emoji)');
assert_equal('prompt', $ur[0]['kind'] ?? null, 'it is a prompt');
assert_contains('bad', (string) ($ur[1]['text'] ?? ''), 'a raw invalid byte inside a JSON string imports (bad)');
assert_contains('byte', (string) ($ur[1]['text'] ?? ''), 'a raw invalid byte inside a JSON string imports (byte)');
assert_true(preg_match('//u', (string) ($ur[1]['text'] ?? '')) === 1, 'the stored text is valid UTF-8');
assert_contains('lone', (string) ($ur[2]['text'] ?? ''), 'a lone low surrogate escape imports');
assert_contains("\u{1F600}", (string) ($ur[3]['text'] ?? ''), 'a valid surrogate pair decodes to the emoji');

echo "A7: command output carried in a user prompt\n";
putenv('HISTORY_TOOL_OUTPUT_MAX_CHARS=300');
$U7a = uuid(47);
$body = str_repeat('o', 1000);
$wrapped = [
    '<bash-stdout>' => '<bash-stdout>' . $body . '</bash-stdout>',
    '<bash-stderr>' => '<bash-stderr>' . $body . '</bash-stderr>',
    '<local-command-stdout>' => '<local-command-stdout>' . $body . '</local-command-stdout>',
];
$content7 = '';
$i = 0;
foreach ($wrapped as $text) {
    $content7 .= user_line('w-' . (++$i), $text);
}
$ordinary = str_repeat('o', 1030);
$content7 .= user_line('w-ord', $ordinary);
imp(place($U7a, $content7));
$w = rows($U7a);
$i = 0;
foreach ($wrapped as $tag => $text) {
    $row = $w[$i++] ?? [];
    assert_equal('prompt', $row['kind'] ?? null, "{$tag}: the kind stays prompt");
    assert_equal(mb_strlen($text), $row['full_chars'] ?? null, "{$tag}: full_chars is the original length");
    assert_equal(true, $row['trimmed'] ?? null, "{$tag}: trimmed");
    assert_equal(mb_substr($text, 0, 300) . "\n\u{2026}[trimmed: " . mb_strlen($text) . ' chars]', $row['text'] ?? null, "{$tag}: cut at the tool limit with the exact marker");
}
assert_equal(false, $w[3]['trimmed'] ?? null, 'an ordinary prompt of the same length is not trimmed');
assert_equal($ordinary, $w[3]['text'] ?? null, 'and is stored whole');
putenv('HISTORY_TOOL_OUTPUT_MAX_CHARS');

echo "A8: file mode, secure_delete, FTS repair\n";
$rootE = new_root('history-mode');
\HostAgent\Stores\SqliteDb::reset_connections_for_tests();
$modeFile = (string) getenv('HISTORY_SQLITE_FILE');
touch($modeFile);
chmod($modeFile, 0644);
guarded(static fn () => HistoryStore::count('claude', uuid(51)));
clearstatcache();
assert_equal('0600', sprintf('%04o', fileperms($modeFile) & 0777), 'a pre-created 0644 file is chmodded to 0600 on open');
$UM = uuid(52);
imp(place_fixture($UM));
chmod($modeFile, 0644);
\HostAgent\Stores\SqliteDb::reset_connections_for_tests();
guarded(static fn () => HistoryStore::count('claude', $UM));
clearstatcache();
assert_equal('0600', sprintf('%04o', fileperms($modeFile) & 0777), 'an existing populated file with group/other bits is chmodded to 0600 on reopen');
assert_equal(1, (int) guarded(static fn () => HistoryStore::db()->query('PRAGMA secure_delete')->fetchColumn()), 'PRAGMA secure_delete is on for the connection');

$triggerNames = static function (): array {
    $n = db()->query("SELECT name FROM sqlite_master WHERE type='trigger' AND name IN ('history_entries_fts_insert','history_entries_fts_delete','history_entries_fts_update') ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);

    return $n;
};
assert_equal(['history_entries_fts_delete', 'history_entries_fts_insert', 'history_entries_fts_update'], $triggerNames(), 'precondition: all three FTS triggers exist');
foreach (['history_entries_fts_insert', 'history_entries_fts_update', 'history_entries_fts_delete'] as $n => $drop) {
    db()->exec("DROP TRIGGER {$drop}");
    \HostAgent\Stores\SqliteDb::reset_connections_for_tests();
    guarded(static fn () => HistoryStore::count('claude', $UM));
    assert_equal(['history_entries_fts_delete', 'history_entries_fts_insert', 'history_entries_fts_update'], $triggerNames(), "the FTS setup is redone when {$drop} is missing");
    $UN = uuid(60 + $n);
    imp(place($UN, user_line("fts-{$n}", "zebra{$n}marker unique phrase")));
    $st = db()->prepare('SELECT COUNT(*) FROM history_fts WHERE history_fts MATCH ?');
    $st->execute(["zebra{$n}marker"]);
    assert_equal(1, (int) $st->fetchColumn(), "a row added after repairing {$drop} is searchable");
}

// ---------------------------------------------------------------- root C: aliases and copies in import_all
echo "A4: import_all de-duplicates by realpath\n";
$rootC = new_root('history-alias');
\HostAgent\Stores\SqliteDb::reset_connections_for_tests();
$real = Config::home_root() . '/.claude';
$alias = $rootC . '/alias-claude';
$UA = uuid(71);
place_fixture($UA);
symlink($real, $alias);
(new ReflectionProperty(Config::class, 'agentsConfig'))->setValue(null, ['claude' => ['profiles' => ['alias' => ['config_dir' => $alias]]]]);
assert_equal([null, 'alias'], Config::claude_profiles_to_scan(), 'precondition: the alias account is scanned as a second profile');
$res = guarded(static fn () => ClaudeHistoryImporter::import_all());
assert_equal([], $res['errors'] ?? '<missing>', 'a symlinked second config dir reports no error');
assert_equal(10, $res['imported'] ?? null, 'the file is imported once');
assert_equal(1, $res['files'] ?? null, 'and counted once');
assert_equal(1, col(cur($UA), 'generation'), 'generation stays 1');
assert_equal(10, cnt($UA), 'no duplicate rows');
assert_equal(realpath($real . '/projects/-home-user-proj/' . $UA . '.jsonl'), col(cur($UA), 'path'), 'the stored path is the real path, not the alias');
$res = guarded(static fn () => ClaudeHistoryImporter::import_all());
assert_equal([], $res['errors'] ?? '<missing>', 'a second pass is also error free');
assert_equal(1, col(cur($UA), 'generation'), 'and still generation 1');

echo "A4: import_all reports a copy under another project dir\n";
$rootD = new_root('history-copy');
\HostAgent\Stores\SqliteDb::reset_connections_for_tests();
(new ReflectionProperty(Config::class, 'agentsConfig'))->setValue(null, []);
$UC = uuid(72);
$orig = place_fixture($UC);
$copyDir = Config::home_root() . '/.claude/projects/-home-user-zzcopy';
mkdir($copyDir, 0700, true);
$copy = $copyDir . '/' . $UC . '.jsonl';
copy($orig, $copy);
$res = guarded(static fn () => ClaudeHistoryImporter::import_all());
assert_equal(10, $res['imported'] ?? null, 'the original is imported');
assert_equal([$copy], array_keys($res['errors'] ?? ['?']), 'the copy is reported under errors');
assert_equal(10, cnt($UC), 'no duplicate rows');
assert_equal(realpath($orig), col(cur($UC), 'path'), 'the cursor names the original');
assert_equal(1, col(cur($UC), 'generation'), 'generation 1');
$res = guarded(static fn () => ClaudeHistoryImporter::import_all());
assert_equal([$copy], array_keys($res['errors'] ?? ['?']), 'the copy is reported again on the next pass');
assert_equal(1, col(cur($UC), 'generation'), 'repeated passes never advance the generation');

echo "R3: tokens after a backslash escape inside a tool_result\n";
$UR3 = uuid(91);
$escTokens = ['x\\nsk-ant-api03-SECRETSECRET', 'x\\nghp_abcdefghij1234567890', 'x\\tAKIAIOSFODNN7EXAMPLE', 'x\\nsk_live_abcdefghij123456', 'x\\nglpat-abcdefghij1234567890', 'x\\nxoxb-1234-abcd', 'x\\rgithub_pat_abcdefghij12'];
$content = '';
foreach ($escTokens as $n => $tok) {
    $content .= jl(['type' => 'user', 'uuid' => "esc-{$n}", 'message' => ['role' => 'user', 'content' => [['type' => 'tool_result', 'tool_use_id' => "tu-e{$n}", 'content' => '{"stdout":"' . $tok . '"}']]]]);
}
imp(place($UR3, $content));
$stored = implode("\n", array_column(rows($UR3), 'text'));
assert_equal(7, cnt($UR3), 'seven tool outputs stored');
foreach (['SECRETSECRET', 'abcdefghij1234567890', 'AKIAIOSFODNN7EXAMPLE', 'abcdefghij123456', '1234-abcd', 'abcdefghij12'] as $needle) {
    assert_true(!str_contains($stored, $needle), "'{$needle}' is not in the stored tool_result text");
    assert_true(!str_contains(db_bytes(), $needle), "'{$needle}' is not in the database file");
}

echo "R8: an older cursor table without tail_hash\n";
$rootOld = new_root('history-oldshape');
\HostAgent\Stores\SqliteDb::reset_connections_for_tests();
$UO1 = uuid(92);
imp(place($UO1, user_line('o-1', 'before the upgrade')));
$oldDb = db();
$oldDb->exec('CREATE TABLE history_cursors_old (agent TEXT NOT NULL, conversation_id TEXT NOT NULL, path TEXT NOT NULL, profile TEXT, inode INTEGER NOT NULL, "offset" INTEGER NOT NULL, line INTEGER NOT NULL, generation INTEGER NOT NULL, size INTEGER NOT NULL, mtime INTEGER NOT NULL, updated_at INTEGER NOT NULL, PRIMARY KEY (agent, conversation_id))');
$oldDb->exec('INSERT INTO history_cursors_old SELECT agent, conversation_id, path, profile, inode, "offset", line, generation, size, mtime, updated_at FROM history_cursors');
$oldDb->exec('DROP TABLE history_cursors');
$oldDb->exec('ALTER TABLE history_cursors_old RENAME TO history_cursors');
$oldDb = null;
$hasTail = static fn (): bool => in_array('tail_hash', array_column(db()->query('PRAGMA table_info(history_cursors)')->fetchAll(PDO::FETCH_ASSOC), 'name'), true);
assert_equal(false, $hasTail(), 'precondition: the cursor table lacks tail_hash');
\HostAgent\Stores\SqliteDb::reset_connections_for_tests();
$UO2 = uuid(93);
$r = imp(place($UO2, user_line('o-2', 'after the upgrade')));
assert_equal(1, $r['imported'] ?? null, 'an import works against the older shape');
assert_equal(true, $hasTail(), 'the cursor table gained tail_hash');
assert_true(array_key_exists('tail_hash', (array) cur($UO2)), 'the new cursor has tail_hash');
$r = imp(project_dir() . '/' . $UO1 . '.jsonl');
assert_true(!isset($r['<error>']), 'the conversation imported before the upgrade still imports');
assert_equal(1, cnt($UO1), 'and its old row is kept without a duplicate');

// ---------------------------------------------------------------- root B
echo "Second profile, import_conversation and import_all\n";
$root = new_root('history-import-all');
$workDir = $root . '/work-claude';
(new ReflectionProperty(Config::class, 'agentsConfig'))->setValue(null, ['claude' => ['profiles' => ['work' => ['config_dir' => $workDir]]]]);
assert_equal([null, 'work'], Config::claude_profiles_to_scan(), 'precondition: two Claude accounts are scanned');

$empty = guarded(static fn () => ClaudeHistoryImporter::import_all());
assert_equal(['errors' => [], 'files' => 0, 'imported' => 0, 'skipped' => 0], is_array($empty) && !isset($empty['<error>']) ? (static function (array $a): array { ksort($a); return $a; })($empty) : $empty, 'import_all with no transcripts reports zeros and no errors');

$A = uuid(21);
$B = uuid(22);
$pa = place_fixture($A);
$pb = place_fixture($B, $workDir);
file_put_contents(project_dir() . '/notes.jsonl', user_line('nn', 'not a conversation'));
file_put_contents(project_dir() . '/' . uuid(23) . '.json', user_line('nn', 'wrong extension'));
$subDir = project_dir() . '/' . $A . '/subagents';
mkdir($subDir, 0700, true);
file_put_contents($subDir . '/' . uuid(24) . '.jsonl', user_line('sub', 'subagent line'));

assert_equal(null, guarded(static fn () => ClaudeHistoryImporter::import_conversation(uuid(77))), 'import_conversation of an unknown uuid is null');
assert_equal(null, guarded(static fn () => ClaudeHistoryImporter::import_conversation('not-a-uuid')), 'import_conversation of a non-UUID is null');
assert_equal(null, guarded(static fn () => ClaudeHistoryImporter::import_conversation($A, 'work')), 'the work profile does not see a default-account transcript');

$r = guarded(static fn () => ClaudeHistoryImporter::import_conversation($B, 'work'));
assert_true(is_array($r) && ($r['imported'] ?? null) === 10, 'import_conversation with a profile imports from that account');
assert_equal('work', cur($B)['profile'] ?? null, 'the cursor records the profile name');
assert_equal($pb, cur($B)['path'] ?? null, 'the cursor path is inside the work config dir');

$C = uuid(25);
$pc = place_fixture($C, $workDir);
$r = guarded(static fn () => ClaudeHistoryImporter::import_conversation($C));
assert_true(is_array($r) && ($r['conversation_id'] ?? null) === $C && ($r['imported'] ?? null) === 10, 'with no profile the first hit across the scanned accounts is used');
assert_equal('work', cur($C)['profile'] ?? null, 'the profile found by the scan is recorded');

$r = guarded(static fn () => ClaudeHistoryImporter::import_conversation($A));
assert_true(is_array($r) && ($r['imported'] ?? null) === 10, 'a default-account conversation imports with no profile');
assert_equal(null, col(cur($A), 'profile'), 'the default account is stored as a null profile');
$r = guarded(static fn () => ClaudeHistoryImporter::import_conversation($A));
assert_true(is_array($r) && ($r['skipped'] ?? null) === true, 'a second import_conversation is skipped');

// Fresh set for import_all: two good files, one bad, plus noise that must be ignored.
$D = uuid(31);
$E = uuid(32);
$pd = place_fixture($D);
$pe = place_fixture($E, $workDir);
$errors = [];
if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
    $F = uuid(33);
    $pf = place($F, user_line('bad', 'unreadable'));
    chmod($pf, 0000);
    $errors = [$pf];
}
$res = guarded(static fn () => ClaudeHistoryImporter::import_all());
$res = is_array($res) ? $res : [];
$expectFiles = 5 + count($errors);
assert_equal($expectFiles, $res['files'] ?? null, 'files counts every UUID-named transcript examined across both accounts (non-UUID, wrong extension and subagent files ignored)');
assert_equal(20, $res['imported'] ?? null, 'imported sums the new rows (D and E only; A, B, C were already current)');
assert_equal(3, $res['skipped'] ?? null, 'skipped counts the unchanged files');
assert_equal($errors, array_keys($res['errors'] ?? ['?']), 'only the unreadable file is recorded under errors, keyed by path');
foreach ($res['errors'] ?? [] as $message) {
    assert_true(is_string($message) && $message !== '', 'the error message is a non-empty string');
}
assert_equal(10, cnt($D), 'a good file is imported despite the failing one');
assert_equal(10, cnt($E), 'the work-account file is imported too');
assert_equal(0, cnt('nn'), 'the non-UUID file left nothing');
assert_equal(0, count(rows(uuid(24))), 'a subagent file left nothing');
assert_equal('work', cur($E)['profile'] ?? null, 'import_all records the profile of the work account');
assert_equal(null, col(cur($D), 'profile'), 'import_all stores the default account as null');
$res2 = guarded(static fn () => ClaudeHistoryImporter::import_all());
assert_equal(0, $res2['imported'] ?? null, 'a second import_all imports nothing');
assert_equal(5, $res2['skipped'] ?? null, 'and skips every healthy file');
assert_equal($errors, array_keys($res2['errors'] ?? ['?']), 'the failing file is reported again');
$res3 = guarded(static fn () => ClaudeHistoryImporter::import_all(4096));
assert_true(is_array($res3) && ($res3['imported'] ?? -1) === 0, 'import_all accepts a maxBytes argument');
if ($errors !== []) {
    chmod($errors[0], 0600);
}

echo "6b: secrets in pretty-printed JSON output, escaped JSON in a string input and a structured env list\n";
new_root('redaction-6b');
$R6 = uuid(61);
$r6path = place($R6, (string) file_get_contents(__DIR__ . '/fixtures/claude_history_redaction_6b.jsonl'));
$r6 = imp($r6path);
assert_true(!isset($r6['<error>']) && ($r6['imported'] ?? 0) >= 3, 'the redaction fixture imports');
$r6secrets = ['Zq7mW2xR8v', 'Hj4nB6tY1u', 'Wp3kL9sD2f'];
$r6entries = rows($R6);
assert_true(count($r6entries) >= 3, 'the redaction fixture produced entries');
$r6all = '';
foreach ($r6entries as $e) {
    $r6all .= (string) ($e['text'] ?? '') . "\n" . (string) ($e['tool_input'] ?? '') . "\n";
}
$r6pdo = db();
$r6kinds = array_map(static fn (array $e): mixed => $e['kind'] ?? null, $r6entries);
assert_true(in_array('tool_output', $r6kinds, true) && in_array('tool_call', $r6kinds, true), 'the fixture yields tool_call and tool_output entries');
$r6fts = $r6pdo->prepare('SELECT COUNT(*) FROM history_fts WHERE history_fts MATCH ?');
foreach ($r6secrets as $secret) {
    assert_true(!str_contains($r6all, $secret), "6b '{$secret}' is in no entry text or tool input");
    assert_true(!str_contains(db_bytes(), $secret), "6b '{$secret}' is not in the database file");
    $r6fts->execute([$secret]);
    assert_equal(0, (int) $r6fts->fetchColumn(), "6b FTS has no match for '{$secret}'");
}
assert_true(str_contains($r6all, '[redacted]'), '6b a redaction marker is stored');
assert_true(str_contains($r6all, 'LOG_LEVEL') && str_contains($r6all, 'debug'), '6b an ordinary env entry keeps its value');
