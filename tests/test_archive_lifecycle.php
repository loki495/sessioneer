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
    return ['marks' => al_marks(), 'reports' => al_reports($name), 'title' => al_title($name), 'flag' => al_flag($name)];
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
        world(['task_state' => 'OPEN', 'task_comments' => $comments, 'seed' => ['first_seen' => $first]]);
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

test_exit();
