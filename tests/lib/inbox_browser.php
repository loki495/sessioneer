<?php

declare(strict_types=1);

/**
 * Browser helpers for the Phase 3 (dashboard Inbox) tests. They read the page through the stable hooks of Contract 11.11
 * ([data-view], [data-inbox-section], [data-lane], the card data- attributes, data-act buttons, the dialogs by id) and
 * fall back to a control's exact visible text only where the Contract names a label but no hook (the answer options,
 * "Type something", "Summarize"-style labels are hooked, "Already handled" and "Open session to answer" are text).
 * Requires tests/lib/cdp.php.
 */

require_once __DIR__ . '/cdp.php';

/** The in-page helper object, installed once per page load with ibb_install(). */
const IBB_JS = <<<'JS'
(function () {
  var CLICKABLE = 'button, a, summary, label, [role=button], [role=tab], [role=radio], [role=menuitem], input[type=button], input[type=submit]';
  var HEADING = 'summary, h2, h3, h4, button, [role=button], [data-toggle]';
  function norm(s) { return String(s == null ? '' : s).replace(/\s+/g, ' ').trim(); }
  function shown(el) {
    if (!el || !el.getClientRects || !el.getClientRects().length) { return false; }
    var cs = getComputedStyle(el);
    return cs.visibility !== 'hidden' && cs.display !== 'none';
  }
  function slice(list) { return Array.prototype.slice.call(list); }
  function textOf(el) {
    if (el.tagName === 'INPUT') { return norm(el.value); }
    var t = norm(el.textContent);
    return t === '' && el.getAttribute('aria-label') ? norm(el.getAttribute('aria-label')) : t;
  }
  function inDialog(el) { return !!el.closest('dialog, [role=dialog], [aria-modal=true], .ui-sheet'); }
  function cardEls() { return slice(document.querySelectorAll('.ui-card[data-session]')).filter(function (c) { return !inDialog(c); }); }
  function name(c) { return c.getAttribute('data-session'); }
  function topDialog() {
    var list = slice(document.querySelectorAll('dialog[open], [role=dialog], [aria-modal=true], .ui-sheet')).filter(shown);
    return list.length ? list[list.length - 1] : null;
  }
  function scopeOf(which) {
    if (which === 'sheet') { return topDialog() || document.createElement('div'); }
    return typeof which === 'string' && which ? (document.querySelector(which) || document.createElement('div')) : null;
  }
  function findText(text, root) { return slice((root || document).querySelectorAll(CLICKABLE)).filter(function (el) { return shown(el) && textOf(el) === text; }); }
  function findRe(source, root) { var re = new RegExp(source); return slice((root || document).querySelectorAll(CLICKABLE)).filter(function (el) { return shown(el) && re.test(textOf(el)); }); }
  function acts(act, root) { return slice((root || document).querySelectorAll('[data-act="' + act + '"]')).filter(shown); }
  function headingOf(group) {
    var list = slice(group.querySelectorAll(HEADING)).filter(function (el) { return !el.closest('.ui-card'); });
    if (list.length) { return list[0]; }
    var first = group.firstElementChild;
    return first && !first.matches('.ui-card') ? first : group;
  }
  function split(groups, key) {
    var inGroup = [];
    var out = groups.map(function (g) {
      var cards = slice(g.querySelectorAll('.ui-card[data-session]')).filter(function (c) { return !inDialog(c); });
      cards.forEach(function (c) { inGroup.push(c); });
      var r = g.getBoundingClientRect();
      return {
        key: g.getAttribute(key), count: g.hasAttribute('data-count') ? parseInt(g.getAttribute('data-count'), 10) : null,
        needs: g.hasAttribute('data-needs') ? parseInt(g.getAttribute('data-needs'), 10) : null,
        text: norm(headingOf(g).textContent), shown: shown(g), cards: cards.map(name), shownCards: cards.filter(shown).map(name),
        left: r.left, top: r.top, width: r.width, right: r.right
      };
    });
    return { groups: out, orphans: cardEls().filter(function (c) { return inGroup.indexOf(c) === -1; }).map(name) };
  }
  function group(attr, key) { return slice(document.querySelectorAll('[' + attr + ']')).filter(function (g) { return g.getAttribute(attr) === key; })[0] || null; }
  return {
    norm: norm, shown: shown,
    cards: function () { return cardEls().map(function (c) { return { name: name(c), shown: shown(c) }; }); },
    shownCards: function () { return cardEls().filter(shown).map(name); },
    card: function (n) { return cardEls().filter(function (c) { return name(c) === n; })[0] || null; },
    cardText: function (n) { var c = this.card(n); return c ? norm(c.innerText) : null; },
    attrs: function (n) {
      var c = this.card(n);
      if (!c) { return null; }
      var out = {};
      ['data-bucket', 'data-since', 'data-activity', 'data-project', 'data-project-label', 'data-color', 'data-unread'].forEach(function (a) { out[a] = c.hasAttribute(a) ? c.getAttribute(a) : null; });
      return out;
    },
    rect: function (n) { var c = this.card(n); if (!c) { return null; } var r = c.getBoundingClientRect(); return { left: r.left, top: r.top, width: r.width, height: r.height, right: r.right }; },
    sections: function () { return split(slice(document.querySelectorAll('[data-inbox-section]')), 'data-inbox-section'); },
    toggleSection: function (bucket) { var g = group('data-inbox-section', bucket); if (!g) { return false; } headingOf(g).click(); return true; },
    lanes: function () { return split(slice(document.querySelectorAll('[data-lane]')), 'data-lane'); },
    toggleLane: function (key) { var g = group('data-lane', key); if (!g) { return false; } headingOf(g).click(); return true; },
    laneScrolls: function () {
      var el = document.querySelector('[data-lane]');
      while (el && el !== document.documentElement) {
        var ox = getComputedStyle(el).overflowX;
        if ((ox === 'auto' || ox === 'scroll') && el.scrollWidth > el.clientWidth + 1) { return true; }
        el = el.parentElement;
      }
      return false;
    },
    view: function (v) { var b = document.querySelector('[data-view="' + v + '"]'); if (!b || !shown(b)) { return false; } b.click(); return true; },
    viewOn: function () {
      var on = slice(document.querySelectorAll('[data-view]')).filter(function (b) { return b.classList.contains('is-on') || b.getAttribute('aria-pressed') === 'true' || b.getAttribute('aria-selected') === 'true' || b.getAttribute('aria-current') === 'true'; });
      return on.map(function (b) { return b.getAttribute('data-view'); });
    },
    act: function (a, which) { var l = acts(a, scopeOf(which)); if (!l.length) { return false; } l[0].click(); return true; },
    hasAct: function (a, which) { return acts(a, scopeOf(which)).length > 0; },
    actCount: function (a, which) { return acts(a, scopeOf(which)).length; },
    cardAct: function (n, a) { var c = this.card(n); if (!c) { return false; } var l = acts(a, c); if (!l.length) { return false; } l[0].click(); return true; },
    hasCardAct: function (n, a) { var c = this.card(n); return !!c && acts(a, c).length > 0; },
    openMenu: function (n) { var c = this.card(n); var s = c && c.querySelector('details.ui-menu summary'); if (!s) { return false; } s.click(); return true; },
    focusChipStyle: function (n) {
      var c = this.card(n);
      var chip = c && c.querySelector('[data-act="focus"]');
      if (!chip) { return null; }
      var cs = getComputedStyle(chip);
      return [cs.backgroundColor, cs.color, cs.borderTopColor].join('|');
    },
    focusChip: function () { var c = slice(document.querySelectorAll('[data-focus-chip]')).filter(shown)[0]; return c ? { text: norm(c.textContent), hasClear: !!c.querySelector('[data-act="focus-clear"]'), clearLabel: (c.querySelector('[data-act="focus-clear"]') || c).getAttribute('aria-label') } : null; },
    text: function (which) { var r = scopeOf(which) || document.body; return norm(r.innerText); },
    click: function (text, which) { var l = findText(text, scopeOf(which)); if (!l.length) { return false; } l[0].click(); return true; },
    clickRe: function (source, which) { var l = findRe(source, scopeOf(which)); if (!l.length) { return false; } l[0].click(); return true; },
    has: function (text, which) { return findText(text, scopeOf(which)).length > 0; },
    hasRe: function (source, which) { return findRe(source, scopeOf(which)).length > 0; },
    dialogOpen: function (which) { var d = scopeOf(which); return !!d && shown(d) && (!d.tagName || d.tagName !== 'DIALOG' || d.open); },
    setField: function (value, which) {
      var root = scopeOf(which) || document;
      var list = slice(root.querySelectorAll('textarea, input[type=text], input:not([type])')).filter(shown);
      if (!list.length) { return false; }
      var el = list[list.length - 1];
      el.focus();
      el.value = value;
      el.dispatchEvent(new Event('input', { bubbles: true }));
      el.dispatchEvent(new Event('change', { bubbles: true }));
      return true;
    },
    fill: function (selector, value) {
      var el = document.querySelector(selector);
      if (!el || !shown(el)) { return false; }
      var target = el.matches('textarea, input') ? el : el.querySelector('textarea, input');
      if (!target) { return false; }
      target.focus();
      target.value = value;
      target.dispatchEvent(new Event('input', { bubbles: true }));
      target.dispatchEvent(new Event('change', { bubbles: true }));
      return true;
    },
    hrefOf: function (a, which) { var l = acts(a, scopeOf(which)); return l.length ? l[0].getAttribute('href') : null; },
    fieldShown: function (which) {
      var root = scopeOf(which) || document;
      return slice(root.querySelectorAll('textarea, input[type=text], input:not([type])')).filter(shown).length;
    }
  };
}())
JS;

function ibb_install(array &$page): bool
{
    return cdp_evaluate($page, 'window.__ib = ' . IBB_JS . '; true') === true;
}

/** @return mixed the JS expression's value, evaluated with window.__ib available */
function ibb(array &$page, string $expression): mixed
{
    return cdp_evaluate($page, $expression);
}

function ibb_wait(array &$page, string $expression, float $timeout = 6.0): bool
{
    $deadline = microtime(true) + $timeout;

    do {
        if (cdp_evaluate($page, $expression) === true) {
            return true;
        }

        usleep(80000);
    } while (microtime(true) < $deadline);

    return cdp_evaluate($page, $expression) === true;
}

/** Loads $url with a clean localStorage unless $keep, installs the helper and waits for the first card. @param array<string, string> $storage */
function ibb_open(array &$page, string $base, string $path = '/', array $storage = [], bool $clear = true, int $waitCards = 1): bool
{
    if ($clear) {
        cdp_navigate($page, $base . '/robots-nothing');
        cdp_evaluate($page, 'localStorage.clear(); sessionStorage.clear(); true');
    }

    foreach ($storage as $key => $value) {
        cdp_evaluate($page, 'localStorage.setItem(' . json_encode($key) . ', ' . json_encode($value) . '); true');
    }

    if (!cdp_navigate($page, $base . $path)) {
        return false;
    }

    return ibb_install($page) && ($waitCards <= 0 || ibb_wait($page, "window.__ib.cards().length >= {$waitCards}"));
}

/** @return list<string> names of the cards in the given list that are shown, in page order */
function ibb_shown(array &$page): array
{
    $names = ibb($page, 'window.__ib.shownCards()');

    return is_array($names) ? array_values($names) : [];
}

/** The sections of the Inbox view in page order, each {key (the bucket), count, text, shown, cards, shownCards}; null when unreadable. @return array{groups: list<array<string, mixed>>, orphans: list<string>}|null */
function ibb_sections(array &$page): ?array
{
    $value = ibb($page, 'window.__ib.sections()');

    return is_array($value) && isset($value['groups']) ? $value : null;
}

/** The lanes of the Projects view in page order, each {key, count, needs, text, shown, cards, shownCards, left, top, width}. @return array{groups: list<array<string, mixed>>, orphans: list<string>} */
function ibb_lanes(array &$page): array
{
    $value = ibb($page, 'window.__ib.lanes()');

    return is_array($value) && isset($value['groups']) ? $value : ['groups' => [], 'orphans' => ['unreadable']];
}

/** @return list<string> the section keys (buckets) in page order */
function ibb_section_keys(array &$page): array
{
    return array_values(array_map(static fn (array $s): string => (string)$s['key'], ibb_sections($page)['groups'] ?? []));
}

/** @return list<string> the heading texts of the sections, in page order */
function ibb_section_texts(array &$page): array
{
    return array_values(array_map(static fn (array $s): string => (string)$s['text'], ibb_sections($page)['groups'] ?? []));
}

/** @return list<string> the cards of one section (by bucket), in page order, shown or not */
function ibb_section_cards(array &$page, string $bucket): array
{
    foreach (ibb_sections($page)['groups'] ?? [] as $section) {
        if ($section['key'] === $bucket) {
            return array_values($section['cards']);
        }
    }

    return [];
}

/** The section (by bucket) as read, or null. @return array<string, mixed>|null */
function ibb_section(array &$page, string $bucket): ?array
{
    foreach (ibb_sections($page)['groups'] ?? [] as $section) {
        if ($section['key'] === $bucket) {
            return $section;
        }
    }

    return null;
}

/** The visible text of the page or of the scope (a selector, or "sheet" for the top dialog; empty when absent), whitespace-collapsed. */
function ibb_text(array &$page, string $scope = ''): string
{
    return (string)cdp_evaluate($page, 'window.__ib.text(' . json_encode($scope) . ')');
}

function ibb_text_has(array &$page, string $needle, string $scope = ''): bool
{
    return str_contains(ibb_text($page, $scope), $needle);
}

/** Clicks a control by its exact visible text inside the scope (a selector or "sheet"), true when one was found. */
function ibb_click(array &$page, string $text, string $scope = ''): bool
{
    return cdp_evaluate($page, 'window.__ib.click(' . json_encode($text) . ', ' . json_encode($scope) . ')') === true;
}

function ibb_has(array &$page, string $text, string $scope = ''): bool
{
    return cdp_evaluate($page, 'window.__ib.has(' . json_encode($text) . ', ' . json_encode($scope) . ')') === true;
}

/** Clicks the first shown `[data-act=$act]` inside the scope. */
function ibb_act(array &$page, string $act, string $scope = ''): bool
{
    return cdp_evaluate($page, 'window.__ib.act(' . json_encode($act) . ', ' . json_encode($scope) . ')') === true;
}

function ibb_has_act(array &$page, string $act, string $scope = ''): bool
{
    return cdp_evaluate($page, 'window.__ib.hasAct(' . json_encode($act) . ', ' . json_encode($scope) . ')') === true;
}

/** Chooses a view (inbox, projects or list) by its [data-view] button and lets the page settle. */
function ibb_view(array &$page, string $view): bool
{
    $ok = cdp_evaluate($page, 'window.__ib.view(' . json_encode($view) . ')') === true;
    usleep(200000);

    return $ok;
}

/** The viewports every browser test file of this phase checks: a phone and a wide desktop. @return list<array{0:int,1:int,2:bool}> */
function ibb_viewports(): array
{
    return [[390, 844, true], [1440, 900, false]];
}

/** Sets the theme the dashboard reads before first paint (light or dark) in localStorage. */
function ibb_theme(string $theme): array
{
    return ['v2-theme' => $theme];
}

/** Starts Chrome and a page, or returns null when none is installed. @return array{0: array<string, mixed>, 1: array<string, mixed>}|null */
function ibb_chrome(): ?array
{
    $bin = cdp_find_chrome();

    if ($bin === null) {
        echo "  SKIP: no headless browser found - this test file has nothing else to check\n";

        return null;
    }

    $browser = cdp_launch($bin);
    $page = $browser !== null ? cdp_open_page($browser) : null;

    if ($page === null) {
        assert_true(false, 'Chrome opens a test page');

        return null;
    }

    return [$browser, $page];
}
