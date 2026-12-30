<?php

declare(strict_types=1);

/**
 * Phase 3 (dashboard Inbox), the answer round and "More context" in a real headless Chrome against the recording fake
 * host agent (tests/fixtures/inbox_agent.php, which logs every request), written from the Contract (v1.2). The round and
 * the context sheet are found through their hooks (#ui-round-open, #ui-round-dialog, [data-round-progress],
 * data-act=round-skip|round-close|round-open|round-context|round-send, [data-round-reply], #ui-context-dialog with
 * [data-context-facts|summary|ask], data-act=summarize|ask-context); only the answer options, "Type something",
 * "Already handled", "Open session to answer" and the summary wording are read as text. Intent notes per group:
 *  - opening: the button opens a dialog at "1 of N", oldest waiting first; every step has Skip, More context, Open
 *    session and Close;
 *  - answering: an option button posts option, expected_label and expected_request_id (none when the detail has no
 *    request id); "Type something" opens an inline box and posts the text; the round advances after an answer;
 *  - fresh detail: each step reads session_detail when it is shown, later steps are not prefetched;
 *  - already handled: a step whose fresh detail has an inbox bucket other than needs_prompt says "Already handled", advances by
 *    itself, posts nothing; after the last step the round says "All caught up", closes after about 1.5 s and the dashboard refreshes;
 *  - refused answer: the host's message is shown and the step is read again;
 *  - prompts only: cards waiting for a run, a review or a decision are not part of the round;
 *  - open ask (a needs_prompt card with no pending prompt): shows the status line and the newest message as plain text (capped, never rendered as HTML)
 *    with a reply box that sends through the normal send path (data-act=round-send);
 *  - open in the session: only a prompt the session page cannot answer either (an option-less prompt, a read-only session)
 *    says "Open session to answer"; folder-trust, multi-question and tmux prompts are answered in place (Contract 10, see
 *    test_ui_round_answers_browser.php);
 *  - more context: recorded facts need no model call, Summarize asks for one summary and labels it (and is hidden when
 *    the host says summaries are off), failures show their reason, "Ask the session" only for a card with no pending prompt in a
 *    writable session (headless and writable is not false; a tmux session never is, nor is it offered a reply box);
 *  - no empty section (Contract 14.10): in the More context sheet every section that is drawn has something besides its
 *    heading; a part with nothing to show (no "Ask the session" offer, no Summarize with summaries off, no recorded
 *    facts) is hidden entirely, not drawn as a bare box or heading;
 *  - session page: a pending prompt has a More context button beside it; it marks the session seen after its first render and
 *    again on a line change, at most every 20 s and never while hidden; the archived page never marks.
 * Skips (exit 0) when no Chrome is installed.
 */

require __DIR__ . '/lib/assert.php';
require __DIR__ . '/lib/inbox.php';
require __DIR__ . '/lib/inbox_browser.php';

$scratch = sys_get_temp_dir() . '/sessioneer-test-inbox-round-' . getmypid();
$now = time();

/** Three pending prompts, oldest first by `since`, listed newest first. @return list<array<string, mixed>> */
function iur_prompts(int $now): array
{
    return [
        inbox_ui_row('q-new', 'needs_prompt', ['since' => $now - 100, 'activity' => $now - 100]),
        inbox_ui_row('q-mid', 'needs_prompt', ['since' => $now - 2000, 'activity' => $now - 2000]),
        inbox_ui_row('q-old', 'needs_prompt', ['since' => $now - 9000, 'activity' => $now - 9000]),
    ];
}

/** An open question a Codex session left in its reply: needs_prompt with no pending prompt. @param array<string, mixed> $over @return array<string, mixed> */
function iur_ask_row(string $name, array $over = []): array
{
    $over['record'] = (array)($over['record'] ?? []) + ['state' => ['value' => 'Waiting on Andres to decide: pick a name', 'at' => $over['since'] ?? time() - 600]];

    return inbox_ui_row($name, 'needs_prompt', $over + ['status' => 'idle', 'blocked_reason' => null, 'prompt_context' => null, 'prompt_options' => [], 'prompt_request_id' => null]);
}

const IUR_ROUND = '#ui-round-dialog';
const IUR_CONTEXT = '#ui-context-dialog';

/** Opens the dashboard and the answer round through #ui-round-open. */
function iur_open_round(array &$page, string $base, int $cards): bool
{
    if (!ibb_open($page, $base, '/', [], true, $cards)) {
        return false;
    }

    $ok = cdp_evaluate($page, "(function () { var b = document.getElementById('ui-round-open'); if (!b) { return false; } b.click(); return true; }())") === true;
    ibb_wait($page, "window.__ib.dialogOpen('" . IUR_ROUND . "')");
    ibb_wait($page, "(function () { var p = document.querySelector('#ui-round-dialog [data-round-progress]'); return !!p && window.__ib.norm(p.textContent) !== ''; }())");

    return $ok;
}

/** True when the text of the scope matches the pattern; waits for it. */
function iur_matches(array &$page, string $pattern, string $scope = IUR_ROUND, float $timeout = 4.0): bool
{
    $deadline = microtime(true) + $timeout;

    do {
        if (preg_match($pattern, ibb_text($page, $scope)) === 1) {
            return true;
        }

        usleep(100000);
    } while (microtime(true) < $deadline);

    return false;
}

/** True when [data-round-progress] reads "$n of $total"; waits for it. */
function iur_progress(array &$page, int $n, int $total, float $timeout = 4.0): bool
{
    return iur_matches($page, '/\b' . $n . ' of ' . $total . '\b/', IUR_ROUND . ' [data-round-progress]', $timeout);
}

/** Taps an answer option of the round by its label, with or without a leading "1. " number. */
function iur_option(array &$page, string $label): bool
{
    return cdp_evaluate($page, 'window.__ib.clickRe(' . json_encode('(^|\. )' . preg_quote($label, '/') . '$') . ', ' . json_encode(IUR_ROUND) . ')') === true;
}

/** Taps a round button by its data-act. */
function iur_act(array &$page, string $act): bool
{
    return ibb_act($page, $act, IUR_ROUND);
}

/** Opens More context from the open round step. */
function iur_open_context(array &$page): bool
{
    $ok = iur_act($page, 'round-context');
    ibb_wait($page, "window.__ib.dialogOpen('" . IUR_CONTEXT . "')");
    ibb_wait($page, "(function () { var f = document.querySelector('#ui-context-dialog [data-context-facts]'); return !!f && window.__ib.shown(f); }())");

    return $ok;
}

/** Waits until the fake host has logged $count requests of this action for the session. @return list<array<string, mixed>> */
function iur_wait_requests(string $logPath, string $action, ?string $session, int $count = 1, float $timeout = 4.0): array
{
    $deadline = microtime(true) + $timeout;

    do {
        $found = inbox_requests($logPath, $action, $session);

        if (count($found) >= $count) {
            return $found;
        }

        usleep(100000);
    } while (microtime(true) < $deadline);

    return $found;
}

/** The request without the logger's time key. @return array<string, mixed> */
function iur_clean(array $request): array
{
    unset($request['_t']);

    return $request;
}

$stack = inbox_start_stack($scratch, ['rows' => iur_prompts($now)]);
$base = $stack['base'];
$log = $stack['log_path'];
register_shutdown_function(static function () use ($stack): void {
    ($stack['stop'])();
});

$chrome = ibb_chrome();

if ($chrome === null) {
    test_exit();
}

[$browser, $page] = $chrome;
$set = static function (array $rows, array $extra = []) use ($stack): void {
    ($stack['state'])(['rows' => $rows] + $extra);
    ($stack['clear_log'])();
};
$group = static function (string $title, callable $body) use (&$page): void {
    inbox_group($title, static function () use ($body, &$page): void {
        $body();
        assert_equal([], cdp_drain_console_errors($page), 'no uncaught exception or console error');
    });
};

try {
    cdp_set_viewport($page, 390, 844, 1.0, true);

    $group('Opening: #ui-round-open, "1 of N", oldest first, four controls on every step', static function () use (&$page, $base, $set, $now, $log): void {
        $set(iur_prompts($now));
        ibb_open($page, $base, '/', [], true, 3);
        assert_equal('3', ibb($page, "String((document.getElementById('ui-round-open') || document.body).getAttribute('data-count'))"), '#ui-round-open carries data-count 3');
        assert_true(iur_open_round($page, $base, 3), 'the button opens #ui-round-dialog');
        assert_true(iur_progress($page, 1, 3), 'the first step reads "1 of 3" in [data-round-progress]');
        assert_contains('q-old', ibb_text($page, IUR_ROUND), 'and is the session that has waited longest');

        foreach ([1 => 'q-old', 2 => 'q-mid'] as $step => $name) {
            foreach (['round-skip', 'round-context', 'round-open', 'round-close'] as $control) {
                assert_true(ibb_has_act($page, $control, IUR_ROUND), "step {$step} has {$control}");
            }

            if ($step === 1) {
                assert_true(iur_act($page, 'round-skip'), 'Skip is tapped');
                assert_true(iur_progress($page, 2, 3) && str_contains(ibb_text($page, IUR_ROUND), 'q-mid'), 'the second step is "2 of 3", the next oldest');
            }
        }

        assert_equal('/session?session=q-mid', ibb($page, 'window.__ib.hrefOf("round-open", ' . json_encode(IUR_ROUND) . ')'), 'Open session is a link to that session');
        assert_true(iur_act($page, 'round-close'), 'Close is tapped');
        assert_true(ibb_wait($page, "!window.__ib.dialogOpen('" . IUR_ROUND . "')"), 'and the round is gone');
        assert_equal([], inbox_requests($log, 'answer_prompt'), 'nothing was answered by skipping or closing');
    });

    $group('Answering: option buttons post the label and the request id, then advance', static function () use (&$page, $base, $set, $now, $log): void {
        $set(iur_prompts($now));
        iur_open_round($page, $base, 3);
        assert_contains('Do you want to proceed?', ibb_text($page, IUR_ROUND), 'the step shows the question');
        assert_true(iur_option($page, 'Yes'), 'the Yes option is a button, tapped');
        $posted = iur_wait_requests($log, 'answer_prompt', 'q-old');
        assert_equal(1, count($posted), 'one answer is posted');
        assert_equal(['action' => 'answer_prompt', 'session' => 'q-old', 'option' => 1, 'expected_label' => 'Yes', 'expected_request_id' => 'req-q-old'], iur_clean($posted[0] ?? []), 'with the option number, the label and the request id of what was read');
        assert_true(iur_progress($page, 2, 3), 'the round moves to "2 of 3"');
        assert_equal([], inbox_requests($log, 'answer_prompt', 'q-mid'), 'the next prompt was not answered');
    });

    $group('Fresh detail per step, no prefetch of later steps', static function () use (&$page, $base, $set, $now, $log): void {
        $set(iur_prompts($now));
        iur_open_round($page, $base, 3);
        assert_true(count(iur_wait_requests($log, 'session_detail', 'q-old')) >= 1, 'step 1 reads its own session_detail');
        usleep(300000); // a settle time for the two negative checks below: nothing to wait for.
        assert_equal([], inbox_requests($log, 'session_detail', 'q-mid'), 'step 2 has not been read while step 1 is shown');
        assert_equal([], inbox_requests($log, 'session_detail', 'q-new'), 'nor step 3');
        iur_act($page, 'round-skip');
        iur_progress($page, 2, 3);
        assert_true(count(iur_wait_requests($log, 'session_detail', 'q-mid')) >= 1, 'step 2 is read when it is shown');
        assert_equal([], inbox_requests($log, 'session_detail', 'q-new'), 'and step 3 still is not');
    });

    $group('A prompt that changed between list and step is shown as the detail has it', static function () use (&$page, $base, $set, $now): void {
        $set(iur_prompts($now), ['detail_sequences' => ['q-old' => [['blocked_reason' => 'A different question now?', 'prompt_options' => [['number' => 1, 'label' => 'Fresh option']], 'prompt_request_id' => 'req-fresh']]]]);
        iur_open_round($page, $base, 3);
        assert_true(iur_matches($page, '/A different question now\?/'), 'the step shows the question from the fresh detail');
        assert_true(iur_option($page, 'Fresh option'), 'and its option');
    });

    $group('No request id in the detail: none is sent', static function () use (&$page, $base, $set, $now, $log): void {
        $set([inbox_ui_row('plain', 'needs_prompt', ['prompt_request_id' => null, 'since' => $now - 100])]);
        iur_open_round($page, $base, 1);
        iur_option($page, 'No');
        $posted = iur_wait_requests($log, 'answer_prompt', 'plain');
        assert_equal(['action' => 'answer_prompt', 'session' => 'plain', 'option' => 2, 'expected_label' => 'No'], iur_clean($posted[0] ?? []), 'the answer has the label and no request id key');
    });

    $group('Type something: an inline box, posted as text', static function () use (&$page, $base, $set, $now, $log): void {
        $set([inbox_ui_row('free', 'needs_prompt', ['since' => $now - 100, 'prompt_options' => [['number' => 1, 'label' => 'Yes'], ['number' => 2, 'label' => 'Type something.']]])]);
        iur_open_round($page, $base, 1);
        assert_equal(0, ibb($page, 'window.__ib.fieldShown(' . json_encode(IUR_ROUND) . ')'), 'no text box before it is asked for');
        assert_true(ibb($page, 'window.__ib.clickRe("Type something", ' . json_encode(IUR_ROUND) . ')') === true, 'the Type something option is tapped');
        assert_true(ibb_wait($page, 'window.__ib.fieldShown(' . json_encode(IUR_ROUND) . ') >= 1'), 'a text box opens in the step');
        assert_true(ibb($page, 'window.__ib.setField("my own answer", ' . json_encode(IUR_ROUND) . ')') === true, 'text is typed');
        assert_true(iur_act($page, 'round-send'), 'and sent with the Send button (data-act=round-send)');
        $posted = iur_wait_requests($log, 'answer_prompt_with_text', 'free');
        assert_equal('my own answer', $posted[0]['text'] ?? null, 'the typed text is posted');
        assert_equal('req-free', $posted[0]['expected_request_id'] ?? null, 'with the request id of the prompt read');
    });

    $group('Already handled: said when the fresh detail is not needs_prompt, advances by itself, posts nothing; "All caught up" after the last step', static function () use (&$page, $base, $set, $now, $log): void {
        $gone = ['status' => 'idle', 'working' => false, 'blocked_reason' => null, 'prompt_options' => [], 'prompt_request_id' => null, 'prompt_context' => null, 'inbox' => ['bucket' => 'idle', 'since' => $now - 9000, 'blocks' => 0, 'project' => ['key' => 'alpha', 'label' => 'alpha'], 'unread' => false, 'changes' => []]];
        $set(iur_prompts($now), ['detail_sequences' => ['q-old' => [$gone]]]);
        iur_open_round($page, $base, 3);
        assert_true(iur_matches($page, '/Already handled/'), 'the step says "Already handled"');
        assert_true(iur_progress($page, 2, 3, 5.0), 'and moves on by itself to "2 of 3"');
        assert_equal([], inbox_requests($log, 'answer_prompt'), 'no answer was posted for it');
        assert_equal([], inbox_requests($log, 'answer_prompt_with_text'), 'no typed answer either');
    });

    $group('All caught up: after the last step, closes after about 1.5 s and the dashboard refreshes', static function () use (&$page, $base, $set, $now, $stack, $log): void {
        $pending = inbox_ui_row('last-1', 'needs_prompt', ['since' => $now - 100]);
        $set([$pending]);
        iur_open_round($page, $base, 1);
        assert_true(iur_progress($page, 1, 1), 'one step, "1 of 1"');
        // The host now shows the prompt answered, so the refresh after the round has something new to show.
        ($stack['state'])(['rows' => [inbox_ui_row('last-1', 'idle', ['activity' => $now - 5])]]);
        iur_option($page, 'Yes');
        assert_true(iur_matches($page, '/All caught up/'), 'after the last answer the round says "All caught up"');
        $shownAt = microtime(true);
        assert_true(ibb_wait($page, "!window.__ib.dialogOpen('" . IUR_ROUND . "')", 5.0), 'and closes by itself');
        $after = microtime(true) - $shownAt;
        assert_true($after >= 0.5 && $after <= 4.0, 'after about 1.5 s (took ' . round($after, 2) . ' s from first sight)');
        assert_true(ibb_wait($page, "window.__ib.sections().groups.every(function (g) { return g.key.indexOf('needs_') !== 0; })", 5.0), 'and the dashboard refreshed: no needs_* section is left');

        $gone = ['status' => 'idle', 'working' => false, 'blocked_reason' => null, 'prompt_options' => [], 'prompt_request_id' => null, 'prompt_context' => null, 'inbox' => ['bucket' => 'idle', 'since' => $now - 100, 'blocks' => 0, 'project' => ['key' => 'alpha', 'label' => 'alpha'], 'unread' => false, 'changes' => []]];
        $set([inbox_ui_row('last-2', 'needs_prompt', ['since' => $now - 100])], ['detail_sequences' => ['last-2' => [$gone]]]);
        iur_open_round($page, $base, 1);
        assert_true(iur_matches($page, '/Already handled/'), 'a last step that is already handled says so');
        assert_true(iur_matches($page, '/All caught up/', IUR_ROUND, 5.0), 'and then "All caught up"');
        assert_equal([], inbox_requests($log, 'answer_prompt'), 'with nothing posted');
    });

    $group('Prompts only: run, review and decide cards are not in the round', static function () use (&$page, $base, $set, $now, $log): void {
        $waits = [inbox_ui_row('w-run', 'needs_run', ['since' => $now - 9000]), inbox_ui_row('w-review', 'needs_review', ['since' => $now - 8000]), inbox_ui_row('w-decide', 'needs_decide', ['since' => $now - 7000])];
        $set(array_merge($waits, [inbox_ui_row('only', 'needs_prompt', ['since' => $now - 100])]));
        iur_open_round($page, $base, 4);
        assert_true(iur_progress($page, 1, 1), 'one step for the one prompt, "1 of 1"');
        assert_contains('Title only', ibb_text($page, IUR_ROUND), 'and it is the prompt, though the others have waited longer');
        assert_equal(0, count(inbox_requests($log, 'session_detail', 'w-run')) + count(inbox_requests($log, 'session_detail', 'w-review')) + count(inbox_requests($log, 'session_detail', 'w-decide')), 'the other waits are never fetched for it');
        $set($waits);
        ibb_open($page, $base, '/', [], true, 3);
        assert_equal(false, ibb($page, "window.__ib.shown(document.getElementById('ui-round-open'))"), 'with no prompt there is no Answer round button');
    });

    $group('Refused answer: the host message is shown and the step is read again', static function () use (&$page, $base, $set, $now, $log): void {
        $set([inbox_ui_row('stale', 'needs_prompt', ['since' => $now - 100])], ['replies' => ['answer_prompt' => ['ok' => false, 'message' => 'The prompt is not the one you read']]]);
        iur_open_round($page, $base, 1);
        $before = count(inbox_requests($log, 'session_detail', 'stale'));
        iur_option($page, 'Yes');
        assert_true(iur_matches($page, '/The prompt is not the one you read/'), 'the host message is shown');
        $deadline = microtime(true) + 4;

        do {
            $after = count(inbox_requests($log, 'session_detail', 'stale'));
            usleep(100000);
        } while ($after <= $before && microtime(true) < $deadline);

        assert_true($after > $before, 'the step reads session_detail again');
        assert_true(iur_progress($page, 1, 1), 'and stays on the same step');
    });

    $group('Open ask: status line, the newest message as plain text, a reply box', static function () use (&$page, $base, $set, $now, $log): void {
        $long = '<b>bold</b> ' . str_repeat('lorem ipsum ', 400) . 'TAILMARKER';
        $set([iur_ask_row('wait-1', ['since' => $now - 100, 'last_message' => ['role' => 'assistant', 'timestamp' => '2026-01-01T12:05:00Z', 'blocks' => [['kind' => 'text', 'text' => $long]], 'line' => 9]])]);
        iur_open_round($page, $base, 1);
        $text = ibb_text($page, IUR_ROUND);
        assert_contains('Waiting on Andres to decide: pick a name', $text, 'the status line is shown');
        assert_contains('<b>bold</b>', $text, 'the message is shown as text: the tag is visible, not applied');
        assert_equal(0, ibb($page, "document.querySelectorAll('#ui-round-dialog b').length"), 'no bold element was made from it');
        assert_true(!str_contains($text, 'TAILMARKER'), 'a long message is cut');
        assert_true(strlen($text) < 3200, 'to about 2000 characters');
        assert_equal(true, ibb($page, "(function () { var r = document.querySelector('#ui-round-dialog [data-round-reply]'); return !!r && window.__ib.shown(r); }())"), 'a reply box ([data-round-reply]) is there');
        assert_true(ibb($page, 'window.__ib.fill("#ui-round-dialog [data-round-reply]", "pick the blue one")') === true, 'the reply is typed');
        assert_true(iur_act($page, 'round-send'), 'and sent with data-act=round-send');
        $sent = iur_wait_requests($log, 'send_message', 'wait-1');
        assert_equal('pick the blue one', $sent[0]['text'] ?? null, 'through the normal send path');
        assert_equal([], inbox_requests($log, 'answer_prompt'), 'and not as a prompt answer');
    });

    $group('Blocked prompt: the agent text before it is shown above the question, once', static function () use (&$page, $base, $set, $now): void {
        $said = ['role' => 'assistant', 'timestamp' => '2026-01-01T12:05:00Z', 'blocks' => [['kind' => 'text', 'text' => 'Tests pass. Ready to push.']], 'line' => 9];
        $set([inbox_ui_row('said', 'needs_prompt', ['since' => $now - 100, 'blocked_reason' => 'Push now?', 'last_message' => $said])]);
        iur_open_round($page, $base, 1);
        $text = ibb_text($page, IUR_ROUND);
        assert_contains('Tests pass. Ready to push.', $text, 'the preceding agent text is shown');
        assert_equal(1, substr_count($text, 'Tests pass. Ready to push.'), 'exactly once');
        $order = ibb($page, "(function () { var t = window.__ib.norm(document.querySelector('#ui-round-dialog').textContent); return t.indexOf('Tests pass') >= 0 && t.indexOf('Tests pass') < t.indexOf('Push now?'); }())");
        assert_equal(true, $order, 'above the question');
        assert_true(iur_option($page, 'Yes'), 'and the options still render');

        $set([inbox_ui_row('mine', 'needs_prompt', ['since' => $now - 100, 'blocked_reason' => 'Push now?', 'last_message' => ['role' => 'user', 'blocks' => [['kind' => 'text', 'text' => 'USERTEXT']], 'line' => 3]])]);
        iur_open_round($page, $base, 1);
        assert_true(!str_contains(ibb_text($page, IUR_ROUND), 'USERTEXT'), 'a user message is not shown as agent text');
        assert_equal(0, ibb($page, "document.querySelectorAll('#ui-round-dialog .ui-round-message-text').length"), 'and no text element is drawn');
        assert_true(iur_matches($page, '/Push now\?/'), 'while the prompt still renders');
    });

    $group('Prompts the round cannot answer say "Open session to answer"', static function () use (&$page, $base, $set, $now): void {
        $cases = [
            'bare' => ['prompt_options' => []],
            'readonly' => ['runtime' => 'headless', 'writable' => false],
        ];

        foreach ($cases as $name => $over) {
            $set([inbox_ui_row("odd-{$name}", 'needs_prompt', ['since' => $now - 100] + $over)]);
            iur_open_round($page, $base, 1);
            assert_true(iur_matches($page, '/Open session to answer/'), "{$name}: the step says to open the session");
            assert_equal(false, ibb($page, 'window.__ib.hasRe("(^|\\\\. )(Yes|No)$", ' . json_encode(IUR_ROUND) . ')'), "{$name}: and has no answer buttons (probed without clicking)");
            assert_true(ibb_has_act($page, 'round-skip', IUR_ROUND) && ibb_has_act($page, 'round-open', IUR_ROUND), "{$name}: but Skip and Open session are still there");
        }
    });

    $group('More context: recorded facts without a model call, Summarize on demand', static function () use (&$page, $base, $set, $now, $log): void {
        $commit = ['sha' => 'abc1234' . str_repeat('d', 33), 'subject' => 'Add inbox tests'];
        $set([iur_ask_row('mc-1', ['since' => $now - 100, 'record' => [
            'goal' => ['value' => 'Name the project', 'at' => $now - 8000], 'now' => ['value' => 'writing the tests', 'at' => $now - 500],
            'decided' => ['value' => ['Decided by default: use haiku'], 'at' => $now - 400], 'last_commit' => ['value' => $commit, 'at' => $now - 300],
            'last_test' => ['value' => ['command' => 'pest', 'ok' => true], 'at' => $now - 200], 'state' => ['value' => 'Waiting on Andres to decide: pick a name', 'at' => $now - 100],
        ]])]);
        iur_open_round($page, $base, 1);
        assert_true(iur_open_context($page), 'More context (data-act=round-context) opens #ui-context-dialog');
        $facts = ibb_text($page, IUR_CONTEXT . ' [data-context-facts]');

        foreach (['Name the project', 'writing the tests', 'Decided by default: use haiku', 'abc1234', 'passed'] as $fact) {
            assert_contains($fact, $facts, "[data-context-facts] shows `{$fact}`");
        }

        assert_equal([], inbox_requests($log, 'session_summary'), 'no summary was asked for yet');
        assert_equal([], inbox_requests($log, 'ask_context'), 'and no message was sent to the session');
        assert_true(ibb_has_act($page, 'summarize', IUR_CONTEXT), 'a Summarize button (data-act=summarize) is offered');
        assert_true(ibb_act($page, 'summarize', IUR_CONTEXT), 'Summarize is tapped');
        $asked = iur_wait_requests($log, 'session_summary', 'mc-1');
        assert_equal(['action' => 'session_summary', 'session' => 'mc-1'], iur_clean($asked[0] ?? []), 'one summary is requested for that session');
        assert_true(iur_matches($page, '/Summary line one/', IUR_CONTEXT . ' [data-context-summary]'), 'the summary is shown in [data-context-summary]');
        assert_true(iur_matches($page, '/Summary by haiku, may be wrong/', IUR_CONTEXT . ' [data-context-summary]'), 'labelled "Summary by haiku, may be wrong"');
        assert_equal(1, count(inbox_requests($log, 'session_summary')), 'still just the one request');
    });

    $group('More context: a failed summary shows its reason, no summary label', static function () use (&$page, $base, $set, $now): void {
        foreach (['timeout' => 'The summary took too long', 'disabled' => 'Summaries are switched off', 'busy' => 'Another summary is running', 'unavailable' => 'No summary model is configured', 'failed' => 'The summary call failed'] as $reason => $message) {
            $set([iur_ask_row("mf-{$reason}", ['since' => $now - 100])], ['replies' => ['session_summary' => ['ok' => false, 'reason' => $reason, 'message' => $message]]]);
            iur_open_round($page, $base, 1);
            iur_open_context($page);
            ibb_act($page, 'summarize', IUR_CONTEXT);
            assert_true(iur_matches($page, '/' . preg_quote($message, '/') . '/', IUR_CONTEXT), "{$reason}: the host's message is shown");
            assert_true(!str_contains(ibb_text($page, IUR_CONTEXT), 'Summary by'), "{$reason}: and no summary label");
        }
    });

    $group('More context: "Ask the session" only without a pending prompt in a writable session', static function () use (&$page, $base, $set, $now, $log): void {
        $note = 'Sends one message; the session spends a turn of its own model.';
        $cases = [
            'ask-status' => [iur_ask_row('ask-status', ['since' => $now - 100]), true],
            'ask-prompt' => [inbox_ui_row('ask-prompt', 'needs_prompt', ['since' => $now - 100]), false],
            'ask-plan-review' => [iur_ask_row('ask-plan-review', ['since' => $now - 100, 'record' => ['state' => ['value' => 'Safe to archive this session.', 'at' => $now - 100]]]), false],
            'ask-tmux' => [iur_ask_row('ask-tmux', ['since' => $now - 100, 'runtime' => 'tmux', 'writable' => true]), false],
            'ask-readonly' => [iur_ask_row('ask-readonly', ['since' => $now - 100, 'runtime' => 'headless', 'writable' => false]), false],
        ];

        foreach ($cases as $name => [$row, $offered]) {
            $set([$row]);
            iur_open_round($page, $base, 1);
            iur_open_context($page);
            $part = ibb_text($page, IUR_CONTEXT . ' [data-context-ask]');
            assert_equal($offered, ibb_has_act($page, 'ask-context', IUR_CONTEXT), "{$name}: the ask-context button is " . ($offered ? 'offered' : 'not offered'));
            assert_equal($offered, str_contains($part, $note), "{$name}: the cost note is " . ($offered ? 'shown in [data-context-ask]' : 'absent'));
        }

        $set([$cases['ask-status'][0]]);
        iur_open_round($page, $base, 1);
        iur_open_context($page);
        assert_equal([], inbox_requests($log, 'ask_context'), 'nothing is sent on opening');
        assert_true(ibb_act($page, 'ask-context', IUR_CONTEXT), 'Ask the session is tapped');
        $asked = iur_wait_requests($log, 'ask_context', 'ask-status');
        assert_equal(['action' => 'ask_context', 'session' => 'ask-status'], iur_clean($asked[0] ?? []), 'ask_context is posted for that session');
        assert_equal(1, count($asked), 'and only once');
    });

    $group('More context: no section is drawn empty (Contract 14.10)', static function () use (&$page, $base, $set, $now): void {
        $goal = ['goal' => ['value' => 'Sheet goal text', 'at' => $now - 900]];
        $off = ['list_extra' => ['inbox_config' => ['interactive_limit' => 3, 'summary_enabled' => false, 'task_url_template' => null]]];
        $cases = [
            'pending prompt, ask not offered' => [inbox_ui_row('es-prompt', 'needs_prompt', ['since' => $now - 100, 'record' => $goal]), []],
            'tmux session, ask not offered' => [iur_ask_row('es-tmux', ['since' => $now - 100, 'runtime' => 'tmux', 'writable' => true, 'record' => $goal]), []],
            'read-only session, ask not offered' => [iur_ask_row('es-readonly', ['since' => $now - 100, 'runtime' => 'headless', 'writable' => false, 'record' => $goal]), []],
            'summaries off' => [iur_ask_row('es-nosum', ['since' => $now - 100, 'record' => $goal]), $off],
            'summaries off and no ask' => [inbox_ui_row('es-nosum-prompt', 'needs_prompt', ['since' => $now - 100, 'record' => $goal]), $off],
            'nothing recorded' => [inbox_ui_row('es-bare', 'needs_prompt', ['since' => $now - 100]), []],
        ];
        $probe = "(function () { var d = document.querySelector('#ui-context-dialog'); var out = {shown: 0, empty: []}; Array.prototype.slice.call(d.querySelectorAll('section, [data-context-facts], [data-context-summary], [data-context-ask]')).forEach(function (el) { if (!window.__ib.shown(el) || el.getBoundingClientRect().height <= 0) { return; } var heading = el.querySelector('h2, h3, h4'); var own = window.__ib.norm(el.innerText); if (heading && el.contains(heading)) { own = window.__ib.norm(own.replace(window.__ib.norm(heading.innerText), '')); } out.shown++; if (own === '') { out.empty.push(el.getAttribute('data-context-ask') !== null ? 'ask' : (el.getAttribute('aria-label') || el.tagName.toLowerCase())); } }); return out; }())";

        foreach ($cases as $label => [$row, $extra]) {
            $set([$row], $extra);
            iur_open_round($page, $base, 1);
            iur_open_context($page);
            $read = (array)ibb($page, $probe);
            assert_true(($read['shown'] ?? 0) >= 1, "{$label}: the sheet draws at least one section");
            assert_equal([], $read['empty'] ?? ['unreadable'], "{$label}: no drawn section is empty (an empty one should be hidden)");
        }
    });

    $group('More context from a needs-you card on the dashboard', static function () use (&$page, $base, $set, $now): void {
        $set([inbox_ui_row('card-mc', 'needs_decide', ['since' => $now - 100, 'record' => ['goal' => ['value' => 'Card goal text', 'at' => $now - 900]]])]);
        ibb_open($page, $base, '/', [], true, 1);
        assert_equal(true, ibb($page, "window.__ib.cardAct('card-mc', 'more-context')"), 'the card button (data-act=more-context) is tapped');
        ibb_wait($page, "window.__ib.dialogOpen('" . IUR_CONTEXT . "')");
        assert_true(iur_matches($page, '/Card goal text/', IUR_CONTEXT . ' [data-context-facts]'), 'the recorded facts of that session show');
    });

    $group('The session page marks the session seen, the archived page does not', static function () use (&$page, $base, $set, $log, $stack): void {
        $set([inbox_ui_row('seen-1', 'idle', ['inbox' => ['unread' => true]])]);
        assert_true(cdp_navigate($page, $base . '/session?session=seen-1'), 'the session page loads');
        $posted = iur_wait_requests($log, 'mark_seen', 'seen-1', 1, 6.0);
        assert_true(count($posted) >= 1, 'a mark_seen for the session is posted after its first render');
        assert_equal(['action' => 'mark_seen', 'session' => 'seen-1'], iur_clean($posted[0] ?? []), 'with only the session name');
        ($stack['clear_log'])();
        assert_true(cdp_navigate($page, $base . '/archived-session?agent_session_id=99999999-8888-4777-a666-555555555555'), 'the archived page loads');
        sleep(2);
        assert_equal([], inbox_requests($log, 'mark_seen'), 'it posts no mark_seen');
    });

    $group('Open ask: reply box only for a writable headless session', static function () use (&$page, $base, $set, $now): void {
        $cases = ['reply-ok' => [[], true], 'reply-tmux' => [['runtime' => 'tmux', 'writable' => true], false], 'reply-readonly' => [['runtime' => 'headless', 'writable' => false], false]];

        foreach ($cases as $name => [$over, $offered]) {
            $set([iur_ask_row($name, ['since' => $now - 100] + $over)]);
            iur_open_round($page, $base, 1);
            assert_true(iur_matches($page, '/Waiting on Andres to decide: pick a name/'), "{$name}: the status line shows");
            assert_equal($offered, ibb($page, "(function () { var r = document.querySelector('#ui-round-dialog [data-round-reply]'); return !!r && window.__ib.shown(r); }())"), "{$name}: the reply box is " . ($offered ? 'there' : 'not offered'));
            assert_equal($offered, ibb_has_act($page, 'round-send', IUR_ROUND), "{$name}: and so is the Send button");
        }
    });

    $group('More context: no Summarize when the host says summaries are off', static function () use (&$page, $base, $set, $now): void {
        $row = iur_ask_row('sum-off', ['since' => $now - 100, 'record' => ['goal' => ['value' => 'Still shown goal', 'at' => $now - 900]]]);
        $set([$row], ['list_extra' => ['inbox_config' => ['interactive_limit' => 3, 'summary_enabled' => false, 'task_url_template' => null]]]);
        iur_open_round($page, $base, 1);
        iur_open_context($page);
        assert_contains('Still shown goal', ibb_text($page, IUR_CONTEXT . ' [data-context-facts]'), 'the recorded facts still show');
        assert_equal(false, ibb_has_act($page, 'summarize', IUR_CONTEXT), 'but there is no Summarize button (data-summary-enabled=0)');
        $set([$row], ['list_extra' => ['inbox_config' => ['interactive_limit' => 3, 'summary_enabled' => true, 'task_url_template' => null]]]);
        iur_open_round($page, $base, 1);
        iur_open_context($page);
        assert_equal(true, ibb_has_act($page, 'summarize', IUR_CONTEXT), 'with summaries on it is there');
    });

    $group('The session page: More context beside a pending prompt', static function () use (&$page, $base, $set, $now): void {
        $set([inbox_ui_row('sp-prompt', 'needs_prompt', ['since' => $now - 100, 'record' => ['goal' => ['value' => 'Session page goal', 'at' => $now - 900]]]), inbox_ui_row('sp-idle', 'idle')]);
        assert_true(cdp_navigate($page, $base . '/session?session=sp-prompt'), 'the session page of a pending prompt loads');
        ibb_install($page);
        assert_true(ibb_wait($page, "(function () { var b = document.querySelector('[data-act=\"more-context\"]'); return !!b && window.__ib.shown(b); }())", 8.0), 'a More context button (data-act=more-context) is shown');
        assert_equal(true, ibb($page, "(function () { var p = document.querySelector('[data-prompt-options], .sess-prompt'); return !!p && window.__ib.shown(p); }())"), 'while the pending prompt itself is on screen');
        assert_true(ibb_act($page, 'more-context'), 'tapping it');
        assert_true(ibb_wait($page, "window.__ib.dialogOpen('" . IUR_CONTEXT . "')", 5.0), 'opens #ui-context-dialog');
        assert_true(iur_matches($page, '/Session page goal/', IUR_CONTEXT . ' [data-context-facts]'), 'with that session\'s recorded facts');
        assert_true(cdp_navigate($page, $base . '/session?session=sp-idle'), 'the session page of an idle session loads');
        ibb_install($page);
        usleep(1500000); // a settle time for a negative check: nothing appears
        assert_equal(false, ibb_has_act($page, 'more-context'), 'with no pending prompt there is no More context button');
    });

    $group('The session page marks seen again on a line change: at most every 20 s, never while hidden', static function () use (&$page, $base, $stack, $now, $log): void {
        $row = inbox_ui_row('remark-1', 'idle', ['inbox' => ['unread' => true]]);
        $withLine = static fn (int $line): array => ['rows' => [$row], 'details' => ['remark-1' => ['last_message' => ['role' => 'assistant', 'timestamp' => '2026-01-01T12:05:00Z', 'blocks' => [['kind' => 'text', 'text' => "Message at line {$line}"]], 'line' => $line]]]];
        $marks = static fn (): int => count(inbox_requests($log, 'mark_seen', 'remark-1'));
        $hide = static fn (bool $hidden): string => "(function () { Object.defineProperty(document, 'hidden', { configurable: true, get: function () { return " . ($hidden ? 'true' : 'false') . "; } }); Object.defineProperty(document, 'visibilityState', { configurable: true, get: function () { return '" . ($hidden ? 'hidden' : 'visible') . "'; } }); document.dispatchEvent(new Event('visibilitychange')); return true; }())";
        ($stack['state'])($withLine(7));
        ($stack['clear_log'])();
        assert_true(cdp_navigate($page, $base . '/session?session=remark-1'), 'the session page loads');
        assert_true(count(iur_wait_requests($log, 'mark_seen', 'remark-1', 1, 6.0)) === 1, 'the first render marks it seen once');
        $first = microtime(true);
        cdp_evaluate($page, $hide(true));
        ($stack['state'])($withLine(8));
        sleep(23);
        assert_equal(1, $marks(), 'a new line while hidden marks nothing, even after 20 s');
        cdp_evaluate($page, $hide(false));
        $again = iur_wait_requests($log, 'mark_seen', 'remark-1', 2, 10.0);
        assert_equal(2, count($again), 'shown again with a changed line and more than 20 s gone: marked again (after ' . round(microtime(true) - $first) . ' s)');
        ($stack['state'])($withLine(9));
        sleep(6);
        assert_equal(2, $marks(), 'another line change within 20 s is throttled: no third mark');
    });

    $group('1440px: the round opens and reads "1 of N"', static function () use (&$page, $base, $set, $now): void {
        cdp_set_viewport($page, 1440, 900, 1.0, false);
        $set(iur_prompts($now));
        assert_true(iur_open_round($page, $base, 3), 'the round opens on a wide screen');
        assert_true(iur_progress($page, 1, 3), 'at "1 of 3"');
        assert_true(iur_option($page, 'Yes'), 'with its answer buttons');
        cdp_set_viewport($page, 390, 844, 1.0, true);
    });
} finally {
    cdp_close_page($page);
    cdp_shutdown($browser);
}

test_exit();
