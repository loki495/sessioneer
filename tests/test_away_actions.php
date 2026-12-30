<?php

declare(strict_types=1);

/**
 * Phase 4 (away, back and digest), the host actions reached through dispatch_action(): `away_set`, `away_clear`,
 * `away_status`, `digest`, and `inbox_config.away` in the `list` reply (Contract 1 and 2). Everything runs on an isolated
 * HOME_ROOT, sessions database and sidecar dir with headless Claude sidecars (no process, no tmux, no model). The
 * actions use the real clock, so times are checked against the moment of the call. Written before the implementation,
 * from the Contract only. Intent notes per group:
 *  - away_set: starts an away with since = now, normalizes the note (trimmed, newlines to spaces, 300 characters, empty
 *    means null), refuses a return time that is not in the future or is more than 30 days ahead with {ok: false, message}
 *    and changes nothing, and snapshots every listed session with its Inbox bucket;
 *  - a second away_set while away keeps since and snapshot, replaces until and note (absent means null);
 *  - away_status and inbox_config.away: the record (with the snapshot for the first, without it for the list), null when not away;
 *  - away_clear: ends the away, returns it as last_away with back_at and the digest since its start; "Not away" otherwise;
 *  - digest: since resolution (request, away, last_away, 24 h), the groups from one unfiltered listing, no wait-time
 *    observation, unlisted conversations from session_state, sessions that vanished during the away named in problems, except
 *    one that has any session_state row, even a row older than the away (Contract 22).
 */

require __DIR__ . '/lib/session_state.php';
require __DIR__ . '/lib/away.php';

$root = state_env('away-actions');
putenv('CLAUDE_BIN=' . $root . '/no-such-claude');
putenv('HEADLESS_SYNC_SECONDS=0');
require_once dirname(__DIR__) . '/host-agent/lib/Sessions.php';

use HostAgent\Stores\InboxWaitStore;
use HostAgent\Stores\SessionStateStore;
use HostAgent\Stores\SessionStatusStore;
use HostAgent\Stores\SidecarStore;

const AA_C1 = 'aaaaaaaa-1111-4111-8111-aaaaaaaaaaaa';
const AA_C2 = 'aaaaaaaa-2222-4222-8222-aaaaaaaaaaaa';
const AA_C4 = 'aaaaaaaa-4444-4444-8444-aaaaaaaaaaaa';
const AA_S1 = 'claude-headless-1700000201';
const AA_S2 = 'claude-headless-1700000202';
const AA_S3 = 'claude-headless-1700000203';
const AA_S4 = 'claude-headless-1700000204';

inbox_make_session($root, AA_S1, AA_C1);
inbox_make_session($root, AA_S2, AA_C2, [['user', 'Go'], ['assistant', 'May I?']], ['status' => 'blocked', 'blocked' => inbox_prompt('req-away-2')]);
inbox_make_session($root, AA_S3, null, []);
inbox_make_session($root, AA_S4, AA_C4);
SessionStateStore::merge(AA_C4, ['state' => 'Waiting on other work: a build'], time() - 5);

/** @return array<string, mixed> */
function aa_action(string $action, array $extra = []): array
{
    return dispatch_action(['action' => $action] + $extra);
}

/** @return array<string, array<string, mixed>> the snapshot entries by session name */
function aa_snapshot(?array $away): array
{
    return array_column((array)($away['snapshot'] ?? []), null, 'name');
}

inbox_group('nothing before an away', static function (): void {
    $status = aa_action('away_status');
    assert_true(array_key_exists('away', $status) && array_key_exists('last_away', $status), 'away_status: away and last_away are keys of the reply even when null');
    assert_equal([true, null, null], [$status['ok'] ?? null, $status['away'] ?? null, $status['last_away'] ?? null], 'away_status: ok, no away and no last_away');
    $config = (array)(aa_action('list')['inbox_config'] ?? []);
    assert_true(array_key_exists('away', $config) && $config['away'] === null, 'list: inbox_config.away is null, present as a key');
    $cleared = aa_action('away_clear');
    assert_equal(['ok' => false, 'message' => 'Not away'], $cleared, 'away_clear while not away: {ok: false, message: "Not away"}');
    assert_true(array_key_exists('last_away', aa_action('away_status')), 'last_away stays a key of the reply');
    assert_equal(null, aa_action('away_status')['last_away'] ?? null, 'and nothing was recorded by it');
});

inbox_group('away_set: starts the away with a snapshot of every listed session', static function (): void {
    $before = time();
    $reply = aa_action('away_set', ['until' => $before + 7200, 'note' => 'fixing the importer']);
    $after = time();
    assert_equal(true, $reply['ok'] ?? null, 'ok' . (($reply['ok'] ?? false) === true ? '' : ' - got ' . json_encode($reply)));
    $away = (array)($reply['away'] ?? []);
    assert_true(is_int($away['since'] ?? null) && $away['since'] >= $before && $away['since'] <= $after, 'since is the time of the call');
    assert_equal($before + 7200, $away['until'] ?? null, 'until is the one sent');
    assert_equal('fixing the importer', $away['note'] ?? null, 'and so is the note');
    $status = aa_action('away_status');
    assert_equal(true, $status['ok'] ?? null, 'away_status: ok');
    assert_equal($away['since'], $status['away']['since'] ?? null, 'away_status: the same since');
    assert_true(array_key_exists('last_away', $status), 'last_away is a key of the reply even when null');
    assert_equal(null, $status['last_away'] ?? null, 'and no last_away yet');
    $snapshot = aa_snapshot($status['away'] ?? null);
    $names = array_keys($snapshot);
    sort($names);
    assert_equal([AA_S1, AA_S2, AA_S3, AA_S4], $names, 'the snapshot lists every listed session');
    assert_equal(['name' => AA_S1, 'conversation_id' => AA_C1, 'bucket' => 'idle'], $snapshot[AA_S1] ?? null, 'an idle session: name, conversation id and bucket');
    assert_equal('needs_prompt', $snapshot[AA_S2]['bucket'] ?? null, 'a pending prompt: bucket needs_prompt');
    assert_equal(['name' => AA_S3, 'conversation_id' => null, 'bucket' => 'idle'], $snapshot[AA_S3] ?? null, 'a session with no conversation: conversation_id null');
    assert_equal('waiting', $snapshot[AA_S4]['bucket'] ?? null, 'a session waiting on other work: bucket waiting');
    $config = (array)(aa_action('list')['inbox_config'] ?? []);
    assert_equal(['since' => $away['since'], 'until' => $before + 7200, 'note' => 'fixing the importer'], $config['away'] ?? null, 'list: inbox_config.away is {since, until, note} and carries no snapshot');
});

inbox_group('away_set while away keeps since and snapshot, replaces until and note', static function (): void {
    $first = (array)aa_action('away_status')['away'];
    inbox_make_session($GLOBALS['root'], 'claude-headless-1700000209', 'aaaaaaaa-9999-4999-8999-aaaaaaaaaaaa');
    sleep(1);
    $reply = aa_action('away_set', ['note' => 'changed my mind']);
    assert_equal(true, $reply['ok'] ?? null, 'ok');
    assert_equal($first['since'], $reply['away']['since'] ?? null, 'since is kept');
    assert_true(is_array($reply['away'] ?? null) && array_key_exists('until', $reply['away']), 'until is a key of the away even when null');
    assert_equal(null, $reply['away']['until'] ?? null, 'an absent until becomes null (the return time is replaced)');
    assert_equal('changed my mind', $reply['away']['note'] ?? null, 'the note is replaced');
    $status = (array)aa_action('away_status')['away'];
    assert_equal($first['snapshot'], $status['snapshot'] ?? null, 'the snapshot is kept as it was: the session created since is not in it');
    assert_equal(false, array_key_exists('claude-headless-1700000209', aa_snapshot($status)), 'explicitly');
    $reply = aa_action('away_set', ['until' => time() + 600, 'note' => null]);
    assert_true(is_array($reply['away'] ?? null) && array_key_exists('note', $reply['away']), 'note is a key of the away even when null');
    assert_equal([true, null], [$reply['ok'] ?? null, $reply['away']['note'] ?? null], 'a null note clears the note');
    $reply = aa_action('away_set', ['until' => null, 'note' => 'again']);
    assert_true(is_array($reply['away'] ?? null) && array_key_exists('until', $reply['away']) && array_key_exists('note', $reply['away']), 'until and note are keys of the away even when null');
    assert_equal([true, null, 'again'], [$reply['ok'] ?? null, $reply['away']['until'] ?? null, $reply['away']['note'] ?? null], 'a null until clears the return time');
    assert_equal($first['since'], aa_action('away_status')['away']['since'] ?? null, 'since is still the first one');
});

inbox_group('away_set: the note is normalized', static function (): void {
    $note = static fn (mixed $value): mixed => aa_action('away_set', ['note' => $value])['away']['note'] ?? null;
    assert_equal('fixing the importer', $note("  fixing the importer \n"), 'trimmed');
    assert_equal('fixing importer', $note("fixing\nimporter"), 'a newline becomes a space');
    assert_equal('one two three', $note("one\ntwo\nthree"), 'every newline does');
    assert_equal(null, $note('   '), 'only spaces: null');
    assert_equal(null, $note(''), 'empty: null');
    assert_equal(null, $note("\n\n"), 'only newlines: null');
    assert_equal(str_repeat('x', 300), $note(str_repeat('x', 300)), 'exactly 300 characters are kept');
    assert_equal(str_repeat('x', 300), $note(str_repeat('x', 500)), 'more are cut to 300');
    assert_equal(300, mb_strlen((string)$note(str_repeat('é', 400))), 'counted in characters, not bytes');
    assert_equal("it's \"quoted\"; DROP TABLE x; -- 日本", $note("it's \"quoted\"; DROP TABLE x; -- 日本"), 'quotes, SQL and unicode are data');
});

inbox_group('away_set: a bad return time is refused and nothing changes', static function (): void {
    aa_action('away_set', ['until' => time() + 3600, 'note' => 'kept']);
    $before = aa_action('away_status')['away'];
    $now = time();
    $cases = [
        'in the past' => $now - 60,
        'zero' => 0,
        'a negative number' => -5,
        '31 days ahead' => $now + 31 * 86400,
        'a year ahead' => $now + 365 * 86400,
        'text' => 'tomorrow',
        'an array' => [1, 2],
    ];

    foreach ($cases as $label => $until) {
        $reply = aa_action('away_set', ['until' => $until, 'note' => 'should not stick']);
        assert_equal(false, $reply['ok'] ?? null, "until {$label}: refused");
        assert_true(is_string($reply['message'] ?? null) && $reply['message'] !== '', "until {$label}: with a message");
        assert_equal($before, aa_action('away_status')['away'] ?? null, "until {$label}: the away is exactly as it was");
    }

    $edge = aa_action('away_set', ['until' => time() + 30 * 86400, 'note' => 'edge']);
    assert_equal(true, $edge['ok'] ?? null, 'exactly 30 days ahead is accepted');
    $now = time();
    assert_equal(false, aa_action('away_set', ['until' => $now, 'note' => 'now'])['ok'] ?? null, 'a return time of this very second is not later than now: refused');
    aa_action('away_clear');
    assert_equal(false, aa_action('away_set', ['until' => time() - 10])['ok'] ?? null, 'a refusal also when not away');
    assert_true(array_key_exists('away', aa_action('away_status')), 'away is a key of the status even when null');
    assert_equal(null, aa_action('away_status')['away'] ?? null, 'and it does not start an away');
});

inbox_group('away_clear: ends the away, returns last_away and the digest', static function (): void {
    $set = aa_action('away_set', ['until' => time() + 3600, 'note' => 'lunch']);
    $since = $set['away']['since'];
    $snapshot = aa_action('away_status')['away']['snapshot'];
    SessionStateStore::merge(AA_C1, ['state' => 'All planned work is done.', 'goal' => 'Docs refresh'], time());
    $before = time();
    $reply = aa_action('away_clear');
    $after = time();
    assert_equal(true, $reply['ok'] ?? null, 'ok' . (($reply['ok'] ?? false) === true ? '' : ' - got ' . json_encode($reply)));
    $away = (array)($reply['away'] ?? []);
    assert_equal([$since, $set['away']['until'], 'lunch'], [$away['since'] ?? null, $away['until'] ?? null, $away['note'] ?? null], 'away is the last_away: since, until, note');
    assert_true(is_int($away['back_at'] ?? null) && $away['back_at'] >= $before && $away['back_at'] <= $after, 'with back_at = the time of the call');
    assert_equal($snapshot, $away['snapshot'] ?? null, 'and its snapshot');
    $digest = (array)($reply['digest'] ?? []);
    assert_equal($since, $digest['since'] ?? null, 'the digest is built since the away started');
    assert_equal(['since' => $since, 'until' => $set['away']['until'], 'note' => 'lunch', 'back_at' => $away['back_at']], $digest['away'] ?? null, 'and names the away it belongs to, with back_at');
    assert_equal(away_group_keys(), array_keys((array)($digest['groups'] ?? [])), 'with the eight groups, one per needs bucket first');
    assert_true(in_array(AA_S1, array_column($digest['groups']['done'] ?? [], 'name'), true), 'the session that finished while away is in done');
    $status = aa_action('away_status');
    assert_true(array_key_exists('away', $status), 'away is a key of the status even when null');
    assert_equal(null, $status['away'] ?? null, 'away_status: no longer away');
    assert_equal($away, $status['last_away'] ?? null, 'and last_away is the record away_clear returned');
    assert_true(array_key_exists('away', (array)aa_action('list')['inbox_config']), 'inbox_config has an away key even when null');
    assert_equal(null, ((array)aa_action('list')['inbox_config'])['away'] ?? null, 'list: inbox_config.away is null again');
    assert_equal(['ok' => false, 'message' => 'Not away'], aa_action('away_clear'), 'a second away_clear: Not away');
    assert_equal($away, aa_action('away_status')['last_away'] ?? null, 'which leaves last_away alone');
});

inbox_group('digest: since resolution and the shape', static function (): void {
    $last = (array)aa_action('away_status')['last_away'];
    $reply = aa_action('digest');
    assert_equal(true, $reply['ok'] ?? null, 'ok' . (($reply['ok'] ?? false) === true ? '' : ' - got ' . json_encode($reply)));
    $digest = (array)($reply['digest'] ?? []);
    assert_equal($last['since'], $digest['since'] ?? null, 'not away: since is last_away.since');
    assert_true(is_int($digest['now'] ?? null) && abs($digest['now'] - time()) <= 5, 'now is the time of the call');
    assert_equal(['since' => $last['since'], 'until' => $last['until'], 'note' => $last['note'], 'back_at' => $last['back_at']], $digest['away'] ?? null, 'and the digest names that away, ended');
    $explicit = time() - 500;
    $digest = (array)aa_action('digest', ['since' => $explicit])['digest'];
    assert_equal($explicit, $digest['since'] ?? null, 'an explicit since wins');
    assert_equal(true, is_array($digest['groups'] ?? null) && is_int($digest['idle_count'] ?? null), 'groups and idle_count are there');
    $set = aa_action('away_set', ['note' => 'second']);
    $digest = (array)aa_action('digest')['digest'];
    assert_equal($set['away']['since'], $digest['since'] ?? null, 'while away: since is the away\'s since');
    assert_equal(['since' => $set['away']['since'], 'until' => null, 'note' => 'second', 'back_at' => null], $digest['away'] ?? null, 'and the away block has back_at null');
    assert_equal(true, is_array(aa_action('away_status')['away']), 'asking for a digest does not end the away');
    aa_action('away_clear');
});

inbox_group('digest: groups from one listing, without observing wait times', static function (): void {
    $name = 'claude-headless-1700000220';
    inbox_make_session($GLOBALS['root'], $name, 'aaaaaaaa-2020-4020-8020-aaaaaaaaaaaa', [['user', 'Go'], ['assistant', 'May I?']], ['status' => 'blocked', 'blocked' => inbox_prompt('req-observed')]);
    $row = ['name' => $name, 'blocked_reason' => 'Do you want to proceed?', 'prompt_request_id' => 'req-observed', 'prompt_options' => []];
    assert_equal([], InboxWaitStore::peek_many([$row]), 'before: no wait time is stored for the new prompt');
    $digest = (array)aa_action('digest', ['since' => time() - 3600])['digest'];
    assert_true(in_array($name, array_column($digest['groups']['needs_prompt'] ?? [], 'name'), true), 'the pending prompt is in needs_prompt');
    assert_equal([], InboxWaitStore::peek_many([$row]), 'after the digest: still no wait time stored (the digest reads without observing)');
    $item = null;

    foreach ($digest['groups']['needs_prompt'] as $candidate) {
        if (($candidate['name'] ?? null) === $name) {
            $item = $candidate;
        }
    }

    assert_equal('Do you want to proceed?', $item['question'] ?? null, 'its question');
    assert_equal(['Yes', 'No'], $item['options'] ?? null, 'and option labels');
    assert_equal('/session?agent_session_id=aaaaaaaa-2020-4020-8020-aaaaaaaaaaaa', $item['url'] ?? null, 'and its url');
    $waiting = array_column($digest['groups']['waiting'] ?? [], 'name');
    assert_true(in_array(AA_S4, $waiting, true), 'a session waiting on other work is in waiting');
    assert_true(is_int($digest['idle_count'] ?? null) && $digest['idle_count'] >= 1, 'idle sessions are counted');
});

inbox_group('digest: conversations that are not listed any more, and sessions that vanished while away', static function () use ($root): void {
    $goneConv = 'bbbbbbbb-1111-4111-8111-bbbbbbbbbbbb';
    $deadConv = 'bbbbbbbb-2222-4222-8222-bbbbbbbbbbbb';
    $deadName = 'claude-headless-1700000230';
    $keepConv = 'bbbbbbbb-3333-4333-8333-bbbbbbbbbbbb';
    inbox_make_session($root, $deadName, $deadConv);
    SessionStateStore::merge($deadConv, ['state' => 'Waiting on other work: a deploy'], time() - 30);
    $set = aa_action('away_set', ['note' => 'vanish']);
    assert_equal(true, aa_snapshot(aa_action('away_status')['away'])[$deadName]['conversation_id'] === $deadConv, 'sanity: the soon-to-vanish session is in the snapshot');
    SessionStateStore::merge($goneConv, ['state' => 'All planned work is done.', 'goal' => 'A finished job'], time() + 1);
    SessionStateStore::merge($keepConv, ['state' => 'Waiting on Andres: a long gone question'], time() - 90000);
    SidecarStore::delete_sidecar($deadName);
    SessionStatusStore::delete_status($deadName);
    SessionStateStore::merge($deadConv, ['state' => null], time());
    $digest = (array)aa_action('digest')['digest'];
    $done = array_column($digest['groups']['done'] ?? [], null, 'conversation_id');
    assert_true(isset($done[$goneConv]), 'an archived conversation that finished since is in done');
    assert_equal([false, 'A finished job'], [$done[$goneConv]['listed'] ?? null, $done[$goneConv]['headline'] ?? null], 'not listed, with its goal as headline');
    $problems = array_column($digest['groups']['problems'] ?? [], null, 'conversation_id');
    assert_true(isset($problems[$deadConv]), 'a session that was waiting when the away began and is gone now, with no session_state row, is in problems');
    assert_equal([true, false], [$problems[$deadConv]['ended'] ?? null, $problems[$deadConv]['listed'] ?? null], 'ended true, listed false');
    assert_true(!isset($problems[$keepConv]) && !isset($done[$keepConv]), 'a conversation whose only fields are older than since is not reported');
    aa_action('away_clear');
    $withoutAway = (array)aa_action('digest', ['since' => $set['away']['since'] - 1])['digest'];
    assert_true(isset(array_column($withoutAway['groups']['done'] ?? [], null, 'conversation_id')[$goneConv]), 'an explicit since after the away ended still shows the finished conversation');
});

inbox_group('away stays active while the record exists, whatever its return time says (Contract 11.4)', static function (): void {
    aa_action('away_clear');
    $t = time();
    \HostAgent\Stores\AwayStore::set($t - 600, 'late', [], $t - 3600);
    \HostAgent\Stores\SqliteDb::reset_connections_for_tests();
    $status = aa_action('away_status');
    assert_equal(['since' => $t - 3600, 'until' => $t - 600, 'note' => 'late'], array_intersect_key((array)($status['away'] ?? []), array_flip(['since', 'until', 'note'])), 'away_status still reports the away after its return time passed');
    $config = (array)aa_action('list')['inbox_config'];
    assert_equal('late', $config['away']['note'] ?? null, 'and so does inbox_config.away');
    assert_equal(true, aa_action('away_clear')['ok'] ?? null, 'Back ends it');
    assert_equal(null, aa_action('away_status')['away'] ?? null, 'and then it is gone');
});

inbox_group('digest: the question and options of a waiting row come from the listed row (Contract 11.7)', static function (): void {
    $digest = (array)aa_action('digest', ['since' => time() - 7200])['digest'];
    $item = array_column($digest['groups']['needs_prompt'] ?? [], null, 'name')[AA_S2] ?? [];
    assert_equal('Do you want to proceed?', $item['question'] ?? null, 'the question is the prompt text of the row');
    assert_equal(['Yes', 'No'], $item['options'] ?? null, 'and the options are the labels of its prompt options');
});

inbox_group('digest: a vanished snapshot session counts as having state when it has any session_state row, also an unchanged one (Contract 22)', static function () use ($root): void {
    aa_action('away_clear');
    $oldConv = 'cccccccc-1111-4111-8111-cccccccccccc';
    $oldName = 'claude-headless-1700000240';
    $noneConv = 'cccccccc-2222-4222-8222-cccccccccccc';
    $noneName = 'claude-headless-1700000241';
    inbox_make_session($root, $oldName, $oldConv, [['user', 'Go'], ['assistant', 'Working']], ['status' => 'working']);
    inbox_make_session($root, $noneName, $noneConv, [['user', 'Go'], ['assistant', 'Working']], ['status' => 'working']);
    SessionStateStore::merge($oldConv, ['state' => 'Continue in this session: finish the import', 'goal' => 'Import job'], time() - 90000);
    $set = aa_action('away_set', ['note' => 'unchanged state']);
    $snapshot = aa_snapshot($set['away'] ?? null);
    assert_equal(['running', 'running'], [$snapshot[$oldName]['bucket'] ?? null, $snapshot[$noneName]['bucket'] ?? null], 'sanity: both sessions were running when the away began');

    foreach ([$oldName, $noneName] as $name) {
        SidecarStore::delete_sidecar($name);
        SessionStatusStore::delete_status($name);
    }

    $digest = (array)aa_action('digest')['digest'];
    $all = array_merge(...array_values((array)$digest['groups']));
    $ids = array_column($all, 'conversation_id');
    assert_true(!in_array($oldConv, $ids, true), 'the vanished session whose session_state row is older than the away is not reported as ended: it has a row, just nothing changed since');
    assert_true(in_array($noneConv, array_column($digest['groups']['problems'] ?? [], 'conversation_id'), true), 'control: the vanished session with no session_state row at all is still a problem with ended true');
    aa_action('away_clear');
});

test_exit();
