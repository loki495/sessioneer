// @ts-check
// Lightweight inline markdown renderer, shared by every page that renders
// transcript/message text. Pure text-to-HTML with zero DOM/session
// dependencies, so it lives in its own file, loaded before the page scripts.
var MD_NUL = String.fromCharCode(0);

function mdExtractFencedCodeBlocks(text) {
  var codeBlocks = [];
  var replaced = text.replace(/```[^\n`]*\n([\s\S]*?)\n?```/g, function (match, code) {
    codeBlocks.push(code);
    return MD_NUL + 'CB' + (codeBlocks.length - 1) + MD_NUL;
  });
  return { text: replaced, codeBlocks: codeBlocks };
}

// Pipes split cells unless escaped or inside a code span; agents rarely escape the latter.
function mdSplitTableRow(line) {
  var text = line.trim();
  var cells = [];
  var cell = '';
  var endsWithDivider = false;
  var i = 0;

  while (i < text.length) {
    var ch = text.charAt(i);
    var close = ch === '`' ? text.indexOf('`', i + 1) : -1;
    endsWithDivider = false;
    if (ch === '\\' && text.charAt(i + 1) === '|') {
      cell += '|';
      i += 2;
    } else if (close !== -1) {
      cell += text.slice(i, close + 1).replace(/\\\|/g, '|');
      i = close + 1;
    } else if (ch === '|') {
      cells.push(cell);
      cell = '';
      endsWithDivider = true;
      i++;
    } else {
      cell += ch;
      i++;
    }
  }
  cells.push(cell);

  // The outer pipes are optional.
  if (endsWithDivider) { cells.pop(); }
  if (cells.length > 1 && text.charAt(0) === '|') { cells.shift(); }

  return cells.map(function (c) { return c.trim(); });
}

// A table needs a header row followed by a delimiter row with the same number of cells.
// Returns the segment and the index of the first line after it, or null.
function mdParseTable(lines, start) {
  var delimiter = lines[start + 1];
  if (delimiter === undefined || delimiter.indexOf('|') === -1 || lines[start].indexOf('|') === -1) { return null; }

  var marks = mdSplitTableRow(delimiter);
  var header = mdSplitTableRow(lines[start]);
  if (header.length !== marks.length || !marks.every(function (m) { return /^:?-+:?$/.test(m); })) { return null; }

  var align = marks.map(function (m) {
    if (m.charAt(m.length - 1) !== ':') { return ''; }
    return m.charAt(0) === ':' ? 'center' : 'right';
  });

  var rows = [];
  var next = start + 2;
  while (next < lines.length && lines[next].indexOf('|') !== -1) {
    var cells = mdSplitTableRow(lines[next]);
    var piped = lines[next].trim().charAt(0) === '|';
    if (!piped && (cells.length < 2 || /^\s*([-*]|\d+\.)\s/.test(lines[next]))) { break; }
    // Surplus cells are folded into the last column so no text disappears.
    if (cells.length > header.length) {
      cells = cells.slice(0, header.length - 1).concat(cells.slice(header.length - 1).join(' | '));
    }
    while (cells.length < header.length) { cells.push(''); }
    rows.push(cells);
    next++;
  }

  return { segment: { type: 'table', header: header, align: align, rows: rows }, next: next };
}

// A blank/whitespace-only prose segment is dropped (mirrors PHP's
// array_filter at the end of split_into_segments()) - it only ever
// exists as a separator that used to sit between a list/code block and
// the rest of the text.
function mdSplitIntoSegments(text) {
  var lines = text.split('\n');
  var segments = [];
  var current = null;

  function flush() {
    if (current) {
      segments.push(current);
      current = null;
    }
  }

  var codeTokenRe = new RegExp('^' + MD_NUL + 'CB(\\d+)' + MD_NUL + '$');

  var tableEnd = 0;

  lines.forEach(function (line, index) {
    if (index < tableEnd) { return; }

    var table = mdParseTable(lines, index);
    if (table) {
      flush();
      segments.push(table.segment);
      tableEnd = table.next;
      return;
    }

    var codeMatch = codeTokenRe.exec(line);
    if (codeMatch) {
      flush();
      segments.push({ type: 'code', index: parseInt(codeMatch[1], 10) });
      return;
    }

    var ulMatch = /^\s{0,3}[-*]\s+(.*)$/.exec(line);
    if (ulMatch) {
      if (current && current.type === 'ul') {
        current.items.push(ulMatch[1]);
      } else {
        flush();
        current = { type: 'ul', items: [ulMatch[1]] };
      }
      return;
    }

    var olMatch = /^\s{0,3}(\d+)\.\s+(.*)$/.exec(line);
    if (olMatch) {
      if (current && current.type === 'ol') {
        current.items.push(olMatch[2]);
      } else {
        flush();
        current = { type: 'ol', items: [olMatch[2]], start: parseInt(olMatch[1], 10) };
      }
      return;
    }

    if (current && current.type === 'prose') {
      current.lines.push(line);
    } else {
      flush();
      current = { type: 'prose', lines: [line] };
    }
  });

  flush();

  return segments.filter(function (s) {
    return s.type !== 'prose' || s.lines.join('\n').replace(/^\s+|\s+$/g, '') !== '';
  });
}

// Protect code and links from the emphasis passes, then escape all text
// and attribute values before putting the HTML back together.
function mdRenderInline(text) {
  var codeSpans = [];
  var withoutCode = text.replace(/`([^`\n]+?)`/g, function (match, code) {
    codeSpans.push(code);
    return MD_NUL + 'IC' + (codeSpans.length - 1) + MD_NUL;
  });

  var links = [];
  var withoutLinks = withoutCode.replace(/\[((?:\\[\[\]\\]|[^\[\]\\\n])+)\]\((https?:\/\/[^\s\x00-\x1f\x7f<>"\\()]+)\)/gi, function (match, label, href, offset) {
    var before = withoutCode.charAt(offset - 1);
    if (before === '!' || before === '\\') { return match; }

    var url;
    try { url = new URL(href); } catch (error) { return match; }
    if (url.username || url.password) { return match; }

    links.push('<a href="' + escapeHtml(url.href) + '">' + escapeHtml(label.replace(/\\([\[\]\\])/g, '$1')) + '</a>');
    return MD_NUL + 'LK' + (links.length - 1) + MD_NUL;
  });

  var bold = escapeHtml(withoutLinks)
    .replace(/\*\*([\s\S]+?)\*\*/g, '<strong>$1</strong>')
    .replace(/__([\s\S]+?)__/g, '<strong>$1</strong>');

  // \b word-boundary guard on the underscore form only - without it,
  // "my_variable_name" would have its middle underscore pair read as
  // italic markup, a well-known markdown gotcha. Asterisk italics need
  // no such guard (bare * is never part of an identifier).
  var italic = bold
    .replace(/\*([\s\S]+?)\*/g, '<em>$1</em>')
    .replace(/\b_([\s\S]+?)_\b/g, '<em>$1</em>');

  return italic
    .replace(new RegExp(MD_NUL + 'LK(\\d+)' + MD_NUL, 'g'), function (match, idx) {
      return links[parseInt(idx, 10)] || match;
    })
    .replace(new RegExp(MD_NUL + 'IC(\\d+)' + MD_NUL, 'g'), function (match, idx) {
      return '<code class="px-1 py-0.5 rounded bg-slate-800 text-slate-200 text-[0.85em] font-mono">' + escapeHtml(codeSpans[parseInt(idx, 10)] || '') + '</code>';
    });
}

function mdRenderProse(lines) {
  return '<p class="whitespace-pre-wrap break-words">' + mdRenderInline(lines.join('\n')) + '</p>';
}

function mdRenderList(items, ordered, start) {
  var itemsHtml = items.map(function (item) {
    return '<li class="whitespace-pre-wrap break-words">' + mdRenderInline(item) + '</li>';
  }).join('');

  if (ordered) {
    var startAttr = (start != null && start !== 1) ? (' start="' + start + '"') : '';
    return '<ol class="list-decimal pl-5 space-y-0.5"' + startAttr + '>' + itemsHtml + '</ol>';
  }

  return '<ul class="list-disc pl-5 space-y-0.5">' + itemsHtml + '</ul>';
}

function mdRenderCodeBlock(code) {
  return '<pre class="whitespace-pre overflow-auto rounded border border-slate-800 bg-slate-950/60 px-2 py-1.5 text-xs text-slate-300 my-1"><code>' + escapeHtml(code) + '</code></pre>';
}

function mdRenderTable(table) {
  function row(cells, tag) {
    return '<tr>' + cells.map(function (cell, i) {
      var align = table.align[i] ? ' class="md-align-' + table.align[i] + '"' : '';
      return '<' + tag + align + '><div class="md-cell">' + mdRenderInline(cell) + '</div></' + tag + '>';
    }).join('') + '</tr>';
  }

  var body = table.rows.map(function (cells) { return row(cells, 'td'); }).join('');

  return '<div class="md-table" tabindex="0"><table><thead>' + row(table.header, 'th') + '</thead>'
    + (body ? '<tbody>' + body + '</tbody>' : '') + '</table></div>';
}

// renderCode(code) may return HTML for a fenced block, or null to keep the plain <pre>.
function renderMarkdown(text, renderCode) {
  var extracted = mdExtractFencedCodeBlocks(text);
  var segments = mdSplitIntoSegments(extracted.text);

  return segments.map(function (segment) {
    if (segment.type === 'code') {
      var code = extracted.codeBlocks[segment.index] || '';
      var custom = renderCode ? renderCode(code) : null;
      return custom !== null && custom !== undefined ? custom : mdRenderCodeBlock(code);
    }
    if (segment.type === 'table') {
      return mdRenderTable(segment);
    }
    if (segment.type === 'ul') {
      return mdRenderList(segment.items, false, null);
    }
    if (segment.type === 'ol') {
      return mdRenderList(segment.items, true, segment.start);
    }
    return mdRenderProse(segment.lines);
  }).join('');
}
