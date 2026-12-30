<?php

declare(strict_types=1);

/**
 * Archive reason of a failed headless Claude start (ledger step 2):
 * ClaudeHeadlessRuntime::create() and ::resume() delete the sidecar with the
 * reason 'spawn failed' when the manager refuses the spawn.
 *
 *  - create() has no conversation id yet, so a failed create writes no ledger row.
 *  - resume() binds the sidecar to the conversation first, so its row is
 *    mirrored (with the task, effort and workdir the resume asked for) and then
 *    archived 'spawn failed'; a later successful resume of the same conversation
 *    makes the row live again.
 *
 * A scripted manager client stands in for the headless manager (no process, no
 * claude binary); the conversation's transcript is a canned fixture file.
 */

require __DIR__ . '/lib/session_state.php';

use HostAgent\Runtimes\ClaudeHeadlessManagerClient;
use HostAgent\Runtimes\ClaudeHeadlessRuntime;
use HostAgent\Stores\LaunchLedgerStore;
use HostAgent\Stores\SidecarStore;

$root = state_env('ledger-callers-headless');
putenv('LEDGER_SQLITE_FILE=' . $root . '/ledger.sqlite');
putenv('HOME=' . $root . '/home');
putenv('SESSIONEER_DEBUG');
putenv('CLAUDE_CONFIG_DIR');
putenv('SESSIONEER_SELF');

class LedgerFakeManager extends ClaudeHeadlessManagerClient
{
    /** @var array<string, array<string, mixed>> */
    public array $responses = [];
    /** @var list<string> */
    public array $methods = [];

    public function __construct()
    {
    }

    public function request(string $method, array $params = []): array
    {
        $this->methods[] = $method;

        return $this->responses[$method] ?? ['ok' => true];
    }
}

function ledger_val(?array $row, string $key): mixed
{
    return $row !== null && array_key_exists($key, $row) ? $row[$key] : '<missing>';
}

$workdir = $root . '/work/project';
mkdir($workdir, 0700, true);
$conv = '11111111-1111-4111-8111-111111111111';
$transcriptDir = $root . '/home/.claude/projects/' . preg_replace('/[^A-Za-z0-9]/', '-', $workdir);
mkdir($transcriptDir, 0700, true);
copy(__DIR__ . '/fixtures/transcript_sample.jsonl', "{$transcriptDir}/{$conv}.jsonl");

$fake = new LedgerFakeManager();
$rt = new ClaudeHeadlessRuntime($fake);

echo "A failed create writes no ledger row\n";
$rowsBefore = count(LaunchLedgerStore::list([], 1000));
$fake->responses['sessioneer/spawn'] = ['ok' => false, 'message' => 'Too many live Claude sessions (8); stop one first'];
$failed = $rt->create(['workdir' => $workdir, 'task_id' => 3033]);
assert_equal(false, $failed['ok'] ?? null, 'the create fails');
assert_equal($rowsBefore, count(LaunchLedgerStore::list([], 1000)), 'a conversation that never existed has no ledger row');
assert_equal([], array_values(array_filter(SidecarStore::all_names(), static fn (string $n): bool => str_starts_with($n, 'claude-headless-'))), 'and no sidecar is left');

echo "A failed resume archives the conversation with spawn failed\n";
$failed = $rt->resume($workdir, $conv, null, 'high', null, 3033);
assert_equal(false, $failed['ok'] ?? null, 'the resume fails: ' . json_encode($failed));
assert_true(in_array('sessioneer/spawn', $fake->methods, true), 'the manager was asked to spawn');
assert_equal([], array_values(array_filter(SidecarStore::all_names(), static fn (string $n): bool => str_starts_with($n, 'claude-headless-'))), 'no sidecar is left');
$row = LaunchLedgerStore::read('claude', $conv);
assert_true($row !== null, 'the conversation has a ledger row');
assert_equal('spawn failed', ledger_val($row, 'end_reason'), 'archived with the reason spawn failed');
assert_true(ledger_val($row, 'archived_at') !== null, 'with an archive time');
assert_equal(3033, ledger_val($row, 'task_id'), 'it keeps the task_id the resume carried');
assert_equal('high', ledger_val($row, 'effort'), 'and the effort');
assert_equal($workdir, ledger_val($row, 'workdir'), 'and the workdir');
assert_true(str_starts_with((string) ledger_val($row, 'session_name'), 'claude-headless-'), 'and the name of the session that failed to start');
assert_equal('headless', ledger_val($row, 'runtime'), 'on the headless runtime');

echo "A later resume of the same conversation makes it live again\n";
unset($fake->responses['sessioneer/spawn']);
sleep(1);
$ok = $rt->resume($workdir, $conv, null, null, null, 3033);
assert_equal(true, $ok['ok'] ?? null, 'the resume succeeds: ' . json_encode($ok));
$row = LaunchLedgerStore::read('claude', $conv);
assert_equal(null, ledger_val($row, 'archived_at'), 'the row is live');
assert_equal(null, ledger_val($row, 'end_reason'), 'with no end reason');
assert_equal((string) ($ok['name'] ?? ''), ledger_val($row, 'session_name'), 'it follows the new session name');
assert_equal(1, count(LaunchLedgerStore::find($conv)), 'still one row for the conversation');
assert_equal(3033, ledger_val($row, 'task_id'), 'with the task_id');

echo "A resume refused before any sidecar is written leaves the ledger alone\n";
$count = count(LaunchLedgerStore::list([], 1000));
assert_equal(false, $rt->resume($workdir, 'no-such-conversation')['ok'] ?? null, 'a conversation with no transcript is refused');
assert_equal(false, $rt->resume('relative', $conv)['ok'] ?? null, 'a relative workdir is refused');
assert_equal(false, $rt->resume($workdir, '')['ok'] ?? null, 'a blank conversation id is refused');
assert_equal($count, count(LaunchLedgerStore::list([], 1000)), 'no ledger row is written for a refusal');
assert_equal(null, ledger_val(LaunchLedgerStore::read('claude', $conv), 'archived_at'), 'and the live row is untouched');

echo "A ledger failure does not change how a failed spawn is cleaned up\n";
$brokenDir = $root . '/ledger-is-a-directory';
mkdir($brokenDir, 0700, true);
putenv('LEDGER_SQLITE_FILE=' . $brokenDir);
$errorLog = $root . '/php-error.log';
touch($errorLog);
ini_set('error_log', $errorLog);
ini_set('log_errors', '1');
$other = '22222222-2222-4222-8222-222222222222';
copy(__DIR__ . '/fixtures/transcript_sample.jsonl', "{$transcriptDir}/{$other}.jsonl");
$names = SidecarStore::all_names();
$fake->responses['sessioneer/spawn'] = ['ok' => false, 'message' => 'Spawning is disabled: nope'];
$result = $rt->resume($workdir, $other);
assert_equal(false, $result['ok'] ?? null, 'the resume still reports the manager refusal');
assert_equal('Spawning is disabled: nope', $result['message'] ?? null, 'with the manager message, not the ledger error');
assert_equal($names, SidecarStore::all_names(), 'and the failed sidecar is still removed');
clearstatcache();
assert_true(filesize($errorLog) > 0, 'the ledger failure is logged');

test_exit();
