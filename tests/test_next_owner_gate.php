<?php

declare(strict_types=1);

/**
 * Step 22 (archive lifecycle), Contract items C1 and C2. Written from the Contract only, before the implementation.
 *
 * Intent per group:
 *  - C1 reader body: LooseEndsDibsReader documents gain `body` (the payload body when it is a string, else null);
 *    additive, so a document without or with a non-string body still parses and keeps every existing key.
 *  - C2 shape: NextOwnerGate::check(plan, reader, exclude, deps) answers {ok:true, plan_id, owner, next_step,
 *    auto_continue, warnings}; owner is {kind, label, session_name} or null; a plan that cannot be read is exactly
 *    {ok:false, reason:'dibs_unreadable', message}.
 *  - C2 order, one rule per group and their precedence: 1 closed plan, 2 no OPEN child (finished), 3 a tracked session
 *    not excluded bound to the plan or an OPEN child (first by name; a CLOSED child does not count), 4 a scheduled or
 *    running wake naming a plan id or bound to the conversation of a tracked session that is not excluded (R5),
 *    unreadable wakes skip the rule with warning 'wakes unreadable', 5 a NEXT: line (newest Handoff: comment, else the
 *    last body NEXT:) whose first | segment names Andres, label = that line, 6 otherwise owner null, next_step = first
 *    OPEN child and auto_continue from FlowService::auto_continue_on(body).
 *  - C2 auto-continue parser: FlowService::auto_continue_on(string) is true only when every unfenced `Auto-continue:`
 *    line says on and at least one exists.
 *  - C2 defaults: null deps read tracked sessions from SidecarStore (task_id) and wakes from SessionWakeService, which
 *    is unreadable here (AT_BIN points at a missing binary), so the warning is reported.
 *  - C2b (designer addition) default sessions with no sidecar task_id are bound to their own newest ledger task event,
 *    else (rotated_from set) to the source's ledger task_id (find_by_session_name), else the source's newest task event;
 *    a sidecar task_id wins over events; a receiver whose source has no task is not an owner.
 *
 * Assumptions (not fixed by the Contract):
 *  - next_step.title is a string or null; only next_step.id is asserted.
 *  - For owner kinds other than session/andres only `kind` is asserted (label free); session owners carry
 *    session_name = the session's name.
 *  - A wake row passed through deps has SessionWakeService::list shape: id, kind, state, prompt, agent_session_id.
 *  - FlowService::auto_continue_on takes the body string.
 * Isolation: tests/lib/archive_lifecycle.php (temp root, fake Dibs via tests/fixtures/loose_ends_step_cmd.php).
 */

require_once __DIR__ . '/lib/archive_lifecycle.php';

al_env('next-owner-gate');

use HostAgent\Ledger\LooseEndsDibsReader;
use HostAgent\SessionFlow\FlowService;
use HostAgent\Stores\SidecarStore;

const GATE_OK_KEYS = ['auto_continue', 'next_step', 'ok', 'owner', 'plan_id', 'warnings'];
const GATE_FAIL_KEYS = ['message', 'ok', 'reason'];
const OWNER_KEYS = ['kind', 'label', 'session_name'];

/** @param list<string> $exclude */
function gate(int $planId, array $exclude = [], ?array $deps = null): mixed
{
    return al_call(AL_GATE, 'check', [$planId, new LooseEndsDibsReader(), $exclude, $deps]);
}

/**
 * @param list<array{name: string, task_id: ?int, conversation_id: ?string}> $sessions
 * @param list<array<string, mixed>>|null $wakes
 * @return array<string, callable>
 */
function gdeps(array $sessions = [], ?array $wakes = []): array
{
    return ['sessions' => static fn (): array => $sessions, 'wakes' => static fn (): ?array => $wakes];
}

/** @return array{name: string, task_id: ?int, conversation_id: ?string} */
function sess(string $name, ?int $task, ?string $conv = null): array
{
    return ['name' => $name, 'task_id' => $task, 'conversation_id' => $conv ?? 'conv-' . $name];
}

/** @return array<string, mixed> */
function wake(int $id, string $state, string $prompt = '', string $kind = 'start', string $conv = ''): array
{
    return ['id' => $id, 'job' => $id, 'kind' => $kind, 'state' => $state, 'prompt' => $prompt, 'agent_session_id' => $conv, 'at' => time() + 600];
}

/** Plan 900 with children 901 CLOSED, 902 OPEN, 903 OPEN unless given. */
function plan(mixed $body = 'Plan body', array $comments = [], string $state = 'OPEN', ?array $children = null): void
{
    al_dibs([900 => al_doc(900, $state, null, $children ?? [901 => 'CLOSED', 902 => 'OPEN', 903 => 'OPEN'], $comments, $body)]);
}

function kind_of(mixed $reply): mixed
{
    $owner = al_field($reply, 'owner');

    return $owner === null ? null : al_field($owner, 'kind');
}

function ok_reply(mixed $reply, string $label): bool
{
    $ok = is_array($reply) && ($reply['ok'] ?? null) === true;
    assert_true($ok, "{$label}: ok:true" . ($ok ? '' : ' (got ' . al_dump($reply) . ')'));

    return $ok;
}

assert_true(class_exists(AL_GATE), 'HostAgent\Lifecycle\NextOwnerGate exists');
assert_true(is_callable([AL_GATE, 'check']), 'NextOwnerGate::check is a public static method');

// ---------------------------------------------------------------------------------------------------------------------
al_group('C1 LooseEndsDibsReader: documents carry body', static function (): void {
    al_fresh();
    al_dibs([
        10 => al_doc(10, 'OPEN', null, [], [], "Plan text\nNEXT: do it"),
        11 => al_doc(11),
        12 => al_doc(12, 'OPEN', null, [], [], 42),
        13 => al_doc(13, 'OPEN', null, [], [], ['nested' => 'value']),
        14 => al_doc(14, 'OPEN', null, [], [], ''),
        15 => al_doc(15, 'OPEN', ['id' => 10, 'state' => 'OPEN'], [16 => 'OPEN'], [al_comment(5, 'Handoff: x', time() - 60)], 'Body 15'),
    ]);
    $reader = new LooseEndsDibsReader();
    $doc = $reader->read(10);
    assert_equal("Plan text\nNEXT: do it", al_field($doc, 'body'), 'a string body is returned as is');
    assert_equal(null, al_field($reader->read(11), 'body'), 'no body in the payload: body is null');
    assert_true(is_array($reader->read(11)), 'a document without a body still parses');
    assert_equal(null, al_field($reader->read(12), 'body'), 'an integer body is null');
    assert_true(is_array($reader->read(12)), 'a document with an integer body still parses (additive, not a rejection)');
    assert_equal(null, al_field($reader->read(13), 'body'), 'an array body is null');
    assert_true(is_array($reader->read(13)), 'a document with an array body still parses');
    assert_equal('', al_field($reader->read(14), 'body'), 'an empty string body stays the empty string');
    assert_equal(false, $reader->failed(), 'no read failed');
    $full = $reader->read(15);
    assert_equal(['body', 'children', 'comments', 'id', 'parent', 'state', 'title'], al_keys($full), 'the parsed keys are the existing ones plus body');
    assert_equal(['id' => 10, 'state' => 'OPEN'], al_field($full, 'parent'), 'parent is unchanged');
    assert_equal([['id' => 16, 'state' => 'OPEN']], al_field($full, 'children'), 'children are unchanged');
    assert_equal(1, count((array)al_field($full, 'comments')), 'comments are unchanged');
    assert_equal('Body 15', al_field($reader->cached(15), 'body'), 'cached() carries body too');
});

// ---------------------------------------------------------------------------------------------------------------------
al_group('C2 shape: no owner', static function (): void {
    al_fresh();
    plan("Plan body\nAuto-continue: on");
    $reply = gate(900, [], gdeps());
    if (!ok_reply($reply, 'no owner')) {
        return;
    }
    assert_equal(GATE_OK_KEYS, al_keys($reply), 'keys are exactly ok, plan_id, owner, next_step, auto_continue, warnings');
    assert_equal(900, $reply['plan_id'], 'plan_id is the plan');
    assert_equal(null, $reply['owner'], 'owner is null');
    assert_equal(['id', 'title'], al_keys($reply['next_step']), 'next_step has exactly id and title');
    assert_equal(902, al_field($reply['next_step'], 'id'), 'next_step is the first OPEN child (901 is CLOSED)');
    $title = al_field($reply['next_step'], 'title');
    assert_true($title === null || is_string($title), 'next_step.title is a string or null');
    assert_equal(true, $reply['auto_continue'], 'auto_continue reflects the plan body');
    assert_equal([], $reply['warnings'], 'no warnings when wakes are readable');
    assert_true(in_array('900', al_reads(), true), 'the plan was read through the reader');
});

al_group('C2 plan unreadable -> dibs_unreadable', static function (): void {
    $cases = [
        'no entry for the plan' => static fn () => al_dibs([]),
        'step command exits non-zero' => static fn () => al_dibs([900 => ['exit' => 1]]),
        'malformed output' => static fn () => al_dibs([900 => ['raw' => 'not json']]),
        'wrong id in payload' => static fn () => al_dibs([900 => al_doc(901)]),
        'step command unset' => static fn () => al_dibs_off(),
    ];
    foreach ($cases as $label => $setup) {
        al_fresh();
        $setup();
        $reply = gate(900, [], gdeps([sess('cc-a', 902)]));
        assert_equal(false, al_field($reply, 'ok'), "{$label}: ok:false");
        assert_equal(GATE_FAIL_KEYS, al_keys($reply), "{$label}: keys are exactly ok, reason, message");
        assert_equal('dibs_unreadable', al_field($reply, 'reason'), "{$label}: reason dibs_unreadable");
        $m = al_field($reply, 'message');
        assert_true(is_string($m) && $m !== '', "{$label}: a non-empty message");
    }
});

// ---------------------------------------------------------------------------------------------------------------------
al_group('C2 rule 1: a CLOSED plan is kind closed, before anything else', static function (): void {
    al_fresh();
    plan("NEXT: Andres | merge\nAuto-continue: on", [], 'CLOSED');
    $reply = gate(900, [], gdeps([sess('cc-a', 902)], [wake(1, 'scheduled', 'Start task 902')]));
    if (ok_reply($reply, 'closed')) {
        assert_equal(OWNER_KEYS, al_keys($reply['owner']), 'owner keys are exactly kind, label, session_name');
        assert_equal('closed', kind_of($reply), 'kind closed even with a bound session, a wake and an Andres line');
    }
});

al_group('C2 rule 2: no OPEN child is kind finished', static function (): void {
    al_fresh();
    plan('NEXT: Andres | merge', [], 'OPEN', [901 => 'CLOSED', 902 => 'CLOSED']);
    $reply = gate(900, [], gdeps([sess('cc-a', 900)], [wake(1, 'scheduled', 'Start plan 900')]));
    if (ok_reply($reply, 'all closed')) {
        assert_equal('finished', kind_of($reply), 'every child CLOSED: kind finished, even with a session bound to the plan');
    }
    al_fresh();
    al_dibs([900 => al_doc(900, 'OPEN', null, [], [], 'No children yet')]);
    $reply = gate(900, [], gdeps());
    if (ok_reply($reply, 'no children')) {
        assert_equal('finished', kind_of($reply), 'a plan with no children at all: kind finished');
    }
});

al_group('C2 rule 3: a tracked session bound to the plan or an OPEN child', static function (): void {
    al_fresh();
    plan('NEXT: Andres | merge');
    $wakes = [wake(1, 'scheduled', 'Start task 903')];

    $reply = gate(900, [], gdeps([sess('cc-a', 903)], $wakes));
    if (ok_reply($reply, 'bound to child')) {
        assert_equal('session', kind_of($reply), 'a session on OPEN child 903 owns the plan, before a wake or an Andres line');
        assert_equal('cc-a', al_field($reply['owner'], 'session_name'), 'session_name is the session');
        assert_true(is_string(al_field($reply['owner'], 'label')) && al_field($reply['owner'], 'label') !== '', 'label is a non-empty string');
    }

    $reply = gate(900, [], gdeps([sess('cc-p', 900)]));
    assert_equal('session', kind_of($reply), 'a session bound to the plan id itself owns it');

    $reply = gate(900, [], gdeps([sess('cc-b', 902), sess('cc-a', 903), sess('cc-c', 902)]));
    assert_equal('cc-a', al_field(al_field($reply, 'owner'), 'session_name'), 'several bound sessions: the first by name wins');

    $reply = gate(900, [], gdeps([sess('cc-closed', 901)]));
    assert_equal('andres', kind_of($reply), 'a session on CLOSED child 901 does not own the plan: the Andres line decides');

    $reply = gate(900, ['cc-a'], gdeps([sess('cc-a', 903)]));
    assert_true(kind_of($reply) !== 'session', 'an excluded session is not an owner');

    $reply = gate(900, ['cc-a'], gdeps([sess('cc-a', 903), sess('cc-z', 902)]));
    assert_equal('cc-z', al_field(al_field($reply, 'owner'), 'session_name'), 'with the first excluded the next bound session owns it');

    $reply = gate(900, [], gdeps([sess('cc-none', null), sess('cc-other', 555)]));
    assert_true(kind_of($reply) !== 'session', 'sessions with no task or an unrelated task do not own it');
});

al_group('C2 rule 4: wakes', static function (): void {
    al_fresh();
    plan('NEXT: Andres | merge');

    foreach (['scheduled', 'running'] as $state) {
        $reply = gate(900, [], gdeps([], [wake(7, $state, 'Resume and finish task 903 please')]));
        assert_equal('wake', kind_of($reply), "a {$state} start wake naming OPEN child 903 owns the plan (before the Andres line)");
    }
    $reply = gate(900, [], gdeps([], [wake(7, 'scheduled', 'Continue plan 900 from the handoff')]));
    assert_equal('wake', kind_of($reply), 'a start wake naming the plan id owns it');

    $reply = gate(900, [], gdeps([], [wake(7, 'overdue', 'Start task 903')]));
    assert_true(kind_of($reply) !== 'wake', 'an overdue wake does not own the plan');
    $reply = gate(900, [], gdeps([], [wake(7, 'scheduled', 'Start task 901')]));
    assert_true(kind_of($reply) !== 'wake', 'a wake naming only CLOSED child 901 does not own the plan');
    $reply = gate(900, [], gdeps([], [wake(7, 'scheduled', 'Start task 555')]));
    assert_true(kind_of($reply) !== 'wake', 'a wake naming an unrelated task does not own the plan');

    $reply = gate(900, ['cc-me'], gdeps([sess('cc-me', 902, 'conv-me')], [wake(8, 'scheduled', 'continue', 'resume', 'conv-me')]));
    assert_true(kind_of($reply) !== 'wake', 'a wake on the conversation of an EXCLUDED session does not own the plan (R5: only sessions not excluded count)');
    $reply = gate(900, [], gdeps([sess('cc-x', 555, 'conv-x')], [wake(8, 'scheduled', 'continue', 'resume', 'conv-x')]));
    assert_true(kind_of($reply) !== 'wake', 'a wake on the conversation of a session bound elsewhere does not own it');
    $reply = gate(900, [], gdeps([], [wake(8, 'scheduled', 'continue', 'resume', 'conv-untracked')]));
    assert_true(kind_of($reply) !== 'wake', 'a wake on an untracked conversation does not own it');

    $reply = gate(900, [], gdeps([sess('cc-a', 903)], [wake(9, 'scheduled', 'Start task 903')]));
    assert_equal('session', kind_of($reply), 'a session outranks a wake');
});

al_group('C2 rule 4: unreadable wakes are skipped with a warning', static function (): void {
    al_fresh();
    plan('NEXT: Andres | merge');
    $reply = gate(900, [], gdeps([], null));
    if (ok_reply($reply, 'wakes null')) {
        assert_true(in_array('wakes unreadable', $reply['warnings'], true), "warnings has 'wakes unreadable'");
        assert_equal('andres', kind_of($reply), 'the gate goes on to the next rule');
    }
    al_fresh();
    plan('Plain body');
    $reply = gate(900, [], gdeps([], null));
    if (ok_reply($reply, 'wakes null, no line')) {
        assert_equal(null, $reply['owner'], 'no owner when nothing else matches');
        assert_true(in_array('wakes unreadable', $reply['warnings'], true), 'the warning is kept on a no-owner reply');
    }
});

al_group('C2 rule 5: a NEXT: line naming Andres in its first segment', static function (): void {
    $now = time();
    $cases = [
        ['NEXT: Andres | merge the PR', [], 'andres', 'Andres | merge the PR', 'body line naming Andres first'],
        ["Intro\nNEXT: ask andres to approve | then step 3", [], 'andres', 'ask andres to approve | then step 3', 'case-insensitive'],
        ['NEXT: implement step 3 | then ask Andres', [], null, null, 'Andres only after the first |'],
        ['NEXT: send to Andresito | x', [], null, null, 'Andresito is not Andres (word boundary)'],
        ["NEXT: Andres | old\nmore\nNEXT: implement step 3", [], null, null, 'the LAST body NEXT: line counts'],
        ["NEXT: implement\nNEXT: Andres | review", [], 'andres', 'Andres | review', 'the last body line names Andres'],
        ['NEXT: Andres | from body', [al_comment(1, "Handoff: step done\nNEXT: implement step 3", $now - 60)], null, null, 'the newest Handoff: NEXT: overrides the body'],
        ['NEXT: implement', [al_comment(1, "Handoff: older\nNEXT: Andres | old", $now - 600), al_comment(2, "Handoff: newer\nNEXT: Andres | approve the merge", $now - 60)], 'andres', 'Andres | approve the merge', 'the newest Handoff: comment wins'],
        ['NEXT: implement', [al_comment(1, "Handoff: newer\nNEXT: carry on", $now - 60), al_comment(2, "Handoff: older\nNEXT: Andres | old", $now - 600)], null, null, 'an older Handoff naming Andres is ignored'],
        ['NEXT: Andres | from body', [al_comment(1, "Note\nNEXT: implement", $now - 60)], 'andres', 'Andres | from body', 'a comment that is not a Handoff: is ignored'],
    ];
    foreach ($cases as [$body, $comments, $kind, $label, $what]) {
        al_fresh();
        plan($body, $comments);
        $reply = gate(900, [], gdeps());
        if (!ok_reply($reply, $what)) {
            continue;
        }
        assert_equal($kind, kind_of($reply), "{$what}: owner kind " . var_export($kind, true));
        if ($label !== null) {
            assert_equal($label, al_field($reply['owner'], 'label'), "{$what}: label is the NEXT line");
        }
    }

    al_fresh();
    plan('NEXT: Andres | merge');
    assert_equal('wake', kind_of(gate(900, [], gdeps([], [wake(1, 'running', 'Start task 902')]))), 'a wake outranks the Andres line');
});

al_group('C2 rule 6: no owner, next step and auto-continue', static function (): void {
    $cases = [
        ["Plan\nAuto-continue: on", true, 'one on line'],
        ["Plan\nAuto-continue: off", false, 'an off line'],
        ["Plan\nAuto-continue: on\nAuto-continue: off", false, 'on and off'],
        ["Plan\nAuto-continue: on\nlater\nAuto-continue: on", true, 'two on lines'],
        ["Plan\n```\nAuto-continue: on\n```", false, 'only a fenced on line'],
        ["Plan\n```\nAuto-continue: off\n```\nAuto-continue: on", true, 'a fenced off line is ignored'],
        ['Plan without the line', false, 'no line'],
        ["Plan\nAuto-continue: on please", false, 'a value other than on'],
        [42, false, 'a non-string body'],
    ];
    foreach ($cases as [$body, $expected, $what]) {
        al_fresh();
        plan($body);
        $reply = gate(900, [], gdeps());
        if (!ok_reply($reply, $what)) {
            continue;
        }
        assert_equal(null, $reply['owner'], "{$what}: owner null");
        assert_equal(902, al_field($reply['next_step'], 'id'), "{$what}: next_step is 902");
        assert_equal($expected, $reply['auto_continue'], "{$what}: auto_continue " . var_export($expected, true));
    }

    al_fresh();
    plan('Plan', [], 'OPEN', [901 => 'CLOSED', 905 => 'OPEN', 903 => 'OPEN']);
    assert_equal(905, al_field(al_field(gate(900, [], gdeps()), 'next_step'), 'id'), 'next_step is the first OPEN child in the plan order, not the lowest id');
});

al_group('C2 FlowService::auto_continue_on', static function (): void {
    if (!is_callable([FlowService::class, 'auto_continue_on'])) {
        assert_true(false, 'FlowService::auto_continue_on is a public static method');
        return;
    }
    foreach ([
        ["Auto-continue: on", true],
        ["x\nAuto-continue: on\ny", true],
        ["Auto-continue: off", false],
        ["Auto-continue: on\nAuto-continue: off", false],
        ["```\nAuto-continue: on\n```", false],
        ["```\nAuto-continue: off\n```\nAuto-continue: on", true],
        ['', false],
        ['no setting', false],
        ['Auto-continue agents: claude', false],
    ] as [$body, $expected]) {
        assert_equal($expected, FlowService::auto_continue_on($body), 'auto_continue_on(' . json_encode($body) . ')');
    }
});

al_group('C2 default deps: SidecarStore sessions and the live wake list', static function (): void {
    al_fresh();
    plan('Plain body');
    al_seed('cc-live', 'conv-live', ['task' => 903]);
    al_seed('cc-other', 'conv-other', ['task' => 555]);
    $reply = gate(900);
    if (ok_reply($reply, 'default deps')) {
        assert_equal('session', kind_of($reply), 'a tracked sidecar with task_id 903 owns the plan');
        assert_equal('cc-live', al_field($reply['owner'], 'session_name'), 'that session is named');
    }
    $reply = gate(900, ['cc-live']);
    if (ok_reply($reply, 'default deps, excluded')) {
        assert_equal(null, $reply['owner'], 'excluding it leaves no owner');
        assert_true(in_array('wakes unreadable', $reply['warnings'], true), 'the live wake list is unreadable here, so it is warned');
    }
    assert_equal(['cc-live' => 903, 'cc-other' => 555], array_intersect_key(SidecarStore::tasks_by_session(), ['cc-live' => 1, 'cc-other' => 1]), 'fixture: sidecar task ids are stored');
});

al_group('C2b default deps: inferred task for a sidecar with no task_id', static function (): void {
    al_fresh();
    plan('Plain body');
    al_seed('cc-ev', 'conv-ev', ['task' => null, 'task_events' => [['555', time() - 100], ['903', time() - 10]]]);
    $reply = gate(900);
    assert_equal(['session', 'cc-ev'], [kind_of($reply), al_field(al_field($reply, 'owner'), 'session_name')], 'no sidecar task: its own newest task event (903) owns the plan');

    al_fresh();
    plan('Plain body');
    al_seed('cc-src', 'conv-src', ['task' => 903]);
    al_seed('cc-recv', 'conv-recv', ['task' => null]);
    SidecarStore::set_rotation('cc-recv', 'cc-src', null);
    SidecarStore::delete_sidecar('cc-src', 'removed');
    $reply = gate(900);
    assert_equal(['session', 'cc-recv'], [kind_of($reply), al_field(al_field($reply, 'owner'), 'session_name')], 'a rotation receiver with no event inherits the source ledger task_id after the source sidecar is gone');

    al_fresh();
    plan('Plain body');
    al_seed('cc-src', 'conv-src', ['task' => null, 'task_events' => [['902', time() - 10]]]);
    al_seed('cc-recv', 'conv-recv', ['task' => null]);
    SidecarStore::set_rotation('cc-recv', 'cc-src', null);
    SidecarStore::delete_sidecar('cc-src', 'removed');
    $reply = gate(900);
    assert_equal(['session', 'cc-recv'], [kind_of($reply), al_field(al_field($reply, 'owner'), 'session_name')], 'with no source task_id the source newest task event is inherited');

    al_fresh();
    plan('Plain body');
    al_seed('cc-side', 'conv-side', ['task' => 555, 'task_events' => [['903', time() - 10]]]);
    $reply = gate(900);
    assert_equal(null, al_field($reply, 'owner'), 'a sidecar task_id (555) wins over a task event naming 903: no owner');

    al_fresh();
    plan('Plain body');
    al_seed('cc-src', 'conv-src', ['task' => null]);
    al_seed('cc-recv', 'conv-recv', ['task' => null]);
    SidecarStore::set_rotation('cc-recv', 'cc-src', null);
    SidecarStore::delete_sidecar('cc-src', 'removed');
    $reply = gate(900);
    assert_equal(null, al_field($reply, 'owner'), 'a receiver whose source has no task is not an owner');

    al_fresh();
    plan('Plain body');
    al_seed('cc-ev', 'conv-ev', ['task' => null, 'task_events' => [['903', time() - 10]]]);
    $reply = gate(900, ['cc-ev']);
    assert_equal(null, al_field($reply, 'owner'), 'an excluded session with an inferred task is still not an owner');
});

// ---------------------------------------------------------------------------------------------------------------------
// Review addendum R5.
//
// Intent: a session that asked to be archived (finish_requested_at) or is kept for reuse (kept_at) is finished, so it is
// not a session owner; a wake bound to the conversation of a bound session counts only when that session is not
// excluded and has no finish_requested_at (a kept session's wake still counts). Two finished siblings therefore do not
// own each other's plan. Session rows carry finish_requested_at and kept_at (SidecarStore::task_bindings); absent keys
// mean not set.
// ---------------------------------------------------------------------------------------------------------------------
/** @return array<string, mixed> */
function fsess(string $name, ?int $task, ?int $finish = null, ?int $kept = null): array
{
    return sess($name, $task) + ['finish_requested_at' => $finish, 'kept_at' => $kept];
}

al_group('R5 finished and kept sessions are not owners', static function (): void {
    al_fresh();
    plan('Plain body');
    $reply = gate(900, [], gdeps([fsess('cc-a', 903, time() - 10)]));
    assert_equal(null, al_field($reply, 'owner'), 'a session with finish_requested_at is not an owner');
    $reply = gate(900, [], gdeps([fsess('cc-a', 903, null, time() - 10)]));
    assert_equal(null, al_field($reply, 'owner'), 'a kept session is not an owner');
    $reply = gate(900, [], gdeps([fsess('cc-a', 903, time() - 10), fsess('cc-b', 902, null, time() - 10)]));
    assert_equal(null, al_field($reply, 'owner'), 'two finished siblings do not own each other\'s plan');
    $reply = gate(900, [], gdeps([fsess('cc-a', 903, time() - 10), fsess('cc-b', 902)]));
    assert_equal('cc-b', al_field(al_field($reply, 'owner'), 'session_name'), 'a live sibling still owns it');
    $reply = gate(900, [], gdeps([fsess('cc-a', 900, time() - 10)]));
    assert_equal(null, al_field($reply, 'owner'), 'also for a session bound to the plan id itself');
    $reply = gate(900, [], gdeps([sess('cc-a', 903)]));
    assert_equal('cc-a', al_field(al_field($reply, 'owner'), 'session_name'), 'rows without the new keys are live sessions');
});

al_group('R5 wake matching by conversation', static function (): void {
    al_fresh();
    plan('Plain body');
    $wakes = [wake(8, 'scheduled', 'continue', 'resume', 'conv-cc-a')];
    $reply = gate(900, [], gdeps([fsess('cc-a', 903, time() - 10)], $wakes));
    assert_true(kind_of($reply) !== 'wake', 'a wake on the conversation of a session with finish_requested_at does not own the plan');
    $reply = gate(900, ['cc-a'], gdeps([fsess('cc-a', 903)], $wakes));
    assert_true(kind_of($reply) !== 'wake', 'nor one on the conversation of an excluded session');
    $reply = gate(900, [], gdeps([fsess('cc-a', 903, null, time() - 10)], $wakes));
    assert_equal('wake', kind_of($reply), 'a wake on the conversation of a kept session still owns the plan');
    $reply = gate(900, [], gdeps([fsess('cc-a', 903)], $wakes));
    assert_equal('session', kind_of($reply), 'a live session outranks its wake');
    $reply = gate(900, [], gdeps([fsess('cc-a', 903, time() - 10)], [wake(9, 'scheduled', 'Start task 903')]));
    assert_equal('wake', kind_of($reply), 'a wake naming the open child still owns the plan, whoever is bound');
});

al_group('R5 default deps read the flags from the sidecars', static function (): void {
    al_fresh();
    plan('Plain body');
    al_seed('cc-fin', 'conv-fin', ['task' => 903]);
    al_seed('cc-kept', 'conv-kept', ['task' => 902]);
    SidecarStore::set_finish_requested('cc-fin', time() - 10, 'conv-fin');
    al_call(SidecarStore::class, 'set_kept', ['cc-kept', time() - 10]);
    $reply = gate(900);
    if (ok_reply($reply, 'default deps, finished and kept')) {
        assert_equal(null, $reply['owner'], 'a finish-requested and a kept sidecar own nothing');
    }
    al_seed('cc-live', 'conv-live', ['task' => 902]);
    $reply = gate(900);
    assert_equal('cc-live', al_field(al_field($reply, 'owner'), 'session_name'), 'a live sidecar on the same plan owns it');

    $wakes = static fn (): array => [wake(8, 'scheduled', 'continue', 'resume', 'conv-kept'), wake(9, 'scheduled', 'continue', 'resume', 'conv-fin')];
    al_fresh();
    plan('Plain body');
    al_seed('cc-fin', 'conv-fin', ['task' => 903]);
    SidecarStore::set_finish_requested('cc-fin', time() - 10, 'conv-fin');
    $reply = gate(900, [], ['wakes' => static fn (): array => [wake(9, 'scheduled', 'continue', 'resume', 'conv-fin')]]);
    assert_true(kind_of($reply) !== 'wake', 'default sessions: a wake on a finish-requested conversation does not own the plan');
    al_seed('cc-kept', 'conv-kept', ['task' => 902]);
    al_call(SidecarStore::class, 'set_kept', ['cc-kept', time() - 10]);
    $reply = gate(900, [], ['wakes' => $wakes]);
    assert_equal('wake', kind_of($reply), 'default sessions: a wake on a kept conversation owns the plan');
});

test_exit();
