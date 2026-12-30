<?php
declare(strict_types=1);

/**
 * Attention page, step 21 of Dibs plan 2996 (task 3082), Contract item 4: HostAgent\Attention\AttentionContinueService::continue,
 * the Continue button's host side. Written from the Contract only. Every dependency is injected (read, launch, live_tasks, quota,
 * park, forget), so no Dibs, tmux, claude or quota file is touched; workdirs are real temp directories. CACHE_DIR is a per-run
 * temp dir (tests/lib/session_state.php).
 *
 * API assumed (decisions of this test builder are listed in the report):
 *   AttentionContinueService::continue(array $request, array $deps = []): array, request key plan_id (int or digit string).
 *   deps: read(int): ?array (a raw SESSIONEER_STEP_CMD document), launch(array): array, live_tasks(): array<string, ?int>
 *   (session name => task id, as SidecarStore::tasks_by_session), quota(string $key): ?array{session_pct, week_pct},
 *   park: int, forget(): void.
 *   Document shape read(): {id, state, title, children:[{id,state,title}], comments:{items:[{id,body,createdAt}]},
 *   step:{model, effort, blockedBy:[{id,state}]}}.
 *   Refusals, in order, each exactly ['ok' => false, 'message' => ...]: bad id; no read dep and no SESSIONEER_STEP_CMD; the per-plan
 *   lock file CACHE_DIR/attention-continue-<id>.lock held; plan unreadable; plan not open; a live session on the plan or a child;
 *   no ready step; quota at or above park; no usable workdir. Success: launch(['step_id' => '<id>', 'launch' => true,
 *   'workdir' => dir] + model and effort when they match /\A[A-Za-z0-9._\[\]-]{1,64}\z/), reply + step_id (int), forget() once.
 *
 * Groups: id, off, lock, plan reads, live session, ready step, quota, workdir, launch request, success and failure, repeats.
 */

require __DIR__ . '/lib/session_state.php';

use HostAgent\Attention\AttentionContinueService;
use HostAgent\Services\Config;

$root = state_env('attention-continue');
foreach (['SESSIONEER_SELF', 'CODEX_THREAD_ID', 'CLAUDE_CONFIG_DIR', 'SESSIONEER_STEP_CMD'] as $key) {
    putenv($key);
}
mkdir(Config::cache_dir(), 0700, true);
foreach (['a', 'b', 'c'] as $dir) {
    mkdir($root . '/work-' . $dir, 0700, true);
}

const PLAN = 100;

function group(string $title, callable $body): void
{
    fwrite(STDOUT, "{$title}\n");
    $GLOBALS['log'] = ['read' => [], 'launch' => [], 'forget' => 0, 'quota' => 0];
    $body();
}

function work(string $letter): string
{
    return $GLOBALS['root'] . '/work-' . $letter;
}

function doc(int $id, array $over = []): array
{
    return $over + ['id' => $id, 'state' => 'OPEN', 'title' => "Task {$id}", 'children' => [], 'comments' => ['items' => []], 'step' => ['blockedBy' => []]];
}

function kids(int ...$ids): array
{
    return array_map(static fn (int $id): array => ['id' => $id, 'state' => 'OPEN', 'title' => "Step {$id}"], $ids);
}

function note(string $body, string $at, int $id): array
{
    return ['id' => $id, 'body' => $body, 'createdAt' => $at];
}

/** A map of Dibs id => document; an id that is missing reads as null. */
function deps(array $docs, array $over = []): array
{
    $deps = [
        'read' => static function (int $id) use ($docs): ?array {
            $GLOBALS['log']['read'][] = $id;

            return $docs[$id] ?? null;
        },
        'launch' => static function (array $request): array {
            $GLOBALS['log']['launch'][] = $request;

            return ['ok' => true, 'name' => 'claude-headless-9001', 'packet' => 'Continue.'];
        },
        'live_tasks' => static fn (): array => [],
        'quota' => static function (string $key): ?array {
            $GLOBALS['log']['quota']++;

            return ['session_pct' => 10, 'week_pct' => 20];
        },
        'park' => 90,
        'forget' => static function (): void {
            $GLOBALS['log']['forget']++;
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

/** The standard plan: open, one handoff comment naming work-b, steps 201 (ready) and 202. */
function plan_docs(array $stepOver = [], array $planOver = []): array
{
    return [
        PLAN => doc(PLAN, $planOver + ['children' => kids(201, 202), 'comments' => ['items' => [note("Handoff: go\nworkdir: " . work('b'), '2026-12-10T10:00:00+00:00', 1)]]]),
        201 => doc(201, $stepOver + ['step' => ['blockedBy' => [], 'model' => 'opus', 'effort' => 'high'], 'comments' => ['items' => [note("Checkpoint\nState:\nworkdir: " . work('a') . "\n", '2026-12-11T10:00:00+00:00', 2)]]]),
        202 => doc(202),
    ];
}

function go(mixed $planId, array $deps): array
{
    if (!class_exists(AttentionContinueService::class)) {
        return ['ok' => 'class HostAgent\\Attention\\AttentionContinueService is missing'];
    }

    return AttentionContinueService::continue(['plan_id' => $planId], $deps);
}

function assert_refusal(array $reply, string $message, string $label): void
{
    assert_equal(['message', 'ok'], (function () use ($reply) { $k = array_keys($reply); sort($k); return $k; })(), "{$label}: exactly ok and message");
    assert_equal([false, $message], [$reply['ok'] ?? null, $reply['message'] ?? null], "{$label}: the message");
}

function nothing_started(string $label): void
{
    assert_equal([[], 0], [$GLOBALS['log']['launch'], $GLOBALS['log']['forget']], "{$label}: nothing launched, nothing forgotten");
}

function lock_path(int|string $id): string
{
    return Config::cache_dir() . "/attention-continue-{$id}.lock";
}

function lock_is_free(int|string $id): bool
{
    $handle = fopen(lock_path($id), 'c');
    $free = $handle !== false && flock($handle, LOCK_EX | LOCK_NB);
    if ($handle !== false) {
        fclose($handle);
    }

    return $free;
}

group('1: the plan id', static function (): void {
    foreach (['abc', '', '0', '-5', '1.5', '12x', ' 7', "100\n", '12345678901', null, true, false, [100], ['100'], 1.5, '../x', '1; ls'] as $bad) {
        $GLOBALS['log'] = ['read' => [], 'launch' => [], 'forget' => 0, 'quota' => 0];
        $label = 'id ' . json_encode($bad);
        assert_refusal(go($bad, deps(plan_docs())), 'plan_id must be a Dibs id, digits only', $label);
        assert_equal([[], [], 0], [$GLOBALS['log']['read'], $GLOBALS['log']['launch'], $GLOBALS['log']['quota']], "{$label}: nothing read, launched or measured");
    }
    assert_equal([], glob(Config::cache_dir() . '/attention-continue-*') ?: [], 'a bad id never creates a lock file');
    foreach ([PLAN, (string)PLAN] as $good) {
        $reply = go($good, deps(plan_docs()));
        assert_equal(true, $reply['ok'] ?? null, 'id ' . json_encode($good) . ' is accepted' . (($reply['ok'] ?? false) === true ? '' : ' - got ' . json_encode($reply)));
    }
});

group('2: off without SESSIONEER_STEP_CMD', static function (): void {
    putenv('SESSIONEER_STEP_CMD');
    assert_refusal(go(PLAN, deps(plan_docs(), ['read' => false])), 'Continue is off: SESSIONEER_STEP_CMD is not set', 'no read dep, no command');
    nothing_started('off');
    assert_equal(0, $GLOBALS['log']['quota'], 'off: the quota was not read');
    putenv('SESSIONEER_STEP_CMD=   ');
    assert_refusal(go(PLAN, deps(plan_docs(), ['read' => false])), 'Continue is off: SESSIONEER_STEP_CMD is not set', 'a blank command');
    putenv('SESSIONEER_STEP_CMD');
});

group('3: the per-plan lock', static function (): void {
    $held = fopen(lock_path(PLAN), 'c');
    assert_true($held !== false && flock($held, LOCK_EX | LOCK_NB), 'precondition: another caller holds the lock of plan 100 (CACHE_DIR/attention-continue-100.lock)');
    assert_refusal(go(PLAN, deps(plan_docs())), 'Plan 100 is already being continued', 'a tap while the lock is held');
    assert_equal([[], [], 0], [$GLOBALS['log']['read'], $GLOBALS['log']['launch'], $GLOBALS['log']['quota']], 'nothing was read, launched or measured');
    $other = go(300, deps([300 => doc(300, ['children' => kids(301)] ), 301 => doc(301, ['comments' => ['items' => [note("State:\nworkdir: " . work('a'), '2026-12-11T10:00:00+00:00', 3)]]])]));
    assert_equal(true, $other['ok'] ?? null, 'another plan is not blocked by that lock' . (($other['ok'] ?? false) === true ? '' : ' - got ' . json_encode($other)));
    assert_true(lock_is_free(300), 'and its own lock is free afterwards');
    flock($held, LOCK_UN);
    fclose($held);
    $again = go(PLAN, deps(plan_docs()));
    assert_equal(true, $again['ok'] ?? null, 'once the other caller lets go, the call works');
    assert_true(lock_is_free(PLAN), 'the lock is released when a call returns (success)');

    foreach (['unreadable plan' => [deps([])], 'closed plan' => [deps([PLAN => doc(PLAN, ['state' => 'CLOSED'])])], 'live session' => [deps(plan_docs(), ['live_tasks' => static fn (): array => ['s' => 100]])],
        'no ready step' => [deps([PLAN => doc(PLAN, ['children' => kids(201)]), 201 => doc(201, ['step' => ['blockedBy' => [['id' => 9, 'state' => 'OPEN']]]])])],
        'quota' => [deps(plan_docs(), ['quota' => static fn (string $k): array => ['session_pct' => 99, 'week_pct' => 1]])],
        'no workdir' => [deps([PLAN => doc(PLAN, ['children' => kids(201)]), 201 => doc(201)])],
        'launch failure' => [deps(plan_docs(), ['launch' => static fn (array $r): array => ['ok' => false, 'message' => 'boom']])]] as $label => [$deps]) {
        $reply = go(PLAN, $deps);
        assert_equal(false, $reply['ok'] ?? null, "{$label}: refused");
        assert_true(lock_is_free(PLAN), "{$label}: the lock is released after the refusal");
    }
});

group('4 and 5: the plan is read and open', static function (): void {
    assert_refusal(go(PLAN, deps([])), 'Plan 100 could not be read from Dibs', 'read returns null');
    assert_equal([PLAN], $GLOBALS['log']['read'], 'the plan is read first, once');
    nothing_started('unreadable');
    assert_refusal(go(PLAN, deps(plan_docs([], ['state' => 'CLOSED']))), 'Plan 100 is not open', 'a closed plan');
    assert_equal([PLAN, PLAN], $GLOBALS['log']['read'], 'no step is read for a closed plan');
    nothing_started('closed');
    assert_equal(0, $GLOBALS['log']['quota'], 'and no quota is read');
});

group('6: a live session on the plan or one of its steps', static function (): void {
    foreach (['the plan id' => 100, 'an open step' => 202, 'the ready step' => 201] as $label => $task) {
        $GLOBALS['log'] = ['read' => [], 'launch' => [], 'forget' => 0, 'quota' => 0];
        assert_refusal(go(PLAN, deps(plan_docs(), ['live_tasks' => static fn (): array => ['claude-headless-7' => $task, 'idle-one' => null, 'unrelated' => 555]])), 'Plan 100 already has a live session: claude-headless-7', $label);
        assert_equal([PLAN], $GLOBALS['log']['read'], "{$label}: only the plan was read");
        nothing_started($label);
    }
    $closedChild = plan_docs([], ['children' => [['id' => 150, 'state' => 'CLOSED', 'title' => 'Done'], ...kids(201, 202)]]);
    assert_refusal(go(PLAN, deps($closedChild, ['live_tasks' => static fn (): array => ['s-closed' => 150]])), 'Plan 100 already has a live session: s-closed', 'a closed child still counts');
    $free = go(PLAN, deps(plan_docs(), ['live_tasks' => static fn (): array => ['elsewhere' => 555, 'nothing' => null]]));
    assert_equal(true, $free['ok'] ?? null, 'sessions on other tasks do not block');
});

group('7: the ready step', static function (): void {
    $docs = [
        PLAN => doc(PLAN, ['children' => [['id' => 200, 'state' => 'CLOSED', 'title' => 'Done'], ...kids(201, 202, 203, 204, 205)], 'comments' => ['items' => [note('Handoff: x', '2026-12-10T10:00:00+00:00', 1)]]]),
        201 => doc(201, ['step' => ['blockedBy' => [['id' => 900, 'state' => 'OPEN']]]]),
        202 => doc(202, ['state' => 'CLOSED']),
        // 203 is not in $docs: its read returns null
        204 => doc(204, ['step' => ['blockedBy' => [['id' => 901, 'state' => 'CLOSED']], 'model' => 'sonnet', 'effort' => 'low'], 'comments' => ['items' => [note("State:\nworkdir: " . work('c'), '2026-12-11T10:00:00+00:00', 4)]]]),
        205 => doc(205),
    ];
    $reply = go(PLAN, deps($docs));
    assert_equal(true, $reply['ok'] ?? null, 'a ready step is found' . (($reply['ok'] ?? false) === true ? '' : ' - got ' . json_encode($reply)));
    assert_equal('204', $GLOBALS['log']['launch'][0]['step_id'] ?? null, 'the first open step, in plan order, that is open and has no open blocker: a blocked, a closed and an unreadable one before it are skipped, a closed blocker does not block');
    assert_equal(204, $reply['step_id'] ?? null, 'and the reply names it as an int');
    assert_true(!in_array(200, $GLOBALS['log']['read'], true), 'a step the plan lists as closed is not read');
    assert_true(!in_array(205, $GLOBALS['log']['read'], true), 'the search stops at the first ready step');
    assert_true(in_array(201, $GLOBALS['log']['read'], true) && in_array(202, $GLOBALS['log']['read'], true) && in_array(203, $GLOBALS['log']['read'], true), 'the steps before it were each read');
    assert_equal(['sonnet', 'low'], [$GLOBALS['log']['launch'][0]['model'] ?? null, $GLOBALS['log']['launch'][0]['effort'] ?? null], 'model and effort come from the chosen step');

    $GLOBALS['log'] = ['read' => [], 'launch' => [], 'forget' => 0, 'quota' => 0];
    $ids = range(301, 312);
    $blocked = [PLAN => doc(PLAN, ['children' => kids(...$ids)])];
    foreach ($ids as $id) {
        $blocked[$id] = doc($id, ['step' => ['blockedBy' => [['id' => 900, 'state' => 'OPEN']]]]);
    }
    assert_refusal(go(PLAN, deps($blocked)), 'Plan 100 has no open step that is ready to start', 'twelve blocked steps');
    $stepReads = count(array_filter($GLOBALS['log']['read'], static fn ($id) => $id !== PLAN));
    assert_true($stepReads >= 9 && $stepReads <= 10, "at most 10 step documents are read (read {$stepReads})");
    nothing_started('no ready step');
    assert_equal(0, $GLOBALS['log']['quota'], 'and the quota is not read before a step is chosen');

    $GLOBALS['log'] = ['read' => [], 'launch' => [], 'forget' => 0, 'quota' => 0];
    $ninth = $blocked;
    $ninth[309] = doc(309, ['comments' => ['items' => [note("State:\nworkdir: " . work('a'), '2026-12-11T10:00:00+00:00', 5)]]]);
    $reply = go(PLAN, deps($ninth));
    assert_equal('309', $GLOBALS['log']['launch'][0]['step_id'] ?? null, 'a ready step at position 9 is still found');

    assert_refusal(go(PLAN, deps([PLAN => doc(PLAN, ['children' => [['id' => 201, 'state' => 'CLOSED', 'title' => 'x']]])])), 'Plan 100 has no open step that is ready to start', 'every step closed');
    assert_refusal(go(PLAN, deps([PLAN => doc(PLAN)])), 'Plan 100 has no open step that is ready to start', 'no steps at all');
});

group('8: quota', static function (): void {
    $reading = static fn (?int $session, ?int $week): callable => static function (string $key) use ($session, $week): array {
        $GLOBALS['log']['quota']++;

        return ['session_pct' => $session, 'week_pct' => $week];
    };
    assert_refusal(go(PLAN, deps(plan_docs(), ['quota' => $reading(95, 20)])), 'The Claude quota is at 95% (park line 90%), so nothing was started', 'session over the line');
    nothing_started('quota');
    assert_refusal(go(PLAN, deps(plan_docs(), ['quota' => $reading(90, 20)])), 'The Claude quota is at 90% (park line 90%), so nothing was started', 'exactly at the line');
    assert_refusal(go(PLAN, deps(plan_docs(), ['quota' => $reading(10, 93)])), 'The Claude quota is at 93% (park line 90%), so nothing was started', 'the week is over: the larger of the two is reported');
    assert_refusal(go(PLAN, deps(plan_docs(), ['quota' => $reading(60, 70), 'park' => 65])), 'The Claude quota is at 70% (park line 65%), so nothing was started', 'a different park line');
    foreach (['just under the line' => $reading(89, 89), 'one reading missing' => $reading(null, 10), 'both missing' => $reading(null, null),
        'no reading at all' => static fn (string $k): ?array => null,
        'a reader that throws' => static function (string $k): array { throw new RuntimeException('quota file is gone'); }] as $label => $quota) {
        $GLOBALS['log'] = ['read' => [], 'launch' => [], 'forget' => 0, 'quota' => 0];
        $reply = go(PLAN, deps(plan_docs(), ['quota' => $quota]));
        assert_equal(true, $reply['ok'] ?? null, "{$label}: does not block" . (($reply['ok'] ?? false) === true ? '' : ' - got ' . json_encode($reply)));
    }
    $GLOBALS['log'] = ['read' => [], 'launch' => [], 'forget' => 0, 'quota' => 0];
    $noStep = deps([PLAN => doc(PLAN, ['children' => kids(201)]), 201 => doc(201, ['step' => ['blockedBy' => [['id' => 9, 'state' => 'OPEN']]]])], ['quota' => $reading(99, 99)]);
    assert_refusal(go(PLAN, $noStep), 'Plan 100 has no open step that is ready to start', 'the step refusal comes before the quota one');
    $noWork = deps([PLAN => doc(PLAN, ['children' => kids(201)]), 201 => doc(201)], ['quota' => $reading(99, 99)]);
    assert_refusal(go(PLAN, $noWork), 'The Claude quota is at 99% (park line 90%), so nothing was started', 'the quota refusal comes before the workdir one');
});

group('9: workdir', static function (): void {
    $plan = static fn (array $planComments, array $stepComments): array => [
        PLAN => doc(PLAN, ['children' => kids(201), 'comments' => ['items' => $planComments]]),
        201 => doc(201, ['comments' => ['items' => $stepComments]]),
    ];
    $missing = 'No workdir is known for plan 100: add a workdir: line to its handoff or the step\'s checkpoint';
    $launched = static fn (): ?string => $GLOBALS['log']['launch'][0]['workdir'] ?? null;
    $run = static function (array $docs) {
        $GLOBALS['log'] = ['read' => [], 'launch' => [], 'forget' => 0, 'quota' => 0];

        return go(PLAN, deps($docs));
    };

    $run($plan([note("Handoff: go\nworkdir: " . work('b'), '2026-12-10T10:00:00+00:00', 1)], [note("Checkpoint\nState:\nworkdir: " . work('a'), '2026-12-09T10:00:00+00:00', 2)]));
    assert_equal(work('a'), $launched(), 'the step\'s State: checkpoint workdir beats the plan handoff workdir, even when the handoff is newer');

    $run($plan([note("Handoff: go\nworkdir: " . work('b'), '2026-12-10T10:00:00+00:00', 1)], []));
    assert_equal(work('b'), $launched(), 'with no checkpoint the plan comment\'s workdir is used');

    $run($plan([note("Handoff: go\nworkdir: " . work('b'), '2026-12-10T10:00:00+00:00', 1)], [note("A plain comment\nworkdir: " . work('a'), '2026-12-11T10:00:00+00:00', 2)]));
    assert_equal(work('b'), $launched(), 'a step comment with no State: line is not a checkpoint');

    $run($plan([note("Handoff: old\nworkdir: " . work('b'), '2026-12-10T10:00:00+00:00', 1), note("Handoff: new\nworkdir: " . work('c') . '  ', '2026-12-12T10:00:00+00:00', 2), note('No workdir in this newest one', '2026-12-13T10:00:00+00:00', 3)], []));
    assert_equal(work('c'), $launched(), 'the newest plan comment that has a workdir: line wins, trimmed');

    $run($plan([note("Checkpoint\nState:\nworkdir: " . work('b'), '2026-12-10T10:00:00+00:00', 1)], [note("State:\nworkdir: " . work('a'), '2026-12-09T10:00:00+00:00', 2), note("State:\nworkdir: " . work('c'), '2026-12-11T10:00:00+00:00', 3)]));
    assert_equal(work('c'), $launched(), 'the newest of several checkpoints');

    foreach (['no workdir anywhere' => $plan([note('Handoff: go', '2026-12-10T10:00:00+00:00', 1)], []),
        'a directory that does not exist' => $plan([note("Handoff: go\nworkdir: " . $GLOBALS['root'] . '/gone', '2026-12-10T10:00:00+00:00', 1)], []),
        'a relative directory' => $plan([note("Handoff: go\nworkdir: relative/dir", '2026-12-10T10:00:00+00:00', 1)], []),
        'a file, not a directory' => $plan([note("Handoff: go\nworkdir: " . $GLOBALS['root'] . '/projects.txt', '2026-12-10T10:00:00+00:00', 1)], []),
        'an empty value' => $plan([note("Handoff: go\nworkdir:", '2026-12-10T10:00:00+00:00', 1)], [])] as $label => $docs) {
        file_put_contents($GLOBALS['root'] . '/projects.txt', 'x');
        assert_refusal($run($docs), $missing, $label);
        nothing_started($label);
    }
});

group('10: the launch request and a successful reply', static function (): void {
    $reply = go(PLAN, deps(plan_docs()));
    assert_equal(1, count($GLOBALS['log']['launch']), 'one launch');
    $request = $GLOBALS['log']['launch'][0] ?? [];
    ksort($request);
    assert_equal(['effort' => 'high', 'launch' => true, 'model' => 'opus', 'step_id' => '201', 'workdir' => work('a')], $request, 'exactly step_id (string), launch true, workdir, model and effort');
    assert_equal(true, $reply['ok'] ?? null, 'ok');
    assert_equal(['claude-headless-9001', 'Continue.', 201], [$reply['name'] ?? null, $reply['packet'] ?? null, $reply['step_id'] ?? null], 'the launch reply comes back with step_id as an int');
    assert_equal(1, $GLOBALS['log']['forget'], 'forget() is called once after the launch');

    foreach (['a model with a space' => ['bad model', 'high'], 'a model with a semicolon' => ['a;b', 'high'], 'an empty model' => ['', 'high'], 'a 65 character model' => [str_repeat('m', 65), 'high'],
        'an integer model' => [5, 'high'], 'a null model' => [null, 'high'], 'an effort with a slash' => ['opus', 'a/b'], 'an effort with a newline' => ['opus', "hi\ngh"],
        'both bad' => ['x y', 'z w']] as $label => [$model, $effort]) {
        $GLOBALS['log'] = ['read' => [], 'launch' => [], 'forget' => 0, 'quota' => 0];
        go(PLAN, deps(plan_docs(['step' => ['blockedBy' => [], 'model' => $model, 'effort' => $effort]])));
        $sent = $GLOBALS['log']['launch'][0] ?? [];
        $valid = static fn (mixed $v): bool => is_string($v) && preg_match('/\A[A-Za-z0-9._\[\]-]{1,64}\z/', $v) === 1;
        assert_equal($valid($model), array_key_exists('model', $sent), "{$label}: model passed only when valid");
        assert_equal($valid($effort), array_key_exists('effort', $sent), "{$label}: effort passed only when valid");
        $rest = array_values(array_diff(array_keys($sent), ['model', 'effort']));
        sort($rest);
        assert_equal(['launch', 'step_id', 'workdir'], $rest, "{$label}: the other keys are unchanged");
    }

    foreach (['claude-opus-4-8[1m]', 'opus', 'claude-sonnet-4.5', str_repeat('m', 64)] as $model) {
        $GLOBALS['log'] = ['read' => [], 'launch' => [], 'forget' => 0, 'quota' => 0];
        go(PLAN, deps(plan_docs(['step' => ['blockedBy' => [], 'model' => $model]])));
        assert_equal([$model, false], [$GLOBALS['log']['launch'][0]['model'] ?? null, array_key_exists('effort', $GLOBALS['log']['launch'][0] ?? [])], "model {$model} is passed; a step with no effort sends none");
    }
    $GLOBALS['log'] = ['read' => [], 'launch' => [], 'forget' => 0, 'quota' => 0];
    go(PLAN, deps(plan_docs(['step' => ['blockedBy' => []]])));
    assert_equal(false, array_key_exists('model', $GLOBALS['log']['launch'][0] ?? []) || array_key_exists('effort', $GLOBALS['log']['launch'][0] ?? []), 'a step with neither sends neither');
});

group('10: a failed launch', static function (): void {
    $reply = go(PLAN, deps(plan_docs(), ['launch' => static function (array $r): array {
        $GLOBALS['log']['launch'][] = $r;

        return ['ok' => false, 'message' => 'The launcher said no'];
    }]));
    assert_equal([false, 'The launcher said no'], [$reply['ok'] ?? null, $reply['message'] ?? null], 'a launch failure is returned with its message');
    assert_equal(0, $GLOBALS['log']['forget'], 'and forget() is not called');
    assert_true(lock_is_free(PLAN), 'the lock is free, so the tap can be retried');
    $retry = go(PLAN, deps(plan_docs()));
    assert_equal(true, $retry['ok'] ?? null, 'a retry after the failure succeeds');
});

group('repeats: sequential taps each start from a fresh read', static function (): void {
    $first = go(PLAN, deps(plan_docs()));
    $second = go(PLAN, deps(plan_docs(), ['live_tasks' => static fn (): array => ['claude-headless-9001' => 201]]));
    assert_equal(true, $first['ok'] ?? null, 'the first tap starts the step');
    assert_refusal($second, 'Plan 100 already has a live session: claude-headless-9001', 'the second tap sees the session the first one started');
    assert_equal(1, count($GLOBALS['log']['launch']), 'one launch in total');
});

group('bounded Dibs reads return no document and never launch', static function (): void {
    $root = $GLOBALS['root'];
    $keys = ['SESSIONEER_STEP_CMD', 'SESSIONEER_STEP_CMD_TIMEOUT_SECONDS', 'STEP_STUB_STDOUT', 'STEP_STUB_LOG', 'STEP_STUB_EXIT', 'STEP_STUB_SLEEP'];
    $saved = [];
    foreach ($keys as $key) {
        $saved[$key] = getenv($key);
    }
    file_put_contents($root . '/slow-step.json', json_encode(doc(PLAN, ['children' => kids(201)])));
    putenv('SESSIONEER_STEP_CMD=' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/fixtures/step_cmd.php'));
    putenv('SESSIONEER_STEP_CMD_TIMEOUT_SECONDS=30');
    putenv('STEP_STUB_STDOUT=' . $root . '/slow-step.json');
    putenv('STEP_STUB_LOG=' . $root . '/slow-step.log');
    putenv('STEP_STUB_EXIT');
    putenv('STEP_STUB_SLEEP=6');
    $knownTasks = HostAgent\Stores\SidecarStore::tasks_by_session();
    try {
        $started = microtime(true);
        $document = HostAgent\Launch\ResumePacketService::read_document(PLAN, 1);
        $elapsed = microtime(true) - $started;
        assert_equal(null, $document, 'a slow STEP_CMD returns no document at the per-call cap');
        assert_true($elapsed >= 0.8 && $elapsed < 5.0, "a 1-second cap bounds a 6-second fixture despite the configured 30 seconds (took {$elapsed})");
        assert_equal('30', getenv('SESSIONEER_STEP_CMD_TIMEOUT_SECONDS'), 'the per-call cap leaves the configured timeout unchanged');

        $started = microtime(true);
        $reply = go(PLAN, deps([], ['read' => false]));
        $elapsed = microtime(true) - $started;
        assert_refusal($reply, 'Plan 100 could not be read from Dibs', 'Continue refuses the timed-out plan read');
        assert_true($elapsed >= 2.5 && $elapsed < 5.5, "Continue caps its default read at 3 seconds (took {$elapsed})");
        nothing_started('a timed-out plan read');
        assert_true(lock_is_free(PLAN), 'a timed-out read releases the plan lock');
        assert_equal($knownTasks, HostAgent\Stores\SidecarStore::tasks_by_session(), 'neither bounded read created a session');

        putenv('STEP_STUB_SLEEP');
        $document = HostAgent\Launch\ResumePacketService::read_document(PLAN);
        assert_equal(PLAN, $document['id'] ?? null, 'the uncapped default API still reads a good document');
    } finally {
        foreach ($saved as $key => $value) {
            putenv($value === false ? $key : $key . '=' . $value);
        }
    }
});

test_exit();
