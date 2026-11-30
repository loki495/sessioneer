<?php

declare(strict_types=1);

namespace HostAgent\Stores;

use HostAgent\Services\Config;

/** Tracking names outlive the runtime sidecar when they appear in shared links. */
class SessionLinkStore
{
    private static function db(): \PDO
    {
        return SqliteDb::connect(Config::push_sqlite_path(), SqliteDb::push_schema());
    }

    public static function remember(string $name, string $conversationId): void
    {
        $stmt = self::db()->prepare(
            'INSERT INTO session_link_aliases (name, conversation_id) VALUES (?, ?)
             ON CONFLICT(name) DO UPDATE SET conversation_id = excluded.conversation_id'
        );
        $stmt->execute([$name, $conversationId]);
    }

    public static function find(string $name): ?string
    {
        $stmt = self::db()->prepare('SELECT conversation_id FROM session_link_aliases WHERE name = ?');
        $stmt->execute([$name]);
        $id = $stmt->fetchColumn();

        return is_string($id) ? $id : null;
    }
}
