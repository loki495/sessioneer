<?php

declare(strict_types=1);

namespace HostAgent\History;

use HostAgent\Services\Config;
use HostAgent\Services\OpenCodeTranscriptService;

/**
 * Imports OpenCode sessions (both storage generations of opencode.db) into
 * history. The database is shared by every session and rewritten in place,
 * so the cursor counts records instead of bytes: it stores how many messages
 * were consumed and the id plus a content hash of the last one. A last
 * message that grew while streaming is read again, new parts becoming new
 * rows; a different last id or fewer messages starts a new generation.
 */
final class OpenCodeHistoryImporter
{
    public const AGENT = 'opencode';

    /** An assistant message without `time.completed` is still being written for this long after the session's last activity. */
    private const STREAMING_SECONDS = 120;

    /**
     * @return array{conversation_id: string, imported: int, lines: int, offset: int, generation: int, reset: bool, more: bool, skipped: bool}|null
     */
    public static function import_session(string $sessionId, ?int $maxBytes = null, ?int $now = null): ?array
    {
        if (!OpenCodeTranscriptService::is_opencode_id($sessionId)) {
            throw new \InvalidArgumentException('Not an OpenCode session id: ' . $sessionId);
        }
        $source = OpenCodeTranscriptService::history_source($sessionId);
        if ($source === null) {
            return null;
        }
        $maxBytes = max(1, $maxBytes ?? Config::history_import_max_bytes());
        $now ??= time();
        $real = realpath(Config::opencode_db_path());
        if ($real === false) {
            throw new \RuntimeException('Cannot read the OpenCode database');
        }

        $records = $source['records'];
        $last = $records === [] ? null : $records[count($records) - 1];
        if ($last !== null && self::is_streaming($last, $source['last_activity'], $now)) {
            array_pop($records);
        }
        $total = count($records);

        $pdo = HistoryStore::db();
        $cursor = HistoryStore::cursor_from($pdo, self::AGENT, $sessionId);
        if ($cursor !== null && $cursor['path'] === $real && $cursor['offset'] === $total
            && $cursor['tail_hash'] === self::tail_hash($records, $total)) {
            return HistoryCursorImport::result($sessionId, 0, 0, $total, $cursor['generation'], false, false, true);
        }

        [$imported, $consumed, $offset, $more, $generation, $reset] = HistoryCursorImport::in_transaction(
            $pdo,
            static function () use ($pdo, $sessionId, $records, $total, $real, $maxBytes): array {
                $cursor = HistoryStore::cursor_from($pdo, self::AGENT, $sessionId);
                $reset = $cursor !== null && ($cursor['path'] !== $real || $total < $cursor['offset']
                    || self::record_id($records, $cursor['offset']) !== strtok($cursor['tail_hash'], ':'));
                $generation = $cursor === null ? 1 : ($reset ? $cursor['generation'] + 1 : $cursor['generation']);
                $base = $cursor === null || $reset ? 0 : $cursor['offset'];
                // The last consumed record is read again when its content changed since.
                $start = $base > 0 && $cursor['tail_hash'] !== self::tail_hash($records, $base) ? $base - 1 : $base;

                $entries = [];
                $bytes = 0;
                $index = $start;
                for (; $index < $total; $index++) {
                    if ($index > $start && $bytes >= $maxBytes) {
                        break;
                    }
                    $bytes += strlen(self::encode([$records[$index]['message'], $records[$index]['parts']]));
                    array_push($entries, ...self::entries_for_record($records[$index], $index + 1, $generation));
                }

                $imported = 0;
                if ($cursor === null || $reset || $index !== $cursor['offset'] || $cursor['tail_hash'] !== self::tail_hash($records, $index)) {
                    $imported = HistoryStore::write_batch($pdo, self::AGENT, $sessionId, $entries, [
                        'path' => $real,
                        'profile' => null,
                        'inode' => 0,
                        'offset' => $index,
                        'line' => $index,
                        'generation' => $generation,
                        'size' => 0,
                        'mtime' => 0,
                        'tail_hash' => self::tail_hash($records, $index),
                    ], time());
                }

                return [$imported, $index - $base, $index, $index < $total, $generation, $reset];
            },
        );

        return HistoryCursorImport::result($sessionId, $imported, max(0, $consumed), $offset, $generation, $reset, $more, false);
    }

    /**
     * Every session of both storage generations. A failing session is logged
     * and listed under errors; the rest still import.
     *
     * @return array{sessions: int, imported: int, skipped: int, errors: array<string, string>}
     */
    public static function import_all(?int $maxBytes = null, ?int $now = null): array
    {
        $summary = ['sessions' => 0, 'imported' => 0, 'skipped' => 0, 'errors' => []];
        foreach (OpenCodeTranscriptService::list_all_transcripts() as $session) {
            $summary['sessions']++;
            try {
                $result = self::import_session($session['session_id'], $maxBytes, $now);
                $summary['imported'] += $result['imported'] ?? 0;
                $summary['skipped'] += ($result['skipped'] ?? false) ? 1 : 0;
            } catch (\Throwable $e) {
                error_log('history import failed for ' . $session['session_id'] . ': ' . $e->getMessage());
                $summary['errors'][$session['session_id']] = $e->getMessage();
            }
        }

        return $summary;
    }

    /** @param array{storage: string, message: array<string, mixed>} $record */
    private static function is_streaming(array $record, ?int $lastActivity, int $now): bool
    {
        $message = $record['message'];
        $time = is_array($message['time'] ?? null) ? $message['time'] : [];

        return $record['storage'] === 'legacy'
            && ($message['role'] ?? null) === 'assistant'
            && !isset($time['completed'])
            && !is_array($message['error'] ?? null)
            && $lastActivity !== null
            && $now - $lastActivity < self::STREAMING_SECONDS;
    }

    /** @param list<array{id: string, message: array<string, mixed>, parts: array<int, array<string, mixed>>}> $records */
    private static function record_id(array $records, int $count): ?string
    {
        return $count > 0 && isset($records[$count - 1]) ? $records[$count - 1]['id'] : null;
    }

    /**
     * "<id>:<sha1 of content>" of the record that ends the first $count records; empty for none.
     *
     * @param array<int, array{id: string, message: array<string, mixed>, parts: array<int, array<string, mixed>>}> $records
     */
    private static function tail_hash(array $records, int $count): string
    {
        if ($count <= 0 || !isset($records[$count - 1])) {
            return '';
        }
        $record = $records[$count - 1];

        return $record['id'] . ':' . sha1(self::encode([$record['message'], $record['parts']]));
    }

    private static function encode(mixed $value): string
    {
        $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);

        return $json === false ? '' : $json;
    }

    /**
     * @param array{id: string, time_created: int, message: array<string, mixed>, parts: array<int, array<string, mixed>>} $record
     * @return list<array{source_key: string, seq: int, position: int, generation: int, role: string, kind: string, tool_name: ?string, tool_use_id: ?string, at: ?int, text: string, full_chars: int, trimmed: bool}>
     */
    private static function entries_for_record(array $record, int $position, int $generation): array
    {
        $message = $record['message'];
        $messageRole = $message['role'] ?? null;
        if ($messageRole !== 'user' && $messageRole !== 'assistant') {
            return [];
        }

        $items = [];
        foreach ($record['parts'] as $part) {
            $type = $part['type'] ?? null;
            if ($type === 'tool') {
                $name = $part['tool'] ?? $part['name'] ?? null;
                $callId = $part['callID'] ?? $part['id'] ?? null;
                $callId = is_string($callId) && $callId !== '' ? $callId : null;
                $state = is_array($part['state'] ?? null) ? $part['state'] : [];
                $input = is_array($state['input'] ?? null) && $state['input'] !== []
                    ? self::encode(HistoryText::redact_input($state['input'], Config::history_tool_output_max_chars() + 4096))
                    : '{}';
                $items[] = ['assistant', 'tool_call', is_string($name) && $name !== '' ? $name : 'tool', $callId, $input];
                $output = OpenCodeTranscriptService::tool_state_output($state);
                if ($output !== null && $output !== '') {
                    $items[] = ['user', 'tool_output', null, $callId, $output];
                }
            } elseif (!in_array($type, ['reasoning', 'step-start', 'step-finish', 'file'], true)
                && is_string($part['text'] ?? null) && trim($part['text']) !== '' && ($part['synthetic'] ?? false) !== true) {
                $items[] = [$messageRole, $messageRole === 'user' ? 'prompt' : 'reply', null, null, $part['text']];
            }
        }
        $error = is_array($message['error'] ?? null) ? $message['error'] : [];
        if (is_string($error['message'] ?? null) && trim($error['message']) !== '') {
            $items[] = ['assistant', 'reply', null, null, 'Error: ' . trim($error['message'])];
        }

        $time = is_array($message['time'] ?? null) ? $message['time'] : [];
        $millis = is_int($time['created'] ?? null) ? $time['created'] : $record['time_created'];
        $at = $millis > 0 ? intdiv($millis, 1000) : null;
        $toolMax = Config::history_tool_output_max_chars();

        $entries = [];
        foreach ($items as $seq => [$role, $kind, $toolName, $toolUseId, $text]) {
            $isTool = $kind === 'tool_call' || $kind === 'tool_output';
            $clean = HistoryText::clean($text, $isTool ? $toolMax : HistoryText::TEXT_MAX_CHARS);
            $entries[] = [
                'source_key' => $record['id'] !== '' ? $record['id'] : "g{$generation}:l{$position}",
                'seq' => $seq,
                'position' => $position,
                'generation' => $generation,
                'role' => $role,
                'kind' => $kind,
                'tool_name' => $toolName,
                'tool_use_id' => $toolUseId,
                'at' => $at,
                'text' => $clean['text'],
                'full_chars' => $clean['full_chars'],
                'trimmed' => $clean['trimmed'],
            ];
        }

        return $entries;
    }
}
