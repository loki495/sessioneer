<?php

declare(strict_types=1);

namespace HostAgent\Services;

/**
 * Names how a listed session stands, from stored data only (a `list` row plus its session record), never from
 * timing and never with a model. The read-only MCP tools report this instead of raw status so a remote caller can
 * tell "finished" from "ran out of quota" from "waiting for an answer".
 *
 * States: `working`, `blocked_permission`, `blocked_question`, `quota`, `errored`, `finished`, `unknown`.
 * `killed` is not derived: no stored field records a kill, and a killed session leaves the list.
 *
 * @phpstan-type Record array<string, array{value: mixed, at: int}>
 */
final class EndStateService
{
    public const QUOTA_PATTERN = '/(?:usage|session|weekly|daily) limit|rate.?limit|quota|limit (?:reached|exceeded)|hit your (?:[\w-]+ )?limit|too many requests|\b429\b/i';

    /**
     * @param array<string, mixed> $row a `list` row (after the flow overlay, so `quota_exhausted` is present)
     * @param array<string, array{value: mixed, at: int}> $record the session's stored record
     * @param int|null $quotaResetAt unix time the session's account quota resets, when stored
     * @return array{state: string, reason: ?string, reset_at: ?int}
     */
    public static function classify(array $row, array $record, ?int $quotaResetAt = null): array
    {
        $error = is_string($row['last_turn_error'] ?? null) ? trim($row['last_turn_error']) : '';
        $blocked = is_string($row['blocked_reason'] ?? null) && $row['blocked_reason'] !== '';
        $state = is_string($record['state']['value'] ?? null) ? $record['state']['value'] : '';

        if ($blocked) {
            $question = is_string($row['prompt_tool_name'] ?? null) && $row['prompt_tool_name'] === 'AskUserQuestion'
                || !empty($row['prompt_questions']);

            return self::result($question ? 'blocked_question' : 'blocked_permission', (string)$row['blocked_reason']);
        }

        if (($row['working'] ?? false) === true) {
            return self::result('working', null);
        }

        $quota = ($row['quota_exhausted'] ?? null) === true || ($error !== '' && preg_match(self::QUOTA_PATTERN, $error) === 1);

        if ($quota) {
            return self::result('quota', $error !== '' ? $error : null, $quotaResetAt);
        }

        if ($error !== '') {
            return self::result('errored', $error);
        }

        if (StatusLine::is_waiting_on_andres($state)) {
            return self::result('blocked_question', $state);
        }

        if (($row['status'] ?? null) === 'idle' || ($row['working'] ?? null) === false) {
            return self::result('finished', null);
        }

        return self::result('unknown', null);
    }

    /** @return array{state: string, reason: ?string, reset_at: ?int} */
    private static function result(string $state, ?string $reason, ?int $resetAt = null): array
    {
        return ['state' => $state, 'reason' => $reason, 'reset_at' => $resetAt];
    }
}
