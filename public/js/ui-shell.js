/* Sessioneer: the wide layout (>= 1100px). The dashboard keeps its session list as a sidebar and shows
   the open session or archived transcript in one iframe (embed=1), with the Search, Archived and Status
   panels laid over that pane; below 1100px nothing here acts. The same file runs on the session page:
   embedded it asks the shell to open links, standalone at a wide width it moves into the shell.
   The width is the same 1100px as the media query in ui.css and in ui.js. Plain ES5 (see CLAUDE.md). */
(function () {
  'use strict';

  var WIDE_QUERY = '(min-width: 1100px)';
  // The address parameter, page path and page parameter of the two things the pane can show.
  var KINDS = {
    session: { path: '/session', param: 'session' },
    archived: { path: '/archived-session', param: 'agent_session_id' }
  };

  function wide() { return !!(window.matchMedia && window.matchMedia(WIDE_QUERY).matches); }

  /** @param {string} search @param {string} name */
  function queryParam(search, name) {
    var pairs = search.replace(/^\?/, '').split('&');
    for (var i = 0; i < pairs.length; i++) {
      var kv = pairs[i].split('=');
      if (decodeURIComponent(kv[0]) === name) { return decodeURIComponent((kv[1] || '').replace(/\+/g, ' ')); }
    }
    return '';
  }

  /** @param {string} kind @param {string} id @param {string} jump */
  function targetFor(kind, id, jump) { return id === '' ? null : { kind: kind, id: id, jump: jump }; }

  /** What a plain link to a session or archived-session page points at, or null for any other link. */
  function targetOfLink(a) {
    if (!a || !a.getAttribute || a.target === '_blank' || a.hasAttribute('download')) { return null; }
    var m = /^(\/session|\/archived-session)(\?.*)$/.exec(a.getAttribute('href') || '');
    if (!m) { return null; }
    var kind = m[1] === KINDS.session.path ? 'session' : 'archived';
    return targetFor(kind, queryParam(m[2], KINDS[kind].param), queryParam(m[2], 'jump_line'));
  }

  function plainClick(e) { return e.button === 0 && !e.metaKey && !e.ctrlKey && !e.shiftKey && !e.altKey; }

  /** A bare "n" typed outside a field, with no dialog or viewer open. */
  function nextKey(e) {
    if (e.key !== 'n' || e.defaultPrevented || e.isComposing || e.ctrlKey || e.metaKey || e.altKey || e.shiftKey) { return false; }
    var t = e.target;
    if (t && (t.isContentEditable || (t.closest && t.closest('input, textarea, select')))) { return false; }
    return !document.querySelector('dialog[open], .sess-viewer:not([hidden]), .sess-fullscreen:not([hidden])');
  }

  function jumpQuery(jump) { return jump ? '&jump_line=' + encodeURIComponent(jump) : ''; }

  function pageUrl(target) {
    var kind = KINDS[target.kind];
    return kind.path + '?' + kind.param + '=' + encodeURIComponent(target.id) + jumpQuery(target.jump);
  }

  function shellUrl(target) {
    return target ? '/?' + target.kind + '=' + encodeURIComponent(target.id) + jumpQuery(target.jump) : '/';
  }

  // ---- the session and archived-session pages ----
  if (document.getElementById('sess')) {
    var boot = window.UiSession || {};
    var framed = window.parent !== window;
    var own = targetFor(boot.archived ? 'archived' : 'session', boot.session || '', boot.jumpLine ? String(boot.jumpLine) : '');
    var tell = function (message) { window.parent.postMessage(message, window.location.origin); };
    var openMessage = function (target, replace) {
      var message = { sessioneer: 'open', jump_line: target.jump, replace: replace };
      message[target.kind] = target.id;
      return message;
    };
    if (framed && document.body.classList.contains('ui-embed')) {
      document.addEventListener('click', function (e) {
        var a = e.target && e.target.closest ? e.target.closest('a') : null;
        var target = a && plainClick(e) ? targetOfLink(a) : null;
        if (!target) { return; }
        e.preventDefault();
        tell(openMessage(target, false));
      });
      document.addEventListener('keydown', function (e) {
        if (!nextKey(e)) { return; }
        e.preventDefault();
        tell({ sessioneer: 'next' });
      });
    } else if (framed) {
      // The pane followed a redirect (resume, rotate, archive) to a page without embed=1: the shell reloads it.
      if (own) { tell(openMessage(own, true)); }
    } else if (!document.body.classList.contains('ui-embed') && wide() && own) {
      window.location.replace(shellUrl(own));
    }
    return;
  }

  // ---- the dashboard ----
  var frame = document.getElementById('ui-detail-frame');
  var empty = document.getElementById('ui-detail-empty');
  if (!frame || !empty || window.parent !== window) { return; }

  /** @type {{kind: string, id: string, jump: string} | null} */
  var current = null;
  var markStyle = document.createElement('style');
  document.head.appendChild(markStyle);

  // The name comes from the address bar, so every character outside [A-Za-z0-9_-] is hex-escaped (newlines included).
  function cssEscape(value) {
    if (window.CSS && window.CSS.escape) { return window.CSS.escape(value); }
    return value.replace(/[^A-Za-z0-9_-]/g, function (c) { return '\\' + c.charCodeAt(0).toString(16) + ' '; });
  }

  // A rule rather than a class: the list re-renders on every poll and would drop a class.
  function mark(target) {
    markStyle.textContent = target && target.kind === 'session'
      ? '.ui-card[data-session="' + cssEscape(target.id) + '"] { box-shadow: inset 4px 0 0 var(--accent); }' : '';
  }

  function same(a, b) { return a === b || (!!a && !!b && a.kind === b.kind && a.id === b.id); }

  function showTab(name) { if (window.UiDash) { window.UiDash.showTab(name); } }

  /** Puts `target` in the pane; with nothing to show the Status panel is the home view. */
  function show(target) {
    current = target;
    empty.hidden = !!target;
    frame.hidden = !target;
    mark(target);
    showTab(target ? 'sessions' : 'status');
    if (!target) { frame.removeAttribute('src'); document.title = 'Sessioneer'; return; }
    frame.setAttribute('src', pageUrl({ kind: target.kind, id: target.id, jump: '' }) + '&embed=1' + jumpQuery(target.jump));
  }

  /** Opens a target and puts it in the address bar so reload, back and shared links land on it. */
  function open(target, replace) {
    if (!replace && same(target, current) && !target.jump) { showTab('sessions'); return; }
    show(target);
    window.history[replace ? 'replaceState' : 'pushState']({}, '', shellUrl(target));
  }

  function close() {
    if (!current) { return; }
    show(null);
    window.history.pushState({}, '', '/');
  }

  /** The first session needing input after the selected card, wrapping to the top of the list. */
  function openNext() {
    var cards = Array.prototype.slice.call(document.querySelectorAll('#ui-panel-sessions .ui-card[data-session]'));
    var selected = current && current.kind === 'session' ? current.id : '';
    var at = -1;
    cards.forEach(function (c, i) { if (c.getAttribute('data-session') === selected) { at = i; } });
    var next = cards.slice(at + 1).concat(cards.slice(0, at + 1)).filter(function (c) {
      return !c.hidden && c.getAttribute('data-status') === 'blocked';
    })[0];
    if (next) { open(targetFor('session', next.getAttribute('data-session'), ''), false); }
  }

  document.addEventListener('click', function (e) {
    if (!wide() || !plainClick(e)) { return; }
    var a = e.target && e.target.closest ? e.target.closest('a') : null;
    var target = targetOfLink(a);
    if (!target) { return; }
    e.preventDefault();
    open(target, false);
  });

  document.addEventListener('keydown', function (e) {
    if (!wide() || !nextKey(e)) { return; }
    e.preventDefault();
    openNext();
  });

  window.addEventListener('message', function (e) {
    if (e.origin !== window.location.origin || e.source !== frame.contentWindow || !e.data || !wide()) { return; }
    var data = e.data;
    if (data.sessioneer === 'open') {
      var kind = typeof data.archived === 'string' ? 'archived' : 'session';
      var target = typeof data[kind] === 'string' ? targetFor(kind, data[kind], typeof data.jump_line === 'string' ? data.jump_line : '') : null;
      if (target) { open(target, data.replace === true); }
    }
    if (data.sessioneer === 'next') { openNext(); }
    if (data.sessioneer === 'close') {
      close();
      // "Take over in new session" leaves its form values behind before sending the pane to the dashboard.
      if (window.UiDash) { window.UiDash.openPrefill(); }
    }
  });

  function targetFromAddress() {
    var search = window.location.search;
    var jump = queryParam(search, 'jump_line');
    return targetFor('session', queryParam(search, 'session'), jump) || targetFor('archived', queryParam(search, 'archived'), jump);
  }

  window.addEventListener('popstate', function () {
    if (!wide()) { return; }
    var target = targetFromAddress();
    if (!same(target, current)) { show(target); }
  });

  frame.addEventListener('load', function () {
    try {
      if (current && frame.contentDocument && frame.contentDocument.title) { document.title = frame.contentDocument.title; }
    } catch (err) { /* a cross-origin frame has no readable title */ }
  });

  // The address names a target: show it when wide, and at a narrow width go to its full page.
  var first = targetFromAddress();
  if (first && !wide()) {
    window.location.replace(pageUrl(first));
    return;
  }
  if (wide()) { show(first); }

  // Widening the window past 1100px with a target in the address starts the pane then.
  if (window.matchMedia) {
    var mq = window.matchMedia(WIDE_QUERY);
    var onChange = function () { if (mq.matches && !current && targetFromAddress()) { show(targetFromAddress()); } };
    if (mq.addEventListener) { mq.addEventListener('change', onChange); } else if (mq.addListener) { mq.addListener(onChange); }
  }
})();

/* Sidebar width: drag (or arrow-key) the #ui-resizer handle between the sidebar and the pane. The width lives in
   the --ui-side-w custom property that ui.css reads for every offset, and is remembered in localStorage. The
   handle is display:none below 1100px, so a narrow window never acts on it or on a stored width. */
(function () {
  'use strict';

  var handle = document.getElementById('ui-resizer');
  if (!handle) { return; }

  var KEY = 'sessioneer.sidebarWidth';
  var DEFAULT = 380, MIN = 280, MAX = 640, STEP = 20;
  var root = document.documentElement;

  /** Clamp to MIN..MAX and keep at least 400px for the pane. */
  function clamp(w) {
    var max = Math.max(MIN, Math.min(MAX, window.innerWidth - 400));
    return Math.round(Math.max(MIN, Math.min(max, w)));
  }

  function apply(w) {
    root.style.setProperty('--ui-side-w', w + 'px');
    handle.setAttribute('aria-valuenow', String(w));
  }

  function save(w) {
    try { window.localStorage.setItem(KEY, String(w)); } catch (err) { /* private mode: the width just isn't kept */ }
  }

  function width() { return Math.round(document.getElementById('ui-app').getBoundingClientRect().width) || DEFAULT; }

  var stored = 0;
  try { stored = parseInt(window.localStorage.getItem(KEY) || '', 10) || 0; } catch (err) { stored = 0; }
  handle.setAttribute('aria-valuemin', String(MIN));
  handle.setAttribute('aria-valuemax', String(MAX));
  apply(stored > 0 ? clamp(stored) : DEFAULT);

  window.addEventListener('resize', function () {
    if (stored > 0) { apply(clamp(stored)); }
  });

  handle.addEventListener('pointerdown', function (e) {
    if (e.button !== 0) { return; }
    e.preventDefault();
    if (handle.setPointerCapture) { handle.setPointerCapture(e.pointerId); }
    handle.classList.add('is-dragging');
    document.body.classList.add('is-resizing');
  });

  handle.addEventListener('pointermove', function (e) {
    if (!handle.classList.contains('is-dragging')) { return; }
    apply(clamp(e.clientX));
  });

  function finish() {
    if (!handle.classList.contains('is-dragging')) { return; }
    handle.classList.remove('is-dragging');
    document.body.classList.remove('is-resizing');
    stored = width();
    save(stored);
  }
  handle.addEventListener('pointerup', finish);
  handle.addEventListener('pointercancel', finish);

  handle.addEventListener('keydown', function (e) {
    var delta = e.key === 'ArrowLeft' ? -STEP : (e.key === 'ArrowRight' ? STEP : 0);
    if (delta === 0) { return; }
    e.preventDefault();
    stored = clamp(width() + delta);
    apply(stored);
    save(stored);
  });

  handle.addEventListener('dblclick', function () {
    stored = 0;
    apply(DEFAULT);
    try { window.localStorage.removeItem(KEY); } catch (err) { /* nothing kept */ }
  });
})();
