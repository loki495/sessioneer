#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Entry point of the sessioneer-history-snapshot timer: copies every Claude transcript that is
 * within the margin of its account's cleanupPeriodDays (TranscriptSnapshotSweep::run()). Writes
 * nothing to stdout; one stderr summary line when it made a snapshot or something failed. A crash
 * is logged and exits 0, or 1 with SESSIONEER_DEBUG so it shows in the unit's status.
 */

require __DIR__ . '/lib/Push.php';
require __DIR__ . '/lib/Sessions.php';

use HostAgent\History\TranscriptSnapshotSweep;
use HostAgent\Services\Config;

try {
    $summary = TranscriptSnapshotSweep::run();
} catch (\Throwable $e) {
    error_log(TranscriptSnapshotSweep::LOG_PREFIX . 'pass crashed - ' . $e->getMessage());
    exit(Config::debug() ? 1 : 0);
}

if ($summary['created'] > 0 || $summary['errors'] !== []) {
    error_log(sprintf(
        TranscriptSnapshotSweep::LOG_PREFIX . '%d profiles, %d scanned, %d at risk, %d new snapshots, %d errors',
        $summary['profiles'],
        $summary['scanned'],
        $summary['at_risk'],
        $summary['created'],
        count($summary['errors']),
    ));
}
