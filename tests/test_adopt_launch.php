<?php
declare(strict_types=1);

/**
 * `launch_adopt` without dry_run: the manager session it starts. The prompt becomes the first prompt of a new
 * headless Claude session bound to the plan (task_id = plan id), in the requested workdir, with model, effort,
 * profile and starting_mode passed through and `from` recorded as the parent; the session is then tagged
 * `orchestrator` and `project <name>` (name = basename of the git MAIN worktree when the workdir is a linked
 * worktree, else of the workdir, normalised like any tag). Served by a REAL ClaudeHeadlessManager driving the
 * scripted tests/fixtures/fake_claude_stream, with the Dibs side stubbed (tests/fixtures/adopt_stub.php); never
 * spawns the real `claude`, never touches a real Dibs, never billable. The board and prompt content are
 * test_adopt_service.php.
 *
 * Reply keys pinned: ok, name, plan_id, prompt, board, tags, and tags_error only when a tag could not be added.
 */

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/lib/assert.php';
require __DIR__ . '/lib/claude_headless.php';
require __DIR__ . '/lib/adopt.php';

use HostAgent\SessionFlow\PromptBuilder;
use HostAgent\Stores\SidecarStore;

$root = adopt_env('adopt-launch');
/** @var array<int, array{proc: resource, sock: string, log: string, fake: string}> $managers */
$managers = [];
register_shutdown_function(static function () use (&$managers, $root): void {
    foreach ($managers as $m) {
        if (is_resource($m['proc'])) {
            @proc_terminate($m['proc'], SIGTERM);
            usleep(300000);
            @proc_terminate($m['proc'], SIGKILL);
            @proc_close($m['proc']);
        }
    }
    exec('rm -rf ' . escapeshellarg($root));
});
require dirname(__DIR__) . '/host-agent/lib/Sessions.php';

function session_count(): int
{
    return count(SidecarStore::list_runtime_sidecars('headless'));
}

function status_of(string $name): string
{
    return (string)(dispatch_action(['action' => 'session_detail', 'session' => $name])['status'] ?? '?');
}

function spawn_argv(array $m): array
{
    $all = array_values(array_filter(fake_log($m), static fn (array $r): bool => isset($r['argv'])));

    return $all[count($all) - 1]['argv'] ?? [];
}

function spawned(array $m): int
{
    return count(array_filter(fake_log($m), static fn (array $r): bool => isset($r['argv'])));
}

/** ok:false with a real message: an unrouted action does not count as a refusal. */
function assert_refusal(array $reply, string $label): void
{
    assert_equal(false, $reply['ok'] ?? null, "{$label}: ok is false");
    assert_true(is_string($reply['message'] ?? null) && $reply['message'] !== '' && !preg_match('/unknown action|unsupported action/i', (string)$reply['message']), "{$label}: a message says why");
}

/** @return array<string, mixed> */
function adopt(array $extra = []): array
{
    return adopt_call($extra);
}

$m = start_manager($root, 'mgr', ['CLAUDE_HEADLESS_MAX_CHILDREN' => '30']);
$plain = adopt_dir('plain-dir');
$main = adopt_dir('mainproj', true);
$linked = $root . '/work/mainproj-wt-feature';
adopt_git($main, 'worktree', 'add', '-q', '-b', 'feat/x', $linked);
$underscored = adopt_dir('My_Proj-X');
$dotted = adopt_dir('bad.name');
file_put_contents($root . '/work/a-file', 'x');

adopt_world([adopt_child(801), adopt_child(802, 'OPEN', ['title' => 'Second step'])], [adopt_live(802, 'claude:other:conv-other', true)]);

echo "A parent session to launch from\n";
$parentReply = dispatch_action(['action' => 'launch', 'prompt' => 'parent words', 'workdir' => $plain]);
$parent = (string)($parentReply['name'] ?? '');
assert_true((bool)wait_until(static fn (): bool => status_of($parent) === 'idle' && has_result($m, 'echo: parent words')), 'a tracked parent session exists');
$baseline = session_count();

echo "Launch: request keys, task binding, tags\n";
assert_true(class_exists(HostAgent\Launch\AdoptService::class), 'HostAgent\Launch\AdoptService exists');
$launched = adopt(['workdir' => $main, 'from' => $parent, 'model' => 'haiku', 'effort' => 'high', 'profile' => 'work', 'starting_mode' => 'plan']);
assert_equal(true, $launched['ok'] ?? null, 'the launch succeeds' . (($launched['ok'] ?? false) === true ? '' : ' - got ' . json_encode($launched)));
$name = (string)($launched['name'] ?? '');
assert_true($name !== '' && $name !== $parent, 'the reply names the new session');
assert_true(array_diff(['ok', 'name', 'plan_id', 'prompt', 'board', 'tags'], array_keys($launched)) === [], 'the reply carries ok, name, plan_id, prompt, board and tags');
assert_equal((string)ADOPT_PLAN, (string)($launched['plan_id'] ?? ''), 'plan_id is the plan');
assert_true(str_starts_with((string)($launched['prompt'] ?? ''), PromptBuilder::plan((string)ADOPT_PLAN)), 'the prompt opens with the plan continuation sentence');
assert_equal([801, 802], adopt_board_ids($launched), 'the board lists the plan\'s children');
assert_equal(['unclaimed', 'live'], [adopt_row($launched, 801)['state'] ?? null, adopt_row($launched, 802)['state'] ?? null], 'with their states');
assert_equal(['orchestrator', 'project mainproj'], $launched['tags'] ?? null, 'tags in the reply: orchestrator, then the project');
assert_true(empty($launched['tags_error']), 'no tags_error when both tags were added');
assert_true(($launched['dry_run'] ?? false) !== true, 'it is not a dry run');
assert_equal($baseline + 1, session_count(), 'exactly one session was added');
$sidecar = SidecarStore::read_sidecar($name) ?? [];
assert_equal(ADOPT_PLAN, (int)($sidecar['task_id'] ?? 0), 'the session is bound to the plan (task_id = plan id)');
assert_equal($main, $sidecar['workdir'] ?? null, 'in the requested workdir');
assert_equal('claude', $sidecar['agent'] ?? null, 'as a Claude session');
assert_equal('high', $sidecar['effort'] ?? null, 'with the requested effort');
assert_equal('work', $sidecar['profile'] ?? null, 'and profile');
assert_equal(['orchestrator', 'project mainproj'], $sidecar['tags'] ?? null, 'the stored tags are the same two');
assert_equal([], SidecarStore::read_sidecar($parent)['tags'] ?? null, 'the parent session was not tagged');
$detail = dispatch_action(['action' => 'session_detail', 'session' => $name]);
assert_equal($parent, $detail['spawned_by']['name'] ?? null, 'from is passed through: the caller is recorded as the parent');
assert_true((bool)wait_until(static fn (): bool => status_of($name) === 'idle' && has_result($m, 'echo: ' . PromptBuilder::plan((string)ADOPT_PLAN))), 'the prompt is delivered as the first message');
$argv = spawn_argv($m);
assert_equal(['--model', 'haiku'], array_slice($argv, (int)array_search('--model', $argv, true), 2), 'the process is started with the requested model');
assert_equal(['--effort', 'high'], array_slice($argv, (int)array_search('--effort', $argv, true), 2), 'and effort');
assert_equal(['--permission-mode', 'plan'], array_slice($argv, (int)array_search('--permission-mode', $argv, true), 2), 'and starting mode');

echo "Without from and without shaping options\n";
$bare = adopt(['workdir' => $main]);
assert_equal(true, $bare['ok'] ?? null, 'a launch with only a workdir succeeds' . (($bare['ok'] ?? false) === true ? '' : ' - got ' . json_encode($bare)));
$bareName = (string)($bare['name'] ?? '');
$bareSidecar = SidecarStore::read_sidecar($bareName) ?? [];
assert_equal(ADOPT_PLAN, (int)($bareSidecar['task_id'] ?? 0), 'still bound to the plan');
assert_true(!isset($bareSidecar['spawned_by']), 'no parent is recorded when from is absent');
assert_equal($baseline + 2, session_count(), 'one more session');

echo "Project tag from a linked worktree, a plain directory, an unparseable name\n";
$fromLinked = adopt(['workdir' => $linked]);
assert_equal(true, $fromLinked['ok'] ?? null, 'a launch from a linked worktree succeeds' . (($fromLinked['ok'] ?? false) === true ? '' : ' - got ' . json_encode($fromLinked)));
assert_equal(['orchestrator', 'project mainproj'], $fromLinked['tags'] ?? null, 'the project is the main worktree\'s directory name, not the linked one\'s');
assert_equal($linked, SidecarStore::read_sidecar((string)($fromLinked['name'] ?? ''))['workdir'] ?? null, 'while the session runs in the linked worktree');
assert_equal(['orchestrator', 'project mainproj'], SidecarStore::read_sidecar((string)($fromLinked['name'] ?? ''))['tags'] ?? null, 'and the stored tags agree');

$fromUnderscored = adopt(['workdir' => $underscored]);
assert_equal(true, $fromUnderscored['ok'] ?? null, 'a launch from a non-git directory succeeds');
assert_equal(['orchestrator', 'project my proj x'], $fromUnderscored['tags'] ?? null, 'the project is the directory name, normalised by TagService::parse (lower case, spaces for _ and -)');

$fromDotted = adopt(['workdir' => $dotted]);
assert_equal(true, $fromDotted['ok'] ?? null, 'an unparseable directory name does not fail the launch' . (($fromDotted['ok'] ?? false) === true ? '' : ' - got ' . json_encode($fromDotted)));
assert_equal(['orchestrator'], $fromDotted['tags'] ?? null, 'only the project tag is dropped');
assert_true(is_string($fromDotted['tags_error'] ?? null) && $fromDotted['tags_error'] !== '', 'and tags_error says why');
$dottedName = (string)($fromDotted['name'] ?? '');
assert_true($dottedName !== '', 'the session still started');
assert_equal(['orchestrator'], SidecarStore::read_sidecar($dottedName)['tags'] ?? null, 'it carries the orchestrator tag');
assert_equal(ADOPT_PLAN, (int)(SidecarStore::read_sidecar($dottedName)['task_id'] ?? 0), 'and is bound to the plan');
assert_equal($baseline + 5, session_count(), 'five sessions have been added so far');

echo "Workdir validation\n";
$count = session_count();
$spawnedBefore = spawned($m);
foreach ([
    'a missing directory' => $root . '/work/nope',
    'a relative path' => 'work/mainproj',
    'a file' => $root . '/work/a-file',
    'an empty string' => '',
    'a dot' => '.',
] as $label => $badDir) {
    $reply = adopt(['workdir' => $badDir]);
    assert_refusal($reply, $label);
    assert_true(!array_key_exists('name', $reply) && !array_key_exists('tags', $reply), "{$label}: no session name or tags in the reply");
    assert_equal($count, session_count(), "{$label}: no session exists");
    assert_equal($spawnedBefore, spawned($m), "{$label}: no process was spawned");
}

echo "A refusal before the launch starts nothing\n";
adopt_world([adopt_child(801)], [], [], [], ['state' => 'CLOSED']);
$refused = adopt(['workdir' => $main]);
assert_refusal($refused, 'a closed plan');
assert_equal($count, session_count(), 'and no session exists');
adopt_world([adopt_child(801)]);
adopt_unset('live');
$unset = adopt(['workdir' => $main]);
assert_refusal($unset, 'an unset Dibs command');
assert_contains('SESSIONEER_LIVE_CLAIMS_CMD', (string)($unset['message'] ?? ''), 'naming the variable');
assert_equal($count, session_count(), 'and no session exists');
assert_equal($spawnedBefore, spawned($m), 'and nothing was spawned');

echo "force adopts a plan over a live claim, and the launch still binds and tags\n";
adopt_world([adopt_child(801)], [adopt_live(ADOPT_PLAN, 'claude:Other orch:conv-other', true)]);
$noForce = adopt(['workdir' => $main]);
assert_refusal($noForce, 'a live claim without force');
assert_equal($count, session_count(), 'and no session exists');
$forced = adopt(['workdir' => $main, 'force' => true]);
assert_equal(true, $forced['ok'] ?? null, 'with force it launches' . (($forced['ok'] ?? false) === true ? '' : ' - got ' . json_encode($forced)));
$forcedName = (string)($forced['name'] ?? '');
assert_equal(ADOPT_PLAN, (int)(SidecarStore::read_sidecar($forcedName)['task_id'] ?? 0), 'bound to the plan');
assert_equal(['orchestrator', 'project mainproj'], SidecarStore::read_sidecar($forcedName)['tags'] ?? null, 'and tagged');
$count = session_count();

echo "A launch the launcher refuses is returned unchanged\n";
adopt_world([adopt_child(801)]);
$spawnedBefore = spawned($m);
$directBad = dispatch_action(['action' => 'launch', 'agent' => 'claude', 'prompt' => PromptBuilder::plan((string)ADOPT_PLAN), 'workdir' => $main, 'effort' => 'extreme']);
assert_equal(false, $directBad['ok'] ?? null, 'fixture: the launcher refuses an unknown effort');
$tagsBefore = array_map(static fn (string $n): array => SidecarStore::read_sidecar($n)['tags'] ?? [], SidecarStore::all_names());
$bad = adopt(['workdir' => $main, 'effort' => 'extreme']);
assert_equal($directBad, $bad, 'the reply is the launcher\'s own, unchanged (ok:false, no name, no tags)');
assert_equal($count, session_count(), 'no session was created');
assert_equal($spawnedBefore, spawned($m), 'no process was spawned');
assert_equal($tagsBefore, array_map(static fn (string $n): array => SidecarStore::read_sidecar($n)['tags'] ?? [], SidecarStore::all_names()), 'and no session\'s tags changed');

echo "Dry run never reaches the launcher\n";
$dry = adopt(['workdir' => $main, 'dry_run' => true, 'from' => $parent, 'model' => 'haiku']);
assert_equal(true, $dry['ok'] ?? null, 'a dry run succeeds');
assert_equal(true, $dry['dry_run'] ?? null, 'and says it is one');
assert_true(is_string($dry['prompt'] ?? null) && is_array($dry['board'] ?? null), 'with a prompt and a board');
assert_true(!array_key_exists('name', $dry) && !array_key_exists('tags', $dry), 'but no name and no tags');
assert_equal($count, session_count(), 'no session was added');
assert_equal($spawnedBefore, spawned($m), 'and nothing was spawned');

test_exit();
