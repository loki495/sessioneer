<?php

declare(strict_types=1);

/**
 * MCP write tools, host half: the `mcp_write` action and HostAgent\Mcp\McpWriteService. Covers the
 * tool allowlist (and that `mcp_read` still refuses the write tools), the host's own argument
 * re-check, the client reduction, send_message as a stamped peer message through the existing
 * peer path (the exact `[sessioneer peer: MCP connector <client> · remote · -] <message>` line,
 * never a user-input send), answer_prompt delegating to SessionControl::answer() with every
 * existing refusal (unknown session, label mismatch, option not offered, stale request id, no
 * prompt waiting, wrong answers count), reply redaction, a thrown exception becoming a handled
 * refusal (rethrown in debug), and that a socket `launch_send` can never borrow the connector's
 * stamp through `external_sender`. A REAL ClaudeHeadlessManager drives the scripted
 * tests/fixtures/fake_claude_stream behind a recording proxy; the socket case runs agent.php
 * behind tests/lib/socket_harness.php. Never spawns the real `claude`, never billable.
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/lib/assert.php';
require_once __DIR__ . '/lib/claude_headless.php';

$root = sys_get_temp_dir() . '/sessioneer-test-mcp-write-service-' . getmypid();
@mkdir($root . '/home/.claude/projects', 0700, true);
@mkdir($root . '/work/project', 0700, true);

$realTmuxSocket = \HostAgent\Services\Config::tmux_socket();
$realSidecarDir = \HostAgent\Services\Config::sidecar_dir();

$isolated = [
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
    'SOCKET_CLIENT_FAIL_FAST_IF_ABSENT' => '1',
    'SESSIONEER_DEBUG' => '',
];
foreach ($isolated as $key => $value) {
    putenv("{$key}={$value}");
}

if (\HostAgent\Services\Config::tmux_socket() === $realTmuxSocket || \HostAgent\Services\Config::sidecar_dir() === $realSidecarDir) {
    fwrite(STDERR, "REFUSING TO RUN: configuration resolves to the real host.\n");
    exit(1);
}

@mkdir((string)getenv('SIDECAR_DIR'), 0700, true);
@mkdir((string)getenv('CACHE_DIR'), 0700, true);
@mkdir(dirname((string)getenv('TMUX_SOCKET')), 0700, true);
putenv('HOME_ROOT=' . $root . '/home');
putenv('CLAUDE_HEADLESS_SOCKET=' . $root . '/proxy.sock');

require_once dirname(__DIR__) . '/host-agent/lib/Sessions.php';

use HostAgent\Stores\SessionStatusStore;
use HostAgent\Stores\SidecarStore;

/** @var array<int, array{proc: resource, sock: string, log: string, fake: string}> $managers */
$managers = [];
/** @var array<int, string> $madeSessions */
$madeSessions = [];
/** @var array<int, resource> $procs */
$procs = [];

register_shutdown_function(static function () use (&$managers, &$madeSessions, &$procs, $root): void {
    foreach ($procs as $proc) {
        @proc_terminate($proc, SIGKILL);
        @proc_close($proc);
    }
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

$serviceClass = 'HostAgent\\Mcp\\McpWriteService';
$hasService = class_exists($serviceClass);

/** McpWriteService::handle(), or a marker reply when the class does not exist yet. @param array<string, mixed> $request @return array<string, mixed> */
function write_handle(array $request): array
{
    global $serviceClass, $hasService;
    if (!$hasService) {
        return ['_missing' => 'McpWriteService does not exist'];
    }

    return $serviceClass::handle($request);
}

/** @param array<string, mixed> $args @return array<string, mixed> */
function mcp_write(string $tool, array $args, mixed $client = 'abcd1234'): array
{
    $request = ['action' => 'mcp_write', 'tool' => $tool, 'args' => $args];
    if ($client !== null) {
        $request['client'] = $client;
    }

    return dispatch_action($request);
}

function stamp(string $client): string
{
    return "[sessioneer peer: MCP connector {$client} · remote · -]";
}

// ---- allowlist ------------------------------------------------------------------------------

echo "Allowlist\n";
assert_true($hasService, 'HostAgent\\Mcp\\McpWriteService exists');
assert_equal(['send_message', 'answer_prompt'], $hasService ? constant($serviceClass . '::TOOLS') : null, 'TOOLS is exactly send_message and answer_prompt');

$refusedTool = ['ok' => false, 'message' => 'Unknown or refused tool'];
foreach (['kill', 'list_sessions', 'get_session', 'digest', 'launch_send', 'launch_answer', 'launch', 'interrupt', 'archive', 'send_peer_message', '', 'SEND_MESSAGE', 'send_message ', '../send_message'] as $tool) {
    assert_equal($refusedTool, write_handle(['tool' => $tool, 'args' => ['target' => 'x', 'message' => 'y'], 'client' => 'abcd1234']), "McpWriteService refuses tool '{$tool}'");
}
assert_equal($refusedTool, write_handle(['args' => ['target' => 'x', 'message' => 'y']]), 'a request with no tool is refused');
assert_equal($refusedTool, write_handle(['tool' => ['send_message'], 'args' => []]), 'a non-string tool is refused');
foreach (['kill', 'list_sessions'] as $tool) {
    assert_equal($refusedTool, dispatch_action(['action' => 'mcp_write', 'tool' => $tool, 'args' => ['session' => 'x', 'target' => 'x'], 'client' => 'abcd1234']), "deny 12: the mcp_write action refuses '{$tool}'");
}
foreach (['send_message', 'answer_prompt'] as $tool) {
    $reply = dispatch_action(['action' => 'mcp_read', 'tool' => $tool, 'args' => ['target' => 'x', 'message' => 'y']]);
    assert_equal(false, $reply['ok'] ?? null, "deny 12: mcp_read still refuses '{$tool}'");
}

// ---- a thrown exception is a handled refusal (rethrown in debug) ----------------------------

echo "Exceptions\n";
$blocker = $root . '/not-a-dir';
file_put_contents($blocker, 'x');
$errorLog = $root . '/php-error.log';
$previousLog = ini_set('error_log', $errorLog);
foreach (['SIDECAR_DIR' => $blocker . '/sidecars', 'SESSIONS_SQLITE_FILE' => $blocker . '/sessions.sqlite', 'PUSH_SQLITE_FILE' => $blocker . '/push.sqlite'] as $key => $value) {
    putenv("{$key}={$value}");
}
$thrown = null;
try {
    $failed = write_handle(['tool' => 'answer_prompt', 'args' => ['target' => 'claude-headless-20260101-0000', 'option' => 1, 'expected_label' => 'Yes'], 'client' => 'abcd1234']);
} catch (\Throwable $e) {
    $thrown = $e;
    $failed = [];
}
assert_true($thrown === null, 'outside debug mode a thrown exception does not escape' . ($thrown !== null ? ' - got ' . $thrown::class : ''));
assert_equal(['ok' => false, 'message' => 'The write failed on the host'], $failed, 'it becomes the handled host failure reply');
$loggedError = (string)@file_get_contents($errorLog);
assert_true(trim($loggedError) !== '', 'and is error_logged');
assert_contains('PDOException', $loggedError, 'the log names the exception class');
assert_true(!str_contains($loggedError, $blocker) && !str_contains($loggedError, 'SQLSTATE'), 'the log carries no exception message text (no path, no SQLSTATE)');
putenv('SESSIONEER_DEBUG=1');
$thrownDebug = null;
try {
    write_handle(['tool' => 'answer_prompt', 'args' => ['target' => 'claude-headless-20260101-0000', 'option' => 1, 'expected_label' => 'Yes'], 'client' => 'abcd1234']);
} catch (\Throwable $e) {
    $thrownDebug = $e;
}
assert_true($hasService && $thrownDebug !== null, 'in debug mode the exception is rethrown');
putenv('SESSIONEER_DEBUG=');
foreach (['SIDECAR_DIR', 'SESSIONS_SQLITE_FILE', 'PUSH_SQLITE_FILE'] as $key) {
    putenv("{$key}={$isolated[$key]}");
}
ini_set('error_log', $previousLog === false ? '' : $previousLog);

// ---- the manager, the proxy and the agent socket --------------------------------------------

$m = start_manager($root, 'mgr', ['CLAUDE_HEADLESS_MAX_CHILDREN' => '10']);
$proxyLog = $root . '/proxy.log';
$proxy = proc_open(
    [PHP_BINARY, __DIR__ . '/fixtures/manager_recording_proxy.php', $root . '/proxy.sock', $m['sock'], $proxyLog],
    [0 => ['pipe', 'r'], 1 => ['file', $root . '/proxy.out', 'a'], 2 => ['file', $root . '/proxy.out', 'a']],
    $proxyPipes
);
if (!is_resource($proxy) || !wait_until(static fn (): bool => file_exists($root . '/proxy.sock'))) {
    fwrite(STDERR, "cannot start the recording proxy\n");
    exit(1);
}
$procs[] = $proxy;

$workdir = $root . '/work/project';
exec('git init -q -b main ' . escapeshellarg($workdir));

/** @return list<array<string, mixed>> */
function send_inputs(): array
{
    global $proxyLog;
    $params = [];
    foreach (@file($proxyLog, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        $request = json_decode($line, true);
        if (($request['method'] ?? '') === 'sessioneer/sendInput') {
            $params[] = (array)($request['params'] ?? []);
        }
    }

    return $params;
}

/** @param callable(): array<string, mixed> $fn @return array{0: array<string, mixed>, 1: list<array<string, mixed>>} */
function observe(callable $fn): array
{
    $before = count(send_inputs());
    $reply = $fn();

    return [$reply, array_slice(send_inputs(), $before)];
}

function mark(): int
{
    static $n = 300;

    return ++$n;
}

function token(): string
{
    static $n = 0;

    return 'mcpmsg:' . ++$n . ':';
}

function ready(bool $ok, string $what): void
{
    if (!$ok) {
        assert_true(false, "precondition: {$what}");
    }
}

function receiver(string $keyword): string
{
    global $m, $workdir, $madeSessions;
    $n = mark();
    $prompt = match ($keyword) {
        'HOLD' => 'HOLD',
        'PERMISSION' => 'PERMISSION please',
        'QUESTION' => 'QUESTION now',
        default => "warm up AFTER={$n}",
    };
    $reply = dispatch_action(['action' => 'launch', 'prompt' => $prompt, 'workdir' => $workdir]);
    $name = (string)($reply['name'] ?? '');
    if ($name !== '') {
        $madeSessions[] = $name;
    }
    ready(($reply['ok'] ?? false) === true, 'the launch succeeds - got ' . json_encode($reply));
    if ($keyword === 'HOLD') {
        ready((bool)wait_until(static fn (): bool => status_is($name, 'working')), 'the receiver is mid-turn');
    } elseif ($keyword === 'PERMISSION' || $keyword === 'QUESTION') {
        ready((bool)wait_until(static fn (): bool => status_is($name, 'blocked')), 'the receiver is blocked');
    } else {
        ready(manager_saw($m, $n), 'the idle receiver settled');
    }

    return $name;
}

function stop(string $name): void
{
    global $m;
    call($m, 'sessioneer/stop', ['session' => $name]);
}

// ---- host argument re-check -----------------------------------------------------------------

echo "Host argument re-check\n";
$idle = receiver('idle');
foreach ([
    'send_message: args not an object' => ['send_message', 'nope'],
    'send_message: no target' => ['send_message', ['message' => 'hi']],
    'send_message: empty target' => ['send_message', ['target' => '', 'message' => 'hi']],
    'send_message: integer target' => ['send_message', ['target' => 5, 'message' => 'hi']],
    'send_message: no message' => ['send_message', ['target' => $idle]],
    'send_message: empty message' => ['send_message', ['target' => $idle, 'message' => '']],
    'send_message: blank message' => ['send_message', ['target' => $idle, 'message' => " \n "]],
    'send_message: list message' => ['send_message', ['target' => $idle, 'message' => ['hi']]],
    'answer_prompt: no target' => ['answer_prompt', ['option' => 1, 'expected_label' => 'Yes']],
    'answer_prompt: neither option nor answers' => ['answer_prompt', ['target' => $idle]],
    'answer_prompt: option 0' => ['answer_prompt', ['target' => $idle, 'option' => 0, 'expected_label' => 'Yes']],
    'answer_prompt: string option' => ['answer_prompt', ['target' => $idle, 'option' => '1', 'expected_label' => 'Yes']],
    'answer_prompt: option without expected_label' => ['answer_prompt', ['target' => $idle, 'option' => 1]],
    'answer_prompt: integer expected_label' => ['answer_prompt', ['target' => $idle, 'option' => 1, 'expected_label' => 1]],
    'answer_prompt: empty answers' => ['answer_prompt', ['target' => $idle, 'answers' => []]],
    'answer_prompt: answers not a list' => ['answer_prompt', ['target' => $idle, 'answers' => ['a' => 1]]],
] as $label => [$tool, $args]) {
    [$reply, $sends] = observe(static fn (): array => dispatch_action(['action' => 'mcp_write', 'tool' => $tool, 'args' => $args, 'client' => 'abcd1234']));
    assert_true(($reply['ok'] ?? null) === false && is_string($reply['message'] ?? null) && $reply['message'] !== '', "{$label}: refused with a message" . (($reply['ok'] ?? null) === false ? '' : ' - got ' . json_encode($reply)));
    assert_equal([], $sends, "{$label}: nothing reaches the manager");
}
[$reply, $sends] = observe(static fn (): array => dispatch_action(['action' => 'mcp_write', 'tool' => 'send_message', 'client' => 'abcd1234']));
assert_true(($reply['ok'] ?? null) === false && is_string($reply['message'] ?? null), 'send_message with no args at all is refused with a message');
assert_equal([], $sends, 'and sends nothing');

// ---- send_message ---------------------------------------------------------------------------

echo "send_message: a stamped peer message, not user input\n";
$t = token();
$text = "{$t} please rebase on master";
[$reply, $sends] = observe(static fn (): array => mcp_write('send_message', ['target' => $idle, 'message' => $text]));
$content = stamp('abcd1234') . ' ' . $text;
assert_equal(true, $reply['ok'] ?? null, 'success 1: delivered' . (($reply['ok'] ?? false) === true ? '' : ' - got ' . json_encode($reply)));
assert_equal($idle, $reply['name'] ?? null, 'the reply names the session');
assert_equal(
    [canonical(['session' => $idle, 'content' => $content, 'await_hooks' => true, 'synthetic_if_busy' => true])],
    canonical($sends),
    'success 1: one sendInput through the peer path (synthetic_if_busy), with the exact MCP stamp'
);
assert_user_line($m, $t, false, $content, 'success 1: the idle receiver reads the stamped line');

$conversation = (string)(SidecarStore::read_sidecar($idle)['agent_session_id'] ?? '');
ready($conversation !== '', 'the receiver has a conversation id');
$t = token();
[$reply, $sends] = observe(static fn (): array => mcp_write('send_message', ['target' => $conversation, 'message' => "{$t} by id"]));
assert_equal(true, $reply['ok'] ?? null, 'a session is reached by conversation id');
assert_equal($idle, $sends[0]['session'] ?? null, 'the conversation id resolves to the session');
assert_equal(stamp('abcd1234') . " {$t} by id", $sends[0]['content'] ?? null, 'with the same stamp');

echo "send_message: client reduction\n";
foreach ([
    ['abcdefghijk', 'abcdefgh', 'longer than 8 chars is cut to 8'],
    ['ab!c d', 'abcd', 'characters outside [A-Za-z0-9_-] are removed'],
    ['ab!cd@ef#gh12', 'abcdefgh', 'filtered first, then cut to 8'],
    ['A_b-9', 'A_b-9', 'allowed characters are kept'],
    ['', 'unknown', 'empty becomes unknown'],
    ['!!! ', 'unknown', 'nothing left becomes unknown'],
    [null, 'unknown', 'a missing client becomes unknown'],
    [12345, 'unknown', 'a non-string client becomes unknown'],
] as [$client, $expected, $label]) {
    $t = token();
    [$reply, $sends] = observe(static fn (): array => mcp_write('send_message', ['target' => $idle, 'message' => "{$t} c"], $client));
    assert_equal(stamp($expected) . " {$t} c", $sends[0]['content'] ?? null, "client {$label}");
}

echo "send_message: a busy receiver gets it marked as a peer message\n";
$busy = receiver('HOLD');
$t = token();
[$reply, $sends] = observe(static fn (): array => mcp_write('send_message', ['target' => $busy, 'message' => "{$t} while busy"]));
assert_equal(true, $reply['ok'] ?? null, 'delivered to a busy receiver');
assert_user_line($m, $t, true, stamp('abcd1234') . " {$t} while busy", 'written as a synthetic peer line, never as user input');
stop($busy);

echo "send_message: refusals\n";
[$reply, $sends] = observe(static fn (): array => mcp_write('send_message', ['target' => 'nobody-here', 'message' => 'hi']));
assert_equal(['ok' => false, 'message' => "No tracked session found for 'nobody-here'"], $reply, 'deny 7: an unknown target is refused with the exact message');
assert_equal([], $sends, 'and nothing is sent');

$secretTarget = 'sk-ant-api03-' . bin2hex(random_bytes(16));
$reply = mcp_write('send_message', ['target' => $secretTarget, 'message' => 'hi']);
assert_equal(false, $reply['ok'] ?? null, 'an unknown secret-looking target is refused');
assert_true(!str_contains((string)json_encode($reply), $secretTarget), 'redaction: the reply never echoes the secret');

$secret = 'sk-ant-api03-' . bin2hex(random_bytes(16));
$t = token();
$reply = mcp_write('send_message', ['target' => $idle, 'message' => "{$t} key {$secret}"]);
assert_equal(true, $reply['ok'] ?? null, 'a secret-bearing message is delivered');
assert_true(!str_contains((string)json_encode($reply), $secret), 'redaction: the reply carries no secret');
[$reply, $sends] = observe(static fn (): array => mcp_write('send_message', ['target' => $idle . "\n", 'message' => 'newline target']));
assert_equal(false, $reply['ok'] ?? null, 'a target with a trailing newline does not resolve to the session');
assert_equal([], $sends, 'and nothing is sent');
stop($idle);

// ---- answer_prompt --------------------------------------------------------------------------

echo "answer_prompt: refusals against a fresh session_detail\n";
$blocked = receiver('PERMISSION');
$shown = dispatch_action(['action' => 'launch_show', 'target' => $blocked]);
$label = (string)($shown['prompt_options'][0]['label'] ?? '');
$requestId = (string)($shown['prompt_request_id'] ?? '');
ready($label !== '' && $requestId !== '', 'the blocked prompt shows its options and request id');

$proxyLinesBefore = count(@file($proxyLog, FILE_IGNORE_NEW_LINES) ?: []);
[$reply, $sends] = observe(static fn (): array => mcp_write('answer_prompt', ['target' => $blocked, 'option' => 1, 'expected_label' => 'Delete everything']));
assert_equal(false, $reply['ok'] ?? null, 'deny 9: a label mismatch is refused');
assert_contains("Option 1 is '", (string)($reply['message'] ?? ''), 'naming what option 1 is');
assert_contains("not 'Delete everything'", (string)($reply['message'] ?? ''), 'and what was expected');
$reply = mcp_write('answer_prompt', ['target' => $blocked, 'option' => 9, 'expected_label' => 'Yes']);
assert_equal(false, $reply['ok'] ?? null, 'deny 9: an option off the menu is refused');
assert_contains('not offered', (string)($reply['message'] ?? ''), 'as not offered');
$reply = mcp_write('answer_prompt', ['target' => $blocked, 'option' => 1, 'expected_label' => $label, 'expected_request_id' => 'not-the-prompt-you-read']);
assert_equal(false, $reply['ok'] ?? null, 'deny 8: a stale expected_request_id is refused');
assert_contains('The prompt is not the one you read', (string)($reply['message'] ?? ''), 'with the stale-prompt message');
$reply = mcp_write('answer_prompt', ['target' => 'nobody-here', 'option' => 1, 'expected_label' => 'Yes']);
assert_equal(false, $reply['ok'] ?? null, 'deny 7: an unknown session is refused');
assert_contains('No tracked session found', (string)($reply['message'] ?? ''), 'with the unknown-session message');
$reply = mcp_write('answer_prompt', ['target' => $blocked, 'option' => 1, 'expected_label' => 'Delete everything', 'from' => $blocked]);
assert_true(!str_contains((string)($reply['message'] ?? ''), 'outside any session'), 'a from key in args is never passed on as the caller');
assert_contains("not 'Delete everything'", (string)($reply['message'] ?? ''), 'the from key is dropped and the call reaches the normal label check');
assert_true(status_is($blocked, 'blocked'), 'none of the refusals answered the prompt');
$proxyAfterRefusals = array_slice(@file($proxyLog, FILE_IGNORE_NEW_LINES) ?: [], $proxyLinesBefore);
assert_equal([], array_values(array_filter($proxyAfterRefusals, static fn (string $line): bool => in_array(json_decode($line, true)['method'] ?? '', ['sessioneer/answerPrompt', 'sessioneer/sendInput', 'sessioneer/interrupt'], true))), 'no refused answer sent anything to the manager for the blocked session');

echo "answer_prompt: success\n";
$answered = mcp_write('answer_prompt', ['target' => $blocked, 'option' => 1, 'expected_label' => $label, 'expected_request_id' => $requestId]);
assert_equal(true, $answered['ok'] ?? null, 'success 2: option 1 with its exact label and request id is answered' . (($answered['ok'] ?? false) === true ? '' : ' - got ' . json_encode($answered)));
assert_equal($blocked, $answered['name'] ?? null, 'success 2: the reply names the session');
assert_equal('Answered', $answered['message'] ?? null, 'success 2: message Answered');
assert_true((bool)wait_until(static fn (): bool => has_result($m, 'tool Write answered: allow') && status_is($blocked, 'idle')), 'success 2: the session receives that option (allow) and finishes the turn');
$again = mcp_write('answer_prompt', ['target' => $blocked, 'option' => 1, 'expected_label' => $label]);
assert_equal(false, $again['ok'] ?? null, 'deny 10: a session with no waiting prompt is refused');
assert_contains('has no prompt waiting', (string)($again['message'] ?? ''), 'with the no-prompt message');
stop($blocked);

echo "answer_prompt: an option with free text\n";
$withText = receiver('PERMISSION');
$shownText = dispatch_action(['action' => 'launch_show', 'target' => $withText]);
$labelNo = (string)($shownText['prompt_options'][2]['label'] ?? '');
ready($labelNo !== '', 'the blocked prompt shows option 3');
$proxyAt = count(@file($proxyLog, FILE_IGNORE_NEW_LINES) ?: []);
$reply = mcp_write('answer_prompt', ['target' => $withText, 'option' => 3, 'expected_label' => 'Delete everything', 'text' => 'not that file']);
assert_equal(false, $reply['ok'] ?? null, 'option + wrong expected_label + text is refused');
$writes = array_filter(array_slice(@file($proxyLog, FILE_IGNORE_NEW_LINES) ?: [], $proxyAt), static fn (string $line): bool => in_array(json_decode($line, true)['method'] ?? '', ['sessioneer/answerPrompt', 'sessioneer/sendInput', 'sessioneer/interrupt'], true));
assert_equal([], array_values($writes), 'and nothing reaches the manager');
assert_true(status_is($withText, 'blocked'), 'the prompt is still pending');
$reply = mcp_write('answer_prompt', ['target' => $withText, 'option' => 3, 'expected_label' => $labelNo, 'text' => 'not that file']);
assert_equal(true, $reply['ok'] ?? null, 'option + correct expected_label + text is answered' . (($reply['ok'] ?? false) === true ? '' : ' - got ' . json_encode($reply)));
assert_equal('Answered', $reply['message'] ?? null, 'message Answered');
assert_true((bool)wait_until(static fn (): bool => has_result($m, 'tool Write answered: deny')), 'the session receives that option with its text (deny with feedback)');
wait_until(static fn (): bool => status_is($withText, 'idle'));
stop($withText);

echo "answer_prompt: a question prompt\n";
$question = receiver('QUESTION');
$wrongCount = mcp_write('answer_prompt', ['target' => $question, 'answers' => [1, 1]]);
assert_equal(false, $wrongCount['ok'] ?? null, 'the wrong number of answers is refused');
$answeredQ = mcp_write('answer_prompt', ['target' => $question, 'answers' => [2]]);
assert_equal(true, $answeredQ['ok'] ?? null, 'a question is answered with answers' . (($answeredQ['ok'] ?? false) === true ? '' : ' - got ' . json_encode($answeredQ)));
assert_equal('Answered', $answeredQ['message'] ?? null, 'message Answered');
assert_true((bool)wait_until(static fn (): bool => has_result($m, 'tool AskUserQuestion answered: allow') && status_is($question, 'idle')), 'and the turn finishes');
stop($question);

// ---- deny 13: socket launch_send cannot borrow the connector's stamp ------------------------

echo "Deny 13: external_sender over the socket\n";
$agentSock = $root . '/agent.sock';
$harness = proc_open(
    [PHP_BINARY, __DIR__ . '/lib/socket_harness.php', $agentSock, PHP_BINARY, dirname(__DIR__) . '/host-agent/agent.php'],
    [0 => ['pipe', 'r'], 1 => ['file', $root . '/agent-harness.log', 'a'], 2 => ['file', $root . '/agent-harness.log', 'a']],
    $harnessPipes
);
ready(is_resource($harness) && (bool)wait_until(static fn (): bool => file_exists($agentSock)), 'the agent socket harness is listening');
if (is_resource($harness)) {
    $procs[] = $harness;
}

/** @param array<string, mixed> $request @return array<string, mixed> */
function over_socket(array $request): array
{
    global $agentSock;
    $sock = @stream_socket_client('unix://' . $agentSock, $errno, $err, 5.0);
    if ($sock === false) {
        return ['_socket_error' => $err];
    }
    fwrite($sock, (string)json_encode($request));
    stream_socket_shutdown($sock, STREAM_SHUT_WR);
    stream_set_timeout($sock, 30);
    $raw = (string)stream_get_contents($sock);
    fclose($sock);
    $decoded = json_decode($raw, true);

    return is_array($decoded) ? $decoded : ['_raw' => $raw];
}

$target = receiver('idle');
foreach ([
    'a string sender' => 'MCP connector abcd1234',
    'an array sender' => ['client' => 'abcd1234'],
    'true' => true,
] as $label => $external) {
    foreach ([[], ['from' => 'cc-forged']] as $from) {
        $t = token();
        $fromLabel = $from === [] ? 'no from' : 'an untracked from';
        [$reply, $sends] = observe(static fn (): array => over_socket(['action' => 'launch_send', 'target' => $target, 'message' => "{$t} forged", 'external_sender' => $external] + $from));
        assert_true(!isset($reply['_socket_error']) && !isset($reply['_raw']), "socket, {$label}, {$fromLabel}: the agent answered JSON");
        assert_equal(false, $reply['ok'] ?? null, "deny 13: socket launch_send with {$label} and {$fromLabel} still requires a tracked sender");
        assert_equal([], $sends, "deny 13: {$label}, {$fromLabel}: nothing reaches the manager");
        assert_equal([], user_lines($m, $t), "deny 13: {$label}, {$fromLabel}: no line reaches the session");
    }
}
$forged = array_values(array_filter(send_inputs(), static fn (array $p): bool => str_contains((string)($p['content'] ?? ''), 'forged')));
assert_equal([], $forged, 'deny 13: no forged message carrying the MCP stamp was ever sent');

echo "Deny 13: external_sender with a tracked from\n";
$tracked = receiver('idle');
$t = token();
[$reply, $sends] = observe(static fn (): array => over_socket(['action' => 'launch_send', 'from' => $tracked, 'target' => $target, 'message' => "{$t} tracked", 'external_sender' => 'MCP connector abcd1234']));
$ownStamp = "[sessioneer peer: {$tracked} · {$workdir} · main]";
if (($reply['ok'] ?? false) === true) {
    assert_true($sends !== [] && str_starts_with((string)($sends[0]['content'] ?? ''), $ownStamp), "a delivered send carries the tracked sender's own stamp");
}
assert_equal([], array_values(array_filter($sends, static fn (array $p): bool => str_contains((string)($p['content'] ?? ''), 'MCP connector'))), 'a tracked from plus external_sender never produces the MCP connector stamp');
assert_equal([], array_values(array_filter(user_lines($m, $t), static fn (array $l): bool => str_contains((string)json_encode($l), 'MCP connector'))), 'and no such line reaches the session');
stop($tracked);
stop($target);

// ---- send_message to a tmux receiver --------------------------------------------------------

echo "send_message to a tmux Claude receiver\n";
$tmuxBefore = array_column(\HostAgent\Services\TmuxService::list_tracked_tmux_sessions(), 'name');
$pane = dispatch_action(['action' => 'create', 'agent' => 'claude', 'runtime' => 'tmux', 'workdir' => $workdir]);
$paneName = (string)(array_values(array_diff(array_column(\HostAgent\Services\TmuxService::list_tracked_tmux_sessions(), 'name'), $tmuxBefore))[0] ?? '');
if ($paneName !== '') {
    $madeSessions[] = $paneName;
}
ready(str_starts_with($paneName, 'cc-'), 'a tmux receiver exists - got ' . json_encode($pane));
$screen = static function () use ($paneName): string {
    $lines = [];
    exec('tmux -S ' . escapeshellarg((string)getenv('TMUX_SOCKET')) . ' capture-pane -p -J -t ' . escapeshellarg($paneName), $lines);

    return implode("\n", $lines);
};
$t = token();
[$reply, $sends] = observe(static fn (): array => mcp_write('send_message', ['target' => $paneName, 'message' => "{$t} to the pane"]));
assert_equal(true, $reply['ok'] ?? null, 'a tmux receiver is reached' . (($reply['ok'] ?? false) === true ? '' : ' - got ' . json_encode($reply)));
assert_true((bool)wait_until(static fn (): bool => str_contains($screen(), stamp('abcd1234') . " {$t} to the pane")), 'the pane receives the MCP stamp and the message');
assert_equal([], $sends, 'without asking the headless manager');

test_exit();
