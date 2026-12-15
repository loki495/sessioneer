<?php
declare(strict_types=1);

/**
 * Project status, step 5 of Dibs plan 2894 (task 2899): the session join and the cross-project stale list,
 * plus the shared claim helpers extracted out of HostAgent\Launch\DroppedService. Pure: the sidecar store,
 * the claims check and the clock are injected fakes; git rows are literal arrays in the
 * ProjectGitService::repo() shape; the one process used is the existing claims stub
 * (tests/fixtures/dropped_claims.php), and no real Dibs, session, git or sidecar database is touched.
 *
 * Contract: a claimed task whose conversation has no tracked session is dropped; a held claim never is.
 *
 * API assumed (every name below is a decision of this test builder, listed in the report):
 *
 *   HostAgent\Launch\ClaimIdentity (the logic that DroppedService::parse and ::claims_held hold today, moved,
 *   not copied; DroppedService calls it and its behaviour stays pinned by tests/test_dropped_service.php)
 *     ::parse(string $agentName): array{agent: string, conversation_id: ?string}
 *         '<agent>:<session name>:<conversation id>' -> agent = first segment, conversation_id = last segment
 *         when there are >= 3 segments and it matches /^[A-Za-z0-9_.-]+$/, else null. Never throws.
 *     ::claims_held(string $command, string $conversationId): ?bool
 *         runs `$command "$1"` like DroppedService did; true = live claim, false = none, null = cannot say
 *         (empty command, non-zero exit, output that is not a list or {"claims": [...]}).
 *
 *   HostAgent\Services\ProjectStatus\ProjectSessionJoin
 *     new ProjectSessionJoin(?callable $findSession = null, ?callable $claimsHeld = null)
 *         $findSession(string $conversationId): ?string  session name or null (default
 *                      SidecarStore::find_by_agent_session_id); may throw
 *         $claimsHeld(string $conversationId): ?bool     (default ClaimIdentity::claims_held with
 *                      SESSIONEER_CLAIMS_CMD; an unset command gives null)
 *     ->join(array $tasks): list<array>   DibsReader::tasks() rows, same order and keys, plus
 *         'session' => null | ['session_name' => string, 'conversation_id' => string]
 *         'dropped' => bool
 *       claim === null -> session null, dropped false, neither callable is called.
 *       claim.conversation_id null (unparseable agent name) -> session null, dropped false, no lookup.
 *       DibsReader normalises claims to ['agent', 'conversation_id', 'expired', 'alive'], so the row's claim is
 *       already parsed; join() reads claim.conversation_id.
 *       session found -> attached, dropped false (claimsHeld not asked).
 *       no session: claim.alive === true and claim.expired === false is a held claim -> dropped false, claimsHeld
 *       not asked; otherwise claimsHeld(id): false -> dropped true; true or null (cannot say) -> dropped false.
 *       A throwing findSession propagates (no partial list), as DroppedService refuses.
 *
 *   HostAgent\Services\ProjectStatus\StaleService
 *     ::days(): int   PROJECT_STATUS_STALE_DAYS, default 7; unset, empty, non-integer, < 1 -> 7
 *     new StaleService(int $days, callable $clock)    $clock(): int unix seconds
 *     ->items(array $projects): list<array>
 *         $projects: [projectKey => ['tasks' => list<joined task rows>, 'repos' => list<ProjectGitService::repo()>]]
 *         item: ['kind', 'reason', 'project', 'age_days', 'id', 'path', 'branch', 'title'], all keys always
 *         present, id/path/branch/title null when not applicable; reason a non-empty string. Sorted by age_days
 *         descending, null age last. Age counts whole UTC days; an item is stale when age_days >= $days.
 *       kind 'dropped_task'     task dropped === true (listed at any age; age from modified_at, null if unparseable)
 *                               id = task id, title
 *       kind 'untouched_task'   open task, bucket in progress (any claim, or status 'In Progress'), not dropped,
 *                               modified_at age >= days. Unparseable modified_at: not listed. id, title
 *       kind 'uncommitted'      repo dirty + untracked > 0 and newest commit (commits[0].date, ISO) age >= days;
 *                               no commits: not listed. path = repo toplevel
 *       kind 'unpushed'         repo unpushed > 0, same age rule. path = repo toplevel (its own item, not merged
 *                               with 'uncommitted')
 *       kind 'unmerged_branch'  unmerged[] entry with age_days >= days. path = repo toplevel, branch
 *       kind 'idle_worktree'    linked (main false) worktree with dirty = 0 and untracked = 0 whose branch is in
 *                               unmerged[] with age_days >= days. path = worktree path, branch
 *       repos with ok !== true are skipped; closed tasks are never listed.
 *
 * Groups: shared helpers, join, dropped rules, stale days config, stale per kind, boundaries, ordering and
 * fields, --dropped unchanged.
 */

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/lib/assert.php';

use HostAgent\Launch\ClaimIdentity;
use HostAgent\Services\ProjectStatus\ProjectSessionJoin;
use HostAgent\Services\ProjectStatus\StaleService;

const NOW = 1797249600; // 2026-12-14 12:00:00 UTC
const MISSING = 'class is missing';

foreach ([ClaimIdentity::class, ProjectSessionJoin::class, StaleService::class] as $class) {
    assert_true(class_exists($class), "class {$class} exists");
}

function has_key(array $row, string $key): bool
{
    return array_key_exists($key, $row);
}

function ci(string $method, mixed ...$args): mixed
{
    return class_exists(ClaimIdentity::class) ? ClaimIdentity::$method(...$args) : MISSING;
}

/** @param array<string, ?string> $sessions conversation id => session name */
function do_join(array $tasks, array $sessions, array $held = [], array &$calls = []): mixed
{
    if (!class_exists(ProjectSessionJoin::class)) {
        return MISSING;
    }

    $join = new ProjectSessionJoin(
        function (string $id) use ($sessions, &$calls) {
            $calls['find'][] = $id;
            if (($sessions[$id] ?? null) === 'THROW') {
                throw new RuntimeException('sidecar table unreadable');
            }

            return array_key_exists($id, $sessions) ? $sessions[$id] : null;
        },
        function (string $id) use ($held, &$calls) {
            $calls['held'][] = $id;

            return array_key_exists($id, $held) ? $held[$id] : false;
        },
    );

    return $join->join($tasks);
}

function claim(?string $conversationId, bool $alive = false, bool $expired = false, string $agent = 'claude'): array
{
    return ['agent' => $agent, 'conversation_id' => $conversationId, 'expired' => $expired, 'alive' => $alive];
}

function task(int $id, ?array $claim = null, array $over = []): array
{
    return $over + ['id' => $id, 'number' => $id, 'title' => "Task {$id}", 'state' => 'OPEN', 'labels' => [], 'parent' => null,
        'container' => false, 'temporary' => false, 'modified_at' => 'Dec 13, 2026', 'closed_at' => null, 'status' => null,
        'planned' => null, 'due' => null, 'claim' => $claim];
}

function repo(string $top, array $over = []): array
{
    return $over + ['ok' => true, 'path' => $top, 'toplevel' => $top, 'common_dir' => $top . '/.git', 'branch' => 'main', 'upstream' => 'origin/main',
        'default_branch' => 'main', 'dirty' => 0, 'untracked' => 0, 'unpushed' => 0,
        'commits' => [['sha' => 'abc1234', 'subject' => 'x', 'date' => gmdate('c', NOW - 1 * 86400)]],
        'unmerged' => [], 'worktrees' => [['path' => $top, 'branch' => 'main', 'dirty' => 0, 'untracked' => 0, 'main' => true]], 'message' => null];
}

function commits_aged(int $days): array
{
    return [['sha' => 'abc1234', 'subject' => 'x', 'date' => gmdate('c', NOW - $days * 86400 - 3600)]];
}

function stale(array $projects, int $days = 7): mixed
{
    if (!class_exists(StaleService::class)) {
        return MISSING;
    }

    return (new StaleService($days, static fn (): int => NOW))->items($projects);
}

/** Row of a list by id, then one key of it; a sentinel string (never null) says what was absent. */
function fld(mixed $rows, int $id, string $key): mixed
{
    if (!is_array($rows)) {
        return '<<not an array>>';
    }

    foreach ($rows as $row) {
        if (is_array($row) && array_key_exists('id', $row) && $row['id'] === $id) {
            return array_key_exists($key, $row) ? $row[$key] : '<<missing key ' . $key . '>>';
        }
    }

    return '<<missing row ' . $id . '>>';
}

/** Stale items as 'kind:ref', ref being the id, else the path, else the branch. */
function kinds(mixed $items): array
{
    if (!is_array($items)) {
        return [(string)$items];
    }

    return array_map(static function (array $i): string {
        $ref = array_key_exists('id', $i) && $i['id'] !== null ? (string)$i['id'] : (array_key_exists('path', $i) && $i['path'] !== null ? (string)$i['path'] : (string)($i['branch'] ?? ''));

        return ($i['kind'] ?? '?') . ':' . $ref . (array_key_exists('branch', $i) && $i['branch'] !== null && $i['id'] === null ? '@' . $i['branch'] : '');
    }, $items);
}

/** The first stale item of a kind whose id (int) or path/branch (string) is $ref, else null. */
function item_of(mixed $items, string $kind, int|string $ref): ?array
{
    foreach (is_array($items) ? $items : [] as $i) {
        if ($i['kind'] === $kind && (is_int($ref) ? $i['id'] === $ref : ($i['path'] === $ref || $i['branch'] === $ref))) {
            return $i;
        }
    }

    return null;
}

echo "Shared helpers (ClaimIdentity)\n";
foreach ([
    ['claude:fix-login:conv-1', 'claude', 'conv-1'],
    ['codex:name:with:colons:abc.def_9-x', 'codex', 'abc.def_9-x'],
    ['claude:only', 'claude', null],
    ['claude:name:', 'claude', null],
    ['claude:name:bad id!', 'claude', null],
    ['claude:name:a/b', 'claude', null],
    ['', '', null],
    ['no-colons', 'no-colons', null],
] as [$name, $agent, $id]) {
    $parsed = ci('parse', $name);
    assert_equal(['agent' => $agent, 'conversation_id' => $id], $parsed, "parse('{$name}')");
}

$tmp = sys_get_temp_dir() . '/sessioneer-test-ps-sessions-' . bin2hex(random_bytes(6));
mkdir($tmp, 0700, true);
register_shutdown_function(static fn () => exec('rm -rf ' . escapeshellarg($tmp)));
putenv('DROPPED_CLAIMS_SPEC=' . $tmp . '/claims.json');
putenv('DROPPED_CLAIMS_LOG=' . $tmp . '/claims.log');
file_put_contents($tmp . '/claims.json', json_encode(['default' => ['stdout' => '[]', 'exit' => 0], 'ids' => [
    'c-held' => ['stdout' => '[{"id":9}]'], 'c-held-obj' => ['stdout' => '{"claims":[{"id":9}]}'], 'c-none-obj' => ['stdout' => '{"claims":[]}'],
    'c-fail' => ['stdout' => '[]', 'exit' => 1], 'c-junk' => ['stdout' => 'not json'], 'c-scalar' => ['stdout' => '5'],
]]));
$stub = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/fixtures/dropped_claims.php');
assert_equal(true, ci('claims_held', $stub, 'c-held'), 'claims_held: a claim in a list is held');
assert_equal(true, ci('claims_held', $stub, 'c-held-obj'), 'claims_held: a claim in {"claims": [...]} is held');
assert_equal(false, ci('claims_held', $stub, 'c-none'), 'claims_held: an empty list is not held');
assert_equal(false, ci('claims_held', $stub, 'c-none-obj'), 'claims_held: an empty {"claims": []} is not held');
assert_equal(null, ci('claims_held', $stub, 'c-fail'), 'claims_held: a non-zero exit cannot say (null)');
assert_equal(null, ci('claims_held', $stub, 'c-junk'), 'claims_held: output that is not JSON cannot say (null)');
assert_equal(null, ci('claims_held', $stub, 'c-scalar'), 'claims_held: a JSON scalar cannot say (null)');
assert_equal(null, ci('claims_held', '', 'c-held'), 'claims_held: an empty command cannot say (null)');
assert_contains("c-held\t0", (string)@file_get_contents($tmp . '/claims.log'), 'claims_held: the command gets the conversation id as its only argument');

echo "Join: sessions and dropped\n";
$tasks = [
    task(1, claim('c-live')),
    task(2, claim('c-gone')),
    task(3),
    task(4, claim(null)),
    task(5, claim('c-held', true)),
    task(6, claim('c-lapsed', false, true)),
];
$calls = [];
$out = do_join($tasks, ['c-live' => 'fix-login'], ['c-lapsed' => false], $calls);
assert_true(is_array($out) && count($out) === 6, 'join returns one row per task');
assert_equal(['session_name' => 'fix-login', 'conversation_id' => 'c-live'], fld($out, 1, 'session'), 'a tracked conversation gets its session attached');
assert_equal(false, fld($out, 1, 'dropped'), 'a tracked conversation is not dropped');
assert_equal(null, fld($out, 2, 'session'), 'an untracked conversation has no session');
assert_equal(true, fld($out, 2, 'dropped'), 'a claimed task with no session and no held claim is dropped');
assert_equal(null, fld($out, 3, 'session'), 'no claim: session is null');
assert_equal(false, fld($out, 3, 'dropped'), 'no claim: not dropped');
assert_equal(null, fld($out, 4, 'session'), 'unparseable agent name: session is null');
assert_equal(false, fld($out, 4, 'dropped'), 'unparseable agent name: not dropped (as --dropped skips it)');
assert_equal(null, fld($out, 5, 'session'), 'an alive claim with no tracked session has no session');
assert_equal(false, fld($out, 5, 'dropped'), 'a live, unexpired claim with no session is held, never dropped');
assert_equal(true, fld($out, 6, 'dropped'), 'a lapsed claim with no session and a negative claims check is dropped');
assert_equal(['c-live', 'c-gone', 'c-held', 'c-lapsed'], $calls['find'] ?? [], 'the sidecar lookup runs once per parsed conversation, in task order, never for no claim or unparseable');
assert_equal(['c-gone', 'c-lapsed'], $calls['held'] ?? [], 'the claims check runs only for untracked, not-alive claims');
assert_equal(array_keys($tasks), is_array($out) ? array_keys($out) : [], 'join keeps the keys and order');
assert_equal('Task 2', fld($out, 2, 'title'), 'join keeps the original task fields');
assert_equal(['agent' => 'claude', 'conversation_id' => 'c-gone', 'expired' => false, 'alive' => false], fld($out, 2, 'claim'), 'join leaves the claim as it was');

echo "Join: fail closed\n";
$held = do_join([task(7, claim('c-gone'))], ['c-gone' => null], ['c-gone' => true]);
assert_equal(false, fld($held, 7, 'dropped'), 'a held claim (claims check true) is never dropped');
$cannot = do_join([task(7, claim('c-gone'))], ['c-gone' => null], ['c-gone' => null]);
assert_equal(false, fld($cannot, 7, 'dropped'), 'a claims check that cannot say never marks dropped');
$threw = false;
try {
    do_join([task(8, claim('c-x'))], ['c-x' => 'THROW']);
} catch (RuntimeException) {
    $threw = true;
}
assert_true($threw, 'a failing sidecar lookup propagates instead of returning a partial or false list');
assert_equal([], do_join([], []), 'no tasks, no rows');

echo "Join: default collaborators\n";
putenv('SESSIONEER_CLAIMS_CMD');
$defaultJoin = class_exists(ProjectSessionJoin::class) ? new ProjectSessionJoin(static fn (string $id): ?string => null) : null;
assert_equal(false, fld($defaultJoin?->join([task(9, claim('c-gone'))]), 9, 'dropped'), 'default claims check with SESSIONEER_CLAIMS_CMD unset cannot say, so not dropped');
putenv('SESSIONEER_CLAIMS_CMD=' . $stub);
$withCmd = $defaultJoin?->join([task(9, claim('c-gone')), task(10, claim('c-held'))]);
assert_equal(true, fld($withCmd, 9, 'dropped'), 'default claims check uses SESSIONEER_CLAIMS_CMD: none held, dropped');
assert_equal(false, fld($withCmd, 10, 'dropped'), 'default claims check uses SESSIONEER_CLAIMS_CMD: held, not dropped');
putenv('SESSIONEER_CLAIMS_CMD');

echo "Stale days config\n";
foreach ([[false, 7], ['', 7], ['3', 3], ['30', 30], ['0', 7], ['-2', 7], ['abc', 7], ['2.5', 7]] as [$value, $expected]) {
    $value === false ? putenv('PROJECT_STATUS_STALE_DAYS') : putenv('PROJECT_STATUS_STALE_DAYS=' . $value);
    assert_equal($expected, class_exists(StaleService::class) ? StaleService::days() : MISSING, 'PROJECT_STATUS_STALE_DAYS=' . var_export($value, true) . " -> {$expected}");
}
putenv('PROJECT_STATUS_STALE_DAYS');

echo "Stale: tasks\n";
$joined = ['dropped' => false, 'session' => null];
$p = ['alpha' => ['tasks' => [
    task(11, claim('c1'), ['dropped' => true, 'modified_at' => 'Dec 1, 2026', 'title' => 'Left behind', 'session' => null]),
    task(12, claim('c2'), ['dropped' => false, 'session' => ['session_name' => 'a', 'conversation_id' => 'c2'], 'modified_at' => 'Dec 3, 2026']),
    task(13, null, $joined + ['status' => 'In Progress', 'modified_at' => 'Dec 5, 2026']),
    task(14, claim('c4'), $joined + ['modified_at' => 'Dec 13, 2026']),
    task(15, null, $joined + ['modified_at' => 'Nov 1, 2026']),
    task(16, claim('c6'), $joined + ['modified_at' => 'Nov 1, 2026', 'state' => 'CLOSED']),
    task(17, claim('c7'), ['dropped' => true, 'session' => null, 'modified_at' => 'Dec 13, 2026']),
    task(18, claim('c8'), $joined + ['modified_at' => null]),
    task(19, claim('c9'), ['dropped' => true, 'session' => null, 'modified_at' => 'garbage']),
    task(20, null, $joined + ['status' => 'Todo', 'modified_at' => 'Nov 1, 2026']),
], 'repos' => []]];
$items = stale($p);
assert_equal(['dropped_task:11', 'untouched_task:12', 'untouched_task:13', 'dropped_task:17', 'dropped_task:19'], kinds($items), 'tasks: dropped (any age), untouched in progress (>= 7 days); nothing else; oldest first, unknown age last');
assert_equal(13, fld($items, 11, 'age_days'), 'dropped task age counts whole days from the day-only modified_at (Dec 1 -> 13)');
assert_equal(11, fld($items, 12, 'age_days'), 'untouched claimed task age (Dec 3 -> 11)');
assert_equal(9, fld($items, 13, 'age_days'), 'untouched In Progress task age (Dec 5 -> 9)');
assert_equal(1, fld($items, 17, 'age_days'), 'a dropped task younger than N days is still listed');
assert_equal(null, fld($items, 19, 'age_days'), 'a dropped task with an unparseable modified_at is listed with a null age');
assert_equal('Left behind', fld($items, 11, 'title'), 'a task item carries its title');
assert_equal('alpha', fld($items, 11, 'project'), 'a task item names its project');
assert_equal(null, fld($items, 11, 'path'), 'a task item has a null path');
assert_equal(null, fld($items, 11, 'branch'), 'a task item has a null branch');
assert_equal(1, count(array_filter(is_array($items) ? $items : [], static fn (array $i): bool => $i['id'] === 11)), 'a dropped task is listed once');
foreach ([14 => 'fresh in progress', 15 => 'open, unclaimed', 16 => 'closed', 18 => 'undated untouched', 20 => 'status Todo'] as $id => $why) {
    assert_equal(null, item_of($items, 'untouched_task', $id) ?? item_of($items, 'dropped_task', $id), "not stale: {$why} (task {$id})");
}

echo "Stale: boundaries (whole UTC days, >= N)\n";
$edge = ['alpha' => ['tasks' => [
    task(31, claim('e1'), $joined + ['modified_at' => 'Dec 7, 2026']),
    task(32, claim('e2'), $joined + ['modified_at' => 'Dec 8, 2026']),
], 'repos' => [
    repo('/r/e7', ['dirty' => 1, 'commits' => commits_aged(7)]),
    repo('/r/e6', ['dirty' => 1, 'commits' => commits_aged(6)]),
    repo('/r/b', ['unmerged' => [
        ['branch' => 'f/seven', 'sha' => 'a1', 'date' => 'x', 'age_days' => 7],
        ['branch' => 'f/six', 'sha' => 'a2', 'date' => 'x', 'age_days' => 6],
    ]]),
]]];
assert_equal(['untouched_task:31', 'uncommitted:/r/e7', 'unmerged_branch:/r/b@f/seven'], kinds(stale($edge, 7)), '7 days is stale, 6 is not, for tasks, uncommitted and unmerged branches');
assert_equal(['untouched_task:31', 'uncommitted:/r/e7', 'unmerged_branch:/r/b@f/seven', 'untouched_task:32', 'uncommitted:/r/e6', 'unmerged_branch:/r/b@f/six'], array_values(array_intersect(kinds(stale($edge, 6)), ['untouched_task:31', 'untouched_task:32', 'uncommitted:/r/e7', 'uncommitted:/r/e6', 'unmerged_branch:/r/b@f/seven', 'unmerged_branch:/r/b@f/six'])), 'a lower threshold (6) adds the 6-day items');
assert_equal([], stale($edge, 8), 'a higher threshold (8) removes the 7-day items');
assert_equal(true, array_key_exists('project', (array)(stale($edge, 7)[0] ?? [])), 'an item always carries a project key');

echo "Stale: repositories\n";
$repos = [
    repo('/r/dirty-old', ['dirty' => 2, 'commits' => commits_aged(10)]),
    repo('/r/dirty-fresh', ['dirty' => 1, 'commits' => commits_aged(2)]),
    repo('/r/untracked-old', ['untracked' => 1, 'commits' => commits_aged(8)]),
    repo('/r/unpushed-old', ['unpushed' => 3, 'commits' => commits_aged(9)]),
    repo('/r/both-old', ['dirty' => 1, 'unpushed' => 1, 'commits' => commits_aged(20)]),
    repo('/r/no-commits', ['dirty' => 1, 'commits' => []]),
    repo('/r/clean-old', ['commits' => commits_aged(40)]),
    ['ok' => false, 'path' => '/r/failed', 'message' => 'Not a directory'],
    repo('/r/branches', ['unmerged' => [
        ['branch' => 'feature/old', 'sha' => 'a1', 'date' => 'x', 'age_days' => 30],
        ['branch' => 'feature/new', 'sha' => 'a2', 'date' => 'x', 'age_days' => 3],
    ]]),
    repo('/r/wt', ['unmerged' => [
        ['branch' => 'wt-old', 'sha' => 'b1', 'date' => 'x', 'age_days' => 15],
        ['branch' => 'wt-dirty', 'sha' => 'b2', 'date' => 'x', 'age_days' => 20],
        ['branch' => 'wt-new', 'sha' => 'b3', 'date' => 'x', 'age_days' => 3],
    ], 'worktrees' => [
        ['path' => '/r/wt', 'branch' => 'main', 'dirty' => 0, 'untracked' => 0, 'main' => true],
        ['path' => '/r/wt-old', 'branch' => 'wt-old', 'dirty' => 0, 'untracked' => 0, 'main' => false],
        ['path' => '/r/wt-dirty', 'branch' => 'wt-dirty', 'dirty' => 1, 'untracked' => 0, 'main' => false],
        ['path' => '/r/wt-new', 'branch' => 'wt-new', 'dirty' => 0, 'untracked' => 0, 'main' => false],
        ['path' => '/r/wt-detached', 'branch' => null, 'dirty' => 0, 'untracked' => 0, 'main' => false],
    ]]),
];
$r = stale(['beta' => ['tasks' => [], 'repos' => $repos]]);
assert_equal(10, item_of($r, 'uncommitted', '/r/dirty-old')['age_days'] ?? 'missing', 'dirty repo older than N: uncommitted, age from the newest commit');
assert_equal(null, item_of($r, 'uncommitted', '/r/dirty-fresh'), 'dirty repo with a recent commit is not stale');
assert_equal(8, item_of($r, 'uncommitted', '/r/untracked-old')['age_days'] ?? 'missing', 'untracked files count as uncommitted');
assert_equal(9, item_of($r, 'unpushed', '/r/unpushed-old')['age_days'] ?? 'missing', 'unpushed commits older than N: unpushed');
assert_equal(null, item_of($r, 'uncommitted', '/r/unpushed-old'), 'unpushed only is not also uncommitted');
assert_true(item_of($r, 'uncommitted', '/r/both-old') !== null && item_of($r, 'unpushed', '/r/both-old') !== null, 'dirty and unpushed give one item each');
assert_equal(null, item_of($r, 'uncommitted', '/r/no-commits'), 'a repo with no commits has no age and is not listed');
assert_equal(null, item_of($r, 'uncommitted', '/r/clean-old') ?? item_of($r, 'unpushed', '/r/clean-old'), 'a clean, pushed repo is not stale however old');
assert_equal(null, item_of($r, 'uncommitted', '/r/failed'), 'a repo that failed (ok false) is skipped');
assert_equal(30, item_of($r, 'unmerged_branch', 'feature/old')['age_days'] ?? 'missing', 'unmerged branch older than N: listed with its age');
assert_equal('/r/branches', item_of($r, 'unmerged_branch', 'feature/old')['path'] ?? 'missing', 'unmerged branch item path is the repo toplevel');
assert_equal('feature/old', item_of($r, 'unmerged_branch', 'feature/old')['branch'] ?? 'missing', 'unmerged branch item names the branch');
assert_equal(null, item_of($r, 'unmerged_branch', 'feature/new'), 'a recent unmerged branch is not stale');
assert_equal(15, item_of($r, 'idle_worktree', '/r/wt-old')['age_days'] ?? 'missing', 'clean linked worktree on an old unmerged branch is idle, aged by the branch');
assert_equal('wt-old', item_of($r, 'idle_worktree', '/r/wt-old')['branch'] ?? 'missing', 'idle worktree item names its branch');
assert_equal(null, item_of($r, 'idle_worktree', '/r/wt-dirty'), 'a worktree with uncommitted changes is not idle');
assert_equal(null, item_of($r, 'idle_worktree', '/r/wt-new'), 'a worktree on a recent branch is not idle');
assert_equal(null, item_of($r, 'idle_worktree', '/r/wt-detached'), 'a detached worktree has no branch age and is not listed');
assert_equal(null, item_of($r, 'idle_worktree', '/r/wt'), 'the main worktree is never idle');
assert_equal('beta', item_of($r, 'unmerged_branch', 'feature/old')['project'] ?? 'missing', 'a git item names its project');
assert_equal(null, array_key_exists('id', item_of($r, 'unmerged_branch', 'feature/old') ?? []) ? item_of($r, 'unmerged_branch', 'feature/old')['id'] : 'missing', 'a git item has a null id');
assert_equal(null, array_key_exists('title', item_of($r, 'idle_worktree', '/r/wt-old') ?? []) ? item_of($r, 'idle_worktree', '/r/wt-old')['title'] : 'missing', 'a git item has a null title');

echo "Stale: ordering, projects, shape\n";
$multi = stale([
    'alpha' => $p['alpha'],
    'beta' => ['tasks' => [task(41, claim('m1'), ['dropped' => true, 'session' => null, 'modified_at' => 'Oct 1, 2026'])], 'repos' => $repos],
    'empty' => ['tasks' => [], 'repos' => []],
]);
$ages = is_array($multi) ? array_column($multi, 'age_days') : [];
$sorted = true;
$sawNull = false;
$last = PHP_INT_MAX;
foreach ($ages as $age) {
    if ($age === null) {
        $sawNull = true;
        continue;
    }
    if ($sawNull || $age > $last) {
        $sorted = false;
    }
    $last = $age;
}
assert_true(count($ages) > 10 && $sorted, 'items across projects are ordered by age descending, null ages last');
assert_equal('beta', is_array($multi) ? $multi[0]['project'] : 'x', 'the oldest item (task 41, beta) comes first, across projects');
assert_equal(['beta', 'alpha'], is_array($multi) ? array_values(array_unique(array_column($multi, 'project'))) : 'x', 'items name each project; a project with nothing stale adds none');
$shapeOk = is_array($multi) && $multi !== [];
foreach (is_array($multi) ? $multi : [] as $i) {
    foreach (['kind', 'reason', 'project', 'age_days', 'id', 'path', 'branch', 'title'] as $key) {
        $shapeOk = $shapeOk && array_key_exists($key, $i);
    }
    $shapeOk = $shapeOk && is_string($i['reason']) && trim($i['reason']) !== '' && (($i['id'] !== null) xor ($i['path'] !== null));
}
assert_true($shapeOk, 'every item has all eight keys, a non-empty reason, and exactly one of id or path');
assert_equal($multi, stale([
    'alpha' => $p['alpha'],
    'beta' => ['tasks' => [task(41, claim('m1'), ['dropped' => true, 'session' => null, 'modified_at' => 'Oct 1, 2026'])], 'repos' => $repos],
    'empty' => ['tasks' => [], 'repos' => []],
]), 'the same input gives the same list (deterministic)');
assert_equal([], stale([]), 'no projects, no items');
assert_equal([], stale(['alpha' => ['tasks' => [], 'repos' => []]]), 'a project with nothing, nothing');

echo "--dropped unchanged: the shared logic moved, not copied\n";
$dropped = (string)file_get_contents(__DIR__ . '/../host-agent/lib/Launch/DroppedService.php');
assert_true(!str_contains($dropped, "explode(':'"), 'DroppedService no longer parses the agent name itself');
assert_true(!str_contains($dropped, 'function claims_held'), 'DroppedService no longer defines its own claims check');
assert_true(str_contains($dropped, 'ClaimIdentity'), 'DroppedService uses ClaimIdentity');
echo "  (tests/test_dropped_service.php and tests/test_cli_dropped.php must still pass unchanged)\n";

test_exit();
