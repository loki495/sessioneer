<?php

declare(strict_types=1);

namespace HostAgent\Mcp;

/**
 * What get_session may return. SessionControl::show() grows keys over time and carries process details for
 * terminal sessions, so the reply is an explicit allowlist, not a pass-through minus a few keys.
 */
final class McpSessionView
{
    private const KEYS = [
        'ok', 'name', 'agent', 'runtime', 'status', 'workdir', 'title', 'custom_title', 'agent_session_id',
        'current_mode', 'current_model', 'last_turn_error', 'blocked_reason', 'prompt_context', 'prompt_options',
        'prompt_multi_question', 'prompt_tool_name', 'prompt_questions', 'prompt_request_id', 'prompt_fingerprint',
        'last_message', 'git_branch', 'record', 'end_state', 'resume_command', 'history',
    ];

    private const ENTRY_KEYS = ['line', 'role', 'timestamp', 'blocks'];

    /** Block kinds whose text is conversation, not tool traffic. */
    private const TEXT_KINDS = ['text', 'plan'];

    /**
     * @param array<string, mixed> $shown
     * @return array<string, mixed>|null null when the session is a terminal process this server never exposes
     */
    public static function shape(array $shown): ?array
    {
        // A terminal ("bare") process has no sidecar: it is not something the user tracks or the connector may read.
        if (!empty($shown['bare'])) {
            return null;
        }

        // An archived conversation answered from the launch ledger is not a tracked session; the connector never reads the ledger.
        if (isset($shown['ledger'])) {
            return null;
        }

        $view = array_intersect_key($shown, array_flip(self::KEYS));

        if (is_array($view['history'] ?? null)) {
            $view['history'] = array_map(self::entry(...), $view['history']);
        }

        return $view;
    }

    /** @return array<string, mixed> */
    private static function entry(mixed $entry): array
    {
        if (!is_array($entry)) {
            return [];
        }

        $kept = array_intersect_key($entry, array_flip(self::ENTRY_KEYS));
        $kept['blocks'] = is_array($entry['blocks'] ?? null) ? array_map(self::block(...), $entry['blocks']) : [];

        return $kept;
    }

    /**
     * Tool calls, tool results, images and unknown kinds carry commands, file contents and paths:
     * only the kind survives, so the reader sees that something happened, not what.
     *
     * @return array<string, mixed>
     */
    private static function block(mixed $block): array
    {
        $kind = is_array($block) && is_string($block['kind'] ?? null) ? $block['kind'] : 'unknown';

        if (in_array($kind, self::TEXT_KINDS, true) && is_string($block['text'] ?? null)) {
            return ['kind' => $kind, 'text' => $block['text']];
        }

        return ['kind' => $kind];
    }
}
