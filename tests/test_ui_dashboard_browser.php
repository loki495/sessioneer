<?php
declare(strict_types=1);

/**
 * Dashboard interactions in Chrome against canned_agent only: boot, new-session
 * folder loading and submission, handled refusal/retry, and saved settings.
 * Legacy v2-* preference keys are part of the compatibility contract.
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

$scratch = sys_get_temp_dir() . '/sessioneer-test-dashboard-' . getmypid();
mkdir($scratch, 0700);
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
    assert_true(is_resource($server), 'dashboard: isolated PHP server starts');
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
        assert_true($page !== null, 'dashboard: Chrome opens a test page');
    }

    if ($page !== null) {
        assert_true(cdp_set_viewport($page, 390, 844, 1.0, true), 'dashboard: phone viewport set');
        assert_true(cdp_navigate($page, $base . '/'), 'dashboard: page loads');
        assert_equal('Personal', cdp_evaluate($page, "document.querySelector('[data-session] .ui-chip-profile:not(.ui-chip-work)').textContent"), 'dashboard: the default Claude profile is labelled');
        assert_equal('Work', cdp_evaluate($page, "document.querySelector('.ui-chip-work').textContent"), 'dashboard: Work is labelled');
        assert_equal(['rgb(219, 234, 254)', 'rgb(30, 58, 138)'], cdp_evaluate($page, <<<'JS'
        (function () {
            var root = document.documentElement, oldTheme = root.dataset.theme;
            var pill = document.querySelector('.ui-chip-work');
            root.dataset.theme = 'light'; var light = getComputedStyle(pill).backgroundColor;
            root.dataset.theme = 'dark'; var dark = getComputedStyle(pill).backgroundColor;
            root.dataset.theme = oldTheme;
            return [light, dark];
        }())
        JS), 'dashboard: Work has a distinct background in both themes');

        // --- agent and profile filters, shared with the session popup ---
        assert_equal(['', 'claude'], cdp_evaluate($page, "Array.prototype.map.call(document.getElementById('ui-agent-filter').options, function (o) { return o.value; })"), 'dashboard filters: agent options come from the cards');
        assert_equal(['', 'personal', 'work'], cdp_evaluate($page, "Array.prototype.map.call(document.getElementById('ui-profile-filter').options, function (o) { return o.value; })"), 'dashboard filters: profile options come from the cards');
        uidb_change($page, 'ui-profile-filter', 'work');
        assert_equal(1, cdp_evaluate($page, "document.querySelectorAll('#ui-sessions .ui-card:not([hidden])').length"), 'dashboard filters: the Work profile leaves one card');
        assert_equal('work', cdp_evaluate($page, "window.localStorage.getItem('sessioneer-sessions-profile-filter')"), 'dashboard filters: the choice is saved under the session popup key');

        cdp_click($page, '[data-tab="archived"]');
        assert_true(uidb_wait($page, "document.querySelectorAll('[data-archived-row]').length === 1"), 'archived filters: the archived list loads');
        assert_contains('99999999-8888-4777-a666-555555555555', (string)cdp_evaluate($page, "document.querySelector('[data-archived-row] .ui-sess-name').textContent"), 'archived filters: the row shows the full conversation id an agent uses');
        assert_equal(['', 'work'], cdp_evaluate($page, "Array.prototype.map.call(document.getElementById('ui-archived-profile-filter').options, function (o) { return o.value; })"), 'archived filters: profile options come from the archived rows');
        assert_equal('work', cdp_evaluate($page, "document.getElementById('ui-archived-profile-filter').value"), 'archived filters: the shared profile choice is selected');
        assert_equal(1, cdp_evaluate($page, "document.querySelectorAll('[data-archived-row]:not([hidden])').length"), 'archived filters: the Work row stays visible');
        uidb_change($page, 'ui-archived-agent-filter', 'claude');
        assert_equal(1, cdp_evaluate($page, "document.querySelectorAll('[data-archived-row]:not([hidden])').length"), 'archived filters: the archived agent filter keeps its own row');
        assert_equal('claude', cdp_evaluate($page, "document.getElementById('ui-agent-filter').value"), 'dashboard filters: the archived choice reaches the dashboard select');
        uidb_change($page, 'ui-archived-agent-filter', '');
        cdp_click($page, '[data-tab="sessions"]');
        uidb_change($page, 'ui-profile-filter', 'personal');
        assert_equal(1, cdp_evaluate($page, "document.querySelectorAll('#ui-sessions .ui-card:not([hidden])').length"), 'dashboard filters: the Personal profile leaves one card');
        assert_equal('personal', cdp_evaluate($page, "document.getElementById('ui-archived-profile-filter').value"), 'archived filters: the dashboard choice reaches the archived select');
        assert_true(uidb_wait($page, "document.querySelectorAll('[data-archived-row]').length === 0"), 'archived filters: a profile with no archived row hides them all');
        uidb_change($page, 'ui-profile-filter', '');
        assert_equal(2, cdp_evaluate($page, "document.querySelectorAll('#ui-sessions .ui-card:not([hidden])').length"), 'dashboard filters: clearing the profile shows every card again');
        assert_equal('', cdp_evaluate($page, "window.localStorage.getItem('sessioneer-sessions-profile-filter')"), 'dashboard filters: clearing the choice persists');

        // --- health is lazy: nothing fetched for it until the Status tab opens ---
        assert_equal(false, cdp_evaluate($page, "performance.getEntriesByType('resource').some(function (r) { return r.name.indexOf('/status.php') !== -1; })"), 'status: first paint does not wait for the health checks');
        cdp_click($page, '[data-tab="status"]');
        assert_true(uidb_wait($page, "document.getElementById('ui-health-chip').textContent === 'all OK' || document.getElementById('ui-health-chip').textContent === 'needs attention'"), 'status: the health checks load when the tab opens');
        assert_true(uidb_wait($page, "document.querySelectorAll('#ui-health-body .ui-checks li').length > 0"), 'status: the fold lists every check');
        cdp_click($page, '[data-tab="sessions"]');

        assert_equal([], cdp_drain_console_errors($page), 'dashboard: boot has no uncaught exception or console error');
        assert_true(cdp_click($page, '#ui-new'), 'new session: user clicks the New button');
        $opened = uidb_wait($page, "document.getElementById('ui-new-dialog').open");
        assert_true($opened, 'new session: click opens the creation dialog');
        assert_true(uidb_wait($page, "document.getElementById('ui-browser-path').textContent === '/home/user/www' && !document.getElementById('ui-new-submit').disabled"), 'new session: folders load and Start session here becomes usable');
        assert_equal(3, cdp_evaluate($page, "document.querySelectorAll('#ui-browser-list button').length"), 'new session: parent and both canned project folders are available');

        if ($opened) {
            // Dictating the first message: review it, then it lands in the form; Start session still creates.
            cdp_evaluate($page, <<<'JS'
            (function () {
                window.__recs = []; window.__spoken = [];
                function FakeRec() { window.__recs.push(this); }
                FakeRec.prototype.start = function () {};
                FakeRec.prototype.stop = function () { var me = this; setTimeout(function () { if (me.onend) { me.onend(); } }, 0); };
                FakeRec.prototype.abort = function () {};
                window.webkitSpeechRecognition = FakeRec; window.SpeechRecognition = FakeRec;
                window.SpeechSynthesisUtterance = function (t) { this.text = t; };
                Object.defineProperty(window, 'speechSynthesis', { configurable: true, value: { speak: function (u) { window.__spoken.push(u.text); }, cancel: function () {} } });
                UiVoice.refresh();
                return true;
            }());
            JS);
            assert_equal(false, cdp_evaluate($page, "document.getElementById('ui-new-mic').hidden"), 'voice: the dictate button shows in the new session form');
            cdp_evaluate($page, "document.getElementById('ui-new-mic').click()");
            assert_equal(true, cdp_evaluate($page, "document.getElementById('ui-voice').open"), 'voice: the review panel opens above the form');
            cdp_evaluate($page, "window.__recs[0].onresult({ results: [[{ transcript: 'refactor the parser' }], [{ transcript: 'and add tests' }]] })");
            cdp_evaluate($page, "document.querySelector('#ui-voice [data-voice=\"stop\"]').click()");
            assert_true(uidb_wait($page, "document.querySelector('#ui-voice [data-voice=\"send\"]').textContent === 'Use this text'"), 'voice: the review step offers to use the text');
            assert_equal('', cdp_evaluate($page, "document.getElementById('ui-new-prompt').value"), 'voice: the form is untouched until the text is confirmed');
            cdp_evaluate($page, "document.querySelector('#ui-voice [data-voice=\"send\"]').click()");
            assert_equal('refactor the parser and add tests', cdp_evaluate($page, "document.getElementById('ui-new-prompt').value"), 'voice: the confirmed text becomes the first message');
            assert_equal(true, cdp_evaluate($page, "document.getElementById('ui-new-dialog').open"), 'voice: the new session form stays open for Start');
        }

        if ($opened) {
            // Refuse once at the HTTP boundary, then let the real fixture endpoint handle retry.
            cdp_evaluate($page, <<<'JS'
            window.__dashboardFetch = window.fetch;
            window.__dashboardPosts = [];
            window.__dashboardRefuse = true;
            window.fetch = function (url, options) {
              if (String(url) === '/action' && options && options.body) {
                window.__dashboardPosts.push(options.body);
                sessionStorage.setItem('dashboard-test-post', options.body);
                if (window.__dashboardRefuse) {
                  window.__dashboardRefuse = false;
                  return Promise.resolve(new Response(JSON.stringify({ ok: false, message: 'Fixture creation refused' }), { status: 200 }));
                }
              }
              return window.__dashboardFetch(url, options);
            };
            document.getElementById('ui-new-prompt').value = 'Fixture first message';
            JS);
            assert_true(cdp_click($page, '#ui-new-submit'), 'new session: user submits the loaded form');
            assert_true(uidb_wait($page, "!document.getElementById('ui-toast').hidden && document.getElementById('ui-toast').textContent === 'Fixture creation refused'"), 'new session: handled creation failure displays the reason');
            assert_equal(true, cdp_evaluate($page, "document.getElementById('ui-new-dialog').open && !document.getElementById('ui-new-submit').disabled"), 'new session: refusal keeps the dialog open and allows retry');
            assert_equal(1, cdp_evaluate($page, 'window.__dashboardPosts.length'), 'new session: one click sends one creation request');
            assert_equal([], cdp_drain_console_errors($page), 'new session: opening and handled refusal raise no console errors');
            assert_true(cdp_click($page, '#ui-new-submit'), 'new session: user retries');
            assert_true(uidb_wait($page, "location.pathname === '/session' && new URLSearchParams(location.search).get('session') === 'cc-fake-headless'"), 'new session: successful fixture retry follows the session redirect');
            $posted = (string)cdp_evaluate($page, "sessionStorage.getItem('dashboard-test-post')");
            parse_str($posted, $fields);
            assert_equal('new', $fields['action'] ?? null, 'new session: submits the new action');
            assert_equal('claude', $fields['agent'] ?? null, 'new session: submits the selected agent');
            assert_equal('/home/user/www', $fields['workdir'] ?? null, 'new session: submits the browsed directory');
            assert_equal('Fixture first message', $fields['prompt'] ?? null, 'new session: submits the first message');
            assert_true(is_string($fields['csrf_token'] ?? null) && $fields['csrf_token'] !== '', 'new session: includes the CSRF token');
            assert_true(cdp_navigate($page, $base . '/'), 'settings: return to dashboard');
        }

        // A session page's "Take over in new session" link opens the form prefilled and editable.
        cdp_evaluate($page, "sessionStorage.setItem('ui-new-prefill', JSON.stringify({ agent: 'claude', workdir: '/home/user/www', prompt: '/takeover claude abc-123' }))");
        assert_true(cdp_navigate($page, $base . '/'), 'prefill: dashboard loads after a session page left a prefill');
        assert_true(uidb_wait($page, "document.getElementById('ui-new-dialog').open"), 'prefill: the New Session dialog opens by itself');
        assert_true(uidb_wait($page, "document.getElementById('ui-browser-path').textContent === '/home/user/www' && !document.getElementById('ui-new-submit').disabled"), 'prefill: the working directory is the one named in the link');
        assert_equal('/takeover claude abc-123', cdp_evaluate($page, "document.getElementById('ui-new-prompt').value"), 'prefill: the first message carries the takeover command');
        assert_equal('claude', cdp_evaluate($page, "document.getElementById('ui-new-agent').value"), 'prefill: the agent is selected');
        assert_equal(null, cdp_evaluate($page, "sessionStorage.getItem('ui-new-prefill')"), 'prefill: the handoff is consumed once');
        assert_true(cdp_navigate($page, $base . '/?' . http_build_query(['new' => '1', 'prompt' => 'injected'])), 'prefill: a crafted link loads');
        assert_equal('', cdp_evaluate($page, "document.getElementById('ui-new-prompt').value"), 'prefill: URL parameters never prefill the form');
        assert_equal(false, cdp_evaluate($page, "document.getElementById('ui-new-dialog').open"), 'prefill: and never open it');
        assert_equal([], cdp_drain_console_errors($page), 'prefill: no console errors');

        cdp_evaluate($page, "Array.prototype.forEach.call(document.querySelectorAll('dialog[open]'), function (d) { d.close(); });");
        assert_true(cdp_click($page, '#ui-open-settings'), 'settings: user clicks Settings');
        assert_equal(true, cdp_evaluate($page, "document.getElementById('ui-settings-dialog').open"), 'settings: click opens the settings dialog');
        uidb_change($page, 'ui-theme', 'dark');
        uidb_change($page, 'ui-poll', '10000');
        uidb_change($page, 'ui-show-workers', true);
        uidb_change($page, 'ui-hide-idle', true);
        assert_equal('dark', cdp_evaluate($page, "document.documentElement.getAttribute('data-theme')"), 'settings: theme changes immediately');
        assert_equal(['dark', '10000', '1', '1'], cdp_evaluate($page, "['v2-theme', 'v2-poll', 'v2-show-workers', 'v2-hide-idle'].map(function (k) { return localStorage.getItem(k); })"), 'settings: controls save using compatible v2 preference keys');
        assert_true(cdp_navigate($page, $base . '/'), 'settings: reload succeeds');
        assert_equal(['theme' => 'dark', 'poll' => '10000', 'workers' => true, 'idle' => true], uidb_preferences($page), 'settings: all changed preferences survive reload');

        cdp_evaluate($page, "localStorage.setItem('v2-theme', 'light'); localStorage.setItem('v2-poll', '15000'); localStorage.setItem('v2-show-workers', '0'); localStorage.setItem('v2-hide-idle', '0');");
        assert_true(cdp_navigate($page, $base . '/'), 'legacy preferences: reload succeeds');
        assert_equal(['theme' => 'light', 'poll' => '15000', 'workers' => false, 'idle' => false], uidb_preferences($page), 'legacy preferences: existing v2 keys populate every settings control');
        assert_equal('light', cdp_evaluate($page, "document.documentElement.getAttribute('data-theme')"), 'legacy preferences: saved theme is applied');
        assert_true(cdp_click($page, '#ui-new'), 'legacy preferences: New button remains clickable after reload');
        assert_equal(true, cdp_evaluate($page, "document.getElementById('ui-new-dialog').open"), 'legacy preferences: New session still opens');
        assert_equal([], cdp_drain_console_errors($page), 'settings and reloads: no uncaught exception or console error');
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
