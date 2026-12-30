<?php

declare(strict_types=1);

/**
 * Phase 4 (away, back and digest), PushDeliveryService::check_and_send_alerts() (the needs-you and problem pass, Contract 11.1) and
 * check_and_send_pushes() (the finish push only) with the notification levels of Contract 3, against an isolated database and a local stand-in push service (tests/fixtures/push_endpoint_stub.php,
 * one request per push, never a real push service). Rows are annotated `list` rows (inbox_ui_row()) and `now` is
 * injected. Written before the implementation, from the Contract only. Intent notes per group:
 *  - first run: the first alert tick on a never-written alert table stores every current wait and problem as sent and
 *    sends nothing;
 *  - needs-you rule: a new prompt waits for the present grace, pushes at once while away (AwayStore; the record counts
 *    whatever its return time says), is stored as sent when it is pushed or when its level is digest (so a later switch
 *    to now announces nothing old), never pushes twice for the same key, pushes again after the session left needs_you;
 *  - status-line waits count, not only pending prompts;
 *  - finished level: a long working-to-idle push only when PUSH_LEVEL_FINISHED is now (default digest), never for a row
 *    that is waiting on you, and not below PUSH_MIN_WORKING_SECONDS_FOR_FINISH_NOTIFY;
 *  - problem level: a problem push only at PUSH_LEVEL_PROBLEM=now, once per error text, again after the session left
 *    the problem bucket; a problem row gets no finish push;
 *  - needs_you level digest: nothing is pushed;
 *  - an unknown level value means the default;
 *  - no subscriptions: the bookkeeping (alerts, notified) is the same, no request is made.
 *  - failed send (Contract 20): with subscriptions, an item none of whose sends was accepted or reported expired keeps its
 *    prior alert (none, here) so the next tick retries; after 3 failed attempts for the same (session, key) it is stored as
 *    sent; one accepted send, or an expired endpoint, settles it at once. The failing endpoint is the stand-in's /fail (500).
 * Assumptions where the Contract is silent: the rows handed in are annotated (the timer annotates them); the alert pass
 * returns `notified` as the number of sessions a push was made for, independent of subscriptions; the sessions it pushed
 * for are read from the alert table (entries that are new or changed) and the stand-in's request count; the finish pass
 * keeps returning the list of session names.
 */

require __DIR__ . '/lib/session_state.php';
require __DIR__ . '/lib/away.php';

state_env('push-levels');
putenv('PUSH_TIMER_UNIT_NAME=sessioneer-test-fake-push-timer-' . bin2hex(random_bytes(4)) . '.timer');
putenv('PUSH_MIN_WORKING_SECONDS_FOR_FINISH_NOTIFY=60');

foreach (['PUSH_LEVEL_NEEDS_YOU', 'PUSH_LEVEL_FINISHED', 'PUSH_LEVEL_PROBLEM', 'PUSH_PRESENT_GRACE_SECONDS'] as $key) {
    putenv($key);
}

use HostAgent\Services\PushDeliveryService;
use HostAgent\Stores\AwayStore;
use HostAgent\Stores\PushAlertStore;
use HostAgent\Stores\PushSessionStateStore;
use HostAgent\Stores\PushSubscriptionStore;

$vapid = Minishlink\WebPush\VAPID::createVapidKeys();
putenv('VAPID_PUBLIC_KEY=' . $vapid['publicKey']);
putenv('VAPID_PRIVATE_KEY=' . $vapid['privateKey']);

$ec = openssl_pkey_get_details(openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]));
$b64url = static fn (string $d): string => rtrim(strtr(base64_encode($d), '+/', '-_'), '=');
$stubLog = sys_get_temp_dir() . '/sessioneer-test-push-levels-' . bin2hex(random_bytes(4)) . '.log';
$reserve = stream_socket_server('tcp://127.0.0.1:0');
$addr = (string)stream_socket_get_name($reserve, false);
fclose($reserve);
$port = (int)substr($addr, strrpos($addr, ':') + 1);
$stub = proc_open(['php', '-S', "127.0.0.1:{$port}", __DIR__ . '/fixtures/push_endpoint_stub.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $stubPipes, null, ['SESSIONEER_STUB_LOG' => $stubLog, 'PATH' => getenv('PATH') ?: '/usr/bin:/bin']);
register_shutdown_function(static function () use ($stub, $stubLog): void {
    proc_terminate($stub);
    proc_close($stub);
    @unlink($stubLog);
});

for ($i = 0; $i < 40; $i++) {
    usleep(100000);
    $probe = @fsockopen('127.0.0.1', $port);

    if ($probe !== false) {
        fclose($probe);
        break;
    }
}

$subscription = ['endpoint' => "http://127.0.0.1:{$port}/ok", 'keys' => ['p256dh' => $b64url("\x04" . str_pad($ec['ec']['x'], 32, "\0", STR_PAD_LEFT) . str_pad($ec['ec']['y'], 32, "\0", STR_PAD_LEFT)), 'auth' => $b64url(random_bytes(16))]];
PushSubscriptionStore::add_push_subscription($subscription);

const PL_T = 1_800_000_000;

/** How many pushes the stand-in service has received so far. */
function pl_requests(): int
{
    global $stubLog;

    return count(array_filter(explode("\n", (string)@file_get_contents($stubLog))));
}

/** The finish pass. @param list<array<string, mixed>> $rows @return array{ok: bool, notified: list<string>, pruned: int} */
function pl_tick(array $rows, int $now): array
{
    return PushDeliveryService::check_and_send_pushes($rows, $now);
}

/** The raw result of the last pl_atick() plus the requests it caused. @return array<string, mixed> */
function pl_last(?array $set = null): array
{
    static $last = [];

    return $set === null ? $last : ($last = $set);
}

/**
 * The alert pass. Returns the sorted names whose stored alert is new or changed in this tick. Unless $stored, it also
 * checks that this is exactly the set that was pushed (an int `notified` equal to its size).
 *
 * @param list<array<string, mixed>> $rows
 * @return list<string>
 */
function pl_atick(array $rows, int $now, bool $stored = false): array
{
    $before = PushAlertStore::read();
    $requests = pl_requests();
    $result = PushDeliveryService::check_and_send_alerts($rows, $now);
    $after = PushAlertStore::read();
    $changed = [];

    foreach ($after as $name => $entry) {
        if (($before[$name] ?? null) !== $entry) {
            $changed[] = (string)$name;
        }
    }

    sort($changed);
    pl_last($result + ['requests' => pl_requests() - $requests]);

    if (!$stored) {
        assert_equal([true, true, count($changed)], [$result['ok'] ?? null, is_int($result['notified'] ?? null), $result['notified'] ?? null], 'the alert pass returns ok and an int notified that equals the alerts it stored: ' . json_encode($changed));
    }

    return $changed;
}

inbox_group('start: a fresh alert table, no request yet, one subscription pointing at the local stand-in', static function (): void {
    assert_true(PushAlertStore::seeded() === false && pl_requests() === 0, 'a fresh alert table and no request yet');
    assert_equal(1, count(PushSubscriptionStore::read_push_subscriptions()), 'one subscription');
});

inbox_group('first run: current waits and problems are stored as sent and nothing is pushed', static function (): void {
    putenv('PUSH_LEVEL_PROBLEM=now');
    $rows = [
        inbox_ui_row('old-prompt', 'needs_prompt', ['since' => PL_T - 9000]),
        inbox_ui_row('old-status', 'needs_decide', ['since' => PL_T - 8000]),
        inbox_ui_row('old-problem', 'problem', ['last_turn_error' => 'Crashed: out of memory']),
        inbox_ui_row('quiet', 'idle'),
    ];
    $stored = pl_atick($rows, PL_T, true);
    assert_equal([true, 0], [pl_last()['ok'] ?? null, pl_last()['notified'] ?? null], 'the first tick notifies nobody, even for waits of hours and a problem at level now');
    assert_equal(0, pl_requests(), 'and no request reaches the push service');
    assert_equal(['old-problem', 'old-prompt', 'old-status'], $stored, 'the waits and the problem are stored as sent');
    $alerts = PushAlertStore::read();
    assert_equal(['key' => 'r:req-old-prompt', 'sent_at' => PL_T], $alerts['old-prompt'] ?? null, 'the prompt with its wait key and the tick time');
    assert_true(str_starts_with($alerts['old-status']['key'] ?? '', 's:'), 'the status-line wait with an "s:" key');
    assert_equal(true, PushAlertStore::seeded(), 'the table counts as written now');
    assert_equal([], pl_atick($rows, PL_T + 10), 'the second tick: the old waits and the problem stay silent');
    assert_equal(0, pl_requests(), 'with no request either');
    putenv('PUSH_LEVEL_PROBLEM');
});

inbox_group('needs-you rule while present: the grace, then one push', static function (): void {
    $prompt = static fn (int $since): array => [inbox_ui_row('fresh', 'needs_prompt', ['since' => $since]), inbox_ui_row('old-prompt', 'needs_prompt', ['since' => PL_T - 9000])];
    assert_equal([], pl_atick($prompt(PL_T + 20), PL_T + 20), 'a new prompt that has waited 0 s: not yet');
    assert_equal(0, pl_requests(), 'no request');
    assert_true(!isset(PushAlertStore::read()['fresh']), 'and no alert is stored for it');
    assert_equal([], pl_atick($prompt(PL_T + 20), PL_T + 20 + 119), '119 s: still not');
    assert_equal(['fresh'], pl_atick($prompt(PL_T + 20), PL_T + 20 + 120), 'at 120 s (the default grace) it is pushed');
    assert_equal([1, 1], [pl_last()['notified'] ?? null, pl_requests()], 'one request reaches the push service');
    assert_equal(['key' => 'r:req-fresh', 'sent_at' => PL_T + 140], PushAlertStore::read()['fresh'] ?? null, 'and the alert is stored with the tick time');
    assert_equal([], pl_atick($prompt(PL_T + 20), PL_T + 400), 'later ticks, same prompt: no second push');
    assert_equal(1, pl_requests(), 'still one request');
});

inbox_group('needs-you rule while away: at once, and a status-line wait counts', static function (): void {
    AwayStore::set(null, 'out', [], PL_T + 500);
    $rows = [
        inbox_ui_row('old-prompt', 'needs_prompt', ['since' => PL_T - 9000]),
        inbox_ui_row('fresh', 'needs_prompt', ['since' => PL_T - 9000]),
        inbox_ui_row('away-prompt', 'needs_prompt', ['since' => PL_T + 600]),
        inbox_ui_row('away-status', 'needs_decide', ['since' => PL_T + 600]),
    ];
    $before = pl_requests();
    assert_equal(['away-prompt', 'away-status'], pl_atick($rows, PL_T + 600), 'away: a new prompt and a new status-line wait push at once; older alerts do not repeat');
    assert_equal($before + 2, pl_requests(), 'two requests');
    assert_true(str_starts_with(PushAlertStore::read()['away-status']['key'] ?? '', 's:'), 'the status-line alert has an "s:" key');
    assert_equal([], pl_atick($rows, PL_T + 700), 'the next tick: nothing again');
    AwayStore::clear(PL_T + 800);
    $rows[] = inbox_ui_row('after-back', 'needs_prompt', ['since' => PL_T + 900]);
    assert_equal([], pl_atick($rows, PL_T + 900), 'after Back the grace applies again: a new prompt waits');
    assert_equal(['after-back'], pl_atick($rows, PL_T + 1020), 'and pushes after the grace');
});

inbox_group('away counts while the record exists, whatever its return time says (Contract 11.4)', static function (): void {
    $t = PL_T + 1500;
    AwayStore::set($t - 100, null, [], $t - 600);
    $rows = [inbox_ui_row('late-back', 'needs_prompt', ['since' => $t]), inbox_ui_row('old-prompt', 'needs_prompt', ['since' => PL_T - 9000])];
    $before = pl_requests();
    assert_equal(['late-back'], pl_atick($rows, $t), 'the return time passed 100 s ago, nobody pressed Back: a new wait still pushes at once, with no grace');
    assert_equal($before + 1, pl_requests(), 'with one request');
    AwayStore::clear($t + 10);
    assert_equal([], pl_atick($rows, $t + 20), 'after Back nothing old repeats');
});

inbox_group('the grace is configurable', static function (): void {
    putenv('PUSH_PRESENT_GRACE_SECONDS=600');
    $row = [inbox_ui_row('slow', 'needs_prompt', ['since' => PL_T + 2000])];
    assert_equal([], pl_atick($row, PL_T + 2000 + 599), 'a grace of 600: 599 s is too early');
    assert_equal(['slow'], pl_atick($row, PL_T + 2000 + 600), 'and 600 s pushes');
    putenv('PUSH_PRESENT_GRACE_SECONDS=0');
    assert_equal(['instant'], pl_atick([inbox_ui_row('slow', 'needs_prompt', ['since' => PL_T + 2000]), inbox_ui_row('instant', 'needs_prompt', ['since' => PL_T + 3000])], PL_T + 3000), 'a grace of 0 pushes a brand-new prompt');
    putenv('PUSH_PRESENT_GRACE_SECONDS');
});

inbox_group('leaving needs_you clears the alert; the same prompt pushes again after a return', static function (): void {
    $answered = [inbox_ui_row('fresh', 'idle'), inbox_ui_row('old-prompt', 'needs_prompt', ['since' => PL_T - 9000])];
    pl_atick($answered, PL_T + 5000);
    $alerts = PushAlertStore::read();
    assert_true(!isset($alerts['fresh']) && !isset($alerts['slow']) && !isset($alerts['instant']), 'sessions that left needs_you or the list lose their alerts');
    assert_true(isset($alerts['old-prompt']), 'the one that is still waiting keeps its alert');
    $before = pl_requests();
    $back = [inbox_ui_row('fresh', 'needs_prompt', ['since' => PL_T - 500]), inbox_ui_row('old-prompt', 'needs_prompt', ['since' => PL_T - 9000])];
    assert_equal(['fresh'], pl_atick($back, PL_T + 5100), 'the same prompt (same request id) coming back after it was answered pushes again');
    assert_equal($before + 1, pl_requests(), 'with one request');
});

inbox_group('finished level: digest by default, a push at now, never for a waiting row', static function (): void {
    $t = PL_T + 10000;
    $done = static fn (string $name): array => inbox_ui_row($name, 'idle', ['last_message' => ['role' => 'assistant', 'blocks' => [['kind' => 'text', 'text' => 'Done - all tests pass.']], 'line' => 3]]);
    $run = static fn (string $name): array => inbox_ui_row($name, 'running');
    pl_tick([$run('long-1'), $run('long-2')], $t);
    $before = pl_requests();
    $r = pl_tick([$done('long-1'), $run('long-2')], $t + 90);
    assert_equal([], $r['notified'] ?? null, 'default level (digest): a session that worked 90 s and finished is not pushed');
    assert_equal($before, pl_requests(), 'no request');
    putenv('PUSH_LEVEL_FINISHED=now');
    $r = pl_tick([$done('long-1'), $run('long-2')], $t + 100);
    assert_equal([], $r['notified'] ?? null, 'at level now, the earlier finish of long-1 is not announced late');
    pl_tick([$run('w-a')], $t + 200);
    pl_tick([$run('w-a'), $run('w-d')], $t + 285);
    $r = pl_tick([$done('w-a'), $run('w-d')], $t + 290);
    assert_equal(['w-a'], $r['notified'] ?? null, 'level now: working 90 s then idle is pushed');
    assert_equal($before + 1, pl_requests(), 'with one request');
    $r = pl_tick([$done('w-a'), $done('w-d')], $t + 295);
    assert_equal([], $r['notified'] ?? null, 'working only 10 s (below PUSH_MIN_WORKING_SECONDS_FOR_FINISH_NOTIFY) is not pushed');
    assert_equal([], pl_tick([$done('w-a'), $done('w-d')], $t + 330)['notified'] ?? null, 'nothing repeats');
    pl_tick([$done('w-a'), $done('w-d'), $run('w-c')], $t + 340);
    $waiting = inbox_ui_row('w-c', 'needs_decide', ['since' => $t + 400]);
    $r = pl_tick([$done('w-a'), $done('w-d'), $waiting], $t + 400);
    assert_equal([], $r['notified'] ?? null, 'a session that stops working with a status-line wait on you is not a finished push');
    assert_equal([], pl_atick([$done('w-a'), $done('w-d'), $waiting], $t + 400), 'and the needs-you rule still waits out the grace');
    assert_equal(['w-c'], pl_atick([$done('w-a'), $done('w-d'), $waiting], $t + 520), 'it is a needs-you push after the grace, from the alert pass');
    assert_equal([], pl_tick([$done('w-a'), $done('w-d'), $waiting], $t + 530)['notified'] ?? null, 'and the finish pass never repeats it');
    putenv('PUSH_LEVEL_FINISHED');
});

inbox_group('the finish pass does not push needs-you alerts or problems, and the alert pass does not push a finish', static function (): void {
    $t = PL_T + 12000;
    putenv('PUSH_LEVEL_FINISHED=now');
    putenv('PUSH_LEVEL_NEEDS_YOU=now');
    pl_atick([inbox_ui_row('split-1', 'idle')], $t - 10);
    $before = pl_requests();
    $r = pl_tick([inbox_ui_row('split-1', 'needs_prompt', ['since' => $t - 9000])], $t);
    assert_equal([], $r['notified'] ?? null, 'a long-waiting prompt handed to the finish pass only: no push from it');
    assert_equal($before, pl_requests(), 'no request');
    pl_tick([inbox_ui_row('split-2', 'running')], $t + 100);
    $done = inbox_ui_row('split-2', 'idle', ['last_message' => ['role' => 'assistant', 'blocks' => [['kind' => 'text', 'text' => 'Done.']], 'line' => 3]]);
    assert_equal([], pl_atick([$done], $t + 200), 'a finish handed to the alert pass: no push from it');
    assert_equal($before, pl_requests(), 'still no request');
    putenv('PUSH_LEVEL_FINISHED');
    putenv('PUSH_LEVEL_NEEDS_YOU');
});

inbox_group('an unknown level value means the default', static function (): void {
    putenv('PUSH_LEVEL_FINISHED=banana');
    $t = PL_T + 20000;
    pl_tick([inbox_ui_row('u-1', 'running')], $t);
    $r = pl_tick([inbox_ui_row('u-1', 'idle', ['last_message' => ['role' => 'assistant', 'blocks' => [['kind' => 'text', 'text' => 'ok']], 'line' => 1]])], $t + 120);
    assert_equal([], $r['notified'] ?? null, 'PUSH_LEVEL_FINISHED=banana behaves as the default, digest');
    putenv('PUSH_LEVEL_FINISHED');
});

inbox_group('problem level: digest by default, a push at now, once per error', static function (): void {
    $t = PL_T + 30000;
    $problem = static fn (string $error = 'Prompt not sent: held by a hook'): array => inbox_ui_row('prob-1', 'problem', ['last_turn_error' => $error, 'since' => $t]);
    pl_atick([inbox_ui_row('prob-1', 'idle')], $t - 10);
    $before = pl_requests();
    assert_equal(['prob-1'], pl_atick([$problem()], $t, true), 'default level (digest): a session entering the problem bucket is stored as sent');
    assert_equal([0, $before], [pl_last()['notified'] ?? null, pl_requests()], 'but not pushed');
    putenv('PUSH_LEVEL_PROBLEM=now');
    assert_equal([], pl_atick([$problem()], $t + 1), 'switching to now does not announce the stored problem late');
    pl_atick([inbox_ui_row('prob-2', 'idle')], $t + 5);
    assert_equal(['prob-2'], pl_atick([inbox_ui_row('prob-2', 'problem', ['last_turn_error' => 'Crashed: out of memory'])], $t + 10), 'level now: a session that stops with an error is pushed');
    assert_equal($before + 1, pl_requests(), 'with one request');
    $same = [inbox_ui_row('prob-2', 'problem', ['last_turn_error' => 'Crashed: out of memory'])];
    assert_equal([], pl_atick($same, $t + 20), 'the same error on the next tick: no repeat');
    $other = [inbox_ui_row('prob-2', 'problem', ['last_turn_error' => 'A second, different failure'])];
    assert_equal(['prob-2'], pl_atick($other, $t + 30), 'a new error text is pushed again');
    $quota = [inbox_ui_row('prob-3', 'problem', ['last_turn_error' => null, 'quota_exhausted' => true])];
    assert_equal(['prob-3'], pl_atick($quota, $t + 40), 'quota_exhausted turning true is a problem push');
    assert_equal([], pl_atick($quota, $t + 50), 'once');
    putenv('PUSH_LEVEL_PROBLEM');
});

inbox_group('a problem clears when the row leaves the problem bucket; the same error text later is a new event (Contract 11.5)', static function (): void {
    $t = PL_T + 31000;
    putenv('PUSH_LEVEL_PROBLEM=now');
    $failing = [inbox_ui_row('prob-4', 'problem', ['last_turn_error' => 'Crashed: out of memory'])];
    pl_atick([inbox_ui_row('prob-4', 'idle')], $t - 10);
    assert_equal(['prob-4'], pl_atick($failing, $t), 'the first failure is pushed');
    pl_atick([inbox_ui_row('prob-4', 'running')], $t + 10);
    assert_true(!isset(PushAlertStore::read()['prob-4']), 'the row went back to running: its problem alert is cleared');
    $before = pl_requests();
    assert_equal(['prob-4'], pl_atick($failing, $t + 20), 'the same error text on a later turn is pushed again');
    assert_equal($before + 1, pl_requests(), 'with one request');
    pl_atick([], $t + 30);
    assert_true(!isset(PushAlertStore::read()['prob-4']), 'a row that left the list loses its alert as well');
    putenv('PUSH_LEVEL_PROBLEM');
});

inbox_group('a row in the problem bucket gets no finish push, even with both levels at now (Contract 11.5)', static function (): void {
    $t = PL_T + 32000;
    putenv('PUSH_LEVEL_PROBLEM=now');
    putenv('PUSH_LEVEL_FINISHED=now');
    pl_atick([inbox_ui_row('fp-1', 'running')], $t);
    pl_tick([inbox_ui_row('fp-1', 'running')], $t);
    $before = pl_requests();
    $failed = [inbox_ui_row('fp-1', 'problem', ['last_turn_error' => 'Crashed: out of memory', 'last_message' => ['role' => 'assistant', 'blocks' => [['kind' => 'text', 'text' => 'I got partway.']], 'line' => 3]])];
    assert_equal([], pl_tick($failed, $t + 120)['notified'] ?? null, 'a session that worked 120 s and stopped with an error: the finish pass says nothing');
    assert_equal(['fp-1'], pl_atick($failed, $t + 120), 'the alert pass pushes the problem');
    assert_equal($before + 1, pl_requests(), 'one push in all');
    putenv('PUSH_LEVEL_PROBLEM');
    putenv('PUSH_LEVEL_FINISHED');
});

inbox_group('needs_you level digest: stored as sent, nothing is pushed, and a later switch to now announces nothing old (Contract 11.6)', static function (): void {
    putenv('PUSH_LEVEL_NEEDS_YOU=digest');
    $t = PL_T + 40000;
    $before = pl_requests();
    $rows = [inbox_ui_row('dg-1', 'needs_prompt', ['since' => $t - 9000]), inbox_ui_row('dg-2', 'needs_decide', ['since' => $t - 9000])];
    assert_equal(['dg-1', 'dg-2'], pl_atick($rows, $t, true), 'present: both waits are stored as sent');
    assert_equal(0, pl_last()['notified'] ?? null, 'with notified 0');
    AwayStore::set(null, null, [], $t);
    assert_equal([], pl_atick($rows, $t + 10), 'away: no push either');
    AwayStore::clear($t + 20);
    assert_equal($before, pl_requests(), 'no request reached the push service');
    putenv('PUSH_LEVEL_NEEDS_YOU=banana');
    assert_equal([], pl_atick($rows, $t + 30), 'an unknown value is the default (now), and the waits already stored are not pushed late');
    assert_equal($before, pl_requests(), 'still no request');
    $rows[] = inbox_ui_row('dg-3', 'needs_prompt', ['since' => $t + 40]);
    assert_equal(['dg-3'], pl_atick($rows, $t + 40 + 120), 'a new wait after the switch is pushed after the grace');
    putenv('PUSH_LEVEL_NEEDS_YOU');
});

inbox_group('a failed send is retried on the next ticks and stored as sent after 3 failed attempts per (session, key) (Contract 20)', static function () use ($subscription, $port): void {
    $failing = ['endpoint' => "http://127.0.0.1:{$port}/fail", 'keys' => $subscription['keys']];
    PushSubscriptionStore::remove_push_subscription($subscription['endpoint']);
    PushSubscriptionStore::add_push_subscription($failing);
    $t = PL_T + 60000;
    $a = static fn (string $request = 'req-fs-a'): array => inbox_ui_row('fs-a', 'needs_prompt', ['since' => $t - 900, 'prompt_request_id' => $request]);
    $b = inbox_ui_row('fs-b', 'needs_prompt', ['since' => $t - 900]);
    $before = pl_requests();
    pl_atick([$a()], $t, true);
    assert_equal($before + 1, pl_requests(), 'attempt 1 of fs-a: one request, answered 500 (not an expiry)');
    assert_true(!isset(PushAlertStore::read()['fs-a']), 'the send failed: no alert is stored, so the next tick retries');
    pl_atick([$a(), $b], $t + 10, true);
    assert_equal($before + 3, pl_requests(), 'tick 2 retries fs-a (attempt 2) and tries the new fs-b (its attempt 1): two requests');
    assert_true(!isset(PushAlertStore::read()['fs-a']) && !isset(PushAlertStore::read()['fs-b']), 'still nothing is stored for either');
    pl_atick([$a(), $b], $t + 20, true);
    assert_equal($before + 5, pl_requests(), 'tick 3: fs-a attempt 3 and fs-b attempt 2');
    assert_equal('r:req-fs-a', PushAlertStore::read()['fs-a']['key'] ?? null, 'after 3 failed attempts fs-a is stored as sent, so it stops being retried');
    assert_true(!isset(PushAlertStore::read()['fs-b']), 'fs-b has failed twice only: attempts are counted per session, not per tick');
    pl_atick([$a(), $b], $t + 30, true);
    assert_equal($before + 6, pl_requests(), 'tick 4: only fs-b is tried (attempt 3), fs-a is not');
    assert_equal('r:req-fs-b', PushAlertStore::read()['fs-b']['key'] ?? null, 'and fs-b is stored as sent now');
    pl_atick([$a(), $b], $t + 40, true);
    assert_equal($before + 6, pl_requests(), 'tick 5: nothing is sent any more');
    $status = \HostAgent\Stores\GlobalStateStore::read(PushDeliveryService::push_check_status_key()) ?? [];
    assert_true(($status['failed'] ?? 0) >= 1, 'the delivery status of the last tick that sent shows the failure (the health box): ' . json_encode($status));

    pl_atick([inbox_ui_row('fs-c', 'needs_prompt', ['since' => $t + 100 - 900, 'prompt_request_id' => 'req-fs-c1'])], $t + 100, true);
    pl_atick([inbox_ui_row('fs-c', 'needs_prompt', ['since' => $t + 110 - 900, 'prompt_request_id' => 'req-fs-c1'])], $t + 110, true);
    $mid = pl_requests();
    pl_atick([inbox_ui_row('fs-c', 'needs_prompt', ['since' => $t + 120 - 900, 'prompt_request_id' => 'req-fs-c2'])], $t + 120, true);
    assert_equal($mid + 1, pl_requests(), 'a new prompt of the same session is a new key: sent (attempt 1 of the new key) although the old key failed twice');
    assert_true(!isset(PushAlertStore::read()['fs-c']), 'and the two earlier failures do not count towards it: nothing is stored yet');
    pl_atick([inbox_ui_row('fs-c', 'needs_prompt', ['since' => $t + 130 - 900, 'prompt_request_id' => 'req-fs-c2'])], $t + 130, true);
    assert_true(!isset(PushAlertStore::read()['fs-c']), 'attempt 2 of the new key: still not stored');
    pl_atick([inbox_ui_row('fs-c', 'needs_prompt', ['since' => $t + 140 - 900, 'prompt_request_id' => 'req-fs-c2'])], $t + 140, true);
    assert_equal('r:req-fs-c2', PushAlertStore::read()['fs-c']['key'] ?? null, 'attempt 3 of the new key stores it');

    PushSubscriptionStore::remove_push_subscription($failing['endpoint']);
    PushSubscriptionStore::add_push_subscription($subscription);
});

inbox_group('one ok result stores the alert at once; an expired endpoint counts as handled (Contract 20)', static function () use ($subscription, $port): void {
    $failing = ['endpoint' => "http://127.0.0.1:{$port}/fail", 'keys' => $subscription['keys']];
    $gone = ['endpoint' => "http://127.0.0.1:{$port}/gone", 'keys' => $subscription['keys']];
    $t = PL_T + 70000;
    PushSubscriptionStore::add_push_subscription($failing);
    $before = pl_requests();
    pl_atick([inbox_ui_row('ok-1', 'needs_prompt', ['since' => $t - 900])], $t, true);
    assert_equal($before + 2, pl_requests(), 'two subscriptions, two requests (one fails, one is accepted)');
    assert_equal('r:req-ok-1', PushAlertStore::read()['ok-1']['key'] ?? null, 'one accepted send is enough: stored on the first attempt');
    PushSubscriptionStore::remove_push_subscription($failing['endpoint']);
    PushSubscriptionStore::remove_push_subscription($subscription['endpoint']);
    PushSubscriptionStore::add_push_subscription($gone);
    pl_atick([inbox_ui_row('ok-2', 'needs_prompt', ['since' => $t + 10 - 900])], $t + 10, true);
    assert_equal(1, pl_last()['pruned'] ?? null, 'the expired endpoint is pruned');
    assert_equal('r:req-ok-2', PushAlertStore::read()['ok-2']['key'] ?? null, 'an expired result is a handled one: stored on the first attempt');
    assert_equal([], PushSubscriptionStore::read_push_subscriptions(), 'and no subscription is left');
    PushSubscriptionStore::add_push_subscription($subscription);
});

inbox_group('needs buckets: run, review and decide push under the one needs_you level; a bucket change or a prompt pushes again; leaving all four clears', static function (): void {
    $t = PL_T + 45000;
    $wait = static fn (string $bucket, string $phrase, int $since): array => inbox_ui_row('nb-1', $bucket, ['since' => $since, 'record' => ['state' => ['value' => "Waiting on Andres {$phrase}: the migration", 'at' => $since]]]);
    $before = pl_requests();
    assert_equal(['nb-1'], pl_atick([$wait('needs_run', 'to run', $t - 900)], $t), 'a run wait past the grace is pushed');
    assert_equal($before + 1, pl_requests(), 'with one request');
    assert_equal([], pl_atick([$wait('needs_run', 'to run', $t - 900)], $t + 10), 'the same wait on the next tick is not pushed again');
    assert_equal(['nb-1'], pl_atick([$wait('needs_review', 'to review', $t - 900)], $t + 20), 'the same wait moved from run to review pushes again');
    $key = PushAlertStore::read()['nb-1']['key'] ?? null;
    assert_equal(['nb-1'], pl_atick([inbox_ui_row('nb-1', 'needs_prompt', ['since' => $t + 25 - 900])], $t + 30), 'a wait that becomes a prompt pushes again');
    assert_equal("r:req-nb-1", PushAlertStore::read()["nb-1"]["key"] ?? null, 'under the prompt key');
    pl_atick([inbox_ui_row('nb-1', 'idle')], $t + 40, true);
    assert_true(!isset(PushAlertStore::read()['nb-1']), 'a card that left all four needs buckets loses its alert');
    putenv('PUSH_LEVEL_NEEDS_YOU=digest');
    $quiet = pl_requests();
    pl_atick([$wait('needs_decide', 'to decide', $t + 50 - 900)], $t + 60, true);
    assert_equal($quiet, pl_requests(), 'at level digest a decide wait pushes nothing');
    assert_true(isset(PushAlertStore::read()['nb-1']), 'but it is stored as sent');
    putenv('PUSH_LEVEL_NEEDS_YOU');
    pl_atick([inbox_ui_row('nb-1', 'idle')], $t + 70, true);
});

inbox_group('no subscriptions: the same bookkeeping, no request', static function () use ($subscription): void {
    PushSubscriptionStore::remove_push_subscription($subscription['endpoint']);
    $t = PL_T + 50000;
    $before = pl_requests();
    $rows = [inbox_ui_row('ns-1', 'needs_prompt', ['since' => $t - 500])];
    assert_equal(['ns-1'], pl_atick($rows, $t), 'the alert is stored and counted as notified');
    assert_equal('r:req-ns-1', PushAlertStore::read()['ns-1']['key'] ?? null, 'with its wait key');
    assert_equal($before, pl_requests(), 'with no request');
    assert_equal([], pl_atick($rows, $t + 10), 'and it is not announced again on the next tick');
    putenv('VAPID_PUBLIC_KEY');
    putenv('VAPID_PRIVATE_KEY');
    assert_equal(['ok' => false, 'notified' => 0, 'pruned' => 0], PushDeliveryService::check_and_send_alerts($rows, $t + 20), 'without VAPID keys the alert pass is still a harmless no-op');
    assert_equal(['ok' => false, 'notified' => [], 'pruned' => 0], pl_tick($rows, $t + 20), 'and so is the finish pass');
});

test_exit();
