<?php

declare(strict_types=1);

namespace HostAgent\Services;

use HostAgent\Runtimes\RuntimeType;
use HostAgent\SessionFlow\ResetSchedule;
use HostAgent\Stores\SessionListCacheStore;
use HostAgent\Stores\SidecarStore;

/** Check selected sessions and schedule an individual, identity-bound wake-up. */
final class BulkWakeService
{
    private const MAX_RECIPIENTS = 20;

    /**
     * @param array<string,mixed> $request
     * @return array<string,mixed>
     */
    public static function check(array $request): array
    {
        $names = $request['sessions'] ?? null;
        if (!is_array($names) || !array_is_list($names) || $names === [] || count($names) > self::MAX_RECIPIENTS) {
            return ['ok' => false, 'message' => 'Select 1 to ' . self::MAX_RECIPIENTS . ' sessions'];
        }
        foreach ($names as $name) {
            if (!is_string($name) || trim($name) === '' || !mb_check_encoding($name, 'UTF-8')) {
                return ['ok' => false, 'message' => 'Each selected session must have a valid name'];
            }
        }

        // The confirmation sheet must describe current sessions, not a list
        // cached by another dashboard request immediately beforehand.
        SessionListCacheStore::clear();
        $listed = self::listing();
        $resets = ResetSchedule::resets();
        $rows = [];
        foreach ($names as $name) {
            $row = $listed[$name] ?? null;
            $sidecar = $row !== null ? SidecarStore::read_sidecar($name) : null;
            $conversation = is_string($sidecar['agent_session_id'] ?? null) ? $sidecar['agent_session_id'] : '';
            $listedConversation = $row['agent_session_id'] ?? null;
            $reason = match (true) {
                $row === null => 'gone',
                !self::writable($row) => 'read_only',
                $conversation === '' => 'no_conversation',
                !is_string($listedConversation) || $listedConversation !== $conversation => 'stale',
                default => null,
            };
            $rows[] = [
                'session' => $name,
                'title' => (string)($row['title'] ?? $name),
                'conversation' => $reason === null ? $conversation : null,
                'eligible' => $reason === null,
                'reason' => $reason,
                'reset' => $reason === null ? ResetSchedule::session_reset($name, $resets) : null,
            ];
        }
        return ['ok' => true, 'rows' => $rows];
    }

    /**
     * @param array<string,mixed> $request
     * @return array<string,mixed>
     */
    public static function schedule(array $request): array
    {
        $from = $request['from'] ?? '';
        if (!is_string($from)) {
            return ['ok' => false, 'message' => 'Malformed schedule request'];
        }
        if (trim($from) !== '' && SidecarStore::read_sidecar(trim($from)) !== null) {
            return ['ok' => false, 'message' => 'Wake-up messages must be scheduled by the user, not by a session'];
        }
        $name = $request['session'] ?? null;
        $conversation = $request['conversation'] ?? null;
        $text = $request['text'] ?? null;
        $at = $request['at'] ?? null;
        if (!is_string($name) || trim($name) === '' || !mb_check_encoding($name, 'UTF-8')
            || !is_string($conversation) || trim($conversation) === '' || !mb_check_encoding($conversation, 'UTF-8')
            || !is_string($text) || !mb_check_encoding($text, 'UTF-8')
            || !(is_int($at) || (is_string($at) && preg_match('/^[0-9]+$/D', $at) === 1))) {
            return ['ok' => false, 'message' => 'Malformed schedule request'];
        }
        $timestamp = filter_var($at, FILTER_VALIDATE_INT);
        if ($timestamp === false) {
            return ['ok' => false, 'message' => 'Invalid schedule time'];
        }
        $mode = $request['mode'] ?? 'custom';
        if (!is_string($mode) || !in_array($mode, ['custom', 'reset'], true)) {
            return ['ok' => false, 'message' => 'Invalid scheduling mode'];
        }
        $expectedAgent = $request['expected_agent'] ?? null;
        $expectedProfile = $request['expected_profile'] ?? null;
        $expectedReset = $request['expected_reset'] ?? null;
        $checkedReset = null;
        if ($mode === 'reset') {
            if (!is_string($expectedAgent) || $expectedAgent === '' || !is_string($expectedProfile) || $expectedProfile === ''
                || !(is_int($expectedReset) || (is_string($expectedReset) && preg_match('/^[0-9]+$/D', $expectedReset) === 1))) {
                return ['ok' => false, 'message' => 'The checked account and reset time are required'];
            }
            $checkedReset = filter_var($expectedReset, FILTER_VALIDATE_INT);
            if ($checkedReset === false || $checkedReset < 0 || $checkedReset > PHP_INT_MAX - 119
                || $timestamp !== intdiv($checkedReset + 119, 60) * 60) {
                return ['ok' => false, 'message' => 'The checked reset or preview time is invalid'];
            }
        }

        return SessionWakeService::with_schedule_lock(static function () use ($name, $conversation, $timestamp, $text, $mode, $expectedAgent, $expectedProfile, $checkedReset): array {
            // The request may have waited for another scheduler. Do not rely on
            // the listing captured before that wait or the short-lived cache.
            SessionListCacheStore::clear();
            $row = self::listing()[$name] ?? null;
            if ($row === null || !self::writable($row) || ($row['agent_session_id'] ?? null) !== $conversation) {
                return ['ok' => false, 'message' => 'The selected session is no longer available or its conversation changed'];
            }
            if ($mode === 'reset') {
                $reset = ResetSchedule::session_reset($name);
                if ($reset === null || $reset['agent'] !== $expectedAgent || $reset['profile'] !== $expectedProfile
                    || abs($reset['reset_at'] - $checkedReset) > 120) {
                    return ['ok' => false, 'message' => 'The session account or quota reset changed; check it again'];
                }
                $timestamp = $reset['wake_at'];
            }
            $health = SessionWakeService::atd_health();
            if (!$health['ok']) {
                return $health;
            }
            return $mode === 'reset'
                ? SessionWakeService::schedule_once($name, $conversation, $timestamp, $text, null, $expectedAgent, $expectedProfile)
                : SessionWakeService::schedule_once($name, $conversation, $timestamp, $text);
        });
    }

    /** @return array<string,array<string,mixed>> */
    private static function listing(): array
    {
        $listed = [];
        foreach (\sessioneer_digest_listing() as $row) {
            $name = $row['name'] ?? null;
            if (is_string($name) && !array_key_exists($name, $listed)) {
                $listed[$name] = $row;
            }
        }
        return $listed;
    }

    /** @param array<string,mixed> $row */
    private static function writable(array $row): bool
    {
        return ($row['runtime'] ?? null) === RuntimeType::HEADLESS && ($row['writable'] ?? true) !== false;
    }
}
