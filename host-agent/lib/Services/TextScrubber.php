<?php

declare(strict_types=1);

namespace HostAgent\Services;

final class TextScrubber
{
    /**
     * A quoted value, closed quotes first. Quotes honour backslash escapes at depth 0 (`"ab\"c"`) and double quotes
     * also inside a JSON-escaped string (`\"ab\\\"c\"`); deeper escapes keep the plain first-quote close. A value that
     * closes on a later line is redacted through its close (a quoted key can span lines); one that never closes is
     * redacted to the end of its line, so it never keeps its later words; that comes before the plain first-quote closers,
     * which would otherwise end an unclosed value at an escaped quote. A JSON-escaped value closing on a later line keeps
     * the text after its close only when whitespace, `,` `;` `}` `]` `)` `"` `\` or the end follows, since that `\"` may
     * open the next line's value; otherwise it is redacted to the end of the closing line.
     */
    private const QUOTED = '"(?:[^"\\\\]|\\\\[\s\S])*+"'
        . '|\\\\"(?:[^"\\\\\n]|\\\\[^"\\\\\n]|\\\\\\\\(?:[^"\\\\\n]|\\\\\\\\|\\\\"))*+\\\\"|\\\\"(?:[^"\\\\]|\\\\[^"\\\\]|\\\\\\\\(?:[^"\\\\]|\\\\\\\\|\\\\"))*+\\\\"(?:(?=[\s,;}\])"\\\\]|$)|[^\n]*+)'
        . '|\'(?:[^\'\\\\]|\\\\[\s\S])*+\''
        . '|(?:"|\\\\"|\')[^\n]*+'
        . '|\\\\*"[^"]*"|\\\\*\'[^\']*\''
        . '|\\\\*["\'][^\n]*';
    /** An agent's text made safe to show: no paths, secrets, tokens or addresses, bounded to $max characters. */
    public static function scrub(string $raw, int $max): string
    {
        $text = preg_replace('/\x1b\[[0-9;]*[A-Za-z]|[\x00-\x08\x0b-\x1f\x7f]/', ' ', $raw) ?? '';
        // A complete quoted value is tried before the scheme prefix, so "Bearer a b" and Bearer "a b" are both redacted whole.
        $q = self::QUOTED;
        $text = preg_replace('/(?<![A-Za-z0-9])(?:proxy-)?authorization\\\\*["\']?\s*[:=]\s*(?:' . $q . '|(?:\\\\*["\']?(?:basic|bearer|digest|token|negotiate)\s+)?(?:' . $q . '|\\\\*["\']?[^\s"\',]+))/i', '[redacted]', $text) ?? '';
        // One start per word run and an atomic key: a long run of key-name characters (`token_token_...`) is scanned
        // once instead of backtracking per `_` group, which overflowed the PCRE stack and emptied the output. With no
        // separator the value may not itself be a keyword `key: value`, so that key keeps its own match.
        $text = preg_replace('/(?<![A-Za-z0-9_])(?>(?:[A-Za-z0-9_]*?_)?(?:token|secret|password|passwd|api[_-]?key|api\s+key(?=["\']?\s*[=:])|authorization|bearer)(?:_[A-Za-z0-9]*)*+\b)\\\\*["\']?\]?(?:\s*(?:=>|[=:]|\bis\b)\s*|\s*+(?!(?:(?:[A-Za-z0-9_.-]*?[_.-])?api\s+key|(?=[A-Za-z0-9_]*?(?:token|secret|password|passwd|api[_-]?key|authorization|bearer))[A-Za-z0-9_]*+)["\']?\s*(?:=>|[=:])\s*+\S))(?:' . $q . '|(?:\\\\*["\']?(?:basic|bearer|digest|token|negotiate)\s+)?(?:' . $q . '|\S+))/i', '[redacted]', $text) ?? '';
        $text = preg_replace_callback('/(?<![A-Za-z0-9_])(?=[A-Za-z0-9_]*?(?:token|secret|password|passwd|api[_\s-]?key|authorization|bearer))([A-Za-z0-9_]++)\\\\*["\']?\]?\s*(?:=>|[=:])\s*(' . $q . '|(?:\\\\*["\']?(?:basic|bearer|digest|token|negotiate)\s+)?(?:' . $q . '|\S+))/i', static fn (array $m): string => stripos($m[1], 'tokens') !== false && preg_match('/^[0-9][0-9,._]*$/', $m[2]) === 1 ? $m[0] : '[redacted]', $text) ?? '';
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
