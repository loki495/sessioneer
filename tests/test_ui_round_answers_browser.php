<?php

declare(strict_types=1);

/**
 * Contract 10 (the answer round answers every prompt in place), in a real headless Chrome against the recording fake host
 * agent (tests/fixtures/inbox_agent.php), written from the Contract only. The round is reached from the dashboard's
 * #ui-round-open; prompts are found through the hooks of Contract 10 ([data-act=round-answer|round-free] with data-number
 * and data-label, [data-option-desc], [data-round-multi], [data-round-q] with data-multi-select, data-act=round-multi-send);
 * the choices inside a multi-question form have no hook and are found by their label text. Intent notes per group:
 *  - a single prompt shown in full: the title, the "Awaiting approval: <tool>" context block, every option as
 *    "<number>. <label>", the folder-trust note, option descriptions taken from the AskUserQuestion tool input when the
 *    labels match (and only then);
 *  - answering in place: single-question options, folder-trust options and a tmux session's options post to
 *    /answer_prompt.php with the label and the request id and the round moves on; a refusal shows the host message;
 *  - multi-question: the form (header, question, options with descriptions, single or multi select, a free-text choice
 *    for each), nothing is sent while a question is unanswered or a chosen free text is empty ("Answer every question
 *    before sending."), the answers posted to /answer_multi_question.php are the session page's JSON
 *    (a number, a list of numbers, {text} for a typed answer, newlines flattened), the round advances, a refusal is shown;
 *  - still "Open session to answer": a Codex prompt answered outside Sessioneer (with its note), a prompt with neither
 *    options nor questions, and a read-only session;
 *  - an option number with markup in it is escaped in the shared prompt renderer (Contract 22), for both the answer and the
 *    free-text button;
 *  - the dashboard card is unchanged: it still opens the session for folder-trust, multi-question and terminal prompts and
 *    still offers its option buttons for a plain prompt of a headless session.
 * Skips (exit 0) when no Chrome is installed.
 */

require __DIR__ . '/lib/assert.php';
require __DIR__ . '/lib/inbox.php';
require __DIR__ . '/lib/inbox_browser.php';

$scratch = sys_get_temp_dir() . '/sessioneer-test-round-answers-' . getmypid();
$now = time();

const URA_ROUND = '#ui-round-dialog';

/** A pending-prompt row the round can reach. @param array<string, mixed> $over */
function ura_row(string $name, array $over = [], int $age = 100): array
{
    return inbox_ui_row($name, 'needs_prompt', ['since' => time() - $age, 'activity' => time() - $age] + $over);
}

/** @return list<array<string, mixed>> */
function ura_questions(): array
{
    return [
        ['header' => 'DB', 'question' => 'Which DB?', 'options' => [['label' => 'MySQL', 'description' => 'Server shared with prod'], ['label' => 'SQLite', 'description' => 'Single file']]],
        ['header' => 'Extras', 'question' => 'Which extras?', 'multiSelect' => true, 'options' => [['label' => 'Redis', 'description' => 'Cache and queues'], ['label' => 'Mail']]],
    ];
}

/** A multi-question row. @param array<string, mixed> $over */
function ura_multi(string $name, array $over = [], int $age = 100): array
{
    return ura_row($name, $over + ['blocked_reason' => 'Which DB?', 'prompt_multi_question' => true, 'prompt_questions' => ura_questions(), 'prompt_options' => [], 'prompt_context' => null, 'prompt_tool_name' => 'AskUserQuestion'], $age);
}

/** Opens the dashboard and the round, and waits for the first step. */
function ura_open_round(array &$page, string $base, int $cards): bool
{
    if (!ibb_open($page, $base, '/', [], true, $cards)) {
        return false;
    }

    $ok = cdp_evaluate($page, "(function () { var b = document.getElementById('ui-round-open'); if (!b) { return false; } b.click(); return true; }())") === true;
    ibb_wait($page, "window.__ib.dialogOpen('" . URA_ROUND . "')");
    ibb_wait($page, "(function () { var p = document.querySelector('#ui-round-dialog [data-round-progress]'); return !!p && window.__ib.norm(p.textContent) !== ''; }())");
    usleep(300000);

    return $ok;
}

/** True when the text of the scope matches the pattern; waits for it. */
function ura_matches(array &$page, string $pattern, string $scope = URA_ROUND, float $timeout = 4.0): bool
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

/** The option buttons of the step as {act, number, label, text}. @return list<array<string, mixed>> */
function ura_options(array &$page): array
{
    $read = ibb($page, "(function () { return Array.prototype.slice.call(document.querySelectorAll('#ui-round-dialog [data-act=\"round-answer\"], #ui-round-dialog [data-act=\"round-free\"]')).filter(window.__ib.shown).map(function (b) { return { act: b.getAttribute('data-act'), number: b.getAttribute('data-number'), label: b.getAttribute('data-label'), text: window.__ib.norm(b.textContent) }; }); }())");

    return is_array($read) ? array_values($read) : [];
}

/** Taps the option button with this label. */
function ura_tap(array &$page, string $label): bool
{
    return ibb($page, "(function (label) { var list = Array.prototype.slice.call(document.querySelectorAll('#ui-round-dialog [data-act=\"round-answer\"], #ui-round-dialog [data-act=\"round-free\"]')).filter(function (b) { return b.getAttribute('data-label') === label && window.__ib.shown(b); }); if (!list.length) { return false; } list[0].click(); return true; }(" . json_encode($label) . "))") === true;
}

/** The descriptions of the step as [data-option-desc] texts, and whether each sits with an option button. @return list<array{text: string, with_button: bool}> */
function ura_descriptions(array &$page): array
{
    $read = ibb($page, "(function () { return Array.prototype.slice.call(document.querySelectorAll('#ui-round-dialog [data-option-desc]')).filter(window.__ib.shown).map(function (d) { var btn = d.closest('[data-act]') || (d.parentElement && d.parentElement.querySelector('[data-act=\"round-answer\"], [data-act=\"round-free\"]')); return { text: window.__ib.norm(d.textContent), with_button: !!btn, owner: btn ? btn.getAttribute('data-label') : null }; }); }())");

    return is_array($read) ? array_values($read) : [];
}

/** The multi-question form as read: {forms, questions: [{multi, text, free_label}]}. @return array<string, mixed> */
function ura_form(array &$page): array
{
    $read = ibb($page, "(function () { var forms = document.querySelectorAll('#ui-round-dialog [data-round-multi]'); var qs = Array.prototype.slice.call(document.querySelectorAll('#ui-round-dialog [data-round-multi] [data-round-q]')); return { forms: forms.length, send: document.querySelectorAll('#ui-round-dialog [data-act=\"round-multi-send\"]').length, questions: qs.map(function (q) { return { multi: q.getAttribute('data-multi-select'), text: window.__ib.norm(q.innerText), inputs: q.querySelectorAll('input[type=radio], input[type=checkbox]').length }; }) }; }())");

    return is_array($read) ? $read : ['forms' => 0, 'send' => 0, 'questions' => []];
}

/**
 * Picks a choice of question $q (0-based) by its label text; "Type something" finds the free-text choice. A radio or checkbox
 * inside a label, a button or a select option are all understood. True when something was clicked.
 */
function ura_pick(array &$page, int $q, string $label): bool
{
    return ibb($page, "(function (qi, label) { var q = document.querySelectorAll('#ui-round-dialog [data-round-multi] [data-round-q]')[qi]; if (!q) { return false; }
      var norm = window.__ib.norm;
      var match = function (t) { return label === 'Type something' ? /^type something/i.test(t) : t === label || t.indexOf(label) === 0; };
      var labels = Array.prototype.slice.call(q.querySelectorAll('label, button, [role=radio], [role=checkbox]')).filter(function (e) { return match(norm(e.textContent)); });
      if (!labels.length) { return false; }
      var el = labels[0]; var input = el.querySelector('input') || (el.tagName === 'INPUT' ? el : null);
      if (input) { input.click(); } else { el.click(); }
      return true; }(" . $q . ", " . json_encode($label) . "))") === true;
}

/** Types into the text field of question $q. */
function ura_type(array &$page, int $q, string $text): bool
{
    return ibb($page, "(function (qi, text) { var q = document.querySelectorAll('#ui-round-dialog [data-round-multi] [data-round-q]')[qi]; var t = q && q.querySelector('textarea, input[type=text]'); if (!t) { return false; } t.hidden = false; t.value = text; t.dispatchEvent(new Event('input', { bubbles: true })); t.dispatchEvent(new Event('change', { bubbles: true })); return true; }(" . $q . ", " . json_encode($text) . "))") === true;
}

/** Waits for the host to have logged $count requests of this action. @return list<array<string, mixed>> */
function ura_wait(string $logPath, string $action, ?string $session = null, int $count = 1, float $timeout = 4.0): array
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

/** @param array<string, mixed> $request @return array<string, mixed> */
function ura_clean(array $request): array
{
    unset($request['_t']);

    return $request;
}

$stack = inbox_start_stack($scratch, ['rows' => [ura_row('boot')]]);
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

    $group('A permission prompt is shown in full', static function () use (&$page, $base, $set): void {
        $set([ura_row('perm', ['prompt_tool_name' => 'Bash', 'prompt_context' => "Bash command\n\n  rm -rf /tmp/probe-x", 'prompt_options' => [['number' => 1, 'label' => 'Yes'], ['number' => 2, 'label' => 'Yes, and always allow this'], ['number' => 3, 'label' => 'No']]])]);
        assert_true(ura_open_round($page, $base, 1), 'the round opens');
        $text = ibb_text($page, URA_ROUND);
        assert_contains('Do you want to proceed?', $text, 'the prompt title (blocked_reason)');
        assert_contains('Awaiting approval: Bash', $text, 'the context block is headed "Awaiting approval: <tool name>"');
        assert_contains('rm -rf /tmp/probe-x', $text, 'with the command being asked about');
        $options = ura_options($page);
        assert_equal(['1', '2', '3'], array_column($options, 'number'), 'every option is a button with data-number');
        assert_equal(['Yes', 'Yes, and always allow this', 'No'], array_column($options, 'label'), 'and data-label');
        assert_equal(['round-answer', 'round-answer', 'round-answer'], array_column($options, 'act'), 'all data-act=round-answer');
        assert_equal(['1. Yes', '2. Yes, and always allow this', '3. No'], array_map(static fn (string $t): string => (string)preg_replace('/\s+/', ' ', trim($t)), array_column($options, 'text')), 'each reads "<number>. <label>"');
        assert_true(!str_contains($text, 'This is a folder-trust prompt'), 'no folder-trust note on a plain permission prompt');
        assert_true(!str_contains($text, 'Open session to answer'), 'and no "Open session to answer"');
    });

    $group('A folder-trust prompt is shown with its note and answered in place', static function () use (&$page, $base, $set, $log): void {
        $set([ura_row('trust-1', ['prompt_request_id' => null, 'prompt_is_folder_trust' => true, 'blocked_reason' => 'Do you trust the files in this folder?', 'prompt_context' => null, 'prompt_options' => [['number' => 1, 'label' => 'Yes, I trust this folder'], ['number' => 2, 'label' => 'No, exit']]])]);
        ura_open_round($page, $base, 1);
        $text = ibb_text($page, URA_ROUND);
        assert_contains('Do you trust the files in this folder?', $text, 'the title');
        assert_contains('This is a folder-trust prompt: trusting lets the agent run code from this folder.', $text, 'the folder-trust note');
        assert_true(!str_contains($text, 'Open session to answer'), 'no "Open session to answer"');
        assert_equal(['Yes, I trust this folder', 'No, exit'], array_column(ura_options($page), 'label'), 'both options are buttons');
        assert_true(ura_tap($page, 'Yes, I trust this folder'), 'the first is tapped');
        $posted = ura_wait($log, 'answer_prompt', 'trust-1');
        assert_equal(['action' => 'answer_prompt', 'session' => 'trust-1', 'option' => 1, 'expected_label' => 'Yes, I trust this folder'], ura_clean($posted[0] ?? []), 'posted with the option and the label only: a folder-trust prompt has no request id');
        assert_true(ura_matches($page, '/All caught up/'), 'the round moves on (here: all caught up)');
    });

    $group('Option descriptions come from the tool input, for the labels that match', static function () use (&$page, $base, $set): void {
        $input = ['questions' => [['question' => 'Push now?', 'options' => [['label' => 'Push both', 'description' => 'Hook fix and docs'], ['label' => 'Wait', 'description' => 'After step 2'], ['label' => 'Renamed in the tool input', 'description' => 'Must not be shown']]]]];
        $set([ura_row('desc-1', ['prompt_tool_name' => 'AskUserQuestion', 'blocked_reason' => 'Push now?', 'prompt_context' => null, 'prompt_tool_input' => $input, 'prompt_options' => [['number' => 1, 'label' => 'Push both'], ['number' => 2, 'label' => 'Wait'], ['number' => 3, 'label' => 'Something else']]])]);
        ura_open_round($page, $base, 1);
        $descriptions = ura_descriptions($page);
        assert_equal(['Hook fix and docs', 'After step 2'], array_column($descriptions, 'text'), 'one [data-option-desc] per matching label, in option order');
        assert_equal(['Push both', 'Wait'], array_column($descriptions, 'owner'), 'each with its own option button');
        assert_true(!str_contains(ibb_text($page, URA_ROUND), 'Must not be shown'), 'a description whose label matches no option is not shown');
        assert_equal(['Push both', 'Wait', 'Something else'], array_column(ura_options($page), 'label'), 'and all three options are there');
        $text = ibb_text($page, URA_ROUND);
        assert_true(strpos($text, 'Hook fix and docs') !== false, 'the description is part of the step text');
    });

    $group('A tmux session\'s prompt is answered in place', static function () use (&$page, $base, $set, $log): void {
        $set([ura_row('tmux-1', ['runtime' => 'tmux', 'writable' => true, 'prompt_request_id' => null, 'prompt_tool_name' => 'AskUserQuestion', 'blocked_reason' => 'Push now?', 'prompt_context' => null,
            'prompt_tool_input' => ['questions' => [['question' => 'Push now?', 'options' => [['label' => 'Push both', 'description' => 'Hook fix and docs'], ['label' => 'Wait', 'description' => 'After step 2']]]]],
            'prompt_options' => [['number' => 1, 'label' => 'Push both'], ['number' => 2, 'label' => 'Wait']]])]);
        ura_open_round($page, $base, 1);
        $text = ibb_text($page, URA_ROUND);
        assert_true(!str_contains($text, 'Open session to answer'), 'a tmux prompt does not say "Open session to answer"');
        assert_equal(['Push both', 'Wait'], array_column(ura_options($page), 'label'), 'its options are buttons');
        assert_equal(['Hook fix and docs', 'After step 2'], array_column(ura_descriptions($page), 'text'), 'with their descriptions');
        assert_true(ura_tap($page, 'Wait'), 'Wait is tapped');
        $posted = ura_wait($log, 'answer_prompt', 'tmux-1');
        assert_equal(['action' => 'answer_prompt', 'session' => 'tmux-1', 'option' => 2, 'expected_label' => 'Wait'], ura_clean($posted[0] ?? []), 'posted with the option and the label only: a terminal prompt has no request id');
        assert_true(ura_matches($page, '/All caught up/'), 'and the round moves on');
    });

    $group('A refused single answer shows the host message', static function () use (&$page, $base, $set, $log): void {
        $set([ura_row('trust-2', ['prompt_request_id' => null, 'prompt_is_folder_trust' => true, 'blocked_reason' => 'Do you trust the files in this folder?', 'prompt_context' => null, 'prompt_options' => [['number' => 1, 'label' => 'Yes, I trust this folder'], ['number' => 2, 'label' => 'No, exit']]])], ['replies' => ['answer_prompt' => ['ok' => false, 'message' => 'The prompt is not the one you read']]]);
        ura_open_round($page, $base, 1);
        $before = count(inbox_requests($log, 'session_detail', 'trust-2'));
        ura_tap($page, 'No, exit');
        assert_true(ura_matches($page, '/The prompt is not the one you read/'), 'the host message is shown');
        $deadline = microtime(true) + 4;

        do {
            $after = count(inbox_requests($log, 'session_detail', 'trust-2'));
            usleep(100000);
        } while ($after <= $before && microtime(true) < $deadline);

        assert_true($after > $before, 'the step is read again');
    });

    $group('A multi-question prompt: the form shows every question', static function () use (&$page, $base, $set): void {
        $set([ura_multi('mq-1')]);
        assert_true(ura_open_round($page, $base, 1), 'the round opens');
        $form = ura_form($page);
        assert_equal([1, 1, 2], [$form['forms'] ?? null, $form['send'] ?? null, count($form['questions'] ?? [])], 'one [data-round-multi] form with one send button and two [data-round-q]');
        assert_equal(['0', '1'], array_column($form['questions'], 'multi'), 'data-multi-select is 0 for the single-select question and 1 for the multi-select one');
        assert_equal(['pre-wrap', 'pre-wrap'], ibb($page, "(function () { var p = document.querySelector('#ui-round-dialog [data-round-q] > p'); var s = document.querySelector('#ui-round-dialog [data-round-q] [data-option-desc]'); return [p ? getComputedStyle(p).whiteSpace : null, s ? getComputedStyle(s).whiteSpace : null]; }())"), 'a question and an option description keep their line breaks (white-space: pre-wrap)');
        $text = ibb_text($page, URA_ROUND);

        foreach (['DB', 'Which DB?', 'MySQL', 'Server shared with prod', 'SQLite', 'Single file', 'Extras', 'Which extras?', 'Redis', 'Cache and queues', 'Mail'] as $needle) {
            assert_contains($needle, $text, "the form shows \"{$needle}\"");
        }

        assert_equal(1, substr_count($text, 'Which DB?'), 'the first question appears once, not repeated as a title');
        assert_true(!str_contains($text, 'Open session to answer'), 'no "Open session to answer"');

        foreach ($form['questions'] as $i => $q) {
            assert_contains('Type something', (string)$q['text'], 'question ' . ($i + 1) . ' offers a free-text choice');
        }

        assert_equal([3, 3], array_column($form['questions'], 'inputs'), 'with its choices as radio buttons or checkboxes: two options plus the free-text one');
        assert_equal(0, count(ura_options($page)), 'and no single-question option buttons beside the form');
    });

    $group('A multi-question prompt: nothing is sent while a question is unanswered or a typed answer is empty', static function () use (&$page, $base, $set, $log): void {
        $set([ura_multi('mq-2')]);
        ura_open_round($page, $base, 1);
        assert_true(ibb_act($page, 'round-multi-send', URA_ROUND), 'Send is tapped with nothing chosen');
        assert_true(ura_matches($page, '/Answer every question before sending\./', ''), 'the message "Answer every question before sending." is shown');
        usleep(300000);
        assert_equal([], inbox_requests($log, 'answer_multi_question'), 'nothing is posted');
        assert_true(ura_pick($page, 0, 'MySQL'), 'only the first question is answered');
        ibb_act($page, 'round-multi-send', URA_ROUND);
        usleep(400000);
        assert_equal([], inbox_requests($log, 'answer_multi_question'), 'one question left open: still nothing posted');
        assert_true(ura_pick($page, 1, 'Redis') && ura_pick($page, 1, 'Type something'), 'a pick and a ticked "Type something" in the second question');
        ibb_act($page, 'round-multi-send', URA_ROUND);
        usleep(400000);
        assert_equal([], inbox_requests($log, 'answer_multi_question'), 'a chosen free-text answer that is empty: still nothing posted');
        assert_true(ura_matches($page, '/Answer every question before sending\./', ''), 'and the message is shown again');
        assert_equal([], inbox_requests($log, 'answer_prompt'), 'no single-question answer was posted either');
    });

    $group('A multi-question prompt: the answers are the session page\'s JSON, then the round moves on', static function () use (&$page, $base, $set, $log): void {
        $set([ura_multi('mq-3', [], 5000), ura_row('after-mq', [], 100)]);
        ura_open_round($page, $base, 2);
        assert_true(ura_matches($page, '/\b1 of 2\b/', URA_ROUND . ' [data-round-progress]'), 'the multi-question prompt is the first of 2 (waited longest)');
        ura_pick($page, 0, 'MySQL');
        ura_pick($page, 1, 'Redis');
        ura_pick($page, 1, 'Type something');
        ura_type($page, 1, "Meili\nsearch");
        assert_true(ibb_act($page, 'round-multi-send', URA_ROUND), 'Send is tapped');
        $posted = ura_wait($log, 'answer_multi_question', 'mq-3');
        assert_equal(1, count($posted), 'one answer_multi_question reaches the host');
        assert_equal([1, [1, ['text' => 'Meili search']]], $posted[0]['answers'] ?? null, 'the answers: a number, then a list of numbers with {text} for the typed one, the newline flattened to a space');
        assert_equal('mq-3', $posted[0]['session'] ?? null, 'for that session');
        assert_equal([], inbox_requests($log, 'answer_prompt'), 'and it did not go through answer_prompt');
        assert_true(ura_matches($page, '/\b2 of 2\b/', URA_ROUND . ' [data-round-progress]'), 'the round moves to "2 of 2"');
    });

    $group('A tmux multi-question prompt: the form is shown, a multi-select question has no free-text choice, the answers are posted', static function () use (&$page, $base, $set, $log): void {
        $set([ura_multi('mq-tmux', ['runtime' => 'tmux', 'writable' => true, 'prompt_request_id' => null])]);
        assert_true(ura_open_round($page, $base, 1), 'the round opens');
        $form = ura_form($page);
        assert_equal([1, 1, 2], [$form['forms'] ?? null, $form['send'] ?? null, count($form['questions'] ?? [])], 'the form is drawn for a terminal session: one form, one send button, two questions');
        assert_true(!str_contains(ibb_text($page, URA_ROUND), 'Open session to answer'), 'no "Open session to answer"');
        assert_equal(['0', '1'], array_column($form['questions'], 'multi'), 'data-multi-select as for a headless session');
        assert_contains('Type something', (string)($form['questions'][0]['text'] ?? ''), 'the single-select question still offers a free-text choice');
        assert_true(!str_contains((string)($form['questions'][1]['text'] ?? ''), 'Type something'), 'the multi-select question does not: the terminal key driver cannot combine a typed answer with checkboxes');
        assert_equal([3, 2], array_column($form['questions'], 'inputs'), 'so the choices are two options plus the free-text one, then the two options only');
        ura_pick($page, 0, 'MySQL');
        ura_pick($page, 1, 'Redis');
        assert_true(ibb_act($page, 'round-multi-send', URA_ROUND), 'Send is tapped');
        $posted = ura_wait($log, 'answer_multi_question', 'mq-tmux');
        assert_equal(1, count($posted), 'one answer_multi_question reaches the host (/answer_multi_question.php)');
        assert_equal([1, [1]], $posted[0]['answers'] ?? null, 'with a number for the first question and a list for the second');
        assert_equal([], inbox_requests($log, 'answer_prompt'), 'and nothing goes through answer_prompt');
    });

    $group('A multi-question prompt: a typed single-select answer and a plain multi-select list', static function () use (&$page, $base, $set, $log): void {
        $set([ura_multi('mq-4')]);
        ura_open_round($page, $base, 1);
        ura_pick($page, 0, 'Type something');
        ura_type($page, 0, '  Oracle  ');
        ura_pick($page, 1, 'Redis');
        ura_pick($page, 1, 'Mail');
        ibb_act($page, 'round-multi-send', URA_ROUND);
        $posted = ura_wait($log, 'answer_multi_question', 'mq-4');
        assert_equal([['text' => 'Oracle'], [1, 2]], $posted[0]['answers'] ?? null, 'a typed answer is {text} (trimmed) and several picks are a list of numbers in option order');
        assert_true(ura_matches($page, '/All caught up/'), 'and the round is done');
    });

    $group('A multi-question prompt: a refusal is shown and the step is read again', static function () use (&$page, $base, $set, $log): void {
        $set([ura_multi('mq-5')], ['replies' => ['answer_multi_question' => ['ok' => false, 'message' => 'The questions changed']]]);
        ura_open_round($page, $base, 1);
        $before = count(inbox_requests($log, 'session_detail', 'mq-5'));
        ura_pick($page, 0, 'SQLite');
        ura_pick($page, 1, 'Mail');
        ibb_act($page, 'round-multi-send', URA_ROUND);
        $posted = ura_wait($log, 'answer_multi_question', 'mq-5');
        assert_equal([2, [2]], $posted[0]['answers'] ?? null, 'the answers were sent');
        assert_true(ura_matches($page, '/The questions changed/'), 'the host message is shown');
        $deadline = microtime(true) + 4;

        do {
            $after = count(inbox_requests($log, 'session_detail', 'mq-5'));
            usleep(100000);
        } while ($after <= $before && microtime(true) < $deadline);

        assert_true($after > $before, 'the step is read again');
        assert_equal(1, ura_form($page)['forms'] ?? null, 'and the form is shown again');
    });

    $group('Still "Open session to answer": Codex outside Sessioneer, no options and no questions, read-only', static function () use (&$page, $base, $set): void {
        $cases = [
            'codex' => ['prompt_external' => true, 'blocked_reason' => 'Waiting in Codex Remote', 'prompt_options' => [], 'prompt_context' => null],
            'bare' => ['prompt_options' => [], 'prompt_questions' => null],
            'readonly' => ['runtime' => 'headless', 'writable' => false],
            'readonly multi' => ['runtime' => 'headless', 'writable' => false, 'prompt_multi_question' => true, 'prompt_questions' => ura_questions(), 'prompt_options' => []],
        ];

        foreach ($cases as $label => $over) {
            $set([ura_row('open-' . str_replace(' ', '-', $label), $over)]);
            ura_open_round($page, $base, 1);
            assert_true(ura_matches($page, '/Open session to answer/'), "{$label}: the step says to open the session");
            assert_equal([], ura_options($page), "{$label}: and has no answer buttons");
            assert_equal(0, ura_form($page)['forms'] ?? null, "{$label}: and no multi-question form");
            assert_true(ibb_has_act($page, 'round-skip', URA_ROUND) && ibb_has_act($page, 'round-open', URA_ROUND), "{$label}: Skip and Open session are still there");

            if ($label === 'codex') {
                assert_contains('Open Codex Remote to answer this prompt and continue.', ibb_text($page, URA_ROUND), 'codex: the note says to open Codex Remote');
            }
        }
    });

    $group('The dashboard card is unchanged', static function () use (&$page, $base, $set): void {
        $set([
            ura_row('card-trust', ['prompt_is_folder_trust' => true, 'blocked_reason' => 'Do you trust the files in this folder?', 'prompt_context' => null, 'prompt_options' => [['number' => 1, 'label' => 'Yes, I trust this folder'], ['number' => 2, 'label' => 'No, exit']]]),
            ura_multi('card-multi'),
            ura_row('card-tmux', ['runtime' => 'tmux', 'writable' => true]),
            ura_row('card-plain'),
        ]);
        assert_true(ibb_open($page, $base, '/', [], true, 4), 'the dashboard loads');
        assert_contains('Open session to answer', (string)ibb($page, 'window.__ib.cardText("card-trust")'), 'a folder-trust card still opens the session');
        assert_contains('Open session to answer', (string)ibb($page, 'window.__ib.cardText("card-multi")'), 'a multi-question card still opens the session');
        assert_equal(false, ibb($page, 'window.__ib.hasCardAct("card-trust", "answer")'), 'neither has answer buttons');
        assert_equal(false, ibb($page, 'window.__ib.hasCardAct("card-tmux", "answer")'), 'a terminal (tmux) card is still read only: no answer buttons');
        assert_contains('Open session', (string)ibb($page, 'window.__ib.cardText("card-tmux")'), 'it still opens the session');
        assert_equal(true, ibb($page, 'window.__ib.hasCardAct("card-plain", "answer")'), 'a plain prompt card of a headless session keeps its option buttons');
    });

    $group('Option numbers are escaped like labels: a number carrying markup is text, never an element or an attribute (Contract 22)', static function () use (&$page, $base, $set): void {
        $evil = '1"><img src=x onerror="window.__ura_pwn=1">';
        $evilFree = '2" data-evil="yes';
        $set([ura_row('esc-1', ['prompt_options' => [['number' => $evil, 'label' => 'Yes'], ['number' => $evilFree, 'label' => 'Type something']]])]);
        ura_open_round($page, $base, 1);
        usleep(400000);
        assert_equal(0, ibb($page, "document.querySelectorAll('#ui-round-dialog img').length"), 'no element was made from the number');
        assert_equal(true, ibb($page, "typeof window.__ura_pwn === 'undefined'"), 'and nothing ran');
        assert_equal(false, ibb($page, "!!document.querySelector('#ui-round-dialog [data-evil]')"), 'no attribute was injected through the number of a free-text option');
        $options = ura_options($page);
        assert_equal([$evil, $evilFree], array_column($options, 'number'), 'the buttons carry the numbers as plain attribute values');
        assert_true(str_contains((string)($options[0]['text'] ?? ''), $evil . '. Yes'), 'and show them as text before the label');
    });

    $group('1440px: a multi-question form fits the dialog', static function () use (&$page, $base, $set): void {
        cdp_set_viewport($page, 1440, 900, 1.0, false);
        $set([ura_multi('mq-wide')]);
        ura_open_round($page, $base, 1);
        assert_equal(2, count(ura_form($page)['questions'] ?? []), 'both questions are drawn');
        assert_equal(false, ibb($page, "(function () { var d = document.querySelector('#ui-round-dialog'); var r = d.getBoundingClientRect(); return r.left < -1 || r.right > window.innerWidth + 1 || document.documentElement.scrollWidth > window.innerWidth + 1; }())"), 'inside the viewport, no sideways scroll');
        cdp_set_viewport($page, 390, 844, 1.0, true);
        ura_open_round($page, $base, 1);
        assert_equal(false, ibb($page, "(function () { var d = document.querySelector('#ui-round-dialog'); var r = d.getBoundingClientRect(); return r.left < -1 || r.right > window.innerWidth + 1 || document.documentElement.scrollWidth > window.innerWidth + 1; }())"), 'and the same on a phone');
    });
} finally {
    cdp_close_page($page);
    cdp_shutdown($browser);
}

test_exit();
