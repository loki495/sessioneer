<?php

declare(strict_types=1);

/**
 * CutoffWakeStore (step 3015): the `flow_cutoff_wakes` table of the sessions database, one decided cutoff per
 * conversation. Written from the Contract only. Intent notes per group:
 *  - get: null when there is no row, otherwise session_name, cutoff_key, outcome, job ?int, at ?int, decided_at int;
 *  - put: stores a row (job and at may be null), a second put for the conversation replaces the first;
 *  - forget: removes only that conversation's row and is harmless when there is none;
 *  - the table lives in the sessions database from Config::sessions_sqlite_path(), created on first use.
 * Isolation: a temp SQLite file under a temp dir.
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/lib/assert.php';

$root = sys_get_temp_dir() . '/sessioneer-test-cutoff-store-' . getmypid();
exec('rm -rf ' . escapeshellarg($root));
mkdir($root, 0700, true);
putenv('HOME=' . $root . '/home');
putenv('SIDECAR_DIR=' . $root . '/sidecars');
putenv('SESSIONS_SQLITE_FILE=' . $root . '/sessions.sqlite');
putenv('CACHE_DIR=' . $root . '/cache');
register_shutdown_function(static fn () => exec('rm -rf ' . escapeshellarg($root)));

use HostAgent\Services\Config;
use HostAgent\Stores\CutoffWakeStore;

if (!str_starts_with(Config::sessions_sqlite_path(), $root . '/')) {
    fwrite(STDERR, "REFUSING TO RUN: sessions database is not isolated\n");
    exit(1);
}

assert_true(class_exists(CutoffWakeStore::class), 'CutoffWakeStore class exists');
if (!class_exists(CutoffWakeStore::class)) {
    test_exit();
}

assert_equal(null, CutoffWakeStore::get('conv-none'), 'get: null when there is no row');

$before = time();
CutoffWakeStore::put('conv-1', 'claude-headless-a', 'key-1', 'scheduled', 42, 1800000000);
$row = CutoffWakeStore::get('conv-1');
assert_equal(['claude-headless-a', 'key-1', 'scheduled', 42, 1800000000], [$row['session_name'] ?? null, $row['cutoff_key'] ?? null, $row['outcome'] ?? null, $row['job'] ?? null, $row['at'] ?? null], 'put/get: round trip of every field');
assert_true(is_int($row['decided_at'] ?? null) && $row['decided_at'] >= $before && $row['decided_at'] <= time(), 'get: decided_at is the current time as an int');
assert_equal(['session_name', 'cutoff_key', 'outcome', 'job', 'at', 'decided_at'], array_keys($row ?? []), 'get: exactly the documented keys, in order');

CutoffWakeStore::put('conv-2', 'codex-1', 'key-2', 'stale', null, null);
$row = CutoffWakeStore::get('conv-2');
assert_equal([null, null, 'stale'], [array_key_exists('job', $row ?? []) ? $row['job'] : 'missing', array_key_exists('at', $row ?? []) ? $row['at'] : 'missing', $row['outcome'] ?? null], 'put/get: job and at may be null');

CutoffWakeStore::put('conv-1', 'claude-headless-b', 'key-1b', 'existing_wake', null, null);
$row = CutoffWakeStore::get('conv-1');
assert_equal(['claude-headless-b', 'key-1b', 'existing_wake', null, null], [$row['session_name'] ?? null, $row['cutoff_key'] ?? null, $row['outcome'] ?? null, array_key_exists('job', $row ?? []) ? $row['job'] : 'missing', array_key_exists('at', $row ?? []) ? $row['at'] : 'missing'], 'put: a second put replaces the whole row, including a cleared job and at');
assert_equal('stale', CutoffWakeStore::get('conv-2')['outcome'] ?? null, 'put: replacing one conversation leaves another alone');

CutoffWakeStore::forget('conv-1');
assert_equal(null, CutoffWakeStore::get('conv-1'), 'forget: removes the row');
assert_equal('stale', CutoffWakeStore::get('conv-2')['outcome'] ?? null, 'forget: leaves other conversations alone');
CutoffWakeStore::forget('conv-1');
CutoffWakeStore::forget('never-existed');
assert_equal(null, CutoffWakeStore::get('conv-1'), 'forget: a missing row is harmless');

CutoffWakeStore::put('conv-1', 'claude-headless-a', 'key-3', 'scheduled', 7, 1800000100);
assert_equal('key-3', CutoffWakeStore::get('conv-1')['cutoff_key'] ?? null, 'put after forget stores a fresh row');

$pdo = new PDO('sqlite:' . Config::sessions_sqlite_path());
$cols = array_column($pdo->query('PRAGMA table_info(flow_cutoff_wakes)')->fetchAll(PDO::FETCH_ASSOC), 'name');
foreach (['agent_session_id', 'session_name', 'cutoff_key', 'outcome', 'job', 'at', 'decided_at'] as $col) {
    assert_true(in_array($col, $cols, true), "table flow_cutoff_wakes has column {$col}");
}
$pk = array_values(array_filter($pdo->query('PRAGMA table_info(flow_cutoff_wakes)')->fetchAll(PDO::FETCH_ASSOC), static fn (array $c): bool => (int)$c['pk'] === 1));
assert_equal('agent_session_id', $pk[0]['name'] ?? null, 'table flow_cutoff_wakes: agent_session_id is the primary key');

test_exit();
