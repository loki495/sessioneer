<?php

declare(strict_types=1);

/**
 * McpSessionView: what get_session may return. A bare process is refused, only listed top-level keys
 * survive, and history keeps message text but reduces tool calls, tool results and images to their kind.
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/lib/assert.php';

use HostAgent\Mcp\McpSessionView;

$tracked = [
    'ok' => true,
    'name' => 'claude-headless-1',
    'agent' => 'claude',
    'runtime' => 'headless',
    'status' => 'idle',
    'workdir' => '/home/user/www/app',
    'title' => 'A title',
    'agent_session_id' => '11111111-2222-3333-4444-555555555555',
    'last_message' => 'done',
    'record' => ['status_line' => 'All planned work is done.'],
    'end_state' => ['state' => 'done'],
    'resume_command' => "sessioneer --agent 'claude' --resume 'x' --workdir '/w'",
    'prompt_tool_input' => ['command' => 'cat /etc/shadow'],
    'pid' => 4242,
    'cmdline' => ['claude', '--api-key', 'abc'],
    'env' => ['HOME' => '/home/user'],
    'internal_note' => 'not listed',
];

echo "Top-level keys\n";
$view = McpSessionView::shape($tracked);
assert_equal(true, $view['ok'] ?? null, 'a tracked session is returned');
assert_equal('claude-headless-1', $view['name'] ?? null, 'the name is kept');
assert_equal('/home/user/www/app', $view['workdir'] ?? null, 'the workdir is kept');
assert_equal(['status_line' => 'All planned work is done.'], $view['record'] ?? null, 'the record is kept');
assert_equal(['state' => 'done'], $view['end_state'] ?? null, 'the end state is kept');
assert_equal(true, isset($view['resume_command']), 'the resume command is kept');
foreach (['prompt_tool_input', 'pid', 'cmdline', 'env', 'internal_note'] as $key) {
    assert_equal(false, array_key_exists($key, $view ?? []), "{$key} is not returned");
}

echo "Blocked prompt fields\n";
$blocked = McpSessionView::shape($tracked + ['prompt_request_id' => 'req-1', 'prompt_options' => [['label' => 'Yes']], 'prompt_fingerprint' => str_repeat('a', 64), 'prompt_tool_name' => 'Bash']);
assert_equal('req-1', $blocked['prompt_request_id'] ?? null, 'the request id is kept for answer_prompt');
assert_equal(str_repeat('a', 64), $blocked['prompt_fingerprint'] ?? null, 'the fingerprint is kept for answer_prompt');
assert_equal([['label' => 'Yes']], $blocked['prompt_options'] ?? null, 'the options are kept');
assert_equal('Bash', $blocked['prompt_tool_name'] ?? null, 'the tool name is kept');

echo "Bare processes\n";
$bare = ['ok' => true, 'name' => 'bare-4242', 'bare' => true, 'pid' => 4242, 'agent' => 'claude', 'runtime' => 'terminal', 'status' => 'unknown', 'workdir' => '/home/user/private', 'title' => 'secret title', 'agent_session_id' => '99999999-2222-3333-4444-555555555555', 'history' => [['role' => 'user', 'blocks' => [['kind' => 'text', 'text' => 'hello']]]]];
assert_equal(null, McpSessionView::shape($bare), 'a bare terminal process is refused');
assert_equal(null, McpSessionView::shape(['ok' => true, 'name' => 'x', 'bare' => 1]), 'a truthy bare marker is refused');
assert_equal(false, McpSessionView::shape($tracked + ['bare' => false]) === null, 'bare=false is a tracked session');

echo "Ledger fallback\n";
$archived = ['ok' => true, 'name' => 'cc-old', 'archived' => true, 'status' => 'archived', 'agent' => 'claude', 'agent_session_id' => 'conv-old', 'workdir' => '/home/user/private', 'ledger' => ['conversation_id' => 'conv-old'], 'ledger_events' => [], 'record' => []];
assert_equal(null, McpSessionView::shape($archived), 'an archived conversation answered from the ledger is refused');

echo "History\n";
$history = [
    ['line' => 1, 'role' => 'user', 'timestamp' => '2026-12-20T07:00:00Z', 'blocks' => [['kind' => 'text', 'text' => 'please run the tests']]],
    ['line' => 2, 'role' => 'assistant', 'timestamp' => '2026-12-20T07:00:01Z', 'blocks' => [
        ['kind' => 'text', 'text' => 'Running them.'],
        ['kind' => 'tool_use', 'text' => 'Bash - command: cat ~/.ssh/id_rsa', 'command' => 'cat ~/.ssh/id_rsa', 'tool_name' => 'Bash', 'description' => 'read key'],
    ]],
    ['line' => 3, 'role' => 'user', 'timestamp' => null, 'blocks' => [
        ['kind' => 'tool_result', 'text' => '-----BEGIN OPENSSH PRIVATE KEY-----', 'image' => ['data' => 'AAAA']],
        ['kind' => 'image', 'text' => '', 'image' => ['data' => 'BBBB']],
        ['kind' => 'plan', 'text' => 'Step 1'],
        ['kind' => 'mystery', 'text' => 'unlisted kind text'],
    ]],
];
$withHistory = McpSessionView::shape($tracked + ['history' => $history]);
$entries = $withHistory['history'] ?? [];
assert_equal(3, count($entries), 'every history entry is kept');
assert_equal('please run the tests', $entries[0]['blocks'][0]['text'] ?? null, 'message text is kept');
assert_equal('Running them.', $entries[1]['blocks'][0]['text'] ?? null, 'assistant text is kept');
assert_equal(['kind' => 'tool_use'], $entries[1]['blocks'][1] ?? null, 'a tool call is reduced to its kind');
assert_equal(['kind' => 'tool_result'], $entries[2]['blocks'][0] ?? null, 'a tool result is reduced to its kind');
assert_equal(['kind' => 'image'], $entries[2]['blocks'][1] ?? null, 'an image is reduced to its kind');
assert_equal('Step 1', $entries[2]['blocks'][2]['text'] ?? null, 'a plan block keeps its text');
assert_equal(['kind' => 'mystery'], $entries[2]['blocks'][3] ?? null, 'an unlisted block kind is reduced to its kind');
assert_equal(2, $entries[1]['line'] ?? null, 'the line number is kept');
assert_equal('assistant', $entries[1]['role'] ?? null, 'the role is kept');
$json = (string)json_encode($withHistory);
foreach (['id_rsa', 'OPENSSH', 'AAAA', 'BBBB', 'read key', 'unlisted kind text'] as $leak) {
    assert_equal(false, str_contains($json, $leak), "the reply never carries '{$leak}'");
}

echo "Malformed history\n";
$odd = McpSessionView::shape($tracked + ['history' => ['not an entry', ['role' => 'user'], ['blocks' => 'x'], ['blocks' => ['nope', ['text' => 'no kind']]]]]);
assert_equal(true, is_array($odd['history'] ?? null), 'malformed history does not crash');
assert_equal(false, str_contains((string)json_encode($odd['history'] ?? []), 'no kind'), 'a block without a kind carries no text');
assert_equal(false, array_key_exists('history', McpSessionView::shape($tracked) ?? []), 'history is absent when none was asked for');

test_exit();
