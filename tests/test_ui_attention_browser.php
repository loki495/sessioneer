<?php
declare(strict_types=1);

/**
 * Attention page, step 21 of Dibs plan 2996 (task 3082), Contract item 6 (scripts), in a real headless Chrome at 390x844 against
 * the fake host agent tests/fixtures/attention_ui_agent.php (tests/lib/attention_ui.php). Written from the Contract only. Skips
 * (exit 0) when no Chrome is installed. Intent notes per group:
 *  - badge: public/js/ui-attention-badge.js fetches /attention-count once per page load and fills [data-attention-badge] with the
 *    count when it is above 0; a count of 0, null or a failed reply leaves it hidden;
 *  - continue: one tap on button[data-act=attention-continue][data-plan] sends exactly one POST /action attention_continue {plan_id},
 *    disables the button while the request is in flight, then swaps it for a "Started" link to /session?session=<name>;
 *  - refusal: a host refusal puts its message in [data-attn-msg] of that plan's line, re-enables the button, and a second tap
 *    sends a second request that can succeed.
 *  - form (task 3169): a tap on button[data-act=attention-form] posts attention_prefill {plan_id, mode} once, stores the prompt,
 *    task, the reply's workdir (else the button's) and the button's agent/profile in sessionStorage, and the dashboard opens the
 *    New Session form filled with them; a refusal shows its message and re-enables the button.
 * Assumed (listed in the report): the badge text is the count; the Started link and the message live inside details[data-plan].
 */

require __DIR__ . '/lib/assert.php';
require __DIR__ . '/lib/attention_ui.php';
require __DIR__ . '/lib/inbox_browser.php';

$stack = attn_start_stack(sys_get_temp_dir() . '/sessioneer-test-ui-attention-browser-' . getmypid(), ['attention' => attn_populated(), 'count' => ['ok' => true, 'count' => 3, 'stale' => false]]);
$base = $stack['base'];
register_shutdown_function($stack['stop']);

$chrome = ibb_chrome();
if ($chrome === null) {
    test_exit();
}
[$browser, $page] = $chrome;
cdp_set_viewport($page, 390, 844, 1.0, true);

function wait_for(callable $probe, callable $ok, float $timeout = 5.0): mixed
{
    $deadline = microtime(true) + $timeout;
    do {
        $value = $probe();
        if ($ok($value)) {
            return $value;
        }
        usleep(80000);
    } while (microtime(true) < $deadline);

    return $value;
}

const BADGE_JS = <<<'JS'
(function () {
  var b = document.querySelector('[data-attention-badge]');
  return b ? { text: window.__ib.norm(b.textContent), hidden: b.hidden || !window.__ib.shown(b) } : null;
}())
JS;

$badge = static function () use (&$page): ?array {
    $v = ibb($page, BADGE_JS);

    return is_array($v) ? $v : null;
};

const LINE_JS = <<<'JS'
(function () {
  var d = document.querySelector('details[data-plan="100"]');
  if (!d) { return null; }
  d.open = true;
  var b = d.querySelector('button[data-act="attention-continue"]');
  var m = d.querySelector('[data-attn-msg]');
  var links = Array.prototype.map.call(d.querySelectorAll('a'), function (a) { return { text: window.__ib.norm(a.textContent), href: a.getAttribute('href') }; });
  return { button: b ? { disabled: b.disabled, text: window.__ib.norm(b.textContent) } : null, msg: m ? window.__ib.norm(m.textContent) : null, links: links };
}())
JS;

$line = static function () use (&$page): ?array {
    $v = ibb($page, LINE_JS);

    return is_array($v) ? $v : null;
};
$started = static fn (?array $l): array => array_values(array_filter($l['links'] ?? [], static fn (array $a): bool => $a['text'] === 'Started'));
$tap = static fn (): bool => ibb($page, '(function () { var b = document.querySelector("details[data-plan=\"100\"] button[data-act=\"attention-continue\"]"); if (!b) { return false; } b.click(); return true; }())') === true;

$group = static function (string $title, callable $body) use (&$page): void {
    echo "{$title}\n";
    $body();
    assert_equal([], cdp_drain_console_errors($page), 'no uncaught exception or console error');
};

try {
    $group('badge: shown only for a count above zero, fetched once', static function () use ($stack, $base, &$page, $badge): void {
        foreach (['/loose-ends', '/attention'] as $path) {
            ($stack['state'])(['attention' => attn_populated(), 'count' => ['ok' => true, 'count' => 3, 'stale' => false]]);
            assert_true(ibb_open($page, $base, $path, [], true, 0), "{$path}: loads");
            $b = wait_for($badge, static fn (?array $v): bool => $v !== null && $v['hidden'] === false, 4.0);
            assert_equal(['3', false], [$b['text'] ?? null, $b['hidden'] ?? null], "{$path}: the badge shows 3");
            if ($path === '/loose-ends') {
                usleep(500000);
                assert_equal(1, count(($stack['requests'])('attention_count')), "{$path}: one /attention-count fetch for the page load");
            }
        }
        foreach (['zero' => ['ok' => true, 'count' => 0, 'stale' => false], 'null' => ['ok' => true, 'count' => null, 'stale' => true], 'failed' => ['ok' => false, 'message' => 'x']] as $label => $count) {
            ($stack['state'])(['attention' => attn_populated(), 'count' => $count]);
            assert_true(ibb_open($page, $base, '/loose-ends', [], true, 0), "{$label}: loads");
            usleep(900000);
            $b = $badge();
            assert_true($b !== null && $b['hidden'] === true, "{$label}: the badge stays hidden");
            assert_equal(1, count(($stack['requests'])('attention_count')), "{$label}: after one fetch");
        }
    });

    $group('offline pill: a fresh /attention-count read clears it, a cached one shows it', static function () use ($stack, $base, &$page): void {
        // The page has already made its own read by the time the stray signal is raised, so the badge script is run a second time
        // against a real XHR whose answer headers are patched: the service worker that adds X-Sessioneer-Offline is not in this stack.
        $rerun = static function (bool $cached): string {
            $flag = $cached ? 'true' : 'false';

            return <<<JS
(function () {
  var cached = {$flag};
  var get = XMLHttpRequest.prototype.getResponseHeader;
  XMLHttpRequest.prototype.getResponseHeader = function (name) {
    var key = String(name).toLowerCase();
    if (cached && key === 'x-sessioneer-offline') { return '1'; }
    if (cached && key === 'x-sessioneer-cached-at') { return new Date(Date.now() - 3 * 3600000).toUTCString(); }
    return get.call(this, name);
  };
  window.dispatchEvent(new Event('offline'));
  var script = document.createElement('script');
  script.src = '/js/ui-attention-badge.js?rerun=' + Date.now();
  document.head.appendChild(script);
  return true;
}())
JS;
        };
        $pill = static function () use (&$page): ?array {
            $v = ibb($page, '(function () { var b = document.getElementById("sess-offline"); return b ? { hidden: b.hidden, text: window.__ib.norm(b.textContent), flag: document.documentElement.getAttribute("data-offline") } : null; }())');

            return is_array($v) ? $v : null;
        };
        foreach (['/attention', '/loose-ends'] as $path) {
            foreach ([false, true] as $cached) {
                $label = "{$path} " . ($cached ? 'cached' : 'fresh');
                ($stack['state'])(['attention' => attn_populated(), 'count' => ['ok' => true, 'count' => 3, 'stale' => false]]);
                assert_true(ibb_open($page, $base, $path, [], true, 0), "{$label}: loads");
                $first = wait_for($pill, static fn (?array $v): bool => $v !== null && $v['hidden'] === true, 3.0);
                assert_equal(true, $first['hidden'] ?? null, "{$label}: a normal load shows no pill");
                assert_true(count(($stack['requests'])('attention_count')) >= 1, "{$label}: the page read /attention-count");
                assert_equal(true, ibb($page, str_replace('{$flag}', $cached ? 'true' : 'false', $rerun($cached))), "{$label}: the stray signal and a second read are sent");
                $shown = wait_for($pill, static fn (?array $v): bool => $v !== null && $v['hidden'] === false, 0.3);
                $after = wait_for($pill, static fn (?array $v): bool => $v !== null && ($v['hidden'] === false) === $cached, 4.0);
                usleep(300000);
                $after = $pill();
                if ($cached) {
                    assert_equal([false, '1'], [$after['hidden'] ?? null, $after['flag'] ?? null], "{$label}: a cached answer leaves the pill shown");
                    assert_contains('Offline - saved 3 h ago', (string)($after['text'] ?? ''), "{$label}: the pill says when the copy was saved");
                } else {
                    assert_equal([true, null], [$after['hidden'] ?? null, $after['flag'] ?? null], "{$label}: a fresh 200 hides the pill the stray signal raised");
                }
            }
        }
    });

    $group('continue: one tap, one request, disabled in flight, then Started', static function () use ($stack, $base, &$page, $line, $tap, $started): void {
        ($stack['state'])(['attention' => attn_populated(), 'count' => ['ok' => true, 'count' => 2, 'stale' => false], 'delay_ms' => ['attention_continue' => 700],
            'continue_replies' => [['ok' => true, 'name' => 'claude-headless-9991', 'step_id' => 101]]]);
        assert_true(ibb_open($page, $base, '/attention', [], true, 0), 'the page loads');
        $l = wait_for($line, static fn (?array $v): bool => $v !== null && $v['button'] !== null, 4.0);
        assert_equal(['Continue', false], [$l['button']['text'] ?? null, $l['button']['disabled'] ?? null], 'plan 100 has an enabled Continue button');
        assert_equal([], ($stack['requests'])('attention_continue'), 'loading the page sent nothing');
        assert_true($tap(), 'the tap lands');
        ibb($page, '(function () { var b = document.querySelector("details[data-plan=\"100\"] button[data-act=\"attention-continue\"]"); if (b) { b.click(); b.click(); } return true; }())');
        $during = $line();
        assert_equal(true, $during['button']['disabled'] ?? null, 'the button is disabled while the request is in flight');
        wait_for(static fn (): array => ($stack['requests'])('attention_continue'), static fn (array $r): bool => count($r) >= 1, 3.0);
        $after = wait_for($line, static fn (?array $v): bool => $v !== null && $v['button'] === null, 5.0);
        assert_equal(null, is_array($after) && array_key_exists('button', $after) ? $after['button'] : 'missing', 'the Continue button is gone');
        assert_equal([['text' => 'Started', 'href' => '/session?session=claude-headless-9991']], $started($after), 'replaced by a Started link to the new session');
        usleep(600000);
        $sent = ($stack['requests'])('attention_continue');
        assert_equal(1, count($sent), 'exactly one request for a tap and two extra clicks while pending');
        assert_equal(['attention_continue', '100'], [$sent[0]['action'] ?? null, (string)($sent[0]['plan_id'] ?? '')], 'with the plan id');
    });

    $group('continue: an unknown outcome stays disabled and asks for a session check', static function () use ($stack, $base, &$page, $line, $tap, $started): void {
        foreach (['missing session name', 'invalid JSON', 'transport failure'] as $scenario) {
            ($stack['state'])(['attention' => attn_populated(), 'count' => ['ok' => true, 'count' => 2, 'stale' => false], 'continue_replies' => [['ok' => true]]]);
            assert_true(ibb_open($page, $base, '/attention', [], true, 0), "{$scenario}: the page loads");
            wait_for($line, static fn (?array $value): bool => $value !== null && $value['button'] !== null, 4.0);
            if ($scenario !== 'missing session name') {
                $mode = json_encode($scenario);
                $mock = <<<'JS'
(function (mode) {
  window.__attentionAttempts = 0;
  window.XMLHttpRequest = function () {
    this.open = function () {};
    this.setRequestHeader = function () {};
    this.send = function () {
      window.__attentionAttempts++;
      var request = this;
      window.setTimeout(function () {
        if (mode === 'transport failure') { request.onerror(); }
        else { request.status = 200; request.responseText = '{invalid JSON'; request.onload(); }
      }, 0);
    };
  };
  return true;
})(MODE)
JS;
                assert_equal(true, ibb($page, str_replace('MODE', (string)$mode, $mock)), "{$scenario}: the deterministic transport fixture is installed");
            }
            assert_true($tap(), "{$scenario}: the tap lands");
            $after = wait_for($line, static fn (?array $value): bool => $value !== null && str_contains((string)($value['msg'] ?? ''), 'unknown'), 4.0);
            assert_equal(true, $after['button']['disabled'] ?? null, "{$scenario}: the button stays disabled");
            foreach (['unknown', 'Reload', 'check sessions'] as $guidance) {
                assert_contains($guidance, (string)($after['msg'] ?? ''), "{$scenario}: recovery guidance includes {$guidance}");
            }
            assert_equal([], $started($after), "{$scenario}: no successful Started link is shown");
            $tap();
            $tap();
            usleep(250000);
            if ($scenario === 'missing session name') {
                assert_equal(1, count(($stack['requests'])('attention_continue')), 'a malformed success reply cannot be retried by clicking again');
            } else {
                assert_equal(1, ibb($page, 'window.__attentionAttempts'), "{$scenario}: later clicks do not send a second request");
                assert_equal([], ($stack['requests'])('attention_continue'), "{$scenario}: the transport fixture touched no real host action");
            }
        }
    });

    $group('continue: a refusal shows its message, re-enables the button and allows a retry', static function () use ($stack, $base, &$page, $line, $tap, $started): void {
        ($stack['state'])(['attention' => attn_populated(), 'count' => ['ok' => true, 'count' => 2, 'stale' => false], 'continue_replies' => [
            ['ok' => false, 'message' => 'The Claude quota is at 95% (park line 90%), so nothing was started'],
            ['ok' => true, 'name' => 'claude-headless-9992', 'step_id' => 101],
        ]]);
        assert_true(ibb_open($page, $base, '/attention', [], true, 0), 'the page loads');
        wait_for($line, static fn (?array $v): bool => $v !== null && $v['button'] !== null, 4.0);
        assert_true($tap(), 'the first tap lands');
        $failed = wait_for($line, static fn (?array $v): bool => $v !== null && str_contains((string)($v['msg'] ?? ''), 'quota'), 4.0);
        assert_contains('The Claude quota is at 95% (park line 90%), so nothing was started', (string)($failed['msg'] ?? ''), 'the refusal is in [data-attn-msg]');
        $failed = wait_for($line, static fn (?array $v): bool => ($v['button']['disabled'] ?? true) === false, 3.0);
        assert_equal(['Continue', false], [$failed['button']['text'] ?? null, $failed['button']['disabled'] ?? null], 'the button is enabled again with its label');
        assert_equal([], $started($failed), 'no Started link after a refusal');
        assert_equal(1, count(($stack['requests'])('attention_continue')), 'one request so far');
        assert_true($tap(), 'the second tap lands');
        $after = wait_for($line, static fn (?array $v): bool => $v !== null && $started($v) !== [], 4.0);
        assert_equal([['text' => 'Started', 'href' => '/session?session=claude-headless-9992']], $started($after), 'the retry starts the step');
        assert_equal(2, count(($stack['requests'])('attention_continue')), 'two requests in all, one per tap');
    });
    $group('form: Continue in form opens the New Session form prefilled', static function () use ($stack, $base, &$page): void {
        $dir = sys_get_temp_dir() . '/sessioneer-attn-form-' . getmypid();
        @mkdir($dir, 0700, true);
        $attention = attn_populated();
        $attention['plans'][0]['launch'] = ['workdir' => '/not/used', 'agent' => 'claude', 'profile' => 'work', 'model' => null];
        ($stack['state'])(['attention' => $attention, 'count' => ['ok' => true, 'count' => 2, 'stale' => false],
            'prefill_reply' => ['ok' => true, 'mode' => 'continue', 'prompt' => "RESUME PACKET\nline two", 'task_id' => 101, 'workdir' => $dir, 'note' => null]]);
        assert_true(ibb_open($page, $base, '/attention', [], true, 0), 'the page loads');
        $click = '(function () { var b = document.querySelector("details[data-plan=\"100\"] button[data-act=\"attention-form\"][data-mode=\"continue\"]"); if (!b) { return false; } b.click(); b.click(); return true; }())';
        $spy = '(function () { var set = Storage.prototype.setItem; Storage.prototype.setItem = function (k, v) { if (this === window.sessionStorage && k === "ui-new-prefill") { localStorage.setItem("probe-prefill", v); } return set.call(this, k, v); }; return true; }())';
        assert_true(ibb($page, $spy) === true, 'the storage spy is installed');
        assert_true(ibb($page, $click) === true, 'the tap lands');
        $form = wait_for(static fn () => ibb($page, '(function () { var d = document.getElementById("ui-new-dialog"); return d ? { open: d.open, prompt: document.getElementById("ui-new-prompt").value, task: document.getElementById("ui-new-task").value, url: location.pathname } : { url: location.pathname }; }())'),
            static fn ($v): bool => is_array($v) && ($v['open'] ?? false) === true && ($v['prompt'] ?? '') !== '', 6.0);
        assert_equal(['/', true, "RESUME PACKET\nline two", '101'], [$form['url'] ?? null, $form['open'] ?? null, $form['prompt'] ?? null, $form['task'] ?? null],
            'the dashboard opens the form with the prompt and the Dibs task');
        $sent = ($stack['requests'])('attention_prefill');
        assert_equal([['attention_prefill', '100', 'continue']], array_map(static fn (array $r): array => [$r['action'] ?? null, (string)($r['plan_id'] ?? ''), $r['mode'] ?? null], $sent),
            'one request for a tap and a second click while pending');
        $stored = json_decode((string)ibb($page, 'localStorage.getItem("probe-prefill")'), true);
        assert_equal(['agent' => 'claude', 'prompt' => "RESUME PACKET\nline two", 'workdir' => $dir, 'profile' => 'work', 'task' => '101'], $stored,
            'the stored prefill: the reply workdir over the card hint, the card profile, no model when the card has none');
        @rmdir($dir);
    });

    $group('form: New manager is a Claude session with no model hint', static function () use ($stack, $base, &$page): void {
        $attention = attn_populated();
        $attention['plans'][0]['launch'] = ['workdir' => null, 'agent' => 'ollama', 'profile' => 'work', 'model' => 'tiny'];
        ($stack['state'])(['attention' => $attention, 'count' => ['ok' => true, 'count' => 2, 'stale' => false],
            'prefill_reply' => ['ok' => true, 'mode' => 'manager', 'prompt' => 'MANAGER', 'task_id' => 100, 'workdir' => null, 'note' => null]]);
        assert_true(ibb_open($page, $base, '/attention', [], true, 0), 'the page loads');
        $spy = '(function () { var set = Storage.prototype.setItem; Storage.prototype.setItem = function (k, v) { if (this === window.sessionStorage && k === "ui-new-prefill") { localStorage.setItem("probe-prefill", v); } return set.call(this, k, v); }; return true; }())';
        assert_true(ibb($page, $spy) === true, 'the storage spy is installed');
        assert_true(ibb($page, '(function () { document.querySelector("details[data-plan=\"100\"] button[data-act=\"attention-form\"][data-mode=\"manager\"]").click(); return true; }())') === true, 'the tap lands');
        $stored = wait_for(static fn () => json_decode((string)ibb($page, 'localStorage.getItem("probe-prefill")'), true), static fn ($v): bool => is_array($v), 4.0);
        assert_equal(['agent' => 'claude', 'prompt' => 'MANAGER', 'profile' => 'work', 'task' => '100'], $stored, 'claude, the account kept, no model and no folder');
    });

    $group('form: a refusal shows its message and re-enables the button', static function () use ($stack, $base, &$page): void {
        ($stack['state'])(['attention' => attn_populated(), 'count' => ['ok' => true, 'count' => 2, 'stale' => false], 'prefill_reply' => ['ok' => false, 'message' => 'Plan 100 is not open']]);
        assert_true(ibb_open($page, $base, '/attention', [], true, 0), 'the page loads');
        $probe = static fn () => ibb($page, '(function () { var d = document.querySelector("details[data-plan=\"100\"]"); var b = d.querySelector("button[data-act=\"attention-form\"][data-mode=\"manager\"]"); return { msg: window.__ib.norm(d.querySelector("[data-attn-msg]").textContent), disabled: b.disabled, url: location.pathname }; }())');
        assert_true(ibb($page, '(function () { document.querySelector("details[data-plan=\"100\"] button[data-act=\"attention-form\"][data-mode=\"manager\"]").click(); return true; }())') === true, 'the tap lands');
        $after = wait_for($probe, static fn ($v): bool => is_array($v) && str_contains((string)($v['msg'] ?? ''), 'not open') && ($v['disabled'] ?? true) === false, 4.0);
        assert_equal(['Plan 100 is not open', false, '/attention'], [$after['msg'] ?? null, $after['disabled'] ?? null, $after['url'] ?? null], 'the message shows, the button is enabled again and the page stays');
        assert_equal(null, ibb($page, 'sessionStorage.getItem("ui-new-prefill")'), 'nothing is stored for the form');
    });
} finally {
    cdp_shutdown($browser);
}

test_exit();
