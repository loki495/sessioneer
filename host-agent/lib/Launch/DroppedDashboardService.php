<?php

declare(strict_types=1);

namespace HostAgent\Launch;

use HostAgent\Services\Config;
use HostAgent\Services\GitFactsService;
use HostAgent\Stores\JsonCacheStore;
use Throwable;

/**
 * The dashboard's "Dropped work" data: DroppedService::list() reduced to what the page may show, kept in a short cache and
 * refreshed by a detached worker, because the Dibs command takes seconds and a page load must not wait for it.
 * Fails closed: a cold cache, an error or a failed refresh is {ok: false, items: []}, never a stale or partial list.
 * The conversation id and the resume command never enter the cache; the page can only name a task id.
 */
final class DroppedDashboardService
{
    private const KEY = 'dropped_work';
    private const DEFAULT_TTL_SECONDS = 60;
    private const MARKER = 'dropped-refresh';

    /** @return array{ok: bool, items: list<array<string, mixed>>, fetched_at?: int}|null null when the feature is off */
    public static function snapshot(bool $spawnRefresh = true): ?array
    {
        if (!self::enabled()) {
            return null;
        }

        $ttl = max(1, (int)Config::sessioneer_config('DROPPED_DASHBOARD_CACHE_SECONDS', (string)self::DEFAULT_TTL_SECONDS));
        $cached = JsonCacheStore::read(self::KEY, $ttl);

        if (!is_array($cached)) {
            if ($spawnRefresh) {
                self::start_refresh();
            }

            return ['ok' => false, 'items' => []];
        }

        if (($cached['ok'] ?? false) !== true || !is_array($cached['items'] ?? null)) {
            return ['ok' => false, 'items' => []];
        }

        return ['ok' => true, 'items' => $cached['items'], 'fetched_at' => (int)($cached['fetched_at'] ?? 0)];
    }

    /** Runs the slow command and caches the compact result (or a failure); never throws. */
    public static function refresh(): void
    {
        try {
            $reply = DroppedService::list([]);
            $entry = ($reply['ok'] ?? false) === true && is_array($reply['items'] ?? null)
                ? ['ok' => true, 'items' => self::compact($reply['items']), 'fetched_at' => time()]
                : ['ok' => false, 'items' => []];
        } catch (Throwable $e) {
            error_log('DroppedDashboardService refresh failed: ' . $e::class . ': ' . $e->getMessage());
            $entry = ['ok' => false, 'items' => []];
        }

        try {
            JsonCacheStore::write(self::KEY, $entry);
        } catch (Throwable $e) {
            error_log('DroppedDashboardService cache not written: ' . $e::class . ': ' . $e->getMessage());
        }
    }

    public static function forget(): void
    {
        @unlink(JsonCacheStore::path(self::KEY));
    }

    /** Called in the detached worker; releases the marker even on failure. */
    public static function refresh_and_release(): void
    {
        try {
            self::refresh();
        } finally {
            @rmdir(Config::cache_dir() . '/' . self::MARKER);
        }
    }

    private static function enabled(): bool
    {
        return trim(Config::sessioneer_config('SESSIONEER_DROPPED_CMD', '')) !== '';
    }

    /**
     * @param array<int, mixed> $items DroppedService::list() items
     * @return list<array<string, mixed>>
     */
    private static function compact(array $items): array
    {
        $out = [];

        foreach ($items as $item) {
            if (!is_array($item) || !is_int($item['task_id'] ?? null)) {
                continue;
            }

            $workdir = is_string($item['workdir'] ?? null) ? $item['workdir'] : null;
            $facts = GitFactsService::facts($workdir);
            $out[] = [
                'task_id' => $item['task_id'],
                'title' => (string)($item['title'] ?? ''),
                'how' => (string)($item['how'] ?? ''),
                'agent' => (string)($item['agent'] ?? ''),
                'last_seen_at' => $item['last_seen_at'] ?? null,
                'workdir' => $workdir,
                'git' => $facts === null ? null : ['branch' => $facts['branch'], 'dirty' => $facts['dirty'], 'unpushed' => $facts['unpushed']],
                'can_resume' => $workdir !== null,
            ];
        }

        return $out;
    }

    private static function start_refresh(): void
    {
        if (!function_exists('pcntl_fork') || !function_exists('pcntl_exec')) {
            return;
        }

        $dir = Config::cache_dir();
        is_dir($dir) || @mkdir($dir, 0700, true);
        $marker = $dir . '/' . self::MARKER;
        clearstatcache(true, $marker);
        $mtime = @filemtime($marker);

        // A worker killed before it released the marker must not block refreshes for good.
        if ($mtime !== false && time() - $mtime > 60) {
            @rmdir($marker);
        }

        if (!@mkdir($marker, 0700)) {
            return;
        }

        $pid = pcntl_fork();

        if ($pid === -1) {
            @rmdir($marker);

            return;
        }

        if ($pid > 0) {
            return;
        }

        // The socket response must not wait for the detached worker's descriptors.
        foreach (get_resources() as $resource) {
            if (get_resource_type($resource) === 'stream') {
                @fclose($resource);
            }
        }

        $stdin = @fopen('/dev/null', 'r');
        $stdout = @fopen('/dev/null', 'w');
        $stderr = @fopen('/dev/null', 'w');
        pcntl_exec(PHP_BINARY, [dirname(__DIR__, 2) . '/dropped_refresh.php']);
        @rmdir($marker);
        exit(1);
    }
}
