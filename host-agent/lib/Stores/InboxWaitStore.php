<?php

declare(strict_types=1);

namespace HostAgent\Stores;

use HostAgent\Services\Config;

/** When each session's current pending prompt was first seen (`inbox_waiting` in the sessions db). */
class InboxWaitStore
{
    private static function db(): \PDO
    {
        return SqliteDb::connect(Config::sessions_sqlite_path(), SqliteDb::sessions_schema(), 500);
    }

    /**
     * The prompt's identity: its request id, else a hash of the question plus the option labels; null without a pending prompt.
     *
     * @param array<string, mixed> $row
     */
    public static function key_for(array $row): ?string
    {
        $reason = $row['blocked_reason'] ?? null;

        if (!is_string($reason) || $reason === '') {
            return null;
        }

        $requestId = $row['prompt_request_id'] ?? null;

        if (is_string($requestId) && $requestId !== '') {
            return 'r:' . $requestId;
        }

        $labels = array_map(static fn (mixed $o): string => is_array($o) ? (string)($o['label'] ?? '') : '', is_array($row['prompt_options'] ?? null) ? $row['prompt_options'] : []);

        return 'h:' . sha1($reason . "\0" . implode("\0", $labels));
    }

    /**
     * Records the listing: a new or changed prompt starts now, an unchanged one keeps its time, and every
     * session without a pending prompt (or no longer listed) loses its entry.
     *
     * @param list<array<string, mixed>> $rows listed rows
     * @return array<string, int> session name => since, for rows with a pending prompt
     */
    public static function observe(array $rows, int $now): array
    {
        $current = [];

        foreach ($rows as $row) {
            $key = self::key_for($row);

            if ($key !== null && is_string($row['name'] ?? null)) {
                $current[$row['name']] = $key;
            }
        }

        $db = self::db();
        $stored = [];

        foreach ($db->query('SELECT session_name, wait_key, since FROM inbox_waiting')->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $stored[(string)$r['session_name']] = ['key' => (string)$r['wait_key'], 'since' => (int)$r['since']];
        }

        $stale = array_keys(array_diff_key($stored, $current));
        $changed = array_filter($current, static fn (string $key, string $name): bool => ($stored[$name]['key'] ?? null) !== $key, ARRAY_FILTER_USE_BOTH);

        // An unchanged listing is the common case (every poll and timer tick): it must not queue behind another writer.
        if ($stale === [] && $changed === []) {
            return array_map(static fn (string $name): int => $stored[$name]['since'], array_combine(array_keys($current), array_keys($current)));
        }

        $db->exec('BEGIN IMMEDIATE');

        try {
            // Read again under the lock: another connection may have written since the unlocked read.
            $stored = [];

            foreach ($db->query('SELECT session_name, wait_key, since FROM inbox_waiting')->fetchAll(\PDO::FETCH_ASSOC) as $r) {
                $stored[(string)$r['session_name']] = ['key' => (string)$r['wait_key'], 'since' => (int)$r['since']];
            }

            $delete = $db->prepare('DELETE FROM inbox_waiting WHERE session_name = ?');
            $upsert = $db->prepare('INSERT INTO inbox_waiting (session_name, wait_key, since) VALUES (?, ?, ?) ON CONFLICT (session_name) DO UPDATE SET wait_key = excluded.wait_key, since = excluded.since');
            $out = [];

            foreach (array_diff_key($stored, $current) as $name => $unused) {
                $delete->execute([$name]);
            }

            foreach ($current as $name => $key) {
                if (($stored[$name]['key'] ?? null) === $key) {
                    $out[$name] = $stored[$name]['since'];
                } else {
                    $upsert->execute([$name, $key, $now]);
                    $out[$name] = $now;
                }
            }

            $db->exec('COMMIT');

            return $out;
        } catch (\Throwable $e) {
            try {
                $db->exec('ROLLBACK');
            } catch (\PDOException $ignored) {
                // SQLite may already have rolled back; keep the original error.
            }

            throw $e;
        }
    }

    /** @return array{key: string, since: int}|null the stored entry, without changing anything */
    public static function peek(string $sessionName): ?array
    {
        $stmt = self::db()->prepare('SELECT wait_key, since FROM inbox_waiting WHERE session_name = ?');
        $stmt->execute([$sessionName]);
        $r = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $r === false ? null : ['key' => (string)$r['wait_key'], 'since' => (int)$r['since']];
    }

    /**
     * Read-only counterpart of observe(): the stored time of every row whose pending prompt still matches it.
     *
     * @param list<array<string, mixed>> $rows
     * @return array<string, int>
     */
    public static function peek_many(array $rows): array
    {
        $stored = [];

        foreach (self::db()->query('SELECT session_name, wait_key, since FROM inbox_waiting')->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $stored[(string)$r['session_name']] = [(string)$r['wait_key'], (int)$r['since']];
        }

        $out = [];

        foreach ($rows as $row) {
            $name = is_string($row['name'] ?? null) ? $row['name'] : '';
            $key = self::key_for($row);

            if ($key !== null && ($stored[$name][0] ?? null) === $key) {
                $out[$name] = $stored[$name][1];
            }
        }

        return $out;
    }
}
