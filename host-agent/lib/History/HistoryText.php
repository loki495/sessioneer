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
(?!\\*["']?\[redacted\]\\*["']?(?:[\s,;)}\]\\]|\z))
RE;

    /** A YAML key on the next line is not the value of an empty one. */
    private const NOT_YAML_KEY = <<<'RE'
(?![A-Za-z0-9_-]+:(?:\s|\z))
RE;

    private const KEYWORD = <<<'RE'
(?:password|passwd|pass|pwd|secret|token|api[_-]?key|access[_-]?key|(?:secret|private|signing|encryption|master|app)[_-]?key|credentials?)
RE;

    /** What makes a variable or field name secret-like, anywhere in the name. */
    private const NAME_KEYWORD = <<<'RE'
(?:password|passwd|pass|pwd|secret|token|api[_ -]?key|_key|credentials?|authorization)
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
     * @return list<array{string, string}>
     */
    private static function extra_patterns(): array
    {
        static $patterns = null;
        if ($patterns !== null) return $patterns;

        $quoted = self::QUOTED_VALUE . '(?:' . self::VALUE_END . '|\S{1,1000}+)';
        $value = '(' . $quoted . '|\S+)';
        $keyword = '(?<![A-Za-z0-9_])[A-Za-z0-9_]*' . self::KEYWORD . self::QUOTE . '\s*';
        $patterns = [
            // Key blocks go first: a keyword rule that took only the BEGIN line would hide the block from TranscriptRedactor's own PEM rule.
            ['/-----BEGIN [A-Z0-9 ]*PRIVATE KEY(?: BLOCK)?-----[\s\S]*?(?:-----END [A-Z0-9 ]*PRIVATE KEY(?: BLOCK)?-----|\z)/', self::REDACTED],
            // Env lists (Kubernetes, ECS, CloudFormation, CI) name the variable in one field and give its value in
            // another. These run before the keyword rule, whose "," separator would otherwise take the "value" key.
            // The name is atomic because a spaced name has many possible ends, each retrying the gap scan.
            ['/((?>' . self::NAME_FIELD . ')' . self::PAIR_GAP . self::VALUE_FIELD . self::NOT_MARKER . ')' . $value . '/i', '$1' . self::REDACTED],
            // A field of any other name counts only when the value field follows it directly.
            ['/(' . self::LABEL_FIELD . '(?:\s|\\\\+[nrt])*+,(?:\s|\\\\+[nrt])*+' . self::VALUE_FIELD . self::NOT_MARKER . ')' . $value . '/i', '$1' . self::REDACTED],
            // The value is possessive and bounded: a failed lookahead retried at every shorter length, or a scan to the end of a
            // long unbroken run from every "value=", made this quadratic on minified JSON and query strings.
            ['/(' . self::VALUE_FIELD . self::NOT_MARKER . ')(' . $quoted . '|[^\s,{}\[\]]{1,1000}+|\S{1,1000}+)(?=' . self::PAIR_GAP . self::NAME_FIELD . ')/i', '$1' . self::REDACTED],
            // After => or a function argument's "," the value is code and ends at , ; ( or ). A "," followed by a
            // quoted key and a colon is the next JSON or YAML field, not a separator.
            // A match may start only where a word run starts: allowing a start after every "_" made this quadratic on long underscore runs.
            ['/(' . $keyword . '(?:=>|,(?!\s*\\\\*["\'][^"\'\n]{0,200}?\\\\*["\']\s*:))\s*' . self::NOT_MARKER . self::NOT_YAML_KEY . ')(' . $quoted . '|[^\s,;()]+)/i', '$1' . self::REDACTED],
            // After = or : an unquoted value runs to the next whitespace, so ; ( ) inside a password do not end it.
            ['/(' . $keyword . '(?:=(?!>)|:)\s*' . self::NOT_MARKER . self::NOT_YAML_KEY . ')' . $value . '/i', '$1' . self::REDACTED],
            ['/(\bmysql(?:dump|admin)?\b[^\n]{0,300}?\s-p)(\'[^\']*\'|"[^"]*"|[^\s\'"]+)/', '$1' . self::REDACTED],
            ['/(\b(?:sshpass|redis-cli)\b[^\n]{0,300}?\s-[pa][ \t]*)(\'[^\']*\'|"[^"]*"|[^\s\'"]+)/', '$1' . self::REDACTED],
            ['/(\bdocker\s+login\b[^\n]{0,300}?\s(?:-p|--password)[=\s]+)(\'[^\']*\'|"[^"]*"|[^\s\'"]+)/', '$1' . self::REDACTED],
            ['/((?:\s-u|--user)[=\s]+[^\s:]+:)(\S+)/', '$1' . self::REDACTED],
            // Fixed-prefix tokens, TranscriptRedactor's own and new ones, also right after a literal \n, \r or \t escape:
            // in JSON-shaped tool output the escape's letter is a word character, so a plain \b never matches there.
            ['/(?:(?<=\\\\[nrt])|\b)(?:sk-ant-[A-Za-z0-9_-]+|sk-[A-Za-z0-9_-]{20,}|gh[pousr]_[A-Za-z0-9]{8,}|github_pat_[A-Za-z0-9_]{8,}|AKIA[0-9A-Z]{16}|xox[abprs]-[A-Za-z0-9-]+|[rs]k_(?:live|test)_[A-Za-z0-9]{8,}|AIza[0-9A-Za-z_-]{30,}|glpat-[A-Za-z0-9_-]{16,}|npm_[A-Za-z0-9]{30,})/', self::REDACTED],
            ['/\b((?:Set-)?Cookie\s*:\s*)[^\r\n]+/i', '$1' . self::REDACTED],
        ];

        return $patterns;
    }

    /** Tool-input keys whose value is a secret whatever its type. */
    private const SECRET_KEY_PATTERN = '/(pass|pwd|secret|token|api[_-]?key|access[_-]?key|authorization|(?<![a-z])auth(?![a-z])|credential|cookie|_key$)/i';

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
        $text = self::redact_extra($text);
        return self::redact_extra(TranscriptRedactor::redact(TranscriptRedactor::redact($text)));
    }

    private static function redact_extra(string $text): string
    {
        foreach (self::extra_patterns() as [$pattern, $replacement]) {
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
                && preg_match('/(password|passwd|pass|pwd|secret|token|api[_\s-]?key|_key|credential|authorization)/i', $value) === 1) {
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
