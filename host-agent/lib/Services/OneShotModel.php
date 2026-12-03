<?php

declare(strict_types=1);

namespace HostAgent\Services;

use HostAgent\Agents\ClaudeCodeAdapter;

/**
 * One non-interactive Claude turn on the user's own login, for small judgments and summaries over transcript text.
 * No tools, no MCP, no session saved, no API key in the environment (it would bill pay-as-you-go).
 */
final class OneShotModel
{
    /** The binary the profile runs, or '' when none is configured or it is not executable. */
    public static function claude_binary(?string $profile): string
    {
        $bin = Config::claude_bin($profile);

        return $bin !== '' && is_executable($bin) ? $bin : '';
    }

    /**
     * The prompt goes in on stdin. Null on any failure; a RuntimeException "timeout" when the time limit ended it.
     */
    public static function claude(string $model, ?string $profile, string $prompt, int $timeoutSeconds): ?string
    {
        $bin = self::claude_binary($profile);

        if ($bin === '') {
            return null;
        }

        // An empty scratch directory: the model reads untrusted transcript text and must find nothing else to read.
        $cwd = sys_get_temp_dir() . '/sessioneer-oneshot-' . bin2hex(random_bytes(6));

        if (!mkdir($cwd, 0700)) {
            return null;
        }

        $dir = ClaudeCodeAdapter::account_env($profile)['CLAUDE_CONFIG_DIR'];
        $argv = array_merge(
            ['timeout', '-k', '5', (string)$timeoutSeconds, 'env', '-C', $cwd, '-u', 'ANTHROPIC_API_KEY', '-u', 'ANTHROPIC_AUTH_TOKEN'],
            // The config-dir rule matches ClaudeCodeAdapter::account_env().
            $dir === null ? ['-u', 'CLAUDE_CONFIG_DIR'] : ['CLAUDE_CONFIG_DIR=' . $dir],
            [$bin, '-p', '--model', $model, '--tools', '', '--strict-mcp-config', '--no-session-persistence', '--disable-slash-commands', '--setting-sources', 'project'],
        );

        try {
            $result = ProcessRunner::run_process($argv, $prompt);
        } finally {
            rmdir($cwd);
        }

        if ($result['exit'] === 124) {
            throw new \RuntimeException('timeout');
        }

        return $result['exit'] === 0 ? $result['stdout'] : null;
    }

    /** Secret-shaped text must not leave the box inside a model prompt. Broader than QuickPromptService::scrub (which is private and truncates). */
    public static function redact(string $text): string
    {
        $rules = [
            '/-----BEGIN [A-Z ]*PRIVATE KEY-----.*?(?:-----END [A-Z ]*PRIVATE KEY-----|$)/s' => '[redacted key]',
            '#://[^\s/@]+@#' => '://[redacted]@',
            '/(?<![A-Za-z0-9])(?:token|secret|password|passwd|api[_-]?key|authorization|bearer)(?![A-Za-z0-9])["\']?\s*[=:]?\s*["\']?(?:(?:bearer|basic|token)\s+)?[^\s"\']+/i' => '[redacted]',
            '/(?<![A-Za-z0-9])[A-Za-z0-9_\-+\/.=]{24,}(?![A-Za-z0-9])/' => '[redacted]',
        ];

        foreach ($rules as $pattern => $replacement) {
            $text = preg_replace($pattern, $replacement, $text) ?? '';
        }

        return $text;
    }
}
