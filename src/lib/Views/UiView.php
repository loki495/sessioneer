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

    /**
     * @param array<int, array<string, mixed>> $sessions
     * @return array{total:int, blocked:int, working:int, idle:int}
     */
    public static function counts(array $sessions): array
    {
        $counts = ['total' => count($sessions), 'blocked' => 0, 'working' => 0, 'idle' => 0];

        foreach ($sessions as $s) {
            $status = self::status_of($s);
            $counts[$status]++;
        }

        return $counts;
    }

    /**
     * @param array<int, array<string, mixed>> $sessions
     * @param array<string, mixed> $resets
     */
    public static function sessions_html(array $sessions, string $csrfToken, array $resets = []): string
    {
        if ($sessions === []) {
            return self::render('ui/empty', ['title' => 'No sessions yet', 'text' => 'Start one with the + button.']);
        }

        $html = '';

        foreach (self::nested($sessions) as [$s, $depth]) {
            $html .= self::card_html($s, $csrfToken, $resets, $depth);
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
            ]);
        }

        return self::render('ui/wake-list', ['rowsHtml' => $rows, 'truncated' => $truncated]);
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
     * @param array<string, mixed> $s
     * @param array<string, mixed> $resets
     */
    public static function card_html(array $s, string $csrfToken, array $resets = [], int $depth = 0): string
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
            'kind' => (string)($s['kind'] ?? 'user'),
            'conversationId' => $s['agent_session_id'] ?? null,
            'pendingWake' => is_array($s['pending_wake'] ?? null) ? $s['pending_wake'] : null,
            'parentSessionId' => $s['parent_session_id'] ?? null,
            'starred' => !empty($s['starred']),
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
        ]);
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
