<?php

declare(strict_types=1);

namespace HostAgent\Services\ProjectStatus;

use HostAgent\Stores\SessionStatusStore;
use HostAgent\Stores\SidecarStore;

/**
 * Which tracked sessions touched one project since a time, for the timeline: one entry per session, stamped with
 * its last status change. A session belongs to a project the way the dashboard groups it (a `project <name>` tag,
 * else the workdir's folder name), resolved against the whole project map so an ambiguous name matches nothing.
 */
class ProjectSessionActivity
{
    /**
     * @param array<string, mixed> $project a ProjectMap project
     * @return list<array{session: string, at: string}>
     */
    public static function since(array $project, int $sinceTs): array
    {
        $map = ProjectMap::load();
        $recent = [];

        foreach (SessionStatusStore::read_many() as $name => $status) {
            $updated = is_numeric($status['updated_at'] ?? null) ? (int)$status['updated_at'] : 0;

            if ($updated >= $sinceTs) {
                $recent[(string)$name] = $updated;
            }
        }

        if ($recent === []) {
            return [];
        }

        $tags = SidecarStore::tags_by_session();
        $out = [];

        foreach ($recent as $name => $updated) {
            $row = ['tags' => $tags[$name] ?? [], 'workdir' => SidecarStore::read_sidecar($name)['workdir'] ?? null];

            if (ProjectMap::resolve_session($map, $row) === $project['key']) {
                $out[] = ['session' => $name, 'at' => gmdate('c', $updated)];
            }
        }

        return $out;
    }
}
