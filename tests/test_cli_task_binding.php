<?php
declare(strict_types=1);

/**
 * `bin/sessioneer --task ID` (bind a launched or resumed Claude session to a Dibs step), against a fake host agent
 * that records requests. Written from the Contract only. Intent notes:
 *  - id format: a Dibs local id is `^[1-9][0-9]{0,9}$`; anything else (empty, 0, leading zero, signs, letters,
 *    decimals, whitespace or a trailing newline, 11+ digits) exits 1 with `--task must be a Dibs id, digits only` on
 *    stderr, nothing on stdout and no request sent; the 1 and 10 digit boundaries are accepted;
 *  - request: a launch or resume carries `task_id` as a STRING of digits only when the flag is given (also as
 *    `--task=ID`, and with an explicit `--agent claude`); without the flag the key is absent;
 *  - misplaced flag: with a non-launch action it is refused with `--task only applies to launching or resuming a
 *    session`; with the flow/rotation/schedule options with `--task does not apply to --<flag>`; with a non-Claude
 *    agent with `--task has no meaning for --agent <agent>: only Claude sessions can be bound to a Dibs step`; every
 *    refusal exits 1 with nothing on stdout and sends nothing to the host agent;
 *  - display: `--show` prints `task: <id>` after the tags line when the reply has a task_id and no `task:` line
 *    otherwise (the self-reported `Task:` record line is a different thing); `--list` rows gain one trailing
 *    tab-separated column (the id or `-`), earlier columns unchanged; `--json` prints the reply, task_id included.
 */

// Nothing here may reach the real host agent: a mistaken parse could turn a flag into a launch.
putenv('SESSIONEER_AGENT_SOCKET=' . sys_get_temp_dir() . '/sessioneer-test-cli-task-binding-never.sock');

require __DIR__ . '/lib/cli_flow.php';

set_time_limit(180);

$rig = new CliFlowRig('cli-task-binding-' . getmypid());
$launchReply = ['ok' => true, 'name' => 'claude-headless-1', 'action' => 'created', 'prompt_sent' => true, 'message' => 'Session started'];

try {
    echo "Valid ids reach the host agent as a string of digits\n";
    foreach (['1', '2882', '1234567890', '9999999999'] as $id) {
        $rig->reset();
        $rig->reply($launchReply);
        [$code, $out, $err] = $rig->run(['--task', $id, '--workdir', '/tmp', 'do the thing']);
        $req = $rig->requests()[0] ?? [];
        assert_equal(0, $code, "--task {$id}: exit 0 (stderr: {$err})");
        assert_equal(1, count($rig->requests()), "--task {$id}: exactly one host call");
        assert_equal('launch', $req['action'] ?? null, "--task {$id}: a launch request");
        assert_equal($id, $req['task_id'] ?? null, "--task {$id}: task_id is the digits as a string");
        assert_equal('do the thing', $req['prompt'] ?? null, "--task {$id}: the prompt is untouched");
    }

    $rig->reset();
    [$code] = $rig->run(['--task=77', '--workdir', '/tmp', 'go']);
    assert_equal([0, '77'], [$code, $rig->requests()[0]['task_id'] ?? null], '--task=77: the equals form works');

    $rig->reset();
    [$code] = $rig->run(['--agent', 'claude', '--task', '5', '--workdir', '/tmp', 'go']);
    assert_equal([0, '5'], [$code, $rig->requests()[0]['task_id'] ?? null], '--agent claude --task 5: accepted');

    $rig->reset();
    [$code] = $rig->run(['--resume', 'conv-9', '--task', '31']);
    $req = $rig->requests()[0] ?? [];
    assert_equal([0, 'launch', 'conv-9', '31'], [$code, $req['action'] ?? null, $req['agent_session_id'] ?? null, $req['task_id'] ?? null], '--resume --task: a resume carries task_id');

    $rig->reset();
    [$code] = $rig->run(['--resume', 'conv-9', '--task', '31', 'next message']);
    assert_equal([0, '31', 'next message'], [$code, $rig->requests()[0]['task_id'] ?? null, $rig->requests()[0]['prompt'] ?? null], '--resume --task with a prompt: both are sent');

    foreach ([['--workdir', '/tmp', 'go'], ['--resume', 'conv-9'], ['--resume', 'conv-9', 'next message']] as $args) {
        $rig->reset();
        $rig->run($args);
        assert_true(!array_key_exists('task_id', $rig->requests()[0] ?? ['task_id' => 1]), 'without --task the request has no task_id key (' . implode(' ', $args) . ')');
    }

    echo "Invalid ids are refused before any request\n";
    foreach ([
        'empty' => '',
        'zero' => '0',
        'leading zero' => '007',
        'plus sign' => '+5',
        'minus sign' => '-5',
        'letters' => 'abc',
        'digits then letters' => '12abc',
        'decimal' => '5.0',
        'hex' => '0x1',
        'leading space' => ' 5',
        'trailing space' => '5 ',
        'trailing newline' => "5\n",
        'eleven digits' => '12345678901',
        'twelve digits' => '123456789012',
        'a list' => '1,2',
    ] as $label => $id) {
        foreach (['new session' => ['--task', $id, '--workdir', '/tmp', 'go'], 'resume' => ['--resume', 'conv-9', '--task', $id]] as $form => $args) {
            $rig->reset();
            [$code, $out, $err] = $rig->run($args);
            assert_equal(1, $code, "{$label} ({$form}): exit 1");
            assert_contains('--task must be a Dibs id, digits only', $err, "{$label} ({$form}): says why");
            assert_equal('', $out, "{$label} ({$form}): nothing on stdout");
            assert_equal([], $rig->requests(), "{$label} ({$form}): nothing was sent to the host agent");
        }
    }

    echo "A non-launch action refuses --task\n";
    foreach ([
        '--list' => ['--list'],
        '--kill' => ['--kill', 'cc-1'],
        '--send' => ['--send', 'cc-1', 'hello'],
        '--show' => ['--show', 'cc-1'],
        '--peers' => ['--peers'],
        '--wake' => ['--wake', 'cc-1', '--at', '+1 hour'],
        '--wake-list' => ['--wake-list'],
        '--wake-cancel' => ['--wake-cancel', '26'],
        '--bare' => ['--bare'],
        '--take-over' => ['--take-over', '4242'],
        '--spawned' => ['--spawned'],
        '--reap' => ['--reap'],
        '--usage' => ['--usage'],
        '--tag-add' => ['--tag-add', 'alpha'],
        '--tag-remove' => ['--tag-remove', 'alpha'],
        '--tag-set' => ['--tag-set', 'alpha'],
        '--pin' => ['--pin'],
        '--unpin' => ['--unpin'],
        '--away' => ['--away'],
        '--back' => ['--back'],
        '--digest' => ['--digest'],
    ] as $label => $args) {
        $rig->reset();
        [$code, $out, $err] = $rig->run([...$args, '--task', '2882']);
        assert_equal(1, $code, "{$label}: exit 1");
        assert_contains('--task only applies to launching or resuming a session', $err, "{$label}: says why");
        assert_equal('', $out, "{$label}: nothing on stdout");
        assert_equal([], $rig->requests(), "{$label}: nothing was sent to the host agent");
    }

    echo "A send refuses task options in every argument position\n";
    foreach (['separate' => ['--task', '2882'], 'equals' => ['--task=2882']] as $form => $taskArgs) {
        foreach ([
            'before action' => [...$taskArgs, '--send', 'cc-peer', 'hello'],
            'before target' => ['--send', ...$taskArgs, 'cc-peer', 'hello'],
            'before message' => ['--send', 'cc-peer', ...$taskArgs, 'hello'],
            'after message' => ['--send', 'cc-peer', 'hello', ...$taskArgs],
        ] as $position => $args) {
            $rig->reset();
            $rig->reply(['ok' => true, 'message' => 'Message sent']);
            [$code, $out, $err] = $rig->run($args);
            assert_equal(1, $code, "--send with {$form} --task {$position}: exit 1");
            assert_contains('--task only applies to launching or resuming a session', $err, "--send with {$form} --task {$position}: says why");
            assert_equal('', $out, "--send with {$form} --task {$position}: nothing on stdout");
            assert_equal([], $rig->requests(), "--send with {$form} --task {$position}: no message was sent");
        }
    }

    echo "The flow, rotation and schedule options refuse --task by name\n";
    foreach ([
        '--next' => ['--next'],
        '--rotate' => ['--rotate', '--prompt', 'carry on'],
        '--offer' => ['--offer', 'rotate soon'],
        '--waiting-on' => ['--waiting-on', 'none'],
        '--replaces' => ['--replaces', 'cc-old'],
        '--schedule-reset' => ['--schedule-reset', 'claude', '--approve', '--wake', 'cc-1'],
        '--resets' => ['--resets'],
        '--child-report' => ['--child-report', 'blocked'],
    ] as $flag => $args) {
        $rig->reset();
        [$code, $out, $err] = $rig->run([...$args, '--task', '2882']);
        assert_equal(1, $code, "{$flag}: exit 1");
        assert_contains("--task does not apply to {$flag}", $err, "{$flag}: names the flag");
        assert_equal('', $out, "{$flag}: nothing on stdout");
        assert_equal([], $rig->requests(), "{$flag}: nothing was sent to the host agent");
    }

    echo "Only Claude sessions can be bound\n";
    foreach (['codex', 'ollama', 'opencode'] as $agent) {
        foreach (['new session' => ['--workdir', '/tmp', 'go'], 'resume' => ['--resume', 'thread-1']] as $form => $args) {
            $rig->reset();
            [$code, $out, $err] = $rig->run(['--agent', $agent, '--task', '2882', ...$args]);
            assert_equal(1, $code, "--agent {$agent} ({$form}): exit 1");
            assert_contains("--task has no meaning for --agent {$agent}: only Claude sessions can be bound to a Dibs step", $err, "--agent {$agent} ({$form}): says why");
            assert_equal('', $out, "--agent {$agent} ({$form}): nothing on stdout");
            assert_equal([], $rig->requests(), "--agent {$agent} ({$form}): nothing was sent to the host agent");
        }
    }

    echo "--show\n";
    $session = ['ok' => true, 'name' => 'claude-headless-1', 'status' => 'idle', 'agent' => 'claude', 'runtime' => 'headless', 'agent_session_id' => 'conv-1',
        'workdir' => '/tmp/p', 'prompt_options' => [], 'prompt_questions' => null];
    $rig->reply($session + ['task_id' => 2882, 'record' => ['headline' => 'H', 'task_id' => 2882]]);
    [$code, $out] = $rig->run(['--show', 'claude-headless-1']);
    assert_equal(0, $code, '--show bound: exit 0');
    assert_true(preg_match('/^task: 2882$/m', $out) === 1, '--show bound: prints `task: <id>`');
    assert_equal(1, preg_match_all('/^task: /m', $out), '--show bound: once');

    $rig->reply($session + ['task_id' => 2882, 'tags' => ['worker', 'project x']]);
    [, $out] = $rig->run(['--show', 'claude-headless-1']);
    $tagsAt = strpos($out, "tags: worker, project x\n");
    $taskAt = strpos($out, "task: 2882\n");
    assert_true($tagsAt !== false && $taskAt !== false && $taskAt > $tagsAt, '--show bound with tags: the task line comes after the tags line');

    $rig->reply($session + ['task_id' => null, 'record' => ['headline' => 'H']]);
    [$code, $out] = $rig->run(['--show', 'claude-headless-1']);
    assert_equal(0, $code, '--show unbound: exit 0');
    assert_true(preg_match('/^task:/m', $out) === 0, '--show unbound: no `task:` line');

    $rig->reply($session);
    [, $out] = $rig->run(['--show', 'claude-headless-1']);
    assert_true(preg_match('/^task:/m', $out) === 0, '--show with no task_id key at all: no `task:` line');

    $rig->reply($session + ['task_id' => null, 'record' => ['headline' => 'H', 'task' => ['value' => 55, 'at' => 1794756600]]]);
    [, $out] = $rig->run(['--show', 'claude-headless-1']);
    assert_contains("Task: 55\n", $out, '--show: the self-reported record task still prints as before');
    assert_true(preg_match('/^task:/m', $out) === 0, '--show: and is not mistaken for a binding');

    $rig->reply($session + ['task_id' => 2882, 'record' => ['headline' => 'H', 'task_id' => 2882, 'task' => ['value' => 55, 'at' => 1794756600]]]);
    [, $out] = $rig->run(['--show', 'claude-headless-1']);
    assert_true(preg_match('/^task: 2882$/m', $out) === 1 && str_contains($out, "Task: 55\n"), '--show: the binding and the self-reported task are both shown, independently');

    [$code, $out] = $rig->run(['--show', 'claude-headless-1', '--json']);
    $json = json_decode($out, true);
    assert_equal([0, 2882, 2882], [$code, $json['task_id'] ?? null, $json['record']['task_id'] ?? null], '--show --json: task_id at the top level and in the record');

    echo "--list\n";
    $rig->reply(['ok' => true, 'sessions' => [
        ['name' => 's1', 'status' => 'idle', 'agent_session_id' => 'c1', 'workdir' => '/tmp/p', 'tags' => ['worker', 'project x'], 'task_id' => 12],
        ['name' => 's2', 'status' => 'working', 'agent_session_id' => 'c2', 'workdir' => '/tmp/q', 'tags' => [], 'task_id' => null],
        ['name' => 's3', 'status' => 'idle', 'agent_session_id' => 'c3', 'workdir' => '/tmp/r', 'tags' => ['solo'], 'task_id' => 9999999999],
    ]]);
    [$code, $out] = $rig->run(['--list']);
    assert_equal(0, $code, '--list: exit 0');
    assert_equal("s1\tidle\tc1\t/tmp/p\tworker, project x\t12\ns2\tworking\tc2\t/tmp/q\t\t-\ns3\tidle\tc3\t/tmp/r\tsolo\t9999999999\n", $out, '--list: earlier columns keep their order, one trailing column with the id or `-`');

    [$code, $out] = $rig->run(['--list', '--json']);
    $json = json_decode($out, true);
    assert_equal([0, [12, null, 9999999999]], [$code, array_column($json['sessions'] ?? [], 'task_id')], '--list --json: every row keeps its task_id');
} finally {
    $rig->stop();
}

test_exit();
