<?php

declare(strict_types=1);

/**
 * Phase 3 (dashboard Inbox), the Sessions tab in a real headless Chrome against the recording fake host agent
 * (tests/fixtures/inbox_agent.php), at 390x844 and 1440x900, light and dark where it is cheap. Written from the
 * Contract (v1.2) only. Everything new is found through the stable hooks of Contract 11.11 ([data-view],
 * [data-inbox-section], [data-lane], the card data- attributes, data-act buttons, #ui-interactive-warning ...); card
 * text is read where the Contract names wording. Intent notes per group:
 *  - sections: Inbox is the default view, one section per non-empty bucket in bucket order titled "<Label> (N)" with
 *    data-count, needs-you oldest first, the rest newest activity first, Running and Idle collapsed;
 *  - remembered: the view, each section's open or closed state and the project focus survive a reload (Contract 4);
 *  - list: the List view stays the old flat list with the old Needs input meaning;
 *  - projects: lanes sorted by label ignoring case, cards by bucket then inbox order, header "<label> (N)" plus
 *    "N need you" only when non-zero (data-count, data-needs);
 *  - counts, config and warning: badge, title and subtitle count needs_you; #ui-app carries the host config; the
 *    warning appears past the limit of interactive non-worker sessions, in every view and in the New session sheet;
 *  - cards: data- attributes, state line precedence, fact chips, "Since you looked", unread, needs-you extras, Mark read,
 *    Mark all read;
 *  - colour: data-color is crc32(key) mod 8 and the same slot gives the same chip colour in light and dark;
 *  - workers: not nested in Inbox and Projects, "spawned by" line, still nested in List;
 *  - filters and focus: profile, tag and hide-idle narrow all three views (hide idle in Inbox and Projects hides only
 *    unstarred idle-bucket cards, in List it keeps its status meaning); focus by the card's project chip, a removable
 *    "Focus: <label>" chip, remembered; the Answer round count follows;
 *  - task chip (Contract 14.9): a tap on the chip's own centre reaches the task link, not the card's link to the session, and
 *    the link opens in a new tab with rel noopener noreferrer (phone and desktop);
 *  - widths: full width capped at 2000 px, a card grid from 900 px up, one column below, lanes side by side with
 *    horizontal scroll, collapsible lanes on a phone.
 * The answer round and More context are in test_ui_inbox_round_browser.php. Skips (exit 0) when no Chrome is installed.
 */

require __DIR__ . '/lib/assert.php';
require __DIR__ . '/lib/inbox.php';
require __DIR__ . '/lib/inbox_browser.php';

$scratch = sys_get_temp_dir() . '/sessioneer-test-inbox-ui-' . getmypid();
$now = time();

/**
 * The 12-row fixture, listed in reverse of the expected order so a sort that does nothing fails:
 * 3 needs you (2 prompts, 1 status line), 2 running, 1 problem, 2 waiting, 2 ready for you, 2 idle.
 *
 * @return list<array<string, mixed>>
 */
function iub_rows(int $now): array
{
    return array_reverse([
        inbox_ui_row('n-old', 'needs_prompt', ['project' => 'Beta', 'since' => $now - 9000, 'activity' => $now - 9000]),
        inbox_ui_row('n-mid', 'needs_prompt', ['project' => 'Beta', 'since' => $now - 3000, 'activity' => $now - 3000]),
        inbox_ui_row('n-new', 'needs_decide', ['project' => 'alpha', 'since' => $now - 600, 'activity' => $now - 100]),
        inbox_ui_row('r-1', 'running', ['project' => 'Gamma', 'activity' => $now - 100]),
        inbox_ui_row('r-2', 'running', ['project' => 'alpha', 'activity' => $now - 50]),
        inbox_ui_row('p-1', 'problem', ['project' => 'Gamma', 'activity' => $now - 700]),
        inbox_ui_row('w-1', 'waiting', ['project' => 'Beta', 'activity' => $now - 4000]),
        inbox_ui_row('w-2', 'waiting', ['project' => 'alpha', 'activity' => $now - 200]),
        inbox_ui_row('y-1', 'your_move', ['project' => 'Gamma', 'activity' => $now - 1000]),
        inbox_ui_row('y-2', 'your_move', ['project' => 'Beta', 'activity' => $now - 500]),
        inbox_ui_row('i-1', 'idle', ['project' => 'alpha', 'activity' => $now - 8000]),
        inbox_ui_row('i-2', 'idle', ['project' => 'Gamma', 'activity' => $now - 2000]),
    ]);
}

/** The visible, whitespace-collapsed text of one card. */
function iub_card_text(array &$page, string $name): string
{
    cdp_evaluate($page, '(function () { var c = document.querySelector(".ui-card[data-session=" + JSON.stringify(' . json_encode($name) . ') + "]"); var t = c && c.querySelector("[data-act=toggle-more]"); if (t && !c.classList.contains("is-open")) { t.click(); } }())');

    return (string)ibb($page, 'window.__ib.cardText(' . json_encode($name) . ')');
}

/** Fires a change on a filter select. */
function iub_select(array &$page, string $id, string $value): void
{
    cdp_evaluate($page, '(function () { var el = document.getElementById(' . json_encode($id) . '); el.value = ' . json_encode($value) . '; el.dispatchEvent(new Event("change", { bubbles: true })); }())');
}

/** Reloads the dashboard keeping localStorage and waits for $cards cards. */
function iub_reload(array &$page, string $base, int $cards = 1): void
{
    cdp_navigate($page, $base . '/');
    ibb_install($page);
    ibb_wait($page, "window.__ib.cards().length >= {$cards}");
}

/** Polls $probe until $ok accepts its result (or the timeout), and returns the last result: layout changes are asynchronous. */
function iub_until(callable $probe, callable $ok, float $timeout = 4.0): mixed
{
    $deadline = microtime(true) + $timeout;

    do {
        $value = $probe();

        if ($ok($value)) {
            return $value;
        }

        usleep(80000);
    } while (microtime(true) < $deadline);

    return $value;
}

/** Waits for the fake host to log a request. */
function iur_wait_requests_ui(string $logPath, string $action, ?string $session, float $timeout = 4.0): array
{
    $deadline = microtime(true) + $timeout;

    do {
        $found = inbox_requests($logPath, $action, $session);
        usleep(100000);
    } while ($found === [] && microtime(true) < $deadline);

    return $found;
}

/** Which view is on screen, by structure: inbox (sections), projects (lanes) or list (neither). */
function iub_mode(array &$page): string
{
    $sections = (int)ibb($page, "document.querySelectorAll('[data-inbox-section]').length");
    $lanes = (int)ibb($page, "document.querySelectorAll('[data-lane]').length");

    return $sections > 0 ? 'inbox' : ($lanes > 0 ? 'projects' : 'list');
}

/** The text of a warning element when it is shown, else null. */
function iub_warning(array &$page, string $id): ?string
{
    $text = ibb($page, '(function () { var e = document.getElementById(' . json_encode($id) . '); return e && window.__ib.shown(e) ? window.__ib.norm(e.innerText) : null; }())');

    return is_string($text) && $text !== '' ? $text : null;
}

/** Opens the New session sheet and waits for it. */
function iub_open_new(array &$page): void
{
    cdp_evaluate($page, "document.getElementById('ui-new').click(); true");
    ibb_wait($page, "window.__ib.dialogOpen('sheet')");
}

/** The cards of every lane/section as a flat list of names, shown or not. @return list<string> */
function iub_all_cards(array $read): array
{
    return array_values(array_merge(...array_map(static fn (array $g): array => $g['cards'], $read['groups'] ?? []) ?: [[]]));
}

$stack = inbox_start_stack($scratch, ['rows' => iub_rows($now)]);
$base = $stack['base'];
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

/** One test group; a thrown error or a console error is a failure of that group only. */
$group = static function (string $title, callable $body) use (&$page): void {
    inbox_group($title, static function () use ($body, &$page): void {
        $body();
        assert_equal([], cdp_drain_console_errors($page), 'no uncaught exception or console error');
    });
};

$sectionTitles = ['Running (2)', 'Problems (1)', 'Blocked on a prompt (2)', 'Waiting on your decision or input (1)', 'Waiting (2)', 'Ready for you (2)', 'Idle (2)'];
$buckets = ['running', 'problem', 'needs_prompt', 'needs_decide', 'waiting', 'your_move', 'idle'];

try {
    foreach (ibb_viewports() as [$width, $height, $mobile]) {
        $tag = "{$width}px";
        cdp_set_viewport($page, $width, $height, 1.0, $mobile);
        $set(iub_rows($now));

        $group("{$tag}: Inbox is the default view, one section per non-empty bucket in bucket order", static function () use (&$page, $base, $tag, $sectionTitles, $buckets): void {
            assert_true(ibb_open($page, $base, '/', [], true, 12), "{$tag}: the dashboard loads with 12 cards");
            $read = ibb_sections($page) ?? ['groups' => [], 'orphans' => ['unreadable']];
            assert_equal($buckets, ibb_section_keys($page), "{$tag}: the seven sections, in bucket order");
            assert_equal($sectionTitles, ibb_section_texts($page), "{$tag}: each headed \"<Label> (N)\"");
            assert_equal([2, 1, 2, 1, 2, 2, 2], array_map(static fn (array $s): mixed => $s['count'], $read['groups']), "{$tag}: with data-count");
            assert_equal([], $read['orphans'], "{$tag}: no card sits outside a section");
            assert_equal(true, ibb($page, "window.__ib.viewOn().indexOf('inbox') !== -1 || document.querySelectorAll('[data-inbox-section]').length > 0"), "{$tag}: the Inbox view is on");
            assert_equal(false, ibb($page, "document.getElementById('ui-session-filters').open"), "{$tag}: filters are collapsed initially");
            assert_equal(true, ibb($page, "window.__ib.shown(document.getElementById('ui-session-filter'))"), "{$tag}: search remains visible");
            ibb($page, "document.querySelector('#ui-session-filters summary').click(); true");
            assert_equal(true, ibb($page, "window.__ib.shown(document.getElementById('ui-agent-filter'))"), "{$tag}: filters open when tapped");
            ibb($page, "document.querySelector('#ui-session-filters summary').click(); true");
            assert_equal(true, ibb($page, "(function () { var g = document.querySelector('[data-inbox-section=needs_prompt]'); return !!g && getComputedStyle(g).borderLeftWidth !== '0px' && g.scrollWidth <= g.clientWidth; }())"), "{$tag}: status group has a visible edge and no horizontal overflow");
            if ($tag === '1440px') {
                assert_equal(true, ibb($page, "(function () { var a = document.querySelector('[data-inbox-section=needs_prompt]').getBoundingClientRect(); var b = document.querySelector('[data-inbox-section=your_move]').getBoundingClientRect(); return b.top >= a.bottom - 1 && Math.abs(a.left - b.left) < 2 && a.width <= 380; }())"), 'desktop: status groups stack in the 380px sidebar');
            }
            if (getenv('SESSIONEER_VISUAL_SCREENSHOTS') === '1') {
                foreach (['light', 'dark'] as $theme) {
                    cdp_evaluate($page, "document.documentElement.setAttribute('data-theme', '" . $theme . "')");
                    file_put_contents('/tmp/sessioneer-2711-' . $tag . '-' . $theme . '.png', cdp_screenshot($page));
                }
                cdp_evaluate($page, "document.documentElement.removeAttribute('data-theme')");
            }
        });

        $group("{$tag}: card attributes", static function () use (&$page, $now, $tag): void {
            $attrs = static fn (string $name): array => (array)ibb($page, 'window.__ib.attrs(' . json_encode($name) . ')');
            $old = $attrs('n-old');
            assert_equal('needs_prompt', $old['data-bucket'] ?? null, "{$tag}: data-bucket");
            assert_equal($now - 9000, (int)($old['data-since'] ?? 0), "{$tag}: data-since is the inbox since");
            assert_equal($now - 9000, (int)($old['data-activity'] ?? 0), "{$tag}: data-activity");
            assert_equal('beta', $old['data-project'] ?? null, "{$tag}: data-project is the key");
            assert_equal('Beta', $old['data-project-label'] ?? null, "{$tag}: data-project-label is the label");
            assert_equal((string)(crc32('beta') % 8), (string)($old['data-color'] ?? ''), "{$tag}: data-color is crc32(key) mod 8");
            assert_equal('0', $old['data-unread'] ?? null, "{$tag}: data-unread 0");
            assert_equal('running', $attrs('r-1')['data-bucket'] ?? null, "{$tag}: a running card says running");
            assert_equal('your_move', $attrs('y-1')['data-bucket'] ?? null, "{$tag}: a ready card says your_move");
        });

        $group("{$tag}: Inbox sort order", static function () use (&$page, $tag): void {
            assert_equal(['n-old', 'n-mid'], ibb_section_cards($page, 'needs_prompt'), "{$tag}: prompts: oldest waiting first");
            assert_equal(['r-2', 'r-1'], ibb_section_cards($page, 'running'), "{$tag}: running: newest activity first");
            assert_equal(['p-1'], ibb_section_cards($page, 'problem'), "{$tag}: problems");
            assert_equal(['w-2', 'w-1'], ibb_section_cards($page, 'waiting'), "{$tag}: waiting: newest activity first");
            assert_equal(['y-2', 'y-1'], ibb_section_cards($page, 'your_move'), "{$tag}: ready for you: newest activity first");
            assert_equal(['i-2', 'i-1'], ibb_section_cards($page, 'idle'), "{$tag}: idle: newest activity first");
        });

        $group("{$tag}: Running and Idle start collapsed, the others open", static function () use (&$page, $tag): void {
            foreach (ibb_sections($page)['groups'] ?? [] as $section) {
                if (in_array($section['key'], ['running', 'idle'], true)) {
                    assert_equal([], $section['shownCards'], "{$tag}: {$section['key']} shows no card at first");
                } else {
                    assert_equal($section['cards'], $section['shownCards'], "{$tag}: {$section['key']} shows all its cards");
                }
            }

            assert_true(ibb($page, "window.__ib.toggleSection('running')") === true, "{$tag}: tapping the Running heading works");
            $opened = iub_until(static fn (): mixed => ibb_section($page, 'running')['shownCards'] ?? null, static fn (mixed $v): bool => $v === ['r-2', 'r-1']);
            assert_equal(['r-2', 'r-1'], $opened, "{$tag}: and opens it");
        });

        $group("{$tag}: exhausted quota groups every source state and splits wakes", static function () use (&$page, $base, $tag, $set, $now): void {
            $wake = ['count' => 1, 'next_at' => $now + 3600, 'next_at_local' => '2026-01-01 13:00'];
            $set([
                inbox_ui_row('quota-blocked', 'needs_prompt', ['quota_exhausted' => true]),
                inbox_ui_row('quota-status', 'needs_decide', ['quota_exhausted' => true, 'pending_wake' => $wake]),
                inbox_ui_row('quota-error', 'problem', ['quota_exhausted' => true]),
                inbox_ui_row('quota-idle', 'idle', ['quota_exhausted' => true, 'pending_wake' => $wake]),
                inbox_ui_row('quota-working', 'running', ['quota_exhausted' => true]),
                inbox_ui_row('normal', 'idle', ['quota_exhausted' => false]),
                inbox_ui_row('unknown', 'problem', ['quota_exhausted' => null]),
            ]);
            assert_true(ibb_open($page, $base, '/', [], true, 7), "{$tag}: quota examples load");
            assert_equal(['quota', 'problem', 'idle'], ibb_section_keys($page), "{$tag}: quota precedes problems and unknown/available remain in their buckets");
            assert_equal(5, ibb_section($page, 'quota')['count'] ?? null, "{$tag}: all five exhausted sessions are grouped");
            $names = static fn (string $wakeState): mixed => ibb($page, "Array.prototype.map.call(document.querySelectorAll('[data-quota-wake=\"{$wakeState}\"] .ui-card'), function (c) { return c.getAttribute('data-session'); }).sort()");
            assert_equal(['quota-idle', 'quota-status'], $names('1'), "{$tag}: sessions with a wake are together");
            assert_equal(['quota-blocked', 'quota-error', 'quota-working'], $names('0'), "{$tag}: sessions without a wake are together");
            assert_equal('1', ibb($page, "document.getElementById('ui-round-open').getAttribute('data-count')"), "{$tag}: only the prompt enters the answer round");
            ibb($page, "document.getElementById('ui-round-open').click(); true");
            assert_true(ibb_wait($page, "document.getElementById('ui-round-dialog').open && document.querySelector('#ui-round-dialog [data-round-progress]').textContent.indexOf('1 of 1') !== -1"), "{$tag}: answer round opens for the quota-exhausted prompt");
            ibb($page, "document.getElementById('ui-round-dialog').close(); true");
            if (getenv('SESSIONEER_UI_SCREENSHOTS') === '1') {
                cdp_evaluate($page, "document.documentElement.setAttribute('data-theme', 'light')");
                file_put_contents('/tmp/sessioneer-2709-' . $tag . '-light.png', cdp_screenshot($page));
                cdp_evaluate($page, "document.documentElement.setAttribute('data-theme', 'dark')");
                file_put_contents('/tmp/sessioneer-2709-' . $tag . '-dark.png', cdp_screenshot($page));
                cdp_evaluate($page, "document.documentElement.removeAttribute('data-theme')");
            }
            assert_true(ibb($page, "window.__ib.toggleSection('quota')") === true, "{$tag}: quota group can be collapsed");
            assert_equal(0, ibb($page, "document.querySelector('[data-inbox-section=quota] .ui-group-body').getClientRects().length"), "{$tag}: collapsing hides both wake groups");
            $set([inbox_ui_row('recovered', 'idle', ['quota_exhausted' => false])]);
            assert_true(ibb_wait($page, "!!document.querySelector('[data-session=recovered]') && !document.querySelector('[data-inbox-section=quota]')", 8.0), "{$tag}: a poll removes the group when quota recovers");
            $set(iub_rows($now));
        });

        $group("{$tag}: text filter follows views and polls", static function () use (&$page, $base, $tag, $set, $now): void {
            $rows = [
                inbox_ui_row('session-alpha', 'needs_prompt', ['title' => 'North Star', 'project' => 'Shop', 'tags' => ['urgent']]),
                inbox_ui_row('session-beta', 'running', ['agent_session_id' => '01234567-89ab-4def-8123-123456789abc', 'title' => 'Other work', 'project' => 'Docs', 'last_message' => ['role' => 'assistant', 'blocks' => [['kind' => 'text', 'text' => 'Finished marmalade']]]]),
                inbox_ui_row('session-gamma', 'idle', ['title' => 'Resting', 'project' => 'Shop', 'quota_exhausted' => true]),
            ];
            $set($rows);
            assert_true(ibb_open($page, $base, '/', [], true, 3), "{$tag}: filter examples load");
            $filter = static function (string $value) use (&$page): void {
                ibb($page, '(function () { var i = document.getElementById("ui-session-filter"); i.value = ' . json_encode($value) . '; i.dispatchEvent(new Event("input")); return true; }())');
            };
            $shown = static fn (): mixed => ibb($page, "Array.prototype.map.call(document.querySelectorAll('#ui-cards .ui-card[data-session]'), function (c) { return c.hidden ? null : c.getAttribute('data-session'); }).filter(Boolean).sort()");
            $filter('  NORTH  ');
            assert_equal('1', ibb($page, "document.getElementById('ui-round-open').getAttribute('data-count')"), "{$tag}: answer round counts only matching sessions");
            if (getenv('SESSIONEER_UI_SCREENSHOTS') === '1') {
                cdp_evaluate($page, "document.documentElement.setAttribute('data-theme', 'light')");
                file_put_contents('/tmp/sessioneer-2710-' . $tag . '-light.png', cdp_screenshot($page));
                cdp_evaluate($page, "document.documentElement.setAttribute('data-theme', 'dark')");
                file_put_contents('/tmp/sessioneer-2710-' . $tag . '-dark.png', cdp_screenshot($page));
                cdp_evaluate($page, "document.documentElement.removeAttribute('data-theme')");
            }
            foreach (['inbox', 'projects', 'list'] as $view) {
                assert_true(ibb_view($page, $view), "{$tag}: choose {$view}");
                assert_equal(['session-alpha'], $shown(), "{$tag}: {$view} filters case-insensitively");
                assert_equal('  NORTH  ', ibb($page, "document.getElementById('ui-session-filter').value"), "{$tag}: {$view} retains the typed text");
            }
            $rows[0]['title'] = 'North Star revised';
            $set($rows);
            assert_true(ibb_wait($page, "window.__ib.card('session-alpha').textContent.indexOf('North Star revised') !== -1", 8.0), "{$tag}: poll replaces the card");
            assert_equal(['session-alpha'], $shown(), "{$tag}: poll keeps the filter applied");
            ibb($page, "document.querySelector('[data-act=select-toggle]').click(); document.querySelector('[data-session=session-alpha] [data-select]').click(); true");
            $filter('marmalade');
            assert_true(strpos((string)ibb($page, "document.querySelector('.ui-select-count').textContent"), '1 selected') !== false, "{$tag}: filtering keeps the hidden selection");
            $filter('north');
            assert_equal(true, ibb($page, "document.querySelector('[data-session=session-alpha] [data-select]').checked"), "{$tag}: clearing the filter restores the selected checkbox");
            ibb($page, "document.querySelector('[data-select-cancel]').click(); true");
            $filter('01234567-89ab-4def-8123-123456789abc');
            assert_equal(['session-beta'], $shown(), "{$tag}: full conversation id matches");
            $filter('marmalade');
            assert_equal(['session-beta'], $shown(), "{$tag}: last-message preview matches");
            $filter('urgent');
            assert_equal(['session-alpha'], $shown(), "{$tag}: tags match");
            $filter('shop');
            assert_equal(['session-alpha', 'session-gamma'], $shown(), "{$tag}: project and folder match");
            ibb_view($page, 'inbox');
            $filter('not-present-anywhere');
            assert_equal([], ibb_section_keys($page), "{$tag}: empty Inbox groups disappear");
            assert_equal(false, ibb($page, "document.getElementById('ui-filter-empty').hidden"), "{$tag}: empty-filter message is visible");
            assert_equal(true, ibb($page, "document.getElementById('ui-round-open').hidden"), "{$tag}: answer round hides when no sessions match");
            $filter('');
            assert_equal(3, count($shown()), "{$tag}: clearing restores the cards");
            $set(iub_rows($now));
        });

        $group("{$tag}: an empty bucket has no section", static function () use (&$page, $base, $tag, $set, $now): void {
            $set([inbox_ui_row('only-1', 'needs_prompt', ['since' => $now - 100]), inbox_ui_row('only-2', 'idle')]);
            ibb_open($page, $base, '/', [], true, 2);
            assert_equal(['needs_prompt', 'idle'], ibb_section_keys($page), "{$tag}: only the two non-empty buckets are shown");
            $set(iub_rows($now));
        });
    }

    cdp_set_viewport($page, 390, 844, 1.0, true);

    $group('Remembered per device: view, section state, focus', static function () use (&$page, $base): void {
        ibb_open($page, $base, '/', [], true, 12);
        assert_true(ibb($page, "['inbox', 'projects', 'list'].every(function (v) { return !!document.querySelector('[data-view=\"' + v + '\"]'); })") === true, 'the toggle has [data-view] inbox, projects and list');
        assert_true(ibb($page, "window.__ib.toggleSection('running')") === true && ibb($page, "window.__ib.toggleSection('needs_prompt')") === true, 'Running is opened and Needs you is closed');
        assert_true(ibb_view($page, 'projects'), 'Projects is chosen');
        iub_reload($page, $base, 12);
        assert_equal('projects', iub_mode($page), 'after a reload the Projects view is still the one shown');
        assert_true(ibb_view($page, 'inbox'), 'back to Inbox');
        iub_reload($page, $base, 12);
        assert_equal('inbox', iub_mode($page), 'after a reload the Inbox view is shown');
        assert_equal(['r-2', 'r-1'], ibb_section($page, 'running')['shownCards'] ?? null, 'Running stays open after a reload');
        assert_equal([], ibb_section($page, 'needs_prompt')['shownCards'] ?? ['x'], 'Needs you stays closed');
        assert_equal([], ibb_section($page, 'idle')['shownCards'] ?? ['x'], 'Idle is still at its default, closed');
        assert_true(ibb_view($page, 'list'), 'List is chosen');
        iub_reload($page, $base, 12);
        assert_equal('list', iub_mode($page), 'after a reload the List view is shown');
        ibb($page, "document.getElementById('ui-session-filters').open = true; true");
        assert_equal(true, ibb($page, "(function () { var f = document.querySelector('.ui-filters'); return !!f && window.__ib.shown(f); }())"), 'with the All / Needs input / Working / Idle filters');
    });

    $group('All waiting kinds have distinct sections and other-kind counts', static function () use (&$page, $base, $set, $now): void {
        $rows = [
            inbox_ui_row('p', 'problem'),
            inbox_ui_row('prompt', 'needs_prompt', ['inbox' => ['other_kinds' => ['run', 'review', 'decide'], 'waits' => [
                ['kind' => 'run', 'text' => 'Run one'], ['kind' => 'run', 'text' => 'Run two'],
                ['kind' => 'review', 'text' => 'Review one'], ['kind' => 'decide', 'text' => 'Decide one'],
            ]]]),
            inbox_ui_row('run', 'needs_run', ['since' => $now - 400]),
            inbox_ui_row('review', 'needs_review', ['since' => $now - 300]),
            inbox_ui_row('decide', 'needs_decide', ['since' => $now - 200]),
        ];
        $set($rows);
        ibb_open($page, $base, '/', [], true, 5);
        assert_equal(['problem', 'needs_prompt', 'needs_run', 'needs_review', 'needs_decide'], ibb_section_keys($page), 'all four waiting kinds follow Problems');
        assert_equal(['Problems (1)', 'Blocked on a prompt (1)', 'Waiting on you to run something (1)', 'Waiting for your review (1)', 'Waiting on your decision or input (1)'], ibb_section_texts($page), 'each section has its own label and count');
        $text = iub_card_text($page, 'prompt');
        foreach (['Run (2)', 'Review (1)', 'Decide (1)'] as $chip) {
            assert_contains($chip, $text, "other-kind chip {$chip} counts the matching waits");
        }
        assert_equal('1', ibb($page, "String(document.getElementById('ui-round-open').getAttribute('data-count'))"), 'only the prompt enters the round');
        assert_equal('5 interactive sessions. Past 3 is hard to keep in mind: finish or park one.', iub_warning($page, 'ui-interactive-warning'), 'all four waiting kinds count as interactive alongside the problem');
        $set(iub_rows($now));
    });

    $group('List view is the old flat list', static function () use (&$page, $base, $now): void {
        ibb_open($page, $base, '/', [], true, 12);
        assert_true(ibb_view($page, 'list'), 'List is chosen');
        assert_equal(inbox_sorted(array_column(iub_rows($now), 'name')), inbox_sorted(ibb_shown($page)), 'every card is shown');
        assert_equal('2', ibb($page, "document.getElementById('ui-n-blocked').textContent"), 'Needs input keeps its old meaning: the two pending prompts, not the status-line wait');
        assert_equal('12', ibb($page, "document.getElementById('ui-n-all').textContent"), 'All counts everything');
        ibb($page, "document.querySelector('[data-filter=\"blocked\"]').click()");
        $filtered = iub_until(static fn (): array => inbox_sorted(ibb_shown($page)), static fn (array $v): bool => count($v) === 2);
        assert_equal(['n-mid', 'n-old'], $filtered, 'the Needs input filter shows the two prompts');
        assert_equal(false, ibb($page, "(function () { var b = document.getElementById('ui-round-open'); return !!b && window.__ib.shown(b); }())"), 'there is no Answer round button above the List view');
    });

    $group('Projects view: lanes by label ignoring case, cards by bucket then inbox order', static function () use (&$page, $base): void {
        ibb_open($page, $base, '/', [], true, 12);
        assert_true(ibb_view($page, 'projects'), 'Projects is chosen');
        $read = ibb_lanes($page);
        assert_equal(['alpha', 'beta', 'gamma'], array_column($read['groups'], 'key'), 'one [data-lane] per project key, sorted by label ignoring case');
        assert_equal([], $read['orphans'], 'no card outside a lane');
        $by = array_column($read['groups'], null, 'key');
        assert_equal(['r-2', 'n-new', 'w-2', 'i-1'], $by['alpha']['cards'] ?? null, 'alpha: running, decide, waiting, idle');
        assert_equal(['n-old', 'n-mid', 'w-1', 'y-2'], $by['beta']['cards'] ?? null, 'Beta: the two needs-you cards oldest first, then waiting, then ready');
        assert_equal(['r-1', 'p-1', 'y-1', 'i-2'], $by['gamma']['cards'] ?? null, 'Gamma: running, problem, ready, idle');
        assert_equal([4, 4, 4], [$by['alpha']['count'] ?? null, $by['beta']['count'] ?? null, $by['gamma']['count'] ?? null], 'data-count is the number of cards');
        assert_equal([1, 2, 0], [(int)($by['alpha']['needs'] ?? -1), (int)($by['beta']['needs'] ?? -1), (int)($by['gamma']['needs'] ?? -1)], 'data-needs is the number needing you');
        assert_equal(1, preg_match('/^alpha \(4\)\s+1 need you$/', (string)($by['alpha']['text'] ?? '')), 'the alpha header reads "alpha (4)" and "1 need you"');
        assert_equal(1, preg_match('/^Beta \(4\)\s+2 need you$/', (string)($by['beta']['text'] ?? '')), 'the Beta header reads "Beta (4)" and "2 need you"');
        assert_equal(1, preg_match('/^Gamma \(4\)$/', (string)($by['gamma']['text'] ?? '')), 'the Gamma header has no need-you part when the count is zero');
        assert_equal('2', ibb($page, "String(document.getElementById('ui-round-open').getAttribute('data-count'))"), 'the Answer round counts only the two prompts');
    });

    $group('Counts: badge, title and subtitle count needs-you', static function () use (&$page, $base): void {
        ibb_open($page, $base, '/', [], true, 12);
        assert_equal('3', ibb($page, "document.getElementById('ui-tab-badge').textContent"), 'the tab badge counts the three needs-you sessions');
        assert_equal(false, ibb($page, "document.getElementById('ui-tab-badge').hidden"), 'and is shown');
        assert_true(str_starts_with((string)ibb($page, 'document.title'), '(3) '), 'the page title is prefixed with (3)');
        $subtitle = (string)ibb($page, "document.getElementById('ui-subtitle').textContent");
        assert_true(preg_match('/\b3\b/', $subtitle) === 1 && preg_match('/\b2\b/', $subtitle) !== 1, "the subtitle says 3, not the old 2 (got '{$subtitle}')");
    });

    $group('Host config reaches #ui-app and the warning follows the limit', static function () use (&$page, $base, $set): void {
        $mk = static fn (int $n): array => array_map(static fn (int $i): array => inbox_ui_row("cfg-{$i}", 'running'), range(1, $n));
        $config = static fn (int $limit): array => ['list_extra' => ['inbox_config' => ['interactive_limit' => $limit, 'summary_enabled' => false, 'task_url_template' => 'https://tasks.example/task/{id}']]];
        $set($mk(5), $config(5));
        ibb_open($page, $base, '/', [], true, 5);
        assert_equal('5', ibb($page, "document.getElementById('ui-app').getAttribute('data-interactive-limit')"), '#ui-app has data-interactive-limit');
        assert_equal('0', ibb($page, "document.getElementById('ui-app').getAttribute('data-summary-enabled')"), 'and data-summary-enabled 0');
        assert_equal(true, ibb($page, "document.getElementById('ui-app').hasAttribute('data-task-url')"), 'and data-task-url');
        assert_equal(null, iub_warning($page, 'ui-interactive-warning'), '5 interactive with a limit of 5: no warning (past the limit only)');
        $set($mk(6), $config(5));
        ibb_open($page, $base, '/', [], true, 6);
        assert_equal('6 interactive sessions. Past 5 is hard to keep in mind: finish or park one.', iub_warning($page, 'ui-interactive-warning'), '6 with a limit of 5: the warning says 6 and "Past 5"');
        $set($mk(2), ['list_extra' => ['inbox_config' => ['interactive_limit' => 3, 'summary_enabled' => true, 'task_url_template' => null]]]);
        ibb_open($page, $base, '/', [], true, 2);
        assert_equal('1', ibb($page, "document.getElementById('ui-app').getAttribute('data-summary-enabled')"), 'summary_enabled true is 1');
        assert_equal(false, ibb($page, "document.getElementById('ui-app').hasAttribute('data-task-url')"), 'a null template leaves data-task-url out');
    });

    $group('Interactive warning: more than the configured limit of non-worker sessions in needs you, running, ready or problem', static function () use (&$page, $base, $set, $now): void {
        $warning = static fn (int $n, int $limit): string => "{$n} interactive sessions. Past {$limit} is hard to keep in mind: finish or park one.";
        $cfg = static fn (int $limit): array => ['list_extra' => ['inbox_config' => ['interactive_limit' => $limit, 'summary_enabled' => true, 'task_url_template' => null]]];
        $three = [inbox_ui_row('a1', 'needs_prompt'), inbox_ui_row('a2', 'running'), inbox_ui_row('a3', 'your_move'), inbox_ui_row('a4', 'waiting'), inbox_ui_row('a5', 'idle'), inbox_ui_row('a6', 'idle')];
        $set($three, $cfg(3));
        ibb_open($page, $base, '/', [], true, 6);
        assert_equal(null, iub_warning($page, 'ui-interactive-warning'), 'exactly 3 interactive (waiting and idle do not count): no warning');
        $set(array_merge($three, [inbox_ui_row('a7', 'problem')]), $cfg(3));
        ibb_open($page, $base, '/', [], true, 7);
        assert_equal($warning(4, 3), iub_warning($page, 'ui-interactive-warning'), 'a fourth, a problem session, shows the warning with N = 4 and L = 3 in #ui-interactive-warning');

        foreach (['projects', 'list', 'inbox'] as $view) {
            ibb_view($page, $view);
            assert_equal($warning(4, 3), iub_warning($page, 'ui-interactive-warning'), "the warning shows in the {$view} view");
        }

        iub_open_new($page);
        assert_equal($warning(4, 3), iub_warning($page, 'ui-new-interactive-warning'), 'the New session sheet shows the same line in #ui-new-interactive-warning');

        $set($three, $cfg(2));
        ibb_open($page, $base, '/', [], true, 6);
        assert_equal($warning(3, 2), iub_warning($page, 'ui-interactive-warning'), 'with a configured limit of 2, three sessions say "Past 2"');
        iub_open_new($page);
        assert_equal($warning(3, 2), iub_warning($page, 'ui-new-interactive-warning'), 'and so does the New session sheet');

        $set(array_merge($three, [
            inbox_ui_row('w1', 'needs_prompt', ['kind' => 'worker', 'parent_session_id' => 'a1', 'launched_by' => 'a1']),
            inbox_ui_row('w2', 'running', ['kind' => 'worker', 'parent_session_id' => 'a1', 'launched_by' => 'a1']),
        ]), $cfg(3));
        ibb_open($page, $base, '/', ['v2-show-workers' => '1'], true, 8);
        assert_equal(null, iub_warning($page, 'ui-interactive-warning'), 'workers are not counted: 3 plus 2 workers is no warning');
        iub_open_new($page);
        assert_equal(null, iub_warning($page, 'ui-new-interactive-warning'), 'and the New session sheet has none either');

        $set(iub_rows($now), $cfg(3));
        ibb_open($page, $base, '/', [], true, 12);
        assert_equal($warning(8, 3), iub_warning($page, 'ui-interactive-warning'), 'the 12 session fixture has 8 interactive ones (3 + 2 + 1 + 2)');
    });

    $group('Card: state line, fact chips, since-you-looked', static function () use (&$page, $base, $set, $now): void {
        $commit = ['sha' => 'abc1234' . str_repeat('d', 33), 'subject' => 'Add inbox tests'];
        $full = inbox_ui_row('f-1', 'needs_decide', [
            'since' => $now - 7230, 'activity' => $now - 100,
            'inbox' => ['blocks' => 2, 'unread' => true, 'changes' => ['goal', 'state', 'now', 'decided', 'last_commit', 'last_test']],
            'record' => [
                'goal' => ['value' => 'Name the project', 'at' => $now - 8000], 'task' => ['value' => 42, 'at' => $now - 8000],
                'now' => ['value' => 'writing the tests', 'at' => $now - 500], 'decided' => ['value' => ['Decided by default: use haiku'], 'at' => $now - 400],
                'last_commit' => ['value' => $commit, 'at' => $now - 300], 'last_test' => ['value' => ['command' => 'pest', 'ok' => true], 'at' => $now - 200],
                'state' => ['value' => 'Waiting on Andres to decide: pick a name', 'at' => $now - 7230],
            ],
        ]);
        $stateOnly = inbox_ui_row('f-2', 'your_move', ['record' => ['state' => ['value' => 'All planned work is done.', 'at' => $now - 900]], 'inbox' => ['changes' => ['state', 'last_commit']]]);
        $failed = inbox_ui_row('f-4', 'idle', ['record' => ['last_test' => ['value' => ['command' => 'pest', 'ok' => false], 'at' => $now - 200]]]);
        $set([$full, $stateOnly, inbox_ui_row('f-3', 'idle'), $failed, inbox_ui_row('f-5', 'running', ['record' => ['now' => ['value' => 'compiling', 'at' => $now - 60]], 'inbox' => ['blocks' => 3]])]);
        ibb_open($page, $base, '/', [], true, 5);
        ibb($page, "window.__ib.toggleSection('running'); window.__ib.toggleSection('idle'); true");
        ibb_wait($page, 'window.__ib.shownCards().length >= 5');

        $one = iub_card_text($page, 'f-1');
        assert_contains('writing the tests', $one, 'f-1: the state line is `now` when it is set');
        assert_true(!str_contains($one, 'pick a name'), 'f-1: and not the status line');
        assert_contains('task 42', $one, 'f-1: a task chip, "task N"');
        assert_contains('abc1234', $one, 'f-1: the short commit SHA');
        assert_true(!str_contains($one, 'abc1234' . str_repeat('d', 33)), 'f-1: not the full SHA');
        assert_equal(true, ibb($page, "!!window.__ib.card('f-1').querySelector('[title*=\"Add inbox tests\"]')"), 'f-1: the commit subject is a tooltip');
        assert_contains('passed', $one, 'f-1: the last test passed');
        assert_contains('waiting 2 h', $one, 'f-1: "waiting 2 h" from since');
        assert_contains('blocks 2', $one, 'f-1: "blocks 2"');
        assert_equal(true, ibb($page, "window.__ib.hasCardAct('f-1', 'more-context')"), 'f-1: a More context button (data-act=more-context)');
        assert_equal(1, preg_match('/Since you looked: goal\W+status line\W+now\W+decisions\W+commit\W+tests/', $one), 'f-1: "Since you looked:" names all six changes in order, in plain words');
        assert_true(!str_contains($one, 'last_commit') && !str_contains($one, 'last_test'), 'f-1: no raw field names');
        assert_equal('1', (string)(((array)ibb($page, "window.__ib.attrs('f-1')"))['data-unread'] ?? ''), 'f-1: data-unread 1');

        $two = iub_card_text($page, 'f-2');
        assert_contains('All planned work is done.', $two, 'f-2: with no `now`, the state line is the status line');
        assert_true(!str_contains($two, 'Preview text of f-2.'), 'f-2: and not the preview');
        assert_equal(1, preg_match('/Since you looked: status line\W+commit/', $two), 'f-2: two changes, two names');
        assert_true(!str_contains($two, 'goal'), 'f-2: and no others');
        assert_equal(false, ibb($page, "window.__ib.hasCardAct('f-2', 'more-context')"), 'f-2: a ready-for-you card has no More context button');

        $three = iub_card_text($page, 'f-3');
        assert_contains('Preview text of f-3.', $three, 'f-3: with nothing recorded, the existing preview shows');
        assert_true(!str_contains($three, 'Since you looked'), 'f-3: and no "Since you looked"');
        assert_contains('failed', iub_card_text($page, 'f-4'), 'f-4: a failed last test reads failed');

        $five = iub_card_text($page, 'f-5');
        assert_contains('compiling', $five, 'f-5: a running card shows its recorded `now` (so the record is read)');
        assert_true(preg_match('/\bwaiting \d|\bblocks \d|task \d/', $five) !== 1, 'f-5: but no waiting, blocks or task chip, though its row has blocks 3');
        assert_equal(false, ibb($page, "window.__ib.hasCardAct('f-5', 'more-context')"), 'f-5: and no More context button');
    });

    $group('The task chip is a link when the host sends a task url template', static function () use (&$page, $base, $set, $now): void {
        $row = inbox_ui_row('t-1', 'needs_decide', ['since' => $now - 100, 'record' => ['task' => ['value' => 42, 'at' => $now - 900]]]);
        $chipLink = static fn (): mixed => ibb($page, "(function () { var c = window.__ib.card('t-1'); var all = Array.prototype.slice.call(c.querySelectorAll('a, button, span, b, small, div')); var chip = all.filter(function (e) { return !e.children.length && window.__ib.norm(e.textContent) === 'task 42'; })[0]; if (!chip) { return {found: false}; } var a = chip.closest('a'); return {found: true, href: a ? a.getAttribute('href') : null}; }())");
        $set([$row], ['list_extra' => ['inbox_config' => ['interactive_limit' => 3, 'summary_enabled' => true, 'task_url_template' => 'https://tasks.example/task/{id}']]]);
        ibb_open($page, $base, '/', [], true, 1);
        $linked = (array)$chipLink();
        assert_equal(true, $linked['found'] ?? null, 'the "task 42" chip is on the card');
        assert_equal('https://tasks.example/task/42', $linked['href'] ?? null, 'and links to the template with {id} replaced by 42');
        $set([$row], ['list_extra' => ['inbox_config' => ['interactive_limit' => 3, 'summary_enabled' => true, 'task_url_template' => null]]]);
        ibb_open($page, $base, '/', [], true, 1);
        $plain = (array)$chipLink();
        assert_equal([true, null], [$plain['found'] ?? null, array_key_exists('href', $plain) ? $plain['href'] : 'x'], 'with no template the chip is plain text, not a link');
    });

    $group('Card: unread, Mark read, Mark all read', static function () use (&$page, $base, $set, $stack): void {
        $set([
            inbox_ui_row('u-1', 'idle', ['inbox' => ['unread' => true]]),
            inbox_ui_row('u-2', 'idle', ['inbox' => ['unread' => false]]),
            inbox_ui_row('u-3', 'idle', ['inbox' => ['unread' => true]]),
        ]);
        ibb_open($page, $base, '/', [], true, 3);
        ibb($page, "window.__ib.toggleSection('idle'); true");
        ibb_wait($page, 'window.__ib.shownCards().length >= 3');
        $unread = static fn (string $name): mixed => ((array)ibb($page, 'window.__ib.attrs(' . json_encode($name) . ')'))['data-unread'] ?? null;
        assert_equal(['1', '0', '1'], [$unread('u-1'), $unread('u-2'), $unread('u-3')], 'data-unread is 1 for unread cards and 0 for read ones');
        $weight = static fn (string $name): int => (int)cdp_evaluate($page, '(function (name) { return parseInt(getComputedStyle(window.__ib.card(name).querySelector(".ui-title")).fontWeight, 10); }(' . json_encode($name) . '))');
        assert_true($weight('u-1') >= 600 && $weight('u-1') > $weight('u-2') - 1, 'the unread title is bold, never lighter than a read one');
        $shape = static fn (string $name): string => (string)cdp_evaluate($page, '(function (name) { return window.__ib.card(name).outerHTML.split(name).join("X"); }(' . json_encode($name) . '))');
        assert_equal($shape('u-1'), $shape('u-3'), 'two unread cards look alike');

        ($stack['clear_log'])();
        ibb($page, "window.__ib.openMenu('u-1')");
        ibb_wait($page, "window.__ib.hasCardAct('u-1', 'mark-read')");
        assert_equal(true, ibb($page, "window.__ib.hasCardAct('u-1', 'mark-read')"), 'the card menu has Mark read (data-act=mark-read)');
        assert_equal(true, ibb($page, "window.__ib.cardAct('u-1', 'mark-read')"), 'tapping Mark read');
        $posted = iur_wait_requests_ui($stack['log_path'], 'mark_seen', 'u-1');
        assert_equal(1, count($posted), 'sends one mark_seen for that session');
        assert_equal([], inbox_requests($stack['log_path'], 'mark_seen', 'u-2'), 'and none for the others');

        ibb_view($page, 'projects');
        assert_equal(true, ibb_has_act($page, 'mark-all-read'), 'Mark all read (data-act=mark-all-read) shows in Projects too');
        ibb_view($page, 'inbox');
        assert_equal(true, ibb_has_act($page, 'mark-all-read'), 'and in Inbox, in the toolbar, with no menu to open');
        ($stack['clear_log'])();
        assert_equal(true, ibb_act($page, 'mark-all-read'), 'Mark all read can be tapped');
        $all = iur_wait_requests_ui($stack['log_path'], 'mark_all_seen', null);
        assert_equal(1, count($all), 'and sends one mark_all_seen');
    });

    $group('Project colour: data-color is crc32(key) mod 8, same slot same chip colour', static function () use (&$page, $base, $set): void {
        // crc32(key) mod 8: alpha 2, omega 2, beta 3, gamma 1, delta 1.
        $set([
            inbox_ui_row('c-alpha', 'idle', ['project' => 'alpha']), inbox_ui_row('c-omega', 'idle', ['project' => 'omega']), inbox_ui_row('c-beta', 'idle', ['project' => 'Beta']),
            inbox_ui_row('c-gamma', 'idle', ['project' => 'Gamma']), inbox_ui_row('c-delta', 'idle', ['project' => 'delta']), inbox_ui_row('c-alpha2', 'idle', ['project' => 'alpha']),
        ]);

        foreach (['light', 'dark'] as $theme) {
            ibb_open($page, $base, '/', ['v2-theme' => $theme], true, 6);
            ibb($page, "window.__ib.toggleSection('idle'); true");
            ibb_wait($page, 'window.__ib.shownCards().length >= 6');
            $color = static fn (string $name): string => (string)(((array)ibb($page, 'window.__ib.attrs(' . json_encode($name) . ')'))['data-color'] ?? '');
            $style = static fn (string $name): mixed => ibb($page, 'window.__ib.focusChipStyle(' . json_encode($name) . ')');

            foreach (['c-alpha' => 'alpha', 'c-omega' => 'omega', 'c-beta' => 'beta', 'c-gamma' => 'gamma', 'c-delta' => 'delta', 'c-alpha2' => 'alpha'] as $name => $key) {
                assert_equal((string)(crc32($key) % 8), $color($name), "{$theme}: {$name} has data-color crc32('{$key}') mod 8");
            }

            $alpha = $style('c-alpha');
            assert_true($alpha !== null, "{$theme}: every card has a project chip (data-act=focus)");
            assert_equal($alpha, $style('c-alpha2'), "{$theme}: two cards of one project share a colour");
            assert_equal($alpha, $style('c-omega'), "{$theme}: two projects in the same slot (alpha, omega) share a colour");
            assert_equal($style('c-gamma'), $style('c-delta'), "{$theme}: and so do gamma and delta");
            assert_equal(3, count(array_unique([$alpha, $style('c-beta'), $style('c-gamma')])), "{$theme}: projects in different slots (alpha, Beta, Gamma) have different colours");
        }
    });

    $group('Workers: not nested in Inbox and Projects, a "spawned by" line instead', static function () use (&$page, $base, $set): void {
        $set([
            inbox_ui_row('par', 'idle', ['project' => 'alpha']),
            inbox_ui_row('wk', 'idle', ['project' => 'alpha', 'kind' => 'worker', 'parent_session_id' => 'par', 'launched_by' => 'par', 'title' => '[WORKER par] job']),
            inbox_ui_row('sib', 'idle', ['project' => 'alpha']),
        ]);
        ibb_open($page, $base, '/', ['v2-show-workers' => '1'], true, 3);
        ibb($page, "window.__ib.toggleSection('idle'); true");
        ibb_wait($page, 'window.__ib.shownCards().length >= 3');
        $left = static fn (string $name): float => (float)ibb($page, 'window.__ib.rect(' . json_encode($name) . ').left');
        assert_equal(3, count(ibb_shown($page)), 'Inbox: the worker is listed');
        assert_equal(false, ibb($page, "window.__ib.card('wk').classList.contains('ui-card-child')"), 'Inbox: it is not a nested child card');
        assert_true(abs($left('wk') - $left('sib')) < 2, 'Inbox: and not indented');
        assert_contains('spawned by', iub_card_text($page, 'wk'), 'Inbox: it shows a "spawned by" line');
        ibb_view($page, 'projects');
        assert_equal(false, ibb($page, "window.__ib.card('wk').classList.contains('ui-card-child')"), 'Projects: not nested either');
        assert_contains('spawned by', iub_card_text($page, 'wk'), 'Projects: with the same line');
        ibb_view($page, 'list');
        assert_equal(true, ibb($page, "window.__ib.card('wk').classList.contains('ui-card-child')"), 'List: unchanged, the worker stays nested under its parent');

        ibb_open($page, $base, '/', ['v2-show-workers' => '0'], true, 2);

        foreach (['inbox', 'projects', 'list'] as $view) {
            ibb_view($page, $view);
            assert_equal(false, in_array('wk', ibb_shown($page), true), "{$view}: workers stay hidden while the setting is off");
        }
    });

    $group('Filters apply to all three views', static function () use (&$page, $base, $set, $now): void {
        $rows = iub_rows($now);
        $rows[] = inbox_ui_row('work-1', 'needs_prompt', ['project' => 'alpha', 'profile' => 'work', 'since' => $now - 100, 'tags' => ['urgent']]);
        $set($rows);
        ibb_open($page, $base, '/', [], true, 13);
        iub_select($page, 'ui-profile-filter', 'work');

        foreach (['inbox', 'projects', 'list'] as $view) {
            ibb_view($page, $view);
            assert_equal(['work-1'], ibb_shown($page), "profile filter, {$view}: only the work session");
        }

        ibb_view($page, 'inbox');
        assert_equal(['needs_prompt'], ibb_section_keys($page), 'profile filter, Inbox: only the one non-empty section');
        assert_equal('1', ibb($page, "String(document.getElementById('ui-round-open').getAttribute('data-count'))"), 'and the Answer round counts what is left (1)');
        iub_select($page, 'ui-profile-filter', '');
        iub_select($page, 'ui-tag-filter', 'urgent');

        foreach (['inbox', 'projects', 'list'] as $view) {
            ibb_view($page, $view);
            assert_equal(['work-1'], ibb_shown($page), "tag filter, {$view}: only the tagged session");
        }
    });

    $group('Hide idle: Inbox and Projects hide only unstarred idle-bucket cards, List keeps its status meaning', static function () use (&$page, $base, $set, $now): void {
        $rows = iub_rows($now);
        $rows[] = inbox_ui_row('i-star', 'idle', ['project' => 'alpha', 'starred' => true, 'activity' => $now - 7000]);
        $set($rows);
        ibb_open($page, $base, '/', ['v2-hide-idle' => '1'], true, 5);
        $kept = ['n-old', 'n-mid', 'n-new', 'r-1', 'r-2', 'p-1', 'w-1', 'w-2', 'y-1', 'y-2', 'i-star'];

        assert_equal(inbox_sorted($kept), inbox_sorted(iub_all_cards(ibb_sections($page) ?? [])), 'Inbox: only the two unstarred idle cards are gone; the status-line wait n-new and the starred idle card stay');
        ibb_view($page, 'projects');
        assert_equal(inbox_sorted($kept), inbox_sorted(iub_all_cards(ibb_lanes($page))), 'Projects: the same');
        ibb_view($page, 'list');
        $shown = ibb_shown($page);
        assert_true(!in_array('i-1', $shown, true) && !in_array('i-2', $shown, true), 'List: idle sessions are hidden by status');
        assert_true(in_array('n-old', $shown, true) && in_array('r-1', $shown, true) && in_array('i-star', $shown, true), 'List: pending prompts, working and starred sessions stay');
    });

    $group('Project focus: by the card chip, a removable "Focus: <label>" chip, remembered', static function () use (&$page, $base, $set, $now): void {
        $beta = ['n-mid', 'n-old', 'w-1', 'y-2'];
        $set(iub_rows($now));
        ibb_open($page, $base, '/', [], true, 12);
        assert_equal(true, ibb($page, "window.__ib.cardAct('n-old', 'focus')"), 'the project chip of a card (data-act=focus) can be tapped');
        ibb_wait($page, 'window.__ib.focusChip() !== null');
        $chip = (array)ibb($page, 'window.__ib.focusChip()');
        assert_equal(1, preg_match('/^Focus: Beta\b/', (string)($chip['text'] ?? '')), 'a [data-focus-chip] "Focus: Beta" appears');
        assert_equal('Clear focus', $chip['clearLabel'] ?? null, 'with a remove button labelled "Clear focus"');
        assert_equal($beta, inbox_sorted(ibb_shown($page)), 'Inbox shows only the Beta cards');
        assert_equal('2', ibb($page, "String(document.getElementById('ui-round-open').getAttribute('data-count'))"), 'Answer round counts the two Beta needs-you cards');
        ibb_view($page, 'projects');
        assert_equal(['beta'], array_column(ibb_lanes($page)['groups'], 'key'), 'Projects shows the Beta lane alone');
        ibb_view($page, 'list');
        assert_equal($beta, inbox_sorted(ibb_shown($page)), 'List shows only the Beta cards');
        iub_reload($page, $base, 4);
        assert_equal(1, preg_match('/^Focus: Beta\b/', (string)(((array)ibb($page, 'window.__ib.focusChip()'))['text'] ?? '')), 'the focus survives a reload');
        ibb_wait($page, 'window.__ib.focusChip() !== null');
        assert_equal(true, ibb_act($page, 'focus-clear'), 'the focus chip is removed with its data-act=focus-clear button');
        ibb_wait($page, 'window.__ib.focusChip() === null');
        assert_equal(null, ibb($page, 'window.__ib.focusChip()'), 'the chip is gone');
        assert_equal(12, count(ibb_shown($page)), 'and every card is back');
    });

    $group('Widths: full width capped at 2000, a grid from 900 px, one column below', static function () use (&$page, $base, $set, $now): void {
        $rows = [];

        foreach (['x1', 'x2', 'x3', 'x4'] as $i => $name) {
            $rows[] = inbox_ui_row($name, 'needs_prompt', ['since' => $now - 1000 - $i]);
        }

        $set($rows);
        $measure = static fn (): array => (array)ibb($page, <<<'JS'
        (function () {
          var rects = window.__ib.shownCards().map(function (n) { return window.__ib.rect(n); });
          var lefts = rects.map(function (r) { return Math.round(r.left); });
          var uniq = lefts.filter(function (l, i) { return lefts.indexOf(l) === i; });
          var box = document.querySelector('.ui-card[data-session]').parentElement;
          while (box && box.querySelectorAll('.ui-card[data-session]').length < rects.length) { box = box.parentElement; }
          return {
            columns: uniq.length,
            minCard: Math.min.apply(null, rects.map(function (r) { return r.width; })),
            span: Math.max.apply(null, rects.map(function (r) { return r.right; })) - Math.min.apply(null, rects.map(function (r) { return r.left; })),
            container: box ? box.getBoundingClientRect().width : 0
          };
        }())
        JS);

        // 1100px and up is the sidebar layout (test_ui_wide_layout_browser.php): the grid is for 900-1099px.
        cdp_set_viewport($page, 1050, 900, 1.0, false);
        ibb_open($page, $base, '/', [], true, 4);
        $wide = $measure();
        assert_true(($wide['columns'] ?? 0) >= 2, '1050: the needs-you cards sit in a grid of two or more columns');
        assert_true(($wide['minCard'] ?? 0) >= 339, '1050: each card is at least 340 px wide');
        assert_true(($wide['container'] ?? 0) >= 1050 - 160, '1050: the list uses the full width, not a narrow column');

        cdp_set_viewport($page, 2400, 1000, 1.0, false);
        $huge = iub_until($measure, static fn (array $m): bool => ($m['container'] ?? 99999) <= 380);
        assert_true(($huge['container'] ?? 99999) <= 380, '2400: the list stays inside the 380px sidebar');
        assert_equal(1, $huge['columns'] ?? 0, '2400: one column');

        cdp_set_viewport($page, 900, 800, 1.0, false);
        $at900 = iub_until($measure, static fn (array $m): bool => ($m['columns'] ?? 0) >= 2);
        assert_true(($at900['columns'] ?? 0) >= 2, '900: the grid starts');

        cdp_set_viewport($page, 899, 800, 1.0, false);
        $at899 = iub_until($measure, static fn (array $m): bool => ($m['columns'] ?? 0) === 1);
        assert_equal(1, $at899['columns'] ?? 0, '899: one column');

        cdp_set_viewport($page, 390, 844, 1.0, true);
        $phone = iub_until($measure, static fn (array $m): bool => ($m['columns'] ?? 0) === 1 && ($m['span'] ?? 0) >= 390 - 60);
        assert_equal(1, $phone['columns'] ?? 0, '390: one column');
        assert_true(($phone['span'] ?? 0) >= 390 - 60, '390: cards use the width of the phone');
    });

    $group('Lanes: side by side with horizontal scroll from 900 px, collapsible below', static function () use (&$page, $base, $set): void {
        $projects = ['alpha', 'beta', 'delta', 'epsilon', 'zeta', 'kappa'];
        $set(array_map(static fn (string $p): array => inbox_ui_row("l-{$p}", 'needs_prompt', ['project' => $p]), $projects));

        cdp_set_viewport($page, 1050, 900, 1.0, false);
        ibb_open($page, $base, '/', [], true, 6);
        ibb_view($page, 'projects');
        $lanes = ibb_lanes($page)['groups'];
        assert_equal(6, count($lanes), '1050: six lanes');
        assert_true(count(array_unique(array_map(static fn (array $l): int => (int)round($l['top']), $lanes))) === 1, '1050: lanes sit side by side on one row');
        assert_true($lanes !== [] && min(array_column($lanes, 'width')) >= 299, '1050: each lane is at least 300 px wide');
        assert_equal(true, ibb($page, 'window.__ib.laneScrolls()'), '1050: six 300 px lanes do not fit, so a container scrolls horizontally');

        cdp_set_viewport($page, 390, 844, 1.0, true);
        ibb_open($page, $base, '/', [], true, 6);
        ibb_view($page, 'projects');
        $phone = ibb_lanes($page)['groups'];
        assert_equal(1, count(array_unique(array_map(static fn (array $l): int => (int)round($l['left']), $phone))), '390: the lanes are stacked in one column');
        $before = count(ibb_shown($page));
        assert_equal(true, ibb($page, "window.__ib.toggleLane('alpha')"), '390: tapping a lane header works');
        $after = iub_until(static fn (): int => count(ibb_shown($page)), static fn (int $n): bool => $n !== $before);
        assert_true($after !== $before, '390: and collapses or expands that lane');
    });
    $group('The task chip link is tappable: it opens the task url in a new tab, not the session page (Contract 14.9)', static function () use (&$page, $base, $set, $now): void {
        $row = inbox_ui_row('t-2', 'needs_decide', ['since' => $now - 100, 'record' => ['task' => ['value' => 42, 'at' => $now - 900]]]);
        $config = ['list_extra' => ['inbox_config' => ['interactive_limit' => 3, 'summary_enabled' => true, 'task_url_template' => 'https://tasks.example/task/{id}']]];
        $probe = "(function () { var c = window.__ib.card('t-2'); if (!c) { return {found: false}; } var a = Array.prototype.slice.call(c.querySelectorAll('a')).filter(function (e) { return window.__ib.norm(e.textContent) === 'task 42'; })[0]; if (!a) { return {found: false}; } a.scrollIntoView({block: 'center'}); var r = a.getBoundingClientRect(); var x = r.left + r.width / 2; var y = r.top + r.height / 2; var hit = document.elementFromPoint(x, y); var hitLink = hit ? hit.closest('a') : null; return {found: true, href: a.getAttribute('href'), target: a.getAttribute('target'), rel: a.getAttribute('rel'), onScreen: r.width > 0 && r.height > 0 && x >= 0 && y >= 0 && x <= window.innerWidth && y <= window.innerHeight, hitIsChip: !!hit && (hit === a || a.contains(hit)), hitHref: hitLink ? hitLink.getAttribute('href') : null, hitText: hit ? window.__ib.norm(hit.textContent).slice(0, 40) : null}; }())";

        foreach (ibb_viewports() as [$width, $height, $mobile]) {
            cdp_set_viewport($page, $width, $height, 1.0, $mobile);
            $set([$row], $config);
            ibb_open($page, $base, '/', [], true, 1);
            $chip = (array)ibb($page, $probe);
            assert_equal(true, $chip['found'] ?? null, "{$width}px: the \"task 42\" chip is a link on the card");
            assert_equal(true, $chip['onScreen'] ?? null, "{$width}px: and it is on screen with a size");
            assert_equal('https://tasks.example/task/42', $chip['hitHref'] ?? null, "{$width}px: the element under the chip's own centre belongs to the task link (hit '" . ($chip['hitText'] ?? '') . "'), not to the session link laid over the card");
            assert_equal(true, $chip['hitIsChip'] ?? null, "{$width}px: it is the chip or inside it");
            assert_equal('_blank', $chip['target'] ?? null, "{$width}px: the link opens in a new tab (target=_blank)");
            $rel = preg_split('/\s+/', strtolower((string)($chip['rel'] ?? ''))) ?: [];
            assert_true(in_array('noopener', $rel, true) && in_array('noreferrer', $rel, true), "{$width}px: with rel noopener noreferrer (got '" . ($chip['rel'] ?? '') . "')");
        }

    });

} finally {
    cdp_close_page($page);
    cdp_shutdown($browser);
}

test_exit();
