<?php

declare(strict_types=1);

/**
 * EndStateService::classify(): the read-only MCP tools' end state, from a stored list row and record only.
 * Pure function, no store, no process, no model.
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/lib/assert.php';

use HostAgent\Services\EndStateService;

$state = static fn (array $row, array $record = [], ?int $reset = null): array => EndStateService::classify($row, $record, $reset);
$idle = ['status' => 'idle', 'working' => false];

echo "Finished\n";
assert_equal('finished', $state($idle)['state'], 'an idle session with no error and no prompt is finished');

echo "Working\n";
assert_equal('working', $state(['working' => true])['state'], 'a working session is working');
assert_equal('working', $state(['working' => true, 'last_turn_error' => 'old error'])['state'], 'a stale error does not hide a running turn');

echo "Blocked\n";
$permission = $state($idle + ['blocked_reason' => 'Run rm -rf build?', 'prompt_tool_name' => 'Bash']);
assert_equal('blocked_permission', $permission['state'], 'a tool prompt is blocked on permission');
assert_equal('Run rm -rf build?', $permission['reason'], 'and carries the prompt text');
assert_equal('blocked_question', $state($idle + ['blocked_reason' => 'Which one?', 'prompt_tool_name' => 'AskUserQuestion'])['state'], 'AskUserQuestion is a question');
assert_equal('blocked_question', $state($idle + ['blocked_reason' => 'Pick', 'prompt_questions' => [['question' => 'a']]])['state'], 'a multi-question prompt is a question');
assert_equal('blocked_question', $state($idle, ['state' => ['value' => 'Waiting on Andres: pick a name', 'at' => 1]])['state'], 'a "Waiting on Andres" state line is a question');

echo "Quota\n";
$quota = $state($idle + ['quota_exhausted' => true], [], 1800000000);
assert_equal('quota', $quota['state'], 'an exhausted account is quota');
assert_equal(1800000000, $quota['reset_at'], 'with the stored reset time');
assert_equal('quota', $state($idle + ['last_turn_error' => 'Claude usage limit reached'])['state'], 'a usage-limit error is quota');
assert_equal(null, $state($idle + ['last_turn_error' => 'Claude usage limit reached'])['reset_at'], 'with no reset time when none is stored');
assert_equal('quota', $state($idle + ['last_turn_error' => '429 Too Many Requests'])['state'], 'a 429 is quota');
assert_equal('quota', $state($idle + ['last_turn_error' => "You've hit your 5-hour limit · resets 1:40pm (America/Los_Angeles)"])['state'], 'a "hit your 5-hour limit" text is quota');
assert_equal('quota', $state($idle + ['last_turn_error' => "You've hit your limit · resets 11am (America/Los_Angeles)"])['state'], 'a plain "hit your limit" text is quota');
assert_equal('errored', $state($idle + ['last_turn_error' => 'Fable 5.2 requires usage credits. Switch to another model, or manage usage credits at https://claude.ai/settings/usage?from=cc_cli_limit_message, to continue.'])['state'], 'a usage-credits error stays errored');

echo "Errored\n";
$errored = $state($idle + ['last_turn_error' => 'Process exited with code 1']);
assert_equal('errored', $errored['state'], 'any other turn error is errored');
assert_equal('Process exited with code 1', $errored['reason'], 'with its text');

echo "Unknown\n";
assert_equal('unknown', $state([])['state'], 'a row with no status is unknown');
assert_equal('unknown', $state(['status' => 'weird'])['state'], 'so is an unrecognised status');

test_exit();
