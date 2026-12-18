<?php

declare(strict_types=1);

/**
 * HostAgent\Services\FormatBypassLog: the reader behind the Sessioneer display of the stop gate's bypass log
 * (rule 1226, `Format: plain (<reason>)`). Written before the implementation, from the Contract only. Interface assumed:
 *   new FormatBypassLog(?string $path = null)   $path null: the FORMAT_BYPASS_LOG env var if set and non-empty, else
 *                                               FormatBypassLog::default_path()
 *   FormatBypassLog::default_path(): string     $HOME/.local/state/stop-gate/format-bypass.jsonl, HOME read from the
 *                                               environment at call time (the tests point it at a temp dir)
 *   FormatBypassLog::recent(int $limit = 50): list<array<string, mixed>>
 *                                               the newest $limit entries, newest first; each is the decoded JSON
 *                                               object (keys time, session, lines, reason, accepted) with extra keys kept
 * The file is JSON lines, appended oldest first. A reader never throws and never writes.
 * Intent notes per group:
 *  - entries: order, limit, all fields passed through, accepted and refused entries both listed;
 *  - sad paths: missing file, empty file, blank lines, malformed JSON, JSON that is not an object, a directory in place
 *    of the file, a half-written last line;
 *  - path: explicit path, env override, default under HOME; no file is created by reading.
 * Assumptions where the Contract is silent: a limit of 0 or less returns an empty list; lines that are valid JSON
 * objects are kept even when a field is missing.
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/lib/inbox.php';

use HostAgent\Services\FormatBypassLog;

$tmp = sys_get_temp_dir() . '/sessioneer-test-bypass-' . bin2hex(random_bytes(4));
mkdir($tmp, 0700, true);
register_shutdown_function(static fn () => exec('rm -rf ' . escapeshellarg($tmp)));

function bl_entry(int $n, bool $accepted = true): array
{
    return ['time' => '2026-12-16T10:' . sprintf('%02d', $n) . ':00Z', 'session' => "sess-{$n}", 'lines' => $n, 'reason' => "reason {$n}", 'accepted' => $accepted];
}

/** @param list<string> $lines */
function bl_file(string $name, array $lines, string $end = "\n"): string
{
    global $tmp;
    $path = "{$tmp}/{$name}.jsonl";
    file_put_contents($path, implode("\n", $lines) . $end);

    return $path;
}

function bl_json(array $entry): string
{
    return (string)json_encode($entry);
}

inbox_group('entries: newest first, limited, fields passed through', static function (): void {
    $path = bl_file('basic', array_map(static fn (int $n): string => bl_json(bl_entry($n, $n % 2 === 1)), [1, 2, 3, 4, 5]));
    $log = new FormatBypassLog($path);
    $all = $log->recent();
    assert_equal([5, 4, 3, 2, 1], array_column($all, 'lines'), 'all five, newest first');
    assert_equal(bl_entry(5), $all[0] ?? null, 'every field of an entry is passed through unchanged');
    assert_equal([true, false, true, false, true], array_column(array_reverse($all), 'accepted'), 'accepted and refused entries are both listed');
    assert_equal([5, 4], array_column($log->recent(2), 'lines'), 'the limit keeps the newest ones');
    assert_equal(5, count($log->recent(100)), 'a limit above the count returns them all');
    assert_equal([], $log->recent(0), 'a limit of 0 returns nothing');
    assert_equal([], $log->recent(-3), 'a negative limit returns nothing');

    $many = bl_file('many', array_map(static fn (int $n): string => bl_json(bl_entry($n)), range(1, 80)));
    assert_equal(50, count((new FormatBypassLog($many))->recent()), 'the default limit is 50');
    assert_equal(80, ((new FormatBypassLog($many))->recent()[0]['lines'] ?? null), 'and starts from the newest');

    $extra = bl_file('extra', [bl_json(bl_entry(1) + ['future_key' => 'kept'])]);
    assert_equal('kept', (new FormatBypassLog($extra))->recent()[0]['future_key'] ?? null, 'unknown keys are kept');
    $partial = bl_file('partial', [bl_json(['session' => 'only-session'])]);
    assert_equal([['session' => 'only-session']], (new FormatBypassLog($partial))->recent(), 'an object with missing fields is kept as it is');
});

inbox_group('sad paths: missing, empty and unreadable files', static function (): void {
    global $tmp;
    assert_equal([], (new FormatBypassLog("{$tmp}/does-not-exist.jsonl"))->recent(), 'a missing file is an empty list');
    assert_equal(false, file_exists("{$tmp}/does-not-exist.jsonl"), 'and reading does not create it');
    assert_equal([], (new FormatBypassLog("{$tmp}/no-such-dir/deeper/log.jsonl"))->recent(), 'a missing directory is an empty list');
    file_put_contents("{$tmp}/empty.jsonl", '');
    assert_equal([], (new FormatBypassLog("{$tmp}/empty.jsonl"))->recent(), 'an empty file is an empty list');
    mkdir("{$tmp}/a-directory.jsonl");
    assert_equal([], (new FormatBypassLog("{$tmp}/a-directory.jsonl"))->recent(), 'a directory in place of the file is an empty list, not an error');
});

inbox_group('sad paths: blank lines, malformed JSON and non-objects are skipped', static function (): void {
    $path = bl_file('messy', [
        '',
        bl_json(bl_entry(1)),
        '   ',
        '{not json',
        bl_json(bl_entry(2)),
        '"just a string"',
        '42',
        'null',
        '[1,2,3]',
        '',
        bl_json(bl_entry(3)),
        '{"time":"2026-12-16T10:09:00Z","session":"cut off',
    ], "\n\n");
    $log = new FormatBypassLog($path);
    assert_equal([3, 2, 1], array_column($log->recent(), 'lines'), 'only the three real entries come back, newest first, bad lines never count towards the limit');
    assert_equal([3, 2], array_column($log->recent(2), 'lines'), 'the limit counts good entries only');

    $garbage = bl_file('garbage', ['{', '}{', "\0\0", 'not json at all']);
    assert_equal([], (new FormatBypassLog($garbage))->recent(), 'a file of nothing but garbage is an empty list');

    $crlf = bl_file('crlf', [bl_json(bl_entry(1)), bl_json(bl_entry(2))], "\r\n");
    file_put_contents($crlf, str_replace("\n", "\r\n", (string)file_get_contents($crlf)));
    assert_equal([2, 1], array_column((new FormatBypassLog($crlf))->recent(), 'lines'), 'CRLF line endings are tolerated');

    $noNewline = bl_file('no-newline', [bl_json(bl_entry(1)), bl_json(bl_entry(2))], '');
    assert_equal([2, 1], array_column((new FormatBypassLog($noNewline))->recent(), 'lines'), 'no trailing newline is tolerated');

    $unicode = bl_file('unicode', [bl_json(['session' => 's', 'reason' => 'caf' . "\u{e9}" . ' done', 'accepted' => true, 'lines' => 1, 'time' => 't'])]);
    assert_equal('caf' . "\u{e9}" . ' done', (new FormatBypassLog($unicode))->recent()[0]['reason'] ?? null, 'UTF-8 text survives');
});

inbox_group('path: explicit, env override and default under HOME', static function (): void {
    global $tmp;
    $env = bl_file('from-env', [bl_json(bl_entry(7))]);
    putenv("FORMAT_BYPASS_LOG={$env}");
    assert_equal([7], array_column((new FormatBypassLog())->recent(), 'lines'), 'no argument: the FORMAT_BYPASS_LOG path is used');
    $explicit = bl_file('explicit', [bl_json(bl_entry(8))]);
    assert_equal([8], array_column((new FormatBypassLog($explicit))->recent(), 'lines'), 'an explicit path wins over the env var');
    putenv('FORMAT_BYPASS_LOG=');

    $home = "{$tmp}/home";
    mkdir("{$home}/.local/state/stop-gate", 0700, true);
    file_put_contents("{$home}/.local/state/stop-gate/format-bypass.jsonl", bl_json(bl_entry(9)) . "\n");
    $before = getenv('HOME');
    putenv("HOME={$home}");

    try {
        assert_equal("{$home}/.local/state/stop-gate/format-bypass.jsonl", FormatBypassLog::default_path(), 'default_path is under HOME/.local/state/stop-gate');
        assert_equal([9], array_column((new FormatBypassLog())->recent(), 'lines'), 'no argument and no env var: the default path is read');
    } finally {
        $before === false ? putenv('HOME') : putenv("HOME={$before}");
    }

    putenv('FORMAT_BYPASS_LOG');
});

test_exit();
