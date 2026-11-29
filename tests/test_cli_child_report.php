<?php
declare(strict_types=1);

/**
 * `bin/sessioneer --child-report KIND [--detail TEXT]`: the CLI over the host action child_report, against a fake
 * host agent that records requests. Written from the Contract only. Intent notes:
 *  - request shape: action child_report with from (= SESSIONEER_SELF), kind and detail (empty string by default);
 *  - success is silent: nothing on stdout or stderr, exit 0;
 *  - kind is only `blocked` or `turn_end`; --detail without --child-report, no calling session and any other
 *    action option are refused by the CLI itself, so nothing reaches the host;
 *  - a host refusal (ok:false) exits 1 with `sessioneer: <message>` on stderr; an unreachable host is a handled
 *    failure too.
 * Assumptions (not stated by the Contract): --detail values with spaces, quotes and non-ASCII pass through
 * unchanged; the CLI does not truncate the detail (the hook does); the refusal text for client-side errors is free
 * apart from naming the offending option.
 */

require __DIR__ . '/lib/cli_flow.php';

$rig = new CliFlowRig('cli-child-report');

[$code, , $err] = $rig->run(['--child-report', 'turn_end'], ['SESSIONEER_SELF' => 'cc-kid', 'SESSIONEER_AGENT_SOCKET' => sys_get_temp_dir() . '/sessioneer-test-cli-child-report-missing.sock']);
assert_equal(1, $code, '--child-report: exit 1 when the host agent is unreachable');
assert_true($err !== '', '--child-report: unreachable agent is a handled message on stderr');

try {
    // Request shape, silent success
    foreach (['blocked', 'turn_end'] as $kind) {
        $rig->reset();
        $rig->reply(['ok' => true]);
        [$code, $out, $err] = $rig->run(['--child-report', $kind, '--detail', 'Waiting on Andres: pick one'], ['SESSIONEER_SELF' => 'cc-kid']);
        $req = $rig->requests()[0] ?? [];
        assert_equal(0, $code, "--child-report {$kind}: exit 0");
        assert_equal('', $out, "--child-report {$kind}: nothing on stdout");
        assert_equal('', $err, "--child-report {$kind}: nothing on stderr");
        assert_equal(1, count($rig->requests()), "--child-report {$kind}: exactly one host call");
        assert_equal('child_report', $req['action'] ?? null, "--child-report {$kind}: calls the child_report action");
        assert_equal(['cc-kid', $kind, 'Waiting on Andres: pick one'], [$req['from'] ?? null, $req['kind'] ?? null, $req['detail'] ?? null], "--child-report {$kind}: from, kind and detail");
    }

    // Detail is optional and defaults to the empty string
    $rig->reset();
    [$code, $out] = $rig->run(['--child-report', 'turn_end']);
    $req = $rig->requests()[0] ?? [];
    assert_equal([0, ''], [$code, $out], '--child-report without --detail: exit 0, silent');
    assert_equal(['child_report', 'cc-self', 'turn_end', ''], [$req['action'] ?? null, $req['from'] ?? null, $req['kind'] ?? null, $req['detail'] ?? 'missing'], '--child-report without --detail: detail is the empty string');

    $rig->reset();
    $rig->run(['--child-report', 'blocked', '--detail', '']);
    assert_equal('', $rig->requests()[0]['detail'] ?? 'missing', '--child-report --detail "": empty detail is accepted');

    // Detail passes through unchanged
    $odd = "it's \"quoted\"; \$(rm -rf /) é ü 日本 -- --flag";
    $rig->reset();
    $rig->run(['--child-report', 'blocked', '--detail', $odd]);
    assert_equal($odd, $rig->requests()[0]['detail'] ?? null, '--detail: spaces, quotes, shell characters and non-ASCII pass through unchanged');

    $long = str_repeat('x', 5000);
    $rig->reset();
    [$code] = $rig->run(['--child-report', 'blocked', '--detail', $long]);
    assert_equal([0, $long], [$code, $rig->requests()[0]['detail'] ?? null], '--detail: a long detail is sent as typed (the hook truncates, not the CLI)');

    // Host refusals
    foreach (['Unknown session cc-kid', 'Invalid kind'] as $message) {
        $rig->reset();
        $rig->reply(['ok' => false, 'message' => $message]);
        [$code, $out, $err] = $rig->run(['--child-report', 'turn_end']);
        assert_equal(1, $code, "host refusal ({$message}): exit 1");
        assert_equal("sessioneer: {$message}\n", $err, "host refusal ({$message}): `sessioneer: <message>` on stderr");
        assert_equal('', $out, "host refusal ({$message}): nothing on stdout");
    }

    // Client-side refusals never reach the host
    $bad = [
        'unknown kind' => [['--child-report', 'done'], '--child-report'],
        'wrong case kind' => [['--child-report', 'BLOCKED'], '--child-report'],
        'empty kind' => [['--child-report', ''], '--child-report'],
        'kind with spaces' => [['--child-report', 'turn end'], '--child-report'],
        'missing kind' => [['--child-report'], '--child-report'],
        'detail alone' => [['--detail', 'text'], '--detail'],
        'detail with list' => [['--detail', 'text', '--list'], '--detail'],
        'with send' => [['--child-report', 'blocked', '--send', 'cc-x', 'hello'], '--child-report'],
        'with list' => [['--child-report', 'blocked', '--list'], '--child-report'],
        'with kill' => [['--child-report', 'blocked', '--kill', 'cc-x'], '--child-report'],
        'with usage' => [['--child-report', 'blocked', '--usage'], '--child-report'],
        'with whoami' => [['--child-report', 'blocked', '--whoami'], '--child-report'],
        'with waiting-on' => [['--child-report', 'blocked', '--waiting-on', 'cc-x'], '--child-report'],
        'with next' => [['--child-report', 'blocked', '--next'], '--child-report'],
        'with rotate' => [['--child-report', 'blocked', '--rotate', '--handoff', '1'], '--child-report'],
    ];
    foreach ($bad as $label => [$args, $needle]) {
        $rig->reset();
        $rig->reply(['ok' => true]);
        [$code, $out, $err] = $rig->run($args);
        assert_equal(1, $code, "{$label}: exit 1");
        assert_contains($needle, $err, "{$label}: message mentions {$needle}");
        assert_equal('', $out, "{$label}: nothing on stdout");
        assert_equal([], $rig->requests(), "{$label}: no request reached the host");
    }

    // Outside a session
    $rig->reset();
    [$code, $out, $err] = $rig->run(['--child-report', 'turn_end', '--detail', 'x'], ['SESSIONEER_SELF' => false]);
    assert_equal(1, $code, 'no SESSIONEER_SELF: exit 1');
    assert_contains('SESSIONEER_SELF', $err, 'no SESSIONEER_SELF: names what is missing');
    assert_equal('', $out, 'no SESSIONEER_SELF: nothing on stdout');
    assert_equal([], $rig->requests(), 'no SESSIONEER_SELF: no host call');

    $rig->reset();
    [$code] = $rig->run(['--child-report', 'turn_end'], ['SESSIONEER_SELF' => '']);
    assert_equal([1, []], [$code, $rig->requests()], 'empty SESSIONEER_SELF: refused like an unset one, no host call');
} finally {
    $rig->stop();
}

echo "OK\n";
test_exit();
