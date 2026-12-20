<?php

declare(strict_types=1);

namespace App\Mcp;

use PDO;

/** SQLite persistence for the MCP OAuth flow; stores only sha256 hashes of codes, tokens and request ids. */
final class OAuthStore
{
    private ?PDO $pdo = null;

    private const FAILURE_WINDOW = 900;
    public const MAX_LOCKOUT_FAILURES = 5;
    public const MAX_ATTEMPTS_PER_REQUEST = 3;
    private const REGISTRATION_WINDOW = 3600;
    private const MAX_REGISTRATIONS_PER_HOUR = 20;
    private const MAX_CLIENTS = 100;
    private const MAX_PENDING_AUTH_REQUESTS = 200;
    private const STALE_CLIENT_SECONDS = 86400;
    public const WRITE_RATE_WINDOW = 600;
    private const AUDIT_RETENTION = 90 * 86400;

    private function db(): PDO
    {
        if ($this->pdo === null) {
            $dir = McpConfig::state_dir();
            if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
                throw new \RuntimeException('MCP state directory is unavailable');
            }
            @chmod($dir, 0700);
            $path = $dir . '/mcp.sqlite';
            // The -wal and -shm files are created later by SQLite itself, so chmod alone misses them.
            $umask = umask(0077);
            try {
                $this->pdo = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
                @chmod($path, 0600);
                $this->pdo->exec('PRAGMA busy_timeout=1000');
                $this->pdo->exec('PRAGMA journal_mode=WAL');
            } finally {
                umask($umask);
            }
            self::schema($this->pdo);
        }
        return $this->pdo;
    }

    private static function schema(PDO $pdo): void
    {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS clients (client_id TEXT PRIMARY KEY, client_name TEXT, redirect_uris TEXT NOT NULL, issued_at INTEGER NOT NULL)'
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS auth_requests (request_id_hash TEXT PRIMARY KEY, client_id TEXT NOT NULL, redirect_uri TEXT NOT NULL, code_challenge TEXT NOT NULL, state TEXT, resource TEXT, expires_at INTEGER NOT NULL, used INTEGER NOT NULL DEFAULT 0, attempts INTEGER NOT NULL DEFAULT 0)'
        );
        if (!self::has_attempts_column($pdo)) {
            try {
                $pdo->exec('ALTER TABLE auth_requests ADD COLUMN attempts INTEGER NOT NULL DEFAULT 0');
            } catch (\PDOException $e) {
                // Another process opening the same old database can add the column between the check and the ALTER.
                if (!self::has_attempts_column($pdo)) throw $e;
            }
        }
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS codes (id INTEGER PRIMARY KEY AUTOINCREMENT, code_hash TEXT NOT NULL UNIQUE, client_id TEXT NOT NULL, redirect_uri TEXT NOT NULL, code_challenge TEXT NOT NULL, expires_at INTEGER NOT NULL, used INTEGER NOT NULL DEFAULT 0)'
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS tokens (token_hash TEXT PRIMARY KEY, kind TEXT NOT NULL, client_id TEXT NOT NULL, family_id INTEGER NOT NULL, expires_at INTEGER NOT NULL, revoked INTEGER NOT NULL DEFAULT 0, used INTEGER NOT NULL DEFAULT 0)'
        );
        $pdo->exec('CREATE TABLE IF NOT EXISTS failures (at INTEGER NOT NULL)');
        $pdo->exec('CREATE TABLE IF NOT EXISTS registrations (at INTEGER NOT NULL)');
        $pdo->exec('CREATE TABLE IF NOT EXISTS rate (at REAL NOT NULL)');
        // Rows written before write support have no scope and read as sessions:read.
        foreach (['codes', 'tokens'] as $table) {
            if (!self::has_scope_column($pdo, $table)) {
                try {
                    $pdo->exec("ALTER TABLE {$table} ADD COLUMN scope TEXT NOT NULL DEFAULT 'sessions:read'");
                } catch (\PDOException $e) {
                    if (!self::has_scope_column($pdo, $table)) throw $e;
                }
            }
        }
        $pdo->exec('CREATE TABLE IF NOT EXISTS write_rate (at INTEGER NOT NULL)');
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS write_audit (id INTEGER PRIMARY KEY AUTOINCREMENT, at INTEGER NOT NULL, client TEXT NOT NULL, tool TEXT NOT NULL, target TEXT NOT NULL,'
            . ' option INTEGER NULL, label TEXT NULL, answers INTEGER NULL, text_chars INTEGER NULL, outcome TEXT NOT NULL, detail TEXT NULL, params TEXT NULL)'
        );
        // Rows written before the run tools have no params.
        if (!self::has_params_column($pdo)) {
            try {
                $pdo->exec('ALTER TABLE write_audit ADD COLUMN params TEXT NULL');
            } catch (\PDOException $e) {
                if (!self::has_params_column($pdo)) throw $e;
            }
        }
    }

    /** @phpstan-impure */
    private static function has_params_column(PDO $pdo): bool
    {
        $columns = array_column($pdo->query('PRAGMA table_info(write_audit)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        return in_array('params', $columns, true);
    }

    /** @phpstan-impure */
    private static function has_scope_column(PDO $pdo, string $table): bool
    {
        $columns = array_column($pdo->query("PRAGMA table_info({$table})")->fetchAll(PDO::FETCH_ASSOC), 'name');
        return in_array('scope', $columns, true);
    }

    /** @phpstan-impure */
    private static function has_attempts_column(PDO $pdo): bool
    {
        $columns = array_column($pdo->query('PRAGMA table_info(auth_requests)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        return in_array('attempts', $columns, true);
    }

    private static function secret(int $bytes): string
    {
        return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
    }

    // -- clients ----------------------------------------------------------------------------

    /** @return array{client_name: ?string, redirect_uris: list<string>}|null */
    public function client(string $clientId): ?array
    {
        $stmt = $this->db()->prepare('SELECT client_name, redirect_uris FROM clients WHERE client_id = ?');
        $stmt->execute([$clientId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) return null;
        $uris = json_decode((string)$row['redirect_uris'], true);
        return [
            'client_name' => is_string($row['client_name']) ? $row['client_name'] : null,
            'redirect_uris' => is_array($uris) ? array_values(array_map('strval', $uris)) : [],
        ];
    }

    /** Registers a client atomically; returns 'rate' or 'cap' when a limit is hit, else null.
     * @param list<string> $redirectUris
     */
    public function register_client(string $clientId, int $issuedAt, array $redirectUris, ?string $clientName): ?string
    {
        $pdo = $this->db();
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $pdo->prepare('DELETE FROM registrations WHERE at < ?')->execute([$issuedAt - self::REGISTRATION_WINDOW]);
            if ((int)$pdo->query('SELECT COUNT(*) FROM registrations')->fetchColumn() >= self::MAX_REGISTRATIONS_PER_HOUR) {
                $pdo->exec('COMMIT');
                return 'rate';
            }
            // Registration is open to anyone, so a full table must not lock the owner out for good:
            // a client older than a day with no live token and no pending request is dropped first.
            $pdo->prepare(
                'DELETE FROM clients WHERE issued_at < ?'
                . ' AND client_id NOT IN (SELECT client_id FROM tokens WHERE revoked = 0 AND expires_at >= ?)'
                . ' AND client_id NOT IN (SELECT client_id FROM auth_requests WHERE expires_at >= ?)'
            )->execute([$issuedAt - self::STALE_CLIENT_SECONDS, $issuedAt, $issuedAt]);
            if ((int)$pdo->query('SELECT COUNT(*) FROM clients')->fetchColumn() >= self::MAX_CLIENTS) {
                $pdo->exec('COMMIT');
                return 'cap';
            }
            $stmt = $pdo->prepare('INSERT INTO clients (client_id, client_name, redirect_uris, issued_at) VALUES (?, ?, ?, ?)');
            $stmt->execute([$clientId, $clientName, (string)json_encode($redirectUris), $issuedAt]);
            $pdo->prepare('INSERT INTO registrations (at) VALUES (?)')->execute([$issuedAt]);
            $pdo->exec('COMMIT');
            return null;
        } catch (\Throwable $e) {
            $pdo->exec('ROLLBACK');
            throw $e;
        }
    }

    // -- auth requests ----------------------------------------------------------------------

    /** @param array{request_id_hash: string, client_id: string, redirect_uri: string, code_challenge: string, state: ?string, resource: ?string, expires_at: int} $req */
    public function create_auth_request(array $req, int $now): bool
    {
        $pdo = $this->db();
        // Any registered client can open the form, so this unauthenticated write prunes and is capped.
        $pdo->prepare('DELETE FROM auth_requests WHERE expires_at < ?')->execute([$now]);
        // Used codes outlive their 60 s so a late replay still revokes the tokens issued from them.
        $pdo->prepare('DELETE FROM codes WHERE expires_at < ?')->execute([$now - McpConfig::refresh_ttl()]);
        $pdo->prepare('DELETE FROM tokens WHERE expires_at < ?')->execute([$now]);
        if ((int)$pdo->query('SELECT COUNT(*) FROM auth_requests')->fetchColumn() >= self::MAX_PENDING_AUTH_REQUESTS) {
            return false;
        }
        $stmt = $pdo->prepare(
            'INSERT INTO auth_requests (request_id_hash, client_id, redirect_uri, code_challenge, state, resource, expires_at) VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$req['request_id_hash'], $req['client_id'], $req['redirect_uri'], $req['code_challenge'], $req['state'], $req['resource'], $req['expires_at']]);
        return true;
    }

    /** @return array{client_id: string, redirect_uri: string, code_challenge: string, state: ?string, resource: ?string, expires_at: int, used: int}|null */
    public function find_auth_request(string $hash): ?array
    {
        $stmt = $this->db()->prepare('SELECT client_id, redirect_uri, code_challenge, state, resource, expires_at, used FROM auth_requests WHERE request_id_hash = ?');
        $stmt->execute([$hash]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : [
            'client_id' => (string)$row['client_id'],
            'redirect_uri' => (string)$row['redirect_uri'],
            'code_challenge' => (string)$row['code_challenge'],
            'state' => is_string($row['state']) ? $row['state'] : null,
            'resource' => is_string($row['resource']) ? $row['resource'] : null,
            'expires_at' => (int)$row['expires_at'],
            'used' => (int)$row['used'],
        ];
    }

    public function consume_auth_request(string $hash): void
    {
        $this->db()->prepare('UPDATE auth_requests SET used = 1 WHERE request_id_hash = ?')->execute([$hash]);
    }

    // -- codes ------------------------------------------------------------------------------

    public function issue_code(string $codeHash, string $clientId, string $redirectUri, string $codeChallenge, int $expiresAt, string $scope): void
    {
        $stmt = $this->db()->prepare('INSERT INTO codes (code_hash, client_id, redirect_uri, code_challenge, expires_at, scope) VALUES (?, ?, ?, ?, ?, ?)');
        $stmt->execute([$codeHash, $clientId, $redirectUri, $codeChallenge, $expiresAt, $scope]);
    }

    // -- failures (global passphrase lockout) ----------------------------------------------

    public function recent_failures(int $now): int
    {
        $pdo = $this->db();
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $pdo->prepare('DELETE FROM failures WHERE at < ?')->execute([$now - self::FAILURE_WINDOW]);
            $count = (int)$pdo->query('SELECT COUNT(*) FROM failures')->fetchColumn();
            $pdo->exec('COMMIT');
            return $count;
        } catch (\Throwable $e) {
            $pdo->exec('ROLLBACK');
            throw $e;
        }
    }

    /**
     * Reserves one passphrase attempt before it is checked, so concurrent submissions cannot exceed the caps.
     * The reservation is a failure row until release_attempt() removes it after a correct approval.
     *
     * @return array{status: 'ok'|'locked'|'invalid', failure_id?: int, attempts?: int}
     */
    public function reserve_attempt(string $requestHash, int $now): array
    {
        $pdo = $this->db();
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $pdo->prepare('DELETE FROM failures WHERE at < ?')->execute([$now - self::FAILURE_WINDOW]);
            if ((int)$pdo->query('SELECT COUNT(*) FROM failures')->fetchColumn() >= self::MAX_LOCKOUT_FAILURES) {
                $pdo->exec('COMMIT');
                return ['status' => 'locked'];
            }
            $stmt = $pdo->prepare('SELECT attempts FROM auth_requests WHERE request_id_hash = ? AND used = 0 AND expires_at > ?');
            $stmt->execute([$requestHash, $now]);
            $attempts = $stmt->fetchColumn();
            if ($attempts === false || (int)$attempts >= self::MAX_ATTEMPTS_PER_REQUEST) {
                $pdo->exec('COMMIT');
                return ['status' => 'invalid'];
            }
            $pdo->prepare('UPDATE auth_requests SET attempts = attempts + 1 WHERE request_id_hash = ?')->execute([$requestHash]);
            $pdo->prepare('INSERT INTO failures (at) VALUES (?)')->execute([$now]);
            $failureId = (int)$pdo->lastInsertId();
            $pdo->exec('COMMIT');
            return ['status' => 'ok', 'failure_id' => $failureId, 'attempts' => (int)$attempts + 1];
        } catch (\Throwable $e) {
            $pdo->exec('ROLLBACK');
            throw $e;
        }
    }

    public function release_attempt(int $failureId): void
    {
        $this->db()->prepare('DELETE FROM failures WHERE rowid = ?')->execute([$failureId]);
    }

    // -- code exchange / refresh rotation --------------------------------------------------

    /** @return array{ok: bool, access_token?: string, refresh_token?: string, scope?: string, error?: string} */
    public function exchange_code(string $codeHash, string $clientId, string $redirectUri, string $verifierChallenge, int $now): array
    {
        $pdo = $this->db();
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $stmt = $pdo->prepare('SELECT id, client_id, redirect_uri, code_challenge, expires_at, used, scope FROM codes WHERE code_hash = ?');
            $stmt->execute([$codeHash]);
            $code = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($code === false) {
                $pdo->exec('COMMIT');
                return ['ok' => false, 'error' => 'invalid_grant'];
            }
            $codeId = (int)$code['id'];
            if ((int)$code['used'] !== 0) {
                // Reusing a code revokes every token ever issued from it.
                $pdo->prepare('UPDATE tokens SET revoked = 1 WHERE family_id = ?')->execute([$codeId]);
                $pdo->exec('COMMIT');
                return ['ok' => false, 'error' => 'invalid_grant'];
            }
            if ((int)$code['expires_at'] <= $now || (string)$code['client_id'] !== $clientId || (string)$code['redirect_uri'] !== $redirectUri) {
                $pdo->exec('COMMIT');
                return ['ok' => false, 'error' => 'invalid_grant'];
            }
            if (!hash_equals((string)$code['code_challenge'], $verifierChallenge)) {
                $pdo->exec('COMMIT');
                return ['ok' => false, 'error' => 'invalid_grant'];
            }
            $pdo->prepare('UPDATE codes SET used = 1 WHERE id = ?')->execute([$codeId]);
            $scope = (string)$code['scope'];
            [$access, $refresh] = $this->insert_tokens($pdo, $clientId, $codeId, $now, $scope);
            $pdo->exec('COMMIT');
            return ['ok' => true, 'access_token' => $access, 'refresh_token' => $refresh, 'scope' => $scope];
        } catch (\Throwable $e) {
            $pdo->exec('ROLLBACK');
            throw $e;
        }
    }

    /** @return array{ok: bool, access_token?: string, refresh_token?: string, scope?: string, error?: string} */
    public function rotate_refresh(string $refreshHash, string $clientId, int $now): array
    {
        $pdo = $this->db();
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $stmt = $pdo->prepare('SELECT kind, client_id, family_id, expires_at, revoked, used, scope FROM tokens WHERE token_hash = ?');
            $stmt->execute([$refreshHash]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row === false || (string)$row['kind'] !== 'refresh' || (int)$row['revoked'] !== 0 || (string)$row['client_id'] !== $clientId) {
                $pdo->exec('COMMIT');
                return ['ok' => false, 'error' => 'invalid_grant'];
            }
            $familyId = (int)$row['family_id'];
            if ((int)$row['used'] !== 0) {
                // Presenting an already-rotated refresh token revokes the whole family.
                $pdo->prepare('UPDATE tokens SET revoked = 1 WHERE family_id = ?')->execute([$familyId]);
                $pdo->exec('COMMIT');
                return ['ok' => false, 'error' => 'invalid_grant'];
            }
            if ((int)$row['expires_at'] <= $now) {
                $pdo->exec('COMMIT');
                return ['ok' => false, 'error' => 'invalid_grant'];
            }
            $pdo->prepare('UPDATE tokens SET used = 1 WHERE token_hash = ?')->execute([$refreshHash]);
            $scope = (string)$row['scope'];
            [$access, $refresh] = $this->insert_tokens($pdo, $clientId, $familyId, $now, $scope);
            $pdo->exec('COMMIT');
            return ['ok' => true, 'access_token' => $access, 'refresh_token' => $refresh, 'scope' => $scope];
        } catch (\Throwable $e) {
            $pdo->exec('ROLLBACK');
            throw $e;
        }
    }

    /** @return array{client_id: string, scope: string}|null */
    public function authenticate_token(string $hash, int $now): ?array
    {
        $stmt = $this->db()->prepare('SELECT client_id, kind, revoked, expires_at, scope FROM tokens WHERE token_hash = ?');
        $stmt->execute([$hash]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false || (string)$row['kind'] !== 'access' || (int)$row['revoked'] !== 0 || (int)$row['expires_at'] <= $now) {
            return null;
        }
        return ['client_id' => (string)$row['client_id'], 'scope' => (string)$row['scope']];
    }

    /** @return array{string, string} the plaintext access and refresh tokens */
    private function insert_tokens(PDO $pdo, string $clientId, int $familyId, int $now, string $scope): array
    {
        $access = self::secret(32);
        $refresh = self::secret(32);
        $stmt = $pdo->prepare('INSERT INTO tokens (token_hash, kind, client_id, family_id, expires_at, revoked, used, scope) VALUES (?, ?, ?, ?, ?, 0, 0, ?)');
        $stmt->execute([hash('sha256', $access), 'access', $clientId, $familyId, $now + McpConfig::access_ttl(), $scope]);
        $stmt->execute([hash('sha256', $refresh), 'refresh', $clientId, $familyId, $now + McpConfig::refresh_ttl(), $scope]);
        return [$access, $refresh];
    }

    // -- /mcp rate limit (rolling 60 s, shared across PHP workers) -------------------------

    /** @return array<string, mixed>|null */
    public static function rate_limit(): ?array
    {
        $store = new self();
        $pdo = $store->db();
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $now = microtime(true);
            $pdo->prepare('DELETE FROM rate WHERE at < ?')->execute([$now - 60]);
            if ((int)$pdo->query('SELECT COUNT(*) FROM rate')->fetchColumn() >= McpConfig::rate_limit()) {
                $pdo->exec('COMMIT');
                return ['_http' => 429, 'error' => 'rate_limited'];
            }
            $pdo->prepare('INSERT INTO rate (at) VALUES (?)')->execute([$now]);
            $pdo->exec('COMMIT');
            return null;
        } catch (\Throwable $e) {
            $pdo->exec('ROLLBACK');
            throw $e;
        }
    }

    // -- write tools: rate limit and audit -------------------------------------------------

    /** Counts one write unless MCP_WRITE_RATE_LIMIT calls already ran in the window; true when counted. */
    public static function reserve_write(int $now): bool
    {
        $pdo = (new self())->db();
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $pdo->prepare('DELETE FROM write_rate WHERE at <= ?')->execute([$now - self::WRITE_RATE_WINDOW]);
            if ((int)$pdo->query('SELECT COUNT(*) FROM write_rate')->fetchColumn() >= McpConfig::write_rate_limit()) {
                $pdo->exec('COMMIT');
                return false;
            }
            $pdo->prepare('INSERT INTO write_rate (at) VALUES (?)')->execute([$now]);
            $pdo->exec('COMMIT');
            return true;
        } catch (\Throwable $e) {
            $pdo->exec('ROLLBACK');
            throw $e;
        }
    }

    /** @param array{at: int, client: string, tool: string, target: string, option: ?int, label: ?string, answers: ?int, text_chars: ?int, outcome: string, detail: ?string, params?: ?string} $row
     * @return int the new row's id
     */
    public static function audit_write(array $row): int
    {
        $pdo = (new self())->db();
        $pdo->prepare('DELETE FROM write_audit WHERE at < ?')->execute([$row['at'] - self::AUDIT_RETENTION]);
        $pdo->prepare(
            'INSERT INTO write_audit (at, client, tool, target, option, label, answers, text_chars, outcome, detail, params) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$row['at'], $row['client'], $row['tool'], $row['target'], $row['option'], $row['label'], $row['answers'], $row['text_chars'], $row['outcome'], $row['detail'], $row['params'] ?? null]);
        return (int)$pdo->lastInsertId();
    }

    /** Records the final outcome of a row written as `pending` before the host call. */
    public static function audit_finish(int $id, string $outcome, ?string $detail): void
    {
        (new self())->db()->prepare('UPDATE write_audit SET outcome = ?, detail = ? WHERE id = ?')->execute([$outcome, $detail, $id]);
    }
}
