<?php
declare(strict_types=1);

/**
 * `bin/sessioneer --dropped [--json]`: the option rules (refused before any request), the one request it
 * sends, and what it prints for ok, empty, skipped and refused replies. The host agent is the canned-reply
 * stub of tests/lib/cli_flow.php; nothing here reaches a real agent, tmux or Dibs.
 */

require __DIR__ . '/lib/cli_flow.php';

$rig = new CliFlowRig('cli-dropped-' . getmypid());

$full = ['task_id' => 130, 'title' => 'Fix the thing', 'how' => 'lapsed', 'temporary' => false, 'agent' => 'claude', 'conversation_id' => 'conv-a',
    'last_seen_at' => '2026-12-01T10:00:00Z', 'ended_at' => '2026-12-01T09:59:00Z', 'workdir' => '/home/x/www/proj', 'workdir_source' => 'claim_path',
    'git' => ['toplevel' => '/home/x/www/proj', 'branch' => 'main', 'upstream' => 'origin/main', 'ahead' => 1, 'behind' => 0, 'dirty' => 2, 'untracked' => 1, 'unpushed' => 1],
    'resume' => "sessioneer --agent 'claude' --resume 'conv-a' --workdir '/home/x/www/proj' 'Continue Dibs task 130: read its latest handoff or checkpoint comment, claim it, re-verify state, then continue'"];
$bare = ['task_id' => 110, 'title' => 'Other work', 'how' => 'abandoned', 'temporary' => true, 'agent' => 'ollama', 'conversation_id' => 'conv-b',
    'last_seen_at' => 'yesterday', 'ended_at' => null, 'workdir' => null, 'workdir_source' => null, 'git' => null, 'resume' => null];
$skipped = [['task_id' => 201, 'reason' => 'live session'], ['task_id' => 202, 'reason' => 'claim held']];

try {
    echo "Option rules are enforced before any request\n";
    foreach ([
        'a prompt' => [['--dropped', 'some prompt']],
        'a prompt and --json' => [['--dropped', '--json', 'some prompt']],
        '--list' => [['--dropped', '--list']],
        '--kill' => [['--dropped', '--kill', 'x']],
        '--show' => [['--dropped', '--show', 'x']],
        '--spawned' => [['--dropped', '--spawned']],
        '--wait' => [['--dropped', '--wait']],
        '--resume' => [['--dropped', '--resume', 'abc']],
        '--workdir' => [['--dropped', '--workdir', '/tmp']],
        '--agent' => [['--dropped', '--agent', 'codex']],
        '--model' => [['--dropped', '--model', 'x']],
        '--force' => [['--dropped', '--force']],
    ] as $label => [$args]) {
        $rig->reset();
        [$code, $out, $err] = $rig->run($args);
        assert_equal(1, $code, "--dropped with {$label}: exit 1");
        assert_true(str_starts_with($err, 'sessioneer: '), "--dropped with {$label}: stderr says why, prefixed with sessioneer:");
        assert_equal('', $out, "--dropped with {$label}: nothing on stdout");
        assert_equal([], $rig->requests(), "--dropped with {$label}: no request reached the host");
    }

    echo "The one request\n";
    $rig->reply(['ok' => true, 'items' => [], 'skipped' => []]);
    foreach (['inside a session' => ['SESSIONEER_SELF' => 'cc-self'], 'outside a session' => ['SESSIONEER_SELF' => false], 'inside a Codex session' => ['SESSIONEER_SELF' => false, 'CODEX_THREAD_ID' => 'thread-1']] as $label => $env) {
        foreach ([['--dropped'], ['--dropped', '--json']] as $args) {
            $rig->reset();
            [$code] = $rig->run($args, $env);
            assert_equal(0, $code, implode(' ', $args) . " {$label}: exit 0");
            assert_equal([['action' => 'launch_dropped']], $rig->requests(), implode(' ', $args) . " {$label}: exactly one request, with no from or other key");
        }
    }

    echo "Plain output\n";
    $rig->reply(['ok' => true, 'items' => [$full, $bare], 'skipped' => $skipped]);
    $rig->reset();
    [$code, $out, $err] = $rig->run(['--dropped']);
    assert_equal(0, $code, 'ok reply: exit 0');
    assert_equal(1, count($rig->requests()), 'ok reply: one request');
    foreach ([
        '/^#130 lapsed Fix the thing$/m' => 'first block heading',
        '/^[ \t]+last seen: 2026-12-01T10:00:00Z$/m' => 'last seen is the value as given',
        '/^[ \t]+workdir: \/home\/x\/www\/proj$/m' => 'the workdir',
        '/^[ \t]+git: branch main, 2 dirty, 1 unpushed$/m' => 'the git summary',
        '/^[ \t]+resume: sessioneer --agent \'claude\' --resume \'conv-a\' --workdir \'\/home\/x\/www\/proj\' \'Continue Dibs task 130: .*then continue\'$/m' => 'the resume command, whole',
        '/^#110 abandoned Other work$/m' => 'second block heading',
        '/^[ \t]+last seen: yesterday$/m' => 'second last seen',
        '/^[ \t]+workdir: -$/m' => 'no workdir prints a dash',
        '/^[ \t]+git: none$/m' => 'no git facts print none',
        '/^[ \t]+resume: -$/m' => 'no resume command prints a dash',
    ] as $pattern => $what) {
        assert_equal(1, preg_match($pattern, $out), "plain: {$what}");
    }
    assert_true(strpos($out, '#130 ') < strpos($out, '#110 '), 'plain: blocks keep the host order');
    assert_equal(2, preg_match_all('/^[ \t]+workdir: /m', $out), 'plain: one workdir line per item');
    assert_true(!str_contains($out, 'skipped'), 'plain: the skipped count is not on stdout');
    assert_equal('skipped 2 (see --json)', trim($err), 'plain: stderr carries just the skipped count');

    $hostile = $full;
    foreach (['title', 'how', 'last_seen_at', 'workdir', 'resume'] as $field) {
        $hostile[$field] = "before\x1b[31m\n\x7f\u{009b}after";
    }
    $hostile['git']['branch'] = "before\x1b[31m\n\x7f\u{009b}after";
    $hostileReply = ['ok' => true, 'items' => [$hostile], 'skipped' => []];
    $rig->reply($hostileReply);
    [$code, $out] = $rig->run(['--dropped']);
    assert_equal(0, $code, 'control characters: plain output succeeds');
    assert_equal(0, preg_match('/[\x00-\x09\x0b-\x1f\x7f\x{80}-\x{9f}]/u', $out), 'control characters: no injected controls reach the terminal');
    assert_equal(6, substr_count($out, 'before[31mafter'), 'control characters: all six fields are sanitized');
    [$code, $out] = $rig->run(['--dropped', '--json']);
    assert_equal([0, $hostileReply], [$code, json_decode($out, true)], 'control characters: JSON preserves the host reply');

    $rig->reply(['ok' => true, 'items' => [], 'skipped' => []]);
    [$code, $out, $err] = $rig->run(['--dropped']);
    assert_equal([0, 'No dropped work.', ''], [$code, trim($out), $err], 'no items: says so on stdout, nothing on stderr');
    $rig->reply(['ok' => true, 'items' => [], 'skipped' => $skipped]);
    [$code, $out, $err] = $rig->run(['--dropped']);
    assert_equal([0, 'No dropped work.', 'skipped 2 (see --json)'], [$code, trim($out), trim($err)], 'no items but skipped rows: still the empty message, and the count on stderr');

    echo "--json\n";
    $reply = ['ok' => true, 'items' => [$full, $bare], 'skipped' => $skipped];
    $rig->reply($reply);
    [$code, $out] = $rig->run(['--dropped', '--json']);
    assert_equal(0, $code, '--json: exit 0');
    assert_equal($reply, json_decode($out, true), '--json: stdout is the host reply');
    assert_true(str_contains(rtrim($out), "\n"), '--json: pretty-printed over several lines');
    assert_true(!str_contains($out, 'last seen:'), '--json: none of the plain text');
    $rig->reply(['ok' => true, 'items' => []]);
    [$code, $out] = $rig->run(['--dropped', '--json']);
    assert_equal([0, ['ok' => true, 'items' => []]], [$code, json_decode($out, true)], '--json with no items prints the reply, not the plain message');

    echo "Refused by the host\n";
    $refusal = ['ok' => false, 'message' => 'SESSIONEER_DROPPED_CMD is not set'];
    $rig->reply($refusal);
    [$code, $out, $err] = $rig->run(['--dropped']);
    assert_equal([1, '', "sessioneer: SESSIONEER_DROPPED_CMD is not set\n"], [$code, $out, $err], 'plain: exit 1, the message on stderr, stdout empty');
    [$code, $out] = $rig->run(['--dropped', '--json']);
    assert_equal([1, $refusal], [$code, json_decode($out, true)], '--json: exit 1 and the host reply on stdout');
} finally {
    $rig->stop();
}

test_exit();
