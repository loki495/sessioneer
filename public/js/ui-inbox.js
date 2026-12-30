/* Sessioneer Inbox sheets: the answer round and "More context", shared by the dashboard and the session
   page, plus the mark-seen call. Plain ES5 on purpose (see CLAUDE.md). Nothing here runs a model on its own:
   the summary and "ask the session" only run from a tap. The page that loads this file calls UiInbox.attach(). */
(function () {
  'use strict';

  var cfg = { csrf: '', toast: function () {}, refresh: function () {}, summaryEnabled: function () { return true; }, needsNames: function () { return []; }, session: null };
  var HANDLED_MS = 1500;
  var MESSAGE_CAP = 2000;

  function $(sel, root) { return (root || document).querySelector(sel); }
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

  function post(url, params) {
    var body = new URLSearchParams();
    body.append('csrf_token', cfg.csrf);
    Object.keys(params).forEach(function (k) { body.append(k, params[k]); });
    return fetch(url, {
      method: 'POST', credentials: 'same-origin', keepalive: true,
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: body.toString()
    }).then(function (r) {
      return r.json().catch(function () { return { ok: false, message: 'Unexpected response (' + r.status + ')' }; });
    }).catch(function () { return { ok: false, message: 'Network error' }; });
  }

  function getJson(url) {
    return fetch(url, { credentials: 'same-origin' }).then(function (r) {
      return r.json().catch(function () { return { ok: false, message: 'Unexpected response (' + r.status + ')' }; });
    }).catch(function () { return { ok: false, message: 'Network error' }; });
  }

  function fetchDetail(name) { return getJson('/session_detail.php?session=' + encodeURIComponent(name)); }

  function rel(at) {
    var diff = Math.max(0, Math.round(Date.now() / 1000 - at));
    if (diff < 60) { return 'just now'; }
    if (diff < 3600) { return Math.floor(diff / 60) + ' min ago'; }
    if (diff < 86400) { return Math.floor(diff / 3600) + ' h ago'; }
    return Math.floor(diff / 86400) + ' d ago';
  }

  function waited(since) {
    var s = Math.max(0, Math.round(Date.now() / 1000 - since));
    if (s < 60) { return 'under 1 min'; }
    if (s < 3600) { return Math.floor(s / 60) + ' min'; }
    if (s < 86400) { return Math.floor(s / 3600) + ' h'; }
    return Math.floor(s / 86400) + ' d';
  }

  function field(d, name) {
    var r = d && d.record && d.record[name];
    return r && typeof r === 'object' ? r : null;
  }

  // The "Writable" definition of the Contract: only a headless session that does not say otherwise.
  function writable(d) { return d.runtime === 'headless' && d.writable !== false; }
  function needsYou(d) { return d.inbox && d.inbox.bucket ? d.inbox.bucket.indexOf('needs_') === 0 : !!d.blocked_reason; }
  function needsPrompt(d) { return d.inbox && d.inbox.bucket ? d.inbox.bucket === 'needs_prompt' : !!d.blocked_reason; }

  // Recorded facts as [label, [lines], at] rows; the same ones feed the round step and the context sheet.
  function factRows(d) {
    var rows = [];
    var f;
    function add(label, lines, at) { rows.push([label, lines, at]); }
    if ((f = field(d, 'goal')) && f.value) { add('Goal', [String(f.value)], f.at); }
    if ((f = field(d, 'task')) && f.value) { add('Task', ['task ' + f.value], f.at); }
    if ((f = field(d, 'now')) && f.value) { add('Now', [String(f.value)], f.at); }
    if ((f = field(d, 'state')) && f.value) { add('Status line', [String(f.value)], f.at); }
    if ((f = field(d, 'decided')) && f.value && f.value.length) { add('Decided by default', f.value.map(String), f.at); }
    if ((f = field(d, 'last_commit')) && f.value && f.value.sha) { add('Last commit', [String(f.value.sha).slice(0, 7) + (f.value.subject ? ' ' + f.value.subject : '')], f.at); }
    if ((f = field(d, 'last_test')) && f.value) { add('Last test', [(f.value.ok ? 'passed' : 'failed') + (f.value.command ? ': ' + f.value.command : '')], f.at); }
    if ((f = field(d, 'asks')) && f.value && f.value.length) {
      var open = f.value.filter(function (a) { return a.state === 'open'; }).map(function (a) {
        return a.question + (a.options && a.options.length ? ' [' + a.options.join(' / ') + ']' : '');
      });
      if (open.length) { add('Open questions', open, f.at); }
    }
    if (d.inbox && needsYou(d) && d.inbox.since) { add('Waiting', ['waiting ' + waited(d.inbox.since)], d.inbox.since); }
    if (d.inbox && d.inbox.blocks > 0) { add('Blocks', ['blocks ' + d.inbox.blocks], null); }

    return rows;
  }

  function renderFacts(target, d) {
    target.textContent = '';
    var rows = factRows(d);
    if (!rows.length) { target.appendChild(make('p', 'ui-muted ui-small', 'Nothing recorded yet.')); return; }
    var dl = make('dl', 'ui-facts-list');
    rows.forEach(function (row) {
      dl.appendChild(make('dt', 'ui-muted ui-small', row[0]));
      var dd = make('dd');
      row[1].forEach(function (line) { dd.appendChild(make('div', '', line)); });
      if (row[2]) { dd.appendChild(make('div', 'ui-muted ui-small', rel(row[2]))); }
      dl.appendChild(dd);
    });
    target.appendChild(dl);
  }

  // ---- mark seen ----
  function markSeen(name) { return post('/session_seen.php', { session: name }); }

  // ---- More context ----
  var ctxDialog = null;
  var ctx = { name: null, token: 0, detail: null };

  function ctxParts() {
    return {
      status: $('[data-context-status]', ctxDialog), body: $('[data-context-body]', ctxDialog), facts: $('[data-context-facts]', ctxDialog),
      summary: $('[data-context-summary]', ctxDialog), summaryText: $('[data-context-summary-text]', ctxDialog),
      button: $('[data-act="summarize"]', ctxDialog), ask: $('[data-context-ask]', ctxDialog)
    };
  }

  function drawAsk(part, d) {
    part.ask.textContent = '';
    part.ask.hidden = true;
    var state = field(d, 'state');
    if (!(needsYou(d) && state && /^Waiting on Andres/.test(state.value) && !d.blocked_reason && writable(d))) { return; }
    part.ask.hidden = false;
    part.ask.appendChild(make('h3', 'ui-section-title', 'Ask the session'));
    part.ask.appendChild(make('p', 'ui-small ui-muted', 'Sends one message; the session spends a turn of its own model.'));
    var b = make('button', 'ui-btn', 'Ask the session');
    b.type = 'button';
    b.setAttribute('data-act', 'ask-context');
    part.ask.appendChild(b);
    part.ask.appendChild(make('p', 'ui-small', '')).setAttribute('data-context-ask-result', '');
  }

  function openContext(name) {
    ctxDialog = ctxDialog || document.getElementById('ui-context-dialog');
    if (!ctxDialog || !name) { return; }
    var part = ctxParts();
    var token = ++ctx.token;
    ctx.name = name;
    part.status.hidden = false;
    part.status.textContent = 'Loading…';
    part.body.hidden = true;
    if (!ctxDialog.open) { ctxDialog.showModal(); }
    fetchDetail(name).then(function (d) {
      if (token !== ctx.token) { return; }
      if (!d || !d.ok) { part.status.textContent = (d && d.message) || 'Could not read this session'; return; }
      ctx.detail = d;
      renderFacts(part.facts, d);
      part.summaryText.textContent = '';
      part.button.hidden = !cfg.summaryEnabled();
      part.button.disabled = false;
      part.summary.hidden = !cfg.summaryEnabled();
      drawAsk(part, d);
      part.status.hidden = true;
      part.body.hidden = false;
    });
  }

  function summarize(button) {
    var part = ctxParts();
    var token = ctx.token;
    button.disabled = true;
    part.summaryText.textContent = 'Summarizing…';
    post('/session_summary.php', { session: ctx.name }).then(function (res) {
      if (token !== ctx.token) { return; }
      button.disabled = false;
      part.summaryText.textContent = '';
      if (!res || !res.ok) { part.summaryText.appendChild(make('p', '', (res && res.message) || 'The summary failed')); return; }
      part.summaryText.appendChild(make('p', 'ui-muted ui-small', 'Summary by ' + res.model + ', may be wrong'));
      if (res.generated_at) { part.summaryText.appendChild(make('p', 'ui-muted ui-small', 'Generated ' + rel(res.generated_at) + (res.cached ? ' (from the cache)' : ''))); }
      part.summaryText.appendChild(make('p', 'ui-summary-body', res.summary));
    });
  }

  function askContext(button) {
    var token = ctx.token;
    var out = $('[data-context-ask-result]', ctxDialog);
    button.disabled = true;
    post('/action', { action: 'ask_context', session: ctx.name }).then(function (res) {
      if (token !== ctx.token) { return; }
      if (res && res.ok) {
        out.textContent = 'Asked. The answer shows up in the session.';
      } else {
        button.disabled = false;
        out.textContent = (res && res.message) || 'Could not ask';
      }
    });
  }

  // ---- dropped work ----
  // Only a tap starts a worker; the server re-resolves the task, so the button carries nothing but the id.
  function droppedResume(button) {
    if (button.disabled) { return; }
    button.disabled = true;
    post('/action', { action: 'dropped_resume', task_id: button.getAttribute('data-task') }).then(function (res) {
      if (!res || res.ok !== true) {
        button.disabled = false;
        cfg.toast((res && res.message) || 'Could not start a worker', true);
        return;
      }
      var started;
      if (typeof res.name === 'string' && res.name !== '') {
        started = make('a', 'ui-chip', 'Started');
        started.setAttribute('href', '/session?session=' + encodeURIComponent(res.name));
      } else {
        started = make('span', 'ui-chip', 'Started');
      }
      button.parentNode.replaceChild(started, button);
    });
  }

  // ---- answer round ----
  var roundDialog = null;
  var round = { names: [], index: 0, token: 0, timer: null, detail: null };

  function roundParts() {
    return {
      progress: $('[data-round-progress]', roundDialog), body: $('[data-round-body]', roundDialog), message: $('[data-round-message]', roundDialog),
      open: $('[data-act="round-open"]', roundDialog)
    };
  }

  function stopRound() {
    round.token++;
    clearTimeout(round.timer);
    round.timer = null;
  }

  function newestAgentText(d) {
    var m = d.last_message;
    if (!m || m.role !== 'assistant') { return ''; }
    var text = (m.blocks || []).filter(function (b) { return b.kind === 'text' || b.kind === 'agent_message'; }).map(function (b) { return String(b.text || ''); }).join('\n\n').trim();

    return text.length > MESSAGE_CAP ? text.slice(0, MESSAGE_CAP) + '…' : text;
  }

  function compose(sendLabel) {
    var wrap = make('div', 'ui-col ui-round-compose');
    var ta = make('textarea');
    ta.rows = 3;
    ta.setAttribute('data-round-reply', '');
    ta.setAttribute('aria-label', 'Your reply');
    wrap.appendChild(ta);
    var send = make('button', 'ui-btn ui-btn-primary', sendLabel);
    send.type = 'button';
    send.setAttribute('data-act', 'round-send');
    wrap.appendChild(send);

    return wrap;
  }

  function showStep(index, message) {
    stopRound();
    var token = round.token;
    var parts = roundParts();
    round.index = index;
    parts.message.hidden = true;
    if (index >= round.names.length) { allCaughtUp(parts); return; }
    var name = round.names[index];
    parts.open.setAttribute('href', '/session?session=' + encodeURIComponent(name));
    fetchDetail(name).then(function (d) {
      if (token !== round.token || !roundDialog.open) { return; }
      parts.progress.textContent = (index + 1) + ' of ' + round.names.length;
      drawStep(parts, d, name);
      if (message) { parts.message.textContent = message; parts.message.hidden = false; }
    });
  }

  function allCaughtUp(parts) {
    parts.progress.textContent = round.names.length + ' of ' + round.names.length;
    parts.body.textContent = '';
    parts.body.appendChild(make('p', 'ui-round-done', 'All caught up'));
    var token = round.token;
    round.timer = setTimeout(function () {
      if (token !== round.token) { return; }
      if (roundDialog.open) { roundDialog.close(); }
      cfg.refresh();
    }, HANDLED_MS);
  }

  function drawStep(parts, d, name) {
    var body = parts.body;
    body.textContent = '';
    round.detail = d;
    if (!d || !d.ok) {
      body.appendChild(make('p', 'ui-muted', (d && d.message) || 'Could not read this session'));
      return;
    }
    if (!needsPrompt(d)) {
      body.appendChild(make('p', 'ui-round-handled', 'Already handled'));
      var token = round.token;
      round.timer = setTimeout(function () { if (token === round.token) { showStep(round.index + 1); } }, HANDLED_MS);
      return;
    }

    body.appendChild(make('h3', 'ui-round-title', d.title || name));
    var project = d.inbox && d.inbox.project && d.inbox.project.label;
    if (project) { body.appendChild(make('p', 'ui-muted ui-small', 'Project: ' + project)); }
    var facts = make('div', 'ui-small');
    renderFacts(facts, d);
    var text = newestAgentText(d);
    if (d.blocked_reason) {
      if (text) { body.appendChild(make('p', 'ui-round-message-text', text)); }
      drawPrompt(body, d, name);
    } else {
      var state = field(d, 'state');
      body.appendChild(make('p', 'ui-prompt-title', state && state.value ? String(state.value) : 'Waiting on you'));
      if (text) { body.appendChild(make('p', 'ui-round-message-text', text)); }
      if (writable(d)) {
        body.appendChild(compose('Send'));
      }
    }
    body.appendChild(facts);
  }

  function openLink(body, name) {
    var link = make('a', 'ui-btn ui-btn-warn', 'Open session to answer');
    link.href = '/session?session=' + encodeURIComponent(name);
    body.appendChild(link);
  }

  // The same prompt the session page shows, answered in place; only what the session page cannot answer
  // either (a Codex prompt answered elsewhere, no options and no questions, a read-only session) opens the session.
  function drawPrompt(body, d, name) {
    var options = Array.isArray(d.prompt_options) ? d.prompt_options : [];
    var questions = Array.isArray(d.prompt_questions) ? d.prompt_questions : [];
    var external = !!d.prompt_external;
    if (!questions.length || external) {
      var brief = UiPrompt.briefHtml(d.blocked_reason);
      if (brief) {
        var wrap = make('div', '', '');
        wrap.innerHTML = brief;
        body.appendChild(wrap.firstChild);
      } else {
        body.appendChild(make('p', 'ui-prompt-title', d.blocked_reason));
      }
    }
    if (external) {
      body.appendChild(make('p', 'ui-small', UiPrompt.EXTERNAL_NOTE));
      openLink(body, name);
      return;
    }
    if (d.prompt_context) {
      body.appendChild(make('p', 'ui-small ui-muted', UiPrompt.contextTag(d)));
      body.appendChild(make('pre', 'ui-prompt-context', d.prompt_context));
    }
    if (d.prompt_is_folder_trust) { body.appendChild(make('p', 'ui-small', UiPrompt.FOLDER_TRUST_NOTE)); }
    if (d.writable === false || (!options.length && !questions.length)) {
      openLink(body, name);
      return;
    }
    var form = make('div', 'ui-col');
    form.innerHTML = questions.length
      ? UiPrompt.multiForm(questions, 'round', d)
      : UiPrompt.optionButtons(UiPrompt.withDescriptions(options, d.prompt_tool_input), 'round');
    body.appendChild(form);
  }

  function roundBusy(on) {
    Array.prototype.forEach.call(roundDialog.querySelectorAll('[data-round-body] button, [data-round-body] input, [data-round-body] textarea'), function (b) { b.disabled = on; });
  }

  function roundAnswer(params) {
    var d = round.detail;
    var token = round.token;
    var name = round.names[round.index];
    params.session = name;
    if (typeof d.prompt_request_id === 'string' && d.prompt_request_id !== '') { params.expected_request_id = d.prompt_request_id; }
    roundBusy(true);
    post('/answer_prompt.php', params).then(function (res) {
      if (token !== round.token) { return; }
      if (res && res.ok) { showStep(round.index + 1); return; }
      showStep(round.index, (res && res.message) || 'The answer was not accepted');
    });
  }

  function roundMultiSend(button) {
    var collected = UiPrompt.collect(closest(button, '[data-round-multi]'));
    if (collected === null) { roundNotice('Answer every question before sending.'); return; }
    var token = round.token;
    roundBusy(true);
    post('/answer_multi_question.php', { session: round.names[round.index], answers: JSON.stringify(collected.answers) }).then(function (res) {
      if (token !== round.token) { return; }
      if (res && res.ok) { showStep(round.index + 1); return; }
      showStep(round.index, (res && res.message) || 'The answers were not accepted');
    });
  }

  function roundNotice(text) {
    var message = $('[data-round-message]', roundDialog);
    message.textContent = text;
    message.hidden = false;
  }

  function roundSend(button) {
    var reply = $('[data-round-reply]', roundDialog);
    var text = reply ? reply.value.trim() : '';
    if (text === '') { return; }
    var box = closest(button, '[data-round-free-box]');
    if (box) {
      roundAnswer({ option: box.getAttribute('data-round-free-box'), text: text });
      return;
    }
    var token = round.token;
    roundBusy(true);
    post('/session_send.php', { session: round.names[round.index], message: text }).then(function (res) {
      if (token !== round.token) { return; }
      if (res && res.ok) { showStep(round.index + 1); return; }
      showStep(round.index, (res && res.message) || 'The reply was not sent');
    });
  }

  function openRound(names) {
    roundDialog = roundDialog || document.getElementById('ui-round-dialog');
    if (!roundDialog || !names.length) { return; }
    round.names = names.slice();
    var parts = roundParts();
    parts.progress.textContent = '';
    parts.body.textContent = '';
    if (!roundDialog.open) { roundDialog.showModal(); }
    showStep(0);
  }

  document.addEventListener('close', function (e) {
    if (e.target && /** @type {Element} */ (e.target).id === 'ui-round-dialog') { stopRound(); }
  }, true);

  document.addEventListener('click', function (e) {
    if (closest(e.target, '#ui-round-open')) { openRound(cfg.needsNames()); return; }
    var el = closest(e.target, '[data-act]');
    if (!el) { return; }
    var inRound = roundDialog && roundDialog.contains(el);
    switch (el.getAttribute('data-act')) {
      case 'more-context':
        var card = closest(el, '[data-session]');
        openContext(card ? card.getAttribute('data-session') : cfg.session);
        break;
      case 'summarize': summarize(el); break;
      case 'ask-context': askContext(el); break;
      case 'dropped-resume': droppedResume(el); break;
      case 'round-context': if (inRound) { openContext(round.names[round.index]); } break;
      case 'round-skip': showStep(round.index + 1); break;
      case 'round-close': roundDialog.close(); break;
      case 'round-answer':
        roundAnswer({ option: el.getAttribute('data-number'), expected_label: el.getAttribute('data-label') });
        break;
      case 'round-free':
        var box = $('[data-round-free-box]', roundDialog);
        if (box) { box.hidden = false; $('textarea', box).focus(); }
        break;
      case 'round-send': roundSend(el); break;
      case 'round-multi-send': roundMultiSend(el); break;
    }
  });

  window.UiInbox = {
    attach: function (options) { Object.keys(options).forEach(function (k) { cfg[k] = options[k]; }); },
    markSeen: markSeen,
    openContext: openContext,
    openRound: openRound
  };
}());
