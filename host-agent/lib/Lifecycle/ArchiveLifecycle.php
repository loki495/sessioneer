<?php
declare(strict_types=1);

namespace HostAgent\Lifecycle;

use HostAgent\Launch\ClaimsCheck;
use HostAgent\Launch\LaunchService;
use HostAgent\Launch\SessionControl;
use HostAgent\Ledger\LooseEndsDibsReader;
use HostAgent\Services\Config;
use HostAgent\Services\ParentNotifyService;
use HostAgent\Stores\LaunchLedgerStore;
use HostAgent\Stores\LifecycleStallCheckStore;
use HostAgent\Stores\ParentNotifyStore;
use HostAgent\Stores\PlanStallStore;
use HostAgent\Stores\SessionStatusStore;
use HostAgent\Stores\SidecarStore;

/**
 * The end of a session's life. finish() is the session's own "I am done": it verifies its claims, its step and its
 * plan's next owner, then reports done to its launcher, or, with no launcher, asks the tick to archive it once idle.
 * tick() runs on the push-check timer: it archives the sessions that asked, and checks the plan of every session
 * archived some other way, marking a plan with no next owner stalled for the attention page.
 */
final class ArchiveLifecycle
{
    public const MARKED_BY = 'sessioneer archive lifecycle';
    public const IDLE_PREFIX = '[idle: waiting for next job] ';

    /** Keeps one finish inside the CLI's socket timeout even with a task and a plan read. */
    private const MAX_DIBS_READ_SECONDS = 10;
    private const MAX_AGE = 86400;
    private const CHECKS_PER_TICK = 10;
    private const MAX_HOPS = 10;
    private const TITLE_MAX = 200;
    private const REASON_MAX = 300;

    public static function enabled(): bool
    {
        return getenv('ARCHIVE_LIFECYCLE_ENABLED') !== '0';
    }

    /**
     * @param array<string, mixed> $request from (the calling session), keep
     * @param array<string, mixed>|null $deps clock (): int
     * @return array<string, mixed>
     */
    public static function finish(array $request, ?array $deps = null): array
    {
        $now = (($deps['clock'] ?? null) ?? static fn (): int => time())();
        $from = is_string($request['from'] ?? null) ? trim($request['from']) : '';
        $refuse = static fn (string $reason, string $message): array => ['ok' => false, 'session' => $from, 'reason' => $reason, 'message' => $message];

        $name = $from === '' ? null : SessionControl::resolve($from);
        $sidecar = $name === null ? null : SidecarStore::read_sidecar($name);
        $id = is_string($sidecar['agent_session_id'] ?? null) ? $sidecar['agent_session_id'] : '';
        if ($name === null || $sidecar === null || $id === '') {
            return $refuse('unknown_session', '--finish must run inside a tracked session that has a conversation id');
        }
        $refuse = static fn (string $reason, string $message): array => ['ok' => false, 'session' => $name, 'reason' => $reason, 'message' => $message];
        $agent = is_string($sidecar['agent'] ?? null) && $sidecar['agent'] !== '' ? $sidecar['agent'] : 'claude';

        $claims = ClaimsCheck::clear($id);
        if ($claims === false) {
            return $refuse('claims_held', "{$name} still holds Dibs claims: complete or release them first");
        }
        if ($claims === null) {
            return $refuse('claims_unknown', "{$name}'s Dibs claims could not be read (SESSIONEER_CLAIMS_CMD unset or failing), so it cannot be verified as finished");
        }

        $row = LaunchLedgerStore::read($agent, $id);
        $taskId = $sidecar['task_id'] ?? (is_int($row['task_id'] ?? null) && $row['task_id'] > 0 ? $row['task_id'] : LaunchLedgerStore::newest_task_event_id($agent, $id));
        $planId = null;
        $owner = null;
        $stalled = false;
        $facts = ['claims released'];

        if ($taskId !== null) {
            $dibs = new LooseEndsDibsReader(self::MAX_DIBS_READ_SECONDS);
            $task = $dibs->read($taskId);
            if ($task === null) {
                return $refuse('dibs_unreadable', "Task {$taskId} could not be read from Dibs (SESSIONEER_STEP_CMD)");
            }
            if ($task['state'] === 'OPEN') {
                // The later start: a resumed conversation's ledger row predates this run, whose handoff is the one asked for.
                $since = max(is_int($row['first_seen_at'] ?? null) ? $row['first_seen_at'] : 0, is_int($sidecar['spawned_at'] ?? null) ? $sidecar['spawned_at'] : 0);
                if (!self::has_handoff_since($task['comments'], $since)) {
                    return $refuse('step_open', "Task {$taskId} is still open and has no Handoff: comment written since {$name} started: complete it or write a handoff first");
                }
                $facts[] = "task {$taskId} handed off";
            } else {
                $facts[] = "task {$taskId} closed";
            }

            $parent = self::plan_of($task);
            if ($parent !== null && $parent['state'] === 'OPEN') {
                $planId = $parent['id'];
                $gate = NextOwnerGate::check($planId, $dibs, [$name]);
                if ($gate['ok'] !== true) {
                    return $refuse('dibs_unreadable', $gate['message']);
                }
                $owner = $gate['owner'];
                $next = $gate['next_step'];
                if ($owner === null && $gate['auto_continue'] && $next !== null) {
                    return $refuse('successor_needed', "Plan {$planId} has no next owner and is set to auto-continue: launch the session for its next step {$next['id']}" . self::title_suffix($next['title']) . ' first, then run --finish again');
                }
                if ($owner === null) {
                    $step = $next === null ? 'no open step' : "next step {$next['id']}" . self::title_suffix($next['title']);
                    PlanStallStore::mark($planId, self::cap("No next owner: {$name} finished task {$taskId}; {$step}"), self::MARKED_BY . ': ' . $name, $now);
                    $stalled = true;
                    $facts[] = "plan {$planId} marked stalled";
                } else {
                    self::clear_lifecycle_mark($planId);
                    $facts[] = "plan {$planId} owned by {$owner['kind']} {$owner['label']}";
                }
            } elseif ($parent !== null) {
                $facts[] = "plan {$parent['id']} closed";
            }
        } else {
            $facts[] = 'no Dibs task';
        }

        $keep = !empty($request['keep']);
        $parentName = self::launcher($name);
        $summary = implode('; ', $facts);
        if ($keep) {
            $title = SidecarStore::custom_titles()[$name] ?? $name;
            $title = str_starts_with($title, self::IDLE_PREFIX) ? $title : self::IDLE_PREFIX . $title;
            SidecarStore::set_custom_title($name, mb_substr($title, 0, self::TITLE_MAX, 'UTF-8'));
            SidecarStore::set_kept($name, $now);
            $summary .= '; kept for reuse';
        }
        if ($parentName !== null) {
            ParentNotifyStore::save_report($name, 'done', $summary, $now);
        }
        $outcome = $keep ? 'kept' : ($parentName !== null ? 'reported' : 'archive_when_idle');
        // Only the last finish holds: a kept or reported session must not be archived by an earlier request.
        SidecarStore::set_finish_requested($name, $outcome === 'archive_when_idle' ? $now : null, $id);
        $message = match ($outcome) {
            'kept' => "{$name} is kept for its next job ({$summary})",
            'reported' => "{$name} reported done to {$parentName} ({$summary}); end the turn with your final status line",
            default => "{$name} is archived once idle ({$summary}); end the turn with your final status line",
        };

        return ['ok' => true, 'session' => $name, 'conversation_id' => $id, 'task_id' => $taskId, 'plan_id' => $planId,
            'owner' => $owner, 'stalled' => $stalled, 'outcome' => $outcome, 'parent' => $parentName, 'message' => $message];
    }

    /**
     * @param array<string, mixed>|null $deps clock (): int, kill (request): array, log (line): void
     * @return array{finish: list<array<string, mixed>>, stall_checks: list<array<string, mixed>>}
     */
    public static function tick(?array $deps = null): array
    {
        $deps = ($deps ?? []) + [
            'clock' => static fn (): int => time(),
            'kill' => [LaunchService::class, 'kill'],
            'log' => static function (string $line): void {
                error_log($line);
            },
        ];
        $now = ($deps['clock'])();
        $out = ['finish' => [], 'stall_checks' => []];

        foreach (SidecarStore::list_finish_requested() as $request) {
            try {
                $out['finish'][] = self::archive_requested($request, $now, $deps);
            } catch (\Throwable $e) {
                $deps['log']("ArchiveLifecycle: finish request of {$request['session_name']} skipped - " . $e->getMessage());
                if (Config::debug()) {
                    throw $e;
                }
            }
        }

        $dibs = new LooseEndsDibsReader(self::MAX_DIBS_READ_SECONDS);
        foreach (LifecycleStallCheckStore::oldest(self::CHECKS_PER_TICK) as $check) {
            // Dibs failing once makes every later read wait out its timeout too, holding up the push passes after this.
            if ($dibs->failed()) {
                break;
            }
            try {
                $out['stall_checks'][] = self::stall_check($check, $dibs, $now, $deps);
            } catch (\Throwable $e) {
                $deps['log']("ArchiveLifecycle: stall check of {$check['conversation_id']} skipped - " . $e->getMessage());
                if (Config::debug()) {
                    throw $e;
                }
            }
        }

        return $out;
    }

    /**
     * Re-verifies a finish request before archiving: the request was for one conversation, and its claims were clear
     * then, not necessarily now.
     *
     * @param array{session_name: string, finish_requested_at: int, finish_conversation_id: ?string} $request
     * @param array<string, mixed> $deps
     * @return array{session: string, outcome: string, message: string}
     */
    private static function archive_requested(array $request, int $now, array $deps): array
    {
        $name = $request['session_name'];
        $requestedAt = $request['finish_requested_at'];
        $sidecar = SidecarStore::read_sidecar($name);
        $id = is_string($sidecar['agent_session_id'] ?? null) ? $sidecar['agent_session_id'] : '';
        if ($id === '' || $id !== $request['finish_conversation_id']) {
            SidecarStore::set_finish_requested($name, null);

            return ['session' => $name, 'outcome' => 'withdrawn', 'message' => "{$name} is now on conversation " . ($id === '' ? '(none)' : $id) . ', not ' . ($request['finish_conversation_id'] ?? '(none)') . ' that asked to finish'];
        }
        $idle = (SessionStatusStore::read_status($name)['status'] ?? null) === 'idle';
        $message = match (true) {
            !empty($sidecar['pinned']) => "{$name} is pinned",
            !$idle => "{$name} is not idle",
            default => match (ClaimsCheck::clear($id)) {
                true => null,
                false => "{$name} holds Dibs claims",
                null => "{$name}'s Dibs claims could not be read",
            },
        };
        if ($message === null) {
            $killed = ($deps['kill'])(['target' => $name]);
            if (($killed['ok'] ?? false) === true) {
                SidecarStore::set_finish_requested($name, null);

                return ['session' => $name, 'outcome' => 'archived', 'message' => (string)($killed['message'] ?? "Archived {$name}")];
            }
            $message = (string)($killed['message'] ?? 'the archive was refused');
        }
        if ($now - $requestedAt > self::MAX_AGE) {
            SidecarStore::set_finish_requested($name, null);
            $deps['log']("ArchiveLifecycle: dropped the finish request of {$name} after 24 hours - {$message}");

            return ['session' => $name, 'outcome' => 'dropped', 'message' => $message];
        }

        return ['session' => $name, 'outcome' => 'waiting', 'message' => $message];
    }

    /**
     * @param array{agent: string, conversation_id: string, session_name: ?string, task_id: int, reason: string, queued_at: int, attempts: int} $check
     * @param array<string, mixed> $deps
     * @return array{session_name: ?string, conversation_id: string, task_id: int, plan_id: ?int, outcome: string}
     */
    private static function stall_check(array $check, LooseEndsDibsReader $dibs, int $now, array $deps): array
    {
        $done = static function (string $outcome, ?int $planId) use ($check): array {
            LifecycleStallCheckStore::delete($check['agent'], $check['conversation_id']);

            return ['session_name' => $check['session_name'], 'conversation_id' => $check['conversation_id'], 'task_id' => $check['task_id'], 'plan_id' => $planId, 'outcome' => $outcome];
        };
        $retry = static function (?int $planId, string $why) use ($check, $now, $deps, $done): array {
            $who = $check['session_name'] ?? $check['conversation_id'];
            if ($now - $check['queued_at'] > self::MAX_AGE) {
                $deps['log']("ArchiveLifecycle: dropped the plan owner check of {$who} ({$check['conversation_id']}) after 24 hours - {$why}");

                return $done('dropped', $planId);
            }
            LifecycleStallCheckStore::retry($check['agent'], $check['conversation_id']);

            return ['session_name' => $check['session_name'], 'conversation_id' => $check['conversation_id'], 'task_id' => $check['task_id'], 'plan_id' => $planId, 'outcome' => 'retry'];
        };

        $task = $dibs->read($check['task_id']);
        if ($task === null) {
            return $retry(null, "task {$check['task_id']} could not be read");
        }
        $parent = self::plan_of($task);
        if ($parent === null || $parent['state'] !== 'OPEN') {
            return $done('no_plan', $parent['id'] ?? null);
        }
        $planId = $parent['id'];
        $gate = NextOwnerGate::check($planId, $dibs);
        if ($gate['ok'] !== true) {
            return $retry($planId, $gate['message']);
        }
        if ($gate['owner'] !== null) {
            self::clear_lifecycle_mark($planId);

            return $done('owned', $planId);
        }
        $who = $check['session_name'] ?? $check['conversation_id'];
        $next = $gate['next_step'];
        $step = $next === null ? 'no open step' : "next step {$next['id']}" . self::title_suffix($next['title']);
        $auto = $gate['auto_continue'] ? '; the plan is set to auto-continue, so Continue on the attention page can start it' : '';
        PlanStallStore::mark($planId, self::cap("No next owner after {$who} was archived ({$check['reason']}) on task {$check['task_id']}; {$step}{$auto}"), self::MARKED_BY . ': ' . $who, $now);

        return $done('stalled', $planId);
    }

    /**
     * The plan a task's owner check runs on: the task itself while it is open with an open step (an orchestrator bound
     * to its plan), else its parent.
     *
     * @param array<string, mixed> $task a LooseEndsDibsReader document
     * @return array{id: int, state: string}|null
     */
    private static function plan_of(array $task): ?array
    {
        if ($task['state'] === 'OPEN') {
            foreach ($task['children'] as $child) {
                if ($child['state'] === 'OPEN') {
                    return ['id' => $task['id'], 'state' => 'OPEN'];
                }
            }
        }

        return $task['parent'];
    }

    /** @param list<array{id: int, body: string, created_at: int}> $comments */
    private static function has_handoff_since(array $comments, int $since): bool
    {
        foreach ($comments as $comment) {
            if ($comment['created_at'] >= $since && str_starts_with(ltrim($comment['body']), 'Handoff:')) {
                return true;
            }
        }

        return false;
    }

    /** The launcher a done report reaches: spawned_by, followed through its rotations, when that session is tracked. */
    private static function launcher(string $name): ?string
    {
        $deps = ParentNotifyService::live();
        $current = ($deps['parent_of'])($name);
        if (!is_string($current) || $current === '') {
            return null;
        }
        $seen = [$name, $current];
        for ($hops = 0; $hops < self::MAX_HOPS; $hops++) {
            $next = ($deps['successor_of'])($current);
            if (!is_string($next) || $next === '' || in_array($next, $seen, true)) {
                break;
            }
            $seen[] = $next;
            $current = $next;
        }

        return SidecarStore::read_sidecar($current) !== null ? $current : null;
    }

    /** Only a mark this lifecycle wrote is cleared: one written by anyone else stays until they clear it. */
    private static function clear_lifecycle_mark(int $planId): void
    {
        foreach (PlanStallStore::all() as $mark) {
            if ($mark['plan_id'] === $planId && str_starts_with((string)$mark['marked_by'], self::MARKED_BY)) {
                PlanStallStore::clear($planId);
            }
        }
    }

    private static function title_suffix(?string $title): string
    {
        return $title !== null && trim($title) !== '' ? ' (' . trim($title) . ')' : '';
    }

    private static function cap(string $text): string
    {
        return mb_substr($text, 0, self::REASON_MAX, 'UTF-8');
    }
}
