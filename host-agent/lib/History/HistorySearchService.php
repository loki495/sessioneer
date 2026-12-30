<?php

declare(strict_types=1);

namespace HostAgent\History;

use HostAgent\Stores\LaunchLedgerStore;

/**
 * Read-only search over the imported history: the `history_search` host action.
 *
 * Request: q (required, trimmed, at most 200 characters, 1 to 10 whitespace-separated terms that must all
 * match), optional agent, workdir (exact, from the ledger row), task_id (>= 1, from the ledger row), since and
 * until (unix seconds, inclusive, compared with the entry's time) and limit (1..100, default 20).
 * Reply: {ok, matches, truncated}, newest first, entries with no time last.
 *
 * Every term is matched as literal text: with FTS5 it is a quoted phrase, and a case-insensitive LIKE on the
 * same term always runs too, so the reply does not depend on whether FTS5 exists. Matches carry a snippet from
 * the stored (already redacted) text, redacted once more; transcripts and other files are never read.
 */
final class HistorySearchService
{
    private const MAX_QUERY_CHARS = 200;

    private const MAX_TERMS = 10;

    private const DEFAULT_LIMIT = 20;

    private const MAX_LIMIT = 100;

    private const MAX_LEDGER_ROWS = 1000;

    private const SNIPPET_CHARS = 200;

    private const SNIPPET_LEAD = 80;

    /**
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public static function search(array $request): array
    {
        $q = $request['q'] ?? null;
        if (!is_string($q) || trim($q) === '') {
            return self::refuse('q must be a non-empty string');
        }
        $q = trim($q);
        if (!mb_check_encoding($q, 'UTF-8')) {
            return self::refuse('q must be valid UTF-8');
        }
        if (mb_strlen($q) > self::MAX_QUERY_CHARS) {
            return self::refuse('q must be at most ' . self::MAX_QUERY_CHARS . ' characters');
        }
        $terms = preg_split('/\s+/u', $q, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($terms === [] || count($terms) > self::MAX_TERMS) {
            return self::refuse('q must hold 1 to ' . self::MAX_TERMS . ' terms');
        }

        foreach (['agent', 'workdir'] as $key) {
            if (array_key_exists($key, $request) && (!is_string($request[$key]) || trim($request[$key]) === '')) {
                return self::refuse("{$key} must be a non-empty string");
            }
        }
        if (array_key_exists('task_id', $request) && !self::int_between($request['task_id'], 1, PHP_INT_MAX)) {
            return self::refuse('task_id must be an integer of 1 or more');
        }
        foreach (['since', 'until'] as $key) {
            if (array_key_exists($key, $request) && !self::int_between($request[$key], 0, PHP_INT_MAX)) {
                return self::refuse("{$key} must be an integer of unix seconds, 0 or more");
            }
        }
        $limit = self::DEFAULT_LIMIT;
        if (array_key_exists('limit', $request)) {
            if (!self::int_between($request['limit'], 1, self::MAX_LIMIT)) {
                return self::refuse('limit must be an integer from 1 to ' . self::MAX_LIMIT);
            }
            $limit = $request['limit'];
        }

        $where = [];
        $params = [];

        if (isset($request['workdir']) || isset($request['task_id'])) {
            $filters = [];
            foreach (['agent', 'workdir', 'task_id'] as $key) {
                if (isset($request[$key])) {
                    $filters[$key] = $request[$key];
                }
            }
            $pairs = [];
            foreach (LaunchLedgerStore::list($filters, self::MAX_LEDGER_ROWS) as $row) {
                $pairs[] = '(e.agent = ? AND e.conversation_id = ?)';
                $params[] = (string)$row['agent'];
                $params[] = (string)$row['conversation_id'];
            }
            if ($pairs === []) {
                return ['ok' => true, 'matches' => [], 'truncated' => false];
            }
            $where[] = '(' . implode(' OR ', $pairs) . ')';
        } elseif (isset($request['agent'])) {
            $where[] = 'e.agent = ?';
            $params[] = (string)$request['agent'];
        }

        if (isset($request['since'])) {
            $where[] = 'e.at >= ?';
            $params[] = (int)$request['since'];
        }
        if (isset($request['until'])) {
            $where[] = 'e.at <= ?';
            $params[] = (int)$request['until'];
        }

        foreach ($terms as $term) {
            $where[] = "e.text LIKE ? ESCAPE '\\'";
            $params[] = '%' . addcslashes($term, '\\%_') . '%';
        }

        $pdo = HistoryStore::db();
        $phrases = self::fts_phrases($terms);
        $useFts = $phrases !== [] && HistoryStore::fts_available();
        $sql = static fn (bool $fts): string => 'SELECT e.id, e.agent, e.conversation_id, e.role, e.kind, e.tool_name, e.at, e.text FROM history_entries e WHERE '
            . implode(' AND ', array_merge($fts ? ['e.id IN (SELECT rowid FROM history_fts WHERE history_fts MATCH ?)'] : [], $where))
            . ' ORDER BY e.at IS NULL, e.at DESC, e.id DESC LIMIT ' . ($limit + 1);

        $rows = null;
        if ($useFts) {
            try {
                $stmt = $pdo->prepare($sql(true));
                $stmt->execute(array_merge([implode(' AND ', $phrases)], $params));
                $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
            } catch (\PDOException) {
                $rows = null;
            }
        }
        if ($rows === null) {
            $stmt = $pdo->prepare($sql(false));
            $stmt->execute($params);
            $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        }

        $truncated = count($rows) > $limit;
        $matches = [];
        $ledger = [];
        foreach (array_slice($rows, 0, $limit) as $row) {
            $agent = (string)$row['agent'];
            $conversation = (string)$row['conversation_id'];
            $key = $agent . "\0" . $conversation;
            $ledger[$key] ??= LaunchLedgerStore::read($agent, $conversation);
            $led = $ledger[$key];
            $matches[] = [
                'agent' => $agent,
                'conversation_id' => $conversation,
                'entry_id' => (int)$row['id'],
                'role' => (string)$row['role'],
                'kind' => (string)$row['kind'],
                'tool_name' => $row['tool_name'] === null ? null : (string)$row['tool_name'],
                'at' => $row['at'] === null ? null : (int)$row['at'],
                'snippet' => self::snippet((string)$row['text'], $terms),
                'session_name' => self::text_or_null($led['session_name'] ?? null),
                'title' => self::text_or_null($led['title'] ?? null),
                'workdir' => self::text_or_null($led['workdir'] ?? null),
                'task_id' => isset($led['task_id']) ? (int)$led['task_id'] : null,
                'archived' => isset($led['archived_at']),
            ];
        }

        return ['ok' => true, 'matches' => $matches, 'truncated' => $truncated];
    }

    /**
     * Terms FTS5 can tokenize, each as a quoted phrase; a term made only of punctuation is left to the LIKE test.
     *
     * @param list<string> $terms
     * @return list<string>
     */
    private static function fts_phrases(array $terms): array
    {
        $phrases = [];
        foreach ($terms as $term) {
            if (preg_match('/[\p{L}\p{N}]/u', $term) === 1) {
                $phrases[] = '"' . str_replace('"', '""', $term) . '"';
            }
        }

        return $phrases;
    }

    /** @param list<string> $terms */
    private static function snippet(string $stored, array $terms): string
    {
        $text = HistoryText::redact($stored);
        $text = preg_replace('/[\x00-\x1f\x7f\x{80}-\x{9f}]/u', ' ', $text) ?? '';
        $length = mb_strlen($text);
        $at = 0;
        foreach ($terms as $term) {
            $found = mb_stripos($text, $term);
            if ($found !== false) {
                $at = $found;
                break;
            }
        }

        $start = max(0, $at - self::SNIPPET_LEAD);
        $end = min($length, $start + self::SNIPPET_CHARS);
        $start = max(0, min($start, $end - self::SNIPPET_CHARS));
        $cut = ($start > 0 ? '...' : '') . mb_substr($text, $start, $end - $start) . ($end < $length ? '...' : '');

        return HistoryText::redact($cut);
    }

    private static function text_or_null(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    private static function int_between(mixed $value, int $min, int $max): bool
    {
        return is_int($value) && $value >= $min && $value <= $max;
    }

    /** @return array{ok: false, message: string} */
    private static function refuse(string $message): array
    {
        return ['ok' => false, 'message' => $message];
    }
}
