<?php

declare(strict_types=1);

namespace HostAgent\History;

use HostAgent\Services\Config;

/**
 * Byte-for-byte copies of transcripts, kept where the agent's own cleanup
 * (Claude's cleanupPeriodDays) cannot reach them:
 * <snapshot dir>/<agent>/<conversation id>/<sha256>.jsonl, owner-only.
 * A copy whose bytes are an exact prefix of a newer copy holds nothing the
 * newer one lacks and is removed; a rewritten transcript keeps both.
 */
final class TranscriptSnapshots
{
    private const AGENT_PATTERN = '/^[a-z][a-z0-9_-]{0,31}$/D';

    private const CONVERSATION_PATTERN = '/^[A-Za-z0-9_-]{1,128}$/D';

    private const SNAPSHOT_NAME = '/^([0-9a-f]{64})\.jsonl$/D';

    private const CHUNK = 1048576;

    /**
     * @return array{path: string, sha256: string, created: bool, superseded: int}
     */
    public static function snapshot(string $agent, string $conversationId, string $path): array
    {
        $dir = self::conversation_dir($agent, $conversationId);

        // The source is opened before anything is created, so a missing one leaves no trace.
        $source = is_file($path) && is_readable($path) ? @fopen($path, 'rb') : false;
        if ($source === false) {
            throw new \RuntimeException('Transcript not readable: ' . $path);
        }

        $hash = hash_init('sha256');
        try {
            self::ensure_dir($dir);
            $temp = $dir . '/.tmp-' . bin2hex(random_bytes(8));
            $target = @fopen($temp, 'xb');
            if ($target === false) {
                throw new \RuntimeException('Cannot write a snapshot in ' . $dir);
            }
            try {
                // Hashing the bytes as they are copied names the snapshot after what it holds,
                // even when the transcript grows while it is read.
                while (!feof($source)) {
                    $chunk = fread($source, self::CHUNK);
                    if ($chunk === false) {
                        throw new \RuntimeException('Read failed: ' . $path);
                    }
                    if ($chunk === '') {
                        continue;
                    }
                    hash_update($hash, $chunk);
                    if (fwrite($target, $chunk) !== strlen($chunk)) {
                        throw new \RuntimeException('Write failed in ' . $dir);
                    }
                }
                if (!fflush($target)) {
                    throw new \RuntimeException('Write failed in ' . $dir);
                }
            } catch (\Throwable $e) {
                fclose($target);
                @unlink($temp);
                throw $e;
            }
            fclose($target);
        } finally {
            fclose($source);
        }

        $sha256 = hash_final($hash);
        $final = $dir . '/' . $sha256 . '.jsonl';
        if (is_file($final)) {
            @unlink($temp);

            return ['path' => $final, 'sha256' => $sha256, 'created' => false, 'superseded' => 0];
        }

        if (!chmod($temp, 0600) || !rename($temp, $final)) {
            @unlink($temp);
            throw new \RuntimeException('Cannot store snapshot ' . $final);
        }

        return ['path' => $final, 'sha256' => $sha256, 'created' => true, 'superseded' => self::remove_prefixes_of($dir, $final)];
    }

    /**
     * @return list<array{path: string, sha256: string, size: int, mtime: int}> newest first
     */
    public static function list(string $agent, string $conversationId): array
    {
        $dir = self::conversation_dir($agent, $conversationId);
        $entries = [];
        foreach (self::snapshot_files($dir) as $sha256 => $path) {
            clearstatcache(true, $path);
            $size = @filesize($path);
            $mtime = @filemtime($path);
            if ($size === false || $mtime === false) {
                continue;
            }
            $entries[] = ['path' => $path, 'sha256' => $sha256, 'size' => $size, 'mtime' => $mtime];
        }
        usort($entries, static fn (array $a, array $b): int => [$b['mtime'], $a['sha256']] <=> [$a['mtime'], $b['sha256']]);

        return $entries;
    }

    public static function remove_all(string $agent, string $id): int
    {
        self::validate_removal($agent, $id);
        $dir = self::conversation_dir($agent, $id);
        if (!is_dir($dir)) return 0;
        $names = scandir($dir);
        if ($names === false) throw new \RuntimeException('Cannot read snapshot directory ' . $dir);
        $removed = 0;
        foreach ($names as $name) {
            $snapshot = preg_match(self::SNAPSHOT_NAME, $name) === 1;
            if (!$snapshot && !str_starts_with($name, '.tmp-')) continue;
            $path = $dir . '/' . $name;
            if (!is_file($path) && !is_link($path)) continue;
            if (!unlink($path)) throw new \RuntimeException('Cannot remove snapshot ' . $path);
            if ($snapshot) $removed++;
        }
        $left = scandir($dir);
        if ($left === false) throw new \RuntimeException('Cannot read snapshot directory ' . $dir);
        if (count($left) === 2 && !rmdir($dir)) throw new \RuntimeException('Cannot remove snapshot directory ' . $dir);
        return $removed;
    }

    public static function validate_removal(string $agent, string $id): void
    {
        $dir = self::conversation_dir($agent, $id);
        $root = Config::history_snapshot_dir();
        foreach ([$root, dirname($dir), $dir] as $level) {
            if (is_link($level)) throw new \RuntimeException('Refusing symlink snapshot directory ' . $level);
        }
    }

    private static function conversation_dir(string $agent, string $conversationId): string
    {
        if (preg_match(self::AGENT_PATTERN, $agent) !== 1) {
            throw new \InvalidArgumentException('Invalid agent name for a snapshot');
        }
        if (preg_match(self::CONVERSATION_PATTERN, $conversationId) !== 1) {
            throw new \InvalidArgumentException('Invalid conversation id for a snapshot');
        }

        return Config::history_snapshot_dir() . '/' . $agent . '/' . $conversationId;
    }

    /** Creates the snapshot dir, the agent dir and the conversation dir owner-only, whatever the umask. */
    private static function ensure_dir(string $dir): void
    {
        $root = Config::history_snapshot_dir();
        $agentDir = dirname($dir);
        foreach ([$root, $agentDir, $dir] as $level) {
            if (is_dir($level)) {
                continue;
            }
            if (!@mkdir($level, 0700, true) && !is_dir($level)) {
                throw new \RuntimeException('Cannot create snapshot directory ' . $level);
            }
            @chmod($level, 0700);
        }
    }

    /** @return array<string, string> sha256 => path */
    private static function snapshot_files(string $dir): array
    {
        $files = [];
        foreach (@scandir($dir) ?: [] as $name) {
            if (preg_match(self::SNAPSHOT_NAME, $name, $m) === 1 && is_file($dir . '/' . $name)) {
                $files[$m[1]] = $dir . '/' . $name;
            }
        }

        return $files;
    }

    private static function remove_prefixes_of(string $dir, string $newest): int
    {
        $removed = 0;
        foreach (self::snapshot_files($dir) as $path) {
            if ($path !== $newest && self::is_prefix_of($path, $newest) && @unlink($path)) {
                $removed++;
            }
        }

        return $removed;
    }

    /** True only when every byte of $prefix was compared equal; any read problem answers false. */
    private static function is_prefix_of(string $prefix, string $whole): bool
    {
        clearstatcache();
        $prefixSize = @filesize($prefix);
        $wholeSize = @filesize($whole);
        if ($prefixSize === false || $wholeSize === false || $prefixSize >= $wholeSize) {
            return false;
        }

        $a = @fopen($prefix, 'rb');
        $b = @fopen($whole, 'rb');
        try {
            if ($a === false || $b === false) {
                return false;
            }
            $compared = 0;
            while ($compared < $prefixSize) {
                $want = min(self::CHUNK, $prefixSize - $compared);
                $x = self::read_exactly($a, $want);
                $y = self::read_exactly($b, $want);
                if ($x === null || $y === null || $x !== $y) {
                    return false;
                }
                $compared += $want;
            }

            return true;
        } finally {
            if ($a !== false) fclose($a);
            if ($b !== false) fclose($b);
        }
    }

    /** @param resource $handle */
    private static function read_exactly($handle, int $length): ?string
    {
        $data = '';
        while (strlen($data) < $length) {
            $chunk = fread($handle, $length - strlen($data));
            if ($chunk === false || $chunk === '') {
                return null;
            }
            $data .= $chunk;
        }

        return $data;
    }
}
