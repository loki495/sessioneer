<?php

declare(strict_types=1);

// Per-connection fake host: record a wake request and return exactly the bytes
// selected by the isolated test. Other actions get a handled empty result.
$request = json_decode((string)stream_get_contents(STDIN), true);
if (($request['action'] ?? null) === 'bulk_wake_schedule') {
    file_put_contents($argv[2], json_encode($request) . "\n", FILE_APPEND | LOCK_EX);
    echo (string)file_get_contents($argv[1]);
} else {
    echo '{"ok":false,"message":"fake host is unavailable"}';
}
