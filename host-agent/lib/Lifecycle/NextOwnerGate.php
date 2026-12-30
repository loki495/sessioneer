<?php
declare(strict_types=1);

namespace HostAgent\Lifecycle;

use HostAgent\Ledger\LooseEndsDibsReader;
use HostAgent\Ledger\LooseEndsService;
use HostAgent\Services\ProjectStatus\ProjectClassifier;
use HostAgent\Services\SessionWakeService;
use HostAgent\SessionFlow\FlowService;
use HostAgent\Stores\LaunchLedgerStore;
use HostAgent\Stores\SidecarStore;

/**
 * Answers whether an open plan has a next owner: a tracked session on the plan or one of its open steps, a scheduled
 * wake, or a NEXT: line waiting on Andres. A plan with none is the one a finished session must not leave silently.
 *
 * $deps: sessions (): list<{name, task_id, conversation_id, finish_requested_at?, kept_at?}>, wakes (): ?list (null when
 * the queue cannot be read).
 */
final class NextOwnerGate
{
    private const LIVE_WAKE_STATES = ['scheduled', 'running'];

    /**
     * @param list<string> $exclude sessions that do not count as owners (the one being archived)
     * @param array<string, callable>|null $deps
     * @return array{ok: true, plan_id: int, owner: array{kind: string, label: string, session_name: ?string}|null, next_step: array{id: int, title: ?string}|null, auto_continue: bool, warnings: list<string>}|array{ok: false, reason: string, message: string}
     */
    public static function check(int $planId, LooseEndsDibsReader $dibs, array $exclude = [], ?array $deps = null): array
    {
        $deps = ($deps ?? []) + self::live();
        $plan = $dibs->read($planId);
        if ($plan === null) {
            return ['ok' => false, 'reason' => 'dibs_unreadable', 'message' => "Plan {$planId} could not be read from Dibs (SESSIONEER_STEP_CMD)"];
        }
        $result = static fn (?array $owner, ?array $next = null, bool $auto = false, array $warnings = []): array =>
            ['ok' => true, 'plan_id' => $planId, 'owner' => $owner, 'next_step' => $next, 'auto_continue' => $auto, 'warnings' => $warnings];

        if ($plan['state'] === 'CLOSED') {
            return $result(self::owner('closed', 'The plan is closed'));
        }
        $open = array_values(array_filter($plan['children'], static fn (array $c): bool => $c['state'] === 'OPEN'));
        if ($open === []) {
            return $result(self::owner('finished', 'All steps are closed'));
        }
        $ids = [$planId, ...array_column($open, 'id')];

        $sessions = ($deps['sessions'])();
        usort($sessions, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));
        // A session that ran --finish is done with the plan whether or not it is still alive, and a kept one waits for
        // a new job: neither owns the next step. A wake on a kept session's conversation does give it that job.
        $bound = array_values(array_filter($sessions, static fn (array $s): bool => in_array($s['task_id'] ?? null, $ids, true)
            && !in_array($s['name'], $exclude, true) && ($s['finish_requested_at'] ?? null) === null));
        foreach ($bound as $session) {
            if (($session['kept_at'] ?? null) === null) {
                return $result(self::owner('session', $session['name'], $session['name']));
            }
        }

        $warnings = [];
        $wakes = ($deps['wakes'])();
        if ($wakes === null) {
            $warnings[] = 'wakes unreadable';
        }
        $conversations = array_values(array_filter(array_column($bound, 'conversation_id'), 'is_string'));
        foreach ($wakes ?? [] as $wake) {
            if (!in_array($wake['state'] ?? null, self::LIVE_WAKE_STATES, true)) {
                continue;
            }
            $conversation = $wake['agent_session_id'] ?? null;
            if (array_intersect($ids, LooseEndsService::wake_task_ids($wake)) !== [] || (is_string($conversation) && $conversation !== '' && in_array($conversation, $conversations, true))) {
                return $result(self::owner('wake', 'Scheduled wake ' . (string)($wake['id'] ?? '')), null, false, $warnings);
            }
        }

        $next = ProjectClassifier::next_line(self::show_shape($plan));
        if ($next !== null && preg_match('/\bAndres\b/i', explode('|', $next, 2)[0]) === 1) {
            return $result(self::owner('andres', $next), null, false, $warnings);
        }

        $step = ['id' => $open[0]['id'], 'title' => $dibs->cached($open[0]['id'])['title'] ?? null];

        return $result(null, $step, FlowService::auto_continue_on($plan['body'] ?? ''), $warnings);
    }

    /** @return array{sessions: callable, wakes: callable} */
    private static function live(): array
    {
        return [
            'sessions' => static fn (): array => array_map(static fn (array $s): array => ['task_id' => $s['task_id'] ?? self::inferred_task($s['name'])] + $s, SidecarStore::task_bindings()),
            'wakes' => static function (): ?array {
                $reply = SessionWakeService::list(null, true);

                return $reply['ok'] === true && isset($reply['wakes']) ? $reply['wakes'] : null;
            },
        ];
    }

    /**
     * The task of a session launched without one: its own newest `task` event, else, for a rotation receiver that has
     * not written one yet, its source's task. Rotation does not carry the binding, and without this a plan whose work
     * just rotated would read as having no owner.
     */
    private static function inferred_task(string $name): ?int
    {
        $sidecar = SidecarStore::read_sidecar($name);
        $agent = is_string($sidecar['agent'] ?? null) && $sidecar['agent'] !== '' ? $sidecar['agent'] : 'claude';
        $id = $sidecar['agent_session_id'] ?? null;
        $own = is_string($id) && $id !== '' ? LaunchLedgerStore::newest_task_event_id($agent, $id) : null;
        $source = $sidecar['rotated_from'] ?? null;
        if ($own !== null || !is_string($source) || $source === '') {
            return $own;
        }
        foreach (LaunchLedgerStore::find_by_session_name($source) as $row) {
            $task = is_int($row['task_id'] ?? null) && $row['task_id'] > 0 ? $row['task_id'] : LaunchLedgerStore::newest_task_event_id((string)$row['agent'], (string)$row['conversation_id']);
            if ($task !== null) {
                return $task;
            }
        }

        return null;
    }

    /**
     * The `todo:agent:show` shape ProjectClassifier::next_line() reads, rebuilt from a parsed reader document.
     *
     * @param array<string, mixed> $plan
     * @return array<string, mixed>
     */
    private static function show_shape(array $plan): array
    {
        return ['body' => $plan['body'] ?? '', 'comments' => ['items' => array_map(static fn (array $c): array =>
            ['id' => $c['id'], 'body' => $c['body'], 'createdAt' => gmdate('c', $c['created_at'])], $plan['comments'])]];
    }

    /** @return array{kind: string, label: string, session_name: ?string} */
    private static function owner(string $kind, string $label, ?string $session = null): array
    {
        return ['kind' => $kind, 'label' => $label, 'session_name' => $session];
    }
}
