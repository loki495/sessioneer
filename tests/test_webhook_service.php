<?php

declare(strict_types=1);

/**
 * End-state webhook: HostAgent\Services\WebhookService against a mock receiver
 * (tests/fixtures/webhook_receiver.php, php -S on 127.0.0.1 only) and an isolated sessions database. Written before the
 * implementation, from the Contract only; the clock, the ledger lookup and the log are injected through $deps (merged
 * over WebhookService::live()), the transport is the real one. Intent notes per group:
 *  - config(): every reason string and each accept/refuse rule of the URL and the secret (secrets are never echoed in logs);
 *  - off when unconfigured: all-zero result, no request, no state rows;
 *  - detection: seed tick silent; working->finished fires one `finished`, the same state fires nothing, a second finish
 *    fires again, a changed final status line (record `at`) fires without passing through working; a newly listed
 *    finished session is stored silently, a newly listed blocked/errored one fires; unknown keeps the stored key;
 *  - event mapping: blocked_permission/blocked_question -> blocked, errored/quota -> errored (state keeps the finer name),
 *    a new prompt (request id) is a new key;
 *  - wire format: exact payload keys, no workdir/cwd/profile/model/title/tags, headers, HMAC signature and ::sign();
 *  - ledger: launcher/task_id from the injected `ledger` dep, null without a row;
 *  - status_line: scrubbed and capped at 300;
 *  - delivery: 2xx delivered; 500/429/transport error retried only when due (+30 s, +60 s), dropped after the 3rd failed
 *    attempt (3 requests in all); 400 dropped at once; a 302 is not followed; a slow receiver costs one send about 4 s;
 *  - $complete: false means no detection and no deletion but a due outbox row is still flushed; true deletes unlisted names;
 *  - URL change reseeds and empties the outbox, and so does a change of the secret alone (the stored fingerprint is
 *    hash_hmac('sha256', url, secret)); outbox cap 100 drops the oldest; at most 10 sends per tick;
 *  - account-wide quota: a `quota` row with quota_exhausted true and no last_turn_error fires nothing and keeps its stored
 *    key; a quota row with a last_turn_error still fires `errored`;
 *  - reset_if_seeded() (called by push_trigger.php while the config is not ok) empties webhook_seed, state and outbox, and
 *    re-enabling with the same URL and secret reseeds silently;
 *  - a down receiver costs one attempt per tick: the other due rows keep attempts 0;
 *  - an outbox row with an undecodable body is dropped with a `(bad body)` log line and never sent;
 *  - no `Expect: 100-continue` header on a body over 1 KiB; sign() and post() mark url/secret SensitiveParameter;
 *  - the log line never holds the URL, secret, body or signature.
 * Assumptions where the Contract is silent (each a question for the orchestrator):
 *  - the `ledger` dep returns a launch_ledger row shape: `task_id`, `launcher` (kind) and `launcher_id` (id) keys;
 *  - a tick queues and then flushes in the same call, oldest outbox row first; `retried` counts a failed attempt that
 *    stays queued, `dropped` a row removed for any reason (permanent failure, 3rd failed attempt, cap overflow);
 *  - a URL with an empty or missing secret reports `unconfigured`, a non-empty secret under 32 bytes `secret too short`;
 *    a non-http(s) scheme reports `invalid url` (the test accepts `url must use https` too); a secret with no URL is `unconfigured`;
 *  - the outbox cap is applied to queued rows after the tick's queueing (sent rows that failed count);
 *  - the launcher key without a ledger row is the object {"kind": null, "id": null};
 *  - a classified `working` event is never sent, only stored as the key `working`.
 */

require __DIR__ . '/lib/session_state.php';
require __DIR__ . '/lib/inbox.php';
require __DIR__ . '/lib/webhook_receiver.php';

$root = state_env('webhook-service');

use HostAgent\Services\Config;
use HostAgent\Services\WebhookService;

const WH_SECRET = 'a-very-long-shared-secret-of-over-32-bytes!';
$GLOBALS['wh_now'] = 1700000000;
$GLOBALS['wh_log'] = [];
$GLOBALS['wh_ledger_calls'] = [];
$GLOBALS['wh_ledger'] = null;

$receiver = wh_start_receiver($root);
$base = 'http://127.0.0.1:' . $receiver['port'];
putenv('SESSIONEER_WEBHOOK_URL=' . $base . '/hook');
putenv('SESSIONEER_WEBHOOK_SECRET=' . WH_SECRET);

function wh_deps(): array
{
    return [
        'clock' => static fn (): int => $GLOBALS['wh_now'],
        'ledger' => static function (string $agent, string $conversation): ?array {
            $GLOBALS['wh_ledger_calls'][] = [$agent, $conversation];

            return $GLOBALS['wh_ledger'];
        },
        'log' => static function (string $line): void {
            $GLOBALS['wh_log'][] = $line;
        },
    ];
}

/** @param list<array<string, mixed>> $rows @return array{queued:int, delivered:int, retried:int, dropped:int} */
function wh_tick(array $rows, bool $complete = true): array
{
    \HostAgent\Stores\SqliteDb::reset_connections_for_tests();

    return WebhookService::tick($rows, $complete, wh_deps());
}

function wh_pdo(): PDO
{
    return new PDO('sqlite:' . Config::sessions_sqlite_path());
}

function wh_count(string $table): int
{
    try {
        return (int)wh_pdo()->query("SELECT COUNT(*) FROM {$table}")->fetchColumn();
    } catch (\Throwable) {
        return 0;
    }
}

function wh_tables_exist(): bool
{
    $names = wh_pdo()->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name LIKE 'webhook_%'")->fetchAll(PDO::FETCH_COLUMN);

    return $names !== [];
}

function wh_reset(): void
{
    \HostAgent\Stores\SqliteDb::reset_connections_for_tests();
    $pdo = wh_pdo();

    foreach (['webhook_state', 'webhook_outbox', 'webhook_seed'] as $table) {
        try {
            $pdo->exec("DELETE FROM {$table}");
        } catch (\Throwable) {
        }
    }

    wh_respond([]);
    wh_clear_requests();
    $GLOBALS['wh_log'] = [];
    $GLOBALS['wh_now'] = 1700000000;
    $GLOBALS['wh_ledger'] = null;
    $GLOBALS['wh_ledger_calls'] = [];
    putenv('SESSIONEER_WEBHOOK_URL=' . $GLOBALS['wh_url']);
    putenv('SESSIONEER_WEBHOOK_SECRET=' . WH_SECRET);
}
$GLOBALS['wh_url'] = $base . '/hook';

function wh_uuid(string $name): string
{
    return substr(md5($name), 0, 8) . '-1111-4111-8111-' . substr(md5($name), 8, 12);
}

/** A dashboard row as the host `list` reply has it, in one of the classifiable shapes. @return array<string, mixed> */
function wh_row(string $name, string $kind, array $over = []): array
{
    $row = [
        'name' => $name, 'agent' => 'claude', 'agent_session_id' => wh_uuid($name), 'status' => 'idle', 'working' => false,
        'blocked_reason' => null, 'prompt_tool_name' => null, 'prompt_options' => [], 'prompt_request_id' => null,
        'last_turn_error' => null, 'quota_exhausted' => null,
        'workdir' => '/home/secret-user/project', 'cwd' => '/home/secret-user/project', 'profile' => 'work-profile-x',
        'model' => 'model-name-x', 'title' => 'secret-title-x', 'tags' => ['secret-tag-x'],
        'record' => ['state' => ['value' => 'Safe to archive this session.', 'at' => 1700000000]],
    ];

    switch ($kind) {
        case 'working':
            $row['status'] = 'working';
            $row['working'] = true;
            break;
        case 'blocked':
            $row['status'] = 'blocked';
            $row['blocked_reason'] = 'Allow Bash command?';
            $row['prompt_tool_name'] = 'Bash';
            $row['prompt_request_id'] = 'req-1';
            $row['prompt_options'] = [['number' => 1, 'label' => 'Yes'], ['number' => 2, 'label' => 'No']];
            break;
        case 'question':
            $row['status'] = 'blocked';
            $row['blocked_reason'] = 'Which database should I use?';
            $row['prompt_tool_name'] = 'AskUserQuestion';
            $row['prompt_request_id'] = 'req-q1';
            break;
        case 'errored':
            $row['last_turn_error'] = 'The build crashed unexpectedly';
            break;
        case 'quota':
            $row['quota_exhausted'] = true;
            $row['last_turn_error'] = 'You have hit your usage limit';
            break;
        case 'unknown':
            $row['status'] = 'starting';
            $row['working'] = null;
            break;
        case 'finished':
            break;
    }

    $merged = $over + $row;

    if (isset($over['record'])) {
        $merged['record'] = $over['record'];
    }

    return $merged;
}

function wh_finished_at(string $name, int $at): array
{
    return wh_row($name, 'finished', ['record' => ['state' => ['value' => 'Safe to archive this session.', 'at' => $at]]]);
}

/** @return array<string, mixed> the decoded JSON payload of request $i */
function wh_payload(int $i = 0): array
{
    return json_decode(wh_requests()[$i]['body'], true) ?? [];
}

inbox_group('config(): the reasons and the accept/refuse rules of the URL and the secret', static function (): void {
    $try = static function (?string $url, ?string $secret): array {
        putenv($url === null ? 'SESSIONEER_WEBHOOK_URL' : 'SESSIONEER_WEBHOOK_URL=' . $url);
        putenv($secret === null ? 'SESSIONEER_WEBHOOK_SECRET' : 'SESSIONEER_WEBHOOK_SECRET=' . $secret);

        return WebhookService::config();
    };

    $none = $try(null, null);
    assert_equal(false, $none['ok'], 'nothing set: not ok');
    assert_equal('unconfigured', $none['reason'] ?? null, 'nothing set: reason unconfigured');
    assert_equal(false, WebhookService::enabled(), 'nothing set: enabled() is false');
    assert_equal('unconfigured', $try(null, WH_SECRET)['reason'] ?? null, 'a secret without a URL is unconfigured');

    $good = $try('https://hooks.example.com/in?x=1', WH_SECRET);
    assert_equal(true, $good['ok'], 'https to any host is accepted');
    assert_equal('https://hooks.example.com/in?x=1', $good['url'] ?? null, 'and config() returns the url');
    assert_equal(WH_SECRET, $good['secret'] ?? null, 'and the secret');
    assert_equal(true, WebhookService::enabled(), 'enabled() is true for a valid config');

    foreach (['http://127.0.0.1:8080/x', 'http://localhost/x', 'http://[::1]:9/x', 'http://[::1]:8080/x'] as $url) {
        assert_equal(true, $try($url, WH_SECRET)['ok'], "plain http to loopback is accepted: {$url}");
    }

    foreach (['http://example.com/x', 'http://192.168.1.5/x', 'http://127.0.0.1.example.com/x'] as $url) {
        $r = $try($url, WH_SECRET);
        assert_equal(false, $r['ok'], "plain http to a non-loopback host is refused: {$url}");
        assert_equal('url must use https', $r['reason'] ?? null, "reason url must use https: {$url}");
    }

    foreach ([
        'userinfo' => 'https://user:pw@example.com/x', 'user only' => 'https://user@example.com/x',
        'fragment' => 'https://example.com/x#frag', 'space' => 'https://example.com/a b',
        'tab' => "https://example.com/a\tb", 'newline' => "https://example.com/a\nb", 'control char' => "https://example.com/a\x01b",
        'no host' => 'https:///path', 'double closing bracket' => 'http://[::1]]/', 'reversed brackets' => 'http://]localhost[/', 'garbage' => 'not a url', 'too long' => 'https://example.com/' . str_repeat('a', 2040),
    ] as $label => $url) {
        $r = $try($url, WH_SECRET);
        assert_equal(false, $r['ok'], "refused: {$label}");
        assert_equal('invalid url', $r['reason'] ?? null, "reason invalid url: {$label}");
    }

    $limit = 'https://example.com/' . str_repeat('a', 2048 - strlen('https://example.com/'));
    assert_equal(true, $try($limit, WH_SECRET)['ok'], 'a URL of exactly 2048 bytes is accepted');

    foreach (['ftp://example.com/x', 'file:///etc/passwd', 'javascript:alert(1)'] as $url) {
        $r = $try($url, WH_SECRET);
        assert_equal(false, $r['ok'], "a non-http scheme is refused: {$url}");
        assert_true(in_array($r['reason'] ?? null, ['invalid url', 'url must use https'], true), "with a URL reason: {$url}");
    }

    $short = $try('https://example.com/x', str_repeat('s', 31));
    assert_equal(false, $short['ok'], 'a 31 byte secret is refused');
    assert_equal('secret too short', $short['reason'] ?? null, 'reason secret too short');
    assert_equal(true, $try('https://example.com/x', str_repeat('s', 32))['ok'], 'a 32 byte secret is accepted');
    $noSecret = $try('https://example.com/x', null);
    assert_equal(false, $noSecret['ok'], 'a URL with no secret is not ok');
    assert_equal('unconfigured', $noSecret['reason'] ?? null, 'a URL with a missing secret is unconfigured');
    $emptySecret = $try('https://example.com/x', '');
    assert_equal(false, $emptySecret['ok'], 'a URL with an empty secret is not ok');
    assert_equal('unconfigured', $emptySecret['reason'] ?? null, 'a URL with an empty secret is unconfigured');
    assert_true(!str_contains(json_encode($short), str_repeat('s', 31)), 'a refusal never carries the secret value');
    putenv('SESSIONEER_WEBHOOK_URL=' . $GLOBALS['wh_url']);
    putenv('SESSIONEER_WEBHOOK_SECRET=' . WH_SECRET);
});

inbox_group('off when unconfigured: all-zero result, no request, nothing written', static function (): void {
    wh_reset();
    putenv('SESSIONEER_WEBHOOK_URL');
    putenv('SESSIONEER_WEBHOOK_SECRET');
    $zero = ['queued' => 0, 'delivered' => 0, 'retried' => 0, 'dropped' => 0];
    assert_equal($zero, wh_tick([wh_row('claude-headless-1', 'blocked')]), 'the result is all zeros');
    assert_equal($zero, wh_tick([wh_finished_at('claude-headless-1', 5)]), 'and again on a second tick');
    assert_equal(0, count(wh_requests()), 'no request reaches the receiver');
    assert_equal(0, wh_count('webhook_state') + wh_count('webhook_outbox') + wh_count('webhook_seed'), 'no state, outbox or seed row is written');
    putenv('SESSIONEER_WEBHOOK_URL=' . $GLOBALS['wh_url']);
    putenv('SESSIONEER_WEBHOOK_SECRET=' . WH_SECRET);
    putenv('SESSIONEER_WEBHOOK_SECRET=short');
    assert_equal($zero, wh_tick([wh_row('claude-headless-1', 'blocked')]), 'an invalid config is off too: all zeros');
    assert_equal(0, count(wh_requests()), 'and sends nothing');
    putenv('SESSIONEER_WEBHOOK_SECRET=' . WH_SECRET);
});

inbox_group('the seed tick sends nothing and stores the current state', static function (): void {
    wh_reset();
    $result = wh_tick([wh_row('claude-headless-1', 'working'), wh_row('claude-headless-2', 'blocked'), wh_row('claude-headless-3', 'errored'), wh_finished_at('claude-headless-4', 5)]);
    assert_equal(['queued' => 0, 'delivered' => 0, 'retried' => 0, 'dropped' => 0], $result, 'the first enabled tick queues nothing, even for blocked and errored sessions');
    assert_equal(0, count(wh_requests()), 'and sends nothing');
    assert_true(wh_count('webhook_state') >= 4, 'but a state row per listed session is stored');
    $again = wh_tick([wh_row('claude-headless-1', 'working'), wh_row('claude-headless-2', 'blocked'), wh_row('claude-headless-3', 'errored'), wh_finished_at('claude-headless-4', 5)]);
    assert_equal(0, $again['queued'], 'the same sessions on the next tick fire nothing: seeded');
});

inbox_group('transitions: working to finished fires once; repeats fire nothing; a second finish fires again', static function (): void {
    wh_reset();
    wh_tick([wh_row('claude-headless-1', 'working')]);
    $GLOBALS['wh_now'] += 10;
    $fire = wh_tick([wh_finished_at('claude-headless-1', 1700000005)]);
    assert_equal(['queued' => 1, 'delivered' => 1, 'retried' => 0, 'dropped' => 0], $fire, 'working -> finished: one queued, one delivered');
    assert_equal(1, count(wh_requests()), 'exactly one request reaches the receiver');
    assert_equal('finished', wh_payload(0)['event'] ?? null, 'event finished');
    assert_equal('finished', wh_payload(0)['state'] ?? null, 'state finished');
    $same = wh_tick([wh_finished_at('claude-headless-1', 1700000005)]);
    assert_equal(0, $same['queued'], 'the same finished state on the next tick fires nothing');
    assert_equal(1, count(wh_requests()), 'still one request');
    wh_tick([wh_row('claude-headless-1', 'working')]);
    assert_equal(1, count(wh_requests()), 'finished -> working fires nothing (working is never sent)');
    $again = wh_tick([wh_finished_at('claude-headless-1', 1700000050)]);
    assert_equal(1, $again['queued'], 'finished -> working -> finished fires again');
    assert_equal(2, count(wh_requests()), 'two requests in all');
});

inbox_group('a changed final status line fires again without passing through working', static function (): void {
    wh_reset();
    wh_tick([wh_finished_at('claude-headless-1', 1700000005)]);
    assert_equal(0, count(wh_requests()), 'the seeded finished session sends nothing');
    $changed = wh_tick([wh_finished_at('claude-headless-1', 1700000900)]);
    assert_equal(1, $changed['queued'], 'the record state `at` changed: one finished event');
    assert_equal(1, count(wh_requests()), 'and it was delivered');
    $unchanged = wh_tick([wh_finished_at('claude-headless-1', 1700000900)]);
    assert_equal(0, $unchanged['queued'], 'the same `at` again: nothing');
});

inbox_group('newly listed sessions: finished is stored silently, blocked and errored fire', static function (): void {
    wh_reset();
    wh_tick([wh_row('claude-headless-1', 'working')]);
    $a = wh_tick([wh_row('claude-headless-1', 'working'), wh_finished_at('claude-headless-2', 5)]);
    assert_equal(0, $a['queued'], 'a newly listed finished session fires nothing');
    $stored = wh_count('webhook_state');
    assert_equal(2, $stored, 'but it is stored');
    $b = wh_tick([wh_row('claude-headless-1', 'working'), wh_finished_at('claude-headless-2', 5), wh_row('claude-headless-3', 'blocked')]);
    assert_equal(1, $b['queued'], 'a newly listed blocked session fires');
    assert_equal('blocked', wh_payload(0)['event'] ?? null, 'as blocked');
    $c = wh_tick([wh_row('claude-headless-1', 'working'), wh_finished_at('claude-headless-2', 5), wh_row('claude-headless-3', 'blocked'), wh_row('claude-headless-4', 'errored')]);
    assert_equal(1, $c['queued'], 'a newly listed errored session fires');
    assert_equal('errored', wh_payload(1)['event'] ?? null, 'as errored');
    $d = wh_tick([wh_row('claude-headless-1', 'working'), wh_finished_at('claude-headless-2', 5), wh_row('claude-headless-3', 'blocked'), wh_row('claude-headless-4', 'errored')]);
    assert_equal(0, $d['queued'], 'neither repeats on the next tick');
    $w = wh_tick([wh_row('claude-headless-1', 'working'), wh_row('claude-headless-5', 'working')]);
    assert_equal(0, $w['queued'], 'a newly listed working session fires nothing');
});

inbox_group('unknown keeps the stored key', static function (): void {
    wh_reset();
    wh_tick([wh_finished_at('claude-headless-1', 5)]);
    wh_tick([wh_row('claude-headless-1', 'unknown')]);
    $after = wh_tick([wh_finished_at('claude-headless-1', 5)]);
    assert_equal(0, $after['queued'], 'finished -> unknown -> the same finished: nothing fires (the key was kept)');
    assert_equal(0, count(wh_requests()), 'no request at all');
});

inbox_group('event mapping: blocked_permission, blocked_question, errored, quota', static function (): void {
    wh_reset();
    wh_tick([wh_row('claude-headless-1', 'working'), wh_row('claude-headless-2', 'working'), wh_row('claude-headless-3', 'working'), wh_row('claude-headless-4', 'working'), wh_row('claude-headless-5', 'working')]);
    wh_tick([
        wh_row('claude-headless-1', 'blocked'), wh_row('claude-headless-2', 'question'), wh_row('claude-headless-3', 'errored'),
        wh_row('claude-headless-4', 'quota'), wh_finished_at('claude-headless-5', 7),
    ]);
    $by = [];

    foreach (wh_requests() as $i => $r) {
        $by[wh_payload($i)['session']] = [wh_payload($i)['event'], wh_payload($i)['state']];
    }

    assert_equal(['blocked', 'blocked_permission'], $by['claude-headless-1'] ?? null, 'a permission prompt: event blocked, state blocked_permission');
    assert_equal(['blocked', 'blocked_question'], $by['claude-headless-2'] ?? null, 'an AskUserQuestion prompt: event blocked, state blocked_question');
    assert_equal(['errored', 'errored'], $by['claude-headless-3'] ?? null, 'an error: event errored, state errored');
    assert_equal(['errored', 'quota'], $by['claude-headless-4'] ?? null, 'quota exhausted: event errored, state quota');
    assert_equal(['finished', 'finished'], $by['claude-headless-5'] ?? null, 'finished: event finished, state finished');
    assert_equal(5, count(wh_requests()), 'five requests in all');
});

inbox_group('keys: a new prompt, a new error and a changed waiting line fire again, the same one does not', static function (): void {
    wh_reset();
    wh_tick([wh_row('claude-headless-1', 'blocked'), wh_row('claude-headless-2', 'errored', ['last_turn_error' => 'boom one'])]);
    wh_tick([wh_row('claude-headless-1', 'blocked'), wh_row('claude-headless-2', 'errored', ['last_turn_error' => 'boom one'])]);
    assert_equal(0, count(wh_requests()), 'seeded and unchanged: nothing');
    $newPrompt = wh_tick([wh_row('claude-headless-1', 'blocked', ['prompt_request_id' => 'req-2']), wh_row('claude-headless-2', 'errored', ['last_turn_error' => 'boom one'])]);
    assert_equal(1, $newPrompt['queued'], 'a different prompt request id fires again');
    $newError = wh_tick([wh_row('claude-headless-1', 'blocked', ['prompt_request_id' => 'req-2']), wh_row('claude-headless-2', 'errored', ['last_turn_error' => 'boom two'])]);
    assert_equal(1, $newError['queued'], 'a different error text fires again');
    $same = wh_tick([wh_row('claude-headless-1', 'blocked', ['prompt_request_id' => 'req-2']), wh_row('claude-headless-2', 'errored', ['last_turn_error' => 'boom two'])]);
    assert_equal(0, $same['queued'], 'the same prompt and error fire nothing');
    $noId = static fn (string $reason): array => wh_row('claude-headless-3', 'blocked', ['prompt_request_id' => null, 'blocked_reason' => $reason]);
    wh_tick([$noId('Allow A?')]);
    assert_equal(0, wh_tick([$noId('Allow A?')])['queued'], 'a prompt with no request id: the same one fires nothing');
    assert_equal(1, wh_tick([$noId('Allow B?')])['queued'], 'and a different one fires');

    $waiting = static fn (int $at): array => wh_row('claude-headless-4', 'finished', ['record' => ['state' => ['value' => 'Waiting on Andres: pick a name', 'at' => $at]]]);
    wh_tick([$waiting(100)]);
    $before = count(wh_requests());
    assert_equal(0, wh_tick([$waiting(100)])['queued'], 'a status-line wait: unchanged fires nothing');
    assert_equal(1, wh_tick([$waiting(200)])['queued'], 'a new `at` fires again');
    $last = count(wh_requests()) - 1;
    assert_equal($before, $last, 'it was delivered (one more request)');
    assert_equal('blocked', wh_payload($last)['event'] ?? null, 'as blocked');
    assert_equal('blocked_question', wh_payload($last)['state'] ?? null, 'with state blocked_question');
    assert_equal('Waiting on Andres: pick a name', wh_payload($last)['status_line'] ?? null, 'and the status line is the record state value');
});

inbox_group('the wire format: payload keys, headers, signature', static function (): void {
    wh_reset();
    $GLOBALS['wh_ledger'] = null;
    wh_tick([wh_row('claude-headless-1', 'working')]);
    $GLOBALS['wh_now'] = 1700000123;
    wh_tick([wh_finished_at('claude-headless-1', 1700000100)]);
    $requests = wh_requests();
    assert_equal(1, count($requests), 'one request');
    $r = $requests[0];
    $p = json_decode($r['body'], true);
    $keys = array_keys($p);
    sort($keys);
    $expected = ['agent', 'conversation_id', 'delivery_id', 'event', 'launcher', 'occurred_at', 'session', 'state', 'status_line', 'task_id', 'version'];
    assert_equal($expected, $keys, 'the payload has exactly the contract keys');
    assert_equal(1, $p['version'] ?? null, 'version is the integer 1');
    assert_true(preg_match('/^[0-9a-f]{32}$/', (string)($p['delivery_id'] ?? '')) === 1, 'delivery_id is 32 hex characters');
    assert_equal(1700000123, $p['occurred_at'] ?? null, 'occurred_at is the injected clock');
    assert_equal('claude-headless-1', $p['session'] ?? null, 'session is the row name');
    assert_equal('claude', $p['agent'] ?? null, 'agent');
    assert_equal(wh_uuid('claude-headless-1'), $p['conversation_id'] ?? null, 'conversation_id is the agent session id');
    assert_true(array_key_exists('task_id', $p) && $p['task_id'] === null, 'task_id is null without a ledger row');
    assert_equal(['kind' => null, 'id' => null], $p['launcher'] ?? 'missing', 'launcher is {kind: null, id: null} without a ledger row');
    assert_equal('Safe to archive this session.', $p['status_line'] ?? null, 'finished: the status line is the record state value');

    foreach (['/home/secret-user', 'work-profile-x', 'model-name-x', 'secret-title-x', 'secret-tag-x', '"workdir"', '"cwd"', '"profile"', '"model"', '"title"', '"tags"'] as $leak) {
        assert_true(!str_contains($r['body'], $leak), "the body does not carry {$leak}");
    }

    $h = $r['headers'];
    assert_equal('POST', $r['method'], 'POST');
    assert_equal('/hook', $r['path'], 'to the configured path');
    assert_equal('application/json', $h['content-type'] ?? null, 'Content-Type application/json');
    assert_equal('Sessioneer-Webhook/1', $h['user-agent'] ?? null, 'User-Agent Sessioneer-Webhook/1');
    assert_equal('finished', $h['x-sessioneer-event'] ?? null, 'X-Sessioneer-Event');
    assert_equal($p['delivery_id'] ?? 'x', $h['x-sessioneer-delivery'] ?? null, 'X-Sessioneer-Delivery equals the payload delivery_id');
    assert_equal('1700000123', $h['x-sessioneer-timestamp'] ?? null, 'X-Sessioneer-Timestamp is the clock value');
    $mac = 'sha256=' . hash_hmac('sha256', '1700000123.' . $r['body'], WH_SECRET);
    assert_equal($mac, $h['x-sessioneer-signature'] ?? null, 'the signature is sha256= HMAC over "<timestamp>.<raw body>" with the secret');
    assert_equal($mac, WebhookService::sign(WH_SECRET, 1700000123, $r['body']), 'WebhookService::sign gives the same value');
    assert_true(WebhookService::sign(WH_SECRET, 1700000124, $r['body']) !== $mac, 'sign depends on the timestamp');
    assert_true(WebhookService::sign('another-secret-of-more-than-32-bytes!!', 1700000123, $r['body']) !== $mac, 'and on the secret');
    assert_true(in_array(['claude', wh_uuid('claude-headless-1')], $GLOBALS['wh_ledger_calls'], true), 'the ledger dep is asked with (agent, conversation id)');
});

inbox_group('ledger: launcher and task_id come from the injected ledger dep', static function (): void {
    wh_reset();
    $GLOBALS['wh_ledger'] = ['task_id' => 4242, 'launcher' => 'mcp', 'launcher_id' => 'client-9', 'workdir' => '/home/secret-user/x'];
    wh_tick([wh_row('claude-headless-1', 'working')]);
    wh_tick([wh_finished_at('claude-headless-1', 9)]);
    $p = wh_payload(0);
    assert_equal(4242, $p['task_id'] ?? 'missing', 'task_id from the row');
    assert_equal(['kind' => 'mcp', 'id' => 'client-9'], $p['launcher'] ?? 'missing', 'launcher is {kind, id}');
    assert_true(!str_contains(wh_requests()[0]['body'], '/home/secret-user'), 'no other ledger field leaks');
});

inbox_group('status_line is scrubbed and capped at 300 characters', static function (): void {
    wh_reset();
    wh_tick([wh_row('claude-headless-1', 'working'), wh_row('claude-headless-2', 'working'), wh_row('claude-headless-3', 'working'), wh_row('claude-headless-4', 'working')]);
    $dirty = 'Allow rm /home/andres/secret/file.txt with token=abcdef123456 mail me@example.com or ABCDEFGHIJKLMNOPQRSTUVWXYZ0123 please';
    wh_tick([
        wh_row('claude-headless-1', 'blocked', ['blocked_reason' => $dirty]),
        wh_row('claude-headless-2', 'errored', ['last_turn_error' => str_repeat('failure word ', 100)]),
        wh_row('claude-headless-3', 'finished', ['record' => ['state' => ['value' => '', 'at' => 4]]]),
        wh_row('claude-headless-4', 'finished', ['record' => []]),
    ]);
    $by = [];

    foreach (wh_requests() as $i => $r) {
        $by[wh_payload($i)['session']] = wh_payload($i);
    }

    $line = (string)($by['claude-headless-1']['status_line'] ?? '');

    foreach (['/home/andres', 'file.txt', 'abcdef123456', 'me@example.com', 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123'] as $secret) {
        assert_true(!str_contains($line, $secret), "scrubbed: {$secret} is gone from '{$line}'");
    }

    assert_true(str_contains($line, 'Allow'), 'the harmless words stay');
    $long = (string)($by['claude-headless-2']['status_line'] ?? '');
    assert_true($long !== '' && mb_strlen($long) <= 300, 'an error text of 1300 characters is capped at 300 (got ' . mb_strlen($long) . ')');
    assert_equal(4, count($by), 'all four sessions fired');
    assert_true(array_key_exists('status_line', $by['claude-headless-3'] ?? []) && $by['claude-headless-3']['status_line'] === null, 'an empty record state value gives a null status_line');
    assert_true(array_key_exists('status_line', $by['claude-headless-4'] ?? []) && $by['claude-headless-4']['status_line'] === null, 'a missing record state gives a null status_line');
});

inbox_group('an empty status line becomes null', static function (): void {
    wh_reset();
    wh_tick([wh_row('claude-headless-1', 'working')]);
    wh_tick([wh_row('claude-headless-1', 'finished', ['record' => ['state' => ['value' => '', 'at' => 4]]])]);
    assert_equal(1, count(wh_requests()), 'a finished session with an empty status line still fires');
    $payload = wh_payload(0);
    assert_true(array_key_exists('status_line', $payload) && $payload['status_line'] === null, 'status_line is null, not an empty string');
});

inbox_group('500 is retried only when due (30 s then 60 s) and dropped after the 3rd failed attempt', static function (): void {
    wh_reset();
    wh_tick([wh_row('claude-headless-1', 'working')]);
    wh_respond(['status' => 500]);
    $first = wh_tick([wh_finished_at('claude-headless-1', 9)]);
    assert_equal(['queued' => 1, 'delivered' => 0, 'retried' => 1, 'dropped' => 0], $first, 'first attempt fails: retried 1');
    assert_equal(1, count(wh_requests()), 'one request so far');
    $GLOBALS['wh_now'] += 29;
    $early = wh_tick([wh_finished_at('claude-headless-1', 9)]);
    assert_equal(['queued' => 0, 'delivered' => 0, 'retried' => 0, 'dropped' => 0], $early, '29 s later it is not due: nothing happens');
    assert_equal(1, count(wh_requests()), 'no second request yet');
    $GLOBALS['wh_now'] += 1;
    $second = wh_tick([wh_finished_at('claude-headless-1', 9)]);
    assert_equal(1, $second['retried'], 'at +30 s the second attempt runs and fails again');
    assert_equal(2, count(wh_requests()), 'two requests');
    $GLOBALS['wh_now'] += 59;
    wh_tick([wh_finished_at('claude-headless-1', 9)]);
    assert_equal(2, count(wh_requests()), '59 s after the second attempt it is still not due');
    $GLOBALS['wh_now'] += 1;
    $third = wh_tick([wh_finished_at('claude-headless-1', 9)]);
    assert_equal(1, $third['dropped'], 'at +60 s the third attempt fails and the row is dropped');
    assert_equal(0, $third['retried'], 'not retried again');
    assert_equal(3, count(wh_requests()), 'exactly 3 requests reached the receiver');
    assert_equal(0, wh_count('webhook_outbox'), 'the outbox is empty');
    $GLOBALS['wh_now'] += 1000;
    wh_tick([wh_finished_at('claude-headless-1', 9)]);
    assert_equal(3, count(wh_requests()), 'and no more arrive later');
    $ids = array_map(static fn (array $r): string => $r['headers']['x-sessioneer-delivery'] ?? '', wh_requests());
    assert_equal(1, count(array_unique($ids)), 'the retries carry the same delivery id');
});

inbox_group('a retry that succeeds is delivered', static function (): void {
    wh_reset();
    wh_tick([wh_row('claude-headless-1', 'working')]);
    wh_respond(['status' => 503]);
    wh_tick([wh_finished_at('claude-headless-1', 9)]);
    wh_respond(['status' => 204]);
    $GLOBALS['wh_now'] += 30;
    $retry = wh_tick([wh_finished_at('claude-headless-1', 9)]);
    assert_equal(['queued' => 0, 'delivered' => 1, 'retried' => 0, 'dropped' => 0], $retry, 'the due retry is delivered on a 2xx');
    assert_equal(0, wh_count('webhook_outbox'), 'and the outbox is empty');
});

inbox_group('429 is retried; 400 is dropped after one request', static function (): void {
    wh_reset();
    wh_tick([wh_row('claude-headless-1', 'working')]);
    wh_respond(['status' => 429]);
    $r = wh_tick([wh_finished_at('claude-headless-1', 9)]);
    assert_equal(1, $r['retried'], '429: retried');
    assert_equal(0, $r['dropped'], 'not dropped');
    wh_respond(['status' => 408]);
    $GLOBALS['wh_now'] += 30;
    assert_equal(1, wh_tick([])['retried'], '408: also retried');
    wh_reset();
    wh_tick([wh_row('claude-headless-2', 'working')]);
    wh_respond(['status' => 400]);
    $d = wh_tick([wh_finished_at('claude-headless-2', 9)]);
    assert_equal(['queued' => 1, 'delivered' => 0, 'retried' => 0, 'dropped' => 1], $d, '400: dropped at once');
    $GLOBALS['wh_now'] += 1000;
    wh_tick([wh_finished_at('claude-headless-2', 9)]);
    assert_equal(1, count(wh_requests()), 'and never sent again');
    assert_equal(0, wh_count('webhook_outbox'), 'outbox empty');
});

inbox_group('a redirect is not followed and is dropped', static function (): void {
    wh_reset();
    wh_tick([wh_row('claude-headless-1', 'working')]);
    wh_respond(['status' => 302, 'location' => '/second']);
    $r = wh_tick([wh_finished_at('claude-headless-1', 9)]);
    assert_equal(1, $r['dropped'], 'a 3xx is dropped');
    assert_equal(0, $r['retried'], 'and not retried');
    $paths = array_column(wh_requests(), 'path');
    assert_equal(['/hook'], $paths, 'only the configured path was hit: the redirect target never logged');
});

inbox_group('$complete=false does no detection and no deletion but still flushes a due outbox row', static function (): void {
    wh_reset();
    wh_tick([wh_finished_at('claude-headless-1', 5), wh_row('claude-headless-2', 'working')]);
    $count = wh_count('webhook_state');
    $r = wh_tick([wh_row('claude-headless-1', 'working')], false);
    assert_equal(['queued' => 0, 'delivered' => 0, 'retried' => 0, 'dropped' => 0], $r, 'an incomplete tick queues nothing');
    wh_tick([], false);
    assert_equal($count, wh_count('webhook_state'), 'and deletes no stored state, even for unlisted sessions');
    $ok = wh_tick([wh_finished_at('claude-headless-1', 5), wh_row('claude-headless-2', 'working')]);
    assert_equal(0, $ok['queued'], 'the stored key was not changed by the incomplete tick: the same finished state fires nothing');

    wh_respond(['status' => 500]);
    wh_tick([wh_row('claude-headless-2', 'blocked')]);
    assert_equal(1, wh_count('webhook_outbox'), 'a failed row waits in the outbox');
    wh_respond([]);
    $before = count(wh_requests());
    $GLOBALS['wh_now'] += 10;
    assert_equal(0, wh_tick([], false)['delivered'], 'an incomplete tick does not flush a row that is not due');
    $GLOBALS['wh_now'] += 20;
    $flush = wh_tick([], false);
    assert_equal(1, $flush['delivered'], 'an incomplete tick flushes a due row');
    assert_equal($before + 1, count(wh_requests()), 'one more request');
});

inbox_group('$complete=true deletes the stored state of sessions no longer listed', static function (): void {
    wh_reset();
    wh_tick([wh_row('claude-headless-1', 'working'), wh_row('claude-headless-2', 'working')]);
    assert_equal(2, wh_count('webhook_state'), 'two stored');
    wh_tick([wh_row('claude-headless-1', 'working')]);
    assert_equal(1, wh_count('webhook_state'), 'a complete tick without session 2 deletes its state');
    $back = wh_tick([wh_row('claude-headless-1', 'working'), wh_finished_at('claude-headless-2', 5)]);
    assert_equal(0, $back['queued'], 'session 2 listed again as finished is a new session: stored silently');
});

inbox_group('changing the URL reseeds and empties the outbox', static function () use ($base): void {
    wh_reset();
    wh_tick([wh_row('claude-headless-1', 'working'), wh_row('claude-headless-2', 'working')]);
    wh_respond(['status' => 500]);
    wh_tick([wh_finished_at('claude-headless-1', 9), wh_row('claude-headless-2', 'working')]);
    assert_equal(1, wh_count('webhook_outbox'), 'a failed row waits');
    wh_respond([]);
    wh_clear_requests();
    putenv('SESSIONEER_WEBHOOK_URL=' . $base . '/other-hook');
    $GLOBALS['wh_now'] += 100;
    $r = wh_tick([wh_finished_at('claude-headless-1', 9), wh_finished_at('claude-headless-2', 9)]);
    assert_equal(['queued' => 0, 'delivered' => 0, 'retried' => 0, 'dropped' => 0], $r, 'the first tick under the new URL only seeds');
    assert_equal(0, count(wh_requests()), 'nothing is sent, not even the old outbox row');
    assert_equal(0, wh_count('webhook_outbox'), 'the outbox is empty');
    wh_tick([wh_row('claude-headless-1', 'working'), wh_finished_at('claude-headless-2', 9)]);
    $f = wh_tick([wh_finished_at('claude-headless-1', 11), wh_finished_at('claude-headless-2', 9)]);
    assert_equal(1, $f['delivered'], 'a later transition goes to the new URL');
    assert_equal('/other-hook', wh_requests()[0]['path'] ?? null, 'at the new path');
    putenv('SESSIONEER_WEBHOOK_URL=' . $GLOBALS['wh_url']);
});

inbox_group('at most 10 sends per tick', static function (): void {
    wh_reset();
    $names = [];

    for ($i = 1; $i <= 25; $i++) {
        $names[] = 'claude-headless-' . $i;
    }

    wh_tick([wh_row('claude-headless-0', 'working')]);
    $rows = array_map(static fn (string $n): array => wh_row($n, 'blocked'), $names);
    $r = wh_tick($rows);
    assert_equal(25, $r['queued'], 'all 25 newly listed blocked sessions are queued');
    assert_equal(10, $r['delivered'], 'but at most 10 are sent in one tick');
    assert_equal(10, count(wh_requests()), 'ten requests');
    assert_equal(15, wh_count('webhook_outbox'), 'the rest wait');
    $second = wh_tick($rows);
    assert_equal(10, $second['delivered'], 'the next tick sends the next ten');
});

inbox_group('outbox cap 100 drops the oldest', static function (): void {
    wh_reset();
    wh_tick([wh_row('claude-headless-0', 'working')]);
    wh_respond(['status' => 500]);
    $rows = [];

    for ($i = 1; $i <= 120; $i++) {
        $rows[] = wh_row(sprintf('claude-headless-%03d', $i), 'blocked');
    }

    $r = wh_tick($rows);
    assert_equal(120, $r['queued'], '120 queued');
    assert_true($r['dropped'] >= 20, 'at least 20 dropped by the cap (got ' . $r['dropped'] . ')');
    assert_true(wh_count('webhook_outbox') <= 100, 'the outbox holds at most 100 rows');
    wh_respond([]);
    wh_clear_requests();

    for ($i = 0; $i < 14; $i++) {
        $GLOBALS['wh_now'] += 100;
        wh_tick($rows);
    }

    $sessions = array_unique(array_map(static fn (int $i): string => wh_payload($i)['session'], array_keys(wh_requests())));
    sort($sessions);
    assert_equal(100, count($sessions), 'exactly 100 distinct sessions are delivered later');
    assert_true(!in_array('claude-headless-001', $sessions, true) && !in_array('claude-headless-020', $sessions, true), 'the 20 oldest (001 to 020) were dropped');
    assert_true(in_array('claude-headless-120', $sessions, true), 'the newest survived');
});

inbox_group('a slow receiver: one send returns within the total timeout and counts as a retry', static function (): void {
    wh_reset();
    wh_tick([wh_row('claude-headless-1', 'working')]);
    wh_respond(['status' => 200, 'sleep' => 9]);
    $start = microtime(true);
    $r = wh_tick([wh_finished_at('claude-headless-1', 9)]);
    $took = microtime(true) - $start;
    assert_true($took < 6.0, sprintf('the tick returns within the 4 s total timeout plus slack (took %.1f s)', $took));
    assert_true($took >= 3.0, sprintf('and does wait for the timeout (took %.1f s)', $took));
    assert_equal(['queued' => 1, 'delivered' => 0, 'retried' => 1, 'dropped' => 0], $r, 'the timeout is a failed attempt kept for retry');
    wh_respond([]);
});

inbox_group('a refused connection is retried too', static function () use ($base): void {
    wh_reset();
    wh_tick([wh_row('claude-headless-1', 'working')]);
    putenv('SESSIONEER_WEBHOOK_URL=http://127.0.0.1:1/hook');
    $seed = wh_tick([wh_row('claude-headless-1', 'working')]);
    assert_equal(0, $seed['queued'], 'the new URL seeds');
    $r = wh_tick([wh_finished_at('claude-headless-1', 9)]);
    assert_equal(1, $r['retried'], 'a transport error is retried');
    assert_equal(0, $r['dropped'], 'not dropped yet');
    putenv('SESSIONEER_WEBHOOK_URL=' . $GLOBALS['wh_url']);
});

inbox_group('the log never holds the URL, secret, body or signature', static function (): void {
    wh_reset();
    wh_tick([wh_row('claude-headless-1', 'working'), wh_row('claude-headless-2', 'working')]);
    wh_respond(['status' => 500]);
    wh_tick([wh_finished_at('claude-headless-1', 9), wh_row('claude-headless-2', 'blocked')]);
    $GLOBALS['wh_now'] += 30;
    wh_tick([], false);
    wh_respond(['status' => 400]);
    $GLOBALS['wh_now'] += 100;
    wh_tick([], false);
    $all = implode("\n", $GLOBALS['wh_log']);
    $request = wh_requests()[0];
    assert_true($GLOBALS['wh_log'] !== [], 'the failures were logged');
    assert_true(!str_contains($all, $GLOBALS['wh_url']) && !str_contains($all, '127.0.0.1'), 'no URL or host in the log');
    assert_true(!str_contains($all, WH_SECRET), 'no secret in the log');
    assert_true(!str_contains($all, $request['body']) && !str_contains($all, 'Safe to archive'), 'no body in the log');
    assert_true(!str_contains($all, (string)$request['headers']['x-sessioneer-signature']) && !str_contains($all, 'sha256='), 'no signature in the log');
});

inbox_group('account-wide quota with no error text fires nothing and keeps the stored key', static function (): void {
    wh_reset();
    wh_tick([wh_finished_at('claude-headless-1', 5)]);
    $quota = wh_tick([wh_row('claude-headless-1', 'quota', ['last_turn_error' => null])]);
    assert_equal(0, $quota['queued'], 'finished -> quota with no error text fires nothing');
    $back = wh_tick([wh_finished_at('claude-headless-1', 5)]);
    assert_equal(0, $back['queued'], 'and back to the same finished state fires nothing (the key was kept)');
    assert_equal(0, count(wh_requests()), 'no request at all');
    wh_tick([wh_row('claude-headless-2', 'working')]);
    $withError = wh_tick([wh_row('claude-headless-2', 'quota', ['last_turn_error' => 'You have hit your usage limit'])]);
    assert_equal(1, $withError['queued'], 'a quota row WITH an error text still fires');
    assert_equal('errored', wh_payload(0)['event'] ?? null, 'as errored');
});

inbox_group('reset_if_seeded() empties the webhook tables; the same URL then reseeds silently', static function (): void {
    foreach (['invalid' => 'short', 'unconfigured' => null] as $label => $secret) {
        wh_reset();
        wh_tick([wh_row('claude-headless-1', 'working')]);
        wh_respond(['status' => 500]);
        wh_tick([wh_finished_at('claude-headless-1', 9)]);
        assert_true(wh_count('webhook_seed') === 1 && wh_count('webhook_state') >= 1 && wh_count('webhook_outbox') === 1, "[{$label}] precondition: seeded, with state and a queued row");
        putenv($secret === null ? 'SESSIONEER_WEBHOOK_SECRET' : 'SESSIONEER_WEBHOOK_SECRET=' . $secret);

        if ($secret === null) {
            putenv('SESSIONEER_WEBHOOK_URL');
        }

        assert_equal(false, WebhookService::config()['ok'], "[{$label}] the config is not ok");
        \HostAgent\Stores\SqliteDb::reset_connections_for_tests();
        WebhookService::reset_if_seeded();
        assert_equal(0, wh_count('webhook_seed') + wh_count('webhook_state') + wh_count('webhook_outbox'), "[{$label}] seed, state and outbox are empty");
        putenv('SESSIONEER_WEBHOOK_URL=' . $GLOBALS['wh_url']);
        putenv('SESSIONEER_WEBHOOK_SECRET=' . WH_SECRET);
        wh_respond([]);
        wh_clear_requests();
        $again = wh_tick([wh_finished_at('claude-headless-1', 11), wh_row('claude-headless-2', 'blocked')]);
        assert_equal(['queued' => 0, 'delivered' => 0, 'retried' => 0, 'dropped' => 0], $again, "[{$label}] re-enabling with the same URL reseeds: no events");
        assert_equal(0, count(wh_requests()), "[{$label}] nothing was sent");
    }

    wh_reset();
    WebhookService::reset_if_seeded();
    assert_equal(0, wh_count('webhook_seed'), 'with nothing seeded it is a no-op');
});

inbox_group('changing only the secret reseeds silently; the fingerprint is an HMAC of the URL', static function (): void {
    wh_reset();
    wh_tick([wh_row('claude-headless-1', 'working')]);
    $fingerprint = (string)wh_pdo()->query('SELECT fingerprint FROM webhook_seed WHERE id = 1')->fetchColumn();
    assert_equal(hash_hmac('sha256', $GLOBALS['wh_url'], WH_SECRET), $fingerprint, 'the stored fingerprint is hash_hmac(sha256, url, secret)');
    assert_true(!str_contains($fingerprint, WH_SECRET), 'and does not hold the secret');
    $other = 'another-very-long-shared-secret-over-32-bytes!';
    putenv('SESSIONEER_WEBHOOK_SECRET=' . $other);
    $r = wh_tick([wh_finished_at('claude-headless-1', 9)]);
    assert_equal(0, $r['queued'], 'the first tick under a new secret only seeds, even for a changed session');
    assert_equal(0, count(wh_requests()), 'nothing is sent');
    assert_equal(hash_hmac('sha256', $GLOBALS['wh_url'], $other), (string)wh_pdo()->query('SELECT fingerprint FROM webhook_seed WHERE id = 1')->fetchColumn(), 'the fingerprint follows the new secret');
    putenv('SESSIONEER_WEBHOOK_SECRET=' . WH_SECRET);
});

inbox_group('a down receiver costs one attempt per tick', static function (): void {
    wh_reset();
    wh_tick([wh_row('claude-headless-0', 'working')]);
    $sent = 0;
    $deps = ['send' => static function (string $url, array $headers, string $body) use (&$sent): array {
        $sent++;

        return ['status' => null, 'error' => 'connect failed'];
    }] + wh_deps();
    \HostAgent\Stores\SqliteDb::reset_connections_for_tests();
    $r = WebhookService::tick([wh_row('claude-headless-1', 'blocked'), wh_row('claude-headless-2', 'blocked'), wh_row('claude-headless-3', 'blocked')], true, $deps);
    assert_equal(3, $r['queued'], 'three rows queued');
    assert_equal(1, $sent, 'only one send is attempted in the tick');
    $attempts = array_map('intval', wh_pdo()->query('SELECT attempts FROM webhook_outbox ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
    assert_equal([1, 0, 0], $attempts, 'the other two keep attempts 0');
});

inbox_group('an outbox row with an undecodable body is dropped and logged', static function (): void {
    wh_reset();
    wh_tick([wh_row('claude-headless-1', 'working')]);
    wh_pdo()->prepare('INSERT INTO webhook_outbox (delivery_id, session_name, event, body, attempts, next_at, created_at) VALUES (?, ?, ?, ?, 0, 0, ?)')
        ->execute(['bad-delivery-1', 'claude-headless-1', 'finished', 'not json {', $GLOBALS['wh_now']]);
    $sent = 0;
    $deps = ['send' => static function () use (&$sent): array {
        $sent++;

        return ['status' => 200, 'error' => null];
    }] + wh_deps();
    \HostAgent\Stores\SqliteDb::reset_connections_for_tests();
    WebhookService::tick([], false, $deps);
    assert_equal(0, wh_count('webhook_outbox'), 'the row is gone');
    assert_equal(0, $sent, 'and was never sent');
    assert_true(str_contains(implode("\n", $GLOBALS['wh_log']), '(bad body)'), 'a (bad body) line is logged');
});

inbox_group('no Expect header on a body over 1 KiB; secrets are SensitiveParameter', static function (): void {
    wh_reset();
    wh_tick([wh_row('claude-headless-1', 'working')]);
    wh_tick([wh_row('claude-headless-1', 'blocked', ['blocked_reason' => str_repeat('é', 300)])]);
    $r = wh_requests()[0] ?? ['body' => '', 'headers' => []];
    assert_true(strlen($r['body']) > 1024, 'precondition: the body is over 1024 bytes (got ' . strlen($r['body']) . ')');
    assert_true(!array_key_exists('expect', $r['headers']), 'no Expect header is sent');

    foreach ([['sign', 'secret'], ['post', 'url']] as [$method, $param]) {
        $found = null;

        foreach ((new ReflectionMethod(WebhookService::class, $method))->getParameters() as $p) {
            if ($p->getName() === $param) {
                $found = $p;
            }
        }

        assert_true($found !== null && $found->getAttributes(\SensitiveParameter::class) !== [], "{$method}() parameter \${$param} carries #[SensitiveParameter]");
    }
});

test_exit();
