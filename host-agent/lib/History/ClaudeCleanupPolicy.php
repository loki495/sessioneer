<?php

declare(strict_types=1);

namespace HostAgent\History;

use HostAgent\Services\Config;

/**
 * The cleanupPeriodDays Claude Code applies to one account: transcripts older
 * than this many days are deleted by the CLI itself. Managed settings outrank
 * the account's user settings; project and local settings are per project and
 * not read here, so a project that sets a shorter period is not seen.
 */
final class ClaudeCleanupPolicy
{
    public const DEFAULT_DAYS = 30;

    /**
     * @return array{days: int, source: 'managed'|'user'|'default', path: ?string, invalid: list<string>}
     */
    public static function effective(?string $profile): array
    {
        $policy = ['days' => self::DEFAULT_DAYS, 'source' => 'default', 'path' => null, 'invalid' => []];

        foreach (['managed' => Config::claude_managed_settings_path(), 'user' => Config::claude_settings_path($profile)] as $source => $path) {
            $raw = @file_get_contents($path);
            if ($raw === false) {
                continue;
            }
            $settings = json_decode($raw, true);
            if (!is_array($settings) || !array_key_exists('cleanupPeriodDays', $settings)) {
                continue;
            }
            $value = $settings['cleanupPeriodDays'];
            // The CLI refuses 0 and anything that is not a whole number; such a value does not
            // count, and a lower-ranked file decides instead.
            if (!is_int($value) || $value < 1) {
                $policy['invalid'][] = $path . ': ' . json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
                continue;
            }

            return ['days' => $value, 'source' => $source, 'path' => $path, 'invalid' => $policy['invalid']];
        }

        return $policy;
    }
}
