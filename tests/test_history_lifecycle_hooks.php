<?php

declare(strict_types=1);

/**
 * Lifecycle marker hooks of the history store (step 10): HostAgent\History\LifecycleMarker, the
 * SessionEnd / PreCompact / Stop hook scripts, the per-conversation import unit and its entry script.
 * A hook runs in Claude's environment, which has no host-agent/.env, so it only asks systemd to start
 * `sessioneer-history-hook@<conversation id>.service` and returns; that unit does the import.
 *
 * Groups:
 *  - L1 conversation_for() / unit_for(): payload and environment gate, UUID validation, lowercase id,
 *    unit name, and the sad inputs (non-array payload, missing, non-UUID or trailing-newline id).
 *  - L2 Config::systemctl_bin() and the SYSTEMCTL_BIN line of tests/.env.testing.
 *  - L3 trigger(): the exact argv, no call without a conversation, exit-code mapping, an argv-array
 *    launch (path with a space), the timeout kill, never throwing for a missing or non-executable
 *    binary (error_log with the hook prefix), and no inherited stdin/stdout/stderr (child php).
 *  - L4 the hook scripts session_end.php, pre_compact.php and stop.php as child php processes with a
 *    recording fake systemctl: one call with the expected argv, silence on stdout, exit 0 for empty or
 *    invalid stdin, a failing, slow or missing systemctl, and no call without SESSIONEER_SELF or
 *    SESSIONEER_SESSION_NAME.
 *  - L5 run(): the worker. Invalid ids throw, a missing transcript writes nothing, import plus snapshot
 *    on the happy path, repeat runs, a work-profile transcript, a transcript larger than
 *    HISTORY_IMPORT_MAX_BYTES done in one run, the time budget (injected clock, env default, explicit
 *    override) and the next run continuing, error isolation between import and snapshot, and debug mode.
 *  - L6 history_hook_import.php as a child php: import and snapshot done, stdout silent, exit codes,
 *    stderr line for a missing or invalid argument, debug crash.
 *  - L7 the unit template and install.sh (static, and a sandbox run with a recording fake systemctl:
 *    rendered, never started or enabled).
 *
 * Everything lives under one temp root (HOME_ROOT, ledger, history, snapshots, sidecars). The only
 * systemctl ever run is tests/fixtures/fake_systemctl. No tmux, no real systemd, no network, no real
 * ~/.claude, ledger, history or transcript. Written before the implementation: a missing class or
 * file fails its checks instead of stopping the file.
 */

require __DIR__ . '/lib/session_state.php';

use HostAgent\History\HistoryStore;
use HostAgent\History\TranscriptSnapshots;
use HostAgent\Services\Config;
use HostAgent\Stores\SqliteDb;

const MARKER = 'HostAgent\\History\\LifecycleMarker';
const HOOK_PREFIX = 'sessioneer-history-hook: ';
const CLAUDE_FIXTURE = __DIR__ . '/fixtures/claude_history_basic.jsonl';
const CLAUDE_FIXTURE_ENTRIES = 10;
const FAKE = __DIR__ . '/fixtures/fake_systemctl';

foreach (['SESSIONEER_DEBUG', 'HISTORY_IMPORT_MAX_BYTES', 'HISTORY_IMPORT_BUDGET_SECONDS', 'HISTORY_TOOL_OUTPUT_MAX_CHARS',
    'SYSTEMCTL_BIN', 'SESSIONEER_SELF', 'SESSIONEER_SESSION_NAME', 'FAKE_SYSTEMCTL_LOG', 'FAKE_SYSTEMCTL_STDIN',
    'FAKE_SYSTEMCTL_NOISE', 'FAKE_SYSTEMCTL_SLEEP', 'FAKE_SYSTEMCTL_EXIT'] as $unset) {
    putenv($unset);
}

$REPO = dirname(__DIR__);
$ROOT = (string) realpath(state_env('history-lifecycle'));
if ($ROOT === '' || !str_starts_with($ROOT, (string) realpath(sys_get_temp_dir()) . '/')) {
    fwrite(STDERR, "test_history_lifecycle_hooks.php: the temp root is not under the temp dir; refusing to run\n");
    exit(1);
}
foreach ([
    'HOME_ROOT' => $ROOT . '/home',
    'SIDECAR_DIR' => $ROOT . '/sidecars',
    'CACHE_DIR' => $ROOT . '/cache',
    'SESSIONS_SQLITE_FILE' => $ROOT . '/sessions.sqlite',
    'PUSH_SQLITE_FILE' => $ROOT . '/push.sqlite',
    'LEDGER_SQLITE_FILE' => $ROOT . '/ledger.sqlite',
    'HISTORY_SQLITE_FILE' => $ROOT . '/history.sqlite',
    'HISTORY_SNAPSHOT_DIR' => $ROOT . '/snapshots',
    'TMUX_SOCKET' => $ROOT . '/tmux/socket',
    'OPENCODE_DB_PATH' => $ROOT . '/no-opencode.db',
    'CLAUDE_HEADLESS_SOCKET' => $ROOT . '/no-manager.sock',
    'CODEX_BRIDGE_SOCKET' => $ROOT . '/no-codex.sock',
    'CLAUDE_BIN' => '/nonexistent/claude',
    'CLAUDE_MANAGED_SETTINGS_FILE' => $ROOT . '/managed.json',
    'SESSION_FLOW_THRESHOLDS' => $ROOT . '/none.conf',
    'SYSTEMCTL_BIN' => FAKE,
] as $key => $value) {
    putenv("{$key}={$value}");
}
$ERROR_LOG = $ROOT . '/php-error.log';
ini_set('error_log', $ERROR_LOG);
umask(0022);

// ------------------------------------------------------------------ helpers

function guarded(callable $fn): mixed
{
    try {
        return $fn();
    } catch (Throwable $e) {
        return ['<error>' => get_class($e) . ': ' . $e->getMessage()];
    }
}

/** The class of what $fn throws, or '<none>'. */
function thrown_class(callable $fn): string
{
    try {
        $fn();
    } catch (Throwable $e) {
        return get_class($e);
    }

    return '<none>';
}

function marker_has(string $method): bool
{
    return class_exists(MARKER) && method_exists(MARKER, $method);
}

/** A static LifecycleMarker call guarded against a missing class/method and any throw. */
function mk(string $method, mixed ...$args): mixed
{
    if (!marker_has($method)) {
        return ['<error>' => MARKER . "::{$method} does not exist"];
    }

    return guarded(static fn () => call_user_func_array([MARKER, $method], $args));
}

/** The class of what a static LifecycleMarker call throws, '<none>', or 'missing'. */
function mk_throws(string $method, mixed ...$args): string
{
    if (!marker_has($method)) {
        return 'missing';
    }

    return thrown_class(static fn () => call_user_func_array([MARKER, $method], $args));
}

function uuid(int $n): string
{
    return sprintf('%08x-9999-4222-8333-%012x', $n, $n);
}

function unit(string $id): string
{
    return "sessioneer-history-hook@{$id}.service";
}

function read_file(string $f): string
{
    return is_file($f) ? (string) file_get_contents($f) : '';
}

/** @return list<string> non-empty trimmed lines */
function lines(string $text): array
{
    return array_values(array_filter(array_map('trim', explode("\n", $text)), static fn (string $l): bool => $l !== ''));
}

function log_offset(): int
{
    clearstatcache();

    return is_file($GLOBALS['ERROR_LOG']) ? (int) filesize($GLOBALS['ERROR_LOG']) : 0;
}

function log_since(int $offset): string
{
    clearstatcache();
    if (!is_file($GLOBALS['ERROR_LOG'])) {
        return '';
    }

    return (string) file_get_contents($GLOBALS['ERROR_LOG'], false, null, $offset);
}

/** A fresh sub-directory of the temp root with its own history and snapshot stores. */
function fresh(string $label): string
{
    $dir = $GLOBALS['ROOT'] . '/' . $label;
    mkdir($dir, 0700, true);
    putenv('HISTORY_SQLITE_FILE=' . $dir . '/history.sqlite');
    putenv('HISTORY_SNAPSHOT_DIR=' . $dir . '/snapshots');
    SqliteDb::reset_connections_for_tests();
    assert_isolated();

    return $dir;
}

/** Aborts the file before any write when a store points outside the temp root. */
function assert_isolated(): void
{
    $root = $GLOBALS['ROOT'];
    $bad = false;
    foreach (['HOME_ROOT', 'SIDECAR_DIR', 'LEDGER_SQLITE_FILE', 'HISTORY_SQLITE_FILE', 'HISTORY_SNAPSHOT_DIR', 'SESSIONS_SQLITE_FILE'] as $key) {
        $bad = $bad || !str_starts_with((string) getenv($key), $root . '/');
    }
    $bad = $bad || getenv('SYSTEMCTL_BIN') === false || !str_starts_with((string) getenv('SYSTEMCTL_BIN'), $GLOBALS['REPO'] . '/tests/fixtures/') && !str_starts_with((string) getenv('SYSTEMCTL_BIN'), $root . '/');
    if ($bad) {
        fwrite(STDERR, "test_history_lifecycle_hooks.php: a store or SYSTEMCTL_BIN points outside the temp root; refusing to run\n");
        exit(1);
    }
}

/** Makes the fake systemctl log to a fresh file and returns its path. */
function fake_log(string $label, array $extra = []): string
{
    $log = $GLOBALS['ROOT'] . '/fake-' . $label . '.log';
    @unlink($log);
    @unlink($log . '.done');
    putenv('SYSTEMCTL_BIN=' . FAKE);
    putenv('FAKE_SYSTEMCTL_LOG=' . $log);
    foreach (['FAKE_SYSTEMCTL_STDIN', 'FAKE_SYSTEMCTL_NOISE', 'FAKE_SYSTEMCTL_SLEEP', 'FAKE_SYSTEMCTL_EXIT'] as $k) {
        putenv($k . (isset($extra[$k]) ? '=' . $extra[$k] : ''));
    }

    return $log;
}

function fake_reset(): void
{
    foreach (['FAKE_SYSTEMCTL_LOG', 'FAKE_SYSTEMCTL_STDIN', 'FAKE_SYSTEMCTL_NOISE', 'FAKE_SYSTEMCTL_SLEEP', 'FAKE_SYSTEMCTL_EXIT'] as $k) {
        putenv($k);
    }
    putenv('SYSTEMCTL_BIN=' . FAKE);
}

/** @return list<string> the argv lines the fake recorded */
function calls(string $log): array
{
    return lines(read_file($log));
}

function claude_place(string $uuid, string $content, ?string $configDir = null): string
{
    $dir = ($configDir ?? Config::home_root() . '/.claude') . '/projects/-home-user-proj';
    if (!is_dir($dir)) {
        mkdir($dir, 0700, true);
    }
    $path = $dir . '/' . $uuid . '.jsonl';
    file_put_contents($path, $content);

    return $path;
}

function claude_fixture(string $uuid, ?string $configDir = null): string
{
    return claude_place($uuid, (string) file_get_contents(CLAUDE_FIXTURE), $configDir);
}

function jl(array $line): string
{
    return json_encode($line, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
}

/** A Claude transcript of $n alternating prompt/reply lines of about 300 bytes each: $n entries. */
function claude_big(string $uuid, int $n): string
{
    $out = '';
    for ($i = 1; $i <= $n; $i++) {
        $text = "line {$i} " . str_repeat('plain words here ', 15);
        $out .= $i % 2 === 1
            ? jl(['type' => 'user', 'uuid' => "bu-{$i}", 'message' => ['role' => 'user', 'content' => $text]])
            : jl(['type' => 'assistant', 'uuid' => "ba-{$i}", 'message' => ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => $text]]]]);
    }

    return claude_place($uuid, $out);
}

function cnt(string $id): mixed
{
    return guarded(static fn () => HistoryStore::count('claude', $id));
}

/** The result of LifecycleMarker::run() with keys sorted, or ['<error>' => ...]. */
function work(string $id, ?int $budget = null, ?callable $now = null): array
{
    $r = mk('run', $id, $budget, $now);
    if (!is_array($r)) {
        return ['<error>' => 'run() did not return an array'];
    }
    ksort($r);

    return $r;
}

/** @return list<string> snapshot files of one conversation */
function snap_files(string $id): array
{
    return array_values(glob(Config::history_snapshot_dir() . '/claude/' . $id . '/*.jsonl') ?: []);
}

/**
 * A child php with an explicit, isolated environment (never the caller's).
 *
 * @param list<string> $args
 * @param array<string, string> $env
 * @return array{exit:int, stdout:string, stderr:string, elapsed:float}
 */
function child(string $script, array $args, string $stdin, array $env = []): array
{
    $base = ['PATH' => (string) getenv('PATH'), 'HOME' => $GLOBALS['ROOT'] . '/home'];
    foreach (['HOME_ROOT', 'SIDECAR_DIR', 'CACHE_DIR', 'SESSIONS_SQLITE_FILE', 'PUSH_SQLITE_FILE', 'LEDGER_SQLITE_FILE', 'HISTORY_SQLITE_FILE',
        'HISTORY_SNAPSHOT_DIR', 'TMUX_SOCKET', 'OPENCODE_DB_PATH', 'CLAUDE_HEADLESS_SOCKET', 'CODEX_BRIDGE_SOCKET', 'CLAUDE_BIN',
        'CLAUDE_MANAGED_SETTINGS_FILE', 'SESSION_FLOW_THRESHOLDS'] as $k) {
        $base[$k] = (string) getenv($k);
    }
    $started = microtime(true);
    $proc = proc_open(array_merge([PHP_BINARY, $script], $args), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $GLOBALS['ROOT'], $env + $base);
    if (!is_resource($proc)) {
        return ['exit' => -1, 'stdout' => '', 'stderr' => 'proc_open failed', 'elapsed' => 0.0];
    }
    fwrite($pipes[0], $stdin);
    fclose($pipes[0]);
    $stdout = (string) stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    $exit = proc_close($proc);

    return ['exit' => $exit, 'stdout' => $stdout, 'stderr' => $stderr, 'elapsed' => microtime(true) - $started];
}

function hook_script(string $name): string
{
    return $GLOBALS['REPO'] . '/host-agent/hooks/' . $name;
}

assert_isolated();

$ID = uuid(100);
$ID_UPPER = strtoupper($ID);
$SELF = ['SESSIONEER_SELF' => 'claude-headless-1'];

// ------------------------------------------------------------------ L1: conversation_for() / unit_for()

echo "L1: the class and its methods exist\n";
assert_true(class_exists(MARKER), 'HostAgent\\History\\LifecycleMarker exists');
foreach (['conversation_for', 'unit_for', 'trigger', 'run'] as $method) {
    $ok = marker_has($method) && (new ReflectionMethod(MARKER, $method))->isStatic() && (new ReflectionMethod(MARKER, $method))->isPublic();
    assert_true($ok, "LifecycleMarker::{$method}() is public static");
}

echo "L1: conversation_for(): the payload id is returned when the environment marks a Sessioneer session\n";
assert_equal($ID, mk('conversation_for', ['session_id' => $ID], ['SESSIONEER_SELF' => 'claude-headless-1']), 'SESSIONEER_SELF set: the id');
assert_equal($ID, mk('conversation_for', ['session_id' => $ID], ['SESSIONEER_SESSION_NAME' => 'cc-1']), 'SESSIONEER_SESSION_NAME set: the id');
assert_equal($ID, mk('conversation_for', ['session_id' => $ID], ['SESSIONEER_SELF' => 'a', 'SESSIONEER_SESSION_NAME' => 'b']), 'both set: the id');
assert_equal($ID, mk('conversation_for', ['session_id' => $ID], ['SESSIONEER_SELF' => '', 'SESSIONEER_SESSION_NAME' => 'cc-1']), 'one empty, the other set: the id');
assert_equal($ID, mk('conversation_for', ['session_id' => $ID], ['SESSIONEER_SELF' => '0']), "SESSIONEER_SELF='0' is non-empty: the id");
assert_equal($ID, mk('conversation_for', ['session_id' => $ID_UPPER], $SELF), 'an upper-case UUID is returned in lower case');
assert_equal($ID, mk('conversation_for', ['session_id' => $ID, 'cwd' => '/x', 'hook_event_name' => 'SessionEnd'], $SELF), 'other payload keys are ignored');
assert_equal($ID, mk('conversation_for', ['session_id' => $ID], $SELF + ['PATH' => '/usr/bin', 'HOME' => '/x']), 'other environment keys are ignored');

echo "L1: conversation_for(): null for everything else\n";
assert_equal(null, mk('conversation_for', ['session_id' => $ID], []), 'no environment variable: null');
assert_equal(null, mk('conversation_for', ['session_id' => $ID], ['SESSIONEER_SELF' => '', 'SESSIONEER_SESSION_NAME' => '']), 'both empty: null');
assert_equal(null, mk('conversation_for', ['session_id' => $ID], ['HOME' => '/x', 'SESSIONEER_OTHER' => 'y']), 'unrelated variables only: null');
foreach (['a string' => 'text', 'an int' => 5, 'null' => null, 'true' => true, 'an empty array' => []] as $label => $payload) {
    assert_equal(null, mk('conversation_for', $payload, $SELF), "payload is {$label}: null");
}
assert_equal(null, mk('conversation_for', ['hook_event_name' => 'Stop'], $SELF), 'missing session_id: null');
foreach ([
    'empty' => '',
    'plain word' => 'abc',
    'an int' => 5,
    'an array' => [$ID],
    'null' => null,
    'a path' => '../../etc/passwd',
    'a shell string' => $ID . '; touch /tmp/x',
    'a trailing newline' => $ID . "\n",
    'a leading space' => ' ' . $ID,
    'braces' => '{' . $ID . '}',
    'a non-hex char' => 'zzzzzzzz-9999-4222-8333-000000000064',
    'one char short' => substr($ID, 0, -1),
    'one char long' => $ID . '0',
    'no dashes' => str_replace('-', '', $ID),
    'an @ in it' => str_replace('9999', '99@9', $ID),
] as $label => $bad) {
    assert_equal(null, mk('conversation_for', ['session_id' => $bad], $SELF), "session_id is {$label}: null");
}

echo "L1: unit_for()\n";
assert_equal("sessioneer-history-hook@{$ID}.service", mk('unit_for', $ID), 'unit name for a UUID');
assert_equal('sessioneer-history-hook@00000000-0000-4000-8000-000000000000.service', mk('unit_for', '00000000-0000-4000-8000-000000000000'), 'unit name, all-zero tail');
foreach (['empty' => '', 'a word' => 'abc', 'a path' => '../x', 'a trailing newline' => $ID . "\n", 'an instance with @' => $ID . '@x', 'a space' => $ID . ' --now', 'non-hex' => 'zzzzzzzz-9999-4222-8333-000000000064'] as $label => $bad) {
    $cls = mk_throws('unit_for', $bad);
    assert_equal('InvalidArgumentException', $cls, "unit_for({$label}) throws InvalidArgumentException");
}

// ------------------------------------------------------------------ L2: Config::systemctl_bin()

echo "L2: Config::systemctl_bin()\n";
if (method_exists(Config::class, 'systemctl_bin')) {
    putenv('SYSTEMCTL_BIN');
    assert_equal('systemctl', guarded(static fn () => Config::systemctl_bin()), 'unset: systemctl');
    putenv('SYSTEMCTL_BIN=');
    assert_equal('systemctl', guarded(static fn () => Config::systemctl_bin()), 'empty: systemctl');
    putenv('SYSTEMCTL_BIN=/opt/x/systemctl');
    assert_equal('/opt/x/systemctl', guarded(static fn () => Config::systemctl_bin()), 'set: that value');
    putenv('SYSTEMCTL_BIN=' . FAKE);
} else {
    assert_true(false, 'Config::systemctl_bin() exists');
}
$envTesting = read_file(__DIR__ . '/.env.testing');
assert_true(preg_match('#^SYSTEMCTL_BIN=\$SCRIPT_DIR/fixtures/fake_systemctl\s*$#m', $envTesting) === 1, 'tests/.env.testing pins SYSTEMCTL_BIN to the recording fake');
assert_true(is_executable(FAKE), 'the fake systemctl fixture is executable');

// ------------------------------------------------------------------ L3: trigger()

echo "L3: trigger() starts the unit with an argv array\n";
$log = fake_log('t1');
assert_equal(true, mk('trigger', ['session_id' => $ID], $SELF), 'a Sessioneer conversation: true');
assert_equal(["--user start --no-block " . unit($ID)], calls($log), 'the fake got exactly --user start --no-block <unit>');
$log = fake_log('t2');
assert_equal(true, mk('trigger', ['session_id' => $ID_UPPER], ['SESSIONEER_SESSION_NAME' => 'cc-9']), 'SESSIONEER_SESSION_NAME alone is enough');
assert_equal(["--user start --no-block " . unit($ID)], calls($log), 'an upper-case id starts the lower-case unit');
$log = fake_log('t3');
putenv('SESSIONEER_SELF=from-getenv');
assert_equal(true, mk('trigger', ['session_id' => $ID]), 'env defaults to getenv(): true with SESSIONEER_SELF in the process environment');
assert_equal(1, count(calls($log)), 'env defaults to getenv(): one call');
putenv('SESSIONEER_SELF');
$log = fake_log('t3b');
assert_equal(false, mk('trigger', ['session_id' => $ID]), 'env defaults to getenv(): false without SESSIONEER_* in the process environment');
assert_equal([], calls($log), 'env defaults to getenv(): no call');

echo "L3: trigger() runs nothing without a conversation\n";
$log = fake_log('t4');
foreach ([
    'no Sessioneer variable' => [['session_id' => $ID], []],
    'empty Sessioneer variables' => [['session_id' => $ID], ['SESSIONEER_SELF' => '', 'SESSIONEER_SESSION_NAME' => '']],
    'a non-array payload' => ['text', $SELF],
    'a null payload' => [null, $SELF],
    'a missing id' => [['x' => 1], $SELF],
    'a non-UUID id' => [['session_id' => 'not-a-uuid'], $SELF],
    'an injection attempt' => [['session_id' => "{$ID}; touch " . $ROOT . '/pwned'], $SELF],
    'a trailing newline id' => [['session_id' => $ID . "\n"], $SELF],
] as $label => [$payload, $env]) {
    assert_equal(false, mk('trigger', $payload, $env), "{$label}: false");
}
assert_equal([], calls($log), 'the fake was never invoked');
assert_true(!file_exists($ROOT . '/pwned'), 'nothing was executed through a shell');

echo "L3: trigger() maps the exit status\n";
$log = fake_log('t5', ['FAKE_SYSTEMCTL_EXIT' => '1']);
assert_equal(false, mk('trigger', ['session_id' => $ID], $SELF), 'exit 1: false');
assert_equal(1, count(calls($log)), 'exit 1: the unit was still requested once');
$log = fake_log('t5b', ['FAKE_SYSTEMCTL_EXIT' => '5']);
assert_equal(false, mk('trigger', ['session_id' => $ID], $SELF), 'exit 5 (unit not found): false');
$log = fake_log('t5c', ['FAKE_SYSTEMCTL_EXIT' => '0']);
assert_equal(true, mk('trigger', ['session_id' => $ID], $SELF), 'exit 0: true');

echo "L3: trigger() launches an argv array, not a shell string\n";
$spaced = $ROOT . '/bin dir with spaces';
mkdir($spaced, 0700, true);
copy(FAKE, $spaced . '/fake systemctl');
chmod($spaced . '/fake systemctl', 0755);
$log = fake_log('t6');
putenv('SYSTEMCTL_BIN=' . $spaced . '/fake systemctl');
assert_equal(true, mk('trigger', ['session_id' => $ID], $SELF), 'a binary path with spaces works');
assert_equal(["--user start --no-block " . unit($ID)], calls($log), 'and gets the same argv');
putenv('SYSTEMCTL_BIN=' . FAKE);

echo "L3: trigger() never throws for a missing or unusable binary\n";
$log = fake_log('t7');
$offset = log_offset();
putenv('SYSTEMCTL_BIN=' . $ROOT . '/does-not-exist/systemctl');
assert_equal(false, mk('trigger', ['session_id' => $ID], $SELF), 'a missing binary: false, no exception');
assert_contains(HOOK_PREFIX, log_since($offset), 'a missing binary is logged with the sessioneer-history-hook prefix');
$notExecutable = $ROOT . '/not-executable';
file_put_contents($notExecutable, "#!/bin/sh\nexit 0\n");
chmod($notExecutable, 0644);
putenv('SYSTEMCTL_BIN=' . $notExecutable);
assert_equal(false, mk('trigger', ['session_id' => $ID], $SELF), 'a non-executable binary: false, no exception');
putenv('SYSTEMCTL_BIN=' . $ROOT);
assert_equal(false, mk('trigger', ['session_id' => $ID], $SELF), 'a directory as binary: false, no exception');
putenv('SYSTEMCTL_BIN=' . FAKE);

echo "L3: trigger() gives up after the timeout and kills the process\n";
$log = fake_log('t8', ['FAKE_SYSTEMCTL_SLEEP' => '30']);
$t = microtime(true);
$r = mk('trigger', ['session_id' => $ID], $SELF, 0.5);
$elapsed = microtime(true) - $t;
assert_equal(false, $r, 'a call slower than the timeout: false');
assert_true($elapsed >= 0.4 && $elapsed < 2.0, sprintf('it returned after about the timeout (%.2f s for 0.5 s)', $elapsed));
assert_equal(1, count(calls($log)), 'the fake had been started');
usleep(300000);
assert_true(!is_file($log . '.done'), 'the process was killed, it did not run to completion');
$log = fake_log('t9', ['FAKE_SYSTEMCTL_SLEEP' => '0.3']);
assert_equal(true, mk('trigger', ['session_id' => $ID], $SELF, 3.0), 'a call finishing inside the timeout: true');
assert_true(is_file($log . '.done'), 'and it was waited for');
$log = fake_log('t10', ['FAKE_SYSTEMCTL_SLEEP' => '30']);
$t = microtime(true);
$r = mk('trigger', ['session_id' => $ID], $SELF);
$elapsed = microtime(true) - $t;
assert_equal(false, $r, 'the default timeout applies: false');
assert_true($elapsed >= 1.5 && $elapsed < 3.5, sprintf('the default timeout is about 2 s (%.2f s)', $elapsed));
fake_reset();

echo "L3: trigger() does not pass its stdin, stdout or stderr on (child php)\n";
$driver = $ROOT . '/trigger_driver.php';
file_put_contents($driver, '<?php require ' . var_export($REPO . '/vendor/autoload.php', true) . ";\n"
    . '$r = \\HostAgent\\History\\LifecycleMarker::trigger(["session_id" => $argv[1]], ["SESSIONEER_SELF" => "x"], 10.0);' . "\n"
    . 'fwrite(STDOUT, "RESULT=" . var_export($r, true) . "\n");' . "\n");
$log = fake_log('t11', ['FAKE_SYSTEMCTL_NOISE' => '1', 'FAKE_SYSTEMCTL_STDIN' => $ROOT . '/fake-t11.stdin']);
$r = child($driver, [$ID], "STDIN-DATA-FOR-THE-HOOK\n", ['SYSTEMCTL_BIN' => FAKE, 'FAKE_SYSTEMCTL_LOG' => $log, 'FAKE_SYSTEMCTL_NOISE' => '1', 'FAKE_SYSTEMCTL_STDIN' => $ROOT . '/fake-t11.stdin']);
assert_equal("RESULT=true\n", $r['stdout'], 'stdout of the caller holds nothing the fake printed');
assert_true(!str_contains($r['stderr'], 'FAKE-SYSTEMCTL-STDERR-NOISE'), 'stderr of the caller holds nothing the fake printed');
assert_equal(1, count(calls($log)), 'the fake ran once');
assert_equal('', read_file($ROOT . '/fake-t11.stdin'), 'the fake did not receive the caller\'s stdin');
fake_reset();

// ------------------------------------------------------------------ L4: hook scripts

echo "L4: the hook scripts exist and lint\n";
foreach (['session_end.php', 'pre_compact.php', 'stop.php'] as $name) {
    $f = hook_script($name);
    assert_true(is_file($f), "hooks/{$name} exists");
    if (is_file($f)) {
        $lint = proc_open([PHP_BINARY, '-l', $f], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $lp);
        if (is_resource($lint)) {
            stream_get_contents($lp[1]);
            stream_get_contents($lp[2]);
            assert_equal(0, proc_close($lint), "hooks/{$name}: php -l is clean");
        }
    }
}
assert_contains('LifecycleMarker', read_file(hook_script('session_end.php')), 'session_end.php uses LifecycleMarker');
assert_contains('LifecycleMarker', read_file(hook_script('pre_compact.php')), 'pre_compact.php uses LifecycleMarker');
assert_contains('LifecycleMarker', read_file(hook_script('stop.php')), 'stop.php calls LifecycleMarker');

$payloads = [
    'session_end.php' => ['session_id' => $ID, 'hook_event_name' => 'SessionEnd', 'reason' => 'clear', 'cwd' => '/home/user/proj', 'transcript_path' => '/nonexistent/t.jsonl'],
    'pre_compact.php' => ['session_id' => $ID, 'hook_event_name' => 'PreCompact', 'trigger' => 'auto', 'cwd' => '/home/user/proj', 'transcript_path' => '/nonexistent/t.jsonl'],
    'stop.php' => ['session_id' => $ID, 'hook_event_name' => 'Stop', 'cwd' => '/home/user/proj', 'transcript_path' => '/nonexistent/t.jsonl', 'last_assistant_message' => 'Done.'],
];
foreach ($payloads as $script => $payload) {
    $s = hook_script($script);
    $json = (string) json_encode($payload);
    $want = ["--user start --no-block " . unit($ID)];

    echo "L4: {$script}\n";
    $log = fake_log('h-' . $script);
    $r = child($s, [], $json, ['SYSTEMCTL_BIN' => FAKE, 'FAKE_SYSTEMCTL_LOG' => $log, 'SESSIONEER_SELF' => 'claude-headless-1']);
    assert_equal(0, $r['exit'], "{$script}: exit 0");
    assert_equal('', $r['stdout'], "{$script}: nothing on stdout");
    assert_equal($want, calls($log), "{$script}: the fake got exactly --user start --no-block <unit> (SESSIONEER_SELF)");

    $log = fake_log('h2-' . $script);
    $r = child($s, [], $json, ['SYSTEMCTL_BIN' => FAKE, 'FAKE_SYSTEMCTL_LOG' => $log, 'SESSIONEER_SESSION_NAME' => 'cc-1']);
    assert_equal([0, ''], [$r['exit'], $r['stdout']], "{$script}: exit 0 and silent (SESSIONEER_SESSION_NAME)");
    assert_equal($want, calls($log), "{$script}: the unit is requested (SESSIONEER_SESSION_NAME)");

    $log = fake_log('h3-' . $script);
    $r = child($s, [], $json, ['SYSTEMCTL_BIN' => FAKE, 'FAKE_SYSTEMCTL_LOG' => $log]);
    assert_equal([0, ''], [$r['exit'], $r['stdout']], "{$script}: exit 0 and silent without a Sessioneer variable");
    assert_equal([], calls($log), "{$script}: the fake is not called without SESSIONEER_SELF / SESSIONEER_SESSION_NAME");

    $log = fake_log('h4-' . $script);
    $r = child($s, [], $json, ['SYSTEMCTL_BIN' => FAKE, 'FAKE_SYSTEMCTL_LOG' => $log, 'SESSIONEER_SELF' => '', 'SESSIONEER_SESSION_NAME' => '']);
    assert_equal([0, '', []], [$r['exit'], $r['stdout'], calls($log)], "{$script}: empty Sessioneer variables count as unset");

    foreach (['empty stdin' => '', 'invalid JSON' => '{not json', 'a JSON string' => '"text"', 'a JSON list' => '[]', 'JSON null' => 'null', 'no session_id' => '{"hook_event_name":"x"}', 'a non-UUID id' => '{"session_id":"abc"}'] as $label => $stdin) {
        $log = fake_log('h5-' . $script);
        $r = child($s, [], $stdin, ['SYSTEMCTL_BIN' => FAKE, 'FAKE_SYSTEMCTL_LOG' => $log, 'SESSIONEER_SELF' => 'x']);
        assert_equal([0, '', []], [$r['exit'], $r['stdout'], calls($log)], "{$script}: {$label}: exit 0, silent, no systemctl call");
    }

    $log = fake_log('h6-' . $script);
    $r = child($s, [], $json, ['SYSTEMCTL_BIN' => FAKE, 'FAKE_SYSTEMCTL_LOG' => $log, 'FAKE_SYSTEMCTL_EXIT' => '1', 'FAKE_SYSTEMCTL_NOISE' => '1', 'SESSIONEER_SELF' => 'x']);
    assert_equal([0, ''], [$r['exit'], $r['stdout']], "{$script}: systemctl exiting 1 (and printing): exit 0, silent");
    assert_equal(1, count(calls($log)), "{$script}: systemctl exiting 1: it was called");

    $r = child($s, [], $json, ['SYSTEMCTL_BIN' => $ROOT . '/missing/systemctl', 'SESSIONEER_SELF' => 'x']);
    assert_equal([0, ''], [$r['exit'], $r['stdout']], "{$script}: a missing SYSTEMCTL_BIN: exit 0, silent");
}

echo "L4: a slow systemctl does not hold a hook for long\n";
$log = fake_log('h7');
$r = child(hook_script('session_end.php'), [], (string) json_encode($payloads['session_end.php']), ['SYSTEMCTL_BIN' => FAKE, 'FAKE_SYSTEMCTL_LOG' => $log, 'FAKE_SYSTEMCTL_SLEEP' => '30', 'SESSIONEER_SELF' => 'x']);
assert_equal([0, ''], [$r['exit'], $r['stdout']], 'session_end.php: a systemctl sleeping 30 s: exit 0, silent');
assert_true($r['elapsed'] < 6.0, sprintf('session_end.php returned within the timeout plus a margin (%.2f s)', $r['elapsed']));
assert_equal(1, count(calls($log)), 'the slow call had been started');
fake_reset();

echo "L4: stop.php keeps recording the session status\n";
$StopName = 'cc-lifecycle-stop';
$log = fake_log('h8');
$r = child(hook_script('stop.php'), [], (string) json_encode($payloads['stop.php']), ['SYSTEMCTL_BIN' => FAKE, 'FAKE_SYSTEMCTL_LOG' => $log, 'SESSIONEER_SESSION_NAME' => $StopName]);
SqliteDb::reset_connections_for_tests();
$status = guarded(static fn () => \HostAgent\Stores\SessionStatusStore::read_status($StopName));
$statusOk = is_array($status) && ($status['status'] ?? null) === 'idle';
assert_true($statusOk, 'stop.php still writes the idle status');
assert_equal([0, '', 1], [$r['exit'], $r['stdout'], count(calls($log))], 'and also requests the history unit');
fake_reset();

// ------------------------------------------------------------------ L5: run()

echo "L5: run() rejects a non-UUID\n";
fresh('r0');
foreach (['empty' => '', 'a word' => 'abc', 'a path' => '../x', 'a trailing newline' => $ID . "\n", 'a shell string' => $ID . ' && x'] as $label => $bad) {
    $cls = mk_throws('run', $bad);
    assert_equal('InvalidArgumentException', $cls, "run({$label}) throws InvalidArgumentException");
}
assert_equal(0, cnt($ID), 'nothing was imported');
assert_true(snap_files($ID) === [] && !is_dir(Config::history_snapshot_dir() . '/claude'), 'nothing was snapshotted');

echo "L5: run() on an unknown conversation writes nothing\n";
fresh('r1');
$r = work(uuid(201));
assert_equal(['errors' => [], 'found' => false, 'imported' => 0, 'more' => false, 'snapshot' => null], $r, 'not found: found=false, imported 0, snapshot null, no errors');
assert_equal(0, cnt(uuid(201)), 'not found: nothing in history');
assert_true(snap_files(uuid(201)) === [] && !is_dir(Config::history_snapshot_dir() . '/claude/' . uuid(201)), 'not found: no snapshot directory');

echo "L5: run() imports and snapshots a transcript\n";
$dir = fresh('r2');
$C = uuid(202);
$path = claude_fixture($C);
$r = work($C);
assert_equal(['errors', 'found', 'imported', 'more', 'snapshot'], array_keys($r), 'result keys: imported, more, found, snapshot, errors');
assert_equal([[], true, CLAUDE_FIXTURE_ENTRIES, false], [$r['errors'] ?? null, $r['found'] ?? null, $r['imported'] ?? null, $r['more'] ?? null], 'no errors, found, the fixture entries imported, nothing more');
assert_equal(CLAUDE_FIXTURE_ENTRIES, cnt($C), 'the entries are in history');
$snapPath = $r['snapshot'] ?? null;
assert_true(is_string($snapPath) && str_starts_with($snapPath, $dir . '/snapshots/claude/' . $C . '/') && str_ends_with($snapPath, '.jsonl'), 'snapshot is a file path under HISTORY_SNAPSHOT_DIR/claude/<id>/');
assert_true(is_string($snapPath) && is_file($snapPath) && file_get_contents($snapPath) === file_get_contents($path), 'the snapshot holds the transcript bytes');
assert_equal(1, count(snap_files($C)), 'one snapshot file');

echo "L5: a second run on an unchanged transcript imports nothing and keeps one snapshot\n";
$r2 = work($C);
assert_equal([[], true, 0, false, $snapPath], [$r2['errors'] ?? null, $r2['found'] ?? null, $r2['imported'] ?? null, $r2['more'] ?? null, $r2['snapshot'] ?? null], 'second run: imported 0, the same snapshot');
assert_equal(CLAUDE_FIXTURE_ENTRIES, cnt($C), 'nothing was duplicated');
assert_equal(1, count(snap_files($C)), 'still one snapshot file');

echo "L5: an appended line is imported and snapshotted by the next run\n";
file_put_contents($path, jl(['type' => 'user', 'uuid' => 'appended-1', 'message' => ['role' => 'user', 'content' => 'one more prompt']]), FILE_APPEND);
$r3 = work($C);
assert_equal(1, $r3['imported'] ?? null, 'imported 1');
assert_equal(CLAUDE_FIXTURE_ENTRIES + 1, cnt($C), 'the new entry is stored');
assert_true(is_string($r3['snapshot'] ?? null) && is_file($r3['snapshot']) && file_get_contents($r3['snapshot']) === file_get_contents($path), 'the snapshot holds the longer transcript');

echo "L5: a transcript of a work profile is found\n";
$dir = fresh('r3');
$W = uuid(203);
$workDir = Config::home_root() . '/.claude-work';
$profileReady = Config::claude_config_dir('work') === $workDir;
assert_true($profileReady, 'precondition: the work profile lives under HOME_ROOT/.claude-work');
if ($profileReady) {
    claude_fixture($W, $workDir);
    $r = work($W);
    assert_equal([[], true, CLAUDE_FIXTURE_ENTRIES], [$r['errors'] ?? null, $r['found'] ?? null, $r['imported'] ?? null], 'found and imported from the work account');
    assert_equal('work', guarded(static fn () => HistoryStore::cursor('claude', $W))['profile'] ?? null, 'the cursor records the work profile');
    assert_equal(1, count(snap_files($W)), 'and it is snapshotted');
}

echo "L5: a transcript larger than HISTORY_IMPORT_MAX_BYTES is completed in one run\n";
fresh('r4');
putenv('HISTORY_IMPORT_MAX_BYTES=4096');
$B = uuid(204);
$big = claude_big($B, 150);
assert_true(filesize($big) > 4096 * 8, 'precondition: the transcript needs many 4096-byte rounds');
$r = work($B);
assert_equal([[], true, 150, false], [$r['errors'] ?? null, $r['found'] ?? null, $r['imported'] ?? null, $r['more'] ?? null], 'all 150 entries in one run, more=false');
assert_equal(150, cnt($B), 'all of them are stored');
assert_true(is_string($r['snapshot'] ?? null) && is_file($r['snapshot']) && file_get_contents($r['snapshot']) === file_get_contents($big), 'the snapshot holds the whole transcript');

echo "L5: the time budget stops further rounds and the next run continues\n";
fresh('r5');
$B2 = uuid(205);
claude_big($B2, 150);
// The clock reads as spent once something was imported, whatever number of times run() asks it.
$spentAfterFirstImport = static fn (): float => cnt($B2) > 0 ? 1000.0 : 0.0;
$r = work($B2, 5, $spentAfterFirstImport);
$first = $r['imported'] ?? -1;
assert_true($first > 0 && $first < 150, "a spent budget stops before the end (imported {$first} of 150)");
assert_equal(true, $r['more'] ?? null, 'more=true');
assert_equal($first, cnt($B2), 'the stored count matches the reported one');
assert_equal(true, $r['found'] ?? null, 'found=true');
assert_true(is_string($r['snapshot'] ?? null) && is_file($r['snapshot']), 'the snapshot is still taken');
$r = work($B2);
assert_equal([150 - $first, false, 150], [$r['imported'] ?? null, $r['more'] ?? null, cnt($B2)], 'the next run imports the rest');

echo "L5: the budget defaults to HISTORY_IMPORT_BUDGET_SECONDS and an explicit one overrides it\n";
fresh('r6');
$B3 = uuid(206);
claude_big($B3, 150);
putenv('HISTORY_IMPORT_BUDGET_SECONDS=1');
$spent3 = static fn (): float => cnt($B3) > 0 ? 1000.0 : 0.0;
$r = work($B3, null, $spent3);
assert_equal(true, $r['more'] ?? null, 'budget 1 s from the environment: more=true');
$part = cnt($B3);
assert_true(is_int($part) && $part > 0 && $part < 150, 'budget 1 s from the environment: partial import');
$r = work($B3, 100000, $spent3);
assert_equal([false, 150], [$r['more'] ?? null, cnt($B3)], 'an explicit large budget beats the environment and finishes');
fresh('r6b');
$B4 = uuid(207);
claude_big($B4, 150);
putenv('HISTORY_IMPORT_BUDGET_SECONDS=100000');
$spent4 = static fn (): float => cnt($B4) > 0 ? 1000.0 : 0.0;
$r = work($B4, null, $spent4);
assert_equal([false, 150], [$r['more'] ?? null, cnt($B4)], 'a large budget from the environment finishes');
putenv('HISTORY_IMPORT_BUDGET_SECONDS');
putenv('HISTORY_IMPORT_MAX_BYTES');

echo "L5: an import failure does not stop the snapshot\n";
$dir = fresh('r7');
$F = uuid(208);
claude_fixture($F);
file_put_contents($dir . '/blocker', 'a file, not a directory');
putenv('HISTORY_SQLITE_FILE=' . $dir . '/blocker/history.sqlite');
SqliteDb::reset_connections_for_tests();
$offset = log_offset();
$r = work($F);
assert_equal([true, 0, false], [$r['found'] ?? null, $r['imported'] ?? null, $r['more'] ?? null], 'found, nothing imported');
assert_true(is_array($r['errors'] ?? null) && count($r['errors']) === 1 && is_string($r['errors'][0]) && $r['errors'][0] !== '' && array_is_list($r['errors']), 'one error string');
assert_true(is_string($r['snapshot'] ?? null) && is_file($r['snapshot']), 'the snapshot was still taken');
assert_contains(HOOK_PREFIX, log_since($offset), 'the failure is logged with the sessioneer-history-hook prefix');

echo "L5: a snapshot failure does not stop the import\n";
$dir = fresh('r8');
$G = uuid(209);
claude_fixture($G);
file_put_contents($dir . '/blocker', 'a file, not a directory');
putenv('HISTORY_SNAPSHOT_DIR=' . $dir . '/blocker/snaps');
$offset = log_offset();
$r = work($G);
assert_equal([true, CLAUDE_FIXTURE_ENTRIES, false, null], [$r['found'] ?? null, $r['imported'] ?? null, $r['more'] ?? null, array_key_exists('snapshot', $r) ? $r['snapshot'] : 'unset'], 'imported, snapshot null');
assert_true(is_array($r['errors'] ?? null) && count($r['errors']) === 1 && is_string($r['errors'][0]) && $r['errors'][0] !== '', 'one error string');
assert_equal(CLAUDE_FIXTURE_ENTRIES, cnt($G), 'the entries are in history');
assert_contains(HOOK_PREFIX, log_since($offset), 'the failure is logged with the sessioneer-history-hook prefix');

echo "L5: both failing gives two errors\n";
$dir = fresh('r9');
$H = uuid(210);
claude_fixture($H);
file_put_contents($dir . '/blocker', 'a file, not a directory');
putenv('HISTORY_SQLITE_FILE=' . $dir . '/blocker/history.sqlite');
putenv('HISTORY_SNAPSHOT_DIR=' . $dir . '/blocker/snaps');
SqliteDb::reset_connections_for_tests();
$r = work($H);
assert_equal([true, 0, null, 2], [$r['found'] ?? null, $r['imported'] ?? null, array_key_exists('snapshot', $r) ? $r['snapshot'] : 'unset', is_array($r['errors'] ?? null) ? count($r['errors']) : -1], 'found, nothing imported, no snapshot, two errors');

echo "L5: debug mode throws a RuntimeException after both parts ran\n";
putenv('SESSIONEER_DEBUG=1');
$dir = fresh('r10');
$D1 = uuid(211);
claude_fixture($D1);
file_put_contents($dir . '/blocker', 'a file, not a directory');
putenv('HISTORY_SNAPSHOT_DIR=' . $dir . '/blocker/snaps');
$cls = mk_throws('run', $D1);
assert_equal('RuntimeException', $cls, 'a snapshot failure throws RuntimeException');
assert_equal(CLAUDE_FIXTURE_ENTRIES, cnt($D1), 'the import had run before the throw');
$dir = fresh('r11');
$D2 = uuid(212);
claude_fixture($D2);
file_put_contents($dir . '/blocker', 'a file, not a directory');
putenv('HISTORY_SQLITE_FILE=' . $dir . '/blocker/history.sqlite');
SqliteDb::reset_connections_for_tests();
$cls = mk_throws('run', $D2);
assert_equal('RuntimeException', $cls, 'an import failure throws RuntimeException');
assert_equal(1, count(snap_files($D2)), 'the snapshot had been taken before the throw');
$dir = fresh('r12');
$D3 = uuid(213);
claude_fixture($D3);
$r = work($D3);
assert_equal([[], true, CLAUDE_FIXTURE_ENTRIES], [$r['errors'] ?? null, $r['found'] ?? null, $r['imported'] ?? null], 'debug mode without a failure does not throw');
putenv('SESSIONEER_DEBUG');

// ------------------------------------------------------------------ L6: the entry script

$entry = $REPO . '/host-agent/history_hook_import.php';
echo "L6: history_hook_import.php, static\n";
assert_true(is_file($entry), 'history_hook_import.php exists');
$src = read_file($entry);
assert_contains('LifecycleMarker', $src, 'script: uses LifecycleMarker');
assert_true(str_contains($src, 'Throwable'), 'script: handles \\Throwable');
if (is_file($entry)) {
    $lint = proc_open([PHP_BINARY, '-l', $entry], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $lp);
    if (is_resource($lint)) {
        stream_get_contents($lp[1]);
        stream_get_contents($lp[2]);
        assert_equal(0, proc_close($lint), 'script: php -l is clean');
    }
}

echo "L6: history_hook_import.php <id> imports and snapshots\n";
fresh('e1');
$E = uuid(301);
claude_fixture($E);
$r = child($entry, [$E], '');
SqliteDb::reset_connections_for_tests();
assert_equal([0, ''], [$r['exit'], $r['stdout']], 'exit 0, nothing on stdout');
assert_equal(CLAUDE_FIXTURE_ENTRIES, cnt($E), 'the conversation is in history');
assert_equal(1, count(snap_files($E)), 'and snapshotted');
$r = child($entry, [$E], '');
assert_equal([0, ''], [$r['exit'], $r['stdout']], 'a repeat run: exit 0, silent');
assert_equal([CLAUDE_FIXTURE_ENTRIES, 1], [cnt($E), count(snap_files($E))], 'a repeat run duplicates nothing');

echo "L6: history_hook_import.php for an unknown conversation\n";
$r = child($entry, [uuid(302)], '');
assert_equal([0, ''], [$r['exit'], $r['stdout']], 'exit 0, nothing on stdout');
assert_equal(0, cnt(uuid(302)), 'nothing was written');

echo "L6: history_hook_import.php with a missing or invalid argument\n";
$r = child($entry, [], '');
assert_equal([0, ''], [$r['exit'], $r['stdout']], 'no argument: exit 0, nothing on stdout');
assert_true(trim($r['stderr']) !== '' && count(lines($r['stderr'])) === 1, 'no argument: one line on stderr');
foreach (['not-a-uuid', '', $E . ';id', '../x'] as $bad) {
    $r = child($entry, [$bad], '');
    assert_equal([0, ''], [$r['exit'], $r['stdout']], 'invalid argument ' . json_encode($bad) . ': exit 0, nothing on stdout');
    assert_true(trim($r['stderr']) !== '', 'invalid argument ' . json_encode($bad) . ': a line on stderr');
}

echo "L6: history_hook_import.php failures\n";
$dir = fresh('e2');
$E2 = uuid(303);
claude_fixture($E2);
file_put_contents($dir . '/blocker', 'a file, not a directory');
$bad = ['HISTORY_SQLITE_FILE' => $dir . '/blocker/history.sqlite'];
$r = child($entry, [$E2], '', $bad);
assert_equal([0, ''], [$r['exit'], $r['stdout']], 'a failing import: exit 0, nothing on stdout');
assert_true(str_contains($r['stderr'], HOOK_PREFIX), 'a failing import: logged with the sessioneer-history-hook prefix');
assert_equal(1, count(snap_files($E2)), 'a failing import: the snapshot still happened');
$r = child($entry, [$E2], '', $bad + ['SESSIONEER_DEBUG' => '1']);
assert_equal([1, ''], [$r['exit'], $r['stdout']], 'with SESSIONEER_DEBUG a failure exits 1, still silent on stdout');

// ------------------------------------------------------------------ L7: unit template and install.sh

$unitFile = $REPO . '/host-agent/systemd/sessioneer-history-hook@.service';
$install = $REPO . '/host-agent/install.sh';

echo "L7: unit template\n";
assert_true(is_file($unitFile), 'sessioneer-history-hook@.service exists');
$svc = read_file($unitFile);
assert_true(preg_match('/^\[Unit\]/m', $svc) === 1 && preg_match('/^\[Service\]/m', $svc) === 1, 'unit: has [Unit] and [Service]');
assert_true(preg_match('/^Type=oneshot\s*$/m', $svc) === 1, 'unit: Type=oneshot');
assert_true(preg_match('/^EnvironmentFile=-@REPO_ROOT@\/host-agent\/\.env\s*$/m', $svc) === 1, 'unit: optional .env through the install placeholder');
assert_true(preg_match('/^ExecStart=@PHP_BIN@ @REPO_ROOT@\/host-agent\/history_hook_import\.php %i\s*$/m', $svc) === 1, 'unit: ExecStart runs history_hook_import.php with the instance id');
assert_true(preg_match('/^TimeoutStartSec=\S+/m', $svc) === 1, 'unit: has a TimeoutStartSec= line');
assert_true(preg_match('/^Description=\S/m', $svc) === 1, 'unit: has a description');

echo "L7: install.sh, static\n";
$sh = read_file($install);
assert_true(preg_match('/^render_unit sessioneer-history-hook@\.service\s*$/m', $sh) === 1, 'install: renders the template with render_unit');
$executed = array_filter(explode("\n", $sh), static fn (string $l): bool => str_contains($l, 'sessioneer-history-hook')
    && preg_match('/\b(enable|start|restart|stop)\b/', $l) === 1 && preg_match('/^\s*(echo|#)/', $l) !== 1);
assert_equal([], array_values($executed), 'install: no executed line enables or starts the hook unit');
$at = strpos($sh, 'render_unit sessioneer-history-hook@.service');
assert_true($at !== false && strpos($sh, 'systemctl --user daemon-reload', $at) !== false, 'install: a daemon-reload follows the new unit');
$syntax = proc_open(['bash', '-n', $install], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $p);
if (is_resource($syntax)) {
    stream_get_contents($p[1]);
    $syntaxErr = (string) stream_get_contents($p[2]);
    assert_equal(0, proc_close($syntax), 'install: bash -n is clean' . ($syntaxErr !== '' ? " ({$syntaxErr})" : ''));
}

echo "L7: install.sh, run in a sandbox\n";
$sandbox = $ROOT . '/install-sandbox';
foreach (['repo/vendor', 'fakebin', 'home', 'run'] as $d) {
    mkdir($sandbox . '/' . $d, 0700, true);
}
exec('tar -C ' . escapeshellarg($REPO) . ' --exclude=host-agent/state --exclude=host-agent/.env -cf - host-agent | tar -C ' . escapeshellarg($sandbox . '/repo') . ' -xf -');
file_put_contents($sandbox . '/repo/host-agent/.env', "CLAUDE_BIN=/nonexistent/claude\n");
$fakeBin = "#!/bin/sh\necho \"$(basename \"$0\") $*\" >> " . $sandbox . "/calls.log\nexit 0\n";
foreach (['systemctl', 'loginctl'] as $bin) {
    file_put_contents($sandbox . '/fakebin/' . $bin, $fakeBin);
    chmod($sandbox . '/fakebin/' . $bin, 0755);
}
touch($sandbox . '/run/sessioneer-agent.sock');
$installEnv = ['PATH' => $sandbox . '/fakebin:/usr/bin:/bin', 'HOME' => $sandbox . '/home', 'XDG_RUNTIME_DIR' => $sandbox . '/run', 'XDG_CONFIG_HOME' => $sandbox . '/home/.config'];
$proc = proc_open(['timeout', '60', 'bash', $sandbox . '/repo/host-agent/install.sh'], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $sandbox, $installEnv);
$iErr = '';
$iCode = -1;
if (is_resource($proc)) {
    stream_get_contents($pipes[1]);
    $iErr = (string) stream_get_contents($pipes[2]);
    $iCode = proc_close($proc);
}
$calls = read_file($sandbox . '/calls.log');
$rendered = read_file($sandbox . '/home/.config/systemd/user/sessioneer-history-hook@.service');
assert_equal(0, $iCode, 'install: exit 0' . ($iCode !== 0 ? " ({$iErr})" : ''));
assert_true($calls !== '' || $iCode === 0, 'precondition: the fake systemctl was reachable');
assert_true($rendered !== '', 'install: the hook unit is installed in the unit dir');
assert_true($rendered !== '' && !str_contains($rendered, '@REPO_ROOT@') && !str_contains($rendered, '@PHP_BIN@'), 'install: the placeholders are rendered');
assert_contains($sandbox . '/repo/host-agent/history_hook_import.php %i', $rendered, 'install: the rendered ExecStart names the installed script and %i');
assert_true(!str_contains($calls, 'sessioneer-history-hook'), 'install: systemctl is never called for the hook unit (not started, not enabled)');

test_exit();
