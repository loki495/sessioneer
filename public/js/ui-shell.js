/* Sessioneer: the wide layout (>= 1100px). The dashboard keeps its session list as a sidebar and shows
   the open session in one iframe of /session?embed=1; below 1100px nothing here acts. The same file runs on
   the session page: embedded it asks the shell to open links, standalone at a wide width it moves into the shell.
   The width is the same 1100px as the media query in ui.css. Plain ES5 (see CLAUDE.md). */
(function () {
  'use strict';

  var WIDE_QUERY = '(min-width: 1100px)';

  function wide() { return !!(window.matchMedia && window.matchMedia(WIDE_QUERY).matches); }

  /** @param {string} name */
  function queryParam(name) {
    var pairs = window.location.search.replace(/^\?/, '').split('&');
    for (var i = 0; i < pairs.length; i++) {
      var kv = pairs[i].split('=');
      if (decodeURIComponent(kv[0]) === name) { return decodeURIComponent((kv[1] || '').replace(/\+/g, ' ')); }
    }
    return '';
  }

  /** The session a plain link to /session?session=NAME points at, or null for any other link. */
  function sessionOfLink(a) {
    if (!a || !a.getAttribute || a.target === '_blank' || a.hasAttribute('download')) { return null; }
    var href = a.getAttribute('href') || '';
    var m = /^\/session\?(.*)$/.exec(href);
    if (!m) { return null; }
    var name = '';
    var jump = '';
    m[1].split('&').forEach(function (pair) {
      var kv = pair.split('=');
      if (kv[0] === 'session') { name = decodeURIComponent(kv[1] || ''); }
      if (kv[0] === 'jump_line') { jump = decodeURIComponent(kv[1] || ''); }
    });
    return name === '' ? null : { name: name, jump: jump };
  }

  function plainClick(e) { return e.button === 0 && !e.metaKey && !e.ctrlKey && !e.shiftKey && !e.altKey; }

  function shellUrl(name, jump) {
    return '/?session=' + encodeURIComponent(name) + (jump ? '&jump_line=' + encodeURIComponent(jump) : '');
  }

  // ---- the session page ----
  if (document.getElementById('sess')) {
    var boot = window.UiSession || {};
    if (document.body.classList.contains('ui-embed')) {
      document.addEventListener('click', function (e) {
        var a = e.target && e.target.closest ? e.target.closest('a') : null;
        var target = a && plainClick(e) ? sessionOfLink(a) : null;
        if (!target || !window.parent || window.parent === window) { return; }
        e.preventDefault();
        window.parent.postMessage({ sessioneer: 'open', session: target.name, jump_line: target.jump }, window.location.origin);
      });
    } else if (window.top === window && wide() && !boot.archived && boot.session) {
      window.location.replace(shellUrl(boot.session, boot.jumpLine ? String(boot.jumpLine) : ''));
    }
    return;
  }

  // ---- the dashboard ----
  var frame = document.getElementById('ui-detail-frame');
  var empty = document.getElementById('ui-detail-empty');
  if (!frame || !empty) { return; }

  var current = '';
  var markStyle = document.createElement('style');
  document.head.appendChild(markStyle);

  // The name comes from the address bar, so every character outside [A-Za-z0-9_-] is hex-escaped (newlines included).
  function cssEscape(value) {
    if (window.CSS && window.CSS.escape) { return window.CSS.escape(value); }
    return value.replace(/[^A-Za-z0-9_-]/g, function (c) { return '\\' + c.charCodeAt(0).toString(16) + ' '; });
  }

  // A rule rather than a class: the list re-renders on every poll and would drop a class.
  function mark(name) {
    markStyle.textContent = name === '' ? '' : '.ui-card[data-session="' + cssEscape(name) + '"] { box-shadow: inset 4px 0 0 var(--accent); }';
  }

  function show(name, jump) {
    current = name;
    empty.hidden = name !== '';
    frame.hidden = name === '';
    mark(name);
    if (name === '') { frame.removeAttribute('src'); document.title = 'Sessioneer'; return; }
    frame.setAttribute('src', '/session?session=' + encodeURIComponent(name) + '&embed=1' + (jump ? '&jump_line=' + encodeURIComponent(jump) : ''));
  }

  /** Opens a session in the pane and puts it in the address bar so reload, back and shared links land on it. */
  function open(name, jump) {
    if (name === current && !jump) { return; }
    show(name, jump);
    window.history.pushState({ session: name }, '', shellUrl(name, jump));
  }

  function close() {
    if (current === '') { return; }
    show('');
    window.history.pushState({ session: '' }, '', '/');
  }

  document.addEventListener('click', function (e) {
    if (!wide() || !plainClick(e)) { return; }
    var a = e.target && e.target.closest ? e.target.closest('a') : null;
    var target = sessionOfLink(a);
    if (!target) { return; }
    e.preventDefault();
    open(target.name, target.jump);
  });

  window.addEventListener('message', function (e) {
    if (e.origin !== window.location.origin || e.source !== frame.contentWindow || !e.data || !wide()) { return; }
    if (e.data.sessioneer === 'open' && typeof e.data.session === 'string') { open(e.data.session, typeof e.data.jump_line === 'string' ? e.data.jump_line : ''); }
    if (e.data.sessioneer === 'close') { close(); }
  });

  window.addEventListener('popstate', function () {
    if (!wide()) { return; }
    var name = queryParam('session');
    if (name !== current) { show(name, queryParam('jump_line')); }
  });

  frame.addEventListener('load', function () {
    try {
      if (current !== '' && frame.contentDocument && frame.contentDocument.title) { document.title = frame.contentDocument.title; }
    } catch (err) { /* a cross-origin frame has no readable title */ }
  });

  // The address names a session: select it when wide, and at a narrow width go to the full session page.
  function syncFromAddress() {
    var name = queryParam('session');
    if (name === '') { return; }
    if (wide()) { show(name, queryParam('jump_line')); }
  }
  if (queryParam('session') !== '' && !wide()) {
    window.location.replace('/session?session=' + encodeURIComponent(queryParam('session')) + (queryParam('jump_line') ? '&jump_line=' + encodeURIComponent(queryParam('jump_line')) : ''));
    return;
  }
  syncFromAddress();

  // Widening the window past 1100px with a session in the address starts the pane then.
  if (window.matchMedia) {
    var mq = window.matchMedia(WIDE_QUERY);
    var onChange = function () { if (mq.matches && current === '') { syncFromAddress(); } };
    if (mq.addEventListener) { mq.addEventListener('change', onChange); } else if (mq.addListener) { mq.addListener(onChange); }
  }
})();
