<?php

declare(strict_types=1);

/**
 * HostAgent\Stores\SidecarStore -> LaunchLedgerStore mirroring (ledger step 2).
 *
 * Covers, against an isolated sessions db, push db and ledger file:
 *  - every sidecar mutator (write_sidecar, set_task_id, set_tags, edit_tags,
 *    set_effort, set_model, set_custom_title, set_rotation) mirrors the
 *    sidecar into launch_ledger when it has a conversation id, never erases a
 *    ledger value with a null, and clears a stale archived state;
 *  - a conversation id rebind archives the old row ('conversation replaced')
 *    and links the new one (previous_conversation_id);
 *  - delete_sidecar($name, $reason) and prune_orphaned_sidecars() archive the
 *    ledger row (never delete it), mirroring first when it was never seen;
 *  - a failing ledger never breaks a sidecar write or delete (logged), and is
 *    rethrown with SESSIONEER_DEBUG=1.
 *
 * No tmux, no claude and no network: only the stores. The callers that pass an
 * archive reason are covered by test_launch_ledger_callers_*.php.
 */

require __DIR__ . '/lib/session_state.php';

use HostAgent\Stores\LaunchLedgerStore;
use HostAgent\Stores\SessionLinkStore;
use HostAgent\Stores\SidecarStore;

$root = state_env('ledger-sidecar');
$ledgerFile = $root . '/ledger.sqlite';
putenv('LEDGER_SQLITE_FILE=' . $ledgerFile);
putenv('SESSIONEER_DEBUG');
$errorLog = $root . '/php-error.log';
touch($errorLog);
ini_set('error_log', $errorLog);
ini_set('log_errors', '1');
// Creates the ledger file and schema so the raw PDO helpers below can count rows.
LaunchLedgerStore::read('claude', 'schema-init');

function ledger_pdo(): PDO
{
    return new PDO('sqlite:' . getenv('LEDGER_SQLITE_FILE'));
}

function ledger_count(): int
{
    return (int) ledger_pdo()->query('SELECT COUNT(*) FROM launch_ledger')->fetchColumn();
}

/** Removes a ledger row behind the store's back, to prove a mutator recreates it. */
function ledger_forget(string $agent, string $id): void
{
    ledger_pdo()->prepare('DELETE FROM launch_ledger WHERE agent = ? AND conversation_id = ?')->execute([$agent, $id]);
}

function row(string $id, string $agent = 'claude'): ?array
{
    return LaunchLedgerStore::read($agent, $id);
}

/** @return array<string, mixed> */
function base_sidecar(string $conv, array $extra = []): array
{
    return $extra + [
        'workdir' => '/w/base',
        'spawned_at' => 1000,
        'agent_session_id' => $conv,
        'spawned_by_app' => true,
        'agent' => 'claude',
        'runtime' => null,
        'title' => 'Base',
        'profile' => 'work',
    ];
}

/** Reads a key without ?? so a stored null is told apart from a missing row or key. */
function val(?array $row, string $key): mixed
{
    return $row !== null && array_key_exists($key, $row) ? $row[$key] : '<missing>';
}

function log_size(): int
{
    clearstatcache();
    return (int) filesize($GLOBALS['errorLog']);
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

$parent = ['agent' => 'claude', 'profile' => 'work', 'agent_session_id' => 'parent-conv', 'name' => 'parent-name'];

echo "write_sidecar mirrors the sidecar into the ledger\n";
assert_equal(0, ledger_count(), 'the ledger starts empty');
SidecarStore::write_sidecar('s1', base_sidecar('conv-1', ['runtime' => 'headless', 'spawned_by' => $parent, 'task_id' => 3033]));
$r = row('conv-1');
assert_true(is_array($r), 'a sidecar with a conversation id gets a ledger row');
assert_equal('s1', $r['session_name'] ?? null, 'session_name is the sidecar name');
assert_equal('/w/base', $r['workdir'] ?? null, 'workdir is mirrored');
assert_equal('headless', $r['runtime'] ?? null, 'runtime is mirrored');
assert_equal('work', $r['profile'] ?? null, 'profile is mirrored');
assert_equal('Base', $r['title'] ?? null, 'title is mirrored');
assert_equal(3033, $r['task_id'] ?? null, 'task_id written with the sidecar is mirrored');
assert_equal($parent, $r['parent'] ?? null, 'spawned_by is mirrored as parent');
assert_equal(null, val($r, 'model'), 'model is null until one is set');
assert_equal(null, val($r, 'effort'), 'effort is null until one is set');
assert_equal(null, val($r, 'archived_at'), 'a live row is not archived');
assert_equal(null, val($r, 'previous_conversation_id'), 'a first conversation has no predecessor');
assert_equal(1, ledger_count(), 'exactly one row');

echo "Agent key\n";
SidecarStore::write_sidecar('s-codex', base_sidecar('conv-agent', ['agent' => 'codex']));
assert_true(row('conv-agent', 'codex') !== null, 'the sidecar agent keys the row');
assert_equal(null, row('conv-agent', 'claude'), 'no claude row for a codex sidecar');
SidecarStore::write_sidecar('s-noagent', ['workdir' => '/w/n', 'agent_session_id' => 'conv-noagent']);
assert_true(row('conv-noagent', 'claude') !== null, 'a sidecar written with no agent is a claude row');
assert_equal('/w/n', row('conv-noagent')['workdir'] ?? null, 'a minimal sidecar mirrors what it has');
assert_equal(null, val(row('conv-noagent'), 'title'), 'a missing title mirrors as null');

echo "No conversation id, no ledger row\n";
$count = ledger_count();
SidecarStore::write_sidecar('s-noconv', ['workdir' => '/w/x', 'agent' => 'claude']);
SidecarStore::write_sidecar('s-nullconv', ['workdir' => '/w/x', 'agent_session_id' => null]);
SidecarStore::write_sidecar('s-emptyconv', ['workdir' => '/w/x', 'agent_session_id' => '']);
assert_equal($count, ledger_count(), 'write_sidecar without a conversation id writes no row');
foreach (['s-noconv', 's-nullconv', 's-emptyconv'] as $name) {
    SidecarStore::set_task_id($name, 9);
    SidecarStore::set_tags($name, ['t']);
    SidecarStore::edit_tags($name, 'add', ['u']);
    SidecarStore::set_effort($name, 'high');
    SidecarStore::set_model($name, 'opus');
    SidecarStore::set_custom_title($name, 'Named');
    SidecarStore::set_rotation($name, 'a', 'b');
}
assert_equal($count, ledger_count(), 'no mutator writes a row for a sidecar with no conversation id');
assert_equal(9, SidecarStore::read_sidecar('s-noconv')['task_id'] ?? null, 'the sidecar side of those mutators still worked');

echo "Mutators on an unknown session write nothing and throw nothing new\n";
$count = ledger_count();
assert_equal(null, throws(fn () => SidecarStore::set_task_id('ghost', 5)), 'set_task_id on an unknown session does not throw');
assert_equal(null, throws(fn () => SidecarStore::set_tags('ghost', ['a'])), 'set_tags on an unknown session does not throw');
assert_equal(null, throws(fn () => SidecarStore::set_effort('ghost', 'low')), 'set_effort on an unknown session does not throw');
assert_equal(null, throws(fn () => SidecarStore::set_model('ghost', 'm')), 'set_model on an unknown session does not throw');
assert_equal(null, throws(fn () => SidecarStore::set_custom_title('ghost', 'T')), 'set_custom_title on an unknown session does not throw');
assert_equal(null, throws(fn () => SidecarStore::set_rotation('ghost', 'a', 'b')), 'set_rotation on an unknown session does not throw');
assert_true(throws(fn () => SidecarStore::edit_tags('ghost', 'add', ['a'])) instanceof InvalidArgumentException, 'edit_tags on an unknown session still throws Session not found');
assert_equal($count, ledger_count(), 'none of them created a ledger row');
assert_equal(null, throws(fn () => SidecarStore::delete_sidecar('ghost')), 'delete_sidecar on an unknown session does not throw');
assert_equal(null, throws(fn () => SidecarStore::delete_sidecar('ghost', 'killed')), 'delete_sidecar with a reason on an unknown session does not throw');
assert_equal($count, ledger_count(), 'deleting an unknown session wrote no ledger row');

echo "Each mutator mirrors the whole sidecar and clears a stale archive\n";
// Each case: [label, mutator, ledger field expected after, expected value].
$cases = [
    ['set_task_id', fn (string $n) => SidecarStore::set_task_id($n, 77), 'task_id', 77],
    ['set_tags', fn (string $n) => SidecarStore::set_tags($n, ['x', 'y']), 'tags', ['x', 'y']],
    ['edit_tags add', fn (string $n) => SidecarStore::edit_tags($n, 'add', ['z']), 'tags', ['z']],
    ['set_effort', fn (string $n) => SidecarStore::set_effort($n, 'high'), 'effort', 'high'],
    ['set_model', fn (string $n) => SidecarStore::set_model($n, 'opus'), 'model', 'opus'],
    ['set_custom_title', fn (string $n) => SidecarStore::set_custom_title($n, 'Custom'), 'title', 'Custom'],
    ['set_rotation', fn (string $n) => SidecarStore::set_rotation($n, 'rot-from', 'rot-to'), 'session_name', null],
];
foreach ($cases as $i => [$label, $mutate, $field, $expected]) {
    $name = "m{$i}";
    $conv = "conv-m{$i}";
    SidecarStore::write_sidecar($name, base_sidecar($conv, ['spawned_by' => $parent, 'task_id' => 40]));

    LaunchLedgerStore::mark_archived('claude', $conv, 'earlier end');
    $mutate($name);
    $r = row($conv);
    assert_equal(null, val($r, 'archived_at'), "{$label}: a live sidecar clears archived_at");
    assert_equal(null, val($r, 'end_reason'), "{$label}: a live sidecar clears end_reason");
    if ($field !== 'session_name') {
        assert_equal($expected, val($r, $field), "{$label}: the changed field reaches the ledger");
    }

    ledger_forget('claude', $conv);
    $mutate($name);
    $r = row($conv);
    assert_true($r !== null, "{$label}: recreates a row that was never mirrored");
    assert_equal($name, $r['session_name'] ?? null, "{$label}: the recreated row has the session name");
    assert_equal('/w/base', $r['workdir'] ?? null, "{$label}: the recreated row has the whole sidecar (workdir)");
    assert_equal('work', $r['profile'] ?? null, "{$label}: the recreated row has the whole sidecar (profile)");
    assert_equal($parent, $r['parent'] ?? null, "{$label}: the recreated row has the whole sidecar (parent)");
    if ($field !== 'session_name') {
        assert_equal($expected, val($r, $field), "{$label}: the recreated row has the changed field");
    }
}

echo "Model, effort and tags survive a later write_sidecar\n";
SidecarStore::write_sidecar('keep', base_sidecar('conv-keep'));
SidecarStore::set_model('keep', 'opus');
SidecarStore::set_effort('keep', 'max');
SidecarStore::set_tags('keep', ['k1', 'k2']);
SidecarStore::set_task_id('keep', 55);
SidecarStore::write_sidecar('keep', base_sidecar('conv-keep', ['title' => 'Retitled']));
$r = row('conv-keep');
assert_equal('Retitled', $r['title'] ?? null, 'the rewritten title reaches the ledger');
assert_equal('opus', $r['model'] ?? null, 'model stays');
assert_equal('max', $r['effort'] ?? null, 'effort stays');
assert_equal(['k1', 'k2'], $r['tags'] ?? null, 'tags stay');
assert_equal(55, $r['task_id'] ?? null, 'task_id stays');

echo "Tags\n";
assert_equal(['k1', 'k2', 'k3'], SidecarStore::edit_tags('keep', 'add', ['k3']), 'edit_tags still returns the new list');
assert_equal(['k1', 'k2', 'k3'], row('conv-keep')['tags'] ?? null, 'edit_tags add reaches the ledger');
SidecarStore::edit_tags('keep', 'remove', ['k2']);
assert_equal(['k1', 'k3'], row('conv-keep')['tags'] ?? null, 'edit_tags remove reaches the ledger');
SidecarStore::edit_tags('keep', 'set', ['only']);
assert_equal(['only'], row('conv-keep')['tags'] ?? null, 'edit_tags set reaches the ledger');
$bad = throws(fn () => SidecarStore::edit_tags('keep', 'bogus-mode', ['a']));
assert_true($bad instanceof InvalidArgumentException, 'an unknown tag mode still throws');
assert_equal(['only'], row('conv-keep')['tags'] ?? null, 'a refused tag edit leaves the ledger tags');
SidecarStore::set_tags('keep', []);
assert_equal([], SidecarStore::read_sidecar('keep')['tags'] ?? null, 'the sidecar tags are cleared');
assert_equal([], row('conv-keep')['tags'] ?? null, 'an emptied tag list reaches the ledger');

echo "A null never erases a ledger value\n";
SidecarStore::write_sidecar('nulls', base_sidecar('conv-nulls', ['task_id' => 12]));
SidecarStore::set_model('nulls', 'sonnet');
SidecarStore::set_effort('nulls', 'low');
SidecarStore::set_task_id('nulls', null);
assert_equal(null, val(SidecarStore::read_sidecar('nulls'), 'task_id'), 'the sidecar task_id is cleared');
assert_equal(12, row('conv-nulls')['task_id'] ?? null, 'set_task_id(null) leaves the ledger task_id');
SidecarStore::set_model('nulls', null);
assert_equal(null, val(SidecarStore::read_sidecar('nulls'), 'model'), 'the sidecar model is cleared');
assert_equal('sonnet', row('conv-nulls')['model'] ?? null, 'set_model(null) leaves the ledger model');
SidecarStore::set_effort('nulls', null);
assert_equal('low', row('conv-nulls')['effort'] ?? null, 'set_effort(null) leaves the ledger effort');
SidecarStore::write_sidecar('nulls', ['agent_session_id' => 'conv-nulls', 'agent' => 'claude']);
$r = row('conv-nulls');
assert_equal('/w/base', $r['workdir'] ?? null, 'a sparse rewrite leaves the ledger workdir');
assert_equal('Base', $r['title'] ?? null, 'a sparse rewrite leaves the ledger title');
assert_equal('work', $r['profile'] ?? null, 'a sparse rewrite leaves the ledger profile');
assert_equal(1, count(LaunchLedgerStore::find('conv-nulls')), 'still one row');

echo "Custom title wins over the title\n";
SidecarStore::write_sidecar('titles', base_sidecar('conv-titles', ['title' => 'Plain']));
assert_equal('Plain', row('conv-titles')['title'] ?? null, 'without a custom title the title is mirrored');
assert_true(SidecarStore::set_custom_title('titles', 'Mine'), 'set_custom_title still reports success');
assert_equal('Mine', row('conv-titles')['title'] ?? null, 'a custom title is mirrored as the title');
SidecarStore::write_sidecar('titles', base_sidecar('conv-titles', ['title' => 'Synced']));
assert_equal('Mine', row('conv-titles')['title'] ?? null, 'a later title sync does not replace the custom title');
SidecarStore::set_custom_title('titles', '');
assert_equal('Synced', row('conv-titles')['title'] ?? null, 'clearing the custom title mirrors the sidecar title again');
assert_equal(false, SidecarStore::set_custom_title('ghost', 'Nope'), 'set_custom_title on an unknown session still returns false');

echo "Rebinding a session to another conversation\n";
SidecarStore::write_sidecar('rb', base_sidecar('conv-A', ['task_id' => 300, 'title' => 'Alpha']));
SidecarStore::set_tags('rb', ['tag-a']);
SidecarStore::write_sidecar('rb', base_sidecar('conv-A', ['title' => 'Alpha again']));
$a = row('conv-A');
assert_equal(null, val($a, 'archived_at'), 'rewriting the same conversation id does not archive it');
assert_equal(null, val($a, 'previous_conversation_id'), 'rewriting the same conversation id sets no predecessor');
assert_equal(1, count(LaunchLedgerStore::find('conv-A')), 'one row for the conversation');
$before = ledger_count();
SidecarStore::write_sidecar('rb', base_sidecar('conv-B', ['title' => 'Beta']));
$a = row('conv-A');
$b = row('conv-B');
assert_true($a !== null && $a['archived_at'] !== null, 'the replaced conversation is archived');
assert_equal('conversation replaced', $a['end_reason'] ?? null, 'with the reason conversation replaced');
assert_equal(300, $a['task_id'] ?? null, 'the replaced row keeps its task_id');
assert_equal(['tag-a'], $a['tags'] ?? null, 'the replaced row keeps its tags');
assert_equal('rb', $a['session_name'] ?? null, 'the replaced row keeps its session name');
assert_true($b !== null, 'the new conversation gets its own row');
assert_equal('conv-A', $b['previous_conversation_id'] ?? null, 'the new row points back at the replaced one');
assert_equal(null, val($b, 'archived_at'), 'the new row is live');
assert_equal('Beta', $b['title'] ?? null, 'the new row mirrors the new sidecar');
assert_equal($before + 1, ledger_count(), 'a rebind adds exactly one row');
$archivedAt = val($a, 'archived_at');
SidecarStore::write_sidecar('rb', base_sidecar('conv-B', ['title' => 'Beta again']));
$a2 = row('conv-A');
$b2 = row('conv-B');
assert_equal($archivedAt, val($a2, 'archived_at'), 'the same id again leaves the old archive time');
assert_equal('conversation replaced', $a2['end_reason'] ?? null, 'the same id again leaves the old end reason');
assert_equal('conv-A', $b2['previous_conversation_id'] ?? null, 'the same id again keeps the predecessor');
assert_equal(null, val($b2, 'archived_at'), 'the same id again keeps the new row live');
SidecarStore::write_sidecar('rb', base_sidecar('conv-C'));
assert_equal('conv-B', row('conv-C')['previous_conversation_id'] ?? null, 'a second rebind links to the immediate predecessor');
assert_equal('conversation replaced', row('conv-B')['end_reason'] ?? null, 'the second replaced row is archived too');
assert_equal('conversation replaced', row('conv-A')['end_reason'] ?? null, 'the first stays archived');
assert_equal(null, val(row('conv-C'), 'archived_at'), 'the latest conversation is live');

echo "A rebind is per session and per agent\n";
SidecarStore::write_sidecar('rb-other', base_sidecar('conv-other'));
SidecarStore::write_sidecar('rb-x', base_sidecar('conv-X'));
SidecarStore::write_sidecar('rb-x', base_sidecar('conv-Y'));
assert_equal(null, val(row('conv-other'), 'archived_at'), 'another session is not archived by a rebind');
assert_equal('conversation replaced', row('conv-X')['end_reason'] ?? null, 'only the rebound session conversation is archived');
SidecarStore::write_sidecar('rb-fresh', base_sidecar('conv-fresh'));
assert_equal(null, val(row('conv-fresh'), 'previous_conversation_id'), 'a brand new session has no predecessor');
SidecarStore::write_sidecar('rb-empty', base_sidecar('conv-E1'));
SidecarStore::write_sidecar('rb-empty', base_sidecar('', ['agent_session_id' => null]));
assert_true(row('conv-E1') !== null, 'dropping the conversation id never deletes the ledger row');
assert_equal(null, row(''), 'and no row is created for the empty id');

echo "delete_sidecar archives with its reason\n";
SidecarStore::write_sidecar('d1', base_sidecar('conv-d1', ['spawned_by' => $parent, 'task_id' => 3033, 'workdir' => '/w/d1']));
SidecarStore::set_tags('d1', ['t1', 't2']);
SidecarStore::set_model('d1', 'opus');
$before = ledger_count();
SidecarStore::delete_sidecar('d1', 'killed');
assert_equal(null, SidecarStore::read_sidecar('d1'), 'the sidecar is deleted');
$r = row('conv-d1');
assert_true($r !== null, 'the ledger row survives');
assert_true(($r['archived_at'] ?? null) !== null, 'the ledger row is archived');
assert_equal('killed', $r['end_reason'] ?? null, 'with the given reason');
assert_equal(3033, $r['task_id'] ?? null, 'it keeps the task_id');
assert_equal('/w/d1', $r['workdir'] ?? null, 'it keeps the workdir');
assert_equal($parent, $r['parent'] ?? null, 'it keeps the parent');
assert_equal(['t1', 't2'], $r['tags'] ?? null, 'it keeps the tags');
assert_equal('d1', $r['session_name'] ?? null, 'it keeps the session name');
assert_equal('opus', $r['model'] ?? null, 'it keeps the model');
assert_equal($before, ledger_count(), 'deleting adds no row');
assert_equal('conv-d1', SessionLinkStore::find('d1'), 'the link alias is still remembered');

echo "delete_sidecar default reason and a repeat\n";
SidecarStore::write_sidecar('d2', base_sidecar('conv-d2'));
SidecarStore::delete_sidecar('d2');
assert_equal('removed', row('conv-d2')['end_reason'] ?? null, 'the default reason is removed');
assert_equal(null, throws(fn () => SidecarStore::delete_sidecar('d2', 'killed')), 'a second delete of the same session does not throw');
assert_equal('removed', row('conv-d2')['end_reason'] ?? null, 'a second delete leaves the first reason (the sidecar is gone)');

echo "delete_sidecar records a conversation that was never mirrored\n";
SidecarStore::write_sidecar('d3', base_sidecar('conv-d3', ['task_id' => 8, 'workdir' => '/w/d3']));
ledger_forget('claude', 'conv-d3');
assert_equal(null, row('conv-d3'), 'the row is missing before the delete');
SidecarStore::delete_sidecar('d3', 'session gone');
$r = row('conv-d3');
assert_true($r !== null, 'delete_sidecar mirrors an unseen conversation first');
assert_equal('session gone', $r['end_reason'] ?? null, 'and archives it with the reason');
assert_equal(8, $r['task_id'] ?? null, 'with the sidecar data');
assert_equal('/w/d3', $r['workdir'] ?? null, 'with the sidecar workdir');

echo "delete_sidecar of an archived row records the new ending\n";
SidecarStore::write_sidecar('d4', base_sidecar('conv-d4'));
LaunchLedgerStore::mark_archived('claude', 'conv-d4', 'stale reason');
SidecarStore::delete_sidecar('d4', 'killed');
assert_equal('killed', row('conv-d4')['end_reason'] ?? null, 'the delete reason replaces a stale archive reason');
assert_true((row('conv-d4')['archived_at'] ?? null) !== null, 'and the row is archived');

echo "delete_sidecar with no conversation id\n";
SidecarStore::write_sidecar('d5', ['workdir' => '/w/d5', 'agent' => 'claude']);
$before = ledger_count();
SidecarStore::delete_sidecar('d5', 'killed');
assert_equal(null, SidecarStore::read_sidecar('d5'), 'the sidecar is deleted');
assert_equal($before, ledger_count(), 'no ledger row is written');
SidecarStore::write_sidecar('d6', ['workdir' => '/w/d6', 'agent_session_id' => '']);
SidecarStore::delete_sidecar('d6', 'killed');
assert_equal($before, ledger_count(), 'an empty conversation id writes no ledger row either');

echo "delete_sidecar keeps rows of other agents and sessions\n";
SidecarStore::write_sidecar('d7', base_sidecar('conv-d7', ['agent' => 'codex']));
SidecarStore::write_sidecar('d8', base_sidecar('conv-d8'));
SidecarStore::delete_sidecar('d7', 'killed');
assert_equal('killed', row('conv-d7', 'codex')['end_reason'] ?? null, 'the codex row is archived under its own agent');
assert_equal(null, val(row('conv-d8'), 'archived_at'), 'another session row is untouched');

echo "delete_sidecar with a blank reason does not break the delete\n";
SidecarStore::write_sidecar('d9', base_sidecar('conv-d9'));
assert_equal(null, throws(fn () => SidecarStore::delete_sidecar('d9', '')), 'a blank reason does not throw');
assert_equal(null, SidecarStore::read_sidecar('d9'), 'the sidecar is still deleted');

echo "prune_orphaned_sidecars archives what it deletes\n";
SidecarStore::write_sidecar('p-dead', base_sidecar('conv-pdead', ['task_id' => 21, 'workdir' => '/w/pdead']));
SidecarStore::set_tags('p-dead', ['pd']);
SidecarStore::write_sidecar('p-live', base_sidecar('conv-plive'));
SidecarStore::write_sidecar('p-head', base_sidecar('conv-phead', ['runtime' => 'headless']));
SidecarStore::write_sidecar('p-noconv', ['workdir' => '/w/p', 'agent' => 'claude']);
SidecarStore::write_sidecar('p-unseen', base_sidecar('conv-punseen', ['task_id' => 22]));
ledger_forget('claude', 'conv-punseen');
SidecarStore::write_sidecar('p-codex', base_sidecar('conv-pcodex', ['agent' => 'codex']));
$liveBefore = row('conv-plive');
$headBefore = row('conv-phead');
$before = ledger_count();
$pruneTargets = ['p-dead', 'p-unseen', 'p-noconv', 'p-codex', 'p-head'];
$liveNames = array_values(array_diff(SidecarStore::all_names(), $pruneTargets));
assert_true(in_array('p-live', $liveNames, true), 'the live list names the kept session');
SidecarStore::prune_orphaned_sidecars($liveNames);
assert_equal(null, SidecarStore::read_sidecar('p-dead'), 'an orphaned sidecar is pruned');
assert_equal(null, SidecarStore::read_sidecar('p-unseen'), 'an unseen orphan is pruned');
assert_equal(null, SidecarStore::read_sidecar('p-noconv'), 'an orphan with no conversation id is pruned');
assert_equal(null, SidecarStore::read_sidecar('p-codex'), 'a non-claude orphan is pruned');
assert_true(SidecarStore::read_sidecar('p-live') !== null, 'a live sidecar is kept');
assert_true(SidecarStore::read_sidecar('p-head') !== null, 'a headless sidecar is kept');
$dead = row('conv-pdead');
assert_true(($dead['archived_at'] ?? null) !== null, 'the pruned conversation is archived');
assert_equal('session gone', $dead['end_reason'] ?? null, 'with the reason session gone');
assert_equal(21, $dead['task_id'] ?? null, 'it keeps the task_id');
assert_equal('/w/pdead', $dead['workdir'] ?? null, 'it keeps the workdir');
assert_equal(['pd'], $dead['tags'] ?? null, 'it keeps the tags');
assert_equal('p-dead', $dead['session_name'] ?? null, 'it keeps the session name');
$unseen = row('conv-punseen');
assert_true($unseen !== null, 'an orphan the ledger never saw is mirrored first');
assert_equal('session gone', $unseen['end_reason'] ?? null, 'and archived');
assert_equal(22, $unseen['task_id'] ?? null, 'with its sidecar data');
assert_equal('session gone', row('conv-pcodex', 'codex')['end_reason'] ?? null, 'a codex orphan is archived under its own agent');
assert_equal($liveBefore, row('conv-plive'), 'a kept live row is untouched');
assert_equal($headBefore, row('conv-phead'), 'a kept headless row is untouched');
assert_equal($before + 1, ledger_count(), 'only the unseen orphan added a row; the one with no conversation id added none');
SidecarStore::prune_orphaned_sidecars($liveNames);
assert_equal($before + 1, ledger_count(), 'a second prune changes nothing');

echo "prune with no live sessions\n";
SidecarStore::write_sidecar('q-a', base_sidecar('conv-qa'));
SidecarStore::write_sidecar('q-head', base_sidecar('conv-qhead', ['runtime' => 'headless']));
SidecarStore::prune_orphaned_sidecars([]);
assert_equal(null, SidecarStore::read_sidecar('q-a'), 'an empty live list prunes every non-headless sidecar');
assert_equal('session gone', row('conv-qa')['end_reason'] ?? null, 'and archives it');
assert_equal('session gone', row('conv-plive')['end_reason'] ?? null, 'including the one the earlier prune kept');
assert_true(SidecarStore::read_sidecar('q-head') !== null, 'a headless sidecar survives even an empty live list');
assert_equal(null, val(row('conv-qhead'), 'archived_at'), 'and its ledger row stays live');
assert_equal(null, val(row('conv-phead'), 'archived_at'), 'the earlier kept headless row is still live');

echo "A resumed conversation is live again\n";
SidecarStore::write_sidecar('rz', base_sidecar('conv-rz', ['task_id' => 600]));
SidecarStore::delete_sidecar('rz', 'killed');
assert_equal('killed', row('conv-rz')['end_reason'] ?? null, 'the first life ends');
SidecarStore::write_sidecar('rz-new', base_sidecar('conv-rz', ['task_id' => 600]));
$r = row('conv-rz');
assert_equal(null, val($r, 'archived_at'), 'writing a sidecar for the archived conversation clears the archive');
assert_equal(null, val($r, 'end_reason'), 'and its reason');
assert_equal('rz-new', $r['session_name'] ?? null, 'the row follows the new session name');
assert_equal(1, count(LaunchLedgerStore::find('conv-rz')), 'one row for the conversation across both lives');

echo "A failing ledger never breaks the sidecar\n";
$brokenDir = $root . '/ledger-is-a-directory';
mkdir($brokenDir, 0700, true);
putenv('LEDGER_SQLITE_FILE=' . $brokenDir);
$logged = static function (string $label, callable $fn): void {
    $before = log_size();
    $thrown = throws($fn);
    assert_equal(null, $thrown, "{$label}: does not throw");
    assert_true(log_size() > $before, "{$label}: the ledger failure is logged with error_log");
};

$logged('write_sidecar', fn () => SidecarStore::write_sidecar('bk', base_sidecar('conv-bk', ['task_id' => 4, 'title' => 'Broken'])));
assert_equal('conv-bk', SidecarStore::read_sidecar('bk')['agent_session_id'] ?? null, 'write_sidecar: the sidecar row was written');
assert_equal('/w/base', SidecarStore::read_sidecar('bk')['workdir'] ?? null, 'write_sidecar: with its data');
$logged('set_task_id', fn () => SidecarStore::set_task_id('bk', 5));
assert_equal(5, SidecarStore::read_sidecar('bk')['task_id'] ?? null, 'set_task_id: the sidecar changed');
$logged('set_tags', fn () => SidecarStore::set_tags('bk', ['b']));
assert_equal(['b'], SidecarStore::read_sidecar('bk')['tags'] ?? null, 'set_tags: the sidecar changed');
$edited = null;
$logged('edit_tags', function () use (&$edited): void {
    $edited = SidecarStore::edit_tags('bk', 'add', ['c']);
});
assert_equal(['b', 'c'], $edited, 'edit_tags: still returns the new list');
assert_equal(['b', 'c'], SidecarStore::read_sidecar('bk')['tags'] ?? null, 'edit_tags: the sidecar changed');
$logged('set_effort', fn () => SidecarStore::set_effort('bk', 'high'));
assert_equal('high', SidecarStore::read_sidecar('bk')['effort'] ?? null, 'set_effort: the sidecar changed');
$logged('set_model', fn () => SidecarStore::set_model('bk', 'opus'));
assert_equal('opus', SidecarStore::read_sidecar('bk')['model'] ?? null, 'set_model: the sidecar changed');
$titled = null;
$logged('set_custom_title', function () use (&$titled): void {
    $titled = SidecarStore::set_custom_title('bk', 'Named');
});
assert_equal(true, $titled, 'set_custom_title: still returns true');
$logged('set_rotation', fn () => SidecarStore::set_rotation('bk', 'rf', 'rt'));
assert_equal('rf', SidecarStore::read_sidecar('bk')['rotated_from'] ?? null, 'set_rotation: the sidecar changed');
$logged('delete_sidecar', fn () => SidecarStore::delete_sidecar('bk', 'killed'));
assert_equal(null, SidecarStore::read_sidecar('bk'), 'delete_sidecar: the sidecar is deleted');
assert_equal('conv-bk', SessionLinkStore::find('bk'), 'delete_sidecar: the link alias is remembered');

SidecarStore::write_sidecar('bk-p', base_sidecar('conv-bkp'));
SidecarStore::write_sidecar('bk-keep', base_sidecar('conv-bkkeep'));
$logged('prune_orphaned_sidecars', fn () => SidecarStore::prune_orphaned_sidecars(['bk-keep']));
assert_equal(null, SidecarStore::read_sidecar('bk-p'), 'prune_orphaned_sidecars: the orphan is pruned');
assert_true(SidecarStore::read_sidecar('bk-keep') !== null, 'prune_orphaned_sidecars: the live row is kept');

echo "A ledger that comes back catches up on the next write\n";
SidecarStore::write_sidecar('bk-late', base_sidecar('conv-late', ['task_id' => 31, 'workdir' => '/w/late']));
putenv('LEDGER_SQLITE_FILE=' . $ledgerFile);
assert_equal(null, row('conv-late'), 'the failed mirror left no row');
SidecarStore::set_tags('bk-late', ['back']);
$r = row('conv-late');
assert_true($r !== null, 'the next mutator mirrors the whole sidecar');
assert_equal(31, $r['task_id'] ?? null, 'with the data the failed write carried');
assert_equal('/w/late', $r['workdir'] ?? null, 'and its workdir');
assert_equal(['back'], $r['tags'] ?? null, 'and the new tags');

echo "SESSIONEER_DEBUG=1 rethrows a ledger failure\n";
putenv('LEDGER_SQLITE_FILE=' . $brokenDir);
putenv('SESSIONEER_DEBUG=1');
$mutators = [
    'write_sidecar' => fn () => SidecarStore::write_sidecar('dbg', base_sidecar('conv-dbg')),
    'set_task_id' => fn () => SidecarStore::set_task_id('dbg', 1),
    'set_tags' => fn () => SidecarStore::set_tags('dbg', ['d']),
    'edit_tags' => fn () => SidecarStore::edit_tags('dbg', 'add', ['e']),
    'set_effort' => fn () => SidecarStore::set_effort('dbg', 'low'),
    'set_model' => fn () => SidecarStore::set_model('dbg', 'm'),
    'set_custom_title' => fn () => SidecarStore::set_custom_title('dbg', 'T'),
    'set_rotation' => fn () => SidecarStore::set_rotation('dbg', 'a', 'b'),
];
foreach ($mutators as $label => $fn) {
    assert_true(throws($fn) !== null, "{$label}: rethrows in debug mode");
}
assert_equal('conv-dbg', SidecarStore::read_sidecar('dbg')['agent_session_id'] ?? null, 'the sidecar write still happened before the rethrow');
assert_equal(null, throws(fn () => SidecarStore::write_sidecar('dbg-noconv', ['workdir' => '/w/dbg'])), 'write_sidecar with no conversation id does not throw in debug mode');
assert_equal(null, throws(fn () => SidecarStore::delete_sidecar('dbg-noconv', 'killed')), 'delete_sidecar with no conversation id does not throw in debug mode');
assert_true(throws(fn () => SidecarStore::delete_sidecar('dbg', 'killed')) !== null, 'delete_sidecar rethrows in debug mode');
SidecarStore::write_sidecar('dbg-prune', ['workdir' => '/w/dbg']);
$keepNames = array_values(array_diff(SidecarStore::all_names(), ['dbg-prune']));
assert_equal(null, throws(fn () => SidecarStore::prune_orphaned_sidecars($keepNames)), 'prune does not throw in debug mode when no pruned row has a conversation id');
assert_equal(null, SidecarStore::read_sidecar('dbg-prune'), 'and that row is pruned');
throws(fn () => SidecarStore::write_sidecar('dbg-prune2', ['workdir' => '/w/dbg', 'agent_session_id' => 'conv-dbg-prune2']));
$keepNames = array_values(array_diff(SidecarStore::all_names(), ['dbg-prune2']));
assert_true(throws(fn () => SidecarStore::prune_orphaned_sidecars($keepNames)) !== null, 'prune rethrows in debug mode when a pruned row has a conversation id');
putenv('SESSIONEER_DEBUG');

echo "Debug mode does not throw when the ledger works\n";
putenv('LEDGER_SQLITE_FILE=' . $ledgerFile);
putenv('SESSIONEER_DEBUG=1');
assert_equal(null, throws(fn () => SidecarStore::write_sidecar('dbg-ok', base_sidecar('conv-dbg-ok'))), 'a healthy ledger raises nothing in debug mode');
assert_equal(null, throws(fn () => SidecarStore::delete_sidecar('dbg-ok', 'killed')), 'nor on delete');
assert_equal('killed', row('conv-dbg-ok')['end_reason'] ?? null, 'and the row is archived');
putenv('SESSIONEER_DEBUG');

echo "The real ledger file is never used\n";
assert_true(getenv('LEDGER_SQLITE_FILE') === $ledgerFile && str_starts_with($ledgerFile, sys_get_temp_dir() . '/sessioneer-test-state-'), 'the test ledger lives under its own temp root');

test_exit();
