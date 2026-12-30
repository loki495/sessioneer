<?php

declare(strict_types=1);

/**
 * Binding a Claude session to a Dibs step through the `launch` host-agent action (what `bin/sessioneer --task ID`
 * sends). Served by a REAL ClaudeHeadlessManager driving the scripted tests/fixtures/fake_claude_stream, which logs
 * SESSIONEER_TASK from each spawned process's environment; never spawns the real `claude`, never billable.
 * Written from the Contract only. Intent notes:
 *  - invalid ids: a task_id that is not a Dibs local id (`^[1-9][0-9]{0,9}$`, string or int; an array never) is
 *    refused with `--task must be a Dibs id, digits only`, for a new session and a resume, and nothing is created or
 *    spawned;
 *  - new session: the id is stored on the sidecar as an int and the child process gets SESSIONEER_TASK=<id>; a launch
 *    without task_id stores nothing and its process gets NO SESSIONEER_TASK even though the manager's own
 *    environment carries one (the manager here is started with SESSIONEER_TASK=999);
 *  - tracked conversation: the same id proceeds as before, a different or newly given one is refused ("fixed when
 *    the process starts", like --effort) and changes nothing, a request with no task_id leaves the binding alone;
 *  - resume of an untracked conversation: stored on the new sidecar, given to the child; invalid ones refused;
 *  - dormant respawn: the next message respawns the process with the sidecar's id (or none);
 *  - read surfaces: launch_show (top level and record.task_id), session_detail, launch_list, list and launch_spawned
 *    expose task_id (int or null); the self-reported `[work N]` record.task is separate and unchanged.
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/lib/assert.php';
require_once __DIR__ . '/lib/archive_guard.php';
require_once __DIR__ . '/lib/claude_headless.php';

$root = sys_get_temp_dir() . '/sessioneer-test-task-binding-' . getmypid();
@mkdir($root . '/home/.claude/projects', 0700, true);
@mkdir($root . '/work', 0700, true);

$realTmuxSocket = \HostAgent\Services\Config::tmux_socket();
$realSidecarDir = \HostAgent\Services\Config::sidecar_dir();

foreach ([
    'HOME' => $root . '/home',
    'HOME_ROOT' => $root . '/home',
    'TMUX_SOCKET' => $root . '/tmux/socket',
    'CLAUDE_BIN' => __DIR__ . '/fixtures/fake_claude',
    'CACHE_DIR' => $root . '/cache',
    'SIDECAR_DIR' => $root . '/sidecars',
    'SESSIONS_SQLITE_FILE' => $root . '/sessions.sqlite',
    'PUSH_SQLITE_FILE' => $root . '/push.sqlite',
    'SESSION_LIST_CACHE_TTL_SECONDS' => '0',
    'OPENCODE_SERVE_URL' => 'http://127.0.0.1:1',
    'OPENCODE_DB_PATH' => $root . '/no-opencode.db',
    'CODEX_BRIDGE_SOCKET' => $root . '/no-codex-bridge.sock',
    'CLAUDE_HEADLESS_SOCKET' => $root . '/mgr.sock',
] as $key => $value) {
    putenv("{$key}={$value}");
}

foreach (['SESSIONEER_SELF', 'CODEX_THREAD_ID', 'CLAUDE_CONFIG_DIR', 'SESSIONEER_TASK'] as $key) {
    putenv($key);
}

if (\HostAgent\Services\Config::tmux_socket() === $realTmuxSocket || \HostAgent\Services\Config::sidecar_dir() === $realSidecarDir) {
    fwrite(STDERR, "REFUSING TO RUN: configuration resolves to the real host.\n");
    exit(1);
}

@mkdir((string)getenv('SIDECAR_DIR'), 0700, true);
@mkdir((string)getenv('CACHE_DIR'), 0700, true);
@mkdir(dirname((string)getenv('TMUX_SOCKET')), 0700, true);

require_once dirname(__DIR__) . '/host-agent/lib/Sessions.php';

use HostAgent\Stores\SessionStateStore;
use HostAgent\Stores\SessionStatusStore;
use HostAgent\Stores\SidecarStore;

/** @var array<int, array{proc: resource, sock: string, log: string, fake: string}> $managers */
$managers = [];

/** @var array<int, string> $madeSessions */
$madeSessions = [];

register_shutdown_function(static function () use (&$managers, &$madeSessions, $root): void {
    foreach ($managers as $m) {
        if (is_resource($m['proc'])) {
            @proc_terminate($m['proc'], SIGTERM);
            usleep(300000);
            @proc_terminate($m['proc'], SIGKILL);
            @proc_close($m['proc']);
        }
    }

    foreach ($madeSessions as $name) {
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

/** @return array<string, mixed> */
function detail_of(string $name): array
{
    return dispatch_action(['action' => 'session_detail', 'session' => $name]);
}

/** @return array<string, mixed> */
function show_of(string $target): array
{
    return dispatch_action(['action' => 'launch_show', 'target' => $target]);
}

/** @return array<string, mixed> */
function row_named(array $reply, string $name): array
{
    return array_values(array_filter($reply['sessions'] ?? [], static fn (array $s): bool => ($s['name'] ?? null) === $name))[0] ?? [];
}

/** Every process the manager has spawned so far, oldest first. @return list<array<string, mixed>> */
function spawns(array $m): array
{
    return array_values(array_filter(fake_log($m), static fn (array $r): bool => isset($r['argv'])));
}

/** The environment value the (n+1)th spawned process saw for SESSIONEER_TASK: a string, or false when it was unset. */
function spawn_task_env(array $m, int $index): mixed
{
    return spawns($m)[$index]['env']['SESSIONEER_TASK'] ?? 'no such spawn';
}

// The manager's own environment deliberately carries a binding: only a sidecar may give a process one.
$m = start_manager($root, 'mgr', ['SESSIONEER_TASK' => '999']);
$workdir = $root . '/work/project';
@mkdir($workdir, 0700, true);

echo "Invalid ids are refused and create nothing\n";
$sidecarsBefore = count(SidecarStore::list_runtime_sidecars('headless'));
$spawnsBefore = count(spawns($m));
$leaked = 0;
foreach ([
    'letters' => 'abc',
    'digits then letters' => '12abc',
    'string zero' => '0',
    'int zero' => 0,
    'leading zero' => '007',
    'plus sign' => '+5',
    'minus sign' => '-5',
    'negative int' => -5,
    'decimal' => '5.5',
    'leading space' => ' 5',
    'trailing newline' => "5\n",
    'eleven digits' => '12345678901',
    'an array of digits' => ['5'],
    'an object' => ['id' => 5],
] as $label => $bad) {
    $refused = launch(['prompt' => 'never sent', 'workdir' => $workdir, 'task_id' => $bad]);
    assert_equal(false, $refused['ok'] ?? null, "new session with {$label}: refused");
    assert_contains('--task must be a Dibs id, digits only', (string)($refused['message'] ?? ''), "new session with {$label}: says why");

    if (($refused['ok'] ?? false) === true) {
        $leaked++;
        // Not refused: stop it so the later sections still have room for sessions.
        $madeSessions[] = (string)$refused['name'];
        dispatch_action(['action' => 'launch_kill', 'target' => (string)$refused['name'], 'force' => true, 'force_archive' => 'test cleanup']);
    }
}
assert_equal(0, $leaked, 'no invalid id launched a session');
assert_equal($sidecarsBefore, count(SidecarStore::list_runtime_sidecars('headless')) + $leaked, 'no refusal left a session behind');
assert_equal($spawnsBefore, count(spawns($m)), 'and none started a process');

echo "New bound session\n";
$bound = launch(['prompt' => 'bound words', 'workdir' => $workdir, 'model' => 'haiku', 'task_id' => '2882']);
assert_true(($bound['ok'] ?? false) === true, 'a bound session launches' . (($bound['ok'] ?? false) === true ? '' : ' - got ' . json_encode($bound)));
$boundName = (string)($bound['name'] ?? '');
$madeSessions[] = $boundName;
assert_equal('created', $bound['action'] ?? null, 'reported as created');
assert_equal(2882, SidecarStore::read_sidecar($boundName)['task_id'] ?? null, 'the sidecar stores the id as an int');
assert_true((bool)wait_until(static fn (): bool => status_of($boundName) === 'idle' && has_result($m, 'echo: bound words')), 'the prompt is answered');
assert_equal(count(spawns($m)) - 1, $spawnsBefore, 'one process was started');
assert_equal('2882', spawn_task_env($m, $spawnsBefore), 'and it received SESSIONEER_TASK=2882 (not the manager\'s own 999)');
$boundConversation = (string)(detail_of($boundName)['agent_session_id'] ?? '');
assert_true($boundConversation !== '', 'the session is bound to a conversation id');

$maxId = launch(['prompt' => 'ten digits', 'workdir' => $workdir, 'task_id' => '9999999999']);
$madeSessions[] = (string)($maxId['name'] ?? '');
assert_true(($maxId['ok'] ?? false) === true, 'a ten digit id is accepted' . (($maxId['ok'] ?? false) === true ? '' : ' - got ' . json_encode($maxId)));
assert_equal(9999999999, SidecarStore::read_sidecar((string)($maxId['name'] ?? ''))['task_id'] ?? null, 'and stored whole');
$oneId = launch(['prompt' => 'one digit', 'workdir' => $workdir, 'task_id' => '1']);
$madeSessions[] = (string)($oneId['name'] ?? '');
assert_equal(1, SidecarStore::read_sidecar((string)($oneId['name'] ?? ''))['task_id'] ?? null, 'a one digit id is accepted too');
assert_true((bool)wait_until(static fn (): bool => status_of((string)$maxId['name']) === 'idle' && status_of((string)$oneId['name']) === 'idle'), 'both settle');
foreach ([(string)$maxId['name'], (string)$oneId['name']] as $name) {
    call($m, 'sessioneer/stop', ['session' => $name]);
}

echo "New unbound session\n";
$spawnsBefore = count(spawns($m));
$plain = launch(['prompt' => 'plain words', 'workdir' => $workdir]);
$plainName = (string)($plain['name'] ?? '');
$madeSessions[] = $plainName;
assert_true(($plain['ok'] ?? false) === true, 'a launch without task_id still works' . (($plain['ok'] ?? false) === true ? '' : ' - got ' . json_encode($plain)));
assert_equal(null, SidecarStore::read_sidecar($plainName)['task_id'] ?? null, 'it stores no binding');
assert_true((bool)wait_until(static fn (): bool => status_of($plainName) === 'idle' && has_result($m, 'echo: plain words')), 'and the prompt is answered');
assert_equal(false, spawn_task_env($m, $spawnsBefore), 'its process gets NO SESSIONEER_TASK, although the manager\'s own environment has one');
$plainConversation = (string)(detail_of($plainName)['agent_session_id'] ?? '');

echo "Read surfaces\n";
SessionStateStore::merge($boundConversation, ['task' => 555], 1000);
SessionStateStore::merge($plainConversation, ['task' => 556], 1000);
$shown = show_of($boundName);
assert_equal(true, $shown['ok'] ?? null, 'launch_show succeeds on a bound session');
assert_equal(2882, $shown['task_id'] ?? null, 'launch_show has task_id at the top level');
assert_equal(2882, $shown['record']['task_id'] ?? null, 'and in record.task_id');
assert_equal(['value' => 555, 'at' => 1000], $shown['record']['task'] ?? null, 'record.task, the self-reported work line, is unchanged and separate');
assert_equal(2882, show_of($boundConversation)['task_id'] ?? null, 'a conversation id as the target works the same');
$shownPlain = show_of($plainName);
assert_true(array_key_exists('task_id', $shownPlain) && $shownPlain['task_id'] === null, 'an unbound session has task_id null at the top level (the key is present)');
assert_true(array_key_exists('task_id', $shownPlain['record'] ?? []) && $shownPlain['record']['task_id'] === null, 'and in the record');
assert_equal(['value' => 556, 'at' => 1000], $shownPlain['record']['task'] ?? null, 'while its self-reported task is still its own');
assert_equal(2882, detail_of($boundName)['task_id'] ?? null, 'session_detail has task_id on a bound session');
assert_true(array_key_exists('task_id', detail_of($plainName)) && detail_of($plainName)['task_id'] === null, 'and null on an unbound one');
assert_equal(2882, row_named(dispatch_action(['action' => 'launch_list']), $boundName)['task_id'] ?? null, 'launch_list shows it on a bound row');
$plainRow = row_named(dispatch_action(['action' => 'launch_list']), $plainName);
assert_true(array_key_exists('task_id', $plainRow) && $plainRow['task_id'] === null, 'and null on an unbound row');
assert_equal(2882, row_named(dispatch_action(['action' => 'list']), $boundName)['task_id'] ?? null, 'the dashboard list row has it too');
$plainRow = row_named(dispatch_action(['action' => 'list']), $plainName);
assert_true(array_key_exists('task_id', $plainRow) && $plainRow['task_id'] === null, 'and null for an unbound one');

echo "Spawned children\n";
$parentName = 'task-binding-parent';
make_session($root, $parentName, ['agent_session_id' => 'conversation-task-binding-parent']);
SessionStatusStore::write_status($parentName, ['status' => 'idle', 'mode' => 'plan']);
$childBound = launch(['prompt' => 'child bound', 'workdir' => $workdir, 'from' => $parentName, 'task_id' => '4242']);
$childPlain = launch(['prompt' => 'child plain', 'workdir' => $workdir, 'from' => $parentName]);
$madeSessions[] = (string)($childBound['name'] ?? '');
$madeSessions[] = (string)($childPlain['name'] ?? '');
assert_true(($childBound['ok'] ?? false) === true && ($childPlain['ok'] ?? false) === true, 'a parent launches a bound and an unbound child');
$spawned = dispatch_action(['action' => 'launch_spawned', 'from' => $parentName]);
assert_equal(true, $spawned['ok'] ?? null, 'launch_spawned succeeds');
assert_equal(4242, row_named($spawned, (string)$childBound['name'])['task_id'] ?? null, 'a spawned row shows its child\'s task_id');
$unboundRow = row_named($spawned, (string)$childPlain['name']);
assert_true(array_key_exists('task_id', $unboundRow) && $unboundRow['task_id'] === null, 'and null for an unbound child');
assert_true((bool)wait_until(static fn (): bool => status_of((string)$childBound['name']) === 'idle' && status_of((string)$childPlain['name']) === 'idle'), 'the children settle');

echo "A tracked conversation\n";
$spawnsBefore = count(spawns($m));
$same = launch(['agent_session_id' => $boundConversation, 'prompt' => 'same words', 'task_id' => '2882']);
assert_true(($same['ok'] ?? false) === true, 'the same id on a tracked bound session proceeds' . (($same['ok'] ?? false) === true ? '' : ' - got ' . json_encode($same)));
assert_equal('reused', $same['action'] ?? null, 'as a reuse');
assert_equal($boundName, $same['name'] ?? null, 'on the SAME session');
assert_true((bool)wait_until(static fn (): bool => status_of($boundName) === 'idle' && has_result($m, 'echo: same words')), 'the prompt is answered');
assert_equal($spawnsBefore, count(spawns($m)), 'with no new process');

$different = launch(['agent_session_id' => $boundConversation, 'prompt' => 'different words', 'task_id' => '2883']);
assert_equal(false, $different['ok'] ?? null, 'a different id is refused');
assert_contains('fixed when', (string)($different['message'] ?? ''), 'saying the binding is fixed when the process starts');
assert_true(stripos((string)($different['message'] ?? ''), 'task') !== false, 'and naming the task');
assert_equal(2882, SidecarStore::read_sidecar($boundName)['task_id'] ?? null, 'the stored binding is unchanged');
$newlyGiven = launch(['agent_session_id' => $plainConversation, 'prompt' => 'newly given words', 'task_id' => '2882']);
assert_equal(false, $newlyGiven['ok'] ?? null, 'giving an id to a tracked session that has none is refused too');
assert_contains('fixed when', (string)($newlyGiven['message'] ?? ''), 'with the same reason');
assert_equal(null, SidecarStore::read_sidecar($plainName)['task_id'] ?? null, 'and the session stays unbound');
$invalidTracked = launch(['agent_session_id' => $boundConversation, 'prompt' => 'invalid words', 'task_id' => '007']);
assert_equal(false, $invalidTracked['ok'] ?? null, 'an invalid id on a tracked session is refused');
assert_contains('--task must be a Dibs id, digits only', (string)($invalidTracked['message'] ?? ''), 'as an invalid id');
assert_true(!has_result($m, 'echo: different words') && !has_result($m, 'echo: newly given words') && !has_result($m, 'echo: invalid words'), 'no refused prompt reached a process');

$noId = launch(['agent_session_id' => $boundConversation, 'prompt' => 'no id words']);
assert_true(($noId['ok'] ?? false) === true, 'a request with no task_id on a bound session proceeds');
assert_equal(2882, SidecarStore::read_sidecar($boundName)['task_id'] ?? null, 'and leaves the binding untouched');
assert_true((bool)wait_until(static fn (): bool => status_of($boundName) === 'idle' && has_result($m, 'echo: no id words')), 'the prompt is answered');
$plainAgain = launch(['agent_session_id' => $plainConversation, 'prompt' => 'still plain']);
assert_true(($plainAgain['ok'] ?? false) === true, 'a request with no task_id on an unbound session proceeds');
assert_equal(null, SidecarStore::read_sidecar($plainName)['task_id'] ?? null, 'and it stays unbound');
assert_true((bool)wait_until(static fn (): bool => status_of($plainName) === 'idle' && has_result($m, 'echo: still plain')), 'the prompt is answered');

echo "A dormant respawn\n";
$transcriptDir = $root . '/home/.claude/projects/' . preg_replace('/[^A-Za-z0-9]/', '-', $workdir);
@mkdir($transcriptDir, 0700, true);
file_put_contents("{$transcriptDir}/{$boundConversation}.jsonl", json_encode(['type' => 'user', 'cwd' => $workdir, 'message' => ['role' => 'user', 'content' => 'x']]) . "\n");
assert_true((call($m, 'sessioneer/stop', ['session' => $boundName])['ok'] ?? false) === true, 'the bound session\'s process is stopped, leaving it dormant');
$spawnsBefore = count(spawns($m));
$wake = launch(['agent_session_id' => $boundConversation, 'prompt' => 'wake bound']);
assert_equal(true, $wake['prompt_sent'] ?? null, 'a message to the dormant session is delivered');
assert_true((bool)wait_until(static fn (): bool => has_result($m, 'echo: wake bound')), 'and answered by a respawned process');
assert_equal(count(spawns($m)) - 1, $spawnsBefore, 'one process was started');
assert_equal('2882', spawn_task_env($m, $spawnsBefore), 'it gets SESSIONEER_TASK=2882 from the sidecar');
assert_true(in_array('--resume', spawns($m)[$spawnsBefore]['argv'], true), 'on the same conversation');

assert_true((call($m, 'sessioneer/stop', ['session' => $plainName])['ok'] ?? false) === true, 'the unbound session\'s process is stopped');
$spawnsBefore = count(spawns($m));
launch(['agent_session_id' => $plainConversation, 'prompt' => 'wake plain']);
assert_true((bool)wait_until(static fn (): bool => has_result($m, 'echo: wake plain')), 'a respawn of the unbound session answers');
assert_equal(false, spawn_task_env($m, $spawnsBefore), 'and gets NO SESSIONEER_TASK, even with the manager\'s own environment carrying one');

echo "Resume of an untracked conversation\n";
$transcriptDir = $root . '/home/.claude/projects/' . preg_replace('/[^A-Za-z0-9]/', '-', $workdir);
@mkdir($transcriptDir, 0700, true);
file_put_contents("{$transcriptDir}/{$plainConversation}.jsonl", json_encode(['type' => 'user', 'cwd' => $workdir, 'message' => ['role' => 'user', 'content' => 'x']]) . "\n");
archive_guard_mark_finished($plainName);
assert_true((dispatch_action(['action' => 'kill', 'session' => $plainName])['ok'] ?? false) === true, 'the unbound session is killed, archiving its conversation');
$sidecarsBefore = count(SidecarStore::list_runtime_sidecars('headless'));
$spawnsBefore = count(spawns($m));
foreach (['abc', '0', '007', '12345678901'] as $bad) {
    $refused = launch(['agent_session_id' => $plainConversation, 'prompt' => 'never resumed', 'task_id' => $bad]);
    assert_equal(false, $refused['ok'] ?? null, "resume with task_id {$bad}: refused");
    assert_contains('--task must be a Dibs id, digits only', (string)($refused['message'] ?? ''), "resume with task_id {$bad}: says why");
}
assert_equal([$sidecarsBefore, $spawnsBefore], [count(SidecarStore::list_runtime_sidecars('headless')), count(spawns($m))], 'no refusal resumed anything');
$resumed = launch(['agent_session_id' => $plainConversation, 'prompt' => 'resumed words', 'task_id' => '77']);
assert_true(($resumed['ok'] ?? false) === true, 'the archived conversation resumes with a task_id' . (($resumed['ok'] ?? false) === true ? '' : ' - got ' . json_encode($resumed)));
$resumedName = (string)($resumed['name'] ?? '');
$madeSessions[] = $resumedName;
assert_equal('resumed', $resumed['action'] ?? null, 'reported as resumed');
assert_equal(77, SidecarStore::read_sidecar($resumedName)['task_id'] ?? null, 'the new sidecar stores the id');
assert_true((bool)wait_until(static fn (): bool => has_result($m, "echo: resumed words [spawn=resume id={$plainConversation}")), 'the conversation resumes');
assert_equal('77', spawn_task_env($m, $spawnsBefore), 'and its process gets SESSIONEER_TASK=77');
assert_true((bool)wait_until(static fn (): bool => status_of($resumedName) === 'idle'), 'the resumed session settles');
assert_equal(77, show_of($resumedName)['task_id'] ?? null, 'and shows its binding');

$retie = launch(['agent_session_id' => $plainConversation, 'prompt' => 'x', 'task_id' => '78']);
assert_equal(false, $retie['ok'] ?? null, 'once resumed, the conversation is tracked: another id is refused');
assert_contains('fixed when', (string)($retie['message'] ?? ''), 'with the same reason');
assert_equal(77, SidecarStore::read_sidecar($resumedName)['task_id'] ?? null, 'and the binding stays 77');

echo "Resume without an id\n";
$boundId = $boundConversation;
file_put_contents("{$transcriptDir}/{$boundId}.jsonl", json_encode(['type' => 'user', 'cwd' => $workdir, 'message' => ['role' => 'user', 'content' => 'x']]) . "\n");
archive_guard_mark_finished($boundName);
assert_true((dispatch_action(['action' => 'kill', 'session' => $boundName])['ok'] ?? false) === true, 'the bound session is killed');
$spawnsBefore = count(spawns($m));
$resumedPlain = launch(['agent_session_id' => $boundId, 'prompt' => 'resumed without']);
$resumedPlainName = (string)($resumedPlain['name'] ?? '');
$madeSessions[] = $resumedPlainName;
assert_true(($resumedPlain['ok'] ?? false) === true, 'an archived conversation resumes with no task_id' . (($resumedPlain['ok'] ?? false) === true ? '' : ' - got ' . json_encode($resumedPlain)));
assert_true((bool)wait_until(static fn (): bool => has_result($m, "echo: resumed without [spawn=resume id={$boundId}")), 'the conversation resumes');
assert_equal(false, spawn_task_env($m, $spawnsBefore), 'and its process gets no SESSIONEER_TASK, even with the manager\'s own environment carrying one');

test_exit();
