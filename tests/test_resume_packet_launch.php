<?php

declare(strict_types=1);

/**
 * `launch_resume_packet` with launch=true (the explicit `sessioneer --resume-packet ID --launch`): the
 * packet becomes the first prompt of a new headless Claude session bound to the step (task_id), in the
 * checkpoint's workdir unless the request names one, with model, effort, profile, starting_mode and from
 * passed through. Refusals leave no session behind. Served by a REAL ClaudeHeadlessManager driving the
 * scripted tests/fixtures/fake_claude_stream and a stub SESSIONEER_STEP_CMD (tests/fixtures/step_cmd.php);
 * never spawns the real `claude`, never touches a real Dibs, never billable.
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/lib/assert.php';
require_once __DIR__ . '/lib/claude_headless.php';

$root = sys_get_temp_dir() . '/sessioneer-test-resume-launch-' . getmypid();
@mkdir($root . '/home/.claude/projects', 0700, true);
@mkdir($root . '/work', 0700, true);

$realTmuxSocket = \HostAgent\Services\Config::tmux_socket();
$realSidecarDir = \HostAgent\Services\Config::sidecar_dir();

foreach ([
    'TMUX_SOCKET' => $root . '/tmux/socket',
    'CLAUDE_BIN' => __DIR__ . '/fixtures/fake_claude',
    'CACHE_DIR' => $root . '/cache',
    'SIDECAR_DIR' => $root . '/sidecars',
    'SESSION_LIST_CACHE_TTL_SECONDS' => '0',
    'OPENCODE_SERVE_URL' => 'http://127.0.0.1:1',
    'OPENCODE_DB_PATH' => $root . '/no-opencode.db',
    'CODEX_BRIDGE_SOCKET' => $root . '/no-codex-bridge.sock',
    'STEP_STUB_STDOUT' => $root . '/step.out',
    'STEP_STUB_LOG' => $root . '/step.log',
    'GIT_CONFIG_NOSYSTEM' => '1',
] as $key => $value) {
    putenv("{$key}={$value}");
}

if (\HostAgent\Services\Config::tmux_socket() === $realTmuxSocket || \HostAgent\Services\Config::sidecar_dir() === $realSidecarDir) {
    fwrite(STDERR, "REFUSING TO RUN: configuration resolves to the real host.\n");
    exit(1);
}

@mkdir((string)getenv('SIDECAR_DIR'), 0700, true);
@mkdir((string)getenv('CACHE_DIR'), 0700, true);
@mkdir(dirname((string)getenv('TMUX_SOCKET')), 0700, true);
putenv('HOME_ROOT=' . $root . '/home');
putenv('CLAUDE_HEADLESS_SOCKET=' . $root . '/mgr.sock');

require_once dirname(__DIR__) . '/host-agent/lib/Sessions.php';

use HostAgent\Stores\SessionStatusStore;
use HostAgent\Stores\SidecarStore;

/** @var array<int, array{proc: resource, sock: string, log: string, fake: string}> $managers */
$managers = [];

/** @var array<int, string> $made */
$made = [];

register_shutdown_function(static function () use (&$managers, &$made, $root): void {
    foreach ($managers as $m) {
        if (is_resource($m['proc'])) {
            @proc_terminate($m['proc'], SIGTERM);
            usleep(300000);
            @proc_terminate($m['proc'], SIGKILL);
            @proc_close($m['proc']);
        }
    }

    foreach ($made as $name) {
        SidecarStore::delete_sidecar($name);
        SessionStatusStore::delete_status($name);
    }

    exec('rm -rf ' . escapeshellarg($root));
});

/** @param array<string, mixed> $request @return array<string, mixed> */
function launch(array $request): array
{
    return dispatch_action(['action' => 'launch'] + $request);
}

function status_of(string $name): string
{
    return (string)(dispatch_action(['action' => 'session_detail', 'session' => $name])['status'] ?? '?');
}


foreach (['SESSIONEER_STEP_CMD', 'SESSIONEER_STEP_CMD_TIMEOUT_SECONDS', 'SESSIONEER_DROPPED_CMD', 'STEP_STUB_EXIT', 'STEP_STUB_SLEEP'] as $key) {
    putenv($key);
}

const STEP_ID = 2886;

/** @param array<string, mixed> $request @return array<string, mixed> */
function resume(array $request): array
{
    return dispatch_action($request + ['action' => 'launch_resume_packet', 'step_id' => STEP_ID]);
}

function set_step(?string $workdir, array $over = [], int $exit = 0): void
{
    $state = $workdir === null ? 'No checkpoint with a workdir here.' : "Checkpoint.\n\nState:\n  task_id: " . STEP_ID . "\n  workdir: {$workdir}\n  next_command: continue\n";
    $doc = $over + ['id' => STEP_ID, 'title' => 'Resume me', 'state' => 'OPEN',
        'step' => ['doneWhen' => 'it works', 'evidence' => 'tests', 'filesLikely' => ['bin/sessioneer']],
        'comments' => ['items' => [['id' => 1, 'body' => $state, 'createdAt' => '2026-12-15T01:00:00Z']]]];
    file_put_contents((string)getenv('STEP_STUB_STDOUT'), json_encode($doc));
    putenv('SESSIONEER_STEP_CMD=' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/fixtures/step_cmd.php'));
    putenv($exit === 0 ? 'STEP_STUB_EXIT' : "STEP_STUB_EXIT={$exit}");
}

function session_count(): int
{
    return count(SidecarStore::list_runtime_sidecars('headless'));
}

function spawn_argv(array $m): array
{
    $all = array_values(array_filter(fake_log($m), static fn (array $r): bool => isset($r['argv'])));

    return $all[count($all) - 1]['argv'] ?? [];
}

$m = start_manager($root, 'mgr');
$wt = $root . '/work/step-worktree';
$override = $root . '/work/override';
@mkdir($wt, 0700, true);
@mkdir($override, 0700, true);
set_step($wt);

echo "Without launch nothing starts\n";
assert_true(class_exists(HostAgent\Launch\ResumePacketService::class), 'HostAgent\Launch\ResumePacketService exists');
foreach ([[], ['launch' => false], ['launch' => 'yes-please'], ['launch' => 1], ['launch' => 'true']] as $extra) {
    $reply = resume($extra);
    assert_equal(true, $reply['ok'] ?? null, 'request ' . json_encode($extra) . ': a packet is returned' . (($reply['ok'] ?? false) === true ? '' : ' - got ' . json_encode($reply)));
    assert_true(is_string($reply['packet'] ?? null) && str_starts_with($reply['packet'], 'Continue from the handoff in Dibs task ' . STEP_ID . '. Resume me'), 'request ' . json_encode($extra) . ': the packet opens with the continuation sentence');
    assert_true(!isset($reply['name']), 'request ' . json_encode($extra) . ': no session name, since only launch === true launches');
}
assert_equal(0, session_count(), 'no session was created');
assert_equal([], array_filter(fake_log($m), static fn (array $r): bool => isset($r['argv'])), 'and no process was spawned');

echo "Refusals leave no session behind\n";
foreach ([
    'no workdir in the checkpoint and none given' => [static fn () => set_step(null), [], 'workdir'],
    'a missing workdir in the request' => [static fn () => set_step($wt), ['workdir' => $root . '/nope'], 'workdir'],
    'a relative workdir in the request' => [static fn () => set_step($wt), ['workdir' => 'relative'], 'workdir'],
    'a checkpoint workdir that no longer exists' => [static fn () => set_step($root . '/work/gone'), [], 'workdir'],
    'a failing step command' => [static fn () => set_step($wt, [], 3), [], null],
    'a step that is not open' => [static fn () => set_step($wt, ['state' => 'CLOSED']), [], null],
    'an unknown effort' => [static fn () => set_step($wt), ['effort' => 'extreme'], 'effort'],
    'an unsafe step id' => [static fn () => set_step($wt), ['step_id' => '5; touch /tmp/x'], null],
] as $label => [$arrange, $extra, $needle]) {
    $arrange();
    $reply = resume(['launch' => true] + $extra);
    assert_equal(false, $reply['ok'] ?? null, "{$label}: refused");
    assert_true(!preg_match('/unknown action/i', (string)($reply['message'] ?? '')) && is_string($reply['message'] ?? null) && $reply['message'] !== '', "{$label}: a message says why");
    if ($needle !== null) {
        assert_contains($needle, (string)$reply['message'], "{$label}: the message names the cause");
    }
    assert_equal(0, session_count(), "{$label}: no session exists");
}
set_step($wt);

echo "Launch\n";
$parentReply = dispatch_action(['action' => 'launch', 'prompt' => 'parent words', 'workdir' => $override]);
$parentName = (string)($parentReply['name'] ?? '');
$made[] = $parentName;
assert_true((bool)wait_until(static fn (): bool => status_of($parentName) === 'idle' && has_result($m, 'echo: parent words')), 'a tracked parent session exists');
$parentConv = (string)(dispatch_action(['action' => 'session_detail', 'session' => $parentName])['agent_session_id'] ?? '');
$launched = resume(['launch' => true, 'model' => 'haiku', 'effort' => 'high', 'starting_mode' => 'plan', 'from' => $parentName]);
assert_equal(true, $launched['ok'] ?? null, 'launch succeeds' . (($launched['ok'] ?? false) === true ? '' : ' - got ' . json_encode($launched)));
$name = (string)($launched['name'] ?? '');
$made[] = $name;
assert_true($name !== '' && $name !== $parentName, 'the reply names the new session');
assert_true(is_string($launched['packet'] ?? null) && str_starts_with($launched['packet'], 'Continue from the handoff in Dibs task ' . STEP_ID . '. Resume me'), 'and still carries the packet');
$sidecar = SidecarStore::read_sidecar($name) ?? [];
assert_equal(STEP_ID, (int)($sidecar['task_id'] ?? 0), 'the session is bound to the step (task_id)');
assert_equal($wt, $sidecar['workdir'] ?? null, 'in the checkpoint workdir');
assert_equal('claude', $sidecar['agent'] ?? null, 'as a Claude session');
assert_equal('headless', $sidecar['runtime'] ?? null, 'headless');
assert_equal('high', $sidecar['effort'] ?? null, 'with the requested effort');
assert_true((bool)wait_until(static fn (): bool => status_of($name) === 'idle' && has_result($m, 'echo: Continue from the handoff in Dibs task ' . STEP_ID . '. Resume me')), 'the packet is delivered as the first prompt');
$argv = spawn_argv($m);
assert_equal(['--model', 'haiku'], array_slice($argv, (int)array_search('--model', $argv, true), 2), 'the process is started with the requested model');
assert_equal(['--effort', 'high'], array_slice($argv, (int)array_search('--effort', $argv, true), 2), 'and effort');
assert_equal(['--permission-mode', 'plan'], array_slice($argv, (int)array_search('--permission-mode', $argv, true), 2), 'and starting mode');
$detail = dispatch_action(['action' => 'session_detail', 'session' => $name]);
assert_equal($parentName, $detail['spawned_by']['name'] ?? null, 'from is passed through: the caller is recorded as the parent');
assert_equal(2, session_count(), 'exactly one new session was added');

echo "The request workdir overrides the checkpoint\n";
$second = resume(['launch' => true, 'workdir' => $override]);
assert_equal(true, $second['ok'] ?? null, 'launch with a workdir override succeeds' . (($second['ok'] ?? false) === true ? '' : ' - got ' . json_encode($second)));
$secondName = (string)($second['name'] ?? '');
$made[] = $secondName;
assert_equal($override, SidecarStore::read_sidecar($secondName)['workdir'] ?? null, 'in the requested directory');
assert_equal(STEP_ID, (int)(SidecarStore::read_sidecar($secondName)['task_id'] ?? 0), 'still bound to the step');
assert_true((bool)wait_until(static fn (): bool => status_of($secondName) === 'idle'), 'and it settles');

echo "An override rescues a checkpoint with no workdir\n";
set_step(null);
$third = resume(['launch' => true, 'workdir' => $wt]);
assert_equal(true, $third['ok'] ?? null, 'a step with no recorded workdir launches when the request names one' . (($third['ok'] ?? false) === true ? '' : ' - got ' . json_encode($third)));
$made[] = (string)($third['name'] ?? '');
assert_equal($wt, SidecarStore::read_sidecar((string)($third['name'] ?? ''))['workdir'] ?? null, 'in the requested directory');

echo "Profile is passed through\n";
set_step($wt);
$work = resume(['launch' => true, 'profile' => 'work']);
assert_equal(true, $work['ok'] ?? null, 'launch with a profile succeeds' . (($work['ok'] ?? false) === true ? '' : ' - got ' . json_encode($work)));
$made[] = (string)($work['name'] ?? '');
assert_equal('work', SidecarStore::read_sidecar((string)($work['name'] ?? ''))['profile'] ?? null, 'the session runs under that profile');

test_exit();
