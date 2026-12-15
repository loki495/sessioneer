<?php

declare(strict_types=1);

namespace HostAgent\Stores;

use HostAgent\Services\Config;

/**
 * The assembled project status page, one JSON value per key (project_status_cache in the sessions db).
 * Kept beside the other tables, not as a file under CACHE_DIR, so one reader sees a whole value or none.
 */
class ProjectStatusCacheStore
{
    private static function db(): \PDO
    {
        return SqliteDb::connect(Config::sessions_sqlite_path(), SqliteDb::sessions_schema());
    }

    /** @return array{value: array<string, mixed>, fetched_at: float}|null null for no row or one that does not decode */
    public static function read(string $key): ?array
    {
        $stmt = self::db()->prepare('SELECT value_json, fetched_at FROM project_status_cache WHERE cache_key = ?');
        $stmt->execute([$key]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $value = is_array($row) ? json_decode((string)$row['value_json'], true) : null;

        return is_array($value) ? ['value' => $value, 'fetched_at' => (float)$row['fetched_at']] : null;
    }

    /** @param array<string, mixed> $value */
    public static function write(string $key, array $value, ?float $at = null): void
    {
        $stmt = self::db()->prepare('INSERT INTO project_status_cache (cache_key, value_json, fetched_at) VALUES (?, ?, ?)
             ON CONFLICT (cache_key) DO UPDATE SET value_json = excluded.value_json, fetched_at = excluded.fetched_at');
        $stmt->execute([$key, json_encode($value, JSON_THROW_ON_ERROR), $at ?? microtime(true)]);
    }
}
