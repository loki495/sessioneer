<?php

declare(strict_types=1);

namespace HostAgent\Services;

/**
 * Read-only git facts about a work directory, for the dropped-work list. Every call is array argv
 * with --no-optional-locks, so asking never rewrites the index or takes a lock a running agent needs.
 */
class GitFactsService
{
    /**
     * Null when the directory is missing or not inside a git work tree.
     *
     * @return array{toplevel: string, branch: ?string, upstream: ?string, ahead: int, behind: int, dirty: int, untracked: int, unpushed: int}|null
     */
    public static function facts(?string $dir): ?array
    {
        if ($dir === null || $dir === '' || !is_dir($dir)) {
            return null;
        }

        $top = self::git($dir, ['rev-parse', '--show-toplevel']);

        if ($top === null || trim($top) === '') {
            return null;
        }

        $status = self::git($dir, ['status', '--porcelain=v2', '--branch', '--untracked-files=all']);

        if ($status === null) {
            return null;
        }

        $branch = null;
        $upstream = null;
        $ahead = 0;
        $behind = 0;
        $dirty = 0;
        $untracked = 0;

        foreach (explode("\n", $status) as $line) {
            if (str_starts_with($line, '# branch.head ')) {
                $head = substr($line, 14);
                $branch = $head === '(detached)' ? null : $head;
            } elseif (str_starts_with($line, '# branch.upstream ')) {
                $upstream = substr($line, 18);
            } elseif (preg_match('/^# branch\.ab \+(\d+) -(\d+)$/', $line, $m) === 1) {
                $ahead = (int)$m[1];
                $behind = (int)$m[2];
            } elseif (preg_match('/^[12u] /', $line) === 1) {
                $dirty++;
            } elseif (str_starts_with($line, '? ')) {
                $untracked++;
            }
        }

        $unpushed = $upstream !== null ? $ahead : self::unpushed_without_upstream($dir, $branch);

        return [
            'toplevel' => trim($top),
            'branch' => $branch,
            'upstream' => $upstream,
            'ahead' => $ahead,
            'behind' => $behind,
            'dirty' => $dirty,
            'untracked' => $untracked,
            'unpushed' => $unpushed,
        ];
    }

    /** Commits of the current branch that no remote-tracking ref has; a detached HEAD counts as none. */
    private static function unpushed_without_upstream(string $dir, ?string $branch): int
    {
        if ($branch === null) {
            return 0;
        }

        $log = self::git($dir, ['log', '--format=%H', 'refs/heads/' . $branch, '--not', '--remotes']);

        return $log === null ? 0 : count(array_filter(explode("\n", $log), static fn (string $l): bool => trim($l) !== ''));
    }

    /** @param list<string> $args */
    private static function git(string $dir, array $args): ?string
    {
        $result = ProcessRunner::run_process(['git', '--no-optional-locks', '-c', 'core.fsmonitor=false', '-c', 'core.untrackedCache=false', '-C', $dir, ...$args]);

        return $result['exit'] === 0 ? $result['stdout'] : null;
    }
}
