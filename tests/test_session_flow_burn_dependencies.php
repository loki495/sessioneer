<?php

declare(strict_types=1);
$dir = sys_get_temp_dir() . '/flow-burn-live-' . bin2hex(random_bytes(6));
mkdir($dir, 0700);
foreach (['HOME_ROOT' => 'home', 'PUSH_SQLITE_FILE' => 'push.sqlite', 'SESSIONS_SQLITE_FILE' => 'sessions.sqlite', 'SIDECAR_DIR' => 'sidecars', 'CACHE_DIR' => 'cache', 'CODEX_BRIDGE_SOCKET' => 'missing.sock', 'CLAUDE_HEADLESS_SOCKET' => 'missing-claude.sock', 'OPENCODE_DB_PATH' => 'missing.db', 'OPENCODE_AUTH_PATH' => 'missing.json', 'SESSION_FLOW_THRESHOLDS' => 'thresholds.conf'] as $key => $value) putenv("$key=$dir/$value");
putenv('OPENCODE_GO_API_KEY=');
putenv('OPENCODE_SERVE_URL=http://127.0.0.1:1');
putenv('SOCKET_CLIENT_FAIL_FAST_IF_ABSENT=1');
putenv('CLAUDE_BIN=/nonexistent/claude');
putenv('CODEX_BIN=/nonexistent/codex');
register_shutdown_function(static function () use ($dir): void { exec('rm -rf ' . escapeshellarg($dir)); });
require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/lib/assert.php';
use HostAgent\Services\Config;
use HostAgent\SessionFlow\FlowService;
use HostAgent\Stores\GlobalStateStore;
use HostAgent\Stores\QuotaSnapshotStore;
use HostAgent\Stores\SessionStatusStore;
use HostAgent\Stores\SidecarStore;
file_put_contents($dir . '/thresholds.conf', '');
$now = time();
SidecarStore::write_sidecar('burn-live', ['workdir' => $dir, 'agent' => 'claude', 'profile' => 'work', 'runtime' => 'headless', 'agent_session_id' => '11111111-1111-4111-8111-111111111111']);
SidecarStore::set_model('burn-live', 'opus');
SidecarStore::set_effort('burn-live', 'high');
SessionStatusStore::write_status('burn-live', ['status' => 'idle', 'context_usage' => ['input_tokens' => 1000]]);
$deps = FlowService::live();
assert_true(is_callable($deps['burn'] ?? null), 'live assembles burn dependency');
foreach ([[$now - 120, 40], [$now - 60, 50], [$now, 60]] as [$captured, $pct]) {
    GlobalStateStore::write(Config::quota_live_state_key('work'), ['captured_at' => $captured, 'session' => ['pct' => $pct, 'resets_at' => $now + 7200], 'week_all' => ['pct' => 20, 'resets_at' => $now + 20000]]);
    @unlink($dir . '/cache/flow-quota.json');
    $deps = FlowService::live();
    $result = FlowService::next(['session' => 'burn-live'], $deps);
}
assert_equal('session', $result['burn']['window'] ?? null, 'live next estimates from provider snapshots');
assert_equal(3, $result['burn']['samples'] ?? null, 'live next keeps provider capture timestamps');
assert_equal('opus', $result['burn']['model'] ?? null, 'live burn carries sidecar model metadata');
assert_equal('high', $result['burn']['effort'] ?? null, 'live burn carries sidecar effort metadata');
assert_equal('PARK', $result['state'] ?? null, 'live burn drives decision without a receiver');
FlowService::next(['session' => 'burn-live'], $deps);
assert_equal(3, count(QuotaSnapshotStore::recent('claude/work', $now - 180)), 'repeated poll deduplicates snapshot');
test_exit();
