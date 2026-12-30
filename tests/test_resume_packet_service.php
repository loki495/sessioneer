<?php
declare(strict_types=1);

/**
 * Host action `launch_resume_packet` (HostAgent\Launch\ResumePacketService::packet), through
 * dispatch_action(): the one prompt that picks up a dropped Dibs step, read-only. Everything runs against
 * temp git repos, a stub SESSIONEER_STEP_CMD (tests/fixtures/step_cmd.php), the dropped-command stub of
 * tests/fixtures/dropped_cmd.php for the old-session line, and an isolated sidecar database. Never touches
 * tmux, docker, the network, a real Dibs, or launches anything (launching is test_resume_packet_launch.php).
 *
 * Request keys pinned here: 'action' => 'launch_resume_packet', 'step_id' (digits). Reply: ok, packet, or
 * ok:false with a message and no packet.
 */

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/lib/assert.php';
require __DIR__ . '/lib/wake_fixture.php';

use HostAgent\Services\SessionWakeService;
use HostAgent\Stores\SessionStatusStore;
use HostAgent\Stores\SidecarStore;

$root = realpath(sys_get_temp_dir()) . '/sessioneer-test-resume-packet-' . bin2hex(random_bytes(6));
mkdir($root . '/home/.claude/projects/-fixture', 0700, true);
mkdir($root . '/sidecars', 0700, true);
foreach ([
    'HOME' => $root . '/home', 'HOME_ROOT' => $root . '/home',
    'SESSIONS_SQLITE_FILE' => $root . '/sessions.sqlite', 'PUSH_SQLITE_FILE' => $root . '/push.sqlite',
    'SIDECAR_DIR' => $root . '/sidecars', 'CACHE_DIR' => $root . '/cache',
    'TMUX_SOCKET' => $root . '/tmux.sock', 'CLAUDE_HEADLESS_SOCKET' => $root . '/mgr.sock',
    'CLAUDE_BIN' => '/nonexistent/claude', 'CODEX_BIN' => '/nonexistent/codex',
    'CODEX_BRIDGE_SOCKET' => $root . '/missing-codex.sock', 'OPENCODE_DB_PATH' => $root . '/missing.db',
    'OPENCODE_AUTH_PATH' => $root . '/missing-auth.json', 'OPENCODE_SERVE_URL' => 'http://127.0.0.1:1',
    'SESSION_LIST_CACHE_TTL_SECONDS' => '0', 'SOCKET_CLIENT_FAIL_FAST_IF_ABSENT' => '1',
    'GIT_CONFIG_NOSYSTEM' => '1', 'GIT_TERMINAL_PROMPT' => '0',
    'GIT_AUTHOR_NAME' => 'Fixture', 'GIT_AUTHOR_EMAIL' => 'fixture@example.invalid',
    'GIT_COMMITTER_NAME' => 'Fixture', 'GIT_COMMITTER_EMAIL' => 'fixture@example.invalid',
    'STEP_STUB_STDOUT' => $root . '/step.out', 'STEP_STUB_LOG' => $root . '/step.log',
    'DROPPED_STUB_STDOUT' => $root . '/dropped.out', 'DROPPED_STUB_LOG' => $root . '/dropped.log',
] as $key => $value) {
    putenv("{$key}={$value}");
}
foreach (['SESSIONEER_SELF', 'CODEX_THREAD_ID', 'CLAUDE_CONFIG_DIR', 'SESSIONEER_CLAIMS_CMD', 'SESSIONEER_DROPPED_CMD', 'SESSIONEER_STEP_CMD', 'SESSIONEER_STEP_CMD_TIMEOUT_SECONDS', 'STEP_STUB_EXIT', 'STEP_STUB_SLEEP', 'DROPPED_STUB_EXIT', 'DROPPED_STUB_SLEEP'] as $key) {
    putenv($key);
}
if (!str_starts_with(HostAgent\Services\Config::sessions_sqlite_path(), $root . '/')) {
    throw new RuntimeException('Refusing non-isolated session state');
}
register_shutdown_function(static fn () => exec('rm -rf ' . escapeshellarg($root)));
require dirname(__DIR__) . '/host-agent/lib/Sessions.php';

/** @return string trimmed stdout of a git command run in $dir (array argv, never a shell) */
function git(string $dir, string ...$args): string
{
    $proc = proc_open(['git', '-C', $dir, ...$args], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = (string)stream_get_contents($pipes[1]);
    $err = (string)stream_get_contents($pipes[2]);
    if (proc_close($proc) !== 0) {
        throw new RuntimeException("git {$args[0]} failed in {$dir}: {$err}");
    }

    return trim($out);
}

function commit(string $dir, string $file, string $content, string $message): void
{
    @mkdir(dirname($dir . '/' . $file), 0700, true);
    file_put_contents($dir . '/' . $file, $content);
    git($dir, 'add', $file);
    git($dir, 'commit', '-q', '-m', $message);
}

const STEP_ID = 2886;
const OPENING_TITLE = 'Resume packet for dropped steps';

/** A checkpoint comment body in the shape the workers write: prose, then a State: block with a workdir. */
function checkpoint_body(string $workdir, string $mark = 'CHECKPOINT-MARK', string $tail = ''): string
{
    return "Checkpoint and handoff ({$mark}). Parked at quota.\n\nState:\n  task_id: " . STEP_ID . "\n  step: resume-packet\n  workdir: {$workdir}\n  test_state: not run\n  next_command: spawn the implementer\n" . $tail;
}

/** @return array<string, mixed> a Dibs todo:agent:show document */
function step_doc(array $over = []): array
{
    global $repo;

    return $over + [
        'id' => STEP_ID, 'title' => OPENING_TITLE, 'state' => 'OPEN',
        'step' => ['doneWhen' => 'DONE-WHEN-TEXT the packet prints one prompt', 'evidence' => 'EVIDENCE-TEXT tests green', 'filesLikely' => ['host-agent/lib/Launch/ResumePacketService.php', 'bin/sessioneer']],
        'comments' => ['items' => [
            ['id' => 1, 'body' => 'Plain discussion, no checkpoint here.', 'createdAt' => '2026-12-14T10:00:00Z'],
            ['id' => 2, 'body' => checkpoint_body($repo), 'createdAt' => '2026-12-15T01:00:00Z'],
        ]],
    ];
}

function set_step(array|string $payload, int $exit = 0): void
{
    file_put_contents((string)getenv('STEP_STUB_STDOUT'), is_string($payload) ? $payload : json_encode($payload));
    putenv('SESSIONEER_STEP_CMD=' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/fixtures/step_cmd.php'));
    putenv($exit === 0 ? 'STEP_STUB_EXIT' : "STEP_STUB_EXIT={$exit}");
}

function set_dropped(array $payload): void
{
    file_put_contents((string)getenv('DROPPED_STUB_STDOUT'), json_encode($payload));
    putenv('SESSIONEER_DROPPED_CMD=' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/fixtures/dropped_cmd.php'));
}

function step_log(): array
{
    return array_values(array_filter(explode("\n", (string)@file_get_contents((string)getenv('STEP_STUB_LOG'))), static fn (string $l): bool => $l !== ''));
}

/** @return array<string, mixed> */
function call_packet(mixed $id = STEP_ID, array $extra = []): array
{
    return dispatch_action(['action' => 'launch_resume_packet', 'step_id' => $id] + $extra);
}

function packet_of(array $reply): string
{
    return is_string($reply['packet'] ?? null) ? $reply['packet'] : '';
}

function assert_fails_closed(array $reply, string $label, ?string $needle = null): void
{
    assert_equal(false, $reply['ok'] ?? null, "{$label}: ok is false");
    assert_true(!preg_match('/unknown action|unsupported action/i', (string)($reply['message'] ?? '')), "{$label}: the action is known");
    assert_true(is_string($reply['message'] ?? null) && $reply['message'] !== '', "{$label}: a message says why");
    assert_true(!array_key_exists('packet', $reply), "{$label}: no packet key");
    if ($needle !== null) {
        assert_contains($needle, (string)($reply['message'] ?? ''), "{$label}: message names the cause");
    }
}

/** A stable picture of everything a read-only call must leave alone. */
function state_snapshot(array $repos): array
{
    global $root;
    $tree = static function (string $dir): array {
        $rows = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $f) {
            $rows[$f->getPathname()] = [$f->getSize(), $f->getMTime(), sha1_file($f->getPathname())];
        }
        ksort($rows);

        return $rows;
    };
    $pdo = new PDO('sqlite:' . $root . '/sessions.sqlite');
    $snap = ['sidecars' => $tree($root . '/sidecars'),
        'rows' => [$pdo->query('SELECT * FROM sidecars ORDER BY session_name')->fetchAll(PDO::FETCH_ASSOC), $pdo->query('SELECT * FROM session_status ORDER BY session_name')->fetchAll(PDO::FETCH_ASSOC)]];
    foreach ($repos as $r) {
        $snap[$r] = [$tree($r . '/.git'), git($r, '--no-optional-locks', 'status', '--porcelain=v2', '--branch')];
    }

    return $snap;
}

echo "Fixtures: a work tree on its own branch, with dirty and untracked files\n";
$repo = $root . '/worktree';
mkdir($repo, 0700, true);
git($repo, 'init', '-q', '-b', 'main');
commit($repo, 'a.txt', "a\n", 'add a');
commit($repo, 'b.txt', "b\n", 'add b');
git($repo, 'checkout', '-q', '-b', 'feat/unique-branch-qz');
commit($repo, 'c.txt', "c\n", 'unpushed work');
file_put_contents($repo . '/a.txt', "dirty\n");
file_put_contents($repo . '/loose1.txt', 'x');
file_put_contents($repo . '/loose2.txt', 'x');
$plainDir = $root . '/plain dir';
mkdir($plainDir, 0700, true);
SidecarStore::write_sidecar('tracked-keep', ['workdir' => $plainDir, 'spawned_at' => time(), 'agent_session_id' => 'conv-tracked-keep', 'spawned_by_app' => true, 'agent' => 'claude', 'runtime' => 'headless', 'title' => null, 'profile' => null]);
SessionStatusStore::write_status('tracked-keep', ['status' => 'idle', 'mode' => 'plan']);

echo "Happy path\n";
assert_true(class_exists(HostAgent\Launch\ResumePacketService::class), 'HostAgent\Launch\ResumePacketService exists');
set_step(step_doc());
$before = state_snapshot([$repo]);
$reply = call_packet();
$after = state_snapshot([$repo]);
assert_equal(true, $reply['ok'] ?? null, 'the call succeeds' . (($reply['ok'] ?? false) === true ? '' : ' - got ' . json_encode($reply)));
$packet = packet_of($reply);
assert_true($packet !== '', 'the reply carries the packet text');
assert_equal(["1\t" . STEP_ID], step_log(), 'the step command ran once, with the step id as its only argument');
$opening = 'Continue from the handoff in Dibs task ' . STEP_ID . '. ' . OPENING_TITLE;
assert_true(str_starts_with($packet, $opening), 'the packet starts with the continuation sentence and the title');
foreach (['DONE-WHEN-TEXT the packet prints one prompt', 'EVIDENCE-TEXT tests green', 'host-agent/lib/Launch/ResumePacketService.php', 'bin/sessioneer'] as $needle) {
    assert_contains($needle, $packet, "step contract carries: {$needle}");
}
assert_contains('CHECKPOINT-MARK', $packet, 'the latest checkpoint is in the packet');
assert_contains('workdir: ' . $repo, $packet, 'with its State lines');
assert_true(!str_contains($packet, 'Plain discussion, no checkpoint here.'), 'a comment without a State: line is not the checkpoint');
assert_contains('feat/unique-branch-qz', $packet, 'git facts come from the live work tree (a branch name the checkpoint never mentions)');
assert_true(preg_match('/instruct|verify/i', $packet) === 1 && stripos($packet, 'model') !== false && stripos($packet, 'effort') !== false, 'the closing instruction tells the receiver to verify its model and effort');
assert_contains('--task ' . STEP_ID, $packet, 'and to claim the step with --task <id>');
$pos = [
    'opening' => strpos($packet, $opening),
    'contract' => strpos($packet, 'DONE-WHEN-TEXT'),
    'state' => strpos($packet, 'task_id: ' . STEP_ID),
    'git' => strpos($packet, 'feat/unique-branch-qz'),
    'claim' => strpos($packet, '--task ' . STEP_ID),
];
assert_true($pos['opening'] === 0 && $pos['opening'] < $pos['contract'] && $pos['contract'] < $pos['state'] && $pos['state'] < $pos['git'] && $pos['git'] < $pos['claim'], 'order: opening, step contract, State, git facts, claim instruction');
assert_true(strlen($packet) <= 8000, 'within the 8000 character cap');
assert_equal(1, preg_match('/\A[^\x00-\x08\x0b-\x1f\x7f]*\z/u', $packet), 'no control characters other than newline and tab');
assert_equal($before, $after, 'the call changed no sidecar, status row, git index, ref or object');

echo "The wake-up path accepts the packet unchanged\n";
$startPrompt = (new ReflectionClassConstant(SessionWakeService::class, 'START_PROMPT'))->getValue();
assert_equal(1, preg_match($startPrompt, $packet), 'SessionWakeService::START_PROMPT matches the packet');
$job = WakeRig::body(SessionWakeService::start_script('claude', $repo, '', $packet));
$parsed = SessionWakeService::parse_start_script($job, SessionWakeService::bin_path());
assert_true($parsed !== null, 'a fresh-start job carrying the packet is a valid start job');
assert_equal($packet, $parsed['prompt'] ?? null, 'and its prompt is the packet, byte for byte');
assert_equal($repo, $parsed['workdir'] ?? null, 'in the checkpoint workdir');

echo "Latest checkpoint\n";
$other = $root . '/other-worktree';
mkdir($other, 0700, true);
git($other, 'init', '-q', '-b', 'older-branch-zz');
commit($other, 'o.txt', 'o', 'older');
foreach (['newest last' => false, 'newest first' => true] as $label => $reverse) {
    $items = [
        ['id' => 10, 'body' => checkpoint_body($other, 'OLDER-CHECKPOINT'), 'createdAt' => '2026-12-13T09:00:00Z'],
        ['id' => 11, 'body' => checkpoint_body($repo, 'NEWER-CHECKPOINT'), 'createdAt' => '2026-12-15T09:00:00Z'],
        ['id' => 12, 'body' => "Looks fine to me.\nCurrent State: all good, no checkpoint block.", 'createdAt' => '2026-12-15T10:00:00Z'],
    ];
    set_step(step_doc(['comments' => ['items' => $reverse ? array_reverse($items) : $items]]));
    $packet = packet_of(call_packet());
    assert_contains('NEWER-CHECKPOINT', $packet, "{$label}: the newest comment with a State: line wins");
    assert_true(!str_contains($packet, 'OLDER-CHECKPOINT') && !str_contains($packet, 'older-branch-zz'), "{$label}: the older checkpoint and its work tree are not used");
    assert_true(!str_contains($packet, 'Current State: all good'), "{$label}: a newer comment that only mentions State mid-line is not a checkpoint");
    assert_contains('feat/unique-branch-qz', $packet, "{$label}: git facts are read from the newest checkpoint's workdir");
}

echo "Size cap: the checkpoint tail is cut first\n";
$hugeTail = '  notes: ' . str_repeat('filler words that run on ', 1200) . "\n  last_line: TAIL-END-MARK\n";
set_step(step_doc(['comments' => ['items' => [['id' => 2, 'body' => checkpoint_body($repo, 'CHECKPOINT-MARK', $hugeTail), 'createdAt' => '2026-12-15T01:00:00Z']]]]));
$reply = call_packet();
$packet = packet_of($reply);
assert_equal(true, $reply['ok'] ?? null, 'an oversized checkpoint still gives a packet');
assert_true(strlen($packet) <= 8000 && strlen($packet) > 3000, 'which is capped at 8000 characters and still substantial');
assert_true(str_starts_with($packet, $opening), 'the opening sentence survives the cut');
assert_contains('task_id: ' . STEP_ID, $packet, 'the head of the State block survives');
assert_contains('workdir: ' . $repo, $packet, 'including the workdir');
assert_true(!str_contains($packet, 'TAIL-END-MARK'), 'the tail of the checkpoint is what was cut');
assert_equal(1, preg_match('/truncat|cut/i', $packet), 'and a marker says the State was cut');
assert_contains('feat/unique-branch-qz', $packet, 'git facts survive the cut');
assert_contains('--task ' . STEP_ID, $packet, 'and so does the claim instruction');
assert_equal(1, preg_match($startPrompt, $packet), 'a cut packet still passes START_PROMPT');
set_step(step_doc(['step' => ['doneWhen' => 'HUGE ' . str_repeat('contract words ', 2000), 'evidence' => str_repeat('e', 20000), 'filesLikely' => array_fill(0, 500, 'src/some/long/path/file.php')]]));
$reply = call_packet();
$packet = packet_of($reply);
assert_equal(true, $reply['ok'] ?? null, 'an oversized step contract still gives a packet');
assert_true(strlen($packet) <= 8000, 'capped at 8000 characters');
assert_true(str_starts_with($packet, $opening) && str_contains($packet, '--task ' . STEP_ID) && str_contains($packet, 'feat/unique-branch-qz'), 'with the opening, git facts and claim instruction intact');

echo "Control characters are stripped\n";
$ctl = "before\x1b[31m\x07\x00\x7f\u{009b}after";
set_step(step_doc([
    'title' => "Title {$ctl}",
    'step' => ['doneWhen' => "done {$ctl}", 'evidence' => "evidence {$ctl}", 'filesLikely' => ["file {$ctl}"]],
    'comments' => ['items' => [['id' => 2, 'body' => checkpoint_body($repo, "mark {$ctl}"), 'createdAt' => '2026-12-15T01:00:00Z']]],
]));
$packet = packet_of(call_packet());
assert_true($packet !== '', 'a hostile step still gives a packet');
assert_equal(1, preg_match('/\A[^\x00-\x08\x0b-\x1f\x7f\x{80}-\x{9f}]*\z/u', $packet), 'no control character, escape or C1 code reaches the prompt');
assert_true(substr_count($packet, 'before[31mafter') >= 4, 'the text around the controls is kept');
assert_equal(1, preg_match($startPrompt, $packet), 'the packet still passes START_PROMPT');

echo "Old session line is best effort\n";
set_step(step_doc());
set_dropped(['items' => [
    ['issueId' => STEP_ID, 'title' => 'x', 'temporary' => false, 'how' => 'lapsed', 'agentName' => 'claude:old worker:conv-old-1234', 'lastSeenAt' => '2026-12-15T00:00:00Z', 'endedAt' => null, 'paths' => [$repo]],
    ['issueId' => 3000, 'title' => 'other', 'temporary' => false, 'how' => 'lapsed', 'agentName' => 'claude:other:conv-unrelated-9999', 'lastSeenAt' => '2026-12-15T00:00:00Z', 'endedAt' => null, 'paths' => []],
]]);
$packet = packet_of(call_packet());
assert_contains('conv-old-1234', $packet, 'the old session is named from the dropped list');
assert_true(!str_contains($packet, 'conv-unrelated-9999'), 'a different task\'s session is not');
putenv('SESSIONEER_DROPPED_CMD');
SidecarStore::write_sidecar('old-sidecar-sess', ['workdir' => $repo, 'spawned_at' => time(), 'agent_session_id' => 'conv-sidecar-5678', 'spawned_by_app' => true, 'agent' => 'claude', 'runtime' => 'headless', 'title' => null, 'profile' => null, 'task_id' => STEP_ID]);
SidecarStore::write_sidecar('unrelated-sess', ['workdir' => $repo, 'spawned_at' => time(), 'agent_session_id' => 'conv-sidecar-other', 'spawned_by_app' => true, 'agent' => 'claude', 'runtime' => 'headless', 'title' => null, 'profile' => null, 'task_id' => 777]);
SessionStatusStore::write_status('old-sidecar-sess', ['status' => 'idle', 'mode' => 'plan']);
$packet = packet_of(call_packet());
assert_contains('conv-sidecar-5678', $packet, 'with no dropped command, the sidecar bound to the step names the old session');
assert_true(!str_contains($packet, 'conv-sidecar-other'), 'a sidecar bound to another step is not used');
foreach ([['garbage not json', 0], ['{"items":[]}', 3]] as [$out, $exit]) {
    file_put_contents((string)getenv('DROPPED_STUB_STDOUT'), $out);
    putenv('SESSIONEER_DROPPED_CMD=' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/fixtures/dropped_cmd.php'));
    putenv($exit === 0 ? 'DROPPED_STUB_EXIT' : "DROPPED_STUB_EXIT={$exit}");
    $reply = call_packet();
    assert_equal(true, $reply['ok'] ?? null, "a broken dropped command (exit {$exit}) never fails the packet");
    assert_true(str_starts_with(packet_of($reply), $opening) && str_contains(packet_of($reply), '--task ' . STEP_ID), 'and the packet is still whole');
}
putenv('SESSIONEER_DROPPED_CMD');
putenv('DROPPED_STUB_EXIT');
file_put_contents($root . '/unreadable.sqlite', 'this is not a sqlite database ' . str_repeat('x', 300));
putenv('SESSIONS_SQLITE_FILE=' . $root . '/unreadable.sqlite');
$reply = call_packet();
assert_equal(true, $reply['ok'] ?? null, 'an unreadable session table never fails the packet');
putenv('SESSIONS_SQLITE_FILE=' . $root . '/sessions.sqlite');
$packet = packet_of(call_packet());
assert_true(str_starts_with($packet, $opening), 'with no old session known at all, the packet is still produced');

echo "Fail closed: the step command\n";
set_step(step_doc());
@unlink((string)getenv('STEP_STUB_LOG'));
foreach (['unset' => false, 'empty' => '', 'blank' => '   '] as $label => $value) {
    if ($value === false) {
        putenv('SESSIONEER_STEP_CMD');
    } else {
        putenv('SESSIONEER_STEP_CMD=' . $value);
    }
    assert_fails_closed(call_packet(), "step command {$label}", 'SESSIONEER_STEP_CMD');
}
assert_equal([], step_log(), 'an off command is never run');
set_step(step_doc(), 3);
assert_fails_closed(call_packet(), 'step command exits non-zero even with valid JSON on stdout');
putenv('STEP_STUB_EXIT');
foreach (['' => 'empty output', 'not json at all' => 'non-JSON', '"text"' => 'a JSON string', '42' => 'a JSON number', '[1,2]' => 'a list'] as $out => $label) {
    set_step((string)$out);
    assert_fails_closed(call_packet(), "step command printing {$label}");
}
foreach ([
    'another id' => step_doc(['id' => 9999]),
    'no id' => array_diff_key(step_doc(), ['id' => 1]),
    'no step object and no body' => array_diff_key(step_doc(), ['step' => 1]),
    'a null step' => step_doc(['step' => null]),
    'a string step' => step_doc(['step' => 'x']),
    'a closed task' => step_doc(['state' => 'CLOSED']),
    'a completed task' => step_doc(['state' => 'COMPLETED']),
    'no state' => array_diff_key(step_doc(), ['state' => 1]),
] as $label => $doc) {
    set_step($doc);
    assert_fails_closed(call_packet(), "step document with {$label}");
}
set_step(step_doc());
assert_equal(true, call_packet()['ok'] ?? null, 'sanity: the good document works again');

echo "A task that is not a plan step\n";
$plain = array_diff_key(step_doc(['body' => "PLAIN-BODY-TEXT fix the thing\x07"]), ['step' => 1]);
set_step($plain);
$packet = packet_of(call_packet());
assert_true(str_contains($packet, "Task body:\nPLAIN-BODY-TEXT fix the thing\n\n"), 'the cleaned body stands in for the step contract');
assert_true(!str_contains($packet, 'Step contract:'), 'with no empty contract');
set_step(['bodyTruncated' => true] + $plain);
assert_true(str_contains(packet_of(call_packet()), '[cut: too long]'), 'a body Dibs truncated is marked as cut');

echo "Fail closed: a bad step id never reaches the command\n";
@unlink((string)getenv('STEP_STUB_LOG'));
$injected = $root . '/injected';
foreach (['abc', '0', '', '12x', '-1', '1.5', '1 2', '99999999999', "5;touch {$injected}", '$(touch ' . $injected . ')', null, [5], true] as $bad) {
    assert_fails_closed(call_packet($bad), 'bad id ' . json_encode($bad));
}
assert_equal([], step_log(), 'the step command was never run for a bad id');
assert_true(!file_exists($injected), 'and nothing was run through a shell');
assert_equal(false, dispatch_action(['action' => 'launch_resume_packet'])['ok'] ?? null, 'a request with no step id is refused');

echo "Fail closed: a step command that never answers\n";
set_step(step_doc());
putenv('STEP_STUB_SLEEP=60');
putenv('SESSIONEER_STEP_CMD_TIMEOUT_SECONDS=1');
$started = microtime(true);
assert_fails_closed(call_packet(), 'step command that hangs');
assert_true(microtime(true) - $started < 20, 'the hang is cut by SESSIONEER_STEP_CMD_TIMEOUT_SECONDS well before the stub ends');
putenv('STEP_STUB_SLEEP');
putenv('SESSIONEER_STEP_CMD_TIMEOUT_SECONDS');

echo "Nothing is launched by a packet request\n";
set_step(step_doc());
$known = array_keys(SidecarStore::list_runtime_sidecars('headless'));
foreach ([[], ['launch' => false], ['model' => 'haiku', 'workdir' => $repo]] as $extra) {
    assert_equal(true, call_packet(STEP_ID, $extra)['ok'] ?? null, 'a packet request ' . json_encode($extra) . ' succeeds');
}
assert_equal($known, array_keys(SidecarStore::list_runtime_sidecars('headless')), 'and started no session');

test_exit();
