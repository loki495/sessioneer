#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Entry point of the sessioneer-history-import timer: imports new transcript data of every
 * ledger conversation into history.sqlite (HistoryImportJob::run()). Writes nothing to stdout;
 * one stderr summary line when the pass changed something or failed somewhere. A crash is
 * logged and exits 0, or 1 with SESSIONEER_DEBUG so it shows in the unit's status.
 */

require __DIR__ . '/lib/Push.php';
require __DIR__ . '/lib/Sessions.php';

use HostAgent\History\HistoryImportJob;
use HostAgent\Services\Config;

try {
    $summary = HistoryImportJob::run();
} catch (\Throwable $e) {
    error_log('sessioneer-history-import: pass crashed - ' . $e->getMessage());
    exit(Config::debug() ? 1 : 0);
}

if ($summary['locked']) {
    error_log('sessioneer-history-import: another import is running');
    exit(0);
}

if ($summary['imported'] > 0 || $summary['more'] > 0 || $summary['errors'] !== []) {
    error_log(sprintf(
        'sessioneer-history-import: %d conversations, %d new entries, %d with more, %d missing, %d errors',
        $summary['conversations'],
        $summary['imported'],
        $summary['more'],
        $summary['missing'],
        count($summary['errors']),
    ));
}
