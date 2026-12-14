<?php
declare(strict_types=1);

/** Stand-in for host-agent/agent.php for test_session_state_show.php: a launch_show reply with a `record` keyed on the target. */

$request = json_decode((string)stream_get_contents(STDIN), true);
$record = ['headline' => 'Headline text', 'needs_andres' => null];

if (($request['target'] ?? '') === 'full') {
    $f = static fn (mixed $value): array => ['value' => $value, 'at' => 1794756600];
    $record = [
        'headline' => 'Headline text',
        'goal' => $f('Make state visible'),
        'task' => $f(2674),
        'state' => $f('Waiting on Andres: a choice.'),
        'now' => $f('reviewing the diff'),
        'needs_andres' => ['question' => 'Which database?', 'context' => 'Pick one', 'options' => ['SQLite', 'Postgres']],
        'waiting_on' => [['name' => 'claude-headless-99', 'state' => 'live', 'since' => 1794756600]],
        'last_commit' => $f(['sha' => 'abc1234', 'subject' => 'Add the store']),
        'last_test' => $f(['command' => 'bash tests/run.sh', 'ok' => false]),
        'decided' => $f(['Decided by default: keep ten']),
    ];
}

if (($request['target'] ?? '') === 'asks') {
    $ask = static fn (string $id, string $question, array $options, string $state): array => ['id' => $id, 'question' => $question, 'options' => $options, 'state' => $state, 'asked_at' => 1794756000, 'updated_at' => 1794756000, 'closed_at' => $state === 'open' ? null : 1794756500];
    $record = [
        'headline' => 'Headline text',
        'needs_andres' => ['question' => 'Which database?', 'context' => 'Pick one', 'options' => ['SQLite', 'Postgres']],
        'asks' => ['value' => [
            $ask('db', 'Which engine?', ['SQLite', 'Postgres'], 'open'),
            $ask('naming', 'What should the branch be called?', [], 'open'),
            $ask('old-one', 'Closed question zzdone?', ['A'], 'done'),
            $ask('gone-one', 'Dismissed question zzdismissed?', [], 'dismissed'),
        ], 'at' => 1794756600],
    ];
}

echo json_encode(['ok' => true, 'name' => 'claude-headless-1', 'status' => 'idle', 'agent' => 'claude', 'runtime' => 'headless', 'agent_session_id' => 'conv-1',
    'workdir' => '/tmp/p', 'prompt_options' => [], 'prompt_questions' => null, 'record' => $record]);
