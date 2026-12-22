<?php

declare(strict_types=1);

namespace HostAgent\Stores;

use HostAgent\Services\Config;

/**
 * Webhook state in the sessions db: the last transition key per session (`webhook_state`), the deliveries still to
 * send (`webhook_outbox`) and the fingerprint of the URL the state was seeded for (`webhook_seed`).
 */
final class WebhookStore
{
    private static function db(): \PDO
    {
        return SqliteDb::connect(Config::sessions_sqlite_path(), SqliteDb::sessions_schema(), 500);
    }

    /** @return array<string, string> */
    public static function states(): array
    {
        $out = [];

        foreach (self::db()->query('SELECT session_name, transition_key FROM webhook_state')->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $out[(string)$r['session_name']] = (string)$r['transition_key'];
        }

        return $out;
    }

    /**
     * Makes the stored keys equal to $states; an unchanged table is not written.
     *
     * @param array<string, string> $states
     */
    public static function replace_states(array $states, int $now): void
    {
        $current = self::states();

        if ($current === $states) {
            return;
        }

        $db = self::db();
        $db->beginTransaction();

        try {
            foreach (array_diff_key($current, $states) as $name => $_) {
                $db->prepare('DELETE FROM webhook_state WHERE session_name = ?')->execute([$name]);
            }

            $upsert = $db->prepare('INSERT INTO webhook_state (session_name, transition_key, observed_at) VALUES (?, ?, ?)
                ON CONFLICT(session_name) DO UPDATE SET transition_key = excluded.transition_key, observed_at = excluded.observed_at');

            foreach ($states as $name => $key) {
                if (($current[$name] ?? null) !== $key) {
                    $upsert->execute([$name, $key, $now]);
                }
            }

            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }

    public static function seed(): ?string
    {
        $value = self::db()->query('SELECT fingerprint FROM webhook_seed WHERE id = 1')->fetchColumn();

        return is_string($value) ? $value : null;
    }

    public static function set_seed(string $fingerprint, int $now): void
    {
        self::db()->prepare('INSERT INTO webhook_seed (id, fingerprint, at) VALUES (1, ?, ?)
            ON CONFLICT(id) DO UPDATE SET fingerprint = excluded.fingerprint, at = excluded.at')->execute([$fingerprint, $now]);
    }

    /**
     * Queues the deliveries, drops the oldest rows beyond $cap and makes the stored keys equal to $states, in one
     * transaction so a crash cannot leave a queued event without its state (or the reverse).
     *
     * @param list<array{delivery_id: string, session_name: string, event: string, body: string}> $deliveries
     * @param array<string, string> $states
     * @return list<array{id: int, session_name: string, event: string}> the rows dropped for the cap
     */
    public static function commit_tick(array $deliveries, array $states, int $now, int $cap): array
    {
        $db = self::db();
        $db->beginTransaction();

        try {
            $insert = $db->prepare('INSERT INTO webhook_outbox (delivery_id, session_name, event, body, attempts, next_at, created_at) VALUES (?, ?, ?, ?, 0, ?, ?)');

            foreach ($deliveries as $d) {
                $insert->execute([$d['delivery_id'], $d['session_name'], $d['event'], $d['body'], $now, $now]);
            }

            $stmt = $db->prepare('SELECT id, session_name, event FROM webhook_outbox ORDER BY id DESC LIMIT -1 OFFSET ?');
            $stmt->execute([$cap]);
            $dropped = [];

            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r) {
                $dropped[] = ['id' => (int)$r['id'], 'session_name' => (string)$r['session_name'], 'event' => (string)$r['event']];
                $db->prepare('DELETE FROM webhook_outbox WHERE id = ?')->execute([(int)$r['id']]);
            }

            $current = [];

            foreach ($db->query('SELECT session_name, transition_key FROM webhook_state')->fetchAll(\PDO::FETCH_ASSOC) as $r) {
                $current[(string)$r['session_name']] = (string)$r['transition_key'];
            }

            if ($current !== $states) {
                foreach (array_diff_key($current, $states) as $name => $_) {
                    $db->prepare('DELETE FROM webhook_state WHERE session_name = ?')->execute([$name]);
                }

                $upsert = $db->prepare('INSERT INTO webhook_state (session_name, transition_key, observed_at) VALUES (?, ?, ?)
                    ON CONFLICT(session_name) DO UPDATE SET transition_key = excluded.transition_key, observed_at = excluded.observed_at');

                foreach ($states as $name => $key) {
                    if (($current[$name] ?? null) !== $key) {
                        $upsert->execute([$name, $key, $now]);
                    }
                }
            }

            $db->commit();

            return $dropped;
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }

    /** Forgets the seed, every stored key and every queued delivery. */
    public static function reset(): void
    {
        $db = self::db();
        $db->beginTransaction();

        try {
            $db->exec('DELETE FROM webhook_seed');
            $db->exec('DELETE FROM webhook_state');
            $db->exec('DELETE FROM webhook_outbox');
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }

    /** @return list<array{id: int, delivery_id: string, session_name: string, event: string, body: string, attempts: int}> */
    public static function due(int $now, int $limit): array
    {
        $stmt = self::db()->prepare('SELECT id, delivery_id, session_name, event, body, attempts FROM webhook_outbox WHERE next_at <= ? ORDER BY id LIMIT ?');
        $stmt->execute([$now, $limit]);
        $out = [];

        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $out[] = [
                'id' => (int)$r['id'],
                'delivery_id' => (string)$r['delivery_id'],
                'session_name' => (string)$r['session_name'],
                'event' => (string)$r['event'],
                'body' => (string)$r['body'],
                'attempts' => (int)$r['attempts'],
            ];
        }

        return $out;
    }

    public static function delete(int $id): void
    {
        self::db()->prepare('DELETE FROM webhook_outbox WHERE id = ?')->execute([$id]);
    }

    public static function fail(int $id, int $attempts, int $nextAt): void
    {
        self::db()->prepare('UPDATE webhook_outbox SET attempts = ?, next_at = ? WHERE id = ?')->execute([$attempts, $nextAt, $id]);
    }

    public static function clear_outbox(): void
    {
        self::db()->exec('DELETE FROM webhook_outbox');
    }
}
