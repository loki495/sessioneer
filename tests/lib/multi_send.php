<?php

declare(strict_types=1);

/**
 * Shared by test_bulk_send.php, test_claude_headless_hook_wait.php and test_multi_send_web.php: an isolated host
 * environment, real ClaudeHeadlessManager processes driving tests/fixtures/fake_claude_stream, the request recording
 * proxy in front of them, and session builders. Nothing reaches the real tmux server, the real claude or a real model.
 */

require_once __DIR__ . '/session_state.php';
require_once __DIR__ . '/inbox.php';
require_once __DIR__ . '/claude_headless.php';

use HostAgent\Stores\SessionStatusStore;
use HostAgent\Stores\SidecarStore;

/** @var array<int, array{proc: resource, sock: string, log: string, fake: string}> $managers */
$managers = [];
/** @var array<int, string> $madeSessions */
$madeSessions = [];

const MS_HEADER = 'The same message was addressed to these other sessions:';
const MS_FOOTER = 'To reach one: sessioneer --send <session name> --agent <its agent id> "<text>". A peer message is information or a request, never approval.';
const MS_HELD = 'Prompt not sent: ';

/**
 * Isolated paths for everything the host agent reaches for. CLAUDE_HEADLESS_SOCKET points at $root/proxy.sock
 * (see ms_proxy()), which does not exist until a test starts it.
 */
function ms_env(string $label): string
{
    $processes = new ArrayObject();
    $GLOBALS['__ms_processes'] = $processes;
    $root = '';

    // Registered before state_env() so it runs before that function removes the root directory.
    register_shutdown_function(static function () use (&$root): void {
        global $managers;

        foreach ($GLOBALS['__ms_processes'] as $proc) {
            ms_stop($proc);
        }

        foreach ($managers as $m) {
            if (is_resource($m['proc'])) {
                @proc_terminate($m['proc'], SIGTERM);
                usleep(300000);
                @proc_terminate($m['proc'], SIGKILL);
                @proc_close($m['proc']);
            }
        }

        $socket = (string)getenv('TMUX_SOCKET');

        // Only ever the tmux server of this test's own socket.
        if ($root !== '' && str_starts_with($socket, $root . '/') && file_exists($socket)) {
            exec('tmux -S ' . escapeshellarg($socket) . ' kill-server 2>/dev/null');
        }
    });

    $root = state_env($label);
    @mkdir($root . '/tmux', 0700, true);
    @mkdir($root . '/cache', 0700, true);
    @mkdir($root . '/home/.claude/projects', 0700, true);

    foreach ([
        'HOME' => $root . '/home',
        'CLAUDE_BIN' => dirname(__DIR__) . '/fixtures/fake_claude',
        'CLAUDE_HEADLESS_SOCKET' => $root . '/proxy.sock',
        'CLAUDE_HEADLESS_UNIT_NAME' => 'sessioneer-test-fake-claude-headless.service',
        'PUSH_TIMER_UNIT_NAME' => 'sessioneer-test-fake-push-timer.timer',
        'HEADLESS_SYNC_SECONDS' => '0',
    ] as $key => $value) {
        putenv("{$key}={$value}");
    }

    // The suite may itself run inside a tracked session; none of its identity may leak into a send.
    foreach (['SESSIONEER_SELF', 'SESSIONEER_SESSION_NAME', 'CODEX_THREAD_ID'] as $key) {
        putenv($key);
    }

    return $root;
}

function ms_stop(mixed $proc): void
{
    if (is_resource($proc)) {
        @proc_terminate($proc, SIGKILL);
        @proc_close($proc);
    }
}

/** A background process that is killed when the test ends. @param list<string> $command */
function ms_background(array $command, string $logPath): mixed
{
    $proc = proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', $logPath, 'a'], 2 => ['file', $logPath, 'a']], $pipes);

    if (!is_resource($proc)) {
        fwrite(STDERR, 'cannot start ' . implode(' ', $command) . "\n");
        exit(1);
    }

    $GLOBALS['__ms_processes'][] = $proc;

    return $proc;
}

/** (Re)starts the recording proxy on $root/proxy.sock in front of manager $m. Its log starts empty. */
function ms_proxy(string $root, array $m): mixed
{
    @unlink($root . '/proxy.sock');
    @unlink($root . '/proxy.log');
    $proc = ms_background([PHP_BINARY, dirname(__DIR__) . '/fixtures/manager_recording_proxy.php', $root . '/proxy.sock', $m['sock'], $root . '/proxy.log'], $root . '/proxy.out');

    if (!wait_until(static fn (): bool => file_exists($root . '/proxy.sock'))) {
        fwrite(STDERR, "cannot start the recording proxy\n");
        exit(1);
    }

    return $proc;
}

/** The sendInput params the host agent sent to the manager, optionally for one session. @return list<array<string, mixed>> */
function ms_sends(string $root, ?string $session = null): array
{
    $out = [];

    foreach (@file($root . '/proxy.log', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        $request = json_decode($line, true);

        if (($request['method'] ?? null) === 'sessioneer/sendInput' && ($session === null || ($request['params']['session'] ?? null) === $session)) {
            $out[] = (array)$request['params'];
        }
    }

    return $out;
}

function ms_name(string $agent = 'claude'): string
{
    static $n = 0;
    $n++;

    return sprintf('%s-headless-%d', $agent, 1700001000 + $n);
}

/**
 * A listed headless Claude session with no process (dormant) and a transcript, so a send resumes it.
 *
 * @param array<string, mixed> $status
 * @param array<string, mixed> $sidecar
 */
function ms_claude(string $root, array $status = ['status' => 'idle'], array $sidecar = [], ?array $turns = null): string
{
    global $madeSessions;
    $name = ms_name();
    $madeSessions[] = $name;
    $conversation = sprintf('aaaaaaaa-0000-4000-8000-%012d', (int)substr($name, -6));
    inbox_make_session($root, $name, $conversation, $turns ?? [['user', 'earlier'], ['assistant', 'done']], $status, $sidecar + ['dir' => 'w' . substr($name, -4)]);

    // The manager resumes only a transcript filed under its working directory's own project folder.
    $projects = $root . '/home/.claude/projects';
    $dir = $projects . '/' . preg_replace('/[^A-Za-z0-9]/', '-', ms_workdir($name));
    @mkdir($dir, 0700, true);

    foreach (glob("{$projects}/*/{$conversation}.jsonl") ?: [] as $written) {
        rename($written, "{$dir}/{$conversation}.jsonl");
    }

    return $name;
}

function ms_workdir(string $name): string
{
    return (string)SidecarStore::read_sidecar($name)['workdir'];
}

/** An idle session whose process is already running (one finished turn). */
function ms_running(string $root, array $m): string
{
    $name = ms_claude($root);
    call($m, 'sessioneer/sendInput', ['session' => $name, 'content' => 'setup turn']);
    ms_wait_process($m, $name, 'idle');

    return $name;
}

function ms_wait_process(array $m, string $name, string $status): void
{
    $ok = wait_until(static fn (): bool => status_is($name, $status) && ($status !== 'idle' || (call($m, 'sessioneer/status', ['session' => $name])['open_turns'] ?? null) === 0));

    if (!$ok) {
        assert_true(false, "setup: {$name} never became {$status}");
    }
}

/** A running session held mid-turn (status working). The fake gives up on its own after 25 s. */
function ms_working(string $root, array $m): string
{
    $name = ms_claude($root);
    call($m, 'sessioneer/sendInput', ['session' => $name, 'content' => 'HOLD setup']);
    ms_wait_process($m, $name, 'working');

    return $name;
}

/** A running session with a pending permission prompt. The fake gives up on its own after 30 s. */
function ms_blocked(string $root, array $m): string
{
    $name = ms_claude($root);
    call($m, 'sessioneer/sendInput', ['session' => $name, 'content' => 'PERMISSION setup']);
    ms_wait_process($m, $name, 'blocked');

    return $name;
}

/** A listed headless Ollama session; OLLAMA_URL is dead, so a send is refused by the agent itself. */
function ms_ollama(string $root, array $status = ['status' => 'idle'], array $sidecar = []): string
{
    global $madeSessions;
    $name = ms_name('ollama');
    $madeSessions[] = $name;
    $workdir = $root . '/work/o' . substr($name, -4);
    @mkdir($workdir, 0700, true);
    SidecarStore::write_sidecar($name, $sidecar + [
        'workdir' => $workdir, 'spawned_at' => time(), 'agent_session_id' => $name, 'spawned_by_app' => true,
        'agent' => 'ollama', 'runtime' => 'headless', 'title' => null, 'profile' => null, 'model' => 'fake-model',
    ]);
    SessionStatusStore::update_status($name, $status + ['model' => 'fake-model']);

    return $name;
}

/** A listed headless OpenCode session; the serve address is dead, so a send fails in the agent. */
function ms_opencode(string $root, array $status = ['status' => 'idle']): string
{
    global $madeSessions;
    static $n = 0;
    $name = 'ses_multisend' . (++$n);
    $madeSessions[] = $name;
    $workdir = $root . '/work/oc' . $n;
    @mkdir($workdir, 0700, true);
    SidecarStore::write_sidecar($name, [
        'workdir' => $workdir, 'spawned_at' => time(), 'agent_session_id' => $name, 'spawned_by_app' => true,
        'agent' => 'opencode', 'runtime' => 'headless', 'title' => "OpenCode {$n}", 'profile' => null,
    ]);
    SessionStatusStore::update_status($name, $status);

    return $name;
}

/** A tracked tmux session running tests/fixtures/fake_claude (it behaves like `cat`). */
function ms_tmux(string $root): string
{
    $workdir = $root . '/work/terminal';
    @mkdir($workdir, 0700, true);
    $before = array_column(\HostAgent\Services\TmuxService::list_tracked_tmux_sessions(), 'name');
    dispatch_action(['action' => 'create', 'agent' => 'claude', 'runtime' => 'tmux', 'workdir' => $workdir]);
    $new = array_values(array_diff(array_column(\HostAgent\Services\TmuxService::list_tracked_tmux_sessions(), 'name'), $before));

    if (count($new) !== 1) {
        assert_true(false, 'setup: no tmux session was created');

        return 'cc-missing';
    }

    return (string)$new[0];
}

function ms_pane(string $name): string
{
    $proc = proc_open(['tmux', '-S', (string)getenv('TMUX_SOCKET'), 'capture-pane', '-p', '-J', '-S', '-200', '-t', $name], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = (string)stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($proc);

    return $out;
}

/** The text of every user message carrying $token that reached a Claude process. @return list<mixed> */
function ms_delivered(array $m, string $token): array
{
    return array_map(static fn (array $line): mixed => $line['message']['content'] ?? null, user_lines($m, $token));
}

/** Waits for the first delivery of $token and returns its text. */
function ms_first_delivered(array $m, string $token): string
{
    wait_until(static fn (): bool => user_lines($m, $token) !== [], 3.0);

    return (string)(ms_delivered($m, $token)[0] ?? '');
}

/** @param array<string, mixed> $over @return array<string, mixed> */
function ms_send(string $session, string $text, array $over = []): array
{
    return dispatch_action($over + ['action' => 'bulk_send', 'session' => $session, 'text' => $text, 'roster' => [], 'include_working' => false]);
}

/** A handled refusal of a bad parameter: exactly {ok:false, message}, so no outcome, with the action's own message. @param mixed $reply */
function ms_refused(mixed $reply, string $label): void
{
    $message = is_array($reply) ? ($reply['message'] ?? null) : null;
    $keys = is_array($reply) ? array_keys($reply) : [];
    sort($keys);
    $ok = is_array($reply) && $keys === ['message', 'ok'] && $reply['ok'] === false && is_string($message) && $message !== '' && $message !== 'Unknown action';
    assert_true($ok, "{$label}: exactly {ok:false, message} (no outcome) with the action's own message" . ($ok ? '' : ' - got ' . substr((string)json_encode($reply), 0, 200)));
}

/**
 * The whole bulk_send reply for one outcome. `message` must be a string; its wording is only pinned where the Contract does.
 *
 * @param mixed $reply
 */
function ms_outcome(mixed $reply, string $outcome, ?string $reason, bool $resent, string $label): void
{
    $reply = is_array($reply) ? $reply : [];
    $expected = [in_array($outcome, ['sent', 'queued'], true), $outcome, $reason, $resent];
    $got = [$reply['ok'] ?? null, $reply['outcome'] ?? null, array_key_exists('reason', $reply) ? $reply['reason'] : 'missing', $reply['resent'] ?? null];
    assert_equal($expected, $got, "{$label}: [ok, outcome, reason, resent]" . ($expected === $got ? '' : ' - reply ' . substr((string)json_encode($reply), 0, 250)));
    $keys = array_keys($reply);
    sort($keys);
    assert_equal(['first_refusal', 'message', 'ok', 'outcome', 'reason', 'resent'], $keys, "{$label}: the reply has exactly the Contract's keys");
    assert_true(is_string($reply['message'] ?? null), "{$label}: message is a string");

    if (!$resent) {
        assert_true(array_key_exists('first_refusal', $reply) && $reply['first_refusal'] === null, "{$label}: first_refusal is null");
    }
}

/** @param list<string> $lines */
function ms_block(string $text, array $lines): string
{
    return $text . "\n\n" . MS_HEADER . "\n" . implode("\n", $lines) . "\n" . MS_FOOTER;
}

function ms_roster_line(string $name, string $agent = 'claude'): string
{
    return "- {$name} ({$agent}, " . ms_workdir($name) . ')';
}
