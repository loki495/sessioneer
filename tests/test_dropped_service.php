<?php
declare(strict_types=1);

/**
 * Host action `launch_dropped` (HostAgent\Launch\DroppedService::list), through dispatch_action():
 * Dibs tasks whose session lapsed or was abandoned, with the workdir and git facts needed to resume
 * them. Everything runs against temp git repos (one with a bare temp "remote"), stub commands for
 * SESSIONEER_DROPPED_CMD / SESSIONEER_CLAIMS_CMD (tests/fixtures/dropped_cmd.php, dropped_claims.php)
 * and an isolated sidecar database. Never touches tmux, docker, the network or a real Dibs.
 */

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/lib/assert.php';

use HostAgent\Stores\SessionStatusStore;
use HostAgent\Stores\SidecarStore;

$root = realpath(sys_get_temp_dir()) . '/sessioneer-test-dropped-' . bin2hex(random_bytes(6));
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
    'DROPPED_STUB_STDOUT' => $root . '/dropped.out', 'DROPPED_STUB_LOG' => $root . '/dropped.log',
    'DROPPED_CLAIMS_SPEC' => $root . '/claims.json', 'DROPPED_CLAIMS_LOG' => $root . '/claims.log',
] as $key => $value) {
    putenv("{$key}={$value}");
}
foreach (['SESSIONEER_SELF', 'CODEX_THREAD_ID', 'CLAUDE_CONFIG_DIR', 'SESSIONEER_CLAIMS_CMD', 'SESSIONEER_DROPPED_CMD', 'DROPPED_STUB_EXIT', 'DROPPED_STUB_SLEEP'] as $key) {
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

function set_dropped(array|string $payload, int $exit = 0): void
{
    global $root;
    file_put_contents($root . '/dropped.out', is_string($payload) ? $payload : json_encode($payload));
    putenv('SESSIONEER_DROPPED_CMD=' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/fixtures/dropped_cmd.php'));
    putenv($exit === 0 ? 'DROPPED_STUB_EXIT' : "DROPPED_STUB_EXIT={$exit}");
}

/** @param array<string, array{stdout: string, exit?: int}> $ids */
function set_claims(array $ids = [], string $default = '[]', int $defaultExit = 0): void
{
    global $root;
    file_put_contents($root . '/claims.json', json_encode(['default' => ['stdout' => $default, 'exit' => $defaultExit], 'ids' => $ids]));
    putenv('SESSIONEER_CLAIMS_CMD=' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/fixtures/dropped_claims.php'));
}

/** @return array<string, mixed> */
function item(int $id, string $agentName, array $paths = [], array $over = []): array
{
    return $over + ['issueId' => $id, 'title' => "Task {$id}", 'temporary' => false, 'how' => 'lapsed', 'agentName' => $agentName,
        'lastSeenAt' => '2026-12-01T10:00:00Z', 'endedAt' => '2026-12-01T09:59:00Z', 'paths' => $paths];
}

function log_lines(string $name): int
{
    global $root;

    return count(array_filter(explode("\n", (string)@file_get_contents($root . '/' . $name)), static fn (string $l): bool => $l !== ''));
}

/** @return array<string, mixed> */
function call_dropped(): array
{
    global $ran;
    $before = [log_lines('dropped.log'), log_lines('claims.log')];
    $reply = dispatch_action(['action' => 'launch_dropped']);
    $ran = ['dropped' => log_lines('dropped.log') - $before[0], 'claims' => log_lines('claims.log') - $before[1]];

    return $reply;
}

/** @return array<int, array<string, mixed>> the reply's items keyed by task_id */
function by_task(array $reply): array
{
    $rows = [];
    foreach ($reply['items'] ?? [] as $row) {
        $rows[$row['task_id']] = $row;
    }

    return $rows;
}

/** A key's value, 'missing' only when the key is absent: null is a real answer here. */
function field(mixed $row, string $key): mixed
{
    return is_array($row) && array_key_exists($key, $row) ? $row[$key] : 'missing';
}

function skipped_map(array $reply): array
{
    $map = [];
    foreach ($reply['skipped'] ?? [] as $row) {
        $map[$row['task_id']] = $row['reason'];
    }
    ksort($map);

    return $map;
}

/** $stub ('dropped' or 'claims') must have been run by the last call, so a refusal is not just a missing action. */
function assert_fails_closed(array $reply, string $label, ?string $needle = null, ?string $stub = null): void
{
    global $ran;
    if ($stub !== null) {
        assert_true(($ran[$stub] ?? 0) > 0, "{$label}: the {$stub} command was run");
    }
    assert_equal(false, $reply['ok'] ?? null, "{$label}: ok is false");
    assert_true(!preg_match('/unknown action|unsupported action/i', (string)($reply['message'] ?? '')), "{$label}: the action is known");
    assert_true(is_string($reply['message'] ?? null) && $reply['message'] !== '', "{$label}: a message says why");
    assert_true(empty($reply['items']), "{$label}: no items");
    assert_true(!array_key_exists('skipped', $reply), "{$label}: no skipped key");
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
    foreach ($repos as $repo) {
        $snap[$repo] = [$tree($repo . '/.git'), git($repo, '--no-optional-locks', 'status', '--porcelain=v2', '--branch')];
    }

    return $snap;
}

echo "Fixtures: git repos, a bare remote, transcripts\n";
$repoLocal = $root . '/repo-local';
mkdir($repoLocal, 0700, true);
git($repoLocal, 'init', '-q', '-b', 'main');
foreach (['a.txt', 'b.txt', 'c.txt', 'sub/file.txt'] as $f) {
    commit($repoLocal, $f, "first {$f}\n", "add {$f}");
}
commit($repoLocal, 'b.txt', "second b\n", 'change b');
file_put_contents($repoLocal . '/a.txt', "dirty a\n");
git($repoLocal, 'mv', 'c.txt', 'd.txt');
file_put_contents($repoLocal . '/u1.txt', 'x');
file_put_contents($repoLocal . '/u2.txt', 'x');
touch($repoLocal . '/sub/file.txt', time() + 30);

$remote = $root . '/remote.git';
mkdir($remote, 0700, true);
git($remote, 'init', '-q', '--bare', '-b', 'main');
$seed = $root . '/seed';
git($root, 'clone', '-q', $remote, $seed);
commit($seed, 'base.txt', "base\n", 'base');
git($seed, 'branch', '-M', 'main');
git($seed, 'push', '-q', '-u', 'origin', 'main');
foreach (['repo-up', 'repo-feat', 'repo-detached', 'other'] as $clone) {
    git($root, 'clone', '-q', $remote, $root . '/' . $clone);
}
$repoUp = $root . '/repo-up';
commit($repoUp, 'one.txt', '1', 'local one');
commit($repoUp, 'two.txt', '2', 'local two');
commit($root . '/other', 'remote.txt', 'r', 'remote only');
git($root . '/other', 'push', '-q', 'origin', 'main');
git($repoUp, 'fetch', '-q', 'origin');
$repoFeat = $root . '/repo-feat';
git($repoFeat, 'checkout', '-q', '-b', 'feature');
commit($repoFeat, 'feat.txt', 'f', 'feature work');
$repoDet = $root . '/repo-detached';
git($repoDet, 'checkout', '-q', '--detach', 'origin/main');
$plain = $root . '/plain dir';
mkdir($plain, 0700, true);
$odd = $root . "/odd dir/it's here";
mkdir($odd, 0700, true);
$tcwd = $root . '/transcript-cwd';
$dirX = $root . '/dir-x';
$dirY = $root . '/dir-y';
mkdir($tcwd, 0700, true);
mkdir($dirX, 0700, true);
mkdir($dirY, 0700, true);
$uuidA = 'aaaaaaaa-1111-4222-8333-444444444444';
$uuidB = 'bbbbbbbb-1111-4222-8333-444444444444';
$uuidC = 'cccccccc-1111-4222-8333-444444444444';
foreach ([$uuidA => $tcwd, $uuidB => $root . '/gone-cwd', $uuidC => $tcwd] as $uuid => $cwd) {
    file_put_contents($root . "/home/.claude/projects/-fixture/{$uuid}.jsonl", json_encode(['type' => 'mode', 'mode' => 'default']) . "\n"
        . json_encode(['type' => 'user', 'cwd' => $cwd, 'message' => ['role' => 'user', 'content' => 'hi']]) . "\n");
}
file_put_contents($root . '/sidecars/stray.json', '{}');
SidecarStore::write_sidecar('tracked-keep', ['workdir' => $plain, 'spawned_at' => time(), 'agent_session_id' => 'conv-tracked-other', 'spawned_by_app' => true, 'agent' => 'claude', 'runtime' => 'headless', 'title' => null, 'profile' => null]);
SessionStatusStore::write_status('tracked-keep', ['status' => 'idle', 'mode' => 'plan']);

$porcelain = static fn (string $dir): string => git($dir, '--no-optional-locks', 'status', '--porcelain=v2', '--branch');
assert_equal(2, preg_match_all('/^[12u] /m', $porcelain($repoLocal)) + 0, 'fixture: repo-local has two dirty tracked entries');
assert_equal(2, preg_match_all('/^\? /m', $porcelain($repoLocal)) + 0, 'fixture: repo-local has two untracked files');
assert_contains('# branch.ab +2 -1', $porcelain($repoUp), 'fixture: repo-up is 2 ahead and 1 behind its upstream');
assert_equal('1', git($repoFeat, 'log', '--format=%H', 'feature', '--not', '--remotes') !== '' ? '1' : '0', 'fixture: repo-feat has a commit on no remote');
assert_equal('', git($repoDet, 'log', '--format=%H', 'HEAD', '--not', '--remotes'), 'fixture: repo-detached has nothing unpushed');
assert_contains('(detached)', $porcelain($repoDet), 'fixture: repo-detached is detached');

echo "Git facts ignore a configured fsmonitor hook\n";
$hookRepo = $root . '/hook-repo';
mkdir($hookRepo, 0700, true);
git($hookRepo, 'init', '-q', '-b', 'main');
commit($hookRepo, 'file.txt', 'fixture', 'fixture');
$marker = $root . '/fsmonitor-ran';
$hook = $root . '/fsmonitor-hook';
file_put_contents($hook, "#!/bin/sh\ntouch " . escapeshellarg($marker) . "\nexit 0\n");
chmod($hook, 0700);
git($hookRepo, 'config', 'core.fsmonitor', $hook);
git($hookRepo, 'status', '--porcelain=v2', '--branch');
assert_true(is_file($marker), 'fixture: normal git status invokes the configured hook');
@unlink($marker);
$hookFacts = HostAgent\Services\GitFactsService::facts($hookRepo);
assert_equal('main', $hookFacts['branch'] ?? null, 'git facts still read the repository');
assert_true(!file_exists($marker), 'git facts do not invoke the configured fsmonitor hook');

echo "Happy list: workdir resolution, git facts, resume\n";
assert_true(class_exists(HostAgent\Launch\DroppedService::class), 'HostAgent\Launch\DroppedService exists');
set_claims();
$order = [130, 110, 125, 140, 105, 150, 160, 170, 180];
set_dropped(['items' => [
    item(130, 'claude:Fix the thing: part 2:conv-a', [$root . '/missing-path', $repoLocal . '/sub/file.txt']),
    item(110, 'codex:impl worker:conv-b', [$repoUp], ['how' => 'abandoned', 'temporary' => true, 'lastSeenAt' => 'yesterday', 'endedAt' => null]),
    item(125, 'opencode:w:conv-c', [$repoFeat]),
    item(140, 'claude:w:conv-d', [$repoDet]),
    item(105, 'ollama:w:conv-e', [$plain]),
    item(150, "claude:w:{$uuidA}"),
    item(160, "claude:w:{$uuidB}", [$root . '/missing-path']),
    item(170, 'claude:w:conv-h', [$root . '/missing-path']),
    item(180, "claude:w:{$uuidC}", [$dirX, $dirY]),
]]);
$repos = [$repoLocal, $repoUp, $repoFeat, $repoDet];
$before = state_snapshot($repos);
$reply = call_dropped();
$after = state_snapshot($repos);
assert_equal(true, $reply['ok'] ?? null, 'the call succeeds');
assert_equal($order, array_column($reply['items'] ?? [], 'task_id'), 'items keep the dropped command order');
assert_equal([], $reply['skipped'] ?? null, 'nothing skipped, and the key is present');
$rows = by_task($reply);
foreach (['task_id', 'title', 'how', 'temporary', 'agent', 'conversation_id', 'last_seen_at', 'ended_at', 'workdir', 'workdir_source', 'git', 'resume'] as $key) {
    assert_true(array_key_exists($key, $rows[130] ?? []), "item has {$key}");
}
$a = $rows[130] ?? [];
assert_equal('Task 130', $a['title'] ?? null, 'title is passed through');
assert_equal('lapsed', $a['how'] ?? null, 'how is passed through');
assert_equal(false, $a['temporary'] ?? null, 'temporary is a bool');
assert_equal('claude', $a['agent'] ?? null, 'agent is the first part of agentName');
assert_equal('conv-a', $a['conversation_id'] ?? null, 'the conversation id is the last part, name with colons and spaces ignored');
assert_equal('2026-12-01T10:00:00Z', $a['last_seen_at'] ?? null, 'last_seen_at is the value as given');
assert_equal('2026-12-01T09:59:00Z', $a['ended_at'] ?? null, 'ended_at is the value as given');
assert_equal($repoLocal . '/sub', $a['workdir'] ?? null, 'a missing claim path is ignored and a file path resolves to its directory');
assert_equal('claim_path', $a['workdir_source'] ?? null, 'the workdir came from a claim path');
$gitKeys = ['toplevel', 'branch', 'upstream', 'ahead', 'behind', 'dirty', 'untracked', 'unpushed'];
assert_true(array_diff($gitKeys, array_keys($a['git'] ?? [])) === [], 'git carries every fact');
assert_equal(['toplevel' => $repoLocal, 'branch' => 'main', 'upstream' => null, 'dirty' => 2, 'untracked' => 2, 'unpushed' => 5],
    array_intersect_key($a['git'] ?? [], array_flip(['toplevel', 'branch', 'upstream', 'dirty', 'untracked', 'unpushed'])), 'dirty counts modified and renamed tracked files, untracked counts ? entries, no upstream means every commit not on a remote');
$b = $rows[110] ?? [];
assert_equal(true, $b['temporary'] ?? null, 'a temporary task is flagged');
assert_equal('abandoned', $b['how'] ?? null, 'how abandoned is passed through');
assert_equal('yesterday', $b['last_seen_at'] ?? null, 'last_seen_at is not reformatted');
assert_equal(null, field($b, 'ended_at'), 'a null ended_at stays null');
assert_equal('codex', $b['agent'] ?? null, 'a codex agent');
assert_equal(['branch' => 'main', 'upstream' => 'origin/main', 'ahead' => 2, 'behind' => 1, 'dirty' => 0, 'untracked' => 0, 'unpushed' => 2],
    array_intersect_key($b['git'] ?? [], array_flip(['branch', 'upstream', 'ahead', 'behind', 'dirty', 'untracked', 'unpushed'])), 'ahead and behind come from the branch header, unpushed is ahead when an upstream exists');
assert_equal($repoUp, $b['git']['toplevel'] ?? null, 'toplevel of a workdir that is the repo root');
$c = $rows[125]['git'] ?? [];
assert_equal(['branch' => 'feature', 'upstream' => null, 'dirty' => 0, 'untracked' => 0, 'unpushed' => 1], array_intersect_key($c, array_flip(['branch', 'upstream', 'dirty', 'untracked', 'unpushed'])), 'a branch with no upstream counts only commits missing from every remote');
$d = $rows[140]['git'] ?? [];
assert_equal(['branch' => null, 'upstream' => null, 'dirty' => 0, 'unpushed' => 0], array_intersect_key($d, array_flip(['branch', 'upstream', 'dirty', 'unpushed'])), 'a detached HEAD has a null branch and nothing unpushed');
assert_equal($plain, $rows[105]['workdir'] ?? null, 'a non-git workdir is still reported');
assert_equal(null, field($rows[105] ?? null, 'git'), 'git is null outside a git work tree');
assert_equal(null, field($rows[105] ?? null, 'resume'), 'an agent other than claude, codex and opencode has no resume command');
assert_equal([$tcwd, 'transcript'], [$rows[150]['workdir'] ?? null, $rows[150]['workdir_source'] ?? null], 'with no claim path the workdir is the first cwd of the transcript');
assert_equal(null, field($rows[150] ?? null, 'git'), 'the transcript workdir is not a repo, so git is null');
foreach ([160 => 'a transcript cwd that no longer exists', 170 => 'no claim path and no transcript'] as $id => $why) {
    $row = $rows[$id] ?? [];
    assert_equal([true, null, null, null, null], [isset($rows[$id]), field($row, 'workdir'), field($row, 'workdir_source'), field($row, 'git'), field($row, 'resume')], "{$why}: still listed, workdir, source, git and resume are null");
}
assert_equal([$dirX, 'claim_path'], [$rows[180]['workdir'] ?? null, $rows[180]['workdir_source'] ?? null], 'the first existing claim path wins over the transcript and later paths');
assert_equal($before, $after, 'the call changed no sidecar, status row, sidecar file, git index, ref or object');
assert_equal(['0'], array_values(array_unique(array_map('trim', explode("\n", trim((string)@file_get_contents($root . '/dropped.log')))))), 'the dropped command ran, with no arguments');
assert_equal('main', trim(git($repoLocal, 'rev-parse', '--abbrev-ref', 'HEAD')), 'sanity: the fixture repo stayed on its branch');

echo "Both dropped command output shapes and no repo needed for an empty list\n";
set_dropped([item(131, 'claude:x:conv-bare', [$plain])]);
$bare = call_dropped();
assert_equal([131], array_column($bare['items'] ?? [], 'task_id'), 'a bare list is accepted');
putenv('SESSIONEER_CLAIMS_CMD');
foreach (['{"items":[]}', '[]'] as $empty) {
    set_dropped($empty);
    $reply = call_dropped();
    assert_equal([true, []], [$reply['ok'] ?? null, $reply['items'] ?? null], "{$empty} gives ok with no items even though SESSIONEER_CLAIMS_CMD is unset");
}

echo "Resume command quoting\n";
set_claims();
set_dropped([item(300, 'claude:q:conv-q', [$odd]), item(301, 'codex:q:conv-r', [$plain])]);
$rows = by_task(call_dropped());
$resume = static fn (string $agent, string $id, string $dir, int $task): string => 'sessioneer --agent ' . escapeshellarg($agent) . ' --resume ' . escapeshellarg($id) . ' --workdir ' . escapeshellarg($dir)
    . ' ' . escapeshellarg("Continue Dibs task {$task}: read its latest handoff or checkpoint comment, claim it, re-verify state, then continue");
assert_equal($resume('claude', 'conv-q', $odd, 300), $rows[300]['resume'] ?? null, 'resume is the contract command with each argument quoted, for a workdir with a space and a quote');
assert_equal($resume('codex', 'conv-r', $plain, 301), $rows[301]['resume'] ?? null, 'resume for a codex agent');
$parsed = [];
exec('printf "%s\n" ' . substr((string)($rows[300]['resume'] ?? ''), strlen('sessioneer ')), $parsed);
assert_equal(['--agent', 'claude', '--resume', 'conv-q', '--workdir', $odd, 'Continue Dibs task 300: read its latest handoff or checkpoint comment, claim it, re-verify state, then continue'], $parsed, 'a shell reads the resume command back as exactly those arguments');

echo "Skipped rows\n";
$live = static function (string $name, string $id, ?string $status) use ($plain): void {
    SidecarStore::write_sidecar($name, ['workdir' => $plain, 'spawned_at' => time(), 'agent_session_id' => $id, 'spawned_by_app' => true, 'agent' => 'claude', 'runtime' => 'headless', 'title' => null, 'profile' => null]);
    if ($status !== null) {
        SessionStatusStore::write_status($name, ['status' => $status, 'mode' => 'plan']);
    }
};
$live('track-idle', 'conv-live', 'idle');
$live('track-bare', 'conv-live2', null);
$live('track-working', 'conv-live3', 'working');
set_claims(['conv-held' => ['stdout' => '[{"id":9}]'], 'conv-held2' => ['stdout' => '{"claims":[{"id":9}]}'], 'conv-ok2' => ['stdout' => '{"claims":[]}']]);
@unlink($root . '/claims.log');
set_dropped([
    item(201, 'claude:onlytwo', [$plain]), item(202, 'claude:name:', [$plain]), item(203, 'claude:n:bad/id', [$plain]), item(204, 'claude:n:bad id', [$plain]),
    item(205, '', [$plain]), item(206, 'claude:n:conv-live', [$plain]), item(207, 'claude:n:conv-live2', [$plain]), item(208, 'codex:n:conv-live3', [$plain]),
    item(209, 'claude:n:conv-held', [$plain]), item(210, 'claude:n:conv-held2', [$plain]), item(211, 'claude:n:conv-ok', [$plain]),
    item(212, 'claude:n:conv-ok2', [$plain]), item(213, 'claude:n:a.b_c-d', [$plain]),
]);
$reply = call_dropped();
assert_equal(true, $reply['ok'] ?? null, 'skipping never fails the call');
assert_equal([211, 212, 213], array_column($reply['items'] ?? [], 'task_id'), 'only the clean items are listed, in order');
assert_equal([201 => 'no conversation id', 202 => 'no conversation id', 203 => 'no conversation id', 204 => 'no conversation id', 205 => 'no conversation id',
    206 => 'live session', 207 => 'live session', 208 => 'live session', 209 => 'claim held', 210 => 'claim held'], skipped_map($reply), 'each skipped task has its reason: id missing or malformed, tracked session of any status, live claim in either output shape');
assert_equal([], array_intersect(array_keys(skipped_map($reply)), array_column($reply['items'] ?? [], 'task_id')), 'a skipped task is never also an item');
$asked = (string)@file_get_contents($root . '/claims.log');
assert_contains("conv-held\t0", $asked, 'the claims command gets the conversation id as its only argument');
assert_contains("conv-ok\t0", $asked, 'and is asked about each candidate');

echo "Fail closed: the dropped command\n";
set_claims();
putenv('SESSIONEER_DROPPED_CMD');
assert_fails_closed(call_dropped(), 'dropped command unset', 'SESSIONEER_DROPPED_CMD is not set');
$good = json_encode(['items' => [item(401, 'claude:n:conv-z', [$plain])]]);
set_dropped($good, 3);
assert_fails_closed(call_dropped(), 'dropped command exits non-zero even with valid JSON on stdout', null, 'dropped');
foreach (['' => 'empty output', 'not json at all' => 'non-JSON', '{"nope":[]}' => 'an object with no items', '{"items":"x"}' => 'items that is not a list', '"text"' => 'a JSON string', '42' => 'a JSON number', '[1,2]' => 'a list of non-objects'] as $out => $label) {
    set_dropped((string)$out);
    assert_fails_closed(call_dropped(), "dropped command printing {$label}", null, 'dropped');
}

echo "Fail closed: the claims command and the tracked-session listing\n";
set_dropped([item(501, 'claude:n:conv-y1', [$plain]), item(502, 'claude:n:conv-y2', [$plain])]);
putenv('SESSIONEER_CLAIMS_CMD');
assert_fails_closed(call_dropped(), 'claims command unset with candidates', 'SESSIONEER_CLAIMS_CMD is not set');
set_claims([], '[]', 1);
assert_fails_closed(call_dropped(), 'claims command exits non-zero for every candidate', null, 'claims');
set_claims(['conv-y2' => ['stdout' => '[]', 'exit' => 2]]);
assert_fails_closed(call_dropped(), 'claims command exits non-zero for just the second candidate, no partial list', null, 'claims');
foreach (['' => 'empty output', 'garbage' => 'non-JSON', '"x"' => 'a JSON string', '{"foo":[]}' => 'an object without claims', '{"claims":"x"}' => 'claims that is not a list', '7' => 'a number'] as $out => $label) {
    set_claims(['conv-y2' => ['stdout' => (string)$out]]);
    assert_fails_closed(call_dropped(), "claims command printing {$label} for one candidate", null, 'claims');
}
set_claims();
file_put_contents($root . '/unreadable.sqlite', 'this is not a sqlite database, it is long enough to look like a corrupt one ' . str_repeat('x', 200));
putenv('SESSIONS_SQLITE_FILE=' . $root . '/unreadable.sqlite');
assert_fails_closed(call_dropped(), 'the tracked-session listing cannot be read');
putenv('SESSIONS_SQLITE_FILE=' . $root . '/sessions.sqlite');
assert_equal(true, call_dropped()['ok'] ?? null, 'with the listing readable again the call succeeds');

echo "Fail closed: a dropped command that never answers\n";
set_dropped($good);
putenv('DROPPED_STUB_SLEEP=90');
$started = microtime(true);
assert_fails_closed(call_dropped(), 'dropped command that hangs', null, 'dropped');
assert_true(microtime(true) - $started < 80, 'the hang is cut by a timeout well before the stub ends');

test_exit();
