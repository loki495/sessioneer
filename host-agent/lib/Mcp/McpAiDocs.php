<?php

declare(strict_types=1);

namespace HostAgent\Mcp;

use HostAgent\Services\Config;
use HostAgent\Services\ProcessRunner;

/**
 * The AI workflow docs the host serves: the git-tracked regular files under MCP_AI_DOCS_ROOT. The set is
 * recomputed on every call from `git ls-files -s`, so an untracked or ignored file never appears and a symlink,
 * a gitlink or a file that leaves the root through a symlinked directory is dropped.
 */
final class McpAiDocs
{
    public const NOT_CONFIGURED = 'AI docs are not configured on the host';
    public const SIZE_LIMIT = 262144;
    public const PATH_PATTERN = '~^[A-Za-z0-9._/-]+$~D';
    private const PATH_LIMIT = 300;

    /**
     * @return list<array{path: string, bytes: int}>|null null when AI docs are not configured
     */
    public static function files(): ?array
    {
        $found = self::scan();

        return $found === null ? null : array_map(static fn (array $f): array => ['path' => $f['path'], 'bytes' => $f['bytes']], $found);
    }

    /** True for a path get_ai_doc may name: relative, only A-Z a-z 0-9 . _ - and /, no empty, `.` or `..` segment. */
    public static function valid_path(mixed $path): bool
    {
        if (!is_string($path) || strlen($path) < 1 || strlen($path) > self::PATH_LIMIT || preg_match(self::PATH_PATTERN, $path) !== 1) {
            return false;
        }

        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public static function read(string $path): array
    {
        $found = self::scan();

        if ($found === null) {
            return ['ok' => false, 'message' => self::NOT_CONFIGURED];
        }

        if (!self::valid_path($path)) {
            return ['ok' => false, 'message' => 'path is invalid'];
        }

        foreach ($found as $file) {
            if ($file['path'] !== $path) {
                continue;
            }

            $content = file_get_contents($file['real']);

            if ($content === false || strlen($content) > self::SIZE_LIMIT) {
                return ['ok' => false, 'message' => "No such AI doc: {$path}"];
            }

            if (!mb_check_encoding($content, 'UTF-8')) {
                return ['ok' => false, 'message' => "{$path} is not a text file"];
            }

            return ['ok' => true, 'path' => $path, 'bytes' => strlen($content), 'content' => $content];
        }

        return ['ok' => false, 'message' => "No such AI doc: {$path}"];
    }

    /**
     * @return list<array{path: string, bytes: int, real: string}>|null
     */
    private static function scan(): ?array
    {
        $configured = Config::sessioneer_config('MCP_AI_DOCS_ROOT', '');
        $root = $configured !== '' && $configured[0] === '/' ? realpath($configured) : false;

        if ($root === false || !is_dir($root)) {
            return null;
        }

        $inside = ProcessRunner::run_process(['git', '-C', $root, 'rev-parse', '--is-inside-work-tree']);

        if ($inside['exit'] !== 0 || trim($inside['stdout']) !== 'true') {
            return null;
        }

        $listing = ProcessRunner::run_process(['git', '-C', $root, 'ls-files', '-s', '-z', '--', '.']);

        if ($listing['exit'] !== 0) {
            return null;
        }

        $files = [];

        foreach (explode("\0", $listing['stdout']) as $entry) {
            if (preg_match('/^(100644|100755) [0-9a-f]+ 0\t(.+)$/Ds', $entry, $m) !== 1 || !self::valid_path($m[2])) {
                continue;
            }

            $real = realpath($root . '/' . $m[2]);

            if ($real === false || !str_starts_with($real, $root . '/') || !is_file($real)) {
                continue;
            }

            $bytes = filesize($real);

            if ($bytes === false || $bytes > self::SIZE_LIMIT) {
                continue;
            }

            $files[$m[2]] = ['path' => $m[2], 'bytes' => $bytes, 'real' => $real];
        }

        ksort($files, SORT_STRING);

        return array_values($files);
    }
}
