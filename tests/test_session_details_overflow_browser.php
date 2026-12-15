<?php
declare(strict_types=1);

// Canned session, oversized unbroken task/title/path text, real browser touch and mouse scrolling.
require __DIR__ . '/lib/assert.php';
require __DIR__ . '/lib/harness.php';
require __DIR__ . '/lib/free_port.php';
require __DIR__ . '/lib/cdp.php';

function so_wait(array &$page, string $expression): bool
{
    $until = microtime(true) + 8;
    do { if (cdp_evaluate($page, $expression) === true) { return true; } usleep(100000); } while (microtime(true) < $until);
    return false;
}

$socket = sys_get_temp_dir() . '/sessioneer-overflow-' . getmypid() . '.sock';
$harness = start_harness(['env', 'SESSIONEER_CANNED_INBOX=1', 'php', __DIR__ . '/fixtures/canned_agent.php'], $socket);
$port = test_free_port();
$server = proc_open(['php', '-S', "127.0.0.1:{$port}", '-t', dirname(__DIR__) . '/public', dirname(__DIR__) . '/public/index.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, array_merge(getenv(), ['SESSIONEER_AGENT_SOCKET' => $socket]));
$browser = null; $page = null;
try {
    $chrome = cdp_find_chrome();
    if ($chrome === null) { echo "  SKIP: no headless browser found\n"; test_exit(); }
    $browser = cdp_launch($chrome); $page = cdp_open_page($browser);
    assert_true(cdp_set_viewport($page, 390, 844, 1.0, true), 'phone viewport');
    assert_true(cdp_navigate($page, "http://127.0.0.1:{$port}/session?session=cc-20260101-1200"), 'session loads');
    assert_true(so_wait($page, "!!window.UiSession && !!UiSession.api.detail()"), 'detail is ready');
    cdp_evaluate($page, <<<'JS'
    (function () {
      var long = Array(401).join('x');
      function fixture(d) {
        d.title = 'Session ' + long; d.workdir = '/home/test/' + long;
        d.dibs = {issueId:10,title:long,state:'OPEN',parent:{id:5,title:long},siblings:[],taskUrlTemplate:'https://example.invalid/{id}'};
        for (var i = 0; i < 14; i++) d.dibs.siblings.push({id:100+i,title:'Step '+i+' '+long,state:'OPEN',holders:[]});
      }
      window.fixtureDetail = fixture;
      var originalFetch = window.fetch;
      window.fetch = function (u,o) { return originalFetch(u,o).then(function(r) {
        if (String(u).indexOf('/session_detail.php') !== 0) return r;
        return r.json().then(function(d){ fixture(d); return new Response(JSON.stringify(d), {status:200}); });
      }); };
    }())
    JS);
    cdp_evaluate($page, 'UiSession.api.pollNow(); true');
    $ready = so_wait($page, "!!window.UiSession && !!UiSession.api.detail() && !!UiSession.api.detail().dibs");
    assert_true($ready, 'fixture detail is ready');
    if (! $ready) { throw new RuntimeException('Fixture did not reach session detail: ' . json_encode([cdp_evaluate($page, "({fixture:typeof window.fixtureDetail, detail:typeof window.UiSession, fetch:String(window.fetch).slice(0,80)})"), cdp_drain_console_errors($page)])); }
    cdp_evaluate($page, "document.querySelector('[data-open=\"sess-info\"]').click(); true");
    assert_true(so_wait($page, "document.getElementById('sess-info').open && !!document.querySelector('#sess-info .sess-dibs')"), 'large details with Dibs opens');
    foreach (['phone' => [390, 844, true], 'desktop' => [1440, 900, false]] as $label => [$width, $height, $mobile]) {
        assert_true(cdp_set_viewport($page, $width, $height, 1.0, $mobile), "{$label} viewport set");
        usleep(300000);
        assert_true((bool)cdp_evaluate($page, "(function(){var d=document.querySelector('#sess-info .sess-dibs'), name=document.querySelector('#sess-info-body'); return !!d && d.querySelectorAll('li').length===14 && name.textContent.indexOf('xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx')>=0;}())"), "{$label}: oversized fixture remains rendered");
        $geometry = cdp_evaluate($page, <<<'JS'
        (function () { var d=document.getElementById('sess-info'), b=d.querySelector('.ui-sheet-body'), r=d.getBoundingClientRect(), close=d.querySelector('[data-close]').getBoundingClientRect(); return {left:r.left,right:r.right,top:r.top,bottom:r.bottom,width:innerWidth,height:innerHeight,scroll:b.scrollWidth,client:b.clientWidth,overflow:b.scrollHeight>b.clientHeight,close:close.right<=innerWidth && close.left>=0 && close.top>=0 && close.bottom<=innerHeight}; }())
        JS);
        if (!is_array($geometry)) { throw new RuntimeException("{$label}: could not read popup geometry"); }
        assert_true($geometry['left'] >= 0 && $geometry['right'] <= $geometry['width'] && $geometry['top'] >= 0 && $geometry['bottom'] <= $geometry['height'], "{$label}: dialog fits viewport");
        assert_true($geometry['scroll'] <= $geometry['client'] + 1, "{$label}: content has no horizontal overflow");
        assert_true($geometry['overflow'], "{$label}: oversized content has vertical scrolling");
        assert_true($geometry['close'], "{$label}: close control is in viewport");
        assert_true((bool)cdp_evaluate($page, "(function(){var buttons=document.querySelectorAll('#sess-info-body [data-info=copy]'); return buttons.length > 1 && Array.prototype.every.call(buttons, function(b){ var r=b.getBoundingClientRect(), range=document.createRange(), line=parseFloat(getComputedStyle(b).lineHeight); range.selectNodeContents(b); var rects=range.getClientRects(); return r.width >= 40 && rects.length === 1 && rects[0].height <= line + 5; });}())"), "{$label}: all copy buttons remain readable on one line");
        if ($mobile) {
            $box = cdp_evaluate($page, "(function(){var r=document.querySelector('#sess-info .ui-sheet-body').getBoundingClientRect();return {x:Math.round(r.left+r.width/2),y:Math.round(r.top+r.height*0.75),end:Math.round(r.top+r.height*0.3)};}())");
            cdp_call($page, 'Input.dispatchTouchEvent', ['type' => 'touchStart', 'touchPoints' => [['x' => $box['x'], 'y' => $box['y']]]]);
            for ($i = 1; $i <= 8; $i++) { cdp_call($page, 'Input.dispatchTouchEvent', ['type' => 'touchMove', 'touchPoints' => [['x' => $box['x'], 'y' => (int)round($box['y'] + ($box['end'] - $box['y']) * $i / 8)]]]); usleep(30000); }
            cdp_call($page, 'Input.dispatchTouchEvent', ['type' => 'touchEnd', 'touchPoints' => []]);
            usleep(400000);
            assert_true((float)cdp_evaluate($page, "document.querySelector('#sess-info .ui-sheet-body').scrollTop") > 0, 'phone: real touch swipe scrolls the details');
        } else {
            cdp_evaluate($page, "document.querySelector('#sess-info .ui-sheet-body').scrollTop = 0");
            assert_true(so_wait($page, "document.querySelector('#sess-info .ui-sheet-body').scrollTop === 0"), 'desktop: scroll position reset before wheel');
            $point = cdp_evaluate($page, "(function(){var r=document.querySelector('#sess-info .ui-sheet-body').getBoundingClientRect();return {x:Math.round(r.left+r.width/2),y:Math.round(r.top+r.height/2)};}())");
            cdp_call($page, 'Input.dispatchMouseEvent', ['type' => 'mouseWheel', 'x' => $point['x'], 'y' => $point['y'], 'deltaX' => 0, 'deltaY' => 500]);
            assert_true(so_wait($page, "document.querySelector('#sess-info .ui-sheet-body').scrollTop > 0"), 'desktop: mouse wheel scrolls the details');
        }
        assert_true((bool)cdp_evaluate($page, "document.getElementById('sess-info').open"), "{$label}: scrolling keeps the popup open");
    }
    cdp_set_viewport($page, 390, 844, 1.0, true);
    cdp_evaluate($page, "document.getElementById('sess-info').close(); window.fixtureDetail(UiSession.api.detail()); document.querySelector('[data-open=\"sess-info\"]').click(); true");
    assert_true(so_wait($page, "!!document.querySelector('#sess-info .sess-dibs h3')"), 'oversized Dibs content is present before swipe checks');
    cdp_evaluate($page, <<<'JS'
    (function () {
      var body = document.querySelector('#sess-info .ui-sheet-body');
      body.scrollTop = 0;
      var scroller = document.createElement('div');
      scroller.id = 'fixture-horizontal'; scroller.style.cssText = 'width:120px;overflow-x:auto';
      scroller.innerHTML = '<div style="width:600px">horizontal fixture</div>'; body.appendChild(scroller);
      window.fixtureSwipe = function (el, from, to) {
        function send(type, x) { var t = new Touch({identifier:9,target:el,clientX:x,clientY:300}); el.dispatchEvent(new TouchEvent(type,{touches:type === 'touchend' ? [] : [t],changedTouches:[t],bubbles:true})); }
        send('touchstart', from); send('touchend', to);
      };
      window.fixtureSwipe(scroller.firstChild, 100, 220); return true;
    }())
    JS);
    assert_true((bool)cdp_evaluate($page, "document.getElementById('sess-info').open"), 'horizontal scroller retains its own swipe');
    cdp_evaluate($page, "window.fixtureSwipe(document.querySelector('#sess-info .sess-dibs h3'), 100, 260); true");
    assert_true((bool)cdp_evaluate($page, "!document.getElementById('sess-info').open"), 'right swipe on details closes the popup');
} finally {
    if ($page !== null) { cdp_close_page($page); }
    if ($browser !== null) { cdp_shutdown($browser); }
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    stop_harness($harness, $socket);
}
test_exit();
