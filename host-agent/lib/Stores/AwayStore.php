<?php

declare(strict_types=1);

namespace HostAgent\Stores;

/**
 * Whether Andres is away: one `away` record while he is, and the newest finished one as `away_last`
 * (both in `global_state`). Callers pass the time and the snapshot; the store only keeps what it is given.
 *
 * @phpstan-type Snapshot list<array{name: string, conversation_id: ?string, bucket: string}>
 * @phpstan-type Away array{since: int, until: ?int, note: ?string, snapshot: Snapshot}
 * @phpstan-type LastAway array{since: int, until: ?int, note: ?string, back_at: int, snapshot: Snapshot}
 */
final class AwayStore
{
    private const KEY = 'away';
    private const LAST_KEY = 'away_last';

    /** @return Away|null */
    public static function get(): ?array
    {
        $record = GlobalStateStore::read(self::KEY);

        return $record === null ? null : self::away($record);
    }

    /**
     * Starts (or overwrites) the away record; `since` is $now.
     *
     * @param Snapshot $snapshot
     * @return Away
     */
    public static function set(?int $until, ?string $note, array $snapshot, int $now): array
    {
        $record = ['since' => $now, 'until' => $until, 'note' => $note, 'snapshot' => $snapshot];
        GlobalStateStore::write(self::KEY, $record);

        return $record;
    }

    /**
     * Ends the away: stores it as the last one and returns it; null (and nothing stored) when not away.
     *
     * @return LastAway|null
     */
    public static function clear(int $now): ?array
    {
        $away = self::get();

        if ($away === null) {
            return null;
        }

        $last = ['since' => $away['since'], 'until' => $away['until'], 'note' => $away['note'], 'back_at' => $now, 'snapshot' => $away['snapshot']];
        GlobalStateStore::write(self::LAST_KEY, $last);
        GlobalStateStore::delete(self::KEY);

        return $last;
    }

    /** @return LastAway|null */
    public static function last(): ?array
    {
        $record = GlobalStateStore::read(self::LAST_KEY);

        if ($record === null) {
            return null;
        }

        return ['since' => (int)($record['since'] ?? 0), 'until' => self::int_or_null($record['until'] ?? null), 'note' => self::string_or_null($record['note'] ?? null), 'back_at' => (int)($record['back_at'] ?? 0), 'snapshot' => self::snapshot($record['snapshot'] ?? null)];
    }

    /**
     * @param array<string, mixed> $record
     * @return Away
     */
    private static function away(array $record): array
    {
        return ['since' => (int)($record['since'] ?? 0), 'until' => self::int_or_null($record['until'] ?? null), 'note' => self::string_or_null($record['note'] ?? null), 'snapshot' => self::snapshot($record['snapshot'] ?? null)];
    }

    /** @return Snapshot */
    private static function snapshot(mixed $value): array
    {
        $out = [];

        foreach (is_array($value) ? $value : [] as $entry) {
            if (is_array($entry) && is_string($entry['name'] ?? null)) {
                $out[] = ['name' => $entry['name'], 'conversation_id' => self::string_or_null($entry['conversation_id'] ?? null), 'bucket' => is_string($entry['bucket'] ?? null) ? $entry['bucket'] : 'idle'];
            }
        }

        return $out;
    }

    private static function int_or_null(mixed $value): ?int
    {
        return is_int($value) ? $value : null;
    }

    private static function string_or_null(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }
}
