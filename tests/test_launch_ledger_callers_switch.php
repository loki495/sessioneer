<?php

declare(strict_types=1);

/**
 * Archive reasons of the Claude runtime paths that need the real headless
 * manager (ledger step 2), driven through dispatch_action() against a real
 * ClaudeHeadlessManager process running the scripted tests/fixtures/fake_claude_stream
 * (never the real claude, never billable) and the fake_claude pane stand-in on a
 * private tmux server:
 *
 *  - launch_kill of a headless Claude session archives its conversation 'killed',
 *    and resuming the conversation again makes the row live.
 *  - switch_runtime keeps ONE ledger row per conversation, live and following
 *    the new session name; a headless-to-tmux switch whose tmux start fails
 *    leaves the row archived 'runtime switch'; a tmux-to-headless switch whose
 *    headless start fails ends 'spawn failed' (the kill's 'killed' is replaced
 *    once the new sidecar is written and the spawn then fails).
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/lib/assert.php';
require_once __DIR__ . '/lib/archive_guard.php';
require_once __DIR__ . '/lib/claude_headless.php';

use HostAgent\Services\Config;
use HostAgent\Services\TmuxService;
use HostAgent\Stores\LaunchLedgerStore;
use HostAgent\Stores\SessionStatusStore;
use HostAgent\Stores\SidecarStore;

$root = sys_get_temp_dir() . '/sessioneer-test-ledger-switch-' . getmypid() . '-' . bin2hex(random_bytes(3));
mkdir($root . '/home/.claude/projects', 0700, true);
mkdir($root . '/work/project', 0700, true);
mkdir($root . '/sidecars', 0700, true);
mkdir($root . '/cache', 0700, true);
mkdir($root . '/tmux', 0700, true);

$realTmuxSocket = Config::tmux_socket();
$realSidecarDir = Config::sidecar_dir();
foreach ([
    'HOME' => $root . '/home',
    'HOME_ROOT' => $root . '/home',
    'TMUX_SOCKET' => $root . '/tmux/socket',
    'CLAUDE_BIN' => __DIR__ . '/fixtures/fake_claude',
    'CACHE_DIR' => $root . '/cache',
    'SIDECAR_DIR' => $root . '/sidecars',
    'SESSIONS_SQLITE_FILE' => $root . '/sessions.sqlite',
    'PUSH_SQLITE_FILE' => $root . '/push.sqlite',
    'LEDGER_SQLITE_FILE' => $root . '/ledger.sqlite',
    'SESSION_LIST_CACHE_TTL_SECONDS' => '0',
    'OPENCODE_SERVE_URL' => 'http://127.0.0.1:1',
    'OPENCODE_DB_PATH' => $root . '/no-opencode.db',
    'CODEX_BRIDGE_SOCKET' => $root . '/no-codex-bridge.sock',
    'CLAUDE_HEADLESS_SOCKET' => $root . '/mgr.sock',
    'SOCKET_CLIENT_FAIL_FAST_IF_ABSENT' => '1',
] as $key => $value) {
    putenv("{$key}={$value}");
}
foreach (['SESSIONEER_DEBUG', 'SESSIONEER_SELF', 'CODEX_THREAD_ID', 'CLAUDE_CONFIG_DIR'] as $key) {
    putenv($key);
}

if (Config::tmux_socket() === $realTmuxSocket || Config::sidecar_dir() === $realSidecarDir || !str_starts_with(Config::ledger_sqlite_path(), $root . '/')) {
    fwrite(STDERR, "REFUSING TO RUN: the tmux socket, sidecar dir or ledger resolves to the real host state.\n");
    exit(1);
}

require_once dirname(__DIR__) . '/host-agent/lib/Sessions.php';

/** @var array<int, array{proc: resource, sock: string, log: string, fake: string}> $managers */
$managers = [];

register_shutdown_function(static function () use (&$managers, $root): void {
    foreach ($managers as $m) {
        if (is_resource($m['proc'])) {
            @proc_terminate($m['proc'], SIGTERM);
            usleep(300000);
            @proc_terminate($m['proc'], SIGKILL);
            @proc_close($m['proc']);
        }
    }
    $socket = (string) getenv('TMUX_SOCKET');
    if (str_starts_with($socket, $root . '/')) {
        exec('tmux -S ' . escapeshellarg($socket) . ' kill-server 2>/dev/null');
    }
    exec('rm -rf ' . escapeshellarg($root));
});

/** @param array<string, mixed> $request @return array<string, mixed> */
function act(array $request): array
{
    return dispatch_action($request);
}

function ledger_val(?array $row, string $key): mixed
{
    return $row !== null && array_key_exists($key, $row) ? $row[$key] : '<missing>';
}

$workdir = $root . '/work/project';
$conv = '33333333-3333-4333-8333-333333333333';
$transcriptDir = $root . '/home/.claude/projects/' . preg_replace('/[^A-Za-z0-9]/', '-', $workdir);
mkdir($transcriptDir, 0700, true);
copy(__DIR__ . '/fixtures/transcript_sample.jsonl', "{$transcriptDir}/{$conv}.jsonl");

$m = start_manager($root, 'mgr');
assert_true(file_exists($m['sock']), 'the manager is up');

echo "Resume as headless is recorded live\n";
$resumed = act(['action' => 'resume', 'runtime' => 'headless', 'workdir' => $workdir, 'agent_session_id' => $conv]);
assert_equal(true, $resumed['ok'] ?? null, 'the conversation resumes headless: ' . json_encode($resumed));
$headless1 = (string) ($resumed['name'] ?? '');
SidecarStore::set_task_id($headless1, 3033);
$row = LaunchLedgerStore::read('claude', $conv);
assert_true($row !== null, 'the conversation has a ledger row');
assert_equal($headless1, ledger_val($row, 'session_name'), 'under the headless session name');
assert_equal(null, ledger_val($row, 'archived_at'), 'live');
assert_equal($workdir, ledger_val($row, 'workdir'), 'with the workdir');

echo "launch_kill archives with 'killed'\n";
archive_guard_mark_finished($headless1);
$kill = act(['action' => 'launch_kill', 'target' => $headless1, 'force' => true]);
assert_equal(true, $kill['ok'] ?? null, 'the launcher kill succeeds: ' . json_encode($kill));
assert_equal(null, SidecarStore::read_sidecar($headless1), 'the sidecar is deleted');
$row = LaunchLedgerStore::read('claude', $conv);
assert_equal('killed', ledger_val($row, 'end_reason'), 'the ledger row is archived with killed');
assert_true(ledger_val($row, 'archived_at') !== null, 'with an archive time');
assert_equal($workdir, ledger_val($row, 'workdir'), 'it keeps the workdir');
$count = count(LaunchLedgerStore::list([], 1000));
$refused = act(['action' => 'launch_kill', 'target' => 'claude-headless-nope']);
assert_equal(false, $refused['ok'] ?? null, 'killing an unknown session is refused');
assert_equal($count, count(LaunchLedgerStore::list([], 1000)), 'and writes no ledger row');
assert_equal('killed', ledger_val(LaunchLedgerStore::read('claude', $conv), 'end_reason'), 'and leaves the archived row as it was');

echo "Resuming the archived conversation makes the row live\n";
$again = act(['action' => 'resume', 'runtime' => 'headless', 'workdir' => $workdir, 'agent_session_id' => $conv]);
assert_equal(true, $again['ok'] ?? null, 'the conversation resumes again: ' . json_encode($again));
$headless2 = (string) ($again['name'] ?? '');
$row = LaunchLedgerStore::read('claude', $conv);
assert_equal(null, ledger_val($row, 'archived_at'), 'the row is live again');
assert_equal(null, ledger_val($row, 'end_reason'), 'with no end reason');
assert_equal($headless2, ledger_val($row, 'session_name'), 'under the new session name');
assert_equal(3033, ledger_val($row, 'task_id'), 'and the task_id from the first life');
assert_equal(1, count(LaunchLedgerStore::find($conv)), 'one row for the conversation');

echo "Switching runtime keeps one live row\n";
$toTmux = act(['action' => 'switch_runtime', 'session' => $headless2, 'runtime' => 'tmux']);
assert_equal(true, $toTmux['ok'] ?? null, 'headless to tmux succeeds: ' . json_encode($toTmux));
$tmuxName = (string) ($toTmux['name'] ?? '');
$row = LaunchLedgerStore::read('claude', $conv);
assert_equal(null, ledger_val($row, 'archived_at'), 'the row is live after the switch');
assert_equal(null, ledger_val($row, 'end_reason'), 'with no end reason');
assert_equal($tmuxName, ledger_val($row, 'session_name'), 'under the tmux session name');
assert_equal(1, count(LaunchLedgerStore::find($conv)), 'still one row');
assert_equal(3033, ledger_val($row, 'task_id'), 'with the task_id');

$toHeadless = act(['action' => 'switch_runtime', 'session' => $tmuxName, 'runtime' => 'headless']);
assert_equal(true, $toHeadless['ok'] ?? null, 'tmux to headless succeeds: ' . json_encode($toHeadless));
$headless3 = (string) ($toHeadless['name'] ?? '');
$row = LaunchLedgerStore::read('claude', $conv);
assert_equal(null, ledger_val($row, 'archived_at'), 'the row is live after the switch back');
assert_equal(null, ledger_val($row, 'end_reason'), 'with no end reason');
assert_equal($headless3, ledger_val($row, 'session_name'), 'under the headless session name');
assert_equal(1, count(LaunchLedgerStore::find($conv)), 'still one row');

echo "A refused switch leaves the row alone\n";
$before = LaunchLedgerStore::read('claude', $conv);
assert_equal(false, act(['action' => 'switch_runtime', 'session' => $headless3, 'runtime' => 'headless'])['ok'] ?? null, 'switching to the current runtime is refused');
assert_equal(false, act(['action' => 'switch_runtime', 'session' => $headless3, 'runtime' => 'bogus'])['ok'] ?? null, 'an unknown runtime is refused');
assert_equal($before, LaunchLedgerStore::read('claude', $conv), 'the ledger row is exactly as it was');

echo "A headless-to-tmux switch whose terminal start fails ends 'runtime switch'\n";
putenv('CLAUDE_BIN=/bin/false');
$failedSwitch = act(['action' => 'switch_runtime', 'session' => $headless3, 'runtime' => 'tmux']);
assert_equal(false, $failedSwitch['ok'] ?? null, 'the switch fails when the terminal session cannot start');
assert_equal(null, SidecarStore::read_sidecar($headless3), 'the headless sidecar is gone');
$row = LaunchLedgerStore::read('claude', $conv);
assert_true($row !== null, 'the conversation keeps its ledger row');
assert_equal('runtime switch', ledger_val($row, 'end_reason'), 'archived with the reason runtime switch');
assert_true(ledger_val($row, 'archived_at') !== null, 'with an archive time');
assert_equal(3033, ledger_val($row, 'task_id'), 'it keeps the task_id');
assert_equal(1, count(LaunchLedgerStore::find($conv)), 'still one row');
putenv('CLAUDE_BIN=' . __DIR__ . '/fixtures/fake_claude');

echo "A tmux-to-headless switch whose headless start fails ends 'spawn failed'\n";
$asPane = act(['action' => 'resume', 'runtime' => 'tmux', 'workdir' => $workdir, 'agent_session_id' => $conv]);
assert_equal(true, $asPane['ok'] ?? null, 'the archived conversation resumes in a pane: ' . json_encode($asPane));
$newTmux = array_values(array_filter(array_column(TmuxService::list_tracked_tmux_sessions(), 'name'), static fn (string $n): bool => (SidecarStore::read_sidecar($n)['agent_session_id'] ?? null) === $conv));
assert_equal(1, count($newTmux), 'exactly one tracked pane holds the conversation');
$paneName = (string) ($newTmux[0] ?? '');
$row = LaunchLedgerStore::read('claude', $conv);
assert_equal(null, ledger_val($row, 'archived_at'), 'the pane resume makes the row live');
assert_equal($paneName, ledger_val($row, 'session_name'), 'under the pane session name');
proc_terminate($m['proc'], SIGTERM);
wait_until(static fn (): bool => !proc_get_status($m['proc'])['running'], 12.0);
$down = act(['action' => 'switch_runtime', 'session' => $paneName, 'runtime' => 'headless']);
assert_equal(false, $down['ok'] ?? null, 'the switch fails with the manager down');
assert_equal(null, SidecarStore::read_sidecar($paneName), 'the pane sidecar is gone');
$row = LaunchLedgerStore::read('claude', $conv);
assert_true($row !== null, 'the conversation keeps its ledger row');
assert_true(ledger_val($row, 'archived_at') !== null, 'archived');
assert_equal('spawn failed', ledger_val($row, 'end_reason'), 'with the reason spawn failed');
assert_equal(1, count(LaunchLedgerStore::find($conv)), 'still one row');

test_exit();
