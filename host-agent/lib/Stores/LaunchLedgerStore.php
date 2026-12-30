<?php

declare(strict_types=1);

namespace HostAgent\Stores;

use HostAgent\Services\Config;
use HostAgent\Services\StatusLine;

/**
 * The launch ledger: one row per agent and conversation id, recording which
 * plan or task a conversation served, where it ran and how it ended. Unlike
 * the sidecar it outlives kill, archive, reap, prune and a host reboot, so
 * this class deliberately has no way to delete a row: an ending only marks
 * the row archived. Extracted results (ledger_results) are replaced, never deleted.
 */
class LaunchLedgerStore
{
    private const TEXT_FIELDS = [
        'session_name', 'workdir', 'runtime', 'model', 'effort', 'profile',
        'launcher', 'launcher_id', 'title', 'previous_conversation_id', 'transcript_path', 'no_task_reason',
    ];

    private const FILTERS =['agent', 'task_id', 'workdir', 'archived', 'since'];

    private const MAX_LIMIT = 1000;

    private static function db(): \PDO
    {
        $pdo = SqliteDb::connect(Config::ledger_sqlite_path(), SqliteDb::ledger_schema());
        SqliteDb::add_column_if_missing($pdo, 'launch_ledger', 'end_state', 'TEXT');
        SqliteDb::add_column_if_missing($pdo, 'launch_ledger', 'no_task_reason', 'TEXT');
        SqliteDb::add_column_if_missing($pdo, 'launch_ledger', 'pinned_at', 'INTEGER');
        SqliteDb::add_column_if_missing($pdo, 'launch_ledger', 'force_archive_reason', 'TEXT');
        SqliteDb::add_column_if_missing($pdo, 'launch_ledger', 'force_archived_at', 'INTEGER');

        return $pdo;
    }

    public static function set_pinned(string $agent, string $id, bool $pinned, ?int $now = null): bool
    {
        self::require_key($agent, $id);
        $stmt = self::db()->prepare('UPDATE launch_ledger SET pinned_at = ' . ($pinned ? 'COALESCE(pinned_at, ?)' : 'NULL') . ' WHERE agent = ? AND conversation_id = ?');
        $stmt->execute($pinned ? [$now ?? time(), $agent, $id] : [$agent, $id]);
        if ($pinned && $stmt->rowCount() > 0) {
            self::db()->prepare('DELETE FROM retention_approvals WHERE agent = ? AND conversation_id = ?')->execute([$agent, $id]);
        }
        return $stmt->rowCount() > 0;
    }

    private const EVENT_KINDS = ['goal', 'task', 'state', 'now'];

    /** The kind of final status line a conversation last reported, or null for text that is no status phrase. */
    public static function end_state_for(string $statusLine): ?string
    {
        return match (true) {
            $statusLine === 'All planned work is done.' => 'done',
            $statusLine === 'Safe to archive this session.' => 'safe to archive',
            str_starts_with($statusLine, 'Waiting on Andres:') || StatusLine::is_waiting_on_andres($statusLine) => 'waiting on andres',
            str_starts_with($statusLine, 'Waiting on other work:') => 'waiting on other work',
            str_starts_with($statusLine, 'Continue in this session:') => 'continue here',
            str_starts_with($statusLine, 'Continue in a different session:') => 'continue elsewhere',
            default => null,
        };
    }

    /** Appends one recorded state line (goal, task, state or now) to the conversation's history. */
    public static function record_event(string $agent, string $conversationId, string $kind, string $value, ?int $at = null): void
    {
        self::require_key($agent, $conversationId);
        if (!in_array($kind, self::EVENT_KINDS, true) || $value === '') {
            throw new \InvalidArgumentException('A ledger event needs a kind of ' . implode(', ', self::EVENT_KINDS) . ' and a value');
        }

        self::db()->prepare('INSERT INTO ledger_events (agent, conversation_id, kind, value, at) VALUES (?, ?, ?, ?, ?)')
            ->execute([$agent, $conversationId, $kind, $value, $at ?? time()]);
    }

    /**
     * @return list<array{id: int, agent: string, conversation_id: string, kind: string, value: string, at: int}> oldest first
     */
    public static function events(string $agent, string $conversationId, int $limit = 200): array
    {
        $stmt = self::db()->prepare('SELECT id, agent, conversation_id, kind, value, at FROM ledger_events WHERE agent = ? AND conversation_id = ? ORDER BY id ASC LIMIT ' . max(1, min(self::MAX_LIMIT, $limit)));
        $stmt->execute([$agent, $conversationId]);

        return array_map(
            static fn (array $row): array => ['id' => (int)$row['id'], 'agent' => (string)$row['agent'], 'conversation_id' => (string)$row['conversation_id'], 'kind' => (string)$row['kind'], 'value' => (string)$row['value'], 'at' => (int)$row['at']],
            $stmt->fetchAll(\PDO::FETCH_ASSOC),
        );
    }

    /**
     * Replaces what the conversation's history shows it produced. False, with
     * nothing written, when the conversation has no ledger row.
     *
     * @param array<string, mixed> $results final_message, commits, prs, tests, dibs, source_entries
     */
    public static function write_results(string $agent, string $conversationId, array $results, ?int $now = null): bool
    {
        self::require_key($agent, $conversationId);
        if (self::read($agent, $conversationId) === null) {
            return false;
        }

        $json = static fn (string $key): string => json_encode(array_values((array)($results[$key] ?? [])), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $final = $results['final_message'] ?? null;
        self::db()->prepare('INSERT INTO ledger_results (agent, conversation_id, final_message, commits, prs, tests, dibs, source_entries, extracted_at)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            . ' ON CONFLICT (agent, conversation_id) DO UPDATE SET final_message = excluded.final_message, commits = excluded.commits, prs = excluded.prs,'
            . ' tests = excluded.tests, dibs = excluded.dibs, source_entries = excluded.source_entries, extracted_at = excluded.extracted_at')
            ->execute([$agent, $conversationId, is_string($final) ? $final : null, $json('commits'), $json('prs'), $json('tests'), $json('dibs'), (int)($results['source_entries'] ?? 0), $now ?? time()]);

        return true;
    }

    /** @return array{final_message: ?string, commits: list<array<string, mixed>>, prs: list<string>, tests: list<array<string, mixed>>, dibs: list<array<string, mixed>>, source_entries: int, extracted_at: int}|null */
    public static function results(string $agent, string $conversationId): ?array
    {
        $stmt = self::db()->prepare('SELECT * FROM ledger_results WHERE agent = ? AND conversation_id = ?');
        $stmt->execute([$agent, $conversationId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        $list = static function (mixed $json): array {
            $decoded = is_string($json) ? json_decode($json, true) : null;

            return is_array($decoded) ? array_values($decoded) : [];
        };

        return [
            'final_message' => $row['final_message'] === null ? null : (string)$row['final_message'],
            'commits' => $list($row['commits']),
            'prs' => $list($row['prs']),
            'tests' => $list($row['tests']),
            'dibs' => $list($row['dibs']),
            'source_entries' => (int)$row['source_entries'],
            'extracted_at' => (int)$row['extracted_at'],
        ];
    }

    public static function set_end_state(string $agent, string $conversationId, string $endState): bool
    {
        self::require_key($agent, $conversationId);
        $stmt = self::db()->prepare('UPDATE launch_ledger SET end_state = ? WHERE agent = ? AND conversation_id = ?');
        $stmt->execute([$endState, $agent, $conversationId]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Records why the conversation was archived over the archive guard. Not an
     * upsert field: only an approved archive writes it, never a sidecar mirror.
     * False, with nothing written, when the conversation has no row.
     */
    public static function set_force_archive_reason(string $agent, string $conversationId, string $reason, ?int $now = null): bool
    {
        self::require_key($agent, $conversationId);
        $stmt = self::db()->prepare('UPDATE launch_ledger SET force_archive_reason = ?, force_archived_at = ? WHERE agent = ? AND conversation_id = ?');
        $stmt->execute([trim($reason), $now ?? time(), $agent, $conversationId]);

        return $stmt->rowCount() > 0;
    }

    /** The newest `task` event whose value is a positive integer, or null. */
    public static function newest_task_event_id(string $agent, string $conversationId): ?int
    {
        $stmt = self::db()->prepare("SELECT value FROM ledger_events WHERE agent = ? AND conversation_id = ? AND kind = 'task' ORDER BY id DESC");
        $stmt->execute([$agent, $conversationId]);
        foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $value) {
            if (is_string($value) && preg_match('/\A[1-9][0-9]{0,9}\z/', $value) === 1) {
                return (int)$value;
            }
        }

        return null;
    }

    /**
     * Inserts the row or merges into it. A null field never clears a stored
     * value: callers mirror partial writes (a sidecar written before its
     * conversation id or model is known) and must not erase what an earlier
     * write recorded. launcher and launcher_id are first-wins as a pair: a later
     * resume by someone else must not rewrite who launched the conversation, and
     * a launcher_id is only taken together with the launcher it belongs to.
     *
     * @param array<string, mixed> $fields
     */
    public static function upsert(string $agent, string $conversationId, array $fields, ?int $now = null): void
    {
        self::require_key($agent, $conversationId);
        $values = self::encode_fields($fields);
        $now ??= time();

        $columns = array_keys($values);
        $insertColumns = array_merge(['agent', 'conversation_id'], $columns, ['first_seen_at', 'last_seen_at']);
        $placeholders = array_map(static fn (string $c): string => ':' . $c, $insertColumns);
        $updates = array_map(
            static fn (string $c): string => match ($c) {
                'launcher' => 'launcher = COALESCE(launcher, excluded.launcher)',
                'launcher_id' => 'launcher_id = CASE WHEN launcher IS NULL THEN excluded.launcher_id ELSE launcher_id END',
                default => "{$c} = COALESCE(excluded.{$c}, {$c})",
            },
            $columns,
        );
        $updates[] = 'last_seen_at = excluded.last_seen_at';

        $sql = 'INSERT INTO launch_ledger (' . implode(', ', $insertColumns) . ') VALUES (' . implode(', ', $placeholders) . ')'
            . ' ON CONFLICT (agent, conversation_id) DO UPDATE SET ' . implode(', ', $updates);

        $params = [':agent' => $agent, ':conversation_id' => $conversationId, ':first_seen_at' => $now, ':last_seen_at' => $now];
        foreach ($values as $column => $value) {
            $params[':' . $column] = $value;
        }

        self::db()->prepare($sql)->execute($params);
    }

    /** False when the conversation has no row; nothing is created then. */
    public static function mark_archived(string $agent, string $conversationId, string $reason, ?int $now = null): bool
    {
        self::require_key($agent, $conversationId);
        if (trim($reason) === '') {
            throw new \InvalidArgumentException('An archive reason is required');
        }

        $stmt = self::db()->prepare('UPDATE launch_ledger SET archived_at = :at, end_reason = :reason WHERE agent = :agent AND conversation_id = :id');
        $stmt->execute([':at' => $now ?? time(), ':reason' => $reason, ':agent' => $agent, ':id' => $conversationId]);

        return $stmt->rowCount() > 0;
    }

    /** A resumed conversation is live again. False when it has no row. */
    public static function clear_archived(string $agent, string $conversationId): bool
    {
        self::require_key($agent, $conversationId);
        $stmt = self::db()->prepare('UPDATE launch_ledger SET archived_at = NULL, end_reason = NULL WHERE agent = :agent AND conversation_id = :id');
        $stmt->execute([':agent' => $agent, ':id' => $conversationId]);
        if ($stmt->rowCount() > 0) {
            self::db()->prepare('DELETE FROM retention_approvals WHERE agent = ? AND conversation_id = ?')->execute([$agent, $conversationId]);
        }

        return $stmt->rowCount() > 0;
    }

    /** @return array<string, mixed>|null */
    public static function read(string $agent, string $conversationId): ?array
    {
        $stmt = self::db()->prepare('SELECT * FROM launch_ledger WHERE agent = ? AND conversation_id = ?');
        $stmt->execute([$agent, $conversationId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return is_array($row) ? self::decode_row($row) : null;
    }

    /**
     * Every agent's row for one conversation id.
     *
     * @return list<array<string, mixed>>
     */
    public static function find(string $conversationId): array
    {
        $stmt = self::db()->prepare('SELECT * FROM launch_ledger WHERE conversation_id = ? ORDER BY agent');
        $stmt->execute([$conversationId]);

        return array_map(self::decode_row(...), $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * Every row recorded under a session name, newest first: a name can serve
     * several conversations as the conversation id is replaced.
     *
     * @return list<array<string, mixed>>
     */
    public static function find_by_session_name(string $sessionName): array
    {
        if ($sessionName === '') {
            return [];
        }

        $stmt = self::db()->prepare('SELECT * FROM launch_ledger WHERE session_name = ? ORDER BY last_seen_at DESC, conversation_id ASC');
        $stmt->execute([$sessionName]);

        return array_map(self::decode_row(...), $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * @param array<string, mixed> $filters agent, task_id, workdir, archived, since
     * @return list<array<string, mixed>>
     */
    public static function list(array $filters = [], int $limit = 100): array
    {
        $unknown = array_diff(array_keys($filters), self::FILTERS);
        if ($unknown !== []) {
            throw new \InvalidArgumentException('Unknown ledger filter: ' . implode(', ', $unknown));
        }

        $where = [];
        $params = [];
        if (isset($filters['agent'])) {
            $where[] = 'agent = :agent';
            $params[':agent'] = (string)$filters['agent'];
        }
        if (isset($filters['task_id'])) {
            $where[] = 'task_id = :task_id';
            $params[':task_id'] = (int)$filters['task_id'];
        }
        if (isset($filters['workdir'])) {
            $where[] = 'workdir = :workdir';
            $params[':workdir'] = (string)$filters['workdir'];
        }
        if (isset($filters['archived'])) {
            $where[] = $filters['archived'] ? 'archived_at IS NOT NULL' : 'archived_at IS NULL';
        }
        if (isset($filters['since'])) {
            $where[] = 'last_seen_at >= :since';
            $params[':since'] = (int)$filters['since'];
        }

        $limit = max(1, min(self::MAX_LIMIT, $limit));
        $sql = 'SELECT * FROM launch_ledger' . ($where !== [] ? ' WHERE ' . implode(' AND ', $where) : '')
            . ' ORDER BY last_seen_at DESC, conversation_id ASC LIMIT ' . $limit;
        $stmt = self::db()->prepare($sql);
        $stmt->execute($params);

        return array_map(self::decode_row(...), $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * Every row, uncapped, for read-time joins that must see the whole ledger
     * (successors and helpers of a conversation can lie outside any window).
     *
     * @return list<array<string, mixed>>
     */
    public static function all(): array
    {
        $rows = self::db()->query('SELECT * FROM launch_ledger ORDER BY last_seen_at DESC, agent ASC, conversation_id ASC')->fetchAll(\PDO::FETCH_ASSOC);

        return array_map(self::decode_row(...), $rows);
    }

    /**
     * Per conversation: the newest `task` event value, the newest `state` value
     * and time, and the time of the state before it (null when absent).
     *
     * @return array<string, array{task: ?string, state: ?string, state_at: ?int, previous_state_at: ?int}> keyed "agent\0conversation_id"
     */
    public static function event_summary(): array
    {
        $rows = self::db()->query("SELECT agent, conversation_id, kind, value, at FROM ledger_events WHERE kind IN ('task', 'state') ORDER BY id DESC")->fetchAll(\PDO::FETCH_ASSOC);
        $out = [];
        foreach ($rows as $row) {
            $key = $row['agent'] . "\0" . $row['conversation_id'];
            $out[$key] ??= ['task' => null, 'state' => null, 'state_at' => null, 'previous_state_at' => null];
            if ($row['kind'] === 'task') {
                $out[$key]['task'] ??= (string)$row['value'];
            } elseif ($out[$key]['state'] === null) {
                $out[$key]['state'] = (string)$row['value'];
                $out[$key]['state_at'] = (int)$row['at'];
            } elseif ($out[$key]['previous_state_at'] === null) {
                $out[$key]['previous_state_at'] = (int)$row['at'];
            }
        }

        return $out;
    }

    private static function require_key(string $agent, string $conversationId): void
    {
        if ($agent === '' || $conversationId === '') {
            throw new \InvalidArgumentException('A ledger row needs an agent and a conversation id');
        }
    }

    /**
     * @param array<string, mixed> $fields
     * @return array<string, int|string|null>
     */
    private static function encode_fields(array $fields): array
    {
        $values = [];
        foreach ($fields as $key => $value) {
            if (in_array($key, self::TEXT_FIELDS, true)) {
                $values[$key] = $value === null ? null : (string)$value;
            } elseif ($key === 'task_id') {
                $values[$key] = $value === null ? null : (int)$value;
            } elseif ($key === 'parent') {
                $values[$key] = $value === null ? null : json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            } elseif ($key === 'tags') {
                $values[$key] = $value === null ? null : json_encode(array_values(array_map('strval', (array)$value)), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            } else {
                throw new \InvalidArgumentException('Unknown ledger field: ' . $key);
            }
        }

        return $values;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function decode_row(array $row): array
    {
        foreach (['task_id', 'first_seen_at', 'last_seen_at', 'archived_at', 'pinned_at', 'force_archived_at'] as $column) {
            $row[$column] = $row[$column] !== null ? (int)$row[$column] : null;
        }
        $parent = is_string($row['parent']) ? json_decode($row['parent'], true) : null;
        $row['parent'] = is_array($parent) ? $parent : null;
        $tags = is_string($row['tags']) ? json_decode($row['tags'], true) : null;
        $row['tags'] = is_array($tags) ? array_values(array_map('strval', $tags)) : [];

        return $row;
    }
}
