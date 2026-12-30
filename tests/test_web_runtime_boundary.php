<?php

declare(strict_types=1);

/**
 * The web container mounts public/, src/ and vendor/ only, so a HostAgent class named there is missing at run time
 * even though the test suite, on the host, can load it. A reference is allowed only behind class_exists().
 */

require_once __DIR__ . '/lib/assert.php';

$root = dirname(__DIR__);
$offenders = [];

foreach (['src', 'public'] as $dir) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$root}/{$dir}", FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        foreach (file($file->getPathname()) as $number => $line) {
            $code = (string)preg_replace('#^\s*(/\*|\*|//).*$#', '', $line);

            if (preg_match('/\bHostAgent\\\\\w/', $code) === 1 && !str_contains($code, 'class_exists(')) {
                $offenders[] = substr($file->getPathname(), strlen($root) + 1) . ':' . ($number + 1);
            }
        }
    }
}

assert_equal([], $offenders, 'web code names no host-agent class without a class_exists() guard');

test_exit();
