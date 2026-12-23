<?php
declare(strict_types=1);

/**
 * Shared by test_ui_attention.php and test_ui_attention_browser.php: a real php -S web server in front of the fake host agent
 * tests/fixtures/attention_ui_agent.php (state in a JSON file the test rewrites between requests, every request logged), and
 * the reply builders for the `attention` host action (plan lines and loose-end items as the Contract defines them).
 */

require_once __DIR__ . '/harness.php';
require_once __DIR__ . '/free_port.php';

/**
 * @return array{base: string, port: int, state: callable, log: callable, requests: callable, stop: callable, scratch: string}
 */
function attn_start_stack(string $scratch, array $state = []): array
{
    @mkdir($scratch, 0700, true);
    $statePath = $scratch . '/state.json';
    $logPath = $scratch . '/agent.log';
    $write = static function (array $new) use ($statePath, $logPath): void {
        file_put_contents($statePath . '.tmp', json_encode($new + ['log' => $logPath]));
        rename($statePath . '.tmp', $statePath);
        @unlink($statePath . '.continue_n');
        @unlink($logPath);
    };
    $write($state);
    putenv('ATTN_UI_STATE=' . $statePath);
    $socket = $scratch . '/agent.sock';
    $harness = start_harness(['php', dirname(__DIR__) . '/fixtures/attention_ui_agent.php'], $socket);
    $web = attn_start_server($socket, $scratch);
    $down = attn_start_server($scratch . '/no-such-agent.sock', $scratch);

    if ($web === null || $down === null) {
        fwrite(STDERR, "attention ui: could not start php -S\n");
        exit(1);
    }

    return [
        'base' => "http://127.0.0.1:{$web['port']}", 'down_base' => "http://127.0.0.1:{$down['port']}", 'port' => $web['port'], 'scratch' => $scratch,
        'state' => $write,
        'clear_log' => static function () use ($logPath): void {
            @unlink($logPath);
        },
        /** @return list<array<string, mixed>> the requests of one action (all when null), without the `from` the web layer adds */
        'requests' => static function (?string $action = null) use ($logPath): array {
            $out = [];
            foreach (array_filter(explode("\n", (string)@file_get_contents($logPath))) as $line) {
                $request = json_decode($line, true)['request'] ?? [];
                if ($action === null || ($request['action'] ?? null) === $action) {
                    unset($request['from']);
                    ksort($request);
                    $out[] = $request;
                }
            }

            return $out;
        },
        'stop' => static function () use ($web, $down, $harness, $socket, $scratch): void {
            foreach ([$web, $down] as $s) {
                proc_terminate($s['process']);
                proc_close($s['process']);
            }
            stop_harness($harness, $socket);
            exec('rm -rf ' . escapeshellarg($scratch));
        },
    ];
}

/** @return array{process: resource, port: int}|null */
function attn_start_server(string $agentSocket, string $scratch): ?array
{
    $port = test_free_port();
    $process = proc_open(
        ['php', '-d', 'session.save_path=' . $scratch, '-S', "127.0.0.1:{$port}", '-t', dirname(__DIR__, 2) . '/public', dirname(__DIR__, 2) . '/public/index.php'],
        [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', $scratch . '/server.log', 'a']],
        $pipes,
        null,
        array_merge(getenv(), ['SESSIONEER_AGENT_SOCKET' => $agentSocket])
    );

    if (!is_resource($process)) {
        return null;
    }

    fclose($pipes[0]);
    $deadline = microtime(true) + 3.0;
    while (microtime(true) < $deadline) {
        $conn = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
        if ($conn !== false) {
            fclose($conn);

            return ['process' => $process, 'port' => $port];
        }
        usleep(50000);
    }
    proc_terminate($process);
    proc_close($process);

    return null;
}

/** A plan line of the `attention` reply. stalled lines with a next step can be continued. */
function attn_line(int $id, string $state, array $over = []): array
{
    return $over + [
        'plan_id' => $id, 'title' => "Plan {$id} title", 'project' => ['key' => 'alpha', 'label' => 'Alpha'], 'state' => $state,
        'needs_action' => in_array($state, ['stalled', 'waiting_on_andres', 'ready_to_merge'], true),
        'reason' => "Reason for {$id}", 'next_step' => ['id' => $id + 1, 'title' => 'Step ' . ($id + 1) . ' title'],
        'owner' => ['kind' => 'none', 'label' => 'Nobody', 'conversation_id' => null, 'session_name' => null],
        'progress' => ['total' => 3, 'open' => 2, 'closed' => 1], 'next_line' => "claude | next for {$id}", 'handoff' => "Handoff text {$id}",
        'stall_mark' => null, 'loose_ends' => [], 'can_continue' => $state === 'stalled',
    ];
}

/** A loose-end item (the loose_ends reply's item shape). */
function attn_loose(string $detail, array $over = []): array
{
    return $over + ['case' => 'no_task', 'detail' => $detail, 'agent' => 'claude', 'conversation_id' => 'conv-1', 'session_name' => 'claude-headless-1', 'title' => 'Loose title',
        'workdir' => '/w/a', 'archived' => true, 'last_seen_at' => 1766400000, 'end_state' => null, 'status_line' => null, 'task_id' => null, 'plan_id' => null,
        'comment_id' => null, 'handoff_at' => null, 'receiver' => null];
}

/** The `attention` reply. @param list<array<string, mixed>> $plans @param list<array<string, mixed>> $loose */
function attn_reply(array $plans, array $loose = [], array $over = []): array
{
    return $over + [
        'ok' => true, 'generated_at' => '2026-12-23T12:00:00+00:00', 'count' => count(array_filter($plans, static fn (array $l): bool => $l['needs_action'] === true)),
        'plans' => $plans, 'loose_ends' => $loose, 'stale_items' => [],
        'sources' => ['projects' => 'ok', 'loose_ends' => 'ok', 'wakes' => 'ok', 'dibs' => 'ok'], 'messages' => [],
        'cache' => ['hit' => true, 'stale' => false],
    ];
}

/** The standard populated page: two lines that need action, three that do not, two loose ends. */
function attn_populated(): array
{
    return attn_reply([
        attn_line(100, 'stalled'),
        attn_line(200, 'waiting_on_andres', ['owner' => ['kind' => 'andres', 'label' => 'Andres', 'conversation_id' => null, 'session_name' => null], 'next_step' => null]),
        attn_line(300, 'active', ['owner' => ['kind' => 'session', 'label' => 'claude-headless-5', 'conversation_id' => 'conv-5', 'session_name' => 'claude-headless-5']]),
        attn_line(400, 'finished', ['progress' => ['total' => 3, 'open' => 0, 'closed' => 3], 'next_step' => null]),
        attn_line(500, 'unknown', ['progress' => null, 'next_step' => null]),
    ], [
        attn_loose('Archived loose one', ['conversation_id' => 'conv-arch', 'archived' => true]),
        attn_loose('Live loose two', ['conversation_id' => 'conv-live', 'archived' => false]),
    ]);
}

function attn_text(string $html): string
{
    return trim((string)preg_replace('/\s+/', ' ', html_entity_decode(strip_tags((string)preg_replace('#<(script|style)\b.*?</\1>#s', '', $html)))));
}

function attn_dom(string $html): DOMXPath
{
    $doc = new DOMDocument();
    @$doc->loadHTML('<?xml encoding="utf-8" ?>' . $html);

    return new DOMXPath($doc);
}

/** @return list<DOMElement> */
function attn_nodes(DOMXPath $x, string $query, ?DOMNode $context = null): array
{
    $list = $context === null ? $x->query($query) : $x->query($query, $context);

    return $list === false ? [] : array_values(iterator_to_array($list));
}

function attn_node_text(?DOMNode $node): string
{
    if ($node === null) {
        return '';
    }

    return trim((string)preg_replace('/\s+/u', ' ', $node->textContent));
}

/** Nodes inside $within, or none at all when $within is missing (so a missing element never matches the whole page). @return list<DOMElement> */
function attn_in(DOMXPath $x, ?DOMNode $within, string $query): array
{
    return $within === null ? [] : attn_nodes($x, $query, $within);
}
