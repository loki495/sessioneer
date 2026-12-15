<?php
declare(strict_types=1);

/**
 * Shared rig for the `--adopt` host tests (test_adopt_service.php, test_adopt_launch.php): an isolated
 * environment, git helpers, and stubs for the four Dibs commands the host reads (tests/fixtures/adopt_stub.php).
 * Nothing here reaches a real Dibs, tmux, docker or `claude`. Every function is prefixed adopt_ so it cannot
 * collide with tests/lib/claude_headless.php.
 *
 * The including test sets $GLOBALS['adopt_root'] through adopt_env() and requires host-agent/lib/Sessions.php
 * itself (top level, so its functions are defined globally).
 */

const ADOPT_PLAN = 800;

/** command kind => the environment variable that holds it */
const ADOPT_VARS = [
    'step' => 'SESSIONEER_STEP_CMD',
    'live' => 'SESSIONEER_LIVE_CLAIMS_CMD',
    'dropped' => 'SESSIONEER_DROPPED_CMD',
    'claims' => 'SESSIONEER_CLAIMS_CMD',
];

/** Points every path the host agent resolves at a temp root; returns the root. */
function adopt_env(string $name): string
{
    $root = realpath(sys_get_temp_dir()) . '/sessioneer-test-' . $name . '-' . bin2hex(random_bytes(6));
    mkdir($root . '/home/.claude/projects/-fixture', 0700, true);
    mkdir($root . '/sidecars', 0700, true);
    mkdir($root . '/cache', 0700, true);
    mkdir($root . '/work', 0700, true);
    $GLOBALS['adopt_root'] = $root;
    foreach ([
        'HOME' => $root . '/home', 'HOME_ROOT' => $root . '/home',
        'SESSIONS_SQLITE_FILE' => $root . '/sessions.sqlite', 'PUSH_SQLITE_FILE' => $root . '/push.sqlite',
        'SIDECAR_DIR' => $root . '/sidecars', 'CACHE_DIR' => $root . '/cache',
        'TMUX_SOCKET' => $root . '/tmux.sock', 'CLAUDE_HEADLESS_SOCKET' => $root . '/mgr.sock',
        'CLAUDE_BIN' => __DIR__ . '/../fixtures/fake_claude', 'CODEX_BIN' => '/nonexistent/codex',
        'CODEX_BRIDGE_SOCKET' => $root . '/missing-codex.sock', 'OPENCODE_DB_PATH' => $root . '/missing.db',
        'OPENCODE_AUTH_PATH' => $root . '/missing-auth.json', 'OPENCODE_SERVE_URL' => 'http://127.0.0.1:1',
        'SESSION_LIST_CACHE_TTL_SECONDS' => '0', 'SOCKET_CLIENT_FAIL_FAST_IF_ABSENT' => '1',
        'GIT_CONFIG_NOSYSTEM' => '1', 'GIT_TERMINAL_PROMPT' => '0',
        'GIT_AUTHOR_NAME' => 'Fixture', 'GIT_AUTHOR_EMAIL' => 'fixture@example.invalid',
        'GIT_COMMITTER_NAME' => 'Fixture', 'GIT_COMMITTER_EMAIL' => 'fixture@example.invalid',
    ] as $key => $value) {
        putenv("{$key}={$value}");
    }
    foreach (['SESSIONEER_SELF', 'CODEX_THREAD_ID', 'CLAUDE_CONFIG_DIR', ...array_values(ADOPT_VARS), 'SESSIONEER_STEP_CMD_TIMEOUT_SECONDS'] as $key) {
        putenv($key);
    }
    if (!str_starts_with(HostAgent\Services\Config::sessions_sqlite_path(), $root . '/') || !str_starts_with(HostAgent\Services\Config::sidecar_dir(), $root . '/')) {
        fwrite(STDERR, "REFUSING TO RUN: configuration resolves to the real host.\n");
        exit(1);
    }

    return $root;
}

/** @return string trimmed stdout of a git command run in $dir (array argv, never a shell) */
function adopt_git(string $dir, string ...$args): string
{
    $proc = proc_open(['git', '-C', $dir, ...$args], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = (string)stream_get_contents($pipes[1]);
    $err = (string)stream_get_contents($pipes[2]);
    if (proc_close($proc) !== 0) {
        throw new RuntimeException("git {$args[0]} failed in {$dir}: {$err}");
    }

    return trim($out);
}

/** A directory under the temp root's work/ folder; with $repo it is a git repo with one commit. */
function adopt_dir(string $name, bool $repo = false): string
{
    $dir = $GLOBALS['adopt_root'] . '/work/' . $name;
    mkdir($dir, 0700, true);
    if ($repo) {
        adopt_git($dir, 'init', '-q', '-b', 'main');
        file_put_contents($dir . '/f.txt', 'x');
        adopt_git($dir, 'add', 'f.txt');
        adopt_git($dir, 'commit', '-q', '-m', 'init');
    }

    return $dir;
}

/**
 * Installs the stub for one Dibs command. $ids maps an appended argument (step id, conversation id) to
 * ['stdout' => string, 'exit' => int]; every other call gets $default / $defaultExit.
 *
 * @param array<string, array{stdout: string, exit?: int, sleep?: int}> $ids
 */
function adopt_stub(string $kind, array $ids = [], string $default = '[]', int $defaultExit = 0): void
{
    $root = $GLOBALS['adopt_root'];
    file_put_contents("{$root}/stub-{$kind}.json", json_encode(['default' => ['stdout' => $default, 'exit' => $defaultExit], 'ids' => $ids]));
    putenv(ADOPT_VARS[$kind] . '=' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../fixtures/adopt_stub.php') . ' ' . escapeshellarg("{$root}/stub-{$kind}.json") . ' ' . escapeshellarg("{$root}/stub-{$kind}.log"));
}

/** Makes a command print $stdout and exit $exit for every call. */
function adopt_stub_raw(string $kind, string $stdout, int $exit = 0): void
{
    adopt_stub($kind, [], $stdout, $exit);
}

/** Replaces the answer for one appended argument in an installed stub (the environment variable stays). */
function adopt_patch_stub(string $kind, string $id, array $answer): void
{
    $file = $GLOBALS['adopt_root'] . "/stub-{$kind}.json";
    $spec = json_decode((string)file_get_contents($file), true);
    $spec['ids'][$id] = $answer;
    file_put_contents($file, json_encode($spec));
}

function adopt_unset(string $kind): void
{
    putenv(ADOPT_VARS[$kind]);
}

/** @return list<array{argc: int, id: string}> every call the stub of $kind has seen */
function adopt_log(string $kind): array
{
    $rows = [];
    foreach (explode("\n", (string)@file_get_contents($GLOBALS['adopt_root'] . "/stub-{$kind}.log")) as $line) {
        if ($line !== '') {
            [$argc, $id] = explode("\t", $line, 2) + [1 => ''];
            $rows[] = ['argc' => (int)$argc, 'id' => $id];
        }
    }

    return $rows;
}

function adopt_clear_logs(): void
{
    foreach (array_keys(ADOPT_VARS) as $kind) {
        @unlink($GLOBALS['adopt_root'] . "/stub-{$kind}.log");
    }
}

/** @return array<string, mixed> a live-claims row */
function adopt_live(int $issueId, string $agentName, ?bool $alive = true): array
{
    return ['issueId' => $issueId, 'agentName' => $agentName] + ($alive === null ? [] : ['isCurrentlyAlive' => $alive]);
}

/** @return array<string, mixed> a dropped-command row (the shape of --dropped) */
function adopt_dropped_row(int $issueId, string $agentName, array $over = []): array
{
    return $over + ['issueId' => $issueId, 'title' => "Dropped {$issueId}", 'temporary' => false, 'how' => 'lapsed', 'agentName' => $agentName,
        'lastSeenAt' => '2026-12-01T10:00:00Z', 'endedAt' => '2026-12-01T09:59:00Z', 'paths' => []];
}

/**
 * Arranges the whole Dibs side: the plan, its children, live claims, dropped rows and held conversations.
 *
 * @param list<array{id: int, title?: string, state?: string, blocked_by?: list<array{id: int, state: string}>}> $children in plan order
 * @param list<array<string, mixed>> $live
 * @param list<array<string, mixed>> $dropped
 * @param list<string> $held conversation ids for which the claims command reports a claim
 * @param array<string, mixed> $plan overrides for the plan's own step document
 */
function adopt_world(array $children, array $live = [], array $dropped = [], array $held = [], array $plan = [], int $planId = ADOPT_PLAN): void
{
    $planDoc = $plan + ['id' => $planId, 'title' => 'The plan title', 'state' => 'OPEN', 'children' => array_map(
        static fn (array $c): array => ['id' => $c['id'], 'title' => $c['title'] ?? "Step {$c['id']}", 'state' => $c['state'] ?? 'OPEN'],
        $children
    )];
    $steps = [(string)$planId => ['stdout' => json_encode($planDoc)]];
    foreach ($children as $c) {
        $steps[(string)$c['id']] = ['stdout' => json_encode(['id' => $c['id'], 'title' => $c['title'] ?? "Step {$c['id']}", 'state' => $c['state'] ?? 'OPEN',
            'step' => ['blockedBy' => $c['blocked_by'] ?? []]])];
    }
    adopt_stub('step', $steps, '', 1);
    adopt_stub('live', [], json_encode($live));
    adopt_stub('dropped', [], json_encode(['items' => $dropped]));
    adopt_stub('claims', array_fill_keys($held, ['stdout' => '[{"id":9}]']), '[]');
    adopt_clear_logs();
}

/** @return array<string, mixed> */
function adopt_child(int $id, string $state = 'OPEN', array $over = []): array
{
    return $over + ['id' => $id, 'state' => $state];
}

/** @param array<string, mixed> $reply @return array<string, mixed>|null the board entry of one step */
function adopt_row(array $reply, int $id): ?array
{
    foreach ($reply['board'] ?? [] as $row) {
        if (is_array($row) && (int)($row['id'] ?? 0) === $id) {
            return $row;
        }
    }

    return null;
}

/** @param array<string, mixed> $reply @return list<int> the board's step ids in order */
function adopt_board_ids(array $reply): array
{
    return array_map(static fn (array $row): int => (int)$row['id'], array_values(array_filter($reply['board'] ?? [], 'is_array')));
}

/** @return list<int> */
function adopt_ints(mixed $list): array
{
    return is_array($list) ? array_map('intval', array_values($list)) : [];
}

/** @return array<string, mixed> */
function adopt_call(array $extra = [], mixed $planId = ADOPT_PLAN): array
{
    return dispatch_action(['action' => 'launch_adopt', 'plan_id' => $planId] + $extra);
}
