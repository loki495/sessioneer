<?php
declare(strict_types=1);

/**
 * Attention page, step 21 of Dibs plan 2996 (task 3082), Contract item 1: every project card of
 * HostAgent\Services\ProjectStatus\ProjectStatusService gains `plans`. Written from the Contract only. Same isolation as
 * tests/test_project_status_service.php: both Dibs commands are tests/fixtures/project_status_cmd.php, the plan reader,
 * session lookup, clock and refresh scheduler are injected fakes, the map has no repositories (no git is run).
 *
 * API assumed (decisions of this test builder are listed in the report):
 *   card['plans']: list of every OPEN plan-labelled task of the card's group that has no plan ancestor, newest id first,
 *   at most 10. Each entry has exactly the keys plan_id (int), title, read (bool), total/open/closed (int|null),
 *   next_up (?{id,title,handoff}, ProjectClassifier::plan_progress), next_line (?string) and step_ids (list<int>).
 *     next_line: the `NEXT:` line (case-insensitive, at a line start) of the newest show comment whose first line starts
 *     with "Handoff:"; with no such comment, the last `NEXT:` line of the show body; text after "NEXT:" trimmed, 300 chars max.
 *     step_ids: ids of the show payload's children.
 *   An unreadable plan (reader null or throwing, or no reader): read false, total/open/closed/next_up/next_line null,
 *   step_ids = ids of the group rows whose parent is the plan. A failed read of a plan other than the newest adds no card
 *   note (the card stays undegraded). The newest plan reuses the existing read (one showPlan call per plan id).
 *   A card for a group with no plans has `plans` = []. Existing card keys are unchanged.
 *
 * Groups: list membership and order, entry values, next_line rules, the 300 cap and the 10 cap, unreadable plans, no reader.
 */

require __DIR__ . '/lib/session_state.php';

use HostAgent\Services\ProjectStatus\ProjectSessionJoin;
use HostAgent\Services\ProjectStatus\ProjectStatusService;

$root = state_env('project-status-plans');
foreach (['SESSIONEER_SELF', 'CODEX_THREAD_ID', 'CLAUDE_CONFIG_DIR', 'SESSIONEER_PROJECTS_CMD', 'SESSIONEER_PROJECTS_SUMMARY_CMD',
    'SESSIONEER_PROJECTS_TIMEOUT_SECONDS', 'SESSIONEER_CLAIMS_CMD', 'SESSIONEER_PROJECTS_SHOW_CMD'] as $key) {
    putenv($key);
}
putenv('PROJECT_STATUS_CACHE_TTL_SECONDS=30');
putenv('PROJECTS_CONFIG_FILE=' . $root . '/projects.php');
putenv('PSTATUS_SPEC=' . $root . '/spec.json');
putenv('PSTATUS_LOG=' . $root . '/dibs.log');

const NOW = 1797249600;

file_put_contents($root . '/projects.php', '<?php return ' . var_export([
    'alpha' => ['label' => 'Alpha', 'area' => 2, 'group' => 19, 'repos' => [], 'tags' => []],
    'beta' => ['label' => 'Beta', 'area' => 2, 'group' => 20, 'repos' => [], 'tags' => []],
], true) . ';');

function row(int $id, array $over = [], int $group = 19): array
{
    return $over + [
        'id' => $id, 'number' => $id, 'title' => "Task {$id}", 'state' => 'OPEN', 'temporary' => false,
        'modifiedAt' => 'Dec 13, 2026', 'closedAt' => null, 'parent' => null, 'remoteParent' => null,
        'container' => false, 'knowledge' => false,
        'memberships' => [['area' => 2, 'title' => 'Personal Projects', 'groupId' => $group, 'group' => 'G',
            'priority' => null, 'status' => null, 'color' => '#3b82f6', 'planned' => null, 'due' => null]],
        'labels' => [], 'context' => false, 'virtual' => false, 'claim' => null,
    ];
}

function set_dibs(array $alphaRows): void
{
    global $root;
    $out = static fn (array $rows): array => ['tasks' => $rows, 'sync' => '2026-12-14T11:00:00+00:00'];
    $summary = ['closed' => ['count' => 0, 'recent' => []]];
    file_put_contents($root . '/spec.json', json_encode([
        'tasks' => ['19' => $out($alphaRows), '20' => $out([row(500, [], 20)])],
        'summary' => ['19' => $summary, '20' => $summary],
    ]));
    $cmd = implode(' ', array_map('escapeshellarg', [PHP_BINARY, __DIR__ . '/fixtures/project_status_cmd.php']));
    putenv('SESSIONEER_PROJECTS_CMD=' . $cmd);
    putenv('SESSIONEER_PROJECTS_SUMMARY_CMD=' . $cmd);
}

/** @param list<array<string, mixed>> $children */
function show_doc(int $id, string $body, array $children, array $comments = []): array
{
    return ['id' => $id, 'title' => "Plan {$id}", 'body' => $body, 'children' => $children,
        'comments' => ['items' => $comments, 'complete' => true]];
}

function comment(string $body, string $at): array
{
    return ['body' => $body, 'createdAt' => $at, 'withheld' => false];
}

function service(?callable $showPlan): ?object
{
    static $n = 0;
    putenv('SESSIONS_SQLITE_FILE=' . $GLOBALS['root'] . '/sessions-' . ++$n . '.sqlite');
    if (!class_exists(ProjectStatusService::class)) {
        return null;
    }

    return new ProjectStatusService(
        groups: static fn (): array => [['area' => 2, 'group' => 19, 'title' => 'Alpha'], ['area' => 2, 'group' => 20, 'title' => 'Beta']],
        showPlan: $showPlan,
        join: new ProjectSessionJoin(static fn (string $id): ?string => null, static fn (string $id): ?bool => false),
        activity: static fn (array $project, int $since): array => [],
        scheduleRefresh: static function (): void {},
        clock: static fn (): int => NOW,
    );
}

/** @return array<string, mixed> the card, or [] */
function card_of(?object $service, string $key): array
{
    $page = $service?->status() ?? [];
    foreach ($page['projects'] ?? [] as $card) {
        if (($card['key'] ?? null) === $key) {
            return $card;
        }
    }

    return [];
}

/** @return array<int, array<string, mixed>> plan entries by plan id (order lost) */
function by_plan(array $card): array
{
    $out = [];
    foreach ($card['plans'] ?? [] as $entry) {
        $out[$entry['plan_id'] ?? 0] = $entry;
    }

    return $out;
}

function group(string $title, callable $body): void
{
    fwrite(STDOUT, "{$title}\n");
    $body();
}

const ENTRY_KEYS = ['closed', 'next_line', 'next_up', 'open', 'plan_id', 'read', 'step_ids', 'title', 'total'];

/** Plans 150 (newest, with open child), 100, 90 (all steps closed), 80 (no children), a closed plan, a nested plan, a non-plan. */
function plan_rows(): array
{
    $plan = static fn (int $id, array $over = []): array => row($id, $over + ['labels' => ['plan'], 'title' => "Plan {$id}"]);

    return [
        $plan(80), $plan(90), row(91, ['parent' => 90, 'state' => 'CLOSED']), $plan(100), row(101, ['parent' => 100]),
        $plan(150), row(151, ['parent' => 150, 'claim' => ['agentName' => 'claude:worker:c1', 'isExpired' => false, 'isCurrentlyAlive' => true]]),
        row(153, ['parent' => 150]),
        $plan(170, ['state' => 'CLOSED']), $plan(180, ['parent' => 150]), row(190),
    ];
}

function plan_docs(): array
{
    return [
        150 => show_doc(150, "Plan body\nNEXT: from the body", [
            ['id' => 151, 'state' => 'OPEN', 'title' => 'Step 151'], ['id' => 152, 'state' => 'CLOSED', 'title' => 'Step 152'], ['id' => 153, 'state' => 'OPEN', 'title' => 'Step 153'],
        ], [
            comment("Handoff: old\nNEXT: old thing", '2026-12-10T10:00:00+00:00'),
            comment("Handoff: newest\nnotes here\nnext:   claude | do step 153  \nNEXT: not this one", '2026-12-12T10:00:00+00:00'),
            comment("Checkpoint, not a handoff\nNEXT: ignored", '2026-12-13T10:00:00+00:00'),
        ]),
        100 => show_doc(100, "Intro\nNEXT: first\nmore text\nnext: second line", [['id' => 101, 'state' => 'OPEN', 'title' => 'Step 101']]),
        90 => show_doc(90, 'NEXT: ' . str_repeat('x', 400), [['id' => 91, 'state' => 'CLOSED', 'title' => 'Step 91'], ['id' => 92, 'state' => 'CLOSED', 'title' => 'Step 92']]),
        80 => show_doc(80, "No pointer here\nMentions NEXT: mid-line only", []),
    ];
}

group('plans: open plan-labelled tasks without a plan ancestor, newest id first', static function (): void {
    set_dibs(plan_rows());
    $docs = plan_docs();
    $asked = [];
    $service = service(static function (int $id) use ($docs, &$asked): ?array {
        $asked[] = $id;

        return $docs[$id] ?? null;
    });
    $alpha = card_of($service, 'alpha');
    assert_true(array_key_exists('plans', $alpha), 'the card has a plans key');
    assert_equal([150, 100, 90, 80], array_map(static fn ($e) => $e['plan_id'] ?? null, $alpha['plans'] ?? []), 'closed plans, nested plans and non-plans are left out; newest id first');
    foreach ($alpha['plans'] ?? [] as $entry) {
        $keys = array_keys($entry);
        sort($keys);
        assert_equal(ENTRY_KEYS, $keys, 'plan ' . ($entry['plan_id'] ?? '?') . ': exactly the contract keys');
        assert_true(is_int($entry['plan_id'] ?? null), 'plan_id is an int');
    }
    $counts = array_count_values($asked);
    ksort($counts);
    assert_equal([80 => 1, 90 => 1, 100 => 1, 150 => 1], $counts, 'each plan is read once, the newest reusing the existing read');
    assert_equal(true, array_key_exists('counts', $alpha) && array_key_exists('next_up', $alpha) && array_key_exists('inflight', $alpha), 'existing card keys stay');
    assert_equal(150, $alpha['plan']['plan_id'] ?? null, 'and the existing plan key is unchanged');

    $beta = card_of($service, 'beta');
    assert_equal([], $beta['plans'] ?? 'missing', 'a group with no plan has an empty list');
});

group('plans: entry values from the show payload', static function (): void {
    set_dibs(plan_rows());
    $docs = plan_docs();
    $service = service(static fn (int $id): ?array => $docs[$id] ?? null);
    $plans = by_plan(card_of($service, 'alpha'));

    $p = $plans[150] ?? [];
    assert_equal(true, $p['read'] ?? null, '150: read');
    assert_equal('Plan 150', $p['title'] ?? null, '150: title');
    assert_equal([3, 2, 1], [$p['total'] ?? null, $p['open'] ?? null, $p['closed'] ?? null], '150: total, open, closed from the show children');
    assert_equal([151, 152, 153], $p['step_ids'] ?? null, '150: step_ids are the show children, closed ones included');
    assert_equal([153, 'Step 153'], [$p['next_up']['id'] ?? null, $p['next_up']['title'] ?? null], '150: next_up skips the claimed step');

    $q = $plans[90] ?? [];
    assert_equal([2, 0, 2], [$q['total'] ?? null, $q['open'] ?? null, $q['closed'] ?? null], '90: all steps closed');
    assert_equal(null, field_or_missing($q, 'next_up'), '90: no next_up');

    $r = $plans[80] ?? [];
    assert_equal([0, 0, 0], [$r['total'] ?? null, $r['open'] ?? null, $r['closed'] ?? null], '80: no children gives zero counts');
    assert_equal([], $r['step_ids'] ?? 'missing', '80: no step ids');
});

function field_or_missing(array $a, string $key): mixed
{
    return array_key_exists($key, $a) ? $a[$key] : 'missing';
}

group('plans: next_line rules (rule 729 NEXT: line)', static function (): void {
    set_dibs(plan_rows());
    $docs = plan_docs();
    $service = service(static fn (int $id): ?array => $docs[$id] ?? null);
    $plans = by_plan(card_of($service, 'alpha'));

    assert_equal('claude | do step 153', field_or_missing($plans[150] ?? [], 'next_line'), 'the newest Handoff: comment wins, its first NEXT: line, matched case-insensitively and trimmed; a newer non-handoff comment is ignored');
    assert_equal('second line', field_or_missing($plans[100] ?? [], 'next_line'), 'with no Handoff: comment, the LAST NEXT: line of the body, lower case allowed');
    assert_equal(300, strlen((string)field_or_missing($plans[90] ?? [], 'next_line')), 'the text is capped at 300 characters');
    assert_equal(str_repeat('x', 300), field_or_missing($plans[90] ?? [], 'next_line'), 'cutting the end, keeping the start');
    assert_equal(null, field_or_missing($plans[80] ?? [], 'next_line'), 'a NEXT: that is not at a line start, and no handoff, gives null');
});

group('plans: the next_line cap counts Unicode characters', static function (): void {
    set_dibs(plan_rows());
    $docs = plan_docs();
    $docs[90]['body'] = 'NEXT: ' . str_repeat('é', 400);
    $plans = by_plan(card_of(service(static fn (int $id): ?array => $docs[$id] ?? null), 'alpha'));
    assert_equal(str_repeat('é', 300), field_or_missing($plans[90] ?? [], 'next_line'), '300 Unicode characters are retained without cutting UTF-8');
});

group('plans: a Handoff: comment with no NEXT: line falls back to the body', static function (): void {
    set_dibs(plan_rows());
    $docs = plan_docs();
    $docs[100] = show_doc(100, "Body\nNEXT: from body", [['id' => 101, 'state' => 'OPEN', 'title' => 'Step 101']], [comment("Handoff: nothing to point at\njust prose", '2026-12-12T10:00:00+00:00')]);
    $service = service(static fn (int $id): ?array => $docs[$id] ?? null);
    $plans = by_plan(card_of($service, 'alpha'));
    assert_equal('from body', field_or_missing($plans[100] ?? [], 'next_line'), 'the newest Handoff: comment has no NEXT: line, so the body supplies it');
});

group('plans: an unreadable plan other than the newest', static function (): void {
    set_dibs(plan_rows());
    $docs = plan_docs();
    foreach (['returns null' => static fn (int $id): ?array => $id === 100 ? null : plan_docs()[$id] ?? null,
        'throws' => static function (int $id) use ($docs): ?array {
            if ($id === 100) {
                throw new RuntimeException('dibs down');
            }

            return $docs[$id] ?? null;
        }] as $label => $reader) {
        $alpha = card_of(service($reader), 'alpha');
        $p = by_plan($alpha)[100] ?? [];
        assert_equal(false, $p['read'] ?? null, "{$label}: read is false");
        assert_equal([null, null, null, null, null], [field_or_missing($p, 'total'), field_or_missing($p, 'open'), field_or_missing($p, 'closed'), field_or_missing($p, 'next_up'), field_or_missing($p, 'next_line')], "{$label}: numbers, next_up and next_line are null");
        assert_equal([101], $p['step_ids'] ?? null, "{$label}: step_ids are the group rows whose parent is the plan");
        assert_equal(true, by_plan($alpha)[150]['read'] ?? null, "{$label}: the other plans are unaffected");
        assert_equal(false, $alpha['degraded'] ?? null, "{$label}: a failed read of a non-newest plan adds no card note");
        assert_equal(null, field_or_missing($alpha, 'message'), "{$label}: and no message");
    }
});

group('plans: the newest plan unreadable, or no reader at all', static function (): void {
    set_dibs(plan_rows());
    $alpha = card_of(service(static fn (int $id): ?array => null), 'alpha');
    $p = by_plan($alpha)[150] ?? [];
    assert_equal(false, $p['read'] ?? null, 'newest plan, reader returns null: read is false');
    assert_equal([151, 153, 180], $p['step_ids'] ?? null, 'step_ids come from the group rows whose parent is the plan (the nested plan row included)');
    assert_equal([150, 100, 90, 80], array_map(static fn ($e) => $e['plan_id'] ?? null, $alpha['plans'] ?? []), 'every plan is still listed');
    assert_equal(true, $alpha['degraded'] ?? null, 'the existing card note for the newest plan stays');

    $none = card_of(service(null), 'alpha');
    assert_equal([150, 100, 90, 80], array_map(static fn ($e) => $e['plan_id'] ?? null, $none['plans'] ?? []), 'with no reader configured the plans are still listed');
    foreach ($none['plans'] ?? [] as $entry) {
        assert_equal(false, $entry['read'] ?? null, 'plan ' . ($entry['plan_id'] ?? '?') . ': read false without a reader');
        assert_equal(null, field_or_missing($entry, 'next_line'), 'plan ' . ($entry['plan_id'] ?? '?') . ': no next_line');
    }
});

group('plans: at most 10, newest first', static function (): void {
    $rows = [];
    $docs = [];
    for ($id = 300; $id <= 312; $id++) {
        $rows[] = row($id, ['labels' => ['plan'], 'title' => "Plan {$id}"]);
        $rows[] = row($id + 100, ['parent' => $id]);
        $docs[$id] = show_doc($id, '', [['id' => $id + 100, 'state' => 'OPEN', 'title' => 'S']]);
    }
    set_dibs($rows);
    $alpha = card_of(service(static fn (int $id): ?array => $docs[$id] ?? null), 'alpha');
    assert_equal(range(312, 303), array_map(static fn ($e) => $e['plan_id'] ?? null, $alpha['plans'] ?? []), 'thirteen open plans: the ten newest, newest first');
});

test_exit();
