<?php

declare(strict_types=1);

/**
 * Launcher provenance of the dashboard's own `create` and `resume` actions
 * (ledger step 3): a session the web UI creates or resumes is stamped
 * launcher 'dashboard' (launcher_id null) on its sidecar and its ledger row.
 *
 * Intent per group:
 *  - Create: a Claude headless create (explicit runtime or the default), a
 *    Claude tmux create and an Ollama headless create are all stamped
 *    'dashboard' after success; a refused create (relative or missing workdir,
 *    unknown runtime) stamps nothing and leaves no row.
 *  - Resume: a plain dashboard resume of an archived conversation goes through
 *    LaunchService as 'dashboard' and stamps both the new session and the
 *    conversation's ledger row; the tmux resume is stamped the same; a refused
 *    resume (no transcript, blank id) stamps nothing.
 *  - First wins: a dashboard resume of a conversation another launcher started
 *    keeps that launcher on the ledger row, and a later CLI launch on a
 *    dashboard-launched conversation does not take it over.
 *
 * A REAL ClaudeHeadlessManager drives the scripted tests/fixtures/fake_claude_stream;
 * tmux is an isolated server under the temp root running the fake_claude stand-in;
 * the Ollama server is tests/fixtures/ollama_stub.php on a free local port.
 * Never spawns the real `claude` or touches a real tmux server, no network.
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/lib/assert.php';
require_once __DIR__ . '/lib/archive_guard.php';
require_once __DIR__ . '/lib/claude_headless.php';
require_once __DIR__ . '/lib/free_port.php';

$root = sys_get_temp_dir() . '/sessioneer-test-launch-provenance-dash-' . getmypid();
@mkdir($root . '/home/.claude/projects', 0700, true);
@mkdir($root . '/work', 0700, true);

foreach ([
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
    'OLLAMA_URL' => 'http://127.0.0.1:1',
    'SOCKET_CLIENT_FAIL_FAST_IF_ABSENT' => '1',
    'HOME_ROOT' => $root . '/home',
    'CLAUDE_HEADLESS_SOCKET' => $root . '/mgr.sock',
] as $key => $value) {
    putenv("{$key}={$value}");
}
foreach (['SESSIONEER_DEBUG', 'SESSIONEER_SELF', 'SESSIONEER_SESSION_NAME', 'CODEX_THREAD_ID', 'CLAUDE_CONFIG_DIR'] as $key) {
    putenv($key);
}

if (!str_starts_with(\HostAgent\Services\Config::tmux_socket(), $root . '/') || !str_starts_with(\HostAgent\Services\Config::sidecar_dir(), $root . '/') || !str_starts_with(\HostAgent\Services\Config::sessions_sqlite_path(), $root . '/')) {
    fwrite(STDERR, "REFUSING TO RUN: configuration resolves to the real host.\n");
    exit(1);
}

@mkdir((string)getenv('SIDECAR_DIR'), 0700, true);
@mkdir((string)getenv('CACHE_DIR'), 0700, true);
@mkdir(dirname((string)getenv('TMUX_SOCKET')), 0700, true);

require_once dirname(__DIR__) . '/host-agent/lib/Sessions.php';

use HostAgent\Services\TmuxService;
use HostAgent\Stores\LaunchLedgerStore;
use HostAgent\Stores\SessionStatusStore;
use HostAgent\Stores\SidecarStore;

/** @var array<int, array{proc: resource, sock: string, log: string, fake: string}> $managers */
$managers = [];
/** @var array<int, string> $made */
$made = [];

register_shutdown_function(static function () use (&$managers, &$made, $root): void {
    foreach ($managers as $m) {
        if (is_resource($m['proc'])) {
            @proc_terminate($m['proc'], SIGTERM);
            usleep(300000);
            @proc_terminate($m['proc'], SIGKILL);
            @proc_close($m['proc']);
        }
    }
    foreach ($made as $name) {
        SidecarStore::delete_sidecar($name);
        SessionStatusStore::delete_status($name);
    }
    $socket = (string)getenv('TMUX_SOCKET');
    if (str_starts_with($socket, $root . '/')) {
        exec('tmux -S ' . escapeshellarg($socket) . ' kill-server 2>/dev/null');
    }
    exec('rm -rf ' . escapeshellarg($root));
});

/** @param array<string, mixed> $request @return array<string, mixed> */
function act(array $request): array
{
    global $made;
    $reply = dispatch_action($request);
    foreach (['name', 'session'] as $key) {
        if (is_string($reply[$key] ?? null)) {
            $made[] = $reply[$key];
        }
    }

    return $reply;
}

function status_of(string $name): string
{
    return (string)(dispatch_action(['action' => 'session_detail', 'session' => $name])['status'] ?? '?');
}

function conv_of(string $name): string
{
    return (string)wait_until(static fn (): string => (string)(SidecarStore::read_sidecar($name)['agent_session_id'] ?? ''));
}

/** @return array{0: mixed, 1: mixed} */
function stamp_of(string $name): array
{
    $row = SidecarStore::read_sidecar($name) ?? [];

    return [array_key_exists('launcher', $row) ? $row['launcher'] : '<missing>', array_key_exists('launcher_id', $row) ? $row['launcher_id'] : '<missing>'];
}

/** @return array{0: mixed, 1: mixed} */
function ledger_of(string $agent, string $conv): array
{
    $pair = static function () use ($agent, $conv): array {
        $row = LaunchLedgerStore::read($agent, $conv);

        return $row === null ? ['<no row>', '<no row>'] : [$row['launcher'], $row['launcher_id']];
    };
    wait_until(static fn (): bool => $pair()[0] !== null && $pair()[0] !== '<no row>', 4.0);

    return $pair();
}

/** @return list<string> */
function tmux_names(): array
{
    return array_column(TmuxService::list_tracked_tmux_sessions(), 'name');
}

function canned_transcript(string $conv, string $workdir): void
{
    global $root;
    $dir = $root . '/home/.claude/projects/' . preg_replace('/[^A-Za-z0-9]/', '-', $workdir);
    @mkdir($dir, 0700, true);
    file_put_contents("{$dir}/{$conv}.jsonl", json_encode(['type' => 'user', 'cwd' => $workdir, 'message' => ['role' => 'user', 'content' => 'x']]) . "\n");
}

$stubState = $root . '/ollama-state.json';
file_put_contents($stubState, json_encode(['mode' => 'normal']));
$stubPort = test_free_port();
$stub = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$stubPort}", __DIR__ . '/fixtures/ollama_stub.php', $stubState], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $stubPipes);
if (!is_resource($stub)) {
    fwrite(STDERR, "failed to start the Ollama stub\n");
    exit(1);
}
register_shutdown_function(static function () use ($stub): void {
    @proc_terminate($stub, SIGKILL);
    @proc_close($stub);
});
putenv("OLLAMA_URL=http://127.0.0.1:{$stubPort}");
wait_until(static fn (): bool => (bool)@file_get_contents("http://127.0.0.1:{$stubPort}/api/tags"), 5.0);

$m = start_manager($root, 'mgr', ['CLAUDE_HEADLESS_MAX_CHILDREN' => '20']);
$workdir = $root . '/work/project';
@mkdir($workdir, 0700, true);

echo "Create: Claude headless\n";
$created = act(['action' => 'create', 'agent' => 'claude', 'runtime' => 'headless', 'workdir' => $workdir]);
assert_equal(true, $created['ok'] ?? null, 'create succeeds' . (($created['ok'] ?? false) === true ? '' : ' - got ' . json_encode($created)));
$name = (string)($created['name'] ?? '');
assert_equal(['dashboard', null], stamp_of($name), 'the new session is stamped dashboard with a null id');
$conv = conv_of($name);
assert_true($conv !== '', 'it has a conversation id');
assert_equal(['dashboard', null], ledger_of('claude', $conv), 'and so is its ledger row');
$byDefault = act(['action' => 'create', 'agent' => 'claude', 'workdir' => $workdir]);
assert_equal(['dashboard', null], stamp_of((string)($byDefault['name'] ?? '')), 'a create naming no runtime (headless by default) is stamped too');

echo "Create: Claude tmux\n";
$before = tmux_names();
$asTmux = act(['action' => 'create', 'agent' => 'claude', 'runtime' => 'tmux', 'workdir' => $workdir]);
assert_equal(true, $asTmux['ok'] ?? null, 'a tmux create succeeds' . (($asTmux['ok'] ?? false) === true ? '' : ' - got ' . json_encode($asTmux)));
$new = array_values(array_diff(tmux_names(), $before));
assert_equal(1, count($new), 'one new tmux session appeared');
$tmuxName = (string)($new[0] ?? '');
$made[] = $tmuxName;
assert_equal(['dashboard', null], stamp_of($tmuxName), 'it is stamped dashboard');
$tmuxConv = (string)(SidecarStore::read_sidecar($tmuxName)['agent_session_id'] ?? '');
assert_true($tmuxConv !== '', 'it has a conversation id');
assert_equal(['dashboard', null], ledger_of('claude', $tmuxConv), 'and so is its ledger row');

echo "Create: Ollama headless\n";
$ollama = act(['action' => 'create', 'agent' => 'ollama', 'workdir' => $workdir, 'model' => 'chat-one:1b']);
assert_equal(true, $ollama['ok'] ?? null, 'an Ollama create succeeds' . (($ollama['ok'] ?? false) === true ? '' : ' - got ' . json_encode($ollama)));
$ollamaName = (string)($ollama['name'] ?? '');
assert_equal(['dashboard', null], stamp_of($ollamaName), 'it is stamped dashboard');
assert_equal(['dashboard', null], ledger_of('ollama', $ollamaName), 'with its ledger row under the ollama agent');

echo "Create: refusals stamp nothing\n";
$rows = count(LaunchLedgerStore::list([], 1000));
$sidecars = count(SidecarStore::all_names());
foreach ([
    'a relative workdir' => ['agent' => 'claude', 'runtime' => 'headless', 'workdir' => 'relative/path'],
    'a missing workdir' => ['agent' => 'claude', 'runtime' => 'headless', 'workdir' => $root . '/does-not-exist'],
    'an unknown runtime' => ['agent' => 'claude', 'runtime' => 'docker', 'workdir' => $workdir],
] as $label => $request) {
    $reply = act(['action' => 'create'] + $request);
    assert_equal(false, $reply['ok'] ?? null, "{$label}: refused");
}
assert_equal($sidecars, count(SidecarStore::all_names()), 'no sidecar was created by the refusals');
assert_equal($rows, count(LaunchLedgerStore::list([], 1000)), 'and no ledger row');

echo "Resume: a conversation the ledger has never seen\n";
$archivedConv = '22222222-2222-4222-8222-222222222222';
canned_transcript($archivedConv, $workdir);
assert_equal(null, LaunchLedgerStore::read('claude', $archivedConv), 'precondition: no ledger row for the conversation');
$resumed = act(['action' => 'resume', 'workdir' => $workdir, 'agent_session_id' => $archivedConv]);
assert_equal(true, $resumed['ok'] ?? null, 'the dashboard resume succeeds' . (($resumed['ok'] ?? false) === true ? '' : ' - got ' . json_encode($resumed)));
$resumedName = (string)($resumed['name'] ?? '');
assert_equal(['dashboard', null], stamp_of($resumedName), 'the resumed session is stamped dashboard');
assert_equal(['dashboard', null], ledger_of('claude', $archivedConv), 'and so is the conversation\'s ledger row');
assert_true((bool)wait_until(static fn (): bool => status_of($resumedName) === 'idle'), 'the resumed session settles');
archive_guard_mark_finished($resumedName);
assert_equal(true, act(['action' => 'kill', 'session' => $resumedName])['ok'] ?? null, 'it is killed');
$later = dispatch_action(['action' => 'launch', 'agent_session_id' => $archivedConv, 'prompt' => 'cli resume']);
$made[] = (string)($later['name'] ?? '');
assert_equal('resumed', $later['action'] ?? null, 'a CLI launch resumes the same conversation' . (($later['ok'] ?? false) === true ? '' : ' - got ' . json_encode($later)));
assert_equal(['cli', null], stamp_of((string)($later['name'] ?? '')), 'the new session is its own cli launch');
assert_equal(['dashboard', null], ledger_of('claude', $archivedConv), 'but the ledger row keeps dashboard, its first launcher');

echo "Resume: a conversation another launcher started\n";
$adoptReply = dispatch_action(['action' => 'launch', 'prompt' => 'adopted words', 'workdir' => $workdir, 'launcher' => 'adopt', 'launcher_id' => 'plan-5']);
$adoptName = (string)($adoptReply['name'] ?? '');
$made[] = $adoptName;
$adoptConv = conv_of($adoptName);
canned_transcript($adoptConv, $workdir);
assert_true((bool)wait_until(static fn (): bool => status_of($adoptName) === 'idle'), 'the adopted session settles');
archive_guard_mark_finished($adoptName);
act(['action' => 'kill', 'session' => $adoptName]);
$redo = act(['action' => 'resume', 'workdir' => $workdir, 'agent_session_id' => $adoptConv]);
assert_equal(true, $redo['ok'] ?? null, 'the dashboard resumes it' . (($redo['ok'] ?? false) === true ? '' : ' - got ' . json_encode($redo)));
assert_equal(['dashboard', null], stamp_of((string)($redo['name'] ?? '')), 'the new session\'s own sidecar says dashboard');
assert_equal(['adopt', 'plan-5'], ledger_of('claude', $adoptConv), 'while the ledger row keeps adopt and its id');

echo "Resume: tmux\n";
$tmuxConvArchived = '33333333-3333-4333-8333-333333333333';
canned_transcript($tmuxConvArchived, $workdir);
// tmux session names carry a one-second timestamp: the earlier tmux create must not share it.
sleep(1);
$before = tmux_names();
$tmuxResume = act(['action' => 'resume', 'runtime' => 'tmux', 'workdir' => $workdir, 'agent_session_id' => $tmuxConvArchived]);
assert_equal(true, $tmuxResume['ok'] ?? null, 'the tmux resume succeeds' . (($tmuxResume['ok'] ?? false) === true ? '' : ' - got ' . json_encode($tmuxResume)));
$new = array_values(array_diff(tmux_names(), $before));
assert_equal(1, count($new), 'one new tmux session appeared');
$resumedTmux = (string)($new[0] ?? '');
$made[] = $resumedTmux;
assert_equal(['dashboard', null], stamp_of($resumedTmux), 'the resumed pane is stamped dashboard');
assert_equal(['dashboard', null], ledger_of('claude', $tmuxConvArchived), 'and so is the ledger row');

echo "Resume: refusals stamp nothing\n";
$rows = count(LaunchLedgerStore::list([], 1000));
$sidecars = count(SidecarStore::all_names());
foreach ([
    'a conversation with no transcript' => ['workdir' => $workdir, 'agent_session_id' => 'no-such-conversation'],
    'a blank conversation id' => ['workdir' => $workdir, 'agent_session_id' => ''],
    'a relative workdir' => ['workdir' => 'relative', 'agent_session_id' => '44444444-4444-4444-8444-444444444444'],
] as $label => $request) {
    $reply = act(['action' => 'resume'] + $request);
    assert_equal(false, $reply['ok'] ?? null, "{$label}: refused");
}
assert_equal($sidecars, count(SidecarStore::all_names()), 'no sidecar was created by the refusals');
assert_equal($rows, count(LaunchLedgerStore::list([], 1000)), 'and no ledger row');

test_exit();
