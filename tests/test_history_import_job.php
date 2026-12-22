<?php

declare(strict_types=1);

/**
 * HostAgent\History\HistoryImportJob, its entry script and timer units (history store step 9).
 *
 * Groups:
 *  - Static: Config::history_import_budget_seconds() (default, override, fallbacks) and its
 *    .env.example line; the oneshot service and timer units; install.sh installs them and never
 *    enables them (run in a sandbox copy with recording fakes for systemctl and loginctl);
 *    host-agent/history_import.php lints and calls the job.
 *  - run(): one pass imports a Claude, a Codex and an OpenCode ledger conversation (archived rows
 *    included) and a second pass imports nothing; result shape; Claude profile hand-off.
 *  - Skipped agents, missing transcripts, error isolation and the error_log line; debug mode throws
 *    a RuntimeException after the whole pass, with the lock released.
 *  - Lock: file mode 0600, a held lock returns locked without reading the ledger, released after a
 *    pass and after a throw.
 *  - Rounds and budget: a transcript larger than HISTORY_IMPORT_MAX_BYTES is completed in one run;
 *    an injected clock stops new imports once the budget is spent and the next run continues;
 *    HISTORY_IMPORT_BUDGET_SECONDS is the default budget.
 *  - Script: run as a child php with an isolated environment; nothing on stdout, locked line,
 *    summary line only on change, error lines, crash line and exit codes.
 *
 * Everything lives under one temp root (HOME_ROOT, ledger, history, opencode.db, sidecars). No tmux,
 * no systemd, no network, no real transcript, ledger or history file. Written before the
 * implementation: a missing class or file fails its checks instead of stopping the file.
 */

require __DIR__ . '/lib/session_state.php';

use HostAgent\History\HistoryStore;
use HostAgent\History\OpenCodeHistoryImporter;
use HostAgent\Services\Config;
use HostAgent\Stores\LaunchLedgerStore;
use HostAgent\Stores\SqliteDb;

const JOB = 'HostAgent\\History\\HistoryImportJob';
const PREFIX = 'sessioneer-history-import: ';
const CLAUDE_FIXTURE = __DIR__ . '/fixtures/claude_history_basic.jsonl';
const CODEX_FIXTURE = __DIR__ . '/fixtures/codex_history_basic.jsonl';
const CLAUDE_FIXTURE_ENTRIES = 10;
const CODEX_FIXTURE_ENTRIES = 11;

foreach (['SESSIONEER_DEBUG', 'HISTORY_IMPORT_MAX_BYTES', 'HISTORY_IMPORT_BUDGET_SECONDS', 'HISTORY_TOOL_OUTPUT_MAX_CHARS'] as $unset) {
    putenv($unset);
}

$REPO = dirname(__DIR__);
$ROOT = state_env('history-import-job');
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

function thrown_message(callable $fn): string
{
    try {
        $fn();
    } catch (Throwable $e) {
        return $e->getMessage();
    }

    return '<none>';
}

function job_exists(): bool
{
    return class_exists(JOB) && method_exists(JOB, 'run');
}

/** The run() result with keys sorted, or ['<error>' => ...]. */
function job(?int $budget = null, ?callable $now = null): array
{
    if (!job_exists()) {
        return ['<error>' => 'HistoryImportJob::run does not exist'];
    }
    $r = guarded(static fn () => call_user_func([JOB, 'run'], $budget, $now));
    if (!is_array($r)) {
        return ['<error>' => 'run() did not return an array'];
    }
    ksort($r);

    return $r;
}

/** @param array<string, string> $errors */
function expected(int $conversations, int $imported, int $more = 0, int $missing = 0, int $skipped = 0, array $errors = [], bool $locked = false): array
{
    $e = ['conversations' => $conversations, 'errors' => $errors, 'imported' => $imported, 'locked' => $locked, 'missing' => $missing, 'more' => $more, 'skipped' => $skipped];
    ksort($e);

    return $e;
}

/** Aborts the file before any write when a store or HOME_ROOT points outside the temp root. */
function assert_isolated(): void
{
    $root = $GLOBALS['ROOT'];
    $bad = !str_starts_with($root, sys_get_temp_dir() . '/');
    foreach (['HOME_ROOT', 'SIDECAR_DIR', 'LEDGER_SQLITE_FILE', 'HISTORY_SQLITE_FILE', 'OPENCODE_DB_PATH', 'SESSIONS_SQLITE_FILE'] as $key) {
        $bad = $bad || !str_starts_with((string) getenv($key), $root . '/');
    }
    if ($bad) {
        fwrite(STDERR, "test_history_import_job.php: a store points outside {$root}; refusing to run\n");
        exit(1);
    }
}

/** Points the ledger, history and opencode.db at a fresh sub-directory of the temp root. */
function fresh(string $label): string
{
    $dir = $GLOBALS['ROOT'] . '/' . $label;
    mkdir($dir, 0700, true);
    putenv('LEDGER_SQLITE_FILE=' . $dir . '/ledger.sqlite');
    putenv('HISTORY_SQLITE_FILE=' . $dir . '/history.sqlite');
    putenv('OPENCODE_DB_PATH=' . $dir . '/opencode.db');
    SqliteDb::reset_connections_for_tests();
    assert_isolated();

    return $dir;
}

function lock_path(): string
{
    return Config::history_sqlite_path() . '.import.lock';
}

/** @return resource|false a handle holding the import lock, or false when it could not be taken */
function hold_lock()
{
    $h = fopen(lock_path(), 'c');
    if ($h === false) {
        return false;
    }
    if (!flock($h, LOCK_EX | LOCK_NB)) {
        fclose($h);

        return false;
    }

    return $h;
}

/** @param resource $h */
function release_lock($h): void
{
    flock($h, LOCK_UN);
    fclose($h);
}

function lock_free(): bool
{
    if (!is_file(lock_path())) {
        return true;
    }
    $h = hold_lock();
    if ($h === false) {
        return false;
    }
    release_lock($h);

    return true;
}

/** The lock file exists (run() made it) and nobody holds it. */
function lock_released(): bool
{
    return is_file(lock_path()) && lock_free();
}

function uuid(int $n): string
{
    return sprintf('%08x-9999-4222-8333-%012x', $n, $n);
}

function tid(int $n): string
{
    return sprintf('%08x-9999-7222-8333-%012x', $n, $n);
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

function codex_fixture(string $id): string
{
    $dir = Config::home_root() . '/.codex/sessions/2026/09/10';
    if (!is_dir($dir)) {
        mkdir($dir, 0700, true);
    }
    $path = $dir . '/rollout-2026-09-10T01-19-18-' . $id . '.jsonl';
    copy(CODEX_FIXTURE, $path);

    return $path;
}

function oc(): PDO
{
    $pdo = new PDO('sqlite:' . getenv('OPENCODE_DB_PATH'));
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('CREATE TABLE IF NOT EXISTS session (id TEXT PRIMARY KEY, slug TEXT NOT NULL, directory TEXT NOT NULL, title TEXT NOT NULL, project_id TEXT NOT NULL, agent TEXT, model TEXT, version TEXT NOT NULL, time_created INTEGER NOT NULL, time_updated INTEGER NOT NULL, tokens_input INTEGER DEFAULT 0, tokens_output INTEGER DEFAULT 0, tokens_reasoning INTEGER DEFAULT 0, tokens_cache_read INTEGER DEFAULT 0, tokens_cache_write INTEGER DEFAULT 0, cost REAL DEFAULT 0)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS message (id TEXT PRIMARY KEY, session_id TEXT NOT NULL, time_created INTEGER NOT NULL, time_updated INTEGER NOT NULL, data TEXT NOT NULL)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS part (id TEXT PRIMARY KEY, message_id TEXT NOT NULL, session_id TEXT NOT NULL, time_created INTEGER NOT NULL, time_updated INTEGER NOT NULL, data TEXT NOT NULL)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS session_v2 (id TEXT PRIMARY KEY, title TEXT, directory TEXT, time_created INTEGER NOT NULL, time_updated INTEGER NOT NULL)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS session_message (id TEXT PRIMARY KEY, session_id TEXT NOT NULL, type TEXT NOT NULL, seq INTEGER NOT NULL, time_created INTEGER NOT NULL, data TEXT NOT NULL)');

    return $pdo;
}

/** A finished legacy OpenCode session of $n alternating user/assistant text records. */
function oc_session(string $sid, int $n = 4): void
{
    static $part = 0;
    $pdo = oc();
    $pdo->prepare('INSERT INTO session (id, slug, directory, title, project_id, agent, model, version, time_created, time_updated) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$sid, 's', '/tmp', 'T', 'p', 'build', 'm', '1.0', 1000, 9000000]);
    for ($i = 1; $i <= $n; $i++) {
        $mid = "msg_{$sid}_{$i}";
        $role = $i % 2 === 1 ? 'user' : 'assistant';
        $created = 10000000 + $i * 1000;
        $time = ['created' => $created] + ($role === 'assistant' ? ['completed' => $created + 500] : []);
        $pdo->prepare('INSERT INTO message (id, session_id, time_created, time_updated, data) VALUES (?, ?, ?, ?, ?)')
            ->execute([$mid, $sid, $created, $created, json_encode(['role' => $role, 'time' => $time])]);
        $part++;
        $pdo->prepare('INSERT INTO part (id, message_id, session_id, time_created, time_updated, data) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([sprintf('prt_%06d', $part), $mid, $sid, 100000 + $part, 100000 + $part, json_encode(['type' => 'text', 'text' => "text {$i}"])]);
    }
}

function ledger(string $agent, string $id, int $seenAt, array $fields = []): void
{
    LaunchLedgerStore::upsert($agent, $id, $fields, $seenAt);
}

function cnt(string $agent, string $id): mixed
{
    return guarded(static fn () => HistoryStore::count($agent, $id));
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

/** @return list<string> non-empty trimmed lines */
function lines(string $text): array
{
    return array_values(array_filter(array_map('trim', explode("\n", $text)), static fn (string $l): bool => $l !== ''));
}

function read_file(string $f): string
{
    return is_file($f) ? (string) file_get_contents($f) : '';
}

putenv('OPENCODE_DB_PATH=' . $ROOT . '/no-opencode.db');
assert_isolated();

// ------------------------------------------------------------------ J2: budget config

echo "J2: Config::history_import_budget_seconds()\n";
if (method_exists(Config::class, 'history_import_budget_seconds')) {
    $budget = static fn () => guarded(static fn () => Config::history_import_budget_seconds());
    putenv('HISTORY_IMPORT_BUDGET_SECONDS');
    assert_equal(45, $budget(), 'unset: default 45');
    foreach (['30' => 30, '1' => 1, '600' => 600, '45' => 45] as $raw => $want) {
        putenv("HISTORY_IMPORT_BUDGET_SECONDS={$raw}");
        assert_equal($want, $budget(), "'{$raw}' is used as {$want}");
    }
    foreach (['', '0', '-5', 'abc', '2.5', '10s', '1e3'] as $raw) {
        putenv("HISTORY_IMPORT_BUDGET_SECONDS={$raw}");
        assert_equal(45, $budget(), "'{$raw}' falls back to 45");
    }
    putenv('HISTORY_IMPORT_BUDGET_SECONDS');
} else {
    assert_true(false, 'Config::history_import_budget_seconds() exists');
}
assert_true(preg_match('/^#?[ \t]*HISTORY_IMPORT_BUDGET_SECONDS=/m', read_file($REPO . '/host-agent/.env.example')) === 1, '.env.example documents HISTORY_IMPORT_BUDGET_SECONDS');

// ------------------------------------------------------------------ J4: units and install.sh

$script = $REPO . '/host-agent/history_import.php';
$service = $REPO . '/host-agent/systemd/sessioneer-history-import.service';
$timer = $REPO . '/host-agent/systemd/sessioneer-history-import.timer';
$install = $REPO . '/host-agent/install.sh';

echo "J4: files exist\n";
foreach (['history_import.php' => $script, 'service unit' => $service, 'timer unit' => $timer] as $label => $f) {
    assert_true(is_file($f), "{$label} exists");
}

echo "J4: service unit\n";
$svc = read_file($service);
assert_true(preg_match('/^Type=oneshot\s*$/m', $svc) === 1, 'service: Type=oneshot');
assert_true(preg_match('/^EnvironmentFile=-@REPO_ROOT@\/host-agent\/\.env\s*$/m', $svc) === 1, 'service: optional .env through the install placeholder');
assert_true(preg_match('/^ExecStart=@PHP_BIN@ @REPO_ROOT@\/host-agent\/history_import\.php\s*$/m', $svc) === 1, 'service: ExecStart runs history_import.php through the install placeholders');
assert_true(preg_match('/^\[Unit\]/m', $svc) === 1 && preg_match('/^\[Service\]/m', $svc) === 1, 'service: has [Unit] and [Service]');
assert_true(preg_match('/^Description=\S/m', $svc) === 1, 'service: has a description');
assert_true($svc !== '' && !str_contains($svc, '[Install]'), 'service: no [Install] section, the timer starts it');
$refKeys = [];
foreach (lines(read_file($REPO . '/host-agent/systemd/sessioneer-antigravity-quota-check.service')) as $l) {
    if (preg_match('/^(\w+)=/', $l, $m) === 1) {
        $refKeys[] = $m[1];
    }
}
assert_true($refKeys !== [], 'precondition: the antigravity quota check unit has keys');
foreach (array_unique($refKeys) as $key) {
    assert_true(preg_match('/^' . $key . '=/m', $svc) === 1, "service: carries the {$key}= key of the antigravity unit");
}
$svcKeys = [];
foreach (lines($svc) as $l) {
    if (preg_match('/^(\w+)=/', $l, $m) === 1) {
        $svcKeys[] = $m[1];
    }
}
assert_equal([], array_values(array_diff(array_unique($svcKeys), $refKeys)), 'service: no keys beyond those of the antigravity unit');

echo "J4: timer unit\n";
$tm = read_file($timer);
assert_true(preg_match('/^OnBootSec=120s\s*$/m', $tm) === 1, 'timer: OnBootSec=120s');
assert_true(preg_match('/^OnUnitActiveSec=60s\s*$/m', $tm) === 1, 'timer: OnUnitActiveSec=60s');
assert_true($tm !== '' && preg_match('/^OnCalendar=/m', $tm) === 0, 'timer: no OnCalendar');
assert_true(preg_match('/^Unit=sessioneer-history-import\.service\s*$/m', $tm) === 1, 'timer: Unit=sessioneer-history-import.service');
assert_true(preg_match('/^\[Timer\]/m', $tm) === 1 && preg_match('/^\[Install\]/m', $tm) === 1, 'timer: has [Timer] and [Install]');
assert_true(preg_match('/^WantedBy=timers\.target\s*$/m', $tm) === 1, 'timer: WantedBy=timers.target');

echo "J4: install.sh, static\n";
$sh = read_file($install);
assert_true(preg_match('/^render_unit sessioneer-history-import\.service\s*$/m', $sh) === 1, 'install: renders the service with render_unit');
assert_true(preg_match('#^cp "\$SCRIPT_DIR/systemd/sessioneer-history-import\.timer" "\$UNIT_DIR/sessioneer-history-import\.timer"\s*$#m', $sh) === 1, 'install: copies the timer');
$executedEnable = array_filter(explode("\n", $sh), static fn (string $l): bool => str_contains($l, 'sessioneer-history-import')
    && preg_match('/\benable\b/', $l) === 1 && preg_match('/^\s*echo\b/', $l) !== 1);
assert_equal([], array_values($executedEnable), 'install: no line outside an echo enables sessioneer-history-import');
$at = strpos($sh, 'render_unit sessioneer-history-import.service');
assert_true($at !== false && strpos($sh, 'systemctl --user daemon-reload', $at) !== false, 'install: a daemon-reload follows the new units');
$syntax = proc_open(['bash', '-n', $install], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $p);
if (is_resource($syntax)) {
    stream_get_contents($p[1]);
    $syntaxErr = (string) stream_get_contents($p[2]);
    assert_equal(0, proc_close($syntax), 'install: bash -n is clean' . ($syntaxErr !== '' ? " ({$syntaxErr})" : ''));
}

echo "J4: install.sh, run in a sandbox\n";
// A copy of host-agent/ without state/, a throwaway HOME and XDG dirs, and recording fakes for
// systemctl and loginctl on PATH: nothing real is written, enabled or started.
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
$units = array_map('basename', glob($sandbox . '/home/.config/systemd/user/sessioneer-history-import.*') ?: []);
sort($units);
assert_equal(0, $iCode, 'install: exit 0' . ($iCode !== 0 ? " ({$iErr})" : ''));
assert_equal(['sessioneer-history-import.service', 'sessioneer-history-import.timer'], $units, 'install: both units are installed');
$renderedSvc = read_file($sandbox . '/home/.config/systemd/user/sessioneer-history-import.service');
assert_true($renderedSvc !== '' && !str_contains($renderedSvc, '@REPO_ROOT@') && !str_contains($renderedSvc, '@PHP_BIN@'), 'install: the service placeholders are rendered');
assert_contains($sandbox . '/repo/host-agent/history_import.php', $renderedSvc, 'install: the rendered ExecStart names the installed script');
assert_true($calls !== '' || $iCode === 0, 'precondition: the fake systemctl was reachable');
assert_true(!str_contains($calls, 'sessioneer-history-import'), 'install: systemctl is never called for sessioneer-history-import (not enabled, not started)');
assert_true(preg_match('/history[- ]import[^\n]*NOT enabled/i', $iOut) === 1, 'install: prints that the history import units are installed but NOT enabled');
assert_contains('systemctl --user enable --now sessioneer-history-import.timer', $iOut, 'install: prints the command that enables the timer');

echo "J3: history_import.php, static\n";
$src = read_file($script);
assert_contains('HistoryImportJob', $src, 'script: uses HistoryImportJob');
assert_true(str_contains($src, 'Throwable'), 'script: handles \\Throwable');
if (is_file($script)) {
    $lint = proc_open([PHP_BINARY, '-l', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $lp);
    if (is_resource($lint)) {
        stream_get_contents($lp[1]);
        stream_get_contents($lp[2]);
        assert_equal(0, proc_close($lint), 'script: php -l is clean');
    }
}

// ------------------------------------------------------------------ J1: run()

$n = 100;

echo "J1: run() exists\n";
assert_true(job_exists(), 'HostAgent\\History\\HistoryImportJob::run exists');
if (job_exists()) {
    $m = new ReflectionMethod(JOB, 'run');
    assert_true($m->isStatic() && $m->isPublic(), 'run() is public static');
    $params = array_map(static fn (ReflectionParameter $p): string => $p->getName(), $m->getParameters());
    assert_equal(2, count($params), 'run() takes two parameters (budget seconds, clock)');
    assert_true($m->getNumberOfRequiredParameters() === 0, 'both parameters are optional');
}

echo "J1: one pass imports Claude, Codex and OpenCode ledger conversations\n";
fresh('happy');
$C1 = uuid(++$n);
$X1 = tid(++$n);
$O1 = 'ses_jobhappy1';
claude_fixture($C1);
codex_fixture($X1);
oc_session($O1, 4);
ledger('claude', $C1, 3000, ['profile' => null, 'session_name' => 'claude-headless-1']);
ledger('codex', $X1, 2000, ['session_name' => 'cx-1']);
ledger('opencode', $O1, 1000, ['session_name' => $O1]);
assert_true(LaunchLedgerStore::mark_archived('codex', $X1, 'killed', 2001), 'precondition: the Codex row is archived');
assert_true(!is_file(lock_path()), 'precondition: no lock file yet');
$r = job();
$cc = cnt('claude', $C1);
$cx = cnt('codex', $X1);
$co = cnt('opencode', $O1);
assert_equal(CLAUDE_FIXTURE_ENTRIES, $cc, 'the Claude conversation is in history');
assert_equal(CODEX_FIXTURE_ENTRIES, $cx, 'the archived Codex conversation is in history too');
assert_true(is_int($co) && $co > 0, 'the OpenCode conversation is in history');
assert_equal(expected(3, CLAUDE_FIXTURE_ENTRIES + CODEX_FIXTURE_ENTRIES + (is_int($co) ? $co : 0)), $r, 'result: 3 conversations, imported is the sum of the stored rows, nothing else');
assert_true(is_file(lock_path()), 'the lock file is created next to the history file');
clearstatcache();
assert_equal('0600', is_file(lock_path()) ? sprintf('%04o', fileperms(lock_path()) & 0777) : '<missing>', 'the lock file has mode 0600');
assert_true(lock_released(), 'the lock is released after the pass');
$r2 = job();
assert_equal(expected(3, 0), $r2, 'a second run imports nothing and reports the same three conversations');
assert_equal([CLAUDE_FIXTURE_ENTRIES, CODEX_FIXTURE_ENTRIES, $co], [cnt('claude', $C1), cnt('codex', $X1), cnt('opencode', $O1)], 'the second run duplicated nothing');

echo "J1: new transcript lines are picked up by the next run\n";
file_put_contents((string) glob(Config::home_root() . '/.claude/projects/*/' . $C1 . '.jsonl')[0], jl(['type' => 'user', 'uuid' => 'appended-1', 'message' => ['role' => 'user', 'content' => 'one more prompt']]), FILE_APPEND);
$r3 = job();
assert_equal(expected(3, 1), $r3, 'one appended prompt: imported 1');
assert_equal(CLAUDE_FIXTURE_ENTRIES + 1, cnt('claude', $C1), 'the appended prompt is stored');

echo "J1: the Claude profile comes from the ledger row\n";
fresh('profile');
$workDir = Config::home_root() . '/.claude-work';
$profileReady = Config::claude_config_dir('work') === $workDir;
assert_true($profileReady, 'precondition: the work profile lives under HOME_ROOT/.claude-work');
if ($profileReady) {
    $PW = uuid(++$n);
    $PE = uuid(++$n);
    $PD = uuid(++$n);
    claude_fixture($PW, $workDir);
    claude_fixture($PE, $workDir);
    claude_fixture($PD);
    ledger('claude', $PW, 300, ['profile' => 'work']);
    ledger('claude', $PE, 200, ['profile' => '']);
    ledger('claude', $PD, 100, ['profile' => 'work']);
    $r = job();
    assert_equal(CLAUDE_FIXTURE_ENTRIES, cnt('claude', $PW), "profile 'work' finds the work account's transcript");
    assert_equal('work', guarded(static fn () => HistoryStore::cursor('claude', $PW))['profile'] ?? null, 'the cursor records the work profile');
    assert_equal(CLAUDE_FIXTURE_ENTRIES, cnt('claude', $PE), 'an empty profile is passed as null, so every account is scanned');
    assert_equal(0, cnt('claude', $PD), "profile 'work' does not see a default-account transcript");
    assert_equal(expected(3, 2 * CLAUDE_FIXTURE_ENTRIES, 0, 1), $r, 'result: two imported, the default-account one under work is missing');
}

echo "J1: unsupported agents are skipped, absent transcripts are missing\n";
fresh('skip-missing');
oc();
$C2 = uuid(++$n);
claude_fixture($C2);
ledger('ollama', 'ollama-conv-1', 900);
ledger('antigravity', 'agy-conv-1', 800);
ledger('someagent', 'x-1', 700);
ledger('claude', uuid(++$n), 600);
ledger('claude', 'not-a-uuid', 550);
ledger('codex', tid(++$n), 500);
ledger('opencode', 'ses_nosuchsession', 400);
ledger('claude', $C2, 300);
$before = log_offset();
$r = job();
assert_equal(expected(5, CLAUDE_FIXTURE_ENTRIES, 0, 4, 3), $r, 'result: 3 skipped (not attempted), 4 missing, 1 imported, no errors');
assert_equal(CLAUDE_FIXTURE_ENTRIES, cnt('claude', $C2), 'the Claude conversation after them still imports');
assert_equal([0, 0, 0], [cnt('ollama', 'ollama-conv-1'), cnt('antigravity', 'agy-conv-1'), cnt('someagent', 'x-1')], 'nothing is stored for skipped agents');
assert_true(!str_contains(log_since($before), PREFIX), 'skipped and missing rows log nothing');
$r = job();
assert_equal(expected(5, 0, 0, 4, 3), $r, 'the next run counts the same skipped and missing rows');

echo "J1: a failing conversation is listed under errors and the others still import\n";
fresh('errors');
oc();
$C3 = uuid(++$n);
$X3 = tid(++$n);
$O3 = 'ses_joberr3';
claude_fixture($C3);
codex_fixture($X3);
oc_session($O3, 4);
$badMessage = thrown_message(static fn () => OpenCodeHistoryImporter::import_session('not-an-opencode-id'));
assert_true($badMessage !== '<none>', 'precondition: the importer throws for a non-OpenCode id');
ledger('opencode', 'not-an-opencode-id', 5000);
ledger('claude', $C3, 4000);
ledger('codex', $X3, 3000);
ledger('opencode', $O3, 2000);
$before = log_offset();
$r = job();
$co3 = cnt('opencode', $O3);
assert_equal(expected(4, CLAUDE_FIXTURE_ENTRIES + CODEX_FIXTURE_ENTRIES + (is_int($co3) ? $co3 : 0), 0, 0, 0, ['opencode:not-an-opencode-id' => $badMessage]), $r, 'result: errors keyed <agent>:<conversation id> with the message; the failed row counts as attempted');
assert_equal([CLAUDE_FIXTURE_ENTRIES, CODEX_FIXTURE_ENTRIES], [cnt('claude', $C3), cnt('codex', $X3)], 'the conversations after the failing one are imported');
assert_true(is_int($co3) && $co3 > 0, 'the good OpenCode conversation is imported');
$logged = array_values(array_filter(lines(log_since($before)), static fn (string $l): bool => str_contains($l, PREFIX)));
assert_equal(1, count($logged), 'one error_log line for the failure');
assert_contains(PREFIX . 'opencode:not-an-opencode-id: ' . $badMessage, $logged[0] ?? '', 'the error_log line names the conversation and the message');
assert_true(lock_released(), 'the lock is released after a pass with errors');

echo "J1: an unreadable OpenCode database is an error for that row only\n";
fresh('errors-db');
$C4 = uuid(++$n);
claude_fixture($C4);
$dbMessage = thrown_message(static fn () => OpenCodeHistoryImporter::import_session('ses_dbismissing'));
assert_true($dbMessage !== '<none>', 'precondition: the importer throws when opencode.db is absent');
ledger('opencode', 'ses_dbismissing', 900);
ledger('claude', $C4, 800);
$r = job();
assert_equal(expected(2, CLAUDE_FIXTURE_ENTRIES, 0, 0, 0, ['opencode:ses_dbismissing' => $dbMessage]), $r, 'result: one error, the Claude row imported');
assert_true(!is_file((string) getenv('OPENCODE_DB_PATH')), 'no opencode.db was created');

echo "J1: SESSIONEER_DEBUG=1 throws after the whole pass\n";
fresh('debug');
oc();
$C5 = uuid(++$n);
$X5 = tid(++$n);
claude_fixture($C5);
codex_fixture($X5);
ledger('opencode', 'not-an-opencode-id', 900);
ledger('opencode', 'also-not-an-id', 850);
ledger('claude', $C5, 800);
ledger('codex', $X5, 700);
putenv('SESSIONEER_DEBUG=1');
$before = log_offset();
$caught = null;
if (job_exists()) {
    try {
        call_user_func([JOB, 'run']);
    } catch (Throwable $e) {
        $caught = $e;
    }
}
assert_true($caught instanceof RuntimeException, 'run() throws a RuntimeException' . ($caught !== null ? ' (' . get_class($caught) . ')' : ' (nothing thrown)'));
assert_contains('opencode:not-an-opencode-id', $caught?->getMessage() ?? '', 'the message names the first failed conversation');
assert_contains('opencode:also-not-an-id', $caught?->getMessage() ?? '', 'the message names the second failed conversation');
assert_equal([CLAUDE_FIXTURE_ENTRIES, CODEX_FIXTURE_ENTRIES], [cnt('claude', $C5), cnt('codex', $X5)], 'the conversations after the failures were imported before the throw');
assert_true(lock_released(), 'the lock is released when run() throws');
assert_equal(2, count(array_filter(lines(log_since($before)), static fn (string $l): bool => str_contains($l, PREFIX))), 'each failure is still logged once');
fresh('debug-clean');
$C6 = uuid(++$n);
claude_fixture($C6);
ledger('claude', $C6, 900);
ledger('claude', uuid(++$n), 800);
ledger('ollama', 'ollama-debug', 700);
assert_equal(expected(2, CLAUDE_FIXTURE_ENTRIES, 0, 1, 1), job(), 'debug with no errors: no throw, missing and skipped are not errors');
putenv('SESSIONEER_DEBUG');

echo "J1: lock held by another holder\n";
fresh('locked');
$C7 = uuid(++$n);
claude_fixture($C7);
ledger('claude', $C7, 900);
$held = hold_lock();
assert_true($held !== false, 'precondition: the test holds the import lock');
$t0 = microtime(true);
$r = job();
assert_equal(expected(0, 0, 0, 0, 0, [], true), $r, 'locked: locked true, every count 0, no errors');
assert_true(microtime(true) - $t0 < 2.0, 'locked: returns at once (non-blocking)');
assert_equal(0, cnt('claude', $C7), 'locked: nothing imported');
$goodLedger = (string) getenv('LEDGER_SQLITE_FILE');
file_put_contents($ROOT . '/locked/not-a-dir', 'x');
putenv('LEDGER_SQLITE_FILE=' . $ROOT . '/locked/not-a-dir/ledger.sqlite');
assert_true(isset(guarded(static fn () => LaunchLedgerStore::list([], 10))['<error>']), 'precondition: a ledger under a regular file cannot be read');
assert_equal(expected(0, 0, 0, 0, 0, [], true), job(), 'locked: the ledger is not read (an unreadable one does not throw)');
putenv('SESSIONEER_DEBUG=1');
assert_equal(expected(0, 0, 0, 0, 0, [], true), job(), 'locked: debug mode does not throw either');
putenv('SESSIONEER_DEBUG');
putenv('LEDGER_SQLITE_FILE=' . $goodLedger);
if ($held !== false) {
    release_lock($held);
}
assert_equal(expected(1, CLAUDE_FIXTURE_ENTRIES), job(), 'once released the next run imports');

echo "J1: a pass that throws outside a conversation still releases the lock\n";
fresh('ledger-broken');
file_put_contents($ROOT . '/ledger-broken/not-a-dir', 'x');
putenv('LEDGER_SQLITE_FILE=' . $ROOT . '/ledger-broken/not-a-dir/ledger.sqlite');
$r = job();
assert_true(job_exists() && isset($r['<error>']), 'an unreadable ledger makes run() throw (got ' . json_encode($r) . ')');
assert_true(lock_released(), 'the lock is released after the throw');

echo "J1: rounds complete a transcript larger than HISTORY_IMPORT_MAX_BYTES\n";
fresh('rounds');
putenv('HISTORY_IMPORT_MAX_BYTES=4096');
$B1 = uuid(++$n);
$B2 = uuid(++$n);
$S1 = uuid(++$n);
$p1 = claude_big($B1, 60);
claude_big($B2, 40);
claude_fixture($S1);
assert_true(filesize($p1) > 4 * 4096, 'precondition: the big transcript needs several passes');
ledger('claude', $B1, 900);
ledger('claude', $S1, 800);
ledger('claude', $B2, 700);
$r = job();
assert_equal(expected(3, 60 + 40 + CLAUDE_FIXTURE_ENTRIES), $r, 'one run imports everything: no conversation left with more');
assert_equal([60, 40, CLAUDE_FIXTURE_ENTRIES], [cnt('claude', $B1), cnt('claude', $B2), cnt('claude', $S1)], 'every line of both big transcripts is stored');
assert_equal(filesize($p1), guarded(static fn () => HistoryStore::cursor('claude', $B1))['offset'] ?? null, 'the big transcript cursor is at the end of the file');
assert_equal(expected(3, 0), job(), 'the next run imports nothing');

echo "J1: the budget stops new imports; the next run continues\n";
fresh('budget');
putenv('HISTORY_IMPORT_MAX_BYTES');
$A = uuid(++$n);
$B = uuid(++$n);
$C = uuid(++$n);
foreach ([$A, $B, $C] as $id) {
    claude_fixture($id);
}
ledger('claude', $C, 100);
ledger('claude', $A, 300);
ledger('claude', $B, 200);
$stored = static fn (array $ids): int => array_sum(array_map(static fn (string $id): int => (int) cnt('claude', $id), $ids));
// The clock reads 1000 until anything is stored, then jumps past the budget.
$clock = static fn (): float => $stored([$A, $B, $C]) > 0 ? 1010.0 : 1000.0;
$r = job(10, $clock);
assert_equal(expected(1, CLAUDE_FIXTURE_ENTRIES), $r, 'only the first import runs once the clock passes the budget');
assert_equal([CLAUDE_FIXTURE_ENTRIES, 0, 0], [cnt('claude', $A), cnt('claude', $B), cnt('claude', $C)], 'the newest ledger row is imported first, completely; the others are left');
assert_true(lock_released(), 'the lock is released after a budget stop');
// Every read of this clock is 100 s after the previous one, so the first check is already past the budget.
$ticks = 0.0;
$stepClock = static function () use (&$ticks): float {
    $ticks += 100.0;

    return $ticks;
};
fresh('budget-zero');
$Z = uuid(++$n);
claude_fixture($Z);
ledger('claude', $Z, 900);
assert_equal(expected(0, 0), job(10, $stepClock), 'with the clock past the budget at the first check no import starts');
assert_equal(0, cnt('claude', $Z), 'and nothing is stored');
putenv('LEDGER_SQLITE_FILE=' . $ROOT . '/budget/ledger.sqlite');
putenv('HISTORY_SQLITE_FILE=' . $ROOT . '/budget/history.sqlite');
putenv('OPENCODE_DB_PATH=' . $ROOT . '/budget/opencode.db');
$r = job();
assert_equal(expected(3, 2 * CLAUDE_FIXTURE_ENTRIES), $r, 'the next run imports the rows left over');
assert_equal([CLAUDE_FIXTURE_ENTRIES, CLAUDE_FIXTURE_ENTRIES, CLAUDE_FIXTURE_ENTRIES], [cnt('claude', $A), cnt('claude', $B), cnt('claude', $C)], 'all three are now stored');

echo "J1: the budget also stops further rounds\n";
fresh('budget-rounds');
putenv('HISTORY_IMPORT_MAX_BYTES=4096');
$R = uuid(++$n);
claude_big($R, 60);
$R2 = uuid(++$n);
claude_fixture($R2);
ledger('claude', $R, 900);
ledger('claude', $R2, 800);
$clockR = static fn (): float => (int) cnt('claude', $R) > 0 ? 1010.0 : 1000.0;
$r = job(10, $clockR);
$first = cnt('claude', $R);
assert_true(is_int($first) && $first > 0 && $first < 60, 'one bounded chunk of the big transcript was imported');
assert_equal(expected(1, is_int($first) ? $first : -1, 1), $r, 'result: one conversation, its chunk, and more = 1');
assert_equal(0, cnt('claude', $R2), 'the row after it was not reached');
$r = job();
assert_equal(expected(2, 60 - (is_int($first) ? $first : 0) + CLAUDE_FIXTURE_ENTRIES), $r, 'the next run finishes the big transcript and imports the other row');
assert_equal(60, cnt('claude', $R), 'the big transcript is complete');
putenv('HISTORY_IMPORT_MAX_BYTES');

echo "J1: HISTORY_IMPORT_BUDGET_SECONDS is the default budget\n";
fresh('budget-env');
$E1 = uuid(++$n);
$E2 = uuid(++$n);
claude_fixture($E1);
claude_fixture($E2);
ledger('claude', $E1, 900);
ledger('claude', $E2, 800);
$clockE = static fn (): float => $stored([$E1, $E2]) > 0 ? 1005.0 : 1000.0;
putenv('HISTORY_IMPORT_BUDGET_SECONDS=5');
assert_equal(expected(1, CLAUDE_FIXTURE_ENTRIES), job(null, $clockE), 'budget 5 from the environment: a 5 s jump stops the pass');
putenv('HISTORY_IMPORT_BUDGET_SECONDS=100');
assert_equal(expected(2, CLAUDE_FIXTURE_ENTRIES), job(null, $clockE), 'budget 100 from the environment: the same jump does not');
$ticksE = 0.0;
$stepClockE = static function () use (&$ticksE): float {
    $ticksE += 10.0;

    return $ticksE;
};
fresh('budget-explicit');
$E3 = uuid(++$n);
claude_fixture($E3);
ledger('claude', $E3, 900);
assert_equal(expected(0, 0), job(1, $stepClockE), 'an explicit budget wins over the environment (budget 1, env 100, 10 s per clock read)');
putenv('HISTORY_IMPORT_BUDGET_SECONDS');

// ------------------------------------------------------------------ J3: the script as a child process

/** @return array{0: int, 1: string, 2: string, 3: float} exit code, stdout, stderr, seconds */
function run_script(array $extra = []): array
{
    $root = $GLOBALS['ROOT'];
    $env = $extra + [
        'PATH' => (string) getenv('PATH'),
        'HOME' => $root . '/home',
        'HOME_ROOT' => $root . '/home',
        'SIDECAR_DIR' => $root . '/sidecars',
        'CACHE_DIR' => $root . '/cache',
        'SESSIONS_SQLITE_FILE' => $root . '/sessions.sqlite',
        'PUSH_SQLITE_FILE' => $root . '/push.sqlite',
        'LEDGER_SQLITE_FILE' => (string) getenv('LEDGER_SQLITE_FILE'),
        'HISTORY_SQLITE_FILE' => (string) getenv('HISTORY_SQLITE_FILE'),
        'OPENCODE_DB_PATH' => (string) getenv('OPENCODE_DB_PATH'),
        'OPENCODE_AUTH_PATH' => $root . '/missing-auth.json',
        'OPENCODE_SERVE_URL' => 'http://127.0.0.1:1',
        'OLLAMA_URL' => 'http://127.0.0.1:1',
        'CODEX_BRIDGE_SOCKET' => $root . '/missing-codex.sock',
        'CLAUDE_HEADLESS_SOCKET' => $root . '/missing-claude.sock',
        'TMUX_SOCKET' => $root . '/tmux/socket',
        'SOCKET_CLIENT_FAIL_FAST_IF_ABSENT' => '1',
        'SESSION_FLOW_THRESHOLDS' => $root . '/none.conf',
        'CLAUDE_BIN' => '/nonexistent/claude',
        'CODEX_BIN' => '/nonexistent/codex',
    ];
    $t0 = microtime(true);
    $proc = proc_open(['timeout', '20', PHP_BINARY, $GLOBALS['script']], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
    if (!is_resource($proc)) {
        return [-1, '', 'cannot start', 0.0];
    }
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);

    return [proc_close($proc), $out, $err, microtime(true) - $t0];
}

if (is_file($script) && job_exists()) {
    echo "J3: script with the lock held\n";
    fresh('script');
    oc();
    $K1 = uuid(++$n);
    $K2 = tid(++$n);
    $KM = uuid(++$n);
    claude_fixture($K1);
    codex_fixture($K2);
    ledger('claude', $K1, 900);
    ledger('codex', $K2, 800);
    ledger('claude', $KM, 700);
    ledger('ollama', 'ollama-script', 600);
    $held = hold_lock();
    assert_true($held !== false, 'precondition: the test holds the import lock');
    [$code, $out, $err, $secs] = run_script();
    assert_equal(0, $code, 'locked: exit 0');
    assert_true($secs < 5.0, sprintf('locked: exits within 5 s (%.2f s)', $secs));
    assert_equal('', $out, 'locked: nothing on stdout');
    assert_equal([PREFIX . 'another import is running'], lines($err), 'locked: exactly the locked line on stderr');
    assert_equal([0, 0], [cnt('claude', $K1), cnt('codex', $K2)], 'locked: nothing imported');
    if ($held !== false) {
        release_lock($held);
    }

    echo "J3: script summary line\n";
    [$code, $out, $err] = run_script();
    assert_equal(0, $code, 'import: exit 0');
    assert_equal('', $out, 'import: nothing on stdout');
    $total = CLAUDE_FIXTURE_ENTRIES + CODEX_FIXTURE_ENTRIES;
    assert_equal([PREFIX . "3 conversations, {$total} new entries, 0 with more, 1 missing, 0 errors"], lines($err), 'import: exactly one summary line on stderr');
    assert_equal([CLAUDE_FIXTURE_ENTRIES, CODEX_FIXTURE_ENTRIES], [cnt('claude', $K1), cnt('codex', $K2)], 'import: both conversations stored');

    [$code, $out, $err] = run_script();
    assert_equal([0, '', ''], [$code, $out, $err], 'no change (only a missing row): exit 0, nothing on stdout or stderr');

    echo "J3: script with more left\n";
    fresh('script-more');
    $KB = uuid(++$n);
    claude_big($KB, 60);
    ledger('claude', $KB, 900);
    [$code, $out, $err] = run_script(['HISTORY_IMPORT_MAX_BYTES' => '4096']);
    assert_equal([0, ''], [$code, $out], 'rounds: exit 0, nothing on stdout');
    assert_equal([PREFIX . '1 conversations, 60 new entries, 0 with more, 0 missing, 0 errors'], lines($err), 'rounds: the summary reports the whole transcript');

    echo "J3: script errors\n";
    fresh('script-errors');
    oc();
    $KE = uuid(++$n);
    claude_fixture($KE);
    ledger('opencode', 'not-an-opencode-id', 900);
    ledger('claude', $KE, 800);
    [$code, $out, $err] = run_script();
    assert_equal([0, ''], [$code, $out], 'error: exit 0 outside debug, nothing on stdout');
    $errLines = lines($err);
    assert_equal(2, count($errLines), 'error: two stderr lines, the error and the summary (' . json_encode($errLines) . ')');
    assert_equal(PREFIX . 'opencode:not-an-opencode-id: ' . $badMessage, $errLines[0] ?? null, 'error: the error line comes first');
    assert_equal(PREFIX . '2 conversations, ' . CLAUDE_FIXTURE_ENTRIES . ' new entries, 0 with more, 0 missing, 1 errors', $errLines[1] ?? null, 'error: the summary counts the error');
    [$code, $out, $err] = run_script();
    $errLines = lines($err);
    assert_equal([0, ''], [$code, $out], 'error again: exit 0, nothing on stdout');
    assert_equal(PREFIX . '2 conversations, 0 new entries, 0 with more, 0 missing, 1 errors', $errLines[1] ?? null, 'error again: a pass with only errors still prints the summary');

    echo "J3: script in debug mode\n";
    fresh('script-debug');
    oc();
    $KD = uuid(++$n);
    claude_fixture($KD);
    ledger('opencode', 'not-an-opencode-id', 900);
    ledger('claude', $KD, 800);
    [$code, $out, $err] = run_script(['SESSIONEER_DEBUG' => '1']);
    assert_equal(1, $code, 'debug crash: exit 1');
    assert_equal('', $out, 'debug crash: nothing on stdout');
    $crash = array_values(array_filter(lines($err), static fn (string $l): bool => str_starts_with($l, PREFIX . 'pass crashed - ')));
    assert_equal(1, count($crash), 'debug crash: one pass crashed line (' . json_encode(lines($err)) . ')');
    assert_contains('opencode:not-an-opencode-id', $crash[0] ?? '', 'debug crash: the crash line carries the message naming the conversation');
    assert_true(!str_contains($err, ' new entries, '), 'debug crash: no summary line after a throw');
    assert_equal(CLAUDE_FIXTURE_ENTRIES, cnt('claude', $KD), 'debug crash: the other conversation was imported');
    assert_true(lock_released(), 'debug crash: the lock is free afterwards');

    echo "J3: script when the pass throws outside debug\n";
    fresh('script-crash');
    file_put_contents($ROOT . '/script-crash/not-a-dir', 'x');
    [$code, $out, $err] = run_script(['LEDGER_SQLITE_FILE' => $ROOT . '/script-crash/not-a-dir/ledger.sqlite']);
    assert_equal([0, ''], [$code, $out], 'crash: exit 0 outside debug, nothing on stdout');
    $crash = array_values(array_filter(lines($err), static fn (string $l): bool => str_starts_with($l, PREFIX . 'pass crashed - ')));
    assert_equal(1, count($crash), 'crash: one pass crashed line (' . json_encode(lines($err)) . ')');
    [$code, $out, $err] = run_script(['LEDGER_SQLITE_FILE' => $ROOT . '/script-crash/not-a-dir/ledger.sqlite', 'SESSIONEER_DEBUG' => '1']);
    assert_equal([1, ''], [$code, $out], 'crash in debug: exit 1, nothing on stdout');
} else {
    assert_true(false, 'history_import.php and HistoryImportJob exist, so the script behaviour can be checked');
}

test_exit();
