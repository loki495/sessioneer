<?php

declare(strict_types=1);

/**
 * Baseline: can a small local model classify the current tracked sessions from
 * what `sessioneer --list/--show/--next --json` already reports?
 *
 * Live and read-only: needs the `sessioneer` CLI on PATH and an Ollama chat
 * server (SESSIONEER_BASELINE_URL, default http://127.0.0.1:11434, the
 * sessioneer-ollama-chat.service). It skips itself when either is missing and
 * makes no paid call. Model: SESSIONEER_BASELINE_MODEL (default qwen3:4b).
 *
 * The reference label is derived by fixed rules from Sessioneer's own fields
 * (status, prompt tool, last turn error, the session's final Status line,
 * the --next verdict), so the score measures the model against what
 * Sessioneer already knows, not against a human re-label.
 */

const LABELS = ['working', 'blocked_permission', 'blocked_question', 'quota', 'finished_safe_to_archive', 'finished_plan_open', 'errored'];

function cli(array $args): ?array
{
    $cmd = array_merge(['sessioneer'], $args);
    $proc = @proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) {
        return null;
    }
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($proc);
    $decoded = json_decode((string)$out, true);

    return is_array($decoded) ? $decoded : null;
}

/** @param array<string, mixed> $show @param array<string, mixed> $next */
function reference_label(array $show, array $next): string
{
    $status = (string)($show['status'] ?? '');
    if ($status === 'working') {
        return 'working';
    }
    if ($status === 'blocked') {
        return ($show['prompt_tool_name'] ?? null) === 'AskUserQuestion' || ($show['prompt_questions'] ?? null) ? 'blocked_question' : 'blocked_permission';
    }
    if (!empty($show['last_turn_error'])) {
        return 'errored';
    }
    if (preg_match('/quota/i', (string)($next['why'] ?? ''))) {
        return 'quota';
    }
    $state = (string)($show['record']['state']['value'] ?? '');
    if (preg_match('/^(Safe to archive|All planned work is done)/i', $state)) {
        return 'finished_safe_to_archive';
    }

    return 'finished_plan_open';
}

/** @param array<string, mixed> $show @param array<string, mixed> $next */
function model_input(array $show, array $next): string
{
    $text = '';
    foreach ($show['last_message']['blocks'] ?? [] as $block) {
        if (($block['kind'] ?? '') === 'text') {
            $text .= (string)$block['text'];
        }
    }
    $payload = [
        'status' => $show['status'] ?? null,
        'blocked_reason' => $show['blocked_reason'] ?? null,
        'prompt_tool' => $show['prompt_tool_name'] ?? null,
        'last_turn_error' => $show['last_turn_error'] ?? null,
        'final_status_line' => $show['record']['state']['value'] ?? null,
        'waiting_on' => $show['record']['waiting_on'] ?? [],
        'context_or_quota_verdict' => ($next['state'] ?? '') . ': ' . ($next['why'] ?? ''),
        'last_message_tail' => mb_substr($text, -1500),
    ];

    return json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

$base = rtrim(getenv('SESSIONEER_BASELINE_URL') ?: 'http://127.0.0.1:11434', '/');
$model = getenv('SESSIONEER_BASELINE_MODEL') ?: 'qwen3:4b';

$list = cli(['--list', '--json']);
if ($list === null) {
    echo "SKIP: sessioneer --list --json did not answer.\n";
    exit(0);
}
$ctx = stream_context_create(['http' => ['timeout' => 4, 'ignore_errors' => true]]);
if (@file_get_contents($base . '/api/version', false, $ctx) === false) {
    echo "SKIP: no Ollama answering at {$base} - start sessioneer-ollama-chat.service.\n";
    exit(0);
}

$nextByName = [];
foreach ((cli(['--next', '--all', '--json'])['sessions'] ?? []) as $row) {
    $nextByName[$row['name']] = $row;
}

$system = "You classify one coding-agent session from its status data. Reply with JSON only. "
    . "label is one of: working (status working); blocked_permission (waiting for a tool permission); "
    . "blocked_question (waiting for an AskUserQuestion answer); quota (idle and the verdict says quota is nearly used); "
    . "finished_safe_to_archive (idle, final status says safe to archive or all done); "
    . "finished_plan_open (idle, but the final status says it is waiting on Andres, other work, or to continue); "
    . "errored (last_turn_error set). next_action is one short sentence for Andres.";
$schema = [
    'type' => 'object',
    'properties' => ['label' => ['type' => 'string', 'enum' => LABELS], 'next_action' => ['type' => 'string']],
    'required' => ['label', 'next_action'],
];

$rows = [];
$right = 0;
foreach (($list['sessions'] ?? []) as $s) {
    $show = cli(['--show', $s['name'], '--json']) ?? [];
    $next = $nextByName[$s['name']] ?? [];
    $ref = reference_label($show, $next);

    $body = json_encode([
        'model' => $model,
        'stream' => false,
        'think' => false,
        'format' => $schema,
        'options' => ['temperature' => 0],
        'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => model_input($show, $next)]],
    ]);
    $t = microtime(true);
    $raw = @file_get_contents($base . '/api/chat', false, stream_context_create(['http' => [
        'method' => 'POST', 'header' => 'Content-Type: application/json', 'content' => $body, 'timeout' => 300, 'ignore_errors' => true,
    ]]));
    $secs = microtime(true) - $t;
    $reply = json_decode((string)(json_decode((string)$raw, true)['message']['content'] ?? ''), true);
    $got = is_array($reply) ? (string)($reply['label'] ?? '?') : '?';
    $ok = $got === $ref;
    $right += $ok ? 1 : 0;
    $rows[] = [$s['name'], $ref, $got, $ok, $secs, is_array($reply) ? (string)($reply['next_action'] ?? '') : ''];
}

foreach ($rows as [$name, $ref, $got, $ok, $secs, $action]) {
    printf("%s  ref=%s  model=%s  %s  %.1fs\n    next: %s\n", $name, $ref, $got, $ok ? 'OK' : 'MISS', $secs, $action);
}
$n = count($rows);
printf("model %s: %d/%d match, mean %.1fs per session\n", $model, $right, $n, $n ? array_sum(array_column($rows, 4)) / $n : 0);
