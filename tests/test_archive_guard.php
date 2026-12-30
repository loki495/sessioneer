<?php

declare(strict_types=1);

/**
 * Step 18: HostAgent\Launch\ArchiveGuard::check(), the guard that refuses to archive an unfinished session, plus the two
 * store additions it needs. Written from the Contract only, before the implementation.
 *
 * Intent per group:
 *  - shape: a refusal is exactly {ok:false, name, needs_archive_confirm:true, archive_guard:{reason, end_state, task_id,
 *    plan_id, handoff_at, last_turn_at}, message}; the message is one sentence naming the session and ending with
 *    "archive anyway with --force-archive REASON or confirm on the dashboard"; null means allow.
 *  - a. exempt: no sidecar, empty conversation id, an agent other than claude/codex/opencode (ollama, antigravity), a
 *    sidecar launcher "quick prompt"; Dibs is never read for them.
 *  - b. rotation: a source with an OPEN rotation (rotation_closed_at null) whose rotated_to receiver is tracked and
 *    has a conversation id is allowed; a closed rotation, or a receiver with no conversation id or no sidecar, is not
 *    an exemption.
 *  - c. finished: the CURRENT session_state `state` line mapping (LaunchLedgerStore::end_state_for) to done / safe to
 *    archive AND stored status idle allows without reading Dibs; a ledger end_state with no or a non-final current
 *    state, any other state, or a working / blocked / missing status, is unfinished (the refusal reports the ledger
 *    end_state; the message says "it is <status>" or "its last state is <end_state or not recorded>").
 *  - d. task: ledger task_id first, else the newest `task` event whose value is a positive integer; none refuses
 *    no_task without reading Dibs.
 *  - e. Dibs: the task is read, and its parent as the plan when it has one; SESSIONEER_STEP_CMD unset, a failing or
 *    malformed read (task or plan), or one slower than min(SESSIONEER_STEP_CMD_TIMEOUT_SECONDS, 10) s, refuses
 *    dibs_unreadable.
 *  - f. handoff: the newest comment whose first non-blank line starts with "Handoff:" across task and plan; none
 *    refuses no_handoff.
 *  - g. last turn: the conversation is imported first (Claude transcript, repeated while `more`, at most 10 passes; a
 *    missing transcript, an importer returning null, still reads the store), then the newest role=user kind=prompt
 *    entry; none, an import that throws (non-debug, an OpenCode database that is missing included) or one still
 *    reporting more after 10 passes refuses last_turn_unknown.
 *  - h. handoff created_at >= last turn start allows (equal included), older refuses stale_handoff.
 *  - errors: an unexpected exception refuses with reason `error` and never throws, except in debug, where it is
 *    rethrown.
 *  - HistoryStore::last_prompt_at(agent, id): the newest user prompt time of that conversation only, or null.
 *  - LaunchLedgerStore force_archive_reason / force_archived_at: set_force_archive_reason() round-trips through read()
 *    and all(), returns false with no row, is not an upsert field (not mirrored from sidecars), and LedgerService rows
 *    carry both keys.
 * Everything runs on temporary SQLite files and a fake SESSIONEER_STEP_CMD (tests/fixtures/loose_ends_step_cmd.php);
 * no tmux, no agent process, no network.
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/lib/assert.php';

$root = sys_get_temp_dir() . '/sessioneer-test-archive-guard-' . getmypid();
exec('rm -rf ' . escapeshellarg($root));
@mkdir($root . '/home/.claude/projects', 0700, true);
@mkdir($root . '/sidecars', 0700, true);
@mkdir($root . '/cache', 0700, true);

foreach ([
    'TMUX_SOCKET' => $root . '/tmux/socket',
    'CACHE_DIR' => $root . '/cache',
    'SIDECAR_DIR' => $root . '/sidecars',
    'SESSIONS_SQLITE_FILE' => $root . '/sessions.sqlite',
    'PUSH_SQLITE_FILE' => $root . '/push.sqlite',
    'LEDGER_SQLITE_FILE' => $root . '/ledger.sqlite',
    'HISTORY_SQLITE_FILE' => $root . '/history.sqlite',
    'HISTORY_SNAPSHOT_DIR' => $root . '/snapshots',
    'HOME_ROOT' => $root . '/home',
    'SESSION_LIST_CACHE_TTL_SECONDS' => '0',
    'OPENCODE_SERVE_URL' => 'http://127.0.0.1:1',
    'OPENCODE_DB_PATH' => $root . '/no-opencode.db',
    'CODEX_BRIDGE_SOCKET' => $root . '/no-codex-bridge.sock',
    'CLAUDE_HEADLESS_SOCKET' => $root . '/no-manager.sock',
    'OLLAMA_URL' => 'http://127.0.0.1:1',
    'SOCKET_CLIENT_FAIL_FAST_IF_ABSENT' => '1',
    'LE_STEP_MAP' => $root . '/steps.json',
    'LE_STEP_LOG' => $root . '/steps.log',
] as $key => $value) {
    putenv("{$key}={$value}");
}
foreach (['SESSIONEER_DEBUG', 'SESSIONEER_STEP_CMD', 'SESSIONEER_STEP_CMD_TIMEOUT_SECONDS', 'HISTORY_IMPORT_MAX_BYTES', 'SESSIONEER_SELF', 'SESSIONEER_SESSION_NAME', 'CODEX_THREAD_ID', 'CLAUDE_CONFIG_DIR'] as $key) {
    putenv($key);
}

if (!str_starts_with(\HostAgent\Services\Config::sidecar_dir(), $root . '/') || !str_starts_with(\HostAgent\Services\Config::sessions_sqlite_path(), $root . '/')
    || !str_starts_with(\HostAgent\Services\Config::ledger_sqlite_path(), $root . '/') || !str_starts_with(\HostAgent\Services\Config::history_sqlite_path(), $root . '/')) {
    fwrite(STDERR, "REFUSING TO RUN: configuration resolves to the real host.\n");
    exit(1);
}

register_shutdown_function(static function () use ($root): void {
    exec('chmod -R u+rwX ' . escapeshellarg($root) . ' 2>/dev/null; rm -rf ' . escapeshellarg($root));
});

require_once dirname(__DIR__) . '/host-agent/lib/Sessions.php';

use HostAgent\History\HistoryStore;
use HostAgent\Launch\LedgerService;
use HostAgent\Stores\LaunchLedgerStore;
use HostAgent\Stores\SessionStateStore;
use HostAgent\Stores\SessionStatusStore;
use HostAgent\Stores\SidecarStore;
use HostAgent\Stores\SqliteDb;

const GUARD = 'HostAgent\Launch\ArchiveGuard';
const TAIL = 'archive anyway with --force-archive REASON or confirm on the dashboard';
const REFUSAL_KEYS = ['archive_guard', 'message', 'name', 'needs_archive_confirm', 'ok'];
const GUARD_KEYS = ['end_state', 'handoff_at', 'last_turn_at', 'plan_id', 'reason', 'task_id'];

$NOW = time();

/** @return mixed the guard's reply, or a marker array when the class or method is missing or it threw */
function guard(string $name): mixed
{
    if (!is_callable([GUARD, 'check'])) {
        return ['<missing>' => GUARD . '::check'];
    }
    try {
        return call_user_func([GUARD, 'check'], $name);
    } catch (Throwable $e) {
        return ['<threw>' => get_class($e) . ': ' . $e->getMessage()];
    }
}

/**
 * A tracked session. Options: agent, status (null = no status row), end_state (ledger only), state (current
 * session_state `state` line, or a list merged in order), task (ledger task_id), task_events [[value, at]], launcher,
 * profile, runtime.
 *
 * @param array<string, mixed> $o
 */
function seed(string $name, ?string $conv, array $o = []): void
{
    $agent = $o['agent'] ?? 'claude';
    SidecarStore::write_sidecar($name, ['workdir' => '/w/' . $name, 'spawned_at' => time(), 'agent_session_id' => $conv, 'spawned_by_app' => true, 'agent' => $agent, 'runtime' => $o['runtime'] ?? 'headless', 'profile' => $o['profile'] ?? null]);
    $status = array_key_exists('status', $o) ? $o['status'] : 'idle';
    if ($status !== null) {
        SessionStatusStore::write_status($name, ['status' => $status, 'mode' => 'default']);
    }
    if (isset($o['launcher'])) {
        SidecarStore::set_launcher($name, $o['launcher'], null);
    }
    if ($conv === null || $conv === '') {
        return;
    }
    LaunchLedgerStore::upsert($agent, $conv, ['session_name' => $name] + (isset($o['task']) ? ['task_id' => $o['task']] : []));
    if (isset($o['end_state'])) {
        LaunchLedgerStore::set_end_state($agent, $conv, $o['end_state']);
    }
    if (isset($o['session_line'])) {
        SessionStateStore::merge($conv, ['session_line' => $o['session_line']]);
    }
    foreach ((array)($o['state'] ?? []) as $line) {
        SessionStateStore::merge($conv, ['state' => $line]);
    }
    foreach ($o['task_events'] ?? [] as [$value, $at]) {
        LaunchLedgerStore::record_event($agent, $conv, 'task', (string)$value, $at);
    }
}

/** @param list<array{0: string, 1: string, 2: int}> $rows role, kind, at - written in this order */
function hist(string $agent, string $conv, array $rows): void
{
    static $seq = 0;
    $pdo = HistoryStore::db();
    $entries = [];
    foreach ($rows as $i => [$role, $kind, $at]) {
        $seq++;
        $entries[] = ['source_key' => 'seed-' . $conv, 'seq' => $seq, 'position' => $i, 'generation' => 0, 'role' => $role, 'kind' => $kind,
            'tool_name' => null, 'tool_use_id' => null, 'at' => $at, 'text' => "{$role} {$kind} {$i}", 'full_chars' => 10, 'trimmed' => false];
    }
    HistoryStore::write_batch($pdo, $agent, $conv, $entries, ['path' => '/nonexistent/' . $conv . '.jsonl', 'profile' => null, 'inode' => 0, 'offset' => 0,
        'line' => 0, 'generation' => 0, 'size' => 0, 'mtime' => 0, 'tail_hash' => ''], time());
}

/** @param array<int|string, mixed> $docs reply per Dibs id (see tests/fixtures/loose_ends_step_cmd.php) */
function dibs(array $docs): void
{
    global $root;
    file_put_contents($root . '/steps.json', json_encode($docs, JSON_THROW_ON_ERROR));
    putenv('SESSIONEER_STEP_CMD=' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/fixtures/loose_ends_step_cmd.php'));
    @unlink($root . '/steps.log');
}

function dibs_off(): void
{
    global $root;
    putenv('SESSIONEER_STEP_CMD');
    @unlink($root . '/steps.log');
}

/** @return list<string> the ids read through the step command, in order */
function reads(): array
{
    global $root;
    $lines = array_values(array_filter(explode("\n", (string)@file_get_contents($root . '/steps.log'))));

    return array_map(static fn (string $l): string => (string)(explode("\t", $l)[1] ?? ''), $lines);
}

/** @param list<array<string, mixed>> $comments */
function doc(int $id, ?int $parent = null, array $comments = []): array
{
    $doc = ['id' => $id, 'state' => 'OPEN', 'title' => "Doc {$id}"];
    if ($parent !== null) {
        $doc['parent'] = ['id' => $parent, 'state' => 'OPEN'];
    }
    $doc['comments'] = ['items' => $comments];

    return $doc;
}

function comment(int $id, string $body, int $at): array
{
    return ['id' => $id, 'body' => $body, 'createdAt' => gmdate('Y-m-d\TH:i:s\Z', $at)];
}

function t(int $secondsAgo): int
{
    return $GLOBALS['NOW'] - $secondsAgo;
}

/** Asserts the full refusal shape and returns its archive_guard block (or []). */
function refused(mixed $reply, string $name, string $reason, string $label): array
{
    if (!is_array($reply) || ($reply['ok'] ?? null) !== false) {
        assert_true(false, "{$label}: refused (got " . substr((string)json_encode($reply), 0, 300) . ')');

        return [];
    }
    $keys = array_keys($reply);
    sort($keys);
    assert_equal(REFUSAL_KEYS, $keys, "{$label}: refusal keys are exactly ok, name, needs_archive_confirm, archive_guard, message");
    assert_equal($name, $reply['name'] ?? null, "{$label}: names the session");
    assert_equal(true, $reply['needs_archive_confirm'] ?? null, "{$label}: needs_archive_confirm is true");
    $block = is_array($reply['archive_guard'] ?? null) ? $reply['archive_guard'] : [];
    $blockKeys = array_keys($block);
    sort($blockKeys);
    assert_equal(GUARD_KEYS, $blockKeys, "{$label}: archive_guard keys are exactly reason, end_state, task_id, plan_id, handoff_at, last_turn_at");
    assert_equal($reason, $block['reason'] ?? null, "{$label}: reason {$reason}");
    $message = is_string($reply['message'] ?? null) ? $reply['message'] : '';
    assert_true($message !== '' && !str_contains($message, "\n"), "{$label}: the message is one non-empty line");
    assert_contains($name, $message, "{$label}: the message names the session");
    assert_true(str_ends_with(rtrim($message, ". "), TAIL), "{$label}: the message ends with \"" . TAIL . '" (got ' . var_export($message, true) . ')');

    return $block;
}

function allowed(mixed $reply, string $label): void
{
    assert_true($reply === null, "{$label}: allowed (null)" . ($reply === null ? '' : ' - got ' . substr((string)json_encode($reply), 0, 300)));
}

/** A key of the archive_guard block, '<missing>' when absent (a present null stays null). */
function bk(array $block, string $key): mixed
{
    return array_key_exists($key, $block) ? $block[$key] : '<missing>';
}

function message_of(mixed $reply): string
{
    return is_array($reply) && is_string($reply['message'] ?? null) ? $reply['message'] : '';
}

assert_true(class_exists(GUARD), 'HostAgent\Launch\ArchiveGuard exists');
assert_true(is_callable([GUARD, 'check']), 'ArchiveGuard::check is a public static method');

// ---------------------------------------------------------------------------------------------------------------------
echo "a. exempt targets\n";
dibs([77 => doc(77)]);
allowed(guard('nobody-tracked-here'), 'a: no sidecar');
seed('ag-a-noid', null, ['task' => 77]);
allowed(guard('ag-a-noid'), 'a: a null conversation id');
seed('ag-a-emptyid', '', ['task' => 77]);
allowed(guard('ag-a-emptyid'), 'a: an empty conversation id');
seed('ag-a-ollama', 'conv-a-ollama', ['agent' => 'ollama', 'end_state' => 'waiting on andres']);
allowed(guard('ag-a-ollama'), 'a: an Ollama session, unfinished');
seed('ag-a-agy', 'conv-a-agy', ['agent' => 'antigravity', 'runtime' => 'tmux']);
allowed(guard('ag-a-agy'), 'a: an Antigravity session, unfinished');
seed('ag-a-qp', 'conv-a-qp', ['launcher' => 'quick prompt', 'status' => 'working']);
allowed(guard('ag-a-qp'), 'a: a Quick Prompt session, even working');
seed('ag-a-cli', 'conv-a-cli', ['launcher' => 'cli']);
refused(guard('ag-a-cli'), 'ag-a-cli', 'no_task', 'a: control - the same session launched from the CLI is guarded');
assert_equal([], reads(), 'a: Dibs is never read for exempt targets or a session with no task');

// ---------------------------------------------------------------------------------------------------------------------
echo "b. rotation exemption\n";
dibs([77 => doc(77)]);
seed('ag-b-src', 'conv-b-src');
seed('ag-b-recv', 'conv-b-recv', ['status' => 'working']);
SidecarStore::set_rotation('ag-b-recv', 'ag-b-src', null);
SidecarStore::set_rotation('ag-b-src', null, 'ag-b-recv');
allowed(guard('ag-b-src'), 'b: a source whose receiver is tracked and started');
assert_equal([], reads(), 'b: the exemption reads no Dibs');
seed('ag-b-src2', 'conv-b-src2');
seed('ag-b-recv2', null);
SidecarStore::set_rotation('ag-b-src2', null, 'ag-b-recv2');
refused(guard('ag-b-src2'), 'ag-b-src2', 'no_task', 'b: a receiver that has not started is no exemption');
seed('ag-b-src3', 'conv-b-src3');
SidecarStore::set_rotation('ag-b-src3', null, 'ag-b-gone');
refused(guard('ag-b-src3'), 'ag-b-src3', 'no_task', 'b: a receiver with no sidecar is no exemption');
// R2: only an OPEN rotation exempts; a closed one (rotation_closed_at set) leaves the guard to run.
seed('ag-b-src4', 'conv-b-src4');
seed('ag-b-recv4', 'conv-b-recv4', ['status' => 'working']);
SidecarStore::set_rotation('ag-b-recv4', 'ag-b-src4', null);
SidecarStore::set_rotation('ag-b-src4', null, 'ag-b-recv4');
SidecarStore::close_rotation('ag-b-src4', time());
assert_true(is_int(SidecarStore::read_sidecar('ag-b-src4')['rotation_closed_at'] ?? null), 'b: R2: read_sidecar exposes rotation_closed_at');
refused(guard('ag-b-src4'), 'ag-b-src4', 'no_task', 'b: R2: a closed rotation is no exemption');

// ---------------------------------------------------------------------------------------------------------------------
echo "c. finished sessions\n";
dibs([77 => doc(77)]);
foreach (['claude', 'codex', 'opencode'] as $agent) {
    foreach (['done', 'safe to archive'] as $state) {
        $name = 'ag-c-' . $agent . '-' . str_replace(' ', '', $state);
        $line = $state === 'done' ? 'All planned work is done.' : 'Safe to archive this session.';
        seed($name, 'conv-' . $name, ['agent' => $agent, 'state' => $line, 'task' => 77]);
        allowed(guard($name), "c: {$agent}, current state {$state}, idle");
    }
}
assert_equal([], reads(), 'c: a finished session is allowed without reading Dibs');

// The "This session:" line: a finished session is allowed only when everything it leaves behind has an owner.
foreach (['nothing left', 'docs (owner: 3141)', 'docs (owner: 3141); push (owner: Andres)'] as $i => $line) {
    seed("ag-c-line{$i}", "conv-ag-c-line{$i}", ['state' => 'Safe to archive this session.', 'session_line' => $line]);
    allowed(guard("ag-c-line{$i}"), "c: session line \"{$line}\"");
}
seed('ag-c-unowned', 'conv-ag-c-unowned', ['state' => 'Safe to archive this session.', 'session_line' => 'docs (owner: 3141); push']);
$reply = guard('ag-c-unowned');
refused($reply, 'ag-c-unowned', 'no_task', 'c: a leftover with no owner');
assert_contains('has a leftover with no owner', message_of($reply), 'c: unowned: the message says why');
seed('ag-c-owned-busy', 'conv-ag-c-owned-busy', ['state' => 'Safe to archive this session.', 'session_line' => 'nothing left', 'status' => 'working']);
assert_contains('it is working', message_of(guard('ag-c-owned-busy')), 'c: nothing left but working is still refused');

// R1: finished is the CURRENT session_state `state`, not the ledger end_state, which only ever moves to a final value.
seed('ag-c-ledger-only', 'conv-ag-c-ledger-only', ['end_state' => 'done']);
$block = refused(guard('ag-c-ledger-only'), 'ag-c-ledger-only', 'no_task', 'c: R1: ledger end_state done but no current state row, idle');
assert_equal('done', bk($block, 'end_state'), 'c: R1: no current state: the refusal still reports the ledger end_state');
seed('ag-c-moved-on', 'conv-ag-c-moved-on', ['state' => ['All planned work is done.', 'Now: working on step 3']]);
assert_equal('done', LaunchLedgerStore::read('claude', 'conv-ag-c-moved-on')['end_state'] ?? null, 'c: R1: fixture: the ledger end_state stays done after a non-final state');
$block = refused(guard('ag-c-moved-on'), 'ag-c-moved-on', 'no_task', 'c: R1: a final state followed by a non-final one is unfinished');
assert_equal('done', bk($block, 'end_state'), 'c: R1: moved on: end_state reports the ledger value');
seed('ag-c-state-working', 'conv-ag-c-state-working', ['state' => 'All planned work is done.', 'status' => 'working']);
refused(guard('ag-c-state-working'), 'ag-c-state-working', 'no_task', 'c: R1: current state done but working');

foreach (['working', 'blocked'] as $status) {
    $name = 'ag-c-done-' . $status;
    seed($name, 'conv-' . $name, ['end_state' => 'done', 'status' => $status]);
    $block = refused(guard($name), $name, 'no_task', "c: end state done but {$status}");
    assert_equal('done', $block['end_state'] ?? '<missing>', "c: {$status}: end_state is reported");
    assert_contains("it is {$status}", message_of(guard($name)), "c: {$status}: the message says \"it is {$status}\"");
    assert_contains('and it has no Dibs task to look for a handoff on', message_of(guard($name)), "c: {$status}: and why no handoff could be looked for");
}
seed('ag-c-done-nostatus', 'conv-ag-c-done-nostatus', ['end_state' => 'done', 'status' => null]);
refused(guard('ag-c-done-nostatus'), 'ag-c-done-nostatus', 'no_task', 'c: end state done but no stored status');
foreach (['waiting on andres', 'waiting on other work', 'continue here', 'continue elsewhere'] as $state) {
    $name = 'ag-c-' . str_replace(' ', '-', $state);
    seed($name, 'conv-' . $name, ['end_state' => $state]);
    $block = refused(guard($name), $name, 'no_task', "c: idle, end state {$state}");
    assert_equal($state, $block['end_state'] ?? '<missing>', "c: {$state}: end_state is reported");
    assert_contains("its last state is {$state}", message_of(guard($name)), "c: {$state}: the message gives the last state");
}
seed('ag-c-none', 'conv-ag-c-none');
$block = refused(guard('ag-c-none'), 'ag-c-none', 'no_task', 'c: idle, no end state');
assert_equal(null, bk($block, 'end_state'), 'c: no end state: end_state null');
assert_contains('its last state is not recorded', message_of(guard('ag-c-none')), 'c: no end state: the message says "not recorded"');
seed('ag-c-codex', 'conv-ag-c-codex', ['agent' => 'codex', 'end_state' => 'continue here']);
refused(guard('ag-c-codex'), 'ag-c-codex', 'no_task', 'c: an unfinished Codex session is guarded');
seed('ag-c-opencode', 'ses_agcopencode', ['agent' => 'opencode']);
refused(guard('ag-c-opencode'), 'ag-c-opencode', 'no_task', 'c: an unfinished OpenCode session is guarded');

// ---------------------------------------------------------------------------------------------------------------------
echo "d. task id resolution\n";
dibs([77 => doc(77)]);
seed('ag-d-none', 'conv-ag-d-none', ['task_events' => [['0', t(300)], ['-5', t(200)], ['abc', t(100)]]]);
$block = refused(guard('ag-d-none'), 'ag-d-none', 'no_task', 'd: no task_id and no positive integer task event');
assert_equal([null, null, null, null], [bk($block, 'task_id'), bk($block, 'plan_id'), bk($block, 'handoff_at'), bk($block, 'last_turn_at')], 'd: no_task: task, plan, handoff and turn are null');
assert_equal([], reads(), 'd: no_task reads no Dibs');

dibs([77 => doc(77, null, [comment(1, 'Handoff: continue', t(10))]), 88 => ['exit' => 3]]);
seed('ag-d-ledger', 'conv-ag-d-ledger', ['task' => 77, 'task_events' => [['88', t(50)]]]);
hist('claude', 'conv-ag-d-ledger', [['user', 'prompt', t(100)]]);
allowed(guard('ag-d-ledger'), 'd: the ledger task_id wins over a task event');
assert_equal(['77'], reads(), 'd: only the ledger task is read');

dibs([88 => doc(88, null, [comment(2, 'Handoff: continue', t(10))])]);
seed('ag-d-event', 'conv-ag-d-event', ['task_events' => [['88', t(300)], ['not a number', t(200)], ['0', t(150)]]]);
hist('claude', 'conv-ag-d-event', [['user', 'prompt', t(100)]]);
allowed(guard('ag-d-event'), 'd: no task_id: the newest positive integer task event is used');
assert_equal(['88'], reads(), 'd: the event task is read');

dibs([89 => doc(89, null, [comment(3, 'Handoff: continue', t(10))]), 88 => ['exit' => 3]]);
seed('ag-d-newest', 'conv-ag-d-newest', ['task_events' => [['88', t(300)], ['89', t(200)]]]);
hist('claude', 'conv-ag-d-newest', [['user', 'prompt', t(100)]]);
allowed(guard('ag-d-newest'), 'd: of two task events the newest is used');
assert_equal(['89'], reads(), 'd: only the newest event task is read');

// ---------------------------------------------------------------------------------------------------------------------
echo "e. Dibs reads\n";
dibs_off();
seed('ag-e-unset', 'conv-ag-e-unset', ['task' => 77]);
hist('claude', 'conv-ag-e-unset', [['user', 'prompt', t(100)]]);
$block = refused(guard('ag-e-unset'), 'ag-e-unset', 'dibs_unreadable', 'e: SESSIONEER_STEP_CMD unset');
assert_equal(77, $block['task_id'] ?? null, 'e: unset: task_id is reported');
assert_contains('and Dibs could not be read to look for a handoff on task 77', message_of(guard('ag-e-unset')), 'e: unset: the message says Dibs could not be read for task 77');

foreach ([
    'the command fails' => [77 => ['exit' => 2]],
    'the task has no entry' => [],
    'the output is not JSON' => [77 => ['raw' => 'not json at all']],
    'the document is another id' => [77 => doc(78, null, [comment(4, 'Handoff: x', t(10))])],
] as $label => $docs) {
    dibs($docs);
    $block = refused(guard('ag-e-unset'), 'ag-e-unset', 'dibs_unreadable', "e: {$label}");
    assert_equal(77, $block['task_id'] ?? null, "e: {$label}: task_id is reported");
}

dibs([77 => doc(77, 70, [comment(5, 'Handoff: fresh on the task', t(10))]), 70 => ['exit' => 2]]);
$block = refused(guard('ag-e-unset'), 'ag-e-unset', 'dibs_unreadable', 'e: the task reads but its parent plan does not, even with a fresh handoff on the task');
assert_equal(77, $block['task_id'] ?? null, 'e: plan failure: task_id is reported');
assert_equal(['70', '77'], (static function (): array { $r = reads(); sort($r); return $r; })(), 'e: the task and its parent were both read');

dibs([77 => doc(77, null, [comment(6, 'Handoff: on a task with no parent', t(10))])]);
allowed(guard('ag-e-unset'), 'e: a task with no parent is read alone');
assert_equal(['77'], reads(), 'e: no plan read when the task has no parent');

// R6: the guard's Dibs reads time out after min(SESSIONEER_STEP_CMD_TIMEOUT_SECONDS, 10) seconds. The reply would allow
// (fresh handoff, older prompt) if it arrived, so only a timed-out read refuses dibs_unreadable.
putenv('SESSIONEER_STEP_CMD_TIMEOUT_SECONDS=30');
dibs([77 => doc(77, null, [comment(7, 'Handoff: fresh but slow', t(10))]) + ['sleep' => 12]]);
$started = microtime(true);
$reply = guard('ag-e-unset');
$elapsed = microtime(true) - $started;
refused($reply, 'ag-e-unset', 'dibs_unreadable', 'e: R6: a read slower than 10 s is cut off even when the configured timeout is 30');
assert_true($elapsed < 11.5, sprintf('e: R6: the guard gives up after about 10 s (took %.1f s)', $elapsed));
putenv('SESSIONEER_STEP_CMD_TIMEOUT_SECONDS=2');
dibs([77 => doc(77, null, [comment(8, 'Handoff: fresh but slow', t(10))]) + ['sleep' => 4]]);
$started = microtime(true);
$reply = guard('ag-e-unset');
$elapsed = microtime(true) - $started;
refused($reply, 'ag-e-unset', 'dibs_unreadable', 'e: R6: a configured timeout below 10 s is honoured');
assert_true($elapsed < 3.5, sprintf('e: R6: the guard gives up after about 2 s (took %.1f s)', $elapsed));
putenv('SESSIONEER_STEP_CMD_TIMEOUT_SECONDS');

// ---------------------------------------------------------------------------------------------------------------------
echo "f. handoff detection\n";
seed('ag-f', 'conv-ag-f', ['task' => 77]);
hist('claude', 'conv-ag-f', [['user', 'prompt', t(1000)]]);
dibs([77 => doc(77, 70, [comment(10, 'Checkpoint: half done', t(10))]), 70 => doc(70, null, [comment(11, 'Plan notes', t(10))])]);
$block = refused(guard('ag-f'), 'ag-f', 'no_handoff', 'f: no handoff comment on task or plan');
assert_equal([77, 70, null, null], [bk($block, 'task_id'), bk($block, 'plan_id'), bk($block, 'handoff_at'), bk($block, 'last_turn_at')], 'f: no_handoff: task and plan ids, no handoff or turn time');
assert_contains('and task 77 and its plan have no handoff', message_of(guard('ag-f')), 'f: the message says task 77 and its plan have no handoff');
foreach ([
    'Handoff: only on the second line' => "Notes first\nHandoff: later line",
    'a plural "Handoffs:"' => 'Handoffs: several',
    'no colon' => 'Handoff - next steps',
    'quoted mention' => 'See the "Handoff:" comment above',
] as $label => $body) {
    dibs([77 => doc(77, 70, [comment(12, $body, t(10))]), 70 => doc(70)]);
    refused(guard('ag-f'), 'ag-f', 'no_handoff', "f: {$label} is not a handoff");
}
foreach ([
    'first line' => "Handoff: continue with step 4\nDetails",
    'after blank lines' => "\n\n   \nHandoff: continue",
] as $label => $body) {
    dibs([77 => doc(77, 70, [comment(13, $body, t(10))]), 70 => doc(70)]);
    allowed(guard('ag-f'), "f: \"Handoff:\" on the {$label} counts (task comment)");
    dibs([77 => doc(77, 70), 70 => doc(70, null, [comment(14, $body, t(10))])]);
    allowed(guard('ag-f'), "f: \"Handoff:\" on the {$label} counts (plan comment)");
}

// ---------------------------------------------------------------------------------------------------------------------
echo "g/h. last turn and freshness\n";
seed('ag-g', 'conv-ag-g', ['task' => 77]);
hist('claude', 'conv-ag-g', [['user', 'prompt', t(5000)], ['user', 'prompt', t(1000)], ['assistant', 'reply', t(500)], ['user', 'tool_result', t(400)], ['assistant', 'tool_call', t(300)]]);
hist('claude', 'conv-ag-g-other', [['user', 'prompt', t(50)]]);
hist('codex', 'conv-ag-g', [['user', 'prompt', t(40)]]);

dibs([77 => doc(77, 70), 70 => doc(70, null, [comment(20, 'Handoff: after the last prompt', t(700))])]);
allowed(guard('ag-g'), 'h: a plan handoff written after the last prompt (tool results and replies later do not count as turns)');
dibs([77 => doc(77, 70, [comment(21, 'Handoff: written during the last turn', t(1000))]), 70 => doc(70)]);
allowed(guard('ag-g'), 'h: a handoff at exactly the last turn start counts');
dibs([77 => doc(77, 70), 70 => doc(70, null, [comment(22, 'Handoff: one second before the last turn', t(1001))])]);
$block = refused(guard('ag-g'), 'ag-g', 'stale_handoff', 'h: a handoff one second older than the last turn');
assert_equal([77, 70, t(1001), t(1000)], [$block['task_id'] ?? null, $block['plan_id'] ?? null, $block['handoff_at'] ?? null, $block['last_turn_at'] ?? null], 'h: stale: task, plan, handoff and last turn times are reported');
assert_contains('and the newest handoff on plan 70 is older than its last turn', message_of(guard('ag-g')), 'h: stale: the message names plan 70');
dibs([77 => doc(77, 70, [comment(23, 'Handoff: old one on the task', t(3000))]), 70 => doc(70, null, [comment(24, 'Handoff: newer on the plan', t(900))])]);
allowed(guard('ag-g'), 'h: the newest handoff across task and plan decides (plan newer)');
dibs([77 => doc(77, 70, [comment(25, 'Handoff: newer on the task', t(900))]), 70 => doc(70, null, [comment(26, 'Handoff: old on the plan', t(3000))])]);
allowed(guard('ag-g'), 'h: the newest handoff across task and plan decides (task newer)');
dibs([77 => doc(77, 70, [comment(27, 'Handoff: oldest', t(4000)), comment(28, 'Note: newer but not a handoff', t(10))]), 70 => doc(70, null, [comment(29, 'Handoff: older plan one', t(2000))])]);
$block = refused(guard('ag-g'), 'ag-g', 'stale_handoff', 'h: every handoff predates the last turn');
assert_equal(t(2000), $block['handoff_at'] ?? null, 'h: handoff_at is the newest handoff, not the newest comment');

seed('ag-g-none', 'conv-ag-g-none', ['task' => 77]);
hist('claude', 'conv-ag-g-none', [['assistant', 'reply', t(100)], ['user', 'tool_result', t(90)]]);
dibs([77 => doc(77, 70), 70 => doc(70, null, [comment(30, 'Handoff: x', t(10))])]);
$block = refused(guard('ag-g-none'), 'ag-g-none', 'last_turn_unknown', 'g: no user prompt in the history store');
assert_equal([t(10), null], [bk($block, 'handoff_at'), bk($block, 'last_turn_at')], 'g: last_turn_unknown: handoff time known, last turn null');
assert_contains('and its last turn could not be dated from the history store', message_of(guard('ag-g-none')), 'g: the message says the last turn could not be dated');
seed('ag-g-empty', 'conv-ag-g-empty', ['task' => 77]);
refused(guard('ag-g-empty'), 'ag-g-empty', 'last_turn_unknown', 'g: nothing at all in the history store');

seed('ag-g-codex', 'thread-ag-g-codex', ['agent' => 'codex', 'task' => 77]);
hist('codex', 'thread-ag-g-codex', [['user', 'prompt', t(800)]]);
allowed(guard('ag-g-codex'), 'g: Codex with no rollout file: the stored history is used (handoff newer)');
hist('codex', 'thread-ag-g-codex', [['user', 'prompt', t(5)]]);
refused(guard('ag-g-codex'), 'ag-g-codex', 'stale_handoff', 'g: Codex: a newer stored prompt makes the handoff stale');
seed('ag-g-oc', 'ses_aggoc', ['agent' => 'opencode', 'task' => 77]);
hist('opencode', 'ses_aggoc', [['user', 'prompt', t(800)]]);
refused(guard('ag-g-oc'), 'ag-g-oc', 'last_turn_unknown', 'g: R4: an OpenCode import that throws (no database) leaves the last turn unknown');

echo "g. the conversation is imported first\n";
$transcriptDir = $root . '/home/.claude/projects/-w-import';
@mkdir($transcriptDir, 0700, true);
$base = strtotime('2026-06-01T00:00:00Z');
/** @param list<int> $promptAts */
$writeTranscript = static function (string $uuid, int $lines, int $pad, ?callable $promptAt = null) use ($transcriptDir, $base): string {
    $out = '';
    for ($i = 0; $i < $lines; $i++) {
        $at = $promptAt !== null ? $promptAt($i) : $base + $i * 60;
        $out .= json_encode(['type' => 'user', 'uuid' => 'u-' . $i, 'timestamp' => gmdate('Y-m-d\TH:i:s.000\Z', $at), 'cwd' => '/w/import',
            'message' => ['role' => 'user', 'content' => 'prompt ' . $i . ' ' . str_repeat('x', $pad)]]) . "\n";
    }
    $path = $transcriptDir . '/' . $uuid . '.jsonl';
    file_put_contents($path, $out);

    return $path;
};
$uuid1 = '11111111-2222-4333-8444-555555555501';
$writeTranscript($uuid1, 2, 20, static fn (int $i): int => $base + $i * 600);
seed('ag-g-import', $uuid1, ['task' => 77]);
dibs([77 => doc(77, 70), 70 => doc(70, null, [comment(40, 'Handoff: between the two prompts', $base + 300)])]);
$block = refused(guard('ag-g-import'), 'ag-g-import', 'stale_handoff', 'g: a Claude transcript not yet in the store is imported before the last turn is read');
assert_equal($base + 600, $block['last_turn_at'] ?? null, 'g: import: last_turn_at is the transcript\'s newest prompt');
assert_true(HistoryStore::count('claude', $uuid1) >= 2, 'g: import: the transcript is now in the history store');
dibs([77 => doc(77, 70), 70 => doc(70, null, [comment(41, 'Handoff: after both prompts', $base + 900)])]);
allowed(guard('ag-g-import'), 'g: import: a handoff after the newest transcript prompt allows');

putenv('HISTORY_IMPORT_MAX_BYTES=4096');
$uuid2 = '11111111-2222-4333-8444-555555555502';
$writeTranscript($uuid2, 12, 1000);
seed('ag-g-more', $uuid2, ['task' => 77]);
dibs([77 => doc(77, 70), 70 => doc(70, null, [comment(42, 'Handoff: between prompt 8 and 9', $base + 8 * 60 + 30)])]);
$block = refused(guard('ag-g-more'), 'ag-g-more', 'stale_handoff', 'g: an import that needs several passes is repeated while it says more');
assert_equal($base + 11 * 60, $block['last_turn_at'] ?? null, 'g: more: the last prompt at the end of the transcript is reached');

$uuid3 = '11111111-2222-4333-8444-555555555503';
$writeTranscript($uuid3, 400, 1000);
seed('ag-g-cap', $uuid3, ['task' => 77]);
dibs([77 => doc(77, 70), 70 => doc(70, null, [comment(43, 'Handoff: in the middle of a huge transcript', $base + 200 * 60)])]);
refused(guard('ag-g-cap'), 'ag-g-cap', 'last_turn_unknown', 'g: R4: an import still reporting more after 10 passes leaves the last turn unknown');
$capped = HistoryStore::count('claude', $uuid3);
assert_true($capped > 0 && $capped < 200, "g: cap: only part of the transcript was imported ({$capped} entries)");
putenv('HISTORY_IMPORT_MAX_BYTES');

$uuid4 = '11111111-2222-4333-8444-555555555504';
$locked = $writeTranscript($uuid4, 1, 20, static fn (): int => $base + 5000);
chmod($locked, 0000);
seed('ag-g-throws', $uuid4, ['task' => 77]);
hist('claude', $uuid4, [['user', 'prompt', $base]]);
dibs([77 => doc(77, 70), 70 => doc(70, null, [comment(44, 'Handoff: after the stored prompt', $base + 100)])]);
if (is_readable($locked)) {
    echo "  (skipped: running with permissions that read a mode-000 file)\n";
} else {
    refused(guard('ag-g-throws'), 'ag-g-throws', 'last_turn_unknown', 'g: R4: an import that throws (non-debug) leaves the last turn unknown');
}
chmod($locked, 0600);

// ---------------------------------------------------------------------------------------------------------------------
echo "errors: check() never throws outside debug\n";
seed('ag-err', 'conv-ag-err');
$brokenLedger = $root . '/ledger-is-a-directory';
@mkdir($brokenLedger, 0700, true);
putenv('LEDGER_SQLITE_FILE=' . $brokenLedger);
SqliteDb::reset_connections_for_tests();
$reply = guard('ag-err');
assert_true(!isset($reply['<threw>']), 'errors: an unreadable ledger does not throw out of check()' . (isset($reply['<threw>']) ? ' - ' . $reply['<threw>'] : ''));
refused($reply, 'ag-err', 'error', 'errors: an unexpected failure refuses with reason error');
putenv('SESSIONEER_DEBUG=1');
$threw = false;
if (is_callable([GUARD, 'check'])) {
    try {
        call_user_func([GUARD, 'check'], 'ag-err');
    } catch (Throwable) {
        $threw = true;
    }
}
assert_true($threw, 'errors: in debug the exception is rethrown');
putenv('SESSIONEER_DEBUG');
putenv('LEDGER_SQLITE_FILE=' . $root . '/ledger.sqlite');
SqliteDb::reset_connections_for_tests();

// ---------------------------------------------------------------------------------------------------------------------
echo "HistoryStore::last_prompt_at\n";
assert_true(method_exists(HistoryStore::class, 'last_prompt_at'), 'HistoryStore::last_prompt_at exists');
$lpa = static fn (string $agent, string $conv): mixed => method_exists(HistoryStore::class, 'last_prompt_at') ? HistoryStore::last_prompt_at($agent, $conv) : '<missing>';
assert_equal(null, $lpa('claude', 'conv-never-seen'), 'last_prompt_at: null for an unknown conversation');
hist('claude', 'conv-lpa', [['assistant', 'reply', 900], ['user', 'tool_result', 950]]);
assert_equal(null, $lpa('claude', 'conv-lpa'), 'last_prompt_at: null when the conversation has no user prompt');
hist('claude', 'conv-lpa', [['user', 'prompt', 1000], ['user', 'prompt', 2000], ['assistant', 'reply', 3000], ['user', 'tool_result', 3100]]);
hist('claude', 'conv-lpa-other', [['user', 'prompt', 9000]]);
hist('codex', 'conv-lpa', [['user', 'prompt', 8000]]);
assert_equal(2000, $lpa('claude', 'conv-lpa'), 'last_prompt_at: the newest user prompt of that agent and conversation only');
assert_equal(8000, $lpa('codex', 'conv-lpa'), 'last_prompt_at: keyed by agent too');

// ---------------------------------------------------------------------------------------------------------------------
echo "LaunchLedgerStore force_archive_reason / force_archived_at\n";
$setForce = static fn (string $agent, string $conv, string $reason, int $at): mixed => method_exists(LaunchLedgerStore::class, 'set_force_archive_reason')
    ? LaunchLedgerStore::set_force_archive_reason($agent, $conv, $reason, $at) : '<missing>';
assert_true(method_exists(LaunchLedgerStore::class, 'set_force_archive_reason'), 'LaunchLedgerStore::set_force_archive_reason exists');
LaunchLedgerStore::upsert('claude', 'conv-force', ['session_name' => 'ag-force', 'workdir' => '/w/force']);
$row = LaunchLedgerStore::read('claude', 'conv-force') ?? [];
assert_true(array_key_exists('force_archive_reason', $row) && $row['force_archive_reason'] === null, 'read(): a row never forced has force_archive_reason null');
assert_true(array_key_exists('force_archived_at', $row) && $row['force_archived_at'] === null, 'read(): and force_archived_at null');
assert_equal(true, $setForce('claude', 'conv-force', 'superseded by plan 12', 1_800_000_000), 'set_force_archive_reason: true for an existing row');
$row = LaunchLedgerStore::read('claude', 'conv-force') ?? [];
assert_equal('superseded by plan 12', $row['force_archive_reason'] ?? null, 'read(): the reason round-trips');
assert_equal(1_800_000_000, isset($row['force_archived_at']) ? (int)$row['force_archived_at'] : null, 'read(): the time round-trips');
$all = array_values(array_filter(LaunchLedgerStore::all(), static fn (array $r): bool => ($r['conversation_id'] ?? null) === 'conv-force'));
assert_equal('superseded by plan 12', $all[0]['force_archive_reason'] ?? null, 'all(): carries the reason');
assert_equal(1_800_000_000, isset($all[0]['force_archived_at']) ? (int)$all[0]['force_archived_at'] : null, 'all(): carries the time');
assert_equal(false, $setForce('claude', 'conv-no-such-row', 'x', 1), 'set_force_archive_reason: false when the conversation has no row');
assert_equal(null, LaunchLedgerStore::read('claude', 'conv-no-such-row'), 'set_force_archive_reason: and creates no row');
$upsertThrew = false;
try {
    LaunchLedgerStore::upsert('claude', 'conv-force', ['force_archive_reason' => 'smuggled']);
} catch (InvalidArgumentException) {
    $upsertThrew = true;
}
assert_true($upsertThrew, 'upsert(): force_archive_reason is not an upsert field (never mirrored from a sidecar)');
SidecarStore::write_sidecar('ag-force', ['workdir' => '/w/force', 'spawned_at' => time(), 'agent_session_id' => 'conv-force', 'agent' => 'claude', 'runtime' => 'headless']);
assert_equal('superseded by plan 12', (LaunchLedgerStore::read('claude', 'conv-force') ?? [])['force_archive_reason'] ?? null, 'a sidecar write leaves the reason alone');

$listRows = LedgerService::list(['workdir' => '/w/force'])['rows'] ?? [];
$byConv = [];
foreach ($listRows as $r) {
    $byConv[$r['conversation_id'] ?? ''] = $r;
}
assert_equal('superseded by plan 12', $byConv['conv-force']['force_archive_reason'] ?? '<missing>', 'LedgerService::list rows carry force_archive_reason');
assert_true(array_key_exists('force_archived_at', $byConv['conv-force'] ?? []), 'LedgerService::list rows carry force_archived_at');
$shown = LedgerService::show(['target' => 'conv-force'])['row'] ?? [];
assert_equal('superseded by plan 12', $shown['force_archive_reason'] ?? '<missing>', 'LedgerService::show carries force_archive_reason');
assert_true(array_key_exists('force_archived_at', $shown), 'LedgerService::show carries force_archived_at');

test_exit();
