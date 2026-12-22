<?php

declare(strict_types=1);

/**
 * The ledger read surface on the host (ledger step 5): LaunchLedgerStore::find_by_session_name() and the
 * host actions ledger_list and ledger_show (HostAgent\Launch\LedgerService, dispatched from
 * host-agent/lib/Sessions.php dispatch_action()).
 *
 * Covers, against an isolated ledger file and sidecar dir:
 *  - find_by_session_name: exact match, newest last_seen_at first, across agents, empty name is [];
 *  - ledger_list: no filter, each filter alone (task_id, workdir, since inclusive, archived true/false, agent),
 *    filters combined, limit (default, lower, upper bound), newest-first order, empty result, extra request
 *    keys ignored, and every validation error (wrong type or out of range) naming its key;
 *  - ledger_show: found by conversation id and by session name, a conversation id wins over a session name,
 *    newest row wins for a repeated session name, several agents on one conversation id (refused naming the
 *    agents, resolved by `agent`), events oldest first, events_limit and its validation, an empty target, an
 *    unknown target;
 *  - rows whose sidecar is gone (delete_sidecar, prune, a never-mirrored upsert) are still listed and shown,
 *    with their events;
 *  - dispatch_action routes both actions to LedgerService.
 *
 * No tmux, no claude and no network: the stores and the host action dispatcher only. The CLI side is
 * test_cli_ledger.php; the launch_show fallback is test_ledger_show_fallback.php.
 */

require __DIR__ . '/lib/session_state.php';

$root = state_env('ledger-read');
putenv('LEDGER_SQLITE_FILE=' . $root . '/ledger.sqlite');
putenv('SESSIONEER_DEBUG');
require_once dirname(__DIR__) . '/host-agent/lib/Sessions.php';

use HostAgent\Launch\LedgerService;
use HostAgent\Stores\LaunchLedgerStore;
use HostAgent\Stores\SidecarStore;

/** Runs a call and returns its value; a missing class or method shows as an error marker so each assertion fails on its own instead of aborting the file. */
function attempt(callable $fn): mixed
{
    try {
        return $fn();
    } catch (Throwable $e) {
        return ['<error>' => $e::class . ': ' . $e->getMessage()];
    }
}

/** @return list<array<string, mixed>> the store's rows for a session name; a missing method shows as one marker row. */
function by_name(string $name): array
{
    $rows = attempt(static fn (): array => LaunchLedgerStore::find_by_session_name($name));

    return array_key_exists('<error>', $rows) ? [['agent' => '<error>', 'conversation_id' => (string)$rows['<error>']]] : $rows;
}

function lst(array $request = []): array
{
    $reply = attempt(static fn (): array => LedgerService::list($request));

    return is_array($reply) ? $reply : ['<error>' => 'not an array'];
}

function show(array $request): array
{
    $reply = attempt(static fn (): array => LedgerService::show($request));

    return is_array($reply) ? $reply : ['<error>' => 'not an array'];
}

/** @return list<string> the conversation ids of a list reply, in reply order; ['<not ok>'] when the reply is not ok. */
function conv_ids(array $reply): array
{
    return ($reply['ok'] ?? null) === true ? array_map(static fn (array $r): string => (string)$r['conversation_id'], $reply['rows'] ?? []) : ['<not ok: ' . json_encode($reply) . '>'];
}

/** @return list<array{string, string}> kind and value of each event of a show reply, in reply order. */
function ev_pairs(array $reply): array
{
    return array_map(static fn (array $e): array => [(string)$e['kind'], (string)$e['value']], $reply['events'] ?? []);
}

/** Asserts the reply is a refusal whose message names $key. */
function assert_refused(array $reply, string $key, string $what): void
{
    assert_equal(false, $reply['ok'] ?? null, "{$what}: ok is false");
    assert_true(is_string($reply['message'] ?? null) && str_contains($reply['message'], $key), "{$what}: the message names '{$key}' (got " . var_export($reply['message'] ?? null, true) . ')');
    assert_true(!array_key_exists('rows', $reply) && !array_key_exists('row', $reply), "{$what}: no data in a refusal");
}

// Fixed clock values: last_seen_at is whatever `now` the row was last upserted with.
LaunchLedgerStore::upsert('claude', 'conv-a', ['session_name' => 'claude-headless-1', 'workdir' => '/w/a', 'task_id' => 3036, 'title' => 'Alpha', 'tags' => ['alpha', 'beta'], 'runtime' => 'headless'], 1000);
LaunchLedgerStore::upsert('claude', 'conv-b', ['session_name' => 'claude-headless-2', 'workdir' => '/w/a', 'task_id' => 3036, 'title' => 'Bravo'], 3000);
LaunchLedgerStore::mark_archived('claude', 'conv-b', 'killed', 3500);
LaunchLedgerStore::upsert('codex', 'conv-c', ['session_name' => 'thr-c', 'workdir' => '/w/b', 'task_id' => 3040, 'title' => 'Charlie'], 2000);
LaunchLedgerStore::upsert('claude', 'conv-d', ['session_name' => 'claude-headless-4', 'workdir' => '/w/b', 'title' => 'Delta'], 4000);
LaunchLedgerStore::upsert('claude', 'dup-1', ['session_name' => 'dup-name', 'workdir' => '/w/dup'], 500);
LaunchLedgerStore::upsert('claude', 'dup-2', ['session_name' => 'dup-name', 'workdir' => '/w/dup'], 600);
LaunchLedgerStore::upsert('claude', 'shared-1', ['session_name' => 'claude-headless-5', 'workdir' => '/w/s'], 700);
LaunchLedgerStore::upsert('codex', 'shared-1', ['session_name' => 'thr-shared', 'workdir' => '/w/s'], 800);
LaunchLedgerStore::upsert('claude', 'agentname-claude', ['session_name' => 'agentname'], 100);
LaunchLedgerStore::upsert('codex', 'agentname-codex', ['session_name' => 'agentname'], 200);
LaunchLedgerStore::upsert('claude', 'collide', ['session_name' => 'other-name'], 900);
LaunchLedgerStore::upsert('claude', 'collide-holder', ['session_name' => 'collide'], 9000);

$everyone = ['collide-holder', 'conv-d', 'conv-b', 'conv-c', 'conv-a', 'collide', 'shared-1', 'shared-1', 'dup-2', 'dup-1', 'agentname-codex', 'agentname-claude'];

echo "LaunchLedgerStore::find_by_session_name\n";
$found = by_name('dup-name');
assert_equal(['dup-2', 'dup-1'], array_map(static fn (array $r): string => (string)($r['conversation_id'] ?? '?'), $found), 'rows sharing a session name come newest last_seen_at first');
assert_equal(LaunchLedgerStore::read('claude', 'dup-2'), $found[0] ?? null, 'a found row is the same shape read() returns');
$agents = by_name('agentname');
assert_equal(['codex', 'claude'], array_map(static fn (array $r): string => (string)($r['agent'] ?? '?'), $agents), 'rows of different agents with one session name are all returned, newest first');
assert_equal(['conv-a'], array_map(static fn (array $r): string => (string)($r['conversation_id'] ?? '?'), by_name('claude-headless-1')), 'a unique name returns its one row');
assert_equal([], by_name(''), 'an empty name returns no rows');
assert_equal([], by_name('no-such-name'), 'an unknown name returns no rows');
assert_equal([], by_name('dup'), 'the match is exact, not a prefix');
assert_equal([], by_name('DUP-NAME'), 'the match is case sensitive');
assert_equal([], by_name('conv-a'), 'a conversation id is not a session name');

echo "ledger_list: no filter\n";
$all = lst();
assert_equal(true, $all['ok'] ?? null, 'ok with no filter');
assert_equal($everyone, conv_ids($all), 'every row, newest last_seen_at first');
$first = $all['rows'][0] ?? [];
assert_equal(['claude', 'collide-holder', 'collide', 9000], [$first['agent'] ?? null, $first['conversation_id'] ?? null, $first['session_name'] ?? null, $first['last_seen_at'] ?? null], 'a row carries agent, conversation id, session name and last_seen_at');
$rowB = array_values(array_filter($all['rows'] ?? [], static fn (array $r): bool => ($r['conversation_id'] ?? '') === 'conv-b'))[0] ?? [];
assert_equal([3036, '/w/a', 'Bravo', 3500, 'killed', 3000], [$rowB['task_id'] ?? null, $rowB['workdir'] ?? null, $rowB['title'] ?? null, $rowB['archived_at'] ?? null, $rowB['end_reason'] ?? null, $rowB['first_seen_at'] ?? null], 'a row carries task, workdir, title and its archive facts');
$rowA = array_values(array_filter($all['rows'] ?? [], static fn (array $r): bool => ($r['conversation_id'] ?? '') === 'conv-a'))[0] ?? [];
assert_equal(['alpha', 'beta'], $rowA['tags'] ?? null, 'tags come back as a list');
assert_equal(true, array_key_exists('archived_at', $rowA) && $rowA['archived_at'] === null, 'a live row has a null archived_at');
assert_equal([true, $all], [(lst(['action' => 'ledger_list', 'from' => 'cc-self'])['ok'] ?? null), lst(['action' => 'ledger_list', 'from' => 'cc-self'])], 'extra request keys (action, from) are ignored');

echo "ledger_list: each filter\n";
assert_equal(['conv-b', 'conv-a'], conv_ids(lst(['task_id' => 3036])), 'task_id keeps only that task, newest first');
assert_equal(['conv-c'], conv_ids(lst(['task_id' => 3040])), 'task_id of another task');
assert_equal([], conv_ids(lst(['task_id' => 99999])), 'a task with no rows gives an empty list');
assert_equal(['conv-d', 'conv-c'], conv_ids(lst(['workdir' => '/w/b'])), 'workdir keeps only that workdir');
assert_equal([], conv_ids(lst(['workdir' => '/w'])), 'workdir is an exact match, not a prefix');
assert_equal(['collide-holder', 'conv-d', 'conv-b', 'conv-c'], conv_ids(lst(['since' => 2000])), 'since is inclusive: a row last seen exactly at it is kept');
assert_equal(['collide-holder', 'conv-d', 'conv-b'], conv_ids(lst(['since' => 2001])), 'since drops rows last seen before it');
assert_equal($everyone, conv_ids(lst(['since' => 0])), 'since 0 keeps every row');
assert_equal([], conv_ids(lst(['since' => 99999])), 'a since past every row gives an empty list');
assert_equal(['conv-b'], conv_ids(lst(['archived' => true])), 'archived true returns archived rows only');
assert_equal(array_values(array_diff($everyone, ['conv-b'])), conv_ids(lst(['archived' => false])), 'archived false returns live rows only');
assert_equal(['conv-c', 'shared-1', 'agentname-codex'], conv_ids(lst(['agent' => 'codex'])), 'agent keeps only that agent');
assert_equal([], conv_ids(lst(['agent' => 'ollama'])), 'an agent with no rows gives an empty list');

echo "ledger_list: filters combined and the limit\n";
assert_equal(['conv-a'], conv_ids(lst(['task_id' => 3036, 'archived' => false])), 'task_id and archived false');
assert_equal(['conv-b'], conv_ids(lst(['agent' => 'claude', 'workdir' => '/w/a', 'since' => 2000])), 'agent, workdir and since together');
assert_equal([], conv_ids(lst(['task_id' => 3040, 'agent' => 'claude'])), 'filters narrow each other: no claude row for task 3040');
assert_equal(['collide-holder', 'conv-d'], conv_ids(lst(['limit' => 2])), 'limit cuts the newest-first list');
assert_equal(['collide-holder'], conv_ids(lst(['limit' => 1])), 'limit 1 is the lower bound');
assert_equal(['conv-b'], conv_ids(lst(['task_id' => 3036, 'limit' => 1])), 'limit applies after the filters');
assert_equal($everyone, conv_ids(lst(['limit' => 1000])), 'limit 1000 is the upper bound');
for ($i = 0; $i < 100; $i++) {
    LaunchLedgerStore::upsert('claude', 'bulk-' . $i, ['workdir' => '/w/bulk'], 10000 + $i);
}
assert_equal(100, count(lst()['rows'] ?? []), 'the default limit is 100');
assert_equal('bulk-99', lst()['rows'][0]['conversation_id'] ?? null, 'the default page starts at the newest row');
assert_equal(112, count(lst(['limit' => 1000])['rows'] ?? []), 'a higher limit returns the rest');
assert_equal(['bulk-99', 'bulk-98'], conv_ids(lst(['workdir' => '/w/bulk', 'limit' => 2])), 'newest first inside a filter too');

echo "ledger_list: validation\n";
foreach ([
    'task_id' => [0, -1, '3036', 1.5, true, [3036]],
    'workdir' => ['', 5, true, ['/w/a']],
    'since' => [-1, '2026-01-01', 1.5, true],
    'archived' => ['yes', 1, 0, 'true'],
    'agent' => ['', 5, true, ['claude']],
    'limit' => [0, -5, 1001, '10', 1.5, true],
] as $key => $bad) {
    foreach ($bad as $value) {
        assert_refused(lst([$key => $value]), $key, "{$key} = " . json_encode($value));
    }
}
assert_refused(lst(['task_id' => 3036, 'limit' => 0]), 'limit', 'a good filter beside a bad limit');
assert_refused(lst(['task_id' => 0, 'agent' => 'claude']), 'task_id', 'a good filter beside a bad task_id');

echo "ledger_show: found by conversation id or session name\n";
LaunchLedgerStore::record_event('claude', 'conv-a', 'goal', 'Ship the read surface', 1100);
LaunchLedgerStore::record_event('claude', 'conv-a', 'now', 'writing tests', 1200);
LaunchLedgerStore::record_event('claude', 'conv-a', 'state', 'Continue in this session: tests', 1300);
$byId = show(['target' => 'conv-a']);
assert_equal(true, $byId['ok'] ?? null, 'a conversation id is found');
assert_equal(['claude', 'conv-a', 'claude-headless-1', 3036, 'Alpha', ['alpha', 'beta']], [$byId['row']['agent'] ?? null, $byId['row']['conversation_id'] ?? null, $byId['row']['session_name'] ?? null, $byId['row']['task_id'] ?? null, $byId['row']['title'] ?? null, $byId['row']['tags'] ?? null], 'the reply carries the whole row');
assert_equal([['goal', 'Ship the read surface'], ['now', 'writing tests'], ['state', 'Continue in this session: tests']], ev_pairs($byId), 'events come oldest first');
assert_equal([1100, 1200, 1300], array_map(static fn (array $e): int => (int)$e['at'], $byId['events'] ?? []), 'each event keeps its time');
$byName = show(['target' => 'claude-headless-1']);
assert_equal(['conv-a', ev_pairs($byId)], [$byName['row']['conversation_id'] ?? null, ev_pairs($byName)], 'a session name finds the same row and events');
assert_equal(['conv-a'], [show(['target' => 'conv-a', 'agent' => 'claude'])['row']['conversation_id'] ?? null], 'an agent that matches changes nothing');
assert_equal(false, show(['target' => 'conv-a', 'agent' => 'codex'])['ok'] ?? null, 'an agent that does not match finds nothing');
assert_equal('conv-a', show(['target' => 'conv-a', 'action' => 'ledger_show', 'from' => 'cc-self'])['row']['conversation_id'] ?? null, 'extra request keys (action, from) are ignored');
$noEvents = show(['target' => 'conv-d']);
assert_equal([true, []], [$noEvents['ok'] ?? null, $noEvents['events'] ?? '<missing>'], 'a row with no events has an empty events list');
assert_equal('conv-b', show(['target' => 'conv-b'])['row']['conversation_id'] ?? null, 'an archived row is found');
assert_equal(3500, show(['target' => 'conv-b'])['row']['archived_at'] ?? null, 'and shows when it was archived');

echo "ledger_show: ordering and ambiguity\n";
assert_equal('dup-2', show(['target' => 'dup-name'])['row']['conversation_id'] ?? null, 'a session name on several rows resolves to the newest');
assert_equal('collide', show(['target' => 'collide'])['row']['conversation_id'] ?? null, 'a conversation id wins over another row\'s session name');
assert_equal('codex', show(['target' => 'agentname'])['row']['agent'] ?? null, 'a session name shared by two agents resolves to the newest row');
assert_equal('claude', show(['target' => 'agentname', 'agent' => 'claude'])['row']['agent'] ?? null, 'agent picks the older row of a shared session name');
$ambiguous = show(['target' => 'shared-1']);
assert_equal(false, $ambiguous['ok'] ?? null, 'a conversation id held by two agents is refused without agent');
assert_true(str_contains((string)($ambiguous['message'] ?? ''), 'claude') && str_contains((string)($ambiguous['message'] ?? ''), 'codex'), 'the refusal names both agents (got ' . var_export($ambiguous['message'] ?? null, true) . ')');
assert_true(!array_key_exists('row', $ambiguous), 'and returns no row');
LaunchLedgerStore::record_event('claude', 'shared-1', 'goal', 'claude side', 1);
LaunchLedgerStore::record_event('codex', 'shared-1', 'goal', 'codex side', 2);
$sharedClaude = show(['target' => 'shared-1', 'agent' => 'claude']);
$sharedCodex = show(['target' => 'shared-1', 'agent' => 'codex']);
assert_equal(['claude', 'claude-headless-5', [['goal', 'claude side']]], [$sharedClaude['row']['agent'] ?? null, $sharedClaude['row']['session_name'] ?? null, ev_pairs($sharedClaude)], 'agent claude resolves the ambiguity to the claude row and its own events');
assert_equal(['codex', 'thr-shared', [['goal', 'codex side']]], [$sharedCodex['row']['agent'] ?? null, $sharedCodex['row']['session_name'] ?? null, ev_pairs($sharedCodex)], 'agent codex resolves it to the codex row and its own events');

echo "ledger_show: events_limit\n";
foreach (['e1', 'e2', 'e3', 'e4', 'e5'] as $i => $value) {
    LaunchLedgerStore::record_event('claude', 'conv-d', 'now', $value, 5000 + $i);
}
assert_equal(5, count(show(['target' => 'conv-d'])['events'] ?? []), 'every event is returned by default (under the 200 limit)');
$limited = show(['target' => 'conv-d', 'events_limit' => 3]);
assert_equal(3, count($limited['events'] ?? []), 'events_limit caps the number of events');
$times = array_map(static fn (array $e): int => (int)$e['at'], $limited['events'] ?? []);
$sorted = $times;
sort($sorted);
assert_true($times !== [] && $sorted === $times, 'a capped list is still oldest first');
assert_equal(1, count(show(['target' => 'conv-d', 'events_limit' => 1])['events'] ?? []), 'events_limit 1 is the lower bound');
assert_equal(5, count(show(['target' => 'conv-d', 'events_limit' => 1000])['events'] ?? []), 'events_limit 1000 is the upper bound');
foreach ([0, -1, 1001, '5', 1.5, true, [5]] as $value) {
    assert_refused(show(['target' => 'conv-d', 'events_limit' => $value]), 'events_limit', 'events_limit = ' . json_encode($value));
}
for ($i = 0; $i < 205; $i++) {
    LaunchLedgerStore::record_event('claude', 'conv-d', 'now', 'bulk-' . $i, 6000 + $i);
}
assert_equal(200, count(show(['target' => 'conv-d'])['events'] ?? []), 'the default events_limit is 200');
assert_equal(210, count(show(['target' => 'conv-d', 'events_limit' => 1000])['events'] ?? []), 'a higher events_limit returns them all');

echo "ledger_show: nothing to show\n";
foreach ([[], ['target' => ''], ['target' => '', 'events_limit' => 5]] as $i => $request) {
    $reply = show($request);
    assert_equal([false, 'Needs a session name or conversation id'], [$reply['ok'] ?? null, $reply['message'] ?? null], 'no or an empty target (case ' . $i . ') asks for a session name or conversation id');
}
assert_equal([false, "No ledger row found for 'no-such-thing'"], [show(['target' => 'no-such-thing'])['ok'] ?? null, show(['target' => 'no-such-thing'])['message'] ?? null], 'an unknown target names itself in the refusal');
assert_equal([false, "No ledger row found for 'conv-a'"], [show(['target' => 'conv-a', 'agent' => 'ollama'])['ok'] ?? null, show(['target' => 'conv-a', 'agent' => 'ollama'])['message'] ?? null], 'a target that exists only under another agent is not found');
assert_equal(false, show(['target' => 12345])['ok'] ?? null, 'a non-string target is refused');

echo "Rows whose sidecar is gone are still read\n";
$sidecarFor = static fn (string $conv): array => ['workdir' => '/w/gone', 'spawned_at' => 1000, 'agent_session_id' => $conv, 'spawned_by_app' => true, 'agent' => 'claude', 'runtime' => 'headless', 'title' => 'Gone soon', 'profile' => null];
SidecarStore::write_sidecar('claude-headless-77', $sidecarFor('conv-gone'));
SidecarStore::set_task_id('claude-headless-77', 3036);
LaunchLedgerStore::record_event('claude', 'conv-gone', 'goal', 'outlive the sidecar');
assert_equal(null, LaunchLedgerStore::read('claude', 'conv-gone')['archived_at'], 'while its sidecar exists the row is live');
SidecarStore::delete_sidecar('claude-headless-77', 'killed by user');
assert_equal(null, SidecarStore::read_sidecar('claude-headless-77'), 'the sidecar is gone');
$gone = show(['target' => 'conv-gone']);
assert_equal(true, $gone['ok'] ?? null, 'a deleted session is found by conversation id');
assert_equal(['claude-headless-77', 3036, 'killed by user', true], [$gone['row']['session_name'] ?? null, $gone['row']['task_id'] ?? null, $gone['row']['end_reason'] ?? null, is_int($gone['row']['archived_at'] ?? null)], 'with its session name, task and archive reason');
assert_equal([['goal', 'outlive the sidecar']], ev_pairs($gone), 'and its events');
assert_equal('conv-gone', show(['target' => 'claude-headless-77'])['row']['conversation_id'] ?? null, 'a deleted session is found by its old session name too');
assert_true(in_array('conv-gone', conv_ids(lst(['archived' => true])), true), 'it is listed as archived');
assert_true(!in_array('conv-gone', conv_ids(lst(['archived' => false])), true), 'and not as live');
assert_true(in_array('conv-gone', conv_ids(lst(['task_id' => 3036])), true), 'and listed under its task');

SidecarStore::write_sidecar('orphan-tmux-1', ['workdir' => '/w/orphan', 'spawned_at' => 1000, 'agent_session_id' => 'conv-pruned', 'spawned_by_app' => true, 'agent' => 'claude', 'runtime' => null, 'title' => 'Orphan', 'profile' => null]);
SidecarStore::prune_orphaned_sidecars([]);
assert_equal(null, SidecarStore::read_sidecar('orphan-tmux-1'), 'a pruned sidecar is gone');
$pruned = show(['target' => 'conv-pruned']);
assert_equal([true, 'orphan-tmux-1', '/w/orphan'], [$pruned['ok'] ?? null, $pruned['row']['session_name'] ?? null, $pruned['row']['workdir'] ?? null], 'a pruned session is still found');
assert_true(in_array('conv-pruned', conv_ids(lst(['workdir' => '/w/orphan'])), true), 'and still listed');

echo "dispatch_action routes both actions\n";
assert_equal(lst(['task_id' => 3036]), attempt(static fn (): array => dispatch_action(['action' => 'ledger_list', 'task_id' => 3036])), 'ledger_list gives what LedgerService::list gives');
assert_equal(show(['target' => 'conv-a']), attempt(static fn (): array => dispatch_action(['action' => 'ledger_show', 'target' => 'conv-a'])), 'ledger_show gives what LedgerService::show gives');
$refusedList = attempt(static fn (): array => dispatch_action(['action' => 'ledger_list', 'limit' => 0]));
assert_equal(false, $refusedList['ok'] ?? null, 'a refusal travels through the dispatcher');
assert_true(str_contains((string)($refusedList['message'] ?? ''), 'limit'), 'and still names the key (got ' . var_export($refusedList['message'] ?? null, true) . ')');
assert_equal('Needs a session name or conversation id', attempt(static fn (): array => dispatch_action(['action' => 'ledger_show']))['message'] ?? null, 'ledger_show with no target is refused through the dispatcher');

test_exit();
