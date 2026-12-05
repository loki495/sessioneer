#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Stand-in for the host agent for tests/test_ui_select_browser.php: answers `bulk_check`, `bulk_send`, the `canned_*`
 * actions and `session_history`, and hands everything else to inbox_agent.php (same state file, same request log).
 * It is a script of replies, not an implementation of the host rules: the host side has its own tests.
 *
 * State keys on top of inbox_agent.php's (all optional):
 *   check        {session: partial row}  merged over the computed bulk_check row
 *   check_reply  a whole bulk_check reply used as given
 *   send         {session: [reply, ...]}  the Nth bulk_send to that session uses entry N (the last one repeats)
 *   canned       initial saved messages (default: the two preloaded ones); changes live in <state>.canned
 *   replies      {canned_save|canned_move|canned_delete|canned_list: reply}  used as given, nothing stored
 *   delay_ms     {bulk_send: ms, ...}
 */

$input = (string)stream_get_contents(STDIN);
$request = json_decode($input, true);
$action = is_array($request) ? ($request['action'] ?? null) : null;
$statePath = (string)getenv('INBOX_AGENT_STATE');
$state = is_file($statePath) ? (json_decode((string)file_get_contents($statePath), true) ?: []) : [];

$owned = ['bulk_check', 'bulk_send', 'canned_list', 'canned_save', 'canned_move', 'canned_delete', 'session_history'];

if (!in_array($action, $owned, true)) {
    $process = proc_open(['php', __DIR__ . '/inbox_agent.php'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
    fwrite($pipes[0], $input);
    fclose($pipes[0]);
    echo (string)stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);
    exit(0);
}

if (is_string($state['log'] ?? null)) {
    file_put_contents($state['log'], json_encode(['t' => microtime(true), 'request' => $request]) . "\n", FILE_APPEND | LOCK_EX);
}

$delay = (int)($state['delay_ms'][$action] ?? 0);

if ($delay > 0) {
    usleep($delay * 1000);
}

$rows = [];

foreach (($state['rows'] ?? []) as $row) {
    $rows[(string)$row['name']] = $row;
}

$check = static function (string $name) use ($rows, $state): array {
    $row = $rows[$name] ?? null;
    $out = ['session' => $name, 'title' => $name, 'project' => '', 'agent' => 'claude', 'workdir' => '', 'state' => 'gone', 'activity' => null, 'context_pct' => null, 'eligible' => false, 'reason' => 'gone'];

    if ($row !== null) {
        $blocked = ($row['status'] ?? '') === 'blocked' || (string)($row['blocked_reason'] ?? '') !== '';
        $working = !$blocked && ($row['status'] ?? '') === 'working';
        $writable = ($row['runtime'] ?? '') === 'headless' && ($row['writable'] ?? null) !== false;
        $out = [
            'session' => $name, 'title' => (string)$row['title'], 'project' => (string)($row['inbox']['project']['label'] ?? ''),
            'agent' => (string)$row['agent'], 'workdir' => (string)$row['workdir'], 'state' => $blocked ? 'blocked' : ($working ? 'working' : 'idle'),
            'activity' => $row['activity'] ?? null, 'context_pct' => $row['test_context_pct'] ?? null,
            'eligible' => $writable && !$working, 'reason' => !$writable ? 'read_only' : ($working ? 'working' : null),
        ];
    }

    return ($state['check'][$name] ?? []) + $out;
};

$cannedPath = $statePath . '.canned';
$canned = is_file($cannedPath)
    ? (json_decode((string)file_get_contents($cannedPath), true) ?: [])
    : ($state['canned'] ?? [
        ['id' => 1, 'name' => 'Continue', 'text' => 'Continue your work.', 'include_recipients' => false],
        ['id' => 2, 'name' => 'Coordinate', 'text' => 'Check in with the other sessions listed below. Agree who owns which files and work before you change anything, then continue.', 'include_recipients' => true],
    ]);
$store = static function (array $items) use ($cannedPath): void {
    file_put_contents($cannedPath, json_encode(array_values($items)));
};
$indexOf = static function (mixed $id) use (&$canned): ?int {
    foreach ($canned as $i => $item) {
        if ((int)$item['id'] === (int)$id) {
            return $i;
        }
    }

    return null;
};
$forced = $state['replies'][(string)$action] ?? null;
$session = is_string($request['session'] ?? null) ? $request['session'] : '';

if (is_array($forced)) {
    $response = $forced;
} elseif ($action === 'session_history') {
    $response = ['ok' => true, 'entries' => [], 'next_before' => null, 'has_more' => false];
} elseif ($action === 'bulk_check') {
    $response = $state['check_reply'] ?? ['ok' => true, 'rows' => array_map($check, array_values(array_unique(array_map('strval', (array)($request['sessions'] ?? [])))))];
} elseif ($action === 'bulk_send') {
    $countPath = $statePath . '.sends';
    $counts = is_file($countPath) ? (json_decode((string)file_get_contents($countPath), true) ?: []) : [];
    $n = (int)($counts[$session] ?? 0);
    $counts[$session] = $n + 1;
    file_put_contents($countPath, json_encode($counts));
    $script = $state['send'][$session] ?? null;

    if (is_array($script) && $script !== []) {
        $response = $script[min($n, count($script) - 1)];
    } else {
        $row = $check($session);
        $reason = in_array($row['reason'], ['gone', 'read_only'], true) ? $row['reason'] : ($row['state'] === 'working' && empty($request['include_working']) ? 'working' : null);
        $outcome = $reason !== null ? 'skipped' : (in_array($row['state'], ['working', 'blocked'], true) ? 'queued' : 'sent');
        $response = ['ok' => $reason === null, 'outcome' => $outcome, 'reason' => $reason, 'message' => $reason === null ? 'Message sent' : 'Skipped', 'resent' => false, 'first_refusal' => null];
    }
} elseif ($action === 'canned_list') {
    $response = ['ok' => true, 'items' => array_values($canned)];
} elseif ($action === 'canned_save') {
    $text = trim((string)($request['text'] ?? ''));
    $name = trim((string)($request['name'] ?? ''));
    $name = $name !== '' ? $name : mb_substr(trim(explode("\n", $text)[0]), 0, 60);
    $id = $request['id'] ?? null;
    $at = $id === null || $id === '' ? null : $indexOf($id);

    // As the real host: a name that is sent must not be empty; leave the key out to get the default.
    $emptyName = array_key_exists('name', $request) && trim((string)$request['name']) === '';

    if ($text === '' || $emptyName || ($id !== null && $id !== '' && $at === null)) {
        $response = ['ok' => false, 'message' => 'Refused by the fake host'];
    } else {
        $item = ['id' => $at !== null ? (int)$canned[$at]['id'] : max([0, ...array_map(static fn (array $c): int => (int)$c['id'], $canned)]) + 1, 'name' => $name, 'text' => $text, 'include_recipients' => !empty($request['include_recipients'])];
        $canned[$at ?? count($canned)] = $item;
        $store($canned);
        $response = ['ok' => true, 'item' => $item];
    }
} elseif ($action === 'canned_move') {
    $at = $indexOf($request['id'] ?? 0);

    if ($at === null) {
        $response = ['ok' => false, 'message' => 'Unknown saved message'];
    } else {
        $to = $at + (($request['direction'] ?? '') === 'up' ? -1 : 1);

        if (isset($canned[$to])) {
            [$canned[$at], $canned[$to]] = [$canned[$to], $canned[$at]];
            ksort($canned);
            $store($canned);
        }

        $response = ['ok' => true, 'items' => array_values($canned)];
    }
} else {
    $at = $indexOf($request['id'] ?? 0);

    if ($at === null) {
        $response = ['ok' => false, 'message' => 'Unknown saved message'];
    } else {
        unset($canned[$at]);
        $store($canned);
        $response = ['ok' => true];
    }
}

echo json_encode($response);
