<?php

declare(strict_types=1);

/** Browser contract for scheduling messages to selected sessions, using only a fake host. */
require __DIR__ . '/lib/assert.php';
require __DIR__ . '/lib/harness.php';
require __DIR__ . '/lib/inbox_browser.php';
require __DIR__ . '/lib/inbox.php';

final class BulkWakeStop extends RuntimeException {}

function bw_need(bool $condition, string $label): void
{
    assert_true($condition, $label);
    if (!$condition) { throw new BulkWakeStop(); }
}

function bw_wait(array &$page, string $expression, float $seconds = 8): bool
{
    return ibb_wait($page, $expression, $seconds);
}

/** A real tap at the centre after scrolling into view. */
function bw_tap(array &$page, string $expression): bool
{
    $point = cdp_evaluate($page, "(function(){var e={$expression};if(!e||!e.getClientRects().length||e.disabled)return null;e.scrollIntoView({block:'center'});var r=e.getBoundingClientRect();return {x:r.left+r.width/2,y:r.top+r.height/2};}())");
    if (!is_array($point)) { return false; }
    foreach (['mousePressed', 'mouseReleased'] as $type) {
        cdp_call($page, 'Input.dispatchMouseEvent', ['type' => $type, 'x' => $point['x'], 'y' => $point['y'], 'button' => 'left', 'clickCount' => 1]);
    }
    usleep(60000);
    return true;
}

function bw_button(string $scope, string $pattern): string
{
    $selector = json_encode($scope);
    $regex = json_encode($pattern);
    return "(function(){var r=document.querySelector({$selector});return r&&Array.prototype.find.call(r.querySelectorAll('button,[role=button]'),function(b){return b.getClientRects().length&&new RegExp({$regex},'i').test((b.textContent||b.getAttribute('aria-label')||'').trim());});}())";
}

function bw_set_field(array &$page, string $label, string $value): bool
{
    return cdp_evaluate($page, '(function(label,value){var d=document.querySelector("dialog[open]");if(!d)return false;var all=Array.prototype.slice.call(d.querySelectorAll("input,textarea"));var e=all.find(function(x){return x.getAttribute("aria-label")===label||Array.prototype.some.call(d.querySelectorAll("label"),function(l){return l.control===x&&l.textContent.trim()===label;});});if(!e)return false;e.value=value;e.dispatchEvent(new Event("input",{bubbles:true}));e.dispatchEvent(new Event("change",{bubbles:true}));return true;}(' . json_encode($label) . ',' . json_encode($value) . '))') === true;
}

function bw_requests(string $log, string $action): array
{
    return inbox_requests($log, $action);
}

/** An invalid form must have a disabled submit or survive a real attempted submit without dispatch. */
function bw_invalid(array &$page, string $submit, string $log, string $label): void
{
    $state = cdp_evaluate($page, "(function(){var b={$submit};return b?(b.disabled?'disabled':'enabled'):'missing';}())");
    bw_need(in_array($state, ['disabled', 'enabled'], true), "{$label}: the Schedule button exists");
    if ($state === 'enabled') {
        bw_need(bw_tap($page, $submit), "{$label}: a real submit was attempted");
        usleep(200000);
    }
    assert_equal(0, count(bw_requests($log, 'bulk_wake_schedule')), "{$label}: nothing scheduled");
}

function bw_row_text(array &$page, string $title): string
{
    $value = cdp_evaluate($page, '(function(title){var d=document.querySelector("dialog[open]");var row=d&&Array.prototype.find.call(d.querySelectorAll("li, [data-bulk-row], [data-wake-row]"),function(e){return e.innerText.includes(title);});return row?row.innerText:"";}(' . json_encode($title) . '))');
    return is_string($value) ? $value : '';
}

/** Select reset mode using its accessible radio label or an equivalent button. */
function bw_choose_reset(array &$page): bool
{
    return bw_tap($page, <<<'JS'
    (function(){var d=document.querySelector('dialog[open]');if(!d)return null;
      var radio=d.querySelector('input[type=radio][value=reset]');
      if(radio)return radio;
      var labels=Array.prototype.slice.call(d.querySelectorAll('label'));
      var label=labels.find(function(l){return /reset/i.test(l.textContent)&&l.control;});
      if(label)return label.control;
      return Array.prototype.find.call(d.querySelectorAll('button,[role=button]'),function(b){return /reset/i.test(b.textContent);});
    }())
    JS);
}

$rows = [
    inbox_ui_row('a-idle', 'your_move', ['title' => 'Alpha', 'agent_session_id' => 'conv-alpha']),
    inbox_ui_row('b-work', 'running', ['title' => 'Beta', 'agent_session_id' => 'conv-beta']),
    inbox_ui_row('c-ready', 'your_move', ['title' => 'Gamma', 'agent_session_id' => 'conv-gamma']),
    inbox_ui_row('d-ready', 'your_move', ['title' => 'Delta', 'agent_session_id' => 'conv-delta']),
    inbox_ui_row('e-ready', 'your_move', ['title' => 'Epsilon', 'agent_session_id' => 'conv-epsilon']),
];
$scratch = sys_get_temp_dir() . '/sessioneer-test-bulk-wake-ui-' . getmypid();
$stack = inbox_start_stack($scratch, ['rows' => $rows], false);
$harness = start_harness(['php', __DIR__ . '/fixtures/select_agent.php'], $stack['socket']);
register_shutdown_function(static function () use ($stack, $harness): void {
    stop_harness($harness, $stack['socket']);
    ($stack['stop'])();
});
$chrome = ibb_chrome();
if ($chrome === null) { test_exit(); }
[$browser, $page] = $chrome;
$base = $stack['base'];
$log = $stack['log_path'];

$group = static function (string $title, callable $body) use (&$page): void {
    echo $title . "\n";
    try { $body(); } catch (BulkWakeStop) {} catch (Throwable $e) { assert_true(false, $title . ': ' . $e->getMessage()); }
    assert_equal([], cdp_drain_console_errors($page), 'no uncaught browser errors');
};

$reset = static function (array $state) use ($stack, $scratch): void {
    @unlink($scratch . '/state.json.wake-sends');
    ($stack['state'])($state);
    ($stack['clear_log'])();
};

$open = static function (array $names, int $width, ?callable $beforeOpen = null) use (&$page, $base): void {
    cdp_set_viewport($page, $width, $width === 390 ? 844 : 900, 1.0, $width === 390);
    bw_need(ibb_open($page, $base, '/', ['v2-inbox-view' => 'list', 'v2-poll' => '1000'], true, 5), 'dashboard opens in list view');
    bw_need(bw_tap($page, "document.querySelector('[data-act=select-toggle]')"), 'enter selection mode');
    foreach ($names as $name) {
        $encoded = json_encode($name);
        bw_need(bw_tap($page, "document.querySelector('.ui-card[data-session=' + JSON.stringify({$encoded}) + '] [data-select]')"), "select {$name}");
    }
    if ($beforeOpen !== null) { $beforeOpen(); }
    bw_need(bw_tap($page, bw_button('#ui-select-bar', '^Schedule(?:…|\\.\\.\\.)?$')), 'open Schedule action');
    bw_need(bw_wait($page, "!!document.querySelector('dialog[open]')"), 'schedule dialog opens');
};

try {
    $group('Existing immediate-send flow still sends a selected session', static function () use (&$page, $reset, $rows, $log, $base): void {
        $reset(['rows' => $rows]);
        bw_need(ibb_open($page, $base, '/', ['v2-inbox-view' => 'list'], true, 5), 'dashboard opens');
        bw_need(bw_tap($page, "document.querySelector('[data-act=select-toggle]')"), 'enter selection mode');
        bw_need(bw_tap($page, "document.querySelector('.ui-card[data-session=\"a-idle\"] [data-select]')"), 'select recipient');
        bw_need(bw_tap($page, bw_button('#ui-select-bar', '^Message(?:…|\\.\\.\\.)?$')), 'open the existing message flow');
        bw_need(bw_wait($page, '!!document.querySelector("#ui-bulk-dialog[open] [data-bulk-row]")'), 'immediate recipient check finishes');
        bw_need(cdp_evaluate($page, '(function(){var x=document.querySelector("#ui-bulk-dialog [data-bulk-text]");if(!x)return false;x.value="Continue now";x.dispatchEvent(new Event("input",{bubbles:true}));return true;}())') === true, 'enter immediate message');
        bw_need(bw_tap($page, "document.querySelector('#ui-bulk-dialog [data-bulk-send]')"), 'send now');
        bw_need(bw_wait($page, '!!document.querySelector("#ui-bulk-dialog [data-bulk-done]:not([hidden])")', 10), 'immediate send finishes');
        assert_equal(1, count(bw_requests($log, 'bulk_send')), 'the existing action sends exactly once');
        assert_equal(0, count(bw_requests($log, 'bulk_wake_schedule')), 'the immediate send creates no scheduled wake');
    });

    foreach ([390, 1440] as $width) {
        $group("{$width}px: accessible schedule form, validation and layout", static function () use (&$page, $reset, $rows, $log, $open, $width): void {
            $reset(['rows' => $rows]);
            $open(['a-idle', 'b-work'], $width);
            bw_need(bw_wait($page, 'document.querySelector("dialog[open]").innerText.includes("Alpha") && document.querySelector("dialog[open]").innerText.includes("Beta")'), 'fresh recipient list shows both selections, including a working session');
            assert_equal(1, count(bw_requests($log, 'bulk_wake_check')), 'opening runs one fresh recipient check');
            assert_equal(0, count(bw_requests($log, 'bulk_wake_schedule')), 'opening schedules nothing');
            assert_equal(false, cdp_evaluate($page, 'document.documentElement.scrollWidth > innerWidth + 1'), 'no horizontal overflow');
            $future = cdp_evaluate($page, '(function(){var d=new Date(Date.now()+7200000);d.setMinutes(d.getMinutes()-d.getTimezoneOffset());return d.toISOString().slice(0,16);}())');
            bw_need(is_string($future) && bw_set_field($page, 'Wake up at', $future), 'date field has an accessible Wake up at label');
            bw_need(bw_set_field($page, 'Message', ''), 'message field has an accessible label');
            $submit = bw_button('dialog[open]', '^Schedule(?:\\s|$)');
            bw_invalid($page, $submit, $log, 'empty message');
            bw_need(bw_set_field($page, 'Message', str_repeat('x', 30001)), 'enter an oversized message');
            bw_invalid($page, $submit, $log, 'oversized message');
            bw_need(bw_set_field($page, 'Message', 'Continue after the reset'), 'enter a custom message');
            $current = cdp_evaluate($page, '(function(){var d=new Date();d.setMinutes(d.getMinutes()-d.getTimezoneOffset());return d.toISOString().slice(0,16);}())');
            bw_need(is_string($current) && bw_set_field($page, 'Wake up at', $current), 'enter the current minute');
            bw_invalid($page, $submit, $log, 'current minute');
            $past = cdp_evaluate($page, '(function(){var d=new Date(Date.now()-3600000);d.setMinutes(d.getMinutes()-d.getTimezoneOffset());return d.toISOString().slice(0,16);}())');
            bw_need(is_string($past) && bw_set_field($page, 'Wake up at', $past), 'enter a past date');
            bw_invalid($page, $submit, $log, 'past date');
            $tooFar = cdp_evaluate($page, '(function(){var d=new Date(Date.now()+31*86400000);d.setMinutes(d.getMinutes()-d.getTimezoneOffset());return d.toISOString().slice(0,16);}())');
            bw_need(is_string($tooFar) && bw_set_field($page, 'Wake up at', $tooFar), 'enter a date beyond 30 days');
            bw_invalid($page, $submit, $log, 'date beyond 30 days');
        });
    }

    foreach ([390, 1440] as $width) {
        $group("{$width}px: each session schedules after its own quota reset", static function () use (&$page, $reset, $rows, $log, $open, $width): void {
            $baseReset = intdiv(time(), 60) * 60 + 3600;
            $personal = $baseReset + 12;
            $work = $baseReset + 1817;
            $codex = $baseReset + 3623;
            $stale = $baseReset + 5431;
            $lost = $baseReset + 7249;
            $wakeAt = static fn (int $value): int => intdiv($value + 119, 60) * 60;
            $withReset = $rows;
            $withReset[0]['test_reset'] = ['agent' => 'claude', 'profile' => 'personal', 'reset_at' => $personal, 'wake_at' => $wakeAt($personal)];
            $withReset[1]['test_reset'] = ['agent' => 'claude', 'profile' => 'work', 'reset_at' => $work, 'wake_at' => $wakeAt($work)];
            $withReset[2]['agent'] = 'codex';
            $withReset[2]['agent_label'] = 'Codex';
            $withReset[2]['test_reset'] = ['agent' => 'codex', 'profile' => 'default', 'reset_at' => $codex, 'wake_at' => $wakeAt($codex)];
            $withReset[3]['test_reset'] = null;
            $withReset[4]['test_reset'] = ['agent' => 'claude', 'profile' => 'work', 'reset_at' => $stale, 'wake_at' => $wakeAt($stale)];
            $withReset[] = inbox_ui_row('f-lost', 'your_move', ['title' => 'Foxtrot', 'agent_session_id' => 'conv-foxtrot', 'test_reset' => ['agent' => 'codex', 'profile' => 'default', 'reset_at' => $lost, 'wake_at' => $wakeAt($lost)]]);
            $actualCodex = $wakeAt($codex) + 120;
            $reset(['rows' => $withReset, 'wake_replies' => [
                'a-idle' => [['ok' => true, 'job' => 41, 'at' => $wakeAt($personal), 'existing' => false, 'message' => 'Scheduled personal']],
                'b-work' => [['ok' => true, 'job' => 42, 'at' => $wakeAt($work), 'existing' => true, 'message' => 'Already scheduled work']],
                'c-ready' => [['ok' => true, 'job' => 43, 'at' => $actualCodex, 'existing' => false, 'message' => 'Scheduled Codex']],
                'e-ready' => [['ok' => false, 'message' => 'The reset changed; refresh it']],
            ]]);
            $open(['a-idle', 'b-work', 'c-ready', 'd-ready', 'e-ready', 'f-lost'], $width);
            bw_need(bw_wait($page, 'document.querySelector("dialog[open]").innerText.includes("Foxtrot")'), 'fresh check lists selected recipients');
            bw_need(bw_choose_reset($page), 'choose each account reset');
            assert_equal(false, cdp_evaluate($page, 'document.documentElement.scrollWidth > innerWidth + 1'), 'reset mode does not cause horizontal overflow');
            bw_need(bw_set_field($page, 'Message', 'Continue each original task'), 'set a shared custom message');
            assert_true((bool)preg_match('/unavailable|no reset|unknown|not available/i', bw_row_text($page, 'Delta')), 'a missing account reset is visible as unavailable');
            cdp_evaluate($page, <<<'JS'
            (function(){var original=window.fetch;window.fetch=function(u,o){var p=new URLSearchParams(String((o&&o.body)||''));var lost=p.get('action')==='bulk_wake_schedule'&&p.get('session')==='f-lost';return original.apply(this,arguments).then(function(r){if(!lost)return r;return r.text().then(function(){throw new TypeError('Lost response');});});};}())
            JS);
            bw_need(bw_tap($page, bw_button('dialog[open]', '^Schedule(?:\\s|$)')), 'confirm reset scheduling');
            bw_need(bw_wait($page, "Array.prototype.some.call(document.querySelectorAll('dialog[open] button'),function(b){return /done/i.test(b.textContent)&&!b.disabled;})", 20), 'reset scheduling finishes');
            $requests = bw_requests($log, 'bulk_wake_schedule');
            assert_equal(5, count($requests), 'only sessions with a reset are submitted');
            $bySession = [];
            foreach ($requests as $request) { $bySession[$request['session'] ?? ''] = $request; }
            assert_true(!isset($bySession['d-ready']), 'missing reset never creates a request');
            foreach ([
                'a-idle' => ['conv-alpha', 'claude', 'personal', $personal],
                'b-work' => ['conv-beta', 'claude', 'work', $work],
                'c-ready' => ['conv-gamma', 'codex', 'default', $codex],
                'e-ready' => ['conv-epsilon', 'claude', 'work', $stale],
                'f-lost' => ['conv-foxtrot', 'codex', 'default', $lost],
            ] as $name => [$conversation, $agent, $profile, $when]) {
                $request = $bySession[$name] ?? [];
                assert_equal('reset', $request['mode'] ?? null, "{$name}: reset mode is sent");
                assert_equal($conversation, $request['conversation'] ?? null, "{$name}: checked conversation is preserved");
                assert_equal($agent, $request['expected_agent'] ?? null, "{$name}: agent matches its own account");
                assert_equal($profile, $request['expected_profile'] ?? null, "{$name}: profile matches its own account");
                assert_equal($when, is_numeric($request['expected_reset'] ?? null) ? (int)$request['expected_reset'] : null, "{$name}: checked reset is sent");
                assert_equal($wakeAt($when), is_numeric($request['at'] ?? null) ? (int)$request['at'] : null, "{$name}: preview is at least one minute after its own reset");
                assert_equal('Continue each original task', $request['text'] ?? null, "{$name}: custom prompt is preserved");
            }
            assert_true((bool)preg_match('/scheduled/i', bw_row_text($page, 'Alpha')), 'personal session reports scheduling');
            assert_true((bool)preg_match('/already|existing/i', bw_row_text($page, 'Beta')), 'work session reports an existing wake');
            assert_true((bool)preg_match('/changed|stale|refresh/i', bw_row_text($page, 'Epsilon')), 'a stale reset is reported for that session');
            assert_true((bool)preg_match('/unknown|may have|check/i', bw_row_text($page, 'Foxtrot')), 'a lost reply is reported as unknown');
            $localTime = cdp_evaluate($page, '(function(){var d=new Date(' . $actualCodex . '*1000);return [d.getHours(),d.getMinutes()];}())');
            $codexText = bw_row_text($page, 'Gamma');
            $hour = is_array($localTime) ? (int)$localTime[0] : -1;
            $minute = is_array($localTime) ? (int)$localTime[1] : -1;
            $timePattern = $hour >= 0 && $minute >= 0 ? '/\\b(?:0?' . $hour . '|0?' . (($hour % 12) ?: 12) . '):' . sprintf('%02d', $minute) . '\\b/' : '/(?!)/';
            assert_true((bool)preg_match($timePattern, $codexText), 'Codex result displays the actual server time after the reset moves');
            usleep(700000);
            assert_equal(5, count(bw_requests($log, 'bulk_wake_schedule')), 'the unknown result is not automatically retried');
        });
    }

    $group('Initially missing or conversation-free recipients stay visible and are not scheduled', static function () use (&$page, $stack, $reset, $rows, $log, $open): void {
        $reset(['rows' => $rows]);
        $changed = $rows;
        unset($changed[2]);
        $changed[4]['agent_session_id'] = '';
        $open(['a-idle', 'c-ready', 'e-ready'], 1440, static function () use ($stack, $changed): void {
            ($stack['state'])(['rows' => array_values($changed)]);
        });
        bw_need(bw_wait($page, '!!document.querySelector("dialog[open]") && document.querySelector("dialog[open]").innerText.includes("Epsilon") && document.querySelector("dialog[open]").innerText.includes("c-ready")'), 'missing and conversation-free recipients remain visible after the check');
        assert_true((bool)preg_match('/unavailable|gone|not found|no conversation/i', bw_row_text($page, 'Epsilon')), 'conversation-free recipient is shown unavailable');
        assert_true((bool)preg_match('/unavailable|gone|not found|no conversation/i', bw_row_text($page, 'c-ready')), 'missing recipient is shown unavailable');
        $future = cdp_evaluate($page, '(function(){var d=new Date(Date.now()+7200000);d.setMinutes(d.getMinutes()-d.getTimezoneOffset());return d.toISOString().slice(0,16);}())');
        bw_need(is_string($future) && bw_set_field($page, 'Wake up at', $future), 'set date');
        bw_need(bw_set_field($page, 'Message', 'Continue eligible work'), 'set message');
        bw_need(bw_tap($page, bw_button('dialog[open]', '^Schedule(?:\\s|$)')), 'confirm scheduling');
        bw_need(bw_wait($page, "Array.prototype.some.call(document.querySelectorAll('dialog[open] button'),function(b){return /done/i.test(b.textContent)&&!b.disabled;})", 15), 'run finishes');
        $names = array_column(bw_requests($log, 'bulk_wake_schedule'), 'session');
        assert_equal(['a-idle'], $names, 'only the recipient with a checked conversation is sent');
    });

    $group('A replaced or disappeared session stays in the snapshot and is not scheduled under a reused name', static function () use (&$page, $stack, $reset, $rows, $log, $open): void {
        $reset(['rows' => $rows]);
        $open(['a-idle', 'c-ready'], 1440);
        bw_need(bw_wait($page, 'document.querySelector("dialog[open]").innerText.includes("Gamma")'), 'recipient identities were checked');
        $changed = $rows;
        $changed[0]['agent_session_id'] = 'replacement-conversation';
        unset($changed[2]);
        ($stack['state'])(['rows' => array_values($changed)]);
        bw_need(bw_wait($page, "!document.querySelector('.ui-card[data-session=\"c-ready\"]')", 10), 'dashboard poll removes the disappeared card');
        assert_true(str_contains((string)cdp_evaluate($page, 'document.querySelector("dialog[open]").innerText'), 'Gamma'), 'open schedule sheet keeps the captured recipient after a dashboard poll');
        $future = cdp_evaluate($page, '(function(){var d=new Date(Date.now()+7200000);d.setMinutes(d.getMinutes()-d.getTimezoneOffset());return d.toISOString().slice(0,16);}())');
        bw_need(is_string($future) && bw_set_field($page, 'Wake up at', $future), 'set date');
        bw_need(bw_set_field($page, 'Message', 'Do the original work'), 'set message');
        bw_need(bw_tap($page, bw_button('dialog[open]', '^Schedule(?:\\s|$)')), 'confirm scheduling');
        bw_need(bw_wait($page, "Array.prototype.some.call(document.querySelectorAll('dialog[open] button'),function(b){return /done/i.test(b.textContent)&&!b.disabled;})", 15), 'stale run finishes');
        $requests = bw_requests($log, 'bulk_wake_schedule');
        foreach ($requests as $request) {
            if (($request['session'] ?? '') === 'a-idle') {
                assert_equal('conv-alpha', $request['conversation'] ?? null, 'the reused name is never submitted with the replacement conversation');
            }
        }
        $body = (string)cdp_evaluate($page, 'document.querySelector("dialog[open]").innerText');
        assert_true((bool)preg_match('/changed|unavailable|gone|not found/i', $body), 'stale identities are reported to the user');
        assert_true((bool)preg_match('/changed|unavailable|gone|not found|skipped/i', bw_row_text($page, 'Alpha')), 'reused name has its own failure result');
        assert_true((bool)preg_match('/changed|unavailable|gone|not found|skipped/i', bw_row_text($page, 'Gamma')), 'disappeared session has its own failure result');
        assert_true(!str_contains($body, 'Scheduled alpha'), 'a replaced conversation is never reported as scheduled');
    });

    $group('Stop waits for the in-flight result and starts no later requests', static function () use (&$page, $reset, $rows, $log, $open): void {
        $reset(['rows' => $rows, 'delay_ms' => ['bulk_wake_schedule' => 900]]);
        $open(['a-idle', 'b-work', 'c-ready'], 1440);
        bw_need(bw_wait($page, 'document.querySelector("dialog[open]").innerText.includes("Gamma")'), 'recipient check finishes');
        $future = cdp_evaluate($page, '(function(){var d=new Date(Date.now()+7200000);d.setMinutes(d.getMinutes()-d.getTimezoneOffset());return d.toISOString().slice(0,16);}())');
        bw_need(is_string($future) && bw_set_field($page, 'Wake up at', $future), 'set date');
        bw_need(bw_set_field($page, 'Message', 'Continue the work'), 'set message');
        cdp_evaluate($page, <<<'JS'
        (function(){var original=window.fetch;window.__wakeStarted=0;window.fetch=function(u,o){var p=new URLSearchParams(String((o&&o.body)||''));if(p.get('action')==='bulk_wake_schedule')window.__wakeStarted++;return original.apply(this,arguments);};}())
        JS);
        bw_need(bw_tap($page, bw_button('dialog[open]', '^Schedule(?:\\s|$)')), 'confirm scheduling');
        bw_need(bw_wait($page, 'window.__wakeStarted===1'), 'first request starts');
        cdp_call($page, 'Input.dispatchKeyEvent', ['type' => 'keyDown', 'key' => 'Escape', 'code' => 'Escape', 'windowsVirtualKeyCode' => 27]);
        cdp_call($page, 'Input.dispatchKeyEvent', ['type' => 'keyUp', 'key' => 'Escape', 'code' => 'Escape', 'windowsVirtualKeyCode' => 27]);
        assert_equal(true, cdp_evaluate($page, '!!document.querySelector("dialog[open]")'), 'Escape does not close the dialog while a request is in flight');
        bw_need(bw_tap($page, bw_button('dialog[open]', '^Stop$')), 'stop during the first request');
        bw_need(bw_wait($page, "Array.prototype.some.call(document.querySelectorAll('dialog[open] button'),function(b){return /done/i.test(b.textContent)&&!b.disabled;})", 15), 'run finishes after the in-flight result');
        assert_equal(1, count(bw_requests($log, 'bulk_wake_schedule')), 'no later recipient is scheduled after Stop');
    });

    $group('Mixed outcomes, sequential dispatch and unknown is never replayed', static function () use (&$page, $reset, $rows, $log, $open): void {
        $reset(['rows' => $rows, 'delay_ms' => ['bulk_wake_schedule' => 300], 'wake_replies' => [
            'a-idle' => [['ok' => true, 'job' => 10, 'existing' => false, 'message' => 'Scheduled alpha']],
            'b-work' => [['ok' => true, 'job' => 11, 'existing' => true, 'message' => 'Already scheduled beta']],
            'c-ready' => [['ok' => false, 'message' => 'Rejected gamma']],
            'e-ready' => [['ok' => true]],
        ]]);
        $open(['a-idle', 'b-work', 'c-ready', 'd-ready', 'e-ready'], 1440);
        bw_need(bw_wait($page, 'document.querySelector("dialog[open]").innerText.includes("Epsilon")'), 'recipient check finishes');
        $future = cdp_evaluate($page, '(function(){var d=new Date(Date.now()+7200000);d.setMinutes(d.getMinutes()-d.getTimezoneOffset());return d.toISOString().slice(0,16);}())');
        bw_need(is_string($future) && bw_set_field($page, 'Wake up at', $future), 'set date');
        bw_need(bw_set_field($page, 'Message', 'A shared custom message'), 'set message');
        $expected = cdp_evaluate($page, '(function(){var d=document.querySelector("dialog[open] input[type=datetime-local]");return Math.floor(new Date(d.value).getTime()/1000);}())');
        cdp_evaluate($page, <<<'JS'
        (function(){var original=window.fetch;window.__wakeFlight={now:0,max:0};window.fetch=function(u,o){var p=new URLSearchParams(String((o&&o.body)||''));if(p.get('action')!=='bulk_wake_schedule')return original.apply(this,arguments);var f=window.__wakeFlight;f.now++;f.max=Math.max(f.max,f.now);var lost=p.get('session')==='d-ready';return original.apply(this,arguments).then(function(r){f.now--;if(!lost)return r;return r.text().then(function(){throw new TypeError('Lost response');});},function(e){f.now--;throw e;});};}())
        JS);
        bw_need(bw_tap($page, bw_button('dialog[open]', '^Schedule(?:\\s|$)')), 'confirm scheduling');
        bw_need(bw_wait($page, 'document.querySelector("dialog[open]").innerText.includes("Rejected gamma")', 15), 'rejected response appears');
        bw_need(bw_wait($page, "Array.prototype.some.call(document.querySelectorAll('dialog[open] button'),function(b){return /done/i.test(b.textContent)&&!b.disabled;})", 15), 'run finishes');
        $requests = bw_requests($log, 'bulk_wake_schedule');
        assert_equal(5, count($requests), 'one schedule request per recipient');
        $bySession = [];
        foreach ($requests as $request) { $bySession[$request['session'] ?? ''] = $request; }
        foreach (['a-idle' => 'conv-alpha', 'b-work' => 'conv-beta', 'c-ready' => 'conv-gamma', 'd-ready' => 'conv-delta', 'e-ready' => 'conv-epsilon'] as $name => $conversation) {
            assert_equal($conversation, $bySession[$name]['conversation'] ?? null, "{$name}: original checked conversation is sent");
            assert_equal('A shared custom message', $bySession[$name]['text'] ?? null, "{$name}: custom message is sent");
            $sentAt = $bySession[$name]['at'] ?? null;
            assert_true(is_int($sentAt) || (is_string($sentAt) && ctype_digit($sentAt)), "{$name}: scheduled epoch is an integer or form-encoded integer");
            assert_equal($expected, is_int($sentAt) || (is_string($sentAt) && ctype_digit($sentAt)) ? (int)$sentAt : null, "{$name}: browser-local time is converted to the same epoch");
        }
        assert_equal(1, cdp_evaluate($page, 'window.__wakeFlight.max'), 'at most one request is in flight');
        $body = (string)cdp_evaluate($page, 'document.querySelector("dialog[open]").innerText');
        assert_true((bool)preg_match('/scheduled/i', $body) && (bool)preg_match('/already/i', $body) && (bool)preg_match('/unknown|may have|check/i', $body), 'scheduled, existing and unknown outcomes are distinguished');
        assert_true((bool)preg_match('/\bScheduled\s*\(job\s+10\)/i', bw_row_text($page, 'Alpha')), 'Alpha shows its confirmed scheduled outcome');
        $betaResult = bw_row_text($page, 'Beta');
        assert_true((bool)preg_match('/already|existing/i', $betaResult), 'Beta shows its existing outcome (got ' . $betaResult . ')');
        assert_true(str_contains(bw_row_text($page, 'Gamma'), 'Rejected gamma'), 'Gamma shows its own rejection');
        assert_true((bool)preg_match('/unknown|may have|check/i', bw_row_text($page, 'Delta')), 'Delta shows its own unknown outcome');
        assert_true((bool)preg_match('/unknown|may have|check/i', bw_row_text($page, 'Epsilon')), 'malformed success with no job is unknown');
        usleep(700000);
        assert_equal(5, count(bw_requests($log, 'bulk_wake_schedule')), 'unknown and malformed responses are not automatically retried');
    });

    $group('Malformed success metadata stays unknown and is never replayed', static function () use (&$page, $reset, $rows, $log, $open): void {
        $extra = [
            inbox_ui_row('f-missing', 'your_move', ['title' => 'Foxtrot', 'agent_session_id' => 'conv-foxtrot']),
            inbox_ui_row('g-type', 'your_move', ['title' => 'Golf', 'agent_session_id' => 'conv-golf']),
            inbox_ui_row('h-time', 'your_move', ['title' => 'Hotel', 'agent_session_id' => 'conv-hotel']),
        ];
        $reset(['rows' => [...$rows, ...$extra], 'wake_replies' => [
            'f-missing' => [['ok' => true, 'job' => 21]],
            'g-type' => [['ok' => true, 'job' => 22, 'existing' => 'true']],
            'h-time' => [['ok' => true, 'job' => 23, 'existing' => false, 'at' => 1]],
        ]]);
        $open(['f-missing', 'g-type', 'h-time'], 1440);
        bw_need(bw_wait($page, 'document.querySelector("dialog[open]").innerText.includes("Hotel")'), 'recipient check finishes');
        $future = cdp_evaluate($page, '(function(){var d=new Date(Date.now()+7200000);d.setMinutes(d.getMinutes()-d.getTimezoneOffset());return d.toISOString().slice(0,16);}())');
        bw_need(is_string($future) && bw_set_field($page, 'Wake up at', $future), 'set date');
        bw_need(bw_set_field($page, 'Message', 'Check the work'), 'set message');
        bw_need(bw_tap($page, bw_button('dialog[open]', '^Schedule(?:\\s|$)')), 'confirm scheduling');
        bw_need(bw_wait($page, "Array.prototype.some.call(document.querySelectorAll('dialog[open] button'),function(b){return /done/i.test(b.textContent)&&!b.disabled;})", 15), 'run finishes');
        foreach (['Foxtrot' => 'missing existing', 'Golf' => 'nonboolean existing', 'Hotel' => 'incorrect scheduled time'] as $title => $case) {
            assert_true((bool)preg_match('/unknown|may have|check/i', bw_row_text($page, $title)), "{$case}: recipient outcome is unknown");
        }
        usleep(700000);
        assert_equal(3, count(bw_requests($log, 'bulk_wake_schedule')), 'none of the malformed successes is automatically replayed');
    });
} finally {
    cdp_close_page($page);
    cdp_shutdown($browser);
}

test_exit();
