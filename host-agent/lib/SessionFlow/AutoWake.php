<?php

declare(strict_types=1);

namespace HostAgent\SessionFlow;

use HostAgent\Launch\SessionControl;
use HostAgent\Services\Config;
use HostAgent\Services\SessionWakeService;
use HostAgent\Stores\AutoWakeStore;
use HostAgent\Stores\SidecarStore;

/**
 * The flow_auto_wake host action: keep one reset wake queued for a session whose account is under quota
 * pressure, so a hard cutoff still gets resumed. The wake is recorded in AutoWakeStore, and only a recorded
 * job is ever cancelled (turn end, rotation, kill or archive); a wake someone queued by hand is left alone.
 */
final class AutoWake
{
    // A rolling-window reset drifts a second per second, so a target this close counts as the same one.
    private const MOVE_TOLERANCE_SECONDS = 120;

    /** @return array{ok:bool, state?:string, message?:string, job?:int, at?:int, manual?:bool} */
    public static function ensure(string $session, ?int $now = null): array
    {
        $now ??= time();
        $found = self::resolve_conversation($session);

        if (isset($found['error'])) {
            return $found['error'];
        }

        $floor = Thresholds::fromFile(Config::session_flow_thresholds_path())->get('QUOTA_GO_MAX');
        $reset = ResetSchedule::pressure_reset($found['name'], $floor, $now);

        if ($reset === null) {
            return ['ok' => true, 'state' => 'none'];
        }

        return self::queue_for_reset($found['name'], $found['conversation'], $reset, $now);
    }

    /**
     * Same bookkeeping as ensure() for a reset the caller already knows, e.g. one read from a cutoff error.
     *
     * @return array{ok:bool, state?:string, message?:string, job?:int, at?:int, manual?:bool}
     */
    public static function ensure_for_reset(string $session, int $reset, ?int $now = null): array
    {
        $now ??= time();
        $found = self::resolve_conversation($session);

        return isset($found['error']) ? $found['error'] : self::queue_for_reset($found['name'], $found['conversation'], $reset, $now);
    }

    /**
     * @return array{name:string, conversation:string}|array{error:array{ok:bool, message:string}}
     */
    private static function resolve_conversation(string $session): array
    {
        $name = trim($session) === '' ? null : SessionControl::resolve($session);

        if ($name === null) {
            return ['error' => ['ok' => false, 'message' => "Session {$session} not found"]];
        }

        $conversation = (string)(SidecarStore::read_sidecar($name)['agent_session_id'] ?? '');

        if ($conversation === '') {
            return ['error' => ['ok' => false, 'message' => "Session {$name} has no conversation yet, so there is nothing to wake"]];
        }

        return ['name' => $name, 'conversation' => $conversation];
    }

    /** @return array{ok:bool, state?:string, message?:string, job?:int, at?:int, manual?:bool} */
    private static function queue_for_reset(string $name, string $conversation, int $reset, int $now): array
    {
        $health = SessionWakeService::atd_health();

        if (!$health['ok']) {
            return ['ok' => false, 'message' => $health['message']];
        }

        // The next whole minute at or after the reset plus a minute, as ResetSchedule queues it.
        $at = intdiv($reset + 60 + 59, 60) * 60;

        return SessionWakeService::with_schedule_lock(static fn (): array => self::ensure_locked($name, $conversation, $at, $now));
    }

    /**
     * Removes the conversation's automatic wake when it is still pending, targets that conversation and carries
     * the reset prompt. The record is always forgotten. Never throws.
     */
    public static function cancel(string $conversation, string $reason): bool
    {
        $record = AutoWakeStore::get($conversation);

        if ($record === null) {
            return false;
        }

        try {
            $wake = SessionWakeService::show($record['job']);

            if (($wake['wake'] ?? null) !== null && self::is_own_pending($wake['wake'], $conversation)) {
                $removed = SessionWakeService::cancel($record['job']);

                if (!$removed['ok']) {
                    error_log("Sessioneer could not cancel the automatic wake {$record['job']} ({$reason}): {$removed['message']}");
                }
            } elseif (empty($wake['gone'])) {
                error_log("Sessioneer left the automatic wake {$record['job']} alone ({$reason}): " . ($wake['message'] ?? 'it is not this conversation\'s reset wake'));
            }
        } catch (\Throwable $e) {
            error_log("Sessioneer could not cancel the automatic wake {$record['job']} ({$reason}): " . $e->getMessage());
        }

        AutoWakeStore::forget($conversation);

        return true;
    }

    public static function cancel_session(string $session, string $reason): void
    {
        $conversation = (string)(SidecarStore::read_sidecar($session)['agent_session_id'] ?? '');

        if ($conversation !== '') {
            self::cancel($conversation, $reason);
        }
    }

    /** @return array{ok:bool, state?:string, message?:string, job?:int, at?:int, manual?:bool} */
    private static function ensure_locked(string $name, string $conversation, int $at, int $now): array
    {
        $old = null;
        $record = AutoWakeStore::get($conversation);

        if ($record !== null) {
            $found = SessionWakeService::show($record['job']);

            if (isset($found['wake']) && self::is_own_pending($found['wake'], $conversation)) {
                if (abs($found['wake']['at'] - $at) <= self::MOVE_TOLERANCE_SECONDS) {
                    return ['ok' => true, 'state' => 'existing', 'job' => $record['job'], 'at' => $found['wake']['at']];
                }
                $old = $record['job'];
            } elseif (isset($found['wake']) || !empty($found['gone'])) {
                AutoWakeStore::forget($conversation);
            } else {
                return ['ok' => false, 'message' => (string)($found['message'] ?? 'The automatic wake could not be inspected')];
            }
        }

        if ($old === null) {
            $manual = SessionWakeService::find_pending(['agent_session_id' => $conversation, 'prompt' => ResetSchedule::WAKE_PROMPT], $at);

            if (!$manual['ok']) {
                return ['ok' => false, 'message' => (string)($manual['message'] ?? 'The at queue could not be read')];
            }

            if (isset($manual['job'])) {
                return ['ok' => true, 'state' => 'existing', 'manual' => true, 'job' => $manual['job'], 'at' => $at];
            }
        }

        $created = SessionWakeService::schedule($name, $at, ResetSchedule::WAKE_PROMPT, $now);

        if (!$created['ok'] || !isset($created['job'])) {
            return ['ok' => false, 'message' => $created['message']];
        }

        AutoWakeStore::put($conversation, $name, $created['job'], $at);

        if ($old !== null) {
            $removed = SessionWakeService::cancel($old);

            if (!$removed['ok'] && empty($removed['gone'])) {
                error_log("Sessioneer could not remove the replaced automatic wake {$old}: {$removed['message']}");
            }
        }

        return ['ok' => true, 'state' => $old === null ? 'scheduled' : 'moved', 'job' => $created['job'], 'at' => $at];
    }

    /** @param array<string, mixed> $wake */
    private static function is_own_pending(array $wake, string $conversation): bool
    {
        return $wake['state'] !== 'running' && $wake['agent_session_id'] === $conversation && ($wake['prompt'] ?? null) === ResetSchedule::WAKE_PROMPT;
    }
}
