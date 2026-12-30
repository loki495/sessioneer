/* Sessioneer session page, core: transcript, live polling, blocked prompts,
   header and the message footer. Plain ES5 on purpose (see CLAUDE.md). The
   sheets (controls, details, files, search, viewers) live in
   ui-session-sheets.js and use the small API this file publishes on UiSession.api. */
(function () {
  'use strict';

  var boot = window.UiSession;
  var shell = document.getElementById('sess');
  if (!boot || !shell) { return; }

  // markdown.js (shared with the classic pages) calls this global.
  window.escapeHtml = function (s) {
    return String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
  };
  var esc = window.escapeHtml;

  var session = boot.session;
  var csrf = boot.csrfToken;
  var detail = boot.detail || {};
  // A dormant conversation: same transcript renderer, no polling, no composer.
  var ARCH = !!boot.archived;

  // ---- storage (a private-mode Safari throws on access) ----
  function load(key, fallback) {
    try { var v = localStorage.getItem(key); return v === null ? fallback : v; } catch (e) { return fallback; }
  }
  function save(key, value) {
    try { localStorage.setItem(key, value); } catch (e) {}
  }
  function drop(key) {
    try { localStorage.removeItem(key); } catch (e) {}
  }

  var prefs = {
    reasoning: load('v2s-reasoning', '0') === '1',
    subagent: load('v2s-subagent', '1') === '1',
    confirm: load('v2s-confirm', '0') === '1',
    wrapCode: load('v2s-wrapcode', '0') === '1',
    pollMs: parseInt(load('v2-poll', '3000'), 10) || 3000
  };

  // ---- dom + small helpers ----
  function $(id) { return document.getElementById(id); }
  function closest(el, sel) {
    while (el && el.nodeType === 1) { if (el.matches(sel)) { return el; } el = el.parentNode; }
    return null;
  }
  var scroller = $('sess-scroll');
  var listEl = $('sess-list');
  var thinkingEl = $('sess-thinking');
  var errorEl = $('sess-error');
  var promptEl = $('sess-prompt');
  var textEl = $('sess-text');
  var sendBtn = $('sess-send');
  var stopBtn = $('sess-stop');

  var toastTimer = null;
  function toast(message, bad) {
    var el = $('ui-toast');
    // An open sheet is a modal dialog in the browser's top layer, which paints over everything outside it.
    var sheet = document.querySelector('dialog[open]');
    var home = sheet || document.body;
    if (el.parentNode !== home) { home.appendChild(el); }
    el.textContent = message;
    el.className = 'ui-toast' + (bad ? ' is-bad' : '');
    el.hidden = false;
    clearTimeout(toastTimer);
    toastTimer = setTimeout(function () { el.hidden = true; }, bad ? 6000 : 2500);
  }

  function parse(r) {
    return r.json().catch(function () { return { ok: false, message: 'Unexpected response (' + r.status + ')' }; });
  }
  function post(url, params) {
    var body = new URLSearchParams();
    body.append('csrf_token', csrf);
    Object.keys(params).forEach(function (k) {
      var v = params[k];
      if (Array.isArray(v)) { v.forEach(function (item) { body.append(k + '[]', item); }); } else { body.append(k, v); }
    });
    return fetch(url, {
      method: 'POST', credentials: 'same-origin', keepalive: true,
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: body.toString()
    }).then(parse);
  }
  function getJson(url, signal) {
    return fetch(url, { credentials: 'same-origin', signal: signal }).then(function (response) {
      if (window.SessioneerOffline) {
        if (response.headers.get('X-Sessioneer-Offline') === '1') {
          window.SessioneerOffline.markOffline(response.headers.get('X-Sessioneer-Cached-At'));
        } else {
          window.SessioneerOffline.markOnline();
        }
      }

      return parse(response);
    }, function (error) {
      if (window.SessioneerOffline) { window.SessioneerOffline.markOffline(); }
      throw error;
    });
  }
  function qs(params) {
    return Object.keys(params).filter(function (k) { return params[k] !== null && params[k] !== undefined; })
      .map(function (k) { return encodeURIComponent(k) + '=' + encodeURIComponent(params[k]); }).join('&');
  }

  // ---- Markdown export (Share in the details sheet; the durable copy on iOS) ----
  var MARKDOWN_LIMIT = 60000;
  var BLOCK_LIMIT = 2000;
  // Built from its code point: the app's JS may not contain a literal backtick.
  var TICK = '\u0060';
  var FENCE = TICK + TICK + TICK;

  function mdCap(text, limit) {
    var body = String(text == null ? '' : text);
    return body.length > limit ? body.slice(0, limit) + '\n… (cut)' : body;
  }

  function mdFence(text, lang) {
    var body = mdCap(text, BLOCK_LIMIT).replace(/\s+$/, '');
    var fence = body.indexOf(FENCE) === -1 ? FENCE : FENCE + TICK;

    return fence + (lang || '') + '\n' + body + '\n' + fence;
  }

  function mdBlock(block, entry) {
    var text = block.text == null ? '' : String(block.text);

    switch (block.kind) {
      case 'text':
        return text ? text.trim() : '';
      case 'thinking':
        return text ? '> Reasoning: ' + mdCap(text.replace(/\s+/g, ' ').trim(), 300) : '';
      case 'plan':
        return text ? '**Plan**\n\n' + text.trim() : '';
      case 'tool_use':
        var head = block.tool_name || 'Tool';
        var where = block.file_path ? relativize(block.file_path, detail && detail.workdir) : '';
        return '**' + head + '**' + (block.description ? ' - ' + block.description : '')
          + (where ? ' ' + TICK + where + TICK : '') + '\n\n' + mdFence(text);
      case 'tool_result':
        var answered = parseAnswered(text);
        if (answered) {
          return answered.map(function (p) { return '**Q:** ' + p.q + '\n\n**A:** ' + p.a; }).join('\n\n');
        }
        return mdFence(block.agent_type != null ? text : prettyJson(text), block.agent_type != null ? '' : 'json');
      case 'task_notification':
        return '**Subagent' + (block.status ? ' ' + block.status : ' finished') + '**'
          + (block.summary ? ': ' + block.summary : '') + (text ? '\n\n' + text.trim() : '');
      case 'agent_message':
        return '**Message from ' + (block.summary || 'another agent') + '**' + (text ? '\n\n' + text.trim() : '');
      case 'question':
        var lines = ['**Waiting on input:** ' + (block.question || block.text || 'question')];
        (block.options || []).forEach(function (option) { lines.push(option.number + '. ' + option.label); });
        if (block.answer) { lines.push('', '**Answered:** ' + block.answer); }
        return lines.join('\n');
      case 'image':
        return '[image' + (block.image && block.image.media_type ? ': ' + block.image.media_type : '') + ']';
      default:
        return text ? text.trim() : '';
    }
  }

  function sessionMarkdown() {
    var d = detail || {};
    var entries = Object.keys(loaded).map(function (line) { return loaded[line]; })
      .sort(function (a, b) { return a.line - b.line; });
    var out = ['# ' + (d.title || d.name || session), ''];

    out.push('- Session: ' + session);
    if (d.agent || d.runtime) { out.push('- Agent: ' + [d.agent, d.runtime].filter(Boolean).join(' / ')); }
    if (d.workdir) { out.push('- Working directory: ' + d.workdir); }
    if (d.agent_session_id) { out.push('- Conversation: ' + d.agent_session_id); }
    out.push('- Exported: ' + new Date().toISOString());
    out.push('- Messages in this copy: ' + entries.length);
    out.push('');
    out.push('---');
    out.push('');

    entries.forEach(function (entry) {
      var when = entry.timestamp ? ' - ' + entry.timestamp : '';
      var role = entry.role === 'user' ? 'User' : (entry.role === 'assistant' ? 'Assistant' : (entry.role || 'Message'));
      out.push('## ' + role + when);
      out.push('');
      (entry.blocks || []).forEach(function (block) {
        var part = mdBlock(block, entry);
        if (part) { out.push(part); out.push(''); }
      });
      (entry.blocks || []).forEach(function (block) {
        (block.attachments || []).forEach(function (a) { out.push('[' + (a.isImage ? 'image' : 'file') + ': ' + a.filename + ']'); });
      });
    });

    if (T.hasMore) {
      out.push('_Older messages were not loaded on this device; export again after loading them for a longer copy._');
    }

    var text = out.join('\n').trim() + '\n';
    if (text.length > MARKDOWN_LIMIT) { text = text.slice(0, MARKDOWN_LIMIT) + '\n\n… (export truncated)\n'; }

    return text;
  }

  // navigator.share has to be called from the tap itself, so the click handler calls
  // this directly; a dismissed share sheet is not an error, and any other failure
  // (no share target, a desktop browser) falls back to the clipboard.
  function shareMarkdown() {
    var text = sessionMarkdown();
    var title = (detail && (detail.title || detail.name)) || session;

    if (navigator.share) {
      navigator.share({ title: title, text: text }).then(function () { toast('Shared'); }, function (error) {
        if (error && error.name === 'AbortError') { return; }
        copyText(text, 'Copied as Markdown');
      });
      return;
    }

    copyText(text, 'Copied as Markdown');
  }

  function copyText(text, doneMessage) {
    var done = function () { toast(doneMessage || 'Copied'); };
    if (navigator.clipboard && window.isSecureContext) {
      navigator.clipboard.writeText(text).then(done, function () { toast('Copy failed', true); });
      return;
    }
    // Plain-HTTP LAN origin: the async clipboard API is unavailable there.
    var ta = document.createElement('textarea');
    ta.value = text; ta.setAttribute('readonly', ''); ta.style.cssText = 'position:fixed;left:-9999px';
    document.body.appendChild(ta); ta.select(); ta.setSelectionRange(0, text.length);
    try { document.execCommand('copy') ? done() : toast('Copy failed', true); } catch (e) { toast('Copy failed', true); }
    document.body.removeChild(ta);
  }

  function relTime(iso) {
    var ms = iso ? Date.parse(iso) : NaN;
    if (isNaN(ms)) { return ''; }
    var diff = Math.floor(Date.now() / 1000 - ms / 1000);
    if (diff < 60) { return 'just now'; }
    if (diff < 3600) { return Math.floor(diff / 60) + ' min ago'; }
    if (diff < 86400) { var h = Math.floor(diff / 3600); return h + ' hr' + (h > 1 ? 's' : '') + ' ago'; }
    var d = Math.floor(diff / 86400);
    return d + ' day' + (d > 1 ? 's' : '') + ' ago';
  }
  function fileSize(bytes) {
    if (bytes < 1024) { return bytes + ' B'; }
    if (bytes < 1048576) { return (bytes / 1024).toFixed(1) + ' KB'; }
    return (bytes / 1048576).toFixed(1) + ' MB';
  }

  // ---- text of each copyable block, kept here instead of in the DOM ----
  var raws = [];
  function rawRef(text) { raws.push(String(text == null ? '' : text)); return raws.length - 1; }

  // Transcript entries loaded on this device, by line, for the Markdown export.
  var loaded = {};

  // ======================================================================
  // transcript rendering
  // ======================================================================

  function summary(text) {
    var trimmed = String(text).trim();
    var first = trimmed.split('\n', 1)[0];
    var cut = first.length > 90 ? first.slice(0, 90) + '…' : first;
    return cut + (trimmed.length > cut.length ? ' …' : '');
  }

  function prettyJson(text) {
    var t = String(text).trim();
    if (!t || (t.charAt(0) !== '{' && t.charAt(0) !== '[')) { return text; }
    try {
      var parsed = JSON.parse(t);
      if (parsed && typeof parsed === 'object') { return JSON.stringify(parsed, null, 2); }
    } catch (e) { /* not JSON */ }
    return text;
  }

  function relativize(path, cwd) {
    if (!cwd) { return path; }
    var prefix = cwd.replace(/\/+$/, '') + '/';
    return path.indexOf(prefix) === 0 ? path.slice(prefix.length) : path;
  }

  function codeBlock(text, tag, lang) {
    var ref = rawRef(text);
    var name = mdGuessLanguage(lang, text);
    return '<div class="sess-code">' + (tag ? '<div class="sess-code-tag">' + esc(tag) + '</div>' : '')
      + '<pre>' + highlightCode(text, name) + '</pre>'
      + '<div class="sess-code-actions"><button type="button" class="sess-link" data-act="copy" data-raw="' + ref + '">Copy</button>'
      + '<button type="button" class="sess-link" data-act="fullscreen" data-raw="' + ref + '" data-title="' + esc(tag || 'Output') + '" data-lang="' + esc(name) + '">Full screen</button></div></div>';
  }

  // Every fenced block gets Copy and Full screen, however short. Inline code and quotes are not fenced.
  function proseCode(code, lang) {
    var ref = rawRef(code);
    var name = mdGuessLanguage(lang, code);
    return '<div class="sess-code"><pre><code>' + highlightCode(code, name) + '</code></pre>'
      + '<div class="sess-code-actions"><button type="button" class="sess-link" data-act="copy" data-raw="' + ref + '">Copy</button>'
      + '<button type="button" class="sess-link" data-act="fullscreen" data-raw="' + ref + '" data-title="Code" data-lang="' + esc(name) + '">Full screen</button></div></div>';
  }
  function markdown(text) { return renderMarkdown(text, proseCode); }

  function mediaHtml(block, line) {
    var out = '';
    if (block.image) {
      var src = 'data:' + esc(block.image.media_type) + ';base64,' + esc(block.image.data);
      out += '<img class="sess-thumb" data-act="image" src="' + src + '" data-full="' + src + '" loading="lazy" alt="Image">';
    }
    (block.attachments || []).forEach(function (a) {
      var url = ARCH ? '/archived_session_attachment.php?' + qs({ agent_session_id: session, line: line, file_uuid: a.file_uuid })
        : '/session_attachment.php?' + qs({ session: session, line: line, file_uuid: a.file_uuid });
      if (a.isImage) {
        out += '<span><img class="sess-thumb" data-act="image" src="' + esc(url) + '" data-full="' + esc(url) + '" loading="lazy" alt="' + esc(a.filename) + '"></span>';
      } else {
        out += '<a class="sess-file" href="' + esc(url) + '" download="' + esc(a.filename) + '"><span aria-hidden="true">&#8681;</span><span>' + esc(a.filename) + '</span><span class="ui-muted">' + esc(fileSize(a.size || 0)) + '</span></a>';
      }
    });
    return out ? '<div class="sess-media">' + out + '</div>' : '';
  }

  // ---- answered questions as Question / Answer rows ----
  var ANSWERED_PREFIX = 'User has answered your questions:';
  var ANSWERS_KEY = 'v2s-answers:' + session;
  var ANSWERS_KEEP = 12;

  function storedAnswers() {
    try { var v = JSON.parse(load(ANSWERS_KEY, '[]')); return Array.isArray(v) ? v : []; } catch (e) { return []; }
  }
  // The exact pairs this browser sent beat the regex, which cannot tell a quote inside an answer from the closing one.
  function rememberAnswers(pairs) {
    var all = storedAnswers();
    all.push(pairs);
    save(ANSWERS_KEY, JSON.stringify(all.slice(-ANSWERS_KEEP)));
  }
  // Claude Code and OpenCode write: User has answered your questions: "Q"="A", "Q2"="B". You can now continue ...
  function parseAnswered(text) {
    var t = String(text == null ? '' : text).trim();
    if (t.indexOf(ANSWERED_PREFIX) !== 0) { return null; }
    var known = storedAnswers().filter(function (pairs) {
      return pairs.length && pairs.every(function (p) { return t.indexOf(p.q) !== -1 && t.indexOf(p.a) !== -1; });
    })[0];
    if (known) { return known; }
    var re = /"([\s\S]*?)"="([\s\S]*?)"(?=, "|\.\s*You can now continue|\s*$)/g;
    var pairs = [];
    var m;
    while ((m = re.exec(t.slice(ANSWERED_PREFIX.length))) !== null) { pairs.push({ q: m[1], a: m[2] }); }
    return pairs.length ? pairs : null;
  }
  function answerRows(pairs) {
    return '<div class="sess-qa">' + pairs.map(function (p) {
      return '<div class="sess-qa-row"><span class="sess-label">Question</span><p>' + esc(p.q) + '</p><span class="sess-label">Answer</span><p class="sess-qa-a">' + esc(p.a) + '</p></div>';
    }).join('') + '</div>';
  }

  function textBlock(text) {
    return '<div class="sess-text">' + markdown(text) + '</div>'
      + '<div class="sess-actions"><button type="button" class="sess-link" data-act="copy" data-raw="' + rawRef(text) + '">Copy</button></div>';
  }

  function renderBlock(block, line, ctx) {
    var text = block.text == null ? '' : String(block.text);
    var media = mediaHtml(block, line);
    switch (block.kind) {
      case 'text':
        return '<div data-line="' + line + '">' + textBlock(text) + '</div>';
      case 'thinking':
        return '<div class="sess-think" data-line="' + line + '"><span class="sess-label">Reasoning</span><div class="sess-text">' + markdown(text) + '</div></div>';
      case 'plan':
        return '<div data-line="' + line + '"><span class="sess-label">Plan</span>' + textBlock(text) + '</div>';
      case 'tool_use':
        return '<div data-line="' + line + '">' + (block.description ? '<p class="sess-desc">' + esc(block.description) + '</p>' : '')
          + codeBlock(text, block.tool_name || 'Call') + '</div>' + media;
      case 'tool_result':
        var answered = parseAnswered(text);
        if (answered) { return '<div data-line="' + line + '">' + answerRows(answered) + '</div>' + media; }
        return '<div data-line="' + line + '">'
          + (block.agent_type != null ? '<div class="sess-text">' + markdown(text) + '</div>' : codeBlock(prettyJson(text), 'Output'))
          + '</div>' + media;
      case 'task_notification':
        var status = block.status === 'failed' ? 'Subagent failed' : (block.status == null || block.status === 'completed' ? 'Subagent finished' : 'Subagent ' + block.status);
        return '<div data-line="' + line + '"><p class="sess-desc">' + esc(block.summary != null ? status + ': ' + block.summary : status) + '</p>'
          + '<div class="sess-text">' + markdown(text) + '</div></div>';
      case 'agent_message':
        return '<div data-line="' + line + '"><p class="sess-desc">' + esc(block.summary != null ? 'Message from ' + block.summary : 'Message from another agent') + '</p>'
          + textBlock(text) + '</div>';
      case 'image':
        return media || (text ? '<p class="ui-muted ui-small" data-line="' + line + '">' + esc(text) + '</p>' : '');
      case 'question':
        return questionBlock(block, line);
      default:
        return text ? '<p class="ui-muted ui-small" data-line="' + line + '">' + esc(text) + '</p>' : '';
    }
  }

  function entryKind(entry) {
    var blocks = entry.blocks || [];
    function has(kind) { return blocks.some(function (b) { return b.kind === kind; }); }
    var hasText = has('text');
    var planStatus = null;
    blocks.forEach(function (b) { if (b.plan_status != null) { planStatus = b.plan_status; } });
    var isSub = blocks.some(function (b) { return b.agent_type != null; });
    if (!hasText && planStatus != null) { return planStatus === 'approved' ? 'plan_approved' : 'plan_rejected'; }
    if (!hasText && has('plan')) { return 'plan'; }
    if (!hasText && has('question')) { return 'question'; }
    if (!hasText && isSub) { return has('tool_use') ? 'sub_call' : 'sub_result'; }
    if (!hasText && has('task_notification')) { return 'sub_result'; }
    if (!hasText && has('agent_message')) { return 'agent_message'; }
    if (!hasText && has('thinking')) { return 'thinking'; }
    if (!hasText && has('tool_use')) { return 'tool_use'; }
    if (!hasText && has('tool_result')) { return 'tool_result'; }
    if (entry.role === 'assistant' || entry.role === 'user') { return entry.role; }
    return 'system';
  }

  var KIND_LABEL = {
    plan: 'Plan', plan_approved: 'Plan approved', plan_rejected: 'Plan rejected', question: 'Question',
    sub_call: 'Subagent call', sub_result: 'Subagent report', agent_message: 'Agent message', tool_use: 'Tool call', tool_result: 'Tool output', system: 'System'
  };

  function hasMedia(entry) {
    return (entry.blocks || []).some(function (b) { return !!b.image || (b.attachments && b.attachments.length > 0); });
  }

  function lineAttr(entries) {
    return entries.filter(function (e) { return e; }).map(function (e) { return e.line; }).join(' ');
  }

  function metaHtml(entry, label) {
    var t = relTime(entry.timestamp);
    return '<div class="sess-meta">' + (label ? '<span class="sess-label">' + esc(label) + '</span>' : '')
      + (t ? '<span title="' + esc(entry.timestamp || '') + '">' + esc(t) + '</span>' : '') + '</div>';
  }

  function renderEntry(entry) {
    var kind = entryKind(entry);
    var isSub = kind === 'sub_call' || kind === 'sub_result';
    var blocksHtml = (entry.blocks || []).map(function (b) { return renderBlock(b, entry.line, { sub: isSub }); }).join('');
    var el = document.createElement('div');
    var cls = 'sess-entry';
    var label = '';

    if (kind === 'user') { cls += ' sess-user'; }
    else if (kind === 'assistant') { cls += ' sess-assistant'; }
    else if (kind === 'thinking') { cls += ' sess-assistant'; }
    else {
      cls += ' sess-card';
      if (kind.indexOf('plan') === 0 || kind === 'question') { cls += ' sess-plan'; }
      if (isSub) { cls += ' sess-sub-card'; if (!hasMedia(entry)) { cls += ' sess-sub-only'; } }
      label = KIND_LABEL[kind] || '';
    }
    if (kind === 'assistant') { label = ''; }

    el.className = cls;
    el.setAttribute('data-lines', String(entry.line));
    el.innerHTML = metaHtml(entry, label) + blocksHtml;
    if (kind === 'user' || kind === 'assistant') { el.setAttribute('data-msg', kind); }

    return el;
  }

  function groupable(entry) {
    var k = entryKind(entry);
    return (k === 'tool_use' || k === 'tool_result') && !hasMedia(entry);
  }

  function firstTextBlock(entry) {
    if (!entry) { return null; }
    return (entry.blocks || []).filter(function (b) { return !!b.text; })[0] || null;
  }

  function toolSummary(callEntry, resultEntry) {
    var c = firstTextBlock(callEntry);
    var cwd = detail.workdir || null;
    if (c) {
      var named = /^tool: (\S+)/.exec(c.text) || /^(\w+)\(/.exec(c.text);
      var name = c.tool_name || (named ? named[1] : 'Tool');
      if (c.tool_name && c.file_path) { return { head: c.description || name, line: name + ' ' + relativize(c.file_path, cwd) }; }
      if (c.command) { return { head: c.description || name, line: summary(c.command) }; }
      return { head: c.description || name, line: summary(named ? c.text.replace(/^tool: \S+\s*-?\s*/, '').replace(/^\w+\((.*)\)$/, '$1') : c.text) };
    }
    var r = firstTextBlock(resultEntry);
    return { head: 'Tool output', line: r ? summary(r.text) : '' };
  }

  function toolBody(callEntry, resultEntry) {
    var html = '';
    [callEntry, resultEntry].forEach(function (entry) {
      if (!entry) { return; }
      if (entry === resultEntry && entry.timestamp) { html += metaHtml(entry, 'Output'); }
      html += (entry.blocks || []).map(function (b) { return renderBlock(b, entry.line, { sub: false }); }).join('');
    });
    return html;
  }

  function renderToolCall(callEntry, resultEntry) {
    var s = toolSummary(callEntry, resultEntry);
    var d = document.createElement('details');
    d.className = 'sess-tool';
    d.setAttribute('data-lines', lineAttr([callEntry, resultEntry]));
    var timed = callEntry || resultEntry;
    var time = timed && timed.timestamp ? relTime(timed.timestamp) : '';
    d.innerHTML = '<summary><b>' + esc(s.head) + '</b><span>' + esc(s.line) + '</span>'
      + (time ? '<span class="sess-tool-time" title="' + esc(timed.timestamp) + '">' + esc(time) + '</span>' : '')
      + '</summary><div class="sess-tool-body">' + toolBody(callEntry, resultEntry) + '</div>';
    d._call = callEntry;

    return d;
  }

  function upgradeToolCall(el, resultEntry) {
    el.setAttribute('data-lines', lineAttr([el._call, resultEntry]));
    el.querySelector('.sess-tool-body').innerHTML = toolBody(el._call, resultEntry);
  }

  function newTailState() { return { pendingCall: null }; }
  var tail = newTailState();

  // Renders `entries` into `container`; returns the top-level nodes created or extended.
  function renderEntries(entries, state, container) {
    var touched = [];
    entries.forEach(function (entry) {
      // Kept for the Markdown export: what was actually loaded on this device, which
      // is also what the offline cache can serve.
      if (entry && typeof entry.line === 'number' && !loaded[entry.line]) {
        loaded[entry.line] = entry;
      }
      if (!groupable(entry)) {
        state.pendingCall = null;
        var el = renderEntry(entry);
        container.appendChild(el);
        touched.push(el);
        return;
      }
      if (entryKind(entry) === 'tool_use') {
        var callEl = renderToolCall(entry, null);
        container.appendChild(callEl);
        touched.push(callEl);
        state.pendingCall = callEl;
        return;
      }
      if (state.pendingCall) {
        upgradeToolCall(state.pendingCall, entry);
        if (touched.indexOf(state.pendingCall) === -1) { touched.push(state.pendingCall); }
        state.pendingCall = null;
        return;
      }
      var orphan = renderToolCall(null, entry);
      container.appendChild(orphan);
      touched.push(orphan);
    });

    return touched;
  }

  // ======================================================================
  // transcript state: first page, older pages, live tail
  // ======================================================================

  // Bumped on every reset so a response that was already in flight cannot paint into the new transcript.
  var gen = 0;
  var T = { newest: null, nextBefore: null, hasMore: false, loading: false, agentSessionId: detail.agent_session_id || null, jump: boot.jumpLine || null };
  var pending = [];

  function showEmpty() {
    $('sess-empty').hidden = listEl.children.length > 0;
  }

  function nearBottom() {
    return scroller.scrollHeight - scroller.scrollTop - scroller.clientHeight < 140;
  }
  function toBottom() {
    scroller.scrollTop = scroller.scrollHeight;
    // Images and code blocks can still grow after this paint; settle once more on the next frame.
    if (window.requestAnimationFrame) { requestAnimationFrame(function () { scroller.scrollTop = scroller.scrollHeight; }); }
    $('sess-newdot').hidden = true;
  }
  function historyUrl(extra) {
    var p = { session: session, limit: 30 };
    if (prefs.reasoning) { p.include_thinking = 1; }
    Object.keys(extra).forEach(function (k) { p[k] = extra[k]; });

    if (ARCH) {
      delete p.session;
      p.agent_session_id = session;
      delete p.include_thinking;

      return '/archived-history?' + qs(p);
    }

    return '/history?' + qs(p);
  }

  function setOlderButtons() {
    $('sess-older').hidden = !T.hasMore;
  }

  function flash(el, cls) {
    el.classList.add(cls);
    setTimeout(function () { el.classList.remove(cls); }, 3200);
  }

  function resetTranscript() {
    listEl.innerHTML = '';
    raws = [];
    pending = [];
    loaded = {};
    tail = newTailState();
    T.newest = null; T.nextBefore = null; T.hasMore = false;
    gen++;
  }

  // First page (the latest, or the one ending at a search hit).
  function loadFirstPage(jumpLine) {
    T.loading = true;
    var extra = jumpLine ? { before: jumpLine + 1 } : {};
    var myGen = gen;

    return getJson(historyUrl(extra)).then(function (data) {
      if (myGen !== gen) { return; }
      T.loading = false;
      if (!data || !data.ok) { showEmpty(); return; }
      var entries = data.entries || [];
      renderEntries(entries, tail, listEl);
      entries.forEach(function (e) { T.newest = e.line; });
      T.nextBefore = data.next_before == null ? null : data.next_before;
      T.hasMore = !!data.has_more;
      setOlderButtons();
      showEmpty();
      showReply();
      $('sess-jump').hidden = !jumpLine;
      // Archived pages never poll, so a search-hit page ends at the hit until the person asks for more.
      setNewerButton(ARCH && !!jumpLine);
      if (jumpLine) {
        var target = listEl.querySelector('[data-lines~="' + jumpLine + '"]');
        if (target) { target.scrollIntoView({ block: 'center' }); flash(target, 'sess-hl-jump'); }
      } else {
        toBottom();
      }
    }).catch(function () { T.loading = false; });
  }

  function setNewerButton(on) {
    var box = $('sess-newer');
    if (box) { box.hidden = !on; }
  }

  function loadNewer() {
    if (T.loading || T.newest === null) { return Promise.resolve(); }
    T.loading = true;
    var myGen = gen;
    var limit = 50;

    return getJson(historyUrl({ after: T.newest, limit: limit })).then(function (data) {
      if (myGen !== gen) { return; }
      T.loading = false;
      if (!data || !data.ok) { toast((data && data.message) || 'Could not load newer messages', true); return; }
      var fresh = (data.entries || []).filter(function (e) { return e.line > T.newest; });
      var frag = document.createDocumentFragment();
      renderEntries(fresh, tail, frag);
      fresh.forEach(function (e) { T.newest = e.line; });
      listEl.appendChild(frag);
      // after has no has_more: a short page means the end of the transcript.
      if ((data.entries || []).length < limit) { setNewerButton(false); }
    }).catch(function () { T.loading = false; toast('Network error', true); });
  }

  function loadOlder(untilUser) {
    if (T.loading || !T.hasMore || T.nextBefore == null) { return Promise.resolve(); }
    T.loading = true;
    var extra = { before: T.nextBefore };
    if (untilUser) { extra.until_user = 1; }

    var myGen = gen;

    return getJson(historyUrl(extra)).then(function (data) {
      if (myGen !== gen) { return; }
      T.loading = false;
      if (!data || !data.ok) { toast((data && data.message) || 'Could not load older messages', true); return; }
      var frag = document.createDocumentFragment();
      var older = renderEntries(data.entries || [], newTailState(), frag);
      var before = scroller.scrollHeight;
      listEl.insertBefore(frag, listEl.firstChild);
      scroller.scrollTop += scroller.scrollHeight - before;
      older.forEach(function (n) { flash(n, 'sess-hl-jump'); });
      T.nextBefore = data.next_before == null ? null : data.next_before;
      T.hasMore = !!data.has_more;
      setOlderButtons();
    }).catch(function () { T.loading = false; toast('Network error', true); });
  }

  // Pending (optimistic) entries ---------------------------------------
  function addPending(text, pairs) {
    var el = renderEntry({ role: 'user', blocks: [{ kind: 'text', text: text }], line: 0, timestamp: null });
    if (pairs) { var body = el.querySelector('[data-line]'); if (body) { body.innerHTML = answerRows(pairs); } }
    el.classList.add('sess-pending');
    el.removeAttribute('data-lines');
    el.querySelector('.sess-meta').innerHTML = '<span class="pending-note">Sending…</span>';
    listEl.appendChild(el);
    var item = { el: el, text: text.trim(), at: Date.now(), pairs: pairs || null };
    pending.push(item);
    renderArchiveReady();
    showEmpty();
    toBottom();

    return item;
  }
  function removePending(item) {
    if (!item) { return; }
    if (item.el.parentNode) { item.el.parentNode.removeChild(item.el); }
    pending = pending.filter(function (p) { return p !== item; });
    renderArchiveReady();
  }
  function reconcilePending(fresh) {
    if (!pending.length) { return; }
    var texts = [];
    fresh.forEach(function (e) {
      if (entryKind(e) !== 'user') { return; }
      (e.blocks || []).forEach(function (b) { if (b.kind === 'text') { texts.push(String(b.text).trim()); } });
    });
    if (!texts.length) { return; }
    pending.slice().forEach(function (p) {
      var matched = texts.some(function (t) { return t === p.text || t.indexOf(p.text) !== -1 || p.text.indexOf(t) !== -1; });
      if (matched || Date.now() - p.at > 20000) { removePending(p); }
    });
  }

  // Live tail ------------------------------------------------------------
  function pollHistory(wasNear) {
    var extra = { limit: 50 };
    if (T.newest !== null) { extra.after = T.newest; }
    var myGen = gen;

    return getJson(historyUrl(extra)).then(function (data) {
      if (myGen !== gen || !data || !data.ok) { return; }
      var fresh = (data.entries || []).filter(function (e) { return T.newest === null || e.line > T.newest; });
      if (!fresh.length) { return; }
      reconcilePending(fresh);
      var frag = document.createDocumentFragment();
      var touched = renderEntries(fresh, tail, frag);
      fresh.forEach(function (e) { T.newest = e.line; });
      listEl.appendChild(frag);
      touched.forEach(function (n) { flash(n, 'sess-hl-new'); });
      showEmpty();
      showReply();
      if (wasNear) { toBottom(); } else { $('sess-newdot').hidden = false; }
    }).catch(function () {});
  }

  // ======================================================================
  // blocked prompts (single, free-text, multi-question; also an in-transcript question block)
  // ======================================================================

  function pendingQuestionText(block) {
    var first = block.questions && block.questions[0];
    return block.question || (first && first.question) || '';
  }

  function pendingStaticHtml(isMulti, questions) {
    var html = '';

    if (isMulti) {
      html += '<ul class="sess-answered">' + questions.map(function (q) { return '<li>' + esc(q.question || '') + '</li>'; }).join('') + '</ul>';
    }

    return html + '<p class="sess-answered sess-qwait-note">Waiting for your answer below.</p>';
  }

  // One answer surface only: the prompt panel at the bottom of the page
  // (#sess-prompt) already shows these questions with their options and
  // typed answers. Drawing an actionable copy here too showed the same
  // prompt twice - buttons in the transcript, radios in the panel below.
  // Matched on the first question text (what blocked_reason carries), and
  // only when a live prompt is actually showing, so a stale "running" tool
  // part from an already-answered question keeps its history rendering.
  function pendingPromptMatches(block) {
    return !ARCH && !!detail && !!detail.blocked_reason && pendingQuestionText(block) === detail.blocked_reason;
  }

  function settlePendingQuestions(d) {
    if (ARCH || !d || !d.blocked_reason) { return; }

    var cards = listEl.querySelectorAll('.sess-qblock[data-pending="1"]');

    for (var i = 0; i < cards.length; i++) {
      var card = cards[i];

      if (card.getAttribute('data-question') !== d.blocked_reason) { continue; }

      var controls = card.querySelectorAll('[data-prompt-options], [data-multi], .sess-free');

      for (var j = 0; j < controls.length; j++) {
        if (controls[j].parentNode) { controls[j].parentNode.removeChild(controls[j]); }
      }

      if (!card.querySelector('.sess-qwait-note')) {
        var note = document.createElement('p');
        note.className = 'sess-answered sess-qwait-note';
        note.textContent = 'Waiting for your answer below.';
        card.appendChild(note);
      }
    }
  }

  function questionBlock(block, line) {
    var questions = Array.isArray(block.questions) ? block.questions : [];
    var isMulti = questions.length > 1 || (questions[0] && (questions[0].multiSelect === true || questions[0].multiple === true));
    var title = block.question || block.text || 'Waiting on input';
    var live = block.pending && !ARCH;
    var html = '<div class="sess-qblock" data-line="' + line + '"' + (live ? ' data-pending="1" data-question="' + esc(pendingQuestionText(block)) + '"' : '') + '>';
    if (block.header) { html += '<span class="sess-label">' + esc(block.header) + '</span>'; }
    if (!isMulti) { html += '<p class="sess-desc">' + esc(title) + '</p>'; }
    if (live && pendingPromptMatches(block)) { html += pendingStaticHtml(isMulti, questions); }
    else if (block.pending && isMulti) { html += UiPrompt.multiForm(questions, 'page', detail); }
    else if (block.pending && block.options && block.options.length) { html += UiPrompt.optionButtons(block.options, 'page'); }
    else if (block.options && block.options.length) {
      html += '<ul class="sess-answered">' + block.options.map(function (o) { return '<li>' + o.number + '. ' + esc(o.label) + '</li>'; }).join('') + '</ul>';
    }
    var rows = block.answer ? (parseAnswered(block.answer_output) || (questions.length === 1 ? [{ q: questions[0].question || title, a: block.answer }] : null)) : null;
    if (rows) { html += answerRows(rows); }
    else if (block.answer) { html += '<p class="sess-answered">Answered: ' + esc(block.answer) + '</p>'; }
    else if (block.pending) { html += '<p class="sess-answered">Awaiting your answer</p>'; }

    return html + '</div>';
  }

  var lastPromptKey = null;
  var answerPending = false;

  // The agent's own words before the question, when the transcript has them; filled by showReply().
  var REPLY_SLOT = '<details class="sess-reply" id="sess-prompt-reply" hidden><summary>What the agent said before asking</summary><div class="sess-text"></div></details>';

  function promptHtml(d) {
    var html = REPLY_SLOT;
    if (d.prompt_external) {
      return html + '<p class="ui-small">' + UiPrompt.EXTERNAL_NOTE + '</p>';
    }
    // A question form already shows its questions; repeating the first one as a heading only confuses (several questions).
    if (d.prompt_questions && d.prompt_questions.length) {
      return html + UiPrompt.multiForm(d.prompt_questions, 'page', d);
    }
    if (d.blocked_reason) { html += UiPrompt.briefHtml(d.blocked_reason) || '<h3>' + esc(d.blocked_reason) + '</h3>'; }
    if (d.prompt_context) { html += codeBlock(d.prompt_context, UiPrompt.contextTag(d)); }
    if (d.prompt_is_folder_trust) { html += '<p class="ui-small">' + UiPrompt.FOLDER_TRUST_NOTE + '</p>'; }
    if (d.prompt_options && d.prompt_options.length) { html += UiPrompt.optionButtons(UiPrompt.withDescriptions(d.prompt_options, d.prompt_tool_input), 'page'); }
    html += '<button type="button" class="ui-btn ui-btn-quiet" data-act="more-context">More context</button>';

    return html;
  }

  // The latest assistant text of the current turn (nothing after it from the user), from what is on screen.
  function precedingReply() {
    var kids = listEl.children;
    for (var i = kids.length - 1; i >= 0; i--) {
      if (kids[i].classList.contains('sess-pending')) { continue; }
      var kind = kids[i].getAttribute('data-msg');
      if (kind === 'user') { return null; }
      if (kind === 'assistant') {
        var copy = kids[i].querySelector('.sess-actions [data-act="copy"]');
        return copy ? raws[parseInt(copy.getAttribute('data-raw'), 10)] : null;
      }
    }

    return null;
  }

  function showReply() {
    var slot = $('sess-prompt-reply');
    if (!slot) { return; }
    var text = precedingReply();
    if (text === (slot._text || null)) { return; }
    slot._text = text;
    slot.hidden = !text;
    slot.open = !!text;
    slot.querySelector('.sess-text').innerHTML = text ? markdown(text) : '';
  }

  function renderPrompt(d) {
    var key = JSON.stringify([d.blocked_reason || null, d.prompt_context || null, d.prompt_options || null, d.prompt_questions || null, d.prompt_external || null, d.prompt_tool_input || null]);
    // A poll that changes nothing must not rebuild: it would drop a half-typed reply and the scroll position.
    if (key === lastPromptKey) { return false; }
    lastPromptKey = key;
    answerPending = false;
    if (!d.blocked_reason) { promptEl.innerHTML = ''; return true; }
    promptEl.innerHTML = '<div class="sess-prompt" id="sess-prompt-card">' + promptHtml(d) + '</div>';
    settlePendingQuestions(d);
    showReply();
    // A terminal session's prompt is shown, not answerable.
    if (d.runtime !== 'headless') {
      Array.prototype.forEach.call(promptEl.querySelectorAll('button:not([data-act="more-context"]), input, textarea'), function (c) { c.disabled = true; });
    }

    return true;
  }

  // Codex "open asks" (the [ask] marker): one block per open ask, listed independently of a pending permission prompt.
  var asksEl = $('sess-asks');
  var lastAsksKey = null;
  var openAsks = [];
  function renderAsks(d) {
    if (!asksEl) { return; }
    var field = d.record && d.record.asks;
    var all = field && Array.isArray(field.value) ? field.value : [];
    var open = all.filter(function (a) { return a && a.state === 'open'; });
    open.sort(function (a, b) { return (a.asked_at || 0) - (b.asked_at || 0); });
    var readOnly = ARCH || d.writable === false;
    var answerable = !readOnly && d.runtime === 'headless';
    var key = JSON.stringify([open, readOnly, answerable]);
    // A poll that changes nothing about the open asks must not rebuild: it would drop focus and the scroll position.
    if (key === lastAsksKey) { return; }
    lastAsksKey = key;
    openAsks = open;
    if (!open.length) { asksEl.innerHTML = ''; return; }
    var lock = answerable ? '' : ' disabled';
    asksEl.innerHTML = '<div class="sess-asks"><h3>Open questions</h3>' + open.map(function (a) {
      var id = esc(a.id);
      return '<div class="sess-ask" data-ask-id="' + id + '"><p class="sess-ask-q">' + esc(a.question) + '</p><div class="sess-ask-actions">'
        + (a.options || []).map(function (o, i) {
          return '<button type="button" class="ui-btn" data-act="ask-answer" data-ask-id="' + id + '" data-option-index="' + i + '"' + lock + '>' + esc(o) + '</button>';
        }).join('')
        + '<button type="button" class="ui-btn" data-act="ask-reply" data-ask-id="' + id + '"' + lock + '>Reply</button>'
        + '<button type="button" class="ui-btn" data-act="ask-dismiss" data-ask-id="' + id + '"' + (readOnly ? ' disabled' : '') + '>Dismiss</button>'
        + '</div></div>';
    }).join('') + '</div>';
  }

  function findAsk(id) {
    for (var i = 0; i < openAsks.length; i++) { if (openAsks[i].id === id) { return openAsks[i]; } }
    return null;
  }
  function askPrefix(id) { return 'Answer to ask ' + id + ': '; }
  function askAnswer(el) {
    var ask = findAsk(el.getAttribute('data-ask-id'));
    var option = ask && ask.options ? ask.options[parseInt(el.getAttribute('data-option-index'), 10)] : null;
    if (typeof option !== 'string') { return; }
    sendMessage(askPrefix(ask.id) + option);
  }
  function askReply(el) {
    var id = el.getAttribute('data-ask-id');
    if ($('sess-compose').hidden) { toast('Answer the prompt above first', true); return; }
    textEl.value = askPrefix(id);
    grow(); updateSend();
    save(DRAFT_KEY, textEl.value);
    textEl.focus();
    textEl.setSelectionRange(textEl.value.length, textEl.value.length);
  }
  function askDismiss(el) {
    var id = el.getAttribute('data-ask-id');
    el.disabled = true;
    post('/session_ask_dismiss.php', { session: session, ask_id: id }).then(function (res) {
      if (res && res.ok) { pollNow(); return; }
      el.disabled = false;
      toast((res && res.message) || 'Could not dismiss the question', true);
    }).catch(function () {
      el.disabled = false;
      toast('Network error: the question was not dismissed', true);
    });
  }

  function markPending(card, on) {
    answerPending = on;
    if (card) { card.classList.toggle('is-pending', on); }
  }

  function afterAnswer(res, card, optimistic, okFallback) {
    if (res && res.ok) {
      if (optimistic && optimistic.pairs) { rememberAnswers(optimistic.pairs); }
      renderThinking({ working: false, blocked_reason: null }, true);
      // The request only waits for the keys to be sent; the agent needs a moment to move past the prompt.
      setTimeout(pollNow, 300);
      return;
    }
    markPending(card, false);
    removePending(optimistic);
    toast((res && res.message) || okFallback, true);
    pollNow();
  }

  function confirmAnswer(label) {
    return !prefs.confirm || window.confirm('Send "' + label + '" to this session?');
  }

  // A one-question AskUserQuestion on screen: its question and the answer as rows (null for a permission prompt).
  function singleQuestionPairs(answer) {
    var input = detail.prompt_tool_name === 'AskUserQuestion' ? detail.prompt_tool_input : null;
    var q = input && Array.isArray(input.questions) && input.questions.length === 1 ? input.questions[0].question : null;
    return q ? [{ q: q, a: answer }] : null;
  }

  function answerPlain(btn) {
    var label = btn.getAttribute('data-label');
    if (!confirmAnswer(label)) { return; }
    var card = closest(btn, '.sess-prompt, .sess-qblock');
    markPending(card, true);
    var opt = addPending(label, singleQuestionPairs(label));
    post('/answer_prompt.php', { session: session, option: btn.getAttribute('data-option'), expected_label: label })
      .then(function (res) { afterAnswer(res, card, opt, 'Failed to send answer'); })
      .catch(function () { afterAnswer(null, card, opt, 'Network error: answer not sent'); });
  }

  function answerFree(btn) {
    var wrap = closest(btn, '.sess-free');
    var ta = wrap.querySelector('textarea');
    var text = ta.value.trim();
    if (!text) { ta.focus(); return; }
    var scope = closest(btn, '.sess-prompt, .sess-qblock');
    var reveal = scope.querySelector('[data-act="reveal-free"]');
    var card = scope;
    markPending(card, true);
    var opt = addPending(text, singleQuestionPairs(text));
    post('/answer_prompt.php', { session: session, option: reveal ? reveal.getAttribute('data-option') : '0', text: text })
      .then(function (res) { afterAnswer(res, card, opt, 'Failed to send reply'); })
      .catch(function () { afterAnswer(null, card, opt, 'Network error: reply not sent'); });
  }

  function answerMulti(btn) {
    var wrap = closest(btn, '[data-multi]');
    var collected = UiPrompt.collect(wrap);
    if (collected === null) { toast('Please answer every question before sending.', true); return; }
    var card = closest(btn, '.sess-prompt, .sess-qblock');
    markPending(card, true);
    var opt = addPending(collected.summary, collected.pairs);
    post('/answer_multi_question.php', { session: session, answers: JSON.stringify(collected.answers) })
      .then(function (res) { afterAnswer(res, card, opt, 'Failed to send answers'); })
      .catch(function () { afterAnswer(null, card, opt, 'Network error: answers not sent'); });
  }

  // ======================================================================
  // header, working indicator, error, footer state
  // ======================================================================

  function statusOf(d) { return d.blocked_reason ? 'blocked' : (d.working ? 'working' : 'idle'); }

  function profileChip(d) {
    if ((d.agent || 'claude') !== 'claude') { return ''; }
    var profile = String(d.profile || 'personal');
    var label = profile.charAt(0).toUpperCase() + profile.slice(1);
    return '<span class="ui-chip ui-chip-profile' + (profile.toLowerCase() === 'work' ? ' ui-chip-work' : '') + '">' + esc(label) + '</span>';
  }

  var archiveButton = $('sess-archive-ready');
  var archiveOffer = $('sess-archive-offer');
  function renderArchiveReady() {
    if (!archiveOffer) { return; }
    var message = detail.last_message;
    var blocks = message && message.role === 'assistant' ? (message.blocks || []) : [];
    var last = blocks[blocks.length - 1];
    var text = last && last.kind === 'text' ? String(last.text || '').trim() : '';
    var finalLine = text.split('\n').pop().trim();
    var ready = /^(?:\*\*|__)?(?:safe to archive(?: this session)?|all planned work is done)[.!]?(?:\*\*|__)?[.!]?$/i.test(finalLine);
    archiveOffer.hidden = !ready || !detail.agent_session_id || !!detail.last_turn_error
      || statusOf(detail) !== 'idle' || (!!detail.status && detail.status !== 'idle') || pending.length > 0;
  }

  if (archiveButton instanceof HTMLButtonElement) {
    archiveButton.addEventListener('click', function () {
      if (archiveOffer.hidden || archiveButton.disabled) { return; }
      if (!window.confirm('Archive “' + (detail.title || session) + '”? You can resume it from the archive.')) { return; }
      var id = detail.agent_session_id;
      archiveButton.disabled = true;
      archiveIdle({ action: 'archive_idle', session: session }, id);
    });
  }

  function archiveIdle(params, id) {
    post('/action', params).then(function (result) {
      if (result.ok) {
        window.location.href = '/archived-session?agent_session_id=' + encodeURIComponent(id);
        return;
      }
      // The host refuses to archive an unfinished session; confirming resends with a reason kept on the ledger.
      if (result.needs_archive_confirm && !params.force_archive) {
        var reason = window.prompt(result.message + '\n\nArchive anyway? Reason (kept on the ledger):', '');
        if (reason !== null) {
          archiveIdle({ action: params.action, session: params.session, force_archive: reason.trim() === '' ? 'Confirmed on the dashboard' : reason.trim() }, id);
          return;
        }
        archiveButton.disabled = false;
        return;
      }
      archiveButton.disabled = false;
      toast(result.message || 'Could not archive the session', true);
      pollNow();
    }).catch(function () {
      archiveButton.disabled = false;
      toast('Network error: could not archive the session', true);
    });
  }

  function projectChip(p, color) {
    if (!p || !p.label || p.key === 'other') { return ''; }
    return '<span class="ui-chip ui-chip-project sess-project" data-color="' + Number(color || 0) + '">' + esc(p.label) + '</span>';
  }

  function renderHeader(d) {
    var title = d.title || d.name || session;
    $('sess-title').textContent = title;
    document.title = (d.blocked_reason ? '(!) ' : '') + title;
    var status = statusOf(d);
    var bits = ['<i class="ui-dot ui-dot-' + status + '" role="img" aria-label="' + (status === 'blocked' ? 'needs input' : status) + '"></i>'];
    bits.push('<span>' + (status === 'blocked' ? 'needs input' : status) + '</span>');
    bits.push(projectChip(d.inbox && d.inbox.project, d.project_color));
    if (d.agent && d.agent !== 'claude') { bits.push('<span class="ui-chip ui-agent-' + esc(d.agent) + '">' + esc(d.agent_label || d.agent) + '</span>'); }
    bits.push(profileChip(d));
    if (d.runtime !== 'headless') { bits.push('<span class="ui-chip ui-chip-warn">Terminal, read only</span>'); }
    if (d.git_branch) { bits.push('<span>' + esc(d.git_branch) + '</span>'); }
    $('sess-sub').innerHTML = bits.join('');
  }

  function renderArchivedHeader(d) {
    var title = d.title || session;
    $('sess-title').textContent = title;
    document.title = title;
    var bits = ['<span class="ui-chip">Archived</span>', projectChip(d.project, d.project_color)];
    if (d.agent && d.agent !== 'claude') { bits.push('<span class="ui-chip ui-agent-' + esc(d.agent) + '">' + esc(d.agent_label || d.agent) + '</span>'); }
    bits.push(profileChip(d));
    if (d.last_activity) { bits.push('<span>' + esc(relTime(new Date(d.last_activity * 1000).toISOString())) + '</span>'); }
    $('sess-sub').innerHTML = bits.join('');
  }

  var lastThinking = null;
  function renderThinking(d, optimistic) {
    var show = (!!d.working || !!optimistic) && !d.blocked_reason;
    if (show === lastThinking) { return; }
    lastThinking = show;
    thinkingEl.innerHTML = show
      ? '<div class="sess-working"><span class="ui-row"><span class="ui-thinking"><i></i><i></i><i></i></span>Working…</span></div>'
      : '';
    stopBtn.hidden = !show || d.agent === 'ollama' ? true : false;
    if (show && nearBottom()) { toBottom(); }
  }

  var lastError = null;
  function renderError(d) {
    var text = d.last_turn_error || null;
    if (text === lastError) { return; }
    lastError = text;
    errorEl.innerHTML = text ? '<div class="sess-error"><b>' + esc(d.agent_label || 'The agent') + ' reported a problem</b><br>' + esc(text) + '</div>' : '';
  }

  // A turn that ended on an exhausted quota says so in its last message, and
  // that is the one moment a wake-up at the reset is the useful next move.
  var QUOTA_TEXT_RE = /you'?ve hit your (?:usage|session|weekly|daily) limit|(?:usage|session|weekly|daily) limit (?:has been )?(?:reached|exceeded)|quota (?:exceeded|exhausted)|insufficient quota|rate limit (?:reached|exceeded)|too many requests|\b429\b/i;
  var lastQuotaText = '';
  function quotaText(d) {
    if (statusOf(d) !== 'idle') { return ''; }
    var message = d.last_message;
    if (!message || message.role !== 'assistant' || !Array.isArray(message.blocks)) { return ''; }
    var last = message.blocks[message.blocks.length - 1];
    var text = last && last.kind === 'text' ? String(last.text || '').trim() : '';
    if (!text || text.length > 800 || !QUOTA_TEXT_RE.test(text)) { return ''; }
    return text;
  }
  function renderQuotaWake(d) {
    var box = $('sess-quota-wake');
    if (!box) { return; }
    lastQuotaText = quotaText(d);
    var lowReset = !lastQuotaText && statusOf(d) === 'idle' && UiSession.api.quotaLowReset ? UiSession.api.quotaLowReset() : null;
    // A queued wake-up already covers the reset: offering another schedule
    // action would only duplicate it, so the footer chip takes over.
    var scheduled = UiSession.api.scheduledWakeCount ? UiSession.api.scheduledWakeCount() : 0;
    var show = scheduled === 0 && (lastQuotaText !== '' || lowReset !== null);
    box.hidden = !show || statusOf(d) !== 'idle';
    // One schedule action at a time: while this note is up it owns the reset,
    // and the flow band's own "Wait for reset" buttons would be a duplicate.
    var bandResets = document.querySelector('.sess-col [data-flow-where="session"] .ui-flow-resets');
    if (bandResets) { bandResets.style.display = scheduled > 0 || show ? 'none' : ''; }
    if (show) {
      $('sess-quota-why').textContent = lastQuotaText !== ''
        ? 'The account has reached its usage limit. Schedule a wake-up for when it resets.'
        : 'A quota window is 5% or less from full. Schedule a wake-up for when it resets.';
    }
  }
  if ($('sess-quota-schedule')) {
    $('sess-quota-schedule').addEventListener('click', function () { UiSession.api.openQuotaWake(); });
  }

  function renderFooter(d) {
    var blocked = !!d.blocked_reason;
    var terminal = d.runtime !== 'headless';
    var readOnly = d.writable === false || terminal;
    var note = $('sess-compose-note');
    $('sess-compose').hidden = blocked || readOnly;
    note.hidden = !(blocked || readOnly);
    note.textContent = terminal ? (blocked ? 'This prompt is waiting in a terminal. Take the session over (session details) to answer it.'
      : 'This session runs in a terminal and is read only here. Take it over (session details) to continue it headless.')
      : readOnly ? (d.read_only_reason || 'This session is currently read-only.')
      : (d.prompt_external ? 'Open Codex Remote to answer this prompt and continue.' : 'Answer the prompt above to continue.');
    stopBtn.hidden = !(d.working && !blocked) || d.agent === 'ollama';
    sendBtn.textContent = d.working ? 'Queue' : 'Send';
    UiSession.api.controlsSummary(d);
    $('sess-bottom').classList.toggle('ui-btn-warn', blocked);
    sizeFooter();
  }

  function sizeFooter() {
    var h = $('sess-footer').offsetHeight;
    document.documentElement.style.setProperty('--footer-h', h + 'px');
  }

  function render(d) {
    detail = d;
    var tagsEl = $('sess-tags');
    if (tagsEl) {
      tagsEl.textContent = '';
      (d.tags || []).forEach(function (tag) {
        var chip = document.createElement('span');
        chip.className = 'ui-chip ui-chip-tag';
        chip.textContent = tag;
        tagsEl.appendChild(chip);
      });
    }
    renderHeader(d);
    renderThinking(d, false);
    renderError(d);
    renderQuotaWake(d);
    renderArchiveReady();
    var near = nearBottom();
    var changed = renderPrompt(d);
    renderAsks(d);
    renderFooter(d);
    UiSession.api.onDetail(d);
    if (changed && near) { toBottom(); }
    markSeen(d);
  }

  // The dashboard's unread markers: the newest line the page has shown. Posted after the first render and
  // again when the line moved, at most every 20 s, and never from a hidden tab.
  var SEEN_EVERY_MS = 20000;
  var seen = { at: 0, line: null };
  function markSeen(d) {
    if (document.hidden || !window.UiInbox) { return; }
    var line = d.last_message && typeof d.last_message.line === 'number' ? d.last_message.line : null;
    var now = Date.now();
    if (seen.at && (line === seen.line || now - seen.at < SEEN_EVERY_MS)) { return; }
    seen.at = now;
    seen.line = line;
    UiInbox.markSeen(session);
  }

  // ======================================================================
  // compose: send / queue / stop / attach
  // ======================================================================

  var attachments = [];
  var DRAFT_KEY = 'v2s-draft:' + session;

  function grow() {
    textEl.style.height = 'auto';
    textEl.style.height = Math.min(textEl.scrollHeight + 2, 144) + 'px';
    sizeFooter();
  }
  function updateSend() {
    sendBtn.disabled = textEl.value.trim() === '' && attachments.length === 0;
  }
  function setStatus(text) {
    var el = $('sess-compose-status');
    el.textContent = text || '';
    el.hidden = !text;
    sizeFooter();
  }
  function renderAttached() {
    var el = $('sess-attached');
    el.hidden = attachments.length === 0;
    el.innerHTML = attachments.map(function (a, i) {
      return '<span class="sess-chip-x"><span>' + esc(a.filename) + '</span><button type="button" data-act="unattach" data-i="' + i + '" aria-label="Remove ' + esc(a.filename) + '">&times;</button></span>';
    }).join('');
    sizeFooter();
  }

  // A text given by a caller (an ask answer) is sent as is: the composer's text, draft and attachments stay untouched.
  function sendMessage(given) {
    var own = typeof given === 'string';
    var text = own ? given : textEl.value;
    var files = own ? [] : attachments;
    if (text.trim() === '' && !files.length) { return; }
    if (!own) {
      textEl.disabled = true;
      sendBtn.disabled = true;
    }
    setStatus('');
    // The same "[Attached: path]" lines the host agent adds, so the optimistic bubble matches the real entry.
    var lines = files.map(function (a) { return '[Attached: ' + a.path + ']'; });
    var shown = lines.length === 0 ? text : (text ? text.replace(/\s*$/, '') + '\n' : '') + lines.join('\n');
    var item = addPending(shown);
    post('/session_send.php', { session: session, message: text, attachments: files.map(function (a) { return a.path; }) })
      .then(function (res) {
        if (res && res.ok) {
          if (res.message === 'Message queued') { item.el.querySelector('.pending-note').textContent = 'Queued'; }
          if (!own) {
            textEl.value = '';
            attachments = [];
            drop(DRAFT_KEY);
            renderAttached();
            grow();
          }
          pollNow();
        } else {
          removePending(item);
          if (own) { toast((res && res.message) || 'Failed to send message.', true); } else { setStatus((res && res.message) || 'Failed to send message.'); }
        }
      })
      .catch(function () {
        removePending(item);
        if (own) { toast('Network error: message not sent.', true); } else { setStatus('Network error: message not sent.'); }
      })
      .then(function () { if (!own) { textEl.disabled = false; updateSend(); } });
  }

  if (typeof UiCanned !== 'undefined') {
    var savedBtn = $('sess-compose').querySelector('[data-act="saved-open"]');
    if (savedBtn) {
      UiCanned.attach({ csrf: csrf, toast: toast });
      // No recipient list here, so entries that carry one are hidden and saves never set it.
      UiCanned.bind(savedBtn, { field: textEl, showListed: false });
    }
  }

  // Dictation: the review panel sends the text it was given, so it goes through the normal send path.
  if (window.UiVoice && $('sess-mic')) {
    window.UiVoice.attach({
      button: $('sess-mic'),
      title: 'Dictate a message',
      sendLabel: 'Send',
      onSend: function (text) {
        textEl.value = textEl.value.trim() === '' ? text : textEl.value.replace(/\s*$/, '') + '\n' + text;
        grow(); updateSend();
        sendMessage();
      }
    });
  }

  // Keyboard dictation: a pause after a phrase-sized insert offers Send / Add more / Clear.
  if (window.UiVoice && $('sess-compose')) {
    window.UiVoice.watch({
      field: textEl,
      before: $('sess-compose').querySelector('.sess-composerow'),
      sendLabel: 'Send',
      onSend: function () { sendMessage(); }
    });
  }

  function stopTurn() {
    if (!window.confirm('Stop the current turn?')) { return; }
    stopBtn.disabled = true;
    post('/session_escape.php', { session: session }).then(function (res) {
      stopBtn.disabled = false;
      toast(res.ok ? 'Interrupted' : (res.message || 'Could not interrupt'), !res.ok);
      setTimeout(pollNow, 400);
    }).catch(function () { stopBtn.disabled = false; toast('Network error', true); });
  }

  function uploadFile(file) {
    var fd = new FormData();
    fd.append('session', session);
    fd.append('csrf_token', csrf);
    fd.append('file', file);

    return fetch('/upload_file.php', { method: 'POST', credentials: 'same-origin', body: fd }).then(parse).then(function (res) {
      if (res && res.ok) { attachments.push({ path: res.path, filename: res.filename, size: res.size }); return true; }
      setStatus('Failed to upload ' + file.name + ': ' + ((res && res.message) || 'unknown error'));
      return false;
    }).catch(function () { setStatus('Network error: ' + file.name + ' not uploaded.'); return false; });
  }

  function onFiles(files) {
    var list = Array.prototype.slice.call(files);
    setStatus('Uploading…');
    var chain = Promise.resolve();
    list.forEach(function (f) { chain = chain.then(function () { return uploadFile(f); }); });
    chain.then(function () {
      if (attachments.length) { setStatus(''); }
      renderAttached(); updateSend();
      UiSession.api.refreshFiles();
    });
  }

  // ======================================================================
  // scroll navigation: one message up / down ignoring tool calls
  // ======================================================================

  function messages() {
    // A hidden message (display:none) reports a zero rect, which would read as "above the viewport".
    return Array.prototype.slice.call(listEl.querySelectorAll('[data-msg]')).filter(function (el) { return el.getClientRects().length > 0; });
  }
  function atBottom() {
    return scroller.scrollHeight - scroller.scrollTop - scroller.clientHeight < 2;
  }
  function hasNewerPages() {
    var box = $('sess-newer');
    return !!box && !box.hidden;
  }
  function relTop(el) {
    return el.getBoundingClientRect().top - scroller.getBoundingClientRect().top;
  }
  function goPrev() {
    var msgs = messages();
    for (var i = msgs.length - 1; i >= 0; i--) {
      var r = relTop(msgs[i]);
      if (r < -8) { scroller.scrollTop += r - 8; return; }
    }
    if (scroller.scrollTop > 0) { scroller.scrollTop = 0; }
    if (T.hasMore) { toast('Loading older…'); loadOlder(false); }
  }
  // Landing leaves a message 8px under the top edge; scroll positions round to whole pixels, so the
  // landed message can read a fraction of a pixel below that. NAV_SLACK keeps it from being "next" again.
  var NAV_SLACK = 16;
  function goNext() {
    var msgs = messages();
    var max = scroller.scrollHeight - scroller.clientHeight;
    for (var i = 0; i < msgs.length; i++) {
      var r = relTop(msgs[i]);
      if (r > NAV_SLACK) {
        var target = scroller.scrollTop + r - 8;
        // The last messages cannot reach the top edge; scrolling to the clamped end would leave the same
        // message "next" forever, so take it as the end of the transcript.
        if (target >= max - 1) { toBottom(); } else { scroller.scrollTop = target; }
        return;
      }
    }
    if (atBottom() && hasNewerPages()) { loadNewer().then(function () { if (!atBottom()) { goNext(); } }); return; }
    toBottom();
  }
  // "Last": the newest message. An archived page opened at a search hit has not loaded the pages after it.
  function goLast() {
    var guard = 0;
    function more() {
      if (hasNewerPages() && guard++ < 200) { return loadNewer().then(more); }
      toBottom();
      return Promise.resolve();
    }
    return more();
  }

  // ======================================================================
  // polling
  // ======================================================================

  var timer = null;
  var running = false;
  var queuedAgain = false;
  var abort = typeof AbortController === 'function' ? new AbortController() : null;

  function pollDetail() {
    return getJson('/session_detail.php?' + qs({ session: session }), abort ? abort.signal : undefined).then(function (d) {
      if (!d || !d.ok) { return; }
      if (typeof d.agent_session_id === 'string' && d.agent_session_id !== '') {
        // /clear, /compact and --resume rotate the transcript file: start over from its first page.
        if (T.agentSessionId !== null && d.agent_session_id !== T.agentSessionId) {
          T.agentSessionId = d.agent_session_id;
          resetTranscript();
          loadFirstPage(null);
        }
        T.agentSessionId = d.agent_session_id;
      }
      render(d);
    }).catch(function () {});
  }

  function pollNow() {
    if (ARCH) { return Promise.resolve(); }
    if (running) { queuedAgain = true; return Promise.resolve(); }
    running = true;
    var near = nearBottom();

    return Promise.all([pollDetail(), T.newest === null && T.loading ? Promise.resolve() : pollHistory(near)]).then(function () {
      running = false;
      if (queuedAgain) { queuedAgain = false; pollNow(); }
    });
  }

  // Other sessions waiting on an answer: a badge on the way back to the list (the classic sidebar's dot).
  var OTHERS_EVERY_MS = 15000;
  function pollOthers() {
    if (document.hidden) { return; }
    getJson('/sessions_list.php').then(function (data) {
      if (!data || !data.ok) { return; }
      var n = (data.sessions || []).filter(function (x) { return x.name !== session && (x.status === 'blocked' || !!x.blocked_reason); }).length;
      var badge = $('sess-back-badge');
      badge.hidden = n === 0;
      badge.textContent = n;
      $('sess-back-badge').parentNode.setAttribute('aria-label', n ? 'All sessions (' + n + ' need input)' : 'All sessions');
    }).catch(function () {});
  }

  function schedule() {
    clearTimeout(timer);
    timer = setTimeout(function () {
      (document.hidden ? Promise.resolve() : pollNow()).then(schedule);
    }, prefs.pollMs);
  }

  // ======================================================================
  // full-screen viewer: code, text and markdown from the transcript, and any
  // local file a transcript links to (the host reads it, home directory only)
  // ======================================================================

  var viewerEl = $('sess-fullscreen');
  var viewerTitle = $('sess-fullscreen-title');
  var viewerPath = $('sess-fullscreen-path');
  var viewerCopy = $('sess-fullscreen-copy');
  var viewerOpen = $('sess-fullscreen-open');
  var viewerText = $('sess-fullscreen-text');
  var viewerDoc = $('sess-fullscreen-doc');
  var viewerMedia = $('sess-fullscreen-media');
  var viewerImg = $('sess-fullscreen-img');
  var viewerValue = '';
  var viewerSeq = 0;

  function viewerReset() {
    viewerText.hidden = true;
    viewerText.textContent = '';
    viewerDoc.hidden = true;
    viewerDoc.innerHTML = '';
    viewerMedia.hidden = true;
    viewerImg.removeAttribute('src');
    viewerCopy.hidden = true;
    viewerOpen.hidden = true;
    viewerPath.hidden = true;
    viewerPath.textContent = '';
    viewerValue = '';
  }

  function viewerShow() { viewerEl.hidden = false; }

  function closeViewer() {
    viewerEl.hidden = true;
    viewerReset();
  }

  // Code and transcript text: `lang` names a highlighter language, '' stays plain.
  function showText(title, text, lang) {
    viewerSeq++;
    viewerReset();
    viewerTitle.textContent = title || '';
    viewerValue = String(text == null ? '' : text);

    var name = mdGuessLanguage(lang, viewerValue);
    viewerText.hidden = false;
    if (name) { viewerText.innerHTML = highlightCode(viewerValue, name); }
    else { viewerText.textContent = viewerValue; }

    viewerCopy.hidden = false;
    viewerShow();
  }

  function viewerRawUrl(path) { return '/session_file_raw.php?' + qs({ path: path }); }

  // A markdown file's own links are relative to the folder it sits in.
  function mdFileBase(path) {
    var slash = String(path || '').lastIndexOf('/');
    return slash > 0 ? String(path).slice(0, slash) : '';
  }

  function showFile(file) {
    var path = file.path || '';
    var name = file.name || path;

    viewerReset();
    viewerTitle.textContent = name;
    viewerPath.textContent = (file.display_path || path) + (file.truncated ? ' (first 2 MB)' : '');
    viewerPath.hidden = false;
    viewerOpen.href = viewerRawUrl(path);
    viewerOpen.hidden = false;

    if (file.kind === 'image') {
      viewerMedia.hidden = false;
      viewerImg.src = viewerRawUrl(path);
      viewerImg.alt = name;
      viewerShow();
      return;
    }

    viewerCopy.hidden = false;
    viewerValue = String(file.text || '');

    if (file.kind === 'markdown') {
      viewerDoc.hidden = false;
      viewerDoc.innerHTML = renderMarkdown(viewerValue, null, mdFileBase(path));
    } else if (file.kind === 'text') {
      viewerText.hidden = false;
      var lang = mdGuessLanguage(file.lang, viewerValue);
      if (lang) { viewerText.innerHTML = highlightCode(viewerValue, lang); }
      else { viewerText.textContent = viewerValue; }
    } else {
      viewerText.hidden = false;
      viewerValue = '';
      viewerCopy.hidden = true;
      viewerText.textContent = 'This file is binary. Use Open original to download it.';
    }

    viewerShow();
  }

  function openFile(path) {
    var target = String(path || '');
    if (!target) { return; }

    var seq = ++viewerSeq;
    viewerReset();
    viewerTitle.textContent = target;
    viewerPath.textContent = 'Loading…';
    viewerPath.hidden = false;
    viewerText.hidden = false;
    viewerText.textContent = 'Loading…';
    viewerShow();

    getJson('/session_file.php?' + qs({ path: target })).then(function (file) {
      if (seq !== viewerSeq) { return; }
      if (!file || !file.ok) {
        closeViewer();
        toast((file && file.message) || 'Could not open this file', true);
        return;
      }
      showFile(file);
    }).catch(function () {
      if (seq !== viewerSeq) { return; }
      closeViewer();
      toast('Network error', true);
    });
  }

  viewerCopy.addEventListener('click', function () { copyText(viewerValue); });
  $('sess-fullscreen-close').addEventListener('click', closeViewer);
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && !viewerEl.hidden) { closeViewer(); }
  });

  // ======================================================================
  // events
  // ======================================================================

  document.addEventListener('click', function (e) {
    // A file link opens here; modifier-clicks and middle-clicks keep the raw
    // href so the file can still be opened in a tab.
    var fileLink = closest(e.target, 'a.md-file-link');
    if (fileLink && e.button === 0 && !e.metaKey && !e.ctrlKey && !e.shiftKey && !e.altKey) {
      e.preventDefault();
      openFile(fileLink.getAttribute('data-file') || '');
      return;
    }

    var el = closest(e.target, '[data-act]');
    var opener = closest(e.target, '[data-open]');
    if (opener) { UiSession.api.openSheet(opener.getAttribute('data-open')); return; }
    if (closest(e.target, '[data-close]')) { closest(e.target, 'dialog').close(); return; }
    if (!el) { return; }
    var act = el.getAttribute('data-act');
    var raw = el.getAttribute('data-raw');

    if (act === 'copy') { copyText(raws[parseInt(raw, 10)] || ''); }
    else if (act === 'fullscreen') { showText(el.getAttribute('data-title'), raws[parseInt(raw, 10)] || '', el.getAttribute('data-lang') || ''); }
    else if (act === 'image') { UiSession.api.viewImage(el.getAttribute('data-full') || el.src); }
    else if (act === 'answer') { answerPlain(el); }
    else if (act === 'ask-answer') { askAnswer(el); }
    else if (act === 'ask-reply') { askReply(el); }
    else if (act === 'ask-dismiss') { askDismiss(el); }
    else if (act === 'reveal-free') {
      var free = closest(el, '.sess-prompt, .sess-qblock').querySelector('.sess-free');
      free.hidden = !free.hidden;
      if (!free.hidden) { free.querySelector('textarea').focus(); }
    }
    else if (act === 'send-free') { answerFree(el); }
    else if (act === 'send-multi') { answerMulti(el); }
    else if (act === 'unattach') {
      var removed = attachments.splice(parseInt(el.getAttribute('data-i'), 10), 1)[0];
      renderAttached(); updateSend();
      // The file was uploaded for this message only; leaving it behind would orphan it in the project.
      if (removed) { post('/delete_uploaded_file.php', { session: session, filename: removed.filename }).then(UiSession.api.refreshFiles); }
    }
  });

  $('sess-load-older').addEventListener('click', function () { loadOlder(false); });
  if ($('sess-load-newer')) { $('sess-load-newer').addEventListener('click', function () { loadNewer(); }); }
  $('sess-load-until-user').addEventListener('click', function () { loadOlder(true); });
  $('sess-prev').addEventListener('click', goPrev);
  $('sess-next').addEventListener('click', goNext);
  $('sess-bottom').addEventListener('click', goLast);
  scroller.addEventListener('scroll', function () { if (nearBottom()) { $('sess-newdot').hidden = true; } }, { passive: true });

  sendBtn.addEventListener('click', sendMessage);
  stopBtn.addEventListener('click', stopTurn);
  textEl.addEventListener('input', function () {
    grow(); updateSend();
    if (textEl.value) { save(DRAFT_KEY, textEl.value); } else { drop(DRAFT_KEY); }
  });
  // Plain Enter is a newline (pasted logs are common); Shift+Enter sends, like the classic page. Not on a
  // touch screen: a soft keyboard reports shiftKey whenever it is in its capitalised state (the start of
  // a sentence), so Enter would send at random there; the Send button does.
  textEl.addEventListener('keydown', function (e) {
    // Hands the keyboard back to the page shortcuts below.
    if (e.key === 'Escape') { textEl.blur(); return; }
    if (e.key === 'Enter' && e.shiftKey && !(window.matchMedia && window.matchMedia('(pointer: coarse)').matches)) { e.preventDefault(); sendMessage(); }
  });
  $('sess-attach-btn').addEventListener('click', function () { $('sess-file').click(); });
  $('sess-file').addEventListener('change', function (e) {
    if (e.target.files && e.target.files.length) { onFiles(e.target.files); }
    e.target.value = '';
  });

  document.addEventListener('visibilitychange', function () { if (!document.hidden) { pollNow(); } });
  window.addEventListener('pagehide', function () { if (abort) { abort.abort(); } });

  // iOS keeps the layout viewport tall while the keyboard is open; follow the visual one so the footer stays visible.
  if (window.visualViewport) {
    var fit = function () {
      var vv = window.visualViewport;
      // A pinch-zoom also shrinks the visual viewport; the shell must not chase that.
      var h = Math.abs(vv.scale - 1) < 0.02 ? vv.height : window.innerHeight;
      shell.style.setProperty('--vvh', Math.round(h) + 'px');
      // iOS scrolls the layout viewport under the keyboard; a fixed shell must follow that offset or it slides off screen.
      shell.style.setProperty('--vvtop', (Math.abs(vv.scale - 1) < 0.02 ? Math.round(vv.offsetTop) : 0) + 'px');
      if (nearBottom()) { toBottom(); }
    };
    window.visualViewport.addEventListener('resize', fit);
    window.visualViewport.addEventListener('scroll', fit);
    window.addEventListener('scroll', function () { if (window.scrollY) { window.scrollTo(0, 0); } });
  }
  window.addEventListener('resize', sizeFooter);

  // Horizontal swipes anywhere except where the finger can be scrolling something: a swipe right goes back in
  // history (the dashboard when there is none), a swipe left opens the sessions popup. Touches starting in the
  // outer strip are left to the browser's own edge gestures (back / forward).
  var BROWSER_EDGE_PX = 24, SWIPE_PX = 80, swipe = null;
  function overlayOpen() {
    return !!document.querySelector('dialog[open], .sess-viewer:not([hidden]), .sess-fullscreen:not([hidden])');
  }
  // True when `el` or an ancestor can scroll sideways (a wide code block), or is a field the finger may select in.
  function scrollsSideways(el) {
    for (; el && el.nodeType === 1 && el !== document.body; el = el.parentNode) {
      if (el.matches('input, textarea, select, pre, code')) { return true; }
      if (el.scrollWidth > el.clientWidth + 1) {
        var ox = window.getComputedStyle(el).overflowX;
        if (ox === 'auto' || ox === 'scroll') { return true; }
      }
    }
    return false;
  }
  document.addEventListener('touchstart', function (e) {
    var t = e.touches[0];
    swipe = null;
    if (e.touches.length !== 1 || overlayOpen()) { return; }
    if (t.clientX <= BROWSER_EDGE_PX || t.clientX >= window.innerWidth - BROWSER_EDGE_PX || scrollsSideways(e.target)) { return; }
    swipe = { x: t.clientX, y: t.clientY };
  }, { passive: true });
  document.addEventListener('touchend', function (e) {
    var s = swipe;
    swipe = null;
    if (!s || !e.changedTouches.length) { return; }
    var dx = e.changedTouches[0].clientX - s.x;
    var dy = e.changedTouches[0].clientY - s.y;
    if (Math.abs(dx) < SWIPE_PX || Math.abs(dy) > Math.abs(dx) / 2) { return; }
    if (dx > 0) { if (window.history.length > 1) { window.history.back(); } else { window.location.href = '/'; } }
    else { UiSession.api.openSheet('sess-sessions'); }
  }, { passive: true });

  // The dashboard can take a moment to answer, so the way back shows that the tap registered.
  var backLink = /** @type {HTMLElement} */ (document.querySelector('.sess-back'));
  function backLoading(on) {
    backLink.classList.toggle('is-loading', on);
    if (on) { backLink.setAttribute('aria-busy', 'true'); } else { backLink.removeAttribute('aria-busy'); }
  }
  backLink.addEventListener('click', function (e) {
    // A modified click opens another tab and leaves this page as it is.
    if (e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) { return; }
    backLoading(true);
  });
  // A page restored from the back/forward cache keeps its classes.
  window.addEventListener('pageshow', function () { backLoading(false); });

  // Keyboard shortcuts: single keys, only while no field has focus and nothing is open on top of the page.
  // The sheets script installs openSheet after this file runs.
  function openSheet(id) { /** @type {any} */ (window).UiSession.api.openSheet(id); }
  var PROMPT_CONTROLS = '.sess-opts button, input, textarea, select';
  var SHORTCUTS = {
    d: function () { openSheet('sess-info'); },
    s: function () { openSheet('sess-sessions'); },
    r: function () {
      textEl.focus();
      if (document.activeElement !== textEl) { toast('No message box right now', true); }
    },
    a: function () {
      var controls = /** @type {NodeListOf<HTMLInputElement>} */ (promptEl.querySelectorAll(PROMPT_CONTROLS));
      for (var i = 0; i < controls.length; i++) {
        if (!controls[i].disabled) { controls[i].focus(); return; }
      }
      toast('No prompt to answer', true);
    }
  };
  document.addEventListener('keydown', function (e) {
    if (e.defaultPrevented || e.isComposing || e.ctrlKey || e.metaKey || e.altKey || e.shiftKey) { return; }
    var run = SHORTCUTS[String(e.key).toLowerCase()];
    var t = /** @type {HTMLElement | null} */ (e.target);
    if (!run || (t && (t.isContentEditable || (t.closest && t.closest('input, textarea, select')))) || overlayOpen()) { return; }
    e.preventDefault();
    run();
  });

  // ======================================================================
  // public API for ui-session-sheets.js
  // ======================================================================

  window.UiSession.api = {
    session: session, csrf: function () { return csrf; }, esc: esc, toast: toast, post: post, getJson: getJson, qs: qs,
    copy: copyText, fileSize: fileSize, relTime: relTime, save: save, load: load, prefs: prefs, profileChip: profileChip,
    detail: function () { return detail; }, parseAnswered: parseAnswered, answerRows: answerRows, rememberAnswers: rememberAnswers,
    markdown: sessionMarkdown, shareMarkdown: shareMarkdown,
    sizeFooter: function () { sizeFooter(); },
    pollNow: pollNow, schedule: schedule,
    jumpTo: function (line) { resetTranscript(); return loadFirstPage(line); },
    reload: function () { resetTranscript(); return loadFirstPage(null); },
    // replaced by the sheets file
    controlsSummary: function () {}, onDetail: function () {}, refreshFiles: function () {},
    openSheet: function () {}, viewImage: function () {}, fullscreen: showText,
    openFile: openFile, closeViewer: closeViewer,
    openQuotaWake: function () {}, quotaText: function () { return lastQuotaText; },
    refreshQuotaWake: function () { if (typeof detail !== 'undefined' && detail) { renderQuotaWake(detail); } }
  };

  // ---- start ----
  try {
    // A framed page without embed=1 is about to be reloaded by the shell: the notice is for that load.
    var notice = window.parent === window || document.body.classList.contains('ui-embed') ? sessionStorage.getItem('v2-notice') : null;
    if (notice) { sessionStorage.removeItem('v2-notice'); toast(notice, true); }
  } catch (e) {}
  if (window.UiInbox) { UiInbox.attach({ csrf: csrf, toast: toast, session: session }); }
  textEl.value = load(DRAFT_KEY, '');
  document.body.classList.toggle('sess-hide-reasoning', !prefs.reasoning);
  document.body.classList.toggle('sess-hide-subagent', !prefs.subagent);
  document.body.classList.toggle('sess-wrap-code', prefs.wrapCode);
  if (ARCH) {
    renderArchivedHeader(detail);
    $('sess-compose').hidden = true;
    sizeFooter();
    loadFirstPage(T.jump);
  } else {
    render(detail);
    grow(); updateSend(); sizeFooter();
    loadFirstPage(T.jump).then(function () { pollNow(); schedule(); });
  }
  pollOthers();
  setInterval(pollOthers, OTHERS_EVERY_MS);
}());
