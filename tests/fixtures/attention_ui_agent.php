<?php
declare(strict_types=1);

/**
 * Stand-in for the host agent for the Attention page tests (test_ui_attention.php, test_ui_attention_browser.php): answers
 * attention, attention_count, attention_continue, project_status and loose_ends from the state file named by ATTN_UI_STATE
 * (JSON, rewritten by the test between requests), logs every such request to the state's `log` file as one JSON object per
 * line {"t": float, "request": {...}}, and hands every other action to the canned agent the other UI tests use, so the
 * dashboard and the session pages still render around it. It never starts a session.
 *
 * State keys: attention, count, project_status, loose_ends (the whole reply of that action; a missing key answers
 * {"ok": false, "message": "No scenario"}, except loose_ends, which answers an empty good reply), continue_replies (the Nth
 * attention_continue gets entry N, the last one repeats), delay_ms.attention_continue (sleep before answering), prefill_reply
 * (the attention_prefill reply; default a continue prefill bound to step 101), log.
 */

$input = (string)stream_get_contents(STDIN);
$request = json_decode($input, true);
$action = is_array($request) ? (string)($request['action'] ?? '') : '';
$statePath = (string)getenv('ATTN_UI_STATE');
$state = is_file($statePath) ? (json_decode((string)file_get_contents($statePath), true) ?: []) : [];

if (in_array($action, ['attention', 'attention_count', 'attention_continue', 'attention_prefill', 'project_status', 'loose_ends'], true)) {
    if (is_string($state['log'] ?? null)) {
        file_put_contents($state['log'], json_encode(['t' => microtime(true), 'request' => $request]) . "\n", FILE_APPEND | LOCK_EX);
    }

    if ($action === 'attention_continue') {
        $counterPath = $statePath . '.continue_n';
        $handle = fopen($counterPath, 'c+');
        flock($handle, LOCK_EX);
        $n = (int)stream_get_contents($handle);
        ftruncate($handle, 0);
        rewind($handle);
        fwrite($handle, (string)($n + 1));
        flock($handle, LOCK_UN);
        fclose($handle);

        $delay = (int)($state['delay_ms']['attention_continue'] ?? 0);
        if ($delay > 0) {
            usleep($delay * 1000);
        }

        $replies = is_array($state['continue_replies'] ?? null) && $state['continue_replies'] !== []
            ? array_values($state['continue_replies'])
            : [['ok' => true, 'name' => 'claude-headless-9990', 'step_id' => 101]];
        echo json_encode($replies[min($n, count($replies) - 1)]);
        exit(0);
    }

    if ($action === 'attention_prefill') {
        echo json_encode($state['prefill_reply'] ?? ['ok' => true, 'mode' => 'continue', 'prompt' => 'PREFILL PROMPT', 'task_id' => 101, 'workdir' => null, 'note' => null]);
        exit(0);
    }

    $key = ['attention' => 'attention', 'attention_count' => 'count', 'project_status' => 'project_status', 'loose_ends' => 'loose_ends'][$action];
    $default = $action === 'loose_ends'
        ? ['ok' => true, 'days' => 14, 'since' => 0, 'dibs' => 'ok', 'wakes' => 'ok', 'items' => []]
        : ['ok' => false, 'message' => 'No scenario'];
    echo json_encode($state[$key] ?? $default);
    exit(0);
}

$process = proc_open(['php', __DIR__ . '/canned_agent.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
fwrite($pipes[0], $input);
fclose($pipes[0]);
echo (string)stream_get_contents($pipes[1]);
fclose($pipes[1]);
fclose($pipes[2]);
proc_close($process);
