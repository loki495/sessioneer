<?php

declare(strict_types=1);

namespace HostAgent\Services;

use HostAgent\Stores\AwayStore;
use HostAgent\Stores\SessionStateStore;

/** The host actions behind Away and Back: `away_set`, `away_clear`, `away_status` and `digest`. They read the listing and never observe wait times. */
final class AwayActionService
{
    private const NOTE_LIMIT = 300;
    private const MAX_AHEAD_SECONDS = 30 * 86400;

    /**
     * Starts the away, or (when already away) replaces its return time and note and keeps its start and snapshot.
     *
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public static function away_set(array $request): array
    {
        $now = time();
        $until = $request['until'] ?? null;

        if ($until !== null && (!is_int($until) || $until <= $now || $until > $now + self::MAX_AHEAD_SECONDS)) {
            return ['ok' => false, 'message' => 'The return time must be later than now and at most 30 days ahead'];
        }

        $note = self::note($request['note'] ?? null);
        $current = AwayStore::get();

        if ($current !== null) {
            return ['ok' => true, 'away' => AwayStore::set($until, $note, $current['snapshot'], $current['since'])];
        }

        $snapshot = [];

        foreach (self::rows($now) as $row) {
            $id = $row['agent_session_id'] ?? null;
            $snapshot[] = ['name' => (string)($row['name'] ?? ''), 'conversation_id' => is_string($id) && $id !== '' ? $id : null, 'bucket' => (string)($row['inbox']['bucket'] ?? 'idle')];
        }

        return ['ok' => true, 'away' => AwayStore::set($until, $note, $snapshot, $now)];
    }

    /** @return array<string, mixed> */
    public static function away_clear(): array
    {
        $now = time();
        $last = AwayStore::clear($now);

        if ($last === null) {
            return ['ok' => false, 'message' => 'Not away'];
        }

        return ['ok' => true, 'away' => $last, 'digest' => self::digest_for($last['since'], $last, $now)];
    }

    /** @return array<string, mixed> */
    public static function away_status(): array
    {
        return ['ok' => true, 'away' => AwayStore::get(), 'last_away' => AwayStore::last()];
    }

    /**
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public static function digest(array $request): array
    {
        $now = time();
        $requested = $request['since'] ?? null;

        if ($requested !== null && (!is_int($requested) || $requested < 1 || $requested > $now)) {
            return ['ok' => false, 'message' => 'since must be a unix time that is not in the future'];
        }

        $away = AwayStore::get();
        $last = AwayStore::last();
        $since = DigestService::resolve_since($requested, $away, $last, $now);
        $belongs = $away !== null && $away['since'] === $since ? $away : ($last !== null && $last['since'] === $since ? $last : null);

        return ['ok' => true, 'digest' => self::digest_for($since, $belongs, $now)];
    }

    /**
     * @param array<string, mixed>|null $away
     * @return array<string, mixed>
     */
    private static function digest_for(int $since, ?array $away, int $now): array
    {
        $rows = self::rows($now);
        $listed = array_values(array_filter(array_column($rows, 'agent_session_id'), 'is_string'));

        $snapshotIds = [];

        foreach (is_array($away['snapshot'] ?? null) ? $away['snapshot'] : [] as $entry) {
            if (is_string($entry['conversation_id'] ?? null) && $entry['conversation_id'] !== '') {
                $snapshotIds[] = $entry['conversation_id'];
            }
        }

        return DigestService::build($rows, SessionStateStore::changed_since($since, $listed), $away, $since, $now, SessionStateStore::ids_with_state($snapshotIds));
    }

    /**
     * The same rows the dashboard shows, annotated with the stored wait times left alone.
     *
     * @return list<array<string, mixed>>
     */
    private static function rows(int $now): array
    {
        return InboxService::annotate(\sessioneer_digest_listing(), $now, false);
    }

    private static function note(mixed $note): ?string
    {
        if (!is_string($note)) {
            return null;
        }

        $note = trim((string)preg_replace('/[\r\n]+/', ' ', mb_scrub($note)));

        return $note === '' ? null : mb_substr($note, 0, self::NOTE_LIMIT);
    }
}
