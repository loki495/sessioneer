<?php

declare(strict_types=1);

namespace HostAgent\Stores;

/**
 * Shared PDO/SQLite connection helper for every Store class that moved off
 * hand-rolled JSON files - SidecarStore/SessionStatusStore/
 * PendingToolStore (sessions_sqlite_path(), tmpfs) and
 * PushSubscriptionStore/PushSessionStateStore/PushQuotaStateStore/
 * GlobalStateStore (push_sqlite_path(), persistent). See
 * Config::sessions_sqlite_path()/push_sqlite_path() for why these are two
 * separate DB files, not one.
 *
 * global_state (GlobalStateStore) is the generic key -> JSON-value catch-
 * all for the handful of single-blob global concerns that don't warrant
 * their own dedicated table/columns the way the others above do (each was
 * its own plain JSON file before this) - PushDeliveryService's two
 * check-status heartbeats, and quota_live_state (written by
 * host-agent/quota_live_state_write.php, invoked from the shell
 * statusLine script instead of that script writing JSON directly - see
 * that file's own docblock for why). Everything this app's own PHP/hooks
 * write now goes through SQLite, full stop - no plain JSON state files
 * left anywhere under this app's control (simpler to reason about than a permanent legacy-file fallback, and this
 * app has no other real installs yet for such a fallback to actually
 * protect).
 *
 * Connections are cached per absolute path for the lifetime of this PHP
 * process - host-agent spawns one fresh process per connection (see
 * agent.php's own docblock), so this only ever avoids re-opening/re-
 * PRAGMA-ing the SAME file twice within a single request when more than
 * one Store backed by it is touched (e.g. SessionService::build_session_entry()
 * reading both the sidecar and the status row).
 */
class SqliteDb
{
    /** @var array<string, \PDO> */
    private static array $connections = [];

    /**
     * WAL (Write-Ahead Logging) journal mode instead of SQLite's default
     * rollback-journal - lets readers and a writer proceed concurrently
     * instead of a writer blocking every reader for its whole transaction,
     * important here since host-agent's one-process-per-connection model
     * means many independent short-lived PHP processes (a hook firing, a
     * dashboard poll, another hook firing) can genuinely overlap in time.
     * busy_timeout makes a writer that DOES have to wait for another
     * writer retry for up to 5s instead of immediately throwing "database
     * is locked" - real contention between two hooks firing a few
     * milliseconds apart is exactly the case this whole migration exists
     * to handle correctly rather than racily.
     */
    public static function connect(string $path, string $schemaSql, int $busyTimeout = 5000): \PDO
    {
        if (isset(self::$connections[$path])) {
            return self::$connections[$path];
        }

        $dir = dirname($path);

        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }

        $pdo = new \PDO('sqlite:' . $path);
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA busy_timeout=' . $busyTimeout);
        $pdo->exec('PRAGMA journal_mode=WAL');
        $pdo->exec($schemaSql);
        if ($busyTimeout !== 5000) {
            $pdo->exec('PRAGMA busy_timeout=5000');
        }

        self::$connections[$path] = $pdo;

        return $pdo;
    }

    /**
     * One-off transitional migration for a column added to an existing
     * table after real rows already exist (sidecars.agent, added
     * for multi-agent support) - CREATE TABLE IF NOT
     * EXISTS alone never retroactively adds a column to a table that was
     * already created under the old schema. sidecars is tmpfs (wiped on
     * reboot, see Config::sessions_sqlite_path()), so this self-resolves
     * on the next reboot regardless, but a running instance shouldn't
     * start failing every sidecar write until then. Cheap: ADD COLUMN
     * fails harmlessly (caught, ignored) once the column already exists,
     * same "duplicate column name" every SQLite version reports - no need
     * to PRAGMA table_info() first just to avoid it.
     */
    public static function add_column_if_missing(\PDO $pdo, string $table, string $column, string $definition): void
    {
        try {
            $pdo->exec("ALTER TABLE {$table} ADD COLUMN {$column} {$definition}");
        } catch (\PDOException $e) {
            // Already has the column - the expected steady-state case for
            // every connection after the first one following a deploy.
        }
    }

    /**
     * Test-only: drops every cached connection so a test that points these
     * paths at a fresh fixture location (putenv() + a new tmp file) doesn't
     * keep reading/writing through a PDO handle opened against the PREVIOUS
     * test's path - real production code never needs this (one process per
     * request, per agent.php's own model, so the cache never outlives a
     * single request there anyway).
     */
    public static function reset_connections_for_tests(): void
    {
        self::$connections = [];
    }

    public static function sessions_schema(): string
    {
        return <<<'SQL'
            CREATE TABLE IF NOT EXISTS quota_snapshots (
                account TEXT NOT NULL,
                captured_at INTEGER NOT NULL,
                session_pct INTEGER,
                week_pct INTEGER,
                session_resets_at INTEGER,
                week_resets_at INTEGER,
                PRIMARY KEY (account, captured_at)
            );
            CREATE INDEX IF NOT EXISTS quota_snapshots_capture_idx ON quota_snapshots(captured_at);
            CREATE TABLE IF NOT EXISTS sidecars (
                session_name TEXT PRIMARY KEY,
                workdir TEXT,
                spawned_at INTEGER,
                agent_session_id TEXT,
                spawned_by_app INTEGER,
                agent TEXT
            );
            CREATE TABLE IF NOT EXISTS session_status (
                session_name TEXT PRIMARY KEY,
                status TEXT,
                blocked_json TEXT,
                mode TEXT,
                last_message TEXT,
                last_turn_error TEXT,
                updated_at INTEGER
            );
            CREATE TABLE IF NOT EXISTS pending_tools (
                session_name TEXT PRIMARY KEY,
                tool_name TEXT,
                tool_input_json TEXT,
                written_at INTEGER
            );
            CREATE TABLE IF NOT EXISTS session_state (
                conversation_id TEXT NOT NULL,
                field TEXT NOT NULL,
                value_json TEXT NOT NULL,
                at INTEGER NOT NULL,
                PRIMARY KEY (conversation_id, field)
            );
            CREATE TABLE IF NOT EXISTS session_offers (
                session_name TEXT PRIMARY KEY,
                origin TEXT NOT NULL,
                decision_json TEXT NOT NULL,
                handoff_id TEXT,
                plan_id TEXT,
                prompt TEXT,
                created_at INTEGER NOT NULL,
                expires_at INTEGER NOT NULL,
                dismissed_at INTEGER,
                launched_at INTEGER
            );
            CREATE TABLE IF NOT EXISTS flow_auto_wakes (
                agent_session_id TEXT PRIMARY KEY,
                session_name TEXT NOT NULL,
                job INTEGER NOT NULL,
                at INTEGER NOT NULL,
                created_at INTEGER NOT NULL
            );
            CREATE TABLE IF NOT EXISTS flow_cutoff_wakes (
                agent_session_id TEXT PRIMARY KEY,
                session_name TEXT,
                cutoff_key TEXT,
                outcome TEXT,
                job INTEGER,
                at INTEGER,
                decided_at INTEGER
            );
            CREATE TABLE IF NOT EXISTS session_seen (
                conversation_id TEXT PRIMARY KEY,
                seen_at INTEGER NOT NULL,
                seen_line INTEGER
            );
            CREATE TABLE IF NOT EXISTS inbox_waiting (
                session_name TEXT PRIMARY KEY,
                wait_key TEXT NOT NULL,
                since INTEGER NOT NULL
            );
            CREATE TABLE IF NOT EXISTS session_summary (
                conversation_id TEXT PRIMARY KEY,
                length INTEGER NOT NULL,
                prompt_version INTEGER NOT NULL,
                model TEXT NOT NULL,
                summary TEXT NOT NULL,
                generated_at INTEGER NOT NULL
            );
            CREATE TABLE IF NOT EXISTS push_alerts (
                session_name TEXT PRIMARY KEY,
                alert_key TEXT NOT NULL,
                kind TEXT NOT NULL,
                sent_at INTEGER NOT NULL
            );
            CREATE TABLE IF NOT EXISTS push_alert_attempts (
                session_name TEXT PRIMARY KEY,
                alert_key TEXT NOT NULL,
                attempts INTEGER NOT NULL
            );
            CREATE TABLE IF NOT EXISTS push_alert_seed (
                id INTEGER PRIMARY KEY CHECK (id = 1),
                at INTEGER NOT NULL
            );
            CREATE TABLE IF NOT EXISTS project_status_cache (
                cache_key TEXT PRIMARY KEY,
                value_json TEXT NOT NULL,
                fetched_at REAL NOT NULL
            );
            CREATE TABLE IF NOT EXISTS webhook_state (
                session_name TEXT PRIMARY KEY,
                transition_key TEXT NOT NULL,
                observed_at INTEGER NOT NULL
            );
            CREATE TABLE IF NOT EXISTS webhook_outbox (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                delivery_id TEXT NOT NULL UNIQUE,
                session_name TEXT NOT NULL,
                event TEXT NOT NULL,
                body TEXT NOT NULL,
                attempts INTEGER NOT NULL DEFAULT 0,
                next_at INTEGER NOT NULL,
                created_at INTEGER NOT NULL
            );
            CREATE TABLE IF NOT EXISTS webhook_seed (
                id INTEGER PRIMARY KEY CHECK (id = 1),
                fingerprint TEXT NOT NULL,
                at INTEGER NOT NULL
            );
            SQL;
    }

    /**
     * The launch ledger: one row per agent and conversation, kept forever.
     * Persistent on purpose (host-agent/state/, not the tmpfs sessions db),
     * so an archived, reaped or rebooted-away session keeps its record.
     */
    /**
     * Imported transcript history. source_key is the transcript line's own
     * uuid when it has one, so a rewritten file with the same lines imports
     * no duplicates; the FTS5 index lives in HistoryStore because it is
     * optional.
     */
    public static function history_schema(): string
    {
        return <<<'SQL'
            CREATE TABLE IF NOT EXISTS history_entries (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                agent TEXT NOT NULL,
                conversation_id TEXT NOT NULL,
                source_key TEXT NOT NULL,
                seq INTEGER NOT NULL,
                position INTEGER NOT NULL,
                generation INTEGER NOT NULL,
                role TEXT NOT NULL,
                kind TEXT NOT NULL,
                tool_name TEXT,
                tool_use_id TEXT,
                at INTEGER,
                text TEXT NOT NULL,
                full_chars INTEGER NOT NULL,
                trimmed INTEGER NOT NULL,
                imported_at INTEGER NOT NULL,
                UNIQUE (agent, conversation_id, source_key, seq)
            );
            CREATE INDEX IF NOT EXISTS history_entries_conversation ON history_entries (agent, conversation_id, id);
            CREATE TABLE IF NOT EXISTS history_cursors (
                agent TEXT NOT NULL,
                conversation_id TEXT NOT NULL,
                path TEXT NOT NULL,
                profile TEXT,
                inode INTEGER NOT NULL,
                offset INTEGER NOT NULL,
                line INTEGER NOT NULL,
                generation INTEGER NOT NULL,
                size INTEGER NOT NULL,
                mtime INTEGER NOT NULL,
                tail_hash TEXT NOT NULL DEFAULT '',
                updated_at INTEGER NOT NULL,
                PRIMARY KEY (agent, conversation_id)
            );
            SQL;
    }

    public static function ledger_schema(): string
    {
        return <<<'SQL'
            CREATE TABLE IF NOT EXISTS launch_ledger (
                agent TEXT NOT NULL,
                conversation_id TEXT NOT NULL,
                session_name TEXT,
                workdir TEXT,
                runtime TEXT,
                model TEXT,
                effort TEXT,
                profile TEXT,
                task_id INTEGER,
                launcher TEXT,
                launcher_id TEXT,
                parent TEXT,
                title TEXT,
                tags TEXT,
                previous_conversation_id TEXT,
                transcript_path TEXT,
                first_seen_at INTEGER NOT NULL,
                last_seen_at INTEGER NOT NULL,
                archived_at INTEGER,
                end_reason TEXT,
                end_state TEXT,
                PRIMARY KEY (agent, conversation_id)
            );
            CREATE TABLE IF NOT EXISTS plan_stalls (
                plan_id INTEGER PRIMARY KEY,
                reason TEXT NOT NULL,
                marked_by TEXT,
                marked_at INTEGER NOT NULL
            );
            CREATE TABLE IF NOT EXISTS lifecycle_stall_checks (
                agent TEXT NOT NULL,
                conversation_id TEXT NOT NULL,
                session_name TEXT,
                task_id INTEGER NOT NULL,
                reason TEXT NOT NULL,
                queued_at INTEGER NOT NULL,
                attempts INTEGER NOT NULL DEFAULT 0,
                PRIMARY KEY (agent, conversation_id)
            );
            CREATE TABLE IF NOT EXISTS retention_approvals (
                agent TEXT NOT NULL, conversation_id TEXT NOT NULL, approved_at INTEGER NOT NULL,
                PRIMARY KEY (agent, conversation_id)
            );
            CREATE TABLE IF NOT EXISTS retention_cleanups (
                id INTEGER PRIMARY KEY AUTOINCREMENT, agent TEXT NOT NULL, conversation_id TEXT NOT NULL,
                reason TEXT NOT NULL, entries_removed INTEGER NOT NULL, snapshots_removed INTEGER NOT NULL, cleaned_at INTEGER NOT NULL
            );
            CREATE INDEX IF NOT EXISTS retention_cleanups_conversation ON retention_cleanups (agent, conversation_id);
            CREATE TABLE IF NOT EXISTS ledger_events (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                agent TEXT NOT NULL,
                conversation_id TEXT NOT NULL,
                kind TEXT NOT NULL,
                value TEXT NOT NULL,
                at INTEGER NOT NULL
            );
            CREATE TABLE IF NOT EXISTS ledger_results (
                agent TEXT NOT NULL,
                conversation_id TEXT NOT NULL,
                final_message TEXT,
                commits TEXT NOT NULL,
                prs TEXT NOT NULL,
                tests TEXT NOT NULL,
                dibs TEXT NOT NULL,
                source_entries INTEGER NOT NULL,
                extracted_at INTEGER NOT NULL,
                PRIMARY KEY (agent, conversation_id)
            );
            CREATE INDEX IF NOT EXISTS ledger_events_conversation ON ledger_events (agent, conversation_id, id);
            CREATE INDEX IF NOT EXISTS launch_ledger_last_seen ON launch_ledger (last_seen_at);
            CREATE INDEX IF NOT EXISTS launch_ledger_task ON launch_ledger (task_id);
            CREATE INDEX IF NOT EXISTS launch_ledger_conversation ON launch_ledger (conversation_id);
            SQL;
    }

    public static function push_schema(): string
    {
        return <<<'SQL'
            CREATE TABLE IF NOT EXISTS canned_messages (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                text TEXT NOT NULL,
                include_recipients INTEGER NOT NULL,
                position INTEGER NOT NULL
            );
            CREATE TABLE IF NOT EXISTS canned_seed (
                id INTEGER PRIMARY KEY CHECK (id = 1)
            );
            CREATE TABLE IF NOT EXISTS push_subscriptions (
                endpoint TEXT PRIMARY KEY,
                p256dh TEXT NOT NULL,
                auth TEXT NOT NULL
            );
            CREATE TABLE IF NOT EXISTS push_session_state (
                session_name TEXT PRIMARY KEY,
                state TEXT,
                since INTEGER
            );
            CREATE TABLE IF NOT EXISTS push_quota_state (
                bucket_key TEXT PRIMARY KEY,
                pct INTEGER,
                resets_at INTEGER,
                notified_near INTEGER,
                notified_over INTEGER,
                notified_reset INTEGER
            );
            CREATE TABLE IF NOT EXISTS global_state (
                key TEXT PRIMARY KEY,
                value_json TEXT,
                updated_at INTEGER
            );
            CREATE TABLE IF NOT EXISTS session_link_aliases (
                name TEXT PRIMARY KEY,
                conversation_id TEXT NOT NULL
            );
            SQL;
    }
}
