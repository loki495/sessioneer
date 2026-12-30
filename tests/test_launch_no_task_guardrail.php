<?php

declare(strict_types=1);

/**
 * Step 17, host side: a launch with no task or plan warns. Written from the Contract only.
 *
 * Intent per group:
 *  - Validation: LaunchService::no_task_reason_error() accepts an absent or null reason and a string whose TRIMMED
 *    length is 1-200 characters (multibyte counted as characters) without control characters; everything else, and any
 *    reason given with a task_id, is a non-null message ("--task and --no-task cannot be combined" exactly for the
 *    combination).
 *  - Warning rule: LaunchService::task_warning() returns the NO_TASK_WARNING constant only for agent claude with
 *    neither task_id nor reason (null counts as absent); every other agent and any task or reason gives null.
 *  - Stores: SidecarStore::set_no_task_reason() round-trips through read_sidecar() and mirrors into the ledger row; a
 *    null never clears a ledger value; the `ledger_list`/`ledger_show` rows carry no_task_reason.
 *  - Claude launch through LaunchService::launch(): a new session with neither task nor reason carries `warning`; a
 *    task_id or a reason silences it; the trimmed reason is on the sidecar and the ledger row; an invalid reason or a
 *    reason with a task_id is refused before anything launches; resume and reuse never warn, a resume still records a
 *    reason, and a reuse leaves the stored reason alone.
 *  - Other agents: an Ollama new session never warns and records a given reason.
 *  - Dashboard create (host `create`, Claude headless): same warning rule; task_id binds the session; invalid task or
 *    reason is refused and creates nothing; the reason is stored.
 * Served by a REAL ClaudeHeadlessManager driving the scripted tests/fixtures/fake_claude_stream and the Ollama stub
 * server; never the real `claude`, no network beyond 127.0.0.1, every database under the temp root.
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/lib/assert.php';
require_once __DIR__ . '/lib/archive_guard.php';
require_once __DIR__ . '/lib/claude_headless.php';
require_once __DIR__ . '/lib/free_port.php';

$root = sys_get_temp_dir() . '/sessioneer-test-launch-no-task-' . getmypid();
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

if (!str_starts_with(\HostAgent\Services\Config::sidecar_dir(), $root . '/') || !str_starts_with(\HostAgent\Services\Config::sessions_sqlite_path(), $root . '/')) {
    fwrite(STDERR, "REFUSING TO RUN: configuration resolves to the real host.\n");
    exit(1);
}

@mkdir((string)getenv('SIDECAR_DIR'), 0700, true);
@mkdir((string)getenv('CACHE_DIR'), 0700, true);
@mkdir(dirname((string)getenv('TMUX_SOCKET')), 0700, true);

require_once dirname(__DIR__) . '/host-agent/lib/Sessions.php';

use HostAgent\Launch\LaunchService;
use HostAgent\Launch\LedgerService;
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

const WARNING = 'No Dibs task or plan is bound to this session: give a task id (--task) or a reason for having none (--no-task).';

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

/** @param array<string, mixed> $request @return array<string, mixed> */
function create(array $request): array
{
    global $made;
    $reply = dispatch_action(['action' => 'create', 'agent' => 'claude', 'runtime' => 'headless'] + $request);
    if (is_string($reply['name'] ?? null)) {
        $made[] = $reply['name'];
    }

    return $reply;
}

function reason_of(string $name): mixed
{
    $row = SidecarStore::read_sidecar($name);

    return $row !== null && array_key_exists('no_task_reason', $row) ? $row['no_task_reason'] : '<missing>';
}

function conv_of(string $name): string
{
    return (string)wait_until(static fn (): string => (string)(SidecarStore::read_sidecar($name)['agent_session_id'] ?? ''));
}

function ledger_reason(string $agent, string $conv): mixed
{
    $row = LaunchLedgerStore::read($agent, $conv);

    return $row === null ? '<no row>' : (array_key_exists('no_task_reason', $row) ? $row['no_task_reason'] : '<missing>');
}

function status_of(string $name): string
{
    return (string)(dispatch_action(['action' => 'session_detail', 'session' => $name])['status'] ?? '?');
}

function has_warning(array $reply): bool
{
    return array_key_exists('warning', $reply) && $reply['warning'] !== null;
}

function seed(string $name, ?string $conv, string $agent = 'claude'): void
{
    SidecarStore::write_sidecar($name, ['workdir' => '/w/' . $name, 'spawned_at' => time(), 'agent_session_id' => $conv, 'spawned_by_app' => true, 'agent' => $agent, 'runtime' => 'headless']);
}

echo "no_task_reason_error: accepted\n";
$t200 = str_repeat('t', 200);
foreach ([
    'absent' => [],
    'null' => ['no_task_reason' => null],
    'one character' => ['no_task_reason' => 'x'],
    'a sentence' => ['no_task_reason' => 'quick experiment, throwaway'],
    '200 characters' => ['no_task_reason' => $t200],
    '200 multibyte characters' => ['no_task_reason' => str_repeat('é', 200)],
    'padded to 200 after trimming' => ['no_task_reason' => '  ' . $t200 . "\t "],
    'a null task_id beside a reason' => ['no_task_reason' => 'r', 'task_id' => null],
    'a task_id and no reason' => ['task_id' => 12],
] as $label => $request) {
    assert_equal(null, LaunchService::no_task_reason_error($request), "accepted: {$label}");
}

echo "no_task_reason_error: refused\n";
foreach ([
    'empty' => ['no_task_reason' => ''],
    'spaces only' => ['no_task_reason' => '    '],
    'tab and newline only' => ['no_task_reason' => "\t\n"],
    '201 characters' => ['no_task_reason' => $t200 . 'x'],
    '201 multibyte characters' => ['no_task_reason' => str_repeat('é', 201)],
    'an embedded newline' => ['no_task_reason' => "a\nb"],
    'an embedded tab' => ['no_task_reason' => "a\tb"],
    'a right-to-left override (Cf)' => ['no_task_reason' => "a\u{202E}b"],
    'a bidi isolate (Cf)' => ['no_task_reason' => "a\u{2066}b"],
    'a zero-width space (Cf)' => ['no_task_reason' => "a\u{200B}b"],
    'a line separator (Zl)' => ['no_task_reason' => "a\u{2028}b"],
    'a paragraph separator (Zp)' => ['no_task_reason' => "a\u{2029}b"],
    'invalid UTF-8' => ['no_task_reason' => "a\xffb"],
    'ESC' => ['no_task_reason' => "a\x1b[31m"],
    'NUL' => ['no_task_reason' => "a\x00b"],
    'DEL' => ['no_task_reason' => "a\x7fb"],
    'a C1 control' => ['no_task_reason' => "a\u{009b}b"],
    'an integer' => ['no_task_reason' => 5],
    'a boolean' => ['no_task_reason' => false],
    'an array' => ['no_task_reason' => ['x']],
] as $label => $request) {
    $error = LaunchService::no_task_reason_error($request);
    assert_true(is_string($error) && $error !== '', "refused with a message: {$label}");
}
$formatMessage = '--no-task reason must be valid UTF-8 with no control or format characters';
foreach (["a\x1bb", "a\nb", "a\u{202E}b", "a\u{2066}b", "a\u{200B}b", "a\u{2028}b", "a\u{2029}b", "a\xffb"] as $bad) {
    assert_equal($formatMessage, LaunchService::no_task_reason_error(['no_task_reason' => $bad]), 'the control, format and encoding message for ' . bin2hex($bad));
}
foreach (['é', '漢字', 'naïve résumé ✓'] as $good) {
    assert_equal(null, LaunchService::no_task_reason_error(['no_task_reason' => $good]), "multibyte letters stay accepted: {$good}");
}
assert_equal('--task and --no-task cannot be combined', LaunchService::no_task_reason_error(['no_task_reason' => 'r', 'task_id' => 12]), 'a reason with an int task_id: the exact combination message');
assert_equal('--task and --no-task cannot be combined', LaunchService::no_task_reason_error(['no_task_reason' => 'r', 'task_id' => '12']), 'a reason with a string task_id: the exact combination message');

echo "task_warning\n";
assert_equal(WARNING, LaunchService::NO_TASK_WARNING, 'the warning constant has the contract text');
assert_equal(WARNING, LaunchService::task_warning('claude', []), 'claude, nothing given: the warning');
assert_equal(WARNING, LaunchService::task_warning('claude', ['task_id' => null, 'no_task_reason' => null]), 'claude, nulls: the warning');
assert_equal(WARNING, LaunchService::task_warning('claude', ['prompt' => 'x', 'workdir' => '/tmp']), 'claude, unrelated keys: the warning');
assert_equal(null, LaunchService::task_warning('claude', ['task_id' => 12]), 'claude with a task: none');
assert_equal(null, LaunchService::task_warning('claude', ['task_id' => '12']), 'claude with a string task: none');
assert_equal(null, LaunchService::task_warning('claude', ['no_task_reason' => 'r']), 'claude with a reason: none');
foreach (['codex', 'opencode', 'ollama', 'antigravity', ''] as $agent) {
    assert_equal(null, LaunchService::task_warning($agent, []), "agent '{$agent}', nothing given: never warns");
}

echo "SidecarStore and ledger\n";
seed('s-nt', 'conv-nt');
assert_equal(null, reason_of('s-nt'), 'a fresh sidecar reports no_task_reason as null');
SidecarStore::set_no_task_reason('s-nt', 'spike');
assert_equal('spike', reason_of('s-nt'), 'set_no_task_reason round-trips through read_sidecar');
assert_equal('spike', ledger_reason('claude', 'conv-nt'), 'and is mirrored into the conversation\'s ledger row');
SidecarStore::set_no_task_reason('s-nt', null);
assert_equal(null, reason_of('s-nt'), 'a null clears the sidecar value');
assert_equal('spike', ledger_reason('claude', 'conv-nt'), 'but never the ledger row\'s');
seed('s-nt', 'conv-nt');
assert_equal(null, reason_of('s-nt'), 'a rewrite with write_sidecar keeps the cleared value');
SidecarStore::set_no_task_reason('s-nt', 'again');
SidecarStore::write_sidecar('s-nt', ['workdir' => '/w/bare', 'spawned_at' => time()]);
assert_equal('again', reason_of('s-nt'), 'a minimal write_sidecar does not clear the reason');
$threw = false;
try {
    SidecarStore::set_no_task_reason('no-such-session', 'x');
} catch (\Throwable) {
    $threw = true;
}
assert_equal(false, $threw, 'an unknown session is a silent no-op');
assert_equal(null, SidecarStore::read_sidecar('no-such-session'), 'and creates no sidecar');

LaunchLedgerStore::upsert('claude', 'conv-up', ['no_task_reason' => 'first', 'workdir' => '/w/a']);
assert_equal('first', ledger_reason('claude', 'conv-up'), 'upsert accepts no_task_reason');
LaunchLedgerStore::upsert('claude', 'conv-up', ['no_task_reason' => null]);
assert_equal('first', ledger_reason('claude', 'conv-up'), 'a null never clears the stored reason');
LaunchLedgerStore::upsert('claude', 'conv-up', ['workdir' => '/w/b']);
assert_equal('first', ledger_reason('claude', 'conv-up'), 'an upsert that omits it keeps it');
LaunchLedgerStore::upsert('claude', 'conv-up', ['no_task_reason' => 'second']);
assert_equal('second', ledger_reason('claude', 'conv-up'), 'a new text replaces it, like the other text fields');
LaunchLedgerStore::upsert('claude', 'conv-none', ['workdir' => '/w/n']);
assert_equal(null, ledger_reason('claude', 'conv-none'), 'a row with no reason reads null');

$list = LedgerService::list([])['rows'] ?? [];
$byConv = array_column($list, null, 'conversation_id');
assert_equal('second', $byConv['conv-up']['no_task_reason'] ?? '<missing>', 'ledger_list rows carry no_task_reason');
assert_equal(null, array_key_exists('no_task_reason', $byConv['conv-none'] ?? []) ? $byConv['conv-none']['no_task_reason'] : '<missing>', 'a ledger_list row without a reason has the key, null');
assert_equal('second', LedgerService::show(['target' => 'conv-up'])['row']['no_task_reason'] ?? '<missing>', 'ledger_show carries no_task_reason');

echo "Claude launches through LaunchService\n";
$m = start_manager($root, 'mgr', ['CLAUDE_HEADLESS_MAX_CHILDREN' => '60']);
$workdir = $root . '/work/project';
@mkdir($workdir, 0700, true);
$n = 0;
/** @param array<string, mixed> $extra */
$fresh = static function (array $extra = []) use (&$n, $workdir): array {
    return launch(['prompt' => 'no-task ' . ++$n, 'workdir' => $workdir] + $extra);
};

$plain = $fresh();
assert_true(($plain['ok'] ?? false) === true && ($plain['action'] ?? null) === 'created', 'a plain launch creates a session' . (($plain['ok'] ?? false) === true ? '' : ' - got ' . json_encode($plain)));
assert_equal(WARNING, $plain['warning'] ?? null, 'a new Claude session with no task and no reason carries the warning');
assert_equal(null, reason_of((string)$plain['name']), 'and has no reason stored');
$plainConv = conv_of((string)$plain['name']);

$withNulls = $fresh(['task_id' => null, 'no_task_reason' => null]);
assert_equal(WARNING, $withNulls['warning'] ?? null, 'null task_id and null reason count as absent: warning');

$bound = $fresh(['task_id' => 3055]);
assert_equal(true, $bound['ok'] ?? null, 'a launch with a task id succeeds');
assert_true(!has_warning($bound), 'a new session bound to a task carries no warning');
assert_equal(3055, (int)(SidecarStore::read_sidecar((string)$bound['name'])['task_id'] ?? 0), 'and is bound');
assert_equal(null, reason_of((string)$bound['name']), 'with no reason stored');

$reasoned = $fresh(['no_task_reason' => '  quick experiment  ']);
assert_equal(true, $reasoned['ok'] ?? null, 'a launch with a reason succeeds' . (($reasoned['ok'] ?? false) === true ? '' : ' - got ' . json_encode($reasoned)));
assert_equal('created', $reasoned['action'] ?? null, 'as a new session');
assert_true(!has_warning($reasoned), 'a reason silences the warning');
assert_equal('quick experiment', reason_of((string)$reasoned['name']), 'the trimmed reason is on the sidecar');
$reasonedConv = conv_of((string)$reasoned['name']);
assert_equal('quick experiment', wait_until(static fn (): mixed => ledger_reason('claude', $reasonedConv) === 'quick experiment' ? 'quick experiment' : false, 4.0), 'and on the ledger row');
assert_equal('quick experiment', LedgerService::show(['target' => $reasonedConv])['row']['no_task_reason'] ?? '<missing>', 'ledger_show returns it');

foreach (['1 character' => 'x', '200 characters' => $t200] as $label => $reason) {
    $edge = $fresh(['no_task_reason' => $reason]);
    assert_equal([true, $reason], [$edge['ok'] ?? null, reason_of((string)($edge['name'] ?? ''))], "a reason of {$label} is accepted and stored whole");
}

echo "Refused before anything launches\n";
$sidecars = count(SidecarStore::list_runtime_sidecars('headless'));
$rows = count(LaunchLedgerStore::list([], 1000));
foreach ([
    'an empty reason' => ['no_task_reason' => ''],
    'a blank reason' => ['no_task_reason' => '   '],
    'a reason of 201 characters' => ['no_task_reason' => $t200 . 'x'],
    'a reason with a newline' => ['no_task_reason' => "a\nb"],
    'a reason with ESC' => ['no_task_reason' => "a\x1b"],
    'a non-string reason' => ['no_task_reason' => ['x']],
] as $label => $extra) {
    $reply = $fresh($extra);
    assert_equal(false, $reply['ok'] ?? null, "{$label}: refused");
    assert_true(is_string($reply['message'] ?? null) && $reply['message'] !== '', "{$label}: with a message");
    assert_true(!isset($reply['name']), "{$label}: no session name");
}
$both = $fresh(['task_id' => 3055, 'no_task_reason' => 'r']);
assert_equal(false, $both['ok'] ?? null, 'a task and a reason together: refused');
assert_equal('--task and --no-task cannot be combined', $both['message'] ?? null, 'with the exact message');
assert_equal($sidecars, count(SidecarStore::list_runtime_sidecars('headless')), 'no session was left behind by any refusal');
assert_equal($rows, count(LaunchLedgerStore::list([], 1000)), 'and no ledger row was written');

echo "Resume and reuse never warn\n";
$transcriptDir = $root . '/home/.claude/projects/' . preg_replace('/[^A-Za-z0-9]/', '-', $workdir);
@mkdir($transcriptDir, 0700, true);
file_put_contents("{$transcriptDir}/{$plainConv}.jsonl", json_encode(['type' => 'user', 'cwd' => $workdir, 'message' => ['role' => 'user', 'content' => 'x']]) . "\n");
assert_true((bool)wait_until(static fn (): bool => status_of((string)$plain['name']) === 'idle'), 'the first session is idle before it is stopped');
archive_guard_mark_finished((string)$plain['name']);
$killed = dispatch_action(['action' => 'launch_kill', 'target' => (string)$plain['name']]);
assert_equal(true, $killed['ok'] ?? null, 'the first session is stopped' . (($killed['ok'] ?? false) === true ? '' : ' - got ' . json_encode($killed)));
$resumed = launch(['agent_session_id' => $plainConv, 'prompt' => 'resume words', 'no_task_reason' => 'picking up old work']);
assert_equal('resumed', $resumed['action'] ?? null, 'the conversation is resumed' . (($resumed['ok'] ?? false) === true ? '' : ' - got ' . json_encode($resumed)));
assert_true(!has_warning($resumed), 'a resume with a reason does not warn');
assert_equal('picking up old work', reason_of((string)($resumed['name'] ?? '')), 'but still records the reason on the new sidecar');
assert_equal('picking up old work', ledger_reason('claude', $plainConv), 'and on the conversation\'s ledger row');
assert_true((bool)wait_until(static fn (): bool => status_of((string)$resumed['name']) === 'idle'), 'the resumed session is idle');
$reused = launch(['agent_session_id' => $plainConv, 'prompt' => 'reuse words', 'no_task_reason' => 'a different reason']);
assert_equal('reused', $reused['action'] ?? null, 'a launch on a tracked conversation is reused' . (($reused['ok'] ?? false) === true ? '' : ' - got ' . json_encode($reused)));
assert_true(!has_warning($reused), 'a reuse does not warn');
assert_equal('picking up old work', reason_of((string)($reused['name'] ?? '')), 'and does not store the reason');
$reusedPlain = launch(['agent_session_id' => $plainConv, 'prompt' => 'reuse again']);
assert_equal('reused', $reusedPlain['action'] ?? null, 'a reuse with nothing given');
assert_true(!has_warning($reusedPlain), 'does not warn either');
archive_guard_mark_finished((string)$resumed['name']);
dispatch_action(['action' => 'launch_kill', 'target' => (string)$resumed['name']]);
$plainResume = launch(['agent_session_id' => $plainConv, 'prompt' => 'plain resume']);
assert_equal('resumed', $plainResume['action'] ?? null, 'a resume with no task and no reason');
assert_true(!has_warning($plainResume), 'does not warn');

echo "Other agents never warn\n";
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
$olPlain = launch(['agent' => 'ollama', 'model' => 'chat-one:1b', 'prompt' => 'hi', 'workdir' => $workdir]);
assert_equal([true, 'created'], [$olPlain['ok'] ?? null, $olPlain['action'] ?? null], 'an Ollama new session launches' . (($olPlain['ok'] ?? false) === true ? '' : ' - got ' . json_encode($olPlain)));
assert_true(!has_warning($olPlain), 'and carries no warning');
$olReason = launch(['agent' => 'ollama', 'model' => 'chat-one:1b', 'prompt' => 'hi', 'workdir' => $workdir, 'no_task_reason' => 'chat only']);
assert_equal(true, $olReason['ok'] ?? null, 'an Ollama launch with --no-task is accepted' . (($olReason['ok'] ?? false) === true ? '' : ' - got ' . json_encode($olReason)));
assert_true(!has_warning($olReason), 'with no warning');
assert_equal('chat only', reason_of((string)($olReason['name'] ?? '')), 'and the reason is recorded');
$olBad = launch(['agent' => 'ollama', 'model' => 'chat-one:1b', 'prompt' => 'hi', 'workdir' => $workdir, 'no_task_reason' => "a\nb"]);
assert_equal(false, $olBad['ok'] ?? null, 'an invalid reason is refused for Ollama too');
$olBoth = launch(['agent' => 'ollama', 'model' => 'chat-one:1b', 'prompt' => 'hi', 'workdir' => $workdir, 'no_task_reason' => 'r', 'task_id' => 12]);
assert_equal(false, $olBoth['ok'] ?? null, 'a reason with a task is refused for Ollama too');

echo "Host create for Ollama\n";
$ol = static function (array $extra) use ($workdir): array {
    global $made;
    $r = dispatch_action(['action' => 'create', 'agent' => 'ollama', 'model' => 'chat-one:1b', 'workdir' => $workdir] + $extra);
    if (is_string($r['name'] ?? null)) {
        $made[] = $r['name'];
    }

    return $r;
};
$o1 = $ol([]);
assert_equal(true, $o1['ok'] ?? null, 'an Ollama create succeeds' . (($o1['ok'] ?? false) === true ? '' : ' - got ' . json_encode($o1)));
assert_true(!has_warning($o1), 'and never carries a warning');
$o2 = $ol(['no_task_reason' => '  chat only ']);
assert_equal(true, $o2['ok'] ?? null, 'an Ollama create with a reason succeeds' . (($o2['ok'] ?? false) === true ? '' : ' - got ' . json_encode($o2)));
assert_true(!has_warning($o2), 'with no warning');
assert_equal('chat only', reason_of((string)($o2['name'] ?? '')), 'the trimmed reason is stored on the created sidecar');
$sidecars = count(SidecarStore::list_runtime_sidecars('headless'));
$o3 = $ol(['task_id' => 12]);
assert_equal(false, $o3['ok'] ?? null, 'an Ollama create with a task_id is refused');
assert_contains('--task has no meaning for --agent ollama', (string)($o3['message'] ?? ''), 'with the task_error message');
foreach (['blank' => '  ', 'control character' => "a\x1bb", 'format character' => "a\u{202E}b", '201 characters' => $t200 . 'x'] as $label => $bad) {
    $r = $ol(['no_task_reason' => $bad]);
    assert_equal(false, $r['ok'] ?? null, "an Ollama create with a {$label} reason is refused");
}
assert_equal($sidecars, count(SidecarStore::list_runtime_sidecars('headless')), 'no refused Ollama create left a session behind');

echo "Dashboard create (host action, Claude headless)\n";
$c1 = create(['workdir' => $workdir]);
assert_equal(true, $c1['ok'] ?? null, 'a create succeeds' . (($c1['ok'] ?? false) === true ? '' : ' - got ' . json_encode($c1)));
assert_equal(WARNING, $c1['warning'] ?? null, 'a create with no task and no reason carries the warning');
$c2 = create(['workdir' => $workdir, 'task_id' => 3055]);
assert_equal(true, $c2['ok'] ?? null, 'a create with a task succeeds' . (($c2['ok'] ?? false) === true ? '' : ' - got ' . json_encode($c2)));
assert_true(!has_warning($c2), 'and carries no warning');
assert_equal(3055, (int)(SidecarStore::read_sidecar((string)$c2['name'])['task_id'] ?? 0), 'the session is bound to the task');
$c2s = create(['workdir' => $workdir, 'task_id' => '3056']);
assert_equal(3056, (int)(SidecarStore::read_sidecar((string)($c2s['name'] ?? ''))['task_id'] ?? 0), 'a task id sent as a string binds too');
$c3 = create(['workdir' => $workdir, 'no_task_reason' => ' scratch ']);
assert_equal(true, $c3['ok'] ?? null, 'a create with a reason succeeds' . (($c3['ok'] ?? false) === true ? '' : ' - got ' . json_encode($c3)));
assert_true(!has_warning($c3), 'and carries no warning');
assert_equal('scratch', reason_of((string)$c3['name']), 'the trimmed reason is stored');
$sidecars = count(SidecarStore::list_runtime_sidecars('headless'));
foreach ([
    'a bad task id' => ['task_id' => 'abc'],
    'task id zero' => ['task_id' => 0],
    'a blank reason' => ['no_task_reason' => '  '],
    'a reason of 201 characters' => ['no_task_reason' => $t200 . 'x'],
    'a reason with a control character' => ['no_task_reason' => "a\x1bb"],
    'a task and a reason' => ['task_id' => 5, 'no_task_reason' => 'r'],
] as $label => $extra) {
    $reply = create(['workdir' => $workdir] + $extra);
    assert_equal(false, $reply['ok'] ?? null, "create with {$label}: refused");
    assert_true(is_string($reply['message'] ?? null) && $reply['message'] !== '', "create with {$label}: with a message");
}
assert_equal($sidecars, count(SidecarStore::list_runtime_sidecars('headless')), 'no refused create left a session behind');

test_exit();
