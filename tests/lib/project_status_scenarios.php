<?php
declare(strict_types=1);

/**
 * Host-agent reply fixtures for the Project status page tests: the shapes ProjectStatusService::status() and
 * ::timeline() return (docs/socket.md), built here so the page tests and the browser test share one source.
 */

/** @return array<string, mixed> */
function ps_repo(string $top, string $branch, int $dirty, int $untracked, int $unpushed): array
{
    return [
        'ok' => true, 'path' => $top, 'toplevel' => $top, 'common_dir' => $top . '/.git', 'branch' => $branch, 'upstream' => 'origin/' . $branch,
        'default_branch' => 'master', 'dirty' => $dirty, 'untracked' => $untracked, 'unpushed' => $unpushed,
        'commits' => [['sha' => 'abc1234', 'subject' => 'Fix <b>the</b> thing & more', 'date' => '2026-12-14T10:00:00+00:00'], ['sha' => 'def5678', 'subject' => 'Second commit', 'date' => '2026-12-13T10:00:00+00:00']],
        'unmerged' => [['branch' => 'feat/old-idea', 'sha' => '1111111', 'date' => '2026-11-01T10:00:00+00:00', 'age_days' => 44]],
        'worktrees' => [['path' => $top, 'branch' => $branch, 'dirty' => $dirty, 'untracked' => $untracked, 'main' => true], ['path' => $top . '-wt-side', 'branch' => 'feat/side', 'dirty' => 2, 'untracked' => 0, 'main' => false]],
        'message' => null,
    ];
}

/** @return array<string, mixed> */
function ps_card(string $key, string $label, array $overrides = []): array
{
    return $overrides + [
        'key' => $key, 'label' => $label, 'area' => 2, 'group' => 7, 'mapped' => true, 'degraded' => false, 'message' => null,
        'counts' => ['done' => 12, 'in_progress' => 2, 'planned' => 5, 'bugs' => 1, 'requests' => 3],
        'plan' => ['plan_id' => 2894, 'total' => 9, 'open' => 3, 'closed' => 6],
        'next_up' => ['id' => 2901, 'title' => 'Web page <script>alert(1)</script>', 'handoff' => 'Start with the view'],
        'inflight' => [
            ['id' => 2901, 'title' => 'Live task', 'claim' => ['agent' => 'claude', 'conversation_id' => 'conv-1', 'expired' => false, 'alive' => true], 'session' => ['session_name' => 'claude-headless-live', 'conversation_id' => 'conv-1'], 'dropped' => false],
            ['id' => 2902, 'title' => 'Lost task', 'claim' => ['agent' => 'claude', 'conversation_id' => 'conv-2', 'expired' => true, 'alive' => false], 'session' => null, 'dropped' => true],
        ],
        'bugs' => [['id' => 31, 'title' => 'Crash on save', 'bucket' => 'bug']],
        'requests' => [['id' => 41, 'title' => 'Dark mode'], ['id' => 42, 'title' => 'Export CSV'], ['id' => 43, 'title' => 'Weekly digest']],
        'repos' => [ps_repo('/home/user/www/' . $key, 'feat/' . $key, 2, 1, 3)],
    ];
}

/** @return array<string, mixed> */
function ps_page_populated(): array
{
    return [
        'ok' => true, 'generated_at' => gmdate('c', time() - 120), 'cache' => ['hit' => true, 'stale' => false],
        'projects' => [
            ps_card('sessioneer', 'Sessioneer'),
            ps_card('dotfiles', 'Dotfiles', ['counts' => ['done' => 4, 'in_progress' => 0, 'planned' => 0, 'bugs' => 0, 'requests' => 0], 'plan' => null, 'next_up' => null, 'inflight' => [], 'bugs' => [], 'requests' => [], 'repos' => [ps_repo('/home/user/dotfiles', 'master', 0, 0, 0)]]),
            ps_card('group-9', 'Unmapped group', ['mapped' => false, 'group' => 9, 'repos' => null, 'plan' => null, 'next_up' => null, 'inflight' => [], 'bugs' => [], 'requests' => []]),
        ],
        'stale_items' => [
            ['kind' => 'dropped_task', 'reason' => 'Claimed by a session that is gone and holds no claim', 'project' => 'sessioneer', 'age_days' => 9, 'id' => 2902, 'path' => null, 'branch' => null, 'title' => 'Lost task'],
            ['kind' => 'unmerged_branch', 'reason' => 'Not merged into master, 44 days old', 'project' => 'dotfiles', 'age_days' => 44, 'id' => null, 'path' => '/home/user/dotfiles', 'branch' => 'feat/old-idea', 'title' => null],
        ],
    ];
}

/** @return array<string, mixed> */
function ps_page_degraded(): array
{
    $page = ps_page_populated();
    $page['projects'][0] = ps_card('sessioneer', 'Sessioneer', [
        'degraded' => true, 'message' => 'Closed-task counts are unavailable: SESSIONEER_PROJECTS_SUMMARY_CMD is not set; Plan 2894 could not be read, so progress and next up are unavailable',
        'counts' => ['done' => null, 'in_progress' => 2, 'planned' => 5, 'bugs' => 1, 'requests' => 3], 'plan' => null, 'next_up' => null,
        'repos' => [['ok' => false, 'path' => '/home/user/www/sessioneer', 'message' => 'Not a directory']],
    ]);
    $page['cache'] = ['hit' => true, 'stale' => true];

    return $page;
}

/** @return array<string, mixed> */
function ps_timeline(): array
{
    $days = [];

    for ($i = 6; $i >= 0; $i--) {
        $days[] = ['date' => gmdate('Y-m-d', time() - $i * 86400), 'completions' => [], 'commits' => [], 'sessions' => []];
    }

    $days[6]['completions'] = [['id' => 2900, 'title' => 'Service <i>done</i>', 'closed_at' => gmdate('c')]];
    $days[6]['commits'] = [['sha' => 'abc1234', 'subject' => 'Add the page', 'date' => gmdate('c')]];
    $days[5]['sessions'] = [['session' => 'claude-headless-live', 'at' => gmdate('c', time() - 86400)]];

    return ['ok' => true, 'project' => 'sessioneer', 'days' => $days, 'degraded' => []];
}
