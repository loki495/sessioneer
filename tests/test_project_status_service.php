<?php
declare(strict_types=1);

/**
 * Project status, step 6 of Dibs plan 2894 (task 2900): HostAgent\Services\ProjectStatus\ProjectStatusService assembles
 * the page from the existing pieces (DibsReader, ProjectMap, ProjectClassifier, ProjectSessionJoin, ProjectGitService,
 * StaleService) and caches the result in the sessions SQLite. Written from the Contract only; the thin host actions are in
 * tests/test_project_status_actions.php. No real Dibs, claude, tmux or repository is touched: both Dibs commands are
 * tests/fixtures/project_status_cmd.php (a per-group stub that logs every call), the session lookup, claims check, group
 * list, plan reader, session activity, clock and refresh scheduler are injected fakes, and git runs only against
 * throw-away repositories built here.
 *
 * API assumed (every name below is a decision of this test builder, listed in the report):
 *
 *   HostAgent\Services\ProjectStatus\ProjectStatusService
 *     new ProjectStatusService(?callable $groups = null, ?callable $showPlan = null, ?ProjectSessionJoin $join = null,
 *                              ?callable $activity = null, ?callable $scheduleRefresh = null, ?callable $clock = null)
 *         $groups(): ?list<array{area:int, group:int, title:string}>  every Dibs group that exists; null = cannot say
 *                    (then the unknown-group check is skipped and no unmapped card is shown)
 *         $showPlan(int $planId): ?array   a `todo:agent:show` payload; null or a throw = unavailable
 *         $join                            default: new ProjectSessionJoin()
 *         $activity(array $project, int $sinceTs): list<array{session: string, at: string}>  tracked-session activity
 *         $scheduleRefresh(): void         called once when a stale cached page was returned; the default spawns a
 *                                          detached host process that runs refresh()
 *         $clock(): int                    unix time; default time()
 *     ->status(): array   the page, from the cache when one exists (fresh: nothing else; stale: scheduleRefresh() is
 *                         called and the stale page is returned); cold: computed, cached and returned
 *     ->refresh(): array  compute now, ignoring the cache; a good result replaces the cache, a failure never does
 *     ->timeline(string $projectKey): array
 *
 *   Page (status() and refresh()), ok:
 *     ok true, generated_at string, cache {hit: bool, stale: bool}, projects list<card>, stale_items list (StaleService::items)
 *     Cards are the mapped projects in map order, then one per Dibs group that has no mapping (by group id).
 *   Page, failed: exactly ['ok' => false, 'message' => non-empty string]; no projects, no counts.
 *   Card: key, label, area, group, mapped bool, degraded bool, message ?string,
 *         counts {done, in_progress, planned, bugs, requests} (ints; null in every field of a card that could not be
 *         counted, and done is null when the closed total is unavailable), plan ?{plan_id, total, open, closed}, next_up ?{id, title, handoff},
 *         inflight list<{id, title, claim, session: ?{session_name, conversation_id}, dropped: bool}> (claimed tasks only),
 *         bugs list<{id, title, bucket}>, requests list<{id, title}>, repos ?list<ProjectGitService::repo() result>
 *         (null for a group with no mapping: no git section).
 *   Unknown mapped group: a card with degraded true, a message containing "Unknown Dibs group", counts all null, and no
 *         Dibs call for it.
 *   Cache: HostAgent\Stores\ProjectStatusCacheStore (a table in the sessions SQLite, never a file under CACHE_DIR)
 *         ::read(string $key): ?array{value: array, fetched_at: float}   ::write(string $key, array $value, ?float $at = null): void
 *         The service uses the key ProjectStatusService::CACHE_KEY and the TTL PROJECT_STATUS_CACHE_TTL_SECONDS.
 *   Timeline: ok true, project key, days list of exactly 7 {date 'Y-m-d' (UTC), completions list<{id,title,closed_at}>,
 *         commits list<{sha,subject,date}>, sessions list<{session, at}>}, oldest first, today last; an unknown project is
 *         exactly ok false and a message.
 *
 * Groups: counts and shapes, session join, whole-page failure, degraded cards, cache, stale list, next-up, timeline,
 * read-only git.
 */

require __DIR__ . '/lib/session_state.php';

use HostAgent\Launch\ClaimIdentity;
use HostAgent\Services\ProcessRunner;
use HostAgent\Services\ProjectStatus\ProjectGitService;
use HostAgent\Services\ProjectStatus\ProjectSessionJoin;
use HostAgent\Services\ProjectStatus\ProjectStatusService;
use HostAgent\Stores\ProjectStatusCacheStore;

$root = state_env('project-status-service');
foreach (['SESSIONEER_SELF', 'CODEX_THREAD_ID', 'CLAUDE_CONFIG_DIR', 'SESSIONEER_PROJECTS_CMD', 'SESSIONEER_PROJECTS_SUMMARY_CMD',
    'SESSIONEER_PROJECTS_TIMEOUT_SECONDS', 'SESSIONEER_CLAIMS_CMD'] as $key) {
    putenv($key);
}
foreach (['GIT_CONFIG_GLOBAL' => '/dev/null', 'GIT_CONFIG_NOSYSTEM' => '1', 'GIT_TERMINAL_PROMPT' => '0',
    'GIT_AUTHOR_NAME' => 'Test', 'GIT_AUTHOR_EMAIL' => 'test@example.invalid',
    'GIT_COMMITTER_NAME' => 'Test', 'GIT_COMMITTER_EMAIL' => 'test@example.invalid', 'TZ' => 'UTC'] as $key => $value) {
    putenv("{$key}={$value}");
}
putenv('GIT_OPTIONAL_LOCKS');
putenv('PROJECT_STATUS_CACHE_TTL_SECONDS=30');
putenv('PROJECT_STATUS_STALE_DAYS=7');
putenv('PROJECTS_CONFIG_FILE=' . $root . '/projects.php');
putenv('PSTATUS_SPEC=' . $root . '/spec.json');
putenv('PSTATUS_LOG=' . $root . '/dibs.log');

const NOW = 1797249600; // 2026-12-14T12:00:00Z

function git_in(string $dir, array $args, ?int $when = null): string
{
    if ($when !== null) {
        putenv('GIT_AUTHOR_DATE=@' . $when . ' +0000');
        putenv('GIT_COMMITTER_DATE=@' . $when . ' +0000');
    }
    $result = ProcessRunner::run_process(['git', '-C', $dir, ...$args]);
    putenv('GIT_AUTHOR_DATE');
    putenv('GIT_COMMITTER_DATE');
    if ($result['exit'] !== 0) {
        fwrite(STDOUT, 'SETUP FAILED: git ' . implode(' ', $args) . ': ' . $result['stderr'] . "\n");
        exit(2);
    }

    return $result['stdout'];
}

/** A repository with one commit per [subject, time] pair, oldest first. */
function make_repo(string $path, array $commits): string
{
    mkdir($path, 0700, true);
    git_in($path, ['init', '-q', '-b', 'main']);
    foreach ($commits as $i => [$subject, $when]) {
        file_put_contents("{$path}/f.txt", "{$i}\n");
        git_in($path, ['add', 'f.txt']);
        git_in($path, ['-c', 'commit.gpgsign=false', 'commit', '-q', '-m', $subject], $when);
    }

    return realpath($path);
}

$repoA = make_repo($root . '/repo-alpha', [['old work', NOW - 24 * 86400], ['mid work', 1797069600 /* 12-12 10:00Z */], ['fresh work', 1797235200 /* 12-14 08:00Z */]]);
$repoB = make_repo($root . '/repo-beta', [['beta work', NOW - 86400]]);
$plain = $root . '/not-a-repo';
mkdir($plain, 0700, true);

/** @param array<string, array<string, mixed>> $entries */
function set_map(array $entries): void
{
    global $root;
    file_put_contents($root . '/projects.php', '<?php return ' . var_export($entries, true) . ';');
}

function reset_log(): void
{
    global $root;
    @unlink($root . '/dibs.log');
}

/** @return list<string> "<tasks|summary> <group>" per stub call, oldest first */
function dibs_calls(): array
{
    global $root;
    $calls = [];
    foreach (explode("\n", (string)@file_get_contents($root . '/dibs.log')) as $line) {
        if ($line !== '') {
            $calls[] = implode(' ', array_slice(explode(' ', $line), 0, 2));
        }
    }

    return $calls;
}

/** @return list<list<string>> argv of every summary call */
function summary_argv(): array
{
    global $root;
    $rows = [];
    foreach (explode("\n", (string)@file_get_contents($root . '/dibs.log')) as $line) {
        if (str_starts_with($line, 'summary ')) {
            $rows[] = json_decode(explode(' ', $line, 3)[2], true);
        }
    }

    return $rows;
}

/** Points both Dibs commands at the per-group stub and writes its spec. */
function set_dibs(array $spec): void
{
    global $root;
    file_put_contents($root . '/spec.json', json_encode($spec));
    $cmd = implode(' ', array_map('escapeshellarg', [PHP_BINARY, __DIR__ . '/fixtures/project_status_cmd.php']));
    putenv('SESSIONEER_PROJECTS_CMD=' . $cmd);
    putenv('SESSIONEER_PROJECTS_SUMMARY_CMD=' . $cmd);
    reset_log();
}

function row(int $id, array $over = [], int $group = 19): array
{
    $status = $over['status'] ?? null;
    unset($over['status']);

    return $over + [
        'id' => $id, 'number' => $id, 'title' => "Task {$id}", 'state' => 'OPEN', 'temporary' => false,
        'modifiedAt' => 'Dec 13, 2026', 'closedAt' => null, 'parent' => null, 'remoteParent' => null,
        'container' => false, 'knowledge' => false,
        'memberships' => [['area' => 2, 'title' => 'Personal Projects', 'groupId' => $group, 'group' => 'G',
            'priority' => null, 'status' => $status, 'color' => '#3b82f6', 'planned' => null, 'due' => null]],
        'labels' => [], 'context' => false, 'virtual' => false, 'claim' => null,
    ];
}

function claim(string $conversation, bool $alive): array
{
    return ['agentName' => "claude:worker:{$conversation}", 'isExpired' => !$alive, 'isCurrentlyAlive' => $alive];
}

function tasks_out(array $rows): array
{
    return ['tasks' => $rows, 'sync' => '2026-12-14T11:00:00+00:00'];
}

function summary_out(int $count, array $recent = []): array
{
    return ['closed' => ['count' => $count, 'recent' => $recent]];
}

/** Alpha (group 19): 3 claimed, 1 planned, 1 bug, 2 requests, 2 other, 7 done. */
function alpha_rows(): array
{
    return [
        row(100, ['labels' => ['plan']]),
        row(101, ['parent' => 100, 'title' => 'Child one']),
        row(110, ['claim' => claim('conv-live', true), 'status' => 'In Progress']),
        row(111, ['claim' => claim('conv-gone', false)]),
        row(112, ['claim' => claim('conv-held', false)]),
        row(120, ['labels' => ['bug']]),
        row(130, ['labels' => ['feature request']]),
        row(131, ['labels' => ['idea']]),
        row(140),
    ];
}

function standard_dibs(): void
{
    set_dibs([
        'tasks' => ['19' => tasks_out(alpha_rows()), '20' => tasks_out([row(200, ['labels' => ['bug']], 20)]), '21' => tasks_out([row(220, ['labels' => ['idea']], 21)])],
        'summary' => ['19' => summary_out(7), '20' => summary_out(0), '21' => summary_out(3)],
    ]);
}

function standard_map(): void
{
    global $repoA, $repoB, $plain;
    set_map([
        'alpha' => ['label' => 'Alpha', 'area' => 2, 'group' => 19, 'repos' => [$repoA], 'tags' => []],
        'beta' => ['label' => 'Beta', 'area' => 2, 'group' => 20, 'repos' => [$plain, $repoB], 'tags' => []],
    ]);
}

function standard_groups(): array
{
    return [['area' => 2, 'group' => 19, 'title' => 'Alpha'], ['area' => 2, 'group' => 20, 'title' => 'Beta'], ['area' => 2, 'group' => 21, 'title' => 'Loose group']];
}

function standard_join(?callable $find = null): ProjectSessionJoin
{
    return new ProjectSessionJoin(
        $find ?? static fn (string $id): ?string => $id === 'conv-live' ? 'claude-headless-1' : null,
        static fn (string $id): ?bool => $id === 'conv-held',
    );
}

/** A service built with the standard fakes; $over replaces any of them. Null when the class does not exist yet. */
function service(array $over = []): ?object
{
    if (!class_exists(ProjectStatusService::class)) {
        return null;
    }
    $args = $over + [
        'groups' => static fn (): array => standard_groups(),
        'showPlan' => null,
        'join' => standard_join(),
        'activity' => static fn (array $project, int $since): array => [],
        'scheduleRefresh' => static function (): void {},
        'clock' => static fn (): int => NOW,
    ];

    return new ProjectStatusService(...$args);
}

function call(?object $service, string $method, mixed ...$args): array
{
    if ($service === null) {
        return ['ok' => 'class HostAgent\\Services\\ProjectStatus\\ProjectStatusService is missing'];
    }

    return $service->$method(...$args);
}

/** @return array<string, array<string, mixed>> the page's cards by key */
function cards(array $page): array
{
    $out = [];
    foreach ($page['projects'] ?? [] as $card) {
        $out[$card['key'] ?? '?'] = $card;
    }

    return $out;
}

function ids(mixed $rows): array
{
    $ids = array_map(static fn ($r) => is_array($r) ? ($r['id'] ?? null) : null, is_array($rows) ? $rows : []);
    sort($ids);

    return $ids;
}

/** A key's value, or the string 'missing' when the key is absent: a null value is a real answer. */
function field(?array $a, string $key): mixed
{
    return is_array($a) && array_key_exists($key, $a) ? $a[$key] : 'missing';
}

function counts_of(?array $card): array
{
    $c = $card['counts'] ?? [];

    return ['done' => field($c, 'done'), 'in_progress' => field($c, 'in_progress'), 'planned' => field($c, 'planned'),
        'bugs' => field($c, 'bugs'), 'requests' => field($c, 'requests')];
}

function assert_page_failed(array $page, string $label): void
{
    assert_equal(false, $page['ok'] ?? null, "{$label}: ok is false");
    $keys = array_keys($page);
    sort($keys);
    assert_equal(['message', 'ok'], $keys, "{$label}: exactly ok and message - no projects, no counts, nothing partial");
    assert_true(is_string($page['message'] ?? null) && $page['message'] !== '', "{$label}: the message is a non-empty string");
}

/** A new sessions SQLite file (SqliteDb caches its connection per path), so each group starts with an empty cache. */
function fresh_cache(): void
{
    global $root;
    static $n = 0;
    putenv('SESSIONS_SQLITE_FILE=' . $root . '/sessions-' . ++$n . '.sqlite');
}

function cache_key(): string
{
    return class_exists(ProjectStatusService::class) ? ProjectStatusService::CACHE_KEY : 'project_status';
}

/** @return ?array{value: array, fetched_at: float} */
function cache_read(): ?array
{
    return class_exists(ProjectStatusCacheStore::class) ? ProjectStatusCacheStore::read(cache_key()) : null;
}

function cache_write(array $value, float $at): void
{
    if (class_exists(ProjectStatusCacheStore::class)) {
        ProjectStatusCacheStore::write(cache_key(), $value, $at);
    }
}

function group(string $title, callable $body): void
{
    fwrite(STDOUT, "{$title}\n");
    fresh_cache();
    standard_map();
    standard_dibs();
    $body();
}

group('page: one card per mapped project, an unmapped group, and the stale list', static function (): void {
    $page = call(service(), 'status');
    assert_equal(true, $page['ok'] ?? null, 'ok' . (($page['ok'] ?? null) === true ? '' : ' - got ' . json_encode($page)));
    assert_true(is_string($page['generated_at'] ?? null) && $page['generated_at'] !== '', 'generated_at is a string');
    assert_equal(false, $page['cache']['hit'] ?? null, 'a cold page is not from the cache');
    assert_equal(false, $page['cache']['stale'] ?? null, 'and not stale');
    assert_equal(['alpha', 'beta', 'group-21'], array_keys(cards($page)), 'mapped projects in map order, then the unmapped group');
    assert_true(is_array($page['projects'] ?? null) && array_is_list($page['projects']), 'projects is a list');
    assert_true(is_array($page['stale_items'] ?? null) && array_is_list($page['stale_items']), 'stale_items is a list');

    $alpha = cards($page)['alpha'] ?? [];
    assert_equal('Alpha', $alpha['label'] ?? null, 'label comes from the map');
    assert_equal([2, 19], [$alpha['area'] ?? null, $alpha['group'] ?? null], 'area and group');
    assert_equal(true, $alpha['mapped'] ?? null, 'a mapped card says so');
    assert_equal(false, $alpha['degraded'] ?? null, 'a healthy card is not degraded');
    assert_equal(null, field($alpha, 'message'), 'and has no message');
    assert_equal(['done' => 7, 'in_progress' => 3, 'planned' => 1, 'bugs' => 1, 'requests' => 2], counts_of($alpha), 'counts: done from the closed total, buckets from the classifier');
    assert_equal([120], ids($alpha['bugs'] ?? null), 'the bug list');
    assert_equal([130, 131], ids($alpha['requests'] ?? null), 'the request list');
    assert_equal('bug', $alpha['bugs'][0]['bucket'] ?? null, 'a bug row names its bucket');

    $beta = cards($page)['beta'] ?? [];
    assert_equal(['done' => 0, 'in_progress' => 0, 'planned' => 0, 'bugs' => 1, 'requests' => 0], counts_of($beta), 'beta counts come from its own group only');
    assert_equal([], ids($beta['inflight'] ?? 'x'), 'no claims, no in-flight rows');
    $calls = dibs_calls();
    sort($calls);
    assert_equal(['summary 19', 'summary 20', 'summary 21', 'tasks 19', 'tasks 20', 'tasks 21'], $calls, 'each group is read exactly once, tasks and summary');
});

group('page: in-flight claims carry their session and a dropped flag', static function (): void {
    $alpha = cards(call(service(), 'status'))['alpha'] ?? [];
    $inflight = [];
    foreach ($alpha['inflight'] ?? [] as $row) {
        $inflight[$row['id'] ?? 0] = $row;
    }
    assert_equal([110, 111, 112], array_keys($inflight), 'only claimed tasks are in flight');
    assert_equal(['session_name' => 'claude-headless-1', 'conversation_id' => 'conv-live'], field($inflight[110] ?? null, 'session'), 'a claim whose conversation is tracked carries the session');
    assert_equal(false, $inflight[110]['dropped'] ?? null, 'and is not dropped');
    assert_equal(true, $inflight[111]['dropped'] ?? null, 'a lapsed claim with no tracked session and no live claim is dropped');
    assert_equal(null, field($inflight[111] ?? null, 'session'), 'and has no session');
    assert_equal(false, $inflight[112]['dropped'] ?? null, 'a claim still held elsewhere is not dropped');
    assert_equal('Task 111', $inflight[111]['title'] ?? null, 'the task title is carried');
    assert_true(is_array($inflight[111]['claim'] ?? null), 'and the claim');

    $stale = call(service(), 'status')['stale_items'] ?? [];
    $dropped = array_values(array_filter($stale, static fn ($i) => ($i['kind'] ?? '') === 'dropped_task'));
    assert_equal([[111, 'alpha']], array_map(static fn ($i) => [$i['id'] ?? null, $i['project'] ?? null], $dropped), 'the cross-project stale list names the dropped task and its project');
});

group('page: a bug that is also in progress is listed once as a bug and counted in its own bucket', static function (): void {
    set_dibs([
        'tasks' => ['19' => tasks_out([row(120, ['labels' => ['bug']]), row(121, ['labels' => ['bug'], 'status' => 'In Progress'])]), '20' => tasks_out([]), '21' => tasks_out([])],
        'summary' => ['19' => summary_out(0), '20' => summary_out(0), '21' => summary_out(0)],
    ]);
    $alpha = cards(call(service(), 'status'))['alpha'] ?? [];
    assert_equal([120, 121], ids($alpha['bugs'] ?? null), 'both bugs are listed');
    assert_equal(['in_progress' => 1, 'planned' => 0, 'requests' => 0], array_diff_key(counts_of($alpha), ['done' => 1, 'bugs' => 1]), 'the in-progress bug counts as in progress');
});

group('page: unmapped group has no git section, an unknown mapped group is a card error', static function (): void {
    global $repoA;
    $page = call(service(), 'status');
    $loose = cards($page)['group-21'] ?? [];
    assert_equal(false, $loose['mapped'] ?? null, 'the loose group is marked unmapped');
    assert_equal('Loose group', $loose['label'] ?? null, 'labelled by its Dibs title');
    assert_equal(null, field($loose, 'repos'), 'no git section (repos is null)');
    assert_equal(['done' => 3, 'in_progress' => 0, 'planned' => 0, 'bugs' => 0, 'requests' => 1], counts_of($loose), 'but it is counted like any other');
    assert_equal(false, $loose['degraded'] ?? null, 'and is not degraded');
    assert_true(is_array(cards($page)['alpha']['repos'] ?? null), 'a mapped project has a repos list');

    set_map(['alpha' => ['area' => 2, 'group' => 19, 'repos' => [$repoA], 'tags' => []],
        'ghost' => ['label' => 'Ghost', 'area' => 2, 'group' => 99, 'repos' => [], 'tags' => []]]);
    reset_log();
    fresh_cache();
    $page = call(service(), 'status');
    $ghost = cards($page)['ghost'] ?? [];
    assert_equal(true, $page['ok'] ?? null, 'an unknown mapped group does not fail the page');
    assert_equal(true, $ghost['degraded'] ?? null, 'the ghost card is degraded');
    assert_contains('Unknown Dibs group', (string)($ghost['message'] ?? ''), 'with the map\'s own message');
    assert_equal(['done' => null, 'in_progress' => null, 'planned' => null, 'bugs' => null, 'requests' => null], counts_of($ghost), 'and no counts');
    assert_true(!in_array('tasks 99', dibs_calls(), true), 'no Dibs call is made for it');
    assert_equal(7, cards($page)['alpha']['counts']['done'] ?? null, 'the other cards are unaffected');

    fresh_cache();
    $page = call(service(['groups' => static fn (): ?array => null]), 'status');
    assert_equal(true, $page['ok'] ?? null, 'a group list that cannot be read does not fail the page');
    assert_equal(['alpha', 'ghost'], array_keys(cards($page)), 'no unmapped card is invented without the list');
    assert_true(!str_contains((string)(cards($page)['ghost']['message'] ?? ''), 'Unknown Dibs group'), 'and the unknown-group check is skipped');
});

group('page: a failing, unset or wrong-shaped Dibs source fails the whole page', static function (): void {
    global $root;
    $cases = [
        'tasks command exits 1 for one group' => static fn () => set_dibs(['tasks' => ['19' => tasks_out(alpha_rows()), '21' => tasks_out([])], 'summary' => ['19' => summary_out(1), '20' => summary_out(0), '21' => summary_out(0)]]),
        'tasks output is not JSON' => static fn () => set_dibs(['tasks' => ['19' => 'oops', '20' => tasks_out([]), '21' => tasks_out([])], 'summary' => ['19' => summary_out(1), '20' => summary_out(0), '21' => summary_out(0)]]),
        'tasks is an object, not a list' => static fn () => set_dibs(['tasks' => ['19' => ['tasks' => ['a' => 1]], '20' => tasks_out([]), '21' => tasks_out([])], 'summary' => ['19' => summary_out(1), '20' => summary_out(0), '21' => summary_out(0)]]),
        'a task row of the wrong shape' => static fn () => set_dibs(['tasks' => ['19' => tasks_out([row(1, ['title' => 5])]), '20' => tasks_out([]), '21' => tasks_out([])], 'summary' => ['19' => summary_out(1), '20' => summary_out(0), '21' => summary_out(0)]]),
        'the command exits non-zero with valid output' => static function () {
            set_dibs(['tasks' => ['19' => tasks_out(alpha_rows()), '20' => tasks_out([]), '21' => tasks_out([])], 'summary' => ['19' => summary_out(1), '20' => summary_out(0), '21' => summary_out(0)], 'exit' => ['tasks' => 3]]);
        },
        'the list command is unset' => static function () {
            standard_dibs();
            putenv('SESSIONEER_PROJECTS_CMD');
        },
    ];
    foreach ($cases as $label => $arrange) {
        fresh_cache();
        $arrange();
        assert_page_failed(call(service(), 'status'), $label);
        assert_equal(null, cache_read(), "{$label}: a failed page is not cached");
    }

    standard_dibs();
    fresh_cache();
    putenv('SESSIONEER_PROJECTS_SUMMARY_CMD');
    $page = call(service(), 'status');
    assert_equal(true, $page['ok'] ?? null, 'an unavailable summary command does not fail the page: open counts are still exact');
    $alpha = cards($page)['alpha'] ?? [];
    assert_equal(null, field($alpha['counts'] ?? null, 'done'), 'but done is null, never a guess');
    assert_equal(true, $alpha['degraded'] ?? null, 'and the card is degraded');
    assert_true(is_string($alpha['message'] ?? null) && $alpha['message'] !== '', 'with a message');
    assert_equal(3, $alpha['counts']['in_progress'] ?? null, 'the open counts stay');
});

group('cards: a failing git call degrades that repo only', static function (): void {
    global $repoA, $repoB, $plain;
    $page = call(service(), 'status');
    $beta = cards($page)['beta'] ?? [];
    $repos = $beta['repos'] ?? [];
    assert_equal(2, count($repos), 'both of beta\'s repositories are listed');
    assert_equal(false, $repos[0]['ok'] ?? null, 'the directory that is not a repository is degraded');
    assert_equal($plain, $repos[0]['path'] ?? null, 'in its own entry');
    assert_true(is_string($repos[0]['message'] ?? null) && $repos[0]['message'] !== '', 'with a message');
    assert_equal(true, $repos[1]['ok'] ?? null, 'the other repository is fine');
    assert_equal($repoB, $repos[1]['toplevel'] ?? null, 'with its facts');
    assert_equal('beta work', $repos[1]['commits'][0]['subject'] ?? null, 'including its commits');
    assert_equal(['done' => 0, 'in_progress' => 0, 'planned' => 0, 'bugs' => 1, 'requests' => 0], counts_of($beta), 'the card keeps its counts');
    $alpha = cards($page)['alpha'] ?? [];
    assert_equal(true, $alpha['repos'][0]['ok'] ?? null, 'another project\'s git is untouched');
    assert_equal('fresh work', $alpha['repos'][0]['commits'][0]['subject'] ?? null, 'alpha shows its newest commit first');
    assert_equal(false, $alpha['degraded'] ?? null, 'alpha is not degraded by beta\'s repository');
});

group('cards: a failed session read degrades that card, not the page', static function (): void {
    $join = standard_join(static function (string $id): ?string {
        throw new RuntimeException('sidecar database is locked');
    });
    $page = call(service(['join' => $join]), 'status');
    assert_equal(true, $page['ok'] ?? null, 'the page still loads');
    $alpha = cards($page)['alpha'] ?? [];
    assert_equal(true, $alpha['degraded'] ?? null, 'the card whose claims could not be joined is degraded');
    assert_true(is_string($alpha['message'] ?? null) && $alpha['message'] !== '', 'with a message');
    assert_true(!in_array(true, array_map(static fn ($r) => $r['dropped'] ?? false, $alpha['inflight'] ?? []), true), 'and no claim is called dropped because a lookup failed');
    $beta = cards($page)['beta'] ?? [];
    assert_equal(false, $beta['degraded'] ?? null, 'a card with no claims is not degraded');
    assert_equal(1, $beta['counts']['bugs'] ?? null, 'and keeps its counts');
});

group('cards: next up and plan progress', static function (): void {
    $asked = [];
    $show = static function (int $planId) use (&$asked): ?array {
        $asked[] = $planId;

        return ['id' => 100, 'title' => 'The plan', 'children' => [
            ['id' => 101, 'state' => 'OPEN', 'title' => 'Child one'],
            ['id' => 102, 'state' => 'CLOSED', 'title' => 'Child two'],
        ], 'comments' => ['items' => [['body' => "Checkpoint.\nNext: do child one", 'createdAt' => '2026-12-14T10:00:00+00:00', 'withheld' => false]]]];
    };
    $alpha = cards(call(service(['showPlan' => $show]), 'status'))['alpha'] ?? [];
    assert_equal([100], $asked, 'the newest open plan with an open child is read once');
    assert_equal(['plan_id' => 100, 'total' => 2, 'open' => 1, 'closed' => 1], array_intersect_key($alpha['plan'] ?? [], array_flip(['plan_id', 'total', 'open', 'closed'])), 'plan progress');
    assert_equal([101, 'Child one', 'do child one'], [$alpha['next_up']['id'] ?? null, $alpha['next_up']['title'] ?? null, $alpha['next_up']['handoff'] ?? null], 'next up names the first eligible child and the Next: line');

    $beta = cards(call(service(['showPlan' => $show]), 'status'))['beta'] ?? [];
    assert_equal(null, field($beta, 'next_up'), 'a project with no open plan has no next up');
    assert_equal(null, field($beta, 'plan'), 'and no plan');
    assert_equal([100], $asked, 'and no plan is read for it');

    fresh_cache();
    $alpha = cards(call(service(['showPlan' => static fn (int $id): ?array => null]), 'status'))['alpha'] ?? [];
    assert_equal(null, field($alpha, 'next_up'), 'a plan that cannot be read gives no next up');
    assert_equal(true, $alpha['degraded'] ?? null, 'and degrades the card');
    assert_equal(7, $alpha['counts']['done'] ?? null, 'without touching its counts');
});

group('cache: stored in the sessions SQLite, served without the Dibs command', static function (): void {
    global $root;
    $first = call(service(), 'status');
    assert_equal(true, $first['ok'] ?? null, 'cold call succeeds');
    $coldCalls = count(dibs_calls());
    assert_true($coldCalls > 0, 'a cold call runs the Dibs commands');
    $stored = cache_read();
    assert_true(is_array($stored) && is_array($stored['value'] ?? null), 'the page is stored in ProjectStatusCacheStore under CACHE_KEY');
    assert_true(is_array($stored) && abs(microtime(true) - (float)($stored['fetched_at'] ?? 0)) < 60, 'with its fetch time');
    assert_true(is_file((string)getenv('SESSIONS_SQLITE_FILE')), 'in the sessions SQLite file');
    assert_equal([], glob($root . '/cache/cache-*project*') ?: [], 'and not as a JsonCacheStore file');

    $second = call(service(), 'status');
    assert_equal($coldCalls, count(dibs_calls()), 'a fresh cache answers without calling the Dibs command');
    assert_equal(true, $second['cache']['hit'] ?? null, 'and says it is a cache hit');
    assert_equal(false, $second['cache']['stale'] ?? null, 'which is not stale');
    assert_equal($first['projects'] ?? 'a', $second['projects'] ?? 'b', 'with the same cards');
    assert_equal($first['stale_items'] ?? 'a', $second['stale_items'] ?? 'b', 'and the same stale list');
});

group('cache: a stale page is returned at once and refreshed, a refresh never replaces it with a failure', static function (): void {
    $service = service();
    $first = call($service, 'status');
    $seeded = $first;
    $seeded['generated_at'] = 'seeded-value';
    $seeded['projects'] = array_slice($seeded['projects'] ?? [], 0, 1);
    cache_write($seeded, microtime(true) - 1000);
    reset_log();
    $scheduled = 0;
    $page = call(service(['scheduleRefresh' => static function () use (&$scheduled): void { $scheduled++; }]), 'status');
    assert_equal([], dibs_calls(), 'a stale cache never waits on the Dibs command');
    assert_equal('seeded-value', $page['generated_at'] ?? null, 'the stale page is what is returned');
    assert_equal(1, count($page['projects'] ?? []), 'with its own cards');
    assert_equal(true, $page['cache']['hit'] ?? null, 'flagged as a cache hit');
    assert_equal(true, $page['cache']['stale'] ?? null, 'and as stale');
    assert_equal(1, $scheduled, 'and a refresh is scheduled exactly once');

    $refreshed = call(service(), 'refresh');
    assert_equal(true, $refreshed['ok'] ?? null, 'refresh succeeds');
    assert_true(count(dibs_calls()) > 0, 'refresh calls the Dibs commands');
    assert_equal(3, count($refreshed['projects'] ?? []), 'with the full page');
    $stored = cache_read();
    assert_equal($refreshed['generated_at'] ?? 'a', $stored['value']['generated_at'] ?? 'b', 'and replaces the cache');
    assert_true(abs(microtime(true) - (float)($stored['fetched_at'] ?? 0)) < 60, 'with a new fetch time');

    putenv('SESSIONEER_PROJECTS_CMD');
    $failed = call(service(), 'refresh');
    assert_page_failed($failed, 'a refresh against a broken Dibs');
    $after = cache_read();
    assert_equal($refreshed['generated_at'] ?? 'a', $after['value']['generated_at'] ?? 'b', 'leaves the good cached page in place');
    $page = call(service(), 'status');
    assert_equal(true, $page['ok'] ?? null, 'and a page load still answers from it');
});

group('cache: an old page past the TTL is stale, one inside it is not', static function (): void {
    $first = call(service(), 'status');
    $store = static fn (float $age) => cache_write(['generated_at' => "age-{$age}"] + $first, microtime(true) - $age);
    $scheduled = 0;
    $spy = static function () use (&$scheduled): void { $scheduled++; };
    $store(5.0);
    $page = call(service(['scheduleRefresh' => $spy]), 'status');
    assert_equal([false, 0], [$page['cache']['stale'] ?? null, $scheduled], '5 s old with a 30 s TTL is fresh and schedules nothing');
    $store(120.0);
    $page = call(service(['scheduleRefresh' => $spy]), 'status');
    assert_equal([true, 1], [$page['cache']['stale'] ?? null, $scheduled], '120 s old is stale and schedules one refresh');
});

group('no writes: git is read-only and every command is argv, not a shell string', static function (): void {
    global $root, $repoA, $repoB;
    $real = trim((string)shell_exec('command -v git'));
    mkdir($root . '/shim', 0700, true);
    file_put_contents($root . '/shim/git', "#!/bin/sh\nprintf '%s\\n' \"\$*\" >> " . escapeshellarg($root . '/git.log') . "\nexec " . escapeshellarg($real) . " \"\$@\"\n");
    chmod($root . '/shim/git', 0755);
    $path = (string)getenv('PATH');
    $snapshot = static function (string $dir): array {
        $out = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $file) {
            $out[$file->getPathname()] = [$file->getMTime(), $file->getSize()];
        }
        ksort($out);

        return $out;
    };
    $before = [$snapshot($repoA . '/.git'), $snapshot($repoB . '/.git')];
    putenv('PATH=' . $root . '/shim:' . $path);
    $page = call(service(), 'status');
    $timeline = call(service(), 'timeline', 'alpha');
    putenv('PATH=' . $path);

    assert_equal(true, $page['ok'] ?? null, 'the page loads through the logging git');
    assert_equal($before, [$snapshot($repoA . '/.git'), $snapshot($repoB . '/.git')], 'neither .git tree changed (no index refresh, no lock, no ref)');
    $lines = array_values(array_filter(explode("\n", (string)@file_get_contents($root . '/git.log'))));
    assert_true(count($lines) > 5, 'control: git calls were observed (' . count($lines) . ')');
    $writing = ['add', 'commit', 'checkout', 'switch', 'reset', 'merge', 'rebase', 'push', 'fetch', 'pull', 'stash', 'clean', 'gc', 'prune', 'tag', 'update-ref',
        'init', 'clone', 'rm', 'mv', 'restore', 'apply', 'am', 'cherry-pick', 'revert', 'write-tree', 'repack', 'maintenance', 'fsck', 'remote'];
    $bad = [];
    foreach ($lines as $line) {
        $words = explode(' ', $line);
        if (!in_array('--no-optional-locks', $words, true)) {
            $bad[] = "no --no-optional-locks: {$line}";
        }
        $i = 0;
        while ($i < count($words) && (str_starts_with($words[$i], '-') || ($i > 0 && in_array($words[$i - 1], ['-C', '-c'], true)))) {
            $i++;
        }
        $sub = $words[$i] ?? '';
        if (in_array($sub, $writing, true) || ($sub === 'worktree' && ($words[$i + 1] ?? '') !== 'list')) {
            $bad[] = "writing subcommand: {$line}";
        }
    }
    assert_equal([], $bad, 'every git call keeps the optional locks off and none is a writing subcommand');
    assert_equal(true, $timeline['ok'] ?? null, 'the timeline ran through the same shim');

    $source = '';
    foreach (['/host-agent/lib/Services/ProjectStatus/ProjectStatusService.php', '/host-agent/lib/Stores/ProjectStatusCacheStore.php'] as $file) {
        $source .= (string)@file_get_contents(dirname(__DIR__) . $file);
    }
    assert_true($source !== '', 'the service and its store exist to be scanned');
    assert_equal(0, preg_match('/(?<![A-Za-z_>:])(shell_exec|system|passthru|popen|exec)\s*\(|`/', $source), 'no shell-string execution in the service or its store');
});

group('timeline: seven day buckets merging completions, commits and session activity', static function (): void {
    $closed = [
        ['id' => 300, 'title' => 'Closed early', 'closedAt' => '2026-12-13T09:30:00+00:00'],
        ['id' => 301, 'title' => 'Closed late', 'closedAt' => '2026-12-13T23:59:59+00:00'],
        ['id' => 302, 'title' => 'Closed today', 'closedAt' => '2026-12-14T00:00:00+00:00'],
        ['id' => 303, 'title' => 'Offset time', 'closedAt' => '2026-12-10T01:00:00+02:00'],
        ['id' => 304, 'title' => 'Too old', 'closedAt' => '2026-12-01T09:00:00+00:00'],
    ];
    set_dibs(['tasks' => ['19' => tasks_out(alpha_rows())], 'summary' => ['19' => summary_out(12, $closed)]]);
    $seen = [];
    $activity = static function (array $project, int $since) use (&$seen): array {
        $seen[] = [$project['key'] ?? null, $since];

        return [
            ['session' => 'claude-headless-1', 'at' => '2026-12-12T18:00:00Z'],
            ['session' => 'claude-headless-2', 'at' => '2026-12-14T11:00:00+00:00'],
            ['session' => 'claude-headless-3', 'at' => '2026-12-05T11:00:00Z'],
        ];
    };
    $result = call(service(['activity' => $activity]), 'timeline', 'alpha');
    assert_equal(true, $result['ok'] ?? null, 'ok' . (($result['ok'] ?? null) === true ? '' : ' - got ' . json_encode($result)));
    assert_equal('alpha', $result['project'] ?? null, 'the project key is echoed');
    $days = $result['days'] ?? [];
    assert_equal(7, count($days), 'exactly seven buckets');
    assert_equal(['2026-12-08', '2026-12-09', '2026-12-10', '2026-12-11', '2026-12-12', '2026-12-13', '2026-12-14'], array_map(static fn ($d) => $d['date'] ?? null, $days), 'consecutive UTC dates, oldest first, today last');
    $by = [];
    foreach ($days as $d) {
        $by[$d['date'] ?? '?'] = $d;
    }
    foreach ($days as $d) {
        assert_equal(['commits', 'completions', 'date', 'sessions'], array_values(array_intersect(['commits', 'completions', 'date', 'sessions'], array_keys($d))), "{$d['date']}: has all four keys even when empty");
    }
    assert_equal([300, 301], ids($by['2026-12-13']['completions'] ?? null), 'completions land on their UTC day');
    assert_equal([302], ids($by['2026-12-14']['completions'] ?? null), 'midnight belongs to the new day');
    assert_equal([303], ids($by['2026-12-09']['completions'] ?? null), 'a time with an offset is converted to UTC first');
    $all = array_merge(...array_map(static fn ($d) => ids($d['completions'] ?? []), $days));
    assert_true(!in_array(304, $all, true), 'a completion outside the seven days is dropped');
    assert_equal('Closed early', $by['2026-12-13']['completions'][0]['title'] ?? null, 'with its title');
    assert_true(is_string($by['2026-12-13']['completions'][0]['closed_at'] ?? null), 'and closed_at');
    assert_equal(['mid work'], array_map(static fn ($c) => $c['subject'] ?? null, $by['2026-12-12']['commits'] ?? []), 'commits land on their day');
    assert_equal(['fresh work'], array_map(static fn ($c) => $c['subject'] ?? null, $by['2026-12-14']['commits'] ?? []), 'newest commit on the last day');
    assert_equal([], $by['2026-12-13']['commits'] ?? 'x', 'a day with no commit has an empty list');
    $every = array_merge(...array_map(static fn ($d) => array_map(static fn ($c) => $c['subject'] ?? '', $d['commits'] ?? []), $days));
    assert_true(!in_array('old work', $every, true), 'a commit older than seven days is dropped');
    assert_true(is_string($by['2026-12-12']['commits'][0]['sha'] ?? null) && is_string($by['2026-12-12']['commits'][0]['date'] ?? null), 'a commit carries sha and date');
    assert_equal(['claude-headless-1'], array_map(static fn ($s) => $s['session'] ?? null, $by['2026-12-12']['sessions'] ?? []), 'session activity lands on its day');
    assert_equal(['claude-headless-2'], array_map(static fn ($s) => $s['session'] ?? null, $by['2026-12-14']['sessions'] ?? []), 'including today');
    $sessions = array_merge(...array_map(static fn ($d) => array_map(static fn ($s) => $s['session'] ?? '', $d['sessions'] ?? []), $days));
    assert_true(!in_array('claude-headless-3', $sessions, true), 'activity outside the window is dropped');
    assert_equal('alpha', $seen[0][0] ?? null, 'the activity reader is asked about this project');
    assert_true(is_int($seen[0][1] ?? null) && $seen[0][1] <= NOW - 6 * 86400 && $seen[0][1] >= NOW - 8 * 86400, 'with a start time about seven days back');
    $days7 = array_values(array_filter(summary_argv(), static fn ($argv) => in_array('--days=7', $argv, true)));
    assert_true(count($days7) >= 1, 'closed work is asked for over 7 days');
});

group('timeline: unknown or invalid project', static function (): void {
    foreach (['unknown key' => 'nope', 'empty key' => '', 'a group id is not a key' => '19', 'case differs' => 'ALPHA', 'path-like' => '../alpha'] as $label => $key) {
        $result = call(service(), 'timeline', $key);
        assert_equal(false, $result['ok'] ?? null, "{$label}: ok is false");
        $keys = array_keys($result);
        sort($keys);
        assert_equal(['message', 'ok'], $keys, "{$label}: exactly ok and message");
        assert_true(is_string($result['message'] ?? null) && $result['message'] !== '', "{$label}: a message");
    }
});

test_exit();
