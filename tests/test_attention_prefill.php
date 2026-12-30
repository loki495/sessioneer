<?php
declare(strict_types=1);

/**
 * Attention page "Continue in form" and "New manager" (task 3169): HostAgent\Attention\AttentionPrefillService::prefill,
 * the read-only host side that builds the New Session form's prompt and Dibs task. Every dependency is injected (read,
 * packet, adopt), so no Dibs, claude or session is touched; workdirs are real temp directories.
 *
 * Groups: request checks; manager (adopt prompt, fallback with note); continue (resume packet of the ready step with its
 * workdir, plan unreadable, plan not open, no ready step, packet failure); nothing is launched.
 */

require __DIR__ . '/lib/session_state.php';

use HostAgent\Attention\AttentionPrefillService;

$root = state_env('attention-prefill');
mkdir($root . '/work', 0700, true);

const PLAN = 100;

function group(string $title, callable $body): void
{
    fwrite(STDOUT, "{$title}\n");
    $body();
}

function doc(int $id, array $over = []): array
{
    return $over + ['id' => $id, 'state' => 'OPEN', 'title' => "Item {$id}", 'children' => [], 'comments' => ['items' => []],
        'step' => ['model' => null, 'effort' => null, 'blockedBy' => []]];
}

/** @param array<int, array<string, mixed>> $docs */
function reader(array $docs): Closure
{
    return static fn (int $n): ?array => $docs[$n] ?? null;
}

function never(): Closure
{
    return static function (array $r): array {
        throw new RuntimeException('not expected: ' . json_encode($r));
    };
}

$plan = doc(PLAN, ['children' => [['id' => 101, 'state' => 'CLOSED'], ['id' => 102, 'state' => 'OPEN'], ['id' => 103, 'state' => 'OPEN']]]);

group('request checks', static function (): void {
    foreach ([null, 'x', '0', '12a', -1, '12345678901'] as $bad) {
        $r = AttentionPrefillService::prefill(['plan_id' => $bad, 'mode' => 'continue'], ['read' => never(), 'packet' => never(), 'adopt' => never()]);
        assert_equal([false, 'plan_id must be a Dibs id, digits only'], [$r['ok'] ?? null, $r['message'] ?? null], 'plan id ' . json_encode($bad) . ' is refused');
    }
    foreach ([null, '', 'launch', 'Continue'] as $bad) {
        $r = AttentionPrefillService::prefill(['plan_id' => '100', 'mode' => $bad], ['read' => never(), 'packet' => never(), 'adopt' => never()]);
        assert_equal([false, 'mode must be continue or manager'], [$r['ok'] ?? null, $r['message'] ?? null], 'mode ' . json_encode($bad) . ' is refused');
    }
});

group('manager: the adopt dry-run prompt, bound to the plan', static function (): void {
    $seen = [];
    $adopt = static function (array $r) use (&$seen): array {
        $seen[] = $r;
        return ['ok' => true, 'dry_run' => true, 'prompt' => 'MANAGER PROMPT', 'board' => []];
    };
    $r = AttentionPrefillService::prefill(['plan_id' => PLAN, 'mode' => 'manager'], ['adopt' => $adopt, 'read' => never(), 'packet' => never()]);
    assert_equal(['ok' => true, 'mode' => 'manager', 'prompt' => 'MANAGER PROMPT', 'task_id' => PLAN, 'workdir' => null, 'note' => null], $r, 'the full reply');
    assert_equal([['plan_id' => '100', 'dry_run' => true]], $seen, 'adopt is asked for a dry run only, never forced');

    $r = AttentionPrefillService::prefill(['plan_id' => '100', 'mode' => 'manager'],
        ['adopt' => static fn (array $r): array => ['ok' => false, 'message' => '--adopt is off: SESSIONEER_DROPPED_CMD is not set']]);
    assert_equal(true, $r['ok'] ?? null, 'an adopt refusal still opens the form');
    assert_true(str_contains((string)($r['prompt'] ?? ''), 'manager of plan 100'), 'with a short manager prompt naming the plan');
    assert_equal(PLAN, $r['task_id'] ?? null, 'bound to the plan');
    assert_equal('--adopt is off: SESSIONEER_DROPPED_CMD is not set', $r['note'] ?? null, 'and the refusal as the note');

    $r = AttentionPrefillService::prefill(['plan_id' => '100', 'mode' => 'manager'],
        ['adopt' => static fn (array $r): array => ['ok' => false, 'message' => 'Plan 100 already has a live claim by claude:x. Use --force to adopt it anyway']]);
    assert_equal('Plan 100 already has a live claim by claude:x', $r['note'] ?? null, 'the CLI advice to use --force is dropped from the note');

    $r = AttentionPrefillService::prefill(['plan_id' => '100', 'mode' => 'manager'], ['adopt' => static fn (array $r): array => ['ok' => true, 'prompt' => '']]);
    assert_equal('The manager board could not be built', $r['note'] ?? null, 'an empty prompt falls back with the default note');
});

group('continue: the resume packet of the ready step', static function () use ($plan, $root): void {
    $step = doc(102, ['comments' => ['items' => [['id' => 1, 'body' => "State:\nworkdir: {$root}/work\n", 'createdAt' => '2026-12-28T10:00:00Z']]]]);
    $asked = [];
    $packet = static function (array $r) use (&$asked): array {
        $asked[] = $r;
        return ['ok' => true, 'packet' => 'RESUME PACKET'];
    };
    $r = AttentionPrefillService::prefill(['plan_id' => '100', 'mode' => 'continue'],
        ['read' => reader([PLAN => $plan, 102 => $step]), 'packet' => $packet, 'adopt' => never()]);
    assert_equal(['ok' => true, 'mode' => 'continue', 'prompt' => 'RESUME PACKET', 'task_id' => 102, 'workdir' => $root . '/work', 'note' => null], $r,
        'the packet, bound to the first open step, with the checkpoint workdir');
    assert_equal([['step_id' => '102']], $asked, 'the packet is read without launch');

    $blocked = doc(102, ['step' => ['blockedBy' => [['id' => 103, 'state' => 'OPEN']]]]);
    $r = AttentionPrefillService::prefill(['plan_id' => '100', 'mode' => 'continue'],
        ['read' => reader([PLAN => $plan, 102 => $blocked, 103 => doc(103)]), 'packet' => $packet]);
    assert_equal([103, true, null], [$r['task_id'] ?? null, array_key_exists('workdir', $r), $r['workdir'] ?? null], 'a blocked step is skipped; an unknown workdir is null');

    $gone = doc(102, ['comments' => ['items' => [['id' => 1, 'body' => "workdir: {$root}/missing\n", 'createdAt' => '2026-12-28T10:00:00Z']]]]);
    $r = AttentionPrefillService::prefill(['plan_id' => '100', 'mode' => 'continue'], ['read' => reader([PLAN => $plan, 102 => $gone]), 'packet' => $packet]);
    assert_equal([true, null], [array_key_exists('workdir', $r), $r['workdir'] ?? null], 'a workdir that does not exist is dropped');
});

group('continue: fallbacks and refusals', static function () use ($plan): void {
    $r = AttentionPrefillService::prefill(['plan_id' => '100', 'mode' => 'continue'], ['read' => reader([]), 'packet' => never()]);
    assert_equal([true, PLAN, 'Plan 100 could not be read from Dibs'], [$r['ok'] ?? null, $r['task_id'] ?? null, $r['note'] ?? null],
        'an unreadable plan: a short prompt bound to the plan, with a note');
    assert_true(str_contains((string)($r['prompt'] ?? ''), 'Continue plan 100'), 'the short prompt names the plan');

    $r = AttentionPrefillService::prefill(['plan_id' => '100', 'mode' => 'continue'], ['read' => reader([PLAN => doc(PLAN, ['state' => 'CLOSED'])]), 'packet' => never()]);
    assert_equal([false, 'Plan 100 is not open'], [$r['ok'] ?? null, $r['message'] ?? null], 'a closed plan is refused');

    $r = AttentionPrefillService::prefill(['plan_id' => '100', 'mode' => 'continue'], ['read' => reader([PLAN => doc(PLAN)]), 'packet' => never()]);
    assert_equal([true, PLAN, 'Plan 100 has no open step that is ready to start'], [$r['ok'] ?? null, $r['task_id'] ?? null, $r['note'] ?? null],
        'no ready step: the short prompt, bound to the plan');

    $r = AttentionPrefillService::prefill(['plan_id' => '100', 'mode' => 'continue'],
        ['read' => reader([PLAN => $plan, 102 => doc(102)]), 'packet' => static fn (array $r): array => ['ok' => false, 'message' => 'The step command failed']]);
    assert_equal([true, 102, 'The step command failed'], [$r['ok'] ?? null, $r['task_id'] ?? null, $r['note'] ?? null], 'a packet failure: bound to the step, with its message');
    assert_true(str_contains((string)($r['prompt'] ?? ''), 'plan 100 at step 102'), 'and a short prompt naming plan and step');
});

test_exit();
