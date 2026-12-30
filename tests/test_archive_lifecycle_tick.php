<?php

declare(strict_types=1);

/**
 * Step 22 (archive lifecycle), Contract items C5 and C6, plus ArchiveLifecycle::enabled(). Written from the Contract
 * only, before the implementation.
 *
 * Intent per group:
 *  - C5 enqueue: SidecarStore::delete_sidecar with reason killed, reaped (idle) or session gone, and
 *    prune_orphaned_sidecars (session gone), queue one stall check per conversation in table lifecycle_stall_checks of
 *    the ledger db (agent, conversation_id, session_name, task_id, reason, queued_at, attempts) when the session has a
 *    task (sidecar task_id, else ledger task_id, else newest task event). Other reasons (runtime switch, spawn failed,
 *    quick prompt disposed, the default removed), no task or no conversation id queue nothing. An enqueue failure is
 *    logged and never fails the delete, except in debug, where it is rethrown.
 *  - C6 (a) finish flags: a finish-requested session that is pinned or not idle waits; an idle one is archived through
 *    the injected kill (no force, so the archive guard applies); a refused kill waits with its message. The 24 h limit
 *    applies only to a session not archived this tick (pinned, not idle, refused kill): its flag is cleared, dropped and
 *    logged; an idle session with an old flag is still killed (designer answer).
 *  - C6 (b) stall checks, at most 10 per tick, oldest first: unreadable task -> retry (attempts + 1, kept); queued over
 *    24 h AND would be retried -> deleted, dropped, logged (a readable old check is processed normally, designer
 *    answer); no or CLOSED parent -> no_plan; the gate finds an owner -> owned (lifecycle mark
 *    cleared, anyone else's kept); gate unreadable -> retry; no owner -> plan marked stalled (reason names the session,
 *    its end reason and the next step; says auto-continue is on when it is) -> stalled. All but retry delete the check.
 *  - enabled(): false only when ARCHIVE_LIFECYCLE_ENABLED is exactly '0'; push_trigger.php wires the pass.
 *
 * Assumptions (not fixed by the Contract):
 *  - tick deps keys: kill (request): array, the LaunchService::kill stand-in, called with ['target' => <name>] and no
 *    force_archive; clock (): int; log (line): void. All three are always passed here.
 *  - tick returns an array in which each handled session or check appears as an array with an `outcome` key and the
 *    session name or conversation id among its values (any nesting); the waiting entry of a refused kill carries the
 *    kill's message in a `message` value. Side effects (kill calls, flags, rows, marks) are asserted first.
 *  - A dropped item's log line names the session (finish flag) or the session or conversation (stall check).
 *  - A stall mark written by the tick has marked_by starting 'sessioneer archive lifecycle' (so a later owner clears it).
 *  - Re-queueing a conversation keeps one row (primary key pair); which values win is not asserted.
 * Isolation: tests/lib/archive_lifecycle.php.
 */

require_once __DIR__ . '/lib/archive_lifecycle.php';

al_env('archive-lifecycle-tick');

use HostAgent\Stores\PlanStallStore;
use HostAgent\Stores\SidecarStore;

const CHECK_COLUMNS = ['agent', 'attempts', 'conversation_id', 'queued_at', 'reason', 'session_name', 'task_id'];
const DAY = 86400;

/** @return list<array<string, mixed>>|null every queued stall check (oldest first), null when the table does not exist */
function checks(): ?array
{
    $pdo = al_ledger_pdo();
    $exists = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'lifecycle_stall_checks'")->fetchColumn();
    if ($exists === false) {
        return null;
    }

    return $pdo->query('SELECT * FROM lifecycle_stall_checks ORDER BY queued_at, conversation_id')->fetchAll(PDO::FETCH_ASSOC);
}

/** @return array<string, mixed>|null */
function check_row(string $conv): ?array
{
    foreach (checks() ?? [] as $row) {
        if (($row['conversation_id'] ?? null) === $conv) {
            return $row;
        }
    }

    return null;
}

function set_queued_at(string $conv, int $at): void
{
    if (checks() === null) {
        throw new RuntimeException('table lifecycle_stall_checks does not exist, so no stall check was queued');
    }
    al_ledger_pdo()->prepare('UPDATE lifecycle_stall_checks SET queued_at = ? WHERE conversation_id = ?')->execute([$at, $conv]);
}

/** A session with a task that was archived with $reason. @param array<string, mixed> $o al_seed options */
function archived(string $name, ?string $conv, array $o = ['task' => 902], string $reason = 'killed'): void
{
    al_seed($name, $conv, $o);
    SidecarStore::delete_sidecar($name, $reason);
}

/** Task 902 (CLOSED, parent 900 OPEN) and plan 900 (children 901 CLOSED, 902 CLOSED, 903 OPEN). @param array<int, mixed> $over */
function plan_docs(array $over = [], mixed $body = 'Plan 900'): void
{
    al_dibs(array_replace([
        902 => al_doc(902, 'CLOSED', ['id' => 900, 'state' => 'OPEN']),
        900 => al_doc(900, 'OPEN', null, [901 => 'CLOSED', 902 => 'CLOSED', 903 => 'OPEN'], [], $body),
    ], $over));
}

final class Rig
{
    /** @var list<array<string, mixed>> */
    public array $kills = [];
    /** @var list<string> */
    public array $logs = [];
    /** @var array<string, mixed> */
    public array $killReply = ['ok' => true];

    /** @return array<string, mixed> */
    public function deps(): array
    {
        return [
            'clock' => static fn (): int => time(),
            'kill' => function (array $request): array {
                $this->kills[] = $request;
                return $this->killReply + ['name' => $request['target'] ?? null];
            },
            'log' => function (string $line): void {
                $this->logs[] = $line;
            },
        ];
    }

    public function logged(string $needle): bool
    {
        foreach ($this->logs as $l) {
            if (str_contains($l, $needle)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    public function killed(): array
    {
        return array_map(static fn (array $r): string => (string)($r['target'] ?? '?'), $this->kills);
    }
}

function tick(Rig $rig): mixed
{
    return al_call(AL_LIFECYCLE, 'tick', [$rig->deps()]);
}

/** The first array (any depth) with an `outcome` key that has $needle among its values. */
function outcome_entry(mixed $result, string $needle): ?array
{
    if (!is_array($result)) {
        return null;
    }
    if (array_key_exists('outcome', $result) && in_array($needle, array_filter($result, 'is_string'), true)) {
        return $result;
    }
    foreach ($result as $value) {
        $found = outcome_entry($value, $needle);
        if ($found !== null) {
            return $found;
        }
    }

    return null;
}

function outcome_of(mixed $result, string ...$needles): mixed
{
    foreach ($needles as $needle) {
        $entry = outcome_entry($result, $needle);
        if ($entry !== null) {
            return $entry['outcome'];
        }
    }

    return '<no entry in ' . al_dump($result) . '>';
}

assert_true(class_exists(AL_LIFECYCLE), 'HostAgent\Lifecycle\ArchiveLifecycle exists');
assert_true(is_callable([AL_LIFECYCLE, 'tick']), 'ArchiveLifecycle::tick is a public static method');
assert_true(is_callable([AL_LIFECYCLE, 'enabled']), 'ArchiveLifecycle::enabled is a public static method');

// ---------------------------------------------------------------------------------------------------------------------
al_group('enabled() and the push_trigger wiring', static function (): void {
    if (!is_callable([AL_LIFECYCLE, 'enabled'])) {
        return;
    }
    foreach ([[false, true], ['1', true], ['', true], ['false', true], ['no', true], ['0', false]] as [$value, $expected]) {
        putenv($value === false ? 'ARCHIVE_LIFECYCLE_ENABLED' : "ARCHIVE_LIFECYCLE_ENABLED={$value}");
        assert_equal($expected, call_user_func([AL_LIFECYCLE, 'enabled']), 'ARCHIVE_LIFECYCLE_ENABLED=' . var_export($value, true) . ' -> ' . var_export($expected, true));
    }
    putenv('ARCHIVE_LIFECYCLE_ENABLED');
    $trigger = (string)file_get_contents(dirname(__DIR__) . '/host-agent/push_trigger.php');
    assert_contains('ArchiveLifecycle::enabled()', $trigger, 'push_trigger.php checks ArchiveLifecycle::enabled()');
    assert_contains('ArchiveLifecycle::tick(', $trigger, 'push_trigger.php runs ArchiveLifecycle::tick()');
});

// ---------------------------------------------------------------------------------------------------------------------
al_group('C5 enqueue on killed, reaped (idle) and session gone', static function (): void {
    al_fresh();
    $before = time();
    archived('cc-k', 'conv-k', ['task' => 902], 'killed');
    archived('cc-r', 'conv-r', ['task' => null, 'ledger_task' => 950], 'reaped (idle)');
    archived('cc-g', 'conv-g', ['task' => null, 'task_events' => [['777', time() - 50], ['778', time() - 10]]], 'session gone');
    archived('cc-p', 'conv-p', ['task' => 903, 'task_events' => [['111', time() - 5]]], 'killed');
    archived('cc-x', 'conv-x', ['task' => 904, 'agent' => 'codex'], 'killed');
    $after = time();
    $rows = checks();
    assert_true($rows !== null, 'table lifecycle_stall_checks exists in the ledger db');
    if ($rows === null) {
        return;
    }
    assert_equal(CHECK_COLUMNS, al_keys($rows[0] ?? null), 'columns are exactly agent, conversation_id, session_name, task_id, reason, queued_at, attempts');
    $k = check_row('conv-k');
    assert_equal(['claude', 'cc-k', 902, 'killed', 0], [$k['agent'] ?? null, $k['session_name'] ?? null, isset($k['task_id']) ? (int)$k['task_id'] : null, $k['reason'] ?? null, isset($k['attempts']) ? (int)$k['attempts'] : null], 'killed: agent, session, sidecar task, reason, attempts 0');
    $q = isset($k['queued_at']) ? (int)$k['queued_at'] : -1;
    assert_true($q >= $before && $q <= $after, 'queued_at is now');
    assert_equal(950, isset(check_row('conv-r')['task_id']) ? (int)check_row('conv-r')['task_id'] : null, 'reaped (idle): the ledger task_id');
    assert_equal('reaped (idle)', check_row('conv-r')['reason'] ?? null, 'reaped (idle): reason stored');
    assert_equal(778, isset(check_row('conv-g')['task_id']) ? (int)check_row('conv-g')['task_id'] : null, 'session gone: the newest task event');
    assert_equal('session gone', check_row('conv-g')['reason'] ?? null, 'session gone: reason stored');
    assert_equal(903, isset(check_row('conv-p')['task_id']) ? (int)check_row('conv-p')['task_id'] : null, 'the sidecar task wins over a newer task event');
    assert_equal('codex', check_row('conv-x')['agent'] ?? null, 'a Codex session is queued under agent codex');
    assert_equal(5, count($rows), 'one row per archived conversation');
});

al_group('C5 no enqueue for other reasons, no task or no conversation id', static function (): void {
    al_fresh();
    foreach (['runtime switch', 'spawn failed', 'quick prompt disposed', 'removed'] as $i => $reason) {
        archived("cc-o{$i}", "conv-o{$i}", ['task' => 902], $reason);
    }
    al_seed('cc-default', 'conv-default', ['task' => 902]);
    SidecarStore::delete_sidecar('cc-default');
    archived('cc-notask', 'conv-notask', ['task' => null], 'killed');
    archived('cc-noconv', null, ['task' => 902], 'killed');
    assert_equal([], checks() ?? [], 'nothing queued');
    assert_equal(null, SidecarStore::read_sidecar('cc-noconv'), 'the delete still happened');
});

al_group('C5 prune_orphaned_sidecars enqueues as session gone', static function (): void {
    al_fresh();
    al_seed('cc-tmux', 'conv-tmux', ['task' => 902, 'runtime' => 'tmux']);
    al_seed('cc-alive', 'conv-alive', ['task' => 903, 'runtime' => 'tmux']);
    al_seed('cc-headless', 'conv-headless', ['task' => 904, 'runtime' => 'headless']);
    SidecarStore::prune_orphaned_sidecars(['cc-alive']);
    assert_equal(null, SidecarStore::read_sidecar('cc-tmux'), 'fixture: the orphaned tmux sidecar was pruned');
    $row = check_row('conv-tmux');
    assert_equal(['cc-tmux', 'session gone', 902], [$row['session_name'] ?? null, $row['reason'] ?? null, isset($row['task_id']) ? (int)$row['task_id'] : null], 'the pruned session is queued with reason session gone');
    assert_equal(null, check_row('conv-alive'), 'a live session is not queued');
    assert_equal(null, check_row('conv-headless'), 'a headless session (not pruned) is not queued');
});

al_group('C5 one row per conversation', static function (): void {
    al_fresh();
    archived('cc-k', 'conv-k', ['task' => 902], 'killed');
    archived('cc-k', 'conv-k', ['task' => 902], 'session gone');
    assert_equal(1, count(checks() ?? []), 're-archiving the same conversation keeps one row');
});

al_group('C5 an enqueue failure never fails the delete', static function (): void {
    $sabotage = static function (): void {
        $pdo = al_ledger_pdo();
        $pdo->exec('CREATE TABLE IF NOT EXISTS lifecycle_stall_checks (agent TEXT NOT NULL, conversation_id TEXT NOT NULL, session_name TEXT, task_id INTEGER, reason TEXT, queued_at INTEGER, attempts INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (agent, conversation_id))');
        $pdo->exec("CREATE TRIGGER IF NOT EXISTS al_sabotage BEFORE INSERT ON lifecycle_stall_checks BEGIN SELECT RAISE(ABORT, 'sabotaged by the test'); END");
        $pdo->exec("CREATE TRIGGER IF NOT EXISTS al_sabotage_u BEFORE UPDATE ON lifecycle_stall_checks BEGIN SELECT RAISE(ABORT, 'sabotaged by the test'); END");
    };
    $log = al_root() . '/php-error.log';
    $previous = ini_get('error_log');

    al_fresh();
    al_seed('cc-k', 'conv-k', ['task' => 902]);
    $sabotage();
    @unlink($log);
    ini_set('error_log', $log);
    $threw = null;
    try {
        SidecarStore::delete_sidecar('cc-k', 'killed');
    } catch (Throwable $e) {
        $threw = get_class($e) . ': ' . $e->getMessage();
    }
    ini_set('error_log', (string)$previous);
    assert_equal(null, $threw, 'non-debug: delete_sidecar does not throw');
    assert_equal(null, SidecarStore::read_sidecar('cc-k'), 'non-debug: the sidecar is deleted');
    assert_true(trim((string)@file_get_contents($log)) !== '', 'non-debug: the failure is logged');
    assert_equal([], checks() ?? [], 'fixture: the sabotaged queue holds nothing');

    al_fresh();
    al_seed('cc-d', 'conv-d', ['task' => 902]);
    $sabotage();
    putenv('SESSIONEER_DEBUG=1');
    ini_set('error_log', $log);
    $threw = null;
    try {
        SidecarStore::delete_sidecar('cc-d', 'killed');
    } catch (Throwable $e) {
        $threw = $e;
    }
    ini_set('error_log', (string)$previous);
    putenv('SESSIONEER_DEBUG');
    assert_true($threw !== null, 'debug: the enqueue failure is rethrown');
});

// ---------------------------------------------------------------------------------------------------------------------
al_group('C6 (a) finish-requested sessions', static function (): void {
    al_fresh();
    $now = time();
    al_seed('cc-idle', 'conv-idle');
    al_seed('cc-work', 'conv-work', ['status' => 'working']);
    al_seed('cc-block', 'conv-block', ['status' => 'blocked']);
    al_seed('cc-pin', 'conv-pin');
    al_seed('cc-plain', 'conv-plain');
    SidecarStore::set_pinned('cc-pin', true);
    foreach (['cc-idle', 'cc-work', 'cc-block', 'cc-pin'] as $name) {
        al_request_finish($name, $now - 60);
    }
    $rig = new Rig();
    $result = tick($rig);
    assert_true(!isset($result['<missing>']) && !isset($result['<threw>']), 'tick runs (got ' . al_dump($result) . ')');
    assert_equal(['cc-idle'], $rig->killed(), 'only the idle flagged session is killed');
    assert_true(!array_key_exists('force_archive', $rig->kills[0] ?? []), 'the kill is not forced, so the archive guard applies');
    assert_equal('archived', outcome_of($result, 'cc-idle'), 'idle + kill ok: archived');
    foreach (['cc-work', 'cc-block', 'cc-pin'] as $name) {
        assert_equal('waiting', outcome_of($result, $name), "{$name}: waiting");
        assert_equal($now - 60, al_flag($name), "{$name}: the flag is kept");
    }
    assert_true(!in_array('cc-plain', $rig->killed(), true), 'an unflagged idle session is never killed');
});

al_group('C6 (a) a refused kill waits with its message', static function (): void {
    al_fresh();
    al_seed('cc-idle', 'conv-idle');
    al_request_finish('cc-idle', time() - 60);
    $rig = new Rig();
    $rig->killReply = ['ok' => false, 'needs_archive_confirm' => true, 'message' => 'Not archived: cc-idle has open work'];
    $result = tick($rig);
    assert_equal(['cc-idle'], $rig->killed(), 'the kill was tried');
    assert_equal('waiting', outcome_of($result, 'cc-idle'), 'refused: waiting');
    assert_contains('Not archived: cc-idle has open work', (string)al_field(outcome_entry($result, 'cc-idle'), 'message'), 'the waiting entry carries the refusal message');
    assert_true(is_int(al_flag('cc-idle')), 'the flag is kept for the next tick');
});

al_group('C6 (a) a flag older than 24 h is dropped', static function (): void {
    al_fresh();
    al_seed('cc-stuck', 'conv-stuck', ['status' => 'working']);
    al_seed('cc-young', 'conv-young', ['status' => 'working']);
    al_request_finish('cc-stuck', time() - DAY - 3600);
    al_request_finish('cc-young', time() - DAY + 3600);
    $rig = new Rig();
    $result = tick($rig);
    assert_equal(null, al_flag('cc-stuck'), 'the old flag is cleared');
    assert_equal('dropped', outcome_of($result, 'cc-stuck'), 'outcome dropped');
    assert_true($rig->logged('cc-stuck'), 'the drop is logged with the session name');
    assert_true(is_int(al_flag('cc-young')), 'a flag under 24 h is kept');
    assert_equal([], $rig->killed(), 'nothing killed');
});

al_group('C6 (a) the 24 h limit applies only to a session that could not be archived', static function (): void {
    al_fresh();
    al_seed('cc-old-idle', 'conv-old-idle');
    al_request_finish('cc-old-idle', time() - DAY - 3600);
    $rig = new Rig();
    $result = tick($rig);
    assert_equal(['cc-old-idle'], $rig->killed(), 'an idle session with a flag older than 24 h is still killed');
    assert_equal('archived', outcome_of($result, 'cc-old-idle'), 'kill ok: archived, not dropped');

    al_fresh();
    al_seed('cc-old-refused', 'conv-old-refused');
    al_request_finish('cc-old-refused', time() - DAY - 3600);
    $rig = new Rig();
    $rig->killReply = ['ok' => false, 'message' => 'Not archived: open work'];
    $result = tick($rig);
    assert_equal(['cc-old-refused'], $rig->killed(), 'the kill is tried first');
    assert_equal('dropped', outcome_of($result, 'cc-old-refused'), 'a refused kill with a flag older than 24 h: dropped');
    assert_equal(null, al_flag('cc-old-refused'), 'and the flag is cleared');
    assert_true($rig->logged('cc-old-refused'), 'and the drop is logged with the session name');

    al_fresh();
    al_seed('cc-old-pin', 'conv-old-pin');
    SidecarStore::set_pinned('cc-old-pin', true);
    al_request_finish('cc-old-pin', time() - DAY - 3600);
    $rig = new Rig();
    $result = tick($rig);
    assert_equal([], $rig->killed(), 'a pinned session is never killed');
    assert_equal('dropped', outcome_of($result, 'cc-old-pin'), 'pinned with a flag older than 24 h: dropped');
    assert_equal(null, al_flag('cc-old-pin'), 'and the flag is cleared');
});

// ---------------------------------------------------------------------------------------------------------------------
al_group('C6 (b) an unreadable task is retried', static function (): void {
    al_fresh();
    archived('cc-u', 'conv-u');
    al_dibs([]);
    $rig = new Rig();
    $result = tick($rig);
    assert_equal(1, (int)(check_row('conv-u')['attempts'] ?? -1), 'attempts + 1');
    assert_equal('retry', outcome_of($result, 'conv-u', 'cc-u'), 'outcome retry');
    tick($rig);
    assert_equal(2, (int)(check_row('conv-u')['attempts'] ?? -1), 'retried again on the next tick');
    al_dibs_off();
    tick($rig);
    assert_equal(3, (int)(check_row('conv-u')['attempts'] ?? -1), 'SESSIONEER_STEP_CMD unset is unreadable too');
    assert_equal([], al_marks(), 'no mark');
});

al_group('C6 (b) a check queued over 24 h is dropped', static function (): void {
    al_fresh();
    archived('cc-old', 'conv-old');
    set_queued_at('conv-old', time() - DAY - 600);
    al_dibs([]);
    $rig = new Rig();
    $result = tick($rig);
    assert_equal(null, check_row('conv-old'), 'the check is deleted');
    assert_equal('dropped', outcome_of($result, 'conv-old', 'cc-old'), 'outcome dropped');
    assert_true($rig->logged('cc-old') || $rig->logged('conv-old'), 'the drop is logged');
});

al_group('C6 (b) the 24 h limit applies only to a check that would be retried', static function (): void {
    al_fresh();
    archived('cc-old-ok', 'conv-old-ok');
    set_queued_at('conv-old-ok', time() - DAY - 600);
    plan_docs();
    $rig = new Rig();
    $result = tick($rig);
    assert_equal('stalled', outcome_of($result, 'conv-old-ok', 'cc-old-ok'), 'a readable check queued over 24 h is still processed: stalled');
    assert_true(al_mark(900) !== null, 'and the plan is marked');
    assert_equal(null, check_row('conv-old-ok'), 'and the check is deleted');

    al_fresh();
    archived('cc-old-np', 'conv-old-np');
    set_queued_at('conv-old-np', time() - DAY - 600);
    plan_docs([902 => al_doc(902, 'CLOSED')]);
    assert_equal('no_plan', outcome_of(tick(new Rig()), 'conv-old-np', 'cc-old-np'), 'a readable old check with no parent: no_plan');

    al_fresh();
    archived('cc-old-own', 'conv-old-own');
    al_seed('cc-owner', 'conv-owner', ['task' => 903]);
    set_queued_at('conv-old-own', time() - DAY - 600);
    plan_docs();
    assert_equal('owned', outcome_of(tick(new Rig()), 'conv-old-own', 'cc-old-own'), 'a readable old check with an owner: owned');

    al_fresh();
    archived('cc-old-gp', 'conv-old-gp');
    set_queued_at('conv-old-gp', time() - DAY - 600);
    plan_docs([900 => ['exit' => 2]]);
    $rig = new Rig();
    $result = tick($rig);
    assert_equal('dropped', outcome_of($result, 'conv-old-gp', 'cc-old-gp'), 'an old check whose plan cannot be read (would retry): dropped');
    assert_equal(null, check_row('conv-old-gp'), 'and deleted');
    assert_true($rig->logged('cc-old-gp') || $rig->logged('conv-old-gp'), 'and logged');
    assert_equal([], al_marks(), 'no mark');
});

al_group('C6 (b) no plan', static function (): void {
    al_fresh();
    archived('cc-np', 'conv-np');
    archived('cc-cp', 'conv-cp', ['task' => 905]);
    plan_docs([902 => al_doc(902, 'CLOSED'), 905 => al_doc(905, 'CLOSED', ['id' => 990, 'state' => 'CLOSED']), 990 => al_doc(990, 'CLOSED', null, [905 => 'CLOSED'])]);
    $rig = new Rig();
    $result = tick($rig);
    assert_equal('no_plan', outcome_of($result, 'conv-np', 'cc-np'), 'a task with no parent: no_plan');
    assert_equal('no_plan', outcome_of($result, 'conv-cp', 'cc-cp'), 'a task with a CLOSED parent: no_plan');
    assert_equal([], checks() ?? [], 'both checks are deleted');
    assert_equal([], al_marks(), 'no mark');
});

al_group('C6 (b) an owner: owned, lifecycle mark cleared', static function (): void {
    al_fresh();
    archived('cc-gone', 'conv-gone');
    al_seed('cc-owner', 'conv-owner', ['task' => 903]);
    PlanStallStore::mark(900, 'marked by an earlier finish', AL_MARKED_BY . ': cc-old', time() - 100);
    plan_docs();
    $rig = new Rig();
    $result = tick($rig);
    assert_equal('owned', outcome_of($result, 'conv-gone', 'cc-gone'), 'outcome owned');
    assert_equal(null, check_row('conv-gone'), 'the check is deleted');
    assert_equal(null, al_mark(900), 'the lifecycle mark is cleared');

    al_fresh();
    archived('cc-gone', 'conv-gone');
    al_seed('cc-owner', 'conv-owner', ['task' => 903]);
    PlanStallStore::mark(900, 'Andres parked it', 'andres', time() - 100);
    plan_docs();
    tick(new Rig());
    assert_equal([900, 'Andres parked it', 'andres'], al_mark(900), 'a mark by anyone else is kept');
    assert_equal(null, check_row('conv-gone'), 'and the check is deleted');
});

al_group('C6 (b) the gate cannot read the plan: retry', static function (): void {
    al_fresh();
    archived('cc-gp', 'conv-gp');
    plan_docs([900 => ['exit' => 2]]);
    $result = tick(new Rig());
    assert_equal('retry', outcome_of($result, 'conv-gp', 'cc-gp'), 'outcome retry');
    assert_equal(1, (int)(check_row('conv-gp')['attempts'] ?? -1), 'attempts + 1, the check is kept');
    assert_equal([], al_marks(), 'no mark');
});

al_group('C6 (b) no owner: the plan is marked stalled', static function (): void {
    al_fresh();
    archived('cc-gone', 'conv-gone', ['task' => 902], 'killed');
    plan_docs();
    $result = tick(new Rig());
    assert_equal('stalled', outcome_of($result, 'conv-gone', 'cc-gone'), 'outcome stalled');
    assert_equal(null, check_row('conv-gone'), 'the check is deleted');
    $mark = al_mark(900);
    assert_true($mark !== null, 'plan 900 is marked');
    if ($mark !== null) {
        foreach (['cc-gone', 'killed', '903'] as $needle) {
            assert_contains($needle, $mark[1], "the reason names {$needle}");
        }
        assert_true(str_starts_with((string)$mark[2], AL_MARKED_BY), "marked_by starts with '" . AL_MARKED_BY . "'");
    }

    al_fresh();
    archived('cc-auto', 'conv-auto', ['task' => 902], 'reaped (idle)');
    plan_docs([], "Plan 900\nAuto-continue: on");
    $result = tick(new Rig());
    assert_equal('stalled', outcome_of($result, 'conv-auto', 'cc-auto'), 'auto-continue on: still stalled (the tick marks, it does not refuse)');
    $mark = al_mark(900);
    assert_true($mark !== null && stripos($mark[1], 'auto-continue') !== false, 'the reason says auto-continue is on');
    assert_true($mark !== null && str_contains($mark[1], 'reaped (idle)'), 'and names the end reason reaped (idle)');
});

al_group('C6 (b) at most 10 checks per tick, oldest first', static function (): void {
    al_fresh();
    $base = time() - 5000;
    for ($i = 0; $i < 12; $i++) {
        archived(sprintf('cc-b%02d', $i), sprintf('conv-b%02d', $i));
        set_queued_at(sprintf('conv-b%02d', $i), $base + (11 - $i) * 10);
    }
    plan_docs();
    tick(new Rig());
    $left = [];
    foreach (checks() ?? [] as $row) {
        $left[$row['conversation_id']] = (int)$row['attempts'];
    }
    ksort($left);
    assert_equal(['conv-b00' => 0, 'conv-b01' => 0], $left, 'the 10 oldest checks were processed and deleted, the 2 newest were left untouched for the next tick');
});

al_group('C6 nothing to do', static function (): void {
    al_fresh();
    al_seed('cc-plain', 'conv-plain');
    $rig = new Rig();
    $result = tick($rig);
    assert_true(is_array($result) && !isset($result['<missing>']) && !isset($result['<threw>']), 'an empty tick returns an array without throwing');
    assert_equal([], $rig->killed(), 'nothing killed');
    assert_equal(null, al_flag('cc-plain'), 'no flag set');
});

// ---------------------------------------------------------------------------------------------------------------------
// Review addendum R2, R6, R8, R9.
//
// Intent:
//  - R2: before it kills, the tick re-verifies a flagged session in this order: the flag's conversation is not the
//    session's current one -> flag cleared, outcome withdrawn (no kill); pinned or not idle -> waiting; the claims
//    command says the conversation still holds claims (false) or cannot be read (null) -> waiting, no kill; only a
//    clear conversation is killed. The 24 h drop applies to every waiting outcome, never to a withdrawn one.
//  - R6: a stall check whose task is OPEN with an OPEN child gates that task as the plan (plan_id = the task id).
//  - R8: the stall loop stops once the Dibs reader has failed; unreached checks keep their attempts; the store lists
//    checks by attempts, queued_at, conversation_id so a permanently unreadable check cannot starve the others.
//  - R9: delete_sidecar removes the row before it queues the stall check, so a debug rethrow leaves no sidecar behind.
// Assumptions: a flag recorded with no conversation id is not exercised (al_request_finish records the session's own);
// the waiting message for held claims mentions 'claims', for unreadable claims mentions 'claims' and 'read'.
// ---------------------------------------------------------------------------------------------------------------------
al_group('R2 a flag for another conversation is withdrawn, never killed', static function (): void {
    al_fresh();
    $now = time();
    al_seed('cc-m', 'conv-new');
    al_request_finish('cc-m', $now - 60, 'conv-old');
    $rig = new Rig();
    $result = tick($rig);
    assert_equal([], $rig->killed(), 'an idle session whose flag names another conversation is not killed');
    assert_equal('withdrawn', outcome_of($result, 'cc-m'), 'outcome withdrawn');
    assert_equal(null, al_flag('cc-m'), 'the flag is cleared');
    assert_equal(null, al_key('cc-m', 'finish_conversation_id'), 'and so is the recorded conversation');

    al_fresh();
    al_seed('cc-m', 'conv-new');
    al_request_finish('cc-m', $now - DAY - 3600, 'conv-old');
    $result = tick(new Rig());
    assert_equal('withdrawn', outcome_of($result, 'cc-m'), 'a mismatch with a flag older than 24 h is withdrawn, not dropped');

    al_fresh();
    al_seed('cc-m', 'conv-new');
    SidecarStore::set_pinned('cc-m', true);
    al_request_finish('cc-m', $now - 60, 'conv-old');
    $rig = new Rig();
    assert_equal('withdrawn', outcome_of(tick($rig), 'cc-m'), 'a mismatch comes before the pinned check');
    assert_equal(null, al_flag('cc-m'), 'and clears the flag');

    al_fresh();
    al_seed('cc-m', 'conv-new');
    al_claims('[{"id":902}]');
    al_request_finish('cc-m', $now - 60, 'conv-old');
    $rig = new Rig();
    assert_equal('withdrawn', outcome_of(tick($rig), 'cc-m'), 'a mismatch comes before the claims check');
    assert_equal([], $rig->killed(), 'nothing killed');

    al_fresh();
    al_seed('cc-ok', 'conv-same');
    al_request_finish('cc-ok', $now - 60, 'conv-same');
    $rig = new Rig();
    assert_equal('archived', outcome_of(tick($rig), 'cc-ok'), 'a matching conversation is archived as before');
});

al_group('R2 claims are re-checked with the session conversation before the kill', static function (): void {
    al_fresh();
    $now = time();
    al_seed('cc-clear', 'conv-clear');
    al_request_finish('cc-clear', $now - 60);
    $rig = new Rig();
    $result = tick($rig);
    assert_equal(['conv-clear'], al_claims_log(), 'the claims command ran with the conversation id');
    assert_equal(['cc-clear'], $rig->killed(), 'no claims: killed');
    assert_equal('archived', outcome_of($result, 'cc-clear'), 'outcome archived');

    foreach ([['held', '[{"id":902}]', 0], ['object', '{"claims":[{"id":902}]}', 0]] as [$label, $stdout, $exit]) {
        al_fresh();
        al_seed('cc-held', 'conv-held');
        al_claims($stdout, $exit);
        al_request_finish('cc-held', $now - 60);
        $rig = new Rig();
        $result = tick($rig);
        assert_equal([], $rig->killed(), "claims {$label}: not killed");
        assert_equal('waiting', outcome_of($result, 'cc-held'), "claims {$label}: waiting");
        assert_true(stripos((string)al_field(outcome_entry($result, 'cc-held'), 'message'), 'claims') !== false, "claims {$label}: the message mentions Dibs claims");
        assert_true(is_int(al_flag('cc-held')), "claims {$label}: the flag is kept");
        assert_equal(['conv-held'], al_claims_log(), "claims {$label}: asked with the conversation id");
    }

    $unreadable = [
        'command fails' => static fn () => al_claims('[]', 1),
        'not JSON' => static fn () => al_claims('no claims here'),
        'command unset' => static fn () => al_claims_off(),
    ];
    $messages = [];
    foreach ($unreadable as $label => $setup) {
        al_fresh();
        al_seed('cc-unk', 'conv-unk');
        $setup();
        al_request_finish('cc-unk', $now - 60);
        $rig = new Rig();
        $result = tick($rig);
        assert_equal([], $rig->killed(), "claims {$label}: not killed");
        assert_equal('waiting', outcome_of($result, 'cc-unk'), "claims {$label}: waiting");
        $message = (string)al_field(outcome_entry($result, 'cc-unk'), 'message');
        assert_true(stripos($message, 'claims') !== false && stripos($message, 'read') !== false, "claims {$label}: the message says the claims could not be read (got '{$message}')");
        assert_true(is_int(al_flag('cc-unk')), "claims {$label}: the flag is kept");
        $messages[] = $message;
    }

    al_fresh();
    al_seed('cc-held', 'conv-held');
    al_claims('[{"id":902}]');
    al_request_finish('cc-held', $now - 60);
    $held = (string)al_field(outcome_entry(tick(new Rig()), 'cc-held'), 'message');
    assert_true($held !== '' && $held !== $messages[0], 'held and unreadable claims give different messages');
});

al_group('R2 pinned and not idle come before the claims check', static function (): void {
    al_fresh();
    $now = time();
    al_seed('cc-pin', 'conv-pin');
    SidecarStore::set_pinned('cc-pin', true);
    al_seed('cc-work', 'conv-work', ['status' => 'working']);
    al_claims('[{"id":902}]');
    al_request_finish('cc-pin', $now - 60);
    al_request_finish('cc-work', $now - 60);
    $rig = new Rig();
    $result = tick($rig);
    assert_equal([], $rig->killed(), 'nothing killed');
    assert_contains('pinned', (string)al_field(outcome_entry($result, 'cc-pin'), 'message'), 'a pinned session waits because it is pinned');
    assert_contains('not idle', (string)al_field(outcome_entry($result, 'cc-work'), 'message'), 'a working session waits because it is not idle');
});

al_group('R2 the 24 h drop applies to every waiting outcome', static function (): void {
    $now = time();
    foreach ([['claims held', static fn () => al_claims('[{"id":902}]')], ['claims unreadable', static fn () => al_claims('[]', 1)]] as [$label, $setup]) {
        al_fresh();
        al_seed('cc-old', 'conv-old');
        $setup();
        al_request_finish('cc-old', $now - DAY - 3600);
        $rig = new Rig();
        $result = tick($rig);
        assert_equal([], $rig->killed(), "{$label}: not killed");
        assert_equal('dropped', outcome_of($result, 'cc-old'), "{$label}: a flag older than 24 h is dropped");
        assert_equal(null, al_flag('cc-old'), "{$label}: and cleared");
        assert_true($rig->logged('cc-old'), "{$label}: and logged with the session name");

        al_fresh();
        al_seed('cc-young', 'conv-young');
        $setup();
        al_request_finish('cc-young', $now - DAY + 3600);
        assert_equal('waiting', outcome_of(tick(new Rig()), 'cc-young'), "{$label}: a flag under 24 h keeps waiting");
        assert_true(is_int(al_flag('cc-young')), "{$label}: and stays flagged");
    }
});

// ---------------------------------------------------------------------------------------------------------------------
al_group('R6 a stall check on an OPEN task with an OPEN child gates the task as the plan', static function (): void {
    $docs = static fn (string $body = 'Task 902'): array => [902 => al_doc(902, 'OPEN', null, [903 => 'OPEN', 904 => 'CLOSED'], [], $body)];

    al_fresh();
    archived('cc-gone', 'conv-gone', ['task' => 902]);
    al_dibs($docs());
    $result = tick(new Rig());
    assert_equal('stalled', outcome_of($result, 'conv-gone', 'cc-gone'), 'no owner: stalled');
    assert_equal(902, al_field(outcome_entry($result, 'cc-gone'), 'plan_id'), 'plan_id is the task id');
    $mark = al_mark(902);
    assert_true($mark !== null, 'the task is marked as the plan');
    if ($mark !== null) {
        assert_contains('903', $mark[1], 'the reason names the next step');
        assert_true(str_starts_with((string)$mark[2], AL_MARKED_BY), 'marked by the archive lifecycle');
    }
    assert_equal(null, check_row('conv-gone'), 'the check is deleted');

    al_fresh();
    archived('cc-gone', 'conv-gone', ['task' => 902]);
    al_seed('cc-owner', 'conv-owner', ['task' => 903]);
    PlanStallStore::mark(902, 'earlier', AL_MARKED_BY . ': cc-old', time() - 100);
    al_dibs($docs());
    assert_equal('owned', outcome_of(tick(new Rig()), 'conv-gone', 'cc-gone'), 'a session on the OPEN child owns it');
    assert_equal(null, al_mark(902), 'the lifecycle mark is cleared');

    al_fresh();
    archived('cc-gone', 'conv-gone', ['task' => 902]);
    al_dibs([902 => al_doc(902, 'OPEN', null, [904 => 'CLOSED'])]);
    assert_equal('no_plan', outcome_of(tick(new Rig()), 'conv-gone', 'cc-gone'), 'an OPEN task with only CLOSED children is not a plan: no_plan');

    al_fresh();
    archived('cc-gone', 'conv-gone', ['task' => 902]);
    al_dibs([902 => al_doc(902, 'CLOSED', null, [903 => 'OPEN'])]);
    assert_equal('no_plan', outcome_of(tick(new Rig()), 'conv-gone', 'cc-gone'), 'a CLOSED task is never the plan itself: no_plan');
});

// ---------------------------------------------------------------------------------------------------------------------
al_group('R8 the stall loop stops after the first Dibs failure', static function (): void {
    al_fresh();
    $base = time() - 5000;
    archived('cc-x', 'conv-x', ['task' => 902]);
    archived('cc-y', 'conv-y', ['task' => 950]);
    archived('cc-z', 'conv-z', ['task' => 902]);
    archived('cc-w', 'conv-w', ['task' => 902]);
    foreach (['conv-x', 'conv-y', 'conv-z', 'conv-w'] as $i => $conv) {
        set_queued_at($conv, $base + $i * 10);
    }
    plan_docs();
    $rig = new Rig();
    $result = tick($rig);
    assert_equal('stalled', outcome_of($result, 'conv-x', 'cc-x'), 'the check before the failure is processed');
    assert_equal(null, check_row('conv-x'), 'and deleted');
    assert_equal(1, (int)(check_row('conv-y')['attempts'] ?? -1), 'the failing check is retried once');
    assert_equal([0, 0], [(int)(check_row('conv-z')['attempts'] ?? -1), (int)(check_row('conv-w')['attempts'] ?? -1)], 'the unreached checks stay queued with attempts unchanged');
    assert_equal('<no entry', substr((string)outcome_of($result, 'conv-z', 'cc-z'), 0, 9), 'and report no outcome');

    // The next tick reaches the unread ones first (attempts order) and only then the failing one.
    $result = tick($rig);
    assert_equal(null, check_row('conv-z'), 'next tick: conv-z is processed');
    assert_equal(null, check_row('conv-w'), 'next tick: conv-w is processed');
    assert_equal(2, (int)(check_row('conv-y')['attempts'] ?? -1), 'next tick: the failing check is retried last, attempts 2');
});

al_group('R8 a plan the gate cannot read also stops the loop', static function (): void {
    al_fresh();
    $base = time() - 5000;
    archived('cc-p', 'conv-p', ['task' => 902]);
    archived('cc-q', 'conv-q', ['task' => 902]);
    set_queued_at('conv-p', $base);
    set_queued_at('conv-q', $base + 10);
    plan_docs([900 => ['exit' => 2]]);
    tick(new Rig());
    assert_equal([1, 0], [(int)(check_row('conv-p')['attempts'] ?? -1), (int)(check_row('conv-q')['attempts'] ?? -1)], 'the unreadable plan is retried once, the next check is not tried');
});

al_group('R8 LifecycleStallCheckStore::oldest orders by attempts, queued_at, conversation_id', static function (): void {
    al_fresh();
    $store = 'HostAgent\Stores\LifecycleStallCheckStore';
    foreach ([['conv-b', 100], ['conv-a', 100], ['conv-c', 50], ['conv-d', 10]] as [$conv, $at]) {
        $store::queue('claude', $conv, 'cc-' . $conv, 902, 'killed', $at);
    }
    $store::retry('claude', 'conv-d');
    $ids = static fn (int $limit): array => array_column($store::oldest($limit), 'conversation_id');
    assert_equal(['conv-c', 'conv-a', 'conv-b', 'conv-d'], $ids(10), 'attempts first (a retried check goes last), then queued_at, then conversation_id');
    assert_equal(['conv-c', 'conv-a'], $ids(2), 'the limit applies after that order');
});

// ---------------------------------------------------------------------------------------------------------------------
al_group('R9 delete_sidecar deletes the row before it queues the stall check', static function (): void {
    al_fresh();
    al_seed('cc-d', 'conv-d', ['task' => 902]);
    $pdo = al_ledger_pdo();
    $pdo->exec('CREATE TABLE IF NOT EXISTS lifecycle_stall_checks (agent TEXT NOT NULL, conversation_id TEXT NOT NULL, session_name TEXT, task_id INTEGER, reason TEXT, queued_at INTEGER, attempts INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (agent, conversation_id))');
    $pdo->exec("CREATE TRIGGER IF NOT EXISTS al_sabotage BEFORE INSERT ON lifecycle_stall_checks BEGIN SELECT RAISE(ABORT, 'sabotaged by the test'); END");
    $log = al_root() . '/php-error-r9.log';
    $previous = ini_get('error_log');
    ini_set('error_log', $log);
    putenv('SESSIONEER_DEBUG=1');
    $threw = null;
    try {
        SidecarStore::delete_sidecar('cc-d', 'killed');
    } catch (Throwable $e) {
        $threw = $e;
    }
    putenv('SESSIONEER_DEBUG');
    ini_set('error_log', (string)$previous);
    assert_true($threw !== null, 'debug: the queue failure is rethrown');
    assert_equal(null, SidecarStore::read_sidecar('cc-d'), 'but the sidecar row is already gone');
});

test_exit();
