<?php

declare(strict_types=1);

namespace HostAgent\Services\ProjectStatus;

use HostAgent\Services\Config;
use HostAgent\Services\ProcessRunner;

/**
 * Read-only view of one Dibs Group, reached only through the commands in SESSIONEER_PROJECTS_CMD
 * (`todo:agent:list`), SESSIONEER_PROJECTS_SUMMARY_CMD (`todo:agent:summary`) and, for one plan,
 * SESSIONEER_PROJECTS_SHOW_CMD (`todo:agent:show`), never a database.
 *
 * The list is the truth for open work and fails closed: an unset, failing, timed-out or wrong-shaped
 * command returns ok:false with no tasks, never a partial list. `todo:agent:list` carries closed tasks
 * only as ancestors of open ones, so closed counts come from the summary command; when that one is
 * unavailable the result flags it (`closed.available` false) and the open counts stay usable.
 */
class DibsReader
{
    private const DEFAULT_TIMEOUT_SECONDS = 30;
    private const MAX_DAYS = 90;

    /** @return array<string, mixed> */
    public static function read(int $area, int $group, int $days): array
    {
        $tasks = self::tasks($area, $group);

        if ($tasks['ok'] !== true) {
            return $tasks;
        }

        $summary = self::summary($area, $group, $days);
        $closed = $summary['ok'] === true
            ? ['available' => true, 'total' => $summary['closed_total'], 'recent' => $summary['closed_recent'], 'message' => null]
            : ['available' => false, 'total' => null, 'recent' => [], 'message' => $summary['message']];

        return ['ok' => true, 'tasks' => $tasks['tasks'], 'closed' => $closed];
    }

    /** @return array<string, mixed> */
    public static function tasks(int $area, int $group): array
    {
        if ($area <= 0 || $group <= 0) {
            return self::refuse('A project needs a positive Dibs area id and group id');
        }

        $command = trim(Config::sessioneer_config('SESSIONEER_PROJECTS_CMD', ''));

        if ($command === '') {
            return self::refuse('Project status is off: SESSIONEER_PROJECTS_CMD is not set');
        }

        $decoded = self::run($command . ' --area="$1" --group="$2"', [(string)$area, (string)$group]);

        $rows = $decoded['tasks'] ?? null;

        if (!is_array($rows) || !array_is_list($rows)) {
            return self::refuse('The Dibs list command (SESSIONEER_PROJECTS_CMD) failed or printed output that is not a task list');
        }

        $tasks = [];

        foreach ($rows as $row) {
            if (!is_array($row)) {
                return self::refuse('The Dibs list command printed a task row of the wrong shape');
            }

            if (($row['virtual'] ?? false) === true || ($row['context'] ?? false) === true) {
                continue;
            }

            $membership = self::membership($row, $group);

            if ($membership === null) {
                continue;
            }

            $task = self::task($row, $membership);

            if ($task === null) {
                return self::refuse('The Dibs list command printed a task row of the wrong shape');
            }

            $tasks[] = $task;
        }

        return ['ok' => true, 'tasks' => $tasks];
    }

    /** @return array<string, mixed> */
    public static function summary(int $area, int $group, int $days): array
    {
        if ($area <= 0 || $group <= 0 || $days < 1 || $days > self::MAX_DAYS) {
            return self::refuse('The summary needs a positive area id and group id and 1 to ' . self::MAX_DAYS . ' days');
        }

        $command = trim(Config::sessioneer_config('SESSIONEER_PROJECTS_SUMMARY_CMD', ''));

        if ($command === '') {
            return self::refuse('Closed-task counts are unavailable: SESSIONEER_PROJECTS_SUMMARY_CMD is not set');
        }

        $decoded = self::run($command . ' --area="$1" --group="$2" --days="$3"', [(string)$area, (string)$group, (string)$days]);
        $closed = is_array($decoded) ? ($decoded['closed'] ?? null) : null;

        if (!is_array($closed) || !is_int($closed['count'] ?? null) || $closed['count'] < 0 || !is_array($closed['recent'] ?? null) || !array_is_list($closed['recent'])) {
            return self::refuse('The Dibs summary command (SESSIONEER_PROJECTS_SUMMARY_CMD) failed or printed output of the wrong shape');
        }

        $recent = [];

        foreach ($closed['recent'] as $row) {
            if (!is_array($row) || !is_int($row['id'] ?? null) || !is_string($row['title'] ?? null) || !is_string($row['closedAt'] ?? null)) {
                return self::refuse('The Dibs summary command printed a closed-task row of the wrong shape');
            }

            $recent[] = ['id' => $row['id'], 'title' => $row['title'], 'closed_at' => $row['closedAt']];
        }

        return ['ok' => true, 'closed_total' => $closed['count'], 'closed_recent' => $recent];
    }

    /**
     * One plan with its children and comments. The comments are requested whole: the default page holds the
     * oldest 50, and the handoff line comes from the newest one.
     *
     * @return array<string, mixed> ok with the decoded `todo:agent:show` object as `plan`
     */
    public static function plan(int $planId): array
    {
        if ($planId <= 0) {
            return self::refuse('A plan needs a positive Dibs task id');
        }

        $command = trim(Config::sessioneer_config('SESSIONEER_PROJECTS_SHOW_CMD', ''));

        if ($command === '') {
            return self::refuse('Plan progress is unavailable: SESSIONEER_PROJECTS_SHOW_CMD is not set');
        }

        $show = self::run($command . ' --all-comments -- "$1"', [(string)$planId]);

        if ($show === null || ($show['id'] ?? null) !== $planId || !is_array($show['children'] ?? null) || !array_is_list($show['children'])) {
            return self::refuse('The Dibs show command (SESSIONEER_PROJECTS_SHOW_CMD) failed or printed output that is not the plan');
        }

        return ['ok' => true, 'plan' => $show];
    }

    /**
     * Every Dibs group that holds at least one task, read from the unfiltered list (an empty group is invisible).
     *
     * @return array<string, mixed> ok with `groups`, a list of {area, group, title}
     */
    public static function groups(): array
    {
        $command = trim(Config::sessioneer_config('SESSIONEER_PROJECTS_CMD', ''));

        if ($command === '') {
            return self::refuse('Project status is off: SESSIONEER_PROJECTS_CMD is not set');
        }

        $rows = self::run($command, [])['tasks'] ?? null;

        if (!is_array($rows) || !array_is_list($rows)) {
            return self::refuse('The Dibs list command (SESSIONEER_PROJECTS_CMD) failed or printed output that is not a task list');
        }

        $groups = [];

        foreach ($rows as $row) {
            foreach (is_array($row) && is_array($row['memberships'] ?? null) ? $row['memberships'] : [] as $membership) {
                if (is_array($membership) && is_int($membership['area'] ?? null) && is_int($membership['groupId'] ?? null) && $membership['groupId'] > 0) {
                    $groups[$membership['area'] . ':' . $membership['groupId']] ??= [
                        'area' => $membership['area'],
                        'group' => $membership['groupId'],
                        'title' => is_string($membership['group'] ?? null) && $membership['group'] !== '' ? $membership['group'] : 'Group ' . $membership['groupId'],
                    ];
                }
            }
        }

        $groups = array_values($groups);
        usort($groups, static fn (array $a, array $b): int => [$a['area'], $a['group']] <=> [$b['area'], $b['group']]);

        return ['ok' => true, 'groups' => $groups];
    }

    /** @return array{ok: false, message: string} */
    private static function refuse(string $message): array
    {
        return ['ok' => false, 'message' => $message];
    }

    /**
     * @param list<string> $args
     * @return array<string, mixed>|null the decoded top-level JSON object, null on any failure
     */
    private static function run(string $script, array $args): ?array
    {
        $timeout = (int)Config::sessioneer_config('SESSIONEER_PROJECTS_TIMEOUT_SECONDS', (string)self::DEFAULT_TIMEOUT_SECONDS);
        $result = ProcessRunner::run_process(['timeout', '-k', '5', (string)max(1, $timeout), 'sh', '-c', $script, 'sh', ...$args]);

        if ($result['exit'] !== 0) {
            return null;
        }

        $shape = json_decode($result['stdout']);
        $decoded = json_decode($result['stdout'], true);

        return is_object($shape) && is_array($decoded) ? $decoded : null;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>|null the membership in the requested group
     */
    private static function membership(array $row, int $group): ?array
    {
        foreach (is_array($row['memberships'] ?? null) ? $row['memberships'] : [] as $membership) {
            if (is_array($membership) && ($membership['groupId'] ?? null) === $group) {
                return $membership;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $membership
     * @return array<string, mixed>|null
     */
    private static function task(array $row, array $membership): ?array
    {
        $labels = $row['labels'] ?? null;
        $claim = self::claim($row['claim'] ?? null);

        if (!is_int($row['id'] ?? null) || !in_array($row['state'] ?? null, ['OPEN', 'CLOSED'], true) || !is_string($row['title'] ?? null)
            || !is_array($labels) || !array_is_list($labels) || array_filter($labels, 'is_string') !== $labels || $claim === false) {
            return null;
        }

        return [
            'id' => $row['id'],
            'number' => is_int($row['number'] ?? null) ? $row['number'] : null,
            'title' => $row['title'],
            'state' => $row['state'],
            'labels' => $labels,
            'parent' => is_int($row['parent'] ?? null) ? $row['parent'] : null,
            'container' => ($row['container'] ?? false) === true,
            'temporary' => ($row['temporary'] ?? false) === true,
            'modified_at' => is_string($row['modifiedAt'] ?? null) ? $row['modifiedAt'] : null,
            'closed_at' => is_string($row['closedAt'] ?? null) ? $row['closedAt'] : null,
            'status' => is_string($membership['status'] ?? null) ? $membership['status'] : null,
            'planned' => is_string($membership['planned'] ?? null) ? $membership['planned'] : null,
            'due' => is_string($membership['due'] ?? null) ? $membership['due'] : null,
            'claim' => $claim,
        ];
    }

    /**
     * @return array<string, mixed>|null|false null for no claim, false for a malformed one
     */
    private static function claim(mixed $claim): array|null|false
    {
        if ($claim === null) {
            return null;
        }

        if (!is_array($claim) || !is_string($claim['agentName'] ?? null)) {
            return false;
        }

        $parts = explode(':', $claim['agentName']);
        $id = count($parts) >= 3 ? end($parts) : '';

        return [
            'agent' => $parts[0],
            'conversation_id' => preg_match('/^[A-Za-z0-9_.-]+$/', $id) === 1 ? $id : null,
            'expired' => ($claim['isExpired'] ?? false) === true,
            'alive' => ($claim['isCurrentlyAlive'] ?? false) === true,
        ];
    }
}
