<?php

declare(strict_types=1);

/** Reset-mode selected-session wakes using isolated stores, a fake Codex bridge and fake at. */
require __DIR__ . '/lib/multi_send.php';
require __DIR__ . '/lib/wake_fixture.php';
require __DIR__ . '/lib/harness.php';

$rig = new WakeRig('bulk-wake-reset', 'UTC');
$root = ms_env('bulk-wake-reset');
putenv('TZ=UTC');
putenv('SESSIONEER_ATD_CHECK_CMD=true');
putenv('HEADLESS_SYNC_SECONDS=3600');
putenv('CODEX_BRIDGE_SOCKET=' . $root . '/codex-bridge.sock');
require_once dirname(__DIR__) . '/host-agent/lib/Sessions.php';

use HostAgent\Services\Config;
use HostAgent\Services\SessionWakeService;
use HostAgent\Stores\GlobalStateStore;
use HostAgent\Stores\SidecarStore;

$now = time();
$personalEarly = $now + 3600 + 13;
$personalLate = $now + 7200 + 10;
$workEarly = $now + 4800 + 17;
$workLate = $now + 9000 + 3;
$codexEarly = $now + 6000 + 11;
$codexLate = $now + 10000 + 25;
$wakeAt = static fn (int $reset): int => intdiv($reset + 119, 60) * 60;
$quotaFile = $root . '/codex-quota.json';
$bridgeScript = $root . '/codex-fixture.php';
file_put_contents($bridgeScript, <<<'PHP'
<?php
$request = json_decode((string)fgets(STDIN), true);
if (($request['method'] ?? '') === 'account/rateLimits/read') {
    echo (string)file_get_contents($argv[1]), "\n";
} else {
    echo json_encode(['ok' => false, 'message' => 'fixture does not expose other bridge methods']), "\n";
}
PHP);
$setCodex = static function (?int $primary, ?int $secondary) use ($quotaFile): void {
    $limits = [];
    if ($primary !== null) { $limits['primary'] = ['usedPercent' => 100, 'resetsAt' => $primary]; }
    if ($secondary !== null) { $limits['secondary'] = ['usedPercent' => 100, 'resetsAt' => $secondary]; }
    file_put_contents($quotaFile, json_encode(['ok' => true, 'result' => ['rateLimits' => $limits]]));
};
$setCodex($codexEarly, $codexLate);
$bridge = start_harness([PHP_BINARY, $bridgeScript, $quotaFile], $root . '/codex-bridge.sock');
$GLOBALS['__ms_processes'][] = $bridge;

$setClaude = static function (?string $profile, array $buckets): void {
    GlobalStateStore::write(Config::quota_live_state_key($profile), ['captured_at' => time()] + $buckets);
};
$setClaude(null, ['session' => ['pct' => 100, 'resets_at' => $personalEarly], 'week_all' => ['pct' => 100, 'resets_at' => $personalLate]]);
$setClaude('work', ['session' => ['pct' => 95, 'resets_at' => $workEarly], 'week_all' => ['pct' => 98, 'resets_at' => $workLate]]);

$personal = ms_claude($root, ['status' => 'idle']);
$work = ms_claude($root, ['status' => 'idle'], ['profile' => 'work']);
$codex = 'aaaaaaaa-0000-4000-8000-000000000099';
inbox_make_session($root, $codex, $codex, [], ['status' => 'idle'], ['agent' => 'codex', 'profile' => null]);
GlobalStateStore::write('codex_headless_sessions_sync', ['last_sync' => time()]);
$personalId = (string)(SidecarStore::read_sidecar($personal)['agent_session_id'] ?? '');
$workId = (string)(SidecarStore::read_sidecar($work)['agent_session_id'] ?? '');
$check = static fn (array $names): array => dispatch_action(['action' => 'bulk_wake_check', 'sessions' => $names]);
$schedule = static fn (array $request): array => dispatch_action(['action' => 'bulk_wake_schedule'] + $request);
$creates = static fn (): int => count(array_filter($rig->calls(), static fn (string $call): bool => str_starts_with($call, '-t ')));
$text = "Wake up and compare results.\nThen report.";
$requestFor = static fn (string $session, string $conversation, string $agent, string $profile, int $reset, int $at, string $message): array => [
    'mode' => 'reset', 'session' => $session, 'conversation' => $conversation,
    'expected_agent' => $agent, 'expected_profile' => $profile, 'expected_reset' => $reset, 'at' => $at, 'text' => $message,
];
$personalRequest = $requestFor($personal, $personalId, 'claude', 'personal', $personalLate, $wakeAt($personalLate), $text);
$workRequest = $requestFor($work, $workId, 'claude', 'work', $workEarly, $wakeAt($workEarly), $text);
$codexRequest = $requestFor($codex, $codex, 'codex', 'default', $codexLate, $wakeAt($codexLate), $text);

try {
    inbox_group('fresh checks return each session account and the correct reset', static function () use ($check, $personal, $work, $codex, $personalLate, $workEarly, $codexLate, $wakeAt, $creates): void {
        $reply = $check([$personal, $work, $codex]);
        assert_equal(true, $reply['ok'] ?? null, 'check succeeds');
        $rows = array_column($reply['rows'] ?? [], null, 'session');
        assert_equal(['agent' => 'claude', 'profile' => 'personal', 'reset_at' => $personalLate, 'wake_at' => $wakeAt($personalLate)], $rows[$personal]['reset'] ?? null, 'blank Claude account maps to personal and selects the latest exhausted reset');
        assert_equal(['agent' => 'claude', 'profile' => 'work', 'reset_at' => $workEarly, 'wake_at' => $wakeAt($workEarly)], $rows[$work]['reset'] ?? null, 'work selects its own earliest future reset when no window is exhausted');
        assert_equal(['agent' => 'codex', 'profile' => 'default', 'reset_at' => $codexLate, 'wake_at' => $wakeAt($codexLate)], $rows[$codex]['reset'] ?? null, 'Codex maps to default and uses its own latest exhausted reset');
        assert_equal(0, $creates(), 'checking does not schedule any jobs');
    });

    inbox_group('each reset request schedules its own account and exact custom message', static function () use ($rig, $schedule, $personalRequest, $workRequest, $codexRequest, $personalLate, $workEarly, $codexLate, $wakeAt, $text, $creates): void {
        $rig->reset();
        foreach (['personal' => [$personalRequest, $personalLate], 'work' => [$workRequest, $workEarly], 'codex' => [$codexRequest, $codexLate]] as $label => [$request, $reset]) {
            $reply = $schedule($request);
            assert_equal(true, $reply['ok'] ?? null, "{$label}: scheduled");
            assert_equal($wakeAt($reset), $reply['at'] ?? null, "{$label}: reports the actual reset plus one minute rounded up");
            $script = (string)@file_get_contents($rig->dir . '/jobs/' . ($reply['job'] ?? 'missing'));
            assert_contains(escapeshellarg($text), $script, "{$label}: the custom message is preserved in the fake job");
        }
        assert_equal(3, $creates(), 'three accounts create three jobs');
        $repeat = $schedule($personalRequest);
        assert_equal(true, $repeat['ok'] ?? null, 'repeated reset request succeeds');
        assert_equal(true, $repeat['existing'] ?? null, 'repeated reset request reports the existing job');
        assert_equal(3, $creates(), 'repeat creates no duplicate');
    });

    inbox_group('missing, stale or substituted account data never schedules', static function () use ($rig, $schedule, $personalRequest, $personal, $workId, $personalLate, $wakeAt, $text, $requestFor, $creates): void {
        $rig->reset();
        $bad = [
            'missing agent' => array_diff_key($personalRequest, ['expected_agent' => true]),
            'missing profile' => array_diff_key($personalRequest, ['expected_profile' => true]),
            'missing checked reset' => array_diff_key($personalRequest, ['expected_reset' => true]),
            'wrong agent' => ['expected_agent' => 'codex'] + $personalRequest,
            'wrong profile' => ['expected_profile' => 'work'] + $personalRequest,
            'unknown profile' => ['expected_profile' => 'other'] + $personalRequest,
            'other conversation' => $requestFor($personal, $workId, 'claude', 'personal', $personalLate, $wakeAt($personalLate), $text),
            'old reset' => ['expected_reset' => $personalLate - 121] + $personalRequest,
            'altered wake time' => ['at' => $wakeAt($personalLate) + 3600] + $personalRequest,
        ];
        foreach ($bad as $label => $request) {
            assert_equal(false, $schedule($request)['ok'] ?? null, "{$label}: refused");
        }
        assert_equal(0, $creates(), 'stale or tampered fields create no jobs');
    });

    inbox_group('changed or absent quota is rechecked on scheduling', static function () use ($rig, $setClaude, $schedule, $personalRequest, $personal, $personalId, $personalEarly, $personalLate, $wakeAt, $requestFor, $text, $creates): void {
        $rig->reset();
        $setClaude(null, ['session' => ['pct' => 100, 'resets_at' => $personalLate + 121]]);
        assert_equal(false, $schedule($personalRequest)['ok'] ?? null, 'reset drift beyond 120 seconds is refused');
        $setClaude(null, []);
        assert_equal(false, $schedule($personalRequest)['ok'] ?? null, 'missing quota reset is refused');
        $setClaude(null, ['session' => ['pct' => 100, 'resets_at' => time() - 30]]);
        assert_equal(false, $schedule($personalRequest)['ok'] ?? null, 'past quota reset is refused');
        assert_equal(0, $creates(), 'missing and changed resets queue nothing');
        $drifted = $personalLate + 120;
        $setClaude(null, ['session' => ['pct' => 100, 'resets_at' => $drifted]]);
        $reply = $schedule($personalRequest);
        assert_equal(true, $reply['ok'] ?? null, 'rolling drift at the 120-second tolerance is accepted');
        assert_equal($wakeAt($drifted), $reply['at'] ?? null, 'accepted drift schedules the current reset, not the old time');
        $rig->reset();
        $earlier = $personalLate - 120;
        $setClaude(null, ['session' => ['pct' => 100, 'resets_at' => $earlier]]);
        $reply = $schedule($personalRequest);
        assert_equal(true, $reply['ok'] ?? null, 'negative rolling drift at the 120-second tolerance is accepted');
        assert_equal($wakeAt($earlier), $reply['at'] ?? null, 'negative drift also schedules the current reset');
        $setClaude(null, ['session' => ['pct' => 100, 'resets_at' => $personalEarly], 'week_all' => ['pct' => 100, 'resets_at' => $personalLate]]);
    });

    inbox_group('missing resets appear as null, not a different account reset', static function () use ($setCodex, $setClaude, $check, $personal, $work, $codex, $personalEarly, $personalLate, $codexEarly, $codexLate): void {
        $setClaude('work', []);
        $setCodex(null, null);
        $rows = array_column($check([$personal, $work, $codex])['rows'] ?? [], null, 'session');
        assert_true(is_array($rows[$personal]['reset'] ?? null), 'personal account still has a reset');
        assert_true(array_key_exists('reset', $rows[$work] ?? []) && $rows[$work]['reset'] === null, 'work has no reset rather than inheriting personal');
        assert_true(array_key_exists('reset', $rows[$codex] ?? []) && $rows[$codex]['reset'] === null, 'Codex has no reset rather than inheriting Claude');
        $setClaude('work', ['session' => ['pct' => 95, 'resets_at' => time() + 4800]]);
        $setCodex($codexEarly, $codexLate);
        $setClaude(null, ['session' => ['pct' => 100, 'resets_at' => $personalEarly], 'week_all' => ['pct' => 100, 'resets_at' => $personalLate]]);
    });

    inbox_group('service failures and uncertain results remain visible', static function () use ($rig, $schedule, $personalRequest, $creates): void {
        $rig->reset();
        putenv('SESSIONEER_ATD_CHECK_CMD=false');
        $noDaemon = $schedule($personalRequest);
        assert_equal(false, $noDaemon['ok'] ?? null, 'a stopped fake atd is refused');
        assert_equal(0, $creates(), 'a stopped fake atd cannot create a job');
        putenv('SESSIONEER_ATD_CHECK_CMD=true');
        file_put_contents($rig->dir . '/fail-l', '');
        $badQueue = $schedule($personalRequest);
        assert_equal(false, $badQueue['ok'] ?? null, 'an unreadable fake queue is refused');
        assert_equal(0, $creates(), 'an unreadable queue cannot create a job');
        $rig->reset();
        $uncertain = $rig->root . '/uncertain-at';
        file_put_contents($uncertain, "#!/bin/sh\nif [ \"\$1\" = -t ]; then " . escapeshellarg($rig->dir . '/at') . " \"\$@\" 2>/dev/null; exit \$?; fi\nexec " . escapeshellarg($rig->dir . '/at') . " \"\$@\"\n");
        chmod($uncertain, 0700);
        putenv('AT_BIN=' . $uncertain);
        $reply = $schedule($personalRequest);
        assert_equal(false, $reply['ok'] ?? null, 'malformed successful fake at output is not reported as success');
        assert_equal(true, $reply['unknown'] ?? null, 'the host action preserves the uncertain outcome');
        assert_equal(1, $creates(), 'the fake at did create a job despite its malformed reply');
        putenv('AT_BIN=' . $rig->dir . '/at');
    });

    inbox_group('reset and account are rechecked after waiting for the scheduling lock', static function () use ($rig, $root, $personal, $personalRequest, $personalEarly, $personalLate, $setClaude, $creates): void {
        foreach (['reset', 'account'] as $change) {
            $rig->reset();
            $entered = $root . '/lock-entered';
            $release = $root . '/lock-release';
            @unlink($entered); @unlink($release);
            $lockerCode = <<<'PHP'
require $argv[1];
\HostAgent\Services\SessionWakeService::with_schedule_lock(function () use ($argv) {
    touch($argv[2]);
    $deadline = microtime(true) + 5;
    while (!file_exists($argv[3]) && microtime(true) < $deadline) usleep(20000);
    return ['ok' => true];
});
PHP;
            $workerCode = 'require $argv[1]; echo json_encode(dispatch_action(json_decode($argv[2], true)));';
            $lockerPipes = $workerPipes = [];
            $locker = proc_open([PHP_BINARY, '-r', $lockerCode, dirname(__DIR__) . '/vendor/autoload.php', $entered, $release], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $lockerPipes);
            $worker = null;
            $original = SidecarStore::read_sidecar($personal);
            try {
                $deadline = microtime(true) + 5;
                while (!file_exists($entered) && microtime(true) < $deadline) { usleep(20000); }
                if (!is_resource($locker) || !file_exists($entered)) {
                    assert_true(false, "{$change}: fixture acquires scheduling lock");
                    continue;
                }
                $worker = proc_open([PHP_BINARY, '-r', $workerCode, dirname(__DIR__) . '/host-agent/lib/Sessions.php', (string)json_encode(['action' => 'bulk_wake_schedule'] + $personalRequest)], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $workerPipes);
                if (!is_resource($worker)) {
                    assert_true(false, "{$change}: request process starts");
                    continue;
                }
                usleep(250000);
                assert_true((proc_get_status($worker)['running'] ?? false) === true, "{$change}: request waits for the lock");
                if ($change === 'reset') {
                    $setClaude(null, ['session' => ['pct' => 100, 'resets_at' => $personalLate + 121]]);
                } else {
                    SidecarStore::write_sidecar($personal, ['profile' => 'work'] + $original);
                }
                touch($release);
                fclose($workerPipes[0]);
                $output = stream_get_contents($workerPipes[1]);
                $error = stream_get_contents($workerPipes[2]);
                fclose($workerPipes[1]); fclose($workerPipes[2]);
                assert_equal(0, proc_close($worker), "{$change}: request exits cleanly: {$error}");
                $worker = null;
                $result = json_decode((string)$output, true);
                assert_equal(false, $result['ok'] ?? null, "{$change}: stale checked data is refused after the lock");
                assert_equal(0, $creates(), "{$change}: no job is created");
            } finally {
                touch($release);
                foreach ([[$locker, $lockerPipes], [$worker, $workerPipes]] as [$process, $pipes]) {
                    if (!is_resource($process)) { continue; }
                    foreach ($pipes as $pipe) { if (is_resource($pipe)) { fclose($pipe); } }
                    proc_close($process);
                }
                if (is_array($original)) { SidecarStore::write_sidecar($personal, $original); }
                $setClaude(null, ['session' => ['pct' => 100, 'resets_at' => $personalEarly], 'week_all' => ['pct' => 100, 'resets_at' => $personalLate]]);
            }
        }
    });

    inbox_group('concurrent matching reset requests queue one job', static function () use ($rig, $root, $personalRequest, $creates): void {
        $rig->reset();
        $worker = 'require $argv[1]; echo json_encode(dispatch_action(json_decode($argv[2], true)));';
        $command = [PHP_BINARY, '-r', $worker, dirname(__DIR__) . '/host-agent/lib/Sessions.php', (string)json_encode(['action' => 'bulk_wake_schedule'] + $personalRequest)];
        $pipesA = $pipesB = [];
        $a = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipesA);
        $b = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipesB);
        if (!is_resource($a) || !is_resource($b)) {
            assert_true(false, 'both worker processes start');
            foreach ([[$a, $pipesA], [$b, $pipesB]] as [$process, $pipes]) {
                if (!is_resource($process)) { continue; }
                proc_terminate($process);
                foreach ($pipes as $pipe) { if (is_resource($pipe)) { fclose($pipe); } }
                proc_close($process);
            }
            return;
        }
        fclose($pipesA[0]); fclose($pipesB[0]);
        $outA = stream_get_contents($pipesA[1]); $outB = stream_get_contents($pipesB[1]);
        $errA = stream_get_contents($pipesA[2]); $errB = stream_get_contents($pipesB[2]);
        fclose($pipesA[1]); fclose($pipesA[2]); fclose($pipesB[1]); fclose($pipesB[2]);
        assert_equal(0, proc_close($a), 'first worker exits cleanly: ' . $errA);
        assert_equal(0, proc_close($b), 'second worker exits cleanly: ' . $errB);
        $ra = json_decode((string)$outA, true); $rb = json_decode((string)$outB, true);
        assert_equal(true, $ra['ok'] ?? null, 'first request succeeds');
        assert_equal(true, $rb['ok'] ?? null, 'second request succeeds');
        assert_equal($ra['job'] ?? null, $rb['job'] ?? null, 'both requests return the same job');
        assert_equal(1, $creates(), 'one fake at job is created');
    });
} finally {
    stop_harness($bridge, $root . '/codex-bridge.sock');
    $rig->cleanup();
}

test_exit();
