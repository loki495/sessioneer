<?php
declare(strict_types=1);
require __DIR__ . '/lib/assert.php';
require __DIR__ . '/lib/harness.php';
require __DIR__ . '/lib/free_port.php';
require __DIR__ . '/lib/cdp.php';
require __DIR__ . '/../vendor/autoload.php';

function dc_wait(array &$page, string $expression): bool
{
    $until = microtime(true) + 8;
    do { if (cdp_evaluate($page, $expression) === true) { return true; } usleep(100000); } while (microtime(true) < $until);
    return false;
}
$socket = sys_get_temp_dir() . '/sessioneer-dibs-chips-browser-' . getmypid() . '.sock';
$harness = start_harness(['env', 'SESSIONEER_CANNED_INBOX=1', 'php', __DIR__ . '/fixtures/canned_agent.php'], $socket);
$port = test_free_port();
$server = proc_open(['php', '-S', "127.0.0.1:{$port}", '-t', dirname(__DIR__) . '/public', dirname(__DIR__) . '/public/index.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, array_merge(getenv(), ['SESSIONEER_AGENT_SOCKET' => $socket]));
$browser = null; $page = null;
try {
    $chrome = cdp_find_chrome();
    if ($chrome === null) { throw new RuntimeException('Chrome required for viewport acceptance'); }
    $browser = cdp_launch($chrome); $page = cdp_open_page($browser);
    assert_true(cdp_set_viewport($page, 390, 844, 1.0, true), 'phone viewport');
    assert_true(cdp_navigate($page, "http://127.0.0.1:{$port}/"), 'dashboard opens');
    $card = \App\Views\UiView::sessions_html([['name' => 'fixture-session', 'title' => 'Fixture session', 'inbox' => ['bucket' => 'idle']]], 'fixture', [], 'https://example.invalid/tasks/{id}', ['fixture-session' => ['issueId' => 10, 'parentId' => 5, 'otherCount' => 1]]);
    cdp_evaluate($page, 'document.getElementById("ui-sessions").innerHTML = ' . json_encode($card) . '; document.getElementById("ui-sessions").hidden = false; true');
    assert_true(dc_wait($page, "!!document.querySelector('#ui-sessions .ui-chip-dibs')"), 'dashboard card displays the Dibs chip');
    assert_contains('task 10', (string)cdp_evaluate($page, "document.querySelector('#ui-sessions .ui-chip-dibs').textContent"), 'dashboard chip shows task');
    assert_true((bool)cdp_evaluate($page, "document.querySelector('#ui-sessions .ui-chip-dibs').getBoundingClientRect().right <= innerWidth"), 'dashboard chip fits phone');
    if (getenv('SESSIONEER_UI_SCREENSHOTS') === '1') { file_put_contents('/tmp/sessioneer-2872-dashboard-phone.png', cdp_screenshot($page)); }
    assert_true(cdp_set_viewport($page, 1440, 900, 1.0, false), 'dashboard desktop viewport');
    assert_true((bool)cdp_evaluate($page, "document.querySelector('#ui-sessions .ui-chip-dibs').getBoundingClientRect().right <= innerWidth"), 'dashboard chip fits desktop');
    if (getenv('SESSIONEER_UI_SCREENSHOTS') === '1') { file_put_contents('/tmp/sessioneer-2872-dashboard-desktop.png', cdp_screenshot($page)); }
    assert_true(cdp_set_viewport($page, 390, 844, 1.0, true), 'restore phone viewport');
    assert_true(cdp_navigate($page, "http://127.0.0.1:{$port}/session?session=cc-20260101-1200"), 'session page opens');
    assert_true(dc_wait($page, "!!window.UiSession && !!UiSession.api.detail()"), 'session detail loaded');
    cdp_evaluate($page, <<<'JS'
    (function () {
      var old = window.fetch;
      window.fetch = function (u,o) { return old(u,o).then(function (r) {
        if (String(u).indexOf('/sessions_list.php') !== 0) return r;
        return r.json().then(function (d) { d.sessions.forEach(function (row) { row.dibs = {issueId: 10, state:'OPEN', agentName:'codex:x:conv-a', displayAlive:true}; }); return new Response(JSON.stringify(d), {status:200}); });
      }); };
      document.querySelector('[data-open="sess-sessions"]').click(); return true;
    }())
    JS);
    assert_true(dc_wait($page, "!!document.querySelector('#sess-sessions-list .ui-chip-dibs')"), 'session row renders a Dibs chip');
    assert_contains('task 10', (string)cdp_evaluate($page, "document.querySelector('#sess-sessions-list .ui-chip-dibs').textContent"), 'chip shows task');
    assert_true((bool)cdp_evaluate($page, "document.querySelector('#sess-sessions').getBoundingClientRect().width <= innerWidth"), 'popup fits phone width');
    if (getenv('SESSIONEER_UI_SCREENSHOTS') === '1') { file_put_contents('/tmp/sessioneer-2872-sidebar-phone.png', cdp_screenshot($page)); }
    assert_true(cdp_set_viewport($page, 1440, 900, 1.0, false), 'desktop viewport');
    assert_true((bool)cdp_evaluate($page, "document.querySelector('#sess-sessions .ui-chip-dibs').getBoundingClientRect().right <= innerWidth"), 'chip fits desktop width');
    if (getenv('SESSIONEER_UI_SCREENSHOTS') === '1') { file_put_contents('/tmp/sessioneer-2872-sidebar-desktop.png', cdp_screenshot($page)); }
} finally {
    if ($page !== null) { cdp_close_page($page); }
    if ($browser !== null) { cdp_shutdown($browser); }
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    stop_harness($harness, $socket);
}
test_exit();
