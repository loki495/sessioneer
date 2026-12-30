<?php
declare(strict_types=1);
namespace HostAgent\History;

use HostAgent\Services\Config;
use HostAgent\Stores\LaunchLedgerStore;

final class RetentionService
{
    /** @return array<string, mixed> */
    public static function list(): array
    {
        return self::listing(time());
    }

    /** @return array<string, mixed> */
    public static function listing(int $now): array
    {
        $days = Config::history_retention_days();
        $dibs = RetentionDibsReader::configured() ? 'ok' : 'off';
        $tasks = [];
        $conversations = [];
        foreach (self::candidates() as $row) {
            $taskId = $row['task_id'];
            $task = null;
            if ($taskId !== null) {
                if (!array_key_exists($taskId, $tasks)) $tasks[$taskId] = RetentionDibsReader::read($taskId);
                $task = $tasks[$taskId];
                if ($task === null && $dibs !== 'off') $dibs = 'failed';
            }
            $policy = RetentionPolicy::classify($taskId, $task, $row['pinned_at'] !== null, $now, $days);
            $approved = RetentionStore::approval($row['agent'], $row['conversation_id']);
            $conversations[] = array_intersect_key($row, array_flip(['agent', 'conversation_id', 'session_name', 'title', 'workdir', 'task_id', 'archived_at', 'last_seen_at', 'entries', 'snapshots'])) + $policy + [
                'pinned' => $row['pinned_at'] !== null,
                'task_state' => $task['state'] ?? null, 'parent_state' => $task['parent_state'] ?? null,
                'approved_at' => self::valid_approval($row, $policy['status'], $approved) ? $approved : null,
            ];
        }
        return ['ok' => true, 'days' => $days, 'dibs' => $dibs, 'conversations' => $conversations, 'cleaned' => RetentionStore::cleanups()];
    }

    /** @return list<array<string, mixed>> */
    public static function candidates(): array
    {
        // Initialize lazy ledger columns, then read all archived rows rather than the CLI's capped list.
        LaunchLedgerStore::list([], 1);
        $rows = RetentionStore::db()->query('SELECT * FROM launch_ledger WHERE archived_at IS NOT NULL ORDER BY archived_at DESC, agent, conversation_id')->fetchAll(\PDO::FETCH_ASSOC);
        $counts = HistoryStore::db()->query('SELECT agent, conversation_id, COUNT(*) AS n FROM history_entries GROUP BY agent, conversation_id')->fetchAll(\PDO::FETCH_ASSOC);
        $map = [];
        foreach ($counts as $count) $map[$count['agent'] . ':' . $count['conversation_id']] = (int)$count['n'];
        $out = [];
        foreach ($rows as $row) {
            foreach (['archived_at', 'last_seen_at', 'task_id', 'pinned_at'] as $key) $row[$key] = $row[$key] === null ? null : (int)$row[$key];
            $row['entries'] = $map[$row['agent'] . ':' . $row['conversation_id']] ?? 0;
            $row['snapshots'] = count(TranscriptSnapshots::list($row['agent'], $row['conversation_id']));
            if ($row['entries'] > 0 || $row['snapshots'] > 0) $out[] = $row;
        }
        return $out;
    }

    /** @param array<string, mixed> $row */
    public static function valid_approval(array $row, string $status, ?int $approved): bool
    {
        return $approved !== null && $status === 'needs_approval' && $row['archived_at'] !== null
            && $row['pinned_at'] === null && $row['last_seen_at'] <= $approved;
    }

    /** @param array<string, mixed> $request
     * @return array<string, mixed> */
    public static function mutate(string $op, array $request): array
    {
        $agent = $request['agent'] ?? null;
        $id = $request['conversation_id'] ?? null;
        if (!is_string($agent) || preg_match('/^[a-z][a-z0-9_-]{0,31}$/D', $agent) !== 1
            || !is_string($id) || preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $id) !== 1) return self::error('Invalid conversation identity');
        if ($op === 'retention_pin' && !is_bool($request['pinned'] ?? null)) return self::error('pinned must be a boolean');
        $row = LaunchLedgerStore::read($agent, $id);
        if ($row === null) return self::error('Conversation not found in the ledger');
        $task = null;
        if ($op === 'retention_approve') {
            if (!RetentionDibsReader::configured()) return self::error('Dibs command is not configured');
            $task = $row['task_id'] === null ? null : RetentionDibsReader::read($row['task_id']);
        }
        $db = RetentionStore::db();
        $db->exec('BEGIN IMMEDIATE');
        try {
            $fresh = LaunchLedgerStore::read($agent, $id);
            if ($fresh === null) return self::error('Conversation not found');
            if ($op === 'retention_revoke') return ['ok' => true, 'revoked' => RetentionStore::revoke($agent, $id)];
            if ($op === 'retention_pin') {
                LaunchLedgerStore::set_pinned($agent, $id, $request['pinned']);
                if ($request['pinned']) RetentionStore::revoke($agent, $id);
                return ['ok' => true, 'pinned' => $request['pinned']];
            }
            if ($op !== 'retention_approve') return self::error('Unknown retention operation');
            $policy = RetentionPolicy::classify($fresh['task_id'], $task, $fresh['pinned_at'] !== null, time(), Config::history_retention_days());
            if ($fresh['task_id'] !== $row['task_id'] || $fresh['archived_at'] === null || $policy['status'] !== 'needs_approval'
                || (HistoryStore::count($agent, $id) === 0 && TranscriptSnapshots::list($agent, $id) === [])) return self::error('Conversation is not eligible for approval');
            return ['ok' => true, 'approved_at' => RetentionStore::approve($agent, $id)];
        } finally {
            $db->exec('COMMIT');
        }
    }

    /** @return array{ok: false, message: string} */
    private static function error(string $message): array { return ['ok' => false, 'message' => $message]; }
}
