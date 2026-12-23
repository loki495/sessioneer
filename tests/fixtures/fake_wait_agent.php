<?php
declare(strict_types=1);

/**
 * Stand-in for host-agent/agent.php for test_cli_wait.php: a `launch` names a
 * session after its prompt and appends it to a launch log, and `session_detail`
 * replays that scenario - the first poll is working, later ones idle with a
 * final message (scenario "ok"), a turn error ("err"), never idle ("hang"), idle
 * at first with only the user's message ("late"), or a session that cannot be
 * read at all ("detail-error").
 */

$request = json_decode((string)stream_get_contents(STDIN), true);
$state = sys_get_temp_dir() . '/sessioneer-fake-wait-polls';

switch ($request['action'] ?? '') {
    case 'launch':
        if (($request['prompt'] ?? '') === 'refuse') {
            echo json_encode(['ok' => false, 'message' => 'launch refused']);
            break;
        }

        file_put_contents($state . '-launches', ($request['prompt'] ?? '') . "\n", FILE_APPEND);
        file_put_contents($state, '0');
        // A prompt starting with "warn" gets the no-task warning on the launch reply, as the host agent does for a new Claude session.
        echo json_encode(['ok' => true, 'name' => $request['prompt'], 'message' => 'started']
            + (str_starts_with((string)($request['prompt'] ?? ''), 'warn') ? ['warning' => 'No Dibs task or plan is bound to this session: give a task id (--task) or a reason for having none (--no-task).'] : []));
        break;

    case 'launch_show':
        // Only the name "live-session" is an existing session; any other prompt is not one.
        echo json_encode(($request['target'] ?? '') === 'live-session'
            ? ['ok' => true, 'name' => 'live-session']
            : ['ok' => false, 'message' => 'no such session']);
        break;

    case 'session_detail':
        $polls = (int)@file_get_contents($state) + 1;
        file_put_contents($state, (string)$polls);
        $scenario = $request['session'];

        if ($scenario === 'detail-error') {
            echo json_encode(['ok' => false, 'message' => 'detail unavailable']);
            break;
        }

        $idle = $scenario === 'hang' ? false : $polls > 1;
        $entry = [
            'ok' => true,
            'status' => $idle ? 'idle' : 'working',
            'last_turn_error' => $idle && $scenario === 'err' ? 'boom' : null,
            'agent' => 'claude',
            'agent_session_id' => 'conv-' . $scenario,
            'workdir' => '/tmp',
        ];

        if ($scenario === 'late' && $polls <= 3) {
            // A Codex thread that reads idle before its turn starts: the last message is still the user's.
            $entry = ['ok' => true, 'status' => 'idle', 'last_turn_error' => null, 'last_message' => ['role' => 'user', 'blocks' => [['kind' => 'text', 'text' => 'the prompt']]]];
        } elseif ($idle) {
            $entry['last_message'] = ['role' => 'assistant', 'blocks' => [['kind' => 'tool_use', 'text' => 'x'], ['kind' => 'text', 'text' => 'final answer']]];
        }

        echo json_encode($entry);
        break;

    default:
        echo json_encode(['ok' => false, 'message' => 'unexpected']);
}
