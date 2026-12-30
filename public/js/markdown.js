// @ts-check
// Lightweight inline markdown renderer and syntax highlighter, shared by every
// page that renders transcript/message text and the full-screen file viewer.
// Pure text-to-HTML with zero DOM/session dependencies, so it lives in its own
// file, loaded before the page scripts.
var MD_NUL = String.fromCharCode(0);

// Beyond this the tokenizer would stall the page for no real gain; the block
// stays escaped plain text instead.
var MD_HIGHLIGHT_LIMIT = 20000;

// A fence indented under a list item would leave its placeholder indented too, and the
// segment splitter only recognises a placeholder that fills the whole line.
function mdDedentIndentedFences(text) {
  return text.replace(/^([ \t]+)(```[^\n`]*\n[\s\S]*?\n)[ \t]*```/gm, function (match, indent, body) {
    var strip = new RegExp('^[ \\t]{0,' + indent.length + '}');
    var lines = (indent + body).split('\n');
    for (var i = 0; i < lines.length; i++) {
      lines[i] = lines[i].replace(strip, '');
    }
    return lines.join('\n') + '```';
  });
}

function mdExtractFencedCodeBlocks(text) {
  var codeBlocks = [];
  var replaced = mdDedentIndentedFences(text).replace(/```([^\n`]*)\n([\s\S]*?)\n?```/g, function (match, info, code) {
    codeBlocks.push({ code: code, lang: String(info || '').replace(/^\s+|\s+$/g, '') });
    return MD_NUL + 'CB' + (codeBlocks.length - 1) + MD_NUL;
  });
  return { text: replaced, codeBlocks: codeBlocks };
}

// ---- syntax highlighting --------------------------------------------------
// A small hand-written scanner per language family: enough to colour comments,
// strings, numbers, keywords and a few key forms without a parser or a build
// step. Anything unrecognised stays plain text.

var MD_LANG_ALIASES = {
  js: 'javascript', jsx: 'javascript', mjs: 'javascript', cjs: 'javascript', javascript: 'javascript',
  ts: 'typescript', tsx: 'typescript', typescript: 'typescript',
  php: 'php',
  py: 'python', python: 'python',
  sh: 'shell', shell: 'shell', bash: 'shell', zsh: 'shell', ksh: 'shell', console: 'shell',
  json: 'json', jsonc: 'json', json5: 'json',
  yml: 'yaml', yaml: 'yaml',
  css: 'css', scss: 'css', less: 'css',
  html: 'html', htm: 'html', xml: 'html', svg: 'html', xsl: 'html',
  sql: 'sql', mysql: 'sql', pgsql: 'sql', sqlite: 'sql',
  ini: 'ini', toml: 'ini', conf: 'ini', cfg: 'ini', env: 'ini', properties: 'ini',
  diff: 'diff', patch: 'diff'
};

function mdSet(words) {
  var set = {};
  var list = words.split(' ');
  for (var i = 0; i < list.length; i++) { set[list[i]] = 1; }
  return set;
}

var MD_CODE_SPECS = {
  javascript: {
    lineComments: ['//'],
    blockComments: [['/*', '*/']],
    strings: ['"', "'", '`'],
    longQuotes: ['`'],
    keywords: mdSet('var let const function return if else for while do switch case break continue new delete typeof instanceof in of this class extends super import export from as default try catch finally throw async await yield static get set void with debugger'),
    literals: mdSet('true false null undefined NaN Infinity')
  },
  typescript: {
    lineComments: ['//'],
    blockComments: [['/*', '*/']],
    strings: ['"', "'", '`'],
    longQuotes: ['`'],
    keywords: mdSet('var let const function return if else for while do switch case break continue new delete typeof instanceof in of this class extends super import export from as default try catch finally throw async await yield static get set void with debugger interface type enum implements namespace declare abstract readonly public private protected any string number boolean unknown never symbol bigint keyof infer asserts satisfies'),
    literals: mdSet('true false null undefined NaN Infinity')
  },
  php: {
    lineComments: ['//', '#'],
    blockComments: [['/*', '*/']],
    strings: ['"', "'"],
    variables: true,
    keywords: mdSet('abstract and array as break callable case catch class clone const continue declare default do echo else elseif empty enddeclare endfor endforeach endif endswitch endwhile enum eval exit extends final finally fn for foreach function global goto if implements include include_once instanceof insteadof interface isset list match namespace new or print private protected public readonly require require_once return static switch throw trait try unset use var while xor yield'),
    literals: mdSet('true false null')
  },
  python: {
    lineComments: ['#'],
    strings: ['"', "'"],
    tripleQuotes: true,
    keywords: mdSet('and as assert async await break class continue def del elif else except finally for from global if import in is lambda nonlocal not or pass raise return try while with yield'),
    literals: mdSet('True False None self cls')
  },
  shell: {
    lineComments: ['#'],
    strings: ['"', "'"],
    variables: true,
    keywords: mdSet('if then else elif fi for while until do done case esac function select in return break continue local export readonly declare typeset unset shift exit source eval exec set trap alias command builtin time'),
    literals: mdSet('true false')
  },
  json: {
    strings: ['"'],
    jsonKeys: true,
    keywords: {},
    literals: mdSet('true false null')
  },
  yaml: {
    lineComments: ['#'],
    strings: ['"', "'"],
    assignmentKeys: true,
    keywords: {},
    literals: mdSet('true false null yes no on off')
  },
  css: {
    blockComments: [['/*', '*/']],
    strings: ['"', "'"],
    atRules: true,
    keywords: mdSet('@media @import @font-face @keyframes @supports @charset @namespace @page'),
    literals: mdSet('important')
  },
  ini: {
    lineComments: [';', '#'],
    strings: ['"', "'"],
    assignmentKeys: true,
    sectionHeaders: true,
    keywords: {},
    literals: mdSet('true false yes no on off')
  },
  sql: {
    lineComments: ['--'],
    blockComments: [['/*', '*/']],
    strings: ["'", '"'],
    caseInsensitive: true,
    keywords: mdSet('select from where and or not null insert into values update set delete create table alter drop index join left right inner outer full on group by order having limit offset union all distinct as case when then else end begin commit rollback primary key foreign references default constraint if exists like in is asc desc add column database view trigger procedure function return returns declare'),
    literals: mdSet('true false null')
  }
};

function mdNormalizeLanguage(lang) {
  var text = String(lang == null ? '' : lang).replace(/^\s+|\s+$/g, '').toLowerCase();
  if (!text) { return ''; }
  // ```{.js} and ```js title="x" both name the language first.
  text = text.replace(/^\{\.?/, '').replace(/\}$/, '');
  text = text.split(/[\s,;]+/)[0].replace(/^language-/, '');
  return MD_LANG_ALIASES[text] || '';
}

// Falls back to sniffing the content when the fence has no info string.
function mdGuessLanguage(tag, code) {
  var named = mdNormalizeLanguage(tag);
  if (named) { return named; }

  var text = String(code == null ? '' : code).replace(/^\s+/, '');
  if (!text) { return ''; }

  var first = text.split('\n', 1)[0];

  if (first.indexOf('<?php') === 0) { return 'php'; }
  if (/^#!.*\bpython/.test(first)) { return 'python'; }
  if (/^#!.*\b(?:ba|z|k)?sh\b/.test(first)) { return 'shell'; }
  if (/^<!doctype html/i.test(first) || /^<html[\s>]/i.test(first) || /^<\?xml/i.test(first)) { return 'html'; }
  if (/^diff --git /.test(first) || /^---\s+\S+\n\+\+\+\s+\S+/.test(text)) { return 'diff'; }
  if ((text.charAt(0) === '{' || text.charAt(0) === '[') && text.length <= MD_HIGHLIGHT_LIMIT) {
    try {
      JSON.parse(text);
      return 'json';
    } catch (error) { /* not JSON */ }
  }
  return '';
}

function mdScanQuote(code, start, quote, allowNewline) {
  var i = start + quote.length;

  while (i < code.length) {
    var ch = code.charAt(i);
    if (ch === '\\') { i += 2; continue; }
    if (code.substr(i, quote.length) === quote) { return i + quote.length; }
    if (!allowNewline && ch === '\n') { return i; }
    i++;
  }

  return code.length;
}

function mdHighlightTokens(code, spec) {
  var out = [];
  var plain = '';
  var i = 0;
  var n = code.length;

  function token(type, value) {
    if (!type) { plain += value; return; }
    if (plain) { out.push(escapeHtml(plain)); plain = ''; }
    out.push('<span class="tok-' + type + '">' + escapeHtml(value) + '</span>');
  }

  while (i < n) {
    var ch = code.charAt(i);
    var j;

    // block comments
    var blockEnd = -1;
    for (j = 0; j < (spec.blockComments || []).length; j++) {
      var open = spec.blockComments[j][0];
      if (code.substr(i, open.length) === open) {
        var close = spec.blockComments[j][1];
        blockEnd = code.indexOf(close, i + open.length);
        blockEnd = blockEnd === -1 ? n : blockEnd + close.length;
        break;
      }
    }
    if (blockEnd !== -1) {
      token('com', code.substring(i, blockEnd));
      i = blockEnd;
      continue;
    }

    // line comments (a leading # or // only counts at a word boundary)
    var isComment = false;
    for (j = 0; j < (spec.lineComments || []).length; j++) {
      var mark = spec.lineComments[j];
      if (code.substr(i, mark.length) !== mark) { continue; }
      var before = i === 0 ? '' : code.charAt(i - 1);
      if (before && !/[\s;({[\],]/.test(before)) { continue; }
      var lineEnd = code.indexOf('\n', i);
      lineEnd = lineEnd === -1 ? n : lineEnd;
      token('com', code.substring(i, lineEnd));
      i = lineEnd;
      isComment = true;
      break;
    }
    if (isComment) { continue; }

    // python docstrings
    if (spec.tripleQuotes) {
      var triple = code.substr(i, 3) === '"""' ? '"""' : (code.substr(i, 3) === "'''" ? "'''" : '');
      if (triple) {
        var docEnd = code.indexOf(triple, i + 3);
        docEnd = docEnd === -1 ? n : docEnd + 3;
        token('str', code.substring(i, docEnd));
        i = docEnd;
        continue;
      }
    }

    // strings
    var quote = '';
    for (j = 0; j < (spec.strings || []).length; j++) {
      var candidate = spec.strings[j];
      if (code.substr(i, candidate.length) === candidate) { quote = candidate; break; }
    }
    if (quote) {
      var allowNewline = (spec.longQuotes || []).indexOf(quote) !== -1;
      var stringEnd = mdScanQuote(code, i, quote, allowNewline);
      var value = code.substring(i, stringEnd);
      var stringType = 'str';
      if (spec.jsonKeys && /^\s*:/.test(code.substr(stringEnd, 64))) { stringType = 'key'; }
      token(stringType, value);
      i = stringEnd;
      continue;
    }

    // $variables (PHP, shell)
    if (spec.variables && ch === '$') {
      var variable = /^\$(?:\{[^}\n]{1,64}\}|[A-Za-z_][A-Za-z0-9_]*|[0-9@*#?$!_-])/.exec(code.substr(i, 128));
      if (variable) {
        token('var', variable[0]);
        i += variable[0].length;
        continue;
      }
    }

    // CSS at-rules
    if (spec.atRules && ch === '@') {
      var atRule = /^@[A-Za-z-]+/.exec(code.substr(i, 128));
      if (atRule) {
        token('kw', atRule[0]);
        i += atRule[0].length;
        continue;
      }
    }

    // numbers
    var number = /^(?:0[xX][0-9a-fA-F]+|0[bB][01]+|\d+(?:\.\d+)?(?:[eE][+-]?\d+)?)/.exec(code.substr(i, 64));
    if (number) {
      token('num', number[0]);
      i += number[0].length;
      continue;
    }

    // identifiers, keywords and keys
    var word = /^[A-Za-z_][A-Za-z0-9_]*/.exec(code.substr(i, 128));
    if (word) {
      var lookup = spec.caseInsensitive ? word[0].toLowerCase() : word[0];
      var wordType = '';
      if (spec.keywords[lookup]) { wordType = 'kw'; }
      else if (spec.literals[lookup]) { wordType = 'lit'; }
      else if (spec.assignmentKeys && /^\s*[:=]/.test(code.substr(i + word[0].length, 64))) { wordType = 'key'; }
      token(wordType, word[0]);
      i += word[0].length;
      continue;
    }

    // INI/TOML [section] headers
    if (spec.sectionHeaders && ch === '[' && (i === 0 || code.charAt(i - 1) === '\n')) {
      var sectionEnd = code.indexOf(']', i);
      sectionEnd = sectionEnd === -1 ? i + 1 : sectionEnd + 1;
      token('key', code.substring(i, sectionEnd));
      i = sectionEnd;
      continue;
    }

    token('', ch);
    i++;
  }

  if (plain) { out.push(escapeHtml(plain)); }

  return out.join('');
}

// Attributes and tag names inside one `<...>` chunk of markup.
function mdHighlightTag(tag) {
  var match = /^<(\/?)([A-Za-z][\w:.-]*)([\s\S]*?)(\/?)>$/.exec(tag);

  if (!match) { return escapeHtml(tag); }

  var out = ['&lt;<span class="tok-tag">' + escapeHtml(match[1] + match[2]) + '</span>'];
  var rest = match[3];
  var i = 0;

  while (i < rest.length) {
    var attribute = /^([A-Za-z_:][\w:.-]*)(\s*=\s*)("(?:[^"\\]|\\.)*"|'(?:[^'\\]|\\.)*'|[^\s"'>]+)?/.exec(rest.substr(i, 512));

    if (attribute) {
      out.push('<span class="tok-attr">' + escapeHtml(attribute[1]) + '</span>' + escapeHtml(attribute[2]));
      if (attribute[3]) { out.push('<span class="tok-str">' + escapeHtml(attribute[3]) + '</span>'); }
      i += attribute[0].length;
      continue;
    }

    out.push(escapeHtml(rest.charAt(i)));
    i++;
  }

  out.push(escapeHtml(match[4]) + '&gt;');

  return out.join('');
}

function mdHighlightMarkup(code) {
  var out = [];
  var i = 0;
  var n = code.length;

  while (i < n) {
    if (code.substr(i, 4) === '<!--') {
      var commentEnd = code.indexOf('-->', i + 4);
      commentEnd = commentEnd === -1 ? n : commentEnd + 3;
      out.push('<span class="tok-com">' + escapeHtml(code.substring(i, commentEnd)) + '</span>');
      i = commentEnd;
      continue;
    }

    if (code.charAt(i) === '<') {
      var j = i + 1;
      var quote = '';
      while (j < n) {
        var ch = code.charAt(j);
        if (quote) {
          if (ch === quote) { quote = ''; }
        } else if (ch === '"' || ch === "'") {
          quote = ch;
        } else if (ch === '>') {
          j++;
          break;
        }
        j++;
      }
      out.push(mdHighlightTag(code.substring(i, j)));
      i = j;
      continue;
    }

    var next = code.indexOf('<', i);
    if (next === -1) { next = n; }
    out.push(escapeHtml(code.substring(i, next)));
    i = next;
  }

  return out.join('');
}

function mdHighlightDiff(code) {
  return code.split('\n').map(function (line) {
    var type = '';
    if (/^(?:\+\+\+|---) /.test(line) || /^(?:diff|index|new file|deleted file) /.test(line)) { type = 'meta'; }
    else if (/^@@/.test(line)) { type = 'hunk'; }
    else if (/^\+/.test(line)) { type = 'ins'; }
    else if (/^-/.test(line)) { type = 'del'; }

    return type ? '<span class="tok-' + type + '">' + escapeHtml(line) + '</span>' : escapeHtml(line);
  }).join('\n');
}

function highlightCode(code, lang) {
  var text = String(code == null ? '' : code);

  if (text.length > MD_HIGHLIGHT_LIMIT) { return escapeHtml(text); }

  var name = mdGuessLanguage(lang, text);

  if (name === 'diff') { return mdHighlightDiff(text); }
  if (name === 'html') { return mdHighlightMarkup(text); }

  var spec = MD_CODE_SPECS[name];
  if (!spec) { return escapeHtml(text); }

  return mdHighlightTokens(text, spec);
}

// ---- block structure ------------------------------------------------------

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

    var headingMatch = /^\s{0,3}(#{1,6})\s+(.*?)\s*#*\s*$/.exec(line);
    if (headingMatch) {
      flush();
      segments.push({ type: 'heading', level: headingMatch[1].length, text: headingMatch[2] });
      return;
    }

    if (/^\s{0,3}(?:-\s*){3,}$|^\s{0,3}(?:\*\s*){3,}$|^\s{0,3}(?:_\s*){3,}$/.test(line)) {
      flush();
      segments.push({ type: 'hr' });
      return;
    }

    var quoteMatch = /^\s{0,3}>\s?(.*)$/.exec(line);
    if (quoteMatch) {
      if (current && current.type === 'quote') {
        current.lines.push(quoteMatch[1]);
      } else {
        flush();
        current = { type: 'quote', lines: [quoteMatch[1]] };
      }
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

// An app route (`/session?session=x`) is not a file. Absolute paths need a
// real shape: a ~/ form, an extension, or at least two directory levels.
function mdLooksLikeFilePath(target) {
  if (target.indexOf('~/') === 0) { return target.length > 2; }
  if (target.charAt(0) !== '/' || target.charAt(1) === '/' || target.length < 2) { return false; }
  if (target.indexOf('?') !== -1 || target.indexOf('#') !== -1) { return false; }
  return target.split('/').length >= 3 || /\.[A-Za-z0-9]+$/.test(target);
}

// Links to this app's own pages keep navigating in place; anything on another
// origin opens in a new tab. With no usable location (a test page), every
// link counts as external.
function mdIsExternalUrl(url) {
  try {
    if (typeof window === 'undefined' || !window.location || !window.location.origin
      || window.location.origin === 'null') { return true; }
    return url.origin !== window.location.origin;
  } catch (error) {
    return true;
  }
}

// A link inside a local file means the file next to it, so renderMarkdown sets
// the folder it is rendering from and relative targets resolve against it.
var mdLinkBase = '';

function mdJoinPath(base, target) {
  var parts = String(base + '/' + target).split('/');
  var out = [];
  for (var i = 0; i < parts.length; i++) {
    var part = parts[i];
    if (part === '' || part === '.') { continue; }
    if (part === '..') { out.pop(); continue; }
    out.push(part);
  }
  return '/' + out.join('/');
}

// The absolute path a relative link inside an open file points at, or null for
// an anchor, another scheme, or when no file context is active.
function mdResolveRelative(target) {
  if (!mdLinkBase || !target || target.charAt(0) === '#' || target.charAt(0) === '/'
    || target.indexOf('~/') === 0 || target.indexOf('//') === 0) { return null; }
  if (/^[A-Za-z][A-Za-z0-9+.-]*:/.test(target)) { return null; }
  var cut = target.search(/[?#]/);
  var path = cut === -1 ? target : target.slice(0, cut);
  return path ? mdJoinPath(mdLinkBase, path) : null;
}

function mdFileLinkHtml(text, target) {
  return '<a class="md-file-link" href="/session_file_raw.php?path=' + encodeURIComponent(target)
    + '" data-file="' + escapeHtml(target) + '">' + text + '</a>';
}

function mdLinkHtml(label, target) {
  var text = escapeHtml(label.replace(/\\([\[\]\\])/g, '$1'));

  if (/^https?:\/\//i.test(target)) {
    var url;
    try { url = new URL(target); } catch (error) { return null; }
    if (url.username || url.password) { return null; }
    var external = mdIsExternalUrl(url);
    return '<a href="' + escapeHtml(url.href) + '"' + (external ? ' target="_blank" rel="noopener noreferrer"' : '') + '>' + text + '</a>';
  }

  var file = mdLooksLikeFilePath(target) ? target : mdResolveRelative(target);
  return file ? mdFileLinkHtml(text, file) : null;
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
  var withoutLinks = withoutCode.replace(/\[((?:\\[\[\]\\]|[^\[\]\\\n])+)\]\(([^\s\x00-\x1f\x7f<>"\\()]+)\)/g, function (match, label, target, offset) {
    var before = withoutCode.charAt(offset - 1);
    if (before === '!' || before === '\\') { return match; }

    var html = mdLinkHtml(label, target);
    if (html === null) { return match; }

    links.push(html);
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

function mdRenderHeading(level, text) {
  return '<h' + level + ' class="md-heading md-heading-' + level + '">' + mdRenderInline(text) + '</h' + level + '>';
}

function mdRenderQuote(lines) {
  return '<blockquote class="md-quote">' + mdRenderInline(lines.join('\n')) + '</blockquote>';
}

function mdRenderList(items, ordered, start) {
  var itemsHtml = items.map(function (item) {
    var task = /^\[([ xX])\]\s+([\s\S]*)$/.exec(item);

    if (task) {
      return '<li class="md-task"><input type="checkbox" disabled' + (task[1] === ' ' ? '' : ' checked') + '><span class="whitespace-pre-wrap break-words">' + mdRenderInline(task[2]) + '</span></li>';
    }

    return '<li class="whitespace-pre-wrap break-words">' + mdRenderInline(item) + '</li>';
  }).join('');

  if (ordered) {
    var startAttr = (start != null && start !== 1) ? (' start="' + start + '"') : '';
    return '<ol class="list-decimal pl-5 space-y-0.5"' + startAttr + '>' + itemsHtml + '</ol>';
  }

  return '<ul class="list-disc pl-5 space-y-0.5">' + itemsHtml + '</ul>';
}

function mdRenderCodeBlock(code, lang) {
  var name = mdGuessLanguage(lang, code);
  var body = name ? highlightCode(code, name) : escapeHtml(code);

  return '<pre class="whitespace-pre overflow-auto rounded border border-slate-800 bg-slate-950/60 px-2 py-1.5 text-xs text-slate-300 my-1"'
    + (name ? ' data-lang="' + name + '"' : '') + '><code>' + body + '</code></pre>';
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

// renderCode(code, lang) may return HTML for a fenced block, or null to keep the plain <pre>.
function renderMarkdown(text, renderCode, baseDir) {
  var previous = mdLinkBase;
  mdLinkBase = typeof baseDir === 'string' ? baseDir : '';
  try {
    return mdRenderSegments(text, renderCode);
  } finally {
    mdLinkBase = previous;
  }
}

function mdRenderSegments(text, renderCode) {
  var extracted = mdExtractFencedCodeBlocks(text);
  var segments = mdSplitIntoSegments(extracted.text);

  return segments.map(function (segment) {
    if (segment.type === 'code') {
      var block = extracted.codeBlocks[segment.index] || { code: '', lang: '' };
      var custom = renderCode ? renderCode(block.code, block.lang) : null;
      return custom !== null && custom !== undefined ? custom : mdRenderCodeBlock(block.code, block.lang);
    }
    if (segment.type === 'table') {
      return mdRenderTable(segment);
    }
    if (segment.type === 'heading') {
      return mdRenderHeading(segment.level, segment.text);
    }
    if (segment.type === 'hr') {
      return '<hr class="md-hr">';
    }
    if (segment.type === 'quote') {
      return mdRenderQuote(segment.lines);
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
