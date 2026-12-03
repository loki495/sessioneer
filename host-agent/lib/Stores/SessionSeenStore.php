<?php

declare(strict_types=1);

namespace HostAgent\Stores;

use HostAgent\Services\Config;

/** When each conversation was last viewed, and the newest transcript line it showed (`session_seen` in the sessions db). */
class SessionSeenStore
{
    private const KEEP_SECONDS = 90 * 86400;

    private static function db(): \PDO
    {
        return SqliteDb::connect(Config::sessions_sqlite_path(), SqliteDb::sessions_schema());
    }

    private const UPSERT = 'INSERT INTO session_seen (conversation_id, seen_at, seen_line) VALUES (?, ?, ?)
             ON CONFLICT (conversation_id) DO UPDATE SET seen_at = excluded.seen_at, seen_line = excluded.seen_line
             WHERE excluded.seen_at >= session_seen.seen_at';

    /** An older mark than the stored one is ignored, line included. Rows older than 90 days are pruned after the write. */
    public static function mark(string $conversationId, int $at, ?int $line): void
    {
        self::db()->prepare(self::UPSERT)->execute([$conversationId, $at, $line]);
        self::prune(time() - self::KEEP_SECONDS);
    }

    /**
     * Many marks in one transaction (all or none), pruned once.
     *
     * @param list<array{0: string, 1: int, 2: ?int}> $marks conversation id, time, line
     */
    public static function mark_many(array $marks): void
    {
        $db = self::db();
        $db->exec('BEGIN IMMEDIATE');

        try {
            $stmt = $db->prepare(self::UPSERT);

            foreach ($marks as $mark) {
                $stmt->execute($mark);
            }

            $db->exec('COMMIT');
        } catch (\Throwable $e) {
            try {
                $db->exec('ROLLBACK');
            } catch (\PDOException $ignored) {
                // SQLite may already have rolled back; keep the original error.
            }

            throw $e;
        }

        self::prune(time() - self::KEEP_SECONDS);
    }

    /**
     * @param list<string> $conversationIds
     * @return array<string, array{at: int, line: ?int}>
     */
    public static function read_many(array $conversationIds): array
    {
        $db = self::db();
        $out = [];

        foreach (array_chunk(array_values(array_unique($conversationIds)), 500) as $chunk) {
            $stmt = $db->prepare('SELECT conversation_id, seen_at, seen_line FROM session_seen WHERE conversation_id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')');
            $stmt->execute($chunk);

            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $out[(string)$row['conversation_id']] = ['at' => (int)$row['seen_at'], 'line' => $row['seen_line'] === null ? null : (int)$row['seen_line']];
            }
        }

        return $out;
    }

    /** Deletes rows viewed before $olderThan and returns how many. */
    public static function prune(int $olderThan): int
    {
        $stmt = self::db()->prepare('DELETE FROM session_seen WHERE seen_at < ?');
        $stmt->execute([$olderThan]);

        return $stmt->rowCount();
    }
}
