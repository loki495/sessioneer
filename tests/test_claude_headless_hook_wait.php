<?php

declare(strict_types=1);

/**
 * Multi-send Contract addendum: how long the headless manager holds a send reply for the UserPromptSubmit hooks.
 * Written from the Contract only, on a real ClaudeHeadlessManager driving tests/fixtures/fake_claude_stream, which
 * emits hook_started, hook_response, init, turn in that order (HOOKDELAY=<ms> answers the hook late, HOOKPAIR adds a
 * second hook). Takes about two minutes: the waits are real.
 * Intent notes per group:
 *  - fresh process (started by this send, a dormant resume): a hook refusal after more than 3 s, and after most of
 *    the 15 s, is still reported as "Prompt not sent: ";
 *  - accepted: the reply comes once the prompt hooks have passed, not after the full wait, also when the model then
 *    stays silent (fresh and running process);
 *  - several hooks: one passing response is not the whole answer; a later refusal is still reported;
 *  - a hook that has not answered: the wait is bounded (about 15 s fresh, 3 s running) and the prompt counts as
 *    accepted;
 *  - two waiters on one process: each expires at its own deadline;
 *  - through bulk_send: the late refusal of a dormant resume is seen and resent, a silent model does not hold the
 *    call, and the host's manager client outlasts the 15 s wait;
 *  - an API-key credential reported by init after the hooks is never answered as sent.
 */

require __DIR__ . '/lib/multi_send.php';

$root = ms_env('hook-wait');
require_once dirname(__DIR__) . '/host-agent/lib/Sessions.php';

use HostAgent\Stores\SessionStatusStore;

$m = start_manager($root, 'mgr', ['CLAUDE_HEADLESS_MAX_CHILDREN' => '30']);
ms_proxy($root, $m);

/** @return array{0: array<string, mixed>, 1: float} the reply and the seconds it took */
function timed(callable $call): array
{
    $start = microtime(true);
    $reply = $call();

    return [$reply, microtime(true) - $start];
}

function held_send(array $m, string $session, string $text): array
{
    return timed(static fn (): array => call($m, 'sessioneer/sendInput', ['session' => $session, 'content' => $text, 'await_hooks' => true]));
}

function assert_between(float $min, float $max, float $took, string $message): void
{
    assert_true($took >= $min && $took <= $max, sprintf('%s (took %.1f s, expected %.1f to %.1f)', $message, $took, $min, $max));
}

inbox_group('fresh process: a refusal 5 s late is still reported', static function () use ($root, $m): void {
    $name = ms_claude($root);
    assert_equal('dormant', process_of($m, $name), 'precondition: dormant');
    [$reply, $took] = held_send($m, $name, 'HOOKDELAY=5000 HOOKBLOCK stale');
    assert_equal(false, $reply['ok'] ?? null, 'the send is refused');
    assert_true(str_starts_with((string)($reply['message'] ?? ''), MS_HELD), 'with "Prompt not sent: " (got ' . json_encode($reply['message'] ?? null) . ')');
    assert_between(4.8, 9.0, $took, 'answered when the hook answered');
    assert_true((bool)wait_until(static fn (): bool => status_is($name, 'idle')), 'the session is idle');
});

inbox_group('fresh process: a refusal 11 s late is still reported', static function () use ($root, $m): void {
    $name = ms_claude($root);
    [$reply, $took] = held_send($m, $name, 'HOOKDELAY=11000 HOOKBLOCK very stale');
    assert_equal(false, $reply['ok'] ?? null, 'the send is refused');
    assert_true(str_starts_with((string)($reply['message'] ?? ''), MS_HELD), 'with "Prompt not sent: "');
    assert_between(10.8, 15.0, $took, 'answered when the hook answered');
});

inbox_group('fresh process: an accepted prompt is not delayed', static function () use ($root, $m): void {
    [$reply, $took] = held_send($m, ms_claude($root), 'plain prompt');
    assert_equal(true, $reply['ok'] ?? null, 'accepted');
    assert_between(0.0, 5.0, $took, 'a quick hook: answered at once');

    [$reply, $took] = held_send($m, ms_claude($root), 'HOOKDELAY=4000 slow but passing');
    assert_equal(true, $reply['ok'] ?? null, 'a slow passing hook: accepted');
    assert_between(3.8, 8.0, $took, 'a slow passing hook: answered right after it, neither at 3 s nor at 15 s');
});

inbox_group('accepted prompt, silent model: answered right after the hooks', static function () use ($root, $m): void {
    $name = ms_claude($root);
    [$reply, $took] = held_send($m, $name, 'HOLD silent turn');
    assert_equal(true, $reply['ok'] ?? null, 'fresh process: accepted');
    assert_between(0.0, 5.0, $took, 'fresh process: not held for the 15 s');
    assert_true(status_is($name, 'working'), 'the turn is still running');
    call($m, 'sessioneer/stop', ['session' => $name]);

    $name = ms_claude($root);
    [$reply, $took] = held_send($m, $name, 'HOOKDELAY=4000 HOLD slow hook then silence');
    assert_equal(true, $reply['ok'] ?? null, 'fresh process, slow hook: accepted');
    assert_between(3.8, 6.5, $took, 'fresh process: answered when the hook passed');
    call($m, 'sessioneer/stop', ['session' => $name]);

    $name = ms_running($root, $m);
    [$reply, $took] = held_send($m, $name, 'HOLD silent turn');
    assert_equal(true, $reply['ok'] ?? null, 'running process: accepted');
    assert_between(0.0, 2.0, $took, 'running process: not held for the 3 s');
    call($m, 'sessioneer/stop', ['session' => $name]);

    $name = ms_running($root, $m);
    [$reply, $took] = held_send($m, $name, 'HOOKDELAY=1000 HOLD slow hook then silence');
    assert_equal(true, $reply['ok'] ?? null, 'running process, slow hook: accepted');
    assert_between(0.9, 2.4, $took, 'running process: answered when the hook passed');
    call($m, 'sessioneer/stop', ['session' => $name]);
});

inbox_group('two hooks: the first passing does not hide the second refusing', static function () use ($root, $m): void {
    [$reply, $took] = held_send($m, ms_claude($root), 'HOOKPAIR HOOKDELAY=5000 HOOKBLOCK second hook refuses');
    assert_equal(false, $reply['ok'] ?? null, 'fresh process: refused');
    assert_true(str_starts_with((string)($reply['message'] ?? ''), MS_HELD), 'with "Prompt not sent: "');
    assert_between(4.8, 9.0, $took, 'when the second hook answered');

    [$reply, $took] = held_send($m, ms_running($root, $m), 'HOOKPAIR HOOKDELAY=1500 HOOKBLOCK second hook refuses');
    assert_equal(false, $reply['ok'] ?? null, 'running process: refused');
    assert_between(1.4, 2.9, $took, 'when the second hook answered');
});

inbox_group('fresh process: a hook that has not answered, the wait ends at about 15 s', static function () use ($root, $m): void {
    $name = ms_claude($root);
    [$reply, $took] = held_send($m, $name, 'HOOKDELAY=20000 hung hook');
    assert_equal(true, $reply['ok'] ?? null, 'no answer in time means accepted');
    assert_between(13.0, 18.0, $took, 'after about 15 s');
    call($m, 'sessioneer/stop', ['session' => $name]);
});

inbox_group('running process: the wait for an unanswered hook stays 3 s', static function () use ($root, $m): void {
    $name = ms_running($root, $m);
    [$reply, $took] = held_send($m, $name, 'HOOKDELAY=7000 slow hook');
    assert_equal(true, $reply['ok'] ?? null, 'no answer in time means accepted');
    assert_between(2.5, 5.5, $took, 'after about 3 s');
    call($m, 'sessioneer/stop', ['session' => $name]);

    $name = ms_claude($root);
    held_send($m, $name, 'first turn starts the process');
    ms_wait_process($m, $name, 'idle');
    [$reply, $took] = held_send($m, $name, 'HOOKDELAY=7000 HOOKBLOCK late on a warm process');
    assert_equal(true, $reply['ok'] ?? null, 'a second send to the same process does not get the long wait');
    assert_between(2.5, 5.5, $took, 'answered after about 3 s');
    assert_true((bool)wait_until(static fn (): bool => str_starts_with((string)(SessionStatusStore::read_status($name)['last_turn_error'] ?? ''), MS_HELD)), 'the late refusal still shows as the session\'s error');
});

inbox_group('a 3 s waiter behind a 15 s waiter expires at its own deadline', static function () use ($root, $m): void {
    $name = ms_claude($root);
    $start = microtime(true);
    $first = stream_socket_client('unix://' . $m['sock'], $errno, $error, 2.0);
    fwrite($first, json_encode(['method' => 'sessioneer/sendInput', 'params' => ['session' => $name, 'content' => 'HOOKDELAY=20000 ZZCOLDFIRST', 'await_hooks' => true]]) . "\n");
    assert_true((bool)wait_until(static fn (): bool => user_lines($m, 'ZZCOLDFIRST') !== []), 'precondition: the first prompt reached the process');

    [$reply, $took] = held_send($m, $name, 'second while the first waits');
    assert_equal(true, $reply['ok'] ?? null, 'the second send is accepted');
    assert_between(2.5, 5.5, $took, 'about 3 s after it was sent, not when the first expires');

    stream_set_timeout($first, 25);
    $firstReply = json_decode((string)fgets($first), true);
    assert_equal(true, $firstReply['ok'] ?? null, 'the first send is accepted');
    assert_between(13.0, 18.0, microtime(true) - $start, 'the first keeps its own 15 s');
    fclose($first);
    call($m, 'sessioneer/stop', ['session' => $name]);
});

inbox_group('bulk_send: a dormant session whose hook refuses late is detected and resent', static function () use ($root, $m): void {
    $name = ms_claude($root);
    [$reply, $took] = timed(static fn (): array => ms_send($name, 'ZZLATE HOOKDELAY=5000 HOOKONCE note'));
    ms_outcome($reply, 'sent', null, true, 'late refusal, then accepted');
    assert_contains('Idle 935 min', (string)($reply['first_refusal'] ?? ''), 'first_refusal carries the hook\'s reason');
    assert_equal(2, count(ms_sends($root, $name)), 'two attempts');
    assert_true($took >= 4.8, sprintf('the call waited for the late hook (took %.1f s)', $took));
});

inbox_group('bulk_send: a silent model does not hold the call', static function () use ($root): void {
    $name = ms_claude($root);
    [$reply, $took] = timed(static fn (): array => ms_send($name, 'HOLD silent resume'));
    ms_outcome($reply, 'sent', null, false, 'silent turn on a resumed session');
    assert_between(0.0, 5.0, $took, 'answered after the hooks');
    dispatch_action(['action' => 'kill', 'session' => $name]);
});

inbox_group('bulk_send: the host waits out the 15 s hold of a dormant resume', static function () use ($root): void {
    $name = ms_claude($root);
    [$reply, $took] = timed(static fn (): array => ms_send($name, 'HOOKDELAY=20000 hung hook on resume'));
    ms_outcome($reply, 'sent', null, false, 'unanswered hook on a resumed session');
    assert_between(13.0, 19.0, $took, 'after about 15 s');
    dispatch_action(['action' => 'kill', 'session' => $name]);
});

// Its own manager: the guard blocks every later spawn of the one it trips in.
inbox_group('an API-key credential reported after the hooks is not answered as sent', static function () use ($root): void {
    $guard = start_manager($root, 'guard');
    [$reply] = held_send($guard, ms_claude($root), 'APIKEY please');
    assert_equal(false, $reply['ok'] ?? null, 'the send is not reported as delivered');
});

test_exit();
