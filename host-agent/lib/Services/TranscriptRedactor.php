<?php

declare(strict_types=1);

namespace HostAgent\Services;

final class TranscriptRedactor
{
    private const REDACTED = '[redacted]';

    public static function redact(string $text): string
    {
        if (preg_match('//u', $text) !== 1) return '[unreadable]';
        $text = preg_replace('/\x1B(?:\[[0-?]*[ -\/]*[@-~]|\][^\x07\x1B]*(?:\x07|\x1B\\\\)|[@-Z\\\\-_])/', '', $text) ?? $text;
        $text = preg_replace('#-----BEGIN [A-Z0-9 ]*PRIVATE KEY-----.*?(?:-----END [A-Z0-9 ]*PRIVATE KEY-----|\z)#s', self::REDACTED, $text) ?? $text;
        $text = preg_replace('/\bAuthorization\s*[:=]\s*[^\r\n]+/i', 'Authorization: ' . self::REDACTED, $text) ?? $text;
        $text = preg_replace('/\bBearer\s+\S+/i', self::REDACTED, $text) ?? $text;
        $text = preg_replace('/\b(token|secret|password|passwd|api[_-]?key|authorization|client[_-]?secret|access[_-]?key)\b(["\']?\s*[=:]\s*)("[^"]*"|\'[^\']*\'|[^\s,;]+)/i', '$1$2' . self::REDACTED, $text) ?? $text;
        $text = preg_replace('/\b([A-Za-z_][A-Za-z0-9_]*_(?:PASSWORD|SECRET|TOKEN|KEY))=("[^"]*"|\'[^\']*\'|[^\s]+)/i', '$1=' . self::REDACTED, $text) ?? $text;
        $text = preg_replace('/(--(?:password|passwd|token|secret|api[_-]?key|client[_-]?secret|access[_-]?key))([=\s]+)("[^"]*"|\'[^\']*\'|[^\s]+)/i', '$1$2' . self::REDACTED, $text) ?? $text;
        $text = preg_replace('/\bsk-ant-[A-Za-z0-9_-]+/', self::REDACTED, $text) ?? $text;
        $text = preg_replace('/\bsk-[A-Za-z0-9_-]{20,}/', self::REDACTED, $text) ?? $text;
        $text = preg_replace('/\bgh[pousr]_[A-Za-z0-9]{8,}\b/', self::REDACTED, $text) ?? $text;
        $text = preg_replace('/\bgithub_pat_[A-Za-z0-9_]{8,}\b/', self::REDACTED, $text) ?? $text;
        $text = preg_replace('/\bAKIA[0-9A-Z]{16}\b/', self::REDACTED, $text) ?? $text;
        $text = preg_replace('/\bxox[bap]-[A-Za-z0-9-]+/', self::REDACTED, $text) ?? $text;
        $text = preg_replace('/\b[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}\b/', self::REDACTED, $text) ?? $text;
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
            if (is_string($key) && is_scalar($value) && $value !== '' && preg_match('/(password|passwd|secret|token|api[_-]?key|access[_-]?key|authorization|_key$)/i', $key) === 1) {
                $result[$key] = self::REDACTED;
                continue;
            }
            $result[$key] = is_array($value) ? self::redact_entries($value) : (is_string($value) ? self::redact($value) : $value);
        }
        return $result;
    }
}
