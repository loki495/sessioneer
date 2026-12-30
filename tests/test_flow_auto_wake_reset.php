<?php

declare(strict_types=1);

/**
 * AutoWake::ensure_for_reset() (step 3015): the same wake bookkeeping as AutoWake::ensure(), but the reset is
 * given by the caller instead of read from quota pressure. Written from the Contract only, on the `at` stub of
 * tests/lib/wake_fixture.php, so no real `at`, tmux or claude process is touched. Intent notes per group:
 *  - first call: one job at the next whole minute at or after reset + 60 s with the reset-wake prompt, recorded in
 *    AutoWakeStore for the conversation, state "scheduled";
 *  - repeat: the same reset (or one inside 120 s) is "existing" with no new job; a reset more than 120 s away is
 *    "moved" (one new job, one `at -r` of the old one, record updated);
 *  - manual: a hand-made identical pending wake is reported (existing, manual:true) and never recorded;
 *  - ensure() keeps working when there is no quota pressure (state "none"), so the new entry point changed nothing
 *    there;
 *  - failures: unknown session and a session with no conversation are ok:false and queue nothing.
 */

require_once __DIR__ . '/lib/wake_fixture.php';
require_once __DIR__ . '/lib/assert.php';

$rig = new WakeRig('flow-auto-wake-reset');
putenv('TMUX_SOCKET=' . $rig->root . '/tmux/socket');
putenv('OPENCODE_SERVE_URL=http://127.0.0.1:1');
putenv('CLAUDE_HEADLESS_SOCKET=' . $rig->root . '/no-claude-manager.sock');
putenv('CODEX_BRIDGE_SOCKET=' . $rig->root . '/no-codex-bridge.sock');
putenv('SOCKET_CLIENT_FAIL_FAST_IF_ABSENT=1');
putenv('PUSH_SQLITE_FILE=' . $rig->root . '/push.sqlite');
putenv('OPENCODE_DB_PATH=' . $rig->root . '/no-opencode.db');
putenv('SESSIONEER_SELF=cc-caller-from-env');
putenv('SESSIONEER_SESSION_NAME=cc-caller-from-env');
putenv('SESSIONEER_ATD_CHECK_CMD=true');
putenv('SESSIONEER_CLAIMS_CMD');
putenv('CLAUDE_BIN=/fake/claude');
putenv('CODEX_BIN=/fake/codex');
ini_set('error_log', $rig->root . '/php-error.log');

require_once dirname(__DIR__) . '/vendor/autoload.php';
require_once dirname(__DIR__) . '/host-agent/lib/Sessions.php';

use HostAgent\SessionFlow\AutoWake;
use HostAgent\Stores\AutoWakeStore;
use HostAgent\Stores\SidecarStore;

const WAKE_PROMPT = 'The quota window has reset. Continue where you left off.';

try {
    $has = method_exists(AutoWake::class, 'ensure_for_reset');
    assert_true($has, 'AutoWake::ensure_for_reset exists');
    if (!$has) {
        test_exit();
    }

    $S = 'claude-headless-r1';
    SidecarStore::write_sidecar($S, ['workdir' => '/tmp/proj', 'spawned_at' => 1, 'agent_session_id' => 'conv-r1', 'agent' => 'claude', 'profile' => 'personal']);
    SidecarStore::write_sidecar('claude-headless-r2', ['workdir' => '/tmp/proj', 'spawned_at' => 1, 'agent' => 'claude']);

    $count = static fn (string $prefix): int => count(array_filter($rig->calls(), static fn (string $l): bool => str_starts_with($l, $prefix)));
    $creates = static fn (): int => $count('-t ');
    $removes = static fn (): int => $count('-r ');
    $now = intdiv(time(), 60) * 60;
    $reset = $now + 3 * 3600 + 17;
    $at = intdiv($reset + 60 + 59, 60) * 60;
    $clean = static function () use ($rig): void {
        $rig->reset();
        AutoWakeStore::forget('conv-r1');
    };

    // first call
    $clean();
    $r = AutoWake::ensure_for_reset($S, $reset, $now);
    assert_equal([true, 'scheduled'], [$r['ok'] ?? null, $r['state'] ?? null], 'first call: scheduled (' . ($r['message'] ?? '') . ')');
    assert_equal($at, $r['at'] ?? null, 'first call: at is the next whole minute at or after reset + 60 s');
    assert_true(is_int($r['job'] ?? null), 'first call: the reply carries the job id');
    assert_equal(1, $creates(), 'first call: exactly one job queued');
    $job = (int)($r['job'] ?? 0);
    assert_equal(['claude-headless-r1', $job, $at], [AutoWakeStore::get('conv-r1')['session_name'] ?? null, AutoWakeStore::get('conv-r1')['job'] ?? null, AutoWakeStore::get('conv-r1')['at'] ?? null], 'first call: recorded in AutoWakeStore');
    $body = (string)@file_get_contents($rig->dir . '/jobs/' . $job);
    assert_true(str_contains($body, 'conv-r1'), 'first call: the job targets the conversation');
    assert_true(str_contains($body, 'Continue where you left off'), 'first call: the job carries the reset-wake prompt');

    // repeat
    $r = AutoWake::ensure_for_reset($S, $reset, $now);
    assert_equal([true, 'existing', $job], [$r['ok'] ?? null, $r['state'] ?? null, $r['job'] ?? null], 'repeat: existing, same job');
    assert_equal(1, $creates(), 'repeat: no second job');
    assert_equal(0, $removes(), 'repeat: nothing removed');
    $r = AutoWake::ensure_for_reset($S, $reset + 100, $now);
    assert_equal('existing', $r['state'] ?? null, 'repeat: a reset 100 s later is still existing');
    assert_equal(1, $creates(), 'repeat: still one job');

    // moved
    $r = AutoWake::ensure_for_reset($S, $reset + 3600, $now);
    assert_equal([true, 'moved'], [$r['ok'] ?? null, $r['state'] ?? null], 'moved: a reset an hour later replaces the wake');
    assert_equal(2, $creates(), 'moved: one new job');
    assert_equal(1, $removes(), 'moved: the old job removed once');
    assert_equal(trim($rig->removed()), (string)$job, 'moved: the removed job is the old one');
    assert_equal($r['job'] ?? null, AutoWakeStore::get('conv-r1')['job'] ?? null, 'moved: the record points at the new job');
    assert_equal(intdiv($reset + 3600 + 60 + 59, 60) * 60, AutoWakeStore::get('conv-r1')['at'] ?? null, 'moved: the record has the new time');

    // manual
    $clean();
    $made = \HostAgent\Services\SessionWakeService::schedule($S, $at, WAKE_PROMPT, $now);
    assert_true(($made['ok'] ?? false) === true, 'manual: the hand-made wake is queued (' . ($made['message'] ?? '') . ')');
    $beforeManual = $creates();
    $r = AutoWake::ensure_for_reset($S, $reset, $now);
    assert_equal([true, 'existing', true, $made['job'] ?? null], [$r['ok'] ?? null, $r['state'] ?? null, $r['manual'] ?? null, $r['job'] ?? null], 'manual: a hand-made identical wake is reported as manual');
    assert_equal($beforeManual, $creates(), 'manual: no new job');
    assert_equal(null, AutoWakeStore::get('conv-r1'), 'manual: never recorded');

    // failures
    $clean();
    $r = AutoWake::ensure_for_reset('no-such-session', $reset, $now);
    assert_equal(false, $r['ok'] ?? null, 'unknown session: ok false');
    assert_true(($r['message'] ?? '') !== '', 'unknown session: carries a message');
    $r = AutoWake::ensure_for_reset('claude-headless-r2', $reset, $now);
    assert_equal(false, $r['ok'] ?? null, 'no conversation: ok false');
    assert_equal(0, $creates(), 'failures: nothing queued');
    file_put_contents($rig->dir . '/fail-l', '');
    $r = AutoWake::ensure_for_reset($S, $reset, $now);
    assert_equal(false, $r['ok'] ?? null, 'unreadable queue: ok false');
    assert_equal(null, AutoWakeStore::get('conv-r1'), 'unreadable queue: nothing recorded');
    @unlink($rig->dir . '/fail-l');

    // ensure() unchanged: no quota pressure -> none
    $clean();
    $r = AutoWake::ensure($S, $now);
    assert_equal([true, 'none'], [$r['ok'] ?? null, $r['state'] ?? null], 'ensure(): still none without quota pressure');
    assert_equal(0, $creates(), 'ensure(): queues nothing without pressure');
} finally {
    $rig->cleanup();
}

test_exit();
