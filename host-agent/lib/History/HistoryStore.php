<?php

declare(strict_types=1);

namespace HostAgent\History;

use HostAgent\Services\Config;
use HostAgent\Stores\SqliteDb;

/**
 * Imported transcript history: one row per transcript entry plus one import
 * cursor per conversation. Writers are the per-agent importers; this class
 * only opens the file and reads it back.
 */
final class HistoryStore
{
    private const MAX_LIMIT = 5000;

    private const ENTRY_COLUMNS = 'id, agent, conversation_id, source_key, seq, position, generation, role, kind, tool_name, tool_use_id, at, text, full_chars, trimmed, imported_at';

    private const CURSOR_COLUMNS = 'agent, conversation_id, path, profile, inode, offset, line, generation, size, mtime, tail_hash, updated_at';

    public static function db(): \PDO
    {
        $path = Config::history_sqlite_path();
        if (!is_file($path)) {
            self::create_private_file($path);
        } elseif ((fileperms($path) & 0077) !== 0) {
            // HISTORY_SQLITE_FILE may point at a file made by something else.
            @chmod($path, 0600);
        }

        $pdo = SqliteDb::connect($path, SqliteDb::history_schema());
        SqliteDb::add_column_if_missing($pdo, 'history_cursors', 'tail_hash', "TEXT NOT NULL DEFAULT ''");
        // Pruned or re-redacted text must not linger in free pages.
        $pdo->exec('PRAGMA secure_delete=ON');
        self::ensure_fts($pdo);

        return $pdo;
    }

    /**
     * Transcripts hold everything a session saw, redacted or not, so the file
     * is created owner-only before SQLite opens it; SQLite gives its -wal and
     * -shm files the same mode.
     */
    private static function create_private_file(string $path): void
    {
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }

        $umask = umask(0077);
        try {
            if (@touch($path) === false) {
                throw new \RuntimeException('Cannot create the history database at ' . $path);
            }
        } finally {
            umask($umask);
        }
        @chmod($path, 0600);
    }

    private const FTS_TRIGGERS = ['history_entries_fts_insert', 'history_entries_fts_delete', 'history_entries_fts_update'];

    /** Set once SQLite reports no FTS5 module, so later opens skip the write lock of another attempt. */
    private static bool $ftsMissing = false;

    /**
     * Built in one transaction and rebuilt when any trigger is missing: a
     * table without its triggers would silently stop indexing new rows.
     */
    private static function ensure_fts(\PDO $pdo): void
    {
        if (self::$ftsMissing || self::fts_complete($pdo)) {
            return;
        }

        try {
            $pdo->exec('BEGIN IMMEDIATE');
        } catch (\PDOException) {
            return;
        }
        try {
            // Idempotent, so a second opener that raced here rebuilds harmlessly.
            self::build_fts($pdo);
            $pdo->exec('COMMIT');
        } catch (\PDOException $e) {
            // An SQLite built without FTS5: history still imports, search falls back to a plain scan.
            // Anything else is unexpected and retried on the next open.
            if (str_contains($e->getMessage(), 'no such module')) {
                self::$ftsMissing = true;
            } else {
                error_log('history search index setup failed: ' . $e->getMessage());
            }
            try {
                $pdo->exec('ROLLBACK');
            } catch (\PDOException) {
            }
        }
    }

    private static function fts_complete(\PDO $pdo): bool
    {
        foreach (array_merge(['history_fts'], self::FTS_TRIGGERS) as $name) {
            if (!self::has_table($pdo, $name)) return false;
        }

        return true;
    }

    private static function build_fts(\PDO $pdo): void
    {
        $pdo->exec(<<<'SQL'
                DROP TRIGGER IF EXISTS history_entries_fts_insert;
                DROP TRIGGER IF EXISTS history_entries_fts_delete;
                DROP TRIGGER IF EXISTS history_entries_fts_update;
                CREATE VIRTUAL TABLE IF NOT EXISTS history_fts USING fts5(text, content='history_entries', content_rowid='id');
                CREATE TRIGGER IF NOT EXISTS history_entries_fts_insert AFTER INSERT ON history_entries BEGIN
                    INSERT INTO history_fts (rowid, text) VALUES (new.id, new.text);
                END;
                CREATE TRIGGER IF NOT EXISTS history_entries_fts_delete AFTER DELETE ON history_entries BEGIN
                    INSERT INTO history_fts (history_fts, rowid, text) VALUES ('delete', old.id, old.text);
                END;
                CREATE TRIGGER IF NOT EXISTS history_entries_fts_update AFTER UPDATE OF text ON history_entries BEGIN
                    INSERT INTO history_fts (history_fts, rowid, text) VALUES ('delete', old.id, old.text);
                    INSERT INTO history_fts (rowid, text) VALUES (new.id, new.text);
                END;
                INSERT INTO history_fts (history_fts) VALUES ('rebuild');
                SQL);
    }

    private static function has_table(\PDO $pdo, string $name): bool
    {
        $stmt = $pdo->prepare("SELECT 1 FROM sqlite_master WHERE name = ?");
        $stmt->execute([$name]);

        return $stmt->fetchColumn() !== false;
    }

    public static function fts_available(): bool
    {
        return self::fts_complete(self::db());
    }

    /**
     * @return list<array{id: int, agent: string, conversation_id: string, source_key: string, seq: int, position: int, generation: int, role: string, kind: string, tool_name: ?string, tool_use_id: ?string, at: ?int, text: string, full_chars: int, trimmed: bool, imported_at: int}>
     */
    public static function entries(string $agent, string $conversationId, int $limit = 500, int $afterId = 0): array
    {
        $limit = max(1, min(self::MAX_LIMIT, $limit));
        $stmt = self::db()->prepare('SELECT ' . self::ENTRY_COLUMNS . ' FROM history_entries WHERE agent = ? AND conversation_id = ? AND id > ? ORDER BY id ASC LIMIT ' . $limit);
        $stmt->execute([$agent, $conversationId, $afterId]);

        return array_map(static fn (array $row): array => [
            'id' => (int)$row['id'],
            'agent' => (string)$row['agent'],
            'conversation_id' => (string)$row['conversation_id'],
            'source_key' => (string)$row['source_key'],
            'seq' => (int)$row['seq'],
            'position' => (int)$row['position'],
            'generation' => (int)$row['generation'],
            'role' => (string)$row['role'],
            'kind' => (string)$row['kind'],
            'tool_name' => $row['tool_name'] === null ? null : (string)$row['tool_name'],
            'tool_use_id' => $row['tool_use_id'] === null ? null : (string)$row['tool_use_id'],
            'at' => $row['at'] === null ? null : (int)$row['at'],
            'text' => (string)$row['text'],
            'full_chars' => (int)$row['full_chars'],
            'trimmed' => (int)$row['trimmed'] === 1,
            'imported_at' => (int)$row['imported_at'],
        ], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    public static function count(string $agent, string $conversationId): int
    {
        $stmt = self::db()->prepare('SELECT COUNT(*) FROM history_entries WHERE agent = ? AND conversation_id = ?');
        $stmt->execute([$agent, $conversationId]);

        return (int)$stmt->fetchColumn();
    }

    /** When the newest user prompt of the conversation was written, or null when it has none. */
    public static function last_prompt_at(string $agent, string $conversationId): ?int
    {
        $stmt = self::db()->prepare("SELECT MAX(at) FROM history_entries WHERE agent = ? AND conversation_id = ? AND role = 'user' AND kind = 'prompt'");
        $stmt->execute([$agent, $conversationId]);
        $at = $stmt->fetchColumn();

        return $at === null || $at === false ? null : (int)$at;
    }

    /**
     * @return array{agent: string, conversation_id: string, path: string, profile: ?string, inode: int, offset: int, line: int, generation: int, size: int, mtime: int, tail_hash: string, updated_at: int}|null
     */
    public static function cursor(string $agent, string $conversationId): ?array
    {
        return self::cursor_from(self::db(), $agent, $conversationId);
    }

    /**
     * @return array{agent: string, conversation_id: string, path: string, profile: ?string, inode: int, offset: int, line: int, generation: int, size: int, mtime: int, tail_hash: string, updated_at: int}|null
     */
    public static function cursor_from(\PDO $pdo, string $agent, string $conversationId): ?array
    {
        $stmt = $pdo->prepare('SELECT ' . self::CURSOR_COLUMNS . ' FROM history_cursors WHERE agent = ? AND conversation_id = ?');
        $stmt->execute([$agent, $conversationId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        return [
            'agent' => (string)$row['agent'],
            'conversation_id' => (string)$row['conversation_id'],
            'path' => (string)$row['path'],
            'profile' => $row['profile'] === null ? null : (string)$row['profile'],
            'inode' => (int)$row['inode'],
            'offset' => (int)$row['offset'],
            'line' => (int)$row['line'],
            'generation' => (int)$row['generation'],
            'size' => (int)$row['size'],
            'mtime' => (int)$row['mtime'],
            'tail_hash' => (string)$row['tail_hash'],
            'updated_at' => (int)$row['updated_at'],
        ];
    }

    /**
     * Inserts entries (a duplicate source_key+seq is ignored) and moves the
     * cursor in one immediate transaction, so a crash or a second importer
     * never skips or double-counts a line. Returns the rows actually inserted.
     *
     * @param list<array{source_key: string, seq: int, position: int, generation: int, role: string, kind: string, tool_name: ?string, tool_use_id: ?string, at: ?int, text: string, full_chars: int, trimmed: bool}> $entries
     * @param array{path: string, profile: ?string, inode: int, offset: int, line: int, generation: int, size: int, mtime: int, tail_hash: string} $cursor
     */
    public static function write_batch(\PDO $pdo, string $agent, string $conversationId, array $entries, array $cursor, int $now): int
    {
        $insert = $pdo->prepare('INSERT OR IGNORE INTO history_entries (agent, conversation_id, source_key, seq, position, generation, role, kind, tool_name, tool_use_id, at, text, full_chars, trimmed, imported_at)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $inserted = 0;
        foreach ($entries as $e) {
            $insert->execute([
                $agent, $conversationId, $e['source_key'], $e['seq'], $e['position'], $e['generation'], $e['role'], $e['kind'],
                $e['tool_name'], $e['tool_use_id'], $e['at'], $e['text'], $e['full_chars'], $e['trimmed'] ? 1 : 0, $now,
            ]);
            $inserted += $insert->rowCount();
        }

        $pdo->prepare('INSERT INTO history_cursors (agent, conversation_id, path, profile, inode, offset, line, generation, size, mtime, tail_hash, updated_at)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            . ' ON CONFLICT (agent, conversation_id) DO UPDATE SET path = excluded.path, profile = excluded.profile, inode = excluded.inode,'
            . ' offset = excluded.offset, line = excluded.line, generation = excluded.generation, size = excluded.size, mtime = excluded.mtime,'
            . ' tail_hash = excluded.tail_hash, updated_at = excluded.updated_at')
            ->execute([$agent, $conversationId, $cursor['path'], $cursor['profile'], $cursor['inode'], $cursor['offset'], $cursor['line'], $cursor['generation'], $cursor['size'], $cursor['mtime'], $cursor['tail_hash'], $now]);

        return $inserted;
    }
}
