<?php

declare(strict_types=1);

/**
 * End-state webhook wiring: host-agent/push_trigger.php run as a real subprocess against
 * an isolated HOME, sessions database and the mock receiver tests/fixtures/webhook_receiver.php (127.0.0.1 only). Written
 * before the implementation, from the Contract only. Fixture: the simplest one the neighbouring push-trigger tests use,
 * headless Claude sessions made with inbox_make_session() (a status row, no process), listed through the real pipeline;
 * no VAPID keys are set, so Web Push is off for the whole file, and PARENT_NOTIFY_ENABLED=0. Intent notes per group:
 *  - the webhook pass runs without Web Push configured: a session that goes working -> idle across two ticks produces one
 *    delivery with the finished event and a valid signature (the first tick only seeds);
 *  - a set-but-invalid config logs `sessioneer-push-check: webhook disabled - <reason>` on every tick without printing the
 *    URL or the secret, sends nothing; an unconfigured webhook logs nothing about the webhook;
 *  - a tick under an invalid config, after a seeded state, empties webhook_seed, webhook_state and webhook_outbox; fixing
 *    the config to the SAME URL then reseeds silently, so a finish that happened meanwhile is not announced;
 *  - a tick whose tmux listing failed (stand-in `tmux` on PATH, as in test_push_trigger_alerts.php) does no detection: the
 *    finish that happened meanwhile is announced by the next healthy tick, exactly once.
 * Assumption where the Contract is silent: a headless session whose stored status is `working` lists as working and an
 * `idle` one as finished with no record line, so the finish key is the empty discriminator.
 */

require __DIR__ . '/lib/session_state.php';
require __DIR__ . '/lib/inbox.php';
require __DIR__ . '/lib/webhook_receiver.php';

$root = state_env('push-trigger-webhook');
putenv('CLAUDE_BIN=' . $root . '/no-such-claude');
putenv('HEADLESS_SYNC_SECONDS=0');
putenv('PARENT_NOTIFY_ENABLED=0');
putenv('PUSH_TIMER_UNIT_NAME=sessioneer-test-fake-push-timer-' . bin2hex(random_bytes(4)) . '.timer');

foreach (['SESSIONEER_DEBUG', 'PUSH_QUOTA_NOTIFICATIONS_ENABLED', 'SESSIONEER_WEBHOOK_URL', 'SESSIONEER_WEBHOOK_SECRET'] as $key) {
    putenv($key);
}

require_once dirname(__DIR__) . '/host-agent/lib/Sessions.php';

use HostAgent\Services\Config;

assert_true(str_starts_with(Config::sessions_sqlite_path(), sys_get_temp_dir() . '/sessioneer-test-state-push-trigger-webhook-'), 'everything runs on the isolated sessions database');

const WHT_SECRET = 'a-very-long-shared-secret-of-over-32-bytes!';
$receiver = wh_start_receiver($root);
$url = 'http://127.0.0.1:' . $receiver['port'] . '/hook';

/** One tick of the real timer script. @param array<string, string> $env @return array{exit:int, out:string} */
function wht_tick(array $env = []): array
{
    global $root;

    \HostAgent\Stores\SqliteDb::reset_connections_for_tests();
    $base = array_diff_key(getenv(), ['SESSIONEER_SELF' => 1, 'SESSIONEER_SESSION_NAME' => 1, 'CODEX_THREAD_ID' => 1]);
    $base['HOME'] = (string)getenv('HOME_ROOT');
    $base['VAPID_PUBLIC_KEY'] = '';
    $base['VAPID_PRIVATE_KEY'] = '';
    @unlink($root . '/cache/flow-quota.json');
    $process = proc_open(['php', dirname(__DIR__) . '/host-agent/push_trigger.php'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, null, $env + $base);
    fclose($pipes[0]);
    $out = (string)stream_get_contents($pipes[1]) . (string)stream_get_contents($pipes[2]);
    $exit = proc_close($process);
    \HostAgent\Stores\SqliteDb::reset_connections_for_tests();

    return ['exit' => $exit, 'out' => $out];
}

/** A stand-in `tmux`, as in test_push_trigger_alerts.php: mode ok lists nothing and answers; mode fail exits 1 with a crash message. */
function wht_fake_tmux(string $mode): string
{
    global $root;

    $dir = $root . '/fakebin';
    @mkdir($dir, 0700, true);
    file_put_contents($dir . '/mode', $mode);
    file_put_contents($dir . '/tmux', <<<'SH'
#!/bin/sh
dir=$(dirname "$0")
if [ "$(cat "$dir/mode")" = "fail" ]; then
  echo "server exited unexpectedly" >&2
  exit 1
fi
exit 0
SH);
    chmod($dir . '/tmux', 0700);

    return $dir . ':' . (string)getenv('PATH');
}

$env = ['SESSIONEER_WEBHOOK_URL' => $url, 'SESSIONEER_WEBHOOK_SECRET' => WHT_SECRET];

inbox_group('unconfigured: the tick logs nothing about the webhook and sends nothing', static function () use ($root): void {
    inbox_make_session($root, 'claude-headless-1700000301', 'ffffffff-1111-4111-8111-ffffffffff01', [['user', 'Go'], ['assistant', 'On it']], ['status' => 'working']);
    $tick = wht_tick();
    assert_equal(0, $tick['exit'], 'the tick exits 0' . ($tick['exit'] === 0 ? '' : ' - ' . $tick['out']));
    assert_true(!str_contains(strtolower($tick['out']), 'webhook'), 'nothing about the webhook is logged (output was ' . json_encode(substr($tick['out'], 0, 300)) . ')');
    assert_equal(0, count(wh_requests()), 'no request');
});

inbox_group('a set-but-invalid config logs the reason every tick, never the value, and sends nothing', static function () use ($url): void {
    $cases = [
        ['http://example.com/hook', WHT_SECRET, 'url must use https', 'example.com'],
        ['https://user:pw@example.com/hook', WHT_SECRET, 'invalid url', 'user:pw'],
        [$url, 'too-short-secret-value', 'secret too short', 'too-short-secret-value'],
    ];

    foreach ($cases as [$u, $secret, $reason, $private]) {
        foreach ([1, 2] as $n) {
            $tick = wht_tick(['SESSIONEER_WEBHOOK_URL' => $u, 'SESSIONEER_WEBHOOK_SECRET' => $secret]);
            assert_equal(0, $tick['exit'], "[{$reason}] tick {$n} exits 0");
            assert_true(str_contains($tick['out'], 'sessioneer-push-check: webhook disabled - ' . $reason), "[{$reason}] tick {$n} logs the disabled reason (output was " . json_encode(substr($tick['out'], 0, 300)) . ')');
            assert_true(!str_contains($tick['out'], $private), "[{$reason}] tick {$n} never prints the configured value");
        }
    }

    assert_equal(0, count(wh_requests()), 'nothing was sent');
});

inbox_group('with no Web Push configured: a session transition across two ticks makes one signed delivery', static function () use ($root, $env): void {
    $name = 'claude-headless-1700000302';
    inbox_make_session($root, $name, 'ffffffff-1111-4111-8111-ffffffffff02', [['user', 'Go'], ['assistant', 'On it']], ['status' => 'working']);
    $seed = wht_tick($env);
    assert_equal(0, $seed['exit'], 'the first tick exits 0' . ($seed['exit'] === 0 ? '' : ' - ' . $seed['out']));
    assert_true(!str_contains($seed['out'], 'webhook disabled'), 'a valid config logs no disabled line');
    assert_equal(0, count(wh_requests()), 'the first enabled tick only seeds: nothing is sent');
    inbox_make_session($root, $name, 'ffffffff-1111-4111-8111-ffffffffff02', [['user', 'Go'], ['assistant', 'Done']], ['status' => 'idle']);
    \HostAgent\Stores\SqliteDb::reset_connections_for_tests();
    $second = wht_tick($env);
    assert_equal(0, $second['exit'], 'the second tick exits 0');
    $requests = wh_requests();
    $mine = array_values(array_filter($requests, static fn (array $r): bool => (json_decode($r['body'], true)['session'] ?? '') === $name));
    assert_equal(1, count($mine), 'exactly one delivery for the session that finished');
    $r = $mine[0] ?? ['body' => '{}', 'headers' => [], 'method' => '', 'path' => ''];
    $p = json_decode($r['body'], true);
    assert_equal('finished', $p['event'] ?? null, 'event finished');
    assert_equal('ffffffff-1111-4111-8111-ffffffffff02', $p['conversation_id'] ?? null, 'with the conversation id');
    assert_equal('finished', $r['headers']['x-sessioneer-event'] ?? null, 'and the event header');
    assert_equal('sha256=' . hash_hmac('sha256', ($r['headers']['x-sessioneer-timestamp'] ?? '') . '.' . $r['body'], WHT_SECRET), $r['headers']['x-sessioneer-signature'] ?? null, 'the signature verifies');
    $third = wht_tick($env);
    assert_equal(0, $third['exit'], 'the third tick exits 0');
    assert_equal(count($requests), count(wh_requests()), 'the same state on the next tick sends nothing more');
});

inbox_group('a tick whose tmux listing failed does no detection; the next healthy tick announces the finish once', static function () use ($root, $env): void {
    $name = 'claude-headless-1700000303';
    $conversation = 'ffffffff-1111-4111-8111-ffffffffff03';
    inbox_make_session($root, $name, $conversation, [['user', 'Go'], ['assistant', 'On it']], ['status' => 'working']);
    $path = wht_fake_tmux('ok');
    $seed = wht_tick($env + ['PATH' => $path]);
    assert_equal(0, $seed['exit'], 'the healthy tick exits 0');
    inbox_make_session($root, $name, $conversation, [['user', 'Go'], ['assistant', 'Done']], ['status' => 'idle']);
    \HostAgent\Stores\SqliteDb::reset_connections_for_tests();
    $before = count(wh_requests());
    wht_fake_tmux('fail');
    $failed = wht_tick($env + ['PATH' => $path]);
    assert_equal(0, $failed['exit'], 'the failed-listing tick exits 0');
    assert_equal($before, count(wh_requests()), 'the failed tick sent nothing: no detection');
    wht_fake_tmux('ok');
    $healthy = wht_tick($env + ['PATH' => $path]);
    assert_equal(0, $healthy['exit'], 'the next healthy tick exits 0');
    $mine = array_filter(wh_requests(), static fn (array $r): bool => (json_decode($r['body'], true)['session'] ?? '') === $name);
    assert_equal(1, count($mine), 'the finish that happened during the failed tick is announced once, by the healthy one');
});

inbox_group('an invalid-config tick empties the seeded webhook tables; the same URL then reseeds silently', static function () use ($root, $env, $url): void {
    $name = 'claude-headless-1700000304';
    $conversation = 'ffffffff-1111-4111-8111-ffffffffff04';
    inbox_make_session($root, $name, $conversation, [['user', 'Go'], ['assistant', 'On it']], ['status' => 'working']);
    $seed = wht_tick($env);
    assert_equal(0, $seed['exit'], 'the seeding tick exits 0');
    $count = static function (string $table): int {
        \HostAgent\Stores\SqliteDb::reset_connections_for_tests();

        try {
            return (int)(new PDO('sqlite:' . Config::sessions_sqlite_path()))->query("SELECT COUNT(*) FROM {$table}")->fetchColumn();
        } catch (\Throwable) {
            return 0;
        }
    };
    assert_true($count('webhook_seed') === 1 && $count('webhook_state') >= 1, 'precondition: the webhook is seeded with state');
    $bad = wht_tick(['SESSIONEER_WEBHOOK_URL' => $url, 'SESSIONEER_WEBHOOK_SECRET' => 'too-short-secret-value']);
    assert_equal(0, $bad['exit'], 'the invalid-config tick exits 0');
    assert_true(str_contains($bad['out'], 'sessioneer-push-check: webhook disabled - secret too short'), 'it logs the disabled reason');
    assert_true(!str_contains($bad['out'], 'too-short-secret-value') && !str_contains($bad['out'], $url), 'and never the URL or the secret');
    assert_equal(0, $count('webhook_seed') + $count('webhook_state') + $count('webhook_outbox'), 'seed, state and outbox are empty');
    inbox_make_session($root, $name, $conversation, [['user', 'Go'], ['assistant', 'Done']], ['status' => 'idle']);
    \HostAgent\Stores\SqliteDb::reset_connections_for_tests();
    $before = count(wh_requests());
    $again = wht_tick($env);
    assert_equal(0, $again['exit'], 'the re-enabling tick exits 0');
    assert_equal($before, count(wh_requests()), 'the finish during the disabled period is not announced: the tick reseeds silently');
    $unconfigured = wht_tick();
    assert_equal(0, $unconfigured['exit'], 'an unconfigured tick exits 0');
    assert_equal(0, $count('webhook_seed') + $count('webhook_state'), 'an unconfigured tick empties the tables too');
});

test_exit();
