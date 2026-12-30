<?php

declare(strict_types=1);

/**
 * Shared by test_webhook_service.php and test_push_trigger_webhook.php: starts tests/fixtures/webhook_receiver.php
 * on a free 127.0.0.1 port (never anything but loopback), and reads its request log / sets its next response.
 */

require_once __DIR__ . '/assert.php';
require_once __DIR__ . '/free_port.php';

/** @return array{port:int, log:string, control:string} */
function wh_start_receiver(string $root): array
{
    $port = test_free_port();
    $log = $root . '/receiver.log';
    $control = $root . '/receiver-control.json';
    $process = proc_open(
        ['php', '-S', "127.0.0.1:{$port}", dirname(__DIR__) . '/fixtures/webhook_receiver.php'],
        [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
        null,
        ['WEBHOOK_RECEIVER_LOG' => $log, 'WEBHOOK_RECEIVER_CONTROL' => $control, 'PATH' => getenv('PATH') ?: '/usr/bin:/bin']
    );
    register_shutdown_function(static function () use ($process): void {
        proc_terminate($process);
        proc_close($process);
    });

    for ($i = 0; $i < 50; $i++) {
        usleep(100000);
        $probe = @fsockopen('127.0.0.1', $port);

        if ($probe !== false) {
            fclose($probe);
            file_put_contents($log, '');
            $GLOBALS['__wh_receiver'] = ['port' => $port, 'log' => $log, 'control' => $control];

            return $GLOBALS['__wh_receiver'];
        }
    }

    throw new RuntimeException('webhook receiver did not start');
}

/** @param array<string, mixed> $settings status, sleep, location (see the fixture); [] means 200 */
function wh_respond(array $settings): void
{
    file_put_contents($GLOBALS['__wh_receiver']['control'], json_encode($settings));
}

/** @return list<array{path:string, method:string, headers:array<string,string>, body:string}> */
function wh_requests(): array
{
    $lines = array_filter(explode("\n", (string)@file_get_contents($GLOBALS['__wh_receiver']['log'])));

    return array_values(array_map(static fn (string $l): array => json_decode($l, true), $lines));
}

function wh_clear_requests(): void
{
    file_put_contents($GLOBALS['__wh_receiver']['log'], '');
}
