<?php

declare(strict_types=1);

namespace HostAgent\Launch;

use HostAgent\Services\Config;
use HostAgent\Services\CodexTranscriptService;
use HostAgent\Services\GitFactsService;
use HostAgent\Services\OpenCodeTranscriptService;
use HostAgent\Services\ProcessRunner;
use HostAgent\Services\TranscriptRouter;
use HostAgent\Services\TranscriptService;
use HostAgent\Stores\SidecarStore;

/**
 * `sessioneer --dropped`: the Dibs tasks that were started and left, joined with what the host knows
 * (workdir, git state) and a suggested resume command. Read-only: it lists, never launches or wakes.
 *
 * Dibs is reached only through SESSIONEER_DROPPED_CMD (the dropped list) and SESSIONEER_CLAIMS_CMD (the
 * live-claim check, as for --rotate). It fails closed: an unset or failing command, output of the wrong
 * shape or an unreadable session table returns ok:false with no items, never a partial or false list.
 */
class DroppedService
{
    private const DROPPED_TIMEOUT_SECONDS = '30';
    private const CLAIMS_TIMEOUT_SECONDS = '15';
    private const RESUMABLE_AGENTS = ['claude', 'codex', 'opencode'];

    /**
     * @param array<string, mixed> $request unused; the action takes no options
     * @return array<string, mixed>
     */
    public static function list(array $request = []): array
    {
        $droppedCmd = trim(Config::sessioneer_config('SESSIONEER_DROPPED_CMD', ''));

        if ($droppedCmd === '') {
            return self::refuse('--dropped is off: SESSIONEER_DROPPED_CMD is not set');
        }

        $raw = self::dropped_items($droppedCmd);

        if ($raw === null) {
            return self::refuse('The dropped-work command (SESSIONEER_DROPPED_CMD) failed or printed output that is not a list of tasks');
        }

        $candidates = [];
        $skipped = [];

        foreach ($raw as $row) {
            $parsed = self::parse($row);
            $id = $parsed['conversation_id'];

            if ($id === null) {
                $skipped[] = ['task_id' => $parsed['task_id'], 'reason' => 'no conversation id'];
                continue;
            }

            try {
                $tracked = SidecarStore::find_by_agent_session_id($id) !== null;
            } catch (\Throwable) {
                return self::refuse('The tracked-session table could not be read, so no dropped work is listed');
            }

            if ($tracked) {
                $skipped[] = ['task_id' => $parsed['task_id'], 'reason' => 'live session'];
                continue;
            }

            $candidates[] = $parsed;
        }

        $claimsCmd = trim(Config::sessioneer_config('SESSIONEER_CLAIMS_CMD', ''));

        if ($candidates !== [] && $claimsCmd === '') {
            return self::refuse('The claims check is off: SESSIONEER_CLAIMS_CMD is not set, so held tasks cannot be excluded');
        }

        $items = [];

        foreach ($candidates as $item) {
            $held = self::claims_held($claimsCmd, (string)$item['conversation_id']);

            if ($held === null) {
                return self::refuse('The claims check (SESSIONEER_CLAIMS_CMD) failed, so no dropped work is listed');
            }

            if ($held) {
                $skipped[] = ['task_id' => $item['task_id'], 'reason' => 'claim held'];
                continue;
            }

            $items[] = self::describe($item);
        }

        return ['ok' => true, 'items' => $items, 'skipped' => $skipped];
    }

    /** @return array<string, mixed> */
    private static function refuse(string $message): array
    {
        return ['ok' => false, 'message' => $message];
    }

    /** @return list<array<string, mixed>>|null */
    private static function dropped_items(string $command): ?array
    {
        $result = ProcessRunner::run_process(['timeout', '-k', '5', self::DROPPED_TIMEOUT_SECONDS, 'sh', '-c', $command]);

        if ($result['exit'] !== 0) {
            return null;
        }

        $shape = json_decode($result['stdout']);
        $decoded = json_decode($result['stdout'], true);

        if (!is_array($decoded)) {
            return null;
        }

        $list = is_array($shape) ? $decoded : (is_object($shape) && is_array($shape->items ?? null) ? $decoded['items'] : null);

        if (!is_array($list) || !array_is_list($list)) {
            return null;
        }

        foreach ($list as $row) {
            if (!is_array($row) || !is_int($row['issueId'] ?? null) || !is_string($row['agentName'] ?? null)) {
                return null;
            }
        }

        return $list;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function parse(array $row): array
    {
        $agentName = (string)$row['agentName'];
        $parts = explode(':', $agentName);
        $id = count($parts) >= 3 ? end($parts) : '';

        return [
            'task_id' => $row['issueId'],
            'title' => is_string($row['title'] ?? null) ? $row['title'] : '',
            'how' => is_string($row['how'] ?? null) ? $row['how'] : '',
            'temporary' => ($row['temporary'] ?? false) === true,
            'agent' => $parts[0],
            'conversation_id' => preg_match('/^[A-Za-z0-9_.-]+$/', (string)$id) === 1 ? $id : null,
            'last_seen_at' => $row['lastSeenAt'] ?? null,
            'ended_at' => $row['endedAt'] ?? null,
            'paths' => is_array($row['paths'] ?? null) ? array_values(array_filter($row['paths'], 'is_string')) : [],
        ];
    }

    /** True when the conversation holds a live claim, false when it holds none, null when the check cannot say. */
    private static function claims_held(string $command, string $conversationId): ?bool
    {
        $result = ProcessRunner::run_process(['timeout', '-k', '5', self::CLAIMS_TIMEOUT_SECONDS, 'sh', '-c', $command . ' "$1"', 'sh', $conversationId]);
        $shape = json_decode($result['stdout']);
        $decoded = json_decode($result['stdout'], true);

        if ($result['exit'] !== 0 || !is_array($decoded)) {
            return null;
        }

        $claims = is_array($shape) ? $decoded : (is_object($shape) && is_array($shape->claims ?? null) ? $decoded['claims'] : null);

        return is_array($claims) ? $claims !== [] : null;
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private static function describe(array $item): array
    {
        [$workdir, $source] = self::workdir($item['paths'], (string)$item['conversation_id'], (string)$item['agent']);
        $resume = null;

        if ($workdir !== null && in_array($item['agent'], self::RESUMABLE_AGENTS, true)) {
            $resume = 'sessioneer --agent ' . escapeshellarg($item['agent']) . ' --resume ' . escapeshellarg((string)$item['conversation_id'])
                . ' --workdir ' . escapeshellarg($workdir)
                . ' ' . escapeshellarg('Continue Dibs task ' . $item['task_id'] . ': read its latest handoff or checkpoint comment, claim it, re-verify state, then continue');
        }

        return [
            'task_id' => $item['task_id'],
            'title' => $item['title'],
            'how' => $item['how'],
            'temporary' => $item['temporary'],
            'agent' => $item['agent'],
            'conversation_id' => $item['conversation_id'],
            'last_seen_at' => $item['last_seen_at'],
            'ended_at' => $item['ended_at'],
            'workdir' => $workdir,
            'workdir_source' => $source,
            'git' => GitFactsService::facts($workdir),
            'resume' => $resume,
        ];
    }

    /**
     * @param list<string> $paths
     * @return array{0: ?string, 1: ?string}
     */
    private static function workdir(array $paths, string $conversationId, string $agent): array
    {
        foreach ($paths as $path) {
            if (is_dir($path)) {
                return [$path, 'claim_path'];
            }

            if (is_file($path) && is_dir(dirname($path))) {
                return [dirname($path), 'claim_path'];
            }
        }

        if ($agent === 'opencode') {
            $cwd = OpenCodeTranscriptService::find_session_cwd($conversationId);
            return $cwd !== null && is_dir($cwd) ? [$cwd, 'archive'] : [null, null];
        }

        if ($agent === 'codex') {
            $metadata = CodexTranscriptService::thread_metadata($conversationId);
            $cwd = $metadata['cwd'] ?? null;
            return is_string($cwd) && is_dir($cwd) ? [$cwd, 'archive'] : [null, null];
        }

        $transcript = TranscriptRouter::find_transcript_path_any_profile($conversationId);
        $cwd = $transcript !== null ? TranscriptService::find_first_cwd($transcript) : null;

        return $cwd !== null && is_dir($cwd) ? [$cwd, 'transcript'] : [null, null];
    }
}
