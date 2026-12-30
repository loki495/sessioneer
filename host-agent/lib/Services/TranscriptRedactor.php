<?php

declare(strict_types=1);

namespace HostAgent\Services;

final class TranscriptRedactor
{
    private const REDACTED = '[redacted]';

    public static function redact(string $text): string
    {
        if (preg_match('//u', $text) !== 1) return '[unreadable]';
        $replacements = [
            ['/\x1B(?:\[[0-?]*[ -\/]*[@-~]|\][^\x07\x1B]*(?:\x07|\x1B\\\\)|[@-Z\\\\-_])/', ''],
            ['#-----BEGIN [A-Z0-9 ]*PRIVATE KEY-----.*?(?:-----END [A-Z0-9 ]*PRIVATE KEY-----|\z)#s', self::REDACTED],
            ['/\bAuthorization\s*[:=]\s*[^\r\n]+/i', 'Authorization: ' . self::REDACTED],
            ['/\bBearer\s+\S+/i', self::REDACTED],
            ['/\b(token|secret|password|passwd|api[_-]?key|authorization|client[_-]?secret|access[_-]?key)\b(["\']?\s*[=:]\s*)("[^"]*"|\'[^\']*\'|[^\s,;]+)/i', '$1$2' . self::REDACTED],
            ['#\b([a-z][a-z0-9+.-]*://)[^\s/?\#]+@#i', '$1' . self::REDACTED . '@'],
            ['/\b([A-Za-z_][A-Za-z0-9_]*(?:PASSWORD|PASSWD|PWD|SECRET|TOKEN|API_?KEY|_KEY))=(\"[^\"]*\"|\'[^\']*\'|[^\s]+)/i', '$1=' . self::REDACTED],
            ['/(--(?:password|passwd|token|secret|api[_-]?key|client[_-]?secret|access[_-]?key))([=\s]+)("[^"]*"|\'[^\']*\'|[^\s]+)/i', '$1$2' . self::REDACTED],
            ['/\bsk-ant-[A-Za-z0-9_-]+/', self::REDACTED],
            ['/\bsk-[A-Za-z0-9_-]{20,}/', self::REDACTED],
            ['/\bgh[pousr]_[A-Za-z0-9]{8,}\b/', self::REDACTED],
            ['/\bgithub_pat_[A-Za-z0-9_]{8,}\b/', self::REDACTED],
            ['/\bAKIA[0-9A-Z]{16}\b/', self::REDACTED],
            ['/\bxox[bap]-[A-Za-z0-9-]+/', self::REDACTED],
            ['/\b[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}\b/', self::REDACTED],
        ];
        foreach ($replacements as [$pattern, $replacement]) {
            $next = preg_replace($pattern, $replacement, $text);
            // A regex failure (backtrack or JIT limit on a large value) must not let the unredacted text through.
            if ($next === null) return self::REDACTED;
            $text = $next;
        }
        return $text;
    }

    /**
     * @param array<array-key, mixed> $entries
     * @return array<array-key, mixed>
     */
    public static function redact_entries(array $entries): array
    {
        $result = [];
        foreach ($entries as $key => $value) {
            if (is_string($key) && is_string($value) && $value !== '' && preg_match('/(password|passwd|pwd|secret|token|api[_-]?key|access[_-]?key|authorization|_key$)/i', $key) === 1) {
                $result[$key] = self::REDACTED;
                continue;
            }
            $result[$key] = is_array($value) ? self::redact_entries($value) : (is_string($value) ? self::redact($value) : $value);
        }
        return $result;
    }
}
