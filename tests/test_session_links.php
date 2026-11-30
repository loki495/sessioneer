<?php

declare(strict_types=1);

require __DIR__ . '/lib/assert.php';
require dirname(__DIR__) . '/host-agent/lib/Sessions.php';

use HostAgent\Services\Config;
use HostAgent\Stores\SessionLinkStore;
use HostAgent\Stores\SidecarStore;
use HostAgent\Stores\SqliteDb;

$fixture = sys_get_temp_dir() . '/sessioneer-link-' . bin2hex(random_bytes(8));
$workConfig = $fixture . '/.claude-work';
$archive = $workConfig . '/projects/-example';
mkdir($archive, 0700, true);

putenv("HOME_ROOT={$fixture}");
putenv("PUSH_SQLITE_FILE={$fixture}/durable.sqlite");
putenv("SESSIONS_SQLITE_FILE={$fixture}/runtime.sqlite");
putenv("OPENCODE_DB_PATH={$fixture}/unused-opencode.db");
putenv("CODEX_BRIDGE_SOCKET={$fixture}/unused-codex.sock");
putenv('SOCKET_CLIENT_FAIL_FAST_IF_ABSENT=1');
(new ReflectionProperty(Config::class, 'agentsConfig'))->setValue(null, [
    'claude' => ['profiles' => ['work' => ['config_dir' => $workConfig]]],
]);

if (Config::push_sqlite_path() !== $fixture . '/durable.sqlite' || Config::sessions_sqlite_path() !== $fixture . '/runtime.sqlite') {
    throw new RuntimeException('Session link tests require isolated SQLite databases');
}

$id = '99999999-8888-4777-a666-555555555555';
$name = 'claude-headless-20260101-120000';
$file = $archive . '/' . $id . '.jsonl';
file_put_contents($file, '{"type":"user","cwd":"/example","message":{"role":"user","content":"Archived transcript"}}' . "\n");

try {
    SidecarStore::write_sidecar($name, ['agent_session_id' => $id, 'runtime' => 'headless']);
    SidecarStore::delete_sidecar($name);
    SidecarStore::delete_sidecar($name);
    assert_equal(null, SidecarStore::read_sidecar($name), 'archiving clears the live sidecar');
    assert_equal($id, SessionLinkStore::find($name), 'archiving keeps the alias across retry');

    // Recreate the runtime DB to simulate loss of its tmpfs state.
    SqliteDb::reset_connections_for_tests();
    unlink($fixture . '/runtime.sqlite');

    $action = ['action' => 'resolve_session_link'];
    $found = ['ok' => true, 'agent_session_id' => $id];
    assert_equal($found, dispatch_action($action + ['session' => $name]), 'former tracking name resolves after runtime state is gone');
    assert_equal($found, dispatch_action($action + ['agent_session_id' => $id]), 'canonical link resolves to the archive');
    assert_equal($found, dispatch_action($action + ['session' => $id]), 'old links that already used a conversation id still resolve');
    $history = dispatch_action(['action' => 'archived_session_history', 'agent_session_id' => $id, 'limit' => 1]);
    assert_true(($history['ok'] ?? false) === true, 'archived history finds the Work profile without a profile parameter');
    assert_equal('Archived transcript', $history['entries'][0]['blocks'][0]['text'] ?? null, 'the archived history contains the message');
    assert_true(!dispatch_action($action + ['session' => 'unknown-session'])['ok'], 'unknown session has no redirect');
    unlink($file);
    assert_true(!dispatch_action($action + ['session' => $name])['ok'], 'an alias with no transcript has no redirect');
} finally {
    if (is_file($file)) {
        unlink($file);
    }
    SqliteDb::reset_connections_for_tests();
    foreach (glob($fixture . '/*.sqlite*') ?: [] as $database) {
        unlink($database);
    }
    rmdir($archive);
    rmdir(dirname($archive));
    rmdir($workConfig);
    rmdir($fixture);
}

test_exit();
