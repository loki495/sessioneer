<?php

declare(strict_types=1);

/**
 * Launcher provenance through the host `launch` action (ledger step 3):
 * LaunchService::launch() stamps who launched a session on its sidecar and,
 * through the mirror, on its conversation's ledger row.
 *
 * Intent per group:
 *  - CLI launch: no launcher key and no caller means kind 'cli', id null.
 *  - From a session: a `from` that resolves to a tracked session with a
 *    conversation id gives kind 'session' with that conversation id as the
 *    launcher_id (the parent link is still recorded); an unknown `from`, or one
 *    with no conversation id, stays 'cli'.
 *  - Explicit launcher: each whitelisted kind in `launcher` wins over the
 *    caller, and an explicit valid `launcher_id` wins over the caller's
 *    conversation id.
 *  - Fallbacks: a kind outside the whitelist (wrong case, non-string, blank) is
 *    ignored; a launcher_id outside /^[A-Za-z0-9._:-]{1,128}$/ is ignored and
 *    falls back to the caller's conversation id or null; 128 characters is the
 *    longest accepted id.
 *  - The host action discards launcher 'mcp': it is only honoured from
 *    McpRunService (test_launch_ledger_provenance_mcp.php).
 *  - Resume keeps the original: a resumed session's own sidecar takes the
 *    resuming launcher, but the ledger row's launcher stays the first one.
 *  - Reuse is not a launch: a 'reused' reply stamps nothing.
 *  - Refusals stamp nothing, and an unusable ledger never fails a launch.
 *
 * Served by a REAL ClaudeHeadlessManager driving the scripted
 * tests/fixtures/fake_claude_stream; never spawns the real `claude`, never
 * billable, no network. Every database lives under the temp root.
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/lib/assert.php';
require_once __DIR__ . '/lib/archive_guard.php';
require_once __DIR__ . '/lib/claude_headless.php';

$root = sys_get_temp_dir() . '/sessioneer-test-launch-provenance-' . getmypid();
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
    'SOCKET_CLIENT_FAIL_FAST_IF_ABSENT' => '1',
    'HOME_ROOT' => $root . '/home',
    'CLAUDE_HEADLESS_SOCKET' => $root . '/mgr.sock',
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

/** @param array<string, mixed> $request @return array<string, mixed> */
function launch(array $request): array
{
    global $made;
    $reply = dispatch_action(['action' => 'launch'] + $request);
    if (is_string($reply['name'] ?? null)) {
        $made[] = $reply['name'];
    }

    return $reply;
}

function status_of(string $name): string
{
    return (string)(dispatch_action(['action' => 'session_detail', 'session' => $name])['status'] ?? '?');
}

/** The conversation id of a launched session, once the manager has bound it. */
function conv_of(string $name): string
{
    return (string)wait_until(static fn (): string => (string)(SidecarStore::read_sidecar($name)['agent_session_id'] ?? ''));
}

/** @return array{0: mixed, 1: mixed} the sidecar's launcher and launcher_id */
function stamp_of(string $name): array
{
    $row = SidecarStore::read_sidecar($name) ?? [];

    return [array_key_exists('launcher', $row) ? $row['launcher'] : '<missing>', array_key_exists('launcher_id', $row) ? $row['launcher_id'] : '<missing>'];
}

/** @return array{0: mixed, 1: mixed} the ledger row's launcher and launcher_id once its launcher is set, else the last seen */
function ledger_of(string $conv): array
{
    $pair = static function () use ($conv): array {
        $row = LaunchLedgerStore::read('claude', $conv);

        return $row === null ? ['<no row>', '<no row>'] : [$row['launcher'], $row['launcher_id']];
    };
    wait_until(static fn (): bool => $pair()[0] !== null && $pair()[0] !== '<no row>', 4.0);

    return $pair();
}

/** Launches a new session with a fresh prompt and returns its name. @param array<string, mixed> $extra */
function fresh(array $extra = []): string
{
    global $workdir;
    static $n = 0;
    $reply = launch(['prompt' => 'provenance ' . ++$n, 'workdir' => $workdir] + $extra);
    assert_true(($reply['ok'] ?? false) === true && ($reply['action'] ?? null) === 'created', 'a launch ' . json_encode($extra) . ' creates a session' . (($reply['ok'] ?? false) === true ? '' : ' - got ' . json_encode($reply)));

    return (string)($reply['name'] ?? '');
}

$m = start_manager($root, 'mgr', ['CLAUDE_HEADLESS_MAX_CHILDREN' => '60']);
$workdir = $root . '/work/project';
@mkdir($workdir, 0700, true);

echo "A CLI launch\n";
$cli = fresh();
assert_equal(['cli', null], stamp_of($cli), 'with no launcher and no caller the sidecar says cli with a null id');
$cliConv = conv_of($cli);
assert_true($cliConv !== '', 'the session is bound to a conversation id');
assert_equal(['cli', null], ledger_of($cliConv), 'and so does the ledger row of its conversation');
assert_true((bool)wait_until(static fn (): bool => status_of($cli) === 'idle' && has_result($m, 'echo: provenance 1')), 'the session settles');

echo "Launched from a session\n";
$child = fresh(['from' => $cli]);
assert_equal(['session', $cliConv], stamp_of($child), 'a from that names a tracked session gives kind session and its conversation id as the id');
assert_equal($cli, dispatch_action(['action' => 'session_detail', 'session' => $child])['spawned_by']['name'] ?? null, 'and the parent link is still recorded');
assert_equal(['session', $cliConv], ledger_of(conv_of($child)), 'the ledger row carries the same pair');
$byConv = fresh(['from' => $cliConv]);
assert_equal(['session', $cliConv], stamp_of($byConv), 'a from given as the caller\'s conversation id resolves the same way');
$unknown = fresh(['from' => 'claude-headless-no-such-session']);
assert_equal(['cli', null], stamp_of($unknown), 'a from that resolves to no tracked session stays cli');
$noConv = 'claude-headless-no-conversation';
$made[] = $noConv;
SidecarStore::write_sidecar($noConv, ['workdir' => $workdir, 'spawned_at' => time(), 'agent_session_id' => null, 'spawned_by_app' => true, 'agent' => 'claude', 'runtime' => 'headless']);
$fromNoConv = fresh(['from' => $noConv]);
assert_equal(['cli', null], stamp_of($fromNoConv), 'a from whose session has no conversation id yet stays cli');

echo "An explicit launcher\n";
foreach ([
    'adopt' => 'plan-800',
    'dashboard' => null,
    'resume packet' => '2886',
    'rotation' => null,
    'cli' => null,
    'session' => null,
] as $kind => $id) {
    $name = fresh(['launcher' => $kind] + ($id === null ? [] : ['launcher_id' => $id]));
    assert_equal([$kind, $id], stamp_of($name), "launcher '{$kind}' with " . ($id === null ? 'no id' : "id {$id}") . ' is stamped as given');
}
// A quick prompt launcher exempts a session from the archive guard, so the socket launch action strips it.
$quick = fresh(['launcher' => 'quick prompt', 'launcher_id' => 'a1b2c3d4']);
assert_equal(['cli', null], stamp_of($quick), "launcher 'quick prompt' with id a1b2c3d4 is stripped from a socket launch: stamped cli with no id");
$adopted = fresh(['launcher' => 'adopt', 'launcher_id' => 'plan-801']);
$adoptConv = conv_of($adopted);
assert_equal(['adopt', 'plan-801'], ledger_of($adoptConv), 'the ledger row has the explicit pair');
$adoptedFrom = fresh(['launcher' => 'adopt', 'launcher_id' => 'plan-802', 'from' => $cli]);
assert_equal(['adopt', 'plan-802'], stamp_of($adoptedFrom), 'an explicit kind and id win over the calling session');
$kindOnlyFrom = fresh(['launcher' => 'adopt', 'from' => $cli]);
assert_equal(['adopt', $cliConv], stamp_of($kindOnlyFrom), 'an explicit kind with no id takes the calling session\'s conversation id');

echo "A launcher kind outside the whitelist is ignored\n";
foreach (['bogus' => 'bogus', 'wrong case' => 'ADOPT', 'padded' => ' adopt', 'blank' => '', 'an array' => ['adopt'], 'a number' => 7] as $label => $kind) {
    $name = fresh(['launcher' => $kind]);
    assert_equal(['cli', null], stamp_of($name), "launcher ({$label}) falls back to cli");
}
$bogusFrom = fresh(['launcher' => 'bogus', 'from' => $cli]);
assert_equal(['session', $cliConv], stamp_of($bogusFrom), 'a bad kind with a calling session falls back to session');

echo "A launcher_id outside the pattern is ignored\n";
foreach (['a space' => 'has space', 'a semicolon' => 'semi;colon', 'a slash' => 'a/b', '129 characters' => str_repeat('a', 129), 'empty' => '', 'a number' => 123, 'an array' => ['x'], 'a newline' => "a\nb"] as $label => $id) {
    $name = fresh(['launcher' => 'adopt', 'launcher_id' => $id]);
    assert_equal(['adopt', null], stamp_of($name), "launcher_id ({$label}) falls back to null, the kind is kept");
}
$badIdFrom = fresh(['launcher' => 'adopt', 'launcher_id' => 'has space', 'from' => $cli]);
assert_equal(['adopt', $cliConv], stamp_of($badIdFrom), 'a bad id with a calling session falls back to that session\'s conversation id');
$long = str_repeat('a', 128);
assert_equal(['adopt', $long], stamp_of(fresh(['launcher' => 'adopt', 'launcher_id' => $long])), '128 characters is accepted');
assert_equal(['adopt', 'A.b_c:d-9'], stamp_of(fresh(['launcher' => 'adopt', 'launcher_id' => 'A.b_c:d-9'])), 'letters, digits and . _ : - are accepted');
assert_equal(['adopt', '0'], stamp_of(fresh(['launcher' => 'adopt', 'launcher_id' => '0'])), 'a one-character id is accepted');

echo "The host launch action discards launcher mcp\n";
$mcp = fresh(['launcher' => 'mcp', 'launcher_id' => 'abcd1234']);
assert_equal('cli', stamp_of($mcp)[0], 'a client that sends launcher mcp over the socket is stamped cli');
$mcpFrom = fresh(['launcher' => 'mcp', 'launcher_id' => 'abcd1234', 'from' => $cli]);
assert_equal('session', stamp_of($mcpFrom)[0], 'or session when it names a calling session');
assert_true(!in_array('mcp', array_column(LaunchLedgerStore::list(['agent' => 'claude'], 1000), 'launcher'), true), 'no ledger row says mcp');

echo "A resume keeps the original launcher\n";
// The scripted process writes no transcript; resume finds the workdir from this canned one.
$transcriptDir = $root . '/home/.claude/projects/' . preg_replace('/[^A-Za-z0-9]/', '-', $workdir);
@mkdir($transcriptDir, 0700, true);
file_put_contents("{$transcriptDir}/{$cliConv}.jsonl", json_encode(['type' => 'user', 'cwd' => $workdir, 'message' => ['role' => 'user', 'content' => 'x']]) . "\n");
assert_true((bool)wait_until(static fn (): bool => status_of($cli) === 'idle'), 'the first session is idle before it is stopped');
archive_guard_mark_finished($cli);
$killed = dispatch_action(['action' => 'launch_kill', 'target' => $cli]);
assert_equal(true, $killed['ok'] ?? null, 'the first session is stopped' . (($killed['ok'] ?? false) === true ? '' : ' - got ' . json_encode($killed)));
assert_equal(null, SidecarStore::read_sidecar($cli), 'its sidecar is gone');
$resumed = launch(['agent_session_id' => $cliConv, 'prompt' => 'resume words', 'launcher' => 'adopt', 'launcher_id' => 'plan-9']);
assert_equal('resumed', $resumed['action'] ?? null, 'the conversation is resumed in a new session' . (($resumed['ok'] ?? false) === true ? '' : ' - got ' . json_encode($resumed)));
$resumedName = (string)($resumed['name'] ?? '');
assert_equal(['adopt', 'plan-9'], stamp_of($resumedName), 'the resumed session\'s own sidecar takes the resuming launcher');
assert_equal(['cli', null], ledger_of($cliConv), 'but the ledger row of the conversation keeps its first launcher');
assert_true((bool)wait_until(static fn (): bool => status_of($resumedName) === 'idle' && has_result($m, 'echo: resume words')), 'the resumed session settles');
archive_guard_mark_finished($resumedName);
dispatch_action(['action' => 'launch_kill', 'target' => $resumedName]);
$plain = launch(['agent_session_id' => $cliConv, 'prompt' => 'plain resume']);
assert_equal('resumed', $plain['action'] ?? null, 'a plain resume works too');
assert_equal(['cli', null], stamp_of((string)($plain['name'] ?? '')), 'and is stamped cli on its own sidecar');
assert_equal(['cli', null], ledger_of($cliConv), 'with the ledger row unchanged');
assert_equal(1, count(LaunchLedgerStore::find($cliConv)), 'one row per conversation');

echo "A reused session is not stamped\n";
$reusedName = (string)($plain['name'] ?? '');
$pdo = new PDO('sqlite:' . \HostAgent\Services\Config::sessions_sqlite_path());
$pdo->exec('PRAGMA busy_timeout = 5000');
$pdo->prepare('UPDATE sidecars SET launcher = NULL, launcher_id = NULL WHERE session_name = ?')->execute([$reusedName]);
assert_equal([null, null], stamp_of($reusedName), 'precondition: a live session with no launcher recorded');
assert_true((bool)wait_until(static fn (): bool => status_of($reusedName) === 'idle'), 'the session is idle');
$reused = launch(['agent_session_id' => $cliConv, 'prompt' => 'reuse words', 'launcher' => 'dashboard']);
assert_equal('reused', $reused['action'] ?? null, 'a launch on a conversation Sessioneer tracks is reused' . (($reused['ok'] ?? false) === true ? '' : ' - got ' . json_encode($reused)));
assert_equal($reusedName, $reused['name'] ?? null, 'on the same session');
assert_equal([null, null], stamp_of($reusedName), 'and stamps nothing');
assert_equal(['cli', null], ledger_of($cliConv), 'the ledger row is unchanged');

echo "A refused launch stamps nothing\n";
$rows = count(LaunchLedgerStore::list([], 1000));
$sidecars = count(SidecarStore::list_runtime_sidecars('headless'));
foreach ([
    'a relative workdir' => ['prompt' => 'x', 'workdir' => 'relative'],
    'no prompt' => ['workdir' => $workdir],
    'an unsupported agent' => ['agent' => 'antigravity', 'prompt' => 'x', 'workdir' => $workdir],
] as $label => $request) {
    $reply = launch(['launcher' => 'adopt', 'launcher_id' => 'plan-1'] + $request);
    assert_equal(false, $reply['ok'] ?? null, "{$label}: refused");
}
assert_equal($sidecars, count(SidecarStore::list_runtime_sidecars('headless')), 'no session was left behind');
assert_equal($rows, count(LaunchLedgerStore::list([], 1000)), 'and no ledger row was written');

echo "An unusable ledger never fails a launch\n";
$goodLedger = (string)getenv('LEDGER_SQLITE_FILE');
file_put_contents($root . '/not-a-dir', 'x');
putenv('LEDGER_SQLITE_FILE=' . $root . '/not-a-dir/ledger.sqlite');
$survivor = launch(['prompt' => 'ledger down', 'workdir' => $workdir, 'launcher' => 'adopt', 'launcher_id' => 'plan-77']);
assert_equal(true, $survivor['ok'] ?? null, 'the launch succeeds' . (($survivor['ok'] ?? false) === true ? '' : ' - got ' . json_encode($survivor)));
assert_equal('created', $survivor['action'] ?? null, 'as a new session');
$survivorName = (string)($survivor['name'] ?? '');
assert_equal(['adopt', 'plan-77'], stamp_of($survivorName), 'and the sidecar still carries the launcher');
assert_true((bool)wait_until(static fn (): bool => status_of($survivorName) === 'idle' && has_result($m, 'echo: ledger down')), 'the session works');
putenv('LEDGER_SQLITE_FILE=' . $goodLedger);

test_exit();
