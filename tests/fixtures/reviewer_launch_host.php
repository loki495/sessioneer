<?php

declare(strict_types=1);

// Fake one-request host for the isolated reviewer launch HTTP test. It never
// spawns a process: create/send responses are supplied by the test.
$request = json_decode((string)stream_get_contents(STDIN), true);
$action = is_array($request) ? ($request['action'] ?? '') : '';
if ($action === 'create' || $action === 'send_message') {
    file_put_contents($argv[2], json_encode($request) . "\n", FILE_APPEND | LOCK_EX);
    $responses = json_decode((string)file_get_contents($argv[1]), true);
    if (($responses['hold_action'] ?? '') === $action) {
        $dir = dirname($argv[1]);
        $marker = $action === 'create' ? 'create' : 'send';
        touch($dir . '/' . $marker . '-entered');
        $deadline = microtime(true) + 8;
        while (!is_file($dir . '/release-' . $marker) && microtime(true) < $deadline) { usleep(20000); }
    }
    echo (string)($responses[$action] ?? '');
    exit;
}

echo '{"ok":true,"sessions":[],"bare":[]}';
