/* Sessioneer blocked-prompt rendering and answer collection, shared by the session page (ui-session.js)
   and the answer round (ui-inbox.js) so both show and answer a prompt the same way. Plain ES5 on purpose
   (see CLAUDE.md). It draws markup and reads answers back; posting, toasts and messages stay with the
   caller, which is why collect() returns null instead of complaining about an unanswered question. */
(function () {
  'use strict';

  function esc(s) {
    return String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
  }
  function closest(el, sel) {
    while (el && el.nodeType === 1) { if (el.matches(sel)) { return el; } el = el.parentNode; }
    return null;
  }

  // The two surfaces differ in class names and in the data-act values their own click handlers listen for.
  var FLAVORS = {
    page: {
      list: 'sess-opts', listAttr: ' data-prompt-options', number: 'data-option', answer: 'answer', free: 'reveal-free',
      box: 'sess-optbox', lab: 'sess-lab', headLabel: 'sess-label',
      multi: 'sess-multi', multiAttr: ' data-multi', q: 'sess-q', qAttr: '', send: 'send-multi',
      freeBox: function () {
        return '<div class="sess-free" hidden><textarea rows="3" placeholder="Type your reply" aria-label="Free-text reply"></textarea>'
          + '<button type="button" class="ui-btn ui-btn-primary sess-qinline" data-act="send-free">Send reply</button></div>';
      }
    },
    round: {
      list: 'ui-options', listAttr: '', number: 'data-number', answer: 'round-answer', free: 'round-free',
      box: 'ui-optbox', lab: 'ui-lab', headLabel: 'ui-qhead',
      multi: 'ui-col ui-multi', multiAttr: ' data-multi data-round-multi', q: 'ui-q', qAttr: ' data-round-q', send: 'round-multi-send',
      freeBox: function (number) {
        return '<div class="ui-col ui-round-compose" data-round-free-box="' + esc(number) + '" hidden><textarea rows="3" data-round-reply aria-label="Your reply"></textarea>'
          + '<button type="button" class="ui-btn ui-btn-primary" data-act="round-send">Send</button></div>';
      }
    }
  };

  var FOLDER_TRUST_NOTE = 'This is a folder-trust prompt: trusting lets the agent run code from this folder.';
  var EXTERNAL_NOTE = 'Open Codex Remote to answer this prompt and continue.';


  // A question written as a decision brief (Decide, Context, Why, Risk, optional If no answer, one per line;
  // a repeated marker adds to its part; the older Where, Reversible and No answer markers read the same). Keep in step with
  // host-agent/lib/Services/PromptBrief.php.
  var BRIEF_MARKERS = { 'decide': 'decide', 'context': 'context', 'where': 'context', 'why': 'why', 'risk': 'risk',
    'reversible': 'risk', 'if no answer': 'default', 'no answer': 'default' };
  var BRIEF_LINE = /^\s*(decide|context|where|why|risk|reversible|if no answer|no answer)\s*:\s*(.*)$/i;
  var RISK_LABELS = { low: 'Low risk', high: 'High risk', irreversible: 'Cannot be undone' };

  function riskLevel(risk) {
    var r = String(risk || '').trim().toLowerCase();
    if (/^(low|yes, low[ -]stakes)\b/.test(r)) { return 'low'; }
    if (/^(high|yes, high[ -]stakes)\b/.test(r)) { return 'high'; }
    if (/^(irreversible|no)\b/.test(r)) { return 'irreversible'; }
    return '';
  }

  // The parts of a brief, or null when the text has no Decide line.
  function parseBrief(text) {
    var parts = { decide: '', context: '', why: '', risk: '', 'default': '' };
    var current = null;
    String(text == null ? '' : text).split(/\r?\n/).forEach(function (line) {
      var m = BRIEF_LINE.exec(line);
      if (m) {
        current = BRIEF_MARKERS[m[1].toLowerCase()];
        parts[current] = (parts[current] + ' ' + m[2].trim()).trim();
      } else if (current && line.trim() !== '') {
        parts[current] = (parts[current] + ' ' + line.trim()).trim();
      }
    });
    if (!parts.decide) { return null; }
    parts.riskLevel = riskLevel(parts.risk);

    return parts;
  }

  // What a list row or a title shows: the Decide line of a brief, else the text unchanged.
  function headline(text) {
    var brief = parseBrief(text);

    return brief ? brief.decide : String(text == null ? '' : text);
  }

  // The brief as a headline, a muted context line, a recommendation callout and a risk chip; null for any
  // question that is not a brief, so the caller keeps drawing it as plain text.
  function briefHtml(text) {
    var b = parseBrief(text);
    if (!b) { return null; }
    var note = b.risk.replace(/^[^,]*,?\s*/, '');
    var chip = b.riskLevel
      ? '<span class="ui-risk ui-risk-' + b.riskLevel + '">' + RISK_LABELS[b.riskLevel] + '</span>' + (note ? '<span class="ui-brief-note">' + esc(note) + '</span>' : '')
      : (b.risk ? '<span class="ui-brief-note">' + esc(b.risk) + '</span>' : '');

    return '<div class="ui-brief" data-brief>'
      + '<p class="ui-brief-decide">' + esc(b.decide) + '</p>'
      + (b.context ? '<p class="ui-brief-context">' + esc(b.context) + '</p>' : '')
      + (b.why ? '<p class="ui-brief-why"><b>Why</b> ' + esc(b.why) + '</p>' : '')
      + (chip || b['default'] ? '<p class="ui-brief-meta">' + chip + (b['default'] ? '<span class="ui-brief-default">If no answer: ' + esc(b['default']) + '</span>' : '') + '</p>' : '')
      + '</div>';
  }

  // "(Recommended)" at the end of a label becomes a small tag; the text itself is unchanged so answers still match.
  function labelHtml(label) {
    var text = String(label == null ? '' : label);
    var m = /^(.*?)(\s*\(Recommended\))$/i.exec(text);

    return m ? esc(m[1]) + '<span class="ui-rec">' + esc(m[2]) + '</span>' : esc(text);
  }

  function contextTag(d) {
    return d.prompt_tool_name ? 'Awaiting approval: ' + d.prompt_tool_name : 'Awaiting approval';
  }

  // A one-question AskUserQuestion on a terminal session arrives as numbered options; the explanation
  // of each choice only exists in the tool input.
  function withDescriptions(options, toolInput) {
    var first = toolInput && Array.isArray(toolInput.questions) ? toolInput.questions[0] : null;
    var known = first && Array.isArray(first.options) ? first.options : [];

    return options.map(function (o) {
      var match = known.filter(function (k) { return k && k.label === o.label && k.description; })[0];
      return match ? { number: o.number, label: o.label, description: match.description } : o;
    });
  }

  function optionButtons(options, flavorName) {
    var f = FLAVORS[flavorName];
    var html = '<div class="' + f.list + '"' + f.listAttr + '>';
    var freeNumber = null;
    options.forEach(function (o) {
      var label = String(o.label);
      if (label.toLowerCase().indexOf('type something') !== -1) {
        freeNumber = o.number;
        html += '<button type="button" class="ui-btn ui-btn-quiet" data-act="' + f.free + '" ' + f.number + '="' + esc(o.number) + '" data-label="' + esc(label) + '">' + esc(o.number) + '. ' + esc(label) + '</button>';
      } else {
        html += '<button type="button" class="ui-btn ui-btn-warn" data-act="' + f.answer + '" ' + f.number + '="' + esc(o.number) + '" data-label="' + esc(label) + '"><span class="' + f.box + '"><span>' + esc(o.number) + '. ' + labelHtml(label) + '</span>'
          + (o.description ? '<small data-option-desc>' + esc(o.description) + '</small>' : '') + '</span></button>';
      }
    });
    html += '</div>';

    return freeNumber === null ? html : html + f.freeBox(freeNumber);
  }

  // A typed answer next to a multi-select question's checkboxes is only wired for headless Claude; the
  // terminal (tmux) key driver cannot combine the two, and OpenCode has its own answer shape.
  function customOnMulti(d) {
    return !!d && d.agent === 'claude' && d.runtime === 'headless';
  }

  function optionLabel(o, f) {
    return '<span class="' + f.box + '"><span class="' + f.lab + '" data-lab>' + labelHtml(o.label || '') + '</span>'
      + (o.description ? '<small data-option-desc>' + esc(o.description) + '</small>' : '') + '</span>';
  }

  function multiForm(questions, flavorName, d) {
    var f = FLAVORS[flavorName];
    var html = '<div class="' + f.multi + '"' + f.multiAttr + '>';
    questions.forEach(function (q, qi) {
      var opts = q.options || [];
      var multi = q.multiSelect === true || q.multiple === true;
      var allowCustom = q.custom !== false && (!multi || customOnMulti(d));
      html += '<div class="' + f.q + '" data-q="' + qi + '"' + f.qAttr + ' data-multi-select="' + (multi ? 1 : 0) + '">'
        + (q.header ? '<span class="' + f.headLabel + '">' + esc(q.header) + '</span>' : '') + (briefHtml(q.question) || '<p>' + esc(q.question || '') + '</p>');
      opts.forEach(function (o, oi) {
        html += '<label class="ui-check"><input type="' + (multi ? 'checkbox' : 'radio') + '" name="q' + qi + '" value="' + (oi + 1) + '">' + optionLabel(o, f) + '</label>';
      });
      if (allowCustom) {
        html += '<label class="ui-check"><input type="' + (multi ? 'checkbox' : 'radio') + '" name="q' + qi + '" value="' + (opts.length + 1) + '" data-free="1">'
          + '<span class="' + f.box + '"><span class="' + f.lab + '" data-lab>Type something…</span></span></label>'
          + '<textarea rows="2" placeholder="Your answer" aria-label="Your answer to: ' + esc(headline(q.question || '')) + '" hidden></textarea>';
      }
      html += '</div>';
    });
    html += '<button type="button" class="ui-btn ui-btn-primary" data-act="' + f.send + '">Send answers</button></div>';

    return html;
  }

  function labelOf(input) {
    return closest(input, 'label').querySelector('[data-lab]').textContent;
  }

  // Mirrors the classic collectMultiQuestionAnswers(): null means a question was left unanswered or a chosen
  // free-text answer is empty. A raw newline in a typed answer would be read as an early Enter by the terminal
  // UI, so it never reaches the wire.
  function collect(wrap) {
    var answers = [];
    var parts = [];
    var pairs = [];
    var qs = wrap.querySelectorAll('[data-q]');
    for (var i = 0; i < qs.length; i++) {
      var q = qs[i];
      var label = q.querySelector('p').textContent;
      var multi = q.getAttribute('data-multi-select') === '1';
      var chosen = Array.prototype.slice.call(q.querySelectorAll('input:checked'));
      var free = chosen.filter(function (c) { return c.getAttribute('data-free') === '1'; })[0];
      var real = chosen.filter(function (c) { return c !== free; });
      var typed = free ? q.querySelector('textarea').value.replace(/\r?\n/g, ' ').trim() : '';

      if (free && !typed) { return null; }

      if (multi) {
        if (!real.length && !free) { return null; }
        var picks = real.map(function (c) { return parseInt(c.value, 10); });
        if (free) { picks.push({ text: typed }); }
        answers.push(picks);
        parts.push(label + ': ' + real.map(labelOf).concat(free ? [typed] : []).join(', '));
        pairs.push({ q: label, a: real.map(labelOf).concat(free ? [typed] : []).join(', ') });
      } else if (free) {
        answers.push({ text: typed });
        parts.push(label + ': ' + typed);
        pairs.push({ q: label, a: typed });
      } else if (real.length) {
        answers.push(parseInt(real[0].value, 10));
        parts.push(label + ': ' + labelOf(real[0]));
        pairs.push({ q: label, a: labelOf(real[0]) });
      } else {
        return null;
      }
    }

    return { answers: answers, summary: parts.join('\n'), pairs: pairs };
  }

  // A question's "Type something" choice reveals its own textarea (radio or checkbox).
  document.addEventListener('change', function (e) {
    var input = closest(e.target, '[data-q] input');
    if (!input) { return; }
    var question = closest(input, '[data-q]');
    var ta = question.querySelector('textarea');
    var free = question.querySelector('input[data-free]');
    if (!ta || !free) { return; }
    ta.hidden = !free.checked;
    if (!ta.hidden) { ta.focus(); }
  });

  window.UiPrompt = {
    FOLDER_TRUST_NOTE: FOLDER_TRUST_NOTE,
    EXTERNAL_NOTE: EXTERNAL_NOTE,
    contextTag: contextTag,
    parseBrief: parseBrief,
    headline: headline,
    briefHtml: briefHtml,
    labelHtml: labelHtml,
    withDescriptions: withDescriptions,
    optionButtons: optionButtons,
    customOnMulti: customOnMulti,
    multiForm: multiForm,
    collect: collect,
    esc: esc
  };
}());
