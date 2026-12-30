<?php

declare(strict_types=1);

/**
 * Step 22 (archive lifecycle), Contract item C8: `bin/sessioneer --finish [--keep] [--json]`, against a fake host agent
 * that records requests (tests/lib/cli_flow.php). Written from the Contract only, before the implementation.
 *
 * Intent per group:
 *  - request shape: exactly {action: 'lifecycle_finish', from: <self>, keep: bool}; self is SESSIONEER_SELF, else
 *    CODEX_THREAD_ID; keep is true only with --keep.
 *  - output: ok prints the reply's message on stdout and exits 0; ok:false exits 1 with `sessioneer: <message>` on
 *    stderr; --json prints the reply as JSON.
 *  - refusals by the CLI itself, before any host call: no calling session ('--finish must run inside a tracked
 *    session'), a prompt, and every option other than --keep and --json.
 *  - an unreachable host is a handled failure (exit 1, a message on stderr).
 *
 * Assumptions (not fixed by the Contract):
 *  - The ok message is printed as one line (stdout is the message plus a newline).
 *  - A refusal of another option or a prompt mentions --finish on stderr and prints nothing on stdout.
 *  - --json with ok:false exits 1; only the exit code is asserted for that case.
 *  - --json output is a single JSON document equal to the host reply.
 */

require __DIR__ . '/lib/cli_flow.php';

$rig = new CliFlowRig('cli-finish-' . getmypid());
const SELF_ENV = ['SESSIONEER_SELF' => 'cc-fin', 'CODEX_THREAD_ID' => false];
const NO_SELF = ['SESSIONEER_SELF' => false, 'CODEX_THREAD_ID' => false];

[$code, $out, $err] = $rig->run(['--finish'], SELF_ENV + ['SESSIONEER_AGENT_SOCKET' => sys_get_temp_dir() . '/sessioneer-test-cli-finish-missing-' . getmypid() . '.sock']);
assert_equal(1, $code, 'unreachable host: exit 1');
assert_true(trim($err) !== '', 'unreachable host: a handled message on stderr');

try {
    // Request shape
    foreach ([[['--finish'], false], [['--finish', '--keep'], true], [['--keep', '--finish'], true], [['--finish', '--json'], false], [['--finish', '--keep', '--json'], true]] as [$args, $keep]) {
        $label = implode(' ', $args);
        $rig->reset();
        $rig->reply(['ok' => true, 'session' => 'cc-fin', 'outcome' => $keep ? 'kept' : 'archive_when_idle', 'message' => 'Finished cc-fin.']);
        [$code] = $rig->run($args, SELF_ENV);
        $requests = $rig->requests();
        assert_equal(0, $code, "{$label}: exit 0");
        assert_equal(1, count($requests), "{$label}: exactly one host call");
        $req = $requests[0] ?? [];
        $keys = array_keys($req);
        sort($keys);
        assert_equal(['action', 'from', 'keep'], $keys, "{$label}: the request has exactly action, from and keep");
        assert_equal(['lifecycle_finish', 'cc-fin', $keep], [$req['action'] ?? null, $req['from'] ?? null, $req['keep'] ?? null], "{$label}: action lifecycle_finish, from SESSIONEER_SELF, keep " . var_export($keep, true));
    }

    $rig->reset();
    $rig->reply(['ok' => true, 'message' => 'Finished.']);
    [$code] = $rig->run(['--finish'], ['SESSIONEER_SELF' => false, 'CODEX_THREAD_ID' => '019a-thread-id']);
    assert_equal([0, '019a-thread-id'], [$code, $rig->requests()[0]['from'] ?? null], 'CODEX_THREAD_ID only: from is the thread id');

    $rig->reset();
    [$code] = $rig->run(['--finish'], ['SESSIONEER_SELF' => 'cc-fin', 'CODEX_THREAD_ID' => '019a-thread-id']);
    assert_equal('cc-fin', $rig->requests()[0]['from'] ?? null, 'both set: SESSIONEER_SELF wins');

    // Output
    $rig->reset();
    $rig->reply(['ok' => true, 'session' => 'cc-fin', 'outcome' => 'reported', 'parent' => 'cc-par', 'message' => 'Reported done to cc-par.']);
    [$code, $out, $err] = $rig->run(['--finish'], SELF_ENV);
    assert_equal(0, $code, 'ok: exit 0');
    assert_equal("Reported done to cc-par.\n", $out, 'ok: the message on stdout');
    assert_equal('', $err, 'ok: nothing on stderr');

    foreach (['step_open' => 'Task 902 is still open and has no handoff since this session started', 'claims_held' => 'cc-fin still holds a claim'] as $reason => $message) {
        $rig->reset();
        $rig->reply(['ok' => false, 'session' => 'cc-fin', 'reason' => $reason, 'message' => $message]);
        [$code, $out, $err] = $rig->run(['--finish'], SELF_ENV);
        assert_equal(1, $code, "{$reason}: exit 1");
        assert_equal("sessioneer: {$message}\n", $err, "{$reason}: `sessioneer: <message>` on stderr");
        assert_equal('', $out, "{$reason}: nothing on stdout");
    }

    $reply = ['ok' => true, 'session' => 'cc-fin', 'conversation_id' => 'conv-fin', 'task_id' => 902, 'plan_id' => 900, 'owner' => null,
        'stalled' => true, 'outcome' => 'archive_when_idle', 'parent' => null, 'message' => 'Marked plan 900 stalled.'];
    $rig->reset();
    $rig->reply($reply);
    [$code, $out, $err] = $rig->run(['--finish', '--json'], SELF_ENV);
    assert_equal(0, $code, '--json ok: exit 0');
    assert_equal($reply, json_decode(trim($out), true), '--json: stdout is the reply as JSON');
    assert_equal('', $err, '--json ok: nothing on stderr');

    $rig->reset();
    $rig->reply(['ok' => false, 'session' => 'cc-fin', 'reason' => 'successor_needed', 'message' => 'Start the successor for task 903 first']);
    [$code] = $rig->run(['--finish', '--json'], SELF_ENV);
    assert_equal(1, $code, '--json refusal: exit 1');

    // Refusals by the CLI
    foreach (['unset' => NO_SELF, 'empty SESSIONEER_SELF' => ['SESSIONEER_SELF' => '', 'CODEX_THREAD_ID' => false]] as $label => $env) {
        foreach ([['--finish'], ['--finish', '--keep'], ['--finish', '--json']] as $args) {
            $rig->reset();
            $rig->reply(['ok' => true, 'message' => 'x']);
            [$code, $out, $err] = $rig->run($args, $env);
            $what = $label . ': ' . implode(' ', $args);
            assert_equal(1, $code, "{$what}: exit 1");
            assert_contains('--finish must run inside a tracked session', $err, "{$what}: the message says it must run inside a tracked session");
            assert_true(str_starts_with($err, 'sessioneer: '), "{$what}: prefixed `sessioneer: `");
            assert_equal('', $out, "{$what}: nothing on stdout");
            assert_equal([], $rig->requests(), "{$what}: no host call");
        }
    }

    $bad = [
        'a prompt' => ['--finish', 'all done'],
        'a prompt with keep' => ['--finish', '--keep', 'wrap up'],
        '--list' => ['--finish', '--list'],
        '--kill' => ['--finish', '--kill', 'cc-x'],
        '--send' => ['--finish', '--send', 'cc-x', 'hello'],
        '--usage' => ['--finish', '--usage'],
        '--whoami' => ['--finish', '--whoami'],
        '--task' => ['--finish', '--task', '902'],
        '--force' => ['--finish', '--force'],
        '--force-archive' => ['--finish', '--force-archive', 'done anyway'],
        '--child-report' => ['--finish', '--child-report', 'turn_end'],
        '--detail' => ['--finish', '--detail', 'x'],
        '--pin' => ['--finish', '--pin'],
        '--show' => ['--finish', '--show', 'cc-x'],
        '--rotate' => ['--finish', '--rotate', '--handoff', '1'],
        '--next' => ['--finish', '--next'],
        '--agent' => ['--finish', '--agent', 'codex'],
        '--workdir' => ['--finish', '--workdir', '/tmp'],
        '--wait' => ['--finish', '--wait'],
    ];
    foreach ($bad as $label => $args) {
        $rig->reset();
        $rig->reply(['ok' => true, 'message' => 'x']);
        [$code, $out, $err] = $rig->run($args, SELF_ENV);
        assert_equal(1, $code, "--finish with {$label}: exit 1");
        assert_contains('--finish', $err, "--finish with {$label}: the message mentions --finish");
        assert_equal('', $out, "--finish with {$label}: nothing on stdout");
        assert_equal([], $rig->requests(), "--finish with {$label}: no host call");
    }
} finally {
    $rig->stop();
}

test_exit();
