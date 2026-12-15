<?php

declare(strict_types=1);

// Runs the REAL host-agent/codex_bridge.php against a fake Codex app-server
// daemon (this process: a unix socket speaking server-side WebSocket) with
// temp sockets and a temp SQLite file. No real Codex, no paid calls. Covers:
// loaded-thread resume, a refused resume retried, a prompt held and answered
// with the request's own id, a prompt surviving an unrelated status event,
// serverRequest/resolved clearing it, a waiting flag without a request showing
// the observe-only notice until the reviewer finishes, idle dropping a prompt,
// and the private app-server fallback when the daemon socket is absent. MCP
// elicitations and unanswerable server requests are covered too: a form or url
// elicitation held and answered, an unsupported one declined at once, an
// unknown method or a prompt without a thread answered with a JSON-RPC error,
// notifications never replied to, and an interrupt cancelling a pending
// elicitation first.

require __DIR__ . '/lib/assert.php';
require dirname(__DIR__) . '/vendor/autoload.php';

use HostAgent\Services\CodexWebSocketFrames;
use HostAgent\Stores\SessionStatusStore;
use HostAgent\Stores\SessionStateStore;
use HostAgent\Stores\SqliteDb;

$dir = sys_get_temp_dir() . '/sessioneer-test-codex-bridge-' . bin2hex(random_bytes(4));
mkdir($dir, 0700, true);
$statusDb = $dir . '/status.sqlite';
putenv("SESSIONS_SQLITE_FILE={$statusDb}");
SqliteDb::reset_connections_for_tests();

/** @var resource[] $bridges */
$bridges = [];

/** @param array<string,string> $extraEnv @return array{0:resource,1:string} process and its bridge socket path */
function start_bridge(string $dir, string $name, array $extraEnv): array
{
    global $bridges;
    $socket = "{$dir}/{$name}.sock";
    $env = array_merge(getenv(), [
        'CODEX_BRIDGE_SOCKET' => $socket,
        'SESSIONS_SQLITE_FILE' => $dir . '/status.sqlite',
        'HOME_ROOT' => $dir . '/home',
        'SESSIONEER_SELF' => '',
    ], $extraEnv);
    $process = proc_open(['php', dirname(__DIR__) . '/host-agent/codex_bridge.php'], [
        0 => ['file', '/dev/null', 'r'],
        1 => ['file', "{$dir}/{$name}.out", 'w'],
        2 => ['file', "{$dir}/{$name}.err", 'w'],
    ], $pipes, null, $env);
    $bridges[] = $process;
    return [$process, $socket];
}

function wait_until(callable $check, float $seconds = 6.0): bool
{
    $end = microtime(true) + $seconds;
    while (microtime(true) < $end) {
        if ($check()) return true;
        usleep(50000);
    }
    return $check();
}

/** One request/response over the bridge's own socket, as the host agent does. */
function ask_bridge(string $socketPath, string $method, array $params): ?array
{
    $client = @stream_socket_client('unix://' . $socketPath, $errno, $error, 2);
    if ($client === false) return null;
    fwrite($client, json_encode(['method' => $method, 'params' => $params]) . "\n");
    stream_set_timeout($client, 3);
    $line = fgets($client);
    fclose($client);
    $decoded = $line === false ? null : json_decode($line, true);
    return is_array($decoded) ? $decoded : null;
}

/** The fake daemon side of one accepted connection. */
final class FakeDaemonConnection
{
    private CodexWebSocketFrames $frames;
    /** @var array<int,array<string,mixed>> */
    private array $queue = [];
    /** Every message received, in arrival order. @var array<int,array<string,mixed>> */
    private array $log = [];

    /** @param resource $stream */
    public function __construct(private $stream)
    {
        $this->frames = new CodexWebSocketFrames();
    }

    /** @param array<string,mixed> $message */
    public function send(array $message): void
    {
        $payload = (string)json_encode($message);
        $length = strlen($payload);
        $header = chr(0x81) . ($length < 126 ? chr($length) : chr(126) . pack('n', $length));
        fwrite($this->stream, $header . $payload);
    }

    /** Arrival index of the first received message matching $match, or null. */
    public function position(callable $match): ?int
    {
        foreach ($this->log as $index => $message) {
            if ($match($message)) return $index;
        }
        return null;
    }

    /** Next message matching $match from the bridge, or null on timeout. @return array<string,mixed>|null */
    public function expect(callable $match, float $seconds = 6.0): ?array
    {
        $end = microtime(true) + $seconds;
        while (microtime(true) < $end) {
            foreach ($this->queue as $index => $message) {
                if ($match($message)) {
                    array_splice($this->queue, $index, 1);
                    return $message;
                }
            }
            $read = [$this->stream];
            $write = $except = [];
            if (stream_select($read, $write, $except, 0, 100000) > 0) {
                $chunk = fread($this->stream, 65536);
                if ($chunk === '' || $chunk === false) return null;
                foreach ($this->frames->feed($chunk)['messages'] as $text) {
                    $decoded = json_decode($text, true);
                    if (is_array($decoded)) {
                        $this->queue[] = $decoded;
                        $this->log[] = $decoded;
                    }
                }
            }
        }
        return null;
    }
}

/** Matches the bridge's reply (result or error) to the server request with this id. */
function reply_to(int $id): callable
{
    return static fn(array $m): bool => ($m['id'] ?? null) === $id && !isset($m['method']) && (array_key_exists('result', $m) || array_key_exists('error', $m));
}

/** The bridge's pending prompt for a thread, or null when it holds none. @return array<string,mixed>|null */
function pending_prompt(string $bridgeSocket, string $threadId): ?array
{
    $reply = ask_bridge($bridgeSocket, 'sessioneer/pendingPrompt', ['threadId' => $threadId]);
    return is_array($reply['prompt'] ?? null) ? $reply['prompt'] : null;
}

/** @return array<string,mixed>|null the blocked state in the status store */
function blocked_of(string $threadId): ?array
{
    $status = SessionStatusStore::read_status($threadId);
    return is_array($status['blocked'] ?? null) ? $status['blocked'] : null;
}

function method_is(string $method): callable
{
    return static fn(array $m): bool => ($m['method'] ?? null) === $method;
}

function resume_of(string $threadId): callable
{
    return static fn(array $m): bool => ($m['method'] ?? null) === 'thread/resume' && ($m['params']['threadId'] ?? null) === $threadId;
}

try {
    // --- Daemon mode ---
    $daemonPath = "{$dir}/daemon.sock";
    $server = stream_socket_server('unix://' . $daemonPath, $errno, $error);
    assert_true($server !== false, 'fake daemon socket binds');
    [$bridge, $bridgeSocket] = start_bridge($dir, 'daemon', ['CODEX_DAEMON_SOCKET' => $daemonPath, 'CODEX_BIN' => '/bin/false']);

    $read = [$server];
    $write = $except = [];
    $accepted = stream_select($read, $write, $except, 8) > 0 ? stream_socket_accept($server, 1) : false;
    assert_true($accepted !== false, 'the bridge connects to the daemon socket');
    $request = '';
    while (!str_contains($request, "\r\n\r\n")) {
        $chunk = fread($accepted, 1);
        if ($chunk === false || $chunk === '') break;
        $request .= $chunk;
    }
    assert_contains('Upgrade: websocket', $request, 'the bridge opens with a WebSocket upgrade');
    fwrite($accepted, "HTTP/1.1 101 Switching Protocols\r\nconnection: Upgrade\r\nupgrade: websocket\r\n\r\n");
    $daemon = new FakeDaemonConnection($accepted);

    $init = $daemon->expect(method_is('initialize'));
    assert_equal(1, $init['id'] ?? null, 'the bridge initializes the connection');
    assert_equal(true, $init['params']['capabilities']['experimentalApi'] ?? null, 'it opts into the experimental API, which thread/settings/update needs');
    $daemon->send(['id' => 1, 'result' => ['userAgent' => 'fake']]);
    assert_true($daemon->expect(method_is('initialized')) !== null, 'it then sends initialized');

    // Threads already loaded in the daemon are resumed.
    $list = $daemon->expect(method_is('thread/loaded/list'));
    assert_true($list !== null, 'it asks which threads are loaded');
    $daemon->send(['id' => $list['id'] ?? 0, 'result' => ['data' => ['thread-loaded']]]);
    $resume = $daemon->expect(resume_of('thread-loaded'));
    assert_true($resume !== null, 'a thread the daemon already has loaded is resumed');
    assert_equal(true, $resume['params']['excludeTurns'] ?? null, 'resume skips the full turn history');
    $daemon->send(['id' => $resume['id'], 'result' => ['thread' => ['id' => 'thread-loaded', 'status' => ['type' => 'idle']]]]);

    assert_true(wait_until(static fn(): bool => file_exists($bridgeSocket)), 'the bridge serves its own socket');

    // A thread another client starts: the first resume is refused (no rollout yet), then retried.
    $T = 'thread-phone';
    $daemon->send(['method' => 'thread/started', 'params' => ['thread' => ['id' => $T]]]);
    $first = $daemon->expect(resume_of($T));
    assert_true($first !== null, 'thread/started (nested thread id) triggers a resume');
    $daemon->send(['id' => $first['id'], 'error' => ['code' => -32600, 'message' => "no rollout found for thread id {$T}"]]);
    $second = $daemon->expect(resume_of($T), 5.0);
    assert_true($second !== null, 'a refused resume is retried');
    $daemon->send(['id' => $second['id'], 'result' => ['thread' => ['id' => $T, 'status' => ['type' => 'active']]]]);
    // Attached now: more status events must not trigger another resume.
    $daemon->send(['method' => 'thread/status/changed', 'params' => ['threadId' => $T, 'status' => ['type' => 'active', 'activeFlags' => []]]]);
    assert_equal(null, $daemon->expect(resume_of($T), 1.5), 'an attached thread is not resumed again');

    // A real approval request becomes an answerable prompt, keyed by the request's own id.
    $daemon->send(['id' => 77, 'method' => 'item/commandExecution/requestApproval', 'params' => ['threadId' => $T, 'itemId' => 'item-1', 'command' => 'touch x']]);
    $held = wait_until(static fn(): bool => (pending_prompt($bridgeSocket, $T)['tool_name'] ?? null) === 'permission');
    assert_true($held, 'the approval is held as a permission prompt');
    assert_equal('blocked', SessionStatusStore::read_status($T)['status'] ?? null, 'the session is shown blocked');
    assert_equal('Allow Codex to run this command?', SessionStatusStore::read_status($T)['blocked']['question'] ?? null, 'with the real, answerable prompt');

    // An unrelated status event must not erase it.
    $daemon->send(['method' => 'thread/status/changed', 'params' => ['threadId' => $T, 'status' => ['type' => 'active', 'activeFlags' => []]]]);
    usleep(400000);
    assert_equal('permission', pending_prompt($bridgeSocket, $T)['tool_name'] ?? null, 'an unrelated active status event keeps the prompt');
    assert_equal('blocked', SessionStatusStore::read_status($T)['status'] ?? null, 'and the session stays blocked');

    // The phone (or anything else) answered: only that request goes away.
    $daemon->send(['method' => 'serverRequest/resolved', 'params' => ['threadId' => $T, 'requestId' => 76]]);
    usleep(400000);
    assert_equal('permission', pending_prompt($bridgeSocket, $T)['tool_name'] ?? null, 'a resolved notice for another request leaves the prompt');
    $daemon->send(['method' => 'serverRequest/resolved', 'params' => ['threadId' => $T, 'requestId' => 77]]);
    assert_true(wait_until(static fn(): bool => pending_prompt($bridgeSocket, $T) === null), 'its own resolved notice clears the prompt');
    assert_equal('working', SessionStatusStore::read_status($T)['status'] ?? null, 'and the session returns to working');
    assert_equal(null, blocked_of($T), 'with no blocked state');

    // Answering from Sessioneer replies to the daemon with the request's own id.
    $daemon->send(['id' => 78, 'method' => 'item/commandExecution/requestApproval', 'params' => ['threadId' => $T, 'itemId' => 'item-2', 'command' => 'rm x']]);
    assert_true(wait_until(static fn(): bool => pending_prompt($bridgeSocket, $T) !== null), 'a second request is held');
    assert_equal('78', pending_prompt($bridgeSocket, $T)['request_id'] ?? null, 'the held prompt carries its request id');
    $stale = ask_bridge($bridgeSocket, 'sessioneer/answerPrompt', ['threadId' => $T, 'answers' => ['option' => 3, 'expected_request_id' => '77']]);
    assert_equal(false, $stale['ok'] ?? null, 'an answer bound to another request id is rejected');
    assert_equal('78', pending_prompt($bridgeSocket, $T)['request_id'] ?? null, 'and the prompt is still pending');
    $answer = ask_bridge($bridgeSocket, 'sessioneer/answerPrompt', ['threadId' => $T, 'answers' => ['option' => 3]]);
    assert_equal(true, $answer['ok'] ?? null, 'the answer is accepted');
    $reply = $daemon->expect(static fn(array $m): bool => ($m['id'] ?? null) === 78 && !isset($m['method']));
    assert_equal(['decision' => 'decline'], $reply['result'] ?? null, 'the daemon receives the decision under the request id');
    $rejected = ask_bridge($bridgeSocket, 'sessioneer/answerPrompt', ['threadId' => $T, 'answers' => ['option' => 3]]);
    assert_equal(false, $rejected['ok'] ?? null, 'answering again is rejected (no prompt pending)');

    // A waiting flag with no request this connection can answer: observe-only notice, until the reviewer finishes.
    $daemon->send(['method' => 'thread/status/changed', 'params' => ['threadId' => $T, 'status' => ['type' => 'active', 'activeFlags' => ['waitingOnApproval']]]]);
    assert_true(wait_until(static fn(): bool => (SessionStatusStore::read_status($T)['blocked']['external'] ?? false) === true), 'a waiting flag without a request shows the observe-only notice');
    assert_equal('blocked', SessionStatusStore::read_status($T)['status'] ?? null, 'and marks the session blocked');
    assert_equal('Approval required in Codex Remote.', SessionStatusStore::read_status($T)['blocked']['question'] ?? null, 'saying where to answer');
    $daemon->send(['method' => 'item/autoApprovalReview/completed', 'params' => ['threadId' => $T, 'reviewId' => 'r1']]);
    assert_true(wait_until(static fn(): bool => (SessionStatusStore::read_status($T)['status'] ?? null) === 'working'), 'a reviewer-settled approval clears the notice');
    assert_equal(null, blocked_of($T), 'leaving nothing blocked');

    // The reviewer completing must not clear a real prompt.
    $daemon->send(['id' => 79, 'method' => 'item/commandExecution/requestApproval', 'params' => ['threadId' => $T, 'itemId' => 'item-3', 'command' => 'ls']]);
    assert_true(wait_until(static fn(): bool => pending_prompt($bridgeSocket, $T) !== null), 'a third request is held');
    $daemon->send(['method' => 'item/autoApprovalReview/completed', 'params' => ['threadId' => $T, 'reviewId' => 'r2']]);
    usleep(400000);
    assert_equal('permission', pending_prompt($bridgeSocket, $T)['tool_name'] ?? null, 'a review completing leaves a real prompt alone');

    // The thread going idle drops whatever was pending.
    $daemon->send(['method' => 'thread/status/changed', 'params' => ['threadId' => $T, 'status' => ['type' => 'idle']]]);
    assert_true(wait_until(static fn(): bool => pending_prompt($bridgeSocket, $T) === null), 'an idle thread has no pending prompt');
    assert_equal('idle', SessionStatusStore::read_status($T)['status'] ?? null, 'and reads idle');

    // --- MCP elicitations and server requests the bridge cannot answer ---
    $E = 'thread-elicit';
    $elicit = 'mcpServer/elicitation/request';
    $bridgeErr = static fn(): string => (string)@file_get_contents("{$dir}/daemon.err");
    $daemon->send(['method' => 'turn/started', 'params' => ['threadId' => $E, 'turn' => ['id' => 'turn-1']]]);
    assert_true(wait_until(static fn(): bool => (SessionStatusStore::read_status($E)['status'] ?? null) === 'working'), 'a turn starts on the elicitation thread');

    // A form elicitation is held as a question prompt and answered with accept plus content.
    $formParams = ['threadId' => $E, 'serverName' => 'docs', 'mode' => 'form', 'message' => 'Deploy where?', 'requestedSchema' => [
        'type' => 'object',
        'properties' => ['env' => ['type' => 'string', 'enum' => ['stage', 'prod']], 'count' => ['type' => 'integer', 'minimum' => 1]],
        'required' => ['env'],
    ]];
    $daemon->send(['id' => 100, 'method' => $elicit, 'params' => $formParams]);
    assert_true(wait_until(static fn(): bool => (pending_prompt($bridgeSocket, $E)['tool_name'] ?? null) === 'question'), 'a form elicitation is held as a question prompt');
    assert_equal('100', pending_prompt($bridgeSocket, $E)['request_id'] ?? null, 'the held elicitation carries the request id');
    assert_equal(true, pending_prompt($bridgeSocket, $E)['multi_question'] ?? null, 'a two-property form is multi_question');
    assert_equal('blocked', SessionStatusStore::read_status($E)['status'] ?? null, 'the session shows blocked on an elicitation');
    assert_equal('Deploy where?', SessionStatusStore::read_status($E)['blocked']['question'] ?? null, 'with the elicitation message');
    $stale = ask_bridge($bridgeSocket, 'sessioneer/answerPrompt', ['threadId' => $E, 'answers' => ['answers' => [2], 'expected_request_id' => '99']]);
    assert_equal(false, $stale['ok'] ?? null, 'an elicitation answer bound to another request id is rejected');
    assert_equal('100', pending_prompt($bridgeSocket, $E)['request_id'] ?? null, 'and the elicitation is still pending');
    $invalid = ask_bridge($bridgeSocket, 'sessioneer/answerPrompt', ['threadId' => $E, 'answers' => ['answers' => [3]]]);
    assert_equal(false, $invalid['ok'] ?? null, 'an answer that violates the schema (ordinal out of range) is rejected');
    $incomplete = ask_bridge($bridgeSocket, 'sessioneer/answerPrompt', ['threadId' => $E, 'answers' => ['answers' => [null, ['text' => '2']]]]);
    assert_equal(false, $incomplete['ok'] ?? null, 'an answer missing a required property is rejected');
    assert_equal('100', pending_prompt($bridgeSocket, $E)['request_id'] ?? null, 'a rejected answer leaves the elicitation pending');
    assert_equal(null, $daemon->expect(reply_to(100), 0.8), 'nothing was sent to the daemon for a rejected answer');
    $validAnswer = ask_bridge($bridgeSocket, 'sessioneer/answerPrompt', ['threadId' => $E, 'answers' => ['answers' => [2, ['text' => '5']], 'expected_request_id' => '100']]);
    assert_equal(true, $validAnswer['ok'] ?? null, 'a valid elicitation answer is accepted');
    $acceptReply = $daemon->expect(reply_to(100));
    assert_equal(['action' => 'accept', 'content' => ['env' => 'prod', 'count' => 5]], $acceptReply['result'] ?? null, 'the daemon receives accept with the content under the request id');
    assert_equal(null, pending_prompt($bridgeSocket, $E), 'the answered elicitation is no longer pending');
    assert_equal('working', SessionStatusStore::read_status($E)['status'] ?? null, 'and the session returns to working');

    // A url elicitation is held as a permission prompt; accept sends an empty content object.
    $daemon->send(['id' => 102, 'method' => $elicit, 'params' => ['threadId' => $E, 'serverName' => 'docs', 'mode' => 'url', 'message' => 'Sign in', 'url' => 'https://example.com/auth', 'elicitationId' => 'e1']]);
    assert_true(wait_until(static fn(): bool => (pending_prompt($bridgeSocket, $E)['tool_name'] ?? null) === 'permission'), 'a url elicitation is held as a permission prompt');
    assert_equal('docs: https://example.com/auth', pending_prompt($bridgeSocket, $E)['context'] ?? null, 'showing the server and the url');
    assert_equal(true, (ask_bridge($bridgeSocket, 'sessioneer/answerPrompt', ['threadId' => $E, 'answers' => ['option' => 1]])['ok'] ?? null), 'accepting a url elicitation succeeds');
    $urlReply = $daemon->expect(reply_to(102));
    assert_equal('accept', $urlReply['result']['action'] ?? null, 'the daemon receives accept for the url elicitation');
    assert_equal([], (array)($urlReply['result']['content'] ?? ['missing']), 'with empty content');

    // Decline and cancel go back as such.
    $daemon->send(['id' => 103, 'method' => $elicit, 'params' => ['threadId' => $E, 'serverName' => 'docs', 'mode' => 'form', 'message' => 'Continue?', 'requestedSchema' => ['type' => 'object', 'properties' => []]]]);
    assert_true(wait_until(static fn(): bool => (pending_prompt($bridgeSocket, $E)['tool_name'] ?? null) === 'permission'), 'an empty form elicitation is held as a permission prompt');
    ask_bridge($bridgeSocket, 'sessioneer/answerPrompt', ['threadId' => $E, 'answers' => ['option' => 2]]);
    assert_equal(['action' => 'decline'], $daemon->expect(reply_to(103))['result'] ?? null, 'declining sends action decline');

    // serverRequest/resolved clears a held elicitation like any other prompt.
    $daemon->send(['id' => 104, 'method' => $elicit, 'params' => ['threadId' => $E, 'serverName' => 'docs', 'mode' => 'url', 'message' => 'Sign in', 'url' => 'https://example.com/a', 'elicitationId' => 'e2']]);
    assert_true(wait_until(static fn(): bool => pending_prompt($bridgeSocket, $E) !== null), 'another elicitation is held');
    $daemon->send(['method' => 'serverRequest/resolved', 'params' => ['threadId' => $E, 'requestId' => 104]]);
    assert_true(wait_until(static fn(): bool => pending_prompt($bridgeSocket, $E) === null), 'serverRequest/resolved clears the elicitation');
    assert_equal('working', SessionStatusStore::read_status($E)['status'] ?? null, 'and the session returns to working');
    assert_equal(null, blocked_of($E), 'with no blocked state');

    // An elicitation the dashboard cannot render is declined at once and never held.
    $daemon->send(['id' => 105, 'method' => $elicit, 'params' => ['threadId' => $E, 'serverName' => 'srv-oai', 'mode' => 'openai/form', 'message' => 'Fill in', 'requestedSchema' => []]]);
    assert_equal(['action' => 'decline'], $daemon->expect(reply_to(105))['result'] ?? null, 'an unsupported-mode elicitation is declined immediately');
    assert_equal(null, pending_prompt($bridgeSocket, $E), 'and never held as a prompt');
    assert_equal(null, blocked_of($E), 'the session is not marked blocked');
    assert_true(wait_until(static fn(): bool => str_contains((string)(SessionStatusStore::read_status($E)['last_turn_error'] ?? ''), 'srv-oai')), 'the note naming the MCP server is recorded as last_turn_error');
    assert_contains($elicit, (string)(SessionStatusStore::read_status($E)['last_turn_error'] ?? ''), 'the recorded note names the method');
    assert_true(wait_until(static fn(): bool => str_contains($bridgeErr(), 'srv-oai')), 'and the bridge writes the note to stderr');

    $daemon->send(['id' => 106, 'method' => $elicit, 'params' => ['threadId' => $E, 'serverName' => 'srv-shape', 'mode' => 'form', 'message' => 'Fill in', 'requestedSchema' => ['type' => 'object', 'properties' => ['nested' => ['type' => 'object', 'properties' => []]]]]]);
    assert_equal(['action' => 'decline'], $daemon->expect(reply_to(106))['result'] ?? null, 'a form with an unsupported property shape is declined immediately');
    assert_equal(null, pending_prompt($bridgeSocket, $E), 'and never held');

    // An unknown method gets a JSON-RPC error, with the note recorded.
    $daemon->send(['id' => 107, 'method' => 'item/tool/call', 'params' => ['threadId' => $E, 'tool' => 'x']]);
    $unknown = $daemon->expect(reply_to(107));
    assert_equal(-32601, $unknown['error']['code'] ?? null, 'an unknown server request is answered with -32601');
    assert_contains('item/tool/call', (string)($unknown['error']['message'] ?? ''), 'the error message names the method');
    assert_true(!array_key_exists('result', $unknown ?? []), 'and carries no result');
    assert_equal(null, pending_prompt($bridgeSocket, $E), 'an unknown method is never held as a prompt');
    assert_true(wait_until(static fn(): bool => str_contains((string)(SessionStatusStore::read_status($E)['last_turn_error'] ?? ''), 'item/tool/call')), 'the unknown-method note is recorded as last_turn_error');
    assert_true(wait_until(static fn(): bool => str_contains($bridgeErr(), 'item/tool/call')), 'and written to stderr');

    // Without a thread: an unknown method still gets its error; a prompt-class one gets -32602.
    $daemon->send(['id' => 108, 'method' => 'attestation/generate', 'params' => []]);
    $noThreadUnknown = $daemon->expect(reply_to(108));
    assert_equal(-32601, $noThreadUnknown['error']['code'] ?? null, 'an unknown method with no thread is still answered with -32601');
    assert_true(wait_until(static fn(): bool => str_contains($bridgeErr(), 'attestation/generate')), 'and its note reaches stderr');
    $daemon->send(['id' => 109, 'method' => 'item/commandExecution/requestApproval', 'params' => ['itemId' => 'item-x', 'command' => 'ls']]);
    $noThread = $daemon->expect(reply_to(109));
    assert_equal(-32602, $noThread['error']['code'] ?? null, 'a prompt-class request without a thread is answered with -32602');
    assert_contains('no thread', (string)($noThread['error']['message'] ?? ''), 'saying there is no thread');
    $daemon->send(['id' => 110, 'method' => $elicit, 'params' => ['serverName' => 'docs', 'mode' => 'url', 'message' => 'Sign in', 'url' => 'https://example.com/a']]);
    assert_equal(-32602, $daemon->expect(reply_to(110))['error']['code'] ?? null, 'a holdable elicitation without a thread is answered with -32602');
    $daemon->send(['id' => 111, 'method' => $elicit, 'params' => ['serverName' => 'docs', 'mode' => 'openai/form', 'message' => 'Fill in']]);
    assert_equal(['action' => 'decline'], $daemon->expect(reply_to(111))['result'] ?? null, 'an unsupported elicitation without a thread is still declined');

    // A notification (no id) is never replied to, whatever its method.
    $isAnyReply = static fn(array $m): bool => !isset($m['method']) && (array_key_exists('result', $m) || array_key_exists('error', $m));
    $daemon->send(['method' => 'item/tool/call', 'params' => ['threadId' => $E]]);
    $daemon->send(['method' => $elicit, 'params' => ['threadId' => $E, 'serverName' => 'docs', 'mode' => 'openai/form', 'message' => 'Fill in']]);
    $daemon->send(['method' => 'item/commandExecution/requestApproval', 'params' => ['threadId' => $E, 'itemId' => 'item-n', 'command' => 'ls']]);
    assert_equal(null, $daemon->expect($isAnyReply, 1.5), 'notifications without an id get no reply');
    assert_equal(null, pending_prompt($bridgeSocket, $E), 'and a prompt-class notification is not held');

    // Interrupt answers a pending elicitation with cancel first, then interrupts the turn.
    $daemon->send(['method' => 'turn/started', 'params' => ['threadId' => $E, 'turn' => ['id' => 'turn-2']]]);
    $daemon->send(['id' => 120, 'method' => $elicit, 'params' => ['threadId' => $E, 'serverName' => 'docs', 'mode' => 'url', 'message' => 'Sign in', 'url' => 'https://example.com/a', 'elicitationId' => 'e3']]);
    assert_true(wait_until(static fn(): bool => pending_prompt($bridgeSocket, $E) !== null), 'an elicitation is pending before the interrupt');
    $interruptClient = stream_socket_client('unix://' . $bridgeSocket, $errno, $error, 2);
    assert_true($interruptClient !== false, 'an interrupt client connects');
    fwrite($interruptClient, json_encode(['method' => 'sessioneer/interrupt', 'params' => ['threadId' => $E]]) . "\n");
    stream_set_timeout($interruptClient, 4);
    $cancelReply = $daemon->expect(reply_to(120));
    assert_equal(['action' => 'cancel'], $cancelReply['result'] ?? null, 'the interrupt cancels the pending elicitation');
    $turnInterrupt = $daemon->expect(method_is('turn/interrupt'));
    assert_equal('turn-2', $turnInterrupt['params']['turnId'] ?? null, 'then interrupts the turn as before');
    assert_equal($E, $turnInterrupt['params']['threadId'] ?? null, 'on the same thread');
    $cancelAt = $daemon->position(reply_to(120));
    $interruptAt = $daemon->position(method_is('turn/interrupt'));
    assert_true($cancelAt !== null && $interruptAt !== null && $cancelAt < $interruptAt, 'the cancel is written before turn/interrupt');
    assert_equal(null, pending_prompt($bridgeSocket, $E), 'the elicitation is cleared');
    $daemon->send(['id' => $turnInterrupt['id'] ?? 0, 'result' => (object)[]]);
    $interruptLine = fgets($interruptClient);
    assert_true($interruptLine !== false, 'the interrupt caller gets its reply once the daemon answers');
    fclose($interruptClient);

    // Other pending prompt kinds are left alone by an interrupt.
    $daemon->send(['id' => 121, 'method' => 'item/commandExecution/requestApproval', 'params' => ['threadId' => $E, 'itemId' => 'item-i', 'command' => 'ls']]);
    assert_true(wait_until(static fn(): bool => (pending_prompt($bridgeSocket, $E)['tool_name'] ?? null) === 'permission'), 'an approval is pending before the second interrupt');
    $interruptClient = stream_socket_client('unix://' . $bridgeSocket, $errno, $error, 2);
    fwrite($interruptClient, json_encode(['method' => 'sessioneer/interrupt', 'params' => ['threadId' => $E]]) . "\n");
    stream_set_timeout($interruptClient, 4);
    $secondInterrupt = $daemon->expect(method_is('turn/interrupt'));
    assert_true($secondInterrupt !== null, 'the interrupt still reaches the daemon');
    assert_equal(null, $daemon->expect(reply_to(121), 1.0), 'an approval prompt is not answered by the interrupt');
    assert_equal('permission', pending_prompt($bridgeSocket, $E)['tool_name'] ?? null, 'and stays pending');
    $daemon->send(['id' => $secondInterrupt['id'] ?? 0, 'result' => (object)[]]);
    fclose($interruptClient);

    // The bridge receives notifications without hooks; the rollout is the source of asks.
    $rolloutDir = $dir . '/home/.codex/sessions/2026/12/14';
    mkdir($rolloutDir, 0700, true);
    $rollout = static function (string $thread, string $contents) use ($rolloutDir): void {
        file_put_contents($rolloutDir . '/rollout-2026-12-14T00-00-00-' . $thread . '.jsonl', $contents);
    };
    $line = static fn(string $text): string => json_encode([
        'timestamp' => '2026-12-14T00:00:00Z', 'type' => 'response_item',
        'payload' => ['type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => $text]]],
    ]) . "\n";
    $sync = static function () use ($daemon): void {
        static $id = 500;
        $id++;
        $daemon->send(['id' => $id, 'method' => 'unknown/sync', 'params' => []]);
        assert_equal(-32601, $daemon->expect(reply_to($id), 1.0)['error']['code'] ?? null, 'the daemon processed preceding notifications');
    };
    $recordThread = 'thread-record';
    $finalText = "[work 42 | Bridge goal | feature]\nDecided by default: use SQLite\nNow: reviewing\nWaiting on Andres: approval.";
    $rollout($recordThread, $line('[ask db | Which database? | SQLite;Postgres]'));
    $item = ['id' => 'message-final', 'type' => 'agentMessage', 'text' => $finalText];
    $daemon->send(['method' => 'item/completed', 'params' => ['threadId' => $recordThread, 'turnId' => 'turn-record', 'item' => $item]]);
    $sync();
    assert_true(isset(SessionStateStore::read($recordThread)['asks']), 'item/completed exposes an ask before turn completion');
    $daemon->send(['method' => 'turn/completed', 'params' => ['threadId' => $recordThread, 'turn' => ['id' => 'turn-record', 'status' => 'completed', 'items' => [$item]]]]);
    assert_true(wait_until(static fn(): bool => (SessionStatusStore::read_status($recordThread)['status'] ?? null) === 'idle', 1.0), 'turn completion is processed');
    $sync();
    $record = SessionStateStore::read($recordThread);
    assert_equal('Bridge goal', $record['goal']['value'] ?? null, 'turn completion records the final message goal');
    assert_equal(42, $record['task']['value'] ?? null, 'turn completion records the task');
    assert_equal('reviewing', $record['now']['value'] ?? null, 'turn completion records Now');
    assert_equal('Waiting on Andres: approval.', $record['state']['value'] ?? null, 'turn completion records the final status');
    assert_equal(['Decided by default: use SQLite'], $record['decided']['value'] ?? null, 'turn completion records decisions');
    assert_equal('Which database?', $record['asks']['value'][0]['question'] ?? null, 'the rollout question is recorded');
    assert_equal(['SQLite', 'Postgres'], $record['asks']['value'][0]['options'] ?? null, 'the rollout options are recorded');
    assert_equal('open', $record['asks']['value'][0]['state'] ?? null, 'the rollout question is open');
    $daemon->send(['method' => 'turn/started', 'params' => ['threadId' => $recordThread, 'turn' => ['id' => 'turn-record']]]);
    assert_true(wait_until(static fn(): bool => (SessionStatusStore::read_status($recordThread)['status'] ?? null) === 'working', 1.0), 'replay starts');
    $daemon->send(['method' => 'item/completed', 'params' => ['threadId' => $recordThread, 'turnId' => 'turn-record', 'item' => $item]]);
    $daemon->send(['method' => 'turn/completed', 'params' => ['threadId' => $recordThread, 'turn' => ['id' => 'turn-record', 'status' => 'completed', 'items' => [$item]]]]);
    assert_true(wait_until(static fn(): bool => (SessionStatusStore::read_status($recordThread)['status'] ?? null) === 'idle', 1.0), 'replay completes');
    $sync();
    assert_equal($record, SessionStateStore::read($recordThread), 'replaying notifications preserves values and timestamps');

    // Some app-server completions omit items; the matching completed message supplies the final text.
    $fallbackThread = 'thread-final-fallback';
    $fallbackItem = ['id' => 'final', 'type' => 'agentMessage', 'text' => '[work 88 | Fallback goal | feature]'];
    $daemon->send(['method' => 'turn/started', 'params' => ['threadId' => $fallbackThread, 'turn' => ['id' => 'turn-a']]]);
    $daemon->send(['method' => 'item/completed', 'params' => ['threadId' => $fallbackThread, 'turnId' => 'turn-a', 'item' => $fallbackItem]]);
    $daemon->send(['method' => 'turn/completed', 'params' => ['threadId' => $fallbackThread, 'turn' => ['id' => 'turn-a', 'status' => 'completed']]]);
    $sync();
    assert_equal('Fallback goal', SessionStateStore::read($fallbackThread)['goal']['value'] ?? null, 'completion without items records the matching completed agent message');
    assert_equal(88, SessionStateStore::read($fallbackThread)['task']['value'] ?? null, 'fallback records the matching message task');

    // A later empty turn must not reuse a previous turn's completed message.
    SessionStateStore::merge($fallbackThread, ['goal' => 'Sentinel after first turn']);
    $daemon->send(['method' => 'turn/started', 'params' => ['threadId' => $fallbackThread, 'turn' => ['id' => 'turn-b']]]);
    $daemon->send(['method' => 'turn/completed', 'params' => ['threadId' => $fallbackThread, 'turn' => ['id' => 'turn-b', 'status' => 'completed']]]);
    $sync();
    assert_equal('Sentinel after first turn', SessionStateStore::read($fallbackThread)['goal']['value'] ?? null, 'a new turn without an agent message does not reuse the previous final text');

    foreach (['different' => ['id' => 'turn-other', 'status' => 'completed'], 'missing' => ['status' => 'completed']] as $case => $completedTurn) {
        $id = 'thread-turn-' . $case;
        SessionStateStore::merge($id, ['goal' => 'Sentinel']);
        $daemon->send(['method' => 'turn/started', 'params' => ['threadId' => $id, 'turn' => ['id' => 'turn-original']]]);
        $daemon->send(['method' => 'item/completed', 'params' => ['threadId' => $id, 'turnId' => 'turn-original', 'item' => $fallbackItem]]);
        $daemon->send(['method' => 'turn/completed', 'params' => ['threadId' => $id, 'turn' => $completedTurn]]);
        $sync();
        assert_equal('Sentinel', SessionStateStore::read($id)['goal']['value'] ?? null, "a completion with {$case} turn id cannot reuse the cached message");
    }

    foreach (['plain' => $line('Nothing to ask.'), 'malformed' => "garbage [ask x\n"] as $suffix => $contents) {
        $id = 'thread-' . $suffix;
        $rollout($id, $contents);
        $daemon->send(['method' => 'item/completed', 'params' => ['threadId' => $id, 'turnId' => 'turn-empty', 'item' => ['id' => 'i', 'type' => 'agentMessage', 'text' => 'Done']]]);
        $daemon->send(['method' => 'turn/completed', 'params' => ['threadId' => $id, 'turn' => ['id' => 'turn-empty', 'status' => 'completed', 'items' => []]]]);
        assert_true(wait_until(static fn(): bool => (SessionStatusStore::read_status($id)['status'] ?? null) === 'idle', 1.0), "{$suffix} rollout completion is processed");
        $sync();
        assert_true(!isset(SessionStateStore::read($id)['asks']), "{$suffix} rollout creates no asks");
    }

    // A broken session-record table must not take down the protocol or status writer.
    $db = new PDO('sqlite:' . $statusDb);
    $db->exec('DROP TABLE session_state');
    $db->exec('CREATE TABLE session_state (bogus TEXT)');
    $rollout('thread-broken-record', $line('[ask broken | Still alive?]'));
    $daemon->send(['method' => 'item/completed', 'params' => ['threadId' => 'thread-broken-record', 'turnId' => 't', 'item' => $item]]);
    $daemon->send(['method' => 'turn/completed', 'params' => ['threadId' => 'thread-broken-record', 'turn' => ['id' => 't', 'status' => 'completed', 'items' => [$item]]]]);
    assert_true(wait_until(static fn(): bool => (SessionStatusStore::read_status('thread-broken-record')['status'] ?? null) === 'idle', 1.0), 'a record store failure leaves status processing alive');
    $daemon->send(['id' => 190, 'method' => 'unknown/afterRecordFailure', 'params' => ['threadId' => 'thread-broken-record']]);
    assert_equal(-32601, $daemon->expect(reply_to(190), 1.0)['error']['code'] ?? null, 'the bridge answers protocol requests after record store failure');
    assert_true(is_array(ask_bridge($bridgeSocket, 'sessioneer/pendingPrompt', ['threadId' => 'thread-broken-record'])), 'the bridge socket remains responsive after record store failure');
    $db = null;
    foreach (glob($rolloutDir . '/*') ?: [] as $file) unlink($file);
    rmdir($rolloutDir);
    rmdir(dirname($rolloutDir));
    rmdir(dirname(dirname($rolloutDir)));
    rmdir(dirname(dirname(dirname($rolloutDir))));
    rmdir($dir . '/home/.codex');
    rmdir($dir . '/home');

    proc_terminate($bridge);
    fclose($accepted);
    fclose($server);

    // --- Fallback: no daemon socket, so the bridge starts a private `app-server --stdio` ---
    $fakeCodex = "{$dir}/fake-codex";
    file_put_contents($fakeCodex, <<<'PHP'
#!/usr/bin/env php
<?php
file_put_contents(__DIR__ . '/fallback-argv.txt', implode(' ', array_slice($argv, 1)));
while (($line = fgets(STDIN)) !== false) {
    $m = json_decode($line, true);
    if (is_array($m) && ($m['method'] ?? null) === 'initialize') {
        fwrite(STDOUT, json_encode(['id' => $m['id'], 'result' => ['userAgent' => 'fake']]) . "\n");
    }
}
PHP);
    chmod($fakeCodex, 0700);
    [$fallback, $fallbackSocket] = start_bridge($dir, 'fallback', ['CODEX_DAEMON_SOCKET' => "{$dir}/absent.sock", 'CODEX_BIN' => $fakeCodex]);
    assert_true(wait_until(static fn(): bool => file_exists($fallbackSocket), 8.0), 'without a daemon the bridge still comes up');
    assert_equal('app-server --stdio', @file_get_contents("{$dir}/fallback-argv.txt"), 'by starting a private app-server over stdio');
    proc_terminate($fallback);
} finally {
    foreach ($bridges as $process) {
        if (is_resource($process)) {
            $pid = proc_get_status($process)['pid'];
            @proc_terminate($process);
            // the fallback bridge's stdio child must not outlive the test
            @exec('pkill -P ' . (int)$pid . ' 2>/dev/null');
            @proc_close($process);
        }
    }
    foreach (glob("{$dir}/*") ?: [] as $file) @unlink($file);
    @rmdir($dir);
    SqliteDb::reset_connections_for_tests();
}

test_exit();
