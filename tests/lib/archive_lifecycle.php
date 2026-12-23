<?php

declare(strict_types=1);

/**
 * Shared by the step 22 (archive lifecycle) tests: test_next_owner_gate.php, test_archive_lifecycle.php and
 * test_archive_lifecycle_tick.php. An isolated temp root (sidecar dir, sessions / ledger / history / push SQLite files,
 * cache, tmux socket path), a fake Dibs reached through SESSIONEER_STEP_CMD = tests/fixtures/loose_ends_step_cmd.php,
 * a fake SESSIONEER_CLAIMS_CMD shell script, AT_BIN pointing at a missing binary (so the live wake list is always
 * unreadable and never reads the real at queue) and fixture helpers. No tmux, no agent process, no network.
 */

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/assert.php';

use HostAgent\Services\Config;
use HostAgent\Stores\LaunchLedgerStore;
use HostAgent\Stores\ParentNotifyStore;
use HostAgent\Stores\PlanStallStore;
use HostAgent\Stores\SessionStatusStore;
use HostAgent\Stores\SidecarStore;

const AL_LIFECYCLE = 'HostAgent\Lifecycle\ArchiveLifecycle';
const AL_GATE = 'HostAgent\Lifecycle\NextOwnerGate';
const AL_MARKED_BY = 'sessioneer archive lifecycle';
const AL_IDLE_PREFIX = '[idle: waiting for next job] ';

function al_env(string $label): string
{
    $root = sys_get_temp_dir() . "/sessioneer-test-{$label}-" . getmypid();
    exec('rm -rf ' . escapeshellarg($root));
    foreach (['/home/.claude/projects', '/sidecars', '/cache', '/tmux'] as $dir) {
        @mkdir($root . $dir, 0700, true);
    }

    foreach ([
        'TMUX_SOCKET' => $root . '/tmux/socket',
        'CACHE_DIR' => $root . '/cache',
        'SIDECAR_DIR' => $root . '/sidecars',
        'SESSIONS_SQLITE_FILE' => $root . '/sessions-0.sqlite',
        'PUSH_SQLITE_FILE' => $root . '/push.sqlite',
        'LEDGER_SQLITE_FILE' => $root . '/ledger-0.sqlite',
        'HISTORY_SQLITE_FILE' => $root . '/history.sqlite',
        'HISTORY_SNAPSHOT_DIR' => $root . '/snapshots',
        'HOME_ROOT' => $root . '/home',
        'CLAUDE_BIN' => $root . '/no-such-claude',
        'CODEX_BIN' => $root . '/no-such-codex',
        'AT_BIN' => $root . '/no-such-at',
        'SESSION_LIST_CACHE_TTL_SECONDS' => '0',
        'HEADLESS_SYNC_SECONDS' => '0',
        'OPENCODE_SERVE_URL' => 'http://127.0.0.1:1',
        'OPENCODE_DB_PATH' => $root . '/no-opencode.db',
        'CODEX_BRIDGE_SOCKET' => $root . '/no-codex-bridge.sock',
        'CLAUDE_HEADLESS_SOCKET' => $root . '/no-manager.sock',
        'OLLAMA_URL' => 'http://127.0.0.1:1',
        'SOCKET_CLIENT_FAIL_FAST_IF_ABSENT' => '1',
        'SESSIONEER_AGENT_SOCKET' => $root . '/no-agent.sock',
        'LE_STEP_MAP' => $root . '/steps.json',
        'LE_STEP_LOG' => $root . '/steps.log',
    ] as $key => $value) {
        putenv("{$key}={$value}");
    }
    foreach (['SESSIONEER_DEBUG', 'SESSIONEER_STEP_CMD', 'SESSIONEER_STEP_CMD_TIMEOUT_SECONDS', 'SESSIONEER_CLAIMS_CMD', 'SESSIONEER_SELF',
        'SESSIONEER_SESSION_NAME', 'CODEX_THREAD_ID', 'CLAUDE_CONFIG_DIR', 'ARCHIVE_LIFECYCLE_ENABLED', 'PARENT_NOTIFY_ENABLED'] as $key) {
        putenv($key);
    }

    if (!str_starts_with(Config::sidecar_dir(), $root . '/') || !str_starts_with(Config::sessions_sqlite_path(), $root . '/')
        || !str_starts_with(Config::ledger_sqlite_path(), $root . '/') || !str_starts_with(Config::history_sqlite_path(), $root . '/')) {
        fwrite(STDERR, "REFUSING TO RUN: configuration resolves to the real host.\n");
        exit(1);
    }

    register_shutdown_function(static function () use ($root): void {
        exec('chmod -R u+rwX ' . escapeshellarg($root) . ' 2>/dev/null; rm -rf ' . escapeshellarg($root));
    });

    require_once dirname(__DIR__, 2) . '/host-agent/lib/Sessions.php';
    $GLOBALS['AL_ROOT'] = $root;

    return $root;
}

function al_root(): string
{
    return (string)$GLOBALS['AL_ROOT'];
}

function al_group(string $title, callable $body): void
{
    fwrite(STDOUT, "{$title}\n");
    try {
        $body();
    } catch (Throwable $e) {
        assert_true(false, "{$title}: the group threw " . get_class($e) . ': ' . $e->getMessage());
    }
}

/** A brand new sessions and ledger database (SqliteDb caches its connection per path), so every group starts empty. */
function al_fresh(): void
{
    static $n = 0;
    $n++;
    putenv('SESSIONS_SQLITE_FILE=' . al_root() . "/sessions-{$n}.sqlite");
    putenv('LEDGER_SQLITE_FILE=' . al_root() . "/ledger-{$n}.sqlite");
    putenv('SESSIONEER_DEBUG');
    putenv('SESSIONEER_STEP_CMD_TIMEOUT_SECONDS');
    @unlink(al_root() . '/steps.log');
    al_claims('[]');
}

// ---- fake Dibs --------------------------------------------------------------------------------------------------------

/** @param array<int|string, mixed> $docs reply per Dibs id (see tests/fixtures/loose_ends_step_cmd.php) */
function al_dibs(array $docs): void
{
    file_put_contents(al_root() . '/steps.json', json_encode((object)$docs, JSON_THROW_ON_ERROR));
    putenv('SESSIONEER_STEP_CMD=' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/fixtures/loose_ends_step_cmd.php'));
    @unlink(al_root() . '/steps.log');
}

function al_dibs_off(): void
{
    putenv('SESSIONEER_STEP_CMD');
    @unlink(al_root() . '/steps.log');
}

/** @return list<string> ids read through the step command, in order */
function al_reads(): array
{
    $lines = array_values(array_filter(explode("\n", (string)@file_get_contents(al_root() . '/steps.log'))));

    return array_map(static fn (string $l): string => (string)(explode("\t", $l)[1] ?? ''), $lines);
}

/**
 * A raw Dibs payload as SESSIONEER_STEP_CMD prints it.
 *
 * @param array<int, string> $children id => OPEN|CLOSED
 * @param list<array<string, mixed>> $comments
 * @return array<string, mixed>
 */
function al_doc(int $id, string $state = 'OPEN', ?array $parent = null, array $children = [], array $comments = [], mixed $body = null): array
{
    $doc = ['id' => $id, 'state' => $state, 'title' => "Doc {$id}"];
    if ($parent !== null) {
        $doc['parent'] = $parent;
    }
    if ($children !== []) {
        $doc['children'] = array_map(static fn (int $cid, string $s): array => ['id' => $cid, 'state' => $s, 'title' => "Step {$cid}"], array_keys($children), $children);
    }
    if ($body !== null) {
        $doc['body'] = $body;
    }
    $doc['comments'] = ['items' => $comments];

    return $doc;
}

/** @return array<string, mixed> */
function al_comment(int $id, string $body, int $at): array
{
    return ['id' => $id, 'body' => $body, 'createdAt' => gmdate('Y-m-d\TH:i:s\Z', $at)];
}

// ---- fake claims command ---------------------------------------------------------------------------------------------

/** Points SESSIONEER_CLAIMS_CMD at a script that logs its argument and prints $stdout with exit $exit. */
function al_claims(string $stdout, int $exit = 0): void
{
    $script = al_root() . '/claims-cmd';
    file_put_contents($script, "#!/bin/sh\nprintf '%s\\n' \"\$1\" >> " . escapeshellarg(al_root() . '/claims.log') . "\nprintf '%s' " . escapeshellarg($stdout) . "\nexit {$exit}\n");
    chmod($script, 0700);
    putenv('SESSIONEER_CLAIMS_CMD=' . $script);
    @unlink(al_root() . '/claims.log');
}

function al_claims_off(): void
{
    putenv('SESSIONEER_CLAIMS_CMD');
    @unlink(al_root() . '/claims.log');
}

/** @return list<string> the argument of every claims command run */
function al_claims_log(): array
{
    return array_values(array_filter(explode("\n", (string)@file_get_contents(al_root() . '/claims.log')), static fn (string $l): bool => $l !== ''));
}

// ---- sessions ----------------------------------------------------------------------------------------------------------

/**
 * A tracked session. Options: agent (claude), status (idle; null = no status row), task (sidecar task_id), ledger_task
 * (ledger task_id only), task_events (list of [value, at]), first_seen (ledger first_seen_at, default 1 h ago),
 * spawned_at (default 1 h ago), parent (launcher session name: spawned_by), title (custom title), runtime (headless),
 * no_ledger (delete the ledger row afterwards).
 *
 * @param array<string, mixed> $o
 */
function al_seed(string $name, ?string $conv, array $o = []): void
{
    $agent = $o['agent'] ?? 'claude';
    $now = time();
    if ($conv !== null && $conv !== '') {
        LaunchLedgerStore::upsert($agent, $conv, ['session_name' => $name], $o['first_seen'] ?? $now - 3600);
    }
    $data = ['workdir' => '/w/' . $name, 'spawned_at' => $o['spawned_at'] ?? $now - 3600, 'agent_session_id' => $conv, 'spawned_by_app' => true,
        'agent' => $agent, 'runtime' => $o['runtime'] ?? 'headless', 'profile' => null];
    if (isset($o['parent'])) {
        $parent = SidecarStore::read_sidecar($o['parent']);
        $data['spawned_by'] = ['agent' => 'claude', 'profile' => null, 'agent_session_id' => (string)($parent['agent_session_id'] ?? ('conv-' . $o['parent'])), 'name' => $o['parent']];
    }
    if (array_key_exists('task', $o)) {
        $data['task_id'] = $o['task'];
    }
    SidecarStore::write_sidecar($name, $data);
    $status = array_key_exists('status', $o) ? $o['status'] : 'idle';
    if ($status !== null) {
        SessionStatusStore::write_status($name, ['status' => $status, 'mode' => 'default']);
    }
    if (isset($o['title'])) {
        SidecarStore::set_custom_title($name, $o['title']);
    }
    if ($conv === null || $conv === '') {
        return;
    }
    if (isset($o['ledger_task'])) {
        LaunchLedgerStore::upsert($agent, $conv, ['task_id' => $o['ledger_task']]);
    }
    foreach ($o['task_events'] ?? [] as [$value, $at]) {
        LaunchLedgerStore::record_event($agent, $conv, 'task', (string)$value, $at);
    }
    if (!empty($o['no_ledger'])) {
        al_ledger_pdo()->prepare('DELETE FROM launch_ledger WHERE agent = ? AND conversation_id = ?')->execute([$agent, $conv]);
    }
}

function al_ledger_pdo(): PDO
{
    LaunchLedgerStore::read('claude', 'al-warmup');
    $pdo = new PDO('sqlite:' . Config::ledger_sqlite_path());
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('PRAGMA busy_timeout=5000');

    return $pdo;
}

/** finish_requested_at as read_sidecar returns it, '<missing key>' when the key is absent, '<no sidecar>' without a row. */
function al_flag(string $name): mixed
{
    $row = SidecarStore::read_sidecar($name);
    if ($row === null) {
        return '<no sidecar>';
    }

    return array_key_exists('finish_requested_at', $row) ? $row['finish_requested_at'] : '<missing key>';
}

/** One read_sidecar key, '<missing key>' when absent, '<no sidecar>' without a row. */
function al_key(string $name, string $key): mixed
{
    $row = SidecarStore::read_sidecar($name);
    if ($row === null) {
        return '<no sidecar>';
    }

    return array_key_exists($key, $row) ? $row[$key] : '<missing key>';
}

/** Flags $name for archiving with the conversation it currently holds (what finish() records). */
function al_request_finish(string $name, int $at, ?string $conversation = null): void
{
    $conversation ??= (string)(SidecarStore::read_sidecar($name)['agent_session_id'] ?? '');
    SidecarStore::set_finish_requested($name, $at, $conversation);
}

function al_title(string $name): ?string
{
    return SidecarStore::custom_titles()[$name] ?? null;
}

/** @return list<array{0: int, 1: string, 2: ?string}> plan_id, reason, marked_by */
function al_marks(): array
{
    $rows = array_map(static fn (array $r): array => [(int)$r['plan_id'], (string)$r['reason'], $r['marked_by']], PlanStallStore::all());
    usort($rows, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

    return $rows;
}

/** @return array{0: int, 1: string, 2: ?string}|null */
function al_mark(int $planId): ?array
{
    foreach (al_marks() as $m) {
        if ($m[0] === $planId) {
            return $m;
        }
    }

    return null;
}

/** @return list<array{kind:string, detail:string, reported_at:int}> */
function al_reports(string $child): array
{
    return ParentNotifyStore::reports($child);
}

/**
 * Calls a static method of a class that may not exist yet; a missing method or a throw becomes a marker array.
 *
 * @param list<mixed> $args
 */
function al_call(string $class, string $method, array $args): mixed
{
    if (!is_callable([$class, $method])) {
        return ['<missing>' => "{$class}::{$method}"];
    }
    try {
        return call_user_func_array([$class, $method], $args);
    } catch (Throwable $e) {
        return ['<threw>' => get_class($e) . ': ' . $e->getMessage()];
    }
}

/** @return list<string> */
function al_keys(mixed $value): array
{
    if (!is_array($value)) {
        return ['<not an array: ' . substr((string)json_encode($value), 0, 200) . '>'];
    }
    $keys = array_map('strval', array_keys($value));
    sort($keys);

    return $keys;
}

function al_dump(mixed $value): string
{
    return substr((string)json_encode($value, JSON_UNESCAPED_SLASHES), 0, 400);
}

function al_field(mixed $value, string $key): mixed
{
    return is_array($value) && array_key_exists($key, $value) ? $value[$key] : '<missing>';
}
