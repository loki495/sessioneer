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
     * One query per 500 ids; an id with nothing stored is absent from the result.
     *
     * @param list<string> $conversationIds
     * @return array<string, array<string, array{value: mixed, at: int}>>
     */
    public static function read_many(array $conversationIds): array
    {
        $db = self::db();
        $out = [];

        foreach (array_chunk(array_values(array_unique($conversationIds)), 500) as $chunk) {
            $stmt = $db->prepare('SELECT conversation_id, field, value_json, at FROM session_state WHERE conversation_id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')');
            $stmt->execute($chunk);

            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $out[(string)$row['conversation_id']][(string)$row['field']] = ['value' => json_decode((string)$row['value_json'], true), 'at' => (int)$row['at']];
            }
        }

        return $out;
    }

    /**
     * Every field of each conversation with any field at or after $since, minus $excludeIds. The exclusion runs
     * in PHP: a long list of listed sessions would otherwise hit SQLite's bound-variable limit.
     *
     * @param list<string> $excludeIds
     * @return array<string, array<string, array{value: mixed, at: int}>>
     */
    public static function changed_since(int $since, array $excludeIds): array
    {
        $stmt = self::db()->prepare('SELECT conversation_id, field, value_json, at FROM session_state WHERE conversation_id IN (SELECT conversation_id FROM session_state WHERE at >= ?)');
        $stmt->execute([$since]);
        $excluded = array_flip($excludeIds);
        $out = [];

        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $id = (string)$row['conversation_id'];

            if (!isset($excluded[$id])) {
                $out[$id][(string)$row['field']] = ['value' => json_decode((string)$row['value_json'], true), 'at' => (int)$row['at']];
            }
        }

        return $out;
    }

    /**
     * Which of the given conversations have any session_state row at all.
     *
     * @param list<string> $ids
     * @return list<string>
     */
    public static function ids_with_state(array $ids): array
    {
        $found = [];

        foreach (array_chunk(array_values(array_unique($ids)), 500) as $chunk) {
            $stmt = self::db()->prepare('SELECT DISTINCT conversation_id FROM session_state WHERE conversation_id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')');
            $stmt->execute($chunk);

            foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $id) {
                $found[] = (string)$id;
            }
        }

        return $found;
    }

    private const LEDGER_FIELDS = ['goal', 'task', 'state', 'now'];

    /**
     * Copies changed goal, task, state and now values into the persistent
     * ledger as events, and a changed state into the row's end_state. Runs
     * after the state transaction has committed, so a ledger failure is logged
     * (rethrown in debug) and never undoes the state write.
     *
     * @param array<string, mixed> $changed
     */
    private static function feed_ledger(string $conversationId, array $changed, int $at): void
    {
        $changed = array_intersect_key($changed, array_flip(self::LEDGER_FIELDS));
        if ($changed === []) {
            return;
        }

        try {
            foreach (LaunchLedgerStore::find($conversationId) as $row) {
                foreach ($changed as $field => $value) {
                    $text = is_scalar($value) ? (string)$value : '';
                    if ($text === '') {
                        continue;
                    }
                    LaunchLedgerStore::record_event((string)$row['agent'], $conversationId, $field, $text, $at);
                    $endState = $field === 'state' ? LaunchLedgerStore::end_state_for($text) : null;
                    if ($endState !== null) {
                        LaunchLedgerStore::set_end_state((string)$row['agent'], $conversationId, $endState);
                    }
                }
            }
        } catch (\Throwable $e) {
            error_log('Sessioneer could not record state in the launch ledger: ' . $e->getMessage());
            if (Config::debug()) {
                throw $e;
            }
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

        $started = false;
        try {
            // SQLite may roll back a transaction itself (for example, RAISE(ROLLBACK)).
            // Explicit SQL avoids stale PDO transaction bookkeeping on PHP 8.3.
            $db->exec('BEGIN IMMEDIATE');
            $started = true;
            $delete = $db->prepare('DELETE FROM session_state WHERE conversation_id = ? AND field = ?');
            $upsert = $db->prepare(
                'INSERT INTO session_state (conversation_id, field, value_json, at) VALUES (?, ?, ?, ?)
                 ON CONFLICT (conversation_id, field) DO UPDATE SET value_json = excluded.value_json, at = excluded.at
                 WHERE session_state.value_json <> excluded.value_json'
            );

            $stamp = $at ?? time();
            $changed = [];

            foreach ($fields as $field => $value) {
                if ($value === null) {
                    $delete->execute([$conversationId, $field]);
                } else {
                    $upsert->execute([$conversationId, $field, json_encode($value, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), $stamp]);
                    if ($upsert->rowCount() > 0) {
                        $changed[(string)$field] = $value;
                    }
                }
            }
            $db->exec('COMMIT');
            $started = false;
            self::feed_ledger($conversationId, $changed, $stamp);
        } catch (\Throwable $e) {
            if ($started) {
                try {
                    $db->exec('ROLLBACK');
                } catch (\PDOException $ignored) {
                    // SQLite may already have rolled back; preserve the original error.
                }
            }
            throw $e;
        } finally {
            $db->exec('PRAGMA busy_timeout=' . $oldTimeout);
        }
    }

    /**
     * Read-modify-write of one field in a single write transaction, so concurrent hooks cannot lose
     * each other's update. $fn gets the decoded current value (null when absent); a null result
     * deletes the field, an unchanged one keeps its old `at`.
     *
     * @param callable(mixed): mixed $fn
     */
    public static function update(string $conversationId, string $field, callable $fn, ?int $at = null): mixed
    {
        $db = self::db(500);
        $oldTimeout = (int)$db->query('PRAGMA busy_timeout')->fetchColumn();
        $db->exec('PRAGMA busy_timeout=500');

        $started = false;
        try {
            $db->exec('BEGIN IMMEDIATE');
            $started = true;
            $stmt = $db->prepare('SELECT value_json FROM session_state WHERE conversation_id = ? AND field = ?');
            $stmt->execute([$conversationId, $field]);
            $stored = $stmt->fetchColumn();
            $value = $fn($stored === false ? null : json_decode((string)$stored, true));

            $stamp = $at ?? time();
            $changed = [];

            if ($value === null) {
                $db->prepare('DELETE FROM session_state WHERE conversation_id = ? AND field = ?')->execute([$conversationId, $field]);
            } else {
                $upsert = $db->prepare(
                    'INSERT INTO session_state (conversation_id, field, value_json, at) VALUES (?, ?, ?, ?)
                     ON CONFLICT (conversation_id, field) DO UPDATE SET value_json = excluded.value_json, at = excluded.at
                     WHERE session_state.value_json <> excluded.value_json'
                );
                $upsert->execute([$conversationId, $field, json_encode($value, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), $stamp]);
                if ($upsert->rowCount() > 0) {
                    $changed[$field] = $value;
                }
            }

            $db->exec('COMMIT');
            $started = false;
            self::feed_ledger($conversationId, $changed, $stamp);

            return $value;
        } catch (\Throwable $e) {
            if ($started) {
                try {
                    $db->exec('ROLLBACK');
                } catch (\PDOException $ignored) {
                    // SQLite may already have rolled back; preserve the original error.
                }
            }
            throw $e;
        } finally {
            $db->exec('PRAGMA busy_timeout=' . $oldTimeout);
        }
    }
}
