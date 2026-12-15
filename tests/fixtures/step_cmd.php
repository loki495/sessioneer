<?php
declare(strict_types=1);

/**
 * Stand-in for SESSIONEER_STEP_CMD in the resume-packet tests. Prints the file named by STEP_STUB_STDOUT
 * (raw), exits with STEP_STUB_EXIT (default 0), and first sleeps STEP_STUB_SLEEP seconds when set. Appends
 * "<extra argc>\t<first argument>" to STEP_STUB_LOG, so a test can prove the command got the step id as
 * its one argument and was not run at all when it should not have been. Touches nothing else.
 */

$log = (string)getenv('STEP_STUB_LOG');
if ($log !== '') {
    file_put_contents($log, (count($argv) - 1) . "\t" . ($argv[1] ?? '') . "\n", FILE_APPEND);
}
$sleep = (int)getenv('STEP_STUB_SLEEP');
if ($sleep > 0) {
    sleep($sleep);
}
echo (string)@file_get_contents((string)getenv('STEP_STUB_STDOUT'));
exit((int)getenv('STEP_STUB_EXIT'));
