<?php

declare(strict_types=1);

namespace HostAgent\Services;

final class TextScrubber
{
    /** An agent's text made safe to show: no paths, secrets, tokens or addresses, bounded to $max characters. */
    public static function scrub(string $raw, int $max): string
    {
        $text = preg_replace('/\x1b\[[0-9;]*[A-Za-z]|[\x00-\x08\x0b-\x1f\x7f]/', ' ', $raw) ?? '';
        $text = preg_replace('#\b([a-z][a-z0-9+.-]*://)(?:[^\s/@:]{0,256}:[^\s"\'<>]{0,256}|[^\s/@]{1,256})@#i', '$1[redacted]@', $text) ?? '';
        $text = preg_replace('/(?<![A-Za-z0-9])(?:proxy-)?authorization["\']?\s*[:=]\s*["\']?(?:(?:basic|bearer|digest|token|negotiate)\s+)?[^\s"\',]+/i', '[redacted]', $text) ?? '';
        $text = preg_replace('/(?<![A-Za-z0-9])(?:[A-Za-z0-9]*_)?(?:token|secret|password|passwd|api[_-]?key|api\s+key(?=["\']?\s*[=:])|authorization|bearer)(?:_[A-Za-z0-9]+)*\b\\\\*["\']?\]?\s*(?:=>|[=:]|\bis\b)?\s*(?:\\\\*["\']?(?:basic|bearer|digest|token|negotiate)\s+)?(?:\\\\*"[^"]*"|\\\\*\'[^\']*\'|\S+)/i', '[redacted]', $text) ?? '';
        $text = preg_replace_callback('/(?<![A-Za-z0-9_])(?=[A-Za-z0-9_]*?(?:token|secret|password|passwd|api[_\s-]?key|authorization|bearer))([A-Za-z0-9_]++)\\\\*["\']?\]?\s*(?:=>|[=:])\s*(?:\\\\*["\']?(?:basic|bearer|digest|token|negotiate)\s+)?(\\\\*"[^"]*"|\\\\*\'[^\']*\'|\S+)/i', static fn (array $m): string => stripos($m[1], 'tokens') !== false && preg_match('/^[0-9][0-9,._]*$/', $m[2]) === 1 ? $m[0] : '[redacted]', $text) ?? '';
        $text = preg_replace('/\b(?:AKIA|ASIA)[0-9A-Z]{16}\b/', '[redacted]', $text) ?? '';
        $text = preg_replace('#~?(?:[A-Za-z]:)?(?:/[^\s/:"\'<>]+){2,}#', '[path]', $text) ?? '';
        $text = preg_replace('/[\w.+-]+@[\w-]+\.[\w.-]+/', '[email]', $text) ?? '';
        $text = preg_replace('/\b[A-Za-z0-9_\-]{24,}\b/', '[redacted]', $text) ?? '';
        $text = trim(preg_replace('/\s+/', ' ', $text) ?? '');

        return preg_match('//u', $text) === 1 ? mb_strimwidth($text, 0, $max, '…', 'UTF-8') : '';
    }
}
