<?php

declare(strict_types=1);

namespace HostAgent\Services;

use HostAgent\Stores\InboxWaitStore;

/**
 * Decides which needs-you and problem pushes a tick sends, from the annotated rows and the alerts already sent.
 * Pure: the stores, the clock and the push service belong to PushDeliveryService::check_and_send_alerts().
 */
final class PushAlertService
{
    private const KINDS = ['needs_you' => 'PUSH_LEVEL_NEEDS_YOU', 'finished' => 'PUSH_LEVEL_FINISHED', 'problem' => 'PUSH_LEVEL_PROBLEM'];
    private const LEVEL_DEFAULTS = ['needs_you' => 'now', 'finished' => 'digest', 'problem' => 'digest'];
    private const NEEDS_BUCKETS = ['needs_prompt', 'needs_run', 'needs_review', 'needs_decide'];
    private const DEFAULT_GRACE_SECONDS = 120;
    private const MAX_GRACE_SECONDS = 3600;

    /**
     * Per kind, `now` (push) or `digest` (the digest shows it); an unknown value means that kind's default.
     * Read on every call, so the timer sees a changed environment without a restart.
     *
     * @return array{needs_you: string, finished: string, problem: string}
     */
    public static function levels(): array
    {
        $levels = self::LEVEL_DEFAULTS;

        foreach (self::KINDS as $kind => $variable) {
            $value = strtolower(trim(Config::sessioneer_config($variable, '')));

            if ($value === 'now' || $value === 'digest') {
                $levels[$kind] = $value;
            }
        }

        return $levels;
    }

    /** Seconds a wait must have lasted before it pushes while Andres is present. */
    public static function grace(): int
    {
        $value = trim(Config::sessioneer_config('PUSH_PRESENT_GRACE_SECONDS', ''));

        if ($value === '' || preg_match('/^-?\d+$/', $value) !== 1) {
            return self::DEFAULT_GRACE_SECONDS;
        }

        return max(0, min(self::MAX_GRACE_SECONDS, (int)$value));
    }

    /**
     * @param list<array<string, mixed>> $annotatedRows rows with `inbox` (and `record`) from InboxService::annotate()
     * @param array<string, array{key: string, sent_at: int}> $sentAlerts the stored alerts
     * @param array{needs_you?: string, finished?: string, problem?: string} $levels
     * @return array{send: list<array{name: string, kind: string, title: string, body: string, actions: array{session: string, approve_option: int, deny_option: int}|null, url: string}>, alerts: array<string, array{key: string, sent_at: int}>}
     */
    public static function plan(array $annotatedRows, bool $away, array $sentAlerts, bool $seeded, int $now, array $levels, int $grace): array
    {
        $send = [];
        $alerts = [];

        foreach ($annotatedRows as $row) {
            $name = is_string($row['name'] ?? null) ? $row['name'] : '';
            $bucket = $row['inbox']['bucket'] ?? null;

            if ($name === '') {
                continue;
            }

            // An unknown quota reading (the read failed this tick) is not a recovery: only a real false clears the alert.
            if (!in_array($bucket, [...self::NEEDS_BUCKETS, 'problem'], true)) {
                if (($sentAlerts[$name]['key'] ?? null) === 'p:quota' && array_key_exists('quota_exhausted', $row) && $row['quota_exhausted'] === null) {
                    $alerts[$name] = $sentAlerts[$name];
                }

                continue;
            }

            $kind = $bucket === 'problem' ? 'problem' : 'needs_you';
            $key = $kind === 'needs_you' ? self::wait_key($row, (string)$bucket) : self::problem_key($row);
            $prior = $sentAlerts[$name] ?? null;

            // Closing the newest ask can leave an older one as the newest open; it was announced when it was asked.
            $ask = str_starts_with($key, 'a:') ? InboxService::open_asks($row['record'] ?? [])[0] ?? null : null;

            if ($prior !== null && ($prior['key'] === $key || ($ask !== null && str_starts_with($prior['key'], 'a:') && $ask['asked_at'] <= $prior['sent_at']))) {
                $alerts[$name] = $prior;

                continue;
            }

            // A wait with no known start is announced rather than held back: a missed alert costs more than an early one.
            $since = $row['inbox']['since'] ?? null;
            $due = !$seeded || $kind === 'problem' || $away || !is_int($since) || $now - $since >= $grace;

            if (!$due) {
                if ($prior !== null) {
                    $alerts[$name] = $prior;
                }

                continue;
            }

            $alerts[$name] = ['key' => $key, 'sent_at' => $now];

            if ($seeded && ($levels[$kind] ?? self::LEVEL_DEFAULTS[$kind]) === 'now') {
                $send[] = self::notification($row, $name, $kind, (string)$bucket);
            }
        }

        return ['send' => $send, 'alerts' => $alerts];
    }

    /** @param array<string, mixed> $row */
    private static function wait_key(array $row, string $bucket): string
    {
        $promptKey = InboxWaitStore::key_for($row);

        if ($promptKey !== null) {
            return $promptKey;
        }

        $ask = InboxService::open_asks($row['record'] ?? [])[0] ?? null;

        if ($ask !== null) {
            return 'a:' . $ask['id'];
        }

        $state = is_array($row['record']['state'] ?? null) ? $row['record']['state'] : [];

        // The bucket is in the hash so a wait that moves between run, review and decide pushes again.
        return 's:' . sha1($bucket . "\0" . (string)($state['value'] ?? '') . "\0" . (string)($state['at'] ?? ''));
    }

    /** @param array<string, mixed> $row */
    private static function problem_key(array $row): string
    {
        $error = is_string($row['last_turn_error'] ?? null) ? $row['last_turn_error'] : '';

        return 'p:' . ($error !== '' ? sha1($error) : 'quota');
    }

    /**
     * @param array<string, mixed> $row
     * @return array{name: string, kind: string, title: string, body: string, actions: array{session: string, approve_option: int, deny_option: int}|null, url: string}
     */
    private static function notification(array $row, string $name, string $kind, string $bucket): array
    {
        $actions = null;

        if ($kind === 'problem') {
            $title = NotificationContentBuilder::push_problem_title($row);
            $body = NotificationContentBuilder::push_problem_body($row);
        } elseif (is_string($row['blocked_reason'] ?? null) && $row['blocked_reason'] !== '') {
            $title = NotificationContentBuilder::push_blocked_title($row);

            $body = NotificationContentBuilder::push_blocked_body($row);
            $actions = PushDeliveryService::approve_deny_actions($name, is_array($row['prompt_options'] ?? null) ? $row['prompt_options'] : []);
        } elseif (InboxService::open_asks($row['record'] ?? []) !== []) {
            $title = NotificationContentBuilder::push_ask_title($row);
            $body = NotificationContentBuilder::push_ask_body($row);
        } else {
            $title = NotificationContentBuilder::push_waiting_title($row, str_starts_with($bucket, 'needs_') ? substr($bucket, 6) : null);
            $body = NotificationContentBuilder::push_waiting_body($row);
        }

        return ['name' => $name, 'kind' => $kind, 'title' => $title, 'body' => $body, 'actions' => $actions, 'url' => '/session?session=' . urlencode($name)];
    }
}
