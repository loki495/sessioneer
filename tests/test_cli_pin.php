<?php
declare(strict_types=1);

/**
 * `bin/sessioneer --pin` and `--unpin`: the action sent to the host agent, the target rules
 * (--session, or the calling session), clean refusal of anything else before a request is sent,
 * and the printed line. Uses the stub tests/fixtures/fake_control_agent.php over a real socket;
 * never spawns an agent.
 */

require __DIR__ . '/lib/assert.php';
require __DIR__ . '/lib/harness.php';

$bin = dirname(__DIR__) . '/bin/sessioneer';
$socketPath = sys_get_temp_dir() . '/sessioneer-test-cli-pin.sock';
$logPath = sys_get_temp_dir() . '/sessioneer-test-cli-pin.log';
@unlink($logPath);
putenv('FAKE_CONTROL_LOG=' . $logPath);

/** @return array{int, string, string} */
function run_cli_pin(array $args, string $socket, string $log, array $env = []): array
{
    $proc = proc_open(
        ['php', ...$args],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        null,
        $env + ['SESSIONEER_AGENT_SOCKET' => $socket] + array_diff_key(getenv(), ['SESSIONEER_SELF' => 1, 'CODEX_THREAD_ID' => 1])
    );
    $out = (string)stream_get_contents($pipes[1]);
    $err = (string)stream_get_contents($pipes[2]);

    return [proc_close($proc), $out, $err];
}

/** @return list<array<string, mixed>> */
function pin_requests(string $log): array
{
    return array_map(
        static fn (string $line): array => json_decode($line, true),
        array_values(array_filter(explode("\n", (string)@file_get_contents($log))))
    );
}

$harness = start_harness(['php', __DIR__ . '/fixtures/fake_control_agent.php'], $socketPath);
$cli = static fn (array $args, array $env = []): array => run_cli_pin([$bin, ...$args], $socketPath, $logPath, $env);

try {
    echo "option rules are enforced before any request\n";
    foreach ([
        'with --list' => [['--pin', '--list'], 'A pin edit cannot be combined with --list'],
        'with --kill' => [['--pin', '--kill', 'some-session'], 'A pin edit cannot be combined with --kill'],
        'both directions' => [['--pin', '--unpin', '--session', 's-1'], 'A pin edit needs one of --pin or --unpin'],
        'with a prompt' => [['--pin', 'hello'], 'A pin edit needs one of --pin or --unpin and no prompt'],
        'no target and no self' => [['--pin'], 'A pin edit needs --session TARGET or a calling session'],
        'unpin no target and no self' => [['--unpin'], 'A pin edit needs --session TARGET or a calling session'],
    ] as $label => [$args, $message]) {
        [$code, $out, $err] = $cli($args);
        assert_equal(1, $code, "pin {$label}: exit 1");
        assert_contains($message, $err, "pin {$label}: handled message");
        assert_equal('', $out, "pin {$label}: nothing on stdout");
    }
    assert_equal([], pin_requests($logPath), 'refusals: no request reached the host agent');

    echo "a target given with --session is pinned and unpinned\n";
    [$code, $out, $err] = $cli(['--pin', '--session', 's-1']);
    assert_equal([0, "pinned s-1\n", ''], [$code, $out, $err], 'pin --session: prints the pinned session');
    [$code, $out] = $cli(['--session', 's-1', '--unpin']);
    assert_equal([0, "unpinned s-1\n"], [$code, $out], 'unpin --session: flags may come in any order');
    $sent = pin_requests($logPath);
    assert_equal(
        [
            ['action' => 'pin_session', 'session' => 's-1', 'pinned' => true],
            ['action' => 'pin_session', 'session' => 's-1', 'pinned' => false],
        ],
        array_map(static fn (array $r): array => array_intersect_key($r, ['action' => 1, 'session' => 1, 'pinned' => 1]), $sent),
        'pin: the host receives the session and the direction'
    );

    echo "without a target it pins the calling session\n";
    [$code, $out] = $cli(['--pin'], ['SESSIONEER_SELF' => 'me-session']);
    assert_equal([0, "pinned me-session\n"], [$code, $out], 'pin: SESSIONEER_SELF is the default target');
    [$code, $out] = $cli(['--unpin'], ['CODEX_THREAD_ID' => 'codex-thread-1']);
    assert_equal([0, "unpinned codex-thread-1\n"], [$code, $out], 'unpin: a Codex thread id is the default target');

    echo "--json prints the host reply\n";
    [$code, $out] = $cli(['--pin', '--session', 's-2', '--json']);
    assert_equal(0, $code, 'pin --json: exit 0');
    assert_equal(
        ['ok' => true, 'session' => 's-2', 'pinned' => true],
        json_decode(trim($out), true),
        'pin --json: the host reply is printed as JSON'
    );
} finally {
    stop_harness($harness, $socketPath);
    @unlink($logPath);
}
