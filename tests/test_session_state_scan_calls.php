<?php

declare(strict_types=1);

/**
 * HostAgent\Services\SessionStateService::scan_calls() (ledger step 12): every commit and recognised test
 * run in a list of finished shell calls, in call order, using the same extractors as the last_commit and
 * last_test fields (whose behaviour the test_session_state*.php files keep pinned).
 *
 * Input: list<array{command: string, output: string, ok: ?bool}>, oldest first.
 * Output: ['commits' => list<array{sha, subject}>, 'tests' => list<array{command, ok}>].
 *
 * Groups:
 *  - A1 API: public static, no calls gives two empty lists, the two keys only.
 *  - A2 commits: `[branch sha] subject` (slash branch, root-commit, detached HEAD), several calls in order,
 *    a chained command, a commit command whose output has no summary line, a non-commit command
 *    that prints a bracket line, rtk `ok <sha>`.
 *  - A3 tests: the recognised commands with their ok, call order across calls, non-test commands, a quoted
 *    mention, a command in a chain, a heredoc command (no crash).
 *  - A4 unknown status (ok null): a commit is still found from its summary line. How a test of unknown status
 *    is reported is not pinned here (the Contract leaves it to the extractor; see test_ledger_results_extractor.php).
 *  - A5 mixed: commits and tests from one list keep their own call order.
 *
 * Pure function over arrays: no store, no process. Deduplication and the 50/20 caps belong to the
 * ResultsExtractor (test_ledger_results_extractor.php), not to this scan.
 */

require __DIR__ . '/lib/session_state.php';

use HostAgent\Services\SessionStateService;

function scan(array $calls): mixed
{
    if (!method_exists(SessionStateService::class, 'scan_calls')) {
        return ['<error>' => 'SessionStateService::scan_calls does not exist'];
    }
    try {
        return SessionStateService::scan_calls($calls);
    } catch (Throwable $e) {
        return ['<error>' => $e::class . ': ' . $e->getMessage()];
    }
}

function call(string $command, string $output, ?bool $ok = true): array
{
    return ['command' => $command, 'output' => $output, 'ok' => $ok];
}

/** @return list<string> shas of the commits of a scan result */
function shas(mixed $r): array
{
    return is_array($r) && is_array($r['commits'] ?? null) ? array_map(static fn (array $c): string => (string) $c['sha'], $r['commits']) : ['<error>'];
}

echo "A1: API\n";
assert_true(method_exists(SessionStateService::class, 'scan_calls'), 'SessionStateService::scan_calls exists');
if (method_exists(SessionStateService::class, 'scan_calls')) {
    $m = new ReflectionMethod(SessionStateService::class, 'scan_calls');
    assert_true($m->isStatic() && $m->isPublic(), 'scan_calls() is public static');
    assert_equal(1, $m->getNumberOfRequiredParameters(), 'it needs only the list of calls (an optional extra parameter is the implementer\'s choice)');
}
assert_equal(['commits' => [], 'tests' => []], scan([]), 'no calls: two empty lists');
assert_equal(['commits' => [], 'tests' => []], scan([call('ls -la', 'total 0'), call('echo hi', 'hi')]), 'calls with neither commit nor test: two empty lists');

echo "A2: commits\n";
$r = scan([call("git commit -m 'Subject'", "[main abc1234] Subject\n 1 file changed, 2 insertions(+)")]);
assert_equal(['commits' => [['sha' => 'abc1234', 'subject' => 'Subject']], 'tests' => []], $r, 'one commit: sha and subject');
assert_equal(['commits', 'tests'], is_array($r) ? array_keys($r) : $r, 'exactly the two keys, commits first');
$r = scan([
    call("git commit -m 'one'", '[feature/x 1111111] First'),
    call("git commit -m 'two'", '[main (root-commit) 2222222] Second'),
    call("git commit -m 'three'", '[detached HEAD 3333333] Third'),
    call("git add . && git commit -m 'four'", '[main 4444444] Fourth'),
    call("git -C /repo commit -m 'five'", '[main 5555555abc] Fifth with a longer sha'),
]);
assert_equal([
    ['sha' => '1111111', 'subject' => 'First'],
    ['sha' => '2222222', 'subject' => 'Second'],
    ['sha' => '3333333', 'subject' => 'Third'],
    ['sha' => '4444444', 'subject' => 'Fourth'],
    ['sha' => '5555555abc', 'subject' => 'Fifth with a longer sha'],
], is_array($r) ? ($r['commits'] ?? null) : $r, 'every commit, in call order, branch forms and chains included');
$r = scan([
    call('git status', '[main 6666666] looks like a summary but is not a commit command'),
    call("git commit -m 'x'", "Exit code 1\nnothing to commit", false),
    call("git commit -m 'y'", 'hook output without a summary line'),
]);
assert_equal([], is_array($r) ? ($r['commits'] ?? null) : $r, 'a non-commit command, a failed commit and an output without the summary line add nothing');
$r = scan([call("rtk git commit -m 'z'", 'ok 7777777')]);
assert_equal(['7777777'], shas($r), 'rtk output `ok <sha>` records the sha');
$r = scan([call("git commit -m 'same'", '[main 8888888] Same'), call("git commit -m 'same again'", '[main 8888888] Same')]);
assert_equal(['8888888', '8888888'], shas($r), 'the scan itself does not deduplicate: every commit call is reported');

echo "A3: tests\n";
$r = scan([
    call('bash tests/run.sh --bail', 'passed', true),
    call('php tests/test_x.php', 'FAIL', false),
    call('composer phpstan', 'No errors', true),
    call('vendor/bin/pest', 'ok', true),
    call('npm run typecheck', 'errors', false),
    call('ls tests/', 'test_x.php', true),
]);
assert_equal([
    ['command' => 'bash tests/run.sh --bail', 'ok' => true],
    ['command' => 'php tests/test_x.php', 'ok' => false],
    ['command' => 'composer phpstan', 'ok' => true],
    ['command' => 'vendor/bin/pest', 'ok' => true],
    ['command' => 'npm run typecheck', 'ok' => false],
], is_array($r) ? ($r['tests'] ?? null) : $r, 'recognised test commands with their ok, in call order; ls tests/ is not a test');
$r = scan([call('echo "tests/run.sh"', 'tests/run.sh'), call("echo 'composer phpstan'", 'x'), call("cat <<'EOF'\ntests/run.sh\nEOF", 'tests/run.sh')]);
assert_equal(['commits' => [], 'tests' => []], $r, 'a quoted or heredoc mention is not a test run');
$r = scan([call('cd /repo && php tests/test_chain.php', 'fine', true)]);
assert_equal([['command' => 'php tests/test_chain.php', 'ok' => true]], is_array($r) ? ($r['tests'] ?? null) : $r, 'a test after && is found and named by its own command');

echo "A4: unknown status (ok null)\n";
$r = scan([call("git commit -m 'u'", '[main 9999999] Unknown status', null)]);
assert_equal(['9999999'], shas($r), 'a commit with unknown status is still found from its summary line');

echo "A5: mixed calls keep call order per list\n";
$r = scan([
    call('tests/run.sh', 'ok', true),
    call("git commit -m 'a'", '[main aaaaaaa] A', true),
    call('php tests/test_y.php', 'bad', false),
    call("git commit -m 'b'", '[main bbbbbbb] B', true),
]);
assert_equal(['aaaaaaa', 'bbbbbbb'], shas($r), 'commits in order');
assert_equal(['tests/run.sh', 'php tests/test_y.php'], is_array($r) ? array_map(static fn (array $t): string => $t['command'], $r['tests'] ?? []) : $r, 'tests in order');

test_exit();
