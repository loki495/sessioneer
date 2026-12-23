<?php

declare(strict_types=1);

/** HostAgent\Stores\LaunchLedgerStore: the persistent launch_ledger table (upsert, archive marks, read, find, list). */

require __DIR__ . '/lib/session_state.php';

use HostAgent\Stores\LaunchLedgerStore;
use HostAgent\Stores\SqliteDb;

$root = state_env('ledger');
putenv('LEDGER_SQLITE_FILE=' . $root . '/ledger.sqlite');

function ledger_throws(callable $fn): bool
{
    try {
        $fn();
    } catch (InvalidArgumentException) {
        return true;
    }
    return false;
}

function ledger_count(): int
{
    $pdo = new PDO('sqlite:' . getenv('LEDGER_SQLITE_FILE'));
    return (int) $pdo->query('SELECT COUNT(*) FROM launch_ledger')->fetchColumn();
}

echo "Empty\n";
assert_equal(null, LaunchLedgerStore::read('claude', 'nope'), 'an unknown row reads as null');
assert_equal([], LaunchLedgerStore::find('nope'), 'find on an unknown id is an empty list');
assert_equal([], LaunchLedgerStore::list(), 'list on an empty ledger is an empty list');

echo "Insert\n";
LaunchLedgerStore::upsert('claude', 'conv-1', [
    'session_name' => 'claude-headless-1',
    'workdir' => '/w/a',
    'runtime' => 'headless',
    'model' => 'opus',
    'effort' => 'high',
    'profile' => 'work',
    'task_id' => 3032,
    'launcher' => 'cli',
    'launcher_id' => 'l-1',
    'parent' => ['agent' => 'codex', 'id' => 'p-1', 'n' => 2],
    'title' => 'First',
    'tags' => ['a', 'b'],
    'previous_conversation_id' => 'conv-0',
    'transcript_path' => '/t/1.jsonl',
], 100);
$row = LaunchLedgerStore::read('claude', 'conv-1');
assert_true(is_array($row), 'an inserted row reads back');
$columns = ['agent', 'conversation_id', 'session_name', 'workdir', 'runtime', 'model', 'effort', 'profile', 'task_id', 'launcher', 'launcher_id', 'parent', 'title', 'tags', 'previous_conversation_id', 'transcript_path', 'first_seen_at', 'last_seen_at', 'archived_at', 'end_reason', 'end_state', 'pinned_at', 'no_task_reason', 'force_archive_reason', 'force_archived_at'];
$keys = array_keys($row ?? []);
sort($keys);
$expected = $columns;
sort($expected);
assert_equal($expected, $keys, 'read returns exactly every column');
assert_equal('claude', $row['agent'], 'agent');
assert_equal('conv-1', $row['conversation_id'], 'conversation_id');
assert_equal('claude-headless-1', $row['session_name'], 'session_name');
assert_equal('/w/a', $row['workdir'], 'workdir');
assert_equal('headless', $row['runtime'], 'runtime');
assert_equal('opus', $row['model'], 'model');
assert_equal('high', $row['effort'], 'effort');
assert_equal('work', $row['profile'], 'profile');
assert_equal('cli', $row['launcher'], 'launcher');
assert_equal('l-1', $row['launcher_id'], 'launcher_id');
assert_equal('First', $row['title'], 'title');
assert_equal('conv-0', $row['previous_conversation_id'], 'previous_conversation_id');
assert_equal('/t/1.jsonl', $row['transcript_path'], 'transcript_path');
assert_equal(3032, $row['task_id'], 'task_id stays an int');
assert_equal(['agent' => 'codex', 'id' => 'p-1', 'n' => 2], $row['parent'], 'parent round-trips as an array');
assert_equal(['a', 'b'], $row['tags'], 'tags round-trip as a list');
assert_equal(100, $row['first_seen_at'], 'first_seen_at is now on insert');
assert_equal(100, $row['last_seen_at'], 'last_seen_at is now on insert');
assert_equal(null, $row['archived_at'], 'archived_at starts null');
assert_equal(null, $row['pinned_at'], 'pinned_at starts null');
assert_equal(null, $row['end_reason'], 'end_reason starts null');
assert_true(array_key_exists('end_state', $row) && $row['end_state'] === null, 'end_state starts null');

echo "Defaults\n";
LaunchLedgerStore::upsert('claude', 'conv-min', [], 150);
$min = LaunchLedgerStore::read('claude', 'conv-min');
assert_equal([], $min['tags'] ?? null, 'tags default to an empty list');
assert_true(is_array($min) && array_key_exists('parent', $min) && $min['parent'] === null, 'parent defaults to null');
assert_true(is_array($min) && array_key_exists('task_id', $min) && $min['task_id'] === null, 'task_id defaults to null');
assert_true(is_array($min) && array_key_exists('workdir', $min) && $min['workdir'] === null, 'an unset text column is null');
assert_equal(150, $min['first_seen_at'] ?? null, 'a row with no fields still gets timestamps');
LaunchLedgerStore::upsert('claude', 'conv-tags', ['tags' => []], 151);
assert_equal([], LaunchLedgerStore::read('claude', 'conv-tags')['tags'] ?? null, 'an explicit empty tags list reads as an empty list');

echo "Merge\n";
LaunchLedgerStore::upsert('claude', 'conv-1', ['title' => 'Second', 'model' => null, 'workdir' => null, 'tags' => ['c'], 'task_id' => 3033], 200);
$row = LaunchLedgerStore::read('claude', 'conv-1');
assert_equal('Second', $row['title'], 'a non-null value overwrites');
assert_equal(['c'], $row['tags'], 'a new tags list overwrites');
assert_equal(3033, $row['task_id'], 'a new task_id overwrites');
assert_equal('opus', $row['model'], 'a null never clears');
assert_equal('/w/a', $row['workdir'], 'a null never clears (workdir)');
assert_equal('claude-headless-1', $row['session_name'], 'a key not given is untouched');
assert_equal(['agent' => 'codex', 'id' => 'p-1', 'n' => 2], $row['parent'], 'parent untouched when not given');
assert_equal(100, $row['first_seen_at'], 'first_seen_at never changes');
assert_equal(200, $row['last_seen_at'], 'last_seen_at moves to now');
LaunchLedgerStore::upsert('claude', 'conv-1', ['parent' => null, 'tags' => null], 250);
$row = LaunchLedgerStore::read('claude', 'conv-1');
assert_equal(['c'], $row['tags'], 'null tags never clear');
assert_equal(['agent' => 'codex', 'id' => 'p-1', 'n' => 2], $row['parent'], 'null parent never clears');
assert_equal(250, $row['last_seen_at'], 'last_seen_at moves even when every field is null');
assert_equal(1, count(LaunchLedgerStore::find('conv-1')), 'merging keeps one row');

echo "Upsert does not touch archive columns\n";
assert_true(LaunchLedgerStore::mark_archived('claude', 'conv-1', 'user archived', 300), 'mark_archived on an existing row is true');
LaunchLedgerStore::upsert('claude', 'conv-1', ['title' => 'Third'], 400);
$row = LaunchLedgerStore::read('claude', 'conv-1');
assert_equal(300, $row['archived_at'], 'upsert leaves archived_at');
assert_equal('user archived', $row['end_reason'], 'upsert leaves end_reason');
assert_equal('Third', $row['title'], 'upsert still updates fields on an archived row');
assert_equal(400, $row['last_seen_at'], 'and moves last_seen_at');

echo "Invalid upsert writes nothing\n";
$before = ledger_count();
assert_true(ledger_throws(fn () => LaunchLedgerStore::upsert('claude', 'bad-key', ['bogus' => 'x'], 500)), 'an unknown field key throws');
assert_equal(null, LaunchLedgerStore::read('claude', 'bad-key'), 'an unknown key creates no row');
assert_true(ledger_throws(fn () => LaunchLedgerStore::upsert('claude', 'bad-mix', ['title' => 'ok', 'bogus' => 'x'], 500)), 'a valid key beside an unknown one throws');
assert_equal(null, LaunchLedgerStore::read('claude', 'bad-mix'), 'the valid key is not written either');
assert_true(ledger_throws(fn () => LaunchLedgerStore::upsert('claude', 'conv-1', ['title' => 'Changed', 'bogus' => 'x'], 600)), 'an unknown key on an existing row throws');
$row = LaunchLedgerStore::read('claude', 'conv-1');
assert_equal('Third', $row['title'], 'the existing row is unchanged');
assert_equal(400, $row['last_seen_at'], 'last_seen_at is unchanged');
assert_true(ledger_throws(fn () => LaunchLedgerStore::upsert('', 'x', [], 500)), 'an empty agent throws');
assert_true(ledger_throws(fn () => LaunchLedgerStore::upsert('claude', '', [], 500)), 'an empty conversation id throws');
assert_equal($before, ledger_count(), 'no invalid call wrote a row');

echo "mark_archived\n";
LaunchLedgerStore::upsert('claude', 'conv-2', ['title' => 'Two', 'workdir' => '/w/b', 'task_id' => 7, 'tags' => ['x']], 500);
$prior = LaunchLedgerStore::read('claude', 'conv-2');
assert_true(LaunchLedgerStore::mark_archived('claude', 'conv-2', 'quota', 600), 'mark_archived returns true for an existing row');
$row = LaunchLedgerStore::read('claude', 'conv-2');
assert_equal(600, $row['archived_at'], 'archived_at is the given now');
assert_equal('quota', $row['end_reason'], 'end_reason is stored');
$changed = $row;
$changed['archived_at'] = null;
$changed['end_reason'] = null;
assert_equal($prior, $changed, 'every other column is unchanged (last_seen_at included)');
assert_true(ledger_throws(fn () => LaunchLedgerStore::mark_archived('claude', 'conv-2', '', 700)), 'an empty reason throws');
assert_true(ledger_throws(fn () => LaunchLedgerStore::mark_archived('claude', 'conv-2', "  \t", 700)), 'a whitespace reason throws');
assert_equal('quota', LaunchLedgerStore::read('claude', 'conv-2')['end_reason'], 'a refused reason changes nothing');
$before = ledger_count();
assert_equal(false, LaunchLedgerStore::mark_archived('claude', 'ghost', 'quota', 700), 'mark_archived returns false for an unknown id');
assert_equal(null, LaunchLedgerStore::read('claude', 'ghost'), 'and creates no row');
assert_equal(false, LaunchLedgerStore::mark_archived('codex', 'conv-2', 'quota', 700), 'the agent is part of the key');
assert_equal($before, ledger_count(), 'no archive call created a row');

echo "clear_archived\n";
assert_true(LaunchLedgerStore::clear_archived('claude', 'conv-2'), 'clear_archived returns true for an existing row');
$row = LaunchLedgerStore::read('claude', 'conv-2');
assert_equal(null, $row['archived_at'], 'archived_at is cleared');
assert_equal(null, $row['end_reason'], 'end_reason is cleared');
assert_equal('Two', $row['title'], 'other columns stay');
assert_true(LaunchLedgerStore::clear_archived('claude', 'conv-2'), 'clearing an unarchived existing row is still true');
assert_equal(false, LaunchLedgerStore::clear_archived('claude', 'ghost'), 'clear_archived returns false for an unknown id');
assert_equal(null, LaunchLedgerStore::read('claude', 'ghost'), 'and creates no row');

echo "Same conversation id under two agents\n";
LaunchLedgerStore::upsert('claude', 'shared', ['title' => 'C'], 1000);
LaunchLedgerStore::upsert('codex', 'shared', ['title' => 'X'], 1001);
assert_equal('C', LaunchLedgerStore::read('claude', 'shared')['title'], 'claude row is its own');
assert_equal('X', LaunchLedgerStore::read('codex', 'shared')['title'], 'codex row is its own');
$found = LaunchLedgerStore::find('shared');
assert_equal(2, count($found), 'find returns both agents');
$agents = array_column($found, 'agent');
sort($agents);
assert_equal(['claude', 'codex'], $agents, 'one row per agent');
assert_true(array_is_list($found), 'find returns a list');
LaunchLedgerStore::mark_archived('codex', 'shared', 'done', 1100);
assert_equal(null, LaunchLedgerStore::read('claude', 'shared')['archived_at'], 'archiving one agent leaves the other');

echo "List ordering\n";
$all = LaunchLedgerStore::list([], 1000);
$sorted = $all;
usort($sorted, static fn ($a, $b) => [$b['last_seen_at'], $a['conversation_id']] <=> [$a['last_seen_at'], $b['conversation_id']]);
assert_equal($sorted, $all, 'ordered by last_seen_at DESC then conversation_id ASC');
assert_equal('codex', $all[0]['agent'], 'newest row first');
assert_equal('shared', $all[0]['conversation_id'], 'newest row first (id)');

LaunchLedgerStore::upsert('tie', 'b-id', [], 2000);
LaunchLedgerStore::upsert('tie', 'a-id', [], 2000);
LaunchLedgerStore::upsert('tie', 'c-id', [], 2000);
$top = array_slice(LaunchLedgerStore::list(['agent' => 'tie']), 0, 3);
assert_equal(['a-id', 'b-id', 'c-id'], array_column($top, 'conversation_id'), 'equal last_seen_at breaks ties by conversation_id ascending');

echo "List filters\n";
LaunchLedgerStore::upsert('filt', 'f1', ['task_id' => 50, 'workdir' => '/w/x'], 3000);
LaunchLedgerStore::upsert('filt', 'f2', ['task_id' => 51, 'workdir' => '/w/x'], 3100);
LaunchLedgerStore::upsert('filt', 'f3', ['task_id' => 50, 'workdir' => '/w/xy'], 3200);
LaunchLedgerStore::upsert('other', 'f4', ['task_id' => 50, 'workdir' => '/w/x'], 3300);
LaunchLedgerStore::mark_archived('filt', 'f2', 'done', 3400);
$ids = static fn (array $rows): array => array_column($rows, 'conversation_id');

assert_equal(['f3', 'f2', 'f1'], $ids(LaunchLedgerStore::list(['agent' => 'filt'])), 'agent filter');
assert_equal(['f4', 'f3', 'f1'], $ids(LaunchLedgerStore::list(['task_id' => 50])), 'task_id filter');
assert_equal(['f4', 'f2', 'f1'], $ids(LaunchLedgerStore::list(['workdir' => '/w/x'])), 'workdir filter is an exact match');
assert_equal(['f2'], $ids(LaunchLedgerStore::list(['agent' => 'filt', 'archived' => true])), 'archived true');
assert_equal(['f4', 'f3', 'f1'], $ids(LaunchLedgerStore::list(['task_id' => 50, 'archived' => false])), 'archived false');
$archivedNames = $ids(LaunchLedgerStore::list(['archived' => false], 1000));
assert_true(!in_array('f2', $archivedNames, true), 'archived false excludes archived rows');
assert_true(in_array('f1', $archivedNames, true), 'archived false keeps live rows');
assert_equal(['f4', 'f3'], $ids(LaunchLedgerStore::list(['since' => 3200])), 'since is inclusive (last_seen_at >= since)');
assert_equal(['f2'], $ids(LaunchLedgerStore::list(['agent' => 'filt', 'task_id' => 51, 'workdir' => '/w/x', 'archived' => true, 'since' => 3100])), 'filters combine with AND');
assert_equal([], LaunchLedgerStore::list(['agent' => 'filt', 'since' => 99999]), 'a filter matching nothing is an empty list');
assert_equal([], LaunchLedgerStore::list(['task_id' => 99999]), 'unknown task id is an empty list');

echo "Unknown filter\n";
assert_true(ledger_throws(fn () => LaunchLedgerStore::list(['bogus' => 1])), 'an unknown filter throws');
assert_true(ledger_throws(fn () => LaunchLedgerStore::list(['agent' => 'filt', 'title' => 'x'])), 'an unknown filter beside a valid one throws');

echo "Limit clamping\n";
assert_equal(1, count(LaunchLedgerStore::list([], 0)), 'limit 0 behaves as 1');
assert_equal(1, count(LaunchLedgerStore::list([], -5)), 'a negative limit behaves as 1');
assert_equal(1, count(LaunchLedgerStore::list(['agent' => 'filt'], 1)), 'limit 1 returns one of several');
assert_equal(2, count(LaunchLedgerStore::list(['agent' => 'filt'], 2)), 'limit 2 returns two');
assert_equal(['f3'], $ids(LaunchLedgerStore::list(['agent' => 'filt'], 0)), 'limit 0 returns the newest row');

for ($i = 0; $i < 1100; $i++) {
    LaunchLedgerStore::upsert('bulk', sprintf('b%04d', $i), [], 10000 + $i);
}
assert_equal(100, count(LaunchLedgerStore::list(['agent' => 'bulk'])), 'the default limit is 100');
assert_equal(1000, count(LaunchLedgerStore::list(['agent' => 'bulk'], 5000)), 'limit 5000 behaves as 1000');
assert_equal(1000, count(LaunchLedgerStore::list(['agent' => 'bulk'], 1000)), 'limit 1000 returns 1000');
assert_equal(7, count(LaunchLedgerStore::list(['agent' => 'bulk'], 7)), 'limit 7 returns 7');

echo "Persistence and location\n";
$beforeReset = ledger_count();
SqliteDb::reset_connections_for_tests();
assert_equal('Third', LaunchLedgerStore::read('claude', 'conv-1')['title'] ?? null, 'rows survive a new connection');
assert_equal($beforeReset, ledger_count(), 'row count is unchanged after the reset');
$ledgerFile = (string) getenv('LEDGER_SQLITE_FILE');
assert_true($ledgerFile !== '' && $ledgerFile !== getenv('SESSIONS_SQLITE_FILE'), 'the ledger file is not the sessions file');
assert_true(is_file($ledgerFile), 'the ledger file exists');
$pdo = new PDO('sqlite:' . $ledgerFile);
assert_equal('launch_ledger', $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='launch_ledger'")->fetchColumn(), 'the launch_ledger table lives in LEDGER_SQLITE_FILE');
$sessions = new PDO('sqlite:' . getenv('SESSIONS_SQLITE_FILE'));
assert_equal(false, $sessions->query("SELECT name FROM sqlite_master WHERE type='table' AND name='launch_ledger'")->fetchColumn(), 'the sessions database has no launch_ledger table');

echo "No public method deletes\n";
$names = array_map(static fn (ReflectionMethod $m): string => $m->getName(), (new ReflectionClass(LaunchLedgerStore::class))->getMethods(ReflectionMethod::IS_PUBLIC));
assert_true($names !== [], 'the class has public methods');
foreach (['delete', 'remove', 'prune', 'purge', 'truncate'] as $word) {
    $hits = array_filter($names, static fn (string $n): bool => stripos($n, $word) !== false);
    assert_equal([], array_values($hits), "no public method name contains {$word}");
}
foreach (['upsert', 'mark_archived', 'clear_archived', 'read', 'find', 'list'] as $method) {
    assert_true(in_array($method, $names, true), "public method {$method} exists");
}

test_exit();
