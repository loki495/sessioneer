<?php
declare(strict_types=1);

// Real browser with a canned host: details are rendered safely at phone and desktop sizes.
require __DIR__ . '/lib/assert.php';
require __DIR__ . '/lib/harness.php';
require __DIR__ . '/lib/free_port.php';
require __DIR__ . '/lib/cdp.php';

function dl_wait(array &$page, string $expression): bool
{
    $deadline = microtime(true) + 8;
    do {
        if (cdp_evaluate($page, $expression) === true) { return true; }
        usleep(100000);
    } while (microtime(true) < $deadline);
    return false;
}

$socket = sys_get_temp_dir() . '/sessioneer-dibs-browser-' . getmypid() . '.sock';
$harness = start_harness(['env', 'SESSIONEER_CANNED_INBOX=1', 'php', __DIR__ . '/fixtures/canned_agent.php'], $socket);
$port = test_free_port();
$server = proc_open(['php', '-S', "127.0.0.1:{$port}", '-t', dirname(__DIR__) . '/public', dirname(__DIR__) . '/public/index.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, array_merge(getenv(), ['SESSIONEER_AGENT_SOCKET' => $socket]));
$browser = null;
$page = null;
try {
    $chrome = cdp_find_chrome();
    if ($chrome === null) { throw new RuntimeException('Chrome is required for Dibs popup acceptance'); }
    $browser = cdp_launch($chrome);
    $page = cdp_open_page($browser);
    foreach ([[390, 844, true], [1440, 900, false]] as $index => [$width, $height, $mobile]) {
        assert_true(cdp_set_viewport($page, $width, $height, 1.0, $mobile), "viewport {$width}x{$height}");
        if ($index > 0) {
            assert_true((bool)cdp_evaluate($page, "document.getElementById('sess-info').getBoundingClientRect().width <= window.innerWidth"), 'popup fits desktop viewport');
            assert_contains('Sibling fixture', (string)cdp_evaluate($page, "document.getElementById('sess-info-body').textContent"), 'desktop retains sibling details');
            continue;
        }
        assert_true(cdp_navigate($page, "http://127.0.0.1:{$port}/session?session=cc-20260101-1200"), 'session page opens');
        assert_true(dl_wait($page, "!!window.UiSession && !!UiSession.api.detail()"), 'detail loads');
        cdp_evaluate($page, <<<'JS'
        (function () {
          var old = window.fetch;
          window.fetch = function (u, o) {
            return old(u, o).then(function (r) {
              if (String(u).indexOf('/session_detail.php') !== 0) return r;
              return r.json().then(function (d) {
                d.dibs = {issueId:10,title:'Task <img src=x onerror=alert(1)>',state:'OPEN',holders:[{agentName:'codex:x:task',session:'task-session',isCurrent:false}],parent:{id:5,title:'Plan fixture',holders:[{agentName:'codex:x:plan',session:'plan-session',isCurrent:false}]},siblings:[{id:11,title:'Sibling fixture',state:'CLOSED',holders:[{agentName:'claude:x:other',session:'other-session',isCurrent:false}]}],agentName:'codex:x:task',taskUrlTemplate:'https://example.invalid/tasks/{id}'};
                return new Response(JSON.stringify(d), {status:200});
              });
            });
          };
          UiSession.api.pollNow(); return true;
        }())
        JS);
        assert_true(dl_wait($page, "UiSession.api.detail().dibs && UiSession.api.detail().dibs.issueId === 10"), 'new detail reaches the page');
        cdp_evaluate($page, "document.querySelector('[data-open=\"sess-info\"]').click(); true");
        assert_true(dl_wait($page, "document.getElementById('sess-info').open"), 'details popup opens');
        $body = (string)cdp_evaluate($page, "document.getElementById('sess-info-body').textContent");
        foreach (['Task', 'task-session', 'Plan fixture', 'plan-session', 'Sibling fixture', 'CLOSED', 'other-session'] as $text) { assert_contains($text, $body, "popup shows {$text}"); }
        assert_equal(0, cdp_evaluate($page, "document.querySelectorAll('#sess-info-body img').length"), 'task title is text, not HTML');
        assert_true((bool)cdp_evaluate($page, "Array.prototype.some.call(document.querySelectorAll('#sess-info-body a'), function(a){ return a.href.indexOf('other-session') >= 0; })"), 'holder links to its session');
        assert_true((bool)cdp_evaluate($page, "document.getElementById('sess-info').getBoundingClientRect().width <= window.innerWidth"), 'popup fits viewport width');
    }
} finally {
    if ($page !== null) { cdp_close_page($page); }
    if ($browser !== null) { cdp_shutdown($browser); }
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    stop_harness($harness, $socket);
}
test_exit();
