<?php

declare(strict_types=1);

/**
 * Step 18, host integration: every archive path goes through ArchiveGuard. Written from the Contract only.
 *
 * Intent per group:
 *  - force_archive_error(): absent or null allowed; otherwise a string whose trimmed length is 1-200 characters
 *    (multibyte counted as characters), valid UTF-8, with no \p{Cc}\p{Cf}\p{Zl}\p{Zp}; every refusal message names
 *    --force-archive; the --no-task messages are unchanged.
 *  - kill() without force_archive returns exactly ArchiveGuard::check()'s refusal for an unfinished session and stops
 *    nothing - also with --force (force keeps its meaning and does not skip the guard), for a working session (the
 *    guard answers before the terminal's own working check) and through the dashboard's host `kill` action; a
 *    finished or exempt session is stopped as before. Finished means the CURRENT session_state `state` line; a ledger
 *    end_state done alone is not.
 *  - kill() with force_archive: validated first (an invalid value stops nothing, even on an unknown target); refused
 *    with "--force-archive is for Andres" when `from` resolves to a tracked session (name or conversation id), allowed
 *    with no `from` or an untracked one; a valid one skips the guard, and on a successful kill the reason and time land on the ledger row; a kill that fails stores
 *    nothing; a ledger failure never fails the kill.
 *  - --reap (launch_reap): an unfinished child is not archived and its result reason is the guard's message; a
 *    finished child is archived.
 *  - the rotation reaper (FlowService::archive_replaced with the real LaunchService::kill) still archives an idle,
 *    unfinished source whose receiver has started.
 *  - the 12h cleanup (cleanup_inactive_sessions) kills finished and exempt sessions and lists unfinished ones under
 *    `unfinished` without killing them.
 *  - MCP kill_session: never forwards a force_archive argument, so an unfinished session is still refused and its
 *    refusal text passes through; a finished one is stopped.
 * Sessions are tmux panes running `sleep` on an isolated tmux server under the temp root, with hand-written sidecars,
 * statuses and ledger rows; no agent process, no network, every database under the temp root.
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/lib/assert.php';

$root = sys_get_temp_dir() . '/sessioneer-test-archive-guard-kill-' . getmypid();
exec('rm -rf ' . escapeshellarg($root));
@mkdir($root . '/home/.claude/projects', 0700, true);
@mkdir($root . '/sidecars', 0700, true);
@mkdir($root . '/cache', 0700, true);
@mkdir($root . '/tmux', 0700, true);
@mkdir($root . '/work', 0700, true);
$claims = $root . '/claims-none';
file_put_contents($claims, "#!/bin/sh\nprintf '[]'\n");
chmod($claims, 0700);

foreach ([
    'TMUX_SOCKET' => $root . '/tmux/socket',
    'CACHE_DIR' => $root . '/cache',
    'SIDECAR_DIR' => $root . '/sidecars',
    'SESSIONS_SQLITE_FILE' => $root . '/sessions.sqlite',
    'PUSH_SQLITE_FILE' => $root . '/push.sqlite',
    'LEDGER_SQLITE_FILE' => $root . '/ledger.sqlite',
    'HISTORY_SQLITE_FILE' => $root . '/history.sqlite',
    'HISTORY_SNAPSHOT_DIR' => $root . '/snapshots',
    'HOME_ROOT' => $root . '/home',
    'CLAUDE_BIN' => __DIR__ . '/fixtures/fake_claude',
    'CODEX_BIN' => '/nonexistent/codex',
    'SESSION_LIST_CACHE_TTL_SECONDS' => '0',
    'OPENCODE_SERVE_URL' => 'http://127.0.0.1:1',
    'OPENCODE_DB_PATH' => $root . '/no-opencode.db',
    'CODEX_BRIDGE_SOCKET' => $root . '/no-codex-bridge.sock',
    'CLAUDE_HEADLESS_SOCKET' => $root . '/no-manager.sock',
    'OLLAMA_URL' => 'http://127.0.0.1:1',
    'SOCKET_CLIENT_FAIL_FAST_IF_ABSENT' => '1',
    'CLEANUP_THRESHOLD_SECONDS' => '2',
    'SESSIONEER_CLAIMS_CMD' => $claims,
    'MCP_WRITE_ENABLED' => '1',
    'MCP_LAUNCH_ROOTS' => $root . '/work',
] as $key => $value) {
    putenv("{$key}={$value}");
}
foreach (['SESSIONEER_DEBUG', 'SESSIONEER_STEP_CMD', 'SESSIONEER_SELF', 'SESSIONEER_SESSION_NAME', 'CODEX_THREAD_ID', 'CLAUDE_CONFIG_DIR'] as $key) {
    putenv($key);
}

if (!str_starts_with(\HostAgent\Services\Config::tmux_socket(), $root . '/') || !str_starts_with(\HostAgent\Services\Config::sidecar_dir(), $root . '/')
    || !str_starts_with(\HostAgent\Services\Config::sessions_sqlite_path(), $root . '/') || !str_starts_with(\HostAgent\Services\Config::ledger_sqlite_path(), $root . '/')) {
    fwrite(STDERR, "REFUSING TO RUN: configuration resolves to the real host.\n");
    exit(1);
}

register_shutdown_function(static function () use ($root): void {
    exec('tmux -S ' . escapeshellarg($root . '/tmux/socket') . ' kill-server 2>/dev/null');
    exec('rm -rf ' . escapeshellarg($root));
});

require_once dirname(__DIR__) . '/host-agent/lib/Sessions.php';

use HostAgent\Launch\LaunchService;
use HostAgent\Services\SessionLifecycleService;
use HostAgent\SessionFlow\FlowService;
use HostAgent\Stores\LaunchLedgerStore;
use HostAgent\Stores\SessionStateStore;
use HostAgent\Stores\SessionStatusStore;
use HostAgent\Stores\SidecarStore;
use HostAgent\Stores\SqliteDb;

const GUARD = 'HostAgent\Launch\ArchiveGuard';
const TAIL = 'archive anyway with --force-archive REASON or confirm on the dashboard';

/** The status line each end state comes from (LaunchLedgerStore::end_state_for). */
const STATE_LINES = [
    'done' => 'All planned work is done.',
    'safe to archive' => 'Safe to archive this session.',
];

/**
 * A tmux pane running `sleep` with its sidecar, status and ledger row. Options: agent, status (null = none),
 * end_state (written as the current session_state `state` line, which also sets the ledger end_state),
 * ledger_end_state (the ledger end_state alone), launcher, spawned_by.
 *
 * @param array<string, mixed> $o
 */
function pane(string $name, ?string $conv, array $o = []): void
{
    global $root;
    exec('tmux -S ' . escapeshellarg($root . '/tmux/socket') . ' new-session -d -s ' . escapeshellarg($name) . ' sleep 600 2>&1', $out, $rc);
    if ($rc !== 0) {
        fwrite(STDERR, "fixture: cannot start tmux session {$name}\n");
    }
    $agent = $o['agent'] ?? 'claude';
    $sidecar = ['workdir' => $root . '/work', 'spawned_at' => time(), 'agent_session_id' => $conv, 'spawned_by_app' => true, 'agent' => $agent, 'runtime' => 'tmux'];
    if (array_key_exists('spawned_by', $o)) {
        $sidecar['spawned_by'] = $o['spawned_by'];
    }
    SidecarStore::write_sidecar($name, $sidecar);
    $status = array_key_exists('status', $o) ? $o['status'] : 'idle';
    if ($status !== null) {
        SessionStatusStore::write_status($name, ['status' => $status, 'mode' => 'default']);
    }
    if (isset($o['launcher'])) {
        SidecarStore::set_launcher($name, $o['launcher'], null);
    }
    if ($conv !== null && $conv !== '') {
        LaunchLedgerStore::upsert($agent, $conv, ['session_name' => $name]);
        if (isset($o['ledger_end_state'])) {
            LaunchLedgerStore::set_end_state($agent, $conv, $o['ledger_end_state']);
        }
        if (isset($o['end_state'])) {
            SessionStateStore::merge($conv, ['state' => STATE_LINES[$o['end_state']]]);
        }
    }
}

function alive(string $name): bool
{
    global $root;
    exec('tmux -S ' . escapeshellarg($root . '/tmux/socket') . ' has-session -t ' . escapeshellarg('=' . $name) . ' 2>/dev/null', $out, $rc);

    return $rc === 0;
}

/** @param array<string, mixed> $request @return array<string, mixed> */
function kill(array $request): array
{
    try {
        return LaunchService::kill($request);
    } catch (Throwable $e) {
        assert_true(false, 'LaunchService::kill did not throw (' . get_class($e) . ': ' . $e->getMessage() . ')');

        return ['<threw>' => $e->getMessage()];
    }
}

function guard_reply(string $name): mixed
{
    return is_callable([GUARD, 'check']) ? call_user_func([GUARD, 'check'], $name) : ['<missing>' => GUARD];
}

function ledger_force(string $agent, string $conv): array
{
    $row = LaunchLedgerStore::read($agent, $conv) ?? [];

    return [$row['force_archive_reason'] ?? null, isset($row['force_archived_at']) ? (int)$row['force_archived_at'] : null];
}

function is_guard_refusal(mixed $reply): bool
{
    return is_array($reply) && ($reply['ok'] ?? null) === false && ($reply['needs_archive_confirm'] ?? null) === true
        && is_array($reply['archive_guard'] ?? null) && str_contains((string)($reply['message'] ?? ''), TAIL);
}

// ---------------------------------------------------------------------------------------------------------------------
echo "force_archive_error: accepted\n";
assert_true(method_exists(LaunchService::class, 'force_archive_error'), 'LaunchService::force_archive_error exists');
$fae = static fn (array $request): mixed => method_exists(LaunchService::class, 'force_archive_error') ? LaunchService::force_archive_error($request) : '<missing>';
$r200 = str_repeat('r', 200);
foreach ([
    'absent' => [],
    'null' => ['force_archive' => null],
    'one character' => ['force_archive' => 'x'],
    'a sentence' => ['force_archive' => 'superseded by plan 12'],
    'the dashboard default' => ['force_archive' => 'Confirmed on the dashboard'],
    '200 characters' => ['force_archive' => $r200],
    '200 multibyte characters' => ['force_archive' => str_repeat('é', 200)],
    'padded to 200 after trimming' => ['force_archive' => '  ' . $r200 . "\t "],
] as $label => $request) {
    assert_equal(null, $fae($request), "force_archive_error accepts {$label}");
}

echo "force_archive_error: refused\n";
foreach ([
    'empty' => '',
    'spaces only' => '    ',
    'tab and newline only' => "\t\n",
    '201 characters' => $r200 . 'x',
    '201 multibyte characters' => str_repeat('é', 201),
    'an embedded newline' => "a\nb",
    'an embedded tab' => "a\tb",
    'a right-to-left override (Cf)' => "a\u{202E}b",
    'a zero-width space (Cf)' => "a\u{200B}b",
    'a line separator (Zl)' => "a\u{2028}b",
    'a paragraph separator (Zp)' => "a\u{2029}b",
    'invalid UTF-8' => "a\xffb",
    'ESC' => "a\x1b[31m",
    'NUL' => "a\x00b",
    'DEL' => "a\x7fb",
    'a C1 control' => "a\u{009b}b",
    'an integer' => 5,
    'a boolean' => true,
    'an array' => ['x'],
] as $label => $value) {
    $error = $fae(['force_archive' => $value]);
    assert_true(is_string($error) && $error !== '<missing>' && str_contains($error, '--force-archive'), "force_archive_error refuses {$label} with a message naming --force-archive" . (is_string($error) ? " (got {$error})" : ''));
}
echo "no_task_reason_error messages are unchanged\n";
assert_equal('--no-task needs a reason of 1 to 200 characters', LaunchService::no_task_reason_error(['no_task_reason' => '']), 'no-task length message unchanged');
assert_equal('--no-task reason must be valid UTF-8 with no control or format characters', LaunchService::no_task_reason_error(['no_task_reason' => "a\nb"]), 'no-task character message unchanged');
assert_equal('--task and --no-task cannot be combined', LaunchService::no_task_reason_error(['no_task_reason' => 'r', 'task_id' => 3]), 'no-task combination message unchanged');

// ---------------------------------------------------------------------------------------------------------------------
echo "kill: an unfinished session is refused with the guard's reply\n";
pane('cc-gk-unfinished', 'conv-gk-unfinished');
$expected = guard_reply('cc-gk-unfinished');
$reply = kill(['target' => 'cc-gk-unfinished']);
assert_true(is_guard_refusal($reply), 'kill: refused with needs_archive_confirm and the guard message - got ' . substr((string)json_encode($reply), 0, 300));
assert_equal($expected, $reply, 'kill: the reply is exactly ArchiveGuard::check()\'s refusal');
assert_equal('no_task', $reply['archive_guard']['reason'] ?? null, 'kill: reason no_task');
assert_true(alive('cc-gk-unfinished') && SidecarStore::read_sidecar('cc-gk-unfinished') !== null, 'kill: the pane and its sidecar are untouched');
$byId = kill(['target' => 'conv-gk-unfinished']);
assert_true(is_guard_refusal($byId) && ($byId['name'] ?? null) === 'cc-gk-unfinished', 'kill by conversation id: refused, naming the resolved session');
$forced = kill(['target' => 'cc-gk-unfinished', 'force' => true]);
assert_true(is_guard_refusal($forced), '--force does not skip the guard');
assert_true(alive('cc-gk-unfinished'), '--force: the pane is still running');
$dash = dispatch_action(['action' => 'kill', 'session' => 'cc-gk-unfinished']);
assert_true(is_guard_refusal($dash), 'the host `kill` action (the dashboard Kill, forced) is refused too');
assert_true(alive('cc-gk-unfinished'), 'host kill: the pane is still running');
$cli = dispatch_action(['action' => 'launch_kill', 'target' => 'cc-gk-unfinished']);
assert_true(is_guard_refusal($cli), 'launch_kill (the CLI) is refused');

pane('cc-gk-working', 'conv-gk-working', ['status' => 'working']);
$reply = kill(['target' => 'cc-gk-working']);
assert_true(is_guard_refusal($reply), 'a working unfinished session gets the guard refusal before the terminal\'s working check');
assert_true(alive('cc-gk-working'), 'working: the pane is still running');

foreach (['codex' => 'thread-gk-codex', 'opencode' => 'ses_gkopencode'] as $agent => $conv) {
    pane('cc-gk-' . $agent, $conv, ['agent' => $agent]);
    assert_true(is_guard_refusal(kill(['target' => 'cc-gk-' . $agent, 'agent' => $agent])), "an unfinished {$agent} session is refused");
    assert_true(alive('cc-gk-' . $agent), "{$agent}: the pane is still running");
}

echo "kill: finished and exempt sessions stop as before\n";
foreach (['done', 'safe to archive'] as $state) {
    $name = 'cc-gk-' . str_replace(' ', '', $state);
    pane($name, 'conv-' . $name, ['end_state' => $state]);
    $reply = kill(['target' => $name]);
    assert_equal(true, $reply['ok'] ?? null, "kill: end state {$state} and idle is stopped" . (($reply['ok'] ?? false) === true ? '' : ' - got ' . substr((string)json_encode($reply), 0, 300)));
    assert_true(!alive($name) && SidecarStore::read_sidecar($name) === null, "kill: {$state}: the pane and sidecar are gone");
}
pane('cc-gk-noid', null);
assert_equal(true, kill(['target' => 'cc-gk-noid'])['ok'] ?? null, 'kill: a session with no conversation id is stopped');
pane('cc-gk-qp', 'conv-gk-qp', ['launcher' => 'quick prompt']);
assert_equal(true, kill(['target' => 'cc-gk-qp'])['ok'] ?? null, 'kill: a Quick Prompt session is stopped');
pane('cc-gk-done-working', 'conv-gk-done-working', ['end_state' => 'done', 'status' => 'working']);
assert_true(is_guard_refusal(kill(['target' => 'cc-gk-done-working', 'force' => true])), 'kill --force: end state done but working is unfinished, refused');
pane('cc-gk-ledger-done', 'conv-gk-ledger-done', ['ledger_end_state' => 'done']);
assert_true(is_guard_refusal(kill(['target' => 'cc-gk-ledger-done'])), 'kill: R1: a ledger end_state done with no current state is unfinished, refused');
assert_true(alive('cc-gk-ledger-done'), 'kill: R1: the pane is still running');

// ---------------------------------------------------------------------------------------------------------------------
echo "kill with force_archive\n";
pane('cc-gk-forced', 'conv-gk-forced');
$before = time();
$reply = kill(['target' => 'cc-gk-forced', 'force_archive' => 'superseded by plan 12']);
$after = time();
assert_equal(true, $reply['ok'] ?? null, 'force_archive: an unfinished session is stopped' . (($reply['ok'] ?? false) === true ? '' : ' - got ' . substr((string)json_encode($reply), 0, 300)));
assert_true(!alive('cc-gk-forced'), 'force_archive: the pane is gone');
[$reason, $at] = ledger_force('claude', 'conv-gk-forced');
assert_equal('superseded by plan 12', $reason, 'force_archive: the reason is on the ledger row');
assert_true(is_int($at) && $at >= $before && $at <= $after, 'force_archive: force_archived_at is the kill time');
assert_true((LaunchLedgerStore::read('claude', 'conv-gk-forced') ?? [])['archived_at'] !== null, 'force_archive: the row is archived as usual');

pane('cc-gk-forced-working', 'conv-gk-forced-working', ['status' => 'working']);
$reply = kill(['target' => 'cc-gk-forced-working', 'force_archive' => 'Confirmed on the dashboard']);
assert_equal(false, $reply['ok'] ?? null, 'force_archive without --force: a working session is still refused by the terminal check');
assert_true(($reply['needs_archive_confirm'] ?? false) !== true, 'force_archive without --force: that refusal is not the guard\'s');
assert_true(alive('cc-gk-forced-working'), 'force_archive without --force: the pane is still running');
assert_equal([null, null], ledger_force('claude', 'conv-gk-forced-working'), 'force_archive: a failed kill stores no reason');
$reply = kill(['target' => 'cc-gk-forced-working', 'force' => true, 'force_archive' => 'Confirmed on the dashboard']);
assert_equal(true, $reply['ok'] ?? null, 'force_archive with --force: a working session is stopped');
assert_equal('Confirmed on the dashboard', ledger_force('claude', 'conv-gk-forced-working')[0], 'force_archive with --force: the reason is stored');

pane('cc-gk-forced-done', 'conv-gk-forced-done', ['end_state' => 'done']);
assert_equal(true, kill(['target' => 'cc-gk-forced-done', 'force_archive' => 'tidy up'])['ok'] ?? null, 'force_archive on a finished session: stopped');
assert_equal('tidy up', ledger_force('claude', 'conv-gk-forced-done')[0], 'force_archive on a finished session: the reason is still stored');

echo "kill: force_archive from a tracked session is refused\n";
// R3: the CLI sends `from` (SESSIONEER_SELF); an override is Andres's call, never another session's.
pane('cc-gk-from', 'conv-gk-from');
foreach (['a tracked session name' => 'cc-gk-unfinished', 'a tracked conversation id' => 'conv-gk-unfinished'] as $label => $from) {
    $reply = kill(['target' => 'cc-gk-from', 'force_archive' => 'a peer says so', 'from' => $from]);
    assert_equal(false, $reply['ok'] ?? null, "R3: force_archive with from = {$label}: refused");
    assert_contains('--force-archive is for Andres', (string)($reply['message'] ?? ''), "R3: from = {$label}: the message says the override is for Andres");
    assert_true(alive('cc-gk-from') && SidecarStore::read_sidecar('cc-gk-from') !== null, "R3: from = {$label}: the session is still running");
}
$reply = dispatch_action(['action' => 'launch_kill', 'target' => 'cc-gk-from', 'force' => true, 'force_archive' => 'a peer says so', 'from' => 'cc-gk-unfinished']);
assert_contains('--force-archive is for Andres', (string)($reply['message'] ?? ''), 'R3: launch_kill with force and a tracked from: refused');
assert_true(alive('cc-gk-from'), 'R3: launch_kill: the session is still running');
assert_equal([null, null], ledger_force('claude', 'conv-gk-from'), 'R3: no reason stored');
pane('cc-gk-from-shell', 'conv-gk-from-shell');
$reply = kill(['target' => 'cc-gk-from-shell', 'force_archive' => 'from a plain shell', 'from' => 'cc-gk-not-tracked']);
assert_equal(true, $reply['ok'] ?? null, 'R3: a from that names no tracked session is allowed' . (($reply['ok'] ?? false) === true ? '' : ' - got ' . substr((string)json_encode($reply), 0, 300)));
assert_equal('from a plain shell', ledger_force('claude', 'conv-gk-from-shell')[0], 'R3: untracked from: the reason is stored');
pane('cc-gk-from-none', 'conv-gk-from-none');
assert_equal(true, kill(['target' => 'cc-gk-from-none', 'force_archive' => 'no caller'])['ok'] ?? null, 'R3: no from: allowed as before');

echo "kill: an invalid force_archive stops nothing\n";
pane('cc-gk-invalid', 'conv-gk-invalid', ['end_state' => 'done']);
foreach (['empty' => '', 'blank' => '   ', '201 characters' => str_repeat('z', 201), 'a newline' => "a\nb", 'an integer' => 7] as $label => $value) {
    $reply = kill(['target' => 'cc-gk-invalid', 'force_archive' => $value]);
    assert_equal(false, $reply['ok'] ?? null, "invalid force_archive ({$label}): refused");
    assert_contains('--force-archive', (string)($reply['message'] ?? ''), "invalid force_archive ({$label}): the message names --force-archive");
    assert_true(alive('cc-gk-invalid') && SidecarStore::read_sidecar('cc-gk-invalid') !== null, "invalid force_archive ({$label}): the finished session is not stopped");
}
assert_equal([null, null], ledger_force('claude', 'conv-gk-invalid'), 'invalid force_archive: no reason stored');
$reply = kill(['target' => 'cc-gk-no-such-session', 'force_archive' => '']);
assert_contains('--force-archive', (string)($reply['message'] ?? ''), 'invalid force_archive is checked before the target is resolved');

echo "kill: a ledger failure does not fail a forced archive\n";
pane('cc-gk-ledger-down', 'conv-gk-ledger-down');
@mkdir($root . '/ledger-is-a-directory', 0700, true);
putenv('LEDGER_SQLITE_FILE=' . $root . '/ledger-is-a-directory');
SqliteDb::reset_connections_for_tests();
$reply = kill(['target' => 'cc-gk-ledger-down', 'force_archive' => 'ledger is down']);
putenv('LEDGER_SQLITE_FILE=' . $root . '/ledger.sqlite');
SqliteDb::reset_connections_for_tests();
assert_equal(true, $reply['ok'] ?? null, 'ledger failure: the kill still succeeds' . (($reply['ok'] ?? false) === true ? '' : ' - got ' . substr((string)json_encode($reply), 0, 300)));
assert_true(!alive('cc-gk-ledger-down'), 'ledger failure: the pane is gone');

// ---------------------------------------------------------------------------------------------------------------------
echo "--reap: results carry the guard reason\n";
$parent = ['agent' => 'claude', 'profile' => null, 'agent_session_id' => 'conv-gk-parent', 'name' => 'cc-gk-parent'];
SidecarStore::write_sidecar('cc-gk-parent', ['workdir' => $root . '/work', 'spawned_at' => time(), 'agent_session_id' => 'conv-gk-parent', 'agent' => 'claude', 'runtime' => 'headless']);
SessionStatusStore::write_status('cc-gk-parent', ['status' => 'idle', 'mode' => 'default']);
// Reaped children are dormant headless sessions (no process, no manager): their stored status is what session_detail reports.
foreach (['cc-gk-child-open' => null, 'cc-gk-child-done' => 'done'] as $child => $state) {
    SidecarStore::write_sidecar($child, ['workdir' => $root . '/work', 'spawned_at' => time(), 'agent_session_id' => 'conv-' . $child, 'spawned_by_app' => true, 'agent' => 'claude', 'runtime' => 'headless', 'spawned_by' => $parent]);
    SessionStatusStore::write_status($child, ['status' => 'idle', 'mode' => 'default']);
    LaunchLedgerStore::upsert('claude', 'conv-' . $child, ['session_name' => $child]);
    if ($state !== null) {
        SessionStateStore::merge('conv-' . $child, ['state' => STATE_LINES[$state]]);
    }
}
$reap = dispatch_action(['action' => 'launch_reap', 'from' => 'cc-gk-parent']);
$results = [];
foreach ($reap['results'] ?? [] as $row) {
    $results[$row['name'] ?? ''] = $row;
}
assert_equal(true, $reap['ok'] ?? null, 'reap: ok');
assert_equal(false, $results['cc-gk-child-open']['archived'] ?? null, 'reap: an unfinished child is not archived');
assert_contains(TAIL, (string)($results['cc-gk-child-open']['reason'] ?? ''), 'reap: its reason is the guard\'s message');
assert_contains('cc-gk-child-open', (string)($results['cc-gk-child-open']['reason'] ?? ''), 'reap: naming the child');
assert_true(SidecarStore::read_sidecar('cc-gk-child-open') !== null, 'reap: the unfinished child is still tracked');
assert_equal(true, $results['cc-gk-child-done']['archived'] ?? null, 'reap: a finished child is archived' . (isset($results['cc-gk-child-done']) ? ' (reason: ' . ($results['cc-gk-child-done']['reason'] ?? '') . ')' : ''));
assert_equal(null, SidecarStore::read_sidecar('cc-gk-child-done'), 'reap: the finished child is gone');

// ---------------------------------------------------------------------------------------------------------------------
echo "rotation reaper: a started receiver still lets the source go\n";
pane('cc-gk-rot-src', 'conv-gk-rot-src');
SidecarStore::write_sidecar('cc-gk-rot-recv', ['workdir' => $root . '/work', 'spawned_at' => time(), 'agent_session_id' => 'conv-gk-rot-recv', 'agent' => 'claude', 'runtime' => 'headless']);
SessionStatusStore::write_status('cc-gk-rot-recv', ['status' => 'working', 'mode' => 'default']);
SidecarStore::set_rotation('cc-gk-rot-recv', 'cc-gk-rot-src', null);
SidecarStore::set_rotation('cc-gk-rot-src', null, 'cc-gk-rot-recv');
$pass = FlowService::archive_replaced([
    'clock' => static fn (): int => time(),
    'runner' => static fn (string $command, string $conversationId): array => ['exit' => 0, 'stdout' => '[]', 'stderr' => ''],
    'kill' => [LaunchService::class, 'kill'],
]);
$bySource = [];
foreach ($pass['results'] ?? [] as $row) {
    $bySource[$row['source'] ?? ''] = $row;
}
assert_equal('archived', $bySource['cc-gk-rot-src']['outcome'] ?? null, 'rotation reaper: the idle unfinished source is archived through the real kill (detail: ' . ($bySource['cc-gk-rot-src']['detail'] ?? '') . ')');
assert_true(!alive('cc-gk-rot-src'), 'rotation reaper: the source pane is gone');

// ---------------------------------------------------------------------------------------------------------------------
echo "MCP kill_session gets no override\n";
pane('cc-gk-mcp', 'conv-gk-mcp');
$mcp = static fn (array $args): array => dispatch_action(['action' => 'mcp_write', 'tool' => 'kill_session', 'args' => $args, 'client' => 'abcd1234']);
$reply = $mcp(['target' => 'cc-gk-mcp']);
assert_equal(false, $reply['ok'] ?? null, 'MCP kill_session: an unfinished session is refused');
assert_contains(TAIL, (string)($reply['message'] ?? ''), 'MCP kill_session: the guard\'s refusal text passes through');
$reply = $mcp(['target' => 'cc-gk-mcp', 'force_archive' => 'remote says so']);
assert_equal(false, $reply['ok'] ?? null, 'MCP kill_session: a force_archive argument is not forwarded');
assert_true(alive('cc-gk-mcp') && SidecarStore::read_sidecar('cc-gk-mcp') !== null, 'MCP kill_session: the session is still running');
assert_equal([null, null], ledger_force('claude', 'conv-gk-mcp'), 'MCP kill_session: no reason stored');
pane('cc-gk-mcp-done', 'conv-gk-mcp-done', ['end_state' => 'done']);
assert_equal(true, $mcp(['target' => 'cc-gk-mcp-done'])['ok'] ?? null, 'MCP kill_session: a finished session is stopped');

// ---------------------------------------------------------------------------------------------------------------------
echo "12h cleanup keeps unfinished sessions\n";
pane('cc-gk-old-open', 'conv-gk-old-open');
pane('cc-gk-old-done', 'conv-gk-old-done', ['end_state' => 'safe to archive']);
pane('cc-gk-old-noid', null);
sleep(3);
$cleanup = SessionLifecycleService::cleanup_inactive_sessions();
assert_true(array_key_exists('unfinished', $cleanup) && is_array($cleanup['unfinished']), 'cleanup: the reply has an `unfinished` list');
assert_true(in_array('cc-gk-old-open', $cleanup['unfinished'] ?? [], true), 'cleanup: the unfinished session is listed as unfinished');
assert_true(!in_array('cc-gk-old-open', $cleanup['killed'] ?? [], true) && !in_array('cc-gk-old-open', $cleanup['failed'] ?? [], true), 'cleanup: and neither killed nor failed');
assert_true(alive('cc-gk-old-open') && SidecarStore::read_sidecar('cc-gk-old-open') !== null, 'cleanup: the unfinished session is still running');
assert_true(in_array('cc-gk-old-done', $cleanup['killed'] ?? [], true) && !alive('cc-gk-old-done'), 'cleanup: a finished session is killed');
assert_true(in_array('cc-gk-old-noid', $cleanup['killed'] ?? [], true) && !alive('cc-gk-old-noid'), 'cleanup: an exempt session is killed');
assert_true(!in_array('cc-gk-old-done', $cleanup['unfinished'] ?? [], true), 'cleanup: a finished session is not listed as unfinished');

test_exit();
