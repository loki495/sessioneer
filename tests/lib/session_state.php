<?php

declare(strict_types=1);

/**
 * Shared by the test_session_state_*.php files: an isolated HOME, sidecar dir
 * and sessions db, and a runner that executes a real hook script against them.
 */

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/assert.php';

function state_env(string $label): string
{
    $root = sys_get_temp_dir() . "/sessioneer-test-state-{$label}-" . bin2hex(random_bytes(4));
    mkdir($root . '/home', 0700, true);
    mkdir($root . '/sidecars', 0700, true);

    foreach ([
        'HOME_ROOT' => $root . '/home',
        'SIDECAR_DIR' => $root . '/sidecars',
        'CACHE_DIR' => $root . '/cache',
        'SESSIONS_SQLITE_FILE' => $root . '/sessions.sqlite',
        'PUSH_SQLITE_FILE' => $root . '/push.sqlite',
        'LEDGER_SQLITE_FILE' => $root . '/ledger.sqlite',
        'HISTORY_SQLITE_FILE' => $root . '/history.sqlite',
        'TMUX_SOCKET' => $root . '/tmux/socket',
        'CLAUDE_HEADLESS_SOCKET' => $root . '/no-manager.sock',
        'CODEX_BRIDGE_SOCKET' => $root . '/no-codex.sock',
        'OPENCODE_SERVE_URL' => 'http://127.0.0.1:1',
        'OPENCODE_DB_PATH' => $root . '/no-opencode.db',
        'OLLAMA_URL' => 'http://127.0.0.1:1',
        'SOCKET_CLIENT_FAIL_FAST_IF_ABSENT' => '1',
        'SESSION_LIST_CACHE_TTL_SECONDS' => '0',
    ] as $key => $value) {
        putenv("{$key}={$value}");
    }

    register_shutdown_function(static fn () => exec('rm -rf ' . escapeshellarg($root)));

    return $root;
}

/**
 * Runs a hook script with the given stdin. The caller's own SESSIONEER_SELF /
 * SESSIONEER_SESSION_NAME are always removed first (the suite may itself run
 * inside a tracked session).
 *
 * @param array<string, mixed>|string $payload
 * @param array<string, string> $env
 * @return array{exit:int, stdout:string, stderr:string}
 */
function run_hook(string $script, array|string $payload, array $env = []): array
{
    $base = array_diff_key(getenv(), ['SESSIONEER_SELF' => 1, 'SESSIONEER_SESSION_NAME' => 1, 'CODEX_THREAD_ID' => 1]);
    $base['HOME'] = (string)getenv('HOME_ROOT');
    $process = proc_open(['php', dirname(__DIR__, 2) . '/host-agent/hooks/' . $script], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, null, $env + $base);
    fwrite($pipes[0], is_string($payload) ? $payload : (string)json_encode($payload));
    fclose($pipes[0]);
    $stdout = (string)stream_get_contents($pipes[1]);
    $stderr = (string)stream_get_contents($pipes[2]);

    return ['exit' => proc_close($process), 'stdout' => $stdout, 'stderr' => $stderr];
}

/** The stored value of one field, or null when the field is absent. */
function state_value(string $id, string $field): mixed
{
    return \HostAgent\Stores\SessionStateStore::read($id)[$field]['value'] ?? null;
}

function state_has(string $id, string $field): bool
{
    return array_key_exists($field, \HostAgent\Stores\SessionStateStore::read($id));
}
