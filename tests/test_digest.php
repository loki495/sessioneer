<?php

declare(strict_types=1);

/**
 * Phase 4 (away, back and digest), DigestService: build(), resolve_since() and render_text() (Contract 2 and 9), pure
 * functions fed with rows, records and times, no database needed beyond the isolated env. Written before the
 * implementation, from the Contract only. Intent notes per group:
 *  - resolve_since: request, else the away's since, else last_away's since, else now minus 24 h;
 *  - build shape: since, now, away (only since/until/note/back_at, never the snapshot), the eight groups in Contract order (needs_prompt, needs_run, needs_review, needs_decide first)
 *    (empty arrays when empty), idle_count;
 *  - grouping: the first matching rule per listed row (the needs_* groups any age, running, problems, done only when
 *    record.state.at >= since, waiting, everything else counted as idle);
 *  - ordering and caps: each needs_* group oldest waiting first, every other group newest state.at (else activity) first, 50 items
 *    per group with `truncated: {group: n}` for the extra;
 *  - item fields: headline fallbacks, url, project, last_commit/last_test only when at >= since, question and options
 *    (prompt and status-line wait, cut at 300/8/80), waiting_since, blocks;
 *  - unlisted conversations: done for a finished state, problems with ended true otherwise, only with a field at >= since;
 *  - away snapshot: sessions that vanished during the absence are problems with ended true, unless they were idle or have
 *    a session_state row, and nothing is added without an away;
 *  - render_text: the Contract's text form, in the given time zone (note line first, groups in order with counts, empty
 *    groups omitted, Idle line, the no-away header, "Nothing changed.").
 *  - question and options (Contract 11.7): derived from the listed row as SessionControl::record does, from blocked_reason
 *    and the labels of prompt_options, and for a multi-question prompt from the first question's text and option labels in
 *    prompt_questions; rows carry no needs_andres key;
 *  - the away snapshot is matched to a listed row by conversation id when both have one, else by name (Contract 11.11);
 *  - url values are URL-encoded, in every item kind (Contract 22);
 *  - the first line while still away (Contract 11.10) and the default time zone (Contract 11.8).
 * Assumptions where the Contract is silent: `$unlistedRecords` is the {conversation_id: {field: {value, at}}} map of
 * SessionStateStore::changed_since(); with a return time and a note the " Back around HH:MM." text follows the note.
 */

require __DIR__ . '/lib/session_state.php';
require __DIR__ . '/lib/away.php';

state_env('digest');

use HostAgent\Services\DigestService;

const DG_NOW = 1_800_000_000;
const DG_SINCE = DG_NOW - 7200;

/** An annotated row of the Phase 3 shape; it carries no needs_andres key (the question is read from blocked_reason). @param array<string, mixed> $over */
function dg_row(string $name, string $bucket, array $over = []): array
{
    return inbox_ui_row($name, $bucket, $over);
}

/** @param list<array<string, mixed>> $items @return list<string|null> */
function dg_names(array $items): array
{
    return array_map(static fn (array $i): ?string => $i['name'], $items);
}

/** @param array<string, mixed> $digest @return array<string, mixed>|null */
function dg_find(array $digest, string $group, string $name): ?array
{
    foreach ($digest['groups'][$group] ?? [] as $item) {
        if (($item['name'] ?? null) === $name) {
            return $item;
        }
    }

    return null;
}

inbox_group('resolve_since: request, then away, then last_away, then 24 hours', static function (): void {
    $away = ['since' => DG_NOW - 5000, 'until' => null, 'note' => null, 'snapshot' => []];
    $last = ['since' => DG_NOW - 9000, 'until' => null, 'note' => null, 'back_at' => DG_NOW - 100, 'snapshot' => []];
    assert_equal(DG_NOW - 100, DigestService::resolve_since(DG_NOW - 100, $away, $last, DG_NOW), 'an explicit request wins over everything');
    assert_equal(DG_NOW - 5000, DigestService::resolve_since(null, $away, $last, DG_NOW), 'without a request: the current away\'s since');
    assert_equal(DG_NOW - 9000, DigestService::resolve_since(null, null, $last, DG_NOW), 'not away: last_away\'s since');
    assert_equal(DG_NOW - 86400, DigestService::resolve_since(null, null, null, DG_NOW), 'nothing at all: now minus 24 hours');
    assert_equal(DG_NOW - 100, DigestService::resolve_since(DG_NOW - 100, null, null, DG_NOW), 'a request with no away at all');
});

inbox_group('build: the shape of an empty digest', static function (): void {
    $digest = DigestService::build([], [], null, DG_SINCE, DG_NOW);
    assert_equal(DG_SINCE, $digest['since'] ?? null, 'since is the given one');
    assert_equal(DG_NOW, $digest['now'] ?? null, 'now is the given one');
    assert_true(array_key_exists('away', $digest), 'away is a key of the digest even without an away');
    assert_equal(null, $digest['away'] ?? null, 'away is null without an away');
    assert_equal(away_group_keys(), array_keys((array)($digest['groups'] ?? [])), 'the eight groups, in Contract order: one per needs_* bucket first');
    assert_equal(['needs_prompt' => [], 'needs_run' => [], 'needs_review' => [], 'needs_decide' => [], 'done' => [], 'running' => [], 'problems' => [], 'waiting' => []], $digest['groups'] ?? null, 'all empty');
    assert_equal(0, $digest['idle_count'] ?? null, 'idle_count is 0');
    assert_equal([], (array)($digest['truncated'] ?? []), 'nothing is truncated');
});

inbox_group('build: the away block carries since, until, note and back_at, never the snapshot', static function (): void {
    $away = ['since' => DG_SINCE, 'until' => DG_NOW + 3600, 'note' => 'fixing the importer', 'snapshot' => [['name' => 'x', 'conversation_id' => 'cx', 'bucket' => 'idle']]];
    $digest = DigestService::build([], [], $away, DG_SINCE, DG_NOW);
    assert_equal(['since' => DG_SINCE, 'until' => DG_NOW + 3600, 'note' => 'fixing the importer', 'back_at' => null], $digest['away'] ?? null, 'a running away: back_at is null');
    $ended = $away + ['back_at' => DG_NOW - 60];
    $digest = DigestService::build([], [], $ended, DG_SINCE, DG_NOW);
    assert_equal(['since' => DG_SINCE, 'until' => DG_NOW + 3600, 'note' => 'fixing the importer', 'back_at' => DG_NOW - 60], $digest['away'] ?? null, 'an ended away (last_away): back_at is carried');
    $digest = DigestService::build([], [], ['since' => DG_SINCE, 'until' => null, 'note' => null, 'snapshot' => []], DG_SINCE, DG_NOW);
    assert_equal(['since' => DG_SINCE, 'until' => null, 'note' => null, 'back_at' => null], $digest['away'] ?? null, 'no return time and no note stay null');
});

inbox_group('build: every listed row lands in the first matching group', static function (): void {
    $rows = [
        dg_row('n-prompt', 'needs_prompt', ['since' => DG_NOW - 4800]),
        dg_row('n-status', 'needs_decide', ['since' => DG_NOW - 600]),
        dg_row('n-run', 'needs_run', ['since' => DG_NOW - 500]),
        dg_row('n-review', 'needs_review', ['since' => DG_NOW - 400]),
        dg_row('n-ancient', 'needs_prompt', ['since' => DG_SINCE - 90000]),
        dg_row('r-1', 'running'),
        dg_row('p-1', 'problem'),
        dg_row('w-1', 'waiting'),
        dg_row('y-fresh', 'your_move', ['record' => ['state' => ['value' => 'All planned work is done.', 'at' => DG_SINCE + 10]]]),
        dg_row('y-edge', 'your_move', ['record' => ['state' => ['value' => 'All planned work is done.', 'at' => DG_SINCE]]]),
        dg_row('y-stale', 'your_move', ['record' => ['state' => ['value' => 'All planned work is done.', 'at' => DG_SINCE - 1]]]),
        dg_row('i-1', 'idle'),
        dg_row('i-2', 'idle'),
    ];
    $digest = DigestService::build($rows, [], null, DG_SINCE, DG_NOW);
    $names = static fn (string $group): array => array_values(array_filter(dg_names($digest['groups'][$group] ?? []), static fn (?string $n): bool => $n !== null));
    $sorted = static function (array $list): array {
        sort($list);

        return $list;
    };
    assert_equal(['n-ancient', 'n-prompt'], $sorted($names('needs_prompt')), 'needs_prompt: prompts of any age, even one older than since');
    assert_equal(['n-run'], $names('needs_run'), 'needs_run: the wait to run something');
    assert_equal(['n-review'], $names('needs_review'), 'needs_review: the wait to review something');
    assert_equal(['n-status'], $names('needs_decide'), 'needs_decide: the wait to decide');
    assert_true(!array_key_exists('needs_you', $digest['groups'] ?? []), 'there is no needs_you group any more');
    assert_equal(['needs_prompt', 'needs_run', 'needs_review', 'needs_decide', 'done', 'running', 'problems', 'waiting'], DigestService::GROUPS, 'GROUPS lists the four needs groups in dashboard order');
    $labels = array_map(static fn (string $g): string => (string)(DigestService::LABELS[$g] ?? ''), ['needs_prompt', 'needs_run', 'needs_review', 'needs_decide']);
    assert_true(!in_array('', $labels, true) && count(array_unique($labels)) === 4, 'each needs group has its own non-empty label (' . json_encode($labels) . ')');
    assert_true(!isset(DigestService::LABELS['needs_you']), 'and no needs_you label');
    assert_equal(['r-1'], $names('running'), 'running');
    assert_equal(['p-1'], $names('problems'), 'problems: the problem bucket');
    assert_equal(['w-1'], $names('waiting'), 'waiting');
    assert_equal(['y-edge', 'y-fresh'], $sorted($names('done')), 'done: your_move with state.at >= since (the boundary counts)');
    assert_equal(3, $digest['idle_count'] ?? null, 'idle_count: the idle rows (2) and the your_move row with a state older than since (1)');
    assert_equal(false, in_array('y-stale', array_merge(...array_map($names, away_group_keys())), true), 'a stale your_move row is in no group');
    $problem = dg_find($digest, 'problems', 'p-1');
    assert_equal(false, $problem['ended'] ?? null, 'a listed problem is not "ended"');
    assert_equal(true, $problem['listed'] ?? null, 'and is listed');
});

inbox_group('build: ordering', static function (): void {
    $rows = [
        dg_row('n-mid', 'needs_prompt', ['since' => DG_NOW - 3000]),
        dg_row('n-old', 'needs_prompt', ['since' => DG_NOW - 9000]),
        dg_row('n-new', 'needs_decide', ['since' => DG_NOW - 100]),
        dg_row('n-run-b', 'needs_run', ['since' => DG_NOW - 200]),
        dg_row('n-run-a', 'needs_run', ['since' => DG_NOW - 800]),
        dg_row('y-a', 'your_move', ['record' => ['state' => ['value' => 'All planned work is done.', 'at' => DG_SINCE + 100]]]),
        dg_row('y-c', 'your_move', ['record' => ['state' => ['value' => 'All planned work is done.', 'at' => DG_SINCE + 900]]]),
        dg_row('y-b', 'your_move', ['record' => ['state' => ['value' => 'Safe to archive this session.', 'at' => DG_SINCE + 500]]]),
        dg_row('r-old', 'running', ['activity' => DG_NOW - 3000]),
        dg_row('r-new', 'running', ['activity' => DG_NOW - 30]),
        dg_row('r-stated', 'running', ['activity' => DG_NOW - 5000, 'record' => ['state' => ['value' => 'Waiting on other work: x', 'at' => DG_NOW - 10]]]),
    ];
    $digest = DigestService::build($rows, [], null, DG_SINCE, DG_NOW);
    assert_equal(['n-old', 'n-mid'], dg_names($digest['groups']['needs_prompt']), 'needs_prompt: oldest waiting_since first');
    assert_equal(['n-new'], dg_names($digest['groups']['needs_decide']), 'needs_decide holds its own wait');
    assert_equal(['n-run-a', 'n-run-b'], dg_names($digest['groups']['needs_run']), 'needs_run: oldest waiting_since first');
    assert_equal(['y-c', 'y-b', 'y-a'], dg_names($digest['groups']['done']), 'done: newest state.at first');
    assert_equal(['r-stated', 'r-new', 'r-old'], dg_names($digest['groups']['running']), 'running: newest state.at, else activity, first');
});

inbox_group('build: at most 50 items per group, with the extra counted in truncated', static function (): void {
    $rows = [];

    for ($i = 1; $i <= 60; $i++) {
        $rows[] = dg_row(sprintf('many-%02d', $i), 'needs_prompt', ['since' => DG_NOW - 10000 + $i]);
    }

    for ($i = 1; $i <= 50; $i++) {
        $rows[] = dg_row(sprintf('run-%02d', $i), 'running', ['activity' => DG_NOW - $i]);
    }

    $digest = DigestService::build($rows, [], null, DG_SINCE, DG_NOW);
    assert_equal(50, count($digest['groups']['needs_prompt']), 'needs_prompt is cut to 50');
    assert_equal('many-01', $digest['groups']['needs_prompt'][0]['name'] ?? null, 'keeping the oldest waiting first');
    assert_equal('many-50', $digest['groups']['needs_prompt'][49]['name'] ?? null, 'and dropping the newest ten');
    assert_equal(10, $digest['truncated']['needs_prompt'] ?? null, 'truncated names the 10 extra');
    assert_equal(50, count($digest['groups']['running']), 'exactly 50 running rows are all kept');
    assert_true(!isset($digest['truncated']['running']), 'and nothing is truncated for them');
    assert_equal(0, $digest['idle_count'] ?? null, 'idle_count is unaffected by truncation');
});

inbox_group('build: the fields of an item', static function (): void {
    $uuid = 'abcdef12-3456-4789-8abc-def012345678';
    $row = dg_row('item-1', 'needs_prompt', [
        'since' => DG_NOW - 4800, 'agent_session_id' => $uuid, 'title' => 'Importer fix', 'project' => 'shop', 'agent' => 'claude',
        'blocked_reason' => 'Which column holds the SKU?', 'prompt_options' => [['number' => 1, 'label' => 'sku'], ['number' => 2, 'label' => 'code']],
        'record' => [
            'goal' => ['value' => 'Fix the importer', 'at' => DG_SINCE - 500], 'task' => ['value' => 2674, 'at' => DG_SINCE - 500], 'now' => ['value' => 'reading the CSV', 'at' => DG_NOW - 50],
            'state' => ['value' => 'Continue in this session: x', 'at' => DG_NOW - 70],
            'last_commit' => ['value' => ['sha' => 'abc1234def', 'subject' => 'Fix the index'], 'at' => DG_SINCE + 5],
            'last_test' => ['value' => ['command' => 'bash tests/run.sh', 'ok' => true], 'at' => DG_SINCE + 6],
        ],
        'inbox' => ['blocks' => 2],
    ]);
    $item = DigestService::build([$row], [], null, DG_SINCE, DG_NOW)['groups']['needs_prompt'][0] ?? [];
    assert_equal('item-1', $item['name'] ?? null, 'name');
    assert_equal($uuid, $item['conversation_id'] ?? null, 'conversation_id');
    assert_equal('Importer fix', $item['headline'] ?? null, 'headline is the listed row\'s title');
    assert_equal(['key' => 'shop', 'label' => 'shop'], $item['project'] ?? null, 'project is {key, label}');
    assert_equal('claude', $item['agent'] ?? null, 'agent');
    assert_equal([true, false], [$item['listed'] ?? null, $item['ended'] ?? null], 'listed true, ended false');
    assert_equal(['value' => 'Continue in this session: x', 'at' => DG_NOW - 70], $item['state'] ?? null, 'state is {value, at}');
    assert_equal('reading the CSV', $item['now'] ?? null, 'now is the value of record.now');
    assert_equal('Fix the importer', $item['goal'] ?? null, 'goal is the value of record.goal');
    assert_equal(2674, $item['task'] ?? null, 'task is the value of record.task');
    assert_equal(['sha' => 'abc1234def', 'subject' => 'Fix the index', 'at' => DG_SINCE + 5], $item['last_commit'] ?? null, 'last_commit is {sha, subject, at}');
    assert_equal(['command' => 'bash tests/run.sh', 'ok' => true, 'at' => DG_SINCE + 6], $item['last_test'] ?? null, 'last_test is {command, ok, at}');
    assert_equal(DG_NOW - 4800, $item['waiting_since'] ?? null, 'waiting_since is the row\'s inbox.since');
    assert_equal(2, $item['blocks'] ?? null, 'blocks is the row\'s inbox.blocks');
    assert_equal('Which column holds the SKU?', $item['question'] ?? null, 'question');
    assert_equal(['sku', 'code'], $item['options'] ?? null, 'options are the labels');
    assert_equal('/session?agent_session_id=' . $uuid, $item['url'] ?? null, 'url uses the conversation id when there is one');
    foreach (['name', 'conversation_id', 'headline', 'project', 'agent', 'listed', 'ended', 'state', 'now', 'goal', 'task', 'last_commit', 'last_test', 'waiting_since', 'blocks', 'question', 'options', 'url'] as $key) {
        assert_true(array_key_exists($key, $item), "the item has the key {$key}");
    }
});

inbox_group('build: headline fallbacks and the url without a conversation', static function (): void {
    $uuid = 'fedcba98-7654-4321-8abc-def012345678';
    $titled = dg_row('h-goal', 'running', ['title' => null, 'agent_session_id' => $uuid, 'record' => ['goal' => ['value' => 'Name the project', 'at' => DG_SINCE - 10]]]);
    $bare = dg_row('h-bare', 'running', ['title' => null, 'agent_session_id' => $uuid . '-b']);
    $none = dg_row('h-none', 'running', ['title' => '', 'agent_session_id' => null]);
    $digest = DigestService::build([$titled, $bare, $none], [], null, DG_SINCE, DG_NOW);
    assert_equal('Name the project', dg_find($digest, 'running', 'h-goal')['headline'] ?? null, 'no title: the goal');
    assert_equal('conversation fedcba98', dg_find($digest, 'running', 'h-bare')['headline'] ?? null, 'no title and no goal: "conversation " plus the first 8 characters of the id');
    $noConversation = dg_find($digest, 'running', 'h-none');
    assert_true(array_key_exists('conversation_id', $noConversation), 'conversation_id is a key of the item even when null');
    assert_equal(null, $noConversation['conversation_id'] ?? null, 'a row without a conversation has conversation_id null');
    assert_equal('/session?session=h-none', $noConversation['url'] ?? null, 'and its url uses the session name');
});

inbox_group('build: last_commit and last_test only when they are not older than since', static function (): void {
    $record = [
        'last_commit' => ['value' => ['sha' => 'aaa1111', 'subject' => 'Old'], 'at' => DG_SINCE - 1],
        'last_test' => ['value' => ['command' => 'x', 'ok' => false], 'at' => DG_SINCE],
        'state' => ['value' => 'All planned work is done.', 'at' => DG_SINCE + 1],
    ];
    $item = DigestService::build([dg_row('lc', 'your_move', ['record' => $record])], [], null, DG_SINCE, DG_NOW)['groups']['done'][0] ?? [];
    assert_true(array_key_exists('last_commit', $item), 'last_commit is a key of the item even when null');
    assert_equal(null, $item['last_commit'] ?? null, 'a commit one second before since is null');
    assert_equal(['command' => 'x', 'ok' => false, 'at' => DG_SINCE], $item['last_test'] ?? null, 'a test run exactly at since is kept, a failed one with ok false');
});

inbox_group('build: question and options', static function (): void {
    $status = dg_row('q-status', 'needs_decide', ['since' => DG_NOW - 100, 'record' => ['state' => ['value' => 'Waiting on Andres to decide:   pick a name for it  ', 'at' => DG_NOW - 100]]]);
    $long = str_repeat('x', 400);
    $options = [];

    for ($i = 1; $i <= 10; $i++) {
        $options[] = ['number' => $i, 'label' => $i === 1 ? str_repeat('o', 120) : "opt{$i}"];
    }

    $prompt = dg_row('q-prompt', 'needs_prompt', ['since' => DG_NOW - 200, 'blocked_reason' => $long, 'prompt_options' => $options]);
    $digest = DigestService::build([$status, $prompt], [], null, DG_SINCE, DG_NOW);
    $s = dg_find($digest, 'needs_decide', 'q-status');
    assert_equal('pick a name for it', $s['question'] ?? null, 'a status-line wait: the text after "Waiting on Andres to decide:", trimmed');
    assert_equal([], $s['options'] ?? null, 'and no options');
    $phrases = ['needs_run' => ['to run', 'apply the migration'], 'needs_review' => ['to review', 'the diff of step 2']];

    foreach ($phrases as $bucket => [$phrase, $text]) {
        $wait = dg_row("q-{$bucket}", $bucket, ['since' => DG_NOW - 100, 'record' => ['state' => ['value' => "Waiting on Andres {$phrase}: {$text}", 'at' => DG_NOW - 100]]]);
        $item = dg_find(DigestService::build([$wait], [], null, DG_SINCE, DG_NOW), $bucket, "q-{$bucket}");
        assert_equal($text, $item['question'] ?? null, "{$bucket}: the question is the text after \"Waiting on Andres {$phrase}:\"");
    }

    $legacy = dg_row('q-legacy', 'needs_decide', ['since' => DG_NOW - 100, 'record' => ['state' => ['value' => 'Waiting on Andres: old phrase', 'at' => DG_NOW - 100]]]);
    assert_equal('old phrase', dg_find(DigestService::build([$legacy], [], null, DG_SINCE, DG_NOW), 'needs_decide', 'q-legacy')['question'] ?? null, 'the legacy phrase still gives the question text (decide)');
    $p = dg_find($digest, 'needs_prompt', 'q-prompt');
    $question = (string)($p['question'] ?? '');
    assert_true(mb_strlen($question) >= 297 && mb_strlen($question) <= 301 && str_starts_with($question, str_repeat('x', 297)), 'a long question is cut at 300 characters (got ' . mb_strlen($question) . ')');
    assert_equal(8, count($p['options'] ?? []), 'at most 8 options');
    $first = (string)($p['options'][0] ?? '');
    assert_true(mb_strlen($first) >= 77 && mb_strlen($first) <= 81 && str_starts_with($first, str_repeat('o', 77)), 'each option is cut at 80 characters (got ' . mb_strlen($first) . ')');
    assert_equal('opt8', $p['options'][7] ?? null, 'the first eight, in order');
    $quiet = dg_find(DigestService::build([dg_row('q-run', 'running')], [], null, DG_SINCE, DG_NOW), 'running', 'q-run');
    assert_true(array_key_exists('question', $quiet) && array_key_exists('options', $quiet), 'question and options are keys of the item even when empty');
    assert_equal([null, []], [$quiet['question'] ?? null, $quiet['options'] ?? null], 'a row that waits on nobody has question null and no options');
});

inbox_group('build: a multi-question prompt reads the first question of prompt_questions (Contract 11.7)', static function (): void {
    $questions = [
        ['header' => 'DB', 'question' => 'Which database?', 'options' => [['label' => 'MySQL', 'description' => 'Server'], ['label' => 'SQLite', 'description' => 'File']]],
        ['header' => 'Extras', 'question' => 'Which extras?', 'multiSelect' => true, 'options' => [['label' => 'Redis'], ['label' => 'Mail']]],
    ];
    $row = dg_row('q-multi', 'needs_prompt', ['since' => DG_NOW - 100, 'blocked_reason' => 'Claude has 2 questions', 'prompt_multi_question' => true, 'prompt_questions' => $questions, 'prompt_options' => []]);
    $item = dg_find(DigestService::build([$row], [], null, DG_SINCE, DG_NOW), 'needs_prompt', 'q-multi') ?? [];
    assert_equal('Which database?', $item['question'] ?? null, 'the question is the first question\'s text');
    assert_equal(['MySQL', 'SQLite'], $item['options'] ?? null, 'and the options are that question\'s labels');
    $plain = dg_row('q-plain', 'needs_prompt', ['since' => DG_NOW - 100, 'blocked_reason' => 'Run the tests?', 'prompt_options' => [['number' => 1, 'label' => 'Yes'], ['number' => 2, 'label' => 'No']]]);
    $p = dg_find(DigestService::build([$plain], [], null, DG_SINCE, DG_NOW), 'needs_prompt', 'q-plain') ?? [];
    assert_equal(['Run the tests?', ['Yes', 'No']], [$p['question'] ?? null, $p['options'] ?? null], 'an ordinary prompt: blocked_reason and the labels of prompt_options');
    assert_true(!array_key_exists('needs_andres', $plain), 'and the fixture row really has no needs_andres key');
});

inbox_group('build: conversations that are not listed any more', static function (): void {
    $done = 'dddddddd-1111-4111-8111-dddddddddddd';
    $safe = 'dddddddd-2222-4222-8222-dddddddddddd';
    $cont = 'dddddddd-3333-4333-8333-dddddddddddd';
    $wait = 'eeeeeeee-4444-4444-8444-eeeeeeeeeeee';
    $nostate = 'eeeeeeee-5555-4555-8555-eeeeeeeeeeee';
    $records = [
        $done => ['state' => ['value' => 'All planned work is done.', 'at' => DG_SINCE + 100], 'goal' => ['value' => 'Ship docs', 'at' => DG_SINCE - 50]],
        $safe => ['state' => ['value' => 'Safe to archive this session.', 'at' => DG_SINCE + 300]],
        $cont => ['state' => ['value' => 'Continue in a different session: the shop one', 'at' => DG_SINCE + 200]],
        $wait => ['state' => ['value' => 'Waiting on Andres: pick', 'at' => DG_SINCE + 400], 'goal' => ['value' => 'Old worker goal', 'at' => DG_SINCE - 5000]],
        $nostate => ['now' => ['value' => 'writing', 'at' => DG_SINCE + 50]],
    ];
    $digest = DigestService::build([], $records, null, DG_SINCE, DG_NOW);
    $doneIds = array_column($digest['groups']['done'], 'conversation_id');
    assert_equal([$safe, $cont, $done], $doneIds, 'a finished or handed-over state is done, newest state.at first');
    $first = $digest['groups']['done'][2] ?? [];
    assert_true(array_key_exists('name', $first), 'name is a key of an unlisted item even when null');
    assert_equal([null, false, 'Ship docs'], [$first['name'] ?? null, $first['listed'] ?? null, $first['headline'] ?? null], 'an unlisted item has no name, listed false and the goal as headline');
    assert_equal('/session?agent_session_id=' . $done, $first['url'] ?? null, 'and a url by conversation id');
    assert_equal(['value' => 'All planned work is done.', 'at' => DG_SINCE + 100], $first['state'] ?? null, 'with its state');
    $problemIds = array_column($digest['groups']['problems'], 'conversation_id');
    sort($problemIds);
    assert_equal([$wait, $nostate], $problemIds, 'any other state, or none, is a problem');

    foreach ($digest['groups']['problems'] as $item) {
        assert_true(array_key_exists('name', $item), 'name is a key of an unlisted problem even when null');
        assert_equal([true, false, null], [$item['ended'] ?? null, $item['listed'] ?? null, $item['name'] ?? null], 'an unlisted problem has ended true, listed false and no name');
    }

    $byId = array_column($digest['groups']['problems'], null, 'conversation_id');
    assert_equal('Old worker goal', $byId[$wait]['headline'] ?? null, 'its headline is the goal');
    assert_equal('conversation eeeeeeee', $byId[$nostate]['headline'] ?? null, 'or "conversation " plus 8 characters of the id');
    assert_equal(0, $digest['idle_count'] ?? null, 'unlisted conversations are never idle');
});

inbox_group('build: the away snapshot names sessions that ended during the absence', static function (): void {
    $gone = 'ffffffff-1111-4111-8111-ffffffffffff';
    $idleGone = 'ffffffff-2222-4222-8222-ffffffffffff';
    $stated = 'ffffffff-3333-4333-8333-ffffffffffff';
    $listedConv = 'ffffffff-4444-4444-8444-ffffffffffff';
    $away = ['since' => DG_SINCE, 'until' => null, 'note' => 'out', 'snapshot' => [
        ['name' => 'snap-gone', 'conversation_id' => $gone, 'bucket' => 'running'],
        ['name' => 'snap-waiting', 'conversation_id' => 'ffffffff-6666-4666-8666-ffffffffffff', 'bucket' => 'needs_prompt'],
        ['name' => 'snap-idle', 'conversation_id' => $idleGone, 'bucket' => 'idle'],
        ['name' => 'snap-stated', 'conversation_id' => $stated, 'bucket' => 'running'],
        ['name' => 'snap-listed', 'conversation_id' => $listedConv, 'bucket' => 'running'],
    ]];
    $rows = [dg_row('snap-listed', 'running', ['agent_session_id' => $listedConv])];
    $records = [$stated => ['state' => ['value' => 'All planned work is done.', 'at' => DG_SINCE + 10]]];
    $digest = DigestService::build($rows, $records, $away, DG_SINCE, DG_NOW);
    $problemIds = array_column($digest['groups']['problems'], 'conversation_id');
    sort($problemIds);
    assert_equal(['ffffffff-1111-4111-8111-ffffffffffff', 'ffffffff-6666-4666-8666-ffffffffffff'], $problemIds, 'a vanished session that was running or waiting is a problem');

    foreach ($digest['groups']['problems'] as $item) {
        assert_equal([true, false], [$item['ended'] ?? null, $item['listed'] ?? null], 'with ended true and listed false');
        assert_equal('/session?agent_session_id=' . $item['conversation_id'], $item['url'] ?? null, 'and its url by conversation id');
    }

    assert_equal([$stated], array_column($digest['groups']['done'], 'conversation_id'), 'a vanished session with a session_state row is judged by it, once (here: done)');
    assert_equal(['snap-listed'], dg_names($digest['groups']['running']), 'a snapshot session that is still listed is not added again');
    assert_equal(false, in_array($idleGone, array_column(array_merge(...array_values($digest['groups'])), 'conversation_id'), true), 'a vanished session that was idle is not reported');
    $withoutAway = DigestService::build($rows, $records, null, DG_SINCE, DG_NOW);
    assert_equal([], $withoutAway['groups']['problems'], 'without an away the snapshot does not exist: no problems');
});

inbox_group('build: a snapshot entry matches a listed row by conversation id when both have one, else by name (Contract 11.11)', static function (): void {
    $renamed = 'ffffffff-7777-4777-8777-ffffffffffff';
    $other = 'ffffffff-8888-4888-8888-ffffffffffff';
    $third = 'ffffffff-9999-4999-8999-ffffffffffff';
    $away = ['since' => DG_SINCE, 'until' => null, 'note' => null, 'snapshot' => [
        ['name' => 'old-name', 'conversation_id' => $renamed, 'bucket' => 'running'],
        ['name' => 'no-conv', 'conversation_id' => null, 'bucket' => 'running'],
        ['name' => 'reused', 'conversation_id' => $other, 'bucket' => 'running'],
        ['name' => 'name-only', 'conversation_id' => $third, 'bucket' => 'running'],
    ]];
    $rows = [
        dg_row('new-name', 'running', ['agent_session_id' => $renamed]),
        dg_row('no-conv', 'running', ['agent_session_id' => null]),
        dg_row('reused', 'running', ['agent_session_id' => 'ffffffff-aaaa-4aaa-8aaa-ffffffffffff']),
        dg_row('name-only', 'running', ['agent_session_id' => null]),
    ];
    $digest = DigestService::build($rows, [], $away, DG_SINCE, DG_NOW);
    $problems = array_column($digest['groups']['problems'], 'conversation_id');
    sort($problems);
    assert_equal([$other], $problems, 'only the entry whose conversation is not in any listed row is reported: a renamed session is matched by its conversation id, a row with no conversation by name, and an entry with an id is not matched by name to a row that has a different id');
    $running = array_map(static fn (array $i): string => (string)$i['name'], $digest['groups']['running']);
    sort($running);
    assert_equal(['name-only', 'new-name', 'no-conv', 'reused'], $running, 'the listed rows are not added twice');
});

inbox_group('build: url values are URL-encoded (Contract 22)', static function (): void {
    $name = 'odd name&x=1#frag?q/é';
    $conversation = 'id with&amp=1#hash';
    $byName = dg_row($name, 'running', ['agent_session_id' => null]);
    $byConversation = dg_row('plain-name', 'running', ['agent_session_id' => $conversation]);
    $unlisted = ['unl id&x=1 #y' => ['state' => ['value' => 'All planned work is done.', 'at' => DG_SINCE + 5]]];
    $away = ['since' => DG_SINCE, 'until' => null, 'note' => null, 'snapshot' => [['name' => 'snap name&z=1#f', 'conversation_id' => null, 'bucket' => 'running']]];
    $digest = DigestService::build([$byName, $byConversation], $unlisted, $away, DG_SINCE, DG_NOW);
    $check = static function (?array $item, string $param, string $expected, string $label): void {
        $url = (string)($item['url'] ?? '');
        assert_true($url !== '' && !preg_match('/[\s#]/', $url) && substr_count($url, '&') === 0 && substr_count($url, '?') === 1, "{$label}: the url has no raw space, #, & or extra ? (got {$url})");
        $parts = parse_url($url);
        parse_str((string)($parts['query'] ?? ''), $query);
        assert_equal([$param => $expected], $query, "{$label}: the query decodes to exactly the one value");
        assert_equal('/session', $parts['path'] ?? null, "{$label}: on /session");
    };
    $check(dg_find($digest, 'running', $name), 'session', $name, 'a session name');
    $check(array_column($digest['groups']['running'], null, 'name')['plain-name'] ?? null, 'agent_session_id', $conversation, 'a conversation id');
    $check($digest['groups']['done'][0] ?? null, 'agent_session_id', 'unl id&x=1 #y', 'an unlisted conversation');
    $snap = array_values(array_filter($digest['groups']['problems'], static fn (array $i): bool => $i['conversation_id'] === null))[0] ?? null;
    $check($snap, 'session', 'snap name&z=1#f', 'a snapshot entry with no conversation id');
    assert_equal('/session?session=h-none', DigestService::build([dg_row('h-none', 'running', ['agent_session_id' => null])], [], null, DG_SINCE, DG_NOW)['groups']['running'][0]['url'] ?? null, 'a plain name is unchanged');
});

inbox_group('render_text: an away that ended, the Contract example', static function (): void {
    $tz = new DateTimeZone('UTC');
    $since = gmmktime(14, 2, 0, 12, 3, 2026);
    $back = gmmktime(17, 40, 0, 12, 3, 2026);
    $digest = away_digest([
        'needs_prompt' => [away_item('imp', ['headline' => 'Importer fix', 'project' => ['key' => 'shop', 'label' => 'shop'], 'waiting_since' => $back - 4800, 'question' => 'Which column holds the SKU?', 'options' => ['sku', 'code']])],
        'done' => [away_item('docs', ['headline' => 'Docs refresh', 'project' => ['key' => 'sessioneer', 'label' => 'sessioneer'], 'state' => ['value' => 'All planned work is done.', 'at' => $back - 600],
            'last_commit' => ['sha' => 'abc1234def5678', 'subject' => 'Fix the index', 'at' => $back - 700], 'last_test' => ['command' => 'bash tests/run.sh', 'ok' => true, 'at' => $back - 650]])],
        'running' => [away_item('run', ['headline' => 'Big refactor'])],
        'problems' => [away_item('old', ['headline' => 'Old worker', 'project' => ['key' => 'shop', 'label' => 'shop'], 'name' => null, 'listed' => false, 'ended' => true, 'state' => ['value' => 'Continue in this session: finish the migration', 'at' => $back - 900]])],
    ], ['since' => $since, 'now' => $back, 'away' => ['since' => $since, 'until' => $back + 3600, 'note' => 'was fixing the importer', 'back_at' => $back], 'idle_count' => 4]);
    $lines = explode("\n", rtrim(DigestService::render_text($digest, $tz)));
    assert_equal('Away 14:02 to 17:40 (3 h 38 m). Note: was fixing the importer', $lines[0] ?? null, 'the note line comes first');
    $at = static fn (string $prefix): int => (int)array_search(true, array_map(static fn (string $l): bool => str_starts_with($l, $prefix), $lines), true);
    assert_equal(DigestService::LABELS['needs_prompt'] . ' (1)', $lines[1] ?? null, 'then the groups: the needs_prompt label and (count)');
    assert_true(str_starts_with($lines[2] ?? '', '- Importer fix [shop] waiting 1 h 20 m: Which column holds the SKU? Options: sku / code'), 'an item: headline, [project], waiting time, question and options');
    assert_true(preg_match('~^- Importer fix \[shop\] waiting 1 h 20 m: Which column holds the SKU\? Options: sku / code( / Type something)?$~', $lines[2] ?? '') === 1, 'with nothing else after the options except the Contract\'s optional "Type something"');
    assert_equal('Done (1)', $lines[3] ?? null, 'Done (count)');
    assert_equal('- Docs refresh [sessioneer] All planned work is done. Commit abc1234 Fix the index. Tests passed.', $lines[4] ?? null, 'a done item: state, short commit sha and subject, tests passed');
    assert_equal('Still running (1)', $lines[5] ?? null, 'Still running (count)');
    assert_true(str_contains($lines[6] ?? '', 'Big refactor'), 'a running item names its headline');
    assert_equal('Failed or ended (1)', $lines[7] ?? null, 'Failed or ended (count)');
    assert_equal('- Old worker [shop] ended. Last state: Continue in this session: finish the migration', $lines[8] ?? null, 'an ended item says ended and its last state');
    assert_equal('Idle: 4', $lines[count($lines) - 1] ?? null, 'the last line is Idle: n');
    assert_equal(10, count($lines), 'and nothing else (no empty group, no blank lines)');
    assert_true(!str_contains(implode("\n", $lines), 'Waiting on other work'), 'a group with no items is omitted, not printed as (0)');
    assert_equal(0, $at('Away'), 'the Away line is the first line');
});

inbox_group('render_text: each needs group prints under its own label, in dashboard order', static function (): void {
    $since = gmmktime(14, 2, 0, 12, 3, 2026);
    $back = gmmktime(17, 40, 0, 12, 3, 2026);
    $groups = [];

    foreach (['needs_decide', 'needs_review', 'needs_run', 'needs_prompt'] as $key) {
        $groups[$key] = [away_item($key, ['headline' => "H {$key}", 'waiting_since' => $back - 600, 'question' => "Q {$key}", 'options' => []])];
    }

    $digest = away_digest($groups, ['since' => $since, 'now' => $back, 'away' => ['since' => $since, 'until' => null, 'note' => null, 'back_at' => $back]]);
    $lines = explode("\n", rtrim(DigestService::render_text($digest, new DateTimeZone('UTC'))));
    $headers = array_values(array_filter($lines, static fn (string $l): bool => !str_starts_with($l, '-') && !str_starts_with($l, 'Away') && !str_starts_with($l, 'Idle')));
    $expected = array_map(static fn (string $k): string => DigestService::LABELS[$k] . ' (1)', ['needs_prompt', 'needs_run', 'needs_review', 'needs_decide']);
    assert_equal($expected, $headers, 'four headers, one per needs group, prompt then run then review then decide whatever the array order');
    assert_equal(4, count(array_filter($lines, static fn (string $l): bool => str_starts_with($l, '- H needs_'))), 'one line per item, each under its group');
});

inbox_group('render_text: the time zone is the one given', static function (): void {
    $since = gmmktime(14, 2, 0, 12, 3, 2026);
    $back = gmmktime(17, 40, 0, 12, 3, 2026);
    $digest = away_digest(['running' => [away_item('r')]], ['since' => $since, 'now' => $back, 'away' => ['since' => $since, 'until' => null, 'note' => null, 'back_at' => $back]]);
    $first = explode("\n", DigestService::render_text($digest, new DateTimeZone('America/New_York')))[0] ?? '';
    assert_true(str_starts_with($first, 'Away 09:02 to 12:40 (3 h 38 m)'), 'December in New York is UTC-5: 09:02 to 12:40 (got ' . $first . ')');
    assert_true(!str_contains($first, 'Note:'), 'no note, no "Note:"');
    $before = date_default_timezone_get();
    date_default_timezone_set('Asia/Tokyo');

    try {
        $default = explode("\n", DigestService::render_text($digest))[0] ?? '';
        $viaNull = explode("\n", DigestService::render_text($digest, null))[0] ?? '';
    } finally {
        date_default_timezone_set($before);
    }

    assert_true(str_starts_with($default, 'Away 23:02 to 02:40 (3 h 38 m)'), 'without a time zone the PHP default is used (Tokyo, UTC+9): 23:02 to 02:40 (got ' . $default . ')');
    assert_equal($default, $viaNull, 'and an explicit null is the same');
});

inbox_group('render_text: while still away the first line says "Away since" with the time so far (Contract 11.10)', static function (): void {
    $tz = new DateTimeZone('UTC');
    $since = gmmktime(14, 2, 0, 12, 3, 2026);
    $now = gmmktime(16, 12, 0, 12, 3, 2026);
    $digest = static fn (?int $until, ?string $note): array => away_digest(['running' => [away_item('r')]], ['since' => $since, 'now' => $now, 'away' => ['since' => $since, 'until' => $until, 'note' => $note, 'back_at' => null]]);
    $first = static fn (array $d): string => explode("\n", DigestService::render_text($d, $tz))[0] ?? '';
    assert_equal('Away since 14:02 (2 h 10 m so far).', $first($digest(null, null)), 'no note and no return time');
    assert_equal('Away since 14:02 (2 h 10 m so far). Note: fixing the importer', $first($digest(null, 'fixing the importer')), 'with a note');
    assert_equal('Away since 14:02 (2 h 10 m so far). Back around 16:00.', $first($digest(gmmktime(16, 0, 0, 12, 3, 2026), null)), 'with a return time and no note');
    $both = $first($digest(gmmktime(16, 0, 0, 12, 3, 2026), 'fixing the importer'));
    assert_true(str_starts_with($both, 'Away since 14:02 (2 h 10 m so far). Note: fixing the importer') && str_ends_with($both, ' Back around 16:00.'), 'with both: the note, then " Back around 16:00." (got ' . $both . ')');
    $ended = away_digest(['running' => [away_item('r')]], ['since' => $since, 'now' => $now, 'away' => ['since' => $since, 'until' => null, 'note' => null, 'back_at' => $now]]);
    assert_true(str_starts_with($first($ended), 'Away 14:02 to 16:12 (2 h 10 m).'), 'an away that ended keeps the "Away 14:02 to 16:12" form');
});

inbox_group('render_text: no away, and an empty digest', static function (): void {
    $tz = new DateTimeZone('UTC');
    $since = gmmktime(9, 15, 0, 12, 3, 2026);
    $now = gmmktime(17, 40, 0, 12, 3, 2026);
    $empty = away_digest([], ['since' => $since, 'now' => $now]);
    assert_equal(['Since 09:15 (8 h 25 m).', 'Nothing changed.'], explode("\n", rtrim(DigestService::render_text($empty, $tz))), 'an empty digest with no away: the Since line and "Nothing changed."');
    $some = away_digest(['waiting' => [away_item('w', ['headline' => 'Waiter'])]], ['since' => $since, 'now' => $now, 'idle_count' => 2]);
    $lines = explode("\n", rtrim(DigestService::render_text($some, $tz)));
    assert_equal('Since 09:15 (8 h 25 m).', $lines[0] ?? null, 'a digest with no away starts with the Since line');
    assert_equal('Waiting on other work (1)', $lines[1] ?? null, 'a non-empty digest lists its groups');
    assert_equal('Idle: 2', $lines[count($lines) - 1] ?? null, 'and ends with the Idle line');
    assert_true(!in_array('Nothing changed.', $lines, true), 'and does not say nothing changed');
    $away = away_digest([], ['since' => $since, 'now' => $now, 'away' => ['since' => $since, 'until' => null, 'note' => 'out', 'back_at' => $now]]);
    $text = DigestService::render_text($away, $tz);
    assert_true(str_starts_with($text, 'Away 09:15 to 17:40 (8 h 25 m). Note: out'), 'an empty digest of an away still opens with the note line');
    assert_contains('Nothing changed.', $text, 'and says nothing changed');
});

test_exit();
