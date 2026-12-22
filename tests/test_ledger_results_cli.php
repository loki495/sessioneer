<?php

declare(strict_types=1);

/**
 * The read surface of the ledger results (ledger step 12): the host actions ledger_show and launch_show
 * (fallback), and `sessioneer --ledger TARGET` text and --json output.
 *
 * Groups:
 *  - H1 LedgerService::show(): a `results` key holding LaunchLedgerStore::results() (null when none);
 *    events and row are unchanged; LedgerService::list() rows carry no results key; the dispatcher
 *    routes ledger_show with the same reply.
 *  - H2 LedgerService::as_shown() and the launch_show fallback (SessionControl::show and dispatch_action):
 *    a `ledger_results` key, null when none, and the existing keys are untouched.
 *  - C1 CLI text: after the `Events:` lines a `Results:` block with `Final:` (first 500 chars, control
 *    characters stripped), `Commits:` (`<sha> <subject>` lines), `PRs:`, `Tests:` (`ok|FAIL|? <command>`)
 *    and `Dibs:` (`<action> #<issue_id>`), `-` for an empty list or none; no results (null, absent) is
 *    `Results: -`.
 *  - C2 CLI hostile values: control characters in any result field never reach the terminal and never add lines.
 *  - C3 CLI --json carries `results` as the host sent it; --show --json carries `ledger_results`; the plain
 *    list is unchanged and prints no results.
 *
 * The CLI side runs against the canned-reply host stub of tests/lib/cli_flow.php; the host side against an
 * isolated temp ledger. No tmux, no claude, no network, no history file.
 */

require __DIR__ . '/lib/ledger_results.php';
require_once __DIR__ . '/lib/cli_flow.php';

$root = lr_root('ledger-results-cli');
lr_assert_isolated();
putenv('LEDGER_SQLITE_FILE=' . $root . '/ledger.sqlite');
require_once dirname(__DIR__) . '/host-agent/lib/Sessions.php';

use HostAgent\Launch\LedgerService;
use HostAgent\Launch\SessionControl;
use HostAgent\Stores\LaunchLedgerStore;

function attempt(callable $fn): array
{
    try {
        $r = $fn();

        return is_array($r) ? $r : ['ok' => '<error>', 'message' => 'not an array'];
    } catch (Throwable $e) {
        return ['ok' => '<error>', 'message' => $e::class . ': ' . $e->getMessage()];
    }
}

/**
 * The lines of the Results block as [label => list of values]. A value is the text after `Label:` on its
 * own line plus the lines that follow until the next label; `-` shows an empty list or none.
 *
 * @return array<string, list<string>>|null null when there is no `Results:` line
 */
function results_block(string $out): ?array
{
    $lines = explode("\n", $out);
    $start = null;
    foreach ($lines as $i => $line) {
        if (preg_match('/^\s*Results:/', $line) === 1) {
            $start = $i;
            break;
        }
    }
    if ($start === null) {
        return null;
    }
    $block = [];
    $current = null;
    $first = trim((string) preg_replace('/^\s*Results:/', '', $lines[$start]));
    if ($first !== '') {
        $block['Results'] = [$first];
    }
    for ($i = $start + 1, $count = count($lines); $i < $count; $i++) {
        $line = $lines[$i];
        if (trim($line) === '') {
            continue;
        }
        if (preg_match('/^\s*(Final|Commits|PRs|Tests|Dibs):\s?(.*)$/', $line, $m) === 1) {
            $current = $m[1];
            $block[$current] = trim($m[2]) === '' ? [] : [trim($m[2])];
            continue;
        }
        if ($current === null) {
            break;
        }
        $block[$current][] = trim($line);
    }

    return $block;
}

$controls = '/[\x00-\x08\x0b-\x1f\x7f\x{80}-\x{9f}]/u';
$rowA = ['agent' => 'claude', 'conversation_id' => 'conv-1', 'session_name' => 'claude-headless-1', 'workdir' => '/w/a', 'runtime' => 'headless', 'model' => 'opus', 'effort' => 'high', 'profile' => 'work',
    'task_id' => 3036, 'launcher' => 'cli', 'launcher_id' => 'l-1', 'parent' => null, 'title' => 'Alpha', 'tags' => ['alpha'], 'previous_conversation_id' => null, 'transcript_path' => '/t/1.jsonl',
    'first_seen_at' => 1000, 'last_seen_at' => 2000, 'archived_at' => 3000, 'end_reason' => 'killed by user', 'end_state' => 'done'];
$events = [
    ['id' => 1, 'agent' => 'claude', 'conversation_id' => 'conv-1', 'kind' => 'goal', 'value' => 'Ship the read surface', 'at' => 1100],
    ['id' => 2, 'agent' => 'claude', 'conversation_id' => 'conv-1', 'kind' => 'state', 'value' => 'All planned work is done.', 'at' => 1300],
];
$results = [
    'final_message' => 'All planned work is done.',
    'commits' => [['sha' => 'abc1234', 'subject' => 'Subject one'], ['sha' => 'def5678', 'subject' => 'Subject two']],
    'prs' => ['https://github.com/loki495/sessioneer/pull/12', 'https://github.com/loki495/sessioneer/pull/13'],
    'tests' => [['command' => 'tests/run.sh', 'ok' => true], ['command' => 'composer phpstan', 'ok' => false], ['command' => 'vendor/bin/pest', 'ok' => null]],
    'dibs' => [['action' => 'comment', 'issue_id' => 3036, 'at' => 1796119211], ['action' => 'complete', 'issue_id' => 3037, 'at' => 1796119213]],
    'source_entries' => 22,
    'extracted_at' => 1796200000,
];
$empty = ['final_message' => null, 'commits' => [], 'prs' => [], 'tests' => [], 'dibs' => [], 'source_entries' => 0, 'extracted_at' => 1796200000];

// ------------------------------------------------------------------ H: host side

echo "H1: ledger_show carries the results\n";
lr_fresh('h1');
lr_ledger('claude', 'conv-1', 2000, ['session_name' => 'claude-headless-1', 'task_id' => 3036]);
LaunchLedgerStore::record_event('claude', 'conv-1', 'goal', 'A goal', 1100);
lr_ledger('claude', 'conv-2', 1500);
$plain = attempt(static fn () => LedgerService::show(['target' => 'conv-1']));
assert_equal(true, $plain['ok'] ?? null, 'precondition: show() works');
assert_true(array_key_exists('results', $plain) && $plain['results'] === null, 'a conversation with no results: `results` is present and null (reply keys: ' . implode(',', array_keys($plain)) . ')');
assert_equal(1, count($plain['events'] ?? []), 'events unchanged');
assert_equal('conv-1', $plain['row']['conversation_id'] ?? null, 'row unchanged');
assert_equal(true, lr_write_results('claude', 'conv-1', lr_sample_results(), 1796200000), 'precondition: results written');
$expectedResults = lr_results('claude', 'conv-1');
$shown = attempt(static fn () => LedgerService::show(['target' => 'conv-1']));
assert_equal($expectedResults, $shown['results'] ?? '<missing>', 'show() returns the decoded results, extracted_at included');
$byName = attempt(static fn () => LedgerService::show(['target' => 'claude-headless-1']));
assert_equal($expectedResults, $byName['results'] ?? '<missing>', 'a target given as a session name resolves to the same results');
$neighbour = attempt(static fn () => LedgerService::show(['target' => 'conv-2']));
assert_true(array_key_exists('results', $neighbour) && $neighbour['results'] === null, 'a neighbouring conversation still shows null');
$listed = attempt(static fn () => LedgerService::list([]));
foreach ($listed['rows'] ?? [] as $row) {
    assert_true(!array_key_exists('results', $row) && !array_key_exists('ledger_results', $row), 'ledger_list row ' . ($row['conversation_id'] ?? '?') . ' carries no results');
}
assert_equal(['agent', 'archived_at', 'conversation_id'], array_values(array_intersect(['agent', 'archived_at', 'conversation_id'], array_keys($listed['rows'][0] ?? []))), 'ledger_list rows keep their ledger columns');
$refused = attempt(static fn () => LedgerService::show(['target' => 'nope']));
assert_equal(false, $refused['ok'] ?? null, 'an unknown target is still refused');
assert_true(!array_key_exists('results', $refused), 'and the refusal has no results key');
$viaDispatch = attempt(static fn () => dispatch_action(['action' => 'ledger_show', 'target' => 'conv-1']));
assert_equal($expectedResults, $viaDispatch['results'] ?? '<missing>', 'dispatch_action ledger_show carries the results');

echo "H2: the launch_show fallback carries ledger_results\n";
$fallback = attempt(static fn () => LedgerService::as_shown('conv-1'));
assert_equal($expectedResults, $fallback['ledger_results'] ?? '<missing>', 'as_shown() has ledger_results');
foreach (['ok', 'name', 'archived', 'status', 'agent', 'runtime', 'workdir', 'title', 'agent_session_id', 'task_id', 'tags', 'ledger', 'ledger_events', 'record'] as $key) {
    assert_true(array_key_exists($key, $fallback), "as_shown() still has {$key}");
}
$noResults = attempt(static fn () => LedgerService::as_shown('conv-2'));
assert_true(array_key_exists('ledger_results', $noResults) && $noResults['ledger_results'] === null, 'a conversation with no results: ledger_results is present and null');
$viaShow = attempt(static fn () => SessionControl::show(['target' => 'conv-1']));
assert_equal($expectedResults, $viaShow['ledger_results'] ?? '<missing>', 'SessionControl::show() fallback carries ledger_results');
$viaLaunch = attempt(static fn () => dispatch_action(['action' => 'launch_show', 'target' => 'conv-1']));
assert_equal($expectedResults, $viaLaunch['ledger_results'] ?? '<missing>', 'dispatch_action launch_show fallback carries ledger_results');
assert_equal('conv-1', $viaLaunch['agent_session_id'] ?? null, 'and the existing keys survive the dispatcher');

// ------------------------------------------------------------------ C: CLI

$rig = new CliFlowRig('ledger-results-cli-' . getmypid());

try {
    $detail = static fn (mixed $res, array $row = []): array => ['ok' => true, 'row' => $row + $rowA, 'events' => $events, 'results' => $res];

    echo "C1: Results block in the plain detail\n";
    $rig->reply($detail($results));
    [$code, $out, $err] = $rig->run(['--ledger', 'conv-1']);
    assert_equal([0, ''], [$code, $err], 'exit 0 and nothing on stderr');
    $eventsAt = strpos($out, 'Events:');
    $resultsAt = strpos($out, 'Results:');
    $lastEventAt = $resultsAt === false ? false : strrpos(substr($out, 0, $resultsAt), 'All planned work is done.');
    assert_true($eventsAt !== false && $lastEventAt !== false && $lastEventAt > $eventsAt, 'the Results block comes after the Events lines');
    $b = results_block($out);
    assert_equal(['Final', 'Commits', 'PRs', 'Tests', 'Dibs'], is_array($b) ? array_keys($b) : $b, 'the block has Final, Commits, PRs, Tests, Dibs in that order');
    assert_equal(['All planned work is done.'], $b['Final'] ?? null, 'Final: the message');
    assert_equal(['abc1234 Subject one', 'def5678 Subject two'], $b['Commits'] ?? null, 'Commits: one `<sha> <subject>` line each');
    assert_equal(['https://github.com/loki495/sessioneer/pull/12', 'https://github.com/loki495/sessioneer/pull/13'], $b['PRs'] ?? null, 'PRs: one URL per line');
    assert_equal(['ok tests/run.sh', 'FAIL composer phpstan', '? vendor/bin/pest'], $b['Tests'] ?? null, 'Tests: ok / FAIL / ? and the command');
    assert_equal(['comment #3036', 'complete #3037'], $b['Dibs'] ?? null, 'Dibs: `<action> #<issue_id>`');
    assert_equal(1, count($rig->requests()), 'one request');
    $request = $rig->requests()[0] ?? [];
    assert_equal(['action' => 'ledger_show', 'target' => 'conv-1'], $request, 'the request is still the one ledger_show');

    echo "C1: empty lists and no message\n";
    $rig->reply($detail($empty));
    [$code, $out] = $rig->run(['--ledger', 'conv-1']);
    $b = results_block($out);
    assert_equal(0, $code, 'exit 0');
    assert_equal(['Final' => ['-'], 'Commits' => ['-'], 'PRs' => ['-'], 'Tests' => ['-'], 'Dibs' => ['-']], $b, 'a null message and empty lists print `-` for each');

    echo "C1: no results\n";
    foreach (['null' => $detail(null), 'absent (older host)' => ['ok' => true, 'row' => $rowA, 'events' => $events]] as $label => $reply) {
        $rig->reply($reply);
        [$code, $out] = $rig->run(['--ledger', 'conv-1']);
        assert_equal(0, $code, "{$label}: exit 0");
        $lines = array_map('trim', explode("\n", $out));
        assert_true(in_array('Results: -', $lines, true), "{$label}: the block is a single `Results: -` line");
        $b = results_block($out);
        assert_equal(['Results' => ['-']], $b, "{$label}: nothing else follows it");
        assert_true(strpos($out, 'Results:') > strpos($out, 'Events:'), "{$label}: after Events:");
    }

    echo "C1: Final is cut to 500 characters\n";
    $long = str_repeat('0123456789', 70);
    $rig->reply($detail(['final_message' => $long] + $results));
    [, $out] = $rig->run(['--ledger', 'conv-1']);
    $final = results_block($out)['Final'][0] ?? '';
    assert_equal(substr($long, 0, 500), $final, 'exactly the first 500 characters');
    $exact = str_repeat('é', 500);
    $rig->reply($detail(['final_message' => $exact . 'TAIL'] + $results));
    [, $out] = $rig->run(['--ledger', 'conv-1']);
    assert_equal($exact, results_block($out)['Final'][0] ?? '', 'the cut counts characters, not bytes');
    $rig->reply($detail(['final_message' => 'short'] + $results));
    [, $out] = $rig->run(['--ledger', 'conv-1']);
    assert_equal('short', results_block($out)['Final'][0] ?? '', 'a short message is printed whole');

    echo "C2: hostile values never reach the terminal\n";
    $hostile = "before\x1b[31m\n\t\x7f\u{009b}after";
    $hostileResults = [
        'final_message' => $hostile . "\nSecond line of the message",
        'commits' => [['sha' => $hostile, 'subject' => $hostile]],
        'prs' => [$hostile],
        'tests' => [['command' => $hostile, 'ok' => true]],
        'dibs' => [['action' => $hostile, 'issue_id' => 5, 'at' => 1]],
    ] + $results;
    $rig->reply($detail($hostileResults));
    [$code, $out] = $rig->run(['--ledger', 'conv-1']);
    assert_equal(0, $code, 'exit 0');
    assert_equal(0, preg_match($controls, $out), 'no control character in the output');
    $b = results_block($out);
    assert_equal(['Final', 'Commits', 'PRs', 'Tests', 'Dibs'], is_array($b) ? array_keys($b) : $b, 'the block structure survives (no line smuggled in)');
    assert_equal(1, count($b['Final'] ?? []), 'Final stays one line');
    assert_true(str_starts_with($b['Final'][0] ?? '', 'before[31mafter'), 'Final is sanitized, not dropped');
    assert_equal([1, 1, 1, 1], [count($b['Commits'] ?? []), count($b['PRs'] ?? []), count($b['Tests'] ?? []), count($b['Dibs'] ?? [])], 'one line per item');
    foreach (['Commits', 'PRs', 'Tests', 'Dibs'] as $label) {
        assert_contains('before[31mafter', $b[$label][0] ?? '', "{$label}: the hostile field is sanitized, not dropped");
    }

    echo "C3: --json, --show --json, and the list\n";
    $reply = $detail($results);
    $rig->reply($reply);
    [$code, $out] = $rig->run(['--ledger', '--json', 'conv-1']);
    $decoded = json_decode($out, true);
    assert_equal(0, $code, '--json: exit 0');
    assert_equal($results, $decoded['results'] ?? '<missing>', '--json carries results as the host sent them');
    assert_true(!str_contains($out, 'Results:'), '--json has none of the plain text');
    $rig->reply($detail(null));
    [, $out] = $rig->run(['--ledger', '--json', 'conv-1']);
    $decoded = json_decode($out, true);
    assert_true(is_array($decoded) && array_key_exists('results', $decoded) && $decoded['results'] === null, '--json with no results carries results: null');
    $fallback = ['ok' => true, 'name' => 'claude-headless-1', 'archived' => true, 'status' => 'archived', 'agent' => 'claude', 'runtime' => 'headless', 'workdir' => '/w/a', 'title' => 'Alpha',
        'agent_session_id' => 'conv-1', 'task_id' => 3036, 'tags' => ['alpha'], 'ledger' => $rowA, 'ledger_events' => $events, 'ledger_results' => $results, 'record' => []];
    $rig->reply($fallback);
    [$code, $out] = $rig->run(['--show', 'conv-1', '--json']);
    assert_equal([0, $fallback], [$code, json_decode($out, true)], '--show --json passes ledger_results through');
    $rig->reply(['ok' => true, 'rows' => [$rowA]]);
    [$code, $out] = $rig->run(['--ledger']);
    assert_equal([0, "conv-1\tclaude\tarchived\t3036\tclaude-headless-1\t/w/a\tAlpha\n"], [$code, $out], 'the plain list is unchanged and prints no results');
} finally {
    $rig->stop();
}

test_exit();
