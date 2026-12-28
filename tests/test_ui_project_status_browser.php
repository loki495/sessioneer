<?php
declare(strict_types=1);

/**
 * The Project status page in a real headless Chrome (tests/lib/cdp.php) against the fake host agent
 * tests/fixtures/project_status_ui_agent.php (scenarios from tests/lib/project_status_scenarios.php): no horizontal scroll at
 * 390px, 1100px and 1400px, one column on a phone and a card grid from tablet width up, the stale list above the cards, a
 * degraded card that says what failed, the 7-day timeline loading once when its fold opens (and a failed load staying
 * retryable), Refresh re-rendering without collapsing the open folds, a stale cache polling until it is fresh, the embed=1
 * variant inside the wide layout's pane (no back link, session links handed to the shell), and no script errors. Screenshots
 * of each width are written to PS_SCREENSHOT_DIR when that names a directory. Skips (exit 0) when no
 * Chrome is installed, like the other *_browser.php files.
 */

require __DIR__ . '/lib/assert.php';
require __DIR__ . '/lib/harness.php';
require __DIR__ . '/lib/free_port.php';
require __DIR__ . '/lib/cdp.php';
require __DIR__ . '/lib/project_status_scenarios.php';

function psb_wait(array &$page, string $expression, float $timeout = 5.0): bool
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

function psb_count(string $log, string $action): int
{
    $lines = array_values(array_filter(explode("\n", (string)@file_get_contents($log))));

    return count(array_filter($lines, static fn (string $l): bool => (json_decode($l, true)['action'] ?? '') === $action));
}

const PSB_NO_OVERFLOW = 'document.documentElement.scrollWidth <= document.documentElement.clientWidth && document.body.scrollWidth <= document.documentElement.clientWidth';

$scratch = sys_get_temp_dir() . '/sessioneer-test-project-status-browser-' . getmypid();
mkdir($scratch, 0700);
$agentSocket = $scratch . '/agent.sock';
$log = $scratch . '/agent.log';
$scenarioFile = $scratch . '/scenario.json';
putenv('PS_UI_LOG=' . $log);
putenv('PS_UI_SCENARIO=' . $scenarioFile);
$scenario = static function (array $status, array $timelines = []) use ($scenarioFile): void {
    file_put_contents($scenarioFile, json_encode(['status' => $status, 'timelines' => $timelines]));
};
$scenario(ps_page_populated(), ['sessioneer' => ps_timeline()]);

$agentHarness = start_harness(['php', __DIR__ . '/fixtures/project_status_ui_agent.php'], $agentSocket);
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
    assert_true(is_resource($server), 'project status browser: isolated PHP server starts');
    fclose($pipes[0]);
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
        assert_true($page !== null, 'project status browser: Chrome opens a test page');
    }

    if ($page !== null) {
        $shotDir = (string)getenv('PS_SCREENSHOT_DIR');
        $shot = static function (string $name) use (&$page, $shotDir): void {
            $png = $shotDir !== '' && is_dir($shotDir) ? cdp_screenshot($page) : null;

            if ($png !== null) {
                file_put_contents($shotDir . '/' . $name . '.png', $png);
                echo "  screenshot: {$shotDir}/{$name}.png\n";
            }
        };
        $tops = "Array.prototype.map.call(document.querySelectorAll('.ps-card'), function (c) { var r = c.getBoundingClientRect(); return [Math.round(r.left), Math.round(r.top + window.scrollY), Math.round(r.width)]; })";

        echo "Phone, 390px\n";
        assert_true(cdp_set_viewport($page, 390, 844, 1.0, true), 'phone viewport set');
        assert_true(cdp_navigate($page, $base . '/project-status'), 'the page loads');
        assert_equal(3, cdp_evaluate($page, "document.querySelectorAll('.ps-card').length"), 'three cards');
        assert_equal(true, cdp_evaluate($page, PSB_NO_OVERFLOW), 'no horizontal scroll');
        $cards = cdp_evaluate($page, $tops);
        assert_true(is_array($cards) && count($cards) === 3 && $cards[0][0] === $cards[1][0] && $cards[1][0] === $cards[2][0], 'one column: every card at the same left edge');
        assert_true($cards[1][1] > $cards[0][1], '... stacked one below the other');
        assert_true($cards[0][2] <= 390 && $cards[0][2] >= 340, '... each nearly the viewport wide');
        assert_equal(true, cdp_evaluate($page, "document.getElementById('ps-stale').getBoundingClientRect().bottom <= document.querySelector('.ps-card').getBoundingClientRect().top"), 'the stale list is above the first card');
        assert_equal(true, cdp_evaluate($page, "Array.prototype.every.call(document.querySelectorAll('.ps-count'), function (c) { var card = c.closest('.ps-card').getBoundingClientRect(); var r = c.getBoundingClientRect(); return r.left >= card.left && r.right <= card.right; })"), 'the five counts stay inside their card');
        assert_true(cdp_evaluate($page, "getComputedStyle(document.querySelector('.ps-back')).display") !== 'none', 'the back link is shown on a plain visit');
        $shot('project-status-390');

        echo "Tablet and desktop widths\n";
        assert_true(cdp_set_viewport($page, 1100, 900, 1.0, false), 'viewport 1100');
        assert_true(cdp_navigate($page, $base . '/project-status'), 'the page loads at 1100');
        assert_equal(true, cdp_evaluate($page, PSB_NO_OVERFLOW), '1100px: no horizontal scroll');
        $cards = cdp_evaluate($page, $tops);
        assert_true($cards[0][1] === $cards[1][1] && $cards[1][0] > $cards[0][0], '1100px: two cards share a row');
        $shot('project-status-1100');
        assert_true(cdp_set_viewport($page, 1600, 900, 1.0, false), 'viewport 1600');
        assert_true(cdp_navigate($page, $base . '/project-status'), 'the page loads at 1600');
        assert_equal(true, cdp_evaluate($page, PSB_NO_OVERFLOW), '1600px: no horizontal scroll');
        $cards = cdp_evaluate($page, $tops);
        assert_true($cards[0][1] === $cards[1][1] && $cards[1][1] === $cards[2][1], '1600px: three cards share a row');
        $shot('project-status-1600');

        echo "Drill-down timeline\n";
        assert_true(cdp_set_viewport($page, 390, 844, 1.0, true), 'phone viewport again');
        assert_true(cdp_navigate($page, $base . '/project-status'), 'the page reloads');
        @unlink($log);
        assert_equal('Loading…', cdp_evaluate($page, "document.querySelector('[data-ps-timeline=\"sessioneer\"] .ps-timeline-body').textContent"), 'the fold starts with a placeholder and no request');
        assert_equal(0, psb_count($log, 'project_timeline'), 'nothing is fetched before the fold opens');
        cdp_evaluate($page, "document.querySelector('[data-ps-timeline=\"sessioneer\"]').open = true");
        assert_true(psb_wait($page, "document.querySelectorAll('[data-ps-timeline=\"sessioneer\"] .ps-day').length === 7"), 'opening the fold loads seven days');
        assert_equal(1, psb_count($log, 'project_timeline'), 'one request');
        assert_equal(true, cdp_evaluate($page, "document.querySelector('[data-ps-timeline=\"sessioneer\"] .ps-day-head').textContent.indexOf('today') !== -1"), 'today is the first day');
        assert_equal(true, cdp_evaluate($page, "document.querySelector('[data-ps-timeline=\"sessioneer\"]').textContent.indexOf('Service <i>done</i>') !== -1"), 'a closed task is shown as text, never as markup');
        assert_equal(true, cdp_evaluate($page, PSB_NO_OVERFLOW), 'no horizontal scroll with the timeline open');
        cdp_evaluate($page, "var f = document.querySelector('[data-ps-timeline=\"sessioneer\"]'); f.open = false;");
        usleep(150000);
        cdp_evaluate($page, "document.querySelector('[data-ps-timeline=\"sessioneer\"]').open = true");
        usleep(300000);
        assert_equal(1, psb_count($log, 'project_timeline'), 'closing and reopening does not fetch again');
        $shot('project-status-390-timeline');

        echo "A failed timeline is retryable\n";
        cdp_evaluate($page, "document.querySelector('[data-ps-timeline=\"dotfiles\"]').open = true");
        assert_true(psb_wait($page, "document.querySelector('[data-ps-timeline=\"dotfiles\"] .ps-timeline-body').textContent.indexOf('could not be loaded: Unknown project') !== -1"), 'the failure and its reason are shown');
        $scenario(ps_page_populated(), ['sessioneer' => ps_timeline(), 'dotfiles' => ['ok' => true, 'project' => 'dotfiles', 'days' => ps_timeline()['days'], 'degraded' => ['commits' => 'Not a directory']]]);
        cdp_evaluate($page, "var f = document.querySelector('[data-ps-timeline=\"dotfiles\"]'); f.open = false;");
        usleep(150000);
        cdp_evaluate($page, "document.querySelector('[data-ps-timeline=\"dotfiles\"]').open = true");
        assert_true(psb_wait($page, "document.querySelectorAll('[data-ps-timeline=\"dotfiles\"] .ps-day').length === 7"), 'reopening retries and loads the days');
        assert_equal(true, cdp_evaluate($page, "document.querySelector('[data-ps-timeline=\"dotfiles\"]').textContent.indexOf('Commits: Not a directory') !== -1"), 'a degraded source is announced inside the timeline');

        echo "Refresh keeps the open folds\n";
        cdp_evaluate($page, "document.querySelector('[data-ps-timeline=\"sessioneer\"]').open = true");
        $scenario(ps_page_degraded(), ['sessioneer' => ps_timeline()]);
        assert_true(cdp_click($page, '#ps-refresh'), 'Refresh is clicked');
        assert_true(psb_wait($page, "document.body.textContent.indexOf('Some data is missing.') !== -1"), 'the page re-renders with the new data');
        assert_true(psb_wait($page, "document.querySelectorAll('[data-ps-timeline=\"sessioneer\"] .ps-day').length === 7"), 'a timeline that was open is open and loaded again');
        assert_equal(false, cdp_evaluate($page, "document.getElementById('ps-refresh').disabled"), 'the button is usable again');

        echo "Degraded card\n";
        assert_equal(true, cdp_evaluate($page, PSB_NO_OVERFLOW), 'no horizontal scroll with a long degraded message');
        assert_equal(true, cdp_evaluate($page, "(function () { var c = document.querySelector('#ps-sessioneer'); var b = c.querySelector('.ps-degraded'); return b.getBoundingClientRect().right <= c.getBoundingClientRect().right; }())"), 'the message wraps inside its card');
        assert_equal('–', cdp_evaluate($page, "document.querySelector('#ps-sessioneer .ps-count-done dd').textContent"), 'an unreadable count is a dash');
        $shot('project-status-390-degraded');

        echo "A stale cache polls until fresh\n";
        $scenario(ps_page_degraded(), ['sessioneer' => ps_timeline()]);
        assert_true(cdp_navigate($page, $base . '/project-status'), 'a stale page loads');
        assert_true(cdp_evaluate($page, "document.body.textContent.indexOf('refreshing') !== -1") === true, 'it says it is refreshing');
        @unlink($log);
        $fresh = ps_page_populated();
        $scenario($fresh, ['sessioneer' => ps_timeline()]);
        assert_true(psb_wait($page, "document.body.textContent.indexOf('refreshing') === -1", 12.0), 'the page fetches again by itself and drops the note');
        assert_true(psb_count($log, 'project_status') >= 1, '... through the host agent');
        assert_equal(false, cdp_evaluate($page, "document.querySelector('#ps-sessioneer').classList.contains('is-degraded')"), '... and shows the fresh data');

        echo "Failed page\n";
        $scenario(['ok' => false, 'message' => 'Dibs is down']);
        assert_true(cdp_click($page, '#ps-refresh'), 'Refresh is clicked while the host fails');
        assert_true(psb_wait($page, "!!document.querySelector('[data-ps-failed]')"), 'the failure banner replaces the cards');
        assert_equal(0, cdp_evaluate($page, "document.querySelectorAll('.ps-card').length"), 'no card is left showing old counts');

        echo "Embedded in the wide layout's pane\n";
        $scenario(ps_page_populated(), ['sessioneer' => ps_timeline()]);
        assert_true(cdp_set_viewport($page, 1400, 900, 1.0, false), 'wide viewport');
        assert_true(cdp_navigate($page, $base . '/project-status?embed=1'), 'the embed variant loads');
        assert_equal('none', cdp_evaluate($page, "getComputedStyle(document.querySelector('.ps-back')).display"), 'the embed hides the back link');
        assert_equal(true, cdp_evaluate($page, PSB_NO_OVERFLOW), 'the embed has no horizontal scroll');
        assert_true(cdp_navigate($page, $base . '/'), 'the dashboard loads');
        cdp_evaluate($page, "(function () { var f = document.getElementById('ui-detail-frame'); f.hidden = false; f.setAttribute('src', '/project-status?embed=1'); }())");
        assert_true(psb_wait($page, "(function () { var d = document.getElementById('ui-detail-frame').contentDocument; return !!(d && d.readyState === 'complete' && d.querySelector('.ps-card')); }())"), 'the page loads inside the pane, scripts included');
        cdp_evaluate($page, "document.getElementById('ui-detail-frame').contentDocument.querySelector('a[href^=\"/session?session=claude-headless-live\"]').click()");
        assert_true(psb_wait($page, "location.search === '?session=claude-headless-live'"), 'a session link in the pane opens through the shell');
        assert_equal([], cdp_drain_console_errors($page), 'no script errors');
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

    foreach (glob($scratch . '/*') ?: [] as $file) {
        unlink($file);
    }

    rmdir($scratch);
}

test_exit();
