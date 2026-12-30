<?php

declare(strict_types=1);

/**
 * Codex open asks, slice B (the prompt panel on the session page), in a real headless Chrome against the recording fake
 * host agent (tests/fixtures/inbox_agent.php, extended with a stateful `ask_dismiss`), written from the Contract before the
 * implementation. The panel is #sess-asks, right after #sess-prompt; its blocks carry data-ask-id and its buttons are found
 * through data-act=ask-answer|ask-reply|ask-dismiss (with data-ask-id and, for answers, data-option-index); only the heading
 * "Open questions" and the question and option texts are read as text. Intent notes per group:
 *  - markup: #sess-asks is the next sibling of #sess-prompt and starts empty;
 *  - listing: only open asks, oldest asked_at first, while the session is working and has no blocked prompt; per ask the
 *    question, one answer button per option (data-option-index), a free-text reply and a dismiss button; question and option
 *    texts are plain text (HTML in them is never parsed or run);
 *  - empty: no open ask, only closed ones, or no record at all leaves the panel empty;
 *  - no needless rebuild: a poll that changes nothing about the open asks (also one that only changes closed asks) keeps the
 *    very same DOM nodes; a new open ask rebuilds;
 *  - answer: posts exactly `Answer to ask <id>: <option>` through /session_send.php (a pending bubble appears) and leaves the
 *    ask open;
 *  - reply: puts `Answer to ask <id>: ` in the composer, focuses it and sends nothing;
 *  - dismiss: reaches the host as {action: ask_dismiss, session, ask_id} through the CSRF-checked endpoint and the ask
 *    disappears once the next detail no longer lists it open; a refusal shows a toast and keeps the ask;
 *  - read-only: a non-writable session still lists the asks but offers no enabled answer, reply or dismiss button; an archived
 *    page offers none either;
 *  - existing prompt: a pending permission prompt renders as before next to the asks panel.
 * Skips (exit 0) when no Chrome is installed.
 */

require __DIR__ . '/lib/assert.php';
require __DIR__ . '/lib/inbox.php';
require __DIR__ . '/lib/inbox_browser.php';

$scratch = sys_get_temp_dir() . '/sessioneer-test-session-asks-' . getmypid();
$now = time();

/** @param list<string> $options */
function usa_ask(string $id, string $question, array $options, string $state = 'open', int $asked = 100, ?int $closed = null): array
{
    return ['id' => $id, 'question' => $question, 'options' => $options, 'state' => $state, 'asked_at' => $asked, 'updated_at' => $closed ?? $asked, 'closed_at' => $closed];
}

/** A record carrying these asks. @param list<array<string, mixed>> $asks @return array<string, mixed> */
function usa_record(array $asks): array
{
    return ['asks' => ['value' => $asks, 'at' => time() - 50]];
}

/** The standard asks: two open ones listed newest first, and a done and a dismissed one. @return list<array<string, mixed>> */
function usa_asks(int $now): array
{
    return [
        usa_ask('late', 'Later <b>bold</b> question?', ['Yes <i>x</i>', 'No'], 'open', $now - 100),
        usa_ask('early', 'Which database?', ['SQLite', 'Postgres', 'MySQL'], 'open', $now - 500),
        usa_ask('fin', 'Finished question?', ['Q'], 'done', $now - 900, $now - 800),
        usa_ask('dis', 'Dismissed question?', ['Q'], 'dismissed', $now - 950, $now - 850),
    ];
}

/** Waits for a JS expression to be true. */
function usa_wait(array &$page, string $expression, float $timeout = 8.0): bool
{
    return ibb_wait($page, $expression, $timeout);
}

/** The block elements (not the buttons that repeat data-ask-id). */
const USA_BLOCKS = "#sess-asks [data-ask-id]:not(button)";

/** Block ids in page order. @return list<string> */
function usa_ids(array &$page): array
{
    $ids = cdp_evaluate($page, "Array.prototype.map.call(document.querySelectorAll('" . USA_BLOCKS . "'), function (b) { return b.getAttribute('data-ask-id'); })");

    return is_array($ids) ? array_values($ids) : [];
}

/** Opens the session page and waits until the panel has $blocks blocks (0 waits for the page to settle instead). */
function usa_open(array &$page, string $base, string $session, int $blocks): bool
{
    if (!cdp_navigate($page, $base . '/session?session=' . $session)) {
        return false;
    }

    ibb_install($page);

    return $blocks > 0
        ? usa_wait($page, "document.querySelectorAll('" . USA_BLOCKS . "').length === {$blocks}")
        : usa_wait($page, "!!document.getElementById('sess-asks') && document.getElementById('sess-title').textContent !== ''");
}

/** Makes the page poll once more and waits until the fake host has answered one more session_detail. */
function usa_poll(array &$page, string $scratch, string $session): bool
{
    $counters = static function () use ($scratch, $session): int {
        $decoded = is_file($scratch . '/state.json.counters') ? json_decode((string)file_get_contents($scratch . '/state.json.counters'), true) : [];

        return (int)(is_array($decoded) ? ($decoded[$session] ?? 0) : 0);
    };
    $before = $counters();
    cdp_evaluate($page, 'UiSession.api.pollNow(); true');
    $deadline = microtime(true) + 6.0;

    while ($counters() <= $before && microtime(true) < $deadline) {
        usleep(100000);
    }

    usleep(400000);

    return $counters() > $before;
}

/** JS that clicks the button with this data-act (and ask id, and option index). */
function usa_click(string $act, string $askId, ?int $index = null): string
{
    $selector = '#sess-asks button[data-act="' . $act . '"][data-ask-id="' . $askId . '"]' . ($index === null ? '' : '[data-option-index]');

    return "(function () { var l = document.querySelectorAll(" . json_encode($selector) . "); var i = " . ($index ?? 0) . "; if (!l.length || !l[i]) { return false; } l[i].click(); return true; }())";
}

$stack = inbox_start_stack($scratch, ['rows' => []]);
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
    $running = static fn (string $name, array $over = []): array => inbox_ui_row($name, 'running', $over + ['record' => usa_record(usa_asks($now))]);

    $group('markup: #sess-asks follows #sess-prompt and starts empty', static function () use (&$page, $base, $set, $running): void {
        $set([inbox_ui_row('asks-idle', 'idle')]);
        assert_true(usa_open($page, $base, 'asks-idle', 0), 'the session page loads');
        assert_equal(true, cdp_evaluate($page, "(function () { var p = document.getElementById('sess-prompt'); return !!p && !!p.nextElementSibling && p.nextElementSibling.id === 'sess-asks'; }())"), '#sess-asks is the next sibling of #sess-prompt');
        assert_equal('', cdp_evaluate($page, "document.getElementById('sess-asks').innerHTML.trim()"), 'and it is empty for a session with no asks');
    });

    $group('listing: open asks only, oldest first, while the session is working with no blocked prompt', static function () use (&$page, $base, $set, $running): void {
        $set([$running('asks-run')]);
        assert_true(usa_open($page, $base, 'asks-run', 2), 'two blocks render (the done and the dismissed ask are not shown)');
        assert_equal(['early', 'late'], usa_ids($page), 'in asked_at order, oldest first');
        assert_equal(true, cdp_evaluate($page, "document.getElementById('sess-prompt').innerHTML.trim() === ''"), 'the permission prompt panel stays empty (no blocked_reason): the asks do not need it');
        assert_contains('Open questions', (string)cdp_evaluate($page, "document.getElementById('sess-asks').textContent"), 'the panel is headed "Open questions"');
        $early = "document.querySelector('" . USA_BLOCKS . "[data-ask-id=\"early\"]')";
        assert_contains('Which database?', (string)cdp_evaluate($page, "{$early}.textContent"), 'the block shows the question');
        assert_equal(['SQLite', 'Postgres', 'MySQL'], cdp_evaluate($page, "Array.prototype.map.call({$early}.querySelectorAll('button[data-act=\"ask-answer\"]'), function (b) { return b.textContent.trim(); })"), 'one answer button per option, labelled with the option text, in order');
        $indexes = (array)cdp_evaluate($page, "Array.prototype.map.call({$early}.querySelectorAll('button[data-act=\"ask-answer\"]'), function (b) { return b.getAttribute('data-option-index'); })");
        assert_true(in_array($indexes, [['0', '1', '2'], ['1', '2', '3']], true), 'each answer button has its data-option-index (' . json_encode($indexes) . ')');
        assert_equal(['early', 'early', 'early'], cdp_evaluate($page, "Array.prototype.map.call({$early}.querySelectorAll('button[data-act=\"ask-answer\"]'), function (b) { return b.getAttribute('data-ask-id'); })"), 'and data-ask-id');
        assert_equal(1, cdp_evaluate($page, "{$early}.querySelectorAll('button[data-act=\"ask-reply\"]').length"), 'one free-text reply button per ask');
        assert_equal(1, cdp_evaluate($page, "{$early}.querySelectorAll('button[data-act=\"ask-dismiss\"]').length"), 'one dismiss button per ask');
        assert_equal(0, cdp_evaluate($page, "document.querySelectorAll('#sess-asks button[data-act=\"ask-answer\"][data-ask-id=\"fin\"], #sess-asks button[data-ask-id=\"dis\"]').length"), 'no buttons for closed asks');
        assert_equal(true, cdp_evaluate($page, "Array.prototype.every.call(document.querySelectorAll('#sess-asks button'), function (b) { return !b.disabled; })"), 'on a writable session every button is enabled');
    });

    $group('listing: question and option texts are plain text', static function () use (&$page, $base, $set, $running): void {
        $hostile = usa_ask('xss', 'Run <img src=x onerror="window.__xss=1"> and <b>bold</b>?', ['<i>Yes</i>', '<script>window.__xss=2</script>'], 'open', time() - 10);
        $set([$running('asks-xss', ['record' => usa_record([$hostile])])]);
        assert_true(usa_open($page, $base, 'asks-xss', 1), 'the block renders');
        assert_equal(0, cdp_evaluate($page, "document.querySelectorAll('#sess-asks img, #sess-asks b, #sess-asks i, #sess-asks script').length"), 'no element was created from the markup in the texts');
        assert_contains('<img src=x onerror="window.__xss=1">', (string)cdp_evaluate($page, "document.getElementById('sess-asks').textContent"), 'the question shows the markup literally');
        assert_equal(['<i>Yes</i>', '<script>window.__xss=2</script>'], cdp_evaluate($page, "Array.prototype.map.call(document.querySelectorAll('#sess-asks button[data-act=\"ask-answer\"]'), function (b) { return b.textContent.trim(); })"), 'and so do the option labels');
        usleep(600000);
        assert_equal(true, cdp_evaluate($page, "typeof window.__xss === 'undefined'"), 'nothing ran');
    });

    $group('empty: no open ask, only closed asks, and no record leave the panel empty', static function () use (&$page, $base, $set, $now): void {
        $closed = [usa_ask('fin', 'Finished?', ['Q'], 'done', $now - 900, $now - 800), usa_ask('dis', 'Dismissed?', ['Q'], 'dismissed', $now - 950, $now - 850)];
        $cases = [
            'only closed asks' => inbox_ui_row('asks-closed', 'idle', ['record' => usa_record($closed)]),
            'an empty list' => inbox_ui_row('asks-none', 'idle', ['record' => usa_record([])]),
            'no record at all' => inbox_ui_row('asks-norec', 'running'),
        ];

        foreach ($cases as $label => $row) {
            $set([$row]);
            assert_true(usa_open($page, $base, (string)$row['name'], 0), "{$label}: the page loads");
            usleep(500000);
            assert_equal('', cdp_evaluate($page, "document.getElementById('sess-asks').innerHTML.trim()"), "{$label}: #sess-asks is empty");
        }
    });

    $group('no needless rebuild: the same open asks keep the same DOM nodes', static function () use (&$page, $base, $set, $running, $now, $stack, $scratch): void {
        $set([$running('asks-keep')]);
        assert_true(usa_open($page, $base, 'asks-keep', 2), 'the blocks render');
        cdp_evaluate($page, "window.__keep = Array.prototype.slice.call(document.querySelectorAll('" . USA_BLOCKS . "')); window.__keepButtons = Array.prototype.slice.call(document.querySelectorAll('#sess-asks button')); true");
        $same = "(function () { var now = Array.prototype.slice.call(document.querySelectorAll('" . USA_BLOCKS . "')); var btn = Array.prototype.slice.call(document.querySelectorAll('#sess-asks button')); return now.length === window.__keep.length && now.every(function (n, i) { return n === window.__keep[i] && n.isConnected; }) && btn.length === window.__keepButtons.length && btn.every(function (n, i) { return n === window.__keepButtons[i]; }); }())";
        assert_true(usa_poll($page, $scratch, 'asks-keep'), 'a poll happened');
        assert_equal(true, cdp_evaluate($page, $same), 'a poll that changes nothing keeps the very same blocks and buttons');
        $changedClosed = usa_asks($now);
        $changedClosed[2]['updated_at'] += 5;
        $changedClosed[] = usa_ask('fin2', 'Another closed one?', ['Q'], 'done', $now - 700, $now - 650);
        $stack['state'](['rows' => [$running('asks-keep', ['record' => usa_record($changedClosed)])]]);
        assert_true(usa_poll($page, $scratch, 'asks-keep'), 'a poll happened after closed asks changed');
        assert_equal(true, cdp_evaluate($page, $same), 'a change that only touches closed asks does not rebuild either');
        $withNew = usa_asks($now);
        $withNew[] = usa_ask('third', 'A third question?', ['One'], 'open', $now - 50);
        $stack['state'](['rows' => [$running('asks-keep', ['record' => usa_record($withNew)])]]);
        usa_poll($page, $scratch, 'asks-keep');
        assert_true(usa_wait($page, "document.querySelectorAll('" . USA_BLOCKS . "').length === 3"), 'a new open ask appears');
        assert_equal(['early', 'late', 'third'], usa_ids($page), 'in asked_at order');
    });

    $group('answer: posts "Answer to ask <id>: <option>" through the composer path and leaves the ask open', static function () use (&$page, $base, $set, $running, $log): void {
        $set([$running('asks-answer')]);
        assert_true(usa_open($page, $base, 'asks-answer', 2), 'the blocks render');
        assert_equal(true, cdp_evaluate($page, usa_click('ask-answer', 'early', 1)), 'the Postgres button of the "early" ask is tapped');
        $sent = [];
        $deadline = microtime(true) + 6.0;

        while (microtime(true) < $deadline && ($sent = inbox_requests($log, 'send_message', 'asks-answer')) === []) {
            usleep(100000);
        }

        assert_equal(1, count($sent), 'exactly one message reaches the host');
        assert_equal('Answer to ask early: Postgres', $sent[0]['text'] ?? null, 'its text is exactly that');
        assert_true(usa_wait($page, "!!document.querySelector('.sess-pending')", 4.0), 'a pending bubble appeared, as for a composer send');
        sleep(1);
        assert_equal(['early', 'late'], usa_ids($page), 'the answered ask is still listed (the agent closes it with [ask-done])');
        assert_equal([], inbox_requests($log, 'ask_dismiss'), 'and nothing was dismissed');
    });

    $group('reply: fills the composer with "Answer to ask <id>: ", focuses it and sends nothing', static function () use (&$page, $base, $set, $running, $log): void {
        $set([$running('asks-reply')]);
        assert_true(usa_open($page, $base, 'asks-reply', 2), 'the blocks render');
        cdp_evaluate($page, "document.getElementById('sess-text').value = ''; true");
        assert_equal(true, cdp_evaluate($page, usa_click('ask-reply', 'late')), 'the reply button of the "late" ask is tapped');
        assert_true(usa_wait($page, "document.getElementById('sess-text').value === 'Answer to ask late: '", 3.0), 'the composer holds exactly `Answer to ask late: `');
        assert_equal(true, cdp_evaluate($page, "document.activeElement === document.getElementById('sess-text')"), 'and has focus');
        sleep(1);
        assert_equal([], inbox_requests($log, 'send_message'), 'nothing was sent');
        assert_equal(['early', 'late'], usa_ids($page), 'both asks are still listed');
    });

    $group('dismiss: posts {session, ask_id} with the token and the ask goes away', static function () use (&$page, $base, $set, $running, $log): void {
        $set([$running('asks-dismiss')]);
        assert_true(usa_open($page, $base, 'asks-dismiss', 2), 'the blocks render');
        assert_equal(true, cdp_evaluate($page, usa_click('ask-dismiss', 'early')), 'the dismiss button of the "early" ask is tapped');
        $sent = [];
        $deadline = microtime(true) + 6.0;

        while (microtime(true) < $deadline && ($sent = inbox_requests($log, 'ask_dismiss')) === []) {
            usleep(100000);
        }

        assert_equal(1, count($sent), 'exactly one dismiss reaches the host (the endpoint accepted the CSRF token)');
        unset($sent[0]['_t']);
        assert_equal(['action' => 'ask_dismiss', 'session' => 'asks-dismiss', 'ask_id' => 'early'], $sent[0] ?? null, 'it is exactly {action, session, ask_id}');
        assert_true(usa_wait($page, "document.querySelectorAll('" . USA_BLOCKS . "').length === 1", 8.0), 'the ask disappears once the next detail no longer lists it open');
        assert_equal(['late'], usa_ids($page), 'the other ask stays');
        assert_equal([], inbox_requests($log, 'send_message'), 'dismissing sends no message to the session');
    });

    $group('dismiss: a refusal shows a toast and keeps the ask', static function () use (&$page, $base, $set, $running, $log): void {
        $set([$running('asks-refused')], ['replies' => ['ask_dismiss' => ['ok' => false, 'message' => 'Host said that question is closed']]]);
        assert_true(usa_open($page, $base, 'asks-refused', 2), 'the blocks render');
        assert_equal(true, cdp_evaluate($page, usa_click('ask-dismiss', 'late')), 'the dismiss button is tapped');
        assert_true(usa_wait($page, "(function () { var t = document.getElementById('ui-toast'); return !!t && !t.hidden && t.textContent.indexOf('Host said that question is closed') !== -1; }())", 6.0), 'the toast carries the host message');
        sleep(1);
        assert_equal(['early', 'late'], usa_ids($page), 'both asks are still listed');
        assert_equal(1, count(inbox_requests($log, 'ask_dismiss')), 'the request did reach the host once');
    });

    $group('read-only: a non-writable session lists the asks but offers no enabled action', static function () use (&$page, $base, $set, $running): void {
        $set([$running('asks-ro', ['writable' => false, 'read_only_reason' => 'Read only for this test'])]);
        assert_true(usa_open($page, $base, 'asks-ro', 2), 'both asks are listed read-only');
        assert_contains('Which database?', (string)cdp_evaluate($page, "document.getElementById('sess-asks').textContent"), 'with their question text');
        assert_equal(0, cdp_evaluate($page, "document.querySelectorAll('#sess-asks button[data-act^=\"ask-\"]:not([disabled])').length"), 'every answer, reply and dismiss button is disabled or absent');
    });

    $group('archived: the archived page offers no ask action', static function () use (&$page, $base, $set): void {
        $set([inbox_ui_row('asks-unrelated', 'idle')]);
        assert_true(cdp_navigate($page, $base . '/archived-session?agent_session_id=99999999-8888-4777-a666-555555555555'), 'the archived page loads');
        usleep(800000);
        assert_equal(0, cdp_evaluate($page, "document.querySelectorAll('#sess-asks button[data-act^=\"ask-\"]:not([disabled])').length"), 'no enabled ask button');
    });

    $group('existing prompt: a pending permission prompt renders as before beside the asks', static function () use (&$page, $base, $set, $now): void {
        $set([inbox_ui_row('asks-prompt', 'needs_prompt', ['record' => usa_record(usa_asks($now))]), inbox_ui_row('asks-prompt-only', 'needs_prompt')]);
        assert_true(usa_open($page, $base, 'asks-prompt', 2), 'the asks render');
        assert_true(usa_wait($page, "document.getElementById('sess-prompt').textContent.indexOf('Do you want to proceed?') !== -1"), 'and the prompt panel still shows the permission question');
        assert_true(usa_wait($page, "!!document.querySelector('#sess-prompt [data-prompt-options], #sess-prompt .sess-prompt')"), 'with its option buttons');
        assert_equal(0, cdp_evaluate($page, "document.querySelectorAll('#sess-prompt [data-ask-id]').length"), 'the asks are not drawn inside the prompt panel');
        assert_true(usa_open($page, $base, 'asks-prompt-only', 0), 'a session with a prompt and no asks loads');
        assert_true(usa_wait($page, "document.getElementById('sess-prompt').textContent.indexOf('Do you want to proceed?') !== -1"), 'its prompt shows');
        assert_equal('', cdp_evaluate($page, "document.getElementById('sess-asks').innerHTML.trim()"), 'and the asks panel is empty');
    });
} finally {
    cdp_close_page($page);
    cdp_shutdown($browser);
}

test_exit();
