#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Stand-in for host-agent/agent.php for the dropped-work dashboard web and browser tests
 * (test_ui_dropped.php, test_ui_dropped_browser.php). It answers `dropped_resume` itself and hands every other
 * action to inbox_agent.php, so the `list` reply, `session_detail` and the rest behave as in the Inbox tests;
 * `list_extra` of the same state file is where a test puts the `dropped_work` key.
 *
 * It reads the state file named by INBOX_AGENT_STATE on every request. Keys it adds to the inbox_agent ones:
 *   dropped_replies  list of replies to `dropped_resume`: the Nth call (0-based) gets entry N, the last one repeats
 *                    (default: one {ok: true, name: "claude-headless-9990", packet: "Continue ..."})
 *   delay_ms.dropped_resume  milliseconds to sleep before answering a `dropped_resume`
 * Every `dropped_resume` request is appended to the state's `log` file as {"t": float, "request": {...}}, one JSON
 * object per line, in the format inbox_requests() in tests/lib/inbox.php reads. It never starts a session.
 */

$input = (string)stream_get_contents(STDIN);
$request = json_decode($input, true);
$statePath = getenv('INBOX_AGENT_STATE');
$state = is_string($statePath) && is_file($statePath) ? (json_decode((string)file_get_contents($statePath), true) ?: []) : [];

if (is_array($request) && ($request['action'] ?? null) === 'dropped_resume') {
    if (is_string($state['log'] ?? null)) {
        file_put_contents($state['log'], json_encode(['t' => microtime(true), 'request' => $request]) . "\n", FILE_APPEND | LOCK_EX);
    }

    $counterPath = ($statePath ?: '/tmp/dropped-agent') . '.dropped_n';
    $handle = fopen($counterPath, 'c+');
    flock($handle, LOCK_EX);
    $n = (int)stream_get_contents($handle);
    ftruncate($handle, 0);
    rewind($handle);
    fwrite($handle, (string)($n + 1));
    flock($handle, LOCK_UN);
    fclose($handle);

    $delay = (int)($state['delay_ms']['dropped_resume'] ?? 0);
    if ($delay > 0) {
        usleep($delay * 1000);
    }

    $replies = is_array($state['dropped_replies'] ?? null) && $state['dropped_replies'] !== []
        ? array_values($state['dropped_replies'])
        : [['ok' => true, 'name' => 'claude-headless-9990', 'packet' => 'Continue from the handoff in Dibs.']];
    fwrite(STDOUT, json_encode($replies[min($n, count($replies) - 1)]));
    exit(0);
}

$process = proc_open(['php', __DIR__ . '/inbox_agent.php'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
fwrite($pipes[0], $input);
fclose($pipes[0]);
fwrite(STDOUT, (string)stream_get_contents($pipes[1]));
fclose($pipes[1]);
fclose($pipes[2]);
proc_close($process);
