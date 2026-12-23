<?php

declare(strict_types=1);

/**
 * Launcher provenance of the MCP run tools (ledger step 3): McpRunService
 * launch_session and resume_session pass launcher 'mcp' with the client id
 * prefix as launcher_id, and the session they create or resume is stamped
 * with that pair on its sidecar and its ledger row.
 *
 * Intent per group:
 *  - launch_session: the new session carries ('mcp', client id); a different
 *    client gets its own id; a client id longer than the 8-character stamp
 *    prefix is recorded as a prefix of itself that still fits the id pattern.
 *  - resume_session: resuming an untracked conversation stamps the resumed
 *    session and, for a conversation the ledger has not seen, its row;
 *    resuming a conversation another launcher started leaves the ledger row
 *    alone; resuming a live tracked session ('reused') stamps nothing.
 *  - Refusals: a workdir outside the launch roots, a disabled write gate and an
 *    unknown conversation stamp nothing and leave no row.
 *  - The host `launch` action cannot be used to claim 'mcp': a launcher 'mcp'
 *    sent through it is discarded. Neither `launch` nor `create` can claim
 *    'quick prompt' (it exempts a session from the archive guard): it and its
 *    launcher_id are discarded.
 *
 * A REAL ClaudeHeadlessManager drives the scripted tests/fixtures/fake_claude_stream;
 * never spawns the real `claude`, never billable, no network.
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/lib/assert.php';
require_once __DIR__ . '/lib/archive_guard.php';
require_once __DIR__ . '/lib/claude_headless.php';

$root = sys_get_temp_dir() . '/sessioneer-test-launch-provenance-mcp-' . getmypid();
@mkdir($root . '/home/.claude/projects', 0700, true);
@mkdir($root . '/work/project', 0700, true);
@mkdir($root . '/outside', 0700, true);
$root = (string)realpath($root);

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
    'CODEX_BIN' => '/nonexistent/codex',
    'SOCKET_CLIENT_FAIL_FAST_IF_ABSENT' => '1',
    'MCP_WRITE_ENABLED' => '1',
    'MCP_LAUNCH_ROOTS' => $root . '/work',
    'HOME_ROOT' => $root . '/home',
    'CLAUDE_HEADLESS_SOCKET' => $root . '/mgr.sock',
    'GIT_CONFIG_GLOBAL' => '/dev/null',
    'GIT_CONFIG_NOSYSTEM' => '1',
] as $key => $value) {
    putenv("{$key}={$value}");
}
foreach (['SESSIONEER_DEBUG', 'SESSIONEER_SELF', 'SESSIONEER_SESSION_NAME', 'CODEX_THREAD_ID', 'CLAUDE_CONFIG_DIR'] as $key) {
    putenv($key);
}

if (!str_starts_with(\HostAgent\Services\Config::sidecar_dir(), $root . '/') || !str_starts_with(\HostAgent\Services\Config::sessions_sqlite_path(), $root . '/')) {
    fwrite(STDERR, "REFUSING TO RUN: configuration resolves to the real host.\n");
    exit(1);
}

@mkdir((string)getenv('SIDECAR_DIR'), 0700, true);
@mkdir((string)getenv('CACHE_DIR'), 0700, true);
@mkdir(dirname((string)getenv('TMUX_SOCKET')), 0700, true);

require_once dirname(__DIR__) . '/host-agent/lib/Sessions.php';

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
    exec('rm -rf ' . escapeshellarg($root));
});

const CLIENT = 'abcd1234';
const OTHER_CLIENT = 'wxyz9876';

/** @param array<string, mixed> $args @return array<string, mixed> */
function run_tool(string $tool, array $args, string $client = CLIENT): array
{
    global $made;
    try {
        $reply = dispatch_action(['action' => 'mcp_write', 'tool' => $tool, 'args' => $args, 'client' => $client]);
    } catch (\Throwable $e) {
        assert_true(false, "mcp_write {$tool} did not throw (" . $e::class . ': ' . $e->getMessage() . ')');

        return ['ok' => null];
    }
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
function ledger_of(string $conv): array
{
    $pair = static function () use ($conv): array {
        $row = LaunchLedgerStore::read('claude', $conv);

        return $row === null ? ['<no row>', '<no row>'] : [$row['launcher'], $row['launcher_id']];
    };
    wait_until(static fn (): bool => $pair()[0] !== null && $pair()[0] !== '<no row>', 4.0);

    return $pair();
}

function canned_transcript(string $conv, string $workdir): void
{
    global $root;
    $dir = $root . '/home/.claude/projects/' . preg_replace('/[^A-Za-z0-9]/', '-', $workdir);
    @mkdir($dir, 0700, true);
    file_put_contents("{$dir}/{$conv}.jsonl", json_encode(['type' => 'user', 'cwd' => $workdir, 'message' => ['role' => 'user', 'content' => 'x']]) . "\n");
}

$m = start_manager($root, 'mgr', ['CLAUDE_HEADLESS_MAX_CHILDREN' => '20']);
$workdir = $root . '/work/project';

echo "launch_session\n";
$launched = run_tool('launch_session', ['agent' => 'claude', 'workdir' => $workdir, 'prompt' => 'mcp first']);
assert_equal(true, $launched['ok'] ?? null, 'launch_session succeeds' . (($launched['ok'] ?? false) === true ? '' : ' - got ' . json_encode($launched)));
$name = (string)($launched['name'] ?? '');
assert_equal(['mcp', CLIENT], stamp_of($name), 'the session is stamped mcp with the client id');
$conv = conv_of($name);
assert_equal(['mcp', CLIENT], ledger_of($conv), 'and so is its ledger row');
$other = run_tool('launch_session', ['agent' => 'claude', 'workdir' => $workdir, 'prompt' => 'mcp other'], OTHER_CLIENT);
assert_equal(['mcp', OTHER_CLIENT], stamp_of((string)($other['name'] ?? '')), 'another client\'s session carries that client\'s id');
$longClient = 'abcdef0123456789abcdef0123456789';
$longReply = run_tool('launch_session', ['agent' => 'claude', 'workdir' => $workdir, 'prompt' => 'mcp long id'], $longClient);
if (($longReply['ok'] ?? false) === true) {
    [$kind, $id] = stamp_of((string)($longReply['name'] ?? ''));
    assert_equal('mcp', $kind, 'a long client id is still an mcp launch');
    assert_true(is_string($id) && $id !== '' && str_starts_with($longClient, $id) && preg_match('/^[A-Za-z0-9._:-]{1,128}$/', $id) === 1, 'its launcher_id is a non-empty prefix of the client id matching the pattern - got ' . json_encode($id));
} else {
    assert_true(false, 'a long client id launches' . ' - got ' . json_encode($longReply));
}

echo "launch_session refusals stamp nothing\n";
$rows = count(LaunchLedgerStore::list([], 1000));
$sidecars = count(SidecarStore::all_names());
$outside = run_tool('launch_session', ['agent' => 'claude', 'workdir' => $root . '/outside', 'prompt' => 'nope']);
assert_equal(false, $outside['ok'] ?? null, 'a workdir outside the launch roots is refused');
$noPrompt = run_tool('launch_session', ['agent' => 'claude', 'workdir' => $workdir]);
assert_equal(false, $noPrompt['ok'] ?? null, 'a missing prompt is refused');
putenv('MCP_WRITE_ENABLED=0');
$gated = run_tool('launch_session', ['agent' => 'claude', 'workdir' => $workdir, 'prompt' => 'gated']);
putenv('MCP_WRITE_ENABLED=1');
assert_equal(false, $gated['ok'] ?? null, 'a disabled write gate refuses the launch');
assert_equal($sidecars, count(SidecarStore::all_names()), 'no session was created by the refusals');
assert_equal($rows, count(LaunchLedgerStore::list([], 1000)), 'and no ledger row');

echo "resume_session\n";
$archived = '55555555-5555-4555-8555-555555555555';
canned_transcript($archived, $workdir);
assert_equal(null, LaunchLedgerStore::read('claude', $archived), 'precondition: the ledger has not seen the conversation');
$resumed = run_tool('resume_session', ['agent' => 'claude', 'conversation_id' => $archived, 'workdir' => $workdir, 'prompt' => 'mcp resume']);
assert_equal(true, $resumed['ok'] ?? null, 'resume_session succeeds' . (($resumed['ok'] ?? false) === true ? '' : ' - got ' . json_encode($resumed)));
assert_equal('resumed', $resumed['action'] ?? null, 'as a resume');
$resumedName = (string)($resumed['name'] ?? '');
assert_equal(['mcp', CLIENT], stamp_of($resumedName), 'the resumed session is stamped mcp with the client id');
assert_equal(['mcp', CLIENT], ledger_of($archived), 'and so is the conversation\'s ledger row');

echo "resume_session on a live session stamps nothing\n";
assert_true((bool)wait_until(static fn (): bool => status_of($resumedName) === 'idle'), 'the resumed session is idle');
$pdo = new PDO('sqlite:' . \HostAgent\Services\Config::sessions_sqlite_path());
$pdo->exec('PRAGMA busy_timeout = 5000');
$pdo->prepare('UPDATE sidecars SET launcher = NULL, launcher_id = NULL WHERE session_name = ?')->execute([$resumedName]);
assert_equal([null, null], stamp_of($resumedName), 'precondition: the live session has no launcher recorded');
$reused = run_tool('resume_session', ['agent' => 'claude', 'conversation_id' => $archived, 'prompt' => 'mcp again'], OTHER_CLIENT);
assert_equal('reused', $reused['action'] ?? null, 'the live session is reused' . (($reused['ok'] ?? false) === true ? '' : ' - got ' . json_encode($reused)));
assert_equal([null, null], stamp_of($resumedName), 'and stamps nothing');
assert_equal(['mcp', CLIENT], ledger_of($archived), 'the ledger row is unchanged');

echo "resume_session on a conversation another launcher started\n";
$cli = dispatch_action(['action' => 'launch', 'prompt' => 'cli words', 'workdir' => $workdir]);
$cliName = (string)($cli['name'] ?? '');
$made[] = $cliName;
$cliConv = conv_of($cliName);
canned_transcript($cliConv, $workdir);
assert_true((bool)wait_until(static fn (): bool => status_of($cliName) === 'idle'), 'the CLI session settles');
archive_guard_mark_finished($cliName);
dispatch_action(['action' => 'launch_kill', 'target' => $cliName]);
$again = run_tool('resume_session', ['agent' => 'claude', 'conversation_id' => $cliConv, 'workdir' => $workdir, 'prompt' => 'mcp takes over?'], OTHER_CLIENT);
assert_equal('resumed', $again['action'] ?? null, 'the MCP client resumes it' . (($again['ok'] ?? false) === true ? '' : ' - got ' . json_encode($again)));
assert_equal(['mcp', OTHER_CLIENT], stamp_of((string)($again['name'] ?? '')), 'the new session is stamped with the client');
assert_equal(['cli', null], ledger_of($cliConv), 'but the ledger row keeps cli, its first launcher');

echo "resume_session refusals stamp nothing\n";
$rows = count(LaunchLedgerStore::list([], 1000));
$sidecars = count(SidecarStore::all_names());
$unknown = run_tool('resume_session', ['agent' => 'claude', 'conversation_id' => '66666666-6666-4666-8666-666666666666', 'workdir' => $workdir, 'prompt' => 'x']);
assert_equal(false, $unknown['ok'] ?? null, 'a conversation with no transcript is refused');
$elsewhere = run_tool('resume_session', ['agent' => 'claude', 'conversation_id' => '77777777-7777-4777-8777-777777777777', 'workdir' => $root . '/outside', 'prompt' => 'x']);
assert_equal(false, $elsewhere['ok'] ?? null, 'a workdir outside the launch roots is refused');
assert_equal($sidecars, count(SidecarStore::all_names()), 'no session was created');
assert_equal($rows, count(LaunchLedgerStore::list([], 1000)), 'and no ledger row');

echo "The host launch action cannot claim mcp\n";
$spoof = dispatch_action(['action' => 'launch', 'prompt' => 'spoof', 'workdir' => $workdir, 'launcher' => 'mcp', 'launcher_id' => 'abcd1234']);
$made[] = (string)($spoof['name'] ?? '');
assert_equal(true, $spoof['ok'] ?? null, 'the launch itself succeeds' . (($spoof['ok'] ?? false) === true ? '' : ' - got ' . json_encode($spoof)));
assert_equal('cli', stamp_of((string)($spoof['name'] ?? ''))[0], 'but the session is stamped cli, not mcp');

echo "The host launch and create actions cannot claim quick prompt\n";
// The quick prompt launcher exempts a session from the archive guard, so a socket client must not be able to set it.
$qpLaunch = dispatch_action(['action' => 'launch', 'prompt' => 'spoof', 'workdir' => $workdir, 'launcher' => 'quick prompt', 'launcher_id' => 'qp-spoof']);
$made[] = (string)($qpLaunch['name'] ?? '');
assert_equal(true, $qpLaunch['ok'] ?? null, 'quick prompt via launch: the launch itself succeeds' . (($qpLaunch['ok'] ?? false) === true ? '' : ' - got ' . json_encode($qpLaunch)));
assert_equal(['cli', null], stamp_of((string)($qpLaunch['name'] ?? '')), 'quick prompt via launch: the session is stamped cli with no launcher id');
$qpCreate = dispatch_action(['action' => 'create', 'agent' => 'claude', 'runtime' => 'headless', 'workdir' => $workdir, 'launcher' => 'quick prompt', 'launcher_id' => 'qp-spoof']);
$made[] = (string)($qpCreate['name'] ?? '');
assert_equal(true, $qpCreate['ok'] ?? null, 'quick prompt via create: the create itself succeeds' . (($qpCreate['ok'] ?? false) === true ? '' : ' - got ' . json_encode($qpCreate)));
assert_equal(['dashboard', null], stamp_of((string)($qpCreate['name'] ?? '')), 'quick prompt via create: the session is stamped dashboard with no launcher id');

test_exit();
