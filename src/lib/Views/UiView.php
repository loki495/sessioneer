<?php

declare(strict_types=1);

namespace App\Views;

/**
 * Render helpers for the UI (templates under src/partials/ui/). Cards are
 * rendered server-side and swapped in by public/js/ui.js.
 */
class UiView extends View
{
    private const PREVIEW_CHARS = 220;

    public const AGENT_OPTIONS = ['claude' => 'Claude Code', 'antigravity' => 'Antigravity', 'opencode' => 'OpenCode', 'codex' => 'Codex', 'ollama' => 'Ollama (local)'];

    public const MODE_OPTIONS = ['manual' => 'Manual', 'accept edits' => 'Accept Edits', 'plan' => 'Plan', 'auto' => 'Auto'];

    /** The default account (null, '' or 'personal') shows as "Personal". */
    public static function profile_label(?string $profile): string
    {
        return match ($profile) {
            null, '', 'personal' => 'Personal',
            default => ucfirst($profile),
        };
    }

    public static function relative_time(int $timestamp): string
    {
        $diff = time() - $timestamp;

        if ($diff < 60) {
            return 'just now';
        }

        if ($diff < 3600) {
            return intdiv($diff, 60) . ' min ago';
        }

        if ($diff < 86400) {
            $h = intdiv($diff, 3600);
            return "{$h} hr" . ($h > 1 ? 's' : '') . ' ago';
        }

        $d = intdiv($diff, 86400);
        return "{$d} day" . ($d > 1 ? 's' : '') . ' ago';
    }

    /** @param array<string, mixed> $data */
    public static function dashboard_page(array $data): string
    {
        return self::render('ui/dashboard', $data);
    }

    /** @param array<string, mixed> $data */
    public static function session_page(array $data): string
    {
        $detail = is_array($data['detail'] ?? null) ? $data['detail'] : [];
        $row = $detail + ['name' => (string)($data['sessionName'] ?? '')];
        $csrfToken = (string)($data['csrfToken'] ?? '');
        $resets = is_array($data['resets'] ?? null) ? $data['resets'] : [];
        $data['hierarchy'] = [
            'launchedBy' => is_string($detail['launched_by'] ?? null) && $detail['launched_by'] !== '' ? $detail['launched_by'] : null,
            'launched' => array_values(array_filter(is_array($detail['launched'] ?? null) ? $detail['launched'] : [], 'is_string')),
            'waiting' => self::waiting_of($detail),
        ];
        $data['flowSessionHtml'] = empty($data['archived']) ? self::flow_band_html($row, $csrfToken, 'session', $resets) : '';
        $data['flowPopupHtml'] = empty($data['archived']) ? self::flow_band_html($row, $csrfToken, 'popup', $resets) : '';

        return self::render('ui/session', $data);
    }

    /**
     * The session-flow band for one row, or '' when the stored overlay asks for nothing.
     * The band never decides by itself: it renders the row's stored `flow` decision, or a live
     * offer's own decision when the row carries no `flow`, and a GO or UNKNOWN state draws nothing.
     *
     * @param array<string, mixed> $s a session row or detail
     * @param array<string, mixed> $resets the host's flow_resets reply; its per-profile reset times become Wait for reset buttons
     */
    public static function flow_band_html(array $s, string $csrfToken, string $where, array $resets = []): string
    {
        $flow = is_array($s['flow'] ?? null) ? $s['flow'] : null;
        $offer = is_array($s['offer'] ?? null) ? $s['offer'] : null;
        $decision = $flow ?? (is_array($offer['decision'] ?? null) ? $offer['decision'] : null);

        if ($decision === null || !in_array((string)($decision['state'] ?? ''), ['ROTATE', 'PARK', 'WAIT', 'WARM_TIGHT'], true)) {
            return '';
        }

        return self::render('ui/flow-band', [
            'where' => $where,
            'decision' => $decision,
            'offer' => $offer,
            'row' => $s,
            'csrfToken' => $csrfToken,
            'resets' => self::reset_choices($resets),
        ]);
    }

    /**
     * Whether any row draws a PARK or WAIT band, the only ones that list reset times, so a page with none
     * never asks the host for them.
     *
     * @param array<int, array<string, mixed>> $rows
     */
    public static function wants_resets(array $rows): bool
    {
        foreach ($rows as $s) {
            $decision = is_array($s['flow'] ?? null) ? $s['flow'] : (is_array($s['offer']['decision'] ?? null) ? $s['offer']['decision'] : null);

            if (in_array((string)($decision['state'] ?? ''), ['PARK', 'WAIT'], true)) {
                return true;
            }
        }

        return false;
    }

    /** Time zone free "in 2 h 5 min", since the web container's clock zone is not the user's. */
    private static function until(int $at): string
    {
        $minutes = max(0, intdiv($at - time(), 60));

        return 'in ' . ($minutes >= 60 ? intdiv($minutes, 60) . ' h ' : '') . $minutes % 60 . ' min';
    }

    /**
     * One entry per profile that has a stored reset time.
     *
     * @param array<string, mixed> $resets
     * @return list<array{agent:string, profile:string, label:string, reset_at:int}>
     */
    private static function reset_choices(array $resets): array
    {
        $choices = [];

        foreach ((array)($resets['agents'] ?? []) as $agent => $entry) {
            foreach ((array)($entry['profiles'] ?? []) as $profile => $reading) {
                if (is_int($reading['reset_at'] ?? null)) {
                    $label = (string)($entry['label'] ?? $agent);
                    $choices[] = ['agent' => (string)$agent, 'profile' => (string)$profile, 'label' => $label . ' ' . $profile . ', ' . self::until($reading['reset_at']), 'reset_at' => $reading['reset_at']];
                }
            }
        }

        return $choices;
    }

    /** Bucket names that count as interactive (Contract 4): sessions Andres has to keep in mind. */
    private const INTERACTIVE_BUCKETS = ['needs_prompt', 'needs_run', 'needs_review', 'needs_decide', 'running', 'your_move', 'problem'];

    /**
     * `blocked`, `working` and `idle` keep their old status meaning (the List view's filters); `needs_you` (all four
     * needs_* buckets) and `interactive` come from the host's inbox classification, so a host that does not annotate rows keeps the
     * old four keys.
     *
     * @param array<int, array<string, mixed>> $sessions
     * @return array<string, int>
     */
    public static function counts(array $sessions, int $limit = 3): array
    {
        $counts = ['total' => count($sessions), 'blocked' => 0, 'working' => 0, 'idle' => 0, 'needs_you' => 0, 'interactive' => 0];

        foreach ($sessions as $s) {
            $status = self::status_of($s);
            $counts[$status]++;
            $bucket = self::bucket_of($s);

            if (self::is_needs_bucket($bucket)) {
                $counts['needs_you']++;
            }

            if (($s['kind'] ?? 'user') !== 'worker' && in_array($bucket, self::INTERACTIVE_BUCKETS, true)) {
                $counts['interactive']++;
            }
        }

        if (!array_filter($sessions, static fn (array $s): bool => is_array($s['inbox'] ?? null))) {
            return array_diff_key($counts, ['needs_you' => 1, 'interactive' => 1]);
        }

        return $counts + ['interactive_limit' => $limit];
    }

    /**
     * A row from a host that does not annotate rows yet is classified by its status alone.
     *
     * @param array<string, mixed> $s
     */
    private static function bucket_of(array $s): string
    {
        $bucket = $s['inbox']['bucket'] ?? null;

        return is_string($bucket) && $bucket !== '' ? $bucket : match (self::status_of($s)) {
            'blocked' => 'needs_prompt',
            'working' => 'running',
            default => 'idle',
        };
    }

    /**
     * The host's `inbox_config` reply key as the page attributes need it.
     *
     * @param array<string, mixed> $listResult
     * @return array{interactive_limit:int, summary_enabled:bool, task_url_template:?string, away:?array{since:int, until:?int, note:?string}}
     */
    public static function inbox_config(array $listResult): array
    {
        $config = is_array($listResult['inbox_config'] ?? null) ? $listResult['inbox_config'] : [];
        $template = $config['task_url_template'] ?? null;

        return [
            'interactive_limit' => max(1, (int)($config['interactive_limit'] ?? 3)),
            'summary_enabled' => ($config['summary_enabled'] ?? true) !== false,
            'task_url_template' => is_string($template) && preg_match('#^https?://#i', $template) === 1 ? $template : null,
            'away' => self::away_record($config['away'] ?? null),
        ];
    }

    /**
     * The host's away record as the banner needs it; anything malformed is "not away", never a broken page.
     *
     * @return array{since:int, until:?int, note:?string}|null
     */
    private static function away_record(mixed $away): ?array
    {
        if (!is_array($away) || !is_numeric($away['since'] ?? null)) {
            return null;
        }

        return [
            'since' => (int)$away['since'],
            'until' => is_numeric($away['until'] ?? null) ? (int)$away['until'] : null,
            'note' => is_string($away['note'] ?? null) && $away['note'] !== '' ? $away['note'] : null,
        ];
    }

    /**
     * The away banner as the dashboard and every poll fragment draw it; empty while not away. The times are filled in by
     * public/js/ui-away.js in the browser's zone, so the markup carries only the unix times.
     *
     * @param array{since:int, until:?int, note:?string}|null $away
     */
    public static function away_banner_html(?array $away): string
    {
        return $away === null ? '' : self::render('ui/away-banner', ['away' => $away]);
    }

    /**
     * @param array<int, array<string, mixed>> $sessions
     * @param array<string, mixed> $resets
     * @param array<string, array<string, mixed>> $dibsCards
     */
    public static function sessions_html(array $sessions, string $csrfToken, array $resets = [], ?string $taskUrl = null, array $dibsCards = []): string
    {
        if ($sessions === []) {
            return self::render('ui/empty', ['title' => 'No sessions yet', 'text' => 'Start one with the + button.']);
        }

        $html = '';

        foreach (self::nested($sessions) as [$s, $depth]) {
            $s['dibs_card'] = $dibsCards[$s['name'] ?? ''] ?? null;
            $html .= self::card_html($s, $csrfToken, $resets, $depth, $taskUrl);
        }

        return $html;
    }

    /** Deepest indentation step; a deeper row keeps its real parent but is drawn at this step. */
    public const MAX_DEPTH = 3;

    /**
     * Rows in display order: each row that names another listed row as `launched_by` sits directly under
     * it, the rest keep their place. A cycle or a self parent still renders every row once.
     *
     * @param array<int, array<string, mixed>> $sessions
     * @return list<array{0: array<string, mixed>, 1: int}> row and its depth (0 = top level)
     */
    public static function nested(array $sessions): array
    {
        $names = [];
        foreach ($sessions as $s) {
            $names[(string)($s['name'] ?? '')] = true;
        }
        $children = [];
        $tops = [];
        foreach ($sessions as $i => $s) {
            $parent = $s['launched_by'] ?? null;
            if (is_string($parent) && $parent !== (string)($s['name'] ?? '') && isset($names[$parent])) {
                $children[$parent][] = $i;
            } else {
                $tops[] = $i;
            }
        }
        $out = [];
        $seen = [];
        $walk = static function (int $i, int $depth) use (&$walk, &$out, &$seen, $sessions, $children): void {
            if (isset($seen[$i])) {
                return;
            }
            $seen[$i] = true;
            $out[] = [$sessions[$i], min($depth, self::MAX_DEPTH)];
            foreach ($children[(string)($sessions[$i]['name'] ?? '')] ?? [] as $child) {
                $walk($child, $depth + 1);
            }
        };
        foreach ($tops as $i) {
            $walk($i, 0);
        }
        // Rows only reachable through a cycle: the first of each starts a group.
        foreach (array_keys($sessions) as $i) {
            $walk($i, 0);
        }

        return $out;
    }

    /**
     * The `waiting on` entries of a row or detail, as clean {name, state, since} lists.
     *
     * @param array<string, mixed> $s
     * @return list<array{name:string, ended:bool}>
     */
    public static function waiting_of(array $s): array
    {
        $out = [];
        foreach (is_array($s['waiting_on'] ?? null) ? $s['waiting_on'] : [] as $w) {
            if (is_array($w) && is_string($w['name'] ?? null) && $w['name'] !== '') {
                $out[] = ['name' => $w['name'], 'ended' => (string)($w['state'] ?? 'live') !== 'live'];
            }
        }

        return $out;
    }

    /** @param array<int, array<string, mixed>> $bare */
    public static function bare_html(array $bare, string $csrfToken): string
    {
        if ($bare === []) {
            return '';
        }

        $rows = '';

        foreach ($bare as $b) {
            $rows .= self::render('ui/bare-row', [
                'pid' => (int)$b['pid'],
                'title' => (string)($b['resolved_title'] ?? $b['title'] ?? 'Claude process'),
                'profileLabel' => array_key_exists('resolved_profile', $b) ? self::profile_label($b['resolved_profile']) : 'Profile unknown',
                'cwd' => $b['cwd'] ?? null,
                'tmuxSession' => $b['tmux_session'] ?? null,
                'startedAt' => ($b['started_at'] ?? null) !== null ? self::relative_time((int)$b['started_at']) : null,
            ]);
        }

        return self::render('ui/bare-list', ['rowsHtml' => $rows]);
    }

    /** @param array<int, array<string, mixed>> $wakes */
    public static function wakes_html(array $wakes, bool $compact, bool $truncated = false): string
    {
        $rows = '';

        foreach ($wakes as $w) {
            $session = isset($w['session']) && $w['session'] !== '' ? (string)$w['session'] : null;
            $conversation = (string)($w['agent_session_id'] ?? '');

            $rows .= self::render('ui/wake-row', [
                'job' => (int)$w['job'],
                'at' => (int)$w['at'],
                'atLocal' => (string)($w['at_local'] ?? ''),
                'state' => (string)$w['state'],
                'compact' => $compact,
                'sessionHref' => $conversation === '' ? null : ($session !== null ? '/session?session=' . urlencode($session) : '/archived-session?agent_session_id=' . urlencode($conversation)),
                'sessionLabel' => $conversation === '' ? 'New session' : ($session ?? ('…' . substr($conversation, -8))),
                'title' => isset($w['title']) && $w['title'] !== '' ? (string)$w['title'] : null,
                'preview' => (string)($w['prompt_preview'] ?? ''),
                'details' => array_values(array_filter([
                    (string)($w['agent_label'] ?? $w['agent'] ?? ''),
                    (string)($w['profile'] ?? ''),
                    (string)($w['model'] ?? ''),
                ], static fn (string $part): bool => $part !== '')),
                'workdir' => (string)($w['workdir'] ?? ''),
            ]);
        }

        return self::render('ui/wake-list', ['rowsHtml' => $rows, 'truncated' => $truncated]);
    }

    private const STALE_KINDS = [
        'dropped_task' => 'Dropped task',
        'untouched_task' => 'Untouched task',
        'uncommitted' => 'Uncommitted changes',
        'unpushed' => 'Unpushed commits',
        'unmerged_branch' => 'Unmerged branch',
        'idle_worktree' => 'Idle worktree',
    ];

    private const COUNT_LABELS = ['done' => 'Done', 'in_progress' => 'In progress', 'planned' => 'Planned', 'bugs' => 'Bugs', 'requests' => 'Requests'];

    /** @param array<string, mixed> $data */
    public static function history_retention_page(array $data): string
    {
        return self::render('ui/history-retention', [
            'result' => is_array($data['result'] ?? null) ? $data['result'] : [],
            'banner' => is_array($data['banner'] ?? null) ? $data['banner'] : null,
            'csrfToken' => (string)($data['csrfToken'] ?? ''), 'embed' => !empty($data['embed']),
        ]);
    }

    /** @param array<string, mixed> $data form (the submitted fields), result (the host agent's history_search reply or null), error and embed */
    public static function history_search_page(array $data): string
    {
        $result = is_array($data['result'] ?? null) ? $data['result'] : null;

        return self::render('ui/history-search', [
            'form' => is_array($data['form'] ?? null) ? $data['form'] : [],
            'embed' => !empty($data['embed']),
            'error' => is_string($data['error'] ?? null) ? $data['error'] : null,
            'result' => $result,
        ]);
    }

    /** @param array<string, mixed> $data */
    public static function attention_page(array $data): string
    {
        $result = is_array($data['result'] ?? null) ? $data['result'] : [];
        $plans = array_values(array_filter(is_array($result['plans'] ?? null) ? $result['plans'] : [], 'is_array'));

        return self::render('ui/attention', [
            'result' => $result,
            'needs' => array_values(array_filter($plans, static fn (array $plan): bool => !empty($plan['needs_action']))),
            'other' => array_values(array_filter($plans, static fn (array $plan): bool => empty($plan['needs_action']))),
            'loose' => array_values(array_filter(is_array($result['loose_ends'] ?? null) ? $result['loose_ends'] : [], 'is_array')),
            'all' => !empty($data['all']),
            'embed' => !empty($data['embed']),
            'csrfToken' => (string)($data['csrfToken'] ?? ''),
            'projectsHtml' => is_array($data['projects'] ?? null) ? self::project_status_html($data['projects']) : '',
        ]);
    }

    public const LOOSE_END_GROUPS = [
        'unfinished_on_open_plan' => 'Unfinished on an open plan',
        'no_task' => 'No task or plan',
        'waiting_without_wake' => 'Waiting with nothing to wake it',
        'handoff_not_started' => 'Handoff not picked up',
        'continue_without_launch' => 'Continue elsewhere, never launched',
    ];

    /** @param array<string, mixed> $data days (the submitted field), result (the host agent's loose_ends reply or null), error and embed */
    public static function loose_ends_page(array $data): string
    {
        $result = is_array($data['result'] ?? null) ? $data['result'] : null;
        $groups = array_fill_keys(array_keys(self::LOOSE_END_GROUPS), []);
        foreach (($result['ok'] ?? false) === true && is_array($result['items'] ?? null) ? $result['items'] : [] as $item) {
            if (is_array($item) && isset($groups[$item['case'] ?? ''])) {
                $groups[$item['case']][] = $item;
            }
        }

        return self::render('ui/loose-ends', [
            'days' => is_string($data['days'] ?? null) ? $data['days'] : '',
            'embed' => !empty($data['embed']),
            'error' => is_string($data['error'] ?? null) ? $data['error'] : null,
            'result' => $result,
            'groups' => $groups,
            'labels' => self::LOOSE_END_GROUPS,
        ]);
    }

    /** @param array<string, mixed> $data result (the host agent's project_status reply) and embed */
    public static function project_status_page(array $data): string
    {
        $result = is_array($data['result'] ?? null) ? $data['result'] : [];

        return self::render('ui/project-status', [
            'embed' => !empty($data['embed']),
            'stale' => ($result['cache']['stale'] ?? false) === true,
            'bodyHtml' => self::project_status_html($result),
        ]);
    }

    /**
     * The page body: a failure banner, or the stale list above one card per project. A failed page carries no counts,
     * and a count the host could not read stays an unknown dash, never a zero.
     *
     * @param array<string, mixed> $result the host agent's project_status reply
     */
    public static function project_status_html(array $result): string
    {
        if (($result['ok'] ?? false) !== true) {
            return self::render('ui/project-status-body', [
                'failed' => true,
                'message' => (string)($result['message'] ?? 'The host agent did not answer'),
                'cardsHtml' => '',
                'staleItems' => [],
                'updated' => null,
                'stale' => false,
            ]);
        }

        $projects = array_values(array_filter(is_array($result['projects'] ?? null) ? $result['projects'] : [], 'is_array'));
        $labels = [];
        $cardsHtml = '';

        foreach ($projects as $card) {
            $labels[(string)($card['key'] ?? '')] = (string)($card['label'] ?? $card['key'] ?? '');
            $cardsHtml .= self::render('ui/project-card', [
                'card' => $card,
                'anchor' => self::project_anchor((string)($card['key'] ?? '')),
                'countLabels' => self::COUNT_LABELS,
            ]);
        }

        $staleItems = [];

        foreach (is_array($result['stale_items'] ?? null) ? $result['stale_items'] : [] as $item) {
            if (is_array($item)) {
                $key = (string)($item['project'] ?? '');
                $staleItems[] = $item + ['kind_label' => self::STALE_KINDS[(string)($item['kind'] ?? '')] ?? 'Stale', 'project_label' => $labels[$key] ?? $key, 'anchor' => self::project_anchor($key)];
            }
        }

        $at = is_string($result['generated_at'] ?? null) ? strtotime($result['generated_at']) : false;

        return self::render('ui/project-status-body', [
            'failed' => false,
            'message' => '',
            'cardsHtml' => $cardsHtml,
            'staleItems' => $staleItems,
            'updated' => $at === false ? null : self::relative_time($at),
            'stale' => ($result['cache']['stale'] ?? false) === true,
        ]);
    }

    /**
     * One project's timeline, newest day first, each source named in `degraded` explained instead of shown as an empty day.
     *
     * @param array<string, mixed> $result the host agent's project_timeline reply
     */
    public static function project_timeline_html(array $result): string
    {
        $days = array_reverse(array_values(array_filter(is_array($result['days'] ?? null) ? $result['days'] : [], 'is_array')));
        $degraded = [];

        foreach (is_array($result['degraded'] ?? null) ? $result['degraded'] : [] as $source => $message) {
            $degraded[(string)$source] = (string)$message;
        }

        return self::render('ui/project-timeline', ['days' => $days, 'degraded' => $degraded]);
    }

    /** An element id for a project key; the key is operator config but still reaches an attribute, so it is reduced to id-safe characters. */
    private static function project_anchor(string $key): string
    {
        return 'ps-' . preg_replace('/[^A-Za-z0-9_-]/', '-', $key);
    }

    /**
     * The health checks, grouped by their section, for the dashboard's Health
     * fold. Rendered on demand by GET /status.php so a ~0.5 s agent check does
     * not delay the first paint.
     *
     * @param array<int, array{section?:string, label?:string, key?:string, ok?:bool, detail?:?string}> $checks
     */
    public static function health_html(array $checks): string
    {
        $groups = [];

        foreach ($checks as $check) {
            $groups[(string)($check['section'] ?? 'General')][] = $check;
        }

        return self::render('ui/health', ['checks' => $checks, 'groups' => $groups]);
    }

    /** @param array<int, array<string, mixed>> $archived */
    public static function archived_html(array $archived, string $csrfToken): string
    {
        if ($archived === []) {
            return self::render('ui/empty', ['title' => 'Nothing archived', 'text' => 'Finished sessions show up here.']);
        }

        $html = '';

        foreach ($archived as $a) {
            $agentId = (string)($a['agent'] ?? 'claude');
            $html .= self::render('ui/archived-row', [
                'agentSessionId' => (string)$a['agent_session_id'],
                'title' => (string)($a['title'] ?? $a['agent_session_id']),
                'cwd' => $a['cwd'] ?? null,
                'relativeTime' => self::relative_time((int)($a['last_activity'] ?? 0)),
                'agentId' => $agentId,
                'agentLabel' => (string)($a['agent_label'] ?? 'Claude Code'),
                'profile' => $a['profile'] ?? null,
                'csrfToken' => $csrfToken,
            ]);
        }

        return $html;
    }

    /**
     * The dashboard's "Dropped work" group: a Dibs task that was started and left, one row each. Empty unless the host
     * sent an ok list with at least one valid row; the host list is already compact, but every field is still escaped
     * and a row without an integer task_id is skipped.
     *
     * @param array<string, mixed> $listResult the host `list` reply
     */
    public static function dropped_html(array $listResult): string
    {
        $work = $listResult['dropped_work'] ?? null;

        if (!is_array($work) || ($work['ok'] ?? null) !== true || !is_array($work['items'] ?? null)) {
            return '';
        }

        $rows = [];

        foreach ($work['items'] as $item) {
            if (!is_array($item) || !is_int($item['task_id'] ?? null)) {
                continue;
            }

            $workdir = is_string($item['workdir'] ?? null) ? rtrim($item['workdir'], '/') : '';
            $git = is_array($item['git'] ?? null) ? $item['git'] : null;
            $parts = [];

            if ($git !== null) {
                is_string($git['branch'] ?? null) && $git['branch'] !== '' && $parts[] = $git['branch'];
                is_int($git['dirty'] ?? null) && $git['dirty'] > 0 && $parts[] = $git['dirty'] . ' dirty';
                is_int($git['unpushed'] ?? null) && $git['unpushed'] > 0 && $parts[] = $git['unpushed'] . ' unpushed';
            }

            $rows[] = [
                'id' => $item['task_id'],
                'title' => is_string($item['title'] ?? null) ? $item['title'] : '',
                'how' => is_string($item['how'] ?? null) ? $item['how'] : '',
                'dir' => $workdir === '' ? '' : basename($workdir),
                'git' => implode(' · ', $parts),
                'can_resume' => ($item['can_resume'] ?? false) === true,
            ];
        }

        return $rows === [] ? '' : self::render('ui/dropped', ['rows' => $rows]);
    }

    /**
     * @param array<string, mixed> $s
     * @param array<string, mixed> $resets
     */
    public static function card_html(array $s, string $csrfToken, array $resets = [], int $depth = 0, ?string $taskUrl = null): string
    {
        $name = (string)$s['name'];
        $title = (string)($s['title'] ?? $name);
        $agentId = (string)($s['agent'] ?? 'claude');
        $status = self::status_of($s);

        return self::render('ui/card', [
            'name' => $name,
            'title' => $title,
            'status' => $status,
            'agentId' => $agentId,
            'agentLabel' => (string)($s['agent_label'] ?? 'Claude Code'),
            'agentPill' => self::agent_pill($s),
            'profile' => $agentId === 'claude' ? self::profile_label($s['profile'] ?? null) : null,
            'runtime' => (string)($s['runtime'] ?? 'tmux'),
            'permissionMode' => is_string($s['current_mode'] ?? null) && $s['current_mode'] !== '' ? $s['current_mode'] : null,
            'writable' => ($s['runtime'] ?? null) === 'headless' && ($s['writable'] ?? null) !== false,
            'kind' => (string)($s['kind'] ?? 'user'),
            'conversationId' => $s['agent_session_id'] ?? null,
            'pendingWake' => is_array($s['pending_wake'] ?? null) ? $s['pending_wake'] : null,
            'parentSessionId' => $s['parent_session_id'] ?? null,
            'starred' => !empty($s['starred']),
            'pinned' => !empty($s['pinned']),
            'quotaOut' => (($s['quota_exhausted'] ?? null) === true),
            'workdir' => $s['workdir'] ?? null,
            'relativeTime' => self::relative_time((int)($s['activity'] ?? time())),
            'contextPct' => isset($s['context_used_percentage']) ? (int)round((float)$s['context_used_percentage']) : null,
            'worktree' => $s['git_worktree'] ?? null,
            'preview' => self::preview_text($s['last_message'] ?? null),
            'previewRole' => (string)($s['last_message']['role'] ?? ''),
            'blockedReason' => $status === 'blocked' ? (string)$s['blocked_reason'] : null,
            'promptContext' => (string)($s['prompt_context'] ?? ''),
            'promptOptions' => is_array($s['prompt_options'] ?? null) ? $s['prompt_options'] : [],
            'promptIsFolderTrust' => !empty($s['prompt_is_folder_trust']),
            'promptHasQuestions' => !empty($s['prompt_questions']),
            'csrfToken' => $csrfToken,
            'depth' => $depth,
            'launchedBy' => $depth > 0 ? (string)$s['launched_by'] : null,
            'waiting' => self::waiting_of($s),
            'tags' => is_array($s['tags'] ?? null) ? $s['tags'] : [],
            'flowHtml' => self::flow_band_html($s, $csrfToken, 'card', $resets),
            'inbox' => self::inbox_card($s, $taskUrl),
        ]);
    }

    /**
     * What the card shows from the host's inbox annotation, or null for a row without one (an older host),
     * which then renders exactly as before.
     *
     * @param array<string, mixed> $s
     * @return array<string, mixed>|null
     */
    private static function inbox_card(array $s, ?string $taskUrl): ?array
    {
        if (!is_array($s['inbox'] ?? null)) {
            return null;
        }

        $inbox = $s['inbox'];
        $record = is_array($s['record'] ?? null) ? $s['record'] : [];
        $value = static fn (string $field): mixed => is_array($record[$field] ?? null) ? ($record[$field]['value'] ?? null) : null;
        $project = is_array($inbox['project'] ?? null) ? $inbox['project'] : [];
        $key = (string)($project['key'] ?? 'other');
        $bucket = (string)($inbox['bucket'] ?? 'idle');
        $since = is_numeric($inbox['since'] ?? null) ? (int)$inbox['since'] : null;
        $now = trim((string)($value('now') ?? ''));
        $state = trim((string)($value('state') ?? ''));
        $dibs = is_array($s['dibs_card'] ?? null) ? $s['dibs_card'] : null;
        $task = is_numeric($dibs['issueId'] ?? null) ? (int)$dibs['issueId'] : (is_numeric($value('task')) ? (int)$value('task') : null);
        $commit = is_array($value('last_commit')) ? $value('last_commit') : null;
        $test = is_array($value('last_test')) ? $value('last_test') : null;
        $names = ['goal' => 'goal', 'state' => 'status line', 'now' => 'now', 'decided' => 'decisions', 'last_commit' => 'commit', 'last_test' => 'tests', 'asks' => 'open questions'];
        $changes = [];

        foreach (is_array($inbox['changes'] ?? null) ? $inbox['changes'] : [] as $field) {
            if (is_string($field) && isset($names[$field])) {
                $changes[] = $names[$field];
            }
        }

        return [
            'bucket' => $bucket,
            'since' => $since,
            'activity' => (int)($s['activity'] ?? 0),
            'projectKey' => $key,
            'projectLabel' => (string)($project['label'] ?? $key),
            'color' => \HostAgent\Services\InboxService::project_color($key),
            'unread' => !empty($inbox['unread']),
            'changes' => $changes,
            'stateLine' => $now !== '' ? $now : ($state !== '' && self::status_of($s) !== 'working' ? $state : null),
            'task' => $task,
            'dibs' => $dibs,
            'taskHref' => $task !== null && $taskUrl !== null ? str_replace('{id}', (string)$task, $taskUrl) : null,
            'commitSha' => $commit !== null && is_string($commit['sha'] ?? null) ? substr($commit['sha'], 0, 7) : null,
            'commitSubject' => $commit !== null && is_string($commit['subject'] ?? null) ? $commit['subject'] : '',
            'testOk' => $test !== null ? !empty($test['ok']) : null,
            'needsYou' => self::is_needs_bucket($bucket),
            'otherKinds' => self::other_kind_chips($inbox),
            'waiting' => self::is_needs_bucket($bucket) && $since !== null ? self::duration(time() - $since) : null,
            'blocks' => (int)($inbox['blocks'] ?? 0),
        ];
    }

    private static function is_needs_bucket(string $bucket): bool
    {
        return in_array($bucket, ['needs_prompt', 'needs_run', 'needs_review', 'needs_decide'], true);
    }

    /**
     * "Run (2)" for each kind of wait still open besides the one the card is grouped under. A kind known only
     * from the Status line has no item of its own and counts as one.
     *
     * @param array<string, mixed> $inbox
     * @return list<string>
     */
    private static function other_kind_chips(array $inbox): array
    {
        $waits = is_array($inbox['waits'] ?? null) ? $inbox['waits'] : [];
        $others = is_array($inbox['other_kinds'] ?? null) ? $inbox['other_kinds'] : [];
        $chips = [];

        foreach (['run' => 'Run', 'review' => 'Review', 'decide' => 'Decide'] as $kind => $label) {
            if (in_array($kind, $others, true)) {
                $count = count(array_filter($waits, static fn (mixed $wait): bool => is_array($wait) && ($wait['kind'] ?? null) === $kind));
                $chips[] = $label . ' (' . max(1, $count) . ')';
            }
        }

        return $chips;
    }

    /** "5 min", "2 h", "3 d": coarse on purpose, the card is polled and re-rendered anyway. */
    private static function duration(int $seconds): string
    {
        return match (true) {
            $seconds < 60 => 'under 1 min',
            $seconds < 3600 => intdiv($seconds, 60) . ' min',
            $seconds < 86400 => intdiv($seconds, 3600) . ' h',
            default => intdiv($seconds, 86400) . ' d',
        };
    }

    /**
     * The agent pill also names the model and reasoning level the session is
     * actually on ("Claude Code · Sonnet · high") when the agent reports
     * them; a card otherwise only showed the agent and account.
     *
     * @param array<string, mixed> $s a session row or detail
     */
    public static function agent_pill(array $s): string
    {
        $parts = [(string)($s['agent_label'] ?? 'Claude Code')];
        $model = self::pill_model($s);

        if ($model !== null) {
            $parts[] = $model;
        }

        $effort = is_string($s['current_effort'] ?? null) ? trim($s['current_effort']) : '';

        if ($effort !== '') {
            $parts[] = $effort;
        }

        return implode(' · ', $parts);
    }

    /** @param array<string, mixed> $s */
    private static function pill_model(array $s): ?string
    {
        $model = is_string($s['current_model'] ?? null) ? $s['current_model'] : '';

        if ($model === '') {
            $model = is_string($s['current_antigravity_model'] ?? null) ? $s['current_antigravity_model'] : '';
        }

        if ($model === '') {
            return null;
        }

        if ((string)($s['agent'] ?? 'claude') === 'claude') {
            $labels = is_array($s['model_labels'] ?? null) ? $s['model_labels'] : [];
            $label = $labels[$model] ?? null;

            return is_string($label) && $label !== '' ? $label : ucfirst($model);
        }

        return $model;
    }

    /** @param array<string, mixed> $s */
    private static function status_of(array $s): string
    {
        if (!empty($s['blocked_reason'])) {
            return 'blocked';
        }

        return !empty($s['working']) || ($s['status'] ?? '') === 'working' ? 'working' : 'idle';
    }

    /** First text or agent-message block of the newest message, shortened. */
    private static function preview_text(mixed $entry): string
    {
        if (!is_array($entry)) {
            return '';
        }

        foreach ($entry['blocks'] ?? [] as $block) {
            if (in_array($block['kind'] ?? '', ['text', 'agent_message'], true) && trim((string)($block['text'] ?? '')) !== '') {
                // Agents answer in Markdown; a plain-text preview reads better without its markers.
                $text = trim((string)preg_replace('/\s+/', ' ', str_replace(['**', '`'], '', (string)$block['text'])));

                return mb_strlen($text) > self::PREVIEW_CHARS ? mb_substr($text, 0, self::PREVIEW_CHARS) . '…' : $text;
            }
        }

        return '';
    }
}
