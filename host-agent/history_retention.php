#!/usr/bin/env php
<?php
declare(strict_types=1);
require __DIR__ . '/lib/Push.php';
require __DIR__ . '/lib/Sessions.php';

use HostAgent\History\HistoryRetentionJob;
use HostAgent\Services\Config;

if (array_diff(array_slice($argv, 1), ['--dry-run']) !== []) {
    fwrite(STDERR, "Usage: history_retention.php [--dry-run]\n");
    exit(1);
}
try {
    $summary = HistoryRetentionJob::run(in_array('--dry-run', $argv, true));
    error_log('sessioneer-history-retention: ' . json_encode($summary, JSON_THROW_ON_ERROR));
} catch (\Throwable $e) {
    error_log('sessioneer-history-retention: pass crashed - ' . $e->getMessage());
    exit(Config::debug() ? 1 : 0);
}
