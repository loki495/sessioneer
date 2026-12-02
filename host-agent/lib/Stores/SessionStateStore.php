<?php

declare(strict_types=1);

namespace HostAgent\Stores;

use HostAgent\Services\Config;

/** What a conversation recorded about itself: one row per field in the sessions db's `session_state` table. */
class SessionStateStore
{
    private static function db(int $busyTimeout = 5000): \PDO
    {
        return SqliteDb::connect(Config::sessions_sqlite_path(), SqliteDb::sessions_schema(), $busyTimeout);
    }

    /** @return array<string, array{value: mixed, at: int}> */
    public static function read(string $conversationId, int $busyTimeout = 5000): array
    {
        $db = self::db($busyTimeout);
        $oldTimeout = (int)$db->query('PRAGMA busy_timeout')->fetchColumn();
        $db->exec('PRAGMA busy_timeout=' . $busyTimeout);
        try {
            $stmt = $db->prepare('SELECT field, value_json, at FROM session_state WHERE conversation_id = ?');
            $stmt->execute([$conversationId]);
            $out = [];

            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $out[(string)$row['field']] = ['value' => json_decode((string)$row['value_json'], true), 'at' => (int)$row['at']];
            }

            return $out;
        } finally {
            $db->exec('PRAGMA busy_timeout=' . $oldTimeout);
        }
    }

    /**
     * A null value removes the field; an unchanged value keeps its old `at`.
     *
     * @param array<string, mixed> $fields
     */
    public static function merge(string $conversationId, array $fields, ?int $at = null): void
    {
        $db = self::db(500);
        $oldTimeout = (int)$db->query('PRAGMA busy_timeout')->fetchColumn();
        $db->exec('PRAGMA busy_timeout=500');

        try {
            $db->beginTransaction();
            $delete = $db->prepare('DELETE FROM session_state WHERE conversation_id = ? AND field = ?');
            $upsert = $db->prepare(
                'INSERT INTO session_state (conversation_id, field, value_json, at) VALUES (?, ?, ?, ?)
                 ON CONFLICT (conversation_id, field) DO UPDATE SET value_json = excluded.value_json, at = excluded.at
                 WHERE session_state.value_json <> excluded.value_json'
            );

            foreach ($fields as $field => $value) {
                if ($value === null) {
                    $delete->execute([$conversationId, $field]);
                } else {
                    $upsert->execute([$conversationId, $field, json_encode($value, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), $at ?? time()]);
                }
            }
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        } finally {
            $db->exec('PRAGMA busy_timeout=' . $oldTimeout);
        }
    }
}
