<?php

declare(strict_types=1);
$dir = sys_get_temp_dir() . '/quota-snapshots-' . bin2hex(random_bytes(6));
mkdir($dir, 0700);
putenv('SESSIONS_SQLITE_FILE=' . $dir . '/sessions.sqlite');
register_shutdown_function(static function () use ($dir): void { foreach (glob($dir . '/*') ?: [] as $file) @unlink($file); @rmdir($dir); });
require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/lib/assert.php';
use HostAgent\Stores\QuotaSnapshotStore;
$now = 1000000;
$row = ['captured_at' => $now - 60, 'session_pct' => 20, 'week_pct' => 30, 'session_resets_at' => $now + 1000, 'week_resets_at' => $now + 2000, 'secret' => 'must not persist'];
QuotaSnapshotStore::record('claude/work', $row, $now);
QuotaSnapshotStore::record('claude/work', $row, $now);
QuotaSnapshotStore::record('claude/personal', $row, $now);
$work = QuotaSnapshotStore::recent('claude/work', $now - 100);
assert_equal(1, count($work), 'duplicate account capture recorded once');
assert_equal(1, count(QuotaSnapshotStore::recent('claude/personal', $now - 100)), 'accounts independent');
assert_equal([], QuotaSnapshotStore::recent('claude/work', $now), 'since filters older snapshots');
assert_true(!array_key_exists('secret', $work[0]), 'only normalized fields returned');
$future = $row; $future['captured_at'] = $now + 1;
QuotaSnapshotStore::record('claude/work', $future, $now);
$bad = $row; $bad['captured_at'] = 'invalid';
QuotaSnapshotStore::record('claude/work', $bad, $now);
assert_equal(1, count(QuotaSnapshotStore::recent('claude/work', 0)), 'future and malformed captures rejected');
$old = $row; $old['captured_at'] = $now - 86401;
QuotaSnapshotStore::record('claude/work', $old, $now);
assert_equal(1, count(QuotaSnapshotStore::recent('claude/work', 0)), 'retention excludes data older than 24 hours');
$pdo = new PDO('sqlite:' . $dir . '/sessions.sqlite');
$tables = $pdo->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
foreach ($tables as $table) {
    $columns = $pdo->query('PRAGMA table_info(' . $pdo->quote($table) . ')')->fetchAll(PDO::FETCH_COLUMN, 1);
    assert_true(!in_array('secret', $columns, true), 'snapshot database has no secret column');
}
$script = $dir . '/writer.php';
$autoload = var_export(__DIR__ . '/../vendor/autoload.php', true);
file_put_contents($script, "<?php require $autoload; ".
    '\HostAgent\Stores\QuotaSnapshotStore::record($argv[1], ["captured_at" => (int)$argv[2], "session_pct" => 20, "week_pct" => 30, "session_resets_at" => 1001000, "week_resets_at" => 1002000], 1000000);');
$processes = [];
for ($i = 0; $i < 8; $i++) {
    $processes[] = proc_open([PHP_BINARY, $script, 'claude/concurrent', (string) ($now - 100 + $i)], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
}
foreach ($processes as $process) assert_equal(0, proc_close($process), 'concurrent insert succeeds');
assert_equal(8, count(QuotaSnapshotStore::recent('claude/concurrent', 0)), 'concurrent inserts preserve all distinct captures');
test_exit();
