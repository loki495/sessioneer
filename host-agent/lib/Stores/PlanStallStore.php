<?php
declare(strict_types=1);

namespace HostAgent\Stores;

use HostAgent\Services\Config;

final class PlanStallStore
{
    private static function db(): \PDO
    {
        return SqliteDb::connect(Config::ledger_sqlite_path(), SqliteDb::ledger_schema());
    }

    public static function mark(int $planId, string $reason, ?string $markedBy = null, ?int $now = null): void
    {
        $reason = trim($reason);
        if ($planId < 1 || $reason === '') {
            throw new \InvalidArgumentException('A positive plan id and a reason are required');
        }
        $stmt = self::db()->prepare('INSERT INTO plan_stalls (plan_id, reason, marked_by, marked_at) VALUES (?, ?, ?, ?)
            ON CONFLICT (plan_id) DO UPDATE SET reason = excluded.reason, marked_by = excluded.marked_by, marked_at = excluded.marked_at');
        $stmt->execute([$planId, mb_substr($reason, 0, 500, 'UTF-8'), $markedBy, $now ?? time()]);
    }

    public static function clear(int $planId): bool
    {
        $stmt = self::db()->prepare('DELETE FROM plan_stalls WHERE plan_id = ?');
        $stmt->execute([$planId]);

        return $stmt->rowCount() > 0;
    }

    /** @return list<array{plan_id: int, reason: string, marked_by: ?string, marked_at: int}> */
    public static function all(): array
    {
        return self::db()->query('SELECT plan_id, reason, marked_by, marked_at FROM plan_stalls ORDER BY marked_at DESC, plan_id DESC')->fetchAll(\PDO::FETCH_ASSOC);
    }
}
