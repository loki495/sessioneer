<?php

declare(strict_types=1);

/**
 * McpReadService: the allowlist is the only door. Every mutating or unknown action name is refused before
 * anything runs, and the tool list contains no write (contract amendment 4: the twelve read tools, none of
 * the run tools). No store, process or model is touched.
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/lib/assert.php';

use HostAgent\Mcp\McpReadService;

echo "Allowlist\n";
assert_equal(['list_sessions', 'get_session', 'digest', 'quota_resets', 'list_ai_docs', 'get_ai_doc', 'get_cli_usage', 'get_usage', 'get_next', 'list_wakes', 'list_dropped', 'list_peers'], McpReadService::TOOLS, 'exactly the twelve read tools (amendment 4 adds section A after the original four)');

foreach (['kill', 'launch', 'launch_kill', 'launch_send', 'send_message', 'answer_prompt', 'resume', 'archive', 'switch_runtime', 'interrupt', 'set_effort', 'list', '', '../list_sessions', 'launch_session', 'resume_session', 'kill_session', 'schedule_wake', 'cancel_wake', 'schedule_reset', 'rotate_session', 'offer_rotation', 'flow_next', 'quota', 'launch_wake_list', 'launch_peers', 'LIST_AI_DOCS'] as $name) {
    $reply = McpReadService::handle(['tool' => $name, 'args' => []]);
    assert_equal(false, $reply['ok'] ?? null, "'{$name}' is refused");
}

assert_equal(false, McpReadService::handle([])['ok'] ?? null, 'a request with no tool is refused');
assert_equal(false, McpReadService::handle(['tool' => ['list_sessions']])['ok'] ?? null, 'a non-string tool is refused');
assert_equal(false, McpReadService::handle(['tool' => 'LIST_SESSIONS'])['ok'] ?? null, 'the match is case sensitive');

echo "Limits\n";
assert_equal(50, McpReadService::MAX_HISTORY, 'history is capped at 50');

test_exit();
