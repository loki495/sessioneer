<?php

declare(strict_types=1);

namespace HostAgent\History;

use HostAgent\Services\Config;
use HostAgent\Services\TranscriptService;

/**
 * Imports Claude Code jsonl transcripts into history incrementally. The
 * cursor (path, inode, byte offset) lets each pass read only what was
 * appended since the last one; a file that shrank, moved or was replaced
 * starts a new generation from byte 0 and keeps every row already imported.
 */
final class ClaudeHistoryImporter
{
    public const AGENT = 'claude';

    private const UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    /**
     * @return array{conversation_id: string, imported: int, lines: int, offset: int, generation: int, reset: bool, more: bool, skipped: bool}
     */
    public static function import_file(string $path, ?string $profile = null, ?int $maxBytes = null): array
    {
        $conversationId = basename($path, '.jsonl');
        if (!str_ends_with($path, '.jsonl') || preg_match(self::UUID_PATTERN, $conversationId) !== 1) {
            throw new \InvalidArgumentException('Not a Claude transcript file: ' . $path);
        }
        $maxBytes ??= Config::history_import_max_bytes();
        $maxBytes = max(1, $maxBytes);

        $real = is_file($path) ? realpath($path) : false;
        $handle = $real !== false ? @fopen($real, 'rb') : false;
        if ($real === false || $handle === false) {
            throw new \RuntimeException('Cannot read transcript ' . $path);
        }

        try {
            $pdo = HistoryStore::db();
            $stat = self::stat($handle, $path);
            $cursor = HistoryStore::cursor_from($pdo, self::AGENT, $conversationId);
            self::refuse_duplicate($cursor, $real);
            if ($cursor !== null && $cursor['path'] === $real && $cursor['inode'] === (int)$stat['ino']
                && (int)$stat['size'] === $cursor['offset'] && (int)$stat['mtime'] === $cursor['mtime']) {
                return self::result($conversationId, 0, 0, $cursor['offset'], $cursor['generation'], false, false, true);
            }

            $pdo->exec('BEGIN IMMEDIATE');
            try {
                // Re-read both under the write lock: another importer may have moved the cursor, and the file may have grown.
                $cursor = HistoryStore::cursor_from($pdo, self::AGENT, $conversationId);
                self::refuse_duplicate($cursor, $real);
                $stat = self::stat($handle, $path);
                $reset = $cursor !== null && self::needs_reset($cursor, $real, $stat, $handle);
                $generation = $cursor === null ? 1 : ($reset ? $cursor['generation'] + 1 : $cursor['generation']);
                $offset = $cursor === null || $reset ? 0 : $cursor['offset'];
                $line = $cursor === null || $reset ? 0 : $cursor['line'];

                [$entries, $linesRead, $newOffset, $more] = self::read_lines($handle, $offset, $line, $generation, $maxBytes);

                $imported = 0;
                if ($cursor === null || $reset || $linesRead > 0 || (int)$stat['mtime'] !== $cursor['mtime']) {
                    $imported = HistoryStore::write_batch($pdo, self::AGENT, $conversationId, $entries, [
                        'path' => $real,
                        'profile' => $profile,
                        'inode' => (int)$stat['ino'],
                        'offset' => $newOffset,
                        'line' => $line + $linesRead,
                        'generation' => $generation,
                        'size' => (int)$stat['size'],
                        'mtime' => (int)$stat['mtime'],
                        'tail_hash' => self::tail_hash($handle, $newOffset),
                    ], time());
                }
                $pdo->exec('COMMIT');
            } catch (\Throwable $e) {
                try {
                    $pdo->exec('ROLLBACK');
                } catch (\Throwable) {
                    // SQLite may already have rolled back on its own; the original failure is what matters.
                }
                throw $e;
            }

            return self::result($conversationId, $imported, $linesRead, $newOffset, $generation, $reset, $more, false);
        } finally {
            fclose($handle);
        }
    }

    /**
     * @return array{conversation_id: string, imported: int, lines: int, offset: int, generation: int, reset: bool, more: bool, skipped: bool}|null
     */
    public static function import_conversation(string $conversationId, ?string $profile = null, ?int $maxBytes = null): ?array
    {
        if (preg_match(self::UUID_PATTERN, $conversationId) !== 1) {
            return null;
        }

        foreach ($profile !== null ? [$profile] : Config::claude_profiles_to_scan() as $candidate) {
            $path = TranscriptService::find_transcript_path($conversationId, $candidate);
            if ($path !== null) {
                return self::import_file($path, $candidate, $maxBytes);
            }
        }

        return null;
    }

    /**
     * Every transcript of every configured Claude account. One unreadable or
     * failing file is logged and listed under errors; the rest still import.
     *
     * @return array{files: int, imported: int, skipped: int, errors: array<string, string>}
     */
    public static function import_all(?int $maxBytes = null): array
    {
        $summary = ['files' => 0, 'imported' => 0, 'skipped' => 0, 'errors' => []];
        $seen = [];
        foreach (Config::claude_profiles_to_scan() as $profile) {
            foreach (glob(TranscriptService::claude_projects_dir($profile) . '/*/*.jsonl') ?: [] as $path) {
                if (preg_match(self::UUID_PATTERN, basename($path, '.jsonl')) !== 1) {
                    continue;
                }
                // Two accounts can reach one projects tree through a symlink; each file is imported once.
                $real = realpath($path);
                if ($real !== false && isset($seen[$real])) {
                    continue;
                }
                if ($real !== false) $seen[$real] = true;
                $summary['files']++;
                try {
                    $result = self::import_file($path, $profile, $maxBytes);
                    $summary['imported'] += $result['imported'];
                    $summary['skipped'] += $result['skipped'] ? 1 : 0;
                } catch (\Throwable $e) {
                    error_log('history import failed for ' . $path . ': ' . $e->getMessage());
                    $summary['errors'][$path] = $e->getMessage();
                }
            }
        }

        return $summary;
    }

    /**
     * @param array<int|string, int> $stat
     * @param resource $handle
     * @param array{path: string, inode: int, offset: int, tail_hash: string} $cursor
     */
    private static function needs_reset(array $cursor, string $path, array $stat, $handle): bool
    {
        return $cursor['path'] !== $path
            || $cursor['inode'] !== (int)$stat['ino']
            || (int)$stat['size'] < $cursor['offset']
            // A file rewritten in place on the same inode, as large as before or larger.
            || self::tail_hash($handle, $cursor['offset']) !== $cursor['tail_hash'];
    }

    /**
     * One conversation id under two live paths (a copied project directory)
     * would otherwise reset the cursor on every pass and never get past the
     * first budget; a moved file, whose old path is gone, resets normally.
     *
     * @param array{path: string}|null $cursor
     */
    private static function refuse_duplicate(?array $cursor, string $real): void
    {
        if ($cursor !== null && $cursor['path'] !== $real && is_file($cursor['path'])) {
            throw new \RuntimeException('Duplicate transcript: this conversation is already imported from ' . $cursor['path']);
        }
    }

    /**
     * @param resource $handle
     * @return array<int|string, int>
     */
    private static function stat($handle, string $path): array
    {
        clearstatcache();
        $stat = fstat($handle);
        if ($stat === false) {
            throw new \RuntimeException('Cannot stat transcript ' . $path);
        }

        return $stat;
    }

    /**
     * The bytes just before the offset: a cheap check that what was already
     * imported is still what the file holds there.
     *
     * @param resource $handle
     */
    private static function tail_hash($handle, int $offset): string
    {
        if ($offset <= 0) {
            return '';
        }
        $length = min(64, $offset);
        if (fseek($handle, $offset - $length) !== 0) {
            return '';
        }
        $bytes = fread($handle, $length);

        return is_string($bytes) && strlen($bytes) === $length ? sha1($bytes) : '';
    }

    /**
     * Complete lines only: a line still being appended (no trailing newline
     * yet) is left for the next pass. The byte budget is checked between
     * lines, so one line larger than the budget is still consumed whole.
     *
     * @param resource $handle
     * @return array{0: list<array{source_key: string, seq: int, position: int, generation: int, role: string, kind: string, tool_name: ?string, tool_use_id: ?string, at: ?int, text: string, full_chars: int, trimmed: bool}>, 1: int, 2: int, 3: bool}
     */
    private static function read_lines($handle, int $offset, int $line, int $generation, int $maxBytes): array
    {
        if (fseek($handle, $offset) !== 0) {
            throw new \RuntimeException('Cannot seek in transcript');
        }

        $entries = [];
        $linesRead = 0;
        $consumed = 0;
        $more = false;
        while (($raw = fgets($handle)) !== false) {
            if (!str_ends_with($raw, "\n")) {
                break;
            }
            if ($consumed >= $maxBytes) {
                $more = true;
                break;
            }
            $consumed += strlen($raw);
            $linesRead++;
            $decoded = self::decode_line($raw);
            if (is_array($decoded)) {
                array_push($entries, ...self::entries_for_line($decoded, $generation, $line + $linesRead));
            }
        }

        return [$entries, $linesRead, $offset + $consumed, $more];
    }

    /**
     * A long output cut in the middle of an emoji leaves a lone \\uD83D escape,
     * which json_decode refuses even with invalid-UTF-8 substitution; the line
     * is retried with surrogates replaced rather than lost.
     *
     * @return array<mixed>|null
     */
    private static function decode_line(string $raw): ?array
    {
        $decoded = json_decode($raw, true, 512, JSON_INVALID_UTF8_SUBSTITUTE);
        if (!is_array($decoded) && str_contains($raw, '\\u')) {
            $repaired = preg_replace('/\\\\u[dD][89a-fA-F][0-9a-fA-F]{2}/', '\\\\ufffd', $raw);
            $decoded = is_string($repaired) ? json_decode($repaired, true, 512, JSON_INVALID_UTF8_SUBSTITUTE) : null;
        }

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param array<mixed> $decoded
     * @return list<array{source_key: string, seq: int, position: int, generation: int, role: string, kind: string, tool_name: ?string, tool_use_id: ?string, at: ?int, text: string, full_chars: int, trimmed: bool}>
     */
    private static function entries_for_line(array $decoded, int $generation, int $position): array
    {
        if (($decoded['isSidechain'] ?? false) === true || ($decoded['isMeta'] ?? false) === true) {
            return [];
        }

        $type = $decoded['type'] ?? null;
        $summary = ($decoded['isCompactSummary'] ?? false) === true;
        $parts = match ($type) {
            'user' => self::user_parts($decoded['message']['content'] ?? null, $summary ? 'summary' : 'prompt'),
            'assistant' => self::assistant_parts($decoded['message']['content'] ?? null),
            'attachment' => self::queued_prompt_parts($decoded['attachment'] ?? null),
            default => [],
        };
        if ($parts === []) {
            return [];
        }

        $uuid = $decoded['uuid'] ?? null;
        $sourceKey = is_string($uuid) && $uuid !== '' ? $uuid : "g{$generation}:l{$position}";
        $timestamp = $decoded['timestamp'] ?? null;
        $at = is_string($timestamp) ? strtotime($timestamp) : false;
        $role = $type === 'assistant' ? 'assistant' : 'user';
        $toolMax = Config::history_tool_output_max_chars();

        $entries = [];
        foreach ($parts as $seq => $part) {
            $isTool = $part['kind'] === 'tool_call' || $part['kind'] === 'tool_output' || self::is_command_output($part['text']);
            $clean = HistoryText::clean($part['text'], $isTool ? $toolMax : HistoryText::TEXT_MAX_CHARS);
            $entries[] = [
                'source_key' => $sourceKey,
                'seq' => $seq,
                'position' => $position,
                'generation' => $generation,
                'role' => $role,
                'kind' => $part['kind'],
                'tool_name' => $part['tool_name'],
                'tool_use_id' => $part['tool_use_id'],
                'at' => $at === false ? null : $at,
                'text' => $clean['text'],
                'full_chars' => $clean['full_chars'],
                'trimmed' => $clean['trimmed'],
            ];
        }

        return $entries;
    }

    /**
     * @return list<array{kind: string, text: string, tool_name: ?string, tool_use_id: ?string}>
     */
    private static function user_parts(mixed $content, string $textKind): array
    {
        if (is_string($content)) {
            return $content === '' ? [] : [self::part($textKind, $content)];
        }
        if (!is_array($content)) {
            return [];
        }

        $parts = [];
        foreach ($content as $block) {
            if (!is_array($block)) {
                continue;
            }
            $blockType = $block['type'] ?? null;
            if ($blockType === 'text' && is_string($block['text'] ?? null) && $block['text'] !== '') {
                $parts[] = self::part($textKind, $block['text']);
            } elseif ($blockType === 'tool_result') {
                $text = TranscriptService::transcript_tool_result_text($block['content'] ?? null);
                if ($text !== '') {
                    $id = $block['tool_use_id'] ?? null;
                    $parts[] = self::part('tool_output', $text, null, is_string($id) ? $id : null);
                }
            }
        }

        return $parts;
    }

    /**
     * @return list<array{kind: string, text: string, tool_name: ?string, tool_use_id: ?string}>
     */
    private static function assistant_parts(mixed $content): array
    {
        if (is_string($content)) {
            return $content === '' ? [] : [self::part('reply', $content)];
        }
        if (!is_array($content)) {
            return [];
        }

        $parts = [];
        foreach ($content as $block) {
            if (!is_array($block)) {
                continue;
            }
            $blockType = $block['type'] ?? null;
            if ($blockType === 'text' && is_string($block['text'] ?? null) && $block['text'] !== '') {
                $parts[] = self::part('reply', $block['text']);
            } elseif ($blockType === 'tool_use') {
                $json = json_encode(
                    HistoryText::redact_input($block['input'] ?? [], Config::history_tool_output_max_chars() + 4096),
                    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE,
                );
                $name = $block['name'] ?? null;
                $id = $block['id'] ?? null;
                $parts[] = self::part('tool_call', $json === false ? '' : $json, is_string($name) ? $name : null, is_string($id) ? $id : null);
            }
        }

        return $parts;
    }

    /** A `!` shell command or local command typed in the prompt arrives as user text but is command output in size. */
    private static function is_command_output(string $text): bool
    {
        return str_contains($text, '<bash-stdout>') || str_contains($text, '<bash-stderr>') || str_contains($text, '<local-command-stdout>');
    }

    /**
     * A message queued while the session was busy is recorded as an
     * attachment line rather than a user line; it is still a prompt.
     *
     * @return list<array{kind: string, text: string, tool_name: ?string, tool_use_id: ?string}>
     */
    private static function queued_prompt_parts(mixed $attachment): array
    {
        if (!is_array($attachment) || ($attachment['type'] ?? null) !== 'queued_command' || ($attachment['commandMode'] ?? null) !== 'prompt') {
            return [];
        }

        return array_values(array_filter(
            self::user_parts($attachment['prompt'] ?? null, 'prompt'),
            static fn (array $part): bool => $part['kind'] === 'prompt',
        ));
    }

    /**
     * @return array{kind: string, text: string, tool_name: ?string, tool_use_id: ?string}
     */
    private static function part(string $kind, string $text, ?string $toolName = null, ?string $toolUseId = null): array
    {
        return ['kind' => $kind, 'text' => $text, 'tool_name' => $toolName, 'tool_use_id' => $toolUseId];
    }

    /**
     * @return array{conversation_id: string, imported: int, lines: int, offset: int, generation: int, reset: bool, more: bool, skipped: bool}
     */
    private static function result(string $conversationId, int $imported, int $lines, int $offset, int $generation, bool $reset, bool $more, bool $skipped): array
    {
        return compact('imported', 'lines', 'offset', 'generation', 'reset', 'more', 'skipped') + ['conversation_id' => $conversationId];
    }
}
