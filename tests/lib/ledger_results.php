<?php

declare(strict_types=1);

/**
 * Shared by the test_ledger_results_*.php files (ledger step 12): one isolated temp root with its own
 * ledger, history and opencode.db files, builders for history entries (written straight into
 * history.sqlite with HistoryStore::write_batch) and for transcripts the real importers read, and
 * guarded calls so a missing class or method fails its own check instead of stopping the file.
 */

require_once __DIR__ . '/session_state.php';

use HostAgent\History\HistoryStore;
use HostAgent\Services\Config;
use HostAgent\Stores\LaunchLedgerStore;
use HostAgent\Stores\SqliteDb;

const LR_EXTRACTOR = 'HostAgent\\History\\ResultsExtractor';
const LR_CLAUDE_FIXTURE = __DIR__ . '/../fixtures/claude_history_results.jsonl';
const LR_CODEX_FIXTURE = __DIR__ . '/../fixtures/codex_history_results.jsonl';

foreach (['SESSIONEER_DEBUG', 'HISTORY_IMPORT_MAX_BYTES', 'HISTORY_IMPORT_BUDGET_SECONDS', 'HISTORY_TOOL_OUTPUT_MAX_CHARS'] as $unset) {
    putenv($unset);
}

/** The temp root, with the ledger, history and opencode.db inside it; aborts when anything points elsewhere. */
function lr_root(string $label): string
{
    $root = (string) realpath(state_env($label));
    if ($root === '' || !str_starts_with($root, (string) realpath(sys_get_temp_dir()) . '/')) {
        fwrite(STDERR, "{$label}: the temp root is not under the temp dir; refusing to run\n");
        exit(1);
    }
    foreach ([
        'HOME_ROOT' => $root . '/home',
        'SIDECAR_DIR' => $root . '/sidecars',
        'CACHE_DIR' => $root . '/cache',
        'SESSIONS_SQLITE_FILE' => $root . '/sessions.sqlite',
        'PUSH_SQLITE_FILE' => $root . '/push.sqlite',
        'LEDGER_SQLITE_FILE' => $root . '/ledger.sqlite',
        'HISTORY_SQLITE_FILE' => $root . '/history.sqlite',
        'HISTORY_SNAPSHOT_DIR' => $root . '/snapshots',
        'OPENCODE_DB_PATH' => $root . '/opencode.db',
        'CLAUDE_BIN' => '/nonexistent/claude',
    ] as $key => $value) {
        putenv("{$key}={$value}");
    }
    $GLOBALS['LR_ROOT'] = $root;
    ini_set('error_log', $root . '/php-error.log');
    umask(0022);

    return $root;
}

function lr_assert_isolated(): void
{
    $root = $GLOBALS['LR_ROOT'];
    foreach (['HOME_ROOT', 'SIDECAR_DIR', 'LEDGER_SQLITE_FILE', 'HISTORY_SQLITE_FILE', 'HISTORY_SNAPSHOT_DIR', 'OPENCODE_DB_PATH'] as $key) {
        if (!str_starts_with((string) getenv($key), $root . '/')) {
            fwrite(STDERR, "a store ({$key}) points outside {$root}; refusing to run\n");
            exit(1);
        }
    }
}

/** Fresh ledger, history and opencode.db files in a new sub-directory of the temp root. */
function lr_fresh(string $label): string
{
    $dir = $GLOBALS['LR_ROOT'] . '/' . $label;
    mkdir($dir, 0700, true);
    putenv('LEDGER_SQLITE_FILE=' . $dir . '/ledger.sqlite');
    putenv('HISTORY_SQLITE_FILE=' . $dir . '/history.sqlite');
    putenv('OPENCODE_DB_PATH=' . $dir . '/opencode.db');
    putenv('HISTORY_SNAPSHOT_DIR=' . $dir . '/snapshots');
    SqliteDb::reset_connections_for_tests();
    lr_assert_isolated();

    return $dir;
}

function lr_guarded(callable $fn): mixed
{
    try {
        return $fn();
    } catch (Throwable $e) {
        return ['<error>' => get_class($e) . ': ' . $e->getMessage()];
    }
}

function lr_thrown(callable $fn): string
{
    try {
        $fn();
    } catch (Throwable $e) {
        return $e::class . ': ' . $e->getMessage();
    }

    return '<none>';
}

function lr_uuid(int $n): string
{
    return sprintf('%08x-9999-4222-8333-%012x', $n, $n);
}

function lr_tid(int $n): string
{
    return sprintf('%08x-9999-7222-8333-%012x', $n, $n);
}

function lr_ledger(string $agent, string $id, int $seenAt = 1000, array $fields = []): void
{
    LaunchLedgerStore::upsert($agent, $id, $fields, $seenAt);
}

function lr_extractor_has(string $method): bool
{
    return class_exists(LR_EXTRACTOR) && method_exists(LR_EXTRACTOR, $method);
}

/** ResultsExtractor::extract() guarded: the array, null, or ['<error>' => ...]. */
function lr_extract(string $agent, string $id): mixed
{
    if (!lr_extractor_has('extract')) {
        return ['<error>' => LR_EXTRACTOR . '::extract does not exist'];
    }

    return lr_guarded(static fn () => call_user_func([LR_EXTRACTOR, 'extract'], $agent, $id));
}

function lr_refresh(string $agent, string $id): mixed
{
    if (!lr_extractor_has('refresh')) {
        return ['<error>' => LR_EXTRACTOR . '::refresh does not exist'];
    }

    return lr_guarded(static fn () => call_user_func([LR_EXTRACTOR, 'refresh'], $agent, $id));
}

/** LaunchLedgerStore::results() guarded. */
function lr_results(string $agent, string $id): mixed
{
    if (!method_exists(LaunchLedgerStore::class, 'results')) {
        return ['<error>' => 'LaunchLedgerStore::results does not exist'];
    }

    return lr_guarded(static fn () => LaunchLedgerStore::results($agent, $id));
}

function lr_write_results(string $agent, string $id, array $results, ?int $now = null): mixed
{
    if (!method_exists(LaunchLedgerStore::class, 'write_results')) {
        return ['<error>' => 'LaunchLedgerStore::write_results does not exist'];
    }

    return lr_guarded(static fn () => LaunchLedgerStore::write_results($agent, $id, $results, $now));
}

/** A results array of the shape extract() returns. */
function lr_sample_results(array $override = []): array
{
    return $override + [
        'final_message' => 'All planned work is done.',
        'commits' => [['sha' => 'abc1234', 'subject' => 'Subject one'], ['sha' => 'def5678', 'subject' => 'Subject two']],
        'prs' => ['https://github.com/loki495/sessioneer/pull/12'],
        'tests' => [['command' => 'tests/run.sh', 'ok' => true], ['command' => 'composer phpstan', 'ok' => false], ['command' => 'vendor/bin/pest', 'ok' => null]],
        'dibs' => [['action' => 'comment', 'issue_id' => 3036, 'at' => 1796119211], ['action' => 'complete', 'issue_id' => 3036, 'at' => 1796119213]],
        'source_entries' => 22,
    ];
}

/** The raw ledger_results rows, read with a plain PDO; [] when the table is missing. */
function lr_raw_rows(): array
{
    $pdo = new PDO('sqlite:' . getenv('LEDGER_SQLITE_FILE'));
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    try {
        return $pdo->query('SELECT * FROM ledger_results ORDER BY agent, conversation_id')->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable) {
        return [];
    }
}

function lr_raw_pdo(): PDO
{
    $pdo = new PDO('sqlite:' . getenv('LEDGER_SQLITE_FILE'));
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    return $pdo;
}

// ------------------------------------------------------------------ history entries

/** @return array<string, mixed> one entry in the shape HistoryStore::write_batch takes */
function lr_entry(string $role, string $kind, string $text, ?string $toolName = null, ?string $toolUseId = null, ?int $at = null, bool $trimmed = false): array
{
    static $n = 0;
    $n++;

    return [
        'source_key' => 'k' . $n,
        'seq' => 0,
        'position' => $n,
        'generation' => 1,
        'role' => $role,
        'kind' => $kind,
        'tool_name' => $toolName,
        'tool_use_id' => $toolUseId,
        'at' => $at ?? 1796119200 + $n,
        'text' => $text,
        'full_chars' => strlen($text),
        'trimmed' => $trimmed,
    ];
}

function lr_prompt(string $text = 'Do the work'): array
{
    return lr_entry('user', 'prompt', $text);
}

function lr_reply(string $text): array
{
    return lr_entry('assistant', 'reply', $text);
}

/**
 * A shell call and its output as two entries. $input is the tool_call text (a JSON string, or an array
 * encoded here); $output null leaves the call without an output entry.
 *
 * @param array<string, mixed>|string $input
 * @return list<array<string, mixed>>
 */
function lr_call(string $id, string $toolName, array|string $input, ?string $output, ?int $at = null, bool $trimmed = false): array
{
    $entries = [lr_entry('assistant', 'tool_call', is_string($input) ? $input : (string) json_encode($input, JSON_UNESCAPED_SLASHES), $toolName, $id, $at)];
    if ($output !== null) {
        $entries[] = lr_entry('user', 'tool_output', $output, null, $id, null, $trimmed);
    }

    return $entries;
}

/** A Bash call (Claude shape: tool input {"command": ...}). @return list<array<string, mixed>> */
function lr_bash(string $id, string $command, ?string $output, ?int $at = null): array
{
    return lr_call($id, 'Bash', ['command' => $command], $output, $at);
}

/** A Codex exec_command call (tool input {"cmd": ...}). @return list<array<string, mixed>> */
function lr_cmd(string $id, string $command, ?string $output, ?int $at = null): array
{
    return lr_call($id, 'exec_command', ['cmd' => $command], $output, $at);
}

/** Dibs MCP call: tool input {"issueId": N}. @return list<array<string, mixed>> */
function lr_dibs(string $id, string $toolName, mixed $issueId, ?string $output = '{"ok":true}', ?int $at = null): array
{
    $input = $issueId === null ? ['body' => 'x'] : ['issueId' => $issueId, 'body' => 'x'];

    return lr_call($id, $toolName, $input, $output, $at);
}

/**
 * Writes entries (flattened lists) straight into history.sqlite for one conversation.
 *
 * @param list<array<string, mixed>> $entries
 */
function lr_store(string $agent, string $id, array $entries): int
{
    $pdo = HistoryStore::db();

    return HistoryStore::write_batch($pdo, $agent, $id, array_values($entries), [
        'path' => '/nonexistent/transcript.jsonl', 'profile' => null, 'inode' => 0, 'offset' => 0, 'line' => 0,
        'generation' => 1, 'size' => 0, 'mtime' => 0, 'tail_hash' => '',
    ], 1796119999);
}

/** Flattens lists of entries: lr_flat(lr_bash(...), [lr_reply(...)]). @return list<array<string, mixed>> */
function lr_flat(array ...$parts): array
{
    $out = [];
    foreach ($parts as $part) {
        if (isset($part['kind'])) {
            $out[] = $part;
            continue;
        }
        foreach ($part as $entry) {
            $out[] = $entry;
        }
    }

    return $out;
}

// ------------------------------------------------------------------ transcripts for the real importers

function lr_claude_place(string $uuid, string $content): string
{
    $dir = Config::home_root() . '/.claude/projects/-home-user-proj';
    if (!is_dir($dir)) {
        mkdir($dir, 0700, true);
    }
    $path = $dir . '/' . $uuid . '.jsonl';
    file_put_contents($path, $content);

    return $path;
}

function lr_claude_fixture(string $uuid): string
{
    return lr_claude_place($uuid, (string) file_get_contents(LR_CLAUDE_FIXTURE));
}

function lr_codex_fixture(string $id): string
{
    $dir = Config::home_root() . '/.codex/sessions/2026/12/01';
    if (!is_dir($dir)) {
        mkdir($dir, 0700, true);
    }
    $path = $dir . '/rollout-2026-12-01T10-00-00-' . $id . '.jsonl';
    copy(LR_CODEX_FIXTURE, $path);

    return $path;
}

function lr_jl(array $line): string
{
    return json_encode($line, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
}

function lr_oc(): PDO
{
    $pdo = new PDO('sqlite:' . getenv('OPENCODE_DB_PATH'));
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('CREATE TABLE IF NOT EXISTS session (id TEXT PRIMARY KEY, slug TEXT NOT NULL, directory TEXT NOT NULL, title TEXT NOT NULL, project_id TEXT NOT NULL, agent TEXT, model TEXT, version TEXT NOT NULL, time_created INTEGER NOT NULL, time_updated INTEGER NOT NULL, tokens_input INTEGER DEFAULT 0, tokens_output INTEGER DEFAULT 0, tokens_reasoning INTEGER DEFAULT 0, tokens_cache_read INTEGER DEFAULT 0, tokens_cache_write INTEGER DEFAULT 0, cost REAL DEFAULT 0)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS message (id TEXT PRIMARY KEY, session_id TEXT NOT NULL, time_created INTEGER NOT NULL, time_updated INTEGER NOT NULL, data TEXT NOT NULL)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS part (id TEXT PRIMARY KEY, message_id TEXT NOT NULL, session_id TEXT NOT NULL, time_created INTEGER NOT NULL, time_updated INTEGER NOT NULL, data TEXT NOT NULL)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS session_v2 (id TEXT PRIMARY KEY, title TEXT, directory TEXT, time_created INTEGER NOT NULL, time_updated INTEGER NOT NULL)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS session_message (id TEXT PRIMARY KEY, session_id TEXT NOT NULL, type TEXT NOT NULL, seq INTEGER NOT NULL, time_created INTEGER NOT NULL, data TEXT NOT NULL)');

    return $pdo;
}

/**
 * A finished legacy OpenCode session: a prompt, an assistant message with one bash tool part ($command,
 * $output) and a closing assistant text. Returns the creation time (seconds) of the tool message.
 */
function lr_oc_session(string $sid, string $command, string $output, string $final): int
{
    $pdo = lr_oc();
    $pdo->prepare('INSERT INTO session (id, slug, directory, title, project_id, agent, model, version, time_created, time_updated) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$sid, 's', '/tmp', 'T', 'p', 'build', 'm', '1.0', 1000, 9000000]);
    $messages = [
        ['user', 1796119200000, [['type' => 'text', 'text' => 'run it']]],
        ['assistant', 1796119201000, [['type' => 'tool', 'tool' => 'bash', 'callID' => 'call_oc1', 'state' => ['status' => 'completed', 'input' => ['command' => $command], 'output' => $output]]]],
        ['assistant', 1796119205000, [['type' => 'text', 'text' => $final]]],
    ];
    $part = 0;
    foreach ($messages as $i => [$role, $created, $parts]) {
        $mid = "msg_{$sid}_{$i}";
        $time = ['created' => $created] + ($role === 'assistant' ? ['completed' => $created + 500] : []);
        $pdo->prepare('INSERT INTO message (id, session_id, time_created, time_updated, data) VALUES (?, ?, ?, ?, ?)')
            ->execute([$mid, $sid, $created, $created, json_encode(['role' => $role, 'time' => $time])]);
        foreach ($parts as $data) {
            $part++;
            $pdo->prepare('INSERT INTO part (id, message_id, session_id, time_created, time_updated, data) VALUES (?, ?, ?, ?, ?, ?)')
                ->execute([sprintf('prt_%s_%03d', $sid, $part), $mid, $sid, 100000 + $part, 100000 + $part, json_encode($data)]);
        }
    }

    return 1796119201;
}

function lr_log_offset(): int
{
    clearstatcache();
    $f = $GLOBALS['LR_ROOT'] . '/php-error.log';

    return is_file($f) ? (int) filesize($f) : 0;
}

function lr_log_since(int $offset): string
{
    clearstatcache();
    $f = $GLOBALS['LR_ROOT'] . '/php-error.log';

    return is_file($f) ? (string) file_get_contents($f, false, null, $offset) : '';
}

/** @return list<string> non-empty trimmed lines */
function lr_lines(string $text): array
{
    return array_values(array_filter(array_map('trim', explode("\n", $text)), static fn (string $l): bool => $l !== ''));
}

/**
 * Makes ledger_results refuse a write for one conversation id (a trigger raising "results boom"), so a
 * results failure can be provoked for one conversation only. The table must exist already.
 */
function lr_break_results_for(string $conversationId): bool
{
    $pdo = lr_raw_pdo();
    try {
        $q = $pdo->quote($conversationId);
        $pdo->exec("CREATE TRIGGER lr_boom_insert BEFORE INSERT ON ledger_results WHEN NEW.conversation_id = {$q} BEGIN SELECT RAISE(ABORT, 'results boom'); END");
        $pdo->exec("CREATE TRIGGER lr_boom_update BEFORE UPDATE ON ledger_results WHEN NEW.conversation_id = {$q} BEGIN SELECT RAISE(ABORT, 'results boom'); END");

        return true;
    } catch (Throwable) {
        return false;
    }
}

function lr_unbreak_results(): void
{
    try {
        $pdo = lr_raw_pdo();
        $pdo->exec('DROP TRIGGER IF EXISTS lr_boom_insert');
        $pdo->exec('DROP TRIGGER IF EXISTS lr_boom_update');
    } catch (Throwable) {
    }
}
