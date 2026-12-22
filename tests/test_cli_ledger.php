<?php
declare(strict_types=1);

/**
 * `bin/sessioneer --ledger [TARGET] [--json] [--task N] [--workdir DIR] [--since TIME] [--agent A] [--archived|--live]`
 * and `--show TARGET` for a session only the ledger remembers (ledger step 5): the option rules (refused before
 * any request), the one request each form sends, and what is printed for ok, empty, hostile and refused replies.
 * The host agent is the canned-reply stub of tests/lib/cli_flow.php; nothing here reaches a real agent, tmux,
 * the ledger file or Dibs.
 *
 *  - option rules: other actions, launch-only options, --archived with --live, a bad --task or --since, and
 *    --archived/--live without --ledger are refused with exit 1, "sessioneer: ..." on stderr and no request;
 *  - requests: `ledger_list` without TARGET carrying only the filters given (never the cwd as a workdir),
 *    `ledger_show` with TARGET (and --agent), never a `from` key, in or out of a session;
 *  - plain list: one tab-separated line per row (conversation id, agent, archived|live, task or -, session or -,
 *    workdir or -, title or -), host order, "No ledger rows." when empty;
 *  - plain detail: the header, the labelled lines, then "Events:" and "<time><TAB><kind><TAB><value>" per event;
 *  - --json prints the host reply pretty; a refusal exits 1 with "sessioneer: <message>" on stderr;
 *  - control characters in any field never reach the terminal (and cannot add tabs or lines to the list);
 *  - --show prints a ledger-only session like --ledger TARGET, a live session as before.
 */

require __DIR__ . '/lib/cli_flow.php';

$rig = new CliFlowRig('cli-ledger-' . getmypid());

/** A request with its keys in a fixed order, for a comparison that does not depend on key order. @param array<string, mixed> $request */
function sorted_request(array $request): array
{
    ksort($request);

    return $request;
}

/** The first line of $out whose trimmed text starts with $label (an optional colon after it), or null. */
function labelled(string $out, string $label): ?string
{
    foreach (explode("\n", $out) as $line) {
        if (preg_match('/^\s*' . preg_quote($label, '/') . ':?(\s|$)/i', $line) === 1) {
            return $line;
        }
    }

    return null;
}

$controls = '/[\x00-\x08\x0b-\x1f\x7f\x{80}-\x{9f}]/u';
$since = '2026-12-01T00:00:00Z';

$rowA = ['agent' => 'claude', 'conversation_id' => 'conv-1', 'session_name' => 'claude-headless-1', 'workdir' => '/w/a', 'runtime' => 'headless', 'model' => 'opus', 'effort' => 'high', 'profile' => 'work',
    'task_id' => 3036, 'launcher' => 'cli', 'launcher_id' => 'l-1', 'parent' => null, 'title' => 'Alpha', 'tags' => ['alpha', 'beta'], 'previous_conversation_id' => 'conv-0', 'transcript_path' => '/t/1.jsonl',
    'first_seen_at' => 1000, 'last_seen_at' => 2000, 'archived_at' => null, 'end_reason' => null, 'end_state' => null];
$rowB = ['agent' => 'codex', 'conversation_id' => 'conv-2', 'session_name' => null, 'workdir' => null, 'runtime' => null, 'model' => null, 'effort' => null, 'profile' => null,
    'task_id' => null, 'launcher' => null, 'launcher_id' => null, 'parent' => null, 'title' => null, 'tags' => [], 'previous_conversation_id' => null, 'transcript_path' => null,
    'first_seen_at' => 500, 'last_seen_at' => 600, 'archived_at' => 700, 'end_reason' => 'session gone', 'end_state' => null];
$detailRow = ['archived_at' => 3000, 'end_reason' => 'killed by user', 'end_state' => 'done'] + $rowA;
$events = [
    ['id' => 1, 'agent' => 'claude', 'conversation_id' => 'conv-1', 'kind' => 'goal', 'value' => 'Ship the read surface', 'at' => 1100],
    ['id' => 2, 'agent' => 'claude', 'conversation_id' => 'conv-1', 'kind' => 'now', 'value' => 'writing the CLI', 'at' => 1200],
    ['id' => 3, 'agent' => 'claude', 'conversation_id' => 'conv-1', 'kind' => 'state', 'value' => 'All planned work is done.', 'at' => 1300],
];

try {
    echo "Option rules are enforced before any request\n";
    foreach ([
        '--list' => ['--ledger', '--list'],
        '--kill' => ['--ledger', '--kill', 'x'],
        '--show' => ['--ledger', '--show', 'x'],
        '--send' => ['--ledger', '--send', 'x'],
        '--dropped' => ['--ledger', '--dropped'],
        '--spawned' => ['--ledger', '--spawned'],
        '--peers' => ['--ledger', '--peers'],
        '--usage' => ['--ledger', '--usage'],
        '--wait' => ['--ledger', '--wait'],
        '--resume' => ['--ledger', '--resume', 'abc'],
        '--model' => ['--ledger', '--model', 'x'],
        '--effort' => ['--ledger', '--effort', 'high'],
        '--profile' => ['--ledger', '--profile', 'work'],
        '--mode' => ['--ledger', '--mode', 'plan'],
        '--force' => ['--ledger', '--force'],
        '--history' => ['--ledger', '--history', '3'],
        '--archived with --live' => ['--ledger', '--archived', '--live'],
        '--task not a number' => ['--ledger', '--task', 'abc'],
        '--task of zero' => ['--ledger', '--task', '0'],
        '--task with trailing text' => ['--ledger', '--task', '12x'],
        '--since not a time' => ['--ledger', '--since', 'garbage in garbage out'],
        '--archived without --ledger' => ['--list', '--archived'],
        '--live without --ledger' => ['--list', '--live'],
    ] as $label => $args) {
        $rig->reset();
        [$code, $out, $err] = $rig->run($args);
        assert_true($label === '--since not a time' ? $code !== 0 : $code === 1, "{$label}: exit " . ($label === '--since not a time' ? 'non-zero' : '1 like every other option refusal') . " (got {$code})");
        assert_true(str_starts_with($err, 'sessioneer: '), "{$label}: stderr says why, prefixed with sessioneer: (got " . var_export($err, true) . ')');
        assert_equal('', $out, "{$label}: nothing on stdout");
        assert_equal([], $rig->requests(), "{$label}: no request reached the host");
    }
    $rig->reset();
    [, , $err] = $rig->run(['--ledger', '--since', 'garbage in garbage out']);
    assert_true(str_contains($err, '--since'), 'a bad --since names the option');

    echo "The requests\n";
    $rig->reply(['ok' => true, 'rows' => []]);
    foreach (['inside a session' => ['SESSIONEER_SELF' => 'cc-self'], 'outside a session' => ['SESSIONEER_SELF' => false], 'inside a Codex session' => ['SESSIONEER_SELF' => false, 'CODEX_THREAD_ID' => 'thread-1']] as $label => $env) {
        foreach ([['--ledger'], ['--ledger', '--json']] as $args) {
            $rig->reset();
            [$code] = $rig->run($args, $env);
            assert_equal(0, $code, implode(' ', $args) . " {$label}: exit 0");
            assert_equal([['action' => 'ledger_list']], $rig->requests(), implode(' ', $args) . " {$label}: exactly one ledger_list request, with no from, no workdir (the cwd is not a filter) and no other key");
        }
    }
    foreach ([
        'every filter' => [['--ledger', '--task', '3036', '--workdir', '/w/a', '--since', $since, '--agent', 'claude', '--archived'], ['action' => 'ledger_list', 'task_id' => 3036, 'workdir' => '/w/a', 'since' => strtotime($since), 'agent' => 'claude', 'archived' => true]],
        '--live' => [['--ledger', '--live'], ['action' => 'ledger_list', 'archived' => false]],
        '--task alone' => [['--ledger', '--task', '3036'], ['action' => 'ledger_list', 'task_id' => 3036]],
        '--workdir alone' => [['--ledger', '--workdir', '/w/a'], ['action' => 'ledger_list', 'workdir' => '/w/a']],
        '--since alone' => [['--ledger', '--since', $since], ['action' => 'ledger_list', 'since' => strtotime($since)]],
        '--agent alone' => [['--ledger', '--agent', 'codex'], ['action' => 'ledger_list', 'agent' => 'codex']],
        '--task with a Codex agent' => [['--ledger', '--task', '3040', '--agent', 'codex'], ['action' => 'ledger_list', 'task_id' => 3040, 'agent' => 'codex']],
        'with --json' => [['--ledger', '--json', '--task', '3036'], ['action' => 'ledger_list', 'task_id' => 3036]],
        'a conversation id' => [['--ledger', 'conv-1'], ['action' => 'ledger_show', 'target' => 'conv-1']],
        'a conversation id and --json' => [['--ledger', '--json', 'conv-1'], ['action' => 'ledger_show', 'target' => 'conv-1']],
        'a target and --agent' => [['--ledger', '--agent', 'codex', 'conv-1'], ['action' => 'ledger_show', 'target' => 'conv-1', 'agent' => 'codex']],
    ] as $label => [$args, $expected]) {
        $rig->reset();
        $rig->reply(['ok' => true, 'rows' => [], 'row' => $rowA, 'events' => []]);
        [$code] = $rig->run($args);
        assert_equal(0, $code, "{$label}: exit 0");
        $requests = $rig->requests();
        assert_equal(1, count($requests), "{$label}: one request");
        assert_equal(sorted_request($expected), sorted_request($requests[0] ?? []), "{$label}: the request carries exactly the options given, no from");
    }

    echo "Plain list\n";
    $rig->reply(['ok' => true, 'rows' => [$rowB, $rowA]]);
    $rig->reset();
    [$code, $out, $err] = $rig->run(['--ledger']);
    assert_equal([0, ''], [$code, $err], 'a list: exit 0 and nothing on stderr');
    assert_equal(
        "conv-2\tcodex\tarchived\t-\t-\t-\t-\nconv-1\tclaude\tlive\t3036\tclaude-headless-1\t/w/a\tAlpha\n",
        $out,
        'one tab-separated line per row in host order: conversation, agent, archived|live, task or -, session or -, workdir or -, title or -'
    );

    $hostile = "before\x1b[31m\n\t\x7f\u{009b}after";
    $hostileRow = ['conversation_id' => $hostile, 'agent' => $hostile, 'session_name' => $hostile, 'workdir' => $hostile, 'title' => $hostile] + $rowA;
    $rig->reply(['ok' => true, 'rows' => [$hostileRow, $rowA]]);
    [$code, $out] = $rig->run(['--ledger']);
    assert_equal(0, $code, 'hostile fields: exit 0');
    assert_equal(0, preg_match($controls, $out), 'hostile fields: no control character reaches the terminal');
    $lines = explode("\n", rtrim($out, "\n"));
    assert_equal(2, count($lines), 'hostile fields: still one line per row (no newline smuggled in)');
    assert_equal([6, 6], array_map(static fn (string $l): int => substr_count($l, "\t"), $lines), 'hostile fields: still exactly six tab separators per line (no tab smuggled in)');
    assert_equal(5, substr_count($lines[0] ?? '', 'before[31mafter'), 'hostile fields: the five hostile fields are sanitized, not dropped');

    $rig->reply(['ok' => true, 'rows' => []]);
    [$code, $out, $err] = $rig->run(['--ledger']);
    assert_equal([0, "No ledger rows.\n", ''], [$code, $out, $err], 'no rows: says so on stdout, exit 0, nothing on stderr');

    echo "List --json\n";
    $reply = ['ok' => true, 'rows' => [$rowB, $rowA]];
    $rig->reply($reply);
    [$code, $out] = $rig->run(['--ledger', '--json']);
    assert_equal(0, $code, '--json: exit 0');
    assert_equal($reply, json_decode($out, true), '--json: stdout is the host reply');
    assert_true(str_contains(rtrim($out), "\n"), '--json: pretty-printed over several lines');
    assert_true(!str_contains($out, "\tcodex\t"), '--json: none of the plain list');
    $rig->reply(['ok' => true, 'rows' => []]);
    [$code, $out] = $rig->run(['--ledger', '--json']);
    assert_equal([0, ['ok' => true, 'rows' => []]], [$code, json_decode($out, true)], '--json with no rows prints the reply, not the plain message');

    echo "Plain detail\n";
    $rig->reply(['ok' => true, 'row' => $detailRow, 'events' => $events]);
    $rig->reset();
    [$code, $out, $err] = $rig->run(['--ledger', 'conv-1']);
    assert_equal([0, ''], [$code, $err], 'a detail: exit 0 and nothing on stderr');
    $first = strtok($out, "\n") ?: '';
    assert_true(str_contains($first, 'conv-1') && str_contains($first, 'claude'), 'the header names the conversation and its agent (got ' . var_export($first, true) . ')');
    foreach ([
        'Session' => 'claude-headless-1',
        'Workdir' => '/w/a',
        'Task' => '3036',
        'Launcher' => 'cli',
        'Archived' => 'killed by user',
        'End state' => 'done',
        'Previous conversation' => 'conv-0',
    ] as $label => $value) {
        $line = labelled($out, $label);
        assert_true($line !== null && str_contains($line, $value), "detail: a {$label} line carrying {$value} (got " . var_export($line, true) . ')');
    }
    $tags = labelled($out, 'Tags');
    assert_true($tags !== null && str_contains($tags, 'alpha') && str_contains($tags, 'beta'), 'detail: a Tags line with both tags (got ' . var_export($tags, true) . ')');
    foreach (['First seen', 'Last seen'] as $label) {
        $line = labelled($out, $label);
        assert_true($line !== null && preg_match('/^\s*' . $label . ':?\s+\S/i', $line) === 1, "detail: a {$label} line with a time");
    }
    $eventsAt = strpos($out, "Events:\n");
    assert_true($eventsAt !== false, 'detail: an "Events:" heading line');
    $tail = $eventsAt === false ? '' : substr($out, $eventsAt + strlen("Events:\n"));
    preg_match_all('/^[ ]*([^\t\n]+)\t(goal|now|state|task)\t([^\n]*)$/m', $tail, $matches, PREG_SET_ORDER);
    assert_equal([['goal', 'Ship the read surface'], ['now', 'writing the CLI'], ['state', 'All planned work is done.']], array_map(static fn (array $m): array => [$m[2], $m[3]], $matches), 'detail: one "<time><TAB><kind><TAB><value>" line per event, in host order after the heading');
    assert_true($eventsAt === false || labelled(substr($out, 0, $eventsAt), 'Workdir') !== null, 'detail: the labelled lines come before Events:');

    $hostileDetail = ['session_name' => $hostile, 'workdir' => $hostile, 'end_reason' => $hostile, 'previous_conversation_id' => $hostile, 'launcher' => $hostile, 'tags' => [$hostile]] + $detailRow;
    $hostileEvents = [['kind' => 'goal', 'value' => $hostile] + $events[0]];
    $rig->reply(['ok' => true, 'row' => $hostileDetail, 'events' => $hostileEvents]);
    [$code, $out] = $rig->run(['--ledger', 'conv-1']);
    assert_equal(0, $code, 'hostile detail: exit 0');
    assert_equal(0, preg_match($controls, $out), 'hostile detail: no control character reaches the terminal');
    assert_true(substr_count($out, 'before[31mafter') >= 7, 'hostile detail: every hostile field, event value included, is sanitized not dropped (found ' . substr_count($out, 'before[31mafter') . ')');
    preg_match_all('/^[ ]*([^\t\n]+)\tgoal\t([^\n]*)$/m', $out, $hostileEventLines, PREG_SET_ORDER);
    assert_equal(['before[31mafter'], array_map(static fn (array $m): string => $m[2], $hostileEventLines), 'hostile detail: the event is still exactly one line');

    echo "Detail --json\n";
    $reply = ['ok' => true, 'row' => $detailRow, 'events' => $events];
    $rig->reply($reply);
    [$code, $out] = $rig->run(['--ledger', '--json', 'conv-1']);
    assert_equal([0, $reply], [$code, json_decode($out, true)], '--json: exit 0 and the host reply on stdout');
    assert_true(str_contains(rtrim($out), "\n") && !str_contains($out, 'Events:'), '--json: pretty-printed, none of the plain text');

    echo "Refused by the host\n";
    $refusal = ['ok' => false, 'message' => "No ledger row found for 'nope'"];
    $rig->reply($refusal);
    [$code, $out, $err] = $rig->run(['--ledger', 'nope']);
    assert_equal([1, '', "sessioneer: No ledger row found for 'nope'\n"], [$code, $out, $err], 'plain detail: exit 1, the message on stderr, stdout empty');
    [$code, $out] = $rig->run(['--ledger', '--json', 'nope']);
    assert_equal([1, $refusal], [$code, json_decode($out, true)], 'detail --json: exit 1 and the host reply on stdout');
    $listRefusal = ['ok' => false, 'message' => 'limit must be an integer from 1 to 1000'];
    $rig->reply($listRefusal);
    [$code, $out, $err] = $rig->run(['--ledger']);
    assert_equal([1, '', "sessioneer: limit must be an integer from 1 to 1000\n"], [$code, $out, $err], 'plain list: exit 1, the message on stderr, stdout empty');
    $rig->reply(['ok' => false, 'message' => "bad\x1b[31m\nnews"]);
    [$code, $out, $err] = $rig->run(['--ledger']);
    assert_equal(1, $code, 'a hostile refusal: exit 1');
    assert_equal(0, preg_match('/[\x00-\x09\x0b-\x1f\x7f\x{80}-\x{9f}]/u', rtrim($err, "\n")), 'a hostile refusal: no control character in the message on stderr');

    echo "--show for a session only the ledger remembers\n";
    $fallback = ['ok' => true, 'name' => 'claude-headless-1', 'archived' => true, 'status' => 'archived', 'agent' => 'claude', 'runtime' => 'headless', 'workdir' => '/w/a', 'title' => 'Alpha',
        'agent_session_id' => 'conv-1', 'task_id' => 3036, 'tags' => ['alpha', 'beta'], 'ledger' => $detailRow, 'ledger_events' => $events, 'record' => []];
    $rig->reply($fallback);
    $rig->reset();
    [$code, $out, $err] = $rig->run(['--show', 'conv-1']);
    assert_equal([0, ''], [$code, $err], '--show: exit 0 and nothing on stderr');
    assert_equal([['action' => 'launch_show', 'target' => 'conv-1']], array_map(static fn (array $r): array => array_intersect_key($r, ['action' => 1, 'target' => 1]), $rig->requests()), '--show: still the one launch_show request');
    assert_equal(1, count($rig->requests()), '--show: and only that request');
    foreach (['conv-1', '/w/a', 'claude-headless-1', 'Events:', 'Ship the read surface', 'All planned work is done.', 'killed by user'] as $needle) {
        assert_contains($needle, $out, "--show of a ledger-only session prints {$needle}");
    }
    preg_match_all('/^[ ]*([^\t\n]+)\t(goal|now|state)\t([^\n]*)$/m', $out, $shown, PREG_SET_ORDER);
    assert_equal([['goal', 'Ship the read surface'], ['now', 'writing the CLI'], ['state', 'All planned work is done.']], array_map(static fn (array $m): array => [$m[2], $m[3]], $shown), '--show: the events, oldest first');
    $hostileFallback = ['title' => $hostile, 'name' => $hostile, 'workdir' => $hostile, 'ledger' => ['title' => $hostile, 'session_name' => $hostile, 'workdir' => $hostile] + $detailRow, 'ledger_events' => [['kind' => 'goal', 'value' => $hostile] + $events[0]]] + $fallback;
    $rig->reply($hostileFallback);
    [$code, $out] = $rig->run(['--show', 'conv-1']);
    assert_equal(0, $code, '--show with hostile fields: exit 0');
    assert_equal(0, preg_match($controls, $out), '--show with hostile fields: no control character reaches the terminal');
    $rig->reply($fallback);
    [$code, $out] = $rig->run(['--show', 'conv-1', '--json']);
    assert_equal([0, $fallback], [$code, json_decode($out, true)], '--show --json: the host reply as it is');

    $liveReply = ['ok' => true, 'name' => 'claude-headless-9', 'status' => 'idle', 'agent' => 'claude', 'runtime' => 'headless', 'agent_session_id' => 'conv-9', 'workdir' => '/w/live', 'record' => ['headline' => 'Live']];
    $rig->reply($liveReply);
    [$code, $out] = $rig->run(['--show', 'conv-9']);
    assert_equal(0, $code, '--show of a live session: exit 0');
    assert_equal("claude-headless-9\tidle\tclaude\theadless\tconv-9", strtok($out, "\n"), '--show of a live session: the first line is unchanged');
    assert_true(!str_contains($out, 'Events:'), '--show of a live session: no ledger events section');
    $rig->reply(['ok' => false, 'message' => "No tracked session found for 'zzz'"]);
    [$code, $out, $err] = $rig->run(['--show', 'zzz']);
    assert_equal([1, '', "sessioneer: No tracked session found for 'zzz'\n"], [$code, $out, $err], '--show of an unknown target: the existing refusal');
} finally {
    $rig->stop();
}

test_exit();
