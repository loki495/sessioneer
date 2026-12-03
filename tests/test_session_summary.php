<?php

declare(strict_types=1);

/**
 * Phase 3 (dashboard Inbox), HostAgent\Services\SessionSummaryService::summarize() (Contract 7, part 2 and the shapes
 * in Contract 10). Written before the implementation, from the Contract only. The model runner is always the injected
 * fake: no process, no real model, no network. Intent notes per group:
 *  - success: reply shape {ok, summary, model, generated_at, length, cached} and the configured model name;
 *  - cache: key is (conversation id, transcript length), an exact hit costs no model call, any other call replaces the
 *    entry, and a different conversation never shares one; the table is `session_summary` (Contract 11.3) and a row
 *    seeded with another prompt_version is a miss; a failed call leaves the earlier row untouched; `length` is the
 *    row's last_message.line, else the number of history entries;
 *  - failures: one reason per failure kind, nothing cached, the next try runs the model;
 *  - busy: a second summary for the same session while one runs is refused, a different session is not, and the lock
 *    is released after success, failure and a thrown exception;
 *  - input: last 40 text entries (no tool output); over 12000 characters the oldest whole entry is dropped, a single
 *    remaining entry keeps its last 12000 characters; private key blocks, URL credentials, values after token / secret /
 *    password / passwd / api key / authorization / bearer and any run of 24 or more [A-Za-z0-9_\-+/.=] are redacted;
 *    plus the pending question, its options and the recorded goal;
 *  - output: at most 5 lines and 1200 characters, cut and never rejected;
 *  - hygiene: transcript text never reaches an error message or the error log;
 *  - Contract 14: `Authorization: Basic ...` and `Authorization: token ...` lose the credential, not only the keyword;
 *    the whole prompt (question, option labels, goal and transcript) is capped, not only the transcript part; a runner
 *    that throws a Throwable other than RuntimeException (an Error) is `failed`, the log names the class only, and
 *    debug mode (SESSIONEER_DEBUG=1) rethrows it, releasing the per-session lock either way.
 */

require __DIR__ . '/lib/session_state.php';
require __DIR__ . '/lib/inbox.php';

$root = state_env('summary');
putenv('CLAUDE_BIN=' . $root . '/no-such-claude');
putenv('INBOX_SUMMARY_MODEL');
putenv('INBOX_SUMMARY_PROFILE');
putenv('INBOX_SUMMARY_ENABLED');
$errorLog = $root . '/php-error.log';
ini_set('error_log', $errorLog);
ini_set('log_errors', '1');

use HostAgent\Services\SessionSummaryService;

/** A listed row; the newest transcript line is $line. */
function ss_row(string $conversation, int $line, array $over = []): array
{
    return $over + [
        'name' => 'claude-headless-' . $conversation, 'agent_session_id' => $conversation, 'working' => false,
        'blocked_reason' => null, 'prompt_options' => [], 'last_message' => ['role' => 'assistant', 'line' => $line],
    ];
}

/** $count text entries alternating user and assistant, lines $first .. $first + $count - 1; text is "{$prefix}%03d". @return list<array<string, mixed>> */
function ss_entries(int $count, string $prefix = 'MSG', int $first = 1): array
{
    $entries = [];

    for ($i = 0; $i < $count; $i++) {
        $role = $i % 2 === 0 ? 'user' : 'assistant';
        $entries[] = ['type' => $role, 'role' => $role, 'timestamp' => '2026-01-01T00:00:00Z', 'line' => $first + $i, 'blocks' => [['kind' => 'text', 'text' => sprintf('%s%03dEND', $prefix, $i + 1)]]];
    }

    return $entries;
}

/** A runner that records its prompts and answers $answer. @return array{0: callable, 1: stdClass} */
function ss_runner(?string $answer = 'The agent finished the work.'): array
{
    $log = new stdClass();
    $log->prompts = [];
    $runner = static function (string $prompt) use ($log, $answer): ?string {
        $log->prompts[] = $prompt;

        return $answer;
    };

    return [$runner, $log];
}

function ss_summarize(array $row, array $entries, ?callable $runner, array $record = [], bool $enabled = true): array
{
    return SessionSummaryService::summarize($row, $record, $entries, $runner, $enabled);
}

const SS_REASONS = ['disabled', 'busy', 'unavailable', 'timeout', 'failed', 'not_found'];

inbox_group('PROMPT_VERSION', static function (): void {
    assert_true(is_int(SessionSummaryService::PROMPT_VERSION) && SessionSummaryService::PROMPT_VERSION >= 1, 'PROMPT_VERSION is a positive int constant');
});

inbox_group('success: shape and configured model', static function (): void {
    [$runner, $log] = ss_runner("Line one\nLine two");
    $before = time();
    $reply = ss_summarize(ss_row('s-ok', 40), ss_entries(40), $runner);
    assert_equal(true, $reply['ok'] ?? null, 'ok' . (($reply['ok'] ?? false) === true ? '' : ' - got ' . json_encode($reply)));
    assert_equal("Line one\nLine two", $reply['summary'] ?? null, 'summary is the runner output');
    assert_equal('haiku', $reply['model'] ?? null, 'model defaults to haiku');
    assert_true(is_int($reply['generated_at'] ?? null) && $reply['generated_at'] >= $before && $reply['generated_at'] <= time(), 'generated_at is the time of the call');
    assert_equal(40, $reply['length'] ?? null, 'length is the newest transcript line');
    assert_equal(false, $reply['cached'] ?? null, 'cached is false on the first call');
    assert_equal(1, count($log->prompts), 'one model call');
    assert_true(is_string($log->prompts[0] ?? null) && $log->prompts[0] !== '', 'the runner gets a prompt string');
    putenv('INBOX_SUMMARY_MODEL=sonnet');
    [$runner2] = ss_runner('Another');
    $reply2 = ss_summarize(ss_row('s-model', 12), ss_entries(12), $runner2);
    putenv('INBOX_SUMMARY_MODEL');
    assert_equal('sonnet', $reply2['model'] ?? null, 'INBOX_SUMMARY_MODEL names the model in the reply');
});

inbox_group('cache: hit, miss by length, replacement, independence', static function (): void {
    [$runner, $log] = ss_runner('First summary');
    $first = ss_summarize(ss_row('s-cache', 10), ss_entries(10), $runner);
    assert_equal(false, $first['cached'] ?? null, 'first call: not cached');
    [$never, $neverLog] = ss_runner('SHOULD NOT RUN');
    $hit = ss_summarize(ss_row('s-cache', 10), ss_entries(10), $never);
    assert_equal(true, $hit['ok'] ?? null, 'same conversation, same length: ok');
    assert_equal(true, $hit['cached'] ?? null, 'cached true');
    assert_equal('First summary', $hit['summary'] ?? null, 'the stored summary');
    assert_equal($first['generated_at'] ?? 'a', $hit['generated_at'] ?? 'b', 'with its original generated_at');
    assert_equal($first['model'] ?? 'a', $hit['model'] ?? 'b', 'and its model');
    assert_equal(10, $hit['length'] ?? null, 'and its length');
    assert_equal(0, count($neverLog->prompts), 'no model call on a hit');
    $hitOtherQuestion = ss_summarize(ss_row('s-cache', 10, ['blocked_reason' => 'A different pending question?']), ss_entries(10), $never);
    assert_equal(true, $hitOtherQuestion['cached'] ?? null, 'the key is only (conversation, length): a different pending question still hits');
    \HostAgent\Stores\SqliteDb::reset_connections_for_tests();
    assert_equal(true, ss_summarize(ss_row('s-cache', 10), ss_entries(10), $never)['cached'] ?? null, 'a hit survives a new connection (a new process)');
    [$second, $secondLog] = ss_runner('Second summary');
    $miss = ss_summarize(ss_row('s-cache', 12), ss_entries(12), $second);
    assert_equal(false, $miss['cached'] ?? null, 'a longer transcript is a miss');
    assert_equal('Second summary', $miss['summary'] ?? null, 'with a new summary');
    assert_equal(12, $miss['length'] ?? null, 'and the new length');
    assert_equal(1, count($secondLog->prompts), 'one model call');
    assert_equal(true, ss_summarize(ss_row('s-cache', 12), ss_entries(12), $never)['cached'] ?? null, 'the new entry now hits');
    [$third, $thirdLog] = ss_runner('Third summary');
    assert_equal(false, ss_summarize(ss_row('s-cache', 10), ss_entries(10), $third)['cached'] ?? null, 'the old length is a miss again: the new call replaced the entry');
    assert_equal(1, count($thirdLog->prompts), 'which ran the model');
    [$other, $otherLog] = ss_runner('Other conversation');
    $otherReply = ss_summarize(ss_row('s-cache-other', 10), ss_entries(10), $other);
    assert_equal(false, $otherReply['cached'] ?? null, 'another conversation at the same length does not share the entry');
    assert_equal('Other conversation', $otherReply['summary'] ?? null, 'and has its own summary');
    assert_equal(true, ss_summarize(ss_row('s-cache-other', 10), ss_entries(10), $never)['cached'] ?? null, 'which it keeps');
    assert_equal('Third summary', ss_summarize(ss_row('s-cache', 10), ss_entries(10), $never)['summary'] ?? null, 'without disturbing the first conversation\'s entry');
});

/** The rows of the summary cache table, read straight from the isolated sessions database. @return list<array<string, mixed>> */
function ss_cache_rows(?string $conversation = null): array
{
    $pdo = new PDO('sqlite:' . \HostAgent\Services\Config::sessions_sqlite_path());
    $statement = $pdo->prepare('SELECT * FROM session_summary' . ($conversation !== null ? ' WHERE conversation_id = ?' : ''));
    $statement->execute($conversation !== null ? [$conversation] : []);

    return $statement->fetchAll(PDO::FETCH_ASSOC);
}

inbox_group('length: the row last_message.line, else the number of history entries', static function (): void {
    [$runner] = ss_runner('Counted');
    $row = ss_row('s-len', 99);
    $withLine = ss_summarize($row, ss_entries(7), $runner);
    assert_equal(99, $withLine['length'] ?? null, 'with a last_message.line the length is that line, not the entry count');
    $noMessage = ['name' => 'claude-headless-s-len2', 'agent_session_id' => 's-len2', 'working' => false, 'blocked_reason' => null, 'prompt_options' => [], 'last_message' => null];
    [$runner2] = ss_runner('Counted too');
    $counted = ss_summarize($noMessage, ss_entries(7), $runner2);
    assert_equal(true, $counted['ok'] ?? null, 'a row with no last_message still summarizes' . (($counted['ok'] ?? false) === true ? '' : ' - got ' . json_encode($counted)));
    assert_equal(7, $counted['length'] ?? null, 'and its length is the number of history entries (7)');
    $noLine = ['last_message' => ['role' => 'assistant']] + $noMessage;
    [$runner3] = ss_runner('Counted three');
    assert_equal(5, ss_summarize(['agent_session_id' => 's-len3'] + $noLine, ss_entries(5), $runner3)['length'] ?? null, 'a last_message with no line counts the entries too');
});

inbox_group('cache table: session_summary(conversation_id, length, prompt_version, model, summary, generated_at)', static function (): void {
    [$runner] = ss_runner('Stored summary');
    $first = ss_summarize(ss_row('s-table', 10), ss_entries(10), $runner);
    $rows = ss_cache_rows('s-table');
    assert_equal(1, count($rows), 'one row for the conversation');
    $row = $rows[0] ?? [];
    assert_equal(['conversation_id', 'generated_at', 'length', 'model', 'prompt_version', 'summary'], inbox_sorted(array_keys($row)), 'the six documented columns');
    assert_equal(10, (int)($row['length'] ?? -1), 'length is stored');
    assert_equal(\HostAgent\Services\SessionSummaryService::PROMPT_VERSION, (int)($row['prompt_version'] ?? -1), 'with the current prompt version');
    assert_equal('haiku', $row['model'] ?? null, 'model');
    assert_equal('Stored summary', $row['summary'] ?? null, 'summary');
    assert_equal($first['generated_at'] ?? 'a', (int)($row['generated_at'] ?? -1), 'and the generation time the reply carried');
    $pdo = new PDO('sqlite:' . \HostAgent\Services\Config::sessions_sqlite_path());
    $pdo->prepare('UPDATE session_summary SET prompt_version = ? WHERE conversation_id = ?')->execute([\HostAgent\Services\SessionSummaryService::PROMPT_VERSION + 1, 's-table']);
    [$fresh, $freshLog] = ss_runner('Fresh after a prompt change');
    $reply = ss_summarize(ss_row('s-table', 10), ss_entries(10), $fresh);
    assert_equal(false, $reply['cached'] ?? null, 'a row with another prompt version is a miss');
    assert_equal(1, count($freshLog->prompts), 'and the model runs');
    assert_equal(1, count(ss_cache_rows('s-table')), 'the entry is replaced, not duplicated');
    assert_equal(\HostAgent\Services\SessionSummaryService::PROMPT_VERSION, (int)(ss_cache_rows('s-table')[0]['prompt_version'] ?? -1), 'with the current prompt version again');
    assert_equal('Fresh after a prompt change', ss_cache_rows('s-table')[0]['summary'] ?? null, 'and the new summary');
});

inbox_group('a failed call leaves the earlier cached row untouched', static function (): void {
    [$runner] = ss_runner('Kept summary');
    ss_summarize(ss_row('s-keep', 10), ss_entries(10), $runner);
    $before = ss_cache_rows('s-keep');
    $failed = ss_summarize(ss_row('s-keep', 12), ss_entries(12), static fn (string $p): ?string => null);
    assert_equal(false, $failed['ok'] ?? null, 'a failing call at a longer length fails');
    $thrown = ss_summarize(ss_row('s-keep', 13), ss_entries(13), static function (string $p): ?string {
        throw new RuntimeException('timeout');
    });
    assert_equal('timeout', $thrown['reason'] ?? null, 'and so does a timeout');
    assert_equal($before, ss_cache_rows('s-keep'), 'the stored row is byte for byte what it was');
    [$never, $neverLog] = ss_runner('SHOULD NOT RUN');
    $hit = ss_summarize(ss_row('s-keep', 10), ss_entries(10), $never);
    assert_equal([true, 'Kept summary', 0], [$hit['cached'] ?? null, $hit['summary'] ?? null, count($neverLog->prompts)], 'so the old length still hits, with its summary');
});

inbox_group('failures: one reason each, nothing cached', static function (): void {
    $failed = ss_summarize(ss_row('s-fail', 8), ss_entries(8), static fn (string $p): ?string => null);
    assert_equal(false, $failed['ok'] ?? null, 'a runner that returns null: ok false');
    assert_equal('failed', $failed['reason'] ?? null, 'reason failed');
    assert_true(is_string($failed['message'] ?? null) && $failed['message'] !== '', 'with a message');
    assert_true(!array_key_exists('summary', $failed), 'and no summary');
    $empty = ss_summarize(ss_row('s-fail', 8), ss_entries(8), static fn (string $p): ?string => '');
    assert_equal([false, 'failed'], [$empty['ok'] ?? null, $empty['reason'] ?? null], 'empty output: failed');
    $timeout = ss_summarize(ss_row('s-fail', 8), ss_entries(8), static function (string $p): ?string {
        throw new RuntimeException('timeout');
    });
    assert_equal([false, 'timeout'], [$timeout['ok'] ?? null, $timeout['reason'] ?? null], 'a RuntimeException "timeout": reason timeout');
    assert_true(is_string($timeout['message'] ?? null) && $timeout['message'] !== '', 'with a message');
    $crash = ss_summarize(ss_row('s-fail', 8), ss_entries(8), static function (string $p): ?string {
        throw new RuntimeException('exec exploded');
    });
    assert_equal(false, $crash['ok'] ?? null, 'any other thrown exception: ok false');
    assert_true(in_array($crash['reason'] ?? null, SS_REASONS, true), 'with one of the Contract\'s reasons');
    [$good, $goodLog] = ss_runner('Recovered');
    $again = ss_summarize(ss_row('s-fail', 8), ss_entries(8), $good);
    assert_equal(true, $again['ok'] ?? null, 'after the failures the same call succeeds');
    assert_equal(false, $again['cached'] ?? null, 'it was not served from a cache of a failure');
    assert_equal(1, count($goodLog->prompts), 'it ran the model');
    $noBinary = ss_summarize(ss_row('s-nobin', 8), ss_entries(8), null);
    assert_equal(false, $noBinary['ok'] ?? null, 'no runner and no model binary: ok false');
    assert_equal('unavailable', $noBinary['reason'] ?? null, 'reason unavailable');
    [$later, $laterLog] = ss_runner('Later');
    assert_equal(false, ss_summarize(ss_row('s-nobin', 8), ss_entries(8), $later)['cached'] ?? null, 'and nothing was cached for it');
});

inbox_group('disabled', static function (): void {
    [$runner, $log] = ss_runner('x');
    $reply = ss_summarize(ss_row('s-off', 6), ss_entries(6), $runner, [], false);
    assert_equal([false, 'disabled'], [$reply['ok'] ?? null, $reply['reason'] ?? null], 'enabled=false: refused with reason disabled');
    assert_true(is_string($reply['message'] ?? null) && $reply['message'] !== '', 'with a message');
    assert_equal(0, count($log->prompts), 'the runner is not called');
    assert_equal('disabled', ss_summarize(ss_row('s-off', 6), ss_entries(6), null, [], false)['reason'] ?? null, 'disabled wins over a missing binary');
    assert_equal(false, ss_summarize(ss_row('s-off', 6), ss_entries(6), $runner)['cached'] ?? null, 'nothing was cached while disabled');
});

inbox_group('busy: one summary per session at a time', static function (): void {
    $inner = [];
    $outer = ss_summarize(ss_row('s-busy', 6), ss_entries(6), static function (string $p) use (&$inner): ?string {
        $inner['same'] = ss_summarize(ss_row('s-busy', 6), ss_entries(6), static fn (string $q): ?string => 'inner should not run');
        $inner['other'] = ss_summarize(ss_row('s-busy-other', 6), ss_entries(6), static fn (string $q): ?string => 'Other session summary');

        return 'Outer summary';
    });
    assert_equal(true, $outer['ok'] ?? null, 'the running summary completes');
    assert_equal('Outer summary', $outer['summary'] ?? null, 'with its own text');
    assert_equal([false, 'busy'], [$inner['same']['ok'] ?? null, $inner['same']['reason'] ?? null], 'a second one for the same session while it runs: busy');
    assert_true(is_string($inner['same']['message'] ?? null) && ($inner['same']['message'] ?? '') !== '', 'with a message');
    assert_equal(true, $inner['other']['ok'] ?? null, 'a different session is not blocked');
    assert_equal(true, ss_summarize(ss_row('s-busy', 7), ss_entries(7), static fn (string $q): ?string => 'After')['ok'] ?? null, 'the lock is released after a success');
    ss_summarize(ss_row('s-busy', 8), ss_entries(8), static fn (string $q): ?string => null);
    assert_equal(true, ss_summarize(ss_row('s-busy', 9), ss_entries(9), static fn (string $q): ?string => 'After failure')['ok'] ?? null, 'after a failure');
    ss_summarize(ss_row('s-busy', 10), ss_entries(10), static function (string $q): ?string {
        throw new RuntimeException('timeout');
    });
    assert_equal(true, ss_summarize(ss_row('s-busy', 11), ss_entries(11), static fn (string $q): ?string => 'After timeout')['ok'] ?? null, 'and after a timeout');
});

inbox_group('input: the last 40 text entries, no tool output', static function (): void {
    $entries = [];
    $line = 1;

    for ($i = 1; $i <= 45; $i++) {
        $role = $i % 2 === 1 ? 'user' : 'assistant';
        $entries[] = ['type' => $role, 'role' => $role, 'line' => $line++, 'blocks' => [['kind' => 'text', 'text' => sprintf('TXT%03dEND', $i)]]];
        $entries[] = ['type' => 'assistant', 'role' => 'assistant', 'line' => $line++, 'blocks' => [['kind' => 'tool_use', 'text' => sprintf('TOOLCALL%03dEND', $i), 'tool_name' => 'Bash']]];
        $entries[] = ['type' => 'user', 'role' => 'user', 'line' => $line++, 'blocks' => [['kind' => 'tool_result', 'text' => sprintf('TOOLOUT%03dEND', $i)]]];
    }

    [$runner, $log] = ss_runner();
    $reply = ss_summarize(ss_row('s-input', $line - 1), $entries, $runner);
    assert_equal(true, $reply['ok'] ?? null, 'the call succeeds');
    $prompt = $log->prompts[0] ?? '';

    for ($i = 6; $i <= 45; $i++) {
        if (!str_contains($prompt, sprintf('TXT%03dEND', $i))) {
            assert_true(false, sprintf('text entry %d of 45 (one of the last 40) is in the prompt', $i));
            break;
        }
    }
    assert_true(str_contains($prompt, 'TXT045END') && str_contains($prompt, 'TXT006END'), 'the last 40 text entries (6 to 45) are all in the prompt');
    assert_true(!str_contains($prompt, 'TXT005END') && !str_contains($prompt, 'TXT001END'), 'the 5 older ones are not: tool entries do not count towards the 40');
    assert_equal(0, preg_match('/TOOLCALL\d+END|TOOLOUT\d+END/', $prompt), 'no tool call and no tool output in the prompt');
    assert_equal(40, preg_match_all('/TXT\d{3}END/', $prompt), 'exactly 40 text entries');
    [$few, $fewLog] = ss_runner();
    ss_summarize(ss_row('s-input-few', 12), ss_entries(12), $few);
    assert_equal(12, preg_match_all('/MSG\d{3}END/', $fewLog->prompts[0] ?? ''), 'a short transcript is sent in full');
    $mixed = [['type' => 'assistant', 'role' => 'assistant', 'line' => 1, 'blocks' => [['kind' => 'text', 'text' => 'MIXEDTEXTEND'], ['kind' => 'tool_use', 'text' => 'MIXEDTOOLEND', 'tool_name' => 'Bash']]]];
    [$mix, $mixLog] = ss_runner();
    ss_summarize(ss_row('s-input-mixed', 1), $mixed, $mix);
    assert_true(str_contains($mixLog->prompts[0] ?? '', 'MIXEDTEXTEND') && !str_contains($mixLog->prompts[0] ?? '', 'MIXEDTOOLEND'), 'an entry with text and a tool call contributes its text only');
});

inbox_group('input: over 12000 characters the oldest whole entry goes, one entry keeps its last 12000', static function (): void {
    // "Ω " pairs, so no long unbroken run looks like a token to a redaction rule; $chars characters = $chars / 2 marks.
    $entry = static fn (string $head, int $chars, int $line, string $tail = ''): array => ['type' => 'user', 'role' => 'user', 'line' => $line, 'blocks' => [['kind' => 'text', 'text' => $head . str_repeat('Ω ', intdiv($chars, 2)) . $tail]]];
    [$runner, $log] = ss_runner();
    ss_summarize(ss_row('s-cap-1', 1), [$entry('', 10000, 1)], $runner);
    assert_equal(5000, mb_substr_count($log->prompts[0] ?? '', 'Ω'), 'a 10000 character entry is under the cap and sent whole (characters, not bytes)');

    [$runner2, $log2] = ss_runner();
    $entries = [];

    for ($i = 1; $i <= 40; $i++) {
        $entries[] = $entry(sprintf('E%02dEND ', $i), 1000, $i);
    }

    ss_summarize(ss_row('s-cap-2', 40), $entries, $runner2);
    $prompt = $log2->prompts[0] ?? '';
    preg_match_all('/E(\d\d)END/', $prompt, $found);
    $present = array_map('intval', $found[1]);
    $marks = mb_substr_count($prompt, 'Ω');
    assert_true(count($present) >= 9 && count($present) <= 12, 'about 12 of the 40 1000 character entries fit in 12000 characters (got ' . count($present) . ')');
    assert_equal(40, max($present ?: [0]), 'the newest entry is kept');
    assert_true(!in_array(1, $present, true), 'the oldest entry is dropped');
    assert_equal(range(40 - count($present) + 1, 40), $present, 'what is kept is the newest run of entries, with no gap, in order');
    assert_equal(count($present) * 500, $marks, 'and every kept entry is whole: nothing is cut inside an entry while more than one remains');

    [$runner3, $log3] = ss_runner();
    ss_summarize(ss_row('s-cap-3', 1), [$entry('HEADMARK ', 50000, 1, ' TAILMARK')], $runner3);
    $prompt3 = $log3->prompts[0] ?? '';
    $marks3 = mb_substr_count($prompt3, 'Ω');
    assert_true(str_contains($prompt3, 'TAILMARK') && !str_contains($prompt3, 'HEADMARK'), 'a single entry over the cap keeps its end and loses its start');
    assert_true($marks3 >= 5990 && $marks3 <= 6000, "and keeps its last 12000 characters (got {$marks3} marks of 2 characters)");

    [$runner4, $log4] = ss_runner();
    ss_summarize(ss_row('s-cap-4', 3), [$entry('OLDESTMARK ', 8000, 1), $entry('MIDDLEMARK ', 8000, 2), $entry('NEWESTMARK ', 8000, 3)], $runner4);
    $prompt4 = $log4->prompts[0] ?? '';
    assert_true(str_contains($prompt4, 'NEWESTMARK') && !str_contains($prompt4, 'OLDESTMARK') && !str_contains($prompt4, 'MIDDLEMARK'), 'three 8000 character entries: the two older go whole, the newest stays');
    assert_equal(4000, mb_substr_count($prompt4, 'Ω'), 'and the newest is not cut, being under the cap alone');
});

inbox_group('input: secret-shaped text is redacted', static function (): void {
    $key = 'sk-ant-' . 'api03-' . str_repeat('Ab3', 15);
    $ghp = 'ghp_' . str_repeat('Zq7', 12);
    $pem = "-----BEGIN RSA PRIVATE KEY-----\nMIIEowIBAAKCAQEAxyzSECRETBODY0123456789\n-----END RSA PRIVATE KEY-----";
    $texts = [
        "Use this key {$key} for the call",
        "My token is {$ghp} please keep it",
        "password: hunter2hunter2 is the login",
        "Authorization: Bearer abcdefghij.klmnopqrst.uvwxyz0123",
        "Here is the key file\n{$pem}\nthanks",
        "Clone https://deploy:s3cretpw@git.example.com/repo.git now",
        'Plain words about the build failing on line 4 stay',
        'the passwd: pw99x and the api_key: k3y123 and api-key: k3y456 and apikey: k3y789 and API_KEY: K3Y000 and secret=s3cr3t7 and token: t0k3n9 end',
        'then bearer sh0rt1 here',
        'run23 ' . str_repeat('a', 23) . ' stays and run24 ' . str_repeat('b', 24) . ' goes',
        'a path /home/user/www/sessioneer/tests/file.php and CAMEL_case-run+with/chars.ok=1 are runs of 24 or more',
    ];
    $entries = [];

    foreach ($texts as $i => $text) {
        $entries[] = ['type' => 'user', 'role' => 'user', 'line' => $i + 1, 'blocks' => [['kind' => 'text', 'text' => $text]]];
    }

    [$runner, $log] = ss_runner();
    ss_summarize(ss_row('s-redact', count($texts)), $entries, $runner);
    $prompt = $log->prompts[0] ?? '';
    foreach ([$key => 'an API key', $ghp => 'a GitHub token', 'hunter2hunter2' => 'a password value', 'abcdefghij.klmnopqrst.uvwxyz0123' => 'a bearer token', 'SECRETBODY0123456789' => 'a private key body', 's3cretpw' => 'a password inside a URL'] as $secret => $label) {
        assert_true(!str_contains($prompt, $secret), "{$label} never reaches the model prompt");
    }
    foreach (['pw99x' => 'a passwd value', 'k3y123' => 'an api_key value', 'k3y456' => 'an api-key value', 'k3y789' => 'an apikey value', 'K3Y000' => 'an upper-case API_KEY value', 's3cr3t7' => 'a secret value', 't0k3n9' => 'a token value', 'sh0rt1' => 'a short bearer value', str_repeat('b', 24) => 'a run of exactly 24 characters', '/home/user/www/sessioneer/tests/file.php' => 'a long path (a run of 24 or more)', 'CAMEL_case-run+with/chars.ok=1' => 'a long run using _ - + / . ='] as $secret => $label) {
        assert_true(!str_contains($prompt, (string)$secret), "{$label} never reaches the model prompt");
    }
    assert_contains(str_repeat('a', 23), $prompt, 'a run of 23 characters is left alone');
    assert_contains('Plain words about the build failing on line 4 stay', $prompt, 'ordinary text is left alone');
    assert_contains('Use this key', $prompt, 'and so is the text around a redacted secret');
});

inbox_group('input: the pending question, its options and the recorded goal', static function (): void {
    [$runner, $log] = ss_runner();
    $row = ss_row('s-extra', 6, ['blocked_reason' => 'Allow ZQPENDINGQUESTION?', 'prompt_options' => [['number' => 1, 'label' => 'ZQOPTIONONE'], ['number' => 2, 'label' => 'ZQOPTIONTWO']]]);
    ss_summarize($row, ss_entries(6), $runner, ['goal' => ['value' => 'ZQGOALTEXT ship it', 'at' => 100], 'now' => ['value' => 'ZQNOWTEXT', 'at' => 100]]);
    $prompt = $log->prompts[0] ?? '';

    foreach (['ZQPENDINGQUESTION', 'ZQOPTIONONE', 'ZQOPTIONTWO', 'ZQGOALTEXT'] as $needle) {
        assert_contains($needle, $prompt, "the prompt carries {$needle}");
    }
    [$plain, $plainLog] = ss_runner();
    ss_summarize(ss_row('s-extra-none', 6), ss_entries(6), $plain);
    assert_true(!str_contains($plainLog->prompts[0] ?? '', 'ZQ'), 'with no pending question and no goal there is nothing of either in the prompt');
});

inbox_group('input: malformed entries are skipped, not fatal', static function (): void {
    $entries = [
        ['line' => 1],
        ['line' => 2, 'role' => 'user', 'blocks' => 'not a list'],
        ['line' => 3, 'role' => 'user', 'blocks' => [['kind' => 'text']]],
        ['line' => 4, 'role' => 'user', 'blocks' => [['kind' => 'text', 'text' => ['nested']]]],
        ['line' => 5, 'role' => 'assistant', 'blocks' => [null, 'x', ['kind' => 'text', 'text' => 'VALIDSURVIVOR']]],
        'a string',
        null,
    ];
    [$runner, $log] = ss_runner();
    $reply = ss_summarize(ss_row('s-bad', 5), $entries, $runner);
    assert_true(is_array($reply) && array_key_exists('ok', $reply), 'a reply array comes back whatever the entries look like');
    assert_contains('VALIDSURVIVOR', $log->prompts[0] ?? '', 'the one valid entry is used');
});

inbox_group('output: at most 5 lines and 1200 characters', static function (): void {
    $lines = static fn (int $n): string => implode("\n", array_map(static fn (int $i): string => "Line{$i}", range(1, $n)));
    $reply = ss_summarize(ss_row('s-out-1', 5), ss_entries(5), static fn (string $p): ?string => $lines(10));
    assert_equal(true, $reply['ok'] ?? null, 'ten lines from the model is not an error');
    $summary = (string)($reply['summary'] ?? '');
    assert_true(count(explode("\n", trim($summary))) <= 5, 'but at most 5 lines are returned (' . count(explode("\n", trim($summary))) . ')');
    assert_true(str_starts_with($summary, 'Line1'), 'starting with the first line');
    assert_equal($lines(5), ss_summarize(ss_row('s-out-2', 5), ss_entries(5), static fn (string $p): ?string => $lines(5))['summary'] ?? null, 'exactly 5 lines are kept whole');
    assert_equal($lines(3), ss_summarize(ss_row('s-out-3', 5), ss_entries(5), static fn (string $p): ?string => $lines(3))['summary'] ?? null, 'and fewer are untouched');
    $long = ss_summarize(ss_row('s-out-4', 5), ss_entries(5), static fn (string $p): ?string => str_repeat('é', 3000));
    assert_equal(true, $long['ok'] ?? null, 'a 3000 character answer is not an error');
    assert_true(mb_strlen((string)($long['summary'] ?? '')) <= 1200 && mb_strlen((string)($long['summary'] ?? '')) > 0, 'but at most 1200 characters are returned');
    $exact = str_repeat('é', 1200);
    assert_equal($exact, ss_summarize(ss_row('s-out-5', 5), ss_entries(5), static fn (string $p): ?string => $exact)['summary'] ?? null, 'exactly 1200 characters are kept whole');
    $wide = implode("\n", array_fill(0, 5, str_repeat('x', 500)));
    $cut = (string)(ss_summarize(ss_row('s-out-6', 5), ss_entries(5), static fn (string $p): ?string => $wide)['summary'] ?? '');
    assert_true(mb_strlen($cut) <= 1200 && count(explode("\n", $cut)) <= 5, 'five 500 character lines meet both caps');
    $cached = ss_summarize(ss_row('s-out-6', 5), ss_entries(5), static fn (string $p): ?string => 'never');
    assert_equal($cut, $cached['summary'] ?? null, 'and the cache serves the capped text, not the raw one');
});

inbox_group('hygiene: transcript text never reaches an error message or the log', static function () use ($errorLog): void {
    $marker = 'ZZTRANSCRIPTMARKERZZ';
    $entries = [['type' => 'user', 'role' => 'user', 'line' => 1, 'blocks' => [['kind' => 'text', 'text' => "private note {$marker} end"]]]];
    $cases = [
        'a runner that returns nothing' => static fn (string $p): ?string => null,
        'a runner that throws its prompt' => static function (string $p): ?string {
            throw new RuntimeException($p);
        },
        'a timeout' => static function (string $p): ?string {
            throw new RuntimeException('timeout');
        },
        'a runner that throws a different class' => static function (string $p): ?string {
            throw new LogicException('bad: ' . $p);
        },
    ];

    foreach ($cases as $label => $runner) {
        try {
            $reply = ss_summarize(ss_row('s-hyg-' . md5($label), 1), $entries, $runner);
        } catch (\Throwable $e) {
            assert_true(false, "{$label}: the call returned a failure reply instead of throwing " . get_class($e));
            continue;
        }
        assert_equal(false, $reply['ok'] ?? null, "{$label}: ok false");
        assert_true(!str_contains((string)json_encode($reply), $marker), "{$label}: the reply holds no transcript text");
    }
    [$ok, $okLog] = ss_runner('A fine summary');
    ss_summarize(ss_row('s-hyg-ok', 1), $entries, $ok);
    clearstatcache();
    $logged = is_file($errorLog) ? (string)file_get_contents($errorLog) : '';
    assert_true(!str_contains($logged, $marker), 'and nothing of it was written to the error log, failure or success');
});

inbox_group('input: Authorization Basic and token schemes lose the credential (Contract 14.3)', static function (): void {
    $texts = [
        'before Authorization: Basic dXNlcjpwYXNz after',
        'before authorization: basic Zm9vOmJhcg== after',
        'before Authorization: token abc123def after',
        'before AUTHORIZATION: Token ghs1x2y3z after',
        'the header "Authorization: Basic Q29uZmlkZW50aWFs" and more',
        'plain token abc987xyz stays redacted too',
    ];
    $entries = [];

    foreach ($texts as $i => $text) {
        $entries[] = ['type' => 'user', 'role' => 'user', 'line' => $i + 1, 'blocks' => [['kind' => 'text', 'text' => $text]]];
    }

    [$runner, $log] = ss_runner();
    ss_summarize(ss_row('s-redact-schemes', count($texts)), $entries, $runner);
    $prompt = $log->prompts[0] ?? '';

    foreach (['dXNlcjpwYXNz' => 'a Basic credential', 'Zm9vOmJhcg==' => 'a lower-case basic credential', 'abc123def' => 'a token-scheme credential', 'ghs1x2y3z' => 'a Token-scheme credential', 'Q29uZmlkZW50aWFs' => 'a quoted Basic credential', 'abc987xyz' => 'a bare token value'] as $secret => $label) {
        assert_true(!str_contains($prompt, $secret), "{$label} never reaches the model prompt");
    }

    assert_equal([4, 4], [substr_count($prompt, 'before'), substr_count($prompt, ' after')], 'and the words around each redacted credential are kept');
});

inbox_group('input: the whole prompt is capped, not only the transcript (Contract 14.8)', static function (): void {
    // "Ω " pairs, so no long unbroken run looks like a token to a redaction rule.
    $big = static fn (string $head, int $chars): string => $head . ' ' . str_repeat('Ω ', intdiv($chars, 2));
    $options = [];

    for ($i = 1; $i <= 60; $i++) {
        $options[] = ['number' => $i, 'label' => $big("OPT{$i}", 4000)];
    }

    $row = ss_row('s-bigprompt', 30, ['blocked_reason' => $big('BIGQUESTION', 200000), 'prompt_options' => $options]);
    [$runner, $log] = ss_runner();
    $reply = ss_summarize($row, ss_entries(30), $runner, ['goal' => ['value' => $big('BIGGOAL', 200000), 'at' => 100]]);
    assert_equal(true, $reply['ok'] ?? null, 'an oversized question, option list and goal still summarize' . (($reply['ok'] ?? false) === true ? '' : ' - got ' . json_encode($reply)));
    $prompt = $log->prompts[0] ?? '';
    $length = mb_strlen($prompt);
    assert_true($length > 0 && $length <= 24000, "the prompt as a whole is capped (about 640000 characters in, {$length} out; at most 24000, twice the 12000 transcript cap)");
    [$plain, $plainLog] = ss_runner();
    ss_summarize(ss_row('s-bigprompt-plain', 30), ss_entries(30), $plain);
    assert_true(mb_strlen($plainLog->prompts[0] ?? '') > 0 && mb_strlen($plainLog->prompts[0]) <= 24000, 'a plain transcript prompt is within the same bound');
    [$small, $smallLog] = ss_runner();
    ss_summarize(ss_row('s-smallextra', 6, ['blocked_reason' => 'Allow ZQSMALLQUESTION?', 'prompt_options' => [['number' => 1, 'label' => 'ZQSMALLOPTION']]]), ss_entries(6), $small, ['goal' => ['value' => 'ZQSMALLGOAL', 'at' => 100]]);
    $text = $smallLog->prompts[0] ?? '';
    assert_true(str_contains($text, 'ZQSMALLQUESTION') && str_contains($text, 'ZQSMALLOPTION') && str_contains($text, 'ZQSMALLGOAL'), 'while a small question, option and goal are kept whole');
});

inbox_group('failures: a Throwable that is not the runner\'s RuntimeException (Contract 14.4)', static function () use ($errorLog): void {
    $marker = 'ZZERRORMESSAGEMARKERZZ';
    $entries = [['type' => 'user', 'role' => 'user', 'line' => 1, 'blocks' => [['kind' => 'text', 'text' => 'ZZTRANSCRIPTTEXTZZ here']]]];
    $throwing = static function (string $p) use ($marker): ?string {
        throw new TypeError($marker . ' ' . $p);
    };
    putenv('SESSIONEER_DEBUG=0');
    file_put_contents($errorLog, '');
    $reply = ss_summarize(ss_row('s-error', 1), $entries, $throwing);
    assert_equal([false, 'failed'], [$reply['ok'] ?? null, $reply['reason'] ?? null], 'an Error from the runner is reason failed, not an uncaught crash');
    assert_true(is_string($reply['message'] ?? null) && $reply['message'] !== '', 'with a message');
    assert_true(!str_contains((string)json_encode($reply), $marker) && !str_contains((string)json_encode($reply), 'ZZTRANSCRIPTTEXTZZ'), 'the reply holds neither the error message nor transcript text');
    clearstatcache();
    $logged = (string)file_get_contents($errorLog);
    assert_contains('TypeError', $logged, 'the error log names the exception class');
    assert_true(!str_contains($logged, $marker) && !str_contains($logged, 'ZZTRANSCRIPTTEXTZZ'), 'and holds neither its message nor any transcript text');
    [$good, $goodLog] = ss_runner('Recovered');
    assert_equal([true, 1], [ss_summarize(ss_row('s-error', 1), $entries, $good)['ok'] ?? null, count($goodLog->prompts)], 'the lock was released: the next call runs the model');

    putenv('SESSIONEER_DEBUG=1');

    try {
        file_put_contents($errorLog, '');
        $thrown = null;

        try {
            ss_summarize(ss_row('s-error-debug', 1), $entries, $throwing);
        } catch (\Throwable $e) {
            $thrown = $e;
        }

        assert_true($thrown instanceof TypeError, 'with debug on the Error is rethrown (got ' . ($thrown === null ? 'no exception' : get_class($thrown)) . ')');
        clearstatcache();
        $debugLog = (string)file_get_contents($errorLog);
        assert_true(!str_contains($debugLog, $marker) && !str_contains($debugLog, 'ZZTRANSCRIPTTEXTZZ'), 'and even then the log never gets its message or transcript text');
        $timeout = ss_summarize(ss_row('s-error-debug', 1), $entries, static function (string $p): ?string {
            throw new RuntimeException('timeout');
        });
        assert_equal([false, 'timeout'], [$timeout['ok'] ?? null, $timeout['reason'] ?? null], 'the runner\'s own expected failure is still a handled reply in debug mode');
        [$after, $afterLog] = ss_runner('After the rethrow');
        assert_equal([true, 1], [ss_summarize(ss_row('s-error-debug', 1), $entries, $after)['ok'] ?? null, count($afterLog->prompts)], 'the lock is released by a rethrow too');
    } finally {
        putenv('SESSIONEER_DEBUG');
    }
});

test_exit();
