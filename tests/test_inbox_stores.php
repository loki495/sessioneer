<?php

declare(strict_types=1);

/**
 * Phase 3 (dashboard Inbox), the three stores behind the host's list reply, each on an isolated temporary sessions
 * database (Config::sessions_sqlite_path()). Written before the implementation, from the Contract only.
 * Intent notes per group:
 *  - SessionStateStore::read_many: one batch read gives the same {field: {value, at}} maps as read() does per id,
 *    for many ids at once, omitting an id nobody wrote;
 *  - InboxWaitStore::observe: the "waiting since" of a pending prompt is the first time its key was seen; it
 *    survives repeats and new processes, restarts when the key changes, and is dropped when the prompt or the
 *    session goes away (Contract 2); rows without a prompt never appear in the result;
 *  - SessionSeenStore: the last view of a conversation (at, line), overwritten by a later mark, read in batch,
 *    and pruned when older than 90 days (Contract 3), with ids treated as data, never as SQL.
 * Contract 14.5: observe() reads the table without a write transaction and writes only when a row is inserted,
 * replaced or deleted, so an unchanged listing succeeds while another connection holds the write lock (and leaves
 * the file as it was); a changed listing still stores and deletes as before.
 * Contract 11.2: a mark never moves a stored `at` backwards (an older mark is ignored with its line), prune($olderThan)
 * deletes rows with `at` < $olderThan and returns the count, read_many omits unknown ids in both stores.
 */

require __DIR__ . '/lib/session_state.php';
require __DIR__ . '/lib/inbox.php';

use HostAgent\Stores\InboxWaitStore;
use HostAgent\Stores\SessionSeenStore;
use HostAgent\Stores\SessionStateStore;
use HostAgent\Stores\SqliteDb;

state_env('inbox-stores');
$now = time();

/** @return array<string, mixed> a listed row with a pending prompt */
function ibs_blocked(string $name, ?string $requestId, string $reason = 'Allow Bash?', array $labels = ['Yes', 'No']): array
{
    $options = [];
    foreach ($labels as $i => $label) {
        $options[] = ['number' => $i + 1, 'label' => $label];
    }

    return ['name' => $name, 'working' => false, 'blocked_reason' => $reason, 'prompt_request_id' => $requestId, 'prompt_options' => $options];
}

function ibs_idle(string $name): array
{
    return ['name' => $name, 'working' => false, 'blocked_reason' => null, 'prompt_request_id' => null, 'prompt_options' => []];
}

inbox_group('SessionStateStore::read_many', static function (): void {
    SessionStateStore::merge('m-a', ['goal' => 'Ship it', 'task' => 7, 'decided' => ['Decided by default: x']], 100);
    SessionStateStore::merge('m-b', ['state' => 'All planned work is done.', 'last_test' => ['command' => 'pest', 'ok' => false]], 200);
    SessionStateStore::merge('m-c', ['now' => 'writing tests'], 300);
    $many = SessionStateStore::read_many(['m-a', 'm-b', 'm-c', 'm-none']);
    assert_equal(SessionStateStore::read('m-a'), $many['m-a'] ?? null, 'each id reads as read() does (m-a)');
    assert_equal(SessionStateStore::read('m-b'), $many['m-b'] ?? null, 'each id reads as read() does (m-b)');
    assert_equal(['value' => 'writing tests', 'at' => 300], $many['m-c']['now'] ?? null, 'a field is {value, at}');
    assert_true(!array_key_exists('m-none', $many), 'an id nobody wrote is omitted from the result (Contract 11.2)');
    assert_equal([], SessionStateStore::read_many([]), 'no ids, no result');
    assert_equal(SessionStateStore::read('m-a'), SessionStateStore::read_many(['m-a', 'm-a'])['m-a'] ?? null, 'a repeated id is harmless');
    assert_equal(['m-b'], array_keys(array_filter(SessionStateStore::read_many(['m-b']))), 'only the asked ids come back');
    $ids = [];
    for ($i = 0; $i < 1200; $i++) {
        $ids[] = "bulk-{$i}";
    }
    SessionStateStore::merge('bulk-0', ['goal' => 'first'], 10);
    SessionStateStore::merge('bulk-1199', ['goal' => 'last'], 11);
    $bulk = SessionStateStore::read_many($ids);
    assert_equal('first', $bulk['bulk-0']['goal']['value'] ?? null, 'a 1200 id batch finds the first');
    assert_equal('last', $bulk['bulk-1199']['goal']['value'] ?? null, 'and the last (no bound-variable limit hit)');
    assert_equal(0, count(array_filter(SessionStateStore::read_many(["x' OR '1'='1", 'a"b;--']))), 'ids that look like SQL are plain ids');
});

inbox_group('InboxWaitStore: first sight, repeats, restart', static function (): void {
    assert_equal([], InboxWaitStore::observe([], 100), 'no rows, nothing waiting');
    $r1 = ibs_blocked('s1', 'req-1');
    assert_equal(['s1' => 100], InboxWaitStore::observe([$r1, ibs_idle('s2')], 100), 'a pending prompt is first seen now; a row with no prompt is not in the result');
    assert_equal(['s1' => 100], InboxWaitStore::observe([$r1, ibs_idle('s2')], 250), 'the time is kept while the key stays the same');
    assert_equal(['s1' => 100], InboxWaitStore::observe([$r1], 9999), 'however much later');
    SqliteDb::reset_connections_for_tests();
    assert_equal(['s1' => 100], InboxWaitStore::observe([$r1], 10000), 'and across a new connection (a new process)');
    assert_equal(['s1' => 10001], InboxWaitStore::observe([ibs_blocked('s1', 'req-2')], 10001), 'a new request id replaces the time');
    assert_equal(['s1' => 10001], InboxWaitStore::observe([ibs_blocked('s1', 'req-2', 'Something else entirely?', ['Maybe'])], 10002), 'with a request id, the key is the request id alone (text and options may change)');
    assert_equal(true, is_int(InboxWaitStore::observe([ibs_blocked('s1', 'req-2')], 10003)['s1'] ?? null), 'the value is an int');
});

inbox_group('InboxWaitStore: no request id, the key is the text plus the option labels', static function (): void {
    $p1 = ibs_blocked('n1', null, 'Allow Bash?', ['Yes', 'No']);
    assert_equal(['n1' => 500], InboxWaitStore::observe([$p1], 500), 'first sight of a prompt with no request id');
    $sameLabels = $p1;
    $sameLabels['prompt_options'] = [['number' => 7, 'label' => 'Yes', 'extra' => 'x'], ['number' => 8, 'label' => 'No']];
    assert_equal(['n1' => 500], InboxWaitStore::observe([$sameLabels], 600), 'same text and labels (other fields differ): same prompt');
    assert_equal(['n1' => 700], InboxWaitStore::observe([ibs_blocked('n1', null, 'Allow Bash?', ['Yes', 'No', 'Always'])], 700), 'a different label list: a new prompt');
    assert_equal(['n1' => 800], InboxWaitStore::observe([ibs_blocked('n1', null, 'Allow Edit?', ['Yes', 'No', 'Always'])], 800), 'a different question: a new prompt');
    assert_equal(['n1' => 800], InboxWaitStore::observe([ibs_blocked('n1', null, 'Allow Edit?', ['Yes', 'No', 'Always'])], 900), 'and it is stable again');
    assert_equal(['n1' => 800], InboxWaitStore::observe([array_diff_key(ibs_blocked('n1', null, 'Allow Edit?', ['Yes', 'No', 'Always']), ['prompt_request_id' => 1])], 950), 'a row with no prompt_request_id key at all is the same as null');
    assert_equal(['n1' => 1000], InboxWaitStore::observe([ibs_blocked('n1', 'now-has-id')], 1000), 'gaining a request id is a new key');
});

inbox_group('InboxWaitStore: the prompt or the session goes away', static function (): void {
    InboxWaitStore::observe([ibs_blocked('g1', 'r')], 2000);
    assert_equal([], InboxWaitStore::observe([ibs_idle('g1')], 2100), 'a session that answers its prompt has no wait time');
    assert_equal(['g1' => 2200], InboxWaitStore::observe([ibs_blocked('g1', 'r')], 2200), 'and the same prompt later starts a new wait');
    InboxWaitStore::observe([ibs_blocked('g2', 'r')], 2300);
    InboxWaitStore::observe([ibs_idle('other')], 2400);
    assert_equal(['g2' => 2500], InboxWaitStore::observe([ibs_blocked('g2', 'r')], 2500), 'a session no longer listed loses its entry, even with the same prompt when it returns');
    InboxWaitStore::observe([ibs_blocked('g3', 'r')], 2600);
    assert_equal([], InboxWaitStore::observe([], 2700), 'listing nothing clears everything');
    assert_equal(['g3' => 2800], InboxWaitStore::observe([ibs_blocked('g3', 'r')], 2800), 'so g3 starts again');
    assert_equal([], InboxWaitStore::observe([ibs_blocked('e1', 'r', '')], 2900), 'an empty blocked_reason is not a pending prompt');
});

inbox_group('InboxWaitStore: several sessions', static function (): void {
    $out = InboxWaitStore::observe([ibs_blocked('a', 'ra'), ibs_blocked('b', 'rb'), ibs_idle('c')], 3000);
    ksort($out);
    assert_equal(['a' => 3000, 'b' => 3000], $out, 'each pending session gets its own entry');
    $out = InboxWaitStore::observe([ibs_blocked('a', 'ra'), ibs_blocked('b', 'rb-new'), ibs_blocked('c', 'rc')], 3100);
    ksort($out);
    assert_equal(['a' => 3000, 'b' => 3100, 'c' => 3100], $out, 'one unchanged, one replaced, one new, independently');
    $crowd = [];
    for ($i = 0; $i < 300; $i++) {
        $crowd[] = ibs_blocked("crowd-{$i}", "r{$i}");
    }
    $out = InboxWaitStore::observe($crowd, 4000);
    assert_equal(300, count($out), 'a long list is observed in full');
    assert_equal(4000, $out['crowd-299'] ?? null, 'including its last row');
    assert_equal(4000, InboxWaitStore::observe($crowd, 4100)['crowd-5'] ?? null, 'and an unchanged one keeps its time');
    assert_equal(['quote\'s "name"' => 5000], InboxWaitStore::observe([ibs_blocked('quote\'s "name"', 'r')], 5000), 'session names are data, not SQL');
});

inbox_group('InboxWaitStore::observe: an unchanged listing takes no write lock (Contract 14.5)', static function (): void {
    $path = \HostAgent\Services\Config::sessions_sqlite_path();
    $rows = [ibs_blocked('lock-a', 'ra'), ibs_blocked('lock-b', 'rb'), ibs_idle('lock-c')];
    InboxWaitStore::observe($rows, 6000);
    InboxWaitStore::observe($rows, 6001);
    // The store's own connection waits briefly for a lock, so a blocked observe fails fast instead of after the default 5 s.
    SqliteDb::connect($path, SqliteDb::sessions_schema())->exec('PRAGMA busy_timeout=200');
    $other = new PDO('sqlite:' . $path);
    $other->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $other->exec('PRAGMA busy_timeout=200');
    $version = static fn (): int => (int)$other->query('PRAGMA data_version')->fetchColumn();
    $other->exec('BEGIN IMMEDIATE');

    try {
        $started = microtime(true);
        $error = null;
        $seen = null;

        try {
            $seen = InboxWaitStore::observe($rows, 6500);
        } catch (\Throwable $e) {
            $error = get_class($e) . ': ' . $e->getMessage();
        }

        assert_equal(null, $error, 'an unchanged listing is observed while another connection holds the write lock');
        assert_equal(['lock-a' => 6000, 'lock-b' => 6000], $seen, 'with the times it stored (a row without a prompt is not in the result)');
        assert_true(microtime(true) - $started < 0.15, 'and without waiting for that lock');
    } finally {
        $other->exec('ROLLBACK');
    }

    $before = $version();
    assert_equal(['lock-a' => 6000, 'lock-b' => 6000], InboxWaitStore::observe($rows, 6700), 'once the lock is free an unchanged listing still returns the stored times');
    assert_equal($before, $version(), 'and wrote nothing to the file');
    assert_equal(['lock-a' => 6000, 'lock-b' => 6700], InboxWaitStore::observe([ibs_blocked('lock-a', 'ra'), ibs_blocked('lock-b', 'rb-new')], 6700), 'the changed listing now succeeds, replacing only the changed row');
    assert_true($version() !== $before, 'and it did write');
    assert_equal([], InboxWaitStore::observe([], 6800), 'a listing that drops every prompt still deletes them');
    assert_equal(null, InboxWaitStore::peek('lock-a'), 'so the entry is gone');
    $quiet = $version();
    assert_equal([], InboxWaitStore::observe([], 6900), 'and an empty listing over an empty table');
    assert_equal($quiet, $version(), 'writes nothing either');
});

inbox_group('SessionSeenStore: mark and read', static function () use ($now): void {
    assert_equal([], SessionSeenStore::read_many([]), 'no ids, no result');
    assert_equal([], SessionSeenStore::read_many(['never-viewed']), 'a conversation nobody marked is absent');
    SessionSeenStore::mark('conv-a', $now - 100, 42);
    SessionSeenStore::mark('conv-b', $now - 50, null);
    $seen = SessionSeenStore::read_many(['conv-a', 'conv-b', 'conv-none']);
    assert_equal(['at' => $now - 100, 'line' => 42], $seen['conv-a'] ?? null, 'a mark reads back as {at, line}');
    assert_equal(['at' => $now - 50, 'line' => null], $seen['conv-b'] ?? null, 'a null line reads back as null');
    assert_true(!array_key_exists('conv-none', $seen), 'an unmarked id is not in the result');
    assert_equal(['conv-a'], array_keys(SessionSeenStore::read_many(['conv-a'])), 'only the asked ids come back');
    SessionSeenStore::mark('conv-a', $now - 10, 50);
    assert_equal(['at' => $now - 10, 'line' => 50], SessionSeenStore::read_many(['conv-a'])['conv-a'] ?? null, 'a later mark replaces the earlier one');
    assert_equal(['at' => $now - 50, 'line' => null], SessionSeenStore::read_many(['conv-b'])['conv-b'] ?? null, 'and leaves the others alone');
    SessionSeenStore::mark('conv-a', $now - 5, null);
    assert_equal(['at' => $now - 5, 'line' => null], SessionSeenStore::read_many(['conv-a'])['conv-a'] ?? null, 'a mark with no line clears the old line');
    SessionSeenStore::mark('conv-a', $now - 500, 1);
    assert_equal(['at' => $now - 5, 'line' => null], SessionSeenStore::read_many(['conv-a'])['conv-a'] ?? null, 'an older mark never moves the stored at backwards, and its line is ignored too');
    SessionSeenStore::mark('conv-b', $now - 400, 99);
    assert_equal(['at' => $now - 50, 'line' => null], SessionSeenStore::read_many(['conv-b'])['conv-b'] ?? null, 'also for a row whose stored line is null');
    SqliteDb::reset_connections_for_tests();
    assert_equal(['at' => $now - 5, 'line' => null], SessionSeenStore::read_many(['conv-a'])['conv-a'] ?? null, 'marks survive a new connection');
    assert_true(is_int(SessionSeenStore::read_many(['conv-b'])['conv-b']['at'] ?? null), 'at is an int');
});

inbox_group('SessionSeenStore: ids are data', static function () use ($now): void {
    $evil = "x' OR '1'='1";
    SessionSeenStore::mark($evil, $now, 1);
    assert_equal(['at' => $now, 'line' => 1], SessionSeenStore::read_many([$evil])[$evil] ?? null, 'an id with quotes is stored and read as itself');
    SessionSeenStore::mark('conv-plain', $now, 2);
    assert_true(!array_key_exists('conv-plain', SessionSeenStore::read_many([$evil])), 'and does not match other rows');
    $ids = [];
    for ($i = 0; $i < 1200; $i++) {
        $ids[] = "seen-{$i}";
    }
    SessionSeenStore::mark('seen-0', $now, 1);
    SessionSeenStore::mark('seen-1199', $now, 2);
    $bulk = SessionSeenStore::read_many($ids);
    assert_equal([1, 2], [$bulk['seen-0']['line'] ?? null, $bulk['seen-1199']['line'] ?? null], 'a 1200 id batch reads both ends');
});

inbox_group('SessionSeenStore: prune', static function () use ($now): void {
    $day = 86400;
    SessionSeenStore::mark('p-self', $now - 91 * $day, 1);
    assert_true(!array_key_exists('p-self', SessionSeenStore::read_many(['p-self'])), 'mark prunes after its own write with the cutoff time() minus 90 days: a mark older than that is gone at once (Contract 13.7)');
    SessionSeenStore::mark('p-edge90', $now - 89 * $day - 3600, 1);
    assert_true(array_key_exists('p-edge90', SessionSeenStore::read_many(['p-edge90'])), 'while one just inside the 90 days stays');
    SessionSeenStore::mark('p-old', $now - 91 * $day, 1);
    SessionSeenStore::mark('p-edge', $now - 89 * $day, 2);
    SessionSeenStore::mark('p-new', $now, 3);
    assert_equal(['p-edge', 'p-new'], inbox_sorted(array_keys(SessionSeenStore::read_many(['p-old', 'p-edge', 'p-new']))), 'rows older than 90 days are pruned on write, newer ones stay');
    // Clear everything this group did not just create, so the count below is exact whatever earlier groups left.
    SessionSeenStore::prune($now - 95 * $day);
    SessionSeenStore::mark('q-keep', $now - 10 * $day, 1);
    $removed = SessionSeenStore::prune($now - 30 * $day);
    assert_true(is_int($removed) && $removed >= 1, 'prune returns how many rows it removed (an int, at least p-edge at 89 days)');
    assert_equal(['p-new', 'q-keep'], inbox_sorted(array_keys(SessionSeenStore::read_many(['p-edge', 'q-keep', 'p-new']))), 'and it removed rows older than the cutoff only');
    SessionSeenStore::mark('q-edge', $now - 20 * $day, 4);
    assert_equal(0, SessionSeenStore::prune($now - 20 * $day), 'a row whose at equals the cutoff is kept: only at < cutoff is deleted');
    assert_true(array_key_exists('q-edge', SessionSeenStore::read_many(['q-edge'])), 'and it is still readable');
    assert_equal(1, SessionSeenStore::prune($now - 20 * $day + 1), 'one second later it is deleted, and the count is 1');
    assert_equal(0, SessionSeenStore::prune($now - 30 * $day), 'a second prune with the same cutoff removes nothing');
    assert_equal(0, SessionSeenStore::prune(1), 'a cutoff older than every row removes nothing');
    assert_true(SessionSeenStore::prune($now + 100 * $day) >= 2, 'a cutoff in the future removes everything that is left');
    assert_equal([], SessionSeenStore::read_many(['p-new', 'q-keep']), 'and nothing is left');
});

inbox_group('Isolation', static function (): void {
    assert_true(str_starts_with(\HostAgent\Services\Config::sessions_sqlite_path(), sys_get_temp_dir() . '/sessioneer-test-state-inbox-stores-'), 'every store above ran on the isolated temporary database');
});

test_exit();
