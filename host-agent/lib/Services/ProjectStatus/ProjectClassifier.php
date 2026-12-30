<?php

declare(strict_types=1);

namespace HostAgent\Services\ProjectStatus;

/**
 * The pure rules that turn DibsReader::tasks() rows into the project card numbers. No process, no Dibs,
 * no filesystem: every method reads only its arguments.
 *
 * An open non-container task lands in the first matching bucket: in progress (any claim, live or lapsed,
 * or status In Progress), planned (an open plan ancestor, label next, or a planned date), bug, request,
 * other. A bug that is also in progress or planned is counted once, in that bucket, and still listed in
 * `bugs`. Status Todo never counts as in progress. Done comes from the closed block's total, never from
 * CLOSED rows, which only appear in the list as ancestors of open ones.
 */
class ProjectClassifier
{
    private const PLAN_LABEL = 'plan';
    private const BUG_LABEL = 'bug';
    private const PLANNED_LABELS = ['next'];
    private const REQUEST_LABELS = ['feature request', 'idea', 'someday', 'backlog'];
    private const IN_PROGRESS_STATUS = 'In Progress';
    private const BLOCKED_STATUS = 'Blocked';
    private const NOT_NEXT_LABELS = ['waiting', 'decision needed', 'needs research'];
    private const HANDOFF_LENGTH = 200;

    /**
     * @param list<array<string, mixed>> $tasks DibsReader::tasks() rows
     * @param array<string, mixed> $closed the DibsReader::read() closed block
     * @return array{counts: array<string, int|null>, bugs: list<array{id: int, title: string, bucket: string}>, requests: list<array{id: int, title: string}>}
     */
    public static function classify(array $tasks, array $closed): array
    {
        $byId = self::index($tasks);
        $counts = ['done' => is_int($closed['total'] ?? null) ? $closed['total'] : null, 'in_progress' => 0, 'planned' => 0, 'bug' => 0, 'request' => 0, 'other' => 0];
        $bugs = [];
        $requests = [];

        foreach ($tasks as $task) {
            $bucket = self::bucket($task, $byId);

            if ($bucket === null || $bucket === 'done') {
                continue;
            }

            $counts[$bucket]++;

            if (self::has_label($task, self::BUG_LABEL)) {
                $bugs[] = ['id' => $task['id'], 'title' => $task['title'], 'bucket' => $bucket];
            }

            if ($bucket === 'request') {
                $requests[] = ['id' => $task['id'], 'title' => $task['title']];
            }
        }

        return ['counts' => $counts, 'bugs' => $bugs, 'requests' => $requests];
    }

    /**
     * @param array<string, mixed> $task
     * @param array<int, array<string, mixed>> $byId the group's rows by id
     * @return 'done'|'in_progress'|'planned'|'bug'|'request'|'other'|null null for a container
     */
    public static function bucket(array $task, array $byId): ?string
    {
        if (($task['container'] ?? false) === true) {
            return null;
        }

        if (($task['state'] ?? null) === 'CLOSED') {
            return 'done';
        }

        if (($task['claim'] ?? null) !== null || ($task['status'] ?? null) === self::IN_PROGRESS_STATUS) {
            return 'in_progress';
        }

        if (self::has_plan_ancestor($task, $byId, true) || self::has_any_label($task, self::PLANNED_LABELS) || is_string($task['planned'] ?? null)) {
            return 'planned';
        }

        if (self::has_label($task, self::BUG_LABEL)) {
            return 'bug';
        }

        return self::has_any_label($task, self::REQUEST_LABELS) ? 'request' : 'other';
    }

    /**
     * The open top-level plan with the highest id that still has an open direct child.
     *
     * @param list<array<string, mixed>> $tasks
     * @return array<string, mixed>|null
     */
    public static function newest_plan(array $tasks): ?array
    {
        $byId = self::index($tasks);
        $withOpenChild = [];

        foreach ($tasks as $task) {
            if (($task['state'] ?? null) === 'OPEN' && is_int($task['parent'] ?? null)) {
                $withOpenChild[$task['parent']] = true;
            }
        }

        $newest = null;

        foreach ($tasks as $task) {
            if (self::has_label($task, self::PLAN_LABEL) && ($task['state'] ?? null) === 'OPEN' && isset($withOpenChild[$task['id']])
                && !self::has_plan_ancestor($task, $byId, false) && ($newest === null || $task['id'] > $newest['id'])) {
                $newest = $task;
            }
        }

        return $newest;
    }

    /** @param list<array<string, mixed>> $tasks
     * @return list<array<string, mixed>>
     */
    public static function open_plans(array $tasks): array
    {
        $byId = self::index($tasks);
        $plans = array_values(array_filter($tasks, static fn (array $task): bool =>
            ($task['state'] ?? null) === 'OPEN' && self::has_label($task, self::PLAN_LABEL)
            && !self::has_plan_ancestor($task, $byId, false)));
        usort($plans, static fn (array $a, array $b): int => $b['id'] <=> $a['id']);

        return array_slice($plans, 0, 10);
    }

    /** @param array<string, mixed> $show */
    public static function next_line(array $show): ?string
    {
        $comments = array_values(array_filter($show['comments']['items'] ?? [], static fn (array $c): bool =>
            !($c['withheld'] ?? false) && preg_match('/\AHandoff:/', trim($c['body'] ?? '')) === 1));
        usort($comments, static fn (array $a, array $b): int =>
            [strtotime($b['createdAt'] ?? '') ?: 0, $b['id'] ?? 0] <=> [strtotime($a['createdAt'] ?? '') ?: 0, $a['id'] ?? 0]);
        if ($comments !== [] && preg_match('/^NEXT:[ \t]*([^\r\n]*)/mi', $comments[0]['body'], $m) === 1) {
            return mb_substr(trim($m[1]), 0, 300, 'UTF-8');
        }
        preg_match_all('/^NEXT:[ \t]*([^\r\n]*)/mi', $show['body'] ?? '', $m);

        return $m[1] === [] ? null : mb_substr(trim($m[1][count($m[1]) - 1]), 0, 300, 'UTF-8');
    }

    /**
     * @param array<string, mixed> $show a `todo:agent:show <plan>` payload
     * @param array<int, array<string, mixed>> $byId the group's rows by id: claim and status come from there
     * @return array{plan_id: int, total: int, open: int, closed: int, next_up: array{id: int, title: string, handoff: string|null}|null}
     */
    public static function plan_progress(array $show, array $byId): array
    {
        $children = is_array($show['children'] ?? null) ? $show['children'] : [];
        $open = 0;
        $closed = 0;
        $next = null;

        foreach ($children as $child) {
            if (!is_array($child) || !is_int($child['id'] ?? null)) {
                continue;
            }

            if (($child['state'] ?? null) === 'CLOSED') {
                $closed++;
                continue;
            }

            $open++;

            if ($next === null && self::eligible($child, $byId[$child['id']] ?? null)) {
                $next = $child;
            }
        }

        return [
            'plan_id' => is_int($show['id'] ?? null) ? $show['id'] : 0,
            'total' => $open + $closed,
            'open' => $open,
            'closed' => $closed,
            'next_up' => $next === null ? null : [
                'id' => $next['id'],
                'title' => is_string($next['title'] ?? null) ? $next['title'] : '',
                'handoff' => self::handoff($show['comments']['items'] ?? null),
            ],
        ];
    }

    /**
     * @param array<string, mixed> $child the show payload's child
     * @param array<string, mixed>|null $row the same task in the group rows, when it is there
     */
    private static function eligible(array $child, ?array $row): bool
    {
        $source = $row ?? $child;

        return ($row['claim'] ?? null) === null
            && ($row['status'] ?? null) !== self::BLOCKED_STATUS
            && !self::has_any_label($source, self::NOT_NEXT_LABELS);
    }

    /** The Next: line of the newest trusted checkpoint, else its first characters. */
    private static function handoff(mixed $comments): ?string
    {
        if (!is_array($comments)) {
            return null;
        }

        $newest = null;

        foreach ($comments as $comment) {
            if (!is_array($comment) || ($comment['withheld'] ?? false) !== false || !is_string($comment['body'] ?? null)) {
                continue;
            }

            if ($newest === null || strcmp((string)($comment['createdAt'] ?? ''), (string)($newest['createdAt'] ?? '')) >= 0) {
                $newest = $comment;
            }
        }

        $body = $newest === null ? '' : trim($newest['body']);

        if ($body === '') {
            return null;
        }

        if (preg_match('/^Next:[ \t]*(\S[^\r\n]*)$/m', $body, $match) === 1) {
            return trim($match[1]);
        }

        return substr($body, 0, self::HANDOFF_LENGTH);
    }

    /**
     * @param array<string, mixed> $task
     * @param array<int, array<string, mixed>> $byId
     */
    private static function has_plan_ancestor(array $task, array $byId, bool $openOnly): bool
    {
        $seen = [$task['id'] => true];
        $parent = $task['parent'] ?? null;

        while (is_int($parent) && isset($byId[$parent]) && !isset($seen[$parent])) {
            $seen[$parent] = true;
            $ancestor = $byId[$parent];

            if (self::has_label($ancestor, self::PLAN_LABEL) && (!$openOnly || ($ancestor['state'] ?? null) === 'OPEN')) {
                return true;
            }

            $parent = $ancestor['parent'] ?? null;
        }

        return false;
    }

    /**
     * @param list<array<string, mixed>> $tasks
     * @return array<int, array<string, mixed>>
     */
    private static function index(array $tasks): array
    {
        $byId = [];

        foreach ($tasks as $task) {
            $byId[$task['id']] = $task;
        }

        return $byId;
    }

    /** @param array<string, mixed> $task */
    private static function has_label(array $task, string $label): bool
    {
        return in_array($label, is_array($task['labels'] ?? null) ? $task['labels'] : [], true);
    }

    /**
     * @param array<string, mixed> $task
     * @param list<string> $labels
     */
    private static function has_any_label(array $task, array $labels): bool
    {
        return array_intersect($labels, is_array($task['labels'] ?? null) ? $task['labels'] : []) !== [];
    }
}
