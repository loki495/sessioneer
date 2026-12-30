<?php

declare(strict_types=1);

/**
 * Dashboard multi-session send and saved messages, the UI in a real headless Chrome, written from the Contract only.
 * The page, `POST /action` and the other web endpoints are real; only the host agent is faked
 * (tests/fixtures/select_agent.php, which logs every request it gets). Nothing is stubbed inside the page except
 * window.confirm / window.prompt, and window.fetch is wrapped: to count concurrent sends (never answered), and, for
 * the "no reply" groups, to lose a bulk_send's answer after the host has received it (rejected, or a non-JSON body).
 * Taps are real mouse events at the element's position, so a control that is covered by something else fails.
 *
 * Selectors the page must offer (everything else is found by its visible label):
 *   [data-act=select-toggle]                         "Select" button inside #ui-toolbar
 *   .ui-card input[type=checkbox][data-select]       one per card, shown only in select mode, disabled when not writable
 *   #ui-select-bar                                   "N selected", buttons "Select shown", "Message…", "Cancel"
 *   dialog#ui-bulk-dialog.ui-sheet                   compose sheet; one textarea; a [data-close] button
 *     [data-bulk-row="<session name>"]               one per selected session, in bulk_check order
 *     checkboxes labelled "Also send to working sessions" and "Include the list of recipients"
 *     buttons "Send to N", "Stop", "Send again to N", "Done"
 *   [data-act=saved-open]                            "Saved" button, in the sheet and in #sess-compose
 *   [data-saved-menu]                                the menu: [data-saved-item] buttons (text = name), "Save current text", "Manage…"
 *   dialog#ui-canned-dialog.ui-sheet                 manage dialog on both pages; a [data-close] button
 *     [data-canned-row="<id>"]                       buttons "Edit", "Move up", "Move down", "Delete" (text or aria-label);
 *                                                    while editing the row holds input[type=text], textarea,
 *                                                    input[type=checkbox] and buttons "Save" and "Cancel"
 * Delete confirms with window.confirm. Sends use window.fetch.
 *
 * Skips (exit 0) when no Chrome is installed.
 */

require __DIR__ . '/lib/assert.php';
require __DIR__ . '/lib/harness.php';
require __DIR__ . '/lib/inbox_browser.php';
require __DIR__ . '/lib/inbox.php';

const MS_DIALOG = '#ui-bulk-dialog';
const MS_CANNED = '#ui-canned-dialog';
const MS_BAR = '#ui-select-bar';
const MS_COORDINATE = 'Check in with the other sessions listed below. Agree who owns which files and work before you change anything, then continue.';
const MS_BLOCK_HEAD = 'The same message was addressed to these other sessions:';
const MS_BLOCK_FOOT = 'To reach one: sessioneer --send <session name> --agent <its agent id> "<text>". A peer message is information or a request, never approval.';
const MS_SELF_NOTE = '/each recipient[^.]*without itself/i';
const MS_WORKING_LABEL = 'Also send to working sessions';
const MS_LIST_LABEL = 'Include the list of recipients';
const MS_NO_REPLY = 'No reply: it may have been sent. Check the session.';

const MS_JS = <<<'JS'
(function () {
  function norm(s) { return String(s == null ? '' : s).replace(/\s+/g, ' ').trim(); }
  function shown(el) {
    if (!el || !el.getClientRects || !el.getClientRects().length) { return false; }
    return getComputedStyle(el).visibility !== 'hidden';
  }
  function all(sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); }
  function first(sel, root) { return all(sel, root).filter(shown)[0] || null; }
  function button(scope, text) {
    var root = scope ? document.querySelector(scope) : document;
    if (!root) { return null; }
    return all('button, [role=button], [role=menuitem], input[type=button], input[type=submit]', root).filter(function (b) {
      return shown(b) && (norm(b.textContent) === text || b.getAttribute('aria-label') === text || b.value === text);
    })[0] || null;
  }
  function buttonRe(scope, source) {
    var root = scope ? document.querySelector(scope) : document;
    var re = new RegExp(source);
    return root ? all('button, [role=button]', root).filter(function (b) { return shown(b) && re.test(norm(b.textContent)); })[0] || null : null;
  }
  function disabled(el) { return !!el && (el.disabled === true || el.getAttribute('aria-disabled') === 'true'); }
  function checkbox(scope, label) {
    var root = document.querySelector(scope);
    if (!root) { return null; }
    return all('input[type=checkbox]', root).filter(function (i) {
      var names = all('label', root).filter(function (l) { return l.control === i; }).map(function (l) { return norm(l.textContent); });
      names.push(i.getAttribute('aria-label') || '');
      return names.some(function (n) { return n.indexOf(label) === 0; });
    })[0] || null;
  }
  function card(name) { return all('#ui-cards .ui-card[data-session]').filter(function (c) { return c.getAttribute('data-session') === name; })[0] || null; }
  function box(name) { var c = card(name); return c ? c.querySelector('input[type=checkbox][data-select]') : null; }
  return {
    norm: norm, shown: shown, button: button, buttonRe: buttonRe, checkbox: checkbox, card: card, box: box, first: first,
    buttonState: function (scope, text) { var b = button(scope, text); return b ? (disabled(b) ? 'disabled' : 'enabled') : 'absent'; },
    boxState: function (name) { var b = box(name); return b ? { shown: shown(b), checked: b.checked, disabled: disabled(b) } : null; },
    checked: function () { return all('#ui-cards input[type=checkbox][data-select]').filter(function (b) { return b.checked; }).map(function (b) { return b.closest('.ui-card').getAttribute('data-session'); }).sort(); },
    shownBoxes: function () { return all('#ui-cards input[type=checkbox][data-select]').filter(shown).length; },
    text: function (scope) { var el = scope ? document.querySelector(scope) : document.body; return el && shown(el) ? norm(el.innerText) : ''; },
    isOpen: function (scope) { var d = document.querySelector(scope); return !!d && d.open === true && shown(d); },
    rows: function () { return all('#ui-bulk-dialog [data-bulk-row]').map(function (r) { return { name: r.getAttribute('data-bulk-row'), text: norm(r.innerText) }; }); },
    value: function (sel) { var el = document.querySelector(sel); return el ? el.value : null; },
    set: function (sel, value) {
      var el = first(sel);
      if (!el) { return false; }
      el.focus(); el.value = value;
      el.dispatchEvent(new Event('input', { bubbles: true }));
      el.dispatchEvent(new Event('change', { bubbles: true }));
      return true;
    },
    menuOpen: function () { return !!first('[data-saved-menu]'); },
    menuItems: function () { var m = first('[data-saved-menu]'); return m ? all('[data-saved-item]', m).filter(shown).map(function (i) { return norm(i.textContent); }) : null; },
    menuItem: function (name) { var m = first('[data-saved-menu]'); return m ? all('[data-saved-item]', m).filter(function (i) { return shown(i) && norm(i.textContent) === name; })[0] || null : null; },
    cannedRows: function () { return all('#ui-canned-dialog [data-canned-row]').filter(shown).map(function (r) { return { id: r.getAttribute('data-canned-row'), text: norm(r.innerText) }; }); },
    inViewport: function (sel) {
      var el = first(sel);
      if (!el) { return false; }
      var r = el.getBoundingClientRect();
      return r.width > 0 && r.left >= -1 && r.right <= window.innerWidth + 1 && r.top >= -1 && r.bottom <= window.innerHeight + 1;
    },
    sideways: function () { return document.documentElement.scrollWidth > window.innerWidth + 1; },
    rowSays: function (name, line) {
      var row = all('#ui-bulk-dialog [data-bulk-row]').filter(function (r) { return r.getAttribute('data-bulk-row') === name; })[0];
      return !!row && all('*', row).some(function (n) { return shown(n) && norm(n.textContent) === line; });
    },
    // Where a tap would land right now, without scrolling: null unless the whole button is on screen and uncovered.
    reach: function (scope, text) {
      var b = button(scope, text);
      if (!b || disabled(b)) { return null; }
      var r = b.getBoundingClientRect(), x = r.left + r.width / 2;
      if (r.left < -1 || r.right > window.innerWidth + 1 || r.top < -1 || r.bottom > window.innerHeight + 1) { return null; }
      var open = [r.top + 3, r.top + r.height / 2, r.bottom - 3].every(function (y) { var hit = document.elementFromPoint(x, y); return !!hit && b.contains(hit); });
      return open ? { x: x, y: r.top + r.height / 2 } : null;
    },
    barRects: function () {
      var bar = document.querySelector('#ui-select-bar');
      var count = all('*', bar).filter(function (n) { return shown(n) && /^\d+ selected$/.test(norm(n.textContent)); }).pop() || null;
      return [count, button('#ui-select-bar', 'Select shown'), button('#ui-select-bar', 'Message…'), button('#ui-select-bar', 'Cancel')].map(function (el) {
        if (!el) { return null; }
        var r = el.getBoundingClientRect();
        return { top: r.top, bottom: r.bottom, left: r.left, right: r.right, width: window.innerWidth };
      });
    }
  };
}())
JS;

final class MsStop extends RuntimeException
{
}

/** A precondition: when it fails the rest of the group is skipped instead of piling up follow-on failures. */
function ms_need(bool $condition, string $message): void
{
    assert_true($condition, $message);

    if (!$condition) {
        throw new MsStop();
    }
}

function ms_js(mixed $value): string
{
    return (string)json_encode($value, JSON_UNESCAPED_SLASHES);
}

function ms_eval(array &$page, string $expression): mixed
{
    return cdp_evaluate($page, $expression);
}

function ms_wait(array &$page, string $expression, float $timeout = 4.0): bool
{
    return ibb_wait($page, $expression, $timeout);
}

function ms_text(array &$page, string $scope = ''): string
{
    return (string)ms_eval($page, 'window.__ms.text(' . ms_js($scope) . ')');
}

function ms_has_text(array &$page, string $needle, string $scope = '', float $timeout = 4.0): bool
{
    return ms_wait($page, 'window.__ms.text(' . ms_js($scope) . ').indexOf(' . ms_js($needle) . ') !== -1', $timeout);
}

/** A real mouse click in the middle of the element the JS expression returns; whatever is on top gets it. */
function ms_tap(array &$page, string $element): bool
{
    $at = ms_eval($page, "(function () { var el = {$element}; if (!el || !window.__ms.shown(el)) { return null; } el.scrollIntoView({ block: 'center', inline: 'nearest' }); var r = el.getBoundingClientRect(); return { x: r.left + r.width / 2, y: r.top + r.height / 2 }; }())");

    if (!is_array($at)) {
        return false;
    }

    foreach (['mousePressed', 'mouseReleased'] as $type) {
        cdp_call($page, 'Input.dispatchMouseEvent', ['type' => $type, 'x' => $at['x'], 'y' => $at['y'], 'button' => 'left', 'clickCount' => 1]);
    }

    usleep(60000);

    return true;
}

function ms_tap_button(array &$page, string $scope, string $text): bool
{
    return ms_tap($page, 'window.__ms.button(' . ms_js($scope) . ', ' . ms_js($text) . ')');
}

/** A real click where the button is now; false when reaching it would need a scroll. */
function ms_tap_unscrolled(array &$page, string $scope, string $text): bool
{
    $at = ms_eval($page, 'window.__ms.reach(' . ms_js($scope) . ', ' . ms_js($text) . ')');

    if (!is_array($at)) {
        return false;
    }

    foreach (['mousePressed', 'mouseReleased'] as $type) {
        cdp_call($page, 'Input.dispatchMouseEvent', ['type' => $type, 'x' => $at['x'], 'y' => $at['y'], 'button' => 'left', 'clickCount' => 1]);
    }

    usleep(60000);

    return true;
}

/**
 * The host still receives each bulk_send; the page gets no usable answer for the named sessions.
 *
 * @param array<string, 'reject'|'html'|'empty'> $modes
 */
function ms_lose_replies(array &$page, array $modes): void
{
    ms_need(ms_eval($page, '(function (modes) { var orig = window.fetch; window.fetch = function (u, o) { var q = new URLSearchParams(String((o && o.body) || "")); var mode = q.get("action") === "bulk_send" ? modes[q.get("session")] : null; var sent = orig.apply(this, arguments); if (!mode) { return sent; } return sent.then(function (r) { return r.text(); }).then(function () { if (mode === "reject") { throw new TypeError("Failed to fetch"); } return new Response(mode === "html" ? "<html><body>502 Bad Gateway</body></html>" : "", { status: mode === "html" ? 502 : 200, headers: { "Content-Type": "text/html" } }); }); }; return true; }(' . ms_js($modes) . '))') === true, 'setup: replies are lost for ' . implode(', ', array_keys($modes)));
}

function ms_row_says(array &$page, string $name, string $line): bool
{
    return ms_wait($page, 'window.__ms.rowSays(' . ms_js($name) . ', ' . ms_js($line) . ')');
}

/** "N selected" and the three buttons share one horizontal band, inside the window. */
function ms_bar_one_row(array &$page, string $when): void
{
    $rects = (array)ms_eval($page, 'window.__ms.barRects()');

    if (count(array_filter($rects, 'is_array')) !== 4) {
        assert_true(false, "{$when}: the bar shows \"N selected\", \"Select shown\", \"Message…\" and \"Cancel\"");

        return;
    }

    $oneRow = max(array_column($rects, 'top')) < min(array_column($rects, 'bottom'));
    assert_true($oneRow, "{$when}: all four are on one row" . ($oneRow ? '' : ' (tops ' . implode(', ', array_map('round', array_column($rects, 'top'))) . ')'));
    assert_true(min(array_column($rects, 'left')) >= -1 && max(array_column($rects, 'right')) <= $rects[0]['width'] + 1, "{$when}: none of them is cut off");
}

function ms_button(array &$page, string $scope, string $text): string
{
    return (string)ms_eval($page, 'window.__ms.buttonState(' . ms_js($scope) . ', ' . ms_js($text) . ')');
}

function ms_wait_button(array &$page, string $scope, string $text, string $state = 'enabled', float $timeout = 4.0): bool
{
    return ms_wait($page, 'window.__ms.buttonState(' . ms_js($scope) . ', ' . ms_js($text) . ') === ' . ms_js($state), $timeout);
}

function ms_escape(array &$page): void
{
    foreach (['rawKeyDown', 'keyUp'] as $type) {
        cdp_call($page, 'Input.dispatchKeyEvent', ['type' => $type, 'key' => 'Escape', 'code' => 'Escape', 'windowsVirtualKeyCode' => 27, 'nativeVirtualKeyCode' => 27]);
    }

    usleep(150000);
}

/** @return list<array<string, mixed>> the host requests of one action, waiting until there are at least $count */
function ms_requests(string $log, string $action, int $count = 0, float $timeout = 5.0): array
{
    $deadline = microtime(true) + $timeout;

    do {
        $found = inbox_requests($log, $action);

        if (count($found) >= $count) {
            return $found;
        }

        usleep(80000);
    } while (microtime(true) < $deadline);

    return $found;
}

/** @param list<array<string, mixed>> $requests @return list<string> */
function ms_sessions(array $requests): array
{
    return array_map(static fn (array $r): string => (string)($r['session'] ?? ''), $requests);
}

function ms_lf(mixed $text): string
{
    return str_replace("\r\n", "\n", (string)$text);
}

/** @return list<string> */
function ms_checked(array &$page): array
{
    return array_values((array)ms_eval($page, 'window.__ms.checked()'));
}

/** @return list<array{name:string,text:string}> */
function ms_rows(array &$page): array
{
    return array_values((array)ms_eval($page, 'window.__ms.rows()'));
}

function ms_row(array &$page, string $name): string
{
    foreach (ms_rows($page) as $row) {
        if ($row['name'] === $name) {
            return $row['text'];
        }
    }

    return '';
}

function ms_row_has(array &$page, string $name, string $needle, float $timeout = 5.0): bool
{
    $deadline = microtime(true) + $timeout;

    do {
        if (str_contains(ms_row($page, $name), $needle)) {
            return true;
        }

        usleep(80000);
    } while (microtime(true) < $deadline);

    return false;
}

function ms_selected_label(array &$page, int $n): bool
{
    return ms_wait($page, '/(^|[^0-9])' . $n . ' selected/.test(window.__ms.text(' . ms_js(MS_BAR) . '))');
}

function ms_open(array &$page, string $base, string $view = 'list', int $cards = 7, array $storage = []): void
{
    ms_need(ibb_open($page, $base, '/', $storage + ['v2-inbox-view' => $view, 'v2-poll' => '1000'], true, $cards), "the dashboard loads in the {$view} view");
    ms_eval($page, 'window.__ms = ' . MS_JS . '; true');
}

function ms_select_mode(array &$page): void
{
    ms_need(ms_tap($page, "document.querySelector('#ui-toolbar [data-act=\"select-toggle\"]')"), 'the Sessions toolbar has a Select button ([data-act=select-toggle])');
    ms_need(ms_wait($page, 'window.__ms.shown(document.querySelector(' . ms_js(MS_BAR) . ')) && window.__ms.shownBoxes() > 0'), 'select mode shows the bar and the card checkboxes');
}

function ms_tick(array &$page, string $name): bool
{
    return ms_tap($page, 'window.__ms.box(' . ms_js($name) . ')');
}

/** Select mode with these sessions ticked, then the compose sheet with its rows loaded. @param list<string> $names */
function ms_compose(array &$page, array $names): void
{
    ms_select_mode($page);

    foreach ($names as $name) {
        ms_need(ms_tick($page, $name), "{$name} can be ticked");
    }

    ms_need(ms_selected_label($page, count($names)), count($names) . ' selected');
    ms_open_sheet($page, count($names));
}

function ms_open_sheet(array &$page, int $rows): void
{
    ms_need(ms_tap_button($page, MS_BAR, 'Message…'), '"Message…" is tapped');
    ms_need(ms_wait($page, 'window.__ms.isOpen(' . ms_js(MS_DIALOG) . ') && window.__ms.rows().length === ' . $rows), "the compose sheet opens with {$rows} rows");
}

function ms_type(array &$page, string $text): void
{
    ms_need(ms_eval($page, 'window.__ms.set(' . ms_js(MS_DIALOG . ' textarea') . ', ' . ms_js($text) . ')') === true, 'the message is typed in the sheet');
}

function ms_box(array &$page, string $label): mixed
{
    return ms_eval($page, '(function () { var i = window.__ms.checkbox(' . ms_js(MS_DIALOG) . ', ' . ms_js($label) . '); return i ? { checked: i.checked, disabled: i.disabled } : null; }())');
}

function ms_toggle(array &$page, string $label): void
{
    ms_need(ms_tap($page, 'window.__ms.checkbox(' . ms_js(MS_DIALOG) . ', ' . ms_js($label) . ')'), "\"{$label}\" is tapped");
}

/** Taps "Send to $n" once the button offers exactly that. */
function ms_send(array &$page, int $n): void
{
    ms_need(ms_wait_button($page, MS_DIALOG, "Send to {$n}"), "the button reads \"Send to {$n}\" and is enabled");
    ms_need(ms_tap_button($page, MS_DIALOG, "Send to {$n}"), 'it is tapped');
}

function ms_open_saved(array &$page, string $scope): void
{
    if (ms_eval($page, 'window.__ms.menuOpen()') !== true) {
        ms_need(ms_tap($page, 'window.__ms.first(' . ms_js($scope . ' [data-act="saved-open"]') . ')'), 'the Saved button is tapped');
    }

    ms_need(ms_wait($page, 'window.__ms.menuOpen() && window.__ms.button("[data-saved-menu]", "Manage…") !== null'), 'the saved-message menu opens');
}

/** @return list<string>|null */
function ms_menu(array &$page, array $expect = []): ?array
{
    if ($expect !== []) {
        ms_wait($page, 'JSON.stringify(window.__ms.menuItems()) === JSON.stringify(' . ms_js($expect) . ')');
    }

    $items = ms_eval($page, 'window.__ms.menuItems()');

    return is_array($items) ? array_values($items) : null;
}

function ms_pick(array &$page, string $name): void
{
    ms_need(ms_wait($page, 'window.__ms.menuItem(' . ms_js($name) . ') !== null') && ms_tap($page, 'window.__ms.menuItem(' . ms_js($name) . ')'), "\"{$name}\" is picked from the menu");
}

function ms_open_manage(array &$page, string $scope): void
{
    ms_open_saved($page, $scope);
    ms_need(ms_tap_button($page, '[data-saved-menu]', 'Manage…'), '"Manage…" is tapped');
    ms_need(ms_wait($page, 'window.__ms.isOpen(' . ms_js(MS_CANNED) . ') && window.__ms.cannedRows().length > 0'), 'the manage dialog opens and lists entries');
}

/** @return list<string> the data-canned-row ids shown, in order */
function ms_canned_ids(array &$page, ?array $expect = null): array
{
    if ($expect !== null) {
        ms_wait($page, 'JSON.stringify(window.__ms.cannedRows().map(function (r) { return r.id; })) === ' . ms_js(json_encode($expect)));
    }

    return array_map(static fn (array $r): string => (string)$r['id'], array_values((array)ms_eval($page, 'window.__ms.cannedRows()')));
}

function ms_canned_row(int $id): string
{
    return MS_CANNED . ' [data-canned-row="' . $id . '"]';
}

/** A dashboard row. $name is the session name; $bucket as in inbox_ui_row(). */
function ms_row_fixture(string $name, string $bucket, string $title, string $project, array $over = []): array
{
    return inbox_ui_row($name, $bucket, $over + ['title' => $title, 'project' => $project]);
}

/**
 * Seven sessions: idle (a-idle), blocked (b-block), working (c-work), waiting (d-wait), a terminal one (e-term), a
 * non-writable one (f-ro) and one in the collapsed Idle section (g-rest).
 */
function ms_fixture_rows(array $over = []): array
{
    $now = time();
    $rows = [
        'a-idle' => ms_row_fixture('a-idle', 'your_move', 'Alpha importer', 'shop', ['activity' => $now - 7300, 'test_context_pct' => 42]),
        'b-block' => ms_row_fixture('b-block', 'needs_prompt', 'Beta checkout', 'shop', ['test_context_pct' => null]),
        'c-work' => ms_row_fixture('c-work', 'running', 'Gamma parser', 'docs'),
        'd-wait' => ms_row_fixture('d-wait', 'waiting', 'Delta backup', 'docs'),
        'e-term' => ms_row_fixture('e-term', 'your_move', 'Epsilon terminal', 'shop', ['runtime' => 'tmux']),
        'f-ro' => ms_row_fixture('f-ro', 'your_move', 'Zeta locked', 'shop', ['writable' => false]),
        'g-rest' => ms_row_fixture('g-rest', 'idle', 'Eta resting', 'docs', ['agent' => 'codex', 'agent_label' => 'Codex']),
    ];

    foreach ($over as $name => $change) {
        if ($change === null) {
            unset($rows[$name]);
        } else {
            $rows[$name] = $change + $rows[$name];
        }
    }

    return array_values($rows);
}

function ms_reply(string $outcome, ?string $reason = null, string $message = 'Message sent', bool $resent = false, ?string $first = null): array
{
    return ['ok' => in_array($outcome, ['sent', 'queued'], true), 'outcome' => $outcome, 'reason' => $reason, 'message' => $message, 'resent' => $resent, 'first_refusal' => $first];
}

// ---------------------------------------------------------------------------------------------------------------------

$scratch = sys_get_temp_dir() . '/sessioneer-test-select-browser-' . getmypid();
$stack = inbox_start_stack($scratch, ['rows' => ms_fixture_rows()], false);
$base = $stack['base'];
$log = $stack['log_path'];
$harness = start_harness(['php', __DIR__ . '/fixtures/select_agent.php'], $stack['socket']);
register_shutdown_function(static function () use ($stack, $harness): void {
    stop_harness($harness, $stack['socket']);
    ($stack['stop'])();
});

$chrome = ibb_chrome();

if ($chrome === null) {
    test_exit();
}

[$browser, $page] = $chrome;

/** A new host state; the request log and the saved-message store start empty. */
$set = static function (array $extra = [], array $rowChanges = []) use ($stack, $scratch): void {
    @unlink($scratch . '/state.json.canned');
    @unlink($scratch . '/state.json.sends');
    ($stack['state'])($extra + ['rows' => ms_fixture_rows($rowChanges)]);
    ($stack['clear_log'])();
};
/** Changes what the host says mid-test, keeping the log and the saved messages. */
$change = static function (array $extra = [], array $rowChanges = []) use ($stack): void {
    ($stack['state'])($extra + ['rows' => ms_fixture_rows($rowChanges)]);
};
$only = (string)getenv('MS_ONLY');
$group = static function (string $title, callable $body) use (&$page, $only): void {
    if ($only !== '' && stripos($title, $only) === false) {
        return;
    }

    echo $title . "\n";

    try {
        $body();
    } catch (MsStop $stop) {
        // already reported by ms_need()
    } catch (\Throwable $e) {
        assert_true(false, "{$title}: group stopped by " . get_class($e) . ': ' . substr($e->getMessage(), 0, 200));
    }

    assert_equal([], cdp_drain_console_errors($page), 'no uncaught exception or console error');
};
$phone = static function () use (&$page): void {
    cdp_set_viewport($page, 390, 844, 1.0, true);
};
$session = static function (string $name, int $waitCompose = 1) use (&$page, $base): void {
    cdp_navigate($page, $base . '/robots-nothing');
    cdp_evaluate($page, 'localStorage.clear(); sessionStorage.clear(); true');
    ms_need(cdp_navigate($page, $base . '/session?session=' . urlencode($name)), "the session page of {$name} loads");
    ms_eval($page, 'window.__ms = ' . MS_JS . '; true');

    if ($waitCompose) {
        ms_need(ms_wait($page, "window.__ms.shown(document.querySelector('#sess-text'))"), 'the composer is there');
    }
};

try {
    $phone();

    // ---- selecting ------------------------------------------------------------------------------------------------

    // Intent: Select toggle enters the mode; checkboxes on every card; only writable (headless, writable != false)
    // enabled; the bar's buttons; Message disabled at 0; Cancel leaves and clears.
    $group('Select mode: checkboxes, the bar, writable only, Cancel', static function () use (&$page, $base, $set, $log): void {
        $set();
        ms_open($page, $base);
        assert_equal(0, ms_eval($page, 'window.__ms.shownBoxes()'), 'no checkbox is shown before select mode');
        assert_equal(false, ms_eval($page, 'window.__ms.shown(document.querySelector("#ui-select-bar"))'), 'nor the selection bar');
        ms_need(ms_button($page, '#ui-toolbar', 'Select') === 'enabled', 'the toolbar button reads "Select"');
        ms_select_mode($page);
        assert_equal(7, ms_eval($page, 'window.__ms.shownBoxes()'), 'every card shows a checkbox');

        foreach (['a-idle' => false, 'b-block' => false, 'c-work' => false, 'd-wait' => false, 'g-rest' => false, 'e-term' => true, 'f-ro' => true] as $name => $off) {
            assert_equal($off, ms_eval($page, 'window.__ms.boxState(' . ms_js($name) . ').disabled'), "{$name}: checkbox " . ($off ? 'disabled' : 'enabled'));
        }

        assert_true(ms_selected_label($page, 0), 'the bar says "0 selected"');
        assert_equal('disabled', ms_button($page, MS_BAR, 'Message…'), '"Message…" is disabled at 0');
        assert_equal('enabled', ms_button($page, MS_BAR, 'Select shown'), '"Select shown" is there');
        assert_equal('enabled', ms_button($page, MS_BAR, 'Cancel'), '"Cancel" is there');
        ms_tick($page, 'e-term');
        ms_tick($page, 'f-ro');
        assert_true(ms_selected_label($page, 0), 'tapping a disabled checkbox selects nothing');
        ms_tick($page, 'a-idle');
        assert_true(ms_selected_label($page, 1), '"1 selected"');
        assert_equal('enabled', ms_button($page, MS_BAR, 'Message…'), '"Message…" is enabled');
        ms_tick($page, 'a-idle');
        assert_true(ms_selected_label($page, 0), 'a second tap unticks');
        ms_tick($page, 'a-idle');
        ms_tick($page, 'b-block');
        ms_need(ms_tap_button($page, MS_BAR, 'Cancel'), 'Cancel is tapped');
        assert_true(ms_wait($page, 'window.__ms.shownBoxes() === 0 && !window.__ms.shown(document.querySelector("#ui-select-bar"))'), 'Cancel leaves select mode');
        ms_select_mode($page);
        assert_equal([], ms_checked($page), 'and the selection was cleared');
        ms_tick($page, 'd-wait');
        ms_escape($page);
        assert_true(ms_wait($page, 'window.__ms.shownBoxes() === 0 && !window.__ms.shown(document.querySelector("#ui-select-bar"))'), 'Escape leaves select mode');
        ms_select_mode($page);
        assert_equal([], ms_checked($page), 'and clears the selection');
        assert_equal(0, count(inbox_requests($log, 'bulk_send')), 'selecting sends nothing');
    });

    // Intent: in select mode a tap anywhere on a card only toggles it: no navigation, no card action.
    $group('Select mode: a tap anywhere on a card toggles it and runs nothing else', static function () use (&$page, $base, $set, $log): void {
        $set();
        ms_open($page, $base);
        // The folder line sits under the collapsed details. Open them through the real toggle before select mode:
        // the open state is kept in the page state, so a poll refresh keeps it (a hand-added class would be reset).
        ms_eval($page, 'window.__ms.card("a-idle").querySelector(\'[data-act="toggle-more"]\').click()');
        ms_select_mode($page);
        $spots = [
            ['a-idle', '.ui-title', 'the title link'],
            ['a-idle', '.ui-path', 'the folder line'],
            ['a-idle', '.ui-star', 'the star button'],
            ['a-idle', '.ui-chip-project', 'the project chip'],
            ['a-idle', '.ui-menu summary', 'the actions menu'],
            ['b-block', '[data-act="answer"]', 'a prompt answer button'],
            ['b-block', '[data-act="more-context"]', 'More context'],
        ];

        foreach ($spots as [$name, $selector, $what]) {
            $target = 'window.__ms.card(' . ms_js($name) . ').querySelector(' . ms_js($selector) . ')';

            // Hiding a card action in select mode is as good as intercepting it.
            if (!in_array($selector, ['.ui-title', '.ui-path'], true) && ms_eval($page, "window.__ms.shown({$target})") !== true) {
                assert_true(true, "{$what} is not offered in select mode");
                continue;
            }

            $before = ms_eval($page, 'window.__ms.boxState(' . ms_js($name) . ').checked');
            ms_need(ms_tap($page, $target), "{$what} is tapped");
            usleep(250000);
            ms_need(ms_eval($page, 'location.pathname') === '/', "{$what}: the dashboard stays");
            assert_equal(!$before, ms_eval($page, 'window.__ms.boxState(' . ms_js($name) . ').checked'), "{$what}: the card is toggled");
        }

        assert_equal(0, count(inbox_requests($log, 'answer_prompt')), 'no prompt was answered');
        assert_equal(0, count(inbox_requests($log, 'session_detail')), 'no session was opened or read');
        assert_equal('0', ms_eval($page, 'window.__ms.card("a-idle").getAttribute("data-starred")'), 'the star did not change');
        assert_equal(false, ms_eval($page, '!!document.querySelector("[data-focus-chip]:not([hidden])")'), 'no project focus was set');
        assert_equal(false, ms_eval($page, '!!document.querySelector(".ui-menu[open]")'), 'no card menu opened');
        assert_equal(false, ms_eval($page, '!!document.querySelector("dialog[open]")'), 'no dialog opened');
        ms_need(ms_tap($page, 'window.__ms.card("e-term").querySelector(".ui-title")'), 'a non-writable card\'s title is tapped');
        usleep(250000);
        assert_equal('/', ms_eval($page, 'location.pathname'), 'a non-writable card does not open its session either');
        assert_equal(false, ms_eval($page, 'window.__ms.boxState("e-term").checked'), 'and is not ticked');

        ms_tap_button($page, MS_BAR, 'Cancel');
        ms_need(ms_tap($page, 'window.__ms.card("a-idle").querySelector(".ui-title")'), 'after Cancel the title is tapped');
        assert_true(ms_wait($page, "location.pathname === '/session'"), 'outside select mode it opens the session again');
    });

    // Intent: selection is by session name and survives polls that rebuild cards, view changes and filters; a name
    // that leaves the listing is dropped and does not come back ticked.
    $group('Selection survives polls, views and filters; a vanished session is dropped', static function () use (&$page, $base, $set, $change): void {
        $set();
        ms_open($page, $base);
        ms_select_mode($page);
        ms_tick($page, 'a-idle');
        ms_tick($page, 'd-wait');
        ms_need(ms_selected_label($page, 2), '2 selected');
        $change([], ['a-idle' => ['title' => 'Alpha renamed']]);
        ms_need(ms_wait($page, 'window.__ms.card("a-idle").textContent.indexOf("Alpha renamed") !== -1', 8.0), 'a poll redraws the cards');
        assert_true(ms_wait($page, 'window.__ms.shownBoxes() > 0'), 'the redrawn cards keep their checkboxes');
        assert_equal(['a-idle', 'd-wait'], ms_checked($page), 'and the ticks');
        assert_true(ms_selected_label($page, 2), '"2 selected" still');
        assert_equal(true, ms_eval($page, 'window.__ms.boxState("e-term").disabled'), 'the non-writable one is still disabled');

        foreach (['inbox', 'projects', 'list'] as $view) {
            ms_need(ms_tap($page, "document.querySelector('[data-view=\"{$view}\"]')"), "the {$view} view is chosen");
            usleep(300000);
            assert_equal(['a-idle', 'd-wait'], ms_checked($page), "{$view}: the same two are ticked");
            assert_true(ms_selected_label($page, 2), "{$view}: \"2 selected\"");
        }

        ms_need(ms_tap($page, "document.querySelector('#ui-session-filters summary')"), 'open filters');
        ms_tap($page, "document.querySelector('[data-filter=\"blocked\"]')");
        usleep(300000);
        assert_true(ms_selected_label($page, 2), 'filtered out sessions stay selected');
        ms_tap($page, "document.querySelector('[data-filter=\"all\"]')");
        usleep(300000);
        assert_equal(['a-idle', 'd-wait'], ms_checked($page), 'and are ticked when shown again');

        $change([], ['d-wait' => null]);
        assert_true(ms_wait($page, 'window.__ms.card("d-wait") === null', 8.0) && ms_selected_label($page, 1), 'a session that left the listing is dropped from the count');
        $change();
        ms_need(ms_wait($page, 'window.__ms.card("d-wait") !== null', 8.0), 'it comes back');
        usleep(300000);
        assert_equal(['a-idle'], ms_checked($page), 'unticked');
        assert_true(ms_selected_label($page, 1), '"1 selected"');
    });

    // Intent: Select shown adds only writable cards on screen: not filtered out, not in a collapsed section or lane.
    $group('Select shown adds only the writable cards on screen', static function () use (&$page, $base, $set): void {
        $set();
        ms_open($page, $base, 'inbox');
        ms_select_mode($page);
        ms_need(ms_tap_button($page, MS_BAR, 'Select shown'), 'Inbox: "Select shown"');
        assert_true(ms_selected_label($page, 3), 'Inbox: 3 selected (collapsed Running and Idle sections are left out)');
        assert_equal(['a-idle', 'b-block', 'd-wait'], ms_checked($page), 'Inbox: the shown writable ones');

        $set();
        ms_open($page, $base, 'projects');
        ms_need(ms_tap($page, 'document.querySelector(\'[data-lane="docs"] .ui-group-head\')'), 'Projects: the docs lane is collapsed');
        ms_select_mode($page);
        ms_tap_button($page, MS_BAR, 'Select shown');
        assert_true(ms_selected_label($page, 2), 'Projects: 2 selected');
        assert_equal(['a-idle', 'b-block'], ms_checked($page), 'Projects: nothing from the collapsed lane');

        $set();
        ms_open($page, $base, 'list');
        ms_select_mode($page);
        ms_need(ms_tap($page, "document.querySelector('#ui-session-filters summary')"), 'open filters');
        ms_tap($page, "document.querySelector('[data-filter=\"blocked\"]')");
        ms_tap_button($page, MS_BAR, 'Select shown');
        assert_true(ms_selected_label($page, 1), 'List filtered to Needs input: 1 selected');
        ms_tap($page, "document.querySelector('[data-filter=\"working\"]')");
        ms_tap_button($page, MS_BAR, 'Select shown');
        assert_true(ms_selected_label($page, 2), 'it adds to the selection rather than replacing it');
        ms_tap($page, "document.querySelector('[data-filter=\"all\"]')");
        usleep(250000);
        assert_equal(['b-block', 'c-work'], ms_checked($page), 'only what had been shown is ticked');
    });

    // Intent: at most 20 recipients; a 21st tick is refused with a message naming the limit.
    $group('At most 20 recipients', static function () use (&$page, $base, $stack): void {
        $rows = [];

        for ($i = 1; $i <= 22; $i++) {
            $rows[] = ms_row_fixture(sprintf('s-%02d', $i), 'your_move', 'Job ' . chr(96 + $i), 'many');
        }

        ($stack['state'])(['rows' => $rows]);
        ($stack['clear_log'])();
        ms_open($page, $base, 'list', 22);
        ms_select_mode($page);

        for ($i = 1; $i <= 20; $i++) {
            ms_tick($page, sprintf('s-%02d', $i));
        }

        ms_need(ms_selected_label($page, 20), '20 can be selected');
        // "20" anywhere on the page apart from the bar's own count; card names like s-20 do not match, titles use letters.
        $twenties = static function () use (&$page): int {
            return (int)preg_match_all('/(?<![-\w])20(?![-\w])/', ms_text($page)) - (int)preg_match('/(?<!\d)20 selected/', ms_text($page, MS_BAR));
        };
        $before = $twenties();
        ms_tick($page, 's-21');
        usleep(300000);
        assert_equal(false, ms_eval($page, 'window.__ms.boxState("s-21").checked'), 'the 21st stays unticked');
        assert_true(ms_selected_label($page, 20), 'still 20 selected');
        assert_true($twenties() > $before, 'a message mentioning 20 appears');
        ms_open($page, $base, 'list', 22);
        ms_select_mode($page);
        $before = $twenties();
        ms_tap_button($page, MS_BAR, 'Select shown');
        usleep(400000);
        assert_true(count(ms_checked($page)) <= 20, '"Select shown" over 22 cards never selects more than 20');
        assert_true($twenties() > $before, 'and says why');
    });

    // ---- compose sheet ---------------------------------------------------------------------------------------------

    // Intent: opening runs bulk_check for exactly the selection; every selected session is listed with its facts,
    // hidden ones too; row verdicts and the Send to N count follow the "also working" checkbox.
    $group('Compose sheet: bulk_check, rows, verdicts, Send to N', static function () use (&$page, $base, $set, $log): void {
        $set();
        ms_open($page, $base);
        ms_select_mode($page);

        foreach (['a-idle', 'b-block', 'c-work'] as $name) {
            ms_tick($page, $name);
        }

        ms_tap($page, "document.querySelector('[data-filter=\"blocked\"]')");
        usleep(250000);
        assert_equal(0, count(inbox_requests($log, 'bulk_check')), 'no bulk_check before the sheet is opened');
        ms_open_sheet($page, 3);
        $checks = ms_requests($log, 'bulk_check', 1);
        assert_equal(1, count($checks), 'one bulk_check');
        assert_equal(['a-idle', 'b-block', 'c-work'], inbox_sorted(array_values((array)($checks[0]['sessions'] ?? []))), 'for exactly the selected sessions, filtered out ones included');
        assert_equal(['a-idle', 'b-block', 'c-work'], inbox_sorted(array_column(ms_rows($page), 'name')), 'and all three are listed');

        $a = ms_row($page, 'a-idle');

        foreach (['Alpha importer', 'shop', 'idle', '42%', 'Will send'] as $needle) {
            assert_true(stripos($a, $needle) !== false, "a-idle shows \"{$needle}\" (got \"{$a}\")");
        }

        assert_true(stripos($a, 'claude') !== false, 'and its agent');
        assert_true(preg_match('/\b2\s?h|2 hours/i', $a) === 1, "and how long it has been idle (about 2 h; got \"{$a}\")");
        $b = ms_row($page, 'b-block');
        assert_true(str_contains($b, 'Beta checkout') && stripos($b, 'blocked') !== false && str_contains($b, 'Will queue'), "b-block: blocked, \"Will queue\" (got \"{$b}\")");
        assert_true(!str_contains($b, '%'), 'no context figure when it is not known');
        $c = ms_row($page, 'c-work');
        assert_true(str_contains($c, 'docs') && stripos($c, 'working') !== false && preg_match('/Skipped: [^%]*working/i', $c) === 1, "c-work: \"Skipped: …working\" (got \"{$c}\")");

        assert_equal(['checked' => false, 'disabled' => false], ms_box($page, MS_WORKING_LABEL), '"Also send to working sessions" is off');
        assert_equal(false, ms_box($page, MS_LIST_LABEL)['checked'] ?? null, '"Include the list of recipients" is off');
        ms_type($page, 'hello');
        assert_true(ms_wait_button($page, MS_DIALOG, 'Send to 2'), '"Send to 2"');
        ms_toggle($page, MS_WORKING_LABEL);
        assert_true(ms_row_has($page, 'c-work', 'Will queue'), 'with working sessions included c-work "Will queue"');
        assert_true(ms_wait_button($page, MS_DIALOG, 'Send to 3'), '"Send to 3"');
        ms_toggle($page, MS_WORKING_LABEL);
        assert_true(ms_row_has($page, 'c-work', 'Skipped:'), 'and back to "Skipped"');
        assert_true(ms_wait_button($page, MS_DIALOG, 'Send to 2'), '"Send to 2" again');
        assert_equal(0, count(inbox_requests($log, 'bulk_send')), 'nothing was sent');
    });

    $group('Compose sheet: gone and read-only rows, nothing to send, refused check, titles shown as text', static function () use (&$page, $base, $set, $log): void {
        $set(['check' => [
            'a-idle' => ['state' => 'gone', 'eligible' => false, 'reason' => 'gone'],
            'b-block' => ['state' => 'idle', 'eligible' => false, 'reason' => 'read_only'],
        ]]);
        ms_open($page, $base);
        ms_compose($page, ['a-idle', 'b-block']);
        assert_true(preg_match('/Skipped: .*gone/i', ms_row($page, 'a-idle')) === 1, 'a vanished session: "Skipped: gone"');
        assert_true(preg_match('/Skipped: .*read.?only/i', ms_row($page, 'b-block')) === 1, 'a read-only one: "Skipped: read only"');
        ms_type($page, 'hello');
        assert_true(ms_wait_button($page, MS_DIALOG, 'Send to 0', 'disabled'), '"Send to 0" is disabled');
        ms_tap_button($page, MS_DIALOG, 'Send to 0');
        usleep(500000);
        assert_equal(0, count(inbox_requests($log, 'bulk_send')), 'and tapping it sends nothing');

        $set(['check' => ['a-idle' => ['title' => '<img src=x onerror="window.__xss=1"><b>bold</b>']]]);
        ms_open($page, $base);
        ms_compose($page, ['a-idle']);
        assert_contains('<b>bold</b>', ms_row($page, 'a-idle'), 'a title with markup is shown as text');
        assert_equal(0, ms_eval($page, "document.querySelectorAll('#ui-bulk-dialog [data-bulk-row] img, #ui-bulk-dialog [data-bulk-row] b[onerror]').length"), 'no element is made from it');
        assert_equal(null, ms_eval($page, 'window.__xss || null'), 'and no script runs');

        $set(['check_reply' => ['ok' => false, 'message' => 'The host said no to the check']]);
        ms_open($page, $base);
        ms_select_mode($page);
        ms_tick($page, 'a-idle');
        ms_tap_button($page, MS_BAR, 'Message…');
        assert_true(ms_has_text($page, 'The host said no to the check'), 'a refused bulk_check shows the host message');
        ms_eval($page, 'window.__ms.set("#ui-bulk-dialog textarea", "hello")');
        ms_tap($page, 'window.__ms.buttonRe("#ui-bulk-dialog", "^Send to [0-9]+$")');
        usleep(500000);
        assert_equal(0, count(inbox_requests($log, 'bulk_send')), 'and nothing can be sent');
    });

    // Intent: text is 1..4000 after trim; the draft survives closing the sheet and stays in this tab only; Escape on
    // the sheet closes the sheet, not the selection.
    $group('Compose text: limits and draft', static function () use (&$page, $base, $set, $change, $log): void {
        $set();
        ms_open($page, $base);
        ms_compose($page, ['a-idle']);

        foreach (['', "   \n  "] as $blank) {
            ms_type($page, $blank);
            usleep(150000);
            ms_tap($page, 'window.__ms.buttonRe("#ui-bulk-dialog", "^Send to [0-9]+$")');
            usleep(500000);
            assert_equal(0, count(inbox_requests($log, 'bulk_send')), $blank === '' ? 'an empty text sends nothing' : 'a blank text sends nothing');
        }

        ms_type($page, str_repeat('x', 4001));
        usleep(150000);
        ms_tap($page, 'window.__ms.buttonRe("#ui-bulk-dialog", "^Send to [0-9]+$")');
        usleep(900000);
        $long = array_filter(inbox_requests($log, 'bulk_send'), static fn (array $r): bool => mb_strlen(trim((string)($r['text'] ?? ''))) > 4000);
        assert_equal(0, count($long), 'a text over 4000 characters never reaches the host');

        $set();
        ms_open($page, $base);
        ms_compose($page, ['a-idle']);
        $draft = "keep this draft\nsecond line";
        ms_type($page, $draft);
        ms_need(ms_tap($page, "document.querySelector('#ui-bulk-dialog [data-close]')"), 'the sheet is closed with its close button');
        ms_need(ms_wait($page, '!window.__ms.isOpen("#ui-bulk-dialog")'), 'it closes');
        assert_equal(['a-idle'], ms_checked($page), 'closing the sheet keeps the selection');
        assert_equal(false, ms_eval($page, 'Object.keys(localStorage).some(function (k) { return String(localStorage.getItem(k)).indexOf("keep this draft") !== -1; })'), 'the draft is not in localStorage (this tab only)');
        ms_open_sheet($page, 1);
        assert_equal($draft, ms_lf(ms_eval($page, 'window.__ms.value("#ui-bulk-dialog textarea")')), 'the draft is back after reopening');
        assert_equal(2, count(ms_requests($log, 'bulk_check', 2)), 'reopening checks again');
        ms_escape($page);
        ms_need(ms_wait($page, '!window.__ms.isOpen("#ui-bulk-dialog")'), 'Escape closes an idle sheet');
        assert_equal(['a-idle'], ms_checked($page), 'and select mode and the selection stay');
        ms_open_sheet($page, 1);
        $change([], ['b-block' => ['title' => 'Beta renamed']]);
        usleep(2500000);
        assert_equal($draft, ms_lf(ms_eval($page, 'window.__ms.value("#ui-bulk-dialog textarea")')), 'a dashboard poll does not disturb the open sheet');
        assert_equal(1, count(ms_rows($page)), 'nor its rows');
        $text = "  " . str_repeat('y', 4000) . "  ";
        ms_type($page, $text);
        ms_send($page, 1);
        $sent = ms_requests($log, 'bulk_send', 1);
        assert_equal(str_repeat('y', 4000), trim((string)($sent[0]['text'] ?? '')), 'exactly 4000 characters after trim is accepted');
    });

    // Intent: the list checkbox needs 2+ receiving rows and a text not starting with "/" (leading spaces ignored); on,
    // the sheet shows the appended block naming every receiving row and no other, under a short line saying that each
    // recipient gets the list without itself.
    $group('Include the list of recipients: availability and preview', static function () use (&$page, $base, $set, $log): void {
        $set();
        ms_open($page, $base);
        ms_compose($page, ['a-idle', 'c-work']);
        ms_type($page, 'hello');
        assert_true(ms_wait($page, '!!window.__ms.checkbox("#ui-bulk-dialog", "Include the list of recipients") && window.__ms.checkbox("#ui-bulk-dialog", "Include the list of recipients").disabled'), 'disabled when only one session will receive');
        assert_true(!str_contains(ms_text($page, MS_DIALOG), MS_BLOCK_HEAD), 'no preview while off');
        ms_toggle($page, MS_WORKING_LABEL);
        assert_true(ms_wait($page, '!window.__ms.checkbox("#ui-bulk-dialog", "Include the list of recipients").disabled'), 'enabled once two will receive');
        assert_true(!str_contains(ms_text($page, MS_DIALOG), MS_BLOCK_HEAD), 'still no preview while unticked');
        assert_true(preg_match(MS_SELF_NOTE, ms_text($page, MS_DIALOG)) !== 1, 'nor the line about each recipient');
        ms_toggle($page, MS_LIST_LABEL);
        assert_true(ms_has_text($page, MS_BLOCK_HEAD, MS_DIALOG), 'on: the block heading is shown');
        $preview = ms_text($page, MS_DIALOG);
        assert_contains(MS_BLOCK_FOOT, $preview, 'with the closing sentence');
        assert_contains('- a-idle (claude, /home/user/www/shop)', $preview, 'one line per receiving recipient: a-idle');
        assert_contains('- c-work (claude, /home/user/www/docs)', $preview, 'and c-work');
        assert_true(preg_match(MS_SELF_NOTE, (string)strstr($preview, MS_BLOCK_HEAD, true)) === 1, 'a line above the block says each recipient gets the list without itself');
        ms_type($page, '/compact');
        assert_true(ms_wait($page, 'window.__ms.checkbox("#ui-bulk-dialog", "Include the list of recipients").disabled'), 'disabled for a text starting with "/"');
        assert_true(ms_wait($page, 'window.__ms.text("#ui-bulk-dialog").indexOf(' . ms_js(MS_BLOCK_HEAD) . ') === -1'), 'and no block is shown then');
        assert_true(preg_match(MS_SELF_NOTE, ms_text($page, MS_DIALOG)) !== 1, 'nor its note');
        ms_type($page, 'hello');
        assert_true(ms_wait($page, '!window.__ms.checkbox("#ui-bulk-dialog", "Include the list of recipients").disabled'), 'enabled again for ordinary text');
        ms_type($page, ' /compact');
        assert_true(ms_wait($page, 'window.__ms.checkbox("#ui-bulk-dialog", "Include the list of recipients").disabled'), 'disabled for " /compact" too (leading space)');
        assert_true(ms_wait($page, 'window.__ms.text("#ui-bulk-dialog").indexOf(' . ms_js(MS_BLOCK_HEAD) . ') === -1'), 'with no block');
        ms_send($page, 2);
        $sent = ms_requests($log, 'bulk_send', 2);
        assert_equal(2, count($sent), 'both are sent');

        foreach ($sent as $request) {
            assert_equal([], array_values((array)($request['roster'] ?? [])), 'a slash command, even after a space, goes with an empty roster');
        }

        $set();
        ms_open($page, $base);
        ms_compose($page, ['a-idle', 'd-wait', 'g-rest', 'c-work']);
        ms_type($page, 'hello');
        ms_toggle($page, MS_LIST_LABEL);
        ms_need(ms_has_text($page, MS_BLOCK_HEAD, MS_DIALOG), 'the preview shows');
        $preview = ms_text($page, MS_DIALOG);
        foreach (['- a-idle (claude, /home/user/www/shop)', '- d-wait (claude, /home/user/www/docs)', '- g-rest (codex, /home/user/www/docs)'] as $line) {
            assert_contains($line, $preview, "the preview lists every receiving recipient: {$line}");
        }

        assert_true(preg_match(MS_SELF_NOTE, (string)strstr($preview, MS_BLOCK_HEAD, true)) === 1, 'under the line about each recipient');
        assert_true(!str_contains($preview, '- c-work ('), 'a skipped session is not in the block');
        ms_send($page, 3);
        $sent = ms_requests($log, 'bulk_send', 3);

        foreach ($sent as $request) {
            $target = (string)($request['session'] ?? '');
            $others = array_values(array_diff((array)($request['roster'] ?? []), [$target]));
            assert_equal(array_values(array_diff(['a-idle', 'd-wait', 'g-rest'], [$target])), inbox_sorted($others), "{$target}: the roster holds the other recipients, not the skipped one");
        }
    });

    // ---- sending and results ----------------------------------------------------------------------------------------

    // Intent: request fields; one request per recipient in sheet order; each row's result wording; the summary; no
    // automatic retry; Send again resends only the Not sent rows; Done keeps select mode while something failed.
    $group('Results: row wording, summary, Send again, Done with a failure', static function () use (&$page, $base, $set, $log): void {
        $set(['send' => [
            'a-idle' => [ms_reply('sent')],
            'b-block' => [ms_reply('queued', null, 'Message queued')],
            'd-wait' => [ms_reply('sent', null, 'Message sent', true, 'Prompt not sent: first hook said wait')],
            'g-rest' => [ms_reply('failed', 'refused', 'Eight Claude processes are already running'), ms_reply('sent')],
            'c-work' => [ms_reply('skipped', 'read_only', 'Skipped')],
        ]]);
        ms_open($page, $base);
        ms_compose($page, ['a-idle', 'b-block', 'c-work', 'd-wait', 'g-rest']);
        ms_toggle($page, MS_WORKING_LABEL);
        $text = "line one\nline two & <b> 100% \"q\" #?=+";
        ms_type($page, $text);
        $order = array_column(ms_rows($page), 'name');
        ms_send($page, 5);
        ms_need(ms_wait_button($page, MS_DIALOG, 'Done', 'enabled', 12.0), '"Done" appears when the run ends');
        $sent = ms_requests($log, 'bulk_send', 5);
        assert_equal($order, ms_sessions($sent), 'one bulk_send per recipient, in sheet order');

        foreach ($sent as $request) {
            $name = (string)($request['session'] ?? '');
            assert_equal($text, trim(ms_lf($request['text'] ?? '')), "{$name}: the text arrives intact");
            assert_equal([], array_values((array)($request['roster'] ?? [])), "{$name}: empty roster with the list off");
            assert_true(($request['include_working'] ?? false) === true, "{$name}: include_working is true");
        }

        assert_true(ms_row_has($page, 'a-idle', 'Sent'), 'a-idle: Sent');
        assert_true(ms_row_has($page, 'b-block', 'Queued'), 'b-block: Queued');
        assert_true(ms_row_has($page, 'd-wait', 'Sent (resent after: ') && str_contains(ms_row($page, 'd-wait'), 'first hook said wait'), 'd-wait: "Sent (resent after: <refusal>)"');
        assert_true(ms_row_has($page, 'g-rest', 'Not sent: Eight Claude processes are already running'), 'g-rest: "Not sent: <host message>"');
        assert_true(preg_match('/Skipped: .*read.?only/i', ms_row($page, 'c-work')) === 1, 'c-work: the reason the host gave at send time');
        assert_true(!str_contains(ms_row($page, 'a-idle'), 'Will send'), '"Will send" is replaced');
        assert_true(ms_has_text($page, '2 sent, 1 queued, 1 skipped, 1 not sent', MS_DIALOG), 'summary: "2 sent, 1 queued, 1 skipped, 1 not sent" (a resend counts as sent)');
        assert_true(!str_contains(ms_text($page, MS_DIALOG), 'unknown'), 'nothing about "unknown" when every send was answered');
        usleep(1500000);
        assert_equal(5, count(inbox_requests($log, 'bulk_send')), 'nothing is retried by itself');
        ms_need(ms_button($page, MS_DIALOG, 'Send again to 1') === 'enabled', '"Send again to 1" is offered');
        ms_tap_button($page, MS_DIALOG, 'Send again to 1');
        $again = ms_requests($log, 'bulk_send', 6);
        ms_need(count($again) === 6, 'one more bulk_send');
        assert_equal('g-rest', $again[5]['session'] ?? null, 'only the Not sent row is sent again');
        assert_equal($text, trim(ms_lf($again[5]['text'] ?? '')), 'with the same text');
        assert_true(($again[5]['include_working'] ?? false) === true, 'and the same include_working');
        assert_true(ms_row_has($page, 'g-rest', 'Sent') && !str_contains(ms_row($page, 'g-rest'), 'Not sent'), 'its row turns to Sent');
        assert_true(ms_wait($page, 'window.__ms.buttonRe("#ui-bulk-dialog", "^Send again to") === null'), '"Send again" is gone');
        assert_true(str_contains(ms_row($page, 'b-block'), 'Queued'), 'the other rows keep their result');

        $set(['send' => ['a-idle' => [ms_reply('failed', 'refused', 'Prompt not sent: held twice')]]]);
        ms_open($page, $base);
        ms_compose($page, ['a-idle', 'd-wait']);
        ms_type($page, 'hello');
        ms_send($page, 2);
        ms_need(ms_wait_button($page, MS_DIALOG, 'Done', 'enabled', 10.0), 'the run ends');
        $sent = inbox_requests($log, 'bulk_send');
        assert_equal(2, count($sent), 'a failure does not stop the later sends');
        assert_true(($sent[0]['include_working'] ?? false) === false, 'include_working is not set when the box is off');
        assert_true(ms_row_has($page, 'a-idle', 'Not sent: Prompt not sent: held twice'), 'the refusal is shown');
        ms_tap_button($page, MS_DIALOG, 'Done');
        assert_true(ms_wait($page, '!window.__ms.isOpen("#ui-bulk-dialog")'), 'Done closes the sheet');
        usleep(300000);
        assert_true(ms_eval($page, 'window.__ms.shownBoxes()') > 0, 'select mode stays while something is Not sent');
    });

    $group('Results: a reply without an outcome, skipped at check time, Done after success', static function () use (&$page, $base, $set, $log): void {
        $set(['send' => ['a-idle' => [['ok' => false, 'message' => 'Host agent unreachable right now']]]]);
        ms_open($page, $base);
        ms_compose($page, ['a-idle', 'c-work', 'd-wait']);
        ms_type($page, 'hello');
        ms_send($page, 2);
        ms_need(ms_wait_button($page, MS_DIALOG, 'Done', 'enabled', 10.0), 'the run ends');
        assert_true(ms_row_has($page, 'a-idle', 'Not sent: Host agent unreachable right now'), 'an error reply: "Not sent: <message>"');
        assert_true(ms_row_has($page, 'd-wait', 'Sent'), 'the next one is still sent');
        assert_true(preg_match('/Skipped: .*working/i', ms_row($page, 'c-work')) === 1, 'the working one stays "Skipped"');
        assert_equal(['a-idle', 'd-wait'], inbox_sorted(ms_sessions(inbox_requests($log, 'bulk_send'))), 'and gets no bulk_send');
        assert_true(ms_has_text($page, '1 sent, 0 queued, 1 skipped, 1 not sent', MS_DIALOG), 'summary: "1 sent, 0 queued, 1 skipped, 1 not sent"');

        $set();
        ms_open($page, $base);
        ms_compose($page, ['a-idle', 'b-block']);
        ms_type($page, 'hello');
        ms_send($page, 2);
        ms_need(ms_wait_button($page, MS_DIALOG, 'Done', 'enabled', 10.0), 'the run ends');
        assert_true(ms_has_text($page, '1 sent, 1 queued, 0 skipped, 0 not sent', MS_DIALOG), 'summary: "1 sent, 1 queued, 0 skipped, 0 not sent"');
        assert_true(ms_eval($page, 'window.__ms.buttonRe("#ui-bulk-dialog", "^Send again to") === null') === true, 'no "Send again" without a failure');
        ms_tap_button($page, MS_DIALOG, 'Done');
        assert_true(ms_wait($page, '!window.__ms.isOpen("#ui-bulk-dialog") && window.__ms.shownBoxes() === 0 && !window.__ms.shown(document.querySelector("#ui-select-bar"))'), 'Done leaves select mode');
        assert_equal(0, count(inbox_requests($log, 'answer_prompt')), 'a blocked recipient\'s prompt was not answered');
    });

    // Intent: a send with no readable reply may have arrived. It says so, is counted apart, is never offered for a
    // resend, does not stop the run, and keeps select mode and the draft.
    $group('No reply: the row says it may have been sent and is not offered again', static function () use (&$page, $base, $set, $log): void {
        $set(['send' => ['d-wait' => [ms_reply('failed', 'refused', 'busy right now'), ms_reply('sent')]]]);
        ms_open($page, $base);
        ms_compose($page, ['a-idle', 'b-block', 'd-wait', 'g-rest']);
        ms_type($page, 'draft under test');
        ms_lose_replies($page, ['a-idle' => 'reject', 'b-block' => 'html']);
        ms_send($page, 4);
        ms_need(ms_wait_button($page, MS_DIALOG, 'Done', 'enabled', 12.0), 'the run ends');
        assert_equal(['a-idle', 'b-block', 'd-wait', 'g-rest'], ms_sessions(ms_requests($log, 'bulk_send', 4)), 'the run goes on past each lost reply');
        assert_true(ms_row_says($page, 'a-idle', MS_NO_REPLY), 'a rejected fetch: the row reads "' . MS_NO_REPLY . '" (got "' . ms_row($page, 'a-idle') . '")');
        assert_true(ms_row_says($page, 'b-block', MS_NO_REPLY), 'a non-JSON body: the same (got "' . ms_row($page, 'b-block') . '")');
        assert_true(ms_row_has($page, 'd-wait', 'Not sent: busy right now'), 'a JSON refusal stays "Not sent: <message>"');
        assert_true(ms_has_text($page, '1 sent, 0 queued, 0 skipped, 1 not sent, 2 unknown', MS_DIALOG), 'summary ends with ", 2 unknown"');
        ms_need(ms_button($page, MS_DIALOG, 'Send again to 1') === 'enabled', '"Send again to 1": the unknown rows are not counted');
        ms_tap_button($page, MS_DIALOG, 'Send again to 1');
        $all = ms_requests($log, 'bulk_send', 5);
        ms_need(ms_wait_button($page, MS_DIALOG, 'Done', 'enabled', 8.0), 'the second run ends');
        usleep(500000);
        assert_equal(['a-idle', 'b-block', 'd-wait', 'g-rest', 'd-wait'], ms_sessions(inbox_requests($log, 'bulk_send')), 'only the Not sent row is sent again');
        assert_true(ms_row_says($page, 'a-idle', MS_NO_REPLY) && ms_row_says($page, 'b-block', MS_NO_REPLY), 'the unknown rows keep their text');
        assert_true(ms_has_text($page, '2 sent, 0 queued, 0 skipped, 0 not sent, 2 unknown', MS_DIALOG), 'they are still counted as unknown');
        assert_true(ms_eval($page, 'window.__ms.buttonRe("#ui-bulk-dialog", "^Send again to") === null') === true, 'no "Send again" is left');
        ms_tap_button($page, MS_DIALOG, 'Done');
        assert_true(ms_wait($page, '!window.__ms.isOpen("#ui-bulk-dialog")'), 'Done closes the sheet');
        usleep(300000);
        ms_need(ms_eval($page, 'window.__ms.shownBoxes()') > 0, 'Done keeps select mode while a row is unknown');
        ms_open_sheet($page, 4);
        assert_equal('draft under test', ms_eval($page, 'window.__ms.value("#ui-bulk-dialog textarea")'), 'and the draft is kept');
    });

    $group('No reply: an empty body, with nothing Not sent', static function () use (&$page, $base, $set, $log): void {
        $set();
        ms_open($page, $base);
        ms_compose($page, ['a-idle', 'd-wait']);
        ms_type($page, 'draft under test');
        ms_lose_replies($page, ['a-idle' => 'empty']);
        ms_send($page, 2);
        ms_need(ms_wait_button($page, MS_DIALOG, 'Done', 'enabled', 10.0), 'the run ends');
        assert_true(ms_row_says($page, 'a-idle', MS_NO_REPLY), 'the row reads "' . MS_NO_REPLY . '" (got "' . ms_row($page, 'a-idle') . '")');
        assert_true(ms_has_text($page, '1 sent, 0 queued, 0 skipped, 0 not sent, 1 unknown', MS_DIALOG), 'summary: "..., 0 not sent, 1 unknown"');
        assert_true(ms_eval($page, 'window.__ms.buttonRe("#ui-bulk-dialog", "^Send again to") === null') === true, 'no "Send again" for an unknown row');
        assert_equal(2, count(inbox_requests($log, 'bulk_send')), 'nothing is retried');
        ms_tap_button($page, MS_DIALOG, 'Done');
        assert_true(ms_wait($page, '!window.__ms.isOpen("#ui-bulk-dialog")'), 'Done closes the sheet');
        usleep(300000);
        ms_need(ms_eval($page, 'window.__ms.shownBoxes()') > 0, 'select mode stays');
        ms_open_sheet($page, 2);
        assert_equal('draft under test', ms_eval($page, 'window.__ms.value("#ui-bulk-dialog textarea")'), 'and the draft is kept');
    });

    // Intent: sends are strictly one after another with progress; the sheet cannot be closed by any means meanwhile.
    $group('While sending: one at a time, progress, the sheet cannot be closed', static function () use (&$page, $base, $set, $log): void {
        $set(['delay_ms' => ['bulk_send' => 1500]]);
        ms_open($page, $base);
        ms_compose($page, ['a-idle', 'd-wait', 'g-rest']);
        ms_type($page, 'hello');
        ms_eval($page, "(function () { var orig = window.fetch; window.__sends = { now: 0, max: 0, total: 0 }; window.fetch = function (u, o) { var body = o && o.body; var isSend = !!body && ((body.get && body.get('action') === 'bulk_send') || String(body).indexOf('action=bulk_send') !== -1); if (!isSend) { return orig.apply(this, arguments); } var s = window.__sends; s.now++; s.total++; s.max = Math.max(s.max, s.now); var done = function () { s.now--; }; return orig.apply(this, arguments).then(function (r) { done(); return r; }, function (e) { done(); throw e; }); }; return true; }())");
        ms_send($page, 3);
        assert_true(ms_wait($page, '/\b[01] of 3\b/.test(window.__ms.text("#ui-bulk-dialog"))', 2.0), 'progress "k of 3" shows');
        assert_equal('enabled', ms_button($page, MS_DIALOG, 'Stop'), '"Stop" is offered');
        ms_escape($page);
        assert_true(ms_eval($page, 'window.__ms.isOpen("#ui-bulk-dialog")') === true, 'Escape does not close it');
        ms_tap($page, "document.querySelector('#ui-bulk-dialog [data-close]')");
        assert_true(ms_eval($page, 'window.__ms.isOpen("#ui-bulk-dialog")') === true, 'nor the close button');
        ms_eval($page, "document.querySelector('#ui-bulk-dialog').dispatchEvent(new MouseEvent('click', { bubbles: true })); true");
        assert_true(ms_eval($page, 'window.__ms.isOpen("#ui-bulk-dialog")') === true, 'nor a tap on the backdrop');
        ms_eval($page, "(function () { var d = document.querySelector('#ui-bulk-dialog'); var h = d.querySelector('.ui-sheet-head') || d; function t(y) { return new Touch({ identifier: 1, target: h, clientX: 150, clientY: y }); } h.dispatchEvent(new TouchEvent('touchstart', { bubbles: true, touches: [t(100)], changedTouches: [t(100)] })); h.dispatchEvent(new TouchEvent('touchend', { bubbles: true, touches: [], changedTouches: [t(300)] })); return true; }())");
        usleep(150000);
        assert_true(ms_eval($page, 'window.__ms.isOpen("#ui-bulk-dialog")') === true, 'nor a swipe down');
        assert_true(ms_wait($page, '/\b[23] of 3\b/.test(window.__ms.text("#ui-bulk-dialog"))', 6.0), 'progress advances');
        ms_need(ms_wait_button($page, MS_DIALOG, 'Done', 'enabled', 12.0), 'the run ends');
        assert_equal(3, count(inbox_requests($log, 'bulk_send')), 'three sends');
        assert_equal(['now' => 0, 'max' => 1, 'total' => 3], ms_eval($page, 'window.__sends'), 'never two at once');
        assert_true(ms_button($page, MS_DIALOG, 'Stop') !== 'enabled', '"Stop" is gone afterwards');
        ms_escape($page);
        assert_true(ms_wait($page, '!window.__ms.isOpen("#ui-bulk-dialog")'), 'once finished it can be closed');
    });

    // Intent: nothing after the one in flight is sent; every unsent row reads "Not sent: stopped" and counts as not
    // sent, so "Send again" sends exactly those, Done keeps select mode and the draft stays.
    $group('Stop: unsent rows are Not sent: stopped', static function () use (&$page, $base, $set, $log): void {
        $stopped = static function () use (&$page, $base, $set, $log): array {
            $set(['delay_ms' => ['bulk_send' => 1500]]);
            ms_open($page, $base);
            ms_compose($page, ['a-idle', 'd-wait', 'g-rest']);
            ms_type($page, 'hello');
            $order = array_column(ms_rows($page), 'name');
            ms_send($page, 3);
            ms_need(ms_wait_button($page, MS_DIALOG, 'Stop', 'enabled', 2.0), '"Stop" shows');
            ms_requests($log, 'bulk_send', 1);
            ms_need(ms_tap_button($page, MS_DIALOG, 'Stop'), '"Stop" is tapped during the first send');
            ms_need(ms_wait_button($page, MS_DIALOG, 'Done', 'enabled', 8.0), 'the run ends');

            return $order;
        };
        $order = $stopped();
        usleep(2000000);
        assert_equal([$order[0]], ms_sessions(inbox_requests($log, 'bulk_send')), 'only the one in flight reached the host');
        assert_true(ms_row_has($page, $order[0], 'Sent') && !str_contains(ms_row($page, $order[0]), 'Not sent'), 'its result is still shown');

        foreach ([$order[1], $order[2]] as $name) {
            assert_true(ms_row_has($page, $name, 'Not sent: stopped'), "{$name}: \"Not sent: stopped\"");
        }

        assert_true(ms_has_text($page, '1 sent, 0 queued, 0 skipped, 2 not sent', MS_DIALOG), 'summary: "1 sent, 0 queued, 0 skipped, 2 not sent"');
        ms_need(ms_button($page, MS_DIALOG, 'Send again to 2') === 'enabled', '"Send again to 2" is offered');
        ms_tap_button($page, MS_DIALOG, 'Send again to 2');
        $sent = ms_requests($log, 'bulk_send', 3, 8.0);
        ms_need(ms_wait_button($page, MS_DIALOG, 'Done', 'enabled', 8.0), 'the second run ends');
        assert_equal($order, ms_sessions(inbox_requests($log, 'bulk_send')), 'exactly the two stopped rows are sent, in sheet order');
        assert_equal('hello', trim((string)($sent[2]['text'] ?? '')), 'with the same text');

        foreach ([$order[1], $order[2]] as $name) {
            assert_true(ms_row_has($page, $name, 'Sent') && !str_contains(ms_row($page, $name), 'Not sent'), "{$name} turns to Sent");
        }

        $stopped();
        ms_need(ms_tap_button($page, MS_DIALOG, 'Done'), '"Done" is tapped after a Stop');
        assert_true(ms_wait($page, '!window.__ms.isOpen("#ui-bulk-dialog")'), 'the sheet closes');
        usleep(300000);
        assert_true(ms_eval($page, 'window.__ms.shownBoxes()') > 0, 'select mode stays');
        ms_need(ms_tap_button($page, MS_BAR, 'Message…') && ms_wait($page, 'window.__ms.isOpen("#ui-bulk-dialog")'), 'the sheet opens again');
        assert_equal('hello', ms_eval($page, 'window.__ms.value("#ui-bulk-dialog textarea")'), 'and the draft is kept');
    });

    // Intent: "Send again" keeps the first run's roster, even though fewer than two rows are being sent then.
    $group('Send again keeps the roster of the first run', static function () use (&$page, $base, $set, $log): void {
        $set(['send' => ['d-wait' => [ms_reply('failed', 'refused', 'busy right now'), ms_reply('sent')]]]);
        ms_open($page, $base);
        ms_compose($page, ['a-idle', 'd-wait', 'g-rest']);
        ms_type($page, 'hello');
        ms_toggle($page, MS_LIST_LABEL);
        ms_send($page, 3);
        ms_need(ms_wait_button($page, MS_DIALOG, 'Send again to 1', 'enabled', 10.0), '"Send again to 1" is offered');
        $first = inbox_requests($log, 'bulk_send', 'd-wait')[0] ?? [];
        $roster = inbox_sorted(array_values((array)($first['roster'] ?? [])));
        ms_need(count(array_intersect($roster, ['a-idle', 'g-rest'])) === 2, 'the first send carried the other two in its roster');
        ms_tap_button($page, MS_DIALOG, 'Send again to 1');
        $all = ms_requests($log, 'bulk_send', 4);
        ms_need(count($all) === 4, 'one more send');
        assert_equal('d-wait', $all[3]['session'] ?? null, 'to the failed row');
        assert_equal($roster, inbox_sorted(array_values((array)($all[3]['roster'] ?? []))), 'with the same roster as the first time');
        assert_equal('hello', trim((string)($all[3]['text'] ?? '')), 'and the same text');
    });

    // Intent: the draft is cleared by a run with nothing Not sent (whichever way the sheet is closed afterwards, and
    // also when "Send again" clears the last failure) and kept otherwise.
    $group('Draft is cleared after a clean run and kept otherwise', static function () use (&$page, $base, $set): void {
        $draftBox = 'window.__ms.value("#ui-bulk-dialog textarea")';
        $reopen = static function () use (&$page): void {
            ms_need(ms_wait($page, '!window.__ms.isOpen("#ui-bulk-dialog")'), 'the sheet is closed');

            if (ms_eval($page, 'window.__ms.shownBoxes()') === 0) {
                ms_select_mode($page);
            }

            if (ms_checked($page) === []) {
                ms_tick($page, 'a-idle');
            }

            ms_need(ms_tap_button($page, MS_BAR, 'Message…') && ms_wait($page, 'window.__ms.isOpen("#ui-bulk-dialog") && window.__ms.rows().length > 0'), 'the sheet opens again');
        };
        $run = static function (array $state) use (&$page, $base, $set): void {
            $set($state);
            ms_open($page, $base);
            ms_compose($page, ['a-idle', 'd-wait']);
            ms_type($page, 'draft under test');
            ms_send($page, 2);
            ms_need(ms_wait_button($page, MS_DIALOG, 'Done', 'enabled', 10.0), 'the run ends');
        };

        $run([]);
        ms_tap_button($page, MS_DIALOG, 'Done');
        $reopen();
        assert_equal('', ms_eval($page, $draftBox), 'all sent, then Done: the draft is gone');

        $run([]);
        ms_tap($page, "document.querySelector('#ui-bulk-dialog [data-close]')");
        $reopen();
        assert_equal('', ms_eval($page, $draftBox), 'all sent, then the close button: the draft is gone too');

        $failOnce = ['send' => ['d-wait' => [ms_reply('failed', 'refused', 'busy right now'), ms_reply('sent')]]];
        $run($failOnce);
        ms_tap_button($page, MS_DIALOG, 'Done');
        $reopen();
        assert_equal('draft under test', ms_eval($page, $draftBox), 'a Not sent row: the draft is kept');

        $run($failOnce);
        ms_need(ms_tap_button($page, MS_DIALOG, 'Send again to 1'), '"Send again" is tapped');
        ms_need(ms_wait($page, 'window.__ms.rows().every(function (r) { return r.text.indexOf("Not sent") === -1; })', 8.0) && ms_wait_button($page, MS_DIALOG, 'Done', 'enabled', 8.0), 'the second run ends with nothing Not sent');
        ms_tap_button($page, MS_DIALOG, 'Done');
        $reopen();
        assert_equal('', ms_eval($page, $draftBox), 'after "Send again" leaves nothing Not sent the draft is gone');
    });

    // ---- saved messages in the sheet ---------------------------------------------------------------------------------

    // Intent: the menu lists names in host order; picking only edits the box (fill, then blank line append) and
    // never sends; the flag switches the list checkbox on.
    $group('Sheet: the Saved menu fills and appends, never sends', static function () use (&$page, $base, $set, $log): void {
        $set();
        ms_open($page, $base);
        ms_compose($page, ['a-idle', 'd-wait']);
        ms_need(ms_wait($page, 'window.__ms.first(\'#ui-bulk-dialog [data-act="saved-open"]\') !== null'), 'the sheet has a Saved button');
        assert_equal('Saved', ms_eval($page, 'window.__ms.norm(window.__ms.first(\'#ui-bulk-dialog [data-act="saved-open"]\').textContent)'), 'labelled "Saved"');
        ms_open_saved($page, MS_DIALOG);
        assert_equal(['Continue', 'Coordinate'], ms_menu($page, ['Continue', 'Coordinate']), 'the entries by name, in order');
        assert_equal('disabled', ms_button($page, '[data-saved-menu]', 'Save current text'), '"Save current text" is disabled with an empty box');
        assert_equal('enabled', ms_button($page, '[data-saved-menu]', 'Manage…'), '"Manage…" is offered');
        ms_pick($page, 'Continue');
        assert_true(ms_wait($page, 'window.__ms.value("#ui-bulk-dialog textarea") === "Continue your work."'), 'an empty box is filled');
        assert_equal(false, ms_box($page, MS_LIST_LABEL)['checked'] ?? null, 'an entry without the flag leaves the list off');
        ms_open_saved($page, MS_DIALOG);
        assert_equal('enabled', ms_button($page, '[data-saved-menu]', 'Save current text'), '"Save current text" is enabled with text');
        ms_pick($page, 'Coordinate');
        assert_true(ms_wait($page, 'window.__ms.value("#ui-bulk-dialog textarea").replace(/\r\n/g, "\n") === ' . ms_js("Continue your work.\n\n" . MS_COORDINATE)), 'otherwise the entry is added after a blank line');
        assert_true(ms_wait($page, 'window.__ms.checkbox("#ui-bulk-dialog", "Include the list of recipients").checked'), 'an entry with the flag switches the list on');
        assert_true(ms_has_text($page, MS_BLOCK_HEAD, MS_DIALOG), 'and the block is previewed');
        usleep(500000);
        assert_equal(0, count(inbox_requests($log, 'bulk_send')) + count(inbox_requests($log, 'send_message')), 'picking never sends');
        ms_send($page, 2);
        $sent = ms_requests($log, 'bulk_send', 2);
        assert_equal("Continue your work.\n\n" . MS_COORDINATE, trim(ms_lf($sent[0]['text'] ?? '')), 'the text sent is the box text, without the appended block (the host adds it)');
        assert_true(count((array)($sent[0]['roster'] ?? [])) >= 1, 'with a roster');
    });

    // Intent: Save current text saves at once at the end with no question; name = first line cut at 60; the sheet
    // saves the list checkbox as the flag; a refusal keeps the text and shows the host message.
    $group('Sheet: Save current text', static function () use (&$page, $base, $set, $log): void {
        $set();
        ms_open($page, $base);
        ms_compose($page, ['a-idle', 'd-wait']);
        ms_eval($page, 'window.__asked = 0; window.prompt = function () { window.__asked++; return null; }; window.confirm = function () { window.__asked++; return false; }; true');
        $first = 'Run the whole test suite and report every failure with its file name please';
        $name = mb_substr($first, 0, 60);
        ms_type($page, $first . "\nthen stop");
        ms_open_saved($page, MS_DIALOG);
        ms_need(ms_tap_button($page, '[data-saved-menu]', 'Save current text'), '"Save current text" is tapped');
        $saves = ms_requests($log, 'canned_save', 1);
        ms_need(count($saves) === 1, 'one canned_save');
        assert_equal($first . "\nthen stop", trim(ms_lf($saves[0]['text'] ?? '')), 'with the box text');
        assert_true(empty($saves[0]['include_recipients']), 'flag off, as the checkbox is');
        assert_true(!array_key_exists('id', $saves[0]) || in_array($saves[0]['id'], [null, ''], true), 'with no id: a new entry');
        assert_true(!array_key_exists('name', $saves[0]) || $saves[0]['name'] === $name, 'no name is posted (never an empty one), or exactly the first line cut at 60');
        assert_equal(0, ms_eval($page, 'window.__asked'), 'nothing is asked');
        assert_equal($first . "\nthen stop", ms_lf(ms_eval($page, 'window.__ms.value("#ui-bulk-dialog textarea")')), 'the box keeps the text');

        ms_toggle($page, MS_LIST_LABEL);
        ms_type($page, 'Second saved one');
        ms_open_saved($page, MS_DIALOG);
        ms_tap_button($page, '[data-saved-menu]', 'Save current text');
        $saves = ms_requests($log, 'canned_save', 2);
        ms_need(count($saves) === 2, 'a second canned_save');
        assert_true(!empty($saves[1]['include_recipients']), 'the ticked list checkbox is saved as the flag');
        assert_true(!array_key_exists('name', $saves[1]) || $saves[1]['name'] === 'Second saved one', 'again no name, or exactly the first line');

        ms_tap($page, "document.querySelector('#ui-bulk-dialog [data-close]')");
        ms_open_sheet($page, 2);
        ms_open_saved($page, MS_DIALOG);
        assert_equal(['Continue', 'Coordinate', $name, 'Second saved one'], ms_menu($page, ['Continue', 'Coordinate', $name, 'Second saved one']), 'the new entries are at the end');
        assert_equal(0, count(inbox_requests($log, 'bulk_send')), 'saving sends nothing');

        $set(['replies' => ['canned_save' => ['ok' => false, 'message' => 'You already have 30 saved messages']]]);
        ms_open($page, $base);
        ms_compose($page, ['a-idle']);
        ms_type($page, 'one too many');
        ms_open_saved($page, MS_DIALOG);
        ms_tap_button($page, '[data-saved-menu]', 'Save current text');
        assert_true(ms_has_text($page, 'You already have 30 saved messages'), 'a refusal shows the host message');
        assert_equal('one too many', ms_eval($page, 'window.__ms.value("#ui-bulk-dialog textarea")'), 'and keeps what was typed');
    });

    // Intent: the dialog lists everything; move (disabled at the ends), edit with Save/Cancel, delete with confirm;
    // a refused change keeps the typed values; the menu follows the new state; names are text.
    $group('Manage dialog: list, move, edit, delete', static function () use (&$page, $base, $set, $change, $log): void {
        $canned = [
            ['id' => 11, 'name' => 'First one', 'text' => 'text of first', 'include_recipients' => false],
            ['id' => 12, 'name' => '<b>Second</b>', 'text' => 'text of second', 'include_recipients' => true],
            ['id' => 13, 'name' => 'Third one', 'text' => 'text of third', 'include_recipients' => false],
        ];
        $set(['canned' => $canned]);
        ms_open($page, $base);
        ms_compose($page, ['a-idle']);
        ms_open_saved($page, MS_DIALOG);
        assert_equal(['First one', '<b>Second</b>', 'Third one'], ms_menu($page, ['First one', '<b>Second</b>', 'Third one']), 'the menu shows names as text');
        ms_open_manage($page, MS_DIALOG);
        assert_equal(['11', '12', '13'], ms_canned_ids($page), 'every entry is listed in order');
        assert_contains('<b>Second</b>', ms_text($page, ms_canned_row(12)), 'a name with markup is shown as text');
        assert_equal(0, ms_eval($page, "document.querySelectorAll('#ui-canned-dialog [data-canned-row] b').length"), 'no element is made from it');
        assert_equal(['disabled', 'enabled'], [ms_button($page, ms_canned_row(11), 'Move up'), ms_button($page, ms_canned_row(11), 'Move down')], 'first: Move up disabled');
        assert_equal(['enabled', 'enabled'], [ms_button($page, ms_canned_row(12), 'Move up'), ms_button($page, ms_canned_row(12), 'Move down')], 'middle: both enabled');
        assert_equal(['enabled', 'disabled'], [ms_button($page, ms_canned_row(13), 'Move up'), ms_button($page, ms_canned_row(13), 'Move down')], 'last: Move down disabled');

        ms_tap_button($page, ms_canned_row(13), 'Move up');
        $moves = ms_requests($log, 'canned_move', 1);
        assert_equal([13, 'up'], [(int)($moves[0]['id'] ?? 0), $moves[0]['direction'] ?? null], 'Move up posts canned_move up');
        assert_equal(['11', '13', '12'], ms_canned_ids($page, ['11', '13', '12']), 'and the list follows');
        assert_true(ms_wait_button($page, ms_canned_row(12), 'Move down', 'disabled'), 'the ends move with the order');
        ms_tap_button($page, ms_canned_row(11), 'Move down');
        $moves = ms_requests($log, 'canned_move', 2);
        assert_equal([11, 'down'], [(int)($moves[1]['id'] ?? 0), $moves[1]['direction'] ?? null], 'Move down posts canned_move down');
        assert_equal(['13', '11', '12'], ms_canned_ids($page, ['13', '11', '12']), 'and the list follows');

        $row = ms_canned_row(11);
        ms_need(ms_tap_button($page, $row, 'Edit'), '"Edit" is tapped');
        ms_need(ms_wait($page, 'window.__ms.first(' . ms_js("{$row} textarea") . ') !== null'), 'the row becomes a form');
        assert_equal('First one', ms_eval($page, 'window.__ms.value(' . ms_js("{$row} input[type=text]") . ')'), 'with the name');
        assert_equal('text of first', ms_eval($page, 'window.__ms.value(' . ms_js("{$row} textarea") . ')'), 'the text');
        assert_equal(false, ms_eval($page, 'document.querySelector(' . ms_js("{$row} input[type=checkbox]") . ').checked'), 'and the flag');
        ms_eval($page, 'window.__ms.set(' . ms_js("{$row} input[type=text]") . ', "Thrown away")');
        ms_tap_button($page, $row, 'Cancel');
        assert_true(ms_has_text($page, 'First one', $row) && !str_contains(ms_text($page, $row), 'Thrown away'), 'Cancel restores the entry');
        assert_equal(0, count(inbox_requests($log, 'canned_save')), 'and saves nothing');

        ms_tap_button($page, $row, 'Edit');
        ms_need(ms_wait($page, 'window.__ms.first(' . ms_js("{$row} textarea") . ') !== null'), 'Edit again');
        ms_eval($page, 'window.__ms.set(' . ms_js("{$row} input[type=text]") . ', "Renamed")');
        ms_eval($page, 'window.__ms.set(' . ms_js("{$row} textarea") . ', "new text\nsecond line")');
        ms_tap($page, 'window.__ms.first(' . ms_js("{$row} input[type=checkbox]") . ')');
        $change(['canned' => $canned, 'replies' => ['canned_save' => ['ok' => false, 'message' => 'That name is too long for the host']]]);
        ms_tap_button($page, $row, 'Save');
        assert_true(ms_has_text($page, 'That name is too long for the host'), 'a refused save shows the host message');
        assert_equal('Renamed', ms_eval($page, 'window.__ms.value(' . ms_js("{$row} input[type=text]") . ')'), 'and keeps the typed name');
        assert_equal("new text\nsecond line", ms_lf(ms_eval($page, 'window.__ms.value(' . ms_js("{$row} textarea") . ')')), 'and text');
        $change(['canned' => $canned]);
        ms_tap_button($page, $row, 'Save');
        $saves = ms_requests($log, 'canned_save', 2);
        $save = $saves[1] ?? [];
        assert_equal([11, 'Renamed', "new text\nsecond line", true], [(int)($save['id'] ?? 0), $save['name'] ?? null, trim(ms_lf($save['text'] ?? '')), !empty($save['include_recipients'])], 'Save posts id, name, text and flag');
        assert_true(ms_wait($page, 'window.__ms.first(' . ms_js("{$row} textarea") . ') === null') && ms_has_text($page, 'Renamed', $row), 'the row shows the new name');
        assert_equal(['13', '11', '12'], ms_canned_ids($page), 'in the same position');

        ms_eval($page, 'window.__confirms = 0; window.__answer = false; window.confirm = function () { window.__confirms++; return window.__answer; }; true');
        ms_tap_button($page, ms_canned_row(13), 'Delete');
        usleep(500000);
        assert_equal(1, ms_eval($page, 'window.__confirms'), '"Delete" asks to confirm');
        assert_equal(0, count(inbox_requests($log, 'canned_delete')), 'declined: nothing is deleted');
        ms_eval($page, 'window.__answer = true; true');
        ms_tap_button($page, ms_canned_row(13), 'Delete');
        $deletes = ms_requests($log, 'canned_delete', 1);
        assert_equal(13, (int)($deletes[0]['id'] ?? 0), 'accepted: canned_delete with the id');
        assert_equal(['11', '12'], ms_canned_ids($page, ['11', '12']), 'the row goes');

        ms_need(ms_tap($page, "document.querySelector('#ui-canned-dialog [data-close]')"), 'the dialog is closed');
        assert_true(ms_wait($page, '!window.__ms.isOpen("#ui-canned-dialog") && window.__ms.isOpen("#ui-bulk-dialog")'), 'back to the compose sheet');
        ms_open_saved($page, MS_DIALOG);
        assert_equal(['Renamed', '<b>Second</b>'], ms_menu($page, ['Renamed', '<b>Second</b>']), 'the menu follows the changes');
        assert_equal(0, count(inbox_requests($log, 'bulk_send')), 'managing never sends');

        $set(['canned' => []]);
        ms_open($page, $base);
        ms_compose($page, ['a-idle']);
        ms_open_saved($page, MS_DIALOG);
        usleep(500000);
        assert_equal([], ms_menu($page), 'with every entry deleted the menu lists none (nothing is restored by the page)');
        assert_equal('enabled', ms_button($page, '[data-saved-menu]', 'Manage…'), 'and still offers Manage…');
    });

    // ---- session page ---------------------------------------------------------------------------------------------

    // Intent: composer only; flag-on entries hidden in the menu but listed in Manage; picking edits the box and
    // never sends; saving there stores flag off.
    $group('Session page: Saved menu, Save current text, Manage', static function () use (&$page, $set, $session, $log): void {
        $set();
        $session('a-idle');
        ms_need(ms_wait($page, 'window.__ms.first(\'#sess-compose [data-act="saved-open"]\') !== null'), 'the composer has a Saved button');
        ms_open_saved($page, '#sess-compose');
        assert_equal(['Continue'], ms_menu($page, ['Continue']), 'entries with the recipient-list flag are hidden');
        assert_equal('disabled', ms_button($page, '[data-saved-menu]', 'Save current text'), '"Save current text" disabled with an empty box');
        ms_pick($page, 'Continue');
        assert_true(ms_wait($page, 'window.__ms.value("#sess-text") === "Continue your work."'), 'an empty box is filled');
        assert_true(ms_wait($page, '!document.querySelector("#sess-send").disabled'), 'Send is enabled by it');
        ms_open_saved($page, '#sess-compose');
        ms_pick($page, 'Continue');
        assert_true(ms_wait($page, 'window.__ms.value("#sess-text").replace(/\r\n/g, "\n") === "Continue your work.\n\nContinue your work."'), 'a second pick appends after a blank line');
        usleep(600000);
        assert_equal(0, count(inbox_requests($log, 'send_message')) + count(inbox_requests($log, 'bulk_send')), 'picking never sends');

        ms_eval($page, 'window.__ms.set("#sess-text", "Report your status")');
        ms_open_saved($page, '#sess-compose');
        ms_need(ms_tap_button($page, '[data-saved-menu]', 'Save current text'), '"Save current text" is tapped');
        $saves = ms_requests($log, 'canned_save', 1);
        assert_equal('Report your status', trim((string)($saves[0]['text'] ?? '')), 'canned_save with the composer text');
        assert_true(empty($saves[0]['include_recipients']), 'flag off');
        assert_true(!array_key_exists('name', $saves[0] ?? []) || $saves[0]['name'] === 'Report your status', 'no name posted, or exactly the first line');
        assert_equal('Report your status', ms_eval($page, 'window.__ms.value("#sess-text")'), 'the box keeps the text');

        $session('a-idle');
        ms_open_saved($page, '#sess-compose');
        assert_equal(['Continue', 'Report your status'], ms_menu($page, ['Continue', 'Report your status']), 'the new entry is at the end');
        ms_open_manage($page, '#sess-compose');
        assert_equal(['1', '2', '3'], ms_canned_ids($page, ['1', '2', '3']), 'Manage lists every entry, the flagged one included');
        assert_contains('Coordinate', ms_text($page, ms_canned_row(2)), 'Coordinate is there');
        ms_eval($page, 'window.confirm = function () { return true; }; true');
        ms_tap_button($page, ms_canned_row(1), 'Delete');
        assert_equal(['2', '3'], ms_canned_ids($page, ['2', '3']), 'deleting works here too');
        ms_tap_button($page, ms_canned_row(3), 'Move up');
        assert_equal(['3', '2'], ms_canned_ids($page, ['3', '2']), 'and moving');
        assert_equal(0, count(inbox_requests($log, 'send_message')), 'none of it sends');

        $set(['replies' => ['canned_save' => ['ok' => false, 'message' => 'Saved list is full on the host']]]);
        $session('a-idle');
        ms_eval($page, 'window.__ms.set("#sess-text", "keep me")');
        ms_open_saved($page, '#sess-compose');
        ms_tap_button($page, '[data-saved-menu]', 'Save current text');
        assert_true(ms_has_text($page, 'Saved list is full on the host'), 'a refusal shows the host message');
        assert_equal('keep me', ms_eval($page, 'window.__ms.value("#sess-text")'), 'and keeps the text');
    });

    $group('Session page: no Saved button without a composer', static function () use (&$page, $base, $set, $session): void {
        $set();
        $session('a-idle');
        ms_need(ms_wait($page, 'window.__ms.first(\'[data-act="saved-open"]\') !== null'), 'the button exists where the composer does');

        foreach (['e-term' => 'a terminal session', 'f-ro' => 'a read-only session', 'b-block' => 'a blocked session'] as $name => $what) {
            $session($name, 0);
            usleep(1200000);
            assert_equal(false, ms_eval($page, "window.__ms.shown(document.querySelector('#sess-text'))"), "{$what} has no composer");
            assert_equal(null, ms_eval($page, 'window.__ms.first(\'[data-act="saved-open"]\')'), "{$what} shows no Saved button");
        }
    });

    // ---- layout at phone and desktop width ---------------------------------------------------------------------------

    // 1050px, not 1440px: from 1100px a standalone /session page moves into the dashboard shell (test_ui_wide_layout_browser.php).
    // Intent: at both widths every new control is on screen, tappable (real clicks) and nothing scrolls sideways.
    foreach ([[390, 844, true], [1050, 900, false]] as [$width, $height, $mobile]) {
        $group("Layout and one full run at {$width}px", static function () use (&$page, $base, $set, $session, $log, $width, $height, $mobile): void {
            cdp_set_viewport($page, $width, $height, 1.0, $mobile);
            $set(['rows' => ms_fixture_rows(['a-idle' => ['title' => 'A very long title that has to wrap or be cut on a narrow screen ' . str_repeat('word', 20)]])]);
            ms_open($page, $base, 'inbox');
            ms_select_mode($page);
            assert_true(ms_eval($page, 'window.__ms.inViewport("#ui-select-bar")') === true, 'the selection bar is inside the viewport');
            assert_equal(true, ms_eval($page, "(function () { var t = document.querySelector('.ui-tabbar'); if (!window.__ms.shown(t)) { return true; } var b = document.querySelector('#ui-select-bar').getBoundingClientRect(), r = t.getBoundingClientRect(); return b.bottom <= r.top + 1 || b.top >= r.bottom - 1; }())"), 'it does not cover the tab bar');

            if ($width < 600) {
                assert_equal(true, ms_eval($page, "document.querySelector('#ui-select-bar').getBoundingClientRect().bottom <= document.querySelector('.ui-tabbar').getBoundingClientRect().top + 1"), 'and sits above it');
            }

            assert_equal(false, ms_eval($page, 'window.__ms.sideways()'), 'no sideways scroll in select mode');
            ms_tick($page, 'a-idle');
            ms_tick($page, 'd-wait');
            assert_true(ms_selected_label($page, 2), 'two real taps select two');
            ms_open_sheet($page, 2);
            assert_true(ms_eval($page, 'window.__ms.inViewport("#ui-bulk-dialog")') === true, 'the compose sheet is inside the viewport');
            ms_open_saved($page, MS_DIALOG);
            assert_true(ms_eval($page, 'window.__ms.inViewport("[data-saved-menu]")') === true, 'the saved menu is inside the viewport');
            ms_pick($page, 'Continue');
            ms_open_manage($page, MS_DIALOG);
            assert_true(ms_eval($page, 'window.__ms.inViewport("#ui-canned-dialog")') === true, 'the manage dialog is inside the viewport');
            assert_equal(false, ms_eval($page, "(function () { var d = document.querySelector('#ui-canned-dialog'); return d.scrollWidth > d.clientWidth + 1; }())"), 'and does not scroll sideways');
            ms_tap($page, "document.querySelector('#ui-canned-dialog [data-close]')");
            ms_need(ms_wait($page, '!window.__ms.isOpen("#ui-canned-dialog")'), 'it closes');
            assert_equal(false, ms_eval($page, "(function () { var d = document.querySelector('#ui-bulk-dialog'); return d.scrollWidth > d.clientWidth + 1; }())"), 'the sheet does not scroll sideways');
            ms_send($page, 2);
            ms_need(ms_wait_button($page, MS_DIALOG, 'Done', 'enabled', 10.0), 'the run ends');
            assert_equal(2, count(inbox_requests($log, 'bulk_send')), 'both are sent');
            ms_need(ms_tap_button($page, MS_DIALOG, 'Done'), '"Done" is tappable');
            assert_true(ms_wait($page, 'window.__ms.shownBoxes() === 0'), 'select mode ends');
            assert_equal(false, ms_eval($page, 'window.__ms.sideways()'), 'no sideways scroll afterwards');

            $session('a-idle');
            ms_need(ms_wait($page, 'window.__ms.inViewport(\'#sess-compose [data-act="saved-open"]\')'), 'session page: the Saved button is on screen');
            assert_true(ms_eval($page, 'window.__ms.inViewport("#sess-text") && window.__ms.inViewport("#sess-send")') === true, 'with the text box and Send');
            assert_equal(true, ms_eval($page, "document.querySelector('#sess-text').getBoundingClientRect().width >= 100"), 'the text box keeps a usable width');
            ms_open_saved($page, '#sess-compose');
            assert_true(ms_eval($page, 'window.__ms.inViewport("[data-saved-menu]")') === true, 'its menu is inside the viewport');
            ms_pick($page, 'Continue');
            assert_true(ms_wait($page, 'window.__ms.value("#sess-text") === "Continue your work."'), 'a tap picks the entry');
            assert_equal(false, ms_eval($page, 'window.__ms.sideways()'), 'no sideways scroll');
        });
    }

    // Intent: when a run ends, "Send again to N" and "Done" are on screen and take a tap where they are, however long
    // the result rows are.
    foreach ([[390, 844, true], [1050, 900, false]] as [$width, $height, $mobile]) {
        foreach ([5, 12] as $count) {
            $group("After a run no scrolling is needed: {$count} recipients at {$width}px", static function () use (&$page, $base, $set, $log, $width, $height, $mobile, $count): void {
                cdp_set_viewport($page, $width, $height, 1.0, $mobile);
                $rows = ms_fixture_rows();
                $names = ['a-idle', 'd-wait'];

                for ($i = 1; count($names) < $count; $i++) {
                    $rows[] = ms_row_fixture("h-{$i}", 'your_move', "Extra session {$i}", 'shop');
                    $names[] = "h-{$i}";
                }

                $long = 'Prompt not sent: this context is large and the cache is cold, send it again to continue';
                $set(['rows' => $rows, 'send' => array_fill_keys($names, [ms_reply('failed', 'refused', $long), ms_reply('sent', null, 'Message sent', true, $long)])]);
                ms_open($page, $base, 'list', count($rows));
                ms_compose($page, $names);
                ms_type($page, 'hello');
                ms_send($page, $count);
                ms_need(ms_wait_button($page, MS_DIALOG, 'Done', 'enabled', 20.0), 'the run ends');
                usleep(400000);
                assert_true(ms_eval($page, 'window.__ms.reach("#ui-bulk-dialog", "Done") !== null') === true, '"Done" is on screen and uncovered without scrolling');
                ms_need(ms_tap_unscrolled($page, MS_DIALOG, "Send again to {$count}"), "\"Send again to {$count}\" is tappable without scrolling");
                ms_need(count(ms_requests($log, 'bulk_send', 2 * $count, 20.0)) === 2 * $count, 'that tap sends again');
                ms_need(ms_wait_button($page, MS_DIALOG, 'Done', 'enabled', 20.0), 'the second run ends');
                usleep(400000);
                ms_need(ms_tap_unscrolled($page, MS_DIALOG, 'Done'), '"Done" is tappable without scrolling');
                assert_true(ms_wait($page, '!window.__ms.isOpen("#ui-bulk-dialog")'), 'that tap closes the sheet');
            });
        }
    }

    $group('The selection bar is one row at 390px', static function () use (&$page, $base, $set, $phone): void {
        $phone();
        $set();
        ms_open($page, $base, 'list');
        ms_select_mode($page);
        ms_bar_one_row($page, '0 selected');
        ms_tick($page, 'a-idle');
        ms_tick($page, 'd-wait');
        ms_need(ms_selected_label($page, 2), '2 selected');
        ms_bar_one_row($page, '2 selected');

        $rows = ms_fixture_rows();

        for ($i = 1; $i <= 15; $i++) {
            $rows[] = ms_row_fixture("h-{$i}", 'your_move', "Extra session {$i}", 'shop');
        }

        $set(['rows' => $rows]);
        ms_open($page, $base, 'list', count($rows));
        ms_select_mode($page);
        ms_need(ms_tap_button($page, MS_BAR, 'Select shown') && ms_selected_label($page, 20), '20 selected, the widest count');
        ms_bar_one_row($page, '20 selected');
    });
} finally {
    cdp_close_page($page);
    cdp_shutdown($browser);
}

test_exit();
