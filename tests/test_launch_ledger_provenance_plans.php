<?php

declare(strict_types=1);

/**
 * Launcher provenance of the launches that carry a plan or a step (ledger
 * step 3): `launch_adopt` stamps its manager session 'adopt' and
 * `launch_resume_packet` with launch=true stamps its session 'resume packet',
 * on the sidecar and on the ledger row of the conversation.
 *
 * Intent per group:
 *  - Adopt: the new session carries launcher 'adopt'; whatever launcher_id it
 *    gets matches the id pattern or is null, and with a calling session the
 *    parent link and the stamp coexist; a dry run and a refusal stamp nothing
 *    and write no ledger row.
 *  - Resume packet: the session started by launch=true carries 'resume
 *    packet'; a packet request without launch starts nothing, and a refusal
 *    leaves no stamp and no row.
 *
 * Served by a REAL ClaudeHeadlessManager driving the scripted
 * tests/fixtures/fake_claude_stream, with the Dibs side stubbed
 * (tests/fixtures/adopt_stub.php, tests/fixtures/step_cmd.php); never spawns
 * the real `claude`, never touches a real Dibs, never billable.
 */

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/lib/assert.php';
require __DIR__ . '/lib/claude_headless.php';
require __DIR__ . '/lib/adopt.php';

use HostAgent\Stores\LaunchLedgerStore;
use HostAgent\Stores\SidecarStore;

$root = adopt_env('provenance-plans');
putenv('LEDGER_SQLITE_FILE=' . $root . '/ledger.sqlite');
putenv('SESSIONEER_DEBUG');
putenv('STEP_STUB_STDOUT=' . $root . '/step.out');
putenv('STEP_STUB_LOG=' . $root . '/step.log');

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

const STEP_ID = 2886;

function status_of(string $name): string
{
    return (string)(dispatch_action(['action' => 'session_detail', 'session' => $name])['status'] ?? '?');
}

function conv_of(string $name): string
{
    return (string)wait_until(static fn (): string => (string)(SidecarStore::read_sidecar($name)['agent_session_id'] ?? ''));
}

/** @return array{0: mixed, 1: mixed} */
function stamp_of(string $name): array
{
    $row = SidecarStore::read_sidecar($name) ?? [];

    return [array_key_exists('launcher', $row) ? $row['launcher'] : '<missing>', array_key_exists('launcher_id', $row) ? $row['launcher_id'] : '<missing>'];
}

/** @return array{0: mixed, 1: mixed} */
function ledger_of(string $conv): array
{
    $pair = static function () use ($conv): array {
        $row = LaunchLedgerStore::read('claude', $conv);

        return $row === null ? ['<no row>', '<no row>'] : [$row['launcher'], $row['launcher_id']];
    };
    wait_until(static fn (): bool => $pair()[0] !== null && $pair()[0] !== '<no row>', 4.0);

    return $pair();
}

function id_is_valid(mixed $id): bool
{
    return $id === null || (is_string($id) && preg_match('/^[A-Za-z0-9._:-]{1,128}$/', $id) === 1);
}

function set_step(string $workdir, string $state = 'OPEN'): void
{
    $doc = ['id' => STEP_ID, 'title' => 'Resume me', 'state' => $state,
        'step' => ['doneWhen' => 'it works', 'evidence' => 'tests', 'filesLikely' => ['bin/sessioneer']],
        'comments' => ['items' => [['id' => 1, 'body' => "Checkpoint.\n\nState:\n  task_id: " . STEP_ID . "\n  workdir: {$workdir}\n  next_command: continue\n", 'createdAt' => '2026-12-15T01:00:00Z']]]];
    file_put_contents((string)getenv('STEP_STUB_STDOUT'), json_encode($doc));
    putenv('SESSIONEER_STEP_CMD=' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/fixtures/step_cmd.php'));
    putenv('STEP_STUB_EXIT');
}

$m = start_manager($root, 'mgr', ['CLAUDE_HEADLESS_MAX_CHILDREN' => '20']);
$plain = adopt_dir('plain-dir');
$main = adopt_dir('mainproj', true);
adopt_world([adopt_child(801), adopt_child(802)]);

echo "A parent session to launch from\n";
$parentReply = dispatch_action(['action' => 'launch', 'prompt' => 'parent words', 'workdir' => $plain]);
$parent = (string)($parentReply['name'] ?? '');
$parentConv = conv_of($parent);
assert_true($parentConv !== '', 'a tracked parent session exists');
assert_true((bool)wait_until(static fn (): bool => status_of($parent) === 'idle' && has_result($m, 'echo: parent words')), 'and it settles');

echo "Adopt\n";
$adopted = adopt_call(['workdir' => $main]);
assert_equal(true, $adopted['ok'] ?? null, 'launch_adopt succeeds' . (($adopted['ok'] ?? false) === true ? '' : ' - got ' . json_encode($adopted)));
$name = (string)($adopted['name'] ?? '');
[$kind, $id] = stamp_of($name);
assert_equal('adopt', $kind, 'the session is stamped adopt');
assert_true(id_is_valid($id), 'with a launcher_id that is null or matches the pattern - got ' . json_encode($id));
$conv = conv_of($name);
assert_equal([$kind, $id], ledger_of($conv), 'the ledger row carries the same pair');
$adoptedFrom = adopt_call(['workdir' => $main, 'from' => $parent, 'force' => true]);
if (($adoptedFrom['ok'] ?? false) === true) {
    $fromName = (string)$adoptedFrom['name'];
    assert_equal('adopt', stamp_of($fromName)[0], 'an adopt launched from a session is still stamped adopt, not session');
    assert_true(id_is_valid(stamp_of($fromName)[1]), 'with a valid launcher_id');
    assert_equal($parent, dispatch_action(['action' => 'session_detail', 'session' => $fromName])['spawned_by']['name'] ?? null, 'and the parent link is recorded');
} else {
    assert_true(false, 'an adopt launched from a session succeeds - got ' . json_encode($adoptedFrom));
}

echo "Adopt: dry run and refusals stamp nothing\n";
$rows = count(LaunchLedgerStore::list([], 1000));
$sidecars = count(SidecarStore::all_names());
$dry = adopt_call(['workdir' => $main, 'dry_run' => true, 'force' => true]);
assert_equal(true, $dry['dry_run'] ?? null, 'a dry run is a dry run');
$refused = adopt_call(['workdir' => $root . '/does-not-exist', 'force' => true]);
assert_equal(false, $refused['ok'] ?? null, 'a missing workdir is refused');
assert_equal($sidecars, count(SidecarStore::all_names()), 'no session was created');
assert_equal($rows, count(LaunchLedgerStore::list([], 1000)), 'and no ledger row');

echo "Resume packet\n";
$stepWorkdir = $root . '/work/step-worktree';
@mkdir($stepWorkdir, 0700, true);
set_step($stepWorkdir);
$rows = count(LaunchLedgerStore::list([], 1000));
$sidecars = count(SidecarStore::all_names());
$packetOnly = dispatch_action(['action' => 'launch_resume_packet', 'step_id' => STEP_ID]);
assert_equal(true, $packetOnly['ok'] ?? null, 'a packet request without launch succeeds');
assert_true(!isset($packetOnly['name']), 'and starts no session');
assert_equal($sidecars, count(SidecarStore::all_names()), 'no sidecar was written');
assert_equal($rows, count(LaunchLedgerStore::list([], 1000)), 'and no ledger row');
$launched = dispatch_action(['action' => 'launch_resume_packet', 'step_id' => STEP_ID, 'launch' => true]);
assert_equal(true, $launched['ok'] ?? null, 'launch=true starts a session' . (($launched['ok'] ?? false) === true ? '' : ' - got ' . json_encode($launched)));
$packetName = (string)($launched['name'] ?? '');
[$kind, $id] = stamp_of($packetName);
assert_equal('resume packet', $kind, 'the session is stamped resume packet');
assert_true(id_is_valid($id), 'with a launcher_id that is null or matches the pattern - got ' . json_encode($id));
assert_equal([$kind, $id], ledger_of(conv_of($packetName)), 'the ledger row carries the same pair');
$packetFrom = dispatch_action(['action' => 'launch_resume_packet', 'step_id' => STEP_ID, 'launch' => true, 'from' => $parent]);
assert_equal(true, $packetFrom['ok'] ?? null, 'a launch from a session succeeds' . (($packetFrom['ok'] ?? false) === true ? '' : ' - got ' . json_encode($packetFrom)));
assert_equal('resume packet', stamp_of((string)($packetFrom['name'] ?? ''))[0], 'and is stamped resume packet, not session');

echo "Resume packet: refusals stamp nothing\n";
$rows = count(LaunchLedgerStore::list([], 1000));
$sidecars = count(SidecarStore::all_names());
set_step($stepWorkdir, 'CLOSED');
$closed = dispatch_action(['action' => 'launch_resume_packet', 'step_id' => STEP_ID, 'launch' => true]);
assert_equal(false, $closed['ok'] ?? null, 'a step that is not open is refused');
set_step($stepWorkdir);
$badWorkdir = dispatch_action(['action' => 'launch_resume_packet', 'step_id' => STEP_ID, 'launch' => true, 'workdir' => 'relative']);
assert_equal(false, $badWorkdir['ok'] ?? null, 'a relative workdir is refused');
assert_equal($sidecars, count(SidecarStore::all_names()), 'no session was created');
assert_equal($rows, count(LaunchLedgerStore::list([], 1000)), 'and no ledger row');

test_exit();
