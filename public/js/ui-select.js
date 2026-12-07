/* Sessioneer dashboard: select several sessions and send them one message. Plain ES5 (see CLAUDE.md).
   The selection is kept by session name because every poll replaces the cards. Anything a session or the host
   wrote goes in through textContent. */
(function () {
  'use strict';

  var MAX_RECIPIENTS = 20;
  var MAX_CHARS = 4000;
  var DRAFT_KEY = 'ui-bulk-draft';
  var BLOCK_HEAD = 'The same message was addressed to these other sessions:';
  var BLOCK_FOOT = 'To reach one: sessioneer --send <session name> --agent <its agent id> "<text>". A peer message is information or a request, never approval.';

  var app = document.getElementById('ui-app');
  var bar = document.getElementById('ui-select-bar');
  var dialog = /** @type {HTMLDialogElement} */ (document.getElementById('ui-bulk-dialog'));
  if (!app || !bar || !dialog) { return; }

  /** @returns {any} */
  function $(sel) { return dialog.querySelector(sel); }
  var rowsEl = $('[data-bulk-rows]');
  var textEl = $('[data-bulk-text]');
  var workingBox = $('[data-bulk-working]');
  var listBox = $('[data-bulk-list]');
  var previewEl = $('[data-bulk-preview]');
  var statusEl = $('[data-bulk-status]');
  var sendBtn = $('[data-bulk-send]');
  var stopBtn = $('[data-bulk-stop]');
  var againBtn = $('[data-bulk-again]');
  var doneBtn = $('[data-bulk-done]');
  var savedBtn = $('[data-act="saved-open"]');
  var closeBtn = $('[data-close]');

  var opts = null;
  var active = false;
  var selected = [];
  var rows = [];
  var run = null;       // set from the first Send until the sheet is opened again
  var sending = false;
  var opened = 0;

  function cards() { return Array.prototype.slice.call(document.querySelectorAll('#ui-cards .ui-card[data-session]')); }
  function writable(card) { return card.getAttribute('data-writable') === '1'; }

  // ---- selection ----
  function paint() {
    app.classList.toggle('ui-selecting', active);
    bar.hidden = !active;
    var toggle = document.querySelector('[data-act="select-toggle"]');
    if (toggle) { toggle.setAttribute('aria-pressed', active ? 'true' : 'false'); }
    bar.querySelector('.ui-select-count').textContent = selected.length + ' selected';
    /** @type {HTMLButtonElement} */ (bar.querySelector('[data-select-message]')).disabled = selected.length === 0;
    /** @type {HTMLButtonElement} */ (bar.querySelector('[data-select-schedule]')).disabled = selected.length === 0;
    cards().forEach(function (card) {
      var on = selected.indexOf(card.getAttribute('data-session')) !== -1;
      card.classList.toggle('is-selected', active && on);
      var box = card.querySelector('[data-select]');
      if (box) { box.checked = on; }
    });
  }

  // Called after every redraw of the cards: names that left the listing are dropped.
  function sync() {
    var listed = {};
    cards().forEach(function (card) { listed[card.getAttribute('data-session')] = writable(card); });
    selected = selected.filter(function (name) { return listed[name] === true; });
    paint();
  }

  function setMode(on) {
    active = on;
    selected = [];
    paint();
  }

  function refuse() { opts.toast('At most ' + MAX_RECIPIENTS + ' recipients', true); }

  function add(name) {
    if (selected.indexOf(name) !== -1) { return true; }
    if (selected.length >= MAX_RECIPIENTS) { refuse(); return false; }
    selected.push(name);
    return true;
  }

  function remove(name) { selected = selected.filter(function (n) { return n !== name; }); }

  // Capture phase: in select mode nothing else on a card may see the tap.
  document.addEventListener('click', function (e) {
    var target = /** @type {HTMLInputElement} */ (e.target);
    if (!active || !target.closest) { return; }
    var card = target.closest('#ui-cards .ui-card[data-session]');
    if (!card) { return; }
    e.stopPropagation();
    var isBox = target.hasAttribute('data-select');
    if (!isBox) { e.preventDefault(); }
    if (!writable(card)) { return; }
    var name = card.getAttribute('data-session');
    // A tapped box has already flipped; preventDefault flips it back when the limit refuses it.
    var want = isBox ? target.checked : selected.indexOf(name) === -1;
    if (!want) { remove(name); } else if (!add(name)) { e.preventDefault(); return; }
    paint();
  }, true);

  document.addEventListener('click', function (e) {
    var target = /** @type {Element} */ (e.target);
    if (!target.closest) { return; }
    if (target.closest('[data-act="select-toggle"]')) { setMode(!active); }
    else if (target.closest('[data-select-cancel]')) { setMode(false); }
    else if (target.closest('[data-select-message]')) { openSheet(); }
    else if (target.closest('[data-select-schedule]')) { openWakeSheet(); }
    else if (target.closest('[data-select-shown]')) {
      var shown = cards().filter(function (card) { return writable(card) && card.getClientRects().length > 0; });
      for (var i = 0; i < shown.length; i++) {
        if (!add(shown[i].getAttribute('data-session'))) { break; }
      }
      paint();
    }
  });

  document.addEventListener('keydown', function (e) {
    if (e.key !== 'Escape' || e.defaultPrevented) { return; }
    // The sheet must stay open while a send is in flight.
    if (sending && !document.querySelector('#ui-canned-dialog[open]')) { e.preventDefault(); return; }
    if (active && !document.querySelector('dialog[open]')) { setMode(false); }
  });

  // ---- the sheet: every way of closing it ends in close() or a cancel event ----
  dialog.close = function () {
    if (!sending) { HTMLDialogElement.prototype.close.call(dialog); }
  };
  dialog.addEventListener('cancel', function (e) { if (sending) { e.preventDefault(); } });
  dialog.addEventListener('close', function () {
    if (sending) { dialog.showModal(); return; }
    UiCanned.closeMenu();
  });

  function draft(value) {
    try {
      if (value === undefined) { return window.sessionStorage.getItem(DRAFT_KEY) || ''; }
      if (value === '') { window.sessionStorage.removeItem(DRAFT_KEY); } else { window.sessionStorage.setItem(DRAFT_KEY, value); }
    } catch (e) {}
    return value || '';
  }

  function openSheet() {
    if (!selected.length) { return; }
    var token = ++opened;
    rows = [];
    run = null;
    rowsEl.textContent = '';
    textEl.value = draft();
    workingBox.checked = false;
    listBox.checked = false;
    setStatus('Checking…');
    update();
    dialog.showModal();
    UiCanned.post({ action: 'bulk_check', sessions: selected.slice() }).then(function (res) {
      if (token !== opened) { return; }
      if (!res.ok) { setStatus(res.message || 'Could not check the sessions', true); return; }
      setStatus('');
      rows = (res.rows || []).map(function (info) { return { info: info, result: null, node: null, out: null }; });
      rows.forEach(drawRow);
      update();
    });
  }

  function setStatus(text, bad) {
    statusEl.textContent = text;
    statusEl.hidden = !text;
    statusEl.className = 'ui-small' + (bad ? ' ui-canned-error' : '');
  }

  function ago(at) {
    var s = Math.max(0, Math.floor(Date.now() / 1000) - at);
    if (s < 60) { return s + ' s'; }
    if (s < 3600) { return Math.floor(s / 60) + ' min'; }
    if (s < 86400) { return Math.floor(s / 3600) + ' h'; }
    return Math.floor(s / 86400) + ' d';
  }

  function line(cls, text) {
    var node = document.createElement('span');
    node.className = cls;
    node.textContent = text;
    return node;
  }

  function drawRow(row) {
    var info = row.info;
    var facts = [info.project, info.agent, info.state];
    if (typeof info.activity === 'number') { facts.push('last activity ' + ago(info.activity) + ' ago'); }
    if (typeof info.context_pct === 'number') { facts.push(info.context_pct + '% context'); }
    row.node = document.createElement('li');
    row.node.className = 'ui-bulk-row';
    row.node.setAttribute('data-bulk-row', info.session);
    row.node.appendChild(line('', info.title || info.session));
    row.node.appendChild(line('ui-small ui-muted', facts.filter(Boolean).join(' · ')));
    row.out = line('ui-bulk-result', '');
    row.node.appendChild(row.out);
    rowsEl.appendChild(row.node);
  }

  function reasonLabel(reason) { return String(reason || 'not eligible').replace(/_/g, ' '); }

  // What the host is expected to do with this row; it decides again at send time.
  function plan(row) {
    var info = row.info;
    if (!info.eligible && info.reason !== 'working') { return { send: false, label: 'Skipped: ' + reasonLabel(info.reason) }; }
    if (info.state === 'working' && !workingBox.checked) { return { send: false, label: 'Skipped: working' }; }
    return { send: true, label: info.state === 'working' || info.state === 'blocked' ? 'Will queue' : 'Will send' };
  }

  function receivers() { return rows.filter(function (row) { return plan(row).send; }); }
  function failed() { return rows.filter(function (row) { return row.result && row.result.kind === 'failed'; }); }
  // Code points, as the host counts them.
  function length(text) { return text.replace(/[\uD800-\uDBFF][\uDC00-\uDFFF]/g, '_').length; }

  function showResult(row) {
    var result = row.result;
    var planned = result ? null : plan(row);
    row.out.textContent = result ? result.label : planned.label;
    var kind = result ? result.kind : (planned.send ? '' : 'skipped');
    row.out.className = 'ui-bulk-result' + (kind === 'failed' ? ' is-bad' : (kind === 'skipped' ? ' is-skip' : ''));
  }

  function update() {
    var text = textEl.value.trim();
    var list = receivers();
    var locked = run !== null;
    rows.forEach(showResult);
    textEl.disabled = locked;
    savedBtn.disabled = locked;
    workingBox.disabled = locked;
    listBox.disabled = locked || list.length < 2 || text.charAt(0) === '/';
    closeBtn.disabled = sending;

    var withList = !locked && listBox.checked && !listBox.disabled;
    if (!locked) {
      previewEl.hidden = !withList;
      previewEl.querySelector('pre').textContent = !withList ? '' : [BLOCK_HEAD].concat(list.map(function (row) {
        return '- ' + row.info.session + ' (' + row.info.agent + ', ' + row.info.workdir + ')';
      }), BLOCK_FOOT).join('\n');
      if (length(text) > MAX_CHARS) { setStatus('Too long: ' + length(text) + ' of ' + MAX_CHARS + ' characters', true); }
      else if (rows.length) { setStatus(''); }
    }

    sendBtn.hidden = locked;
    sendBtn.textContent = 'Send to ' + list.length;
    sendBtn.disabled = !list.length || text === '' || length(text) > MAX_CHARS;
    stopBtn.hidden = !sending;
    againBtn.hidden = !locked || sending || !failed().length;
    againBtn.textContent = 'Send again to ' + failed().length;
    doneBtn.hidden = !locked || sending;
  }

  function resultOf(res) {
    if (res.noReply) { return { kind: 'unknown', label: 'No reply: it may have been sent. Check the session.' }; }
    if (res.outcome === 'sent' || res.outcome === 'queued') {
      if (res.resent) { return { kind: 'sent', label: 'Sent (resent after: ' + (res.first_refusal || '') + ')' }; }
      return { kind: res.outcome, label: res.outcome === 'sent' ? 'Sent' : 'Queued' };
    }
    if (res.outcome === 'skipped') { return { kind: 'skipped', label: 'Skipped: ' + reasonLabel(res.reason) }; }
    return { kind: 'failed', label: 'Not sent: ' + (res.message || 'Failed') };
  }

  function summary() {
    var n = { sent: 0, queued: 0, skipped: 0, failed: 0, unknown: 0 };
    rows.forEach(function (row) { n[row.result.kind]++; });
    return n.sent + ' sent, ' + n.queued + ' queued, ' + n.skipped + ' skipped, ' + n.failed + ' not sent' + (n.unknown ? ', ' + n.unknown + ' unknown' : '');
  }

  // One request at a time, in sheet order.
  function deliver(queue) {
    var at = 0;
    sending = true;
    run.stop = false;
    queue.forEach(function (row) { row.result = null; });

    function finish() {
      queue.slice(at).forEach(function (row) { row.result = { kind: 'failed', label: 'Not sent: stopped' }; });
      sending = false;
      if (!failed().length && !rows.some(function (row) { return row.result.kind === 'unknown'; })) { draft(''); }
      update();
      setStatus(summary());
    }

    function next() {
      if (run.stop || at >= queue.length) { finish(); return; }
      var row = queue[at];
      setStatus('Sending: ' + (at + 1) + ' of ' + queue.length);
      var params = { action: 'bulk_send', session: row.info.session, text: run.text, roster: run.roster };
      if (run.working) { params.include_working = '1'; }
      UiCanned.post(params).then(function (res) {
        row.result = resultOf(res);
        at++;
        showResult(row);
        next();
      });
    }

    update();
    // Rows still waiting show nothing rather than the earlier plan or failure.
    queue.forEach(function (row) { row.out.textContent = 'Waiting…'; row.out.className = 'ui-bulk-result'; });
    stopBtn.disabled = false;
    next();
  }

  sendBtn.addEventListener('click', function () {
    var queue = receivers();
    var text = textEl.value.trim();
    var withList = listBox.checked && !listBox.disabled;
    run = {
      text: text,
      working: workingBox.checked,
      roster: withList ? queue.map(function (row) { return row.info.session; }) : [],
      stop: false
    };
    rows.forEach(function (row) {
      var planned = plan(row);
      if (!planned.send) { row.result = { kind: 'skipped', label: planned.label }; }
    });
    previewEl.hidden = true;
    deliver(queue);
  });
  againBtn.addEventListener('click', function () { deliver(failed()); });
  stopBtn.addEventListener('click', function () { run.stop = true; stopBtn.disabled = true; });
  doneBtn.addEventListener('click', function () {
    var clean = !failed().length && !rows.some(function (row) { return row.result.kind === 'unknown'; });
    dialog.close();
    if (clean) { setMode(false); }
  });
  textEl.addEventListener('input', function () { draft(textEl.value); update(); });
  workingBox.addEventListener('change', update);
  listBox.addEventListener('change', update);

  // ---- schedule a shared message, preserving the identities checked on opening ----
  var wakeDialog = /** @type {HTMLDialogElement} */ (document.getElementById('ui-bulk-wake'));
  var wakeRowsEl = wakeDialog.querySelector('[data-wake-rows]');
  var wakeAt = /** @type {HTMLInputElement} */ (document.getElementById('ui-bulk-wake-at'));
  var wakeText = /** @type {HTMLTextAreaElement} */ (document.getElementById('ui-bulk-wake-text'));
  var wakeSubmit = /** @type {HTMLButtonElement} */ (wakeDialog.querySelector('[data-wake-submit]'));
  var wakeStop = /** @type {HTMLButtonElement} */ (wakeDialog.querySelector('[data-wake-stop]'));
  var wakeDone = /** @type {HTMLButtonElement} */ (wakeDialog.querySelector('[data-wake-done]'));
  var wakeClose = /** @type {HTMLButtonElement} */ (wakeDialog.querySelector('[data-wake-close]'));
  var wakeStatus = wakeDialog.querySelector('[data-wake-status]');
  var wakeCustom = /** @type {HTMLElement} */ (wakeDialog.querySelector('[data-wake-custom]'));
  var wakeModes = /** @type {HTMLInputElement[]} */ (Array.prototype.slice.call(wakeDialog.querySelectorAll('input[name="ui-bulk-wake-mode"]')));
  var wakeRows = [], wakeRunning = false, wakeChecking = false, wakeFinished = false, wakeCancelled = false, wakeToken = 0;

  wakeDialog.close = function () { if (!wakeRunning) { HTMLDialogElement.prototype.close.call(wakeDialog); } };
  wakeDialog.addEventListener('cancel', function (e) { if (wakeRunning) { e.preventDefault(); } });
  wakeDialog.addEventListener('close', function () { wakeToken++; });
  wakeClose.addEventListener('click', function () { wakeDialog.close(); });
  wakeDone.addEventListener('click', function () { wakeDialog.close(); });

  function wakeMode() {
    return wakeModes.filter(function (r) { return r.checked; }).map(function (r) { return r.value; })[0] || 'custom';
  }
  function wakeEligible(row) {
    return row.info.eligible === true && typeof row.info.conversation === 'string' && row.info.conversation !== '';
  }
  function isInt(v) { return typeof v === 'number' && isFinite(v) && Math.floor(v) === v; }
  // The session's own account reset as the host checked it; never another account's.
  function wakeReset(row) {
    var r = row.info.reset;
    if (!r || typeof r !== 'object' || typeof r.agent !== 'string' || !r.agent || typeof r.profile !== 'string' || !r.profile
      || !isInt(r.reset_at) || !isInt(r.wake_at) || r.wake_at !== Math.floor((r.reset_at + 119) / 60) * 60
      || r.wake_at * 1000 <= Date.now()) { return null; }
    return r;
  }
  function wakeQueued(row) { return wakeEligible(row) && (wakeMode() !== 'reset' || wakeReset(row) !== null); }
  function wakeWhen(seconds) {
    return new Date(seconds * 1000).toLocaleString([], { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' });
  }
  function wakeReadyLabel(row) {
    if (!wakeEligible(row)) { return 'Unavailable: ' + reasonLabel(row.info.reason || 'no conversation'); }
    if (wakeMode() !== 'reset') { return 'Ready to schedule'; }
    var r = wakeReset(row);
    return r ? 'Ready: ' + r.agent + ' ' + r.profile + ' resets ' + wakeWhen(r.reset_at) + ', wakes ' + wakeWhen(r.wake_at)
      : 'Unavailable: no future quota reset is known for this account';
  }
  function wakeTime() {
    var ms = wakeAt.value ? new Date(wakeAt.value).getTime() : NaN;
    var now = Date.now();
    return isFinite(ms) && Math.floor(ms / 60000) > Math.floor(now / 60000) && ms <= now + 30 * 86400000 ? Math.floor(ms / 1000) : null;
  }
  function updateWake() {
    var validText = wakeText.value.trim() !== '' && length(wakeText.value.trim()) <= 30000;
    var reset = wakeMode() === 'reset';
    wakeSubmit.disabled = wakeRunning || wakeChecking || wakeFinished || !wakeRows.some(wakeQueued) || (!reset && wakeTime() === null) || !validText;
    wakeCustom.hidden = reset;
    wakeModes.forEach(function (r) { r.disabled = wakeFinished || wakeRunning; });
    if (!wakeRunning && !wakeFinished) { wakeRows.forEach(function (row) { row.out.textContent = wakeReadyLabel(row); }); }
    wakeSubmit.hidden = wakeFinished || wakeRunning;
    wakeStop.hidden = !wakeRunning;
    wakeDone.hidden = !wakeFinished || wakeRunning;
    wakeDone.disabled = !wakeFinished || wakeRunning;
    wakeAt.disabled = wakeFinished || wakeRunning;
    wakeText.disabled = wakeFinished || wakeRunning;
    wakeClose.disabled = wakeRunning;
  }
  wakeAt.addEventListener('input', updateWake);
  wakeText.addEventListener('input', updateWake);
  wakeModes.forEach(function (r) { r.addEventListener('change', updateWake); });
  wakeStop.addEventListener('click', function () { wakeCancelled = true; wakeStop.disabled = true; });

  function openWakeSheet() {
    if (!selected.length) { return; }
    var snapshot = selected.slice();
    var token = ++wakeToken;
    wakeRows = []; wakeRunning = false; wakeChecking = true; wakeFinished = false; wakeCancelled = false;
    wakeRowsEl.textContent = '';
    wakeAt.value = ''; wakeText.value = '';
    wakeModes.forEach(function (r) { r.checked = r.value === 'custom'; });
    wakeStatus.textContent = 'Checking sessions…';
    updateWake();
    wakeDialog.showModal();
    UiCanned.post({ action: 'bulk_wake_check', sessions: snapshot }).then(function (res) {
      if (token !== wakeToken || !wakeDialog.open) { return; }
      wakeChecking = false;
      if (!res || res.ok !== true || !Array.isArray(res.rows)) {
        wakeStatus.textContent = (res && res.message) || 'Could not check sessions.';
        updateWake();
        return;
      }
      // Keep every original selection visible even if a malformed check omits it.
      wakeRows = snapshot.map(function (name) {
        var info = res.rows.filter(function (r) { return r && r.session === name; })[0] || { session: name, eligible: false, reason: 'unavailable' };
        var node = document.createElement('li');
        node.className = 'ui-bulk-row'; node.setAttribute('data-wake-row', name);
        node.appendChild(line('', info.title || name));
        var row = { info: info, out: line('ui-bulk-result', '') };
        row.out.textContent = wakeReadyLabel(row);
        node.appendChild(row.out); wakeRowsEl.appendChild(node);
        return row;
      });
      wakeStatus.textContent = '';
      updateWake();
    });
  }

  wakeSubmit.addEventListener('click', function () {
    var reset = wakeMode() === 'reset';
    var at = reset ? 0 : wakeTime();
    var text = wakeText.value.trim();
    if (wakeSubmit.disabled || at === null || !text || length(text) > 30000) { return; }
    var queue = wakeRows.filter(wakeQueued);
    var index = 0;
    wakeRunning = true; wakeFinished = false; wakeCancelled = false; wakeStop.disabled = false;
    updateWake();
    queue.forEach(function (row) { row.out.textContent = 'Waiting…'; });
    function next() {
      if (wakeCancelled || index >= queue.length) {
        queue.slice(index).forEach(function (row) { row.out.textContent = 'Not scheduled: stopped'; });
        wakeRunning = false; wakeFinished = true;
        wakeStatus.textContent = wakeCancelled ? 'Stopped.' : 'Scheduling finished.';
        updateWake();
        return;
      }
      var row = queue[index];
      wakeStatus.textContent = 'Scheduling ' + (index + 1) + ' of ' + queue.length + '…';
      var r = reset ? wakeReset(row) : null;
      var expected = r ? r.wake_at : at;
      var params = { action: 'bulk_wake_schedule', session: row.info.session, conversation: row.info.conversation, at: expected, text: text, mode: reset ? 'reset' : 'custom' };
      if (r) { params.expected_agent = r.agent; params.expected_profile = r.profile; params.expected_reset = r.reset_at; }
      UiCanned.post(params).then(function (res) {
        // A rolling-window reset can move by up to two minutes before the host queues it; show the time it used.
        var timeOk = res && isInt(res.at) && (r ? res.at % 60 === 0 && Math.abs(res.at - expected) <= 120 : res.at === expected);
        if (res && res.ok === true && isInt(res.job) && res.job > 0 && typeof res.existing === 'boolean' && timeOk) {
          row.out.textContent = (res.existing === true ? 'Already scheduled' : 'Scheduled') + ' (job ' + res.job + ') for ' + wakeWhen(res.at);
        } else if (res && res.ok === false && !res.noReply && !res.unknown && typeof res.message === 'string' && res.message !== '') {
          row.out.textContent = 'Not scheduled: ' + res.message;
          row.out.className = 'ui-bulk-result is-bad';
        } else {
          row.out.textContent = 'Unknown: it may have been scheduled. Check the wake-ups list.';
          row.out.className = 'ui-bulk-result is-bad';
        }
        index++; next();
      });
    }
    next();
  });

  window['UiSelect'] = { sync: sync, attach: function (options) {
    opts = options;
    UiCanned.bind(savedBtn, {
      field: textEl,
      showListed: true,
      listFlag: function () { return listBox.checked; },
      picked: function (item) {
        if (item.include_recipients) { listBox.checked = true; update(); }
      }
    });
  } };
}());
