<?php

declare(strict_types=1);

namespace HostAgent\History;

use HostAgent\Services\CodexTranscriptService;
use HostAgent\Services\Config;

/**
 * Imports Codex rollout files into history through the same cursor as the
 * Claude importer. Only `response_item` lines produce rows: the `event_msg`
 * lines repeat them, and the rest is session bookkeeping or encrypted
 * reasoning.
 */
final class CodexHistoryImporter
{
    public const AGENT = 'codex';

    private const ROLLOUT_PATTERN = '/^rollout-\d{4}-\d{2}-\d{2}T\d{2}-\d{2}-\d{2}-([A-Za-z0-9_-]+)\.jsonl$/D';

    /**
     * @return array{conversation_id: string, imported: int, lines: int, offset: int, generation: int, reset: bool, more: bool, skipped: bool}
     */
    public static function import_file(string $path, ?int $maxBytes = null): array
    {
        if (preg_match(self::ROLLOUT_PATTERN, basename($path), $match) !== 1) {
            throw new \InvalidArgumentException('Not a Codex rollout file: ' . $path);
        }

        return HistoryCursorImport::run(
            self::AGENT,
            $match[1],
            $path,
            null,
            $maxBytes ?? Config::history_import_max_bytes(),
            self::entries_for_line(...),
        );
    }

    /**
     * @return array{conversation_id: string, imported: int, lines: int, offset: int, generation: int, reset: bool, more: bool, skipped: bool}|null
     */
    public static function import_conversation(string $threadId, ?int $maxBytes = null): ?array
    {
        $path = CodexTranscriptService::rollout_path($threadId);

        return $path === null ? null : self::import_file($path, $maxBytes);
    }

    /**
     * Every rollout, live and archived. One unreadable or failing file is
     * logged and listed under errors; the rest still import.
     *
     * @return array{files: int, imported: int, skipped: int, errors: array<string, string>}
     */
    public static function import_all(?int $maxBytes = null): array
    {
        $summary = ['files' => 0, 'imported' => 0, 'skipped' => 0, 'errors' => []];
        $root = Config::home_root() . '/.codex';
        $paths = array_merge(
            glob($root . '/sessions/*/*/*/rollout-*.jsonl') ?: [],
            glob($root . '/archived_sessions/rollout-*.jsonl') ?: [],
        );

        $seen = [];
        foreach ($paths as $path) {
            if (preg_match(self::ROLLOUT_PATTERN, basename($path)) !== 1) {
                continue;
            }
            $real = realpath($path);
            if ($real !== false) {
                if (isset($seen[$real])) {
                    continue;
                }
                $seen[$real] = true;
            }
            $summary['files']++;
            try {
                $result = self::import_file($path, $maxBytes);
                $summary['imported'] += $result['imported'];
                $summary['skipped'] += $result['skipped'] ? 1 : 0;
            } catch (\Throwable $e) {
                error_log('history import failed for ' . $path . ': ' . $e->getMessage());
                $summary['errors'][$path] = $e->getMessage();
            }
        }

        return $summary;
    }

    /**
     * @param array<mixed> $decoded
     * @return list<array{source_key: string, seq: int, position: int, generation: int, role: string, kind: string, tool_name: ?string, tool_use_id: ?string, at: ?int, text: string, full_chars: int, trimmed: bool}>
     */
    private static function entries_for_line(array $decoded, int $generation, int $position): array
    {
        $payload = $decoded['payload'] ?? null;
        if (($decoded['type'] ?? null) !== 'response_item' || !is_array($payload)) {
            return [];
        }

        $type = $payload['type'] ?? null;
        $role = 'assistant';
        $kind = null;
        $toolName = null;
        $text = '';
        if ($type === 'message') {
            $messageRole = $payload['role'] ?? null;
            if ($messageRole !== 'user' && $messageRole !== 'assistant') {
                return [];
            }
            $role = $messageRole;
            $kind = $messageRole === 'user' ? 'prompt' : 'reply';
            $text = self::blocks_text($payload['content'] ?? null);
        } elseif ($type === 'function_call' || $type === 'custom_tool_call') {
            $kind = 'tool_call';
            $name = $payload['name'] ?? null;
            $toolName = is_string($name) ? $name : null;
            $input = $payload[$type === 'function_call' ? 'arguments' : 'input'] ?? null;
            $text = is_string($input) ? $input : '';
        } elseif ($type === 'function_call_output' || $type === 'custom_tool_call_output') {
            $role = 'user';
            $kind = 'tool_output';
            $text = self::blocks_text($payload['output'] ?? null);
        }
        if ($kind === null || $text === '') {
            return [];
        }

        $callId = $payload['call_id'] ?? null;
        $id = $payload['id'] ?? null;
        $timestamp = $decoded['timestamp'] ?? null;
        $at = is_string($timestamp) ? strtotime($timestamp) : false;
        $isTool = $kind === 'tool_call' || $kind === 'tool_output';
        $clean = HistoryText::clean($text, $isTool ? Config::history_tool_output_max_chars() : HistoryText::TEXT_MAX_CHARS);

        return [[
            'source_key' => is_string($id) && $id !== '' ? $id : "g{$generation}:l{$position}",
            'seq' => 0,
            'position' => $position,
            'generation' => $generation,
            'role' => $role,
            'kind' => $kind,
            'tool_name' => $toolName,
            'tool_use_id' => $kind !== 'prompt' && $kind !== 'reply' && is_string($callId) ? $callId : null,
            'at' => $at === false ? null : $at,
            'text' => $clean['text'],
            'full_chars' => $clean['full_chars'],
            'trimmed' => $clean['trimmed'],
        ]];
    }

    /** A string, or the text of its `input_text`/`output_text` blocks joined by newlines. */
    private static function blocks_text(mixed $content): string
    {
        if (is_string($content)) {
            return $content;
        }
        if (!is_array($content)) {
            return '';
        }

        $texts = [];
        foreach ($content as $block) {
            if (is_array($block) && is_string($block['text'] ?? null) && $block['text'] !== '') {
                $texts[] = $block['text'];
            }
        }

        return implode("\n", $texts);
    }
}
