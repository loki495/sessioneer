<?php

declare(strict_types=1);

namespace HostAgent\Services;

/** The closing status lines agents end a reply with; one list for the state record, parent notices and the Inbox. */
final class StatusLine
{
    public const WAITING_RUN = 'Waiting on Andres to run:';
    public const WAITING_REVIEW = 'Waiting on Andres to review:';
    public const WAITING_DECIDE = 'Waiting on Andres to decide:';
    /** Legacy phrase, read as decide; removed at plan step 3141. */
    public const WAITING_ANDRES = 'Waiting on Andres:';
    /** Phrase to kind, in priority order. */
    private const KIND_PHRASES = [
        'run' => self::WAITING_RUN,
        'review' => self::WAITING_REVIEW,
        'decide' => self::WAITING_DECIDE,
    ];
    public const WAITING_OTHER = 'Waiting on other work:';
    /** Whole lines. */
    public const READY_EXACT = ['All planned work is done.', 'Safe to archive this session.'];
    /** The lines "## Status" may hold above its phrase. */
    private const INVENTORY = '/^(?:Now:|This session:|Plan \d+:)/';
    private const OWNED = '/\S.*\(owner: [^()\s](?:[^()]|\([^()]*\))*\)\.?$/';
    /** Line starts. */
    public const READY_PREFIXES = ['Continue in this session:', 'Continue in a different session:'];

    /** A pattern that finds any status line inside a line of text. */
    public static function pattern(): string
    {
        $parts = array_merge(self::READY_EXACT, self::READY_PREFIXES, [...self::KIND_PHRASES, self::WAITING_ANDRES, self::WAITING_OTHER]);

        return '/^(?:' . implode('|', array_map(static fn (string $s): string => preg_quote($s, '/'), $parts)) . ')/';
    }

    /** The closing status of a final reply: the "## Status" body of the section format, else the old last-three-lines rule. */
    public static function extract(string $text): string
    {
        $sections = self::sections($text);

        if (isset($sections['Status'])) {
            $body = self::status_body($sections['Status']);
            $phrase = array_pop($body) ?? '';
            $extra = array_filter($body, static fn (string $l): bool => preg_match(self::INVENTORY, $l) !== 1);

            return $extra === [] && self::is_exact_phrase($phrase) ? $phrase : '';
        }

        $lines = self::lines($text);
        $at = self::phrase_index($lines);

        return $at === null ? '' : $lines[$at];
    }

    /**
     * The lines above the phrase: what the session leaves behind, the plans it belongs to, and the current activity.
     *
     * @return array{session: ?string, plans: list<string>, now: ?string} null where the reply has no such line
     */
    public static function inventory(string $text): array
    {
        $out = ['session' => null, 'plans' => [], 'now' => null];
        $sections = self::sections($text);
        $lines = isset($sections['Status']) ? self::status_body($sections['Status']) : self::trailing_inventory(self::lines($text));

        foreach ($lines as $line) {
            if (preg_match('/^This session:\s*(\S.*)$/', $line, $m) === 1) {
                $out['session'] = $m[1];
            } elseif (preg_match('/^Plan \d+:\s*\S/', $line) === 1) {
                $out['plans'][] = $line;
            } elseif (preg_match('/^Now:\s*(\S.*)$/', $line, $m) === 1) {
                $out['now'] = $m[1];
            }
        }

        return $out;
    }

    /** True when a "This session:" value leaves nothing without an owner. */
    public static function leftovers_owned(string $value): bool
    {
        if (rtrim($value, '.') === 'nothing left') {
            return true;
        }

        foreach (explode(';', $value) as $item) {
            if (preg_match(self::OWNED, trim($item)) !== 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<string> $lines
     * @return list<string> without the bookkeeping lines that may follow the phrase
     */
    private static function status_body(array $lines): array
    {
        return array_values(array_filter($lines, static fn (string $l): bool => preg_match('/^\[(?:complete|work) /', $l) !== 1));
    }

    /**
     * A reply with no sections ("Format: plain") carries the same lines directly above its closing phrase.
     *
     * @param list<string> $lines
     * @return list<string>
     */
    private static function trailing_inventory(array $lines): array
    {
        $at = self::phrase_index($lines);

        if ($at === null) {
            return [];
        }

        $lines = self::status_body(array_slice($lines, 0, $at));
        $out = [];

        while ($lines !== [] && preg_match(self::INVENTORY, $lines[count($lines) - 1]) === 1) {
            array_unshift($out, array_pop($lines));
        }

        return $out;
    }

    /**
     * Where a reply with no sections has its closing phrase: the last match in its last three lines.
     *
     * @param list<string> $lines
     */
    private static function phrase_index(array $lines): ?int
    {
        for ($i = count($lines) - 1; $i >= max(0, count($lines) - 3); $i--) {
            if (preg_match(self::pattern(), $lines[$i]) === 1) {
                return $i;
            }
        }

        return null;
    }

    /** @return list<string> the lines of the "## Waiting on" section */
    public static function waiting_items(string $text): array
    {
        return self::sections($text)['Waiting on'] ?? [];
    }

    /** @return list<string> trimmed non-empty lines */
    public static function lines(string $text): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\r?\n/', $text) ?: []), static fn (string $l): bool => $l !== ''));
    }

    /** @return array<string, list<string>> unfenced non-empty lines under each "## " heading; the last duplicate wins */
    private static function sections(string $text): array
    {
        $sections = [];
        $current = null;
        $fenced = false;

        foreach (self::lines($text) as $line) {
            if (str_starts_with($line, '```')) {
                $fenced = !$fenced;
            } elseif ($fenced) {
                continue;
            } elseif (preg_match('/^## (.+)$/', $line, $m) === 1) {
                $current = trim($m[1]);
                $sections[$current] = [];
            } elseif ($current !== null) {
                $sections[$current][] = $line;
            }
        }

        return $sections;
    }

    private static function is_exact_phrase(string $line): bool
    {
        if (in_array($line, self::READY_EXACT, true)) {
            return true;
        }

        foreach ([...self::READY_PREFIXES, ...self::KIND_PHRASES, self::WAITING_ANDRES, self::WAITING_OTHER] as $prefix) {
            if (str_starts_with($line, $prefix) && trim(substr($line, strlen($prefix))) !== '') {
                return true;
            }
        }

        return false;
    }

    public static function is_waiting_on_andres(string $state): bool
    {
        return self::wait_kind($state) !== null;
    }

    /** @return 'run'|'review'|'decide'|null the kind a Waiting on Andres status asks for */
    public static function wait_kind(string $state): ?string
    {
        foreach (self::KIND_PHRASES as $kind => $phrase) {
            if (self::has_text_after($state, $phrase)) {
                return $kind;
            }
        }

        return self::has_text_after($state, self::WAITING_ANDRES) ? 'decide' : null;
    }

    /** The text after a "Waiting on Andres ...:" phrase, trimmed; '' when the status is not such a wait. */
    public static function wait_text(string $state): string
    {
        foreach ([...self::KIND_PHRASES, self::WAITING_ANDRES] as $phrase) {
            if (self::has_text_after($state, $phrase)) {
                return trim(substr($state, strlen($phrase)));
            }
        }

        return '';
    }

    /**
     * @param list<string> $lines raw "## Waiting on" lines; an untagged one is a decide wait
     * @return list<array{kind: string, text: string}>
     */
    public static function waiting_kinds(array $lines): array
    {
        $out = [];

        foreach ($lines as $line) {
            $line = trim($line);

            if (preg_match('/^(run|review|decide):\s*(.*)$/i', $line, $m) === 1) {
                $out[] = ['kind' => strtolower($m[1]), 'text' => trim($m[2])];
            } elseif ($line !== '') {
                $out[] = ['kind' => 'decide', 'text' => $line];
            }
        }

        return $out;
    }

    private static function has_text_after(string $state, string $phrase): bool
    {
        return str_starts_with($state, $phrase) && trim(substr($state, strlen($phrase))) !== '';
    }

    public static function is_waiting_on_other(string $state): bool
    {
        return str_starts_with($state, self::WAITING_OTHER);
    }

    public static function is_ready(string $state): bool
    {
        if (in_array($state, self::READY_EXACT, true)) {
            return true;
        }

        foreach (self::READY_PREFIXES as $prefix) {
            if (str_starts_with($state, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
