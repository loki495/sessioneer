<?php

declare(strict_types=1);

/**
 * Automatic early reset wakes (step 3012): AutoWakeStore, AutoWake::ensure() through the host action
 * `flow_auto_wake`, AutoWake::cancel() and its call sites, the manual-wake dedupe, and the CLI `--auto-wake`.
 * Written from the Contract only, on the `at` stub of tests/lib/wake_fixture.php, so no real `at`, tmux or claude
 * process is touched. Intent notes per group:
 *  - store: the `flow_auto_wakes` table holds one row per conversation; put replaces, forget removes, get is null when
 *    there is none;
 *  - ensure, first call: one wake job for the session's own conversation at the next whole minute at or after
 *    reset + 60 s, running the reset-wake prompt, recorded for the conversation; the same call by conversation id
 *    behaves the same;
 *  - ensure, repeat: a repeat inside 120 s of the target queues and removes nothing; a target that moved further
 *    replaces the job (one `at -r`, one new job) and updates the record; a record whose job has fired is dropped
 *    and a new job queued;
 *  - target choice: a profile with no future bucket at or above QUOTA_GO_MAX (80) is state "none" and changes
 *    nothing; a full bucket (100%) beats an earlier bucket at 80%+, several full ones take the latest, otherwise
 *    the soonest 80%+ one; a bucket whose reset is past is ignored; each session uses its own profile's buckets;
 *  - failures: unknown session, no conversation id, atd unhealthy, atq unreadable and `at -t` failing are
 *    ok:false with a message and leave no record and no job;
 *  - manual wakes: a pending manual wake with the reset prompt at the same time is reported (manual:true) and never
 *    recorded, so no cancel path can remove it; a wake with another prompt does not count as one;
 *  - cancel: a call with no record makes no `at` call at all; with a record it removes only a job that is still
 *    pending, wakes that conversation and carries the reset prompt, always forgets the record, never throws and
 *    logs a failure;
 *  - call sites: a turn end (Claude and Codex Stop) with a Status other than "Waiting on other work:" cancels, a
 *    waiting-on-other-work Status and an empty (cut-off) Status keep the wake; rotation (rotate and replaces)
 *    cancels once the links are set and not when the launch fails or on a dry run; delete_sidecar cancels for the
 *    deleted row's conversation;
 *  - manual dedupe: a manual `flow_schedule --wake` that lands on an automatic job forgets the record, so the job
 *    is manual from then on;
 *  - concurrency: five simultaneous ensures queue one job;
 *  - CLI: `--auto-wake TARGET [--json]` sends flow_auto_wake {session}; ok:false exits 1 with the message on stderr
 *    and nothing on stdout; combining with other command flags is refused before any request; end to end against
 *    the real agent it queues and repeats like the host action.
 */

require_once __DIR__ . '/lib/cli_flow.php';
require_once __DIR__ . '/lib/wake_fixture.php';

$rig = new WakeRig('flow-auto-wake');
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

$wrapper = $rig->root . '/at-wrapper';
file_put_contents($wrapper, "#!/bin/sh\nif [ \"\$1\" = -t ] && [ -f '" . $rig->root . "/slow-t' ]; then sleep 0.5; fi\nif [ \"\$1\" = -t ] && [ -f '" . $rig->root . "/fail-t' ]; then echo 'at: cannot create job' >&2; exit 1; fi\nexec '" . $rig->dir . "/at' \"\$@\"\n");
chmod($wrapper, 0700);
putenv('AT_BIN=' . $wrapper);

require_once dirname(__DIR__) . '/host-agent/lib/Sessions.php';

use HostAgent\Services\Config;
use HostAgent\Services\SessionStateService;
use HostAgent\Services\SessionWakeService;
use HostAgent\SessionFlow\AutoWake;
use HostAgent\SessionFlow\FlowService;
use HostAgent\SessionFlow\Thresholds;
use HostAgent\Stores\AutoWakeStore;
use HostAgent\Stores\GlobalStateStore;
use HostAgent\Stores\SessionStatusStore;
use HostAgent\Stores\SidecarStore;

const WAKE_PROMPT = 'The quota window has reset. Continue where you left off.';
const ROT_CONV = '11111111-1111-4111-8111-1111111111';

$P = 'claude-headless-p1';
$W = 'claude-headless-w1';
SidecarStore::write_sidecar($P, ['workdir' => '/tmp/proj', 'spawned_at' => 1, 'agent_session_id' => 'conv-p1', 'agent' => 'claude', 'profile' => 'personal']);
SidecarStore::write_sidecar($W, ['workdir' => '/tmp/proj', 'spawned_at' => 1, 'agent_session_id' => 'conv-w1', 'agent' => 'claude', 'profile' => 'work']);
SidecarStore::write_sidecar('claude-headless-w2', ['workdir' => '/tmp/proj', 'spawned_at' => 1, 'agent' => 'claude']);

$phpNotices = [];
set_error_handler(static function (int $no, string $str) use (&$phpNotices): bool {
    if (!str_starts_with($str, 'stream_socket_client()')) {
        $phpNotices[] = $str;
    }

    return true;
});
$act = static function (array $request): array {
    try {
        return dispatch_action($request);
    } catch (\Throwable $e) {
        assert_true(false, 'dispatch_action ' . ($request['action'] ?? '?') . ' did not throw (' . get_class($e) . ': ' . $e->getMessage() . ')');

        return ['ok' => null, 'message' => 'threw'];
    }
};
$ensure = static fn (string $session): array => $act(['action' => 'flow_auto_wake', 'session' => $session]);
$seedBuckets = static function (?string $profile, array $buckets): void {
    GlobalStateStore::write(Config::quota_live_state_key($profile), ['captured_at' => time()] + $buckets);
};
$store = static fn (): bool => class_exists(AutoWakeStore::class);
$record = static fn (string $conv): ?array => class_exists(AutoWakeStore::class) ? AutoWakeStore::get($conv) : null;
$forget = static function (string $conv): void {
    if (class_exists(AutoWakeStore::class)) {
        AutoWakeStore::forget($conv);
    }
};
$count = static fn (string $prefix): int => count(array_filter($rig->calls(), static fn (string $l): bool => str_starts_with($l, $prefix)));
$creates = static fn (): int => $count('-t ');
$removes = static fn (): int => $count('-r ');
$queueRows = static fn (): array => array_values(array_filter(explode("\n", (string)file_get_contents($rig->dir . '/queue.txt'))));
$msg = static fn (array $r): string => strtolower((string)($r['message'] ?? ''));

$R = intdiv(time(), 60) * 60 + 3 * 3600;
$RW = $R + 1800;
$seedBuckets(null, ['session' => ['pct' => 95, 'resets_at' => $R]]);
$seedBuckets('work', ['session' => ['pct' => 95, 'resets_at' => $RW]]);
$clean = static function () use ($rig, $forget, $seedBuckets, $R, $RW): void {
    $rig->reset();
    foreach (['conv-p1', 'conv-w1'] as $c) {
        $forget($c);
    }
    $seedBuckets(null, ['session' => ['pct' => 95, 'resets_at' => $R]]);
    $seedBuckets('work', ['session' => ['pct' => 95, 'resets_at' => $RW]]);
};
/** Queues the automatic wake of conv-p1 and returns its job id (0 when it could not be queued). */
$arm = function () use ($clean, $ensure, $P, $record): int {
    $clean();
    $r = $ensure($P);
    assert_equal([true, 'scheduled'], [$r['ok'] ?? null, $r['state'] ?? null], 'arm: the automatic wake is queued (' . ($r['message'] ?? '') . ')');

    assert_true($record('conv-p1') !== null, 'arm: the wake is recorded');

    return (int)($r['job'] ?? 0);
};
$errors = static function (): string {
    $f = (string)ini_get('error_log');

    return is_file($f) ? (string)file_get_contents($f) : '';
};

$fake = new CliFlowRig('flow-auto-wake-fake');
$realSocket = sys_get_temp_dir() . '/sessioneer-test-flow-auto-wake-agent.sock';
$agent = null;

try {
    echo "AutoWakeStore\n";
    assert_true($store(), 'HostAgent\Stores\AutoWakeStore exists');
    if ($store()) {
        assert_equal(null, AutoWakeStore::get('conv-none'), 'get: null when there is no record');
        AutoWakeStore::put('conv-s1', 'sess-a', 41, 1_900_000_000);
        assert_equal(['session_name' => 'sess-a', 'job' => 41, 'at' => 1_900_000_000], AutoWakeStore::get('conv-s1'), 'put then get: session_name, job and at');
        AutoWakeStore::put('conv-s1', 'sess-b', 42, 1_900_000_600);
        assert_equal(['session_name' => 'sess-b', 'job' => 42, 'at' => 1_900_000_600], AutoWakeStore::get('conv-s1'), 'a second put for the same conversation replaces the first');
        AutoWakeStore::put('conv-s2', 'sess-c', 43, 1_900_000_000);
        AutoWakeStore::forget('conv-s1');
        assert_equal(null, AutoWakeStore::get('conv-s1'), 'forget removes the record');
        assert_equal(43, AutoWakeStore::get('conv-s2')['job'] ?? null, 'forget leaves other conversations alone');
        AutoWakeStore::forget('conv-never');
        assert_true(true, 'forget of an unknown conversation does not throw');
        $pdo = new PDO('sqlite:' . $rig->root . '/sessions.sqlite');
        $cols = array_column($pdo->query('PRAGMA table_info(flow_auto_wakes)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        foreach (['agent_session_id', 'session_name', 'job', 'at', 'created_at'] as $col) {
            assert_true(in_array($col, $cols, true), "table flow_auto_wakes has column {$col}");
        }
        assert_equal(1, (int)$pdo->query("SELECT COUNT(*) FROM flow_auto_wakes WHERE agent_session_id = 'conv-s2'")->fetchColumn(), 'one row per conversation');
        AutoWakeStore::forget('conv-s2');
    }

    echo "ensure: the first call queues one wake\n";
    $clean();
    $r = $ensure($P);
    assert_equal([true, 'scheduled'], [$r['ok'] ?? null, $r['state'] ?? null], 'scheduled (' . ($r['message'] ?? '') . ')');
    assert_equal($R + 60, $r['at'] ?? null, 'it fires one minute after the stored reset');
    assert_true(is_int($r['job'] ?? null) && $r['job'] > 0, 'the job id is returned');
    $job = (int)($r['job'] ?? 0);
    assert_equal(1, $creates(), 'exactly one at job was created');
    assert_equal(1, count($queueRows()), 'one row in the queue');
    $script = (string)@file_get_contents($rig->dir . '/at-script');
    assert_contains("'--resume' 'conv-p1'", $script, 'the job resumes the session\'s own conversation');
    assert_contains(WAKE_PROMPT, $script, 'the job carries the reset-wake prompt');
    assert_true(!str_contains($script, 'cc-caller-from-env'), 'nothing of the caller\'s environment reaches the job');
    assert_equal(['session_name' => $P, 'job' => $job, 'at' => $R + 60], $record('conv-p1'), 'the wake is recorded for the conversation');
    $list = $act(['action' => 'launch_wake_list']);
    $row = array_values(array_filter($list['wakes'] ?? [], static fn (array $w): bool => ($w['job'] ?? 0) === $job))[0] ?? [];
    assert_equal('conv-p1', $row['agent_session_id'] ?? null, 'the wake list shows it for that conversation');

    echo "ensure: a repeat queues nothing\n";
    $rig->clear_calls();
    $again = $ensure($P);
    assert_equal([true, 'existing', $job, $R + 60], [$again['ok'] ?? null, $again['state'] ?? null, $again['job'] ?? null, $again['at'] ?? null], 'existing, same job and time');
    assert_equal(0, $creates(), 'no new job');
    assert_equal(0, $removes(), 'nothing removed');
    assert_equal(1, count($queueRows()), 'still one row');
    assert_equal($job, $record('conv-p1')['job'] ?? null, 'the record is unchanged');
    assert_true(($again['manual'] ?? false) !== true, 'an automatic job is not reported as manual');
    $byId = $ensure('conv-p1');
    assert_equal([true, 'existing', $job], [$byId['ok'] ?? null, $byId['state'] ?? null, $byId['job'] ?? null], 'naming the session by conversation id gives the same job');
    assert_equal(0, $creates(), 'still no new job');
    $seedBuckets(null, ['session' => ['pct' => 95, 'resets_at' => $R + 60]]);
    $near = $ensure($P);
    assert_equal([true, 'existing', $job], [$near['ok'] ?? null, $near['state'] ?? null, $near['job'] ?? null], 'a target 60 s later (inside 120 s) keeps the job');
    assert_equal([0, 0], [$creates(), $removes()], 'and queues and removes nothing');

    echo "ensure: a direct AutoWake::ensure() call and a fixed clock\n";
    assert_true(class_exists(AutoWake::class), 'HostAgent\SessionFlow\AutoWake exists');
    if (class_exists(AutoWake::class)) {
        $clean();
        $direct = AutoWake::ensure($P, $R - 3600);
        assert_equal([true, 'scheduled', $R + 60], [$direct['ok'] ?? null, $direct['state'] ?? null, $direct['at'] ?? null], 'ensure(session, now) schedules');
        $directAgain = AutoWake::ensure($P);
        assert_equal([true, 'existing', $direct['job'] ?? null], [$directAgain['ok'] ?? null, $directAgain['state'] ?? null, $directAgain['job'] ?? null], 'ensure(session) with no clock repeats as existing');
    }

    echo "ensure: the next whole minute at or after reset + 60 s\n";
    $clean();
    $seedBuckets(null, ['session' => ['pct' => 95, 'resets_at' => $R + 30]]);
    $r = $ensure($P);
    assert_equal([true, $R + 120], [$r['ok'] ?? null, $r['at'] ?? null], 'a reset 30 s into a minute fires at the next whole minute');

    echo "ensure: a moved target replaces the job\n";
    $job = $arm();
    $rig->clear_calls();
    $seedBuckets(null, ['session' => ['pct' => 95, 'resets_at' => $R + 3600]]);
    $moved = $ensure($P);
    assert_equal([true, 'moved', $R + 3660], [$moved['ok'] ?? null, $moved['state'] ?? null, $moved['at'] ?? null], 'state moved, at the new time (' . ($moved['message'] ?? '') . ')');
    assert_true(($moved['job'] ?? $job) !== $job && is_int($moved['job'] ?? null), 'with a new job id');
    assert_equal(1, $removes(), 'exactly one at -r');
    assert_equal("{$job}\n", $rig->removed(), 'that removed the old job');
    assert_equal(1, $creates(), 'exactly one new job');
    assert_equal(1, count($queueRows()), 'one row in the queue');
    assert_equal(['session_name' => $P, 'job' => $moved['job'] ?? 0, 'at' => $R + 3660], $record('conv-p1'), 'the record follows the new job');
    $earlier = $ensure($P);
    assert_equal([true, 'existing'], [$earlier['ok'] ?? null, $earlier['state'] ?? null], 'a repeat at the new time is existing');
    $seedBuckets(null, ['session' => ['pct' => 95, 'resets_at' => $R + 1800]]);
    $sooner = $ensure($P);
    assert_equal([true, 'moved'], [$sooner['ok'] ?? null, $sooner['state'] ?? null], 'a target that moved earlier also replaces');
    assert_equal(1, count($queueRows()), 'still one row in the queue');

    echo "ensure: a record whose job has fired is dropped and a new job queued\n";
    $job = $arm();
    file_put_contents($rig->dir . '/queue.txt', '');
    @unlink($rig->dir . '/jobs/' . $job);
    $rig->clear_calls();
    $r = $ensure($P);
    assert_equal([true, 'scheduled'], [$r['ok'] ?? null, $r['state'] ?? null], 'a new wake is queued');
    assert_true(($r['job'] ?? $job) !== $job, 'with a new job id');
    assert_equal(0, $removes(), 'nothing was removed (the old job is already gone)');
    assert_equal($r['job'] ?? 0, $record('conv-p1')['job'] ?? null, 'the record names the new job');

    echo "ensure: no quota pressure is state none\n";
    foreach ([
        'no stored buckets' => [],
        '79% only' => ['session' => ['pct' => 79, 'resets_at' => $R]],
        'a bucket at 100% whose reset is past' => ['session' => ['pct' => 100, 'resets_at' => intdiv(time(), 60) * 60 - 7200]],
        'a bucket at 90% whose reset is past' => ['session' => ['pct' => 90, 'resets_at' => intdiv(time(), 60) * 60 - 600]],
    ] as $label => $buckets) {
        $clean();
        $seedBuckets(null, $buckets);
        $r = $ensure($P);
        assert_equal([true, 'none'], [$r['ok'] ?? null, $r['state'] ?? null], "{$label}: ok, state none");
        assert_equal([0, 0], [$creates(), $removes()], "{$label}: the queue is unchanged");
        assert_equal(null, $record('conv-p1'), "{$label}: no record");
    }
    $clean();
    $seedBuckets(null, ['session' => ['pct' => 80, 'resets_at' => $R]]);
    $r = $ensure($P);
    assert_equal([true, 'scheduled', $R + 60], [$r['ok'] ?? null, $r['state'] ?? null, $r['at'] ?? null], 'exactly 80% (QUOTA_GO_MAX) is pressure');
    $job = $arm();
    $rig->clear_calls();
    $seedBuckets(null, ['session' => ['pct' => 10, 'resets_at' => $R]]);
    $r = $ensure($P);
    assert_equal([true, 'none'], [$r['ok'] ?? null, $r['state'] ?? null], 'pressure gone: state none');
    assert_equal([0, 0], [$creates(), $removes()], 'an existing wake is left to the cancel paths, nothing is queued or removed');
    assert_equal($job, $record('conv-p1')['job'] ?? null, 'and its record stays');

    echo "ensure: which reset is the target\n";
    $soon = $R;
    $mid = $R + 3600;
    $late = $R + 7200;
    $cases = [
        'a full bucket beats an earlier one at 80%+' => [['session' => ['pct' => 85, 'resets_at' => $soon], 'week_all' => ['pct' => 100, 'resets_at' => $late]], $late],
        'a full bucket beats an earlier one at 95%' => [['session' => ['pct' => 95, 'resets_at' => $soon], 'week_all' => ['pct' => 100, 'resets_at' => $mid], 'week_sonnet' => ['pct' => 60, 'resets_at' => $late]], $mid],
        'two full buckets: the latest reset' => [['session' => ['pct' => 100, 'resets_at' => $soon], 'week_all' => ['pct' => 100, 'resets_at' => $late]], $late],
        'no full bucket: the soonest at 80%+' => [['session' => ['pct' => 85, 'resets_at' => $mid], 'week_all' => ['pct' => 90, 'resets_at' => $soon], 'week_sonnet' => ['pct' => 50, 'resets_at' => $soon - 1800]], $soon],
        'a bucket below 80% never sets the target' => [['session' => ['pct' => 50, 'resets_at' => $soon - 600], 'week_all' => ['pct' => 82, 'resets_at' => $late]], $late],
        'a past full bucket is ignored' => [['session' => ['pct' => 100, 'resets_at' => intdiv(time(), 60) * 60 - 7200], 'week_all' => ['pct' => 85, 'resets_at' => $mid]], $mid],
    ];
    foreach ($cases as $label => [$buckets, $want]) {
        $clean();
        $seedBuckets(null, $buckets);
        $r = $ensure($P);
        assert_equal([true, 'scheduled', $want + 60], [$r['ok'] ?? null, $r['state'] ?? null, $r['at'] ?? null], "{$label}: wake at the target + 60 s (" . ($r['message'] ?? '') . ')');
        assert_equal(1, $creates(), "{$label}: one job");
    }

    echo "ensure: each session uses its own profile's buckets\n";
    $clean();
    $seedBuckets('work', ['session' => ['pct' => 20, 'resets_at' => $RW]]);
    $r = $ensure($W);
    assert_equal([true, 'none'], [$r['ok'] ?? null, $r['state'] ?? null], 'a work session ignores the personal account\'s pressure');
    $clean();
    $seedBuckets(null, ['session' => ['pct' => 20, 'resets_at' => $R]]);
    $r = $ensure($P);
    assert_equal([true, 'none'], [$r['ok'] ?? null, $r['state'] ?? null], 'a personal session ignores the work account\'s pressure');
    $clean();
    $r = $ensure($W);
    assert_equal([true, 'scheduled', $RW + 60], [$r['ok'] ?? null, $r['state'] ?? null, $r['at'] ?? null], 'a work session wakes at the work reset');
    assert_contains("'--resume' 'conv-w1'", (string)@file_get_contents($rig->dir . '/at-script'), 'and resumes its own conversation');
    assert_equal($W, $record('conv-w1')['session_name'] ?? null, 'recorded under its conversation');

    echo "ensure: refusals leave nothing behind\n";
    $clean();
    $phpNotices = [];
    foreach ([
        'unknown session' => $ensure('no-such-session'),
        'empty session' => $ensure(''),
        'a session with no conversation id' => $ensure('claude-headless-w2'),
    ] as $label => $r) {
        assert_equal(false, $r['ok'] ?? null, "{$label}: ok:false");
        assert_true(is_string($r['message'] ?? null) && $r['message'] !== '', "{$label}: a message is given");
        assert_true(!isset($r['job']), "{$label}: no job id");
    }
    assert_equal([0, 0], [$creates(), $removes()], 'no refusal changed the queue');
    $r = $act(['action' => 'flow_auto_wake']);
    assert_equal(false, $r['ok'] ?? null, 'a request with no session: ok:false');
    assert_equal([], $phpNotices, 'no PHP warning or notice');

    echo "ensure: atd health and queue failures\n";
    $clean();
    putenv('SESSIONEER_ATD_CHECK_CMD=false');
    $r = $ensure($P);
    assert_equal(false, $r['ok'] ?? null, 'atd not running: ok:false');
    assert_contains('atd', $msg($r), 'atd not running: the message names atd');
    assert_equal(0, $creates(), 'atd not running: no at -t call');
    assert_equal(null, $record('conv-p1'), 'atd not running: nothing recorded');
    putenv('SESSIONEER_ATD_CHECK_CMD=true');
    touch($rig->dir . '/fail-l');
    $r = $ensure($P);
    assert_equal(false, $r['ok'] ?? null, 'atq failing: ok:false');
    assert_true(preg_match('/atd|atq/', $msg($r)) === 1, "atq failing: the message names atd or atq, got '" . ($r['message'] ?? '') . "'");
    assert_equal(0, $creates(), 'atq failing: no at -t call');
    assert_equal(null, $record('conv-p1'), 'atq failing: nothing recorded');
    @unlink($rig->dir . '/fail-l');
    touch($rig->root . '/fail-t');
    $r = $ensure($P);
    assert_equal(false, $r['ok'] ?? null, 'at -t failing: ok:false');
    assert_true(is_string($r['message'] ?? null) && $r['message'] !== '', 'at -t failing: a message is given');
    assert_true(!isset($r['job']) || $r['job'] === null, 'at -t failing: no job id claimed');
    assert_equal(null, $record('conv-p1'), 'at -t failing: nothing recorded');
    assert_equal('', trim((string)file_get_contents($rig->dir . '/queue.txt')), 'at -t failing: nothing queued');
    @unlink($rig->root . '/fail-t');
    $retry = $ensure($P);
    assert_equal([true, 'scheduled'], [$retry['ok'] ?? null, $retry['state'] ?? null], 'after the failure a retry schedules normally');
    $job = (int)($retry['job'] ?? 0);
    $rig->clear_calls();
    $seedBuckets(null, ['session' => ['pct' => 95, 'resets_at' => $R + 3600]]);
    touch($rig->root . '/fail-t');
    $r = $ensure($P);
    assert_equal(false, $r['ok'] ?? null, 'a move whose new job cannot be queued: ok:false');
    assert_true($record('conv-p1') === null || ($record('conv-p1')['job'] ?? 0) !== ($r['job'] ?? -1), 'a move whose new job cannot be queued: no record of a job that does not exist');
    @unlink($rig->root . '/fail-t');

    echo "manual wakes are preserved\n";
    $clean();
    $manual = $act(['action' => 'flow_schedule', 'agent' => 'claude', 'profile' => 'personal', 'approved' => true, 'expected_reset_at' => $R, 'session' => $P]);
    assert_equal([true, false], [$manual['ok'] ?? null, $manual['existing'] ?? null], 'a manual wake is queued');
    $mjob = (int)($manual['job'] ?? 0);
    $rig->clear_calls();
    $r = $ensure($P);
    assert_equal([true, 'existing', true, $mjob, $R + 60], [$r['ok'] ?? null, $r['state'] ?? null, $r['manual'] ?? null, $r['job'] ?? null, $r['at'] ?? null], 'ensure reports the manual wake (state existing, manual true)');
    assert_equal(0, $creates(), 'no second job');
    assert_equal(null, $record('conv-p1'), 'a manual wake is never recorded');
    if (class_exists(AutoWake::class)) {
        $rig->clear_calls();
        assert_equal(false, AutoWake::cancel('conv-p1', 'test'), 'cancel with no record: false');
        assert_equal([], $rig->calls(), 'cancel with no record makes no at call at all');
    }
    SessionStateService::record_claude_stop(['session_id' => 'conv-p1', 'last_assistant_message' => "## Status\nAll planned work is done."]);
    SidecarStore::delete_sidecar($P);
    SidecarStore::write_sidecar($P, ['workdir' => '/tmp/proj', 'spawned_at' => 1, 'agent_session_id' => 'conv-p1', 'agent' => 'claude', 'profile' => 'personal']);
    assert_equal('', $rig->removed(), 'a turn end and a delete_sidecar never remove the manual job');
    assert_equal(1, count($queueRows()), 'the manual job is still queued');

    echo "a wake with another prompt is not a manual reset wake\n";
    $clean();
    $other = SessionWakeService::schedule($P, $R + 60, 'Remember to run the tests when you wake.');
    assert_equal(true, $other['ok'] ?? null, 'a manual wake with its own prompt is queued');
    $ojob = (int)($other['job'] ?? 0);
    $r = $ensure($P);
    assert_equal([true, 'scheduled'], [$r['ok'] ?? null, $r['state'] ?? null], 'ensure still queues its own wake');
    assert_true(($r['job'] ?? $ojob) !== $ojob, 'a different job');
    assert_equal(2, count($queueRows()), 'two jobs queued');
    SessionStateService::record_claude_stop(['session_id' => 'conv-p1', 'last_assistant_message' => "## Status\nAll planned work is done."]);
    assert_equal(((int)($r['job'] ?? 0)) . "\n", $rig->removed(), 'the turn end removed only the automatic job');
    assert_equal(1, count($queueRows()), 'the other-prompt wake is still queued');

    echo "AutoWake::cancel\n";
    $clean();
    $rig->add(77, $R + 60, WakeRig::body("env -i 'HOME=/home/waketest' php sessioneer"));
    $rig->clear_calls();
    assert_true(class_exists(AutoWake::class), 'AutoWake exists');
    if (class_exists(AutoWake::class)) {
        assert_equal(false, AutoWake::cancel('conv-p1', 'no record'), 'no record: returns false');
        assert_equal([], $rig->calls(), 'no record: no at call of any kind, even with other jobs queued');
        assert_equal(0, count(array_filter($queueRows(), static fn (string $l): bool => !str_starts_with($l, '77'))), 'no record: the queue is as it was');

        $job = $arm();
        $rig->clear_calls();
        assert_equal(true, AutoWake::cancel('conv-p1', 'turn end'), 'with a pending job: true');
        assert_equal("{$job}\n", $rig->removed(), 'the job was removed');
        assert_equal(null, $record('conv-p1'), 'and the record forgotten');

        $job = $arm();
        file_put_contents($rig->dir . '/queue.txt', '');
        @unlink($rig->dir . '/jobs/' . $job);
        $rig->clear_calls();
        AutoWake::cancel('conv-p1', 'fired');
        assert_equal(0, $removes(), 'a job that already fired: no at -r');
        assert_equal(null, $record('conv-p1'), 'a job that already fired: the record is still forgotten');

        $arm();
        $other = $act(['action' => 'flow_schedule', 'agent' => 'claude', 'profile' => 'work', 'approved' => true, 'expected_reset_at' => $RW, 'session' => $W]);
        $ojob = (int)($other['job'] ?? 0);
        AutoWakeStore::put('conv-p1', $P, $ojob, $RW + 60);
        $rig->clear_calls();
        AutoWake::cancel('conv-p1', 'reused job id');
        assert_equal(0, $removes(), 'a record naming another conversation\'s job: that job is not removed');
        assert_true(str_contains((string)file_get_contents($rig->dir . '/queue.txt'), (string)$ojob), 'the other conversation\'s job is still queued');
        assert_equal(null, $record('conv-p1'), 'a record naming another conversation\'s job: forgotten');

        $arm();
        $wrongPrompt = SessionWakeService::schedule($P, $R + 120, 'Some other instruction.');
        $wjob = (int)($wrongPrompt['job'] ?? 0);
        AutoWakeStore::put('conv-p1', $P, $wjob, $R + 120);
        $rig->clear_calls();
        AutoWake::cancel('conv-p1', 'wrong prompt');
        assert_equal(0, $removes(), 'a record naming a job of the same conversation with another prompt: not removed');
        assert_true(str_contains((string)file_get_contents($rig->dir . '/queue.txt'), (string)$wjob), 'that job is still queued');
        assert_equal(null, $record('conv-p1'), 'and the record forgotten');

        $arm();
        touch($rig->dir . '/fail-r');
        $before = $errors();
        $threw = false;
        try {
            AutoWake::cancel('conv-p1', 'at -r fails');
        } catch (\Throwable) {
            $threw = true;
        }
        assert_equal(false, $threw, 'a failing at -r never throws');
        assert_equal(null, $record('conv-p1'), 'a failing at -r: the record is still forgotten');
        assert_true(strlen($errors()) > strlen($before), 'a failing at -r is logged with error_log');
        @unlink($rig->dir . '/fail-r');

        $arm();
        putenv('AT_BIN=' . $rig->root . '/no-such-at');
        $threw = false;
        try {
            AutoWake::cancel('conv-p1', 'no at binary');
        } catch (\Throwable) {
            $threw = true;
        }
        putenv('AT_BIN=' . $wrapper);
        assert_equal(false, $threw, 'a missing at binary never throws');
        assert_equal(null, $record('conv-p1'), 'a missing at binary: the record is forgotten');
    }

    echo "turn end: a Status cancels, waiting on other work and an empty Status keep\n";
    $cancelling = [
        'All planned work is done' => "## Result\nDone.\n\n## Status\nAll planned work is done.",
        'Safe to archive' => "## Status\nSafe to archive this session.",
        'Continue in this session' => "## Status\nContinue in this session: the second half remains.",
        'Continue in a different session' => "## Status\nContinue in a different session: the reviewer.",
        'Waiting on Andres' => "## Result\nNeeds a decision.\n\n## Status\nWaiting on Andres: pick an option.",
        'old format, last line' => "Finished the work.\nAll planned work is done.",
    ];
    $keeping = [
        'Waiting on other work' => "## Result\nQueued.\n\n## Status\nWaiting on other work: the quota resets.",
        'Waiting on other work, old format' => "Parked.\nWaiting on other work: the quota resets at 14:00.",
        'no Status, cut off' => 'I was reading the transcript and then the turn ended',
        'empty message' => '',
        'a result with no Status' => "## Result\nHalf done.",
    ];
    $stops = [
        'claude' => static fn (string $conv, string $text) => SessionStateService::record_claude_stop(['session_id' => $conv, 'last_assistant_message' => $text, 'cwd' => '/tmp/proj']),
        'codex' => static fn (string $conv, string $text) => SessionStateService::record_codex_stop($conv, ['last_assistant_message' => $text, 'cwd' => '/tmp/proj']),
    ];
    foreach ($stops as $agentName => $stop) {
        foreach ($cancelling as $label => $text) {
            $job = $arm();
            $rig->clear_calls();
            $stop('conv-p1', $text);
            assert_equal("{$job}\n", $rig->removed(), "{$agentName} stop, {$label}: the auto wake was removed");
            assert_equal(null, $record('conv-p1'), "{$agentName} stop, {$label}: the record is forgotten");
        }
        foreach ($keeping as $label => $text) {
            $job = $arm();
            $rig->clear_calls();
            $stop('conv-p1', $text);
            assert_equal('', $rig->removed(), "{$agentName} stop, {$label}: nothing was removed");
            assert_equal($job, $record('conv-p1')['job'] ?? null, "{$agentName} stop, {$label}: the record is kept");
            assert_true(str_contains((string)file_get_contents($rig->dir . '/queue.txt'), (string)$job), "{$agentName} stop, {$label}: the job is still queued");
        }
        $job = $arm();
        $stop('conv-other', "## Status\nAll planned work is done.");
        assert_equal($job, $record('conv-p1')['job'] ?? null, "{$agentName} stop: another conversation's turn end leaves this wake alone");
        $clean();
        $rig->clear_calls();
        $stop('conv-p1', "## Status\nAll planned work is done.");
        assert_equal([], $rig->calls(), "{$agentName} stop with no record: no at call at all");
    }

    echo "rotation cancels the source's automatic wake\n";
    $mkRot = static function (string $name, string $conv) use ($RW): void {
        SidecarStore::write_sidecar($name, ['workdir' => '/w/' . $name, 'agent_session_id' => $conv, 'agent' => 'claude', 'runtime' => 'headless', 'profile' => 'work']);
        SessionStatusStore::write_status($name, ['status' => 'idle', 'mode' => 'plan']);
    };
    $deps = static function (array $known, ?callable $launch = null): array {
        $n = 0;

        return [
            'clock' => static fn (): int => 2_000_000,
            'facts' => static fn (string $s, array $row): ?array => $known[$s] ?? null,
            'quota' => static fn (string $k): ?array => null,
            'receivers' => ['codex/main', 'claude/work'],
            'thresholds' => Thresholds::fromFile($GLOBALS['rig']->root . '/none.conf'),
            'launch' => static function (array $req) use (&$n, $launch): array {
                if ($launch !== null) {
                    return $launch($req);
                }
                $n++;
                $name = 'recv-' . $n . '-' . bin2hex(random_bytes(3));
                SidecarStore::write_sidecar($name, ['workdir' => $req['workdir'] ?? null, 'agent' => $req['agent'] ?? 'claude', 'runtime' => 'headless']);

                return ['ok' => true, 'name' => $name, 'message' => ''];
            },
            'runner' => static fn (string $command, string $conv): array => ['exit' => 0, 'stdout' => '[]'],
            'kill' => static fn (): array => ['ok' => true],
        ];
    };
    $facts = ['context_tokens' => 260000, 'idle_seconds' => 60, 'source' => ['agent' => 'claude', 'profile' => 'work', 'status' => 'idle']];
    /** Arms the automatic wake of a fresh work-profile source session and returns its job. */
    $armRot = function (string $name, string $conv) use ($clean, $mkRot, $ensure, $record): int {
        $clean();
        $mkRot($name, $conv);
        $r = $ensure($name);
        assert_equal([true, 'scheduled'], [$r['ok'] ?? null, $r['state'] ?? null], "{$name}: the automatic wake is queued (" . ($r['message'] ?? '') . ')');

        assert_true($record($conv) !== null, "{$name}: the wake is recorded");

        return (int)($r['job'] ?? 0);
    };
    $rot1 = ROT_CONV . '01';
    $job = $armRot('rot-src-1', $rot1);
    $r = FlowService::rotate(['session' => 'rot-src-1', 'handoff_id' => '123'], $deps(['rot-src-1' => $facts]));
    assert_equal(true, $r['ok'] ?? null, 'rotate succeeds (' . ($r['message'] ?? '') . ')');
    assert_equal("{$job}\n", $rig->removed(), 'rotate: the source\'s auto wake was removed');
    assert_equal(null, $record($rot1), 'rotate: the record is forgotten');

    $rot2 = ROT_CONV . '02';
    $job = $armRot('rot-src-2', $rot2);
    $rig->clear_calls();
    $r = FlowService::rotate(['session' => 'rot-src-2', 'handoff_id' => '123'], $deps(['rot-src-2' => $facts], static fn (array $req): array => ['ok' => false, 'name' => '', 'message' => 'no receiver']));
    assert_equal(false, $r['ok'] ?? null, 'a rotate whose launch fails: refused');
    assert_equal('', $rig->removed(), 'a failed rotate keeps the wake');
    assert_equal($job, $record($rot2)['job'] ?? null, 'a failed rotate keeps the record');

    $rot3 = ROT_CONV . '03';
    $job = $armRot('rot-src-3', $rot3);
    $r = FlowService::rotate(['session' => 'rot-src-3', 'handoff_id' => '123', 'dry_run' => true], $deps(['rot-src-3' => $facts]));
    assert_equal(true, $r['dry_run'] ?? null, 'a dry run');
    assert_equal('', $rig->removed(), 'a dry run keeps the wake');
    assert_equal($job, $record($rot3)['job'] ?? null, 'a dry run keeps the record');

    $rot4 = ROT_CONV . '04';
    $job = $armRot('rot-src-4', $rot4);
    SidecarStore::write_sidecar('rot-recv-4', ['workdir' => '/w/r4', 'agent_session_id' => ROT_CONV . '14', 'agent' => 'claude', 'runtime' => 'headless']);
    $r = FlowService::replaces(['receiver' => 'rot-recv-4', 'source' => 'rot-src-4'], $deps([]));
    assert_equal(true, $r['ok'] ?? null, 'replaces links the pair (' . ($r['message'] ?? '') . ')');
    assert_equal("{$job}\n", $rig->removed(), 'replaces: the source\'s auto wake was removed');
    assert_equal(null, $record($rot4), 'replaces: the record is forgotten');

    $rot5 = ROT_CONV . '05';
    $job = $armRot('rot-src-5', $rot5);
    $r = FlowService::replaces(['receiver' => 'no-such-receiver', 'source' => 'rot-src-5'], $deps([]));
    assert_equal(false, $r['ok'] ?? null, 'replaces with an unknown receiver: refused');
    assert_equal('', $rig->removed(), 'a refused replaces keeps the wake');
    assert_equal($job, $record($rot5)['job'] ?? null, 'a refused replaces keeps the record');

    echo "delete_sidecar cancels for the deleted row's conversation\n";
    $job = $arm();
    SidecarStore::delete_sidecar($P);
    assert_equal("{$job}\n", $rig->removed(), 'the auto wake was removed');
    assert_equal(null, $record('conv-p1'), 'and the record forgotten');
    SidecarStore::write_sidecar($P, ['workdir' => '/tmp/proj', 'spawned_at' => 1, 'agent_session_id' => 'conv-p1', 'agent' => 'claude', 'profile' => 'personal']);
    $job2 = $arm();
    SidecarStore::delete_sidecar($W);
    assert_equal('', $rig->removed(), 'deleting another session\'s sidecar leaves this wake alone');
    assert_equal($job2, $record('conv-p1')['job'] ?? null, 'and its record');
    SidecarStore::write_sidecar($W, ['workdir' => '/tmp/proj', 'spawned_at' => 1, 'agent_session_id' => 'conv-w1', 'agent' => 'claude', 'profile' => 'work']);
    $clean();
    $rig->clear_calls();
    SidecarStore::delete_sidecar('claude-headless-w2');
    SidecarStore::delete_sidecar('no-such-sidecar');
    SidecarStore::delete_sidecar($W);
    assert_equal([], $rig->calls(), 'a delete with no record (or no conversation) makes no at call at all');
    SidecarStore::write_sidecar($W, ['workdir' => '/tmp/proj', 'spawned_at' => 1, 'agent_session_id' => 'conv-w1', 'agent' => 'claude', 'profile' => 'work']);
    SidecarStore::write_sidecar('claude-headless-w2', ['workdir' => '/tmp/proj', 'spawned_at' => 1, 'agent' => 'claude']);

    echo "a manual wake that lands on an automatic job makes it manual\n";
    $job = $arm();
    assert_equal($job, $record('conv-p1')['job'] ?? null, 'recorded as automatic');
    $rig->clear_calls();
    $manual = $act(['action' => 'flow_schedule', 'agent' => 'claude', 'profile' => 'personal', 'approved' => true, 'expected_reset_at' => $R, 'session' => 'conv-p1']);
    assert_equal([true, true, $job], [$manual['ok'] ?? null, $manual['existing'] ?? null, $manual['job'] ?? null], 'the manual request dedupes onto the existing job');
    assert_equal(0, $creates(), 'no new job');
    assert_equal(null, $record('conv-p1'), 'the record is forgotten');
    if (class_exists(AutoWake::class)) {
        $rig->clear_calls();
        assert_equal(false, AutoWake::cancel('conv-p1', 'after manual'), 'cancel now finds no record');
        assert_equal([], $rig->calls(), 'and makes no at call');
    }
    SessionStateService::record_claude_stop(['session_id' => 'conv-p1', 'last_assistant_message' => "## Status\nAll planned work is done."]);
    assert_equal('', $rig->removed(), 'a turn end no longer removes it');
    assert_true(str_contains((string)file_get_contents($rig->dir . '/queue.txt'), (string)$job), 'the job is still queued');
    $again = $ensure($P);
    assert_equal([true, 'existing', true, $job], [$again['ok'] ?? null, $again['state'] ?? null, $again['manual'] ?? null, $again['job'] ?? null], 'a later ensure reports it as manual');

    echo "a manual wake that does not match leaves the automatic record alone\n";
    $job = $arm();
    $manualOther = $act(['action' => 'flow_schedule', 'agent' => 'claude', 'profile' => 'personal', 'approved' => true, 'expected_reset_at' => $R, 'handoff_id' => '55']);
    assert_equal([true, false], [$manualOther['ok'] ?? null, $manualOther['existing'] ?? null], 'a handoff schedule queues its own job');
    assert_equal($job, $record('conv-p1')['job'] ?? null, 'the automatic record is untouched');

    echo "concurrent ensures queue one job\n";
    $clean();
    file_put_contents($rig->root . '/child.php', "<?php\nrequire " . var_export(dirname(__DIR__) . '/host-agent/lib/Sessions.php', true) . ";\necho json_encode(dispatch_action(json_decode(\$argv[1], true)));\n");
    touch($rig->root . '/slow-t');
    $procs = [];
    $pipes = [];
    for ($n = 0; $n < 5; $n++) {
        $procs[] = proc_open(['php', $rig->root . '/child.php', json_encode(['action' => 'flow_auto_wake', 'session' => $P])], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$n]);
    }
    $replies = [];
    foreach ($procs as $n => $proc) {
        $replies[] = json_decode((string)stream_get_contents($pipes[$n][1]), true) ?: ['ok' => null, 'raw' => 'unparsable'];
        fclose($pipes[$n][1]);
        fclose($pipes[$n][2]);
        proc_close($proc);
    }
    @unlink($rig->root . '/slow-t');
    assert_equal(5, count(array_filter($replies, static fn (array $x): bool => ($x['ok'] ?? null) === true)), 'all five answer ok');
    assert_equal(1, count(array_filter($replies, static fn (array $x): bool => ($x['state'] ?? null) === 'scheduled')), 'exactly one scheduled it');
    assert_equal(4, count(array_filter($replies, static fn (array $x): bool => ($x['state'] ?? null) === 'existing')), 'the other four found it existing');
    assert_equal(1, count(array_unique(array_map(static fn (array $x): mixed => $x['job'] ?? null, $replies))), 'all name the same job');
    assert_equal(1, $creates(), 'at -t ran once');
    assert_equal(1, count($queueRows()), 'one row in the queue');

    echo "CLI --auto-wake against a fake host\n";
    $inSession = ['SESSIONEER_SELF' => 'cc-self', 'SESSIONEER_AGENT_SOCKET' => $fake->socket];
    $outside = ['SESSIONEER_SELF' => false, 'SESSIONEER_AGENT_SOCKET' => $fake->socket];
    $fake->reply(['ok' => true, 'state' => 'scheduled', 'job' => 12, 'at' => 1_900_000_060]);
    foreach (['inside a tracked session' => $inSession, 'outside any session' => $outside] as $label => $env) {
        $fake->reset();
        [$code, $out, $err] = $fake->run(['--auto-wake', 'claude-headless-p1', '--json'], $env);
        $reqs = $fake->requests();
        assert_equal(0, $code, "--json {$label}: exit 0 (stderr: " . trim($err) . ')');
        assert_equal(1, count($reqs), "--json {$label}: one request");
        assert_equal(['flow_auto_wake', 'claude-headless-p1'], [$reqs[0]['action'] ?? null, $reqs[0]['session'] ?? null], "--json {$label}: flow_auto_wake with the session");
        $json = json_decode($out, true);
        assert_equal([true, 'scheduled', 12, 1_900_000_060], [$json['ok'] ?? null, $json['state'] ?? null, $json['job'] ?? null, $json['at'] ?? null], "--json {$label}: prints the host reply");
    }
    $fake->reset();
    [$code, $out, $err] = $fake->run(['--auto-wake', 'conv-p1'], $inSession);
    $lines = array_values(array_filter(explode("\n", $out), static fn (string $l): bool => trim($l) !== ''));
    assert_equal(0, $code, 'plain: exit 0 (stderr: ' . trim($err) . ')');
    assert_equal(1, count($lines), 'plain: exactly one line on stdout');
    assert_equal('conv-p1', $fake->requests()[0]['session'] ?? null, 'plain: a conversation id is sent as the session');
    foreach (['none' => ['ok' => true, 'state' => 'none'], 'existing' => ['ok' => true, 'state' => 'existing', 'job' => 12, 'at' => 1_900_000_060], 'moved' => ['ok' => true, 'state' => 'moved', 'job' => 13, 'at' => 1_900_003_660], 'manual' => ['ok' => true, 'state' => 'existing', 'manual' => true, 'job' => 12, 'at' => 1_900_000_060]] as $label => $reply) {
        $fake->reply($reply);
        [$code, $out, $err] = $fake->run(['--auto-wake', 'claude-headless-p1'], $inSession);
        $lines = array_values(array_filter(explode("\n", $out), static fn (string $l): bool => trim($l) !== ''));
        assert_equal([0, 1], [$code, count($lines)], "plain, {$label}: exit 0 and one line (stderr: " . trim($err) . ')');
    }
    $fake->reply(['ok' => false, 'message' => 'atd is not running']);
    foreach ([[], ['--json']] as $extra) {
        [$code, $out, $err] = $fake->run(['--auto-wake', 'claude-headless-p1', ...$extra], $inSession);
        $label = $extra === [] ? 'plain' : '--json';
        assert_equal(1, $code, "ok:false, {$label}: exit 1");
        assert_contains('atd is not running', $err, "ok:false, {$label}: the host's message is on stderr");
    }
    [$code, $out] = $fake->run(['--auto-wake', 'claude-headless-p1'], $inSession);
    assert_equal('', $out, 'ok:false, plain: nothing on stdout');

    echo "CLI --auto-wake validation: nothing reaches the host\n";
    $fake->reply(['ok' => true, 'state' => 'none']);
    $bad = [
        'with --list' => ['--auto-wake', 'claude-headless-p1', '--list'],
        'with --wake-list' => ['--auto-wake', 'claude-headless-p1', '--wake-list'],
        'with --rotate' => ['--auto-wake', 'claude-headless-p1', '--rotate', '--handoff', '5'],
        'with --offer' => ['--auto-wake', 'claude-headless-p1', '--offer'],
        'with --resets' => ['--auto-wake', 'claude-headless-p1', '--resets'],
        'with --usage' => ['--auto-wake', 'claude-headless-p1', '--usage'],
        'with --schedule-reset' => ['--auto-wake', 'claude-headless-p1', '--schedule-reset', 'claude:personal', '--approve', '--handoff', '5'],
        'with --kill' => ['--auto-wake', 'claude-headless-p1', '--kill', 'claude-headless-p1'],
        'with --approve' => ['--auto-wake', 'claude-headless-p1', '--approve'],
    ];
    foreach ($bad as $label => $args) {
        $fake->reset();
        [$code, $out, $err] = $fake->run($args, $inSession);
        assert_equal(1, $code, "{$label}: exit 1");
        assert_true($err !== '', "{$label}: a message on stderr");
        assert_equal('', $out, "{$label}: nothing on stdout");
        assert_equal([], $fake->requests(), "{$label}: no request reached the host");
    }
    $fake->reset();
    [$code, $out, $err] = $fake->run(['--list', '--auto-wake', 'claude-headless-p1'], $inSession);
    assert_equal([1, ''], [$code, $out], 'the flag order does not matter: --list first, still refused');
    assert_contains('cannot be combined', $err, 'the refusal says the flags cannot be combined');
    foreach (['empty target' => ['--auto-wake', ''], 'no target' => ['--auto-wake']] as $label => $args) {
        $fake->reset();
        [$code, $out, $err] = $fake->run($args, $inSession);
        assert_true($code !== 0, "{$label}: non-zero exit");
        assert_equal('', $out, "{$label}: nothing on stdout");
        assert_equal([], $fake->requests(), "{$label}: no request reached the host");
    }
    $unreachable = $fake->run(['--auto-wake', 'claude-headless-p1'], ['SESSIONEER_SELF' => false, 'SESSIONEER_AGENT_SOCKET' => sys_get_temp_dir() . '/sessioneer-test-flow-auto-wake-missing.sock']);
    assert_equal(1, $unreachable[0], 'an unreachable host agent: exit 1');
    assert_contains('Cannot reach host agent', $unreachable[2], 'with the handled message');

    echo "CLI --auto-wake end to end on the real agent\n";
    $clean();
    $agent = start_harness(['php', dirname(__DIR__) . '/host-agent/agent.php'], $realSocket);
    $cli = static fn (array $args): array => $fake->run($args, ['SESSIONEER_SELF' => false, 'SESSIONEER_AGENT_SOCKET' => $realSocket, 'SESSIONEER_SESSION_NAME' => 'cc-leak-check']);
    [$code, $out, $err] = $cli(['--auto-wake', 'claude-headless-p1', '--json']);
    $reply = json_decode($out, true);
    assert_equal([0, true, 'scheduled', $R + 60], [$code, $reply['ok'] ?? null, $reply['state'] ?? null, $reply['at'] ?? null], 'queues the wake (stderr: ' . trim($err) . ')');
    assert_equal(1, $creates(), 'one at job');
    assert_equal($reply['job'] ?? 0, $record('conv-p1')['job'] ?? null, 'recorded');
    [$code, $out] = $cli(['--auto-wake', 'conv-p1', '--json']);
    $again = json_decode($out, true);
    assert_equal([0, 'existing', $reply['job'] ?? null], [$code, $again['state'] ?? null, $again['job'] ?? null], 'a repeat by conversation id is existing');
    assert_equal(1, $creates(), 'still one at job');
    [$code, $out] = $cli(['--auto-wake', 'claude-headless-p1']);
    assert_equal(0, $code, 'plain: exit 0');
    assert_equal(1, count(array_filter(explode("\n", $out), static fn (string $l): bool => trim($l) !== '')), 'plain: one line');
    [$code, $out, $err] = $cli(['--auto-wake', 'no-such-session']);
    assert_equal([1, ''], [$code, $out], 'an unknown session: exit 1, nothing on stdout');
    assert_true($err !== '', 'an unknown session: a message on stderr');
    touch($rig->dir . '/fail-l');
    $rig->clear_calls();
    $seedBuckets('work', ['session' => ['pct' => 95, 'resets_at' => $RW]]);
    [$code, $out, $err] = $cli(['--auto-wake', $W]);
    assert_equal([1, ''], [$code, $out], 'atq failing: exit 1, nothing on stdout');
    assert_true(preg_match('/atd|atq/', $err) === 1, 'atq failing: stderr names atd or atq');
    assert_equal(0, $creates(), 'atq failing: no job');
    @unlink($rig->dir . '/fail-l');
} finally {
    if ($agent !== null) {
        stop_harness($agent, $realSocket);
    }
    $fake->stop();
    $rig->cleanup();
}

test_exit();
