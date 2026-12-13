<?php
declare(strict_types=1);

/**
 * Stand-in for SESSIONEER_CLAIMS_CMD in test_dropped_service.php. DROPPED_CLAIMS_SPEC names a JSON file
 * {"default": {"stdout": "...", "exit": 0}, "ids": {"<conversation id>": {"stdout": "...", "exit": 0}}};
 * the answer for $argv[1] is its "ids" entry, else "default". Every call appends "<id>\t<extra argc>" to
 * DROPPED_CLAIMS_LOG. Touches nothing else.
 */

$id = $argv[1] ?? '';
$spec = json_decode((string)file_get_contents((string)getenv('DROPPED_CLAIMS_SPEC')), true);
file_put_contents((string)getenv('DROPPED_CLAIMS_LOG'), $id . "\t" . (count($argv) - 2) . "\n", FILE_APPEND);
$answer = $spec['ids'][$id] ?? $spec['default'];
echo $answer['stdout'];
exit($answer['exit'] ?? 0);
