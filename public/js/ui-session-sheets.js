/* Sessioneer session page, sheets: footer controls, session details (files,
   tasks, actions, view options), in-session search, the image viewer and the
   full-screen text view. Loaded after ui-session.js, whose UiSession.api it extends.
   Plain ES5 (see CLAUDE.md). */
(function () {
  'use strict';

  var api = window.UiSession && window.UiSession.api;
  if (!api) { return; }

  var esc = api.esc;
  var session = api.session;

  function $(id) { return document.getElementById(id); }
  function closest(el, sel) {
    while (el && el.nodeType === 1) { if (el.matches(sel)) { return el; } el = el.parentNode; }
    return null;
  }
  function option(value, label, selected) {
    return '<option value="' + esc(value) + '"' + (selected ? ' selected' : '') + '>' + esc(label) + '</option>';
  }
  function field(label, id, inner, hint) {
    return '<label class="ui-field">' + esc(label) + '<select id="' + id + '">' + inner + '</select>' + (hint ? '<small>' + esc(hint) + '</small>' : '') + '</label>';
  }

  // ======================================================================
  // controls (model / mode / effort), per agent
  // ======================================================================

  var MODEL_KEYS = { 'default': 'Default', sonnet: 'Sonnet', fable: 'Fable', opus: 'Opus', haiku: 'Haiku' };
  var MODES = { manual: 'Manual', 'accept edits': 'Accept Edits', plan: 'Plan', auto: 'Auto' };
  var EFFORTS = { low: 'Low', medium: 'Medium', high: 'High', xhigh: 'Xhigh', max: 'Max' };
  var AGY_MODELS = {
    'gemini-3.7-flash': 'Gemini 3.7 Flash', 'gemini-3.6-flash': 'Gemini 3.6 Flash', 'gemini-3.5-flash': 'Gemini 3.5 Flash',
    'gemini-3.1-pro': 'Gemini 3.1 Pro', 'claude-sonnet-4.6-thinking': 'Claude Sonnet 4.6 (Thinking)',
    'claude-opus-4.6-thinking': 'Claude Opus 4.6 (Thinking)', 'gpt-oss-120b-medium': 'GPT-OSS 120B (Medium)'
  };

  function claudeModelLabel(d, key) {
    var labels = d.model_labels || {};
    return labels[key] || MODEL_KEYS[key] || key;
  }

  function controlsSummary(d) {
    var parts = [];
    if (d.agent === 'claude' || !d.agent) {
      if (d.current_model) { parts.push(claudeModelLabel(d, d.current_model)); }
      if (d.current_mode) { parts.push(MODES[d.current_mode] || d.current_mode); }
      if (d.current_effort) { parts.push(EFFORTS[d.current_effort] || d.current_effort); }
    } else if (d.agent === 'antigravity') {
      parts.push(AGY_MODELS[d.current_antigravity_model] || d.current_antigravity_model || 'Model');
    } else {
      if (d.current_model) { parts.push((d.current_provider ? d.current_provider + '/' : '') + d.current_model); }
      if (d.agent === 'codex' && d.current_effort) { parts.push(d.current_effort); }
    }
    $('sess-ctrl-summary').textContent = parts.length ? parts.join(' · ') : 'Controls';
  }

  function statusLine(text, bad) {
    var el = $('sess-ctrl-status');
    if (!el) { return; }
    el.textContent = text || '';
    el.className = 'ui-small ' + (bad ? 'ui-warn' : 'ui-muted');
  }

  // Applies one change; the next poll shows what the session really ended up with.
  function applyChange(url, params, label) {
    statusLine('Applying ' + label + '…');
    return api.post(url, params).then(function (res) {
      statusLine(res && res.ok ? '' : ((res && res.message) || 'Could not change ' + label), !(res && res.ok));
      setTimeout(api.pollNow, 300);
      return res;
    }).catch(function () { statusLine('Network error', true); });
  }

  function fillCatalog(selectId, agent, current, provider) {
    var select = $(selectId);
    api.getJson('/session_list_models.php' + (agent ? '?agent=' + agent : '')).then(function (data) {
      if (!data || !data.ok || !data.models || !data.models.length) { select.innerHTML = option('', 'Models unavailable', true); return; }
      select.innerHTML = data.models.map(function (m) {
        var label = (m.providerID ? m.providerID + '/' : '') + (m.name || m.id);
        var sel = m.id === current && (!provider || m.providerID === provider);
        return '<option value="' + esc(m.id) + '" data-provider="' + esc(m.providerID || '') + '"' + (sel ? ' selected' : '') + '>' + esc(label) + '</option>';
      }).join('');
      if (!current) { select.insertAdjacentHTML('afterbegin', option('', 'Default model', true)); select.selectedIndex = 0; }
      select.disabled = false;
      select._models = data.models;
      if (agent === 'codex') { fillCodexEffort(select, $('sess-c-effort'), api.detail().current_effort); }
    }).catch(function () { select.innerHTML = option('', 'Models unavailable', true); });
  }

  function fillCodexEffort(modelSelect, effortSelect, current) {
    var m = (modelSelect._models || []).filter(function (x) { return x.id === modelSelect.value; })[0];
    var efforts = m && m.efforts ? m.efforts : [];
    effortSelect.innerHTML = option('', 'Default effort', !current) + efforts.map(function (e) { return option(e, e.charAt(0).toUpperCase() + e.slice(1), e === current); }).join('');
    effortSelect.disabled = efforts.length === 0;
  }

  function buildControls(d) {
    var body = $('sess-controls-body');
    var agent = d.agent || 'claude';
    var html = '';

    if (agent === 'claude') {
      var model = d.current_model || '';
      html += field('Model', 'sess-c-model', (model ? '' : option('', 'Model unknown', true))
        + Object.keys(MODEL_KEYS).map(function (k) { return option(k, claudeModelLabel(d, k), k === model); }).join(''));
      var modes = MODES;
      if (d.current_mode && !MODES[d.current_mode]) { modes = {}; Object.keys(MODES).forEach(function (k) { modes[k] = MODES[k]; }); modes[d.current_mode] = d.current_mode; }
      html += field('Permission mode', 'sess-c-mode', (d.current_mode ? '' : option('', 'Mode unknown', true))
        + Object.keys(modes).map(function (k) { return option(k, modes[k], k === d.current_mode); }).join(''));
      html += field('Reasoning effort', 'sess-c-effort',
        option('', d.effort_available ? 'Default effort' : 'Unavailable', !d.current_effort)
        + Object.keys(EFFORTS).map(function (k) { return option(k, EFFORTS[k], k === d.current_effort); }).join(''),
        d.effort_message || 'Session-only reasoning effort');
    } else if (agent === 'antigravity') {
      html += field('Model', 'sess-c-agy', (d.current_antigravity_model ? '' : option('', 'Switch model…', true))
        + Object.keys(AGY_MODELS).map(function (k) { return option(k, AGY_MODELS[k], k === d.current_antigravity_model); }).join(''),
        'Changes the account-wide default model for every Antigravity session.');
    } else if (agent === 'codex') {
      html += field('Model', 'sess-c-catalog', option('', 'Loading models…', true));
      html += field('Reasoning effort', 'sess-c-effort', option('', 'Default effort', true));
    } else {
      html += field('Model', 'sess-c-catalog', option('', 'Loading models…', true));
    }

    body.innerHTML = html + '<p id="sess-ctrl-status" class="ui-small ui-muted" role="status"></p>';

    if (agent === 'claude') {
      $('sess-c-model').disabled = !d.current_model;
      $('sess-c-mode').disabled = !d.current_mode;
      $('sess-c-effort').disabled = d.effort_available !== true;
    } else if (agent === 'codex') {
      $('sess-c-catalog').disabled = true;
      $('sess-c-effort').disabled = true;
      fillCatalog('sess-c-catalog', 'codex', d.current_model || '', null);
    } else if (agent !== 'antigravity') {
      $('sess-c-catalog').disabled = true;
      fillCatalog('sess-c-catalog', agent === 'ollama' ? 'ollama' : '', d.current_model || '', d.current_provider || '');
    }
  }

  $('sess-controls-body').addEventListener('change', function (e) {
    var id = e.target.id;
    var d = api.detail();
    if (id === 'sess-c-model') { applyChange('/session_model.php', { session: session, model: e.target.value }, 'model'); }
    else if (id === 'sess-c-mode') { applyChange('/session_mode.php', { session: session, mode: e.target.value }, 'mode'); }
    else if (id === 'sess-c-effort' && (d.agent || 'claude') === 'claude') { applyChange('/session_effort.php', { session: session, effort: e.target.value }, 'effort'); }
    else if (id === 'sess-c-agy') { applyChange('/session_antigravity_model.php', { session: session, model: e.target.value }, 'model'); }
    else if (id === 'sess-c-catalog' || id === 'sess-c-effort') {
      var opt = e.target.options[e.target.selectedIndex];
      var model = $('sess-c-catalog');
      if (id === 'sess-c-catalog' && d.agent === 'codex') { fillCodexEffort(model, $('sess-c-effort'), ''); }
      var params = { session: session, model: model.value };
      var chosen = model.options[model.selectedIndex];
      if (chosen && chosen.getAttribute('data-provider')) { params.model_provider = chosen.getAttribute('data-provider'); }
      if (d.agent === 'codex') { params.effort = $('sess-c-effort').value; }
      if (!params.model) { return; }
      applyChange('/session_model.php', params, 'model');
    }
  });

  // ======================================================================
  // session details sheet
  // ======================================================================

  // `waiting on NAME` badges, shared with the sessions popup.
  function waitBadges(list) { return sessionsList.waitBadges(list); }
  function sessionLink(name) {
    return '<a class="ui-inline-link" href="/session?session=' + encodeURIComponent(name) + '">' + esc(name) + '</a>';
  }
  function hierarchyInfo(d) {
    var launched = d.launched || [];
    var waiting = d.waiting_on || [];
    if (!d.launched_by && !launched.length && !waiting.length) { return ''; }
    return '<div class="sess-hier">'
      + (d.launched_by ? '<span>Launched by ' + sessionLink(d.launched_by) + '</span>' : '')
      + (launched.length ? '<span>Launched: ' + launched.map(sessionLink).join(', ') + '</span>' : '')
      + waitBadges(waiting) + '</div>';
  }

  function kv(label, value, copyable) {
    if (!value) { return ''; }
    return '<div class="sess-kv"><div><small>' + esc(label) + '</small><code>' + esc(value) + '</code></div>'
      + (copyable ? '<button type="button" class="ui-btn" data-info="copy" data-value="' + esc(value) + '">Copy</button>' : '') + '</div>';
  }

  function resumeCommand(d) {
    if (d.resume_command) { return d.resume_command; }

    return '';
  }

  function dibsInfo(d) {
    var dibs = d.dibs;
    if (!dibs || !dibs.issueId) { return ''; }
    function taskLink(id, title) {
      var label = 'task ' + id + (title ? ' · ' + title : '');
      var template = dibs.taskUrlTemplate;
      if (typeof template !== 'string' || !/^https?:\/\//i.test(template)) { return esc(label); }
      return '<a class="ui-inline-link" target="_blank" rel="noopener noreferrer" href="' + esc(template.replace('{id}', String(id))) + '">' + esc(label) + '</a>';
    }
    function otherHolders(holders) {
      var names = (holders || []).filter(function (holder) { return !holder.isCurrent; }).map(function (holder) {
        return holder.session ? sessionLink(holder.session) : esc(holder.agentName);
      });
      return names.length ? ' · ' + names.join(', ') : '';
    }
    var html = '<div class="sess-dibs"><h3>Dibs</h3><p>' + taskLink(dibs.issueId, dibs.title) + (dibs.state ? ' · ' + esc(dibs.state) : '') + otherHolders(dibs.holders) + '</p>';
    if (dibs.parent) { html += '<p>Plan: ' + taskLink(dibs.parent.id, dibs.parent.title) + otherHolders(dibs.parent.holders) + '</p>'; }
    if (dibs.siblings && dibs.siblings.length) {
      html += '<ul>' + dibs.siblings.map(function (step) {
        return '<li>' + taskLink(step.id, step.title) + ' · ' + esc(step.state) + otherHolders(step.holders) + '</li>';
      }).join('') + '</ul>';
    }
    return html + '</div>';
  }

  var continuationToken = 0;
  var continuation = { action: 'takeover', why: 'Checking continuation options…' };
  var continuationBusy = false;

  function buildInfo(d) {
    var body = $('sess-info-body');
    var html = '';
    var project = d.inbox && d.inbox.project;
    html += '<div class="sess-kv"><div><small>Project</small><code id="sess-info-project">' + esc(project && project.key !== 'other' ? project.label : 'none') + '</code></div>'
      + '<button type="button" class="ui-btn" data-info="project">Change</button></div>';
    html += kv('Session name', d.title || d.name, true);
    html += kv('Session', session, true);
    html += kv('Session ID', d.agent_session_id, true);
    html += kv('Working directory', d.workdir, true);
    html += kv('Resume in a terminal', resumeCommand(d), true);
    html += kv('Branch', d.git_branch, false);
    html += kv('Worktree', d.git_worktree, false);
    html += kv('Account', d.agent === 'claude' ? d.profile : '', false);
    html += kv('Runtime', d.runtime, false);
    html += kv('Tags', (d.tags || []).join(', ') || 'none', false);
    var pct = d.context_used_percentage;
    html += kv('Context used', typeof pct === 'number' && isFinite(pct) ? Math.round(pct) + '%' : '', false);
    html += hierarchyInfo(d);
    html += dibsInfo(d);

    body.innerHTML = html;

    $('sess-info-head-actions').innerHTML = '<button type="button" class="ui-icon-btn" data-info="sessions" aria-label="Sessions">&#9776;</button>'
      + '<button type="button" class="ui-icon-btn" data-info="star" aria-pressed="' + (d.starred ? 'true' : 'false') + '" aria-label="' + (d.starred ? 'Unstar' : 'Star') + '">' + (d.starred ? '&#9733;' : '&#9734;') + '</button>'
      + '<button type="button" class="ui-icon-btn ui-pin' + (d.pinned ? ' is-on' : '') + '" data-info="pin" aria-pressed="' + (d.pinned ? 'true' : 'false') + '" aria-label="' + (d.pinned ? 'Unpin' : 'Pin') + ' session (exempt from automatic reaping)" title="' + (d.pinned ? 'Pinned: automatic cleanup and rotation reaping leave it alone' : 'Pin to keep automatic cleanup and rotation reaping away') + '"><svg class="ui-pin-glyph" aria-hidden="true"><use href="#ui-pin-glyph"></use></svg></button>'
      + '<button type="button" class="ui-btn" data-info="rename">Rename</button>'
      + '<button type="button" class="ui-btn ui-btn-danger" data-info="kill">Kill</button>';

    var actions = '<button type="button" class="ui-btn" data-info="tags">Edit tags</button>'
      + '<button type="button" class="ui-btn" data-info="markdown">Share as Markdown</button>';
    if (d.agent_session_id) {
      var rotate = '<button type="button" class="ui-btn' + (continuation.action === 'rotate' ? ' ui-btn-primary' : '') + '" data-info="rotate-new"' + (continuationBusy ? ' disabled' : '') + '>Rotate session</button>';
      var takeover = '<button type="button" class="ui-btn' + (continuation.action !== 'rotate' ? ' ui-btn-primary' : '') + '" data-info="takeover-new"' + (continuationBusy ? ' disabled' : '') + '>Take over in new session</button>';
      actions += '<p class="ui-small ui-muted" data-continuation-why>' + esc(continuation.why) + '</p>' + (continuation.action === 'rotate' ? rotate + takeover : takeover + rotate);
    }
    if ((d.agent || 'claude') === 'claude' && d.runtime !== 'headless') {
      actions += '<button type="button" class="ui-btn" data-info="switch" data-runtime="headless">Take over (headless)</button>';
    }
    if (d.agent_session_id && scheduledWakeCount() === 0) {
      actions += '<button type="button" class="ui-btn" data-info="wake">Wake up session at&hellip;</button>';
    }
    $('sess-info-actions').innerHTML = actions;

    var todos = d.todos || [];
    $('sess-tasks-sec').hidden = todos.length === 0;
    $('sess-tasks').innerHTML = todos.map(function (t) {
      var done = t.status === 'completed';
      var icon = done ? '&#10003;' : (t.status === 'in_progress' ? '&#9679;' : '&#9675;');
      var label = t.status === 'in_progress' ? (t.activeForm || t.content) : t.content;
      return '<li><span style="margin-right:8px" aria-hidden="true">' + icon + '</span><span' + (done ? ' class="sess-tasks-done"' : '') + '>' + esc(label) + '</span></li>';
    }).join('');
  }

  $('sess-info').addEventListener('click', function (e) {
    var b = closest(e.target, '[data-info]');
    if (!b) { return; }
    var d = api.detail();
    var what = b.getAttribute('data-info');

    if (what === 'copy') { api.copy(b.getAttribute('data-value')); }
    else if (what === 'sessions') { $('sess-info').close(); openSheet('sess-sessions'); }
    else if (what === 'star') {
      var on = !d.starred;
      api.post('/session_star.php', { session: session, starred: on ? '1' : '0' }).then(function (res) {
        if (!res.ok) { api.toast(res.message || 'Could not star', true); return; }
        d.starred = on; buildInfo(d);
      });
    } else if (what === 'pin') {
      var pinned = !d.pinned;
      api.post('/session_pin.php', { session: session, pinned: pinned ? '1' : '0' }).then(function (res) {
        if (!res.ok) { api.toast(res.message || 'Could not pin', true); return; }
        d.pinned = pinned;
        api.toast(pinned ? 'Pinned' : 'Unpinned');
        buildInfo(d);
      });
    } else if (what === 'markdown') {
      api.shareMarkdown();
    } else if (what === 'project') {
      var current = d.inbox && d.inbox.project && d.inbox.project.key !== 'other' ? d.inbox.project.label : '';
      var name = window.prompt('Project (empty to use the folder):', current);
      if (name === null) { return; }
      var kept = (d.tags || []).filter(function (tag) { return tag.indexOf('project ') !== 0; });
      if (name.trim() !== '') { kept.push('project ' + name.trim()); }
      api.post('/session_tags.php', { session: session, mode: 'set', tags: kept }).then(function (res) {
        if (!res.ok) { api.toast(res.error || res.message || 'Could not set the project', true); return; }
        d.tags = res.tags;
        if (d.inbox && d.inbox.project && name.trim() !== '') { d.inbox.project.label = name.trim().toLowerCase(); d.inbox.project.key = d.inbox.project.label; }
        buildInfo(d); api.pollNow();
      });
    } else if (what === 'tags') {
      var tagText = window.prompt('Tags (comma separated):', (d.tags || []).join(', '));
      if (tagText === null) { return; }
      var tags = tagText.split(',').map(function (tag) { return tag.trim(); }).filter(function (tag) { return tag !== ''; });
      api.post('/session_tags.php', { session: session, mode: 'set', tags: tags }).then(function (res) {
        if (!res.ok) { api.toast(res.error || res.message || 'Could not update tags', true); return; }
        d.tags = res.tags; buildInfo(d); api.pollNow();
      });
    } else if (what === 'rename') {
      var title = window.prompt('Session name (empty clears it):', d.title || '');
      if (title === null) { return; }
      api.post('/session_rename.php', { session: session, title: title }).then(function (res) {
        api.toast(res.ok ? 'Renamed' : (res.message || 'Rename failed'), !res.ok);
        if (res.ok) { api.pollNow(); }
      });
    } else if (what === 'rotate-new') {
      continueRotate(d);
    } else if (what === 'takeover-new') {
      takeOverInNewSession(d, b);
    } else if (what === 'switch') {
      if (!window.confirm('Take this session over as a headless one? The conversation continues; the terminal process is stopped.')) { return; }
      action({ action: 'switch_runtime', session: session, runtime: 'headless' });
    } else if (what === 'wake') {
      openWakeForm();
    } else if (what === 'kill') {
      if (window.confirm('Kill session ' + session + '?')) { action({ action: 'kill', session: session }, '/'); }
    }
  });

  // The page picks the time in the browser's zone and sends it as a unix time, so the host's zone never matters.
  function pad2(n) { return (n < 10 ? '0' : '') + n; }

  function localInput(t) {
    return t.getFullYear() + '-' + pad2(t.getMonth() + 1) + '-' + pad2(t.getDate()) + 'T' + pad2(t.getHours()) + ':' + pad2(t.getMinutes());
  }

  // An epoch from the quota data, or undefined for the next whole hour.
  function openWakeForm(resetAt) {
    var planned = typeof resetAt === 'number' && isFinite(resetAt) && resetAt * 1000 > Date.now() + 60000;
    var t = planned ? new Date(resetAt * 1000) : new Date(Date.now() + 3600000);
    if (!planned) { t.setMinutes(0, 0, 0); }
    $('sess-wake-at').value = localInput(t);
    $('sess-wake-form').hidden = false;
    $('sess-wake-at').focus();
    $('sess-wake-form').scrollIntoView({ block: 'nearest' });
  }

  // ---- wake-up at the quota reset the model just reported ----
  // The stored reset time for this session's own account is authoritative
  // (the statusLine writer and the Codex bridge record it); the clock time in
  // the model's message is the fallback when no reset is stored.
  function earliestReset(data, agent) {
    var entry = data && data.agents ? (data.agents[agent] || data.agents.claude) : null;
    var buckets = entry && entry.quota ? entry.quota : null;
    if (!buckets) { return null; }
    var now = Math.floor(Date.now() / 1000);
    var best = null;
    Object.keys(buckets).forEach(function (key) {
      var bucket = buckets[key];
      if (!bucket || typeof bucket.resets_at !== 'number' || bucket.resets_at <= now) { return; }
      if (best === null || bucket.resets_at < best) { best = bucket.resets_at; }
    });
    return best;
  }

  function wallTimeParts(epoch, zone) {
    try {
      var parts = new Intl.DateTimeFormat('en-US', {
        timeZone: zone, hour12: false, year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit'
      }).formatToParts(new Date(epoch));
      var out = {};
      parts.forEach(function (part) { if (part.type !== 'literal') { out[part.type] = part.value; } });
      return { y: parseInt(out.year, 10), mo: parseInt(out.month, 10) - 1, d: parseInt(out.day, 10), h: parseInt(out.hour, 10) % 24, mi: parseInt(out.minute, 10) };
    } catch (e) {
      return null;
    }
  }

  // The epoch whose wall clock in `zone` is the given local calendar day and time.
  function epochForWall(day, hour, minute, zone) {
    var guess = new Date(day.getFullYear(), day.getMonth(), day.getDate(), hour, minute, 0, 0).getTime();
    for (var i = 0; i < 3; i++) {
      var got = wallTimeParts(guess, zone);
      if (!got) { return guess; }
      var diff = Date.UTC(got.y, got.mo, got.d, got.h, got.mi) - Date.UTC(day.getFullYear(), day.getMonth(), day.getDate(), hour, minute);
      if (!diff) { break; }
      guess -= diff;
    }
    return guess;
  }

  // "Resets at 5pm (America/New_York)" or "resets at 3am": the next matching
  // wall-clock time, in the named zone when the message names one.
  function resetFromText(text) {
    var match = /resets?(?:\s+at)?\s+(\d{1,2})(?::(\d{2}))?\s*(am|pm)(?:\s*\(([^)]+)\))?/i.exec(String(text || ''));
    if (!match) { return null; }
    var hour = (parseInt(match[1], 10) % 12) + (/pm/i.test(match[3]) ? 12 : 0);
    var minute = match[2] ? parseInt(match[2], 10) : 0;
    var zone = match[4] || '';
    var now = Date.now();
    var today = new Date();
    for (var day = 0; day <= 1; day++) {
      var at = epochForWall(new Date(today.getFullYear(), today.getMonth(), today.getDate() + day), hour, minute, zone);
      if (at > now + 60000) { return Math.floor(at / 1000); }
    }
    return null;
  }

  function openQuotaWake() {
    var d = api.detail() || {};
    api.getJson('/quota.php?' + api.qs({ session: session })).then(function (data) {
      var at = earliestReset(data, d.agent || 'claude');
      if (at === null) { at = resetFromText(api.quotaText()); }
      openSheet('sess-info');
      openWakeForm(at === null ? null : Math.ceil((at + 60) / 60) * 60);
    }).catch(function () {
      openSheet('sess-info');
      var at = resetFromText(api.quotaText());
      openWakeForm(at === null ? null : Math.ceil((at + 60) / 60) * 60);
    });
  }

  // The conversation's pending wake-ups: the list under the schedule form and
  // the clock chip in the footer, which stays visible with the sheet closed.
  // A pending wake-up replaces the schedule actions: the footer chip (and the
  // sheet's own list) is where it is read or cancelled, so the quota note and
  // the flow band stop offering another one.
  var scheduledWakes = 0;
  function scheduledWakeCount() { return scheduledWakes; }
  api.scheduledWakeCount = scheduledWakeCount;

  function renderWakeChip(res) {
    var chip = $('sess-wake-chip');
    scheduledWakes = res && res.ok && typeof res.count === 'number' ? res.count : 0;
    if (api.refreshQuotaWake) { api.refreshQuotaWake(); }
    var info = $('sess-info');
    if (info && info.open && api.detail()) { buildInfo(api.detail()); }
    if (!chip) { return; }
    if (!scheduledWakes) { chip.hidden = true; return; }
    var text = scheduledWakes === 1 ? 'Wake-up scheduled' : scheduledWakes + ' wake-ups scheduled';
    if (res.next_at) { text += ' · next ' + new Date(res.next_at * 1000).toLocaleString([], { dateStyle: 'medium', timeStyle: 'short' }); }
    $('sess-wake-chip-text').textContent = text;
    chip.title = text + ' — tap for the list';
    chip.hidden = false;
    api.sizeFooter();
  }

  var wakeToken = 0;
  function loadWakes() {
    var box = $('sess-wakes');
    var d = api.detail();
    if (!d || !d.agent_session_id) { renderWakeChip(null); return; }
    var token = ++wakeToken;
    api.getJson('/wakes?' + api.qs({ session: session, compact: 1 })).then(function (res) {
      if (token !== wakeToken) { return; }
      renderWakeChip(res);
      if (!box || window.UiWakes.editing(box)) { return; }
      if (res && res.ok) {
        box.innerHTML = res.wakes_html;
        window.UiWakes.localize(box);
      } else {
        box.innerHTML = '<p class="ui-muted ui-small"></p>';
        box.firstChild.textContent = (res && res.message) || 'Could not load wake-ups';
      }
    }).catch(function () {
      if (token !== wakeToken) { return; }
      renderWakeChip(null);
      if (box) { box.innerHTML = '<p class="ui-muted ui-small">Could not load wake-ups</p>'; }
    });
  }

  if ($('sess-wakes')) {
    window.UiWakes.attach($('sess-wakes'), { toast: api.toast, post: api.post, getJson: api.getJson, refresh: loadWakes });
  }

  $('sess-wake-cancel').addEventListener('click', function () { $('sess-wake-form').hidden = true; });

  $('sess-wake-form').addEventListener('submit', function (e) {
    e.preventDefault();
    var when = new Date($('sess-wake-at').value).getTime();
    if (!isFinite(when)) { api.toast('Pick a time', true); return; }
    api.post('/action', { action: 'wake', session: session, at: String(Math.floor(when / 1000)), text: $('sess-wake-text').value }).then(function (res) {
      api.toast(res.message || (res.ok ? 'Scheduled' : 'Failed'), !res.ok);
      if (res.ok) { $('sess-wake-form').hidden = true; loadWakes(); }
    }).catch(function () { api.toast('Network error', true); });
  });

  function loadContinuation() {
    var token = ++continuationToken;
    continuation = { action: 'takeover', why: 'Checking continuation options…' };
    buildInfo(api.detail());
    api.post('/action', { action: 'flow_continuation', session: session }).then(function (res) {
      if (token !== continuationToken || !$('sess-info').hasAttribute('open')) { return; }
      continuation = res && res.ok && (res.action === 'rotate' || res.action === 'takeover') && typeof res.why === 'string' && res.why.trim()
        ? { action: res.action, why: res.why } : { action: 'takeover', why: 'Continuation recommendation is unavailable.' };
      buildInfo(api.detail());
    }).catch(function () {
      if (token !== continuationToken || !$('sess-info').hasAttribute('open')) { return; }
      continuation = { action: 'takeover', why: 'Continuation recommendation is unavailable.' };
      buildInfo(api.detail());
    });
  }

  function continueRotate(d) {
    var token = continuationToken;
    var params = { action: 'flow_continue_rotate', session: session };
    var receiver = d.flow && d.flow.receiver;
    if (receiver && receiver.agent) { params.agent = receiver.agent; }
    if (receiver && receiver.profile) { params.profile = receiver.profile; }
    continuationBusy = true;
    buildInfo(d);
    api.post('/action', params).then(function (res) {
      continuationBusy = false;
      if (res && res.ok && res.redirect && token === continuationToken && $('sess-info').hasAttribute('open')) { window.location.href = res.redirect; return; }
      api.toast((res && res.message) || (res && res.ok ? 'Done' : 'Rotation failed'), !(res && res.ok));
      if ($('sess-info').hasAttribute('open')) { buildInfo(api.detail()); }
    }).catch(function () {
      continuationBusy = false;
      api.toast('Network error', true);
      if ($('sess-info').hasAttribute('open')) { buildInfo(api.detail()); }
    });
  }

  // Opens the dashboard's New Session form prefilled to continue this conversation. Nothing is launched here:
  // the source's stored flow decision picks the receiver when it names one, else the session's own agent and account.
  function takeOverInNewSession(d, btn) {
    var agent = d.agent || 'claude';
    var profile = agent === 'claude' && d.profile ? String(d.profile) : '';
    var source = agent + (profile && profile.toLowerCase() !== 'personal' ? ' ' + profile : '') + ' ' + d.agent_session_id;
    btn.disabled = true;
    function go(receiver) {
      var target = receiver && receiver.agent ? receiver.agent : agent;
      var params = { agent: target, workdir: d.workdir || '' };
      var targetProfile = receiver && receiver.agent ? (receiver.profile || '') : profile;
      if (target === 'claude' && targetProfile) { params.profile = targetProfile; }
      // Same agent and account (it has room, or nothing else does): keep the session's own model too.
      var model = d.current_model || d.current_antigravity_model || '';
      if (model && target === agent && String(targetProfile).toLowerCase() === profile.toLowerCase()) { params.model = model; }
      params.prompt = target === 'claude' ? '/takeover ' + source : 'Use the global takeover skill for source ' + source + '.';
      try { window.sessionStorage.setItem('ui-new-prefill', JSON.stringify(params)); } catch (e) { api.toast('Could not open the form', true); btn.disabled = false; return; }
      window.location.href = '/';
    }
    go(d.flow && d.flow.receiver ? d.flow.receiver : null);
  }

  // The JSON twin of the classic dashboard action; a redirect from the server wins over `fallback`.
  function action(params, fallback) {
    api.post('/action', params).then(function (res) {
      if (res.ok && (res.redirect || fallback)) { window.location.href = res.redirect || fallback; return; }
      // The host refuses to archive an unfinished session; confirming resends with a reason kept on the ledger.
      if (!res.ok && res.needs_archive_confirm && !params.force_archive) {
        var reason = window.prompt(res.message + '\n\nArchive anyway? Reason (kept on the ledger):', '');
        if (reason === null) { return; }
        var again = {};
        Object.keys(params).forEach(function (k) { again[k] = params[k]; });
        again.force_archive = reason.trim() === '' ? 'Confirmed on the dashboard' : reason.trim();
        action(again, fallback);
        return;
      }
      api.toast(res.message || (res.ok ? 'Done' : 'Failed'), !res.ok);
    }).catch(function () { api.toast('Network error', true); });
  }

  // ---- files: todo, plan/handoff, uploads ----
  function b64text(b64) {
    var bin = window.atob(b64);
    try { return decodeURIComponent(window.escape(bin)); } catch (e) { return bin; }
  }

  $('sess-todo-file').addEventListener('click', function () {
    var btn = this;
    btn.disabled = true;
    api.getJson('/session_todo_file.php?' + api.qs({ session: session })).then(function (res) {
      btn.disabled = false;
      if (!res.ok) { api.toast(res.message || 'Could not load the todo file', true); return; }
      fullscreen('todo', b64text(res.data));
    }).catch(function () { btn.disabled = false; api.toast('Network error', true); });
  });

  function loadPlanFiles() {
    return api.getJson('/session_plan_files.php?' + api.qs({ session: session })).then(function (res) {
      var el = $('sess-plan-files');
      if (!res.ok) { el.innerHTML = '<p class="ui-muted ui-small">Could not load plan files.</p>'; return; }
      el.innerHTML = (res.files || []).length
        ? '<h3 class="ui-subtitle">Plan and handoff files</h3>' + res.files.map(function (f) {
          return '<div class="sess-file-row"><a href="/session_plan_file.php?' + api.qs({ session: session, filename: f.name }) + '" target="_blank" rel="noopener">' + esc(f.name) + '</a><span class="ui-muted ui-small">' + esc(api.fileSize(f.size)) + '</span></div>';
        }).join('')
        : '<p class="ui-muted ui-small">No plan or handoff files found.</p>';
    }).catch(function () {});
  }

  function loadUploads() {
    return api.getJson('/uploaded_files.php?' + api.qs({ session: session })).then(function (res) {
      var files = res && res.ok ? (res.files || []) : [];
      $('sess-uploads-clear').hidden = files.length === 0;
      $('sess-upload-total').textContent = files.length ? api.fileSize(res.total_size || 0) : '';
      $('sess-uploads').innerHTML = files.length ? files.map(function (f) {
        return '<div class="sess-file-row"><a href="/uploaded_file_view.php?' + api.qs({ session: session, filename: f.name }) + '" target="_blank" rel="noopener">' + esc(f.name) + '</a>'
          + '<span class="ui-row"><span class="ui-muted ui-small">' + esc(api.fileSize(f.size)) + '</span>'
          + '<button type="button" class="ui-icon-btn" data-del="' + esc(f.name) + '" aria-label="Delete ' + esc(f.name) + '">&times;</button></span></div>';
      }).join('') : '<p class="ui-muted ui-small">No uploaded files.</p>';
    }).catch(function () {});
  }
  api.refreshFiles = function () { if ($('sess-info').hasAttribute('open')) { loadUploads(); } };

  $('sess-uploads').addEventListener('click', function (e) {
    var b = closest(e.target, '[data-del]');
    if (!b) { return; }
    b.disabled = true;
    api.post('/delete_uploaded_file.php', { session: session, filename: b.getAttribute('data-del') }).then(function (res) {
      if (!res.ok) { api.toast(res.message || 'Could not delete', true); }
      loadUploads();
    });
  });
  $('sess-uploads-clear').addEventListener('click', function () {
    if (!window.confirm('Delete all uploaded files for this session?')) { return; }
    api.post('/delete_all_uploaded_files.php', { session: session }).then(function (res) {
      if (!res.ok) { api.toast(res.message || 'Could not delete', true); }
      loadUploads();
    });
  });

  // ---- view options ----
  function applyViewOptions() {
    document.body.classList.toggle('sess-hide-reasoning', !api.prefs.reasoning);
    document.body.classList.toggle('sess-hide-subagent', !api.prefs.subagent);
    document.body.classList.toggle('sess-wrap-code', api.prefs.wrapCode);
  }
  function syncOptions() {
    $('sess-opt-reasoning').checked = api.prefs.reasoning;
    $('sess-opt-subagent').checked = api.prefs.subagent;
    $('sess-opt-confirm').checked = api.prefs.confirm;
    $('sess-opt-wrapcode').checked = api.prefs.wrapCode;
    $('sess-opt-poll').value = String(api.prefs.pollMs);
  }
  $('sess-opt-reasoning').addEventListener('change', function () {
    api.prefs.reasoning = this.checked;
    api.save('v2s-reasoning', this.checked ? '1' : '0');
    applyViewOptions();
    // Reasoning is only sent by the host agent when asked for, so the transcript is fetched again.
    api.reload();
  });
  $('sess-opt-subagent').addEventListener('change', function () {
    api.prefs.subagent = this.checked; api.save('v2s-subagent', this.checked ? '1' : '0'); applyViewOptions();
  });
  $('sess-opt-wrapcode').addEventListener('change', function () {
    api.prefs.wrapCode = this.checked; api.save('v2s-wrapcode', this.checked ? '1' : '0'); applyViewOptions();
  });
  $('sess-opt-confirm').addEventListener('change', function () {
    api.prefs.confirm = this.checked; api.save('v2s-confirm', this.checked ? '1' : '0');
  });
  $('sess-opt-poll').addEventListener('change', function () {
    api.prefs.pollMs = parseInt(this.value, 10) || 3000; api.save('v2-poll', String(api.prefs.pollMs)); api.schedule();
  });

  // ======================================================================
  // search
  // ======================================================================

  var searchInput = $('sess-search-input');
  var results = $('sess-search-results');
  var searchTimer = null;
  var searchAbort = null;

  function highlight(snippet, query) {
    var lower = snippet.toLowerCase();
    var q = query.toLowerCase();
    var out = '';
    var i = 0;
    var at;
    while (q && (at = lower.indexOf(q, i)) !== -1) {
      out += esc(snippet.slice(i, at)) + '<mark>' + esc(snippet.slice(at, at + q.length)) + '</mark>';
      i = at + q.length;
    }

    return out + esc(snippet.slice(i));
  }

  function scope() {
    return document.querySelector('input[name="sess-scope"]:checked').value;
  }

  function renderHits(data, query) {
    if (!data || !data.ok) { results.innerHTML = '<p class="ui-muted ui-center">' + esc((data && data.message) || 'Search failed') + '</p>'; return; }
    if (scope() === 'session') {
      var matches = data.matches || [];
      results.innerHTML = matches.length ? matches.map(function (m) {
        return '<button type="button" class="sess-hit" data-line="' + m.line + '"><b>' + esc(m.role === 'user' ? 'You' : 'Agent') + ' · ' + esc(api.relTime(m.timestamp ? new Date(m.timestamp * 1000).toISOString() : '')) + '</b>'
          + '<span class="ui-result-snippet">' + highlight(String(m.snippet || ''), query) + '</span></button>';
      }).join('') : '<p class="ui-muted ui-center">No matches</p>';

      return;
    }
    var rows = data.results || [];
    results.innerHTML = rows.length ? rows.map(function (r) {
      var first = r.matches[0].line;
      var url = r.session_name
        ? '/session?session=' + encodeURIComponent(r.session_name) + '&jump_line=' + encodeURIComponent(first)
        : '/archived-session?agent_session_id=' + encodeURIComponent(r.agent_session_id) + '&jump_line=' + encodeURIComponent(first);
      return '<a class="sess-hit" href="' + url + '"><b>' + esc(r.title) + (r.session_name ? ' · live' : '') + '</b>'
        + r.matches.map(function (m) { return '<span class="ui-result-snippet">' + highlight(String(m.snippet || ''), query) + '</span>'; }).join('') + '</a>';
    }).join('') : '<p class="ui-muted ui-center">No matches</p>';
  }

  function runSearch() {
    var query = searchInput.value.trim();
    clearTimeout(searchTimer);
    if (searchAbort) { searchAbort.abort(); }
    if (!query) { results.innerHTML = ''; return; }
    searchTimer = setTimeout(function () {
      searchAbort = typeof AbortController === 'function' ? new AbortController() : null;
      results.innerHTML = '<p class="ui-muted ui-center">Searching…</p>';
      var url = scope() === 'session' ? '/session_search.php?' + api.qs({ session: session, q: query }) : '/search_sessions.php?' + api.qs({ q: query });
      api.getJson(url, searchAbort ? searchAbort.signal : undefined).then(function (data) { renderHits(data, query); })
        .catch(function (err) { if (!err || err.name !== 'AbortError') { results.innerHTML = '<p class="ui-muted ui-center">Network error</p>'; } });
    }, 300);
  }
  searchInput.addEventListener('input', runSearch);
  Array.prototype.forEach.call(document.querySelectorAll('input[name="sess-scope"]'), function (r) { r.addEventListener('change', runSearch); });
  results.addEventListener('click', function (e) {
    var hit = closest(e.target, 'button[data-line]');
    if (!hit) { return; }
    $('sess-search').close();
    api.jumpTo(parseInt(hit.getAttribute('data-line'), 10));
  });

  // ======================================================================
  // viewers
  // ======================================================================

  var viewer = $('sess-viewer');
  var stage = $('sess-viewer-stage');
  var vimg = $('sess-viewer-img');

  // Covers the footer and every sheet; pinching is the browser's own zoom, tapping toggles fit / natural size.
  function viewImage(src) {
    stage.classList.remove('is-full');
    vimg.src = src;
    $('sess-viewer-open').href = src;
    viewer.hidden = false;
    document.body.style.overflow = 'hidden';
  }
  function closeViewer() {
    viewer.hidden = true;
    vimg.removeAttribute('src');
    document.body.style.overflow = '';
  }
  vimg.addEventListener('click', function () { stage.classList.toggle('is-full'); });
  $('sess-viewer-close').addEventListener('click', closeViewer);

  document.addEventListener('keydown', function (e) {
    if (e.key !== 'Escape' || viewer.hidden) { return; }
    closeViewer();
  });

  // ======================================================================
  // sessions popup (replaces the classic sidebar list) and usage popup
  // ======================================================================

  var sessionsList = window.UiSessionList.mount(api, session, openSheet);

  function loadQuota() {
    var box = $('sess-quota-body');
    box.innerHTML = '<p class="ui-muted ui-center">Loading…</p>';
    api.getJson('/quota.php?' + api.qs({ session: session })).then(function (data) {
      var d = api.detail();
      var pct = data && data.context && typeof data.context.pct === 'number' ? data.context.pct : d.context_used_percentage;
      var ctx = typeof pct === 'number' && isFinite(pct) ? '<p class="sess-ctx">This session has used <b>' + Math.round(pct) + '%</b> of its context.</p>' : '';
      box.innerHTML = ctx + window.UiQuota.render(data, { first: d.agent || 'claude' });
    }).catch(function () { box.innerHTML = '<p class="ui-muted ui-center">Could not load usage.</p>'; });
  }

  // ======================================================================
  // opening sheets
  // ======================================================================

  function openSheet(id) {
    var dlg = $(id);
    if (id === 'sess-controls') { buildControls(api.detail()); }
    if (id === 'sess-info') { buildInfo(api.detail()); syncOptions(); loadPlanFiles(); loadUploads(); loadWakes(); }
    if (id === 'sess-sessions') { sessionsList.open(); }
    if (id === 'sess-quota') { loadQuota(); }
    if (id === 'sess-search') { setTimeout(function () { searchInput.focus(); }, 50); }
    if (!dlg.open) {
      dlg.showModal();
      if (id === 'sess-info' && api.detail().agent_session_id) { loadContinuation(); }
    }
  }

  api.controlsSummary = controlsSummary;
  api.openSheet = openSheet;
  api.viewImage = viewImage;
  api.openQuotaWake = openQuotaWake;
  // Header readout: usage windows change slowly, so they are fetched rarely; context rides on every detail poll.
  var miniEl = $('sess-mini');
  var miniQuota = null;
  function renderMini(d) {
    var pct = d.context_used_percentage;
    if (miniQuota && miniQuota.context && typeof miniQuota.context.pct === 'number' && pct === undefined) { pct = miniQuota.context.pct; }
    var html = miniQuota ? window.UiQuota.mini(miniQuota, d.agent || 'claude', d.profile, pct) : '';
    // Context comes with the detail poll, so it shows before or without a quota reading.
    if (!miniQuota) { html = window.UiQuota.mini({}, d.agent || 'claude', d.profile, pct); }
    // This is the only way to the usage popup, so with no readout it shows an icon instead.
    var shown = html || '\u23F1';
    if (miniEl.innerHTML !== shown) { miniEl.innerHTML = shown; }
    miniEl.classList.toggle('is-empty', html === '');
  }
  // The earliest reset among this account's windows that are 5% or less from
  // full: enough to offer a wake-up before the agent actually runs dry.
  function quotaLowReset() {
    var d = api.detail() || {};
    var groups = miniQuota && miniQuota.agents ? miniQuota.agents : null;
    var entry = groups ? (groups[d.agent || 'claude'] || groups.claude) : null;
    var buckets = entry && entry.quota ? entry.quota : null;
    if (!buckets) { return null; }
    var now = Math.floor(Date.now() / 1000);
    var best = null;
    Object.keys(buckets).forEach(function (key) {
      var bucket = buckets[key];
      if (!bucket || typeof bucket.pct !== 'number' || bucket.pct < 95) { return; }
      if (typeof bucket.resets_at !== 'number' || bucket.resets_at <= now) { return; }
      if (best === null || bucket.resets_at < best) { best = bucket.resets_at; }
    });
    return best;
  }
  api.quotaLowReset = quotaLowReset;

  function loadMini() {
    api.getJson('/quota.php?' + api.qs({ session: session })).then(function (data) {
      miniQuota = data;
      renderMini(api.detail());
      if (api.refreshQuotaWake) { api.refreshQuotaWake(); }
    }).catch(function () {});
  }
  api.reloadQuota = loadMini;
  api.reloadWakes = loadWakes;
  api.onDetail = renderMini;
  loadMini();
  loadWakes();
  setInterval(function () { if (!document.hidden) { loadMini(); } }, 300000);

  controlsSummary(api.detail());
}());
