<?php

declare(strict_types=1);

/**
 * Shared by test_ui_dropped.php and test_ui_dropped_browser.php (the dashboard's "Dropped work" group).
 * Builds on tests/lib/inbox.php: the same web server and state file, but with tests/fixtures/dropped_agent.php as the
 * fake host agent, which also answers `dropped_resume`.
 */

require_once __DIR__ . '/inbox.php';
require_once __DIR__ . '/harness.php';
require_once __DIR__ . '/free_port.php';

/**
 * One compact dropped-work item, the shape the host's `list` reply carries (Contract A).
 *
 * @param array<string, mixed> $over
 * @return array<string, mixed>
 */
function dropped_item(int $id, array $over = []): array
{
    return $over + [
        'task_id' => $id, 'title' => "Dropped task {$id}", 'how' => 'lapsed', 'agent' => 'claude',
        'last_seen_at' => '2026-12-01T10:00:00Z', 'workdir' => "/home/user/www/proj-{$id}",
        'git' => ['branch' => "feat/work-{$id}", 'dirty' => 2, 'unpushed' => 1], 'can_resume' => true,
    ];
}

/**
 * The `dropped_work` list key as the host sends it for a good cache.
 *
 * @param list<array<string, mixed>> $items
 * @return array<string, mixed>
 */
function dropped_work(array $items): array
{
    return ['ok' => true, 'items' => $items, 'fetched_at' => time()];
}

/**
 * The web server and the fake host agent, like inbox_start_stack() but with dropped_agent.php. `state()` writes the
 * state file (and resets the per-state counters), `log()` reads every request the agents logged.
 *
 * @param array<string, mixed> $state see tests/fixtures/dropped_agent.php and inbox_agent.php
 * @return array<string, mixed> the inbox_start_stack() handles
 */
function dropped_start_stack(string $scratch, array $state = [], bool $withAgent = true): array
{
    @mkdir($scratch, 0700, true);
    $statePath = $scratch . '/state.json';
    $logPath = $scratch . '/agent.log';
    $write = static function (array $new) use ($statePath, $logPath): void {
        $temporary = $statePath . '.tmp';
        file_put_contents($temporary, json_encode($new + ['log' => $logPath]));
        rename($temporary, $statePath);

        foreach (['.counters', '.away', '.dismissed', '.dropped_n'] as $suffix) {
            @unlink($statePath . $suffix);
        }
    };
    $write($state);
    putenv('INBOX_AGENT_STATE=' . $statePath);
    $socket = $scratch . '/agent.sock';
    $harness = $withAgent ? start_harness(['php', dirname(__DIR__) . '/fixtures/dropped_agent.php'], $socket) : null;
    $port = test_free_port();
    $server = proc_open(
        ['php', '-d', 'session.save_path=' . $scratch, '-S', "127.0.0.1:{$port}", '-t', dirname(__DIR__, 2) . '/public', dirname(__DIR__, 2) . '/public/index.php'],
        [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', $scratch . '/server.log', 'w']],
        $pipes,
        null,
        array_merge(getenv(), ['SESSIONEER_AGENT_SOCKET' => $socket])
    );

    if (!is_resource($server)) {
        fwrite(STDERR, "dropped stack: cannot start php -S\n");
        exit(1);
    }

    fclose($pipes[0]);
    $deadline = microtime(true) + 3.0;

    do {
        $c = @fsockopen('127.0.0.1', $port, $errno, $error, 0.2);

        if (is_resource($c)) {
            fclose($c);
            break;
        }

        usleep(50000);
    } while (microtime(true) < $deadline);

    return [
        'base' => "http://127.0.0.1:{$port}", 'port' => $port, 'socket' => $socket, 'scratch' => $scratch, 'log_path' => $logPath,
        'state' => static function (array $new) use ($write): void {
            $write($new);
        },
        'clear_log' => static function () use ($logPath): void {
            @unlink($logPath);
        },
        'stop' => static function () use ($server, $harness, $socket, $scratch): void {
            if (is_resource($server)) {
                proc_terminate($server);
                proc_close($server);
            }

            if ($harness !== null) {
                stop_harness($harness, $socket);
            }

            exec('rm -rf ' . escapeshellarg($scratch));
        },
    ];
}
