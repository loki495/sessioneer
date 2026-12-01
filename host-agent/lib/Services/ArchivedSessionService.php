<?php

declare(strict_types=1);

namespace HostAgent\Services;

use HostAgent\Stores\SidecarStore;
use HostAgent\Runtimes\RuntimeType;

/**
 * Archived/dormant session listing and dashboard-wide transcript search.
 * Split out of SessionService.php - depends on core SessionService (list_all_sessions,
 * title_cascade) but nothing else. Methods/bodies moved verbatim, no
 * behavior changes.
 */
class ArchivedSessionService
{
    /**
     * Every known transcript NOT in $excludeAgentSessionIds (the
     * currently-tracked sessions already shown in the main list) - the
     * dormant/archived half of the unify-claude-sessions plan's dashboard
     * segmentation. Sorted most-recently-active first (the file's own
     * mtime - the simplest available proxy for "last touched" without
     * re-parsing a potentially huge transcript).
     *
     * @param string[] $excludeAgentSessionIds
     * @return array<int, array{agent_session_id:string, cwd:?string, title:string, last_activity:int, profile?:?string}>
     */
    public static function list_archived_sessions(array $excludeAgentSessionIds): array
    {
        $exclude = array_flip($excludeAgentSessionIds);
        $archived = [];

        foreach (Config::claude_profiles_to_scan() as $profile) {
            foreach (TranscriptService::list_all_transcripts($profile) as $t) {
                if (isset($exclude[$t['agent_session_id']])) {
                    continue;
                }

                $archived[] = [
                    'agent_session_id' => $t['agent_session_id'],
                    'cwd' => $t['cwd'],
                    'title' => SessionService::title_cascade($t['ai_title'], null, $t['cwd'], $t['agent_session_id']),
                    'last_activity' => $t['last_activity'],
                    'agent' => 'claude',
                    'agent_label' => 'Claude Code',
                    // Which account this dormant session belongs to -
                    // null for the default account, so
                    // resuming/opening it later can pass the right profile
                    // back through (see Sessions.php's archived_* dispatch
                    // cases). Every other agent's archived entries below
                    // have no such concept and never set this key.
                    'profile' => $profile,
                ];
            }
        }

        foreach (AntigravityTranscriptService::list_all_transcripts() as $t) {
            if (isset($exclude[$t['agent_session_id']])) {
                continue;
            }

            $archived[] = [
                'agent_session_id' => $t['agent_session_id'],
                'cwd' => $t['cwd'],
                'title' => SessionService::title_cascade(null, null, $t['cwd'], $t['agent_session_id']),
                'last_activity' => $t['last_activity'],
                'agent' => $t['agent'] ?? 'antigravity',
                'agent_label' => 'Antigravity',
            ];
        }

        // OpenCode archived sessions: every session in opencode.db not
        // currently tracked (i.e. dormant), from BOTH storage generations
        // (2.x moved new sessions to session_v2/session_message - reading
        // only the legacy `session` table hid every session created after
        // the upgrade). Title comes from the session row directly (see
        // OpenCodeTranscriptService::find_session_title), not a
        // transcript-file ai-title.
        foreach (OpenCodeTranscriptService::list_all_transcripts() as $t) {
            $id = $t['session_id'];

            if (isset($exclude[$id])) {
                continue;
            }

            $archived[] = [
                'agent_session_id' => $id,
                'cwd' => is_string($t['cwd'] ?? null) ? $t['cwd'] : null,
                'title' => is_string($t['title'] ?? null) && trim($t['title']) !== '' ? $t['title'] : $id,
                'last_activity' => $t['last_activity'],
                'agent' => 'opencode',
                'agent_label' => 'OpenCode',
            ];
        }

        // Codex threads live in app-server's durable catalog rather than a
        // local transcript directory. Include both dormant non-archived
        // threads (those outside Sessioneer's active window) and explicitly archived
        // threads; the tracked-id exclusion keeps recent rows in one section.
        foreach ([false, true] as $nativeArchived) {
            $catalog = CodexTranscriptService::list_threads($nativeArchived, null, true);
            if (($catalog['ok'] ?? false) !== true) continue;

            foreach (($catalog['threads'] ?? []) as $thread) {
                $id = is_string($thread['id'] ?? null) ? $thread['id'] : null;
                if ($id === null || isset($exclude[$id])) continue;

                $cwd = is_string($thread['cwd'] ?? null) && $thread['cwd'] !== '' ? $thread['cwd'] : null;
                $nativeTitle = is_string($thread['name'] ?? null) && trim($thread['name']) !== ''
                    ? $thread['name']
                    : (is_string($thread['preview'] ?? null) ? $thread['preview'] : null);
                $archived[] = [
                    'agent_session_id' => $id,
                    'cwd' => $cwd,
                    'title' => SessionService::title_cascade($nativeTitle, null, $cwd, $id),
                    'last_activity' => (int)($thread['updatedAt'] ?? $thread['createdAt'] ?? 0),
                    'agent' => 'codex',
                    'agent_label' => 'Codex',
                ];
            }
        }

        // app-server may omit a freshly thread/archive'd rollout from both
        // list partitions. Merge Codex's durable archive directory as the
        // authoritative fallback, de-duplicating catalog rows by thread id.
        $knownIds = array_flip(array_column($archived, 'agent_session_id'));
        foreach (CodexTranscriptService::list_archived_rollouts() as $thread) {
            $id = $thread['id'];
            if (isset($exclude[$id]) || isset($knownIds[$id])) continue;
            $cwd = is_string($thread['cwd'] ?? null) && $thread['cwd'] !== '' ? $thread['cwd'] : null;
            $archived[] = [
                'agent_session_id' => $id,
                'cwd' => $cwd,
                'title' => SessionService::title_cascade(null, null, $cwd, $id),
                'last_activity' => (int)($thread['updatedAt'] ?? $thread['createdAt'] ?? 0),
                'agent' => 'codex',
                'agent_label' => 'Codex',
            ];
            $knownIds[$id] = true;
        }

        usort($archived, fn(array $a, array $b) => $b['last_activity'] <=> $a['last_activity']);

        return $archived;
    }

    /**
     * The dispatcher-facing wrapper around list_archived_sessions() - an
     * on-demand action, called when the user opens the dashboard's
     * archived-sessions panel and again for each page or filter change. The
     * exclude set is computed by re-running list_all_sessions(), and the
     * resulting rows are cached for a few seconds so paging and typing do not
     * re-run the transcript scans.
     *
     * Options: limit (null returns every row), offset, agent, profile and q
     * (title, folder or conversation id). The reply always carries the total,
     * has_more and the agent/profile facets the filter selects need.
     *
     * @param array{limit?:?int, offset?:?int, agent?:?string, profile?:?string, q?:?string} $options
     * @return array{archived: array<int, array<string, mixed>>, total:int, offset:int, has_more:bool, facets:array{agents:array<string,string>, profiles:array<string,string>}}
     */
    public static function list_archived_dashboard(array $options = []): array
    {
        $trackedIds = self::tracked_session_ids();
        // The rows depend on which sessions are live, so the cache key does
        // too: a session that starts or stops is a miss, not a stale list.
        // The rows come from several local stores, so the key names them as
        // well as the tracked ids: a fixture with another HOME_ROOT (or a
        // second OpenCode database) is a miss, never another install's list.
        $roots = [
            Config::home_root(),
            Config::opencode_db_path(),
            (string)getenv('CODEX_HOME'),
        ];

        foreach (Config::claude_profiles_to_scan() as $profile) {
            $roots[] = TranscriptService::projects_signature($profile);
        }

        $roots[] = implode(',', $trackedIds);
        $cacheKey = 'archived-' . substr(sha1(implode('|', $roots)), 0, 16);
        $rows = \HostAgent\Stores\JsonCacheStore::read($cacheKey, 20);

        if (!is_array($rows)) {
            $rows = self::list_archived_sessions($trackedIds);
            \HostAgent\Stores\JsonCacheStore::write($cacheKey, $rows);
        }

        return self::page_archived($rows, $options);
    }

    /**
     * Every conversation that is live right now, so the archived list can
     * exclude it: tracked sessions, bare hand-started processes, and a
     * headless session's current conversation.
     *
     * @return array<int, string>
     */
    private static function tracked_session_ids(): array
    {
        $trackedIds = [];

        foreach (SessionService::list_all_sessions()['sessions'] as $s) {
            if (is_string($s['agent_session_id'] ?? null)) {
                $trackedIds[] = $s['agent_session_id'];
            }
        }

        // A bare (untracked) claude process - e.g.
        // one typed by hand directly in a terminal, no tmux involved at
        // all - is just as "not dormant" as a tracked one, but was never
        // excluded here; see BareProcessService::live_bare_agent_session_
        // ids()'s own docblock for the full incident and reasoning.
        $trackedIds = array_merge($trackedIds, BareProcessService::live_bare_agent_session_ids());

        // A headless session's conversation is just as live as a tracked tmux
        // one. For OpenCode/Codex the sidecar's id is the session ref itself;
        // for headless Claude it is the CURRENT conversation id, which is not.
        foreach (SidecarStore::list_runtime_sidecars(RuntimeType::HEADLESS) as $row) {
            if (is_string($row['agent_session_id'] ?? null) && $row['agent_session_id'] !== '') {
                $trackedIds[] = $row['agent_session_id'];
            }
        }

        sort($trackedIds);

        return $trackedIds;
    }

    /**
     * Filters and pages the cached rows.
     *
     * @param array<int, array<string, mixed>> $rows
     * @param array{limit?:?int, offset?:?int, agent?:?string, profile?:?string, q?:?string} $options
     * @return array{archived: array<int, array<string, mixed>>, total:int, offset:int, has_more:bool, facets:array{agents:array<string,string>, profiles:array<string,string>}}
     */
    private static function page_archived(array $rows, array $options): array
    {
        $agent = is_string($options['agent'] ?? null) ? strtolower(trim($options['agent'])) : '';
        $profile = is_string($options['profile'] ?? null) ? strtolower(trim($options['profile'])) : '';
        $query = is_string($options['q'] ?? null) ? mb_strtolower(trim($options['q'])) : '';

        $facets = ['agents' => [], 'profiles' => []];

        foreach ($rows as $row) {
            $agentId = (string)($row['agent'] ?? 'claude');
            $facets['agents'][$agentId] = (string)($row['agent_label'] ?? $agentId);
            $label = self::row_profile_label($row);

            if ($label !== '') {
                $facets['profiles'][strtolower($label)] = $label;
            }
        }

        ksort($facets['agents']);
        ksort($facets['profiles']);

        $filtered = array_values(array_filter($rows, static function (array $row) use ($agent, $profile, $query): bool {
            if ($agent !== '' && (string)($row['agent'] ?? 'claude') !== $agent) {
                return false;
            }

            if ($profile !== '' && strtolower(self::row_profile_label($row)) !== $profile) {
                return false;
            }

            if ($query !== '') {
                $haystack = mb_strtolower(implode(' ', [
                    (string)($row['title'] ?? ''),
                    (string)($row['cwd'] ?? ''),
                    (string)($row['agent_session_id'] ?? ''),
                ]));

                if (!str_contains($haystack, $query)) {
                    return false;
                }
            }

            return true;
        }));

        $total = count($filtered);
        $offset = max(0, (int)($options['offset'] ?? 0));
        $limit = isset($options['limit']) ? max(1, min(500, (int)$options['limit'])) : null;
        $page = $limit === null ? array_slice($filtered, $offset) : array_slice($filtered, $offset, $limit);

        return [
            'archived' => $page,
            'total' => $total,
            'offset' => $offset,
            'has_more' => $limit !== null && $offset + count($page) < $total,
            'facets' => $facets,
        ];
    }

    /**
     * The account label the row shows: Claude's stored profile with the
     * default account labelled Personal, empty for an agent without accounts.
     *
     * @param array<string, mixed> $row
     */
    private static function row_profile_label(array $row): string
    {
        if ((string)($row['agent'] ?? 'claude') !== 'claude') {
            return '';
        }

        $profile = $row['profile'] ?? null;

        return is_string($profile) && $profile !== '' ? ucfirst($profile) : 'Personal';
    }

    /**
     * Dashboard-wide content search - unlike the archived list's own
     * client-side title/name filter (index.js's filterArchivedRows(),
     * which only ever matches what's already rendered in a row), this
     * greps every known transcript's real message content, live and
     * archived alike, server-side. On-demand only (the dashboard's own
     * search box, debounced client-side - never part of the regular poll),
     * same "expensive, user-triggered, not periodic" reasoning as
     * list_archived_dashboard() above.
     *
     * A result's own agent_session_id doubling as a currently-live tmux
     * session name is what tells the caller which page to link to
     * (session.php vs archived_session.php) - same live-vs-archived
     * reconciliation list_archived_dashboard() already does, reused here
     * rather than a second tracked-session scan.
     *
     * @return array{ok:bool, results:array<int, array{agent_session_id:string, session_name:?string, title:string, cwd:?string, last_activity:int, matches:array<int, array{line:int, snippet:string, role:?string, kind:string}>}>}
     */
    public static function search_transcripts(string $query, int $maxSessions, int $maxMatchesPerSession): array
    {
        if (trim($query) === '') {
            return ['ok' => true, 'results' => []];
        }

        $liveNamesByClaudeId = [];

        foreach (SessionService::list_all_sessions()['sessions'] as $s) {
            if (is_string($s['agent_session_id'] ?? null)) {
                $liveNamesByClaudeId[$s['agent_session_id']] = $s['name'];
            }
        }

        // Merge headless sessions into the live-name map too.
        foreach (SidecarStore::list_runtime_sidecars(RuntimeType::HEADLESS) as $row) {
            if (is_string($row['session_name'] ?? null)) {
                $liveNamesByClaudeId[$row['session_name']] = $row['session_name'];

                // Headless Claude: the transcript is keyed by the conversation
                // id, not the session ref.
                if (is_string($row['agent_session_id'] ?? null) && $row['agent_session_id'] !== '') {
                    $liveNamesByClaudeId[$row['agent_session_id']] = $row['session_name'];
                }
            }
        }

        $results = [];

        // Claude Code transcripts (JSONL files) - every configured profile,
        // same dedup as list_archived_sessions() above.
        $transcripts = [];

        foreach (Config::claude_profiles_to_scan() as $profile) {
            foreach (TranscriptService::list_all_transcripts($profile) as $t) {
                $transcripts[] = $t + ['profile' => $profile];
            }
        }

        // Id hits first so the result cap never drops the session whose id was typed.
        usort($transcripts, fn(array $a, array $b) => [self::id_match($b['agent_session_id'], $query) !== [], $b['last_activity']]
            <=> [self::id_match($a['agent_session_id'], $query) !== [], $a['last_activity']]);

        foreach ($transcripts as $t) {
            $matches = self::id_match($t['agent_session_id'], $query)
                ?: TranscriptService::search_transcript_file($t['path'], $query, max(1, $maxMatchesPerSession));

            if ($matches === []) {
                continue;
            }

            $results[] = [
                'agent_session_id' => $t['agent_session_id'],
                'session_name' => $liveNamesByClaudeId[$t['agent_session_id']] ?? null,
                'title' => SessionService::title_cascade($t['ai_title'], null, $t['cwd'], $t['agent_session_id']),
                'cwd' => $t['cwd'],
                'last_activity' => $t['last_activity'],
                'matches' => $matches,
                'profile' => $t['profile'],
            ];

            if (count($results) >= $maxSessions) {
                break;
            }
        }

        // OpenCode transcripts (opencode.db).
        if (count($results) < $maxSessions) {
            $ocTranscripts = OpenCodeTranscriptService::list_all_transcripts();

            foreach ($ocTranscripts as $t) {
                $matches = self::id_match($t['session_id'], $query)
                    ?: OpenCodeTranscriptService::search_transcript($t['session_id'], $query, max(1, $maxMatchesPerSession));

                if ($matches === []) {
                    continue;
                }

                $results[] = [
                    'agent_session_id' => $t['session_id'],
                    'session_name' => $liveNamesByClaudeId[$t['session_id']] ?? null,
                    'title' => SessionService::title_cascade($t['title'], null, $t['cwd'], $t['session_id']),
                    'cwd' => $t['cwd'],
                    'last_activity' => $t['last_activity'],
                    'matches' => $matches,
                ];

                if (count($results) >= $maxSessions) {
                    break;
                }
            }
        }

        return ['ok' => true, 'results' => $results];
    }

    /**
     * A conversation id (or part of one) typed into search finds that session even
     * though the id is not in the transcript text.
     *
     * @return array<int, array{line:int, snippet:string, role:?string, kind:string}>
     */
    private static function id_match(string $conversationId, string $query): array
    {
        $q = trim($query);

        return strlen($q) >= 4 && stripos($conversationId, $q) !== false
            ? [['line' => 1, 'snippet' => $conversationId, 'role' => null, 'kind' => 'id']]
            : [];
    }

    /**
     * Per-session content search for a currently-live (tracked) session -
     * resolves $name to its agent_session_id via the sidecar, same
     * lookup session_history() already does, then defers to
     * transcript_search_for_claude_session() below.
     *
     * @return array{ok:bool, matches?:array<int, array>, message?:string}
     */
    public static function session_transcript_search(string $name, string $query, int $maxMatches): array
    {
        $sidecar = SidecarStore::read_sidecar($name);
        $agentSessionId = $sidecar['agent_session_id'] ?? null;

        if (!is_string($agentSessionId)) {
            return ['ok' => false, 'message' => 'No transcript recorded for this session'];
        }

        return self::transcript_search_for_claude_session($agentSessionId, $query, $maxMatches, is_string($sidecar['profile'] ?? null) ? $sidecar['profile'] : null);
    }

    /**
     * The archived-session-view counterpart to session_transcript_search()
     * above - same search, keyed straight by $agentSessionId with no
     * sidecar/tmux-name lookup, same reasoning as archived_session_history().
     *
     * @return array{ok:bool, matches?:array<int, array>, message?:string}
     */
    public static function archived_session_transcript_search(string $agentSessionId, string $query, int $maxMatches, ?string $profile = null): array
    {
        return self::transcript_search_for_claude_session($agentSessionId, $query, $maxMatches, $profile);
    }

    /**
     * Shared by session_transcript_search()/archived_session_transcript_search() -
     * both just want transcript matches once they know which agent_session_id
     * to search, same split as SessionDetailService::
     * transcript_page_for_claude_session() uses for paging.
     *
     * @return array{ok:bool, matches?:array<int, array>, message?:string}
     */
    private static function transcript_search_for_claude_session(string $agentSessionId, string $query, int $maxMatches, ?string $profile = null): array
    {
        $path = TranscriptRouter::find_transcript_path($agentSessionId, $profile);

        if ($path === null) {
            return ['ok' => false, 'message' => 'Transcript file not found'];
        }

        if (TranscriptRouter::is_opencode_path($path)) {
            return ['ok' => true, 'matches' => OpenCodeTranscriptService::search_transcript($agentSessionId, $query, max(1, min($maxMatches, 100)))];
        }

        return ['ok' => true, 'matches' => TranscriptService::search_transcript_file($path, $query, max(1, min($maxMatches, 100)))];
    }
}
