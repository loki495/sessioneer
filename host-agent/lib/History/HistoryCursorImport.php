<?php

declare(strict_types=1);

namespace HostAgent\History;

/**
 * The incremental, cursor-driven read of one transcript file shared by the
 * per-agent importers. The cursor (path, inode, byte offset, tail hash) lets
 * each pass read only what was appended since the last one; a file that
 * shrank, moved or was replaced starts a new generation from byte 0 and keeps
 * every row already imported. An importer supplies only the mapping from one
 * decoded line to history entries.
 */
final class HistoryCursorImport
{
    /**
     * @param callable(array<mixed>, int, int): list<array{source_key: string, seq: int, position: int, generation: int, role: string, kind: string, tool_name: ?string, tool_use_id: ?string, at: ?int, text: string, full_chars: int, trimmed: bool}> $entriesForLine
     * @return array{conversation_id: string, imported: int, lines: int, offset: int, generation: int, reset: bool, more: bool, skipped: bool}
     */
    public static function run(string $agent, string $conversationId, string $path, ?string $profile, int $maxBytes, callable $entriesForLine): array
    {
        $maxBytes = max(1, $maxBytes);

        $real = is_file($path) ? realpath($path) : false;
        $handle = $real !== false ? @fopen($real, 'rb') : false;
        if ($real === false || $handle === false) {
            throw new \RuntimeException('Cannot read transcript ' . $path);
        }

        try {
            $pdo = HistoryStore::db();
            $stat = self::stat($handle, $path);
            $cursor = HistoryStore::cursor_from($pdo, $agent, $conversationId);
            $cleaned = $cursor !== null && RetentionStore::was_cleaned($agent, $conversationId);
            self::refuse_duplicate($cursor, $real);
            if ($cursor !== null && $cursor['path'] === $real && $cursor['inode'] === (int)$stat['ino']
                && (int)$stat['size'] === $cursor['offset'] && (int)$stat['mtime'] === $cursor['mtime']) {
                return self::result($conversationId, 0, 0, $cursor['offset'], $cursor['generation'], false, false, true);
            }

            [$imported, $linesRead, $newOffset, $more, $generation, $reset] = self::in_transaction($pdo, function () use ($pdo, $agent, $conversationId, $handle, $path, $real, $profile, $maxBytes, $entriesForLine, $cleaned): array {
                // Re-read both under the write lock: another importer may have moved the cursor, and the file may have grown.
                $cursor = HistoryStore::cursor_from($pdo, $agent, $conversationId);
                self::refuse_duplicate($cursor, $real);
                $stat = self::stat($handle, $path);
                $reset = $cursor !== null && self::needs_reset($cursor, $real, $stat, $handle);
                if ($reset && $cleaned && (int)$stat['size'] >= $cursor['offset']
                    && self::tail_hash($handle, $cursor['offset']) === $cursor['tail_hash']) {
                    // A move or inode replacement must not resurrect cleaned lines when the cursor still matches.
                    $reset = false;
                }
                $generation = $cursor === null ? 1 : ($reset ? $cursor['generation'] + 1 : $cursor['generation']);
                $offset = $cursor === null || $reset ? 0 : $cursor['offset'];
                $line = $cursor === null || $reset ? 0 : $cursor['line'];

                [$entries, $linesRead, $newOffset, $more] = self::read_lines($handle, $offset, $line, $generation, $maxBytes, $entriesForLine);

                $imported = 0;
                if ($cursor === null || $reset || $linesRead > 0 || (int)$stat['mtime'] !== $cursor['mtime']) {
                    $imported = HistoryStore::write_batch($pdo, $agent, $conversationId, $entries, [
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

                return [$imported, $linesRead, $newOffset, $more, $generation, $reset];
            });

            return self::result($conversationId, $imported, $linesRead, $newOffset, $generation, $reset, $more, false);
        } finally {
            fclose($handle);
        }
    }

    /**
     * Runs $work inside one BEGIN IMMEDIATE transaction: the write lock is
     * taken first so the work reads the cursor it will move, and a failure
     * rolls everything back.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public static function in_transaction(\PDO $pdo, callable $work): mixed
    {
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $result = $work();
            $pdo->exec('COMMIT');

            return $result;
        } catch (\Throwable $e) {
            try {
                $pdo->exec('ROLLBACK');
            } catch (\Throwable) {
                // SQLite may already have rolled back on its own; the original failure is what matters.
            }
            throw $e;
        }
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
    private static function read_lines($handle, int $offset, int $line, int $generation, int $maxBytes, callable $entriesForLine): array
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
                array_push($entries, ...$entriesForLine($decoded, $generation, $line + $linesRead));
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
     * @return array{conversation_id: string, imported: int, lines: int, offset: int, generation: int, reset: bool, more: bool, skipped: bool}
     */
    public static function result(string $conversationId, int $imported, int $lines, int $offset, int $generation, bool $reset, bool $more, bool $skipped): array
    {
        return compact('imported', 'lines', 'offset', 'generation', 'reset', 'more', 'skipped') + ['conversation_id' => $conversationId];
    }
}
