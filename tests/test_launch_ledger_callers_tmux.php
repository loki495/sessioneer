<?php

declare(strict_types=1);

/**
 * Archive reasons the tmux session paths pass to SidecarStore::delete_sidecar()
 * (ledger step 2): SessionLifecycleService::kill_agent_session() archives the
 * conversation's ledger row with 'killed', cleanup_inactive_sessions() with
 * 'reaped (idle)'; a refused kill, a pinned session or a still-fresh session
 * leaves its row live.
 *
 * Drives the real functions against a private tmux server (its own socket under
 * the test root, running only `sleep`): no claude binary and no real tmux
 * server. The sidecars are written by hand with a conversation id, which is all
 * the ledger mirror needs.
 */

require __DIR__ . '/lib/session_state.php';
require __DIR__ . '/lib/archive_guard.php';

use HostAgent\Services\SessionLifecycleService;
use HostAgent\Services\TmuxService;
use HostAgent\Stores\LaunchLedgerStore;
use HostAgent\Stores\SidecarStore;

// Registered before state_env() so it runs before that helper deletes the root
// (and with it the socket), or the private tmux server would be orphaned.
register_shutdown_function(static function (): void {
    TmuxService::tmux_run(['kill-server']);
});

$root = state_env('ledger-callers-tmux');
putenv('LEDGER_SQLITE_FILE=' . $root . '/ledger.sqlite');
putenv('CLEANUP_THRESHOLD_SECONDS=1');
putenv('SESSIONEER_DEBUG');
mkdir($root . '/tmux', 0700, true);

if (!str_starts_with((string) getenv('TMUX_SOCKET'), $root . '/')) {
    fwrite(STDERR, "REFUSING TO RUN: TMUX_SOCKET is not under the test root.\n");
    exit(1);
}

/** A live private tmux session with a sidecar bound to a conversation id. */
function tracked(string $name, string $conv, array $extra = []): void
{
    $started = TmuxService::tmux_run(['new-session', '-d', '-s', $name, 'sleep 300']);
    if ($started['exit'] !== 0) {
        fwrite(STDERR, "cannot start private tmux session {$name}: {$started['stderr']}\n");
        exit(1);
    }
    SidecarStore::write_sidecar($name, $extra + ['workdir' => '/w/' . $name, 'spawned_at' => time(), 'agent_session_id' => $conv, 'spawned_by_app' => true, 'agent' => 'claude']);
    SidecarStore::set_task_id($name, 3033);
}

function ledger(string $conv): ?array
{
    return LaunchLedgerStore::read('claude', $conv);
}

/** Reads a key without ?? so a stored null is told apart from a missing row or key. */
function val(?array $row, string $key): mixed
{
    return $row !== null && array_key_exists($key, $row) ? $row[$key] : '<missing>';
}

function tmux_alive(string $name): bool
{
    return TmuxService::tmux_run(['has-session', '-t', $name])['exit'] === 0;
}

echo "kill_agent_session archives with 'killed'\n";
tracked('kt-kill', 'conv-kt-kill');
assert_equal(null, ledger('conv-kt-kill')['archived_at'] ?? null, 'the row is live before the kill');
$result = SessionLifecycleService::kill_agent_session('kt-kill');
assert_equal(true, $result['ok'] ?? null, 'the kill succeeds');
assert_true(!tmux_alive('kt-kill'), 'the tmux session is gone');
assert_equal(null, SidecarStore::read_sidecar('kt-kill'), 'the sidecar is deleted');
$row = ledger('conv-kt-kill');
assert_true($row !== null, 'the ledger row survives the kill');
assert_true(($row['archived_at'] ?? null) !== null, 'the ledger row is archived');
assert_equal('killed', $row['end_reason'] ?? null, 'with the reason killed');
assert_equal(3033, $row['task_id'] ?? null, 'it keeps the task_id');
assert_equal('/w/kt-kill', $row['workdir'] ?? null, 'it keeps the workdir');

echo "A refused kill leaves the row live\n";
tracked('kt-keep', 'conv-kt-keep');
$refused = SessionLifecycleService::kill_agent_session('kt-not-tracked');
assert_equal(false, $refused['ok'] ?? null, 'killing an unknown name is refused');
assert_equal(null, val(ledger('conv-kt-keep'), 'archived_at'), 'a refused kill archives nothing');
assert_equal(null, ledger('conv-kt-not-tracked'), 'and creates no row');
assert_true(SidecarStore::read_sidecar('kt-keep') !== null, 'the other sidecar is untouched');

echo "A tmux session that was never mirrored is still recorded by the kill\n";
tracked('kt-unseen', 'conv-kt-unseen');
$pdo = new PDO('sqlite:' . getenv('LEDGER_SQLITE_FILE'));
$pdo->prepare('DELETE FROM launch_ledger WHERE conversation_id = ?')->execute(['conv-kt-unseen']);
assert_equal(null, ledger('conv-kt-unseen'), 'the row is missing before the kill');
SessionLifecycleService::kill_agent_session('kt-unseen');
assert_equal('killed', ledger('conv-kt-unseen')['end_reason'] ?? null, 'the kill mirrors then archives it');
assert_equal(3033, ledger('conv-kt-unseen')['task_id'] ?? null, 'with the sidecar data');

echo "A killed session with no conversation id writes no ledger row\n";
TmuxService::tmux_run(['new-session', '-d', '-s', 'kt-noconv', 'sleep 300']);
SidecarStore::write_sidecar('kt-noconv', ['workdir' => '/w/noconv', 'spawned_at' => time(), 'agent' => 'claude']);
$count = (int) $pdo->query('SELECT COUNT(*) FROM launch_ledger')->fetchColumn();
SessionLifecycleService::kill_agent_session('kt-noconv');
assert_equal($count, (int) $pdo->query('SELECT COUNT(*) FROM launch_ledger')->fetchColumn(), 'no row is written');
assert_equal(null, SidecarStore::read_sidecar('kt-noconv'), 'the sidecar is still deleted');

echo "cleanup_inactive_sessions archives with 'reaped (idle)'\n";
tracked('kt-idle', 'conv-kt-idle');
tracked('kt-pinned', 'conv-kt-pinned');
SidecarStore::set_pinned('kt-pinned', true);
$fresh = ledger('conv-kt-idle');
assert_equal(null, val($fresh, 'archived_at'), 'the row is live before the reap');
archive_guard_mark_finished('kt-idle');
archive_guard_mark_finished('kt-keep');
sleep(2);
$cleanup = SessionLifecycleService::cleanup_inactive_sessions();
assert_true(in_array('kt-idle', $cleanup['killed'] ?? [], true), 'the idle session is reaped');
assert_true(in_array('kt-pinned', $cleanup['kept'] ?? [], true), 'the pinned session is kept');
assert_true(in_array('kt-keep', $cleanup['killed'] ?? [], true), 'the other idle session is reaped too');
$idle = ledger('conv-kt-idle');
assert_true(($idle['archived_at'] ?? null) !== null, 'the reaped row is archived');
assert_equal('reaped (idle)', $idle['end_reason'] ?? null, 'with the reason reaped (idle)');
assert_equal(3033, $idle['task_id'] ?? null, 'it keeps the task_id');
assert_equal('reaped (idle)', ledger('conv-kt-keep')['end_reason'] ?? null, 'every reaped session is archived with that reason');
$pinned = ledger('conv-kt-pinned');
assert_equal(null, val($pinned, 'archived_at'), 'a pinned session row stays live');
assert_equal(null, val($pinned, 'end_reason'), 'with no end reason');
assert_true(SidecarStore::read_sidecar('kt-pinned') !== null, 'and its sidecar stays');

echo "A session inside the threshold is not reaped\n";
putenv('CLEANUP_THRESHOLD_SECONDS=3600');
tracked('kt-fresh', 'conv-kt-fresh');
$cleanup = SessionLifecycleService::cleanup_inactive_sessions();
assert_true(!in_array('kt-fresh', $cleanup['killed'] ?? [], true), 'a fresh session is not reaped');
assert_equal(null, val(ledger('conv-kt-fresh'), 'archived_at'), 'its ledger row stays live');
assert_equal(null, val(ledger('conv-kt-fresh'), 'end_reason'), 'with no end reason');

echo "A ledger failure does not stop a kill or a reap\n";
$brokenDir = $root . '/ledger-is-a-directory';
mkdir($brokenDir, 0700, true);
putenv('LEDGER_SQLITE_FILE=' . $brokenDir);
$errorLog = $root . '/php-error.log';
touch($errorLog);
ini_set('error_log', $errorLog);
ini_set('log_errors', '1');
tracked('kt-broken', 'conv-kt-broken');
$killed = SessionLifecycleService::kill_agent_session('kt-broken');
assert_equal(true, $killed['ok'] ?? null, 'the kill still succeeds');
assert_true(!tmux_alive('kt-broken'), 'the tmux session is gone');
assert_equal(null, SidecarStore::read_sidecar('kt-broken'), 'the sidecar is deleted');
clearstatcache();
assert_true(filesize($errorLog) > 0, 'the ledger failure is logged');
putenv('CLEANUP_THRESHOLD_SECONDS=1');
tracked('kt-broken-idle', 'conv-kt-broken-idle');
// With the ledger unreadable the archive guard can only refuse; a Quick Prompt session is exempt before the ledger is read.
SidecarStore::set_launcher('kt-broken-idle', 'quick prompt', null);
sleep(2);
$cleanup = SessionLifecycleService::cleanup_inactive_sessions();
assert_true(in_array('kt-broken-idle', $cleanup['killed'] ?? [], true), 'the reap still kills the idle session');
assert_equal(null, SidecarStore::read_sidecar('kt-broken-idle'), 'and deletes its sidecar');

test_exit();
