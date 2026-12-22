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

    /**
     * Secret shapes common in transcripts (config files, .env files, shell
     * commands a tool ran) that TranscriptRedactor's patterns miss, mostly
     * because its leading \b treats "_" as a word character so DB_PASSWORD
     * or aws_secret_access_key never match its keyword rule.
     */
    private const EXTRA_PATTERNS = [
        // A match may start only where a word run starts: allowing a start after every "_" made this quadratic on long underscore runs.
        ['/(?<![A-Za-z0-9_])([A-Za-z0-9_]*(?:password|passwd|pass|pwd|secret|token|api[_-]?key|access[_-]?key|(?:secret|private|signing|encryption|master|app)[_-]?key|credentials?)["\']?\s*(?:=>|[=:]|,)\s*(?![A-Za-z0-9_-]+:(?:\s|\z)))("[^"]*"|\'[^\']*\'|[^\s,;()]+)/i', '$1' . self::REDACTED],
        // Kubernetes, Helm and CI env lists name the variable, then give its value on the next line or after a comma.
        ['/(\bname:\s*["\']?[A-Za-z0-9_]*(?:PASSWORD|PASSWD|PASS|PWD|SECRET|TOKEN|API_?KEY|_KEY|CREDENTIALS?)["\']?(?:[ \t]*\r?\n\s*|\s*,\s*)value:\s*)("[^"]*"|\'[^\']*\'|\S+)/i', '$1' . self::REDACTED],
        ['/(\bmysql(?:dump|admin)?\b[^\n]{0,300}?\s-p)(\'[^\']*\'|"[^"]*"|[^\s\'"]+)/', '$1' . self::REDACTED],
        ['/(\b(?:sshpass|redis-cli)\b[^\n]{0,300}?\s-[pa][ \t]*)(\'[^\']*\'|"[^"]*"|[^\s\'"]+)/', '$1' . self::REDACTED],
        ['/(\bdocker\s+login\b[^\n]{0,300}?\s(?:-p|--password)[=\s]+)(\'[^\']*\'|"[^"]*"|[^\s\'"]+)/', '$1' . self::REDACTED],
        ['/((?:\s-u|--user)[=\s]+[^\s:]+:)(\S+)/', '$1' . self::REDACTED],
        // Fixed-prefix tokens, TranscriptRedactor's own and new ones, also right after a literal \n, \r or \t escape:
        // in JSON-shaped tool output the escape's letter is a word character, so a plain \b never matches there.
        ['/(?:(?<=\\\\[nrt])|\b)(?:sk-ant-[A-Za-z0-9_-]+|sk-[A-Za-z0-9_-]{20,}|gh[pousr]_[A-Za-z0-9]{8,}|github_pat_[A-Za-z0-9_]{8,}|AKIA[0-9A-Z]{16}|xox[abprs]-[A-Za-z0-9-]+|[rs]k_(?:live|test)_[A-Za-z0-9]{8,}|AIza[0-9A-Za-z_-]{30,}|glpat-[A-Za-z0-9_-]{16,}|npm_[A-Za-z0-9]{30,})/', self::REDACTED],
        ['/\b((?:Set-)?Cookie\s*:\s*)[^\r\n]+/i', '$1' . self::REDACTED],
    ];

    /** Tool-input keys whose value is a secret whatever its type. */
    private const SECRET_KEY_PATTERN = '/(pass|pwd|secret|token|api[_-]?key|access[_-]?key|authorization|(?<![a-z])auth(?![a-z])|credential|cookie|_key$)/i';

    /**
     * The extra patterns run before TranscriptRedactor as well as after it:
     * its keyword rule takes the "=" of "'password' => 'x'" as the separator
     * and redacts only ">", which would hide the real value from them; the
     * second pass catches shapes revealed once ANSI escapes are stripped.
     */
    public static function redact(string $text): string
    {
        $text = self::redact_extra($text);
        return self::redact_extra(TranscriptRedactor::redact($text));
    }

    private static function redact_extra(string $text): string
    {
        foreach (self::EXTRA_PATTERNS as [$pattern, $replacement]) {
            $next = preg_replace($pattern, $replacement, $text);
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

        $result = [];
        foreach ($input as $key => $value) {
            $secretKey = is_string($key) && preg_match(self::SECRET_KEY_PATTERN, $key) === 1;
            $outKey = is_string($key) ? self::redact_bounded($key, $valueMaxChars) : $key;
            if ($secretKey && !is_bool($value) && $value !== null && $value !== '' && $value !== []) {
                $result[$outKey] = self::REDACTED;
                continue;
            }
            $result[$outKey] = self::redact_input($value, $valueMaxChars);
        }

        return $result;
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
