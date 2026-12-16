<?php
declare(strict_types=1);

/**
 * The host action `dropped_resume` (HostAgent\Launch\DroppedResumeService::resume), the one-tap "Resume in new worker" of the
 * dashboard's Dropped work group. Written before the implementation, from the Contract only. Everything runs on an
 * isolated HOME_ROOT, sessions database, sidecar dir and CACHE_DIR with injected dependencies (launch, quota, park,
 * dropped): no real launch, no tmux, no model call, no real Dibs. Intent notes per group:
 *  - request: only a digits-only id of 1 to 10 digits without a leading zero is accepted; nothing else from the client
 *    (workdir, conversation id, command, model) reaches the launch, and a bad id is refused before any lock file,
 *    re-resolve, quota read or launch;
 *  - off: SESSIONEER_DROPPED_CMD unset or blank refuses and launches nothing;
 *  - lock: a flock on <CACHE_DIR>/dropped-resume-<id>.lock held by another caller refuses "already being started",
 *    other ids are not blocked, and the lock is free again once the call returns (success or any refusal);
 *  - bound: a tracked session already bound to the step refuses "already has a worker" before the slow re-resolve;
 *  - re-resolve: the dropped list is read fresh; a failure refuses with its message, an id that is not listed refuses
 *    "no longer dropped"; the launch workdir is the fresh item's, only when it is an existing absolute directory;
 *  - quota: claude/personal at or over the park line refuses naming quota; a missing or unreadable reading does not;
 *  - launch: called with exactly {step_id, launch: true[, workdir]}; the reply comes back unchanged and the dashboard
 *    cache is forgotten only after a successful launch;
 *  - repeats: two taps start one worker (second refused as already bound), a failed launch can be retried, and two real
 *    parallel processes start exactly one.
 */

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/lib/assert.php';
require __DIR__ . '/lib/inbox.php';

use HostAgent\Launch\DroppedResumeService;
use HostAgent\Stores\JsonCacheStore;
use HostAgent\Stores\SidecarStore;

$root = realpath(sys_get_temp_dir()) . '/sessioneer-test-dropped-resume-' . bin2hex(random_bytes(6));
mkdir($root . '/home/.claude/projects/-fixture', 0700, true);
mkdir($root . '/sidecars', 0700, true);
mkdir($root . '/cache', 0700, true);
mkdir($root . '/work/wd', 0700, true);
foreach ([
    'HOME' => $root . '/home', 'HOME_ROOT' => $root . '/home',
    'SESSIONS_SQLITE_FILE' => $root . '/sessions.sqlite', 'PUSH_SQLITE_FILE' => $root . '/push.sqlite',
    'SIDECAR_DIR' => $root . '/sidecars', 'CACHE_DIR' => $root . '/cache',
    'TMUX_SOCKET' => $root . '/tmux.sock', 'CLAUDE_HEADLESS_SOCKET' => $root . '/mgr.sock',
    'CLAUDE_BIN' => '/nonexistent/claude', 'CODEX_BIN' => '/nonexistent/codex',
    'CODEX_BRIDGE_SOCKET' => $root . '/missing-codex.sock', 'OPENCODE_DB_PATH' => $root . '/missing.db',
    'OPENCODE_AUTH_PATH' => $root . '/missing-auth.json', 'OPENCODE_SERVE_URL' => 'http://127.0.0.1:1',
    'SESSION_LIST_CACHE_TTL_SECONDS' => '0', 'SOCKET_CLIENT_FAIL_FAST_IF_ABSENT' => '1', 'HEADLESS_SYNC_SECONDS' => '0',
    'GIT_CONFIG_NOSYSTEM' => '1', 'GIT_TERMINAL_PROMPT' => '0',
    'DROPPED_STUB_STDOUT' => $root . '/dropped.out', 'DROPPED_STUB_LOG' => $root . '/dropped.log',
    'DROPPED_CLAIMS_SPEC' => $root . '/claims.json', 'DROPPED_CLAIMS_LOG' => $root . '/claims.log',
] as $key => $value) {
    putenv("{$key}={$value}");
}
foreach (['SESSIONEER_SELF', 'CODEX_THREAD_ID', 'CLAUDE_CONFIG_DIR', 'SESSIONEER_CLAIMS_CMD', 'SESSIONEER_DROPPED_CMD', 'DROPPED_STUB_EXIT', 'DROPPED_STUB_SLEEP'] as $key) {
    putenv($key);
}
if (!str_starts_with(HostAgent\Services\Config::sessions_sqlite_path(), $root . '/') || !str_starts_with(HostAgent\Services\Config::cache_dir(), $root . '/')) {
    throw new RuntimeException('Refusing non-isolated state');
}
register_shutdown_function(static fn () => exec('rm -rf ' . escapeshellarg($root)));
require dirname(__DIR__) . '/host-agent/lib/Sessions.php';

const WD = '/work/wd';

/** What the injected dependencies saw. @var array{launch: list<array<string, mixed>>, quota: list<string>, dropped: int} $calls */
$calls = ['launch' => [], 'quota' => [], 'dropped' => 0];

function reset_calls(): void
{
    global $calls;
    $calls = ['launch' => [], 'quota' => [], 'dropped' => 0];
}

/** A DroppedService::list()-shaped item. @return array<string, mixed> */
function listed(int $id, ?string $workdir): array
{
    return ['task_id' => $id, 'title' => "Task {$id}", 'how' => 'lapsed', 'temporary' => false, 'agent' => 'claude', 'conversation_id' => "conv-{$id}",
        'last_seen_at' => '2026-12-01T10:00:00Z', 'ended_at' => '2026-12-01T09:59:00Z', 'workdir' => $workdir, 'workdir_source' => $workdir === null ? null : 'claim_path',
        'git' => null, 'resume' => $workdir === null ? null : 'sessioneer --agent claude --resume x'];
}

/**
 * Dependencies that record their calls. $over replaces any of: launch, quota, park, dropped; a key set to false is left out
 * of the array (so the default of the real class is used).
 *
 * @param array<string, mixed> $over
 * @return array<string, mixed>
 */
function deps(array $over = []): array
{
    global $root;
    $deps = [
        'launch' => static function (array $request): array {
            global $calls;
            $calls['launch'][] = $request;

            return ['ok' => true, 'name' => 'claude-headless-9001', 'packet' => 'Continue from the handoff in Dibs task ' . ($request['step_id'] ?? '?') . '.'];
        },
        'quota' => static function (string $key): ?array {
            global $calls;
            $calls['quota'][] = $key;

            return ['session_pct' => 10, 'week_pct' => 20];
        },
        'park' => 90,
        'dropped' => static function () use ($root): array {
            global $calls;
            $calls['dropped']++;

            return ['ok' => true, 'items' => [listed(101, $root . WD), listed(102, null), listed(103, '/relative/dir'), listed(104, $root . '/work/gone')], 'skipped' => []];
        },
    ];

    foreach ($over as $key => $value) {
        if ($value === false) {
            unset($deps[$key]);
        } else {
            $deps[$key] = $value;
        }
    }

    return $deps;
}

/** @param array<string, mixed> $request @param array<string, mixed> $over @return array<string, mixed> */
function resume(int|string|null $id, array $over = [], array $request = []): array
{
    $request = $request + ['action' => 'dropped_resume'];
    if ($id !== null) {
        $request['task_id'] = $id;
    }

    return DroppedResumeService::resume($request, deps($over));
}

function enable(): void
{
    putenv('SESSIONEER_DROPPED_CMD=true');
}

function has(string $needle, mixed $message): bool
{
    return is_string($message) && stripos($message, $needle) !== false;
}

/** @param array<string, mixed> $reply */
function assert_refused(array $reply, string $label, ?string $needle = null): void
{
    assert_equal(false, $reply['ok'] ?? null, "{$label}: ok is false");
    assert_true(is_string($reply['message'] ?? null) && $reply['message'] !== '' && !preg_match('/unknown action/i', $reply['message']), "{$label}: a message says why");
    if ($needle !== null) {
        assert_true(has($needle, $reply['message'] ?? null), "{$label}: the message names the cause ({$needle}); got " . json_encode($reply['message'] ?? null));
    }
}

function assert_no_launch(string $label): void
{
    global $calls;
    assert_equal([], $calls['launch'], "{$label}: nothing was launched");
}

/** True when nobody holds the id's lock (the test can take it, non-blocking). */
function lock_is_free(int|string $id): bool
{
    $handle = fopen(HostAgent\Services\Config::cache_dir() . "/dropped-resume-{$id}.lock", 'c');
    $free = $handle !== false && flock($handle, LOCK_EX | LOCK_NB);
    if ($handle !== false) {
        fclose($handle);
    }

    return $free;
}

function bind_session(string $name, int $taskId): void
{
    global $root;
    SidecarStore::write_sidecar($name, [
        'workdir' => $root . WD, 'spawned_at' => time(), 'agent_session_id' => "conv-{$name}", 'spawned_by_app' => true,
        'agent' => 'claude', 'runtime' => 'headless', 'title' => null, 'profile' => null,
    ]);
    SidecarStore::set_task_id($name, $taskId);
}

function unbind_all(): void
{
    foreach (array_keys(SidecarStore::tasks_by_session()) as $name) {
        SidecarStore::delete_sidecar((string)$name);
    }
}

function sorted(array $a): array
{
    ksort($a);

    return $a;
}

function seed_cache(): void
{
    JsonCacheStore::write('dropped_work', ['ok' => true, 'items' => [], 'fetched_at' => time()]);
}

function cache_present(): bool
{
    return JsonCacheStore::read('dropped_work', 3600) !== null;
}

inbox_group('the class and the action exist', static function (): void {
    assert_true(class_exists(DroppedResumeService::class), 'HostAgent\Launch\DroppedResumeService exists');
    $reply = dispatch_action(['action' => 'dropped_resume', 'task_id' => 'abc']);
    assert_refused($reply, 'dispatch_action dropped_resume with a bad id');
});

inbox_group('request: the id', static function () use ($root): void {
    enable();
    foreach (['0', 0, '007', '', '-5', -5, '1.5', 1.5, '12x', '1 2', ' 7', "101\n", '0x1F', '1e3', '12345678901', '99999999999999999999', null, true, false, [101], ['101'], '../../x', "5; touch /tmp/x", '١٢'] as $bad) {
        reset_calls();
        $label = 'id ' . json_encode($bad);
        $reply = DroppedResumeService::resume(['action' => 'dropped_resume', 'task_id' => $bad], deps());
        assert_refused($reply, $label);
        assert_equal([0, [], []], [$GLOBALS['calls']['dropped'], $GLOBALS['calls']['launch'], $GLOBALS['calls']['quota']], "{$label}: no re-resolve, no launch, no quota read");
    }
    assert_refused(DroppedResumeService::resume(['action' => 'dropped_resume'], deps()), 'a missing id');
    assert_equal([], glob($root . '/cache/dropped-resume-*') ?: [], 'a bad id never creates a lock file');
    assert_equal([], glob($root . '/cache/*../*') ?: [], 'and nothing escapes the cache directory');
    foreach ([101, '101'] as $good) {
        reset_calls();
        $reply = resume($good);
        assert_equal(true, $reply['ok'] ?? null, 'id ' . json_encode($good) . ' (int or digit string) is accepted' . (($reply['ok'] ?? false) === true ? '' : ' - got ' . json_encode($reply)));
    }
    reset_calls();
    $big = DroppedResumeService::resume(['action' => 'dropped_resume', 'task_id' => '1234567890'], deps(['dropped' => static fn (): array => ['ok' => true, 'items' => [listed(1234567890, null)], 'skipped' => []]]));
    assert_equal(true, $big['ok'] ?? null, 'a 10-digit id is accepted');
    assert_equal('1234567890', $GLOBALS['calls']['launch'][0]['step_id'] ?? null, 'and goes to the launch as the string');
    reset_calls();
    $one = DroppedResumeService::resume(['action' => 'dropped_resume', 'task_id' => '1'], deps(['dropped' => static fn (): array => ['ok' => true, 'items' => [listed(1, null)], 'skipped' => []]]));
    assert_equal(true, $one['ok'] ?? null, 'id 1 is accepted');
});

inbox_group('off: no dropped command', static function (): void {
    foreach (['unset' => null, 'blank' => '   '] as $label => $value) {
        putenv($value === null ? 'SESSIONEER_DROPPED_CMD' : 'SESSIONEER_DROPPED_CMD=' . $value);
        reset_calls();
        $reply = resume(101);
        assert_refused($reply, "command {$label}");
        assert_equal([0, [], []], [$GLOBALS['calls']['dropped'], $GLOBALS['calls']['launch'], $GLOBALS['calls']['quota']], "command {$label}: nothing was resolved, read or launched");
    }
    enable();
});

inbox_group('lock: two simultaneous taps start one worker', static function (): void {
    enable();
    $held = fopen(HostAgent\Services\Config::cache_dir() . '/dropped-resume-101.lock', 'c');
    assert_true($held !== false && flock($held, LOCK_EX | LOCK_NB), 'precondition: another caller holds the lock for step 101');
    reset_calls();
    $reply = resume(101);
    assert_refused($reply, 'a tap while the lock is held', 'already being started');
    assert_equal([0, [], []], [$GLOBALS['calls']['dropped'], $GLOBALS['calls']['launch'], $GLOBALS['calls']['quota']], 'nothing was resolved or launched');
    bind_session('claude-headless-lockorder', 101);
    assert_refused(resume(101), 'the lock check comes before the bound check', 'already being started');
    unbind_all();
    reset_calls();
    $other = resume(102, ['dropped' => static fn (): array => ['ok' => true, 'items' => [listed(102, null)], 'skipped' => []]]);
    assert_equal(true, $other['ok'] ?? null, 'another step is not blocked by that lock');
    assert_true(lock_is_free(102), 'and its own lock is free afterwards');
    flock($held, LOCK_UN);
    fclose($held);
    reset_calls();
    $again = resume(101);
    assert_equal(true, $again['ok'] ?? null, 'once the other caller lets go, the tap works');
    assert_equal(1, count($GLOBALS['calls']['launch']), 'and starts one worker');
    assert_true(lock_is_free(101), 'the lock is released when the call returns (success)');
});

inbox_group('the lock is released after every refusal', static function (): void {
    enable();
    reset_calls();
    bind_session('claude-headless-bound-lock', 101);
    assert_refused(resume(101), 'bound', 'already has a worker');
    assert_true(lock_is_free(101), 'released after the bound refusal');
    unbind_all();
    assert_refused(resume(999), 'not listed', 'no longer dropped');
    assert_true(lock_is_free(999), 'released after the not-listed refusal');
    assert_refused(resume(101, ['dropped' => static fn (): array => ['ok' => false, 'message' => 'x']]), 'dropped failed');
    assert_true(lock_is_free(101), 'released after the re-resolve failure');
    assert_refused(resume(101, ['quota' => static fn (string $k): array => ['session_pct' => 99, 'week_pct' => 1]]), 'quota', 'quota');
    assert_true(lock_is_free(101), 'released after the quota refusal');
    assert_refused(resume(101, ['launch' => static fn (array $r): array => ['ok' => false, 'message' => 'boom']]), 'launch failed', 'boom');
    assert_true(lock_is_free(101), 'released after a failed launch');
});

inbox_group('bound: a tracked session already has the step', static function (): void {
    enable();
    unbind_all();
    bind_session('claude-headless-other', 555);
    reset_calls();
    $reply = resume(101);
    assert_equal(true, $reply['ok'] ?? null, 'a session bound to another step does not block');
    unbind_all();
    bind_session('claude-headless-has-it', 101);
    reset_calls();
    $reply = resume(101);
    assert_refused($reply, 'a tracked session bound to step 101', 'already has a worker');
    assert_equal([0, [], []], [$GLOBALS['calls']['dropped'], $GLOBALS['calls']['launch'], $GLOBALS['calls']['quota']], 'the slow re-resolve, the quota read and the launch never ran');
    unbind_all();
});

inbox_group('re-resolve: the list is read fresh', static function () use ($root): void {
    enable();
    unbind_all();
    reset_calls();
    $reply = resume(101, ['dropped' => static function () use ($root): array {
        global $calls;
        $calls['dropped']++;

        return ['ok' => false, 'message' => 'The dropped-work command failed in a very specific way'];
    }]);
    assert_refused($reply, 'the dropped list is not ok', 'very specific way');
    assert_equal([[], []], [$GLOBALS['calls']['launch'], $GLOBALS['calls']['quota']], 'no quota read, no launch');
    reset_calls();
    assert_refused(resume(999), 'an id that was never in the list', 'no longer dropped');
    assert_equal([[], 1], [$GLOBALS['calls']['launch'], $GLOBALS['calls']['dropped']], 'the list was read once and nothing launched');
    assert_equal([], $GLOBALS['calls']['quota'], 'and the quota was not read');
    reset_calls();
    assert_refused(resume(101, ['dropped' => static fn (): array => ['ok' => true, 'items' => [], 'skipped' => []]]), 'an empty list', 'no longer dropped');
    assert_no_launch('an empty list');
    reset_calls();
    assert_refused(resume(101, ['dropped' => static fn (): array => ['ok' => true]]), 'a reply with no items');
    assert_no_launch('a reply with no items');
});

inbox_group('quota: claude/personal at or over the park line', static function (): void {
    enable();
    unbind_all();
    $reading = static fn (?int $session, ?int $week): callable => static function (string $key) use ($session, $week): array {
        global $calls;
        $calls['quota'][] = $key;

        return ['session_pct' => $session, 'week_pct' => $week];
    };
    reset_calls();
    $ok = resume(101, ['quota' => $reading(89, 10)]);
    assert_equal(true, $ok['ok'] ?? null, '89% against a park line of 90: allowed');
    assert_equal(['claude/personal'], $GLOBALS['calls']['quota'], 'the reading is for key claude/personal');
    foreach ([[90, 10, 'session at the park line'], [10, 90, 'week at the park line'], [95, 20, 'session over'], [20, 100, 'week over'], [91, 92, 'both over'], [0, 95, 'week over, session zero']] as [$s, $w, $label]) {
        reset_calls();
        assert_refused(resume(101, ['quota' => $reading($s, $w)]), $label, 'quota');
        assert_no_launch($label);
    }
    reset_calls();
    assert_equal(true, resume(101, ['quota' => $reading(null, 40)])['ok'] ?? null, 'a null session reading with a low week: allowed');
    assert_equal(true, resume(101, ['quota' => $reading(null, null)])['ok'] ?? null, 'both null: allowed');
    assert_refused(resume(101, ['quota' => $reading(null, 95)]), 'a null session with a high week', 'quota');
    assert_equal(true, resume(101, ['quota' => static fn (string $k): ?array => null])['ok'] ?? null, 'an unreadable (null) reading does not refuse');
    reset_calls();
    $thrown = resume(101, ['quota' => static function (string $k): ?array { throw new RuntimeException('usage cache unreadable'); }]);
    assert_equal(true, $thrown['ok'] ?? null, 'a throwing quota reader does not refuse' . (($thrown['ok'] ?? false) === true ? '' : ' - got ' . json_encode($thrown)));
    assert_equal(1, count($GLOBALS['calls']['launch']), 'and the worker starts');
    reset_calls();
    assert_refused(resume(101, ['park' => 50, 'quota' => $reading(55, 1)]), 'a park line of 50 with 55%', 'quota');
    assert_equal(true, resume(101, ['park' => 50, 'quota' => $reading(49, 49)])['ok'] ?? null, 'and 49% is allowed');
    assert_equal(true, resume(101, ['park' => 100, 'quota' => $reading(99, 99)])['ok'] ?? null, 'a park line of 100 allows 99%');
    reset_calls();
    assert_refused(resume(101, ['park' => false, 'quota' => $reading(99, 99)]), 'with no park dependency the default line applies (99%)', 'quota');
    assert_equal(true, resume(101, ['park' => false, 'quota' => $reading(5, 5)])['ok'] ?? null, 'and 5% is allowed');
});

inbox_group('launch: the request, the reply, the cache', static function () use ($root): void {
    enable();
    unbind_all();
    seed_cache();
    reset_calls();
    $reply = resume(101);
    assert_equal(['ok' => true, 'name' => 'claude-headless-9001', 'packet' => 'Continue from the handoff in Dibs task 101.'], $reply, 'the launch reply comes back unchanged');
    assert_equal(1, count($GLOBALS['calls']['launch']), 'one launch');
    assert_equal(sorted(['step_id' => '101', 'launch' => true, 'workdir' => $root . WD]), sorted($GLOBALS['calls']['launch'][0] ?? []), 'with exactly step_id (a string), launch true and the fresh item workdir');
    assert_equal(false, cache_present(), 'the dashboard cache was forgotten after the success');

    foreach (['no workdir' => 102, 'a relative workdir' => 103, 'a workdir that no longer exists' => 104] as $label => $id) {
        reset_calls();
        seed_cache();
        $reply = resume($id);
        assert_equal(true, $reply['ok'] ?? null, "{$label}: the launch is still attempted (the checkpoint decides)" . (($reply['ok'] ?? false) === true ? '' : ' - got ' . json_encode($reply)));
        assert_equal(['launch' => true, 'step_id' => (string)$id], sorted($GLOBALS['calls']['launch'][0] ?? []), "{$label}: and the request carries no workdir key");
    }

    reset_calls();
    $reply = resume(101, [], ['workdir' => '/tmp/evil', 'conversation_id' => 'conv-evil', 'agent_session_id' => 'conv-evil', 'command' => 'rm -rf /', 'resume' => 'sessioneer --resume evil', 'model' => 'opus', 'effort' => 'max', 'profile' => 'work', 'starting_mode' => 'auto', 'from' => 'x', 'step_id' => '555', 'launch' => false, 'prompt' => 'do evil']);
    assert_equal(true, $reply['ok'] ?? null, 'a request with extra client keys still works');
    assert_equal(sorted(['step_id' => '101', 'launch' => true, 'workdir' => $root . WD]), sorted($GLOBALS['calls']['launch'][0] ?? []), 'and none of them reaches the launch: only the fresh item decides');

    reset_calls();
    seed_cache();
    $failed = ['ok' => false, 'message' => 'No usable workdir: the request or the checkpoint State must name an existing absolute directory'];
    $reply = resume(101, ['launch' => static function (array $r) use ($failed): array {
        global $calls;
        $calls['launch'][] = $r;

        return $failed;
    }]);
    assert_equal($failed, $reply, 'a failed launch reply is returned as it is');
    assert_equal(true, cache_present(), 'and the dashboard cache is not forgotten');
});

inbox_group('repeats: a second tap, a retry, a tap on another step', static function () use ($root): void {
    enable();
    unbind_all();
    reset_calls();
    $binding = static function (array $request): array {
        global $calls;
        $calls['launch'][] = $request;
        $name = 'claude-headless-bound-' . count($calls['launch']);
        bind_session($name, (int)$request['step_id']);

        return ['ok' => true, 'name' => $name, 'packet' => 'p'];
    };
    $first = resume(101, ['launch' => $binding]);
    assert_equal(true, $first['ok'] ?? null, 'the first tap launches');
    $second = resume(101, ['launch' => $binding]);
    assert_refused($second, 'the second tap, after the first launch bound the step', 'already has a worker');
    assert_equal(1, count($GLOBALS['calls']['launch']), 'the launch ran once');
    $other = resume(102, ['launch' => $binding, 'dropped' => static fn (): array => ['ok' => true, 'items' => [listed(102, null)], 'skipped' => []]]);
    assert_equal(true, $other['ok'] ?? null, 'a tap on a different step is not affected');
    assert_equal(2, count($GLOBALS['calls']['launch']), 'two launches for two steps');
    unbind_all();

    reset_calls();
    $attempts = 0;
    $flaky = static function (array $request) use (&$attempts): array {
        global $calls;
        $calls['launch'][] = $request;
        $attempts++;
        if ($attempts === 1) {
            return ['ok' => false, 'message' => 'The manager is not running'];
        }
        bind_session('claude-headless-retry', (int)$request['step_id']);

        return ['ok' => true, 'name' => 'claude-headless-retry', 'packet' => 'p'];
    };
    assert_refused(resume(101, ['launch' => $flaky]), 'a first tap whose launch fails', 'manager is not running');
    $retry = resume(101, ['launch' => $flaky]);
    assert_equal(true, $retry['ok'] ?? null, 'a failed launch leaves no trace: the retry works');
    assert_equal(2, count($GLOBALS['calls']['launch']), 'and launched again');
    assert_refused(resume(101, ['launch' => $flaky]), 'a third tap', 'already has a worker');
    unbind_all();
});

inbox_group('the default re-resolve reads the real dropped list (stub commands)', static function () use ($root): void {
    unbind_all();
    putenv('SESSIONEER_DROPPED_CMD=' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/fixtures/dropped_cmd.php'));
    putenv('SESSIONEER_CLAIMS_CMD=' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/fixtures/dropped_claims.php'));
    file_put_contents($root . '/claims.json', json_encode(['default' => ['stdout' => '[]', 'exit' => 0], 'ids' => []]));
    file_put_contents($root . '/dropped.out', json_encode([[
        'issueId' => 4242, 'title' => 'Task 4242', 'temporary' => false, 'how' => 'lapsed', 'agentName' => 'codex:old:conv-4242',
        'lastSeenAt' => '2026-12-01T10:00:00Z', 'endedAt' => '2026-12-01T09:59:00Z', 'paths' => [$root . WD],
    ]]));
    putenv('DROPPED_STUB_EXIT');
    reset_calls();
    $reply = DroppedResumeService::resume(['action' => 'dropped_resume', 'task_id' => 4242], deps(['dropped' => false]));
    assert_equal(true, $reply['ok'] ?? null, 'a step the real DroppedService lists can be resumed' . (($reply['ok'] ?? false) === true ? '' : ' - got ' . json_encode($reply)));
    assert_equal(sorted(['step_id' => '4242', 'launch' => true, 'workdir' => $root . WD]), sorted($GLOBALS['calls']['launch'][0] ?? []), 'with the workdir the real list resolved');
    reset_calls();
    $reply = DroppedResumeService::resume(['action' => 'dropped_resume', 'task_id' => 4243], deps(['dropped' => false]));
    assert_refused($reply, 'a step the real list does not have', 'no longer dropped');
    assert_no_launch('an unlisted step');
    putenv('DROPPED_STUB_EXIT=3');
    $reply = DroppedResumeService::resume(['action' => 'dropped_resume', 'task_id' => 4242], deps(['dropped' => false]));
    assert_refused($reply, 'the real dropped command failing');
    assert_no_launch('a failing dropped command');
    putenv('DROPPED_STUB_EXIT');
});

inbox_group('two real parallel taps start one worker', static function () use ($root): void {
    enable();
    unbind_all();
    $log = $root . '/parallel-launches.log';
    @unlink($log);
    $child = $root . '/child.php';
    file_put_contents($child, <<<'PHP'
<?php
require $argv[1] . '/vendor/autoload.php';
use HostAgent\Launch\DroppedResumeService;
use HostAgent\Stores\SidecarStore;
$root = $argv[2];
$reply = DroppedResumeService::resume(['action' => 'dropped_resume', 'task_id' => '101'], [
    'launch' => static function (array $request) use ($root): array {
        file_put_contents($root . '/parallel-launches.log', $request['step_id'] . "\n", FILE_APPEND | LOCK_EX);
        usleep(900000);
        $name = 'claude-headless-par-' . getmypid();
        SidecarStore::write_sidecar($name, ['workdir' => $root . '/work/wd', 'spawned_at' => time(), 'agent_session_id' => 'conv-' . $name, 'spawned_by_app' => true, 'agent' => 'claude', 'runtime' => 'headless', 'title' => null, 'profile' => null]);
        SidecarStore::set_task_id($name, (int)$request['step_id']);
        return ['ok' => true, 'name' => $name];
    },
    'quota' => static fn (string $key): ?array => null,
    'park' => 90,
    'dropped' => static fn (): array => ['ok' => true, 'items' => [['task_id' => 101, 'title' => 'T', 'how' => 'lapsed', 'agent' => 'claude', 'workdir' => $root . '/work/wd']], 'skipped' => []],
]);
echo json_encode($reply);
PHP);
    $procs = [];
    foreach ([0, 1] as $i) {
        $procs[$i] = proc_open(['php', $child, dirname(__DIR__), $root], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i]);
    }
    $replies = [];
    foreach ($procs as $i => $proc) {
        $replies[$i] = json_decode((string)stream_get_contents($pipes[$i][1]), true);
        $err = (string)stream_get_contents($pipes[$i][2]);
        proc_close($proc);
        if (!is_array($replies[$i])) {
            assert_true(false, "child {$i} answered JSON (stderr: " . substr($err, 0, 200) . ')');
        }
    }
    $lines = array_values(array_filter(explode("\n", (string)@file_get_contents($log))));
    assert_equal(1, count($lines), 'the launch ran in exactly one of the two processes');
    $oks = array_values(array_filter($replies, static fn ($r): bool => is_array($r) && ($r['ok'] ?? false) === true));
    $refused = array_values(array_filter($replies, static fn ($r): bool => is_array($r) && ($r['ok'] ?? null) === false));
    assert_equal([1, 1], [count($oks), count($refused)], 'one tap succeeded and the other was refused');
    assert_true(has('already', $refused[0]['message'] ?? null), 'with an "already ..." message (being started, or has a worker)');
    unbind_all();
});

test_exit();
