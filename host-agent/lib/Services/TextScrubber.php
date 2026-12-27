<?php

declare(strict_types=1);

namespace HostAgent\Services;

final class TextScrubber
{
    /**
     * A quoted value, closed quotes first. A triple-quoted value comes before the empty one and runs across lines to the
     * first run of three or more of its quotes not started by a backslash escape, which it takes whole, or to the end of
     * the text. Quotes honour backslash escapes at depth 0 (`"ab\"c"`) and double quotes
     * also inside a JSON-escaped string (`\"ab\\\"c\"`); deeper escapes keep the plain first-quote close. A doubled quote
     * inside a plain value is part of it (`'it''s x'`) while the line holds another unescaped quote, else it closes
     * the value (`"abc""`); scrub() first splits a run of them that stands before a keyword key, its separator and a quote. An
     * empty value glued to a word is not empty, so it falls to the unclosed forms. A value that closes on a later line is redacted through its close (a quoted key can span lines), except where a later-line quote opens
     * the next value: a keyword key and its separator before that line's first quote (`password: "x`, `Bearer "x`,
     * `api key is: "x`; see LINE_KEY). The value then ends just before that key, which keeps its own match; value text
     * before the quote (`QUJD==" tail`) still closes it. That closing line is searched for a key only up to
     * KEY_LINE_MAX characters; a longer one is redacted with everything after it. A JSON-escaped value closing right
     * after `=`, `:`, `>` (one space allowed) or an auth scheme is redacted to the end of the closing line instead. One
     * that never closes is redacted to the end of its line, so it never keeps its later words; that comes before the
     * plain first-quote closers, which would otherwise end an unclosed value at an escaped quote. A JSON-escaped value
     * closing on a later line keeps the text after its close only when whitespace, `,` `;` `}` `]` `)` `"` `\` or the
     * end follows, since that `\"` may open the next line's value; otherwise it is redacted to the end of the closing
     * line, and through the next line when the closing line ends with a separator, which would otherwise strand that
     * key's value. Quote-free lines and runs of empty lines are taken whole, so each later line costs the PCRE
     * backtrack limit about one step.
     */
    private const QUOTED = '"""(?:[^"\\\\]++|\\\\[\s\S]|"(?!""))*+"*+'
        . '|""(?![A-Za-z0-9_])'
        . '|"(?!")(?:[^"\\\\\n]|\\\\[^\n]|"")*+"'
        . '|"(?!")(?:[^"\\\\\n]|\\\\[^\n]|\\\\(?=\n)|""(?=(?:[^"\\\\\n]|\\\\[^\n])*+"))*+(?:\n+(?:[^"\\\\\n]|\\\\[^\n]|\\\\(?=\n))*+(?=\n|\z))*+'
        . '(?:\n(?![ \t]*+' . self::LINE_KEY . '")(?=[^\n]{0,' . self::KEY_LINE_MAX . '}+(?:\n|\z))(?:[^"\\\\\nA-Za-z0-9_]++|\\\\[^\n]|""(?=(?:[^"\\\\\n]|\\\\[^\n])*+")|(?!' . self::LINE_KEY . '")[A-Za-z0-9_]++)*+)?+'
        . '(?:"|(?=' . self::LINE_KEY . '")|(?=\n[ \t]*+' . self::LINE_KEY . '")|\n[\s\S]*+)'
        . '|\\\\"(?:[^"\\\\\n]|\\\\[^"\\\\\n]|\\\\\\\\(?:[^"\\\\\n]|\\\\\\\\|\\\\"))*+\\\\"'
        . '|\\\\"(?:[^"\\\\]|\\\\[^"\\\\]|\\\\\\\\(?:[^"\\\\]|\\\\\\\\|\\\\"))*+\\\\"'
        . '(?:(?<![=:>]\\\\")(?<![=:>]\s\\\\")(?<!bearer\s\\\\"|basic\s\\\\"|digest\s\\\\"|token\s\\\\"|negotiate\s\\\\")(?=[\s,;}\])"\\\\]|$)|[^\n]*+(?:(?<=[=:])\s*+[^\n]*+)?)'
        . '|\'\'\'(?:[^\'\\\\]++|\\\\[\s\S]|\'(?!\'\'))*+\'*+'
        . '|\'\'(?![A-Za-z0-9_])'
        . '|\'(?!\')(?:[^\'\\\\\n]|\\\\[^\n]|\'\')*+\''
        . '|\'(?!\')(?:[^\'\\\\\n]|\\\\[^\n]|\\\\(?=\n)|\'\'(?=(?:[^\'\\\\\n]|\\\\[^\n])*+\'))*+(?:\n+(?:[^\'\\\\\n]|\\\\[^\n]|\\\\(?=\n))*+(?=\n|\z))*+'
        . '(?:\n(?![ \t]*+' . self::LINE_KEY . '\')(?=[^\n]{0,' . self::KEY_LINE_MAX . '}+(?:\n|\z))(?:[^\'\\\\\nA-Za-z0-9_]++|\\\\[^\n]|\'\'(?=(?:[^\'\\\\\n]|\\\\[^\n])*+\')|(?!' . self::LINE_KEY . '\')[A-Za-z0-9_]++)*+)?+'
        . '(?:\'|(?=' . self::LINE_KEY . '\')|(?=\n[ \t]*+' . self::LINE_KEY . '\')|\n[\s\S]*+)'
        . '|(?:"|\\\\"|\')[^\n]*+'
        . '|\\\\*"[^"]*"|\\\\*\'[^\']*\''
        . '|\\\\*["\'][^\n]*';
    /** The longest closing line of a multi-line quoted value searched for a later key; each word there costs several
     * PCRE steps, so a longer line would exhaust the backtrack limit and empty the output. */
    private const KEY_LINE_MAX = 50000;
    /** A keyword key and its separator, auth scheme or space, as it stands before a later-line quote that opens a value.
     * With a separator any word holding a keyword counts; with `is` or only a space the key must be a STRICT_KEY (or a
     * SPACED_API_KEY), as the key rules need to redact that value. */
    private const LINE_KEY = '(?<![A-Za-z0-9_])(?:(?=[A-Za-z0-9_]*?(?:token|secret|password|passwd|api[_-]?key|api\s+key|authorization|bearer))[A-Za-z0-9_]++(?:[ \t]++key)?+\\\\*["\']?\]?'
        . '[ \t]*+(?:=>|:=|:-|[=:])[ \t]*+(?:(?:basic|bearer|digest|token|negotiate)[ \t]++)?'
        . '|(?>' . self::STRICT_KEY . ')\\\\*["\']?\]?(?:[ \t]++is\b(?:[ \t]*+(?:=>|:=|:-|[=:]))?+[ \t]*+|[ \t]++)'
        . '|' . self::SPACED_API_KEY . '[ \t]*+)';
    /** A comma that starts another keyword key and its separator: any word holding a keyword before `=`, `:` or `=>`, a
     * STRICT_KEY before `is`, or a SPACED_API_KEY. The keyword gate and the possessive key keep each comma to a few
     * PCRE steps, since 60K or more commas in one value would otherwise exhaust the backtrack limit and empty the output. */
    private const COMMA_KEY = ',\\\\*["\']?(?:(?=[A-Za-z0-9_]*?(?:token|secret|password|passwd|api[_-]?key|api\s+key|authorization|bearer))[A-Za-z0-9_]++(?:\s++key)?+\\\\*["\']?\]?\s*(?:=>|[=:])'
        . '|(?>' . self::STRICT_KEY . ')\\\\*["\']?\]?\s++is\b|' . self::SPACED_API_KEY . ')';
    /** A spaced `api key` with an optional `prefix_` and one optional closing quote, then `is` and a separator: only the
     * shape the key rule's `api key` lookahead redacts, so COMMA_KEY and LINE_KEY never end the earlier value before a
     * key whose value then stays bare (`api key] is:`, `api key\" is:`); one shared shape keeps them aligned. */
    private const SPACED_API_KEY = '(?>(?:[A-Za-z0-9_]*?_)?api\s++key)["\']?\s++is\s*+(?:=>|:=|:-|[=:])';
    /** A key name in the strict grammar: an optional `prefix_`, the keyword and optional `_suffix` parts. Only such a name
     * ends a value or opens a later-line one with `is` or no separator, so prose words that contain a keyword do not. */
    private const STRICT_KEY = '(?:[A-Za-z0-9_]*?_)?(?:token|secret|password|passwd|api[_-]?key|authorization|bearer)(?:_[A-Za-z0-9]*)*+\b';
    /** An unquoted value. It ends at whitespace or at a COMMA_KEY, so `password=a,b,c` stays whole. A value run longer
     * than VALUE_RUN_MAX characters is redacted whole up to the next whitespace: its commas would exhaust the PCRE
     * backtrack limit and empty the output, and the length check rescans the run at each later key in it. */
    private const UNQUOTED = '(?=\S)(?!' . self::COMMA_KEY . ')(?:(?=\S{0,' . self::VALUE_RUN_MAX . '}+(?!\S))[^\s,]*+(?:,[^\s,=:]*+(?=,)|(?!' . self::COMMA_KEY . '),[^\s,]*+)*+|\S++)';
    private const VALUE_RUN_MAX = 2000;
    /** An agent's text made safe to show: no paths, secrets, tokens or addresses, bounded to $max characters. */
    public static function scrub(string $raw, int $max): string
    {
        $text = preg_replace('/\x1b\[[0-9;]*[A-Za-z]|[\x00-\x08\x0b-\x1f\x7f]/', ' ', $raw) ?? '';
        // A complete quoted value is tried before the scheme prefix, so "Bearer a b" and Bearer "a b" are both redacted whole.
        // A Digest parameter list holds commas and quotes, so it goes to the end of its line.
        $q = self::QUOTED;
        $u = self::UNQUOTED;
        // A run of quotes right before a keyword key, its separator and a quote is split first, so the plain quoted value
        // closes there instead of reading `"abc"" token="` as one value and leaving the token's value bare. An even run
        // gets a space before its last quote; an odd run stays whole, since it may close a triple-quoted value, and gets
        // the space after it, which also ends an unquoted value glued to the key (`a"""token "x"`).
        // A guard inside QUOTED would cost PCRE steps per doubled quote and exhaust the backtrack limit on 1 MB of `a""`.
        $text = preg_replace_callback('/(?<!")"{2,}+(?=[ \t]*+' . self::LINE_KEY . '")|(?<!\')\'{2,}+(?=[ \t]*+' . self::LINE_KEY . '\')/i', static fn (array $m): string => strlen($m[0]) % 2 === 0 ? substr($m[0], 0, -1) . ' ' . substr($m[0], -1) : $m[0] . ' ', $text) ?? '';
        $text = preg_replace('/(?<![A-Za-z0-9])(?:proxy-)?authorization\\\\*["\']?\s*(?::=|:-|[:=])\s*(?:' . $q . '|\\\\*["\']?digest[ \t][^\n]*+|(?:\\\\*["\']?(?:basic|bearer|digest|token|negotiate)\s+)?(?:' . $q . '|\\\\*["\']?[^\s"\',]+))/i', '[redacted]', $text) ?? '';
        // One start per word run and an atomic key: a long run of key-name characters (`token_token_...`) is scanned
        // once instead of backtracking per `_` group, which overflowed the PCRE stack and emptied the output. With no
        // separator the value may not itself be a keyword `key: value`, so that key keeps its own match.
        $text = preg_replace('/(?<![A-Za-z0-9_])(?>(?:[A-Za-z0-9_]*?_)?(?:token|secret|password|passwd|api[_-]?key|api\s+key(?=["\']?\s*(?:[=:]|is\s*[=:]))|authorization|bearer)(?:_[A-Za-z0-9]*)*+\b)\\\\*["\']?\]?(?:\s*(?:=>|:=|:-|[=:]|\bis\b(?:\s*(?:=>|:=|:-|[=:]))?)\s*|\s*+(?!(?:(?:[A-Za-z0-9_.-]*?[_.-])?api\s+key|(?=[A-Za-z0-9_]*?(?:token|secret|password|passwd|api[_-]?key|authorization|bearer))[A-Za-z0-9_]*+)["\']?\s*(?:=>|[=:])\s*+\S))(?!\\\\*["\']?\]?' . self::COMMA_KEY . ')(?:' . $q . '|(?:\\\\*["\']?(?:basic|bearer|digest|token|negotiate)\s+)?(?:' . $q . '|' . $u . '))/i', '[redacted]', $text) ?? '';
        $text = preg_replace_callback('/(?<![A-Za-z0-9_])(?=[A-Za-z0-9_]*?(?:token|secret|password|passwd|api[_\s-]?key|authorization|bearer))([A-Za-z0-9_]++)\\\\*["\']?\]?\s*(?:=>|:=|:-|[=:])\s*(' . $q . '|(?:\\\\*["\']?(?:basic|bearer|digest|token|negotiate)\s+)?(?:' . $q . '|' . $u . '))/i', static fn (array $m): string => stripos($m[1], 'tokens') !== false && preg_match('/^[0-9][0-9,._]*$/', $m[2]) === 1 ? $m[0] : '[redacted]', $text) ?? '';
        // A `user:pass` argument of -u / --user loses the user name too; one without a colon and password (`-u bob`,
        // `ps -u root`) is a different flag and stays. It runs after the key rules, so a keyword password (`-u bob:secret x`)
        // keeps its own value match and an earlier quoted value keeps its close; their marker then counts as the password.
        $text = preg_replace('/(?<!\S)(--user|-u)(=|[ \t]++)(?:\'[^\'\n:]*+:[^\'\n]++\'|"[^"\n:]*+:[^"\n]++"|["\']?[^\s:\'"]*+:(?:[^\s"\']++|"[^"\n]*+"?|\'[^\'\n]*+\'?)++)/', '$1$2[redacted]', $text) ?? '';
        // URL userinfo runs after the key rules, so a key value later in the same run (`?password=p@ss`, compact JSON) is
        // already gone before the last-@ match. A key rule that fired inside the userinfo (`bob:pw-token@db`) leaves a
        // [redacted] marker instead of the @, so the marker also ends the userinfo. A capped scheme and possessive runs
        // keep it linear with no userinfo cap.
        $text = preg_replace_callback('#([a-z][a-z0-9+.-]{0,31}+://)([^\s:]*+:\S*+)#i', static fn (array $m): string => self::cut_userinfo($m[1], $m[2]), $text) ?? '';
        $text = preg_replace_callback('#([a-z][a-z0-9+.-]{0,31}+://)[^\s/]*(@|\[redacted\])#i', static fn (array $m): string => $m[1] . '[redacted]' . ($m[2] === '@' ? '@' : ''), $text) ?? '';
        $text = preg_replace('/\b(?:AKIA|ASIA)[0-9A-Z]{16}\b/', '[redacted]', $text) ?? '';
        $text = preg_replace('#~?(?:[A-Za-z]:)?/[^\s/:"\'<>]++(?:/[^\s/:"\'<>]++)++#', '[path]', $text) ?? '';
        $text = preg_replace('/[\w.+-]+@[\w-]+\.[\w.-]+/', '[email]', $text) ?? '';
        $text = preg_replace('/\b[A-Za-z0-9_\-]{24,}\b/', '[redacted]', $text) ?? '';
        $text = trim(preg_replace('/\s+/', ' ', $text) ?? '');

        return preg_match('//u', $text) === 1 ? mb_strimwidth($text, 0, $max, '…', 'UTF-8') : '';
    }

    /** Redacts URL userinfo up to the last @ or [redacted] marker in the run; a run with neither is kept. */
    private static function cut_userinfo(string $scheme, string $run): string
    {
        $at = strrpos($run, '@');
        $marker = strrpos($run, '[redacted]');
        $markerEnd = $marker === false ? false : $marker + strlen('[redacted]');

        if ($at === false && $markerEnd === false) {
            return $scheme . $run;
        }

        if ($markerEnd !== false && ($at === false || $markerEnd > $at)) {
            return $scheme . '[redacted]' . substr($run, $markerEnd);
        }

        return $scheme . '[redacted]' . substr($run, (int) $at);
    }
}
