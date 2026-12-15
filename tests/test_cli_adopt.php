<?php
declare(strict_types=1);

/**
 * `bin/sessioneer --adopt ID [--dry-run] [--force] [--json] [--model M] [--effort E] [--profile P] [--mode MODE]
 * [--workdir DIR]`: the option rules (refused before any request), the one request it sends, and what it prints.
 * The host agent is the canned-reply stub of tests/lib/cli_flow.php; nothing here reaches a real agent, tmux,
 * Dibs or a model, and nothing is launched.
 *
 * Request keys pinned: action launch_adopt, plan_id (the digits), dry_run => true only with --dry-run, force =>
 * true only with --force, model, effort, profile, starting_mode (from --mode), workdir, and from (the calling
 * session). Keys with a null value are ignored, and so is a false dry_run/force. A `json` key is tolerated
 * (the contract lets --json travel with its usual meaning); no other key is allowed.
 */

require __DIR__ . '/lib/cli_flow.php';

$rig = new CliFlowRig('cli-adopt-' . getmypid());

$promptText = "Continue Dibs plan 2887. Read the plan, claim it, then work from todo_next.\n\nBoard:\n  2888 first step: unclaimed\n\nRules: one worker per step with sessioneer --task.";
$board = [['id' => 2888, 'title' => 'first step', 'state' => 'unclaimed', 'worker' => null, 'blocked_by' => [], 'note' => null]];
$dryReply = ['ok' => true, 'dry_run' => true, 'prompt' => $promptText, 'board' => $board];
$launchReply = ['ok' => true, 'name' => 'cc-orch', 'plan_id' => 2887, 'prompt' => $promptText, 'board' => $board, 'tags' => ['orchestrator', 'project sessioneer']];

/** @return array<string, mixed> the request with null values dropped, plan_id as a string and the optional flags normalised */
function normalized(array $request, bool $workdirGiven): array
{
    $request = array_filter($request, static fn (mixed $v): bool => $v !== null);
    unset($request['json']);
    foreach (['dry_run', 'force'] as $flag) {
        if (($request[$flag] ?? null) === false) {
            unset($request[$flag]);
        }
    }
    if (isset($request['plan_id'])) {
        $request['plan_id'] = (string)$request['plan_id'];
    }
    if (!$workdirGiven) {
        unset($request['workdir']);
    }
    ksort($request);

    return $request;
}

try {
    echo "Option rules are enforced before any request\n";
    foreach ([
        'a non-digit id' => ['--adopt', 'abc'],
        'a zero id' => ['--adopt', '0'],
        'a leading zero' => ['--adopt', '007'],
        'a negative id' => ['--adopt', '-5'],
        'an id with a suffix' => ['--adopt', '12x'],
        'an id with a space' => ['--adopt', '1 2'],
        'an id with shell syntax' => ['--adopt', '5;ls'],
        'a too long id' => ['--adopt', '12345678901'],
        'an empty id' => ['--adopt', ''],
        'no id' => ['--adopt'],
        'a prompt' => ['--adopt', '5', 'some prompt'],
        'a prompt and --json' => ['--adopt', '5', '--json', 'some prompt'],
        'a prompt and --dry-run' => ['--adopt', '5', '--dry-run', 'some prompt'],
        'a prompt and --force' => ['--adopt', '5', '--force', 'some prompt'],
        '--agent' => ['--adopt', '5', '--agent', 'codex'],
        '--agent claude' => ['--adopt', '5', '--agent', 'claude'],
        '--resume' => ['--adopt', '5', '--resume', 'abc'],
        '--task' => ['--adopt', '5', '--task', '6'],
        '--task with the same id' => ['--adopt', '5', '--task', '5'],
        '--list' => ['--adopt', '5', '--list'],
        '--kill' => ['--adopt', '5', '--kill', 'x'],
        '--show' => ['--adopt', '5', '--show', 'x'],
        '--send' => ['--adopt', '5', '--send', 'x'],
        '--dropped' => ['--adopt', '5', '--dropped'],
        '--resume-packet' => ['--adopt', '5', '--resume-packet', '6'],
        '--launch' => ['--adopt', '5', '--launch'],
        '--spawned' => ['--adopt', '5', '--spawned'],
        '--wait' => ['--adopt', '5', '--wait'],
        '--timeout' => ['--adopt', '5', '--timeout', '9'],
        '--no-tools' => ['--adopt', '5', '--no-tools'],
        '--allowed-tools' => ['--adopt', '5', '--allowed-tools', 'Bash'],
        '--tag' => ['--adopt', '5', '--tag', 'x'],
        '--set-name' => ['--adopt', '5', '--set-name', 'x'],
        '--replaces' => ['--adopt', '5', '--replaces', 'x'],
        '--bare' => ['--adopt', '5', '--bare'],
        '--as-user' => ['--adopt', '5', '--as-user'],
        '--next' => ['--adopt', '5', '--next'],
        '--rotate' => ['--adopt', '5', '--rotate'],
        '--handoff' => ['--adopt', '5', '--handoff', 'x'],
        '--plan' => ['--adopt', '5', '--plan', '6'],
        '--prompt' => ['--adopt', '5', '--prompt', 'x'],
        '--away' => ['--adopt', '5', '--away'],
        '--wake' => ['--adopt', '5', '--wake', 'x'],
        '--usage' => ['--adopt', '5', '--usage'],
        '--peers' => ['--adopt', '5', '--peers'],
        '--reap' => ['--adopt', '5', '--reap'],
        '--pin' => ['--adopt', '5', '--pin', 'x'],
        '--tag-add' => ['--adopt', '5', '--tag-add', 'x'],
        '--whoami' => ['--adopt', '5', '--whoami'],
    ] as $label => $args) {
        $rig->reset();
        [$code, $out, $err] = $rig->run($args);
        assert_equal(1, $code, "{$label}: exit 1");
        assert_true(str_starts_with($err, 'sessioneer: '), "{$label}: stderr says why, prefixed with sessioneer:");
        assert_equal('', $out, "{$label}: nothing on stdout");
        assert_equal([], $rig->requests(), "{$label}: no request reached the host");
    }

    echo "The one request\n";
    foreach (['inside a session' => ['SESSIONEER_SELF' => 'cc-self'], 'outside a session' => ['SESSIONEER_SELF' => false]] as $label => $env) {
        $from = $env['SESSIONEER_SELF'] === false ? [] : ['from' => 'cc-self'];
        foreach ([
            [['--adopt', '2887'], false, []],
            [['--adopt', '2887', '--json'], false, []],
            [['--adopt=2887'], false, []],
            [['--json', '--adopt', '2887'], false, []],
            [['--adopt', '1234567890'], false, ['plan_id' => '1234567890']],
            [['--adopt', '2887', '--dry-run'], false, ['dry_run' => true]],
            [['--dry-run', '--adopt', '2887', '--json'], false, ['dry_run' => true]],
            [['--adopt', '2887', '--force'], false, ['force' => true]],
            [['--adopt', '2887', '--dry-run', '--force'], false, ['dry_run' => true, 'force' => true]],
        ] as [$args, $workdirGiven, $extra]) {
            $rig->reply(in_array('--dry-run', $args, true) ? $dryReply : $launchReply);
            $rig->reset();
            [$code] = $rig->run($args, $env);
            assert_equal(0, $code, implode(' ', $args) . " {$label}: exit 0");
            $expected = $extra + ['action' => 'launch_adopt', 'plan_id' => '2887'] + $from;
            ksort($expected);
            assert_equal([$expected], array_map(static fn (array $r): array => normalized($r, $workdirGiven), $rig->requests()), implode(' ', $args) . " {$label}: exactly one request, with only the keys that apply");
        }
    }

    echo "Every launch-shaping option travels, with or without --dry-run\n";
    foreach ([[], ['--dry-run']] as $mode) {
        $rig->reply($mode === [] ? $launchReply : $dryReply);
        $rig->reset();
        [$code] = $rig->run(['--adopt', '2887', ...$mode, '--model', 'sonnet', '--effort', 'high', '--profile', 'work', '--mode', 'plan', '--workdir', '/home/x/www/proj'], ['SESSIONEER_SELF' => 'cc-self']);
        assert_equal(0, $code, 'shaping options ' . implode(' ', $mode) . ': exit 0');
        $expected = ['action' => 'launch_adopt', 'effort' => 'high', 'from' => 'cc-self', 'model' => 'sonnet', 'plan_id' => '2887', 'profile' => 'work', 'starting_mode' => 'plan', 'workdir' => '/home/x/www/proj'];
        if ($mode !== []) {
            $expected['dry_run'] = true;
        }
        ksort($expected);
        assert_equal([$expected], array_map(static fn (array $r): array => normalized($r, true), $rig->requests()), 'shaping options ' . implode(' ', $mode) . ': model, effort, profile, mode (as starting_mode) and workdir are passed through');
    }
    $rig->reply($dryReply);
    $rig->reset();
    [$code] = $rig->run(['--adopt', '2887', '--dry-run', '--force', '--json', '--model', 'sonnet', '--effort', 'high', '--profile', 'work', '--mode', 'plan', '--workdir', '/home/x/www/proj'], ['SESSIONEER_SELF' => 'cc-self']);
    assert_equal(0, $code, 'every allowed option at once: exit 0');
    assert_equal([['action' => 'launch_adopt', 'dry_run' => true, 'effort' => 'high', 'force' => true, 'from' => 'cc-self', 'model' => 'sonnet', 'plan_id' => '2887', 'profile' => 'work', 'starting_mode' => 'plan', 'workdir' => '/home/x/www/proj']],
        array_map(static fn (array $r): array => normalized($r, true), $rig->requests()), 'every allowed option at once: one request carrying all of them');

    echo "Dry run output\n";
    $rig->reply($dryReply);
    [$code, $out, $err] = $rig->run(['--adopt', '2887', '--dry-run']);
    assert_equal(0, $code, 'dry run: exit 0');
    assert_contains($promptText, $out, 'dry run: the whole prompt is printed (multi-line, newlines kept)');
    assert_true(!str_contains($out, '"ok"') && !str_contains($out, '"prompt"'), 'dry run: no JSON around it');
    assert_equal('', $err, 'dry run: stderr is empty');
    [$code, $out] = $rig->run(['--adopt', '2887', '--dry-run', '--json']);
    assert_equal([0, $dryReply], [$code, json_decode($out, true)], 'dry run --json: exit 0 and stdout is the host reply');

    echo "Launch output\n";
    $rig->reply($launchReply);
    [$code, $out, $err] = $rig->run(['--adopt', '2887']);
    assert_equal(0, $code, 'launch: exit 0');
    assert_contains('cc-orch', $out, 'launch: the new session name is printed');
    assert_true(!str_contains($out, '"ok"'), 'launch: no JSON');
    assert_equal('', $err, 'launch: stderr is empty');
    [$code, $out] = $rig->run(['--adopt', '2887', '--json']);
    assert_equal([0, $launchReply], [$code, json_decode($out, true)], 'launch --json: exit 0 and stdout is the host reply');
    $withTagError = $launchReply + ['tags_error' => 'invalid tag: project bad.name'];
    $withTagError['tags'] = ['orchestrator'];
    $rig->reply($withTagError);
    [$code, $out] = $rig->run(['--adopt', '2887']);
    assert_equal(0, $code, 'a launch whose project tag could not be added still exits 0');
    assert_contains('cc-orch', $out, 'and still prints the name');
    [$code, $out] = $rig->run(['--adopt', '2887', '--json']);
    assert_equal([0, $withTagError], [$code, json_decode($out, true)], '--json carries tags_error through');

    echo "Refused by the host\n";
    $refusal = ['ok' => false, 'message' => 'SESSIONEER_STEP_CMD is not set'];
    $rig->reply($refusal);
    foreach ([['--adopt', '2887'], ['--adopt', '2887', '--dry-run'], ['--adopt', '2887', '--force']] as $args) {
        [$code, $out, $err] = $rig->run($args);
        assert_equal([1, '', "sessioneer: SESSIONEER_STEP_CMD is not set\n"], [$code, $out, $err], implode(' ', $args) . ': exit 1, the message on stderr, stdout empty');
        [$code, $out] = $rig->run([...$args, '--json']);
        assert_equal([1, $refusal], [$code, json_decode($out, true)], implode(' ', $args) . ' --json: exit 1 and the host reply on stdout');
    }
    $liveRefusal = ['ok' => false, 'message' => 'Plan 2887 has a live claim by claude:orch:conv-1. Use --force to adopt it anyway'];
    $rig->reply($liveRefusal);
    [$code, $out, $err] = $rig->run(['--adopt', '2887']);
    assert_equal([1, '', "sessioneer: {$liveRefusal['message']}\n"], [$code, $out, $err], 'a live-claim refusal is shown as the host wrote it');
} finally {
    $rig->stop();
}

test_exit();
