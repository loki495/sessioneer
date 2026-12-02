<?php

declare(strict_types=1);

/** host-agent/hooks/codex/status.php as the Codex writer of session_state (Stop and PostToolUse). */

require __DIR__ . '/lib/session_state.php';

use HostAgent\Stores\SessionStateStore;
use HostAgent\Stores\SessionStatusStore;

$root = state_env('codex');

/** @param array<string, mixed> $payload */
function codex(string $id, string $event, array $payload = []): void
{
    $r = run_hook('codex/status.php', ['session_id' => $id, 'hook_event_name' => $event] + $payload);
    assert_equal([0, "{}\n"], [$r['exit'], $r['stdout']], "{$id} {$event}: exit 0 and neutral JSON");
}

function tool(string $id, string $command, mixed $response): void
{
    codex($id, 'PostToolUse', ['tool_name' => 'Bash', 'tool_input' => ['command' => $command], 'tool_response' => $response]);
}

echo "Stop\n";
$message = "[work 40 | Codex goal | feature]\nDecided by default: one\nNow: reviewing\nWaiting on Andres: approval.";
codex('c1', 'Stop', ['last_assistant_message' => $message]);
assert_equal('Codex goal', state_value('c1', 'goal'), 'goal');
assert_equal(40, state_value('c1', 'task'), 'task');
assert_equal('Waiting on Andres: approval.', state_value('c1', 'state'), 'state');
assert_equal('reviewing', state_value('c1', 'now'), 'now');
assert_equal(['Decided by default: one'], state_value('c1', 'decided'), 'decided');
assert_equal('idle', SessionStatusStore::read_status('c1')['status'] ?? null, 'the status write is unchanged');
codex('c1', 'Stop', ['last_assistant_message' => "[work none | Chat | research]\nDecided by default: two\nDecided by default: one"]);
assert_equal(['Chat', 40], [state_value('c1', 'goal'), state_value('c1', 'task')], 'none keeps the task');
assert_true(!state_has('c1', 'now') && !state_has('c1', 'state'), 'a turn end without them removes now and state');
$decided = state_value('c1', 'decided') ?? [];
sort($decided);
assert_equal(['Decided by default: one', 'Decided by default: two'], $decided, 'decided accumulates across turns without duplicates');
codex('c2', 'Stop', ['last_assistant_message' => "```\n[work 9 | Fenced | x]\n```"]);
assert_true(!state_has('c2', 'goal'), 'a fenced work line is ignored');

echo "PostToolUse: commit\n";
codex('c3', 'Stop', ['last_assistant_message' => "Now: busy\nContinue in this session: more."]);
tool('c3', 'git commit -m a', "[master aaaaaaa] String response\n 1 file changed\n");
assert_equal(['sha' => 'aaaaaaa', 'subject' => 'String response'], state_value('c3', 'last_commit'), 'a string tool_response');
tool('c3', 'git commit -m b', ['output' => "[topic/b bbbbbbb] Object response\n", 'exit_code' => 0]);
assert_equal(['sha' => 'bbbbbbb', 'subject' => 'Object response'], state_value('c3', 'last_commit'), 'an object with output and exit_code');
tool('c3', 'git commit -m c', ['output' => 'commit failed', 'exit_code' => 1]);
tool('c3', 'echo x', ['output' => '[master ddddddd] Not a commit', 'exit_code' => 0]);
assert_equal('bbbbbbb', state_value('c3', 'last_commit')['sha'] ?? null, 'failed and non-commit calls change nothing');
assert_equal(['busy', 'Continue in this session: more.'], [state_value('c3', 'now'), state_value('c3', 'state')], 'PostToolUse is not a turn end');
assert_equal('working', SessionStatusStore::read_status('c3')['status'] ?? null, 'and still marks the session working');

echo "PostToolUse: tests\n";
tool('c4', 'composer test', ['output' => 'ok', 'exit_code' => 0]);
assert_equal(['command' => 'composer test', 'ok' => true], state_value('c4', 'last_test'), 'exit 0 is ok');
tool('c4', 'pytest -x', ['output' => 'F', 'exit_code' => 2]);
assert_equal(['command' => 'pytest -x', 'ok' => false], state_value('c4', 'last_test'), 'a non-zero exit is not');
tool('c4', 'git status', ['output' => '', 'exit_code' => 0]);
assert_equal('pytest -x', state_value('c4', 'last_test')['command'] ?? null, 'another command keeps the last run');
$long = 'bash tests/run.sh ' . str_repeat('b', 400);
tool('c5', $long, ['output' => '', 'exit_code' => 0]);
assert_equal(substr($long, 0, 200), state_value('c5', 'last_test')['command'] ?? null, 'cut to 200 characters');

echo "Bad input\n";
tool('c6', 'composer test', null);
tool('c6', 'composer test', 42);
tool('c6', 'git commit -m x', ['unexpected' => true]);
codex('c6', 'PostToolUse', ['tool_name' => 'Bash']);
codex('c6', 'PostToolUse', ['tool_name' => 'Bash', 'tool_input' => 'nope', 'tool_response' => 'x']);
codex('c6', 'PostToolUse', ['tool_name' => 'Bash', 'tool_input' => ['command' => ['a']], 'tool_response' => 'x']);
assert_true(!state_has('c6', 'last_commit'), 'malformed payloads record no commit');
codex('c6', 'Stop', ['last_assistant_message' => ['not' => 'a string']]);
assert_equal('idle', SessionStatusStore::read_status('c6')['status'] ?? null, 'a malformed final message does not stop the status write');
codex(str_repeat('z', 201), 'Stop', ['last_assistant_message' => 'All planned work is done.']);
assert_equal([], SessionStateStore::read(str_repeat('z', 201)), 'an oversized session id is ignored');

echo "A failing record never breaks the status write\n";
$broken = $root . '/broken.sqlite';
(new PDO('sqlite:' . $broken))->exec('CREATE TABLE session_state (bogus TEXT)');
$r = run_hook('codex/status.php', ['session_id' => 'broken', 'hook_event_name' => 'Stop', 'last_assistant_message' => 'All planned work is done.'], ['SESSIONS_SQLITE_FILE' => $broken]);
assert_equal([0, "{}\n"], [$r['exit'], $r['stdout']], 'exit and output are unchanged');
assert_equal('idle', (new PDO('sqlite:' . $broken))->query("SELECT status FROM session_status WHERE session_name = 'broken'")->fetchColumn(), 'the status is still written');

test_exit();
