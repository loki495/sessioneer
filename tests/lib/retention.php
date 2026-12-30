<?php
declare(strict_types=1);

// All retention tests use fresh files, and the only step command is our local fixture.
require_once __DIR__ . '/session_state.php';

use HostAgent\History\HistoryStore;
use HostAgent\Services\Config;
use HostAgent\Stores\LaunchLedgerStore;

const RET_NOW = 2000000000;
const RET_DAY = 86400;
$RET_ROOT = state_env('retention');
foreach ([
    'HISTORY_SNAPSHOT_DIR' => "$RET_ROOT/snapshots", 'CLAUDE_MANAGED_SETTINGS_FILE' => "$RET_ROOT/managed.json",
    'OPENCODE_AUTH_PATH' => "$RET_ROOT/no-auth", 'CLAUDE_BIN' => '/nonexistent/claude',
    'CODEX_BIN' => '/nonexistent/codex', 'SESSION_FLOW_THRESHOLDS' => "$RET_ROOT/no-thresholds",
    'STEP_STUB_LOG' => "$RET_ROOT/step.log", 'RET_STEP_MAP' => "$RET_ROOT/steps.json",
] as $key => $value) putenv("$key=$value");
foreach (['SESSIONEER_DEBUG', 'HISTORY_RETENTION_DAYS', 'SESSIONEER_STEP_CMD', 'SESSIONEER_STEP_CMD_TIMEOUT_SECONDS'] as $key) putenv($key);
ini_set('error_log', "$RET_ROOT/error.log");
foreach ([Config::ledger_sqlite_path(), Config::history_sqlite_path(), Config::history_snapshot_dir(), (string)getenv('HOME_ROOT'), (string)getenv('SIDECAR_DIR')] as $path) {
    if (!str_starts_with($path, $RET_ROOT . '/') || !str_starts_with($RET_ROOT, sys_get_temp_dir() . '/')) {
        throw new RuntimeException('Refusing non-temporary retention test path');
    }
}

function ret_call(string $class, string $method, mixed ...$args): mixed
{
    if (!is_callable([$class, $method])) return ['<missing>' => "$class::$method"];
    return $class::$method(...$args);
}

function ret_case(string $name, callable $fn): void
{
    echo "$name\n";
    try { $fn(); } catch (Throwable $e) { assert_true(false, "$name: " . get_class($e) . ': ' . $e->getMessage()); }
}

function ret_steps(array $steps): void
{
    file_put_contents((string)getenv('RET_STEP_MAP'), json_encode($steps, JSON_THROW_ON_ERROR));
    putenv('SESSIONEER_STEP_CMD=' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/fixtures/retention_step_cmd.php'));
    @unlink((string)getenv('STEP_STUB_LOG'));
}

function ret_closed(int $id, ?string $parent = null, ?int $at = null): array
{
    $row = ['id' => $id, 'state' => 'CLOSED', 'closing' => ['closedAt' => gmdate('c', $at ?? RET_NOW - 40 * RET_DAY)]];
    if ($parent !== null) $row['parent'] = ['state' => $parent];
    return $row;
}

function ret_seed(string $id, ?int $task = 1, bool $archived = true, bool $history = true, string $agent = 'claude', ?int $at = null): string
{
    $at ??= RET_NOW - 100;
    $path = $GLOBALS['RET_ROOT'] . '/' . $agent . '-' . $id . '.jsonl';
    file_put_contents($path, "original transcript $id\n");
    LaunchLedgerStore::upsert($agent, $id, ['task_id' => $task, 'title' => $id, 'session_name' => 'test-' . $id, 'transcript_path' => $path], $at);
    if ($archived) LaunchLedgerStore::mark_archived($agent, $id, 'test archive', $at);
    if ($history) ret_entry($agent, $id, $path, 1);
    return $path;
}

function ret_entry(string $agent, string $id, string $path, int $seq): void
{
    HistoryStore::write_batch(HistoryStore::db(), $agent, $id, [[
        'source_key' => 'fixture-' . $id, 'seq' => $seq, 'position' => $seq, 'generation' => 0,
        'role' => 'user', 'kind' => 'text', 'tool_name' => null, 'tool_use_id' => null,
        'at' => RET_NOW - 100, 'text' => 'retentionneedle', 'full_chars' => 15, 'trimmed' => false,
    ]], ['path' => $path, 'profile' => null, 'inode' => 1, 'offset' => 42, 'line' => $seq,
        'generation' => 0, 'size' => 42, 'mtime' => RET_NOW - 100, 'tail_hash' => 'testhash'], RET_NOW - 100);
}

function ret_action(string $action, string $id = '', array $extra = []): array
{
    require_once dirname(__DIR__, 2) . '/host-agent/lib/Sessions.php';
    return dispatch_action($extra + ['action' => $action, 'agent' => 'claude', 'conversation_id' => $id]);
}

function ret_rows(): array
{
    return array_column(ret_action('retention_list')['conversations'] ?? [], null, 'conversation_id');
}
