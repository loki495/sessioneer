<?php
declare(strict_types=1);

/**
 * Stand-in for the host agent for the Project status page tests: answers project_status and project_timeline from the
 * scenario file named by PS_UI_SCENARIO (JSON: {"status": <reply>, "timelines": {<key>: <reply>}}, rewritten by the test
 * between requests), logs every request (one JSON line) to PS_UI_LOG, and hands every other action to the canned agent
 * the other UI tests use, so the dashboard still renders around it.
 */

$input = (string)stream_get_contents(STDIN);
$request = json_decode($input, true);
$action = (string)($request['action'] ?? '');

if ($action === 'project_status' || $action === 'project_timeline') {
    file_put_contents((string)getenv('PS_UI_LOG'), json_encode($request) . "\n", FILE_APPEND);
    $scenario = json_decode((string)@file_get_contents((string)getenv('PS_UI_SCENARIO')), true);
    $scenario = is_array($scenario) ? $scenario : [];

    if ($action === 'project_status') {
        echo json_encode($scenario['status'] ?? ['ok' => false, 'message' => 'No scenario']);
    } else {
        echo json_encode($scenario['timelines'][(string)($request['project'] ?? '')] ?? ['ok' => false, 'message' => 'Unknown project']);
    }

    exit;
}

$process = proc_open(['php', __DIR__ . '/canned_agent.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
fwrite($pipes[0], $input);
fclose($pipes[0]);
echo (string)stream_get_contents($pipes[1]);
fclose($pipes[1]);
fclose($pipes[2]);
proc_close($process);
