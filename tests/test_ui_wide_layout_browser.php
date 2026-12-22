<?php
declare(strict_types=1);

/**
 * The wide layout (>= 1100px) in Chrome against canned_agent only: the dashboard is a sidebar beside one
 * iframe of /session?embed=1, the Status overview is the empty right pane, the tab bar overlays Search,
 * Archived and Status on that pane, a card click selects a session and updates the address, an archived
 * row opens its embed, `n` jumps to the next session needing input, /?session=X, /?archived=X and a
 * standalone /session?session=X land on the same shell, and a narrow viewport is unchanged.
 */
require __DIR__ . '/lib/assert.php';
require __DIR__ . '/lib/harness.php';
require __DIR__ . '/lib/free_port.php';
require __DIR__ . '/lib/cdp.php';

function uidb_wait(array &$page, string $expression, float $timeout = 5.0): bool
{
    $deadline = microtime(true) + $timeout;
    do {
        if (cdp_evaluate($page, $expression) === true) {
            return true;
        }
        usleep(50000);
    } while (microtime(true) < $deadline);
    return false;
}

function uidb_change(array &$page, string $id, string|bool $value): void
{
    $property = is_bool($value) ? 'checked' : 'value';
    cdp_evaluate($page, '(function () { var el = document.getElementById(' . json_encode($id) . '); el.' . $property . ' = ' . json_encode($value) . '; el.dispatchEvent(new Event("change", { bubbles: true })); }())');
}

function uidb_preferences(array &$page): mixed
{
    return cdp_evaluate($page, "({ theme: document.getElementById('ui-theme').value, poll: document.getElementById('ui-poll').value, workers: document.getElementById('ui-show-workers').checked, idle: document.getElementById('ui-hide-idle').checked })");
}

$scratch = sys_get_temp_dir() . '/sessioneer-test-wide-' . getmypid();
mkdir($scratch, 0700);
// The canned list plus one idle session, so the dense-row checks have a plain card to measure, and a
// second blocked session, so the keyboard shortcut has somewhere to move to after the first one.
$hierarchy = $scratch . '/hierarchy.json';
$now = time();
file_put_contents($hierarchy, json_encode([
    'rows' => [
        ['name' => 'cc-20260101-1200', 'title' => 'Fix the login redirect bug', 'working' => true, 'activity' => $now - 120, 'workdir' => '/home/user/www/demo-project', 'pending_wake' => ['count' => 2, 'next_at' => $now + 3600, 'next_at_local' => '2026-01-01 13:00']],
        ['name' => 'cc-20260101-1300', 'title' => 'Clean up temp files', 'profile' => 'work', 'working' => true, 'blocked_reason' => 'Do you want to proceed?', 'prompt_context' => "Bash command\n\n  rm -rf /tmp/dashboard-example", 'prompt_options' => [['number' => 1, 'label' => 'Yes'], ['number' => 2, 'label' => 'No']], 'activity' => $now - 60, 'workdir' => '/home/user/www/other-project'],
        ['name' => 'cc-20260101-1500', 'title' => 'Idle ticket triage', 'activity' => $now - 3600, 'workdir' => '/home/user/www/idle-project'],
        ['name' => 'cc-20260101-1800', 'title' => 'Approve the deploy plan', 'working' => true, 'blocked_reason' => 'Approve the deploy plan?', 'prompt_context' => "Deploy plan\n\n  ship the sidebar", 'prompt_options' => [['number' => 1, 'label' => 'Approve'], ['number' => 2, 'label' => 'Reject']], 'activity' => $now - 200, 'workdir' => '/home/user/www/deploy-project'],
    ],
]));
putenv('CANNED_HIERARCHY=' . $hierarchy);
$agentSocket = $scratch . '/agent.sock';
$agentHarness = start_harness(['php', __DIR__ . '/fixtures/canned_agent.php'], $agentSocket);
$port = test_free_port();
$server = proc_open(
    ['php', '-d', 'session.save_path=' . $scratch, '-S', "127.0.0.1:{$port}", '-t', dirname(__DIR__) . '/public', dirname(__DIR__) . '/public/index.php'],
    [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', $scratch . '/server.log', 'w']],
    $pipes,
    null,
    array_merge(getenv(), ['SESSIONEER_AGENT_SOCKET' => $agentSocket])
);
$base = "http://127.0.0.1:{$port}";
$browser = null;
$page = null;

try {
    assert_true(is_resource($server), 'wide: isolated PHP server starts');
    if (isset($pipes[0]) && is_resource($pipes[0])) {
        fclose($pipes[0]);
    }
    $deadline = microtime(true) + 3.0;
    do {
        $connection = @fsockopen('127.0.0.1', $port, $errno, $error, 0.2);
        if (is_resource($connection)) {
            fclose($connection);
            break;
        }
        usleep(50000);
    } while (microtime(true) < $deadline);

    $chromeBin = cdp_find_chrome();
    if ($chromeBin === null) {
        echo "  SKIP: no headless browser found - this test file has nothing else to check\n";
    } else {
        $browser = cdp_launch($chromeBin);
        $page = $browser !== null ? cdp_open_page($browser) : null;
        assert_true($page !== null, 'wide: Chrome opens a test page');
    }

    if ($page !== null) {
        $name = 'cc-20260101-1200';
        $archived = '99999999-8888-4777-a666-555555555555';
        $frameSrc = "(document.getElementById('ui-detail-frame').getAttribute('src') || '')";

        // --- narrow: unchanged ---
        assert_true(cdp_set_viewport($page, 390, 844, 1.0, true), 'wide: phone viewport set');
        assert_true(cdp_navigate($page, $base . '/'), 'narrow: dashboard loads');
        assert_equal('none', cdp_evaluate($page, "getComputedStyle(document.getElementById('ui-detail')).display"), 'narrow: the pane is not shown');
        assert_equal('', cdp_evaluate($page, $frameSrc), 'narrow: the iframe never loads');
        assert_equal('fixed', cdp_evaluate($page, "getComputedStyle(document.querySelector('.ui-tabbar')).position"), 'narrow: the tab bar stays');
        assert_equal('static', cdp_evaluate($page, "getComputedStyle(document.getElementById('ui-app')).position"), 'narrow: the dashboard is not a sidebar');
        assert_equal('none', cdp_evaluate($page, "getComputedStyle(document.getElementById('ui-resizer')).display"), 'narrow: no resize handle');
        assert_true(cdp_click($page, '.ui-card a.ui-title'), 'narrow: a card link is clicked');
        assert_true(uidb_wait($page, "location.pathname === '/session'"), 'narrow: the card opens the full session page');
        assert_equal(false, cdp_evaluate($page, "document.body.classList.contains('ui-embed')"), 'narrow: no embed class on a plain session page');
        assert_true(cdp_evaluate($page, "getComputedStyle(document.querySelector('.sess-back')).display") !== 'none', 'narrow: the session page keeps its back button');
        assert_true(cdp_evaluate($page, "getComputedStyle(document.querySelector('.ui-card[data-session=\"cc-20260101-1500\"] .ui-sess-name')).display") !== 'none', 'narrow: the session name is still shown');

        // --- wide: a card click selects the session in the pane ---
        assert_true(cdp_set_viewport($page, 1400, 900, 1.0, false), 'wide: desktop viewport set');
        assert_true(cdp_navigate($page, $base . '/'), 'wide: dashboard loads');
        assert_equal('fixed', cdp_evaluate($page, "getComputedStyle(document.getElementById('ui-app')).position"), 'wide: the dashboard is the sidebar');
        assert_equal(380, cdp_evaluate($page, "Math.round(document.getElementById('ui-app').getBoundingClientRect().width)"), 'wide: the sidebar is 380px');
        assert_equal(1020, cdp_evaluate($page, "Math.round(document.getElementById('ui-detail').getBoundingClientRect().width)"), 'wide: the pane takes the rest');
        assert_equal('', cdp_evaluate($page, $frameSrc), 'wide: nothing is selected at first');

        // --- resizable sidebar: handle, remembered width, clamps; the narrow layout never shows the handle ---
        $sideW = "Math.round(document.getElementById('ui-app').getBoundingClientRect().width)";
        $paneLeft = "Math.round(document.getElementById('ui-detail').getBoundingClientRect().left)";
        $key = "sessioneer.sidebarWidth";
        assert_equal('block', cdp_evaluate($page, "getComputedStyle(document.getElementById('ui-resizer')).display"), 'wide: the resize handle shows');
        cdp_evaluate($page, "document.getElementById('ui-resizer').dispatchEvent(new KeyboardEvent('keydown', {key: 'ArrowRight', bubbles: true, cancelable: true})), 0");
        assert_equal(400, cdp_evaluate($page, $sideW), 'wide: ArrowRight widens the sidebar by 20px');
        assert_equal(400, cdp_evaluate($page, $paneLeft), 'wide: the pane starts where the wider sidebar ends');
        assert_equal('400', cdp_evaluate($page, "localStorage.getItem('" . $key . "')"), 'wide: the width is remembered');
        assert_true(cdp_navigate($page, $base . '/'), 'wide: dashboard reloads');
        assert_equal(400, cdp_evaluate($page, $sideW), 'wide: the remembered width is applied after a reload');
        cdp_evaluate($page, "localStorage.setItem('" . $key . "', '9999'), 0");
        assert_true(cdp_navigate($page, $base . '/'), 'wide: dashboard reloads with an oversized width');
        assert_equal(640, cdp_evaluate($page, $sideW), 'wide: the width is clamped to 640px');
        cdp_evaluate($page, "localStorage.setItem('" . $key . "', '10'), 0");
        assert_true(cdp_navigate($page, $base . '/'), 'wide: dashboard reloads with a tiny width');
        assert_equal(280, cdp_evaluate($page, $sideW), 'wide: the width is clamped to 280px');
        cdp_evaluate($page, "document.getElementById('ui-resizer').dispatchEvent(new MouseEvent('dblclick', {bubbles: true})), 0");
        assert_equal(380, cdp_evaluate($page, $sideW), 'wide: double-click restores 380px');
        assert_equal(null, cdp_evaluate($page, "localStorage.getItem('" . $key . "')"), 'wide: the stored width is cleared');
        assert_equal(false, cdp_evaluate($page, "document.getElementById('ui-detail-empty').hidden"), 'wide: the empty state shows');

        // --- the overview fills the right pane while nothing is selected ---
        assert_equal(false, cdp_evaluate($page, "document.getElementById('ui-panel-status').hidden"), 'wide: the Status overview shows in the right pane with no session');
        assert_equal(380, cdp_evaluate($page, "Math.round(document.getElementById('ui-panel-status').getBoundingClientRect().left)"), 'wide: the overview starts where the sidebar ends');
        assert_equal(false, cdp_evaluate($page, "document.getElementById('ui-panel-sessions').hidden"), 'wide: the sidebar still lists the sessions beside it');
        assert_true(cdp_evaluate($page, "document.getElementById('ui-new').getClientRects().length > 0") === true, 'wide: the New button stays visible');

        // --- dense rows inside the 380px sidebar ---
        assert_true(cdp_evaluate($page, "(function () { var c = document.querySelector('.ui-card[data-session=\"cc-20260101-1500\"]'); return !!c && c.offsetHeight <= 96; }())") === true, 'wide: an idle card is at most 96px tall');
        assert_true(cdp_evaluate($page, "(function () { var t = document.querySelector('.ui-card[data-session=\"cc-20260101-1500\"] a.ui-title'); var cs = getComputedStyle(t); return t.offsetHeight <= 1.6 * parseFloat(cs.lineHeight); }())") === true, 'wide: the card title is one line');
        assert_equal('none', cdp_evaluate($page, "getComputedStyle(document.querySelector('.ui-card[data-session=\"cc-20260101-1500\"] .ui-sess-name')).display"), 'wide: the session name is hidden in the sidebar');
        assert_equal('none', cdp_evaluate($page, "getComputedStyle(document.querySelector('.ui-card[data-session=\"cc-20260101-1500\"] .ui-path')).display"), 'wide: the folder line is hidden in the sidebar');
        assert_true(cdp_evaluate($page, "document.getElementById('ui-app').scrollWidth <= document.getElementById('ui-app').clientWidth") === true, 'wide: the sidebar has no horizontal overflow');
        assert_true(cdp_evaluate($page, "Array.prototype.some.call(document.querySelectorAll('.ui-card[data-session=\"cc-20260101-1300\"] [data-act=\"answer\"]'), function (b) { return b.getClientRects().length > 0; })") === true, 'wide: a blocked card keeps its answer buttons visible');
        assert_true(cdp_click($page, '[data-act="select-toggle"]'), 'wide: select mode is turned on');
        assert_true(uidb_wait($page, "(function () { var b = document.querySelector('.ui-card[data-writable=\"1\"] input[data-select]'); return !!b && b.getClientRects().length > 0; }())"), 'wide: a writable card shows its checkbox');
        assert_true(cdp_evaluate($page, "(function () { var app = document.getElementById('ui-app').getBoundingClientRect(); var bar = document.getElementById('ui-select-bar').getBoundingClientRect(); return !document.getElementById('ui-select-bar').hidden && bar.left >= app.left - 1 && bar.right <= app.right + 1; }())") === true, 'wide: the selection bar fits the 380px sidebar');
        assert_true(cdp_click($page, '[data-act="select-toggle"]'), 'wide: select mode is turned off again');

        assert_true(cdp_click($page, '.ui-card a.ui-title'), 'wide: a card link is clicked');
        assert_equal('/session?session=' . $name . '&embed=1', cdp_evaluate($page, $frameSrc), 'wide: the click sets the iframe source');
        assert_equal('/', cdp_evaluate($page, 'location.pathname'), 'wide: the page itself does not navigate');
        assert_equal('?session=' . $name, cdp_evaluate($page, 'location.search'), 'wide: the address names the session');
        assert_equal(true, cdp_evaluate($page, "document.getElementById('ui-panel-status').hidden"), 'wide: selecting a session hides the Status overview');
        assert_true(uidb_wait($page, "(function () { var d = document.getElementById('ui-detail-frame').contentDocument; return !!(d && d.getElementById('sess-title') && d.readyState === 'complete'); }())"), 'wide: the session page loads in the pane');
        assert_equal(true, cdp_evaluate($page, "document.getElementById('ui-detail-frame').contentDocument.body.classList.contains('ui-embed')"), 'wide: the pane page is the embed variant');
        assert_equal('none', cdp_evaluate($page, "getComputedStyle(document.getElementById('ui-detail-frame').contentDocument.querySelector('.sess-back')).display"), 'wide: the embed hides the back button');
        assert_true(str_contains((string)cdp_evaluate($page, "document.getElementById('ui-detail-frame').contentDocument.getElementById('sess').className"), 'sess'), 'wide: the session UI mounted in the pane');
        assert_true(str_contains((string)cdp_evaluate($page, 'document.getElementById("ui-detail-frame").contentDocument.defaultView.getComputedStyle(document.getElementById("ui-detail-frame").contentDocument.querySelector(".sess")).display'), 'flex'), 'wide: the session layout fills the pane');
        assert_true(str_contains((string)cdp_evaluate($page, "document.querySelector('style:last-of-type').textContent"), $name), 'wide: the selected card is marked');

        // --- a link inside the pane opens through the shell ---
        cdp_evaluate($page, "(function () { var d = document.getElementById('ui-detail-frame').contentDocument; var a = d.createElement('a'); a.id = 'probe'; a.setAttribute('href', '/session?session=other-one'); a.textContent = 'x'; d.body.appendChild(a); }())");
        cdp_evaluate($page, "document.getElementById('ui-detail-frame').contentDocument.getElementById('probe').click()");
        assert_true(uidb_wait($page, "location.search === '?session=other-one'"), 'wide: a session link inside the pane updates the shell address');
        assert_equal('/session?session=other-one&embed=1', cdp_evaluate($page, $frameSrc), 'wide: ... and the pane source');

        // --- history ---
        cdp_evaluate($page, 'history.back()');
        assert_true(uidb_wait($page, "location.search === '?session=" . $name . "'"), 'wide: back returns to the previous selection');
        assert_equal('/session?session=' . $name . '&embed=1', cdp_evaluate($page, $frameSrc), 'wide: back restores the pane');
        cdp_evaluate($page, 'history.back()');
        assert_true(uidb_wait($page, "location.search === '' && document.getElementById('ui-detail-frame').hidden"), 'wide: back to the start clears the pane');

        // --- the pane's own navigation to / clears it instead of nesting the dashboard ---
        cdp_evaluate($page, "(function () { window.history.pushState({}, '', '/?session=" . $name . "'); }())");
        cdp_navigate($page, $base . '/?session=' . $name);
        assert_true(uidb_wait($page, "(function () { var d = document.getElementById('ui-detail-frame').contentDocument; return !!(d && d.getElementById('sess-title')); }())"), 'wide: the pane is loaded for the close check');
        cdp_evaluate($page, "document.getElementById('ui-detail-frame').contentWindow.location.href = '/'");
        assert_true(uidb_wait($page, "document.getElementById('ui-detail-frame').hidden && location.search === ''"), 'wide: the pane going to / closes the pane');

        // --- deep links ---
        assert_true(cdp_navigate($page, $base . '/?session=' . $name . '&jump_line=3'), 'wide: /?session= loads');
        assert_equal('/session?session=' . $name . '&embed=1&jump_line=3', cdp_evaluate($page, $frameSrc), 'wide: /?session= selects the session and keeps jump_line');
        assert_true(cdp_navigate($page, $base . '/session?session=' . $name), 'wide: a standalone session page loads');
        assert_true(uidb_wait($page, "location.pathname === '/' && location.search === '?session=" . $name . "'"), 'wide: a standalone /session moves into the shell');
        assert_true(uidb_wait($page, "(document.getElementById('ui-detail-frame').getAttribute('src') || '') === '/session?session=" . $name . "&embed=1'"), 'wide: ... with the session selected');

        // --- Search, Archived and Status overlay the right pane from the tab bar ---
        assert_true(cdp_navigate($page, $base . '/'), 'wide: dashboard reloads for the tab checks');
        $overlay = static fn (string $panel): string => "(function () { var p = document.getElementById('ui-panel-" . $panel . "'); if (!p || p.hidden || getComputedStyle(p).display === 'none') { return 'hidden'; } var r = p.getBoundingClientRect(); var hit = document.elementFromPoint(Math.round((r.left + r.right) / 2), Math.round((r.top + r.bottom) / 2)); return [Math.round(r.left), Math.round(r.width), !!(hit && hit.closest('#ui-panel-" . $panel . "'))]; }())";
        assert_true(cdp_click($page, '[data-tab="search"]'), 'wide: the Search tab is clicked');
        assert_true(uidb_wait($page, "getComputedStyle(document.getElementById('ui-panel-search')).display !== 'none'"), 'wide: Search opens in the right pane');
        assert_equal([380, 1020, true], cdp_evaluate($page, $overlay('search')), 'wide: Search covers the pane and sits on top');
        assert_equal(false, cdp_evaluate($page, "document.getElementById('ui-panel-sessions').hidden"), 'wide: the sidebar stays visible under Search');
        assert_true(cdp_click($page, '[data-tab="status"]'), 'wide: the Status tab is clicked');
        assert_true(uidb_wait($page, "!document.getElementById('ui-panel-status').hidden"), 'wide: Status opens in the right pane');
        assert_equal([380, 1020, true], cdp_evaluate($page, $overlay('status')), 'wide: Status covers the pane and sits on top');
        assert_true(cdp_click($page, '[data-tab="sessions"]'), 'wide: the Sessions tab is clicked');
        assert_equal([true, true, true], cdp_evaluate($page, "['search', 'archived', 'status'].map(function (n) { return document.getElementById('ui-panel-' + n).hidden; })"), 'wide: the Sessions tab removes every overlay');

        // --- an archived row opens its embed in the pane ---
        assert_true(cdp_click($page, '[data-tab="archived"]'), 'wide: the Archived tab is clicked');
        assert_true(uidb_wait($page, "document.querySelectorAll('[data-archived-row] a[href^=\"/archived-session?agent_session_id=\"]').length > 0"), 'wide: the archived list loads in the pane');
        assert_equal([380, 1020, true], cdp_evaluate($page, $overlay('archived')), 'wide: Archived covers the pane and sits on top');
        assert_true(cdp_click($page, '[data-archived-row] a[href^="/archived-session?agent_session_id="]'), 'wide: an archived row is clicked');
        assert_true(uidb_wait($page, "location.search === '?archived=" . $archived . "'"), 'wide: the address names the archived conversation');
        assert_equal('/archived-session?agent_session_id=' . $archived . '&embed=1', cdp_evaluate($page, $frameSrc), 'wide: the click loads the archived embed');
        assert_equal(true, cdp_evaluate($page, "document.getElementById('ui-panel-archived').hidden"), 'wide: the overlay closes when its row opens');
        assert_true(cdp_navigate($page, $base . '/?archived=' . $archived), 'wide: /?archived= loads');
        assert_equal('/archived-session?agent_session_id=' . $archived . '&embed=1', cdp_evaluate($page, $frameSrc), 'wide: /?archived= selects the archived conversation');
        assert_true(cdp_navigate($page, $base . '/archived-session?agent_session_id=' . $archived), 'wide: a standalone archived page loads');
        assert_true(uidb_wait($page, "location.pathname === '/' && location.search === '?archived=" . $archived . "'"), 'wide: the standalone archived page moves into the shell');

        // --- a plain page loaded inside the pane is replaced by its embed variant ---
        cdp_evaluate($page, "document.getElementById('ui-detail-frame').contentWindow.location.href = '/session?session=" . $name . "'");
        assert_true(uidb_wait($page, "location.search === '?session=" . $name . "'"), 'wide: a plain session page loaded in the pane updates the address');
        assert_true(uidb_wait($page, $frameSrc . " === '/session?session=" . $name . "&embed=1'"), 'wide: ... and is replaced by the embed variant');
        cdp_evaluate($page, "document.getElementById('ui-detail-frame').contentWindow.location.href = '/archived-session?agent_session_id=" . $archived . "'");
        assert_true(uidb_wait($page, "location.search === '?archived=" . $archived . "'"), 'wide: a plain archived page loaded in the pane updates the address');
        assert_true(uidb_wait($page, $frameSrc . " === '/archived-session?agent_session_id=" . $archived . "&embed=1'"), 'wide: ... and is replaced by its embed variant');

        // --- n jumps to the next session needing input ---
        $key = static fn (string $keyName, string $target = 'document.body', string $extra = ''): string => $target . ".dispatchEvent(new KeyboardEvent('keydown', {key: " . json_encode($keyName) . ", bubbles: true, cancelable: true{$extra}}))";
        $nextBlocked = <<<'JS'
        (function () { var cards = Array.prototype.slice.call(document.querySelectorAll('.ui-card[data-session]')); var m = /[?&]session=([^&]+)/.exec(location.search); var current = m ? decodeURIComponent(m[1]) : null; var start = -1; cards.forEach(function (c, i) { if (c.getAttribute('data-session') === current) { start = i; } }); for (var step = 1; step <= cards.length; step++) { var c = cards[(start + step + cards.length) % cards.length]; if (c && c.getAttribute('data-status') === 'blocked') { return c.getAttribute('data-session'); } } return null; }())
        JS;
        assert_true(cdp_navigate($page, $base . '/'), 'wide: dashboard reloads for the shortcut checks');
        assert_equal(2, cdp_evaluate($page, "document.querySelectorAll('.ui-card[data-status=\"blocked\"]').length"), 'wide: two cards need input for the shortcut');
        $expected = cdp_evaluate($page, $nextBlocked);
        assert_true(is_string($expected) && $expected !== '', 'wide: a blocked card is available to jump to');
        cdp_evaluate($page, $key('n'));
        assert_true(uidb_wait($page, "location.search === '?session=" . $expected . "'"), 'wide: n opens the next session needing input');
        $following = cdp_evaluate($page, $nextBlocked);
        cdp_evaluate($page, $key('n'));
        assert_true(uidb_wait($page, "location.search === '?session=" . $following . "'"), 'wide: n moves on to the next one');
        cdp_evaluate($page, $key('n'));
        assert_true(uidb_wait($page, "location.search === '?session=" . $expected . "'"), 'wide: n cycles back around');
        cdp_evaluate($page, $key('n', "document.getElementById('ui-agent-filter')"));
        usleep(250000);
        assert_equal('?session=' . $expected, cdp_evaluate($page, 'location.search'), 'wide: n is ignored while a select has focus');
        cdp_evaluate($page, "(function () { var i = document.createElement('input'); i.id = 'probe-input'; document.body.appendChild(i); i.focus(); }())");
        cdp_evaluate($page, $key('n', "document.getElementById('probe-input')"));
        usleep(250000);
        assert_equal('?session=' . $expected, cdp_evaluate($page, 'location.search'), 'wide: n is ignored while an input has focus');
        cdp_evaluate($page, "document.getElementById('probe-input').remove()");
        cdp_evaluate($page, $key('n', 'document.body', ', ctrlKey: true'));
        usleep(250000);
        assert_equal('?session=' . $expected, cdp_evaluate($page, 'location.search'), 'wide: a held Ctrl leaves n to the browser');
        assert_true(cdp_click($page, '#ui-new'), 'wide: the New dialog is opened for the shortcut check');
        assert_true(uidb_wait($page, "document.getElementById('ui-new-dialog').open"), 'wide: the New dialog is visible');
        cdp_evaluate($page, $key('n'));
        usleep(250000);
        assert_equal('?session=' . $expected, cdp_evaluate($page, 'location.search'), 'wide: n is ignored while a dialog is open');
        cdp_evaluate($page, "document.getElementById('ui-new-dialog').close()");
        assert_true(cdp_navigate($page, $base . '/?session=' . $name), 'wide: a session with a transcript loads for the in-pane shortcut');
        assert_true(uidb_wait($page, "(function () { var d = document.getElementById('ui-detail-frame').contentDocument; return !!(d && d.getElementById('sess-title')); }())"), 'wide: the framed session is ready');
        $expected = cdp_evaluate($page, $nextBlocked);
        cdp_evaluate($page, "document.getElementById('ui-detail-frame').contentDocument.body.dispatchEvent(new KeyboardEvent('keydown', {key: 'n', bubbles: true, cancelable: true}))");
        assert_true(uidb_wait($page, "location.search === '?session=" . $expected . "'"), 'wide: n inside the pane opens the next session needing input');

        // --- a prefill set from the pane reaches the shell's own New dialog ---
        assert_true(cdp_navigate($page, $base . '/?session=' . $name), 'wide: a session loads before the prefill check');
        assert_true(uidb_wait($page, "(function () { var d = document.getElementById('ui-detail-frame').contentDocument; return !!(d && d.getElementById('sess-title')); }())"), 'wide: the pane is ready for the prefill check');
        cdp_evaluate($page, "(function () { var w = document.getElementById('ui-detail-frame').contentWindow; w.sessionStorage.setItem('ui-new-prefill', JSON.stringify({agent: 'claude', workdir: '/home/user/www', prompt: '/takeover claude conversation-123'})); w.location.href = '/'; }())");
        assert_true(uidb_wait($page, "document.getElementById('ui-detail-frame').hidden && location.search === ''"), 'wide: the pane closes when the framed page navigates to /');
        assert_true(uidb_wait($page, "!!document.querySelector('dialog[open]')"), 'wide: the shell opens its own New session dialog');
        assert_equal('/takeover claude conversation-123', cdp_evaluate($page, "document.getElementById('ui-new-prompt').value"), 'wide: the pane prefill reaches the shell dialog');
        cdp_evaluate($page, "document.getElementById('ui-new-dialog').close()");

        // --- narrow with a session in the address goes to the full page ---
        assert_true(cdp_set_viewport($page, 390, 844, 1.0, true), 'wide: back to a phone viewport');
        assert_true(cdp_navigate($page, $base . '/?session=' . $name), 'narrow: /?session= loads');
        assert_true(uidb_wait($page, "location.pathname === '/session'"), 'narrow: /?session= opens the full session page');

        // --- narrow: tabs still toggle and the shortcut stays off ---
        assert_true(cdp_navigate($page, $base . '/'), 'narrow: dashboard reloads for the tab checks');
        assert_true(cdp_click($page, '[data-tab="archived"]'), 'narrow: the Archived tab is clicked');
        assert_equal([true, false], cdp_evaluate($page, "['sessions', 'archived'].map(function (n) { return document.getElementById('ui-panel-' + n).hidden; })"), 'narrow: only the archived panel shows, as before');
        assert_true(cdp_evaluate($page, "(function () { var r = document.querySelector('.ui-tabbar').getBoundingClientRect(); return r.width >= window.innerWidth - 1 && r.width <= window.innerWidth + 1; }())") === true, 'narrow: the tab bar stays full width');
        cdp_evaluate($page, $key('n'));
        usleep(250000);
        assert_equal('/', cdp_evaluate($page, 'location.pathname'), 'narrow: n does nothing');
        assert_equal('', cdp_evaluate($page, 'location.search'), 'narrow: ... and selects nothing');
        assert_true(cdp_navigate($page, $base . '/?archived=' . $archived), 'narrow: /?archived= loads');
        assert_true(uidb_wait($page, "location.pathname === '/archived-session' && location.search.indexOf('agent_session_id=" . $archived . "') !== -1"), 'narrow: /?archived= opens the full archived page');
        assert_equal(false, cdp_evaluate($page, "document.body.classList.contains('ui-embed')"), 'narrow: ... as a plain page, not an embed');

        assert_contains('ui-embed', (string)file_get_contents($base . '/session?session=' . $name . '&embed=1'), 'embed: embed=1 adds the body class');
        assert_true(!str_contains((string)file_get_contents($base . '/session?session=' . $name), 'ui-embed'), 'embed: a plain session page has no embed class');
    }
} finally {
    if ($page !== null) {
        cdp_close_page($page);
    }
    if ($browser !== null) {
        cdp_shutdown($browser);
    }
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    stop_harness($agentHarness, $agentSocket);
    putenv('CANNED_HIERARCHY');
    foreach (glob($scratch . '/*') ?: [] as $file) {
        unlink($file);
    }
    rmdir($scratch);
}

test_exit();
