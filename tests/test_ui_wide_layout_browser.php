<?php
declare(strict_types=1);

/**
 * The wide layout (>= 1100px) in Chrome against canned_agent only: the dashboard is a sidebar beside one
 * iframe of /session?embed=1, a card click selects a session and updates the address, /?session=X and a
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
// The canned list plus one idle session, so the dense-row checks have a plain card to measure.
$hierarchy = $scratch . '/hierarchy.json';
$now = time();
file_put_contents($hierarchy, json_encode([
    'rows' => [
        ['name' => 'cc-20260101-1200', 'title' => 'Fix the login redirect bug', 'working' => true, 'activity' => $now - 120, 'workdir' => '/home/user/www/demo-project', 'pending_wake' => ['count' => 2, 'next_at' => $now + 3600, 'next_at_local' => '2026-01-01 13:00']],
        ['name' => 'cc-20260101-1300', 'title' => 'Clean up temp files', 'profile' => 'work', 'working' => true, 'blocked_reason' => 'Do you want to proceed?', 'prompt_context' => "Bash command\n\n  rm -rf /tmp/dashboard-example", 'prompt_options' => [['number' => 1, 'label' => 'Yes'], ['number' => 2, 'label' => 'No']], 'activity' => $now - 60, 'workdir' => '/home/user/www/other-project'],
        ['name' => 'cc-20260101-1500', 'title' => 'Idle ticket triage', 'activity' => $now - 3600, 'workdir' => '/home/user/www/idle-project'],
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
        $frameSrc = "(document.getElementById('ui-detail-frame').getAttribute('src') || '')";

        // --- narrow: unchanged ---
        assert_true(cdp_set_viewport($page, 390, 844, 1.0, true), 'wide: phone viewport set');
        assert_true(cdp_navigate($page, $base . '/'), 'narrow: dashboard loads');
        assert_equal('none', cdp_evaluate($page, "getComputedStyle(document.getElementById('ui-detail')).display"), 'narrow: the pane is not shown');
        assert_equal('', cdp_evaluate($page, $frameSrc), 'narrow: the iframe never loads');
        assert_equal('fixed', cdp_evaluate($page, "getComputedStyle(document.querySelector('.ui-tabbar')).position"), 'narrow: the tab bar stays');
        assert_equal('static', cdp_evaluate($page, "getComputedStyle(document.getElementById('ui-app')).position"), 'narrow: the dashboard is not a sidebar');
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
        assert_equal(false, cdp_evaluate($page, "document.getElementById('ui-detail-empty').hidden"), 'wide: the empty state shows');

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

        // --- narrow with a session in the address goes to the full page ---
        assert_true(cdp_set_viewport($page, 390, 844, 1.0, true), 'wide: back to a phone viewport');
        assert_true(cdp_navigate($page, $base . '/?session=' . $name), 'narrow: /?session= loads');
        assert_true(uidb_wait($page, "location.pathname === '/session'"), 'narrow: /?session= opens the full session page');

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
