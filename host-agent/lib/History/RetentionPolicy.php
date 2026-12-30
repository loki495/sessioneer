<?php
declare(strict_types=1);
namespace HostAgent\History;

final class RetentionPolicy
{
    /** @param array{state: string, closed_at: ?int, parent_state: ?string}|null $task
     * @return array{status: string, eligible_at: ?int} */
    public static function classify(?int $taskId, ?array $task, bool $pinned, int $now, int $days): array
    {
        $at = null;
        if ($pinned) $status = 'pinned';
        elseif ($taskId === null) $status = 'needs_approval';
        elseif ($task === null) $status = 'unknown';
        elseif ($task['state'] === 'CLOSED' && $task['closed_at'] !== null && ($task['parent_state'] === null || $task['parent_state'] === 'CLOSED')) {
            $at = $task['closed_at'] + $days * 86400;
            $status = $now >= $at ? 'eligible' : 'waiting';
        } else $status = 'needs_approval';
        return ['status' => $status, 'eligible_at' => $at];
    }
}
