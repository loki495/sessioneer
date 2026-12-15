<?php
declare(strict_types=1);

// One fake batched command feeds a compact list and a separate dashboard summary.
require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/lib/assert.php';

use HostAgent\Services\Config;
use HostAgent\Services\DibsLookupService;
use App\Views\UiView;

$dir = sys_get_temp_dir() . '/sessioneer-dibs-chips-' . bin2hex(random_bytes(6));
mkdir($dir, 0700, true);
putenv('CACHE_DIR=' . $dir . '/cache');
putenv('SESSIONS_SQLITE_FILE=' . $dir . '/sessions.sqlite');
putenv('SIDECAR_DIR=' . $dir . '/sidecars');
if (Config::cache_dir() !== $dir . '/cache' || Config::sessions_sqlite_path() !== $dir . '/sessions.sqlite') { throw new RuntimeException('Refusing non-isolated state'); }
mkdir($dir . '/cache', 0700, true);
register_shutdown_function(static fn () => exec('rm -rf ' . escapeshellarg($dir)));
$cmd = $dir . '/command';
file_put_contents($cmd, "#!/bin/sh\necho x >> " . escapeshellarg($dir . '/calls') . "\ncat " . escapeshellarg($dir . '/claims') . "\n");
chmod($cmd, 0700);
putenv('SESSIONEER_LIVE_CLAIMS_CMD=' . escapeshellarg($cmd));
$claim = static fn (int $id, string $agent): array => ['issueId' => $id, 'title' => "Task {$id}", 'state' => 'OPEN', 'parent' => ['id' => 5, 'title' => 'Plan'], 'siblings' => [['id' => 10, 'title' => 'Task 10', 'state' => 'OPEN'], ['id' => 11, 'title' => 'Task 11', 'state' => 'OPEN']], 'agentName' => $agent, 'isVerifiedLive' => true, 'isCurrentlyAlive' => true, 'recordedLiveness' => null, 'displayAlive' => true, 'expiresAt' => '2026-12-31T00:00:00Z'];
file_put_contents($dir . '/claims', json_encode([$claim(10, 'codex:x:conv-a'), $claim(11, 'codex:x:conv-b')]));
$rows = [
    ['name' => 'session-a', 'agent_session_id' => 'conv-a', 'inbox' => ['bucket' => 'idle']],
    ['name' => 'session-b', 'agent_session_id' => 'conv-b', 'inbox' => ['bucket' => 'idle']],
    ['name' => 'session-c', 'agent_session_id' => 'none', 'inbox' => ['bucket' => 'idle']],
];
$start = microtime(true);
$cold = DibsLookupService::annotate_list($rows);
assert_true(microtime(true) - $start < 1, 'cold listing does not wait for command');
for ($i = 0; $i < 5; $i++) { DibsLookupService::annotate_list($rows); }
$deadline = microtime(true) + 5;
do {
    usleep(100000);
    $result = DibsLookupService::annotate_list($rows);
} while (($result['sessions'][0]['dibs'] ?? null) === null && microtime(true) < $deadline);
$a = $result['sessions'][0]['dibs'] ?? null;
assert_equal(['issueId' => 10, 'state' => 'OPEN', 'agentName' => 'codex:x:conv-a', 'displayAlive' => true], $a, 'row exposes only the compact task, state, holder and liveness');
assert_equal(null, $result['sessions'][2]['dibs'] ?? null, 'unmatched session has no claim');
assert_equal(['issueId' => 10, 'parentId' => 5, 'otherCount' => 1], $result['cards']['session-a'] ?? null, 'card summary counts other session and parent');
assert_equal(1, count(file($dir . '/calls')), 'one batch process for all rows');
DibsLookupService::annotate_list($rows);
assert_equal(1, count(file($dir . '/calls')), 'repeat poll reuses cache');
$html = UiView::sessions_html($result['sessions'], 'csrf', [], 'https://example.invalid/task/{id}', $result['cards']);
assert_contains('ui-chip-dibs', $html, 'dashboard renders a Dibs chip');
assert_contains('task 10', $html, 'dashboard chip identifies task');
assert_contains('plan 5', $html, 'dashboard chip identifies plan');
assert_contains('1 other', $html, 'dashboard chip counts others');
assert_contains('https://example.invalid/task/10', $html, 'dashboard task chip links to configured URL');
putenv('SESSIONEER_LIVE_CLAIMS_CMD');
$off = DibsLookupService::annotate_list($rows);
assert_equal(null, $off['sessions'][0]['dibs'] ?? null, 'unavailable command omits per-row data');
assert_equal([], $off['cards'], 'unavailable command omits card data');
test_exit();
