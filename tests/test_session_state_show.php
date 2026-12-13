<?php

declare(strict_types=1);

/**
 * The `record` of `sessioneer --show`: built by the host agent (launch_show,
 * against an isolated headless sidecar - no process is ever started) and
 * printed by bin/sessioneer (against tests/fixtures/fake_state_agent.php).
 */

require __DIR__ . '/lib/session_state.php';
require __DIR__ . '/lib/harness.php';

$root = state_env('show');
mkdir($root . '/work', 0700, true);

require_once dirname(__DIR__) . '/host-agent/lib/Sessions.php';

use HostAgent\Stores\SessionStateStore;
use HostAgent\Stores\SessionStatusStore;
use HostAgent\Stores\SidecarStore;

$sidecar = static fn (?string $conversation): array => ['workdir' => $root . '/work', 'spawned_at' => time(), 'agent_session_id' => $conversation, 'spawned_by_app' => true, 'agent' => 'claude', 'runtime' => 'headless', 'title' => null, 'profile' => null];
$name = 'claude-headless-1700000001';
$other = 'claude-headless-1700000002';
$conversation = 'aaaaaaaa-2222-4222-8222-aaaaaaaaaaaa';
SidecarStore::write_sidecar($name, $sidecar($conversation));
SidecarStore::write_sidecar($other, $sidecar(null));
SessionStatusStore::update_status($name, ['status' => 'idle']);
$show = static fn (string $target): array => dispatch_action(['action' => 'launch_show', 'target' => $target]);

echo "Nothing recorded\n";
$reply = $show($name);
assert_equal(true, $reply['ok'] ?? null, 'launch_show succeeds');
$record = $reply['record'] ?? [];
assert_equal($reply['title'] ?? 'no title', $record['headline'] ?? null, 'headline is the title, a plain string');
assert_true(array_key_exists('needs_andres', $record) && $record['needs_andres'] === null, 'needs_andres is null with no prompt');
assert_equal([], $record['waiting_on'] ?? [], 'waiting on nothing');
foreach (['goal', 'task', 'state', 'now', 'last_commit', 'last_test', 'decided'] as $field) {
    assert_true(!array_key_exists($field, $record), "{$field} is absent when never recorded");
}

echo "Stored fields\n";
$stored = [
    'goal' => 'Make state visible', 'task' => 2674, 'state' => 'All planned work is done.', 'now' => 'idle',
    'last_commit' => ['sha' => 'abc1234', 'subject' => 'S'], 'last_test' => ['command' => 'pest', 'ok' => true], 'decided' => ['Decided by default: a'],
];
SessionStateStore::merge($conversation, $stored, 1000);
foreach ([$name, $conversation] as $target) {
    $record = $show($target)['record'] ?? [];
    foreach ($stored as $field => $value) {
        assert_equal(['value' => $value, 'at' => 1000], $record[$field] ?? null, "{$field} keeps value and at (target {$target})");
    }
}
assert_true(!array_key_exists('goal', $show($other)['record'] ?? []), 'a session with no conversation id shows nobody else\'s state');
assert_true(array_key_exists('headline', $show($other)['record'] ?? []), 'but still has a record');

$asks = [['id' => 'db', 'question' => 'Which engine?', 'options' => ['SQLite', 'Postgres'], 'state' => 'open', 'asked_at' => 1000, 'updated_at' => 1000, 'closed_at' => null]];
SessionStateStore::merge($conversation, ['asks' => $asks], 1100);
foreach ([$name, $conversation] as $target) {
    assert_equal(['value' => $asks, 'at' => 1100], $show($target)['record']['asks'] ?? null, "asks keep value and at in the record (target {$target})");
}

echo "Computed at read\n";
SidecarStore::set_custom_title($name, 'My own title');
assert_equal('My own title', $show($name)['record']['headline'] ?? null, 'custom_title wins as headline');
SessionStatusStore::update_status($name, ['status' => 'blocked', 'blocked' => [
    'tool_name' => 'Bash', 'question' => 'Do you want to proceed?', 'context' => 'rm /tmp/x', 'options' => [['number' => 1, 'label' => 'Yes'], ['number' => 2, 'label' => 'No']],
    'multi_question' => false, 'is_folder_trust' => false, 'tool_input' => ['command' => 'rm /tmp/x'], 'request_id' => 'req-1',
]]);
$reply = $show($name);
assert_equal(
    ['question' => $reply['blocked_reason'] ?? 'none', 'context' => $reply['prompt_context'] ?? null, 'options' => ['Yes', 'No']],
    $reply['record']['needs_andres'] ?? null,
    'a waiting prompt gives question, context and option labels'
);
assert_equal('Do you want to proceed?', $reply['record']['needs_andres']['question'] ?? null, 'the prompt\'s own question');
SessionStatusStore::update_status($name, ['status' => 'idle', 'blocked' => null]);
assert_equal(null, $show($name)['record']['needs_andres'] ?? null, 'and null again once answered');

assert_equal(true, dispatch_action(['action' => 'waiting_on_set', 'session' => $name, 'targets' => [$other]])['ok'] ?? null, 'a waiting list is set');
assert_equal([$other], array_column($show($name)['record']['waiting_on'] ?? [], 'name'), 'waiting_on comes from the session detail');

$persisted = SessionStateStore::read($conversation);
foreach (['headline', 'needs_andres', 'waiting_on'] as $field) {
    assert_true(!array_key_exists($field, $persisted), "{$field} is never stored");
}

assert_equal(false, $show('no-such-session')['ok'] ?? null, 'an unknown target is still an error');

echo "CLI output\n";
$socket = $root . '/cli.sock';
$harness = start_harness(['php', __DIR__ . '/fixtures/fake_state_agent.php'], $socket);

$cli = static function (array $args) use ($socket): array {
    $env = ['SESSIONEER_AGENT_SOCKET' => $socket] + array_diff_key(getenv(), ['SESSIONEER_SELF' => 1, 'CODEX_THREAD_ID' => 1]);
    $p = proc_open(['php', dirname(__DIR__) . '/bin/sessioneer', ...$args], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
    fclose($pipes[0]);
    $out = (string)stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);

    return [proc_close($p), $out];
};

try {
    [$code, $out] = $cli(['--show', 'full', '--json']);
    assert_equal(0, $code, '--json: exit 0');
    $record = json_decode($out, true)['record'] ?? [];
    assert_equal(['value' => 2674, 'at' => 1794756600], $record['task'] ?? null, '--json: the record is passed through');
    assert_equal(['SQLite', 'Postgres'], $record['needs_andres']['options'] ?? null, '--json: option labels');

    [$code, $out] = $cli(['--show', 'full']);
    assert_equal(0, $code, 'plain: exit 0');
    foreach (['Headline text', 'Make state visible', '2674', 'Waiting on Andres: a choice.', 'reviewing the diff', 'Which database?', 'SQLite', 'claude-headless-99', 'abc1234', 'Add the store', 'bash tests/run.sh', 'Decided by default: keep ten'] as $needle) {
        assert_contains($needle, $out, "plain: shows {$needle}");
    }

    [$code, $out] = $cli(['--show', 'asks', '--json']);
    assert_equal(0, $code, 'asks --json: exit 0');
    $asksRecord = json_decode($out, true)['record']['asks'] ?? [];
    assert_equal(['db', 'naming', 'old-one', 'gone-one'], array_column($asksRecord['value'] ?? [], 'id'), 'asks --json: the whole asks list is passed through, closed entries included');
    assert_equal(1794756600, $asksRecord['at'] ?? null, 'asks --json: with its at');

    [$code, $out] = $cli(['--show', 'asks']);
    assert_equal(0, $code, 'asks plain: exit 0');
    assert_contains("Open question db: Which engine? [SQLite / Postgres]\n", $out, 'plain: an open ask with options prints id, question and [A / B]');
    assert_contains("Open question naming: What should the branch be called?\n", $out, 'plain: an open ask with no options prints no brackets');
    assert_contains('Needs Andres: Which database? [SQLite / Postgres]', $out, 'plain: the existing Needs Andres line is still there');
    assert_equal(false, str_contains($out, 'zzdone') || str_contains($out, 'zzdismissed') || str_contains($out, 'old-one') || str_contains($out, 'gone-one'), 'plain: done and dismissed asks are not printed');
    assert_equal(2, substr_count($out, 'Open question '), 'plain: exactly one line per open ask');
    assert_equal(false, str_contains($out, 'Open question naming: What should the branch be called? ['), 'plain: nothing like an empty [] after a question with no options');

    [$code, $out] = $cli(['--show', 'full']);
    assert_equal(false, str_contains($out, 'Open question'), 'plain: a record with no asks prints no Open question line');

    [$code, $out] = $cli(['--show', 'empty']);
    assert_equal(0, $code, 'plain, empty record: exit 0');
    assert_contains('Headline text', $out, 'plain: the headline is shown');
    assert_equal(0, preg_match('/goal|task|now\b|waiting|commit|test:|decided|needs|null|Array/i', $out), 'plain: empty fields are omitted');
} finally {
    stop_harness($harness, $socket);
}

test_exit();
