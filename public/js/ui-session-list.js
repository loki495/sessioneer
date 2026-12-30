/* Sessioneer: the sessions popup, shared by the live and archived session pages.
   Mounted by ui-session-sheets.js and ui-archived.js; the agent and profile choice is
   remembered in localStorage so it is the same as the dashboard's filters.
   Plain ES5 (see CLAUDE.md). */
(function () {
  'use strict';

  /**
   * @param {Object} api the UiSession api object
   * @param {string} session the current session's name, pinned on top (empty on an archived page)
   * @param {Function} openSheet opens one of the page's sheets
   * @returns {{open: Function}}
   */
  function mount(api, session, openSheet) {
    function $(id) { return document.getElementById(id); }
    function esc(value) { return api.esc(value); }
    function closest(el, selector) { return el && el.closest ? el.closest(selector) : null; }

    // `waiting on NAME` badges for a row; an ended or archived target is greyed.
    function waitBadges(list) {
      return (list || []).map(function (w) {
        var ended = w.state && w.state !== 'live';
        var cue = ended ? ' title="waiting on ' + esc(w.name) + ' (ended)" aria-label="waiting on ' + esc(w.name) + ' (ended)"' : '';
        return '<a class="ui-chip ui-chip-waiting' + (ended ? ' is-ended' : '') + '"' + cue + ' href="/session?session=' + encodeURIComponent(w.name) + '">waiting on ' + esc(w.name) + '</a>';
      }).join('');
    }

    var sessionRows = [];
    function statusOfRow(x) { return x.blocked_reason ? 'blocked' : (x.working ? 'working' : 'idle'); }
    // Mirrors UiView::agent_pill() - the session list's agent pill names the
    // model and reasoning level too, when the agent reports them.
    function rowModel(x) {
      var model = x.current_model || x.current_antigravity_model || '';
      if (!model) { return ''; }
      if ((x.agent || 'claude') === 'claude') {
        var labels = x.model_labels || {};
        return labels[model] || model.charAt(0).toUpperCase() + model.slice(1);
      }
      return model;
    }
    function rowChips(x) {
      var bits = [];
      if (x.agent_label || x.agent) {
        var pill = [x.agent_label || x.agent];
        var model = rowModel(x);
        if (model) { pill.push(model); }
        if (x.current_effort) { pill.push(x.current_effort); }
        bits.push('<span class="ui-chip ui-agent-' + esc(x.agent || 'claude') + '">' + esc(pill.join(' · ')) + '</span>');
      }
      bits.push(api.profileChip(x));
      if (x.dibs && x.dibs.issueId) {
        var info = [x.dibs.state, x.dibs.agentName, x.dibs.displayAlive === true ? 'alive' : (x.dibs.displayAlive === false ? 'not alive' : 'liveness unknown')].filter(function (part) { return !!part; }).join(' · ');
        bits.push('<span class="ui-chip ui-chip-dibs" title="' + esc(info) + '">task ' + esc(String(x.dibs.issueId)) + '</span>');
      }
      // Same clock chip the dashboard card carries: how many wake-ups are queued and when the next one fires.
      if (x.pending_wake && x.pending_wake.count) {
        var wakeAt = parseInt(x.pending_wake.next_at, 10) || 0;
        var wakeLocal = x.pending_wake.next_at_local != null ? String(x.pending_wake.next_at_local) : '';
        bits.push('<span class="ui-chip ui-chip-wake" data-wake-at="' + wakeAt + '" data-wake-count="' + (parseInt(x.pending_wake.count, 10) || 0) + '" title="Next wake-up ' + esc(wakeLocal) + '">&#9200; ' + (parseInt(x.pending_wake.count, 10) || 0) + '</span>');
      }
      if (x.runtime !== 'headless') { bits.push('<span class="ui-chip ui-chip-warn">Terminal, read only</span>'); }
      if (typeof x.context_used_percentage === 'number') { bits.push('<span class="ui-chip">ctx ' + Math.round(x.context_used_percentage) + '%</span>'); }
      // Same tail the dashboard card shows (UiView card chip): the agent's own conversation id.
      if (x.agent_session_id) {
        var cid = String(x.agent_session_id);
        bits.push('<span class="ui-chip ui-chip-id" title="Conversation ' + esc(cid) + '">&hellip;' + esc(cid.slice(-8)) + '</span>');
      }
      return bits.join('');
    }
    // What the session is waiting on, else the last message.
    function rowPreview(x) {
      if (x.blocked_reason) { return 'Needs input: ' + (window.UiPrompt ? UiPrompt.headline(x.blocked_reason) : x.blocked_reason); }
      var m = x.last_message;
      var text = '';
      if (m && Array.isArray(m.blocks)) { m.blocks.forEach(function (b) { if (!text && b.text) { text = String(b.text); } }); }
      return text.replace(/\s+/g, ' ').slice(0, 140);
    }
    // The agent/profile choice lives in localStorage so it survives reopening the popup and page loads;
    // the options come from the rows themselves, so a new agent or profile needs no list here.
    var AGENT_KEY = 'sessioneer-sessions-agent-filter';
    var PROFILE_KEY = 'sessioneer-sessions-profile-filter';
    function readChoice(key) { try { return window.localStorage.getItem(key) || ''; } catch (e) { return ''; } }
    function saveChoice(key, v) { try { window.localStorage.setItem(key, v); } catch (e) {} }
    function rowAgent(x) { return x.agent || 'claude'; }
    function rowProfile(x) { return rowAgent(x) === 'claude' ? String(x.profile || 'personal') : ''; }
    function rowProfileLabel(x) { var p = rowProfile(x); return p.charAt(0).toUpperCase() + p.slice(1); }
    function syncFilterSelect(select, key, label, valueOf, labelOf) {
      var chosen = readChoice(key);
      var values = {};
      sessionRows.forEach(function (x) { var v = valueOf(x); if (v) { values[v] = labelOf(x); } });
      // A saved choice stays selectable even when no row has it right now.
      if (chosen && !values[chosen]) { values[chosen] = chosen; }
      var keys = Object.keys(values).sort();
      var sig = keys.join('|');
      if (select.getAttribute('data-options') !== sig) {
        select.innerHTML = '';
        select.appendChild(new Option(label, ''));
        keys.forEach(function (k) { select.appendChild(new Option(values[k], k)); });
        select.setAttribute('data-options', sig);
      }
      select.value = chosen;
      return chosen;
    }
    function renderSessionRows() {
      var q = $('sess-sessions-filter').value.trim().toLowerCase();
      var agentChoice = syncFilterSelect($('sess-sessions-agent'), AGENT_KEY, 'All agents', rowAgent, function (x) { return x.agent_label || rowAgent(x); });
      var profileChoice = syncFilterSelect($('sess-sessions-profile'), PROFILE_KEY, 'All profiles', rowProfile, rowProfileLabel);
      var order = { blocked: 0, working: 1, idle: 2 };
      // The open session is always pinned on top, outside the filter; the filter applies to the rest.
      var current = sessionRows.filter(function (x) { return x.name === session; });
      var rows = sessionRows.filter(function (x) {
        if (agentChoice && rowAgent(x) !== agentChoice) { return false; }
        if (profileChoice && rowProfile(x) !== profileChoice) { return false; }
        return x.name !== session && (!q || (String(x.title || '') + ' ' + x.name + ' ' + String(x.workdir || '')).toLowerCase().indexOf(q) !== -1);
      }).sort(function (a, b) {
        return ((b.pinned ? 1 : 0) - (a.pinned ? 1 : 0)) || ((b.starred ? 1 : 0) - (a.starred ? 1 : 0)) || (order[statusOfRow(a)] - order[statusOfRow(b)]) || ((b.activity || 0) - (a.activity || 0));
      });
      var rowHtml = function (x, depth, parent) {
        var st = statusOfRow(x);
        var dir = String(x.workdir || '').replace(/\/+$/, '').replace(/^\/home\/[^\/]+(?=\/|$)/, '~');
        return '<div class="sess-srow' + (x.name === session ? ' is-current' : '') + (x.starred ? ' is-starred' : '') + (x.quota_exhausted === true ? ' ui-quota-out' : '') + (depth ? ' sess-srow-child sess-depth-' + depth : '') + '"' + (depth ? ' data-parent="' + esc(parent) + '"' : '') + (x.quota_exhausted === true ? ' data-quota="out"' : '') + '>'
          + '<a class="sess-srow-main"' + (x.name === session ? ' data-current' : '') + ' href="/session?session=' + encodeURIComponent(x.name) + '"><i class="ui-dot ui-dot-' + st + '" role="img" aria-label="' + (st === 'blocked' ? 'needs input' : st) + '"></i>'
          + '<span class="sess-srow-text"><b>' + esc(x.title || x.name) + '</b>'
          + '<small class="sess-srow-name" title="Session name, as agents refer to it">' + esc(x.name) + '</small>'
          + '<span class="sess-srow-chips">' + (x.name === session ? '<span class="sess-current-pill">Current</span>' : '') + rowChips(x) + '</span>'
          + (dir ? '<small class="ui-path" title="' + esc(String(x.workdir)) + '">' + esc(dir) + '</small>' : '')
          + '<small>' + esc(api.relTime(x.activity ? new Date(x.activity * 1000).toISOString() : '')) + '</small>'
          + (rowPreview(x) ? '<small class="sess-srow-preview">' + esc(rowPreview(x)) + '</small>' : '')
          + (st === 'working' ? '<span class="ui-thinking" aria-label="Thinking"><i></i><i></i><i></i></span>' : '') + '</span></a>'
          + '<button type="button" class="ui-icon-btn" data-star="' + esc(x.name) + '" aria-pressed="' + (x.starred ? 'true' : 'false') + '" aria-label="' + (x.starred ? 'Unstar' : 'Star') + '">' + (x.starred ? '&#9733;' : '&#9734;') + '</button>'
          + '<button type="button" class="ui-icon-btn ui-pin' + (x.pinned ? ' is-on' : '') + '" data-pin="' + esc(x.name) + '" aria-pressed="' + (x.pinned ? 'true' : 'false') + '" aria-label="' + (x.pinned ? 'Unpin' : 'Pin') + ' session (exempt from automatic reaping)"><svg class="ui-pin-glyph" aria-hidden="true"><use href="#ui-pin-glyph"></use></svg></button>'
          + ((x.waiting_on || []).length ? '<div class="sess-srow-wait">' + waitBadges(x.waiting_on) + '</div>' : '') + '</div>';
      };
      // A row launched by another listed row sits under it (depth capped at 3, the real parent kept in data-parent);
      // rows reachable only through a launch cycle still render once, at the top.
      var nestedRows = function (list) {
        var listed = {};
        var kids = {};
        var tops = [];
        var seen = {};
        var out = [];
        list.forEach(function (x) { listed[x.name] = true; });
        list.forEach(function (x) {
          if (x.launched_by && x.launched_by !== x.name && listed[x.launched_by]) { (kids[x.launched_by] = kids[x.launched_by] || []).push(x); } else { tops.push(x); }
        });
        var walk = function (x, depth, parent) {
          if (seen[x.name]) { return; }
          seen[x.name] = true;
          out.push(rowHtml(x, Math.min(depth, 3), parent));
          (kids[x.name] || []).forEach(function (kid) { walk(kid, depth + 1, x.name); });
        };
        tops.forEach(function (x) { walk(x, 0, ''); });
        list.forEach(function (x) { walk(x, 0, ''); });
        return out.join('');
      };
      var html = current.map(function (x) { return rowHtml(x, 0, ''); }).join('');
      if (current.length && rows.length) { html += '<p class="sess-srow-divider">Other sessions</p>'; }
      var buckets = [
        ['running', 'Running'], ['problem', 'Problems'], ['needs_prompt', 'Blocked on a prompt'],
        ['needs_run', 'Waiting on you to run something'], ['needs_review', 'Waiting for your review'], ['needs_decide', 'Waiting on your decision or input'],
        ['waiting', 'Waiting'], ['your_move', 'Ready for you'], ['idle', 'Idle']
      ];
      if (rows.length) {
        buckets.forEach(function (bucket) {
          var group = rows.filter(function (x) { return (x.inbox && x.inbox.bucket) === bucket[0]; });
          if (group.length) { html += '<section class="sess-session-group" data-inbox-bucket="' + bucket[0] + '"><h3>' + bucket[1] + '</h3>' + nestedRows(group) + '</section>'; }
        });
        var other = rows.filter(function (x) { return !buckets.some(function (bucket) { return x.inbox && x.inbox.bucket === bucket[0]; }); });
        if (other.length) { html += '<section class="sess-session-group" data-inbox-bucket="other"><h3>Other sessions</h3>' + nestedRows(other) + '</section>'; }
      } else { html += '<p class="ui-muted ui-center">' + (current.length ? 'No other sessions' : 'No sessions') + '</p>'; }
      $('sess-sessions-list').innerHTML = html;
    }
    function loadSessions() {
      $('sess-sessions-list').innerHTML = '<p class="ui-muted ui-center">Loading…</p>';
      api.getJson('/sessions_list.php').then(function (data) {
        if (!data || !data.ok) { $('sess-sessions-list').innerHTML = '<p class="ui-muted ui-center">' + esc((data && data.message) || 'Could not load sessions') + '</p>'; return; }
        sessionRows = data.sessions || [];
        renderSessionRows();
      }).catch(function () { $('sess-sessions-list').innerHTML = '<p class="ui-muted ui-center">Network error</p>'; });
    }
    $('sess-sessions-filter').addEventListener('input', renderSessionRows);
    $('sess-sessions-agent').addEventListener('change', function () { saveChoice(AGENT_KEY, this.value); renderSessionRows(); });
    $('sess-sessions-profile').addEventListener('change', function () { saveChoice(PROFILE_KEY, this.value); renderSessionRows(); });
    $('sess-sessions-list').addEventListener('click', function (e) {
      if (closest(e.target, '[data-current]')) {
        e.preventDefault();
        $('sess-sessions').close();
        openSheet('sess-info');
        return;
      }
      var b = closest(e.target, '[data-star]');
      var p = closest(e.target, '[data-pin]');
      if (p) {
        var pinName = p.getAttribute('data-pin');
        var pinRow = sessionRows.filter(function (x) { return x.name === pinName; })[0];
        if (!pinRow) { return; }
        var pinOn = !pinRow.pinned;
        api.post('/session_pin.php', { session: pinName, pinned: pinOn ? '1' : '0' }).then(function (res) {
          if (!res || !res.ok) { api.toast((res && res.message) || 'Could not pin', true); return; }
          pinRow.pinned = pinOn;
          api.toast(pinOn ? 'Pinned' : 'Unpinned');
          if (pinName === session) { api.detail().pinned = pinOn; }
          renderSessionRows();
        }).catch(function () { api.toast('Network error', true); });
        return;
      }
      if (!b) { return; }
      var name = b.getAttribute('data-star');
      var row = sessionRows.filter(function (x) { return x.name === name; })[0];
      if (!row) { return; }
      var on = !row.starred;
      api.post('/session_star.php', { session: name, starred: on ? '1' : '0' }).then(function (res) {
        if (!res || !res.ok) { api.toast((res && res.message) || 'Could not star', true); return; }
        row.starred = on;
        if (name === session) { api.detail().starred = on; }
        renderSessionRows();
      }).catch(function () { api.toast('Network error', true); });
    });
    return {
      waitBadges: waitBadges,
      // Called when the sheet opens: a fresh list, with the filter box cleared.
      open: function () {
        $('sess-sessions-filter').value = '';
        loadSessions();
        var dlg = $('sess-sessions');
        if (dlg && !dlg.open) { dlg.showModal(); }
      }
    };
  }

  window.UiSessionList = { mount: mount };
}());
