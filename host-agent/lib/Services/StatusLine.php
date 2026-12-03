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

        return '/' . implode('|', array_map(static fn (string $s): string => preg_quote($s, '/'), $parts)) . '/';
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
