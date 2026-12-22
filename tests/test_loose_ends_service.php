<?php
declare(strict_types=1);

/**
 * The `loose_ends` host action (HostAgent\Ledger\LooseEndsService::list, reached through dispatch_action): read-only
 * detection of five kinds of dropped work in the launch ledger. Everything is isolated: a fresh ledger file per
 * scenario, an empty history database path, the `at` stub of tests/lib/wake_fixture.php for the wake queue and the
 * map-driven stand-in tests/fixtures/loose_ends_step_cmd.php for Dibs. The service uses the real clock, so rows are
 * placed relative to time().
 *
 * Intent by group:
 *  - shape, days: reply keys, the 1..365 integer window, default 14, candidates by last_seen_at, successors from the
 *    whole ledger;
 *  - case 1 unfinished_on_open_plan: an archived conversation on a task whose plan still has open steps, unless it
 *    ended done / safe to archive / waiting on other work / continue elsewhere, was succeeded, or a live row works the plan;
 *  - case 2 no_task: no effective task (task_id, else the newest `task` event), except ollama and quick prompts;
 *  - case 3 waiting_without_wake: "waiting on other work" with no scheduled or running wake, no live child, no successor;
 *    an unreadable wake queue skips the case and sets wakes=failed;
 *  - case 4 handoff_not_started: the newest `Handoff:` comment on an open plan whose receiver has not started;
 *  - case 5 continue_without_launch: "continue elsewhere" with no successor and no fresh-start wake for its task;
 *  - dibs off / failed, the 60 read cap, one read per id, timeout;
 *  - nothing is written to the ledger, history, sidecars, the wake queue or Dibs.
 */

require_once __DIR__ . '/lib/assert.php';
require_once __DIR__ . '/lib/wake_fixture.php';

$rig = new WakeRig('loose-ends');
$root = $rig->root;
putenv('TMUX_SOCKET=' . $root . '/tmux/socket');
putenv('OPENCODE_SERVE_URL=http://127.0.0.1:1');
putenv('CLAUDE_HEADLESS_SOCKET=' . $root . '/no-claude-manager.sock');
putenv('CODEX_BRIDGE_SOCKET=' . $root . '/no-codex-bridge.sock');
putenv('SOCKET_CLIENT_FAIL_FAST_IF_ABSENT=1');
putenv('PUSH_SQLITE_FILE=' . $root . '/push.sqlite');
putenv('HISTORY_SQLITE_FILE=' . $root . '/history.sqlite');
putenv('LE_STEP_MAP=' . $root . '/steps.json');
putenv('LE_STEP_LOG=' . $root . '/steps.log');
putenv('SESSIONEER_STEP_CMD');
putenv('SESSIONEER_STEP_CMD_TIMEOUT_SECONDS');
putenv('SESSIONEER_DEBUG');
foreach (['SIDECAR_DIR', 'SESSIONS_SQLITE_FILE', 'HISTORY_SQLITE_FILE', 'LE_STEP_MAP'] as $var) {
    if (!str_starts_with((string)getenv($var), sys_get_temp_dir() . '/sessioneer-test-')) {
        fwrite(STDERR, "Refusing to run: {$var} is outside the temporary directory\n");
        exit(1);
    }
}

require_once dirname(__DIR__) . '/host-agent/lib/Sessions.php';

use HostAgent\Services\SessionWakeService;
use HostAgent\Stores\LaunchLedgerStore;

const LE_CASES = ['unfinished_on_open_plan', 'no_task', 'waiting_without_wake', 'handoff_not_started', 'continue_without_launch'];
const LE_KEYS = ['agent', 'archived', 'case', 'comment_id', 'conversation_id', 'detail', 'end_state', 'handoff_at', 'last_seen_at', 'plan_id', 'receiver', 'session_name', 'status_line', 'task_id', 'title', 'workdir'];

$NOW = time();
$scenarioNo = 0;

function le_t(int $secondsAgo): int
{
    return $GLOBALS['NOW'] - $secondsAgo;
}

/** A new empty ledger, an empty wake queue and no Dibs command. */
function le_fresh(): void
{
    global $rig, $root, $scenarioNo;
    $scenarioNo++;
    $path = $root . '/ledger-' . $scenarioNo . '.sqlite';
    if (!str_starts_with($path, sys_get_temp_dir() . '/sessioneer-test-')) {
        throw new RuntimeException('Refusing a ledger path outside the temporary directory');
    }
    putenv('LEDGER_SQLITE_FILE=' . $path);
    $rig->reset();
    putenv('SESSIONEER_STEP_CMD');
    putenv('SESSIONEER_STEP_CMD_TIMEOUT_SECONDS');
    @unlink($root . '/steps.log');
}

/** @param array<int|string, array<string, mixed>> $docs reply per Dibs id */
function le_dibs(array $docs): void
{
    global $root;
    file_put_contents($root . '/steps.json', json_encode($docs, JSON_THROW_ON_ERROR));
    putenv('SESSIONEER_STEP_CMD=' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/fixtures/loose_ends_step_cmd.php'));
    @unlink($root . '/steps.log');
}

/** @return list<array{int, string}> argument count and id of every read */
function le_reads(): array
{
    global $root;
    $lines = array_values(array_filter(explode("\n", (string)@file_get_contents($root . '/steps.log'))));

    return array_map(static fn (string $l): array => [(int)explode("\t", $l)[0], explode("\t", $l)[1]], $lines);
}

/** @param array<string, mixed> $o */
function le_row(string $id, array $o = []): void
{
    $agent = $o['agent'] ?? 'claude';
    $first = $o['first'] ?? le_t(7200);
    $last = $o['last'] ?? le_t(3600);
    $fields = ['session_name' => $o['name'] ?? 'sess-' . $id, 'title' => $o['title'] ?? 'Title ' . $id, 'workdir' => $o['workdir'] ?? '/w/le'];
    foreach (['task_id' => 'task', 'launcher' => 'launcher', 'launcher_id' => 'launcher_id', 'previous_conversation_id' => 'prev', 'parent' => 'parent'] as $field => $key) {
        if (isset($o[$key])) {
            $fields[$field] = $o[$key];
        }
    }
    if (isset($o['parent_conv'])) {
        $fields['parent'] = ['agent' => 'claude', 'profile' => null, 'agent_session_id' => $o['parent_conv'], 'name' => 'parent-name'];
    }
    LaunchLedgerStore::upsert($agent, $id, $fields, $first);
    if ($last !== $first) {
        LaunchLedgerStore::upsert($agent, $id, [], $last);
    }
    if ($o['archived'] ?? true) {
        LaunchLedgerStore::mark_archived($agent, $id, 'test', $last);
    }
    if (isset($o['end_state'])) {
        LaunchLedgerStore::set_end_state($agent, $id, $o['end_state']);
    }
    foreach ($o['states'] ?? [] as [$value, $at]) {
        LaunchLedgerStore::record_event($agent, $id, 'state', $value, $at);
    }
    foreach ($o['task_events'] ?? [] as [$value, $at]) {
        LaunchLedgerStore::record_event($agent, $id, 'task', (string)$value, $at);
    }
}

/** @return array<string, mixed> */
function le_doc(int $id, string $state = 'OPEN', ?array $parent = null, array $children = [], array $comments = [], ?string $title = null): array
{
    $doc = ['id' => $id, 'state' => $state, 'title' => $title ?? "Doc {$id}"];
    if ($parent !== null) {
        $doc['parent'] = $parent;
    }
    if ($children !== []) {
        $doc['children'] = $children;
    }
    $doc['comments'] = ['items' => $comments];

    return $doc;
}

/**
 * A plan and its steps as the docs Dibs would return.
 *
 * @param array<int, string> $kids step id => OPEN|CLOSED
 * @param array<int, list<array<string, mixed>>> $comments comments per doc id
 * @return array<int, array<string, mixed>>
 */
function le_plan(int $plan, array $kids, array $comments = [], string $planState = 'OPEN'): array
{
    $children = [];
    foreach ($kids as $id => $state) {
        $children[] = ['id' => $id, 'state' => $state];
    }
    $docs = [$plan => le_doc($plan, $planState, null, $children, $comments[$plan] ?? [], "Plan {$plan}")];
    foreach ($kids as $id => $state) {
        $docs[$id] = le_doc($id, $state, ['id' => $plan, 'state' => $planState], [], $comments[$id] ?? []);
    }

    return $docs;
}

/** @return array<string, mixed> */
function le_comment(int $id, string $body, int $at): array
{
    return ['id' => $id, 'body' => $body, 'createdAt' => gmdate('Y-m-d\TH:i:s\Z', $at)];
}

function le_wake_resume(int $job, int $at, string $conversation): void
{
    global $rig;
    $rig->add($job, $at, WakeRig::body(SessionWakeService::script('claude', $conversation, '/w/le', '', 'wake up')));
}

function le_wake_start(int $job, int $at, string $prompt): void
{
    global $rig;
    $rig->add($job, $at, WakeRig::body(SessionWakeService::start_script('claude', '/w/le', '', $prompt)));
}

/** @param array<string, mixed> $request @return array<string, mixed> */
function le_call(array $request = []): array
{
    if (!is_callable(['HostAgent\Ledger\LooseEndsService', 'list'])) {
        return ['<missing>' => 'HostAgent\Ledger\LooseEndsService::list'];
    }
    try {
        return \HostAgent\Ledger\LooseEndsService::list($request);
    } catch (Throwable $e) {
        assert_true(false, 'LooseEndsService::list did not throw (' . get_class($e) . ': ' . $e->getMessage() . ')');

        return ['<threw>' => $e->getMessage()];
    }
}

/** The value of a key that must be present, null being a legitimate value. */
function le_get(?array $item, string $key): mixed
{
    return is_array($item) && array_key_exists($key, $item) ? $item[$key] : '<absent>';
}

/** @return list<array<string, mixed>> */
function le_items(array $reply, ?string $case = null): array
{
    $items = is_array($reply['items'] ?? null) ? $reply['items'] : [];

    return array_values(array_filter($items, static fn (array $i): bool => $case === null || ($i['case'] ?? null) === $case));
}

/** @return array<string, mixed>|null */
function le_find(array $reply, string $case, string|int|null $key = null): ?array
{
    foreach (le_items($reply, $case) as $item) {
        if ($key === null || ($item['conversation_id'] ?? null) === $key || ($item['plan_id'] ?? null) === $key) {
            return $item;
        }
    }

    return null;
}

function le_flagged(array $reply, string $case, string|int $key): bool
{
    return le_find($reply, $case, $key) !== null;
}

function le_scenario(string $name, callable $fn): void
{
    echo "{$name}\n";
    try {
        $fn();
    } catch (Throwable $e) {
        assert_true(false, "{$name}: " . get_class($e) . ': ' . $e->getMessage());
    }
}

/** @return array<string, mixed> */
function le_ledger_dump(): array
{
    $rows = LaunchLedgerStore::list([], 1000);
    $dump = [];
    foreach ($rows as $row) {
        $dump[$row['agent'] . '/' . $row['conversation_id']] = [$row, LaunchLedgerStore::events($row['agent'], $row['conversation_id'])];
    }

    return $dump;
}

try {
    le_scenario('Reply shape and the days window', function (): void {
        le_fresh();
        le_row('d-in', ['last' => le_t(13 * 86400)]);
        le_row('d-out', ['last' => le_t(15 * 86400)]);
        $r = le_call();
        assert_equal(true, $r['ok'] ?? null, 'a request with no days is ok');
        $keys = array_keys($r);
        sort($keys);
        assert_equal(['days', 'dibs', 'items', 'ok', 'since', 'wakes'], $keys, 'the reply has exactly ok, days, since, dibs, wakes, items');
        assert_equal(14, $r['days'] ?? null, 'days defaults to 14');
        assert_true(is_int($r['since'] ?? null) && abs($r['since'] - (time() - 14 * 86400)) <= 10, 'since is now minus the window');
        assert_equal('off', $r['dibs'] ?? null, 'dibs is off with no step command');
        assert_equal('ok', $r['wakes'] ?? null, 'wakes is ok with a readable, empty queue');
        assert_true(le_flagged($r, 'no_task', 'd-in'), 'a row seen 13 days ago is a candidate under the default window');
        assert_true(!le_flagged($r, 'no_task', 'd-out'), 'a row seen 15 days ago is not');

        $r = le_call(['days' => 20]);
        assert_equal(20, $r['days'] ?? null, 'days is echoed');
        assert_true(le_flagged($r, 'no_task', 'd-out'), 'days 20 reaches the 15 day old row');
        le_row('d-recent', ['last' => le_t(7200)]);
        le_row('d-day', ['last' => le_t(30 * 3600)]);
        $r = le_call(['days' => 1]);
        assert_true(le_flagged($r, 'no_task', 'd-recent') && !le_flagged($r, 'no_task', 'd-day') && !le_flagged($r, 'no_task', 'd-in'), 'days 1 keeps a 2 hour old row and drops a 30 hour old one');
        assert_equal(1, $r['days'] ?? null, 'days 1 is accepted');
        assert_equal(365, le_call(['days' => 365])['days'] ?? null, 'days 365 is accepted');
        assert_equal(true, le_call(['days' => 365])['ok'] ?? null, 'days 365 is ok');
    });

    le_scenario('days validation', function (): void {
        le_fresh();
        foreach ([0, 366, -1, '7', '', 1.5, true, [], 'abc'] as $bad) {
            $r = le_call(['days' => $bad]);
            assert_equal(false, $r['ok'] ?? null, 'days ' . json_encode($bad) . ' is refused');
            assert_true(is_string($r['message'] ?? null) && str_contains($r['message'], 'days'), 'the refusal names days (' . json_encode($r['message'] ?? null) . ')');
            assert_true(!isset($r['items']), 'a refusal carries no items');
        }
        $viaDispatch = dispatch_action(['action' => 'loose_ends', 'days' => 0]);
        assert_equal(false, $viaDispatch['ok'] ?? null, 'dispatch_action refuses days 0 too');
        assert_true(str_contains((string)($viaDispatch['message'] ?? ''), 'days'), 'and names days');
        $ok = dispatch_action(['action' => 'loose_ends']);
        assert_equal(true, $ok['ok'] ?? null, 'dispatch_action loose_ends with no days is ok');
        assert_equal(14, $ok['days'] ?? null, 'and uses 14');
    });

    le_scenario('Item shape: a conversation item and a plan item', function (): void {
        global $rig;
        le_fresh();
        le_row('shape-5', ['task' => 321, 'end_state' => 'continue elsewhere', 'archived' => true, 'agent' => 'codex',
            'states' => [['Continue in a different session: older', le_t(5000)], ['Continue in a different session: pick up the cache', le_t(4000)]], 'first' => le_t(9000), 'last' => le_t(3000)]);
        $r = le_call();
        $item = le_find($r, 'continue_without_launch', 'shape-5');
        assert_true($item !== null, 'the fixture is flagged');
        $keys = array_keys($item ?? []);
        sort($keys);
        assert_equal(LE_KEYS, $keys, 'a conversation item has exactly the contract keys');
        assert_equal(['codex', 'shape-5', 'sess-shape-5', 'Title shape-5', '/w/le', true, le_t(3000), 'continue elsewhere', 321],
            [$item['agent'] ?? null, $item['conversation_id'] ?? null, $item['session_name'] ?? null, $item['title'] ?? null, $item['workdir'] ?? null, $item['archived'] ?? null, $item['last_seen_at'] ?? null, $item['end_state'] ?? null, $item['task_id'] ?? null], 'the row fields are carried');
        assert_equal('Continue in a different session: pick up the cache', $item['status_line'] ?? null, 'status_line is the newest state event');
        assert_true(is_string($item['detail'] ?? null) && $item['detail'] !== '', 'detail is a non-empty string');
        assert_equal([null, null, null, null], [le_get($item, 'plan_id'), le_get($item, 'comment_id'), le_get($item, 'handoff_at'), le_get($item, 'receiver')], 'plan_id, comment_id, handoff_at and receiver are null for a conversation item');

        le_fresh();
        $docs = le_plan(500, [501 => 'OPEN'], [500 => [le_comment(9001, "Handoff: from shape-src\nSession: shape-src\nResume: sessioneer --agent claude --resume recv-shape --workdir /w", le_t(1800))]]);
        le_row('shape-src', ['task' => 501, 'end_state' => 'done']);
        le_dibs($docs);
        $plan = le_find(le_call(), 'handoff_not_started', 500);
        assert_true($plan !== null, 'the plan fixture is flagged');
        $keys = array_keys($plan ?? []);
        sort($keys);
        assert_equal(LE_KEYS, $keys, 'a plan item has exactly the contract keys');
        assert_equal([null, null, null, 500, 500, 9001, le_t(1800), 'recv-shape', 'Plan 500'], [le_get($plan, 'agent'), le_get($plan, 'conversation_id'), le_get($plan, 'archived'), $plan['plan_id'] ?? null, $plan['task_id'] ?? null, $plan['comment_id'] ?? null, $plan['handoff_at'] ?? null, $plan['receiver'] ?? null, $plan['title'] ?? null], 'agent, conversation_id and archived are null; plan_id, task_id (the doc holding the comment), comment_id, handoff_at, receiver and the plan title are set');
    });

    le_scenario('Case 1: unfinished_on_open_plan, positives', function (): void {
        $plan = static fn (): array => le_plan(90, [100 => 'OPEN', 101 => 'OPEN']);
        foreach ([null, 'continue here', 'waiting on andres'] as $end) {
            le_fresh();
            le_row('a1', ['task' => 100] + ($end === null ? [] : ['end_state' => $end]));
            le_dibs($plan());
            $r = le_call();
            assert_true(le_flagged($r, 'unfinished_on_open_plan', 'a1'), 'an archived row on an open plan with end state ' . var_export($end, true) . ' is flagged');
            assert_equal('ok', $r['dibs'] ?? null, 'dibs is ok when the reads succeed');
            assert_equal(100, le_find($r, 'unfinished_on_open_plan', 'a1')['task_id'] ?? null, 'the item carries the task id');
        }
        le_fresh();
        le_row('a2', ['task' => 100]);
        le_dibs(le_plan(90, [100 => 'CLOSED', 101 => 'OPEN']));
        assert_true(le_flagged(le_call(), 'unfinished_on_open_plan', 'a2'), 'the task closed but a sibling step open: flagged');
        le_fresh();
        le_row('a3', ['task' => 100]);
        le_dibs([100 => le_doc(100)]);
        assert_true(le_flagged(le_call(), 'unfinished_on_open_plan', 'a3'), 'a standalone open task (no parent, no children) counts as its own open step');
        le_fresh();
        le_row('a4', ['task' => 100]);
        le_dibs([100 => le_doc(100, 'OPEN', null, [['id' => 110, 'state' => 'OPEN']]), 110 => le_doc(110, 'OPEN', ['id' => 100, 'state' => 'OPEN'])]);
        assert_true(le_flagged(le_call(), 'unfinished_on_open_plan', 'a4'), 'a task with children and no parent is the plan itself; an open child flags it');
        le_fresh();
        le_row('a5', ['task_events' => [['999', le_t(5000)], ['100', le_t(4000)]]]);
        le_dibs(le_plan(90, [100 => 'OPEN']));
        $r = le_call();
        assert_true(le_flagged($r, 'unfinished_on_open_plan', 'a5'), 'the effective task is the newest task event when task_id is empty');
        assert_true(!le_flagged($r, 'no_task', 'a5'), 'and such a row is not a no_task row');
        assert_equal('ok', $r['dibs'] ?? null, 'the older task event is not read');
        le_fresh();
        le_row('a6', ['task' => 100, 'task_events' => [['999', le_t(100)]]]);
        le_dibs(le_plan(90, [100 => 'OPEN']));
        assert_true(le_flagged(le_call(), 'unfinished_on_open_plan', 'a6'), 'task_id wins over a task event');
    });

    le_scenario('Case 1: clearing conditions', function (): void {
        foreach (['done', 'safe to archive', 'waiting on other work', 'continue elsewhere'] as $end) {
            le_fresh();
            le_row('a1', ['task' => 100, 'end_state' => $end]);
            le_dibs(le_plan(90, [100 => 'OPEN', 101 => 'OPEN']));
            assert_true(!le_flagged(le_call(), 'unfinished_on_open_plan', 'a1'), "end state {$end} is not flagged");
        }
        $variants = [
            'plan with every step closed' => [le_plan(90, [100 => 'CLOSED', 101 => 'CLOSED']), []],
            'a standalone closed task' => [[100 => le_doc(100, 'CLOSED')], []],
            'a task that is the plan, all children closed' => [[100 => le_doc(100, 'OPEN', null, [['id' => 110, 'state' => 'CLOSED']]), 110 => le_doc(110, 'CLOSED', ['id' => 100, 'state' => 'OPEN'])], []],
            'a live row on the plan itself' => [le_plan(90, [100 => 'OPEN', 101 => 'OPEN']), ['b1' => ['task' => 90, 'archived' => false]]],
            'a live row on a sibling step' => [le_plan(90, [100 => 'OPEN', 101 => 'OPEN']), ['b1' => ['task' => 101, 'archived' => false]]],
            'a live row on the same task' => [le_plan(90, [100 => 'OPEN', 101 => 'OPEN']), ['b1' => ['task' => 100, 'archived' => false]]],
            'a live row whose task is only a task event on the plan' => [le_plan(90, [100 => 'OPEN', 101 => 'OPEN']), ['b1' => ['archived' => false, 'task_events' => [['90', le_t(100)]]]]],
            'a live row outside the days window' => [le_plan(90, [100 => 'OPEN', 101 => 'OPEN']), ['b1' => ['task' => 90, 'archived' => false, 'last' => le_t(90 * 86400), 'first' => le_t(91 * 86400)]]],
            'a rotation successor' => [le_plan(90, [100 => 'OPEN', 101 => 'OPEN']), ['s1' => ['launcher' => 'rotation', 'launcher_id' => 'a1', 'archived' => true]]],
            'a successor naming previous_conversation_id' => [le_plan(90, [100 => 'OPEN', 101 => 'OPEN']), ['s1' => ['prev' => 'a1', 'archived' => true]]],
            'a successor outside the days window' => [le_plan(90, [100 => 'OPEN', 101 => 'OPEN']), ['s1' => ['prev' => 'a1', 'archived' => true, 'last' => le_t(60 * 86400), 'first' => le_t(61 * 86400)]]],
            'a child launched by it (no state events: any child is a successor)' => [le_plan(90, [100 => 'OPEN', 101 => 'OPEN']), ['s1' => ['parent_conv' => 'a1', 'archived' => true, 'first' => le_t(9000)]]],
        ];
        foreach ($variants as $label => [$docs, $others]) {
            le_fresh();
            le_row('a1', ['task' => 100]);
            foreach ($others as $id => $o) {
                le_row($id, $o);
            }
            le_dibs($docs);
            assert_true(!le_flagged(le_call(), 'unfinished_on_open_plan', 'a1'), "{$label}: not flagged");
        }

        le_fresh();
        le_row('a1', ['task' => 100, 'archived' => false]);
        le_dibs(le_plan(90, [100 => 'OPEN']));
        assert_true(!le_flagged(le_call(), 'unfinished_on_open_plan', 'a1'), 'a live (unarchived) row is not flagged');

        le_fresh();
        le_row('a1', ['task' => 100]);
        le_row('b1', ['task' => 555, 'archived' => false]);
        le_row('s1', ['parent_conv' => 'zzz', 'archived' => true]);
        le_dibs(le_plan(90, [100 => 'OPEN']));
        assert_true(le_flagged(le_call(), 'unfinished_on_open_plan', 'a1'), 'a live row on an unrelated task and an unrelated child do not clear it');

        le_fresh();
        le_row('a1', ['task' => 100, 'states' => [['Continue in this session: x', le_t(5000)], ['Waiting on Andres: y', le_t(1000)]]]);
        le_row('s1', ['parent_conv' => 'a1', 'archived' => true, 'first' => le_t(6000)]);
        le_dibs(le_plan(90, [100 => 'OPEN']));
        assert_true(le_flagged(le_call(), 'unfinished_on_open_plan', 'a1'), 'a child launched before the second-newest state event is not a successor');
        le_fresh();
        le_row('a1', ['task' => 100, 'states' => [['Continue in this session: x', le_t(5000)], ['Waiting on Andres: y', le_t(1000)]]]);
        le_row('s1', ['parent_conv' => 'a1', 'archived' => true, 'first' => le_t(4000)]);
        le_dibs(le_plan(90, [100 => 'OPEN']));
        assert_true(!le_flagged(le_call(), 'unfinished_on_open_plan', 'a1'), 'a child launched after it is a successor');
    });

    le_scenario('Case 2: no_task', function (): void {
        le_fresh();
        le_row('n1');
        le_row('n2', ['archived' => false, 'launcher' => 'cli']);
        le_row('n3', ['task' => 5]);
        le_row('n4', ['task_events' => [['5', le_t(100)]]]);
        le_row('n5', ['agent' => 'ollama']);
        le_row('n6', ['launcher' => 'quick prompt']);
        le_row('n7', ['agent' => 'codex']);
        $r = le_call();
        assert_equal('off', $r['dibs'] ?? null, 'no Dibs read is needed for this case');
        assert_true(le_flagged($r, 'no_task', 'n1'), 'a row with no task and no launcher is flagged');
        assert_true(le_flagged($r, 'no_task', 'n2'), 'a live row with an ordinary launcher is flagged');
        assert_true(le_flagged($r, 'no_task', 'n7'), 'a codex row is flagged');
        assert_true(!le_flagged($r, 'no_task', 'n3'), 'a row with task_id is not');
        assert_true(!le_flagged($r, 'no_task', 'n4'), 'a row with only a task event is not');
        assert_true(!le_flagged($r, 'no_task', 'n5'), 'an ollama row is not');
        assert_true(!le_flagged($r, 'no_task', 'n6'), 'a quick prompt launch is not');
        assert_equal('n1', le_find($r, 'no_task', 'n1')['conversation_id'] ?? null, 'the item names the conversation');
    });

    le_scenario('Case 3: waiting_without_wake', function (): void {
        global $rig;
        $row = ['task' => 700, 'end_state' => 'waiting on other work', 'states' => [['Waiting on other work: build', le_t(5000)], ['Waiting on other work: build still', le_t(1000)]]];
        le_fresh();
        le_row('w1', $row);
        $r = le_call();
        assert_true(le_flagged($r, 'waiting_without_wake', 'w1'), 'waiting on other work with nothing to wake it is flagged');
        assert_equal('ok', $r['wakes'] ?? null, 'wakes is ok');
        foreach (['continue here', 'waiting on andres', 'done'] as $end) {
            le_fresh();
            le_row('w1', ['end_state' => $end] + $row);
            assert_true(!le_flagged(le_call(), 'waiting_without_wake', 'w1'), "end state {$end} is not case 3");
        }

        le_fresh();
        le_row('w1', $row);
        le_wake_resume(31, time() + 3600, 'w1');
        assert_true(!le_flagged(le_call(), 'waiting_without_wake', 'w1'), 'a scheduled wake for the conversation clears it');
        le_fresh();
        le_row('w1', $row);
        $rig->add(32, time() - 120, WakeRig::body(SessionWakeService::script('claude', 'w1', '/w/le', '', 'running')), '=');
        assert_true(!le_flagged(le_call(), 'waiting_without_wake', 'w1'), 'a running wake clears it');
        le_fresh();
        le_row('w1', $row);
        le_wake_resume(33, time() - 7200, 'w1');
        assert_true(le_flagged(le_call(), 'waiting_without_wake', 'w1'), 'an overdue wake is neither scheduled nor running: still flagged');
        le_fresh();
        le_row('w1', $row);
        le_wake_resume(34, time() + 3600, 'someone-else');
        le_wake_start(35, time() + 3600, 'Continue from the handoff in Dibs task 700. Go.');
        assert_true(le_flagged(le_call(), 'waiting_without_wake', 'w1'), 'a wake for another conversation, or a fresh-start wake, does not clear it');

        le_fresh();
        le_row('w1', $row);
        le_row('h1', ['parent_conv' => 'w1', 'archived' => false, 'first' => le_t(6000)]);
        assert_true(!le_flagged(le_call(), 'waiting_without_wake', 'w1'), 'a live child helper (launched before the second-newest state) clears it');
        le_fresh();
        le_row('w1', $row);
        le_row('h1', ['parent_conv' => 'w1', 'archived' => true, 'first' => le_t(6000)]);
        assert_true(le_flagged(le_call(), 'waiting_without_wake', 'w1'), 'an archived child that is not a successor does not clear it');
        le_fresh();
        le_row('w1', $row);
        le_row('h1', ['parent_conv' => 'w1', 'archived' => true, 'first' => le_t(4000)]);
        assert_true(!le_flagged(le_call(), 'waiting_without_wake', 'w1'), 'a child launched after the second-newest state is a successor');
        le_fresh();
        le_row('w1', $row);
        le_row('s1', ['launcher' => 'rotation', 'launcher_id' => 'w1']);
        assert_true(!le_flagged(le_call(), 'waiting_without_wake', 'w1'), 'a rotation successor clears it');
        le_fresh();
        le_row('w1', $row);
        le_row('s1', ['prev' => 'w1']);
        assert_true(!le_flagged(le_call(), 'waiting_without_wake', 'w1'), 'a previous_conversation_id successor clears it');

        le_fresh();
        le_row('w1', $row);
        le_row('n1');
        file_put_contents($rig->dir . '/fail-l', '');
        $r = le_call();
        assert_equal('failed', $r['wakes'] ?? null, 'an unreadable wake queue sets wakes=failed');
        assert_true(!le_flagged($r, 'waiting_without_wake', 'w1'), 'and case 3 is skipped, not guessed');
        assert_true(le_flagged($r, 'no_task', 'n1'), 'the other cases still run');
        assert_equal(true, $r['ok'] ?? null, 'the call is still ok');
    });

    le_scenario('Case 5: continue_without_launch', function (): void {
        $row = ['task' => 321, 'end_state' => 'continue elsewhere', 'states' => [['Continue in a different session: a', le_t(5000)], ['Continue in a different session: b', le_t(1000)]]];
        le_fresh();
        le_row('k1', $row);
        assert_true(le_flagged(le_call(), 'continue_without_launch', 'k1'), 'continue elsewhere with no successor and no wake is flagged');
        foreach (['continue here', 'waiting on other work', 'done', 'safe to archive'] as $end) {
            le_fresh();
            le_row('k1', ['end_state' => $end] + $row);
            assert_true(!le_flagged(le_call(), 'continue_without_launch', 'k1'), "end state {$end} is not case 5");
        }
        le_fresh();
        le_row('k1', $row);
        le_row('s1', ['launcher' => 'rotation', 'launcher_id' => 'k1']);
        assert_true(!le_flagged(le_call(), 'continue_without_launch', 'k1'), 'a rotation successor clears it');
        le_fresh();
        le_row('k1', $row);
        le_row('s1', ['prev' => 'k1']);
        assert_true(!le_flagged(le_call(), 'continue_without_launch', 'k1'), 'a previous_conversation_id successor clears it');
        le_fresh();
        le_row('k1', $row);
        le_row('s1', ['parent_conv' => 'k1', 'first' => le_t(4000)]);
        assert_true(!le_flagged(le_call(), 'continue_without_launch', 'k1'), 'a child launched after the second-newest state event clears it');
        le_fresh();
        le_row('k1', $row);
        le_row('s1', ['parent_conv' => 'k1', 'first' => le_t(5000)]);
        assert_true(!le_flagged(le_call(), 'continue_without_launch', 'k1'), 'a child launched exactly at the second-newest state event clears it');
        le_fresh();
        le_row('k1', $row);
        le_row('s1', ['parent_conv' => 'k1', 'first' => le_t(6000)]);
        assert_true(le_flagged(le_call(), 'continue_without_launch', 'k1'), 'a child launched before the second-newest state event does not (it belongs to the earlier work)');
        le_fresh();
        le_row('k1', ['states' => [['Continue in a different session: only', le_t(1000)]]] + $row);
        le_row('s1', ['parent_conv' => 'k1', 'first' => le_t(9000)]);
        assert_true(!le_flagged(le_call(), 'continue_without_launch', 'k1'), 'with one state event any child is a successor');
        le_fresh();
        le_row('k1', $row);
        le_wake_start(41, time() + 3600, 'Continue from the handoff in Dibs task 321. Go.');
        assert_true(!le_flagged(le_call(), 'continue_without_launch', 'k1'), 'a fresh-start wake naming its task clears it');
        le_fresh();
        le_row('k1', $row);
        le_wake_start(42, time() + 3600, 'Continue from the handoff in Dibs task 999. Go.');
        le_wake_resume(43, time() + 3600, 'k1');
        assert_true(le_flagged(le_call(), 'continue_without_launch', 'k1'), 'a start wake naming another task, or a resume wake, does not');
        le_fresh();
        le_row('k1', ['task' => null, 'task_events' => [['321', le_t(100)]]] + $row);
        le_wake_start(44, time() + 3600, 'Continue from the handoff in Dibs task 321. Go.');
        assert_true(!le_flagged(le_call(), 'continue_without_launch', 'k1'), 'the wake is matched against the effective task (a task event counts)');
    });

    le_scenario('Case 4: handoff_not_started, positives and the item', function (): void {
        $handoff = "Handoff: step done in src1\nSession: src1\nResume: sessioneer --agent claude --resume recv-1 --workdir /w\nSteps left";
        le_fresh();
        le_row('src1', ['task' => 501, 'end_state' => 'done']);
        le_dibs(le_plan(500, [501 => 'OPEN', 502 => 'OPEN'], [500 => [le_comment(1, 'Status: fine', le_t(2500)), le_comment(2, $handoff, le_t(1800))]]));
        $r = le_call();
        $item = le_find($r, 'handoff_not_started', 500);
        assert_true($item !== null, 'an open plan with a handoff nobody started is flagged');
        assert_equal([2, 'recv-1', le_t(1800), 500], [$item['comment_id'] ?? null, $item['receiver'] ?? null, $item['handoff_at'] ?? null, $item['task_id'] ?? null], 'the handoff comment, receiver, time and holding doc are reported');
        assert_equal(1, count(le_items($r, 'handoff_not_started')), 'one item per plan');
        assert_equal('ok', $r['dibs'] ?? null, 'dibs ok');

        le_fresh();
        le_row('src1', ['task' => 501, 'end_state' => 'done']);
        le_row('src2', ['task' => 502, 'end_state' => 'done']);
        le_dibs(le_plan(500, [501 => 'OPEN', 502 => 'OPEN'], [501 => [le_comment(3, "\n\n  \nHandoff: leading blank lines\nSession: src1", le_t(1800))]]));
        $r = le_call();
        $item = le_find($r, 'handoff_not_started', 500);
        assert_true($item !== null, 'blank lines before Handoff: are skipped');
        assert_equal([501, 500, 3, null], [$item['task_id'] ?? null, $item['plan_id'] ?? null, $item['comment_id'] ?? null, le_get($item, 'receiver')], 'a handoff on a step reports that step as task_id, the plan as plan_id; no Resume line gives a null receiver');
        assert_equal(1, count(le_items($r, 'handoff_not_started')), 'two source rows on one plan still give one item');

        le_fresh();
        le_row('src1', ['task' => 501, 'end_state' => 'done']);
        le_dibs(le_plan(500, [501 => 'OPEN'], [500 => [le_comment(4, "Notes first\nHandoff: not on the first line", le_t(1800)), le_comment(5, 'Handoffs are fine', le_t(1700)), le_comment(6, 'handoff: lowercase', le_t(1600))]]));
        assert_true(!le_flagged(le_call(), 'handoff_not_started', 500), 'only a comment whose first non-blank line starts "Handoff:" is a handoff');

        le_fresh();
        le_row('src1', ['task' => 501, 'end_state' => 'done']);
        le_dibs(le_plan(500, [501 => 'OPEN'], [500 => [le_comment(7, "Handoff: x\nSession: src1", le_t(1800))]], 'CLOSED'));
        assert_true(!le_flagged(le_call(), 'handoff_not_started', 500), 'a CLOSED plan is not flagged');

        le_fresh();
        le_row('src1', ['task' => 501, 'end_state' => 'done']);
        le_dibs(le_plan(500, [501 => 'OPEN', 502 => 'CLOSED'], [500 => [le_comment(8, "Handoff: old\nSession: src1", le_t(5000))], 502 => [le_comment(9, "Handoff: newer but on a closed step\nSession: src1", le_t(1000))]]));
        assert_equal(8, le_find(le_call(), 'handoff_not_started', 500)['comment_id'] ?? null, 'a closed step\'s handoff is ignored');
    });

    le_scenario('Case 4: newest handoff wins', function (): void {
        $old = le_comment(10, "Handoff: first\nSession: src1\nResume: x --resume recv-old", le_t(5000));
        $new = le_comment(11, "Handoff: second\nSession: src1\nResume: x --resume recv-new", le_t(1800));
        foreach ([[$old, $new], [$new, $old]] as $order) {
            le_fresh();
            le_row('src1', ['task' => 501, 'end_state' => 'done']);
            le_row('r1', ['task' => 501, 'first' => le_t(3000), 'last' => le_t(2900), 'archived' => false]);
            le_dibs(le_plan(500, [501 => 'OPEN'], [500 => $order]));
            $item = le_find(le_call(), 'handoff_not_started', 500);
            assert_true($item !== null, 'the old handoff was picked up but the newer one was not: flagged');
            assert_equal([11, 'recv-new'], [$item['comment_id'] ?? null, $item['receiver'] ?? null], 'the newest handoff by createdAt is used whatever the list order');
        }
        le_fresh();
        le_row('src1', ['task' => 501, 'end_state' => 'done']);
        le_row('r1', ['task' => 501, 'first' => le_t(1000), 'last' => le_t(900), 'archived' => false]);
        le_dibs(le_plan(500, [501 => 'OPEN'], [500 => [$old, $new]]));
        assert_true(!le_flagged(le_call(), 'handoff_not_started', 500), 'started after the newest handoff: not flagged');
    });

    le_scenario('Case 4: started or covered', function (): void {
        global $rig;
        $comment = static fn (): array => [500 => [le_comment(20, "Handoff: from src1\nSession: src1\nResume: sessioneer --resume recv-1", le_t(1800))]];
        $base = static function (array $rows = [], ?array $docs = null) use ($comment): void {
            le_fresh();
            le_row('src1', ['task' => 501, 'end_state' => 'done']);
            foreach ($rows as $id => $o) {
                le_row($id, $o);
            }
            le_dibs($docs ?? le_plan(500, [501 => 'OPEN', 502 => 'OPEN'], $comment()));
        };
        $cases = [
            'a non-source row on a step started after the handoff' => [['r1' => ['task' => 501, 'first' => le_t(600), 'archived' => false]], true],
            'a row on the plan itself started after the handoff' => [['r1' => ['task' => 500, 'first' => le_t(600), 'archived' => false]], true],
            'a row on another step started exactly at the handoff time' => [['r1' => ['task' => 502, 'first' => le_t(1800), 'archived' => false]], true],
            'a row whose task is a task event, started after the handoff' => [['r1' => ['first' => le_t(600), 'archived' => false, 'task_events' => [['502', le_t(500)]]]], true],
            'the receiver conversation seen after the handoff' => [['recv-1' => ['last' => le_t(100), 'first' => le_t(100), 'archived' => false]], true],
            'the receiver conversation seen exactly at the handoff time' => [['recv-1' => ['last' => le_t(1800), 'first' => le_t(9000), 'archived' => false]], true],
            'a non-source row started before the handoff' => [['r1' => ['task' => 501, 'first' => le_t(3000), 'last' => le_t(100), 'archived' => false]], false],
            'the receiver last seen before the handoff' => [['recv-1' => ['last' => le_t(4000), 'first' => le_t(5000)]], false],
            'a row after the handoff on an unrelated task' => [['r1' => ['task' => 999, 'first' => le_t(600), 'archived' => false]], false],
            'the source itself seen after the handoff' => [['src1' => ['task' => 501, 'first' => le_t(600), 'end_state' => 'done']], false],
        ];
        foreach ($cases as $label => [$rows, $started]) {
            $base($rows);
            $r = le_call();
            assert_equal(!$started, le_flagged($r, 'handoff_not_started', 500), $label . ($started ? ': not flagged' : ': still flagged'));
        }

        $base();
        le_wake_resume(51, time() + 3600, 'recv-1');
        assert_true(!le_flagged(le_call(), 'handoff_not_started', 500), 'a scheduled wake for the receiver clears it');
        $base();
        le_wake_resume(52, time() + 3600, 'someone-else');
        assert_true(le_flagged(le_call(), 'handoff_not_started', 500), 'a wake for another conversation does not');
        $base();
        le_wake_start(53, time() + 3600, 'Continue from the handoff in Dibs task 500. Go.');
        assert_true(!le_flagged(le_call(), 'handoff_not_started', 500), 'a fresh-start wake naming the handoff task clears it');
        $base();
        le_wake_start(54, time() + 3600, 'Continue Dibs plan 500. Go.');
        assert_true(!le_flagged(le_call(), 'handoff_not_started', 500), 'a fresh-start wake naming the plan clears it');
        $base();
        le_wake_start(55, time() + 3600, 'Continue from the handoff in Dibs task 999. Go.');
        assert_true(le_flagged(le_call(), 'handoff_not_started', 500), 'a fresh-start wake naming an unrelated task does not');

        $onStep = [501 => [le_comment(21, "Handoff: from src1\nSession: src1", le_t(1800))]];
        $base([], le_plan(500, [501 => 'OPEN'], $onStep));
        le_wake_start(56, time() + 3600, 'Continue from the handoff in Dibs task 501. Go.');
        assert_true(!le_flagged(le_call(), 'handoff_not_started', 500), 'a handoff on a step: a wake naming that step clears it');
        $base([], le_plan(500, [501 => 'OPEN'], $onStep));
        le_wake_start(57, time() + 3600, 'Continue Dibs plan 500. Go.');
        assert_true(!le_flagged(le_call(), 'handoff_not_started', 500), 'a handoff on a step: a wake naming the plan clears it');

        $base();
        file_put_contents($rig->dir . '/fail-l', '');
        $r = le_call();
        assert_equal('failed', $r['wakes'] ?? null, 'an unreadable wake queue is reported');
    });

    le_scenario('Case 4: sources found by first line and Session line', function (): void {
        le_fresh();
        le_row('first-line-src', ['task' => 501, 'first' => le_t(600), 'archived' => false]);
        le_dibs(le_plan(500, [501 => 'OPEN'], [500 => [le_comment(30, "Handoff: from first-line-src, step 1 is done\nResume: x --resume recv-9", le_t(1800))]]));
        assert_true(le_flagged(le_call(), 'handoff_not_started', 500), 'a conversation id in the first line is a source, so its later row is not a starter');
        le_fresh();
        le_row('line-src', ['task' => 501, 'first' => le_t(600), 'archived' => false]);
        le_dibs(le_plan(500, [501 => 'OPEN'], [500 => [le_comment(31, "Handoff: step 1 is done\nSession: line-src\nResume: x --resume recv-9", le_t(1800))]]));
        assert_true(le_flagged(le_call(), 'handoff_not_started', 500), 'a conversation id on the Session: line is a source too');
        le_fresh();
        le_row('plain', ['task' => 501, 'first' => le_t(600), 'archived' => false]);
        le_dibs(le_plan(500, [501 => 'OPEN'], [500 => [le_comment(32, "Handoff: step 1 is done\nSession: someone-not-in-ledger\nResume: x --resume recv-9", le_t(1800))]]));
        assert_true(!le_flagged(le_call(), 'handoff_not_started', 500), 'a row that is not named as a source and started after the handoff counts as started');
    });

    $fixtures = static function (): void {
        le_fresh();
        le_row('c1a', ['task' => 100, 'last' => le_t(3000)]);
        le_row('c1b', ['task' => 101, 'last' => le_t(1000)]);
        le_row('c2', ['archived' => false]);
        le_row('c3', ['task' => 200, 'end_state' => 'waiting on other work']);
        le_row('src', ['task' => 501, 'end_state' => 'done', 'last' => le_t(3500)]);
        le_row('c5', ['task' => 300, 'end_state' => 'continue elsewhere']);
    };
    $dibsDocs = static fn (): array => le_plan(90, [100 => 'OPEN', 101 => 'OPEN'])
        + le_plan(500, [501 => 'OPEN'], [500 => [le_comment(60, "Handoff: x\nSession: src\nResume: a --resume recv-z", le_t(1800))]])
        + [200 => le_doc(200), 300 => le_doc(300)];

    le_scenario('Ordering by case, then newest first', function () use ($fixtures, $dibsDocs): void {
        $fixtures();
        le_dibs($dibsDocs());
        $r = le_call();
        $sequence = array_map(static fn (array $i): string => (string)$i['case'], le_items($r));
        assert_equal(['unfinished_on_open_plan', 'unfinished_on_open_plan', 'no_task', 'waiting_without_wake', 'handoff_not_started', 'continue_without_launch'], $sequence, 'items are ordered by case in the contract order');
        assert_equal(['c1b', 'c1a'], array_map(static fn (array $i): string => (string)$i['conversation_id'], le_items($r, 'unfinished_on_open_plan')), 'within a case, newest last_seen_at first');
        assert_equal('ok', $r['dibs'] ?? null, 'dibs ok');
        assert_equal('ok', $r['wakes'] ?? null, 'wakes ok');
    });

    le_scenario('Dibs off: cases 1 and 4 are skipped, the others run', function () use ($fixtures): void {
        $fixtures();
        $r = le_call();
        assert_equal('off', $r['dibs'] ?? null, 'dibs=off with SESSIONEER_STEP_CMD unset');
        assert_equal(true, $r['ok'] ?? null, 'still ok');
        assert_equal(['no_task', 'waiting_without_wake', 'continue_without_launch'], array_map(static fn (array $i): string => (string)$i['case'], le_items($r)), 'only cases 2, 3 and 5 appear');
        putenv('SESSIONEER_STEP_CMD=');
        assert_equal('off', le_call()['dibs'] ?? null, 'an empty command is off too');
    });

    le_scenario('Dibs failed: dependent items are skipped, the rest stay', function () use ($fixtures, $dibsDocs): void {
        $bad = [
            'a failing read' => ['exit' => 2],
            'exit 1 with a valid document' => ['exit' => 1] + le_doc(90),
            'malformed output' => ['raw' => 'not json at all'],
            'empty output' => ['raw' => ''],
            'a JSON list' => ['raw' => '[1,2]'],
            'another id in the document' => le_doc(91),
            'a bad state' => ['id' => 90, 'state' => 'MAYBE'],
            'no state' => ['id' => 90],
        ];
        foreach ($bad as $label => $reply) {
            $fixtures();
            $docs = $dibsDocs();
            $docs[90] = $reply;
            le_dibs($docs);
            $r = le_call();
            assert_equal('failed', $r['dibs'] ?? null, "{$label}: dibs=failed");
            assert_equal(true, $r['ok'] ?? null, "{$label}: the call is still ok");
            assert_true(le_items($r, 'unfinished_on_open_plan') === [], "{$label}: items that depend on the unreadable doc are skipped");
            assert_true(le_flagged($r, 'no_task', 'c2') && le_flagged($r, 'continue_without_launch', 'c5') && le_flagged($r, 'waiting_without_wake', 'c3'), "{$label}: the cases that need no Dibs remain");
            assert_true(le_flagged($r, 'handoff_not_started', 500), "{$label}: an unrelated plan is still checked");
        }
        $fixtures();
        $docs = $dibsDocs();
        unset($docs[90]);
        le_dibs($docs);
        assert_equal('failed', le_call()['dibs'] ?? null, 'a doc with no map entry (the command exits 2) is a failed read');
        $fixtures();
        $docs = $dibsDocs();
        $docs[500] = ['exit' => 2];
        le_dibs($docs);
        $r = le_call();
        assert_equal('failed', $r['dibs'] ?? null, 'the plan of case 4 unreadable: dibs=failed');
        assert_true(le_items($r, 'handoff_not_started') === [] && le_flagged($r, 'unfinished_on_open_plan', 'c1a'), 'case 4 is skipped and case 1 stays');
    });

    le_scenario('Dibs reads: arguments, once per id, at most 60, timeout', function (): void {
        le_fresh();
        le_row('t1', ['task' => 100]);
        le_row('t2', ['task' => 100]);
        le_dibs([100 => le_doc(100)]);
        le_call();
        $reads = le_reads();
        assert_equal([[1, '100']], $reads, 'two rows on one task cause one read, with the id as the only argument');

        le_fresh();
        for ($i = 0; $i < 70; $i++) {
            le_row("m{$i}", ['task' => 1000 + $i, 'last' => le_t(1000 + $i)]);
        }
        $docs = [];
        for ($i = 0; $i < 70; $i++) {
            $docs[1000 + $i] = le_doc(1000 + $i);
        }
        le_dibs($docs);
        $r = le_call();
        $reads = le_reads();
        assert_true(count($reads) <= 60, 'at most 60 reads per call (got ' . count($reads) . ')');
        assert_true(count($reads) > 0, 'but reads were made');
        assert_equal(count($reads), count(array_unique(array_column($reads, 1))), 'no id is read twice');
        assert_equal(true, $r['ok'] ?? null, 'the call is still ok');

        le_fresh();
        le_row('slow', ['task' => 100]);
        le_dibs([100 => ['sleep' => 4] + le_doc(100)]);
        putenv('SESSIONEER_STEP_CMD_TIMEOUT_SECONDS=1');
        $started = microtime(true);
        $r = le_call();
        assert_true(microtime(true) - $started < 3.5, 'a slow read is cut at SESSIONEER_STEP_CMD_TIMEOUT_SECONDS');
        assert_equal('failed', $r['dibs'] ?? null, 'and counts as a failed read');
        putenv('SESSIONEER_STEP_CMD_TIMEOUT_SECONDS');
    });

    le_scenario('Read-only: nothing is written', function () use ($fixtures, $dibsDocs): void {
        global $rig, $root;
        $fixtures();
        le_row('w9', ['task' => 700, 'end_state' => 'waiting on other work']);
        le_wake_resume(70, time() + 3600, 'someone');
        le_dibs($dibsDocs() + [700 => le_doc(700)]);
        $before = le_ledger_dump();
        $sidecars = glob($root . '/sidecars/*') ?: [];
        $rig->clear_calls();
        $r1 = le_call();
        $r2 = le_call();
        assert_equal($before, le_ledger_dump(), 'every ledger row and event is unchanged (last_seen_at included)');
        assert_equal(count($before), count(LaunchLedgerStore::list([], 1000)), 'no ledger row is created');
        assert_equal($sidecars, glob($root . '/sidecars/*') ?: [], 'no sidecar is written');
        assert_true(!file_exists($root . '/history.sqlite'), 'the history database is not created or touched');
        unset($r1['since'], $r2['since']);
        assert_equal($r1, $r2, 'a repeated call gives the same reply');
        assert_equal('ok', $r1['dibs'] ?? null, 'the fixture reads cleanly');
        foreach ($rig->calls() as $call) {
            assert_true(str_starts_with($call, '-l') || str_starts_with($call, '-c'), "the at queue is only listed and read (got: {$call})");
        }
        assert_equal('', $rig->removed(), 'no wake is cancelled');
        foreach (le_reads() as [$argc, $id]) {
            assert_equal(1, $argc, "the Dibs command for {$id} is given exactly the id");
        }
        $viaDispatch = dispatch_action(['action' => 'loose_ends', 'days' => 14]);
        assert_equal(['ok', 'days', 'since', 'dibs', 'wakes', 'items'], array_keys($viaDispatch), 'dispatch_action loose_ends returns the service reply');
    });
} finally {
    $rig->cleanup();
}

test_exit();
