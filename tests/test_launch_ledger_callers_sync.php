<?php

declare(strict_types=1);

/**
 * Archive reasons of the headless sync (ledger step 2): when `opencode serve`
 * no longer lists an OpenCode session, or a Codex thread is stale (not listed and
 * past its 300 s grace), sessioneer_headless_sync() deletes its sidecar and the
 * conversation's ledger row is archived with 'session gone'. Sessions the sync
 * still sees, a young unlisted Codex thread and another agent's rows stay live,
 * and the sync mirrors what it adopts into the ledger.
 *
 * Stub servers stand in for opencode serve (tests/fixtures/opencode_sync_stub.php)
 * and the Codex bridge (tests/fixtures/codex_list_stub.php): no real agent.
 */

require __DIR__ . '/lib/session_state.php';
require dirname(__DIR__) . '/host-agent/lib/Sessions.php';

use HostAgent\Stores\LaunchLedgerStore;
use HostAgent\Stores\SidecarStore;

$root = state_env('ledger-callers-sync');
putenv('LEDGER_SQLITE_FILE=' . $root . '/ledger.sqlite');
putenv('SESSIONEER_DEBUG');
putenv('HEADLESS_SYNC_SECONDS=0');
putenv('HEADLESS_ACTIVE_WINDOW_SECONDS=3600');
putenv('CODEX_BRIDGE_SOCKET=' . $root . '/bridge.sock');
putenv('SOCKET_CLIENT_FAIL_FAST_IF_ABSENT');

$now = time();
file_put_contents($root . '/threads.json', json_encode([
    ['id' => 'thr_listed', 'cwd' => '/tmp/codex-listed', 'createdAt' => $now - 60, 'updatedAt' => $now, 'status' => ['type' => 'idle'], 'model' => 'gpt-5.5'],
]));

$socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if ($socket === false) {
    throw new RuntimeException($error);
}
$address = stream_socket_get_name($socket, false);
fclose($socket);
putenv('OPENCODE_SERVE_URL=http://' . $address);

$http = proc_open(['php', '-S', $address, __DIR__ . '/fixtures/opencode_sync_stub.php'], [1 => ['file', $root . '/http.log', 'a'], 2 => ['file', $root . '/http.log', 'a']], $httpPipes);
$bridge = proc_open(['php', __DIR__ . '/fixtures/codex_list_stub.php', $root . '/bridge.sock', $root . '/threads.json'], [2 => ['file', $root . '/bridge.log', 'a']], $bridgePipes);
if (!is_resource($http) || !is_resource($bridge)) {
    throw new RuntimeException('Could not start the stub servers');
}
register_shutdown_function(static function () use ($http, $bridge): void {
    proc_terminate($http);
    proc_terminate($bridge);
    proc_close($http);
    proc_close($bridge);
});

function ledger_val(?array $row, string $key): mixed
{
    return $row !== null && array_key_exists($key, $row) ? $row[$key] : '<missing>';
}

function headless(string $name, string $agent, array $extra = []): void
{
    SidecarStore::write_sidecar($name, $extra + [
        'workdir' => '/w/' . $name,
        'spawned_at' => time(),
        'agent_session_id' => $name,
        'spawned_by_app' => true,
        'agent' => $agent,
        'runtime' => 'headless',
    ]);
    SidecarStore::set_task_id($name, 3033);
}

$ready = false;
for ($i = 0; $i < 60; $i++) {
    if (@file_get_contents('http://' . $address . '/api/session') !== false && file_exists($root . '/bridge.sock')) {
        $ready = true;
        break;
    }
    usleep(50000);
}
assert_true($ready, 'the stub servers are reachable');

headless('ses_gone', 'opencode');
headless('ses_idle', 'opencode', ['workdir' => '/tmp/project-b']);
headless('ses_claude_hl', 'claude');
headless('thr_stale', 'codex', ['spawned_at' => $now - 4000]);
headless('thr_young', 'codex', ['spawned_at' => $now - 10]);
headless('thr_listed', 'codex', ['workdir' => '/tmp/codex-listed']);
SidecarStore::write_sidecar('thr_nospawn', ['workdir' => '/w/ns', 'agent_session_id' => '', 'agent' => 'codex', 'runtime' => 'headless', 'spawned_at' => $now - 4000]);

foreach (['ses_gone', 'ses_idle', 'ses_claude_hl', 'thr_stale', 'thr_young', 'thr_listed'] as $conv) {
    $agent = str_starts_with($conv, 'ses_') && $conv !== 'ses_claude_hl' ? 'opencode' : (str_starts_with($conv, 'thr_') ? 'codex' : 'claude');
    assert_equal(null, ledger_val(LaunchLedgerStore::read($agent, $conv), 'archived_at'), "{$conv}: live before the sync");
}
$rowsBefore = count(LaunchLedgerStore::list([], 1000));

echo "A sync that sees both agents\n";
sessioneer_headless_sync();

assert_equal(null, SidecarStore::read_sidecar('ses_gone'), 'an OpenCode session serve no longer lists loses its sidecar');
$gone = LaunchLedgerStore::read('opencode', 'ses_gone');
assert_true($gone !== null, 'its ledger row survives');
assert_equal('session gone', ledger_val($gone, 'end_reason'), 'archived with the reason session gone');
assert_true(ledger_val($gone, 'archived_at') !== null, 'with an archive time');
assert_equal(3033, ledger_val($gone, 'task_id'), 'it keeps the task_id');
assert_equal('/w/ses_gone', ledger_val($gone, 'workdir'), 'and the workdir');

assert_true(SidecarStore::read_sidecar('ses_idle') !== null, 'a session serve still lists keeps its sidecar');
$idle = LaunchLedgerStore::read('opencode', 'ses_idle');
assert_equal(null, ledger_val($idle, 'archived_at'), 'and its row stays live');
assert_equal('/tmp/project-b', ledger_val($idle, 'workdir'), 'with the workdir the sync adopted');
assert_equal(3033, ledger_val($idle, 'task_id'), 'and the task_id it already had');

assert_true(SidecarStore::read_sidecar('ses_claude_hl') !== null, 'another agent headless row is not pruned by the OpenCode pass');
assert_equal(null, ledger_val(LaunchLedgerStore::read('claude', 'ses_claude_hl'), 'archived_at'), 'and its row stays live');

assert_equal(null, SidecarStore::read_sidecar('thr_stale'), 'a stale Codex thread loses its sidecar');
$stale = LaunchLedgerStore::read('codex', 'thr_stale');
assert_true($stale !== null, 'its ledger row survives');
assert_equal('session gone', ledger_val($stale, 'end_reason'), 'archived with the reason session gone');
assert_equal(3033, ledger_val($stale, 'task_id'), 'it keeps the task_id');
assert_equal('/w/thr_stale', ledger_val($stale, 'workdir'), 'and the workdir');

assert_true(SidecarStore::read_sidecar('thr_young') !== null, 'an unlisted Codex thread inside its grace period keeps its sidecar');
assert_equal(null, ledger_val(LaunchLedgerStore::read('codex', 'thr_young'), 'archived_at'), 'and its row stays live');
assert_true(SidecarStore::read_sidecar('thr_listed') !== null, 'a listed Codex thread keeps its sidecar');
$listed = LaunchLedgerStore::read('codex', 'thr_listed');
assert_equal(null, ledger_val($listed, 'archived_at'), 'and its row stays live');
assert_equal('/tmp/codex-listed', ledger_val($listed, 'workdir'), 'with the workdir the sync adopted');

assert_equal(null, SidecarStore::read_sidecar('thr_nospawn'), 'a stale Codex sidecar with no conversation id is still removed');
assert_equal($rowsBefore, count(LaunchLedgerStore::list([], 1000)), 'and the sync added no ledger row for it');

echo "A second sync changes nothing more\n";
$staleAt = ledger_val(LaunchLedgerStore::read('codex', 'thr_stale'), 'archived_at');
sessioneer_headless_sync();
assert_equal($staleAt, ledger_val(LaunchLedgerStore::read('codex', 'thr_stale'), 'archived_at'), 'an archived row keeps its archive time');
assert_equal('session gone', ledger_val(LaunchLedgerStore::read('opencode', 'ses_gone'), 'end_reason'), 'and its reason');
assert_equal(null, ledger_val(LaunchLedgerStore::read('codex', 'thr_young'), 'archived_at'), 'the young thread is still live');

echo "A ledger failure does not stop the sync\n";
$brokenDir = $root . '/ledger-is-a-directory';
mkdir($brokenDir, 0700, true);
putenv('LEDGER_SQLITE_FILE=' . $brokenDir);
$errorLog = $root . '/php-error.log';
touch($errorLog);
ini_set('error_log', $errorLog);
ini_set('log_errors', '1');
headless('ses_gone2', 'opencode');
headless('thr_stale2', 'codex', ['spawned_at' => $now - 4000]);
sessioneer_headless_sync();
assert_equal(null, SidecarStore::read_sidecar('ses_gone2'), 'the unlisted OpenCode sidecar is still removed');
assert_equal(null, SidecarStore::read_sidecar('thr_stale2'), 'the stale Codex sidecar is still removed');
clearstatcache();
assert_true(filesize($errorLog) > 0, 'the ledger failure is logged');

test_exit();
