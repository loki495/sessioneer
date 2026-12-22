<?php

declare(strict_types=1);

/**
 * Launcher provenance set by callers that run on fakes (ledger step 3): Quick
 * Prompt and the session-flow rotation.
 *
 * Intent per group:
 *  - Quick Prompt: a session the feature creates is stamped 'quick prompt' with
 *    the request key as launcher_id, on its sidecar and its ledger row; a retry
 *    of the same key creates nothing new; a continuation of an existing session
 *    keeps that session's first launcher; a session that cannot be created
 *    leaves no stamp and no row.
 *  - Rotation: FlowService::rotate() passes launcher 'rotation' in the request
 *    it hands to the launch dependency, for every receiver it launches; a dry
 *    run and a refused rotation launch nothing.
 *
 * The same fakes as test_launch_ledger_callers_quickprompt.php stand in for the
 * runtime and the headless manager, and a recording closure for the launch of a
 * rotation. No process, model or network is involved.
 */

require __DIR__ . '/lib/session_state.php';

use HostAgent\Runtimes\ClaudeHeadlessManagerClient;
use HostAgent\Runtimes\ClaudeHeadlessRuntime;
use HostAgent\Runtimes\RuntimeProvider;
use HostAgent\Services\QuickPromptService as HostQuickPrompt;
use HostAgent\SessionFlow\FlowService;
use HostAgent\SessionFlow\Thresholds;
use HostAgent\Stores\LaunchLedgerStore;
use HostAgent\Stores\SessionStatusStore;
use HostAgent\Stores\SidecarStore;

$root = state_env('provenance-callers');
putenv('SESSIONEER_DEBUG=0');
putenv('SESSIONEER_CLAIMS_CMD');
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

class ProvQpRuntime extends ClaudeHeadlessRuntime
{
    public int $creates = 0;
    public bool $failCreate = false;

    public function __construct()
    {
    }

    public function create(array $options): array
    {
        if ($this->failCreate) {
            return ['ok' => false, 'message' => 'no capacity'];
        }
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

        return ['ok' => true, 'id' => $name];
    }

    public function detail(string $sessionRef): array
    {
        return ['ok' => true, 'session' => []];
    }

    public function kill(string $sessionRef): array
    {
        return ['ok' => true];
    }

    public function set_mode(string $sessionRef, string $mode): array
    {
        return ['ok' => true];
    }
}

class ProvQpManager extends ClaudeHeadlessManagerClient
{
    public array $status = ['ok' => true, 'process' => 'running', 'state' => 'idle', 'open_turns' => 0];

    public function __construct()
    {
    }

    public function request(string $method, array $params = []): array
    {
        return $method === 'sessioneer/sendInput' ? ['ok' => true] : $this->status;
    }
}

/** @return array{0: mixed, 1: mixed} */
function stamp_of(string $name): array
{
    $row = SidecarStore::read_sidecar($name) ?? [];

    return [array_key_exists('launcher', $row) ? $row['launcher'] : '<missing>', array_key_exists('launcher_id', $row) ? $row['launcher_id'] : '<missing>'];
}

/** @return array{0: mixed, 1: mixed} */
function ledger_stamp(string $conv): array
{
    $row = LaunchLedgerStore::read('claude', $conv);

    return $row === null ? ['<no row>', '<no row>'] : [$row['launcher'], $row['launcher_id']];
}

$runtime = new ProvQpRuntime();
$manager = new ProvQpManager();
$host = new HostQuickPrompt(static fn (string $agent): RuntimeProvider => $runtime, $manager);

echo "Quick Prompt: a created session\n";
$key = hash('sha256', 'first prompt');
$created = $host->start(['input' => ['prompt' => 'hello', 'model' => 'sonnet'], 'key' => $key]);
assert_equal('session', $created['type'] ?? null, 'a new session is launched');
$id = (string)($created['session_id'] ?? '');
assert_equal('claude-headless-qp-1', $id, 'with the fake runtime name');
assert_equal(['quick prompt', $key], stamp_of($id), 'its sidecar says quick prompt with the request key as the id');
assert_equal(['quick prompt', $key], ledger_stamp('conv-qp-1'), 'and so does its ledger row');
assert_equal(64, strlen($key), 'the key is a 64-character hash, inside the 128-character limit');

echo "Quick Prompt: a retry creates nothing new\n";
$retry = $host->start(['input' => ['prompt' => 'hello', 'model' => 'sonnet'], 'key' => $key]);
assert_equal($id, $retry['session_id'] ?? null, 'the retry returns the same session');
assert_equal(1, $runtime->creates, 'no second session was created');
assert_equal(['quick prompt', $key], stamp_of($id), 'the stamp is unchanged');

echo "Quick Prompt: a continuation keeps the first launcher\n";
SessionStatusStore::update_status($id, ['mode' => 'auto', 'status' => 'idle', 'model' => 'sonnet']);
$key2 = hash('sha256', 'second prompt');
$continued = $host->start(['input' => ['prompt' => 'continue', 'session_id' => $id, 'model' => 'sonnet'], 'key' => $key2]);
assert_equal($id, $continued['session_id'] ?? null, 'the continuation reuses the session' . (isset($continued['session_id']) ? '' : ' - got ' . json_encode($continued)));
assert_equal(1, $runtime->creates, 'and creates nothing');
assert_equal(['quick prompt', $key], stamp_of($id), 'the launcher id is still the first request\'s key');
assert_equal(['quick prompt', $key], ledger_stamp('conv-qp-1'), 'and so is the ledger row');

echo "Quick Prompt: a second prompt gets its own key\n";
$key3 = hash('sha256', 'third prompt');
$second = $host->start(['input' => ['prompt' => 'another', 'model' => 'sonnet'], 'key' => $key3]);
assert_equal('claude-headless-qp-2', $second['session_id'] ?? null, 'a new session is created');
assert_equal(['quick prompt', $key3], stamp_of('claude-headless-qp-2'), 'stamped with its own key');
assert_equal(['quick prompt', $key3], ledger_stamp('conv-qp-2'), 'and its own ledger row');

echo "Quick Prompt: a session that cannot be created\n";
$rows = count(LaunchLedgerStore::list([], 1000));
$runtime->failCreate = true;
$failed = $host->start(['input' => ['prompt' => 'no room', 'model' => 'sonnet'], 'key' => hash('sha256', 'no room')]);
$runtime->failCreate = false;
assert_true(!isset($failed['session_id']), 'no session is handed out');
assert_equal($rows, count(LaunchLedgerStore::list([], 1000)), 'no ledger row is written');

echo "Quick Prompt: a broken ledger does not stop the prompt\n";
$goodLedger = (string)getenv('LEDGER_SQLITE_FILE');
file_put_contents($root . '/not-a-dir', 'x');
putenv('LEDGER_SQLITE_FILE=' . $root . '/not-a-dir/ledger.sqlite');
$key4 = hash('sha256', 'ledger down');
$survivor = $host->start(['input' => ['prompt' => 'ledger down', 'model' => 'sonnet'], 'key' => $key4]);
assert_equal('session', $survivor['type'] ?? null, 'the session is still launched' . (($survivor['type'] ?? '') === 'session' ? '' : ' - got ' . json_encode($survivor)));
assert_equal(['quick prompt', $key4], stamp_of((string)($survivor['session_id'] ?? '')), 'and its sidecar still carries the launcher');
putenv('LEDGER_SQLITE_FILE=' . $goodLedger);

echo "Rotation\n";
$UUID = '99999999-9999-4999-8999-999999999999';
SidecarStore::write_sidecar('src-rot', ['workdir' => '/w/src', 'agent_session_id' => $UUID, 'agent' => 'claude', 'runtime' => 'headless', 'profile' => 'work']);
SessionStatusStore::write_status('src-rot', ['status' => 'idle', 'mode' => 'plan']);
$known = ['src-rot' => ['context_tokens' => 260000, 'idle_seconds' => 60, 'source' => ['agent' => 'claude', 'profile' => 'work', 'status' => 'idle']]];
$launches = [];
$deps = [
    'clock' => static fn (): int => 2_000_000,
    'facts' => static fn (string $s, array $row): ?array => $known[$s] ?? null,
    'quota' => static fn (string $k): ?array => null,
    'receivers' => ['codex/main', 'claude/work'],
    'thresholds' => Thresholds::fromFile($root . '/none.conf'),
    'launch' => static function (array $req) use (&$launches): array {
        $launches[] = $req;
        $name = 'recv-' . count($launches);
        SidecarStore::write_sidecar($name, ['workdir' => $req['workdir'] ?? null, 'agent' => $req['agent'] ?? 'claude', 'runtime' => 'headless']);

        return ['ok' => true, 'name' => $name, 'message' => ''];
    },
    'runner' => static fn (string $command, string $conv): array => ['exit' => 0, 'stdout' => '[]'],
    'archive' => static fn (): array => ['ok' => true],
    'kill' => static fn (): array => ['ok' => true],
];
$reply = FlowService::rotate(['session' => 'src-rot', 'handoff_id' => '123'], $deps);
assert_equal(true, $reply['ok'] ?? null, 'a rotation succeeds' . (($reply['ok'] ?? false) === true ? '' : ' - got ' . json_encode($reply)));
assert_equal(1, count($launches), 'with exactly one launch');
assert_equal('rotation', $launches[0]['launcher'] ?? null, 'the receiver is launched with launcher rotation');
$reply = FlowService::rotate(['session' => 'src-rot', 'plan_id' => '456', 'agent' => 'codex'], $deps);
assert_equal(true, $reply['ok'] ?? null, 'a cross-agent rotation succeeds' . (($reply['ok'] ?? false) === true ? '' : ' - got ' . json_encode($reply)));
assert_equal('rotation', $launches[1]['launcher'] ?? null, 'and its launch carries launcher rotation too');
$count = count($launches);
$dry = FlowService::rotate(['session' => 'src-rot', 'handoff_id' => '123', 'dry_run' => true], $deps);
assert_equal(true, $dry['ok'] ?? null, 'a dry run succeeds');
assert_equal($count, count($launches), 'and launches nothing');
$refused = FlowService::rotate(['session' => 'no-such-source', 'handoff_id' => '123'], $deps);
assert_equal(false, $refused['ok'] ?? null, 'an unknown source is refused');
assert_equal($count, count($launches), 'and launches nothing');

test_exit();
