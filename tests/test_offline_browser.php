<?php
declare(strict_types=1);

/**
 * Offline reading against the canned fake agent, a real headless Chrome, and a real
 * outage: the PHP server is stopped mid-test, which is what the service worker has to
 * survive (a dead tunnel, Cloudflare Access timing out, the machine asleep).
 *
 * public/sw.js serves a read from its cache when the server cannot be reached, so a
 * Safari reload shows the last copy instead of an error page. This drives that end to
 * end: visit a session (which caches the page and its /history), stop the server,
 * reload, and assert the transcript still renders, the banner names the saved copy, a
 * POST is refused rather than answered from a cache, and a session never opened on the
 * device says so. Then the server comes back: the banner clears and reads go live.
 *
 * Skips (exit 0) when no Chrome is installed, like the other *_browser.php files.
 */

require __DIR__ . '/lib/assert.php';
require __DIR__ . '/lib/harness.php';
require __DIR__ . '/lib/free_port.php';
require __DIR__ . '/lib/cdp.php';

const OFFLINE_SESSION = 'cc-20260101-1200';
const OFFLINE_UNSEEN = 'cc-20260101-1300';

function offline_wait(array &$page, string $expression, float $timeout = 10.0): bool
{
    $deadline = microtime(true) + $timeout;

    do {
        if (cdp_evaluate($page, $expression) === true) {
            return true;
        }

        usleep(150000);
    } while (microtime(true) < $deadline);

    return cdp_evaluate($page, $expression) === true;
}

/** @return resource|null */
function offline_server(string $port, string $agentSocket)
{
    return proc_open(
        ['php', '-S', "127.0.0.1:{$port}", '-t', dirname(__DIR__) . '/public', dirname(__DIR__) . '/public/index.php'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        null,
        array_merge(getenv(), ['SESSIONEER_AGENT_SOCKET' => $agentSocket])
    );
}

function offline_wait_port(string $port, float $seconds = 5.0): bool
{
    $deadline = microtime(true) + $seconds;

    while (microtime(true) < $deadline) {
        if ($c = @fsockopen('127.0.0.1', (int)$port, $e, $s, 0.2)) {
            fclose($c);

            return true;
        }
        usleep(50000);
    }

    return false;
}

$agentSocket = sys_get_temp_dir() . '/sessioneer-test-offline-agent.sock';
$agentHarness = start_harness(['php', __DIR__ . '/fixtures/canned_agent.php'], $agentSocket);
$port = test_free_port();
$server = offline_server((string)$port, $agentSocket);
$base = "http://127.0.0.1:{$port}";
$browser = null;
$page = null;

try {
    assert_true(offline_wait_port((string)$port), 'offline: the test server is up');

    $chrome = cdp_find_chrome();
    if ($chrome === null) {
        echo "SKIP: no Chrome/Chromium on this host\n";
        exit(0);
    }

    $browser = cdp_launch($chrome);
    if ($browser === null) {
        echo "SKIP: could not launch Chrome\n";
        exit(0);
    }

    $page = cdp_open_page($browser, 'about:blank');
    assert_true($page !== null, 'offline: a page opened');

    $sessionUrl = "{$base}/session?session=" . OFFLINE_SESSION;
    assert_true(cdp_navigate($page, $sessionUrl), 'offline: the session page loads online');
    assert_true(offline_wait($page, "document.body.innerText.indexOf('Looking into it now') !== -1"), 'online: the transcript renders');
    assert_true(offline_wait($page, '!!navigator.serviceWorker'), 'offline: the page can register a service worker');

    // The first registration activates and claims open pages; if it has not, one online
    // reload makes the page controlled, which is the state a returning phone is in.
    if (!offline_wait($page, '!!navigator.serviceWorker.controller', 6.0)) {
        assert_true(cdp_navigate($page, $sessionUrl), 'offline: an online reload with the worker registered');
    }
    assert_true(offline_wait($page, '!!navigator.serviceWorker.controller', 8.0), 'offline: the service worker controls the page');

    // A load the worker controls is what fills the cache: the page HTML and its /history
    // read. The first visit happened before activation, so it cached nothing.
    assert_true(cdp_navigate($page, $sessionUrl), 'offline: one controlled online load fills the cache');
    assert_true(offline_wait($page, "document.body.innerText.indexOf('Looking into it now') !== -1"), 'offline: the controlled load renders the transcript');
    assert_true(offline_wait($page, "document.getElementById('sess-offline').hidden === true"), 'online: no offline banner');

    // The server goes away: this is the outage the reader has to survive.
    proc_terminate($server);
    proc_close($server);
    $server = null;
    usleep(200000);
    assert_true(!offline_wait_port((string)$port, 0.5), 'offline: the test server is stopped');

    assert_true(cdp_navigate($page, $sessionUrl), 'offline: a reload is answered');
    assert_true(offline_wait($page, "document.body.innerText.indexOf('Looking into it now') !== -1"), 'offline: the cached transcript still renders');
    assert_true(
        offline_wait($page, "document.getElementById('sess-offline').hidden === false && document.documentElement.getAttribute('data-offline') === '1'"),
        'offline: the banner shows and the page marks itself offline'
    );
    assert_contains('Offline', (string)cdp_evaluate($page, "document.getElementById('sess-offline-text').textContent"), 'offline: the banner says it is offline');
    assert_contains('saved', (string)cdp_evaluate($page, "document.getElementById('sess-offline-text').textContent"), 'offline: the banner names the saved copy');

    $post = cdp_evaluate($page, "(function () { var x = new XMLHttpRequest(); try { x.open('POST', '/session_send.php', false); x.send('x=1'); return 'answered ' + x.status; } catch (e) { return 'refused'; } }())");
    assert_equal('refused', $post, 'offline: a POST is refused, never answered from a cache');

    assert_true(cdp_navigate($page, "{$base}/session?session=" . OFFLINE_UNSEEN), 'offline: a session never opened still navigates');
    assert_contains('Not saved offline yet', (string)cdp_evaluate($page, 'document.body.innerText'), 'offline: it says the page was never saved');

    // The server comes back: a live load clears the banner.
    $server = offline_server((string)$port, $agentSocket);
    assert_true(offline_wait_port((string)$port), 'online again: the test server is back');
    assert_true(cdp_navigate($page, $sessionUrl), 'online again: the session page loads live');
    assert_true(offline_wait($page, "document.getElementById('sess-offline').hidden === true", 12.0), 'online again: the banner clears');
    assert_true(offline_wait($page, "document.body.innerText.indexOf('Looking into it now') !== -1"), 'online again: the transcript renders from the server');

    assert_equal([], cdp_drain_console_errors($page), 'offline: no uncaught exception or console error');
} finally {
    if ($page !== null) { cdp_close_page($page); }
    if ($browser !== null) { cdp_shutdown($browser); }
    if ($server !== null) { proc_terminate($server); proc_close($server); }
    stop_harness($agentHarness, $agentSocket);
}
