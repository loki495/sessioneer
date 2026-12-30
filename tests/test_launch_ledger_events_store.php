<?php

declare(strict_types=1);

/**
 * HostAgent\Stores\LaunchLedgerStore, the history half (ledger step 4): the
 * ledger_events table, record_event(), events() and end_state_for().
 *
 * Covers, against an isolated ledger file:
 *  - schema: launch_ledger.end_state, ledger_events and its (agent,
 *    conversation_id, id) index, on a fresh file and added to an existing one;
 *  - end_state_for(): the six status phrases, case sensitivity, unmapped text;
 *  - record_event(): kinds goal/task/state/now, default and explicit `at`,
 *    refused kind and blank agent/id/value (nothing written);
 *  - events(): oldest first by insertion, exact row shape, per-agent and
 *    per-conversation isolation, limit, no delete path.
 *
 * The feed from SessionStateStore is test_launch_ledger_events.php. No tmux,
 * no claude and no network: only the stores.
 */

require __DIR__ . '/lib/session_state.php';

use HostAgent\Services\StatusLine;
use HostAgent\Stores\LaunchLedgerStore;
use HostAgent\Stores\SqliteDb;

$root = state_env('ledger-events-store');
$ledgerFile = $root . '/ledger.sqlite';
putenv('LEDGER_SQLITE_FILE=' . $ledgerFile);
putenv('SESSIONEER_DEBUG');

function invalid(callable $fn): bool
{
    try {
        $fn();
    } catch (InvalidArgumentException) {
        return true;
    } catch (Throwable) {
        return false;
    }
    return false;
}

function ledger_pdo(): PDO
{
    return new PDO('sqlite:' . getenv('LEDGER_SQLITE_FILE'));
}

function event_count(): int
{
    return (int) ledger_pdo()->query('SELECT COUNT(*) FROM ledger_events')->fetchColumn();
}

/** events() as [kind, value, at] triples; a missing method shows as one marker row instead of aborting the file. */
function triples(string $agent, string $id, int $limit = 200): array
{
    try {
        return array_map(static fn (array $e): array => [$e['kind'], $e['value'], $e['at']], LaunchLedgerStore::events($agent, $id, $limit));
    } catch (Throwable $e) {
        return [['<error>', $e->getMessage(), 0]];
    }
}

/** end_state_for() with a missing method shown as a marker string instead of a fatal error. */
function es(string $line): ?string
{
    try {
        return LaunchLedgerStore::end_state_for($line);
    } catch (Throwable $e) {
        return '<error: ' . $e->getMessage() . '>';
    }
}

echo "Schema on a fresh file\n";
LaunchLedgerStore::upsert('claude', 'conv-schema', [], 100);
$pdo = ledger_pdo();
$cols = $pdo->query('PRAGMA table_info(launch_ledger)')->fetchAll(PDO::FETCH_ASSOC);
$endState = array_values(array_filter($cols, static fn (array $c): bool => $c['name'] === 'end_state'));
assert_equal(1, count($endState), 'launch_ledger has an end_state column');
assert_equal('TEXT', strtoupper((string) ($endState[0]['type'] ?? '')), 'end_state is TEXT');
assert_equal(0, (int) ($endState[0]['notnull'] ?? 1), 'end_state is nullable');
$fresh = LaunchLedgerStore::read('claude', 'conv-schema') ?? [];
assert_equal(null, array_key_exists('end_state', $fresh) ? $fresh['end_state'] : '<missing>', 'a new row reads with a null end_state');

$cols = $pdo->query('PRAGMA table_info(ledger_events)')->fetchAll(PDO::FETCH_ASSOC);
$byName = [];
foreach ($cols as $c) {
    $byName[$c['name']] = $c;
}
$names = array_keys($byName);
sort($names);
assert_equal(['agent', 'at', 'conversation_id', 'id', 'kind', 'value'], $names, 'ledger_events has exactly id, agent, conversation_id, kind, value, at');
assert_equal(1, (int) ($byName['id']['pk'] ?? 0), 'id is the primary key');
assert_equal('INTEGER', strtoupper((string) ($byName['id']['type'] ?? '')), 'id is INTEGER');
foreach (['agent', 'conversation_id', 'kind', 'value', 'at'] as $name) {
    assert_equal(1, (int) ($byName[$name]['notnull'] ?? 0), "{$name} is NOT NULL");
}
assert_equal('INTEGER', strtoupper((string) ($byName['at']['type'] ?? '')), 'at is INTEGER');
$autoincrement = (string) $pdo->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='ledger_events'")->fetchColumn();
assert_true(stripos($autoincrement, 'AUTOINCREMENT') !== false, 'id is AUTOINCREMENT (an id is never reused)');

$indexed = false;
foreach ($pdo->query("PRAGMA index_list('ledger_events')")->fetchAll(PDO::FETCH_ASSOC) as $index) {
    $columns = array_column($pdo->query("PRAGMA index_info('" . $index['name'] . "')")->fetchAll(PDO::FETCH_ASSOC), 'name');
    if ($columns === ['agent', 'conversation_id', 'id']) {
        $indexed = true;
    }
}
assert_true($indexed, 'an index covers (agent, conversation_id, id)');

echo "Schema added to an existing ledger file\n";
$oldFile = $root . '/old-ledger.sqlite';
$old = new PDO('sqlite:' . $oldFile);
$old->exec(<<<'SQL'
    CREATE TABLE launch_ledger (
        agent TEXT NOT NULL, conversation_id TEXT NOT NULL, session_name TEXT, workdir TEXT, runtime TEXT,
        model TEXT, effort TEXT, profile TEXT, task_id INTEGER, launcher TEXT, launcher_id TEXT, parent TEXT,
        title TEXT, tags TEXT, previous_conversation_id TEXT, transcript_path TEXT,
        first_seen_at INTEGER NOT NULL, last_seen_at INTEGER NOT NULL, archived_at INTEGER, end_reason TEXT,
        PRIMARY KEY (agent, conversation_id)
    );
    INSERT INTO launch_ledger (agent, conversation_id, title, first_seen_at, last_seen_at) VALUES ('claude', 'conv-old', 'Old row', 10, 20);
    SQL);
unset($old);
putenv('LEDGER_SQLITE_FILE=' . $oldFile);
SqliteDb::reset_connections_for_tests();
$row = LaunchLedgerStore::read('claude', 'conv-old');
assert_equal('Old row', $row['title'] ?? null, 'the old row still reads');
assert_equal(null, array_key_exists('end_state', $row ?? []) ? $row['end_state'] : '<missing>', 'the old row gains a null end_state column');
assert_equal(20, $row['last_seen_at'] ?? null, 'and keeps its other columns');
assert_equal([], triples('claude', 'conv-old'), 'the events table exists and is empty');
$threw = null;
try {
    LaunchLedgerStore::record_event('claude', 'conv-old', 'goal', 'Migrated', 30);
} catch (Throwable $e) {
    $threw = $e;
}
assert_equal(null, $threw === null ? null : $threw->getMessage(), 'an event can be recorded on a migrated file');
assert_equal([['goal', 'Migrated', 30]], triples('claude', 'conv-old'), 'and reads back');
LaunchLedgerStore::upsert('claude', 'conv-old', ['title' => 'Again'], 40);
assert_equal('Again', LaunchLedgerStore::read('claude', 'conv-old')['title'] ?? null, 'upsert still works on the migrated file');
SqliteDb::reset_connections_for_tests();
assert_equal(1, count(LaunchLedgerStore::find('conv-old')), 'a second open of the migrated file is fine (no duplicate column error)');
putenv('LEDGER_SQLITE_FILE=' . $ledgerFile);
SqliteDb::reset_connections_for_tests();

echo "end_state_for maps the status phrases\n";
foreach ([
    ['All planned work is done.', 'done'],
    ['Safe to archive this session.', 'safe to archive'],
    ['Waiting on Andres: a decision on the schema.', 'waiting on andres'],
    ['Waiting on Andres to run: the migration', 'waiting on andres'],
    ['Waiting on Andres to review: PR 5', 'waiting on andres'],
    ['Waiting on Andres to decide: a name', 'waiting on andres'],
    ['Waiting on other work: CI at noon.', 'waiting on other work'],
    ['Continue in this session: finish the tests.', 'continue here'],
    ['Continue in a different session: the reviewer.', 'continue elsewhere'],
    ['Waiting on Andres:', 'waiting on andres'],
    ['Waiting on other work:', 'waiting on other work'],
    ['Continue in this session:', 'continue here'],
    ['Continue in a different session:', 'continue elsewhere'],
] as [$line, $expected]) {
    assert_equal($expected, es($line), "'{$line}' -> {$expected}");
}

echo "end_state_for agrees with StatusLine's own phrases\n";
foreach (StatusLine::READY_EXACT as $phrase) {
    assert_true(es($phrase) !== null, "StatusLine ready phrase '{$phrase}' maps");
}
foreach (StatusLine::READY_PREFIXES as $prefix) {
    assert_true(es($prefix . ' x') !== null, "StatusLine ready prefix '{$prefix}' maps");
}
assert_equal('waiting on andres', es(StatusLine::WAITING_ANDRES . ' x'), 'StatusLine::WAITING_ANDRES maps');
assert_equal('waiting on other work', es(StatusLine::WAITING_OTHER . ' x'), 'StatusLine::WAITING_OTHER maps');

echo "end_state_for returns null for anything else\n";
foreach ([
    '' => 'empty string',
    'Done.' => 'a plain sentence',
    'all planned work is done.' => 'lower case exact phrase',
    'ALL PLANNED WORK IS DONE.' => 'upper case exact phrase',
    'All planned work is done' => 'exact phrase without the period',
    'All planned work is done. And more.' => 'exact phrase with a suffix',
    'safe to archive this session.' => 'lower case safe to archive',
    'Safe to archive this session' => 'safe to archive without the period',
    'Safe to archive this session. Really.' => 'safe to archive with a suffix',
    'waiting on andres: x' => 'lower case waiting on andres',
    'Waiting on Andres' => 'waiting on andres without the colon',
    'Waiting on andres: x' => 'wrong case in the name',
    'waiting on other work: x' => 'lower case waiting on other work',
    'Waiting on other work' => 'waiting on other work without the colon',
    'Waiting on other: x' => 'a shortened waiting phrase',
    'continue in this session: x' => 'lower case continue here',
    'Continue in this session' => 'continue here without the colon',
    'Continue in another session: x' => 'a near miss of continue elsewhere',
    'continue in a different session: x' => 'lower case continue elsewhere',
    'Continue in a different session' => 'continue elsewhere without the colon',
    'Now: Waiting on Andres: x' => 'a phrase that does not start the line',
] as $line => $label) {
    assert_equal(null, es((string) $line), "null for {$label}");
}

echo "record_event and events\n";
LaunchLedgerStore::upsert('claude', 'conv-ev', [], 100);
$before = time();
LaunchLedgerStore::record_event('claude', 'conv-ev', 'goal', 'First goal');
$after = time();
$events = LaunchLedgerStore::events('claude', 'conv-ev');
assert_equal(1, count($events), 'one event is stored');
assert_equal(['agent', 'at', 'conversation_id', 'id', 'kind', 'value'], (function () use ($events): array {
    $k = array_keys($events[0] ?? []);
    sort($k);
    return $k;
})(), 'an event carries exactly id, agent, conversation_id, kind, value, at');
assert_equal('claude', $events[0]['agent'] ?? null, 'agent');
assert_equal('conv-ev', $events[0]['conversation_id'] ?? null, 'conversation_id');
assert_equal('goal', $events[0]['kind'] ?? null, 'kind');
assert_equal('First goal', $events[0]['value'] ?? null, 'value');
assert_true(is_int($events[0]['id'] ?? null), 'id is an int');
assert_true(is_int($events[0]['at'] ?? null), 'at is an int');
assert_true(($events[0]['at'] ?? 0) >= $before && ($events[0]['at'] ?? 0) <= $after, 'a missing at defaults to now');
assert_true(array_is_list($events), 'events returns a list');

echo "Every kind, explicit at\n";
LaunchLedgerStore::record_event('claude', 'conv-ev', 'task', '3035', 200);
LaunchLedgerStore::record_event('claude', 'conv-ev', 'state', 'Continue in this session: x', 300);
LaunchLedgerStore::record_event('claude', 'conv-ev', 'now', 'running the suite', 400);
$got = array_slice(triples('claude', 'conv-ev'), 1);
assert_equal([['task', '3035', 200], ['state', 'Continue in this session: x', 300], ['now', 'running the suite', 400]], $got, 'task, state and now are accepted with the given at');

echo "Ordering is by insertion, not by at\n";
LaunchLedgerStore::upsert('claude', 'conv-order', [], 100);
foreach ([[900, 'a'], [100, 'b'], [500, 'c'], [100, 'd']] as [$at, $value]) {
    LaunchLedgerStore::record_event('claude', 'conv-order', 'goal', $value, $at);
}
assert_equal(['a', 'b', 'c', 'd'], array_column(triples('claude', 'conv-order'), 1), 'oldest first by insertion order');
$ids = array_column(LaunchLedgerStore::events('claude', 'conv-order'), 'id');
$sorted = $ids;
sort($sorted);
assert_equal($sorted, $ids, 'ids ascend');
assert_equal(count($ids), count(array_unique($ids)), 'ids are unique');

echo "Values are stored verbatim\n";
LaunchLedgerStore::upsert('claude', 'conv-val', [], 100);
$odd = ["O'Brien \"quoted\"", "line one\nline two", 'ünïcödé ✓', '  padded  ', str_repeat('x', 5000), '0'];
foreach ($odd as $value) {
    LaunchLedgerStore::record_event('claude', 'conv-val', 'goal', $value, 1);
}
assert_equal($odd, array_column(triples('claude', 'conv-val'), 1), 'quotes, newlines, unicode, padding, a long value and "0" round-trip');

echo "Isolation by agent and conversation\n";
LaunchLedgerStore::upsert('claude', 'shared', [], 100);
LaunchLedgerStore::upsert('codex', 'shared', [], 100);
LaunchLedgerStore::upsert('claude', 'other', [], 100);
LaunchLedgerStore::record_event('claude', 'shared', 'goal', 'claude goal', 10);
LaunchLedgerStore::record_event('codex', 'shared', 'goal', 'codex goal', 11);
LaunchLedgerStore::record_event('claude', 'other', 'goal', 'other goal', 12);
assert_equal([['goal', 'claude goal', 10]], triples('claude', 'shared'), 'claude/shared sees only its own');
assert_equal([['goal', 'codex goal', 11]], triples('codex', 'shared'), 'codex/shared sees only its own');
assert_equal([['goal', 'other goal', 12]], triples('claude', 'other'), 'another conversation is separate');
assert_equal([], triples('claude', 'never-seen'), 'an unknown conversation has no events');
assert_equal([], triples('nobody', 'shared'), 'an unknown agent has no events');

echo "Limit\n";
LaunchLedgerStore::upsert('claude', 'conv-many', [], 100);
for ($i = 1; $i <= 250; $i++) {
    LaunchLedgerStore::record_event('claude', 'conv-many', 'now', "step {$i}", $i);
}
assert_equal(200, count(LaunchLedgerStore::events('claude', 'conv-many')), 'the default limit is 200');
assert_equal(7, count(LaunchLedgerStore::events('claude', 'conv-many', 7)), 'limit 7 returns 7');
assert_equal(250, count(LaunchLedgerStore::events('claude', 'conv-many', 1000)), 'a limit above the count returns every event');
assert_equal(1, count(LaunchLedgerStore::events('claude', 'conv-many', 1)), 'limit 1 returns one event');
$limited = LaunchLedgerStore::events('claude', 'conv-many', 25);
$limitedIds = array_column($limited, 'id');
$sortedIds = $limitedIds;
sort($sortedIds);
assert_equal($sortedIds, $limitedIds, 'a limited result is still oldest first');
assert_equal(25, count(array_unique($limitedIds)), 'a limited result has no duplicates');

echo "Refused input writes nothing\n";
LaunchLedgerStore::upsert('claude', 'conv-bad', [], 100);
$before = event_count();
foreach ([
    'an unknown kind' => fn () => LaunchLedgerStore::record_event('claude', 'conv-bad', 'decided', 'x'),
    'a kind of last_commit' => fn () => LaunchLedgerStore::record_event('claude', 'conv-bad', 'last_commit', 'x'),
    'an empty kind' => fn () => LaunchLedgerStore::record_event('claude', 'conv-bad', '', 'x'),
    'a capitalised kind' => fn () => LaunchLedgerStore::record_event('claude', 'conv-bad', 'Goal', 'x'),
    'a padded kind' => fn () => LaunchLedgerStore::record_event('claude', 'conv-bad', 'goal ', 'x'),
    'an empty agent' => fn () => LaunchLedgerStore::record_event('', 'conv-bad', 'goal', 'x'),
    'an empty conversation id' => fn () => LaunchLedgerStore::record_event('claude', '', 'goal', 'x'),
    'an empty value' => fn () => LaunchLedgerStore::record_event('claude', 'conv-bad', 'goal', ''),
] as $label => $call) {
    assert_true(invalid($call), "{$label} throws InvalidArgumentException");
}
assert_equal($before, event_count(), 'no refused call wrote a row');
assert_equal([], triples('claude', 'conv-bad'), 'and the conversation has no events');

echo "Events are never pruned and have no delete path\n";
$names = array_map(static fn (ReflectionMethod $m): string => $m->getName(), (new ReflectionClass(LaunchLedgerStore::class))->getMethods(ReflectionMethod::IS_PUBLIC));
foreach (['delete', 'remove', 'prune', 'purge', 'truncate', 'clear_events'] as $word) {
    assert_equal([], array_values(array_filter($names, static fn (string $n): bool => stripos($n, $word) !== false)), "no public method name contains {$word}");
}
foreach (['record_event', 'events', 'end_state_for'] as $method) {
    assert_true(in_array($method, $names, true), "public method {$method} exists");
}
$beforeReset = event_count();
SqliteDb::reset_connections_for_tests();
assert_equal(250, count(LaunchLedgerStore::events('claude', 'conv-many', 1000)), 'events survive a new connection');
assert_equal($beforeReset, event_count(), 'and the row count is unchanged');
$sessions = new PDO('sqlite:' . getenv('SESSIONS_SQLITE_FILE'));
assert_equal(false, $sessions->query("SELECT name FROM sqlite_master WHERE type='table' AND name='ledger_events'")->fetchColumn(), 'the sessions database has no ledger_events table');

echo "The real ledger file is never used\n";
assert_true(getenv('LEDGER_SQLITE_FILE') === $ledgerFile && str_starts_with($ledgerFile, sys_get_temp_dir() . '/sessioneer-test-state-'), 'the test ledger lives under its own temp root');

test_exit();
