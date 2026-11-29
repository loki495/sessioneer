<?php

declare(strict_types=1);

/**
 * ParentNotifyService (host action child_report, report(), tick()) and ParentNotifyStore. Written from the Contract
 * only. Intent notes per group:
 *  - report(): refusals (unknown sender, bad kind) are ok:false; no launch parent is ok+queued:false; otherwise
 *    queued:true, one pending report per child and kind (newer replaces older), and nothing is sent by report();
 *  - pending blocked / turn_end: delivery and drop rules by the child's row status (working keeps, gone counts),
 *    24 h expiry, empty detail wording, Stop fired twice gives one notice with the latest detail;
 *  - turn end dedupe: a child->parent (or ->rotation chain) --send after the previous turn end (or spawned_at) makes
 *    the turn_end suppressed; an earlier send does not;
 *  - state diff: first sighting is silent; stopped (death while working, error idle), rotated, and the non-Claude
 *    only blocked/turn_end (Claude rows must not produce them from the diff);
 *  - parent resolution through successor_of (cap 10 hops, cycle safe), unknown final parent is dropped and logged;
 *  - delivery: working/blocked parent now; idle or dormant parent by quota key and quota_park; hold and release;
 *    failed send is retried; sender without sidecar dropped; message wording and joining.
 * Assumptions (not stated by the Contract): joined notices read "<prefix> <child> <phrase>; <child> <phrase>" in
 * report order then diff order; the previous turn end is the clock time of the child's last delivered turn_end;
 * a held notice's `kind` is the notice kind (blocked/turn_end/stopped/rotated); a drop reason for an unknown
 * parent contains the parent's name; the live (null deps) parent comes from the sidecar's spawned_by name.
 * Isolation: every scenario gets its own SQLite file under a temp dir; all dependencies are injected closures, no
 * tmux, no agent, no real HOME.
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/lib/assert.php';

set_time_limit(120);

$root = sys_get_temp_dir() . '/sessioneer-test-parent-notify-' . getmypid();
exec('rm -rf ' . escapeshellarg($root));
mkdir($root . '/cache', 0700, true);
foreach ([
    'HOME' => $root . '/home', 'SIDECAR_DIR' => $root . '/sidecars', 'SESSIONS_SQLITE_FILE' => $root . '/sessions-0.sqlite',
    'CACHE_DIR' => $root . '/cache', 'PUSH_SQLITE_FILE' => $root . '/push.sqlite', 'TMUX_SOCKET' => $root . '/tmux/socket',
    'OPENCODE_SERVE_URL' => 'http://127.0.0.1:1', 'OPENCODE_DB_PATH' => $root . '/no-opencode.db',
    'CLAUDE_HEADLESS_SOCKET' => $root . '/no-claude-manager.sock', 'CODEX_BRIDGE_SOCKET' => $root . '/no-codex-bridge.sock',
    'SOCKET_CLIENT_FAIL_FAST_IF_ABSENT' => '1', 'SESSION_LIST_CACHE_TTL_SECONDS' => '0', 'HEADLESS_SYNC_SECONDS' => '0',
    'SESSIONEER_AGENT_SOCKET' => '',
] as $key => $value) {
    putenv("{$key}={$value}");
}
foreach (['SESSIONEER_SELF', 'CODEX_THREAD_ID'] as $key) {
    putenv($key);
}
register_shutdown_function(static fn () => exec('rm -rf ' . escapeshellarg($root)));

require_once dirname(__DIR__) . '/host-agent/lib/Sessions.php';

use HostAgent\Services\Config;
use HostAgent\Services\ParentNotifyService;
use HostAgent\Stores\ParentNotifyStore;
use HostAgent\Stores\SidecarStore;

if (!str_starts_with(Config::sessions_sqlite_path(), $root . '/')) {
    fwrite(STDERR, "REFUSING TO RUN: sidecar database is not isolated\n");
    exit(1);
}

// Reading a field of a reply that failed to arrive is the failure already reported, not a second one.
set_error_handler(static fn (int $no, string $msg): bool => (bool)preg_match('/Undefined array key|offset on null|Undefined variable/', $msg));

assert_true(class_exists(ParentNotifyService::class), 'ParentNotifyService class exists');
assert_true(class_exists(ParentNotifyStore::class), 'ParentNotifyStore class exists');
if (!class_exists(ParentNotifyService::class) || !class_exists(ParentNotifyStore::class)) {
    test_exit();
}

const PN_PREFIX = 'Automatic notice from Sessioneer (not written by the child): ';
const PN_DAY = 86400;

/** Points the store at a brand new SQLite file: every scenario starts from empty state. */
function pn_fresh(): void
{
    static $n = 0;
    $n++;
    putenv('SESSIONS_SQLITE_FILE=' . dirname(Config::sessions_sqlite_path()) . "/sessions-{$n}.sqlite");
}

/** A fake world: mutable sidecars, parents, successors, quota and a recording send. */
final class PnWorld
{
    public int $now = 100000;
    /** @var array<string, array<string, mixed>> */
    public array $sidecars = [];
    /** @var array<string, string> */
    public array $parents = [];
    /** @var array<string, string> */
    public array $succ = [];
    /** @var array<string, ?array{session_pct:?int, week_pct:?int}> */
    public array $quota = [];
    public int $park = 90;
    /** @var list<array<string, mixed>> */
    public array $sends = [];
    /** @var list<string> */
    public array $logs = [];
    /** @var list<string> */
    public array $quotaKeys = [];
    public bool $sendOk = true;

    public function add(string $name, string $agent = 'claude', ?string $profile = null, ?string $parent = null, int $spawned = 1000): void
    {
        $this->sidecars[$name] = ['agent' => $agent, 'profile' => $profile, 'rotated_to' => null, 'spawned_at' => $spawned];
        if ($parent !== null) {
            $this->parents[$name] = $parent;
        }
    }

    /** @return array<string, mixed> */
    public function reportDeps(): array
    {
        return [
            'clock' => fn (): int => $this->now,
            'sidecar' => fn (string $n): ?array => $this->sidecars[$n] ?? null,
            'parent_of' => fn (string $c): ?string => $this->parents[$c] ?? null,
        ];
    }

    /** @return array<string, mixed> */
    public function deps(): array
    {
        return $this->reportDeps() + [
            'successor_of' => fn (string $n): ?string => $this->succ[$n] ?? null,
            'quota' => function (string $key): ?array {
                $this->quotaKeys[] = $key;

                return $this->quota[$key] ?? null;
            },
            'quota_park' => $this->park,
            'send' => function (array $request): array {
                if (!$this->sendOk) {
                    return ['ok' => false, 'message' => 'host down'];
                }
                $this->sends[] = $request;

                return ['ok' => true];
            },
            'log' => function (string $line): void {
                $this->logs[] = $line;
            },
        ];
    }

    /** @return array<string, mixed> */
    public function report(string $child, string $kind, string $detail = ''): array
    {
        return ParentNotifyService::report(['from' => $child, 'kind' => $kind, 'detail' => $detail], $this->reportDeps());
    }

    /** @param list<array<string, mixed>> $rows */
    public function tick(array $rows): array
    {
        return ParentNotifyService::tick($rows, $this->deps());
    }

    /** @return list<string> */
    public function messages(): array
    {
        return array_map(static fn (array $s): string => (string)$s['message'], $this->sends);
    }
}

/** The usual world: a claude parent and a claude child launched by it. */
function pn_world(string $childAgent = 'claude', string $parentAgent = 'claude', ?string $parentProfile = null): PnWorld
{
    pn_fresh();
    $w = new PnWorld();
    $w->add('cc-parent', $parentAgent, $parentProfile);
    $w->add('cc-child', $childAgent, null, 'cc-parent');

    return $w;
}

/**
 * A dashboard row with the real `last_message` shape. $text is one text block (string) or several (list of strings,
 * one text block each); $role is the message role.
 *
 * @param string|list<string>|null $text
 * @return array<string, mixed>
 */
function pn_row(string $name, string $status, string $agent = 'claude', ?string $reason = null, ?string $error = null, string|array|null $text = null, string $role = 'assistant'): array
{
    $last = null;
    if ($text !== null) {
        $blocks = [];
        foreach ((array)$text as $t) {
            $blocks[] = ['kind' => 'text', 'text' => $t];
        }
        $last = ['role' => $role, 'blocks' => $blocks];
    }

    return ['name' => $name, 'agent' => $agent, 'status' => $status, 'blocked_reason' => $reason, 'last_turn_error' => $error, 'last_message' => $last];
}

/** Rows for the standard pair. */
function pn_rows(string $child, string $parent = 'working', string $childAgent = 'claude', ?string $reason = null, ?string $error = null, string|array|null $text = null, string $parentAgent = 'claude', string $role = 'assistant'): array
{
    $rows = [];
    if ($parent !== 'gone') {
        $rows[] = pn_row('cc-parent', $parent, $parentAgent);
    }
    if ($child !== 'gone') {
        $rows[] = pn_row('cc-child', $child, $childAgent, $reason, $error, $text, $role);
    }

    return $rows;
}

function pn_msg(string $text): string
{
    return PN_PREFIX . $text;
}

/** @return list<string> keys of every outcome list, to pin the tick reply shape */
function pn_shape(array $res): array
{
    $keys = array_keys($res);
    sort($keys);

    return $keys;
}

// ---------------------------------------------------------------------------------------------------------------
// report(): refusals and queueing
// ---------------------------------------------------------------------------------------------------------------
$w = pn_world();
$r = $w->report('cc-ghost', 'turn_end', 'x');
assert_equal(false, $r['ok'] ?? null, 'report: a sender without a sidecar is refused');
assert_true(is_string($r['message'] ?? null) && $r['message'] !== '', 'report: the refusal carries a message');
$r = ParentNotifyService::report(['kind' => 'turn_end', 'detail' => 'x'], $w->reportDeps());
assert_equal(false, $r['ok'] ?? null, 'report: a request without `from` is refused');
$r = ParentNotifyService::report(['from' => '', 'kind' => 'turn_end', 'detail' => 'x'], $w->reportDeps());
assert_equal(false, $r['ok'] ?? null, 'report: an empty `from` is refused');
foreach (['done', '', 'BLOCKED', 'turn end', 'stopped', 'rotated'] as $badKind) {
    $r = $w->report('cc-child', $badKind, 'x');
    assert_equal(false, $r['ok'] ?? null, "report: kind '{$badKind}' is refused");
    assert_true(is_string($r['message'] ?? null) && $r['message'] !== '', "report: kind '{$badKind}' refusal carries a message");
}
$r = ParentNotifyService::report(['from' => 'cc-child', 'detail' => 'x'], $w->reportDeps());
assert_equal(false, $r['ok'] ?? null, 'report: a missing kind is refused');
assert_equal([], $w->sends, 'report: refusals send nothing');
// a refused report must leave nothing pending: the child is seen working, reports (refused), then idles
$w = pn_world();
$w->tick(pn_rows('working'));
$w->report('cc-ghost', 'turn_end', 'x');
$w->report('cc-child', 'done', 'x');
ParentNotifyService::report(['from' => '', 'kind' => 'turn_end', 'detail' => 'x'], $w->reportDeps());
$res = $w->tick(pn_rows('idle'));
assert_equal([[], [], [], []], [$w->sends, $res['delivered'], $res['dropped'], $res['suppressed']], 'report: refused reports leave nothing pending (a stored report would be delivered here)');
$w = pn_world();
$w->tick(pn_rows('working'));
$w->report('cc-child', 'turn_end', 'x');
$res = $w->tick(pn_rows('idle'));
assert_equal(1, count($res['delivered']), 'report: control, the same sequence with a valid report is delivered');

$w = pn_world();
$w->add('cc-loner');
$w->tick([pn_row('cc-loner', 'working'), pn_row('cc-parent', 'working')]);
assert_equal(['ok' => true, 'queued' => false], $w->report('cc-loner', 'turn_end', 'x'), 'report: a child with no launch parent is ok and not queued');
assert_equal(['ok' => true, 'queued' => false], $w->report('cc-loner', 'blocked', 'x'), 'report: a blocked report from a parentless session is not queued either');
$w->tick([pn_row('cc-loner', 'working'), pn_row('cc-parent', 'working')]);
$res = $w->tick([pn_row('cc-loner', 'idle'), pn_row('cc-parent', 'working')]);
assert_equal([[], [], [], []], [$w->sends, $res['delivered'], $res['dropped'], $res['suppressed']], 'report: a not-queued report never produces a notice (working, report, idle)');

$w = pn_world();
assert_equal(['ok' => true, 'queued' => true], $w->report('cc-child', 'blocked', 'Allow Bash?'), 'report: blocked with a parent is queued');
assert_equal(['ok' => true, 'queued' => true], $w->report('cc-child', 'turn_end', ''), 'report: turn_end with a parent is queued, empty detail allowed');
assert_equal([], $w->sends, 'report: nothing is sent during report()');
assert_equal([], $w->logs, 'report: nothing is logged for a normal report');

// report() through the host action with live dependencies
pn_fresh();
SidecarStore::write_sidecar('live-parent', ['workdir' => '/tmp', 'spawned_at' => time(), 'agent_session_id' => 'live-parent', 'spawned_by_app' => true, 'agent' => 'opencode', 'runtime' => 'headless']);
SidecarStore::write_sidecar('live-kid', ['workdir' => '/tmp', 'spawned_at' => time(), 'agent_session_id' => 'live-kid', 'spawned_by_app' => true, 'agent' => 'opencode', 'runtime' => 'headless',
    'spawned_by' => ['agent' => 'opencode', 'profile' => null, 'agent_session_id' => 'live-parent', 'name' => 'live-parent']]);
$r = dispatch_action(['action' => 'child_report', 'from' => 'live-kid', 'kind' => 'turn_end', 'detail' => 'done']);
assert_equal([true, true], [$r['ok'] ?? null, $r['queued'] ?? null], 'host action child_report: a launched child is queued (live dependencies)');
$r = dispatch_action(['action' => 'child_report', 'from' => 'live-parent', 'kind' => 'turn_end', 'detail' => 'done']);
assert_equal([true, false], [$r['ok'] ?? null, $r['queued'] ?? null], 'host action child_report: a session nobody launched is not queued');
$r = dispatch_action(['action' => 'child_report', 'from' => 'live-nobody', 'kind' => 'turn_end', 'detail' => 'done']);
assert_equal(false, $r['ok'] ?? null, 'host action child_report: an unknown session is refused');
$r = dispatch_action(['action' => 'child_report', 'from' => 'live-kid', 'kind' => 'wat', 'detail' => 'done']);
assert_equal(false, $r['ok'] ?? null, 'host action child_report: a bad kind is refused');

// ---------------------------------------------------------------------------------------------------------------
// tick(): reply shape
// ---------------------------------------------------------------------------------------------------------------
$w = pn_world();
$res = $w->tick(pn_rows('working'));
assert_equal(['delivered', 'dropped', 'held', 'suppressed'], pn_shape($res), 'tick: the reply has delivered, held, suppressed and dropped');
assert_equal([[], [], [], []], [$res['delivered'], $res['held'], $res['suppressed'], $res['dropped']], 'tick: an empty world reports empty lists');

// ---------------------------------------------------------------------------------------------------------------
// Pending blocked reports
// ---------------------------------------------------------------------------------------------------------------
$w = pn_world();
$w->report('cc-child', 'blocked', 'Allow Bash: rm -rf build?');
$res = $w->tick(pn_rows('blocked'));
$expect = pn_msg('cc-child is blocked on a prompt: Allow Bash: rm -rf build?');
assert_equal([['parent' => 'cc-parent', 'child' => 'cc-child', 'message' => $expect]], $res['delivered'], 'blocked: delivered when the child row is blocked');
assert_equal(1, count($w->sends), 'blocked: exactly one send');
assert_equal(['agent' => 'claude', 'target' => 'cc-parent', 'from' => 'cc-child', 'message' => $expect], $w->sends[0] ?? null, 'blocked: the send request has agent, target, from and message');
$w->tick(pn_rows('blocked'));
assert_equal(1, count($w->sends), 'blocked: a delivered report is not sent again on the next tick');

$w = pn_world();
$w->report('cc-child', 'blocked', 'Allow?');
$res = $w->tick(pn_rows('working'));
assert_equal([[], [], []], [$res['delivered'], $res['dropped'], $res['suppressed']], 'blocked: kept while the child is working (nothing delivered or dropped)');
assert_equal([], $w->sends, 'blocked: nothing sent while the child is working');
$res = $w->tick(pn_rows('blocked'));
assert_equal(1, count($res['delivered']), 'blocked: delivered on a later tick once the child row turns blocked');

$w = pn_world();
$w->report('cc-child', 'blocked', 'Allow?');
$res = $w->tick(pn_rows('idle'));
assert_equal([], $w->sends, 'blocked then answered before the tick: nothing sent');
assert_equal(1, count($res['dropped']), 'blocked then answered (child idle): the report is dropped');
assert_equal(['child' => 'cc-child', 'kind' => 'blocked'], array_intersect_key($res['dropped'][0] ?? [], ['child' => 1, 'kind' => 1]), 'blocked drop: names child and kind');
assert_true(is_string($res['dropped'][0]['reason'] ?? null), 'blocked drop: carries a reason string');
$w->tick(pn_rows('blocked'));
assert_equal([], $w->sends, 'blocked drop: a dropped report is gone, a later blocked row does not resurrect it');

$w = pn_world();
$w->report('cc-child', 'blocked', 'Allow?');
$res = $w->tick(pn_rows('gone'));
assert_equal(1, count($res['dropped']), 'blocked report of a gone child: dropped');
assert_equal([], $w->sends, 'blocked report of a gone child: nothing sent for the blocked report');

$w = pn_world();
$w->report('cc-child', 'blocked', 'first');
$w->now += 5;
$w->report('cc-child', 'blocked', 'second');
$w->tick(pn_rows('blocked'));
assert_equal([pn_msg('cc-child is blocked on a prompt: second')], $w->messages(), 'blocked fired twice: one notice with the latest detail');

// ---------------------------------------------------------------------------------------------------------------
// Pending turn_end reports
// ---------------------------------------------------------------------------------------------------------------
$status = 'Waiting on Andres: pick the branch.';
$w = pn_world();
$w->report('cc-child', 'turn_end', $status);
$res = $w->tick(pn_rows('idle'));
assert_equal([['parent' => 'cc-parent', 'child' => 'cc-child', 'message' => pn_msg("cc-child ended its turn: {$status}")]], $res['delivered'], 'turn_end: delivered when the child is idle');
assert_equal('cc-parent', $w->sends[0]['target'] ?? null, 'turn_end: sent to the launch parent');
assert_equal('cc-child', $w->sends[0]['from'] ?? null, 'turn_end: sent from the child');

foreach (['working', 'blocked'] as $busy) {
    $w = pn_world();
    $w->report('cc-child', 'turn_end', $status);
    $res = $w->tick(pn_rows($busy));
    assert_equal([[], [], []], [$res['delivered'], $res['dropped'], $res['suppressed']], "turn_end: kept while the child is {$busy}");
    assert_equal([], $w->sends, "turn_end: nothing sent while the child is {$busy}");
    $res = $w->tick(pn_rows('idle'));
    assert_equal(1, count($res['delivered']), "turn_end: delivered later once the child idles (after {$busy})");
}

$w = pn_world();
$w->report('cc-child', 'turn_end', $status);
$res = $w->tick(pn_rows('gone'));
assert_equal(1, count($res['delivered']), 'turn_end: delivered when the child row is gone');
assert_true(!in_array('stopped', array_map(static fn (string $m): string => str_contains($m, 'stopped') ? 'stopped' : 'x', $w->messages()), true), 'turn_end: a pending turn_end replaces the stopped notice for a vanished child');

$w = pn_world();
$w->report('cc-child', 'turn_end', '');
$w->tick(pn_rows('idle'));
assert_equal([pn_msg('cc-child ended its turn: no status line')], $w->messages(), 'turn_end: an empty detail reads `no status line`');

$w = pn_world();
$w->report('cc-child', 'turn_end', 'Waiting on Andres: old');
$w->now += 10;
$w->report('cc-child', 'turn_end', 'All planned work is done.');
$w->tick(pn_rows('idle'));
assert_equal([pn_msg('cc-child ended its turn: All planned work is done.')], $w->messages(), 'Stop fired twice in a turn: one notice with the latest detail');

// 24 hour expiry
$w = pn_world();
$w->report('cc-child', 'turn_end', $status);
$w->now += PN_DAY + 1;
$res = $w->tick(pn_rows('idle'));
assert_equal([], $w->sends, 'expiry: a report older than 24 h is not sent');
assert_equal([[], 1], [$res['delivered'], count($res['dropped'])], 'expiry: it is listed as dropped');
$w = pn_world();
$w->report('cc-child', 'blocked', 'Allow?');
$w->now += PN_DAY + 1;
$res = $w->tick(pn_rows('blocked'));
assert_equal([[], 1], [$res['delivered'], count($res['dropped'])], 'expiry: an old blocked report is dropped even if the child is blocked');
$w = pn_world();
$w->report('cc-child', 'turn_end', $status);
$w->now += 3600;
$res = $w->tick(pn_rows('idle'));
assert_equal(1, count($res['delivered']), 'expiry: a one hour old report is still delivered');

// ---------------------------------------------------------------------------------------------------------------
// Turn end dedupe against --send messages
// ---------------------------------------------------------------------------------------------------------------
$w = pn_world();
$w->report('cc-child', 'turn_end', $status);
ParentNotifyStore::record_send('cc-child', 'cc-parent', $w->now - 50);
$res = $w->tick(pn_rows('idle'));
assert_equal([], $w->sends, 'dedupe: a child->parent send after spawn suppresses the first turn_end');
assert_equal([['child' => 'cc-child', 'kind' => 'turn_end']], $res['suppressed'], 'dedupe: listed in suppressed');
assert_equal([], $res['delivered'], 'dedupe: not delivered');
$w->tick(pn_rows('idle'));
assert_equal([], $w->sends, 'dedupe: the suppressed report is removed, not retried');

$w = pn_world();
$w->sidecars['cc-child']['spawned_at'] = 5000;
$w->now = 6000;
$w->report('cc-child', 'turn_end', $status);
ParentNotifyStore::record_send('cc-child', 'cc-parent', 4000);
$res = $w->tick(pn_rows('idle'));
assert_equal([1, []], [count($res['delivered']), $res['suppressed']], 'dedupe: a send from before spawned_at does not suppress the first turn_end');

// previous turn end at 2000; a send at 2500 is after it, a send at 1500 is not
$w = pn_world();
$w->now = 2000;
$w->report('cc-child', 'turn_end', 'Waiting on Andres: one');
$w->tick(pn_rows('idle'));
assert_equal(1, count($w->sends), 'dedupe setup: the first turn end is delivered');
$w->now = 3000;
ParentNotifyStore::record_send('cc-child', 'cc-parent', 2500);
$w->report('cc-child', 'turn_end', 'Waiting on Andres: two');
$res = $w->tick(pn_rows('idle'));
assert_equal([1, 1], [count($w->sends), count($res['suppressed'])], 'dedupe: a send after the previous turn end suppresses the next turn_end');

$w = pn_world();
$w->now = 2000;
$w->report('cc-child', 'turn_end', 'Waiting on Andres: one');
$w->tick(pn_rows('idle'));
$w->now = 3000;
ParentNotifyStore::record_send('cc-child', 'cc-parent', 1500);
$w->report('cc-child', 'turn_end', 'Waiting on Andres: two');
$res = $w->tick(pn_rows('idle'));
assert_equal([2, []], [count($w->sends), $res['suppressed']], 'dedupe: a send from an earlier turn does not suppress the next turn_end');

$w = pn_world();
$w->report('cc-child', 'turn_end', $status);
ParentNotifyStore::record_send('cc-other', 'cc-parent', $w->now - 10);
ParentNotifyStore::record_send('cc-parent', 'cc-child', $w->now - 10);
ParentNotifyStore::record_send('cc-child', 'cc-elsewhere', $w->now - 10);
$res = $w->tick(pn_rows('idle'));
assert_equal([1, []], [count($w->sends), $res['suppressed']], 'dedupe: sends by other sessions, to the child, or to unrelated sessions do not suppress');

// rotation chain of the parent
foreach (['original parent' => 'cc-p1', 'first successor' => 'cc-p2', 'last successor' => 'cc-p3'] as $label => $target) {
    pn_fresh();
    $w = new PnWorld();
    $w->add('cc-p1');
    $w->add('cc-p2');
    $w->add('cc-p3');
    $w->add('cc-child', 'claude', null, 'cc-p1');
    $w->succ = ['cc-p1' => 'cc-p2', 'cc-p2' => 'cc-p3'];
    $w->report('cc-child', 'turn_end', $status);
    ParentNotifyStore::record_send('cc-child', $target, $w->now - 10);
    $res = $w->tick([pn_row('cc-p3', 'working'), pn_row('cc-child', 'idle')]);
    assert_equal([[], 1], [$w->sends, count($res['suppressed'])], "dedupe: a send to the {$label} of the rotation chain suppresses the turn_end");
}

// ---------------------------------------------------------------------------------------------------------------
// Turn end dedupe: boundaries and clock (item: strictly after the previous turn end / spawned_at)
// ---------------------------------------------------------------------------------------------------------------
foreach ([['exactly the previous turn end', 0], ['one second after the previous turn end', 1]] as [$label, $delta]) {
    $w = pn_world();
    $w->now = 2000;
    $w->report('cc-child', 'turn_end', 'Waiting on Andres: one');
    $w->tick(pn_rows('idle'));
    $w->now = 3000;
    ParentNotifyStore::record_send('cc-child', 'cc-parent', 2000 + $delta);
    $w->report('cc-child', 'turn_end', 'Waiting on Andres: two');
    $res = $w->tick(pn_rows('idle'));
    $suppressed = $delta === 1;
    assert_equal($suppressed ? [1, 1] : [2, 0], [count($w->sends), count($res['suppressed'])], "dedupe boundary: a send at {$label} " . ($suppressed ? 'suppresses' : 'does not suppress'));
}
foreach ([['exactly spawned_at', 0], ['one second after spawned_at', 1]] as [$label, $delta]) {
    $w = pn_world();
    $w->sidecars['cc-child']['spawned_at'] = 5000;
    $w->now = 6000;
    $w->report('cc-child', 'turn_end', $status);
    ParentNotifyStore::record_send('cc-child', 'cc-parent', 5000 + $delta);
    $res = $w->tick(pn_rows('idle'));
    $suppressed = $delta === 1;
    assert_equal($suppressed ? [0, 1] : [1, 0], [count($w->sends), count($res['suppressed'])], "dedupe boundary: with no previous turn end a send at {$label} " . ($suppressed ? 'suppresses' : 'does not suppress'));
}

// a suppressed turn end also sets last_turn_end_at to the tick clock
$w = pn_world();
$w->now = 3000;
ParentNotifyStore::record_send('cc-child', 'cc-parent', 2500);
$w->report('cc-child', 'turn_end', 'Waiting on Andres: one');
$res = $w->tick(pn_rows('idle'));
assert_equal([0, 1], [count($w->sends), count($res['suppressed'])], 'turn end clock setup: T1 is suppressed by a send after spawn');
$w->now = 4000;
$w->report('cc-child', 'turn_end', 'Waiting on Andres: two');
$res = $w->tick(pn_rows('idle'));
assert_equal([1, []], [count($w->sends), $res['suppressed']], 'turn end clock: after a suppressed T1, T2 with no send after T1 is delivered (the old send at 2500 is before T1)');
$w->now = 5000;
ParentNotifyStore::record_send('cc-child', 'cc-parent', 4500);
$w->report('cc-child', 'turn_end', 'Waiting on Andres: three');
$res = $w->tick(pn_rows('idle'));
assert_equal([1, 1], [count($w->sends), count($res['suppressed'])], 'turn end clock: a send between T2 and T3 suppresses T3');

// the tick's own notices never suppress anything
$w = pn_world();
$w->report('cc-child', 'blocked', 'Allow?');
$w->tick(pn_rows('blocked'));
assert_equal(1, count($w->sends), 'own notices setup: the blocked notice was delivered through the injected send');
$w->now += 10;
$w->report('cc-child', 'turn_end', $status);
$res = $w->tick(pn_rows('idle'));
assert_equal([2, []], [count($w->sends), $res['suppressed']], 'own notices: after the tick delivered a blocked notice the next turn_end is still delivered');
$w = pn_world();
$w->tick(pn_rows('working'));
$w->tick(pn_rows('gone'));
assert_equal(1, count($w->sends), 'own notices setup: the stopped notice was delivered');
$w->now += 10;
$w->report('cc-child', 'turn_end', $status);
$res = $w->tick(pn_rows('idle'));
assert_equal([2, []], [count($w->sends), $res['suppressed']], 'own notices: after a delivered stopped notice the next turn_end is still delivered');

// ---------------------------------------------------------------------------------------------------------------
// ParentNotifyService::note_send(): which --send results are recorded
// ---------------------------------------------------------------------------------------------------------------
/** Records a send through note_send, then reports a turn end and ticks; true when the turn end was suppressed. */
function pn_note_suppresses(array $request, array $result, ?int $at): bool
{
    $w = pn_world();
    ParentNotifyService::note_send($request, $result, $at);
    $w->report('cc-child', 'turn_end', 'Waiting on Andres: x');
    $res = $w->tick(pn_rows('idle'));

    return $w->sends === [] && count($res['suppressed']) === 1;
}
$okRequest = ['from' => 'cc-child', 'target' => 'cc-parent', 'message' => 'hello'];
$okResult = ['ok' => true, 'name' => 'cc-parent'];
assert_true(pn_note_suppresses($okRequest, $okResult, 99990), 'note_send: a successful send from the child to the parent is recorded and suppresses the next turn end');
assert_true(pn_note_suppresses(['from' => 'cc-child', 'target' => 'something-else'] , $okResult, 99990), 'note_send: the target is the result name, not the request target');
assert_true(!pn_note_suppresses($okRequest, ['ok' => false, 'name' => 'cc-parent'], 99990), 'note_send: a failed send (ok false) is not recorded');
assert_true(!pn_note_suppresses($okRequest, ['name' => 'cc-parent'], 99990), 'note_send: a result without ok is not recorded');
assert_true(!pn_note_suppresses($okRequest, ['ok' => 'true', 'name' => 'cc-parent'], 99990), 'note_send: ok must be exactly true');
assert_true(!pn_note_suppresses($okRequest, ['ok' => 1, 'name' => 'cc-parent'], 99990), 'note_send: ok 1 is not exactly true');
assert_true(!pn_note_suppresses($okRequest + ['as_user' => true], $okResult, 99990), 'note_send: a send as the user is not recorded');
assert_true(!pn_note_suppresses($okRequest + ['as_user' => 'andres'], $okResult, 99990), 'note_send: a non-empty as_user is not recorded');
assert_true(pn_note_suppresses($okRequest + ['as_user' => ''], $okResult, 99990), 'note_send: an empty as_user is still a session send');
assert_true(pn_note_suppresses($okRequest + ['as_user' => null], $okResult, 99990), 'note_send: a null as_user is still a session send');
assert_true(!pn_note_suppresses(['target' => 'cc-parent'], $okResult, 99990), 'note_send: a request without from is not recorded');
assert_true(!pn_note_suppresses(['from' => '', 'target' => 'cc-parent'], $okResult, 99990), 'note_send: an empty from is not recorded');
assert_true(!pn_note_suppresses($okRequest, ['ok' => true], 99990), 'note_send: a result without name is not recorded');
assert_true(!pn_note_suppresses($okRequest, ['ok' => true, 'name' => ''], 99990), 'note_send: an empty result name is not recorded');
assert_true(!pn_note_suppresses(['from' => 'cc-other', 'target' => 'cc-parent'], $okResult, 99990), 'note_send: the sender is the request from (another sender does not suppress this child)');
assert_true(!pn_note_suppresses($okRequest, ['ok' => true, 'name' => 'cc-elsewhere'], 99990), 'note_send: the target is the result name (a send to an unrelated session does not suppress)');
assert_true(!pn_note_suppresses($okRequest, $okResult, 500), 'note_send: the explicit time is used (a send from before spawn does not suppress)');
$w = pn_world();
ParentNotifyService::note_send($okRequest, $okResult);
$w->report('cc-child', 'turn_end', 'Waiting on Andres: x');
$res = $w->tick(pn_rows('idle'));
assert_equal([[], 1], [$w->sends, count($res['suppressed'])], 'note_send: with no time given it records time()');

// ---------------------------------------------------------------------------------------------------------------
// ParentNotifyService::enabled()
// ---------------------------------------------------------------------------------------------------------------
$prevEnabled = getenv('PARENT_NOTIFY_ENABLED');
putenv('PARENT_NOTIFY_ENABLED');
assert_equal(true, ParentNotifyService::enabled(), 'enabled: true when PARENT_NOTIFY_ENABLED is unset');
foreach (['' => 'empty', '1' => '1', 'yes' => 'yes', 'false' => 'false', ' 0' => 'space zero', '00' => '00', 'off' => 'off'] as $value => $label) {
    putenv('PARENT_NOTIFY_ENABLED=' . $value);
    assert_equal(true, ParentNotifyService::enabled(), "enabled: true when PARENT_NOTIFY_ENABLED is {$label} (anything except 0)");
}
putenv('PARENT_NOTIFY_ENABLED=0');
assert_equal(false, ParentNotifyService::enabled(), 'enabled: false when PARENT_NOTIFY_ENABLED is 0');
putenv($prevEnabled === false ? 'PARENT_NOTIFY_ENABLED' : 'PARENT_NOTIFY_ENABLED=' . $prevEnabled);

// ---------------------------------------------------------------------------------------------------------------
// SidecarStore::rotation_successor() and ParentNotifyService::live()
// ---------------------------------------------------------------------------------------------------------------
pn_fresh();
foreach (['rs-old', 'rs-new', 'rs-solo', 'rs-a', 'rs-b', 'rs-x', 'rs-c'] as $n) {
    SidecarStore::write_sidecar($n, ['workdir' => '/tmp', 'spawned_at' => time(), 'agent_session_id' => $n, 'spawned_by_app' => true, 'agent' => 'claude', 'runtime' => 'headless']);
}
SidecarStore::set_rotation('rs-new', 'rs-old', null);
assert_equal('rs-new', SidecarStore::rotation_successor('rs-old'), 'rotation_successor: returns the session whose rotated_from names the given one');
assert_equal(null, SidecarStore::rotation_successor('rs-new'), 'rotation_successor: null when nothing rotated from it');
assert_equal(null, SidecarStore::rotation_successor('rs-solo'), 'rotation_successor: null for a session that never rotated');
assert_equal(null, SidecarStore::rotation_successor('rs-unknown'), 'rotation_successor: null for an unknown session');
assert_equal(null, SidecarStore::rotation_successor(''), 'rotation_successor: null for an empty name');
assert_equal(null, SidecarStore::read_sidecar('rs-old')['rotated_to'] ?? null, 'rotation_successor: read-only, it does not set rotated_to on the original');

$deps = ParentNotifyService::live();
foreach (['clock', 'sidecar', 'parent_of', 'successor_of', 'quota', 'send', 'log'] as $key) {
    assert_true(is_callable($deps[$key] ?? null), "live: `{$key}` is a callable");
}
assert_true(is_int($deps['quota_park'] ?? null), 'live: `quota_park` is an int');
$successorOf = $deps['successor_of'] ?? null;
if (is_callable($successorOf)) {
    assert_equal('rs-new', $successorOf('rs-old'), 'live successor_of: falls back to rotation_successor when rotated_to is not set');
    SidecarStore::set_rotation('rs-a', null, 'rs-x');
    SidecarStore::set_rotation('rs-b', 'rs-a', null);
    assert_equal('rs-x', $successorOf('rs-a'), 'live successor_of: the sidecar rotated_to wins when set');
    assert_equal(null, $successorOf('rs-solo'), 'live successor_of: null when there is no successor');
}
if (is_callable($deps['clock'] ?? null)) {
    assert_true(abs($deps['clock']() - time()) <= 2, 'live clock: is the current time');
}

// ---------------------------------------------------------------------------------------------------------------
// State diff: first sighting is silent
// ---------------------------------------------------------------------------------------------------------------
$w = pn_world();
$res = $w->tick(pn_rows('working'));
assert_equal([], $w->sends, 'first sighting: a working child is silent');
$res = $w->tick(pn_rows('gone'));
assert_equal(1, count($w->sends), 'stopped: a child that was working and vanished is reported on the next tick');
assert_equal([pn_msg('cc-child stopped: session ended while working')], $w->messages(), 'stopped: detail is `session ended while working` when gone');
$w->tick(pn_rows('gone'));
assert_equal(1, count($w->sends), 'stopped: reported once, a still-gone child is silent');

$w = pn_world();
$w->tick(pn_rows('idle', 'working', 'claude', null, 'API Error: 500'));
assert_equal([], $w->sends, 'first sighting: an idle child with an error is silent');
$w->tick(pn_rows('idle', 'working', 'claude', null, 'API Error: 500'));
assert_equal([], $w->sends, 'first sighting: the same error on the next tick is still silent');
$w->tick(pn_rows('idle', 'working', 'claude', null, 'Different: 429'));
assert_equal([pn_msg('cc-child stopped: Different: 429')], $w->messages(), 'stopped: a different error while idle is reported');

$w = pn_world();
$w->tick(pn_rows('gone'));
assert_equal([], $w->sends, 'first sighting: a never seen child with no row is silent');

// stopped: blocked then gone, working then error-idle, idle then gone
$w = pn_world();
$w->tick(pn_rows('blocked'));
$w->tick(pn_rows('gone'));
assert_equal([pn_msg('cc-child stopped: session ended while working')], $w->messages(), 'stopped: a child that was blocked and vanished is reported');

$w = pn_world();
$w->tick(pn_rows('working'));
$w->tick(pn_rows('idle', 'working', 'claude', null, 'rate limit hit'));
assert_equal([pn_msg('cc-child stopped: rate limit hit')], $w->messages(), 'stopped: working then idle with an error uses the error as detail');
$w->tick(pn_rows('idle', 'working', 'claude', null, 'rate limit hit'));
assert_equal(1, count($w->sends), 'stopped: the same error next tick is not reported again');

$w = pn_world();
$w->tick(pn_rows('working'));
$w->tick(pn_rows('idle'));
$w->tick(pn_rows('gone'));
assert_equal([], $w->sends, 'stopped: an idle child that vanished is not a death while working');

$w = pn_world();
$w->tick(pn_rows('working'));
$w->tick(pn_rows('idle', 'working', 'claude', null, ''));
assert_equal([], $w->sends, 'stopped: an empty last_turn_error is no error');

// stopped is replaced by a pending turn_end
$w = pn_world();
$w->tick(pn_rows('working'));
$w->report('cc-child', 'turn_end', $status);
$w->tick(pn_rows('idle', 'working', 'claude', null, 'oops'));
assert_equal([pn_msg("cc-child ended its turn: {$status}")], $w->messages(), 'stopped: not raised while a pending turn_end exists (error idle)');
$w = pn_world();
$w->tick(pn_rows('working'));
$w->report('cc-child', 'turn_end', $status);
$w->tick(pn_rows('gone'));
assert_equal([pn_msg("cc-child ended its turn: {$status}")], $w->messages(), 'stopped: not raised while a pending turn_end exists (gone)');

// ---------------------------------------------------------------------------------------------------------------
// State diff: rotated
// ---------------------------------------------------------------------------------------------------------------
$w = pn_world();
$w->tick(pn_rows('working'));
$w->sidecars['cc-child']['rotated_to'] = 'cc-child-2';
$w->tick(pn_rows('working'));
assert_equal([pn_msg('cc-child rotated to cc-child-2')], $w->messages(), 'rotated: a new rotated_to is reported with the receiver name');
$w->tick(pn_rows('working'));
assert_equal(1, count($w->sends), 'rotated: an unchanged rotated_to is silent');
$w->sidecars['cc-child']['rotated_to'] = 'cc-child-3';
$w->tick(pn_rows('working'));
assert_equal(2, count($w->sends), 'rotated: a changed rotated_to is reported again');
assert_equal(pn_msg('cc-child rotated to cc-child-3'), $w->messages()[1] ?? null, 'rotated: the second notice names the new receiver');

$w = pn_world();
$w->sidecars['cc-child']['rotated_to'] = 'cc-child-2';
$w->tick(pn_rows('working'));
$w->tick(pn_rows('working'));
assert_equal([], $w->sends, 'rotated: a rotated_to already set at the first sighting is silent');

$w = pn_world();
$w->sidecars['cc-child']['rotated_to'] = '';
$w->tick(pn_rows('working'));
$w->sidecars['cc-child']['rotated_to'] = null;
$w->tick(pn_rows('working'));
assert_equal([], $w->sends, 'rotated: empty and null rotated_to are the same, nothing to report');

// ---------------------------------------------------------------------------------------------------------------
// State diff: Claude versus other agents
// ---------------------------------------------------------------------------------------------------------------
$w = pn_world('claude');
$w->tick(pn_rows('working'));
$w->tick(pn_rows('blocked', 'working', 'claude', 'Allow Bash?'));
$w->tick(pn_rows('working'));
$w->tick(pn_rows('idle', 'working', 'claude', null, null, "done\nWaiting on Andres: x"));
assert_equal([], $w->sends, 'claude rows: blocked and turn end are NOT produced by the diff alone (the hook reports them)');

foreach (['opencode', 'codex'] as $agent) {
    $w = pn_world($agent);
    $w->tick(pn_rows('working', 'working', $agent));
    $w->tick(pn_rows('blocked', 'working', $agent, 'Run command: ls?'));
    assert_equal([pn_msg('cc-child is blocked on a prompt: Run command: ls?')], $w->messages(), "{$agent}: blocked from the diff with the blocked_reason");
    $w->tick(pn_rows('blocked', 'working', $agent, 'Run command: ls?'));
    assert_equal(1, count($w->sends), "{$agent}: a still blocked row is not reported again");
    $w->tick(pn_rows('working', 'working', $agent));
    $w->tick(pn_rows('idle', 'working', $agent, null, null, "Finished the work.\nWaiting on Andres: choose a color."));
    assert_equal(pn_msg('cc-child ended its turn: Waiting on Andres: choose a color.'), $w->messages()[1] ?? null, "{$agent}: working to idle ends the turn with the status line from last_message");
    assert_equal(2, count($w->sends), "{$agent}: exactly two notices in all");
}

$w = pn_world('opencode');
$w->tick(pn_rows('working', 'working', 'opencode'));
$w->tick(pn_rows('idle', 'working', 'opencode', null, null, "Done.\n\n  Continue in this session: more tests.  \n\n"));
assert_equal([pn_msg('cc-child ended its turn: Continue in this session: more tests.')], $w->messages(), 'non-claude turn end: the status line is stripped and trailing blank lines are ignored');

$w = pn_world('opencode');
$w->tick(pn_rows('working', 'working', 'opencode'));
$w->tick(pn_rows('idle', 'working', 'opencode', null, null, "Waiting on Andres: first\nAll planned work is done.\nthanks"));
assert_equal([pn_msg('cc-child ended its turn: All planned work is done.')], $w->messages(), 'non-claude turn end: the LAST matching line among the last three non-empty lines wins');

$w = pn_world('opencode');
$w->tick(pn_rows('working', 'working', 'opencode'));
$w->tick(pn_rows('idle', 'working', 'opencode', null, null, "Safe to archive this session.\na\nb\nc"));
assert_equal([pn_msg('cc-child ended its turn: no status line')], $w->messages(), 'non-claude turn end: a status line outside the last three non-empty lines is ignored');

$w = pn_world('opencode');
$w->tick(pn_rows('working', 'working', 'opencode'));
$w->tick(pn_rows('idle', 'working', 'opencode', null, null, null));
assert_equal([pn_msg('cc-child ended its turn: no status line')], $w->messages(), 'non-claude turn end: no last_message gives `no status line`');

$w = pn_world('opencode');
$w->tick(pn_rows('working', 'working', 'opencode'));
$w->tick(pn_rows('idle', 'working', 'opencode', null, null, ['Waiting on Andres: pick one.', 'Closing remark.']));
assert_equal([pn_msg('cc-child ended its turn: Waiting on Andres: pick one.')], $w->messages(), 'non-claude turn end: the status line in an earlier text block is found (blocks are joined by a newline)');

$w = pn_world('opencode');
$w->tick(pn_rows('working', 'working', 'opencode'));
$w->tick(pn_rows('idle', 'working', 'opencode', null, null, 'Waiting on Andres: x', 'claude', 'user'));
assert_equal([pn_msg('cc-child ended its turn: no status line')], $w->messages(), 'non-claude turn end: a last_message whose role is not assistant gives `no status line`');

$w = pn_world('opencode');
$w->tick(pn_rows('working', 'working', 'opencode'));
$w->tick(pn_rows('idle', 'working', 'opencode', null, 'provider exploded', 'Waiting on Andres: x'));
assert_equal([pn_msg('cc-child stopped: provider exploded')], $w->messages(), 'non-claude: working to idle WITH an error is stopped, not a turn end');

$w = pn_world('opencode');
$w->tick(pn_rows('idle', 'working', 'opencode'));
$w->tick(pn_rows('idle', 'working', 'opencode'));
$w->tick(pn_rows('blocked', 'working', 'opencode', 'Q?'));
assert_equal(1, count($w->sends), 'non-claude: idle to blocked is still reported as blocked');
$w = pn_world('opencode');
$w->tick(pn_rows('blocked', 'working', 'opencode', 'Q?'));
assert_equal([], $w->sends, 'non-claude first sighting: a blocked row is silent');
$w = pn_world('opencode');
$w->tick(pn_rows('working', 'working', 'opencode'));
$w->tick(pn_rows('idle', 'working', 'opencode', null, null, 'Waiting on Andres: x'));
$w->tick(pn_rows('idle', 'working', 'opencode', null, null, 'Waiting on Andres: x'));
assert_equal(1, count($w->sends), 'non-claude: a child that stays idle does not repeat its turn end');

// ---------------------------------------------------------------------------------------------------------------
// Several notices, one send
// ---------------------------------------------------------------------------------------------------------------
$w = pn_world();
$w->tick(pn_rows('working'));
$w->report('cc-child', 'blocked', 'Allow?');
$w->now += 5;
$w->sidecars['cc-child']['rotated_to'] = 'cc-child-2';
$res = $w->tick(pn_rows('blocked'));
assert_equal(1, count($w->sends), 'joined: two notices for one child in one tick are one send');
assert_equal([pn_msg('cc-child is blocked on a prompt: Allow?; cc-child rotated to cc-child-2')], $w->messages(), 'joined: notices are joined by `; ` after the prefix, in order');
assert_equal(1, count($res['delivered']), 'joined: one delivered entry for the parent and child');

$w = pn_world();
$w->add('cc-child-b', 'claude', null, 'cc-parent');
$w->report('cc-child', 'turn_end', 'Waiting on Andres: a');
$w->report('cc-child-b', 'turn_end', 'Waiting on Andres: b');
$res = $w->tick([pn_row('cc-parent', 'working'), pn_row('cc-child', 'idle'), pn_row('cc-child-b', 'idle')]);
assert_equal(2, count($w->sends), 'two children of one parent: one send each');
$froms = array_map(static fn (array $s): string => (string)$s['from'], $w->sends);
sort($froms);
assert_equal(['cc-child', 'cc-child-b'], $froms, 'two children of one parent: each send is from its own child');
assert_equal(2, count($res['delivered']), 'two children of one parent: two delivered entries');

// ---------------------------------------------------------------------------------------------------------------
// Parent resolution
// ---------------------------------------------------------------------------------------------------------------
pn_fresh();
$w = new PnWorld();
$w->add('cc-p1', 'claude');
$w->add('cc-p2', 'codex');
$w->add('cc-child', 'claude', null, 'cc-p1');
$w->succ = ['cc-p1' => 'cc-p2'];
$w->report('cc-child', 'turn_end', $status);
$res = $w->tick([pn_row('cc-p2', 'working', 'codex'), pn_row('cc-child', 'idle')]);
assert_equal([['parent' => 'cc-p2', 'child' => 'cc-child', 'message' => pn_msg("cc-child ended its turn: {$status}")]], $res['delivered'], 'rotated parent: delivered to the successor, not the original parent');
assert_equal(['codex', 'cc-p2'], [$w->sends[0]['agent'] ?? null, $w->sends[0]['target'] ?? null], 'rotated parent: the send carries the successor\'s name and agent');

pn_fresh();
$w = new PnWorld();
$w->add('cc-p1');
$w->add('cc-child', 'claude', null, 'cc-p1');
$w->succ = ['cc-p1' => 'cc-ghost'];
$w->report('cc-child', 'turn_end', $status);
$res = $w->tick([pn_row('cc-child', 'idle')]);
assert_equal([], $w->sends, 'unknown successor: nothing is sent');
assert_equal(1, count($res['dropped']), 'unknown successor: the notice is dropped');
assert_true(str_contains((string)($res['dropped'][0]['reason'] ?? ''), 'cc-ghost') || str_contains((string)($res['dropped'][0]['reason'] ?? ''), 'cc-p1'), 'unknown successor: the drop reason mentions the parent');
$line = implode("\n", $w->logs);
assert_true($line !== '' && str_contains($line, 'cc-child') && (str_contains($line, 'cc-ghost') || str_contains($line, 'cc-p1')), 'unknown successor: a log line names the child and the parent');

pn_fresh();
$w = new PnWorld();
$w->add('cc-child', 'claude', null, 'cc-nowhere');
$w->report('cc-child', 'turn_end', $status);
$res = $w->tick([pn_row('cc-child', 'idle')]);
assert_equal([[], 1], [$w->sends, count($res['dropped'])], 'launch parent without sidecar: dropped, nothing sent');
assert_true(str_contains(implode("\n", $w->logs), 'cc-nowhere'), 'launch parent without sidecar: logged with the parent name');

// cycle and hop cap
pn_fresh();
$w = new PnWorld();
$w->add('cc-p1');
$w->add('cc-p2');
$w->add('cc-child', 'claude', null, 'cc-p1');
$w->succ = ['cc-p1' => 'cc-p2', 'cc-p2' => 'cc-p1'];
$w->report('cc-child', 'turn_end', $status);
$res = $w->tick([pn_row('cc-p1', 'working'), pn_row('cc-p2', 'working'), pn_row('cc-child', 'idle')]);
assert_equal(1, count($res['delivered']) + count($res['dropped']), 'cycle: the chain walk ends and the notice is either delivered or dropped, never looped');
if ($w->sends !== []) {
    assert_true(in_array($w->sends[0]['target'] ?? '', ['cc-p1', 'cc-p2'], true), 'cycle: a delivered notice goes to a member of the cycle');
}

pn_fresh();
$w = new PnWorld();
for ($i = 0; $i <= 12; $i++) {
    $w->add("cc-s{$i}");
}
$w->add('cc-child', 'claude', null, 'cc-s0');
for ($i = 0; $i < 12; $i++) {
    $w->succ["cc-s{$i}"] = 'cc-s' . ($i + 1);
}
$w->report('cc-child', 'turn_end', $status);
$rows = [pn_row('cc-child', 'idle')];
for ($i = 0; $i <= 12; $i++) {
    $rows[] = pn_row("cc-s{$i}", 'working');
}
$w->tick($rows);
assert_equal(['cc-s10'], array_map(static fn (array $s): string => (string)$s['target'], $w->sends), 'hop cap: at most 10 successor hops are followed (cc-s0 -> cc-s10)');

// child without sidecar any more
$w = pn_world();
$w->report('cc-child', 'turn_end', $status);
unset($w->sidecars['cc-child']);
$res = $w->tick(pn_rows('idle'));
assert_equal([[], 1], [$w->sends, count($res['dropped'])], 'sender without sidecar: dropped, nothing sent');
assert_true($w->logs !== [], 'sender without sidecar: a log line is written');

// ---------------------------------------------------------------------------------------------------------------
// Delivery: parent state and quota
// ---------------------------------------------------------------------------------------------------------------
foreach (['working', 'blocked'] as $ps) {
    $w = pn_world();
    $w->quota['claude/personal'] = ['session_pct' => 100, 'week_pct' => 100];
    $w->report('cc-child', 'turn_end', $status);
    $res = $w->tick(pn_rows('idle', $ps));
    assert_equal([1, []], [count($res['delivered']), $res['held']], "quota: a {$ps} parent is delivered to despite exhausted quota");
}

$w = pn_world();
$w->quota['claude/personal'] = ['session_pct' => 95, 'week_pct' => 10];
$w->report('cc-child', 'turn_end', $status);
$res = $w->tick(pn_rows('idle', 'idle'));
assert_equal([], $w->sends, 'quota: an idle parent over the session threshold is not woken');
assert_equal([['parent' => 'cc-parent', 'child' => 'cc-child', 'kind' => 'turn_end']], $res['held'], 'quota: the notice is held');
assert_equal([], $res['delivered'], 'quota: nothing delivered while held');
assert_true(in_array('claude/personal', $w->quotaKeys, true), 'quota: a claude parent without a profile is asked as claude/personal');
$w->tick(pn_rows('idle', 'idle'));
assert_equal([], $w->sends, 'quota: still held on the next tick while quota stays high');
$w->quota['claude/personal'] = ['session_pct' => 20, 'week_pct' => 10];
$res = $w->tick(pn_rows('idle', 'idle'));
assert_equal([1, []], [count($res['delivered']), $res['held']], 'quota: released and delivered once the quota drops below the threshold');
assert_equal([pn_msg("cc-child ended its turn: {$status}")], $w->messages(), 'quota: the released notice is the original one');

$w = pn_world();
$w->quota['claude/personal'] = ['session_pct' => 95, 'week_pct' => 10];
$w->report('cc-child', 'turn_end', $status);
$w->tick(pn_rows('idle', 'idle'));
$res = $w->tick(pn_rows('idle', 'working'));
assert_equal(1, count($res['delivered']), 'quota: a held notice is delivered as soon as the parent is working again');

$w = pn_world();
$w->quota['claude/personal'] = ['session_pct' => 10, 'week_pct' => 97];
$w->report('cc-child', 'turn_end', $status);
$res = $w->tick(pn_rows('idle', 'idle'));
assert_equal([1, 0], [count($res['held']), count($w->sends)], 'quota: the weekly percentage also holds');

$w = pn_world();
$w->quota['claude/personal'] = ['session_pct' => 90, 'week_pct' => 10];
$w->report('cc-child', 'turn_end', $status);
$res = $w->tick(pn_rows('idle', 'idle'));
assert_equal(1, count($res['held']), 'quota: a percentage equal to quota_park holds (>=)');
$w = pn_world();
$w->quota['claude/personal'] = ['session_pct' => 89, 'week_pct' => 89];
$w->report('cc-child', 'turn_end', $status);
$res = $w->tick(pn_rows('idle', 'idle'));
assert_equal(1, count($res['delivered']), 'quota: just below quota_park delivers');

$w = pn_world();
$w->quota['claude/personal'] = ['session_pct' => null, 'week_pct' => null];
$w->report('cc-child', 'turn_end', $status);
$res = $w->tick(pn_rows('idle', 'idle'));
assert_equal(1, count($res['delivered']), 'quota: unknown percentages deliver');
$w = pn_world();
$w->report('cc-child', 'turn_end', $status);
$res = $w->tick(pn_rows('idle', 'idle'));
assert_equal(1, count($res['delivered']), 'quota: a null quota answer delivers');
$w = pn_world();
$w->quota['claude/personal'] = ['session_pct' => 95, 'week_pct' => null];
$w->report('cc-child', 'turn_end', $status);
$res = $w->tick(pn_rows('idle', 'idle'));
assert_equal(1, count($res['held']), 'quota: one known high percentage is enough to hold');

$w = pn_world();
$w->park = 50;
$w->quota['claude/personal'] = ['session_pct' => 60, 'week_pct' => 0];
$w->report('cc-child', 'turn_end', $status);
$res = $w->tick(pn_rows('idle', 'idle'));
assert_equal(1, count($res['held']), 'quota: the threshold is the quota_park dependency');

// dormant parent (no row) and quota keys per agent
$w = pn_world();
$w->quota['claude/personal'] = ['session_pct' => 99, 'week_pct' => 0];
$w->report('cc-child', 'turn_end', $status);
$res = $w->tick(pn_rows('idle', 'gone'));
assert_equal([1, 0], [count($res['held']), count($w->sends)], 'quota: a dormant parent (no row) is treated like an idle one and held');

$w = pn_world();
$w->report('cc-child', 'turn_end', $status);
$res = $w->tick(pn_rows('idle', 'gone'));
assert_equal(1, count($res['delivered']), 'quota: a dormant parent with unknown quota is delivered to');

$w = pn_world('claude', 'claude', 'work');
$w->quota['claude/work'] = ['session_pct' => 99, 'week_pct' => 0];
$w->quota['claude/personal'] = ['session_pct' => 0, 'week_pct' => 0];
$w->report('cc-child', 'turn_end', $status);
$res = $w->tick(pn_rows('idle', 'idle'));
assert_equal([1, ['claude/work']], [count($res['held']), array_values(array_unique($w->quotaKeys))], 'quota key: a claude parent with a profile uses claude/<profile>');

$w = pn_world('claude', 'codex');
$w->quota['codex/default'] = ['session_pct' => 99, 'week_pct' => 0];
$w->report('cc-child', 'turn_end', $status);
$res = $w->tick(pn_rows('idle', 'idle', 'claude', null, null, null, 'codex'));
assert_equal([1, ['codex/default']], [count($res['held']), array_values(array_unique($w->quotaKeys))], 'quota key: a codex parent uses codex/default');

$w = pn_world('claude', 'opencode');
$w->quota['opencode'] = ['session_pct' => 99, 'week_pct' => 0];
$w->report('cc-child', 'turn_end', $status);
$res = $w->tick(pn_rows('idle', 'idle', 'claude', null, null, null, 'opencode'));
assert_equal([1, ['opencode']], [count($res['held']), array_values(array_unique($w->quotaKeys))], 'quota key: any other agent uses its agent id');

$w = pn_world('claude', 'opencode');
$w->report('cc-child', 'turn_end', $status);
$w->tick(pn_rows('idle', 'working', 'claude', null, null, null, 'opencode'));
assert_equal('opencode', $w->sends[0]['agent'] ?? null, 'send: the agent field is the parent sidecar\'s agent');

$w = pn_world();
unset($w->sidecars['cc-parent']['agent']);
$w->report('cc-child', 'turn_end', $status);
$w->tick(pn_rows('idle'));
assert_equal('claude', $w->sends[0]['agent'] ?? null, 'send: a parent sidecar without an agent defaults to claude');

// held notices from the diff keep their kind
$w = pn_world();
$w->quota['claude/personal'] = ['session_pct' => 99, 'week_pct' => 0];
$w->tick(pn_rows('working', 'idle'));
$res = $w->tick(pn_rows('gone', 'idle'));
assert_equal([['parent' => 'cc-parent', 'child' => 'cc-child', 'kind' => 'stopped']], $res['held'], 'quota: a stopped notice is held with kind stopped');
$w->quota['claude/personal'] = ['session_pct' => 1, 'week_pct' => 1];
$w->tick(pn_rows('gone', 'idle'));
assert_equal([pn_msg('cc-child stopped: session ended while working')], $w->messages(), 'quota: the held stopped notice is delivered after release');

// ---------------------------------------------------------------------------------------------------------------
// Failed sends
// ---------------------------------------------------------------------------------------------------------------
$w = pn_world();
$w->report('cc-child', 'turn_end', $status);
$w->sendOk = false;
$res = $w->tick(pn_rows('idle'));
assert_equal([[], 0], [$res['delivered'], count($w->sends)], 'failed send: nothing is reported as delivered');
assert_equal([], $res['dropped'], 'failed send: the notice is not dropped');
$w->sendOk = true;
$res = $w->tick(pn_rows('idle'));
assert_equal([pn_msg("cc-child ended its turn: {$status}")], $w->messages(), 'failed send: the same notice is sent on the next tick');
assert_equal(1, count($res['delivered']), 'failed send: delivered once the send works');
$w->tick(pn_rows('idle'));
assert_equal(1, count($w->sends), 'failed send: and not again after that');

$w = pn_world();
$w->tick(pn_rows('working'));
$w->sendOk = false;
$w->tick(pn_rows('gone'));
$w->sendOk = true;
$w->tick(pn_rows('gone'));
assert_equal([pn_msg('cc-child stopped: session ended while working')], $w->messages(), 'failed send: a diff-derived notice is retried too, even though the state moved on');

// ---------------------------------------------------------------------------------------------------------------
// Store: state persists between tick() calls and tracked children without rows are still seen
// ---------------------------------------------------------------------------------------------------------------
$w = pn_world();
$w->tick(pn_rows('working'));
$w->tick(pn_rows('working', 'gone'));
assert_equal([], $w->sends, 'store: a child whose parent row vanished while working is simply watched');
$w->tick(pn_rows('gone', 'working'));
assert_equal(1, count($w->sends), 'store: a tracked child with no row is seen as gone (stopped) on a later tick');

$w = pn_world();
$w->report('cc-child', 'turn_end', $status);
$res = $w->tick([pn_row('cc-parent', 'working')]);
assert_equal(1, count($res['delivered']), 'store: a child that only has a pending report is tracked even with no row at all');

// a fresh SQLite file is a fresh world
$w = pn_world();
$w->report('cc-child', 'turn_end', $status);
$w2 = pn_world();
$w2->tick(pn_rows('idle'));
assert_equal([], $w2->sends, 'isolation: a new SQLite file carries no reports from the old one');

// ---------------------------------------------------------------------------------------------------------------
// Amendment D: row-derived text is cleaned and cut, 24 h hold expiry, a failing child, a report racing the tick
// ---------------------------------------------------------------------------------------------------------------
$dirty = "e1\rE2\nE3\tE4\u{2028}E5\u{2029}E6" . str_repeat('z', 400);
$dirtyClean = "e1 E2 E3 E4 E5 E6" . str_repeat('z', 400);
$dirtyCut = mb_substr($dirtyClean, 0, 300);
assert_equal(300, mb_strlen($dirtyCut), 'D1 setup: the expected detail is 300 characters');

$w = pn_world();
$w->tick(pn_rows('working'));
$w->tick(pn_rows('idle', 'working', 'claude', null, $dirty));
assert_equal([pn_msg('cc-child stopped: ' . $dirtyCut)], $w->messages(), 'D1 stopped: last_turn_error control characters become spaces and the detail is cut to 300 characters');

$w = pn_world('opencode');
$w->tick(pn_rows('working', 'working', 'opencode'));
$w->tick(pn_rows('blocked', 'working', 'opencode', $dirty));
assert_equal([pn_msg('cc-child is blocked on a prompt: ' . $dirtyCut)], $w->messages(), 'D1 blocked (non-claude): blocked_reason is cleaned and cut to 300 characters');

$statusDirty = "Waiting on Andres: a\tb\u{2028}c\u{2029}d" . str_repeat('y', 400);
$statusClean = 'Waiting on Andres: a b c d' . str_repeat('y', 400);
$w = pn_world('codex');
$w->tick(pn_rows('working', 'working', 'codex'));
$w->tick(pn_rows('idle', 'working', 'codex', null, null, "Done.\n" . $statusDirty));
assert_equal([pn_msg('cc-child ended its turn: ' . mb_substr($statusClean, 0, 300))], $w->messages(), 'D1 turn end (non-claude): the status line is cleaned and cut to 300 characters');

$w = pn_world();
$w->tick(pn_rows('working'));
$w->sidecars['cc-child']['rotated_to'] = "cc-new\tx\u{2028}y\u{2029}z" . str_repeat('r', 400);
$w->tick(pn_rows('working'));
assert_equal([pn_msg('cc-child rotated to ' . mb_substr('cc-new x y z' . str_repeat('r', 400), 0, 300))], $w->messages(), 'D1 rotated: the rotated_to value is cleaned and cut to 300 characters');

foreach (['turn_end' => 'cc-child ended its turn: ', 'blocked' => 'cc-child is blocked on a prompt: '] as $kind => $wording) {
    $w = pn_world();
    $w->report('cc-child', $kind, $dirty);
    $w->tick(pn_rows($kind === 'blocked' ? 'blocked' : 'idle'));
    assert_equal([pn_msg($wording . $dirtyCut)], $w->messages(), "D1 report ({$kind}): a report detail with control characters is cleaned and cut to 300 characters");
}

// D2: a held notice expires after 24 hours
$w = pn_world();
$w->quota['claude/personal'] = ['session_pct' => 95, 'week_pct' => 10];
$w->report('cc-child', 'turn_end', $status);
$res = $w->tick(pn_rows('idle', 'idle'));
assert_equal(1, count($res['held']), 'D2 setup: the notice is held while the parent is over quota');
$w->now += PN_DAY + 60;
$res = $w->tick(pn_rows('idle', 'idle'));
assert_equal(1, count($res['dropped']), 'D2: a held notice older than 24 h is dropped');
assert_equal(['child' => 'cc-child', 'kind' => 'turn_end'], array_intersect_key($res['dropped'][0] ?? [], ['child' => 1, 'kind' => 1]), 'D2: the drop names child and kind');
assert_true(str_contains((string)($res['dropped'][0]['reason'] ?? ''), '24 hours'), 'D2: the drop reason mentions 24 hours');
assert_equal([[], []], [$res['held'], $res['delivered']], 'D2: the expired notice is no longer held or delivered');
$w->quota['claude/personal'] = ['session_pct' => 10, 'week_pct' => 10];
$w->tick(pn_rows('idle', 'idle'));
$w->tick(pn_rows('idle', 'working'));
assert_equal([], $w->sends, 'D2: an expired held notice is never sent once the quota frees');

$w = pn_world();
$w->quota['claude/personal'] = ['session_pct' => 95, 'week_pct' => 10];
$w->tick(pn_rows('working'));
$w->tick(pn_rows('gone', 'idle'));
$w->now += PN_DAY + 60;
$res = $w->tick(pn_rows('gone', 'idle'));
assert_equal([[], 1], [$w->sends, count($res['dropped'])], 'D2: a held stopped notice older than 24 h is dropped too');
$w->quota['claude/personal'] = ['session_pct' => 10, 'week_pct' => 10];
$w->tick(pn_rows('gone', 'idle'));
assert_equal([], $w->sends, 'D2: an expired held stopped notice is never sent');

$w = pn_world();
$w->quota['claude/personal'] = ['session_pct' => 95, 'week_pct' => 10];
$w->report('cc-child', 'turn_end', $status);
$w->tick(pn_rows('idle', 'idle'));
$w->now += PN_DAY - 60;
$res = $w->tick(pn_rows('idle', 'idle'));
assert_equal([1, []], [count($res['held']), $res['dropped']], 'D2: a held notice just under 24 h is still held');
$w->quota['claude/personal'] = ['session_pct' => 10, 'week_pct' => 10];
$w->tick(pn_rows('idle', 'idle'));
assert_equal([pn_msg("cc-child ended its turn: {$status}")], $w->messages(), 'D2: a held notice just under 24 h is delivered once the quota frees');

// D3: one child failing does not stop the others
pn_fresh();
$w = new PnWorld();
$w->add('cc-parent');
$w->add('cc-bad', 'claude', null, 'cc-parent');
$w->add('cc-child', 'claude', null, 'cc-parent');
$w->report('cc-bad', 'turn_end', 'bad one');
$w->report('cc-child', 'turn_end', 'good one');
$deps = $w->deps();
$deps['sidecar'] = function (string $n) use ($w): ?array {
    if ($n === 'cc-bad') {
        throw new RuntimeException('sidecar exploded for cc-bad');
    }

    return $w->sidecars[$n] ?? null;
};
$thrown = null;
$res = [];
try {
    $res = ParentNotifyService::tick([pn_row('cc-parent', 'working'), pn_row('cc-bad', 'idle'), pn_row('cc-child', 'idle')], $deps);
} catch (Throwable $e) {
    $thrown = $e->getMessage();
}
assert_equal(null, $thrown, 'D3: a child whose processing throws does not make tick() throw');
assert_equal([pn_msg('cc-child ended its turn: good one')], $w->messages(), 'D3: the other child in the same tick is still delivered');
assert_true(count($w->logs) >= 1 && str_contains(implode("\n", $w->logs), 'cc-bad'), 'D3: the failure is logged through `log` and names the child');

// D4: a newer report saved while the tick delivers survives
$w = pn_world();
$w->report('cc-child', 'turn_end', 'older report');
$deps = $w->deps();
$base = $deps['send'];
$racing = true;
$deps['send'] = function (array $request) use ($w, $base, &$racing): array {
    if ($racing) {
        $racing = false;
        $w->now += 10;
        $w->report('cc-child', 'turn_end', 'newer report');
    }

    return $base($request);
};
ParentNotifyService::tick(pn_rows('idle'), $deps);
assert_equal([pn_msg('cc-child ended its turn: older report')], $w->messages(), 'D4: the tick delivers the report it read');
$w->now += 10;
$w->tick(pn_rows('idle'));
assert_equal([pn_msg('cc-child ended its turn: older report'), pn_msg('cc-child ended its turn: newer report')], $w->messages(), 'D4: a newer report saved during delivery is not deleted with the older one and is delivered on a later tick');

echo "OK\n";
test_exit();
