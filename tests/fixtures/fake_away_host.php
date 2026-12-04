<?php
declare(strict_types=1);

/**
 * One connection of a fake host agent for tests/test_cli_away.php: appends the request line to $FAKE_HOST_LOG and answers
 * with the reply that $FAKE_HOST_REPLY (a JSON object {action: reply}) holds for the request's action, or a handled
 * "Unknown action" refusal. Run through tests/lib/socket_harness.php; never touches a real agent.
 */

$request = (string)stream_get_contents(STDIN);
file_put_contents((string)getenv('FAKE_HOST_LOG'), $request . "\n", FILE_APPEND);
$replies = json_decode((string)file_get_contents((string)getenv('FAKE_HOST_REPLY')), true);
$action = json_decode($request, true)['action'] ?? '';
echo json_encode(is_array($replies) && is_array($replies[$action] ?? null) ? $replies[$action] : ['ok' => false, 'message' => 'Unknown action']);
