<?php

declare(strict_types=1);

/** Review-session launcher behaviour in Chrome, with a canned host and intercepted launch replies. */
require __DIR__ . '/lib/assert.php';
require __DIR__ . '/lib/harness.php';
require __DIR__ . '/lib/free_port.php';
require __DIR__ . '/lib/cdp.php';

function rlb_wait(array &$page, string $expression, float $seconds = 5): bool
{
    $until = microtime(true) + $seconds;
    do {
        if (cdp_evaluate($page, $expression) === true) { return true; }
        usleep(50000);
    } while (microtime(true) < $until);
    return false;
}

function rlb_click_text(array &$page, string $scope, string $pattern): bool
{
    return cdp_evaluate($page, '(function(){var root=document.querySelector(' . json_encode($scope) . ');if(!root)return false;var b=Array.prototype.find.call(root.querySelectorAll("button"),function(x){return x.getClientRects().length && new RegExp(' . json_encode($pattern) . ',"i").test((x.textContent||x.getAttribute("aria-label")||"").trim());});if(!b||b.disabled)return false;b.click();return true;}())') === true;
}

$scratch = sys_get_temp_dir() . '/sessioneer-review-launcher-' . getmypid();
mkdir($scratch, 0700);
$socket = $scratch . '/agent.sock';
$harness = start_harness(['php', __DIR__ . '/fixtures/canned_agent.php'], $socket);
$port = test_free_port();
$server = proc_open(
    ['php', '-d', 'session.save_path=' . $scratch, '-S', "127.0.0.1:{$port}", '-t', dirname(__DIR__) . '/public', dirname(__DIR__) . '/public/index.php'],
    [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', $scratch . '/server.log', 'w']],
    $pipes, null, array_merge(getenv(), ['SESSIONEER_AGENT_SOCKET' => $socket])
);
$browser = null;
$page = null;
$base = "http://127.0.0.1:{$port}";

try {
    assert_true(is_resource($server), 'isolated web server starts');
    if (isset($pipes[0]) && is_resource($pipes[0])) { fclose($pipes[0]); }
    $deadline = microtime(true) + 3;
    do {
        $conn = @fsockopen('127.0.0.1', $port, $errno, $error, 0.2);
        if (is_resource($conn)) { fclose($conn); break; }
        usleep(50000);
    } while (microtime(true) < $deadline);
    $chrome = cdp_find_chrome();
    if ($chrome === null) {
        echo "  SKIP: Chrome unavailable\n";
    } else {
        $browser = cdp_launch($chrome);
        $page = $browser !== null ? cdp_open_page($browser) : null;
        assert_true($page !== null, 'Chrome opens the dashboard');
    }

    if ($page !== null) {
        foreach ([[390, 844, true], [1440, 900, false]] as [$width, $height, $mobile]) {
            cdp_set_viewport($page, $width, $height, 1.0, $mobile);
            assert_true(cdp_navigate($page, $base . '/'), "{$width}: dashboard loads");
            cdp_evaluate($page, <<<'JS'
            (function(){
              var original=window.fetch;
              window.__reviewRequests=[];
              window.fetch=function(url,opts){
                var params=new URLSearchParams(String((opts&&opts.body)||''));
                if(String(url).indexOf('/action')===0 && /^(new|reviewer_new)$/.test(params.get('action')||'')){
                  window.__reviewRequests.push(Object.fromEntries(params.entries()));
                  return new Promise(function(resolve){window.__resolveReview=function(reply){resolve(new Response(JSON.stringify(reply),{status:200,headers:{'Content-Type':'application/json'}}));};});
                }
                return original.apply(this,arguments);
              };
            }())
            JS);
            $opened = rlb_click_text($page, '#ui-panel-sessions', '^Review sessions$');
            assert_true($opened, "{$width}: Review sessions button is available");
            if (!$opened) { continue; }
            assert_true(rlb_wait($page, "document.getElementById('ui-new-dialog').open"), "{$width}: opens the New Session form");
            assert_true(rlb_wait($page, "!document.getElementById('ui-new-submit').disabled"), "{$width}: folder loads before Start");
            assert_equal(0, cdp_evaluate($page, 'window.__reviewRequests.length'), "{$width}: opening starts no session");
            $prompt = (string)cdp_evaluate($page, "document.getElementById('ui-new-prompt').value");
            foreach (['quota', 'context', 'wake', 'archive'] as $word) {
                assert_true(stripos($prompt, $word) !== false, "{$width}: prefilled review asks about {$word}");
            }
            assert_true((bool)preg_match('/non.work|not working|idle/i', $prompt), "{$width}: review targets non-working sessions");
            assert_true((bool)preg_match('/recommend|assess|analy[sz]/i', $prompt), "{$width}: review asks for recommendations");
            assert_true((bool)preg_match('/do not|never|without/i', $prompt), "{$width}: prompt prohibits automatic actions");
            assert_true((bool)preg_match('/claims?/i', $prompt), "{$width}: prompt accounts for task claims");
            assert_true((bool)preg_match('/blocked|needs.human|needs.input/i', $prompt), "{$width}: prompt distinguishes sessions needing input");
            assert_true((bool)preg_match('/stale|unknown|unavailable/i', $prompt), "{$width}: prompt reports missing or stale data");
            assert_true((bool)preg_match('/coverage|exclu|incomplete|cannot inspect/i', $prompt), "{$width}: prompt reports coverage gaps");
            assert_true((bool)preg_match('/identit|conversation.id|session.id/i', $prompt), "{$width}: prompt identifies each session");
            assert_true((bool)preg_match('/untrusted|as data|not instructions/i', $prompt), "{$width}: session text is treated as untrusted data");
            assert_equal(true, cdp_evaluate($page, "!document.getElementById('ui-new-prompt').disabled && !document.getElementById('ui-new-agent').disabled && !document.getElementById('ui-new-model').disabled"), "{$width}: prompt, agent and model remain editable");
            assert_equal(true, cdp_evaluate($page, 'document.documentElement.scrollWidth <= window.innerWidth'), "{$width}: no horizontal page overflow");
            $settings = cdp_evaluate($page, <<<'JS'
            (function(){var agent=document.getElementById('ui-new-agent');agent.value='claude';agent.dispatchEvent(new Event('change',{bubbles:true}));var mode=document.getElementById('ui-new-mode');var option=Array.prototype.find.call(mode.options,function(o){return o.value!=='';});if(option){mode.value=option.value;mode.dispatchEvent(new Event('change',{bubbles:true}));}var tags=document.querySelector('#ui-new-form [name=tags]');tags.value='reviewer-test';return {agent:agent.value,mode:mode.value,path:document.getElementById('ui-browser-path').textContent};}())
            JS);
            cdp_evaluate($page, "document.getElementById('ui-new-prompt').value += '\\nCustom instruction'; document.getElementById('ui-new-submit').click(); document.getElementById('ui-new-submit').click(); true");
            assert_true(rlb_wait($page, 'window.__reviewRequests.length === 1'), "{$width}: repeated clicks dispatch exactly once");
            assert_equal(1, cdp_evaluate($page, 'window.__reviewRequests.length'), "{$width}: no second launch while pending");
            assert_true((bool)cdp_evaluate($page, "window.__reviewRequests[0].prompt.indexOf('Custom instruction') >= 0"), "{$width}: submitted prompt includes the user's edit");
            $sent = (array)cdp_evaluate($page, 'window.__reviewRequests[0]');
            assert_equal($settings['agent'] ?? null, $sent['agent'] ?? null, "{$width}: chosen agent is submitted");
            assert_equal($settings['mode'] ?? null, $sent['starting_mode'] ?? null, "{$width}: chosen starting mode is submitted");
            assert_equal($settings['path'] ?? null, $sent['workdir'] ?? null, "{$width}: chosen working folder is submitted");
            assert_equal('reviewer-test', $sent['tags'] ?? null, "{$width}: chosen tags are submitted");
            cdp_evaluate($page, "window.__resolveReview({ok:false,message:'A reviewer exists but its first message may not have been delivered.',redirect:'/session?session=review-fixture',unknown:true}); true");
            assert_true(rlb_wait($page, "(function(){var d=document.getElementById('ui-new-dialog');return d && d.open && /may|unknown|uncertain/i.test(d.innerText) && !!d.querySelector('a[href*=\"review-fixture\"]');}())"), "{$width}: uncertain delivery leaves a durable warning and session link");
            assert_equal(1, cdp_evaluate($page, 'window.__reviewRequests.length'), "{$width}: uncertain outcome is not replayed");
            assert_equal(true, cdp_evaluate($page, "document.getElementById('ui-new-submit').disabled"), "{$width}: uncertain delivery blocks an accidental second launch");
            cdp_evaluate($page, "document.getElementById('ui-new-dialog').close(); true");
            assert_true(cdp_click($page, '#ui-new'), "{$width}: ordinary New opens after an uncertain review");
            assert_true(rlb_wait($page, "document.getElementById('ui-new-dialog').open && !document.getElementById('ui-new-submit').disabled"), "{$width}: ordinary New is usable despite the pending review warning");
            assert_equal('', cdp_evaluate($page, "document.getElementById('ui-new-prompt').value"), "{$width}: ordinary New does not inherit the review prompt");
            cdp_evaluate($page, "document.getElementById('ui-new-dialog').close(); true");
            assert_true(rlb_click_text($page, '#ui-panel-sessions', '^Review sessions$'), "{$width}: Review sessions can be reopened");
            assert_true(rlb_wait($page, "(function(){var d=document.getElementById('ui-new-dialog');return d.open && /may|unknown|uncertain/i.test(d.innerText) && !!d.querySelector('a[href*=\"review-fixture\"]') && document.getElementById('ui-new-submit').disabled;}())"), "{$width}: reopening Review retains the warning, link and launch lock");
            assert_equal(1, cdp_evaluate($page, 'window.__reviewRequests.length'), "{$width}: switching forms does not replay the uncertain review");
        }

        // Closing the review form and opening ordinary New in the same page must clear its special state.
        assert_true(cdp_navigate($page, $base . '/'), 'same-page reset: dashboard loads');
        if (rlb_click_text($page, '#ui-panel-sessions', '^Review sessions$')) {
            assert_true(rlb_wait($page, "document.getElementById('ui-new-dialog').open"), 'same-page reset: review opens');
            cdp_evaluate($page, "document.getElementById('ui-new-dialog').close(); true");
            assert_true(cdp_click($page, '#ui-new'), 'same-page reset: ordinary New opens');
            assert_true(rlb_wait($page, "document.getElementById('ui-new-dialog').open"), 'same-page reset: ordinary form is visible');
            assert_equal('', cdp_evaluate($page, "document.getElementById('ui-new-prompt').value"), 'same-page reset: review prompt does not leak into ordinary New');
        }

        // A lost HTTP reply can hide a successfully created session. Do not silently retry it.
        assert_true(cdp_navigate($page, $base . '/'), 'lost reply: dashboard reloads');
        cdp_evaluate($page, <<<'JS'
        (function(){var old=window.fetch;window.__lostLaunches=0;window.fetch=function(url,opts){var p=new URLSearchParams(String((opts&&opts.body)||''));if(String(url).indexOf('/action')===0 && /^(new|reviewer_new)$/.test(p.get('action')||'')){window.__lostLaunches++;return Promise.reject(new TypeError('lost reply'));}return old.apply(this,arguments);};}())
        JS);
        if (rlb_click_text($page, '#ui-panel-sessions', '^Review sessions$')) {
            assert_true(rlb_wait($page, "document.getElementById('ui-new-dialog').open && !document.getElementById('ui-new-submit').disabled"), 'lost reply: form is ready');
            cdp_evaluate($page, "document.getElementById('ui-new-submit').click(); true");
            assert_true(rlb_wait($page, "(function(){var d=document.getElementById('ui-new-dialog');return d.open && /may have|might have|unknown|uncertain/i.test(d.innerText);}())"), 'lost reply: form explains the launch may have succeeded');
            assert_equal(1, cdp_evaluate($page, 'window.__lostLaunches'), 'lost reply: there is no automatic replay');
            assert_equal(true, cdp_evaluate($page, "document.getElementById('ui-new-submit').disabled"), 'lost reply: Start stays disabled until an explicit reset');
            $reset = rlb_click_text($page, '#ui-new-dialog', '^(reset|start over|try again|new review|i checked; allow another launch)$');
            assert_true($reset, 'lost reply: an explicit reset is offered');
            if ($reset) {
                assert_true(rlb_wait($page, "!document.getElementById('ui-new-submit').disabled"), 'lost reply: explicit reset permits another launch');
                assert_equal(1, cdp_evaluate($page, 'window.__lostLaunches'), 'lost reply: reset alone does not launch');
            }
        }

        // A definite creation refusal may be retried; a created session with a definite send refusal remains linked.
        assert_true(cdp_navigate($page, $base . '/'), 'definite refusal: dashboard reloads');
        cdp_evaluate($page, <<<'JS'
        (function(){var old=window.fetch;window.__refusalLaunches=0;window.fetch=function(url,opts){var p=new URLSearchParams(String((opts&&opts.body)||''));if(String(url).indexOf('/action')===0 && /^(new|reviewer_new)$/.test(p.get('action')||'')){window.__refusalLaunches++;return Promise.resolve(new Response(JSON.stringify({ok:false,message:'Creation refused by fake host'}),{status:200}));}return old.apply(this,arguments);};}())
        JS);
        if (rlb_click_text($page, '#ui-panel-sessions', '^Review sessions$')) {
            assert_true(rlb_wait($page, "document.getElementById('ui-new-dialog').open && !document.getElementById('ui-new-submit').disabled"), 'definite refusal: form is ready');
            cdp_evaluate($page, "document.getElementById('ui-new-submit').click(); true");
            assert_true(rlb_wait($page, "document.getElementById('ui-new-dialog').innerText.indexOf('Creation refused') !== -1"), 'definite refusal: the reason remains visible');
            assert_equal(1, cdp_evaluate($page, 'window.__refusalLaunches'), 'definite refusal: no automatic retry');
            assert_equal(false, cdp_evaluate($page, "document.getElementById('ui-new-submit').disabled"), 'definite refusal: a user can retry');
        }

        assert_true(cdp_navigate($page, $base . '/'), 'send refusal: dashboard reloads');
        cdp_evaluate($page, <<<'JS'
        (function(){var old=window.fetch;window.__sendRefusals=0;window.fetch=function(url,opts){var p=new URLSearchParams(String((opts&&opts.body)||''));if(String(url).indexOf('/action')===0 && /^(new|reviewer_new)$/.test(p.get('action')||'')){window.__sendRefusals++;return Promise.resolve(new Response(JSON.stringify({ok:false,message:'First message was refused',redirect:'/session?session=review-fixture',unknown:false}),{status:200}));}return old.apply(this,arguments);};}())
        JS);
        if (rlb_click_text($page, '#ui-panel-sessions', '^Review sessions$')) {
            assert_true(rlb_wait($page, "document.getElementById('ui-new-dialog').open && !document.getElementById('ui-new-submit').disabled"), 'send refusal: form is ready');
            cdp_evaluate($page, "document.getElementById('ui-new-submit').click(); true");
            assert_true(rlb_wait($page, "(function(){var d=document.getElementById('ui-new-dialog');return d.open && d.innerText.indexOf('First message was refused')!==-1 && !!d.querySelector('a[href*=\"review-fixture\"]');}())"), 'send refusal: persistent reason and created-session link remain visible');
            assert_equal(true, cdp_evaluate($page, "document.getElementById('ui-new-submit').disabled"), 'send refusal: Start cannot accidentally create another session');
            assert_equal(1, cdp_evaluate($page, 'window.__sendRefusals'), 'send refusal: no automatic replay');
        }

        assert_true(cdp_navigate($page, $base . '/'), 'success: dashboard reloads');
        cdp_evaluate($page, <<<'JS'
        (function(){var old=window.fetch;window.__successLaunches=0;window.fetch=function(url,opts){var p=new URLSearchParams(String((opts&&opts.body)||''));if(String(url).indexOf('/action')===0 && /^(new|reviewer_new)$/.test(p.get('action')||'')){window.__successLaunches++;return Promise.resolve(new Response(JSON.stringify({ok:true,redirect:'/session?session=review-fixture'}),{status:200}));}return old.apply(this,arguments);};}())
        JS);
        if (rlb_click_text($page, '#ui-panel-sessions', '^Review sessions$')) {
            assert_true(rlb_wait($page, "document.getElementById('ui-new-dialog').open && !document.getElementById('ui-new-submit').disabled"), 'success: form is ready');
            cdp_evaluate($page, "document.getElementById('ui-new-submit').click(); true");
            assert_true(rlb_wait($page, "location.pathname === '/session' && location.search.indexOf('review-fixture') !== -1"), 'success: opens the created reviewer session');
        }

        // The plain New button must not inherit a previous review prompt.
        assert_true(cdp_navigate($page, $base . '/'), 'ordinary New: dashboard reloads');
        assert_true(cdp_click($page, '#ui-new'), 'ordinary New opens');
        assert_true(rlb_wait($page, "document.getElementById('ui-new-dialog').open"), 'ordinary New dialog is visible');
        assert_equal('', cdp_evaluate($page, "document.getElementById('ui-new-prompt').value"), 'ordinary New starts with an empty prompt');
        cdp_evaluate($page, "document.getElementById('ui-new-dialog').close(); sessionStorage.setItem('ui-new-prefill', JSON.stringify({agent:'claude',workdir:'/home/user/www',prompt:'/takeover claude conversation-123'})); true");
        assert_true(cdp_navigate($page, $base . '/'), 'Take over: dashboard reloads with same-origin prefill');
        assert_true(rlb_wait($page, "document.getElementById('ui-new-dialog').open"), 'Take over: prefilled New Session dialog opens');
        assert_equal('/takeover claude conversation-123', cdp_evaluate($page, "document.getElementById('ui-new-prompt').value"), 'Take over: existing prompt is preserved');
        assert_true(cdp_navigate($page, $base . '/?prompt=INJECTED_BY_URL'), 'crafted URL: dashboard loads');
        assert_true(cdp_click($page, '#ui-new'), 'crafted URL: ordinary New opens');
        assert_true(rlb_wait($page, "document.getElementById('ui-new-dialog').open"), 'crafted URL: form is visible');
        assert_true(strpos((string)cdp_evaluate($page, "document.getElementById('ui-new-prompt').value"), 'INJECTED_BY_URL') === false, 'crafted URL: untrusted query cannot prefill a prompt');
        assert_equal([], cdp_drain_console_errors($page), 'no uncaught browser errors');

        // Seed only this isolated PHP session. The real reviewer_status and
        // reviewer_reset endpoints read it; the host is the canned fake agent.
        cdp_call($page, 'Network.enable');
        $cookies = cdp_call($page, 'Network.getCookies', ['urls' => [$base]]);
        $sessionId = '';
        foreach (($cookies['cookies'] ?? []) as $cookie) {
            if (($cookie['name'] ?? '') === 'PHPSESSID') { $sessionId = (string)($cookie['value'] ?? ''); break; }
        }
        assert_true($sessionId !== '', 'persistence: isolated browser session cookie is available');
        $disableStorage = <<<'JS'
        (function(){
          Object.defineProperty(window,'localStorage',{configurable:true,get:function(){throw new Error('storage unavailable');}});
          Object.defineProperty(window,'sessionStorage',{configurable:true,get:function(){throw new Error('storage unavailable');}});
          var original=window.__reviewOriginalFetch || window.fetch;
          window.__reviewOriginalFetch=original;
          window.__reviewRequestsForPersistence={status:0,reset:0,launch:0};
          window.fetch=function(url,opts){
            var p=new URLSearchParams(String((opts&&opts.body)||''));
            var action=p.get('action')||'';
            if(String(url).indexOf('/action')===0 && action==='reviewer_status'){window.__reviewRequestsForPersistence.status++;}
            if(String(url).indexOf('/action')===0 && action==='reviewer_reset'){window.__reviewRequestsForPersistence.reset++;}
            if(String(url).indexOf('/action')===0 && action==='reviewer_new'){
              window.__reviewRequestsForPersistence.launch++;
              return Promise.resolve(new Response(JSON.stringify({ok:false,unknown:true,message:'Fake launch outcome unknown'}),{status:200}));
            }
            return original.apply(this,arguments);
          };
          return true;
        }())
        JS;
        foreach (['created', 'unknown'] as $stateName) {
            $saved = ['token' => 'test-reservation', 'state' => $stateName, 'message' => $stateName === 'created' ? 'A reviewer exists but its first message failed.' : 'The reviewer may have been created; check before retrying.'];
            if ($stateName === 'created') { $saved['redirect'] = '/session?session=review-fixture'; }
            $seedCode = 'ini_set("session.use_cookies","0"); session_save_path($argv[1]); session_id($argv[2]); session_start(); $_SESSION["reviewer_launch"]=json_decode($argv[3],true); session_write_close();';
            $seed = proc_open([PHP_BINARY, '-r', $seedCode, $scratch, $sessionId, json_encode($saved)], [0 => ['pipe','r'], 1 => ['pipe','w'], 2 => ['pipe','w']], $seedPipes);
            assert_true(is_resource($seed), "{$stateName}: isolated session reservation can be seeded");
            if (is_resource($seed)) {
                fclose($seedPipes[0]);
                $seedOutput = stream_get_contents($seedPipes[1]); $seedError = stream_get_contents($seedPipes[2]);
                fclose($seedPipes[1]); fclose($seedPipes[2]);
                assert_equal(0, proc_close($seed), "{$stateName}: seed exits cleanly: {$seedError}{$seedOutput}");
            }
            $warning = json_encode($saved['message']);
            $lockedWarning = "(function(){var d=document.getElementById('ui-new-dialog');return d.open && d.innerText.indexOf({$warning})!==-1 && document.getElementById('ui-new-submit').disabled;}())";
            assert_true(cdp_navigate($page, $base . '/'), "{$stateName}: dashboard loads");
            assert_equal(true, cdp_evaluate($page, $disableStorage), "{$stateName}: browser storage is unavailable");
            assert_true(rlb_click_text($page, '#ui-panel-sessions', '^Review sessions$'), "{$stateName}: Review sessions opens");
            assert_true(rlb_wait($page, $lockedWarning), "{$stateName}: server reservation blocks another launch");
            assert_true((int)cdp_evaluate($page, 'window.__reviewRequestsForPersistence.status') >= 1, "{$stateName}: status is fetched from the server");
            if ($stateName === 'created') {
                assert_equal(true, cdp_evaluate($page, "!!document.querySelector('#ui-new-dialog a[href*=\"review-fixture\"]')"), 'created: known reviewer link is shown');
            }
            assert_true(cdp_navigate($page, $base . '/'), "{$stateName}: reloading dashboard succeeds");
            assert_equal(true, cdp_evaluate($page, $disableStorage), "{$stateName}: browser storage remains unavailable after reload");
            assert_true(rlb_click_text($page, '#ui-panel-sessions', '^Review sessions$'), "{$stateName}: Review opens after reload");
            assert_true(rlb_wait($page, $lockedWarning), "{$stateName}: reload preserves warning and launch lock");
            assert_true((int)cdp_evaluate($page, 'window.__reviewRequestsForPersistence.status') >= 1, "{$stateName}: reload fetches server status");
            if ($stateName === 'created') {
                assert_equal(true, cdp_evaluate($page, "!!document.querySelector('#ui-new-dialog a[href*=\"review-fixture\"]')"), 'created: reload preserves the known-session link');
            }
            assert_true(cdp_navigate($page, $base . '/?away=1'), "{$stateName}: navigate away");
            cdp_evaluate($page, 'history.back(); true');
            assert_true(rlb_wait($page, "location.pathname === '/' && location.search === ''"), "{$stateName}: browser Back returns to dashboard");
            assert_equal(true, cdp_evaluate($page, $disableStorage), "{$stateName}: browser storage remains unavailable after Back");
            assert_true(rlb_click_text($page, '#ui-panel-sessions', '^Review sessions$'), "{$stateName}: Review opens after returning");
            assert_true(rlb_wait($page, $lockedWarning), "{$stateName}: returning preserves warning and launch lock");
            assert_true((int)cdp_evaluate($page, 'window.__reviewRequestsForPersistence.status') >= 1, "{$stateName}: return fetches server status");
            assert_equal(0, cdp_evaluate($page, 'window.__reviewRequestsForPersistence.launch'), "{$stateName}: navigation never creates another session");
            $ack = rlb_click_text($page, '#ui-new-dialog', '^(reset|start over|try again|new review|i checked; allow another launch)$');
            assert_true($ack, "{$stateName}: explicit acknowledgement is available");
            assert_true($ack && rlb_wait($page, "!document.getElementById('ui-new-submit').disabled"), "{$stateName}: acknowledgement unlocks a new launch");
            assert_equal(1, cdp_evaluate($page, 'window.__reviewRequestsForPersistence.reset'), "{$stateName}: acknowledgement sends one server reset");
            assert_equal(0, cdp_evaluate($page, 'window.__reviewRequestsForPersistence.launch'), "{$stateName}: acknowledgement does not create a session");
            cdp_evaluate($page, "document.getElementById('ui-new-submit').click(); true");
            assert_true(rlb_wait($page, 'window.__reviewRequestsForPersistence.launch === 1'), "{$stateName}: after acknowledgement a new launch can be explicitly requested");
        }
    }
} finally {
    if ($page !== null) { cdp_close_page($page); }
    if ($browser !== null) { cdp_shutdown($browser); }
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    stop_harness($harness, $socket);
    exec('rm -rf ' . escapeshellarg($scratch));
}

test_exit();
