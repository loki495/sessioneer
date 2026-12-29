<?php

declare(strict_types=1);

/**
 * Codex open asks, slice B (host action and web endpoint), written from the Contract before the implementation.
 * The host groups run dispatch_action() in-process on isolated headless Claude sidecars (the action is agent-agnostic: it
 * resolves a listed session's conversation id and edits the `asks` session_state field); no tmux, manager or model. The web
 * groups run POST /session_ask_dismiss.php against the recording fake host (tests/fixtures/inbox_agent.php, extended by this
 * slice with an `ask_dismiss` action). Intent notes per group:
 *  - ask_dismiss happy path: an open ask becomes `dismissed` with closed_at = updated_at = now, nothing else in it and no other
 *    ask changes, the reply is exactly {ok: true}; ids match case-insensitively; the grammar's boundaries (1 and 40 characters,
 *    dashes and underscores) are accepted;
 *  - the client never names the conversation: the host re-resolves the session by name, and a client that also posts a
 *    conversation id dismisses nothing in that other conversation;
 *  - refusals: unknown session, no conversation id, no `asks` field, every invalid or non-string ask id, an unknown id,
 *    an ask already done or dismissed: ok false with a message and the stored value (and its timestamp) unchanged;
 *  - replay: a dismissed ask stays dismissed when record_codex_asks replays a rollout whose marker is not later than closed_at
 *    (equal included) and when a later [ask-done] arrives; a strictly later re-ask is the slice A reopen rule and is not
 *    asserted here;
 *  - list: the Inbox bucket stops being needs_you because of a dismissed ask (and stays while another ask is open);
 *  - persistence and race: the state survives a new connection; dismissing while another process holds the write transaction to
 *    add ask B keeps both (a read-then-write implementation loses B);
 *  - web endpoint: the page's session and ask_id become exactly {action: ask_dismiss, session, ask_id} at the host, the host reply
 *    (success and refusal) comes back unchanged, and CSRF, same-origin and verb rules refuse before the host is reached;
 *  - markup: the session page has <div id="sess-asks"></div> right after <div id="sess-prompt"></div>.
 */

require __DIR__ . '/lib/http.php';
require __DIR__ . '/lib/inbox.php';

// The fake-host stack is started first: its processes inherit the environment as it is now, not the isolated one below.
$scratch = sys_get_temp_dir() . '/sessioneer-test-ask-dismiss-' . getmypid();
$webRows = [inbox_ui_row('ask-web', 'running', ['record' => ['asks' => ['at' => 1, 'value' => [['id' => 'db', 'question' => 'Which?', 'options' => ['A', 'B'], 'state' => 'open', 'asked_at' => 100, 'updated_at' => 100, 'closed_at' => null]]]]])];
$stack = inbox_start_stack($scratch, ['rows' => $webRows]);
register_shutdown_function(static function () use ($stack): void {
    ($stack['stop'])();
});

require __DIR__ . '/lib/session_state.php';

use HostAgent\Services\SessionStateService;
use HostAgent\Stores\SessionStateStore;
use HostAgent\Stores\SqliteDb;

$root = state_env('ask-dismiss');
putenv('CLAUDE_BIN=' . $root . '/no-such-claude');
putenv('HEADLESS_SYNC_SECONDS=0');
require_once dirname(__DIR__) . '/host-agent/lib/Sessions.php';

const AD_C1 = 'aaaaaaaa-1111-4111-8111-aaaaaaaaaaaa';
const AD_C3 = 'cccccccc-3333-4333-8333-cccccccccccc';
const AD_C4 = 'dddddddd-4444-4444-8444-dddddddddddd';
const AD_S1 = 'claude-headless-1700000201';
const AD_S2 = 'claude-headless-1700000202';
const AD_S3 = 'claude-headless-1700000203';
const AD_S4 = 'claude-headless-1700000204';

inbox_make_session($root, AD_S1, AD_C1, [['user', 'one'], ['assistant', 'two']]);
inbox_make_session($root, AD_S2, null, []);
inbox_make_session($root, AD_S3, AD_C3, [['user', 'one']]);
inbox_make_session($root, AD_S4, AD_C4, [['user', 'one']]);

/** @param list<string> $options */
function ad_ask(string $id, string $state = 'open', int $asked = 100, ?int $closed = null, string $question = 'Which one?', array $options = ['A', 'B']): array
{
    return ['id' => $id, 'question' => $question, 'options' => $options, 'state' => $state, 'asked_at' => $asked, 'updated_at' => $closed ?? $asked, 'closed_at' => $closed];
}

/** Replaces the stored asks of a conversation. @param list<array<string, mixed>> $asks */
function ad_seed(string $conversation, array $asks): void
{
    SessionStateStore::merge($conversation, ['asks' => $asks]);
}

/** @return array{value: mixed, at: int}|null */
function ad_field(string $conversation): ?array
{
    return SessionStateStore::read($conversation)['asks'] ?? null;
}

/** @return list<array<string, mixed>> */
function ad_asks(string $conversation): array
{
    return (array)(ad_field($conversation)['value'] ?? []);
}

/** @return array<string, mixed>|null the stored ask with that id */
function ad_find(string $conversation, string $id): ?array
{
    foreach (ad_asks($conversation) as $ask) {
        if (($ask['id'] ?? null) === $id) {
            return $ask;
        }
    }

    return null;
}

function ad_dismiss(string $session, mixed $askId): array
{
    return dispatch_action(['action' => 'ask_dismiss', 'session' => $session, 'ask_id' => $askId]);
}

function ad_ts(int $at): string
{
    return gmdate('Y-m-d\TH:i:s', $at) . '.123Z';
}

function ad_rollout_line(string $text, int $at): string
{
    return json_encode(['timestamp' => ad_ts($at), 'type' => 'response_item', 'payload' => ['type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => $text]]]], JSON_UNESCAPED_SLASHES) . "\n";
}

function ad_rollout(string $conversation, string $content): void
{
    global $root;
    $dir = $root . '/home/.codex/sessions/2026/12/13';
    @mkdir($dir, 0700, true);
    file_put_contents($dir . '/rollout-2026-12-13T08-00-00-' . $conversation . '.jsonl', $content);
}

// ---------------------------------------------------------------------------------------------------------------
// Host action
// ---------------------------------------------------------------------------------------------------------------

inbox_group('ask_dismiss: an open ask becomes dismissed and nothing else changes', static function (): void {
    ad_seed(AD_C1, [ad_ask('db', 'open', 100, null, 'Which database?', ['SQLite', 'Postgres']), ad_ask('cache', 'open', 200), ad_ask('old', 'done', 50, 60)]);
    $before = ad_asks(AD_C1);
    $started = time();
    $reply = ad_dismiss(AD_S1, 'db');
    $finished = time();
    assert_equal(['ok' => true], $reply, 'the reply is exactly {ok: true}');
    $after = ad_asks(AD_C1);
    assert_equal(['db', 'cache', 'old'], array_column($after, 'id'), 'the asks keep their order and count');
    $db = ad_find(AD_C1, 'db') ?? [];
    assert_equal('dismissed', $db['state'] ?? null, 'the ask is dismissed');
    assert_true(is_int($db['closed_at'] ?? null) && $db['closed_at'] >= $started && $db['closed_at'] <= $finished, 'closed_at is the time of the call (an int)');
    assert_equal($db['closed_at'] ?? 'x', $db['updated_at'] ?? 'y', 'updated_at equals closed_at');
    assert_equal(['id' => 'db', 'question' => 'Which database?', 'options' => ['SQLite', 'Postgres'], 'asked_at' => 100], array_intersect_key($db, array_flip(['id', 'question', 'options', 'asked_at'])), 'id, question, options and asked_at are untouched');
    assert_equal($before[1], $after[1], 'the other open ask is untouched');
    assert_equal($before[2], $after[2], 'a closed ask is untouched');
    assert_true((ad_field(AD_C1)['at'] ?? 0) >= $started, 'the field timestamp moved');
});

inbox_group('ask_dismiss: ids match case-insensitively', static function (): void {
    ad_seed(AD_C1, [ad_ask('db'), ad_ask('cache')]);
    assert_equal(['ok' => true], ad_dismiss(AD_S1, 'DB'), 'an upper-case id is accepted');
    assert_equal('dismissed', ad_find(AD_C1, 'db')['state'] ?? null, 'and dismisses the lowercase stored id');
    assert_equal('open', ad_find(AD_C1, 'cache')['state'] ?? null, 'the other stays open');
    ad_seed(AD_C1, [ad_ask('cache')]);
    assert_equal(['ok' => true], ad_dismiss(AD_S1, 'cAcHe'), 'a mixed-case id is accepted');
    assert_equal('dismissed', ad_find(AD_C1, 'cache')['state'] ?? null, 'and dismissed');
});

inbox_group('ask_dismiss: the id grammar boundaries are accepted', static function (): void {
    $forty = 'a' . str_repeat('b', 39);
    $ids = ['a', '7', 'A1', 'x-y_z', $forty, 'z' . str_repeat('-', 39), 'q' . str_repeat('_', 39)];

    foreach ($ids as $id) {
        ad_seed(AD_C1, [ad_ask(strtolower($id))]);
        assert_equal(['ok' => true], ad_dismiss(AD_S1, $id), 'id "' . substr($id, 0, 12) . '" (' . strlen($id) . ' chars) is accepted');
        assert_equal('dismissed', ad_asks(AD_C1)[0]['state'] ?? null, 'and dismissed (' . strlen($id) . ' chars)');
    }
});

inbox_group('ask_dismiss: the client never supplies the conversation', static function (): void {
    ad_seed(AD_C1, [ad_ask('db')]);
    ad_seed(AD_C3, [ad_ask('db')]);
    $otherBefore = ad_field(AD_C3);
    $reply = dispatch_action(['action' => 'ask_dismiss', 'session' => AD_S1, 'ask_id' => 'db', 'agent_session_id' => AD_C3, 'conversation_id' => AD_C3, 'state' => 'open']);
    assert_equal(true, $reply['ok'] ?? null, 'the call succeeds');
    assert_equal('dismissed', ad_find(AD_C1, 'db')['state'] ?? null, 'the session\'s own conversation is dismissed');
    assert_equal($otherBefore, ad_field(AD_C3), 'a conversation named by the client is not touched');
    $reply = dispatch_action(['action' => 'ask_dismiss', 'session' => AD_S3, 'ask_id' => 'db', 'conversation_id' => AD_C1]);
    assert_equal(true, $reply['ok'] ?? null, 'a second session dismisses in its own conversation');
    assert_equal('dismissed', ad_find(AD_C3, 'db')['state'] ?? null, 'which is the third one');
});

inbox_group('ask_dismiss: refusals (session) store nothing', static function (): void {
    ad_seed(AD_C1, [ad_ask('db')]);
    $before = ad_field(AD_C1);
    $cases = [
        'an unknown session' => ['session' => 'claude-headless-9999999999', 'ask_id' => 'db'],
        'a session with no conversation id' => ['session' => AD_S2, 'ask_id' => 'db'],
        'a missing session' => ['ask_id' => 'db'],
        'an empty session' => ['session' => '', 'ask_id' => 'db'],
        'a non-string session' => ['session' => ['x'], 'ask_id' => 'db'],
    ];

    foreach ($cases as $label => $fields) {
        $reply = dispatch_action(['action' => 'ask_dismiss'] + $fields);
        assert_equal(false, $reply['ok'] ?? null, "{$label}: ok false");
        $message = $reply['message'] ?? null;
        assert_true(is_string($message) && $message !== '' && $message !== 'Unknown action', "{$label}: with the action's own message");
    }

    assert_equal($before, ad_field(AD_C1), 'the stored asks are unchanged (same value, same timestamp)');
    assert_equal(['ok' => false], array_intersect_key(ad_dismiss(AD_S4, 'db'), ['ok' => 1]), 'a conversation with no asks field: ok false');
    assert_true(!array_key_exists('asks', SessionStateStore::read(AD_C4)), 'and no empty asks field is created');
});

inbox_group('ask_dismiss: refusals (ask id) store nothing', static function (): void {
    ad_seed(AD_C1, [ad_ask('db'), ad_ask('cache', 'done', 90, 95), ad_ask('gone', 'dismissed', 80, 85)]);
    $before = ad_field(AD_C1);
    $cases = [
        'an unknown id' => 'nope',
        'a missing id' => null,
        'an empty id' => '',
        'a blank id' => '   ',
        'a leading dash' => '-db',
        'a leading underscore' => '_db',
        'a space inside' => 'd b',
        'a newline inside' => "db\nx",
        'a trailing newline' => "db\n",
        'a slash' => 'db/x',
        'a dot' => 'db.x',
        '41 characters' => str_repeat('a', 41),
        'a multibyte letter' => 'dé',
        'an integer' => 5,
        'a boolean' => true,
        'an array' => ['db'],
        'a done ask' => 'cache',
        'a dismissed ask' => 'gone',
    ];

    foreach ($cases as $label => $id) {
        $request = ['action' => 'ask_dismiss', 'session' => AD_S1] + ($id === null ? [] : ['ask_id' => $id]);
        $reply = dispatch_action($request);
        assert_equal(false, $reply['ok'] ?? null, "{$label}: ok false");
        $message = $reply['message'] ?? null;
        assert_true(is_string($message) && $message !== '' && $message !== 'Unknown action', "{$label}: with the action's own message");
        assert_equal($before, ad_field(AD_C1), "{$label}: the stored asks and their timestamp are unchanged");
    }
});

inbox_group('ask_dismiss: dismissing twice refuses the second and keeps closed_at', static function (): void {
    ad_seed(AD_C1, [ad_ask('db')]);
    assert_equal(true, ad_dismiss(AD_S1, 'db')['ok'] ?? null, 'the first dismiss succeeds');
    $first = ad_field(AD_C1);
    sleep(1);
    $again = ad_dismiss(AD_S1, 'db');
    assert_equal(false, $again['ok'] ?? null, 'the second is refused');
    assert_true(is_string($again['message'] ?? null) && $again['message'] !== '', 'with a message');
    assert_equal($first, ad_field(AD_C1), 'closed_at, updated_at and the field timestamp did not move');
});

inbox_group('replay: a dismissed ask stays dismissed (marker not later than closed_at, [ask-done] after it)', static function (): void {
    $id = '019a0000-0000-7000-8000-000000000501';
    inbox_make_session($GLOBALS['root'], 'claude-headless-1700000205', $id, [['user', 'x']]);
    $asked = time() - 600;
    $rollout = ad_rollout_line("Question time.\n[ask db | Which database? | SQLite;Postgres]", $asked);
    ad_rollout($id, $rollout);
    SessionStateService::record_codex_asks($id, []);
    assert_equal('open', ad_find($id, 'db')['state'] ?? null, 'precondition: the marker stored an open ask');
    assert_equal(['ok' => true], ad_dismiss('claude-headless-1700000205', 'db'), 'dismissed');
    $stored = ad_field($id);
    $closed = (int)($stored['value'][0]['closed_at'] ?? 0);
    assert_equal('dismissed', $stored['value'][0]['state'] ?? null, 'stored as dismissed');

    SessionStateService::record_codex_asks($id, []);
    assert_equal($stored, ad_field($id), 'replaying the same rollout changes nothing (marker older than closed_at)');

    ad_rollout($id, $rollout . ad_rollout_line('[ask db | Which database? | SQLite;Postgres]', $closed));
    SessionStateService::record_codex_asks($id, []);
    assert_equal($stored, ad_field($id), 'a marker stamped exactly at closed_at does not reopen it either');

    ad_rollout($id, $rollout . ad_rollout_line("Done with that.\n[ask-done db]", $closed - 1) . ad_rollout_line('[ask-done db]', $closed));
    SessionStateService::record_codex_asks($id, []);
    assert_equal($stored, ad_field($id), 'an [ask-done] for it leaves the dismissed entry as it was');
});

inbox_group('list: a dismissed ask no longer makes the session needs you', static function (): void {
    $id = '019a0000-0000-7000-8000-000000000502';
    $name = 'claude-headless-1700000206';
    inbox_make_session($GLOBALS['root'], $name, $id, [['user', 'x'], ['assistant', 'y']]);
    ad_seed($id, [ad_ask('one', 'open', time() - 500), ad_ask('two', 'open', time() - 400)]);
    assert_equal('needs_prompt', inbox_listed()[$name]['inbox']['bucket'] ?? null, 'precondition: two open asks make it needs_prompt');
    assert_equal(true, ad_dismiss($name, 'one')['ok'] ?? null, 'dismiss the first');
    assert_equal('needs_prompt', inbox_listed()[$name]['inbox']['bucket'] ?? null, 'one open ask left: still needs_prompt');
    assert_equal(true, ad_dismiss($name, 'two')['ok'] ?? null, 'dismiss the second');
    $row = inbox_listed()[$name] ?? [];
    assert_true(($row['inbox']['bucket'] ?? 'needs_prompt') !== 'needs_prompt', 'with none open the bucket is no longer needs_prompt (' . json_encode($row['inbox']['bucket'] ?? null) . ')');
    $states = array_column((array)($row['record']['asks']['value'] ?? []), 'state', 'id');
    assert_equal(['one' => 'dismissed', 'two' => 'dismissed'], $states, 'and the list row carries both as dismissed');
});

inbox_group('persistence: the dismissed state survives a new connection', static function (): void {
    ad_seed(AD_C1, [ad_ask('db'), ad_ask('cache')]);
    assert_equal(true, ad_dismiss(AD_S1, 'db')['ok'] ?? null, 'dismissed');
    $before = ad_asks(AD_C1);
    SqliteDb::reset_connections_for_tests();
    assert_equal($before, ad_asks(AD_C1), 'the same stored asks after the connections were reset');
    assert_equal('dismissed', ad_find(AD_C1, 'db')['state'] ?? null, 'db is still dismissed');
    assert_equal('open', ad_find(AD_C1, 'cache')['state'] ?? null, 'cache is still open');
});

inbox_group('race: dismissing A while another process adds ask B in its write transaction keeps both', static function (): void {
    global $root;
    $script = $root . '/add_ask_child.php';
    file_put_contents($script, '<?php require ' . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . ';'
        . '\HostAgent\Stores\SessionStateStore::update($argv[1], "asks", static function ($stored) use ($argv) {'
        . ' touch($argv[2]); usleep(250000);'
        . ' $stored[] = ["id" => "bee", "question" => "Added meanwhile?", "options" => [], "state" => "open", "asked_at" => 300, "updated_at" => 300, "closed_at" => null];'
        . ' return $stored; });');

    for ($round = 1; $round <= 3; $round++) {
        ad_seed(AD_C1, [ad_ask('aye')]);
        $marker = $root . "/in-transaction-{$round}";
        @unlink($marker);
        $child = proc_open(['php', $script, AD_C1, $marker], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, null, getenv());
        $deadline = microtime(true) + 5.0;

        while (!is_file($marker) && microtime(true) < $deadline) {
            usleep(5000);
        }

        assert_true(is_file($marker), "round {$round}: the other writer is inside its transaction");
        $reply = ad_dismiss(AD_S1, 'aye');
        $stdout = (string)stream_get_contents($pipes[1]);
        $stderr = (string)stream_get_contents($pipes[2]);
        proc_close($child);
        assert_equal('', trim($stderr), "round {$round}: the other writer reported no error " . $stderr . $stdout);
        assert_equal(true, $reply['ok'] ?? null, "round {$round}: the dismiss succeeded" . (($reply['ok'] ?? false) === true ? '' : ' - got ' . json_encode($reply)));
        assert_equal('dismissed', ad_find(AD_C1, 'aye')['state'] ?? null, "round {$round}: A is dismissed");
        assert_equal('open', ad_find(AD_C1, 'bee')['state'] ?? null, "round {$round}: B (added by the other write) is still there, open");
    }
});

// ---------------------------------------------------------------------------------------------------------------
// Web endpoint
// ---------------------------------------------------------------------------------------------------------------

$base = $stack['base'];
$logPath = $stack['log_path'];
$jar = tempnam(sys_get_temp_dir(), 'sessioneer-ask-dismiss');
register_shutdown_function(static function () use ($jar): void {
    @unlink($jar);
});
$page = curl_request('GET', "{$base}/", [], $jar);
$csrf = preg_match('/id="ui-app" data-csrf="([^"]+)"/', $page['body'], $m) === 1 ? $m[1] : '';
assert_true($csrf !== '', 'GET /: page embeds a CSRF token');

/** @param array<string, mixed> $fields @return array{0: int, 1: mixed, 2: string} */
$post = static function (array $fields, bool $withCsrf = true) use ($base, $csrf, $jar): array {
    $reply = curl_request('POST', $base . '/session_ask_dismiss.php', ['-d', http_build_query($fields + ($withCsrf ? ['csrf_token' => $csrf] : []))], $jar);

    return [$reply['status'], json_decode($reply['body'], true), $reply['body']];
};
$sent = static fn (): array => inbox_requests($logPath, 'ask_dismiss');
$clean = static fn (array $r): array => array_diff_key($r, ['_t' => 1]);

inbox_group('POST /session_ask_dismiss.php: only session and ask_id go to the host, its reply comes back unchanged', static function () use ($post, $sent, $clean, $logPath): void {
    @unlink($logPath);
    [$status, $body, $raw] = $post(['session' => 'ask-web', 'ask_id' => 'db']);
    assert_equal(200, $status, 'status 200');
    assert_equal(['ok' => true], $body, 'the host reply (ok true) is the body, unchanged: ' . $raw);
    assert_equal(1, count($sent()), 'exactly one host call');
    assert_equal(['action' => 'ask_dismiss', 'session' => 'ask-web', 'ask_id' => 'db'], $clean($sent()[0] ?? []), 'and it is exactly {action, session, ask_id}');
    @unlink($logPath);
    $post(['session' => 'ask-web', 'ask_id' => 'db', 'agent_session_id' => 'evil', 'conversation_id' => 'evil', 'state' => 'open', 'closed_at' => '5']);
    assert_equal(['action' => 'ask_dismiss', 'session' => 'ask-web', 'ask_id' => 'db'], $clean($sent()[0] ?? []), 'a client that also posts a conversation id, a state or a time has them dropped');
});

inbox_group('POST /session_ask_dismiss.php: a host refusal passes through unchanged', static function () use ($post, $stack, $webRows): void {
    [, $unknown] = $post(['session' => 'no-such-session', 'ask_id' => 'db']);
    assert_equal(false, $unknown['ok'] ?? null, 'an unknown session: ok false');
    assert_true(is_string($unknown['message'] ?? null) && $unknown['message'] !== '', 'with the host message');
    ($stack['state'])(['rows' => $webRows, 'replies' => ['ask_dismiss' => ['ok' => false, 'message' => 'That question is already closed']]]);
    [$status, $body] = $post(['session' => 'ask-web', 'ask_id' => 'db']);
    assert_equal([200, ['ok' => false, 'message' => 'That question is already closed']], [$status, $body], 'a host refusal is a 200 with the host body exactly');
    ($stack['state'])(['rows' => $webRows]);
});

inbox_group('POST /session_ask_dismiss.php: malformed input is handled, never a 500 and never forwarded as a non-string', static function () use ($post, $sent, $logPath): void {
    foreach (['a missing session' => ['ask_id' => 'db'], 'an empty session' => ['session' => '', 'ask_id' => 'db'], 'a missing ask id' => ['session' => 'ask-web'], 'an empty ask id' => ['session' => 'ask-web', 'ask_id' => ''], 'an invalid ask id' => ['session' => 'ask-web', 'ask_id' => '-x'], 'an array session' => ['session' => ['a'], 'ask_id' => 'db'], 'an array ask id' => ['session' => 'ask-web', 'ask_id' => ['a', 'b']]] as $label => $fields) {
        @unlink($logPath);
        [$status, $body] = $post($fields);
        assert_true($status < 500 && is_array($body) && ($body['ok'] ?? null) === false, "{$label}: a handled ok false (status {$status})");

        foreach ($sent() as $request) {
            assert_true(is_string($request['session'] ?? null) && is_string($request['ask_id'] ?? null), "{$label}: whatever reached the host carries strings only");
        }
    }
});

inbox_group('POST /session_ask_dismiss.php: guards refuse before the host is reached', static function () use ($base, $csrf, $jar, $sent, $logPath): void {
    @unlink($logPath);
    $fields = 'session=ask-web&ask_id=db';
    assert_equal(403, curl_request('POST', "{$base}/session_ask_dismiss.php", ['-d', $fields], $jar)['status'], 'POST without a CSRF token: 403');
    assert_equal(403, curl_request('POST', "{$base}/session_ask_dismiss.php", ['-d', 'csrf_token=nope&' . $fields], $jar)['status'], 'POST with a wrong CSRF token: 403');
    assert_equal(403, curl_request('POST', "{$base}/session_ask_dismiss.php", ['-H', 'Origin: http://attacker.example', '-d', 'csrf_token=' . urlencode($csrf) . '&' . $fields], $jar)['status'], 'POST from another origin: 403');
    assert_equal(405, curl_request('GET', "{$base}/session_ask_dismiss.php?" . $fields, [], $jar)['status'], 'GET: 405, as for /session_seen.php (a state change is never a link)');
    assert_equal(405, curl_request('GET', "{$base}/session_ask_dismiss.php?" . $fields . '&csrf_token=' . urlencode($csrf), [], $jar)['status'], 'GET with a valid token in the query: still 405');
    assert_equal([], $sent(), 'no refused request reached the host as ask_dismiss');
});

inbox_group('the session page has <div id="sess-asks"></div> right after <div id="sess-prompt"></div>', static function () use ($base, $jar): void {
    $html = curl_request('GET', "{$base}/session?session=ask-web", [], $jar);
    assert_equal(200, $html['status'], 'GET /session: 200');
    assert_true(preg_match('#<div id="sess-prompt"></div>\s*<div id="sess-asks"></div>#', $html['body']) === 1, 'the two empty containers are adjacent, prompt first');
    assert_equal(1, substr_count($html['body'], 'id="sess-asks"'), 'and there is exactly one #sess-asks');
});

test_exit();
