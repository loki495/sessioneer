<?php

declare(strict_types=1);

/**
 * Phase 4 (away, back and digest), the dashboard controls in a real headless Chrome against the stateful fake host agent
 * (tests/fixtures/inbox_agent.php: away_set/away_clear/away_status/digest, the away record shown in `inbox_config.away`,
 * every request logged), written from the Contract (section 6) only. Controls are found through the stable hooks
 * ([data-act=away-open|away-start|away-back|digest-open|digest-round], #ui-away-dialog, #ui-away-banner with data-since
 * and data-until, #ui-digest-dialog, [data-digest-group] with data-count, [data-digest-item]); the return time choices and
 * the note field have no hook and are found by their visible text and as the only text field of the dialog. Intent notes
 * per group:
 *  - button and dialog: an Away button in the toolbar (Update away while away), a dialog with a 300 character note field
 *    and the six return time choices, Start away posts away_set with the note and a return time, then the banner shows;
 *  - banner: "Away since HH:MM, back around HH:MM · note" in the browser's local time, "(passed)" after the return time,
 *    no "back around" without one, data-since/data-until; no banner when not away;
 *  - Back: posts away_clear, opens the digest sheet with the returned digest, the banner goes away;
 *  - a /fragment response requested before Back and delivered after it is ignored (generation counter, Contract 22): the page's
 *    fetch is wrapped to hold one response across the Back click; only Back is covered (a stale fragment after Start away is
 *    harmless to see, the next poll shows the banner either way);
 *  - Digest: from the banner and from the menu at any time, posts digest, shows the note first and the non-empty groups in
 *    Contract order with counts, every item with headline, project, state, short commit sha, tests, waiting time,
 *    question and options and a link to its url; an unlisted ended session is said to have ended;
 *  - Answer round from the digest: only when something needs you, "(N)", runs the Phase 3 round over exactly those sessions;
 *  - refusals: a host refusal of Start away is shown in the dialog and starts nothing; an empty digest has no items and no round;
 *  - layout: 390x844 and 1440x900, light and dark, the banner, the dialog and the sheet stay inside the viewport and the
 *    page does not scroll sideways.
 * Skips (exit 0) when no Chrome is installed.
 */

require __DIR__ . '/lib/assert.php';
require __DIR__ . '/lib/away.php';
require __DIR__ . '/lib/inbox_browser.php';

$scratch = sys_get_temp_dir() . '/sessioneer-test-away-browser-' . getmypid();
$now = time();

const UAB_AWAY = '#ui-away-dialog';
const UAB_BANNER = '#ui-away-banner';
const UAB_DIGEST = '#ui-digest-dialog';
const UAB_ROUND = '#ui-round-dialog';

/** The dashboard rows: two prompts, a finished session, a running one, a waiting one and an idle one. @return list<array<string, mixed>> */
function uab_rows(int $now): array
{
    return [
        inbox_ui_row('q-old', 'needs_prompt', ['since' => $now - 9000, 'activity' => $now - 9000, 'project' => 'shop', 'title' => 'Importer fix']),
        inbox_ui_row('q-new', 'needs_prompt', ['since' => $now - 100, 'activity' => $now - 100, 'project' => 'shop', 'title' => 'Second prompt']),
        inbox_ui_row('d-1', 'your_move', ['activity' => $now - 600, 'project' => 'sessioneer', 'title' => 'Docs refresh']),
        inbox_ui_row('r-1', 'running', ['activity' => $now - 20, 'title' => 'Big refactor']),
        inbox_ui_row('w-1', 'waiting', ['title' => 'Waiter']),
        inbox_ui_row('i-1', 'idle', ['title' => 'Quiet one']),
    ];
}

/** The digest the fake host answers with: every group non-empty. @return array<string, mixed> */
function uab_digest(int $now, ?array $away = null): array
{
    $shop = ['key' => 'shop', 'label' => 'shop'];

    return away_digest([
        'needs_prompt' => [
            away_item('q-old', ['headline' => 'Importer fix', 'project' => $shop, 'waiting_since' => $now - 9000, 'question' => 'Which column holds the SKU?', 'options' => ['sku', 'code'], 'url' => '/session?agent_session_id=conv-q-old']),
            away_item('q-new', ['headline' => 'Second prompt', 'project' => $shop, 'waiting_since' => $now - 100, 'question' => 'Do you want to proceed?', 'options' => ['Yes', 'No'], 'url' => '/session?agent_session_id=conv-q-new']),
        ],
        'needs_run' => [away_item('run-1', ['headline' => 'Deploy waiter', 'waiting_since' => $now - 50, 'question' => 'run the deploy'])],
        'needs_review' => [away_item('rev-1', ['headline' => 'Branch to read'])],
        'needs_decide' => [away_item('dec-1', ['headline' => 'Name to pick'])],
        'done' => [away_item('d-1', ['headline' => 'Docs refresh', 'project' => ['key' => 'sessioneer', 'label' => 'sessioneer'], 'state' => ['value' => 'All planned work is done.', 'at' => $now - 600],
            'last_commit' => ['sha' => 'abc1234ffffffffffffffffffffffffffffffffff', 'subject' => 'Fix the index', 'at' => $now - 700], 'last_test' => ['command' => 'bash tests/run.sh', 'ok' => true, 'at' => $now - 650], 'url' => '/session?agent_session_id=conv-d-1'])],
        'running' => [away_item('r-1', ['headline' => 'Big refactor', 'now' => 'rewriting the parser', 'url' => '/session?agent_session_id=conv-r-1'])],
        'problems' => [away_item('old', ['headline' => 'Old worker', 'project' => $shop, 'name' => null, 'conversation_id' => 'conv-old', 'listed' => false, 'ended' => true, 'state' => ['value' => 'Continue in this session: finish the migration', 'at' => $now - 900], 'url' => '/session?agent_session_id=conv-old'])],
        'waiting' => [away_item('w-1', ['headline' => 'Waiter', 'url' => '/session?agent_session_id=conv-w-1'])],
    ], ['since' => $now - 7200, 'now' => $now, 'away' => $away, 'idle_count' => 3]);
}

/** The away block of a digest and the record the host lists. @return array{0: array<string, mixed>, 1: array<string, mixed>} */
function uab_away(int $now, ?int $until, ?string $note): array
{
    $record = ['since' => $now - 7200, 'until' => $until, 'note' => $note];

    return [$record, $record + ['back_at' => $now]];
}

/** The `inbox_config` of a list reply with an away record. @return array<string, mixed> */
function uab_config(?array $away): array
{
    return ['list_extra' => ['inbox_config' => ['interactive_limit' => 3, 'summary_enabled' => true, 'task_url_template' => null, 'away' => $away]]];
}

/** The banner as read: null when absent or hidden. @return array<string, mixed>|null */
function uab_banner(array &$page): ?array
{
    $read = ibb($page, "(function () { var b = document.querySelector('#ui-away-banner'); if (!b || !window.__ib.shown(b)) { return null; } var r = b.getBoundingClientRect(); return { since: b.getAttribute('data-since'), until: b.getAttribute('data-until'), text: window.__ib.norm(b.innerText), left: r.left, right: r.right, width: r.width }; }())");

    return is_array($read) ? $read : null;
}

/** The browser's local HH:MM of a unix time. */
function uab_hm(array &$page, int $time): string
{
    return (string)ibb($page, "(function (t) { var d = new Date(t * 1000); return ('0' + d.getHours()).slice(-2) + ':' + ('0' + d.getMinutes()).slice(-2); }(" . $time . "))");
}

/** The digest sheet as read: null when absent. @return array<string, mixed>|null */
function uab_sheet(array &$page): ?array
{
    $read = ibb($page, "(function () { var d = document.querySelector('#ui-digest-dialog'); if (!d) { return null; }
      var all = function (root, sel) { return Array.prototype.slice.call(root.querySelectorAll(sel)); };
      var groups = all(d, '[data-digest-group]').map(function (g) {
        return { key: g.getAttribute('data-digest-group'), count: g.hasAttribute('data-count') ? parseInt(g.getAttribute('data-count'), 10) : null, text: window.__ib.norm(g.innerText), shown: window.__ib.shown(g),
          items: all(g, '[data-digest-item]').map(function (i) { var a = i.tagName === 'A' ? i : (i.closest('a[href]') || i.querySelector('a[href]')); return { text: window.__ib.norm(i.innerText), href: a ? a.getAttribute('href') : null }; }) };
      });
      var r = d.getBoundingClientRect();
      return { open: window.__ib.dialogOpen('#ui-digest-dialog'), text: window.__ib.norm(d.innerText), groups: groups, items: all(d, '[data-digest-item]').length, left: r.left, right: r.right, top: r.top, width: r.width }; }())");

    return is_array($read) ? $read : null;
}

/** Chooses a return time in the dialog by its visible text: a button or label, a radio inside a label, or a select option. */
function uab_choose(array &$page, string $label): bool
{
    return ibb($page, "(function (label) { var d = document.querySelector('#ui-away-dialog'); if (!d) { return false; }
      var norm = window.__ib.norm;
      var els = Array.prototype.slice.call(d.querySelectorAll('button, label, [role=radio], [role=option], li, span')).filter(function (e) { return norm(e.textContent) === label && window.__ib.shown(e); });
      if (els.length) { els[0].click(); return true; }
      var sel = d.querySelector('select');
      if (sel) { for (var i = 0; i < sel.options.length; i++) { if (norm(sel.options[i].text) === label) { sel.selectedIndex = i; sel.dispatchEvent(new Event('change', { bubbles: true })); return true; } } }
      return false; }(" . json_encode($label) . "))") === true;
}

/** True when the dialog offers the choice. */
function uab_has_choice(array &$page, string $label): bool
{
    return str_contains(ibb_text($page, UAB_AWAY), $label);
}

/** Waits for the host log to hold $count requests of this action. @return list<array<string, mixed>> */
function uab_wait_requests(string $logPath, string $action, int $count = 1, float $timeout = 4.0): array
{
    $deadline = microtime(true) + $timeout;

    do {
        $found = inbox_requests($logPath, $action);

        if (count($found) >= $count) {
            return $found;
        }

        usleep(100000);
    } while (microtime(true) < $deadline);

    return $found;
}

/** @param array<string, mixed> $request @return array<string, mixed> */
function uab_clean(array $request): array
{
    unset($request['_t']);

    return $request;
}

$stack = inbox_start_stack($scratch, ['rows' => uab_rows($now)]);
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
$set = static function (array $extra = []) use ($stack, $now): void {
    ($stack['state'])(['rows' => uab_rows($now)] + $extra);
    ($stack['clear_log'])();
};
$group = static function (string $title, callable $body) use (&$page): void {
    inbox_group($title, static function () use ($body, &$page): void {
        $body();
        assert_equal([], cdp_drain_console_errors($page), 'no uncaught exception or console error');
    });
};
$open = static function (array $storage = []) use (&$page, $base): bool {
    return ibb_open($page, $base, '/', $storage, true, 6);
};

try {
    cdp_set_viewport($page, 390, 844, 1.0, true);

    $group('Not away: an Away button, no banner, the dialog with its note field and six choices', static function () use (&$page, $set, $open): void {
        $set();
        assert_true($open(), 'the dashboard loads');
        assert_true(ibb_has_act($page, 'away-open'), 'a button [data-act=away-open] is shown');
        $label = (string)ibb($page, "window.__ib.norm((Array.prototype.slice.call(document.querySelectorAll('[data-act=\"away-open\"]')).filter(window.__ib.shown)[0] || document.body).textContent)");
        assert_true(stripos($label, 'away') !== false && stripos($label, 'update') === false, "its text says Away, not Update away (got \"{$label}\")");
        assert_equal(null, uab_banner($page), 'no banner while not away');
        assert_equal(false, ibb($page, "!!document.querySelector('#ui-away-banner') && window.__ib.shown(document.querySelector('#ui-away-banner'))"), 'and #ui-away-banner is not shown');
        assert_true(ibb_act($page, 'away-open'), 'the button is tapped');
        assert_true(ibb_wait($page, "window.__ib.dialogOpen('" . UAB_AWAY . "')"), '#ui-away-dialog opens');

        foreach (['No time', '1 h', '2 h', '4 h', 'Tonight 20:00', 'Tomorrow 09:00'] as $choice) {
            assert_true(uab_has_choice($page, $choice), "the dialog offers \"{$choice}\"");
        }

        assert_equal(true, ibb_has_act($page, 'away-start', UAB_AWAY), 'it has a Start away button [data-act=away-start]');
        assert_equal(1, ibb($page, "window.__ib.fieldShown('" . UAB_AWAY . "')"), 'and one note field');
        assert_equal(300, ibb($page, "(function () { var f = document.querySelector('#ui-away-dialog textarea, #ui-away-dialog input[type=text], #ui-away-dialog input:not([type])'); return f ? f.maxLength : null; }())"), 'the note field allows 300 characters');
    });

    $group('Start away posts the note and the return time, then the banner shows and the button says Update away', static function () use (&$page, $set, $open, $log): void {
        $set();
        $open();
        ibb_act($page, 'away-open');
        ibb_wait($page, "window.__ib.dialogOpen('" . UAB_AWAY . "')");
        assert_true(ibb($page, 'window.__ib.setField("fixing the importer", ' . json_encode(UAB_AWAY) . ')') === true, 'a note is typed');
        assert_true(uab_choose($page, '2 h'), '"2 h" is chosen');
        $before = time();
        assert_true(ibb_act($page, 'away-start', UAB_AWAY), 'Start away is tapped');
        $posted = uab_wait_requests($log, 'away_set');
        $request = uab_clean($posted[0] ?? []);
        assert_equal(1, count($posted), 'one away_set reaches the host');
        assert_equal('fixing the importer', $request['note'] ?? null, 'with the note');
        assert_true(is_int($request['until'] ?? null) && $request['until'] >= $before + 7200 - 5 && $request['until'] <= time() + 7200 + 5, 'and a return time two hours ahead (got ' . var_export($request['until'] ?? null, true) . ')');
        assert_true(ibb_wait($page, "!window.__ib.dialogOpen('" . UAB_AWAY . "')"), 'the dialog closes');
        assert_true(ibb_wait($page, "!!document.querySelector('#ui-away-banner') && window.__ib.shown(document.querySelector('#ui-away-banner'))", 8.0), '#ui-away-banner appears');
        $banner = uab_banner($page) ?? [];
        assert_true(ctype_digit((string)($banner['since'] ?? '')) && (int)$banner['since'] >= $before - 5, 'data-since is the unix time the host gave');
        assert_equal((int)$request['until'], (int)($banner['until'] ?? 0), 'data-until is the return time');
        assert_contains('fixing the importer', (string)($banner['text'] ?? ''), 'the banner shows the note');
        $label = (string)ibb($page, "window.__ib.norm((Array.prototype.slice.call(document.querySelectorAll('[data-act=\"away-open\"]')).filter(window.__ib.shown)[0] || document.body).textContent)");
        assert_true(stripos($label, 'update away') !== false, "the button now reads Update away (got \"{$label}\")");
        ibb_act($page, 'away-open');
        ibb_wait($page, "window.__ib.dialogOpen('" . UAB_AWAY . "')");
        ibb_act($page, 'away-start', UAB_AWAY);
        $second = uab_wait_requests($log, 'away_set', 2);
        assert_equal(2, count($second), 'Update away posts away_set again');
    });

    $group('Start away without a return time, and a note of 300 characters', static function () use (&$page, $set, $open, $log): void {
        $set();
        $open();
        ibb_act($page, 'away-open');
        ibb_wait($page, "window.__ib.dialogOpen('" . UAB_AWAY . "')");
        uab_choose($page, 'No time');
        ibb($page, 'window.__ib.setField(' . json_encode(str_repeat('n', 450)) . ', ' . json_encode(UAB_AWAY) . ')');
        ibb_act($page, 'away-start', UAB_AWAY);
        $request = uab_clean(uab_wait_requests($log, 'away_set')[0] ?? []);
        assert_equal(null, $request['until'] ?? null, 'No time: no return time is sent');
        assert_true(mb_strlen((string)($request['note'] ?? '')) <= 300 && mb_strlen((string)($request['note'] ?? '')) >= 1, 'the note is at most 300 characters (got ' . mb_strlen((string)($request['note'] ?? '')) . ')');
        ibb_wait($page, "!!document.querySelector('#ui-away-banner') && window.__ib.shown(document.querySelector('#ui-away-banner'))", 8.0);
        $banner = uab_banner($page) ?? [];
        assert_true(!str_contains((string)($banner['text'] ?? ''), 'back around'), 'the banner says nothing about a return time');
        assert_equal('', (string)($banner['until'] ?? ''), 'data-until is empty');
    });

    $group('A refused Start away shows the host message and starts nothing', static function () use (&$page, $set, $open, $log): void {
        $set(['replies' => ['away_set' => ['ok' => false, 'message' => 'The return time must be later than now']]]);
        $open();
        ibb_act($page, 'away-open');
        ibb_wait($page, "window.__ib.dialogOpen('" . UAB_AWAY . "')");
        uab_choose($page, '1 h');
        ibb_act($page, 'away-start', UAB_AWAY);
        uab_wait_requests($log, 'away_set');
        usleep(500000);
        assert_contains('The return time must be later than now', ibb_text($page, ''), 'the host message is shown');
        assert_equal(null, uab_banner($page), 'no banner appears');
        assert_equal(1, count(inbox_requests($log, 'away_set')), 'and it is one request, not a retry loop');
    });

    $group('The banner: since, return time, note, passed, no return time', static function () use (&$page, $set, $open, $now): void {
        $since = $now - 7200;
        $set(uab_config(['since' => $since, 'until' => $now + 7200, 'note' => 'was fixing the importer']));
        $open();
        assert_true(ibb_wait($page, "!!document.querySelector('#ui-away-banner') && window.__ib.shown(document.querySelector('#ui-away-banner'))", 8.0), 'the banner is there when the dashboard loads while away');
        $banner = uab_banner($page) ?? [];
        assert_equal([(string)$since, (string)($now + 7200)], [(string)($banner['since'] ?? ''), (string)($banner['until'] ?? '')], 'data-since and data-until are the unix times');
        $text = (string)($banner['text'] ?? '');
        assert_contains('Away since ' . uab_hm($page, $since) . ', back around ' . uab_hm($page, $now + 7200), $text, 'the text reads "Away since HH:MM, back around HH:MM" in local time');
        assert_true(preg_match('/back around \d\d:\d\d\s*·\s*was fixing the importer/u', $text) === 1, 'followed by " · " and the note');
        assert_true(!str_contains($text, '(passed)'), 'a future return time is not "passed"');
        assert_true(ibb_has_act($page, 'away-back', UAB_BANNER) && ibb_has_act($page, 'digest-open', UAB_BANNER), 'the banner has Back and Digest buttons');

        $set(uab_config(['since' => $since, 'until' => $now - 3600, 'note' => null]));
        $open();
        ibb_wait($page, "!!document.querySelector('#ui-away-banner') && window.__ib.shown(document.querySelector('#ui-away-banner'))", 8.0);
        $text = (string)(uab_banner($page)['text'] ?? '');
        assert_contains('back around ' . uab_hm($page, $now - 3600) . ' (passed)', $text, 'past the return time: "back around HH:MM (passed)"');
        assert_true(!str_contains($text, '·'), 'with no note there is no separator');

        $set(uab_config(['since' => $since, 'until' => null, 'note' => 'just a note']));
        $open();
        ibb_wait($page, "!!document.querySelector('#ui-away-banner') && window.__ib.shown(document.querySelector('#ui-away-banner'))", 8.0);
        $text = (string)(uab_banner($page)['text'] ?? '');
        assert_contains('Away since ' . uab_hm($page, $since), $text, 'no return time: still "Away since HH:MM"');
        assert_true(!str_contains($text, 'back around') && str_contains($text, 'just a note'), 'without "back around", with the note');

        $set(uab_config(['since' => $since, 'until' => null, 'note' => '<b>bold</b> & "quotes"']));
        $open();
        ibb_wait($page, "!!document.querySelector('#ui-away-banner') && window.__ib.shown(document.querySelector('#ui-away-banner'))", 8.0);
        assert_contains('<b>bold</b> & "quotes"', (string)(uab_banner($page)['text'] ?? ''), 'a note with markup is shown as text');
        assert_equal(0, ibb($page, "document.querySelectorAll('#ui-away-banner b').length"), 'and no element is made from it');
    });

    $group('Back: posts away_clear, opens the digest sheet, the banner goes', static function () use (&$page, $set, $open, $log, $now): void {
        [$record, $ended] = uab_away($now, $now + 3600, 'lunch');
        $set(uab_config($record) + ['digest' => uab_digest($now, $ended)]);
        $open();
        ibb_wait($page, "!!document.querySelector('#ui-away-banner') && window.__ib.shown(document.querySelector('#ui-away-banner'))", 8.0);
        assert_true(ibb_act($page, 'away-back', UAB_BANNER), 'Back is tapped');
        $posted = uab_wait_requests($log, 'away_clear');
        assert_equal(1, count($posted), 'one away_clear reaches the host');
        assert_equal(['action' => 'away_clear'], uab_clean($posted[0] ?? []), 'carrying nothing else');
        assert_true(ibb_wait($page, "window.__ib.dialogOpen('" . UAB_DIGEST . "')", 6.0), '#ui-digest-dialog opens');
        assert_equal(0, count(inbox_requests($log, 'digest')), 'with the digest Back returned, no extra digest call');
        $sheet = uab_sheet($page) ?? [];
        assert_equal(9, $sheet['items'] ?? null, 'it shows the nine items of the returned digest');
        assert_true(ibb_wait($page, "!document.querySelector('#ui-away-banner') || !window.__ib.shown(document.querySelector('#ui-away-banner'))", 8.0), 'the banner is gone');
        $label = (string)ibb($page, "window.__ib.norm((Array.prototype.slice.call(document.querySelectorAll('[data-act=\"away-open\"]')).filter(window.__ib.shown)[0] || document.body).textContent)");
        assert_true(stripos($label, 'update') === false, 'and the button reads Away again (not Update away)');
    });

    $group('A dashboard fragment that was requested before Back does not bring the banner back (Contract 22)', static function () use (&$page, $set, $open, $log, $now): void {
        [$record, $ended] = uab_away($now, $now + 3600, 'lunch');
        $set(uab_config($record) + ['digest' => uab_digest($now, $ended)]);
        $open();
        assert_true(ibb_wait($page, "!!document.querySelector('#ui-away-banner') && window.__ib.shown(document.querySelector('#ui-away-banner'))", 8.0), 'the banner is there');
        // The page's own fetch is wrapped: the next /fragment request goes out at once (and is answered while still away), but
        // its response is only handed to the page when the test releases it, after Back.
        ibb($page, "(function () { var orig = window.fetch; window.__hold = { armed: true, held: false, release: null }; window.fetch = function (u) { var p = orig.apply(this, arguments); if (String(u).indexOf('/fragment') === 0 && window.__hold.armed) { window.__hold.armed = false; return p.then(function (r) { return new Promise(function (res) { window.__hold.held = true; window.__hold.release = function () { res(r); }; }); }); } return p; }; return true; }())");
        $held = ibb_wait($page, "(function () { if (!window.__hold.held) { document.dispatchEvent(new Event('visibilitychange')); } return window.__hold.held; }())", 9.0);
        assert_true($held, 'a poll is in flight with its response held (it carries the banner)');

        if (!$held) {
            return;
        }

        assert_true(ibb_act($page, 'away-back', UAB_BANNER), 'Back is tapped meanwhile');
        assert_equal(1, count(uab_wait_requests($log, 'away_clear')), 'the host gets away_clear');
        assert_true(ibb_wait($page, "!document.querySelector('#ui-away-banner') || !window.__ib.shown(document.querySelector('#ui-away-banner'))", 6.0), 'the banner is gone');
        ibb($page, 'window.__hold.release(); true');
        usleep(900000);
        assert_equal(null, uab_banner($page), 'the stale fragment is ignored when it finally arrives: no banner');
        $label = (string)ibb($page, "window.__ib.norm((Array.prototype.slice.call(document.querySelectorAll('[data-act=\"away-open\"]')).filter(window.__ib.shown)[0] || document.body).textContent)");
        assert_true(stripos($label, 'update') === false, 'and the button still reads Away, not Update away');
    });

    $group('Digest sheet: the note first, the groups in Contract order with counts, the items', static function () use (&$page, $set, $open, $log, $now): void {
        [$record] = uab_away($now, $now + 3600, 'was fixing the importer');
        $set(uab_config($record) + ['digest' => uab_digest($now, $record + ['back_at' => null])]);
        $open();
        ibb_wait($page, "!!document.querySelector('#ui-away-banner') && window.__ib.shown(document.querySelector('#ui-away-banner'))", 8.0);
        assert_true(ibb_act($page, 'digest-open', UAB_BANNER), 'Digest in the banner is tapped');
        $posted = uab_wait_requests($log, 'digest');
        assert_equal(['action' => 'digest'], uab_clean($posted[0] ?? []), 'a digest request with no since goes to the host');
        assert_true(ibb_wait($page, "window.__ib.dialogOpen('" . UAB_DIGEST . "')", 6.0), '#ui-digest-dialog opens');
        $sheet = uab_sheet($page) ?? [];
        $keys = array_map(static fn (array $g): string => (string)$g['key'], $sheet['groups'] ?? []);
        assert_equal(away_group_keys(), $keys, 'the groups are in Contract order');
        assert_equal([2, 1, 1, 1, 1, 1, 1, 1], array_map(static fn (array $g): mixed => $g['count'], $sheet['groups'] ?? []), 'each has its data-count');
        assert_equal([2, 1, 1, 1, 1, 1, 1, 1], array_map(static fn (array $g): int => count($g['items']), $sheet['groups'] ?? []), 'and as many [data-digest-item] as its count');
        $text = (string)($sheet['text'] ?? '');
        assert_true(strpos($text, 'was fixing the importer') !== false && strpos($text, 'was fixing the importer') < strpos($text, 'Blocked on a prompt'), 'the note comes before the first group');

        foreach (['Blocked on a prompt', 'Waiting on you to run something', 'Waiting for your review', 'Waiting on your decision or input', 'Done', 'Still running', 'Failed or ended', 'Waiting on other work'] as $i => $label) {
            assert_contains($label, (string)($sheet['groups'][$i]['text'] ?? ''), "group " . ($i + 1) . " is labelled \"{$label}\"");
            assert_contains('(' . [2, 1, 1, 1, 1, 1, 1, 1][$i] . ')', (string)($sheet['groups'][$i]['text'] ?? ''), "group " . ($i + 1) . ' shows its count');
        }

        $first = $sheet['groups'][0]['items'][0] ?? [];
        assert_equal('/session?agent_session_id=conv-q-old', $first['href'] ?? null, 'the oldest waiting item comes first and links to its url');
        foreach (['Importer fix', 'shop', 'Which column holds the SKU?', 'sku', 'code'] as $needle) {
            assert_contains($needle, (string)($first['text'] ?? ''), "a needs-you item shows \"{$needle}\"");
        }

        assert_true(preg_match('/2\s*h|2 hours/i', (string)($first['text'] ?? '')) === 1, 'and how long it has waited (2 h 30 m, about 9000 s)');
        assert_equal('/session?agent_session_id=conv-q-new', $sheet['groups'][0]['items'][1]['href'] ?? null, 'the newer one second');
        $done = $sheet['groups'][4]['items'][0] ?? [];

        foreach (['Docs refresh', 'sessioneer', 'All planned work is done.', 'abc1234'] as $needle) {
            assert_contains($needle, (string)($done['text'] ?? ''), "a done item shows \"{$needle}\"");
        }

        assert_true(!str_contains((string)($done['text'] ?? ''), 'abc1234f'), 'the commit is the short sha, not the whole hash');
        assert_true(preg_match('/pass|✓|ok/i', (string)($done['text'] ?? '')) === 1, 'and says the tests passed');
        assert_equal('/session?agent_session_id=conv-d-1', $done['href'] ?? null, 'its link is its url');
        $gone = $sheet['groups'][6]['items'][0] ?? [];
        assert_contains('Old worker', (string)($gone['text'] ?? ''), 'the unlisted ended session is named');
        assert_true(preg_match('/ended/i', (string)($gone['text'] ?? '')) === 1, 'and said to have ended');
        assert_equal('/session?agent_session_id=conv-old', $gone['href'] ?? null, 'with a link by conversation id');
    });

    $group('Digest from the menu at any time, not away', static function () use (&$page, $set, $open, $log, $now): void {
        $set(['digest' => uab_digest($now, null)]);
        $open();
        assert_equal(null, uab_banner($page), 'no banner');
        assert_true(ibb($page, "(function () { var b = document.querySelector('[data-act=\"digest-open\"]'); if (!b) { return false; } b.click(); return true; }())") === true, 'a [data-act=digest-open] exists outside the banner (the Sessions menu) and is tapped');
        assert_equal(1, count(uab_wait_requests($log, 'digest')), 'the host gets one digest request');
        assert_true(ibb_wait($page, "window.__ib.dialogOpen('" . UAB_DIGEST . "')", 6.0), 'the sheet opens');
        $sheet = uab_sheet($page) ?? [];
        assert_equal(9, $sheet['items'] ?? null, 'with the digest\'s nine items');
        assert_equal(1, ibb($page, "document.querySelectorAll('#ui-digest-dialog [data-act=\"digest-round\"]').length"), 'and an Answer round button');
    });

    $group('An empty digest: no items, no Answer round', static function () use (&$page, $set, $open): void {
        $set(['digest' => away_digest([], ['idle_count' => 4])]);
        $open();
        ibb($page, "(function () { var b = document.querySelector('[data-act=\"digest-open\"]'); if (b) { b.click(); } return true; }())");
        assert_true(ibb_wait($page, "window.__ib.dialogOpen('" . UAB_DIGEST . "')", 6.0), 'the sheet opens');
        $sheet = uab_sheet($page) ?? [];
        assert_equal(0, $sheet['items'] ?? null, 'no [data-digest-item]');
        assert_equal(0, ibb($page, "document.querySelectorAll('#ui-digest-dialog [data-digest-group][data-count]:not([data-count=\"0\"])').length"), 'no group with a count above 0');
        assert_equal(false, ibb_has_act($page, 'digest-round', UAB_DIGEST), 'no Answer round button');
    });

    $group('Answer round (N) from the digest runs the round over exactly the sessions blocked on a prompt', static function () use (&$page, $set, $open, $log, $now): void {
        $set(['digest' => uab_digest($now, null)]);
        $open();
        ibb($page, "(function () { var b = document.querySelector('[data-act=\"digest-open\"]'); if (b) { b.click(); } return true; }())");
        ibb_wait($page, "window.__ib.dialogOpen('" . UAB_DIGEST . "')", 6.0);
        $label = (string)ibb($page, "window.__ib.norm((document.querySelector('#ui-digest-dialog [data-act=\"digest-round\"]') || document.body).textContent)");
        assert_true(preg_match('/Answer round \(2\)/', $label) === 1, "the button reads \"Answer round (2)\" (got \"{$label}\")");
        assert_true(ibb_act($page, 'digest-round', UAB_DIGEST), 'it is tapped');
        assert_true(ibb_wait($page, "window.__ib.dialogOpen('" . UAB_ROUND . "')", 6.0), 'the Phase 3 round dialog opens');
        assert_true(ibb_wait($page, "(function () { var p = document.querySelector('#ui-round-dialog [data-round-progress]'); return !!p && /\\b1 of 2\\b/.test(window.__ib.norm(p.textContent)); }())", 6.0), 'at "1 of 2"');
        assert_contains('Importer fix', ibb_text($page, UAB_ROUND), 'the session that has waited longest (titled "Importer fix") is first');
        assert_true(ibb($page, 'window.__ib.clickRe("(^|\\\\. )Yes$", ' . json_encode(UAB_ROUND) . ')') === true, 'Yes is tapped');
        $answers = [];
        $deadline = microtime(true) + 4;

        do {
            $answers = inbox_requests($log, 'answer_prompt');
            usleep(100000);
        } while ($answers === [] && microtime(true) < $deadline);

        assert_equal('q-old', $answers[0]['session'] ?? null, 'the answer goes to the first session');
        assert_equal(0, count(inbox_requests($log, 'session_detail', 'd-1')) + count(inbox_requests($log, 'session_detail', 'r-1')) + count(inbox_requests($log, 'session_detail', 'run-1')), 'sessions with no prompt are not part of the round');
    });

    $group('Return times are computed, and every time is shown, in the browser\'s own zone (Contract 11.9)', static function () use (&$page, $set, $open, $log, $now): void {
        $tokyo = new DateTimeZone('Asia/Tokyo');
        cdp_call($page, 'Emulation.setTimezoneOverride', ['timezoneId' => 'Asia/Tokyo']);

        try {
            $choose = static function (string $label) use (&$page, $set, $open, $log): array {
                $set();
                $open();
                ibb_act($page, 'away-open');
                ibb_wait($page, "window.__ib.dialogOpen('" . UAB_AWAY . "')");
                assert_true(uab_choose($page, $label), "\"{$label}\" is chosen");
                ibb_act($page, 'away-start', UAB_AWAY);

                return uab_clean(uab_wait_requests($log, 'away_set')[0] ?? []);
            };
            $request = $choose('Tomorrow 09:00');
            assert_equal((new DateTimeImmutable('tomorrow 09:00', $tokyo))->getTimestamp(), $request['until'] ?? null, 'Tomorrow 09:00 is 09:00 tomorrow in the browser zone (Tokyo here), posted as unix seconds in `until`');
            assert_true(!array_key_exists('choice', $request), 'and the choice name is not posted');

            if ((int)(new DateTimeImmutable('now', $tokyo))->format('Hi') < 1950) {
                $request = $choose('Tonight 20:00');
                assert_equal((new DateTimeImmutable('today 20:00', $tokyo))->getTimestamp(), $request['until'] ?? null, 'Tonight 20:00 is 20:00 today in the browser zone');
            } else {
                echo "  SKIP: after 19:50 in the browser zone \"tonight\" is not checked\n";
            }

            $since = $now - 7200;
            $set(uab_config(['since' => $since, 'until' => $now + 3600, 'note' => null]) + ['digest' => uab_digest($now, ['since' => $since, 'until' => $now + 3600, 'note' => null, 'back_at' => null])]);
            $open();
            ibb_wait($page, "!!document.querySelector('#ui-away-banner') && window.__ib.shown(document.querySelector('#ui-away-banner'))", 8.0);
            $text = (string)(uab_banner($page)['text'] ?? '');
            $hm = static fn (int $t, ?DateTimeZone $z): string => (new DateTimeImmutable('@' . $t))->setTimezone($z ?? new DateTimeZone('UTC'))->format('H:i');
            assert_contains('Away since ' . $hm($since, $tokyo) . ', back around ' . $hm($now + 3600, $tokyo), $text, 'the banner shows both times in the browser zone');
            ibb_act($page, 'digest-open', UAB_BANNER);
            ibb_wait($page, "window.__ib.dialogOpen('" . UAB_DIGEST . "')", 6.0);
            $sheet = (string)(uab_sheet($page)['text'] ?? '');
            assert_true(!str_contains($sheet, $hm($since, null)) && !str_contains($sheet, $hm($now + 3600, null)), 'the digest sheet shows no time in UTC (Tokyo is 9 hours ahead, so a UTC time would stand out)');
        } finally {
            cdp_call($page, 'Emulation.setTimezoneOverride', ['timezoneId' => '']);
        }
    });

    $group('Layout: banner, dialog and sheet inside the viewport, light and dark, phone and desktop', static function () use (&$page, $set, $open, $now): void {
        [$record] = uab_away($now, $now + 3600, 'was fixing the importer with a fairly long note that has to wrap on a small screen without breaking the page');
        $inside = static function (array &$page, string $selector, string $label, string $tag): void {
            $rect = ibb($page, "(function () { var e = document.querySelector(" . json_encode($selector) . "); if (!e) { return null; } var r = e.getBoundingClientRect(); return { left: r.left, right: r.right, width: r.width, vw: window.innerWidth }; }())");
            assert_true(is_array($rect) && $rect['left'] >= -1 && $rect['right'] <= $rect['vw'] + 1 && $rect['width'] > 0, "{$tag}: {$label} lies inside the viewport width");
        };

        foreach (ibb_viewports() as [$width, $height, $mobile]) {
            foreach (['light', 'dark'] as $theme) {
                $tag = "{$width}px {$theme}";
                cdp_set_viewport($page, $width, $height, 1.0, $mobile);
                $set(uab_config($record) + ['digest' => uab_digest($now, $record + ['back_at' => null])]);
                $open(ibb_theme($theme));
                assert_true(ibb_wait($page, "!!document.querySelector('#ui-away-banner') && window.__ib.shown(document.querySelector('#ui-away-banner'))", 8.0), "{$tag}: the banner shows");
                $inside($page, '#ui-away-banner', 'the banner', $tag);
                assert_equal(false, ibb($page, 'document.documentElement.scrollWidth > window.innerWidth + 1'), "{$tag}: the page does not scroll sideways with the banner");
                assert_true(ibb_act($page, 'away-open'), "{$tag}: the Away button works");
                assert_true(ibb_wait($page, "window.__ib.dialogOpen('" . UAB_AWAY . "')"), "{$tag}: the dialog opens");
                $inside($page, UAB_AWAY, 'the away dialog', $tag);
                $paint = ibb($page, "(function () { var d = document.querySelector('#ui-away-dialog'); var cs = getComputedStyle(d); return [cs.color, cs.backgroundColor]; }())");
                assert_true(is_array($paint) && $paint[0] !== $paint[1] && $paint[1] !== 'rgba(0, 0, 0, 0)', "{$tag}: the dialog has its own background and a different text colour");
                assert_equal(false, ibb($page, 'document.documentElement.scrollWidth > window.innerWidth + 1'), "{$tag}: no sideways scroll with the dialog open");
                $open(ibb_theme($theme));
                ibb_wait($page, "!!document.querySelector('#ui-away-banner') && window.__ib.shown(document.querySelector('#ui-away-banner'))", 8.0);
                ibb_act($page, 'digest-open', UAB_BANNER);
                assert_true(ibb_wait($page, "window.__ib.dialogOpen('" . UAB_DIGEST . "')", 6.0), "{$tag}: the digest sheet opens");
                $inside($page, UAB_DIGEST, 'the digest sheet', $tag);
                $paint = ibb($page, "(function () { var d = document.querySelector('#ui-digest-dialog'); var cs = getComputedStyle(d); return [cs.color, cs.backgroundColor]; }())");
                assert_true(is_array($paint) && $paint[0] !== $paint[1] && $paint[1] !== 'rgba(0, 0, 0, 0)', "{$tag}: the sheet has its own background and a different text colour");
                $overflowing = ibb($page, "(function () { var d = document.querySelector('#ui-digest-dialog'); return Array.prototype.slice.call(d.querySelectorAll('[data-digest-item]')).filter(function (i) { return i.getBoundingClientRect().right > window.innerWidth + 1; }).length; }())");
                assert_equal(0, $overflowing, "{$tag}: no digest item sticks out to the right");
                assert_equal(false, ibb($page, 'document.documentElement.scrollWidth > window.innerWidth + 1'), "{$tag}: no sideways scroll with the sheet open");
            }
        }

        cdp_set_viewport($page, 390, 844, 1.0, true);
    });
} finally {
    cdp_close_page($page);
    cdp_shutdown($browser);
}

test_exit();
