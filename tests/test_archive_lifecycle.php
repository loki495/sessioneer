<?php

declare(strict_types=1);

/**
 * Step 22 (archive lifecycle), Contract items C3, C4, C7 and C9. Written from the Contract only, before the
 * implementation.
 *
 * Intent per group:
 *  - C7 store: SidecarStore gains finish_requested_at: set_finish_requested(name, ?int) sets and clears it,
 *    read_sidecar always carries the key (null by default), list_finish_requested() lists the flagged sessions.
 *  - C3 refusals, in contract order, each changing nothing (no stall mark, no parent report, no rename, no flag):
 *    unknown_session (before the claims command runs), claims_held / claims_unknown (before any Dibs read; unset,
 *    failing or non-JSON is unknown; the command gets the conversation id), dibs_unreadable (task or plan, 10 s cap per
 *    read), step_open (task OPEN with no fresh Handoff: comment, fresh = created at or after ledger first_seen_at, else
 *    sidecar spawned_at), successor_needed (no owner and Auto-continue on; names the next step).
 *  - C3 task resolution: sidecar task_id, else ledger task_id, else newest task event; none skips the task and plan
 *    checks.
 *  - C3 plan: the task's OPEN parent goes through NextOwnerGate with the finishing session excluded; no owner marks
 *    the plan stalled (reason names session, task and next step; marked_by 'sessioneer archive lifecycle: <name>'); an
 *    owner clears a lifecycle mark and keeps anyone else's; a CLOSED parent is not checked.
 *  - C3 outcomes: kept (title '[idle: waiting for next job] <title or name>', never doubled), reported (a launcher
 *    resolvable through spawned_by and its rotation chain gets a stored `done` report), archive_when_idle
 *    (finish_requested_at = now); keep with a launcher also files the report. Exact reply key sets.
 *  - C3 host action: dispatch action lifecycle_finish reaches finish().
 *  - C4 ParentNotifyService tick: a stored `done` report is delivered while the child is not working or blocked, as
 *    '<child> reports done: <detail>', and is never suppressed by an earlier send; report() still refuses kind done.
 *  - C9 integration: finish -> lifecycle mark -> AttentionService (sources injected, stalls from the real store)
 *    shows the plan stalled with stall_mark set.
 *
 * Assumptions (not fixed by the Contract):
 *  - finish() is called with null deps; the live defaults are isolated by the temp root, the fake step and claims
 *    commands and a missing AT_BIN (live wakes unreadable, which only adds a gate warning).
 *  - `from` may also be the session's conversation id (the CLI sends CODEX_THREAD_ID for Codex); the reply's session is
 *    the session name.
 *  - A refusal reply's `session` is the `from` value when it is a string.
 *  - "title" in the kept rename is the custom (dashboard) title, read back through SidecarStore::custom_titles(); with no
 *    custom title the session name is used.
 *  - "Resolvable" launcher = the end of the spawned_by + rotation chain has a sidecar; `parent` in the reply is that
 *    final session (the rotation receiver when the launcher rotated).
 *  - A refusal's message for successor_needed contains the next step id; the stall reason contains the session name,
 *    the task id and the next step id. The done report's detail is only asserted to be a string.
 *  - list_finish_requested() elements are names or rows with session_name/name; both are accepted.
 *  - finish_requested_at survives a write_sidecar rewrite (own column, like custom_title).
 * Isolation: tests/lib/archive_lifecycle.php.
 */

require_once __DIR__ . '/lib/archive_lifecycle.php';

al_env('archive-lifecycle');

use HostAgent\Attention\AttentionService;
use HostAgent\Services\ParentNotifyService;
use HostAgent\Stores\ParentNotifyStore;
use HostAgent\Stores\PlanStallStore;
use HostAgent\Stores\SessionStatusStore;
use HostAgent\Stores\SidecarStore;

const OK_KEYS = ['conversation_id', 'message', 'ok', 'outcome', 'owner', 'parent', 'plan_id', 'session', 'stalled', 'task_id'];
const REFUSAL_KEYS = ['message', 'ok', 'reason', 'session'];
const PN_PREFIX = 'Automatic notice from Sessioneer (not written by the child): ';

function fin(array $request): mixed
{
    return al_call(AL_LIFECYCLE, 'finish', [$request]);
}

/**
 * The default world: session cc-fin (conv-fin, sidecar task 902, idle, seen 1 h ago); task 902 CLOSED under plan 900
 * (OPEN, children 901 CLOSED, 902 CLOSED, 903 OPEN). Options: task_state, task_comments, parent_state, children, body,
 * seed (extra al_seed options for cc-fin), docs (extra Dibs docs, replacing by id).
 *
 * @param array<string, mixed> $o
 */
function world(array $o = []): void
{
    al_fresh();
    if (isset($o['before'])) {
        ($o['before'])();
    }
    al_seed('cc-fin', 'conv-fin', ($o['seed'] ?? []) + ['task' => 902]);
    $docs = [
        902 => al_doc(902, $o['task_state'] ?? 'CLOSED', ['id' => 900, 'state' => $o['parent_state'] ?? 'OPEN'], [], $o['task_comments'] ?? []),
        900 => al_doc(900, $o['parent_state'] ?? 'OPEN', null, $o['children'] ?? [901 => 'CLOSED', 902 => 'CLOSED', 903 => 'OPEN'], [], $o['body'] ?? 'Plan 900'),
    ];
    al_dibs(array_replace($docs, $o['docs'] ?? []));
}

/** @return array<string, mixed> */
function snapshot(string $name = 'cc-fin'): array
{
    return ['marks' => al_marks(), 'reports' => al_reports($name), 'title' => al_title($name), 'flag' => al_flag($name),
        'flag_conversation' => al_key($name, 'finish_conversation_id'), 'kept' => al_key($name, 'kept_at')];
}

function refused(mixed $reply, string $reason, string $label, ?string $session = 'cc-fin'): void
{
    if (!is_array($reply) || ($reply['ok'] ?? null) !== false) {
        assert_true(false, "{$label}: refused with ok:false (got " . al_dump($reply) . ')');
        return;
    }
    assert_equal(REFUSAL_KEYS, al_keys($reply), "{$label}: refusal keys are exactly ok, session, reason, message");
    assert_equal($reason, $reply['reason'] ?? null, "{$label}: reason {$reason}");
    assert_true(is_string($reply['message'] ?? null) && trim($reply['message']) !== '', "{$label}: a non-empty message");
    if ($session !== null) {
        assert_equal($session, $reply['session'] ?? null, "{$label}: names the session");
    }
}

function succeeded(mixed $reply, string $label): bool
{
    if (!is_array($reply) || ($reply['ok'] ?? null) !== true) {
        assert_true(false, "{$label}: ok:true (got " . al_dump($reply) . ')');
        return false;
    }
    assert_equal(OK_KEYS, al_keys($reply), "{$label}: reply keys are exactly ok, session, conversation_id, task_id, plan_id, owner, stalled, outcome, parent, message");
    assert_true(is_string($reply['message']) && trim($reply['message']) !== '', "{$label}: a non-empty message");

    return true;
}

assert_true(class_exists(AL_LIFECYCLE), 'HostAgent\Lifecycle\ArchiveLifecycle exists');
assert_true(is_callable([AL_LIFECYCLE, 'finish']), 'ArchiveLifecycle::finish is a public static method');

// ---------------------------------------------------------------------------------------------------------------------
al_group('C7 SidecarStore finish_requested_at', static function (): void {
    al_fresh();
    al_seed('cc-a', 'conv-a');
    al_seed('cc-b', 'conv-b');
    assert_equal(null, al_flag('cc-a'), 'read_sidecar carries finish_requested_at, null by default');
    foreach (['set_finish_requested', 'list_finish_requested'] as $m) {
        if (!is_callable([SidecarStore::class, $m])) {
            assert_true(false, "SidecarStore::{$m} is a public static method");
            return;
        }
    }
    $names = static fn (): array => (static function (array $list): array {
        $out = array_map(static fn ($e) => is_string($e) ? $e : (string)($e['session_name'] ?? $e['name'] ?? '?'), $list);
        sort($out);
        return $out;
    })(SidecarStore::list_finish_requested());
    assert_equal([], $names(), 'nothing is listed before a flag is set');
    SidecarStore::set_finish_requested('cc-a', 1700000000);
    assert_equal(1700000000, al_flag('cc-a'), 'set_finish_requested stores the time, read back as an int');
    assert_equal(null, al_flag('cc-b'), 'only that session is flagged');
    assert_equal(['cc-a'], $names(), 'list_finish_requested lists the flagged session');
    SidecarStore::set_finish_requested('cc-b', 1700000100);
    assert_equal(['cc-a', 'cc-b'], $names(), 'both flagged sessions are listed');
    SidecarStore::write_sidecar('cc-a', ['workdir' => '/w/cc-a', 'spawned_at' => time(), 'agent_session_id' => 'conv-a', 'agent' => 'claude', 'runtime' => 'headless']);
    assert_equal(1700000000, al_flag('cc-a'), 'a write_sidecar rewrite keeps the flag');
    SidecarStore::set_finish_requested('cc-a', null);
    assert_equal(null, al_flag('cc-a'), 'null clears the flag');
    assert_equal(['cc-b'], $names(), 'a cleared session is no longer listed');
    $threw = null;
    try {
        SidecarStore::set_finish_requested('cc-nope', 1);
    } catch (Throwable $e) {
        $threw = $e->getMessage();
    }
    assert_equal(null, $threw, 'flagging an unknown session does not throw');
    assert_equal(['cc-b'], $names(), 'and lists nothing new');
    SidecarStore::delete_sidecar('cc-b', 'removed');
    assert_equal([], $names(), 'a deleted sidecar is no longer listed');
});

// ---------------------------------------------------------------------------------------------------------------------
al_group('C3 unknown_session', static function (): void {
    world();
    al_seed('cc-noconv', null, ['task' => 902]);
    $cases = [
        'missing from' => [[], null],
        'empty from' => [['from' => ''], null],
        'non-string from' => [['from' => 123], null],
        'untracked name' => [['from' => 'cc-nope'], 'cc-nope'],
        'tracked but no conversation id' => [['from' => 'cc-noconv'], 'cc-noconv'],
    ];
    foreach ($cases as $label => [$request, $session]) {
        al_claims('[]');
        @unlink(al_root() . '/steps.log');
        $before = snapshot();
        $reply = fin($request + ['keep' => false]);
        refused($reply, 'unknown_session', $label, $session);
        assert_equal([], al_claims_log(), "{$label}: the claims command did not run");
        assert_equal([], al_reads(), "{$label}: Dibs was not read");
        assert_equal($before, snapshot(), "{$label}: nothing changed");
        assert_equal(null, al_flag('cc-noconv'), "{$label}: the session with no conversation id is not flagged");
    }
});

al_group('C3 from may be the conversation id', static function (): void {
    world();
    $reply = fin(['from' => 'conv-fin', 'keep' => false]);
    if (succeeded($reply, 'from = conversation id')) {
        assert_equal('cc-fin', $reply['session'], 'resolves to the session name');
        assert_equal('conv-fin', $reply['conversation_id'], 'conversation_id is the conversation');
    }
});

al_group('C3 claims', static function (): void {
    $cases = [
        'unset' => [static fn () => al_claims_off(), 'claims_unknown'],
        'command fails' => [static fn () => al_claims('[]', 1), 'claims_unknown'],
        'not JSON' => [static fn () => al_claims('no claims here'), 'claims_unknown'],
        'claims listed' => [static fn () => al_claims('[{"id":902,"agent":"claude"}]'), 'claims_held'],
        'claims object' => [static fn () => al_claims('{"claims":[{"id":902}]}'), 'claims_held'],
    ];
    foreach ($cases as $label => [$setup, $reason]) {
        world();
        $setup();
        @unlink(al_root() . '/steps.log');
        $before = snapshot();
        $reply = fin(['from' => 'cc-fin', 'keep' => true]);
        refused($reply, $reason, "claims {$label}");
        assert_equal([], al_reads(), "claims {$label}: Dibs was not read");
        assert_equal($before, snapshot(), "claims {$label}: nothing changed (no rename, mark, report or flag)");
    }

    world();
    al_claims('[]');
    $reply = fin(['from' => 'cc-fin', 'keep' => false]);
    succeeded($reply, 'claims []');
    assert_equal(['conv-fin'], al_claims_log(), 'the claims command ran once with the conversation id as its argument');
    world();
    al_claims('{"claims":[]}');
    succeeded(fin(['from' => 'cc-fin', 'keep' => false]), 'claims {"claims":[]} is clear');
});

al_group('C3 task resolution', static function (): void {
    world(['seed' => ['task' => 902, 'task_events' => [['777', time() - 10]]]]);
    $reply = fin(['from' => 'cc-fin', 'keep' => false]);
    if (succeeded($reply, 'sidecar task')) {
        assert_equal(902, $reply['task_id'], 'the sidecar task_id wins over a newer task event');
    }
    assert_true(!in_array('777', al_reads(), true), 'the task event id was not read');

    world(['seed' => ['task' => null, 'ledger_task' => 902]]);
    $reply = fin(['from' => 'cc-fin', 'keep' => false]);
    if (succeeded($reply, 'ledger task')) {
        assert_equal(902, $reply['task_id'], 'no sidecar task: the ledger task_id');
        assert_equal(900, $reply['plan_id'], 'and its parent is the plan');
    }

    world(['seed' => ['task' => null, 'task_events' => [['888', time() - 100], ['902', time() - 10], ['not a number', time() - 5]]]]);
    $reply = fin(['from' => 'cc-fin', 'keep' => false]);
    if (succeeded($reply, 'task event')) {
        assert_equal(902, $reply['task_id'], 'no sidecar or ledger task: the newest numeric task event');
    }

    world(['seed' => ['task' => null]]);
    $reply = fin(['from' => 'cc-fin', 'keep' => false]);
    if (succeeded($reply, 'no task')) {
        assert_equal([null, null, null, false], [$reply['task_id'], $reply['plan_id'], $reply['owner'], $reply['stalled']], 'no task: task_id, plan_id and owner null, not stalled');
        assert_equal('archive_when_idle', $reply['outcome'], 'and the session is flagged');
    }
    assert_equal([], al_reads(), 'no task: Dibs is not read');
    assert_equal([], al_marks(), 'no task: no mark');
});

al_group('C3 dibs_unreadable', static function (): void {
    $cases = [
        'task missing' => [902 => ['exit' => 2]],
        'task malformed' => [902 => ['raw' => '{"id":']],
        'plan missing' => [900 => ['exit' => 2]],
        'plan malformed' => [900 => ['raw' => 'nope']],
    ];
    foreach ($cases as $label => $docs) {
        world(['docs' => $docs, 'seed' => ['title' => 'Work']]);
        PlanStallStore::mark(900, 'earlier lifecycle mark', AL_MARKED_BY . ': cc-old', time() - 100);
        $before = snapshot();
        $reply = fin(['from' => 'cc-fin', 'keep' => true]);
        refused($reply, 'dibs_unreadable', $label);
        assert_equal($before, snapshot(), "{$label}: nothing changed");
    }

    world();
    al_dibs_off();
    refused(fin(['from' => 'cc-fin', 'keep' => false]), 'dibs_unreadable', 'SESSIONEER_STEP_CMD unset with a task');
    assert_equal(null, al_flag('cc-fin'), 'SESSIONEER_STEP_CMD unset: not flagged');

    world(['docs' => [902 => al_doc(902, 'CLOSED', ['id' => 900, 'state' => 'OPEN']) + ['sleep' => 12]]]);
    putenv('SESSIONEER_STEP_CMD_TIMEOUT_SECONDS=30');
    $started = microtime(true);
    $reply = fin(['from' => 'cc-fin', 'keep' => false]);
    $elapsed = microtime(true) - $started;
    putenv('SESSIONEER_STEP_CMD_TIMEOUT_SECONDS');
    refused($reply, 'dibs_unreadable', 'a task read slower than 10 s with a 30 s configured timeout');
    assert_true($elapsed < 11.5, sprintf('the read is cut off after about 10 s (took %.1f s)', $elapsed));
    assert_equal(null, al_flag('cc-fin'), 'slow read: not flagged');
});

al_group('C3 a comment Dibs has not synced yet has no date and counts as written now', static function (): void {
    $unsynced = ['author' => null, 'createdAt' => null] + al_comment(1, "Handoff:\nNEXT: Andres | start 903", 0);
    world(['task_state' => 'OPEN', 'task_comments' => [$unsynced]]);
    succeeded(fin(['from' => 'cc-fin', 'keep' => false]), 'an unsynced Handoff on the open task');
    world(['docs' => [900 => al_doc(900, 'OPEN', null, [902 => 'CLOSED', 903 => 'OPEN'], [$unsynced], 'Plan 900')]]);
    $reply = fin(['from' => 'cc-fin', 'keep' => false]);
    succeeded($reply, 'an unsynced Handoff on the plan');
    assert_equal(false, $reply['stalled'] ?? null, 'its NEXT line owns the plan');
    world(['task_state' => 'OPEN', 'task_comments' => [['createdAt' => 'not a date'] + $unsynced]]);
    refused(fin(['from' => 'cc-fin', 'keep' => false]), 'dibs_unreadable', 'a malformed date is still unreadable');
});

al_group('C3 step_open', static function (): void {
    $now = time();
    $first = $now - 3600;
    $cases = [
        'OPEN task, no comments' => [[], true],
        'OPEN task, Handoff older than first_seen_at' => [[al_comment(1, 'Handoff: earlier session', $first - 60)], true],
        'OPEN task, Handoff exactly at first_seen_at' => [[al_comment(1, 'Handoff: at start', $first)], false],
        'OPEN task, fresh Handoff' => [[al_comment(1, "Handoff: step done\nNEXT: 903", $now - 60)], false],
        'OPEN task, Handoff: not on the first non-blank line' => [[al_comment(1, "Note first\nHandoff: x", $now - 60)], true],
        'OPEN task, Handoff: after blank lines' => [[al_comment(1, "\n\nHandoff: after blanks", $now - 60)], false],
        'OPEN task, a fresh comment that is not a handoff' => [[al_comment(1, 'Progress: half done', $now - 60)], true],
        'OPEN task, old Handoff and a fresh note' => [[al_comment(1, 'Handoff: old', $first - 10), al_comment(2, 'Note: fresh', $now - 5)], true],
    ];
    foreach ($cases as $label => [$comments, $refuses]) {
        // spawned_at is pinned: its default is time() - 3600 read at seed time, one second later than $first when the clock ticks between.
        world(['task_state' => 'OPEN', 'task_comments' => $comments, 'seed' => ['first_seen' => $first, 'spawned_at' => $first]]);
        $before = snapshot();
        $reply = fin(['from' => 'cc-fin', 'keep' => false]);
        if ($refuses) {
            refused($reply, 'step_open', $label);
            assert_equal($before, snapshot(), "{$label}: nothing changed");
        } else {
            succeeded($reply, $label);
        }
    }

    world(['task_comments' => []]);
    succeeded(fin(['from' => 'cc-fin', 'keep' => false]), 'a CLOSED task needs no handoff');

    // No ledger row: freshness is measured from the sidecar's spawned_at.
    $spawned = $now - 100;
    world(['task_state' => 'OPEN', 'task_comments' => [al_comment(1, 'Handoff: before spawn', $now - 500)], 'seed' => ['spawned_at' => $spawned, 'no_ledger' => true]]);
    refused(fin(['from' => 'cc-fin', 'keep' => false]), 'step_open', 'no ledger row, Handoff older than spawned_at');
    world(['task_state' => 'OPEN', 'task_comments' => [al_comment(1, 'Handoff: after spawn', $now - 50)], 'seed' => ['spawned_at' => $spawned, 'no_ledger' => true]]);
    succeeded(fin(['from' => 'cc-fin', 'keep' => false]), 'no ledger row, Handoff after spawned_at');
});

// ---------------------------------------------------------------------------------------------------------------------
al_group('C3 plan: no owner marks the plan stalled', static function (): void {
    world();
    $reply = fin(['from' => 'cc-fin', 'keep' => false]);
    if (succeeded($reply, 'no owner')) {
        assert_equal([902, 900, null, true], [$reply['task_id'], $reply['plan_id'], $reply['owner'], $reply['stalled']], 'task 902, plan 900, no owner, stalled');
        assert_equal('cc-fin', $reply['session'], 'session is the finishing session');
        assert_equal('conv-fin', $reply['conversation_id'], 'conversation_id is its conversation');
    }
    $mark = al_mark(900);
    assert_true($mark !== null, 'plan 900 is marked');
    if ($mark !== null) {
        assert_equal(AL_MARKED_BY . ': cc-fin', $mark[2], "marked_by is 'sessioneer archive lifecycle: cc-fin'");
        foreach (['cc-fin', '902', '903'] as $needle) {
            assert_contains($needle, $mark[1], "the reason names {$needle}");
        }
    }
    assert_equal(1, count(al_marks()), 'only the plan is marked');

    // The finishing session is bound to an OPEN step itself; it is excluded, so it does not own the plan.
    world(['children' => [901 => 'CLOSED', 903 => 'OPEN'], 'task_state' => 'OPEN', 'seed' => ['task' => 903],
        'docs' => [903 => al_doc(903, 'OPEN', ['id' => 900, 'state' => 'OPEN'], [], [al_comment(1, 'Handoff: half way', time() - 30)])]]);
    $reply = fin(['from' => 'cc-fin', 'keep' => false]);
    if (succeeded($reply, 'bound to an OPEN step')) {
        assert_equal([null, true], [$reply['owner'], $reply['stalled']], 'its own binding is not an owner: stalled');
    }
});

al_group('C3 plan: no owner with Auto-continue on -> successor_needed', static function (): void {
    world(['body' => "Plan 900\nAuto-continue: on", 'seed' => ['title' => 'Work']]);
    PlanStallStore::mark(900, 'someone else', 'andres', time() - 100);
    $before = snapshot();
    $reply = fin(['from' => 'cc-fin', 'keep' => true]);
    refused($reply, 'successor_needed', 'auto-continue on');
    assert_contains('903', (string)al_field($reply, 'message'), 'the message names the next step');
    assert_equal($before, snapshot(), 'nothing changed: the existing mark stays, no title, no flag');
});

al_group('C3 plan: an owner clears a lifecycle mark and keeps any other', static function (): void {
    world(['before' => static fn () => al_seed('cc-owner', 'conv-owner', ['task' => 903])]);
    PlanStallStore::mark(900, 'stalled by an earlier finish', AL_MARKED_BY . ': cc-old', time() - 100);
    $reply = fin(['from' => 'cc-fin', 'keep' => false]);
    if (succeeded($reply, 'owner found')) {
        assert_equal(false, $reply['stalled'], 'not stalled');
        assert_equal('session', al_field($reply['owner'], 'kind'), 'owner kind session');
        assert_equal('cc-owner', al_field($reply['owner'], 'session_name'), 'owner is cc-owner');
        assert_equal(['kind', 'label', 'session_name'], al_keys($reply['owner']), 'owner keys are exactly kind, label, session_name');
    }
    assert_equal(null, al_mark(900), 'the lifecycle mark is cleared');

    world(['before' => static fn () => al_seed('cc-owner', 'conv-owner', ['task' => 903])]);
    PlanStallStore::mark(900, 'Andres parked this', 'andres', time() - 100);
    succeeded(fin(['from' => 'cc-fin', 'keep' => false]), 'owner found, foreign mark');
    assert_equal([900, 'Andres parked this', 'andres'], al_mark(900), 'a mark by anyone else is kept');

    world(['body' => "Plan 900\nNEXT: Andres | review and merge"]);
    $reply = fin(['from' => 'cc-fin', 'keep' => false]);
    if (succeeded($reply, 'Andres owns the next step')) {
        assert_equal('andres', al_field($reply['owner'], 'kind'), 'owner kind andres');
        assert_equal(false, $reply['stalled'], 'not stalled');
    }
    assert_equal([], al_marks(), 'no mark when Andres owns the next step');
});

al_group('C3 plan: a CLOSED parent is not checked', static function (): void {
    world(['parent_state' => 'CLOSED', 'body' => "Plan\nAuto-continue: on"]);
    $reply = fin(['from' => 'cc-fin', 'keep' => false]);
    if (succeeded($reply, 'closed parent')) {
        assert_equal(false, $reply['stalled'], 'not stalled');
        assert_equal(null, $reply['owner'], 'no owner reported');
    }
    assert_equal([], al_marks(), 'no mark');

    world(['docs' => [902 => al_doc(902, 'CLOSED')]]);
    $reply = fin(['from' => 'cc-fin', 'keep' => false]);
    if (succeeded($reply, 'task with no parent')) {
        assert_equal([902, null, false], [$reply['task_id'], $reply['plan_id'], $reply['stalled']], 'no parent: plan_id null, not stalled');
    }
    assert_equal(['902'], al_reads(), 'only the task was read');
});

// ---------------------------------------------------------------------------------------------------------------------
al_group('C3 outcome archive_when_idle', static function (): void {
    world();
    $before = time();
    $reply = fin(['from' => 'cc-fin', 'keep' => false]);
    $after = time();
    if (succeeded($reply, 'no launcher, no keep')) {
        assert_equal('archive_when_idle', $reply['outcome'], 'outcome archive_when_idle');
        assert_equal(null, $reply['parent'], 'parent null');
    }
    $flag = al_flag('cc-fin');
    assert_true(is_int($flag) && $flag >= $before && $flag <= $after, 'finish_requested_at is now (got ' . var_export($flag, true) . ')');
    assert_equal(null, al_title('cc-fin'), 'the title is untouched');
    assert_equal([], al_reports('cc-fin'), 'no report');

    world(['seed' => ['task' => null]]);
    fin(['from' => 'cc-fin']);
    assert_true(is_int(al_flag('cc-fin')), 'keep omitted counts as false: flagged');
});

al_group('C3 outcome kept', static function (): void {
    world(['seed' => ['title' => 'Refactor the parser']]);
    $reply = fin(['from' => 'cc-fin', 'keep' => true]);
    if (succeeded($reply, 'keep')) {
        assert_equal('kept', $reply['outcome'], 'outcome kept');
        assert_equal(null, $reply['parent'], 'parent null without a launcher');
    }
    assert_equal(AL_IDLE_PREFIX . 'Refactor the parser', al_title('cc-fin'), 'the title is prefixed');
    assert_equal(null, al_flag('cc-fin'), 'a kept session is not flagged');
    assert_equal([], al_reports('cc-fin'), 'no report without a launcher');
    succeeded(fin(['from' => 'cc-fin', 'keep' => true]), 'keep again');
    assert_equal(AL_IDLE_PREFIX . 'Refactor the parser', al_title('cc-fin'), 'the prefix is never doubled');

    world();
    succeeded(fin(['from' => 'cc-fin', 'keep' => true]), 'keep, no title');
    assert_equal(AL_IDLE_PREFIX . 'cc-fin', al_title('cc-fin'), 'with no title the name is used');

    world(['seed' => ['title' => AL_IDLE_PREFIX . 'Already idle']]);
    succeeded(fin(['from' => 'cc-fin', 'keep' => true]), 'keep, already prefixed');
    assert_equal(AL_IDLE_PREFIX . 'Already idle', al_title('cc-fin'), 'an already prefixed title is unchanged');
});

al_group('C3 outcome reported', static function (): void {
    world(['before' => static fn () => al_seed('cc-par', 'conv-par'), 'seed' => ['parent' => 'cc-par']]);
    $reply = fin(['from' => 'cc-fin', 'keep' => false]);
    if (succeeded($reply, 'launcher')) {
        assert_equal('reported', $reply['outcome'], 'outcome reported');
        assert_equal('cc-par', $reply['parent'], 'the parent is named');
    }
    $reports = al_reports('cc-fin');
    assert_equal(['done'], array_column($reports, 'kind'), 'one stored report of kind done');
    assert_true(is_string($reports[0]['detail'] ?? null), 'the report carries a detail string');
    assert_equal(null, al_flag('cc-fin'), 'a reported session is not flagged (the parent decides)');
    assert_equal(null, al_title('cc-fin'), 'and not renamed');

    world(['before' => static fn () => al_seed('cc-par', 'conv-par'), 'seed' => ['parent' => 'cc-par', 'title' => 'Step work']]);
    $reply = fin(['from' => 'cc-fin', 'keep' => true]);
    if (succeeded($reply, 'keep with a launcher')) {
        assert_equal('kept', $reply['outcome'], 'outcome kept');
        assert_equal('cc-par', $reply['parent'], 'the parent is named');
    }
    assert_equal(['done'], array_column(al_reports('cc-fin'), 'kind'), 'keep with a launcher also files the done report');
    assert_equal(AL_IDLE_PREFIX . 'Step work', al_title('cc-fin'), 'and renames');

    // The launcher rotated: its sidecar is gone and the receiver carries rotated_from.
    world(['before' => static function (): void {
        al_seed('cc-par', 'conv-par');
        al_seed('cc-par2', 'conv-par2');
        SidecarStore::set_rotation('cc-par2', 'cc-par', null);
    }, 'seed' => ['parent' => 'cc-par']]);
    SidecarStore::delete_sidecar('cc-par', 'removed');
    $reply = fin(['from' => 'cc-fin', 'keep' => false]);
    if (succeeded($reply, 'rotated launcher')) {
        assert_equal('reported', $reply['outcome'], 'resolved through the rotation chain: reported');
        assert_equal('cc-par2', $reply['parent'], 'the receiver is named');
    }

    // The launcher is gone and nothing succeeded it.
    world(['before' => static fn () => al_seed('cc-par', 'conv-par'), 'seed' => ['parent' => 'cc-par']]);
    SidecarStore::delete_sidecar('cc-par', 'removed');
    $reply = fin(['from' => 'cc-fin', 'keep' => false]);
    if (succeeded($reply, 'launcher gone')) {
        assert_equal('archive_when_idle', $reply['outcome'], 'an unresolvable launcher: archive_when_idle');
        assert_equal(null, $reply['parent'], 'parent null');
    }
    assert_equal([], al_reports('cc-fin'), 'no report for an unresolvable launcher');
    assert_true(is_int(al_flag('cc-fin')), 'flagged instead');
});

al_group('C3 refusals change nothing, even with keep and a launcher', static function (): void {
    $setups = [
        'claims_held' => static fn () => al_claims('[{"id":902}]'),
        'dibs_unreadable' => static fn () => al_dibs([902 => ['exit' => 2]]),
        'step_open' => static fn () => al_dibs([902 => al_doc(902, 'OPEN', ['id' => 900, 'state' => 'OPEN']), 900 => al_doc(900, 'OPEN', null, [901 => 'CLOSED', 902 => 'OPEN', 903 => 'OPEN'], [], 'Plan')]),
        'successor_needed' => static fn () => al_dibs([902 => al_doc(902, 'CLOSED', ['id' => 900, 'state' => 'OPEN']), 900 => al_doc(900, 'OPEN', null, [902 => 'CLOSED', 903 => 'OPEN'], [], "Auto-continue: on")]),
    ];
    foreach ($setups as $reason => $setup) {
        world(['before' => static fn () => al_seed('cc-par', 'conv-par'), 'seed' => ['parent' => 'cc-par', 'title' => 'Mine']]);
        PlanStallStore::mark(900, 'lifecycle mark from before', AL_MARKED_BY . ': cc-old', time() - 100);
        $setup();
        $before = snapshot();
        refused(fin(['from' => 'cc-fin', 'keep' => true]), $reason, "{$reason} with keep and a launcher");
        assert_equal($before, snapshot(), "{$reason}: no mark, report, rename or flag");
        assert_equal([], ParentNotifyStore::reports('cc-fin'), "{$reason}: no report stored");
    }
});

al_group('C3 host action lifecycle_finish', static function (): void {
    world();
    $reply = sessioneer_dispatch_action(['action' => 'lifecycle_finish', 'from' => 'cc-nope', 'keep' => false]);
    assert_equal([false, 'unknown_session'], [al_field($reply, 'ok'), al_field($reply, 'reason')], 'the host action reaches finish(): unknown_session');
    $reply = sessioneer_dispatch_action(['action' => 'lifecycle_finish', 'from' => 'cc-fin', 'keep' => false]);
    assert_equal([true, 'archive_when_idle'], [al_field($reply, 'ok'), al_field($reply, 'outcome')], 'and finishes a tracked session');
});

// ---------------------------------------------------------------------------------------------------------------------
/** @return array{0: array<string, mixed>, 1: object} tick deps and the recorder */
function pn_deps(int $now, array $sidecars, array $parents): array
{
    $rec = new class {
        /** @var list<array<string, mixed>> */
        public array $sends = [];
        /** @var list<string> */
        public array $logs = [];
    };
    $deps = [
        'clock' => static fn (): int => $now,
        'sidecar' => static fn (string $n): ?array => $sidecars[$n] ?? null,
        'parent_of' => static fn (string $c): ?string => $parents[$c] ?? null,
        'successor_of' => static fn (string $n): ?string => null,
        'quota' => static fn (string $k): ?array => null,
        'quota_park' => 90,
        'send' => static function (array $r) use ($rec): array {
            $rec->sends[] = $r;
            return ['ok' => true];
        },
        'log' => static function (string $l) use ($rec): void {
            $rec->logs[] = $l;
        },
    ];

    return [$deps, $rec];
}

al_group('C4 ParentNotifyService delivers a done report', static function (): void {
    $now = 200000;
    $sidecars = ['cc-kid' => ['agent' => 'claude', 'profile' => null, 'rotated_to' => null, 'spawned_at' => 1000], 'cc-par' => ['agent' => 'claude', 'profile' => null, 'rotated_to' => null, 'spawned_at' => 500]];
    $parents = ['cc-kid' => 'cc-par'];
    $rows = static fn (string $kid): array => [['name' => 'cc-kid', 'status' => $kid, 'agent' => 'claude'], ['name' => 'cc-par', 'status' => 'working', 'agent' => 'claude']];

    al_fresh();
    ParentNotifyStore::save_report('cc-kid', 'done', 'all 12 tests pass', $now - 5);
    [$deps, $rec] = pn_deps($now, $sidecars, $parents);
    $out = ParentNotifyService::tick($rows('idle'), $deps);
    assert_equal(1, count($rec->sends), 'idle child: one notice sent');
    assert_equal('cc-par', $rec->sends[0]['target'] ?? null, 'to the parent');
    assert_contains('cc-kid reports done: all 12 tests pass', (string)($rec->sends[0]['message'] ?? ''), "phrased '<child> reports done: <detail>'");
    assert_true(str_starts_with((string)($rec->sends[0]['message'] ?? ''), PN_PREFIX), 'with the automatic-notice prefix');
    assert_equal(1, count($out['delivered']), 'reported as delivered');
    ParentNotifyService::tick($rows('idle'), $deps);
    assert_equal(1, count($rec->sends), 'delivered once: the report is consumed');

    foreach (['working', 'blocked'] as $status) {
        al_fresh();
        ParentNotifyStore::save_report('cc-kid', 'done', 'finished', $now - 5);
        [$deps, $rec] = pn_deps($now, $sidecars, $parents);
        ParentNotifyService::tick($rows($status), $deps);
        assert_equal([], $rec->sends, "{$status} child: not sent yet");
        assert_equal(['done'], array_column(ParentNotifyStore::reports('cc-kid'), 'kind'), "{$status} child: the report is kept");
        ParentNotifyService::tick($rows('idle'), $deps);
        assert_equal(1, count($rec->sends), "{$status} then idle: sent");
    }

    al_fresh();
    ParentNotifyStore::save_report('cc-kid', 'done', 'gone but done', $now - 5);
    [$deps, $rec] = pn_deps($now, $sidecars, $parents);
    ParentNotifyService::tick([['name' => 'cc-par', 'status' => 'working', 'agent' => 'claude']], $deps);
    assert_equal(1, count($rec->sends), 'a child with no row (not working or blocked) is due');

    al_fresh();
    ParentNotifyStore::record_send('cc-kid', 'cc-par', $now - 10);
    ParentNotifyStore::save_report('cc-kid', 'done', 'done after a send', $now - 5);
    [$deps, $rec] = pn_deps($now, $sidecars, $parents);
    $out = ParentNotifyService::tick($rows('idle'), $deps);
    assert_equal(1, count($rec->sends), 'an earlier child -> parent send does not suppress done');
    assert_equal([], $out['suppressed'], 'nothing suppressed');
});

al_group('C4 child_report still accepts only blocked and turn_end', static function (): void {
    al_fresh();
    $deps = ['clock' => static fn (): int => 1000, 'sidecar' => static fn (string $n): ?array => ['agent' => 'claude'], 'parent_of' => static fn (string $c): ?string => 'cc-par'];
    $reply = ParentNotifyService::report(['from' => 'cc-kid', 'kind' => 'done', 'detail' => 'x'], $deps);
    assert_equal(false, $reply['ok'] ?? null, 'kind done through report(): refused');
    assert_equal([], ParentNotifyStore::reports('cc-kid'), 'nothing stored');
    assert_equal(true, ParentNotifyService::report(['from' => 'cc-kid', 'kind' => 'turn_end', 'detail' => 'x'], $deps)['ok'] ?? null, 'turn_end still accepted');
});

al_group('C3 + C4 end to end: finish files done, the tick delivers it', static function (): void {
    world(['before' => static fn () => al_seed('cc-par', 'conv-par', ['status' => 'working']), 'seed' => ['parent' => 'cc-par']]);
    succeeded(fin(['from' => 'cc-fin', 'keep' => false]), 'finish with a launcher');
    $sends = [];
    $deps = ['send' => static function (array $r) use (&$sends): array {
        $sends[] = $r;
        return ['ok' => true];
    }, 'log' => static function (string $l): void {}, 'quota' => static fn (string $k): ?array => null, 'quota_park' => 90] + ParentNotifyService::live();
    ParentNotifyService::tick([['name' => 'cc-fin', 'status' => 'idle', 'agent' => 'claude'], ['name' => 'cc-par', 'status' => 'working', 'agent' => 'claude']], $deps);
    assert_equal(1, count($sends), 'one notice sent');
    assert_equal('cc-par', $sends[0]['target'] ?? null, 'to the launcher');
    assert_contains('cc-fin reports done: ', (string)($sends[0]['message'] ?? ''), 'it is the done report');
});

// ---------------------------------------------------------------------------------------------------------------------
al_group('C9 finish -> mark -> AttentionService shows the plan stalled', static function (): void {
    world();
    succeeded(fin(['from' => 'cc-fin', 'keep' => false]), 'finish with no owner');
    $mark = al_mark(900);
    $plan = ['plan_id' => 900, 'title' => 'Plan 900', 'read' => true, 'total' => 3, 'open' => 1, 'closed' => 2,
        'next_up' => ['id' => 903, 'title' => 'Step 903', 'handoff' => null], 'next_line' => null, 'step_ids' => [901, 902, 903]];
    $card = ['key' => 'alpha', 'label' => 'Alpha', 'area' => 2, 'group' => 19, 'mapped' => true, 'degraded' => false, 'message' => null, 'plans' => [$plan], 'inflight' => []];
    $sources = [
        'projects' => static fn (): array => ['ok' => true, 'generated_at' => gmdate('c'), 'cache' => ['hit' => false, 'stale' => false], 'projects' => [$card], 'stale_items' => []],
        'loose_ends' => static fn (): array => ['ok' => true, 'days' => 14, 'since' => time() - 86400, 'dibs' => 'ok', 'wakes' => 'ok', 'items' => []],
        'ledger' => static fn (): array => [],
        'events' => static fn (): array => [],
        'live_tasks' => static fn (): array => [],
        'wakes' => static fn (): array => [],
        'schedule' => static function (): void {},
        'clock' => static fn (): int => time(),
    ];
    $page = (new AttentionService($sources))->build();
    $line = null;
    foreach ($page['plans'] ?? [] as $p) {
        if (($p['plan_id'] ?? null) === 900) {
            $line = $p;
        }
    }
    assert_true($line !== null, 'plan 900 is on the attention page');
    assert_equal('stalled', al_field($line, 'state'), 'state stalled');
    assert_equal(900, al_field(al_field($line, 'stall_mark'), 'plan_id'), 'stall_mark is set from the store');
    assert_true(str_starts_with((string)al_field(al_field($line, 'stall_mark'), 'marked_by'), AL_MARKED_BY), 'by the archive lifecycle');
    if ($mark !== null) {
        assert_equal($mark[1], al_field($line, 'reason'), "the line's reason is the lifecycle mark's reason");
    }
});

// ---------------------------------------------------------------------------------------------------------------------
// Review addendum R1, R3, R4, R5 (finish side), R6 (finish side), R7.
//
// Intent:
//  - R1 store: finish_conversation_id and kept_at are own columns next to finish_requested_at: set_finish_requested
//    (name, ?at, ?conversationId) records the conversation (null clears both), set_kept(name, ?at) sets kept_at,
//    read_sidecar and list_finish_requested expose them, task_bindings rows carry finish_requested_at and kept_at, and
//    a write_sidecar rewrite keeps them.
//  - R3 withdraw: SidecarStore::withdraw_finish clears the flag, its conversation and kept_at and strips one leading
//    idle prefix from the custom title; SessionStatusStore::write_status and update_status call it when the stored
//    status becomes working from anything else (idle, blocked, no row) and not on working -> working.
//  - R4 finish outcomes: keep sets kept_at, clears any flag and titles; reported clears any flag; archive_when_idle
//    flags with the conversation id.
//  - R5 (finish side): finished or kept siblings do not own each other's plan and do not clear a lifecycle mark.
//  - R6 (finish side): an OPEN task with an OPEN child is gated as the plan itself (plan_id = the task id) after the
//    step_open check.
//  - R7: a handoff is fresh from max(ledger first_seen_at, sidecar spawned_at).
// Assumptions: a prefix-only custom title after stripping is not asserted; a task that has both an OPEN parent and an
// OPEN child is not asserted; whether archive_when_idle clears an older kept_at is not asserted.
// ---------------------------------------------------------------------------------------------------------------------
function store_call(string $method, array $args): mixed
{
    return al_call(SidecarStore::class, $method, $args);
}

function bk(array $rows, string $name, string $key): mixed
{
    return array_key_exists($key, $rows[$name] ?? []) ? $rows[$name][$key] : '<missing>';
}

function is_missing(mixed $v): bool
{
    return is_array($v) && (isset($v['<missing>']) || isset($v['<threw>']));
}

al_group('R1 SidecarStore finish_conversation_id and kept_at', static function (): void {
    al_fresh();
    al_seed('cc-a', 'conv-a', ['task' => 903]);
    al_seed('cc-b', 'conv-b');
    assert_equal([null, null], [al_key('cc-a', 'finish_conversation_id'), al_key('cc-a', 'kept_at')], 'read_sidecar carries both keys, null by default');
    SidecarStore::set_finish_requested('cc-a', 1700000000, 'conv-a');
    assert_equal([1700000000, 'conv-a'], [al_flag('cc-a'), al_key('cc-a', 'finish_conversation_id')], 'set_finish_requested records the time and the conversation');
    $listed = array_values(array_filter(SidecarStore::list_finish_requested(), static fn (array $r): bool => $r['session_name'] === 'cc-a'));
    assert_equal('conv-a', $listed[0]['finish_conversation_id'] ?? '<missing>', 'list_finish_requested rows carry finish_conversation_id');
    SidecarStore::set_finish_requested('cc-a', 1700000005);
    assert_equal([1700000005, null], [al_flag('cc-a'), al_key('cc-a', 'finish_conversation_id')], 'a call without a conversation records none');
    SidecarStore::set_finish_requested('cc-a', 1700000000, 'conv-a');
    SidecarStore::write_sidecar('cc-a', ['workdir' => '/w/cc-a', 'spawned_at' => time(), 'agent_session_id' => 'conv-a', 'agent' => 'claude', 'runtime' => 'headless']);
    assert_equal([1700000000, 'conv-a'], [al_flag('cc-a'), al_key('cc-a', 'finish_conversation_id')], 'a write_sidecar rewrite keeps both');
    SidecarStore::set_finish_requested('cc-a', null);
    assert_equal([null, null], [al_flag('cc-a'), al_key('cc-a', 'finish_conversation_id')], 'null clears the time and the conversation');

    $r = store_call('set_kept', ['cc-a', 1700000100]);
    assert_true(!is_missing($r), 'SidecarStore::set_kept is a public static method (got ' . al_dump($r) . ')');
    assert_equal(1700000100, al_key('cc-a', 'kept_at'), 'set_kept stores the time');
    assert_equal(null, al_key('cc-b', 'kept_at'), 'only that session');
    SidecarStore::write_sidecar('cc-a', ['workdir' => '/w/cc-a', 'spawned_at' => time(), 'agent_session_id' => 'conv-a', 'agent' => 'claude', 'runtime' => 'headless']);
    assert_equal(1700000100, al_key('cc-a', 'kept_at'), 'a write_sidecar rewrite keeps kept_at');
    store_call('set_kept', ['cc-a', null]);
    assert_equal(null, al_key('cc-a', 'kept_at'), 'null clears kept_at');

    SidecarStore::set_finish_requested('cc-a', 1700000000, 'conv-a');
    store_call('set_kept', ['cc-b', 1700000200]);
    $rows = [];
    foreach (SidecarStore::task_bindings() as $row) {
        $rows[$row['name']] = $row;
    }
    assert_equal([903, 'conv-a', 1700000000, null], [bk($rows, 'cc-a', 'task_id'), bk($rows, 'cc-a', 'conversation_id'), bk($rows, 'cc-a', 'finish_requested_at'), bk($rows, 'cc-a', 'kept_at')], 'task_bindings rows carry finish_requested_at and kept_at');
    assert_equal([null, 1700000200], [bk($rows, 'cc-b', 'finish_requested_at'), bk($rows, 'cc-b', 'kept_at')], 'and kept_at for a kept session');
    $threw = null;
    try {
        SidecarStore::set_finish_requested('cc-nope', 1, 'conv-x');
        store_call('set_kept', ['cc-nope', 1]);
    } catch (Throwable $e) {
        $threw = $e->getMessage();
    }
    assert_equal(null, $threw, 'an unknown session does not throw');
});

al_group('R3 SidecarStore::withdraw_finish', static function (): void {
    al_fresh();
    al_seed('cc-a', 'conv-a', ['title' => AL_IDLE_PREFIX . 'Parser work']);
    SidecarStore::set_finish_requested('cc-a', 1700000000, 'conv-a');
    store_call('set_kept', ['cc-a', 1700000050]);
    $r = store_call('withdraw_finish', ['cc-a']);
    assert_true(!is_missing($r), 'SidecarStore::withdraw_finish is a public static method (got ' . al_dump($r) . ')');
    assert_equal([null, null, null], [al_flag('cc-a'), al_key('cc-a', 'finish_conversation_id'), al_key('cc-a', 'kept_at')], 'the flag, its conversation and kept_at are cleared');
    assert_equal('Parser work', al_title('cc-a'), 'one leading idle prefix is stripped from the title');

    al_seed('cc-b', 'conv-b', ['title' => 'My own title']);
    SidecarStore::set_finish_requested('cc-b', 1700000000, 'conv-b');
    store_call('withdraw_finish', ['cc-b']);
    assert_equal([null, 'My own title'], [al_flag('cc-b'), al_title('cc-b')], 'a title with no prefix is unchanged');

    al_seed('cc-c', 'conv-c', ['title' => 'About ' . AL_IDLE_PREFIX . 'something']);
    store_call('withdraw_finish', ['cc-c']);
    assert_equal('About ' . AL_IDLE_PREFIX . 'something', al_title('cc-c'), 'only a LEADING prefix is stripped');

    al_seed('cc-d', 'conv-d');
    store_call('withdraw_finish', ['cc-d']);
    assert_equal(null, al_title('cc-d'), 'a session with no custom title stays without one');
    $threw = null;
    try {
        store_call('withdraw_finish', ['cc-nope']);
    } catch (Throwable $e) {
        $threw = $e->getMessage();
    }
    assert_equal(null, $threw, 'an unknown session does not throw');
});

al_group('R3 a status that starts a turn (idle or no row -> working) withdraws the finish', static function (): void {
    $flagged = static function (string $name, ?string $status): void {
        al_seed($name, 'conv-' . $name, ['status' => $status, 'title' => AL_IDLE_PREFIX . 'Work']);
        SidecarStore::set_finish_requested($name, 1700000000, 'conv-' . $name);
        store_call('set_kept', [$name, 1700000050]);
    };
    $withdrawn = static fn (string $name): bool => al_flag($name) === null && al_key($name, 'finish_conversation_id') === null && al_key($name, 'kept_at') === null && al_title($name) === 'Work';
    $untouched = static fn (string $name): bool => al_flag($name) === 1700000000 && al_key($name, 'finish_conversation_id') === 'conv-' . $name && al_key($name, 'kept_at') === 1700000050 && al_title($name) === AL_IDLE_PREFIX . 'Work';

    al_fresh();
    foreach (['write_status' => static fn (string $n, string $st) => SessionStatusStore::write_status($n, ['status' => $st, 'mode' => 'default']),
        'update_status' => static fn (string $n, string $st) => SessionStatusStore::update_status($n, ['status' => $st])] as $fn => $set) {
        $name = "cc-{$fn}-idle";
        $flagged($name, 'idle');
        $set($name, 'working');
        assert_true($withdrawn($name), "{$fn}: idle -> working withdraws the flag, kept_at and the idle title");

        $name = "cc-{$fn}-bw";
        $flagged($name, 'blocked');
        $set($name, 'working');
        assert_true($untouched($name), "{$fn}: blocked -> working (same turn resuming after a prompt) keeps the flag, kept_at and the title");
        $name = "cc-{$fn}-norow";
        $flagged($name, null);
        $set($name, 'working');
        assert_true($withdrawn($name), "{$fn}: no status row -> working withdraws");

        $name = "cc-{$fn}-ww";
        $flagged($name, 'working');
        $set($name, 'working');
        assert_true($untouched($name), "{$fn}: working -> working changes nothing");

        $name = "cc-{$fn}-ii";
        $flagged($name, 'idle');
        $set($name, 'idle');
        assert_true($untouched($name), "{$fn}: idle -> idle changes nothing");

        $name = "cc-{$fn}-ib";
        $flagged($name, 'idle');
        $set($name, 'blocked');
        assert_true($untouched($name), "{$fn}: idle -> blocked changes nothing");

        $name = "cc-{$fn}-wi";
        $flagged($name, 'working');
        $set($name, 'idle');
        assert_true($untouched($name), "{$fn}: working -> idle changes nothing");
    }

    $name = 'cc-update-nostatus';
    $flagged($name, 'idle');
    SessionStatusStore::update_status($name, ['last_message' => 'hello']);
    assert_true($untouched($name), 'update_status without a status field changes nothing');

    $name = 'cc-write-unrelated';
    $flagged($name, 'idle');
    SessionStatusStore::write_status('cc-someone-else', ['status' => 'working', 'mode' => 'default']);
    assert_true($untouched($name), "another session going working does not touch this one");
});

al_group("R3' a prompt in the finishing turn does not lose the flag", static function (): void {
    world(['seed' => ['status' => 'working']]);
    succeeded(fin(['from' => 'cc-fin', 'keep' => false]), 'archive_when_idle');
    $flag = al_flag('cc-fin');
    assert_true(is_int($flag), 'fixture: flagged during a working turn');
    SessionStatusStore::write_status('cc-fin', ['status' => 'blocked', 'mode' => 'default']);
    SessionStatusStore::update_status('cc-fin', ['status' => 'working']);
    SessionStatusStore::write_status('cc-fin', ['status' => 'idle', 'mode' => 'default']);
    assert_equal([$flag, 'conv-fin'], [al_flag('cc-fin'), al_key('cc-fin', 'finish_conversation_id')], 'blocked then working then idle: the flag and its conversation still hold');
});

al_group('R3 end to end: a kept session that starts working is no longer kept', static function (): void {
    world(['seed' => ['title' => 'Refactor']]);
    succeeded(fin(['from' => 'cc-fin', 'keep' => true]), 'keep');
    assert_equal(AL_IDLE_PREFIX . 'Refactor', al_title('cc-fin'), 'fixture: prefixed');
    SessionStatusStore::write_status('cc-fin', ['status' => 'working', 'mode' => 'default']);
    assert_equal(['Refactor', null], [al_title('cc-fin'), al_key('cc-fin', 'kept_at')], 'the next job strips the prefix and clears kept_at');

    world();
    succeeded(fin(['from' => 'cc-fin', 'keep' => false]), 'archive_when_idle');
    assert_true(is_int(al_flag('cc-fin')), 'fixture: flagged');
    SessionStatusStore::update_status('cc-fin', ['status' => 'working']);
    assert_equal([null, null], [al_flag('cc-fin'), al_key('cc-fin', 'finish_conversation_id')], 'a new prompt withdraws the pending archive');
});

// ---------------------------------------------------------------------------------------------------------------------
al_group('R4 finish keep records kept_at and clears an earlier flag', static function (): void {
    world(['seed' => ['title' => 'Refactor the parser']]);
    SidecarStore::set_finish_requested('cc-fin', time() - 500, 'conv-fin');
    $before = time();
    $reply = fin(['from' => 'cc-fin', 'keep' => true]);
    $after = time();
    succeeded($reply, 'keep over an earlier flag');
    $kept = al_key('cc-fin', 'kept_at');
    assert_true(is_int($kept) && $kept >= $before && $kept <= $after, 'kept_at is now (got ' . var_export($kept, true) . ')');
    assert_equal([null, null], [al_flag('cc-fin'), al_key('cc-fin', 'finish_conversation_id')], 'the earlier flag and its conversation are cleared');
    assert_equal(AL_IDLE_PREFIX . 'Refactor the parser', al_title('cc-fin'), 'and the title is prefixed');

    world();
    succeeded(fin(['from' => 'cc-fin', 'keep' => true]), 'keep, nothing flagged before');
    assert_equal([null, true], [al_flag('cc-fin'), is_int(al_key('cc-fin', 'kept_at'))], 'kept: no flag, kept_at set');
});

al_group('R4 a reported finish clears an earlier flag', static function (): void {
    world(['before' => static fn () => al_seed('cc-par', 'conv-par'), 'seed' => ['parent' => 'cc-par']]);
    SidecarStore::set_finish_requested('cc-fin', time() - 500, 'conv-fin');
    $reply = fin(['from' => 'cc-fin', 'keep' => false]);
    if (succeeded($reply, 'reported over an earlier flag')) {
        assert_equal('reported', $reply['outcome'], 'outcome reported');
    }
    assert_equal([null, null], [al_flag('cc-fin'), al_key('cc-fin', 'finish_conversation_id')], 'the earlier flag and its conversation are cleared');
    assert_equal(null, al_key('cc-fin', 'kept_at'), 'a reported finish is not kept');
});

al_group('R4 archive_when_idle records the conversation', static function (): void {
    world();
    $reply = fin(['from' => 'cc-fin', 'keep' => false]);
    succeeded($reply, 'archive_when_idle');
    assert_equal('conv-fin', al_key('cc-fin', 'finish_conversation_id'), 'the flag carries the conversation id');
    $listed = SidecarStore::list_finish_requested();
    assert_equal('conv-fin', $listed[0]['finish_conversation_id'] ?? '<missing>', 'and list_finish_requested returns it');
    assert_equal(null, al_key('cc-fin', 'kept_at'), 'not kept');
});

al_group('R4 refusals leave an earlier flag and kept_at alone', static function (): void {
    world(['seed' => ['title' => 'Mine'], 'docs' => [902 => ['exit' => 2]]]);
    SidecarStore::set_finish_requested('cc-fin', 1700000000, 'conv-fin');
    $before = snapshot();
    refused(fin(['from' => 'cc-fin', 'keep' => true]), 'dibs_unreadable', 'refused keep');
    assert_equal($before, snapshot(), 'the flag, its conversation and kept_at are unchanged');
});

// ---------------------------------------------------------------------------------------------------------------------
al_group('R5 finished and kept siblings do not own each other\'s plan', static function (): void {
    world(['before' => static function (): void {
        al_seed('cc-sib', 'conv-sib', ['task' => 903]);
        SidecarStore::set_finish_requested('cc-sib', time() - 30, 'conv-sib');
    }]);
    PlanStallStore::mark(900, 'earlier lifecycle mark', AL_MARKED_BY . ': cc-old', time() - 100);
    $reply = fin(['from' => 'cc-fin', 'keep' => false]);
    if (succeeded($reply, 'sibling finished')) {
        assert_equal([null, true], [$reply['owner'], $reply['stalled']], 'a sibling that asked to be archived does not own the plan: stalled');
    }
    $mark = al_mark(900);
    assert_true($mark !== null && str_contains((string)$mark[2], 'cc-fin'), 'the lifecycle mark is not cleared, it now names cc-fin');

    world(['before' => static function (): void {
        al_seed('cc-sib', 'conv-sib', ['task' => 903]);
        SidecarStore::set_kept('cc-sib', time() - 30);
    }]);
    $reply = fin(['from' => 'cc-fin', 'keep' => false]);
    if (succeeded($reply, 'sibling kept')) {
        assert_equal([null, true], [$reply['owner'], $reply['stalled']], 'a kept sibling does not own the plan: stalled');
    }
    assert_true(al_mark(900) !== null, 'the plan is marked');

    world(['before' => static function (): void {
        al_seed('cc-sib', 'conv-sib', ['task' => 903]);
        al_seed('cc-live', 'conv-live', ['task' => 903]);
        SidecarStore::set_finish_requested('cc-sib', time() - 30, 'conv-sib');
    }]);
    $reply = fin(['from' => 'cc-fin', 'keep' => false]);
    if (succeeded($reply, 'sibling finished, another live')) {
        assert_equal('cc-live', al_field($reply['owner'], 'session_name'), 'a live session still owns the plan');
    }
});

// ---------------------------------------------------------------------------------------------------------------------
al_group('R6 finish: an OPEN task with an OPEN child is gated as the plan', static function (): void {
    $docs = static fn (array $task = []): array => [902 => al_doc(902, 'OPEN', null, [903 => 'OPEN', 904 => 'CLOSED'], [al_comment(1, "Handoff: parts done\nNEXT: 903", time() - 30)], 'Task body') + $task];

    world(['docs' => $docs()]);
    $reply = fin(['from' => 'cc-fin', 'keep' => false]);
    if (succeeded($reply, 'no owner')) {
        assert_equal([902, 902, null, true], [$reply['task_id'], $reply['plan_id'], $reply['owner'], $reply['stalled']], 'plan_id is the task id, no owner, stalled');
    }
    $mark = al_mark(902);
    assert_true($mark !== null, 'the task is marked as the plan');
    if ($mark !== null) {
        assert_equal(AL_MARKED_BY . ': cc-fin', $mark[2], 'marked by the lifecycle');
        assert_contains('903', $mark[1], 'the reason names the next step');
    }

    world(['before' => static fn () => al_seed('cc-owner', 'conv-owner', ['task' => 903]), 'docs' => $docs()]);
    PlanStallStore::mark(902, 'earlier', AL_MARKED_BY . ': cc-old', time() - 100);
    $reply = fin(['from' => 'cc-fin', 'keep' => false]);
    if (succeeded($reply, 'owner on the child')) {
        assert_equal([902, 'cc-owner', false], [$reply['plan_id'], al_field($reply['owner'], 'session_name'), $reply['stalled']], 'a session on the OPEN child owns the task-plan');
    }
    assert_equal(null, al_mark(902), 'the lifecycle mark is cleared');

    world(['docs' => [902 => al_doc(902, 'OPEN', null, [903 => 'OPEN'], [al_comment(1, 'Handoff: x', time() - 30)], "Task\nAuto-continue: on")]]);
    $before = snapshot();
    $reply = fin(['from' => 'cc-fin', 'keep' => false]);
    refused($reply, 'successor_needed', 'auto-continue on the task');
    assert_contains('903', (string)al_field($reply, 'message'), 'the message names the next step');
    assert_equal($before, snapshot(), 'nothing changed');

    world(['docs' => [902 => al_doc(902, 'OPEN', null, [903 => 'OPEN'], [])]]);
    $before = snapshot();
    refused(fin(['from' => 'cc-fin', 'keep' => false]), 'step_open', 'no handoff: step_open still applies first');
    assert_equal([], al_marks(), 'no mark');
    assert_equal($before, snapshot(), 'step_open changed nothing');

    world(['docs' => [902 => al_doc(902, 'OPEN', null, [904 => 'CLOSED'], [al_comment(1, 'Handoff: x', time() - 30)])]]);
    $reply = fin(['from' => 'cc-fin', 'keep' => false]);
    if (succeeded($reply, 'OPEN task, only CLOSED children')) {
        assert_equal([null, false], [$reply['plan_id'], $reply['stalled']], 'not a plan: plan_id null, not stalled');
    }

    world(['docs' => [902 => al_doc(902, 'CLOSED', null, [903 => 'OPEN'])]]);
    $reply = fin(['from' => 'cc-fin', 'keep' => false]);
    if (succeeded($reply, 'CLOSED task with an OPEN child')) {
        assert_equal([null, false], [$reply['plan_id'], $reply['stalled']], 'a CLOSED task is never gated as the plan');
    }
    assert_equal([], al_marks(), 'no mark');
});

// ---------------------------------------------------------------------------------------------------------------------
al_group('R7 handoff freshness is the later of first_seen_at and spawned_at', static function (): void {
    $now = time();
    $cases = [
        'spawned later than first seen, handoff between them' => [$now - 7200, $now - 100, $now - 500, true],
        'spawned later than first seen, handoff exactly at spawned_at' => [$now - 7200, $now - 100, $now - 100, false],
        'spawned later than first seen, handoff after spawned_at' => [$now - 7200, $now - 100, $now - 50, false],
        'first seen later than spawned, handoff between them' => [$now - 100, $now - 7200, $now - 500, true],
        'first seen later than spawned, handoff exactly at first_seen_at' => [$now - 100, $now - 7200, $now - 100, false],
        'first seen later than spawned, handoff after first_seen_at' => [$now - 100, $now - 7200, $now - 50, false],
    ];
    foreach ($cases as $label => [$first, $spawned, $handoffAt, $refuses]) {
        world(['task_state' => 'OPEN', 'task_comments' => [al_comment(1, 'Handoff: here', $handoffAt)], 'seed' => ['first_seen' => $first, 'spawned_at' => $spawned]]);
        $before = snapshot();
        $reply = fin(['from' => 'cc-fin', 'keep' => false]);
        if ($refuses) {
            refused($reply, 'step_open', $label);
            assert_equal($before, snapshot(), "{$label}: nothing changed");
        } else {
            succeeded($reply, $label);
        }
    }
});

test_exit();
