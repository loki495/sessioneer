<?php

declare(strict_types=1);

/** Isolated contract tests for scheduling selected sessions. WakeRig replaces at with a fake queue. */
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/lib/assert.php';
require_once __DIR__ . '/lib/wake_fixture.php';

use HostAgent\Services\SessionWakeService;
use HostAgent\Stores\SidecarStore;

$rig = new WakeRig('bulk-wake-schedule', 'UTC');
$name = 'claude-headless-bulk';
$conversation = 'bulk-conversation-original';
$now = 1_800_000_000;
$minute = intdiv($now, 60) * 60 + 7200;
$prompt = "Continue this work.\nCheck the result.";
SidecarStore::write_sidecar($name, ['workdir' => '/tmp/project', 'spawned_at' => 1, 'agent_session_id' => $conversation, 'agent' => 'claude', 'profile' => 'work']);
SidecarStore::write_sidecar('no-conversation', ['workdir' => '/tmp/project', 'spawned_at' => 1, 'agent' => 'claude']);

$created = static fn (): int => count(array_filter($rig->calls(), static fn (string $call): bool => str_starts_with($call, '-t ')));
$schedule = static fn (string $target, string $expected, int $when, string $text): array => SessionWakeService::schedule_once($target, $expected, $when, $text, $now);

try {
    if (!method_exists(SessionWakeService::class, 'schedule_once')) {
        assert_true(false, 'schedule_once implements the selected-session wake contract');
    } else {
        echo "A confirmed recipient is scheduled once\n";
        $first = $schedule($name, $conversation, $minute + 37, $prompt);
        assert_equal(true, $first['ok'] ?? null, 'the initial schedule succeeds');
        assert_equal($minute, $first['at'] ?? null, 'the requested time is normalized to the minute at executes');
        assert_true(is_int($first['job'] ?? null), 'the new job id is returned');
        assert_equal(1, $created(), 'the initial request creates one job');
        $second = $schedule($name, $conversation, $minute + 4, $prompt);
        assert_equal(true, $second['ok'] ?? null, 'a repeat in the same minute succeeds');
        assert_equal(true, $second['existing'] ?? null, 'a repeat explicitly reports the existing job');
        assert_equal($first['job'] ?? null, $second['job'] ?? null, 'a repeat returns the same job');
        assert_equal(1, $created(), 'a repeat creates no duplicate');
        $differentPrompt = $schedule($name, $conversation, $minute + 37, 'A different message');
        assert_equal(true, $differentPrompt['ok'] ?? null, 'a different message can be scheduled');
        $differentTime = $schedule($name, $conversation, $minute + 60, $prompt);
        assert_equal(true, $differentTime['ok'] ?? null, 'the same message at another minute can be scheduled');
        assert_equal(3, $created(), 'distinct requests each create a job');

        echo "Conversation identifiers are scoped to their agent\n";
        $rig->reset();
        SidecarStore::write_sidecar('opencode-bulk', ['workdir' => '/tmp/project', 'spawned_at' => 1, 'agent_session_id' => $conversation, 'agent' => 'opencode']);
        $claude = $schedule($name, $conversation, $minute, $prompt);
        $opencode = $schedule('opencode-bulk', $conversation, $minute, $prompt);
        assert_equal(true, $claude['ok'] ?? null, 'the Claude wake is scheduled');
        assert_equal(true, $opencode['ok'] ?? null, 'a different agent with the same conversation identifier is scheduled');
        assert_true(($claude['job'] ?? null) !== ($opencode['job'] ?? null), 'different agents do not share a job');
        assert_equal(2, $created(), 'one job is created for each agent');

        echo "Invalid or stale recipients and invalid schedules create nothing\n";
        $rig->reset();
        foreach ([
            'unknown session' => ['missing-session', $conversation, $minute, 'continue'],
            'missing conversation' => ['no-conversation', 'expected', $minute, 'continue'],
            'reused session name' => [$name, 'older-conversation', $minute, 'continue'],
            'empty expected conversation' => [$name, '', $minute, 'continue'],
            'empty prompt' => [$name, $conversation, $minute, '  '],
            'oversize prompt' => [$name, $conversation, $minute, str_repeat('x', SessionWakeService::MAX_PROMPT_CHARS + 1)],
            'current minute' => [$name, $conversation, intdiv($now, 60) * 60 + 59, 'continue'],
            'past minute' => [$name, $conversation, $now - 60, 'continue'],
            'beyond 30 days' => [$name, $conversation, $now + 31 * 86400, 'continue'],
        ] as $label => [$target, $expected, $when, $text]) {
            $result = $schedule($target, $expected, $when, $text);
            assert_equal(false, $result['ok'] ?? null, "{$label}: refused");
            assert_true(!isset($result['job']), "{$label}: no job returned");
        }
        assert_equal(0, $created(), 'all invalid requests leave the queue unchanged');
        $edge = $schedule($name, $conversation, $now + 30 * 86400, 'boundary');
        assert_equal(true, $edge['ok'] ?? null, 'exactly 30 days ahead is accepted');
        assert_equal(false, $schedule($name, $conversation, $now + 30 * 86400 + 1, 'boundary')['ok'] ?? null, 'one second beyond 30 days is refused');
        $rig->reset();
        SidecarStore::write_sidecar($name, ['workdir' => '/tmp/project', 'spawned_at' => 1, 'agent_session_id' => 'bulk-conversation-new', 'agent' => 'claude', 'profile' => 'work']);
        assert_equal(false, $schedule($name, $conversation, $minute, $prompt)['ok'] ?? null, 'rechecking identity detects a newly reused session name');
        assert_equal(0, $created(), 'identity change cannot queue a job');
        SidecarStore::write_sidecar($name, ['workdir' => '/tmp/project', 'spawned_at' => 1, 'agent_session_id' => $conversation, 'agent' => 'claude', 'profile' => 'work']);

        echo "Unknown queue contents fail closed\n";
        file_put_contents($rig->dir . '/fail-l', '');
        assert_equal(false, $schedule($name, $conversation, $minute, $prompt)['ok'] ?? null, 'unreadable queue refuses scheduling');
        assert_equal(0, $created(), 'unreadable queue never creates a job');
        $rig->reset();
        $rig->add(23, $minute, null);
        assert_equal(false, $schedule($name, $conversation, $minute, $prompt)['ok'] ?? null, 'an unreadable job at the requested time refuses scheduling');
        assert_equal(0, $created(), 'uninspectable matching-time job cannot cause a duplicate');
        $rig->reset();
        file_put_contents($rig->dir . '/queue.txt', "malformed nonempty queue entry\n");
        assert_equal(false, $schedule($name, $conversation, $minute, $prompt)['ok'] ?? null, 'a malformed nonempty queue cannot prove no duplicate exists');
        assert_equal(0, $created(), 'malformed queue output cannot cause a duplicate');

        echo "An ambiguous create result is never reported as a definite failure\n";
        $rig->reset();
        $uncertainAt = $rig->root . '/uncertain-at';
        file_put_contents($uncertainAt, "#!/bin/sh\nif [ \"\$1\" = -t ]; then " . escapeshellarg($rig->dir . '/at') . " \"\$@\" 2>/dev/null; exit \$?; fi\nexec " . escapeshellarg($rig->dir . '/at') . " \"\$@\"\n");
        chmod($uncertainAt, 0700);
        putenv('AT_BIN=' . $uncertainAt);
        $uncertain = $schedule($name, $conversation, $minute, $prompt);
        assert_equal(false, $uncertain['ok'] ?? null, 'the malformed successful at response cannot claim a definite success');
        assert_equal(true, $uncertain['unknown'] ?? null, 'the response explicitly says the outcome is unknown');
        assert_equal(1, $created(), 'the fake at actually created the job despite its malformed output');
        putenv('AT_BIN=' . $rig->dir . '/at');
        $checkedAgain = $schedule($name, $conversation, $minute, $prompt);
        assert_equal(true, $checkedAgain['ok'] ?? null, 'a deliberate later check can find the queued job');
        assert_equal(true, $checkedAgain['existing'] ?? null, 'the later check reports the existing job');
        assert_equal(1, $created(), 'the later check does not create a duplicate');

        echo "Repeated local DST minutes are refused before creating a job\n";
        $rig->reset();
        putenv('TZ=America/New_York');
        $firstRepeated = wake_epoch('2026-11-01 05:30:00', 'UTC');
        $secondRepeated = wake_epoch('2026-11-01 06:30:00', 'UTC');
        $dstNow = wake_epoch('2026-10-31 12:00:00', 'UTC');
        foreach (['first' => $firstRepeated, 'second' => $secondRepeated] as $label => $instant) {
            $result = SessionWakeService::schedule_once($name, $conversation, $instant, $prompt, $dstNow);
            assert_equal(false, $result['ok'] ?? null, "{$label} occurrence of the repeated local minute is refused");
            assert_true(!isset($result['job']), "{$label} occurrence returns no job id");
        }
        assert_equal(0, $created(), 'ambiguous local times never reach fake at creation');
        putenv('TZ=UTC');

        echo "Simultaneous equivalent requests create one job\n";
        $rig->reset();
        $wrapper = $rig->root . '/slow-at';
        file_put_contents($wrapper, "#!/bin/sh\nif [ \"\$1\" = -t ]; then sleep 0.3; fi\nexec " . escapeshellarg($rig->dir . '/at') . " \"\$@\"\n");
        chmod($wrapper, 0700);
        putenv('AT_BIN=' . $wrapper);
        $workerCode = 'require $argv[1]; echo json_encode(\\HostAgent\\Services\\SessionWakeService::schedule_once($argv[2], $argv[3], (int)$argv[4], $argv[5], (int)$argv[6]));';
        $command = [PHP_BINARY, '-r', $workerCode, dirname(__DIR__) . '/vendor/autoload.php', $name, $conversation, (string)($minute + 23), $prompt, (string)$now];
        $pipesA = $pipesB = [];
        $a = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipesA);
        $b = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipesB);
        if (!is_resource($a) || !is_resource($b)) {
            assert_true(false, 'both concurrent scheduling processes start');
            foreach ([[$a, $pipesA], [$b, $pipesB]] as [$process, $pipes]) {
                if (!is_resource($process)) { continue; }
                proc_terminate($process);
                foreach ($pipes as $pipe) { if (is_resource($pipe)) { fclose($pipe); } }
                proc_close($process);
            }
        } else {
            fclose($pipesA[0]); fclose($pipesB[0]);
            $outA = stream_get_contents($pipesA[1]); $outB = stream_get_contents($pipesB[1]);
            $errA = stream_get_contents($pipesA[2]); $errB = stream_get_contents($pipesB[2]);
            fclose($pipesA[1]); fclose($pipesA[2]); fclose($pipesB[1]); fclose($pipesB[2]);
            assert_equal(0, proc_close($a), 'first concurrent request exits successfully: ' . $errA);
            assert_equal(0, proc_close($b), 'second concurrent request exits successfully: ' . $errB);
            $ra = json_decode((string)$outA, true); $rb = json_decode((string)$outB, true);
            assert_equal(true, $ra['ok'] ?? null, 'first concurrent request succeeds');
            assert_equal(true, $rb['ok'] ?? null, 'second concurrent request succeeds');
            assert_equal($ra['job'] ?? null, $rb['job'] ?? null, 'both requests identify the same job');
            assert_equal(1, $created(), 'only one at job was created');
        }

        echo "A queued request rechecks identity after waiting for the scheduler lock\n";
        $rig->reset();
        $hold = $rig->root . '/hold-at';
        file_put_contents($hold, <<<'SH'
#!/bin/sh
if [ "$1" = -t ]; then
    touch "$(dirname "$0")/entered-create"
    n=0
    while [ ! -e "$(dirname "$0")/release-create" ] && [ "$n" -lt 100 ]; do
        sleep 0.05
        n=$((n + 1))
    done
fi
exec "$(dirname "$0")/at/at" "$@"
SH);
        chmod($hold, 0700);
        putenv('AT_BIN=' . $hold);
        $firstCommand = [PHP_BINARY, '-r', $workerCode, dirname(__DIR__) . '/vendor/autoload.php', $name, $conversation, (string)$minute, 'First distinct prompt', (string)$now];
        $secondCommand = [PHP_BINARY, '-r', $workerCode, dirname(__DIR__) . '/vendor/autoload.php', $name, $conversation, (string)$minute, 'Second distinct prompt', (string)$now];
        $firstPipes = $secondPipes = [];
        $firstProcess = proc_open($firstCommand, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $firstPipes);
        $secondProcess = null;
        try {
            $deadline = microtime(true) + 5;
            while (!is_file($rig->root . '/entered-create') && microtime(true) < $deadline) { usleep(20000); }
            if (!is_resource($firstProcess) || !is_file($rig->root . '/entered-create')) {
                assert_true(false, 'first request reaches the fake at creation step');
            } else {
                $secondProcess = proc_open($secondCommand, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $secondPipes);
                if (!is_resource($secondProcess)) {
                    assert_true(false, 'second scheduling process starts');
                } else {
                    usleep(250000);
                    assert_true((proc_get_status($secondProcess)['running'] ?? false) === true, 'second request waits while the first creates its job');
                    SidecarStore::write_sidecar($name, ['workdir' => '/tmp/project', 'spawned_at' => 1, 'agent_session_id' => 'bulk-conversation-new', 'agent' => 'claude', 'profile' => 'work']);
                    touch($rig->root . '/release-create');
                    fclose($secondPipes[0]);
                    $secondOutput = stream_get_contents($secondPipes[1]);
                    $secondError = stream_get_contents($secondPipes[2]);
                    fclose($secondPipes[1]); fclose($secondPipes[2]);
                    assert_equal(0, proc_close($secondProcess), 'waiting request exits cleanly: ' . $secondError);
                    $secondProcess = null;
                    $secondResult = json_decode((string)$secondOutput, true);
                    assert_equal(false, $secondResult['ok'] ?? null, 'waiting request refuses the newly reused session');
                }
            }
        } finally {
            touch($rig->root . '/release-create');
            foreach ([[$firstProcess, $firstPipes], [$secondProcess, $secondPipes]] as [$process, $pipes]) {
                if (!is_resource($process)) { continue; }
                foreach ($pipes as $pipe) { if (is_resource($pipe)) { fclose($pipe); } }
                proc_close($process);
            }
        }
        assert_equal(1, $created(), 'the request that waited did not schedule for the new conversation');

        echo "A bulk request waits for a matching ordinary wake already being created\n";
        $rig->reset();
        @unlink($rig->root . '/entered-create');
        @unlink($rig->root . '/release-create');
        SidecarStore::write_sidecar($name, ['workdir' => '/tmp/project', 'spawned_at' => 1, 'agent_session_id' => $conversation, 'agent' => 'claude', 'profile' => 'work']);
        $ordinaryCode = 'require $argv[1]; echo json_encode(\\HostAgent\\Services\\SessionWakeService::schedule($argv[2], (int)$argv[3], $argv[4], (int)$argv[5]));';
        $ordinaryCommand = [PHP_BINARY, '-r', $ordinaryCode, dirname(__DIR__) . '/vendor/autoload.php', $name, (string)$minute, $prompt, (string)$now];
        $bulkCommand = [PHP_BINARY, '-r', $workerCode, dirname(__DIR__) . '/vendor/autoload.php', $name, $conversation, (string)$minute, $prompt, (string)$now];
        $ordinaryPipes = $bulkPipes = [];
        $ordinary = proc_open($ordinaryCommand, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $ordinaryPipes);
        $bulk = null;
        try {
            $deadline = microtime(true) + 5;
            while (!is_file($rig->root . '/entered-create') && microtime(true) < $deadline) { usleep(20000); }
            if (!is_resource($ordinary) || !is_file($rig->root . '/entered-create')) {
                assert_true(false, 'ordinary wake reaches the fake creation step');
            } else {
                $bulk = proc_open($bulkCommand, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $bulkPipes);
                if (!is_resource($bulk)) {
                    assert_true(false, 'bulk scheduling process starts');
                } else {
                    usleep(250000);
                    assert_true((proc_get_status($bulk)['running'] ?? false) === true, 'bulk request waits for the in-flight ordinary wake');
                    touch($rig->root . '/release-create');
                    fclose($bulkPipes[0]);
                    $bulkOutput = stream_get_contents($bulkPipes[1]);
                    $bulkError = stream_get_contents($bulkPipes[2]);
                    fclose($bulkPipes[1]); fclose($bulkPipes[2]);
                    assert_equal(0, proc_close($bulk), 'bulk request exits cleanly: ' . $bulkError);
                    $bulk = null;
                    $bulkResult = json_decode((string)$bulkOutput, true);
                    assert_equal(true, $bulkResult['ok'] ?? null, 'bulk request succeeds');
                    assert_equal(true, $bulkResult['existing'] ?? null, 'bulk request returns the ordinary wake as existing');
                }
            }
        } finally {
            touch($rig->root . '/release-create');
            foreach ([[$ordinary, $ordinaryPipes], [$bulk, $bulkPipes]] as [$process, $pipes]) {
                if (!is_resource($process)) { continue; }
                foreach ($pipes as $pipe) { if (is_resource($pipe)) { fclose($pipe); } }
                proc_close($process);
            }
        }
        assert_equal(1, $created(), 'the waiting bulk request does not duplicate the ordinary wake');
        $ordinaryAgain = SessionWakeService::schedule($name, $minute, $prompt, $now);
        assert_equal(true, $ordinaryAgain['ok'] ?? null, 'a later ordinary wake remains permitted');
        assert_equal(2, $created(), 'ordinary scheduling retains its documented duplicate allowance');
    }
} finally {
    $rig->cleanup();
}

test_exit();
