<?php
declare(strict_types=1);

/**
 * Stand-in for BOTH SESSIONEER_PROJECTS_CMD (`--area=A --group=G`) and SESSIONEER_PROJECTS_SUMMARY_CMD
 * (`--area=A --group=G --days=D`) in test_project_status_service.php and test_project_status_actions.php.
 *
 * PSTATUS_SPEC names a JSON file {"tasks": {"<group>": <payload>}, "summary": {"<group>": <payload>},
 * "exit": {"tasks": 0, "summary": 0}, "sleep": 0}. A payload that is a string is printed raw, anything
 * else is printed as JSON; a group with no entry exits 1 with no output (what Dibs does for an unknown
 * group). Every call appends "<tasks|summary> <group> <argv json>" to PSTATUS_LOG. Touches nothing else.
 */

$opts = [];
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--([a-z]+)=(.*)$/', $arg, $m) === 1) {
        $opts[$m[1]] = $m[2];
    }
}

$mode = isset($opts['days']) ? 'summary' : 'tasks';
$group = (string)($opts['group'] ?? '');
file_put_contents((string)getenv('PSTATUS_LOG'), $mode . ' ' . $group . ' ' . json_encode($argv) . "\n", FILE_APPEND);

$spec = json_decode((string)file_get_contents((string)getenv('PSTATUS_SPEC')), true);
$sleep = (int)($spec['sleep'] ?? 0);
if ($sleep > 0) {
    sleep($sleep);
}

$exit = (int)($spec['exit'][$mode] ?? 0);
if (!array_key_exists($group, $spec[$mode] ?? [])) {
    exit(1);
}

$payload = $spec[$mode][$group];
echo is_string($payload) ? $payload : json_encode($payload);
exit($exit);
