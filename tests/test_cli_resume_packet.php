<?php
declare(strict_types=1);

/**
 * `bin/sessioneer --resume-packet ID [--json] [--launch ...]`: the option rules (refused before any
 * request), the one request it sends, and what it prints. The host agent is the canned-reply stub of
 * tests/lib/cli_flow.php; nothing here reaches a real agent, tmux or Dibs.
 *
 * Request keys pinned: action launch_resume_packet, step_id (the digits), launch => true only with
 * --launch, then model, effort, profile, starting_mode (from --mode), workdir, and from (the calling
 * session). Keys with a null value are ignored.
 */

require __DIR__ . '/lib/cli_flow.php';

$rig = new CliFlowRig('cli-resume-packet-' . getmypid());

$packetText = "Continue from the handoff in Dibs task 2886. Resume me\n\nStep: it works\n\nState:\n  workdir: /home/x/www/proj\n\nVerify your model and effort, then claim the step with --task 2886.";

/** @return array<string, mixed> the request with null values dropped and step_id as a string */
function normalized(array $request): array
{
    $request = array_filter($request, static fn (mixed $v): bool => $v !== null);
    if (isset($request['step_id'])) {
        $request['step_id'] = (string)$request['step_id'];
    }
    ksort($request);

    return $request;
}

try {
    echo "Option rules are enforced before any request\n";
    foreach ([
        'a non-digit id' => [['--resume-packet', 'abc']],
        'a zero id' => [['--resume-packet', '0']],
        'a negative id' => [['--resume-packet', '-5']],
        'an id with a suffix' => [['--resume-packet', '12x']],
        'an id with a space' => [['--resume-packet', '1 2']],
        'an id with shell syntax' => [['--resume-packet', '5;ls']],
        'a too long id' => [['--resume-packet', '12345678901']],
        'an empty id' => [['--resume-packet', '']],
        'no id' => [['--resume-packet']],
        'a prompt' => [['--resume-packet', '5', 'some prompt']],
        'a prompt and --json' => [['--resume-packet', '5', '--json', 'some prompt']],
        'a prompt and --launch' => [['--resume-packet', '5', '--launch', 'some prompt']],
        '--launch with no --resume-packet' => [['--launch']],
        '--launch with a prompt and no --resume-packet' => [['--launch', 'some prompt']],
        '--model without --launch' => [['--resume-packet', '5', '--model', 'haiku']],
        '--effort without --launch' => [['--resume-packet', '5', '--effort', 'high']],
        '--profile without --launch' => [['--resume-packet', '5', '--profile', 'work']],
        '--mode without --launch' => [['--resume-packet', '5', '--mode', 'plan']],
        '--workdir without --launch' => [['--resume-packet', '5', '--workdir', '/tmp']],
        '--agent' => [['--resume-packet', '5', '--agent', 'codex']],
        '--agent with --launch' => [['--resume-packet', '5', '--launch', '--agent', 'claude']],
        '--resume' => [['--resume-packet', '5', '--resume', 'abc']],
        '--task' => [['--resume-packet', '5', '--task', '6']],
        '--task with --launch' => [['--resume-packet', '5', '--launch', '--task', '5']],
        '--list' => [['--resume-packet', '5', '--list']],
        '--kill' => [['--resume-packet', '5', '--kill', 'x']],
        '--show' => [['--resume-packet', '5', '--show', 'x']],
        '--send' => [['--resume-packet', '5', '--send', 'x']],
        '--dropped' => [['--resume-packet', '5', '--dropped']],
        '--spawned' => [['--resume-packet', '5', '--spawned']],
        '--wait' => [['--resume-packet', '5', '--wait']],
        '--wait with --launch' => [['--resume-packet', '5', '--launch', '--wait']],
        '--timeout with --launch' => [['--resume-packet', '5', '--launch', '--timeout', '9']],
        '--no-tools with --launch' => [['--resume-packet', '5', '--launch', '--no-tools']],
        '--allowed-tools with --launch' => [['--resume-packet', '5', '--launch', '--allowed-tools', 'Bash']],
        '--tag with --launch' => [['--resume-packet', '5', '--launch', '--tag', 'x']],
        '--set-name with --launch' => [['--resume-packet', '5', '--launch', '--set-name', 'x']],
        '--replaces with --launch' => [['--resume-packet', '5', '--launch', '--replaces', 'x']],
        '--force with --launch' => [['--resume-packet', '5', '--launch', '--force']],
        '--bare with --launch' => [['--resume-packet', '5', '--launch', '--bare']],
        '--as-user with --launch' => [['--resume-packet', '5', '--launch', '--as-user']],
        '--next' => [['--resume-packet', '5', '--next']],
        '--rotate' => [['--resume-packet', '5', '--rotate']],
        '--away' => [['--resume-packet', '5', '--away']],
        '--wake' => [['--resume-packet', '5', '--wake', 'x']],
        '--usage' => [['--resume-packet', '5', '--usage']],
        '--peers' => [['--resume-packet', '5', '--peers']],
    ] as $label => [$args]) {
        $rig->reset();
        [$code, $out, $err] = $rig->run($args);
        assert_equal(1, $code, "{$label}: exit 1");
        assert_true(str_starts_with($err, 'sessioneer: '), "{$label}: stderr says why, prefixed with sessioneer:");
        assert_equal('', $out, "{$label}: nothing on stdout");
        assert_equal([], $rig->requests(), "{$label}: no request reached the host");
    }

    echo "The one request, without --launch\n";
    $rig->reply(['ok' => true, 'packet' => $packetText]);
    foreach (['inside a session' => ['SESSIONEER_SELF' => 'cc-self'], 'outside a session' => ['SESSIONEER_SELF' => false]] as $label => $env) {
        foreach ([['--resume-packet', '2886'], ['--resume-packet', '2886', '--json'], ['--resume-packet=2886'], ['--json', '--resume-packet', '2886']] as $args) {
            $rig->reset();
            [$code] = $rig->run($args, $env);
            assert_equal(0, $code, implode(' ', $args) . " {$label}: exit 0");
            $requests = array_map('normalized', $rig->requests());
            assert_equal([['action' => 'launch_resume_packet', 'step_id' => '2886']], $requests, implode(' ', $args) . " {$label}: exactly one request, read-only, no launch flag");
        }
    }

    echo "The one request, with --launch\n";
    $rig->reply(['ok' => true, 'name' => 'cc-new', 'packet' => $packetText, 'message' => 'started']);
    $rig->reset();
    [$code] = $rig->run(['--resume-packet', '2886', '--launch'], ['SESSIONEER_SELF' => 'cc-self']);
    assert_equal(0, $code, '--launch: exit 0');
    assert_equal([['action' => 'launch_resume_packet', 'from' => 'cc-self', 'launch' => true, 'step_id' => '2886']], array_map('normalized', $rig->requests()), '--launch: one request with launch true and the calling session as from');
    $rig->reset();
    [$code] = $rig->run(['--resume-packet', '2886', '--launch', '--model', 'sonnet', '--effort', 'high', '--profile', 'work', '--mode', 'plan', '--workdir', '/home/x/www/proj'], ['SESSIONEER_SELF' => 'cc-self']);
    assert_equal(0, $code, '--launch with every allowed option: exit 0');
    assert_equal([['action' => 'launch_resume_packet', 'effort' => 'high', 'from' => 'cc-self', 'launch' => true, 'model' => 'sonnet', 'profile' => 'work', 'starting_mode' => 'plan', 'step_id' => '2886', 'workdir' => '/home/x/www/proj']],
        array_map('normalized', $rig->requests()), '--launch: model, effort, profile, mode (as starting_mode) and workdir are passed through');
    $rig->reset();
    [$code, $out] = $rig->run(['--resume-packet', '2886', '--launch', '--json'], ['SESSIONEER_SELF' => 'cc-self']);
    assert_equal(0, $code, '--launch --json: exit 0');
    assert_equal(['ok' => true, 'name' => 'cc-new', 'packet' => $packetText, 'message' => 'started'], json_decode($out, true), '--launch --json: stdout is the host reply');
    $rig->reset();
    [$code, $out] = $rig->run(['--resume-packet', '2886', '--launch'], ['SESSIONEER_SELF' => 'cc-self']);
    assert_equal(0, $code, '--launch plain: exit 0');
    assert_contains('cc-new', $out, '--launch plain: the new session name is printed');
    assert_equal(1, count($rig->requests()), '--launch plain: still one request');

    echo "Plain output is the packet text only\n";
    $rig->reply(['ok' => true, 'packet' => $packetText]);
    [$code, $out, $err] = $rig->run(['--resume-packet', '2886']);
    assert_equal([0, $packetText, ''], [$code, rtrim($out, "\n"), $err], 'stdout is exactly the packet (multi-line, newlines kept), stderr is empty');
    assert_true(!str_contains($out, '"ok"') && !str_contains($out, 'packet'), 'no JSON and no field names around it');

    $hostile = "Continue from the handoff in Dibs task 2886. before\x1b[31m\x07\x7f\u{009b}after\n\nline two";
    $rig->reply(['ok' => true, 'packet' => $hostile]);
    [$code, $out] = $rig->run(['--resume-packet', '2886']);
    assert_equal(0, $code, 'control characters: plain output succeeds');
    assert_equal(0, preg_match('/[\x00-\x08\x0b-\x1f\x7f\x{80}-\x{9f}]/u', $out), 'control characters: none reach the terminal');
    assert_contains('before[31mafter', $out, 'control characters: the text around them is kept');
    assert_contains("\n\nline two", $out, 'control characters: newlines are kept');

    echo "--json\n";
    $reply = ['ok' => true, 'packet' => $packetText];
    $rig->reply($reply);
    [$code, $out] = $rig->run(['--resume-packet', '2886', '--json']);
    assert_equal([0, $reply], [$code, json_decode($out, true)], '--json: exit 0 and stdout is the host reply');

    echo "Refused by the host\n";
    $refusal = ['ok' => false, 'message' => 'SESSIONEER_STEP_CMD is not set'];
    $rig->reply($refusal);
    [$code, $out, $err] = $rig->run(['--resume-packet', '2886']);
    assert_equal([1, '', "sessioneer: SESSIONEER_STEP_CMD is not set\n"], [$code, $out, $err], 'plain: exit 1, the message on stderr, stdout empty');
    [$code, $out] = $rig->run(['--resume-packet', '2886', '--json']);
    assert_equal([1, $refusal], [$code, json_decode($out, true)], '--json: exit 1 and the host reply on stdout');
    [$code, $out, $err] = $rig->run(['--resume-packet', '2886', '--launch']);
    assert_equal([1, '', "sessioneer: SESSIONEER_STEP_CMD is not set\n"], [$code, $out, $err], '--launch: a refusal exits 1 with the message on stderr');
} finally {
    $rig->stop();
}

test_exit();
