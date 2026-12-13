<?php
declare(strict_types=1);

/**
 * Stand-in for SESSIONEER_DROPPED_CMD in test_dropped_service.php. Prints the file named by
 * DROPPED_STUB_STDOUT (raw), exits with DROPPED_STUB_EXIT (default 0), and first sleeps
 * DROPPED_STUB_SLEEP seconds when set. Appends its argument count to DROPPED_STUB_LOG, so a test can
 * prove the command was run with no arguments. Touches nothing else.
 */

$log = (string)getenv('DROPPED_STUB_LOG');
if ($log !== '') {
    file_put_contents($log, (count($argv) - 1) . "\n", FILE_APPEND);
}
$sleep = (int)getenv('DROPPED_STUB_SLEEP');
if ($sleep > 0) {
    sleep($sleep);
}
echo (string)@file_get_contents((string)getenv('DROPPED_STUB_STDOUT'));
exit((int)getenv('DROPPED_STUB_EXIT'));
