<?php

declare(strict_types=1);

namespace HostAgent\Stores;

use HostAgent\Services\Config;

/**
 * A small file cache under CACHE_DIR for scans that are expensive but change
 * slowly: the archived list and the listing scans behind it. Each caller picks
 * its own TTL; a missing, expired or unreadable file is always a cache miss,
 * never an error.
 *
 * Deliberately not the dashboard's own ~1 second session-list cache: these
 * entries are user-triggered views where a tens-of-seconds-old answer is
 * indistinguishable from a fresh one, while paying for it on every tap is not.
 */
final class JsonCacheStore
{
    public static function path(string $key): string
    {
        $safe = preg_replace('/[^a-z0-9_.-]+/i', '-', $key) ?? 'cache';

        return Config::cache_dir() . '/cache-' . $safe . '.json';
    }

    /**
     * @return mixed null on a cold, expired or unreadable entry
     */
    public static function read(string $key, int $ttlSeconds): mixed
    {
        $raw = @file_get_contents(self::path($key));

        if ($raw === false) {
            return null;
        }

        $decoded = json_decode($raw, true);

        if (!is_array($decoded) || !isset($decoded['fetched_at'], $decoded['value'])) {
            return null;
        }

        if (microtime(true) - (float)$decoded['fetched_at'] >= $ttlSeconds) {
            return null;
        }

        return $decoded['value'];
    }

    public static function write(string $key, mixed $value): void
    {
        $dir = Config::cache_dir();
        is_dir($dir) || @mkdir($dir, 0700, true);
        $path = self::path($key);
        $payload = json_encode(['fetched_at' => microtime(true), 'value' => $value]);

        if (!is_string($payload)) {
            return;
        }

        // Write then rename, so a concurrent reader never sees half a file.
        $temp = @tempnam($dir, 'cache-tmp-');

        if (!is_string($temp)) {
            return;
        }

        if (@file_put_contents($temp, $payload) === false || !@rename($temp, $path)) {
            @unlink($temp);

            return;
        }

        self::prune($dir);
    }

    /**
     * The archived-list key changes whenever a session starts or stops, and
     * each entry holds the whole list, so old families of entries are dropped
     * after an hour: bounded RAM in a tmpfs cache directory, and a miss after
     * that hour costs one scan.
     */
    private static function prune(string $dir): void
    {
        $cutoff = time() - 3600;

        foreach (glob($dir . '/cache-*.json') ?: [] as $old) {
            $mtime = @filemtime($old);

            if ($mtime !== false && $mtime < $cutoff) {
                @unlink($old);
            }
        }
    }
}
