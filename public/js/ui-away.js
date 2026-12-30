/* Sessioneer away: the Away dialog, the banner and the digest sheet. Plain ES5 on purpose (see CLAUDE.md).
   The browser works out the return time from the choice and shows every time in its own zone; the host only ever
   sees unix seconds. Loaded before ui.js, which calls UiAway.attach() and UiAway.apply(). */
(function () {
  'use strict';

  /** @type {{toast: (message: string, isError?: boolean) => void, refresh: () => void}} */
  var cfg = { toast: function () {}, refresh: function () {} };
  var app = document.getElementById('ui-app');
  var csrf = app ? app.getAttribute('data-csrf') : '';
  var NOTE_MAX = 300;
  var GROUPS = [['needs_prompt', 'Blocked on a prompt'], ['needs_run', 'Waiting on you to run something'], ['needs_review', 'Waiting for your review'], ['needs_decide', 'Waiting on your decision or input'], ['done', 'Done'], ['running', 'Still running'], ['problems', 'Failed or ended'], ['waiting', 'Waiting on other work']];
  var lastBanner = null;
  // Bumped when Back or Start changes the away: a /fragment requested before that carries the old banner and
  // would bring it back when it arrives late.
  var generation = 0;

  function $(sel, root) { return (root || document).querySelector(sel); }
  function $all(sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); }
  function closest(el, sel) {
    while (el && el.nodeType === 1) {
      if (el.matches(sel)) { return el; }
      el = el.parentNode;
    }
    return null;
  }
  function make(tag, cls, text) {
    var e = document.createElement(tag);
    if (cls) { e.className = cls; }
    if (text !== undefined && text !== null) { e.textContent = text; }
    return e;
  }

  function post(params) {
    var body = new URLSearchParams();
    body.append('csrf_token', csrf);
    Object.keys(params).forEach(function (k) { body.append(k, params[k]); });
    return fetch('/action', {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: body.toString()
    }).then(function (r) {
      return r.json().catch(function () { return { ok: false, message: 'Unexpected response (' + r.status + ')' }; });
    }).catch(function () { return { ok: false, message: 'Network error' }; });
  }

  // ---- times, always in the browser's zone ----
  function pad(n) { return (n < 10 ? '0' : '') + n; }
  function clock(unix) {
    var d = new Date(unix * 1000);
    return pad(d.getHours()) + ':' + pad(d.getMinutes());
  }
  function span(seconds) {
    var m = Math.max(0, Math.floor(seconds / 60));
    if (m < 1) { return 'under 1 m'; }
    var d = Math.floor(m / 1440);
    var h = Math.floor((m % 1440) / 60);
    var mm = m % 60;
    if (d > 0) { return d + ' d' + (h > 0 ? ' ' + h + ' h' : ''); }
    if (h > 0) { return h + ' h' + (mm > 0 ? ' ' + mm + ' m' : ''); }
    return mm + ' m';
  }
  function nowUnix() { return Math.floor(Date.now() / 1000); }
  function numAttr(el, name) {
    var n = parseInt(el.getAttribute(name), 10);
    return isNaN(n) ? null : n;
  }

  // ---- banner and the Away button ----
  function bannerEl() { return document.getElementById('ui-away-banner'); }

  function fillBanner() {
    var banner = bannerEl();
    if (!banner) { return; }
    var since = numAttr(banner, 'data-since');
    var until = numAttr(banner, 'data-until');
    var note = banner.getAttribute('data-note') || '';
    var text = 'Away since ' + clock(since);
    if (until !== null) { text += ', back around ' + clock(until) + (until < nowUnix() ? ' (passed)' : ''); }
    if (note !== '') { text += ' · ' + note; }
    $('[data-away-text]', banner).textContent = text;
  }

  function syncButtons() {
    var away = !!bannerEl();
    $all('[data-act="away-open"]').forEach(function (b) { b.textContent = away ? 'Update away' : 'Away'; });
  }

  // The poll's fragment carries the banner markup (empty when not away); swapped only when it changed.
  function apply(html, requestedAt) {
    if (typeof requestedAt === 'number' && requestedAt !== generation) { return; }
    var slot = document.getElementById('ui-away-slot');
    if (!slot) { return; }
    var markup = String(html).trim();
    if (markup !== lastBanner) {
      lastBanner = markup;
      slot.innerHTML = markup;
    }
    fillBanner();
    syncButtons();
  }

  function clearBanner() {
    generation += 1;
    lastBanner = '';
    var slot = document.getElementById('ui-away-slot');
    if (slot) { slot.innerHTML = ''; }
    syncButtons();
  }

  // ---- Away dialog ----
  var awayDialog = null;

  function untilFor(choice) {
    var now = new Date();
    var at;
    switch (choice) {
      case '1h': return nowUnix() + 3600;
      case '2h': return nowUnix() + 7200;
      case '4h': return nowUnix() + 14400;
      case 'tonight':
        at = new Date(now.getFullYear(), now.getMonth(), now.getDate(), 20, 0, 0, 0);
        return Math.floor(at.getTime() / 1000);
      case 'tomorrow':
        at = new Date(now.getFullYear(), now.getMonth(), now.getDate() + 1, 9, 0, 0, 0);
        return Math.floor(at.getTime() / 1000);
      default: return null;
    }
  }

  function openAway() {
    awayDialog = awayDialog || document.getElementById('ui-away-dialog');
    if (!awayDialog) { return; }
    var banner = bannerEl();
    $('[data-away-note]', awayDialog).value = banner ? (banner.getAttribute('data-note') || '') : '';
    $all('input[name="ui-away-until"]', awayDialog).forEach(function (r) {
      r.checked = r.value === 'none';
      // 20:00 today is a past time from a minute before it, and the host refuses a past return time.
      if (r.value === 'tonight') { r.disabled = untilFor('tonight') <= nowUnix() + 60; }
    });
    var message = $('[data-away-message]', awayDialog);
    message.hidden = true;
    message.textContent = '';
    $('[data-act="away-start"]', awayDialog).disabled = false;
    if (!awayDialog.open) { awayDialog.showModal(); }
  }

  function startAway(button) {
    var picked = $('input[name="ui-away-until"]:checked', awayDialog);
    var until = untilFor(picked ? picked.value : 'none');
    var note = $('[data-away-note]', awayDialog).value.replace(/\s+/g, ' ').trim().slice(0, NOTE_MAX);
    var message = $('[data-away-message]', awayDialog);
    button.disabled = true;
    post({ action: 'away_set', until: until === null ? '' : String(until), note: note }).then(function (res) {
      button.disabled = false;
      if (res && res.ok) {
        message.hidden = true;
        awayDialog.close();
        generation += 1;
        cfg.toast('Away started');
        cfg.refresh();
        return;
      }
      message.textContent = (res && res.message) || 'Could not start away';
      message.hidden = false;
    });
  }

  // ---- digest sheet ----
  var digestDialog = null;
  var roundNames = [];

  // The same crc32 of the project key the server picks a card colour with.
  function colorOf(key) {
    var bytes = unescape(encodeURIComponent(String(key)));
    var crc = 0xFFFFFFFF;
    for (var i = 0; i < bytes.length; i++) {
      crc ^= bytes.charCodeAt(i);
      for (var k = 0; k < 8; k++) { crc = (crc >>> 1) ^ (0xEDB88320 & -(crc & 1)); }
    }
    return ((crc ^ 0xFFFFFFFF) >>> 0) % 8;
  }

  function headLines(d) {
    var lines = [];
    var a = d.away;
    var now = d.now || nowUnix();
    if (a && a.since) {
      var line;
      if (a.back_at) {
        line = 'Away ' + clock(a.since) + ' to ' + clock(a.back_at) + ' (' + span(a.back_at - a.since) + ').';
      } else {
        line = 'Away since ' + clock(a.since) + ' (' + span(now - a.since) + ' so far).';
      }
      if (a.note) { line += ' Note: ' + a.note + '.'; }
      if (!a.back_at && a.until) { line += ' Back around ' + clock(a.until) + '.'; }
      lines.push(line);
    } else if (d.since) {
      lines.push('Since ' + clock(d.since) + ' (' + span(now - d.since) + ').');
    }
    return lines;
  }

  function drawItem(it, d) {
    var now = d.now || nowUnix();
    var a = make('a', 'ui-digest-item');
    a.setAttribute('data-digest-item', '');
    a.href = it.url || '/';
    if (it.project && it.project.key) { a.setAttribute('data-color', String(colorOf(it.project.key))); }

    var head = make('div', 'ui-digest-head');
    head.appendChild(make('strong', 'ui-digest-title', it.headline || 'Session'));
    if (it.project && it.project.label) { head.appendChild(make('span', 'ui-chip ui-chip-project', it.project.label)); }
    if (it.ended) { head.appendChild(make('span', 'ui-chip ui-chip-warn', 'ended')); }
    a.appendChild(head);

    var line = it.state && it.state.value ? String(it.state.value) : (it.now ? String(it.now) : '');
    if (line) { a.appendChild(make('div', 'ui-small ui-digest-state', line)); }

    var facts = [];
    if (it.last_commit && it.last_commit.sha) { facts.push('Commit ' + String(it.last_commit.sha).slice(0, 7) + (it.last_commit.subject ? ' ' + it.last_commit.subject : '')); }
    if (it.last_test) { facts.push(it.last_test.ok ? 'Tests passed' : 'Tests failed' + (it.last_test.command ? ': ' + it.last_test.command : '')); }
    if (it.waiting_since) { facts.push('Waiting ' + span(now - it.waiting_since)); }
    if (it.blocks > 0) { facts.push('Blocks ' + it.blocks); }
    if (facts.length) { a.appendChild(make('div', 'ui-small ui-muted', facts.join(' · '))); }

    if (it.question) {
      a.appendChild(make('div', 'ui-small ui-digest-question', it.question));
      if (it.options && it.options.length) { a.appendChild(make('div', 'ui-small ui-muted', 'Options: ' + it.options.join(' / '))); }
    }
    return a;
  }

  function drawGroup(key, label, items, extra, d) {
    var total = items.length + extra;
    var g = make('section', 'ui-digest-group');
    g.setAttribute('data-digest-group', key);
    g.setAttribute('data-count', String(total));
    g.appendChild(make('h3', 'ui-section-title', label + ' (' + total + ')'));
    var list = make('div', 'ui-digest-items');
    items.forEach(function (it) { list.appendChild(drawItem(it, d)); });
    g.appendChild(list);
    if (extra > 0) { g.appendChild(make('p', 'ui-small ui-muted', extra + ' more not shown')); }
    return g;
  }

  function showDigest(d) {
    digestDialog = digestDialog || document.getElementById('ui-digest-dialog');
    if (!digestDialog) { return; }
    var head = $('[data-digest-head]', digestDialog);
    var body = $('[data-digest-body]', digestDialog);
    var round = $('[data-act="digest-round"]', digestDialog);
    head.textContent = '';
    body.textContent = '';
    var groups = d && d.groups ? d.groups : {};
    var truncated = d && d.truncated ? d.truncated : {};
    var any = false;
    roundNames = [];

    headLines(d || {}).forEach(function (line) { head.appendChild(make('p', 'ui-digest-line', line)); });

    GROUPS.forEach(function (g) {
      var items = Array.isArray(groups[g[0]]) ? groups[g[0]] : [];
      var extra = parseInt(truncated[g[0]], 10) || 0;
      if (!items.length && !extra) { return; }
      any = true;
      body.appendChild(drawGroup(g[0], g[1], items, extra, d));
      if (g[0] === 'needs_prompt') {
        items.forEach(function (it) { if (it.name) { roundNames.push(it.name); } });
      }
    });

    if (!any) { body.appendChild(make('p', 'ui-muted', 'Nothing changed.')); }
    if (d && d.idle_count > 0) { body.appendChild(make('p', 'ui-small ui-muted', 'Idle: ' + d.idle_count)); }
    round.hidden = roundNames.length === 0;
    round.textContent = 'Answer round (' + roundNames.length + ')';
    if (!digestDialog.open) { digestDialog.showModal(); }
  }

  function openDigest(button) {
    button.disabled = true;
    post({ action: 'digest' }).then(function (res) {
      button.disabled = false;
      if (res && res.ok && res.digest) { showDigest(res.digest); return; }
      cfg.toast((res && res.message) || 'Could not build the digest', true);
    });
  }

  function back(button) {
    button.disabled = true;
    post({ action: 'away_clear' }).then(function (res) {
      button.disabled = false;
      if (res && res.ok) {
        clearBanner();
        cfg.refresh();
        if (res.digest) { showDigest(res.digest); }
        return;
      }
      // Another tab or the CLI may have ended it already.
      if (res && res.message === 'Not away') { clearBanner(); }
      cfg.toast((res && res.message) || 'Could not end away', true);
    });
  }

  function answerRound() {
    if (!roundNames.length || !window.UiInbox || !window.UiInbox.openRound) { return; }
    var names = roundNames.slice();
    if (digestDialog.open) { digestDialog.close(); }
    window.UiInbox.openRound(names);
  }

  document.addEventListener('click', function (e) {
    var el = closest(e.target, '[data-act]');
    if (!el) { return; }
    switch (el.getAttribute('data-act')) {
      case 'away-open': openAway(); break;
      case 'away-start': startAway(el); break;
      case 'away-back': back(el); break;
      case 'digest-open': openDigest(el); break;
      case 'digest-round': answerRound(); break;
    }
  });

  window.UiAway = {
    attach: function (options) { Object.keys(options).forEach(function (k) { cfg[k] = options[k]; }); },
    apply: apply,
    generation: function () { return generation; }
  };

  var slot = document.getElementById('ui-away-slot');
  if (slot) {
    lastBanner = slot.innerHTML.trim();
    fillBanner();
    syncButtons();
  }
}());
