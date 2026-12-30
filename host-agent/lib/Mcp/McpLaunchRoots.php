<?php

declare(strict_types=1);

namespace HostAgent\Mcp;

use HostAgent\Services\Config;

/**
 * The directories an MCP client may start or resume a session in: MCP_LAUNCH_ROOTS, colon-separated absolute
 * directories in the host environment. Unset or without a usable root, nothing may be launched.
 */
final class McpLaunchRoots
{
    public const NOT_CONFIGURED = 'Launching from MCP is not configured on the host (MCP_LAUNCH_ROOTS)';
    public const OUTSIDE = 'Workdir is outside the allowed launch roots';

    /** @return list<string> the realpath of each configured root that is an existing directory */
    public static function roots(): array
    {
        $roots = [];

        foreach (explode(':', Config::sessioneer_config('MCP_LAUNCH_ROOTS', '')) as $root) {
            if ($root === '' || $root[0] !== '/') {
                continue;
            }

            $real = realpath($root);

            if ($real !== false && is_dir($real)) {
                $roots[] = $real;
            }
        }

        return array_values(array_unique($roots));
    }

    /**
     * @return array{ok: true, path: string}|array{ok: false, message: string} the workdir's realpath, which is what gets forwarded
     */
    public static function check(string $workdir): array
    {
        $roots = self::roots();

        if ($roots === []) {
            return ['ok' => false, 'message' => self::NOT_CONFIGURED];
        }

        if ($workdir === '' || $workdir[0] !== '/' || str_contains($workdir, "\0")) {
            return ['ok' => false, 'message' => 'Workdir must be an absolute path'];
        }

        $real = realpath($workdir);

        if ($real === false || !is_dir($real)) {
            return ['ok' => false, 'message' => 'Workdir is not an existing directory'];
        }

        foreach ($roots as $root) {
            if ($real === $root || str_starts_with($real, rtrim($root, '/') . '/')) {
                return ['ok' => true, 'path' => $real];
            }
        }

        return ['ok' => false, 'message' => self::OUTSIDE];
    }
}
