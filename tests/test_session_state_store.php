<?php

declare(strict_types=1);

/** HostAgent\Stores\SessionStateStore: read()/merge() on the session_state table of the sessions db. */

require __DIR__ . '/lib/session_state.php';

use HostAgent\Stores\SessionStateStore;
use HostAgent\Stores\SqliteDb;

state_env('store');

echo "Empty\n";
assert_equal([], SessionStateStore::read('never-seen'), 'an unknown id reads as an empty array');

echo "Merge and read\n";
SessionStateStore::merge('a', ['goal' => 'Ship it', 'task' => 2674], 100);
assert_equal(['value' => 'Ship it', 'at' => 100], SessionStateStore::read('a')['goal'] ?? null, 'a field is stored as value plus at');
assert_equal(['value' => 2674, 'at' => 100], SessionStateStore::read('a')['task'] ?? null, 'an int stays an int');

SessionStateStore::merge('a', ['now' => 'writing tests'], 200);
assert_equal(['value' => 'Ship it', 'at' => 100], SessionStateStore::read('a')['goal'] ?? null, 'a key not given is untouched');
assert_equal(['value' => 'writing tests', 'at' => 200], SessionStateStore::read('a')['now'] ?? null, 'a new key is added');

SessionStateStore::merge('a', ['goal' => 'Ship it', 'task' => 2675], 300);
assert_equal(100, SessionStateStore::read('a')['goal']['at'] ?? null, 'an unchanged value keeps its old at');
assert_equal(['value' => 2675, 'at' => 300], SessionStateStore::read('a')['task'] ?? null, 'a changed value gets the new at');

echo "Structured values\n";
$commit = ['sha' => 'abc1234', 'subject' => 'Add "quotes", unicode é and | pipes'];
SessionStateStore::merge('a', ['last_commit' => $commit, 'decided' => ['Decided by default: x'], 'last_test' => ['command' => 'pest', 'ok' => false]], 400);
SessionStateStore::merge('a', ['last_commit' => $commit, 'decided' => ['Decided by default: x'], 'last_test' => ['command' => 'pest', 'ok' => false]], 500);
assert_equal(['value' => $commit, 'at' => 400], SessionStateStore::read('a')['last_commit'] ?? null, 'an unchanged object round-trips and keeps its at');
assert_equal(['value' => ['Decided by default: x'], 'at' => 400], SessionStateStore::read('a')['decided'] ?? null, 'so does an unchanged list');
assert_equal(false, SessionStateStore::read('a')['last_test']['value']['ok'] ?? null, 'a false boolean survives');

echo "Removal\n";
SessionStateStore::merge('a', ['now' => null], 600);
assert_true(!array_key_exists('now', SessionStateStore::read('a')), 'a null value removes the field');
assert_true(array_key_exists('goal', SessionStateStore::read('a')), 'and only that field');
SessionStateStore::merge('a', ['never' => null], 700);
assert_true(!array_key_exists('never', SessionStateStore::read('a')), 'removing an absent field stores nothing');
SessionStateStore::merge('a', [], 800);
assert_equal(100, SessionStateStore::read('a')['goal']['at'] ?? null, 'an empty merge changes nothing');

echo "Isolation and persistence\n";
SessionStateStore::merge('b', ['goal' => 'Other'], 900);
assert_equal('Ship it', state_value('a', 'goal'), 'ids do not share state');
assert_equal('Other', state_value('b', 'goal'), 'each reads its own');
SqliteDb::reset_connections_for_tests();
assert_equal('Ship it', state_value('a', 'goal'), 'state survives a new connection');
$pdo = new PDO('sqlite:' . getenv('SESSIONS_SQLITE_FILE'));
assert_equal('session_state', $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='session_state'")->fetchColumn(), 'it lives in the session_state table of the sessions db');

test_exit();
