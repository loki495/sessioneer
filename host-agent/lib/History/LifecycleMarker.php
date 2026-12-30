<?php

declare(strict_types=1);

namespace HostAgent\History;

use HostAgent\Services\Config;
use HostAgent\Services\TranscriptService;

/**
 * Claude's Stop, SessionEnd and PreCompact hooks as lifecycle markers: the hook
 * only asks systemd to start sessioneer-history-hook@<conversation>.service and
 * returns, and that unit imports the conversation and snapshots its transcript.
 * The hook runs in Claude's environment, which lacks host-agent/.env, so the
 * work runs in the unit, which loads it. The unit also lives outside the
 * session's process tree, so the session exiting cannot cut it short, and a
 * second start of a running instance is a no-op in systemd.
 */
final class LifecycleMarker
{
    public const LOG_PREFIX = 'sessioneer-history-hook: ';

    private const UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD';

    private const DEFAULT_TIMEOUT_SECONDS = 2.0;

    /**
     * Only sessions Sessioneer tracks are imported, the same gate as the other hooks.
     *
     * @param array<string, mixed> $env
     */
    public static function conversation_for(mixed $payload, array $env): ?string
    {
        if (!is_array($payload)) {
            return null;
        }
        $id = $payload['session_id'] ?? null;
        if (!is_string($id) || preg_match(self::UUID_PATTERN, $id) !== 1) {
            return null;
        }
        $tracked = false;
        foreach (['SESSIONEER_SELF', 'SESSIONEER_SESSION_NAME'] as $key) {
            if (is_string($env[$key] ?? null) && $env[$key] !== '') {
                $tracked = true;
            }
        }

        return $tracked ? strtolower($id) : null;
    }

    public static function unit_for(string $conversationId): string
    {
        if (preg_match(self::UUID_PATTERN, $conversationId) !== 1) {
            throw new \InvalidArgumentException('Not a conversation id: ' . $conversationId);
        }

        return 'sessioneer-history-hook@' . strtolower($conversationId) . '.service';
    }

    /**
     * Never throws and never waits longer than the timeout: a hook must not fail
     * or stall the session. A failed start (the unit is not installed yet, no
     * user bus) is only logged.
     *
     * @param array<string, mixed>|null $env
     */
    public static function trigger(mixed $payload, ?array $env = null, ?float $timeoutSeconds = null): bool
    {
        try {
            $conversationId = self::conversation_for($payload, $env ?? getenv());
            if ($conversationId === null) {
                return false;
            }

            return self::start_unit(self::unit_for($conversationId), $timeoutSeconds ?? self::DEFAULT_TIMEOUT_SECONDS);
        } catch (\Throwable $e) {
            error_log(self::LOG_PREFIX . $e->getMessage());

            return false;
        }
    }

    /**
     * The unit's worker: imports the conversation, round after round within the
     * budget, then snapshots its transcript. A failure in one part is logged and
     * the other part still runs.
     *
     * @param (callable(): (int|float))|null $now
     * @return array{imported: int, more: bool, found: bool, snapshot: ?string, errors: list<string>}
     */
    public static function run(string $conversationId, ?int $budgetSeconds = null, ?callable $now = null): array
    {
        if (preg_match(self::UUID_PATTERN, $conversationId) !== 1) {
            throw new \InvalidArgumentException('Not a conversation id: ' . $conversationId);
        }
        $conversationId = strtolower($conversationId);
        $now ??= static fn (): float => microtime(true);
        $budgetSeconds ??= Config::history_import_budget_seconds();
        $result = ['imported' => 0, 'more' => false, 'found' => false, 'snapshot' => null, 'errors' => []];

        [$profile, $path] = self::locate($conversationId);
        if ($path === null) {
            return $result;
        }
        $result['found'] = true;

        try {
            $start = $now();
            do {
                $round = ClaudeHistoryImporter::import_conversation($conversationId, $profile);
                if ($round === null) {
                    break;
                }
                $result['imported'] += $round['imported'];
                $result['more'] = $round['more'];
            } while ($result['more'] && $now() - $start < $budgetSeconds);
        } catch (\Throwable $e) {
            $result['errors'][] = 'import: ' . $e->getMessage();
            error_log(self::LOG_PREFIX . $conversationId . ' import: ' . $e->getMessage());
        }

        try {
            // A failed import means the history is unreadable, so a second error would only repeat it.
            if ($result['errors'] === []) {
                ResultsExtractor::refresh_if_needed('claude', $conversationId, $result['imported']);
            }
        } catch (\Throwable $e) {
            $result['errors'][] = 'results: ' . $e->getMessage();
            error_log(self::LOG_PREFIX . $conversationId . ' results: ' . $e->getMessage());
        }

        try {
            $result['snapshot'] = TranscriptSnapshots::snapshot('claude', $conversationId, $path)['path'];
        } catch (\Throwable $e) {
            $result['errors'][] = 'snapshot: ' . $e->getMessage();
            error_log(self::LOG_PREFIX . $conversationId . ' snapshot: ' . $e->getMessage());
        }

        if ($result['errors'] !== [] && Config::debug()) {
            throw new \RuntimeException('History hook import failed for ' . $conversationId . ': ' . implode('; ', $result['errors']));
        }

        return $result;
    }

    /** @return array{0: ?string, 1: ?string} profile and transcript path */
    private static function locate(string $conversationId): array
    {
        foreach (Config::claude_profiles_to_scan() as $profile) {
            $path = TranscriptService::find_transcript_path($conversationId, $profile);
            if ($path !== null) {
                return [$profile, $path];
            }
        }

        return [null, null];
    }

    private static function start_unit(string $unit, float $timeoutSeconds): bool
    {
        $null = ['file', '/dev/null', 'r'];
        $sink = ['file', '/dev/null', 'w'];
        // @: a missing binary makes proc_open warn, and a hook's stdout must stay empty.
        $process = @proc_open([Config::systemctl_bin(), '--user', 'start', '--no-block', $unit], [0 => $null, 1 => $sink, 2 => $sink], $pipes);
        if (!is_resource($process)) {
            error_log(self::LOG_PREFIX . 'could not run ' . Config::systemctl_bin());

            return false;
        }

        $deadline = microtime(true) + max(0.0, $timeoutSeconds);
        while (true) {
            $status = proc_get_status($process);
            if (!$status['running']) {
                // proc_close cannot report the code once proc_get_status has seen the exit.
                proc_close($process);
                if ($status['exitcode'] !== 0) {
                    error_log(self::LOG_PREFIX . 'systemctl start ' . $unit . ' exited ' . $status['exitcode']);
                }

                return $status['exitcode'] === 0;
            }
            if (microtime(true) >= $deadline) {
                proc_terminate($process, 9);
                proc_close($process);
                error_log(self::LOG_PREFIX . 'systemctl start ' . $unit . ' timed out');

                return false;
            }
            usleep(10000);
        }
    }
}
