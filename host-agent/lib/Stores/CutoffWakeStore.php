<?php

declare(strict_types=1);

namespace HostAgent\Stores;

use HostAgent\Services\Config;

/** The one decision made per quota cutoff of a conversation, so a tick never decides the same cutoff twice. */
final class CutoffWakeStore
{
    private static function db(): \PDO
    {
        return SqliteDb::connect(Config::sessions_sqlite_path(), SqliteDb::sessions_schema());
    }

    /** @return array{session_name:string, cutoff_key:string, outcome:string, job:?int, at:?int, decided_at:int}|null */
    public static function get(string $conversation): ?array
    {
        $stmt = self::db()->prepare('SELECT session_name, cutoff_key, outcome, job, at, decided_at FROM flow_cutoff_wakes WHERE agent_session_id = ?');
        $stmt->execute([$conversation]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        if ($row === false) {
            return null;
        }

        return [
            'session_name' => (string)$row['session_name'],
            'cutoff_key' => (string)$row['cutoff_key'],
            'outcome' => (string)$row['outcome'],
            'job' => $row['job'] === null ? null : (int)$row['job'],
            'at' => $row['at'] === null ? null : (int)$row['at'],
            'decided_at' => (int)$row['decided_at'],
        ];
    }

    public static function put(string $conversation, string $session, string $key, string $outcome, ?int $job, ?int $at): void
    {
        $stmt = self::db()->prepare(
            'INSERT OR REPLACE INTO flow_cutoff_wakes (agent_session_id, session_name, cutoff_key, outcome, job, at, decided_at) VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$conversation, $session, $key, $outcome, $job, $at, time()]);
    }

    public static function forget(string $conversation): void
    {
        self::db()->prepare('DELETE FROM flow_cutoff_wakes WHERE agent_session_id = ?')->execute([$conversation]);
    }
}
