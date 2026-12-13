<?php

declare(strict_types=1);

/**
 * `task_id` on the `launch` host-agent action for the agents that cannot be bound to a Dibs step (codex, ollama,
 * opencode). Written from the Contract only. Intent notes:
 *  - a request carrying a valid task_id is refused for each of the three agents, new session and resume alike, with
 *    {ok:false, message} naming the agent and `--task`, and creates or sends nothing (no thread, no serve session, no
 *    sidecar, no chat turn);
 *  - an invalid task_id (non-digit string, 0, leading zero, an array, 11 digits) is refused for every agent with
 *    `--task must be a Dibs id, digits only` and creates nothing, Claude included;
 *  - the backends are scripted recorders that fail every call, and the Ollama server is tests/fixtures/ollama_stub.php,
 *    so no model, Codex process or OpenCode server is ever involved; every request is otherwise valid, so the refusal
 *    cannot come from some other check.
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/lib/assert.php';
require_once __DIR__ . '/lib/free_port.php';

$root = sys_get_temp_dir() . '/sessioneer-test-task-binding-agents-' . getmypid() . '-' . bin2hex(random_bytes(3));
@mkdir($root . '/work', 0700, true);
@mkdir($root . '/sidecars', 0700, true);
@mkdir($root . '/cache', 0700, true);
@mkdir($root . '/home/.claude/projects', 0700, true);

use HostAgent\Agents\CodexAdapter;
use HostAgent\Launch\CodexSessionLauncher;
use HostAgent\Launch\OpenCodeSessionLauncher;
use HostAgent\Runtimes\CodexBridgeClient;
use HostAgent\Runtimes\CodexHeadlessRuntime;
use HostAgent\Runtimes\OpenCodeServeClient;
use HostAgent\Services\Config;
use HostAgent\Stores\SessionStatusStore;
use HostAgent\Stores\SidecarStore;
use HostAgent\Stores\SqliteDb;

$realSidecarDir = Config::sidecar_dir();
$stateFile = $root . '/stub-state.json';
file_put_contents($stateFile, json_encode(['mode' => 'normal']));
$port = test_free_port();

foreach ([
    'HOME' => $root . '/home',
    'HOME_ROOT' => $root . '/home',
    'SIDECAR_DIR' => $root . '/sidecars',
    'SESSIONS_SQLITE_FILE' => $root . '/sessions.sqlite',
    'PUSH_SQLITE_FILE' => $root . '/push.sqlite',
    'CACHE_DIR' => $root . '/cache',
    'TMUX_SOCKET' => $root . '/tmux/socket',
    'SESSION_LIST_CACHE_TTL_SECONDS' => '0',
    'CLAUDE_HEADLESS_SOCKET' => $root . '/no-manager.sock',
    'CODEX_BRIDGE_SOCKET' => $root . '/no-codex-bridge.sock',
    'OPENCODE_SERVE_URL' => 'http://127.0.0.1:1',
    'OPENCODE_DB_PATH' => $root . '/no-opencode.db',
    'OPENCODE_PASSWORD' => '',
    'OLLAMA_URL' => "http://127.0.0.1:{$port}",
] as $key => $value) {
    putenv("{$key}={$value}");
}

if (Config::sidecar_dir() === $realSidecarDir) {
    fwrite(STDERR, "REFUSING TO RUN: SIDECAR_DIR resolves to the real host sidecar dir.\n");
    exit(1);
}

require_once dirname(__DIR__) . '/host-agent/lib/Sessions.php';

$server = proc_open(
    [PHP_BINARY, '-S', "127.0.0.1:{$port}", __DIR__ . '/fixtures/ollama_stub.php', $stateFile],
    [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
    $serverPipes
);

register_shutdown_function(static function () use (&$server, $root): void {
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }

    SqliteDb::reset_connections_for_tests();
    @exec('rm -rf ' . escapeshellarg($root));
});

$up = false;

for ($i = 0; $i < 30 && !$up; $i++) {
    usleep(100000);
    $up = @file_get_contents("http://127.0.0.1:{$port}/api/version") !== false;
}

assert_true($up, 'the Ollama stub is reachable on the reserved port');

/** A Codex bridge that records every call and fails it: nothing here may start or message a thread. */
class RecordingCodexClient extends CodexBridgeClient
{
    /** @var list<string> */
    public array $methods = [];

    public function request(string $method, array $params = []): array
    {
        $this->methods[] = $method;

        return ['ok' => false, 'message' => 'recorder: ' . $method . ' refused'];
    }

    /** The methods that would create or drive a thread. @return list<string> */
    public function mutations(): array
    {
        return array_values(array_filter($this->methods, static fn (string $m): bool => in_array($m, ['thread/start', 'thread/resume', 'sessioneer/sendInput'], true)));
    }
}

/** An OpenCode serve that records every call and fails it. */
class RecordingOpenCodeServe extends OpenCodeServeClient
{
    /** @var list<string> */
    public array $methods = [];

    public function create_session(string $directory, ?string $title = null): array
    {
        $this->methods[] = 'create_session';

        return ['ok' => false, 'message' => 'recorder: create refused'];
    }

    public function resume_session(string $sessionId, string $directory): array
    {
        $this->methods[] = 'resume_session';

        return ['ok' => false, 'message' => 'recorder: resume refused'];
    }

    public function get_session(string $sessionId): array
    {
        $this->methods[] = 'get_session';

        return ['ok' => false, 'message' => 'recorder: not found'];
    }

    public function send_message(string $sessionId, string $text, array $attachmentPaths = []): array
    {
        $this->methods[] = 'send_message';

        return ['ok' => false, 'message' => 'recorder: send refused'];
    }

    public function set_model(string $sessionId, string $providerID, string $modelId): array
    {
        $this->methods[] = 'set_model';

        return ['ok' => false, 'message' => 'recorder: model refused'];
    }

    /** @return list<string> */
    public function mutations(): array
    {
        return array_values(array_filter($this->methods, static fn (string $m): bool => in_array($m, ['create_session', 'resume_session', 'send_message', 'set_model'], true)));
    }
}

$codexClient = new RecordingCodexClient();
$codex = new CodexSessionLauncher(new CodexHeadlessRuntime($codexClient, static fn (): array => ['exit' => 1, 'stdout' => '', 'stderr' => 'codex binary must not run'], '/nonexistent/codex'), new CodexAdapter($codexClient));
$opencodeServe = new RecordingOpenCodeServe();
$opencode = new OpenCodeSessionLauncher($opencodeServe);

$workdir = $root . '/work/project';
@mkdir($workdir, 0700, true);

$sidecarCount = static fn (): int => count(SidecarStore::list_runtime_sidecars('headless'));

/** @param array<string, mixed> $request @return array<string, mixed> */
$viaHost = static fn (string $agent, array $request): array => dispatch_action(['action' => 'launch', 'agent' => $agent] + $request);

/** The request that would otherwise launch (or resume) successfully, per agent. @return array<string, array<string, mixed>> */
$valid = [
    'codex' => ['new session' => ['workdir' => $workdir, 'prompt' => 'hi'], 'resume' => ['agent_session_id' => 'thr-existing', 'workdir' => $workdir, 'prompt' => 'hi']],
    'ollama' => ['new session' => ['workdir' => $workdir, 'prompt' => 'hi', 'model' => 'chat-one:1b'], 'resume' => ['agent_session_id' => 'ollama-headless-19700101-000000', 'prompt' => 'hi']],
    'opencode' => ['new session' => ['workdir' => $workdir, 'prompt' => 'hi'], 'resume' => ['agent_session_id' => 'ses_existing', 'workdir' => $workdir, 'prompt' => 'hi']],
];

echo "A valid task_id is meaningless for codex, ollama and opencode\n";
foreach ($valid as $agent => $forms) {
    foreach ($forms as $form => $request) {
        foreach (['2882', '1'] as $id) {
            $before = $sidecarCount();
            $reply = $viaHost($agent, $request + ['task_id' => $id]);
            assert_equal(false, $reply['ok'] ?? null, "{$agent} {$form} with task_id {$id}: refused");
            $message = (string)($reply['message'] ?? '');
            assert_contains('--task', $message, "{$agent} {$form} with task_id {$id}: names --task");
            assert_true(stripos($message, $agent) !== false, "{$agent} {$form} with task_id {$id}: names the agent (got: {$message})");
            assert_equal($before, $sidecarCount(), "{$agent} {$form} with task_id {$id}: no session was created");
        }
    }
}

// The same refusal straight from the launchers (the contract is on the launcher, not only the dispatch).
foreach (['new session', 'resume'] as $form) {
    $reply = $codex->launch($valid['codex'][$form] + ['task_id' => '2882']);
    assert_equal(false, $reply['ok'] ?? null, "the Codex launcher, {$form}: refused");
    assert_true(stripos((string)($reply['message'] ?? ''), 'codex') !== false && str_contains((string)($reply['message'] ?? ''), '--task'), "the Codex launcher, {$form}: names the agent and --task");
    $reply = $opencode->launch($valid['opencode'][$form] + ['task_id' => '2882']);
    assert_equal(false, $reply['ok'] ?? null, "the OpenCode launcher, {$form}: refused");
    assert_true(stripos((string)($reply['message'] ?? ''), 'opencode') !== false && str_contains((string)($reply['message'] ?? ''), '--task'), "the OpenCode launcher, {$form}: names the agent and --task");
}
assert_equal([], $codexClient->mutations(), 'no Codex thread was started, resumed or messaged');
assert_equal([], $opencodeServe->mutations(), 'no OpenCode session was created, resumed or messaged');
assert_equal(0, $sidecarCount(), 'and no sidecar exists for any agent');

echo "An invalid task_id is refused for every agent\n";
foreach ([
    'letters' => 'abc',
    'digits then letters' => '12abc',
    'string zero' => '0',
    'int zero' => 0,
    'leading zero' => '007',
    'minus sign' => '-5',
    'eleven digits' => '12345678901',
    'an array' => ['5'],
] as $label => $bad) {
    foreach ($valid + ['claude' => ['new session' => ['workdir' => $workdir, 'prompt' => 'hi'], 'resume' => ['agent_session_id' => 'conv-none', 'workdir' => $workdir, 'prompt' => 'hi']]] as $agent => $forms) {
        foreach ($forms as $form => $request) {
            $reply = $viaHost($agent, $request + ['task_id' => $bad]);
            assert_equal(false, $reply['ok'] ?? null, "{$agent} {$form} with {$label}: refused");
            assert_contains('--task must be a Dibs id, digits only', (string)($reply['message'] ?? ''), "{$agent} {$form} with {$label}: says the id is invalid");
        }
    }

    foreach (['new session', 'resume'] as $form) {
        $reply = $codex->launch($valid['codex'][$form] + ['task_id' => $bad]);
        assert_contains('--task must be a Dibs id, digits only', (string)($reply['message'] ?? ''), "the Codex launcher, {$form}, {$label}: says the id is invalid");
        $reply = $opencode->launch($valid['opencode'][$form] + ['task_id' => $bad]);
        assert_contains('--task must be a Dibs id, digits only', (string)($reply['message'] ?? ''), "the OpenCode launcher, {$form}, {$label}: says the id is invalid");
    }
}
assert_equal([], $codexClient->mutations(), 'no invalid id started or messaged a Codex thread');
assert_equal([], $opencodeServe->mutations(), 'no invalid id created or messaged an OpenCode session');
assert_equal(0, $sidecarCount(), 'no invalid id created a session for any agent');

echo "Without task_id the refusal does not apply\n";
$plain = $viaHost('ollama', $valid['ollama']['new session']);
assert_true(($plain['ok'] ?? false) === true, 'an Ollama launch without task_id still works' . (($plain['ok'] ?? false) === true ? '' : ' - got ' . json_encode($plain)));
$plainName = (string)($plain['name'] ?? '');
assert_true(!array_key_exists('task_id', SidecarStore::read_sidecar($plainName) ?? []) || SidecarStore::read_sidecar($plainName)['task_id'] === null, 'and stores no binding');

if ($plainName !== '') {
    $deadline = microtime(true) + 15.0;

    while (microtime(true) < $deadline && (SessionStatusStore::read_status($plainName)['status'] ?? null) === 'working') {
        usleep(100000);
    }

    $pid = \HostAgent\Services\OllamaTranscriptService::running_pid($plainName);

    if ($pid !== null && function_exists('posix_kill')) {
        @posix_kill($pid, SIGTERM);
    }

    SidecarStore::delete_sidecar($plainName);
    SessionStatusStore::delete_status($plainName);
}

test_exit();
