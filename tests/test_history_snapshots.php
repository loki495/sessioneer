<?php

declare(strict_types=1);

/**
 * Transcript snapshots ahead of Claude Code's cleanupPeriodDays deletion (history store step 11).
 *
 * Groups:
 *  - S1 Config: history_snapshot_dir(), history_snapshot_margin_days(), claude_managed_settings_path();
 *    the .env.testing keys, the run.sh guard and the .env.example lines (static).
 *  - S2 TranscriptSnapshots: snapshot() path, hash, modes, atomic write, dedupe, prefix supersede,
 *    rewritten and truncated transcripts kept, other conversations untouched, invalid ids and
 *    missing/unreadable sources throw and write nothing; list() shape and order.
 *  - S3 ClaudeCleanupPolicy::effective(): default, user, managed beats user, each invalid value,
 *    unparseable files, per-profile settings files.
 *  - S4 TranscriptSnapshotSweep::run(): exactly the files past days - margin (injected clock and
 *    touch() mtimes), boundaries, non-UUID and nested files skipped, repeat runs, symlinked
 *    duplicates once, failures isolated and logged, debug throws after the pass.
 *  - S6 cleanup_check() outputs and the health-box entries per Claude profile.
 *  - S5 the entry script as a child php (stdout, stderr summary, silence, crash line, exit codes),
 *    the service and timer units, install.sh (static and a sandbox run with fake systemctl).
 *
 * Everything lives under one temp root: HOME_ROOT, settings files, the managed settings file,
 * snapshot dirs and sidecars. No tmux, no real systemd, no network, no real ~/.claude or /etc.
 * Written before the implementation: a missing class or file fails its checks instead of
 * stopping the file.
 */

require __DIR__ . '/lib/session_state.php';

use HostAgent\Services\Config;

const SNAPS = 'HostAgent\\History\\TranscriptSnapshots';
const POLICY = 'HostAgent\\History\\ClaudeCleanupPolicy';
const SWEEP = 'HostAgent\\History\\TranscriptSnapshotSweep';
const PREFIX = 'sessioneer-history-snapshot: ';
const DAY = 86400;
const NOW = 2_000_000_000;

foreach (['SESSIONEER_DEBUG', 'HISTORY_SNAPSHOT_MARGIN_DAYS', 'HISTORY_SNAPSHOT_DIR', 'CLAUDE_MANAGED_SETTINGS_FILE'] as $unset) {
    putenv($unset);
}

$REPO = dirname(__DIR__);
$ROOT0 = state_env('history-snapshots');
$ROOT = (string) realpath($ROOT0);
if ($ROOT === '' || !str_starts_with($ROOT, (string) realpath(sys_get_temp_dir()) . '/')) {
    fwrite(STDERR, "test_history_snapshots.php: the temp root is not under the temp dir; refusing to run\n");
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
    'TMUX_SOCKET' => $ROOT . '/tmux/socket',
    'OPENCODE_DB_PATH' => $ROOT . '/no-opencode.db',
    'OPENCODE_AUTH_PATH' => $ROOT . '/no-auth.json',
    'CLAUDE_HEADLESS_SOCKET' => $ROOT . '/no-manager.sock',
    'CODEX_BRIDGE_SOCKET' => $ROOT . '/no-codex.sock',
    'CLAUDE_HEADLESS_UNIT_NAME' => 'sessioneer-test-fake-claude-headless.service',
    'PUSH_TIMER_UNIT_NAME' => 'sessioneer-test-fake-push-timer.timer',
    'CLAUDE_BIN' => '/nonexistent/claude',
    'SESSION_FLOW_THRESHOLDS' => $ROOT . '/none.conf',
    'HISTORY_SNAPSHOT_DIR' => $ROOT . '/sidecars/snapshots',
    'CLAUDE_MANAGED_SETTINGS_FILE' => $ROOT . '/managed.json',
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

function has(string $class, string $method): bool
{
    return class_exists($class) && method_exists($class, $method);
}

/** A static call guarded against a missing class/method and any throw. */
function call(string $class, string $method, mixed ...$args): mixed
{
    if (!has($class, $method)) {
        return ['<error>' => "{$class}::{$method} does not exist"];
    }

    return guarded(static fn () => call_user_func_array([$class, $method], $args));
}

function ksorted(mixed $a): mixed
{
    if (is_array($a)) {
        ksort($a);
    }

    return $a;
}

function snap(string $agent, string $conv, string $path): mixed
{
    return ksorted(call(SNAPS, 'snapshot', $agent, $conv, $path));
}

function snap_list(string $agent, string $conv): mixed
{
    return call(SNAPS, 'list', $agent, $conv);
}

function policy(?string $profile): mixed
{
    return ksorted(call(POLICY, 'effective', $profile));
}

/** @param list<string> $invalid */
function pol(int $days, string $source, ?string $path, array $invalid = []): array
{
    return ksorted(['days' => $days, 'source' => $source, 'path' => $path, 'invalid' => $invalid]);
}

function sweep(?int $now = NOW): mixed
{
    return ksorted(call(SWEEP, 'run', $now));
}

/** @param array<string, string> $errors */
function swept(int $profiles, int $scanned, int $atRisk, int $created, int $unchanged, array $errors = []): array
{
    return ksorted(['profiles' => $profiles, 'scanned' => $scanned, 'at_risk' => $atRisk, 'created' => $created, 'unchanged' => $unchanged, 'skipped_cleaned' => 0, 'errors' => $errors]);
}

/** Aborts the file when anything the code under test writes or reads points outside the temp root. */
function assert_isolated(): void
{
    $root = $GLOBALS['ROOT'];
    $bad = false;
    foreach (['HOME_ROOT', 'SIDECAR_DIR', 'HISTORY_SNAPSHOT_DIR', 'CLAUDE_MANAGED_SETTINGS_FILE', 'SESSIONS_SQLITE_FILE', 'PUSH_SQLITE_FILE', 'LEDGER_SQLITE_FILE', 'HISTORY_SQLITE_FILE'] as $key) {
        $bad = $bad || !str_starts_with((string) getenv($key), $root . '/');
    }
    foreach (['history_snapshot_dir', 'claude_managed_settings_path'] as $m) {
        if (method_exists(Config::class, $m)) {
            $bad = $bad || !str_starts_with((string) Config::$m(), $root . '/');
        }
    }
    foreach (Config::claude_profiles_to_scan() as $profile) {
        $bad = $bad || !str_starts_with(Config::claude_config_dir($profile), $root . '/');
    }
    if ($bad) {
        fwrite(STDERR, "test_history_snapshots.php: a path points outside {$root}; refusing to run\n");
        exit(1);
    }
}

/** @param array<string, string> $profiles profile name => config dir */
function set_profiles(array $profiles): void
{
    $map = [];
    foreach ($profiles as $name => $dir) {
        $map[$name] = ['config_dir' => $dir, 'bin' => null];
    }
    (new ReflectionProperty(Config::class, 'agentsConfig'))->setValue(null, $map === [] ? [] : ['claude' => ['profiles' => $map]]);
}

/**
 * A fresh sub-directory with its own HOME_ROOT, snapshot dir (not created) and managed settings
 * path (not created). $profiles: extra profile name => config dir relative to that HOME_ROOT.
 *
 * @param array<string, string> $profiles
 */
function scenario(string $label, array $profiles = []): string
{
    $dir = $GLOBALS['ROOT'] . '/' . $label;
    mkdir($dir . '/home', 0700, true);
    putenv('HOME_ROOT=' . $dir . '/home');
    putenv('HISTORY_SNAPSHOT_DIR=' . $dir . '/snapshots');
    putenv('CLAUDE_MANAGED_SETTINGS_FILE=' . $dir . '/managed-settings.json');
    set_profiles(array_map(static fn (string $rel): string => $dir . '/home/' . $rel, $profiles));
    assert_isolated();

    return $dir;
}

function snapdir(): string
{
    return (string) getenv('HISTORY_SNAPSHOT_DIR');
}

function uuid(int $n): string
{
    return sprintf('%08x-1111-4222-8333-%012x', $n, $n);
}

/** Writes a file (creating its directory) and sets its mtime. */
function place(string $path, string $content, int $mtime = NOW): string
{
    if (!is_dir(dirname($path))) {
        mkdir(dirname($path), 0700, true);
    }
    file_put_contents($path, $content);
    touch($path, $mtime);

    return $path;
}

/** A transcript path: <config dir>/projects/<project>/<name>. */
function tpath(?string $profile, string $name, string $project = '-home-user-proj'): string
{
    return Config::claude_config_dir($profile) . '/projects/' . $project . '/' . $name;
}

function settings(string $path, mixed $content): void
{
    if (!is_dir(dirname($path))) {
        mkdir(dirname($path), 0700, true);
    }
    file_put_contents($path, is_string($content) ? $content : json_encode($content));
}

/** @return list<string> basenames of the snapshot files of one conversation, sorted */
function snap_files(string $agent, string $conv): array
{
    $files = array_map('basename', glob(snapdir() . '/' . $agent . '/' . $conv . '/*') ?: []);
    sort($files);

    return $files;
}

/** @return list<string> conversation dirs that have snapshots, sorted */
function snap_convs(string $agent = 'claude'): array
{
    $dirs = array_map('basename', glob(snapdir() . '/' . $agent . '/*', GLOB_ONLYDIR) ?: []);
    sort($dirs);

    return $dirs;
}

function expected_path(string $agent, string $conv, string $content): string
{
    return snapdir() . '/' . $agent . '/' . $conv . '/' . hash('sha256', $content) . '.jsonl';
}

function mode(string $path): string
{
    clearstatcache();

    return file_exists($path) ? sprintf('%04o', fileperms($path) & 0777) : '<missing>';
}

function log_offset(): int
{
    clearstatcache();

    return is_file($GLOBALS['ERROR_LOG']) ? (int) filesize($GLOBALS['ERROR_LOG']) : 0;
}

/** @return list<string> */
function prefixed_log_lines_since(int $offset): array
{
    clearstatcache();
    $text = is_file($GLOBALS['ERROR_LOG']) ? (string) file_get_contents($GLOBALS['ERROR_LOG'], false, null, $offset) : '';
    $out = [];
    foreach (lines($text) as $l) {
        $at = strpos($l, PREFIX);
        if ($at !== false) {
            $out[] = substr($l, $at);
        }
    }

    return $out;
}

/** @return list<string> non-empty trimmed lines */
function lines(string $text): array
{
    return array_values(array_filter(array_map('trim', explode("\n", $text)), static fn (string $l): bool => $l !== ''));
}

function read_file(string $f): string
{
    return is_file($f) ? (string) file_get_contents($f) : '';
}

/** chmod 000 and report whether this process really cannot read it (false when running as root). */
function make_unreadable(string $path): bool
{
    chmod($path, 0000);
    clearstatcache();

    return !is_readable($path) && @file_get_contents($path) === false;
}

assert_isolated();

// ------------------------------------------------------------------ S1: Config

echo "S1: Config::history_snapshot_dir()\n";
if (method_exists(Config::class, 'history_snapshot_dir')) {
    putenv('HISTORY_SNAPSHOT_DIR');
    assert_equal(Config::sessioneer_repo_root() . '/host-agent/state/snapshots', guarded(static fn () => Config::history_snapshot_dir()), 'unset: <repo>/host-agent/state/snapshots');
    putenv('HISTORY_SNAPSHOT_DIR=' . $ROOT . '/cfg-snaps');
    assert_equal($ROOT . '/cfg-snaps', guarded(static fn () => Config::history_snapshot_dir()), 'HISTORY_SNAPSHOT_DIR is used as given');
    putenv('HISTORY_SNAPSHOT_DIR=' . $ROOT . '/sidecars/snapshots');
} else {
    assert_true(false, 'Config::history_snapshot_dir() exists');
    putenv('HISTORY_SNAPSHOT_DIR=' . $ROOT . '/sidecars/snapshots');
}

echo "S1: Config::history_snapshot_margin_days()\n";
if (method_exists(Config::class, 'history_snapshot_margin_days')) {
    $margin = static fn () => guarded(static fn () => Config::history_snapshot_margin_days());
    putenv('HISTORY_SNAPSHOT_MARGIN_DAYS');
    assert_equal(7, $margin(), 'unset: default 7');
    foreach (['0' => 0, '1' => 1, '3' => 3, '7' => 7, '29' => 29, '365' => 365] as $raw => $want) {
        putenv("HISTORY_SNAPSHOT_MARGIN_DAYS={$raw}");
        assert_equal($want, $margin(), "'{$raw}' is used as {$want}");
    }
    foreach (['', '-1', '-7', 'abc', '2.5', '5d', '1e2'] as $raw) {
        putenv("HISTORY_SNAPSHOT_MARGIN_DAYS={$raw}");
        assert_equal(7, $margin(), "'{$raw}' falls back to 7");
    }
    putenv('HISTORY_SNAPSHOT_MARGIN_DAYS');
} else {
    assert_true(false, 'Config::history_snapshot_margin_days() exists');
}

echo "S1: Config::claude_managed_settings_path()\n";
if (method_exists(Config::class, 'claude_managed_settings_path')) {
    putenv('CLAUDE_MANAGED_SETTINGS_FILE');
    assert_equal('/etc/claude-code/managed-settings.json', guarded(static fn () => Config::claude_managed_settings_path()), 'unset: /etc/claude-code/managed-settings.json');
    putenv('CLAUDE_MANAGED_SETTINGS_FILE=' . $ROOT . '/managed.json');
    assert_equal($ROOT . '/managed.json', guarded(static fn () => Config::claude_managed_settings_path()), 'CLAUDE_MANAGED_SETTINGS_FILE is used as given');
} else {
    assert_true(false, 'Config::claude_managed_settings_path() exists');
    putenv('CLAUDE_MANAGED_SETTINGS_FILE=' . $ROOT . '/managed.json');
}
assert_isolated();

echo "S1: tests/.env.testing, tests/run.sh, host-agent/.env.example\n";
$envTesting = read_file($REPO . '/tests/.env.testing');
assert_true(preg_match('/^HISTORY_SNAPSHOT_DIR=\S/m', $envTesting) === 1, '.env.testing sets HISTORY_SNAPSHOT_DIR');
assert_true(preg_match('/^CLAUDE_MANAGED_SETTINGS_FILE=\S/m', $envTesting) === 1, '.env.testing sets CLAUDE_MANAGED_SETTINGS_FILE');
// Source the file the way run.sh does (plain assignments) to see the values it resolves to.
$probe = proc_open(
    ['bash', '-c', 'SCRIPT_DIR="$1"; SESSIONEER_TEST_ID=snapshotprobe; . "$1/.env.testing"; printf "%s\n%s\n%s\n" "$SIDECAR_DIR" "${HISTORY_SNAPSHOT_DIR:-}" "${CLAUDE_MANAGED_SETTINGS_FILE:-}"', 'probe', $REPO . '/tests'],
    [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
    $pp,
    null,
    ['PATH' => '/usr/bin:/bin', 'HOME' => $ROOT . '/home']
);
$resolved = ['', '', ''];
if (is_resource($probe)) {
    $resolved = array_pad(explode("\n", (string) stream_get_contents($pp[1])), 3, '');
    stream_get_contents($pp[2]);
    proc_close($probe);
}
[$rSidecar, $rSnap, $rManaged] = $resolved;
assert_true($rSidecar !== '' && str_starts_with($rSnap, rtrim($rSidecar, '/') . '/'), ".env.testing: HISTORY_SNAPSHOT_DIR lies under SIDECAR_DIR (got '{$rSnap}' under '{$rSidecar}')");
assert_true($rManaged !== '' && !file_exists($rManaged), ".env.testing: CLAUDE_MANAGED_SETTINGS_FILE names a path that does not exist (got '{$rManaged}')");
assert_true($rManaged !== '/etc/claude-code/managed-settings.json', '.env.testing: CLAUDE_MANAGED_SETTINGS_FILE is not the real managed settings file');

$runSh = read_file($REPO . '/tests/run.sh');
assert_true(
    preg_match('/case\s+"\$\{HISTORY_SNAPSHOT_DIR(:-)?\}"\s+in\s+"\$SIDECAR_DIR"\/\*\)\s*;;\s*\*\)[^;]*?REFUSING TO RUN[^\n]*HISTORY_SNAPSHOT_DIR[^;]*?exit 1/s', $runSh) === 1,
    'run.sh: refuses to run unless HISTORY_SNAPSHOT_DIR lies under SIDECAR_DIR (same case guard as HISTORY_SQLITE_FILE)'
);
$guardAt = strpos($runSh, 'HISTORY_SNAPSHOT_DIR');
$firstTest = strpos($runSh, '"$SCRIPT_DIR"/test_');
assert_true($guardAt !== false && ($firstTest === false || $guardAt < $firstTest), 'run.sh: the guard comes before any test file runs');

$envExample = read_file($REPO . '/host-agent/.env.example');
foreach (['HISTORY_SNAPSHOT_DIR', 'HISTORY_SNAPSHOT_MARGIN_DAYS', 'CLAUDE_MANAGED_SETTINGS_FILE'] as $key) {
    assert_true(preg_match('/^#?[ \t]*' . $key . '=/m', $envExample) === 1, ".env.example documents {$key}");
}

// ------------------------------------------------------------------ S2: TranscriptSnapshots

echo "S2: class shape\n";
assert_true(has(SNAPS, 'snapshot') && has(SNAPS, 'list'), 'HostAgent\\History\\TranscriptSnapshots has snapshot() and list()');
if (has(SNAPS, 'snapshot') && has(SNAPS, 'list')) {
    $m = new ReflectionMethod(SNAPS, 'snapshot');
    assert_true($m->isStatic() && $m->isPublic(), 'snapshot() is public static');
    assert_equal(3, $m->getNumberOfRequiredParameters(), 'snapshot() takes agent, conversation id, path');
    $m = new ReflectionMethod(SNAPS, 'list');
    assert_true($m->isStatic() && $m->isPublic(), 'list() is public static');
    assert_equal(2, $m->getNumberOfRequiredParameters(), 'list() takes agent, conversation id');
}

echo "S2: a first snapshot\n";
$dir = scenario('snap');
$C1 = uuid(1);
$src = place($dir . '/src/' . $C1 . '.jsonl', "a\n");
assert_true(!is_dir(snapdir()), 'precondition: the snapshot dir does not exist yet');
$r = snap('claude', $C1, $src);
assert_equal(ksorted(['path' => expected_path('claude', $C1, "a\n"), 'sha256' => hash('sha256', "a\n"), 'created' => true, 'superseded' => 0]), $r, 'result: path <dir>/claude/<id>/<sha256>.jsonl, sha256 of the bytes, created, nothing superseded');
assert_equal("a\n", read_file(expected_path('claude', $C1, "a\n")), 'the snapshot holds exactly the source bytes');
assert_equal("a\n", read_file($src), 'the source is untouched');
assert_equal([hash('sha256', "a\n") . '.jsonl'], snap_files('claude', $C1), 'only the snapshot is in the conversation dir (no temp file left)');

echo "S2: modes 0700 / 0600 regardless of umask\n";
scenario('modes');
$old = umask(0);
$srcM = place($ROOT . '/modes/src.jsonl', "m\n");
$r = snap('claude', $C1, $srcM);
umask($old);
assert_equal(true, $r['created'] ?? null, 'precondition: created');
assert_equal('0700', mode(snapdir()), 'the snapshot dir is created 0700');
assert_equal('0700', mode(snapdir() . '/claude'), 'the agent dir is created 0700');
assert_equal('0700', mode(snapdir() . '/claude/' . $C1), 'the conversation dir is created 0700');
assert_equal('0600', mode(expected_path('claude', $C1, "m\n")), 'the snapshot file is 0600');

echo "S2: binary and large content is copied byte for byte\n";
scenario('binary');
$bytes = random_bytes(3 * 1024 * 1024) . "\0\0no trailing newline";
$srcB = place($ROOT . '/binary/src.jsonl', $bytes);
$r = snap('claude', $C1, $srcB);
assert_equal(hash('sha256', $bytes), $r['sha256'] ?? null, 'sha256 is of the exact bytes');
assert_true(read_file(expected_path('claude', $C1, $bytes)) === $bytes, 'the 3 MB snapshot equals the source byte for byte');

echo "S2: same bytes again: not written, mtime unchanged\n";
scenario('dedupe');
$C2 = uuid(2);
$srcD = place($ROOT . '/dedupe/src.jsonl', "same\n");
$first = snap('claude', $C2, $srcD);
$p = expected_path('claude', $C2, "same\n");
if (is_file($p)) {
    touch($p, 1_500_000_000);
}
clearstatcache();
$again = snap('claude', $C2, $srcD);
assert_equal(ksorted(['path' => $p, 'sha256' => hash('sha256', "same\n"), 'created' => false, 'superseded' => 0]), $again, 'repeat: created false, same path and hash, nothing superseded');
clearstatcache();
assert_equal(1_500_000_000, is_file($p) ? filemtime($p) : null, 'repeat: the existing snapshot was not rewritten (mtime unchanged)');
$srcD2 = place($ROOT . '/dedupe/elsewhere.jsonl', "same\n");
assert_equal(false, snap('claude', $C2, $srcD2)['created'] ?? null, 'the same bytes from another source path are not written again');
assert_equal([hash('sha256', "same\n") . '.jsonl'], snap_files('claude', $C2), 'still one snapshot');

echo "S2: prefix supersede, rewritten and truncated transcripts kept\n";
scenario('prefix');
$C3 = uuid(3);
$OTHER = uuid(4);
$srcP = $ROOT . '/prefix/src.jsonl';
$srcO = place($ROOT . '/prefix/other.jsonl', "a\n");
assert_equal(true, snap('claude', $OTHER, $srcO)['created'] ?? null, 'precondition: another conversation has a snapshot "a"');
assert_equal(true, snap('codex', $C3, $srcO)['created'] ?? null, 'precondition: another agent with the same conversation id has a snapshot "a"');
$h = static fn (string $c): string => hash('sha256', $c) . '.jsonl';
$sorted = static function (array $names): array {
    sort($names);

    return $names;
};

place($srcP, "a\n");
assert_equal(0, snap('claude', $C3, $srcP)['superseded'] ?? null, '"a": nothing to supersede');
place($srcP, "a\nb\n");
$r = snap('claude', $C3, $srcP);
assert_equal([true, 1], [$r['created'] ?? null, $r['superseded'] ?? null], '"a b": created, supersedes "a" (an exact prefix)');
assert_equal([$h("a\nb\n")], snap_files('claude', $C3), '"a" is deleted');
place($srcP, "x\n");
$r = snap('claude', $C3, $srcP);
assert_equal([true, 0], [$r['created'] ?? null, $r['superseded'] ?? null], 'rewritten "x": created, supersedes nothing');
assert_equal($sorted([$h("a\nb\n"), $h("x\n")]), snap_files('claude', $C3), 'the rewritten transcript keeps the older snapshot');
place($srcP, "x\ny\n");
$r = snap('claude', $C3, $srcP);
assert_equal([true, 1], [$r['created'] ?? null, $r['superseded'] ?? null], '"x y": supersedes "x" only');
assert_equal($sorted([$h("a\nb\n"), $h("x\ny\n")]), snap_files('claude', $C3), '"a b" stays, "x" is gone');
place($srcP, "a\n");
$r = snap('claude', $C3, $srcP);
assert_equal([true, 0], [$r['created'] ?? null, $r['superseded'] ?? null], 'truncated "a": created, the longer "a b" is not its prefix and stays');
assert_equal($sorted([$h("a\nb\n"), $h("x\ny\n"), $h("a\n")]), snap_files('claude', $C3), 'three snapshots');
place($srcP, "a\nb\nc\n");
$r = snap('claude', $C3, $srcP);
assert_equal([true, 2], [$r['created'] ?? null, $r['superseded'] ?? null], '"a b c": supersedes both "a" and "a b"');
assert_equal($sorted([$h("x\ny\n"), $h("a\nb\nc\n")]), snap_files('claude', $C3), '"x y" and "a b c" remain');
assert_equal([$h("a\n")], snap_files('claude', $OTHER), 'the other conversation\'s "a" is never touched');
assert_equal([$h("a\n")], snap_files('codex', $C3), 'the other agent\'s "a" for the same id is never touched');
assert_true(array_reduce(snap_files('claude', $C3), static fn (bool $c, string $f): bool => $c && preg_match('/^[0-9a-f]{64}\.jsonl$/', $f) === 1, true), 'no temp files are left in the conversation dir');

echo "S2: valid id boundaries\n";
scenario('valid-ids');
$srcV = place($ROOT . '/valid-ids/src.jsonl', "v\n");
foreach ([
    ['a', 'A'],
    ['a' . str_repeat('b', 31), str_repeat('z', 128)],
    ['claude_x-1', 'ses_ABC-1_x'],
    ['codex', '0199a2b3-1111-7222-8333-000000000001'],
] as [$agent, $conv]) {
    $r = snap($agent, $conv, $srcV);
    assert_equal(true, $r['created'] ?? null, "agent '" . (strlen($agent) > 12 ? strlen($agent) . ' chars' : $agent) . "', id '" . (strlen($conv) > 40 ? strlen($conv) . ' chars' : $conv) . "' is accepted");
    assert_true(is_file(expected_path($agent, $conv, "v\n")), '  and written under <dir>/<agent>/<id>/');
}

echo "S2: invalid ids throw InvalidArgumentException and write nothing\n";
scenario('invalid-ids');
$srcI = place($ROOT . '/invalid-ids/src.jsonl', "i\n");
foreach (['', 'Claude', '1claude', '-x', '_x', 'a' . str_repeat('b', 32), 'cla ude', 'cla/ude', '../x', 'claude.x', 'cläude'] as $agent) {
    assert_equal('InvalidArgumentException', has(SNAPS, 'snapshot') ? thrown_class(static fn () => call_user_func([SNAPS, 'snapshot'], $agent, $C1, $srcI)) : '<missing>', 'agent ' . json_encode(strlen($agent) > 20 ? strlen($agent) . ' chars' : $agent) . ' is rejected');
}
foreach (['', str_repeat('z', 129), '../etc', 'a/b', 'a.b', 'a b', '.', '..', 'x:y'] as $conv) {
    assert_equal('InvalidArgumentException', has(SNAPS, 'snapshot') ? thrown_class(static fn () => call_user_func([SNAPS, 'snapshot'], 'claude', $conv, $srcI)) : '<missing>', 'conversation id ' . json_encode(strlen($conv) > 20 ? strlen($conv) . ' chars' : $conv) . ' is rejected');
}
assert_true(!file_exists(snapdir()), 'no snapshot dir was created by a rejected call');

echo "S2: a missing or unreadable source throws RuntimeException and writes nothing\n";
scenario('missing-src');
assert_equal('RuntimeException', has(SNAPS, 'snapshot') ? thrown_class(static fn () => call_user_func([SNAPS, 'snapshot'], 'claude', $C1, $ROOT . '/missing-src/nope.jsonl')) : '<missing>', 'a missing source throws RuntimeException');
assert_true(!file_exists(snapdir()), 'a missing source creates no directory');
$srcU = place($ROOT . '/missing-src/locked.jsonl', "secret\n");
if (make_unreadable($srcU)) {
    assert_equal('RuntimeException', has(SNAPS, 'snapshot') ? thrown_class(static fn () => call_user_func([SNAPS, 'snapshot'], 'claude', $C1, $srcU)) : '<missing>', 'an unreadable (mode 000) source throws RuntimeException');
    assert_true(!file_exists(snapdir()), 'an unreadable source creates no directory');
} else {
    echo "  SKIP: running as root, a mode 000 file is still readable\n";
}
chmod($srcU, 0600);
// With the conversation dir already present, a failed source leaves it as it was.
$okSrc = place($ROOT . '/missing-src/ok.jsonl', "ok\n");
snap('claude', $C1, $okSrc);
$before = snap_files('claude', $C1);
guarded(static fn () => call_user_func([SNAPS, 'snapshot'], 'claude', $C1, $ROOT . '/missing-src/gone.jsonl'));
assert_equal($before, snap_files('claude', $C1), 'a missing source next to existing snapshots writes and removes nothing');

echo "S2: list()\n";
scenario('list');
$L = uuid(5);
assert_equal([], snap_list('claude', $L), 'no snapshot dir at all: []');
$paths = [];
foreach (['p' => 1_000_000_000, 'q' => 1_000_003_000, 'r' => 1_000_002_000] as $c => $mtime) {
    $s = place($ROOT . "/list/{$c}.jsonl", str_repeat($c, 10) . "\n");
    $paths[$c] = snap('claude', $L, $s)['path'] ?? null;
    if (is_string($paths[$c])) {
        touch($paths[$c], $mtime);
    }
}
place($ROOT . '/list/other.jsonl', "other\n");
snap('claude', uuid(6), $ROOT . '/list/other.jsonl');
clearstatcache();
$entry = static fn (string $c, int $mtime): array => ksorted(['path' => expected_path('claude', $L, str_repeat($c, 10) . "\n"), 'sha256' => hash('sha256', str_repeat($c, 10) . "\n"), 'size' => 11, 'mtime' => $mtime]);
$listed = snap_list('claude', $L);
assert_equal(
    [$entry('q', 1_000_003_000), $entry('r', 1_000_002_000), $entry('p', 1_000_000_000)],
    is_array($listed) && !isset($listed['<error>']) ? array_map('ksorted', $listed) : $listed,
    'three entries {path, sha256, size, mtime}, newest mtime first, only this conversation'
);
assert_true(is_array($listed) && array_is_list($listed), 'list() returns a list');
assert_equal([], snap_list('claude', uuid(7)), 'a conversation with no snapshots: []');
assert_equal([], snap_list('codex', $L), 'the same id under another agent: []');

// ------------------------------------------------------------------ S3: ClaudeCleanupPolicy

echo "S3: ClaudeCleanupPolicy::effective()\n";
assert_true(has(POLICY, 'effective'), 'HostAgent\\History\\ClaudeCleanupPolicy::effective exists');
$dir = scenario('policy', ['work' => '.claude-work']);
$managed = $dir . '/managed-settings.json';
$user = Config::claude_settings_path(null);
$work = Config::claude_settings_path('work');
assert_true($user === $dir . '/home/.claude/settings.json' && $work === $dir . '/home/.claude-work/settings.json', 'precondition: per-profile settings paths under the scenario HOME_ROOT');
$reset = static function () use ($managed, $user, $work): void {
    foreach ([$managed, $user, $work] as $f) {
        @unlink($f);
    }
};

assert_equal(pol(30, 'default', null), policy(null), 'no settings file at all: 30 days, default, path null');
settings($user, ['theme' => 'dark', 'env' => ['X' => '1']]);
assert_equal(pol(30, 'default', null), policy(null), 'a settings file without the key: default');
settings($user, ['cleanupPeriodDays' => 14]);
assert_equal(pol(14, 'user', $user), policy(null), 'user settings 14: 14 days, source user, its path');
settings($user, ['cleanupPeriodDays' => 1]);
assert_equal(pol(1, 'user', $user), policy(null), 'user settings 1 (the minimum) is valid');
settings($user, ['cleanupPeriodDays' => 36500]);
assert_equal(pol(36500, 'user', $user), policy(null), 'a large value is valid');
settings($user, ['cleanupPeriodDays' => 14]);
settings($managed, ['cleanupPeriodDays' => 5]);
assert_equal(pol(5, 'managed', $managed), policy(null), 'managed 5 beats user 14');
settings($managed, ['cleanupPeriodDays' => 60]);
assert_equal(pol(60, 'managed', $managed), policy(null), 'managed wins even when it is longer');
settings($managed, ['cleanupPeriodDays' => 0]);
assert_equal(pol(14, 'user', $user, [$managed . ': 0']), policy(null), 'managed 0 is invalid and listed; user 14 wins');
settings($managed, '{"cleanupPeriodDays": 3');
assert_equal(pol(14, 'user', $user), policy(null), 'unparseable managed settings are ignored, not listed');
settings($managed, ['cleanupPeriodDays' => 5]);
settings($user, ['cleanupPeriodDays' => 0]);
$r = policy(null);
assert_equal([5, 'managed', $managed], [$r['days'] ?? null, $r['source'] ?? null, $r['path'] ?? null], 'managed 5 wins over an invalid user value');

$reset();
foreach ([[0, '0'], [-1, '-1'], ['30', '"30"'], [1.5, '1.5'], [null, 'null'], [true, 'true']] as [$value, $json]) {
    settings($user, ['cleanupPeriodDays' => $value]);
    assert_equal(pol(30, 'default', null, [$user . ': ' . $json]), policy(null), "user {$json}: invalid, listed as \"<path>: {$json}\", default 30");
}
settings($managed, ['cleanupPeriodDays' => '30']);
settings($user, ['cleanupPeriodDays' => null]);
assert_equal(pol(30, 'default', null, [$managed . ': "30"', $user . ': null']), policy(null), 'both invalid: both listed, managed first, default 30');
$reset();
settings($user, 'not json at all');
assert_equal(pol(30, 'default', null), policy(null), 'unparseable user settings: default, nothing listed');

echo "S3: per-profile settings files\n";
$reset();
settings($user, ['cleanupPeriodDays' => 14]);
settings($work, ['cleanupPeriodDays' => 9]);
assert_equal(pol(14, 'user', $user), policy(null), 'the default profile reads <home>/.claude/settings.json');
assert_equal(pol(9, 'user', $work), policy('work'), "profile 'work' reads its own config dir's settings.json");
@unlink($work);
assert_equal(pol(30, 'default', null), policy('work'), "profile 'work' with no settings does not fall back to the default account's file");
settings($work, ['cleanupPeriodDays' => -3]);
assert_equal(pol(30, 'default', null, [$work . ': -3']), policy('work'), "profile 'work' lists its own invalid value");
settings($managed, ['cleanupPeriodDays' => 2]);
assert_equal(pol(2, 'managed', $managed), policy('work'), 'managed settings apply to the work profile too');
assert_equal(pol(2, 'managed', $managed), policy(null), 'and to the default profile');
$reset();

// ------------------------------------------------------------------ S4: TranscriptSnapshotSweep::run()

echo "S4: run() exists\n";
assert_true(has(SWEEP, 'run'), 'HostAgent\\History\\TranscriptSnapshotSweep::run exists');
if (has(SWEEP, 'run')) {
    $m = new ReflectionMethod(SWEEP, 'run');
    assert_true($m->isStatic() && $m->isPublic() && $m->getNumberOfRequiredParameters() === 0, 'run() is public static with an optional clock');
}

echo "S4: exactly the files past days - margin are snapshotted\n";
$dir = scenario('sweep', ['work' => '.claude-work']);
settings(Config::claude_settings_path('work'), ['cleanupPeriodDays' => 10]);
$U = [];
for ($i = 1; $i <= 7; $i++) {
    $U[$i] = uuid(100 + $i);
}
$W1 = uuid(201);
$W2 = uuid(202);
$NOTE = uuid(301);
$files = [
    'old' => place(tpath(null, $U[1] . '.jsonl'), "u1\n", NOW - 40 * DAY),
    'edge' => place(tpath(null, $U[2] . '.jsonl'), "u2\n", NOW - 23 * DAY),
    'edge+1' => place(tpath(null, $U[3] . '.jsonl'), "u3\n", NOW - 23 * DAY + 1),
    'new' => place(tpath(null, $U[4] . '.jsonl'), "u4\n", NOW - DAY),
    'other project' => place(tpath(null, $U[7] . '.jsonl', '-home-user-other'), "u7\n", NOW - 100 * DAY),
    'work old' => place(tpath('work', $W1 . '.jsonl'), "w1\n", NOW - 5 * DAY),
    'work new' => place(tpath('work', $W2 . '.jsonl'), "w2\n", NOW - 2 * DAY),
];
// Not scanned: not UUID-named, nested under a conversation dir, or directly in projects/.
place(tpath(null, 'notes.jsonl'), "n\n", NOW - 100 * DAY);
place(tpath(null, 'agent-abc123.jsonl'), "n\n", NOW - 100 * DAY);
place(tpath(null, $NOTE . '.txt'), "n\n", NOW - 100 * DAY);
place(tpath(null, $U[1] . '/subagents/agent-a1b2.jsonl'), "sub\n", NOW - 100 * DAY);
place(tpath(null, $U[1] . '/subagents/' . $U[5] . '.jsonl'), "sub\n", NOW - 100 * DAY);
place(Config::claude_config_dir(null) . '/projects/' . $U[6] . '.jsonl', "top\n", NOW - 100 * DAY);
$r = sweep();
assert_equal(swept(2, 7, 4, 4, 0), $r, 'two profiles, 7 UUID files scanned, 4 at risk (default 30-7=23 days, work 10-7=3 days), 4 created');
assert_equal([$U[1], $U[2], $U[7], $W1], array_values(array_intersect([$U[1], $U[2], $U[7], $W1], snap_convs())), 'snapshots: 40 days old, exactly 23 days old (<=), another project, work 5 days old');
$all = snap_convs();
$expectedConvs = [$U[1], $U[2], $U[7], $W1];
sort($expectedConvs);
assert_equal($expectedConvs, $all, 'nothing else: not 23 days minus a second, not new, not non-UUID, not nested, not directly in projects/');
assert_equal("u1\n", read_file(expected_path('claude', $U[1], "u1\n")), 'the snapshot is snapshot(\'claude\', <uuid>, path)');
assert_equal("w1\n", read_file(expected_path('claude', $W1, "w1\n")), 'the work profile file is snapshotted under its uuid');
assert_true(array_reduce($files, static fn (bool $c, string $f): bool => $c && is_file($f), true), 'no transcript is deleted (none is eligible yet)');

echo "S4: repeat runs\n";
assert_equal(swept(2, 7, 4, 0, 4), sweep(), 'a second run: 4 unchanged, nothing created');
file_put_contents($files['old'], "more\n", FILE_APPEND);
touch($files['old'], NOW - 40 * DAY);
assert_equal(swept(2, 7, 4, 1, 3), sweep(), 'after a transcript grows: 1 created, 3 unchanged');
assert_equal([hash('sha256', "u1\nmore\n") . '.jsonl'], snap_files('claude', $U[1]), 'the grown transcript\'s older snapshot was superseded');
touch($files['new'], NOW - 30 * DAY);
assert_equal(swept(2, 7, 5, 1, 4), sweep(), 'a file that ages past the threshold is picked up');
$withClock = sweep(NOW + 30 * DAY);
assert_equal(swept(2, 7, 7, 2, 5), $withClock, 'a later injected clock puts every scanned file at risk');

echo "S4: run() without a clock uses the current time\n";
scenario('sweep-now');
$N1 = uuid(401);
$N2 = uuid(402);
place(tpath(null, $N1 . '.jsonl'), "n1\n", time() - 40 * DAY);
place(tpath(null, $N2 . '.jsonl'), "n2\n", time() - 5 * DAY);
assert_equal(swept(1, 2, 1, 1, 0), sweep(null), 'one profile, the 40 day old file is at risk, the 5 day old one is not');

echo "S4: margin and policy feed the threshold\n";
scenario('sweep-margin');
$M = [uuid(501), uuid(502), uuid(503), uuid(504)];
place(tpath(null, $M[0] . '.jsonl'), "m0\n", NOW - 30 * DAY);
place(tpath(null, $M[1] . '.jsonl'), "m1\n", NOW - 25 * DAY);
putenv('HISTORY_SNAPSHOT_MARGIN_DAYS=0');
assert_equal(swept(1, 2, 1, 1, 0), sweep(), 'margin 0: threshold 30 days, 30 days old is at risk, 25 is not');
putenv('HISTORY_SNAPSHOT_MARGIN_DAYS=40');
place(tpath(null, $M[2] . '.jsonl'), "m2\n", NOW);
place(tpath(null, $M[3] . '.jsonl'), "m3\n", NOW + 60);
assert_equal(swept(1, 4, 3, 2, 1), sweep(), 'margin larger than days: threshold 0, everything up to now is at risk, a future mtime is not');
putenv('HISTORY_SNAPSHOT_MARGIN_DAYS');

scenario('sweep-managed');
$G = [uuid(601), uuid(602)];
settings(Config::claude_settings_path(null), ['cleanupPeriodDays' => 100]);
settings((string) getenv('CLAUDE_MANAGED_SETTINGS_FILE'), ['cleanupPeriodDays' => 9]);
place(tpath(null, $G[0] . '.jsonl'), "g0\n", NOW - 2 * DAY);
place(tpath(null, $G[1] . '.jsonl'), "g1\n", NOW - DAY);
assert_equal(swept(1, 2, 1, 1, 0), sweep(), 'managed 9 beats user 100: threshold 2 days');

scenario('sweep-invalid');
settings(Config::claude_settings_path(null), ['cleanupPeriodDays' => 0]);
$V = uuid(651);
place(tpath(null, $V . '.jsonl'), "v\n", NOW - 10 * DAY);
assert_equal(swept(1, 1, 0, 0, 0), sweep(), 'an invalid 0 does not count: the default 30 applies, 10 days old is not at risk');

echo "S4: a file reached through two profiles is handled once\n";
$dir = scenario('sweep-symlink', ['alias' => 'alias-claude', 'work' => '.claude-work']);
$S1 = uuid(701);
$S2 = uuid(702);
$W3 = uuid(703);
place(tpath(null, $S1 . '.jsonl'), "s1\n", NOW - 40 * DAY);
$s2 = place(tpath(null, $S2 . '.jsonl'), "s2\n", NOW - 40 * DAY);
mkdir(Config::claude_config_dir('alias'), 0700, true);
symlink(Config::claude_config_dir(null) . '/projects', Config::claude_config_dir('alias') . '/projects');
place(tpath('work', $W3 . '.jsonl'), "w3\n", NOW - 40 * DAY);
symlink($s2, tpath('work', $S2 . '.jsonl'));
assert_equal([null, 'alias', 'work'], Config::claude_profiles_to_scan(), 'precondition: three profiles with distinct config dirs');
assert_true(is_file(tpath('alias', $S1 . '.jsonl')) && is_file(tpath('work', $S2 . '.jsonl')), 'precondition: the files are reachable through the symlinks');
assert_equal(swept(3, 3, 3, 3, 0), sweep(), 'a symlinked projects dir and a symlinked file: each real file scanned and snapshotted once');
assert_equal([$S1, $S2, $W3], snap_convs(), 'one conversation dir each');
assert_equal(1, count(snap_files('claude', $S2)), 'one snapshot of the doubly reachable file');
assert_equal(swept(3, 3, 3, 0, 3), sweep(), 'a second run: 3 unchanged');

echo "S4: a failing file is listed under errors and the rest continue\n";
scenario('sweep-errors');
$E1 = uuid(801);
$E2 = uuid(802);
$E3 = uuid(803);
place(tpath(null, $E1 . '.jsonl'), "e1\n", NOW - 40 * DAY);
$bad = place(tpath(null, $E2 . '.jsonl'), "e2\n", NOW - 40 * DAY);
place(tpath(null, $E3 . '.jsonl'), "e3\n", NOW - 40 * DAY);
if (make_unreadable($bad)) {
    $before = log_offset();
    $r = sweep();
    $errs = is_array($r['errors'] ?? null) ? $r['errors'] : [];
    assert_equal([$bad], array_keys($errs), 'errors is keyed by the failing path, nothing else');
    assert_true(is_string($errs[$bad] ?? null) && $errs[$bad] !== '', 'the error value is the message');
    assert_equal(swept(1, 3, 3, 2, 0, [$bad => (string) ($errs[$bad] ?? '')]), $r, 'scanned 3, at risk 3, the two good files created');
    assert_equal([$E1, $E3], snap_convs(), 'the files before and after the failing one are snapshotted');
    $logged = prefixed_log_lines_since($before);
    assert_equal([PREFIX . $bad . ': ' . ($errs[$bad] ?? '?')], $logged, 'one error_log line "sessioneer-history-snapshot: <path>: <message>"');

    echo "S4: SESSIONEER_DEBUG=1 throws after the whole pass\n";
    scenario('sweep-debug');
    $D1 = uuid(851);
    $D3 = uuid(853);
    $badD = place(tpath(null, uuid(852) . '.jsonl'), "d2\n", NOW - 40 * DAY);
    place(tpath(null, $D1 . '.jsonl'), "d1\n", NOW - 40 * DAY);
    place(tpath(null, $D3 . '.jsonl'), "d3\n", NOW - 40 * DAY);
    make_unreadable($badD);
    putenv('SESSIONEER_DEBUG=1');
    $before = log_offset();
    $caught = has(SWEEP, 'run') ? thrown_class(static fn () => call_user_func([SWEEP, 'run'], NOW)) : '<missing>';
    putenv('SESSIONEER_DEBUG');
    assert_equal('RuntimeException', $caught, 'run() throws a RuntimeException');
    assert_equal([$D1, $D3], snap_convs(), 'the other files were snapshotted before the throw');
    assert_equal(1, count(prefixed_log_lines_since($before)), 'the failure is still logged once');
} else {
    echo "  SKIP: running as root, a mode 000 file is still readable; the uncreatable dir case below covers errors\n";
}

echo "S4: an uncreatable snapshot dir fails every at-risk file\n";
$dir = scenario('sweep-nodir');
file_put_contents($dir . '/not-a-dir', 'x');
putenv('HISTORY_SNAPSHOT_DIR=' . $dir . '/not-a-dir/snapshots');
assert_isolated();
$X1 = place(tpath(null, uuid(901) . '.jsonl'), "x1\n", NOW - 40 * DAY);
$X2 = place(tpath(null, uuid(902) . '.jsonl'), "x2\n", NOW - 40 * DAY);
place(tpath(null, uuid(903) . '.jsonl'), "x3\n", NOW - DAY);
$before = log_offset();
$r = sweep();
$errs = is_array($r['errors'] ?? null) ? $r['errors'] : [];
$keys = array_keys($errs);
sort($keys);
assert_equal([$X1, $X2], $keys, 'both at-risk files are under errors; the new one is not attempted');
assert_equal([1, 3, 2, 0, 0], [$r['profiles'] ?? null, $r['scanned'] ?? null, $r['at_risk'] ?? null, $r['created'] ?? null, $r['unchanged'] ?? null], 'counts: 3 scanned, 2 at risk, none created or unchanged');
assert_equal(2, count(prefixed_log_lines_since($before)), 'two error_log lines');
putenv('SESSIONEER_DEBUG=1');
assert_equal('RuntimeException', has(SWEEP, 'run') ? thrown_class(static fn () => call_user_func([SWEEP, 'run'], NOW)) : '<missing>', 'debug: the same pass throws');
putenv('SESSIONEER_DEBUG');

scenario('sweep-debug-clean');
place(tpath(null, uuid(951) . '.jsonl'), "c\n", NOW - 40 * DAY);
putenv('SESSIONEER_DEBUG=1');
assert_equal(swept(1, 1, 1, 1, 0), sweep(), 'debug with no errors: no throw');
putenv('SESSIONEER_DEBUG');

scenario('sweep-empty');
assert_equal(swept(1, 0, 0, 0, 0), sweep(), 'no projects dir at all: zeros, no errors');

// ------------------------------------------------------------------ S6: cleanup_check() and the health box

echo "S6: cleanup_check()\n";
$label = 'Transcript cleanup (cleanupPeriodDays)';
$check = static fn (?string $profile, array $policy, int $margin): mixed => ksorted(call(SWEEP, 'cleanup_check', $profile, $policy, $margin));
$cc = static fn (string $key, bool $ok, string $detail): array => ksorted(['key' => $key, 'label' => $label, 'ok' => $ok, 'detail' => $detail]);
assert_equal(
    $cc('claude_cleanup_default', true, '30 days (default); transcripts older than 23 days are snapshotted daily'),
    $check(null, pol(30, 'default', null), 7),
    'default policy, margin 7'
);
assert_equal(
    $cc('claude_cleanup_work', true, '10 days (/w/settings.json); transcripts older than 3 days are snapshotted daily'),
    $check('work', pol(10, 'user', '/w/settings.json'), 7),
    'a user policy names its path; the key carries the profile'
);
assert_equal(
    $cc('claude_cleanup_default', true, '5 days (/etc/m.json); transcripts older than 5 days are snapshotted daily'),
    $check(null, pol(5, 'managed', '/etc/m.json'), 0),
    'managed policy, margin 0'
);
assert_equal(
    $cc('claude_cleanup_default', true, '8 days (/u.json); transcripts older than 1 days are snapshotted daily'),
    $check(null, pol(8, 'user', '/u.json'), 7),
    'days one above the margin: ok'
);
assert_equal(
    $cc('claude_cleanup_default', false, '7 days (/u.json); transcripts older than 0 days are snapshotted daily'),
    $check(null, pol(7, 'user', '/u.json'), 7),
    'days equal to the margin: not ok'
);
assert_equal(
    $cc('claude_cleanup_work', false, '2 days (/m.json); transcripts older than 0 days are snapshotted daily'),
    $check('work', pol(2, 'managed', '/m.json'), 7),
    'days below the margin: not ok, threshold floored at 0'
);
assert_equal(
    $cc('claude_cleanup_default', false, '30 days (default); transcripts older than 23 days are snapshotted daily; ignored: /m.json: 0, /u.json: "30"'),
    $check(null, pol(30, 'default', null, ['/m.json: 0', '/u.json: "30"']), 7),
    'invalid entries make it not ok and are listed'
);
assert_equal(
    $cc('claude_cleanup_default', false, '14 days (/u.json); transcripts older than 7 days are snapshotted daily; ignored: /m.json: null'),
    $check(null, pol(14, 'user', '/u.json', ['/m.json: null']), 7),
    'an ignored managed value beside a valid user value is still not ok'
);

echo "S6: health_check() has one cleanup entry per Claude profile\n";
$dir = scenario('health', ['work' => '.claude-work']);
settings(Config::claude_settings_path(null), ['cleanupPeriodDays' => 14]);
settings(Config::claude_settings_path('work'), ['cleanupPeriodDays' => 0]);
// health_check() asks systemctl about units; a fake on PATH keeps that off the real user manager.
mkdir($ROOT . '/fakebin', 0700, true);
file_put_contents($ROOT . '/fakebin/systemctl', "#!/bin/sh\nexit 3\n");
chmod($ROOT . '/fakebin/systemctl', 0755);
$realPath = (string) getenv('PATH');
putenv('PATH=' . $ROOT . '/fakebin:' . $realPath);
require_once $REPO . '/host-agent/lib/Sessions.php';
$health = guarded(static fn () => \HostAgent\Services\PushHealthService::health_check());
putenv('PATH=' . $realPath);
$checks = is_array($health['checks'] ?? null) ? $health['checks'] : [];
assert_true($checks !== [], 'health_check() returns checks' . (isset($health['<error>']) ? " ({$health['<error>']})" : ''));
$cleanup = array_values(array_filter($checks, static fn (array $c): bool => str_starts_with((string) ($c['key'] ?? ''), 'claude_cleanup_')));
$byKey = array_column($cleanup, null, 'key');
assert_equal(['claude_cleanup_default', 'claude_cleanup_work'], array_column($cleanup, 'key'), 'exactly one cleanup check per configured profile');
$pick = static fn (string $key): mixed => isset($byKey[$key]) ? ksorted(array_intersect_key($byKey[$key], array_flip(['key', 'section', 'label', 'ok', 'detail']))) : null;
assert_equal(
    ksorted(['key' => 'claude_cleanup_default', 'section' => 'Claude Code', 'label' => $label, 'ok' => true, 'detail' => '14 days (' . Config::claude_settings_path(null) . '); transcripts older than 7 days are snapshotted daily']),
    $pick('claude_cleanup_default'),
    'default profile: key, label, ok, detail, in the "Claude Code" section (user 14 days, margin 7)'
);
assert_equal(
    ksorted(['key' => 'claude_cleanup_work', 'section' => 'Claude Code (work)', 'label' => $label, 'ok' => false, 'detail' => '30 days (default); transcripts older than 23 days are snapshotted daily; ignored: ' . Config::claude_settings_path('work') . ': 0']),
    $pick('claude_cleanup_work'),
    'work profile: in the "Claude Code (work)" section, its invalid 0 shows red'
);

// ------------------------------------------------------------------ S5: units and install.sh

$script = $REPO . '/host-agent/history_snapshot_sweep.php';
$service = $REPO . '/host-agent/systemd/sessioneer-history-snapshot.service';
$timer = $REPO . '/host-agent/systemd/sessioneer-history-snapshot.timer';
$install = $REPO . '/host-agent/install.sh';

echo "S5: files exist\n";
foreach (['history_snapshot_sweep.php' => $script, 'service unit' => $service, 'timer unit' => $timer] as $l => $f) {
    assert_true(is_file($f), "{$l} exists");
}

echo "S5: service unit\n";
$svc = read_file($service);
assert_true(preg_match('/^Type=oneshot\s*$/m', $svc) === 1, 'service: Type=oneshot');
assert_true(preg_match('/^EnvironmentFile=-@REPO_ROOT@\/host-agent\/\.env\s*$/m', $svc) === 1, 'service: optional .env through the install placeholder');
assert_true(preg_match('/^ExecStart=@PHP_BIN@ @REPO_ROOT@\/host-agent\/history_snapshot_sweep\.php\s*$/m', $svc) === 1, 'service: ExecStart runs history_snapshot_sweep.php through the install placeholders');
assert_true(preg_match('/^\[Unit\]/m', $svc) === 1 && preg_match('/^\[Service\]/m', $svc) === 1, 'service: has [Unit] and [Service]');
assert_true($svc !== '' && !str_contains($svc, '[Install]'), 'service: no [Install] section, the timer starts it');
$keysOf = static function (string $text): array {
    $k = [];
    foreach (lines($text) as $l) {
        if (preg_match('/^(\w+)=/', $l, $m) === 1) {
            $k[] = $m[1];
        }
    }
    $k = array_values(array_unique($k));
    sort($k);

    return $k;
};
$refKeys = $keysOf(read_file($REPO . '/host-agent/systemd/sessioneer-antigravity-quota-check.service'));
assert_true($refKeys !== [], 'precondition: the antigravity quota check unit has keys');
assert_equal($refKeys, $keysOf($svc), 'service: exactly the key set of the antigravity quota check unit');

echo "S5: timer unit\n";
$tm = read_file($timer);
assert_true(preg_match('/^OnCalendar=daily\s*$/m', $tm) === 1, 'timer: OnCalendar=daily');
assert_true(preg_match('/^Persistent=true\s*$/m', $tm) === 1, 'timer: Persistent=true (a missed day runs at the next boot)');
assert_true($tm !== '' && preg_match('/^OnUnitActiveSec=/m', $tm) === 0, 'timer: no OnUnitActiveSec');
assert_true(preg_match('/^Unit=sessioneer-history-snapshot\.service\s*$/m', $tm) === 1, 'timer: Unit=sessioneer-history-snapshot.service');
assert_true(preg_match('/^\[Timer\]/m', $tm) === 1 && preg_match('/^\[Install\]/m', $tm) === 1, 'timer: has [Timer] and [Install]');
assert_true(preg_match('/^WantedBy=timers\.target\s*$/m', $tm) === 1, 'timer: WantedBy=timers.target');

echo "S5: install.sh, static\n";
$sh = read_file($install);
assert_true(preg_match('/^render_unit sessioneer-history-snapshot\.service\s*$/m', $sh) === 1, 'install: renders the service with render_unit');
assert_true(preg_match('#^cp "\$SCRIPT_DIR/systemd/sessioneer-history-snapshot\.timer" "\$UNIT_DIR/sessioneer-history-snapshot\.timer"\s*$#m', $sh) === 1, 'install: copies the timer');
$executed = array_filter(explode("\n", $sh), static fn (string $l): bool => str_contains($l, 'sessioneer-history-snapshot')
    && preg_match('/\b(enable|start)\b/', $l) === 1 && preg_match('/^\s*echo\b/', $l) !== 1);
assert_equal([], array_values($executed), 'install: no line outside an echo enables or starts sessioneer-history-snapshot');
$at = strpos($sh, 'render_unit sessioneer-history-snapshot.service');
assert_true($at !== false && strpos($sh, 'systemctl --user daemon-reload', $at) !== false, 'install: a daemon-reload follows the new units');
$syntax = proc_open(['bash', '-n', $install], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $p);
if (is_resource($syntax)) {
    stream_get_contents($p[1]);
    $syntaxErr = (string) stream_get_contents($p[2]);
    assert_equal(0, proc_close($syntax), 'install: bash -n is clean' . ($syntaxErr !== '' ? " ({$syntaxErr})" : ''));
}

echo "S5: install.sh, run in a sandbox\n";
// A copy of host-agent/ without state/ or .env, a throwaway HOME and XDG dirs, and recording fakes
// for systemctl and loginctl on PATH: nothing real is written, enabled or started.
$sandbox = $ROOT . '/install-sandbox';
foreach (['repo/vendor', 'fakebin', 'home', 'run'] as $d) {
    mkdir($sandbox . '/' . $d, 0700, true);
}
exec('tar -C ' . escapeshellarg($REPO) . ' --exclude=host-agent/state --exclude=host-agent/.env -cf - host-agent | tar -C ' . escapeshellarg($sandbox . '/repo') . ' -xf -');
file_put_contents($sandbox . '/repo/host-agent/.env', "CLAUDE_BIN=/nonexistent/claude\n");
$fake = "#!/bin/sh\necho \"$(basename \"$0\") $*\" >> " . $sandbox . "/calls.log\nexit 0\n";
foreach (['systemctl', 'loginctl'] as $bin) {
    file_put_contents($sandbox . '/fakebin/' . $bin, $fake);
    chmod($sandbox . '/fakebin/' . $bin, 0755);
}
touch($sandbox . '/run/sessioneer-agent.sock');
$installEnv = ['PATH' => $sandbox . '/fakebin:/usr/bin:/bin', 'HOME' => $sandbox . '/home', 'XDG_RUNTIME_DIR' => $sandbox . '/run', 'XDG_CONFIG_HOME' => $sandbox . '/home/.config'];
$proc = proc_open(['timeout', '60', 'bash', $sandbox . '/repo/host-agent/install.sh'], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $sandbox, $installEnv);
$iOut = '';
$iErr = '';
$iCode = -1;
if (is_resource($proc)) {
    $iOut = (string) stream_get_contents($pipes[1]);
    $iErr = (string) stream_get_contents($pipes[2]);
    $iCode = proc_close($proc);
}
$calls = read_file($sandbox . '/calls.log');
$units = array_map('basename', glob($sandbox . '/home/.config/systemd/user/sessioneer-history-snapshot.*') ?: []);
sort($units);
assert_equal(0, $iCode, 'install: exit 0' . ($iCode !== 0 ? " ({$iErr})" : ''));
assert_equal(['sessioneer-history-snapshot.service', 'sessioneer-history-snapshot.timer'], $units, 'install: both units are installed');
$renderedSvc = read_file($sandbox . '/home/.config/systemd/user/sessioneer-history-snapshot.service');
assert_true($renderedSvc !== '' && !str_contains($renderedSvc, '@REPO_ROOT@') && !str_contains($renderedSvc, '@PHP_BIN@'), 'install: the service placeholders are rendered');
assert_contains($sandbox . '/repo/host-agent/history_snapshot_sweep.php', $renderedSvc, 'install: the rendered ExecStart names the installed script');
assert_equal(read_file($timer), read_file($sandbox . '/home/.config/systemd/user/sessioneer-history-snapshot.timer'), 'install: the timer is copied unchanged');
assert_true($calls !== '', 'precondition: the fake systemctl was reachable');
assert_true(!str_contains($calls, 'sessioneer-history-snapshot'), 'install: systemctl is never called for sessioneer-history-snapshot (not enabled, not started)');
assert_true(preg_match('/history[- ]snapshot[^\n]*NOT enabled/i', $iOut) === 1, 'install: prints that the history snapshot units are installed but NOT enabled');
assert_contains('systemctl --user enable --now sessioneer-history-snapshot.timer', $iOut, 'install: prints the command that enables the timer');

// ------------------------------------------------------------------ S5: the script as a child process

echo "S5: history_snapshot_sweep.php, static\n";
$src = read_file($script);
assert_contains('TranscriptSnapshotSweep', $src, 'script: uses TranscriptSnapshotSweep');
assert_true(str_contains($src, 'Throwable'), 'script: handles \\Throwable');
if (is_file($script)) {
    $lint = proc_open([PHP_BINARY, '-l', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $lp);
    if (is_resource($lint)) {
        stream_get_contents($lp[1]);
        stream_get_contents($lp[2]);
        assert_equal(0, proc_close($lint), 'script: php -l is clean');
    }
}

/** @return array{0: int, 1: string, 2: string} exit code, stdout, stderr */
function run_script(string $home, string $snapDir, array $extra = []): array
{
    $root = $GLOBALS['ROOT'];
    $env = $extra + [
        'PATH' => $root . '/fakebin:' . (string) getenv('PATH'),
        'HOME' => $home,
        'HOME_ROOT' => $home,
        'HISTORY_SNAPSHOT_DIR' => $snapDir,
        'CLAUDE_MANAGED_SETTINGS_FILE' => $root . '/script/no-managed.json',
        'SIDECAR_DIR' => $root . '/sidecars',
        'CACHE_DIR' => $root . '/cache',
        'SESSIONS_SQLITE_FILE' => $root . '/sessions.sqlite',
        'PUSH_SQLITE_FILE' => $root . '/push.sqlite',
        'LEDGER_SQLITE_FILE' => $root . '/ledger.sqlite',
        'HISTORY_SQLITE_FILE' => $root . '/history.sqlite',
        'OPENCODE_DB_PATH' => $root . '/no-opencode.db',
        'OPENCODE_AUTH_PATH' => $root . '/no-auth.json',
        'OPENCODE_SERVE_URL' => 'http://127.0.0.1:1',
        'OLLAMA_URL' => 'http://127.0.0.1:1',
        'CODEX_BRIDGE_SOCKET' => $root . '/no-codex.sock',
        'CLAUDE_HEADLESS_SOCKET' => $root . '/no-manager.sock',
        'TMUX_SOCKET' => $root . '/tmux/socket',
        'SOCKET_CLIENT_FAIL_FAST_IF_ABSENT' => '1',
        'SESSION_FLOW_THRESHOLDS' => $root . '/none.conf',
        'CLAUDE_BIN' => '/nonexistent/claude',
        'CODEX_BIN' => '/nonexistent/codex',
    ];
    foreach (['HOME_ROOT', 'HISTORY_SNAPSHOT_DIR', 'CLAUDE_MANAGED_SETTINGS_FILE', 'SIDECAR_DIR'] as $k) {
        if (!str_starts_with($env[$k], $root . '/')) {
            fwrite(STDERR, "test_history_snapshots.php: script {$k} outside {$root}; refusing to run\n");
            exit(1);
        }
    }
    $proc = proc_open(['timeout', '20', PHP_BINARY, $GLOBALS['script']], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
    if (!is_resource($proc)) {
        return [-1, '', 'cannot start'];
    }
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);

    return [proc_close($proc), $out, $err];
}

if (is_file($script) && has(SWEEP, 'run')) {
    echo "S5: script runs\n";
    $sdir = scenario('script');
    $home = $sdir . '/home';
    $snapDir = $sdir . '/snapshots';
    // The child loads the real host-agent/config/agents.php; count its profiles for this HOME_ROOT.
    (new ReflectionProperty(Config::class, 'agentsConfig'))->setValue(null, null);
    $P = count(Config::claude_profiles_to_scan());
    assert_isolated();
    $A = place($home . '/.claude/projects/-home-user-proj/' . uuid(1001) . '.jsonl', "a\n", time() - 40 * DAY);
    place($home . '/.claude/projects/-home-user-proj/' . uuid(1002) . '.jsonl', "b\n", time() - DAY);

    [$code, $out, $err] = run_script($home, $snapDir);
    assert_equal([0, ''], [$code, $out], 'new snapshot: exit 0, nothing on stdout');
    assert_equal([PREFIX . "{$P} profiles, 2 scanned, 1 at risk, 1 new snapshots, 0 errors"], lines($err), 'new snapshot: exactly one summary line on stderr');
    assert_true(is_file($snapDir . '/claude/' . uuid(1001) . '/' . hash('sha256', "a\n") . '.jsonl'), 'new snapshot: written under HISTORY_SNAPSHOT_DIR');

    [$code, $out, $err] = run_script($home, $snapDir);
    assert_equal([0, '', ''], [$code, $out, $err], 'no change: exit 0, nothing on stdout or stderr');

    echo "S5: script errors\n";
    file_put_contents($sdir . '/not-a-dir', 'x');
    $badSnaps = $sdir . '/not-a-dir/snapshots';
    [$code, $out, $err] = run_script($home, $badSnaps);
    assert_equal([0, ''], [$code, $out], 'error: exit 0 outside debug, nothing on stdout');
    $errLines = lines($err);
    assert_equal(2, count($errLines), 'error: two stderr lines, the error and the summary (' . json_encode($errLines) . ')');
    assert_true(str_starts_with($errLines[0] ?? '', PREFIX . $A . ': '), 'error: the error line "<prefix><path>: <message>" comes first');
    assert_equal(PREFIX . "{$P} profiles, 2 scanned, 1 at risk, 0 new snapshots, 1 errors", $errLines[1] ?? null, 'error: the summary counts the error');

    echo "S5: script in debug mode\n";
    [$code, $out, $err] = run_script($home, $badSnaps, ['SESSIONEER_DEBUG' => '1']);
    assert_equal([1, ''], [$code, $out], 'debug crash: exit 1, nothing on stdout');
    $crash = array_values(array_filter(lines($err), static fn (string $l): bool => str_starts_with($l, PREFIX . 'pass crashed - ')));
    assert_equal(1, count($crash), 'debug crash: one "pass crashed - <message>" line (' . json_encode(lines($err)) . ')');
    assert_true(!str_contains($err, ' scanned, '), 'debug crash: no summary line after a throw');
    [$code, $out, $err] = run_script($home, $snapDir, ['SESSIONEER_DEBUG' => '1']);
    assert_equal([0, '', ''], [$code, $out, $err], 'debug with nothing to do: exit 0 and silent');
} else {
    assert_true(false, 'history_snapshot_sweep.php and TranscriptSnapshotSweep exist, so the script behaviour can be checked');
}

test_exit();
