<?php
declare(strict_types=1);

/**
 * The dashboard's "Dropped work" group in a real headless Chrome, at 390x844 (phone) and 1440x900 (wide layout), against
 * the recording fake host agent tests/fixtures/dropped_agent.php (it logs every `dropped_resume` request and never starts
 * a session). Written before the implementation, from the Contract only. Intent notes per group:
 *  - section: #ui-dropped is shown inside #ui-panel-sessions, in #ui-dropped-slot directly after #ui-cards, headed
 *    "Dropped work (N)", with a row per item (title, #id, how chip, workdir basename, git summary) and a Resume in new
 *    worker button, disabled for an item that cannot be resumed; a hostile title is text, never markup; long strings do
 *    not make the page scroll sideways;
 *  - quiet page: loading the page and letting it poll makes ZERO `dropped_resume` requests; nothing but a tap starts one;
 *  - tap: one tap sends exactly one request {action: dropped_resume, task_id}, disables the button while it is in flight,
 *    then swaps it for a "Started" label linking to /session?session=<name> (a plain label when the reply has no name)
 *    and leaves the other rows alone;
 *  - double tap: two clicks in a row, and a click while the first is pending, still send one request;
 *  - failure: a refusal shows its message in the toast, re-enables the button, and a second tap sends a second request;
 *  - absent: no dropped_work key, ok false or no items draws no section (the empty slot stays);
 *  - wide layout: at >= 1100px the section sits in the sidebar column (not wider than it) inside the sessions panel.
 * Skips (exit 0) when no Chrome is installed.
 */

require __DIR__ . '/lib/assert.php';
require __DIR__ . '/lib/dropped.php';
require __DIR__ . '/lib/inbox_browser.php';

$scratch = sys_get_temp_dir() . '/sessioneer-test-dropped-ui-' . getmypid();
$rows = [inbox_ui_row('dr-a', 'idle'), inbox_ui_row('dr-b', 'running')];
$items = [
    dropped_item(101, ['title' => 'Fix the login redirect', 'how' => 'lapsed', 'workdir' => '/home/user/www/alpha-app', 'git' => ['branch' => 'feat/login', 'dirty' => 2, 'unpushed' => 1], 'can_resume' => true]),
    dropped_item(102, ['title' => 'Old codex task', 'how' => 'abandoned', 'agent' => 'codex', 'workdir' => null, 'git' => null, 'can_resume' => false]),
];

$stack = dropped_start_stack($scratch, ['rows' => $rows, 'list_extra' => ['dropped_work' => dropped_work($items)]]);
$base = $stack['base'];
$logPath = $stack['log_path'];
register_shutdown_function(static function () use ($stack): void {
    ($stack['stop'])();
});

$chrome = ibb_chrome();

if ($chrome === null) {
    test_exit();
}

[$browser, $page] = $chrome;

/** Writes the host state (the dropped_work key, the replies, delays) and clears the request log. @param array<string, mixed> $state */
$set = static function (array $state) use ($stack, $rows): void {
    ($stack['state'])($state + ['rows' => $rows]);
    ($stack['clear_log'])();
};
$withWork = static fn (array $list, array $state = []): array => ['list_extra' => ['dropped_work' => dropped_work($list)]] + $state;

/** @return list<array<string, mixed>> the dropped_resume requests the host has seen */
$requests = static fn (): array => array_map(static fn (array $r): array => array_diff_key($r, ['_t' => 1]), inbox_requests($logPath, 'dropped_resume'));

/** Everything the tests read of the section, in one call; null when there is no section. */
const DRB_STATE = <<<'JS'
(function () {
  var s = document.getElementById('ui-dropped');
  var slot = document.getElementById('ui-dropped-slot');
  var cards = document.getElementById('ui-cards');
  function button(id) {
    var e = s && s.querySelector('button[data-act="dropped-resume"][data-task="' + id + '"]');
    return e ? { disabled: e.disabled, shown: window.__ib.shown(e), text: e.textContent.trim(), title: e.getAttribute('title') || '', type: e.getAttribute('type'), height: e.getBoundingClientRect().height } : null;
  }
  var r = s ? s.getBoundingClientRect() : null;
  return {
    section: !!s, slot: !!slot, shown: !!s && window.__ib.shown(s),
    text: s ? window.__ib.norm(s.innerText) : '',
    heading: s ? window.__ib.norm((s.querySelector('h2, h3, summary, header') || s).textContent) : '',
    b101: button(101), b102: button(102), b201: button(201),
    buttons: s ? s.querySelectorAll('button[data-act="dropped-resume"]').length : 0,
    links: s ? Array.prototype.map.call(s.querySelectorAll('a'), function (a) { return { text: window.__ib.norm(a.textContent), href: a.getAttribute('href') }; }) : [],
    imgs: s ? s.querySelectorAll('img, script, svg').length : 0,
    inPanel: !!s && !!s.closest('#ui-panel-sessions'),
    afterCards: !!slot && !!cards && cards.nextElementSibling === slot && slot.contains(s),
    left: r ? r.left : null, right: r ? r.right : null, width: r ? r.width : null, top: r ? r.top : null,
    pageOverflow: document.documentElement.scrollWidth > window.innerWidth + 1,
    pwned: typeof window.__pwned !== 'undefined',
    toast: (function () { var t = document.getElementById('ui-toast'); return t && !t.hidden ? window.__ib.norm(t.textContent) : ''; }())
  };
}())
JS;

/** @return array<string, mixed> */
$state = static function () use (&$page): array {
    $value = ibb($page, DRB_STATE);

    return is_array($value) ? $value : ['section' => false, 'unreadable' => true];
};

/** Polls $probe until $ok accepts its result (or the timeout) and returns the last result. */
function drb_until(callable $probe, callable $ok, float $timeout = 5.0): mixed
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

/** Loads the dashboard (clean storage) and waits for the dropped section or, with $expectSection false, for the session cards. */
$open = static function (bool $expectSection = true) use (&$page, $base, $state): bool {
    if (!ibb_open($page, $base, '/', [], true, 2)) {
        return false;
    }

    return !$expectSection || drb_until($state, static fn (array $s): bool => $s['section'] === true, 4.0)['section'] === true;
};

/** Clicks a Resume button the way a finger does (a real click event on the element); true when it was found. */
$tap = static fn (int $id): bool => ibb($page, '(function () { var b = document.querySelector("#ui-dropped button[data-act=\"dropped-resume\"][data-task=\"' . $id . '\"]"); if (!b) { return false; } b.click(); return true; }())') === true;

/** One test group; a thrown error or a console error is a failure of that group only. */
$group = static function (string $title, callable $body) use (&$page): void {
    inbox_group($title, static function () use ($body, &$page): void {
        $body();
        assert_equal([], cdp_drain_console_errors($page), 'no uncaught exception or console error');
    });
};

try {
    foreach (ibb_viewports() as [$width, $height, $mobile]) {
        $tag = "{$width}px";
        cdp_set_viewport($page, $width, $height, 1.0, $mobile);

        $group("{$tag}: the section", static function () use ($set, $withWork, $items, $open, $state, $tag, $requests): void {
            $set($withWork($items));
            assert_true($open(), "{$tag}: the dashboard loads with the dropped section");
            $s = $state();
            assert_equal(true, $s['shown'] ?? null, "{$tag}: the section is visible");
            assert_equal('Dropped work (2)', $s['heading'] ?? null, "{$tag}: headed 'Dropped work (2)'");
            assert_equal(true, $s['inPanel'] ?? null, "{$tag}: inside #ui-panel-sessions");
            assert_equal(true, $s['afterCards'] ?? null, "{$tag}: in #ui-dropped-slot, directly after #ui-cards");
            assert_equal(2, $s['buttons'] ?? null, "{$tag}: two Resume buttons");
            foreach (['Fix the login redirect', '#101', 'lapsed', 'alpha-app', 'feat/login', 'Old codex task', '#102', 'abandoned'] as $needle) {
                assert_contains($needle, (string)($s['text'] ?? ''), "{$tag}: the section text has '{$needle}'");
            }
            assert_true(!str_contains((string)($s['text'] ?? ''), '/home/user/www'), "{$tag}: the workdir shows as its basename only");
            assert_equal('Resume in new worker', $s['b101']['text'] ?? null, "{$tag}: 101: the button label");
            assert_equal(false, $s['b101']['disabled'] ?? null, "{$tag}: 101: enabled");
            assert_equal(true, $s['b101']['shown'] ?? null, "{$tag}: 101: visible");
            assert_equal('button', $s['b101']['type'] ?? null, "{$tag}: 101: type=button");
            assert_true(($s['b101']['height'] ?? 0) >= 28, "{$tag}: 101: a tappable height (" . round((float)($s['b101']['height'] ?? 0)) . 'px)');
            assert_equal(true, $s['b102']['disabled'] ?? null, "{$tag}: 102 (can_resume false): disabled");
            assert_true(trim((string)($s['b102']['title'] ?? '')) !== '', "{$tag}: 102: with a title that says why");
            assert_equal(false, $s['pageOverflow'] ?? null, "{$tag}: the page does not scroll sideways");
            assert_equal([], $requests(), "{$tag}: opening the page made no dropped_resume request");
        });

        $group("{$tag}: a disabled button does nothing", static function () use ($set, $withWork, $items, $open, $tap, $requests, $tag): void {
            $set($withWork($items));
            assert_true($open(), "{$tag}: loads");
            $tap(102);
            usleep(700000);
            assert_equal([], $requests(), "{$tag}: tapping the disabled button sent nothing");
        });

        $group("{$tag}: loading and polling never resume anything", static function () use ($set, $withWork, $items, $open, $requests, $state, $tag): void {
            $set($withWork($items));
            assert_true($open(), "{$tag}: loads");
            usleep(4200000);
            assert_equal([], $requests(), "{$tag}: after 4 s (a poll cycle at the default 3 s) there is still no dropped_resume request");
            assert_equal(true, $state()['shown'] ?? null, "{$tag}: and the section survives the polling");
            assert_equal(2, $state()['buttons'] ?? null, "{$tag}: with both buttons");
        });

        $group("{$tag}: one tap, one request, then Started", static function () use ($set, $withWork, $items, $open, $tap, $requests, $state, $tag): void {
            $set($withWork($items, ['delay_ms' => ['dropped_resume' => 700], 'dropped_replies' => [['ok' => true, 'name' => 'claude-headless-9990', 'packet' => 'p']]]));
            assert_true($open(), "{$tag}: loads");
            assert_true($tap(101), "{$tag}: the tap lands on the 101 button");
            $during = $state();
            assert_equal(true, $during['b101']['disabled'] ?? null, "{$tag}: the button is disabled while the request is in flight");
            $sent = drb_until($requests, static fn (array $r): bool => count($r) >= 1, 3.0);
            assert_equal([['action' => 'dropped_resume', 'task_id' => '101']], $sent, "{$tag}: exactly one request, {action, task_id} with the id as a digits-only string");
            $after = drb_until($state, static fn (array $s): bool => ($s['b101'] ?? null) === null, 5.0);
            assert_true(array_key_exists('b101', $after) && $after['b101'] === null, "{$tag}: the 101 button is gone");
            assert_equal([['text' => 'Started', 'href' => '/session?session=claude-headless-9990']], $after['links'] ?? null, "{$tag}: replaced by a 'Started' link to the new session");
            assert_equal(true, $after['b102']['disabled'] ?? null, "{$tag}: 102's row is not touched (its button is still there and still disabled)");
            assert_equal(2, substr_count((string)($after['text'] ?? ''), '#10'), "{$tag}: both rows are still listed (nothing else was removed)");
            assert_equal('Dropped work (2)', $after['heading'] ?? null, "{$tag}: the heading is unchanged");
            usleep(600000);
            assert_equal(1, count($requests()), "{$tag}: still exactly one request in total");
        });

        $group("{$tag}: a reply with no session name still says Started", static function () use ($set, $withWork, $items, $open, $tap, $requests, $state, $tag): void {
            $set($withWork($items, ['dropped_replies' => [['ok' => true]]]));
            assert_true($open(), "{$tag}: loads");
            assert_true($tap(101), "{$tag}: tap");
            $after = drb_until($state, static fn (array $s): bool => ($s['b101'] ?? null) === null, 4.0);
            assert_contains('Started', (string)($after['text'] ?? ''), "{$tag}: the row says Started");
            assert_equal([], array_values(array_filter($after['links'] ?? [], static fn (array $l): bool => str_contains((string)$l['href'], 'session='))), "{$tag}: with no session link to invent");
            assert_equal(1, count($requests()), "{$tag}: one request");
        });

        $group("{$tag}: a double tap and a tap while pending send one request", static function () use ($set, $withWork, $items, $open, $requests, $state, $tag, &$page): void {
            $set($withWork($items, ['delay_ms' => ['dropped_resume' => 900]]));
            assert_true($open(), "{$tag}: loads");
            ibb($page, '(function () { var b = document.querySelector("#ui-dropped button[data-task=\"101\"]"); b.click(); b.click(); b.dispatchEvent(new MouseEvent("click", { bubbles: true, cancelable: true })); return true; }())');
            usleep(300000);
            ibb($page, '(function () { var b = document.querySelector("#ui-dropped button[data-task=\"101\"]"); if (b) { b.click(); b.dispatchEvent(new MouseEvent("click", { bubbles: true, cancelable: true })); } return true; }())');
            drb_until($requests, static fn (array $r): bool => count($r) >= 1, 3.0);
            usleep(1800000);
            assert_equal([['action' => 'dropped_resume', 'task_id' => '101']], $requests(), "{$tag}: exactly one request for three clicks in a row and two more while it is pending");
            $after = drb_until($state, static fn (array $s): bool => ($s['b101'] ?? null) === null, 3.0);
            assert_equal(1, count($after['links'] ?? []), "{$tag}: and one Started link");
        });

        $group("{$tag}: two different rows are independent", static function () use ($set, $withWork, $open, $tap, $requests, $state, $tag): void {
            $both = [dropped_item(101), dropped_item(201, ['title' => 'Second one'])];
            $set($withWork($both, ['dropped_replies' => [['ok' => true, 'name' => 'claude-headless-1'], ['ok' => true, 'name' => 'claude-headless-2']]]));
            assert_true($open(), "{$tag}: loads with two resumable items");
            assert_true($tap(101) && $tap(201), "{$tag}: tap both");
            drb_until($requests, static fn (array $r): bool => count($r) >= 2, 4.0);
            assert_equal(['101', '201'], array_map(static fn (array $r): string => (string)$r['task_id'], (static function () use ($requests): array { $r = $requests(); usort($r, static fn (array $a, array $b): int => (int)$a['task_id'] <=> (int)$b['task_id']); return $r; })()), "{$tag}: one request per row, each with its own id");
            $after = drb_until($state, static fn (array $s): bool => count($s['links'] ?? []) >= 2, 4.0);
            assert_equal(2, count($after['links'] ?? []), "{$tag}: both rows end with a Started link");
        });

        $group("{$tag}: a refusal shows its message and allows a retry", static function () use ($set, $withWork, $items, $open, $tap, $requests, $state, $tag): void {
            $set($withWork($items, ['dropped_replies' => [
                ['ok' => false, 'message' => 'Claude quota is at 93%, too high to start a worker'],
                ['ok' => true, 'name' => 'claude-headless-9991'],
            ]]));
            assert_true($open(), "{$tag}: loads");
            assert_true($tap(101), "{$tag}: tap");
            $failed = drb_until($state, static fn (array $s): bool => str_contains((string)($s['toast'] ?? ''), 'quota'), 4.0);
            assert_contains('Claude quota is at 93%, too high to start a worker', (string)($failed['toast'] ?? ''), "{$tag}: the host message is in the toast");
            $failed = drb_until($state, static fn (array $s): bool => ($s['b101']['disabled'] ?? true) === false, 3.0);
            assert_equal(false, $failed['b101']['disabled'] ?? null, "{$tag}: the button is enabled again");
            assert_equal('Resume in new worker', $failed['b101']['text'] ?? null, "{$tag}: with its label");
            assert_equal([], $failed['links'] ?? null, "{$tag}: no Started link after a refusal");
            assert_equal(1, count($requests()), "{$tag}: one request so far");
            assert_true($tap(101), "{$tag}: tap again");
            $after = drb_until($state, static fn (array $s): bool => count($s['links'] ?? []) === 1, 4.0);
            assert_equal([['text' => 'Started', 'href' => '/session?session=claude-headless-9991']], $after['links'] ?? null, "{$tag}: the retry starts it");
            assert_equal([['action' => 'dropped_resume', 'task_id' => '101'], ['action' => 'dropped_resume', 'task_id' => '101']], $requests(), "{$tag}: two requests in all, one per tap");
        });

        $group("{$tag}: a dead host is a message and a retry, not a stuck button", static function () use ($set, $withWork, $items, $open, $tap, $state, $tag): void {
            $set($withWork($items, ['dropped_replies' => [['not' => 'a reply with ok']]]));
            assert_true($open(), "{$tag}: loads");
            assert_true($tap(101), "{$tag}: tap");
            $after = drb_until($state, static fn (array $s): bool => ($s['b101']['disabled'] ?? true) === false, 4.0);
            assert_equal(false, $after['b101']['disabled'] ?? null, "{$tag}: a reply without ok re-enables the button");
            assert_true(trim((string)($after['toast'] ?? '')) !== '', "{$tag}: and says something in the toast");
        });

        $group("{$tag}: hostile and very long strings", static function () use ($set, $withWork, $open, $state, $requests, $tag): void {
            $long = str_repeat('Averyveryverylongunbrokenword', 12);
            $set($withWork([
                dropped_item(101, ['title' => '<img src=x onerror="window.__pwned=1"><script>window.__pwned=1</script> "quoted" & done', 'how' => '<b>x</b>', 'git' => ['branch' => '"><svg onload="window.__pwned=1">', 'dirty' => 1, 'unpushed' => 0]]),
                dropped_item(201, ['title' => $long, 'workdir' => '/home/user/www/' . str_repeat('deep-directory-name-', 8), 'git' => ['branch' => 'feature/' . str_repeat('long-branch-', 10), 'dirty' => 100, 'unpushed' => 100]]),
            ]));
            assert_true($open(), "{$tag}: loads");
            usleep(400000);
            $s = $state();
            assert_equal(0, $s['imgs'] ?? null, "{$tag}: no injected img, script or svg element in the section");
            assert_equal(false, $s['pwned'] ?? null, "{$tag}: no payload ran");
            assert_contains('<img src=x onerror="window.__pwned=1">', (string)($s['text'] ?? ''), "{$tag}: the hostile title is shown as text");
            assert_equal(false, $s['pageOverflow'] ?? null, "{$tag}: a 360-character word and a long path do not make the page scroll sideways");
            assert_equal([], $requests(), "{$tag}: nothing was requested");
        });

        $group("{$tag}: no section when there is nothing to show", static function () use ($set, $items, $open, $state, $tag): void {
            foreach ([
                'the key absent' => [],
                'ok false' => ['list_extra' => ['dropped_work' => ['ok' => false, 'items' => []]]],
                'ok false with items' => ['list_extra' => ['dropped_work' => ['ok' => false, 'items' => $items]]],
                'ok true and no items' => ['list_extra' => ['dropped_work' => ['ok' => true, 'items' => [], 'fetched_at' => time()]]],
            ] as $label => $hostState) {
                $set($hostState);
                assert_true($open(false), "{$tag}: {$label}: the dashboard still loads");
                usleep(500000);
                $s = $state();
                assert_equal(false, $s['section'] ?? null, "{$tag}: {$label}: no #ui-dropped section");
                assert_equal(true, $s['slot'] ?? null, "{$tag}: {$label}: the empty #ui-dropped-slot is there");
                assert_equal(0, $s['buttons'] ?? null, "{$tag}: {$label}: no Resume button");
                assert_true(!str_contains((string)ibb($GLOBALS['page'], 'document.body.innerText'), 'Dropped work'), "{$tag}: {$label}: the words 'Dropped work' appear nowhere");
            }
        });
    }

    cdp_set_viewport($page, 1440, 900, 1.0, false);
    $group('1440px: the wide layout keeps the group in the sidebar', static function () use ($set, $withWork, $items, $open, $state, $requests, &$page): void {
        $set($withWork($items));
        assert_true($open(), 'wide: the dashboard loads');
        $s = $state();
        assert_equal(true, $s['shown'] ?? null, 'wide: the section is visible');
        assert_equal(true, $s['inPanel'] ?? null, 'wide: inside #ui-panel-sessions');
        assert_equal(true, $s['afterCards'] ?? null, 'wide: directly after #ui-cards');
        assert_true(($s['width'] ?? 9999) <= 380.5, 'wide: no wider than the 380px sidebar (' . round((float)($s['width'] ?? 0)) . 'px)');
        assert_true(($s['left'] ?? -1) >= 0 && ($s['right'] ?? 9999) <= 400, 'wide: and inside the left column (' . round((float)($s['left'] ?? 0)) . '..' . round((float)($s['right'] ?? 0)) . ')');
        assert_equal(true, ibb($page, "(function () { var s = document.getElementById('ui-dropped'); return s.scrollWidth <= s.clientWidth + 1; }())"), 'wide: with no horizontal overflow inside it');
        assert_equal(true, ibb($page, "(function () { var c = document.querySelector('.ui-card[data-session]'); var s = document.getElementById('ui-dropped'); return !!c && c.getBoundingClientRect().top < s.getBoundingClientRect().top; }())"), 'wide: below the session cards, not above them');
        assert_equal([], $requests(), 'wide: no request until a tap');
    });
} finally {
    cdp_shutdown($browser);
}

test_exit();
