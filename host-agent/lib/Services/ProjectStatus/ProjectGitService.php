<?php

declare(strict_types=1);

namespace HostAgent\Services\ProjectStatus;

use HostAgent\Services\GitFactsService;
use HostAgent\Services\ProcessRunner;

/**
 * Read-only git facts for a project's repositories, for the project card. Every call is array argv
 * with --no-optional-locks and a time limit, so asking never rewrites an index or takes a lock a
 * running agent needs. A failure degrades that one repository (ok false and a message) and never throws.
 */
class ProjectGitService
{
    private const TIMEOUT_SECONDS = 10;
    private const MAX_OUTPUT_BYTES = 1048576;
    private const FALLBACK_DEFAULTS = ['main', 'master'];
    private const FIELD = "\x1f";

    /**
     * @return array<string, mixed>
     */
    public static function repo(string $path, int $commits = 5): array
    {
        try {
            return self::build($path, max(0, $commits));
        } catch (\Throwable $e) {
            return self::fail($path, 'Git status failed: ' . $e->getMessage());
        }
    }

    /**
     * One repo() result per distinct repository, in order of first appearance; a failing path keeps its own entry.
     *
     * @param list<string> $paths
     * @return list<array<string, mixed>>
     */
    public static function repos(array $paths, int $commits = 5): array
    {
        $seen = [];
        $out = [];

        foreach ($paths as $path) {
            $repo = self::repo($path, $commits);

            if ($repo['ok'] === true) {
                $common = (string)$repo['common_dir'];

                if (isset($seen[$common])) {
                    continue;
                }

                $seen[$common] = true;
            }

            $out[] = $repo;
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private static function build(string $path, int $commits): array
    {
        if ($path === '' || !is_dir($path)) {
            return self::fail($path, 'Not a directory');
        }

        $top = self::git($path, ['rev-parse', '--show-toplevel']);
        $common = self::git($path, ['rev-parse', '--path-format=absolute', '--git-common-dir']);
        $facts = GitFactsService::facts($path);

        if ($top === null || $common === null || $facts === null) {
            return self::fail($path, 'Not inside a git work tree');
        }

        $toplevel = realpath(trim($top));
        $commonDir = realpath(trim($common));

        if ($toplevel === false || $commonDir === false) {
            return self::fail($path, 'Could not resolve the repository location');
        }

        $default = self::default_branch($path);

        return [
            'ok' => true,
            'path' => $path,
            'toplevel' => $toplevel,
            'common_dir' => $commonDir,
            'branch' => $facts['branch'],
            'upstream' => $facts['upstream'],
            'default_branch' => $default,
            'dirty' => $facts['dirty'],
            'untracked' => $facts['untracked'],
            'unpushed' => $facts['unpushed'],
            'commits' => self::commits($path, $commits),
            'unmerged' => self::unmerged($path, $default),
            'worktrees' => self::worktrees($path),
            'message' => null,
        ];
    }

    /** The local branch origin/HEAD points at, else main or master when one exists. */
    private static function default_branch(string $dir): ?string
    {
        $head = self::git($dir, ['symbolic-ref', '--short', 'refs/remotes/origin/HEAD']);
        $candidates = $head !== null && str_starts_with(trim($head), 'origin/') ? [substr(trim($head), 7)] : [];

        foreach ([...$candidates, ...self::FALLBACK_DEFAULTS] as $name) {
            if (self::git($dir, ['show-ref', '--verify', '--quiet', 'refs/heads/' . $name]) !== null) {
                return $name;
            }
        }

        return null;
    }

    /** @return list<array{sha: string, subject: string, date: string}> */
    private static function commits(string $dir, int $limit): array
    {
        if ($limit === 0) {
            return [];
        }

        $log = self::git($dir, ['log', '-n', (string)$limit, '--format=%h%x1f%cI%x1f%s']);
        $commits = [];

        foreach (explode("\n", $log ?? '') as $line) {
            $parts = explode(self::FIELD, $line, 3);

            if (count($parts) === 3) {
                $commits[] = ['sha' => $parts[0], 'subject' => $parts[2], 'date' => $parts[1]];
            }
        }

        return $commits;
    }

    /** @return list<array{branch: string, sha: string, date: string, age_days: int}> */
    private static function unmerged(string $dir, ?string $default): array
    {
        if ($default === null) {
            return [];
        }

        $refs = self::git($dir, ['for-each-ref', '--no-merged=refs/heads/' . $default, '--sort=refname', '--format=%(refname:short)%1f%(objectname:short)%1f%(committerdate:iso-strict)%1f%(committerdate:unix)', 'refs/heads']);
        $out = [];

        foreach (explode("\n", $refs ?? '') as $line) {
            $parts = explode(self::FIELD, $line);

            if (count($parts) === 4 && $parts[0] !== $default) {
                $out[] = ['branch' => $parts[0], 'sha' => $parts[1], 'date' => $parts[2], 'age_days' => max(0, intdiv(time() - (int)$parts[3], 86400))];
            }
        }

        return $out;
    }

    /** @return list<array{path: string, branch: ?string, dirty: int, untracked: int, main: bool}> */
    private static function worktrees(string $dir): array
    {
        $list = self::git($dir, ['worktree', 'list', '--porcelain']);
        $entries = [];

        foreach (preg_split('/\n\n/', trim($list ?? '')) ?: [] as $block) {
            $path = null;
            $branch = null;

            foreach (explode("\n", $block) as $line) {
                if (str_starts_with($line, 'worktree ')) {
                    $path = substr($line, 9);
                } elseif (str_starts_with($line, 'branch refs/heads/')) {
                    $branch = substr($line, 18);
                }
            }

            $real = $path === null ? false : realpath($path);

            if ($real !== false) {
                $facts = GitFactsService::facts($real);
                $entries[] = ['path' => $real, 'branch' => $branch, 'dirty' => $facts['dirty'] ?? 0, 'untracked' => $facts['untracked'] ?? 0, 'main' => $entries === []];
            }
        }

        $main = array_slice($entries, 0, 1);
        $linked = array_slice($entries, 1);
        usort($linked, static fn (array $a, array $b): int => strcmp($a['path'], $b['path']));

        return [...$main, ...$linked];
    }

    /** @param list<string> $args */
    private static function git(string $dir, array $args): ?string
    {
        $result = ProcessRunner::run_process(['timeout', '-k', '2', (string)self::TIMEOUT_SECONDS, 'git', '--no-optional-locks', '-c', 'core.fsmonitor=false', '-c', 'core.untrackedCache=false', '-C', $dir, ...$args]);

        return $result['exit'] === 0 ? substr($result['stdout'], 0, self::MAX_OUTPUT_BYTES) : null;
    }

    /** @return array{ok: false, path: string, message: string} */
    private static function fail(string $path, string $message): array
    {
        return ['ok' => false, 'path' => $path, 'message' => $message];
    }
}
