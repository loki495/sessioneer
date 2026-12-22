<?php

declare(strict_types=1);

namespace HostAgent\History;

use HostAgent\Services\Config;
use HostAgent\Stores\LaunchLedgerStore;

/**
 * One run of the history import timer: every ledger conversation of an agent
 * with an importer gets its new transcript data imported. A conversation that
 * still has more after its pass is revisited, round after round, until it is
 * done or the time budget is spent; whatever is left waits for the next run.
 */
final class HistoryImportJob
{
    /** The ledger rows one run considers, newest first. */
    private const MAX_CONVERSATIONS = 1000;

    private const LOG_PREFIX = 'sessioneer-history-import: ';

    /**
     * @param (callable(): (int|float))|null $now
     * @return array{locked: bool, conversations: int, imported: int, more: int, missing: int, skipped: int, errors: array<string, string>}
     */
    public static function run(?int $budgetSeconds = null, ?callable $now = null): array
    {
        $now ??= static fn (): float => microtime(true);
        $budgetSeconds ??= Config::history_import_budget_seconds();
        $summary = ['locked' => false, 'conversations' => 0, 'imported' => 0, 'more' => 0, 'missing' => 0, 'skipped' => 0, 'errors' => []];

        $lock = self::acquire_lock();
        if ($lock === null) {
            $summary['locked'] = true;
            return $summary;
        }

        try {
            $start = $now();
            $pending = [];
            foreach (LaunchLedgerStore::list([], self::MAX_CONVERSATIONS) as $row) {
                if (in_array($row['agent'], ['claude', 'codex', 'opencode'], true)) {
                    $pending[] = $row;
                } else {
                    $summary['skipped']++;
                }
            }

            $attempted = [];
            $withMore = [];
            while ($pending !== []) {
                $next = [];
                foreach ($pending as $row) {
                    if ($now() - $start >= $budgetSeconds) {
                        break 2;
                    }
                    $key = $row['agent'] . ':' . $row['conversation_id'];
                    $attempted[$key] = true;
                    unset($withMore[$key]);
                    try {
                        $result = self::import_row($row);
                    } catch (\Throwable $e) {
                        $summary['errors'][$key] = $e->getMessage();
                        error_log(self::LOG_PREFIX . $key . ': ' . $e->getMessage());
                        continue;
                    }
                    if ($result === null) {
                        $summary['missing']++;
                        continue;
                    }
                    $summary['imported'] += $result['imported'];
                    try {
                        ResultsExtractor::refresh_if_needed((string)$row['agent'], (string)$row['conversation_id'], $result['imported']);
                    } catch (\Throwable $e) {
                        $summary['errors'][$key] = $e->getMessage();
                        error_log(self::LOG_PREFIX . $key . ' results: ' . $e->getMessage());
                    }
                    if ($result['more']) {
                        $withMore[$key] = true;
                        $next[] = $row;
                    }
                }
                $pending = $next;
            }

            $summary['conversations'] = count($attempted);
            $summary['more'] = count($withMore);

            if ($summary['errors'] !== [] && Config::debug()) {
                throw new \RuntimeException('History import failed for ' . implode(', ', array_keys($summary['errors'])));
            }

            return $summary;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array{imported: int, more: bool}|null
     */
    private static function import_row(array $row): ?array
    {
        $id = (string)$row['conversation_id'];

        return match ($row['agent']) {
            'claude' => ClaudeHistoryImporter::import_conversation($id, is_string($row['profile'] ?? null) && $row['profile'] !== '' ? $row['profile'] : null),
            'codex' => CodexHistoryImporter::import_conversation($id),
            default => OpenCodeHistoryImporter::import_session($id),
        };
    }

    /** @return resource|null null when another run holds the lock */
    private static function acquire_lock()
    {
        $path = Config::history_sqlite_path() . '.import.lock';
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        $handle = fopen($path, 'c');
        if ($handle === false) {
            throw new \RuntimeException('Cannot open the history import lock ' . $path);
        }
        @chmod($path, 0600);
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            return null;
        }

        return $handle;
    }
}
