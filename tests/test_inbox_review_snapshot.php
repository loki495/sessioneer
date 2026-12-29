<?php

declare(strict_types=1);

/** Inbox review classification from the existing Attention snapshot, using isolated stores and headless sessions. */
require __DIR__ . '/lib/session_state.php';
require __DIR__ . '/lib/inbox.php';

use HostAgent\Services\Config;
use HostAgent\Services\InboxService;
use HostAgent\Stores\ProjectStatusCacheStore;
use HostAgent\Stores\SessionStateStore;
use HostAgent\Stores\SqliteDb;

$root = state_env('inbox-review-snapshot');
putenv('CLAUDE_BIN=' . $root . '/no-claude');
putenv('HEADLESS_SYNC_SECONDS=0');
// Any project refresh launched on the list path leaves a visible marker.
$marker = $root . '/refresh-called';
$command = $root . '/projects-command';
file_put_contents($command, "#!/bin/sh\ntouch " . escapeshellarg($marker) . "\nexit 1\n");
chmod($command, 0700);
putenv('SESSIONEER_PROJECTS_CMD=' . $command);
putenv('SESSIONEER_PROJECTS_SUMMARY_CMD=' . $command);
require_once dirname(__DIR__) . '/host-agent/lib/Sessions.php';

$name = 'claude-headless-1700000101';
$conv = '11111111-1111-4111-8111-111111111111';
inbox_make_session($root, $name, $conv);
$plan = static fn (array $over = []): array => $over + [
    'plan_id' => 200, 'state' => 'ready_to_merge', 'needs_action' => true,
    'owner' => ['kind' => 'session', 'conversation_id' => $conv, 'session_name' => $name],
    'next_step' => ['id' => 201, 'title' => 'Ship'],
];
$snapshot = static fn (array $plans): array => ['ok' => true, 'plans' => $plans, 'count' => count($plans)];
$bucket = static fn (): mixed => inbox_listed()[$name]['inbox']['bucket'] ?? null;

inbox_group('Attention snapshot classifies the associated session as needing review', static function () use ($plan, $snapshot, $bucket, $name, $marker): void {
    assert_equal('idle', $bucket(), 'no snapshot leaves an idle session idle');
    ProjectStatusCacheStore::write('attention', $snapshot([$plan()]));
    $rows = inbox_listed();
    assert_equal('needs_review', $rows[$name]['inbox']['bucket'] ?? null, 'owner conversation matches a ready-to-merge plan');
    assert_equal(1, count($rows), 'the plan signal does not add a second session card');
    assert_true(!file_exists($marker), 'list does not refresh the Attention sources');
    ProjectStatusCacheStore::write('attention', $snapshot([$plan(['state' => 'active'])]));
    assert_equal('idle', $bucket(), 'an active plan is not a review signal');
    ProjectStatusCacheStore::write('attention', $snapshot([$plan(['owner' => ['kind' => 'session', 'conversation_id' => 'another', 'session_name' => 'another']])]));
    assert_equal('idle', $bucket(), 'another session\'s plan is not a review signal');
});

inbox_group('A session record can identify its plan; prompt and run take priority', static function () use ($plan, $snapshot, $bucket, $conv, $name): void {
    $ownerless = $plan(['owner' => ['kind' => 'andres', 'conversation_id' => null, 'session_name' => null]]);
    ProjectStatusCacheStore::write('attention', $snapshot([$ownerless]));
    SessionStateStore::merge($conv, ['task' => 200], time() - 100);
    assert_equal('needs_review', $bucket(), 'a record naming the plan associates the session with it');
    SessionStateStore::merge($conv, ['state' => 'Waiting on Andres to run: migrate'], time() - 90);
    assert_equal('needs_run', $bucket(), 'run outranks the plan review');
    $row = ['name' => $name, 'agent_session_id' => $conv, 'activity' => time(), 'working' => false, 'blocked_reason' => 'Allow?'];
    $annotated = InboxService::annotate([$row], time());
    assert_equal(1, count($annotated), 'a prompt and review still produce one card');
    assert_equal('needs_prompt', $annotated[0]['inbox']['bucket'] ?? null, 'a prompt outranks run and review');
});

inbox_group('Session-name fallback and working prompt precedence', static function () use ($plan, $snapshot, $name): void {
    ProjectStatusCacheStore::write('attention', $snapshot([$plan(['owner' => ['kind' => 'session', 'conversation_id' => null, 'session_name' => $name]])]));
    $row = ['name' => $name, 'agent_session_id' => null, 'activity' => time(), 'working' => false, 'blocked_reason' => null];
    $annotate = static fn (array $r): array => InboxService::annotate([$r], time(), false)[0]['inbox'];
    assert_equal('needs_review', $annotate($row)['bucket'] ?? null, 'owner name matches when no conversation is known');
    $row['working'] = true;
    assert_equal('running', $annotate($row)['bucket'] ?? null, 'working without a prompt remains running');
    $row['blocked_reason'] = 'Allow?';
    $prompt = $annotate($row);
    assert_equal('needs_prompt', $prompt['bucket'] ?? null, 'a pending prompt wins while working');
    assert_equal(['review'], $prompt['other_kinds'] ?? null, 'the working prompt retains the review as another open kind');
});

inbox_group('Malformed snapshots do not invent review signals', static function () use ($bucket, $conv): void {
    SessionStateStore::merge($conv, ['state' => 'Working on the change', 'now' => 'PR https://github.com/example/project/pull/42'], time());
    foreach ([['ok' => false, 'plans' => []], ['ok' => true, 'plans' => 'bad'], ['ok' => true, 'plans' => [null, ['state' => 'ready_to_merge']]]] as $value) {
        ProjectStatusCacheStore::write('attention', $value);
        assert_equal('idle', $bucket(), 'malformed or failed snapshot and a PR URL do not prove a review is pending');
    }
});

inbox_group('A cache read error marks the annotation degraded', static function (): void {
    putenv('DEBUG=0');
    $db = SqliteDb::connect(Config::sessions_sqlite_path(), SqliteDb::sessions_schema());
    $db->exec('DROP TABLE project_status_cache');
    $degraded = null;
    $rows = InboxService::annotate([['name' => 'error-fixture', 'agent_session_id' => null, 'working' => false]], time(), false, $degraded);
    assert_equal(true, $degraded, 'a failed Attention cache read marks the result degraded');
    assert_equal('idle', $rows[0]['inbox']['bucket'] ?? null, 'other annotations still work after the failed read');
});

test_exit();
