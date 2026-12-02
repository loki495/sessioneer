<?php

declare(strict_types=1);

require __DIR__ . '/lib/session_state.php';

use HostAgent\Stores\SessionStateStore;
use HostAgent\Stores\SessionStatusStore;

$root = state_env('review');

function review_tool(string $id, string $command, mixed $response): void
{
    $r = run_hook('codex/status.php', ['session_id' => $id, 'hook_event_name' => 'PostToolUse', 'tool_name' => 'Bash', 'tool_input' => ['command' => $command], 'tool_response' => $response]);
    assert_equal([0, "{}\n"], [$r['exit'], $r['stdout']], "{$id} hook remains neutral");
}

function review_stop(string $id, string $command, string $output, bool $error, ?string $cwd = null, array $env = ['SESSIONEER_SELF' => 's']): void
{
    global $root;
    $path = $root . '/' . $id . '.jsonl';
    $lines = [
        ['type' => 'assistant', 'message' => ['role' => 'assistant', 'content' => [['type' => 'tool_use', 'id' => 't1', 'name' => 'Bash', 'input' => ['command' => $command]]]]],
        ['type' => 'user', 'message' => ['role' => 'user', 'content' => [['type' => 'tool_result', 'tool_use_id' => 't1', 'content' => $output, 'is_error' => $error]]]],
    ];
    file_put_contents($path, implode('', array_map(static fn (array $line): string => json_encode($line) . "\n", $lines)));
    $r = run_hook('stop.php', ['session_id' => $id, 'transcript_path' => $path, 'cwd' => $cwd, 'last_assistant_message' => '[work 5 | Regression | test]'], $env);
    assert_equal([0, ''], [$r['exit'], $r['stdout']], "{$id} hook remains quiet");
}

echo "Shell result attribution\n";
foreach (['pytest | cat', 'pytest; true', 'pytest || true', "pytest\ntrue", 'true || pytest -q', 'false && pytest -q || true', 'pytest -q & true', 'pytest -q &'] as $i => $command) {
    review_tool("compound-{$i}", $command, ['output' => '', 'exit_code' => 0]);
    assert_true(!state_has("compound-{$i}", 'last_test'), "no attributed test result for {$command}");
}
review_tool('and-success', 'pytest -q && echo done', ['output' => '', 'exit_code' => 0]);
assert_equal(['command' => 'pytest -q', 'ok' => true], state_value('and-success', 'last_test'), 'successful && proves the test passed');
review_tool('and-failure', 'pytest -q && echo done', ['output' => '', 'exit_code' => 1]);
assert_true(!state_has('and-failure', 'last_test'), 'failed && does not prove which command failed');
review_tool('plain-string', 'pytest -q', 'tests finished');
assert_true(!state_has('plain-string', 'last_test'), 'a string response does not establish a test exit code');

echo "Quoted and heredoc text\n";
foreach (["echo 'pytest -q'", 'printf "%s" "git commit -m x"', "cat <<'END'\npytest -q\ngit commit -m x\nEND", "echo '; pytest -q'"] as $i => $command) {
    review_tool("quoted-{$i}", $command, ['output' => '[main abc1234] Decoy', 'exit_code' => 0]);
    assert_true(!state_has("quoted-{$i}", 'last_test') && !state_has("quoted-{$i}", 'last_commit'), 'quoted or heredoc content is not a command');
}

review_tool('quoted-commit-message', "git commit -m 'note; pytest -q'", ['output' => '[main abc1234] note; pytest -q', 'exit_code' => 0]);
assert_true(!state_has('quoted-commit-message', 'last_test'), 'a separator inside a commit message is not a test command');
assert_equal(['sha' => 'abc1234', 'subject' => 'note; pytest -q'], state_value('quoted-commit-message', 'last_commit'), 'a real commit with a quoted message is still recorded');
review_tool('quoted-argument', "pytest -k 'case with spaces'", ['output' => '', 'exit_code' => 0]);
assert_equal(['command' => "pytest -k 'case with spaces'", 'ok' => true], state_value('quoted-argument', 'last_test'), 'quoted test arguments remain part of the invocation');

review_tool('quoted-ampersand', "pytest -k 'foo & bar'", ['output' => '', 'exit_code' => 0]);
assert_equal(['command' => "pytest -k 'foo & bar'", 'ok' => true], state_value('quoted-ampersand', 'last_test'), 'a quoted ampersand remains part of the test argument');

review_tool('docker-echo', 'docker exec app echo pytest -q', ['output' => '', 'exit_code' => 0]);
assert_true(!state_has('docker-echo', 'last_test'), 'docker echo arguments are not an executed test');
review_tool('docker-env-value', 'docker exec -e pytest secret app true', ['output' => '', 'exit_code' => 0]);
assert_true(!state_has('docker-env-value', 'last_test'), 'docker environment option values are not executed tests');

echo "Markdown fences\n";
foreach ([
    'tilde' => "~~~text\n[work 11 | Hidden | test]\nDecided by default: hidden\n~~~\n[work 12 | Visible | test]\nDecided by default: visible",
    'long-backtick' => "````text\n[work 11 | Hidden | test]\n```\n[work 13 | Still hidden | test]\nDecided by default: hidden\n````\n[work 12 | Visible | test]\nDecided by default: visible",
] as $label => $message) {
    $id = "fence-{$label}";
    $hiddenOnly = substr($message, 0, (int)strrpos($message, "\n[work 12 | Visible | test]"));
    $r = run_hook('codex/status.php', ['session_id' => $id . '-hidden', 'hook_event_name' => 'Stop', 'last_assistant_message' => $hiddenOnly]);
    assert_equal([0, "{}\n"], [$r['exit'], $r['stdout']], "{$label} hidden-only Stop remains neutral");
    assert_true(!state_has($id . '-hidden', 'goal') && !state_has($id . '-hidden', 'task') && !state_has($id . '-hidden', 'decided'), "{$label} ignores work and decisions inside the fence");
    $r = run_hook('codex/status.php', ['session_id' => $id, 'hook_event_name' => 'Stop', 'last_assistant_message' => $message]);
    assert_equal([0, "{}\n"], [$r['exit'], $r['stdout']], "{$label} Stop remains neutral");
    assert_equal(['Visible', 12], [state_value($id, 'goal'), state_value($id, 'task')], "{$label} records only work after the closing fence");
    assert_equal(['Decided by default: visible'], state_value($id, 'decided'), "{$label} ignores decisions inside the fence");
}

echo "Decision recency\n";
$decisions = ['Decided by default: A'];
foreach (range(1, 10) as $n) {
    $decisions[] = "Decided by default: B{$n}";
}
$decisions[] = 'Decided by default: A';
$r = run_hook('codex/status.php', ['session_id' => 'decision-recency', 'hook_event_name' => 'Stop', 'last_assistant_message' => implode("\n", $decisions)]);
assert_equal([0, "{}\n"], [$r['exit'], $r['stdout']], 'decision Stop remains neutral');
$expectedDecisions = array_map(static fn (int $n): string => "Decided by default: B{$n}", range(2, 10));
$expectedDecisions[] = 'Decided by default: A';
assert_equal($expectedDecisions, state_value('decision-recency', 'decided'), 'the ten most recent distinct decisions retain a repeated newest decision');

echo "Invocation privacy\n";
foreach ([
    ['TOKEN=secret pytest -q', 'pytest -q'],
    ['env TOKEN=secret pytest -q', 'pytest -q'],
    ['docker exec -e TOKEN=secret app pytest -q', 'pytest -q'],
] as $i => [$command, $expected]) {
    review_tool("private-{$i}", $command, ['output' => '', 'exit_code' => 0]);
    assert_equal(['command' => $expected, 'ok' => true], state_value("private-{$i}", 'last_test'), 'only the test invocation is stored');
}
$invocation = 'pytest ' . str_repeat('x', 250);
review_tool('private-long', 'TOKEN=secret ' . $invocation, ['output' => '', 'exit_code' => 0]);
assert_equal(substr($invocation, 0, 200), state_value('private-long', 'last_test')['command'] ?? null, 'length limit applies to the isolated invocation');

echo "Proven commit with later failure\n";
review_tool('commit-push', 'git commit -m subject && git push', ['output' => "[main abc1234] A real subject\npush failed", 'exit_code' => 1]);
assert_equal(['sha' => 'abc1234', 'subject' => 'A real subject'], state_value('commit-push', 'last_commit'), 'commit output proves success even when push fails');
review_stop('claude-commit-push', 'git commit -m subject && git push', "[main abc1234] A real subject\npush failed", true);
assert_equal(['sha' => 'abc1234', 'subject' => 'A real subject'], state_value('claude-commit-push', 'last_commit'), 'Claude records the proven commit despite a later failure');

echo "Replay with changed working directory\n";
$repo = $root . '/repo';
mkdir($repo);
$git = 'git -C ' . escapeshellarg($repo) . ' -c user.name=t -c user.email=t@example.invalid -c core.hooksPath=/dev/null -c commit.gpgsign=false ';
exec($git . 'init -q && ' . $git . 'commit -q --allow-empty -m ' . escapeshellarg('Known subject'));
$sha = trim((string)shell_exec($git . 'rev-parse --short HEAD'));
review_stop('replay', 'rtk git commit -m x', "ok {$sha}", false, $repo);
assert_equal(['sha' => $sha, 'subject' => 'Known subject'], state_value('replay', 'last_commit'), 'initial RTK lookup records subject');
$before = SessionStateStore::read('replay')['last_commit'] ?? null;
review_stop('replay', 'rtk git commit -m x', "ok {$sha}", false, $root . '/home');
assert_equal($before, SessionStateStore::read('replay')['last_commit'] ?? null, 'failed replay lookup keeps the known subject and timestamp');

echo "Status precedes state\n";
SessionStatusStore::write_status('cc-order', ['status' => 'working']);
$pdo = new PDO('sqlite:' . getenv('SESSIONS_SQLITE_FILE'));
$pdo->exec("CREATE TRIGGER review_require_idle BEFORE INSERT ON session_state WHEN NEW.conversation_id = 'order' AND COALESCE((SELECT status FROM session_status WHERE session_name = 'cc-order'), '') != 'idle' BEGIN SELECT RAISE(ABORT, 'status must already be idle'); END");
review_stop('order', 'echo done', 'done', false, null, ['SESSIONEER_SELF' => 'cc-order', 'SESSIONEER_SESSION_NAME' => 'cc-order']);
assert_equal('idle', SessionStatusStore::read_status('cc-order')['status'] ?? null, 'idle status is written');
assert_equal('Regression', state_value('order', 'goal'), 'state write sees idle status already persisted');
$pdo->exec('DROP TRIGGER review_require_idle');

echo "Atomic merges and busy timeout\n";
SessionStateStore::merge('atomic', ['goal' => 'before', 'task' => 1], 100);
$pdo->exec("CREATE TRIGGER review_fail_task BEFORE UPDATE ON session_state WHEN NEW.conversation_id = 'atomic' AND NEW.field = 'task' BEGIN SELECT RAISE(ABORT, 'injected failure'); END");
try {
    SessionStateStore::merge('atomic', ['goal' => 'after', 'task' => 2], 200);
} catch (Throwable $e) {
    // Either propagation or a handled failure is acceptable; partial writes are not.
}
assert_equal(['before', 1], [state_value('atomic', 'goal'), state_value('atomic', 'task')], 'a failed field write rolls the whole merge back');
$pdo->exec('DROP TRIGGER review_fail_task');
SessionStateStore::merge('atomic', ['goal' => 'after', 'task' => 2], 300);
assert_equal(['after', 2], [state_value('atomic', 'goal'), state_value('atomic', 'task')], 'the connection remains usable after rollback');

$pdo->exec("CREATE TRIGGER review_auto_rollback BEFORE UPDATE ON session_state WHEN NEW.conversation_id = 'atomic' AND NEW.field = 'task' BEGIN SELECT RAISE(ROLLBACK, 'automatic rollback'); END");
try {
    SessionStateStore::merge('atomic', ['goal' => 'discard', 'task' => 3], 400);
} catch (Throwable $e) {
    // SQLite may already have ended the transaction before explicit rollback.
}
assert_equal(['after', 2], [state_value('atomic', 'goal'), state_value('atomic', 'task')], 'an already rolled-back transaction leaves all fields intact');
$pdo->exec('DROP TRIGGER review_auto_rollback');
SessionStateStore::merge('atomic', ['goal' => 'usable'], 500);
assert_equal('usable', state_value('atomic', 'goal'), 'connection remains usable after an automatic rollback');

$shared = \HostAgent\Stores\SqliteDb::connect((string)getenv('SESSIONS_SQLITE_FILE'), \HostAgent\Stores\SqliteDb::sessions_schema());
$shared->exec('PRAGMA busy_timeout = 1700');
$originalTimeout = (int)$shared->query('PRAGMA busy_timeout')->fetchColumn();
$pdo->exec('BEGIN IMMEDIATE');
$start = microtime(true);
try {
    SessionStateStore::merge('busy', ['goal' => 'not written'], 100);
} catch (Throwable $e) {
    // An unavailable database is a permitted failure for this best-effort store.
}
$elapsed = microtime(true) - $start;
$pdo->exec('ROLLBACK');
assert_true($elapsed >= 0.35 && $elapsed < 1.5, 'a locked record write waits about 500 ms');
assert_true(!state_has('busy', 'goal'), 'a timed-out write leaves no partial field');
assert_equal($originalTimeout, (int)$shared->query('PRAGMA busy_timeout')->fetchColumn(), 'the shared connection busy timeout is restored after failure');

$pdo->exec('BEGIN IMMEDIATE');
$start = microtime(true);
review_stop('cold-busy', 'echo done', 'done', false);
$coldElapsed = microtime(true) - $start;
$pdo->exec('ROLLBACK');
assert_true($coldElapsed >= 0.35 && $coldElapsed < 1.8, 'a fresh hook connection gives up a locked record within about 500 ms');
assert_true(!state_has('cold-busy', 'goal'), 'the timed-out hook leaves no state behind');

test_exit();
