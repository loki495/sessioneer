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
use HostAgent\Stores\PushSubscriptionStore;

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

PushSubscriptionStore::add_push_subscription(['endpoint' => "http://127.0.0.1:{$port}/ok", 'keys' => ['p256dh' => $b64url("\x04" . $ec['ec']['x'] . $ec['ec']['y']), 'auth' => $b64url(random_bytes(16))]]);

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
    assert_equal(0, $seed['exit'], 'the seeding tick exits 0');
    $before = pt_requests();
    AwayStore::set(null, 'out', [], time() - 60);
    SqliteDb_reset();
    inbox_make_session($root, 'claude-headless-1700000103', 'eeeeeeee-1111-4111-8111-eeeeeeeeee03', [['user', 'Go'], ['assistant', 'May I?']], ['status' => 'blocked', 'blocked' => inbox_prompt('req-control')]);
    $tick = pt_tick();
    assert_equal(0, $tick['exit'], 'the tick exits 0');
    assert_equal($before + 1, pt_requests(), 'the new wait is pushed at once (the older one was seeded and stays silent)');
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

test_exit();
