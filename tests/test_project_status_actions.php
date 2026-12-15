<?php
declare(strict_types=1);

/**
 * Project status, step 6 of Dibs plan 2894 (task 2900): the two thin host actions added to dispatch_action() in
 * host-agent/lib/Sessions.php. Written from the Contract only. The service itself is covered by
 * tests/test_project_status_service.php; this file proves the wiring, the request keys and the refusals, with both Dibs
 * commands pointed at tests/fixtures/project_status_cmd.php and an isolated sessions SQLite. No real Dibs, claude, tmux
 * or repository is touched, and the default refresh spawner is never reached (only cold and fresh-cache calls are made).
 *
 * API assumed (decisions of this test builder, listed in the report):
 *   dispatch_action(['action' => 'project_status'])
 *       -> ProjectStatusService::status(): the page (ok, generated_at, cache, projects, stale_items) or exactly
 *          ['ok' => false, 'message' => ...]. Client keys are ignored.
 *   dispatch_action(['action' => 'project_timeline', 'project' => '<project key>'])
 *       -> ProjectStatusService::timeline(): ok, project, days (7), or exactly ['ok' => false, 'message' => ...]
 *          for an unknown, missing, empty or non-string project.
 *   Neither action throws on a failing Dibs command or a bad request; the reply is always an array with `ok`.
 *
 * Groups: project_status page and cache, project_status failure, project_timeline, refusals.
 */

require __DIR__ . '/lib/session_state.php';

$root = state_env('project-status-actions');
foreach (['SESSIONEER_SELF', 'CODEX_THREAD_ID', 'CLAUDE_CONFIG_DIR', 'SESSIONEER_PROJECTS_CMD', 'SESSIONEER_PROJECTS_SUMMARY_CMD',
    'SESSIONEER_PROJECTS_TIMEOUT_SECONDS', 'SESSIONEER_CLAIMS_CMD'] as $key) {
    putenv($key);
}
putenv('CLAUDE_BIN=' . $root . '/no-such-claude');
putenv('HEADLESS_SYNC_SECONDS=0');
putenv('PROJECT_STATUS_CACHE_TTL_SECONDS=300');
putenv('PROJECTS_CONFIG_FILE=' . $root . '/projects.php');
putenv('PSTATUS_SPEC=' . $root . '/spec.json');
putenv('PSTATUS_LOG=' . $root . '/dibs.log');
require_once dirname(__DIR__) . '/host-agent/lib/Sessions.php';

$plain = $root . '/plain-dir';
mkdir($plain, 0700, true);
file_put_contents($root . '/projects.php', '<?php return ' . var_export(['alpha' => ['label' => 'Alpha', 'area' => 2, 'group' => 19, 'repos' => [$plain], 'tags' => []]], true) . ';');

function set_dibs(array $spec): void
{
    global $root;
    file_put_contents($root . '/spec.json', json_encode($spec));
    $cmd = implode(' ', array_map('escapeshellarg', [PHP_BINARY, __DIR__ . '/fixtures/project_status_cmd.php']));
    putenv('SESSIONEER_PROJECTS_CMD=' . $cmd);
    putenv('SESSIONEER_PROJECTS_SUMMARY_CMD=' . $cmd);
    @unlink($root . '/dibs.log');
}

function dibs_call_count(): int
{
    global $root;

    return count(array_filter(explode("\n", (string)@file_get_contents($root . '/dibs.log'))));
}

function task_row(int $id, array $labels): array
{
    return ['id' => $id, 'number' => $id, 'title' => "Task {$id}", 'state' => 'OPEN', 'temporary' => false, 'modifiedAt' => 'Dec 13, 2026',
        'closedAt' => null, 'parent' => null, 'remoteParent' => null, 'container' => false, 'knowledge' => false,
        'memberships' => [['area' => 2, 'title' => 'P', 'groupId' => 19, 'group' => 'G', 'priority' => null, 'status' => null, 'color' => '#000', 'planned' => null, 'due' => null]],
        'labels' => $labels, 'context' => false, 'virtual' => false, 'claim' => null];
}

function good_spec(): array
{
    return [
        'tasks' => ['19' => ['tasks' => [task_row(1, ['bug']), task_row(2, ['idea']), task_row(3, ['feature request'])], 'sync' => '2026-12-14T11:00:00+00:00']],
        'summary' => ['19' => ['closed' => ['count' => 4, 'recent' => [['id' => 9, 'title' => 'Closed today', 'closedAt' => gmdate('c')]]]]],
    ];
}

function act(array $request): array
{
    return dispatch_action($request);
}

function group(string $title, callable $body): void
{
    fwrite(STDOUT, "{$title}\n");
    $body();
}

function assert_refused(array $reply, string $label): void
{
    assert_equal(false, $reply['ok'] ?? null, "{$label}: ok is false");
    $keys = array_keys($reply);
    sort($keys);
    assert_equal(['message', 'ok'], $keys, "{$label}: exactly ok and message");
    assert_true(is_string($reply['message'] ?? null) && $reply['message'] !== '', "{$label}: a non-empty message");
}

group('project_status: the assembled page, then served from the cache', static function (): void {
    set_dibs(good_spec());
    $reply = act(['action' => 'project_status']);
    assert_equal(true, $reply['ok'] ?? null, 'ok' . (($reply['ok'] ?? null) === true ? '' : ' - got ' . json_encode($reply)));
    assert_equal(['alpha'], array_map(static fn ($c) => $c['key'] ?? null, $reply['projects'] ?? []), 'one card for the mapped project');
    $card = $reply['projects'][0] ?? [];
    assert_equal([4, 0, 0, 1, 2], [$card['counts']['done'] ?? null, $card['counts']['in_progress'] ?? null, $card['counts']['planned'] ?? null, $card['counts']['bugs'] ?? null, $card['counts']['requests'] ?? null], 'its counts');
    assert_equal(false, $reply['cache']['hit'] ?? null, 'the first call computes');
    assert_true(is_array($reply['stale_items'] ?? null), 'and carries the stale list');
    $calls = dibs_call_count();
    assert_true($calls >= 2, 'using the Dibs commands');

    $again = act(['action' => 'project_status', 'refresh' => true, 'project' => 'zzz', 'area' => 99]);
    assert_equal($calls, dibs_call_count(), 'a second call is answered from the cache without the Dibs command');
    assert_equal(true, $again['cache']['hit'] ?? null, 'and says so');
    assert_equal($reply['projects'] ?? 'a', $again['projects'] ?? 'b', 'with the same cards; client keys change nothing');
});

group('project_timeline: seven buckets for one project', static function (): void {
    $reply = act(['action' => 'project_timeline', 'project' => 'alpha']);
    assert_equal(true, $reply['ok'] ?? null, 'ok' . (($reply['ok'] ?? null) === true ? '' : ' - got ' . json_encode($reply)));
    assert_equal('alpha', $reply['project'] ?? null, 'the project is echoed');
    $days = $reply['days'] ?? [];
    assert_equal(7, count($days), 'exactly seven day buckets');
    assert_equal(gmdate('Y-m-d'), $days[6]['date'] ?? null, 'the last is today (UTC)');
    assert_equal(gmdate('Y-m-d', strtotime('-6 days')), $days[0]['date'] ?? null, 'the first is six days earlier');
    $today = $days[6]['completions'] ?? [];
    assert_equal([9], array_map(static fn ($c) => $c['id'] ?? null, $today), 'the summary\'s completion lands on today');
    foreach ($days as $day) {
        assert_true(is_array($day['commits'] ?? null) && is_array($day['sessions'] ?? null) && is_array($day['completions'] ?? null), ($day['date'] ?? '?') . ': commits, sessions and completions are lists');
    }
});

group('project_timeline: refusals', static function (): void {
    foreach (['unknown project' => ['project' => 'nope'], 'missing project' => [], 'empty project' => ['project' => ''], 'array project' => ['project' => ['alpha']],
        'number project' => ['project' => 19], 'null project' => ['project' => null]] as $label => $extra) {
        assert_refused(act(['action' => 'project_timeline'] + $extra), $label);
    }
});

group('project_status: a failing Dibs command is a handled refusal, never an exception', static function (): void {
    global $root;
    putenv('SESSIONS_SQLITE_FILE=' . $root . '/sessions-failing.sqlite');
    $broken = good_spec();
    $broken['tasks']['19'] = 'not json';
    set_dibs($broken);
    assert_refused(act(['action' => 'project_status']), 'unparseable list output');
    putenv('SESSIONEER_PROJECTS_CMD');
    assert_refused(act(['action' => 'project_status']), 'list command unset');
});

test_exit();
