<?php

declare(strict_types=1);

/**
 * Phase 3 (dashboard Inbox), the host action `ask_context` (Contract 7, part 3): "Ask the session". Written before the
 * implementation, from the Contract only. A REAL ClaudeHeadlessManager drives the scripted tests/fixtures/fake_claude_stream
 * (never the real `claude`, never billable); the line the fake process reads is the evidence of what was sent.
 * Intent notes per group:
 *  - sent: on a fresh listing that shows the session idle, with no pending prompt, writable, exactly one message goes to
 *    it, and the text is the Contract's sentence word for word;
 *  - refused: a working session, a session with a pending prompt, a terminal session (never writable, Contract 13.2), an unknown session
 *    and a missing session name each get {ok: false, message} and NOTHING is sent (counted on the fake's own log);
 *    each of those is given the "Waiting on Andres:" line, so only the other condition can be the reason;
 *  - state: the host also requires record.state to start with "Waiting on Andres:" (Contract 11.4); no state, another
 *    status line or a different "Waiting on" kind is refused with {ok: false, message} and nothing is sent.
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/lib/assert.php';
require_once __DIR__ . '/lib/inbox.php';
require_once __DIR__ . '/lib/claude_headless.php';

$root = sys_get_temp_dir() . '/sessioneer-test-inbox-ask-' . getmypid();
@mkdir($root . '/home/.claude/projects', 0700, true);
@mkdir($root . '/work/project', 0700, true);

$realTmuxSocket = \HostAgent\Services\Config::tmux_socket();
$realSidecarDir = \HostAgent\Services\Config::sidecar_dir();

foreach ([
    'TMUX_SOCKET' => $root . '/tmux/socket', 'CLAUDE_BIN' => __DIR__ . '/fixtures/fake_claude', 'CACHE_DIR' => $root . '/cache',
    'SIDECAR_DIR' => $root . '/sidecars', 'SESSIONS_SQLITE_FILE' => $root . '/sessions.sqlite', 'PUSH_SQLITE_FILE' => $root . '/push.sqlite',
    'SESSION_LIST_CACHE_TTL_SECONDS' => '0', 'OPENCODE_SERVE_URL' => 'http://127.0.0.1:1', 'OPENCODE_DB_PATH' => $root . '/no-opencode.db',
    'CODEX_BRIDGE_SOCKET' => $root . '/no-codex-bridge.sock', 'SOCKET_CLIENT_FAIL_FAST_IF_ABSENT' => '1', 'HEADLESS_SYNC_SECONDS' => '0',
    'HOME_ROOT' => $root . '/home', 'CLAUDE_HEADLESS_SOCKET' => $root . '/mgr.sock',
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
    $socket = (string)getenv('TMUX_SOCKET');
    if (str_starts_with($socket, $root . '/')) {
        exec('tmux -S ' . escapeshellarg($socket) . ' kill-server 2>/dev/null');
    }
    exec('rm -rf ' . escapeshellarg($root));
});

const IB_ASK_SENTENCE = 'Explain the question you are waiting on in at most 5 lines, for someone who forgot this work: what you are doing, what you need decided, the options, and what you recommend. Take no other action.';

/** @param array<string, mixed> $request @return array<string, mixed> */
function act(array $request): array
{
    return dispatch_action($request);
}

function status_of(string $name): string
{
    return (string)(act(['action' => 'session_detail', 'session' => $name])['status'] ?? '?');
}

/** The text of every user line that reached any fake process and carries the start of the Contract's sentence. */
function ask_lines(array $m): array
{
    return user_lines($m, 'Explain the question you are waiting on');
}

/** A refusal is a handled {ok: false, message} from the action itself, not the dispatcher not knowing it. */
function assert_refused(array $reply, string $label): void
{
    assert_equal(false, $reply['ok'] ?? null, "{$label}: refused");
    $message = $reply['message'] ?? null;
    assert_true(is_string($message) && $message !== '' && $message !== 'Unknown action', "{$label}: with the action's own message" . (is_string($message) ? " (got '{$message}')" : ''));
}

/** Records a status line for the session's conversation, the way the hooks do. */
function ask_set_state(string $name, string $text): void
{
    $conversation = (string)(act(['action' => 'session_detail', 'session' => $name])['agent_session_id'] ?? '');
    assert_true($conversation !== '', "{$name}: has a conversation id");
    SessionStateStore::merge($conversation, ['state' => $text], time());
}

/** A session with a live fake process whose first turn has finished; its conversation id is known. */
function ask_ready_session(array $m, string $label): string
{
    global $root;
    static $n = 0;
    $name = sprintf('claude-headless-ask%d-%s-%d', getmypid(), $label, ++$n);
    make_session($root, $name);
    assert_true((act(['action' => 'send_message', 'session' => $name, 'text' => "warm up {$label}"])['ok'] ?? false) === true, "{$label}: the first message is delivered");
    assert_true((bool)wait_until(static fn (): bool => status_of($name) === 'idle' && has_result($m, "echo: warm up {$label}")), "{$label}: the first turn finishes");

    return $name;
}

$m = start_manager($root, 'mgr');
assert_true(file_exists($m['sock']), 'the manager is up');

inbox_group('ask_context sends the Contract sentence to an idle, writable session without a prompt', static function () use ($m): void {
    $name = ask_ready_session($m, 'happy');
    $conversation = (string)(act(['action' => 'session_detail', 'session' => $name])['agent_session_id'] ?? '');
    assert_true($conversation !== '', 'the session has a conversation id');
    SessionStateStore::merge($conversation, ['state' => 'Waiting on Andres: pick a name'], time());
    $before = count(ask_lines($m));
    $reply = act(['action' => 'ask_context', 'session' => $name]);
    assert_equal(true, $reply['ok'] ?? null, 'ask_context succeeds' . (($reply['ok'] ?? false) === true ? '' : ' - got ' . json_encode($reply)));
    assert_true((bool)wait_until(static fn (): bool => count(ask_lines($m)) === $before + 1), 'exactly one message reached the session');
    $lines = ask_lines($m);
    $content = (array)($lines[count($lines) - 1]['message']['content'] ?? []);
    $text = is_string($lines[count($lines) - 1]['message']['content'] ?? null)
        ? $lines[count($lines) - 1]['message']['content']
        : implode('', array_map(static fn (mixed $b): string => is_array($b) ? (string)($b['text'] ?? '') : '', $content));
    assert_equal(IB_ASK_SENTENCE, $text, 'and it is the Contract sentence, word for word');
    assert_equal('user', $lines[count($lines) - 1]['type'] ?? null, 'sent as an ordinary user message');
    assert_true((bool)wait_until(static fn (): bool => status_of($name) === 'idle'), 'the session answers and is idle again');
    act(['action' => 'kill', 'session' => $name]);
});

inbox_group('ask_context needs the "Waiting on Andres:" status line', static function () use ($m): void {
    $name = ask_ready_session($m, 'state');
    $before = count(ask_lines($m));
    assert_refused(act(['action' => 'ask_context', 'session' => $name]), 'no status line recorded');
    foreach (['All planned work is done.', 'Waiting on other work: the build', 'Safe to archive this session.', 'Continue in this session: x', 'waiting on andres: lower case', ' Waiting on Andres: leading space'] as $state) {
        ask_set_state($name, $state);
        assert_refused(act(['action' => 'ask_context', 'session' => $name]), "state \"{$state}\"");
    }
    usleep(400000);
    assert_equal($before, count(ask_lines($m)), 'nothing was sent for any of them');
    ask_set_state($name, 'Waiting on Andres: now it is right');
    assert_equal(true, act(['action' => 'ask_context', 'session' => $name])['ok'] ?? null, 'with the right line the same session is asked');
    assert_true((bool)wait_until(static fn (): bool => count(ask_lines($m)) === $before + 1), 'and exactly one message arrives');
    wait_until(static fn (): bool => status_of($name) === 'idle');
    act(['action' => 'kill', 'session' => $name]);
});

inbox_group('ask_context refuses a working session and sends nothing', static function () use ($m): void {
    $name = ask_ready_session($m, 'busy');
    ask_set_state($name, 'Waiting on Andres: pick a name');
    act(['action' => 'send_message', 'session' => $name, 'text' => 'SLOW work']);
    assert_true((bool)wait_until(static fn (): bool => status_of($name) === 'working'), 'the session is working');
    $before = count(ask_lines($m));
    $reply = act(['action' => 'ask_context', 'session' => $name]);
    assert_refused($reply, 'ask_context');
    usleep(400000);
    assert_equal($before, count(ask_lines($m)), 'and nothing was sent');
    act(['action' => 'send_escape', 'session' => $name]);
    wait_until(static fn (): bool => status_of($name) === 'idle');
    act(['action' => 'kill', 'session' => $name]);
});

inbox_group('ask_context refuses a session with a pending prompt and sends nothing', static function () use ($m): void {
    $name = ask_ready_session($m, 'blocked');
    ask_set_state($name, 'Waiting on Andres: pick a name');
    act(['action' => 'send_message', 'session' => $name, 'text' => 'PERMISSION please']);
    assert_true((bool)wait_until(static fn (): bool => status_of($name) === 'blocked'), 'the session has a pending prompt');
    $before = count(ask_lines($m));
    $reply = act(['action' => 'ask_context', 'session' => $name]);
    assert_refused($reply, 'ask_context');
    usleep(400000);
    assert_equal($before, count(ask_lines($m)), 'and nothing was sent');
    assert_equal('blocked', status_of($name), 'the prompt is still pending');
    act(['action' => 'answer_prompt', 'session' => $name, 'option' => 1]);
    wait_until(static fn (): bool => status_of($name) === 'idle');
    act(['action' => 'kill', 'session' => $name]);
});

inbox_group('ask_context refuses a terminal session even with a conversation id and the status line, and types nothing', static function () use ($m, $root): void {
    $created = act(['action' => 'create', 'agent' => 'claude', 'runtime' => 'tmux', 'workdir' => $root . '/work/project']);
    assert_equal(true, $created['ok'] ?? null, 'a terminal session exists for the test' . (($created['ok'] ?? false) === true ? '' : ' - got ' . json_encode($created)));
    $names = array_column(HostAgent\Services\TmuxService::list_tracked_tmux_sessions(), 'name');
    $tmux = (string)($names[0] ?? '');
    assert_true(str_starts_with($tmux, 'cc-'), 'it is a tmux session (cc-*)');
    // Everything else would allow the ask (a conversation id and the "Waiting on Andres:" line), so the refusal is because it is a terminal (Contract 13.2).
    $conversation = 'ffffffff-7777-4777-8777-ffffffffff01';
    SidecarStore::write_sidecar($tmux, ['agent_session_id' => $conversation] + (SidecarStore::read_sidecar($tmux) ?? []));
    SessionStateStore::merge($conversation, ['state' => 'Waiting on Andres: pick a name'], time());
    $listed = array_column((array)(act(['action' => 'list'])['sessions'] ?? []), null, 'name')[$tmux] ?? [];
    assert_equal($conversation, $listed['agent_session_id'] ?? null, 'the terminal session now lists with a conversation id');
    assert_equal('Waiting on Andres: pick a name', $listed['record']['state']['value'] ?? null, 'and the Waiting on Andres line');
    assert_true(($listed['runtime'] ?? 'tmux') !== 'headless', 'while its runtime is not headless');
    $reply = act(['action' => 'ask_context', 'session' => $tmux]);
    assert_refused($reply, 'ask_context');
    usleep(300000);
    $pane = (string)shell_exec('tmux -S ' . escapeshellarg((string)getenv('TMUX_SOCKET')) . ' capture-pane -p -t ' . escapeshellarg($tmux) . ' 2>/dev/null');
    assert_true(!str_contains($pane, 'Explain the question'), 'nothing was typed into its pane');
    act(['action' => 'kill', 'session' => $tmux]);
});

inbox_group('ask_context: unknown, missing and malformed session names', static function () use ($m): void {
    $before = count(ask_lines($m));
    foreach (['an unknown session' => ['session' => 'claude-headless-nope'], 'a missing session' => [], 'an empty session' => ['session' => ''], 'a non-string session' => ['session' => ['x']]] as $label => $extra) {
        $reply = act(['action' => 'ask_context'] + $extra);
        assert_refused($reply, $label);
    }
    usleep(300000);
    assert_equal($before, count(ask_lines($m)), 'and nothing was sent for any of them');
});

test_exit();
