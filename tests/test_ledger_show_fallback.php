<?php

declare(strict_types=1);

/**
 * The launch_show fallback to the launch ledger (ledger step 5): `sessioneer --show TARGET` on a session
 * whose sidecar is gone (killed, archived, pruned) answers from the ledger row instead of "No tracked
 * session found", through HostAgent\Launch\SessionControl::show() and through dispatch_action() (whose
 * launch_show wrapper must not overwrite the ledger's task_id and tags with a missing sidecar's).
 *
 * Covers, against an isolated sidecar dir, sessions db and ledger file:
 *  - a tracked live session is unchanged: no ledger keys, even though the ledger holds its row, and
 *    a conversation resumed after an archive is live again;
 *  - an archived conversation, found by conversation id and by its old session name: ok, name (the session
 *    name, else the conversation id), archived, status 'archived', agent, runtime, workdir, title,
 *    agent_session_id, task_id, tags, the ledger row, its events oldest first, an empty record, no history
 *    key even when history was asked for;
 *  - a row with no archive mark reports status 'unknown' and archived false; a row with no session
 *    name is named by its conversation id;
 *  - a target in neither the sidecars nor the ledger keeps the existing refusals, and the fallback writes
 *    nothing to the ledger.
 *
 * No tmux, no claude and no network: the stores and the host action dispatcher; no process is started.
 * The reads behind it are test_ledger_read_service.php; the CLI side is test_cli_ledger.php.
 */

require __DIR__ . '/lib/session_state.php';

$root = state_env('ledger-fallback');
putenv('LEDGER_SQLITE_FILE=' . $root . '/ledger.sqlite');
putenv('SESSIONEER_DEBUG');
mkdir($root . '/work', 0700, true);
require_once dirname(__DIR__) . '/host-agent/lib/Sessions.php';

use HostAgent\Launch\SessionControl;
use HostAgent\Stores\LaunchLedgerStore;
use HostAgent\Stores\SessionStatusStore;
use HostAgent\Stores\SidecarStore;

function attempt(callable $fn): array
{
    try {
        return $fn();
    } catch (Throwable $e) {
        return ['ok' => '<error>', 'message' => $e::class . ': ' . $e->getMessage()];
    }
}

/** The reply of both entry points for one request, so the dispatcher's wrapper is held to the same contract. @return array<string, array<string, mixed>> */
function replies(array $request): array
{
    return [
        'SessionControl::show' => attempt(static fn (): array => SessionControl::show($request)),
        'dispatch_action' => attempt(static fn (): array => dispatch_action(['action' => 'launch_show'] + $request)),
    ];
}

/** @return list<array{string, string}> */
function ev_pairs(array $reply): array
{
    return array_map(static fn (array $e): array => [(string)($e['kind'] ?? ''), (string)($e['value'] ?? '')], is_array($reply['ledger_events'] ?? null) ? $reply['ledger_events'] : []);
}

function ledger_total(): int
{
    return (int)(new PDO('sqlite:' . getenv('LEDGER_SQLITE_FILE')))->query('SELECT COUNT(*) FROM launch_ledger')->fetchColumn();
}

$sidecar = static fn (string $conversation, array $extra = []): array => $extra + ['workdir' => $root . '/work', 'spawned_at' => time(), 'agent_session_id' => $conversation, 'spawned_by_app' => true, 'agent' => 'claude', 'runtime' => 'headless', 'title' => null, 'profile' => null];

$live = 'claude-headless-1700000001';
$liveConv = 'aaaaaaaa-1111-4111-8111-aaaaaaaaaaaa';
SidecarStore::write_sidecar($live, $sidecar($liveConv, ['title' => 'Live one']));
SessionStatusStore::update_status($live, ['status' => 'idle']);
LaunchLedgerStore::record_event('claude', $liveConv, 'goal', 'a live conversation');

echo "A tracked live session is unchanged\n";
foreach ([$live, $liveConv] as $target) {
    foreach (replies(['target' => $target]) as $via => $reply) {
        assert_equal(true, $reply['ok'] ?? null, "{$via}: a live session is found (target {$target})");
        assert_equal($live, $reply['name'] ?? null, "{$via}: named by its session name");
        foreach (['ledger', 'ledger_events'] as $key) {
            assert_true(!array_key_exists($key, $reply), "{$via}: no {$key} key on a live session (target {$target})");
        }
        assert_true(is_array($reply['record'] ?? null) && array_key_exists('headline', $reply['record']), "{$via}: its record is still the session record");
    }
}

echo "An archived conversation answers from the ledger\n";
$gone = 'claude-headless-1700000002';
$goneConv = 'bbbbbbbb-2222-4222-8222-bbbbbbbbbbbb';
SidecarStore::write_sidecar($gone, $sidecar($goneConv, ['title' => 'Fallback title']));
SidecarStore::set_task_id($gone, 3036);
SidecarStore::set_tags($gone, ['t1', 't2']);
LaunchLedgerStore::record_event('claude', $goneConv, 'goal', 'Show it from the ledger', 2000);
LaunchLedgerStore::record_event('claude', $goneConv, 'now', 'writing the fallback', 2100);
LaunchLedgerStore::record_event('claude', $goneConv, 'state', 'All planned work is done.', 2200);
SidecarStore::delete_sidecar($gone, 'killed by user');
assert_equal(null, SidecarStore::read_sidecar($gone), 'precondition: the sidecar is gone');
$ledgerRow = LaunchLedgerStore::read('claude', $goneConv) ?? [];
$total = ledger_total();

foreach ([$goneConv => 'conversation id', $gone => 'old session name'] as $target => $how) {
    foreach (replies(['target' => $target]) as $via => $reply) {
        $what = "{$via} by {$how}";
        assert_equal(true, $reply['ok'] ?? null, "{$what}: ok");
        assert_equal($gone, $reply['name'] ?? null, "{$what}: named by the session name");
        assert_equal(true, $reply['archived'] ?? null, "{$what}: archived is true");
        assert_equal('archived', $reply['status'] ?? null, "{$what}: status is archived");
        assert_equal(['claude', 'headless', $root . '/work', 'Fallback title', $goneConv], [$reply['agent'] ?? null, $reply['runtime'] ?? null, $reply['workdir'] ?? null, $reply['title'] ?? null, $reply['agent_session_id'] ?? null], "{$what}: agent, runtime, workdir, title and conversation id come from the row");
        assert_equal(3036, $reply['task_id'] ?? null, "{$what}: task_id comes from the row");
        assert_equal(['t1', 't2'], $reply['tags'] ?? null, "{$what}: tags come from the row");
        assert_equal($ledgerRow, $reply['ledger'] ?? null, "{$what}: ledger is the whole row");
        assert_equal('killed by user', $reply['ledger']['end_reason'] ?? null, "{$what}: the row says why it ended");
        assert_equal([['goal', 'Show it from the ledger'], ['now', 'writing the fallback'], ['state', 'All planned work is done.']], ev_pairs($reply), "{$what}: ledger_events are the events, oldest first");
        assert_equal([], $reply['record'] ?? '<missing>', "{$what}: record is an empty list");
    }
}
foreach (replies(['target' => $goneConv, 'history' => 5]) as $via => $reply) {
    assert_equal(true, $reply['ok'] ?? null, "{$via} with history: ok");
    assert_true(!array_key_exists('history', $reply), "{$via} with history: no history key, there is no transcript to read");
}
assert_equal($total, ledger_total(), 'showing from the ledger adds no row');
assert_equal($ledgerRow, LaunchLedgerStore::read('claude', $goneConv), 'and changes none');

echo "A row with no archive mark or no session name\n";
LaunchLedgerStore::upsert('claude', 'cccccccc-3333-4333-8333-cccccccccccc', ['session_name' => 'claude-headless-1700000003', 'workdir' => '/w/unmarked', 'runtime' => 'headless', 'title' => 'Unmarked'], 3000);
foreach (['cccccccc-3333-4333-8333-cccccccccccc', 'claude-headless-1700000003'] as $target) {
    foreach (replies(['target' => $target]) as $via => $reply) {
        assert_equal([true, 'claude-headless-1700000003', false, 'unknown'], [$reply['ok'] ?? null, $reply['name'] ?? null, $reply['archived'] ?? null, $reply['status'] ?? null], "{$via}: a row with no archived_at is archived false, status unknown (target {$target})");
        assert_equal('/w/unmarked', $reply['workdir'] ?? null, "{$via}: its workdir (target {$target})");
        assert_equal([], $reply['tags'] ?? '<missing>', "{$via}: no tags is an empty list (target {$target})");
        assert_equal(true, array_key_exists('task_id', $reply) && $reply['task_id'] === null, "{$via}: no task is a null task_id (target {$target})");
        assert_equal([], $reply['ledger_events'] ?? '<missing>', "{$via}: no events is an empty list (target {$target})");
    }
}
LaunchLedgerStore::upsert('codex', 'dddddddd-4444-4444-8444-dddddddddddd', ['workdir' => '/w/nameless'], 3100);
foreach (replies(['target' => 'dddddddd-4444-4444-8444-dddddddddddd']) as $via => $reply) {
    assert_equal([true, 'dddddddd-4444-4444-8444-dddddddddddd', 'codex'], [$reply['ok'] ?? null, $reply['name'] ?? null, $reply['agent'] ?? null], "{$via}: a row with no session name is named by its conversation id");
}

echo "Resuming an archived conversation makes it live again\n";
SidecarStore::write_sidecar('claude-headless-1700000004', $sidecar($goneConv, ['title' => 'Resumed']));
SessionStatusStore::update_status('claude-headless-1700000004', ['status' => 'idle']);
foreach (replies(['target' => $goneConv]) as $via => $reply) {
    assert_equal([true, 'claude-headless-1700000004'], [$reply['ok'] ?? null, $reply['name'] ?? null], "{$via}: the tracked session answers, not the ledger");
    assert_true(!array_key_exists('ledger', $reply) && !array_key_exists('ledger_events', $reply), "{$via}: and carries no ledger keys");
}

echo "A target the ledger does not know\n";
foreach (replies(['target' => 'no-such-session']) as $via => $reply) {
    assert_equal([false, "No tracked session found for 'no-such-session'"], [$reply['ok'] ?? null, $reply['message'] ?? null], "{$via}: the existing refusal");
}
foreach (replies(['target' => '']) as $via => $reply) {
    assert_equal([false, 'Needs a session name or conversation id'], [$reply['ok'] ?? null, $reply['message'] ?? null], "{$via}: an empty target keeps its refusal");
}
foreach (replies([]) as $via => $reply) {
    assert_equal([false, 'Needs a session name or conversation id'], [$reply['ok'] ?? null, $reply['message'] ?? null], "{$via}: a missing target keeps its refusal");
}

echo "The MCP connector never reads the ledger\n";
$viaMcp = \HostAgent\Mcp\McpReadService::handle(['tool' => 'get_session', 'args' => ['target' => 'cccccccc-3333-4333-8333-cccccccccccc']]);
assert_equal([false, 'Session not found'], [$viaMcp['ok'] ?? null, $viaMcp['message'] ?? null], 'get_session refuses a conversation only the ledger knows, by id');
$viaMcp = \HostAgent\Mcp\McpReadService::handle(['tool' => 'get_session', 'args' => ['target' => 'claude-headless-1700000003']]);
assert_equal([false, 'Session not found'], [$viaMcp['ok'] ?? null, $viaMcp['message'] ?? null], 'and by its old session name');

test_exit();
