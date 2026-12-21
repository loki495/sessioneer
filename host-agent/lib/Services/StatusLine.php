<?php

declare(strict_types=1);

namespace HostAgent\Services;

/** The closing status lines agents end a reply with; one list for the state record, parent notices and the Inbox. */
final class StatusLine
{
    public const WAITING_ANDRES = 'Waiting on Andres:';
    public const WAITING_OTHER = 'Waiting on other work:';
    /** Whole lines. */
    public const READY_EXACT = ['All planned work is done.', 'Safe to archive this session.'];
    /** Line starts. */
    public const READY_PREFIXES = ['Continue in this session:', 'Continue in a different session:'];

    /** A pattern that finds any status line inside a line of text. */
    public static function pattern(): string
    {
        $parts = array_merge(self::READY_EXACT, self::READY_PREFIXES, [self::WAITING_ANDRES, self::WAITING_OTHER]);

        return '/^(?:' . implode('|', array_map(static fn (string $s): string => preg_quote($s, '/'), $parts)) . ')/';
    }

    /** The closing status of a final reply: the "## Status" body of the section format, else the old last-three-lines rule. */
    public static function extract(string $text): string
    {
        $sections = self::sections($text);

        if (isset($sections['Status'])) {
            $body = array_values(array_filter($sections['Status'], static fn (string $l): bool => preg_match('/^\[(?:complete|work) /', $l) !== 1));

            return count($body) === 1 && self::is_exact_phrase($body[0]) ? $body[0] : '';
        }

        $status = '';

        foreach (array_slice(self::lines($text), -3) as $line) {
            if (preg_match(self::pattern(), $line) === 1) {
                $status = $line;
            }
        }

        return $status;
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

        foreach ([...self::READY_PREFIXES, self::WAITING_ANDRES, self::WAITING_OTHER] as $prefix) {
            if (str_starts_with($line, $prefix) && trim(substr($line, strlen($prefix))) !== '') {
                return true;
            }
        }

        return false;
    }

    public static function is_waiting_on_andres(string $state): bool
    {
        return str_starts_with($state, self::WAITING_ANDRES);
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
