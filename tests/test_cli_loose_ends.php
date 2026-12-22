<?php
declare(strict_types=1);

/**
 * `bin/sessioneer --loose-ends [--days N] [--json]` against the canned-reply host stub of tests/lib/cli_flow.php;
 * nothing here reaches a real agent, tmux, `at`, Dibs or a database.
 *
 *  - request: one `loose_ends` action, `days` (an integer) only when --days is given, in or out of a session;
 *  - option rules: other actions and unrelated options are refused with exit 1, "sessioneer: ..." on stderr and no request;
 *  - plain output: one tab-separated line per item, in host order: case, conversation id (or `plan <id>`), agent or -,
 *    archived|live|-, task id or -, title (else session name) or -, detail;
 *  - `No loose ends.` for an empty item list; --json prints the host reply pretty, also when empty;
 *  - stderr notes (stdout and exit 0 unchanged) when dibs is off or failed and when wakes failed, none when both are ok;
 *  - a host refusal exits 1 with "sessioneer: <message>" on stderr and nothing on stdout.
 */

require __DIR__ . '/lib/cli_flow.php';

$rig = new CliFlowRig('cli-loose-ends-' . getmypid());

/** @param array<string, mixed> $request @return array<string, mixed> */
function le_normalized(array $request): array
{
    unset($request['from']);
    ksort($request);

    return $request;
}

/** @param array<string, mixed> $over @return array<string, mixed> */
function le_conv(array $over = []): array
{
    return $over + ['case' => 'continue_without_launch', 'detail' => 'No session continued it', 'agent' => 'claude', 'conversation_id' => 'conv-1', 'session_name' => 'claude-headless-1',
        'title' => 'Alpha', 'workdir' => '/w/a', 'archived' => true, 'last_seen_at' => 1766400000, 'end_state' => 'continue elsewhere', 'status_line' => 'Continue in a different session: x',
        'task_id' => 3046, 'plan_id' => null, 'comment_id' => null, 'handoff_at' => null, 'receiver' => null];
}

/** @param array<string, mixed> $over @return array<string, mixed> */
function le_plan_item(array $over = []): array
{
    return $over + ['case' => 'handoff_not_started', 'detail' => 'Handoff nobody picked up', 'agent' => null, 'conversation_id' => null, 'session_name' => null,
        'title' => 'Plan title', 'workdir' => null, 'archived' => null, 'last_seen_at' => null, 'end_state' => null, 'status_line' => null,
        'task_id' => 2997, 'plan_id' => 2996, 'comment_id' => 8000, 'handoff_at' => 1766400100, 'receiver' => 'recv-1'];
}

/** @param list<array<string, mixed>> $items @return array<string, mixed> */
function le_reply(array $items, string $dibs = 'ok', string $wakes = 'ok', int $days = 14): array
{
    return ['ok' => true, 'days' => $days, 'since' => 1765000000, 'dibs' => $dibs, 'wakes' => $wakes, 'items' => $items];
}

try {
    echo "Option rules are enforced before any request\n";
    $rig->reply(le_reply([]));
    foreach ([
        '--agent' => ['--loose-ends', '--agent', 'claude'],
        '--list' => ['--loose-ends', '--list'],
        '--kill' => ['--loose-ends', '--kill', 'x'],
        '--send' => ['--loose-ends', '--send', 'x'],
        '--ledger' => ['--loose-ends', '--ledger'],
        '--history-search' => ['--loose-ends', '--history-search', 'x'],
        '--resume' => ['--loose-ends', '--resume', 'abc'],
        '--workdir' => ['--loose-ends', '--workdir', '/w'],
        '--task' => ['--loose-ends', '--task', '5'],
        '--archived' => ['--loose-ends', '--archived'],
        '--limit' => ['--loose-ends', '--limit', '5'],
        '--days not a number' => ['--loose-ends', '--days', 'abc'],
        '--days with trailing text' => ['--loose-ends', '--days', '7x'],
    ] as $label => $args) {
        $rig->reset();
        [$code, $out, $err] = $rig->run($args);
        assert_equal(1, $code, "{$label}: exit 1");
        assert_true(str_starts_with($err, 'sessioneer: '), "{$label}: stderr says why, prefixed with sessioneer: (got " . var_export($err, true) . ')');
        assert_equal('', $out, "{$label}: nothing on stdout");
        assert_equal([], $rig->requests(), "{$label}: no request reached the host");
    }
    $rig->reset();
    [, , $err] = $rig->run(['--loose-ends', '--agent', 'claude']);
    assert_contains('--agent', $err, 'a refused option is named');

    echo "The requests\n";
    foreach (['inside a session' => ['SESSIONEER_SELF' => 'cc-self'], 'outside a session' => ['SESSIONEER_SELF' => false], 'inside a Codex session' => ['SESSIONEER_SELF' => false, 'CODEX_THREAD_ID' => 'thread-1']] as $label => $env) {
        $rig->reset();
        [$code] = $rig->run(['--loose-ends'], $env);
        assert_equal(0, $code, "--loose-ends {$label}: exit 0");
        assert_equal([['action' => 'loose_ends']], array_map('le_normalized', $rig->requests()), "--loose-ends {$label}: one loose_ends request with no days (the cwd is not a filter)");
    }
    foreach ([['--days', '7'], ['--days', '365'], ['--days', '1']] as $args) {
        $rig->reset();
        [$code] = $rig->run(['--loose-ends', ...$args]);
        $requests = $rig->requests();
        assert_equal(0, $code, implode(' ', $args) . ': exit 0');
        assert_equal(1, count($requests), implode(' ', $args) . ': one request');
        assert_equal(['action' => 'loose_ends', 'days' => (int)$args[1]], le_normalized($requests[0] ?? []), implode(' ', $args) . ': the request carries days');
        assert_true(is_int(($requests[0] ?? [])['days'] ?? null), implode(' ', $args) . ': days is sent as an integer');
    }
    $rig->reset();
    $rig->run(['--days', '30', '--loose-ends', '--json']);
    assert_equal([['action' => 'loose_ends', 'days' => 30]], array_map('le_normalized', $rig->requests()), 'option order does not matter and --json adds nothing to the request');

    echo "Plain output\n";
    $archived = le_conv();
    $live = le_conv(['case' => 'no_task', 'conversation_id' => 'conv-2', 'agent' => 'codex', 'archived' => false, 'task_id' => null, 'title' => null, 'session_name' => 'codex-sess', 'detail' => 'No task or plan recorded']);
    $unknown = le_conv(['case' => 'waiting_without_wake', 'conversation_id' => 'conv-3', 'archived' => null, 'title' => null, 'session_name' => null, 'detail' => 'Waiting on other work, no wake']);
    $plan = le_plan_item();
    $rig->reply(le_reply([$archived, $live, $unknown, $plan]));
    $rig->reset();
    [$code, $out, $err] = $rig->run(['--loose-ends']);
    assert_equal([0, ''], [$code, $err], 'items: exit 0 and nothing on stderr when dibs and wakes are ok');
    assert_equal(
        "continue_without_launch\tconv-1\tclaude\tarchived\t3046\tAlpha\tNo session continued it\n"
        . "no_task\tconv-2\tcodex\tlive\t-\tcodex-sess\tNo task or plan recorded\n"
        . "waiting_without_wake\tconv-3\tclaude\t-\t3046\t-\tWaiting on other work, no wake\n"
        . "handoff_not_started\tplan 2996\t-\t-\t2997\tPlan title\tHandoff nobody picked up\n",
        $out,
        'one tab-separated line per item in host order: case, conversation id or plan <id>, agent or -, archived|live|-, task or -, title (else session name) or -, detail'
    );
    $planNoTask = le_plan_item(['task_id' => null, 'title' => null]);
    $rig->reply(le_reply([$planNoTask]));
    [, $out] = $rig->run(['--loose-ends']);
    assert_equal("handoff_not_started\tplan 2996\t-\t-\t-\t-\tHandoff nobody picked up\n", $out, 'a plan item with no task and no title prints dashes');

    $rig->reply(le_reply([]));
    [$code, $out, $err] = $rig->run(['--loose-ends']);
    assert_equal([0, "No loose ends.\n", ''], [$code, $out, $err], 'no items: says so on stdout, exit 0, nothing on stderr');

    echo "Notes on stderr\n";
    $rig->reply(le_reply([$archived], 'off'));
    [$code, $out, $err] = $rig->run(['--loose-ends']);
    assert_equal(0, $code, 'dibs off: exit 0');
    assert_equal(1, substr_count($out, "\n"), 'dibs off: stdout is still just the item lines');
    assert_true(stripos($err, 'dibs') !== false && trim($err) !== '', 'dibs off: a note about Dibs on stderr (got ' . var_export($err, true) . ')');
    assert_true(stripos($err, 'wake') === false, 'dibs off: no wake note');
    $rig->reply(le_reply([$archived], 'failed'));
    [$code, , $err] = $rig->run(['--loose-ends']);
    assert_equal(0, $code, 'dibs failed: exit 0');
    assert_true(stripos($err, 'dibs') !== false, 'dibs failed: a note about Dibs on stderr (got ' . var_export($err, true) . ')');
    $rig->reply(le_reply([$archived], 'ok', 'failed'));
    [$code, $out, $err] = $rig->run(['--loose-ends']);
    assert_equal(0, $code, 'wakes failed: exit 0');
    assert_true(stripos($err, 'wake') !== false && stripos($err, 'dibs') === false, 'wakes failed: a note about wakes on stderr (got ' . var_export($err, true) . ')');
    $rig->reply(le_reply([], 'failed', 'failed'));
    [$code, $out, $err] = $rig->run(['--loose-ends']);
    assert_equal([0, "No loose ends.\n"], [$code, $out], 'both degraded and no items: still says there are none');
    assert_true(stripos($err, 'dibs') !== false && stripos($err, 'wake') !== false, 'both degraded: both notes appear');
    assert_equal(2, count(array_filter(explode("\n", $err))), 'one note line each');

    echo "--json\n";
    $reply = le_reply([$archived, $plan], 'off', 'failed', 30);
    $rig->reply($reply);
    [$code, $out] = $rig->run(['--loose-ends', '--json']);
    assert_equal([0, $reply], [$code, json_decode($out, true)], '--json: exit 0 and stdout is the host reply');
    assert_true(str_contains(rtrim($out), "\n") && !str_contains($out, "\tconv-1\t"), '--json: pretty-printed over several lines, none of the plain list');
    $rig->reply(le_reply([]));
    [$code, $out] = $rig->run(['--loose-ends', '--json']);
    assert_equal([0, le_reply([])], [$code, json_decode($out, true)], '--json with no items prints the reply, not the plain message');

    echo "Refused by the host\n";
    $refusal = ['ok' => false, 'message' => 'days must be an integer from 1 to 365'];
    $rig->reply($refusal);
    [$code, $out, $err] = $rig->run(['--loose-ends', '--days', '7']);
    assert_equal([1, '', "sessioneer: days must be an integer from 1 to 365\n"], [$code, $out, $err], 'plain: exit 1, the message on stderr, stdout empty');
    [$code] = $rig->run(['--loose-ends', '--json']);
    assert_equal(1, $code, '--json: exit 1 on a refusal');
    $rig->reply(['ok' => false]);
    [$code, $out, $err] = $rig->run(['--loose-ends']);
    assert_equal([1, ''], [$code, $out], 'a refusal with no message: exit 1, stdout empty');
    assert_true(str_starts_with($err, 'sessioneer: '), 'a refusal with no message: stderr still says sessioneer:');
} finally {
    $rig->stop();
}

test_exit();
