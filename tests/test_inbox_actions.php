<?php

declare(strict_types=1);

/**
 * Phase 3 (dashboard Inbox), the host actions reached through dispatch_action(): `mark_seen`, `mark_all_seen` and the
 * refusals of `session_summary` that need no model (`ask_context` is in test_inbox_ask_context.php, the model path of
 * the summary in test_session_summary.php). Written before the implementation, from the Contract only, on isolated
 * headless Claude sidecars and transcripts (no process, no tmux, no manager, no model). Intent notes per group:
 *  - mark_seen: the host, not the client, decides the conversation id and the line (the newest transcript line of a
 *    fresh listing); a session that is not listed or has no conversation id is a handled refusal that stores nothing;
 *  - mark_all_seen: every listed session that has a conversation id is marked, the others are not counted;
 *  - session_summary refusals: disabled, unknown session and missing model binary are handled refusals with the
 *    Contract's reasons and nothing is cached;
 *  - session_summary success through the REAL runner: CLAUDE_BIN is a copy of tests/fixtures/fake_summary_claude in a
 *    temp directory (no model, no network); the call is `-p --model <model> --tools '' --strict-mcp-config` plus the
 *    no-persistence and no-slash-command flags, ANTHROPIC_API_KEY and ANTHROPIC_AUTH_TOKEN are removed from its
 *    environment, the prompt (with the transcript text) arrives on stdin, and a second call is served from the cache;
 *    Contract 14 adds `--setting-sources project`, a scratch working directory with no project settings, the command
 *    starting `timeout -k 5 <seconds>` (the fake reads its parent's argv from /proc), and a cache hit reading no
 *    transcript history (counted with an in-process file wrapper: a hit opens the transcript as often as a plain
 *    `list` does, the summary of a miss opens it once more for session_history);
 *  - mark_all_seen is one transaction (Contract 14.6): a trigger refuses the second row written, and nothing may stay stored.
 */

require __DIR__ . '/lib/session_state.php';
require __DIR__ . '/lib/inbox.php';

use HostAgent\Services\Config;

$root = state_env('inbox-actions');
putenv('CLAUDE_BIN=' . $root . '/no-such-claude');
putenv('HEADLESS_SYNC_SECONDS=0');
putenv('INBOX_SUMMARY_ENABLED');
require_once dirname(__DIR__) . '/host-agent/lib/Sessions.php';

use HostAgent\Stores\SessionSeenStore;

const IBA_C1 = 'aaaaaaaa-1111-4111-8111-aaaaaaaaaaaa';
const IBA_C3 = 'cccccccc-3333-4333-8333-cccccccccccc';
const IBA_S1 = 'claude-headless-1700000101';
const IBA_S2 = 'claude-headless-1700000102';
const IBA_S3 = 'claude-headless-1700000103';

inbox_make_session($root, IBA_S1, IBA_C1, [['user', 'one'], ['assistant', 'two'], ['assistant', 'three']]);
inbox_make_session($root, IBA_S2, null, []);
inbox_make_session($root, IBA_S3, IBA_C3, []);

inbox_group('mark_seen: the host resolves conversation id and newest line', static function () use ($root): void {
    $before = time();
    $reply = dispatch_action(['action' => 'mark_seen', 'session' => IBA_S1]);
    assert_equal(true, $reply['ok'] ?? null, 'mark_seen succeeds' . (($reply['ok'] ?? false) === true ? '' : ' - got ' . json_encode($reply)));
    assert_true(is_int($reply['at'] ?? null) && $reply['at'] >= $before && $reply['at'] <= time(), 'at is the time of the call');
    assert_equal(3, $reply['line'] ?? 'missing', 'line is the newest transcript line (3 lines written)');
    assert_equal(['at' => $reply['at'] ?? null, 'line' => 3], SessionSeenStore::read_many([IBA_C1])[IBA_C1] ?? null, 'and it is stored under the conversation id');
    $row = inbox_listed()[IBA_S1] ?? [];
    assert_equal(['at' => $reply['at'] ?? null, 'line' => 3], $row['seen'] ?? null, 'the next list shows it as seen');
    assert_equal(false, $row['inbox']['unread'] ?? null, 'and read');

    $transcript = glob($root . '/home/.claude/projects/*/' . IBA_C1 . '.jsonl')[0] ?? '';
    file_put_contents($transcript, json_encode(['type' => 'assistant', 'uuid' => 'u9', 'timestamp' => '2026-01-01T01:00:00Z', 'message' => ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'four']]]]) . "\n", FILE_APPEND);
    $again = dispatch_action(['action' => 'mark_seen', 'session' => IBA_S1]);
    assert_equal(4, $again['line'] ?? null, 'a later mark records the newer line');
    assert_equal(4, SessionSeenStore::read_many([IBA_C1])[IBA_C1]['line'] ?? null, 'and replaces the stored one');
    assert_true(!array_key_exists(IBA_C3, SessionSeenStore::read_many([IBA_C3])), 'other conversations are not marked');
});

inbox_group('mark_seen: the client never supplies the conversation id or the line', static function (): void {
    $reply = dispatch_action(['action' => 'mark_seen', 'session' => IBA_S1, 'agent_session_id' => 'evil-conversation', 'conversation_id' => 'evil-conversation', 'line' => 999, 'at' => 5]);
    assert_equal(true, $reply['ok'] ?? null, 'the request still succeeds');
    assert_true(($reply['line'] ?? null) !== 999 && ($reply['at'] ?? null) !== 5, 'with the host\'s own at and line');
    assert_true(!array_key_exists('evil-conversation', SessionSeenStore::read_many(['evil-conversation'])), 'nothing is stored under a supplied id');
    assert_equal(4, SessionSeenStore::read_many([IBA_C1])[IBA_C1]['line'] ?? null, 'the real conversation got the real line');
});

inbox_group('mark_seen: refusals store nothing', static function (): void {
    $before = SessionSeenStore::read_many([IBA_C1, IBA_C3, 'claude-headless-1700000102']);
    foreach (['not listed' => ['session' => 'claude-headless-9999999999'], 'no conversation id yet' => ['session' => IBA_S2], 'missing session' => [], 'empty session' => ['session' => ''], 'non-string session' => ['session' => ['x']]] as $label => $extra) {
        $reply = dispatch_action(['action' => 'mark_seen'] + $extra);
        assert_equal(false, $reply['ok'] ?? null, "{$label}: ok false");
        $message = $reply['message'] ?? null;
        assert_true(is_string($message) && $message !== '' && $message !== 'Unknown action', "{$label}: with the action's own message");
        assert_true(!array_key_exists('at', $reply), "{$label}: no at in a refusal");
    }
    assert_equal($before, SessionSeenStore::read_many([IBA_C1, IBA_C3, 'claude-headless-1700000102']), 'and no store row changed');
});

inbox_group('mark_seen: a conversation with no transcript yet', static function (): void {
    $reply = dispatch_action(['action' => 'mark_seen', 'session' => IBA_S3]);
    assert_equal(true, $reply['ok'] ?? null, 'is marked (it has a conversation id)');
    assert_true(array_key_exists('line', $reply) && $reply['line'] === null, 'with a null line');
    $stored = SessionSeenStore::read_many([IBA_C3])[IBA_C3] ?? [];
    assert_true(array_key_exists('line', $stored) && $stored['line'] === null, 'stored as null');
});

inbox_group('mark_all_seen', static function (): void {
    $marked = static fn (): array => SessionSeenStore::read_many([IBA_C1, IBA_C3]);
    SessionSeenStore::prune(time() + 86400);
    assert_equal([], $marked(), 'precondition: nothing is marked');
    $reply = dispatch_action(['action' => 'mark_all_seen']);
    assert_equal(true, $reply['ok'] ?? null, 'mark_all_seen succeeds' . (($reply['ok'] ?? false) === true ? '' : ' - got ' . json_encode($reply)));
    assert_equal(2, $reply['marked'] ?? null, 'it marked the two listed sessions that have a conversation id (the third has none)');
    $seen = $marked();
    assert_equal(4, $seen[IBA_C1]['line'] ?? null, 'the first with its newest line');
    assert_true(isset($seen[IBA_C3]) && $seen[IBA_C3]['line'] === null, 'the second with no line');
    assert_true(is_int($seen[IBA_C1]['at'] ?? null), 'and a time');
    assert_equal(false, inbox_listed()[IBA_S1]['inbox']['unread'] ?? null, 'the list shows it read');
    assert_equal(2, dispatch_action(['action' => 'mark_all_seen'])['marked'] ?? null, 'a second call marks them again');
    assert_equal([IBA_C1, IBA_C3], inbox_sorted(array_keys(SessionSeenStore::read_many([IBA_C1, IBA_C3, 'x']))), 'and still nothing else is stored');
});

inbox_group('mark_all_seen: all marks in one transaction (Contract 14.6)', static function (): void {
    // A trigger refuses the second row written into an empty table: with one transaction the whole call is undone,
    // with a commit per session the first mark stays.
    $pdo = new PDO('sqlite:' . Config::sessions_sqlite_path());
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('PRAGMA busy_timeout=5000');
    inbox_listed();
    \HostAgent\Stores\SessionSeenStore::prune(time() + 86400);
    assert_equal([], \HostAgent\Stores\SessionSeenStore::read_many([IBA_C1, IBA_C3]), 'precondition: nothing is marked');
    $pdo->exec("CREATE TRIGGER inbox_test_second_mark BEFORE INSERT ON session_seen WHEN (SELECT COUNT(*) FROM session_seen) >= 1 BEGIN SELECT RAISE(ABORT, 'second mark refused'); END");

    try {
        try {
            $reply = dispatch_action(['action' => 'mark_all_seen']);
            assert_true(($reply['ok'] ?? null) !== true || ($reply['marked'] ?? null) !== 2, 'a refused write is not reported as two marks');
        } catch (\Throwable $e) {
            assert_true(true, 'the failure may be thrown (' . get_class($e) . ')');
        }

        assert_equal([], \HostAgent\Stores\SessionSeenStore::read_many([IBA_C1, IBA_C3]), 'the first mark was undone with the failed second one: all marks are one transaction, not one commit per session');
    } finally {
        $pdo->exec('DROP TRIGGER IF EXISTS inbox_test_second_mark');
    }

    $reply = dispatch_action(['action' => 'mark_all_seen']);
    assert_equal(2, $reply['marked'] ?? null, 'without the trigger it marks both again');
    assert_equal([IBA_C1, IBA_C3], inbox_sorted(array_keys(\HostAgent\Stores\SessionSeenStore::read_many([IBA_C1, IBA_C3]))), 'and both are stored');
});

inbox_group('session_summary: handled refusals (no model call possible here)', static function (): void {
    $reasons = ['disabled', 'busy', 'unavailable', 'timeout', 'failed', 'not_found'];
    $unknown = dispatch_action(['action' => 'session_summary', 'session' => 'claude-headless-9999999999']);
    assert_equal(false, $unknown['ok'] ?? null, 'an unknown session is refused');
    assert_equal('not_found', $unknown['reason'] ?? null, 'with reason not_found');
    assert_true(is_string($unknown['message'] ?? null) && $unknown['message'] !== '', 'and a message');
    foreach (['missing' => [], 'empty' => ['session' => ''], 'non-string' => ['session' => ['x']]] as $label => $extra) {
        $reply = dispatch_action(['action' => 'session_summary'] + $extra);
        assert_equal(false, $reply['ok'] ?? null, "a {$label} session is refused");
        assert_true(in_array($reply['reason'] ?? null, $reasons, true), "a {$label} session: reason is one of the Contract's (got " . json_encode($reply['reason'] ?? null) . ')');
    }
    $noBinary = dispatch_action(['action' => 'session_summary', 'session' => IBA_S1]);
    assert_equal(false, $noBinary['ok'] ?? null, 'with no model binary the summary is refused');
    assert_equal('unavailable', $noBinary['reason'] ?? null, 'with reason unavailable');
    assert_true(!array_key_exists('summary', $noBinary), 'and carries no summary');
    putenv('INBOX_SUMMARY_ENABLED=0');
    $disabled = dispatch_action(['action' => 'session_summary', 'session' => IBA_S1]);
    assert_equal(false, $disabled['ok'] ?? null, 'INBOX_SUMMARY_ENABLED=0 refuses');
    assert_equal('disabled', $disabled['reason'] ?? null, 'with reason disabled (before looking for a binary)');
    assert_true(is_string($disabled['message'] ?? null) && $disabled['message'] !== '', 'and a message');
    putenv('INBOX_SUMMARY_ENABLED');
    assert_equal('unavailable', dispatch_action(['action' => 'session_summary', 'session' => IBA_S1])['reason'] ?? null, 'unsetting it restores the default (enabled)');
});

inbox_group('session_summary success through the real runner: flags, environment, stdin, then cached', static function () use ($root): void {
    $bin = $root . '/summary-bin';
    @mkdir($bin, 0700, true);
    copy(__DIR__ . '/fixtures/fake_summary_claude', $bin . '/claude');
    chmod($bin . '/claude', 0700);
    $calls = static fn (): array => array_values(array_filter(array_map(static fn (string $line): array => (array)json_decode($line, true), @file($bin . '/summary-calls.jsonl', FILE_IGNORE_NEW_LINES) ?: [])));
    $conversation = 'dddddddd-4444-4444-8444-dddddddddd01';
    $name = 'claude-headless-1700000104';
    inbox_make_session($root, $name, $conversation, [['user', 'Please rename ZZSTDINMARKERUSER the module'], ['assistant', 'Renamed it, ZZSTDINMARKERAGENT is done.']]);
    putenv('CLAUDE_BIN=' . $bin . '/claude');
    putenv('ANTHROPIC_API_KEY=sk-test-should-not-reach-the-child');
    putenv('ANTHROPIC_AUTH_TOKEN=token-should-not-reach-the-child');
    putenv('INBOX_SUMMARY_MODEL');

    try {
        $reply = dispatch_action(['action' => 'session_summary', 'session' => $name]);
        assert_equal(true, $reply['ok'] ?? null, 'the summary succeeds' . (($reply['ok'] ?? false) === true ? '' : ' - got ' . json_encode($reply)));
        assert_equal("Canned summary line one\nCanned summary line two", $reply['summary'] ?? null, 'with the binary\'s answer');
        assert_equal(false, $reply['cached'] ?? null, 'not cached the first time');
        assert_equal('haiku', $reply['model'] ?? null, 'and the default model');
        $made = $calls();
        assert_equal(1, count($made), 'the binary ran once');
        $argv = $made[0]['argv'] ?? [];
        $at = static fn (string $flag): int|false => array_search($flag, $argv, true);
        assert_true(in_array('-p', $argv, true), 'argv has -p');
        assert_true($at('--model') !== false && ($argv[(int)$at('--model') + 1] ?? null) === 'haiku', 'argv has --model haiku');
        assert_true($at('--tools') !== false && ($argv[(int)$at('--tools') + 1] ?? 'x') === '', "argv has --tools '' (an empty argument, no tools)");
        assert_true(in_array('--strict-mcp-config', $argv, true), 'argv has --strict-mcp-config');
        assert_true(in_array('--no-session-persistence', $argv, true), 'argv has --no-session-persistence');
        assert_true(in_array('--disable-slash-commands', $argv, true), 'argv has --disable-slash-commands');
        assert_true($at('--setting-sources') !== false && ($argv[(int)$at('--setting-sources') + 1] ?? null) === 'project', 'argv has --setting-sources project, so no user settings, hooks or apiKeyHelper load (Contract 14.1)');
        $cwd = (string)($made[0]['cwd'] ?? '');
        assert_true($cwd !== '' && str_starts_with($cwd, sys_get_temp_dir() . '/') && !str_starts_with($cwd, dirname(__DIR__)), 'it runs in a scratch directory under the temp dir, not in the repo (Contract 14.1)');
        assert_equal([], $made[0]['cwd_entries'] ?? 'x', 'which holds nothing, so there are no project settings to load');

        if (is_dir('/proc/self')) {
            $parent = $made[0]['parent'] ?? null;
            assert_true(is_array($parent), 'the fake could read its parent process\'s argv');
            $parent = is_array($parent) ? array_values($parent) : [];
            assert_equal(['timeout', '-k', '5'], array_slice($parent, 0, 3), 'the command starts timeout -k 5, so a process that ignores SIGTERM is killed 5 s later (Contract 14.2)');
            assert_true(isset($parent[3]) && ctype_digit((string)$parent[3]) && (int)$parent[3] > 0, 'followed by the time limit in seconds (got ' . json_encode($parent[3] ?? null) . ')');
        }
        assert_true(!str_contains(implode(' ', $argv), 'ZZSTDINMARKER'), 'no transcript text on the command line');
        assert_equal(['ANTHROPIC_API_KEY' => null, 'ANTHROPIC_AUTH_TOKEN' => null], $made[0]['env'] ?? 'x', 'ANTHROPIC_API_KEY and ANTHROPIC_AUTH_TOKEN are removed from its environment');
        $stdin = (string)($made[0]['stdin'] ?? '');
        assert_contains('ZZSTDINMARKERUSER', $stdin, 'the user\'s transcript text arrives on stdin');
        assert_contains('ZZSTDINMARKERAGENT', $stdin, 'and the agent\'s');
        $second = dispatch_action(['action' => 'session_summary', 'session' => $name]);
        assert_equal([true, true, $reply['summary'] ?? null], [$second['ok'] ?? null, $second['cached'] ?? null, $second['summary'] ?? null], 'a second call is served from the cache with the same summary');
        assert_equal(1, count($calls()), 'without running the binary again');
        $listOpens = inbox_transcript_opens(static fn (): array => dispatch_action(['action' => 'list']));
        $hitOpens = inbox_transcript_opens(static fn (): array => dispatch_action(['action' => 'session_summary', 'session' => $name]));
        assert_true($listOpens >= 1, 'a plain list opens the transcripts (the measurement works)');
        assert_equal($listOpens, $hitOpens, 'a cache hit opens no transcript beyond what the listing itself reads: the cache is checked before session_history (Contract 14.7)');
    } finally {
        putenv('CLAUDE_BIN=' . $root . '/no-such-claude');
        putenv('ANTHROPIC_API_KEY');
        putenv('ANTHROPIC_AUTH_TOKEN');
    }
});


test_exit();
