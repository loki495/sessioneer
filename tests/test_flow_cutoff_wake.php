<?php

declare(strict_types=1);

/**
 * CutoffWake (step 3015 safety net): when a session ends on a quota/limit error and no wake exists, Sessioneer
 * schedules the reset wake itself. Written from the Contract only. Intent notes per group:
 *  - enabled(): on by default, off only for exactly '0'; live() returns exactly the documented deps;
 *  - parse_reset(): Claude's "resets <when> (<tz>)" read as the next instant strictly after the cutoff, within 8
 *    days, else null; fixed UTC instants so DST cannot move an expectation;
 *  - transcript_cutoff_from_lines(): only the newest user/assistant line decides, meta lines are skipped, and only
 *    an API error with rate_limit / 429 counts;
 *  - tick, candidates: claude/codex, with a conversation id, idle and not blocked; everything else is silent;
 *  - tick, detection: headless/Codex last_turn_error, tmux transcript dep, non-quota errors are no cutoff;
 *  - tick, outcomes: scheduled, seen, stale, receiver, existing_wake, failed (not stored, retried), no_reset, with
 *    their precedence, the stored reset preferred over the parsed one, target = max(reset, now);
 *  - tick, store: one decision per cutoff key, a cleared error forgets the row, keys differ per conversation.
 * Isolation: temp SQLite under a temp dir, every dependency injected; no tmux, atd, claude or network.
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/lib/assert.php';

set_time_limit(120);

$root = sys_get_temp_dir() . '/sessioneer-test-cutoff-wake-' . getmypid();
exec('rm -rf ' . escapeshellarg($root));
mkdir($root . '/cache', 0700, true);
foreach ([
    'HOME' => $root . '/home', 'SIDECAR_DIR' => $root . '/sidecars', 'SESSIONS_SQLITE_FILE' => $root . '/sessions.sqlite',
    'CACHE_DIR' => $root . '/cache', 'PUSH_SQLITE_FILE' => $root . '/push.sqlite', 'TMUX_SOCKET' => $root . '/tmux/socket',
    'OPENCODE_SERVE_URL' => 'http://127.0.0.1:1', 'OPENCODE_DB_PATH' => $root . '/no-opencode.db',
    'CLAUDE_HEADLESS_SOCKET' => $root . '/no-claude-manager.sock', 'CODEX_BRIDGE_SOCKET' => $root . '/no-codex-bridge.sock',
    'SOCKET_CLIENT_FAIL_FAST_IF_ABSENT' => '1', 'SESSIONEER_AGENT_SOCKET' => '', 'AT_BIN' => $root . '/no-at',
] as $key => $value) {
    putenv("{$key}={$value}");
}
putenv('FLOW_CUTOFF_WAKE_ENABLED');
register_shutdown_function(static fn () => exec('rm -rf ' . escapeshellarg($root)));

require_once dirname(__DIR__) . '/host-agent/lib/Sessions.php';

use HostAgent\Services\Config;
use HostAgent\SessionFlow\CutoffWake;
use HostAgent\Stores\CutoffWakeStore;

if (!str_starts_with(Config::sessions_sqlite_path(), $root . '/')) {
    fwrite(STDERR, "REFUSING TO RUN: sessions database is not isolated\n");
    exit(1);
}

set_error_handler(static fn (int $no, string $msg): bool => (bool)preg_match('/Undefined array key|offset on null|Undefined variable/', $msg));

// ---- push_trigger.php wiring (source level: the script exits and sends pushes, so it is not run) ----
$src = (string)file_get_contents(dirname(__DIR__) . '/host-agent/push_trigger.php');
$posParent = strpos($src, 'ParentNotifyService::tick(');
$posCutoff = strpos($src, 'CutoffWake::tick(');
$posExit = strpos($src, 'PushDeliveryService::push_configured()');
assert_true($posCutoff !== false, 'push_trigger: runs CutoffWake::tick');
assert_true($posCutoff !== false && $posParent !== false && $posCutoff > $posParent, 'push_trigger: the cutoff pass runs after the parent-notice pass');
assert_true($posCutoff !== false && $posExit !== false && $posCutoff < $posExit, 'push_trigger: the cutoff pass runs before the push_configured() exit');
assert_true(str_contains($src, 'CutoffWake::enabled()'), 'push_trigger: gated by CutoffWake::enabled()');
assert_true(str_contains($src, "\$crashed('cutoff wake'"), 'push_trigger: a crash is reported through $crashed(\'cutoff wake\', $e)');
if ($posCutoff !== false) {
    $before = substr($src, max(0, $posCutoff - 400), 400);
    assert_true(str_contains($before, 'listingOk') || str_contains($before, 'enabled()'), 'push_trigger: the pass sits behind the listing-ok and enabled gates');
}

assert_true(class_exists(CutoffWake::class), 'CutoffWake class exists');
assert_true(class_exists(CutoffWakeStore::class), 'CutoffWakeStore class exists');
if (!class_exists(CutoffWake::class) || !class_exists(CutoffWakeStore::class)) {
    test_exit();
}

$utc = new DateTimeZone('UTC');
$ts = static fn (string $s): int => (new DateTimeImmutable($s, $utc))->getTimestamp();

// ---- enabled() and live() ----
assert_equal(true, CutoffWake::enabled(), 'enabled: on by default');
foreach (['1' => true, '0' => false, '' => true, 'false' => true, 'off' => true, ' 0' => true, '00' => true] as $value => $expected) {
    putenv('FLOW_CUTOFF_WAKE_ENABLED=' . $value);
    assert_equal($expected, CutoffWake::enabled(), 'enabled: FLOW_CUTOFF_WAKE_ENABLED=' . var_export((string)$value, true));
}
putenv('FLOW_CUTOFF_WAKE_ENABLED');

$live = CutoffWake::live();
$keys = ['now', 'status_at', 'transcript_cutoff', 'receiver', 'pending_wakes', 'stored_reset', 'schedule', 'max_age_minutes', 'timezone', 'log'];
$sorted = array_keys($live);
sort($sorted);
$expectedKeys = $keys;
sort($expectedKeys);
assert_equal($expectedKeys, $sorted, 'live: exactly the documented dependency keys');
assert_true(is_int($live['now'] ?? null) && abs($live['now'] - time()) < 5, 'live: now is the current time');
assert_equal(720, $live['max_age_minutes'] ?? null, 'live: max age defaults to 720 minutes');
assert_true(is_string($live['timezone'] ?? null) && ($live['timezone'] ?? '') !== '', 'live: timezone is a non-empty string');
foreach (['status_at', 'transcript_cutoff', 'receiver', 'pending_wakes', 'stored_reset', 'schedule', 'log'] as $k) {
    assert_true(is_callable($live[$k] ?? null), "live: {$k} is callable");
}
putenv('FLOW_CUTOFF_WAKE_MAX_AGE_MINUTES=90');
assert_equal(90, CutoffWake::live()['max_age_minutes'] ?? null, 'live: max age follows FLOW_CUTOFF_WAKE_MAX_AGE_MINUTES');
putenv('FLOW_CUTOFF_WAKE_MAX_AGE_MINUTES');

// ---- parse_reset() ----
$at = $ts('2026-12-20T21:05:11Z'); // 13:05:11 in Los Angeles (PST)
$LA = 'America/Los_Angeles';
$parse = static fn (string $text, int $when = 0, string $tz = 'UTC'): ?int => CutoffWake::parse_reset($text, $when ?: $GLOBALS['at'], $tz);

assert_equal($ts('2026-12-20T21:40:00Z'), $parse("You've hit your 5-hour limit · resets 1:40pm ({$LA})"), 'parse: time later the same day');
assert_equal($ts('2026-12-21T19:00:00Z'), $parse("You've hit your limit · resets 11am ({$LA})"), 'parse: earlier time (11am, no minutes) is the next day');
assert_equal($ts('2026-12-21T21:05:00Z'), $parse("limit · resets 1:05pm ({$LA})"), 'parse: a time just before at is the next day');
assert_equal($ts('2026-12-21T21:40:00Z'), $parse("limit · resets 1:40pm ({$LA})", $ts('2026-12-20T21:40:00Z')), 'parse: a time equal to at is not strictly after, so the next day');
assert_equal($ts('2026-12-23T17:00:00Z'), $parse("limit · resets Dec 23, 9am ({$LA})"), 'parse: date form with a comma');
assert_equal($ts('2026-12-23T17:00:00Z'), $parse("limit · resets Dec 23 9am ({$LA})"), 'parse: date form without a comma');
assert_equal($ts('2026-12-23T17:30:00Z'), $parse("limit · resets Dec 23, 9:30am ({$LA})"), 'parse: date form with minutes');
assert_equal($ts('2026-12-20T23:00:00Z'), $parse('limit · resets 11pm (Europe/London)'), 'parse: another zone (Europe/London)');
assert_equal($ts('2026-12-21T21:00:00Z'), $parse('limit · resets 9pm (Europe/London)'), 'parse: Europe/London earlier time is the next day');
assert_equal($ts('2027-01-02T17:00:00Z'), $parse("limit · resets Jan 2, 9am ({$LA})", $ts('2026-12-30T12:00:00Z')), 'parse: a date past year end uses next year');
assert_equal($ts('2026-12-27T17:00:00Z'), $parse("limit · resets Dec 27, 9am ({$LA})"), 'parse: seven days ahead is accepted');
assert_equal(null, $parse("limit · resets Dec 31, 9am ({$LA})"), 'parse: eleven days ahead is null');
assert_equal(null, $parse("limit · resets Jan 15, 9am ({$LA})"), 'parse: far ahead is null');
assert_equal($ts('2026-12-21T20:00:00Z'), CutoffWake::parse_reset('limit · resets 3pm', $at, 'America/New_York'), 'parse: no zone in the text uses the default zone');
assert_equal(null, $parse('something went wrong'), 'parse: garbage is null');
assert_equal(null, $parse(''), 'parse: empty text is null');
assert_equal(null, $parse('Codex quota reached. Try again after your usage limit resets.'), 'parse: Codex text is null');
assert_equal(null, $parse("limit · resets 25:99pm ({$LA})"), 'parse: an impossible time is null');

// ---- transcript_cutoff_from_lines() ----
$errLine = static fn (string $uuid = 'uuid-err-1', string $time = '2026-12-20T21:05:11.123Z', array $over = []): string => json_encode(array_replace([
    'type' => 'assistant', 'uuid' => $uuid, 'timestamp' => $time, 'isApiErrorMessage' => true, 'error' => 'rate_limit', 'apiErrorStatus' => 429,
    'message' => ['model' => '<synthetic>', 'role' => 'assistant', 'stop_reason' => 'stop_sequence', 'content' => [['type' => 'text', 'text' => "You've hit your 5-hour limit · resets 1:40pm ({$LA})"]]],
], $over));
$line = static fn (array $o): string => json_encode($o);
$user = $line(['type' => 'user', 'uuid' => 'u1', 'timestamp' => '2026-12-20T21:06:00.000Z', 'message' => ['role' => 'user', 'content' => 'continue']]);
$okAssistant = $line(['type' => 'assistant', 'uuid' => 'a1', 'timestamp' => '2026-12-20T21:00:00.000Z', 'message' => ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'done']]]]);
$helper = static fn (array $lines): ?array => CutoffWake::transcript_cutoff_from_lines($lines);

$r = $helper([$okAssistant, $errLine()]);
assert_equal('uuid-err-1', $r['key'] ?? null, 'transcript: key is the uuid');
assert_equal("You've hit your 5-hour limit · resets 1:40pm ({$LA})", $r['text'] ?? null, 'transcript: text is the message text');
assert_equal($ts('2026-12-20T21:05:11Z'), $r['at'] ?? null, 'transcript: at is the timestamp as a unix int');
assert_equal(null, $helper([$errLine(), $user]), 'transcript: a later user message means no cutoff');
assert_equal(null, $helper([$errLine(), $okAssistant]), 'transcript: a later normal assistant line means no cutoff');
$metaLines = [$line(['type' => 'system', 'subtype' => 'x']), $line(['type' => 'file-history-snapshot']), $line(['type' => 'summary', 'summary' => 's']), ''];
$r = $helper(array_merge([$user, $errLine()], $metaLines));
assert_equal('uuid-err-1', $r['key'] ?? null, 'transcript: meta lines after the error line are skipped');
assert_equal(null, $helper($metaLines), 'transcript: only meta lines is no cutoff');
assert_equal(null, $helper([]), 'transcript: no lines is no cutoff');
assert_equal('uuid-429', $helper([$errLine('uuid-429', '2026-12-20T21:05:11.123Z', ['error' => 'unknown'])])['key'] ?? null, 'transcript: apiErrorStatus 429 alone is a cutoff');
assert_equal('uuid-rl', $helper([$errLine('uuid-rl', '2026-12-20T21:05:11.123Z', ['apiErrorStatus' => 500])])['key'] ?? null, 'transcript: error rate_limit alone is a cutoff');
assert_equal(null, $helper([$errLine('x', '2026-12-20T21:05:11.123Z', ['error' => 'server_error', 'apiErrorStatus' => 500])]), 'transcript: a 500 API error is no cutoff');
assert_equal(null, $helper([$errLine('x', '2026-12-20T21:05:11.123Z', ['isApiErrorMessage' => false])]), 'transcript: rate_limit without isApiErrorMessage is no cutoff');
assert_equal(null, $helper([$errLine('x', '2026-12-20T21:05:11.123Z', ['isApiErrorMessage' => 'true'])]), 'transcript: isApiErrorMessage must be boolean true');
$noUuid = json_decode($errLine(), true);
unset($noUuid['uuid']);
$r = $helper([$line($noUuid)]);
assert_true(is_string($r['key'] ?? null) && ($r['key'] ?? '') !== '', 'transcript: no uuid falls back to a non-empty key');
assert_true(str_contains((string)($r['key'] ?? ''), '2026-12-20T21:05:11.123Z') && str_contains((string)($r['key'] ?? ''), 'limit'), 'transcript: the fallback key is timestamp plus text');
assert_equal(null, $helper(['not json {', $user]), 'transcript: garbage lines do not make a cutoff');

// ---- tick ----
$NOW = $ts('2026-12-20T21:10:00Z');
$CONV = 0;
$conv = static function () use (&$CONV): string {
    return 'conv-' . (++$CONV);
};
// The pattern (EndStateService::QUOTA_PATTERN) matches "weekly limit", not "5-hour limit"; a 5-hour text reaches
// the tick only through the transcript dependency.
$LIMIT = "You've hit your weekly limit · resets 1:40pm ({$LA})";
$TLIMIT = "You've hit your 5-hour limit · resets 1:40pm ({$LA})";
$CODEX = 'Codex quota reached. Try again after your usage limit resets.';

$row = static fn (string $name, string $conversation, array $over = []): array => array_replace([
    'name' => $name, 'agent' => 'claude', 'agent_session_id' => $conversation, 'runtime' => 'headless', 'profile' => 'personal',
    'working' => false, 'blocked_reason' => null, 'last_turn_error' => $LIMIT,
], $over);

/** Runs one tick with recording deps; $o overrides any dep. Returns [outcomes, calls]. */
$run = static function (array $rows, array $o = []) use ($NOW): array {
    $calls = ['schedule' => [], 'pending' => [], 'log' => [], 'transcript' => [], 'receiver' => []];
    $deps = array_replace([
        'now' => $NOW,
        'status_at' => static fn (string $n): ?int => $NOW - 60,
        'transcript_cutoff' => static function (array $r) use (&$calls): ?array {
            $calls['transcript'][] = $r['name'];

            return null;
        },
        'receiver' => static function (string $n) use (&$calls): ?string {
            $calls['receiver'][] = $n;

            return null;
        },
        'pending_wakes' => static function (string $c) use (&$calls): ?int {
            $calls['pending'][] = $c;

            return 0;
        },
        'stored_reset' => static fn (string $n): ?int => null,
        'schedule' => static function (string $n, int $target) use (&$calls): array {
            $calls['schedule'][] = [$n, $target];

            return ['ok' => true, 'job' => 700 + count($calls['schedule']), 'at' => $target + 60];
        },
        'max_age_minutes' => 720,
        'timezone' => 'UTC',
        'log' => static function (string $m) use (&$calls): void {
            $calls['log'][] = $m;
        },
    ], $o);
    // Overridden recorders must keep recording: wrap the schedule/pending closures the caller replaced.
    foreach (['schedule' => 'schedule', 'pending_wakes' => 'pending'] as $dep => $bucket) {
        if (isset($o[$dep])) {
            $inner = $o[$dep];
            $deps[$dep] = static function (...$args) use ($inner, &$calls, $bucket) {
                $calls[$bucket][] = $args;

                return $inner(...$args);
            };
        }
    }
    if (isset($o['log'])) {
        $inner = $o['log'];
        $deps['log'] = static function (string $m) use ($inner, &$calls): void {
            $calls['log'][] = $m;
            $inner($m);
        };
    }

    return [CutoffWake::tick($rows, $deps), $calls];
};
$key = static fn (string $conversation, string $text): string => hash('sha256', $conversation . "\n" . $text);
$rowFor = static fn (string $c): ?array => CutoffWakeStore::get($c);

// Headless claude error: scheduled at the parsed reset
$c = $conv();
[$out, $calls] = $run([$row('claude-headless-a', $c)]);
$resetLA = $ts('2026-12-20T21:40:00Z') ; // 1:40pm LA, after NOW (21:10Z)
assert_equal(['claude-headless-a' => 'scheduled'], $out, 'tick: a headless quota error with no wake is scheduled');
assert_equal([['claude-headless-a', $resetLA]], $calls['schedule'], 'tick: scheduled for the parsed reset (status_at is now-60, so 21:05 -> 1:40pm LA is 21:40Z)');
$s = $rowFor($c);
assert_equal(['claude-headless-a', $key($c, $LIMIT), 'scheduled', 701, $resetLA + 60], [$s['session_name'] ?? null, $s['cutoff_key'] ?? null, $s['outcome'] ?? null, $s['job'] ?? null, $s['at'] ?? null], 'tick: stored with session, key = sha256(conversation, newline, error text), outcome, job and at');
assert_equal([], $calls['transcript'], 'tick: a headless row never reads the transcript');

// Second tick on the same cutoff
[$out, $calls] = $run([$row('claude-headless-a', $c)]);
assert_equal(['claude-headless-a' => 'seen'], $out, 'tick: the same cutoff again is seen');
assert_equal([], $calls['schedule'], 'tick: seen schedules nothing');
assert_equal('scheduled', $rowFor($c)['outcome'] ?? null, 'tick: seen leaves the stored row alone (outcome still scheduled)');
assert_equal(701, $rowFor($c)['job'] ?? null, 'tick: seen leaves the stored job alone');

// Error cleared forgets; same text again schedules again
[$out, $calls] = $run([$row('claude-headless-a', $c, ['last_turn_error' => null])]);
assert_equal([], $out, 'tick: no error gives no outcome');
assert_equal(null, $rowFor($c), 'tick: a cleared error forgets the stored row');
[$out, $calls] = $run([$row('claude-headless-a', $c)]);
assert_equal(['claude-headless-a' => 'scheduled'], $out, 'tick: the same text after a clear is a new cutoff and schedules again');
assert_equal(1, count($calls['schedule']), 'tick: exactly one schedule call after the clear');

// Two ticks, one schedule call overall
$c = $conv();
$total = 0;
foreach ([1, 2] as $i) {
    [$out, $calls] = $run([$row('claude-headless-b', $c)]);
    $total += count($calls['schedule']);
}
assert_equal(1, $total, 'tick: two ticks on one cutoff make exactly one schedule call');

// Different text on the same conversation is a different key
[$out, $calls] = $run([$row('claude-headless-b', $c, ['last_turn_error' => "You've hit your weekly limit · resets Dec 23, 9am ({$LA})"])]);
assert_equal(['claude-headless-b' => 'scheduled'], $out, 'tick: a different limit text on the same conversation is a new cutoff');

// Key differs per conversation
$c1 = $conv();
$c2 = $conv();
[$out, $calls] = $run([$row('claude-headless-c1', $c1), $row('claude-headless-c2', $c2)]);
assert_equal(['claude-headless-c1' => 'scheduled', 'claude-headless-c2' => 'scheduled'], $out, 'tick: two rows with the same text both schedule');
assert_equal(2, count($calls['schedule']), 'tick: two schedule calls for two conversations');
assert_true(($rowFor($c1)['cutoff_key'] ?? 'a') !== ($rowFor($c2)['cutoff_key'] ?? 'a'), 'tick: the cutoff key differs per conversation');

// Codex
$c = $conv();
[$out, $calls] = $run([$row('codex-1', $c, ['agent' => 'codex', 'runtime' => 'headless', 'last_turn_error' => $CODEX])], ['stored_reset' => static fn (string $n): ?int => $GLOBALS['NOW'] + 3600]);
assert_equal(['codex-1' => 'scheduled'], $out, 'tick: a Codex quota error with a stored reset is scheduled');
assert_equal([['codex-1', $NOW + 3600]], $calls['schedule'], 'tick: Codex target is the stored reset');
$c = $conv();
[$out, $calls] = $run([$row('codex-2', $c, ['agent' => 'codex', 'last_turn_error' => $CODEX])]);
assert_equal(['codex-2' => 'no_reset'], $out, 'tick: a Codex error with no stored reset is no_reset (the text has none)');
assert_equal([], $calls['schedule'], 'tick: no_reset schedules nothing');
assert_true(count($calls['log']) >= 1, 'tick: no_reset is logged');
assert_equal('no_reset', $rowFor($c)['outcome'] ?? null, 'tick: no_reset is stored');
assert_true(array_key_exists('job', $rowFor($c) ?? []) && $rowFor($c)['job'] === null, 'tick: no_reset stores no job');
[$out] = $run([$row('codex-2', $c, ['agent' => 'codex', 'last_turn_error' => $CODEX])]);
assert_equal(['codex-2' => 'seen'], $out, 'tick: no_reset is not decided twice');
$c = $conv();
[$out, $calls] = $run([$row('codex-3', $c, ['agent' => 'codex', 'runtime' => 'tmux'])]);
assert_equal([], $calls['transcript'], 'tick: a Codex row never reads a Claude transcript');

// Stored reset preferred over parsed text; target is now when the reset is past
$c = $conv();
[$out, $calls] = $run([$row('claude-headless-d', $c)], ['stored_reset' => static fn (string $n): ?int => $GLOBALS['NOW'] + 7200]);
assert_equal([['claude-headless-d', $NOW + 7200]], $calls['schedule'], 'tick: the stored reset is preferred over the parsed text');
$c = $conv();
[$out, $calls] = $run([$row('claude-headless-e', $c)], ['stored_reset' => static fn (string $n): ?int => $GLOBALS['NOW'] - 600]);
assert_equal([['claude-headless-e', $NOW]], $calls['schedule'], 'tick: a reset already past targets now');
$c = $conv();
[$out, $calls] = $run([$row('claude-headless-e2', $c, ['last_turn_error' => "weekly limit · resets 1:00pm ({$LA})"])], ['status_at' => static fn (string $n): ?int => $GLOBALS['NOW'] - 3600 * 2 - 30]);
assert_equal([['claude-headless-e2', $NOW]], $calls['schedule'], 'tick: that parsed reset (21:00Z) is past, so the target is now');
assert_true(($calls['schedule'][0][1] ?? 0) >= $NOW, 'tick: a parsed reset never targets earlier than now');

// status_at null falls back to now
$c = $conv();
[$out, $calls] = $run([$row('claude-headless-f', $c)], ['status_at' => static fn (string $n): ?int => null]);
assert_equal(['claude-headless-f' => 'scheduled'], $out, 'tick: a missing status time falls back to now');
assert_equal([['claude-headless-f', $ts('2026-12-20T21:40:00Z')]], $calls['schedule'], 'tick: the parse is relative to now when there is no status time');

// Stale
$c = $conv();
[$out, $calls] = $run([$row('claude-headless-g', $c)], ['status_at' => static fn (string $n): ?int => $GLOBALS['NOW'] - 721 * 60]);
assert_equal(['claude-headless-g' => 'stale'], $out, 'tick: a cutoff older than the max age is stale');
assert_equal([], $calls['schedule'], 'tick: stale schedules nothing');
assert_equal('stale', $rowFor($c)['outcome'] ?? null, 'tick: stale is stored');
$c = $conv();
[$out] = $run([$row('claude-headless-g2', $c)], ['status_at' => static fn (string $n): ?int => $GLOBALS['NOW'] - 719 * 60, 'stored_reset' => static fn (string $n): ?int => $GLOBALS['NOW'] + 60]);
assert_equal(['claude-headless-g2' => 'scheduled'], $out, 'tick: a cutoff just inside the max age is not stale');
$c = $conv();
[$out] = $run([$row('claude-headless-g3', $c)], ['status_at' => static fn (string $n): ?int => $GLOBALS['NOW'] - 100 * 60, 'max_age_minutes' => 60]);
assert_equal(['claude-headless-g3' => 'stale'], $out, 'tick: the max age comes from the deps');

// Receiver
$c = $conv();
[$out, $calls] = $run([$row('claude-headless-h', $c)], ['receiver' => static fn (string $n): ?string => 'claude-headless-next']);
assert_equal(['claude-headless-h' => 'receiver'], $out, 'tick: a rotated session is receiver');
assert_equal([], $calls['schedule'], 'tick: receiver schedules nothing');
assert_equal('receiver', $rowFor($c)['outcome'] ?? null, 'tick: receiver is stored');
$c = $conv();
[$out] = $run([$row('claude-headless-h2', $c)], ['receiver' => static fn (string $n): ?string => '']);
assert_equal(['claude-headless-h2' => 'scheduled'], $out, 'tick: an empty rotated_to is not a receiver');

// Existing wake
$c = $conv();
[$out, $calls] = $run([$row('claude-headless-i', $c)], ['pending_wakes' => static fn (string $x): ?int => 1]);
assert_equal(['claude-headless-i' => 'existing_wake'], $out, 'tick: a pending wake for the conversation is existing_wake');
assert_equal([], $calls['schedule'], 'tick: existing_wake schedules nothing');
assert_equal('existing_wake', $rowFor($c)['outcome'] ?? null, 'tick: existing_wake is stored');
assert_equal($c, $calls['pending'][0][0] ?? null, 'tick: pending_wakes is asked about the conversation id');
$c = $conv();
[$out, $calls] = $run([$row('claude-headless-i2', $c)], ['pending_wakes' => static fn (string $x): ?int => 3]);
assert_equal(['claude-headless-i2' => 'existing_wake'], $out, 'tick: more than one pending wake is still existing_wake');

// Failed: unreadable queue, not stored, retried
$c = $conv();
[$out, $calls] = $run([$row('claude-headless-j', $c)], ['pending_wakes' => static fn (string $x): ?int => null]);
assert_equal(['claude-headless-j' => 'failed'], $out, 'tick: an unreadable at queue is failed');
assert_equal([], $calls['schedule'], 'tick: failed (queue) schedules nothing');
assert_true(count($calls['log']) >= 1, 'tick: failed (queue) is logged');
assert_equal(null, $rowFor($c), 'tick: failed (queue) is not stored');
[$out, $calls] = $run([$row('claude-headless-j', $c)]);
assert_equal(['claude-headless-j' => 'scheduled'], $out, 'tick: the next tick retries after a failed queue read');

// Failed: schedule refused
$c = $conv();
[$out, $calls] = $run([$row('claude-headless-k', $c)], ['schedule' => static fn (string $n, int $t): array => ['ok' => false, 'message' => 'atd is down']]);
assert_equal(['claude-headless-k' => 'failed'], $out, 'tick: a refused schedule is failed');
assert_equal(1, count($calls['schedule']), 'tick: the schedule was tried once');
assert_true(count($calls['log']) >= 1, 'tick: failed (schedule) is logged');
assert_equal(null, $rowFor($c), 'tick: failed (schedule) is not stored');
[$out, $calls] = $run([$row('claude-headless-k', $c)]);
assert_equal(['claude-headless-k' => 'scheduled'], $out, 'tick: the next tick retries after a refused schedule');

// Precedence
$c = $conv();
$run([$row('claude-headless-l', $c, ['last_turn_error' => $LIMIT])], ['status_at' => static fn (string $n): ?int => $GLOBALS['NOW'] - 721 * 60]);
[$out] = $run([$row('claude-headless-l', $c)], ['status_at' => static fn (string $n): ?int => $GLOBALS['NOW'] - 721 * 60, 'pending_wakes' => static fn (string $x): ?int => 1]);
assert_equal(['claude-headless-l' => 'seen'], $out, 'precedence: seen beats stale and existing_wake');
$c = $conv();
[$out] = $run([$row('claude-headless-m', $c)], ['status_at' => static fn (string $n): ?int => $GLOBALS['NOW'] - 721 * 60, 'receiver' => static fn (string $n): ?string => 'x']);
assert_equal(['claude-headless-m' => 'stale'], $out, 'precedence: stale beats receiver');
$c = $conv();
[$out, $calls] = $run([$row('claude-headless-n', $c)], ['receiver' => static fn (string $n): ?string => 'x', 'pending_wakes' => static fn (string $x): ?int => null]);
assert_equal(['claude-headless-n' => 'receiver'], $out, 'precedence: receiver beats a failed queue read');
$c = $conv();
[$out] = $run([$row('claude-headless-o', $c, ['agent' => 'codex', 'last_turn_error' => $CODEX])], ['pending_wakes' => static fn (string $x): ?int => 1]);
assert_equal(['claude-headless-o' => 'existing_wake'], $out, 'precedence: existing_wake beats no_reset');

// tmux transcript detection
$c = $conv();
$tcut = ['key' => 'uuid-err-1', 'text' => $TLIMIT, 'at' => $ts('2026-12-20T21:05:11Z')];
$GLOBALS['tcut'] = $tcut;
[$out, $calls] = $run([$row('cc-t1', $c, ['runtime' => 'tmux', 'last_turn_error' => null])], ['transcript_cutoff' => static fn (array $r): ?array => $GLOBALS['tcut']]);
assert_equal(['cc-t1' => 'scheduled'], $out, 'tick: a tmux transcript rate_limit line is a cutoff');
assert_equal([['cc-t1', $ts('2026-12-20T21:40:00Z')]], $calls['schedule'], 'tick: the transcript text and time give the reset');
assert_equal($key($c, 'uuid-err-1'), $rowFor($c)['cutoff_key'] ?? null, 'tick: the key uses the transcript key, not the text');
[$out] = $run([$row('cc-t1', $c, ['runtime' => 'tmux', 'last_turn_error' => null])], ['transcript_cutoff' => static fn (array $r): ?array => $GLOBALS['tcut']]);
assert_equal(['cc-t1' => 'seen'], $out, 'tick: the same transcript cutoff is seen');
$GLOBALS['tcut'] = ['key' => 'uuid-err-2'] + $tcut;
[$out] = $run([$row('cc-t1', $c, ['runtime' => 'tmux', 'last_turn_error' => null])], ['transcript_cutoff' => static fn (array $r): ?array => $GLOBALS['tcut']]);
assert_equal(['cc-t1' => 'scheduled'], $out, 'tick: a new transcript error line is a new cutoff');
$GLOBALS['tcut'] = null;
[$out] = $run([$row('cc-t1', $c, ['runtime' => 'tmux', 'last_turn_error' => null])], ['transcript_cutoff' => static fn (array $r): ?array => $GLOBALS['tcut']]);
assert_equal([], $out, 'tick: a transcript with a later user message is no cutoff');
assert_equal(null, $rowFor($c), 'tick: no transcript cutoff forgets the row');
$c = $conv();
$GLOBALS['tcut'] = ['key' => 'old', 'text' => $TLIMIT, 'at' => $NOW - 721 * 60];
[$out] = $run([$row('cc-t2', $c, ['runtime' => 'tmux', 'last_turn_error' => null])], ['transcript_cutoff' => static fn (array $r): ?array => $GLOBALS['tcut']]);
assert_equal(['cc-t2' => 'stale'], $out, 'tick: the transcript time decides staleness');
$c = $conv();
$GLOBALS['tcut'] = $tcut;
[$out, $calls] = $run([$row('cc-t3', $c, ['runtime' => 'tmux', 'last_turn_error' => $LIMIT])], ['transcript_cutoff' => static fn (array $r): ?array => $GLOBALS['tcut']]);
assert_equal($key($c, $LIMIT), $rowFor($c)['cutoff_key'] ?? null, 'tick: a quota last_turn_error wins over the transcript');
assert_equal([], $calls['transcript'], 'tick: the transcript is not read when the error already matches');

// Not a cutoff
$c = $conv();
foreach (['Fable 5.2 requires usage credits. Switch to another model, or manage usage credits at https://claude.ai/settings/usage?from=cc_cli_limit_message, to continue.', 'API Error: 500 Internal server error'] as $i => $text) {
    [$out, $calls] = $run([$row('claude-headless-p' . $i, $c, ['last_turn_error' => $text])]);
    assert_equal([], $out, 'tick: a non-quota error is no cutoff (' . substr($text, 0, 20) . ')');
    assert_equal(null, $rowFor($c), 'tick: a non-quota error stores nothing');
    assert_equal([], $calls['schedule'], 'tick: a non-quota error schedules nothing');
}

// Amendment 1: the widened pattern makes real Claude headless cutoff texts cutoffs
foreach (['claude-headless-w5' => $TLIMIT, 'claude-headless-w6' => "You've hit your limit · resets 11am ({$LA})"] as $name => $text) {
    $c = $conv();
    [$out, $calls] = $run([$row($name, $c, ['last_turn_error' => $text])]);
    assert_equal([$name => 'scheduled'], $out, "tick: a headless error \"" . substr($text, 0, 30) . "\" is a cutoff and is scheduled");
    assert_equal($key($c, $text), $rowFor($c)['cutoff_key'] ?? null, 'tick: its key is built from the error text');
}

// Amendment 2: a non-empty non-quota error blocks the transcript path
$c = $conv();
$GLOBALS['tcut'] = $tcut;
[$out, $calls] = $run([$row('cc-t4', $c, ['runtime' => 'tmux', 'last_turn_error' => 'API Error: 500 Internal server error'])], ['transcript_cutoff' => static function (array $r) use (&$calls): ?array {
    $GLOBALS['tcutCalled'] = true;

    return $GLOBALS['tcut'];
}]);
assert_equal([], $out, 'tick: a tmux row with a non-quota error has no outcome even if the transcript would show a cutoff');
assert_equal(null, $rowFor($c), 'tick: and writes no store row');
assert_equal([], $calls['schedule'], 'tick: and schedules nothing');
assert_true(!isset($GLOBALS['tcutCalled']), 'tick: and never calls the transcript_cutoff dep');

// Non-candidates, even with a quota error
$c = $conv();
foreach ([
    'working' => ['working' => true],
    'blocked' => ['blocked_reason' => 'Allow Bash?'],
    'opencode' => ['agent' => 'opencode'],
    'antigravity' => ['agent' => 'antigravity'],
    'ollama' => ['agent' => 'ollama'],
    'no conversation' => ['agent_session_id' => ''],
    'null conversation' => ['agent_session_id' => null],
] as $label => $over) {
    [$out, $calls] = $run([$row('skip-' . str_replace(' ', '-', $label), $c, $over)]);
    assert_equal([], $out, "tick: a {$label} row is skipped silently");
    assert_equal([], $calls['schedule'], "tick: a {$label} row schedules nothing");
    assert_equal(null, $rowFor($c), "tick: a {$label} row writes no store row");
    assert_equal([], $calls['pending'], "tick: a {$label} row does not read the queue");
}
// A skipped (working) row leaves an existing stored decision alone
$c = $conv();
$run([$row('claude-headless-q', $c)]);
$run([$row('claude-headless-q', $c, ['working' => true, 'last_turn_error' => null])]);
assert_equal('scheduled', $rowFor($c)['outcome'] ?? null, 'tick: a working row does not forget the stored decision');

// Mixed batch
$ca = $conv();
$cb = $conv();
$cc = $conv();
[$out] = $run([$row('mix-a', $ca), $row('mix-b', $cb, ['last_turn_error' => null]), $row('mix-c', $cc, ['working' => true])]);
assert_equal(['mix-a' => 'scheduled'], $out, 'tick: the result lists only the rows it decided on');
[$out] = $run([]);
assert_equal([], $out, 'tick: no rows, no outcomes');

test_exit();
