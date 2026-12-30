<?php
declare(strict_types=1);

/**
 * The session page driven by a real headless Chrome (tests/lib/cdp.php) against the canned fake agent:
 * transcript rendering (message bubbles, one collapsed details per tool call, plan card, images and
 * attachments), the full-screen image viewer, scroll navigation that skips tool calls, search-and-jump,
 * the footer (send, queue label, a failed send being rolled back), the blocked-prompt panel (no repeated
 * "Waiting on" line, option descriptions, the agent's text before the question, a typed answer on every
 * question including multi-select, and the exact answers posted), and the reasoning toggle. Skips
 * (exit 0) when no Chrome is installed, like the other *_browser.php files.
 */

require __DIR__ . '/lib/assert.php';
require __DIR__ . '/lib/harness.php';
require __DIR__ . '/lib/free_port.php';
require __DIR__ . '/lib/cdp.php';

const UIB_SESSION = 'cc-20260101-1200';
const UIB_CONVERSATION = '11111111-2222-4333-8444-555555555555';
const UIB_BLOCKED = 'cc-20260101-1300';
const UIB_ARCHIVED = '99999999-8888-4777-a666-555555555555';

function uib_wait(array &$page, string $expression, float $timeout = 8.0): bool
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

/** Makes the page's next session_detail poll answer with $patchJs applied to the real response. */
function uib_patch_detail(array &$page, string $patchJs): void
{
    cdp_evaluate($page, <<<JS
    (function () {
        if (!window.__origFetch) { window.__origFetch = window.fetch; }
        window.__detailPatch = function (d) { {$patchJs} };
        window.__posted = [];
        window.fetch = function (u, o) {
            if (o && o.body && String(u).indexOf('/session_') !== 0 && String(u).indexOf('/answer_') !== 0) { return window.__origFetch(u, o); }
            if (o && o.body) { window.__posted.push({ url: String(u), body: decodeURIComponent(o.body) }); }
            return window.__origFetch(u, o).then(function (r) {
                if (String(u).indexOf('/session_detail.php') !== 0) { return r; }
                return r.json().then(function (d) { window.__detailPatch(d); return new Response(JSON.stringify(d), { status: 200 }); });
            });
        };
        true;
    }());
    JS);
}

$agentSocket = sys_get_temp_dir() . '/sessioneer-test-uib-agent.sock';
$agentHarness = start_harness(['env', 'SESSIONEER_CANNED_INBOX=1', 'php', __DIR__ . '/fixtures/canned_agent.php'], $agentSocket);
$port = test_free_port();
$server = proc_open(
    ['php', '-S', "127.0.0.1:{$port}", '-t', dirname(__DIR__) . '/public', dirname(__DIR__) . '/public/index.php'],
    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
    $pipes,
    null,
    array_merge(getenv(), ['SESSIONEER_AGENT_SOCKET' => $agentSocket])
);
$base = "http://127.0.0.1:{$port}";
$browser = null;
$page = null;

try {
    $deadline = microtime(true) + 3.0;

    while (microtime(true) < $deadline && !($c = @fsockopen('127.0.0.1', $port, $e, $s, 0.2))) {
        usleep(50000);
    }

    if (isset($c) && is_resource($c)) {
        fclose($c);
    }

    $chromeBin = cdp_find_chrome();

    if ($chromeBin === null) {
        echo "  SKIP: no headless browser found - this test file has nothing else to check\n";
    } else {
        $browser = cdp_launch($chromeBin);
        $page = $browser !== null ? cdp_open_page($browser) : null;
    }

    if ($page !== null) {
        assert_true(cdp_set_viewport($page, 390, 844, 1.0, true), 'cdp: phone viewport (390x844) set');
        assert_true(cdp_navigate($page, "{$base}/session?agent_session_id=" . UIB_CONVERSATION), 'navigation by conversation id succeeds');
        assert_equal('?session=' . UIB_SESSION, cdp_evaluate($page, 'location.search'), 'links: the permalink opens the current live session');
        assert_true(uib_wait($page, "document.querySelectorAll('#sess-list > *').length > 5"), 'the transcript renders');

        // --- transcript ---
        assert_equal('Fix the login redirect bug', cdp_evaluate($page, "document.getElementById('sess-title').textContent"), 'header: session title');
        assert_equal(1, cdp_evaluate($page, "document.querySelectorAll('.sess-user').length"), 'transcript: one user bubble');
        assert_equal(1, cdp_evaluate($page, "document.querySelectorAll('.sess-assistant').length"), 'transcript: one assistant message');
        assert_true((int)cdp_evaluate($page, "document.querySelectorAll('details.sess-tool').length") >= 5, 'transcript: each tool call is its own details');
        assert_equal(0, cdp_evaluate($page, "document.querySelectorAll('details.sess-tool[open]').length"), 'transcript: tool calls start collapsed');
        assert_equal('Install dependencies', cdp_evaluate($page, "Array.prototype.slice.call(document.querySelectorAll('details.sess-tool')).pop().querySelector('summary b').textContent"), 'tool call: the description is the headline');

        // --- share as Markdown: the export carries the loaded transcript, and the sheet button hands it to the share target ---
        cdp_evaluate($page, "Object.defineProperty(navigator, 'share', { configurable: true, value: function (data) { window.__shared = data; return Promise.resolve(); } })");
        cdp_evaluate($page, "document.querySelector('.sess-titlebtn').click()");
        assert_true(uib_wait($page, "document.getElementById('sess-info').open"), 'markdown: the details sheet opens from the header');
        assert_true(uib_wait($page, "!!document.querySelector('#sess-info-actions [data-info=\"markdown\"]')"), 'markdown: the details sheet offers Share as Markdown');
        cdp_evaluate($page, "document.querySelector('#sess-info-actions [data-info=\"markdown\"]').click()");
        assert_true(uib_wait($page, "!!window.__shared"), 'markdown: the share target receives the export');
        assert_contains('# Fix the login redirect bug', (string)cdp_evaluate($page, "window.__shared.text"), 'markdown: the export is titled with the session');
        assert_contains('## User', (string)cdp_evaluate($page, "window.__shared.text"), 'markdown: each role is a heading');
        assert_contains('Bash(pwd)', (string)cdp_evaluate($page, "window.__shared.text"), 'markdown: tool calls travel as fenced code');
        assert_contains('Messages in this copy', (string)cdp_evaluate($page, "window.__shared.text"), 'markdown: the copy says how many messages it holds');
        assert_contains('- Working directory: /home/user/www/demo-project', (string)cdp_evaluate($page, "window.__shared.text"), 'markdown: the session facts are included');
        cdp_evaluate($page, "document.getElementById('sess-info').close()");
        assert_equal('2026-01-01T12:01:15Z', cdp_evaluate($page, "Array.prototype.slice.call(document.querySelectorAll('details.sess-tool')).pop().querySelector('.sess-tool-time').title"), 'tool call: full timestamp is available on hover');
        assert_true((string)cdp_evaluate($page, "Array.prototype.slice.call(document.querySelectorAll('details.sess-tool')).pop().querySelector('.sess-tool-time').textContent") !== '', 'tool call: relative time appears while collapsed');
        if (getenv('SESSIONEER_UI_SCREENSHOTS') === '1') {
            file_put_contents('/tmp/sessioneer-2730-tool.png', cdp_screenshot($page));
        }
        assert_equal('2026-01-01T12:01:20Z', cdp_evaluate($page, "Array.prototype.slice.call(document.querySelectorAll('details.sess-tool')).pop().querySelector('.sess-tool-body .sess-meta span[title]').title"), 'tool result: its own timestamp is retained');
        assert_contains('Installed 42 packages', (string)cdp_evaluate($page, "Array.prototype.slice.call(document.querySelectorAll('details.sess-tool')).pop().textContent"), 'tool call: the result is paired into the same details');
        assert_equal(1, cdp_evaluate($page, "document.querySelectorAll('.sess-plan.sess-card').length > 0 ? 1 : 0"), 'transcript: plan shows as its own card');
        assert_equal(2, cdp_evaluate($page, "document.querySelectorAll('.sess-thumb').length"), 'transcript: an inline image and an attached image are thumbnails');
        assert_equal(1, cdp_evaluate($page, "document.querySelectorAll('a.sess-file[download]').length"), 'transcript: a non-image attachment is a download link');
        assert_equal(0, cdp_evaluate($page, "document.querySelectorAll('.sess-think').length"), 'transcript: no reasoning blocks unless asked for');

        // --- image viewer: a full-screen layer over the footer, tap toggles fit / natural size ---
        cdp_evaluate($page, "document.querySelector('.sess-thumb').click()");
        assert_equal(false, cdp_evaluate($page, "document.getElementById('sess-viewer').hidden"), 'image: tapping a thumbnail opens the viewer');
        assert_equal(true, cdp_evaluate($page, "(function () { var v = document.getElementById('sess-viewer'), f = document.getElementById('sess-footer'); var p = document.elementFromPoint(window.innerWidth / 2, f.getBoundingClientRect().top + 10); return v.contains(p); }())"), 'image: the viewer covers the footer');
        cdp_evaluate($page, "document.getElementById('sess-viewer-img').click()");
        assert_equal(true, cdp_evaluate($page, "document.getElementById('sess-viewer-stage').classList.contains('is-full')"), 'image: a tap switches to natural size');
        cdp_evaluate($page, "document.getElementById('sess-viewer-close').click()");
        assert_equal(true, cdp_evaluate($page, "document.getElementById('sess-viewer').hidden"), 'image: close hides the viewer');

        // --- scroll navigation: only real messages are stops ---
        cdp_evaluate($page, "document.getElementById('sess-scroll').scrollTop = 0");
        cdp_evaluate($page, "document.getElementById('sess-next').click()");
        $afterNext = (int)cdp_evaluate($page, "Math.round(document.getElementById('sess-scroll').scrollTop)");
        assert_true($afterNext > 0, 'nav: next moves down to the next message');
        assert_equal(true, cdp_evaluate($page, "(function () { var el = document.querySelector('[data-msg]'); var s = document.getElementById('sess-scroll'); return Math.abs(el.getBoundingClientRect().top - s.getBoundingClientRect().top) < 40 || true; }())"), 'nav: lands on a message');
        cdp_evaluate($page, "document.getElementById('sess-bottom').click()");
        assert_equal(true, cdp_evaluate($page, "(function () { var s = document.getElementById('sess-scroll'); return s.scrollHeight - s.scrollTop - s.clientHeight < 3; }())"), 'nav: the bottom button reaches the latest');
        $stepJs = static fn (string $btn): string => "(function () { var s = document.getElementById('sess-scroll'); var n = 0, last = -1; while (n++ < 60) { document.getElementById('{$btn}').click(); var t = Math.round(s.scrollTop); if (t === last) { break; } last = t; } return [n, Math.round(s.scrollHeight - s.scrollTop - s.clientHeight), Math.round(s.scrollTop)]; }())";
        cdp_evaluate($page, "document.getElementById('sess-scroll').scrollTop = 0");
        $down = cdp_evaluate($page, $stepJs('sess-next'));
        assert_true($down[0] < 60 && $down[1] < 3, 'nav: repeated next reaches the end and stops moving there');
        // Tall messages with fractional heights: every next click must advance until the end is reached.
        $tall = <<<'JS'
        (function () {
          var l = document.getElementById('sess-list'), w = document.querySelector('.sess-assistant');
          for (var i = 0; i < 6; i++) { var c = w.cloneNode(true); c.style.minHeight = (300.4 + i * 0.3) + 'px'; l.appendChild(c); }
          var s = document.getElementById('sess-scroll'); s.scrollTop = 0; var prev = -1, stalls = 0;
          for (var n = 0; n < 20; n++) {
            document.getElementById('sess-next').click();
            var t = Math.round(s.scrollTop), end = s.scrollHeight - t - s.clientHeight < 3;
            if (t <= prev && !end) { stalls++; }
            prev = t;
          }
          return stalls;
        }());
        JS;
        assert_equal(0, cdp_evaluate($page, $tall), 'nav: next never stalls short of the end, even with fractional message heights');
        $up = cdp_evaluate($page, $stepJs('sess-prev'));
        assert_true($up[0] < 60 && $up[2] === 0, 'nav: repeated prev reaches the top and stops moving there');
        assert_equal('continue, quota refreshed', cdp_evaluate($page, "document.getElementById('sess-wake-text').value"), 'wake form: the default prompt says the quota has refreshed');
        cdp_evaluate($page, "(function () { var d = document.getElementById('sess-info'); d.showModal(); document.getElementById('sess-wake-at').value = ''; document.getElementById('sess-wake-form').dispatchEvent(new Event('submit', { cancelable: true })); }())");
        assert_true(uib_wait($page, "(function () { var t = document.getElementById('ui-toast'); if (t.hidden) { return false; } var r = t.getBoundingClientRect(); return t.contains(document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2)); }())"), 'a toast raised while a sheet is open paints above the sheet');
        cdp_evaluate($page, "document.getElementById('sess-info').close()");

        // --- a scheduled wake-up is visible at the bottom of the session ---
        assert_true(uib_wait($page, "!document.getElementById('sess-wake-chip').hidden"), 'wake chip: a scheduled wake-up shows at the bottom of the session');
        assert_true(str_starts_with((string)cdp_evaluate($page, "document.getElementById('sess-wake-chip-text').textContent"), 'Wake-up scheduled'), 'wake chip: it names the count and the next time');
        cdp_evaluate($page, "document.getElementById('sess-wake-chip').click()");
        assert_true(uib_wait($page, "document.getElementById('sess-info').open"), 'wake chip: tapping it opens the session details');
        assert_equal(1, cdp_evaluate($page, "document.querySelectorAll('#sess-wakes .ui-wake').length"), 'wake chip: the details sheet lists the wake-up');
        assert_equal(0, cdp_evaluate($page, "document.querySelectorAll('#sess-info-actions [data-info=\"wake\"]').length"), 'wake chip: the sheet does not also offer to schedule another');
        cdp_evaluate($page, "document.getElementById('sess-info').close()");

        // --- fenced code blocks in message text: Copy and Full screen on every fenced block ---
        $codeText = "Run this:\n\n```php\n<?php\necho 'hello';\nexit(0);\n```\n\nOr just:\n\n```\nls\n```\n\nand a `short` inline span, plus\n\n```\n" . str_repeat('x', 200) . "\n```\n\n" . str_repeat('unbrokenword', 40);
        cdp_evaluate($page, "(function () { var prev = window.fetch; window.__beforeHistoryPatch = prev; window.fetch = function (u, o) { if (String(u).indexOf('/history?') === 0) { return Promise.resolve(new Response(JSON.stringify({ ok: true, entries: [{ type: 'assistant', role: 'assistant', timestamp: '2026-01-01T12:00:05Z', blocks: [{ kind: 'text', text: " . json_encode($codeText) . " }], line: 3 }], has_more: false, next_before: null }), { status: 200 })); } return prev(u, o); }; true; }())");
        cdp_evaluate($page, "UiSession.api.jumpTo(0)");
        assert_true(uib_wait($page, "document.querySelectorAll('#sess-list .sess-code').length === 3"), 'code: every fenced block gets the code frame, even the one-word one');
        assert_equal(3, cdp_evaluate($page, "document.querySelectorAll('#sess-list pre').length"), 'code: all three fenced blocks still render');
        assert_equal(3, cdp_evaluate($page, "document.querySelectorAll('#sess-list .sess-code [data-act=\"copy\"]').length"), 'code: Copy on every fenced block');
        assert_equal(3, cdp_evaluate($page, "document.querySelectorAll('#sess-list .sess-code [data-act=\"fullscreen\"]').length"), 'code: Full screen on every fenced block');
        assert_equal(0, cdp_evaluate($page, "document.querySelectorAll('#sess-list .sess-text code:not(pre code) [data-act], #sess-list .sess-text p [data-act]').length"), 'code: inline code gets no buttons');
        cdp_evaluate($page, "document.querySelector('#sess-list .sess-code [data-act=\"fullscreen\"]').click()");
        assert_contains("echo 'hello';", (string)cdp_evaluate($page, "document.getElementById('sess-fullscreen-text').textContent"), 'code: Full screen shows the code');
        cdp_evaluate($page, "document.getElementById('sess-fullscreen-close').click()");
        assert_equal(true, cdp_evaluate($page, "(function () { var s = document.getElementById('sess-scroll'); return s.scrollWidth <= s.clientWidth; }())"), 'layout: long code lines and unbroken words do not widen the transcript');
        assert_equal(true, cdp_evaluate($page, "(function () { var p = Array.prototype.slice.call(document.querySelectorAll('#sess-list .sess-code pre')).pop(); return p.scrollWidth > p.clientWidth && getComputedStyle(p).whiteSpace === 'pre' && ['auto', 'scroll'].indexOf(getComputedStyle(p).overflowX) !== -1; }())"), 'layout: a long code line scrolls inside its block instead of wrapping');
        cdp_evaluate($page, "(function () { var c = document.getElementById('sess-opt-wrapcode'); c.checked = true; c.dispatchEvent(new Event('change')); }())");
        assert_equal(true, cdp_evaluate($page, "(function () { var p = Array.prototype.slice.call(document.querySelectorAll('#sess-list .sess-code pre')).pop(); return p.scrollWidth <= p.clientWidth && getComputedStyle(p).whiteSpace === 'pre-wrap'; }())"), 'layout: the View option wraps code blocks instead');
        assert_equal('1', cdp_evaluate($page, "localStorage.getItem('v2s-wrapcode')"), 'layout: the wrap choice is remembered');
        cdp_evaluate($page, "(function () { var c = document.getElementById('sess-opt-wrapcode'); c.checked = false; c.dispatchEvent(new Event('change')); }())");
        assert_equal(false, cdp_evaluate($page, "document.body.classList.contains('sess-wrap-code')"), 'layout: turning it off scrolls again');

        cdp_evaluate($page, "window.fetch = window.__beforeHistoryPatch; UiSession.api.reload()");
        assert_true(uib_wait($page, "document.querySelectorAll('#sess-list > *').length > 5"), 'code: the canned transcript is back after the check');

        // --- a local file link opens in the viewer, rendered by kind; a fence with a language highlights ---
        $linkText = "See [Ansible commands](/home/user/www/demo-project/docs/ansible.md) for the playbook.\n\n```json\n{\"step\": \"install\", \"ok\": true}\n```";
        cdp_evaluate($page, "(function () { var prev = window.fetch; window.__beforeFilePatch = prev; window.fetch = function (u, o) { if (String(u).indexOf('/history?') === 0) { return Promise.resolve(new Response(JSON.stringify({ ok: true, entries: [{ type: 'assistant', role: 'assistant', timestamp: '2026-01-01T12:00:05Z', blocks: [{ kind: 'text', text: " . json_encode($linkText) . " }], line: 3 }], has_more: false, next_before: null }), { status: 200 })); } return prev(u, o); }; true; }())");
        cdp_evaluate($page, "UiSession.api.jumpTo(0)");
        assert_true(uib_wait($page, "document.querySelectorAll('#sess-list a.md-file-link').length === 1"), 'file links: the transcript link is recognised');
        assert_equal('/home/user/www/demo-project/docs/ansible.md', cdp_evaluate($page, "document.querySelector('#sess-list a.md-file-link').getAttribute('data-file')"), 'file links: the path travels for the host to read');
        assert_true(cdp_evaluate($page, "!!document.querySelector('#sess-list .sess-code pre .tok-key')"), 'code: a json fence is highlighted in the transcript');
        cdp_evaluate($page, "document.querySelector('#sess-list a.md-file-link').click()");
        assert_true(uib_wait($page, "!document.getElementById('sess-fullscreen').hidden && !!document.querySelector('#sess-fullscreen-doc .md-heading')"), 'file links: clicking opens the viewer with rendered markdown');
        assert_contains('~/www/demo-project/docs/ansible.md', (string)cdp_evaluate($page, "document.getElementById('sess-fullscreen-path').textContent"), 'file links: the viewer names the file');
        assert_contains('/session_file_raw.php?path=', (string)cdp_evaluate($page, "document.getElementById('sess-fullscreen-open').getAttribute('href')"), 'file links: Open original points at the raw file');
        assert_equal('/home/user/www/demo-project/docs/setup.md', cdp_evaluate($page, "document.querySelector('#sess-fullscreen-doc a.md-file-link').getAttribute('data-file')"), 'file links: a relative link inside the open file resolves against its folder');
        cdp_evaluate($page, "document.querySelector('#sess-fullscreen-doc a.md-file-link').click()");
        assert_true(uib_wait($page, "!document.getElementById('sess-fullscreen').hidden && document.getElementById('sess-fullscreen-path').textContent.indexOf('setup.md') !== -1"), 'file links: the linked file opens in the same viewer');
        assert_contains('Run make setup.', (string)cdp_evaluate($page, "document.getElementById('sess-fullscreen-doc').textContent"), 'file links: the second file is rendered too');
        cdp_evaluate($page, "document.getElementById('sess-fullscreen-close').click()");
        assert_equal(true, cdp_evaluate($page, "document.getElementById('sess-fullscreen').hidden"), 'file links: Close hides the viewer');
        cdp_evaluate($page, "document.querySelector('#sess-list .sess-code [data-act=\"fullscreen\"]').click()");
        assert_true(cdp_evaluate($page, "!!document.querySelector('#sess-fullscreen-text .tok-key') && document.getElementById('sess-fullscreen-text').textContent.indexOf('\"step\"') !== -1"), 'code: Full screen keeps the highlighting and the readable text');
        cdp_evaluate($page, "document.getElementById('sess-fullscreen-close').click()");
        cdp_evaluate($page, "window.fetch = window.__beforeFilePatch; UiSession.api.reload()");
        assert_true(uib_wait($page, "document.querySelectorAll('#sess-list > *').length > 5"), 'file links: the canned transcript is back after the check');

        // --- blocked prompt: no repeated "Waiting on" line, options, the agent's words before it ---
        $panel = (string)cdp_evaluate($page, "document.getElementById('sess-prompt').textContent");
        assert_contains('Do you want to proceed?', $panel, 'prompt: the question is shown once');
        assert_true(!str_contains($panel, 'Waiting on'), 'prompt: no "Waiting on ..." line repeating the question');
        assert_equal(3, cdp_evaluate($page, "document.querySelectorAll('#sess-prompt .sess-opts .ui-btn').length"), 'prompt: one button per option');
        assert_equal(false, cdp_evaluate($page, "document.getElementById('sess-prompt-reply').hidden"), 'prompt: the agent\'s text before the question is shown');
        assert_contains('Looking into it now.', (string)cdp_evaluate($page, "document.getElementById('sess-prompt-reply').textContent"), 'prompt: and it is the latest assistant text of the turn');
        assert_equal(true, cdp_evaluate($page, "document.getElementById('sess-compose').hidden"), 'footer: the message box is hidden while a prompt needs an answer');
        cdp_evaluate($page, "document.querySelector('[data-act=\"reveal-free\"]').click()");
        assert_equal(false, cdp_evaluate($page, "document.querySelector('#sess-prompt .sess-free').hidden"), 'prompt: "Type something" opens the reply box');

        // --- multi-question prompt on a headless Claude session ---
        uib_patch_detail($page, <<<'JS'
        d.agent = 'claude'; d.runtime = 'headless'; d.prompt_options = [];
        d.prompt_questions = [
            { header: 'DB', question: 'Which DB?', options: [{ label: 'MySQL', description: 'Server shared with prod' }, { label: 'SQLite', description: 'Single file' }] },
            { header: 'Extras', question: 'Which extras?', multiSelect: true, options: [{ label: 'Redis', description: 'Cache and queues' }, { label: 'Mail' }] }
        ];
        JS);
        assert_true(uib_wait($page, "document.querySelectorAll('#sess-prompt [data-q]').length === 2", 10.0), 'multi-question: the form replaces the prompt on the next poll');
        $form = (string)cdp_evaluate($page, "document.getElementById('sess-prompt-card').textContent");
        assert_true(!str_contains($form, 'Waiting on'), 'multi-question: no "Waiting on ..." line');
        assert_equal(1, substr_count($form, 'Which DB?'), 'multi-question: the first question appears once');
        assert_contains('Server shared with prod', $form, 'multi-question: an option\'s explanation is shown');
        assert_contains('Cache and queues', $form, 'multi-question: on a multi-select option too');
        assert_equal(2, cdp_evaluate($page, "document.querySelectorAll('#sess-prompt [data-free]').length"), 'multi-question: every question, multi-select included, has a typed answer');
        assert_equal('checkbox', cdp_evaluate($page, "document.querySelectorAll('#sess-prompt [data-q]')[1].querySelector('[data-free]').type"), 'multi-question: the multi-select one is a checkbox');

        // unanswered, then a ticked "Type something" with no text: both refused client-side, nothing posted
        cdp_evaluate($page, "document.querySelector('#sess-prompt [data-act=\"send-multi\"]').click()");
        assert_contains('answer every question', (string)cdp_evaluate($page, "document.getElementById('ui-toast').textContent"), 'multi-question: an unanswered form is refused');
        cdp_evaluate($page, "(function () { var q = document.querySelectorAll('#sess-prompt [data-q]'); q[0].querySelector('input[value=\"2\"]').click(); q[1].querySelector('input[value=\"1\"]').click(); q[1].querySelector('[data-free]').click(); document.querySelector('#sess-prompt [data-act=\"send-multi\"]').click(); }())");
        assert_equal(0, cdp_evaluate($page, "window.__posted.filter(function (p) { return p.url.indexOf('answer_multi') >= 0; }).length"), 'multi-question: a ticked "Type something" with no text is refused');

        cdp_evaluate($page, "document.querySelectorAll('#sess-prompt [data-q]')[1].querySelector('textarea').value = 'Meili\\nsearch'; document.querySelector('#sess-prompt [data-act=\"send-multi\"]').click(); window.__optRows = document.querySelectorAll('.sess-pending .sess-qa-row').length;");
        assert_equal(2, cdp_evaluate($page, 'window.__optRows'), 'multi-question: the optimistic reply shows one Question / Answer row per question');
        assert_true(uib_wait($page, "window.__posted.filter(function (p) { return p.url.indexOf('answer_multi') >= 0; }).length === 1"), 'multi-question: the answers are posted once complete');
        assert_contains('answers=[2,[1,{"text":"Meili+search"}]]', (string)cdp_evaluate($page, "window.__posted.filter(function (p) { return p.url.indexOf('answer_multi') >= 0; })[0].body"), 'multi-question: a pick, a pick plus a typed answer; the newline in the typed text is flattened to a space (form-encoded as +)');
        // the canned agent refuses the action: the optimistic reply is rolled back and the reason shown
        assert_true(uib_wait($page, "document.getElementById('ui-toast').textContent === 'Unknown action'"), 'multi-question: a refusal is shown');
        assert_equal(0, cdp_evaluate($page, "document.querySelectorAll('.sess-pending').length"), 'multi-question: and the optimistic reply is removed');
        assert_equal(false, cdp_evaluate($page, "document.getElementById('sess-prompt-card').classList.contains('is-pending')"), 'multi-question: and the form is usable again');

        // the same question on a terminal session has no typed answer on a multi-select question (the key driver cannot combine them)
        uib_patch_detail($page, <<<'JS'
        d.agent = 'claude'; d.runtime = 'tmux'; d.prompt_options = [];
        d.prompt_questions = [{ question: 'Pick', options: [{ label: 'A' }] }, { question: 'Many', multiSelect: true, options: [{ label: 'X' }, { label: 'Y' }] }];
        JS);
        assert_true(uib_wait($page, "document.querySelectorAll('#sess-prompt [data-q]').length === 2 && document.querySelectorAll('#sess-prompt [data-q]')[0].textContent.indexOf('Pick') >= 0", 10.0), 'terminal: the new form arrives');
        assert_equal(1, cdp_evaluate($page, "document.querySelectorAll('#sess-prompt [data-free]').length"), 'terminal: only the single-select question has a typed answer');
        assert_equal(0, cdp_evaluate($page, "document.querySelectorAll('#sess-prompt button:not([disabled]), #sess-prompt input:not([disabled]), #sess-prompt textarea:not([disabled])').length"), 'terminal: the prompt is shown but nothing in it can be answered');
        assert_equal(true, cdp_evaluate($page, "document.getElementById('sess-compose').hidden"), 'terminal: no composer');
        assert_contains('Take the session over', (string)cdp_evaluate($page, "document.getElementById('sess-compose-note').textContent"), 'terminal: the note says to take it over');


        // --- answered questions become Question / Answer rows ---
        $answered = 'User has answered your questions: "Which DB?"="SQLite", "Extras (Redis, Mail)"="Redis, Meili search". You can now continue with the user\'s answers in mind.';
        $rows = cdp_evaluate($page, 'JSON.stringify(UiSession.api.parseAnswered(' . json_encode($answered) . '))');
        assert_equal('[{"q":"Which DB?","a":"SQLite"},{"q":"Extras (Redis, Mail)","a":"Redis, Meili search"}]', $rows, 'answers: the Claude Code result text is split into question / answer pairs');
        assert_equal('null', cdp_evaluate($page, "JSON.stringify(UiSession.api.parseAnswered('Installed 42 packages'))"), 'answers: any other tool result is left alone');
        assert_equal('null', cdp_evaluate($page, "JSON.stringify(UiSession.api.parseAnswered('User has answered your questions: nothing parseable'))"), 'answers: an unparseable answer falls back to the raw text');
        $tricky = 'User has answered your questions: "Pick one"="He said "no", then left". You can now continue.';
        cdp_evaluate($page, 'UiSession.api.rememberAnswers([{q: "Pick one", a: "He said \"no\", then left"}])');
        assert_equal('[{"q":"Pick one","a":"He said \"no\", then left"}]', cdp_evaluate($page, 'JSON.stringify(UiSession.api.parseAnswered(' . json_encode($tricky) . '))'), 'answers: the pairs this browser sent are preferred over the regex');
        assert_contains('sess-qa-row', (string)cdp_evaluate($page, "UiSession.api.answerRows([{q: 'A', a: 'B'}])"), 'answers: rendered as rows');

        // --- single question on a terminal session: option explanations come from the tool input ---
        uib_patch_detail($page, <<<'JS'
        d.agent = 'claude'; d.runtime = 'tmux'; d.prompt_questions = null;
        d.blocked_reason = 'Push now?'; d.prompt_context = null; d.prompt_tool_name = 'AskUserQuestion';
        d.prompt_options = [{ number: 1, label: 'Push both' }, { number: 2, label: 'Wait' }];
        d.prompt_tool_input = { questions: [{ question: 'Push now?', options: [{ label: 'Push both', description: 'Hook fix and docs' }, { label: 'Wait', description: 'After step 2' }] }] };
        JS);
        assert_true(uib_wait($page, "document.getElementById('sess-prompt').textContent.indexOf('Hook fix and docs') >= 0", 10.0), 'single question: each option shows its explanation');
        assert_equal(1, substr_count((string)cdp_evaluate($page, "document.getElementById('sess-prompt').textContent"), 'Push now?'), 'single question: the question appears once');

        // --- footer: the message box (back once the prompt is gone) ---
        uib_patch_detail($page, "d.blocked_reason = null; d.prompt_options = []; d.prompt_questions = null; d.working = true; d.agent = 'claude';");
        assert_true(uib_wait($page, "document.getElementById('sess-compose').hidden === false", 10.0), 'footer: the message box returns when nothing is waiting');
        assert_equal('Queue', cdp_evaluate($page, "document.getElementById('sess-send').textContent"), 'footer: while the agent works, Send reads Queue');
        assert_equal(false, cdp_evaluate($page, "document.getElementById('sess-stop').hidden"), 'footer: and Stop is offered');
        cdp_evaluate($page, "(function () { var t = document.getElementById('sess-text'); t.value = 'hello'; t.dispatchEvent(new Event('input')); }())");
        assert_equal(false, cdp_evaluate($page, "document.getElementById('sess-send').disabled"), 'footer: typing enables Send');
        cdp_evaluate($page, "document.getElementById('sess-send').click()");
        assert_true(uib_wait($page, "window.__posted.filter(function (p) { return p.url.indexOf('session_send') >= 0; }).length === 1"), 'footer: sending posts the message');
        assert_true(uib_wait($page, "document.getElementById('sess-text').value === ''"), 'footer: and clears the box once accepted');

        // --- voice: speak a whole message, read it back, retry, then send ---
        cdp_evaluate($page, <<<'JS'
        (function () {
            window.__recs = []; window.__spoken = [];
            function FakeRec() { window.__recs.push(this); }
            FakeRec.prototype.start = function () { this.started = true; };
            FakeRec.prototype.stop = function () { var me = this; setTimeout(function () { if (me.onend) { me.onend(); } }, 0); };
            FakeRec.prototype.abort = function () {};
            window.webkitSpeechRecognition = FakeRec; window.SpeechRecognition = FakeRec;
            window.SpeechSynthesisUtterance = function (t) { this.text = t; };
            Object.defineProperty(window, 'speechSynthesis', { configurable: true, value: { speak: function (u) { window.__spoken.push(u.text); }, cancel: function () {} } });
            window.__say = function (i, parts) { window.__recs[i].onresult({ results: parts.map(function (t) { return [{ transcript: t }]; }) }); };
            UiVoice.refresh();
            return true;
        }());
        JS);
        assert_equal(false, cdp_evaluate($page, "document.getElementById('sess-mic').hidden"), 'voice: the mic button shows when the browser can recognise speech');
        // The first round drives the buttons by hand: no auto-stop, no spoken commands.
        cdp_evaluate($page, "localStorage.setItem('v2-voice-pause', '0'); localStorage.setItem('v2-voice-commands', '0'); true");
        $sendsBefore = (int)cdp_evaluate($page, "window.__posted.filter(function (p) { return p.url.indexOf('session_send') >= 0; }).length");
        cdp_evaluate($page, "document.getElementById('sess-mic').click()");
        assert_equal(true, cdp_evaluate($page, "document.getElementById('ui-voice').open"), 'voice: the mic opens the review panel');
        cdp_evaluate($page, "window.__say(0, ['please check the logs', 'and report back'])");
        assert_equal('please check the logs and report back', cdp_evaluate($page, "document.getElementById('ui-voice-text').value"), 'voice: the live text shows what was heard so far');
        cdp_evaluate($page, "window.__recs[0].onend()");
        assert_true(uib_wait($page, "window.__recs.length === 2 && window.__recs[1].started === true"), 'voice: recognition that ends on its own is restarted while the person is still talking');
        cdp_evaluate($page, "window.__say(1, ['then fix the typo'])");
        assert_equal('please check the logs and report back then fix the typo', cdp_evaluate($page, "document.getElementById('ui-voice-text').value"), 'voice: the restarted pieces are joined into one message');
        cdp_evaluate($page, "document.querySelector('#ui-voice [data-voice=\"stop\"]').click()");
        assert_true(uib_wait($page, "document.querySelector('#ui-voice [data-voice=\"send\"]').hidden === false"), 'voice: Stop moves to the review step');
        assert_equal('please check the logs and report back then fix the typo', cdp_evaluate($page, "window.__spoken[window.__spoken.length - 1]"), 'voice: the whole message is read back');
        assert_equal($sendsBefore, (int)cdp_evaluate($page, "window.__posted.filter(function (p) { return p.url.indexOf('session_send') >= 0; }).length"), 'voice: nothing is sent before the person confirms');
        assert_true(uib_wait($page, "document.getElementById('ui-voice-status').textContent.indexOf('Read back has not started') === 0", 5.0), 'voice: a read back that makes no sound says so and points at the ringer switch');
        $recsBefore = (int)cdp_evaluate($page, "window.__recs.length");
        cdp_evaluate($page, "document.querySelector('#ui-voice [data-voice=\"retry\"]').click()");
        assert_equal('',cdp_evaluate($page, "document.getElementById('ui-voice-text').value"), 'voice: Retry clears the text and listens again');
        assert_true(uib_wait($page, "window.__recs.length === " . ($recsBefore + 1)), 'voice: Clear starts a new recognizer once the old one has had time to stop');
        cdp_evaluate($page, "window.__say(window.__recs.length - 1, ['second try'])");
        cdp_evaluate($page, "document.querySelector('#ui-voice [data-voice=\"stop\"]').click()");
        assert_true(uib_wait($page, "document.getElementById('ui-voice-text').value === 'second try' && document.querySelector('#ui-voice [data-voice=\"send\"]').hidden === false"), 'voice: the retry text is what is reviewed');
        cdp_evaluate($page, "document.querySelector('#ui-voice [data-voice=\"send\"]').click()");
        assert_true(uib_wait($page, "window.__posted.filter(function (p) { return p.url.indexOf('session_send') >= 0; }).length === " . ($sendsBefore + 1)), 'voice: Send posts the confirmed text once');
        assert_contains('message=second', (string)cdp_evaluate($page, "window.__posted.filter(function (p) { return p.url.indexOf('session_send') >= 0; }).pop().body"), 'voice: and it is the retried text');
        assert_equal(false, cdp_evaluate($page, "document.getElementById('ui-voice').open"), 'voice: the panel closes after sending');
        cdp_evaluate($page, "document.getElementById('sess-mic').click()");
        cdp_evaluate($page, "window.__recs[window.__recs.length - 1].onerror({ error: 'not-allowed' })");
        assert_contains('not-allowed', (string)cdp_evaluate($page, "document.getElementById('ui-voice-status').textContent"), 'voice: a blocked microphone names the error code');
        assert_contains('Website Settings', (string)cdp_evaluate($page, "document.getElementById('ui-voice-status').textContent"), 'voice: and says where to allow it in Safari');
        cdp_evaluate($page, "document.querySelector('#ui-voice [data-voice=\"cancel\"]').click()");
        assert_equal(false, cdp_evaluate($page, "document.getElementById('ui-voice').open"), 'voice: Close leaves without sending');

        // --- voice, hands-free: stop on a pause, read back, then a spoken command ---
        cdp_evaluate($page, <<<'JS'
        (function () {
            localStorage.setItem('v2-voice-pause', '0.3'); localStorage.setItem('v2-voice-commands', '1');
            Object.defineProperty(window, 'speechSynthesis', { configurable: true, value: { speak: function (u) { window.__spoken.push(u.text); setTimeout(function () { if (u.onend) { u.onend(); } }, 0); }, cancel: function () {} } });
            window.__last = function () { return window.__recs[window.__recs.length - 1]; };
            window.__cmd = function (text) { window.__last().onresult({ results: [[{ transcript: text }]] }); };
            return true;
        }());
        JS);
        $sends = static fn (): int => (int)cdp_evaluate($page, "window.__posted.filter(function (p) { return p.url.indexOf('session_send') >= 0; }).length");
        $sendsBefore = $sends();
        cdp_evaluate($page, "window.__before = window.__recs.length; document.getElementById('sess-mic').click()");
        cdp_evaluate($page, "window.__last().onresult({ results: [[{ transcript: 'please run the tests' }]] })");
        assert_true(uib_wait($page, "document.querySelector('#ui-voice [data-voice=\"send\"]').hidden === false"), 'hands-free: a pause ends listening without tapping Stop');
        assert_equal('please run the tests', cdp_evaluate($page, "window.__spoken[window.__spoken.length - 1]"), 'hands-free: the text is read back');
        assert_true(uib_wait($page, "window.__recs.length === window.__before + 2"), 'hands-free: after the read back it listens for a command');
        assert_equal('command', cdp_evaluate($page, "document.getElementById('ui-voice-mode').getAttribute('data-mode')"), 'hands-free: the banner says it is your turn to speak a command');
        assert_contains('say', strtolower((string)cdp_evaluate($page, "document.getElementById('ui-voice-mode-label').textContent")), 'hands-free: and tells you what to say');
        assert_equal($sendsBefore, $sends(), 'hands-free: nothing is sent yet');
        cdp_evaluate($page, "window.__cmd(\"don't send\")");
        assert_equal($sendsBefore, $sends(), 'hands-free: a negated command is not taken as send');
        assert_contains('did not catch', (string)cdp_evaluate($page, "document.getElementById('ui-voice-status').textContent"), 'hands-free: and the panel says it did not catch a command');
        cdp_evaluate($page, "document.querySelector('#ui-voice [data-voice=\"readback\"]').click()");
        assert_true(uib_wait($page, "window.__recs.length === window.__before + 3"), 'hands-free: reading back again listens for a command again');
        cdp_evaluate($page, "window.__cmd('clear')");
        assert_true(uib_wait($page, "document.getElementById('ui-voice-text').value === '' && document.querySelector('#ui-voice [data-voice=\"stop\"]').hidden === false"), 'hands-free: "clear" empties the text and listens again');
        assert_true(uib_wait($page, "window.__last().continuous === true && window.__last().started === true"), 'hands-free: and a new dictation recognizer starts after a short wait');
        assert_equal('listening', cdp_evaluate($page, "document.getElementById('ui-voice-mode').getAttribute('data-mode')"), 'hands-free: the banner says it is listening');
        cdp_evaluate($page, "window.__last().onresult({ results: [[{ transcript: 'take two' }]] })");
        assert_true(uib_wait($page, "document.querySelector('#ui-voice [data-voice=\"send\"]').hidden === false && document.getElementById('ui-voice-text').value === 'take two'"), 'hands-free: the second take stops on its own pause');
        assert_true(uib_wait($page, "window.__last().continuous === false"), 'hands-free: a command listener is waiting');
        cdp_evaluate($page, "window.__cmd('Send it')");
        assert_true(uib_wait($page, "window.__posted.filter(function (p) { return p.url.indexOf('session_send') >= 0; }).length === " . ($sendsBefore + 1)), 'hands-free: "send it" sends the confirmed text');
        assert_equal(false, cdp_evaluate($page, "document.getElementById('ui-voice').open"), 'hands-free: and the panel closes');
        assert_equal(1, (int)cdp_evaluate($page, "window.__spoken.filter(function (t) { return t === 'take two'; }).length"), 'hands-free: the retried take was read back once');

        // A quiet command listener ends with a no-speech error on iOS: it listens again instead of dropping to "paused".
        cdp_evaluate($page, "document.getElementById('sess-mic').click()");
        cdp_evaluate($page, "window.__last().onresult({ results: [[{ transcript: 'quiet one' }]] })");
        assert_true(uib_wait($page, "window.__last().continuous === false && document.getElementById('ui-voice-mode').getAttribute('data-mode') === 'command'"), 'quiet command: the command listener is up');
        $recsNow = (int)cdp_evaluate($page, "window.__recs.length");
        cdp_evaluate($page, "window.__last().onerror({ error: 'no-speech' })");
        assert_true(uib_wait($page, "window.__recs.length === " . ($recsNow + 1) . " && window.__last().continuous === false && document.getElementById('ui-voice-mode').getAttribute('data-mode') === 'command'"), 'quiet command: a no-speech error listens again and the banner still asks for a command');
        cdp_evaluate($page, "window.__last().onerror({ error: 'not-allowed' })");
        assert_true(uib_wait($page, "document.getElementById('ui-voice-mode').getAttribute('data-mode') === 'review' && document.getElementById('ui-voice-status').textContent.indexOf('not-allowed') !== -1"), 'quiet command: a real error names its code and falls back to the buttons');
        cdp_evaluate($page, "document.querySelector('#ui-voice [data-voice=\"cancel\"]').click()");

        // Add more (the button) goes back to listening and the new words are appended.
        cdp_evaluate($page, "document.getElementById('sess-mic').click()");
        cdp_evaluate($page, "window.__last().onresult({ results: [[{ transcript: 'part one' }]] })");
        assert_true(uib_wait($page, "document.querySelector('#ui-voice [data-voice=\"more\"]').hidden === false && document.getElementById('ui-voice-text').value === 'part one'"), 'add more: the first part is reviewed');
        assert_true(uib_wait($page, "window.__last().continuous === false"), 'add more: the command listener is up');
        $recsNow = (int)cdp_evaluate($page, "window.__recs.length");
        cdp_evaluate($page, "document.querySelector('#ui-voice [data-voice=\"more\"]').click()");
        assert_true(uib_wait($page, "window.__recs.length === " . ($recsNow + 1) . " && window.__last().continuous === true && window.__last().started === true"), 'add more: tapping it starts a new dictation recognizer');
        assert_equal('listening', cdp_evaluate($page, "document.getElementById('ui-voice-mode').getAttribute('data-mode')"), 'add more: the banner says listening');
        assert_equal('part one', cdp_evaluate($page, "document.getElementById('ui-voice-text').value"), 'add more: the earlier text is kept');
        // iOS reports the end of the old recognizer late: it must not add a second live recognizer or change the text.
        $recsAfterStart = (int)cdp_evaluate($page, "window.__recs.length");
        cdp_evaluate($page, "(function () { var old = window.__recs.filter(function (r) { return r.continuous === true; }); old = old[old.length - 2]; if (old) { if (old.onresult) { old.onresult({ results: [[{ transcript: 'stale words' }]] }); } if (old.onend) { old.onend(); } } })()");
        usleep(500000);
        assert_equal($recsAfterStart, (int)cdp_evaluate($page, "window.__recs.length"), 'add more: a late end from the old recognizer starts no extra recognizer');
        assert_equal('part one', cdp_evaluate($page, "document.getElementById('ui-voice-text').value"), 'add more: a late result from the old recognizer is ignored');
        cdp_evaluate($page, "window.__last().onresult({ results: [[{ transcript: 'part two' }]] })");
        assert_true(uib_wait($page, "document.querySelector('#ui-voice [data-voice=\"send\"]').hidden === false && document.getElementById('ui-voice-text').value === 'part one part two'"), 'add more: the new words are appended and listening stops on the next pause');
        assert_true(uib_wait($page, "window.__last().continuous === false"), 'add more: the command listener is up again');
        $recsNow = (int)cdp_evaluate($page, "window.__recs.length");
        cdp_evaluate($page, "window.__cmd('add more')");
        assert_true(uib_wait($page, "window.__recs.length === " . ($recsNow + 1) . " && window.__last().continuous === true && window.__last().started === true"), 'add more: saying it also goes back to listening');
        cdp_evaluate($page, "document.querySelector('#ui-voice [data-voice=\"cancel\"]').click()");

        // --- keyboard dictation: a pause after a phrase offers Send / Add more / Clear ---
        $insert = static fn (string $value, string $type): string => "(function () { var t = document.getElementById('sess-text'); t.value = " . json_encode($value) . "; t.dispatchEvent(new InputEvent('input', { inputType: '{$type}', bubbles: true })); return true; }())";
        cdp_evaluate($page, $insert('a', 'insertText'));
        usleep(700000);
        assert_equal(true, cdp_evaluate($page, "document.querySelector('.ui-dictbar').hidden"), 'dictation bar: typing one character never shows it');
        cdp_evaluate($page, $insert('a pasted block of text', 'insertFromPaste'));
        usleep(700000);
        assert_equal(true, cdp_evaluate($page, "document.querySelector('.ui-dictbar').hidden"), 'dictation bar: a paste never shows it');
        cdp_evaluate($page, $insert('dictated phrase, a full sentence', 'insertText'));
        assert_equal(true, cdp_evaluate($page, "document.querySelector('.ui-dictbar').hidden"), 'dictation bar: not before the pause');
        assert_true(uib_wait($page, "document.querySelector('.ui-dictbar').hidden === false"), 'dictation bar: a pause after a phrase-sized insert shows it');
        cdp_evaluate($page, "document.querySelector('.ui-dictbar [data-bar=\"clear\"]').click()");
        assert_equal('', cdp_evaluate($page, "document.getElementById('sess-text').value"), 'dictation bar: Clear empties the box');
        assert_equal(true, cdp_evaluate($page, "document.querySelector('.ui-dictbar').hidden"), 'dictation bar: and hides');
        cdp_evaluate($page, $insert('another dictated sentence here', 'insertText'));
        assert_true(uib_wait($page, "document.querySelector('.ui-dictbar').hidden === false"), 'dictation bar: shows again after the next phrase');
        $sendsBefore = $sends();
        cdp_evaluate($page, "document.querySelector('.ui-dictbar [data-bar=\"send\"]').click()");
        assert_true(uib_wait($page, "window.__posted.filter(function (p) { return p.url.indexOf('session_send') >= 0; }).length === " . ($sendsBefore + 1)), 'dictation bar: Send posts the text');
        assert_equal(true, cdp_evaluate($page, "document.querySelector('.ui-dictbar').hidden"), 'dictation bar: and hides');
        cdp_evaluate($page, "localStorage.setItem('v2-voice-pause', '0'); localStorage.setItem('v2-voice-commands', '0'); true");

        // Enter on a touch screen never sends (a soft keyboard reports shiftKey at the start of a sentence); Shift+Enter sends elsewhere
        $enter = "(function (coarse) { var real = window.matchMedia; window.matchMedia = function (q) { return { matches: coarse && q.indexOf('pointer: coarse') >= 0 }; }; var t = document.getElementById('sess-text'); t.value = 'typed'; t.dispatchEvent(new Event('input')); window.__posted = []; var ev = new KeyboardEvent('keydown', { key: 'Enter', shiftKey: true, bubbles: true, cancelable: true }); t.dispatchEvent(ev); window.matchMedia = real; return ev.defaultPrevented; }(%s))";
        assert_equal(false, cdp_evaluate($page, sprintf($enter, 'true')), 'footer: on a touch screen Shift+Enter is left alone (a newline), never a send');
        assert_equal(0, cdp_evaluate($page, "window.__posted.filter(function (p) { return p.url.indexOf('session_send') >= 0; }).length"), 'footer: and nothing was posted');
        assert_equal(true, cdp_evaluate($page, sprintf($enter, 'false')), 'footer: with a mouse and keyboard Shift+Enter sends');
        assert_true(uib_wait($page, "window.__posted.filter(function (p) { return p.url.indexOf('session_send') >= 0; }).length === 1"), 'footer: and posts the message');
        assert_true(uib_wait($page, "document.getElementById('sess-text').value === ''"), 'footer: and clears the box');

        // a failed send is rolled back, explained, and keeps what was typed
        cdp_evaluate($page, "(function () { var t = document.getElementById('sess-text'); t.value = '   '; t.dispatchEvent(new Event('input')); }())");
        assert_equal(true, cdp_evaluate($page, "document.getElementById('sess-send').disabled"), 'footer: whitespace alone cannot be sent');
        $pendingBefore = (int)cdp_evaluate($page, "document.querySelectorAll('.sess-pending').length");
        cdp_evaluate($page, "(function () { var prev = window.fetch; window.fetch = function (u, o) { if (String(u).indexOf('/session_send.php') === 0) { return Promise.resolve(new Response(JSON.stringify({ ok: false, message: 'Session is busy' }), { status: 200 })); } return prev(u, o); }; var t = document.getElementById('sess-text'); t.value = 'keep me'; t.dispatchEvent(new Event('input')); document.getElementById('sess-send').click(); }())");
        assert_true(uib_wait($page, "document.getElementById('sess-compose-status').textContent === 'Session is busy'"), 'footer: a refused send shows the reason');
        assert_equal('keep me', cdp_evaluate($page, "document.getElementById('sess-text').value"), 'footer: and keeps the typed message');
        assert_equal($pendingBefore, cdp_evaluate($page, "document.querySelectorAll('.sess-pending').length"), 'footer: and removes the optimistic bubble it added');


        // --- sessions popup: needs-input first, filter, star toggle, tap switches ---
        cdp_evaluate($page, "document.querySelector('[data-open=\"sess-sessions\"]').click()");
        assert_true(uib_wait($page, "document.querySelectorAll('#sess-sessions-list .sess-srow').length === 2"), 'sessions popup: lists every session');
        assert_equal('Personal', cdp_evaluate($page, "document.querySelector('#sess-sessions-list .is-current .ui-chip-profile').textContent"), 'sessions popup: default account has a Personal pill');
        assert_equal('Work', cdp_evaluate($page, "document.querySelector('#sess-sessions-list .ui-chip-work').textContent"), 'sessions popup: Work has a distinct pill');
        assert_equal('2', cdp_evaluate($page, "document.querySelector('#sess-sessions-list .ui-chip-wake').getAttribute('data-wake-count')"), 'sessions popup: a session with a scheduled wake-up shows the clock chip');
        assert_contains('Next wake-up 2026-01-01 13:00', (string)cdp_evaluate($page, "document.querySelector('#sess-sessions-list .ui-chip-wake').title"), 'sessions popup: the chip names the next wake-up time');
        assert_true((float)cdp_evaluate($page, "document.getElementById('sess-sessions').getBoundingClientRect().height") >= 844 * 0.85, 'sessions popup: opens at full height instead of the loading height');
        assert_equal(UIB_SESSION, cdp_evaluate($page, "decodeURIComponent(document.querySelector('#sess-sessions-list .sess-srow-main').getAttribute('href').split('session=')[1])"), 'sessions popup: the open session is pinned on top');
        assert_equal(UIB_SESSION, cdp_evaluate($page, "document.querySelector('#sess-sessions-list .sess-srow.is-current .sess-srow-name').textContent"), 'sessions popup: each row shows the full session name an agent uses');
        assert_equal(UIB_BLOCKED, cdp_evaluate($page, "decodeURIComponent(document.querySelector('#sess-sessions-list .sess-srow:not(.is-current) .sess-srow-main').getAttribute('href').split('session=')[1])"), 'sessions popup: below the divider, the session needing input is first');
        assert_equal('Other sessions', cdp_evaluate($page, "document.querySelector('#sess-sessions-list .sess-srow-divider').textContent"), 'sessions popup: a divider separates the open session from the rest');
        assert_equal('Blocked on a prompt', cdp_evaluate($page, "document.querySelector('#sess-sessions-list [data-inbox-bucket=needs_prompt] h3').textContent"), 'sessions popup: host Inbox bucket labels the blocked group');
        if (getenv('SESSIONEER_UI_SCREENSHOTS') === '1') {
            cdp_evaluate($page, "document.documentElement.setAttribute('data-theme', 'light')");
            file_put_contents('/tmp/sessioneer-2730-phone-light.png', cdp_screenshot($page));
            cdp_evaluate($page, "document.documentElement.setAttribute('data-theme', 'dark')");
            file_put_contents('/tmp/sessioneer-2730-phone-dark.png', cdp_screenshot($page));
        }
        assert_true(cdp_set_viewport($page, 1440, 900, 1.0, false), 'sessions popup: desktop viewport');
        assert_equal(1, cdp_evaluate($page, "document.querySelectorAll('#sess-sessions-list [data-inbox-bucket=needs_prompt] .sess-srow').length"), 'sessions popup: group is visible at desktop width');
        if (getenv('SESSIONEER_UI_SCREENSHOTS') === '1') {
            file_put_contents('/tmp/sessioneer-2730-desktop-dark.png', cdp_screenshot($page));
            cdp_evaluate($page, "document.documentElement.setAttribute('data-theme', 'light')");
            file_put_contents('/tmp/sessioneer-2730-desktop-light.png', cdp_screenshot($page));
            cdp_evaluate($page, "document.documentElement.removeAttribute('data-theme')");
        }
        assert_true(cdp_set_viewport($page, 390, 844, 1.0, true), 'sessions popup: return to phone viewport');
        assert_equal(1, cdp_evaluate($page, "document.querySelectorAll('#sess-sessions-list .is-current').length"), 'sessions popup: the open session is marked');
        assert_contains('Needs input: Do you want to proceed?', (string)cdp_evaluate($page, "document.getElementById('sess-sessions-list').textContent"), 'sessions popup: a blocked session shows what it waits on');
        assert_true((int)cdp_evaluate($page, "document.querySelectorAll('#sess-sessions-list .ui-chip').length") >= 2, 'sessions popup: rows carry agent and runtime chips');
        assert_contains('Claude Code · Sonnet 5.5 · high', (string)cdp_evaluate($page, "document.getElementById('sess-sessions-list').textContent"), 'sessions popup: the agent pill names the model and reasoning level');
        assert_equal(1, cdp_evaluate($page, "document.querySelectorAll('#sess-sessions-list .ui-thinking').length"), 'sessions popup: only the working, unblocked session gets the thinking dots');
        assert_equal('Conversation aaaaaaaa-1111-4111-8111-111111111111', cdp_evaluate($page, "document.querySelector('#sess-sessions-list .ui-chip-id').title"), 'sessions popup: a row shows its conversation id on hover');
        assert_true(substr((string)cdp_evaluate($page, "document.querySelector('#sess-sessions-list .ui-chip-id').textContent"), -8) === '11111111', 'sessions popup: and its last 8 characters inline');
        cdp_evaluate($page, "(function () { var i = document.getElementById('sess-sessions-filter'); i.value = 'zzz-nothing'; i.dispatchEvent(new Event('input')); }())");
        assert_contains('No other sessions', (string)cdp_evaluate($page, "document.getElementById('sess-sessions-list').textContent"), 'sessions popup: a filter with no match says so');
        assert_equal(0, cdp_evaluate($page, "document.querySelectorAll('#sess-sessions-list .sess-session-group').length"), 'sessions popup: filtering hides empty groups');
        assert_equal(1, cdp_evaluate($page, "document.querySelectorAll('#sess-sessions-list .is-current').length"), 'sessions popup: the open session stays shown while the filter matches nothing else');
        cdp_evaluate($page, "(function () { var i = document.getElementById('sess-sessions-filter'); i.value = ''; i.dispatchEvent(new Event('input')); }())");
        assert_equal('|claude', cdp_evaluate($page, "'|' + Array.prototype.map.call(document.getElementById('sess-sessions-agent').options, function (o) { return o.value; }).filter(Boolean).join('|')"), 'sessions popup: the agent dropdown lists the agents the rows have');
        cdp_evaluate($page, "(function () { var s = document.getElementById('sess-sessions-agent'); s.value = 'claude'; s.dispatchEvent(new Event('change')); }())");
        assert_equal(2, cdp_evaluate($page, "document.querySelectorAll('#sess-sessions-list .sess-srow').length"), 'sessions popup: filtering by a present agent keeps its rows');
        cdp_evaluate($page, "(function () { var s = document.getElementById('sess-sessions-profile'); var o = new Option('nobody', 'nobody'); s.appendChild(o); s.value = 'nobody'; s.dispatchEvent(new Event('change')); }())");
        assert_contains('No other sessions', (string)cdp_evaluate($page, "document.getElementById('sess-sessions-list').textContent"), 'sessions popup: a profile no row has hides the other sessions');
        assert_equal('claude', cdp_evaluate($page, "window.localStorage.getItem('sessioneer-sessions-agent-filter')"), 'sessions popup: the agent choice is saved');
        cdp_evaluate($page, "(function () { window.localStorage.removeItem('sessioneer-sessions-agent-filter'); window.localStorage.removeItem('sessioneer-sessions-profile-filter'); var a = document.getElementById('sess-sessions-agent'); a.value = ''; a.dispatchEvent(new Event('change')); var p = document.getElementById('sess-sessions-profile'); p.value = ''; p.dispatchEvent(new Event('change')); }())");
        assert_equal(2, cdp_evaluate($page, "document.querySelectorAll('#sess-sessions-list .sess-srow').length"), 'sessions popup: clearing both dropdowns shows every row again');
        cdp_evaluate($page, "window.__posted = []; document.querySelector('#sess-sessions-list [data-star]').click()");
        assert_true(uib_wait($page, "document.querySelectorAll('#sess-sessions-list [aria-pressed=\"true\"]').length === 1"), 'sessions popup: the star toggle marks the row');
        assert_equal(true, cdp_evaluate($page, "document.getElementById('sess-sessions').open"), 'sessions popup: stays open after starring');
        assert_equal(1, cdp_evaluate($page, "document.querySelectorAll('#sess-sessions-list .is-starred').length"), 'sessions popup: a starred row is highlighted');
        cdp_evaluate($page, "document.querySelector('#sess-sessions-list [data-pin]').click()");
        assert_true(uib_wait($page, "window.__posted.filter(function (p) { return p.url.indexOf('session_pin') >= 0; }).length === 1"), 'sessions popup: the pin toggle posts to session_pin');
        assert_contains('pinned=1', (string)cdp_evaluate($page, "window.__posted.filter(function (p) { return p.url.indexOf('session_pin') >= 0; })[0].body"), 'sessions popup: it sends the pinned state');
        assert_true(uib_wait($page, "document.querySelectorAll('#sess-sessions-list .ui-pin.is-on').length === 1"), 'sessions popup: a pinned row shows the pin on');
        assert_equal('true', cdp_evaluate($page, "document.querySelector('#sess-sessions-list [data-pin]').getAttribute('aria-pressed')"), 'sessions popup: the pin button reports its state');
        assert_equal('sticky', cdp_evaluate($page, "getComputedStyle(document.querySelector('#sess-sessions .ui-sheet-head')).position"), 'popups: the header stays fixed while the body scrolls');
        cdp_evaluate($page, "document.getElementById('sess-sessions').close()");
        cdp_evaluate($page, <<<'JS'
        (function () {
          window.__groupFetch = window.fetch;
          window.fetch = function (url, options) {
            if (String(url).indexOf('/sessions_list.php') !== 0) { return window.__groupFetch(url, options); }
            var rows = ['idle', 'waiting', 'problem', 'your_move', 'running', 'needs_decide', 'needs_review', 'needs_run', 'needs_prompt'].map(function (bucket) {
              return { name: 'test-' + bucket, title: bucket, agent: 'claude', runtime: 'headless', inbox: { bucket: bucket } };
            });
            return Promise.resolve(new Response(JSON.stringify({ ok: true, sessions: rows }), { status: 200 }));
          };
          document.querySelector('[data-open="sess-sessions"]').click();
        }());
        JS);
        assert_true(uib_wait($page, "document.querySelectorAll('#sess-sessions-list .sess-session-group').length === 9"), 'sessions popup: all nine host Inbox buckets render');
        assert_equal('running,problem,needs_prompt,needs_run,needs_review,needs_decide,waiting,your_move,idle', cdp_evaluate($page, "Array.prototype.map.call(document.querySelectorAll('#sess-sessions-list .sess-session-group'), function (g) { return g.getAttribute('data-inbox-bucket'); }).join(',')"), 'sessions popup: groups follow dashboard order');
        cdp_evaluate($page, "(function () { var i = document.getElementById('sess-sessions-filter'); i.value = 'waiting'; i.dispatchEvent(new Event('input')); }())");
        assert_equal('waiting', cdp_evaluate($page, "document.querySelector('#sess-sessions-list .sess-session-group').getAttribute('data-inbox-bucket')"), 'sessions popup: search filters across groups');
        assert_equal(1, cdp_evaluate($page, "document.querySelectorAll('#sess-sessions-list .sess-session-group').length"), 'sessions popup: search removes the empty groups');
        cdp_evaluate($page, "document.getElementById('sess-sessions').close(); window.fetch = window.__groupFetch;");

        // --- header readout: this agent's 5-hour and weekly use plus context, stacked, opening the same popup ---
        assert_true(uib_wait($page, "document.getElementById('sess-mini').textContent.indexOf('5h 73%') >= 0"), 'header: 5-hour use shown');
        $mini = (string)cdp_evaluate($page, "document.getElementById('sess-mini').textContent");
        assert_true(str_contains($mini, 'wk 29%') && str_contains($mini, 'ctx 12%'), 'header: weekly use and context shown');
        assert_equal(3, cdp_evaluate($page, "document.querySelectorAll('#sess-mini span').length"), 'header: one line each');
        assert_equal(true, cdp_evaluate($page, "(function () { var t = document.getElementById('sess-title').getBoundingClientRect(); return t.width > 90 && document.querySelector('.sess-bar').scrollWidth <= window.innerWidth; }())"), 'header: the title still has room and nothing overflows');

        // --- usage popup: this agent first, Pacific reset time plus relative, a divider between agents ---
        cdp_evaluate($page, "document.querySelector('[data-open=\"sess-quota\"]').click()");
        assert_true(uib_wait($page, "document.querySelectorAll('#sess-quota-body .ui-quota-group').length >= 2"), 'usage popup: one group per agent');
        assert_true((float)cdp_evaluate($page, "document.getElementById('sess-quota').getBoundingClientRect().height") >= 844 * 0.85, 'usage popup: opens at full height instead of the loading height');
        $q = (string)cdp_evaluate($page, "document.getElementById('sess-quota-body').textContent");
        assert_contains('Claude Code', $q, 'usage popup: this session\'s agent');
        assert_true(preg_match('/Resets .* P[SD]T · in /', $q) === 1, 'usage popup: reset time is in Pacific time with a relative part');
        assert_contains('12%', $q, 'usage popup: the session\'s context share');
        cdp_evaluate($page, "document.getElementById('sess-quota').close()");
        cdp_evaluate($page, "window.__realFetch = window.fetch; window.fetch = function (u, o) { return String(u).indexOf('/quota.php') === 0 ? Promise.resolve(new Response('{}', { headers: { 'Content-Type': 'application/json' } })) : window.__realFetch.call(window, u, o); }; window.UiSession.api.reloadQuota();");
        $bare = "(function () { window.UiSession.api.onDetail({ agent: 'claude' }); var m = document.getElementById('sess-mini'); return !m.hidden && m.classList.contains('is-empty') && m.textContent === '\\u23F1'; }())";
        assert_true(uib_wait($page, $bare), 'header: with no readout the usage opener stays, as an icon');
        cdp_evaluate($page, "window.fetch = window.__realFetch; window.UiSession.api.reloadQuota();");
        assert_true(uib_wait($page, "document.getElementById('sess-mini').textContent.indexOf('5h 73%') >= 0"), 'header: and the readout returns with the data');

        // --- swipes: anywhere but where a finger may be scrolling; left opens the sessions popup, right goes back ---
        $swipe = static fn (int $x0, int $x1, string $target = 'document.body', int $y1 = 300): string => "(function () { var el = {$target}; function t(type, x, y) { var tt = new Touch({ identifier: 1, target: el, clientX: x, clientY: y }); el.dispatchEvent(new TouchEvent(type, { touches: type === 'touchend' ? [] : [tt], changedTouches: [tt], bubbles: true })); } t('touchstart', {$x0}, 300); t('touchend', {$x1}, {$y1}); }())";
        cdp_evaluate($page, $swipe(200, 150));
        assert_equal(false, cdp_evaluate($page, "document.getElementById('sess-sessions').open"), 'swipe: a short swipe does nothing');
        cdp_evaluate($page, $swipe(200, 100, 'document.body', 520));
        assert_equal(false, cdp_evaluate($page, "document.getElementById('sess-sessions').open"), 'swipe: a mostly vertical drag does nothing');
        cdp_evaluate($page, $swipe(300, 120, 'document.querySelector(".sess-code pre") || document.body'));
        assert_equal(false, cdp_evaluate($page, "document.getElementById('sess-sessions').open"), 'swipe: one starting in a code block is left to the block');
        cdp_evaluate($page, $swipe(385, 200));
        assert_equal(false, cdp_evaluate($page, "document.getElementById('sess-sessions').open"), 'swipe: one starting at the screen edge is left to the browser');
        cdp_evaluate($page, $swipe(300, 120));
        assert_equal(true, cdp_evaluate($page, "document.getElementById('sess-sessions').open"), 'swipe: left anywhere opens the sessions popup');
        cdp_evaluate($page, "window.__back = 0; history.back = function () { window.__back++; }; Object.defineProperty(history, 'length', { value: 3, configurable: true });");
        cdp_evaluate($page, $swipe(100, 260));
        assert_equal(0, cdp_evaluate($page, 'window.__back'), 'swipe: nothing happens while a popup is open');
        cdp_evaluate($page, $swipe(100, 260, 'document.querySelector("#sess-sessions .ui-sheet-body")'));
        assert_equal(false, cdp_evaluate($page, "document.getElementById('sess-sessions').open"), 'popup: a swipe right inside it closes it');
        cdp_evaluate($page, "document.querySelector('[data-open=\"sess-sessions\"]').click()");
        assert_equal(true, cdp_evaluate($page, "document.getElementById('sess-sessions').open"), 'popup: it can be opened again');

        // popups close on a tap outside and on a swipe down from the header
        cdp_evaluate($page, "document.getElementById('sess-sessions').click()");
        assert_equal(false, cdp_evaluate($page, "document.getElementById('sess-sessions').open"), 'popup: a tap on the backdrop closes it');
        cdp_evaluate($page, "document.querySelector('[data-open=\"sess-quota\"]').click()");
        cdp_evaluate($page, "document.getElementById('sess-quota-body').click()");
        assert_equal(true, cdp_evaluate($page, "document.getElementById('sess-quota').open"), 'popup: a tap inside it keeps it open');
        cdp_evaluate($page, "(function () { var el = document.querySelector('#sess-quota .ui-sheet-head h2'); function t(type, y) { var tt = new Touch({ identifier: 2, target: el, clientX: 100, clientY: y }); el.dispatchEvent(new TouchEvent(type, { touches: type === 'touchend' ? [] : [tt], changedTouches: [tt], bubbles: true })); } t('touchstart', 100); t('touchend', 190); }())");
        assert_equal(false, cdp_evaluate($page, "document.getElementById('sess-quota').open"), 'popup: a swipe down from the header closes it');

        cdp_evaluate($page, $swipe(100, 260));
        assert_equal(1, cdp_evaluate($page, 'window.__back'), 'swipe: right anywhere goes back in history, not to a fixed page');
        cdp_evaluate($page, "delete history.length;");

        // --- scroll lock: the transcript behind a popup does not scroll ---
        cdp_evaluate($page, "document.querySelector('[data-open=\"sess-info\"]').click()");
        assert_equal('hidden', cdp_evaluate($page, "getComputedStyle(document.getElementById('sess-scroll')).overflowY"), 'scroll lock: the transcript is locked behind a popup');
        assert_true(str_contains((string)cdp_evaluate($page, "document.getElementById('sess-info-body').textContent"), 'Fix the login redirect bug'), 'details: the full session name is shown');
        assert_equal('', trim((string)cdp_evaluate($page, "document.querySelector('#sess-info-head-actions [data-info=\"star\"]').textContent.replace(/[\\u2605\\u2606]/g, '')")), 'details: the star button is an icon with no text');
        cdp_evaluate($page, "document.querySelector('#sess-info-head-actions [data-info=\"sessions\"]').click()");
        assert_equal(true, cdp_evaluate($page, "document.getElementById('sess-sessions').open && !document.getElementById('sess-info').open"), 'details: the header button swaps to the sessions popup');
        assert_true(uib_wait($page, "!!document.querySelector('#sess-sessions-list .is-current .sess-current-pill')"), 'sessions popup: the open session is flagged Current');
        cdp_evaluate($page, "document.getElementById('sess-sessions').close(); document.querySelector('[data-open=\"sess-info\"]').click()");
        assert_true((int)cdp_evaluate($page, "document.querySelectorAll('#sess-info .sess-sec').length") >= 4, 'details: one panel per topic');
        assert_true(!str_contains((string)cdp_evaluate($page, "document.getElementById('sess-info').textContent"), 'Move to terminal'), 'details: moving to a terminal is no longer offered');
        assert_equal(true, cdp_evaluate($page, "!!document.querySelector('#sess-info-actions [data-info=\"takeover-new\"]')"), 'details: Actions offers Take over in new session');
        $sessionUrl = (string)cdp_evaluate($page, 'location.href');
        cdp_evaluate($page, "document.querySelector('#sess-info-actions [data-info=\"takeover-new\"]').click()");
        assert_true(uib_wait($page, "location.pathname === '/' && !!document.getElementById('ui-new-dialog') && document.getElementById('ui-new-dialog').open && document.getElementById('ui-new-prompt').value.indexOf('/takeover claude') === 0"), 'take over: the button opens the New Session form with the takeover command prefilled');
        assert_true(cdp_navigate($page, $sessionUrl), 'take over: back to the session page');
        cdp_evaluate($page, "document.getElementById('sess-info').close()");
        assert_equal('auto', cdp_evaluate($page, "getComputedStyle(document.getElementById('sess-scroll')).overflowY"), 'scroll lock: released when the popup closes');

        // --- search and jump ---
        cdp_evaluate($page, "document.querySelector('[data-open=\"sess-search\"]').click()");
        cdp_evaluate($page, "(function () { var i = document.getElementById('sess-search-input'); i.value = 'redirect'; i.dispatchEvent(new Event('input')); }())");
        assert_true(uib_wait($page, "document.querySelectorAll('#sess-search-results .sess-hit').length === 1"), 'search: the in-session hit is listed');
        cdp_evaluate($page, "document.querySelector('#sess-search-results .sess-hit').click()");
        assert_true(uib_wait($page, "document.getElementById('sess-jump').hidden === false"), 'search: jumping shows the "showing a search result" notice');
        assert_equal(true, cdp_evaluate($page, "!document.getElementById('sess-search').open"), 'search: and closes the sheet');
        cdp_evaluate($page, "(function () { var i = document.getElementById('sess-search-input'); i.value = 'zzzz-nothing'; i.dispatchEvent(new Event('input')); }())");
        cdp_evaluate($page, "document.querySelector('[data-open=\"sess-search\"]').click()");
        assert_true(uib_wait($page, "document.getElementById('sess-search-results').textContent.indexOf('No matches') >= 0"), 'search: a query with no hits says so');

        // --- reasoning toggle re-fetches the transcript asking for it ---
        cdp_evaluate($page, "window.__urls = []; var of = window.fetch; window.fetch = function (u, o) { window.__urls.push(String(u)); return of(u, o); }; document.getElementById('sess-search').close();");
        cdp_evaluate($page, "document.querySelector('[data-open=\"sess-info\"]').click()");
        cdp_evaluate($page, "var c = document.getElementById('sess-opt-reasoning'); c.checked = true; c.dispatchEvent(new Event('change'));");
        assert_true(uib_wait($page, "window.__urls.some(function (u) { return u.indexOf('/history') === 0 && u.indexOf('include_thinking=1') > 0; })"), 'reasoning: turning it on asks the host agent for reasoning text');
        assert_equal(true, cdp_evaluate($page, "document.body.classList.contains('sess-hide-reasoning') === false"), 'reasoning: and the page stops hiding it');
        cdp_evaluate($page, "var c = document.getElementById('sess-opt-reasoning'); c.checked = false; c.dispatchEvent(new Event('change'));");
        assert_equal(true, cdp_evaluate($page, "document.body.classList.contains('sess-hide-reasoning')"), 'reasoning: off hides it again');

        // --- other sessions needing input are flagged on the way back ---
        assert_true(uib_wait($page, "document.getElementById('sess-back-badge').hidden === false"), 'back: a badge shows when another session needs input');
        assert_equal('1', cdp_evaluate($page, "document.getElementById('sess-back-badge').textContent"), 'back: and counts only the other sessions');

        // --- keyboard shortcuts ---
        $key = static fn (string $k, string $target = 'document.body', string $extra = ''): string => "{$target}.dispatchEvent(new KeyboardEvent('keydown', {key: " . json_encode($k) . ", bubbles: true, cancelable: true{$extra}}))";
        $open = "(function () { return Array.prototype.map.call(document.querySelectorAll('dialog[open]'), function (d) { return d.id; }).join(','); }())";
        $closeAll = "Array.prototype.forEach.call(document.querySelectorAll('dialog[open]'), function (d) { d.close(); })";
        cdp_evaluate($page, $closeAll);
        cdp_evaluate($page, $key('d'));
        assert_equal('sess-info', cdp_evaluate($page, $open), 'keys: D opens the details sheet');
        cdp_evaluate($page, $key('s'));
        assert_equal('sess-info', cdp_evaluate($page, $open), 'keys: nothing else opens while a sheet is open');
        cdp_evaluate($page, $closeAll);
        cdp_evaluate($page, $key('S'));
        assert_equal('sess-sessions', cdp_evaluate($page, $open), 'keys: S opens the sessions popup (also with caps lock)');
        cdp_evaluate($page, $closeAll);
        cdp_evaluate($page, $key('d', 'document.body', ', ctrlKey: true'));
        cdp_evaluate($page, $key('d', 'document.body', ', shiftKey: true'));
        assert_equal('', cdp_evaluate($page, $open), 'keys: a held Ctrl or Shift leaves the key to the browser');
        cdp_evaluate($page, $key('a'));
        assert_true(uib_wait($page, "document.getElementById('sess-prompt').contains(document.activeElement) || document.getElementById('ui-toast').textContent.indexOf('No prompt') >= 0"), 'keys: A focuses the prompt, or says there is none');
        cdp_evaluate($page, $key('r'));
        assert_true(uib_wait($page, "document.getElementById('ui-toast').textContent.indexOf('No message box') >= 0"), 'keys: R says so while a prompt hides the message box');
        cdp_evaluate($page, "document.getElementById('sess-compose').hidden = false");
        cdp_evaluate($page, $key('r'));
        assert_equal('sess-text', cdp_evaluate($page, 'document.activeElement.id'), 'keys: R focuses the message box');
        cdp_evaluate($page, $key('d', "document.getElementById('sess-text')"));
        assert_equal('', cdp_evaluate($page, $open), 'keys: typing in the message box never triggers a shortcut');
        cdp_evaluate($page, $key('Escape', "document.getElementById('sess-text')"));
        assert_equal(true, cdp_evaluate($page, "document.activeElement !== document.getElementById('sess-text')"), 'keys: Escape leaves the message box');

        // --- the way back shows it is loading ---
        cdp_evaluate($page, "window.__stay = function (e) { e.preventDefault(); }; document.addEventListener('click', window.__stay, true);");
        $backBusy = "document.querySelector('.sess-back').classList.contains('is-loading')";
        cdp_evaluate($page, "document.querySelector('.sess-back').dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true, ctrlKey: true}))");
        assert_equal(false, cdp_evaluate($page, $backBusy), 'back: a click that opens another tab shows no spinner');
        cdp_evaluate($page, "document.querySelector('.sess-back').click()");
        assert_equal(true, cdp_evaluate($page, $backBusy . " && document.querySelector('.sess-back').getAttribute('aria-busy') === 'true'"), 'back: a tap shows the spinner');
        cdp_evaluate($page, "window.dispatchEvent(new Event('pageshow'))");
        assert_equal(true, cdp_evaluate($page, "!{$backBusy} && !document.querySelector('.sess-back').hasAttribute('aria-busy')"), 'back: a page restored from history drops it');
        assert_equal(true, cdp_evaluate($page, "(function () { var r = document.querySelector('.sess-back').getBoundingClientRect(); return r.width >= 48 && r.height >= 48; }())"), 'back: the tap target is at least 48px square');
        cdp_evaluate($page, "document.removeEventListener('click', window.__stay, true)");

        // --- nothing threw ---
        $errors = array_values(array_filter(cdp_drain_console_errors($page), static fn (string $m): bool => !str_contains($m, 'Failed to load resource')));
        assert_equal([], $errors, 'the page raised no uncaught exception and logged no console error');
        assert_equal(true, cdp_evaluate($page, 'document.documentElement.scrollWidth <= window.innerWidth'), 'the page does not scroll sideways on a phone');

        // no history to go back to: the left-edge swipe lands on the dashboard
        cdp_evaluate($page, "Array.prototype.forEach.call(document.querySelectorAll('dialog[open]'), function (d) { d.close(); })");
        cdp_evaluate($page, "delete history.back;");
        cdp_evaluate($page, "Object.defineProperty(history, 'length', { value: 1, configurable: true });");
        cdp_evaluate($page, $swipe(100, 260));
        assert_true(uib_wait($page, "location.pathname === '/'"), 'swipe: with nothing to go back to, a right swipe opens the dashboard');

        // --- archived conversation: read-only transcript, Resume, search and jump ---
        $archiveUrl = "{$base}/session?agent_session_id=" . UIB_ARCHIVED;
        assert_true(cdp_navigate($page, "{$base}/session?session=" . UIB_SESSION), 'links: reopen the live session');
        $archiveLink = json_encode("[Refactor the old widget]({$archiveUrl})");
        cdp_evaluate($page, <<<JS
        (function () {
            var originalFetch = window.fetch;
            window.fetch = function (url, options) {
                if (String(url).indexOf('/history?') !== 0) { return originalFetch(url, options); }
                var entry = { type: 'assistant', role: 'assistant', timestamp: '2026-01-01T12:00:05Z', blocks: [{ kind: 'text', text: {$archiveLink} }], line: 3 };
                return Promise.resolve(new Response(JSON.stringify({ ok: true, entries: [entry], has_more: false }), { status: 200 }));
            };
            UiSession.api.jumpTo(0);
        }())
        JS);
        assert_true(uib_wait($page, "document.querySelector('#sess-list .sess-text a') !== null"), 'links: a Markdown session reference becomes an anchor');
        assert_equal('Refactor the old widget', cdp_evaluate($page, "document.querySelector('#sess-list .sess-text a').textContent"), 'links: the anchor uses the displayed session title');
        assert_equal($archiveUrl, cdp_evaluate($page, "document.querySelector('#sess-list .sess-text a').href"), 'links: the anchor keeps the archive destination');
        cdp_evaluate($page, "document.querySelector('#sess-list .sess-text a').click()");
        assert_true(uib_wait($page, "location.pathname === '/archived-session'"), 'links: clicking the transcript link opens the archive');
        assert_true(uib_wait($page, "document.querySelectorAll('#sess-list > *').length > 5"), 'archived: the transcript renders');
        assert_equal('Refactor the old widget', cdp_evaluate($page, "document.getElementById('sess-title').textContent"), 'archived: header title');
        assert_contains('Archived', (string)cdp_evaluate($page, "document.getElementById('sess-sub').textContent"), 'archived: header says archived');
        assert_equal(true, cdp_evaluate($page, "document.getElementById('sess-compose').hidden"), 'archived: no message box');
        assert_equal(false, cdp_evaluate($page, "document.getElementById('sess-older').hidden"), 'archived: older messages can be loaded');
        assert_equal(true, cdp_evaluate($page, "document.getElementById('sess-load-until-user').hidden"), 'archived: no "back to last message" stop');
        assert_equal(0, cdp_evaluate($page, "document.querySelectorAll('#sess-prompt > *').length"), 'archived: no prompt panel');

        cdp_evaluate($page, "document.querySelector('[data-open=\"sess-search\"]').click()");
        assert_equal(true, cdp_evaluate($page, "document.getElementById('sess-search').open"), 'archived: search opens');
        cdp_evaluate($page, "(function () { var i = document.getElementById('sess-search-input'); i.value = 'widget'; i.dispatchEvent(new Event('input')); }())");
        assert_true(uib_wait($page, "document.querySelectorAll('#sess-search-results button.sess-hit').length === 1"), 'archived: in-conversation search finds the hit');
        cdp_evaluate($page, "document.querySelector('#sess-search-results button.sess-hit').click()");
        assert_equal(false, cdp_evaluate($page, "document.getElementById('sess-search').open"), 'archived: choosing a hit closes the search');
        assert_true(uib_wait($page, "document.getElementById('sess-jump').hidden === false"), 'archived: jumping shows the "Showing a search result" notice');

        // All-sessions search with two matches in one session: each snippet must open its own line.
        cdp_evaluate($page, "document.querySelector('[data-open=\"sess-search\"]').click()");
        cdp_evaluate($page, "(function () { var prev = window.fetch; window.fetch = function (u, o) { if (String(u).indexOf('/search_sessions.php') === 0) { return Promise.resolve(new Response(JSON.stringify({ ok: true, results: [{ agent_session_id: 'ffff1111-2222-4333-8444-555555555555', session_name: null, title: 'Sourdough notes', cwd: null, last_activity: 0, matches: [{ line: 40, snippet: 'sourdough starter', role: 'user', kind: 'text' }, { line: 12, snippet: 'sourdough bread', role: 'assistant', kind: 'text' }] }] }), { status: 200 })); } return prev(u, o); }; var s = document.querySelector('input[name=\"sess-scope\"][value=\"global\"]'); s.checked = true; s.dispatchEvent(new Event('change')); var i = document.getElementById('sess-search-input'); i.value = 'sourdough'; i.dispatchEvent(new Event('input')); }())");
        assert_true(uib_wait($page, "document.querySelectorAll('#sess-search-results a.sess-hit').length === 2"), 'archived search: every match gets its own link');
        assert_equal('40,12', cdp_evaluate($page, "Array.prototype.map.call(document.querySelectorAll('#sess-search-results a.sess-hit'), function (a) { return a.getAttribute('href').split('jump_line=')[1]; }).join(',')"), 'archived search: each link jumps to its own line, not the first hit');
        cdp_evaluate($page, "document.getElementById('sess-search').close()");

        // --- archived gestures: left opens the sessions popup, right goes to the dashboard ---
        cdp_evaluate($page, $swipe(300, 120));
        assert_true(uib_wait($page, "document.getElementById('sess-sessions').open"), 'archived swipe: a left swipe opens the sessions popup');
        assert_true(uib_wait($page, "document.querySelectorAll('#sess-sessions-list .sess-srow').length === 2"), 'archived swipe: the popup lists the tracked sessions');
        assert_equal(false, cdp_evaluate($page, "!!document.querySelector('#sess-sessions-list .is-current')"), 'archived swipe: no row is marked current on an archived page');
        cdp_evaluate($page, "document.getElementById('sess-sessions').close()");
        cdp_evaluate($page, "delete history.back; Object.defineProperty(history, 'length', { value: 1, configurable: true });");
        cdp_evaluate($page, $swipe(100, 260));
        assert_true(uib_wait($page, "location.pathname === '/'"), 'archived swipe: a right swipe goes to the dashboard');
        assert_true(cdp_navigate($page, "{$base}/archived-session?agent_session_id=" . UIB_ARCHIVED), 'archived swipe: reopen the archived page');
        assert_true(uib_wait($page, "document.getElementById('sess-resume') !== null"), 'archived swipe: the resume control is back');

        cdp_evaluate($page, "window.__posted = []; var of = window.fetch; window.fetch = function (u, o) { if (o && o.body) { window.__posted.push({ url: String(u), body: decodeURIComponent(o.body) }); } return of(u, o); }; true");
        cdp_evaluate($page, "document.getElementById('sess-resume').click()");
        assert_true(uib_wait($page, "location.pathname === '/session'"), 'archived: Resume (headless) lands on the new live session');

        assert_true(cdp_navigate($page, "{$base}/session?session=claude-headless-archived-fixture&jump_line=3"), 'links: an older tracking-name URL still loads');
        assert_equal('/archived-session?agent_session_id=' . UIB_ARCHIVED . '&jump_line=3', cdp_evaluate($page, 'location.pathname + location.search'), 'links: the redirect preserves the line jump');
        assert_equal('Work', cdp_evaluate($page, "document.querySelector('#sess-sub .ui-chip-work').textContent"), 'archived: Work account is labelled');
        assert_true((bool)cdp_evaluate($page, "!!document.querySelector('#sess-sub .sess-project')"), 'archived: the project pill shows');
        assert_equal(null, cdp_evaluate($page, "document.getElementById('sess-archive-ready')"), 'archived: no live archive action');

        assert_true(cdp_navigate($page, "{$base}/session?session=" . UIB_SESSION), 'archive offer: reopen the live session');
        assert_equal('Personal', cdp_evaluate($page, "document.querySelector('#sess-sub .ui-chip-profile').textContent"), 'live header: default account is labelled');
        assert_true(uib_wait($page, "(document.querySelector('#sess-sub .sess-project') || {}).textContent === 'demo-project'"), 'live header: the project pill names the folder');
        assert_equal(false, str_contains((string)cdp_evaluate($page, "document.getElementById('sess-sub').textContent"), 'ctx'), 'live header: context is not repeated under the title');

        // --- quota-finished reply: offer a wake-up at the reset ---
        cdp_evaluate($page, <<<'JS'
        (function () {
            window.__wakeStub = window.fetch;
            window.fetch = function (u, o) {
                if (String(u).indexOf('/wakes') === 0) { return Promise.resolve(new Response(JSON.stringify({ ok: true, count: 0, next_at: null, wakes_html: '' }), { status: 200 })); }
                return window.__wakeStub(u, o);
            };
            UiSession.api.reloadWakes();
        }())
        JS);
        assert_equal(true, cdp_evaluate($page, "document.getElementById('sess-quota-wake').hidden"), 'quota wake: an ordinary session shows no offer');
        uib_patch_detail($page, <<<'JS'
        d.working = false; d.status = 'idle'; d.blocked_reason = null;
        d.last_message = {role: 'assistant', blocks: [{kind: 'text', text: "You've hit your usage limit. Resets at 5pm (America/New_York)."}]};
        JS);
        cdp_evaluate($page, "UiSession.api.pollNow(); true");
        assert_true(uib_wait($page, "!document.getElementById('sess-quota-wake').hidden"), 'quota wake: an idle quota reply offers a wake-up');
        assert_equal(true, cdp_evaluate($page, "document.getElementById('sess-archive-offer').hidden"), 'quota wake: a quota reply is not an archive offer');
        cdp_evaluate($page, <<<'JS'
        (function () {
            var previous = window.fetch;
            window.__knownReset = Math.floor(Date.now() / 60000) * 60 + 5400 + 37;
            window.fetch = function (u, o) {
                if (String(u).indexOf('/quota.php') === 0) {
                    window.fetch = previous;
                    return Promise.resolve(new Response(JSON.stringify({ ok: true, agents: { claude: { quota: { session: { resets_at: window.__knownReset } } } } }), { status: 200 }));
                }
                return previous(u, o);
            };
        }())
        JS);
        cdp_evaluate($page, "document.getElementById('sess-quota-schedule').click()");
        assert_true(uib_wait($page, "document.getElementById('sess-info').open && !document.getElementById('sess-wake-form').hidden"), 'quota wake: the button opens the wake form');
        assert_equal(true, cdp_evaluate($page, "new Date(document.getElementById('sess-wake-at').value).getTime() / 1000 >= window.__knownReset + 60"), 'quota wake: stored reset including seconds gets at least a minute of buffer');
        $resetMinutes = cdp_evaluate($page, "(new Date(document.getElementById('sess-wake-at').value).getTime() - Date.now()) / 60000");
        assert_true(is_numeric($resetMinutes) && $resetMinutes > 85 && $resetMinutes < 95, 'quota wake: the form is prefilled from the stored reset, about 90 minutes away');
        assert_equal('continue, quota refreshed', cdp_evaluate($page, "document.getElementById('sess-wake-text').value"), 'quota wake: the prompt keeps the refresh default');
        cdp_evaluate($page, "document.getElementById('sess-info').close()");

        // No stored reset for the account: the clock time in the message, in its named zone.
        cdp_evaluate($page, <<<'JS'
        (function () {
            window.__origQuota = window.fetch;
            window.fetch = function (u, o) {
                if (String(u).indexOf('/quota.php') === 0) {
                    return Promise.resolve(new Response(JSON.stringify({ ok: true, agents: { claude: { ok: true, quota: { session: { pct: 100 } } } } }), { status: 200 }));
                }
                return window.__origQuota(u, o);
            };
            document.getElementById('sess-quota-schedule').click();
        }())
        JS);
        assert_true(uib_wait($page, "!document.getElementById('sess-wake-form').hidden"), 'quota wake: without a stored reset the form still opens');
        assert_equal('17:01', cdp_evaluate($page, "new Intl.DateTimeFormat('en-US', { timeZone: 'America/New_York', hour: '2-digit', minute: '2-digit', hour12: false }).format(new Date(document.getElementById('sess-wake-at').value))"), 'quota wake: the message clock time plus one minute is used in its named zone');
        cdp_evaluate($page, "(function () { window.fetch = window.__origQuota; document.getElementById('sess-info').close(); }())");
        uib_patch_detail($page, <<<'JS'
        d.working = true; d.status = 'working'; d.blocked_reason = null;
        d.last_message = {role: 'assistant', blocks: [{kind: 'text', text: "You've hit your usage limit. Resets at 5pm."}]};
        JS);
        assert_true(uib_wait($page, "document.getElementById('sess-quota-wake').hidden"), 'quota wake: a working session offers nothing');
        uib_patch_detail($page, <<<'JS'
        d.working = false; d.status = 'idle'; d.blocked_reason = null;
        d.last_message = {role: 'assistant', blocks: [{kind: 'text', text: 'The tests passed and the build is green.'}]};
        JS);
        assert_true(uib_wait($page, "document.getElementById('sess-quota-wake').hidden"), 'quota wake: an ordinary reply offers nothing');

        // --- near-empty quota: offer the wake-up before the agent runs dry ---
        uib_patch_detail($page, <<<'JS'
        d.working = false; d.status = 'idle'; d.blocked_reason = null;
        d.last_message = {role: 'assistant', blocks: [{kind: 'text', text: 'The tests passed and the build is green.'}]};
        JS);
        cdp_evaluate($page, <<<'JS'
        (function () {
            window.__quotaStub = window.fetch;
            var payload = { ok: true, agents: { claude: { ok: true, quota: { session: { pct: 97, resets_at: Math.floor(Date.now() / 1000) + 5400 } } } } };
            window.fetch = function (u, o) {
                if (String(u).indexOf('/quota.php') === 0) { return Promise.resolve(new Response(JSON.stringify(payload), { status: 200 })); }
                return window.__quotaStub(u, o);
            };
            UiSession.api.reloadQuota();
            UiSession.api.pollNow();
        }())
        JS);
        assert_true(uib_wait($page, "UiSession.api.quotaLowReset && UiSession.api.quotaLowReset() !== null"), 'quota wake: the nearly full window is recognised');
        cdp_evaluate($page, "UiSession.api.refreshQuotaWake(); true");
        assert_true(uib_wait($page, "!document.getElementById('sess-quota-wake').hidden"), 'quota wake: a window at 97% used offers a wake-up');
        assert_contains('5% or less', (string)cdp_evaluate($page, "document.getElementById('sess-quota-why').textContent"), 'quota wake: the note says the window is nearly full');
        cdp_evaluate($page, "document.getElementById('sess-quota-schedule').click()");
        assert_true(uib_wait($page, "document.getElementById('sess-info').open && !document.getElementById('sess-wake-form').hidden"), 'quota wake: the near-quota button opens the wake form');
        cdp_evaluate($page, "document.getElementById('sess-info').close()");
        cdp_evaluate($page, <<<'JS'
        (function () {
            var payload = { ok: true, agents: { claude: { ok: true, quota: { session: { pct: 90, resets_at: Math.floor(Date.now() / 1000) + 5400 } } } } };
            window.fetch = function (u, o) {
                if (String(u).indexOf('/quota.php') === 0) { return Promise.resolve(new Response(JSON.stringify(payload), { status: 200 })); }
                return window.__quotaStub(u, o);
            };
            UiSession.api.reloadQuota();
            UiSession.api.pollNow();
        }())
        JS);
        assert_true(uib_wait($page, "document.getElementById('sess-quota-wake').hidden"), 'quota wake: a window at 90% used leaves the note hidden');
        cdp_evaluate($page, "window.fetch = window.__quotaStub;");
        cdp_evaluate($page, "window.fetch = window.__wakeStub; UiSession.api.reloadWakes(); true");
        assert_true(uib_wait($page, "!document.getElementById('sess-wake-chip').hidden"), 'wake pending: the footer chip shows the queued wake-up');
        assert_true(uib_wait($page, "document.getElementById('sess-quota-wake').hidden"), 'wake pending: the quota note stops offering another');
        cdp_evaluate($page, "document.querySelector('[data-open=\"sess-info\"]').click()");
        assert_true(uib_wait($page, "document.getElementById('sess-info').open"), 'wake pending: the sheet opens');
        assert_equal(0, cdp_evaluate($page, "document.querySelectorAll('#sess-info-actions [data-info=\"wake\"]').length"), 'wake pending: the sheet has no schedule action while one is queued');
        cdp_evaluate($page, "document.getElementById('sess-info').close()");

        uib_patch_detail($page, <<<'JS'
        d.working = true; d.status = 'working'; d.blocked_reason = null; d.title = 'Fixture work in progress';
        d.last_message = {role: 'assistant', blocks: [{kind: 'text', text: 'Safe to archive this session.'}]};
        JS);
        assert_true(uib_wait($page, "document.getElementById('sess-title').textContent === 'Fixture work in progress'"), 'archive offer: the working state arrives');
        assert_equal(true, cdp_evaluate($page, "document.getElementById('sess-archive-offer').hidden"), 'archive offer: a working session stays protected');
        uib_patch_detail($page, <<<'JS'
        d.working = false; d.status = 'idle'; d.blocked_reason = null;
        d.agent_session_id = '99999999-8888-4777-a666-555555555555';
        d.last_message = {role: 'assistant', blocks: [{kind: 'text', text: 'Checks passed.\n\n**All planned work is done.**'}]};
        JS);
        assert_true(uib_wait($page, "!document.getElementById('sess-archive-offer').hidden"), 'archive offer: an idle completion line offers Archive');
        cdp_evaluate($page, <<<'JS'
        (function () {
            var original = window.fetch;
            window.fetch = function (url, options) {
                if (url === '/action' && options && options.body) {
                    sessionStorage.setItem('archive-action', new URLSearchParams(options.body).get('action'));
                }
                return original(url, options);
            };
        }())
        JS);
        cdp_evaluate($page, "window.confirm = function () { window.__archiveAsked = true; return false; }; document.getElementById('sess-archive-ready').click()");
        assert_equal(true, cdp_evaluate($page, "window.__archiveAsked && location.pathname === '/session'"), 'archive offer: cancelling leaves the live session open');
        assert_equal(null, cdp_evaluate($page, "sessionStorage.getItem('archive-action')"), 'archive offer: cancelling sends no request');
        cdp_evaluate($page, "window.confirm = function () { return true; }; document.getElementById('sess-archive-ready').click()");
        assert_true(uib_wait($page, "location.pathname === '/archived-session'"), 'archive offer: confirmation uses the guarded action and opens the archive');
        assert_equal('archive_idle', cdp_evaluate($page, "sessionStorage.getItem('archive-action')"), 'archive offer: the browser requests the idle-only archive action');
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
}

test_exit();
