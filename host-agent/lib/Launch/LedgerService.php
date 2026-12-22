<?php

declare(strict_types=1);

namespace HostAgent\Launch;

use HostAgent\Stores\LaunchLedgerStore;

/**
 * Read-only host actions over the launch ledger: `ledger_list` and
 * `ledger_show`. Nothing here writes; the ledger outlives the sidecar, so a
 * killed, archived or reaped conversation is found like a live one.
 *
 * ledger_list request keys (all optional):
 *   task_id   int   >= 1
 *   workdir   string non-empty
 *   since     int   unix seconds >= 0; rows last seen at or after it
 *   archived  bool  true archived only, false live only, absent both
 *   agent     string non-empty
 *   limit     int   1..1000, default 100
 *
 * ledger_show request keys:
 *   target        string (required) conversation id or session name
 *   agent         string optional; picks the row when agents share a conversation id
 *   events_limit  int   1..1000, default 200
 */
class LedgerService
{
    private const DEFAULT_LIMIT = 100;

    private const DEFAULT_EVENTS = 200;

    private const MAX = 1000;

    /**
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public static function list(array $request): array
    {
        $filters = [];

        if (array_key_exists('task_id', $request)) {
            if (!self::int_between($request['task_id'], 1, PHP_INT_MAX)) {
                return self::refuse('task_id must be an integer of 1 or more');
            }
            $filters['task_id'] = $request['task_id'];
        }

        foreach (['workdir', 'agent'] as $key) {
            if (array_key_exists($key, $request)) {
                if (!is_string($request[$key]) || trim($request[$key]) === '') {
                    return self::refuse("{$key} must be a non-empty string");
                }
                $filters[$key] = $request[$key];
            }
        }

        if (array_key_exists('since', $request)) {
            if (!self::int_between($request['since'], 0, PHP_INT_MAX)) {
                return self::refuse('since must be an integer of unix seconds, 0 or more');
            }
            $filters['since'] = $request['since'];
        }

        if (array_key_exists('archived', $request)) {
            if (!is_bool($request['archived'])) {
                return self::refuse('archived must be true or false');
            }
            $filters['archived'] = $request['archived'];
        }

        $limit = self::DEFAULT_LIMIT;

        if (array_key_exists('limit', $request)) {
            if (!self::int_between($request['limit'], 1, self::MAX)) {
                return self::refuse('limit must be an integer from 1 to ' . self::MAX);
            }
            $limit = $request['limit'];
        }

        return ['ok' => true, 'rows' => LaunchLedgerStore::list($filters, $limit)];
    }

    /**
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public static function show(array $request): array
    {
        $eventsLimit = self::DEFAULT_EVENTS;

        if (array_key_exists('events_limit', $request)) {
            if (!self::int_between($request['events_limit'], 1, self::MAX)) {
                return self::refuse('events_limit must be an integer from 1 to ' . self::MAX);
            }
            $eventsLimit = $request['events_limit'];
        }

        $agent = $request['agent'] ?? null;

        if ($agent !== null && (!is_string($agent) || trim($agent) === '')) {
            return self::refuse('agent must be a non-empty string');
        }

        $found = self::resolve($request['target'] ?? '', $agent);

        if (!isset($found['row'])) {
            return $found;
        }

        $row = $found['row'];

        return [
            'ok' => true,
            'row' => $row,
            'events' => LaunchLedgerStore::events((string)$row['agent'], (string)$row['conversation_id'], $eventsLimit),
            'results' => LaunchLedgerStore::results((string)$row['agent'], (string)$row['conversation_id']),
        ];
    }

    /**
     * The row a target (conversation id, else session name) names. A row on success, else a refusal reply.
     *
     * @return array<string, mixed>
     */
    public static function resolve(mixed $target, ?string $agent = null): array
    {
        $target = is_string($target) ? trim($target) : '';

        if ($target === '') {
            return self::refuse('Needs a session name or conversation id');
        }

        $rows = LaunchLedgerStore::find($target);

        if ($rows === []) {
            $rows = LaunchLedgerStore::find_by_session_name($target);
        }

        if ($agent !== null) {
            $rows = array_values(array_filter($rows, static fn (array $row): bool => $row['agent'] === $agent));
        }

        if ($rows === []) {
            return self::refuse("No ledger row found for '{$target}'");
        }

        $agents = array_values(array_unique(array_map(static fn (array $row): string => (string)$row['agent'], $rows)));

        if ($agent === null && $rows[0]['conversation_id'] === $target && count($rows) > 1) {
            return self::refuse("Conversation '{$target}' has ledger rows for several agents (" . implode(', ', $agents) . '); pass agent to pick one');
        }

        return ['row' => $rows[0]];
    }

    /**
     * What `launch_show` returns for a conversation that has no tracked session any more.
     *
     * @return array<string, mixed>|null
     */
    public static function as_shown(string $target): ?array
    {
        $found = self::resolve($target);

        if (!isset($found['row'])) {
            return null;
        }

        $row = $found['row'];
        $archived = $row['archived_at'] !== null;

        return [
            'ok' => true,
            'name' => (string)($row['session_name'] ?? '') !== '' ? (string)$row['session_name'] : (string)$row['conversation_id'],
            'archived' => $archived,
            'status' => $archived ? 'archived' : 'unknown',
            'agent' => $row['agent'],
            'runtime' => $row['runtime'],
            'workdir' => $row['workdir'],
            'title' => $row['title'],
            'agent_session_id' => $row['conversation_id'],
            'task_id' => $row['task_id'],
            'tags' => $row['tags'],
            'ledger' => $row,
            'ledger_events' => LaunchLedgerStore::events((string)$row['agent'], (string)$row['conversation_id'], self::DEFAULT_EVENTS),
            'ledger_results' => LaunchLedgerStore::results((string)$row['agent'], (string)$row['conversation_id']),
            'record' => [],
        ];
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
