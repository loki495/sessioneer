<?php
declare(strict_types=1);

/**
 * The pin action: stored in the sidecar (the field both automatic reapers read), marks list rows,
 * orders pinned rows first, then starred, then blocked, working and idle, and reports an unknown
 * session as a handled error. The 12h cleanup and the rotation reaper are covered next to their own
 * code (test_sessions_lifecycle.php, test_session_flow_archive_replaced.php).
 */

require __DIR__ . '/lib/assert.php';

$db = sys_get_temp_dir() . '/sessioneer-test-pin-' . bin2hex(random_bytes(4)) . '.sqlite';
putenv("SESSIONS_SQLITE_FILE={$db}");

require dirname(__DIR__) . '/host-agent/lib/Sessions.php';

use HostAgent\Stores\SidecarStore;

foreach (['s-idle-old', 's-idle-new', 's-work', 's-block', 's-star-idle', 's-pin-idle'] as $n) {
    SidecarStore::write_sidecar($n, ['workdir' => '/tmp/' . $n, 'spawned_at' => 1, 'title' => $n]);
}

$on = dispatch_action(['action' => 'pin_session', 'session' => 's-pin-idle', 'pinned' => true]);
assert_equal(['ok' => true, 'pinned' => true], $on, 'pin: a tracked session can be pinned');
assert_equal(['s-pin-idle' => true], SidecarStore::pinned_names(), 'pin: stored in the sidecar');
assert_equal(true, SidecarStore::read_sidecar('s-pin-idle')['pinned'], 'pin: read_sidecar reports it, which is what the reapers read');
assert_equal(false, SidecarStore::read_sidecar('s-idle-old')['pinned'], 'pin: an unpinned session reads back false, not null');

dispatch_action(['action' => 'star_session', 'session' => 's-star-idle', 'starred' => true]);

$rows = [
    ['name' => 's-idle-old', 'status' => 'idle', 'activity' => 1],
    ['name' => 's-idle-new', 'status' => 'idle', 'activity' => 9],
    ['name' => 's-work', 'status' => 'working', 'activity' => 5],
    ['name' => 's-block', 'status' => 'blocked', 'activity' => 2],
    ['name' => 's-star-idle', 'status' => 'idle', 'activity' => 0],
    ['name' => 's-pin-idle', 'status' => 'idle', 'activity' => 0],
];
$out = sessioneer_with_stars(['ok' => true, 'sessions' => $rows]);
assert_equal(
    ['s-pin-idle', 's-star-idle', 's-block', 's-work', 's-idle-new', 's-idle-old'],
    array_column($out['sessions'], 'name'),
    'pin: order is pinned, starred, blocked, working, idle by recency'
);
assert_equal(true, $out['sessions'][0]['pinned'], 'pin: the row carries pinned=true');
assert_equal(false, $out['sessions'][1]['pinned'], 'pin: a starred row that is not pinned carries pinned=false');
assert_equal(true, $out['sessions'][1]['starred'], 'pin: starring still works alongside the pin');

dispatch_action(['action' => 'pin_session', 'session' => 's-pin-idle', 'pinned' => false]);
assert_equal([], SidecarStore::pinned_names(), 'pin: unpinning clears it');
assert_equal(false, SidecarStore::read_sidecar('s-pin-idle')['pinned'], 'pin: and read_sidecar agrees');

$missing = dispatch_action(['action' => 'pin_session', 'session' => 'nope', 'pinned' => true]);
assert_equal(['ok' => false, 'message' => 'Session not found'], $missing, 'pin: an unknown session is a handled error');

@unlink($db);
