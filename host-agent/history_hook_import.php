#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Entry point of sessioneer-history-hook@<conversation id>.service, started by the Stop,
 * SessionEnd and PreCompact hooks: imports that Claude conversation into history.sqlite and
 * snapshots its transcript (LifecycleMarker::run()). Writes nothing to stdout. A crash is
 * logged and exits 0, or 1 with SESSIONEER_DEBUG so it shows in the unit's status.
 */

require __DIR__ . '/lib/Push.php';
require __DIR__ . '/lib/Sessions.php';

use HostAgent\History\LifecycleMarker;
use HostAgent\Services\Config;

$conversationId = $argv[1] ?? '';

try {
    LifecycleMarker::unit_for($conversationId);
} catch (\InvalidArgumentException) {
    error_log(LifecycleMarker::LOG_PREFIX . 'expected one conversation id argument');
    exit(0);
}

try {
    LifecycleMarker::run($conversationId);
} catch (\Throwable $e) {
    error_log(LifecycleMarker::LOG_PREFIX . 'run crashed - ' . $e->getMessage());
    exit(Config::debug() ? 1 : 0);
}
