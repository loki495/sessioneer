<?php

declare(strict_types=1);

/**
 * HostAgent\History\OpenCodeHistoryImporter (history store step 8).
 *
 * The source is the shared opencode.db, not a file, so the cursor is a record
 * index. Every group runs against isolated HOME_ROOT / HISTORY_SQLITE_FILE
 * roots and a hand-built fixture opencode.db (OPENCODE_DB_PATH) created here;
 * nothing is committed as a binary.
 *
 * Groups:
 *  - Legacy import (session/message/part): result shape, one row per produced
 *    entry with kind/role/tool fields/source_key/seq/position/at, and every
 *    part or message that must produce no row (reasoning, step-start,
 *    step-finish, file, synthetic and blank text, an empty error).
 *  - 2.x import (session_v2/session_message): ordering by seq, bookkeeping rows
 *    that are not records, chunked tool output, error entries, and a legacy
 *    session winning when both generations hold the id.
 *  - Redaction and trimming: secrets in prompts, replies, tool input, tool
 *    output and error text never reach the history file bytes; exact trim
 *    marker; tool limit versus text limit.
 *  - Cursor: shape (record index, db realpath, tail_hash "<id>:..."), an
 *    unchanged session skipped, appended records incremental.
 *  - Streaming: the last record growing is a re-read, not a reset.
 *  - Reset: another last record id or fewer records; old rows kept; record
 *    ids do not duplicate.
 *  - maxBytes: record budget, at least one record per pass, a huge record,
 *    HISTORY_IMPORT_MAX_BYTES.
 *  - Hold-back: a trailing incomplete legacy assistant record waits 120 s.
 *  - Failure: bad ids, unknown session, missing or unreadable database; a
 *    failing insert rolls entries and cursor back together.
 *  - import_all(): both generations, error isolation, repeat passes.
 *
 * No network, no real opencode, no real ~/.local/share/opencode or history file.
 */

require __DIR__ . '/lib/session_state.php';

use HostAgent\History\HistoryStore;
use HostAgent\History\HistoryText;
use HostAgent\History\OpenCodeHistoryImporter;
use HostAgent\Services\Config;

putenv('SESSIONEER_DEBUG');
putenv('HISTORY_TOOL_OUTPUT_MAX_CHARS');
putenv('HISTORY_IMPORT_MAX_BYTES');
ini_set('error_log', sys_get_temp_dir() . '/sessioneer-history-opencode-test-' . getmypid() . '.log');

const NOW = 2000000000;
$SECRETS = ['sk-ant-api03-ABCDEF', 'ghp_abcdefghij', 'hunter2pass', 's3cr3tvalue', 'MIIBOgIBAAJBAKj34', 'ERRSECRETXYZ12345', 'supersecretvalue123'];

/** A fresh history root and an empty fixture opencode.db with both storage generations. */
function new_root(string $label): string
{
    $root = state_env($label);
    putenv('HISTORY_SQLITE_FILE=' . $root . '/history.sqlite');
    putenv('OPENCODE_DB_PATH=' . $root . '/opencode.db');
    \HostAgent\Stores\SqliteDb::reset_connections_for_tests();

    return $root;
}

function oc(): PDO
{
    static $cache = [];
    $path = (string) getenv('OPENCODE_DB_PATH');
    if (!isset($cache[$path])) {
        $pdo = new PDO('sqlite:' . $path);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE IF NOT EXISTS session (id TEXT PRIMARY KEY, slug TEXT NOT NULL, directory TEXT NOT NULL, title TEXT NOT NULL, project_id TEXT NOT NULL, agent TEXT, model TEXT, version TEXT NOT NULL, time_created INTEGER NOT NULL, time_updated INTEGER NOT NULL, tokens_input INTEGER DEFAULT 0, tokens_output INTEGER DEFAULT 0, tokens_reasoning INTEGER DEFAULT 0, tokens_cache_read INTEGER DEFAULT 0, tokens_cache_write INTEGER DEFAULT 0, cost REAL DEFAULT 0)');
        $pdo->exec('CREATE TABLE IF NOT EXISTS message (id TEXT PRIMARY KEY, session_id TEXT NOT NULL, time_created INTEGER NOT NULL, time_updated INTEGER NOT NULL, data TEXT NOT NULL)');
        $pdo->exec('CREATE TABLE IF NOT EXISTS part (id TEXT PRIMARY KEY, message_id TEXT NOT NULL, session_id TEXT NOT NULL, time_created INTEGER NOT NULL, time_updated INTEGER NOT NULL, data TEXT NOT NULL)');
        $pdo->exec('CREATE TABLE IF NOT EXISTS session_v2 (id TEXT PRIMARY KEY, title TEXT, directory TEXT, time_created INTEGER NOT NULL, time_updated INTEGER NOT NULL)');
        $pdo->exec('CREATE TABLE IF NOT EXISTS session_message (id TEXT PRIMARY KEY, session_id TEXT NOT NULL, type TEXT NOT NULL, seq INTEGER NOT NULL, time_created INTEGER NOT NULL, data TEXT NOT NULL)');
        $cache[$path] = $pdo;
    }

    return $cache[$path];
}

function jenc(mixed $v): string
{
    return (string) json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

function lsession(string $id, int $updatedMs = 9000000): void
{
    oc()->prepare('INSERT INTO session (id, slug, directory, title, project_id, agent, model, version, time_created, time_updated) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$id, 's', '/tmp', 'T', 'p', 'build', 'm', '1.0', 1000, $updatedMs]);
}

/** Legacy message; the row time_created is the ms creation time unless $rowTime is given. */
function lmsg(string $sid, string $id, int $createdMs, string $role, array $extra = [], ?int $rowTime = null, bool $withCreated = true): void
{
    $time = $withCreated ? ['created' => $createdMs] : [];
    if (isset($extra['time'])) {
        $time += $extra['time'];
        unset($extra['time']);
    }
    $data = ['role' => $role] + ($time === [] ? [] : ['time' => $time]) + $extra;
    oc()->prepare('INSERT INTO message (id, session_id, time_created, time_updated, data) VALUES (?, ?, ?, ?, ?)')
        ->execute([$id, $sid, $rowTime ?? $createdMs, $rowTime ?? $createdMs, jenc($data)]);
}

/** Legacy part; parts of one message keep insertion order through an increasing time and id. */
function lpart(string $sid, string $mid, array $data): void
{
    static $n = 0;
    $n++;
    $pid = sprintf('prt_%06d', $n);
    oc()->prepare('INSERT INTO part (id, message_id, session_id, time_created, time_updated, data) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$pid, $mid, $sid, 100000 + $n, 100000 + $n, jenc($data)]);
}

function ltext(string $sid, string $mid, string $text): void
{
    lpart($sid, $mid, ['type' => 'text', 'text' => $text]);
}

function v2session(string $id, int $updatedMs = 9000000): void
{
    oc()->prepare('INSERT INTO session_v2 (id, title, directory, time_created, time_updated) VALUES (?, ?, ?, ?, ?)')
        ->execute([$id, 'T', '/tmp', 1000, $updatedMs]);
}

function v2msg(string $sid, string $id, string $type, int $seq, int $rowTime, array $data): void
{
    oc()->prepare('INSERT INTO session_message (id, session_id, type, seq, time_created, data) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$id, $sid, $type, $seq, $rowTime, jenc($data)]);
}

/** A legacy session of $n alternating user/assistant text records m<tag>_<i>. */
function simple_legacy(string $sid, int $n, string $tag = 's', int $pad = 0): void
{
    lsession($sid);
    for ($i = 1; $i <= $n; $i++) {
        $mid = "{$tag}_{$i}";
        $role = $i % 2 === 1 ? 'user' : 'assistant';
        lmsg($sid, $mid, 10000000 + $i * 1000, $role, $role === 'assistant' ? ['time' => ['completed' => 10000000 + $i * 1000 + 500]] : []);
        ltext($sid, $mid, "text {$i} " . str_repeat('x', $pad));
    }
}

/** @return array<string, mixed> the importer result, or ['<error>' => ...] */
function imp(string $id, ?int $maxBytes = null, ?int $now = NOW): array
{
    $r = guarded(static fn () => OpenCodeHistoryImporter::import_session($id, $maxBytes, $now));

    return is_array($r) ? $r : ['<error>' => 'not an array'];
}

function guarded(callable $fn): mixed
{
    try {
        return $fn();
    } catch (Throwable $e) {
        return ['<error>' => get_class($e) . ': ' . $e->getMessage()];
    }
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

function db(): PDO
{
    return new PDO('sqlite:' . getenv('HISTORY_SQLITE_FILE'));
}

/** @return list<array<string, mixed>> */
function rows(string $id): array
{
    $r = guarded(static fn () => HistoryStore::entries('opencode', $id, 5000));

    return isset($r['<error>']) ? [['<error>' => $r['<error>']]] : $r;
}

function cnt(string $id): mixed
{
    return guarded(static fn () => HistoryStore::count('opencode', $id));
}

function cur(string $id): mixed
{
    return guarded(static fn () => HistoryStore::cursor('opencode', $id));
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

function col(mixed $row, string $key): mixed
{
    return is_array($row) && array_key_exists($key, $row) ? $row[$key] : '<missing>';
}

function slim(array $r): array
{
    return [$r['kind'] ?? null, $r['role'] ?? null, $r['tool_name'] ?? null, $r['tool_use_id'] ?? null, $r['source_key'] ?? null, $r['seq'] ?? null, $r['position'] ?? null];
}

function keys_sorted(array $a): array
{
    $k = array_keys($a);
    sort($k);

    return $k;
}

// ------------------------------------------------------------ legacy import
$root = new_root('history-opencode');
echo "Legacy import\n";
$L = 'ses_legacy01';
lsession($L);
lmsg($L, 'm1', 1001000, 'user');
ltext($L, 'm1', 'Please deploy with sk-ant-api03-ABCDEF1234567890abcdef now');

lmsg($L, 'm2', 1002000, 'assistant', ['time' => ['completed' => 1002500]]);
lpart($L, 'm2', ['type' => 'step-start']);
lpart($L, 'm2', ['type' => 'reasoning', 'text' => 'hidden reasoning']);
ltext($L, 'm2', 'Working on it');
lpart($L, 'm2', ['type' => 'tool', 'tool' => 'write', 'callID' => 'call_1', 'state' => ['status' => 'completed', 'input' => ['filePath' => '/tmp/foo.txt', 'api_key' => 's3cr3tvalue'], 'output' => 'Wrote file successfully password=hunter2pass']]);
lpart($L, 'm2', ['type' => 'text', 'synthetic' => true, 'text' => 'synthetic must not import']);
lpart($L, 'm2', ['type' => 'file', 'filename' => 'file-part-must-not-import.png', 'mime' => 'image/png']);
lpart($L, 'm2', ['type' => 'step-finish']);

lmsg($L, 'm3', 1003000, 'assistant', ['time' => ['completed' => 1003500], 'error' => ['name' => 'APIError', 'message' => 'The usage limit has been reached']]);
ltext($L, 'm3', 'partial answer');

lmsg($L, 'm4', 1004000, 'assistant', ['time' => ['completed' => 1004500], 'error' => ['name' => 'X', 'message' => '']]);
lpart($L, 'm4', ['type' => 'step-start']);

lmsg($L, 'm5', 1005000, 'assistant', ['time' => ['completed' => 1005500]]);
lpart($L, 'm5', ['type' => 'tool', 'tool' => 'question', 'callID' => 'call_q', 'state' => ['status' => 'running', 'input' => ['questions' => [['question' => 'Which environment?', 'options' => [['label' => 'Staging']]]]]]]);

lmsg($L, 'm6', 0, 'assistant', ['time' => ['completed' => 1006500]], 1006000, false);
lpart($L, 'm6', ['type' => 'custom', 'text' => 'unknown typed text']);
lpart($L, 'm6', ['type' => 'tool', 'state' => ['status' => 'completed', 'output' => '']]);

lmsg($L, 'm7', 1007000, 'user');
ltext($L, 'm7', '   ');
lpart($L, 'm7', ['type' => 'text', 'synthetic' => true, 'text' => 'synthetic user text must not import']);
ltext($L, 'm7', 'final prompt');

$r = imp($L);
assert_equal(['conversation_id', 'generation', 'imported', 'lines', 'more', 'offset', 'reset', 'skipped'], keys_sorted($r), 'result has exactly the contract keys');
assert_equal($L, $r['conversation_id'] ?? null, 'conversation_id is the session id');
assert_equal(10, $r['imported'] ?? null, 'ten entries imported');
assert_equal(7, $r['lines'] ?? null, 'seven records consumed this pass');
assert_equal(7, $r['offset'] ?? null, 'offset is the records consumed in total');
assert_equal(1, $r['generation'] ?? null, 'first import is generation 1');
assert_equal(false, $r['reset'] ?? null, 'not a reset');
assert_equal(false, $r['more'] ?? null, 'nothing left');
assert_equal(false, $r['skipped'] ?? null, 'not skipped');

$e = rows($L);
assert_equal(10, count($e), 'ten stored rows');
assert_equal(10, cnt($L), 'HistoryStore::count agrees');
assert_equal(
    [
        ['prompt', 'user', null, null, 'm1', 0, 1],
        ['reply', 'assistant', null, null, 'm2', 0, 2],
        ['tool_call', 'assistant', 'write', 'call_1', 'm2', 1, 2],
        ['tool_output', 'user', null, 'call_1', 'm2', 2, 2],
        ['reply', 'assistant', null, null, 'm3', 0, 3],
        ['reply', 'assistant', null, null, 'm3', 1, 3],
        ['tool_call', 'assistant', 'question', 'call_q', 'm5', 0, 5],
        ['reply', 'assistant', null, null, 'm6', 0, 6],
        ['tool_call', 'assistant', 'tool', null, 'm6', 1, 6],
        ['prompt', 'user', null, null, 'm7', 0, 7],
    ],
    array_map('slim', $e),
    'kind, role, tool fields, source key (record id), seq (within record) and position (1-based record index, empty records still count)'
);
$ids = array_column($e, 'id');
$sorted = $ids;
sort($sorted);
assert_equal($sorted, $ids, 'rows come back in id order');
assert_equal(['opencode'], array_values(array_unique(array_column($e, 'agent'))), 'agent is opencode');
assert_equal([$L], array_values(array_unique(array_column($e, 'conversation_id'))), 'conversation_id on every row');
assert_equal([1], array_values(array_unique(array_column($e, 'generation'))), 'generation 1 on every row');
assert_equal([1001, 1002, 1002, 1002, 1003, 1003, 1005, 1006, 1006, 1007], array_column($e, 'at'), 'at is message time.created in seconds; row time_created when the message has none');
assert_equal('Please deploy with [redacted] now', $e[0]['text'] ?? null, 'prompt text is redacted');
assert_equal(mb_strlen('Please deploy with sk-ant-api03-ABCDEF1234567890abcdef now'), $e[0]['full_chars'] ?? null, 'full_chars is the original length');
assert_equal(false, $e[0]['trimmed'] ?? null, 'trimmed is a false bool');
assert_true(is_int($e[0]['id'] ?? null) && is_int($e[0]['at'] ?? null) && is_int($e[0]['seq'] ?? null) && is_int($e[0]['position'] ?? null), 'integer columns are ints');
assert_equal('Working on it', $e[1]['text'] ?? null, 'assistant text part is a reply');
$expectedCall = HistoryText::clean(jenc(HistoryText::redact_input(['filePath' => '/tmp/foo.txt', 'api_key' => 's3cr3tvalue'], Config::history_tool_output_max_chars() + 4096)), 4000);
assert_equal($expectedCall['text'], $e[2]['text'] ?? null, 'tool_call text is clean(json(redact_input(input))) with unescaped slashes');
assert_contains('/tmp/foo.txt', (string) ($e[2]['text'] ?? ''), 'slashes stay unescaped in the tool_call JSON');
assert_contains('[redacted]', (string) ($e[2]['text'] ?? ''), 'the api_key value is redacted in the tool_call');
assert_equal(HistoryText::clean('Wrote file successfully password=hunter2pass', 4000)['text'], $e[3]['text'] ?? null, 'tool_output text is the redacted state.output');
assert_equal('Error: The usage limit has been reached', $e[5]['text'] ?? null, 'a message error becomes an extra assistant reply after the record\'s other entries');
assert_equal('unknown typed text', $e[7]['text'] ?? null, 'an unknown part type with a string text is treated as text');
assert_equal('{}', $e[8]['text'] ?? null, 'a tool part with no input is "{}"; a tool with no name is "tool"; an empty output adds no tool_output');
assert_equal('final prompt', $e[9]['text'] ?? null, 'a blank or synthetic user text part adds nothing; the real one is the prompt');
assert_contains('Which environment?', (string) ($e[6]['text'] ?? ''), 'a question tool is imported like any other tool');
$all = implode("\n", array_column($e, 'text'));
foreach (['hidden reasoning', 'synthetic must not import', 'synthetic user text', 'file-part-must-not-import'] as $absent) {
    assert_true(!str_contains($all, $absent), "'{$absent}' is not stored");
}

// ------------------------------------------------------------ 2.x import
echo "2.x import\n";
$V = 'ses_v2import01';
v2session($V);
// Inserted out of seq order: the importer must order by seq.
v2msg($V, 'v5', 'assistant', 5, 3005000, ['time' => ['created' => 3005000], 'content' => [], 'error' => ['type' => 'provider.quota', 'message' => 'The usage limit has been reached']]);
v2msg($V, 'v7', 'user', 7, 3007000, ['text' => 'closing prompt']);
v2msg($V, 'v2', 'idle', 2, 3002000, ['time' => ['created' => 3002000], 'outcome' => 'failed']);
v2msg($V, 'v1', 'user', 1, 3001000, ['time' => ['created' => 3001000], 'text' => 'Hello from v2']);
v2msg($V, 'v4', 'model-switched', 4, 3004000, ['time' => ['created' => 3004000], 'model' => ['id' => 'x']]);
v2msg($V, 'v3', 'assistant', 3, 3003000, ['time' => ['created' => 3003000], 'content' => [
    ['type' => 'reasoning', 'text' => 'v2 hidden reasoning'],
    ['type' => 'text', 'text' => 'Hi from v2'],
    ['type' => 'tool', 'id' => 'call_v2', 'name' => 'shell', 'state' => ['status' => 'completed', 'input' => ['command' => 'ls'], 'content' => [['type' => 'text', 'text' => 'file-a'], ['type' => 'image'], ['type' => 'text', 'text' => 'file-b']]]],
    ['type' => 'tool', 'state' => ['status' => 'running']],
]]);
v2msg($V, 'v6', 'system', 6, 3006000, ['time' => ['created' => 3006000], 'text' => 'system row must not import']);

$r = imp($V);
assert_equal(['conversation_id', 'generation', 'imported', 'lines', 'more', 'offset', 'reset', 'skipped'], keys_sorted($r), '2.x result has the contract keys');
assert_equal(4, $r['lines'] ?? null, 'only user/assistant rows are records: four consumed');
assert_equal(4, $r['offset'] ?? null, '2.x offset is the record count');
assert_equal(7, $r['imported'] ?? null, 'seven entries imported');
$e = rows($V);
assert_equal(
    [
        ['prompt', 'user', null, null, 'v1', 0, 1],
        ['reply', 'assistant', null, null, 'v3', 0, 2],
        ['tool_call', 'assistant', 'shell', 'call_v2', 'v3', 1, 2],
        ['tool_output', 'user', null, 'call_v2', 'v3', 2, 2],
        ['tool_call', 'assistant', 'tool', null, 'v3', 3, 2],
        ['reply', 'assistant', null, null, 'v5', 0, 3],
        ['prompt', 'user', null, null, 'v7', 0, 4],
    ],
    array_map('slim', $e),
    '2.x: ordered by seq, bookkeeping rows (idle, model-switched, system) are not records, position counts user/assistant rows only'
);
assert_equal('Hello from v2', $e[0]['text'] ?? null, '2.x user text is data.text');
assert_equal('{"command":"ls"}', $e[2]['text'] ?? null, '2.x tool_call text is compact JSON of state.input');
assert_equal("file-a\nfile-b", $e[3]['text'] ?? null, '2.x tool output joins state.content[].text chunks with a newline');
assert_equal('{}', $e[4]['text'] ?? null, '2.x tool with no input is "{}"');
assert_equal('Error: The usage limit has been reached', $e[5]['text'] ?? null, '2.x error message becomes an assistant reply');
assert_equal([3001, 3003, 3003, 3003, 3003, 3005, 3007], array_column($e, 'at'), '2.x at is data time.created in seconds, else the row time_created in seconds');
$all = implode("\n", array_column($e, 'text'));
foreach (['v2 hidden reasoning', 'system row must not import'] as $absent) {
    assert_true(!str_contains($all, $absent), "'{$absent}' is not stored");
}

echo "A legacy session wins when both generations hold the id\n";
$B = 'ses_bothgen01';
lsession($B);
lmsg($B, 'bl1', 1001000, 'user');
ltext($B, 'bl1', 'legacy side wins');
v2session($B);
v2msg($B, 'bv1', 'user', 1, 1001000, ['text' => 'v2 side loses']);
v2msg($B, 'bv2', 'assistant', 2, 1002000, ['content' => [['type' => 'text', 'text' => 'v2 reply loses']]]);
$r = imp($B);
assert_equal(1, $r['lines'] ?? null, 'only the legacy record is consumed');
assert_equal(['legacy side wins'], array_column(rows($B), 'text'), 'rows come from the legacy tables');
assert_equal(['bl1'], array_column(rows($B), 'source_key'), 'source key is the legacy message id');

// ------------------------------------------------------------ cursor
echo "Cursor and skip\n";
$c = cur($L);
assert_true(is_array($c), 'a cursor exists');
$c = is_array($c) ? $c : [];
assert_equal(realpath((string) getenv('OPENCODE_DB_PATH')), $c['path'] ?? null, 'cursor path is the realpath of the database file');
assert_equal(0, $c['inode'] ?? null, 'inode 0');
assert_equal(0, $c['size'] ?? null, 'size 0');
assert_equal(0, $c['mtime'] ?? null, 'mtime 0');
assert_equal(7, $c['offset'] ?? null, 'offset is the records consumed');
assert_equal(7, $c['line'] ?? null, 'line is the records consumed');
assert_equal(1, $c['generation'] ?? null, 'generation 1');
assert_true(str_starts_with((string) ($c['tail_hash'] ?? ''), 'm7:'), 'tail_hash starts with "<last consumed record id>:"');
assert_equal(null, guarded(static fn () => HistoryStore::cursor('claude', $L)), 'the cursor belongs to the opencode agent only');
$vc = cur($V);
assert_true(str_starts_with((string) (is_array($vc) ? $vc['tail_hash'] : ''), 'v7:'), '2.x tail_hash names the last user/assistant record');
assert_equal(4, is_array($vc) ? $vc['offset'] : null, '2.x cursor offset');

$tail = $c['tail_hash'] ?? '';
db()->exec('UPDATE history_cursors SET updated_at = 1');
$idsBefore = array_column(rows($L), 'id');
$r = imp($L);
assert_equal(true, $r['skipped'] ?? null, 'an unchanged session is skipped');
assert_equal(0, $r['imported'] ?? null, 'nothing imported');
assert_equal(0, $r['lines'] ?? null, 'no records consumed');
assert_equal(7, $r['offset'] ?? null, 'offset still reports the records consumed in total');
assert_equal(false, $r['reset'] ?? null, 'not a reset');
assert_equal(1, col(cur($L), 'updated_at'), 'a skipped run leaves the cursor untouched');
assert_equal($tail, col(cur($L), 'tail_hash'), 'the tail_hash is stable');
assert_equal($idsBefore, array_column(rows($L), 'id'), 'no rows added by a rerun');

echo "Appended records\n";
lmsg($L, 'm8', 1008000, 'assistant', ['time' => ['completed' => 1008500]]);
ltext($L, 'm8', 'appended reply');
lmsg($L, 'm9', 1009000, 'user');
ltext($L, 'm9', 'appended prompt');
$r = imp($L);
assert_equal(2, $r['lines'] ?? null, 'lines counts only the new records');
assert_equal(2, $r['imported'] ?? null, 'two rows imported');
assert_equal(9, $r['offset'] ?? null, 'offset is the new total');
assert_equal(false, $r['reset'] ?? null, 'appending is not a reset');
assert_equal(1, $r['generation'] ?? null, 'generation unchanged');
$after = rows($L);
assert_equal(12, count($after), 'twelve rows now');
assert_equal($idsBefore, array_slice(array_column($after, 'id'), 0, 10), 'the old rows keep their ids');
assert_equal([8, 9], [$after[10]['position'] ?? null, $after[11]['position'] ?? null], 'positions continue from the record count');
assert_equal(9, col(cur($L), 'line'), 'cursor line advanced');
assert_true(str_starts_with((string) col(cur($L), 'tail_hash'), 'm9:'), 'tail_hash names the new last record');
assert_true(col(cur($L), 'tail_hash') !== $tail, 'tail_hash changed');
assert_true((int) col(cur($L), 'updated_at') > 1, 'cursor updated_at moved');

// ------------------------------------------------------------ streaming
echo "The last record grows\n";
$G = 'ses_grow00001';
lsession($G);
lmsg($G, 'g1', 1001000, 'user');
ltext($G, 'g1', 'start');
lmsg($G, 'g2', 1002000, 'assistant', ['time' => ['completed' => 1002500]]);
ltext($G, 'g2', 'answering');
$r = imp($G);
assert_equal(2, $r['imported'] ?? null, 'prompt and reply imported');
$tailBefore = col(cur($G), 'tail_hash');
$idsG = array_column(rows($G), 'id');
$r = imp($G);
assert_equal(true, $r['skipped'] ?? null, 'unchanged: skipped');
lpart($G, 'g2', ['type' => 'tool', 'tool' => 'bash', 'callID' => 'call_g', 'state' => ['status' => 'running', 'input' => ['command' => 'make']]]);
$r = imp($G);
assert_equal(false, $r['reset'] ?? null, 'a grown last record is not a reset');
assert_equal(false, $r['skipped'] ?? null, 'and not skipped');
assert_equal(1, $r['generation'] ?? null, 'generation unchanged');
assert_equal(1, $r['imported'] ?? null, 'the new tool part becomes one new row');
assert_equal(2, $r['offset'] ?? null, 'offset still counts two records');
assert_equal(3, cnt($G), 'three rows, none duplicated');
assert_equal($idsG, array_slice(array_column(rows($G), 'id'), 0, 2), 'existing rows are untouched');
assert_equal(['g2', 1], [rows($G)[2]['source_key'] ?? null, rows($G)[2]['seq'] ?? null], 'the new row continues the record\'s seq');
assert_equal(2, rows($G)[2]['position'] ?? null, 'and keeps the record position');
assert_true(col(cur($G), 'tail_hash') !== $tailBefore, 'tail_hash updated for the changed content');
assert_true(str_starts_with((string) col(cur($G), 'tail_hash'), 'g2:'), 'tail_hash still names the same record');
assert_equal(1, col(cur($G), 'generation'), 'cursor generation unchanged');
$tailMid = col(cur($G), 'tail_hash');
oc()->prepare('UPDATE part SET data = ? WHERE message_id = ? AND data LIKE ?')->execute([jenc(['type' => 'tool', 'tool' => 'bash', 'callID' => 'call_g', 'state' => ['status' => 'completed', 'input' => ['command' => 'make'], 'output' => 'built ok']]), 'g2', '%call_g%']);
$r = imp($G);
assert_equal(false, $r['reset'] ?? null, 'a tool part that completed is not a reset either');
assert_equal(1, $r['imported'] ?? null, 'the output is one new row');
assert_equal(4, cnt($G), 'four rows');
assert_equal(['tool_output', 'user', 'call_g', 'g2', 2], [rows($G)[3]['kind'] ?? null, rows($G)[3]['role'] ?? null, rows($G)[3]['tool_use_id'] ?? null, rows($G)[3]['source_key'] ?? null, rows($G)[3]['seq'] ?? null], 'the output row: tool_output, user, same tool_use_id, same record, next seq');
assert_true(col(cur($G), 'tail_hash') !== $tailMid, 'tail_hash changed again');
$r = imp($G);
assert_equal(true, $r['skipped'] ?? null, 'the grown record is then skipped');

// ------------------------------------------------------------ reset
echo "Reset\n";
$R = 'ses_reset0001';
lsession($R);
foreach ([['r1', 'user', 1001000], ['r2', 'assistant', 1002000], ['r3', 'user', 1003000]] as [$id, $role, $t]) {
    lmsg($R, $id, $t, $role, $role === 'assistant' ? ['time' => ['completed' => $t + 100]] : []);
    ltext($R, $id, "old {$id}");
}
imp($R);
$idsR = array_column(rows($R), 'id');
assert_equal(3, count($idsR), 'three rows imported');
oc()->exec("DELETE FROM part WHERE message_id = 'r3'");
oc()->exec("DELETE FROM message WHERE id = 'r3'");
lmsg($R, 'r3b', 1003000, 'user');
ltext($R, 'r3b', 'replacement prompt');
$r = imp($R);
assert_equal(true, $r['reset'] ?? null, 'another last record id resets');
assert_equal(2, $r['generation'] ?? null, 'generation increments');
assert_equal(3, $r['lines'] ?? null, 'the reimport counts records from zero');
assert_equal(3, $r['offset'] ?? null, 'offset is the new total');
assert_equal(1, $r['imported'] ?? null, 'rows for r1 and r2 do not duplicate; only r3b adds one');
assert_equal(4, cnt($R), 'old rows are kept');
assert_equal($idsR, array_slice(array_column(rows($R), 'id'), 0, 3), 'and untouched');
assert_equal(2, col(cur($R), 'generation'), 'cursor generation is 2');
assert_equal(3, col(cur($R), 'offset'), 'cursor offset restarted from the reimport');
assert_true(str_starts_with((string) col(cur($R), 'tail_hash'), 'r3b:'), 'tail_hash names r3b');
assert_equal(2, rows($R)[3]['generation'] ?? null, 'the new row carries the new generation');
oc()->exec("DELETE FROM part WHERE message_id IN ('r2', 'r3b')");
oc()->exec("DELETE FROM message WHERE id IN ('r2', 'r3b')");
$r = imp($R);
assert_equal(true, $r['reset'] ?? null, 'fewer records than the offset resets');
assert_equal(3, $r['generation'] ?? null, 'generation 3');
assert_equal(1, $r['lines'] ?? null, 'one record left to read');
assert_equal(0, $r['imported'] ?? null, 'it was already stored');
assert_equal(4, cnt($R), 'nothing lost');
assert_equal(1, col(cur($R), 'offset'), 'cursor offset is the new total');
oc()->exec("DELETE FROM part WHERE message_id = 'r1'");
oc()->exec("DELETE FROM message WHERE id = 'r1'");
$r = imp($R);
assert_equal(true, $r['reset'] ?? null, 'an emptied session resets');
assert_equal(0, $r['imported'] ?? null, 'nothing to import');
assert_equal(4, cnt($R), 'old rows kept');

// ------------------------------------------------------------ redaction and trimming
echo "Secrets never reach the database\n";
$S = 'ses_secret0001';
lsession($S);
lmsg($S, 'sl1', 1001000, 'user');
ltext($S, 'sl1', 'my key is sk-ant-api03-ABCDEF1234567890abcdef');
lmsg($S, 'sl2', 1002000, 'assistant', ['time' => ['completed' => 1002500], 'error' => ['message' => 'failed with sk-ant-api03-ERRSECRETXYZ12345 inside']]);
ltext($S, 'sl2', 'token ghp_abcdefghij1234567890 here');
lpart($S, 'sl2', ['type' => 'tool', 'tool' => 'shell', 'callID' => 'sc1', 'state' => ['status' => 'completed', 'input' => ['api_key' => 's3cr3tvalue', 'note' => 'password=hunter2pass'], 'output' => "API_KEY=supersecretvalue123\n-----BEGIN RSA PRIVATE KEY-----\nMIIBOgIBAAJBAKj34GkxFhD90vcNLYLInFEX6Ppy1tPf9Cnzj4p4WGeKLs1Pt8Qu\n-----END RSA PRIVATE KEY-----"]]);
$SV = 'ses_secret0002';
v2session($SV);
v2msg($SV, 'sv1', 'user', 1, 1001000, ['text' => 'my key is sk-ant-api03-ABCDEF1234567890abcdef']);
v2msg($SV, 'sv2', 'assistant', 2, 1002000, ['error' => ['message' => 'failed with sk-ant-api03-ERRSECRETXYZ12345 inside'], 'content' => [
    ['type' => 'text', 'text' => 'token ghp_abcdefghij1234567890 here'],
    ['type' => 'tool', 'id' => 'sc2', 'name' => 'shell', 'state' => ['input' => ['api_key' => 's3cr3tvalue', 'note' => 'password=hunter2pass'], 'content' => [['type' => 'text', 'text' => "API_KEY=supersecretvalue123\n-----BEGIN RSA PRIVATE KEY-----\nMIIBOgIBAAJBAKj34GkxFhD90vcNLYLInFEX6Ppy1tPf9Cnzj4p4WGeKLs1Pt8Qu\n-----END RSA PRIVATE KEY-----"]]]],
]]);
imp($S);
imp($SV);
foreach ([$S, $SV] as $sid) {
    assert_equal(5, count(rows($sid)), "{$sid}: prompt, reply, tool_call, tool_output and error stored");
    $text = implode("\n", array_column(rows($sid), 'text'));
    foreach ($SECRETS as $secret) {
        assert_true(!str_contains($text, $secret), "{$sid}: '{$secret}' is not in any stored text");
    }
    assert_contains('[redacted]', $text, "{$sid}: the redaction marker is present");
    assert_contains('Error: failed with', $text, "{$sid}: the error entry keeps its non-secret text");
}
foreach ($SECRETS as $secret) {
    assert_true(!str_contains(db_bytes(), $secret), "'{$secret}' is not in the database file bytes");
}

echo "Trimming in stored text\n";
$T = 'ses_trim000001';
putenv('HISTORY_TOOL_OUTPUT_MAX_CHARS=300');
$bigPrompt = str_repeat('lorem ipsum ', 5000);
$callInput = ['command' => str_repeat('n', 1000)];
lsession($T);
lmsg($T, 't1', 1001000, 'user');
ltext($T, 't1', $bigPrompt);
lmsg($T, 't2', 1002000, 'assistant', ['time' => ['completed' => 1002500]]);
ltext($T, 't2', str_repeat('r', 60000));
lpart($T, 't2', ['type' => 'tool', 'tool' => 'write', 'callID' => 'tu1', 'state' => ['status' => 'completed', 'input' => $callInput, 'output' => str_repeat('o', 1000)]]);
imp($T);
$t = rows($T);
$mk = static fn (int $n): string => "\n\u{2026}[trimmed: {$n} chars]";
assert_equal(4, count($t), 'prompt, reply, tool call and tool output stored');
assert_equal(mb_substr($bigPrompt, 0, HistoryText::TEXT_MAX_CHARS) . $mk(mb_strlen($bigPrompt)), $t[0]['text'] ?? null, 'a prompt is trimmed at TEXT_MAX_CHARS with the exact marker');
assert_equal(true, $t[0]['trimmed'] ?? null, 'prompt trimmed flag');
assert_equal(60000, $t[1]['full_chars'] ?? null, 'a reply keeps its full length in full_chars');
assert_equal(str_repeat('r', HistoryText::TEXT_MAX_CHARS) . $mk(60000), $t[1]['text'] ?? null, 'a reply is limited by the text limit, not the tool limit');
$callJson = jenc(HistoryText::redact_input($callInput, 300 + 4096));
assert_equal(mb_substr($callJson, 0, 300) . $mk(mb_strlen($callJson)), $t[2]['text'] ?? null, 'a tool_call uses the tool output limit (300 here)');
assert_equal(true, $t[2]['trimmed'] ?? null, 'tool_call trimmed flag');
assert_equal(str_repeat('o', 300) . $mk(1000), $t[3]['text'] ?? null, 'a tool_output is cut to the tool output limit with the exact marker');
assert_equal(1000, $t[3]['full_chars'] ?? null, 'tool_output full_chars');
putenv('HISTORY_TOOL_OUTPUT_MAX_CHARS');
$T2 = 'ses_trim000002';
lsession($T2);
lmsg($T2, 'u1', 1001000, 'assistant', ['time' => ['completed' => 1001500]]);
lpart($T2, 'u1', ['type' => 'tool', 'tool' => 'cat', 'callID' => 'tu2', 'state' => ['status' => 'completed', 'input' => ['f' => 'a'], 'output' => str_repeat('o', 3999)]]);
lmsg($T2, 'u2', 1002000, 'assistant', ['time' => ['completed' => 1002500]]);
lpart($T2, 'u2', ['type' => 'tool', 'tool' => 'cat', 'callID' => 'tu3', 'state' => ['status' => 'completed', 'input' => ['f' => 'a'], 'output' => str_repeat('o', 4001)]]);
ltext($T2, 'u2', str_repeat('r', 4001));
imp($T2);
$u = rows($T2);
assert_equal([false, false, false, true, false], array_column($u, 'trimmed'), 'default tool limit is 4000: 3999 kept, 4001 trimmed, a 4001-char reply is not');

// ------------------------------------------------------------ maxBytes
echo "maxBytes and huge records\n";
$M = 'ses_budget0001';
simple_legacy($M, 10, 'mb', 2100);
$r = imp($M, 3000);
assert_equal(2, $r['lines'] ?? null, 'stops once the budget is spent, after finishing the record it is in');
assert_equal(2, $r['offset'] ?? null, 'offset counts the consumed records');
assert_equal(true, $r['more'] ?? null, 'more while records remain');
assert_equal(2, $r['imported'] ?? null, 'two rows');
$guard = 0;
do {
    $r = imp($M, 3000);
    $guard++;
} while (($r['more'] ?? false) === true && $guard < 20);
assert_equal(false, $r['more'] ?? null, 'repeated calls drain the session');
assert_equal(10, cnt($M), 'every record imported exactly once across the chunks');
assert_equal(10, col(cur($M), 'line'), 'cursor line is the full count');
assert_equal(range(1, 10), array_column(rows($M), 'position'), 'positions are continuous across chunks');
$M1 = 'ses_budget0002';
simple_legacy($M1, 3, 'mc', 50);
$r = imp($M1, 1);
assert_equal(1, $r['lines'] ?? null, 'at least one record is consumed whatever the budget');
assert_equal(true, $r['more'] ?? null, 'and more remains');
$H = 'ses_huge000001';
lsession($H);
lmsg($H, 'h1', 1001000, 'user');
ltext($H, 'h1', str_repeat('lorem ipsum ', 3000));
lmsg($H, 'h2', 1002000, 'assistant', ['time' => ['completed' => 1002500]]);
ltext($H, 'h2', 'after the huge record');
$r = imp($H, 100);
assert_equal(1, $r['lines'] ?? null, 'a record larger than the budget is consumed whole');
assert_equal(1, $r['imported'] ?? null, 'its entry is stored');
assert_equal(true, $r['more'] ?? null, 'the second record is pending');
$r = imp($H, 100);
assert_equal(1, $r['imported'] ?? null, 'the next call makes progress too');
assert_equal(false, $r['more'] ?? null, 'done');
$E = 'ses_budget0003';
simple_legacy($E, 10, 'md', 2100);
putenv('HISTORY_IMPORT_MAX_BYTES=4096');
$r = imp($E);
assert_equal(2, $r['lines'] ?? null, 'HISTORY_IMPORT_MAX_BYTES bounds a call with no explicit maxBytes');
assert_equal(true, $r['more'] ?? null, 'and more remains');
putenv('HISTORY_IMPORT_MAX_BYTES');
$r = imp($E);
assert_equal(false, $r['more'] ?? null, 'the default limit takes the rest');
assert_equal(10, cnt($E), 'all ten imported once');

// ------------------------------------------------------------ hold-back
echo "Hold-back of a trailing incomplete assistant record\n";
$HB = 'ses_hold000001';
lsession($HB, 5000000);
lmsg($HB, 'hb1', 4990000, 'user');
ltext($HB, 'hb1', 'question');
lmsg($HB, 'hb2', 4995000, 'assistant');
ltext($HB, 'hb2', 'streaming answer');
$r = imp($HB, null, 5050);
assert_equal(1, $r['lines'] ?? null, 'the trailing incomplete assistant record is not consumed');
assert_equal(1, $r['offset'] ?? null, 'offset stays before it');
assert_equal(1, $r['imported'] ?? null, 'only the prompt is stored');
assert_equal(1, col(cur($HB), 'offset'), 'cursor offset is before the held record');
$r = imp($HB, null, 5119);
assert_equal(0, $r['lines'] ?? null, 'still held 119 s after the last activity');
assert_equal(1, $r['offset'] ?? null, 'offset unchanged');
assert_equal(1, cnt($HB), 'nothing new stored');
$r = imp($HB, null, 5120);
assert_equal(1, $r['lines'] ?? null, 'consumed once 120 s have passed');
assert_equal(2, $r['offset'] ?? null, 'offset advanced');
assert_equal(2, cnt($HB), 'the reply is stored');

$HO = 'ses_hold000002';
lsession($HO, 5000000);
lmsg($HO, 'ho1', 4995000, 'assistant');
ltext($HO, 'ho1', 'only record, still streaming');
$r = imp($HO, null, 5001);
assert_equal(0, $r['lines'] ?? null, 'a lone incomplete assistant record is held');
assert_equal(0, $r['offset'] ?? null, 'offset 0');
assert_equal(0, $r['imported'] ?? null, 'nothing imported');
assert_equal(0, cnt($HO), 'no rows');
$r = imp($HO, null, 5200);
assert_equal(1, $r['imported'] ?? null, 'imported once it has waited long enough');

$HC = 'ses_hold000003';
lsession($HC, 5000000);
lmsg($HC, 'hc1', 4995000, 'assistant', ['time' => ['completed' => 4996000]]);
ltext($HC, 'hc1', 'complete');
assert_equal(1, imp($HC, null, 5001)['lines'] ?? null, 'a record with time.completed is consumed at once');
$HE = 'ses_hold000004';
lsession($HE, 5000000);
lmsg($HE, 'he1', 4995000, 'assistant', ['error' => ['message' => 'broke']]);
assert_equal(1, imp($HE, null, 5001)['lines'] ?? null, 'a record with an error is consumed at once');
$HN = 'ses_hold000005';
lsession($HN, 5000000);
lmsg($HN, 'hn1', 4995000, 'assistant');
ltext($HN, 'hn1', 'was incomplete, not trailing');
lmsg($HN, 'hn2', 4996000, 'user');
ltext($HN, 'hn2', 'next prompt');
$r = imp($HN, null, 5001);
assert_equal(2, $r['lines'] ?? null, 'an incomplete record that is not the last one is consumed');
$HU = 'ses_hold000006';
lsession($HU, 5000000);
lmsg($HU, 'hu1', 4995000, 'user');
ltext($HU, 'hu1', 'fresh prompt');
assert_equal(1, imp($HU, null, 5001)['lines'] ?? null, 'a trailing user record is never held');
$HV = 'ses_hold000007';
v2session($HV, 5000000);
v2msg($HV, 'hv1', 'assistant', 1, 4995000, ['time' => ['created' => 4995000], 'content' => [['type' => 'text', 'text' => 'v2 streaming']]]);
assert_equal(1, imp($HV, null, 5001)['lines'] ?? null, 'a 2.x record is never held');

// ------------------------------------------------------------ failure
echo "Failures write nothing\n";
foreach (['', 'abc', 'ses_', 'ses_a b', 'ses_../etc', 'ses_a-b', 'xses_abc', 'SES_abc'] as $bad) {
    assert_equal('InvalidArgumentException', thrown(static fn () => OpenCodeHistoryImporter::import_session($bad, null, NOW)), "id '{$bad}' is refused with InvalidArgumentException");
}
assert_equal(null, guarded(static fn () => OpenCodeHistoryImporter::import_session('ses_unknown0001', null, NOW)), 'an unknown session is null');
assert_equal(null, cur('ses_unknown0001'), 'no cursor for an unknown session');
assert_equal(0, cnt('ses_unknown0001'), 'no rows for an unknown session');
assert_equal(0, (int) db()->query("SELECT COUNT(*) FROM history_entries WHERE conversation_id IN ('', 'abc', 'ses_')")->fetchColumn(), 'no rows under a made-up id');

$good = (string) getenv('OPENCODE_DB_PATH');
putenv('OPENCODE_DB_PATH=' . $root . '/nowhere/opencode.db');
assert_equal('RuntimeException', thrown(static fn () => OpenCodeHistoryImporter::import_session('ses_neverthere1', null, NOW)), 'a missing database throws RuntimeException');
assert_equal('RuntimeException', thrown(static fn () => OpenCodeHistoryImporter::import_session($L, null, NOW)), 'a missing database throws even for a known id');
assert_equal(null, cur('ses_neverthere1'), 'no cursor after a missing database');
assert_equal(0, cnt('ses_neverthere1'), 'no rows after a missing database');
$cursorKept = cur($L);
assert_equal(12, cnt($L), 'existing rows survive a missing database');
assert_equal($cursorKept, cur($L), 'the cursor survives a missing database');
putenv('OPENCODE_DB_PATH=' . $good);
if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
    $locked = $root . '/locked.db';
    copy($good, $locked);
    chmod($locked, 0000);
    putenv('OPENCODE_DB_PATH=' . $locked);
    assert_equal('RuntimeException', thrown(static fn () => OpenCodeHistoryImporter::import_session($L, null, NOW)), 'an unreadable database throws RuntimeException');
    putenv('OPENCODE_DB_PATH=' . $good);
    chmod($locked, 0600);
}

echo "Transaction rollback\n";
$X = 'ses_rollback001';
lsession($X);
lmsg($X, 'x1', 1001000, 'user');
ltext($X, 'x1', 'prompt');
lmsg($X, 'x2', 1002000, 'assistant', ['time' => ['completed' => 1002500]]);
lpart($X, 'x2', ['type' => 'tool', 'tool' => 'ls', 'callID' => 'tx1', 'state' => ['status' => 'completed', 'input' => [], 'output' => 'out']]);
db()->exec("CREATE TRIGGER fail_tool_output BEFORE INSERT ON history_entries WHEN NEW.kind = 'tool_output' BEGIN SELECT RAISE(ABORT, 'forced failure'); END");
assert_contains('forced failure', thrown_message(static fn () => OpenCodeHistoryImporter::import_session($X, null, NOW)), 'the original exception reaches the caller');
assert_equal(0, cnt($X), 'a first import that fails leaves no entries (the earlier prompt row rolled back)');
assert_equal(null, cur($X), 'and no cursor');
db()->exec('DROP TRIGGER fail_tool_output');
$r = imp($X);
assert_equal(3, $r['imported'] ?? null, 'after the fault is gone the import succeeds in full');
$beforeCursor = cur($X);
$beforeIds = array_column(rows($X), 'id');
lmsg($X, 'x3', 1003000, 'assistant', ['time' => ['completed' => 1003500]]);
ltext($X, 'x3', 'new reply');
lpart($X, 'x3', ['type' => 'tool', 'tool' => 'ls', 'callID' => 'tx2', 'state' => ['status' => 'completed', 'input' => [], 'output' => 'out two']]);
db()->exec("CREATE TRIGGER fail_tool_output BEFORE INSERT ON history_entries WHEN NEW.kind = 'tool_output' BEGIN SELECT RAISE(ABORT, 'forced failure'); END");
assert_true(thrown(static fn () => OpenCodeHistoryImporter::import_session($X, null, NOW)) !== 'none', 'an incremental failure rethrows');
assert_equal($beforeIds, array_column(rows($X), 'id'), 'entries are unchanged after a failed incremental import');
assert_equal($beforeCursor, cur($X), 'the cursor is unchanged after a failed incremental import');
db()->exec('DROP TRIGGER fail_tool_output');
$r = imp($X);
assert_equal(3, $r['imported'] ?? null, 'the retry imports the pending record (reply, tool call, tool output)');
assert_equal(6, cnt($X), 'six rows after the retry');

// ------------------------------------------------------------ import_all
echo "import_all\n";
$root = new_root('history-opencode-all');
simple_legacy('ses_alla00001', 2, 'aa');
v2session('ses_allb00001');
v2msg('ses_allb00001', 'ab1', 'user', 1, 1001000, ['text' => 'v2 prompt']);
v2msg('ses_allb00001', 'ab2', 'assistant', 2, 1002000, ['content' => [['type' => 'text', 'text' => 'v2 reply']]]);
simple_legacy('ses_allc00001', 2, 'ac');
v2session('ses_allc00001');
v2msg('ses_allc00001', 'ac_v1', 'user', 1, 1001000, ['text' => 'v2 copy ignored']);
simple_legacy('ses_allfail001', 2, 'af');
// Create the history file before the trigger that makes one session fail.
imp('ses_alla00001');
db()->exec("DELETE FROM history_entries; DELETE FROM history_cursors");
db()->exec("CREATE TRIGGER fail_one BEFORE INSERT ON history_entries WHEN NEW.conversation_id = 'ses_allfail001' BEGIN SELECT RAISE(ABORT, 'forced failure'); END");
$res = guarded(static fn () => OpenCodeHistoryImporter::import_all(null, NOW));
$res = is_array($res) ? $res : [];
assert_equal(['errors', 'imported', 'sessions', 'skipped'], keys_sorted($res), 'import_all returns exactly sessions, imported, skipped, errors');
assert_equal(4, $res['sessions'] ?? null, 'sessions counts every session of both generations once (a session in both counts once)');
assert_equal(6, $res['imported'] ?? null, 'imported sums the new rows of the three healthy sessions');
assert_equal(0, $res['skipped'] ?? null, 'nothing skipped on the first pass');
assert_equal(['ses_allfail001'], array_keys($res['errors'] ?? ['?']), 'only the failing session is recorded under errors, keyed by id');
foreach ($res['errors'] ?? [] as $message) {
    assert_true(is_string($message) && $message !== '', 'the error message is a non-empty string');
}
assert_equal(2, cnt('ses_alla00001'), 'a legacy session imported');
assert_equal(2, cnt('ses_allb00001'), 'a 2.x session imported despite the failing one');
assert_equal(['ac_1', 'ac_2'], array_column(rows('ses_allc00001'), 'source_key'), 'a session in both generations imports the legacy one');
assert_equal(0, cnt('ses_allfail001'), 'the failing session left nothing');
assert_equal(null, cur('ses_allfail001'), 'and no cursor');
$res2 = guarded(static fn () => OpenCodeHistoryImporter::import_all(null, NOW));
assert_equal(0, $res2['imported'] ?? null, 'a second import_all imports nothing');
assert_equal(3, $res2['skipped'] ?? null, 'and skips the three healthy sessions');
assert_equal(['ses_allfail001'], array_keys($res2['errors'] ?? ['?']), 'the failing session is reported again');
db()->exec('DROP TRIGGER fail_one');
$res3 = guarded(static fn () => OpenCodeHistoryImporter::import_all(null, NOW));
assert_equal(2, $res3['imported'] ?? null, 'once the fault is gone the failed session imports');
assert_equal([], $res3['errors'] ?? '?', 'no errors left');
assert_equal(3, $res3['skipped'] ?? null, 'the others are skipped');
assert_equal('opencode', OpenCodeHistoryImporter::AGENT, 'AGENT is opencode');

test_exit();
