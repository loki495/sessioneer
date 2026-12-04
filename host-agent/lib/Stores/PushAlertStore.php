<?php

declare(strict_types=1);

namespace HostAgent\Stores;

use HostAgent\Services\Config;

/**
 * The needs-you and problem alerts already pushed, one per session (`push_alerts` in the sessions db), so each
 * wait or error pushes once. `seeded()` says whether the table was ever written: the first tick after a deploy
 * records the current waits as sent instead of pushing them.
 */
final class PushAlertStore
{
    private const SEEDED_KEY = 'push_alerts_seeded';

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

    public static function seeded(): bool
    {
        return GlobalStateStore::read(self::SEEDED_KEY) !== null;
    }

    /**
     * Makes the table equal to $alerts. An unchanged table is not written (the tick runs every few seconds).
     *
     * @param array<string, array{key: string, sent_at: int}> $alerts
     */
    public static function replace(array $alerts): void
    {
        $db = self::db();

        if (self::read() !== $alerts) {
            $db->exec('BEGIN IMMEDIATE');

            try {
                $db->exec('DELETE FROM push_alerts');
                $insert = $db->prepare('INSERT INTO push_alerts (session_name, alert_key, kind, sent_at) VALUES (?, ?, ?, ?)');

                foreach ($alerts as $name => $alert) {
                    $insert->execute([(string)$name, $alert['key'], str_starts_with($alert['key'], 'p:') ? 'problem' : 'needs_you', $alert['sent_at']]);
                }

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

        if (!self::seeded()) {
            GlobalStateStore::write(self::SEEDED_KEY, ['at' => time()]);
        }
    }
}
