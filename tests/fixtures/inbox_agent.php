#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Stand-in for host-agent/agent.php for the Phase 3 (dashboard Inbox) web and browser tests, driven by a JSON state file
 * (path in INBOX_AGENT_STATE) that is re-read on every request, so a test can change what the "host" says mid-run. It
 * answers only what the Inbox needs and hands every other action to canned_agent.php, so the rest of the dashboard and
 * the session page still boot.
 *
 * State keys (all optional):
 *   rows      list of complete `list` rows (see inbox_ui_row() in tests/lib/inbox.php)
 *   details   {session: partial detail}  merged over the row for `session_detail`
 *   detail_sequences  {session: [partial detail, ...]}  the Nth `session_detail` call of that session (0-based) uses entry N
 *             (the last entry repeats); wins over `details`
 *   replies   {action: reply | {by_session: {name: reply}}}  override the default reply of answer_prompt,
 *             answer_prompt_with_text, send_message, mark_seen, mark_all_seen, ask_context, session_summary
 *   delay_ms  {action: ms}  sleep before replying
 *   list_extra  keys merged into the `list` reply (for example a limit)
 *   log       path; every request is appended there as {"t": float, "request": {...}}, one JSON object per line
 */

$input = (string)stream_get_contents(STDIN);
$request = json_decode($input, true);
$action = is_array($request) ? ($request['action'] ?? null) : null;
$statePath = getenv('INBOX_AGENT_STATE');
$state = is_string($statePath) && is_file($statePath) ? (json_decode((string)file_get_contents($statePath), true) ?: []) : [];

if (is_string($state['log'] ?? null)) {
    file_put_contents($state['log'], json_encode(['t' => microtime(true), 'request' => $request]) . "\n", FILE_APPEND | LOCK_EX);
}

$rows = is_array($state['rows'] ?? null) ? $state['rows'] : [];
$session = is_array($request) && is_string($request['session'] ?? null) ? $request['session'] : '';
$row = null;
foreach ($rows as $candidate) {
    if (($candidate['name'] ?? null) === $session && $session !== '') {
        $row = $candidate;
    }
}

/** Runs canned_agent.php on the same input and returns its reply text. */
$delegate = static function () use ($input): string {
    $process = proc_open(['php', __DIR__ . '/canned_agent.php'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
    fwrite($pipes[0], $input);
    fclose($pipes[0]);
    $out = (string)stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);

    return $out;
};

$override = static function (string $name) use ($state, $session): ?array {
    $reply = $state['replies'][$name] ?? null;

    if (is_array($reply) && isset($reply['by_session']) && is_array($reply['by_session'])) {
        return is_array($reply['by_session'][$session] ?? null) ? $reply['by_session'][$session] : null;
    }

    return is_array($reply) ? $reply : null;
};

$owned = ['list', 'session_detail', 'answer_prompt', 'answer_prompt_with_text', 'send_message', 'mark_seen', 'mark_all_seen', 'ask_context', 'session_summary'];

if (!in_array($action, $owned, true) || ($action === 'session_detail' && $row === null && !isset($state['details'][$session]))) {
    fwrite(STDOUT, $delegate());
    exit(0);
}

$delay = (int)($state['delay_ms'][$action] ?? 0);
if ($delay > 0) {
    usleep($delay * 1000);
}

if ($action === 'list') {
    $response = ['ok' => true, 'sessions' => $rows, 'bare' => []] + (is_array($state['list_extra'] ?? null) ? $state['list_extra'] : []);
} elseif ($action === 'session_detail') {
    $counterPath = ($statePath ?: '/tmp/inbox-agent') . '.counters';
    $counters = is_file($counterPath) ? (json_decode((string)file_get_contents($counterPath), true) ?: []) : [];
    $n = (int)($counters[$session] ?? 0);
    $counters[$session] = $n + 1;
    file_put_contents($counterPath, json_encode($counters));
    $sequence = $state['detail_sequences'][$session] ?? null;
    $partial = is_array($sequence) && $sequence !== [] ? $sequence[min($n, count($sequence) - 1)] : ($state['details'][$session] ?? []);
    $response = ['ok' => true] + $partial + ($row ?? []);
} elseif (($custom = $override($action)) !== null) {
    $response = $custom;
} else {
    $response = match ($action) {
        'answer_prompt', 'answer_prompt_with_text' => ['ok' => true, 'message' => 'Sent to ' . $session],
        'send_message' => ['ok' => true],
        'mark_seen' => $row === null ? ['ok' => false, 'message' => 'Session not found'] : ['ok' => true, 'at' => time(), 'line' => 7],
        'mark_all_seen' => ['ok' => true, 'marked' => count($rows)],
        'ask_context' => $row === null ? ['ok' => false, 'message' => 'Session not found'] : ['ok' => true, 'message' => 'Asked'],
        'session_summary' => $row === null
            ? ['ok' => false, 'reason' => 'not_found', 'message' => 'Session not found']
            : ['ok' => true, 'summary' => "Summary line one\nSummary line two", 'model' => 'haiku', 'generated_at' => time(), 'length' => 7, 'cached' => false],
    };
}

fwrite(STDOUT, json_encode($response));
