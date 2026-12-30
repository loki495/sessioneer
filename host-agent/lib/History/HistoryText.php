<?php

declare(strict_types=1);

namespace HostAgent\History;

use HostAgent\Services\TranscriptRedactor;

/** Makes one transcript entry's text fit for history: secrets redacted, size bounded. */
final class HistoryText
{
    public const TEXT_MAX_CHARS = 50000;

    private const REDACTED = '[redacted]';

    /**
     * Redaction runs past the kept length so a secret straddling the cut is
     * matched whole and never half-kept; the slack only bounds regex cost on
     * a huge tool output.
     */
    private const REDACT_SLACK_CHARS = 8192;

    /** How far past the kept length, in redacted characters, the window's cut must stay. */
    private const CUT_DISTANCE_CHARS = 4096;

    /** An optional quote, escaped by any run of backslashes when the text is JSON inside JSON. */
    private const QUOTE = <<<'RE'
\\*["']?
RE;

    /**
     * A quoted value, escape-aware so an embedded \" never ends it early. The
     * third form is a value quoted inside escaped JSON: it closes only at the
     * same run of backslashes that opened it; a longer run is content.
     */
    private const QUOTED_VALUE = <<<'RE'
(?:"(?:[^"\\]|\\[\s\S])*+"|'(?:[^'\\]|\\[\s\S])*+'|(?<bs>\\+)"(?:[^"\\\n]++|(?!\k<bs>")\\++"?)*+\k<bs>")
RE;

    /**
     * A closing quote followed by more text (malformed escaping, a closing
     * tag) takes that run with it, so the whole quoted value always goes.
     */
    private const VALUE_END = <<<'RE'
(?=[\s,;:)}\]\\>]|\z)
RE;

    /** A value that is already exactly the marker is left alone, so redaction stays idempotent. */
    private const NOT_MARKER = <<<'RE'
(?!\\*["']?\[redacted\]\\*["']?(?:[\s,;)}\]\\|>]|\z))
RE;

    /** A YAML key on the next line is not the value of an empty one. */
    private const NOT_YAML_KEY = <<<'RE'
(?![A-Za-z0-9_-]+:(?:\s|\z))
RE;

    /** A "." joins key words too, as in Java and Hadoop properties (fs.s3a.secret.key). */
    private const KEYWORD = <<<'RE'
(?:password|passwd|passphrase|pass|pwd|secret|token|api[_.-]?key|access[_.-]?key|(?:secret|private|signing|encryption|master|app)[_.-]?key|credentials?)
RE;

    /**
     * Keywords that make a quoted key secret from anywhere inside it, as a
     * whole word of the name. "pass" is left out: as a word of a key it is
     * mostly a count or a flag ("pass_count", "bypass").
     */
    private const MID_KEYWORD = <<<'RE'
(?:password|passwd|passphrase|pwd|secret|token|credentials?|api[_.-]?key|private[_.-]?key)
RE;

    /**
     * A YAML block scalar's indicator, ending its line (a raw or a \n escaped
     * line break). The rules keep the indicator character after the marker as
     * a sentinel so that BLOCK_LINES_* can then remove the content lines; the
     * rules themselves never scan the block, so a failed value-first attempt
     * from every "value: |" line stays cheap.
     */
    private const BLOCK_HEAD = <<<'RE'
(?:[!&][^\s\\]*+[ \t]++){0,2}+(?<bh>[|>])[+-]?[1-9]?[+-]?(?:[ \t]|\\++t)*+(?<bc>#(?:[^\r\n\\]++|\\++(?!n))*+)?(?=[\r\n]|(?:\\++r)?\\++n)
RE;

    /**
     * The content of a block whose indicator a rule replaced: blank lines and
     * lines indented deeper than the key's line (deeper than its "- " item
     * marker plus two). Measuring from the key line, not from the first
     * content line, keeps this linear: only a deeper key's block can sit
     * inside another one. A lone CR also starts a key line: redact() runs the
     * rules once with it in place, and indentation measured from the raw line
     * start would let a head after it claim no content or the sibling lines.
     * A gutter or diff +/- at the raw line start still prefixes the whole line,
     * so its body lines carry it: that match takes the text up to the last lone
     * CR into the prefix and measures from there, unless the text after that
     * CR starts with a gutter, a diff +/- or a space (a diff context lead) of
     * its own: then it is a line of its own, as with the CR read as LF. After a
     * gutter a space is indentation only when the next line carries a gutter
     * too, since only then do the body lines share that prefix. Without such a
     * prefix, or in that case, the line is left to the match after the CR.
     * A match that takes text up to a CR needs at least one content line, and
     * there a content line may leave out the diff column: the +/- before the
     * CR need not be a diff lead, and a lead read as one would make every body
     * line spend a column on it, so a body at the least indentation (or one
     * after a deeper first line, as with |1) would not count and the head
     * would be removed with the content left in place. Failing instead lets
     * another gutter, lead or list-marker split, or the match after the CR,
     * take it. The body's first content line is that requirement, not a
     * separate lookahead, and a run of empty lines is taken in one step: a
     * long blank run walked line by line on each attempt ran out of
     * pcre.backtrack_limit, leaving only the bare marker.
     */
    private const BLOCK_LINES_RAW = <<<'RE'
/(?:^(?:(?=[ \t]*+\d++(?:\t|\xE2\x86\x92)|[+-](?![ ][^ \t\n]))(?<cr>)|)|(?<=\r)(?!\n))(?<g>[ \t]*+\d++(?:\t|\xE2\x86\x92))?(?<d>[ ]|[+-](?![ ][^ \t\n]))?((?(cr)(?<crp>(?:[^\r\n]*+\r(?!\n))++(?![ \t]*+\d++(?:\t|\xE2\x86\x92)|[ ](?(g)(?![^\r\n]*+\r?\n[ \t]*+\d++(?:\t|\xE2\x86\x92)))|[+-](?![ ][^ \t\n])))?))(?<i>[ \t]*+)(?<l>- )?([^\r\n]*?\[redacted\])[|>](?=\r?\n|\z)(?:(?=\n\n)(?(g)(*FAIL))\n*(?=\n)|\r?\n(?(g)[ \t]*+\d++(?:\t|\xE2\x86\x92))(?(d)[ +-]?)[ \t]*+(?=\r?\n|\z))*+(?>\r?\n(?(g)[ \t]*+\d++(?:\t|\xE2\x86\x92))(?(d)(?(crp)[ +-]?|[ +-]))\k<i>(?(l)  )[ \t]++[^\n]*+(?:(?=\n\n)(?(g)(*FAIL))\n*(?=\n)|\r?\n(?:(?(g)[ \t]*+\d++(?:\t|\xE2\x86\x92))(?(d)[ +-]?)[ \t]*+(?=\r?\n|\z)|(?(g)[ \t]*+\d++(?:\t|\xE2\x86\x92))(?(d)(?(crp)[ +-]?|[ +-]))\k<i>(?(l)  )[ \t]++[^\n]*+))*+|(?(crp)(*FAIL)))/m
RE;

    /**
     * Raw lines continuing an escaped block that ends in an escaped break
     * right before a raw one: blank lines, then indented lines. Blank and
     * content lines may carry a gutter, a grep prefix or a diff +/-. Their
     * depth is not compared with the key's, since the two indentations come
     * from different layers. Without an indented line nothing is taken. A
     * line holding another head's sentinel ends the run, so that head keeps
     * it and its own match removes its body.
     */
    private const RAW_BODY_AFTER_ESCAPED = <<<'RE'
(?:(?:\r\n?|\n)(?:[ \t]*+\d++(?:\t|\xE2\x86\x92)|(?:[^\r\n:]{1,300}?[:-])?\d++[:-]|[+-])?[ \t]*+(?=[\r\n]|\z))*+(?:\r\n?|\n)(?:[ \t]*+\d++(?:\t|\xE2\x86\x92)|(?:[^\r\n:]{1,300}?[:-])?\d++[:-]|[+-])?[ \t]++(?![^\r\n]*?\[redacted\][|>](?:\\|[\r\n]|\z))[^\r\n]*+(?:(?:\r\n?|\n)(?:[ \t]*+\d++(?:\t|\xE2\x86\x92)|(?:[^\r\n:]{1,300}?[:-])?\d++[:-]|[+-])?(?:[ \t]*+(?=[\r\n]|\z)|[ \t]++(?![^\r\n]*?\[redacted\][|>](?:\\|[\r\n]|\z))[^\r\n]*+))*+
RE;

    /**
     * The same inside a JSON string: lines start after a \n escape or the
     * opening quote and end at the closing quote. A ' or b' at a raw line
     * start opens a Python repr; the line-start alternatives leave it to them
     * so it is never taken as part of the key line. The key line is scanned
     * possessively up to the sentinel: a lazy group ran out of JIT stack on a
     * long line with no quote. At a raw line start the spaces, quote or lone
     * CR before the key may lie outside the escaped text, so the key's depth
     * there is unknown: any indented line counts as content, unless it ends in
     * a sentinel (a sibling head: taken here, its sentinel would go and its
     * body stay), holds a lone CR (later rules measure the next raw line from
     * it) or is cut short by an escape (the next head's key line starts
     * there); such a line keeps the key's depth rule. The raw lines after the
     * last escaped break are taken too, also after spaces before an LF; a
     * lone CR there is the line's content, as without the raw lines, and an
     * escaped line after the break that ends in a sentinel is a head of its
     * own. A content line holding a head a lone CR ends takes the indented raw
     * lines after it as well, since that head's sentinel goes with the line.
     */
    private const BLOCK_LINES_ESCAPED = <<<'RE'
/(?:(?:^|(?<=\n))(?!b?')(?<rs>)|(?<=^')|(?<=^b')|(?<=\n')|(?<=\nb')|(?<=(?<!\\)(?:\\\\){0,20}\\n)|(?<=(?<!\\)(?:\\\\){0,20}"))(?<g>[ ]*+\d++(?:\\t|\xE2\x86\x92|\\u2192))?(?<d>[ ]|[+-](?![ ][^ \t\n]))?([ ]*+)(- )?((?:[^\\"\n\[]++|\\[^rn\n]|\[(?!redacted\][|>](?:\\r)?\\n))*+\[redacted\])[|>](?=(?:\\r)?\\n)(?:(?>(?:\\r)?\\n(?:[ \t]++(?=\r?\n))?(?=[\r\n])(?!(?:[^\\"\n\[]++|\\[^rn\n]|\[(?!redacted\][|>](?:(?:\\r)?\\n|[\r\n]|\z)))*+\[redacted\][|>](?:(?:\\r)?\\n|[\r\n]|\z))
RE . self::RAW_BODY_AFTER_ESCAPED . <<<'RE'
)|(?:\\r)?\\n(?:(?(g)[ ]*+\d++(?:\\t|\xE2\x86\x92|\\u2192))(?(d)[ +-]?)[ ]*+(?=(?:\\r)?\\n|\\*"|\z)|(?(g)[ ]*+\d++(?:\\t|\xE2\x86\x92|\\u2192))(?:(?(rs)(?!(?:[^\\"\n\[]++|\\[^rn\n]|\[(?!redacted\][|>](?:(?:\\r)?\\n|[\r\n]|\z)))*+\[redacted\][|>](?:(?:\\r)?\\n|[\r\n]|\z))(?(d)[+-]?)[ ]++(?=(?:[^\\"\n\r]++|\\[^rn\n])*+(?:\\[rn]|"|\n|\z))|(*FAIL))|(?(d)[ +-])\4(?(5)  )[ ]++)(?:(?=(?:[^\\"\n\[]++|\\[^rn\n]|\[(?!redacted\][|>]\r(?!\n)))*+\[redacted\][|>]\r(?!\n))(?:[^\\"\n]++|\\[^rn\n])*+(?>
RE . self::RAW_BODY_AFTER_ESCAPED . <<<'RE'
)?|(?:[^\\"\n]++|\\[^rn\n])*+)))*+/
RE;

    /**
     * The same at a deeper JSON level (\\n inside a JSON string inside a JSON
     * string): the escape run that ends the key line is the line break for
     * the whole block. A shorter run is an outer-level escape or the inner
     * string's closing quote, so it ends the block. Only a single quoted key
     * can precede the rest of the line; repeated quotes cannot make every
     * possible start scan the whole line again. A raw line start counts any
     * indented line as content, as in BLOCK_LINES_ESCAPED.
     */
    private const BLOCK_LINES_DEEP = <<<'RE'
/(?:(?:^|(?<=\n))(?<rs>)|(?<=\\n)|(?<="))(?<g>[ ]*+\d++(?:\\++t|\xE2\x86\x92|\\++u2192))?(?<d>[ ]|[+-](?![ ][^ \t\n]))?([ ]*+)(- )?((?:\\++"[^\\"\n]++\\++")?(?:[^\\"\n\[]++|\\++[^rn\n\\"]|\[(?!redacted\][|>](?:\\++r)?\\{2,}+n))*+\[redacted\])[|>](?=(?:\\++r)?(?<nb>\\{2,}+)n)(?:(?>(?:\k<nb>r)?\k<nb>n(?:[ \t]++(?=\r?\n))?(?=[\r\n])(?!(?:[^\\"\n\[]++|(?=\k<nb>)(?!\k<nb>[rn])\\++[^\\\n]?|\[(?!redacted\][|>](?:(?:\k<nb>r)?\k<nb>n|[\r\n]|\z)))*+\[redacted\][|>](?:(?:\k<nb>r)?\k<nb>n|[\r\n]|\z))
RE . self::RAW_BODY_AFTER_ESCAPED . <<<'RE'
)|(?:\k<nb>r)?\k<nb>n(?:(?(g)[ ]*+\d++(?:\\++t|\xE2\x86\x92|\\++u2192))(?(d)[ +-]?)[ ]*+(?=(?:\k<nb>r)?\k<nb>n|\\*"|\z)|(?(g)[ ]*+\d++(?:\\++t|\xE2\x86\x92|\\++u2192))(?:(?(rs)(?!(?:[^\\"\n\[]++|(?=\k<nb>)(?!\k<nb>[rn])\\++[^\\\n]?|\[(?!redacted\][|>](?:(?:\k<nb>r)?\k<nb>n|[\r\n]|\z)))*+\[redacted\][|>](?:(?:\k<nb>r)?\k<nb>n|[\r\n]|\z))(?(d)[+-]?)[ ]++(?=(?:[^\\"\n\r]++|(?=\k<nb>)(?!\k<nb>[rn])\\++[^\\\n\r]?)*+(?:\k<nb>[rn]|\\*"|\n|\z))|(*FAIL))|(?(d)[ +-])\4(?(5)  )[ ]++)(?:(?=(?:[^\\"\n\[]++|(?=\k<nb>)(?!\k<nb>[rn])\\++[^\\\n]?|\[(?!redacted\][|>]\r(?!\n)))*+\[redacted\][|>]\r(?!\n))(?:[^\\"\n]++|(?=\k<nb>)(?!\k<nb>[rn])\\++[^\\\n]?)*+(?>
RE . self::RAW_BODY_AFTER_ESCAPED . <<<'RE'
)?|(?:[^\\"\n]++|(?=\k<nb>)(?!\k<nb>[rn])\\++[^\\\n]?)*+)))*+/
RE;

    /**
     * A block scalar in grep or ripgrep output: every line carries the
     * file's "path:N:" or "path-N-" prefix (or only one of the two parts).
     * At least one content line must carry the same prefix, so a plain
     * "password: |" line, whose key looks like a path, falls through to
     * BLOCK_LINES_RAW. The leading lookahead rejects a line that does not end
     * in the sentinel after one scan. A key line starts after a lone CR too,
     * as in BLOCK_LINES_RAW, and a prefix at the raw line start takes the text
     * up to the last lone CR with it. Only a raw line start scans past a lone
     * CR: a scan to the line end from every CR was quadratic on progress output.
     */
    private const BLOCK_LINES_GREP_RAW = <<<'RE'
/(?:^|(?<=\r)(?!\n))(?=(?(?<=\r)[^\r\n]*?|[^\n]*?)\[redacted\][|>]\r?$)(?<pre>(?:(?<gp>[^\r\n:]{1,300}?)[:-])?(?<gn>\d++[:-])?(?:[^\r\n]*+\r(?!\n))*+)(?(gp)|(?(gn)|(*FAIL)))([ \t]*+)(- )?((?:[^\r\n\[]++|\[(?!redacted\][|>]\r?$))*+\[redacted\])[|>](?:\r?\n(?(gp)\k<gp>[:-])(?(gn)\d++[:-])(?:[ \t]*+(?=\r?\n|\z)|\4(?(5)  )[ \t]++[^\n]*+))++/m
RE;

    /** The same inside a JSON string or a Python repr (' or b' at a raw line start). */
    private const BLOCK_LINES_GREP_ESCAPED = <<<'RE'
/(?:^|(?<=\n)|(?<=^')|(?<=^b')|(?<=\n')|(?<=\nb')|(?<=(?<!\\)(?:\\\\){0,20}\\n)|(?<=(?<!\\)(?:\\\\){0,20}"))(?=(?:[^\\"\n\[]++|\\[^rn\n]|\[(?!redacted\][|>](?:\\r)?\\n))*+\[redacted\][|>](?:\\r)?\\n)(?<pre>(?:(?<gp>[^\r\n:\\"]{1,300}?)[:-])?(?<gn>\d++[:-])?)(?(gp)|(?(gn)|(*FAIL)))([ ]*+)(- )?((?:[^\\"\n\[]++|\\[^rn\n]|\[(?!redacted\][|>](?:\\r)?\\n))*+\[redacted\])[|>](?:(?:\\r)?\\n(?(gp)\k<gp>[:-])(?(gn)\d++[:-])(?:[ ]*+(?=(?:\\r)?\\n|\\*"|\z)|\4(?(5)  )[ ]++(?:[^\\"\n]++|\\[^rn\n])*+))++/
RE;

    /**
     * The same at a deeper JSON level, measured like BLOCK_LINES_DEEP: the
     * escape run ending the key line is every line break of the block. One
     * quoted key may follow the prefix, so starts after many quotes never
     * rescan the line.
     */
    private const BLOCK_LINES_GREP_DEEP = <<<'RE'
/(?:^|(?<=\n)|(?<=\\n)|(?<="))(?=(?:[^\\"\n\[]++|\\++[^rn\n\\"]|\[(?!redacted\][|>](?:\\++r)?\\{2,}+n))*+(?:\\++"[^\\"\n]++\\++"(?:[^\\"\n\[]++|\\++[^rn\n\\"]|\[(?!redacted\][|>](?:\\++r)?\\{2,}+n))*+)?\[redacted\][|>](?:\\++r)?\\{2,}+n)(?<pre>(?:(?<gp>[^\r\n:\\"]{1,300}?)[:-])?(?<gn>\d++[:-])?)(?(gp)|(?(gn)|(*FAIL)))([ ]*+)(- )?((?:\\++"[^\\"\n]++\\++")?(?:[^\\"\n\[]++|\\++[^rn\n\\"]|\[(?!redacted\][|>](?:\\++r)?\\{2,}+n))*+\[redacted\])[|>](?=(?:\\++r)?(?<nb>\\{2,}+)n)(?:(?:\k<nb>r)?\k<nb>n(?(gp)\k<gp>[:-])(?(gn)\d++[:-])(?:[ ]*+(?=(?:\k<nb>r)?\k<nb>n|\\*"|\z)|\4(?(5)  )[ ]++(?:[^\\"\n]++|(?=\k<nb>)(?!\k<nb>[rn])\\++[^\\\n]?)*+))++/
RE;

    /**
     * More terms of a PHP string concatenation ($x . 'secret'); a term is a
     * quoted string or a bare variable or constant. Unbounded on purpose: it
     * ends a match, so nothing it took is scanned again.
     */
    private const CONCAT = <<<'RE'
(?:(?:(?:\s|\\++[nrt])*+\.(?:\s|\\++[nrt])*+(?=\\*["'$])|[ \t]*+\.[ \t]*+|(?<=\.)(?:\s|\\++[nrt])++(?=\\*["'$]))(?:"(?:[^"\\]|\\[\s\S])*+"|'(?:[^'\\]|\\[\s\S])*+'|(?<cb>\\++)"(?:[^"\\\n]++|(?!\k<cb>")\\++"?)*+\k<cb>"|[^\s,;()'"]++))*+
RE;

    /** What makes a variable or field name secret-like, anywhere in the name. */
    private const NAME_KEYWORD = <<<'RE'
(?:password|passwd|pass|pwd|secret|token|api[_. -]?key|[_.]key|credentials?|authorization)
RE;

    /**
     * Where a field may start: not inside a word, and never inside a run of
     * backslashes (a start at every backslash of a long run made the pair
     * rules quadratic), except right after a literal \n, \r or \t escape.
     */
    private const FIELD_START = <<<'RE'
(?:(?<![A-Za-z0-9_\\-])|(?<=\\[nrt]))
RE;

    /**
     * A quoted name holds anything up to its closing quote (JSON escapes such
     * as \u00f1 or \/ included); an unquoted
     * (YAML) one is a plain identifier. A spaced unquoted name never runs on
     * into a following value key, also across a literal \n escape. Its length
     * is capped by one lookahead: a bounded repeat of the tempered group makes
     * the compiled pattern too large. The spaces after the separator are
     * possessive: when the name could also start with them, a long space run
     * was cubic and hit the backtrack limit.
     */
    private const NAME_FIELD = self::FIELD_START . <<<'RE'
\\*["']?(?:parameter)?(?:name|key)\\*["']?\s*+[:=]\s*+(?:(?<nq>\\*)["'](?=(?:[^"'\\\n{}\[\]]|\\+[^"'\\\n]){0,260}+\k<nq>["'])(?:[^"'\\\n{}\[\]]|\\+[^"'\\\n])*?
RE . self::NAME_KEYWORD . <<<'RE'
(?:[^"'\\\n{}\[\]]|\\+[^"'\\\n])*+\k<nq>["']|(?!\\*["'])(?=[A-Za-z0-9_.:\/@~ \\-]{0,260}+(?![A-Za-z0-9_.:\/@~ \\-]))
RE . self::UNQUOTED_NAME_CHAR . '*' . self::NAME_KEYWORD . self::UNQUOTED_NAME_CHAR . <<<'RE'
*\\*["']?(?=\\+[nrt]|[^A-Za-z0-9_.:\/@~\\-]|\z))
RE;

    /**
     * One character of an unquoted name that does not run on into a
     * following value key. The value-key check runs only where a space run
     * (or a literal \n escape) starts and sees the whole run from there;
     * checking at every character of a long run was quadratic, and the
     * value-first rule repeats the name scan from every value nearby. The
     * guard is atomic: two ways to pass a space would each be backtracked.
     */
    private const UNQUOTED_NAME_CHAR = <<<'RE'
(?:(?>(?<= |\\[nrt])|(?!(?:\s|\\+[nrt])++\\*["']?(?:parameter)?value\\*["']?\s*[:=]))[A-Za-z0-9_.:\/@~ \\-])
RE;

    private const VALUE_FIELD = self::FIELD_START . <<<'RE'
\\*["']?(?:parameter)?value\\*["']?\s*+[:=]\s*+
RE;

    /**
     * A JSON field of any name whose string value names a secret, as in a
     * form or secret-manager field list ({"label": "API token", "value": ...}).
     */
    private const LABEL_FIELD = self::FIELD_START . <<<'RE'
(?<gq>\\*)"[A-Za-z0-9_ -]{1,60}+\k<gq>"\s*+:\s*+\k<gq>"(?=[^"\\\n{}\[\]]{0,260}+\k<gq>")[^"\\\n{}\[\]]*?
RE . self::NAME_KEYWORD . <<<'RE'
[^"\\\n{}\[\]]*+\k<gq>"
RE;

    /** Fields between a name and its value stay inside one object: no braces or brackets, no new YAML list item. */
    private const PAIR_GAP = <<<'RE'
(?:[^{}\[\]\n]|\n(?![ \t]*-[ \t])){0,300}?
RE;

    /**
     * Secret shapes common in transcripts (config files, .env files, shell
     * commands a tool ran) that TranscriptRedactor's patterns miss, mostly
     * because its leading \b treats "_" as a word character so DB_PASSWORD
     * or aws_secret_access_key never match its keyword rule.
     *
     * @return list<array{string, string|callable(array<array-key, string>): string}>
     */
    private static function extra_patterns(): array
    {
        static $patterns = null;
        if ($patterns !== null) return $patterns;

        $quoted = self::QUOTED_VALUE . '(?:' . self::VALUE_END . '|\S{1,1000}+)';
        $value = '(' . self::BLOCK_HEAD . '|(?:' . $quoted . '|\S+)' . self::CONCAT . ')';
        $keyword = '(?<![A-Za-z0-9_])[A-Za-z0-9_]*' . self::KEYWORD . self::QUOTE . '\s*';
        // An unquoted value-first value may hold a few commas; one followed by a space or by another key and separator ends it.
        // The pieces are capped (a group cannot take a large bounded repeat) so a failed attempt from every "value:" stays cheap.
        $valueFirst = '[^\s,{}\[\]]{1,1000}+(?:,(?!\s|\\\\*["\'][A-Za-z0-9_-]++\\\\*["\']\s*[:=]|[A-Za-z0-9_-]++\s*(?::|=)\s)[^\s,{}\[\]]{0,1000}+){0,4}+';
        // A key word starts after the quote, a separator or a lower-to-upper camel step, and ends before a separator, the same step or the quote.
        $midKey = '(?:(?<=["\'_.\- ])|(?<=[a-z0-9])(?=[A-Z]))(?i:' . self::MID_KEYWORD . ')(?:(?=[_.\- ])|(?<=[a-z])(?=[A-Z])|(?=\\\\*["\']))(?![_.\- ]?(?i:type|name|arn|policy|min|max|length)(?![a-z]))(?!Id(?![a-z]))';
        // A block indicator stays after the marker as the sentinel BLOCK_LINES_* look for.
        $keepHead = static fn (array $m): string => $m[1] . self::REDACTED . ($m['bh'] ?? '') . ($m['bc'] ?? '');
        $patterns = [
            // Key blocks go first: a keyword rule that took only the BEGIN line would hide the block from TranscriptRedactor's own PEM rule.
            ['/-----BEGIN [A-Z0-9 ]*PRIVATE KEY(?: BLOCK)?-----[\s\S]*?(?:-----END [A-Z0-9 ]*PRIVATE KEY(?: BLOCK)?-----|\z)/', self::REDACTED],
            // Env lists (Kubernetes, ECS, CloudFormation, CI) name the variable in one field and give its value in
            // another. These run before the keyword rule, whose "," separator would otherwise take the "value" key.
            // The name is atomic because a spaced name has many possible ends, each retrying the gap scan.
            ['/((?>' . self::NAME_FIELD . ')' . self::PAIR_GAP . self::VALUE_FIELD . self::NOT_MARKER . ')' . $value . '/i', $keepHead],
            // A field of any other name counts only when the value field follows it directly.
            ['/(' . self::LABEL_FIELD . '(?:\s|\\\\+[nrt])*+,(?:\s|\\\\+[nrt])*+' . self::VALUE_FIELD . self::NOT_MARKER . ')' . $value . '/i', $keepHead],
            // A value-first block scalar whose body is longer than PAIR_GAP: the name field is looked for after the body.
            // Indentation distinguishes scalar text from the sibling name. Possessive skips keep a backtrack point per body line off the JIT stack.
            ['/^((?<bi>[ \t]*+)(?<bl>- )?' . self::VALUE_FIELD . self::NOT_MARKER . ')(' . self::BLOCK_HEAD . ')(?=(?:\r?\n(?:[ \t]*+(?=\r?\n)|\k<bi>(?(bl)  )[ \t]++[^\n]*+))*+\r?\n\k<bi>(?(bl)  )' . self::NAME_FIELD . ')/im', $keepHead],
            ['/(?:^|(?<=\n)|(?<=\\\\n)|(?<="))((?<bi>[ ]*+)(?<bl>- )?' . self::VALUE_FIELD . self::NOT_MARKER . ')(' . self::BLOCK_HEAD . ')(?=(?:\\\\++r)?(?<bn>\\\\++)n)(?=(?:(?:\k<bn>r)?\k<bn>n(?:[ ]*+(?=(?:\k<bn>r)?\k<bn>n)|\k<bi>(?(bl)  )[ ]++(?:[^\\\\"\n]++|(?=\k<bn>)(?!\k<bn>[rn])\\\\++[^\\\\\n]?)*+))*+(?:\k<bn>r)?\k<bn>n\k<bi>(?(bl)  )' . self::NAME_FIELD . ')/i', $keepHead],
            // The value is possessive and bounded: a failed lookahead retried at every shorter length, or a scan to the end of a
            // long unbroken run from every "value=", made this quadratic on minified JSON and query strings.
            ['/(' . self::VALUE_FIELD . self::NOT_MARKER . ')(' . self::BLOCK_HEAD . '|' . $quoted . '|' . $valueFirst . '|\S{1,1000}+)(?=' . self::PAIR_GAP . self::NAME_FIELD . ')/i', $keepHead],
            // Hadoop and similar XML configuration: <name>...secret...</name> then <value>.
            ['/(<name>\s*+(?=[^<\n]{0,260}+<)[^<\n]*?' . self::NAME_KEYWORD . '[^<\n]*+<\\\\*\/name>(?:(?:\s|\\\\[nrt])*+<(?!value>)[A-Za-z]{1,30}+>[^<]{0,500}+<\\\\*\/[A-Za-z]{1,30}+>){0,3}+(?:\s|\\\\[nrt])*+<value>(?!\[redacted\]<))((?:<!\[CDATA\[(?=[\s\S]{0,20000}?\]\]>)(?:[^\]]++|\](?!\]>))*+\]\]>|[^<]++)++)/i', '$1' . self::REDACTED],
            // An XML element named by a keyword (<password>, <db.password>, <secretKey>); the closing tag must follow, so prose like "<token> with" is kept.
            ['/(<(?<xt>(?:[A-Za-z0-9_.:-]{0,60}?(?:[_.:-]|(?<=[a-z0-9])(?=[A-Z])))?(?i:' . self::KEYWORD . '))(?:\s[^<>]{0,200}+)?>(?!\[redacted\]<))((?:<!\[CDATA\[(?=[\s\S]{0,20000}?\]\]>)(?:[^\]]++|\](?!\]>))*+\]\]>|[^<]++)++)(?=<\\\\*\/\k<xt>>)/', '$1' . self::REDACTED],
            // A quoted key with a keyword as one of its words ("SecretString", "clientSecretValue"). Only a quoted
            // string value counts, so counters such as "tokenCount": 12 stay; "input_tokens" has no such word.
            ['/(' . self::FIELD_START . '(?<mq>\\\\*)(?<mc>["\'])(?=[A-Za-z0-9_.\- ]{1,80}+\k<mq>\k<mc>\s*+(?::|=>))[A-Za-z0-9_.\- ]*?' . $midKey . '[A-Za-z0-9_.\- ]*+\k<mq>\k<mc>\s*+(?::|=>)\s*+' . self::NOT_MARKER . ')(' . $quoted . self::CONCAT . ')/', '$1' . self::REDACTED],
            // After => or a function argument's "," the value is code and ends at , ; ( or ). A "," followed by a
            // quoted key and a colon is the next JSON or YAML field, not a separator.
            // A match may start only where a word run starts: allowing a start after every "_" made this quadratic on long underscore runs.
            ['/(' . $keyword . '(?:=>|,(?!\s*\\\\*["\'][^"\'\n]{0,200}?\\\\*["\']\s*:))(?:\s|\\\\++[nrt])*+' . self::NOT_MARKER . self::NOT_YAML_KEY . ')((?:' . $quoted . '|[^\s,;()]++)' . self::CONCAT . ')/i', '$1' . self::REDACTED],
            // After = or : an unquoted value runs to the next whitespace, so ; ( ) inside a password do not end it.
            ['/(' . $keyword . '(?:=(?!>)|:)(?:\s|\\\\++[nrt])*+' . self::NOT_MARKER . self::NOT_YAML_KEY . ')' . $value . '/i', $keepHead],
            ['/(\bmysql(?:dump|admin)?\b[^\n]{0,300}?\s-p)(\'[^\']*\'|"[^"]*"|[^\s\'"]+)/', '$1' . self::REDACTED],
            ['/(\b(?:sshpass|redis-cli)\b[^\n]{0,300}?\s-[pa][ \t]*)(\'[^\']*\'|"[^"]*"|[^\s\'"]+)/', '$1' . self::REDACTED],
            ['/(\bdocker\s+login\b[^\n]{0,300}?\s(?:-p|--password)[=\s]+)(\'[^\']*\'|"[^"]*"|[^\s\'"]+)/', '$1' . self::REDACTED],
            ['/((?:\s-u|--user)[=\s]+[^\s:]+:)(\S+)/', '$1' . self::REDACTED],
            // Fixed-prefix tokens, TranscriptRedactor's own and new ones, also right after a literal \n, \r or \t escape:
            // in JSON-shaped tool output the escape's letter is a word character, so a plain \b never matches there.
            ['/(?:(?<=\\\\[nrt])|\b)(?:sk-ant-[A-Za-z0-9_-]+|sk-[A-Za-z0-9_-]{20,}|gh[pousr]_[A-Za-z0-9]{8,}|github_pat_[A-Za-z0-9_]{8,}|AKIA[0-9A-Z]{16}|xox[abprs]-[A-Za-z0-9-]+|[rs]k_(?:live|test)_[A-Za-z0-9]{8,}|AIza[0-9A-Za-z_-]{30,}|glpat-[A-Za-z0-9_-]{16,}|npm_[A-Za-z0-9]{30,})/', self::REDACTED],
            ['/\b((?:Set-)?Cookie\s*:\s*)[^\r\n]+/i', '$1' . self::REDACTED],
            // The grep rules go first: BLOCK_LINES_RAW would take a prefixed block as one with no content lines.
            [self::BLOCK_LINES_GREP_RAW, '$1$4$5$6'],
            [self::BLOCK_LINES_GREP_ESCAPED, '$1$4$5$6'],
            [self::BLOCK_LINES_GREP_DEEP, '$1$4$5$6'],
            [self::BLOCK_LINES_RAW, '$2$3$4$6$7$8'],
            [self::BLOCK_LINES_ESCAPED, '$2$3$4$5$6'],
            [self::BLOCK_LINES_DEEP, '$2$3$4$5$6'],
        ];

        return $patterns;
    }

    /** Tool-input keys whose value is a secret whatever its type. */
    private const SECRET_KEY_PATTERN = '/(pass|pwd|secret|token|api[_.-]?key|access[_.-]?key|authorization|(?<![a-z])auth(?![a-z])|credential|cookie|[_.]key$)/i';

    /**
     * The extra patterns run before TranscriptRedactor as well as after it:
     * its keyword rule takes the "=" of "'password' => 'x'" as the separator
     * and redacts only ">", which would hide the real value from them; the
     * second pass catches shapes revealed once ANSI escapes are stripped.
     * TranscriptRedactor runs twice because its keyword rule turns a quoted
     * marker into a bare one and only a second run takes the "}" after it,
     * which would otherwise make a second redact() change the text again.
     */
    public static function redact(string $text): string
    {
        // Escapes are stripped first so the block-scalar rules see the real line structure; TranscriptRedactor's own keyword
        // rule would otherwise consume the "|" a coloured "password:" line leaves for them.
        $stripped = preg_replace('/\x1B(?:\[[0-?]*[ -\/]*[@-~]|\][^\x07\x1B]*(?:\x07|\x1B\\\\)|[@-Z\\\\-_])/', '', $text);
        // The same colour codes JSON-escaped (\u001b[33m), at any escape depth.
        $stripped = $stripped === null ? null : preg_replace('/\\\\++u001[bB]\[[0-?]*[ -\/]*[@-~]/', '', $stripped);
        // A lone CR (classic Mac line ends, progress output) would hide a block's content lines from the line-based rules.
        // Inside a body line it is that line's content, so the rules first run with it in place: turned into a line
        // break, it would end the block and leave the rest of the line outside. A head it ends keeps its sentinel.
        if ($stripped !== null && preg_match('/\r(?!\n)/', $stripped) === 1) {
            $stripped = preg_replace('/\r(?!\n)/', "\n", self::redact_extra($stripped));
            // Falling back to the input here would skip the redaction just done.
            if ($stripped === null) return self::REDACTED;
        }
        $text = self::redact_extra($stripped ?? $text);
        // TranscriptRedactor's keyword rule takes a value up to whitespace, so "password: [redacted]\nuser:" would lose the
        // next line's key; a vertical tab after the marker ends that value and is removed again afterwards.
        $text = preg_replace('/\[redacted\](?=\\\\++[rn])/', "[redacted]\v", $text) ?? $text;
        $text = TranscriptRedactor::redact(TranscriptRedactor::redact($text));
        return self::redact_extra(preg_replace('/\[redacted\]\x0B/', '[redacted]', $text) ?? $text);
    }

    /**
     * A literal \\n in an encoded YAML comment has a longer escape run than
     * the real newline. Read up to three JSON string layers, retaining byte
     * spans so only comments on already-redacted heads are removed. A cut
     * history window may end before a string's closing quote.
     */
    private static function strip_block_comments(string $text): string
    {
        if (!str_contains($text, '#') || !str_contains($text, self::REDACTED)) return $text;
        $ranges = [];
        $handled = [];
        self::block_comment_ranges($text, null, null, 0, $ranges, $handled);
        self::simple_block_comment_ranges($text, $ranges, $handled);
        $out = '';
        $kept = 0;
        // Walking source positions merges ranges without sorting or rescanning a tail per head.
        for ($i = 0, $length = strlen($text); $i < $length; ++$i) {
            if (!isset($ranges[$i])) continue;
            if ($i >= $kept) $out .= substr($text, $kept, $i - $kept);
            $kept = max($kept, $ranges[$i]);
        }
        return $out . substr($text, $kept);
    }

    /**
     * A head the JSON string reader could not place (a single-quoted or
     * unquoted escaped fragment, or a string with an invalid escape). The real
     * line break is never a longer backslash run than anything else on its
     * physical line: a literal \\n in the comment is escaped one level more, and
     * the lines after the head use the real run. The comment therefore ends at
     * the first break with the shortest run found up to the end of the physical
     * line, or at the raw line break when there is none; any other escape is
     * comment text.
     *
     * @param array<int, int> $ranges
     * @param array<int, true> $handled
     */
    private static function simple_block_comment_ranges(string $text, array &$ranges, array $handled): void
    {
        $length = strlen($text);
        $scan = 0;
        $breaks = [];
        $shortest = [];
        $lineFrom = 0;
        $lineTo = -1;
        $next = 0;
        while ($scan < $length && ($offset = strpos($text, self::REDACTED, $scan)) !== false) {
            $after = $offset + strlen(self::REDACTED);
            $scan = $after;
            if (!isset($text[$after + 1]) || ($text[$after] !== '|' && $text[$after] !== '>') || $text[$after + 1] !== '#') continue;
            $start = $after + 1;
            if (isset($handled[$start])) continue;
            // Breaks are collected once per physical line, so heads sharing a line never rescan it.
            if ($start < $lineFrom || $start >= $lineTo) {
                [$breaks, $shortest, $lineTo] = self::line_breaks($text, $start);
                $lineFrom = $start;
                $next = 0;
            }
            while (isset($breaks[$next]) && $breaks[$next][0] < $start) ++$next;
            if (!isset($breaks[$next])) {
                // With no escaped break, the raw one ends the comment, as BLOCK_HEAD required. A head here lies in an
                // apparent string: an unmatched quote before it paired with one in the comment.
                if ($lineTo < $length) $ranges[$start] = max($ranges[$start] ?? 0, $lineTo);
                $scan = max($scan, $lineTo);
                continue;
            }
            $best = $breaks[$shortest[$next]];
            $ranges[$start] = max($ranges[$start] ?? 0, $best[0]);
            // Every marker before the chosen break is inside this comment, so the scan never returns to it.
            $scan = max($scan, $best[2]);
        }
    }

    /**
     * The escaped line breaks from $from to the end of its physical line (a
     * raw CR or LF, or the end of the text), and for each one the index of the
     * first shortest break at or after it.
     *
     * @return array{list<array{int, int, int}>, list<int>, int} [start of run, run length, end], suffix index, end of line
     */
    private static function line_breaks(string $text, int $from): array
    {
        $length = strlen($text);
        $breaks = [];
        $at = $from;
        while (true) {
            $at += strcspn($text, "\r\n\\", $at);
            if ($at >= $length || $text[$at] !== '\\') break;
            $runStart = $at;
            $at += strspn($text, '\\', $at);
            $run = $at - $runStart;
            $char = $text[$at] ?? '';
            if ($char === 'r') {
                $lf = strspn($text, '\\', $at + 1);
                if ($lf === 0 || ($text[$at + 1 + $lf] ?? '') !== 'n') {
                    ++$at;
                    continue;
                }
                // An r-run of another length is comment text, not half of a CRLF break.
                if ($lf !== $run) $runStart = $at + 1;
                $run = $lf;
                $at += 1 + $lf;
            } elseif ($char !== 'n') {
                continue;
            }
            ++$at;
            $breaks[] = [$runStart, $run, $at];
        }
        $shortest = [];
        for ($i = count($breaks) - 1; $i >= 0; --$i) {
            $shortest[$i] = isset($shortest[$i + 1]) && $breaks[$shortest[$i + 1]][1] < $breaks[$i][1] ? $shortest[$i + 1] : $i;
        }
        ksort($shortest);
        return [$breaks, array_values($shortest), $at];
    }

    /** @return array{string, int}|null Null means invalid JSON escape syntax. */
    private static function json_escape(string $view, int $at): ?array
    {
        $left = strlen($view) - $at;
        if ($left === 1) return ['\\', 1];
        $escape = $view[$at + 1];
        $decoded = match ($escape) {
            '"', '\\', '/' => $escape,
            'n' => "\n", 'r' => "\r", 't' => "\t", 'b' => "\x08", 'f' => "\x0c",
            default => null,
        };
        if ($decoded !== null) return [$decoded, 2];
        if ($escape !== 'u') return null;

        $unit = substr($view, $at, min(6, $left));
        $digits = substr($unit, 2);
        if ($digits !== '' && !ctype_xdigit($digits)) return null;
        if ($left < 6) return [$unit, $left]; // An unfinished EOF token stays opaque.
        $point = hexdec($digits);
        if ($point >= 0xd800 && $point <= 0xdbff) {
            $tail = substr($view, $at + 6, 6);
            if (strlen($tail) < 6) {
                if ($tail === '' || $tail === '\\' || (str_starts_with($tail, '\\u') && (substr($tail, 2) === '' || ctype_xdigit(substr($tail, 2))))) {
                    return [$unit . $tail, 6 + strlen($tail)];
                }
                return null;
            }
            if (!str_starts_with($tail, '\\u') || !ctype_xdigit(substr($tail, 2))) return null;
            $low = hexdec(substr($tail, 2));
            if ($low < 0xdc00 || $low > 0xdfff) return null;
            $unit .= $tail;
        } elseif ($point >= 0xdc00 && $point <= 0xdfff) {
            return null;
        }
        $decoded = json_decode('"' . $unit . '"');
        return is_string($decoded) ? [$decoded, strlen($unit)] : null;
    }

    /**
     * @param list<int>|null $sourceStarts
     * @param list<int>|null $sourceEnds Exclusive source ends for each decoded byte.
     * @param array<int, int> $ranges
     * @param array<int, true> $handled Source offsets of the comments placed here.
     */
    private static function block_comment_ranges(string $view, ?array $sourceStarts, ?array $sourceEnds, int $depth, array &$ranges, array &$handled): void
    {
        $strings = [];
        $children = [];
        $length = strlen($view);
        for ($i = 0; $i < $length; ++$i) {
            if ($view[$i] !== '"') continue;
            $open = $i;
            $child = '';
            $starts = [];
            $ends = [];
            $valid = true;
            $lastBreak = -1;
            for (++$i; $i < $length && $view[$i] !== '"';) {
                if (ord($view[$i]) < 0x20) {
                    $valid = false;
                    break;
                }
                $count = 1;
                $piece = $view[$i];
                if ($piece === '\\') {
                    $escape = self::json_escape($view, $i);
                    if ($escape === null) {
                        $valid = false;
                        break;
                    }
                    [$piece, $count] = $escape;
                }
                // A line break escaped at this level or a deeper one.
                if ($piece === "\n" || ($piece === '\\' && ($view[$i + $count] ?? '') === 'n')) $lastBreak = $i;
                $child .= $piece;
                for ($byte = 0, $size = strlen($piece); $byte < $size; ++$byte) {
                    $starts[] = $sourceStarts[$i] ?? $i;
                    $ends[] = $sourceEnds[$i + $count - 1] ?? $i + $count;
                }
                $i += $count;
            }
            // YAML comments and multiline quoted code are not JSON string wrappers.
            if (!$valid) continue;
            $strings[] = [$open, min($i + 1, $length), $lastBreak];
            if ($depth < 3 && str_contains($child, '#') && str_contains($child, self::REDACTED)) {
                $children[] = [$child, $starts, $ends];
            }
        }

        $stringIndex = 0;
        $scan = 0;
        while ($scan < $length && ($offset = strpos($view, self::REDACTED, $scan)) !== false) {
            $after = $offset + strlen(self::REDACTED);
            $scan = $after;
            if (!isset($view[$after + 1]) || ($view[$after] !== '|' && $view[$after] !== '>') || $view[$after + 1] !== '#') continue;
            while (isset($strings[$stringIndex]) && $strings[$stringIndex][1] <= $offset) ++$stringIndex;
            // A string with no escaped line break after the head is an unmatched quote paired with one in the comment.
            if (isset($strings[$stringIndex]) && $strings[$stringIndex][0] <= $offset && $strings[$stringIndex][2] > $offset) {
                $scan = $strings[$stringIndex][1];
                continue;
            }
            $start = $after + 1;
            // In the source a raw CR ends the comment too: a lone one is a line break the lone-CR pass has not converted
            // yet. In a decoded view a CR came from an escaped \r inside the comment, so only a line feed ends it there.
            $end = $start + strcspn($view, $depth === 0 ? "\r\n" : "\n", $start);
            $scan = $end >= $length ? $length : $end + 1;
            if ($end >= $length) continue;
            if ($end > $start && $view[$end - 1] === "\r") --$end;
            $from = $sourceStarts[$start] ?? $start;
            $to = $sourceEnds[$end - 1] ?? $end;
            $ranges[$from] = max($ranges[$from] ?? 0, $to);
            $handled[$from] = true;
        }
        foreach ($children as [$child, $starts, $ends]) {
            self::block_comment_ranges($child, $starts, $ends, $depth + 1, $ranges, $handled);
        }
    }

    private static function redact_extra(string $text): string
    {
        foreach (self::extra_patterns() as [$pattern, $replacement]) {
            if ($pattern === self::BLOCK_LINES_GREP_RAW) $text = self::strip_block_comments($text);
            $next = is_string($replacement) ? preg_replace($pattern, $replacement, $text) : preg_replace_callback($pattern, $replacement, $text);
            // A regex failure (backtrack or JIT limit) must not let the unredacted text through.
            if ($next === null) return self::REDACTED;
            $text = $next;
        }

        return $text;
    }

    /**
     * A tool call's input, redacted before it is JSON-encoded: once encoded,
     * escapes such as \n sit next to a secret and defeat the word-boundary
     * patterns, and a key-named secret may be an array or a number. A long
     * string goes through clean() so redaction cost stays bounded; the part
     * cut off would be trimmed from the encoded call anyway.
     */
    public static function redact_input(mixed $input, int $valueMaxChars = self::TEXT_MAX_CHARS): mixed
    {
        if (is_string($input)) {
            return self::redact_bounded($input, $valueMaxChars);
        }
        if (!is_array($input)) {
            return $input;
        }

        $secretPair = self::names_secret($input);
        $result = [];
        foreach ($input as $key => $value) {
            $secretKey = is_string($key) && (preg_match(self::SECRET_KEY_PATTERN, $key) === 1 || ($secretPair && preg_match('/^(?:parameter)?value$/i', $key) === 1));
            $outKey = is_string($key) ? self::redact_bounded($key, $valueMaxChars) : $key;
            if ($secretKey && !is_bool($value) && $value !== null && $value !== '' && $value !== []) {
                $result[$outKey] = self::REDACTED;
                continue;
            }
            $result[$outKey] = self::redact_input($value, $valueMaxChars);
        }

        return $result;
    }

    /**
     * An env-list entry such as {"name": "DB_PASSWORD", "value": "..."} names
     * a secret in one field and holds it in another.
     *
     * @param array<array-key, mixed> $input
     */
    private static function names_secret(array $input): bool
    {
        foreach ($input as $key => $value) {
            if (is_string($key) && is_string($value) && preg_match('/^(?:parameter)?(?:name|key)$/i', $key) === 1
                && preg_match('/(password|passwd|pass|pwd|secret|token|api[_.\s-]?key|[_.]key|credential|authorization)/i', $value) === 1) {
                return true;
            }
        }

        return false;
    }

    private static function redact_bounded(string $text, int $maxChars): string
    {
        return strlen($text) > $maxChars && mb_strlen($text, 'UTF-8') > $maxChars ? self::clean($text, $maxChars)['text'] : self::redact($text);
    }

    /**
     * @return array{text: string, full_chars: int, trimmed: bool}
     */
    public static function clean(string $text, int $maxChars): array
    {
        $maxChars = max(1, $maxChars);
        if (preg_match('//u', $text) !== 1) {
            return ['text' => self::redact($text), 'full_chars' => mb_strlen($text, 'UTF-8'), 'trimmed' => false];
        }

        $fullChars = mb_strlen($text, 'UTF-8');
        $window = $maxChars + self::REDACT_SLACK_CHARS;
        while (true) {
            $cut = $fullChars > $window;
            $redacted = self::redact($cut ? mb_substr($text, 0, $window, 'UTF-8') : $text);
            // A token cut by the window is too short for its pattern and stays;
            // that is harmless only while it sits well past the kept length.
            // Redaction that shrank the text (ANSI escapes, key blocks) pulls
            // the cut closer, so the window grows until it is far enough away.
            if (!$cut || mb_strlen($redacted, 'UTF-8') >= $maxChars + self::CUT_DISTANCE_CHARS) {
                break;
            }
            $window *= 2;
        }

        $trimmed = $cut || mb_strlen($redacted, 'UTF-8') > $maxChars;
        if ($trimmed) {
            $redacted = mb_substr($redacted, 0, $maxChars, 'UTF-8') . "\n…[trimmed: {$fullChars} chars]";
        }

        return ['text' => $redacted, 'full_chars' => $fullChars, 'trimmed' => $trimmed];
    }
}
