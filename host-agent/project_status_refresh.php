#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Recomputes the project status page and replaces the cached copy (ProjectStatusService::refresh()).
 *
 * Spawned detached by ProjectStatusService::spawn_refresh() when a request was served a stale page, so
 * the request never waits on the Dibs commands. Holds an exclusive lock for the whole run and exits at
 * once when another refresh holds it. A failed refresh keeps the cached page and is logged to stderr.
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use HostAgent\Services\ProjectStatus\ProjectStatusService;

$lock = ProjectStatusService::lock();

if ($lock === null) {
    exit(0);
}

try {
    $page = (new ProjectStatusService())->refresh();

    (new \HostAgent\Attention\AttentionService(['projects' => static fn (): array => $page]))->refresh();

    if ($page['ok'] !== true) {
        error_log('project_status_refresh: ' . (string)($page['message'] ?? 'refresh failed'));
    }
} catch (\Throwable $e) {
    error_log('project_status_refresh: ' . $e::class . ': ' . $e->getMessage());
}
