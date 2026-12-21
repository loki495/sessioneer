<?php

declare(strict_types=1);

/**
 * Archive reasons the non-Claude kill paths pass to SidecarStore::delete_sidecar()
 * (ledger step 2): OpenCodeSessionLauncher::kill(), CodexSessionLauncher::kill()
 * and OllamaHeadlessRuntime::kill() archive the conversation's ledger row with
 * 'killed' and leave the row (with its task_id and workdir) in place. A refused
 * or failed kill leaves the row live. The Claude launcher kill is covered in
 * test_launch_ledger_callers_switch.php (it needs the headless manager).
 *
 * Scripted serve and bridge clients stand in for `opencode serve` and the Codex
 * bridge; the Ollama kill never reaches the model server. No process, model or
 * network is involved.
 */

require __DIR__ . '/lib/session_state.php';

use HostAgent\Agents\CodexAdapter;
use HostAgent\Launch\CodexSessionLauncher;
use HostAgent\Launch\OpenCodeSessionLauncher;
use HostAgent\Runtimes\CodexBridgeClient;
use HostAgent\Runtimes\CodexHeadlessRuntime;
use HostAgent\Runtimes\OllamaHeadlessRuntime;
use HostAgent\Runtimes\OpenCodeServeClient;
use HostAgent\Stores\LaunchLedgerStore;
use HostAgent\Stores\SidecarStore;

$root = state_env('ledger-callers-launchers');
putenv('LEDGER_SQLITE_FILE=' . $root . '/ledger.sqlite');
putenv('SESSIONEER_DEBUG');

class LedgerScriptedServe extends OpenCodeServeClient
{
    public string $status = 'idle';
    public bool $failDelete = false;
    /** @var list<string> */
    public array $calls = [];

    public function get_status(string $sessionId): array
    {
        $this->calls[] = 'get_status';
        return ['ok' => true, 'status' => 'idle', 'blocked' => null];
    }

    public function status_map(): array
    {
        $this->calls[] = 'status_map';
        return ['ok' => true, 'statuses' => ['ses_oc' => $this->status, 'ses_oc_busy' => 'working']];
    }

    public function interrupt(string $sessionId): array
    {
        $this->calls[] = 'interrupt';
        return ['ok' => true, 'message' => 'Interrupt sent'];
    }

    public function delete_session(string $sessionId): array
    {
        $this->calls[] = 'delete_session';
        return $this->failDelete ? ['ok' => false, 'message' => 'serve refused delete'] : ['ok' => true, 'message' => 'Session deleted'];
    }
}

class LedgerScriptedBridge extends CodexBridgeClient
{
    public string $threadStatus = 'idle';
    public bool $failArchive = false;
    /** @var list<string> */
    public array $calls = [];

    public function request(string $method, array $params = []): array
    {
        $this->calls[] = $method;

        return match ($method) {
            'thread/read' => ['ok' => true, 'result' => ['thread' => ['id' => $params['threadId'], 'cwd' => '/tmp', 'status' => ['type' => $this->threadStatus], 'turns' => []]]],
            'sessioneer/pendingPrompt' => ['ok' => true, 'prompt' => null],
            'thread/archive' => $this->failArchive ? ['ok' => false, 'message' => 'bridge refused'] : ['ok' => true, 'result' => (object) []],
            default => ['ok' => false, 'message' => 'Unexpected method ' . $method],
        };
    }
}

function ledger_row(string $agent, string $conv): ?array
{
    return LaunchLedgerStore::read($agent, $conv);
}

function ledger_val(?array $row, string $key): mixed
{
    return $row !== null && array_key_exists($key, $row) ? $row[$key] : '<missing>';
}

function headless_sidecar(string $name, string $agent, string $workdir): void
{
    SidecarStore::write_sidecar($name, [
        'workdir' => $workdir,
        'spawned_at' => time(),
        'agent_session_id' => $name,
        'spawned_by_app' => true,
        'agent' => $agent,
        'runtime' => 'headless',
    ]);
    SidecarStore::set_task_id($name, 3033);
}

echo "OpenCode launcher kill\n";
$serve = new LedgerScriptedServe();
$opencode = new OpenCodeSessionLauncher($serve);
headless_sidecar('ses_oc', 'opencode', '/w/oc');
assert_equal(null, ledger_val(ledger_row('opencode', 'ses_oc'), 'archived_at'), 'the row is live before the kill');
$serve->status = 'working';
$busy = $opencode->kill(['target' => 'ses_oc']);
assert_equal(false, $busy['ok'] ?? null, 'a working session is not stopped');
assert_equal(null, ledger_val(ledger_row('opencode', 'ses_oc'), 'archived_at'), 'a refused kill leaves the row live');
assert_true(SidecarStore::read_sidecar('ses_oc') !== null, 'and the sidecar');
$serve->status = 'idle';
$serve->failDelete = true;
$failed = $opencode->kill(['target' => 'ses_oc']);
assert_equal(false, $failed['ok'] ?? null, 'a serve that refuses the delete is a failed kill');
assert_equal(null, ledger_val(ledger_row('opencode', 'ses_oc'), 'archived_at'), 'a failed kill leaves the row live');
$serve->failDelete = false;
$killed = $opencode->kill(['target' => 'ses_oc']);
assert_equal(true, $killed['ok'] ?? null, 'an idle session is stopped');
assert_equal(null, SidecarStore::read_sidecar('ses_oc'), 'the sidecar is deleted');
$row = ledger_row('opencode', 'ses_oc');
assert_true($row !== null, 'the ledger row survives');
assert_equal('killed', ledger_val($row, 'end_reason'), 'archived with the reason killed');
assert_true(ledger_val($row, 'archived_at') !== null, 'with an archive time');
assert_equal(3033, ledger_val($row, 'task_id'), 'it keeps the task_id');
assert_equal('/w/oc', ledger_val($row, 'workdir'), 'and the workdir');
assert_equal(null, ledger_row('claude', 'ses_oc'), 'no row appears under another agent');
$unknownKill = $opencode->kill(['target' => 'ses_nobody']);
assert_equal(false, $unknownKill['ok'] ?? null, 'an unknown target is a handled failure');
assert_equal(null, ledger_row('opencode', 'ses_nobody'), 'and writes no row');
headless_sidecar('ses_oc_forced', 'opencode', '/w/oc2');
$serve->status = 'working';
$forced = $opencode->kill(['target' => 'ses_oc_forced', 'force' => true]);
assert_equal(true, $forced['ok'] ?? null, 'a forced kill stops a working session');
assert_equal('killed', ledger_val(ledger_row('opencode', 'ses_oc_forced'), 'end_reason'), 'and archives it as killed');

echo "Codex launcher kill\n";
$bridge = new LedgerScriptedBridge();
$codex = new CodexSessionLauncher(
    new CodexHeadlessRuntime($bridge, static fn (): array => ['exit' => 1, 'stdout' => '', 'stderr' => 'codex binary must not run'], '/nonexistent/codex'),
    new CodexAdapter($bridge)
);
headless_sidecar('thr-cx', 'codex', '/w/cx');
assert_equal(null, ledger_val(ledger_row('codex', 'thr-cx'), 'archived_at'), 'the row is live before the kill');
$bridge->threadStatus = 'active';
$busy = $codex->kill(['target' => 'thr-cx']);
assert_equal(false, $busy['ok'] ?? null, 'a working thread is not stopped');
assert_equal(null, ledger_val(ledger_row('codex', 'thr-cx'), 'archived_at'), 'a refused kill leaves the row live');
$bridge->threadStatus = 'idle';
$bridge->failArchive = true;
$failed = $codex->kill(['target' => 'thr-cx']);
assert_equal(false, $failed['ok'] ?? null, 'a bridge that refuses the archive is a failed kill');
assert_equal(null, ledger_val(ledger_row('codex', 'thr-cx'), 'archived_at'), 'a failed kill leaves the row live');
assert_true(SidecarStore::read_sidecar('thr-cx') !== null, 'and keeps the sidecar');
$bridge->failArchive = false;
$killed = $codex->kill(['target' => 'thr-cx']);
assert_equal(true, $killed['ok'] ?? null, 'an idle thread is stopped');
assert_equal(null, SidecarStore::read_sidecar('thr-cx'), 'the sidecar is deleted');
$row = ledger_row('codex', 'thr-cx');
assert_equal('killed', ledger_val($row, 'end_reason'), 'the codex row is archived with killed');
assert_equal(3033, ledger_val($row, 'task_id'), 'it keeps the task_id');
assert_equal('/w/cx', ledger_val($row, 'workdir'), 'and the workdir');
headless_sidecar('thr-cx2', 'codex', '/w/cx2');
$forced = $codex->kill(['target' => 'thr-cx2', 'force' => true]);
assert_equal(true, $forced['ok'] ?? null, 'a forced kill succeeds');
assert_equal('killed', ledger_val(ledger_row('codex', 'thr-cx2'), 'end_reason'), 'and archives with killed');

echo "Ollama runtime kill\n";
$ollama = new OllamaHeadlessRuntime();
$name = 'ollama-headless-19700101-000001';
headless_sidecar($name, 'ollama', '/w/ol');
assert_equal(null, ledger_val(ledger_row('ollama', $name), 'archived_at'), 'the row is live before the kill');
$result = $ollama->kill($name);
assert_equal(true, $result['ok'] ?? null, 'the runtime kill succeeds');
assert_equal(null, SidecarStore::read_sidecar($name), 'the sidecar is deleted');
$row = ledger_row('ollama', $name);
assert_true($row !== null, 'the ledger row survives');
assert_equal('killed', ledger_val($row, 'end_reason'), 'archived with the reason killed');
assert_equal(3033, ledger_val($row, 'task_id'), 'it keeps the task_id');
assert_equal('/w/ol', ledger_val($row, 'workdir'), 'and the workdir');
$count = count(LaunchLedgerStore::list([], 1000));
$missing = $ollama->kill('ollama-headless-19700101-000002');
assert_equal(false, $missing['ok'] ?? null, 'an unknown session is a handled failure');
assert_equal($count, count(LaunchLedgerStore::list([], 1000)), 'and writes no ledger row');

test_exit();
