<?php

declare(strict_types=1);

/**
 * Multi-send: the host actions `bulk_check` and `bulk_send` reached through dispatch_action(). Written before the
 * implementation, from the Contract only. Claude sessions are real headless sessions of a real
 * ClaudeHeadlessManager driving tests/fixtures/fake_claude_stream (behind a request recording proxy); Ollama and
 * OpenCode sessions point at dead addresses; the tmux session runs tests/fixtures/fake_claude on an isolated socket.
 * Intent notes per group:
 *  - check validation: 1 to 20 non-empty string names or a handled refusal;
 *  - check rows: one row per requested name in request order, duplicates collapsed, the Contract's keys and values,
 *    the host-rule table as state/eligible/reason, first matching row wins, and nothing is sent or answered;
 *  - send validation: any malformed, empty or over-limit parameter (a roster holds at most 20 names) is a handled
 *    refusal and nothing is sent;
 *  - text limits: 1 to 4000 characters after trim; the trimmed text is what is sent and what the `/` rule reads;
 *  - idle/dormant: sent as the user's own (exact text, never synthetic, no peer stamp, no attachments); a dormant
 *    session resumes;
 *  - blocked: sent whatever include_working says, outcome queued, the prompt is not answered;
 *  - working: skipped unless include_working is true, then queued; a non-boolean include_working, truthy or not, is a
 *    refusal;
 *  - gone / read_only: skipped, nothing reaches the manager or the pane; read_only wins over blocked and working;
 *  - stale selection: every send reads a fresh listing;
 *  - hook refusal: resent once with the same text; a second refusal is failed/refused;
 *  - other failures: never retried, the agent's own text is the message;
 *  - roster: the exact appended block, built from the host's listing, with dropped names and the `/` rule;
 *  - partial failure: one recipient's failure does not change the next one's result.
 */

require __DIR__ . '/lib/multi_send.php';

$root = ms_env('bulk-send');
require_once dirname(__DIR__) . '/host-agent/lib/Sessions.php';

use HostAgent\Services\OllamaTranscriptService;
use HostAgent\Stores\SessionStatusStore;
use HostAgent\Stores\SidecarStore;

$m = start_manager($root, 'mgr', ['CLAUDE_HEADLESS_MAX_CHILDREN' => '60']);
$proxy = ms_proxy($root, $m);
$tmux = ms_tmux($root);

/** @return array<string, array<string, mixed>> */
function rows_by_session(array $reply): array
{
    return array_column(is_array($reply['rows'] ?? null) ? $reply['rows'] : [], null, 'session');
}

// ============================================================ bulk_check

inbox_group('bulk_check: parameter validation', static function (): void {
    $good = ms_name();
    $twentyOne = array_map(static fn (int $i): string => "claude-headless-nope-{$i}", range(1, 21));

    foreach ([
        'missing sessions' => [],
        'sessions is a string' => ['sessions' => $good],
        'sessions is null' => ['sessions' => null],
        'sessions is a number' => ['sessions' => 3],
        'an empty list' => ['sessions' => []],
        '21 names' => ['sessions' => $twentyOne],
        'a number among the names' => ['sessions' => [$good, 7]],
        'an array among the names' => ['sessions' => [$good, ['x']]],
        'null among the names' => ['sessions' => [null]],
        'an empty name' => ['sessions' => [$good, '']],
    ] as $label => $extra) {
        $reply = dispatch_action(['action' => 'bulk_check'] + $extra);
        ms_refused($reply, $label);
        assert_true(!isset($reply['rows']), "{$label}: no rows");
    }
});

inbox_group('bulk_check: 20 names are accepted; gone rows; request order; duplicates collapse', static function (): void {
    $twenty = array_map(static fn (int $i): string => "claude-headless-nope-{$i}", range(20, 1));
    $reply = dispatch_action(['action' => 'bulk_check', 'sessions' => $twenty]);
    assert_equal(true, $reply['ok'] ?? null, '20 names: ok');
    assert_equal($twenty, array_column($reply['rows'] ?? [], 'session'), '20 names: one row each, in request order');
    $row = $reply['rows'][0] ?? [];
    $keys = array_keys($row);
    sort($keys);
    assert_equal(['activity', 'agent', 'context_pct', 'eligible', 'project', 'reason', 'session', 'state', 'title', 'workdir'], $keys, 'a gone row has the Contract\'s keys');
    assert_equal(['gone', false, 'gone'], [$row['state'] ?? null, $row['eligible'] ?? null, $row['reason'] ?? null], 'an unlisted name: state gone, not eligible, reason gone');

    $reply = dispatch_action(['action' => 'bulk_check', 'sessions' => ['b-name', 'a-name', 'b-name', 'c-name', 'a-name']]);
    assert_equal(['b-name', 'a-name', 'c-name'], array_column($reply['rows'] ?? [], 'session'), 'duplicates collapse to the first occurrence, order kept');
});

inbox_group('bulk_check: row values and the rule table', static function () use ($root, $tmux): void {
    $idle = ms_claude($root, ['status' => 'idle', 'context_usage' => ['model' => 'claude-fake-1', 'input_tokens' => 420, 'context_window' => 1000]]);
    $noContext = ms_claude($root);
    $working = ms_claude($root, ['status' => 'working']);
    $blocked = ms_claude($root, ['status' => 'blocked', 'blocked' => inbox_prompt('req-check')]);
    $blockedNoPayload = ms_opencode($root, ['status' => 'blocked']);
    $reasonWhileWorking = ms_opencode($root, ['status' => 'working', 'blocked' => inbox_prompt('req-oc')]);
    $ollama = ms_ollama($root, ['status' => 'idle'], ['title' => 'Local chat']);
    dispatch_action(['action' => 'rename_session', 'session' => $noContext, 'title' => 'Renamed by me']);
    $names = [$working, $idle, $tmux, 'claude-headless-nope', $blocked, $noContext, $blockedNoPayload, $reasonWhileWorking, $ollama];
    $before = ms_pane($tmux);

    $reply = dispatch_action(['action' => 'bulk_check', 'sessions' => $names]);
    assert_equal(true, $reply['ok'] ?? null, 'ok');
    assert_equal($names, array_column($reply['rows'] ?? [], 'session'), 'rows in request order, hidden or not');
    $rows = rows_by_session($reply);
    $listed = inbox_listed();
    $state = static fn (string $n): array => [$rows[$n]['state'] ?? null, $rows[$n]['eligible'] ?? null, array_key_exists('reason', $rows[$n] ?? []) ? $rows[$n]['reason'] : 'missing'];

    assert_equal(['idle', true, null], $state($idle), 'an idle (dormant) session: eligible');
    assert_equal(['working', false, 'working'], $state($working), 'a working session: not eligible, reason working');
    assert_equal(['blocked', true, null], $state($blocked), 'a pending prompt: blocked and eligible');
    assert_equal(['blocked', true, null], $state($blockedNoPayload), 'status blocked alone is blocked');
    assert_equal(['blocked', true, null], $state($reasonWhileWorking), 'a blocked_reason wins over status working');
    assert_equal(['idle', true, null], $state($ollama), 'a headless Ollama session is writable');
    assert_equal(['gone', false, 'gone'], $state('claude-headless-nope'), 'an unlisted name is gone');
    assert_equal([false, 'read_only'], [$rows[$tmux]['eligible'] ?? null, $rows[$tmux]['reason'] ?? null], 'a tmux session is read_only');
    assert_true(in_array($rows[$tmux]['state'] ?? null, ['idle', 'working', 'blocked'], true), 'and still reports a state');

    foreach ([$idle, $noContext, $working, $blocked, $ollama, $tmux] as $name) {
        $row = $rows[$name] ?? [];
        $list = $listed[$name] ?? [];
        assert_equal($list['title'] ?? 'no list row', $row['title'] ?? null, "{$name}: title is the dashboard's");
        assert_equal($list['inbox']['project']['label'] ?? 'no list row', $row['project'] ?? null, "{$name}: project is the dashboard's project label");
        assert_equal($list['agent'] ?? 'no list row', $row['agent'] ?? null, "{$name}: agent id");
        assert_equal($list['workdir'] ?? 'no list row', $row['workdir'] ?? null, "{$name}: workdir");
        assert_true(array_key_exists('activity', $row) && ($row['activity'] === null || is_int($row['activity'])), "{$name}: activity is int or null");
    }

    assert_equal('Renamed by me', $rows[$noContext]['title'] ?? null, 'a renamed session shows its name');
    assert_equal('claude', $rows[$idle]['agent'] ?? null, 'the Claude agent id');
    assert_equal('ollama', $rows[$ollama]['agent'] ?? null, 'the Ollama agent id');
    assert_equal($listed[$idle]['activity'] ?? 'x', $rows[$idle]['activity'] ?? null, 'activity is the listing\'s last activity');
    assert_equal(42, $rows[$idle]['context_pct'] ?? null, 'context_pct is an integer percentage');
    assert_true(array_key_exists('context_pct', $rows[$noContext] ?? []) && $rows[$noContext]['context_pct'] === null, 'unknown context is null');

    assert_equal([], ms_sends($root), 'bulk_check sends nothing to the manager');
    assert_equal($before, ms_pane($tmux), 'and types nothing in the terminal');
    assert_equal('req-check', SessionStatusStore::read_status($blocked)['blocked']['request_id'] ?? null, 'and leaves the pending prompt alone');
});

inbox_group('bulk_check: a blocked or working tmux session stays read_only', static function () use ($tmux): void {
    foreach (['blocked' => ['status' => 'blocked', 'blocked' => inbox_prompt('req-tmux')], 'working' => ['status' => 'working', 'blocked' => null]] as $label => $status) {
        SessionStatusStore::update_status($tmux, $status);
        $row = dispatch_action(['action' => 'bulk_check', 'sessions' => [$tmux]])['rows'][0] ?? [];
        assert_equal([false, 'read_only'], [$row['eligible'] ?? null, $row['reason'] ?? null], "{$label} tmux session: read_only, the first matching rule");
    }

    SessionStatusStore::update_status($tmux, ['status' => 'idle', 'blocked' => null]);
});

// ============================================================ bulk_send

inbox_group('bulk_send: malformed parameters are refused and nothing is sent', static function () use ($root, $m): void {
    $name = ms_claude($root);
    $base = ['action' => 'bulk_send', 'session' => $name, 'text' => 'ZZBAD message', 'roster' => [], 'include_working' => false];
    $cases = [
        'no session' => array_diff_key($base, ['session' => 1]),
        'empty session' => ['session' => ''] + $base,
        'array session' => ['session' => [$name]] + $base,
        'number session' => ['session' => 5] + $base,
        'null session' => ['session' => null] + $base,
        'no text' => array_diff_key($base, ['text' => 1]),
        'empty text' => ['text' => ''] + $base,
        'blank text' => ['text' => " \n\t "] + $base,
        'array text' => ['text' => ['ZZBAD']] + $base,
        'number text' => ['text' => 12] + $base,
        '4001 characters' => ['text' => 'ZZBAD' . str_repeat('a', 3996)] + $base,
        '4001 multibyte characters' => ['text' => 'ZZBAD' . str_repeat("\u{e9}", 3996)] + $base,
        'roster is a string' => ['roster' => $name] + $base,
        'roster is a number' => ['roster' => 1] + $base,
        'a number in the roster' => ['roster' => [5]] + $base,
        'an array in the roster' => ['roster' => [[$name]]] + $base,
        'an empty roster name' => ['roster' => ['']] + $base,
        '21 roster names' => ['roster' => array_map(static fn (int $i): string => "claude-headless-nope-{$i}", range(1, 21))] + $base,
    ];

    foreach ($cases as $label => $request) {
        ms_refused(dispatch_action($request), $label);
    }

    assert_equal([], ms_sends($root, $name), 'nothing reached the manager');
    assert_equal([], ms_delivered($m, 'ZZBAD'), 'and nothing reached Claude');
});

inbox_group('bulk_send: text limits (1 to 4000 characters after trim)', static function () use ($root, $m): void {
    $name = ms_running($root, $m);

    foreach ([
        'one character' => 'q',
        '4000 characters' => 'ZZLIMA' . str_repeat('a', 3994),
        '4000 multibyte characters' => 'ZZLIMB' . str_repeat("\u{e9}", 3994),
        '4000 characters plus surrounding space' => "  \n" . 'ZZLIMC' . str_repeat('c', 3994) . "\n   ",
    ] as $label => $text) {
        ms_outcome(ms_send($name, $text), 'sent', null, false, $label);
        ms_wait_process($m, $name, 'idle');
    }

    assert_equal(['ZZLIMB' . str_repeat("\u{e9}", 3994)], ms_delivered($m, 'ZZLIMB'), 'the long text arrives whole');
    assert_equal(['ZZLIMC' . str_repeat('c', 3994)], ms_delivered($m, 'ZZLIMC'), 'without its surrounding space');
});

inbox_group('bulk_send: the text is trimmed before it is sent', static function () use ($root, $m): void {
    $target = ms_running($root, $m);
    ms_outcome(ms_send($target, " \t\n  ZZTRIM first\n  indented second \r\n\n  "), 'sent', null, false, 'surrounding whitespace');
    assert_equal("ZZTRIM first\n  indented second", ms_first_delivered($m, 'ZZTRIM'), 'trimmed at both ends, inner lines and indentation kept');
    ms_wait_process($m, $target, 'idle');

    $other = ms_claude($root);
    ms_send($target, "\n  ZZTRIMROSTER hello  \n\n", ['roster' => [$other]]);
    assert_equal(ms_block('ZZTRIMROSTER hello', [ms_roster_line($other)]), ms_first_delivered($m, 'ZZTRIMROSTER'), 'the block follows the trimmed text');
});

inbox_group('bulk_send: an idle running session is sent the user\'s own message', static function () use ($root, $m): void {
    $name = ms_running($root, $m);
    $text = "ZZIDLE first line\nsecond <line> & \"quotes\" \u{1F600}";
    putenv('SESSIONEER_SELF=claude-headless-1699999999');

    try {
        $reply = ms_send($name, $text);
    } finally {
        putenv('SESSIONEER_SELF');
    }

    ms_outcome($reply, 'sent', null, false, 'idle');
    assert_user_line($m, 'ZZIDLE', false, $text, 'exactly the typed text, not synthetic, no peer stamp, no attachments');
    $sends = ms_sends($root, $name);
    assert_equal(1, count($sends), 'one send to the manager');
    assert_true(empty($sends[0]['synthetic_if_busy'] ?? null), 'never asks for a synthetic marker');
});

inbox_group('bulk_send: a dormant session resumes', static function () use ($root, $m): void {
    $name = ms_claude($root);
    assert_equal('dormant', process_of($m, $name), 'precondition: no process');
    ms_outcome(ms_send($name, 'ZZDORMANT wake up'), 'sent', null, false, 'dormant');
    assert_true((bool)wait_until(static fn (): bool => has_result($m, 'echo: ZZDORMANT wake up [spawn=resume'), 3.0), 'the conversation was resumed and ran the message');
});

inbox_group('bulk_send: a blocked session gets the message queued and its prompt stays unanswered', static function () use ($root, $m): void {
    foreach (['include_working false' => false, 'include_working true' => true] as $label => $include) {
        $name = ms_blocked($root, $m);
        $prompt = SessionStatusStore::read_status($name)['blocked']['request_id'] ?? null;
        $token = 'ZZBLOCKED' . ($include ? 'ON' : 'OFF');
        $before = count(fake_results($m));
        ms_outcome(ms_send($name, "{$token} note", ['include_working' => $include]), 'queued', null, false, $label);
        assert_equal("{$token} note", ms_first_delivered($m, $token), "{$label}: the message reached the process");
        assert_user_line($m, $token, false, "{$token} note", "{$label}: not marked synthetic although the session is busy");
        assert_equal('blocked', SessionStatusStore::read_status($name)['status'] ?? null, "{$label}: still blocked");
        assert_equal($prompt, SessionStatusStore::read_status($name)['blocked']['request_id'] ?? null, "{$label}: the same prompt is still pending");
        assert_equal($before, count(fake_results($m)), "{$label}: the prompt was not answered");
        dispatch_action(['action' => 'kill', 'session' => $name]);
    }
});

inbox_group('bulk_send: a working session is skipped, or queued with include_working', static function () use ($root, $m): void {
    $name = ms_working($root, $m);
    $skipped = ms_send($name, 'ZZWORKSKIP note');
    ms_outcome($skipped, 'skipped', 'working', false, 'include_working false');
    assert_equal([], ms_sends($root, $name), 'nothing was handed to the manager');

    foreach ([
        'the number 1' => 1, 'the string "1"' => '1', 'the string "true"' => 'true', 'the string "yes"' => 'yes',
        'the string "no"' => 'no', 'the string "0"' => '0', 'the number 0' => 0, 'an array' => ['x'],
    ] as $label => $value) {
        ms_refused(ms_send($name, 'ZZWORKODD note', ['include_working' => $value]), "include_working as {$label}");
    }

    assert_equal([], ms_sends($root, $name), 'none of those reached the manager');
    ms_outcome(ms_send($name, 'ZZWORKQUEUE note', ['include_working' => true]), 'queued', null, false, 'include_working true');
    assert_user_line($m, 'ZZWORKQUEUE', false, 'ZZWORKQUEUE note', 'the user\'s own message, not synthetic although the session is busy');
    assert_equal([], ms_delivered($m, 'ZZWORKSKIP'), 'the skipped message never arrived');
    assert_equal([], ms_delivered($m, 'ZZWORKODD'), 'nor did any with a non-boolean include_working');
    dispatch_action(['action' => 'kill', 'session' => $name]);
});

inbox_group('bulk_send: gone and read_only are skipped', static function () use ($root, $m, $tmux): void {
    ms_outcome(ms_send('claude-headless-nope', 'ZZGONE note'), 'skipped', 'gone', false, 'an unlisted name');
    ms_outcome(ms_send('claude-headless-nope', 'ZZGONE note', ['include_working' => true]), 'skipped', 'gone', false, 'an unlisted name with include_working');
    assert_equal([], ms_sends($root, 'claude-headless-nope'), 'nothing reached the manager');

    foreach (['idle' => ['status' => 'idle', 'blocked' => null], 'working' => ['status' => 'working', 'blocked' => null], 'blocked' => ['status' => 'blocked', 'blocked' => inbox_prompt('req-tmux2')]] as $label => $status) {
        SessionStatusStore::update_status($tmux, $status);

        foreach ([false, true] as $include) {
            ms_outcome(ms_send($tmux, 'ZZTMUXTEXT', ['include_working' => $include]), 'skipped', 'read_only', false, "{$label} tmux session, include_working " . var_export($include, true));
        }
    }

    SessionStatusStore::update_status($tmux, ['status' => 'idle', 'blocked' => null]);
    usleep(300000);
    assert_true(!str_contains(ms_pane($tmux), 'ZZTMUXTEXT'), 'nothing was typed in the terminal');
    assert_equal([], ms_delivered($m, 'ZZGONE'), 'nothing reached Claude');
});

inbox_group('bulk_send: a stale selection is judged against a fresh listing', static function () use ($root, $m): void {
    $gone = ms_claude($root);
    $busy = ms_claude($root);
    $check = rows_by_session(dispatch_action(['action' => 'bulk_check', 'sessions' => [$gone, $busy]]));
    assert_equal([true, true], [$check[$gone]['eligible'] ?? null, $check[$busy]['eligible'] ?? null], 'precondition: both were eligible');
    SidecarStore::delete_sidecar($gone);
    SessionStatusStore::delete_status($gone);
    SessionStatusStore::update_status($busy, ['status' => 'working']);
    ms_outcome(ms_send($gone, 'ZZSTALE one'), 'skipped', 'gone', false, 'a session that left the listing');
    ms_outcome(ms_send($busy, 'ZZSTALE two'), 'skipped', 'working', false, 'a session that started working');
    assert_equal([], ms_delivered($m, 'ZZSTALE'), 'neither got the message');
});

// ============================================================ hook refusal

inbox_group('bulk_send: a hook refusal is resent once, in the same call', static function () use ($root, $m): void {
    $name = ms_running($root, $m);
    $reply = ms_send($name, 'ZZRESEND HOOKONCE note');
    ms_outcome($reply, 'sent', null, true, 'refused once, accepted on the resend');
    assert_contains('Idle 935 min', (string)($reply['first_refusal'] ?? ''), 'first_refusal carries the hook\'s reason');
    wait_until(static fn (): bool => count(ms_delivered($m, 'ZZRESEND')) === 2, 3.0);
    assert_equal(['ZZRESEND HOOKONCE note', 'ZZRESEND HOOKONCE note'], ms_delivered($m, 'ZZRESEND'), 'sent twice with the same text');
    assert_equal(2, count(ms_sends($root, $name)), 'two manager sends, no third');
});

inbox_group('bulk_send: a second refusal is failed/refused', static function () use ($root, $m): void {
    $name = ms_running($root, $m);
    $reply = ms_send($name, 'ZZTWICE HOOKBLOCK note');
    ms_outcome($reply, 'failed', 'refused', true, 'refused twice');
    assert_true(str_starts_with((string)($reply['message'] ?? ''), MS_HELD), 'message is the host\'s refusal text');
    assert_contains('Idle 935 min', (string)($reply['message'] ?? ''), 'with the hook\'s reason');
    assert_contains('Idle 935 min', (string)($reply['first_refusal'] ?? ''), 'first_refusal too');
    assert_equal(2, count(ms_sends($root, $name)), 'exactly two attempts');
    assert_equal(2, count(ms_delivered($m, 'ZZTWICE')), 'both reached the process');
});

inbox_group('bulk_send: a refusal on a queued (working) send is resent too, and stays queued', static function () use ($root, $m): void {
    $name = ms_working($root, $m);
    $reply = ms_send($name, 'ZZQRESEND HOOKONCE note', ['include_working' => true]);
    ms_outcome($reply, 'queued', null, true, 'working session');
    assert_equal(2, count(ms_sends($root, $name)), 'two attempts');
    dispatch_action(['action' => 'kill', 'session' => $name]);
});

// ============================================================ other failures

inbox_group('bulk_send: other failures are not retried and carry the agent\'s own text', static function () use ($root, $m): void {
    $crash = ms_claude($root);
    $reply = ms_send($crash, 'ZZCRASH CRASHBEFOREINIT note');
    ms_outcome($reply, 'failed', 'refused', false, 'the process exits before accepting');
    assert_contains('Claude process exited', (string)($reply['message'] ?? ''), 'message is the manager\'s');
    assert_equal(1, count(ms_sends($root, $crash)), 'one attempt only');
    assert_equal(1, count(ms_delivered($m, 'ZZCRASH')), 'delivered to one process only');

    $ollama = ms_ollama($root);
    $own = dispatch_action(['action' => 'send_message', 'session' => $ollama, 'text' => 'probe']);
    assert_equal(false, $own['ok'] ?? null, 'precondition: a single send is refused (Ollama unreachable)');
    $reply = ms_send($ollama, 'probe');
    ms_outcome($reply, 'failed', 'refused', false, 'Ollama cannot run the turn');
    assert_equal($own['message'] ?? null, $reply['message'] ?? null, 'the same text a single send gives');

    $answering = ms_ollama($root);
    $sleeper = ms_background(['sleep', '60'], $root . '/sleep.log');
    @mkdir(dirname(OllamaTranscriptService::pid_path($answering)), 0700, true);
    file_put_contents(OllamaTranscriptService::pid_path($answering), (string)proc_get_status($sleeper)['pid']);
    SessionStatusStore::update_status($answering, ['status' => 'working']);
    ms_outcome(ms_send($answering, 'probe'), 'skipped', 'working', false, 'Ollama answering, include_working false');
    $reply = ms_send($answering, 'probe', ['include_working' => true]);
    ms_outcome($reply, 'failed', 'refused', false, 'Ollama answering, include_working true');
    assert_contains('still answering', (string)($reply['message'] ?? ''), 'message is Ollama\'s own');
    ms_stop($sleeper);

    $opencode = ms_opencode($root);
    $own = dispatch_action(['action' => 'send_message', 'session' => $opencode, 'text' => 'probe']);
    $reply = ms_send($opencode, 'probe');
    ms_outcome($reply, 'failed', 'refused', false, 'opencode serve down');
    assert_equal($own['message'] ?? null, $reply['message'] ?? null, 'the same text a single send gives');

    $ocBlocked = ms_opencode($root, ['status' => 'working', 'blocked' => inbox_prompt('req-oc2')]);
    ms_outcome(ms_send($ocBlocked, 'probe'), 'failed', 'refused', false, 'blocked wins over working: the send is attempted without include_working');
});

// ============================================================ roster

inbox_group('roster: the exact appended block', static function () use ($root, $m): void {
    $target = ms_running($root, $m);
    $other = ms_claude($root);
    $text = "ZZONE Please coordinate.\nSecond line.";
    ms_outcome(ms_send($target, $text, ['roster' => [$other]]), 'sent', null, false, 'one other recipient');
    assert_equal(ms_block($text, [ms_roster_line($other)]), ms_first_delivered($m, 'ZZONE'), 'message, blank line, header, one line, footer');
    assert_equal('dormant', process_of($m, $other), 'a roster entry receives nothing');
});

inbox_group('roster: one line per other recipient; gone, read_only, the target and repeats are dropped', static function () use ($root, $m, $tmux): void {
    $target = ms_running($root, $m);
    $idle = ms_claude($root);
    $working = ms_claude($root, ['status' => 'working']);
    $blocked = ms_claude($root, ['status' => 'blocked', 'blocked' => inbox_prompt('req-roster')]);
    $ollama = ms_ollama($root);
    $roster = [$target, $idle, 'claude-headless-nope', $working, $tmux, $blocked, $idle, "evil\n- injected (claude, /)", $ollama];
    ms_outcome(ms_send($target, 'ZZMANY hello', ['roster' => $roster]), 'sent', null, false, 'mixed roster');
    $lines = explode("\n", ms_first_delivered($m, 'ZZMANY'));
    assert_equal(['ZZMANY hello', '', MS_HEADER], array_slice($lines, 0, 3), 'message, blank line, header');
    assert_equal(MS_FOOTER, end($lines), 'the footer is the last line');
    $expected = [ms_roster_line($idle), ms_roster_line($working), ms_roster_line($blocked), ms_roster_line($ollama, 'ollama')];
    assert_equal(inbox_sorted($expected), inbox_sorted(array_slice($lines, 3, -1)), 'working and blocked recipients are listed; gone, tmux, self and repeats are not');
});

inbox_group('roster: no titles, tags or text a session wrote', static function () use ($root, $m): void {
    $target = ms_running($root, $m);
    $other = ms_claude($root, ['status' => 'idle', 'last_message' => 'ZZSTATUSTEXT'], ['title' => 'ZZSIDECARTITLE'], [['user', 'ZZUSERTEXT'], ['assistant', 'ZZAGENTTEXT']]);
    $chat = ms_ollama($root, ['status' => 'idle'], ['title' => 'ZZOLLAMATITLE']);
    dispatch_action(['action' => 'rename_session', 'session' => $other, 'title' => 'ZZCUSTOMTITLE']);
    dispatch_action(['action' => 'tags_set', 'session' => $other, 'mode' => 'set', 'tags' => ['zzrostertag']]);
    ms_send($target, 'ZZCLEAN hi', ['roster' => [$other, $chat]]);
    $got = ms_first_delivered($m, 'ZZCLEAN');
    assert_contains(ms_roster_line($other), $got, 'the recipient is listed');

    foreach (['ZZSTATUSTEXT', 'ZZSIDECARTITLE', 'ZZUSERTEXT', 'ZZAGENTTEXT', 'ZZOLLAMATITLE', 'ZZCUSTOMTITLE', 'zzrostertag'] as $forbidden) {
        assert_true(!str_contains($got, $forbidden), "the block does not carry {$forbidden}");
    }
});

inbox_group('roster: nothing is appended when it is empty, fully dropped, or the text starts with /', static function () use ($root, $m, $tmux): void {
    $target = ms_running($root, $m);
    $other = ms_claude($root);

    foreach ([
        'an empty roster' => ['ZZNONEA plain', [], 'ZZNONEA plain', 'ZZNONEA'],
        'only names that are dropped' => ['ZZNONEB plain', [$target, 'claude-headless-nope', $tmux], 'ZZNONEB plain', 'ZZNONEB'],
        'a slash command' => ['/ZZNONEC arg', [$other], '/ZZNONEC arg', 'ZZNONEC'],
        'a slash command after leading space' => ["  \n /ZZNONED arg \n", [$other], '/ZZNONED arg', 'ZZNONED'],
    ] as $label => [$text, $roster, $arrives, $token]) {
        ms_outcome(ms_send($target, $text, ['roster' => $roster]), 'sent', null, false, $label);
        assert_equal($arrives, ms_first_delivered($m, $token), "{$label}: the trimmed text arrives with no block");
        ms_wait_process($m, $target, 'idle');
    }

    $text = 'ZZSLASHLATER look at /tmp/x';
    ms_send($target, $text, ['roster' => [$other]]);
    assert_equal(ms_block($text, [ms_roster_line($other)]), ms_first_delivered($m, 'ZZSLASHLATER'), 'a / later in the text does not drop the roster');
});

inbox_group('roster: 20 recipients, a 4000 character text, and the same block on a resend', static function () use ($root, $m): void {
    $target = ms_running($root, $m);
    $others = array_map(static fn (): string => ms_claude($root), range(1, 19));
    $text = 'ZZBIG' . str_repeat('b', 3995);
    ms_outcome(ms_send($target, $text, ['roster' => array_merge([$target], $others)]), 'sent', null, false, 'the limit is on the typed text, not on the block');
    $lines = explode("\n", ms_first_delivered($m, 'ZZBIG'));
    assert_equal(19, count($lines) - 4, '19 other recipients are listed');
    ms_wait_process($m, $target, 'idle');

    $once = 'ZZBLOCKTWICE HOOKONCE note';
    ms_outcome(ms_send($target, $once, ['roster' => [$others[0]]]), 'sent', null, true, 'resend with a roster');
    wait_until(static fn (): bool => count(ms_delivered($m, 'ZZBLOCKTWICE')) === 2, 3.0);
    $expected = ms_block($once, [ms_roster_line($others[0])]);
    assert_equal([$expected, $expected], ms_delivered($m, 'ZZBLOCKTWICE'), 'both attempts carry the identical text, block appended once');
});

// ============================================================ partial failure

inbox_group('bulk_send: one call per recipient, failures do not spread', static function () use ($root, $m, $tmux): void {
    $first = ms_claude($root);
    $crash = ms_ollama($root);
    $last = ms_claude($root);
    $recipients = [$first, 'claude-headless-nope', $crash, $tmux, $last];
    $got = [];

    foreach ($recipients as $name) {
        $reply = ms_send($name, 'ZZPARTIAL note', ['roster' => $recipients]);
        $got[] = [$reply['outcome'] ?? null, $reply['reason'] ?? null];
    }

    assert_equal([['sent', null], ['skipped', 'gone'], ['failed', 'refused'], ['skipped', 'read_only'], ['sent', null]], $got, 'each recipient has its own result');
    wait_until(static fn (): bool => count(ms_delivered($m, 'ZZPARTIAL')) === 2, 3.0);
    $texts = ms_delivered($m, 'ZZPARTIAL');
    assert_equal(2, count($texts), 'exactly the two sendable Claude sessions got it');
    assert_true(isset($texts[0]) && str_contains($texts[0], ms_roster_line($last)) && !str_contains($texts[0], ms_roster_line($first)), 'the first one\'s roster lists the other, not itself');
    assert_true(isset($texts[1]) && str_contains($texts[1], ms_roster_line($first)) && !str_contains($texts[1], ms_roster_line($last)), 'and the last one\'s likewise');
});

// ============================================================ manager limits and absence (last: it replaces the manager)

inbox_group('bulk_send: the live process limit and a dead manager are failures, not retries', static function () use ($root, &$proxy): void {
    ms_stop($proxy);
    $small = start_manager($root, 'small', ['CLAUDE_HEADLESS_MAX_CHILDREN' => '1']);
    $proxy = ms_proxy($root, $small);
    $holder = ms_working($root, $small);
    $extra = ms_claude($root);
    $reply = ms_send($extra, 'ZZLIMITPROC note');
    ms_outcome($reply, 'failed', 'refused', false, 'process limit');
    assert_contains('Too many live Claude sessions', (string)($reply['message'] ?? ''), 'message is the manager\'s');
    assert_equal(1, count(ms_sends($root, $extra)), 'one attempt only');
    assert_true($holder !== $extra, 'the holder kept its slot');

    ms_stop($proxy);
    @unlink($root . '/proxy.sock');
    $dead = ms_claude($root);
    $own = dispatch_action(['action' => 'send_message', 'session' => $dead, 'text' => 'probe']);
    $reply = ms_send($dead, 'probe');
    ms_outcome($reply, 'failed', 'refused', false, 'manager down');
    assert_equal($own['message'] ?? null, $reply['message'] ?? null, 'the same text a single send gives');
});

test_exit();
