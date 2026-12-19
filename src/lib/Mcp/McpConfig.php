<?php

declare(strict_types=1);

namespace App\Mcp;

/** Environment-backed configuration for the MCP gateway; every value is re-read from getenv() on each call. */
final class McpConfig
{
    /** @var list<string> */
    private const DEFAULT_ALLOWED_REDIRECT_URIS = ['https://claude.ai/api/mcp/auth_callback', 'https://claude.com/api/mcp/auth_callback'];

    public static function enabled(): bool
    {
        if (getenv('MCP_ENABLED') !== '1') return false;
        if (self::base_url() === '') return false;
        $hash = getenv('MCP_AUTHORIZE_PASSPHRASE_HASH');
        return is_string($hash) && $hash !== '' && str_starts_with($hash, '$');
    }

    /** Write tools are offered only when the operator opts in with exactly 1; re-read on every call. */
    public static function write_enabled(): bool
    {
        return getenv('MCP_WRITE_ENABLED') === '1' && self::enabled();
    }

    /** @return list<string> */
    public static function scopes_supported(): array
    {
        return self::write_enabled() ? ['sessions:read', 'sessions:write'] : ['sessions:read'];
    }

    public static function base_url(): string
    {
        $url = getenv('MCP_PUBLIC_BASE_URL');
        if (!is_string($url) || $url === '') return '';
        $url = rtrim($url, '/');
        $parts = parse_url($url);
        if (!is_array($parts)) return '';
        $scheme = $parts['scheme'] ?? null;
        $host = $parts['host'] ?? null;
        if (!is_string($scheme) || !is_string($host)) return '';
        $local = $scheme === 'http' && in_array($host, ['localhost', '127.0.0.1'], true);
        if ($scheme !== 'https' && !$local) return '';
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) return '';
        $path = $parts['path'] ?? '';
        if ($path !== '' && $path !== '/') return '';
        return $url;
    }

    public static function resource(): string
    {
        return self::base_url() . '/mcp';
    }

    /** @return list<string> */
    public static function allowed_redirect_uris(): array
    {
        $raw = getenv('MCP_ALLOWED_REDIRECT_URIS');
        if (!is_string($raw) || trim($raw) === '') return self::DEFAULT_ALLOWED_REDIRECT_URIS;
        $uris = [];
        foreach (explode(',', $raw) as $uri) {
            $uri = trim($uri);
            if ($uri !== '') $uris[] = $uri;
        }
        return $uris;
    }

    public static function access_ttl(): int
    {
        return self::int_env('MCP_ACCESS_TOKEN_TTL', 3600, 60, 86400);
    }

    public static function refresh_ttl(): int
    {
        return self::int_env('MCP_REFRESH_TOKEN_TTL', 2592000, 3600, 7776000);
    }

    public static function rate_limit(): int
    {
        return self::int_env('MCP_RATE_LIMIT', 60, 1, 600);
    }

    public static function write_rate_limit(): int
    {
        return self::int_env('MCP_WRITE_RATE_LIMIT', 10, 1, 100);
    }

    public static function debug(): bool
    {
        $value = getenv('SESSIONEER_DEBUG');
        return is_string($value) && in_array(strtolower($value), ['1', 'true', 'yes', 'on'], true);
    }

    public static function state_dir(): string
    {
        foreach (['MCP_STATE_DIR', 'QUICK_PROMPT_STATE_DIR'] as $key) {
            $dir = getenv($key);
            if (is_string($dir) && $dir !== '') return $dir;
        }
        return sys_get_temp_dir() . '/sessioneer-mcp';
    }

    private static function int_env(string $key, int $default, int $min, int $max): int
    {
        $value = getenv($key);
        return is_string($value) && ctype_digit($value) ? max($min, min($max, (int)$value)) : $default;
    }
}
