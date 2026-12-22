<?php

declare(strict_types=1);

/**
 * SessionStateStore -> LaunchLedgerStore feed (ledger step 4): the goal, task,
 * state and now lines a conversation records become ledger events, and its
 * final status line becomes the ledger row's end_state.
 *
 * Covers, against an isolated sessions db, sidecar dir and ledger file:
 *  - merge() and update() report each of goal/task/state/now whose stored value
 *    actually changed (new row or different value), with the same `at`, and
 *    never an unchanged value, a null removal or any other field;
 *  - the end_state of every ledger row of the conversation follows the state
 *    field; an unmapped state or the removal of state leaves it alone;
 *  - rows of two agents sharing one conversation id both get the events; a
 *    conversation with no ledger row records nothing; an archived row still does;
 *  - events and end_state survive delete_sidecar, prune and a rebuilt sessions db;
 *  - a ledger failure is logged and never fails or rolls back the state write,
 *    and is rethrown with SESSIONEER_DEBUG=1 once the write is committed;
 *  - the real Stop hook feeds the ledger end to end.
 *
 * No tmux, no claude and no network: the stores and one hook subprocess.
 * Store-level behaviour (record_event, events, end_state_for, schema) is
 * test_launch_ledger_events_store.php.
 */

require __DIR__ . '/lib/session_state.php';

use HostAgent\Stores\LaunchLedgerStore;
use HostAgent\Stores\SessionStateStore;
use HostAgent\Stores\SidecarStore;
use HostAgent\Stores\SqliteDb;

$root = state_env('ledger-events');
$ledgerFile = $root . '/ledger.sqlite';
putenv('LEDGER_SQLITE_FILE=' . $ledgerFile);
putenv('SESSIONEER_DEBUG');
$errorLog = $root . '/php-error.log';
touch($errorLog);
ini_set('error_log', $errorLog);
ini_set('log_errors', '1');
// Creates the ledger file and schema so the raw PDO helpers below can read it.
LaunchLedgerStore::read('claude', 'schema-init');

function ledger_pdo(): PDO
{
    return new PDO('sqlite:' . getenv('LEDGER_SQLITE_FILE'));
}

function ledger_rows(): int
{
    return (int) ledger_pdo()->query('SELECT COUNT(*) FROM launch_ledger')->fetchColumn();
}

function event_rows(): int
{
    return (int) ledger_pdo()->query('SELECT COUNT(*) FROM ledger_events')->fetchColumn();
}

/** The conversation's events as [kind, value, at], oldest first; a missing feature shows as a marker row instead of aborting the file. */
function evs(string $id, string $agent = 'claude'): array
{
    try {
        return array_map(static fn (array $e): array => [$e['kind'], $e['value'], $e['at']], LaunchLedgerStore::events($agent, $id));
    } catch (Throwable $e) {
        return [['<error>', $e->getMessage(), 0]];
    }
}

/** The events as a list sorted by kind, for assertions about one merge that must not depend on field order. */
function evs_sorted(string $id, string $agent = 'claude'): array
{
    $list = evs($id, $agent);
    usort($list, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
    return $list;
}

function end_state(string $id, string $agent = 'claude'): mixed
{
    $row = LaunchLedgerStore::read($agent, $id);
    return $row !== null && array_key_exists('end_state', $row) ? $row['end_state'] : '<missing>';
}

function throws(callable $fn): ?Throwable
{
    try {
        $fn();
    } catch (Throwable $e) {
        return $e;
    }
    return null;
}

function log_size(): int
{
    clearstatcache();
    return (int) filesize($GLOBALS['errorLog']);
}

/** @return array<string, mixed> */
function base_sidecar(string $conv, array $extra = []): array
{
    return $extra + ['workdir' => '/w/base', 'spawned_at' => 1000, 'agent_session_id' => $conv, 'spawned_by_app' => true, 'agent' => 'claude', 'runtime' => null, 'title' => 'Base', 'profile' => 'work'];
}

function said(string $text): array
{
    return ['type' => 'assistant', 'message' => ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => $text]]]];
}

echo "A new conversation: every recorded line is an event\n";
LaunchLedgerStore::upsert('claude', 'c1', [], 100);
assert_equal(null, end_state('c1'), 'the row starts with no end_state');
SessionStateStore::merge('c1', ['goal' => 'Ship the ledger', 'task' => 3035, 'state' => 'Continue in this session: write tests', 'now' => 'writing tests'], 500);
assert_equal(
    [['goal', 'Ship the ledger', 500], ['now', 'writing tests', 500], ['state', 'Continue in this session: write tests', 500], ['task', '3035', 500]],
    evs_sorted('c1'),
    'goal, task, state and now each give an event with the given at; the task is its decimal string and no value is JSON-quoted'
);
assert_equal(4, count(evs('c1')), 'four events, one per field');
assert_equal('continue here', end_state('c1'), 'a mapped state sets end_state');
assert_equal(['Ship the ledger', 3035], [state_value('c1', 'goal'), state_value('c1', 'task')], 'and the session_state rows are written as before');

echo "Only a changed value is an event\n";
SessionStateStore::merge('c1', ['goal' => 'Ship the ledger', 'task' => 3035, 'state' => 'Continue in this session: write tests', 'now' => 'writing tests'], 600);
assert_equal(4, count(evs('c1')), 'merging identical values records nothing');
assert_equal(500, SessionStateStore::read('c1')['goal']['at'] ?? null, 'and session_state keeps the old at');
assert_equal('continue here', end_state('c1'), 'end_state is unchanged');
SessionStateStore::merge('c1', ['goal' => 'Ship the ledger events', 'now' => 'writing tests'], 700);
assert_equal(5, count(evs('c1')), 'one changed field among unchanged ones adds exactly one event');
assert_equal(['goal', 'Ship the ledger events', 700], evs('c1')[4] ?? null, 'it is the changed field, with the new at');
SessionStateStore::merge('c1', ['task' => 3036], 800);
assert_equal(['task', '3036', 800], evs('c1')[5] ?? null, 'a changed task is an event with its new decimal string');
SessionStateStore::merge('c1', ['now' => 'running the suite'], 900);
assert_equal(['now', 'running the suite', 900], evs('c1')[6] ?? null, 'a changed now is an event');
assert_equal(7, count(evs('c1')), 'and nothing else was added');

echo "Fields outside goal, task, state and now record nothing\n";
$before = count(evs('c1'));
SessionStateStore::merge('c1', [
    'decided' => 'Use SQLite',
    'last_commit' => 'abc1234 Add the thing',
    'last_test' => 'Tests: 12 passed',
    'asks' => ['Which branch?'],
    'waiting_items' => ['CI'],
], 1000);
assert_equal($before, count(evs('c1')), 'decided, last_commit, last_test, asks and waiting_items add no events');
assert_equal('Use SQLite', state_value('c1', 'decided'), 'but are stored in session_state as before');
assert_equal('continue here', end_state('c1'), 'and leave end_state alone');
SessionStateStore::merge('c1', ['decided' => 'Use SQLite WAL', 'goal' => 'Ship the ledger events'], 1100);
assert_equal($before, count(evs('c1')), 'a changed decided beside an unchanged goal still adds nothing');

echo "A null removes the field and is not an event\n";
$before = count(evs('c1'));
SessionStateStore::merge('c1', ['now' => null], 1200);
assert_true(!state_has('c1', 'now'), 'the now field is removed from session_state');
assert_equal($before, count(evs('c1')), 'its removal is not an event');
SessionStateStore::merge('c1', ['now' => 'back again'], 1300);
assert_equal(['now', 'back again', 1300], evs('c1')[$before] ?? null, 'recording the field again is a new row and so an event');
SessionStateStore::merge('c1', ['now' => 'back again'], 1400);
assert_equal($before + 1, count(evs('c1')), 'and repeating it is not');
SessionStateStore::merge('c1', ['goal' => null, 'task' => null], 1500);
assert_equal($before + 1, count(evs('c1')), 'removing goal and task adds no events');
SessionStateStore::merge('c1', ['goal' => 'Ship the ledger events'], 1600);
assert_equal(['goal', 'Ship the ledger events', 1600], evs('c1')[$before + 1] ?? null, 'the same text recorded after its removal is a new row, so an event');

echo "end_state follows the state field\n";
LaunchLedgerStore::upsert('claude', 'c2', [], 100);
foreach ([
    ['All planned work is done.', 'done'],
    ['Safe to archive this session.', 'safe to archive'],
    ['Waiting on Andres: a decision.', 'waiting on andres'],
    ['Waiting on other work: CI at noon.', 'waiting on other work'],
    ['Continue in this session: finish the tests.', 'continue here'],
    ['Continue in a different session: the reviewer.', 'continue elsewhere'],
] as $i => [$line, $expected]) {
    SessionStateStore::merge('c2', ['state' => $line], 2000 + $i);
    assert_equal($expected, end_state('c2'), "'{$line}' sets end_state to {$expected}");
    assert_equal(['state', $line, 2000 + $i], (evs('c2')[$i] ?? null), "and the state is event number " . ($i + 1));
}
assert_equal(6, count(evs('c2')), 'six state changes, six events');

echo "An unmapped state or a removed state leaves end_state alone\n";
SessionStateStore::merge('c2', ['state' => 'Done.'], 2100);
assert_equal(['state', 'Done.', 2100], evs('c2')[6] ?? null, 'an unmapped state is still an event');
assert_equal('continue elsewhere', end_state('c2'), 'but end_state keeps the last mapped value');
SessionStateStore::merge('c2', ['state' => null], 2200);
assert_equal(7, count(evs('c2')), 'removing state adds no event');
assert_equal('continue elsewhere', end_state('c2'), 'and end_state is unchanged');
SessionStateStore::merge('c2', ['state' => 'Waiting on Andres:'], 2300);
assert_equal('waiting on andres', end_state('c2'), 'a later mapped state sets it again');
SessionStateStore::merge('c2', ['goal' => 'Another goal', 'now' => 'x'], 2400);
assert_equal('waiting on andres', end_state('c2'), 'goal and now changes never touch end_state');

echo "A conversation that never recorded a state has no end_state\n";
LaunchLedgerStore::upsert('claude', 'c3', [], 100);
SessionStateStore::merge('c3', ['goal' => 'Only a goal', 'now' => 'working'], 2500);
assert_equal(null, end_state('c3'), 'end_state stays null');
assert_equal(2, count(evs('c3')), 'with its two events');

echo "update() feeds the ledger like merge()\n";
LaunchLedgerStore::upsert('claude', 'u1', [], 100);
$returned = SessionStateStore::update('u1', 'goal', static fn ($old) => 'From update', 3000);
assert_equal('From update', $returned, 'update still returns the stored value');
assert_equal([['goal', 'From update', 3000]], evs('u1'), 'a new value is an event with the given at');
SessionStateStore::update('u1', 'goal', static fn ($old) => 'From update', 3100);
assert_equal(1, count(evs('u1')), 'an unchanged value is not');
SessionStateStore::update('u1', 'goal', static fn ($old) => $old . ' v2', 3200);
assert_equal(['goal', 'From update v2', 3200], evs('u1')[1] ?? null, 'a function result that changes it is');
SessionStateStore::update('u1', 'goal', static fn ($old) => null, 3300);
assert_true(!state_has('u1', 'goal'), 'a null result removes the field');
assert_equal(2, count(evs('u1')), 'and is not an event');
SessionStateStore::update('u1', 'task', static fn ($old) => 77, 3400);
assert_equal(['task', '77', 3400], evs('u1')[2] ?? null, 'a task update is an event with its decimal string');
SessionStateStore::update('u1', 'state', static fn ($old) => 'Safe to archive this session.', 3500);
assert_equal(['state', 'Safe to archive this session.', 3500], evs('u1')[3] ?? null, 'a state update is an event');
assert_equal('safe to archive', end_state('u1'), 'and sets end_state');
SessionStateStore::update('u1', 'state', static fn ($old) => 'Nothing recognisable', 3600);
assert_equal('safe to archive', end_state('u1'), 'an unmapped state update leaves end_state');
SessionStateStore::update('u1', 'state', static fn ($old) => null, 3700);
assert_equal('safe to archive', end_state('u1'), 'removing state through update leaves end_state');
$before = count(evs('u1'));
SessionStateStore::update('u1', 'decided', static fn ($old) => 'A decision', 3800);
SessionStateStore::update('u1', 'asks', static fn ($old) => ['q'], 3900);
assert_equal($before, count(evs('u1')), 'update of decided or asks adds no events');
$seen = 'unset';
SessionStateStore::update('u1', 'now', static function ($old) use (&$seen) {
    $seen = $old;
    return 'n1';
}, 4000);
assert_equal(null, $seen, 'the callback still gets null for an absent field');
assert_equal(['now', 'n1', 4000], evs('u1')[$before] ?? null, 'and its result is an event');

echo "Without an at the event takes the same time as the stored line\n";
LaunchLedgerStore::upsert('claude', 'now1', [], 100);
$lo = time();
SessionStateStore::merge('now1', ['goal' => 'Timed']);
$hi = time();
$event = evs('now1')[0] ?? ['', '', 0];
assert_equal('Timed', $event[1], 'the event is recorded');
assert_true($event[2] >= $lo && $event[2] <= $hi, 'its at is the current time');
assert_equal(SessionStateStore::read('now1')['goal']['at'] ?? null, $event[2], 'and equals the at stored in session_state');

echo "Two agents sharing one conversation id\n";
LaunchLedgerStore::upsert('claude', 'shared', [], 100);
LaunchLedgerStore::upsert('codex', 'shared', [], 100);
LaunchLedgerStore::upsert('claude', 'not-shared', [], 100);
SessionStateStore::merge('shared', ['goal' => 'One goal', 'state' => 'All planned work is done.'], 5000);
$expected = [['goal', 'One goal', 5000], ['state', 'All planned work is done.', 5000]];
assert_equal($expected, evs_sorted('shared', 'claude'), 'the claude row gets the events');
assert_equal($expected, evs_sorted('shared', 'codex'), 'the codex row gets the same events');
assert_equal('done', end_state('shared', 'claude'), 'the claude end_state is set');
assert_equal('done', end_state('shared', 'codex'), 'the codex end_state is set');
assert_equal([], evs('not-shared'), 'a different conversation is untouched');
assert_equal(null, end_state('not-shared'), 'and so is its end_state');
SessionStateStore::merge('shared', ['goal' => 'One goal'], 5100);
assert_equal([2, 2], [count(evs('shared', 'claude')), count(evs('shared', 'codex'))], 'an unchanged goal adds nothing to either row');

echo "A conversation with no ledger row records nothing\n";
$rows = ledger_rows();
$events = event_rows();
SessionStateStore::merge('untracked', ['goal' => 'Nobody launched me', 'task' => 1, 'state' => 'All planned work is done.', 'now' => 'idle'], 6000);
SessionStateStore::update('untracked', 'goal', static fn ($old) => 'Still nobody', 6100);
assert_equal(['Still nobody', 1], [state_value('untracked', 'goal'), state_value('untracked', 'task')], 'the session_state write happens');
assert_equal($rows, ledger_rows(), 'no ledger row is created');
assert_equal($events, event_rows(), 'and no event is recorded');
assert_equal(null, throws(fn () => SessionStateStore::merge('untracked', ['goal' => 'Again'], 6200)), 'it is not an error');
assert_equal($events, event_rows(), 'not even in a repeat');

echo "An archived row still records\n";
LaunchLedgerStore::upsert('claude', 'arch', [], 100);
LaunchLedgerStore::mark_archived('claude', 'arch', 'user archived', 7000);
SessionStateStore::merge('arch', ['goal' => 'After archive', 'state' => 'Safe to archive this session.'], 7100);
assert_equal([['goal', 'After archive', 7100], ['state', 'Safe to archive this session.', 7100]], evs_sorted('arch'), 'events are recorded for an archived row');
assert_equal('safe to archive', end_state('arch'), 'and its end_state is set');
$row = LaunchLedgerStore::read('claude', 'arch');
assert_equal([7000, 'user archived'], [$row['archived_at'] ?? null, $row['end_reason'] ?? null], 'the archive marks are not touched');

echo "Events and end_state survive delete_sidecar\n";
SidecarStore::write_sidecar('sc1', base_sidecar('conv-sc1'));
assert_true(LaunchLedgerStore::read('claude', 'conv-sc1') !== null, 'the sidecar write mirrored a ledger row');
SessionStateStore::merge('conv-sc1', ['goal' => 'Sidecar goal', 'task' => 9, 'state' => 'Waiting on other work: CI', 'now' => 'waiting'], 8000);
assert_equal(4, count(evs('conv-sc1')), 'the row mirrored from a sidecar gets events');
assert_equal('waiting on other work', end_state('conv-sc1'), 'and an end_state');
$events = evs('conv-sc1');
SidecarStore::delete_sidecar('sc1', 'killed');
assert_equal(null, SidecarStore::read_sidecar('sc1'), 'the sidecar is gone');
assert_equal($events, evs('conv-sc1'), 'every event is still there');
assert_equal('waiting on other work', end_state('conv-sc1'), 'and so is the end_state');
assert_equal('killed', LaunchLedgerStore::read('claude', 'conv-sc1')['end_reason'] ?? null, 'beside the end reason');
SessionStateStore::merge('conv-sc1', ['now' => 'after the kill'], 8100);
assert_equal(['now', 'after the kill', 8100], evs('conv-sc1')[4] ?? null, 'a later line on the deleted session is still recorded');

echo "Events and end_state survive prune\n";
SidecarStore::write_sidecar('sc2', base_sidecar('conv-sc2'));
SessionStateStore::merge('conv-sc2', ['goal' => 'Prune goal', 'state' => 'All planned work is done.'], 8200);
$events = evs('conv-sc2');
SidecarStore::prune_orphaned_sidecars(['some-other-live-session']);
assert_equal(null, SidecarStore::read_sidecar('sc2'), 'the sidecar is pruned');
assert_equal($events, evs('conv-sc2'), 'every event is still there');
assert_equal('done', end_state('conv-sc2'), 'and so is the end_state');

echo "Events and end_state survive a rebuilt sessions database\n";
$snapshot = ['c1' => evs('c1'), 'c2' => evs('c2'), 'conv-sc1' => evs('conv-sc1')];
$endStates = ['c1' => end_state('c1'), 'c2' => end_state('c2'), 'conv-sc1' => end_state('conv-sc1')];
SqliteDb::reset_connections_for_tests();
foreach (['', '-wal', '-shm'] as $suffix) {
    @unlink($root . '/sessions.sqlite' . $suffix);
}
assert_equal([], SessionStateStore::read('c1'), 'the session_state rows are gone with the sessions database');
foreach ($snapshot as $id => $list) {
    assert_equal($list, evs($id), "{$id}: its events are still in the ledger");
    assert_equal($endStates[$id], end_state($id), "{$id}: and its end_state");
}
SessionStateStore::merge('c1', ['goal' => 'Ship the ledger events'], 9000);
assert_equal(['goal', 'Ship the ledger events', 9000], evs('c1')[count($snapshot['c1'])] ?? null, 'a state write on the rebuilt database appends to the same history');

echo "A failing ledger never fails the state write\n";
LaunchLedgerStore::upsert('claude', 'f1', [], 100);
$goodEvents = event_rows();
file_put_contents($root . '/a-regular-file', 'not a directory');
putenv('LEDGER_SQLITE_FILE=' . $root . '/a-regular-file/ledger.sqlite');
$before = log_size();
$thrown = throws(fn () => SessionStateStore::merge('f1', ['goal' => 'Written anyway', 'state' => 'All planned work is done.'], 10000));
assert_equal(null, $thrown === null ? null : get_class($thrown) . ': ' . $thrown->getMessage(), 'merge does not throw');
assert_equal(['Written anyway', 'All planned work is done.'], [state_value('f1', 'goal'), state_value('f1', 'state')], 'the session_state write is committed');
assert_equal(10000, SessionStateStore::read('f1')['goal']['at'] ?? null, 'with its at');
assert_true(log_size() > $before, 'the ledger failure is logged with error_log');
$before = log_size();
$returned = null;
$thrown = throws(function () use (&$returned): void {
    $returned = SessionStateStore::update('f1', 'now', static fn ($old) => 'also written', 10100);
});
assert_equal(null, $thrown === null ? null : get_class($thrown) . ': ' . $thrown->getMessage(), 'update does not throw');
assert_equal('also written', $returned, 'update still returns its value');
assert_equal('also written', state_value('f1', 'now'), 'and the write is committed');
assert_true(log_size() > $before, 'the update failure is logged too');
$before = log_size();
SessionStateStore::merge('f1', ['decided' => 'No ledger field here'], 10200);
assert_equal('No ledger field here', state_value('f1', 'decided'), 'a merge with no ledger field still works');
putenv('LEDGER_SQLITE_FILE=' . $ledgerFile);
assert_equal($goodEvents, event_rows(), 'nothing reached the healthy ledger while the broken one was set');
assert_equal([], evs('f1'), 'so the row has no events from the failed writes');
assert_equal(null, end_state('f1'), 'and no end_state');

echo "SESSIONEER_DEBUG=1 rethrows a ledger failure after the write is committed\n";
putenv('LEDGER_SQLITE_FILE=' . $root . '/a-regular-file/ledger.sqlite');
putenv('SESSIONEER_DEBUG=1');
$thrown = throws(fn () => SessionStateStore::merge('f1', ['goal' => 'Debug goal', 'state' => 'Safe to archive this session.'], 11000));
assert_true($thrown !== null, 'merge rethrows in debug mode');
assert_equal(['Debug goal', 'Safe to archive this session.'], [state_value('f1', 'goal'), state_value('f1', 'state')], 'but the state write was committed first');
assert_equal(11000, SessionStateStore::read('f1')['goal']['at'] ?? null, 'with its at');
$thrown = throws(fn () => SessionStateStore::update('f1', 'now', static fn ($old) => 'debug now', 11100));
assert_true($thrown !== null, 'update rethrows in debug mode');
assert_equal('debug now', state_value('f1', 'now'), 'and its write was committed first');
putenv('SESSIONEER_DEBUG');
putenv('LEDGER_SQLITE_FILE=' . $ledgerFile);

echo "Debug mode does not throw when the ledger works\n";
putenv('SESSIONEER_DEBUG=1');
LaunchLedgerStore::upsert('claude', 'dbg-ok', [], 100);
assert_equal(null, throws(fn () => SessionStateStore::merge('dbg-ok', ['goal' => 'Fine', 'state' => 'All planned work is done.'], 12000)), 'merge raises nothing');
assert_equal(null, throws(fn () => SessionStateStore::update('dbg-ok', 'now', static fn ($old) => 'fine', 12100)), 'update raises nothing');
assert_equal(null, throws(fn () => SessionStateStore::merge('dbg-untracked', ['goal' => 'Fine'], 12200)), 'an untracked conversation raises nothing');
assert_equal(3, count(evs('dbg-ok')), 'and the events were recorded');
putenv('SESSIONEER_DEBUG');

echo "The Stop hook feeds the ledger end to end\n";
LaunchLedgerStore::upsert('claude', 'hook-conv', [], 100);
$seq = 0;
$stop = static function (string $id, string $final, array $env = []) use ($root, &$seq): array {
    $path = $root . '/transcript-' . (++$seq) . '.jsonl';
    file_put_contents($path, json_encode(said($final)) . "\n");
    $r = run_hook('stop.php', ['session_id' => $id, 'hook_event_name' => 'Stop', 'transcript_path' => $path, 'last_assistant_message' => $final], $env + ['SESSIONEER_SELF' => 'claude-headless-1']);
    assert_equal([0, ''], [$r['exit'], $r['stdout']], "{$id}: the hook exits 0 with nothing on stdout");
    return $r;
};
$stop('hook-conv', "[work 3035 | Ledger events | feature]\nNow: wrapping up\nAll planned work is done.");
$byKind = [];
foreach (evs('hook-conv') as [$kind, $value]) {
    $byKind[$kind] = $value;
}
ksort($byKind);
assert_equal(['goal' => 'Ledger events', 'now' => 'wrapping up', 'state' => 'All planned work is done.', 'task' => '3035'], $byKind, 'the hook records goal, task, state and now as events');
assert_equal(4, count(evs('hook-conv')), 'one event each');
assert_equal('done', end_state('hook-conv'), 'and the end_state');
$stop('hook-conv', "[work 3035 | Ledger events | feature]\nNow: wrapping up\nAll planned work is done.");
assert_equal(4, count(evs('hook-conv')), 'an identical second turn adds no events');
$stop('hook-conv', "Now: asking\nWaiting on Andres: pick a branch.");
$later = array_slice(evs('hook-conv'), 4);
usort($later, static fn (array $x, array $y): int => $x[0] <=> $y[0]);
assert_equal(['now', 'asking'], array_slice($later[0] ?? [], 0, 2), 'the changed now is an event');
assert_equal(['state', 'Waiting on Andres: pick a branch.'], array_slice($later[1] ?? [], 0, 2), 'a new status line is a new state event');
assert_equal(2, count($later), 'and the unchanged goal and task are not');
assert_equal('waiting on andres', end_state('hook-conv'), 'the end_state moves with it');
$kinds = array_values(array_unique(array_column(evs('hook-conv'), 0)));
sort($kinds);
assert_equal(['goal', 'now', 'state', 'task'], $kinds, 'only goal, now, state and task kinds ever appear');

echo "A broken ledger never fails the Stop hook\n";
LaunchLedgerStore::upsert('claude', 'hook-broken', [], 100);
$stop('hook-broken', "[work 5 | Survives | feature]\nSafe to archive this session.", ['LEDGER_SQLITE_FILE' => $root . '/a-regular-file/ledger.sqlite']);
assert_equal(['Survives', 'Safe to archive this session.'], [state_value('hook-broken', 'goal'), state_value('hook-broken', 'state')], 'the hook still records the session state');
assert_equal([], evs('hook-broken'), 'while the healthy ledger has nothing for it');

echo "The real ledger file is never used\n";
assert_true(getenv('LEDGER_SQLITE_FILE') === $ledgerFile && str_starts_with($ledgerFile, sys_get_temp_dir() . '/sessioneer-test-state-'), 'the test ledger lives under its own temp root');

test_exit();
