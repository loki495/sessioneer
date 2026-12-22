<?php
declare(strict_types=1);
namespace HostAgent\History;

final class RetentionCleaner
{
    /** @return array{entries_removed: int, snapshots_removed: int} */
    public static function clean(string $agent, string $id, string $reason, ?int $now = null): array
    {
        if (!in_array($reason, ['closed', 'approved'], true)) throw new \InvalidArgumentException('Invalid cleanup reason');
        // Validate the filesystem key before deleting any history.
        TranscriptSnapshots::validate_removal($agent, $id);
        $before = count(TranscriptSnapshots::list($agent, $id));
        $db = HistoryStore::db();
        $db->exec('BEGIN IMMEDIATE');
        try {
            $stmt = $db->prepare('DELETE FROM history_entries WHERE agent = ? AND conversation_id = ?');
            $stmt->execute([$agent, $id]);
            $entries = $stmt->rowCount();
            $db->exec('COMMIT');
        } catch (\Throwable $e) {
            $db->exec('ROLLBACK');
            throw $e;
        }
        $failure = null;
        try {
            $snapshots = TranscriptSnapshots::remove_all($agent, $id);
        } catch (\Throwable $e) {
            $failure = $e;
            $snapshots = max(0, $before - count(TranscriptSnapshots::list($agent, $id)));
        }
        RetentionStore::record_cleanup($agent, $id, $reason, $entries, $snapshots, $now);
        RetentionStore::revoke($agent, $id);
        if ($failure !== null) throw $failure;
        return ['entries_removed' => $entries, 'snapshots_removed' => $snapshots];
    }
}
