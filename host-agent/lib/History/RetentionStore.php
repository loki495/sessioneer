<?php
declare(strict_types=1);
namespace HostAgent\History;

use HostAgent\Services\Config;
use HostAgent\Stores\SqliteDb;

final class RetentionStore
{
    public static function db(): \PDO
    {
        return SqliteDb::connect(Config::ledger_sqlite_path(), SqliteDb::ledger_schema());
    }

    public static function approve(string $agent, string $id, ?int $now = null): int
    {
        $now ??= time();
        self::db()->prepare('INSERT INTO retention_approvals (agent, conversation_id, approved_at) VALUES (?, ?, ?) ON CONFLICT (agent, conversation_id) DO UPDATE SET approved_at = excluded.approved_at')->execute([$agent, $id, $now]);
        return $now;
    }

    public static function approval(string $agent, string $id): ?int
    {
        $stmt = self::db()->prepare('SELECT approved_at FROM retention_approvals WHERE agent = ? AND conversation_id = ?');
        $stmt->execute([$agent, $id]);
        $value = $stmt->fetchColumn();
        return $value === false ? null : (int)$value;
    }

    public static function was_cleaned(string $agent, string $id): bool
    {
        $stmt = self::db()->prepare('SELECT 1 FROM retention_cleanups WHERE agent = ? AND conversation_id = ? LIMIT 1');
        $stmt->execute([$agent, $id]);
        return $stmt->fetchColumn() !== false;
    }

    public static function revoke(string $agent, string $id): bool
    {
        $stmt = self::db()->prepare('DELETE FROM retention_approvals WHERE agent = ? AND conversation_id = ?');
        $stmt->execute([$agent, $id]);
        return $stmt->rowCount() > 0;
    }

    public static function record_cleanup(string $agent, string $id, string $reason, int $entries, int $snapshots, ?int $now = null): void
    {
        self::db()->prepare('INSERT INTO retention_cleanups (agent, conversation_id, reason, entries_removed, snapshots_removed, cleaned_at) VALUES (?, ?, ?, ?, ?, ?)')->execute([$agent, $id, $reason, $entries, $snapshots, $now ?? time()]);
    }

    /** @return list<array{agent: string, conversation_id: string, reason: string, entries_removed: int, snapshots_removed: int, cleaned_at: int}> */
    public static function cleanups(int $limit = 50): array
    {
        $rows = self::db()->query('SELECT agent, conversation_id, reason, entries_removed, snapshots_removed, cleaned_at FROM retention_cleanups ORDER BY cleaned_at DESC, id DESC LIMIT ' . max(1, min(1000, $limit)))->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($rows as &$row) foreach (['entries_removed', 'snapshots_removed', 'cleaned_at'] as $key) $row[$key] = (int)$row[$key];
        return $rows;
    }

    /** @return array<string, int> */
    public static function cleaned_at_map(string $agent): array
    {
        $stmt = self::db()->prepare('SELECT conversation_id, MAX(cleaned_at) FROM retention_cleanups WHERE agent = ? GROUP BY conversation_id');
        $stmt->execute([$agent]);
        return array_map('intval', $stmt->fetchAll(\PDO::FETCH_KEY_PAIR));
    }
}
