<?php

declare(strict_types=1);

namespace HostAgent\Services\ProjectStatus;

use HostAgent\Services\Config;
use HostAgent\Services\InboxService;

/**
 * Which Dibs Group, repositories and `project <name>` tag aliases make up one project on the status page.
 *
 * The file is plain PHP (host-agent/config/projects.php, or PROJECTS_CONFIG_FILE) so it can carry
 * comments. A bad entry is reported on its own project and never repaired by guessing: an ambiguous
 * repo or alias is removed from every project that claims it, so no card shows another project's data.
 *
 * @phpstan-type Project array{key: string, label: string, area: int, group: int, repos: list<string>, tags: list<string>, errors: list<string>}
 */
class ProjectMap
{
    /**
     * @param list<array{area: int, group: int}>|null $knownGroups the Dibs groups that exist; null skips that check
     * @return array{configured: bool, errors: list<string>, projects: array<string, Project>}
     */
    public static function load(?array $knownGroups = null): array
    {
        $path = Config::sessioneer_config('PROJECTS_CONFIG_FILE', Config::sessioneer_repo_root() . '/host-agent/config/projects.php');

        if (!is_file($path)) {
            return ['configured' => false, 'errors' => [], 'projects' => []];
        }

        try {
            $raw = require $path;
        } catch (\Throwable $e) {
            return ['configured' => true, 'errors' => ['The project map ' . $path . ' failed to load: ' . $e->getMessage()], 'projects' => []];
        }

        if (!is_array($raw)) {
            return ['configured' => true, 'errors' => ['The project map ' . $path . ' must return an array of projects'], 'projects' => []];
        }

        $projects = [];

        foreach ($raw as $key => $entry) {
            $key = (string)$key;
            $projects[$key] = self::project($key, $entry);
        }

        $projects = self::reject_duplicates($projects);

        if ($knownGroups !== null) {
            foreach ($projects as $key => $project) {
                if ($project['area'] > 0 && $project['group'] > 0 && !self::group_known($knownGroups, $project['area'], $project['group'])) {
                    $projects[$key]['errors'][] = 'Unknown Dibs group ' . $project['group'] . ' in area ' . $project['area'];
                }
            }
        }

        return ['configured' => true, 'errors' => [], 'projects' => $projects];
    }

    /**
     * @param array{projects: array<string, Project>} $map
     * @param string $key a key as InboxService::project_of yields it
     */
    public static function resolve(array $map, string $key): ?string
    {
        $key = InboxService::project_key($key);

        if ($key === '') {
            return null;
        }

        $named = [];
        $byRepo = [];

        foreach ($map['projects'] as $projectKey => $project) {
            if (InboxService::project_key((string)$projectKey) === $key || InboxService::project_key($project['label']) === $key || in_array($key, array_map(InboxService::project_key(...), $project['tags']), true)) {
                $named[] = (string)$projectKey;
            }

            foreach ($project['repos'] as $repo) {
                if (InboxService::project_key(basename($repo)) === $key) {
                    $byRepo[(string)$projectKey] = true;
                }
            }
        }

        $named = array_values(array_unique($named));
        $matches = $named !== [] ? $named : array_keys($byRepo);

        return count($matches) === 1 ? (string)$matches[0] : null;
    }

    /**
     * @param array{projects: array<string, Project>} $map
     * @param array<string, mixed> $row a session row
     */
    public static function resolve_session(array $map, array $row): ?string
    {
        return self::resolve($map, InboxService::project_of($row)['key']);
    }

    /** @return Project */
    private static function project(string $key, mixed $entry): array
    {
        $project = ['key' => $key, 'label' => $key, 'area' => 0, 'group' => 0, 'repos' => [], 'tags' => [], 'errors' => []];

        if (!is_array($entry)) {
            $project['errors'][] = 'The entry for "' . $key . '" must be an array';

            return $project;
        }

        if (isset($entry['label'])) {
            if (is_string($entry['label']) && trim($entry['label']) !== '') {
                $project['label'] = trim($entry['label']);
            } else {
                $project['errors'][] = 'label must be a non-empty string';
            }
        }

        foreach (['area', 'group'] as $field) {
            if (is_int($entry[$field] ?? null) && $entry[$field] > 0) {
                $project[$field] = $entry[$field];
            } else {
                $project['errors'][] = $field . ' must be a positive Dibs id';
            }
        }

        $project['repos'] = self::repos($entry['repos'] ?? [], $project['errors']);
        $project['tags'] = self::tags($entry['tags'] ?? [], $project['errors']);

        return $project;
    }

    /**
     * @param list<string> $errors
     * @return list<string>
     */
    private static function repos(mixed $paths, array &$errors): array
    {
        if (!is_array($paths)) {
            $errors[] = 'repos must be a list of paths';

            return [];
        }

        $repos = [];

        foreach ($paths as $path) {
            if (!is_string($path) || trim($path) === '') {
                $errors[] = 'repos holds an entry that is not a path';
                continue;
            }

            $expanded = str_starts_with($path, '~/') ? Config::home_root() . substr($path, 1) : $path;

            if (!str_starts_with($expanded, '/')) {
                $errors[] = 'Repo path ' . $path . ' must be absolute or start with ~/';
                continue;
            }

            $real = realpath($expanded);

            if ($real === false || !is_dir($real)) {
                $errors[] = 'Repo path ' . $path . ' is not a directory';
                continue;
            }

            if (!in_array($real, $repos, true)) {
                $repos[] = $real;
            }
        }

        return $repos;
    }

    /**
     * @param list<string> $errors
     * @return list<string>
     */
    private static function tags(mixed $aliases, array &$errors): array
    {
        if (!is_array($aliases)) {
            $errors[] = 'tags must be a list of names';

            return [];
        }

        $tags = [];

        foreach ($aliases as $alias) {
            $tag = is_string($alias) ? mb_strtolower(trim($alias)) : '';

            if ($tag === '') {
                $errors[] = 'tags holds an empty or non-string alias';
                continue;
            }

            if (!in_array($tag, $tags, true)) {
                $tags[] = $tag;
            }
        }

        return $tags;
    }

    /**
     * @param array<string, Project> $projects
     * @return array<string, Project>
     */
    private static function reject_duplicates(array $projects): array
    {
        $repoOwners = [];
        $tagOwners = [];
        $groupOwners = [];

        foreach ($projects as $key => $project) {
            foreach ($project['repos'] as $repo) {
                $repoOwners[$repo][] = (string)$key;
            }

            foreach ($project['tags'] as $tag) {
                $tagOwners[$tag][] = (string)$key;
            }

            if ($project['area'] > 0 && $project['group'] > 0) {
                $groupOwners[$project['area'] . ':' . $project['group']][] = (string)$key;
            }
        }

        foreach ($repoOwners as $repo => $owners) {
            foreach (self::shared($owners) as $key => $others) {
                $projects[$key]['errors'][] = 'Repo ' . $repo . ' is also mapped by ' . $others;
                $projects[$key]['repos'] = array_values(array_diff($projects[$key]['repos'], [(string)$repo]));
            }
        }

        foreach ($tagOwners as $tag => $owners) {
            foreach (self::shared($owners) as $key => $others) {
                $projects[$key]['errors'][] = 'Tag alias "' . $tag . '" is also claimed by ' . $others;
                $projects[$key]['tags'] = array_values(array_diff($projects[$key]['tags'], [(string)$tag]));
            }
        }

        foreach ($groupOwners as $pair => $owners) {
            foreach (self::shared($owners) as $key => $others) {
                [$area, $group] = explode(':', (string)$pair);
                $projects[$key]['errors'][] = 'Dibs group ' . $group . ' in area ' . $area . ' is also mapped by ' . $others;
            }
        }

        return $projects;
    }

    /**
     * @param list<string> $owners
     * @return array<string, string> each owner => the other owners, when more than one claims the item
     */
    private static function shared(array $owners): array
    {
        $owners = array_values(array_unique($owners));

        if (count($owners) < 2) {
            return [];
        }

        $shared = [];

        foreach ($owners as $owner) {
            $shared[$owner] = implode(', ', array_diff($owners, [$owner]));
        }

        return $shared;
    }

    /** @param list<array{area: int, group: int}> $known */
    private static function group_known(array $known, int $area, int $group): bool
    {
        foreach ($known as $pair) {
            if ($pair['area'] === $area && $pair['group'] === $group) {
                return true;
            }
        }

        return false;
    }
}
