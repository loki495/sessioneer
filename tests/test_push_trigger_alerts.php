<?php

declare(strict_types=1);

/**
 * Phase 4 (Contract 11.1, 11.2, 11.3), the push-check tick host-agent/push_trigger.php run as a real subprocess against
 * an isolated HOME, sessions and push databases and a local stand-in push service (tests/fixtures/push_endpoint_stub.php,
 * never a real push service). Written before the implementation, from the Contract only. Intent notes per group:
 *  - the tick's rows come through the same pipeline as the dashboard list: an idle session whose account has a bucket at
 *    100 percent is a problem row (the flow overlay sets quota_exhausted, which the tick must carry into the alert pass),
 *    so PUSH_LEVEL_PROBLEM=now pushes it once; the quota-bucket pass itself is switched off for this group so that its own
 *    push does not blur the count;
 *  - the alert pass pushes a new wait at once while away (control, so the harness is known to work);
 *  - an alert pass that throws is logged at once (stderr), exits 0, and the quota pass still delivers its push; the wait
 *    the failed pass could not announce is announced by the next healthy tick;
 *  - the same failure with SESSIONEER_DEBUG=1 is rethrown at the end of the tick (non-zero exit), after the quota pass ran.
 *  - a tick whose tmux listing failed (Contract 18): a stand-in `tmux` on PATH answers "ok" (lists one terminal session) or
 *    "fail" (exit 1, "server exited unexpectedly"); the failed tick counts as degraded, so every stored alert and wait start is
 *    exactly as before and nothing is sent, and the next healthy tick replays nothing. Seam assumed: the listing's failure
 *    is read from the exit status/message of the `tmux` command (as SessionService does with all_tmux_panes()), and an absent
 *    server ("no server running", "error connecting ... No such file or directory", the state of every other group here)
 *    is an empty box, not a failure.
 *  - Contracts 23 to 25 (same stand-in tmux, with a chosen stderr): only "no server running" and a missing or refused socket
 *    are an empty listing, any other tmux failure (also "Resource temporarily unavailable", "Permission denied") is degraded;
 *    the host `list` action then observes no wait times and keeps its reply shape; the parent-notice and session passes
 *    also skip a failed listing and leave their stored state alone (a later finish push still fires), the quota pass runs.
 * The failure is injected with PHP's auto_prepend_file: a stand-in for HostAgent\Services\PushAlertService and
 * HostAgent\Stores\PushAlertStore whose every static method throws, so the test depends only on the Contract's two class
 * names, not on how the pass is wired inside check_and_send_alerts().
 * Assumption where the Contract is silent: the quota bucket crossing is the only push the quota pass makes here, and the
 * session pass makes no push for a session that merely sits idle or blocked.
 */

require __DIR__ . '/lib/session_state.php';
require __DIR__ . '/lib/inbox.php';

$root = state_env('push-trigger');
putenv('CLAUDE_BIN=' . $root . '/no-such-claude');
putenv('HEADLESS_SYNC_SECONDS=0');
putenv('PARENT_NOTIFY_ENABLED=0');
putenv('PUSH_TIMER_UNIT_NAME=sessioneer-test-fake-push-timer-' . bin2hex(random_bytes(4)) . '.timer');

foreach (['PUSH_LEVEL_NEEDS_YOU', 'PUSH_LEVEL_FINISHED', 'PUSH_LEVEL_PROBLEM', 'PUSH_PRESENT_GRACE_SECONDS', 'SESSIONEER_DEBUG', 'PUSH_QUOTA_NOTIFICATIONS_ENABLED'] as $key) {
    putenv($key);
}

require_once dirname(__DIR__) . '/host-agent/lib/Sessions.php';

use HostAgent\Services\Config;
use HostAgent\Stores\AwayStore;
use HostAgent\Stores\GlobalStateStore;
use HostAgent\Services\PushDeliveryService;
use HostAgent\Services\PushHealthService;
use HostAgent\Stores\PushAlertStore;
use HostAgent\Stores\PushSubscriptionStore;
use HostAgent\Stores\SessionStateStore;

assert_true(str_starts_with(Config::sessions_sqlite_path(), sys_get_temp_dir() . '/sessioneer-test-state-push-trigger-'), 'everything runs on the isolated sessions database');

$vapid = Minishlink\WebPush\VAPID::createVapidKeys();
putenv('VAPID_PUBLIC_KEY=' . $vapid['publicKey']);
putenv('VAPID_PRIVATE_KEY=' . $vapid['privateKey']);

$ec = openssl_pkey_get_details(openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]));
$b64url = static fn (string $d): string => rtrim(strtr(base64_encode($d), '+/', '-_'), '=');
$stubLog = $root . '/stub.log';
$reserve = stream_socket_server('tcp://127.0.0.1:0');
$addr = (string)stream_socket_get_name($reserve, false);
fclose($reserve);
$port = (int)substr($addr, strrpos($addr, ':') + 1);
$stub = proc_open(['php', '-S', "127.0.0.1:{$port}", __DIR__ . '/fixtures/push_endpoint_stub.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $stubPipes, null, ['SESSIONEER_STUB_LOG' => $stubLog, 'PATH' => getenv('PATH') ?: '/usr/bin:/bin']);
register_shutdown_function(static function () use ($stub): void {
    proc_terminate($stub);
    proc_close($stub);
});

for ($i = 0; $i < 40; $i++) {
    usleep(100000);
    $probe = @fsockopen('127.0.0.1', $port);

    if ($probe !== false) {
        fclose($probe);
        break;
    }
}

$subscriptionKeys = ['p256dh' => $b64url("\x04" . str_pad($ec['ec']['x'], 32, "\0", STR_PAD_LEFT) . str_pad($ec['ec']['y'], 32, "\0", STR_PAD_LEFT)), 'auth' => $b64url(random_bytes(16))];
$okEndpoint = "http://127.0.0.1:{$port}/ok";
PushSubscriptionStore::add_push_subscription(['endpoint' => $okEndpoint, 'keys' => $subscriptionKeys]);

$prepend = $root . '/inject-alert-failure.php';
file_put_contents($prepend, <<<'PHP'
<?php
namespace HostAgent\Services {
    final class PushAlertService
    {
        public static function __callStatic(string $name, array $args): never
        {
            throw new \RuntimeException('injected alert failure');
        }
    }
}
namespace HostAgent\Stores {
    final class PushAlertStore
    {
        public static function __callStatic(string $name, array $args): never
        {
            throw new \RuntimeException('injected alert failure');
        }
    }
}
PHP);

function pt_requests(): int
{
    global $stubLog;

    return count(array_filter(explode("\n", (string)@file_get_contents($stubLog))));
}

/** One tick of the real timer script. @param array<string, string> $env @return array{exit: int, out: string} */
function pt_tick(array $env = [], bool $inject = false): array
{
    global $prepend, $root;

    @unlink($root . '/cache/flow-quota.json');
    SqliteDb_reset();
    $base = array_diff_key(getenv(), ['SESSIONEER_SELF' => 1, 'SESSIONEER_SESSION_NAME' => 1, 'CODEX_THREAD_ID' => 1]);
    $base['HOME'] = (string)getenv('HOME_ROOT');
    $command = ['php'];

    if ($inject) {
        array_push($command, '-d', 'auto_prepend_file=' . $prepend);
    }

    $command[] = dirname(__DIR__) . '/host-agent/push_trigger.php';
    $process = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, null, $env + $base);
    fclose($pipes[0]);
    $out = (string)stream_get_contents($pipes[1]) . (string)stream_get_contents($pipes[2]);
    $exit = proc_close($process);
    SqliteDb_reset();

    return ['exit' => $exit, 'out' => $out];
}

function SqliteDb_reset(): void
{
    \HostAgent\Stores\SqliteDb::reset_connections_for_tests();
}

function pt_quota(int $sessionPct): void
{
    GlobalStateStore::write(Config::quota_live_state_key(), [
        'captured_at' => time(),
        'session' => ['pct' => $sessionPct, 'resets_at' => time() + 3 * 3600],
        'week_all' => ['pct' => 10, 'resets_at' => time() + 3 * 86400],
    ]);
}

inbox_group('the tick builds its rows like the dashboard list: a quota-exhausted account makes an idle session a problem', static function () use ($root): void {
    putenv('PUSH_LEVEL_PROBLEM=now');
    putenv('PUSH_QUOTA_NOTIFICATIONS_ENABLED=0');
    inbox_make_session($root, 'claude-headless-1700000101', 'eeeeeeee-1111-4111-8111-eeeeeeeeee01');
    pt_quota(40);
    $first = pt_tick();
    assert_equal(0, $first['exit'], 'the first tick exits 0' . ($first['exit'] === 0 ? '' : ' - ' . $first['out']));
    assert_equal(0, pt_requests(), 'a healthy session: no push, and the first tick only stores the current state');
    pt_quota(100);
    $second = pt_tick();
    assert_equal(0, $second['exit'], 'the next tick, with the account at 100 percent, exits 0');
    assert_equal(1, pt_requests(), 'the idle session is a problem row now (quota_exhausted from the flow overlay) and PUSH_LEVEL_PROBLEM=now pushes it');
    pt_tick();
    assert_equal(1, pt_requests(), 'once: the same state on the next tick pushes nothing more');
    putenv('PUSH_LEVEL_PROBLEM');
    putenv('PUSH_QUOTA_NOTIFICATIONS_ENABLED');
});

inbox_group('control: the alert pass pushes a new wait at once while away', static function () use ($root): void {
    pt_quota(50);
    inbox_make_session($root, 'claude-headless-1700000102', 'eeeeeeee-1111-4111-8111-eeeeeeeeee02', [['user', 'Go'], ['assistant', 'May I?']], ['status' => 'blocked', 'blocked' => inbox_prompt('req-seed')]);
    $seed = pt_tick();
    assert_equal(0, $seed['exit'], 'the first tick of this group exits 0');
    $before = pt_requests();
    AwayStore::set(null, 'out', [], time() - 60);
    SqliteDb_reset();
    inbox_make_session($root, 'claude-headless-1700000103', 'eeeeeeee-1111-4111-8111-eeeeeeeeee03', [['user', 'Go'], ['assistant', 'May I?']], ['status' => 'blocked', 'blocked' => inbox_prompt('req-control')]);
    $tick = pt_tick();
    assert_equal(0, $tick['exit'], 'the tick exits 0');
    assert_equal($before + 2, pt_requests(), 'away pushes every wait that has no stored alert at once: both 102 (blocked since before the away began, still inside the grace on the tick before it, so nothing was stored for it) and 103 (new)');
});

inbox_group('an alert pass that throws is logged and does not stop the quota pass', static function () use ($root): void {
    pt_quota(50);
    pt_tick();
    $before = pt_requests();
    inbox_make_session($root, 'claude-headless-1700000104', 'eeeeeeee-1111-4111-8111-eeeeeeeeee04', [['user', 'Go'], ['assistant', 'May I?']], ['status' => 'blocked', 'blocked' => inbox_prompt('req-failed-pass')]);
    pt_quota(95);
    $tick = pt_tick([], true);
    assert_equal(0, $tick['exit'], 'without debug the tick still exits 0' . ($tick['exit'] === 0 ? '' : ' - ' . $tick['out']));
    assert_true(str_contains($tick['out'], 'injected alert failure'), 'the failure is logged at once (output was ' . json_encode(substr($tick['out'], 0, 300)) . ')');
    assert_equal($before + 1, pt_requests(), 'exactly one push arrived: the quota near-limit push; the wait the failed pass could not announce was not');
    $recover = pt_tick();
    assert_equal(0, $recover['exit'], 'a healthy tick afterwards exits 0');
    assert_equal($before + 2, pt_requests(), 'and it announces the wait the failed tick missed (nothing was stored as sent)');
});

inbox_group('with SESSIONEER_DEBUG the failure is rethrown at the end of the tick, after the quota pass ran', static function () use ($root): void {
    pt_quota(60);
    pt_tick();
    $before = pt_requests();
    inbox_make_session($root, 'claude-headless-1700000105', 'eeeeeeee-1111-4111-8111-eeeeeeeeee05', [['user', 'Go'], ['assistant', 'May I?']], ['status' => 'blocked', 'blocked' => inbox_prompt('req-debug')]);
    pt_quota(100);
    $tick = pt_tick(['SESSIONEER_DEBUG' => '1'], true);
    assert_true($tick['exit'] !== 0, 'the tick ends with a non-zero exit');
    assert_true(str_contains($tick['out'], 'injected alert failure'), 'and names the failure');
    assert_equal($before + 1, pt_requests(), 'the quota pass ran first: its limit-reached push arrived, and the alert pass sent nothing');
});

inbox_group('a degraded annotation changes no alert and sends nothing; the next healthy tick does not replay it (Contract 16)', static function () use ($root): void {
    $name = 'claude-headless-1700000106';
    $conversation = 'eeeeeeee-1111-4111-8111-eeeeeeeeee06';
    pt_tick();
    inbox_make_session($root, $name, $conversation);
    SessionStateStore::merge($conversation, ['state' => 'Waiting on Andres: pick a name'], time() - 30);
    AwayStore::set(null, 'out', [], time() - 60);
    SqliteDb_reset();
    $before = pt_requests();
    $healthy = pt_tick();
    assert_equal(0, $healthy['exit'], 'the healthy tick exits 0');
    assert_equal($before + 1, pt_requests(), 'a status-line wait is pushed at once while away');
    SqliteDb_reset();
    $stored = PushAlertStore::read()[$name] ?? null;
    assert_true(is_array($stored) && str_starts_with((string)($stored['key'] ?? ''), 's:'), 'and its "s:" alert is stored');

    $pdo = new PDO('sqlite:' . \HostAgent\Services\Config::sessions_sqlite_path());
    $pdo->exec('ALTER TABLE session_state RENAME COLUMN value_json TO value_json_broken');
    SqliteDb_reset();

    try {
        $degraded = pt_tick();
    } finally {
        SqliteDb_reset();
        $pdo->exec('ALTER TABLE session_state RENAME COLUMN value_json_broken TO value_json');
        SqliteDb_reset();
    }

    assert_equal(0, $degraded['exit'], 'the tick whose session_state read fails still exits 0 (a read failure is not a crash)');
    assert_true(str_contains($degraded['out'], 'Inbox:'), 'the read failure is logged (output was ' . json_encode(substr($degraded['out'], 0, 200)) . ')');
    assert_equal($before + 1, pt_requests(), 'the degraded tick sent nothing');
    assert_equal($stored, PushAlertStore::read()[$name] ?? null, 'and the stored alert is exactly as it was: the wait was not read as gone');
    $after = pt_tick();
    assert_equal(0, $after['exit'], 'the next healthy tick exits 0');
    assert_equal($before + 1, pt_requests(), 'and it pushes nothing again: the alert was never cleared, so there is nothing to replay');
    assert_equal($stored, PushAlertStore::read()[$name] ?? null, 'the alert is still the same one');
});

/**
 * A stand-in `tmux` earlier on the tick's PATH, so no real tmux is ever asked. Mode "ok": the sessions listed in
 * fakebin/sessions (one `name|activity|attached` per line) exist, each with one pane (an empty pane list would make the
 * listing prune every tracked session). Mode "fail": every call exits 1 with $stderr (SOCK stands for the
 * socket path), by default a message that is not "no server running" / "error connecting ... (No such file or directory)" (a crashed or unreachable server,
 * not an empty box), so the listing is incomplete.
 */
function pt_fake_tmux(string $mode, array $sessions = [], string $stderr = 'server exited unexpectedly'): string
{
    global $root;

    $dir = $root . '/fakebin';
    @mkdir($dir, 0700, true);
    file_put_contents($dir . '/mode', $mode);
    file_put_contents($dir . '/stderr', $stderr);
    file_put_contents($dir . '/sessions', $sessions === [] ? '' : implode("\n", $sessions) . "\n");
    file_put_contents($dir . '/tmux', <<<'SH'
#!/bin/sh
dir=$(dirname "$0")
if [ "$(cat "$dir/mode")" = "fail" ]; then
  sed "s|SOCK|$2|" "$dir/stderr" >&2
  exit 1
fi
case "$3" in
  list-sessions) cat "$dir/sessions" ;;
  list-panes) [ "$4" = "-a" ] && awk -F'|' 'NF { print $1 "|424242|pane" }' "$dir/sessions" ;;
esac
exit 0
SH);
    chmod($dir . '/tmux', 0700);

    return $dir . ':' . (string)getenv('PATH');
}

/** @return list<array<string, mixed>> every stored wait time, by session name */
function pt_waits(): array
{
    $pdo = new PDO('sqlite:' . Config::sessions_sqlite_path());

    return $pdo->query('SELECT session_name, wait_key, since FROM inbox_waiting ORDER BY session_name')->fetchAll(PDO::FETCH_ASSOC);
}

inbox_group('a tick whose tmux listing failed is degraded: no alert is deleted and no wait start is forgotten (Contract 18)', static function () use ($root): void {
    $name = 'cc-away-tick-18';
    $conversation = 'eeeeeeee-1111-4111-8111-eeeeeeeeee18';
    pt_quota(50);
    inbox_make_session($root, $name, $conversation, [['user', 'Go'], ['assistant', 'May I?']], ['status' => 'blocked', 'blocked' => inbox_prompt('req-tmux-18')], ['runtime' => 'tmux']);
    AwayStore::set(null, 'out', [], time() - 60);
    SqliteDb_reset();
    $path = pt_fake_tmux('ok', [$name . '|' . time() . '|0']);
    $before = pt_requests();
    $healthy = pt_tick(['PATH' => $path]);
    assert_equal(0, $healthy['exit'], 'the healthy tick exits 0' . ($healthy['exit'] === 0 ? '' : ' - ' . $healthy['out']));
    SqliteDb_reset();
    $alerts = PushAlertStore::read();
    $waits = pt_waits();
    assert_true(isset($alerts[$name]), 'sanity: the terminal session\'s wait is announced and stored while away (the fake tmux lists it)' . (isset($alerts[$name]) ? '' : ' - got ' . json_encode($alerts)));
    assert_true(in_array($name, array_column($waits, 'session_name'), true), 'sanity: and its wait start is stored');
    assert_true(count($alerts) >= 2 && count($waits) >= 2, 'sanity: the headless sessions of the earlier groups are stored too');
    $afterHealthy = pt_requests();
    assert_true($afterHealthy > $before, 'sanity: the healthy tick pushed the new wait');

    pt_fake_tmux('fail');
    $failed = pt_tick(['PATH' => $path]);
    assert_equal(0, $failed['exit'], 'the tick whose tmux listing fails still exits 0 (an incomplete listing is not a crash)');
    SqliteDb_reset();
    assert_equal($afterHealthy, pt_requests(), 'the degraded tick sent nothing');
    assert_equal($alerts, PushAlertStore::read(), 'no stored alert changed: the terminal session missing from the listing is not read as gone');
    assert_equal($waits, pt_waits(), 'no wait start changed either: wait times are not observed on an incomplete listing, so none of them is deleted');

    pt_fake_tmux('ok', [$name . '|' . time() . '|0']);
    $after = pt_tick(['PATH' => $path]);
    assert_equal(0, $after['exit'], 'the next healthy tick exits 0');
    SqliteDb_reset();
    assert_equal($afterHealthy, pt_requests(), 'and it replays nothing: the alert was never cleared');
    assert_equal($alerts, PushAlertStore::read(), 'the alerts are exactly the same');
    assert_equal($waits, pt_waits(), 'and so are the wait starts (the wait did not restart from now)');
});

inbox_group('only "no server running" and a missing or refused socket mean an empty listing; every other tmux failure is a failed listing (Contract 23)', static function () use ($root): void {
    $name = 'cc-away-tick-23';
    $make = static fn () => inbox_make_session($root, $name, 'eeeeeeee-1111-4111-8111-eeeeeeeeee23', [['user', 'Go'], ['assistant', 'May I?']], ['status' => 'blocked', 'blocked' => inbox_prompt('req-tmux-23')], ['runtime' => 'tmux']);
    pt_quota(50);
    AwayStore::set(null, 'out', [], time() - 60);

    foreach (['server exited unexpectedly', 'error connecting to SOCK (Resource temporarily unavailable)', 'error connecting to SOCK (Permission denied)'] as $stderr) {
        $make();
        SqliteDb_reset();
        $path = pt_fake_tmux('ok', [$name . '|' . time() . '|0']);
        $healthy = pt_tick(['PATH' => $path]);
        assert_equal(0, $healthy['exit'], "[{$stderr}] the healthy tick exits 0");
        SqliteDb_reset();
        $alerts = PushAlertStore::read();
        $waits = pt_waits();
        $requests = pt_requests();
        assert_true(isset($alerts[$name]) && in_array($name, array_column($waits, 'session_name'), true), "[{$stderr}] sanity: the terminal session's alert and wait start are stored");
        pt_fake_tmux('fail', [], $stderr);
        $failed = pt_tick(['PATH' => $path]);
        assert_equal(0, $failed['exit'], "[{$stderr}] the failed tick exits 0");
        SqliteDb_reset();
        assert_equal($requests, pt_requests(), "[{$stderr}] a failed listing: nothing is sent");
        assert_equal($alerts, PushAlertStore::read(), "[{$stderr}] and no alert is deleted");
        assert_equal($waits, pt_waits(), "[{$stderr}] and no wait start is deleted");
    }

    foreach (['no server running on SOCK', 'error connecting to SOCK (No such file or directory)', 'error connecting to SOCK (Connection refused)'] as $stderr) {
        $make();
        SqliteDb_reset();
        $path = pt_fake_tmux('ok', [$name . '|' . time() . '|0']);
        pt_tick(['PATH' => $path]);
        SqliteDb_reset();
        assert_true(isset(PushAlertStore::read()[$name]) && in_array($name, array_column(pt_waits(), 'session_name'), true), "[{$stderr}] sanity: the alert and the wait start are stored");
        pt_fake_tmux('fail', [], $stderr);
        $empty = pt_tick(['PATH' => $path]);
        assert_equal(0, $empty['exit'], "[{$stderr}] the tick exits 0");
        SqliteDb_reset();
        assert_true(!isset(PushAlertStore::read()[$name]), "[{$stderr}] an empty box is a real listing: the session that is not there loses its alert");
        assert_true(!in_array($name, array_column(pt_waits(), 'session_name'), true), "[{$stderr}] and its wait start");
    }
});

inbox_group('the host list action observes wait times only without a tag filter and with a complete listing, and its reply shape is unchanged (Contract 24)', static function () use ($root): void {
    $name = 'cc-away-list-24';
    inbox_make_session($root, $name, 'eeeeeeee-1111-4111-8111-eeeeeeeeee24', [['user', 'Go'], ['assistant', 'May I?']], ['status' => 'blocked', 'blocked' => inbox_prompt('req-list-24')], ['runtime' => 'tmux']);
    SqliteDb_reset();
    $original = (string)getenv('PATH');
    $listed = static function (string $path, array $request = []): array {
        putenv('PATH=' . $path);

        try {
            return dispatch_action(['action' => 'list'] + $request);
        } finally {
            putenv('PATH=' . (string)getenv('PT_ORIGINAL_PATH'));
        }
    };
    putenv('PT_ORIGINAL_PATH=' . $original);

    try {
        $path = pt_fake_tmux('ok', [$name . '|' . time() . '|0']);
        $healthy = $listed($path);
        assert_equal(true, $healthy['ok'] ?? null, 'the healthy list works');
        assert_true(!array_key_exists('listing_ok', $healthy), 'the list reply has no listing_ok key');
        assert_true(in_array($name, array_column($healthy['sessions'] ?? [], 'name'), true), 'sanity: the terminal session is listed');
        $waits = pt_waits();
        assert_true(in_array($name, array_column($waits, 'session_name'), true), 'sanity: the list observed its wait');
        pt_fake_tmux('fail', [], 'server exited unexpectedly');
        $failed = $listed($path);
        assert_equal(true, $failed['ok'] ?? null, 'a list during a failed listing still answers');
        assert_true(!array_key_exists('listing_ok', $failed), 'with the same reply shape: no listing_ok key');
        assert_equal(array_keys($healthy), array_keys($failed), 'and the same top-level keys');
        assert_equal($waits, pt_waits(), 'no wait time is observed or deleted while the listing is incomplete');
        pt_fake_tmux('fail', [], 'error connecting to SOCK (Permission denied)');
        $listed($path);
        assert_equal($waits, pt_waits(), 'also for a refused socket');
        pt_fake_tmux('ok', []);
        $listed($path);
        assert_true(!in_array($name, array_column(pt_waits(), 'session_name'), true), 'control: a complete listing without the session still observes, and deletes its wait');
    } finally {
        putenv('PATH=' . $original);
        putenv('PT_ORIGINAL_PATH');
    }
});

inbox_group('a failed listing also skips the parent-notice and session passes and leaves their state alone; the quota pass still runs (Contract 25)', static function () use ($root): void {
    $parent = 'claude-headless-1700000125';
    $child = 'cc-away-tick-25';
    inbox_make_session($root, $parent, 'eeeeeeee-1111-4111-8111-eeeeeeeeee25');
    $makeChild = static fn (string $status) => inbox_make_session($root, $child, 'eeeeeeee-1111-4111-8111-eeeeeeeeee26', [['user', 'Go'], ['assistant', 'Working on it']], ['status' => $status], ['runtime' => 'tmux', 'spawned_by' => ['agent' => 'claude', 'profile' => null, 'agent_session_id' => 'eeeeeeee-1111-4111-8111-eeeeeeeeee25', 'name' => $parent]]);
    $env = ['PARENT_NOTIFY_ENABLED' => '1', 'PUSH_LEVEL_FINISHED' => 'now', 'PUSH_MIN_WORKING_SECONDS_FOR_FINISH_NOTIFY' => '1'];
    pt_quota(50);
    $makeChild('working');
    SqliteDb_reset();
    $path = pt_fake_tmux('ok', [$child . '|' . time() . '|0']);
    $healthy = pt_tick($env + ['PATH' => $path]);
    assert_equal(0, $healthy['exit'], 'the healthy tick exits 0' . ($healthy['exit'] === 0 ? '' : ' - ' . $healthy['out']));
    SqliteDb_reset();
    assert_equal('working', \HostAgent\Stores\ParentNotifyStore::state($child)['status'] ?? null, 'sanity: the parent-notice pass recorded the child as working');
    assert_equal('working', \HostAgent\Stores\PushSessionStateStore::read_push_session_state()[$child]['state'] ?? null, 'sanity: the session pass recorded it as working');
    \HostAgent\Stores\ParentNotifyStore::save_report($child, 'blocked', 'needs a decision', time());
    $notifyBefore = \HostAgent\Stores\ParentNotifyStore::state($child);
    $reportsBefore = \HostAgent\Stores\ParentNotifyStore::reports($child);
    $sessionsBefore = \HostAgent\Stores\PushSessionStateStore::read_push_session_state();
    $requests = pt_requests();
    SqliteDb_reset();

    pt_fake_tmux('fail');
    $failed = pt_tick($env + ['PATH' => $path]);
    assert_equal(0, $failed['exit'], 'the failed tick exits 0');
    SqliteDb_reset();
    assert_equal($notifyBefore, \HostAgent\Stores\ParentNotifyStore::state($child), 'the child is still recorded as working: it was not read as gone from the incomplete rows');
    assert_equal($reportsBefore, \HostAgent\Stores\ParentNotifyStore::reports($child), 'its pending blocked report was not dropped');
    assert_equal([], \HostAgent\Stores\ParentNotifyStore::held($child), 'and no "session ended while working" notice was queued for its parent');
    assert_equal($sessionsBefore, \HostAgent\Stores\PushSessionStateStore::read_push_session_state(), 'the push session state is exactly as before (the working child was not forgotten)');
    assert_equal($requests, pt_requests(), 'nothing was pushed');

    $makeChild('idle');
    SqliteDb_reset();
    sleep(2);
    $path = pt_fake_tmux('ok', [$child . '|' . time() . '|0']);
    $finish = pt_tick($env + ['PATH' => $path]);
    assert_equal(0, $finish['exit'], 'the next healthy tick exits 0');
    SqliteDb_reset();
    assert_equal($requests + 1, pt_requests(), 'the working-to-idle finish that happened across the failed tick is still announced (one push)');

    $makeChild('working');
    SqliteDb_reset();
    pt_tick($env + ['PATH' => $path]);
    SqliteDb_reset();
    assert_equal('working', \HostAgent\Stores\ParentNotifyStore::state($child)['status'] ?? null, 'control: a healthy tick records the child as working again');
    $path = pt_fake_tmux('ok', []);
    pt_tick($env + ['PATH' => $path]);
    SqliteDb_reset();
    assert_true((\HostAgent\Stores\ParentNotifyStore::state($child)['status'] ?? null) !== 'working', 'control: a healthy tick without the child runs the parent-notice pass (it is no longer recorded as working)');
    assert_true(!isset(\HostAgent\Stores\PushSessionStateStore::read_push_session_state()[$child]), 'and the session pass (the child is forgotten)');
});

inbox_group('the quota pass still runs on a failed listing (Contract 25)', static function (): void {
    pt_quota(50);
    $path = pt_fake_tmux('ok', []);
    pt_tick(['PATH' => $path]);
    $before = pt_requests();
    pt_quota(100);
    pt_fake_tmux('fail');
    $failed = pt_tick(['PATH' => $path]);
    assert_equal(0, $failed['exit'], 'the failed tick exits 0');
    assert_equal($before + 1, pt_requests(), 'the account reaching its limit is still pushed: exactly one request (the alert pass sent none)');
    pt_quota(50);
    pt_fake_tmux('ok', []);
    pt_tick(['PATH' => $path]);
});

inbox_group('an alert delivery failure stays visible in the delivery status after the whole tick (Contract 17)', static function () use ($root, $okEndpoint, $subscriptionKeys): void {
    PushSubscriptionStore::remove_push_subscription($okEndpoint);
    PushSubscriptionStore::add_push_subscription(['endpoint' => 'http://127.0.0.1:1/nothing-listens-here', 'keys' => $subscriptionKeys]);
    inbox_make_session($root, 'claude-headless-1700000107', 'eeeeeeee-1111-4111-8111-eeeeeeeeee07', [['user', 'Go'], ['assistant', 'May I?']], ['status' => 'blocked', 'blocked' => inbox_prompt('req-fail-delivery')]);
    SqliteDb_reset();
    $tick = pt_tick();
    assert_equal(0, $tick['exit'], 'the tick exits 0 although the delivery failed');
    SqliteDb_reset();
    $status = \HostAgent\Stores\GlobalStateStore::read(PushDeliveryService::push_check_status_key()) ?? [];
    assert_true(($status['sent'] ?? 0) >= 1 && ($status['failed'] ?? 0) >= 1, 'the status counts the attempt and the failure after the whole tick (the session pass runs first, the alert pass has the last word): ' . json_encode($status));
    assert_true(is_string($status['last_failure_message'] ?? null) && $status['last_failure_message'] !== '', 'with a failure message');
    assert_equal(false, PushHealthService::push_delivery_check()['ok'] ?? null, 'push_delivery_check reports the failure');
    // Contract 20: the unsettled alert is retried on the next tick, so a tick that settles it must have a working subscription.
    PushSubscriptionStore::remove_push_subscription('http://127.0.0.1:1/nothing-listens-here');
    PushSubscriptionStore::add_push_subscription(['endpoint' => $okEndpoint, 'keys' => $subscriptionKeys]);
    SqliteDb_reset();
    $before = pt_requests();
    $retry = pt_tick();
    assert_equal(0, $retry['exit'], 'the retry tick exits 0');
    assert_equal($before + 1, pt_requests(), 'the retry delivers the unsettled alert: one more request reaches the stub');
    assert_equal(true, PushHealthService::push_delivery_check()['ok'] ?? null, 'and the delivery status clears again (it reflects the most recent tick that sent)');
});

test_exit();
