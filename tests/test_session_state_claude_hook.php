<?php

declare(strict_types=1);

/**
 * host-agent/hooks/stop.php as the Claude writer of session_state: gate on
 * SESSIONEER_SELF, extraction from a bounded transcript tail plus
 * last_assistant_message, and never changing the hook's output or exit code.
 */

require __DIR__ . '/lib/session_state.php';

use HostAgent\Stores\SessionStateStore;
use HostAgent\Stores\SessionStatusStore;

$root = state_env('claude');
$seq = 0;

function said(string $text): array
{
    return ['type' => 'assistant', 'message' => ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => $text]]]];
}

function user_said(string $text): array
{
    return ['type' => 'user', 'message' => ['role' => 'user', 'content' => $text]];
}

/** A Bash call and its result, as two transcript lines. @return list<array<string, mixed>> */
function bash(string $command, mixed $output, bool $error = false): array
{
    static $n = 0;
    $id = 'toolu_' . (++$n);

    return [
        ['type' => 'assistant', 'message' => ['role' => 'assistant', 'content' => [['type' => 'tool_use', 'id' => $id, 'name' => 'Bash', 'input' => ['command' => $command]]]]],
        ['type' => 'user', 'message' => ['role' => 'user', 'content' => [['type' => 'tool_result', 'tool_use_id' => $id, 'content' => $output, 'is_error' => $error]]]],
    ];
}

/**
 * Writes the lines (arrays, or raw strings) as a transcript, runs the Stop hook for $id.
 *
 * @param list<array<string, mixed>|string> $lines
 * @param array<string, string>|null $env
 */
function stop(string $id, array $lines, ?string $last = null, ?array $env = null): array
{
    global $root, $seq;
    $path = $root . '/transcript-' . (++$seq) . '.jsonl';
    file_put_contents($path, implode('', array_map(static fn ($l): string => (is_string($l) ? $l : json_encode($l)) . "\n", $lines)));
    $payload = ['session_id' => $id, 'hook_event_name' => 'Stop', 'transcript_path' => $path];

    if ($last !== null) {
        $payload['last_assistant_message'] = $last;
    }

    $r = run_hook('stop.php', $payload, $env ?? ['SESSIONEER_SELF' => 'claude-headless-1']);
    assert_equal([0, ''], [$r['exit'], $r['stdout']], "{$id}: exit 0 and nothing on stdout");

    return $r;
}

echo "Gate\n";
$line = '[work 12 | Gate check | feature]';
stop('no-env', [said($line)], 'Safe to archive this session.', []);
assert_equal([], SessionStateStore::read('no-env'), 'nothing is recorded without SESSIONEER_SELF');
stop('name-only', [said($line)], 'Safe to archive this session.', ['SESSIONEER_SESSION_NAME' => 'cc-name-only']);
assert_equal([], SessionStateStore::read('name-only'), 'SESSIONEER_SESSION_NAME alone does not open the gate');
assert_equal('idle', SessionStatusStore::read_status('cc-name-only')['status'] ?? null, 'and the existing status write still happens');
stop('empty-self', [said($line)], null, ['SESSIONEER_SELF' => '']);
assert_equal([], SessionStateStore::read('empty-self'), 'an empty SESSIONEER_SELF is no gate');
stop('self-only', [said($line)], 'Safe to archive this session.');
assert_equal('Gate check', state_value('self-only', 'goal'), 'SESSIONEER_SELF alone records (headless)');
assert_equal(null, SessionStatusStore::read_status('claude-headless-1')['status'] ?? null, 'without writing a status row');
stop('both', [said($line)], 'Done.', ['SESSIONEER_SELF' => 'cc-both', 'SESSIONEER_SESSION_NAME' => 'cc-both']);
assert_equal('Gate check', state_value('both', 'goal'), 'with both set the state is recorded');
assert_equal('idle', SessionStatusStore::read_status('cc-both')['status'] ?? null, 'and so is the status');

echo "Work line\n";
$before = time();
stop('work', [said("[work 5 | First | bugfix]\nworking"), said("Text\n[work 2674 | Session state tests | feature, tests]\nMore text")], 'ok');
assert_equal('Session state tests', state_value('work', 'goal'), 'goal is the description of the last work line');
assert_equal(2674, state_value('work', 'task'), 'task is its numeric id, as an int');
assert_true((SessionStateStore::read('work')['goal']['at'] ?? 0) >= $before, 'at is the current unix time');
stop('work', [said('[work none | A side question | research]')], 'ok');
assert_equal('A side question', state_value('work', 'goal'), 'a none line still updates the goal');
assert_equal(2674, state_value('work', 'task'), 'and leaves the task');
stop('work', [said('[work new | Fresh thing | feature]')], 'ok');
assert_equal(['Fresh thing', 2674], [state_value('work', 'goal'), state_value('work', 'task')], 'so does a new line');
stop('work', [said('no work line here')], 'ok');
assert_equal(['Fresh thing', 2674], [state_value('work', 'goal'), state_value('work', 'task')], 'a turn without a work line keeps both');
stop('work-new', [said('[work new | Only new | feature]')], 'ok');
assert_true(!state_has('work-new', 'task'), 'new alone records no task');
stop('work-last', [], '[work 31 | From the final message | docs]');
assert_equal(31, state_value('work-last', 'task'), 'last_assistant_message is read too');

stop('work-bad', [
    said('[work 1 | Real one | feature]'),
    said("```\n[work 2 | Fenced | feature]\n```"),
    said('Write it as [work 3 | Inline | feature] in a reply'),
    said('[work abc | Bad id | feature]'),
    said('[work 4 Missing separators]'),
    user_said('[work 5 | From the user | feature]'),
    ...bash('cat notes', '[work 6 | From a tool | feature]'),
], 'ok');
assert_equal(['Real one', 1], [state_value('work-bad', 'goal'), state_value('work-bad', 'task')], 'fenced, inline, malformed, user and tool-output lines are ignored');

echo "State and now\n";
$final = "Summary.\nNow: running the suite\nContinue in this session: finish the tests.";
stop('turn', [said($final)], $final);
assert_equal('Continue in this session: finish the tests.', state_value('turn', 'state'), 'state is the status line');
assert_equal('running the suite', state_value('turn', 'now'), 'now is the text after Now:');
$at = SessionStateStore::read('turn')['state']['at'] ?? 0;
sleep(1);
stop('turn', [said($final)], $final);
assert_equal($at, SessionStateStore::read('turn')['state']['at'] ?? null, 'an unchanged state keeps its at');
stop('turn', [], "All planned work is done.");
assert_equal('All planned work is done.', state_value('turn', 'state'), 'a new status line replaces it');
assert_true(!state_has('turn', 'now'), 'a turn end without Now: removes now');
stop('turn', [], "Now: still going\nand no status line");
assert_equal('still going', state_value('turn', 'now'), 'now can be recorded without a status line');
assert_true(!state_has('turn', 'state'), 'a turn end without a status line removes state');

foreach ([
    'Safe to archive this session.',
    'Continue in a different session: the reviewer.',
    'Waiting on Andres: a decision.',
    'Waiting on other work: CI at noon.',
] as $i => $status) {
    stop("status-{$i}", [], "Done.\n\n{$status}\n\n");
    assert_equal($status, state_value("status-{$i}", 'state'), "recognised: {$status}");
}

stop('third', [], "Waiting on Andres: x\nNow: y\n\none more\n");
assert_equal(['Waiting on Andres: x', 'y'], [state_value('third', 'state'), state_value('third', 'now')], 'the third non-empty line from the end still counts');
stop('fourth', [], "Waiting on Andres: x\nNow: y\none\ntwo\nthree");
assert_true(!state_has('fourth', 'state') && !state_has('fourth', 'now'), 'the fourth from the end does not');

echo "Decided\n";
stop('decided', [said("Decided by default: tabs\ntext\nDecided by default: sqlite"), said('Decided by default: tabs'), said('I Decided by default: not at the start'), user_said('Decided by default: from the user')], 'Decided by default: final');
$decided = state_value('decided', 'decided') ?? [];
assert_equal(3, count($decided), 'deduplicated, only line starts in assistant text');
$sorted = $decided;
sort($sorted);
assert_equal(['Decided by default: final', 'Decided by default: sqlite', 'Decided by default: tabs'], $sorted, 'the whole lines are stored');
assert_equal('Decided by default: final', $decided[2] ?? null, 'newest last');
stop('many', array_map(static fn (int $n): array => said("Decided by default: n{$n}"), range(1, 13)), 'ok');
assert_equal(array_map(static fn (int $n): string => "Decided by default: n{$n}", range(4, 13)), state_value('many', 'decided'), 'the newest 10, oldest first');
stop('many', [said('Decided by default: n14')], 'ok');
assert_equal(array_map(static fn (int $n): string => "Decided by default: n{$n}", range(5, 14)), state_value('many', 'decided'), 'later turns append and still cap at 10');

echo "Commits\n";
stop('commit', [
    ...bash('git commit -m one', "[master 1111111] First subject\n 1 file changed"),
    ...bash('git add -A && git commit -m two', "[feature/x-y 2222abc] Second: with [brackets]\n 2 files changed"),
], 'ok');
assert_equal(['sha' => '2222abc', 'subject' => 'Second: with [brackets]'], state_value('commit', 'last_commit'), 'the latest successful commit, compound command included');
stop('commit', [
    ...bash('git commit -m three', 'commit failed', true),
    ...bash('git commit -m four', 'nothing to commit, working tree clean'),
    ...bash('echo hi', '[master 4444444] Not a commit command'),
], 'ok');
assert_equal('2222abc', state_value('commit', 'last_commit')['sha'] ?? null, 'failed, empty and non-commit output change nothing');
stop('commit-blocks', bash('git commit -m x', [['type' => 'text', 'text' => "[main 5555555] Block content\n"]]), 'ok');
assert_equal(['sha' => '5555555', 'subject' => 'Block content'], state_value('commit-blocks', 'last_commit'), 'tool_result content as text blocks is read');
stop('commit-pending', [bash('git commit -m x', '')[0]], 'ok');
assert_true(!state_has('commit-pending', 'last_commit'), 'a call with no result records nothing');

echo "Tests\n";
foreach ([
    'bash tests/run.sh --bail', 'php tests/test_launch.php', 'composer test', 'composer phpstan', 'vendor/bin/pest --filter x',
    'vendor/bin/phpunit', 'npm test', 'npm run typecheck', 'pytest -q', 'python -m unittest discover',
] as $i => $command) {
    stop("test-{$i}", bash($command, 'output'), 'ok');
    assert_equal(['command' => $command, 'ok' => true], state_value("test-{$i}", 'last_test'), "a test command: {$command}");
}

stop('test-fail', [...bash('npm test', 'fine'), ...bash('composer test', 'boom', true)], 'ok');
assert_equal(['command' => 'composer test', 'ok' => false], state_value('test-fail', 'last_test'), 'the latest run wins, an errored one is not ok');
stop('test-none', [...bash('ls tests', 'x'), ...bash('git status', 'x'), ...bash('npm install', 'x'), ...bash('composer install', 'x'), ...bash('php bin/sessioneer --list', 'x')], 'ok');
assert_true(!state_has('test-none', 'last_test'), 'other commands are not test runs');
$long = 'pytest ' . str_repeat('a', 500);
stop('test-long', bash($long, 'x'), 'ok');
assert_equal(substr($long, 0, 200), state_value('test-long', 'last_test')['command'] ?? null, 'the command is cut to 200 characters');

echo "Bounded tail\n";
$padding = array_fill(0, 3000, said(str_repeat('x', 1000)));
stop('tail', [said("[work 77 | Too old | feature]\nDecided by default: too old"), ...bash('git commit -m old', '[master 7777777] Old'), ...$padding, said('Decided by default: recent')], 'ok');
assert_true(!state_has('tail', 'goal') && !state_has('tail', 'task') && !state_has('tail', 'last_commit'), 'content more than about 2 MB back is not read');
assert_equal(['Decided by default: recent'], state_value('tail', 'decided'), 'the tail is, despite starting mid-line');

echo "Bad input\n";
stop('garbage', ['not json', '{"type":"assistant"', '[]', '"str"', '{"type":"assistant","message":{"content":"plain"}}', '{"type":"assistant","message":{"content":[null,5,{"type":"text"}]}}', said('[work 8 | Survived | x]')], 'ok');
assert_equal('Survived', state_value('garbage', 'goal'), 'malformed lines are skipped');

foreach (['missing file' => $root . '/nope.jsonl', 'a directory' => $root, 'not a string' => ['x'], 'absent' => null] as $label => $path) {
    $id = 'path-' . md5($label);
    $r = run_hook('stop.php', ['session_id' => $id, 'transcript_path' => $path, 'last_assistant_message' => 'Safe to archive this session.'], ['SESSIONEER_SELF' => 's']);
    assert_equal([0, ''], [$r['exit'], $r['stdout']], "transcript_path {$label}: quiet success");
    assert_equal('Safe to archive this session.', state_value($id, 'state'), "transcript_path {$label}: the final message is still read");
}

foreach (['not json' => '{nope', 'no session_id' => ['last_assistant_message' => 'x'], 'array session_id' => ['session_id' => ['a']]] as $label => $payload) {
    $r = run_hook('stop.php', $payload, ['SESSIONEER_SELF' => 's']);
    assert_equal([0, ''], [$r['exit'], $r['stdout']], "{$label}: quiet success");
}

$r = run_hook('stop.php', ['session_id' => 'nodb', 'last_assistant_message' => 'x'], ['SESSIONEER_SELF' => 's', 'SESSIONS_SQLITE_FILE' => '/proc/not-writable/s.sqlite']);
assert_equal([0, ''], [$r['exit'], $r['stdout']], 'an unwritable database is swallowed');

echo "A failing record never breaks the status write\n";
$broken = $root . '/broken.sqlite';
(new PDO('sqlite:' . $broken))->exec('CREATE TABLE session_state (bogus TEXT)');
$r = run_hook('stop.php', ['session_id' => 'broken', 'last_assistant_message' => 'Safe to archive this session.'], ['SESSIONEER_SELF' => 'cc-broken', 'SESSIONEER_SESSION_NAME' => 'cc-broken', 'SESSIONS_SQLITE_FILE' => $broken]);
assert_equal([0, ''], [$r['exit'], $r['stdout']], 'exit and output are unchanged');
assert_equal('idle', (new PDO('sqlite:' . $broken))->query("SELECT status FROM session_status WHERE session_name = 'cc-broken'")->fetchColumn(), 'the status is still written');

echo "RTK commit results\n";
$repo = $root . '/repo';
mkdir($repo);
$git = 'git -C ' . escapeshellarg($repo) . ' -c user.name=t -c user.email=t@example.invalid -c core.hooksPath=/dev/null -c commit.gpgsign=false ';
exec($git . 'init -q && ' . $git . 'commit -q --allow-empty -m ' . escapeshellarg('RTK subject'));
$sha = trim((string)shell_exec($git . 'rev-parse --short HEAD'));
$rtk = static function (string $id, string $command, string $output, ?string $cwd): void {
    global $root;
    $path = $root . "/{$id}.jsonl";
    file_put_contents($path, implode('', array_map(static fn (array $l): string => json_encode($l) . "\n", bash($command, $output))));
    $r = run_hook('stop.php', ['session_id' => $id, 'transcript_path' => $path, 'cwd' => $cwd, 'last_assistant_message' => 'ok'], ['SESSIONEER_SELF' => 's']);
    assert_equal([0, ''], [$r['exit'], $r['stdout']], "{$id}: exit 0 and nothing on stdout");
};
foreach (['git commit -m x', 'rtk git commit -m x'] as $i => $command) {
    $rtk("rtk-{$i}", $command, "ok {$sha}", $repo);
    assert_equal(['sha' => $sha, 'subject' => 'RTK subject'], state_value("rtk-{$i}", 'last_commit'), "recorded with its subject: {$command}");
}
foreach (['no cwd' => null, 'missing cwd' => $root . '/gone', 'not a repository' => $root . '/home'] as $label => $cwd) {
    $id = 'rtk-' . md5($label);
    $rtk($id, 'git commit -m x', "ok {$sha}", $cwd);
    assert_equal(['sha' => $sha, 'subject' => ''], state_value($id, 'last_commit'), "empty subject: {$label}");
}
$rtk('rtk-other', 'git push', "ok {$sha}", $repo);
$rtk('rtk-empty', 'git commit -m x', 'ok (nothing to commit)', $repo);
assert_true(!state_has('rtk-other', 'last_commit') && !state_has('rtk-empty', 'last_commit'), 'another command or an empty commit records nothing');

test_exit();
