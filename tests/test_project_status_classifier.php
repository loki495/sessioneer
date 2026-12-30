<?php
declare(strict_types=1);

/**
 * HostAgent\Services\ProjectStatus\ProjectClassifier: classify(), bucket(), newest_plan() and
 * plan_progress(), the pure rules that turn DibsReader output into the project card numbers. No process,
 * no Dibs, no git, no filesystem: rows are arrays in the DibsReader::tasks() shape (id, state, labels,
 * parent, container, status, planned, claim, title) and plan_progress() reads a `todo:agent:show <plan>`
 * payload. Fixtures: tests/fixtures/dibs_todo_list_group.json (the raw `todo:agent:list` shape, converted
 * here the way DibsReader does) and tests/fixtures/project_status_plans.json (show payloads per scenario).
 *
 * Result shapes pinned here (the Contract names the methods and rules, these are the shapes the tests
 * assume, listed as questions in the test builder's report):
 *   classify():      ['counts' => [done, in_progress, planned, bug, request, other], 'bugs' => [[id, title,
 *                    bucket]...], 'requests' => [[id, title]...]]; counts are main buckets, so a claimed bug
 *                    is in counts.in_progress and only listed in bugs.
 *   bucket():        'done' | 'in_progress' | 'planned' | 'bug' | 'request' | 'other', null for a container.
 *   newest_plan():   the plan row, or null.
 *   plan_progress(): ['plan_id', 'total', 'open', 'closed', 'next_up' => null | ['id', 'title', 'handoff']].
 *
 * Groups: precedence, bug overlay, containers, Todo status, planned ancestors, unknown labels, done count,
 * the real list fixture, empty input, newest_plan, plan progress and next-up, handoff text.
 */

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/lib/assert.php';

use HostAgent\Services\ProjectStatus\ProjectClassifier;

const MISSING = 'class HostAgent\\Services\\ProjectStatus\\ProjectClassifier is missing';

/** Calls a ProjectClassifier method; a missing class gives a result no assertion accepts, never a fatal. */
function pc(string $method, mixed ...$args): mixed
{
    if (!class_exists(ProjectClassifier::class)) {
        return MISSING;
    }

    return ProjectClassifier::$method(...$args);
}

/** A DibsReader-shaped open task row with overrides. */
function t(int $id, array $over = []): array
{
    return $over + [
        'id' => $id, 'number' => $id, 'title' => "Synthetic {$id}", 'state' => 'OPEN', 'labels' => [], 'parent' => null,
        'container' => false, 'temporary' => false, 'modified_at' => 'Dec 13, 2026', 'closed_at' => null,
        'status' => null, 'planned' => null, 'due' => null, 'claim' => null,
    ];
}

/** A claim as DibsReader hands it over: any non-null array, live or lapsed. */
function claim(bool $alive = true): array
{
    return ['agentName' => 'claude:Synthetic:00000000-0000-0000-0000-000000000001', 'isExpired' => !$alive,
        'isCurrentlyAlive' => $alive, 'displayAlive' => $alive];
}

/** @param list<array<string, mixed>> $tasks @return array<int, array<string, mixed>> */
function index(array $tasks): array
{
    $byId = [];
    foreach ($tasks as $task) {
        $byId[$task['id']] = $task;
    }

    return $byId;
}

/** The bucket of the task with $id inside $tasks. */
function bucket_of(array $tasks, int $id): mixed
{
    $byId = index($tasks);

    return pc('bucket', $byId[$id], $byId);
}

/** A closed block as DibsReader::read() builds it. */
function closed(?int $total): array
{
    return ['available' => $total !== null, 'total' => $total, 'recent' => [], 'message' => $total === null ? 'unavailable' : null];
}

/** Counts from classify(), or the missing-class marker. */
function counts(array $tasks, ?int $closedTotal = 0): mixed
{
    $result = pc('classify', $tasks, closed($closedTotal));

    return is_array($result) ? ($result['counts'] ?? 'no counts key') : $result;
}

/** @return list<int>|mixed the ids in a classify() list, in order; a non-list (marker) comes back as is */
function ids(mixed $list): mixed
{
    return is_array($list) ? array_map(static fn ($item) => $item['id'] ?? -1, $list) : $list;
}

/** $key of $value when it is an array holding it, else a marker (null is a real answer). */
function cell(mixed $value, string|int $key): mixed
{
    return is_array($value) && array_key_exists($key, $value) ? $value[$key] : 'missing';
}

/** A key of a classify() result, or a marker. */
function part(array $tasks, string $key, ?int $closedTotal = 0): mixed
{
    $result = pc('classify', $tasks, closed($closedTotal));

    return is_array($result) ? ($result[$key] ?? 'no ' . $key . ' key') : $result;
}

/** @return array<string, array{tasks: list<array<string, mixed>>, show: array<string, mixed>}> */
function plan_fixtures(): array
{
    static $data = null;
    $data ??= json_decode((string)file_get_contents(__DIR__ . '/fixtures/project_status_plans.json'), true, 512, JSON_THROW_ON_ERROR);

    return $data;
}

/** plan_progress() over one scenario of the plans fixture. */
function progress(string $scenario): mixed
{
    $scenario = plan_fixtures()[$scenario];

    return pc('plan_progress', $scenario['show'], index($scenario['tasks']));
}

/** next_up of a plan_progress() result, or a marker. */
function next_up(mixed $progress): mixed
{
    return is_array($progress) && array_key_exists('next_up', $progress) ? $progress['next_up'] : 'no next_up key';
}

$zero = ['done' => 0, 'in_progress' => 0, 'planned' => 0, 'bug' => 0, 'request' => 0, 'other' => 0];

// ---------------------------------------------------------------------------------------------------
// Group: precedence. Open non-container tasks, first match wins:
// done > in progress (claim, or status In Progress) > planned (open plan ancestor, label next, planned
// date) > bug > request (feature request, idea, someday, backlog) > other.
// ---------------------------------------------------------------------------------------------------
echo "precedence\n";
$plan = t(10, ['labels' => ['plan']]);
assert_equal('done', bucket_of([t(1, ['state' => 'CLOSED'])], 1), 'CLOSED task: done');
assert_equal('done', bucket_of([t(1, ['state' => 'CLOSED', 'labels' => ['bug'], 'claim' => claim()])], 1), 'CLOSED bug with a claim: still done');
assert_equal('in_progress', bucket_of([t(1, ['claim' => claim()])], 1), 'live claim: in progress');
assert_equal('in_progress', bucket_of([t(1, ['claim' => claim(false)])], 1), 'lapsed claim: in progress (the dropped badge is an overlay)');
assert_equal('in_progress', bucket_of([t(1, ['status' => 'In Progress'])], 1), 'status In Progress: in progress');
assert_equal('in_progress', bucket_of([t(1, ['claim' => claim(), 'status' => 'In Progress'])], 1), 'claim and In Progress: in progress');
assert_equal('in_progress', bucket_of([$plan, t(1, ['parent' => 10, 'claim' => claim()])], 1), 'claimed child of an open plan: in progress beats planned');
assert_equal('in_progress', bucket_of([$plan, t(1, ['parent' => 10, 'status' => 'In Progress'])], 1), 'In Progress child of an open plan: in progress beats planned');
assert_equal('in_progress', bucket_of([t(1, ['labels' => ['next'], 'claim' => claim()])], 1), 'claimed task labelled next: in progress beats planned');
assert_equal('in_progress', bucket_of([t(1, ['labels' => ['bug'], 'claim' => claim()])], 1), 'claimed bug: in progress beats bug');
assert_equal('in_progress', bucket_of([t(1, ['labels' => ['feature request'], 'status' => 'In Progress'])], 1), 'In Progress request: in progress beats request');
assert_equal('planned', bucket_of([$plan, t(1, ['parent' => 10])], 1), 'child of an open plan: planned');
assert_equal('planned', bucket_of([t(1, ['labels' => ['next']])], 1), 'label next: planned');
assert_equal('planned', bucket_of([t(1, ['planned' => '2026-12-20'])], 1), 'planned date: planned');
assert_equal('planned', bucket_of([t(1, ['labels' => ['bug'], 'planned' => '2026-12-20'])], 1), 'planned bug: planned beats bug');
assert_equal('planned', bucket_of([$plan, t(1, ['parent' => 10, 'labels' => ['bug']])], 1), 'bug under an open plan: planned beats bug');
assert_equal('planned', bucket_of([$plan, t(1, ['parent' => 10, 'labels' => ['feature request']])], 1), 'request under an open plan: planned beats request');
assert_equal('planned', bucket_of([t(1, ['labels' => ['idea', 'next']])], 1), 'idea labelled next: planned, not a request');
assert_equal('bug', bucket_of([t(1, ['labels' => ['bug']])], 1), 'plain bug: bug');
assert_equal('bug', bucket_of([t(1, ['labels' => ['feature request', 'bug']])], 1), 'bug and request labels: bug beats request');
foreach (['feature request', 'idea', 'someday', 'backlog'] as $label) {
    assert_equal('request', bucket_of([t(1, ['labels' => [$label]])], 1), "label {$label}: request");
}
assert_equal('other', bucket_of([t(1)], 1), 'no labels, claim or status: other');
assert_equal('other', bucket_of([t(1, ['due' => '2026-12-20'])], 1), 'a due date alone is not planned: other');
assert_equal('other', bucket_of([t(1, ['labels' => ['agent task']])], 1), 'agent task label alone: other');

// ---------------------------------------------------------------------------------------------------
// Group: Todo status never counts as in progress.
// ---------------------------------------------------------------------------------------------------
echo "todo status\n";
assert_equal('other', bucket_of([t(1, ['status' => 'Todo'])], 1), 'status Todo alone: other');
assert_equal('planned', bucket_of([$plan, t(1, ['parent' => 10, 'status' => 'Todo'])], 1), 'status Todo under an open plan: planned');
assert_equal('bug', bucket_of([t(1, ['status' => 'Todo', 'labels' => ['bug']])], 1), 'status Todo on a bug: bug');
assert_equal('request', bucket_of([t(1, ['status' => 'Todo', 'labels' => ['idea']])], 1), 'status Todo on an idea: request');
assert_equal('other', bucket_of([t(1, ['status' => 'Blocked'])], 1), 'status Blocked alone: other');
assert_equal(array_replace($zero, ['other' => 1]), counts([t(1, ['status' => 'Todo'])]), 'classify: a Todo task is counted as other, not in progress');

// ---------------------------------------------------------------------------------------------------
// Group: planned through any plan ancestor, not only the direct parent.
// ---------------------------------------------------------------------------------------------------
echo "plan ancestors\n";
$deep = [
    t(20, ['labels' => ['plan']]),
    t(21, ['parent' => 20]),
    t(22, ['parent' => 21]),
    t(23, ['parent' => 22]),
];
assert_equal('planned', bucket_of($deep, 21), 'direct child of a plan: planned');
assert_equal('planned', bucket_of($deep, 22), 'grandchild under a plan through a plain task: planned');
assert_equal('planned', bucket_of($deep, 23), 'great-grandchild under a plan: planned');
$midPlan = [t(30), t(31, ['parent' => 30, 'labels' => ['plan']]), t(32, ['parent' => 31])];
assert_equal('planned', bucket_of($midPlan, 32), 'plan in the middle of the chain: planned');
assert_equal('other', bucket_of($midPlan, 31), 'the plan task itself is not its own ancestor (not planned by that rule)');
assert_equal('other', bucket_of($midPlan, 30), 'a task above a plan is not planned by it');
$closedPlan = [t(40, ['labels' => ['plan'], 'state' => 'CLOSED']), t(41, ['parent' => 40])];
assert_equal('other', bucket_of($closedPlan, 41), 'child of a CLOSED plan: other, only an open plan plans');
$plainParent = [t(50), t(51, ['parent' => 50])];
assert_equal('other', bucket_of($plainParent, 51), 'child of a plain task: other');
$outside = [t(60, ['parent' => 99999])];
assert_equal('other', bucket_of($outside, 60), 'parent outside the group: treated as top-level, other');
$outsidePlanChild = [t(61, ['labels' => ['plan'], 'parent' => 99999]), t(62, ['parent' => 61])];
assert_equal('planned', bucket_of($outsidePlanChild, 62), 'plan whose own parent is outside the group still plans its children');
$cycle = [t(70, ['parent' => 71]), t(71, ['parent' => 70])];
assert_equal('other', bucket_of($cycle, 70), 'a parent cycle ends instead of looping: other');
$planContainer = [t(80, ['labels' => ['plan'], 'container' => true]), t(81, ['parent' => 80])];
assert_equal('planned', bucket_of($planContainer, 81), 'child of a plan that is itself marked container: planned');

// ---------------------------------------------------------------------------------------------------
// Group: containers are excluded from counts and lists, and bucket() answers null for them.
// ---------------------------------------------------------------------------------------------------
echo "containers\n";
$container = t(90, ['container' => true]);
assert_equal(null, pc('bucket', $container, index([$container])), 'bucket of an open container: null');
$closedContainer = t(91, ['container' => true, 'state' => 'CLOSED']);
assert_equal(null, pc('bucket', $closedContainer, index([$closedContainer])), 'bucket of a closed container: null');
$mixed = [
    t(92, ['container' => true]),
    t(93, ['container' => true, 'labels' => ['bug']]),
    t(94, ['container' => true, 'labels' => ['feature request'], 'claim' => claim()]),
    t(95, ['container' => true, 'labels' => ['plan']]),
    t(96),
];
assert_equal(array_replace($zero, ['other' => 1]), counts($mixed), 'classify: only the one non-container task is counted');
assert_equal([], ids(part($mixed, 'bugs')), 'classify: a container bug is not in the bug list');
assert_equal([], ids(part($mixed, 'requests')), 'classify: a container request is not in the request list');
$chain = [t(97, ['container' => true, 'labels' => ['plan']]), t(98, ['parent' => 97, 'labels' => ['bug']])];
assert_equal(array_replace($zero, ['planned' => 1]), counts($chain), 'classify: a child of a container plan is counted, the container is not');

// ---------------------------------------------------------------------------------------------------
// Group: bug overlay. Every open bug is listed in bugs with its main bucket; counts carry the main bucket.
// ---------------------------------------------------------------------------------------------------
echo "bug overlay\n";
$bugs = [
    t(100, ['labels' => ['bug'], 'title' => 'Plain bug']),
    t(101, ['labels' => ['bug'], 'claim' => claim(), 'title' => 'Claimed bug']),
    t(102, ['labels' => ['bug'], 'status' => 'In Progress', 'title' => 'Started bug']),
    t(103, ['labels' => ['bug', 'next'], 'title' => 'Planned bug']),
    t(104, ['labels' => ['bug'], 'state' => 'CLOSED', 'title' => 'Closed bug']),
    t(105, ['labels' => ['bug'], 'container' => true]),
];
assert_equal(
    array_replace($zero, ['done' => 0, 'in_progress' => 2, 'planned' => 1, 'bug' => 1]),
    counts($bugs),
    'a claimed or In Progress bug counts once, as in progress; it is not also counted in the bug bucket'
);
assert_equal([100, 101, 102, 103], ids(part($bugs, 'bugs')), 'bug list: every open non-container bug, in input order, closed and container ones left out');
$listed = [];
foreach (is_array(part($bugs, 'bugs')) ? part($bugs, 'bugs') : [] as $bug) {
    $listed[$bug['id']] = $bug;
}
assert_equal('bug', $listed[100]['bucket'] ?? null, 'bug list entry for a plain bug carries bucket bug');
assert_equal('in_progress', $listed[101]['bucket'] ?? null, 'bug list entry for a claimed bug carries bucket in_progress');
assert_equal('in_progress', $listed[102]['bucket'] ?? null, 'bug list entry for an In Progress bug carries bucket in_progress');
assert_equal('planned', $listed[103]['bucket'] ?? null, 'bug list entry for a planned bug carries bucket planned');
assert_equal('Claimed bug', $listed[101]['title'] ?? null, 'bug list entry carries the title');
$oneBug = [t(106, ['labels' => ['bug'], 'claim' => claim()])];
$oneCounts = counts($oneBug);
$sum = is_array($oneCounts) ? array_sum($oneCounts) : $oneCounts;
assert_equal(1, $sum, 'one claimed bug adds exactly 1 across all counts (once in progress, never twice)');
assert_equal([106], ids(part($oneBug, 'bugs')), 'and shows once in the bug list');

// ---------------------------------------------------------------------------------------------------
// Group: request list is exactly the request bucket.
// ---------------------------------------------------------------------------------------------------
echo "requests\n";
$requests = [
    t(110, ['labels' => ['feature request']]),
    t(111, ['labels' => ['idea']]),
    t(112, ['labels' => ['someday']]),
    t(113, ['labels' => ['backlog']]),
    t(114, ['labels' => ['feature request'], 'claim' => claim()]),
    t(115, ['labels' => ['idea', 'next']]),
    t(116, ['labels' => ['feature request', 'bug']]),
    t(117, ['labels' => ['feature request'], 'state' => 'CLOSED']),
    t(118, ['labels' => ['feature request'], 'container' => true]),
    t(119, ['labels' => ['feature request'], 'title' => 'Titled request']),
];
assert_equal([110, 111, 112, 113, 119], ids(part($requests, 'requests')), 'request list: exactly the request bucket, in input order (claimed, planned, bug, closed and container ones excluded)');
assert_equal(5, cell(counts($requests), 'request'), 'counts.request matches the request list length');
assert_equal('Titled request', cell(cell(part($requests, 'requests'), 4), 'title'), 'request list entry carries the title');

// ---------------------------------------------------------------------------------------------------
// Group: unknown labels are counted as other.
// ---------------------------------------------------------------------------------------------------
echo "unknown labels\n";
$unknown = [
    t(120, ['labels' => ['mystery']]),
    t(121, ['labels' => ['Bug']]),
    t(122, ['labels' => ['agent task', 'documentation', 'good first issue']]),
    t(123, ['labels' => ['features request']]),
];
assert_equal(array_replace($zero, ['other' => 4]), counts($unknown), 'labels the rules do not know (including near misses) land in other');
assert_equal([], ids(part($unknown, 'bugs')), 'an unknown label never enters the bug list');
assert_equal([], ids(part($unknown, 'requests')), 'an unknown label never enters the request list');
assert_equal('other', bucket_of($unknown, 120), 'bucket of an unknown label: other');
assert_equal('bug', bucket_of([t(124, ['labels' => ['mystery', 'bug']])], 124), 'an unknown label beside a known one does not change the known bucket');

// ---------------------------------------------------------------------------------------------------
// Group: done comes from closed.total, never from CLOSED rows; null total means null, not zero.
// ---------------------------------------------------------------------------------------------------
echo "done count\n";
$withClosedRows = [t(130, ['state' => 'CLOSED']), t(131, ['state' => 'CLOSED']), t(132)];
assert_equal(array_replace($zero, ['done' => 41, 'other' => 1]), counts($withClosedRows, 41), 'done is closed.total (41), not the 2 CLOSED ancestor rows in the list');
assert_equal(array_replace($zero, ['done' => 0, 'other' => 1]), counts($withClosedRows, 0), 'closed.total 0: done is 0');
assert_equal(null, cell(counts($withClosedRows, null), 'done'), 'closed.total null: done is null');
assert_equal(1, cell(counts($withClosedRows, null), 'other'), 'closed.total null: the open counts stay usable');
$unavailable = pc('classify', [t(133)], ['available' => false, 'total' => null, 'recent' => [], 'message' => 'Closed-task counts are unavailable']);
assert_equal(null, cell(cell($unavailable, 'counts'), 'done'), 'a summary-unavailable closed block: done is null');
assert_equal(['done', 'in_progress', 'planned', 'bug', 'request', 'other'], is_array(counts([t(134)])) ? array_keys(counts([t(134)])) : counts([t(134)]), 'counts has exactly the six keys, in this order');

// ---------------------------------------------------------------------------------------------------
// Group: the real `todo:agent:list` fixture, converted the way DibsReader::task() does (membership of
// group 19 only, virtual and context rows skipped). Open non-container rows:
//   102, 103 children of plan 101 (planned); 105 planned date in group 19 (its In Progress belongs to
//   group 7 and must not leak in); 104 bug; 106 live claim + In Progress; 107 expired claim; 108 short
//   claim; 110 due date only (other); 101 and group-19 are containers; 109 is CLOSED.
// ---------------------------------------------------------------------------------------------------
echo "list fixture\n";
$raw = json_decode((string)file_get_contents(__DIR__ . '/fixtures/dibs_todo_list_group.json'), true, 512, JSON_THROW_ON_ERROR);
$fixtureTasks = [];
foreach ($raw['tasks'] as $row) {
    if (($row['virtual'] ?? false) === true || ($row['context'] ?? false) === true) {
        continue;
    }
    $membership = null;
    foreach ($row['memberships'] as $candidate) {
        if ($candidate['groupId'] === 19) {
            $membership = $candidate;
        }
    }
    if ($membership === null) {
        continue;
    }
    $fixtureTasks[] = [
        'id' => $row['id'], 'number' => $row['number'], 'title' => $row['title'], 'state' => $row['state'], 'labels' => $row['labels'],
        'parent' => $row['parent'], 'container' => $row['container'], 'temporary' => $row['temporary'],
        'modified_at' => $row['modifiedAt'], 'closed_at' => $row['closedAt'], 'status' => $membership['status'],
        'planned' => $membership['planned'], 'due' => $membership['due'], 'claim' => $row['claim'],
    ];
}
assert_equal(
    ['done' => 1, 'in_progress' => 3, 'planned' => 3, 'bug' => 1, 'request' => 0, 'other' => 1],
    counts($fixtureTasks, 1),
    'fixture counts: 3 in progress (106, 107, 108), 3 planned (102, 103, 105), 1 bug (104), 1 other (110), done from closed.total'
);
assert_equal([104], ids(part($fixtureTasks, 'bugs', 1)), 'fixture bug list: task 104');
assert_equal([], ids(part($fixtureTasks, 'requests', 1)), 'fixture request list: empty (105 is planned)');

// ---------------------------------------------------------------------------------------------------
// Group: empty input.
// ---------------------------------------------------------------------------------------------------
echo "empty input\n";
assert_equal(['counts' => $zero, 'bugs' => [], 'requests' => []], pc('classify', [], closed(0)), 'no tasks, closed total 0: all zero, empty lists');
assert_equal(array_replace($zero, ['done' => 7]), counts([], 7), 'no open tasks, closed total 7: only done');
assert_equal(null, cell(counts([], null), 'done'), 'no tasks, closed total null: done null');
assert_equal(null, pc('newest_plan', []), 'newest_plan of no tasks: null');
assert_equal(0, progress('empty')['total'] ?? 'missing', 'plan_progress of a plan with no children: total 0');
assert_equal(null, next_up(progress('empty')), 'plan_progress of a plan with no children: no next up');

// ---------------------------------------------------------------------------------------------------
// Group: newest_plan. Highest id label plan, OPEN, with at least one open child, top-level only (no plan
// ancestor). Returns the row, or null.
// ---------------------------------------------------------------------------------------------------
echo "newest plan\n";
$plans = [
    t(650, ['labels' => ['plan']]), t(651, ['parent' => 650]),
    t(700, ['labels' => ['plan']]), t(701, ['parent' => 700]),
    t(710, ['labels' => ['plan'], 'parent' => 700]), t(711, ['parent' => 710]),
    t(720, ['labels' => ['plan']]), t(721, ['parent' => 720, 'state' => 'CLOSED']),
    t(800, ['labels' => ['plan'], 'state' => 'CLOSED']), t(801, ['parent' => 800]),
    t(750, ['labels' => ['plan']]),
];
$newest = pc('newest_plan', $plans);
assert_equal(700, is_array($newest) ? ($newest['id'] ?? null) : $newest, 'newest plan is 700: skips 800 (closed), 750 (no children), 720 (only a closed child) and 710 (nested)');
$withoutTop = pc('newest_plan', array_values(array_filter($plans, static fn ($x) => !in_array($x['id'], [700, 701, 710, 711], true))));
assert_equal(650, is_array($withoutTop) ? ($withoutTop['id'] ?? null) : $withoutTop, 'without plan 700 and its tree the newest is 650');
assert_equal(null, pc('newest_plan', [t(1), t(2, ['parent' => 1]), t(3, ['labels' => ['bug']])]), 'no plan label anywhere: null');
assert_equal(null, pc('newest_plan', [t(5, ['labels' => ['plan']])]), 'a plan with no children: null');
assert_equal(null, pc('newest_plan', [t(5, ['labels' => ['plan']]), t(6, ['parent' => 5, 'state' => 'CLOSED'])]), 'a plan with only closed children: null');
assert_equal(null, pc('newest_plan', [t(5, ['labels' => ['plan'], 'state' => 'CLOSED']), t(6, ['parent' => 5])]), 'a closed plan with an open child: null');
$outsidePlan = pc('newest_plan', [t(5, ['labels' => ['plan'], 'parent' => 99999]), t(6, ['parent' => 5])]);
assert_equal(5, is_array($outsidePlan) ? ($outsidePlan['id'] ?? null) : $outsidePlan, 'a plan whose parent is outside the group is top-level: eligible');
$claimedChild = pc('newest_plan', [t(5, ['labels' => ['plan']]), t(6, ['parent' => 5, 'claim' => claim()])]);
assert_equal(5, is_array($claimedChild) ? ($claimedChild['id'] ?? null) : $claimedChild, 'a plan whose only open child is claimed still counts as having an open child');
assert_equal(null, pc('newest_plan', [t(5, ['labels' => ['plan']]), t(6, ['parent' => 5, 'container' => true, 'state' => 'CLOSED'])]), 'closed child container does not count');
$fixturePlan = pc('newest_plan', $fixtureTasks);
assert_equal(101, is_array($fixturePlan) ? ($fixturePlan['id'] ?? null) : $fixturePlan, 'list fixture: its only plan (101) has 2 open children and no plan ancestor, so it is the newest plan');

// ---------------------------------------------------------------------------------------------------
// Group: plan progress and next-up. One `todo:agent:show <plan>` payload plus the group's rows by id.
// Children come in show order; claim and status come from the rows, not from the show payload.
// ---------------------------------------------------------------------------------------------------
echo "plan progress\n";
$walk = progress('walk');
assert_equal(500, is_array($walk) ? ($walk['plan_id'] ?? null) : $walk, 'plan_progress carries the plan id');
assert_equal(8, $walk['total'] ?? null, 'walk: 8 children');
assert_equal(7, $walk['open'] ?? null, 'walk: 7 open children');
assert_equal(1, $walk['closed'] ?? null, 'walk: 1 closed child');
assert_equal(507, next_up($walk)['id'] ?? null, 'walk: next up is 507, skipping closed 501, claimed 502, Blocked 503 and labels waiting 504, decision needed 505, needs research 506');
assert_equal('Step first free', next_up($walk)['title'] ?? null, 'walk: next up carries the title');
assert_equal(null, cell(next_up($walk), 'handoff'), 'walk: no comments, handoff is null');
assert_equal(512, next_up(progress('lapsed_claim'))['id'] ?? null, 'a lapsed claim still blocks next up; a Todo-status child is eligible');
assert_equal(null, next_up(progress('exhausted')), 'every open child claimed or Blocked: next up is null');
assert_equal(3, progress('exhausted')['total'] ?? null, 'exhausted: totals still reported');
$outsideShow = progress('outside');
assert_equal(600, is_array($outsideShow) ? ($outsideShow['plan_id'] ?? null) : $outsideShow, 'a plan whose parent is outside the group still gets a progress');
assert_equal(601, next_up($outsideShow)['id'] ?? null, 'outside: next up is the first open child');
assert_equal(2, $outsideShow['total'] ?? null, 'outside: a child that is not in the group rows still counts as a child');
$orphanFirst = plan_fixtures()['outside'];
$orphanFirst['show']['children'] = array_reverse($orphanFirst['show']['children']);
$orphanProgress = pc('plan_progress', $orphanFirst['show'], index($orphanFirst['tasks']));
assert_equal(603, next_up($orphanProgress)['id'] ?? null, 'a child missing from the group rows (no claim or status known) is eligible, in show order');
$nested = progress('nested');
assert_equal(2, $nested['total'] ?? null, 'nested: the nested plan counts as one direct child');
assert_equal(2, $nested['open'] ?? null, 'nested: both direct children are open');
assert_equal(701, next_up($nested)['id'] ?? null, 'nested: next up is the first eligible direct child');
$swapped = plan_fixtures()['walk'];
$swapped['show']['children'] = array_reverse($swapped['show']['children']);
assert_equal(508, next_up(pc('plan_progress', $swapped['show'], index($swapped['tasks'])))['id'] ?? null, 'show order decides: reversed children give 508 first');
$closedRows = plan_fixtures()['walk'];
$closedRows['tasks'] = array_map(static fn ($row) => $row['id'] === 507 ? array_replace($row, ['claim' => claim()]) : $row, $closedRows['tasks']);
assert_equal(508, next_up(pc('plan_progress', $closedRows['show'], index($closedRows['tasks'])))['id'] ?? null, 'a claim in the group rows on 507 moves next up to 508');
$statusRows = plan_fixtures()['walk'];
$statusRows['tasks'] = array_map(static fn ($row) => $row['id'] === 507 ? array_replace($row, ['status' => 'Blocked']) : $row, $statusRows['tasks']);
assert_equal(508, next_up(pc('plan_progress', $statusRows['show'], index($statusRows['tasks'])))['id'] ?? null, 'status Blocked in the group rows on 507 moves next up to 508');
$noChildren = plan_fixtures()['walk'];
unset($noChildren['show']['children']);
$noChildrenProgress = pc('plan_progress', $noChildren['show'], index($noChildren['tasks']));
assert_equal(0, is_array($noChildrenProgress) ? ($noChildrenProgress['total'] ?? 'missing') : $noChildrenProgress, 'a show payload without a children key: total 0, no fatal');
assert_equal(null, next_up($noChildrenProgress), 'a show payload without a children key: no next up');

// ---------------------------------------------------------------------------------------------------
// Group: handoff text of the next-up task. The Next: line of the newest checkpoint comment, else its
// first 200 characters; withheld comments are never read.
// ---------------------------------------------------------------------------------------------------
echo "handoff\n";
assert_equal('build the classifier', cell(next_up(progress('handoff_next')), 'handoff'), 'newest comment has a Next: line: its text, trimmed, not the older comment line');
$fallbackScenario = plan_fixtures()['handoff_fallback']['show']['comments']['items'][1]['body'];
$fallback = cell(next_up(progress('handoff_fallback')), 'handoff');
assert_equal(200, is_string($fallback) ? strlen($fallback) : -1, 'no Next: line: handoff is 200 characters long');
assert_equal(substr($fallbackScenario, 0, 200), $fallback, 'no Next: line: handoff is the first 200 characters of the newest comment, not the older Next: line');
assert_equal(null, cell(next_up(progress('handoff_withheld_only')), 'handoff'), 'only a withheld comment: handoff is null');
assert_equal(531, next_up(progress('handoff_withheld_only'))['id'] ?? null, 'withheld handoff: the next-up task is still returned');
assert_equal('trusted step', cell(next_up(progress('handoff_withheld_newest')), 'handoff'), 'newest comment withheld: the older trusted comment is used');
assert_equal(null, cell(next_up(progress('handoff_none')), 'handoff'), 'no comments: handoff null');
assert_true(is_array(progress('handoff_withheld_only')) && !str_contains(json_encode(progress('handoff_withheld_only')) ?: '', 'hostile'), 'withheld comment text appears nowhere in the result');
assert_true(is_array(progress('handoff_withheld_newest')) && !str_contains(json_encode(progress('handoff_withheld_newest')) ?: '', 'hostile'), 'withheld newest comment text appears nowhere in the result');
$shortBody = plan_fixtures()['handoff_none'];
$shortBody['show']['comments']['items'] = [['id' => 1, 'author' => 'a', 'body' => 'Short checkpoint, nothing else.', 'withheld' => false, 'createdAt' => '2026-12-13T10:00:00+00:00', 'revision' => 1]];
assert_equal('Short checkpoint, nothing else.', cell(next_up(pc('plan_progress', $shortBody['show'], index($shortBody['tasks']))), 'handoff'), 'a short comment without Next: is returned whole');
$emptyNext = plan_fixtures()['handoff_none'];
$emptyNext['show']['comments']['items'] = [['id' => 1, 'author' => 'a', 'body' => "Checkpoint\nNext:   \nNotes: x", 'withheld' => false, 'createdAt' => '2026-12-13T10:00:00+00:00', 'revision' => 1]];
assert_equal("Checkpoint\nNext:   \nNotes: x", cell(next_up(pc('plan_progress', $emptyNext['show'], index($emptyNext['tasks']))), 'handoff'), 'an empty Next: line is not a Next: line: falls back to the first 200 characters');

test_exit();
