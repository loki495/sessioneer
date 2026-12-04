<?php

declare(strict_types=1);

/**
 * Regression: the push-check timer builds its session list through
 * sessioneer_sessions_for_push(), so a headless Claude session that is blocked
 * on a prompt is seen as BLOCKED (and notified with the prompt), not as idle -
 * which used to send a "finished - no input needed" notification the moment a
 * working session started waiting on a permission prompt.
 */

require __DIR__ . '/lib/assert.php';
require dirname(__DIR__) . '/host-agent/lib/Sessions.php';

use HostAgent\Services\Config;
use HostAgent\Services\NotificationContentBuilder;
use HostAgent\Services\InboxService;
use HostAgent\Services\PushDeliveryService;
use HostAgent\Stores\PushSessionStateStore;
use HostAgent\Stores\SessionStatusStore;
use HostAgent\Stores\SidecarStore;

$realPushSqliteFile = Config::push_sqlite_path();
$fixtureDir = sys_get_temp_dir() . '/sessioneer-test-push-headless-' . bin2hex(random_bytes(4));
mkdir($fixtureDir . '/work', 0700, true);
putenv("PUSH_SQLITE_FILE={$fixtureDir}/push.sqlite");
// Contract 3 (Phase 4): the needs-you pass reads the away state and the row annotation reads the wait times, both in the sessions database.
$realSessionsSqliteFile = Config::sessions_sqlite_path();
putenv("SESSIONS_SQLITE_FILE={$fixtureDir}/sessions.sqlite");
putenv('VAPID_PUBLIC_KEY=fake-public-key');
putenv('VAPID_PRIVATE_KEY=fake-private-key');
putenv('PUSH_MIN_WORKING_SECONDS_FOR_FINISH_NOTIFY=60');

if (Config::push_sqlite_path() === $realPushSqliteFile || Config::sessions_sqlite_path() === $realSessionsSqliteFile) {
    fwrite(STDERR, "REFUSING TO RUN: PUSH_SQLITE_FILE or SESSIONS_SQLITE_FILE resolves to the real host state file.\n");
    exit(1);
}

$name = 'claude-headless-t' . getmypid() . '-push';

register_shutdown_function(static function () use ($fixtureDir, $name): void {
    SidecarStore::delete_sidecar($name);
    SessionStatusStore::delete_status($name);
    exec('rm -rf ' . escapeshellarg($fixtureDir));
});

SidecarStore::write_sidecar($name, [
    'workdir' => $fixtureDir . '/work', 'spawned_at' => time(), 'agent_session_id' => null,
    'spawned_by_app' => true, 'agent' => 'claude', 'runtime' => 'headless', 'title' => null, 'profile' => null,
]);

/** @return array<string, mixed> the push list's row for our session */
function push_row(string $name): array
{
    foreach (sessioneer_sessions_for_push() as $row) {
        if (($row['name'] ?? null) === $name) {
            return $row;
        }
    }

    return [];
}

function stored_push_state(string $name): ?string
{
    return PushSessionStateStore::read_push_session_state()[$name]['state'] ?? null;
}

/** Starts ($start) or ends ($end) an away; a missing AwayStore makes the assertions below fail instead of ending the file. */
function set_away(?int $start, ?int $end = null): void
{
    if (!class_exists(\HostAgent\Stores\AwayStore::class)) {
        return;
    }

    $start !== null ? \HostAgent\Stores\AwayStore::set(null, null, [], $start) : \HostAgent\Stores\AwayStore::clear((int)$end);
}

/** The push list's row for our session, annotated the way the timer does it (Inbox bucket, wait time) at the injected time. @return array<string, mixed> */
function tick_row(string $name, int $now): array
{
    return InboxService::annotate([push_row($name)], $now)[0];
}

/**
 * One tick of the timer at the injected time: the finish pass and then the alert pass (needs-you and problem, Contract 11.1 and 17),
 * on the same annotated row. `alerts` is the alert pass's notified count, `notified` the finish pass's list.
 *
 * @return array{alerts: int, notified: list<string>}
 */
function tick_both(string $name, int $now): array
{
    $row = [tick_row($name, $now)];
    $finish = PushDeliveryService::check_and_send_pushes($row, $now)['notified'];
    $alerts = method_exists(PushDeliveryService::class, 'check_and_send_alerts') ? PushDeliveryService::check_and_send_alerts($row, $now) : ['notified' => -1];

    return ['alerts' => is_int($alerts['notified'] ?? null) ? $alerts['notified'] : -1, 'notified' => $finish];
}

echo "Headless Claude: working\n";
SessionStatusStore::update_status($name, ['status' => 'working', 'blocked' => null]);
$row = push_row($name);
assert_equal('claude', $row['agent'] ?? null, 'the push list includes the headless Claude session under its own agent');
assert_equal('working', NotificationContentBuilder::push_session_state($row), 'a working headless session is working for push');
$t0 = 1_000_000;
assert_equal([], tick_both($name, $t0)['notified'], 'starting work notifies nobody');

echo "Headless Claude: blocked on a permission prompt\n";
SessionStatusStore::update_status($name, ['status' => 'blocked', 'blocked' => [
    'source' => 'claude_headless', 'request_id' => 'req-1', 'tool_name' => 'Write',
    'tool_input' => ['file_path' => '/tmp/live-smoke.txt', 'content' => '1'], 'tool_use_id' => 'toolu_1',
    'description' => null, 'permission_suggestions' => [], 'requires_user_interaction' => false,
]]);
$row = push_row($name);
assert_equal('blocked', NotificationContentBuilder::push_session_state($row), 'a blocked headless prompt is BLOCKED for push, not idle');
assert_true(is_string($row['blocked_reason'] ?? null) && $row['blocked_reason'] !== '', 'it carries the prompt question');
assert_equal('Write', $row['prompt_tool_name'] ?? null, 'and the tool name');
assert_contains('live-smoke.txt', NotificationContentBuilder::push_blocked_body($row), 'the notification body shows what is being asked, not a generic message');
assert_equal(0, tick_both($name, $t0 + 120)['alerts'], 'working -> blocked: while you are present the prompt waits for the grace (120 s) before it is pushed');
assert_equal('blocked', stored_push_state($name), 'and is recorded as blocked (recorded as idle it would later read as "finished")');
assert_equal(1, tick_both($name, $t0 + 240)['alerts'], 'still waiting after the grace: notified');
assert_equal(0, tick_both($name, $t0 + 360)['alerts'], 'the same prompt does not notify again');

echo "Headless Claude: blocked on a question\n";
SessionStatusStore::update_status($name, ['status' => 'working', 'blocked' => null]);
tick_both($name, $t0 + 1000);
SessionStatusStore::update_status($name, ['status' => 'blocked', 'blocked' => [
    'source' => 'claude_headless', 'request_id' => 'req-2', 'tool_name' => 'AskUserQuestion',
    'tool_input' => ['questions' => [['question' => 'Which color?', 'header' => 'Color', 'options' => [['label' => 'Red', 'description' => ''], ['label' => 'Blue', 'description' => '']], 'multiSelect' => false]]],
    'permission_suggestions' => [], 'requires_user_interaction' => true,
]]);
$row = push_row($name);
assert_equal('blocked', NotificationContentBuilder::push_session_state($row), 'a question prompt is blocked for push');
assert_equal('Which color?', $row['blocked_reason'] ?? null, 'with the question text');
assert_equal(0, tick_both($name, $t0 + 1060)['alerts'], 'a new prompt waits for the grace');
assert_equal(1, tick_both($name, $t0 + 1180)['alerts'], 'a new prompt notifies again once it has waited');

echo "Headless Claude: away pushes a prompt at once\n";
SessionStatusStore::update_status($name, ['status' => 'working', 'blocked' => null]);
tick_both($name, $t0 + 1500);
set_away($t0 + 1500);
SessionStatusStore::update_status($name, ['status' => 'blocked', 'blocked' => [
    'source' => 'claude_headless', 'request_id' => 'req-away', 'tool_name' => 'Write',
    'tool_input' => ['file_path' => '/tmp/away.txt', 'content' => '1'], 'permission_suggestions' => [], 'requires_user_interaction' => false,
]]);
assert_equal(1, tick_both($name, $t0 + 1510)['alerts'], 'while away a new prompt is pushed on the next tick, with no grace');
set_away(null, $t0 + 1520);

echo "Headless Claude: finished\n";
putenv('PUSH_LEVEL_FINISHED=now');
SessionStatusStore::update_status($name, ['status' => 'working', 'blocked' => null]);
tick_both($name, $t0 + 2000);
SessionStatusStore::update_status($name, ['status' => 'idle', 'blocked' => null]);
assert_equal([$name], tick_both($name, $t0 + 2200)['notified'], 'a long turn that finishes with no prompt gets the finished notification when the finished level is now');
assert_equal('idle', stored_push_state($name), 'and is recorded idle');
putenv('PUSH_LEVEL_FINISHED');
SessionStatusStore::update_status($name, ['status' => 'working', 'blocked' => null]);
tick_both($name, $t0 + 2400);
SessionStatusStore::update_status($name, ['status' => 'idle', 'blocked' => null]);
assert_equal([], tick_both($name, $t0 + 2600)['notified'], 'with the default finished level (digest) the same finish is not pushed');

echo "Headless Claude: answered prompt does not read as finished\n";
putenv('PUSH_LEVEL_FINISHED=now');
SessionStatusStore::update_status($name, ['status' => 'blocked', 'blocked' => [
    'source' => 'claude_headless', 'request_id' => 'req-3', 'tool_name' => 'Write',
    'tool_input' => ['file_path' => '/tmp/x.txt', 'content' => '1'], 'permission_suggestions' => [], 'requires_user_interaction' => false,
]]);
tick_both($name, $t0 + 3000);
SessionStatusStore::update_status($name, ['status' => 'idle', 'blocked' => null]);
assert_equal([], tick_both($name, $t0 + 3200)['notified'], 'blocked -> idle (the prompt was answered/refused) is not a "finished a long task" event');
putenv('PUSH_LEVEL_FINISHED');

test_exit();
