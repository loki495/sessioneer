<?php
declare(strict_types=1);

namespace HostAgent\Stores;

use HostAgent\Services\Config;

/**
 * Archived sessions whose plan still has to be checked for a next owner. The archive lifecycle tick works through
 * them; kept in the persistent ledger database so a reboot right after an archive does not lose the check.
 */
final class LifecycleStallCheckStore
{
    private static function db(): \PDO
    {
        return SqliteDb::connect(Config::ledger_sqlite_path(), SqliteDb::ledger_schema());
    }

    /** A second archive of the same conversation replaces the queued check and restarts its clock. */
    public static function queue(string $agent, string $conversationId, ?string $sessionName, int $taskId, string $reason, ?int $now = null): void
    {
        self::db()->prepare('INSERT INTO lifecycle_stall_checks (agent, conversation_id, session_name, task_id, reason, queued_at, attempts) VALUES (?, ?, ?, ?, ?, ?, 0)
            ON CONFLICT (agent, conversation_id) DO UPDATE SET session_name = excluded.session_name, task_id = excluded.task_id, reason = excluded.reason, queued_at = excluded.queued_at, attempts = 0')
            ->execute([$agent, $conversationId, $sessionName, $taskId, $reason, $now ?? time()]);
    }

    /**
     * Fewest attempts first, so a check that keeps failing cannot hold back the ones queued after it; then oldest.
     *
     * @return list<array{agent: string, conversation_id: string, session_name: ?string, task_id: int, reason: string, queued_at: int, attempts: int}>
     */
    public static function oldest(int $limit): array
    {
        $stmt = self::db()->prepare('SELECT agent, conversation_id, session_name, task_id, reason, queued_at, attempts FROM lifecycle_stall_checks ORDER BY attempts, queued_at, conversation_id LIMIT ?');
        $stmt->execute([max(1, $limit)]);

        return array_map(static fn (array $r): array => [
            'agent' => (string)$r['agent'],
            'conversation_id' => (string)$r['conversation_id'],
            'session_name' => $r['session_name'] !== null ? (string)$r['session_name'] : null,
            'task_id' => (int)$r['task_id'],
            'reason' => (string)$r['reason'],
            'queued_at' => (int)$r['queued_at'],
            'attempts' => (int)$r['attempts'],
        ], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    public static function retry(string $agent, string $conversationId): void
    {
        self::db()->prepare('UPDATE lifecycle_stall_checks SET attempts = attempts + 1 WHERE agent = ? AND conversation_id = ?')->execute([$agent, $conversationId]);
    }

    public static function delete(string $agent, string $conversationId): void
    {
        self::db()->prepare('DELETE FROM lifecycle_stall_checks WHERE agent = ? AND conversation_id = ?')->execute([$agent, $conversationId]);
    }
}
