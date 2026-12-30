<?php

declare(strict_types=1);

namespace HostAgent\Mcp;

/**
 * The peer stamp every free text the MCP run tools deliver to an agent carries, so a session never reads it as the
 * user's own words. A stamp inside the caller's text is quoted: the leading one is the only real one.
 */
final class McpStamp
{
    /** The OAuth client prefix as the audit and the stamp show it: at most 8 characters of A-Z a-z 0-9 _ -. */
    public static function client(mixed $client): string
    {
        $clean = is_string($client) ? substr((string)preg_replace('/[^A-Za-z0-9_-]/', '', $client), 0, 8) : '';

        return $clean === '' ? 'unknown' : $clean;
    }

    public static function label(string $client): string
    {
        return 'MCP connector ' . $client;
    }

    /** The stamp of a sender that is no tracked session; the launchers' send path builds the same one. */
    public static function prefix(string $label): string
    {
        return "[sessioneer peer: {$label} · remote · -]";
    }

    public static function quote(string $text): string
    {
        return preg_replace('/\[\s*sessioneer\s+peer\s*:/iu', '[quoted peer:', $text) ?? '';
    }

    public static function stamp(string $client, string $text): string
    {
        return self::prefix(self::label($client)) . ' ' . self::quote($text);
    }
}
