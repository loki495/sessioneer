<?php
declare(strict_types=1);
namespace HostAgent\History;

use HostAgent\Services\Config;
use HostAgent\Stores\LaunchLedgerStore;

final class HistoryRetentionJob
{
    /** @return array{locked: bool, refused: ?string, dry_run: bool, considered: int, planned: list<array{agent: string, conversation_id: string, reason: string}>, cleaned: list<array{agent: string, conversation_id: string, reason: string, entries_removed: int, snapshots_removed: int}>, deferred: int, errors: array<string, string>} */
    public static function run(bool $dryRun = false, ?int $now = null): array
    {
        $now ??= time();
        $out = ['locked' => false, 'refused' => null, 'dry_run' => $dryRun, 'considered' => 0, 'planned' => [], 'cleaned' => [], 'deferred' => 0, 'errors' => []];
        $path = Config::history_sqlite_path() . '.import.lock';
        if (!is_dir(dirname($path))) mkdir(dirname($path), 0700, true);
        $lock = fopen($path, 'c');
        if ($lock === false) throw new \RuntimeException('Cannot open history import lock');
        chmod($path, 0600);
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            $out['locked'] = true;
            return $out;
        }
        try {
            if (!RetentionDibsReader::configured()) {
                $out['refused'] = 'SESSIONEER_STEP_CMD is not configured; nothing deleted';
                return $out;
            }
            $list = RetentionService::listing($now);
            $out['considered'] = count($list['conversations']);
            if ($list['dibs'] !== 'ok') {
                $out['refused'] = 'Dibs read failed; nothing deleted';
                return $out;
            }
            $rows = $list['conversations'];
            usort($rows, static fn (array $a, array $b): int => [$a['archived_at'], $a['agent'], $a['conversation_id']] <=> [$b['archived_at'], $b['agent'], $b['conversation_id']]);
            foreach ($rows as $row) {
                $reason = $row['status'] === 'eligible' ? 'closed' : ($row['approved_at'] !== null ? 'approved' : null);
                if ($reason === null) continue;
                if (count($out['planned']) >= 200) { $out['deferred']++; continue; }
                $key = $row['agent'] . ':' . $row['conversation_id'];
                $db = RetentionStore::db();
                $db->exec('BEGIN IMMEDIATE');
                try {
                    // Hold the ledger write lock through cleanup so a concurrent pin/resume cannot slip past this check.
                    $fresh = LaunchLedgerStore::read($row['agent'], $row['conversation_id']);
                    if ($fresh === null || $fresh['archived_at'] === null || $fresh['pinned_at'] !== null
                        || $fresh['task_id'] !== $row['task_id'] || $fresh['last_seen_at'] !== $row['last_seen_at']) continue;
                    if ($reason === 'approved' && !RetentionService::valid_approval($fresh, 'needs_approval', RetentionStore::approval($row['agent'], $row['conversation_id']))) continue;
                    $plan = ['agent' => $row['agent'], 'conversation_id' => $row['conversation_id'], 'reason' => $reason];
                    $out['planned'][] = $plan;
                    if (!$dryRun) $out['cleaned'][] = $plan + RetentionCleaner::clean($row['agent'], $row['conversation_id'], $reason, $now);
                } catch (\Throwable $e) {
                    $out['errors'][$key] = $e->getMessage();
                    error_log('sessioneer-history-retention: ' . $key . ': ' . $e->getMessage());
                } finally {
                    $db->exec('COMMIT');
                }
            }
            if ($out['errors'] !== [] && Config::debug()) throw new \RuntimeException('History retention failed for ' . implode(', ', array_keys($out['errors'])));
            return $out;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
