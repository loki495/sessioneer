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
 *             answer_prompt_with_text, send_message, mark_seen, mark_all_seen, ask_context, session_summary, ask_dismiss
 *   ask_dismiss (Codex open asks, slice B) is stateful in the file <state>.dismissed ({session: [lowercase ask id, ...]}):
 *             a valid ask_id (grammar [A-Za-z0-9][A-Za-z0-9_-]{0,39}) of a listed session is recorded and answered {ok: true},
 *             and `list` and `session_detail` then show that ask in row.record.asks.value as state `dismissed`
 *             (an invalid id or an unknown session is {ok: false, message}); a state write removes the file
 *   delay_ms  {action: ms}  sleep before replying
 *   list_extra  keys merged into the `list` reply (for example a limit)
 *   digest    the digest object `digest` and `away_clear` answer with (Phase 4; default: an empty one)
 *   Away (Phase 4) is stateful in the file <state>.away: `away_set` writes {since, until, note}, `away_clear` writes null and
 *   answers with it plus `digest`, `away_status` reads it, and once the file exists `list` carries it as `inbox_config.away`
 *   (before that, whatever list_extra says). A state write removes the file.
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

$owned = ['list', 'session_detail', 'answer_prompt', 'answer_prompt_with_text', 'answer_multi_question', 'send_message', 'mark_seen', 'mark_all_seen', 'ask_context', 'session_summary', 'away_set', 'away_clear', 'away_status', 'digest', 'ask_dismiss'];
$awayPath = ($statePath ?: '/tmp/inbox-agent') . '.away';
$awayRecord = static function () use ($awayPath): ?array {
    $decoded = is_file($awayPath) ? json_decode((string)file_get_contents($awayPath), true) : null;

    return is_array($decoded) ? $decoded : null;
};
/** The away record in force: the file once it exists, else the list_extra one. */
$currentAway = static function () use ($awayPath, $awayRecord, $state): ?array {
    if (is_file($awayPath)) {
        return $awayRecord();
    }

    return is_array($state['list_extra']['inbox_config']['away'] ?? null) ? $state['list_extra']['inbox_config']['away'] : null;
};
$emptyDigest = ['since' => time() - 86400, 'now' => time(), 'away' => null, 'groups' => ['needs_prompt' => [], 'needs_run' => [], 'needs_review' => [], 'needs_decide' => [], 'done' => [], 'running' => [], 'problems' => [], 'waiting' => []], 'idle_count' => 0];

$dismissedPath = ($statePath ?: '/tmp/inbox-agent') . '.dismissed';
$dismissed = is_file($dismissedPath) ? (json_decode((string)file_get_contents($dismissedPath), true) ?: []) : [];
/** The row with the asks the page dismissed shown as dismissed, as the host's stored record would. */
$withDismissals = static function (array $source) use ($dismissed): array {
    $ids = $dismissed[(string)($source['name'] ?? '')] ?? [];
    $asks = $source['record']['asks']['value'] ?? null;

    if ($ids === [] || !is_array($asks)) {
        return $source;
    }

    foreach ($asks as $i => $ask) {
        if (is_array($ask) && ($ask['state'] ?? null) === 'open' && in_array(strtolower((string)($ask['id'] ?? '')), $ids, true)) {
            $asks[$i] = array_merge($ask, ['state' => 'dismissed', 'updated_at' => time(), 'closed_at' => time()]);
        }
    }

    $source['record']['asks']['value'] = $asks;

    return $source;
};

if (!in_array($action, $owned, true) || ($action === 'session_detail' && $row === null && !isset($state['details'][$session]))) {
    fwrite(STDOUT, $delegate());
    exit(0);
}

$delay = (int)($state['delay_ms'][$action] ?? 0);
if ($delay > 0) {
    usleep($delay * 1000);
}

if ($action === 'list') {
    $response = ['ok' => true, 'sessions' => array_map($withDismissals, $rows), 'bare' => []] + (is_array($state['list_extra'] ?? null) ? $state['list_extra'] : []);

    if (is_file($awayPath)) {
        $response['inbox_config'] = ['away' => $awayRecord()] + (is_array($response['inbox_config'] ?? null) ? $response['inbox_config'] : ['interactive_limit' => 3, 'summary_enabled' => true, 'task_url_template' => null]);
    }
} elseif ($action === 'session_detail') {
    $counterPath = ($statePath ?: '/tmp/inbox-agent') . '.counters';
    $counters = is_file($counterPath) ? (json_decode((string)file_get_contents($counterPath), true) ?: []) : [];
    $n = (int)($counters[$session] ?? 0);
    $counters[$session] = $n + 1;
    file_put_contents($counterPath, json_encode($counters));
    $sequence = $state['detail_sequences'][$session] ?? null;
    $partial = is_array($sequence) && $sequence !== [] ? $sequence[min($n, count($sequence) - 1)] : ($state['details'][$session] ?? []);
    $response = $withDismissals(['ok' => true] + $partial + ($row ?? []));
} elseif (($custom = $override($action)) !== null) {
    $response = $custom;
} else {
    $response = match ($action) {
        'answer_prompt', 'answer_prompt_with_text' => ['ok' => true, 'message' => 'Sent to ' . $session],
        'send_message' => ['ok' => true],
        'answer_multi_question' => ['ok' => true, 'message' => 'Sent to ' . $session],
        'away_set' => (static function () use ($request, $currentAway, $awayPath): array {
            $until = $request['until'] ?? null;

            if ($until !== null && (!is_int($until) || $until <= time())) {
                return ['ok' => false, 'message' => 'The return time must be later than now'];
            }

            $current = $currentAway();
            $record = ['since' => (int)($current['since'] ?? time()), 'until' => $until, 'note' => isset($request['note']) && trim((string)$request['note']) !== '' ? trim((string)$request['note']) : null];
            file_put_contents($awayPath, json_encode($record));

            return ['ok' => true, 'away' => $record];
        })(),
        'away_clear' => (static function () use ($currentAway, $awayPath, $state, $emptyDigest): array {
            $current = $currentAway();

            if ($current === null) {
                return ['ok' => false, 'message' => 'Not away'];
            }

            file_put_contents($awayPath, 'null');

            return ['ok' => true, 'away' => $current + ['back_at' => time(), 'snapshot' => []], 'digest' => $state['digest'] ?? $emptyDigest];
        })(),
        'away_status' => ['ok' => true, 'away' => $currentAway(), 'last_away' => null],
        'digest' => ['ok' => true, 'digest' => $state['digest'] ?? $emptyDigest],
        'mark_seen' => $row === null ? ['ok' => false, 'message' => 'Session not found'] : ['ok' => true, 'at' => time(), 'line' => 7],
        'mark_all_seen' => ['ok' => true, 'marked' => count($rows)],
        'ask_dismiss' => (static function () use ($row, $request, $session, $dismissed, $dismissedPath): array {
            $askId = is_array($request) ? ($request['ask_id'] ?? null) : null;

            if ($row === null) {
                return ['ok' => false, 'message' => 'Session not found'];
            }

            if (!is_string($askId) || preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,39}$/D', $askId) !== 1) {
                return ['ok' => false, 'message' => 'Not a valid ask id'];
            }

            $dismissed[$session][] = strtolower($askId);
            file_put_contents($dismissedPath, json_encode($dismissed));

            return ['ok' => true];
        })(),
        'ask_context' => $row === null ? ['ok' => false, 'message' => 'Session not found'] : ['ok' => true, 'message' => 'Asked'],
        'session_summary' => $row === null
            ? ['ok' => false, 'reason' => 'not_found', 'message' => 'Session not found']
            : ['ok' => true, 'summary' => "Summary line one\nSummary line two", 'model' => 'haiku', 'generated_at' => time(), 'length' => 7, 'cached' => false],
    };
}

fwrite(STDOUT, json_encode($response));
