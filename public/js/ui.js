/* Sessioneer dashboard. Plain ES5 on purpose (see CLAUDE.md): no build
   step, and mobile Safari is the browser that matters. The server renders
   every card; this file wires tabs, filters, polling and the actions. */
(function () {
  'use strict';

  var app = document.getElementById('ui-app');
  if (!app) { return; }

  var csrf = app.getAttribute('data-csrf');
  var sessionsEl = document.getElementById('ui-sessions');
  var bareEl = document.getElementById('ui-bare');

  // ---- storage (a private-mode Safari throws on access) ----
  // Keys keep their pre-rename "v2-" names so saved preferences carry over.
  function load(key, fallback) {
    try { var v = localStorage.getItem(key); return v === null ? fallback : v; } catch (e) { return fallback; }
  }
  function save(key, value) {
    try { localStorage.setItem(key, value); } catch (e) {}
  }

  var state = {
    filter: 'all',
    pollMs: parseInt(load('v2-poll', '3000'), 10) || 3000,
    showWorkers: load('v2-show-workers', '0') === '1',
    hideIdle: load('v2-hide-idle', '0') === '1',
    counts: null
  };

  // ---- helpers ----
  function $(sel, root) { return (root || document).querySelector(sel); }
  function $all(sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); }
  function closest(el, sel) {
    while (el && el.nodeType === 1) {
      if (el.matches(sel)) { return el; }
      el = el.parentNode;
    }
    return null;
  }
  function esc(s) {
    return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
  }

  var toastTimer = null;
  function toast(message, bad) {
    var el = document.getElementById('ui-toast');
    // An open sheet is a modal dialog in the browser's top layer, which paints over everything outside it.
    var sheet = document.querySelector('dialog[open]');
    var home = sheet || document.body;
    if (el.parentNode !== home) { home.appendChild(el); }
    el.textContent = message;
    el.className = 'ui-toast' + (bad ? ' is-bad' : '');
    el.hidden = false;
    clearTimeout(toastTimer);
    toastTimer = setTimeout(function () { el.hidden = true; }, bad ? 6000 : 3000);
  }

  function postJson(url, params) {
    var body = new URLSearchParams();
    body.append('csrf_token', csrf);
    Object.keys(params).forEach(function (k) { body.append(k, params[k]); });
    return fetch(url, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: body.toString()
    }).then(function (r) {
      return r.json().catch(function () { return { ok: false, message: 'Unexpected response (' + r.status + ')' }; });
    });
  }

  // One path for every dashboard action: show the outcome, follow a redirect, refresh the list.
  function runAction(params, doneMessage) {
    return postJson('/action', params).then(function (res) {
      if (res.ok && res.redirect) {
        if (res.notice) { try { sessionStorage.setItem('v2-notice', res.notice); } catch (e) {} }
        window.location.href = res.redirect; return res; }
      toast(res.ok ? (res.message || doneMessage || 'Done') : (res.message || 'Failed'), !res.ok);
      if (res.ok) { poll(); }
      return res;
    }).catch(function () { toast('Network error', true); });
  }

  // ---- tabs ----
  function showTab(name) {
    $all('.ui-panel').forEach(function (p) { p.hidden = p.getAttribute('data-panel') !== name; });
    $all('.ui-tab').forEach(function (t) { t.classList.toggle('is-on', t.getAttribute('data-tab') === name); });
    var fab = document.getElementById('ui-new');
    if (fab) { fab.hidden = name !== 'sessions'; }
    window.scrollTo(0, 0);
    if (name === 'archived' && !archivedState.loaded) { loadArchivedPage(true); }
    if (name === 'status') { loadQuota(); loadHealth(); }
    if (name === 'search') { document.getElementById('ui-search-input').focus(); }
  }

  // ---- filters + counts ----
  // The agent and profile choice is shared with the session popup (same
  // localStorage keys), so picking Work here narrows the popup there too.
  var FILTER_AGENT_KEY = 'sessioneer-sessions-agent-filter';
  var FILTER_PROFILE_KEY = 'sessioneer-sessions-profile-filter';

  function filterChoice(key) { try { return window.localStorage.getItem(key) || ''; } catch (e) { return ''; } }
  function saveFilterChoice(key, value) { try { window.localStorage.setItem(key, value); } catch (e) {} }

  function filterValues(rows) {
    var agents = {};
    var profiles = {};
    rows.forEach(function (row) {
      var agent = row.getAttribute('data-agent') || '';
      var profile = row.getAttribute('data-profile') || '';
      if (agent) { agents[agent] = row.getAttribute('data-agent-label') || agent; }
      if (profile) { profiles[profile] = row.getAttribute('data-profile-label') || profile; }
    });
    return { agents: agents, profiles: profiles };
  }

  function fillFilterSelect(select, values, allLabel) {
    var chosen = filterChoice(select.getAttribute('data-key'));
    if (chosen && !values[chosen]) { values[chosen] = chosen; }
    var keys = Object.keys(values).sort();
    var sig = keys.join('|');
    if (select.getAttribute('data-options') !== sig) {
      select.innerHTML = '';
      select.appendChild(new Option(allLabel, ''));
      keys.forEach(function (k) { select.appendChild(new Option(values[k], k)); });
      select.setAttribute('data-options', sig);
    }
    select.value = chosen;
    return chosen;
  }

  function syncFilterGroup(group, values) {
    fillFilterSelect(group.agent, values.agents, 'All agents');
    fillFilterSelect(group.profile, values.profiles, 'All profiles');
  }

  var filterGroups = {
    dashboard: { agent: document.getElementById('ui-agent-filter'), profile: document.getElementById('ui-profile-filter') },
    archived: { agent: document.getElementById('ui-archived-agent-filter'), profile: document.getElementById('ui-archived-profile-filter') }
  };
  filterGroups.dashboard.agent.setAttribute('data-key', FILTER_AGENT_KEY);
  filterGroups.dashboard.profile.setAttribute('data-key', FILTER_PROFILE_KEY);
  filterGroups.archived.agent.setAttribute('data-key', FILTER_AGENT_KEY);
  filterGroups.archived.profile.setAttribute('data-key', FILTER_PROFILE_KEY);

  function applyFilters() {
    var visible = 0;
    var agentChoice = filterGroups.dashboard.agent.value;
    var profileChoice = filterGroups.dashboard.profile.value;
    $all('.ui-card', sessionsEl).forEach(function (card) {
      var status = card.getAttribute('data-status');
      var selectedTag = document.getElementById('ui-tag-filter').value;
      var hide = (selectedTag && (card.getAttribute('data-tags') || '').split(',').indexOf(selectedTag) === -1)
        || (state.filter !== 'all' && status !== state.filter)
        || (agentChoice && (card.getAttribute('data-agent') || '') !== agentChoice)
        || (profileChoice && (card.getAttribute('data-profile') || '') !== profileChoice)
        || (!state.showWorkers && card.getAttribute('data-kind') === 'worker')
        || (state.hideIdle && status === 'idle' && card.getAttribute('data-starred') !== '1');
      card.hidden = hide;
      if (!hide) { visible++; }
    });
    var hasCards = sessionsEl.querySelector('.ui-card') !== null;
    document.getElementById('ui-filter-empty').hidden = !hasCards || visible > 0;
    $all('.ui-filter').forEach(function (b) { b.classList.toggle('is-on', b.getAttribute('data-filter') === state.filter); });
  }

  function refreshTags() {
    var select = document.getElementById('ui-tag-filter');
    var chosen = select.value;
    var tags = [];
    $all('.ui-card[data-tags]', sessionsEl).forEach(function (card) {
      (card.getAttribute('data-tags') || '').split(',').forEach(function (tag) {
        if (tag && tags.indexOf(tag) === -1) { tags.push(tag); }
      });
    });
    if (chosen && tags.indexOf(chosen) === -1) { tags.push(chosen); }
    tags.sort();
    select.textContent = '';
    var all = document.createElement('option');
    all.value = ''; all.textContent = 'All tags'; select.appendChild(all);
    tags.forEach(function (tag) { var option = document.createElement('option'); option.value = tag; option.textContent = tag; select.appendChild(option); });
    select.value = chosen;
  }
  document.getElementById('ui-tag-filter').addEventListener('change', applyFilters);

  function refreshFilterOptions() {
    syncFilterGroup(filterGroups.dashboard, filterValues($all('.ui-card', sessionsEl)));
  }

  function onFilterChange(key, value) {
    saveFilterChoice(key, value);
    syncFilterGroup(filterGroups.dashboard, filterValues($all('.ui-card', sessionsEl)));
    applyFilters();
    syncFilterGroup(filterGroups.archived, archivedFacets);
    if (archivedState.loaded) { loadArchivedPage(true); }
  }
  filterGroups.dashboard.agent.addEventListener('change', function () { onFilterChange(FILTER_AGENT_KEY, this.value); });
  filterGroups.dashboard.profile.addEventListener('change', function () { onFilterChange(FILTER_PROFILE_KEY, this.value); });
  filterGroups.archived.agent.addEventListener('change', function () { onFilterChange(FILTER_AGENT_KEY, this.value); });
  filterGroups.archived.profile.addEventListener('change', function () { onFilterChange(FILTER_PROFILE_KEY, this.value); });

  function applyCounts(c) {
    state.counts = c;
    ['all:total', 'blocked:blocked', 'working:working', 'idle:idle'].forEach(function (pair) {
      var p = pair.split(':');
      document.getElementById('ui-n-' + p[0]).textContent = c[p[1]];
    });
    var badge = document.getElementById('ui-tab-badge');
    badge.hidden = c.blocked === 0;
    badge.textContent = c.blocked;
    var sub = c.total + (c.total === 1 ? ' session' : ' sessions');
    if (c.blocked) { sub += ' · ' + c.blocked + ' need' + (c.blocked === 1 ? 's' : '') + ' input'; }
    document.getElementById('ui-subtitle').textContent = sub;
    document.title = (c.blocked ? '(' + c.blocked + ') ' : '') + 'Sessioneer';
  }

  // ---- polling ----
  var lastHtml = '';
  var timer = null;
  var inFlight = false;

  function poll() {
    if (inFlight || document.hidden) { return Promise.resolve(); }
    inFlight = true;
    return fetch('/fragment', { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (data) {
        inFlight = false;
        if (!data || !data.ok) { return; }
        applyCounts(data.counts);
        // An open menu, a band with a request in flight, or a band error still being read would be
        // destroyed by the swap (ui-flow.js removes its error after a few seconds, so the list resumes).
        var key = data.sessions_html + '\u0000' + data.bare_html;
        if (key === lastHtml || sessionsEl.querySelector('.ui-menu[open], .ui-flow-error, [data-flow-host][data-busy]')) { return; }
        lastHtml = key;
        sessionsEl.innerHTML = data.sessions_html;
        bareEl.innerHTML = data.bare_html;
        refreshTags();
        refreshFilterOptions();
        applyFilters();
      })
      .catch(function () { inFlight = false; });
  }

  function startPolling() {
    clearInterval(timer);
    timer = setInterval(poll, state.pollMs);
  }

  document.addEventListener('visibilitychange', function () {
    if (!document.hidden) { poll(); loadWakes(); }
  });

  // ---- scheduled wake-ups: fetched after load, never part of the card fragment ----
  function loadWakes() {
    var fold = document.getElementById('ui-wakes');
    if (!fold) { return; }
    var n = document.getElementById('ui-wakes-n');
    var body = document.getElementById('ui-wakes-body');
    function fail(message) {
      fold.hidden = false;
      n.textContent = '!';
      body.innerHTML = '';
      var p = document.createElement('p');
      p.className = 'ui-muted ui-small';
      p.textContent = message || 'Could not load wake-ups';
      body.appendChild(p);
    }
    fetch('/wakes', { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (res) {
      if (!res.ok) { fail(res.message); return; }
      if (!res.count) { fold.hidden = true; return; }
      fold.hidden = false;
      n.textContent = String(res.count);
      body.innerHTML = res.wakes_html;
      window.UiWakes.localize(body);
    }).catch(function () { fail(''); });
  }
  if (window.UiWakes && document.getElementById('ui-wakes')) {
    window.UiWakes.attach(document.getElementById('ui-wakes-body'), {
      toast: toast,
      post: postJson,
      getJson: function (url) { return fetch(url, { credentials: 'same-origin' }).then(function (r) { return r.json(); }); },
      refresh: loadWakes
    });
    loadWakes();
    setInterval(function () { if (!document.hidden) { loadWakes(); } }, 60000);
  }

  // ---- click delegation ----
  document.addEventListener('click', function (e) {
    var open = $all('.ui-menu[open]');
    open.forEach(function (m) { if (!m.contains(e.target)) { m.removeAttribute('open'); } });

    var el = closest(e.target, '[data-act]');
    var card = closest(e.target, '[data-session]');
    var name = card ? card.getAttribute('data-session') : null;

    if (closest(e.target, '[data-filter]')) {
      state.filter = closest(e.target, '[data-filter]').getAttribute('data-filter');
      applyFilters();
      return;
    }
    if (closest(e.target, '[data-tab]')) { showTab(closest(e.target, '[data-tab]').getAttribute('data-tab')); return; }
    if (closest(e.target, '[data-close]')) { closest(e.target, 'dialog').close(); return; }
    if (!el) { return; }

    switch (el.getAttribute('data-act')) {
      case 'star':
        var on = card.getAttribute('data-starred') !== '1';
        postJson('/session_star.php', { session: name, starred: on ? '1' : '0' }).then(function (res) {
          if (!res.ok) { toast(res.message || 'Could not star', true); return; }
          card.setAttribute('data-starred', on ? '1' : '0');
          el.classList.toggle('is-on', on);
          el.setAttribute('aria-pressed', on ? 'true' : 'false');
          el.innerHTML = on ? '&#9733;' : '&#9734;';
          lastHtml = '';
          applyFilters();
        });
        break;
      case 'rename':
        var title = window.prompt('Session name (empty clears it):', el.getAttribute('data-title'));
        if (title === null) { break; }
        postJson('/session_rename.php', { session: name, title: title }).then(function (res) {
          toast(res.ok ? 'Renamed' : (res.message || 'Rename failed'), !res.ok);
          if (res.ok) { lastHtml = ''; poll(); }
        });
        break;
      case 'switch':
        if (window.confirm('Take over ' + name + ' as a headless session? The conversation continues; the terminal process is stopped.')) {
          runAction({ action: 'switch_runtime', session: name, runtime: 'headless' });
        }
        break;
      case 'take-over':
        if (!window.confirm('Take over process ' + el.getAttribute('data-pid') + ' as a headless session? The terminal process is stopped.')) { break; }
        el.disabled = true;
        postJson('/action', { action: 'take_over', pid: el.getAttribute('data-pid') }).then(function (res) {
          el.disabled = false;
          if (res.ok && res.needs_choice) { openTakeOverPicker(res); return; }
          if (res.ok && res.redirect) { window.location.href = res.redirect; return; }
          toast(res.ok ? (res.message || 'Done') : (res.message || 'Failed'), !res.ok);
          if (res.ok) { poll(); }
        }).catch(function () { el.disabled = false; toast('Network error', true); });
        break;
      case 'kill':
        if (window.confirm('Kill session ' + name + '?')) { runAction({ action: 'kill', session: name }, 'Session killed'); }
        break;
      case 'kill-bare':
        if (window.confirm('Kill process ' + el.getAttribute('data-pid') + '?')) { runAction({ action: 'kill_bare', pid: el.getAttribute('data-pid') }, 'Process killed'); }
        break;
      case 'answer':
        el.disabled = true;
        postJson('/answer_prompt.php', { session: name, option: el.getAttribute('data-option'), expected_label: el.getAttribute('data-label') }).then(function (res) {
          el.disabled = false;
          toast(res.ok ? 'Answered' : (res.message || 'Could not answer'), !res.ok);
          if (res.ok) { lastHtml = ''; poll(); }
        }).catch(function () { el.disabled = false; toast('Network error', true); });
        break;
      case 'install-hook':
        runAction({ action: 'install_hook' }).then(function (res) { if (res && res.ok) { el.parentNode.hidden = true; } });
        break;
      case 'cleanup':
        if (window.confirm('Kill all tracked sessions inactive for more than 12h?')) { runAction({ action: 'cleanup' }); }
        break;
      case 'push-interval':
        runAction({ action: 'set_push_timer_interval', seconds: document.getElementById('ui-push-interval').value });
        break;
      case 'resume':
        var p = { action: 'resume', agent_session_id: el.getAttribute('data-id'), workdir: el.getAttribute('data-workdir') };
        if (el.getAttribute('data-profile')) { p.profile = el.getAttribute('data-profile'); }
        el.disabled = true;
        runAction(p).then(function () { el.disabled = false; });
        break;
    }
  });

  // ---- take-over picker: nothing was stopped yet; a human picks which conversation the process was running ----
  var takeDialog = document.getElementById('ui-takeover-dialog');
  var takeSel = document.getElementById('ui-takeover-select');
  var takeCtx = null;
  function openTakeOverPicker(res) {
    takeCtx = res;
    while (takeSel.options.length) { takeSel.remove(0); }
    (res.candidates || []).forEach(function (c) {
      var o = document.createElement('option');
      o.value = c.agent_session_id;
      o.textContent = (c.title || c.agent_session_id) + (c.last_activity ? ' - ' + new Date(c.last_activity * 1000).toLocaleString() : '');
      if (c.agent_session_id === res.suggested_agent_session_id) { o.selected = true; }
      takeSel.appendChild(o);
    });
    document.getElementById('ui-takeover-none').hidden = takeSel.options.length > 0;
    document.getElementById('ui-takeover-go').disabled = takeSel.options.length === 0;
    takeDialog.showModal();
  }
  document.getElementById('ui-takeover-go').addEventListener('click', function () {
    takeDialog.close();
    runAction({ action: 'take_over_confirm', pid: takeCtx.pid, workdir: takeCtx.workdir, agent_session_id: takeSel.value });
  });

  // ---- search ----
  var searchInput = document.getElementById('ui-search-input');
  var searchResults = document.getElementById('ui-search-results');
  var searchTimer = null;
  var searchAbort = null;

  function highlight(snippet, query) {
    var lower = snippet.toLowerCase(), q = query.toLowerCase(), out = '', i = 0, at;
    while (q && (at = lower.indexOf(q, i)) !== -1) {
      out += esc(snippet.slice(i, at)) + '<mark>' + esc(snippet.slice(at, at + q.length)) + '</mark>';
      i = at + q.length;
    }
    return out + esc(snippet.slice(i));
  }

  function renderResults(results, query) {
    if (!results || results.length === 0) {
      searchResults.innerHTML = '<div class="ui-empty"><p class="ui-empty-title">No matches</p></div>';
      return;
    }
    searchResults.innerHTML = results.map(function (r) {
      var first = r.matches[0].line;
      var url = r.session_name
        ? '/session?session=' + encodeURIComponent(r.session_name) + '&jump_line=' + encodeURIComponent(first)
        : '/archived-session?agent_session_id=' + encodeURIComponent(r.agent_session_id) + '&jump_line=' + encodeURIComponent(first);
      var snippets = r.matches.map(function (m) {
        return '<p class="ui-result-snippet">' + highlight(String(m.snippet || ''), query) + '</p>';
      }).join('');
      var action = r.session_name
        ? '<button type="button" class="ui-btn" data-act="kill-search" data-session-name="' + esc(r.session_name) + '">Archive</button>'
        : (r.cwd ? '<button type="button" class="ui-btn" data-act="resume" data-id="' + esc(r.agent_session_id) + '" data-workdir="' + esc(r.cwd) + '" data-profile="' + esc(r.profile || '') + '">Unarchive</button>' : '');
      return '<article class="ui-card ui-card-flat" data-session-result><div class="ui-card-main">'
        + '<a class="ui-title ui-link-cover" href="' + url + '">' + esc(r.title) + '</a>'
        + (r.session_name ? '<div class="ui-chips"><span class="ui-chip ui-chip-ok">live</span></div>' : '')
        + snippets + '</div>' + (action ? '<div class="ui-card-actions">' + action + '</div>' : '') + '</article>';
    }).join('');
  }

  searchInput.addEventListener('input', function () {
    var query = searchInput.value.trim();
    clearTimeout(searchTimer);
    if (searchAbort) { searchAbort.abort(); }
    if (query === '') { searchResults.innerHTML = ''; return; }
    searchTimer = setTimeout(function () {
      searchAbort = typeof AbortController === 'function' ? new AbortController() : null;
      searchResults.innerHTML = '<p class="ui-muted ui-center">Searching…</p>';
      fetch('/search_sessions.php?q=' + encodeURIComponent(query), { credentials: 'same-origin', signal: searchAbort ? searchAbort.signal : undefined })
        .then(function (r) { return r.json(); })
        .then(function (data) {
          if (!data || !data.ok) { searchResults.innerHTML = '<p class="ui-muted ui-center">' + esc((data && data.message) || 'Search failed') + '</p>'; return; }
          renderResults(data.results, query);
        })
        .catch(function (err) { if (!err || err.name !== 'AbortError') { searchResults.innerHTML = '<p class="ui-muted ui-center">Network error</p>'; } });
    }, 300);
  });

  // Archive (kill) from a search hit: it lives only inside the results list.
  searchResults.addEventListener('click', function (e) {
    var b = closest(e.target, '[data-act="kill-search"]');
    if (b && window.confirm('Archive session ' + b.getAttribute('data-session-name') + '?')) {
      runAction({ action: 'kill', session: b.getAttribute('data-session-name') }, 'Archived');
    }
  });

  // ---- archived ----
  // One page at a time from the host (100 rows), filtered there too, so the
  // panel never receives or renders thousands of rows it will not show.
  var archivedEl = document.getElementById('ui-archived');
  var archivedFilter = document.getElementById('ui-archived-filter');
  var archivedMore = document.getElementById('ui-archived-more');
  var ARCHIVED_PAGE = 100;
  var archivedState = { loaded: false, loading: false, offset: 0, hasMore: true };
  var archivedFacets = { agents: {}, profiles: {} };

  var archivedToken = 0;

  function loadArchivedPage(reset) {
    if (!reset && (archivedState.loading || !archivedState.hasMore)) { return; }
    // A filter change while a request is in flight supersedes it: only the
    // newest answer may touch the list, or the panel would keep showing rows
    // that no longer match the selects.
    var token = ++archivedToken;
    if (reset) { archivedState.offset = 0; archivedState.hasMore = true; }
    archivedState.loading = true;
    // The shared choice may have been made on another surface before this panel
    // ever loaded, so make sure both selects carry it before reading them.
    syncFilterGroup(filterGroups.archived, archivedFacets);
    var params = [];
    [
      ['limit', ARCHIVED_PAGE], ['offset', archivedState.offset],
      ['agent', filterGroups.archived.agent.value],
      ['profile', filterGroups.archived.profile.value],
      ['q', archivedFilter.value.trim()]
    ].forEach(function (pair) {
      if (pair[1] !== '' && pair[1] !== null) { params.push(pair[0] + '=' + encodeURIComponent(pair[1])); }
    });
    fetch('/archived?' + params.join('&'), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (data) {
        if (token !== archivedToken) { return; }
        archivedState.loading = false;
        if (!data || !data.ok) {
          archivedState.loaded = false;
          archivedEl.innerHTML = '<p class="ui-muted ui-center">' + esc((data && data.message) || 'Failed to load') + '</p>';
          return;
        }
        if (reset || archivedState.offset === 0) { archivedEl.innerHTML = data.archived_html; }
        else { archivedEl.insertAdjacentHTML('beforeend', data.archived_html); }
        archivedState.loaded = true;
        archivedState.offset = data.offset + data.count;
        archivedState.hasMore = !!data.has_more;
        archivedMore.hidden = !data.has_more;
        if (data.facets) {
          archivedFacets = { agents: data.facets.agents || {}, profiles: data.facets.profiles || {} };
          syncFilterGroup(filterGroups.archived, archivedFacets);
        }
      })
      .catch(function () {
        if (token !== archivedToken) { return; }
        archivedState.loading = false;
        archivedState.loaded = false;
        archivedEl.innerHTML = '<p class="ui-muted ui-center">Network error</p>';
      });
  }

  var archivedTimer = null;
  archivedFilter.addEventListener('input', function () {
    clearTimeout(archivedTimer);
    archivedTimer = setTimeout(function () { if (archivedState.loaded) { loadArchivedPage(true); } }, 300);
  });
  archivedMore.addEventListener('click', function () { loadArchivedPage(false); });

  // ---- usage (status tab) ----
  var quotaAt = 0;

  function loadQuota() {
    if (Date.now() - quotaAt < 30000) { return; }
    quotaAt = Date.now();
    var box = document.getElementById('ui-quota');
    fetch('/quota.php', { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (data) { box.innerHTML = UiQuota.render(data); })
      .catch(function () { quotaAt = 0; box.innerHTML = '<span class="ui-muted ui-small">Could not load usage.</span>'; });
  }

  // ---- health (status tab, fetched after first paint) ----
  // health_check is the slowest host-agent call and sits in a fold most visits
  // never open, so the page renders a placeholder and this fills it on demand.
  var healthAt = 0;

  function loadHealth() {
    if (Date.now() - healthAt < 60000) { return; }
    healthAt = Date.now();
    var body = document.getElementById('ui-health-body');
    var chip = document.getElementById('ui-health-chip');
    if (!body) { return; }
    fetch('/status.php', { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (data) {
        if (!data || !data.ok) {
          body.innerHTML = '<p class="ui-muted ui-small">' + esc((data && data.message) || 'Could not load health.') + '</p>';
          if (chip) { chip.className = 'ui-chip ui-chip-warn'; chip.textContent = 'unknown'; }
          return;
        }
        body.innerHTML = data.health_html || '<p class="ui-muted ui-small">No health data.</p>';
        if (chip) {
          chip.className = 'ui-chip ' + (data.has_checks && data.all_ok ? 'ui-chip-ok' : 'ui-chip-warn');
          chip.textContent = !data.has_checks ? 'unknown' : (data.all_ok ? 'all OK' : 'needs attention');
        }
        var fold = document.getElementById('ui-health');
        if (fold && data.has_checks && !data.all_ok) { fold.open = true; }
      })
      .catch(function () {
        healthAt = 0;
        body.innerHTML = '<p class="ui-muted ui-small">Could not load health.</p>';
        if (chip) { chip.className = 'ui-chip ui-chip-warn'; chip.textContent = 'unknown'; }
      });
  }

  // ---- settings ----
  var settingsDialog = document.getElementById('ui-settings-dialog');
  var themeSelect = document.getElementById('ui-theme');
  var pollSelect = document.getElementById('ui-poll');
  var workersBox = document.getElementById('ui-show-workers');
  var idleBox = document.getElementById('ui-hide-idle');

  themeSelect.value = load('v2-theme', 'system');
  pollSelect.value = String(state.pollMs);
  workersBox.checked = state.showWorkers;
  idleBox.checked = state.hideIdle;

  function applyTheme() {
    var pref = themeSelect.value;
    var dark = pref === 'dark' || (pref === 'system' && window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches);
    document.documentElement.setAttribute('data-theme', dark ? 'dark' : 'light');
  }
  themeSelect.addEventListener('change', function () { save('v2-theme', themeSelect.value); applyTheme(); });
  if (window.matchMedia) {
    var mq = window.matchMedia('(prefers-color-scheme: dark)');
    var onScheme = function () { if (themeSelect.value === 'system') { applyTheme(); } };
    if (mq.addEventListener) { mq.addEventListener('change', onScheme); } else if (mq.addListener) { mq.addListener(onScheme); }
  }
  pollSelect.addEventListener('change', function () { state.pollMs = parseInt(pollSelect.value, 10); save('v2-poll', pollSelect.value); startPolling(); });
  workersBox.addEventListener('change', function () { state.showWorkers = workersBox.checked; save('v2-show-workers', workersBox.checked ? '1' : '0'); applyFilters(); });
  idleBox.addEventListener('change', function () { state.hideIdle = idleBox.checked; save('v2-hide-idle', idleBox.checked ? '1' : '0'); applyFilters(); });
  document.getElementById('ui-open-settings').addEventListener('click', function () { settingsDialog.showModal(); });

  // ---- new session ----
  var newDialog = document.getElementById('ui-new-dialog');
  var newForm = document.getElementById('ui-new-form');
  var agentSel = document.getElementById('ui-new-agent');
  var profileSel = document.getElementById('ui-new-profile');
  var profileWrap = document.getElementById('ui-new-profile-wrap');
  var modelSel = document.getElementById('ui-new-model');
  var submitBtn = document.getElementById('ui-new-submit');
  var pathEl = document.getElementById('ui-browser-path');
  var listEl = document.getElementById('ui-browser-list');
  var workdir = '';
  var browserLoaded = false;

  // Agents with no terminal, modes or task tools; keep in sync with index.js's HEADLESS_ONLY_AGENTS.
  var HEADLESS_ONLY = { ollama: true };
  var MODEL_AGENTS = { claude: true, opencode: true, codex: true, ollama: true };
  var CLAUDE_MODELS = [{ id: 'sonnet', label: 'Sonnet' }, { id: 'fable', label: 'Fable' }, { id: 'opus', label: 'Opus' }, { id: 'haiku', label: 'Haiku' }];
  var modelCache = {};
  var profiles = null;

  function setModels(models, agent) {
    while (modelSel.options.length > 1) { modelSel.remove(1); }
    models.forEach(function (m) {
      var o = document.createElement('option');
      o.value = m.id;
      o.textContent = m.providerID ? m.providerID + '/' + m.id : (m.name || m.label || m.id);
      if (m.providerID) { o.setAttribute('data-provider', m.providerID); }
      modelSel.appendChild(o);
    });
    // Such an agent has no default model; the first catalog row stands in.
    if (HEADLESS_ONLY[agent] && modelSel.options.length > 1) { modelSel.selectedIndex = 1; }
    if (pendingPrefill && pendingPrefill.model && agentSel.value === pendingPrefill.agent) { applyPrefillSelect(modelSel, pendingPrefill.model); }
  }

  function onAgentChange() {
    var agent = agentSel.value;
    var headlessOnly = HEADLESS_ONLY[agent] === true;
    $all('[data-agent-field]', newForm).forEach(function (f) {
      f.hidden = headlessOnly;
      $all('select, input', f).forEach(function (c) { c.disabled = headlessOnly; });
    });
    modelSel.options[0].textContent = headlessOnly ? 'Choose a model…' : 'Default';
    setModels(agent === 'claude' ? CLAUDE_MODELS : [], agent);

    if (MODEL_AGENTS[agent]) {
      if (modelCache[agent]) { setModels(modelCache[agent], agent); } else {
        fetch('/session_list_models.php?agent=' + encodeURIComponent(agent), { credentials: 'same-origin' })
          .then(function (r) { return r.json(); })
          .then(function (data) {
            if (!data || !data.ok || !data.models) { return; }
            modelCache[agent] = data.models;
            if (agentSel.value === agent) { var keep = modelSel.value; setModels(data.models, agent); if (keep) { modelSel.value = keep; } }
          });
      }
    }
    showProfiles();
  }

  function showProfiles() {
    var show = agentSel.value === 'claude' && profiles && profiles.length > 1;
    profileWrap.hidden = !show;
    profileSel.disabled = !show;
    if (!show) { profileSel.value = ''; return; }
    while (profileSel.options.length > 1) { profileSel.remove(1); }
    profiles.forEach(function (p) { var o = document.createElement('option'); o.value = p; o.textContent = p; profileSel.appendChild(o); });
    if (pendingPrefill && pendingPrefill.profile) { applyPrefillSelect(profileSel, pendingPrefill.profile); }
  }

  function loadProfiles() {
    if (profiles !== null) { return; }
    profiles = [];
    fetch('/session_list_claude_profiles.php', { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (data) { profiles = (data && data.ok && Array.isArray(data.profiles)) ? data.profiles : []; showProfiles(); });
  }

  function statusRow(text) {
    listEl.innerHTML = '';
    var li = document.createElement('li');
    li.className = 'ui-muted';
    li.textContent = text;
    listEl.appendChild(li);
  }

  function dirRow(label, cls, onClick) {
    var li = document.createElement('li');
    var b = document.createElement('button');
    b.type = 'button';
    b.className = cls || '';
    b.textContent = label;
    b.addEventListener('click', onClick);
    li.appendChild(b);
    listEl.appendChild(li);
  }

  function browse(path) {
    workdir = '';
    submitBtn.disabled = true;
    statusRow('Loading…');
    fetch('/browse.php?path=' + encodeURIComponent(path || ''), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (data) {
        if (!data || !data.ok) { pathEl.textContent = 'Unavailable'; statusRow((data && data.message) || 'Could not load folders.'); return; }
        workdir = data.path;
        pathEl.textContent = data.path;
        submitBtn.disabled = false;
        listEl.innerHTML = '';
        if (data.parent !== null) { dirRow('.. (up)', 'is-up', function () { browse(data.parent); }); }
        if (data.dirs.length === 0) {
          var li = document.createElement('li'); li.className = 'ui-muted'; li.textContent = 'No subfolders here.'; listEl.appendChild(li);
        }
        data.dirs.forEach(function (d) { dirRow(d, '', function () { browse(data.path + '/' + d); }); });
      })
      .catch(function () { pathEl.textContent = 'Unavailable'; statusRow('Network error.'); });
  }

  document.getElementById('ui-new-folder').addEventListener('click', function () {
    var name = window.prompt('New folder name:');
    if (!workdir || name === null || name.trim() === '') { return; }
    postJson('/create_folder.php', { path: workdir, name: name.trim() }).then(function (res) {
      if (!res || !res.ok) { toast((res && res.message) || 'Could not create folder', true); return; }
      browse(res.path);
    });
  });

  // Values a session page's "Take over in new session" link prefilled (see readNewPrefill); each is applied
  // once its option list has loaded, then dropped.
  var pendingPrefill = null;

  function applyPrefillSelect(select, value) {
    if (!value) { return; }
    var wanted = String(value).toLowerCase();
    for (var i = 0; i < select.options.length; i++) {
      if (select.options[i].value.toLowerCase() === wanted) { select.selectedIndex = i; return; }
    }
  }

  function openNewDialog(prefill) {
    pendingPrefill = prefill || null;
    newDialog.showModal();
    var first = !browserLoaded;
    if (first) { browserLoaded = true; }
    if (prefill && prefill.agent) { applyPrefillSelect(agentSel, prefill.agent); }
    if (first) { browse(prefill && prefill.workdir ? prefill.workdir : ''); loadProfiles(); }
    onAgentChange();
    if (prefill && prefill.prompt) { document.getElementById('ui-new-prompt').value = prefill.prompt; }
    if (prefill && prefill.workdir && !first) { browse(prefill.workdir); }
  }

  var newBtn = document.getElementById('ui-new');
  if (newBtn) {
    newBtn.addEventListener('click', function () { openNewDialog(null); });
  }

  // A session page's "Take over in new session" leaves the prefill in sessionStorage (same-origin only, unlike a
  // URL another site could craft) and sends the browser here; it is read once and removed.
  function readNewPrefill() {
    var raw = null;
    try { raw = window.sessionStorage.getItem('ui-new-prefill'); window.sessionStorage.removeItem('ui-new-prefill'); } catch (e) { return null; }
    if (!raw) { return null; }
    var q;
    try { q = JSON.parse(raw); } catch (e2) { return null; }
    if (!q || typeof q !== 'object') { return null; }
    return { agent: String(q.agent || ''), profile: String(q.profile || ''), model: String(q.model || ''), workdir: String(q.workdir || ''), prompt: String(q.prompt || '') };
  }
  agentSel.addEventListener('change', onAgentChange);

  newForm.addEventListener('submit', function (e) {
    e.preventDefault();
    if (!workdir) { return; }
    var p = { action: 'new', workdir: workdir, agent: agentSel.value };
    if (modelSel.value) {
      p.model = modelSel.value;
      p.model_provider = modelSel.options[modelSel.selectedIndex].getAttribute('data-provider') || '';
    }
    if (!profileSel.disabled && profileSel.value) { p.profile = profileSel.value; }
    var mode = document.getElementById('ui-new-mode');
    if (!mode.disabled && mode.value) { p.starting_mode = mode.value; }
    p.tags = newForm.elements.tags.value;
    var promptEl = document.getElementById('ui-new-prompt');
    if (!promptEl.disabled && promptEl.value.trim()) { p.prompt = promptEl.value.trim(); }
    var tools = document.getElementById('ui-new-tasktools');
    if (!tools.disabled && tools.checked) { p.enable_task_tools = '1'; }
    submitBtn.disabled = true;
    runAction(p).then(function (res) {
      submitBtn.disabled = false;
      if (res && res.ok) { newDialog.close(); }
    });
  });

  // ---- dictate the first message: the review panel hands the text back to the form, Start still creates ----
  if (window.UiVoice && document.getElementById('ui-new-mic')) {
    window.UiVoice.attach({
      button: document.getElementById('ui-new-mic'),
      title: 'Dictate the first message',
      sendLabel: 'Use this text',
      onSend: function (text) {
        var promptEl = document.getElementById('ui-new-prompt');
        promptEl.value = promptEl.value.trim() === '' ? text : promptEl.value.replace(/\s*$/, '') + '\n' + text;
        promptEl.focus();
      }
    });
  }

  if (window.UiVoice && document.getElementById('ui-new-prompt')) {
    window.UiVoice.watch({ field: document.getElementById('ui-new-prompt'), before: document.getElementById('ui-new-mic') });
  }

  // ---- boot ----
  var bootPrefill = readNewPrefill();
  if (bootPrefill) { openNewDialog(bootPrefill); }
  // A browser-restored page (iOS PWA resume) can be hours old.
  window.addEventListener('pageshow', function (e) { if (e.persisted) { poll(); } });
  refreshFilterOptions();
  applyFilters();
  function chipCount(id) { return parseInt(document.getElementById('ui-n-' + id).textContent, 10) || 0; }
  applyCounts({ total: chipCount('all'), blocked: chipCount('blocked'), working: chipCount('working'), idle: chipCount('idle') });
  showTab('sessions');
  startPolling();
  poll();
})();
