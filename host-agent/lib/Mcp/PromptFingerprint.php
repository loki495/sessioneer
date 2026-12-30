<?php

declare(strict_types=1);

namespace HostAgent\Mcp;

/**
 * Identifies a blocked prompt so an MCP answer can be bound to the one get_session showed. Both services hash the
 * unredacted detail and only the hash leaves the host, so the connector never learns what redaction hides.
 */
final class PromptFingerprint
{
    public const PATTERN = '/^[0-9a-f]{64}$/D';

    /**
     * A tmux detail has no `status` key, only a blocked_reason; a headless one carries both.
     *
     * @param array<string, mixed> $detail
     */
    public static function is_blocked(array $detail): bool
    {
        return ($detail['status'] ?? null) === 'blocked' || (is_string($detail['blocked_reason'] ?? null) && $detail['blocked_reason'] !== '');
    }

    /**
     * @param array<string, mixed> $detail a session_detail or SessionControl::show() array
     */
    public static function of(array $detail): string
    {
        $options = [];

        foreach (is_array($detail['prompt_options'] ?? null) ? $detail['prompt_options'] : [] as $option) {
            $options[] = is_array($option) ? (string)($option['label'] ?? '') : '';
        }

        $canonical = json_encode([
            'tool_name' => $detail['prompt_tool_name'] ?? null,
            'tool_input' => $detail['prompt_tool_input'] ?? null,
            'context' => $detail['prompt_context'] ?? null,
            'options' => $options,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);

        return hash('sha256', (string)$canonical);
    }
}
