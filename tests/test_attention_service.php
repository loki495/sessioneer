<?php
declare(strict_types=1);

/**
 * Attention page, step 21 of Dibs plan 2996 (task 3082), Contract items 2, 3 and 5: HostAgent\Stores\PlanStallStore,
 * HostAgent\Attention\AttentionService (build with every source injected, status/count/refresh/forget on an isolated
 * sessions db) and the host actions attention, attention_count and attention_continue in dispatch_action. Written from the
 * Contract only. Every source is an injected closure, the ledger and sessions databases are per-run temp files
 * (tests/lib/session_state.php), nothing real (tmux, wake queue, Dibs, claude) is touched; the host actions are only
 * called against a pre-seeded cache or with a refusal that happens before any read.
 *
 * API assumed (decisions of this test builder are listed in the report):
 *   PlanStallStore::mark(int $planId, string $reason, ?string $markedBy = null, ?int $now = null): void
 *       upsert; planId < 1 or a blank reason throws InvalidArgumentException; reason trimmed, 500 chars max.
 *   PlanStallStore::clear(int): bool   PlanStallStore::all(): list<{plan_id, reason, marked_by, marked_at}> newest mark first.
 *   Table plan_stalls (plan_id INTEGER PRIMARY KEY, reason TEXT NOT NULL, marked_by TEXT, marked_at INTEGER NOT NULL) in the ledger db.
 *   new AttentionService(array $sources = []): sources projects, loose_ends, ledger, events, live_tasks, wakes, stalls, schedule, clock.
 *       Input shapes: projects() = the project status page (cards with plans[] entries as in test_project_status_plans.php and
 *       inflight[] rows {id,title,claim:{alive,expired,...}|null,session:?{session_name,conversation_id},dropped}); loose_ends() = the
 *       loose_ends reply (items with plan_id/task_id/detail); ledger() = LaunchLedgerStore::all rows; events() = event_summary map
 *       keyed "agent\0conversation_id"; live_tasks() = session name => task id|null; wakes() = list of wake arrays or null;
 *       stalls() = PlanStallStore::all rows.
 *   ->build(): ok, generated_at, count, plans, loose_ends, stale_items, sources{projects,loose_ends,wakes,dibs}, messages.
 *   ->status() / ->count() / ->refresh() and static AttentionService::forget(), cache key "attention" in ProjectStatusCacheStore.
 *   dispatch_action: attention -> status(), attention_count -> count(), attention_continue -> AttentionContinueService::continue().
 *
 * Groups: stall store; plan line shape; state rules a-h, one by one and in precedence order; owner, can_continue, reason;
 * launch hints (task 3169); sorting, count and dedupe; loose-end attachment; failed sources; cache (status, count, refresh,
 * forget); host actions, including attention_prefill's request checks.
 */

require __DIR__ . '/lib/session_state.php';

use HostAgent\Attention\AttentionService;
use HostAgent\Stores\PlanStallStore;
use HostAgent\Stores\ProjectStatusCacheStore;

$root = state_env('attention-service');
foreach (['SESSIONEER_SELF', 'CODEX_THREAD_ID', 'CLAUDE_CONFIG_DIR', 'SESSIONEER_STEP_CMD', 'SESSIONEER_PROJECTS_CMD', 'SESSIONEER_PROJECTS_SUMMARY_CMD'] as $key) {
    putenv($key);
}
putenv('CLAUDE_BIN=' . $root . '/no-such-claude');
putenv('HEADLESS_SYNC_SECONDS=0');
putenv('PROJECT_STATUS_CACHE_TTL_SECONDS=30');
require_once dirname(__DIR__) . '/host-agent/lib/Sessions.php';

const NOW = 1797249600;

function group(string $title, callable $body): void
{
    fwrite(STDOUT, "{$title}\n");
    $body();
}

/** A new sessions db (SqliteDb caches its connection per path) and a new ledger db, so every group starts empty. */
function fresh(): void
{
    global $root;
    static $n = 0;
    $n++;
    putenv('SESSIONS_SQLITE_FILE=' . $root . '/sessions-' . $n . '.sqlite');
    putenv('LEDGER_SQLITE_FILE=' . $root . '/ledger-' . $n . '.sqlite');
}

function field(?array $a, string $key): mixed
{
    return is_array($a) && array_key_exists($key, $a) ? $a[$key] : 'missing';
}

function mentions(mixed $value, string $needle): bool
{
    return str_contains((string)json_encode($value), $needle);
}

// ---- fixtures ------------------------------------------------------------------------------------------------------

/** A project-status plan entry; default steps are plan+1..plan+3. */
function pe(int $id, array $over = []): array
{
    return $over + ['plan_id' => $id, 'title' => "Plan {$id}", 'read' => true, 'total' => 3, 'open' => 2, 'closed' => 1,
        'next_up' => ['id' => $id + 1, 'title' => 'Step ' . ($id + 1), 'handoff' => 'do it'], 'next_line' => null,
        'step_ids' => [$id + 1, $id + 2, $id + 3]];
}

function card(string $key, array $plans, array $inflight = []): array
{
    return ['key' => $key, 'label' => ucfirst($key), 'area' => 2, 'group' => 19, 'mapped' => true, 'degraded' => false, 'message' => null,
        'plans' => $plans, 'inflight' => $inflight];
}

function page(array $cards, array $stale = []): array
{
    return ['ok' => true, 'generated_at' => '2026-12-14T11:00:00+00:00', 'cache' => ['hit' => false, 'stale' => false], 'projects' => $cards, 'stale_items' => $stale];
}

function lrow(string $conv, array $over = []): array
{
    return $over + ['agent' => 'claude', 'conversation_id' => $conv, 'session_name' => 'sess-' . $conv, 'task_id' => null, 'archived_at' => null,
        'first_seen_at' => NOW - 7200, 'last_seen_at' => NOW - 60, 'end_state' => null, 'title' => 'Title ' . $conv, 'workdir' => '/w',
        'previous_conversation_id' => null, 'launcher' => null, 'launcher_id' => null, 'parent' => null, 'tags' => []];
}

function claim_row(int $id, bool $alive, ?array $session = null, bool $dropped = false): array
{
    return ['id' => $id, 'title' => "Task {$id}", 'claim' => ['agent' => 'claude', 'conversation_id' => 'cx', 'expired' => !$alive, 'alive' => $alive],
        'session' => $session, 'dropped' => $dropped];
}

function loose_reply(array $items = [], string $dibs = 'ok'): array
{
    return ['ok' => true, 'days' => 14, 'since' => NOW - 14 * 86400, 'dibs' => $dibs, 'wakes' => 'ok', 'items' => $items];
}

function loose_item(string $detail, ?int $plan, ?int $task, string $conv = 'lc'): array
{
    return ['case' => 'no_task', 'detail' => $detail, 'agent' => 'claude', 'conversation_id' => $conv, 'session_name' => 'sess-' . $conv, 'title' => 'Loose ' . $conv,
        'workdir' => '/w', 'archived' => true, 'last_seen_at' => NOW - 100, 'end_state' => null, 'status_line' => null, 'task_id' => $task, 'plan_id' => $plan,
        'comment_id' => null, 'handoff_at' => null, 'receiver' => null];
}

/** @param array<string, mixed> $over source name => callable (or a plain value, wrapped) */
function sources(array $over = []): array
{
    $defaults = [
        'projects' => page([card('alpha', [pe(100)])]),
        'loose_ends' => loose_reply(),
        'ledger' => [],
        'events' => [],
        'live_tasks' => [],
        'wakes' => [],
        'stalls' => [],
        'schedule' => static function (): void {},
        'clock' => static fn (): int => NOW,
    ];
    $out = [];
    foreach ($over + $defaults as $name => $value) {
        $out[$name] = is_callable($value) && !is_array($value) ? $value : static fn () => $value;
    }

    return $out;
}

function svc(array $over = []): ?object
{
    return class_exists(AttentionService::class) ? new AttentionService(sources($over)) : null;
}

function build(array $over = []): array
{
    $service = svc($over);

    return $service === null ? ['ok' => 'class HostAgent\\Attention\\AttentionService is missing'] : $service->build();
}

/** The one plan line of a reply by plan id. */
function line(array $reply, int $id): array
{
    foreach ($reply['plans'] ?? [] as $l) {
        if (($l['plan_id'] ?? null) === $id) {
            return $l;
        }
    }

    return [];
}

/** The state of plan 100 for a given set of source overrides. */
function state_of(array $over, int $id = 100): string
{
    $reply = build($over);

    return (string)field(line($reply, $id), 'state');
}

// ---- PlanStallStore -------------------------------------------------------------------------------------------------

group('PlanStallStore: mark, list newest first, clear', static function (): void {
    fresh();
    if (!class_exists(PlanStallStore::class)) {
        assert_true(false, 'class HostAgent\\Stores\\PlanStallStore is missing');
        return;
    }
    assert_equal([], PlanStallStore::all(), 'an empty store lists nothing');
    PlanStallStore::mark(100, 'No session for 3 days', 'andres', 1000);
    PlanStallStore::mark(200, 'Blocked on review', null, 2000);
    PlanStallStore::mark(300, '  padded reason  ', 'claude:x', 1500);
    assert_equal([[200, 'Blocked on review', null, 2000], [300, 'padded reason', 'claude:x', 1500], [100, 'No session for 3 days', 'andres', 1000]],
        array_map(static fn ($r) => [$r['plan_id'], $r['reason'], $r['marked_by'], $r['marked_at']], PlanStallStore::all()), 'newest mark first; reason trimmed; marked_by defaults to null');
    $keys = array_keys(PlanStallStore::all()[0]);
    sort($keys);
    assert_equal(['marked_at', 'marked_by', 'plan_id', 'reason'], $keys, 'each row has exactly plan_id, reason, marked_by, marked_at');
    assert_true(is_int(PlanStallStore::all()[0]['plan_id']) && is_int(PlanStallStore::all()[0]['marked_at']), 'plan_id and marked_at are ints');

    PlanStallStore::mark(100, 'Still stalled', 'andres', 3000);
    $all = PlanStallStore::all();
    assert_equal(3, count($all), 'marking an already marked plan upserts, no second row');
    assert_equal([100, 'Still stalled', 3000], [$all[0]['plan_id'], $all[0]['reason'], $all[0]['marked_at']], 'and the new reason and time win, so it is now the newest');

    assert_equal(true, PlanStallStore::clear(200), 'clear of a marked plan returns true');
    assert_equal(false, PlanStallStore::clear(200), 'clear of an unmarked plan returns false');
    assert_equal([100, 300], array_map(static fn ($r) => $r['plan_id'], PlanStallStore::all()), 'only the cleared plan is gone');

    $before = time();
    PlanStallStore::mark(400, 'default clock');
    $row = array_values(array_filter(PlanStallStore::all(), static fn ($r) => $r['plan_id'] === 400))[0] ?? [];
    assert_true(($row['marked_at'] ?? 0) >= $before && ($row['marked_at'] ?? 0) <= time(), 'with no $now the mark time is the current time');
});

group('PlanStallStore: reason cap, refusals and the table', static function (): void {
    fresh();
    if (!class_exists(PlanStallStore::class)) {
        assert_true(false, 'class HostAgent\\Stores\\PlanStallStore is missing');
        return;
    }
    PlanStallStore::mark(1, str_repeat('r', 600), null, 10);
    assert_equal(500, strlen(PlanStallStore::all()[0]['reason'] ?? ''), 'a long reason is capped at 500 characters');
    PlanStallStore::mark(2, str_repeat('r', 500), null, 11);
    assert_equal(500, strlen(PlanStallStore::all()[0]['reason'] ?? ''), '500 characters are kept whole');
    PlanStallStore::mark(1, str_repeat('é', 600), null, 10);
    assert_equal(str_repeat('é', 500), PlanStallStore::all()[1]['reason'] ?? null, 'the reason cap counts Unicode characters and keeps valid UTF-8');

    foreach (['plan id 0' => [0, 'x'], 'negative plan id' => [-4, 'x'], 'empty reason' => [5, ''], 'blank reason' => [5, " \t\n"]] as $label => [$id, $reason]) {
        $threw = null;
        try {
            PlanStallStore::mark($id, $reason, null, 12);
        } catch (Throwable $e) {
            $threw = $e;
        }
        assert_true($threw instanceof InvalidArgumentException, "{$label}: throws InvalidArgumentException");
    }
    assert_equal([2, 1], array_map(static fn ($r) => $r['plan_id'], PlanStallStore::all()), 'a refused mark stores nothing');

    $pdo = new PDO('sqlite:' . getenv('LEDGER_SQLITE_FILE'));
    $columns = array_map(static fn ($c) => [$c['name'], (int)$c['pk']], $pdo->query('PRAGMA table_info(plan_stalls)')->fetchAll(PDO::FETCH_ASSOC));
    assert_equal([['plan_id', 1], ['reason', 0], ['marked_by', 0], ['marked_at', 0]], $columns, 'table plan_stalls lives in the ledger db with the contract columns');
});

// ---- build: shape ---------------------------------------------------------------------------------------------------

group('build: reply and plan line shape', static function (): void {
    fresh();
    $reply = build(['projects' => page([card('alpha', [pe(100, ['next_line' => 'claude | do step 101'])])], [['kind' => 'dropped_task', 'id' => 7]])]);
    assert_equal(true, $reply['ok'] ?? null, 'ok' . (($reply['ok'] ?? null) === true ? '' : ' - got ' . json_encode($reply)));
    $keys = array_keys($reply);
    sort($keys);
    assert_equal(['count', 'generated_at', 'loose_ends', 'messages', 'ok', 'plans', 'sources', 'stale_items'], $keys, 'the reply keys');
    assert_true(is_string($reply['generated_at'] ?? null) && $reply['generated_at'] !== '', 'generated_at is a string');
    assert_equal(['dibs' => 'ok', 'loose_ends' => 'ok', 'projects' => 'ok', 'wakes' => 'ok'], (function () use ($reply) { $s = $reply['sources'] ?? []; ksort($s); return $s; })(), 'every source is ok');
    assert_equal([], $reply['messages'] ?? 'missing', 'no messages when every source is fine');
    assert_equal([['kind' => 'dropped_task', 'id' => 7]], $reply['stale_items'] ?? 'missing', 'stale_items are the project page\'s own');

    $line = line($reply, 100);
    $lineKeys = array_keys($line);
    sort($lineKeys);
    assert_equal(['can_continue', 'handoff', 'launch', 'loose_ends', 'needs_action', 'next_line', 'next_step', 'owner', 'plan_id', 'progress', 'project', 'reason', 'stall_mark', 'state', 'title'], $lineKeys, 'a plan line has exactly the contract keys');
    assert_equal('Plan 100', $line['title'] ?? null, 'title');
    assert_equal(['key' => 'alpha', 'label' => 'Alpha'], $line['project'] ?? null, 'project is {key,label}');
    assert_equal(['total' => 3, 'open' => 2, 'closed' => 1], $line['progress'] ?? null, 'progress');
    assert_equal(['id' => 101, 'title' => 'Step 101'], $line['next_step'] ?? null, 'next_step is {id,title}');
    assert_equal('claude | do step 101', $line['next_line'] ?? null, 'next_line is passed through');
    assert_equal('do it', $line['handoff'] ?? null, 'handoff is the card\'s next_up handoff');
    assert_equal(null, field($line, 'stall_mark'), 'no stall mark');
    assert_equal([], $line['loose_ends'] ?? 'missing', 'no attached loose ends');
    $ownerKeys = array_keys($line['owner'] ?? []);
    sort($ownerKeys);
    assert_equal(['conversation_id', 'kind', 'label', 'session_name'], $ownerKeys, 'owner has kind, label, conversation_id, session_name');
});

// ---- build: state rules ---------------------------------------------------------------------------------------------

group('rule a and b: finished beats everything, an unread plan is unknown', static function (): void {
    fresh();
    $finished = pe(100, ['open' => 0, 'closed' => 3, 'next_up' => null]);
    $live = ['ledger' => [lrow('c1', ['task_id' => 101])], 'live_tasks' => ['sess-c1' => 101], 'stalls' => [['plan_id' => 100, 'reason' => 'x', 'marked_by' => null, 'marked_at' => NOW]]];
    $reply = build(['projects' => page([card('alpha', [$finished])])] + $live);
    $l = line($reply, 100);
    assert_equal('finished', $l['state'] ?? null, 'read with open 0 is finished, even with a live session and a stall mark');
    assert_equal(false, $l['needs_action'] ?? null, 'finished needs no action');
    assert_equal(false, $l['can_continue'] ?? null, 'and cannot be continued');
    assert_equal(0, $reply['count'] ?? null, 'and is not counted');

    $unread = pe(100, ['read' => false, 'total' => null, 'open' => null, 'closed' => null, 'next_up' => null, 'next_line' => null]);
    $reply = build(['projects' => page([card('alpha', [$unread])])] + $live);
    $l = line($reply, 100);
    assert_equal('unknown', $l['state'] ?? null, 'a plan that was not read is unknown, even with a live session');
    assert_equal(false, $l['needs_action'] ?? null, 'unknown needs no action');
    assert_equal(null, field($l, 'progress'), 'and has no progress');
    assert_equal(null, field($l, 'next_step'), 'and no next step');
    assert_equal(0, $reply['count'] ?? null, 'and is not counted');
});

group('rule c: a live bound session', static function (): void {
    fresh();
    $live = ['ledger' => [lrow('c1', ['task_id' => 102])], 'live_tasks' => ['sess-c1' => 102]];
    $reply = build($live);
    $l = line($reply, 100);
    assert_equal('active', $l['state'] ?? null, 'a live session on a step makes the plan active');
    assert_equal(['session', 'sess-c1', 'c1'], [$l['owner']['kind'] ?? null, $l['owner']['session_name'] ?? null, $l['owner']['conversation_id'] ?? null], 'owner is that session');
    assert_true(is_string($l['owner']['label'] ?? null) && $l['owner']['label'] !== '', 'with a label');
    assert_equal(false, $l['needs_action'] ?? null, 'active needs no action');

    assert_equal('active', state_of(['ledger' => [lrow('c1', ['task_id' => 100])], 'live_tasks' => ['sess-c1' => 100]]), 'a session on the plan id itself counts');
    assert_equal('active', state_of(['ledger' => [lrow('c1', ['task_id' => null])], 'live_tasks' => ['sess-c1' => 103], 'events' => ["claude\0c1" => ['task' => '103', 'state' => null, 'state_at' => null, 'previous_state_at' => null]]]), 'the row task falls back to its newest events task');
    assert_equal('stalled', state_of(['ledger' => [lrow('c1', ['task_id' => 102, 'archived_at' => NOW - 10])], 'live_tasks' => ['sess-c1' => 102]]), 'an archived ledger row is not live');
    assert_equal('stalled', state_of(['ledger' => [lrow('c1', ['task_id' => 102])], 'live_tasks' => []]), 'a ledger row whose session is not in live_tasks is not live');
    assert_equal('stalled', state_of(['ledger' => [lrow('c1', ['task_id' => 999])], 'live_tasks' => ['sess-c1' => 999]]), 'a live session on another task does not own this plan');

    $orphan = build(['live_tasks' => ['orphan-sess' => 101]]);
    $o = line($orphan, 100);
    assert_equal('active', $o['state'] ?? null, 'a live_tasks entry in ids with no ledger row also counts');
    assert_equal(['session', 'orphan-sess', 'orphan-sess'], [$o['owner']['kind'] ?? null, $o['owner']['session_name'] ?? null, $o['owner']['label'] ?? null], 'labelled with its session name');

    $newest = build(['ledger' => [lrow('old', ['task_id' => 101, 'last_seen_at' => NOW - 500]), lrow('new', ['task_id' => 102, 'last_seen_at' => NOW - 5])], 'live_tasks' => ['sess-old' => 101, 'sess-new' => 102]]);
    assert_equal('new', line($newest, 100)['owner']['conversation_id'] ?? null, 'with several live sessions the newest last_seen one is the owner');
});

group('rule c: a live session waiting on Andres, and ready to merge', static function (): void {
    fresh();
    $base = ['live_tasks' => ['sess-c1' => 102]];
    $row = static fn (?string $end) => [lrow('c1', ['task_id' => 102, 'end_state' => $end])];
    assert_equal('waiting_on_andres', state_of(['ledger' => $row('waiting on andres')] + $base), 'end_state waiting on andres is waiting_on_andres');
    $l = line(build(['ledger' => $row('waiting on andres')] + $base), 100);
    assert_equal(true, $l['needs_action'] ?? null, 'which needs action');
    assert_equal(false, $l['can_continue'] ?? null, 'but cannot be continued (not stalled)');
    assert_equal('active', state_of(['ledger' => $row('continue here')] + $base), 'any other end_state is active');
    assert_equal('active', state_of(['ledger' => $row(null)] + $base), 'and no end_state is active');

    foreach (['Waiting on Andres: please push the branch' => true, 'Waiting on Andres: merge it when green' => true, 'Waiting on Andres: review the PR' => true,
        'Waiting on Andres: open the pull request' => true, 'Waiting on Andres: a decision on naming' => false, 'Waiting on Andres: approve the PRD' => false, 'Waiting on Andres: unpushable plan' => false] as $text => $merge) {
        $events = ["claude\0c1" => ['task' => '102', 'state' => $text, 'state_at' => NOW - 5, 'previous_state_at' => null]];
        assert_equal($merge ? 'ready_to_merge' : 'waiting_on_andres', state_of(['ledger' => $row('waiting on andres'), 'events' => $events] + $base), "\"{$text}\"");
    }
});

group('rule d: a claimed step with a live claim or a session', static function (): void {
    fresh();
    $with = static fn (array $rows) => ['projects' => page([card('alpha', [pe(100)], $rows)])];
    $l = line(build($with([claim_row(102, true)])), 100);
    assert_equal('active', $l['state'] ?? null, 'a live claim on a step makes the plan active');
    assert_equal('claim', $l['owner']['kind'] ?? null, 'owner is the claim');
    assert_true(is_string($l['owner']['label'] ?? null) && $l['owner']['label'] !== '', 'with a label');
    assert_equal('active', state_of($with([claim_row(100, true)])), 'a claim on the plan id counts');
    assert_equal('active', state_of($with([claim_row(103, false, ['session_name' => 's', 'conversation_id' => 'cs'])])), 'a lapsed claim whose task still has a session counts');
    assert_equal('stalled', state_of($with([claim_row(102, true, null, true)])), 'a dropped claim does not count');
    assert_equal('stalled', state_of($with([claim_row(102, false)])), 'a lapsed claim with no session does not count');
    assert_equal('stalled', state_of($with([claim_row(999, true)])), 'a claim on another task does not count');
});

group('rule e: a wake owns the plan', static function (): void {
    fresh();
    $start = static fn (string $prompt) => ['id' => 'w1', 'kind' => 'start', 'state' => 'scheduled', 'prompt' => $prompt, 'agent_session_id' => null];
    $l = line(build(['wakes' => [$start('Start plan 100 from its handoff')]]), 100);
    assert_equal('active', $l['state'] ?? null, 'a start wake naming the plan makes it active');
    assert_equal('wake', $l['owner']['kind'] ?? null, 'owner is the wake');
    assert_equal('active', state_of(['wakes' => [$start('Continue with task 102 now')]]), 'a start wake naming a step counts');
    assert_equal('stalled', state_of(['wakes' => [$start('Start plan 999')]]), 'a wake naming another plan does not');
    assert_equal('stalled', state_of(['wakes' => [$start('The plan 1000 handoff')]]), 'a longer number is not a match');
    assert_equal('stalled', state_of(['wakes' => [['id' => 'w2', 'kind' => 'resume', 'state' => 'scheduled', 'prompt' => 'Start plan 100', 'agent_session_id' => null]]]), 'only a start wake is matched by its prompt');

    $bound = ['ledger' => [lrow('cw', ['task_id' => 101, 'archived_at' => NOW - 30])]];
    $resume = ['id' => 'w3', 'kind' => 'resume', 'state' => 'scheduled', 'prompt' => 'go', 'agent_session_id' => 'cw'];
    assert_equal('active', state_of($bound + ['wakes' => [$resume]]), 'a wake whose session is a ledger row bound to the plan counts');
    assert_equal('stalled', state_of(['ledger' => [lrow('cw', ['task_id' => 999, 'archived_at' => NOW - 30])], 'wakes' => [$resume]]), 'a wake whose session serves another task does not');
    assert_equal('stalled', state_of($bound + ['wakes' => null]), 'an unreadable wake queue is skipped, not guessed');
});

group('rule f: the NEXT line names Andres', static function (): void {
    fresh();
    $with = static fn (?string $next) => ['projects' => page([card('alpha', [pe(100, ['next_line' => $next])])])];
    $l = line(build($with('Andres | decide the naming')), 100);
    assert_equal('waiting_on_andres', $l['state'] ?? null, 'a who-part naming Andres is waiting_on_andres');
    assert_equal('andres', $l['owner']['kind'] ?? null, 'owner is andres');
    assert_equal(true, $l['needs_action'] ?? null, 'which needs action');
    assert_equal('ready_to_merge', state_of($with('Andres | merge the branch')), 'with merge words, ready_to_merge');
    assert_equal('ready_to_merge', state_of($with('Andres | push and open the PR')), 'push counts');
    assert_equal('ready_to_merge', state_of($with('Andres | open a pull request')), 'the pull request words count');
    assert_equal('stalled', state_of($with('claude | ask Andres to merge')), 'Andres only after the first | is not the who-part');
    assert_equal('stalled', state_of($with('claude | build step 101')), 'a line for someone else does not match');
    assert_equal('stalled', state_of($with(null)), 'no NEXT line, no match');
});

group('rule g: the newest bound ledger row ended waiting on Andres', static function (): void {
    fresh();
    $arch = static fn (string $conv, string $end, int $task, int $last) => lrow($conv, ['task_id' => $task, 'archived_at' => $last, 'end_state' => $end, 'last_seen_at' => $last]);
    assert_equal('waiting_on_andres', state_of(['ledger' => [$arch('c1', 'waiting on andres', 102, NOW - 50)]]), 'an archived row ending waiting on andres');
    assert_equal('ready_to_merge', state_of(['ledger' => [$arch('c1', 'waiting on andres', 102, NOW - 50)], 'events' => ["claude\0c1" => ['task' => null, 'state' => 'Waiting on Andres: merge it', 'state_at' => NOW, 'previous_state_at' => null]]]), 'with merge words in its state line, ready_to_merge');
    assert_equal('stalled', state_of(['ledger' => [$arch('old', 'waiting on andres', 102, NOW - 500), $arch('new', 'done', 103, NOW - 50)]]), 'only the newest bound row counts: a newer row that ended done leaves the plan stalled');
    assert_equal('waiting_on_andres', state_of(['ledger' => [$arch('old', 'done', 102, NOW - 500), $arch('new', 'waiting on andres', 103, NOW - 50)]]), 'and a newer waiting row wins over an older done one');
    assert_equal('stalled', state_of(['ledger' => [$arch('c1', 'waiting on andres', 999, NOW - 50)]]), 'a row bound to another task does not count');
});

group('launch hints: the newest bound ledger row, else the project repo', static function (): void {
    fresh();
    $tmp = sys_get_temp_dir() . '/sessioneer-attn-hints-' . getmypid();
    foreach (['repo', 'second', 'new', 'old', 'other'] as $d) {
        @mkdir("{$tmp}/{$d}", 0700, true);
    }
    $none = ['workdir' => null, 'agent' => null, 'profile' => null, 'model' => null];
    assert_equal($none, line(build(), 100)['launch'] ?? 'missing', 'no ledger row and no repos: every hint is null');

    $repoCard = card('alpha', [pe(100)]) + ['repos' => [['ok' => false, 'path' => ''], ['path' => "{$tmp}/gone"], ['ok' => true, 'path' => "{$tmp}/repo"], ['path' => "{$tmp}/second"]]];
    assert_equal(['workdir' => "{$tmp}/repo"] + $none, line(build(['projects' => page([$repoCard])]), 100)['launch'] ?? null,
        'no bound row: the first repo whose folder exists');

    $rows = [
        lrow('other', ['task_id' => 999, 'last_seen_at' => NOW - 1, 'workdir' => "{$tmp}/other", 'profile' => 'x']),
        lrow('new', ['task_id' => 102, 'last_seen_at' => NOW - 5, 'workdir' => "{$tmp}/new", 'profile' => 'work', 'model' => 'opus', 'archived_at' => NOW - 2]),
        lrow('old', ['task_id' => 101, 'last_seen_at' => NOW - 500, 'workdir' => "{$tmp}/old", 'profile' => 'personal']),
    ];
    assert_equal(['workdir' => "{$tmp}/new", 'agent' => 'claude', 'profile' => 'work', 'model' => 'opus'],
        line(build(['projects' => page([$repoCard]), 'ledger' => $rows]), 100)['launch'] ?? null,
        'the newest row bound to the plan or a step wins over older rows, repos and rows on other tasks; archived rows count');

    $gone = [lrow('g', ['task_id' => 100, 'workdir' => "{$tmp}/removed-worktree", 'profile' => 'work'])];
    assert_equal(['workdir' => "{$tmp}/repo", 'agent' => 'claude', 'profile' => 'work', 'model' => null],
        line(build(['projects' => page([$repoCard]), 'ledger' => $gone]), 100)['launch'] ?? null,
        'a bound row whose folder is gone keeps its account but takes the repo folder');

    $blank = [lrow('b', ['task_id' => 100, 'agent' => 'codex', 'workdir' => '  ', 'profile' => ''])];
    assert_equal(['workdir' => null, 'agent' => 'codex', 'profile' => null, 'model' => null], line(build(['ledger' => $blank]), 100)['launch'] ?? null,
        'blank values are null');
    foreach (['repo', 'second', 'new', 'old', 'other'] as $d) {
        @rmdir("{$tmp}/{$d}");
    }
    @rmdir($tmp);
});

group('rule h: stalled, its reason and can_continue', static function (): void {
    fresh();
    $reply = build();
    $l = line($reply, 100);
    assert_equal('stalled', $l['state'] ?? null, 'nothing owns the next step: stalled');
    assert_equal('No live session, claim or wake owns the next step', $l['reason'] ?? null, 'the default reason');
    assert_equal(true, $l['needs_action'] ?? null, 'needs action');
    assert_equal(true, $l['can_continue'] ?? null, 'a stalled plan with a next step can be continued');
    assert_equal(['none'], [$l['owner']['kind'] ?? null], 'owner kind none');
    assert_equal(1, $reply['count'] ?? null, 'counted');

    $noStep = line(build(['projects' => page([card('alpha', [pe(100, ['next_up' => null])])])]), 100);
    assert_equal('stalled', $noStep['state'] ?? null, 'a plan with no next step is still stalled');
    assert_equal([null, false], [field($noStep, 'next_step'), $noStep['can_continue'] ?? null], 'but has no next_step and cannot be continued');

    $item = loose_item('Archived without a final status', 100, 101);
    $withLoose = line(build(['loose_ends' => loose_reply([$item, loose_item('Second one', null, 102, 'lc2')])]), 100);
    assert_equal('Archived without a final status', $withLoose['reason'] ?? null, 'the first attached loose end\'s detail is the reason');

    $mark = ['plan_id' => 100, 'reason' => 'Marked: waiting for a reviewer', 'marked_by' => 'andres', 'marked_at' => NOW - 10];
    $marked = line(build(['loose_ends' => loose_reply([$item]), 'stalls' => [$mark]]), 100);
    assert_equal('Marked: waiting for a reviewer', $marked['reason'] ?? null, 'a stall mark beats the loose end detail');
    assert_true(($marked['stall_mark'] ?? null) !== null && mentions($marked['stall_mark'], 'Marked: waiting for a reviewer'), 'and is shown as stall_mark');
    $other = line(build(['stalls' => [['plan_id' => 555, 'reason' => 'elsewhere', 'marked_by' => null, 'marked_at' => NOW]]]), 100);
    assert_equal(null, field($other, 'stall_mark'), 'a mark on another plan is not shown');
});

group('precedence: c over d over e over f over g over h', static function (): void {
    fresh();
    $all = static function (array $drop): array {
        $s = [
            'ledger' => [lrow('c1', ['task_id' => 101, 'end_state' => 'waiting on andres'])],
            'live_tasks' => ['sess-c1' => 101],
            'projects' => page([card('alpha', [pe(100, ['next_line' => 'Andres | decide'])], [claim_row(102, true)])]),
            'wakes' => [['id' => 'w1', 'kind' => 'start', 'state' => 'scheduled', 'prompt' => 'Start plan 100', 'agent_session_id' => null]],
        ];
        foreach ($drop as $key) {
            unset($s[$key]);
        }

        return $s;
    };
    $owner = static fn (array $s): array => [line(build($s), 100)['state'] ?? null, line(build($s), 100)['owner']['kind'] ?? null];
    assert_equal(['waiting_on_andres', 'session'], $owner($all([])), 'a live session waiting on Andres beats claim, wake and NEXT line (c)');
    $noSession = $all([]);
    $noSession['live_tasks'] = [];
    $noSession['ledger'] = [lrow('c1', ['task_id' => 101, 'end_state' => 'waiting on andres', 'archived_at' => NOW - 5])];
    assert_equal(['active', 'claim'], $owner($noSession), 'without the live session, the claim wins (d) over the wake, the NEXT line and the archived waiting row');
    $noClaim = $noSession;
    $noClaim['projects'] = page([card('alpha', [pe(100, ['next_line' => 'Andres | decide'])])]);
    assert_equal(['active', 'wake'], $owner($noClaim), 'without the claim, the wake wins (e)');
    $noWake = $noClaim;
    $noWake['wakes'] = [];
    assert_equal(['waiting_on_andres', 'andres'], $owner($noWake), 'without the wake, the NEXT line wins (f) and its owner is andres');
    $noNext = $noWake;
    $noNext['projects'] = page([card('alpha', [pe(100)])]);
    assert_equal('waiting_on_andres', state_of($noNext), 'without the NEXT line, the archived waiting row (g)');
    $noRow = $noNext;
    $noRow['ledger'] = [];
    assert_equal('stalled', state_of($noRow), 'and with nothing at all, stalled (h)');
});

// ---- build: ordering, dedupe, count ---------------------------------------------------------------------------------

group('sort, count and dedupe', static function (): void {
    fresh();
    $plans = [
        pe(10), pe(11),                                              // stalled
        pe(20, ['next_line' => 'Andres | merge it']),                // ready to merge
        pe(30, ['next_line' => 'Andres | decide']),                  // waiting on andres
        pe(40),                                                      // active (claim)
        pe(50, ['read' => false, 'total' => null, 'open' => null, 'closed' => null, 'next_up' => null]), // unknown
        pe(60, ['open' => 0, 'closed' => 3, 'next_up' => null]), pe(61, ['open' => 0, 'closed' => 3, 'next_up' => null]), // finished
    ];
    $reply = build(['projects' => page([card('alpha', $plans, [claim_row(41, true)])])]);
    assert_equal([11, 10, 20, 30, 40, 50, 61, 60], array_map(static fn ($l) => $l['plan_id'] ?? null, $reply['plans'] ?? []), 'stalled, ready to merge, waiting on Andres, active, unknown, finished, then plan id descending');
    assert_equal(['stalled', 'stalled', 'ready_to_merge', 'waiting_on_andres', 'active', 'unknown', 'finished', 'finished'], array_map(static fn ($l) => $l['state'] ?? null, $reply['plans'] ?? []), 'the states');
    assert_equal(4, $reply['count'] ?? null, 'count is the number of plans that need action');
    assert_equal(4, count(array_filter($reply['plans'] ?? [], static fn ($l) => ($l['needs_action'] ?? false) === true)), 'which matches the needs_action flags');

    $dup = build(['projects' => page([card('alpha', [pe(70)]), card('beta', [pe(70), pe(71)])])]);
    assert_equal([71, 70], array_map(static fn ($l) => $l['plan_id'] ?? null, $dup['plans'] ?? []), 'a plan listed by two cards appears once');
    assert_equal('alpha', line($dup, 70)['project']['key'] ?? null, 'the first card wins');
    assert_equal(2, $dup['count'] ?? null, 'and is counted once');
});

group('loose ends: attached by plan id, else task id; the rest stay on the page', static function (): void {
    fresh();
    $items = [
        loose_item('by plan id', 100, null, 'a'),
        loose_item('by task id', null, 102, 'b'),
        loose_item('plan elsewhere, task here', 999, 103, 'c'),
        loose_item('no plan, no task', null, null, 'd'),
        loose_item('other task', null, 888, 'e'),
    ];
    $reply = build(['loose_ends' => loose_reply($items)]);
    assert_equal(['by plan id', 'by task id', 'plan elsewhere, task here'], array_map(static fn ($i) => $i['detail'] ?? null, line($reply, 100)['loose_ends'] ?? []), 'a plan collects the items whose plan_id, else task_id, is in its ids');
    assert_equal(['no plan, no task', 'other task'], array_map(static fn ($i) => $i['detail'] ?? null, $reply['loose_ends'] ?? []), 'the reply keeps only the unattached ones, in order');
    assert_equal(1, $reply['count'] ?? null, 'loose ends never change the count');

    $plan200 = pe(200);
    $two = build(['projects' => page([card('alpha', [pe(100), $plan200])]), 'loose_ends' => loose_reply([loose_item('mine', 200, null, 'm')])]);
    assert_equal([], line($two, 100)['loose_ends'] ?? 'missing', 'an item attached to one plan is not on another');
    assert_equal(['mine'], array_map(static fn ($i) => $i['detail'] ?? null, line($two, 200)['loose_ends'] ?? []), 'only on its own');
});

group('failed sources never fail the reply', static function (): void {
    fresh();
    $bad = build(['projects' => ['ok' => false, 'message' => 'Dibs is down'], 'loose_ends' => loose_reply([loose_item('kept', 100, 101)])]);
    assert_equal(true, $bad['ok'] ?? null, 'a failed projects source still gives ok');
    assert_equal('failed', $bad['sources']['projects'] ?? null, 'and flags projects failed');
    assert_equal([[], 0], [$bad['plans'] ?? 'missing', $bad['count'] ?? 'missing'], 'with no plans and a count of 0');
    assert_equal(['kept'], array_map(static fn ($i) => $i['detail'] ?? null, $bad['loose_ends'] ?? []), 'every loose end is unattached');
    assert_true(is_array($bad['messages'] ?? null) && count($bad['messages']) >= 1 && is_string($bad['messages'][0] ?? null), 'and a message says so');

    $falseProjects = build(['projects' => false]);
    assert_equal([true, 'failed', []], [$falseProjects['ok'] ?? null, $falseProjects['sources']['projects'] ?? null, $falseProjects['plans'] ?? 'missing'], 'a projects source returning false degrades without failing the reply');

    foreach (['ledger', 'events', 'live_tasks', 'stalls'] as $source) {
        $reply = build([$source => false]);
        assert_equal(true, $reply['ok'] ?? null, "{$source} returning false does not fail the reply");
        assert_equal('stalled', field(line($reply, 100), 'state'), "{$source} returning false still classifies the plan");
        assert_equal(1, $reply['count'] ?? null, "{$source} returning false keeps the action count");
    }

    $thrown = build(['projects' => static function () { throw new RuntimeException('boom'); }]);
    assert_equal([true, 'failed', []], [$thrown['ok'] ?? null, $thrown['sources']['projects'] ?? null, $thrown['plans'] ?? 'missing'], 'a projects source that throws is a failed source, not a failed reply');

    foreach (['loose_ends returns false' => false, 'loose_ends returns ok false' => ['ok' => false, 'message' => 'nope'], 'loose_ends throws' => static function () { throw new RuntimeException('boom'); }] as $label => $source) {
        $r = build(['loose_ends' => $source]);
        assert_equal([true, 'failed', 'failed'], [$r['ok'] ?? null, $r['sources']['loose_ends'] ?? null, $r['sources']['dibs'] ?? null], "{$label}: loose_ends and dibs are failed");
        assert_equal([], $r['loose_ends'] ?? 'missing', "{$label}: no loose ends");
        assert_equal('stalled', (string)field(line($r, 100), 'state'), "{$label}: the plans are still computed");
        assert_true(count($r['messages'] ?? []) >= 1, "{$label}: a message");
    }

    foreach (['dibs off' => 'off', 'dibs failed inside a good reply' => 'failed'] as $label => $dibs) {
        $r = build(['loose_ends' => loose_reply([], $dibs)]);
        assert_equal([$dibs, 'ok'], [$r['sources']['dibs'] ?? null, $r['sources']['loose_ends'] ?? null], "{$label}: dibs is the loose_ends dibs value");
    }

    foreach (['wakes false' => false, 'wakes null' => null, 'wakes throws' => static function () { throw new RuntimeException('at is gone'); }] as $label => $source) {
        $r = build(['wakes' => $source]);
        assert_equal([true, 'failed'], [$r['ok'] ?? null, $r['sources']['wakes'] ?? null], "{$label}: ok with wakes failed");
        assert_true(count($r['messages'] ?? []) >= 1, "{$label}: a message");
        assert_equal(1, count($r['plans'] ?? []), "{$label}: the plans are still listed");
    }
});

// ---- cache ----------------------------------------------------------------------------------------------------------

function seed(array $value, float $age): void
{
    ProjectStatusCacheStore::write('attention', $value, microtime(true) - $age);
}

function real_clock_sources(array $over = []): array
{
    return $over + ['clock' => static fn (): int => time()];
}

group('status: cold cache builds and writes, fresh cache is served, stale cache schedules a refresh', static function (): void {
    fresh();
    $scheduled = 0;
    $calls = 0;
    $over = real_clock_sources(['projects' => static function () use (&$calls): array { $calls++; return page([card('alpha', [pe(100)])]); }, 'schedule' => static function () use (&$scheduled): void { $scheduled++; }]);
    $service = class_exists(AttentionService::class) ? new AttentionService(sources($over)) : null;
    if ($service === null) {
        assert_true(false, 'class HostAgent\\Attention\\AttentionService is missing');
        return;
    }
    $cold = $service->status();
    assert_equal(true, $cold['ok'] ?? null, 'a cold status is built');
    assert_equal(['hit' => false, 'stale' => false], $cold['cache'] ?? null, 'and says it is not from the cache');
    assert_equal(1, $calls, 'with one projects read');
    assert_equal(0, $scheduled, 'and no background refresh');
    $stored = ProjectStatusCacheStore::read('attention');
    assert_true(is_array($stored) && ($stored['value']['ok'] ?? null) === true && is_array($stored['value']['plans'] ?? null), 'the page is written under the key attention');
    assert_equal(1, $stored['value']['count'] ?? null, 'with its count');

    $warm = $service->status();
    assert_equal(1, $calls, 'a fresh cache answers without reading sources');
    assert_equal(['hit' => true, 'stale' => false], $warm['cache'] ?? null, 'and says it is a hit');
    assert_equal($cold['plans'] ?? 'a', $warm['plans'] ?? 'b', 'with the same plans');
    assert_equal(0, $scheduled, 'and schedules nothing');

    seed($stored['value'], 1000);
    $old = $service->status();
    assert_equal(['hit' => true, 'stale' => true], $old['cache'] ?? null, 'a cache older than the TTL is returned, marked stale');
    assert_equal(1, $calls, 'without rebuilding');
    assert_equal(1, $scheduled, 'and schedules exactly one background refresh');
});

group('status: a cold cache with a failing build writes nothing', static function (): void {
    fresh();
    $service = class_exists(AttentionService::class) ? new AttentionService(sources(real_clock_sources(['projects' => ['ok' => false, 'message' => 'x']]))) : null;
    if ($service === null) {
        assert_true(false, 'class HostAgent\\Attention\\AttentionService is missing');
        return;
    }
    $reply = $service->status();
    assert_equal(true, $reply['ok'] ?? null, 'a failed projects source still answers');
    assert_equal('failed', $reply['sources']['projects'] ?? null, 'with the flag');
});

group('count: reads only the cache', static function (): void {
    fresh();
    $built = 0;
    $scheduled = 0;
    $over = real_clock_sources(['projects' => static function () use (&$built): array { $built++; return page([card('alpha', [pe(100)])]); }, 'schedule' => static function () use (&$scheduled): void { $scheduled++; }]);
    $service = class_exists(AttentionService::class) ? new AttentionService(sources($over)) : null;
    if ($service === null) {
        assert_true(false, 'class HostAgent\\Attention\\AttentionService is missing');
        return;
    }
    $cold = $service->count();
    assert_equal([true, null], [$cold['ok'] ?? null, field($cold, 'count')], 'a cold cache gives ok with a null count');
    assert_equal(0, $built, 'and never builds');
    assert_equal(1, $scheduled, 'but schedules a refresh');
    assert_true(is_bool($cold['stale'] ?? null), 'stale is a bool');

    seed(['ok' => true, 'count' => 3, 'plans' => [], 'loose_ends' => [], 'stale_items' => [], 'sources' => [], 'messages' => [], 'generated_at' => 'x'], 1);
    $fresh = $service->count();
    assert_equal([true, 3, false], [$fresh['ok'] ?? null, field($fresh, 'count'), $fresh['stale'] ?? null], 'a fresh cache gives its count');
    assert_equal(1, $scheduled, 'and schedules nothing more');

    seed(['ok' => true, 'count' => 5, 'plans' => [], 'loose_ends' => [], 'stale_items' => [], 'sources' => [], 'messages' => [], 'generated_at' => 'x'], 1000);
    $old = $service->count();
    assert_equal([true, 5, true], [$old['ok'] ?? null, field($old, 'count'), $old['stale'] ?? null], 'a stale cache still gives its count, marked stale');
    assert_equal(2, $scheduled, 'and schedules a refresh');
    assert_equal(0, $built, 'the sources were never read');
});

group('refresh and forget', static function (): void {
    fresh();
    $built = 0;
    $scheduled = 0;
    $over = real_clock_sources(['projects' => static function () use (&$built): array { $built++; return page([card('alpha', [pe(100), pe(200)])]); }, 'schedule' => static function () use (&$scheduled): void { $scheduled++; }]);
    $service = class_exists(AttentionService::class) ? new AttentionService(sources($over)) : null;
    if ($service === null) {
        assert_true(false, 'class HostAgent\\Attention\\AttentionService is missing');
        return;
    }
    seed(['ok' => true, 'count' => 99, 'plans' => [], 'loose_ends' => [], 'stale_items' => [], 'sources' => [], 'messages' => [], 'generated_at' => 'old'], 1);
    $reply = $service->refresh();
    assert_equal([true, 2, 1], [$reply['ok'] ?? null, $reply['count'] ?? null, $built], 'refresh builds from the sources even over a fresh cache');
    assert_equal(2, ProjectStatusCacheStore::read('attention')['value']['count'] ?? null, 'and replaces the cache');

    AttentionService::forget();
    $after = $service->status();
    assert_equal(true, $after['cache']['stale'] ?? null, 'after forget() the cached copy counts as stale');
    assert_equal(2, $after['count'] ?? null, 'and is still served');
    assert_equal(1, $scheduled, 'with a refresh scheduled');
    assert_equal(1, $built, 'and nothing rebuilt in the request');

    fresh();
    $threw = null;
    try {
        AttentionService::forget();
    } catch (Throwable $e) {
        $threw = $e;
    }
    assert_equal(null, $threw, 'forget() on a cold cache does nothing and does not throw');
    assert_equal(null, ProjectStatusCacheStore::read('attention'), 'and does not invent a cache entry');
});

// ---- host actions ---------------------------------------------------------------------------------------------------

group('host actions: attention, attention_count, attention_continue', static function (): void {
    fresh();
    $value = ['ok' => true, 'generated_at' => 'seeded', 'count' => 4, 'plans' => [], 'loose_ends' => [], 'stale_items' => [], 'sources' => ['projects' => 'ok', 'loose_ends' => 'ok', 'wakes' => 'ok', 'dibs' => 'ok'], 'messages' => []];
    seed($value, 1);
    $reply = dispatch_action(['action' => 'attention']);
    assert_equal([true, 'seeded', 4, true], [$reply['ok'] ?? null, $reply['generated_at'] ?? null, $reply['count'] ?? null, $reply['cache']['hit'] ?? null], 'attention answers status() from the cache');
    $count = dispatch_action(['action' => 'attention_count', 'count' => 99]);
    assert_equal([true, 4], [$count['ok'] ?? null, field($count, 'count')], 'attention_count answers count(), ignoring client keys');

    $bad = dispatch_action(['action' => 'attention_continue', 'plan_id' => 'abc']);
    assert_equal([false, 'plan_id must be a Dibs id, digits only'], [$bad['ok'] ?? null, $bad['message'] ?? null], 'attention_continue is routed to the continue service (its first refusal)');
    $off = dispatch_action(['action' => 'attention_continue', 'plan_id' => '123']);
    assert_equal([false, 'Continue is off: SESSIONEER_STEP_CMD is not set'], [$off['ok'] ?? null, $off['message'] ?? null], 'and with no step command it is off');
});

group('host action attention_prefill: request checks before any read', static function (): void {
    $bad = dispatch_action(['action' => 'attention_prefill', 'plan_id' => 'x', 'mode' => 'continue']);
    assert_equal([false, 'plan_id must be a Dibs id, digits only'], [$bad['ok'] ?? null, $bad['message'] ?? null], 'a bad id is refused');
    $mode = dispatch_action(['action' => 'attention_prefill', 'plan_id' => '123', 'mode' => 'launch']);
    assert_equal([false, 'mode must be continue or manager'], [$mode['ok'] ?? null, $mode['message'] ?? null], 'an unknown mode is refused');
});

test_exit();
