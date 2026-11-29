<?php

declare(strict_types=1);

namespace HostAgent\Stores;

use HostAgent\Services\Config;

/**
 * What ParentNotifyService remembers between ticks, in Config::sessions_sqlite_path(): the last seen state of each
 * child, reports its hook filed (one per child and kind), notices held back from a parent, and when each session
 * last sent a message to another.
 */
class ParentNotifyStore
{
    /** @var array<string, true> */
    private static array $ready = [];

    private static function db(): \PDO
    {
        $path = Config::sessions_sqlite_path();
        $pdo = SqliteDb::connect($path, SqliteDb::sessions_schema());
        if (isset(self::$ready[$path])) {
            return $pdo;
        }
        $pdo->exec('CREATE TABLE IF NOT EXISTS parent_notify_state (child TEXT PRIMARY KEY, status TEXT NOT NULL, last_turn_error TEXT NOT NULL, rotated_to TEXT NOT NULL, last_turn_end_at INTEGER, seen_at INTEGER NOT NULL)');
        $pdo->exec('CREATE TABLE IF NOT EXISTS parent_notify_reports (child TEXT NOT NULL, kind TEXT NOT NULL, detail TEXT NOT NULL, reported_at INTEGER NOT NULL, PRIMARY KEY (child, kind))');
        $pdo->exec('CREATE TABLE IF NOT EXISTS parent_notify_held (id INTEGER PRIMARY KEY, child TEXT NOT NULL, kind TEXT NOT NULL, detail TEXT NOT NULL, created_at INTEGER NOT NULL)');
        $pdo->exec('CREATE TABLE IF NOT EXISTS parent_notify_sends (sender TEXT NOT NULL, target TEXT NOT NULL, at INTEGER NOT NULL, PRIMARY KEY (sender, target))');
        self::$ready[$path] = true;

        return $pdo;
    }

    /** @return list<string> every child with state, a report or a held notice */
    public static function children(): array
    {
        /** @var list<string> */
        return self::db()->query('SELECT child FROM parent_notify_state UNION SELECT child FROM parent_notify_reports UNION SELECT child FROM parent_notify_held')->fetchAll(\PDO::FETCH_COLUMN);
    }

    /** @return array{status:string, last_turn_error:string, rotated_to:string, last_turn_end_at:?int}|null */
    public static function state(string $child): ?array
    {
        $stmt = self::db()->prepare('SELECT status, last_turn_error, rotated_to, last_turn_end_at FROM parent_notify_state WHERE child = ?');
        $stmt->execute([$child]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : [
            'status' => $row['status'],
            'last_turn_error' => $row['last_turn_error'],
            'rotated_to' => $row['rotated_to'],
            'last_turn_end_at' => $row['last_turn_end_at'] === null ? null : (int)$row['last_turn_end_at'],
        ];
    }

    public static function save_state(string $child, string $status, string $error, string $rotatedTo, ?int $lastTurnEndAt, int $now): void
    {
        self::db()->prepare('REPLACE INTO parent_notify_state (child, status, last_turn_error, rotated_to, last_turn_end_at, seen_at) VALUES (?, ?, ?, ?, ?, ?)')->execute([$child, $status, $error, $rotatedTo, $lastTurnEndAt, $now]);
    }

    public static function save_report(string $child, string $kind, string $detail, int $at): void
    {
        self::db()->prepare('REPLACE INTO parent_notify_reports (child, kind, detail, reported_at) VALUES (?, ?, ?, ?)')->execute([$child, $kind, $detail, $at]);
    }

    /** @return list<array{kind:string, detail:string, reported_at:int}> blocked first, then turn_end */
    public static function reports(string $child): array
    {
        $stmt = self::db()->prepare("SELECT kind, detail, reported_at FROM parent_notify_reports WHERE child = ? ORDER BY kind = 'turn_end', kind");
        $stmt->execute([$child]);

        return array_map(static fn (array $r): array => ['kind' => $r['kind'], 'detail' => $r['detail'], 'reported_at' => (int)$r['reported_at']], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    public static function delete_report(string $child, string $kind, ?int $reportedAt = null): void
    {
        if ($reportedAt !== null) {
            self::db()->prepare('DELETE FROM parent_notify_reports WHERE child = ? AND kind = ? AND reported_at = ?')->execute([$child, $kind, $reportedAt]);

            return;
        }
        self::db()->prepare('DELETE FROM parent_notify_reports WHERE child = ? AND kind = ?')->execute([$child, $kind]);
    }

    public static function add_held(string $child, string $kind, string $detail, int $at): void
    {
        self::db()->prepare('INSERT INTO parent_notify_held (child, kind, detail, created_at) VALUES (?, ?, ?, ?)')->execute([$child, $kind, $detail, $at]);
    }

    /** @return list<array{id:int, kind:string, detail:string, created_at:int}> oldest first */
    public static function held(string $child): array
    {
        $stmt = self::db()->prepare('SELECT id, kind, detail, created_at FROM parent_notify_held WHERE child = ? ORDER BY id');
        $stmt->execute([$child]);

        return array_map(static fn (array $r): array => ['id' => (int)$r['id'], 'kind' => $r['kind'], 'detail' => $r['detail'], 'created_at' => (int)$r['created_at']], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /** @param list<int> $ids */
    public static function delete_held(array $ids): void
    {
        $stmt = self::db()->prepare('DELETE FROM parent_notify_held WHERE id = ?');
        foreach ($ids as $id) {
            $stmt->execute([$id]);
        }
    }

    /** Forgets a child: its state, reports and held notices. */
    public static function forget(string $child): void
    {
        foreach (['parent_notify_state', 'parent_notify_reports', 'parent_notify_held'] as $table) {
            self::db()->prepare("DELETE FROM {$table} WHERE child = ?")->execute([$child]);
        }
    }

    public static function record_send(string $sender, string $target, int $at): void
    {
        self::db()->prepare('REPLACE INTO parent_notify_sends (sender, target, at) VALUES (?, ?, ?)')->execute([$sender, $target, $at]);
    }

    /** @param list<string> $targets */
    public static function sent_after(string $sender, array $targets, int $after): bool
    {
        $stmt = self::db()->prepare('SELECT target FROM parent_notify_sends WHERE sender = ? AND at > ?');
        $stmt->execute([$sender, $after]);

        return array_intersect($stmt->fetchAll(\PDO::FETCH_COLUMN), $targets) !== [];
    }
}
