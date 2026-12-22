#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Registered as Claude Code's PreCompact hook: a lifecycle marker only. It asks
 * systemd to import this conversation into history and snapshot its
 * transcript (HostAgent\History\LifecycleMarker) and returns at once.
 * Writes nothing to stdout and always exits 0, so it can never block or
 * fail the session.
 */

require __DIR__ . '/../../vendor/autoload.php';

use HostAgent\History\LifecycleMarker;

LifecycleMarker::trigger(json_decode((string)stream_get_contents(STDIN), true));

exit(0);
