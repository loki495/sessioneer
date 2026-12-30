<?php

declare(strict_types=1);

namespace HostAgent\History;

use HostAgent\Services\Config;
use HostAgent\Services\TranscriptService;

/**
 * One run of the daily snapshot timer: every Claude transcript, on every
 * configured account, that is within the margin of that account's
 * cleanupPeriodDays is copied by TranscriptSnapshots before the CLI can
 * delete it. Age is the file's modification time; the CLI does not document
 * how it measures age, which is what the margin is for. Cleaned transcripts are skipped until their modification time advances.
 */
final class TranscriptSnapshotSweep
{
    public const LOG_PREFIX = 'sessioneer-history-snapshot: ';

    private const UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD';

    private const DAY = 86400;

    /**
     * @return array{profiles: int, scanned: int, at_risk: int, created: int, unchanged: int, skipped_cleaned: int, errors: array<string, string>}
     */
    public static function run(?int $now = null): array
    {
        $now ??= time();
        $margin = Config::history_snapshot_margin_days();
        $profiles = Config::claude_profiles_to_scan();
        $summary = ['profiles' => count($profiles), 'scanned' => 0, 'at_risk' => 0, 'created' => 0, 'unchanged' => 0, 'skipped_cleaned' => 0, 'errors' => []];
        $seen = [];
        $cleaned = [];
        try {
            $cleaned = RetentionStore::cleaned_at_map('claude');
        } catch (\Throwable $e) {
            error_log(self::LOG_PREFIX . 'retention ledger: ' . $e->getMessage());
            if (Config::debug()) throw $e;
        }

        foreach ($profiles as $profile) {
            $policy = ClaudeCleanupPolicy::effective($profile);
            $cutoff = $now - max(0, $policy['days'] - $margin) * self::DAY;

            foreach (glob(TranscriptService::claude_projects_dir($profile) . '/*/*.jsonl') ?: [] as $path) {
                $conversationId = basename($path, '.jsonl');
                if (preg_match(self::UUID_PATTERN, $conversationId) !== 1) {
                    continue;
                }
                // Two accounts can reach one file through a symlink; the first account to reach it decides.
                $real = realpath($path);
                if ($real !== false) {
                    if (isset($seen[$real])) {
                        continue;
                    }
                    $seen[$real] = true;
                }
                $summary['scanned']++;

                clearstatcache(true, $path);
                $mtime = @filemtime($path);
                if ($mtime === false || $mtime > $cutoff) {
                    continue;
                }
                if (isset($cleaned[$conversationId]) && $mtime <= $cleaned[$conversationId]) {
                    $summary['skipped_cleaned']++;
                    continue;
                }
                $summary['at_risk']++;

                try {
                    $result = TranscriptSnapshots::snapshot(ClaudeHistoryImporter::AGENT, $conversationId, $path);
                    $summary[$result['created'] ? 'created' : 'unchanged']++;
                } catch (\Throwable $e) {
                    $summary['errors'][$path] = $e->getMessage();
                    error_log(self::LOG_PREFIX . $path . ': ' . $e->getMessage());
                }
            }
        }

        if ($summary['errors'] !== [] && Config::debug()) {
            throw new \RuntimeException(count($summary['errors']) . ' transcript snapshot(s) failed, first: ' . array_key_first($summary['errors']) . ': ' . reset($summary['errors']));
        }

        return $summary;
    }

    /**
     * The health-box entry for one account's cleanup policy. Not ok when a
     * settings file holds a value the CLI rejects, or when the period is so
     * short that every transcript is already inside the margin.
     *
     * @param array{days: int, source: string, path: ?string, invalid: list<string>} $policy
     * @return array{key: string, label: string, ok: bool, detail: string}
     */
    public static function cleanup_check(?string $profile, array $policy, int $marginDays): array
    {
        $threshold = max(0, $policy['days'] - $marginDays);
        $detail = sprintf(
            '%d days (%s); transcripts older than %d days are snapshotted daily',
            $policy['days'],
            $policy['source'] === 'default' ? 'default' : (string) $policy['path'],
            $threshold,
        );
        if ($policy['invalid'] !== []) {
            $detail .= '; ignored: ' . implode(', ', $policy['invalid']);
        }

        return [
            'key' => 'claude_cleanup_' . ($profile ?? 'default'),
            'label' => 'Transcript cleanup (cleanupPeriodDays)',
            'ok' => $policy['invalid'] === [] && $policy['days'] > $marginDays,
            'detail' => $detail,
        ];
    }
}
