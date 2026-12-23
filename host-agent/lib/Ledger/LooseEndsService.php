<?php

declare(strict_types=1);

namespace HostAgent\Ledger;

use HostAgent\Services\SessionWakeService;
use HostAgent\Stores\LaunchLedgerStore;

/**
 * The `loose_ends` host action: the launch ledger joined with Dibs and the
 * wake queue at read time, listing work that stopped without a next owner.
 * Read-only: nothing here writes to the ledger, history, sidecars or Dibs.
 *
 * Request: days (int 1..365, default 14), the window of ledger rows (by
 * last_seen_at) that are candidates. Successors, helpers and receivers are
 * looked up in the whole ledger.
 */
final class LooseEndsService
{
    public const CASES = [
        'unfinished_on_open_plan',
        'no_task',
        'waiting_without_wake',
        'handoff_not_started',
        'continue_without_launch',
    ];

    private const DEFAULT_DAYS = 14;

    private const MAX_DAYS = 365;

    /** End states that already hand the work on, or have their own, narrower case. */
    private const NOT_UNFINISHED = ['done', 'safe to archive', 'waiting on other work', 'continue elsewhere'];

    private const ITEM_KEYS = [
        'case' => null, 'detail' => null, 'agent' => null, 'conversation_id' => null, 'session_name' => null,
        'title' => null, 'workdir' => null, 'archived' => null, 'last_seen_at' => null, 'end_state' => null,
        'status_line' => null, 'task_id' => null, 'plan_id' => null, 'comment_id' => null, 'handoff_at' => null, 'receiver' => null,
    ];

    /** @var list<array<string, mixed>> */
    private array $rows = [];

    /** @var array<string, array{task: ?string, state: ?string, state_at: ?int, previous_state_at: ?int}> */
    private array $events = [];

    /** @var list<array<string, mixed>>|null null when the wake queue could not be read */
    private ?array $wakes = null;

    private ?LooseEndsDibsReader $dibs = null;

    /**
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public static function list(array $request): array
    {
        $days = self::DEFAULT_DAYS;
        if (array_key_exists('days', $request)) {
            if (!is_int($request['days']) || $request['days'] < 1 || $request['days'] > self::MAX_DAYS) {
                return ['ok' => false, 'message' => 'days must be an integer from 1 to ' . self::MAX_DAYS];
            }
            $days = $request['days'];
        }

        return (new self())->build($days, time());
    }

    /** @return array<string, mixed> */
    private function build(int $days, int $now): array
    {
        $since = $now - $days * 86400;
        $this->rows = LaunchLedgerStore::all();
        $this->events = LaunchLedgerStore::event_summary();
        $wakeReply = SessionWakeService::list(null, true);
        $this->wakes = $wakeReply['ok'] ? array_values(array_filter(
            $wakeReply['wakes'] ?? [],
            static fn (array $w): bool => in_array($w['state'] ?? null, ['scheduled', 'running'], true),
        )) : null;
        $this->dibs = LooseEndsDibsReader::configured() ? new LooseEndsDibsReader() : null;

        $candidates = array_values(array_filter($this->rows, static fn (array $row): bool => (int)$row['last_seen_at'] >= $since));
        $items = array_fill_keys(self::CASES, []);

        foreach ($candidates as $row) {
            foreach ($this->conversation_cases($row) as $case => $detail) {
                $items[$case][] = $this->conversation_item($row, $case, $detail);
            }
        }
        $items['handoff_not_started'] = $this->handoff_items($candidates);

        $out = [];
        foreach ($items as $case => $list) {
            $sortKey = $case === 'handoff_not_started' ? 'handoff_at' : 'last_seen_at';
            usort($list, static fn (array $a, array $b): int => [$b[$sortKey], $a['conversation_id'] ?? '', $a['plan_id'] ?? 0] <=> [$a[$sortKey], $b['conversation_id'] ?? '', $b['plan_id'] ?? 0]);
            array_push($out, ...$list);
        }

        return [
            'ok' => true,
            'days' => $days,
            'since' => $since,
            'dibs' => $this->dibs === null ? 'off' : ($this->dibs->failed() ? 'failed' : 'ok'),
            'wakes' => $this->wakes === null ? 'failed' : 'ok',
            'items' => $out,
        ];
    }

    /**
     * Every conversation case a row falls in, each with its detail.
     *
     * @param array<string, mixed> $row
     * @return array<string, string>
     */
    private function conversation_cases(array $row): array
    {
        $endState = is_string($row['end_state'] ?? null) ? $row['end_state'] : null;
        $task = $this->task_of($row);
        $cases = [];

        if ($task === null && $row['agent'] !== 'ollama' && ($row['launcher'] ?? null) !== 'quick prompt') {
            $cases['no_task'] = 'Never bound to a Dibs task or plan';
        }
        if ($endState === 'continue elsewhere' && $this->continue_without_launch($row, $task)) {
            $cases['continue_without_launch'] = 'Said to continue in a different session, and no session was launched from it';
        }
        if ($endState === 'waiting on other work' && $this->waiting_without_wake($row)) {
            $cases['waiting_without_wake'] = 'Waiting on other work with no wake scheduled and no live helper session';
        }
        $plan = $task === null ? null : $this->unfinished_on_open_plan($row, $endState, $task);
        if ($plan !== null) {
            $cases['unfinished_on_open_plan'] = "Archived without a final status while plan {$plan} has open steps";
        }

        return $cases;
    }

    /** @param array<string, mixed> $row */
    private function continue_without_launch(array $row, ?int $task): bool
    {
        return !$this->has_successor($row) && ($task === null || !in_array($task, $this->start_wake_ids(), true));
    }

    /** @param array<string, mixed> $row */
    private function waiting_without_wake(array $row): bool
    {
        $id = (string)$row['conversation_id'];
        if ($this->wakes === null || $this->has_successor($row) || $this->has_live_child($id)) {
            return false;
        }
        foreach ($this->wakes as $wake) {
            if (($wake['agent_session_id'] ?? null) === $id) {
                return false;
            }
        }

        return true;
    }

    /**
     * The plan id when the row is archived unfinished on a plan with open steps, else null.
     *
     * @param array<string, mixed> $row
     */
    private function unfinished_on_open_plan(array $row, ?string $endState, int $task): ?int
    {
        if ($row['archived_at'] === null || in_array($endState, self::NOT_UNFINISHED, true) || $this->dibs === null || $this->has_successor($row)) {
            return null;
        }

        $scope = $this->plan_scope($task);
        if ($scope === null || !$scope['open']) {
            return null;
        }
        foreach ($this->rows as $other) {
            if ($other['archived_at'] === null && in_array($this->task_of($other), $scope['ids'], true)) {
                return null;
            }
        }

        return $scope['plan'];
    }

    /**
     * The plan a task belongs to: its id, every id in it, and whether any step is open.
     *
     * @return array{plan: int, ids: list<int>, open: bool}|null null when Dibs could not answer
     */
    private function plan_scope(int $task): ?array
    {
        $doc = $this->dibs?->read($task);
        if ($doc === null) {
            return null;
        }

        $plan = $doc;
        if ($doc['parent'] !== null) {
            $plan = $this->dibs->read($doc['parent']['id']);
            if ($plan === null) {
                return null;
            }
        }

        if ($plan['children'] === []) {
            return ['plan' => $plan['id'], 'ids' => [$plan['id']], 'open' => $plan['state'] === 'OPEN'];
        }

        $ids = [$plan['id']];
        $open = false;
        foreach ($plan['children'] as $child) {
            $ids[] = $child['id'];
            $open = $open || $child['state'] === 'OPEN';
        }

        return ['plan' => $plan['id'], 'ids' => $ids, 'open' => $open];
    }

    /**
     * @param list<array<string, mixed>> $candidates
     * @return list<array<string, mixed>>
     */
    private function handoff_items(array $candidates): array
    {
        if ($this->dibs === null) {
            return [];
        }

        $plans = [];
        foreach ($candidates as $row) {
            $task = $this->task_of($row);
            $doc = $task === null ? null : $this->dibs->read($task);
            if ($doc === null) {
                continue;
            }
            $planId = $doc['parent']['id'] ?? ($doc['children'] !== [] ? $doc['id'] : null);
            if ($planId !== null) {
                $plans[$planId] = true;
            }
        }

        $items = [];
        foreach (array_keys($plans) as $planId) {
            $item = $this->handoff_item($planId);
            if ($item !== null) {
                $items[] = $item;
            }
        }

        return $items;
    }

    /** @return array<string, mixed>|null */
    private function handoff_item(int $planId): ?array
    {
        $plan = $this->dibs?->read($planId);
        if ($plan === null || $plan['state'] !== 'OPEN') {
            return null;
        }

        $ids = array_merge([$planId], array_column($plan['children'], 'id'));
        $docs = [$plan];
        foreach ($plan['children'] as $child) {
            if ($child['state'] === 'OPEN') {
                // Only documents already read for a candidate row: no extra Dibs call per step.
                $doc = $this->dibs->cached($child['id']);
                if ($doc !== null && $doc['state'] === 'OPEN') {
                    $docs[] = $doc;
                }
            }
        }

        $newest = null;
        foreach ($docs as $doc) {
            foreach ($doc['comments'] as $comment) {
                if (self::first_line($comment['body']) !== null && str_starts_with((string)self::first_line($comment['body']), 'Handoff:')
                    && ($newest === null || $comment['created_at'] > $newest['created_at'] || ($comment['created_at'] === $newest['created_at'] && $comment['id'] > $newest['id']))) {
                    $newest = $comment + ['task_id' => $doc['id']];
                }
            }
        }
        if ($newest === null) {
            return null;
        }

        $at = $newest['created_at'];
        $lines = preg_split('/\R/', $newest['body']) ?: [];
        $sourceText = (string)self::first_line($newest['body']);
        $receiver = null;
        foreach ($lines as $line) {
            $line = trim($line);
            if (str_starts_with($line, 'Session:')) {
                $sourceText .= "\n" . $line;
            } elseif (str_starts_with($line, 'Resume:') && preg_match('/--resume\s+([A-Za-z0-9_.:-]+)/', $line, $m) === 1) {
                $receiver = $m[1];
            }
        }

        foreach ($this->rows as $row) {
            $id = (string)$row['conversation_id'];
            if ($receiver !== null && $id === $receiver && (int)$row['last_seen_at'] >= $at) {
                return null;
            }
            if (!str_contains($sourceText, $id) && (int)$row['first_seen_at'] >= $at && in_array($this->task_of($row), $ids, true)) {
                return null;
            }
        }
        foreach ($this->wakes ?? [] as $wake) {
            if ($receiver !== null && ($wake['agent_session_id'] ?? null) === $receiver) {
                return null;
            }
        }
        if (array_intersect([$planId, $newest['task_id']], $this->start_wake_ids()) !== []) {
            return null;
        }

        return array_merge(self::ITEM_KEYS, [
            'case' => 'handoff_not_started',
            'detail' => $receiver !== null
                ? "The newest handoff on plan {$planId} names receiver {$receiver}, which has not run since"
                : "No session has picked up the newest handoff on plan {$planId}",
            'title' => $plan['title'],
            'task_id' => $newest['task_id'],
            'plan_id' => $planId,
            'comment_id' => $newest['id'],
            'handoff_at' => $at,
            'receiver' => $receiver,
        ]);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function conversation_item(array $row, string $case, string $detail): array
    {
        $summary = $this->events[$row['agent'] . "\0" . $row['conversation_id']] ?? null;

        return array_merge(self::ITEM_KEYS, [
            'case' => $case,
            'detail' => $detail,
            'agent' => $row['agent'],
            'conversation_id' => $row['conversation_id'],
            'session_name' => $row['session_name'],
            'title' => $row['title'],
            'workdir' => $row['workdir'],
            'archived' => $row['archived_at'] !== null,
            'last_seen_at' => $row['last_seen_at'],
            'end_state' => $row['end_state'] ?? null,
            'status_line' => $summary['state'] ?? null,
            'task_id' => $this->task_of($row),
        ]);
    }

    /** @param array<string, mixed> $row */
    private function task_of(array $row): ?int
    {
        if (is_int($row['task_id'] ?? null)) {
            return $row['task_id'];
        }
        $task = $this->events[$row['agent'] . "\0" . $row['conversation_id']]['task'] ?? null;

        return is_string($task) && ctype_digit($task) && (int)$task > 0 ? (int)$task : null;
    }

    /** @param array<string, mixed> $row */
    private function has_successor(array $row): bool
    {
        $id = (string)$row['conversation_id'];
        $since = $this->events[$row['agent'] . "\0" . $id]['previous_state_at'] ?? 0;

        foreach ($this->rows as $other) {
            if ($other['agent'] === $row['agent'] && $other['conversation_id'] === $id) {
                continue;
            }
            if (($other['previous_conversation_id'] ?? null) === $id
                || (($other['launcher'] ?? null) === 'rotation' && ($other['launcher_id'] ?? null) === $id)
                || (($other['parent']['agent_session_id'] ?? null) === $id && (int)$other['first_seen_at'] >= $since)) {
                return true;
            }
        }

        return false;
    }

    private function has_live_child(string $id): bool
    {
        foreach ($this->rows as $other) {
            if ($other['archived_at'] === null && ($other['parent']['agent_session_id'] ?? null) === $id) {
                return true;
            }
        }

        return false;
    }

    /**
     * Task and plan ids named by pending fresh-start wakes (`--schedule-reset --handoff/--plan`).
     *
     * @return list<int>
     */
    private function start_wake_ids(): array
    {
        $ids = [];
        foreach ($this->wakes ?? [] as $wake) {
            array_push($ids, ...self::wake_task_ids($wake));
        }

        return $ids;
    }

    /** @param array<string, mixed> $wake
     * @return list<int>
     */
    public static function wake_task_ids(array $wake): array
    {
        if (($wake['kind'] ?? null) === 'start' && is_string($wake['prompt'] ?? null)
            && preg_match_all('/\b(?:task|plan)\s+(\d+)\b/i', $wake['prompt'], $m) > 0) {
            return array_map('intval', $m[1]);
        }
        return [];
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
}
