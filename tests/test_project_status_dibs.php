<?php
declare(strict_types=1);

/**
 * HostAgent\Services\ProjectStatus\DibsReader: tasks(), summary() and read(), the read-only bridge from
 * a Dibs group to the project status page. Both Dibs commands (SESSIONEER_PROJECTS_CMD and
 * SESSIONEER_PROJECTS_SUMMARY_CMD) are stood in for by tests/fixtures/projects_cmd.php, fed from a
 * synthetic copy of the real `todo:agent:list --area --group` shape (tests/fixtures/dibs_todo_list_group.json).
 * Each command gets its own stdout file and log through an `env` prefix, so one test can serve two
 * different answers. Everything lives in an isolated temp root. Never touches tmux, docker, the network
 * or a real Dibs, and the reader itself must write nothing.
 */

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/lib/assert.php';

use HostAgent\Services\ProjectStatus\DibsReader;

$root = realpath(sys_get_temp_dir()) . '/sessioneer-test-project-status-dibs-' . bin2hex(random_bytes(6));
mkdir($root . '/home', 0700, true);
foreach ([
    'HOME' => $root . '/home', 'HOME_ROOT' => $root . '/home',
    'SESSIONS_SQLITE_FILE' => $root . '/sessions.sqlite', 'PUSH_SQLITE_FILE' => $root . '/push.sqlite',
    'SIDECAR_DIR' => $root . '/sidecars', 'CACHE_DIR' => $root . '/cache',
    'TMUX_SOCKET' => $root . '/tmux.sock', 'CLAUDE_HEADLESS_SOCKET' => $root . '/mgr.sock',
    'CLAUDE_BIN' => '/nonexistent/claude', 'CODEX_BIN' => '/nonexistent/codex',
] as $key => $value) {
    putenv("{$key}={$value}");
}
foreach (['SESSIONEER_SELF', 'CODEX_THREAD_ID', 'CLAUDE_CONFIG_DIR', 'SESSIONEER_PROJECTS_CMD',
    'SESSIONEER_PROJECTS_SUMMARY_CMD', 'SESSIONEER_PROJECTS_TIMEOUT_SECONDS'] as $key) {
    putenv($key);
}
register_shutdown_function(static fn () => exec('rm -rf ' . escapeshellarg($root)));

$fixturePath = __DIR__ . '/fixtures/dibs_todo_list_group.json';
$fixtureHash = hash_file('sha256', $fixturePath);
/** @var array{tasks: list<array<string, mixed>>, sync: string} $fixture */
$fixture = json_decode((string)file_get_contents($fixturePath), true, 512, JSON_THROW_ON_ERROR);

/** Runs a DibsReader method; a missing class gives a result no assertion accepts, never a fatal. */
function dr(string $method, int ...$args): array
{
    if (!class_exists(DibsReader::class)) {
        return ['ok' => 'class HostAgent\\Services\\ProjectStatus\\DibsReader is missing'];
    }

    return DibsReader::$method(...$args);
}

/** Points one of the two commands at the stub, with its own stdout file, log and optional exit/sleep. */
function set_cmd(string $which, array|string|null $payload, int $exit = 0, int $sleep = 0): void
{
    global $root;
    $envName = $which === 'tasks' ? 'SESSIONEER_PROJECTS_CMD' : 'SESSIONEER_PROJECTS_SUMMARY_CMD';
    if ($payload === null) {
        putenv($envName);

        return;
    }
    file_put_contents("{$root}/{$which}.out", is_string($payload) ? $payload : json_encode($payload));
    @unlink("{$root}/{$which}.log");
    $parts = ['env', "PROJECTS_STUB_STDOUT={$root}/{$which}.out", "PROJECTS_STUB_LOG={$root}/{$which}.log", "PROJECTS_STUB_EXIT={$exit}"];
    if ($sleep > 0) {
        $parts[] = "PROJECTS_STUB_SLEEP={$sleep}";
    }
    $parts[] = PHP_BINARY;
    $parts[] = __DIR__ . '/fixtures/projects_cmd.php';
    putenv($envName . '=' . implode(' ', array_map('escapeshellarg', $parts)));
}

/** @return list<list<string>> every argv the stub logged for $which, oldest first */
function logged_argv(string $which): array
{
    global $root;
    $rows = [];
    foreach (explode("\n", (string)@file_get_contents("{$root}/{$which}.log")) as $line) {
        if ($line !== '') {
            $rows[] = json_decode($line, true);
        }
    }

    return $rows;
}

/** @param list<array<string, mixed>> $tasks */
function tasks_payload(array $tasks): array
{
    return ['tasks' => $tasks, 'sync' => '2026-12-13T18:00:00+00:00'];
}

/** A well-formed kept row (member of group 19) with overrides; the shape a mutation test starts from. */
function good_row(int $id, array $over = []): array
{
    return $over + [
        'id' => $id, 'number' => $id, 'title' => "Synthetic {$id}", 'state' => 'OPEN', 'temporary' => false,
        'modifiedAt' => 'Dec 13, 2026', 'closedAt' => null, 'parent' => null, 'remoteParent' => null,
        'container' => false, 'knowledge' => false,
        'memberships' => [['area' => 2, 'title' => 'Personal Projects', 'groupId' => 19, 'group' => 'Sample',
            'priority' => null, 'status' => null, 'color' => '#3b82f6', 'planned' => null, 'due' => null]],
        'labels' => [], 'context' => false, 'virtual' => false, 'claim' => null,
    ];
}

/** A key value; the string missing only when the key is absent, because null is a real answer. */
function fld(mixed $row, string $key): mixed
{
    return is_array($row) && array_key_exists($key, $row) ? $row[$key] : 'missing';
}

/** @return array<int, array<string, mixed>> the ok result's tasks keyed by id */
function by_id(array $result): array
{
    $rows = [];
    foreach ($result['tasks'] ?? [] as $row) {
        $rows[$row['id']] = $row;
    }

    return $rows;
}

/** A failure is exactly ['ok' => false, 'message' => non-empty string], never a 'tasks' key. */
function assert_failed(array $result, string $label, ?string $needle = null): void
{
    assert_equal(false, $result['ok'] ?? null, "{$label}: ok is false");
    $keys = array_keys($result);
    sort($keys);
    assert_equal(['message', 'ok'], $keys, "{$label}: exactly the keys ok and message (no partial data)");
    $message = $result['message'] ?? null;
    assert_true(is_string($message) && $message !== '', "{$label}: message is a non-empty string");
    if ($needle !== null) {
        assert_contains($needle, is_string($message) ? $message : '', "{$label}: message mentions {$needle}");
    }
}

/** Every path under $dir with its mtime and size, to prove the reader wrote nothing. */
function tree_snapshot(string $dir): array
{
    $snapshot = [];
    $iter = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($iter as $file) {
        $snapshot[$file->getPathname()] = $file->getMTime() . ':' . $file->getSize();
    }
    ksort($snapshot);

    return $snapshot;
}

echo "Class under test\n";
assert_true(class_exists(DibsReader::class), 'HostAgent\\Services\\ProjectStatus\\DibsReader exists and autoloads');

echo "tasks(): the real-shape fixture\n";
set_cmd('tasks', $fixture);
$result = dr('tasks', 2, 19);
assert_equal(true, $result['ok'] ?? null, 'a valid listing succeeds');
assert_equal(['ok', 'tasks'], array_keys($result), 'a success carries exactly ok and tasks');
$rows = by_id($result);
assert_equal([101, 102, 103, 104, 105, 106, 107, 108, 109, 110], array_keys($rows), 'virtual, context and other-group rows are dropped; the rest keep their order');
assert_equal(true, array_is_list($result['tasks'] ?? [1 => 'x']), 'tasks is a list');
$argvs = logged_argv('tasks');
assert_equal(1, count($argvs), 'the command ran once');
$argv = $argvs[0] ?? [];
assert_equal(['--area=2', '--group=19'], array_slice($argv, -2), 'the command received --area=2 and --group=19 as its last arguments');
assert_equal(3, count($argv), 'and nothing else (script path plus those two)');
assert_equal(
    ['id', 'number', 'title', 'state', 'labels', 'parent', 'container', 'temporary', 'modified_at', 'closed_at', 'status', 'planned', 'due', 'claim'],
    array_keys($rows[101] ?? []),
    'a task has exactly the contract keys, in order'
);
assert_equal(
    ['id' => 101, 'number' => 1, 'title' => 'Sample plan', 'state' => 'OPEN', 'labels' => ['plan'], 'parent' => null, 'container' => true,
        'temporary' => false, 'modified_at' => 'Dec 13, 2026', 'closed_at' => null, 'status' => null, 'planned' => null, 'due' => null, 'claim' => null],
    $rows[101] ?? null,
    'the plan row is mapped field by field'
);
assert_equal(101, fld($rows[102] ?? null, 'parent'), 'plan child one points at the plan');
assert_equal(101, fld($rows[103] ?? null, 'parent'), 'plan child two points at the plan');
assert_equal(['bug'], fld($rows[104] ?? null, 'labels'), 'the bug label is kept');
assert_equal(['feature request'], fld($rows[105] ?? null, 'labels'), 'a label with a space is kept as written');
assert_equal('2026-12-20', fld($rows[105] ?? null, 'planned'), 'planned comes from the requested group membership, not the first membership');
assert_equal(null, fld($rows[105] ?? null, 'status'), 'status comes from the requested group membership (the other group had one)');
assert_equal(null, fld($rows[105] ?? null, 'due'), 'due comes from the requested group membership');
assert_equal('In Progress', fld($rows[106] ?? null, 'status'), 'an In Progress status is kept');
assert_equal(null, fld($rows[106] ?? null, 'planned'), 'planned of another membership does not leak in');
assert_equal('2026-12-31', fld($rows[110] ?? null, 'due'), 'due is mapped');
assert_equal(null, fld($rows[110] ?? null, 'number'), 'a null number stays null');
assert_equal(null, fld($rows[110] ?? null, 'modified_at'), 'a null modifiedAt stays null');
assert_equal(true, fld($rows[108] ?? null, 'temporary'), 'temporary is mapped');
assert_equal('CLOSED', fld($rows[109] ?? null, 'state'), 'a closed task keeps state CLOSED');
assert_equal('Dec 12, 2026', fld($rows[109] ?? null, 'closed_at'), 'closed_at is mapped');
assert_equal(false, fld($rows[101] ?? null, 'temporary'), 'temporary false stays false');

echo "tasks(): claims\n";
assert_equal(
    ['agent' => 'claude', 'conversation_id' => '7ed4c52d-c00f-43aa-ad98-f076da7c8d45', 'expired' => false, 'alive' => true],
    fld($rows[106] ?? null, 'claim'),
    'a live claim gives agent, conversation id, expired false, alive true'
);
assert_equal(
    ['agent' => 'codex', 'conversation_id' => '019b0000-aaaa-bbbb-cccc-000000000001', 'expired' => true, 'alive' => false],
    fld($rows[107] ?? null, 'claim'),
    'an expired, non-alive claim maps expired true and alive false'
);
assert_equal(
    ['agent' => 'claude', 'conversation_id' => null, 'expired' => false, 'alive' => false],
    fld($rows[108] ?? null, 'claim'),
    'an agentName with one colon part gives the agent and a null conversation id'
);
assert_equal(null, fld($rows[104] ?? null, 'claim'), 'no claim stays null');
$claimCases = [
    'claude:Some session' => ['claude', null],
    'claude:Some session:not valid!' => ['claude', null],
    'claude:Some session:abc_DEF-1.2' => ['claude', 'abc_DEF-1.2'],
    'claude:A:B:conv-9' => ['claude', 'conv-9'],
    'claude:Some session:' => ['claude', null],
];
foreach ($claimCases as $name => [$agent, $conv]) {
    set_cmd('tasks', tasks_payload([good_row(1, ['claim' => ['agentName' => $name, 'isExpired' => false, 'isCurrentlyAlive' => true, 'displayAlive' => true]])]));
    $claim = (by_id(dr('tasks', 2, 19))[1] ?? [])['claim'] ?? 'missing';
    assert_equal(['agent' => $agent, 'conversation_id' => $conv, 'expired' => false, 'alive' => true], $claim, "claim agentName '{$name}' parses to agent {$agent}, conversation " . var_export($conv, true));
}

echo "tasks(): which rows are dropped\n";
set_cmd('tasks', tasks_payload([
    good_row(1),
    good_row(2, ['virtual' => true]),
    good_row(3, ['context' => true]),
    good_row(4, ['memberships' => [['area' => 2, 'groupId' => 8, 'status' => null, 'planned' => null, 'due' => null]]]),
    good_row(5, ['memberships' => []]),
    good_row(6),
]));
assert_equal([1, 6], array_keys(by_id(dr('tasks', 2, 19))), 'virtual, context, other-group and no-membership rows are dropped');
set_cmd('tasks', tasks_payload([good_row(7)]));
assert_equal([], array_keys(by_id(dr('tasks', 2, 20))), 'asking for another group keeps nothing from a group-19 row');
assert_equal(true, dr('tasks', 2, 20)['ok'] ?? null, 'and that is still a success with an empty list');
set_cmd('tasks', tasks_payload([]));
assert_equal(['ok' => true, 'tasks' => []], dr('tasks', 2, 19), 'an empty tasks list is a success');
set_cmd('tasks', tasks_payload([
    ['id' => 'group-19', 'virtual' => true, 'state' => 'weird', 'labels' => 5, 'memberships' => 'x'],
    ['id' => 'ctx', 'context' => true, 'state' => 5, 'labels' => 'x', 'claim' => 'junk'],
    good_row(8),
]));
assert_equal(['ok' => true, 'tasks' => [by_id(dr('tasks', 2, 19))[8] ?? null]], dr('tasks', 2, 19), 'malformed virtual and context rows are dropped without failing the call');

echo "tasks(): requested group selects status, planned and due\n";
set_cmd('tasks', tasks_payload([good_row(1, ['memberships' => [
    ['area' => 2, 'groupId' => 7, 'status' => 'Blocked', 'planned' => '2026-01-01', 'due' => '2026-01-02'],
    ['area' => 2, 'groupId' => 19, 'status' => 'In Progress', 'planned' => '2026-02-01', 'due' => '2026-02-02'],
]])]));
$one = by_id(dr('tasks', 2, 19))[1] ?? [];
assert_equal(['In Progress', '2026-02-01', '2026-02-02'], [fld($one, 'status'), fld($one, 'planned'), fld($one, 'due')], 'group 19 values are used');
$other = by_id(dr('tasks', 2, 7))[1] ?? [];
assert_equal(['Blocked', '2026-01-01', '2026-01-02'], [fld($other, 'status'), fld($other, 'planned'), fld($other, 'due')], 'group 7 values are used when 7 is asked for');
$argv = (logged_argv('tasks')[count(logged_argv('tasks')) - 1] ?? []);
assert_equal(['--area=2', '--group=7'], array_slice($argv, -2), 'a second call passes its own group');

echo "tasks(): failures return exactly ok false and a message\n";
set_cmd('tasks', null);
assert_failed(dr('tasks', 2, 19), 'command unset', 'SESSIONEER_PROJECTS_CMD');
putenv('SESSIONEER_PROJECTS_CMD=');
assert_failed(dr('tasks', 2, 19), 'command empty', 'SESSIONEER_PROJECTS_CMD');
set_cmd('tasks', $fixture, 1);
assert_failed(dr('tasks', 2, 19), 'command exits 1 even with valid output');
set_cmd('tasks', $fixture, 127);
assert_failed(dr('tasks', 2, 19), 'command exits 127');
foreach ([
    'empty output' => '',
    'whitespace only' => "  \n",
    'garbage' => 'not json at all',
    'truncated JSON' => '{"tasks":[',
    'a JSON string' => '"x"',
    'a JSON number' => '7',
    'JSON null' => 'null',
    'a JSON list' => '[1,2]',
    'object without tasks' => '{"sync":"2026-12-13T18:00:00+00:00"}',
    'tasks null' => '{"tasks":null}',
    'tasks a string' => '{"tasks":"x"}',
    'tasks an object' => '{"tasks":{"a":1}}',
    'tasks a number' => '{"tasks":3}',
] as $label => $out) {
    set_cmd('tasks', $out);
    assert_failed(dr('tasks', 2, 19), "output is {$label}");
}

echo "tasks(): one bad kept row fails the whole call\n";
$badKept = [
    'id is a string' => ['id' => '12'],
    'id is a float' => ['id' => 1.5],
    'id is null' => ['id' => null],
    'state is DONE' => ['state' => 'DONE'],
    'state is lower case' => ['state' => 'open'],
    'state is null' => ['state' => null],
    'labels is a string' => ['labels' => 'bug'],
    'labels holds an int' => ['labels' => ['bug', 3]],
    'labels is an object' => ['labels' => ['a' => 'bug']],
    'labels is null' => ['labels' => null],
    'claim is a string' => ['claim' => 'claude:x:y'],
    'claim is an empty list' => ['claim' => []],
    'claim has no agentName' => ['claim' => ['isExpired' => false, 'isCurrentlyAlive' => true]],
    'claim agentName is an int' => ['claim' => ['agentName' => 5, 'isExpired' => false, 'isCurrentlyAlive' => true]],
    'claim agentName is null' => ['claim' => ['agentName' => null, 'isExpired' => false, 'isCurrentlyAlive' => true]],
];
foreach ($badKept as $label => $over) {
    set_cmd('tasks', tasks_payload([good_row(1), good_row(2, $over), good_row(3)]));
    assert_failed(dr('tasks', 2, 19), "a kept row where {$label}, between two good rows");
}
$missingId = good_row(2);
unset($missingId['id']);
set_cmd('tasks', tasks_payload([good_row(1), $missingId]));
assert_failed(dr('tasks', 2, 19), 'a kept row with no id');
$missingState = good_row(2);
unset($missingState['state']);
set_cmd('tasks', tasks_payload([good_row(1), $missingState]));
assert_failed(dr('tasks', 2, 19), 'a kept row with no state');
$missingLabels = good_row(2);
unset($missingLabels['labels']);
set_cmd('tasks', tasks_payload([good_row(1), $missingLabels]));
assert_failed(dr('tasks', 2, 19), 'a kept row with no labels');

echo "tasks(): argument validation runs no command\n";
set_cmd('tasks', $fixture);
foreach ([[0, 19], [2, 0], [-1, 19], [2, -5], [0, 0]] as [$area, $group]) {
    $result = dr('tasks', $area, $group);
    assert_failed($result, "area {$area}, group {$group}");
    assert_equal([], logged_argv('tasks'), "area {$area}, group {$group}: the command was not run");
}
assert_equal(true, dr('tasks', 1, 1)['ok'] ?? null, 'area 1, group 1 is the smallest valid pair');
assert_equal(1, count(logged_argv('tasks')), 'and it ran the command');

echo "tasks(): a hung command is cut by the timeout\n";
set_cmd('tasks', $fixture, 0, 3);
putenv('SESSIONEER_PROJECTS_TIMEOUT_SECONDS=1');
$started = microtime(true);
$result = dr('tasks', 2, 19);
$elapsed = microtime(true) - $started;
assert_failed($result, 'a command sleeping 3s with a 1s timeout');
assert_true($elapsed < 5.0, 'the call returns within about 5 seconds (took ' . round($elapsed, 2) . 's)');
putenv('SESSIONEER_PROJECTS_TIMEOUT_SECONDS');

echo "summary(): the closed count and recent list\n";
$summaryOk = ['closed' => ['count' => 5, 'recent' => [
    ['id' => 201, 'title' => 'Sample closed one', 'closedAt' => '2026-12-12T10:00:00+00:00'],
    ['id' => 202, 'title' => 'Sample closed two', 'closedAt' => '2026-12-11T09:30:00+00:00'],
]]];
set_cmd('summary', $summaryOk);
$expectedSummary = ['ok' => true, 'closed_total' => 5, 'closed_recent' => [
    ['id' => 201, 'title' => 'Sample closed one', 'closed_at' => '2026-12-12T10:00:00+00:00'],
    ['id' => 202, 'title' => 'Sample closed two', 'closed_at' => '2026-12-11T09:30:00+00:00'],
]];
assert_equal($expectedSummary, dr('summary', 2, 19, 30), 'a valid answer is mapped, order preserved');
$argv = logged_argv('summary')[0] ?? [];
assert_equal(['--area=2', '--group=19', '--days=30'], array_slice($argv, -3), 'the command received --area, --group and --days');
assert_equal(4, count($argv), 'and nothing else');
set_cmd('summary', ['closed' => ['count' => 0, 'recent' => []]]);
assert_equal(['ok' => true, 'closed_total' => 0, 'closed_recent' => []], dr('summary', 2, 19, 7), 'zero closed is a success with an empty list');
assert_equal('--days=7', (logged_argv('summary')[0] ?? [])[3] ?? null, 'days is passed through');
set_cmd('summary', ['closed' => ['count' => 40, 'recent' => [['id' => 9, 'title' => 'Only one', 'closedAt' => '2026-12-12T10:00:00+00:00']]]]);
$result = dr('summary', 2, 19, 30);
assert_equal(40, $result['closed_total'] ?? null, 'the total may exceed the recent list length');
assert_equal(1, count($result['closed_recent'] ?? []), 'and the recent list is kept as given');
set_cmd('summary', $summaryOk + ['extra' => 'ignored']);
assert_equal($expectedSummary, dr('summary', 2, 19, 30), 'unknown top-level keys are ignored');

echo "summary(): days boundaries\n";
set_cmd('summary', $summaryOk);
foreach ([1, 90] as $days) {
    assert_equal(true, dr('summary', 2, 19, $days)['ok'] ?? null, "days {$days} is accepted");
}
set_cmd('summary', $summaryOk);
foreach ([0, 91, -1, 365] as $days) {
    assert_failed(dr('summary', 2, 19, $days), "days {$days}");
    assert_equal([], logged_argv('summary'), "days {$days}: the command was not run");
}
foreach ([[0, 19], [2, 0], [-3, 19]] as [$area, $group]) {
    assert_failed(dr('summary', $area, $group, 30), "summary area {$area}, group {$group}");
    assert_equal([], logged_argv('summary'), "summary area {$area}, group {$group}: the command was not run");
}

echo "summary(): failures return exactly ok false and a message\n";
set_cmd('summary', null);
assert_failed(dr('summary', 2, 19, 30), 'summary command unset', 'SESSIONEER_PROJECTS_SUMMARY_CMD');
putenv('SESSIONEER_PROJECTS_SUMMARY_CMD=');
assert_failed(dr('summary', 2, 19, 30), 'summary command empty', 'SESSIONEER_PROJECTS_SUMMARY_CMD');
set_cmd('summary', $summaryOk, 3);
assert_failed(dr('summary', 2, 19, 30), 'summary command exits 3');
$goodRow = ['id' => 1, 'title' => 'T', 'closedAt' => '2026-12-12T10:00:00+00:00'];
foreach ([
    'empty output' => '',
    'garbage' => 'nope',
    'a JSON string' => '"x"',
    'a JSON list' => '[1]',
    'no closed key' => '{"other":{"count":1,"recent":[]}}',
    'closed a string' => '{"closed":"x"}',
    'closed a list' => '{"closed":[1,2]}',
    'no count' => json_encode(['closed' => ['recent' => []]]),
    'count a string' => json_encode(['closed' => ['count' => '5', 'recent' => []]]),
    'count a float' => json_encode(['closed' => ['count' => 1.5, 'recent' => []]]),
    'count negative' => json_encode(['closed' => ['count' => -1, 'recent' => []]]),
    'count null' => json_encode(['closed' => ['count' => null, 'recent' => []]]),
    'no recent' => json_encode(['closed' => ['count' => 1]]),
    'recent null' => json_encode(['closed' => ['count' => 1, 'recent' => null]]),
    'recent a string' => json_encode(['closed' => ['count' => 1, 'recent' => 'x']]),
    'recent an object' => json_encode(['closed' => ['count' => 1, 'recent' => ['a' => $goodRow]]]),
    'a recent row that is a string' => json_encode(['closed' => ['count' => 2, 'recent' => [$goodRow, 'x']]]),
    'a recent id that is a string' => json_encode(['closed' => ['count' => 2, 'recent' => [$goodRow, ['id' => '2'] + $goodRow]]]),
    'a recent row without id' => json_encode(['closed' => ['count' => 2, 'recent' => [$goodRow, ['title' => 'T', 'closedAt' => 'x']]]]),
    'a recent title that is an int' => json_encode(['closed' => ['count' => 2, 'recent' => [$goodRow, ['title' => 4] + $goodRow]]]),
    'a recent row without closedAt' => json_encode(['closed' => ['count' => 2, 'recent' => [$goodRow, ['id' => 2, 'title' => 'T']]]]),
    'a recent closedAt that is an int' => json_encode(['closed' => ['count' => 2, 'recent' => [$goodRow, ['closedAt' => 5] + $goodRow]]]),
    'a recent closedAt that is null' => json_encode(['closed' => ['count' => 2, 'recent' => [$goodRow, ['closedAt' => null] + $goodRow]]]),
] as $label => $out) {
    set_cmd('summary', $out);
    assert_failed(dr('summary', 2, 19, 30), "summary output is {$label}");
}
set_cmd('summary', $summaryOk, 0, 3);
putenv('SESSIONEER_PROJECTS_TIMEOUT_SECONDS=1');
$started = microtime(true);
$result = dr('summary', 2, 19, 30);
$elapsed = microtime(true) - $started;
assert_failed($result, 'a summary command sleeping 3s with a 1s timeout');
assert_true($elapsed < 5.0, 'the summary call returns within about 5 seconds (took ' . round($elapsed, 2) . 's)');
putenv('SESSIONEER_PROJECTS_TIMEOUT_SECONDS');

echo "read(): both commands work\n";
set_cmd('tasks', $fixture);
set_cmd('summary', $summaryOk);
$result = dr('read', 2, 19, 30);
assert_equal(true, $result['ok'] ?? null, 'read succeeds');
assert_equal(['ok', 'tasks', 'closed'], array_keys($result), 'read carries ok, tasks and closed');
assert_equal(dr('tasks', 2, 19)['tasks'] ?? 'missing', $result['tasks'] ?? null, 'read tasks equal what tasks() returns');
assert_equal(
    ['available' => true, 'total' => 5, 'recent' => $expectedSummary['closed_recent'], 'message' => null],
    $result['closed'] ?? null,
    'closed is available with the total, the recent rows and no message'
);
assert_equal(['--area=2', '--group=19', '--days=30'], array_slice(logged_argv('summary')[0] ?? [], -3), 'read passes its days to the summary command');
assert_equal(['--area=2', '--group=19'], array_slice(logged_argv('tasks')[0] ?? [], -2), 'read passes area and group to the tasks command');

echo "read(): tasks fail\n";
set_cmd('tasks', $fixture, 1);
$result = dr('read', 2, 19, 30);
assert_failed($result, 'tasks command exits non-zero');
assert_equal(dr('tasks', 2, 19), $result, 'read returns the tasks() failure unchanged');
set_cmd('tasks', null);
assert_failed(dr('read', 2, 19, 30), 'tasks command unset', 'SESSIONEER_PROJECTS_CMD');
set_cmd('tasks', '{"tasks":"x"}');
assert_failed(dr('read', 2, 19, 30), 'tasks output has the wrong shape');
set_cmd('tasks', tasks_payload([good_row(1), good_row(2, ['state' => 'DONE'])]));
$result = dr('read', 2, 19, 30);
assert_failed($result, 'one bad kept row');
assert_true(!array_key_exists('closed', $result), 'a failed read has no closed key');
set_cmd('tasks', $fixture);
set_cmd('summary', $summaryOk);
foreach ([[0, 19, 30], [2, 0, 30]] as [$area, $group, $days]) {
    @unlink("{$root}/tasks.log");
    assert_failed(dr('read', $area, $group, $days), "read area {$area}, group {$group}");
    assert_equal([], logged_argv('tasks'), "read area {$area}, group {$group}: no command was run");
}

echo "read(): the summary fails, open tasks still come back flagged\n";
$expectedTasks = dr('tasks', 2, 19)['tasks'] ?? 'missing';
set_cmd('tasks', $fixture);
set_cmd('summary', $summaryOk, 1);
$summaryFailure = dr('summary', 2, 19, 30);
$result = dr('read', 2, 19, 30);
assert_equal(true, $result['ok'] ?? null, 'a failing summary command does not fail read');
assert_equal($expectedTasks, $result['tasks'] ?? null, 'the open tasks are intact');
assert_equal(
    ['available' => false, 'total' => null, 'recent' => [], 'message' => $summaryFailure['message'] ?? 'missing'],
    $result['closed'] ?? null,
    'closed is unavailable with the summary failure message'
);
assert_true(is_string($summaryFailure['message'] ?? null) && ($summaryFailure['message'] ?? '') !== '', 'and that message is a non-empty string');
set_cmd('summary', null);
$result = dr('read', 2, 19, 30);
assert_equal(true, $result['ok'] ?? null, 'an unset summary command does not fail read');
assert_equal(false, fld($result['closed'] ?? null, 'available'), 'closed is unavailable');
assert_equal(null, fld($result['closed'] ?? null, 'total'), 'with a null total');
assert_equal([], fld($result['closed'] ?? null, 'recent'), 'and no recent rows');
assert_contains('SESSIONEER_PROJECTS_SUMMARY_CMD', (string)(($result['closed'] ?? [])['message'] ?? ''), 'the message names the unset variable');
assert_equal($expectedTasks, $result['tasks'] ?? null, 'the open tasks are intact');
foreach (['garbage' => 'nope', 'wrong shape' => '{"closed":{"count":-2,"recent":[]}}'] as $label => $out) {
    set_cmd('summary', $out);
    $result = dr('read', 2, 19, 30);
    assert_equal(true, $result['ok'] ?? null, "summary output {$label}: read still succeeds");
    assert_equal(false, fld($result['closed'] ?? null, 'available'), "summary output {$label}: closed is unavailable");
    assert_true(is_string(($result['closed'] ?? [])['message'] ?? null) && ($result['closed']['message'] ?? '') !== '', "summary output {$label}: a message explains why");
}
set_cmd('summary', $summaryOk);
$result = dr('read', 2, 19, 0);
assert_equal(true, $result['ok'] ?? null, 'days 0 fails only the summary, so read still succeeds');
assert_equal(false, fld($result['closed'] ?? null, 'available'), 'and closed is unavailable');
set_cmd('summary', ['closed' => ['count' => 0, 'recent' => []]]);
$result = dr('read', 2, 19, 30);
assert_equal(['available' => true, 'total' => 0, 'recent' => [], 'message' => null], $result['closed'] ?? null, 'a zero total is still an available answer');

echo "Read-only: nothing is written\n";
assert_equal($fixtureHash, hash_file('sha256', $fixturePath), 'the fixture file is unchanged');
set_cmd('tasks', $fixture);
set_cmd('summary', $summaryOk);
$before = tree_snapshot($root);
$beforeFixtures = tree_snapshot(__DIR__ . '/fixtures');
dr('tasks', 2, 19);
dr('summary', 2, 19, 30);
dr('read', 2, 19, 30);
$writtenByStub = ['tasks.log', 'summary.log'];
$after = tree_snapshot($root);
$changed = array_keys(array_diff_assoc($after, $before) + array_diff_assoc($before, $after));
$changed = array_values(array_filter($changed, static fn (string $p): bool => !in_array(basename($p), $writtenByStub, true)));
assert_equal([], $changed, 'only the stub logs changed under the temp root');
assert_equal($beforeFixtures, tree_snapshot(__DIR__ . '/fixtures'), 'no fixture file changed');
$source = __DIR__ . '/../host-agent/lib/Services/ProjectStatus/DibsReader.php';
$code = is_file($source) ? (string)file_get_contents($source) : '';
assert_true($code !== '', 'the DibsReader source file exists');
assert_equal(
    [],
    array_values(array_filter(
        ['file_put_contents(', 'fopen(', 'unlink(', 'rename(', 'mkdir(', 'touch(', 'SqliteDb', 'shell_exec(', 'exec(', 'system(', 'passthru(', 'proc_open('],
        static fn (string $needle): bool => str_contains($code, $needle)
    )),
    'the source never writes files, opens a database or spawns outside ProcessRunner'
);
assert_contains('ProcessRunner', $code, 'processes run through ProcessRunner');

test_exit();
