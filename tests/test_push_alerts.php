<?php

declare(strict_types=1);

/**
 * Phase 4 (away, back and digest), the notification rules of Contract 3 in PushAlertService: plan() (pure: rows,
 * stored alerts, times and levels in; pushes and the new alert table out), levels() and grace() (host environment,
 * read on every call). Written before the implementation, from the Contract only. Intent notes per group:
 *  - levels and grace: defaults, the two values, an unknown value means the default, the grace range 0 to 3600;
 *  - needs-you timing: away pushes at once; present waits for the grace (the boundary pushes); nothing is stored for a
 *    wait that was not pushed;
 *  - alert keys: a pending prompt uses InboxWaitStore::key_for(), a status-line wait "s:" plus a hash that follows
 *    the status line's value and time; the same key never pushes twice, a new key does;
 *  - clearing: a session that leaves every needs_* bucket, or is no longer listed, loses its alert, so the same prompt can push again;
 *  - first run (not seeded): every current wait is stored as sent and nothing is pushed, away or not;
 *  - content: the prompt push keeps today's blocked title, body and Approve/Deny actions; the status-line push is
 *    "<headline> needs you" with the text after "Waiting on Andres to <run|review|decide>:" cut at 140; both open /session?session=<name>;
 *  - level digest: a kind at digest level never produces a push;
 *  - problem: "<headline> stopped" with the error text, once per (session, error text or quota), no grace.
 *  - unknown quota (Contract 19): a row whose quota_exhausted is null keeps a stored "p:quota" alert, only false clears it.
 *  - needs buckets (needs_prompt, needs_run, needs_review, needs_decide): each is a needs-you alert governed by the one
 *    needs_you level; the alert key includes the bucket, so a wait that changes bucket pushes again; the text names the kind.
 * Assumptions where the Contract is silent: plan() levels is {needs_you, finished, problem} => now|digest and send items'
 * kind is "needs_you" or "problem"; a problem push needs no grace; an annotated row carries inbox.bucket and inbox.since.
 */

require __DIR__ . '/lib/session_state.php';
require __DIR__ . '/lib/away.php';

state_env('push-alerts');

use HostAgent\Services\NotificationContentBuilder;
use HostAgent\Services\PushAlertService;
use HostAgent\Services\PushDeliveryService;
use HostAgent\Stores\InboxWaitStore;

const PA_NOW = 1_800_000_000;
const PA_LEVELS = ['needs_you' => 'now', 'finished' => 'digest', 'problem' => 'digest'];

/** @param array<string, string> $over */
function pa_levels(array $over = []): array
{
    return $over + PA_LEVELS;
}

/** @param list<array<string, mixed>> $rows @param array<string, array{key: string, sent_at: int}> $sent */
function pa_plan(array $rows, bool $away = false, array $sent = [], bool $seeded = true, array $levels = PA_LEVELS, int $grace = 120, int $now = PA_NOW): array
{
    return PushAlertService::plan($rows, $away, $sent, $seeded, $now, $levels, $grace);
}

/** The value of a key that must be present in a send item, even when it is null. @param array<string, mixed>|null $item */
function pa_key(?array $item, string $key, string $label): mixed
{
    assert_true(is_array($item) && array_key_exists($key, $item), "{$label}: the item has the key \"{$key}\"");

    return $item[$key] ?? null;
}

/** @param array<string, mixed> $plan @return list<string> */
function pa_names(array $plan): array
{
    $names = array_map(static fn (array $s): string => (string)$s['name'], $plan['send'] ?? []);
    sort($names);

    return $names;
}

/** @return array<string, mixed>|null */
function pa_one(array $plan, string $name): ?array
{
    foreach ($plan['send'] ?? [] as $item) {
        if (($item['name'] ?? null) === $name) {
            return $item;
        }
    }

    return null;
}

inbox_group('levels(): defaults, the two values, unknown values', static function (): void {
    foreach (['PUSH_LEVEL_NEEDS_YOU', 'PUSH_LEVEL_FINISHED', 'PUSH_LEVEL_PROBLEM'] as $key) {
        putenv($key);
    }

    assert_equal(PA_LEVELS, PushAlertService::levels(), 'defaults: needs you now, finished digest, problem digest');
    putenv('PUSH_LEVEL_NEEDS_YOU=digest');
    putenv('PUSH_LEVEL_FINISHED=now');
    putenv('PUSH_LEVEL_PROBLEM=now');
    assert_equal(['needs_you' => 'digest', 'finished' => 'now', 'problem' => 'now'], PushAlertService::levels(), 'each key reads its own variable');
    putenv('PUSH_LEVEL_NEEDS_YOU=banana');
    putenv('PUSH_LEVEL_FINISHED=');
    putenv('PUSH_LEVEL_PROBLEM=yes please');
    assert_equal(PA_LEVELS, PushAlertService::levels(), 'an unknown or empty value means that kind\'s default');
    putenv('PUSH_LEVEL_NEEDS_YOU=now');
    putenv('PUSH_LEVEL_FINISHED=digest');
    putenv('PUSH_LEVEL_PROBLEM=digest');
    assert_equal(PA_LEVELS, PushAlertService::levels(), 'the explicit defaults read the same');
    putenv('PUSH_LEVEL_FINISHED=now');
    assert_equal('now', PushAlertService::levels()['finished'] ?? null, 'a change in the environment is seen on the next call (read on every tick)');

    foreach (['PUSH_LEVEL_NEEDS_YOU', 'PUSH_LEVEL_FINISHED', 'PUSH_LEVEL_PROBLEM'] as $key) {
        putenv($key);
    }
});

inbox_group('grace(): default 120, 0 to 3600', static function (): void {
    putenv('PUSH_PRESENT_GRACE_SECONDS');
    assert_equal(120, PushAlertService::grace(), 'the default is 120 seconds');

    foreach ([0, 30, 600, 3600] as $value) {
        putenv("PUSH_PRESENT_GRACE_SECONDS={$value}");
        assert_equal($value, PushAlertService::grace(), "{$value} is accepted as it is");
    }

    putenv('PUSH_PRESENT_GRACE_SECONDS=abc');
    assert_equal(120, PushAlertService::grace(), 'text is not a number: the default');

    foreach (['-5', '99999'] as $value) {
        putenv("PUSH_PRESENT_GRACE_SECONDS={$value}");
        $grace = PushAlertService::grace();
        assert_true($grace >= 0 && $grace <= 3600, "{$value} is out of range: the result stays within 0 to 3600 (got {$grace})");
    }

    putenv('PUSH_PRESENT_GRACE_SECONDS');
});

inbox_group('plan: a prompt pushes after the present grace, at once while away', static function (): void {
    $row = inbox_ui_row('p1', 'needs_prompt', ['since' => PA_NOW - 300]);
    $plan = pa_plan([$row]);
    assert_equal(['p1'], pa_names($plan), 'present, waited 300 s of 120: pushed');
    assert_equal(['p1' => ['key' => 'r:req-p1', 'sent_at' => PA_NOW]], $plan['alerts'] ?? null, 'and the alert is stored with the Phase 3 wait key and the time');
    assert_equal(['p1' => ['key' => InboxWaitStore::key_for($row), 'sent_at' => PA_NOW]], $plan['alerts'] ?? null, 'which is InboxWaitStore::key_for() of the row');
    $fresh = inbox_ui_row('p1', 'needs_prompt', ['since' => PA_NOW - 119]);
    $plan = pa_plan([$fresh]);
    assert_equal([], $plan['send'] ?? null, 'present, waited 119 s: not yet');
    assert_equal([], $plan['alerts'] ?? null, 'and no alert is stored for a wait that was not pushed');
    assert_equal(['p1'], pa_names(pa_plan([inbox_ui_row('p1', 'needs_prompt', ['since' => PA_NOW - 120])])), 'waited exactly the grace: pushed (>=)');
    assert_equal([], pa_plan([$fresh], false, [], true, PA_LEVELS, 600)['send'] ?? null, 'a longer grace holds a 300 s wait back: 119 s of 600');
    assert_equal(['p1'], pa_names(pa_plan([inbox_ui_row('p1', 'needs_prompt', ['since' => PA_NOW - 600])], false, [], true, PA_LEVELS, 600)), 'and releases it at 600');
    assert_equal(['p1'], pa_names(pa_plan([inbox_ui_row('p1', 'needs_prompt', ['since' => PA_NOW])], false, [], true, PA_LEVELS, 0)), 'a grace of 0 pushes at once, also when present');
    $justNow = inbox_ui_row('p1', 'needs_prompt', ['since' => PA_NOW]);
    $away = pa_plan([$justNow], true);
    assert_equal(['p1'], pa_names($away), 'away: pushed although it started this second');
    assert_equal(['p1' => ['key' => 'r:req-p1', 'sent_at' => PA_NOW]], $away['alerts'] ?? null, 'and stored');
    assert_equal([], pa_plan([$justNow], true, [], true, ['needs_you' => 'digest'] + PA_LEVELS)['send'] ?? null, 'away with the needs_you level at digest: no push');
    assert_equal([], pa_plan([$fresh], false, [], true, ['needs_you' => 'digest'] + PA_LEVELS)['send'] ?? null, 'present with the level at digest: no push');
    $digestAway = pa_plan([$justNow], true, [], true, ['needs_you' => 'digest'] + PA_LEVELS);
    assert_equal(['p1' => ['key' => 'r:req-p1', 'sent_at' => PA_NOW]], $digestAway['alerts'] ?? null, 'away at digest: the wait is stored as sent although nothing is pushed (Contract 11.6)');
    $digestPresent = pa_plan([$row], false, [], true, ['needs_you' => 'digest'] + PA_LEVELS);
    assert_equal([[], ['p1']], [$digestPresent['send'] ?? null, array_keys((array)($digestPresent['alerts'] ?? []))], 'present, past the grace, at digest: stored as sent, not pushed');
    assert_equal([], pa_plan([$row], false, $digestPresent['alerts'], true, PA_LEVELS)['send'] ?? null, 'switching the level to now afterwards pushes nothing old');
    $second = inbox_ui_row('p2', 'needs_prompt', ['since' => PA_NOW - 300]);
    assert_equal(['p2'], pa_names(pa_plan([$row, $second], false, $digestPresent['alerts'], true, PA_LEVELS)), 'but a wait that appeared after the switch does push');
    assert_equal([], pa_plan([], true)['send'] ?? null, 'no rows, no pushes');
    assert_equal([], pa_plan([], true)['alerts'] ?? null, 'and no alerts');
});

inbox_group('plan: the push content of a prompt', static function (): void {
    $row = inbox_ui_row('c1', 'needs_prompt', ['since' => PA_NOW - 300, 'prompt_tool_name' => 'Bash', 'prompt_tool_input' => ['command' => 'rm /tmp/x']]);
    $item = pa_one(pa_plan([$row]), 'c1') ?? [];
    assert_equal('needs_you', $item['kind'] ?? null, 'kind is needs_you');
    assert_equal(NotificationContentBuilder::push_blocked_title($row), $item['title'] ?? null, 'the title is today\'s blocked title');
    assert_equal('Needs permission: Title c1', $item['title'] ?? null, 'for example "Needs permission: <title>"');
    assert_equal(NotificationContentBuilder::push_blocked_body($row), $item['body'] ?? null, 'the body is today\'s blocked body');
    assert_equal('rm /tmp/x', $item['body'] ?? null, 'the command being asked about');
    assert_equal(PushDeliveryService::approve_deny_actions('c1', $row['prompt_options']), $item['actions'] ?? null, 'the actions are today\'s Approve and Deny');
    assert_equal(['session' => 'c1', 'approve_option' => 1, 'deny_option' => 2], $item['actions'] ?? null, 'with the option numbers of Yes and No');
    assert_equal('/session?session=c1', $item['url'] ?? null, 'it opens the session page');
    assert_equal('/session?session=' . urlencode('odd name/x'), pa_one(pa_plan([inbox_ui_row('odd name/x', 'needs_prompt', ['since' => PA_NOW - 300])]), 'odd name/x')['url'] ?? null, 'the session name is url-encoded');
    $noActions = inbox_ui_row('c2', 'needs_prompt', ['since' => PA_NOW - 300, 'prompt_options' => [['number' => 1, 'label' => 'Only one']]]);
    assert_equal(null, pa_key(pa_one(pa_plan([$noActions]), 'c2'), 'actions', 'a Yes-less prompt'), 'a prompt with no Yes/No pair has no actions');
});

inbox_group('plan: a status-line wait', static function (): void {
    $row = inbox_ui_row('s1', 'needs_decide', ['since' => PA_NOW - 300]);
    $plan = pa_plan([$row]);
    $item = pa_one($plan, 's1') ?? [];
    assert_equal('needs_you', $item['kind'] ?? null, 'kind is needs_you');
    assert_true(str_starts_with((string)($item['title'] ?? ''), 'Title s1 ') && stripos((string)($item['title'] ?? ''), 'decide') !== false, 'the title is "<headline> ..." and names the kind decide (got ' . json_encode($item['title'] ?? null) . ')');
    assert_equal('pick a name', $item['body'] ?? null, 'the body is the text after "Waiting on Andres to decide:"');
    assert_equal(null, pa_key($item, 'actions', 'a status-line wait'), 'no Approve/Deny actions');
    assert_equal('/session?session=s1', $item['url'] ?? null, 'it opens the session page');
    $key = $plan['alerts']['s1']['key'] ?? '';
    assert_true(str_starts_with($key, 's:') && strlen($key) > 4, 'the alert key starts with "s:" (got ' . $key . ')');
    assert_equal(PA_NOW, $plan['alerts']['s1']['sent_at'] ?? null, 'and carries the time');
    assert_equal($key, pa_plan([$row], false, [], true, PA_LEVELS, 120, PA_NOW + 500)['alerts']['s1']['key'] ?? null, 'the key is stable: the same status line gives the same key later');
    $other = inbox_ui_row('s1', 'needs_decide', ['since' => PA_NOW - 300, 'record' => ['state' => ['value' => 'Waiting on Andres to decide: another question', 'at' => PA_NOW - 300]]]);
    assert_true(($key !== (pa_plan([$other])['alerts']['s1']['key'] ?? $key)), 'another status line text is another key');
    $later = inbox_ui_row('s1', 'needs_decide', ['since' => PA_NOW - 200, 'record' => ['state' => ['value' => 'Waiting on Andres to decide: pick a name', 'at' => PA_NOW - 200]]]);
    assert_true(($key !== (pa_plan([$later])['alerts']['s1']['key'] ?? $key)), 'the same text restated later (a new "at") is another key');
    $long = inbox_ui_row('s2', 'needs_decide', ['since' => PA_NOW - 300, 'record' => ['state' => ['value' => 'Waiting on Andres to decide: ' . str_repeat('y', 300), 'at' => PA_NOW - 300]]]);
    $body = (string)(pa_one(pa_plan([$long]), 's2')['body'] ?? '');
    assert_true(mb_strlen($body) >= 139 && mb_strlen($body) <= 141 && str_starts_with($body, str_repeat('y', 139)), 'a long line is cut at 140 characters (got ' . mb_strlen($body) . ')');
    assert_equal([], pa_plan([inbox_ui_row('s3', 'needs_decide', ['since' => PA_NOW - 60])])['send'] ?? null, 'a status-line wait also waits for the grace while present');
    assert_equal(['s3'], pa_names(pa_plan([inbox_ui_row('s3', 'needs_decide', ['since' => PA_NOW - 60])], true)), 'and pushes at once while away');
});

inbox_group('plan: a card waiting only on a plan review says so, not its unrelated status line', static function (): void {
    $row = inbox_ui_row('pr', 'needs_review', ['since' => PA_NOW - 300, 'record' => ['state' => ['value' => 'Safe to archive this session.', 'at' => PA_NOW - 300]]]);
    assert_equal('Its plan is ready for your review', pa_one(pa_plan([$row]), 'pr')['body'] ?? null, 'the body names the plan review');
});

inbox_group('plan: every needs bucket is a needs-you alert, its text names the kind, its key carries the bucket', static function (): void {
    $kinds = ['needs_prompt' => 'permission|input', 'needs_run' => 'run', 'needs_review' => 'review', 'needs_decide' => 'decide'];
    $keys = [];

    foreach ($kinds as $bucket => $word) {
        $row = inbox_ui_row("b-{$bucket}", $bucket, ['since' => PA_NOW - 300]);
        $plan = pa_plan([$row]);
        $item = pa_one($plan, "b-{$bucket}") ?? [];
        assert_equal(['b-' . $bucket], pa_names($plan), "{$bucket}: pushed past the grace");
        assert_equal('needs_you', $item['kind'] ?? null, "{$bucket}: the alert kind stays needs_you (one level for all four)");
        assert_true(preg_match('/' . $word . '/i', (string)($item['title'] ?? '') . ' ' . (string)($item['body'] ?? '')) === 1, "{$bucket}: the notification text names the kind \"{$word}\" (got " . json_encode([$item['title'] ?? null, $item['body'] ?? null]) . ')');
        assert_true(str_starts_with((string)($item['title'] ?? ''), $bucket === 'needs_prompt' ? 'Needs ' : "Title b-{$bucket}") || ($item['title'] ?? null) === "Title b-{$bucket} needs you", "{$bucket}: the title keeps the headline");
        assert_equal(['b-' . $bucket], pa_names(pa_plan([inbox_ui_row("b-{$bucket}", $bucket, ['since' => PA_NOW])], true)), "{$bucket}: away pushes at once");
        assert_equal([], pa_plan([inbox_ui_row("b-{$bucket}", $bucket, ['since' => PA_NOW - 60])])['send'] ?? null, "{$bucket}: present waits for the grace");
        assert_equal([], pa_plan([$row], false, [], true, ['needs_you' => 'digest'] + PA_LEVELS)['send'] ?? null, "{$bucket}: level digest, no push");
        assert_true(isset(pa_plan([$row], false, [], true, ['needs_you' => 'digest'] + PA_LEVELS)['alerts']["b-{$bucket}"]), "{$bucket}: at digest the wait is stored as sent");
        assert_equal([], pa_plan([$row], false, [], false, ['needs_you' => 'now', 'finished' => 'now', 'problem' => 'now'])['send'] ?? null, "{$bucket}: the first run pushes nothing");
        $keys[$bucket] = $plan['alerts']["b-{$bucket}"]['key'] ?? null;
    }

    assert_equal(4, count(array_unique($keys)), 'the same session text in four buckets gives four alert keys: ' . json_encode($keys));
    $same = static fn (string $bucket): array => inbox_ui_row('mv', $bucket, ['since' => PA_NOW - 300, 'record' => ['state' => ['value' => 'Waiting on Andres to run: x', 'at' => PA_NOW - 300]]]);
    $first = pa_plan([$same('needs_run')]);
    assert_equal([], pa_plan([$same('needs_run')], false, $first['alerts'], true, PA_LEVELS, 120, PA_NOW + 10)['send'] ?? null, 'the same wait in the same bucket does not repeat');
    assert_equal(['mv'], pa_names(pa_plan([$same('needs_review')], false, $first['alerts'], true, PA_LEVELS, 120, PA_NOW + 10)), 'the same wait moved to another bucket pushes again');
    $prompt = inbox_ui_row('mv', 'needs_prompt', ['since' => PA_NOW - 5]);
    assert_equal(['mv'], pa_names(pa_plan([$prompt], true, $first['alerts'])), 'a run wait that becomes a prompt pushes again (away: at once)');
    $legacy = inbox_ui_row('lg', 'needs_decide', ['since' => PA_NOW - 300, 'record' => ['state' => ['value' => 'Waiting on Andres: old phrase', 'at' => PA_NOW - 300]]]);
    $item = pa_one(pa_plan([$legacy]), 'lg') ?? [];
    assert_equal('old phrase', $item['body'] ?? null, 'the legacy phrase still reads: the body is the text after it');
    assert_true(stripos((string)($item['title'] ?? ''), 'decide') !== false, 'and it is announced as a decide wait');
});

inbox_group('plan: the same wait never pushes twice, a new one does', static function (): void {
    $row = inbox_ui_row('r1', 'needs_prompt', ['since' => PA_NOW - 3000]);
    $first = pa_plan([$row]);
    assert_equal(['r1'], pa_names($first), 'the first tick pushes');
    $second = pa_plan([$row], false, $first['alerts'], true, PA_LEVELS, 120, PA_NOW + 10);
    assert_equal([], $second['send'] ?? null, 'the next tick, same prompt: nothing');
    assert_equal($first['alerts'], $second['alerts'] ?? null, 'and the alert is kept as it was (the old sent_at)');
    $kept = ['r1' => ['key' => 'r:req-r1', 'sent_at' => PA_NOW - 1000]];
    assert_equal($kept, pa_plan([$row], true, $kept)['alerts'] ?? null, 'also while away; sent_at is the original time');
    $next = inbox_ui_row('r1', 'needs_prompt', ['since' => PA_NOW - 5, 'prompt_request_id' => 'req-r1-second']);
    $third = pa_plan([$next], true, $kept);
    assert_equal(['r1'], pa_names($third), 'a new prompt (another request id) pushes again');
    assert_equal(['r1' => ['key' => 'r:req-r1-second', 'sent_at' => PA_NOW]], $third['alerts'] ?? null, 'and the alert is replaced by the new key and time');
    assert_equal([], pa_plan([$next], false, $kept)['send'] ?? null, 'but a new prompt present for 5 s still waits for the grace');
    assert_equal(['r1' => $kept['r1']], pa_plan([$next], false, $kept)['alerts'] ?? null, 'and keeps the old alert meanwhile (nothing new was sent)');
    $noId = inbox_ui_row('r2', 'needs_prompt', ['since' => PA_NOW - 3000, 'prompt_request_id' => null]);
    $sent = pa_plan([$noId]);
    assert_true(str_starts_with($sent['alerts']['r2']['key'] ?? '', 'h:'), 'a prompt without a request id has the hashed key of the Phase 3 store');
    assert_equal([], pa_plan([$noId], false, $sent['alerts'])['send'] ?? null, 'and does not repeat');
});

inbox_group('plan: leaving needs_you or the list clears the alert', static function (): void {
    $sent = ['gone' => ['key' => 'r:a', 'sent_at' => PA_NOW - 900], 'moved' => ['key' => 'r:b', 'sent_at' => PA_NOW - 900], 'stays' => ['key' => 'r:req-stays', 'sent_at' => PA_NOW - 900], 'working' => ['key' => 's:x', 'sent_at' => PA_NOW - 900]];
    $rows = [
        inbox_ui_row('moved', 'idle'),
        inbox_ui_row('stays', 'needs_prompt', ['since' => PA_NOW - 900]),
        inbox_ui_row('working', 'running'),
    ];
    $plan = pa_plan($rows, false, $sent);
    assert_equal(['stays' => $sent['stays']], $plan['alerts'] ?? null, 'a session no longer listed, one that left needs_you and one that went back to work all lose their alert; the one still waiting keeps it');
    assert_equal([], $plan['send'] ?? null, 'and nothing is pushed');
    $left = pa_plan([inbox_ui_row('stays', 'needs_run', ['since' => PA_NOW - 900]), inbox_ui_row('moved', 'needs_review', ['since' => PA_NOW - 900])], false, ['stays' => ['key' => 'x', 'sent_at' => PA_NOW - 900]]);
    assert_equal(['stays', 'moved'], array_keys((array)($left['alerts'] ?? [])), 'a card moving between needs buckets keeps an alert (it never leaves the four)');
    $leftAll = pa_plan([inbox_ui_row('stays', 'running'), inbox_ui_row('moved', 'your_move')], false, $left['alerts']);
    assert_equal([], $leftAll['alerts'] ?? null, 'a card that left all four needs buckets loses its alert');
    $return = pa_plan([inbox_ui_row('gone', 'needs_prompt', ['since' => PA_NOW - 400, 'prompt_request_id' => 'a'])], false, $plan['alerts']);
    assert_equal(['gone'], pa_names($return), 'the same prompt coming back after the alert was cleared pushes again');
    assert_equal(['gone' => ['key' => 'r:a', 'sent_at' => PA_NOW]], $return['alerts'] ?? null, 'with a fresh alert');
});

inbox_group('plan: first run seeds the alerts and pushes nothing', static function (): void {
    $rows = [
        inbox_ui_row('a', 'needs_prompt', ['since' => PA_NOW - 5000]),
        inbox_ui_row('b', 'needs_decide', ['since' => PA_NOW - 4000]),
        inbox_ui_row('c', 'running'),
        inbox_ui_row('d', 'problem'),
    ];

    foreach ([false, true] as $away) {
        $label = $away ? 'away' : 'present';
        $plan = pa_plan($rows, $away, [], false, ['needs_you' => 'now', 'finished' => 'now', 'problem' => 'now']);
        assert_equal([], $plan['send'] ?? null, "{$label}: not seeded, nothing is pushed, even with every level at now");
        assert_true(isset($plan['alerts']['a'], $plan['alerts']['b'], $plan['alerts']['d']) && !isset($plan['alerts']['c']), "{$label}: every current wait (a, b) and problem (d) is stored as sent, a running session (c) is not (Contract 11.5)");
        assert_equal(['key' => 'r:req-a', 'sent_at' => PA_NOW], $plan['alerts']['a'] ?? null, "{$label}: with its key and the time of the tick");
        assert_true(str_starts_with($plan['alerts']['b']['key'] ?? '', 's:'), "{$label}: a status-line wait too");
    }

    $seeded = pa_plan($rows, false, pa_plan($rows, false, [], false)['alerts']);
    assert_equal([], $seeded['send'] ?? null, 'the next tick (seeded): the old waits stay silent');
    $withNew = array_merge($rows, [inbox_ui_row('e', 'needs_prompt', ['since' => PA_NOW - 400])]);
    assert_equal(['e'], pa_names(pa_plan($withNew, false, pa_plan($rows, false, [], false)['alerts'])), 'and a wait that appears later pushes');
    assert_equal([], pa_plan([], false, [], false)['alerts'] ?? null, 'seeding an empty list stores nothing');
});

inbox_group('plan: several sessions are independent', static function (): void {
    $rows = [
        inbox_ui_row('m1', 'needs_prompt', ['since' => PA_NOW - 500]),
        inbox_ui_row('m2', 'needs_prompt', ['since' => PA_NOW - 50]),
        inbox_ui_row('m3', 'needs_decide', ['since' => PA_NOW - 130]),
        inbox_ui_row('m4', 'running'),
        inbox_ui_row('m5', 'idle'),
    ];
    $plan = pa_plan($rows);
    assert_equal(['m1', 'm3'], pa_names($plan), 'the ones past the grace push, the fresh one waits');
    $stored = array_keys((array)($plan['alerts'] ?? []));
    sort($stored);
    assert_equal(['m1', 'm3'], $stored, 'only pushed waits have alerts');
    assert_equal(['m1', 'm2', 'm3'], pa_names(pa_plan($rows, true)), 'while away all three push');
});

inbox_group('plan: a problem pushes "<headline> stopped" once per error', static function (): void {
    $row = inbox_ui_row('e1', 'problem', ['since' => PA_NOW]);
    $levels = pa_levels(['problem' => 'now']);
    $plan = pa_plan([$row], false, [], true, $levels);
    $item = pa_one($plan, 'e1') ?? [];
    assert_equal('problem', $item['kind'] ?? null, 'kind is problem');
    assert_equal('Title e1 stopped', $item['title'] ?? null, 'the title is "<headline> stopped"');
    assert_equal('Prompt not sent: held by a hook', $item['body'] ?? null, 'the body is the error text');
    assert_equal(null, pa_key($item, 'actions', 'a problem'), 'no actions');
    assert_equal('/session?session=e1', $item['url'] ?? null, 'it opens the session page');
    assert_equal(PA_NOW, $plan['alerts']['e1']['sent_at'] ?? null, 'the send is recorded with its time');
    assert_true(is_string($plan['alerts']['e1']['key'] ?? null) && $plan['alerts']['e1']['key'] !== '', 'under a non-empty key');
    assert_equal([], pa_plan([$row], false, $plan['alerts'], true, $levels)['send'] ?? null, 'the same error on the next tick: nothing');
    assert_equal($plan['alerts'], pa_plan([$row], false, $plan['alerts'], true, $levels)['alerts'] ?? null, 'and the alert stays');
    $changed = inbox_ui_row('e1', 'problem', ['last_turn_error' => 'A different failure']);
    $second = pa_plan([$changed], false, $plan['alerts'], true, $levels);
    assert_equal(['e1'], pa_names($second), 'a new error text pushes again');
    assert_equal('A different failure', pa_one($second, 'e1')['body'] ?? null, 'with the new text');
    $quota = inbox_ui_row('e2', 'problem', ['last_turn_error' => null, 'quota_exhausted' => true]);
    $third = pa_plan([$quota], false, [], true, $levels);
    assert_equal(['e2'], pa_names($third), 'quota_exhausted turning true is a problem too');
    assert_equal('Title e2 stopped', pa_one($third, 'e2')['title'] ?? null, 'with the same title');
    assert_true(is_string(pa_one($third, 'e2')['body'] ?? null) && pa_one($third, 'e2')['body'] !== '', 'and a readable body');
    assert_equal([], pa_plan([$quota], false, $third['alerts'], true, $levels)['send'] ?? null, 'quota is sent once');
    $long = inbox_ui_row('e3', 'problem', ['last_turn_error' => str_repeat('z', 300)]);
    $body = (string)(pa_one(pa_plan([$long], false, [], true, $levels), 'e3')['body'] ?? '');
    assert_true(mb_strlen($body) >= 139 && mb_strlen($body) <= 141, 'a long error text is cut at 140 characters (got ' . mb_strlen($body) . ')');
});

inbox_group('plan: a problem at level digest, a cleared problem, and the other kinds', static function (): void {
    $row = inbox_ui_row('d1', 'problem');
    assert_equal([], pa_plan([$row])['send'] ?? null, 'the default problem level is digest: no push');
    assert_equal([], pa_plan([$row], true)['send'] ?? null, 'also while away');
    $stored = pa_plan([$row]);
    assert_equal(['d1'], array_keys((array)($stored['alerts'] ?? [])), 'the problem is stored as sent at digest level (Contract 11.6)');
    assert_equal([], pa_plan([$row], false, $stored['alerts'], true, pa_levels(['problem' => 'now']))['send'] ?? null, 'so switching to now pushes nothing old');
    assert_equal([], pa_plan([$row], false, [], true, pa_levels(['problem' => 'digest']))['send'] ?? null, 'explicitly at digest: no push');
    $levels = pa_levels(['problem' => 'now']);
    assert_equal([], pa_plan([], false, pa_plan([$row], false, [], true, $levels)['alerts'], true, $levels)['alerts'] ?? null, 'a problem session that is no longer listed loses its alert too');
    $pushed = pa_plan([$row], false, [], true, $levels);
    assert_equal(['d1'], pa_names($pushed), 'at level now the problem is pushed');
    $recovered = pa_plan([inbox_ui_row('d1', 'running')], false, $pushed['alerts'], true, $levels);
    assert_equal([], $recovered['alerts'] ?? null, 'a problem session that went back to running loses its alert (Contract 11.5)');
    assert_equal(['d1'], pa_names(pa_plan([$row], false, $recovered['alerts'], true, $levels)), 'and the same error text on a later turn is a new event: pushed again');
    $mixed = pa_plan([inbox_ui_row('k1', 'needs_prompt', ['since' => PA_NOW - 500]), inbox_ui_row('k2', 'problem'), inbox_ui_row('k3', 'running'), inbox_ui_row('k4', 'idle'), inbox_ui_row('k5', 'your_move')], false, [], true, $levels);
    assert_equal(['k1', 'k2'], pa_names($mixed), 'running, idle and ready sessions produce nothing in plan(), needs you and problem do');
    assert_equal(['needs_you', 'problem'], array_map(static fn (string $n): string => (string)pa_one($mixed, $n)['kind'], ['k1', 'k2']), 'each with its kind');
});

inbox_group('plan: an unknown quota reading keeps a stored quota alert, only false clears it (Contract 19)', static function (): void {
    $levels = pa_levels(['problem' => 'now']);
    $quota = inbox_ui_row('q1', 'problem', ['last_turn_error' => null, 'quota_exhausted' => true]);
    $stored = pa_plan([$quota], false, [], true, $levels)['alerts'] ?? [];
    assert_equal('p:quota', $stored['q1']['key'] ?? null, 'the quota alert is stored under the key "p:quota"');

    foreach (['idle', 'your_move'] as $bucket) {
        $unknown = inbox_ui_row('q1', $bucket, ['quota_exhausted' => null]);
        $plan = pa_plan([$unknown], false, $stored, true, $levels);
        assert_equal($stored, $plan['alerts'] ?? null, "a {$bucket} row with quota_exhausted null (the quota read failed this tick): the alert is kept as it was");
        assert_equal([], $plan['send'] ?? null, 'and nothing is pushed');
        assert_equal($stored, pa_plan([$unknown], true, $stored, true, $levels)['alerts'] ?? null, "{$bucket} while away: the same");
    }

    $known = pa_plan([inbox_ui_row('q1', 'idle', ['quota_exhausted' => false])], false, $stored, true, $levels);
    assert_equal([], $known['alerts'] ?? null, 'quota_exhausted false (a real reading: the window reset): the alert is cleared');
    $again = pa_plan([$quota], false, $known['alerts'], true, $levels);
    assert_equal(['q1'], pa_names($again), 'and the next exhaustion is a new event: pushed again');
    $text = ['q2' => ['key' => 'p:' . sha1('Crashed: out of memory'), 'sent_at' => PA_NOW - 500]];
    assert_equal([], pa_plan([inbox_ui_row('q2', 'idle', ['quota_exhausted' => null])], false, $text, true, $levels)['alerts'] ?? null, 'an error-text problem alert is not a quota alert: it still clears when the row leaves the problem bucket');
    assert_equal([], pa_plan([], false, $stored, true, $levels)['alerts'] ?? null, 'and a quota alert of a session that is no longer listed is cleared as before');
});

test_exit();
