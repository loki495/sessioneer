<?php

declare(strict_types=1);

/**
 * HostAgent\History\CodexHistoryImporter (history store step 7).
 *
 * Groups, each against isolated HOME_ROOT / HISTORY_SQLITE_FILE roots and the
 * hand-built tests/fixtures/codex_history_basic.jsonl (25 lines, 11 entries):
 *  - Import of the fixture: result shape, one row per produced entry with the
 *    right kind/role/tool fields/source_key/seq/position/at, and every line
 *    type that must produce no row (session_meta, turn_context, event_msg,
 *    world_state, token_usage_record, reasoning, developer, empty, undecodable).
 *  - Tool calls and outputs: function_call, custom_tool_call, string and array
 *    output shapes, call ids, no tool name on outputs.
 *  - Redaction: secrets in prompts, replies, tool call arguments and tool
 *    outputs never reach the database file bytes.
 *  - Cursor: shape, unchanged file skipped, appended lines incremental, a
 *    partial trailing line waits, maxBytes and a huge single line still
 *    progress, HISTORY_IMPORT_MAX_BYTES is honoured.
 *  - Trimming: exact marker, text limit versus tool limit (HISTORY_TOOL_OUTPUT_MAX_CHARS).
 *  - Reset: truncation, inode change, same-inode rewrite, path change, emptied
 *    file; old rows kept, keyed entries do not duplicate.
 *  - Failure: bad names, missing and unreadable files throw and write
 *    nothing; a duplicate live path is refused; a failing insert rolls back.
 *  - File names and thread ids: ids that are not UUIDs, archived sessions.
 *  - import_conversation() and import_all() (isolation of errors, symlinks).
 *
 * No tmux, no codex, no network, no real ~/.codex or history file.
 */

require __DIR__ . '/lib/session_state.php';

use HostAgent\History\CodexHistoryImporter;
use HostAgent\History\HistoryStore;
use HostAgent\Services\Config;
use HostAgent\Services\TranscriptRedactor;

putenv('SESSIONEER_DEBUG');
putenv('HISTORY_TOOL_OUTPUT_MAX_CHARS');
putenv('HISTORY_IMPORT_MAX_BYTES');
ini_set('error_log', sys_get_temp_dir() . '/sessioneer-history-codex-test-' . getmypid() . '.log');

const FIXTURE = __DIR__ . '/fixtures/codex_history_basic.jsonl';
$SECRETS = ['sk-ant-api03-ABCDEF', 'ghp_abcdefghij', 'hunter2pass', 's3cr3tvalue', 'supersecretvalue123', 'MIIBOgIBAAJBAKj34', 'abc.def.ghi', 'ARGSECRET99'];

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

function tid(int $n): string
{
    return sprintf('%08x-1111-7222-8333-%012x', $n, $n);
}

function rollout_name(string $id, string $stamp = '2026-09-10T01-19-18'): string
{
    return 'rollout-' . $stamp . '-' . $id . '.jsonl';
}

function sessions_dir(string $day = '2026/09/10'): string
{
    $dir = Config::home_root() . '/.codex/sessions/' . $day;
    if (!is_dir($dir)) {
        mkdir($dir, 0700, true);
    }

    return $dir;
}

function archived_dir(): string
{
    $dir = Config::home_root() . '/.codex/archived_sessions';
    if (!is_dir($dir)) {
        mkdir($dir, 0700, true);
    }

    return $dir;
}

function place(string $id, string $content, ?string $dir = null, string $stamp = '2026-09-10T01-19-18'): string
{
    $path = ($dir ?? sessions_dir()) . '/' . rollout_name($id, $stamp);
    file_put_contents($path, $content);

    return $path;
}

function place_fixture(string $id, ?string $dir = null): string
{
    return place($id, (string) file_get_contents(FIXTURE), $dir);
}

/** @return array<string, mixed> the importer result, or ['<error>' => ...] */
function imp(string $path, ?int $maxBytes = null): array
{
    $r = guarded(static fn () => CodexHistoryImporter::import_file($path, $maxBytes));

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
function rows(string $id, string $agent = 'codex'): array
{
    $r = guarded(static fn () => HistoryStore::entries($agent, $id, 5000));

    return isset($r['<error>']) ? [['<error>' => $r['<error>']]] : $r;
}

function cnt(string $id): mixed
{
    return guarded(static fn () => HistoryStore::count('codex', $id));
}

function cur(string $id): mixed
{
    return guarded(static fn () => HistoryStore::cursor('codex', $id));
}

function jl(array $line): string
{
    return json_encode($line, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
}

function item(array $payload, ?string $ts = '2026-09-10T01:19:40.000Z'): string
{
    return jl(['timestamp' => $ts, 'type' => 'response_item', 'payload' => $payload]);
}

function user_line(string $id, string $text, ?string $ts = '2026-09-10T01:19:40.000Z'): string
{
    return item(['type' => 'message', 'id' => $id, 'role' => 'user', 'content' => [['type' => 'input_text', 'text' => $text]]], $ts);
}

function assistant_line(string $id, string $text): string
{
    return item(['type' => 'message', 'id' => $id, 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => $text]]]);
}

function call_line(string $name, string $arguments, string $callId, string $type = 'function_call'): string
{
    $key = $type === 'function_call' ? 'arguments' : 'input';

    return item(['type' => $type, 'name' => $name, $key => $arguments, 'call_id' => $callId]);
}

function output_line(mixed $output, string $callId, string $type = 'function_call_output'): string
{
    return item(['type' => $type, 'call_id' => $callId, 'output' => $output]);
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

/** A line of exactly 300 bytes carrying one user prompt. */
function line_of_300(string $id): string
{
    $base = user_line($id, '');
    $pad = 300 - strlen($base);

    return user_line($id, str_repeat('p', $pad));
}

// ---------------------------------------------------------------- root A
$root = new_root('history-codex');
$T1 = tid(1);
$path1 = place_fixture($T1);
$fileSize = (int) filesize($path1);

echo "Import of the fixture rollout\n";
$r = imp($path1);
assert_equal(['conversation_id', 'generation', 'imported', 'lines', 'more', 'offset', 'reset', 'skipped'], (static function (array $r): array { $k = array_keys($r); sort($k); return $k; })($r), 'result has exactly the contract keys');
assert_equal($T1, $r['conversation_id'] ?? null, 'conversation_id is the thread id from the file name');
assert_equal(11, $r['imported'] ?? null, 'eleven entries imported');
assert_equal(25, $r['lines'] ?? null, 'twenty-five complete lines consumed (skipped, blank and undecodable ones count)');
assert_equal($fileSize, $r['offset'] ?? null, 'offset is the end of the file');
assert_equal(1, $r['generation'] ?? null, 'first import is generation 1');
assert_equal(false, $r['reset'] ?? null, 'first import is not a reset');
assert_equal(false, $r['more'] ?? null, 'nothing left');
assert_equal(false, $r['skipped'] ?? null, 'not skipped');

$entries = rows($T1);
assert_equal(11, count($entries), 'eleven stored rows');
assert_equal(11, cnt($T1), 'HistoryStore::count agrees');
assert_equal(
    [
        ['prompt', 'user', null, null, 'msg-user-1', 0, 5],
        ['tool_call', 'assistant', 'exec_command', 'call_a', 'g1:l8', 0, 8],
        ['tool_output', 'user', null, 'call_a', 'g1:l9', 0, 9],
        ['tool_call', 'assistant', 'shell', 'call_b', 'fc_b', 0, 10],
        ['tool_output', 'user', null, 'call_b', 'g1:l11', 0, 11],
        ['tool_call', 'assistant', 'apply_patch', 'call_c', 'g1:l12', 0, 12],
        ['tool_output', 'user', null, 'call_c', 'g1:l13', 0, 13],
        ['reply', 'assistant', null, null, 'msg-asst-1', 0, 15],
        ['prompt', 'user', null, null, 'g1:l19', 0, 19],
        ['tool_call', 'assistant', 'apply_patch', 'call_d', 'g1:l24', 0, 24],
        ['tool_output', 'user', null, 'call_d', 'g1:l25', 0, 25],
    ],
    array_map('slim', $entries),
    'kinds, roles, tool fields, source keys (payload id or g{generation}:l{line}), seq and position per row, in id order'
);
$ids = array_column($entries, 'id');
$sorted = $ids;
sort($sorted);
assert_equal($sorted, $ids, 'rows come back in id order');
assert_equal(['codex'], array_values(array_unique(array_column($entries, 'agent'))), 'agent is codex');
assert_equal([$T1], array_values(array_unique(array_column($entries, 'conversation_id'))), 'conversation_id on every row');
assert_equal([1], array_values(array_unique(array_column($entries, 'generation'))), 'generation 1 on every row');
assert_equal(strtotime('2026-09-10T01:19:15.500Z'), $entries[0]['at'] ?? '?', 'at is the ISO timestamp as unix seconds');
assert_equal(strtotime('2026-09-10T01:19:18.000Z'), $entries[1]['at'] ?? '?', 'at of a tool call');
assert_equal(null, col($entries[8] ?? null, 'at'), 'a line without a timestamp has at null');
assert_equal(null, col($entries[0] ?? null, 'tool_name'), 'tool_name is null for a prompt');
assert_equal('Please deploy with [redacted] now', $entries[0]['text'] ?? null, 'prompt text is redacted');
assert_equal(mb_strlen('Please deploy with sk-ant-api03-ABCDEF1234567890abcdef now'), $entries[0]['full_chars'] ?? null, 'full_chars is the original length');
assert_equal(false, $entries[0]['trimmed'] ?? null, 'trimmed is a false bool');
assert_true(is_int($entries[0]['id'] ?? null) && is_int($entries[0]['seq'] ?? null) && is_int($entries[0]['position'] ?? null) && is_int($entries[0]['generation'] ?? null) && is_int($entries[0]['full_chars'] ?? null), 'integer columns are ints');
assert_true(is_int($entries[0]['imported_at'] ?? null) && abs(($entries[0]['imported_at'] ?? 0) - time()) < 60, 'imported_at is the import time');
$reply = (string) ($entries[7]['text'] ?? '');
assert_true(str_starts_with($reply, 'Deployed. The token '), 'reply text keeps its first output_text block');
assert_true(str_ends_with($reply, " is in use\nsecond block"), 'output_text blocks are joined with a newline');
assert_contains('[redacted]', $reply, 'reply text is redacted');
assert_equal('second prompt', $entries[8]['text'] ?? null, 'a string content message is imported as text');
$all = implode("\n", array_column($entries, 'text'));
foreach (['developer message must not import', 'event user duplicate', 'event agent duplicate', 'hidden reasoning', 'opaque', 'fixture instructions', 'turn context must not import', 'world state must not import', 'usage record must not import', 'cut off'] as $absent) {
    assert_true(!str_contains($all, $absent), "'{$absent}' is not stored");
}

echo "Tool calls and outputs\n";
$out = "API_KEY=supersecretvalue123\n-----BEGIN RSA PRIVATE KEY-----\nMIIBOgIBAAJBAKj34GkxFhD90vcNLYLInFEX6Ppy1tPf9Cnzj4p4WGeKLs1Pt8Qu\n-----END RSA PRIVATE KEY-----\ndone";
$args = (string) ($entries[1]['text'] ?? '');
assert_contains('deploy --env prod', $args, 'function_call text is the arguments string; an ordinary value is kept');
assert_contains('[redacted]', $args, 'function_call arguments carry the redaction marker');
assert_equal('ls -la', $entries[3]['text'] ?? null, 'function_call arguments need not be JSON');
assert_equal("*** Begin Patch\n*** Add File: x.txt\n+hello\n*** End Patch", $entries[5]['text'] ?? null, 'custom_tool_call text is its input string');
assert_equal(TranscriptRedactor::redact($out), $entries[2]['text'] ?? null, 'function_call_output string is the redacted output');
assert_equal(mb_strlen($out), $entries[2]['full_chars'] ?? null, 'function_call_output full_chars is the original length');
assert_equal("line one\nline two", $entries[4]['text'] ?? null, 'an array output of input_text blocks is joined with a newline');
assert_contains('Done', (string) ($entries[6]['text'] ?? ''), 'custom_tool_call_output string is imported');
assert_contains('first part', (string) ($entries[10]['text'] ?? ''), 'custom_tool_call_output array output is flattened');
assert_equal(null, col($entries[2] ?? null, 'tool_name'), 'tool_name is null on a function_call_output');
assert_equal(null, col($entries[6] ?? null, 'tool_name'), 'tool_name is null on a custom_tool_call_output');

echo "Secrets never reach the database\n";
foreach ($SECRETS as $secret) {
    assert_true(!str_contains($all, $secret), "'{$secret}' is not in any stored text");
    assert_true(!str_contains(db_bytes(), $secret), "'{$secret}' is not in the database file");
}
$secretFile = new_root('history-codex-secrets');
\HostAgent\Stores\SqliteDb::reset_connections_for_tests();
$TS = tid(80);
imp(place($TS,
    user_line('sec-1', 'my key is sk-ant-api03-ABCDEF1234567890abcdef')
    . assistant_line('sec-2', 'token ghp_abcdefghij1234567890 here')
    . call_line('exec_command', '{"api_key":"s3cr3tvalue","note":"password=hunter2pass"}', 'sc1')
    . output_line("API_KEY=supersecretvalue123\n-----BEGIN RSA PRIVATE KEY-----\nMIIBOgIBAAJBAKj34GkxFhD90vcNLYLInFEX6Ppy1tPf9Cnzj4p4WGeKLs1Pt8Qu\n-----END RSA PRIVATE KEY-----", 'sc1')
    . call_line('apply_patch', "x\ncurl -H 'Authorization: Bearer abc.def.ghi'", 'sc2', 'custom_tool_call')
    . output_line([['type' => 'input_text', 'text' => 'password=hunter2pass']], 'sc2', 'custom_tool_call_output')));
$secretRows = rows($TS);
assert_equal(6, count($secretRows), 'six secret-bearing entries imported');
$secretText = implode("\n", array_column($secretRows, 'text'));
foreach ($SECRETS as $secret) {
    if ($secret === 'ARGSECRET99') {
        continue;
    }
    assert_true(!str_contains($secretText, $secret), "'{$secret}' is not in the stored text of any of the four places");
    assert_true(!str_contains(db_bytes(), $secret), "'{$secret}' is not in the database file of any of the four places");
}
$root = new_root('history-codex');
\HostAgent\Stores\SqliteDb::reset_connections_for_tests();
$T1 = tid(1);
$path1 = place_fixture($T1);
imp($path1);
$entries = rows($T1);
$ids = array_column($entries, 'id');

echo "Unchanged file and cursor\n";
$c = cur($T1);
assert_true(is_array($c), 'a cursor exists after the import');
$c = is_array($c) ? $c : [];
foreach (['path', 'inode', 'offset', 'line', 'generation', 'size', 'mtime', 'updated_at'] as $key) {
    assert_true(array_key_exists($key, $c), "cursor has {$key}");
}
assert_equal(realpath($path1), $c['path'] ?? null, 'cursor path is the realpath');
assert_equal(fileinode($path1), $c['inode'] ?? null, 'cursor inode');
assert_equal($fileSize, $c['offset'] ?? null, 'cursor offset is the byte offset after the last complete line');
assert_equal(25, $c['line'] ?? null, 'cursor line is the running line count');
assert_equal(1, $c['generation'] ?? null, 'cursor generation');
assert_equal($fileSize, $c['size'] ?? null, 'cursor size');
assert_equal(filemtime($path1), $c['mtime'] ?? null, 'cursor mtime');
assert_equal(null, guarded(static fn () => HistoryStore::cursor('codex', tid(99))), 'no cursor for an unknown conversation');
assert_equal(null, guarded(static fn () => HistoryStore::cursor('claude', $T1)), 'the cursor belongs to the codex agent only');

db()->exec('UPDATE history_cursors SET updated_at = 1');
$r = imp($path1);
assert_equal(true, $r['skipped'] ?? null, 'an unchanged file is skipped');
assert_equal(0, $r['imported'] ?? null, 'nothing imported on a rerun');
assert_equal(0, $r['lines'] ?? null, 'no lines consumed on a rerun');
assert_equal(1, (cur($T1)['updated_at'] ?? null), 'a skipped run leaves the cursor untouched');
assert_equal(11, cnt($T1), 'no duplicate rows after a rerun');
assert_equal($ids, array_column(rows($T1), 'id'), 'row ids are unchanged by a rerun');

echo "Appended lines\n";
file_put_contents($path1, user_line('u-0005', 'appended prompt') . assistant_line('a-0005', 'appended reply'), FILE_APPEND);
$r = imp($path1);
assert_equal(2, $r['imported'] ?? null, 'only the new lines are imported');
assert_equal(2, $r['lines'] ?? null, 'two lines consumed');
assert_equal(false, $r['reset'] ?? null, 'appending is not a reset');
assert_equal(1, $r['generation'] ?? null, 'generation unchanged');
assert_equal(13, cnt($T1), 'thirteen rows now');
$after = rows($T1);
assert_equal([26, 27], [$after[11]['position'] ?? null, $after[12]['position'] ?? null], 'positions continue from the running line count');
assert_equal(array_slice($ids, 0, 11), array_slice(array_column($after, 'id'), 0, 11), 'the old rows keep their ids');
assert_equal(27, cur($T1)['line'] ?? null, 'cursor line advanced');
assert_equal((int) filesize($path1), cur($T1)['offset'] ?? null, 'cursor offset advanced to the end');
assert_true((cur($T1)['updated_at'] ?? 0) > 1, 'the cursor updated_at moved');

echo "Partial trailing line\n";
$T2 = tid(2);
$first = user_line('p-1', 'first line') . assistant_line('p-2', 'second line');
$partialPath = place($T2, $first . '{"timestamp":"2026-09-10T01:19:41.000Z","type":"response_item","payload":{"type":"message","id":"p-3","role":"user","content":[{"type":"input_text","text":"third li');
$r = imp($partialPath);
assert_equal(2, $r['imported'] ?? null, 'only complete lines import');
assert_equal(2, $r['lines'] ?? null, 'two lines consumed');
assert_equal(strlen($first), $r['offset'] ?? null, 'offset stays at the start of the partial line');
assert_equal(strlen($first), cur($T2)['offset'] ?? null, 'the cursor offset stays at the start of the partial line');
assert_equal(false, $r['more'] ?? null, 'a partial line is not "more"');
$r = imp($partialPath);
assert_equal(0, $r['imported'] ?? null, 'nothing new until the line completes');
file_put_contents($partialPath, 'ne"}]}}' . "\n", FILE_APPEND);
$r = imp($partialPath);
assert_equal(1, $r['imported'] ?? null, 'the completed line imports');
assert_equal('third line', rows($T2)[2]['text'] ?? null, 'the whole line was read, not a fragment');
assert_equal(3, rows($T2)[2]['position'] ?? null, 'its position is 3');
$T2b = tid(22);
$noNewline = place($T2b, rtrim(user_line('n-1', 'valid json without newline')));
$r = imp($noNewline);
assert_equal(0, $r['imported'] ?? null, 'a complete JSON object without its newline still waits');
assert_equal(0, $r['offset'] ?? null, 'offset stays 0');

echo "maxBytes and huge lines\n";
$T3 = tid(3);
$content = '';
for ($i = 1; $i <= 10; $i++) {
    $content .= line_of_300(sprintf('m-%04d', $i));
}
assert_equal(3000, strlen($content), 'fixture of ten 300-byte lines');
$p3 = place($T3, $content);
$r = imp($p3, 650);
assert_equal(3, $r['lines'] ?? null, 'stops once maxBytes are consumed, after finishing the line it is in');
assert_equal(900, $r['offset'] ?? null, 'offset is at the end of the third line');
assert_equal(true, $r['more'] ?? null, 'more is true while complete data remains');
assert_equal(3, $r['imported'] ?? null, 'three rows imported');
$guard = 0;
do {
    $r = imp($p3, 650);
    $guard++;
} while (($r['more'] ?? false) === true && $guard < 20);
assert_equal(false, $r['more'] ?? null, 'repeated calls drain the file');
assert_equal(10, cnt($T3), 'every line imported exactly once across the chunks');
assert_equal(10, cur($T3)['line'] ?? null, 'cursor line is the full count');
assert_equal(3000, cur($T3)['offset'] ?? null, 'cursor offset at end of file');
assert_equal(range(1, 10), array_column(rows($T3), 'position'), 'positions are continuous across chunks');

$T4 = tid(4);
$hugeLine = user_line('h-1', str_repeat('lorem ipsum ', 3000));
$p4 = place($T4, $hugeLine . user_line('h-2', 'after the huge line'));
$r = imp($p4, 100);
assert_equal(1, $r['lines'] ?? null, 'a line larger than maxBytes is still consumed whole');
assert_equal(1, $r['imported'] ?? null, 'and its entry is stored');
assert_equal(strlen($hugeLine), $r['offset'] ?? null, 'offset is exactly the end of the huge line');
assert_equal(true, $r['more'] ?? null, 'the second line is still pending');
$r = imp($p4, 100);
assert_equal(1, $r['imported'] ?? null, 'the next call makes progress too');
assert_equal(false, $r['more'] ?? null, 'done');

$T5 = tid(5);
$content = '';
for ($i = 1; $i <= 100; $i++) {
    $content .= line_of_300(sprintf('e-%04d', $i));
}
$p5 = place($T5, $content);
putenv('HISTORY_IMPORT_MAX_BYTES=4096');
$r = imp($p5);
assert_equal(true, $r['more'] ?? null, 'HISTORY_IMPORT_MAX_BYTES bounds a call with no explicit maxBytes');
assert_true(($r['lines'] ?? 0) >= 13 && ($r['lines'] ?? 0) <= 15, 'about 4096 bytes of lines were consumed');
putenv('HISTORY_IMPORT_MAX_BYTES');
$r = imp($p5);
assert_equal(false, $r['more'] ?? null, 'the default limit takes the rest');
assert_equal(100, cnt($T5), 'all 100 lines imported once');

echo "Trimming in stored text\n";
$T6 = tid(6);
putenv('HISTORY_TOOL_OUTPUT_MAX_CHARS=300');
$bigPrompt = str_repeat('lorem ipsum ', 5000);
$p6 = place($T6, user_line('t-1', $bigPrompt)
    . assistant_line('t-2', str_repeat('r', 60000))
    . call_line('write', str_repeat('n', 1000), 'tu-1')
    . output_line(str_repeat('o', 1000), 'tu-1')
    . call_line('apply_patch', str_repeat('c', 1000), 'tu-2', 'custom_tool_call')
    . output_line(str_repeat('d', 1000), 'tu-2', 'custom_tool_call_output'));
imp($p6);
$t = rows($T6);
$mk = static fn (int $n): string => "\n\u{2026}[trimmed: {$n} chars]";
assert_equal(6, count($t), 'prompt, reply, two tool calls and two tool outputs stored');
assert_equal(mb_substr($bigPrompt, 0, 50000) . $mk(mb_strlen($bigPrompt)), $t[0]['text'] ?? null, 'a prompt is trimmed at 50000 chars with the exact marker');
assert_equal(true, $t[0]['trimmed'] ?? null, 'prompt trimmed flag');
assert_equal(60000, $t[1]['full_chars'] ?? null, 'a reply keeps its full length in full_chars');
assert_equal(str_repeat('r', 50000) . $mk(60000), $t[1]['text'] ?? null, 'a reply is also limited to 50000 chars');
assert_equal(str_repeat('n', 300) . $mk(1000), $t[2]['text'] ?? null, 'a function_call uses the tool output limit (300 here)');
assert_equal(true, $t[2]['trimmed'] ?? null, 'tool_call trimmed flag');
assert_equal(str_repeat('o', 300) . $mk(1000), $t[3]['text'] ?? null, 'a function_call_output is cut to the tool output limit with the exact marker');
assert_equal(1000, $t[3]['full_chars'] ?? null, 'tool_output full_chars');
assert_equal(true, $t[3]['trimmed'] ?? null, 'tool_output trimmed flag');
assert_equal(str_repeat('c', 300) . $mk(1000), $t[4]['text'] ?? null, 'a custom_tool_call uses the tool output limit');
assert_equal(str_repeat('d', 300) . $mk(1000), $t[5]['text'] ?? null, 'a custom_tool_call_output uses the tool output limit');
putenv('HISTORY_TOOL_OUTPUT_MAX_CHARS');
$T6b = tid(66);
imp(place($T6b, output_line(str_repeat('o', 3999), 'x-1') . call_line('shell', str_repeat('a', 3999), 'x-2')));
assert_equal([false, false], array_column(rows($T6b), 'trimmed'), 'under the default 4000 limit nothing is trimmed');
$T6c = tid(67);
imp(place($T6c, output_line(str_repeat('o', 4001), 'x-3') . call_line('shell', str_repeat('a', 4001), 'x-4') . assistant_line('x-5', str_repeat('r', 4001))));
assert_equal([true, true, false], array_column(rows($T6c), 'trimmed'), 'the default tool limit is 4000 for tool kinds, while a reply of that length is not trimmed');

echo "Secrets straddling the limit\n";
$T7 = tid(7);
imp(place($T7,
    user_line('s-1', str_repeat('x', 49990) . ' sk-ant-api03-STRADDLESECRETSECRET tail')
    . output_line(str_repeat('y', 3990) . ' ghp_STRADDLETOKEN123456789 tail', 's-2')
    . call_line('edit', str_repeat('z', 3990) . ' DB_PASSWORD=hunter2hunter2 tail', 's-3')));
$bytes = db_bytes();
foreach (['STRADDLESECRET', 'sk-ant-api03', 'STRADDLETOKEN', 'hunter2hunter2'] as $needle) {
    assert_true(!str_contains($bytes, $needle), "'{$needle}' never reaches the database file");
}

echo "Reset: truncation, rewrite, path change\n";
$T9 = tid(9);
$p9 = place_fixture($T9);
imp($p9);
$ids9 = array_column(rows($T9), 'id');
assert_equal(11, count($ids9), 'fixture imported');
$lines = file($p9);
file_put_contents($p9, implode('', array_slice($lines, 0, 5)));
$r = imp($p9);
assert_equal(true, $r['reset'] ?? null, 'a file smaller than the stored offset resets');
assert_equal(2, $r['generation'] ?? null, 'generation increments');
assert_equal(5, $r['lines'] ?? null, 'the reset import counts lines from zero');
assert_equal(strlen(implode('', array_slice($lines, 0, 5))), $r['offset'] ?? null, 'result offset is the end of the truncated file');
assert_equal(0, $r['imported'] ?? null, 'the same payload ids after a reset add nothing');
assert_equal(11, cnt($T9), 'the old rows are kept');
assert_equal($ids9, array_column(rows($T9), 'id'), 'and are untouched');
assert_equal(2, cur($T9)['generation'] ?? null, 'cursor generation is 2');
assert_equal(5, cur($T9)['line'] ?? null, 'cursor line restarted');
assert_equal(strlen(implode('', array_slice($lines, 0, 5))), cur($T9)['offset'] ?? null, 'cursor offset restarted');

$tmp = $p9 . '.tmp';
file_put_contents($tmp, user_line('rw-1', 'rewritten prompt one') . assistant_line('rw-2', 'rewritten reply two'));
$oldInode = fileinode($p9);
rename($tmp, $p9);
clearstatcache();
assert_true(fileinode($p9) !== $oldInode, 'the rewrite changed the inode (test precondition)');
$r = imp($p9);
assert_equal(true, $r['reset'] ?? null, 'an inode change resets');
assert_equal(3, $r['generation'] ?? null, 'generation 3');
assert_equal(2, $r['imported'] ?? null, 'the new rows are added');
assert_equal(13, cnt($T9), 'old rows kept and new ones added');
$new = array_slice(rows($T9), 11);
assert_equal([3, 3], array_column($new, 'generation'), 'new rows carry the new generation');
assert_equal([1, 2], array_column($new, 'position'), 'positions restart within the new generation');

$T9b = tid(10);
$p9b = place_fixture($T9b);
imp($p9b);
$moved = sessions_dir('2026/09/11');
$movedPath = $moved . '/' . basename($p9b);
rename($p9b, $movedPath);
$r = imp($movedPath);
assert_equal(true, $r['reset'] ?? null, 'a different path resets');
assert_equal(2, $r['generation'] ?? null, 'generation 2');
assert_equal(8, $r['imported'] ?? null, 'entries with a payload id dedupe; the eight without one get new generation-keyed rows');
assert_equal(19, cnt($T9b), 'the old rows were kept');
assert_equal($movedPath, cur($T9b)['path'] ?? null, 'the cursor follows the new path');
assert_true(in_array('g2:l8', array_column(rows($T9b), 'source_key'), true), 'the generated key carries the generation and line');

echo "Reset keeps old rows when the same file is re-imported from nothing\n";
$T9c = tid(11);
$p9c = place_fixture($T9c);
imp($p9c);
file_put_contents($p9c, '');
$r = imp($p9c);
assert_equal(true, $r['reset'] ?? null, 'an emptied file resets');
assert_equal(0, $r['imported'] ?? null, 'nothing to import');
assert_equal(11, cnt($T9c), 'the old rows are kept');
file_put_contents($p9c, (string) file_get_contents(FIXTURE));
$r = imp($p9c);
assert_equal(8, $r['imported'] ?? null, 'the fixture again: keyed entries dedupe, only the generated keys add rows under the new generation');
assert_equal(19, cnt($T9c), 'eleven original rows plus eight generation-keyed rows');

// Same inode rewritten LARGER with different content: the tail hash notices.
$TR = tid(44);
$pr = place($TR, user_line('old-1', 'old content one') . user_line('old-2', 'old content two'));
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
assert_equal(8, cnt($TR), 'the old rows are kept');
assert_equal(['new-1', 'new-2', 'new-3', 'new-4', 'new-5', 'new-6'], array_slice(array_column(rows($TR), 'source_key'), 2), 'nothing was lost from the rewritten file');

// Same size, different mtime, same bytes: neither skipped nor reset.
$TT = tid(41);
$pt = place_fixture($TT);
imp($pt);
$mt = (int) filemtime($pt);
touch($pt, $mt + 100);
clearstatcache();
$r = imp($pt);
assert_equal(false, $r['skipped'] ?? null, 'same size but a different mtime is not the skip fast path');
assert_equal(false, $r['reset'] ?? null, 'and not a reset either when the bytes still match');
assert_equal(0, $r['imported'] ?? null, 'nothing new imported');
assert_equal(11, cnt($TT), 'rows unchanged');

echo "Duplicate live path\n";
$TD = tid(45);
$first = place_fixture($TD);
$second = place($TD, (string) file_get_contents(FIXTURE), sessions_dir('2026/09/12'), '2026-09-12T08-00-00');
$r = imp($first);
assert_equal(11, $r['imported'] ?? null, 'the first copy imports');
$cursorBefore = cur($TD);
$idsBefore = array_column(rows($TD), 'id');
for ($pass = 1; $pass <= 3; $pass++) {
    assert_equal('RuntimeException', thrown(static fn () => CodexHistoryImporter::import_file($second)), "pass {$pass}: a copy under another path throws RuntimeException while the first still exists");
    $again = imp($first);
    assert_equal(true, $again['skipped'] ?? null, "pass {$pass}: the original is still skipped, unchanged");
}
assert_equal($cursorBefore, cur($TD), 'the cursor is unchanged by the refused copies');
assert_equal($idsBefore, array_column(rows($TD), 'id'), 'no rows added by the refused copies');
assert_equal(1, col(cur($TD), 'generation'), 'generation never advanced');
assert_equal(realpath($first), col(cur($TD), 'path'), 'the cursor still names the first file');
unlink($first);
$r = imp($second);
assert_equal(true, $r['reset'] ?? null, 'once the stored file is gone the other path resets as before');

echo "Failures write nothing\n";
assert_equal('RuntimeException', thrown(static fn () => CodexHistoryImporter::import_file($root . '/nowhere/' . rollout_name(tid(12)))), 'a missing file throws RuntimeException');
assert_equal(null, cur(tid(12)), 'no cursor after a missing file');
assert_equal(0, cnt(tid(12)), 'no rows after a missing file');
$badNames = [
    'not-a-rollout.jsonl',
    'rollout-abc.jsonl',
    'rollout-2026-09-10T01-19-18-.jsonl',
    'rollout-2026-09-10T01-19-18-a b.jsonl',
    'rollout-2026-09-10T01-19-18-a$b.jsonl',
    'session-2026-09-10T01-19-18-' . tid(13) . '.jsonl',
    rollout_name(tid(13)) . '.txt',
    'rollout-2026-09-10T01-19-18-' . tid(13) . '.json',
];
foreach ($badNames as $name) {
    $bad = sessions_dir() . '/' . $name;
    file_put_contents($bad, user_line('z-1', 'ignored'));
    assert_equal('InvalidArgumentException', thrown(static fn () => CodexHistoryImporter::import_file($bad)), "'{$name}' is refused with InvalidArgumentException");
}
assert_equal(0, cnt(tid(13)), 'nothing stored for the refused names');
assert_equal(0, (int) db()->query("SELECT COUNT(*) FROM history_entries WHERE conversation_id IN ('not-a-rollout', 'abc', '')")->fetchColumn(), 'no rows under a made-up conversation id');
if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
    $locked = place(tid(14), user_line('l-1', 'locked'));
    chmod($locked, 0000);
    assert_equal('RuntimeException', thrown(static fn () => CodexHistoryImporter::import_file($locked)), 'an unreadable file throws RuntimeException');
    assert_equal(0, cnt(tid(14)), 'nothing stored for an unreadable file');
    assert_equal(null, cur(tid(14)), 'no cursor for an unreadable file');
    chmod($locked, 0600);
}

echo "Transaction rollback\n";
$T15 = tid(15);
$p15 = place_fixture($T15);
db()->exec("CREATE TRIGGER fail_tool_output BEFORE INSERT ON history_entries WHEN NEW.kind = 'tool_output' BEGIN SELECT RAISE(ABORT, 'forced failure'); END");
assert_contains('forced failure', thrown_message(static fn () => CodexHistoryImporter::import_file($p15)), 'the original exception reaches the caller');
assert_equal(0, cnt($T15), 'a first import that fails leaves no entries (earlier rows rolled back)');
assert_equal(null, cur($T15), 'and no cursor');
db()->exec('DROP TRIGGER fail_tool_output');
$r = imp($p15);
assert_equal(11, $r['imported'] ?? null, 'after the fault is gone the import succeeds in full');
$beforeCursor = cur($T15);
$beforeIds = array_column(rows($T15), 'id');
file_put_contents($p15, user_line('f-1', 'new prompt') . output_line('output', 'tu-f'), FILE_APPEND);
db()->exec("CREATE TRIGGER fail_tool_output BEFORE INSERT ON history_entries WHEN NEW.kind = 'tool_output' BEGIN SELECT RAISE(ABORT, 'forced failure'); END");
assert_true(thrown(static fn () => CodexHistoryImporter::import_file($p15)) !== 'none', 'an incremental failure rethrows');
assert_equal($beforeIds, array_column(rows($T15), 'id'), 'the entries are unchanged after a failed incremental import');
assert_equal($beforeCursor, cur($T15), 'the cursor is unchanged after a failed incremental import');
db()->exec('DROP TRIGGER fail_tool_output');
$r = imp($p15);
assert_equal(2, $r['imported'] ?? null, 'the retry imports the pending lines');
assert_equal(13, cnt($T15), 'thirteen rows after the retry');

echo "Thread ids that are not UUIDs, other lines\n";
$TN = 'thread_abc-9';
$pn = place($TN, user_line('n-1', 'custom id prompt'), null, '2026-01-02T03-04-05');
$r = imp($pn);
assert_equal($TN, $r['conversation_id'] ?? null, 'the id is everything after the timestamp, [A-Za-z0-9_-]+');
assert_equal(1, cnt($TN), 'stored under that id');
$TO = tid(16);
$po = place($TO,
    jl(['timestamp' => '2026-09-10T01:19:40.000Z', 'type' => 'event_msg', 'payload' => ['type' => 'user_message', 'message' => 'event only']])
    . item(['type' => 'web_search_call', 'action' => ['type' => 'search', 'query' => 'unrelated']])
    . item(['type' => 'message', 'role' => 'user', 'content' => 'with no id'])
    . "[1,2,3]\n"
    . "42\n"
    . "\n");
$r = imp($po);
assert_equal(6, $r['lines'] ?? null, 'every complete line counts, skipped or not');
assert_equal(1, $r['imported'] ?? null, 'only the user message produced a row');
assert_equal('with no id', rows($TO)[0]['text'] ?? null, 'a message with no payload id is imported');
assert_equal('g1:l3', rows($TO)[0]['source_key'] ?? null, 'and keyed by generation and line');

echo "import_conversation\n";
$rootB = new_root('history-codex-all');
\HostAgent\Stores\SqliteDb::reset_connections_for_tests();
$A = tid(21);
$B = tid(22);
$pa = place_fixture($A);
$pb = place_fixture($B, archived_dir());
assert_equal(null, guarded(static fn () => CodexHistoryImporter::import_conversation(tid(77))), 'import_conversation of an unknown id is null');
foreach (['', '../etc/passwd', 'a b', 'a/b', 'x*y', 'id?', '..'] as $badId) {
    assert_equal(null, guarded(static fn () => CodexHistoryImporter::import_conversation($badId)), "import_conversation of '{$badId}' is null");
}
$r = guarded(static fn () => CodexHistoryImporter::import_conversation($A));
assert_true(is_array($r) && ($r['conversation_id'] ?? null) === $A && ($r['imported'] ?? null) === 11, 'import_conversation finds a session under sessions/Y/M/D');
assert_equal($pa, cur($A)['path'] ?? null, 'the cursor path is the sessions file');
$r = guarded(static fn () => CodexHistoryImporter::import_conversation($B));
assert_true(is_array($r) && ($r['conversation_id'] ?? null) === $B && ($r['imported'] ?? null) === 11, 'import_conversation finds an archived session');
assert_equal($pb, cur($B)['path'] ?? null, 'the cursor path is the archived file');
$r = guarded(static fn () => CodexHistoryImporter::import_conversation($A, 4096));
assert_true(is_array($r) && ($r['skipped'] ?? null) === true, 'a second import_conversation is skipped, and accepts a maxBytes argument');
$TC = 'custom_id-7';
place($TC, user_line('c-1', 'custom id by conversation'));
$r = guarded(static fn () => CodexHistoryImporter::import_conversation($TC));
assert_true(is_array($r) && ($r['imported'] ?? null) === 1, 'import_conversation works for an id that is not a UUID');

echo "import_all\n";
$D = tid(31);
$E = tid(32);
$pd = place_fixture($D, sessions_dir('2026/10/01'));
$pe = place_fixture($E, archived_dir());
file_put_contents(sessions_dir() . '/notes.jsonl', user_line('nn', 'not a rollout'));
file_put_contents(sessions_dir() . '/' . rollout_name(tid(23)) . '.bak', user_line('nn', 'wrong extension'));
file_put_contents(sessions_dir() . '/' . 'rollout-no-timestamp.json', user_line('nn', 'wrong extension two'));
mkdir(Config::home_root() . '/.codex/sessions/2026/shallow', 0700, true);
file_put_contents(Config::home_root() . '/.codex/sessions/2026/shallow/' . rollout_name(tid(24)), user_line('nn', 'too shallow for sessions/*/*/*'));
$errors = [];
$extra = 0;
if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
    $F = tid(33);
    $pf = place($F, user_line('bad', 'unreadable'), sessions_dir('2026/10/02'));
    chmod($pf, 0000);
    $errors = [$pf];
    $extra = 1;
}
// A second path to the same directory is the same file: imported once.
symlink(Config::home_root() . '/.codex/sessions/2026/10/01', Config::home_root() . '/.codex/sessions/2026/10/03');
$res = guarded(static fn () => CodexHistoryImporter::import_all());
$res = is_array($res) ? $res : [];
assert_equal(['errors', 'files', 'imported', 'skipped'], (static function (array $a): array { $k = array_keys($a); sort($k); return $k; })($res), 'import_all returns exactly files, imported, skipped, errors');
assert_equal(4 + 1 + $extra, $res['files'] ?? null, 'files counts every rollout once (sessions, archived, the plain custom id file and the unreadable one; noise and the symlink alias ignored)');
assert_equal(22, $res['imported'] ?? null, 'imported sums the new rows (D and E; A, B and the custom id file were already current)');
assert_equal(3, $res['skipped'] ?? null, 'skipped counts the unchanged files');
assert_equal($errors, array_keys($res['errors'] ?? ['?']), 'only the unreadable file is recorded under errors, keyed by path');
foreach ($res['errors'] ?? [] as $message) {
    assert_true(is_string($message) && $message !== '', 'the error message is a non-empty string');
}
assert_equal(11, cnt($D), 'a good file is imported despite the failing one');
assert_equal(11, cnt($E), 'an archived file is imported too');
assert_equal(realpath($pd), col(cur($D), 'path'), 'the stored path is the real path, not the symlink alias');
assert_equal(1, col(cur($D), 'generation'), 'generation stays 1 with the alias present');
assert_equal(0, cnt('nn'), 'noise files left nothing');
assert_equal(0, cnt(tid(24)), 'a rollout too shallow for sessions/*/*/* is not imported');
$res2 = guarded(static fn () => CodexHistoryImporter::import_all());
assert_equal(0, $res2['imported'] ?? null, 'a second import_all imports nothing');
assert_equal(5, $res2['skipped'] ?? null, 'and skips every healthy file');
assert_equal($errors, array_keys($res2['errors'] ?? ['?']), 'the failing file is reported again');
$res3 = guarded(static fn () => CodexHistoryImporter::import_all(4096));
assert_true(is_array($res3) && ($res3['imported'] ?? -1) === 0, 'import_all accepts a maxBytes argument');
if ($errors !== []) {
    chmod($errors[0], 0600);
}

echo "import_all reports a copy under another path\n";
$rootD = new_root('history-codex-copy');
\HostAgent\Stores\SqliteDb::reset_connections_for_tests();
$UC = tid(72);
$orig = place_fixture($UC);
$copy = place($UC, (string) file_get_contents(FIXTURE), sessions_dir('2026/09/11'), '2026-09-11T05-05-05');
$res = guarded(static fn () => CodexHistoryImporter::import_all());
assert_equal(11, $res['imported'] ?? null, 'the first path imports');
assert_equal(1, count($res['errors'] ?? []), 'the second path of the same thread id is reported under errors');
assert_equal(11, cnt($UC), 'no duplicate rows');
assert_equal(1, col(cur($UC), 'generation'), 'generation 1');
$res = guarded(static fn () => CodexHistoryImporter::import_all());
assert_equal(1, count($res['errors'] ?? []), 'the copy is reported again on the next pass');
assert_equal(1, col(cur($UC), 'generation'), 'repeated passes never advance the generation');
assert_equal('codex', CodexHistoryImporter::AGENT, 'AGENT is codex');
assert_equal([], rows($UC, 'claude'), 'another agent sees none of these rows');
