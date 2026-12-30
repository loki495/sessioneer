<?php

declare(strict_types=1);

/**
 * The consumers of the rule 1226 section format (task 2928): the Claude Stop hook records the status phrase and the
 * "## Waiting on" lines, and DigestService turns each line into its own item where it used to make one item per
 * session. Written before the implementation, from the Contract only. Interface assumed:
 *   - host-agent/hooks/stop.php stores state = StatusLine::extract(final message) and a new session_state field
 *     `waiting_items` (list<string>, StatusLine::waiting_items(final message)); an empty list when there are none;
 *   - DigestService::build() reads record.waiting_items.value for a row that lands in a needs_* group or waiting; with N >= 1
 *     lines it emits N items (same name, conversation_id and url as the session's one item, in line order), each with
 *     a string key `waiting_item` holding its line; with 0 lines it emits the one item it emits today, whose
 *     `waiting_item` is null;
 *   - DigestService::render_text() prints one "- " line per item and each line carries its waiting_item text.
 *   The Inbox bucket stays one per session (InboxService::classify() is unchanged), so nothing is asserted there
 *   beyond the bucket still following the status phrase.
 * Intent notes per group:
 *  - stop hook: the new format gives the same state a single-line status gave, plus the items; the old format still
 *    stores state and an empty item list; a reply with no Waiting on section clears items from an earlier turn;
 *  - digest items: 0, 1 and several items; the group counts and the idle count follow the items; other sessions are
 *    untouched; rendering shows every line;
 *  - sad paths: an empty section is the same as none, CRLF replies store clean items, a fenced "## Waiting on" stores none.
 */

require __DIR__ . '/lib/session_state.php';
require_once __DIR__ . '/lib/inbox.php';
require __DIR__ . '/lib/away.php';

$root = state_env('status-line-items');

use HostAgent\Services\DigestService;
use HostAgent\Services\InboxService;

const WI_NOW = 1_800_000_000;
const WI_SINCE = WI_NOW - 7200;

/** Runs the Stop hook for $id with $final as the final assistant message. */
function wi_stop(string $id, string $final): void
{
    global $root;
    static $n = 0;
    $path = $root . '/transcript-' . (++$n) . '.jsonl';
    file_put_contents($path, json_encode(['type' => 'assistant', 'message' => ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => $final]]]]) . "\n");
    $r = run_hook('stop.php', ['session_id' => $id, 'hook_event_name' => 'Stop', 'transcript_path' => $path, 'last_assistant_message' => $final], ['SESSIONEER_SELF' => 'claude-headless-1']);
    assert_equal([0, ''], [$r['exit'], $r['stdout']], "{$id}: exit 0 and nothing on stdout");
}

function wi_reply(string $status, string $waiting = ''): string
{
    return "## Result\nParser done.\n\n" . ($waiting === '' ? '' : "## Waiting on\n{$waiting}\n\n") . "## Status\n{$status}\n";
}

/** @param list<string> $items */
function wi_row(string $name, string $bucket, string $status, array $items): array
{
    $record = ['state' => ['value' => $status, 'at' => WI_SINCE + 60]];

    if ($items !== []) {
        $record['waiting_items'] = ['value' => $items, 'at' => WI_SINCE + 60];
    }

    return inbox_ui_row($name, $bucket, ['since' => WI_SINCE + 60, 'record' => $record]);
}

/** @param array<string, mixed> $digest @return list<array<string, mixed>> */
function wi_items(array $digest, string $group, string $name): array
{
    return array_values(array_filter($digest['groups'][$group] ?? [], static fn (array $i): bool => ($i['name'] ?? null) === $name));
}

inbox_group('stop hook: the section format stores the same state a single line did, plus the items', static function (): void {
    wi_stop('sec-1', wi_reply('Waiting on other work: CI at noon.', "CI at noon\nreview by the second session"));
    assert_equal('Waiting on other work: CI at noon.', state_value('sec-1', 'state'), 'state is the Status phrase');
    assert_equal(['CI at noon', 'review by the second session'], state_value('sec-1', 'waiting_items'), 'waiting_items holds one entry per line');

    wi_stop('sec-2', wi_reply('Waiting on Andres to decide: pick the branch.') . "\n```dibs\nclaim 5\n```\n[complete 5 | sha=abc1234 | n]\n");
    assert_equal('Waiting on Andres to decide: pick the branch.', state_value('sec-2', 'state'), 'a trailing dibs block does not hide the phrase');
    assert_equal([], state_value('sec-2', 'waiting_items'), 'no Waiting on section: an empty list is stored');

    wi_stop('sec-4', wi_reply('Waiting on Andres to run: the migration.', "run: the migration\nreview: the diff\nwhich branch"));
    assert_equal('Waiting on Andres to run: the migration.', state_value('sec-4', 'state'), 'a new phrase is stored as the state');
    assert_equal(['run: the migration', 'review: the diff', 'which branch'], state_value('sec-4', 'waiting_items'), 'tagged and untagged lines are stored as written');

    wi_stop('sec-3', "## Result\nx\n\n## Waiting on\none\n\n## Status\nSafe to archive this session.\n");
    assert_equal(['one'], state_value('sec-3', 'waiting_items'), 'one line: one item');
});

inbox_group('stop hook: the old single-line format is unchanged', static function (): void {
    wi_stop('old-1', "Fixed it.\n\nWaiting on Andres: pick one\nNow: reading");
    assert_equal('Waiting on Andres: pick one', state_value('old-1', 'state'), 'state is the old status line');
    assert_equal('reading', state_value('old-1', 'now'), 'and Now: still works');
    assert_equal([], state_value('old-1', 'waiting_items'), 'and the item list is empty');
});

inbox_group('stop hook: a later turn replaces the items of an earlier one', static function (): void {
    wi_stop('turns', wi_reply('Waiting on other work: a.', "a\nb"));
    assert_equal(['a', 'b'], state_value('turns', 'waiting_items'), 'turn one stores two items');
    wi_stop('turns', wi_reply('Safe to archive this session.'));
    assert_equal([], state_value('turns', 'waiting_items'), 'turn two without the section clears them');
    assert_equal('Safe to archive this session.', state_value('turns', 'state'), 'and stores the new state');
});

inbox_group('stop hook: the session and plan lines are stored, and a later turn replaces them', static function (): void {
    wi_stop('inv', wi_reply("Now: idle\nThis session: docs (owner: 3141)\nPlan 3134: 1 open step: 3141 (owner: Andres)\nSafe to archive this session."));
    assert_equal('Safe to archive this session.', state_value('inv', 'state'), 'the phrase is the state');
    assert_equal('docs (owner: 3141)', state_value('inv', 'session_line'), 'session_line');
    assert_equal(['Plan 3134: 1 open step: 3141 (owner: Andres)'], state_value('inv', 'plan_lines'), 'plan_lines');
    assert_equal('idle', state_value('inv', 'now'), 'now is read above the other lines');
    wi_stop('inv', wi_reply('Safe to archive this session.'));
    assert_equal(null, state_value('inv', 'session_line'), 'a turn without the line clears it');
    assert_equal([], state_value('inv', 'plan_lines'), 'and the plan lines');
});

inbox_group('stop hook sad paths: no status, empty section, CRLF, fenced section', static function (): void {
    wi_stop('bad-1', "## Result\nDone, no status.\n");
    assert_equal(null, state_value('bad-1', 'state'), 'no Status section and no phrase: state stays unset');

    wi_stop('bad-2', "## Result\nx\n\n## Waiting on\n\n## Status\nWaiting on other work: x.\n");
    assert_equal([], state_value('bad-2', 'waiting_items'), 'an empty Waiting on section stores no items');
    assert_equal('Waiting on other work: x.', state_value('bad-2', 'state'), 'and the state is still stored');

    wi_stop('bad-3', str_replace("\n", "\r\n", wi_reply('Waiting on other work: x.', "one\ntwo")));
    assert_equal(['one', 'two'], state_value('bad-3', 'waiting_items'), 'CRLF: items carry no carriage return');
    assert_equal('Waiting on other work: x.', state_value('bad-3', 'state'), 'CRLF: state carries no carriage return');

    wi_stop('bad-4', "## Result\nx\n\n```\n## Waiting on\nfake\n```\n\n## Status\nSafe to archive this session.\n");
    assert_equal([], state_value('bad-4', 'waiting_items'), 'a fenced Waiting on section stores no items');

    wi_stop('bad-5', "## Result\nx\n\n## Status\nSafe to archive this session. Bye.\n");
    assert_equal(null, state_value('bad-5', 'state'), 'a Status section with trailing text stores no state');
});

inbox_group('inbox: the bucket still follows the status phrase, one per session', static function (): void {
    $row = inbox_ui_row('s1', 'idle');
    $record = ['state' => ['value' => 'Waiting on Andres: pick the branch.', 'at' => WI_SINCE], 'waiting_items' => ['value' => ['a', 'b'], 'at' => WI_SINCE]];
    assert_equal('needs_decide', InboxService::classify($row, $record, null, null, 0)['bucket'] ?? null, 'a legacy Waiting on Andres phrase is needs_decide whatever the items');
    $record['state']['value'] = 'Waiting on Andres to run: the migration.';
    assert_equal('needs_run', InboxService::classify($row, $record, null, null, 0)['bucket'] ?? null, 'a Waiting on Andres to run phrase is needs_run');
    $record['state']['value'] = 'Waiting on Andres to review: the diff.';
    assert_equal('needs_review', InboxService::classify($row, $record, null, null, 0)['bucket'] ?? null, 'a Waiting on Andres to review phrase is needs_review');
    $record['state']['value'] = 'Waiting on other work: CI.';
    assert_equal('waiting', InboxService::classify($row, $record, null, null, 0)['bucket'] ?? null, 'a Waiting on other work phrase is waiting whatever the items');
});

inbox_group('digest: no items is the one item it is today', static function (): void {
    $digest = DigestService::build([wi_row('w-0', 'waiting', 'Waiting on other work: CI at noon.', [])], [], null, WI_SINCE, WI_NOW);
    $items = wi_items($digest, 'waiting', 'w-0');
    assert_equal(1, count($items), 'one item for the session');
    assert_true(array_key_exists('waiting_item', $items[0] ?? []), 'the item has a waiting_item key');
    assert_true(array_key_exists('waiting_item', $items[0] ?? []) && $items[0]['waiting_item'] === null, 'and it is null');
    assert_equal(1, count($digest['groups']['waiting'] ?? []), 'the group holds exactly that item');
});

inbox_group('digest: one item', static function (): void {
    $digest = DigestService::build([wi_row('w-1', 'waiting', 'Waiting on other work: CI at noon.', ['CI at noon'])], [], null, WI_SINCE, WI_NOW);
    $items = wi_items($digest, 'waiting', 'w-1');
    assert_equal(['CI at noon'], array_column($items, 'waiting_item'), 'one item carrying the line');
    assert_equal('/session?agent_session_id=conv-w-1', $items[0]['url'] ?? null, 'it links to the session');
});

inbox_group('digest: several items become several items, in line order', static function (): void {
    $lines = ['CI at noon', 'review from the second session', 'Andres to approve the push'];
    $rows = [wi_row('w-3', 'waiting', 'Waiting on other work: three things.', $lines), wi_row('other', 'waiting', 'Waiting on other work: one.', [])];
    $digest = DigestService::build($rows, [], null, WI_SINCE, WI_NOW);
    $items = wi_items($digest, 'waiting', 'w-3');
    assert_equal($lines, array_column($items, 'waiting_item'), 'one item per line, in order');
    assert_equal(['conv-w-3'], array_values(array_unique(array_column($items, 'conversation_id'))), 'all of them point at the same conversation');
    assert_equal(['/session?agent_session_id=conv-w-3'], array_values(array_unique(array_column($items, 'url'))), 'and the same url');
    assert_equal(1, count(wi_items($digest, 'waiting', 'other')), 'another session without items keeps its one item');
    assert_equal(4, count($digest['groups']['waiting'] ?? []), 'the group counts every item');
    assert_equal(0, $digest['idle_count'] ?? null, 'items do not change the idle count');
});

inbox_group('digest: a session waiting on Andres with items', static function (): void {
    $digest = DigestService::build([wi_row('n-2', 'needs_decide', 'Waiting on Andres to decide: two things.', ['pick the branch', 'approve the push'])], [], null, WI_SINCE, WI_NOW);
    $items = wi_items($digest, 'needs_decide', 'n-2');
    assert_equal(['pick the branch', 'approve the push'], array_column($items, 'waiting_item'), 'needs_decide gets one item per line too');
});

inbox_group('digest: a non-waiting session ignores a stale item list', static function (): void {
    $digest = DigestService::build([wi_row('r-1', 'running', 'Waiting on other work: old.', ['stale'])], [], null, WI_SINCE, WI_NOW);
    assert_equal(1, count(wi_items($digest, 'running', 'r-1')), 'a running session is still one item');
    $running = wi_items($digest, 'running', 'r-1')[0] ?? [];
    assert_true(array_key_exists('waiting_item', $running) && $running['waiting_item'] === null, 'with a null waiting_item');
});

inbox_group('digest: render_text prints each line as its own item', static function (): void {
    $digest = DigestService::build([wi_row('w-3', 'waiting', 'Waiting on other work: three things.', ['CI at noon', 'review from the second session'])], [], null, WI_SINCE, WI_NOW);
    $text = DigestService::render_text($digest, new DateTimeZone('UTC'));
    assert_equal(2, preg_match_all('/^- .*$/m', $text), 'two item lines');
    assert_contains('CI at noon', $text, 'the first line is shown');
    assert_contains('review from the second session', $text, 'the second line is shown');
    assert_contains('Waiting on other work (2)', $text, 'the group count is the item count');
});

test_exit();
