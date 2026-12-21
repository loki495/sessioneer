<?php

declare(strict_types=1);

/**
 * Archive reason of Quick Prompt cleanup (ledger step 2): a session this feature
 * created and then discards (undeliverable prompt, or a finished one-off answer
 * disposed while idle) has its sidecar deleted with the reason 'quick prompt
 * disposed', so its conversation's ledger row is archived with it. A session
 * that is kept (a working or blocked one, archiving switched off) stays live.
 *
 * The same fakes as test_quick_prompt.php stand in for the runtime and the
 * headless manager (no process, no model); the fake runtime here also writes a
 * sidecar with a conversation id, as the real runtime does, so the ledger mirror
 * has something to record.
 */

require __DIR__ . '/lib/session_state.php';

use HostAgent\Runtimes\ClaudeHeadlessManagerClient;
use HostAgent\Runtimes\ClaudeHeadlessRuntime;
use HostAgent\Runtimes\RuntimeProvider;
use HostAgent\Services\QuickPromptService as HostQuickPrompt;
use HostAgent\Stores\LaunchLedgerStore;
use HostAgent\Stores\SidecarStore;

$root = state_env('ledger-callers-qp');
putenv('LEDGER_SQLITE_FILE=' . $root . '/ledger.sqlite');
putenv('SESSIONEER_DEBUG=0');
mkdir($root . '/project', 0700, true);
putenv('QUICK_PROMPT_STATE_DIR=' . $root . '/web');
putenv('QUICK_PROMPT_PROJECTS=' . json_encode(['dibs' => $root . '/project']));
putenv('QUICK_PROMPT_DEFAULT_PROJECT=dibs');
putenv('QUICK_PROMPT_DEFAULT_AGENT=claude');
putenv('QUICK_PROMPT_DEFAULT_MODEL=');
putenv('QUICK_PROMPT_DEFAULT_PROFILE=');
putenv('QUICK_PROMPT_AGENTS=claude');
putenv('QUICK_PROMPT_MODELS={"claude":["sonnet"]}');
putenv('QUICK_PROMPT_ROUTER_URL=');
putenv('QUICK_PROMPT_ROUTER_MODEL=');
putenv('QUICK_PROMPT_BASE_URL=https://sessioneer.example');
putenv('QUICK_PROMPT_API_TOKEN=' . str_repeat('x', 64));
putenv('QUICK_PROMPT_WAIT_SECONDS=6');
putenv('QUICK_PROMPT_MAX_ANSWER_BYTES=2000');
putenv('QUICK_PROMPT_ARCHIVE_ANSWERS=1');

class LedgerQpRuntime extends ClaudeHeadlessRuntime
{
    public int $creates = 0;
    public int $kills = 0;

    public function __construct()
    {
    }

    public function create(array $options): array
    {
        $this->creates++;
        $name = 'claude-headless-qp-' . $this->creates;
        SidecarStore::write_sidecar($name, [
            'workdir' => $options['workdir'] ?? '/w/qp',
            'spawned_at' => time(),
            'agent_session_id' => 'conv-qp-' . $this->creates,
            'spawned_by_app' => true,
            'agent' => 'claude',
            'runtime' => 'headless',
        ]);
        SidecarStore::set_task_id($name, 3033);

        return ['ok' => true, 'id' => $name];
    }

    public function detail(string $sessionRef): array
    {
        return ['ok' => true, 'session' => []];
    }

    public function kill(string $sessionRef): array
    {
        $this->kills++;

        return ['ok' => true];
    }

    public function set_mode(string $sessionRef, string $mode): array
    {
        return ['ok' => true];
    }
}

class LedgerQpManager extends ClaudeHeadlessManagerClient
{
    public array $status = ['ok' => true, 'process' => 'running', 'state' => 'idle', 'open_turns' => 0];
    public bool $failSend = false;

    public function __construct()
    {
    }

    public function request(string $method, array $params = []): array
    {
        if ($method === 'sessioneer/sendInput') {
            return $this->failSend ? ['ok' => false, 'message' => 'refused'] : ['ok' => true];
        }

        return $this->status;
    }
}

function ledger_val(?array $row, string $key): mixed
{
    return $row !== null && array_key_exists($key, $row) ? $row[$key] : '<missing>';
}

$runtime = new LedgerQpRuntime();
$manager = new LedgerQpManager();
$host = new HostQuickPrompt(static fn (string $agent): RuntimeProvider => $runtime, $manager);

echo "A prompt that cannot be delivered discards its new session\n";
$manager->failSend = true;
$failed = $host->start(['input' => ['prompt' => 'undeliverable', 'model' => 'sonnet'], 'key' => hash('sha256', 'undeliverable')]);
assert_equal('delivery_failed', $failed['code'] ?? null, 'the delivery failure is handled');
assert_equal(1, $runtime->creates, 'one session was created');
assert_equal(1, $runtime->kills, 'and stopped');
assert_equal(null, SidecarStore::read_sidecar('claude-headless-qp-1'), 'its sidecar is deleted');
$row = LaunchLedgerStore::read('claude', 'conv-qp-1');
assert_true($row !== null, 'its ledger row survives');
assert_equal('quick prompt disposed', ledger_val($row, 'end_reason'), 'archived with the reason quick prompt disposed');
assert_true(ledger_val($row, 'archived_at') !== null, 'with an archive time');
assert_equal(3033, ledger_val($row, 'task_id'), 'it keeps the task_id');
$manager->failSend = false;

echo "A finished one-off answer is disposed\n";
$key = hash('sha256', 'dispose-me');
$session = $host->start(['input' => ['prompt' => 'dispose', 'model' => 'sonnet'], 'key' => $key]);
assert_equal('session', $session['type'] ?? null, 'a new session is launched');
$id = (string) ($session['session_id'] ?? '');
assert_equal('claude-headless-qp-2', $id, 'with the fake runtime name');
$answer = ['type' => 'answer', 'text' => 'four', 'archived' => true];

$manager->status['state'] = 'working';
assert_equal(false, $host->dispose(['session_id' => $id, 'request_id' => $key, 'response' => $answer])['archived'] ?? null, 'a working session is not disposed');
assert_equal(null, ledger_val(LaunchLedgerStore::read('claude', 'conv-qp-2'), 'archived_at'), 'its row stays live');
$manager->status['state'] = 'blocked';
assert_equal(false, $host->dispose(['session_id' => $id, 'request_id' => $key, 'response' => $answer])['archived'] ?? null, 'a blocked session is not disposed');
assert_equal(null, ledger_val(LaunchLedgerStore::read('claude', 'conv-qp-2'), 'archived_at'), 'its row stays live');
$manager->status['state'] = 'idle';
putenv('QUICK_PROMPT_ARCHIVE_ANSWERS=0');
assert_equal(false, $host->dispose(['session_id' => $id, 'request_id' => $key, 'response' => $answer])['archived'] ?? null, 'with archiving off nothing is disposed');
assert_equal(null, ledger_val(LaunchLedgerStore::read('claude', 'conv-qp-2'), 'archived_at'), 'its row stays live');
assert_true(SidecarStore::read_sidecar($id) !== null, 'and its sidecar stays');
putenv('QUICK_PROMPT_ARCHIVE_ANSWERS=1');
assert_equal(false, $host->dispose(['session_id' => 'never-created', 'request_id' => $key, 'response' => $answer])['ok'] ?? null, 'an unknown session cannot be disposed');
assert_equal(null, LaunchLedgerStore::read('claude', 'never-created'), 'and writes no row');
$disposed = $host->dispose(['session_id' => $id, 'request_id' => $key, 'response' => $answer]);
assert_equal(true, $disposed['archived'] ?? null, 'an idle one-off session is archived');
assert_equal(null, SidecarStore::read_sidecar($id), 'its sidecar is deleted');
$row = LaunchLedgerStore::read('claude', 'conv-qp-2');
assert_equal('quick prompt disposed', ledger_val($row, 'end_reason'), 'its ledger row is archived with quick prompt disposed');
assert_equal(3033, ledger_val($row, 'task_id'), 'and keeps the task_id');
assert_equal('quick prompt disposed', ledger_val(LaunchLedgerStore::read('claude', 'conv-qp-1'), 'end_reason'), 'and keeps its own archive reason');

echo "A ledger failure does not stop the disposal\n";
$brokenDir = $root . '/ledger-is-a-directory';
mkdir($brokenDir, 0700, true);
$key3 = hash('sha256', 'dispose-broken');
$third = $host->start(['input' => ['prompt' => 'dispose again', 'model' => 'sonnet'], 'key' => $key3]);
$thirdId = (string) ($third['session_id'] ?? '');
putenv('LEDGER_SQLITE_FILE=' . $brokenDir);
$errorLog = $root . '/php-error.log';
touch($errorLog);
ini_set('error_log', $errorLog);
ini_set('log_errors', '1');
$disposed = $host->dispose(['session_id' => $thirdId, 'request_id' => $key3, 'response' => $answer]);
assert_equal(true, $disposed['archived'] ?? null, 'the session is still archived');
assert_equal(null, SidecarStore::read_sidecar($thirdId), 'and its sidecar deleted');
clearstatcache();
assert_true(filesize($errorLog) > 0, 'the ledger failure is logged');

test_exit();
