<?php
declare(strict_types=1);
require __DIR__ . '/lib/retention.php';

use HostAgent\History\{RetentionStore, TranscriptSnapshots};
use HostAgent\Stores\LaunchLedgerStore;

$RET_ACTION_NOW = time();

function ret_action_seed(string $id, ?int $task = 1, bool $archived = true, bool $history = true): string
{
    return ret_seed($id, $task, $archived, $history, at: $GLOBALS['RET_ACTION_NOW'] - 100);
}


ret_case('Candidate listing: archived ledger history only, statuses, counts, request dedupe', static function (): void {
    ret_steps([1 => ret_closed(1, null, $GLOBALS['RET_ACTION_NOW'] - 40 * RET_DAY), 2 => ['id' => 2, 'state' => 'OPEN'], 3 => ret_closed(3, null, time()), 4 => ret_closed(4, 'OPEN', $GLOBALS['RET_ACTION_NOW'] - 40 * RET_DAY)]);
    ret_action_seed('eligible', 1);
    ret_action_seed('same-task', 1);
    ret_action_seed('open', 2);
    ret_action_seed('waiting', 3);
    ret_action_seed('parent-open', 4);
    ret_action_seed('unbound', null);
    ret_action_seed('live', 1, false);
    ret_action_seed('empty', 1, true, false);
    $snapshot = ret_action_seed('snapshot-only', null, true, false);
    TranscriptSnapshots::snapshot('claude', 'snapshot-only', $snapshot);
    ret_entry('claude', 'orphan-history', $snapshot, 1);
    $r = ret_action('retention_list');
    assert_equal(true, $r['ok'] ?? null, 'list success');
    assert_equal(30, $r['days'] ?? null, 'default retention days');
    assert_equal('ok', $r['dibs'] ?? null, 'Dibs readable');
    $rows = array_column($r['conversations'] ?? [], null, 'conversation_id');
    $ids = array_keys($rows); sort($ids);
    assert_equal(['eligible', 'open', 'parent-open', 'same-task', 'snapshot-only', 'unbound', 'waiting'], $ids, 'no live, empty or orphan rows');
    foreach (['eligible' => 'eligible', 'same-task' => 'eligible', 'open' => 'needs_approval', 'waiting' => 'waiting', 'parent-open' => 'needs_approval', 'unbound' => 'needs_approval'] as $id => $status) assert_equal($status, $rows[$id]['status'] ?? null, "$id classification");
    assert_equal(['eligible', 'open', 'parent-open', 'same-task', 'snapshot-only', 'unbound', 'waiting'], array_keys($rows), 'archive ties ordered by agent then conversation id');
    assert_equal(1, $rows['eligible']['entries'] ?? null, 'entry count');
    assert_equal(0, $rows['snapshot-only']['entries'] ?? null, 'snapshot only has no entries');
    assert_equal(1, $rows['snapshot-only']['snapshots'] ?? null, 'snapshot count');
    foreach (['agent', 'conversation_id', 'session_name', 'title', 'workdir', 'task_id', 'archived_at', 'last_seen_at', 'pinned', 'eligible_at', 'task_state', 'parent_state', 'approved_at'] as $key) assert_true(array_key_exists($key, $rows['eligible'] ?? []), "row includes $key");
    $calls = array_filter(explode("\n", (string)@file_get_contents((string)getenv('STEP_STUB_LOG')))); sort($calls);
    assert_equal(["1\t1", "1\t2", "1\t3", "1\t4"], array_values($calls), 'one read per distinct task');
    assert_true(is_int($rows['waiting']['eligible_at'] ?? null), 'waiting shows eligibility date');
});

ret_case('Approval re-reads task; pin/activity/resume invalidate and revoke is idempotent', static function (): void {
    ret_steps([1 => ret_closed(1, null, $GLOBALS['RET_ACTION_NOW'] - 40 * RET_DAY), 2 => ['id' => 2, 'state' => 'OPEN'], 3 => ret_closed(3, null, time()), 4 => ret_closed(4, 'OPEN', $GLOBALS['RET_ACTION_NOW'] - 40 * RET_DAY)]);
    assert_equal(true, ret_action('retention_approve', 'open')['ok'] ?? null, 'open task approvable');
    assert_true(is_int(ret_rows()['open']['approved_at'] ?? null), 'valid approval displayed');
    ret_steps([1 => ret_closed(1, null, $GLOBALS['RET_ACTION_NOW'] - 40 * RET_DAY), 2 => ret_closed(2, null, $GLOBALS['RET_ACTION_NOW'] - 40 * RET_DAY), 3 => ret_closed(3, null, time()), 4 => ret_closed(4, 'OPEN', $GLOBALS['RET_ACTION_NOW'] - 40 * RET_DAY)]);
    assert_equal(false, ret_action('retention_approve', 'open')['ok'] ?? null, 'fresh closed state refuses explicit approval');
    assert_equal(null, ret_rows()['open']['approved_at'] ?? null, 'automatic status invalidates approval display');
    foreach (['eligible', 'waiting', 'live', 'empty', 'missing'] as $id) assert_equal(false, ret_action('retention_approve', $id)['ok'] ?? null, "$id cannot approve");
    $lastSeen = LaunchLedgerStore::read('claude', 'unbound')['last_seen_at'];
    ret_call(RetentionStore::class, 'approve', 'claude', 'unbound', $lastSeen);
    assert_equal($lastSeen, ret_rows()['unbound']['approved_at'] ?? null, 'approval equal to last_seen stays valid');
    $approval = ret_action('retention_approve', 'unbound');
    assert_equal(true, $approval['ok'] ?? null, 'unbound approvable');
    assert_true(is_int($approval['approved_at'] ?? null), 'approval returns timestamp');
    assert_equal($approval['approved_at'] ?? -1, ret_rows()['unbound']['approved_at'] ?? null, 'fresh approval valid before new activity');
    LaunchLedgerStore::upsert('claude', 'unbound', [], ($approval['approved_at'] ?? time()) + 1);
    assert_equal(null, ret_rows()['unbound']['approved_at'] ?? null, 'new last_seen invalidates approval');
    ret_action('retention_approve', 'parent-open');
    assert_equal(['ok' => true, 'pinned' => true], ret_action('retention_pin', 'parent-open', ['pinned' => true]), 'Keep pins');
    assert_equal('pinned', ret_rows()['parent-open']['status'] ?? null, 'pinned classification');
    assert_equal(null, ret_call(RetentionStore::class, 'approval', 'claude', 'parent-open'), 'pin deletes approval');
    assert_equal(false, ret_action('retention_approve', 'parent-open')['ok'] ?? null, 'pinned not approvable');
    ret_action('retention_pin', 'parent-open', ['pinned' => false]);
    assert_equal(null, ret_rows()['parent-open']['approved_at'] ?? null, 'unkeep never revives approval');
    ret_action('retention_approve', 'parent-open');
    $lastSeen = LaunchLedgerStore::read('claude', 'parent-open')['last_seen_at'];
    assert_true(is_int(ret_rows()['parent-open']['approved_at'] ?? null), 'approval valid immediately before resume');
    LaunchLedgerStore::clear_archived('claude', 'parent-open');
    assert_true(!isset(ret_rows()['parent-open']), 'resumed conversation excluded');
    assert_equal(null, ret_call(RetentionStore::class, 'approval', 'claude', 'parent-open'), 'resume deletes approval permanently');
    LaunchLedgerStore::mark_archived('claude', 'parent-open', 'archive after resume', $GLOBALS['RET_ACTION_NOW']);
    assert_equal($lastSeen, LaunchLedgerStore::read('claude', 'parent-open')['last_seen_at'], 'resume and archive do not fake new activity');
    assert_equal('needs_approval', ret_rows()['parent-open']['status'] ?? null, 'rearchived row still needs approval');
    assert_equal(null, ret_rows()['parent-open']['approved_at'] ?? null, 'archive without activity never revives approval');
    assert_equal(true, ret_action('retention_approve', 'snapshot-only')['ok'] ?? null, 'separate row approved before explicit revoke');
    assert_true(is_int(ret_rows()['snapshot-only']['approved_at'] ?? null), 'explicit revoke starts with a valid approval');
    assert_equal(['ok' => true, 'revoked' => true], ret_action('retention_revoke', 'snapshot-only'), 'revoke existing approval');
    assert_equal(['ok' => true, 'revoked' => false], ret_action('retention_revoke', 'snapshot-only'), 'revoke again');
});

ret_case('All write actions validate keys; pinned requires a real boolean; read failures stay unknown', static function (): void {
    foreach (['retention_approve', 'retention_revoke', 'retention_pin'] as $action) {
        foreach ([['agent' => '../x'], ['conversation_id' => '../x'], ['agent' => 'A'], ['conversation_id' => str_repeat('a', 129)]] as $bad) {
            $r = ret_action($action, 'eligible', $bad + ['pinned' => true]);
            assert_equal(false, $r['ok'] ?? null, "$action invalid key refused");
            assert_true(is_string($r['message'] ?? null), 'error has message');
        }
        assert_equal(false, ret_action($action, 'no-row', ['pinned' => true])['ok'] ?? null, "$action missing ledger row refused");
    }
    foreach ([null, 'true', 'false', 0, 1] as $bad) assert_equal(false, ret_action('retention_pin', 'eligible', ['pinned' => $bad])['ok'] ?? null, 'non-bool pin refused');
    assert_equal(false, ret_action('retention_pin', 'eligible')['ok'] ?? null, 'missing pinned refused');
    ret_steps([1 => ['raw' => '{bad']]);
    $r = ret_action('retention_list');
    assert_equal('failed', $r['dibs'] ?? null, 'read failure visible');
    assert_equal('unknown', array_column($r['conversations'] ?? [], null, 'conversation_id')['eligible']['status'] ?? null, 'failed read unknown');
    assert_equal(false, ret_action('retention_approve', 'eligible')['ok'] ?? null, 'unknown not approvable');
    putenv('SESSIONEER_STEP_CMD');
    assert_equal('off', ret_action('retention_list')['dibs'] ?? null, 'unset command banner state');
});

test_exit();
