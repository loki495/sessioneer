<?php

declare(strict_types=1);

/**
 * Phase 4 (away, back and digest), the three stores, each on an isolated temporary sessions and push database.
 * Written before the implementation, from the Contract only (sections 1, 3 and 9). Intent notes per group:
 *  - AwayStore: one away record {since, until, note, snapshot} or none; set() returns it and get() reads it back, also
 *    from a new connection; clear($now) ends it, returns last_away (the record plus back_at) and keeps only the newest
 *    one in last(); clearing when not away returns null and leaves last() alone; values are data, never SQL;
 *  - PushAlertStore: {name: {key, sent_at}}; seeded() is false until the table was ever written, replace() overwrites
 *    the whole table (also with an empty list, which still counts as written), names are data;
 *  - SessionStateStore::changed_since: whole records of conversations with any field at >= since, boundary included,
 *    minus the excluded ids, in the {id: {field: {value, at}}} shape of read_many(), safe for a long exclusion list and
 *    for ids that look like SQL.
 *  - replace() compares maps by key, not by order (Contract 22), so an unchanged table is never rewritten; the seeded marker
 *    is stored in the sessions database with push_alerts (Contract 21), so losing either database leaves the pair consistent.
 * The note, until and since-keeping rules of the host ACTIONS are in test_away_actions.php (the stores take values as given).
 */

require __DIR__ . '/lib/session_state.php';
require __DIR__ . '/lib/inbox.php';

use HostAgent\Stores\AwayStore;
use HostAgent\Stores\PushAlertStore;
use HostAgent\Stores\SessionStateStore;
use HostAgent\Stores\SqliteDb;

state_env('away-stores');
$now = 1_800_000_000;

inbox_group('AwayStore: nothing stored yet', static function (): void {
    assert_equal(null, AwayStore::get(), 'get() is null before any away');
    assert_equal(null, AwayStore::last(), 'last() is null before any away');
    assert_equal(null, AwayStore::clear(1_800_000_000), 'clear() while not away returns null');
    assert_equal(null, AwayStore::last(), 'and stores nothing');
});

inbox_group('AwayStore::set and get', static function () use ($now): void {
    $snapshot = [['name' => 's1', 'conversation_id' => 'c1', 'bucket' => 'running'], ['name' => 's2', 'conversation_id' => null, 'bucket' => 'idle']];
    $record = AwayStore::set($now + 7200, 'fixing the importer', $snapshot, $now);
    assert_equal(['since' => $now, 'until' => $now + 7200, 'note' => 'fixing the importer', 'snapshot' => $snapshot], $record, 'set() returns the record: since is the given now');
    assert_equal($record, AwayStore::get(), 'get() reads the same record back');
    SqliteDb::reset_connections_for_tests();
    assert_equal($record, AwayStore::get(), 'and from a new connection (a new process)');
    assert_equal(null, AwayStore::last(), 'last() is still empty while away');
});

inbox_group('AwayStore::set: no return time, no note, an empty snapshot', static function () use ($now): void {
    AwayStore::clear($now + 1);
    $record = AwayStore::set(null, null, [], $now + 10);
    assert_equal(['since' => $now + 10, 'until' => null, 'note' => null, 'snapshot' => []], $record, 'null until, null note and [] are stored as given');
    assert_equal($record, AwayStore::get(), 'and read back as given');
});

inbox_group('AwayStore::set: values are data, not SQL', static function () use ($now): void {
    AwayStore::clear($now + 20);
    $note = "it's \"quoted\"; DROP TABLE away; -- é 日本";
    $record = AwayStore::set(null, $note, [['name' => "quote's name", 'conversation_id' => "x' OR '1'='1", 'bucket' => 'idle']], $now + 30);
    assert_equal($note, AwayStore::get()['note'] ?? null, 'a note with quotes, SQL and unicode comes back unchanged');
    assert_equal("quote's name", AwayStore::get()['snapshot'][0]['name'] ?? null, 'and so does a snapshot name');
    assert_equal($record, AwayStore::get(), 'the whole record is intact');
});

inbox_group('AwayStore::clear: last_away and only the newest one', static function () use ($now): void {
    AwayStore::clear($now + 40);
    $first = AwayStore::set($now + 9000, 'first', [['name' => 'a', 'conversation_id' => 'ca', 'bucket' => 'running']], $now + 100);
    $last = AwayStore::clear($now + 500);
    assert_equal(['since' => $now + 100, 'until' => $now + 9000, 'note' => 'first', 'back_at' => $now + 500, 'snapshot' => $first['snapshot']], $last, 'clear() returns last_away: since, until, note, back_at and the snapshot');
    assert_equal(null, AwayStore::get(), 'get() is null after clear');
    assert_equal($last, AwayStore::last(), 'last() returns what clear() returned');
    assert_equal(null, AwayStore::clear($now + 600), 'a second clear() returns null');
    assert_equal($last, AwayStore::last(), 'and does not touch last()');
    AwayStore::set(null, 'second', [], $now + 700);
    assert_equal($last, AwayStore::last(), 'a new away leaves the previous last_away in place');
    $second = AwayStore::clear($now + 800);
    assert_equal(['since' => $now + 700, 'until' => null, 'note' => 'second', 'back_at' => $now + 800, 'snapshot' => []], $second, 'the second clear() returns its own record');
    assert_equal($second, AwayStore::last(), 'last() keeps only the newest');
    SqliteDb::reset_connections_for_tests();
    assert_equal($second, AwayStore::last(), 'also from a new connection');
});

inbox_group('PushAlertStore: never written, then replaced', static function (): void {
    assert_equal(false, PushAlertStore::seeded(), 'seeded() is false before the first write');
    assert_equal([], PushAlertStore::read(), 'and read() is empty');
    PushAlertStore::replace([]);
    assert_equal(true, PushAlertStore::seeded(), 'an empty replace() still counts as written');
    assert_equal([], PushAlertStore::read(), 'and stores nothing');
    $alerts = ['sess-a' => ['key' => 'r:req-1', 'sent_at' => 1000], 'sess-b' => ['key' => 'h:abc', 'sent_at' => 2000]];
    PushAlertStore::replace($alerts);
    $read = PushAlertStore::read();
    ksort($read);
    assert_equal($alerts, $read, 'read() returns {name: {key, sent_at}}');
    assert_equal(true, is_int($read['sess-a']['sent_at'] ?? null), 'sent_at is an int');
    PushAlertStore::replace(['sess-b' => ['key' => 'h:abc', 'sent_at' => 2000], 'sess-c' => ['key' => 's:def', 'sent_at' => 3000]]);
    $read = PushAlertStore::read();
    ksort($read);
    assert_equal(['sess-b', 'sess-c'], array_keys($read), 'replace() overwrites the whole table: sess-a is gone');
    PushAlertStore::replace([]);
    assert_equal([], PushAlertStore::read(), 'replace([]) clears every alert');
    assert_equal(true, PushAlertStore::seeded(), 'and the table stays seeded');
});

inbox_group('PushAlertStore: persistence and names as data', static function (): void {
    $alerts = ["quote's \"name\"" => ['key' => "r:x' OR '1'='1", 'sent_at' => 4000]];
    PushAlertStore::replace($alerts);
    SqliteDb::reset_connections_for_tests();
    assert_equal($alerts, PushAlertStore::read(), 'a new connection reads the same alerts, names and keys unchanged');
    assert_equal(true, PushAlertStore::seeded(), 'and seeded() holds across connections');
    $crowd = [];

    for ($i = 0; $i < 300; $i++) {
        $crowd["crowd-{$i}"] = ['key' => "r:{$i}", 'sent_at' => 5000 + $i];
    }

    PushAlertStore::replace($crowd);
    $read = PushAlertStore::read();
    assert_equal(300, count($read), 'a long list is stored in full');
    assert_equal(['key' => 'r:299', 'sent_at' => 5299], $read['crowd-299'] ?? null, 'including its last entry');
});

inbox_group('SessionStateStore::changed_since: whole records past the cut-off', static function (): void {
    SessionStateStore::merge('cs-old', ['goal' => 'Old goal', 'state' => 'All planned work is done.'], 1000);
    SessionStateStore::merge('cs-edge', ['goal' => 'Edge goal'], 2000);
    SessionStateStore::merge('cs-mixed', ['goal' => 'Mixed goal', 'task' => 7], 1000);
    SessionStateStore::merge('cs-mixed', ['now' => 'writing'], 3000);
    SessionStateStore::merge('cs-new', ['state' => 'Waiting on Andres: pick'], 4000);
    $changed = SessionStateStore::changed_since(2000, []);
    $ids = array_keys($changed);
    sort($ids);
    assert_equal(['cs-edge', 'cs-mixed', 'cs-new'], $ids, 'a conversation with any field at >= since is returned; cs-old (all fields older) is not');
    assert_equal(['value' => 'Edge goal', 'at' => 2000], $changed['cs-edge']['goal'] ?? null, 'a field exactly at since counts (the boundary is inclusive), as {value, at}');
    assert_equal(['value' => 'writing', 'at' => 3000], $changed['cs-mixed']['now'] ?? null, 'a newer field is there');
    assert_equal(['value' => 'Mixed goal', 'at' => 1000], $changed['cs-mixed']['goal'] ?? null, 'and so are the older fields of the same record (the whole record, like read_many())');
    assert_equal(SessionStateStore::read('cs-new'), $changed['cs-new'] ?? null, 'each record equals what read() gives');
    assert_equal(['cs-edge', 'cs-mixed', 'cs-new'], (static function () use ($changed): array {
        $ids = array_keys($changed);
        sort($ids);

        return $ids;
    })(), 'the keys are conversation ids');
    $ids = array_keys(SessionStateStore::changed_since(2001, []));
    sort($ids);
    assert_equal(['cs-mixed', 'cs-new'], $ids, 'one second later cs-edge drops out');
    assert_equal([], SessionStateStore::changed_since(9999, []), 'nothing is that new: an empty result');
});

inbox_group('SessionStateStore::changed_since: excluded ids and odd ids', static function (): void {
    $ids = array_keys(SessionStateStore::changed_since(2000, ['cs-mixed']));
    sort($ids);
    assert_equal(['cs-edge', 'cs-new'], $ids, 'an excluded id is left out');
    assert_equal([], SessionStateStore::changed_since(2000, ['cs-edge', 'cs-mixed', 'cs-new']), 'excluding all of them leaves nothing');
    $exclude = [];

    for ($i = 0; $i < 1500; $i++) {
        $exclude[] = "listed-{$i}";
    }

    $exclude[] = 'cs-edge';
    $ids = array_keys(SessionStateStore::changed_since(2000, $exclude));
    sort($ids);
    assert_equal(['cs-mixed', 'cs-new'], $ids, 'a 1500 id exclusion list works (no bound-variable limit) and still excludes the last id');
    assert_equal(['cs-edge', 'cs-mixed', 'cs-new'], (static function (): array {
        $ids = array_keys(SessionStateStore::changed_since(2000, ["x' OR '1'='1", 'a"b;--']));
        sort($ids);

        return $ids;
    })(), 'excluded ids that look like SQL are plain ids and exclude nothing');
    SessionStateStore::merge("conv'x\"y", ['goal' => 'Odd id'], 5000);
    assert_equal('Odd id', SessionStateStore::changed_since(5000, [])["conv'x\"y"]['goal']['value'] ?? null, 'a conversation id with quotes comes back as it was stored');
});

inbox_group('PushAlertStore::replace compares key-sorted maps: the same alerts in another key order are not rewritten (Contract 22)', static function (): void {
    $alerts = ['zeta' => ['key' => 'r:1', 'sent_at' => 100], 'alpha' => ['key' => 'r:2', 'sent_at' => 200], 'mid' => ['key' => 'r:3', 'sent_at' => 300]];
    PushAlertStore::replace($alerts);
    $pdo = new PDO('sqlite:' . \HostAgent\Services\Config::sessions_sqlite_path());
    $pdo->exec('CREATE TABLE IF NOT EXISTS test_alert_writes (session_name TEXT)');
    $pdo->exec('DELETE FROM test_alert_writes');
    $pdo->exec('CREATE TRIGGER IF NOT EXISTS test_alert_deletes AFTER DELETE ON push_alerts BEGIN INSERT INTO test_alert_writes (session_name) VALUES (old.session_name); END');
    $writes = static fn (): int => (int)$pdo->query('SELECT COUNT(*) FROM test_alert_writes')->fetchColumn();

    foreach ([['mid', 'zeta', 'alpha'], ['alpha', 'mid', 'zeta'], ['zeta', 'alpha', 'mid']] as $order) {
        $shuffled = [];

        foreach ($order as $name) {
            $shuffled[$name] = $alerts[$name];
        }

        PushAlertStore::replace($shuffled);
    }

    assert_equal(0, $writes(), 'handing the same alerts in any key order rewrites nothing (the table is not deleted and refilled)');
    $mark = $writes();
    PushAlertStore::replace(['mid' => $alerts['mid'], 'zeta' => $alerts['zeta']]);
    assert_equal($mark + 3, $writes(), 'a real change still rewrites the table (control: the trigger sees the delete)');
    assert_equal(['mid', 'zeta'], array_keys((static function (): array {
        $read = PushAlertStore::read();
        ksort($read);

        return $read;
    })()), 'and stores what was given');
    $pdo->exec('DROP TRIGGER test_alert_deletes');
    $pdo->exec('DROP TABLE test_alert_writes');
});

inbox_group('PushAlertStore: the seeded marker lives in the sessions database with the alerts, not in the push database (Contract 21)', static function (): void {
    PushAlertStore::replace(['sess-seed' => ['key' => 'r:seed', 'sent_at' => 1]]);
    assert_equal(true, PushAlertStore::seeded(), 'sanity: seeded after a write');
    $push = (string)getenv('PUSH_SQLITE_FILE');
    $sessions = \HostAgent\Services\Config::sessions_sqlite_path();
    assert_true($push !== '' && $push !== $sessions, 'sanity: the push and the sessions database are two files');
    SqliteDb::reset_connections_for_tests();

    foreach (['', '-wal', '-shm'] as $suffix) {
        @unlink($push . $suffix);
    }

    assert_equal(true, PushAlertStore::seeded(), 'losing the push database does not unseed the alerts: the marker is not stored there');
    assert_equal(['sess-seed' => ['key' => 'r:seed', 'sent_at' => 1]], PushAlertStore::read(), 'and the alerts are still there');
    SqliteDb::reset_connections_for_tests();

    foreach (['', '-wal', '-shm'] as $suffix) {
        @unlink($sessions . $suffix);
    }

    assert_equal([], PushAlertStore::read(), 'losing the sessions database loses the alerts');
    assert_equal(false, PushAlertStore::seeded(), 'and the marker with them: the next tick seeds again instead of replaying every wait with no alert stored');
    PushAlertStore::replace([]);
    assert_equal(true, PushAlertStore::seeded(), 'writing again seeds it');
});

test_exit();
