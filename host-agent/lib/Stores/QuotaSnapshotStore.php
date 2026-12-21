<?php

declare(strict_types=1);

namespace HostAgent\Stores;

use HostAgent\Services\Config;

final class QuotaSnapshotStore
{
    private const RETENTION_SECONDS = 86400;

    private static function db(): \PDO
    {
        return SqliteDb::connect(Config::sessions_sqlite_path(), SqliteDb::sessions_schema());
    }

    /** @param array<string, mixed> $reading */
    public static function record(string $account, array $reading, int $now): void
    {
        $at = $reading['captured_at'] ?? null;
        if (!is_int($at) || $at <= 0 || $at > $now || $at < $now - self::RETENTION_SECONDS) {
            return;
        }
        foreach (['session_pct', 'week_pct', 'session_resets_at', 'week_resets_at'] as $key) {
            if (!array_key_exists($key, $reading) || ($reading[$key] !== null && !is_int($reading[$key]))) {
                return;
            }
            if (str_ends_with($key, '_pct') && $reading[$key] !== null && ($reading[$key] < 0 || $reading[$key] > 100)) {
                return;
            }
        }
        $db = self::db();
        $db->prepare('DELETE FROM quota_snapshots WHERE captured_at < ?')->execute([$now - self::RETENTION_SECONDS]);
        $db->prepare('INSERT OR IGNORE INTO quota_snapshots (account, captured_at, session_pct, week_pct, session_resets_at, week_resets_at) VALUES (?, ?, ?, ?, ?, ?)')->execute([$account, $at, $reading['session_pct'], $reading['week_pct'], $reading['session_resets_at'], $reading['week_resets_at']]);
    }

    /** @return list<array<string, mixed>> */
    public static function recent(string $account, int $since): array
    {
        $stmt = self::db()->prepare('SELECT captured_at, session_pct, week_pct, session_resets_at, week_resets_at FROM quota_snapshots WHERE account = ? AND captured_at >= ? ORDER BY captured_at');
        $stmt->execute([$account, $since]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }
}
