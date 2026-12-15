<?php
declare(strict_types=1);

/**
 * Stand-in for the four Dibs commands `--adopt` reads (SESSIONEER_STEP_CMD, SESSIONEER_LIVE_CLAIMS_CMD,
 * SESSIONEER_DROPPED_CMD, SESSIONEER_CLAIMS_CMD). Run as `php adopt_stub.php SPEC LOG [ID]`: SPEC is a JSON
 * file {"default": {"stdout": "...", "exit": 0, "sleep": 0}, "ids": {"<ID>": {...same keys...}}} and the
 * answer is its "ids" entry for ID (the step id or conversation id the host appended), else "default".
 * Every call appends "<number of arguments after LOG>\t<ID>" to LOG, so a test can prove how often each
 * command ran, with which id, and that a command that takes no argument got none. Touches nothing else.
 */

$spec = json_decode((string)file_get_contents($argv[1]), true);
$id = $argv[3] ?? '';
file_put_contents($argv[2], (count($argv) - 3) . "\t" . $id . "\n", FILE_APPEND);
$answer = $spec['ids'][$id] ?? $spec['default'];
if ((int)($answer['sleep'] ?? 0) > 0) {
    sleep((int)$answer['sleep']);
}
echo $answer['stdout'];
exit((int)($answer['exit'] ?? 0));
