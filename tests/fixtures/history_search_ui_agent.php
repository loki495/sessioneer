<?php
declare(strict_types=1);

/**
 * Stand-in for the host agent for the History search page tests: answers history_search from the scenario file named
 * by HS_UI_SCENARIO (the JSON reply, rewritten by the test between requests), logs every history_search request (one
 * JSON line) to HS_UI_LOG, and hands every other action to the canned agent the other UI tests use, so the dashboard
 * still renders around it.
 */

$input = (string)stream_get_contents(STDIN);
$request = json_decode($input, true);
$action = (string)($request['action'] ?? '');

if ($action === 'history_search') {
    file_put_contents((string)getenv('HS_UI_LOG'), json_encode($request) . "\n", FILE_APPEND);
    $scenario = json_decode((string)@file_get_contents((string)getenv('HS_UI_SCENARIO')), true);
    echo json_encode(is_array($scenario) ? $scenario : ['ok' => false, 'message' => 'No scenario']);

    exit;
}

$process = proc_open(['php', __DIR__ . '/canned_agent.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
fwrite($pipes[0], $input);
fclose($pipes[0]);
echo (string)stream_get_contents($pipes[1]);
fclose($pipes[1]);
fclose($pipes[2]);
proc_close($process);
