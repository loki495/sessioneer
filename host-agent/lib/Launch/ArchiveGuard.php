<?php

declare(strict_types=1);

namespace HostAgent\Launch;

use HostAgent\History\ClaudeHistoryImporter;
use HostAgent\History\CodexHistoryImporter;
use HostAgent\History\HistoryStore;
use HostAgent\History\OpenCodeHistoryImporter;
use HostAgent\Ledger\LooseEndsDibsReader;
use HostAgent\Services\Config;
use HostAgent\Services\StatusLine;
use HostAgent\Stores\LaunchLedgerStore;
use HostAgent\Stores\SessionStateStore;
use HostAgent\Stores\SessionStatusStore;
use HostAgent\Stores\SidecarStore;

/**
 * Refuses to archive a session whose last state is not finished unless its
 * task or plan carries a handoff written since its last turn began. Archiving
 * over it is for Andres only: `--force-archive` on the CLI or the dashboard's
 * confirm, both of which skip this check.
 */
final class ArchiveGuard
{
    /** Agents that write final status lines, so there is a recorded state to protect. */
    private const GUARDED_AGENTS = ['claude', 'codex', 'opencode'];

    private const FINISHED_STATES = ['done', 'safe to archive'];

    private const MAX_IMPORT_PASSES = 10;

    /** Keeps a check inside the dashboard's 30 s socket timeout even with two Dibs reads. */
    private const MAX_DIBS_READ_SECONDS = 10;

    private const OVERRIDE = 'archive anyway with --force-archive REASON or confirm on the dashboard';

    /**
     * Null allows the archive; otherwise the refusal to return to the caller.
     *
     * @return array{ok: false, name: string, needs_archive_confirm: true, archive_guard: array{reason: string, end_state: ?string, task_id: ?int, plan_id: ?int, handoff_at: ?int, last_turn_at: ?int}, message: string}|null
     */
    public static function check(string $sessionName): ?array
    {
        try {
            return self::evaluate($sessionName);
        } catch (\Throwable $e) {
            error_log("Sessioneer archive guard failed for {$sessionName}: " . $e->getMessage());
            if (Config::debug()) {
                throw $e;
            }

            return self::refusal($sessionName, 'error', [], "Session {$sessionName} could not be checked for unfinished work");
        }
    }

    /** @return array{ok: false, name: string, needs_archive_confirm: true, archive_guard: array{reason: string, end_state: ?string, task_id: ?int, plan_id: ?int, handoff_at: ?int, last_turn_at: ?int}, message: string}|null */
    private static function evaluate(string $name): ?array
    {
        $sidecar = SidecarStore::read_sidecar($name);
        $id = is_string($sidecar['agent_session_id'] ?? null) ? $sidecar['agent_session_id'] : '';
        $agent = is_string($sidecar['agent'] ?? null) && $sidecar['agent'] !== '' ? $sidecar['agent'] : 'claude';
        if ($sidecar === null || $id === '' || !in_array($agent, self::GUARDED_AGENTS, true) || ($sidecar['launcher'] ?? null) === 'quick prompt') {
            return null;
        }

        // An open rotation link is the handoff: without this the rotation reaper could never archive a source.
        $rotationOpen = is_string($sidecar['rotated_to'] ?? null) && $sidecar['rotated_to'] !== '' && ($sidecar['rotation_closed_at'] ?? null) === null;
        $receiver = $rotationOpen ? SidecarStore::read_sidecar($sidecar['rotated_to']) : null;
        if (is_string($receiver['agent_session_id'] ?? null) && $receiver['agent_session_id'] !== '') {
            return null;
        }

        // The ledger end_state only ever moves to another status phrase, so a later turn without one leaves it stale;
        // finished is read from the conversation's current state line instead.
        $record = SessionStateStore::read($id);
        $current = $record['state']['value'] ?? null;
        $currentState = is_string($current) ? LaunchLedgerStore::end_state_for($current) : null;
        $status = SessionStatusStore::read_status($name)['status'] ?? null;
        $finished = $status === 'idle' && in_array($currentState, self::FINISHED_STATES, true);
        // A record without the line is from an agent or a reply that predates it.
        $sessionLine = $record['session_line']['value'] ?? null;
        if ($finished && (!is_string($sessionLine) || StatusLine::leftovers_owned($sessionLine))) {
            return null;
        }
        $row = LaunchLedgerStore::read($agent, $id);
        $endState = is_string($row['end_state'] ?? null) ? $row['end_state'] : null;

        $known = ['end_state' => $endState];
        $cause = "Session {$name} is not finished: " . match (true) {
            $status === null => 'its last state is not recorded',
            $status !== 'idle' => "it is {$status}",
            $finished => 'its "This session:" line has a leftover with no owner',
            default => 'its last state is ' . ($endState ?? 'not recorded'),
        };

        $taskId = is_int($row['task_id'] ?? null) && $row['task_id'] > 0 ? $row['task_id'] : LaunchLedgerStore::newest_task_event_id($agent, $id);
        if ($taskId === null) {
            return self::refusal($name, 'no_task', $known, "{$cause} and it has no Dibs task to look for a handoff on");
        }
        $known['task_id'] = $taskId;

        $dibs = new LooseEndsDibsReader(self::MAX_DIBS_READ_SECONDS);
        $task = LooseEndsDibsReader::configured() ? $dibs->read($taskId) : null;
        $planId = $task['parent']['id'] ?? null;
        $plan = $planId !== null ? $dibs->read($planId) : null;
        if ($task === null || ($planId !== null && $plan === null)) {
            return self::refusal($name, 'dibs_unreadable', $known, "{$cause} and Dibs could not be read to look for a handoff on task {$taskId}");
        }
        $known['plan_id'] = $planId;

        $handoff = self::newest_handoff(array_filter([$task, $plan]));
        if ($handoff === null) {
            return self::refusal($name, 'no_handoff', $known, $cause . ($planId !== null ? " and task {$taskId} and its plan have no handoff" : " and task {$taskId} has no handoff"));
        }
        $known['handoff_at'] = $handoff['created_at'];

        $imported = self::import_history($agent, $id, is_string($sidecar['profile'] ?? null) && $sidecar['profile'] !== '' ? $sidecar['profile'] : null);
        $lastTurnAt = $imported ? HistoryStore::last_prompt_at($agent, $id) : null;
        if ($lastTurnAt === null) {
            return self::refusal($name, 'last_turn_unknown', $known, "{$cause} and its last turn could not be dated from the history store");
        }
        $known['last_turn_at'] = $lastTurnAt;

        if ($handoff['created_at'] >= $lastTurnAt) {
            return null;
        }
        $where = $handoff['doc'] === $planId ? "plan {$planId}" : "task {$taskId}";

        return self::refusal($name, 'stale_handoff', $known, "{$cause} and the newest handoff on {$where} is older than its last turn");
    }

    /**
     * @param array<array{id: int, comments: list<array{id: int, body: string, created_at: int}>}> $docs
     * @return array{doc: int, created_at: int}|null
     */
    private static function newest_handoff(array $docs): ?array
    {
        $newest = null;
        foreach ($docs as $doc) {
            foreach ($doc['comments'] as $comment) {
                $first = self::first_line($comment['body']);
                if ($first !== null && str_starts_with($first, 'Handoff:') && ($newest === null || $comment['created_at'] > $newest['created_at'])) {
                    $newest = ['doc' => $doc['id'], 'created_at' => $comment['created_at']];
                }
            }
        }

        return $newest;
    }

    private static function first_line(string $body): ?string
    {
        foreach (preg_split('/\R/', $body) ?: [] as $line) {
            if (trim($line) !== '') {
                return trim($line);
            }
        }

        return null;
    }

    /**
     * Brings the history store up to date first, so a turn not yet imported still counts. False when the import threw
     * or still had more after the last pass: the store may then miss the newest turn, so it cannot date it.
     */
    private static function import_history(string $agent, string $id, ?string $profile): bool
    {
        try {
            for ($pass = 0; $pass < self::MAX_IMPORT_PASSES; $pass++) {
                $result = match ($agent) {
                    'claude' => ClaudeHistoryImporter::import_conversation($id, $profile),
                    'codex' => CodexHistoryImporter::import_conversation($id),
                    default => OpenCodeHistoryImporter::import_session($id),
                };
                if ($result === null || $result['more'] !== true) {
                    return true;
                }
            }
            error_log("Sessioneer archive guard: the history of {$agent} {$id} still had more after " . self::MAX_IMPORT_PASSES . ' import passes');
        } catch (\Throwable $e) {
            error_log("Sessioneer archive guard could not import the history of {$agent} {$id}: " . $e->getMessage());
            if (Config::debug()) {
                throw $e;
            }
        }

        return false;
    }

    /**
     * @param array{end_state?: ?string, task_id?: ?int, plan_id?: ?int, handoff_at?: ?int, last_turn_at?: ?int} $known
     * @return array{ok: false, name: string, needs_archive_confirm: true, archive_guard: array{reason: string, end_state: ?string, task_id: ?int, plan_id: ?int, handoff_at: ?int, last_turn_at: ?int}, message: string}
     */
    private static function refusal(string $name, string $reason, array $known, string $cause): array
    {
        return [
            'ok' => false,
            'name' => $name,
            'needs_archive_confirm' => true,
            'archive_guard' => [
                'reason' => $reason,
                'end_state' => $known['end_state'] ?? null,
                'task_id' => $known['task_id'] ?? null,
                'plan_id' => $known['plan_id'] ?? null,
                'handoff_at' => $known['handoff_at'] ?? null,
                'last_turn_at' => $known['last_turn_at'] ?? null,
            ],
            'message' => $cause . '; ' . self::OVERRIDE . '.',
        ];
    }
}
