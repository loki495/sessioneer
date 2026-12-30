<?php

declare(strict_types=1);

namespace HostAgent\Stores;

use HostAgent\Lifecycle\ArchiveLifecycle;
use HostAgent\Services\Config;
use HostAgent\SessionFlow\AutoWake;

/**
 * Per-session metadata (workdir, spawned_at, agent_session_id) that
 * doesn't live anywhere tmux itself tracks - one row per app-spawned
 * session in the `sidecars` table of Config::sessions_sqlite_path()
 * (tmpfs, wiped on reboot - see that method's own docblock). Only ever
 * set for sessions this app created (see SessionService::create_agent_session()) -
 * a bare/manually-attached session has no sidecar.
 *
 * Backed by plain JSON files (one per session, plus separate .status.json/
 * .pending-tool.json siblings for SessionStatusStore/PendingToolStore)
 * until a migration to SQLite, which fixed a real read-modify-write
 * race (SessionStatusStore::update_status() specifically) with a proper
 * atomic UPDATE instead. The migration shipped
 * with a lazy legacy-JSON-file importer for a live, no-downtime cutover;
 * removed once every real session on this machine had migrated - this store is SQLite-only now,
 * no file fallback.
 */
class SidecarStore
{
    /** Archive reasons after which the session's plan is checked for a next owner (not a runtime switch or a failed spawn). */
    private const STALL_CHECK_REASONS = ['killed', 'reaped (idle)', 'session gone'];

    private static function db(): \PDO
    {
        $pdo = SqliteDb::connect(Config::sessions_sqlite_path(), SqliteDb::sessions_schema());
        SqliteDb::add_column_if_missing($pdo, 'sidecars', 'agent', 'TEXT');
        SqliteDb::add_column_if_missing($pdo, 'sidecars', 'runtime', 'TEXT');
        SqliteDb::add_column_if_missing($pdo, 'sidecars', 'title', 'TEXT');
        // Added for multi-account support - the Claude
        // Code profile name (see Config::claude_profile_config()) this
        // session was spawned under, or NULL for a pre-profile row/the
        // default account. A profile name, not a resolved config_dir, so
        // this stays correct if agents.php's own entry for it changes later.
        SqliteDb::add_column_if_missing($pdo, 'sidecars', 'profile', 'TEXT');
        // Added after the table's first schema - CREATE TABLE IF NOT EXISTS
        // never adds a column to a table that already exists. Same
        // add-alongside approach as the agent/runtime/title columns above.
        SqliteDb::add_column_if_missing($pdo, 'sidecars', 'agent_session_id', 'TEXT');
        SqliteDb::add_column_if_missing($pdo, 'sidecars', 'spawned_by_app', 'INTEGER');
        SqliteDb::add_column_if_missing($pdo, 'sidecars', 'custom_title', 'TEXT');
        SqliteDb::add_column_if_missing($pdo, 'sidecars', 'no_tools', 'INTEGER');
        SqliteDb::add_column_if_missing($pdo, 'sidecars', 'effort', 'TEXT');
        SqliteDb::add_column_if_missing($pdo, 'sidecars', 'allowed_tools', 'TEXT');
        SqliteDb::add_column_if_missing($pdo, 'sidecars', 'disallowed_tools', 'TEXT');
        SqliteDb::add_column_if_missing($pdo, 'sidecars', 'starred', 'INTEGER');
        SqliteDb::add_column_if_missing($pdo, 'sidecars', 'pinned', 'INTEGER');
        SqliteDb::add_column_if_missing($pdo, 'sidecars', 'rotated_from', 'TEXT');
        SqliteDb::add_column_if_missing($pdo, 'sidecars', 'rotated_to', 'TEXT');
        SqliteDb::add_column_if_missing($pdo, 'sidecars', 'rotation_closed_at', 'INTEGER');
        SqliteDb::add_column_if_missing($pdo, 'sidecars', 'spawned_by', 'TEXT');
        SqliteDb::add_column_if_missing($pdo, 'sidecars', 'waiting_on', 'TEXT');
        SqliteDb::add_column_if_missing($pdo, 'sidecars', 'tags', 'TEXT');
        SqliteDb::add_column_if_missing($pdo, 'sidecars', 'model', 'TEXT');
        SqliteDb::add_column_if_missing($pdo, 'sidecars', 'task_id', 'INTEGER');
        SqliteDb::add_column_if_missing($pdo, 'sidecars', 'launcher', 'TEXT');
        SqliteDb::add_column_if_missing($pdo, 'sidecars', 'launcher_id', 'TEXT');
        SqliteDb::add_column_if_missing($pdo, 'sidecars', 'no_task_reason', 'TEXT');
        SqliteDb::add_column_if_missing($pdo, 'sidecars', 'finish_requested_at', 'INTEGER');
        SqliteDb::add_column_if_missing($pdo, 'sidecars', 'finish_conversation_id', 'TEXT');
        SqliteDb::add_column_if_missing($pdo, 'sidecars', 'kept_at', 'INTEGER');
        $pdo->exec('CREATE TABLE IF NOT EXISTS launch_ancestry (agent TEXT NOT NULL, conversation_id TEXT NOT NULL, parent TEXT NOT NULL, PRIMARY KEY (agent, conversation_id))');

        return $pdo;
    }

    /**
     * Makes sure the `sidecars` table exists WITH every migrated column.
     * Another store that queries `sidecars` directly (a join, a subquery) must
     * call this first: on a fresh database only this store adds the columns
     * beyond the base schema, so such a query can otherwise hit "no such
     * column" whenever it happens to run before any SidecarStore method.
     */
    public static function ensure_schema(): void
    {
        self::db();
    }

    /**
     * @return array{workdir:?string, spawned_at:?int, agent_session_id?:?string, spawned_by_app?:bool, agent?:?string, runtime?:?string, title?:?string, profile?:?string, no_tools?:bool, effort?:?string, model?:?string, allowed_tools?:?string, disallowed_tools?:?string, rotated_from?:?string, rotated_to?:?string, rotation_closed_at?:?int, spawned_by?:array{agent:string, profile:?string, agent_session_id:string, name:string}|null, waiting_on?:list<array{name:string, since:int}>, tags:list<string>, task_id:?int, launcher:?string, launcher_id:?string, no_task_reason:?string, finish_requested_at:?int, finish_conversation_id:?string, kept_at:?int, starred:bool, pinned:bool}|null
     */
    public static function read_sidecar(string $sessionName): ?array
    {
        $stmt = self::db()->prepare('SELECT workdir, spawned_at, agent_session_id, spawned_by_app, agent, runtime, title, profile, no_tools, effort, allowed_tools, disallowed_tools, rotated_from, rotated_to, rotation_closed_at, spawned_by, waiting_on, tags, model, starred, pinned, task_id, launcher, launcher_id, no_task_reason, finish_requested_at, finish_conversation_id, kept_at FROM sidecars WHERE session_name = ?');
        $stmt->execute([$sessionName]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        if ($row !== false) {
            return [
                'workdir' => $row['workdir'],
                'spawned_at' => $row['spawned_at'] !== null ? (int)$row['spawned_at'] : null,
                'agent_session_id' => $row['agent_session_id'],
                // Genuinely null (key absent), not coerced to false, when
                // never written - callers like session_start.php's hook
                // rely on `$existingSidecar['spawned_by_app'] ?? <default>`
                // falling through when a sidecar was written without this
                // key at all (coercing to false here
                // would make that ?? see an already-"set" value and never fall
                // through to the hook's own SESSIONEER_SESSION_NAME-based default).
                'spawned_by_app' => $row['spawned_by_app'] !== null ? (bool)$row['spawned_by_app'] : null,
                // Added for multi-agent support - a row written before this
                // column existed reads back null here (add_column_if_missing()
                // never backfills existing rows), which every real caller
                // treats as "claude" (the only agent that existed before
                // this column did), same convention as write_sidecar()'s
                // own default below.
                'agent' => $row['agent'],
                // Added for the headless runtime - a
                // row written before this column existed reads back null,
                // which callers treating a missing runtime as "tmux" rely
                // on (every sidecar predating headless support is a tmux
                // session).
                'runtime' => $row['runtime'],
                // The agent-visible title, populated by the headless sync
                // (sessioneer_headless_sync()) from the serve session's own title;
                // null for pre-headless rows, so callers fall back to a
                // workdir basename.
                'title' => $row['title'],
                // Added for multi-account support. NULL
                // for any row written before this column existed, or for a
                // session spawned under the default account - callers
                // treat a null profile as "use Config's own defaults",
                // same convention runtime/title already use.
                'profile' => $row['profile'],
                'no_tools' => (bool)$row['no_tools'],
                'effort' => $row['effort'],
                'allowed_tools' => $row['allowed_tools'],
                'disallowed_tools' => $row['disallowed_tools'],
                'rotated_from' => $row['rotated_from'],
                'rotated_to' => $row['rotated_to'],
                'rotation_closed_at' => $row['rotation_closed_at'] !== null ? (int)$row['rotation_closed_at'] : null,
                'spawned_by' => self::parent_of($row),
                'waiting_on' => self::decode_waiting($row['waiting_on']),
                'tags' => self::decode_tags($row['tags']),
                'model' => $row['model'],
                'task_id' => $row['task_id'] !== null ? (int)$row['task_id'] : null,
                'launcher' => $row['launcher'],
                'launcher_id' => $row['launcher_id'],
                'no_task_reason' => $row['no_task_reason'],
                'finish_requested_at' => $row['finish_requested_at'] !== null ? (int)$row['finish_requested_at'] : null,
                'finish_conversation_id' => $row['finish_conversation_id'],
                'kept_at' => $row['kept_at'] !== null ? (int)$row['kept_at'] : null,
                'starred' => $row['starred'] !== null,
                // Its own column, like starred: a pinned session is left alone by every
                // automatic reaper (the 12h idle cleanup and the rotation reaper).
                'pinned' => $row['pinned'] !== null,
            ];
        }

        return null;
    }

    /**
     * $data['agent'] defaults to 'claude' when omitted entirely (not
     * array_key_exists-preserved the way spawned_by_app is) - every real
     * caller as of this column's introduction either knows its own agent
     * explicitly (SessionLifecycleService) or reads-and-re-passes the
     * existing sidecar's own agent field to preserve it across a partial
     * update (session_start.php, self_heal_agent_session_id() - same
     * established pattern those already use for workdir/spawned_at). This
     * default only matters for a caller that genuinely never mentions
     * agent at all, which today means "it's a Claude Code sidecar" - the
     * only kind that existed before AgentAdapter did.
     */
    public static function write_sidecar(string $sessionName, array $data): void
    {
        $previous = self::ledger_identity($sessionName);
        $stmt = self::db()->prepare(
            'INSERT INTO sidecars (session_name, workdir, spawned_at, agent_session_id, spawned_by_app, agent, runtime, title, profile)
             VALUES (:session_name, :workdir, :spawned_at, :agent_session_id, :spawned_by_app, :agent, :runtime, :title, :profile)
             ON CONFLICT(session_name) DO UPDATE SET
                workdir = excluded.workdir,
                spawned_at = excluded.spawned_at,
                agent_session_id = excluded.agent_session_id,
                spawned_by_app = excluded.spawned_by_app,
                agent = excluded.agent,
                runtime = excluded.runtime,
                title = excluded.title,
                profile = excluded.profile'
        );

        if (array_key_exists('spawned_by', $data)) {
            $updateParent = self::db()->prepare('UPDATE sidecars SET spawned_by = ? WHERE session_name = ?');
            // The row may be new, so apply this after the upsert below.
        }
        $stmt->execute([
            ':session_name' => $sessionName,
            ':workdir' => $data['workdir'] ?? null,
            ':spawned_at' => $data['spawned_at'] ?? null,
            ':agent_session_id' => $data['agent_session_id'] ?? null,
            // NULL, not 0, when the key is genuinely absent - see
            // read_sidecar()'s own comment on why this three-state
            // (true/false/absent) distinction matters to callers.
            ':spawned_by_app' => array_key_exists('spawned_by_app', $data) ? (!empty($data['spawned_by_app']) ? 1 : 0) : null,
            ':agent' => $data['agent'] ?? 'claude',
            // Bare NULL when the key is absent - callers reading it back as
            // null (see read_sidecar()) treat that as "tmux", which is the
            // only runtime every pre-headless sidecar belongs to.
            ':runtime' => $data['runtime'] ?? null,
            ':title' => $data['title'] ?? null,
            ':profile' => $data['profile'] ?? null,
        ]);
        if (isset($updateParent)) {
            $updateParent->execute([$data['spawned_by'] !== null ? json_encode($data['spawned_by']) : null, $sessionName]);
        }
        if (array_key_exists('task_id', $data)) {
            self::db()->prepare('UPDATE sidecars SET task_id = ? WHERE session_name = ?')->execute([$data['task_id'] !== null ? (int)$data['task_id'] : null, $sessionName]);
        }
        self::mirror_to_ledger($sessionName, $previous);
    }

    /** @param list<string> $tags */
    public static function set_tags(string $sessionName, array $tags): void
    {
        self::db()->prepare('UPDATE sidecars SET tags = ? WHERE session_name = ?')->execute([json_encode($tags), $sessionName]);
        self::mirror_to_ledger($sessionName);
    }

    /**
     * @param list<string> $tags
     * @return list<string>
     */
    public static function edit_tags(string $sessionName, string $mode, array $tags): array
    {
        $pdo = self::db();
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $stmt = $pdo->prepare('SELECT tags FROM sidecars WHERE session_name = ?');
            $stmt->execute([$sessionName]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            if ($row === false) throw new \InvalidArgumentException('Session not found');
            $result = \HostAgent\Services\TagService::apply(self::decode_tags($row['tags']), $mode, $tags);
            $pdo->prepare('UPDATE sidecars SET tags = ? WHERE session_name = ?')->execute([json_encode($result), $sessionName]);
            $pdo->exec('COMMIT');
        } catch (\Throwable $e) {
            $pdo->exec('ROLLBACK');
            throw $e;
        }
        self::mirror_to_ledger($sessionName);

        return $result;
    }

    public static function set_task_id(string $sessionName, ?int $taskId): void
    {
        $stmt = self::db()->prepare('UPDATE sidecars SET task_id = ? WHERE session_name = ?');
        $stmt->execute([$taskId, $sessionName]);
        self::mirror_to_ledger($sessionName);
    }

    /**
     * Records who launched the session. Own columns, first launcher wins, so a
     * resume or a sidecar rewrite never replaces the original launcher.
     */
    public static function set_launcher(string $sessionName, string $kind, ?string $id): void
    {
        $stmt = self::db()->prepare('UPDATE sidecars SET launcher = ?, launcher_id = ? WHERE session_name = ? AND launcher IS NULL');
        $stmt->execute([$kind, $id, $sessionName]);
        self::mirror_to_ledger($sessionName);
    }

    public static function set_no_task_reason(string $sessionName, ?string $reason): void
    {
        $stmt = self::db()->prepare('UPDATE sidecars SET no_task_reason = ? WHERE session_name = ?');
        $stmt->execute([$reason, $sessionName]);
        self::mirror_to_ledger($sessionName);
    }

    /**
     * Asks the archive lifecycle tick to archive the session once it is idle; null withdraws the request.
     * The conversation it was asked for is kept with it: after a /clear or a rebind the request no longer applies.
     * Its own columns, so a sidecar rewrite keeps them.
     */
    public static function set_finish_requested(string $sessionName, ?int $at, ?string $conversationId = null): void
    {
        self::db()->prepare('UPDATE sidecars SET finish_requested_at = ?, finish_conversation_id = ? WHERE session_name = ?')
            ->execute([$at, $at === null ? null : $conversationId, $sessionName]);
    }

    /** Marks the session as kept for its next job (`sessioneer --finish --keep`); null clears it. */
    public static function set_kept(string $sessionName, ?int $at): void
    {
        self::db()->prepare('UPDATE sidecars SET kept_at = ? WHERE session_name = ?')->execute([$at, $sessionName]);
    }

    /**
     * New work reached the session: a finish request or keep no longer holds, and the idle prefix --keep put on its
     * title goes. Called by SessionStatusStore when a turn starts.
     */
    public static function withdraw_finish(string $sessionName): void
    {
        $db = self::db();
        $stmt = $db->prepare('SELECT finish_requested_at, kept_at, custom_title FROM sidecars WHERE session_name = ?');
        $stmt->execute([$sessionName]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($row === false || ($row['finish_requested_at'] === null && $row['kept_at'] === null && !str_starts_with((string)$row['custom_title'], ArchiveLifecycle::IDLE_PREFIX))) {
            return;
        }
        $db->prepare('UPDATE sidecars SET finish_requested_at = NULL, finish_conversation_id = NULL, kept_at = NULL WHERE session_name = ?')->execute([$sessionName]);
        $title = (string)$row['custom_title'];
        if (str_starts_with($title, ArchiveLifecycle::IDLE_PREFIX)) {
            self::set_custom_title($sessionName, substr($title, strlen(ArchiveLifecycle::IDLE_PREFIX)));
        }
    }

    /** @return list<array{session_name: string, finish_requested_at: int, finish_conversation_id: ?string}> oldest request first */
    public static function list_finish_requested(): array
    {
        $rows = self::db()->query('SELECT session_name, finish_requested_at, finish_conversation_id FROM sidecars WHERE finish_requested_at IS NOT NULL ORDER BY finish_requested_at, session_name')->fetchAll(\PDO::FETCH_ASSOC);

        return array_map(static fn (array $r): array => [
            'session_name' => (string)$r['session_name'],
            'finish_requested_at' => (int)$r['finish_requested_at'],
            'finish_conversation_id' => is_string($r['finish_conversation_id']) ? $r['finish_conversation_id'] : null,
        ], $rows);
    }

    /** @return list<array{name: string, task_id: ?int, conversation_id: ?string, finish_requested_at: ?int, kept_at: ?int}> every tracked session, by name */
    public static function task_bindings(): array
    {
        $rows = self::db()->query('SELECT session_name, task_id, agent_session_id, finish_requested_at, kept_at FROM sidecars ORDER BY session_name')->fetchAll(\PDO::FETCH_ASSOC);

        return array_map(static fn (array $r): array => [
            'name' => (string)$r['session_name'],
            'task_id' => $r['task_id'] !== null ? (int)$r['task_id'] : null,
            'conversation_id' => is_string($r['agent_session_id']) && $r['agent_session_id'] !== '' ? $r['agent_session_id'] : null,
            'finish_requested_at' => $r['finish_requested_at'] !== null ? (int)$r['finish_requested_at'] : null,
            'kept_at' => $r['kept_at'] !== null ? (int)$r['kept_at'] : null,
        ], $rows);
    }

    /** @return array<string, int|null> */
    public static function tasks_by_session(): array
    {
        $rows = self::db()->query('SELECT session_name, task_id FROM sidecars')->fetchAll(\PDO::FETCH_KEY_PAIR);
        return array_map(static fn ($id) => $id === null ? null : (int)$id, $rows);
    }

    /** @return array<string, list<string>> */
    public static function tags_by_session(): array
    {
        $rows = self::db()->query('SELECT session_name, tags FROM sidecars')->fetchAll(\PDO::FETCH_KEY_PAIR);
        return array_map([self::class, 'decode_tags'], $rows);
    }

    /** @return list<string> */
    private static function decode_tags(mixed $value): array
    {
        $tags = is_string($value) ? json_decode($value, true) : null;
        return is_array($tags) ? array_values(array_filter($tags, 'is_string')) : [];
    }

    /**
     * The user's own name for each session, keyed by session name. Kept in its
     * own column so the sync that rewrites a sidecar's agent-supplied title
     * (write_sidecar()) never loses it.
     *
     * @return array<string, string>
     */
    public static function custom_titles(): array
    {
        $rows = self::db()->query("SELECT session_name, custom_title FROM sidecars WHERE custom_title IS NOT NULL AND custom_title != ''")->fetchAll(\PDO::FETCH_KEY_PAIR);

        return array_map('strval', $rows);
    }

    /** Own column, not part of write_sidecar(), so the headless sync that rewrites a sidecar never drops it. */
    public static function set_no_tools(string $sessionName): void
    {
        self::db()->prepare('UPDATE sidecars SET no_tools = 1 WHERE session_name = ?')->execute([$sessionName]);
    }

    /** Own columns for the same reason as no_tools: a dormant respawn must re-apply the session's tool rules. */
    public static function set_tool_rules(string $sessionName, ?string $allowed, ?string $disallowed): void
    {
        self::db()->prepare('UPDATE sidecars SET allowed_tools = ?, disallowed_tools = ? WHERE session_name = ?')->execute([$allowed, $disallowed, $sessionName]);
    }

    /** Own column for the same reason as no_tools: the effort a dormant respawn must re-apply. */
    public static function set_effort(string $sessionName, ?string $effort): void
    {
        self::db()->prepare('UPDATE sidecars SET effort = ? WHERE session_name = ?')->execute([$effort, $sessionName]);
        self::mirror_to_ledger($sessionName);
    }

    /** The model a Claude process is (re)started with; null means the account's default. */
    public static function set_model(string $sessionName, ?string $model): void
    {
        self::db()->prepare('UPDATE sidecars SET model = ? WHERE session_name = ?')->execute([$model, $sessionName]);
        self::mirror_to_ledger($sessionName);
    }

    /** Own columns for the same reason as no_tools: the headless sync that rewrites a sidecar keeps the rotation link. */
    public static function set_rotation(string $sessionName, ?string $from, ?string $to): void
    {
        self::db()->prepare('UPDATE sidecars SET rotated_from = COALESCE(?, rotated_from), rotated_to = COALESCE(?, rotated_to), rotation_closed_at = CASE WHEN ? IS NULL THEN rotation_closed_at END WHERE session_name = ?')->execute([$from, $to, $to, $sessionName]);
        self::mirror_to_ledger($sessionName);
    }

    /** The session that was rotated from $name (its `rotated_from`), or null. */
    public static function rotation_successor(string $name): ?string
    {
        $stmt = self::db()->prepare('SELECT session_name FROM sidecars WHERE rotated_from = ? LIMIT 1');
        $stmt->execute([$name]);
        $found = $stmt->fetchColumn();

        return is_string($found) ? $found : null;
    }

    /** Marks a rotation finished (source archived or gone) so the reaper stops visiting it; a later rotate of the source reopens it. */
    public static function close_rotation(string $source, int $now): void
    {
        self::db()->prepare('UPDATE sidecars SET rotation_closed_at = ? WHERE session_name = ?')->execute([$now, $source]);
    }

    /**
     * Sources rotated to a receiver whose rotation is not yet closed.
     *
     * @return list<array{session_name: string, rotated_to: string, agent: ?string, agent_session_id: ?string}>
     */
    public static function list_open_rotations(): array
    {
        /** @var list<array{session_name: string, rotated_to: string, agent: ?string, agent_session_id: ?string}> */
        return self::db()->query("SELECT session_name, rotated_to, agent, agent_session_id FROM sidecars WHERE rotated_to IS NOT NULL AND rotated_to != '' AND rotation_closed_at IS NULL")->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** Null or empty clears the name. False when no such session is tracked. */
    public static function set_custom_title(string $sessionName, ?string $title): bool
    {
        $stmt = self::db()->prepare('UPDATE sidecars SET custom_title = :title WHERE session_name = :name');
        $stmt->execute([':title' => $title === '' ? null : $title, ':name' => $sessionName]);
        $changed = $stmt->rowCount() > 0;
        self::mirror_to_ledger($sessionName);

        return $changed;
    }

    /**
     * Own column like custom_title, so the sync that rewrites a sidecar keeps the star.
     *
     * @return array<string, true>
     */
    public static function starred_names(): array
    {
        $names = self::db()->query('SELECT session_name FROM sidecars WHERE starred = 1')->fetchAll(\PDO::FETCH_COLUMN);

        return array_fill_keys(array_map('strval', $names), true);
    }

    /** False when no such session is tracked. */
    public static function set_starred(string $sessionName, bool $starred): bool
    {
        $stmt = self::db()->prepare('UPDATE sidecars SET starred = :s WHERE session_name = :name');
        $stmt->execute([':s' => $starred ? 1 : null, ':name' => $sessionName]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Own column like starred, so the sync that rewrites a sidecar keeps the pin.
     *
     * @return array<string, true>
     */
    public static function pinned_names(): array
    {
        $names = self::db()->query('SELECT session_name FROM sidecars WHERE pinned = 1')->fetchAll(\PDO::FETCH_COLUMN);

        return array_fill_keys(array_map('strval', $names), true);
    }

    /** False when no such session is tracked. */
    public static function set_pinned(string $sessionName, bool $pinned): bool
    {
        $stmt = self::db()->prepare('UPDATE sidecars SET pinned = :p WHERE session_name = :name');
        $stmt->execute([':p' => $pinned ? 1 : null, ':name' => $sessionName]);
        if ($stmt->rowCount() === 0) return false;
        try {
            $row = self::read_sidecar($sessionName);
            if (!empty($row['agent_session_id'])) {
                LaunchLedgerStore::set_pinned((string)($row['agent'] ?? 'claude'), $row['agent_session_id'], $pinned);
                if ($pinned) \HostAgent\History\RetentionStore::revoke((string)($row['agent'] ?? 'claude'), $row['agent_session_id']);
            }
        } catch (\Throwable $e) {
            self::report_ledger_failure($e);
        }
        return true;
    }

    /**
     * The ledger row survives: it is mirrored first (so a conversation the
     * ledger never saw is still recorded) and marked archived with $reason.
     */
    public static function delete_sidecar(string $sessionName, string $reason = 'removed'): void
    {
        $stallCheck = self::archive_in_ledger($sessionName, $reason);
        $db = self::db();
        $lookup = $db->prepare('SELECT agent_session_id FROM sidecars WHERE session_name = ?');
        $lookup->execute([$sessionName]);
        $conversationId = $lookup->fetchColumn();

        if (is_string($conversationId) && $conversationId !== '' && $conversationId !== $sessionName) {
            try {
                SessionLinkStore::remember($sessionName, $conversationId);
            } catch (\PDOException $exception) {
                error_log('Sessioneer could not save a session link alias: ' . $exception->getMessage());
            }
        }

        $stmt = $db->prepare('DELETE FROM sidecars WHERE session_name = ?');
        $stmt->execute([$sessionName]);
        self::queue_stall_check($stallCheck);

        if (is_string($conversationId) && $conversationId !== '') {
            AutoWake::cancel($conversationId, 'session removed');
        }
    }

    /**
     * A session can die on its own (crash, host reboot, bad cwd) without ever
     * going through kill_agent_session(), leaving its sidecar/status/pending-tool
     * rows behind. Since this runs on every listing anyway, prune anything
     * whose session no longer exists rather than letting them accumulate.
     */
    public static function prune_orphaned_sidecars(array $liveSessionNames): void
    {
        $db = self::db();
        $placeholders = implode(',', array_fill(0, count($liveSessionNames), '?'));

        $doomed = $liveSessionNames === []
            ? "SELECT session_name FROM sidecars WHERE COALESCE(runtime, 'tmux') != 'headless'"
            : "SELECT session_name FROM sidecars WHERE session_name NOT IN ({$placeholders}) AND COALESCE(runtime, 'tmux') != 'headless'";
        $select = $db->prepare($doomed);
        $select->execute($liveSessionNames);
        $stallChecks = [];
        foreach ($select->fetchAll(\PDO::FETCH_COLUMN) as $name) {
            $stallChecks[] = self::archive_in_ledger((string)$name, 'session gone');
        }

        foreach (['sidecars', 'session_status', 'pending_tools'] as $table) {
            // Runtime metadata, not an agent-specific id prefix, is the
            // authority. OpenCode ids happen to be ses_*, while Codex thread
            // ids are UUIDs and would otherwise be mistaken for dead tmux
            // rows and pruned on every dashboard poll.
            $guard = $table === 'sidecars'
                ? " AND COALESCE(runtime, 'tmux') != 'headless'"
                : " AND session_name NOT IN (SELECT session_name FROM sidecars WHERE runtime = 'headless')";

            if ($liveSessionNames === []) {
                $sql = "DELETE FROM {$table} WHERE 1=1{$guard}";
            } else {
                $sql = "DELETE FROM {$table} WHERE session_name NOT IN ({$placeholders}){$guard}";
            }

            $stmt = $db->prepare($sql);
            $stmt->execute($liveSessionNames);
        }
        array_map([self::class, 'queue_stall_check'], $stallChecks);
    }

    /**
     * Every sidecar row with a given runtime - the headless listing / prune
     * reads from here rather than re-hitting `opencode serve` on each poll.
     *
     * @return array<int, array{session_name:string, workdir:?string, spawned_at:?int, agent_session_id:?string, agent:?string, runtime:?string, title:?string}>
     */
    public static function list_runtime_sidecars(string $runtime): array
    {
        $stmt = self::db()->prepare('SELECT session_name, workdir, spawned_at, agent_session_id, agent, runtime, title FROM sidecars WHERE runtime = ?');
        $stmt->execute([$runtime]);
        $rows = [];

        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $rows[] = [
                'session_name' => (string)$row['session_name'],
                'workdir' => $row['workdir'],
                'spawned_at' => $row['spawned_at'] !== null ? (int)$row['spawned_at'] : null,
                'agent_session_id' => $row['agent_session_id'],
                'agent' => $row['agent'],
                'runtime' => $row['runtime'],
                'title' => $row['title'],
            ];
        }

        return $rows;
    }

    public const WAITING_MAX = 8;

    /**
     * Replaces the session's waiting list (own column, so a sidecar rewrite keeps it). Waiting is never
     * inferred from launch ancestry.
     *
     * @param array<int, array<string, mixed>> $targets
     * @throws \InvalidArgumentException when the list is refused; nothing is stored then
     */
    public static function set_waiting_on(string $sessionName, array $targets): void
    {
        if (!array_is_list($targets) || count($targets) > self::WAITING_MAX) {
            throw new \InvalidArgumentException('At most ' . self::WAITING_MAX . ' sessions can be waited on');
        }
        $known = array_flip(self::all_names());
        if (!isset($known[$sessionName])) {
            throw new \InvalidArgumentException('Unknown session ' . $sessionName);
        }
        $seen = [];
        foreach ($targets as $target) {
            $name = $target['name'] ?? null;
            if (!is_string($name) || preg_match('/^[A-Za-z0-9._-]+$/D', $name) !== 1) {
                throw new \InvalidArgumentException('Invalid session name');
            }
            if ($name === $sessionName) {
                throw new \InvalidArgumentException('A session cannot wait on itself');
            }
            if (isset($seen[$name])) {
                throw new \InvalidArgumentException('Duplicate target ' . $name);
            }
            if (!isset($known[$name])) {
                throw new \InvalidArgumentException('Unknown session ' . $name);
            }
            $seen[$name] = true;
        }
        $json = $targets === [] ? null : json_encode(array_map(static fn (array $t): array => ['name' => $t['name'], 'since' => (int)$t['since']], $targets));
        self::db()->prepare('UPDATE sidecars SET waiting_on = ? WHERE session_name = ?')->execute([$json, $sessionName]);
    }

    /**
     * Every sidecar's launcher name and stored waiting list, in one pass.
     *
     * @return array<string, array{parent:?string, waiting_on:list<array{name:string, since:int}>}>
     */
    public static function hierarchy(): array
    {
        $out = [];
        $rows = self::db()->query('SELECT session_name, agent, agent_session_id, spawned_by, waiting_on FROM sidecars')->fetchAll(\PDO::FETCH_ASSOC);
        $ancestry = [];
        foreach (self::db()->query('SELECT agent, conversation_id, parent FROM launch_ancestry')->fetchAll(\PDO::FETCH_ASSOC) as $a) {
            $ancestry[$a['agent'] . "\0" . $a['conversation_id']] = $a['parent'];
        }
        foreach ($rows as $row) {
            $raw = is_string($row['spawned_by']) && $row['spawned_by'] !== '' ? $row['spawned_by'] : ($ancestry[($row['agent'] ?? 'claude') . "\0" . ($row['agent_session_id'] ?? '')] ?? null);
            $out[(string)$row['session_name']] = ['parent' => self::decode_parent($raw)['name'] ?? null, 'waiting_on' => self::decode_waiting($row['waiting_on'])];
        }

        return $out;
    }

    /** @return list<array{name:string, since:int}> */
    private static function decode_waiting(mixed $raw): array
    {
        $list = is_string($raw) ? json_decode($raw, true) : null;
        $out = [];
        foreach (is_array($list) ? $list : [] as $entry) {
            if (is_array($entry) && is_string($entry['name'] ?? null)) {
                $out[] = ['name' => $entry['name'], 'since' => (int)($entry['since'] ?? 0)];
            }
        }

        return $out;
    }

    /** @return list<string> */
    public static function all_names(): array
    {
        return self::db()->query('SELECT session_name FROM sidecars')->fetchAll(\PDO::FETCH_COLUMN);
    }

    /** @return array{agent:string, conversation_id:string}|null The ledger key of the sidecar's conversation, or null while none is bound. */
    private static function ledger_identity(string $sessionName): ?array
    {
        $stmt = self::db()->prepare('SELECT agent, agent_session_id FROM sidecars WHERE session_name = ?');
        $stmt->execute([$sessionName]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return is_array($row) && is_string($row['agent_session_id']) && $row['agent_session_id'] !== ''
            ? ['agent' => (string)($row['agent'] ?? 'claude'), 'conversation_id' => $row['agent_session_id']]
            : null;
    }

    /**
     * Copies the sidecar into the persistent launch ledger. A ledger failure
     * must not break the sidecar write that triggered it, so it is logged and
     * only rethrown in debug (rule 744).
     *
     * @param array{agent:string, conversation_id:string}|null $previous the conversation this session held before the write
     */
    private static function mirror_to_ledger(string $sessionName, ?array $previous = null): void
    {
        try {
            self::mirror_row($sessionName, $previous);
        } catch (\Throwable $e) {
            self::report_ledger_failure($e);
        }
    }

    /**
     * Marks the session archived in the ledger and returns the plan owner check its archive needs, read while the
     * sidecar still exists; the caller queues it after the delete, so a failure there cannot leave the sidecar behind.
     *
     * @return array{agent:string, conversation_id:string, session_name:string, task_id:int, reason:string}|null
     */
    private static function archive_in_ledger(string $sessionName, string $reason): ?array
    {
        $identity = null;
        try {
            $identity = self::mirror_row($sessionName, null);
            if ($identity !== null) {
                LaunchLedgerStore::mark_archived($identity['agent'], $identity['conversation_id'], $reason);
            }
        } catch (\Throwable $e) {
            self::report_ledger_failure($e);
        }
        if ($identity === null || !in_array($reason, self::STALL_CHECK_REASONS, true)) {
            return null;
        }
        try {
            $taskId = self::read_sidecar($sessionName)['task_id'] ?? null;
            $row = $taskId === null ? LaunchLedgerStore::read($identity['agent'], $identity['conversation_id']) : null;
            $taskId ??= is_int($row['task_id'] ?? null) && $row['task_id'] > 0 ? $row['task_id'] : LaunchLedgerStore::newest_task_event_id($identity['agent'], $identity['conversation_id']);
        } catch (\Throwable $e) {
            self::report_stall_check_failure($e);

            return null;
        }

        return $taskId !== null && $taskId > 0
            ? ['agent' => $identity['agent'], 'conversation_id' => $identity['conversation_id'], 'session_name' => $sessionName, 'task_id' => $taskId, 'reason' => $reason]
            : null;
    }

    /**
     * An archived session may have been the last owner of an open plan: the archive lifecycle tick checks the plan
     * for a next owner and marks it stalled when there is none. A failure here never fails the archive.
     *
     * @param array{agent:string, conversation_id:string, session_name:string, task_id:int, reason:string}|null $check
     */
    private static function queue_stall_check(?array $check): void
    {
        if ($check === null) {
            return;
        }
        try {
            LifecycleStallCheckStore::queue($check['agent'], $check['conversation_id'], $check['session_name'], $check['task_id'], $check['reason']);
        } catch (\Throwable $e) {
            self::report_stall_check_failure($e);
        }
    }

    private static function report_stall_check_failure(\Throwable $e): void
    {
        error_log('Sessioneer could not queue the plan owner check: ' . $e->getMessage());
        if (Config::debug()) {
            throw $e;
        }
    }

    private static function report_ledger_failure(\Throwable $e): void
    {
        error_log('Sessioneer could not update the launch ledger: ' . $e->getMessage());
        if (Config::debug()) {
            throw $e;
        }
    }

    /**
     * @param array{agent:string, conversation_id:string}|null $previous
     * @return array{agent:string, conversation_id:string}|null
     */
    private static function mirror_row(string $sessionName, ?array $previous): ?array
    {
        $row = self::read_sidecar($sessionName);
        $conversationId = $row['agent_session_id'] ?? null;
        if ($row === null || !is_string($conversationId) || $conversationId === '') {
            return null;
        }

        $agent = (string)($row['agent'] ?? 'claude');
        $replaced = $previous !== null && $previous['agent'] === $agent && $previous['conversation_id'] !== $conversationId;
        $fields = [
            'session_name' => $sessionName,
            'workdir' => $row['workdir'],
            'runtime' => $row['runtime'],
            'model' => $row['model'] ?? null,
            'effort' => $row['effort'] ?? null,
            'profile' => $row['profile'] ?? null,
            'task_id' => $row['task_id'],
            'launcher' => $row['launcher'] ?? null,
            'launcher_id' => $row['launcher_id'] ?? null,
            'no_task_reason' => $row['no_task_reason'] ?? null,
            'tags' => $row['tags'],
            'parent' => $row['spawned_by'] ?? null,
            'title' => self::custom_title_of($sessionName) ?? $row['title'] ?? null,
        ];
        if ($replaced) {
            $fields['previous_conversation_id'] = $previous['conversation_id'];
        }

        LaunchLedgerStore::upsert($agent, $conversationId, $fields);
        LaunchLedgerStore::clear_archived($agent, $conversationId);
        if (!empty($row['pinned'])) {
            LaunchLedgerStore::set_pinned($agent, $conversationId, true);
            \HostAgent\History\RetentionStore::revoke($agent, $conversationId);
        }
        if ($replaced) {
            LaunchLedgerStore::mark_archived($agent, $previous['conversation_id'], 'conversation replaced');
        }

        return ['agent' => $agent, 'conversation_id' => $conversationId];
    }

    private static function custom_title_of(string $sessionName): ?string
    {
        $stmt = self::db()->prepare('SELECT custom_title FROM sidecars WHERE session_name = ?');
        $stmt->execute([$sessionName]);
        $title = $stmt->fetchColumn();

        return is_string($title) && $title !== '' ? $title : null;
    }

    /**
     * Persist provenance independently of the active sidecar, which archive deletes.
     *
     * @param array{agent:string, profile:?string, agent_session_id:string, name:string} $parent
     */
    public static function remember_parent(string $name, array $parent): void
    {
        $row = self::read_sidecar($name);
        if ($row === null || empty($row['agent_session_id'])) return;
        $stmt = self::db()->prepare('INSERT OR IGNORE INTO launch_ancestry (agent, conversation_id, parent) VALUES (?, ?, ?)');
        $stmt->execute([$row['agent'] ?? 'claude', $row['agent_session_id'], json_encode($parent)]);
    }

    /**
     * The sidecar column is only a cache: a resumed conversation gets a fresh
     * sidecar row, so ancestry is looked up by conversation identity.
     *
     * @param array<string, mixed> $row
     * @return array{agent:string, profile:?string, agent_session_id:string, name:string}|null
     */
    private static function parent_of(array $row): ?array
    {
        $raw = $row['spawned_by'] ?? null;
        if (!is_string($raw) || $raw === '') {
            $id = $row['agent_session_id'] ?? null;
            if (!is_string($id) || $id === '') return null;
            $stmt = self::db()->prepare('SELECT parent FROM launch_ancestry WHERE agent = ? AND conversation_id = ?');
            $stmt->execute([$row['agent'] ?? 'claude', $id]);
            $raw = $stmt->fetchColumn();
        }
        return self::decode_parent($raw);
    }

    /** @return array{agent:string, profile:?string, agent_session_id:string, name:string}|null */
    private static function decode_parent(mixed $raw): ?array
    {
        $parent = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($parent) && is_string($parent['agent'] ?? null) && is_string($parent['agent_session_id'] ?? null) && is_string($parent['name'] ?? null)
            ? ['agent' => $parent['agent'], 'profile' => is_string($parent['profile'] ?? null) ? $parent['profile'] : null, 'agent_session_id' => $parent['agent_session_id'], 'name' => $parent['name']]
            : null;
    }

    /**
     * Finds the tmux session NAME bound to a given agent_session_id (the
     * agent-generated ses_* id). OpenCode's plugin reports permissions keyed
     * by ses_*; Sessioneer tracks them under oc-* tmux names, so this reverses that
     * join. Returns null for an id no sidecar is bound to (not a Sessioneer-tracked
     * session, or the id is the harness's own claude id).
     */
    public static function find_by_agent_session_id(string $agentSessionId): ?string
    {
        if ($agentSessionId === '') {
            return null;
        }

        $stmt = self::db()->prepare('SELECT session_name FROM sidecars WHERE agent_session_id = ? LIMIT 1');
        $stmt->execute([$agentSessionId]);
        $row = $stmt->fetch(\PDO::FETCH_NUM);

        return $row !== false ? (string)$row[0] : null;
    }
}
