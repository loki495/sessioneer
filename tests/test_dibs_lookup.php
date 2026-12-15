<?php
declare(strict_types=1);

// Isolated fake command: cache reuse, exact session suffix matching, fallback and failure behavior.
require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/lib/assert.php';

use HostAgent\Services\Config;
use HostAgent\Services\DibsLookupService;
use HostAgent\Stores\SidecarStore;

$dir = sys_get_temp_dir() . '/sessioneer-dibs-lookup-' . bin2hex(random_bytes(6));
mkdir($dir, 0700, true);
foreach (['CACHE_DIR' => 'cache', 'SIDECAR_DIR' => 'sidecars', 'SESSIONS_SQLITE_FILE' => 'sessions.sqlite', 'HOME_ROOT' => 'home'] as $key => $name) {
    putenv("{$key}={$dir}/{$name}");
}
if (Config::cache_dir() !== $dir . '/cache' || Config::sessions_sqlite_path() !== $dir . '/sessions.sqlite') {
    throw new RuntimeException('Refusing non-isolated cache or session database');
}
mkdir($dir . '/cache', 0700, true);
mkdir($dir . '/sidecars', 0700, true);
register_shutdown_function(static fn () => exec('rm -rf ' . escapeshellarg($dir)));
$script = $dir . '/fake';
file_put_contents($script, "#!/bin/sh\necho x >> " . escapeshellarg($dir . '/calls') . "\n[ -f " . escapeshellarg($dir . '/slow') . " ] && sleep 10\n[ -f " . escapeshellarg($dir . '/fail') . " ] && exit 7\ncat " . escapeshellarg($dir . '/output') . "\n");
chmod($script, 0700);
putenv('SESSIONEER_LIVE_CLAIMS_CMD=' . escapeshellarg($script));
$clear = static function () use ($dir): void { foreach (glob($dir . '/cache/*') ?: [] as $file) { @unlink($file); } };
$rows = [
    ['issueId' => 10, 'title' => 'Task one', 'state' => 'OPEN', 'parent' => ['id' => 5, 'title' => 'Plan'], 'siblings' => [['id' => 10, 'title' => 'Task one', 'state' => 'OPEN'], ['id' => 11, 'title' => 'Task two', 'state' => 'OPEN']], 'agentName' => 'codex:name:conv-a', 'isVerifiedLive' => true, 'isCurrentlyAlive' => true, 'recordedLiveness' => null, 'displayAlive' => true, 'expiresAt' => '2026-12-31T00:00:00Z'],
    ['issueId' => 11, 'title' => 'Task two', 'state' => 'OPEN', 'parent' => ['id' => 5, 'title' => 'Plan'], 'siblings' => [], 'agentName' => 'claude:name:conv-b', 'isVerifiedLive' => true, 'isCurrentlyAlive' => true, 'recordedLiveness' => null, 'displayAlive' => true, 'expiresAt' => '2026-12-31T00:00:00Z'],
    ['issueId' => 5, 'title' => 'Plan', 'state' => 'OPEN', 'parent' => null, 'siblings' => [], 'agentName' => 'codex:name:conv-plan', 'isVerifiedLive' => true, 'isCurrentlyAlive' => true, 'recordedLiveness' => null, 'displayAlive' => true, 'expiresAt' => '2026-12-31T00:00:00Z'],
];
file_put_contents($dir . '/output', json_encode($rows));
SidecarStore::write_sidecar('other-session', ['agent_session_id' => 'conv-b']);
SidecarStore::write_sidecar('plan-session', ['agent_session_id' => 'conv-plan']);
SidecarStore::write_sidecar('task-session', ['agent_session_id' => 'conv-a']);
$detail = DibsLookupService::detail('conv-a', null);
assert_equal(10, $detail['issueId'] ?? null, 'matches the exact conversation suffix');
assert_equal('Plan', $detail['parent']['title'] ?? null, 'returns the parent');
assert_equal('other-session', $detail['siblings'][1]['holders'][0]['session'] ?? null, 'links sibling claim holder to the tracked session');
assert_equal('plan-session', $detail['parent']['holders'][0]['session'] ?? null, 'links parent plan claim holder to its session');
assert_equal(true, $detail['holders'][0]['isCurrent'] ?? null, 'the current conversation is marked as the task holder');
$fallback = DibsLookupService::detail('absent', 10);
assert_equal('task-session', $fallback['holders'][0]['session'] ?? null, 'fallback identifies the other session holding the current task');
assert_equal(false, $fallback['holders'][0]['isCurrent'] ?? null, 'fallback does not mistake another owner for the current session');
assert_equal(11, DibsLookupService::detail('conv-b', null)['issueId'] ?? null, 'a second session resolves from the same batch');
assert_equal(1, count(file($dir . '/calls')), 'successive lookups share the cache');
assert_equal(null, DibsLookupService::detail('a', null), 'a partial suffix does not match a conversation');
assert_equal(11, DibsLookupService::detail('absent', 11)['issueId'] ?? null, 'fallback resolves a work-line task');
assert_equal(99, DibsLookupService::detail('absent', 99)['issueId'] ?? null, 'unclaimed fallback still identifies its task');
assert_true(!str_contains(strtolower((string)json_encode($detail)), 'capabilitytoken'), 'detail does not expose capability tokens');
foreach (glob($dir . '/cache/*') ?: [] as $file) { touch($file, time() - 60); }
DibsLookupService::detail('conv-a', null);
assert_equal(2, count(file($dir . '/calls')), 'expired cache refreshes the command');

$clear();
file_put_contents($dir . '/output', '{bad json');
assert_equal(null, DibsLookupService::detail('conv-a', null), 'malformed output fails soft');
$clear();
file_put_contents($dir . '/output', '{}');
assert_equal(null, DibsLookupService::detail('conv-a', null), 'wrong JSON shape fails soft');
$clear();
touch($dir . '/fail');
assert_equal(null, DibsLookupService::detail('conv-a', null), 'nonzero command fails soft');
@unlink($dir . '/fail');
$clear();
touch($dir . '/slow');
$start = microtime(true);
assert_equal(null, DibsLookupService::detail('conv-a', null), 'timeout fails soft');
assert_true(microtime(true) - $start < 9, 'hung fake command is bounded');
@unlink($dir . '/slow');
$clear();
putenv('SESSIONEER_LIVE_CLAIMS_CMD');
assert_equal(null, DibsLookupService::detail('conv-a', 10), 'unset command produces no Dibs data');
test_exit();
