<?php
declare(strict_types=1);
require __DIR__ . '/lib/retention.php';

use HostAgent\History\{HistoryRetentionJob, HistoryStore, RetentionStore};
use HostAgent\Stores\LaunchLedgerStore;
use HostAgent\Services\Config;

function rjob(bool $dry = false): array { return ret_call(HistoryRetentionJob::class, 'run', $dry, RET_NOW); }

ret_case('Import lock excludes retention before Dibs reads', static function (): void {
    ret_seed('automatic');
    ret_steps([1 => ret_closed(1)]);
    $lock = fopen(Config::history_sqlite_path() . '.import.lock', 'c');
    flock($lock, LOCK_EX);
    try {
        $r = rjob();
        assert_equal(true, $r['locked'] ?? null, 'locked summary');
        assert_equal([], $r['cleaned'] ?? null, 'lock means no deletion');
        assert_true(!is_file((string)getenv('STEP_STUB_LOG')), 'no step calls under lock');
        assert_equal(1, HistoryStore::count('claude', 'automatic'), 'locked data intact');
    } finally { flock($lock, LOCK_UN); fclose($lock); }
});

ret_case('Unset command or any failed read aborts whole run including approvals', static function (): void {
    ret_seed('approved', null);
    ret_seed('broken', 2);
    ret_call(RetentionStore::class, 'approve', 'claude', 'approved', RET_NOW);
    putenv('SESSIONEER_STEP_CMD');
    $r = rjob();
    assert_true(is_string($r['refused'] ?? null) && $r['refused'] !== '', 'off run explains refusal');
    foreach ([['exit' => 4], ['raw' => '[]']] as $bad) {
        ret_steps([1 => ret_closed(1), 2 => $bad]);
        $r = rjob();
        assert_true(is_string($r['refused'] ?? null) && $r['refused'] !== '', 'failed read explains refusal');
        assert_equal([], $r['cleaned'] ?? null, 'preflight prevents every cleanup');
        foreach (['automatic', 'approved', 'broken'] as $id) assert_equal(1, HistoryStore::count('claude', $id), "$id retained");
        assert_equal(RET_NOW, ret_call(RetentionStore::class, 'approval', 'claude', 'approved'), 'refusal keeps approval');
    }
});

ret_case('Dry run and actual run classify freshly; only valid approvals and eligible rows cleaned', static function (): void {
    ret_seed('waiting', 3);
    ret_seed('live', 1, false);
    ret_seed('stale-approval', null);
    ret_seed('kept', 1);
    ret_call(RetentionStore::class, 'approve', 'claude', 'waiting', RET_NOW);
    ret_call(RetentionStore::class, 'approve', 'claude', 'live', RET_NOW);
    ret_call(RetentionStore::class, 'approve', 'claude', 'stale-approval', RET_NOW - 101);
    ret_call(LaunchLedgerStore::class, 'set_pinned', 'claude', 'kept', true, RET_NOW);
    ret_steps([1 => ret_closed(1), 2 => ret_closed(2, 'OPEN'), 3 => ret_closed(3, null, RET_NOW - RET_DAY)]);
    $r = rjob(true);
    assert_equal(true, $r['dry_run'] ?? null, 'dry flag');
    assert_equal(null, $r['refused'] ?? null, 'dry run accepted');
    assert_equal([], $r['cleaned'] ?? null, 'dry deletes nothing');
    $planned = array_column($r['planned'] ?? [], 'reason', 'conversation_id'); ksort($planned);
    assert_equal(['approved' => 'approved', 'automatic' => 'closed'], $planned, 'eligible and approved plans');
    assert_equal(1, HistoryStore::count('claude', 'automatic'), 'dry history intact');
    ret_steps([1 => ['id' => 1, 'state' => 'OPEN'], 2 => ret_closed(2, 'OPEN'), 3 => ret_closed(3, null, RET_NOW - RET_DAY)]);
    $r = rjob();
    assert_equal(['approved'], array_column($r['cleaned'] ?? [], 'conversation_id'), 'actual pass re-reads task instead of trusting dry run');
    assert_equal(1, HistoryStore::count('claude', 'automatic'), 'now open task kept');
    assert_equal(0, HistoryStore::count('claude', 'approved'), 'approved unbound removed');
    assert_equal(1, HistoryStore::count('claude', 'stale-approval'), 'stale approval retained');
    assert_equal(1, HistoryStore::count('claude', 'kept'), 'pinned retained');
    foreach (['locked', 'refused', 'dry_run', 'considered', 'planned', 'cleaned', 'deferred', 'errors'] as $key) assert_true(array_key_exists($key, $r), "summary $key");
});

ret_case('200 conversation cap chooses oldest archived first, dedupes and counts deferred', static function (): void {
    // Existing rows use other task states, so this batch is the only eligible set.
    for ($i = 0; $i < 203; $i++) ret_seed(sprintf('batch-%03d', $i), 9, true, true, 'claude', RET_NOW - 1000 + $i);
    ret_steps([1 => ['id' => 1, 'state' => 'OPEN'], 2 => ret_closed(2, 'OPEN'), 3 => ret_closed(3, null, RET_NOW - RET_DAY), 9 => ret_closed(9)]);
    $r = rjob();
    assert_equal(200, count($r['cleaned'] ?? []), 'maximum 200 per pass');
    assert_equal(3, $r['deferred'] ?? null, 'three eligible rows deferred');
    assert_equal(array_map(static fn (int $i): string => sprintf('batch-%03d', $i), range(0, 199)), array_column($r['cleaned'] ?? [], 'conversation_id'), 'oldest archived first');
    assert_equal(1, HistoryStore::count('claude', 'batch-202'), 'newest untouched');
    $calls = explode("\n", trim((string)@file_get_contents((string)getenv('STEP_STUB_LOG'))));
    assert_equal(1, count(array_filter($calls, static fn (string $s): bool => $s === "1\t9")), 'one read for shared batch task');
});

ret_case('Re-read ledger just before cleaning catches pins and resumed conversations', static function (): void {
    ret_seed('race-pin', 11);
    ret_seed('race-resume', 12);
    // Ensure the migrated pin column exists before the fixture's raw SQL update.
    ret_call(LaunchLedgerStore::class, 'set_pinned', 'claude', 'race-pin', false, RET_NOW);
    ret_steps([1 => ['id' => 1, 'state' => 'OPEN'], 2 => ret_closed(2, 'OPEN'),
        3 => ret_closed(3, null, RET_NOW - RET_DAY), 9 => ['id' => 9, 'state' => 'OPEN'],
        11 => ret_closed(11) + ['ledger_mutation' => ['op' => 'pin', 'id' => 'race-pin']],
        12 => ret_closed(12) + ['ledger_mutation' => ['op' => 'resume', 'id' => 'race-resume']],
    ]);
    $r = rjob();
    assert_equal(null, $r['refused'] ?? null, 'successful preflight');
    assert_equal([], $r['cleaned'] ?? null, 'stale candidate list cannot authorize deletion');
    assert_equal(1, HistoryStore::count('claude', 'race-pin'), 'new pin protects history');
    assert_equal(1, HistoryStore::count('claude', 'race-resume'), 'new live state protects history');
});

ret_case('Entry and install artifacts exist; installation never enables retention timer', static function (): void {
    $repo = dirname(__DIR__);
    foreach (['history_retention.php', 'systemd/sessioneer-history-retention.service', 'systemd/sessioneer-history-retention.timer'] as $path) assert_true(is_file("$repo/host-agent/$path"), "$path exists");
    $script = (string)@file_get_contents("$repo/host-agent/history_retention.php");
    assert_contains('--dry-run', $script, 'entry supports dry run');
    assert_contains('HistoryRetentionJob', $script, 'entry uses job');
    $service = (string)@file_get_contents("$repo/host-agent/systemd/sessioneer-history-retention.service");
    assert_contains('Type=oneshot', $service, 'oneshot service');
    assert_contains('history_retention.php', $service, 'service entry');
    $timer = (string)@file_get_contents("$repo/host-agent/systemd/sessioneer-history-retention.timer");
    assert_contains('OnUnitActiveSec=', $timer, 'timer uses active interval');
    $install = (string)file_get_contents("$repo/host-agent/install.sh");
    assert_contains('render_unit sessioneer-history-retention.service', $install, 'installer renders service');
    assert_contains('sessioneer-history-retention.timer', $install, 'installer includes timer');
    $commands = array_filter(explode("\n", $install), static fn (string $line): bool => str_contains($line, 'sessioneer-history-retention') && preg_match('/\b(enable|start)\b/', $line) && !preg_match('/^\s*(echo|#)/', $line));
    assert_equal([], array_values($commands), 'no executing enable/start command');
});

test_exit();
