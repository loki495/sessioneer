<?php

declare(strict_types=1);

/**
 * Phase 3 (dashboard Inbox), host side: HostAgent\Services\InboxService::classify() and ::project_of(), pure
 * functions with no store or process behind them. Written before the implementation, from the Contract only.
 * Intent notes per group:
 *  - buckets: the six buckets are tried in the Contract's order and the first match wins, so every pair that
 *    could overlap is pinned in both directions (a pending prompt beats working, working beats a problem, a
 *    problem beats waiting, waiting beats ready-for-you, anything unrecognised is idle);
 *  - since: a pending prompt is timed by the wait time the host observed, a status-line wait by the stamp of
 *    the status line, every other bucket by activity; a missing wait time degrades to activity (Contract 9, 11.1);
 *  - flow: the decision is the row's `flow`, else `offer.decision` (Contract 13.1);
 *  - blocks/shape: classify copies the blocks count it is given and returns exactly the six documented keys;
 *  - project: the `project <label>` tag wins (an empty one is ignored), then the last segment of the working
 *    directory (trailing slashes ignored; "/" or empty is `other`), then `other`;
 *    key is the lower-cased label;
 *  - unread: only for a conversation whose newest entry is the agent's, never viewed or active since viewed;
 *  - changes: the record fields stamped after the view, in the Contract's fixed order, `task` never included.
 * Assumptions not stated by the Contract are listed in the result report, not asserted here.
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/lib/assert.php';

use HostAgent\Services\InboxService;

if (!class_exists(InboxService::class)) {
    echo "  FAIL: HostAgent\\Services\\InboxService does not exist yet\n";
    $GLOBALS['__sessioneer_test_failures']++;
    test_exit();
}

/** A listed row that is idle, quiet and read; every test overrides only what it is about. */
function ib_row(array $over = []): array
{
    return $over + [
        'name' => 's1', 'agent_session_id' => 'conv-1', 'activity' => 9800, 'working' => false,
        'blocked_reason' => null, 'last_turn_error' => null, 'quota_exhausted' => null,
        'waiting_on' => [], 'pending_wake' => null, 'flow' => null, 'tags' => [],
        'workdir' => '/home/u/www/alpha', 'kind' => 'user',
        'last_message' => ['role' => 'user', 'line' => 3],
    ];
}

function ib_state(string $text, int $at = 9000): array
{
    return ['state' => ['value' => $text, 'at' => $at]];
}

function ib_bucket(array $row, array $record = [], ?array $seen = null, ?int $waitSince = null, int $blocks = 0): string
{
    $out = InboxService::classify($row, $record, $seen, $waitSince, $blocks);

    return is_array($out) ? (string)($out['bucket'] ?? 'missing') : 'not an array';
}

echo "Shape\n";
$out = InboxService::classify(ib_row(['blocked_reason' => 'Allow Bash?']), [], null, 8000, 2);
$keys = array_keys($out);
sort($keys);
assert_equal(['blocks', 'bucket', 'changes', 'other_kinds', 'project', 'since', 'unread', 'waits'], $keys, 'classify returns exactly bucket, since, blocks, project, unread, changes, waits, other_kinds');
assert_equal(2, $out['blocks'], 'blocks is the count it was given');
assert_equal(['key' => 'alpha', 'label' => 'alpha'], $out['project'], 'project is {key, label}');
assert_equal(true, is_bool($out['unread']), 'unread is a boolean');
assert_equal([], $out['changes'], 'changes is a list');
assert_equal($out, InboxService::classify(ib_row(['blocked_reason' => 'Allow Bash?']), [], null, 8000, 2), 'the same input classifies the same way twice');
$bare = InboxService::classify(['working' => false], [], null, null, 0);
assert_equal('idle', $bare['bucket'] ?? null, 'a row with almost no keys is idle');
assert_true(array_key_exists('since', $bare) && $bare['since'] === null, 'and has a null since when it has no activity either');
assert_equal(0, $bare['blocks'] ?? null, 'blocks 0');
assert_equal(['key' => 'other', 'label' => 'other'], $bare['project'] ?? null, 'and project other');
assert_equal(false, $bare['unread'] ?? null, 'and is not unread');

echo "Buckets: the Contract's examples\n";
assert_equal('needs_prompt', ib_bucket(ib_row(['blocked_reason' => 'Allow Bash?', 'working' => false]), [], null, 8000), 'a pending prompt is needs_prompt');
assert_equal('needs_decide', ib_bucket(ib_row(), ib_state('Waiting on Andres: pick a name')), 'idle and "Waiting on Andres:" is needs_decide (legacy phrase)');
assert_equal('running', ib_bucket(ib_row(['working' => true]), ib_state('Waiting on Andres: x')), 'working with a status-line wait is running');
assert_equal('problem', ib_bucket(ib_row(['last_turn_error' => 'Prompt not sent: held by a hook'])), 'a turn error is a problem');
assert_equal('your_move', ib_bucket(ib_row(), ib_state('All planned work is done.', 9500)), '"All planned work is done." is your_move');
assert_equal('idle', ib_bucket(ib_row(), []), 'nothing recorded is idle');

echo "Buckets: each rule on its own\n";
assert_equal('running', ib_bucket(ib_row(['working' => true])), 'working is running');
assert_equal('problem', ib_bucket(ib_row(['quota_exhausted' => true])), 'quota_exhausted true is a problem');
assert_equal('idle', ib_bucket(ib_row(['quota_exhausted' => false])), 'quota_exhausted false is not');
assert_equal('idle', ib_bucket(ib_row(['quota_exhausted' => null, 'last_turn_error' => ''])), 'null quota and an empty error are not problems');
assert_equal('idle', ib_bucket(ib_row(['blocked_reason' => ''])), 'an empty blocked_reason is not a pending prompt');
assert_equal('waiting', ib_bucket(ib_row(), ib_state('Waiting on other work: the build')), '"Waiting on other work:" is waiting');
assert_equal('waiting', ib_bucket(ib_row(['waiting_on' => [['name' => 'w1', 'state' => 'live', 'since' => 9000]]])), 'a live waiting_on entry is waiting');
assert_equal('idle', ib_bucket(ib_row(['waiting_on' => [['name' => 'w1', 'state' => 'ended', 'since' => 9000]]])), 'an ended waiting_on entry is not');
assert_equal('waiting', ib_bucket(ib_row(['waiting_on' => [['name' => 'w1', 'state' => 'ended', 'since' => 9000], ['name' => 'w2', 'state' => 'live', 'since' => 9100]]])), 'one live entry among ended ones is enough');
assert_equal('waiting', ib_bucket(ib_row(['pending_wake' => ['count' => 1, 'next_at' => 12000, 'next_at_local' => 'x']])), 'a pending wake-up is waiting');
assert_equal('waiting', ib_bucket(ib_row(['flow' => ['state' => 'PARK']])), 'a flow decision PARK is waiting');
assert_equal('waiting', ib_bucket(ib_row(['flow' => ['state' => 'WAIT']])), 'a flow decision WAIT is waiting');
assert_equal('your_move', ib_bucket(ib_row(['flow' => ['state' => 'ROTATE']])), 'a flow decision ROTATE is your_move');
assert_equal('idle', ib_bucket(ib_row(['flow' => ['state' => 'OK']])), 'any other flow state is idle');
assert_equal('waiting', ib_bucket(ib_row(['flow' => null, 'offer' => ['decision' => 'PARK']])), 'with no flow, offer.decision PARK is waiting (Contract 13.1)');
assert_equal('waiting', ib_bucket(ib_row(['offer' => ['decision' => 'WAIT']])), 'a row with no flow key at all: offer.decision WAIT is waiting');
assert_equal('your_move', ib_bucket(ib_row(['flow' => null, 'offer' => ['decision' => 'ROTATE']])), 'offer.decision ROTATE is your_move');
assert_equal('idle', ib_bucket(ib_row(['flow' => null, 'offer' => ['decision' => 'OK']])), 'any other offer decision is idle');
assert_equal('waiting', ib_bucket(ib_row(['flow' => null, 'offer' => ['decision' => ['state' => 'PARK']]])), 'the real object shape: offer.decision {state: PARK} is waiting');
assert_equal('your_move', ib_bucket(ib_row(['offer' => ['decision' => ['state' => 'ROTATE']]])), 'the real object shape: offer.decision {state: ROTATE} is your_move');
assert_equal('idle', ib_bucket(ib_row(['flow' => null, 'offer' => ['decision' => ['state' => 'GO']]])), 'the real object shape: any other offer.decision state is idle');
assert_equal('idle', ib_bucket(ib_row(['flow' => null, 'offer' => null])), 'no flow and no offer is idle');
assert_equal('idle', ib_bucket(ib_row(['flow' => ['state' => 'OK'], 'offer' => ['decision' => 'PARK']])), 'the row flow wins when it is set: offer.decision is only the fallback');
assert_equal('waiting', ib_bucket(ib_row(['flow' => ['state' => 'PARK'], 'offer' => ['decision' => 'ROTATE']])), 'and the other way round');
foreach (['Safe to archive this session.', 'All planned work is done.', 'Continue in this session: finish the tests', 'Continue in a different session: the infra one'] as $line) {
    assert_equal('your_move', ib_bucket(ib_row(), ib_state($line)), "status line \"{$line}\" is your_move");
}
assert_equal('idle', ib_bucket(ib_row(), ib_state('Mostly done, I think')), 'a free-text state is idle');
assert_equal('idle', ib_bucket(ib_row(), ['goal' => ['value' => 'Waiting on Andres: x', 'at' => 9000]]), 'only the state field counts, not the goal');

echo "Buckets: the order of the rules\n";
assert_equal('needs_prompt', ib_bucket(ib_row(['blocked_reason' => 'Allow?', 'working' => true]), [], null, 8000), 'a pending prompt beats working');
assert_equal('needs_prompt', ib_bucket(ib_row(['blocked_reason' => 'Allow?', 'last_turn_error' => 'x', 'quota_exhausted' => true]), [], null, 8000), 'a pending prompt beats a problem');
assert_equal('needs_decide', ib_bucket(ib_row(['last_turn_error' => 'x']), ib_state('Waiting on Andres: pick')), 'a legacy status-line wait beats a problem');
assert_equal('needs_decide', ib_bucket(ib_row(['pending_wake' => ['count' => 1]]), ib_state('Waiting on Andres: pick')), 'a legacy status-line wait beats a wake-up');
assert_equal('needs_decide', ib_bucket(ib_row(['waiting_on' => [['name' => 'w', 'state' => 'live', 'since' => 1]]]), ib_state('Waiting on Andres: pick')), 'and a live waiting_on entry');
assert_equal('running', ib_bucket(ib_row(['working' => true, 'last_turn_error' => 'x'])), 'working beats a problem');
assert_equal('running', ib_bucket(ib_row(['working' => true, 'quota_exhausted' => true])), 'working beats quota exhausted');
assert_equal('running', ib_bucket(ib_row(['working' => true, 'pending_wake' => ['count' => 1]]), ib_state('All planned work is done.')), 'working beats waiting and ready-for-you');
assert_equal('problem', ib_bucket(ib_row(['last_turn_error' => 'x']), ib_state('Waiting on other work: x')), 'a problem beats a "Waiting on other work:" line');
assert_equal('problem', ib_bucket(ib_row(['quota_exhausted' => true, 'pending_wake' => ['count' => 1]])), 'a problem beats a pending wake-up');
assert_equal('problem', ib_bucket(ib_row(['last_turn_error' => 'x']), ib_state('All planned work is done.')), 'a problem beats ready-for-you');
assert_equal('waiting', ib_bucket(ib_row(['pending_wake' => ['count' => 1]]), ib_state('All planned work is done.')), 'waiting beats ready-for-you (wake-up)');
assert_equal('waiting', ib_bucket(ib_row(['waiting_on' => [['name' => 'w', 'state' => 'live', 'since' => 1]]]), ib_state('Safe to archive this session.')), 'waiting beats ready-for-you (live waiting_on)');
assert_equal('waiting', ib_bucket(ib_row(['flow' => ['state' => 'ROTATE'], 'pending_wake' => ['count' => 1]])), 'waiting beats a ROTATE decision');
assert_equal('waiting', ib_bucket(ib_row(['flow' => ['state' => 'PARK']]), ib_state('All planned work is done.')), 'a PARK decision beats a "done" status line');

echo "Needs split: each Waiting on Andres phrase has its bucket\n";
assert_equal('needs_run', ib_bucket(ib_row(), ib_state('Waiting on Andres to run: the migration')), '"Waiting on Andres to run:" is needs_run');
assert_equal('needs_review', ib_bucket(ib_row(), ib_state('Waiting on Andres to review: the diff')), '"Waiting on Andres to review:" is needs_review');
assert_equal('needs_decide', ib_bucket(ib_row(), ib_state('Waiting on Andres to decide: which branch')), '"Waiting on Andres to decide:" is needs_decide');
assert_equal('needs_decide', ib_bucket(ib_row(), ib_state('Waiting on Andres: which branch')), 'the legacy "Waiting on Andres:" is needs_decide');
assert_equal('needs_prompt', ib_bucket(ib_row(['blocked_reason' => 'Allow?']), [], null, 8000), 'a pending prompt is needs_prompt');
foreach (['Waiting on Andres to run:', 'Waiting on Andres to review:', 'Waiting on Andres to decide:'] as $phrase) {
    assert_equal('idle', ib_bucket(ib_row(), ib_state($phrase)), "\"{$phrase}\" with no text after it is not a wait");
    assert_equal('idle', ib_bucket(ib_row(), ib_state($phrase . '   ')), "\"{$phrase}\" followed only by spaces is not a wait");
}
assert_equal('idle', ib_bucket(ib_row(), ib_state('Waiting on Andres:')), 'the legacy phrase with no text is not a wait either');
assert_equal('idle', ib_bucket(ib_row(), ib_state('Waiting on Andres to ponder: x')), 'an unknown kind is not a wait');

echo "Needs split: precedence\n";
$prompt = ib_row(['blocked_reason' => 'Allow?']);
foreach (['run' => 'Waiting on Andres to run: x', 'review' => 'Waiting on Andres to review: x', 'decide' => 'Waiting on Andres to decide: x'] as $kind => $line) {
    assert_equal('needs_prompt', ib_bucket($prompt, ib_state($line), null, 8000), "a pending prompt beats a {$kind} wait");
    assert_equal('needs_prompt', ib_bucket(ib_row(['working' => true]), ib_state($line) + ['asks' => ['value' => [['id' => 'a', 'question' => 'Q?', 'options' => [], 'state' => 'open', 'asked_at' => 9050, 'updated_at' => 9050, 'closed_at' => null]], 'at' => 9100]]), "an open ask beats a {$kind} wait");
    assert_equal('needs_' . $kind, ib_bucket(ib_row(['last_turn_error' => 'x', 'pending_wake' => ['count' => 1]]), ib_state($line)), "a {$kind} wait beats a problem and a wake-up");
    assert_equal('running', ib_bucket(ib_row(['working' => true]), ib_state($line)), "a working session with a {$kind} status line is running");
}
$waits = static fn (array $over, string $text): array => InboxService::classify(ib_row($over), ib_state($text), null, 8000, 0);
assert_equal('needs_run', $waits([], "Waiting on Andres to run: a")['bucket'], 'a lone run wait is needs_run');

echo "Needs split: several waits on one card\n";
$rec = static fn (string $status, array $items): array => ib_state($status) + ['waiting_items' => ['value' => $items, 'at' => 9000]];
$out = InboxService::classify(ib_row(), $rec('Waiting on Andres to run: the migration', ['run: the migration', 'review: the diff', 'decide: which branch']), null, null, 0);
assert_equal('needs_run', $out['bucket'], 'run, review and decide open: the card is needs_run');
assert_equal([['kind' => 'run', 'text' => 'the migration'], ['kind' => 'review', 'text' => 'the diff'], ['kind' => 'decide', 'text' => 'which branch']], $out['waits'] ?? null, 'waits lists every open wait as {kind, text}, tag stripped');
$out = InboxService::classify(ib_row(), $rec('Waiting on Andres to review: the diff', ['review: the diff', 'which branch']), null, null, 0);
assert_equal('needs_review', $out['bucket'], 'review and an untagged line: needs_review');
assert_equal([['kind' => 'review', 'text' => 'the diff'], ['kind' => 'decide', 'text' => 'which branch']], $out['waits'] ?? null, 'an untagged line is a decide wait');
$out = InboxService::classify(ib_row(), $rec('Waiting on Andres to decide: x', ['x']), null, null, 0);
assert_equal([['kind' => 'decide', 'text' => 'x']], $out['waits'] ?? null, 'only untagged lines: one decide wait');
$out = InboxService::classify(ib_row(), $rec('Waiting on other work: CI', ['CI at noon']), null, null, 0);
assert_equal([], $out['waits'] ?? null, 'a Waiting on other work status has no Andres waits');
assert_equal([], InboxService::classify(ib_row(), [], null, null, 0)['waits'] ?? null, 'a card with nothing recorded has an empty waits list');

echo "Needs split: a prompt answered returns the card to the highest remaining kind\n";
$record = $rec('Waiting on Andres to review: the diff', ['review: the diff', 'decide: which branch']);
assert_equal('needs_prompt', ib_bucket(ib_row(['blocked_reason' => 'Allow?']), $record, null, 8000), 'with the prompt pending: needs_prompt');
assert_equal('needs_review', ib_bucket(ib_row(['blocked_reason' => null]), $record), 'prompt answered: needs_review (highest remaining)');
$prompted = InboxService::classify(ib_row(['blocked_reason' => 'Allow?']), $record, null, 8000, 0);
assert_equal([['kind' => 'review', 'text' => 'the diff'], ['kind' => 'decide', 'text' => 'which branch']], $prompted['waits'] ?? null, 'the prompt card still lists the open waits');
assert_equal('needs_decide', ib_bucket(ib_row(), $rec('Waiting on Andres to decide: which branch', ['decide: which branch'])), 'only a decide left: needs_decide');

echo "Needs split: highest kind among the phrase and every tagged line, and other_kinds\n";
$kinds = static fn (array $over, string $status, array $items): array => InboxService::classify(ib_row($over), $rec($status, $items), null, 8000, 0);
$out = $kinds([], 'Waiting on Andres to decide: x', ['run: the migration']);
assert_equal('needs_run', $out['bucket'], 'a decide phrase with a run: line is needs_run');
assert_equal(['decide'], $out['other_kinds'], 'other_kinds lists the kinds besides the bucket kind');
$out = $kinds([], 'Waiting on Andres to decide: x', ['review: the diff', 'x']);
assert_equal('needs_review', $out['bucket'], 'a decide phrase with a review: line is needs_review');
assert_equal(['decide'], $out['other_kinds'], 'review bucket with an untagged (decide) line: other_kinds is decide');
$out = $kinds([], 'Waiting on Andres to run: x', ['run: x', 'review: y', 'decide: z']);
assert_equal(['review', 'decide'], $out['other_kinds'], 'other_kinds is ordered run, review, decide');
$out = $kinds([], 'Waiting on Andres to review: x', ['decide: z', 'run: x']);
assert_equal('needs_run', $out['bucket'], 'a review phrase with run: and decide: lines is needs_run');
assert_equal(['review', 'decide'], $out['other_kinds'], 'the phrase kind counts as open: other_kinds is review, decide');
$out = $kinds([], 'Waiting on Andres to run: x', ['run: x']);
assert_equal([], $out['other_kinds'], 'one kind only: other_kinds is empty');
assert_equal([], InboxService::classify(ib_row(), [], null, null, 0)['other_kinds'] ?? null, 'nothing recorded: other_kinds is empty');
$out = $kinds(['blocked_reason' => 'Allow?'], 'Waiting on Andres to run: x', ['run: x', 'decide: z']);
assert_equal('needs_prompt', $out['bucket'], 'a prompt still wins over run and decide lines');
assert_equal(['run', 'decide'], $out['other_kinds'], 'with a prompt, other_kinds lists every open wait kind');
assert_equal([['kind' => 'run', 'text' => 'x'], ['kind' => 'decide', 'text' => 'z']], $out['waits'], 'and waits stays filled');
$out = $kinds(['blocked_reason' => 'Allow?'], 'Safe to archive this session.', []);
assert_equal([], $out['other_kinds'], 'a prompt with no waits: other_kinds is empty');

echo "Since\n";
assert_equal(8000, InboxService::classify(ib_row(['blocked_reason' => 'Allow?']), [], null, 8000, 0)['since'], 'a pending prompt is timed by the observed wait time');
assert_equal(8000, InboxService::classify(ib_row(['blocked_reason' => 'Allow?']), ib_state('Waiting on Andres: x', 9000), null, 8000, 0)['since'], 'a pending prompt beats the status line stamp for since');
assert_equal(9800, InboxService::classify(ib_row(['blocked_reason' => 'Allow?']), [], null, null, 0)['since'], 'no observed wait time degrades to activity (Contract 9)');
assert_equal(9000, InboxService::classify(ib_row(), ib_state('Waiting on Andres: pick a name', 9000), null, null, 0)['since'], 'a status-line wait is timed by the status line stamp');
assert_equal(9000, InboxService::classify(ib_row(), ib_state('Waiting on Andres: pick a name', 9000), null, 1234, 0)['since'], 'a leftover wait time is ignored when the session shows no pending prompt');
assert_equal(9800, InboxService::classify(ib_row(['working' => true]), ib_state('Waiting on Andres: x', 9000), null, 8000, 0)['since'], 'running is timed by activity');
assert_equal(9800, InboxService::classify(ib_row(), ib_state('All planned work is done.', 9500), null, null, 0)['since'], 'your_move is timed by activity, not the status line stamp');
assert_equal(9800, InboxService::classify(ib_row(['last_turn_error' => 'x']), [], null, null, 0)['since'], 'a problem is timed by activity');
assert_equal(9800, InboxService::classify(ib_row(['pending_wake' => ['count' => 1]]), [], null, null, 0)['since'], 'waiting is timed by activity');
assert_equal(9800, InboxService::classify(ib_row(), [], null, null, 0)['since'], 'idle is timed by activity');
assert_equal(null, InboxService::classify(ib_row(['activity' => null]), [], null, null, 0)['since'], 'no activity gives a null since');

echo "Blocks\n";
foreach ([0, 1, 7] as $n) {
    assert_equal($n, InboxService::classify(ib_row(), [], null, null, $n)['blocks'], "blocks {$n} is carried through");
}

echo "Project\n";
$project = static fn (array $row): array => InboxService::project_of($row);
assert_equal(['key' => 'breach check', 'label' => 'breach check'], $project(ib_row(['tags' => ['project breach check']])), 'tag "project breach check" gives label "breach check"');
assert_equal(['key' => 'beta', 'label' => 'Beta'], $project(ib_row(['tags' => ['urgent', 'project Beta', 'project Gamma']])), 'the first project tag wins, the label keeps its case, the key is lower-cased');
assert_equal(['key' => 'beta', 'label' => 'Beta'], $project(ib_row(['tags' => ['project Beta'], 'workdir' => '/x/y/other-dir'])), 'a project tag beats the working directory');
assert_equal(['key' => 'my-app', 'label' => 'My-App'], $project(ib_row(['tags' => [], 'workdir' => '/home/u/www/My-App'])), 'no tag: the last segment of the working directory');
assert_equal(['key' => 'alpha', 'label' => 'alpha'], $project(ib_row(['tags' => ['urgent', 'projects x', 'project']])), 'tags that only look like project tags do not count ("projects x", "project")');
assert_equal(['key' => 'alpha', 'label' => 'alpha'], $project(array_diff_key(ib_row(), ['tags' => 1])), 'a row with no tags key falls back to the directory');
assert_equal(['key' => 'other', 'label' => 'other'], $project(ib_row(['tags' => [], 'workdir' => null])), 'no tag and no directory: other');
assert_equal(['key' => 'other', 'label' => 'other'], $project(ib_row(['tags' => [], 'workdir' => ''])), 'an empty directory: other');
assert_equal(['key' => 'alpha', 'label' => 'alpha'], $project(ib_row(['tags' => ['project ', 'project   ']])), 'a "project " tag with nothing after it is ignored (Contract 11.1)');
assert_equal(['key' => 'beta', 'label' => 'Beta'], $project(ib_row(['tags' => ['project ', 'project Beta']])), 'and the next real project tag is used');
assert_equal(['key' => 'alpha', 'label' => 'alpha'], $project(ib_row(['tags' => [], 'workdir' => '/home/u/www/alpha/'])), 'a trailing slash on the working directory is ignored');
assert_equal(['key' => 'alpha', 'label' => 'alpha'], $project(ib_row(['tags' => [], 'workdir' => '/home/u/www/alpha//'])), 'also several trailing slashes');
assert_equal(['key' => 'other', 'label' => 'other'], $project(ib_row(['tags' => [], 'workdir' => '/'])), 'a working directory of "/" is other');
assert_equal($project(ib_row(['tags' => ['project Beta']])), InboxService::classify(ib_row(['tags' => ['project Beta']]), [], null, null, 0)['project'], 'classify reports the same project as project_of');

echo "Unread\n";
$assistant = ['role' => 'assistant', 'line' => 9];
$userLast = ['role' => 'user', 'line' => 9];
$unread = static fn (array $row, ?array $seen): mixed => InboxService::classify($row, [], $seen, null, 0)['unread'] ?? 'missing';
assert_equal(true, $unread(ib_row(['last_message' => $assistant]), null), 'never viewed with an agent entry: unread');
assert_equal(false, $unread(ib_row(['last_message' => $userLast]), null), 'never viewed but the newest entry is the user\'s own: read');
assert_equal(true, $unread(ib_row(['last_message' => $assistant, 'activity' => 9800]), ['at' => 9000, 'line' => 5]), 'activity after the view: unread');
assert_equal(false, $unread(ib_row(['last_message' => $assistant, 'activity' => 9800]), ['at' => 9800, 'line' => 9]), 'activity exactly at the view time: read');
assert_equal(false, $unread(ib_row(['last_message' => $assistant, 'activity' => 9800]), ['at' => 9900, 'line' => 9]), 'viewed after the last activity: read');
assert_equal(false, $unread(ib_row(['last_message' => $userLast, 'activity' => 9800]), ['at' => 9000, 'line' => 5]), 'activity after the view but the user spoke last: read');
assert_equal(true, $unread(ib_row(['last_message' => $assistant]), ['at' => 9000, 'line' => null]), 'a view with no line recorded still compares by time');
foreach ([null, '', 'unset'] as $missing) {
    $row = ib_row(['last_message' => $assistant]);
    $missing === 'unset' ? $row = array_diff_key($row, ['agent_session_id' => 1]) : $row['agent_session_id'] = $missing;
    assert_equal(false, $unread($row, null), 'no conversation id (' . var_export($missing, true) . '): never unread, never viewed');
    assert_equal(false, $unread($row, ['at' => 1, 'line' => 1]), 'no conversation id (' . var_export($missing, true) . '): never unread, even with a view');
}
assert_equal(false, $unread(ib_row(['last_message' => null]), null), 'no last_message, never viewed: never unread (Contract 11.1)');
assert_equal(false, $unread(ib_row(['last_message' => null, 'activity' => 9800]), ['at' => 9000, 'line' => 1]), 'no last_message, active since the view: still never unread');
assert_equal(true, $unread(ib_row(['last_message' => ['role' => null, 'line' => 4]]), ['at' => 100, 'line' => 1]), 'an entry with no role is not the user\'s own, so it counts as the agent\'s');

echo "Changes\n";
$record = [
    'goal' => ['value' => 'g', 'at' => 9000], 'task' => ['value' => 7, 'at' => 9500], 'state' => ['value' => 's', 'at' => 9100],
    'now' => ['value' => 'n', 'at' => 9300], 'decided' => ['value' => ['d'], 'at' => 9200],
    'last_commit' => ['value' => ['sha' => 'abc1234', 'subject' => 'S'], 'at' => 9400], 'last_test' => ['value' => ['command' => 'x', 'ok' => true], 'at' => 9600],
];
$changes = static fn (array $rec, ?array $seen): mixed => InboxService::classify(ib_row(), $rec, $seen, null, 0)['changes'] ?? 'missing';
assert_equal(['now', 'last_commit', 'last_test'], $changes($record, ['at' => 9250, 'line' => 1]), 'only fields stamped after the view, task never listed even when newer');
assert_equal(['goal', 'state', 'now', 'decided', 'last_commit', 'last_test'], $changes($record, ['at' => 100, 'line' => 1]), 'all of them come in the Contract\'s order: goal, state, now, decided, last_commit, last_test');
assert_equal([], $changes($record, null), 'never viewed: no changes listed');
assert_equal([], $changes($record, ['at' => 20000, 'line' => 1]), 'viewed after everything: none');
assert_equal(['last_test'], $changes($record, ['at' => 9600 - 1, 'line' => null]), 'one second before the newest stamp lists just that field');
assert_equal([], $changes($record, ['at' => 9600, 'line' => null]), 'a field stamped exactly at the view time is not a change');
assert_equal([], $changes([], ['at' => 100, 'line' => 1]), 'no record: none');
assert_equal(['goal'], $changes(['goal' => ['value' => 'g', 'at' => 9000]], ['at' => 100, 'line' => 1]), 'absent fields are simply omitted');
assert_equal([], $changes(['zzz' => ['value' => 1, 'at' => 99999]], ['at' => 100, 'line' => 1]), 'an unknown field is never listed');

echo "Open asks (Codex ask markers)\n";
$ask = static fn (string $id, string $state, int $asked, ?int $closed = null): array => ['id' => $id, 'question' => "Question {$id}?", 'options' => [], 'state' => $state, 'asked_at' => $asked, 'updated_at' => $closed ?? $asked, 'closed_at' => $closed];
$asks = static fn (array $entries, int $at = 9100): array => ['asks' => ['value' => $entries, 'at' => $at]];
assert_equal('needs_prompt', ib_bucket(ib_row(['working' => true]), $asks([$ask('a', 'open', 9050)])), 'a working session with an open ask and no prompt is needs_prompt');
assert_equal('needs_prompt', ib_bucket(ib_row(), $asks([$ask('a', 'open', 9050)])), 'an idle session with an open ask is needs_prompt');
assert_equal('needs_prompt', ib_bucket(ib_row(['working' => true, 'pending_wake' => ['count' => 1]]), $asks([$ask('a', 'open', 9050)])), 'an open ask beats a pending wake-up too');
assert_equal('needs_prompt', ib_bucket(ib_row(), $asks([$ask('old', 'done', 8000, 8500), $ask('a', 'open', 9050)])), 'one open ask among closed ones is enough');
assert_equal('running', ib_bucket(ib_row(['working' => true]), $asks([$ask('a', 'done', 9000, 9050)])), 'a done ask does not change a running session');
assert_equal('running', ib_bucket(ib_row(['working' => true]), $asks([$ask('a', 'dismissed', 9000, 9050)])), 'nor a dismissed one');
assert_equal('idle', ib_bucket(ib_row(), $asks([$ask('a', 'done', 9000, 9050), $ask('b', 'dismissed', 9010, 9060)])), 'only closed asks leave an idle session idle');
assert_equal('your_move', ib_bucket(ib_row(), ib_state('All planned work is done.', 9500) + $asks([$ask('a', 'done', 9000, 9050)])), 'closed asks do not hide the status line bucket');
assert_equal('idle', ib_bucket(ib_row(), $asks([])), 'an empty asks list is nothing');
assert_equal('idle', ib_bucket(ib_row(), ['asks' => ['value' => null, 'at' => 9100]]), 'a null asks value is nothing');
assert_equal('idle', ib_bucket(ib_row(), ['asks' => ['value' => 'garbage', 'at' => 9100]]), 'a malformed asks value is nothing and does not throw');
assert_equal('idle', ib_bucket(ib_row(), $asks([['id' => 'a']])), 'an entry with no state is not open');
assert_equal('needs_prompt', ib_bucket(ib_row(['blocked_reason' => 'Allow?']), $asks([$ask('a', 'open', 9050)]), null, 8000), 'a pending prompt is still needs_prompt with an ask beside it');

$sinceOf = static fn (array $row, array $record, ?int $wait = null): mixed => InboxService::classify($row, $record, null, $wait, 0)['since'] ?? 'missing';
assert_equal(9050, $sinceOf(ib_row(['working' => true]), $asks([$ask('a', 'open', 9050)])), 'since is the open ask\'s asked_at, not the activity');
assert_equal(9300, $sinceOf(ib_row(), $asks([$ask('a', 'open', 9050), $ask('b', 'open', 9300), $ask('c', 'open', 9200)])), 'with several open asks, the newest asked_at');
assert_equal(9050, $sinceOf(ib_row(), $asks([$ask('a', 'open', 9050), $ask('z', 'done', 9400, 9450)])), 'a newer closed ask is not counted');
assert_equal(9050, $sinceOf(ib_row(), ib_state('Waiting on Andres: x', 9000) + $asks([$ask('a', 'open', 9050)])), 'an open ask beats the status line time when both wait and there is no prompt');
assert_equal(8000, $sinceOf(ib_row(['blocked_reason' => 'Allow?']), $asks([$ask('a', 'open', 9050)]), 8000), 'with a pending prompt since stays the observed wait time');
assert_equal(9800, $sinceOf(ib_row(['working' => true]), $asks([$ask('a', 'done', 9000, 9050)])), 'a session with only closed asks keeps the activity time');

$changes = static fn (array $rec, ?array $seen): mixed => InboxService::classify(ib_row(), $rec, $seen, null, 0)['changes'] ?? 'missing';
assert_equal(['asks'], $changes($asks([$ask('a', 'open', 9700)], 9700), ['at' => 9600, 'line' => 1]), 'asks stamped after the view is a change');
assert_equal([], $changes($asks([$ask('a', 'open', 9700)], 9700), ['at' => 9700, 'line' => 1]), 'asks stamped exactly at the view time is not');
assert_equal([], $changes($asks([$ask('a', 'open', 9700)], 9700), null), 'never viewed: no changes listed');
assert_true(in_array('asks', (array)$changes($record + $asks([$ask('a', 'open', 9700)], 9700), ['at' => 100, 'line' => 1]), true), 'asks is listed together with the other fields');
assert_equal(['goal', 'state', 'now', 'decided', 'last_commit', 'last_test'], array_values(array_diff((array)$changes($record + $asks([$ask('a', 'open', 9700)], 9700), ['at' => 100, 'line' => 1]), ['asks'])), 'and the existing fields keep their order');

echo "Open asks: the card names the change\n";
$card = new ReflectionMethod(\App\Views\UiView::class, 'inbox_card');
$cardOf = static fn (array $changes): array => (array)$card->invoke(null, ['activity' => 9800, 'record' => [], 'inbox' => ['bucket' => 'needs_prompt', 'since' => 9000, 'project' => ['key' => 'alpha', 'label' => 'alpha'], 'changes' => $changes, 'blocks' => 0, 'unread' => false]], null);
assert_equal(['open questions'], array_map('strtolower', (array)($cardOf(['asks'])['changes'] ?? null)), 'UiView maps the asks change field to "Open questions"');
assert_equal(['goal'], $cardOf(['goal'])['changes'] ?? null, 'the other mappings are unchanged');
$js = (string)file_get_contents(dirname(__DIR__) . '/public/js/ui-inbox.js');
assert_contains('Open questions', $js, 'public/js/ui-inbox.js has the display name "Open questions"');
assert_contains("'asks'", $js, 'and reads the asks field');

test_exit();
