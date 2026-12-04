<?php

declare(strict_types=1);

namespace HostAgent\Stores;

use HostAgent\Services\Config;

/**
 * The needs-you and problem alerts already pushed, one per session (`push_alerts` in the sessions db), so each
 * wait or error pushes once. `seeded()` says whether the table was ever written: the first tick after a deploy
 * records the current waits as sent instead of pushing them. The marker and the failed-send counts
 * (`push_alert_attempts`) live in the same database as the alerts and are written in the same transaction, so
 * losing the database loses all three together.
 */
final class PushAlertStore
{
    private static function db(): \PDO
    {
        return SqliteDb::connect(Config::sessions_sqlite_path(), SqliteDb::sessions_schema(), 500);
    }

    /** @return array<string, array{key: string, sent_at: int}> */
    public static function read(): array
    {
        $out = [];

        foreach (self::db()->query('SELECT session_name, alert_key, sent_at FROM push_alerts')->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $out[(string)$r['session_name']] = ['key' => (string)$r['alert_key'], 'sent_at' => (int)$r['sent_at']];
        }

        return $out;
    }

    /**
     * Failed send attempts so far, per session, for the alert key being retried.
     *
     * @return array<string, array{key: string, count: int}>
     */
    public static function attempts(): array
    {
        $out = [];

        foreach (self::db()->query('SELECT session_name, alert_key, attempts FROM push_alert_attempts')->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $out[(string)$r['session_name']] = ['key' => (string)$r['alert_key'], 'count' => (int)$r['attempts']];
        }

        return $out;
    }

    public static function seeded(): bool
    {
        return self::db()->query('SELECT 1 FROM push_alert_seed WHERE id = 1')->fetchColumn() !== false;
    }

    /**
     * Makes the table equal to $alerts and, when given, the attempt counts equal to $attempts (null leaves them
     * alone). An unchanged table is not written (the tick runs every few seconds); maps compare by key, not order.
     *
     * @param array<string, array{key: string, sent_at: int}> $alerts
     * @param array<string, array{key: string, count: int}>|null $attempts
     */
    public static function replace(array $alerts, ?array $attempts = null): void
    {
        $db = self::db();
        $alerts = self::normalized($alerts, static fn (array $a): array => ['key' => (string)$a['key'], 'sent_at' => (int)$a['sent_at']]);
        $changed = self::normalized(self::read(), static fn (array $a): array => $a) !== $alerts;

        if ($attempts !== null) {
            $attempts = self::normalized($attempts, static fn (array $a): array => ['key' => (string)$a['key'], 'count' => (int)$a['count']]);
        }

        $attemptsChanged = $attempts !== null && self::normalized(self::attempts(), static fn (array $a): array => $a) !== $attempts;

        if (!$changed && !$attemptsChanged && self::seeded()) {
            return;
        }

        $db->exec('BEGIN IMMEDIATE');

        try {
            if ($changed) {
                $db->exec('DELETE FROM push_alerts');
                $insert = $db->prepare('INSERT INTO push_alerts (session_name, alert_key, kind, sent_at) VALUES (?, ?, ?, ?)');

                foreach ($alerts as $name => $alert) {
                    $insert->execute([(string)$name, $alert['key'], str_starts_with($alert['key'], 'p:') ? 'problem' : 'needs_you', $alert['sent_at']]);
                }
            }

            if ($attemptsChanged) {
                $db->exec('DELETE FROM push_alert_attempts');
                $insert = $db->prepare('INSERT INTO push_alert_attempts (session_name, alert_key, attempts) VALUES (?, ?, ?)');

                foreach ($attempts as $name => $attempt) {
                    $insert->execute([(string)$name, $attempt['key'], $attempt['count']]);
                }
            }

            $db->prepare('INSERT OR IGNORE INTO push_alert_seed (id, at) VALUES (1, ?)')->execute([time()]);
            $db->exec('COMMIT');
        } catch (\Throwable $e) {
            try {
                $db->exec('ROLLBACK');
            } catch (\PDOException $ignored) {
                // SQLite may already have rolled back; keep the original error.
            }

            throw $e;
        }
    }

    /**
     * @param array<string, array<string, mixed>> $map
     * @param callable(array<string, mixed>): array<string, mixed> $shape
     * @return array<string, array<string, mixed>>
     */
    private static function normalized(array $map, callable $shape): array
    {
        $out = [];

        foreach ($map as $name => $entry) {
            $out[(string)$name] = $shape($entry);
        }

        ksort($out);

        return $out;
    }
}
