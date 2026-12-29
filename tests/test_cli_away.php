<?php
declare(strict_types=1);

/**
 * `bin/sessioneer --away [NOTE] [--for DURATION | --until TIME]`, `--back` and `--digest [--since TIME]` (Contract 4), the
 * CLI over the host actions away_set, away_clear and digest, against a fake host agent that records requests and answers
 * a canned reply per action (tests/fixtures/fake_away_host.php). Written before the implementation, from the Contract
 * only. Intent notes per group:
 *  - --away: the request (away_set with the note from the rest of the arguments and until as a unix time or none),
 *    the output "Away since HH:MM[ until HH:MM]" plus the note, built from the host reply, --json prints the reply;
 *  - --for and --until: Nm, Nh, NhMm, Nd and anything strtotime reads become the until time, exactly one of them or neither;
 *  - bad input: a bad duration or time exits 2 with a message and nothing reaches the host;
 *  - --back: the digest since the away began, printed in the text form of DigestService::render_text(); not away is
 *    exit 1 with "Not away" and the digest since last_away or 24 hours;
 *  - --digest: the digest, --since overrides the start (strtotime), --json prints the reply;
 *  - refusals: combining with another action, a stray positional text, an option without its action, an unreachable host
 *    and a host refusal all exit non-zero with a message on stderr and (for local errors) no host call;
 *  - inside or outside a session: neither needs SESSIONEER_SELF;
 *  - time zone (Contract 11.8): every run has TZ=UTC and the test sets the same default zone; the CLI renders the digest
 *    text itself (host replies carry no `text`), in the system time zone it takes from TZ, and reads --until and --since
 *    in that zone.
 * Assumptions where the Contract is silent: a host refusal exits 1; combining and option misuse exit non-zero (the
 * message of a flag combination says "cannot be combined", like every other action); --json of a refusal still prints the
 * reply; --back when not away asks the host for a plain `digest` (the host resolves last_away or 24 h).
 */

require __DIR__ . '/lib/cli_away.php';
require __DIR__ . '/lib/away.php';

use HostAgent\Services\DigestService;

date_default_timezone_set('UTC');

$rig = new CliAwayRig('cli-away');

$since = gmmktime(14, 2, 0, 12, 3, 2026);
$until = gmmktime(17, 40, 0, 12, 3, 2026);
$set = static fn (?int $u = null, ?string $note = null): array => ['away_set' => ['ok' => true, 'away' => ['since' => $since, 'until' => $u, 'note' => $note]]];

[$code, , $err] = $rig->run(['--away'], ['SESSIONEER_SELF' => 'cc-self', 'SESSIONEER_AGENT_SOCKET' => sys_get_temp_dir() . '/sessioneer-test-cli-away-missing.sock']);
assert_equal(1, $code, '--away: exit 1 when the host agent is unreachable');
assert_contains('Cannot reach host agent', $err, '--away: an unreachable agent is a handled message');

try {
    inbox_group('--away: the request and the output', static function () use ($rig, $set, $since, $until): void {
        $rig->replies($set());
        [$code, $out, $err] = $rig->run(['--away']);
        $req = $rig->requests()[0] ?? [];
        assert_equal(0, $code, '--away: exit 0' . ($code === 0 ? '' : " - stderr: {$err}"));
        assert_equal(1, count($rig->requests()), '--away: exactly one host call');
        assert_equal('away_set', $req['action'] ?? null, '--away: calls the away_set action');
        assert_equal([null, null], [$req['until'] ?? null, $req['note'] ?? null], '--away: no return time and no note are sent');
        assert_equal('Away since ' . date('H:i', $since), rtrim($out), '--away: prints "Away since HH:MM" from the host reply');
        assert_equal('', $err, '--away: nothing on stderr');

        $rig->reset();
        $rig->replies($set($until, 'fixing the importer'));
        [, $out] = $rig->run(['--away', 'fixing the importer', '--for', '3h']);
        $lines = explode("\n", rtrim($out));
        assert_equal('Away since ' . date('H:i', $since) . ' until ' . date('H:i', $until), $lines[0] ?? null, '--away: with a return time the first line is "Away since HH:MM until HH:MM"');
        assert_contains('fixing the importer', $out, '--away: and the note is printed');
        assert_equal('fixing the importer', $rig->requests()[0]['note'] ?? null, '--away NOTE: the note is sent');

        $rig->reset();
        [$code] = $rig->run(['--away', '--for', '2h', 'fixing', 'the', 'importer']);
        assert_equal([0, 'fixing the importer'], [$code, $rig->requests()[0]['note'] ?? null], '--away: the rest of the arguments are the note, joined with spaces');

        $rig->reset();
        $rig->run(['--away', "  a note  \n"]);
        $noteSent = $rig->requests()[0]['note'] ?? null;
        assert_true($noteSent === null || trim((string)$noteSent) === 'a note', '--away: surrounding whitespace is the host\'s to normalize, never a different text');

        $rig->reset();
        $rig->run(['--away', "it's \"quoted\" \$HOME `x` ; é日本"]);
        assert_equal("it's \"quoted\" \$HOME `x` ; é日本", $rig->requests()[0]['note'] ?? null, '--away: a note with shell characters and unicode is sent as typed');
    });

    inbox_group('--away --json prints the host reply', static function () use ($rig, $set, $since): void {
        $reply = $set(null, 'x')['away_set'] + ['extra' => 'kept'];
        $rig->replies(['away_set' => $reply]);
        [$code, $out] = $rig->run(['--away', 'x', '--json']);
        $json = json_decode($out, true);
        assert_equal(0, $code, '--away --json: exit 0');
        assert_equal([true, $since, 'x', 'kept'], [$json['ok'] ?? null, $json['away']['since'] ?? null, $json['away']['note'] ?? null, $json['extra'] ?? null], '--away --json: the host reply as JSON');
        assert_true(!str_contains($out, 'Away since'), '--away --json: no plain line besides the JSON');
    });

    inbox_group('--for: Nm, Nh, NhMm, Nd and word units (min, hr, hour, day), any case, with or without spaces', static function () use ($rig, $set): void {
        $rig->replies($set());

        foreach (['30m' => 1800, '45m' => 2700, '2h' => 7200, '1h30m' => 5400, '12h' => 43200, '1d' => 86400, '3d' => 259200, '2min' => 120, '90mins' => 5400, '90 mins' => 5400, '5 minutes' => 300, '2hr' => 7200, '2hrs' => 7200, '1hour' => 3600, '1 hour' => 3600, '2 Hours' => 7200, '1day' => 86400, '3 days' => 259200, '1h 30min' => 5400, '1 h' => 3600, '2MIN' => 120] as $duration => $seconds) {
            $rig->reset();
            $before = time();
            [$code, , $err] = $rig->run(['--away', '--for', $duration]);
            $after = time();
            $until = $rig->requests()[0]['until'] ?? null;
            assert_equal(0, $code, "--for {$duration}: exit 0" . ($code === 0 ? '' : " - stderr: {$err}"));
            assert_true(is_int($until) && $until >= $before + $seconds && $until <= $after + $seconds, "--for {$duration}: until is now plus {$seconds} s (got " . var_export($until, true) . ')');
        }
    });

    inbox_group('--until: anything strtotime reads', static function () use ($rig, $set): void {
        $rig->replies($set());
        $cases = ['+3 hours' => static fn (): int => time() + 10800, 'tomorrow 09:00' => static fn (): int => strtotime('tomorrow 09:00'), '+2 days' => static fn (): int => time() + 172800];

        foreach ($cases as $text => $expected) {
            $rig->reset();
            [$code, , $err] = $rig->run(['--away', '--until', $text]);
            $until = $rig->requests()[0]['until'] ?? null;
            assert_equal(0, $code, "--until '{$text}': exit 0" . ($code === 0 ? '' : " - stderr: {$err}"));
            assert_true(is_int($until) && abs($until - $expected()) <= 10, "--until '{$text}': until is that time (got " . var_export($until, true) . ')');
        }

        $rig->reset();
        $rig->run(['--away', 'out', '--until', '+90 minutes', '--json']);
        assert_equal('out', $rig->requests()[0]['note'] ?? null, '--until with a note and --json: the note is still sent');
    });

    inbox_group('bad duration, bad time, wrong option mix: nothing reaches the host', static function () use ($rig, $set): void {
        $rig->replies($set());
        $exit2 = [
            'unknown unit' => ['--away', '--for', '2x'],
            'no unit' => ['--away', '--for', '2'],
            'text' => ['--away', '--for', 'abc'],
            'negative' => ['--away', '--for', '-1h'],
            'fraction' => ['--away', '--for', '1.5h'],
            'unit only' => ['--away', '--for', 'h'],
            'empty' => ['--away', '--for', ''],
            'week unit' => ['--away', '--for', '2 weeks'],
            'months' => ['--away', '--for', '2mo'],
            'wrong order' => ['--away', '--for', '30m 1h'],
            'zero' => ['--away', '--for', '0 min'],
            'time it cannot read' => ['--away', '--until', 'not a time at all'],
            'empty time' => ['--away', '--until', ''],
            'bad since' => ['--digest', '--since', 'garbage in garbage out'],
        ];

        foreach ($exit2 as $label => $args) {
            $rig->reset();
            [$code, $out, $err] = $rig->run($args);
            assert_equal(2, $code, "{$label}: exit 2");
            assert_true($err !== '', "{$label}: a message on stderr");
            assert_equal('', $out, "{$label}: nothing on stdout");
            assert_equal([], $rig->requests(), "{$label}: nothing changed (no host call)");
        }

        $refused = [
            'both --for and --until' => [['--away', '--for', '2h', '--until', 'tomorrow 09:00'], '--until'],
            '--for without --away' => [['--for', '2h'], '--away'],
            '--until without --away' => [['--until', 'tomorrow 09:00'], '--away'],
            '--since without --digest' => [['--since', '2 hours ago'], '--digest'],
            '--for with --digest' => [['--digest', '--for', '2h'], '--for'],
            '--until with --back' => [['--back', '--until', '18:00'], '--until'],
            '--since with --away' => [['--away', '--since', '2 hours ago'], '--since'],
        ];

        foreach ($refused as $label => [$args, $needle]) {
            $rig->reset();
            [$code, $out, $err] = $rig->run($args);
            assert_true($code !== 0, "{$label}: a non-zero exit (got {$code})");
            assert_contains($needle, $err, "{$label}: the message names {$needle}");
            assert_equal('', $out, "{$label}: nothing on stdout");
            assert_equal([], $rig->requests(), "{$label}: no host call");
        }
    });

    inbox_group('--away: host refusals', static function () use ($rig): void {
        $rig->replies(['away_set' => ['ok' => false, 'message' => 'The return time must be later than now']]);
        [$code, $out, $err] = $rig->run(['--away', '--for', '1h']);
        assert_equal(1, $code, 'a host refusal: exit 1');
        assert_contains('The return time must be later than now', $err, 'the host message goes to stderr');
        assert_equal('', $out, 'nothing on stdout');
        [$code, $out] = $rig->run(['--away', '--for', '1h', '--json']);
        assert_equal(1, $code, 'with --json: still exit 1');
        assert_equal(false, json_decode($out, true)['ok'] ?? null, 'and the refusal is printed as JSON');
        $rig->replies([]);
        [$code, , $err] = $rig->run(['--away']);
        assert_equal(1, $code, 'a host that does not know the action: exit 1');
        assert_true($err !== '', 'with a message');
    });

    inbox_group('--back: the digest since the away began, in the text form', static function () use ($rig, $since, $until): void {
        $digest = away_digest([
            'needs_prompt' => [away_item('imp', ['headline' => 'Importer fix', 'project' => ['key' => 'shop', 'label' => 'shop'], 'waiting_since' => $until - 4800, 'question' => 'Which column holds the SKU?', 'options' => ['sku', 'code']])],
            'done' => [away_item('docs', ['headline' => 'Docs refresh', 'state' => ['value' => 'All planned work is done.', 'at' => $until - 600]])],
        ], ['since' => $since, 'now' => $until, 'away' => ['since' => $since, 'until' => null, 'note' => 'was fixing the importer', 'back_at' => $until], 'idle_count' => 4]);
        $away = ['since' => $since, 'until' => null, 'note' => 'was fixing the importer', 'back_at' => $until, 'snapshot' => []];
        $rig->reset();
        $rig->replies(['away_clear' => ['ok' => true, 'away' => $away, 'digest' => $digest]]);
        [$code, $out, $err] = $rig->run(['--back']);
        assert_equal(0, $code, '--back: exit 0' . ($code === 0 ? '' : " - stderr: {$err}"));
        assert_equal(['away_clear'], $rig->actions(), '--back: one host call, away_clear');
        assert_equal(rtrim(DigestService::render_text($digest)), rtrim($out), '--back: stdout is the text form of the returned digest');
        assert_contains(\HostAgent\Services\DigestService::LABELS['needs_prompt'] . ' (1)', $out, '--back: the groups are there');
        assert_equal('', $err, '--back: nothing on stderr');
        $rig->reset();
        [$code, $out] = $rig->run(['--back', '--json']);
        $json = json_decode($out, true);
        assert_equal([0, true, $since, 'Importer fix'], [$code, $json['ok'] ?? null, $json['away']['since'] ?? null, $json['digest']['groups']['needs_prompt'][0]['headline'] ?? null], '--back --json: the host reply as JSON');
        assert_equal(['away_clear'], $rig->actions(), '--back --json: still one host call');
    });

    inbox_group('--back when not away: exit 1, "Not away", and the digest since last_away or 24 hours', static function () use ($rig, $since, $until): void {
        $digest = away_digest(['done' => [away_item('docs', ['headline' => 'Docs refresh', 'state' => ['value' => 'All planned work is done.', 'at' => $until - 600]])]], ['since' => $since, 'now' => $until, 'away' => null, 'idle_count' => 1]);
        $rig->reset();
        $rig->replies(['away_clear' => ['ok' => false, 'message' => 'Not away'], 'digest' => ['ok' => true, 'digest' => $digest]]);
        [$code, $out, $err] = $rig->run(['--back']);
        assert_equal(1, $code, 'exit 1');
        assert_contains('Not away', $err, 'stderr says "Not away"');
        assert_equal(rtrim(DigestService::render_text($digest)), rtrim($out), 'stdout is the digest the host gives for no explicit start');
        $actions = $rig->actions();
        assert_equal('away_clear', $actions[0] ?? null, 'away_clear was asked first');
        assert_true(in_array('digest', $actions, true), 'then the digest');
        $rig->reset();
        $rig->replies(['away_clear' => ['ok' => false, 'message' => 'Not away'], 'digest' => ['ok' => true, 'digest' => $digest]]);
        [$code, $out] = $rig->run(['--back', '--json']);
        $json = json_decode($out, true);
        assert_equal([1, false, 'Not away'], [$code, $json['ok'] ?? null, $json['message'] ?? null], '--back --json when not away: the refusal is printed as JSON and the exit is 1');
        $rig->reset();
        $rig->replies(['away_clear' => ['ok' => false, 'message' => 'Not away']]);
        [$code, , $err] = $rig->run(['--back']);
        assert_equal(1, $code, 'when the digest cannot be had either: exit 1');
        assert_contains('Not away', $err, 'and "Not away" is still said');
    });

    inbox_group('the CLI uses the system time zone (TZ) for --until, --since and the text it renders (Contract 11.8)', static function () use ($rig, $set, $since, $until): void {
        $tokyo = new DateTimeZone('Asia/Tokyo');
        $env = ['SESSIONEER_SELF' => 'cc-self', 'TZ' => 'Asia/Tokyo'];
        $rig->reset();
        $rig->replies($set());
        [$code, $out] = $rig->run(['--away', '--until', 'tomorrow 09:00'], $env);
        $want = (new DateTimeImmutable('tomorrow 09:00', $tokyo))->getTimestamp();
        $got = $rig->requests()[0]['until'] ?? null;
        assert_equal(0, $code, '--until in Tokyo: exit 0');
        assert_equal($want, $got, '--until "tomorrow 09:00" is read in the TZ zone, not UTC');
        assert_equal('Away since ' . (new DateTimeImmutable('@' . $since))->setTimezone($tokyo)->format('H:i'), rtrim($out), '--away prints the start in the TZ zone (UTC 14:02 is 23:02 in Tokyo)');
        $rig->reset();
        $rig->run(['--digest', '--since', '2026-12-03 09:15'], $env);
        assert_equal((new DateTimeImmutable('2026-12-03 09:15', $tokyo))->getTimestamp(), $rig->requests()[0]['since'] ?? null, '--since is read in the TZ zone');
        $digest = away_digest(['running' => [away_item('r')]], ['since' => $since, 'now' => $until, 'away' => ['since' => $since, 'until' => null, 'note' => null, 'back_at' => $until]]);
        $rig->reset();
        $rig->replies(['digest' => ['ok' => true, 'digest' => $digest]]);
        [, $out] = $rig->run(['--digest'], $env);
        assert_equal(rtrim(DigestService::render_text($digest, $tokyo)), rtrim($out), '--digest renders the text itself in the TZ zone');
        assert_true(str_starts_with($out, 'Away 23:02 to 02:40'), 'for example "Away 23:02 to 02:40" (got ' . substr($out, 0, 40) . ')');
        assert_true(!isset($rig->requests()[0]['text']), 'the request asks for no text form');
    });

    inbox_group('--digest, --since, --json', static function () use ($rig, $since, $until): void {
        $digest = away_digest([
            'running' => [away_item('run', ['headline' => 'Big refactor'])],
            'problems' => [away_item('old', ['headline' => 'Old worker', 'name' => null, 'listed' => false, 'ended' => true, 'state' => ['value' => 'Continue in this session: x', 'at' => $until - 10]])],
        ], ['since' => $since, 'now' => $until, 'away' => null, 'idle_count' => 2]);
        $rig->reset();
        $rig->replies(['digest' => ['ok' => true, 'digest' => $digest]]);
        [$code, $out, $err] = $rig->run(['--digest']);
        $req = $rig->requests()[0] ?? [];
        assert_equal(0, $code, '--digest: exit 0' . ($code === 0 ? '' : " - stderr: {$err}"));
        assert_equal(['digest'], $rig->actions(), '--digest: one host call');
        assert_true(!array_key_exists('since', $req) || $req['since'] === null, '--digest: no since is sent unless asked');
        assert_equal(rtrim(DigestService::render_text($digest)), rtrim($out), '--digest: stdout is the text form');
        assert_equal('', $err, '--digest: nothing on stderr');

        $rig->reset();
        $before = time();
        [$code] = $rig->run(['--digest', '--since', '2 hours ago']);
        $got = $rig->requests()[0]['since'] ?? null;
        assert_equal(0, $code, '--digest --since: exit 0');
        assert_true(is_int($got) && $got >= $before - 7200 - 5 && $got <= time() - 7200 + 5, '--digest --since "2 hours ago": since is that time as a unix time (got ' . var_export($got, true) . ')');
        $rig->reset();
        $rig->run(['--digest', '--since', '2026-12-03 09:15']);
        assert_equal(strtotime('2026-12-03 09:15'), $rig->requests()[0]['since'] ?? null, '--since with a date and time: exactly that time');

        $rig->reset();
        [$code, $out] = $rig->run(['--digest', '--json']);
        $json = json_decode($out, true);
        assert_equal([0, true, $since, 2], [$code, $json['ok'] ?? null, $json['digest']['since'] ?? null, $json['digest']['idle_count'] ?? null], '--digest --json: the host reply as JSON');
        assert_true(!str_contains($out, 'Failed or ended'), '--digest --json: no text form besides the JSON');

        $rig->replies(['digest' => ['ok' => false, 'message' => 'Digest unavailable']]);
        [$code, $out, $err] = $rig->run(['--digest']);
        assert_equal(1, $code, 'a host refusal: exit 1');
        assert_contains('Digest unavailable', $err, 'its message on stderr');
        assert_equal('', $out, 'and nothing on stdout');

        $rig->replies(['digest' => ['ok' => true, 'digest' => away_digest([], ['since' => $since, 'now' => $until])]]);
        [$code, $out] = $rig->run(['--digest']);
        assert_equal(0, $code, 'an empty digest: exit 0');
        assert_contains('Nothing changed.', $out, 'and it says nothing changed');
    });

    inbox_group('refusals: combined with another action, or with stray text', static function () use ($rig, $set): void {
        $rig->replies($set());
        $combined = [
            '--away with --digest' => ['--away', '--digest'],
            '--away with --back' => ['--away', '--back'],
            '--back with --digest' => ['--back', '--digest'],
            '--digest with --list' => ['--digest', '--list'],
            '--back with --list' => ['--back', '--list'],
            '--away with --kill' => ['--away', '--kill', 'cc-a'],
            '--digest with --usage' => ['--digest', '--usage'],
            '--back with --next' => ['--back', '--next'],
            '--away with --wake' => ['--away', '--wake', 'cc-a', '--at', '18:30'],
            '--digest with --send' => ['--digest', '--send', 'cc-a', 'hello'],
        ];

        foreach ($combined as $label => $args) {
            $rig->reset();
            [$code, $out, $err] = $rig->run($args);
            assert_true($code !== 0, "{$label}: a non-zero exit (got {$code})");
            assert_contains('combined', $err, "{$label}: the message says they cannot be combined");
            assert_equal('', $out, "{$label}: nothing on stdout");
            assert_equal([], $rig->requests(), "{$label}: no host call");
        }

        $stray = ['--back with text' => ['--back', 'some text'], '--digest with a prompt' => ['--digest', 'do the thing']];

        foreach ($stray as $label => $args) {
            $rig->reset();
            [$code, $out, $err] = $rig->run($args);
            assert_true($code !== 0 && $err !== '' && $out === '', "{$label}: refused with a message and nothing on stdout (exit {$code})");
            assert_equal([], $rig->requests(), "{$label}: no host call");
        }

        $rig->reset();
        [$code, , $err] = $rig->run(['--away', '--agent', 'claude', '--workdir', '/tmp']);
        assert_true($code !== 0 && $err !== '', '--away with launch options: refused');
        assert_equal([], $rig->requests(), '--away with launch options: no host call');
    });

    inbox_group('inside a session or outside, and an unknown host reply', static function () use ($rig, $set, $since, $until): void {
        $rig->replies($set($until, 'n') + ['digest' => ['ok' => true, 'digest' => away_digest([], ['since' => $since, 'now' => $until])]]);

        foreach (['inside a Claude session' => ['SESSIONEER_SELF' => 'cc-self'], 'outside any session' => ['SESSIONEER_SELF' => false], 'inside a Codex session' => ['SESSIONEER_SELF' => false, 'CODEX_THREAD_ID' => 'thread-9']] as $label => $env) {
            $rig->reset();
            [$code, , $err] = $rig->run(['--away', 'n', '--for', '2h'], $env);
            assert_equal(0, $code, "--away {$label}: exit 0" . ($code === 0 ? '' : " - stderr: {$err}"));
            [$code, , $err] = $rig->run(['--digest'], $env);
            assert_equal(0, $code, "--digest {$label}: exit 0" . ($code === 0 ? '' : " - stderr: {$err}"));
        }

        $rig->replies(['away_set' => ['ok' => true]]);
        [$code, $out, $err] = $rig->run(['--away']);
        assert_true($code === 0 || $err !== '', 'a host reply without an away record is handled, not a stack trace (exit ' . $code . ')');
        assert_true(!str_contains($out . $err, 'Stack trace') && !str_contains($out . $err, 'Warning:'), 'and prints no PHP warning or trace');
    });
} finally {
    $rig->stop();
}

test_exit();
