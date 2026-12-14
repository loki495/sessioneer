<?php

declare(strict_types=1);

/**
 * Codex "open ask" feature, slice A, push side (Contract G), written before the implementation. Intent notes:
 *  - wait keys: a row with an open ask and no pending prompt is keyed "a:<id>" of its newest open ask (by asked_at, not
 *    list position); a pending prompt key wins; with neither the existing status key is used;
 *  - plan: one push per ask id (first sighting pushes, the same key does not, a new ask id does), the grace and away
 *    rules of the other waits apply, first run seeds without pushing; closing the newest ask while an older one stays
 *    open must not push the older one again (asked_at <= the prior alert's sent_at keeps the prior entry); the last
 *    open ask closing drops the alert like any ended wait;
 *  - content: push_ask_title is "<title> asks"; push_ask_body is the newest open ask's question, its options in
 *    [A / B], then "(+N more)", all passed through push_truncate.
 */

require __DIR__ . '/lib/session_state.php';
require __DIR__ . '/lib/away.php';

state_env('push-asks');

use HostAgent\Services\NotificationContentBuilder;
use HostAgent\Services\PushAlertService;

const PK_NOW = 1_800_000_000;
const PK_LEVELS = ['needs_you' => 'now', 'finished' => 'digest', 'problem' => 'digest'];

/** @param list<string> $options */
function pk_ask(string $id, string $question, array $options, string $state, int $asked, ?int $closed = null): array
{
    return ['id' => $id, 'question' => $question, 'options' => $options, 'state' => $state, 'asked_at' => $asked, 'updated_at' => $closed ?? $asked, 'closed_at' => $closed];
}

/**
 * A working Codex session with an open-ask wait: no pending prompt, inbox bucket needs_you, since the newest open ask.
 *
 * @param list<array<string, mixed>> $asks
 * @param array<string, mixed> $over
 */
function pk_row(string $name, array $asks, array $over = [], string $bucket = 'running'): array
{
    $open = array_filter($asks, static fn (array $a): bool => ($a['state'] ?? '') === 'open');
    $since = $open === [] ? null : max(array_column($open, 'asked_at'));
    $row = inbox_ui_row($name, $bucket, [
        'record' => ['asks' => ['value' => $asks, 'at' => PK_NOW - 100]],
        'inbox' => $open === [] ? [] : ['bucket' => 'needs_you', 'since' => $since],
    ] + $over);

    return $row;
}

/** @param list<array<string, mixed>> $rows @param array<string, array{key: string, sent_at: int}> $sent */
function pk_plan(array $rows, bool $away = false, array $sent = [], bool $seeded = true, array $levels = PK_LEVELS, int $grace = 120, int $now = PK_NOW): array
{
    return PushAlertService::plan($rows, $away, $sent, $seeded, $now, $levels, $grace);
}

/** @return list<string> */
function pk_names(array $plan): array
{
    $names = array_map(static fn (array $s): string => (string)$s['name'], $plan['send'] ?? []);
    sort($names);

    return $names;
}

inbox_group('plan: the first sighting of an open ask pushes under an "a:<id>" key', static function (): void {
    $row = pk_row('k1', [pk_ask('db', 'Which database?', ['SQLite', 'Postgres'], 'open', PK_NOW - 300)]);
    $plan = pk_plan([$row]);
    assert_equal(['k1'], pk_names($plan), 'a working session with an open ask and no prompt is pushed once past the grace');
    assert_equal(['k1' => ['key' => 'a:db', 'sent_at' => PK_NOW]], $plan['alerts'] ?? null, 'the alert key is a: plus the ask id, with the send time');
    $item = $plan['send'][0] ?? [];
    assert_equal('needs_you', $item['kind'] ?? null, 'kind is needs_you');
    assert_equal(NotificationContentBuilder::push_ask_title($row), $item['title'] ?? null, 'the title is push_ask_title');
    assert_equal('Title k1 asks', $item['title'] ?? null, 'which reads "<title> asks"');
    assert_equal(NotificationContentBuilder::push_ask_body($row), $item['body'] ?? null, 'the body is push_ask_body');
    assert_equal('Which database? [SQLite / Postgres]', $item['body'] ?? null, 'the question and its options');
    assert_equal('/session?session=k1', $item['url'] ?? null, 'it opens the session page');
});

inbox_group('plan: the same key never pushes twice, a new ask id does', static function (): void {
    $asks = [pk_ask('db', 'Which database?', [], 'open', PK_NOW - 300)];
    $first = pk_plan([pk_row('k1', $asks)]);
    $again = pk_plan([pk_row('k1', $asks)], false, $first['alerts'], true, PK_LEVELS, 120, PK_NOW + 30);
    assert_equal([], $again['send'] ?? null, 'the next tick with the same open ask: nothing');
    assert_equal($first['alerts'], $again['alerts'] ?? null, 'and the alert is kept as it was, old sent_at included');
    $away = pk_plan([pk_row('k1', $asks)], true, $first['alerts']);
    assert_equal([], $away['send'] ?? null, 'also while away');
    $reworded = [pk_ask('db', 'Which database, really?', ['x'], 'open', PK_NOW - 300)];
    assert_equal([], pk_plan([pk_row('k1', $reworded)], false, $first['alerts'])['send'] ?? null, 'a reworded ask keeps its id and so its key: nothing');

    $second = [pk_ask('db', 'Which database?', [], 'open', PK_NOW - 300), pk_ask('cache', 'Which cache?', [], 'open', PK_NOW - 200)];
    $plan = pk_plan([pk_row('k1', $second)], false, ['k1' => ['key' => 'a:db', 'sent_at' => PK_NOW - 250]]);
    assert_equal(['k1'], pk_names($plan), 'a newer ask asked after the prior alert was sent pushes');
    assert_equal(['k1' => ['key' => 'a:cache', 'sent_at' => PK_NOW]], $plan['alerts'] ?? null, 'and the alert moves to the newer key');
});

inbox_group('plan: the wait key is the newest open ask by asked_at', static function (): void {
    $asks = [
        pk_ask('newest', 'N?', [], 'open', PK_NOW - 100),
        pk_ask('older', 'O?', [], 'open', PK_NOW - 400),
        pk_ask('closed', 'C?', [], 'done', PK_NOW - 50, PK_NOW - 40),
    ];
    $plan = pk_plan([pk_row('k1', $asks)], true);
    assert_equal('a:newest', $plan['alerts']['k1']['key'] ?? null, 'the open ask with the highest asked_at, whatever its list position and ignoring a newer closed one');
    $plan = pk_plan([pk_row('k1', array_reverse($asks))], true);
    assert_equal('a:newest', $plan['alerts']['k1']['key'] ?? null, 'the list order does not matter');
});

inbox_group('plan: a pending prompt key wins, an ask beats the status line', static function (): void {
    $asks = [pk_ask('db', 'Which?', [], 'open', PK_NOW - 300)];
    $prompt = inbox_ui_row('k2', 'needs_you', ['since' => PK_NOW - 300, 'record' => ['asks' => ['value' => $asks, 'at' => PK_NOW - 300]]]);
    $plan = pk_plan([$prompt]);
    assert_equal('r:req-k2', $plan['alerts']['k2']['key'] ?? null, 'with a pending prompt the prompt key is used, not the ask key');
    assert_equal(NotificationContentBuilder::push_blocked_title($prompt), $plan['send'][0]['title'] ?? null, 'and the prompt push content is used, not the ask title');
    assert_true(($plan['send'][0]['title'] ?? '') !== 'Title k2 asks', 'the title is not the ask title');

    $status = inbox_ui_row('k3', 'needs_you_status', ['since' => PK_NOW - 300, 'record' => ['asks' => ['value' => $asks, 'at' => PK_NOW - 300]]]);
    assert_equal('a:db', pk_plan([$status])['alerts']['k3']['key'] ?? null, 'a status-line wait plus an open ask and no prompt: the ask key');

    $closed = [pk_ask('db', 'Which?', [], 'done', PK_NOW - 300, PK_NOW - 200)];
    $status = inbox_ui_row('k4', 'needs_you_status', ['since' => PK_NOW - 300, 'record' => ['asks' => ['value' => $closed, 'at' => PK_NOW - 200]]]);
    $key = pk_plan([$status])['alerts']['k4']['key'] ?? '';
    assert_true(str_starts_with($key, 's:'), 'with only closed asks the status key is used (got ' . $key . ')');
    $plain = inbox_ui_row('k5', 'needs_you_status', ['since' => PK_NOW - 300]);
    assert_true(str_starts_with(pk_plan([$plain])['alerts']['k5']['key'] ?? '', 's:'), 'and with no asks at all');
});

inbox_group('plan: timing, levels and the first run', static function (): void {
    $asks = [pk_ask('db', 'Which?', [], 'open', PK_NOW - 60)];
    $row = pk_row('k1', $asks);
    $present = pk_plan([$row]);
    assert_equal([], $present['send'] ?? null, 'present, asked 60 s ago of a 120 s grace: not yet');
    assert_equal([], $present['alerts'] ?? null, 'and no alert is stored for it');
    assert_equal(['k1'], pk_names(pk_plan([$row], true)), 'away: pushed at once');
    $due = pk_row('k1', [pk_ask('db', 'Which?', [], 'open', PK_NOW - 120)]);
    assert_equal(['k1'], pk_names(pk_plan([$due])), 'asked exactly the grace ago: pushed');
    $digest = pk_plan([$due], true, [], true, ['needs_you' => 'digest'] + PK_LEVELS);
    assert_equal([], $digest['send'] ?? null, 'at level digest nothing is pushed');
    assert_equal('a:db', $digest['alerts']['k1']['key'] ?? null, 'but the ask is stored as sent');
    $seed = pk_plan([$due], true, [], false, ['needs_you' => 'now', 'finished' => 'now', 'problem' => 'now']);
    assert_equal([], $seed['send'] ?? null, 'the first, unseeded run pushes nothing even away and at level now');
    assert_equal('a:db', $seed['alerts']['k1']['key'] ?? null, 'and stores the current open ask');
    assert_equal([], pk_plan([$due], false, $seed['alerts'])['send'] ?? null, 'so it stays silent after seeding');
    $prior = ['k1' => ['key' => 'r:old', 'sent_at' => PK_NOW - 900]];
    assert_equal(['k1'], pk_names(pk_plan([$due], false, $prior)), 'a prior prompt alert is not an ask alert: the ask is a first sighting and pushes');
    $prior = ['k1' => ['key' => 's:abc', 'sent_at' => PK_NOW - 900]];
    assert_equal(['k1'], pk_names(pk_plan([$due], false, $prior)), 'also after a status-line alert');
});

inbox_group('plan: closing the newest ask while an older one stays open does not push the older one', static function (): void {
    $stored = ['k1' => ['key' => 'a:newer', 'sent_at' => PK_NOW - 250]];
    $asks = [pk_ask('older', 'Older?', [], 'open', PK_NOW - 600), pk_ask('newer', 'Newer?', [], 'done', PK_NOW - 300, PK_NOW - 100)];
    $plan = pk_plan([pk_row('k1', $asks)], false, $stored);
    assert_equal([], $plan['send'] ?? null, 'the older ask was asked before the prior alert was sent: nothing is pushed');
    assert_equal($stored, $plan['alerts'] ?? null, 'and the prior alert entry is kept as it was');
    assert_equal([], pk_plan([pk_row('k1', $asks)], true, $stored)['send'] ?? null, 'also while away');

    $equal = ['k1' => ['key' => 'a:newer', 'sent_at' => PK_NOW - 600]];
    assert_equal([], pk_plan([pk_row('k1', $asks)], false, $equal)['send'] ?? null, 'asked_at equal to the prior sent_at counts as already announced');
    $after = ['k1' => ['key' => 'a:newer', 'sent_at' => PK_NOW - 601]];
    assert_equal(['k1'], pk_names(pk_plan([pk_row('k1', $asks)], false, $after)), 'asked one second after the prior alert was sent: pushed');
});

inbox_group('plan: the last open ask closing drops the alert', static function (): void {
    $stored = ['k1' => ['key' => 'a:db', 'sent_at' => PK_NOW - 250]];
    $closed = [pk_ask('db', 'Which?', [], 'done', PK_NOW - 300, PK_NOW - 100)];
    $plan = pk_plan([pk_row('k1', $closed, [], 'idle')], false, $stored);
    assert_equal([], $plan['alerts'] ?? null, 'with no open ask left and the session idle the alert entry is dropped');
    assert_equal([], $plan['send'] ?? null, 'and nothing is pushed');
    $dismissed = [pk_ask('db', 'Which?', [], 'dismissed', PK_NOW - 300, PK_NOW - 100)];
    assert_equal([], pk_plan([pk_row('k1', $dismissed, [], 'running')], false, $stored)['alerts'] ?? null, 'a dismissed last ask drops it too');
    assert_equal([], pk_plan([], false, $stored)['alerts'] ?? null, 'a session no longer listed loses it as before');
    $reopened = [pk_ask('db', 'Which?', [], 'open', PK_NOW - 50)];
    assert_equal(['k1'], pk_names(pk_plan([pk_row('k1', $reopened)], true, $plan['alerts'])), 'the same ask id reopened afterwards is a new wait and pushes again');
    $other = ['k2' => ['key' => 'a:x', 'sent_at' => PK_NOW - 250]];
    $both = pk_plan([pk_row('k1', $closed, [], 'idle'), pk_row('k2', [pk_ask('x', 'X?', [], 'open', PK_NOW - 300)])], false, $stored + $other);
    assert_equal(['k2' => $other['k2']], $both['alerts'] ?? null, 'sessions are independent: only the one with an open ask keeps its alert');
});

inbox_group('push_ask_title', static function (): void {
    assert_equal('Title k1 asks', NotificationContentBuilder::push_ask_title(pk_row('k1', [pk_ask('a', 'A?', [], 'open', 1)])), 'push_notification_title plus " asks"');
    assert_equal('Fix login asks', NotificationContentBuilder::push_ask_title(['title' => 'Fix login']), 'a plain title');
    assert_equal('alpha asks', NotificationContentBuilder::push_ask_title(['workdir' => '/home/u/www/alpha']), 'with no title the same fallback as the other pushes');
    assert_equal('Coding session asks', NotificationContentBuilder::push_ask_title([]), 'and the generic one');
    $row = ['title' => '✳ Icon title'];
    assert_equal(NotificationContentBuilder::push_notification_title($row) . ' asks', NotificationContentBuilder::push_ask_title($row), 'it always equals push_notification_title plus " asks"');
});

inbox_group('push_ask_body', static function (): void {
    $body = static fn (array $asks): string => NotificationContentBuilder::push_ask_body(pk_row('k1', $asks));
    assert_equal('Which database?', $body([pk_ask('db', 'Which database?', [], 'open', 100)]), 'a question with no options is the question alone');
    assert_equal('Which database? [SQLite / Postgres]', $body([pk_ask('db', 'Which database?', ['SQLite', 'Postgres'], 'open', 100)]), 'options follow in brackets, joined by " / "');
    assert_equal('Q? [Only]', $body([pk_ask('db', 'Q?', ['Only'], 'open', 100)]), 'a single option');
    $three = [pk_ask('a', 'Oldest?', [], 'open', 100), pk_ask('c', 'Newest?', ['x', 'y'], 'open', 300), pk_ask('b', 'Middle?', [], 'open', 200)];
    assert_equal('Newest? [x / y] (+2 more)', $body($three), 'the newest by asked_at, its options, then how many others are open');
    assert_equal('Newest? (+1 more)', $body([pk_ask('c', 'Newest?', [], 'open', 300), pk_ask('b', 'Middle?', ['p'], 'open', 200)]), '(+1 more) with no options on the newest');
    $mixed = [pk_ask('a', 'Open old?', [], 'open', 100), pk_ask('b', 'Closed newest?', [], 'done', 400, 410), pk_ask('c', 'Dismissed?', [], 'dismissed', 300, 310), pk_ask('d', 'Open new?', ['y'], 'open', 200)];
    assert_equal('Open new? [y] (+1 more)', $body($mixed), 'closed and dismissed asks are neither the newest nor counted');

    $long = str_repeat('q', 300);
    assert_equal(NotificationContentBuilder::push_truncate($long . ' [a / b] (+1 more)'), $body([pk_ask('c', $long, ['a', 'b'], 'open', 300), pk_ask('b', 'Other?', [], 'open', 200)]), 'a long body goes through push_truncate (140 characters and an ellipsis)');
    $multi = str_repeat('é', 200);
    $out = $body([pk_ask('c', $multi, [], 'open', 300)]);
    assert_equal(str_repeat('é', 140) . '…', $out, 'multibyte text is truncated by character');
});

test_exit();
