<?php

declare(strict_types=1);

namespace HostAgent\Services\ProjectStatus;

use HostAgent\Services\Config;

/**
 * The cross-project list of work that was left: dropped and untouched tasks, uncommitted or unpushed
 * repositories, unmerged branches and idle worktrees. Pure apart from the injected clock; ages count whole
 * UTC days and an item is stale at age >= the configured days (dropped tasks are listed at any age).
 */
class StaleService
{
    private const DEFAULT_DAYS = 7;
    private const SECONDS_PER_DAY = 86400;

    /** @var callable(): int */
    private $clock;

    public function __construct(private int $days, callable $clock)
    {
        $this->clock = $clock;
    }

    public static function days(): int
    {
        $value = Config::sessioneer_config('PROJECT_STATUS_STALE_DAYS', '');

        return preg_match('/^[0-9]+$/', $value) === 1 && (int)$value >= 1 ? (int)$value : self::DEFAULT_DAYS;
    }

    /**
     * @param array<string, array{tasks: list<array<string, mixed>>, repos: list<array<string, mixed>>}> $projects
     * @return list<array{kind: string, reason: string, project: string, age_days: ?int, id: ?int, path: ?string, branch: ?string, title: ?string}>
     */
    public function items(array $projects): array
    {
        $items = [];

        foreach ($projects as $project => $data) {
            foreach ($data['tasks'] as $task) {
                $item = $this->task_item((string)$project, $task);

                if ($item !== null) {
                    $items[] = $item;
                }
            }

            foreach ($data['repos'] as $repo) {
                if (($repo['ok'] ?? false) === true) {
                    array_push($items, ...$this->repo_items((string)$project, $repo));
                }
            }
        }

        usort($items, static fn (array $a, array $b): int => match (true) {
            $a['age_days'] === $b['age_days'] => 0,
            $a['age_days'] === null => 1,
            $b['age_days'] === null => -1,
            default => $b['age_days'] <=> $a['age_days'],
        });

        return $items;
    }

    /**
     * @param array<string, mixed> $task
     * @return array<string, mixed>|null
     */
    private function task_item(string $project, array $task): ?array
    {
        if (($task['state'] ?? null) !== 'OPEN' || ($task['container'] ?? false) === true) {
            return null;
        }

        $age = $this->age_of_date($task['modified_at'] ?? null);

        if (($task['dropped'] ?? false) === true) {
            return $this->item('dropped_task', 'Claimed by a session that is gone and holds no claim', $project, $age, id: $task['id'], title: $task['title']);
        }

        $inProgress = ($task['claim'] ?? null) !== null || ($task['status'] ?? null) === 'In Progress';

        if ($inProgress && $age !== null && $age >= $this->days) {
            return $this->item('untouched_task', "In progress, not touched for {$age} days", $project, $age, id: $task['id'], title: $task['title']);
        }

        return null;
    }

    /**
     * @param array<string, mixed> $repo
     * @return list<array<string, mixed>>
     */
    private function repo_items(string $project, array $repo): array
    {
        $top = (string)$repo['toplevel'];
        $items = [];
        $commitAge = isset($repo['commits'][0]['date']) ? $this->age_of_date($repo['commits'][0]['date']) : null;

        if ($commitAge !== null && $commitAge >= $this->days) {
            if ($repo['dirty'] + $repo['untracked'] > 0) {
                $items[] = $this->item('uncommitted', "Uncommitted changes, last commit {$commitAge} days ago", $project, $commitAge, path: $top);
            }

            if ($repo['unpushed'] > 0) {
                $items[] = $this->item('unpushed', "Unpushed commits, last commit {$commitAge} days ago", $project, $commitAge, path: $top);
            }
        }

        $ages = [];

        foreach ($repo['unmerged'] as $branch) {
            $ages[$branch['branch']] = $branch['age_days'];

            if ($branch['age_days'] >= $this->days) {
                $items[] = $this->item('unmerged_branch', "Not merged into {$repo['default_branch']}, {$branch['age_days']} days old", $project, $branch['age_days'], path: $top, branch: $branch['branch']);
            }
        }

        foreach ($repo['worktrees'] as $worktree) {
            $age = $ages[$worktree['branch'] ?? ''] ?? null;

            if ($worktree['main'] === false && $worktree['dirty'] === 0 && $worktree['untracked'] === 0 && $age !== null && $age >= $this->days) {
                $items[] = $this->item('idle_worktree', "Clean worktree on an unmerged branch, {$age} days old", $project, $age, path: $worktree['path'], branch: $worktree['branch']);
            }
        }

        return $items;
    }

    /** @return array<string, mixed> */
    private function item(string $kind, string $reason, string $project, ?int $age, ?int $id = null, ?string $path = null, ?string $branch = null, ?string $title = null): array
    {
        return ['kind' => $kind, 'reason' => $reason, 'project' => $project, 'age_days' => $age, 'id' => $id, 'path' => $path, 'branch' => $branch, 'title' => $title];
    }

    private function age_of_date(mixed $date): ?int
    {
        if (!is_string($date) || $date === '') {
            return null;
        }

        try {
            $time = (new \DateTimeImmutable($date, new \DateTimeZone('UTC')))->getTimestamp();
        } catch (\Throwable) {
            return null;
        }

        return max(0, intdiv(($this->clock)() - $time, self::SECONDS_PER_DAY));
    }
}
