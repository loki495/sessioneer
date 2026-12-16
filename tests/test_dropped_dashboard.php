<?php
declare(strict_types=1);

/**
 * The dashboard's "Dropped work" data on the host (HostAgent\Launch\DroppedDashboardService and the `dropped_work` key of
 * the `list` reply). Written before the implementation, from the Contract only; everything runs on an isolated HOME_ROOT,
 * sessions database, sidecar dir and CACHE_DIR, with stub SESSIONEER_DROPPED_CMD / SESSIONEER_CLAIMS_CMD commands
 * (tests/fixtures/dropped_cmd.php, dropped_claims.php), temp git repos and no tmux, manager, network or real Dibs. The
 * background refresh (fork + exec) is not tested: snapshot(false) and refresh() are called directly, and the cache is
 * pre-seeded before any `list` call so the list never forks. Intent notes per group:
 *  - off: with SESSIONEER_DROPPED_CMD unset or blank snapshot() is null and the list reply has no `dropped_work` key;
 *  - cold cache: nothing is shown (ok false, no items), never a false list, and snapshot() never runs the slow command;
 *  - refresh: runs DroppedService once and caches the compact items, with exactly the contract keys, no conversation id
 *    and no `resume` shell command, can_resume true only with a workdir (any old agent), git null without a work tree;
 *  - list key: the reply carries the cached snapshot, does not re-run the command, and is absent when the feature is off;
 *  - fail closed: a failing command, wrong output shape or failing claims check caches a failed entry, which replaces a
 *    good list, so an error shows nothing;
 *  - forget and TTL: forget() deletes the entry; an entry older than DROPPED_DASHBOARD_CACHE_SECONDS (default 60) is a miss;
 *  - never throws: refresh() and forget() swallow an unwritable cache directory or an unset command.
 */

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/lib/assert.php';
require __DIR__ . '/lib/inbox.php';

use HostAgent\Launch\DroppedDashboardService;
use HostAgent\Stores\JsonCacheStore;

$root = realpath(sys_get_temp_dir()) . '/sessioneer-test-dropped-dash-' . bin2hex(random_bytes(6));
mkdir($root . '/home/.claude/projects/-fixture', 0700, true);
mkdir($root . '/sidecars', 0700, true);
mkdir($root . '/cache', 0700, true);
foreach ([
    'HOME' => $root . '/home', 'HOME_ROOT' => $root . '/home',
    'SESSIONS_SQLITE_FILE' => $root . '/sessions.sqlite', 'PUSH_SQLITE_FILE' => $root . '/push.sqlite',
    'SIDECAR_DIR' => $root . '/sidecars', 'CACHE_DIR' => $root . '/cache',
    'TMUX_SOCKET' => $root . '/tmux.sock', 'CLAUDE_HEADLESS_SOCKET' => $root . '/mgr.sock',
    'CLAUDE_BIN' => '/nonexistent/claude', 'CODEX_BIN' => '/nonexistent/codex',
    'CODEX_BRIDGE_SOCKET' => $root . '/missing-codex.sock', 'OPENCODE_DB_PATH' => $root . '/missing.db',
    'OPENCODE_AUTH_PATH' => $root . '/missing-auth.json', 'OPENCODE_SERVE_URL' => 'http://127.0.0.1:1',
    'OLLAMA_URL' => 'http://127.0.0.1:1',
    'SESSION_LIST_CACHE_TTL_SECONDS' => '0', 'SOCKET_CLIENT_FAIL_FAST_IF_ABSENT' => '1', 'HEADLESS_SYNC_SECONDS' => '0',
    'GIT_CONFIG_NOSYSTEM' => '1', 'GIT_TERMINAL_PROMPT' => '0',
    'GIT_AUTHOR_NAME' => 'Fixture', 'GIT_AUTHOR_EMAIL' => 'fixture@example.invalid',
    'GIT_COMMITTER_NAME' => 'Fixture', 'GIT_COMMITTER_EMAIL' => 'fixture@example.invalid',
    'DROPPED_STUB_STDOUT' => $root . '/dropped.out', 'DROPPED_STUB_LOG' => $root . '/dropped.log',
    'DROPPED_CLAIMS_SPEC' => $root . '/claims.json', 'DROPPED_CLAIMS_LOG' => $root . '/claims.log',
] as $key => $value) {
    putenv("{$key}={$value}");
}
foreach (['SESSIONEER_SELF', 'CODEX_THREAD_ID', 'CLAUDE_CONFIG_DIR', 'SESSIONEER_CLAIMS_CMD', 'SESSIONEER_DROPPED_CMD', 'DROPPED_STUB_EXIT', 'DROPPED_STUB_SLEEP', 'DROPPED_DASHBOARD_CACHE_SECONDS'] as $key) {
    putenv($key);
}
if (!str_starts_with(HostAgent\Services\Config::sessions_sqlite_path(), $root . '/') || !str_starts_with(HostAgent\Services\Config::cache_dir(), $root . '/')) {
    throw new RuntimeException('Refusing non-isolated state');
}
register_shutdown_function(static fn () => exec('rm -rf ' . escapeshellarg($root)));
require dirname(__DIR__) . '/host-agent/lib/Sessions.php';

/** @return string trimmed stdout of a git command run in $dir (array argv, never a shell) */
function git(string $dir, string ...$args): string
{
    $proc = proc_open(['git', '-C', $dir, ...$args], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = (string)stream_get_contents($pipes[1]);
    $err = (string)stream_get_contents($pipes[2]);
    if (proc_close($proc) !== 0) {
        throw new RuntimeException("git {$args[0]} failed in {$dir}: {$err}");
    }

    return trim($out);
}

function set_dropped(array|string $payload, int $exit = 0): void
{
    global $root;
    file_put_contents($root . '/dropped.out', is_string($payload) ? $payload : json_encode($payload));
    putenv('SESSIONEER_DROPPED_CMD=' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/fixtures/dropped_cmd.php'));
    putenv($exit === 0 ? 'DROPPED_STUB_EXIT' : "DROPPED_STUB_EXIT={$exit}");
}

function set_claims(string $default = '[]', int $exit = 0): void
{
    global $root;
    file_put_contents($root . '/claims.json', json_encode(['default' => ['stdout' => $default, 'exit' => $exit], 'ids' => []]));
    putenv('SESSIONEER_CLAIMS_CMD=' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/fixtures/dropped_claims.php'));
}

/** @return array<string, mixed> a Dibs dropped-list row */
function dibs_row(int $id, string $agentName, array $paths = [], array $over = []): array
{
    return $over + ['issueId' => $id, 'title' => "Task {$id}", 'temporary' => false, 'how' => 'lapsed', 'agentName' => $agentName,
        'lastSeenAt' => '2026-12-01T10:00:00Z', 'endedAt' => '2026-12-01T09:59:00Z', 'paths' => $paths];
}

function dropped_runs(): int
{
    global $root;

    return count(array_filter(explode("\n", (string)@file_get_contents($root . '/dropped.log')), static fn (string $l): bool => $l !== ''));
}

/** Moves the cache entry's write time back, as if it had been written $seconds ago. */
function age_cache(int $seconds): bool
{
    $path = JsonCacheStore::path('dropped_work');
    $doc = json_decode((string)@file_get_contents($path), true);
    if (!is_array($doc) || !isset($doc['fetched_at'])) {
        return false;
    }
    $doc['fetched_at'] = (float)$doc['fetched_at'] - $seconds;

    return file_put_contents($path, json_encode($doc)) !== false;
}

const FAILED = ['ok' => false, 'items' => []];
const ITEM_KEYS = ['agent', 'can_resume', 'git', 'how', 'last_seen_at', 'task_id', 'title', 'workdir'];

$repo = $root . '/work/repo';
$plain = $root . '/work/plain';
mkdir($repo, 0700, true);
mkdir($plain, 0700, true);
git($repo, 'init', '-q', '-b', 'main');
file_put_contents($repo . '/a.txt', "one\n");
git($repo, 'add', 'a.txt');
git($repo, 'commit', '-q', '-m', 'first');
file_put_contents($repo . '/a.txt', "two\n");

$good = [
    dibs_row(101, 'claude:alpha:conv-aaa-101', [$repo], ['title' => 'Fix <b>the</b> "login" & more', 'how' => 'abandoned']),
    dibs_row(102, 'codex:beta:conv-bbb-102', [$plain]),
    dibs_row(103, 'claude:gamma:conv-ccc-103', []),
];

/** A key's value, 'missing' only when the key is absent: null is a real answer here. */
function field(mixed $row, string $key): mixed
{
    return is_array($row) && array_key_exists($key, $row) ? $row[$key] : 'missing';
}

/** @return array<int, array<string, mixed>> the items of a snapshot by task id */
function by_task(?array $snapshot): array
{
    $rows = [];
    foreach ($snapshot['items'] ?? [] as $row) {
        $rows[$row['task_id']] = $row;
    }

    return $rows;
}

inbox_group('off: no command, no feature', static function (): void {
    assert_true(class_exists(DroppedDashboardService::class), 'HostAgent\Launch\DroppedDashboardService exists');
    assert_equal(null, DroppedDashboardService::snapshot(false), 'command unset: snapshot is null');
    putenv('SESSIONEER_DROPPED_CMD=   ');
    assert_equal(null, DroppedDashboardService::snapshot(false), 'blank command: snapshot is null');
    putenv('SESSIONEER_DROPPED_CMD');
    $reply = dispatch_action(['action' => 'list']);
    assert_equal(true, $reply['ok'] ?? null, 'the list still works');
    assert_true(!array_key_exists('dropped_work', $reply), 'and has no dropped_work key at all (not even null)');
    assert_equal(0, dropped_runs(), 'the command was never run');
});

inbox_group('cold cache: nothing is shown and nothing slow runs', static function (): void {
    global $good;
    set_dropped($good);
    set_claims();
    assert_equal(FAILED, DroppedDashboardService::snapshot(false), 'a cold cache is {ok: false, items: []}');
    assert_equal(0, dropped_runs(), 'snapshot() did not run the Dibs command inline');
});

inbox_group('refresh: the compact items', static function () use ($repo, $plain): void {
    global $good;
    set_dropped($good);
    set_claims();
    $before = dropped_runs();
    DroppedDashboardService::refresh();
    assert_equal(1, dropped_runs() - $before, 'refresh() runs the dropped command once');
    $snapshot = DroppedDashboardService::snapshot(false);
    assert_equal(true, $snapshot['ok'] ?? null, 'the snapshot is ok');
    assert_true(is_int($snapshot['fetched_at'] ?? null) && abs($snapshot['fetched_at'] - time()) < 10, 'with an integer fetched_at that is now');
    assert_equal(3, count($snapshot['items'] ?? []), 'three items');
    assert_equal($before + 1, dropped_runs(), 'reading the snapshot did not run the command again');
    foreach ($snapshot['items'] as $row) {
        $keys = array_keys($row);
        sort($keys);
        assert_equal(ITEM_KEYS, $keys, "item {$row['task_id']}: exactly the contract keys");
        assert_true(is_int($row['task_id']) && is_string($row['title']) && is_string($row['how']) && is_string($row['agent']) && is_bool($row['can_resume']), "item {$row['task_id']}: field types");
    }
    $items = by_task($snapshot);
    assert_equal('Fix <b>the</b> "login" & more', $items[101]['title'] ?? null, 'the title is kept as it is (escaping is the page\'s job)');
    assert_equal('abandoned', $items[101]['how'] ?? null, 'how');
    assert_equal('claude', $items[101]['agent'] ?? null, 'agent');
    assert_equal('2026-12-01T10:00:00Z', $items[101]['last_seen_at'] ?? null, 'last_seen_at');
    assert_equal($repo, $items[101]['workdir'] ?? null, 'a claim path that is a directory is the workdir');
    assert_equal(true, $items[101]['can_resume'] ?? null, 'a workdir means can_resume');
    assert_equal('main', $items[101]['git']['branch'] ?? null, 'git.branch');
    assert_equal(1, $items[101]['git']['dirty'] ?? null, 'git.dirty counts the modified file');
    assert_equal(1, $items[101]['git']['unpushed'] ?? null, 'git.unpushed counts the commit that is on no remote');
    $facts = HostAgent\Services\GitFactsService::facts($repo);
    assert_equal([$facts['branch'], $facts['dirty'], $facts['unpushed']], [$items[101]['git']['branch'] ?? null, $items[101]['git']['dirty'] ?? null, $items[101]['git']['unpushed'] ?? null], 'the git numbers are GitFactsService::facts');
    assert_equal('codex', $items[102]['agent'] ?? null, 'an old Codex session is listed as codex');
    assert_equal($plain, $items[102]['workdir'] ?? null, 'with its workdir');
    assert_equal(true, $items[102]['can_resume'] ?? null, 'and can be resumed: the new worker is always Claude, whatever the old agent');
    assert_equal(null, field($items[102] ?? null, 'git'), 'a directory outside any work tree has git null');
    assert_equal(null, field($items[103] ?? null, 'workdir'), 'no claim path and no transcript: workdir null');
    assert_equal(false, $items[103]['can_resume'] ?? null, 'and can_resume false');
    assert_equal(null, field($items[103] ?? null, 'git'), 'and git null');
    $json = (string)json_encode($snapshot);
    foreach (['conv-aaa-101', 'conv-bbb-102', 'conversation_id', 'sessioneer --agent', '--resume', '"resume"', 'workdir_source'] as $leak) {
        assert_true(!str_contains($json, $leak), "the snapshot does not leak {$leak}");
    }
});

inbox_group('list action: the dropped_work key', static function (): void {
    global $good;
    set_dropped($good);
    set_claims();
    DroppedDashboardService::refresh();
    $runs = dropped_runs();
    $snapshot = DroppedDashboardService::snapshot(false);
    $reply = dispatch_action(['action' => 'list']);
    assert_equal(true, $reply['ok'] ?? null, 'the list is ok');
    assert_true(array_key_exists('dropped_work', $reply), 'the reply has dropped_work');
    assert_equal($snapshot, $reply['dropped_work'] ?? null, 'it is the cached snapshot, unchanged');
    assert_equal(3, count($reply['dropped_work']['items'] ?? []), 'with the three items');
    assert_true(array_key_exists('inbox_config', $reply) && array_key_exists('sessions', $reply), 'next to the old keys');
    assert_equal($runs, dropped_runs(), 'the list did not run the slow command');
    $direct = sessioneer_with_inbox(['ok' => true, 'sessions' => []], false);
    assert_equal($snapshot, $direct['dropped_work'] ?? null, 'sessioneer_with_inbox() adds the same key');
    putenv('SESSIONEER_DROPPED_CMD');
    $off = dispatch_action(['action' => 'list']);
    assert_true(!array_key_exists('dropped_work', $off), 'with the command unset again, a cached list is not shown (key absent)');
    set_dropped($good);
});

inbox_group('fail closed: an error shows nothing, never a false list', static function (): void {
    global $good;
    set_claims();
    $reply = static fn (): mixed => dispatch_action(['action' => 'list'])['dropped_work'] ?? 'missing';
    set_dropped($good);
    DroppedDashboardService::refresh();
    assert_equal(3, count(DroppedDashboardService::snapshot(false)['items'] ?? []), 'precondition: a good list is cached');

    foreach ([
        'a failing command' => ['whatever', 3],
        'output that is not JSON' => ['not json at all', 0],
        'a JSON string' => ['"hello"', 0],
        'an object without items' => ['{"foo": 1}', 0],
        'rows of the wrong shape' => ['[{"issueId": "x", "agentName": 5}]', 0],
    ] as $label => [$stdout, $exit]) {
        set_dropped($good);
        DroppedDashboardService::refresh();
        set_dropped($stdout, $exit);
        DroppedDashboardService::refresh();
        assert_equal(FAILED, DroppedDashboardService::snapshot(false), "{$label}: the cached entry is {ok: false, items: []}, the earlier good list does not linger");
        assert_equal(FAILED, $reply(), "{$label}: and so is the list reply");
    }

    set_dropped($good);
    set_claims('[]', 1);
    DroppedDashboardService::refresh();
    assert_equal(FAILED, DroppedDashboardService::snapshot(false), 'a failing claims check: ok false, no items');
    set_claims();
    DroppedDashboardService::refresh();
    assert_equal(true, DroppedDashboardService::snapshot(false)['ok'] ?? null, 'and the next good refresh recovers');
    set_dropped([]);
    DroppedDashboardService::refresh();
    assert_equal(['ok' => true, 'items' => []], array_intersect_key((array)DroppedDashboardService::snapshot(false), ['ok' => 1, 'items' => 1]), 'an empty dropped list is ok with no items (not a failure)');
});

inbox_group('forget() and the cache lifetime', static function (): void {
    global $good;
    set_dropped($good);
    set_claims();
    DroppedDashboardService::refresh();
    assert_equal(true, DroppedDashboardService::snapshot(false)['ok'] ?? null, 'precondition: cached');
    DroppedDashboardService::forget();
    assert_equal(FAILED, DroppedDashboardService::snapshot(false), 'forget() makes the next read cold');
    assert_true(!is_file(JsonCacheStore::path('dropped_work')), 'and removes the cache file');
    DroppedDashboardService::forget();
    assert_equal(FAILED, DroppedDashboardService::snapshot(false), 'forget() with nothing cached is harmless');

    DroppedDashboardService::refresh();
    assert_true(age_cache(30), 'an entry 30 s old (aged by hand)');
    assert_equal(true, DroppedDashboardService::snapshot(false)['ok'] ?? null, 'is still inside the default 60 s TTL');
    assert_true(age_cache(100), 'an entry 130 s old');
    assert_equal(FAILED, DroppedDashboardService::snapshot(false), 'is a miss under the default TTL');
    putenv('DROPPED_DASHBOARD_CACHE_SECONDS=300');
    assert_equal(true, DroppedDashboardService::snapshot(false)['ok'] ?? null, 'DROPPED_DASHBOARD_CACHE_SECONDS=300 keeps it');
    putenv('DROPPED_DASHBOARD_CACHE_SECONDS=10');
    assert_equal(FAILED, DroppedDashboardService::snapshot(false), 'DROPPED_DASHBOARD_CACHE_SECONDS=10 expires it');
    putenv('DROPPED_DASHBOARD_CACHE_SECONDS');

    set_dropped('broken', 3);
    DroppedDashboardService::refresh();
    assert_equal(FAILED, DroppedDashboardService::snapshot(false), 'a cached failure reads as the failed shape');
    set_dropped($good);
    assert_equal(FAILED, DroppedDashboardService::snapshot(false), 'and is a hit: nothing re-runs the command until the entry expires');
    age_cache(120);
    assert_equal(FAILED, DroppedDashboardService::snapshot(false), 'once expired it is cold again (still nothing shown)');
});

inbox_group('never throws', static function () use ($root): void {
    global $good;
    set_dropped($good);
    set_claims();
    file_put_contents($root . '/not-a-dir', 'x');
    putenv('CACHE_DIR=' . $root . '/not-a-dir');
    $threw = null;
    try {
        DroppedDashboardService::refresh();
        DroppedDashboardService::forget();
    } catch (\Throwable $e) {
        $threw = get_class($e) . ': ' . $e->getMessage();
    }
    assert_equal(null, $threw, 'refresh() and forget() with an unwritable CACHE_DIR do not throw');
    putenv('CACHE_DIR=' . $root . '/cache');
    putenv('SESSIONEER_DROPPED_CMD');
    $threw = null;
    try {
        DroppedDashboardService::refresh();
    } catch (\Throwable $e) {
        $threw = get_class($e) . ': ' . $e->getMessage();
    }
    assert_equal(null, $threw, 'refresh() with the command unset does not throw');
    assert_equal(null, DroppedDashboardService::snapshot(false), 'and the feature stays off');
});

test_exit();
