<?php

declare(strict_types=1);

/**
 * HostAgent\History\ResultsExtractor::extract() and refresh() (ledger step 12): what a conversation
 * produced, read only from history.sqlite entries.
 *
 * Groups:
 *  - E0 API: both methods are public static; extract() of a conversation with no entries is null.
 *  - E1 Claude fixture through the real importer: the exact result (final message, one commit, one PR,
 *    two test runs with ok true/false, two Dibs calls, the errored and the show call left out,
 *    source_entries), and the transcript file is never read (deleted before extracting).
 *  - E2 Codex and OpenCode fixtures through the real importers: `cmd` calls, `Exit code: N` and JSON
 *    `exit_code` markers, ok null without a marker, a Dibs call with another spelling, bash from OpenCode.
 *  - E3 final_message: last assistant reply wins; none gives null; a later prompt, tool call or
 *    tool output never replaces it; paging past 500 entries still finds the last reply and the last commit.
 *  - E4 shell call pairing: Bash `command`, Codex `cmd`, output matched by tool_use_id (out of order,
 *    duplicated ids), a call with no output is ignored, malformed or non-string input is ignored.
 *  - E5 commits: `[branch sha] subject`, rtk `ok <sha>`, deduped by sha, oldest first, capped at 50, a
 *    failed commit without the line records none, trimmed output without the line records none.
 *  - E6 tests: every recognised command with ok from `Exit code N` / `Exit code: N` / JSON exit_code,
 *    ok true for claude and null for codex and opencode without a marker, order, cap of 20, a marker
 *    that is not leading does not count, non-test commands are not tests.
 *  - E7 PR URLs: only from the output of `gh pr create|merge|edit|ready|close|reopen`, other commands'
 *    URLs and non-PR URLs ignored, deduped, in order, several per output, capped at 20.
 *  - E8 Dibs: tool names dibs_todo_comment/complete/release in every separator spelling, error
 *    outputs skipped (top-level error key only), issueId required, show/claim not recorded, `at` is the
 *    call's, cap of 100.
 *  - E9 refresh(): writes what extract() returns, false with no ledger row or no entries, replaces on a
 *    second call, leaves other conversations alone; extraction is idempotent.
 *  - E10 isolation: entries of another agent or conversation never leak in.
 *
 * Isolated temp ledger, history and opencode.db; no real transcript, no network. Written before the
 * implementation: a missing class or method fails its checks instead of stopping the file.
 */

require __DIR__ . '/lib/ledger_results.php';

use HostAgent\History\ClaudeHistoryImporter;
use HostAgent\History\CodexHistoryImporter;
use HostAgent\History\HistoryStore;
use HostAgent\History\OpenCodeHistoryImporter;
use HostAgent\Stores\LaunchLedgerStore;

lr_root('ledger-results-extractor');
lr_assert_isolated();

$KEYS = ['commits', 'dibs', 'final_message', 'prs', 'source_entries', 'tests'];

/** The extract() result with only the keys the contract names, sorted; or the error marker array. */
$ex = static function (string $agent, string $id): mixed {
    $r = lr_extract($agent, $id);
    if (is_array($r) && !isset($r['<error>'])) {
        ksort($r);
    }

    return $r;
};

/** One field of extract(), or '<none>' when extract() did not return an array. */
$field = static function (string $agent, string $id, string $key) use ($ex): mixed {
    $r = $ex($agent, $id);

    return is_array($r) && array_key_exists($key, $r) ? $r[$key] : '<none>';
};

$n = 100;

echo "E0: API\n";
assert_true(lr_extractor_has('extract') && lr_extractor_has('refresh'), 'ResultsExtractor::extract and ::refresh exist');
foreach (['extract', 'refresh'] as $m) {
    if (lr_extractor_has($m)) {
        $rm = new ReflectionMethod(LR_EXTRACTOR, $m);
        assert_true($rm->isStatic() && $rm->isPublic(), "{$m}() is public static");
        assert_equal(2, $rm->getNumberOfParameters(), "{$m}() takes agent and id");
    }
}
lr_fresh('e0');
assert_equal(null, $ex('claude', lr_uuid(++$n)), 'extract() with no history entries is null');
lr_ledger('claude', lr_uuid($n));
assert_equal(null, $ex('claude', lr_uuid($n)), 'extract() is null for a ledger row with no entries too');

echo "E1: Claude fixture through the real importer\n";
lr_fresh('e1');
$C1 = lr_uuid(++$n);
$path = lr_claude_fixture($C1);
lr_ledger('claude', $C1, 3000);
$imp = lr_guarded(static fn () => ClaudeHistoryImporter::import_conversation($C1));
assert_equal(22, $imp['imported'] ?? null, 'precondition: the fixture imports 22 entries');
unlink($path);
$r = $ex('claude', $C1);
$expected = [
    'commits' => [['sha' => 'abc1234', 'subject' => 'Subject']],
    'dibs' => [['action' => 'comment', 'issue_id' => 3036, 'at' => 1796119211], ['action' => 'complete', 'issue_id' => 3036, 'at' => 1796119213]],
    'final_message' => 'All planned work is done.',
    'prs' => ['https://github.com/loki495/sessioneer/pull/12'],
    'source_entries' => 22,
    'tests' => [['command' => 'bash tests/run.sh --bail', 'ok' => true], ['command' => 'php tests/test_x.php', 'ok' => false]],
];
assert_equal($KEYS, is_array($r) ? array_keys($r) : $r, 'extract() returns exactly final_message, commits, prs, tests, dibs, source_entries (no extracted_at)');
assert_equal($expected, $r, 'the Claude fixture yields the exact result, with the transcript file deleted');
assert_equal(true, lr_refresh('claude', $C1), 'refresh() returns true');
$stored = lr_results('claude', $C1);
$sortedStored = is_array($stored) ? $stored : [];
ksort($sortedStored);
$wantStored = $expected + ['extracted_at' => $sortedStored['extracted_at'] ?? null];
ksort($wantStored);
assert_equal($wantStored, $sortedStored, 'refresh() stored exactly extract() plus extracted_at');
assert_true(is_int($stored['extracted_at'] ?? null) && $stored['extracted_at'] >= time() - 5, 'extracted_at is now');

echo "E2: Codex fixture through the real importer\n";
lr_fresh('e2');
$X1 = lr_tid(++$n);
lr_codex_fixture($X1);
lr_ledger('codex', $X1);
$imp = lr_guarded(static fn () => CodexHistoryImporter::import_conversation($X1));
assert_equal(12, $imp['imported'] ?? null, 'precondition: the Codex fixture imports 12 entries');
assert_equal([
    'commits' => [['sha' => 'def5678', 'subject' => 'Codex subject']],
    'dibs' => [['action' => 'complete', 'issue_id' => 77, 'at' => 1796119208]],
    'final_message' => 'Codex done.',
    'prs' => [],
    'source_entries' => 12,
    'tests' => [['command' => 'composer phpstan', 'ok' => false], ['command' => 'vendor/bin/pest', 'ok' => null]],
], $ex('codex', $X1), 'cmd calls, Exit code: 0, JSON exit_code 2, no marker -> ok null, dibs_todo_complete, plain-text `shell` input ignored');

echo "E2: OpenCode session through the real importer\n";
lr_fresh('e2b');
$O1 = 'ses_resultsone';
lr_oc_session($O1, 'composer phpstan', '{"exit_code": 1, "out": "x"}', 'Oc done.');
lr_ledger('opencode', $O1);
$imp = lr_guarded(static fn () => OpenCodeHistoryImporter::import_session($O1));
assert_equal(4, $imp['imported'] ?? null, 'precondition: the OpenCode session imports 4 entries');
assert_equal([
    'commits' => [], 'dibs' => [], 'final_message' => 'Oc done.', 'prs' => [], 'source_entries' => 4,
    'tests' => [['command' => 'composer phpstan', 'ok' => false]],
], $ex('opencode', $O1), 'an OpenCode bash call with a JSON exit_code');
lr_fresh('e2c');
$O2 = 'ses_resultstwo';
lr_oc_session($O2, 'vendor/bin/pest', 'all green', 'Fine.');
OpenCodeHistoryImporter::import_session($O2);
assert_equal([['command' => 'vendor/bin/pest', 'ok' => null]], $field('opencode', $O2, 'tests'), 'OpenCode output without a marker: ok null');

echo "E3: final_message\n";
lr_fresh('e3');
$id = lr_uuid(++$n);
lr_store('claude', $id, lr_flat([lr_prompt()], [lr_reply('first')], lr_bash('t1', 'ls', 'x'), [lr_reply('second')], lr_bash('t2', 'ls', 'x'), [lr_prompt('follow-up')], lr_bash('t3', 'ls', 'x')));
assert_equal('second', $field('claude', $id, 'final_message'), 'the last assistant reply wins over earlier replies, later prompts and tool calls');
$id = lr_uuid(++$n);
lr_store('claude', $id, lr_flat([lr_prompt()], lr_bash('t1', 'ls', 'x')));
assert_equal(null, $field('claude', $id, 'final_message'), 'no assistant reply: final_message null');
assert_equal(3, $field('claude', $id, 'source_entries'), 'source_entries counts every entry (prompt, call, output)');
$id = lr_uuid(++$n);
lr_store('claude', $id, [lr_prompt('user text'), lr_entry('user', 'reply', 'a user-role reply must not count')]);
assert_equal(null, $field('claude', $id, 'final_message'), 'only role=assistant kind=reply counts');
$id = lr_uuid(++$n);
lr_store('claude', $id, [lr_reply("Line one\nLine two  ")]);
assert_equal("Line one\nLine two  ", $field('claude', $id, 'final_message'), 'the message text is kept as stored');
$id = lr_uuid(++$n);
$many = [lr_reply('early reply')];
for ($i = 1; $i <= 1100; $i++) {
    $many = array_merge($many, lr_bash("p{$i}", 'ls', 'out'));
}
$many = array_merge($many, lr_bash('pc', "git commit -m 'Late'", '[main 1a2b3c4] Late'), [lr_reply('late reply')]);
lr_store('claude', $id, $many);
assert_equal(2204, HistoryStore::count('claude', $id), 'precondition: 2204 entries need several pages');
assert_equal('late reply', $field('claude', $id, 'final_message'), 'paging: the last reply past the first page is found');
assert_equal([['sha' => '1a2b3c4', 'subject' => 'Late']], $field('claude', $id, 'commits'), 'paging: a commit past the first page is found');
assert_equal(2204, $field('claude', $id, 'source_entries'), 'paging: source_entries counts all pages');

echo "E4: shell call pairing and input shapes\n";
lr_fresh('e4');
$id = lr_uuid(++$n);
lr_store('claude', $id, lr_flat(
    lr_call('a1', 'Bash', ['command' => "git commit -m 'one'"], null),
    lr_call('a2', 'Bash', '{not json', '[main 1111111] bad'),
    lr_call('a3', 'Bash', ['command' => 123], '[main 2222222] numeric command'),
    lr_call('a4', 'Bash', '"git commit -m x"', '[main 3333333] scalar json'),
    lr_call('a5', 'Bash', '["git commit"]', '[main 4444444] list json'),
    lr_call('a6', 'Read', ['file_path' => '/x'], '[main 5555555] no command'),
    lr_call('a7', 'Bash', '', '[main 6666666] empty input'),
    lr_call('a8', 'Bash', ['command' => "git commit -m 'good'"], '[main 7777777] good')
));
assert_equal([['sha' => '7777777', 'subject' => 'good']], $field('claude', $id, 'commits'), 'only the call with a string command and an output counts; malformed, scalar, list, numeric, missing and empty inputs are ignored');
$id = lr_uuid(++$n);
$call = lr_bash('b1', "git commit -m 'late output'", null);
$noise = lr_bash('b2', 'ls', 'something');
$late = lr_entry('user', 'tool_output', '[main 8888888] late output', null, 'b1');
lr_store('claude', $id, lr_flat($call, $noise, [$late]));
assert_equal([['sha' => '8888888', 'subject' => 'late output']], $field('claude', $id, 'commits'), 'an output that comes after other calls is paired by tool_use_id');
$id = lr_uuid(++$n);
lr_store('claude', $id, lr_flat(
    [lr_entry('user', 'tool_output', '[main 9999999] orphan output', null, 'nobody')],
    lr_cmd('c1', "git commit -m 'codex'", '[main aaaaaaa] codex commit')
));
assert_equal([['sha' => 'aaaaaaa', 'subject' => 'codex commit']], $field('claude', $id, 'commits'), 'an output with no call is ignored and `cmd` is read like `command`');
$id = lr_uuid(++$n);
lr_store('codex', $id, lr_flat(lr_cmd('c1', "git commit -m 'x'", '[main bbbbbbb] from codex'), lr_call('c2', 'shell', 'git commit -m y', '[main ccccccc] plain text input')));
assert_equal([['sha' => 'bbbbbbb', 'subject' => 'from codex']], $field('codex', $id, 'commits'), 'Codex `cmd` input counts, a plain-text input does not');
$id = lr_uuid(++$n);
lr_store('opencode', $id, lr_flat(lr_call('o1', 'bash', ['command' => "git commit -m 'oc'"], '[main ddddddd] opencode commit')));
assert_equal([['sha' => 'ddddddd', 'subject' => 'opencode commit']], $field('opencode', $id, 'commits'), 'OpenCode bash `command` counts');

echo "E5: commits\n";
lr_fresh('e5');
$id = lr_uuid(++$n);
lr_store('claude', $id, lr_flat(
    lr_bash('k1', "git commit -m 'First'", "[feature/x 0000001] First\n 1 file changed"),
    lr_bash('k2', 'git status', '[main 0000999] not a commit command'),
    lr_bash('k3', "git commit --amend --no-edit", '[feature/x 0000001] First'),
    lr_bash('k4', "git commit -m 'Second'", '[main (root-commit) 0000002] Second'),
    lr_bash('k5', "git commit -m 'Third'", '[detached HEAD 0000003] Third'),
    lr_bash('k6', "git commit -m 'Failed'", "Exit code 1\nnothing to commit, working tree clean"),
    lr_bash('k7', "git add . && git commit -m 'Chained'", '[main 0000004] Chained')
));
assert_equal([
    ['sha' => '0000001', 'subject' => 'First'],
    ['sha' => '0000002', 'subject' => 'Second'],
    ['sha' => '0000003', 'subject' => 'Third'],
    ['sha' => '0000004', 'subject' => 'Chained'],
], $field('claude', $id, 'commits'), 'branch with a slash, root-commit and detached HEAD forms, a chained commit, oldest first; a repeated sha is kept once; git status and a failed commit add nothing');
$id = lr_uuid(++$n);
lr_store('claude', $id, lr_flat(lr_bash('r1', "rtk git commit -m 'rtk'", 'ok 0badf00')));
$rtk = $field('claude', $id, 'commits');
assert_equal('0badf00', is_array($rtk) ? ($rtk[0]['sha'] ?? null) : $rtk, 'rtk output `ok <sha>` records the sha');
assert_equal(1, is_array($rtk) ? count($rtk) : -1, 'one rtk commit');
$id = lr_uuid(++$n);
lr_store('claude', $id, lr_flat(
    lr_call('t1', 'Bash', ['command' => "git commit -m 'long'"], "[main 1234567] a subject that was cut by the output limit of the im", 1796119300, true),
    lr_call('t2', 'Bash', ['command' => "git commit -m 'lost'"], 'hook output that filled the whole limit and was cut before the summary line [trimmed]', 1796119301, true)
));
assert_equal([['sha' => '1234567', 'subject' => 'a subject that was cut by the output limit of the im']], $field('claude', $id, 'commits'), 'trimmed output: a surviving commit line is used, a cut-off one records no commit and no error');
$id = lr_uuid(++$n);
$sixty = [];
for ($i = 1; $i <= 60; $i++) {
    $sixty = array_merge($sixty, lr_bash("m{$i}", "git commit -m 'c{$i}'", sprintf('[main %07x] c%d', $i, $i)));
}
lr_store('claude', $id, $sixty);
$commits = $field('claude', $id, 'commits');
assert_equal(50, is_array($commits) ? count($commits) : -1, 'at most 50 commits');
$shas = is_array($commits) ? array_map(static fn (array $c): string => $c['sha'], $commits) : [];
$sorted = $shas;
sort($sorted);
assert_equal($sorted, $shas, 'the kept commits are still oldest first');
assert_equal(50, count(array_unique($shas)), 'and distinct');

echo "E6: tests\n";
lr_fresh('e6');
$id = lr_uuid(++$n);
lr_store('claude', $id, lr_flat(
    lr_bash('x1', 'bash tests/run.sh', "Exit code 0\nall passed"),
    lr_bash('x2', 'php tests/test_a.php', "Exit code 2\nFAIL"),
    lr_bash('x3', 'composer phpstan', 'No errors'),
    lr_bash('x4', 'ls tests/', 'test_a.php'),
    lr_bash('x5', 'npm run typecheck', "Exit code 1\nerror TS1")
));
assert_equal([
    ['command' => 'bash tests/run.sh', 'ok' => true],
    ['command' => 'php tests/test_a.php', 'ok' => false],
    ['command' => 'composer phpstan', 'ok' => true],
    ['command' => 'npm run typecheck', 'ok' => false],
], $field('claude', $id, 'tests'), 'Claude: Exit code N gives ok, no marker gives true, ls is not a test, order is call order');
$id = lr_uuid(++$n);
lr_store('claude', $id, lr_flat(lr_bash('y1', 'tests/run.sh', "all passed\nthe log said Exit code 1 earlier in a test name")));
assert_equal([['command' => 'tests/run.sh', 'ok' => true]], $field('claude', $id, 'tests'), 'an `Exit code 1` that is not at the start of the output is not a marker');
$id = lr_uuid(++$n);
lr_store('codex', $id, lr_flat(
    lr_cmd('z1', 'tests/run.sh', "Exit code: 0\nok"),
    lr_cmd('z2', 'composer phpstan', "Exit code: 3\nerrors"),
    lr_cmd('z3', 'vendor/bin/pest', '{"output": "x", "metadata": {"exit_code": 0}}'),
    lr_cmd('z4', 'vendor/bin/phpunit', '{"exit_code": 1}'),
    lr_cmd('z5', 'pytest', 'passed, no marker here')
));
assert_equal([
    ['command' => 'tests/run.sh', 'ok' => true],
    ['command' => 'composer phpstan', 'ok' => false],
    ['command' => 'vendor/bin/pest', 'ok' => true],
    ['command' => 'vendor/bin/phpunit', 'ok' => false],
    ['command' => 'pytest', 'ok' => null],
], $field('codex', $id, 'tests'), 'Codex: `Exit code: N` and JSON exit_code decide, no marker gives null');
$id = lr_uuid(++$n);
lr_store('opencode', $id, lr_flat(lr_call('w1', 'bash', ['command' => 'tests/run.sh'], 'fine'), lr_call('w2', 'bash', ['command' => 'npm test'], "Exit code: 1\nbad")));
assert_equal([['command' => 'tests/run.sh', 'ok' => null], ['command' => 'npm test', 'ok' => false]], $field('opencode', $id, 'tests'), 'OpenCode: no marker gives null, Exit code: 1 gives false');
$id = lr_uuid(++$n);
$many = [];
for ($i = 1; $i <= 25; $i++) {
    $many = array_merge($many, lr_bash("q{$i}", "php tests/test_n{$i}.php", 'fine'));
}
lr_store('claude', $id, $many);
$tests = $field('claude', $id, 'tests');
assert_equal(20, is_array($tests) ? count($tests) : -1, 'at most 20 test runs');
$names = is_array($tests) ? array_map(static fn (array $t): string => $t['command'], $tests) : [];
$ints = array_map(static fn (string $c): int => (int) preg_replace('/\D/', '', $c), $names);
$sortedInts = $ints;
sort($sortedInts);
assert_equal($sortedInts, $ints, 'the kept test runs are in call order');

echo "E7: PR URLs\n";
lr_fresh('e7');
$u = static fn (int $i, string $repo = 'o/r'): string => "https://github.com/{$repo}/pull/{$i}";
$id = lr_uuid(++$n);
lr_store('claude', $id, lr_flat(
    lr_bash('p1', 'gh pr create --title t', $u(1)),
    lr_bash('p2', 'gh pr merge 1 --squash', $u(1) . "\nmerged"),
    lr_bash('p3', 'gh pr edit 2 --title x', $u(2, 'a/b')),
    lr_bash('p4', 'gh pr ready 3', $u(3)),
    lr_bash('p5', 'gh pr close 4', $u(4)),
    lr_bash('p6', 'gh pr reopen 5', $u(5)),
    lr_bash('p7', 'gh pr view 6', $u(6)),
    lr_bash('p8', 'gh pr list', $u(7)),
    lr_bash('p9', 'echo ' . $u(8), $u(8)),
    lr_bash('p10', 'gh issue create', 'https://github.com/o/r/issues/9'),
    lr_bash('p11', 'cd /repo && gh pr create --fill', "Creating pull request\n" . $u(10) . "\n" . $u(11) . ' and ' . $u(10)),
    lr_bash('p12', 'gh pr create --fill', 'https://github.com/o/r/pull/abc https://github.com/o/r/pulls https://example.com/o/r/pull/12 no url here')
));
assert_equal([$u(1), $u(2, 'a/b'), $u(3), $u(4), $u(5), $u(10), $u(11)], $field('claude', $id, 'prs'), 'create/merge/edit/ready/close/reopen outputs only, deduped, in order, several per output; view, list, echo, issues, non-numeric and foreign-host URLs ignored');
$id = lr_uuid(++$n);
lr_store('claude', $id, lr_flat(lr_bash('n1', 'git push', $u(30)), lr_reply($u(31))));
assert_equal([], $field('claude', $id, 'prs'), 'a PR URL in a reply or another call is not recorded');
$id = lr_uuid(++$n);
$many = [];
for ($i = 1; $i <= 25; $i++) {
    $many = array_merge($many, lr_bash("u{$i}", 'gh pr create --fill', $u(100 + $i)));
}
lr_store('claude', $id, $many);
$prs = $field('claude', $id, 'prs');
assert_equal(20, is_array($prs) ? count($prs) : -1, 'at most 20 PR URLs');
assert_equal(20, is_array($prs) ? count(array_unique($prs)) : -1, 'distinct');

echo "E8: Dibs calls\n";
lr_fresh('e8');
$id = lr_uuid(++$n);
lr_store('claude', $id, lr_flat(
    lr_dibs('d1', 'mcp__dibs__todo_comment', 11, '{"ok":true}', 1796120001),
    lr_dibs('d2', 'dibs_todo_complete', 12, '{"ok":true}', 1796120002),
    lr_dibs('d3', 'dibs.todo_release', 13, 'released', 1796120003),
    lr_dibs('d4', 'dibs:todo_comment', 14, '{"ok":true}', 1796120004),
    lr_dibs('d5', 'mcp__dibs__todo_show', 15),
    lr_dibs('d6', 'mcp__dibs__todo_claim', 16),
    lr_dibs('d7', 'mcp__dibs__todo_create', 17),
    lr_dibs('d8', 'other_todo_comment', 18),
    lr_dibs('d9', 'mcp__dibs__todo_commentary', 19),
    lr_dibs('d10', 'mcp__dibs__todo_comment', 20, '{"error":"Not claimed"}'),
    lr_dibs('d11', 'mcp__dibs__todo_comment', 21, '{"data":{"error":"nested is fine"},"ok":true}', 1796120011),
    lr_dibs('d12', 'mcp__dibs__todo_complete', 22, '[1,2]', 1796120012),
    lr_dibs('d13', 'mcp__dibs__todo_comment', null, '{"ok":true}'),
    lr_dibs('d14', 'mcp__dibs__todo_comment', 'abc', '{"ok":true}'),
    lr_dibs('d15', 'mcp__dibs__todo_release', 23, 'error: this is only text', 1796120015)
));
assert_equal([
    ['action' => 'comment', 'issue_id' => 11, 'at' => 1796120001],
    ['action' => 'complete', 'issue_id' => 12, 'at' => 1796120002],
    ['action' => 'release', 'issue_id' => 13, 'at' => 1796120003],
    ['action' => 'comment', 'issue_id' => 14, 'at' => 1796120004],
    ['action' => 'comment', 'issue_id' => 21, 'at' => 1796120011],
    ['action' => 'complete', 'issue_id' => 22, 'at' => 1796120012],
    ['action' => 'release', 'issue_id' => 23, 'at' => 1796120015],
], $field('claude', $id, 'dibs'), 'comment/complete/release in four spellings; show, claim, create, a non-dibs tool and a longer name are not recorded; only a top-level error key skips a call; no or non-numeric issueId is ignored');
$id = lr_uuid(++$n);
lr_store('claude', $id, lr_flat(lr_dibs('e1', 'mcp__dibs__todo_comment', 40, '{"error":"x"}'), lr_dibs('e2', 'mcp__dibs__todo_complete', 41, '  {"error": "x", "code": 3}  ')));
assert_equal([], $field('claude', $id, 'dibs'), 'a JSON object with an error key is skipped, whitespace around it included');
$id = lr_uuid(++$n);
lr_store('claude', $id, lr_flat(lr_call('m1', 'mcp__dibs__todo_comment', '{broken', '{"ok":true}'), lr_call('m2', 'mcp__dibs__todo_comment', '[]', '{"ok":true}'), lr_call('m3', 'mcp__dibs__todo_comment', ['issueId' => ['nested' => 1]], '{"ok":true}')));
assert_equal('<ok>', is_array($ex('claude', $id)) ? '<ok>' : json_encode($ex('claude', $id)), 'malformed Dibs input does not make extract() fail');
assert_equal([], $field('claude', $id, 'dibs'), 'malformed, empty-list and non-scalar issueId inputs record nothing');
$id = lr_uuid(++$n);
$many = [];
for ($i = 1; $i <= 120; $i++) {
    $many = array_merge($many, lr_dibs("g{$i}", 'mcp__dibs__todo_comment', 1000 + $i));
}
lr_store('claude', $id, $many);
$dibs = $field('claude', $id, 'dibs');
assert_equal(100, is_array($dibs) ? count($dibs) : -1, 'at most 100 Dibs calls');
$issueIds = is_array($dibs) ? array_map(static fn (array $d): int => $d['issue_id'], $dibs) : [];
$sortedIds = $issueIds;
sort($sortedIds);
assert_equal($sortedIds, $issueIds, 'the kept Dibs calls are in call order');
assert_true(is_int(($dibs[0]['issue_id'] ?? null)), 'issue_id is an int');

echo "E9: refresh()\n";
lr_fresh('e9');
$id = lr_uuid(++$n);
lr_store('claude', $id, lr_flat([lr_prompt()], [lr_reply('first answer')]));
assert_equal(false, lr_refresh('claude', $id), 'refresh() is false when the conversation has no ledger row');
assert_equal([], lr_raw_rows(), 'and writes nothing');
lr_ledger('claude', $id);
assert_equal(true, lr_refresh('claude', $id), 'with a ledger row refresh() returns true');
assert_equal('first answer', lr_results('claude', $id)['final_message'] ?? null, 'and the result is stored');
lr_store('claude', $id, [lr_reply('second answer')]);
assert_equal(true, lr_refresh('claude', $id), 'a second refresh returns true');
assert_equal('second answer', lr_results('claude', $id)['final_message'] ?? null, 'and replaces the stored result');
assert_equal(1, count(lr_raw_rows()), 'still one results row');
$storedNow = array_diff_key(lr_results('claude', $id) ?? [], ['extracted_at' => 1]);
ksort($storedNow);
assert_equal($ex('claude', $id), $storedNow, 'extract() equals the stored result minus extracted_at');
assert_equal($ex('claude', $id), $ex('claude', $id), 'extract() is deterministic');
$noEntries = lr_uuid(++$n);
lr_ledger('claude', $noEntries);
assert_equal(false, lr_refresh('claude', $noEntries), 'refresh() is false when history has no entries for a ledger row');
assert_equal(null, lr_results('claude', $noEntries), 'and no results row appears');
assert_equal(false, lr_refresh('claude', lr_uuid(++$n)), 'refresh() is false for a conversation with neither');
lr_ledger('codex', $id);
assert_equal(false, lr_refresh('codex', $id), 'a ledger row of another agent with no entries of its own is false');

echo "E10: isolation between conversations and agents\n";
lr_fresh('e10');
$a = lr_uuid(++$n);
$b = lr_uuid(++$n);
lr_store('claude', $a, lr_flat(lr_bash('i1', "git commit -m 'a'", '[main aaaaaaa] a'), [lr_reply('reply a')]));
lr_store('claude', $b, lr_flat(lr_bash('i1', "git commit -m 'b'", '[main bbbbbbb] b'), [lr_reply('reply b')]));
lr_store('codex', $a, lr_flat(lr_cmd('i1', "git commit -m 'c'", '[main ccccccc] c'), [lr_reply('reply codex')]));
assert_equal([['sha' => 'aaaaaaa', 'subject' => 'a']], $field('claude', $a, 'commits'), 'claude A sees only its own commit even though B and codex use the same tool_use_id');
assert_equal('reply b', $field('claude', $b, 'final_message'), 'claude B has its own reply');
assert_equal([['sha' => 'ccccccc', 'subject' => 'c']], $field('codex', $a, 'commits'), 'the codex entries of the same conversation id stay separate');
assert_equal(3, $field('claude', $a, 'source_entries'), 'source_entries counts only that agent and conversation');

test_exit();
