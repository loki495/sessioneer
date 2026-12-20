<?php

declare(strict_types=1);

namespace HostAgent\Stores;

use HostAgent\Services\Config;

/**
 * The reset wakes Sessioneer queued itself, one per conversation. Only a job recorded here is ever cancelled
 * automatically; a wake someone scheduled by hand is never in it.
 */
final class AutoWakeStore
{
    private static function db(): \PDO
    {
        return SqliteDb::connect(Config::sessions_sqlite_path(), SqliteDb::sessions_schema());
    }

    /** @return array{session_name:string, job:int, at:int}|null */
    public static function get(string $conversation): ?array
    {
        $stmt = self::db()->prepare('SELECT session_name, job, at FROM flow_auto_wakes WHERE agent_session_id = ?');
        $stmt->execute([$conversation]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : ['session_name' => (string)$row['session_name'], 'job' => (int)$row['job'], 'at' => (int)$row['at']];
    }

    public static function put(string $conversation, string $session, int $job, int $at): void
    {
        $stmt = self::db()->prepare(
            'INSERT OR REPLACE INTO flow_auto_wakes (agent_session_id, session_name, job, at, created_at) VALUES (?, ?, ?, ?, ?)'
        );
        $stmt->execute([$conversation, $session, $job, $at, time()]);
    }

    public static function forget(string $conversation): void
    {
        self::db()->prepare('DELETE FROM flow_auto_wakes WHERE agent_session_id = ?')->execute([$conversation]);
    }
}
