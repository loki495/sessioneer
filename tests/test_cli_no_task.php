<?php
declare(strict_types=1);

/**
 * `bin/sessioneer --no-task REASON` (step 17: a launch with no task or plan warns), against a fake host agent that
 * records requests. Written from the Contract only. Intent notes:
 *  - request: a launch or resume carries `no_task_reason` as the given string (also as `--no-task=REASON`, and for every
 *    agent: --no-task is accepted for codex, ollama and opencode); without the flag the key is absent and task_id is
 *    never invented;
 *  - misplaced flag: with --task it is refused with "--task and --no-task cannot be combined" (either order); with a
 *    non-launch command (--list, --send, --kill ...) with "--no-task only applies to launching or resuming a session";
 *    every refusal exits 1 with nothing on stdout and no request;
 *  - warning: a launch reply carrying a string `warning` prints `sessioneer: warning: <text>` on stderr in plain mode,
 *    keeps the warning in the JSON (and prints no stderr warning line) with --json; a reply without it prints none;
 *  - --ledger TARGET prints `No task: <reason>` when the row has a no_task_reason, no such line otherwise; --help
 *    lists --no-task.
 * The `--wait` stderr line and its unchanged envelope are in test_cli_wait.php.
 */

putenv('SESSIONEER_AGENT_SOCKET=' . sys_get_temp_dir() . '/sessioneer-test-cli-no-task-never.sock');

require __DIR__ . '/lib/cli_flow.php';

set_time_limit(120);

const NO_TASK_WARNING_TEXT = 'No Dibs task or plan is bound to this session: give a task id (--task) or a reason for having none (--no-task).';

$rig = new CliFlowRig('cli-no-task-' . getmypid());
$launchReply = ['ok' => true, 'name' => 'claude-headless-1', 'action' => 'created', 'prompt_sent' => true, 'message' => 'Session started'];

try {
    echo "A reason reaches the host agent verbatim\n";
    foreach (['quick experiment', 'a reason, with punctuation: ok!', 'é ✓ unicode'] as $reason) {
        $rig->reset();
        $rig->reply($launchReply);
        [$code, , $err] = $rig->run(['--no-task', $reason, '--workdir', '/tmp', 'do the thing']);
        $req = $rig->requests()[0] ?? [];
        assert_equal(0, $code, "--no-task '{$reason}': exit 0 (stderr: {$err})");
        assert_equal(1, count($rig->requests()), "--no-task '{$reason}': one host call");
        assert_equal('launch', $req['action'] ?? null, "--no-task '{$reason}': a launch request");
        assert_equal($reason, $req['no_task_reason'] ?? null, "--no-task '{$reason}': no_task_reason is the string given");
        assert_equal('do the thing', $req['prompt'] ?? null, "--no-task '{$reason}': the prompt is untouched");
        assert_true(!array_key_exists('task_id', $req), "--no-task '{$reason}': no task_id key");
    }

    $rig->reset();
    [$code] = $rig->run(['--no-task=scratch work', '--workdir', '/tmp', 'go']);
    assert_equal([0, 'scratch work'], [$code, $rig->requests()[0]['no_task_reason'] ?? null], '--no-task=REASON: the equals form works');

    $rig->reset();
    [$code] = $rig->run(['--agent', 'claude', '--no-task', 'r', '--workdir', '/tmp', 'go']);
    assert_equal([0, 'r'], [$code, $rig->requests()[0]['no_task_reason'] ?? null], '--agent claude --no-task: accepted');

    $rig->reset();
    [$code] = $rig->run(['--resume', 'conv-9', '--no-task', 'old thread']);
    $req = $rig->requests()[0] ?? [];
    assert_equal([0, 'launch', 'conv-9', 'old thread'], [$code, $req['action'] ?? null, $req['agent_session_id'] ?? null, $req['no_task_reason'] ?? null], '--resume --no-task: a resume carries the reason');

    $rig->reset();
    [$code] = $rig->run(['--resume', 'conv-9', '--no-task', 'old thread', 'next message']);
    assert_equal([0, 'old thread', 'next message'], [$code, $rig->requests()[0]['no_task_reason'] ?? null, $rig->requests()[0]['prompt'] ?? null], '--resume --no-task with a prompt: both are sent');

    foreach ([['--workdir', '/tmp', 'go'], ['--resume', 'conv-9'], ['--resume', 'conv-9', 'next message']] as $args) {
        $rig->reset();
        $rig->run($args);
        assert_true(!array_key_exists('no_task_reason', $rig->requests()[0] ?? ['no_task_reason' => 1]), 'without --no-task the request has no no_task_reason key (' . implode(' ', $args) . ')');
    }

    echo "Every agent accepts --no-task\n";
    foreach (['codex', 'ollama', 'opencode'] as $agent) {
        foreach (['new session' => ['--workdir', '/tmp', 'go'], 'resume' => ['--resume', 'thread-1']] as $form => $args) {
            $rig->reset();
            [$code, , $err] = $rig->run(['--agent', $agent, '--no-task', 'because', ...$args]);
            $req = $rig->requests()[0] ?? [];
            assert_equal(0, $code, "--agent {$agent} ({$form}): exit 0 (stderr: {$err})");
            assert_equal([$agent, 'because'], [$req['agent'] ?? null, $req['no_task_reason'] ?? null], "--agent {$agent} ({$form}): the reason is sent with the agent");
        }
    }

    echo "--task and --no-task cannot be combined\n";
    foreach ([
        'task first' => ['--task', '12', '--no-task', 'r', '--workdir', '/tmp', 'go'],
        'no-task first' => ['--no-task', 'r', '--task', '12', '--workdir', '/tmp', 'go'],
        'equals forms' => ['--task=12', '--no-task=r', '--workdir', '/tmp', 'go'],
        'resume' => ['--resume', 'conv-9', '--task', '12', '--no-task', 'r'],
    ] as $label => $args) {
        $rig->reset();
        [$code, $out, $err] = $rig->run($args);
        assert_equal(1, $code, "{$label}: exit 1");
        assert_contains('--task and --no-task cannot be combined', $err, "{$label}: says why");
        assert_equal('', $out, "{$label}: nothing on stdout");
        assert_equal([], $rig->requests(), "{$label}: nothing was sent to the host agent");
    }

    echo "A non-launch command refuses --no-task\n";
    foreach ([
        '--list' => ['--list'],
        '--kill' => ['--kill', 'cc-1'],
        '--send' => ['--send', 'cc-1', 'hello'],
        '--show' => ['--show', 'cc-1'],
        '--peers' => ['--peers'],
        '--wake-list' => ['--wake-list'],
        '--bare' => ['--bare'],
        '--spawned' => ['--spawned'],
        '--usage' => ['--usage'],
        '--tag-add' => ['--tag-add', 'alpha'],
    ] as $label => $args) {
        $rig->reset();
        [$code, $out, $err] = $rig->run([...$args, '--no-task', 'r']);
        assert_equal(1, $code, "{$label}: exit 1");
        assert_contains('--no-task only applies to launching or resuming a session', $err, "{$label}: says why");
        assert_equal('', $out, "{$label}: nothing on stdout");
        assert_equal([], $rig->requests(), "{$label}: nothing was sent to the host agent");
    }
    foreach (['before target' => ['--send', '--no-task', 'r', 'cc-peer', 'hello'], 'after message' => ['--send', 'cc-peer', 'hello', '--no-task', 'r']] as $position => $args) {
        $rig->reset();
        [$code, $out, $err] = $rig->run($args);
        assert_equal(1, $code, "--send with --no-task {$position}: exit 1");
        assert_contains('--no-task only applies to launching or resuming a session', $err, "--send with --no-task {$position}: says why");
        assert_equal([], $rig->requests(), "--send with --no-task {$position}: no message was sent");
    }

    echo "A launch warning is printed to stderr, kept in --json\n";
    $rig->reply($launchReply + ['warning' => NO_TASK_WARNING_TEXT]);
    $rig->reset();
    [$code, $out, $err] = $rig->run(['--workdir', '/tmp', 'go']);
    assert_equal(0, $code, 'plain: exit 0');
    assert_contains('sessioneer: warning: ' . NO_TASK_WARNING_TEXT . "\n", $err, 'plain: stderr carries `sessioneer: warning: <text>`');
    assert_true(!str_contains($out, 'warning'), 'plain: the warning is not on stdout');
    assert_contains('claude-headless-1', $out . $err, 'plain: the normal launch output is still printed');

    [$code, $out, $err] = $rig->run(['--json', '--workdir', '/tmp', 'go']);
    $json = json_decode($out, true);
    assert_equal(0, $code, '--json: exit 0');
    assert_equal(NO_TASK_WARNING_TEXT, is_array($json) ? ($json['warning'] ?? null) : null, '--json: the JSON carries the warning');
    assert_true(!str_contains($err, 'warning:'), '--json: no stderr warning line (got ' . var_export($err, true) . ')');

    $rig->reply($launchReply);
    [$code, $out, $err] = $rig->run(['--workdir', '/tmp', 'go']);
    assert_equal(0, $code, 'no warning in the reply: exit 0');
    assert_true(!str_contains($err, 'warning'), 'no warning in the reply: nothing about a warning on stderr');
    [, $out] = $rig->run(['--json', '--workdir', '/tmp', 'go']);
    assert_true(!array_key_exists('warning', json_decode($out, true) ?? []), 'no warning in the reply: --json has no warning key');

    $rig->reply($launchReply + ['warning' => null]);
    [, , $err] = $rig->run(['--workdir', '/tmp', 'go']);
    assert_true(!str_contains($err, 'warning'), 'a null warning prints nothing');

    $rig->reply($launchReply + ['warning' => "bad\x1b[31m text"]);
    [, , $err] = $rig->run(['--workdir', '/tmp', 'go']);
    assert_true(preg_match('/[\x00-\x08\x0b-\x1f\x7f]/', $err) === 0, 'a warning with control characters never reaches the terminal raw');

    echo "--ledger TARGET prints the reason\n";
    $row = ['agent' => 'claude', 'conversation_id' => 'conv-1', 'session_name' => 'claude-headless-1', 'workdir' => '/w/a', 'task_id' => null, 'launcher' => 'cli', 'launcher_id' => null,
        'first_seen_at' => 1000, 'last_seen_at' => 2000, 'archived_at' => null, 'end_reason' => null, 'end_state' => null, 'tags' => [], 'previous_conversation_id' => null];
    $rig->reply(['ok' => true, 'row' => $row + ['no_task_reason' => 'quick experiment'], 'events' => []]);
    [$code, $out] = $rig->run(['--ledger', 'conv-1']);
    assert_equal(0, $code, '--ledger TARGET with a reason: exit 0');
    assert_true(preg_match('/^No task: quick experiment$/m', $out) === 1, '--ledger TARGET: a `No task: <reason>` line');
    $rig->reply(['ok' => true, 'row' => $row + ['no_task_reason' => null], 'events' => []]);
    [, $out] = $rig->run(['--ledger', 'conv-1']);
    assert_true(!str_contains($out, 'No task:'), '--ledger TARGET with a null reason: no `No task:` line');
    $rig->reply(['ok' => true, 'row' => $row, 'events' => []]);
    [, $out] = $rig->run(['--ledger', 'conv-1']);
    assert_true(!str_contains($out, 'No task:'), '--ledger TARGET with no key: no `No task:` line');
    $rig->reply(['ok' => true, 'row' => $row + ['no_task_reason' => "x\x1b[31m\ny"], 'events' => []]);
    [, $out] = $rig->run(['--ledger', 'conv-1']);
    assert_true(preg_match('/[\x00-\x08\x0b-\x1f\x7f]/', str_replace("\n", '', $out)) === 0, '--ledger TARGET: control characters in a reason are stripped');

    echo "--help\n";
    [$code, $out] = $rig->run(['--help']);
    assert_equal(0, $code, '--help: exit 0');
    assert_contains('--no-task', $out, '--help: lists --no-task');
} finally {
    $rig->stop();
}

test_exit();
