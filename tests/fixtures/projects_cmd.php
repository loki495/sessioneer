<?php
declare(strict_types=1);

/**
 * Stand-in for SESSIONEER_PROJECTS_CMD and SESSIONEER_PROJECTS_SUMMARY_CMD in
 * test_project_status_dibs.php. Prints the file named by PROJECTS_STUB_STDOUT (raw), exits with
 * PROJECTS_STUB_EXIT (default 0), and first sleeps PROJECTS_STUB_SLEEP seconds when set. Appends its
 * full argv as one JSON line to PROJECTS_STUB_LOG, so a test can prove which arguments the command
 * received. Touches nothing else.
 */

$log = (string)getenv('PROJECTS_STUB_LOG');
if ($log !== '') {
    file_put_contents($log, json_encode($argv) . "\n", FILE_APPEND);
}
$sleep = (int)getenv('PROJECTS_STUB_SLEEP');
if ($sleep > 0) {
    sleep($sleep);
}
echo (string)@file_get_contents((string)getenv('PROJECTS_STUB_STDOUT'));
exit((int)getenv('PROJECTS_STUB_EXIT'));
