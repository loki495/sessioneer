<?php
declare(strict_types=1);

/**
 * `bin/sessioneer --history-search QUERY [--agent A] [--workdir DIR] [--task N] [--since TIME] [--until TIME]
 * [--limit N] [--json]`: the option rules (refused before any request), the one `history_search` request it
 * sends, and what is printed for matches, no matches, hostile and refused replies. The host agent is the
 * canned-reply stub of tests/lib/cli_flow.php; nothing here reaches a real agent, tmux or a database.
 *
 *  - option rules: other actions, launch-only options, a missing or empty query, a bad --task, --since, --until
 *    or --limit and a repeated option are refused with exit 1, "sessioneer: ..." on stderr and no request;
 *  - request: q and only the filters given (--task as task_id, --since/--until read with strtotime, --limit as
 *    an integer), never a workdir taken from the cwd, in or out of a session;
 *  - plain output: one tab-separated line per match (conversation id, agent, live|archived, Y-m-d H:i, role,
 *    task id or -, snippet) in host order; "No history matches." when empty;
 *  - --json prints the host reply pretty, also when empty;
 *  - control characters in any printed field never reach the terminal and cannot add tabs or lines;
 *  - a host refusal exits 1 with "sessioneer: <message>" on stderr and nothing on stdout.
 */

require __DIR__ . '/lib/cli_flow.php';

$rig = new CliFlowRig('cli-history-search-' . getmypid());

/** @param array<string, mixed> $request @return array<string, mixed> the request without a sender stamp, keys sorted */
function normalized(array $request): array
{
    unset($request['from']);
    ksort($request);

    return $request;
}

$controls = '/[\x00-\x08\x0b-\x1f\x7f\x{80}-\x{9f}]/u';
$since = '2026-12-01T00:00:00Z';
$until = '2026-12-20 12:00';

$match = static fn (array $over = []): array => $over + ['agent' => 'claude', 'conversation_id' => 'conv-1', 'entry_id' => 7, 'role' => 'user', 'kind' => 'text', 'tool_name' => null, 'at' => 1766400000,
    'snippet' => 'deploy the zebra service', 'session_name' => 'claude-headless-1', 'title' => 'Alpha', 'workdir' => '/w/a', 'task_id' => 3036, 'archived' => false];

try {
    echo "Option rules are enforced before any request\n";
    foreach ([
        '--list' => ['--history-search', 'zebra', '--list'],
        '--kill' => ['--history-search', 'zebra', '--kill', 'x'],
        '--show' => ['--history-search', 'zebra', '--show', 'x'],
        '--send' => ['--history-search', 'zebra', '--send', 'x'],
        '--ledger' => ['--history-search', 'zebra', '--ledger'],
        '--wait' => ['--history-search', 'zebra', '--wait'],
        '--resume' => ['--history-search', 'zebra', '--resume', 'abc'],
        '--model' => ['--history-search', 'zebra', '--model', 'x'],
        '--archived' => ['--history-search', 'zebra', '--archived'],
        '--live' => ['--history-search', 'zebra', '--live'],
        '--force' => ['--history-search', 'zebra', '--force'],
        '--task not a number' => ['--history-search', 'zebra', '--task', 'abc'],
        '--task of zero' => ['--history-search', 'zebra', '--task', '0'],
        '--task with trailing text' => ['--history-search', 'zebra', '--task', '12x'],
        '--since not a time' => ['--history-search', 'zebra', '--since', 'garbage in garbage out'],
        '--until not a time' => ['--history-search', 'zebra', '--until', 'garbage in garbage out'],
        '--limit not a number' => ['--history-search', 'zebra', '--limit', 'abc'],
        '--limit of zero' => ['--history-search', 'zebra', '--limit', '0'],
        '--limit over 100' => ['--history-search', 'zebra', '--limit', '101'],
        '--limit with trailing text' => ['--history-search', 'zebra', '--limit', '5x'],
        'a repeated --agent' => ['--history-search', 'zebra', '--agent', 'claude', '--agent', 'codex'],
        'an empty query' => ['--history-search', ''],
        'a blank query' => ['--history-search', '   '],
        '--until without --history-search' => ['--list', '--until', '2026-12-01'],
    ] as $label => $args) {
        $rig->reset();
        [$code, $out, $err] = $rig->run($args);
        assert_equal(1, $code, "{$label}: exit 1");
        assert_true(str_starts_with($err, 'sessioneer: '), "{$label}: stderr says why, prefixed with sessioneer: (got " . var_export($err, true) . ')');
        assert_equal('', $out, "{$label}: nothing on stdout");
        assert_equal([], $rig->requests(), "{$label}: no request reached the host");
    }
    foreach (['--task' => ['--task', 'abc'], '--since' => ['--since', 'garbage in garbage out'], '--until' => ['--until', 'garbage in garbage out'], '--limit' => ['--limit', '0']] as $name => $extra) {
        $rig->reset();
        [, , $err] = $rig->run(['--history-search', 'zebra', ...$extra]);
        assert_true(str_contains($err, $name), "a bad {$name} names the option (got " . var_export($err, true) . ')');
    }

    echo "The requests\n";
    $rig->reply(['ok' => true, 'matches' => [], 'truncated' => false]);
    foreach (['inside a session' => ['SESSIONEER_SELF' => 'cc-self'], 'outside a session' => ['SESSIONEER_SELF' => false], 'inside a Codex session' => ['SESSIONEER_SELF' => false, 'CODEX_THREAD_ID' => 'thread-1']] as $label => $env) {
        foreach ([['--history-search', 'zebra'], ['--history-search', 'zebra', '--json']] as $args) {
            $rig->reset();
            [$code] = $rig->run($args, $env);
            assert_equal(0, $code, implode(' ', $args) . " {$label}: exit 0");
            assert_equal([['action' => 'history_search', 'q' => 'zebra']], array_map('normalized', $rig->requests()), implode(' ', $args) . " {$label}: exactly one history_search request with only q (the cwd is not a workdir)");
        }
    }
    foreach ([
        'every filter' => [['--history-search', 'zebra giraffe', '--agent', 'claude', '--workdir', '/w/a', '--task', '3036', '--since', $since, '--until', $until, '--limit', '50'],
            ['action' => 'history_search', 'q' => 'zebra giraffe', 'agent' => 'claude', 'workdir' => '/w/a', 'task_id' => 3036, 'since' => strtotime($since), 'until' => strtotime($until), 'limit' => 50]],
        '--agent alone' => [['--history-search', 'zebra', '--agent', 'codex'], ['action' => 'history_search', 'q' => 'zebra', 'agent' => 'codex']],
        '--workdir alone' => [['--history-search', 'zebra', '--workdir', '/w/a'], ['action' => 'history_search', 'q' => 'zebra', 'workdir' => '/w/a']],
        '--task alone' => [['--history-search', 'zebra', '--task', '12'], ['action' => 'history_search', 'q' => 'zebra', 'task_id' => 12]],
        '--since alone' => [['--history-search', 'zebra', '--since', $since], ['action' => 'history_search', 'q' => 'zebra', 'since' => strtotime($since)]],
        '--until alone, read like --since' => [['--history-search', 'zebra', '--until', $until], ['action' => 'history_search', 'q' => 'zebra', 'until' => strtotime($until)]],
        '--limit alone' => [['--history-search', 'zebra', '--limit', '100'], ['action' => 'history_search', 'q' => 'zebra', 'limit' => 100]],
        'filters before the query option' => [['--agent', 'codex', '--history-search', 'zebra'], ['action' => 'history_search', 'q' => 'zebra', 'agent' => 'codex']],
        'FTS characters pass through untouched' => [['--history-search', '"a*" OR (b:c) -d NEAR'], ['action' => 'history_search', 'q' => '"a*" OR (b:c) -d NEAR']],
        'with --json' => [['--history-search', 'zebra', '--json', '--task', '3036'], ['action' => 'history_search', 'q' => 'zebra', 'task_id' => 3036]],
    ] as $label => [$args, $expected]) {
        $rig->reset();
        [$code] = $rig->run($args);
        assert_equal(0, $code, "{$label}: exit 0");
        $requests = $rig->requests();
        assert_equal(1, count($requests), "{$label}: one request");
        assert_equal(normalized($expected), normalized($requests[0] ?? []), "{$label}: the request carries exactly the options given");
        assert_true(is_int(($requests[0] ?? [])['limit'] ?? 0) && is_int(($requests[0] ?? [])['task_id'] ?? 0) && is_int(($requests[0] ?? [])['since'] ?? 0), "{$label}: numbers are sent as integers");
    }

    echo "Plain output\n";
    $archived = $match(['conversation_id' => 'conv-2', 'agent' => 'codex', 'role' => 'assistant', 'task_id' => null, 'archived' => true, 'at' => 1766500000, 'snippet' => '...zebra from codex...']);
    $rig->reply(['ok' => true, 'matches' => [$archived, $match()], 'truncated' => false]);
    $rig->reset();
    [$code, $out, $err] = $rig->run(['--history-search', 'zebra']);
    assert_equal([0, ''], [$code, $err], 'matches: exit 0 and nothing on stderr');
    assert_equal(
        "conv-2\tcodex\tarchived\t" . date('Y-m-d H:i', 1766500000) . "\tassistant\t-\t...zebra from codex...\n"
        . "conv-1\tclaude\tlive\t" . date('Y-m-d H:i', 1766400000) . "\tuser\t3036\tdeploy the zebra service\n",
        $out,
        'one tab-separated line per match in host order: conversation, agent, archived|live, time, role, task or -, snippet'
    );

    $hostile = "before\x1b[31m\n\t\x7f\u{009b}after";
    $hostileMatch = $match(['conversation_id' => $hostile, 'agent' => $hostile, 'role' => $hostile, 'snippet' => $hostile]);
    $rig->reply(['ok' => true, 'matches' => [$hostileMatch, $match()], 'truncated' => false]);
    [$code, $out] = $rig->run(['--history-search', 'zebra']);
    assert_equal(0, $code, 'hostile fields: exit 0');
    assert_equal(0, preg_match($controls, $out), 'hostile fields: no control character reaches the terminal');
    $lines = explode("\n", rtrim($out, "\n"));
    assert_equal(2, count($lines), 'hostile fields: still one line per match (no newline smuggled in)');
    assert_equal([6, 6], array_map(static fn (array|string $l): int => substr_count((string)$l, "\t"), $lines), 'hostile fields: still exactly six tab separators per line (no tab smuggled in)');
    assert_equal(4, substr_count($lines[0] ?? '', 'before[31mafter'), 'hostile fields: the four hostile fields are sanitized, not dropped');

    $rig->reply(['ok' => true, 'matches' => [], 'truncated' => false]);
    [$code, $out, $err] = $rig->run(['--history-search', 'zebra']);
    assert_equal([0, "No history matches.\n", ''], [$code, $out, $err], 'no matches: says so on stdout, exit 0, nothing on stderr');

    echo "--json\n";
    $reply = ['ok' => true, 'matches' => [$archived, $match()], 'truncated' => true];
    $rig->reply($reply);
    [$code, $out] = $rig->run(['--history-search', 'zebra', '--json']);
    assert_equal([0, $reply], [$code, json_decode($out, true)], '--json: exit 0 and stdout is the host reply');
    assert_true(str_contains(rtrim($out), "\n") && !str_contains($out, "\tcodex\t"), '--json: pretty-printed over several lines, none of the plain list');
    $rig->reply(['ok' => true, 'matches' => [], 'truncated' => false]);
    [$code, $out] = $rig->run(['--history-search', 'zebra', '--json']);
    assert_equal([0, ['ok' => true, 'matches' => [], 'truncated' => false]], [$code, json_decode($out, true)], '--json with no matches prints the reply, not the plain message');

    echo "Refused by the host\n";
    $refusal = ['ok' => false, 'message' => 'limit must be an integer from 1 to 100'];
    $rig->reply($refusal);
    [$code, $out, $err] = $rig->run(['--history-search', 'zebra']);
    assert_equal([1, '', "sessioneer: limit must be an integer from 1 to 100\n"], [$code, $out, $err], 'plain: exit 1, the message on stderr, stdout empty');
    [$code, $out] = $rig->run(['--history-search', 'zebra', '--json']);
    assert_equal([1, $refusal], [$code, json_decode($out, true)], '--json: exit 1 and the host reply on stdout');
    $rig->reply(['ok' => false, 'message' => "bad\x1b[31m\nnews"]);
    [$code, $out, $err] = $rig->run(['--history-search', 'zebra']);
    assert_equal(1, $code, 'a hostile refusal: exit 1');
    assert_equal(0, preg_match('/[\x00-\x09\x0b-\x1f\x7f\x{80}-\x{9f}]/u', rtrim($err, "\n")), 'a hostile refusal: no control character in the message on stderr');
    $rig->reply(['ok' => false]);
    [$code, $out, $err] = $rig->run(['--history-search', 'zebra']);
    assert_equal([1, ''], [$code, $out], 'a refusal with no message: exit 1, stdout empty');
    assert_true(str_starts_with($err, 'sessioneer: '), 'a refusal with no message: stderr still says sessioneer:');
} finally {
    $rig->stop();
}

test_exit();
