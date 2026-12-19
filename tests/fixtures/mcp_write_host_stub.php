#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Stand-in for host-agent/agent.php used only by test_mcp_write_server.php, run per connection by
 * tests/lib/socket_harness.php. It appends every request it receives (one JSON line) to the log
 * file named by argv[1], so the test can prove which requests reached the host and which never
 * did, and answers with a reply scripted by the request's tool and target. It never touches tmux,
 * a session store or a model. 'slow-write' and 'slow-read' answer after 12 s (between the read and
 * write bounds); 'audit-peek' answers with the outcome of the newest write_audit row in the test's
 * state-on/mcp.sqlite, read while the web side waits for this reply.
 */

function newest_audit_outcome(string $path): string
{
    if (!file_exists($path)) {
        return 'no-database';
    }
    try {
        $pdo = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('PRAGMA busy_timeout=2000');
        $outcome = $pdo->query('SELECT outcome FROM write_audit ORDER BY id DESC LIMIT 1')->fetchColumn();
    } catch (\Throwable $e) {
        return 'error:' . $e::class;
    }

    return is_string($outcome) ? $outcome : 'no-row';
}

$log = $argv[1] ?? '';
$raw = (string)stream_get_contents(STDIN);
if ($log !== '') {
    file_put_contents($log, $raw . "\n", FILE_APPEND | LOCK_EX);
}

$request = json_decode($raw, true);
$action = is_array($request) ? ($request['action'] ?? null) : null;
$tool = is_array($request) ? ($request['tool'] ?? null) : null;
$args = is_array($request) && is_array($request['args'] ?? null) ? $request['args'] : [];
$target = is_string($args['target'] ?? null) ? $args['target'] : '';

if ($target === 'slow-write' || $target === 'slow-read') {
    sleep(12);
}

if ($action === 'mcp_read') {
    $reply = ['ok' => true, 'sessions' => []];
} elseif ($action !== 'mcp_write') {
    $reply = ['ok' => false, 'message' => 'stub: unexpected action'];
} else {
    $reply = match ($target) {
        'unknown-session' => ['ok' => false, 'message' => "No tracked session found for 'unknown-session'"],
        'stale-session' => ['ok' => false, 'message' => 'The prompt is not the one you read; read it again with get_session.'],
        'label-session' => ['ok' => false, 'message' => "Option 1 is 'Yes', not 'No'; read the prompt again."],
        'offmenu-session' => ['ok' => false, 'message' => 'Option 9 is not offered; read the prompt again.'],
        'idle-session' => ['ok' => false, 'message' => 'Session idle-session has no prompt waiting'],
        'long-refusal' => ['ok' => false, 'message' => 'L' . str_repeat('x', 499)],
        'garbled' => ['weird' => true],
        'quiet-session' => ['ok' => true, 'name' => 'quiet-session'],
        'bare-false' => ['ok' => false],
        'audit-peek' => ['ok' => true, 'name' => 'audit-peek', 'message' => 'seen:' . newest_audit_outcome(dirname($log) . '/state-on/mcp.sqlite')],
        default => $tool === 'answer_prompt'
            ? ['ok' => true, 'name' => $target, 'message' => 'Answered']
            : ['ok' => true, 'name' => $target, 'action' => 'sent', 'message' => 'Sent'],
    };
}

fwrite(STDOUT, (string)json_encode($reply));
