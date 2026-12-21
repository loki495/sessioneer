<?php

declare(strict_types=1);

namespace HostAgent\SessionFlow;

use HostAgent\Services\Config;
use HostAgent\Services\EndStateService;
use HostAgent\Services\SessionWakeService;
use HostAgent\Services\TranscriptRouter;
use HostAgent\Stores\CutoffWakeStore;
use HostAgent\Stores\SessionStatusStore;
use HostAgent\Stores\SidecarStore;

/**
 * Safety net for a turn the quota cut off: when an idle session ended on a quota error and no wake is pending,
 * queue the reset wake. Each cutoff is decided once (CutoffWakeStore); a failed queue is not stored, so the next
 * tick retries it.
 */
final class CutoffWake
{
    private const MAX_RESET_AHEAD_SECONDS = 8 * 86400;
    private const TRANSCRIPT_TAIL_BYTES = 65536;

    public static function enabled(): bool
    {
        return Config::sessioneer_config('FLOW_CUTOFF_WAKE_ENABLED', '1') !== '0';
    }

    /** @return array<string, mixed> */
    public static function live(): array
    {
        return [
            'now' => time(),
            'status_at' => static fn (string $name): ?int => SessionStatusStore::read_status($name)['updated_at'] ?? null,
            'transcript_cutoff' => static fn (array $row): ?array => self::read_transcript_cutoff($row),
            'receiver' => static fn (string $name): ?string => SidecarStore::read_sidecar($name)['rotated_to'] ?? null,
            'pending_wakes' => static function (string $conversation): ?int {
                $list = SessionWakeService::list($conversation);

                if (!$list['ok']) {
                    return null;
                }

                return count(array_filter($list['wakes'] ?? [], static fn (array $wake): bool => $wake['state'] !== 'running'));
            },
            'stored_reset' => static fn (string $name): ?int => ResetSchedule::pressure_reset(
                $name,
                Thresholds::fromFile(Config::session_flow_thresholds_path())->get('QUOTA_GO_MAX'),
                time(),
            ),
            'schedule' => static fn (string $name, int $target): array => AutoWake::ensure_for_reset($name, $target),
            'max_age_minutes' => (int)Config::sessioneer_config('FLOW_CUTOFF_WAKE_MAX_AGE_MINUTES', '720'),
            'timezone' => SessionWakeService::system_timezone(),
            'log' => static function (string $message): void {
                error_log('sessioneer cutoff wake: ' . $message);
            },
        ];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param array<string, mixed> $deps
     * @return array<string, string> outcome per session name
     */
    public static function tick(array $rows, array $deps): array
    {
        $outcomes = [];

        foreach ($rows as $row) {
            $name = (string)($row['name'] ?? '');
            $conversation = (string)($row['agent_session_id'] ?? '');

            if ($name === '' || $conversation === '' || !in_array($row['agent'] ?? null, ['claude', 'codex'], true)
                || ($row['working'] ?? false) === true || !empty($row['blocked_reason'])) {
                continue;
            }

            $cutoff = self::detect($row, $name, $deps);

            if ($cutoff === null) {
                CutoffWakeStore::forget($conversation);

                continue;
            }

            $outcomes[$name] = self::decide($name, $conversation, $cutoff, $deps);
        }

        return $outcomes;
    }

    /**
     * @param list<string> $lines raw JSONL lines, newest last
     * @return array{key:string, text:string, at:int}|null
     */
    public static function transcript_cutoff_from_lines(array $lines): ?array
    {
        for ($i = count($lines) - 1; $i >= 0; $i--) {
            $entry = json_decode($lines[$i], true);

            if (!is_array($entry) || !in_array($entry['type'] ?? null, ['user', 'assistant'], true)) {
                continue;
            }

            if ($entry['type'] !== 'assistant' || ($entry['isApiErrorMessage'] ?? null) !== true
                || !(($entry['error'] ?? null) === 'rate_limit' || ($entry['apiErrorStatus'] ?? null) === 429)) {
                return null;
            }

            $text = '';

            foreach ((array)($entry['message']['content'] ?? []) as $part) {
                if (is_array($part) && ($part['type'] ?? null) === 'text') {
                    $text .= (string)($part['text'] ?? '');
                }
            }

            $time = (string)($entry['timestamp'] ?? '');
            $at = strtotime($time);
            $uuid = (string)($entry['uuid'] ?? '');

            return ['key' => $uuid !== '' ? $uuid : $time . $text, 'text' => $text, 'at' => $at === false ? time() : $at];
        }

        return null;
    }

    /** Reads "resets <when> (<IANA zone>)" as the next instant after $at, at most 8 days ahead. */
    public static function parse_reset(string $text, int $at, string $defaultTz): ?int
    {
        $pattern = '/resets\s+(?:([A-Za-z]{3,9})\.?\s+(\d{1,2}),?\s+)?(\d{1,2})(?::(\d{2}))?\s*([ap]m)\b(?:\s*\(([^)]+)\))?/i';

        if (preg_match($pattern, $text, $m) !== 1) {
            return null;
        }

        $hour = (int)$m[3];
        $minute = $m[4] === '' ? 0 : (int)$m[4];

        if ($hour < 1 || $hour > 12 || $minute > 59) {
            return null;
        }

        $hour = $hour % 12 + (strtolower($m[5]) === 'pm' ? 12 : 0);
        $zone = @timezone_open(trim($m[6] ?? '') !== '' ? trim($m[6]) : $defaultTz);

        if ($zone === false) {
            return null;
        }

        $from = (new \DateTimeImmutable('@' . $at))->setTimezone($zone);
        $target = null;

        if ($m[1] === '') {
            $target = $from->setTime($hour, $minute);

            if ($target->getTimestamp() <= $at) {
                $target = $target->modify('+1 day')->setTime($hour, $minute);
            }
        } else {
            $month = date_parse($m[1] . ' 1')['month'] ?? false;

            if (!is_int($month)) {
                return null;
            }

            foreach ([0, 1] as $offset) {
                $candidate = $from->setDate((int)$from->format('Y') + $offset, $month, (int)$m[2])->setTime($hour, $minute);

                if ($candidate->getTimestamp() > $at) {
                    $target = $candidate;

                    break;
                }
            }
        }

        if ($target === null || $target->getTimestamp() - $at > self::MAX_RESET_AHEAD_SECONDS) {
            return null;
        }

        return $target->getTimestamp();
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $deps
     * @return array{key:string, text:string, at:int}|null
     */
    private static function detect(array $row, string $name, array $deps): ?array
    {
        $error = trim((string)($row['last_turn_error'] ?? ''));

        if ($error !== '') {
            if (preg_match(EndStateService::QUOTA_PATTERN, $error) !== 1) {
                return null;
            }

            return ['key' => $error, 'text' => $error, 'at' => $deps['status_at']($name) ?? $deps['now']];
        }

        if (($row['agent'] ?? null) !== 'claude' || ($row['runtime'] ?? null) === 'headless') {
            return null;
        }

        return $deps['transcript_cutoff']($row);
    }

    /**
     * @param array{key:string, text:string, at:int} $cutoff
     * @param array<string, mixed> $deps
     */
    private static function decide(string $name, string $conversation, array $cutoff, array $deps): string
    {
        $key = hash('sha256', $conversation . "\n" . $cutoff['key']);
        $now = (int)$deps['now'];
        $stored = CutoffWakeStore::get($conversation);

        if ($stored !== null && $stored['cutoff_key'] === $key) {
            return 'seen';
        }

        $record = static function (string $outcome, ?int $job = null, ?int $at = null) use ($name, $conversation, $key): string {
            CutoffWakeStore::put($conversation, $name, $key, $outcome, $job, $at);

            return $outcome;
        };

        if ($cutoff['at'] < $now - (int)$deps['max_age_minutes'] * 60) {
            return $record('stale');
        }

        $receiver = $deps['receiver']($name);

        if ($receiver !== null && $receiver !== '') {
            return $record('receiver');
        }

        $pending = $deps['pending_wakes']($conversation);

        if ($pending === null) {
            $deps['log']("could not read the wake queue for {$name}; retrying on the next tick");

            return 'failed';
        }

        if ($pending > 0) {
            return $record('existing_wake');
        }

        $reset = $deps['stored_reset']($name) ?? self::parse_reset($cutoff['text'], $cutoff['at'], (string)$deps['timezone']);

        if ($reset === null) {
            $deps['log']("no reset time for the cutoff of {$name}; no wake queued");

            return $record('no_reset');
        }

        $result = $deps['schedule']($name, max($reset, $now));

        if (empty($result['ok'])) {
            $deps['log']("could not queue the wake for {$name}: " . (string)($result['message'] ?? 'unknown error'));

            return 'failed';
        }

        return $record('scheduled', isset($result['job']) ? (int)$result['job'] : null, isset($result['at']) ? (int)$result['at'] : null);
    }

    /**
     * @param array<string, mixed> $row
     * @return array{key:string, text:string, at:int}|null
     */
    private static function read_transcript_cutoff(array $row): ?array
    {
        $path = TranscriptRouter::find_transcript_path((string)$row['agent_session_id'], isset($row['profile']) ? (string)$row['profile'] : null);

        if ($path === null || !is_file($path)) {
            return null;
        }

        $handle = fopen($path, 'rb');

        if ($handle === false) {
            return null;
        }

        $size = (int)filesize($path);
        $start = max(0, $size - self::TRANSCRIPT_TAIL_BYTES);
        fseek($handle, $start);
        $tail = (string)stream_get_contents($handle);
        fclose($handle);
        $lines = explode("\n", $tail);

        if ($start > 0) {
            array_shift($lines);
        }

        return self::transcript_cutoff_from_lines($lines);
    }
}
