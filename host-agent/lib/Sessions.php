<?php
declare(strict_types=1);

/**
 * All logic here runs natively on the host (invoked by systemd per
 * connection, see host-agent/agent.php) - never inside the Docker
 * container. That matters: tmux auto-starts a server as a child of
 * whichever process first talks to an unstarted socket, so the process
 * issuing tmux commands must always be a genuine host process. If the
 * container issued these calls directly, an accidental auto-started
 * server would run inside the container's own namespace and any spawned
 * claude process would be unreachable from the host.
 */

require_once __DIR__ . '/../../vendor/autoload.php';

use HostAgent\Services\Config;
use HostAgent\Services\GitBranchService;
use HostAgent\Services\SessionService;
use HostAgent\Services\SessionWakeService;
use HostAgent\Services\PromptInteractionService;
use HostAgent\Services\PlanFileService;
use HostAgent\Services\LocalFileService;
use HostAgent\Services\SessionLifecycleService;
use HostAgent\Services\SessionRuntimeSwitchService;
use HostAgent\Services\ArchivedSessionService;
use HostAgent\Services\SessionDetailService;
use HostAgent\Services\OpenCodeTranscriptService;
use HostAgent\Services\TranscriptRouter;
use HostAgent\Services\BareProcessService;
use HostAgent\Services\HookService;
use HostAgent\Services\CodexHookService;
use HostAgent\Services\CodexTranscriptService;
use HostAgent\Services\UploadService;
use HostAgent\Services\QuotaService;
use HostAgent\Services\ParentNotifyService;
use HostAgent\Stores\SidecarStore;
use HostAgent\Stores\SessionLinkStore;
use HostAgent\Stores\SessionStatusStore;
use HostAgent\Stores\GlobalStateStore;
use HostAgent\Runtimes\RuntimeRegistry;
use HostAgent\Runtimes\RuntimeType;
use HostAgent\Runtimes\ClaudeHeadlessRuntime;
use HostAgent\Runtimes\OllamaHeadlessRuntime;
use HostAgent\Runtimes\OpenCodeServeClient;
use HostAgent\Agents\AgentRegistry;
use HostAgent\Launch\LaunchService;
use HostAgent\Launch\SessionControl;
use HostAgent\Services\InboxService;

/**
 * @return array
 */
function dispatch_action(array $request): array
{
    $action = $request['action'] ?? '';

    if ($action === 'tags_set') {
        $name = SessionControl::resolve(is_string($request['session'] ?? null) ? $request['session'] : '');
        if ($name === null) return ['ok' => false, 'error' => 'Session not found'];
        try {
            $tags = \HostAgent\Services\TagService::parse($request['tags'] ?? null);
            $tags = SidecarStore::edit_tags($name, (string)($request['mode'] ?? ''), $tags);
            return ['ok' => true, 'tags' => $tags];
        } catch (\InvalidArgumentException $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }
    if ($action === 'launch_whoami') {
        $name = SessionControl::resolve(is_string($request['session'] ?? null) ? $request['session'] : '');
        if ($name === null) return ['ok' => false, 'error' => 'Session not found'];
        $sidecar = SidecarStore::read_sidecar($name);
        return ['ok' => true, 'name' => $name, 'conversation_id' => $sidecar['agent_session_id'] ?? null, 'tags' => $sidecar['tags'] ?? []];
    }
    if (in_array($action, ['launch', 'create'], true)) {
        try {
            $tags = \HostAgent\Services\TagService::parse($request['tags'] ?? [], is_string($request['tags'] ?? null));
            \HostAgent\Services\TagService::apply([], 'set', $tags);
        } catch (\InvalidArgumentException $e) {
            return ['ok' => false, 'error' => $e->getMessage(), 'message' => $e->getMessage()];
        }
        // 'quick prompt' exempts a session from the archive guard; QuickPromptService sets it through SidecarStore.
        if (in_array($request['launcher'] ?? null, ['mcp', 'quick prompt'], true)) {
            unset($request['launcher'], $request['launcher_id']);
        }
        $result = sessioneer_dispatch_action($request);
        if (($result['ok'] ?? false) && is_string($result['name'] ?? null)) {
            $name = $result['name'];
            if ($action === 'create') {
                sessioneer_record_dashboard_launch($name);
            }
            try {
                $result['tags'] = $tags === []
                    ? (SidecarStore::read_sidecar($name)['tags'] ?? [])
                    : SidecarStore::edit_tags($name, 'add', $tags);
            } catch (\InvalidArgumentException $e) {
                $result['tags'] = SidecarStore::read_sidecar($name)['tags'] ?? [];
                $result['tags_error'] = $e->getMessage();
            }
        }
        return $result;
    }

    if ($action === 'rename_session') {
        return sessioneer_rename_session((string)($request['session'] ?? ''), (string)($request['title'] ?? ''));
    }

    if ($action === 'star_session') {
        $session = (string)($request['session'] ?? '');

        return $session !== '' && SidecarStore::set_starred($session, (bool)($request['starred'] ?? false))
            ? ['ok' => true, 'starred' => (bool)($request['starred'] ?? false)]
            : ['ok' => false, 'message' => 'Session not found'];
    }

    if ($action === 'pin_session') {
        $session = (string)($request['session'] ?? '');

        return $session !== '' && SidecarStore::set_pinned($session, (bool)($request['pinned'] ?? false))
            ? ['ok' => true, 'pinned' => (bool)($request['pinned'] ?? false)]
            : ['ok' => false, 'message' => 'Session not found'];
    }

    if ($action === 'waiting_on_set') {
        return sessioneer_waiting_on_set((string)($request['session'] ?? ''), $request['targets'] ?? null);
    }

    $result = sessioneer_dispatch_action($request);

    if ($action === 'resume' && ($result['ok'] ?? false) === true && is_string($result['name'] ?? null)) {
        sessioneer_record_dashboard_launch($result['name']);
    }

    if (in_array($action, ['list', 'launch_list', 'launch_peers', 'launch_spawned'], true)) {
        $key = $action === 'launch_peers' ? 'peers' : 'sessions';
        $result = sessioneer_with_tags($result, $key, is_array($request['tag_filter'] ?? null) ? $request['tag_filter'] : []);
    }
    if ($action === 'session_detail' || ($action === 'launch_show' && !isset($result['ledger']))) {
        $name = $action === 'session_detail' ? (string)($request['session'] ?? '') : (string)($result['name'] ?? '');
        $result['tags'] = SidecarStore::read_sidecar($name)['tags'] ?? [];
        $result['task_id'] = SidecarStore::read_sidecar($name)['task_id'] ?? null;
    }

    if ($action === 'list') {
        $result = sessioneer_with_flow(sessioneer_with_stars(sessioneer_with_hierarchy($result)));
        // A failed tmux listing leaves terminal sessions out; observing then would delete their wait times.
        $result = sessioneer_with_inbox($result, ($request['tag_filter'] ?? []) === [] && ($result['listing_ok'] ?? true) === true);
        unset($result['listing_ok']);
    }

    if ($action === 'session_detail') {
        $result['spawned_by'] = SidecarStore::read_sidecar((string)($request['session'] ?? ''))['spawned_by'] ?? null;
        $result = sessioneer_with_detail_hierarchy($result, (string)($request['session'] ?? ''));
        $result = sessioneer_with_detail_extras($result, (string)($request['session'] ?? ''));
        $result = sessioneer_with_flow($result);
        $result = InboxService::annotate_detail($result, (string)($request['session'] ?? ''));
    }

    return in_array($action, ['list', 'session_detail'], true) ? sessioneer_with_custom_titles($result, (string)($request['session'] ?? '')) : $result;
}

/**
 * Adds each row's tags under $key and keeps only the rows that carry every tag of $filter.
 *
 * @param array<string, mixed> $result
 * @param list<string> $filter
 * @return array<string, mixed>
 */
function sessioneer_with_tags(array $result, string $key, array $filter): array
{
    if (isset($result[$key]) && is_array($result[$key])) {
        $tagsBySession = SidecarStore::tags_by_session();
        $tasksBySession = SidecarStore::tasks_by_session();
        foreach ($result[$key] as &$row) {
            $row['tags'] = $tagsBySession[(string)($row['name'] ?? '')] ?? [];
            $row['task_id'] = $tasksBySession[(string)($row['name'] ?? '')] ?? null;
        }
        unset($row);
        $result[$key] = array_values(array_filter($result[$key], static fn ($row) => array_diff($filter, $row['tags']) === []));
    }

    return $result;
}

/**
 * The unfiltered `list` rows exactly as the dashboard builds them, before annotation: the digest and the Away
 * snapshot annotate them without observing wait times.
 *
 * @return list<array<string, mixed>>
 */
function sessioneer_digest_listing(): array
{
    $result = sessioneer_with_tags(sessioneer_dispatch_action(['action' => 'list']), 'sessions', []);
    $result = sessioneer_with_custom_titles(sessioneer_with_flow(sessioneer_with_stars(sessioneer_with_hierarchy($result))));

    return is_array($result['sessions'] ?? null) ? array_values($result['sessions']) : [];
}

/**
 * Adds record, seen and inbox to every list row, and the Inbox config the dashboard needs. A narrowed listing
 * ($observe false) must not touch the stored prompt wait times of the sessions it left out.
 *
 * @param array<string, mixed> $result
 * @return array<string, mixed>
 */
function sessioneer_with_inbox(array $result, bool $observe): array
{
    if (($result['ok'] ?? false) !== true || !is_array($result['sessions'] ?? null)) {
        return $result;
    }

    $result['sessions'] = InboxService::annotate($result['sessions'], time(), $observe);
    $dibs = \HostAgent\Services\DibsLookupService::annotate_list($result['sessions']);
    $result['sessions'] = $dibs['sessions'];
    $result['dibs_cards'] = $dibs['cards'];
    $result['inbox_config'] = InboxService::config();
    $dropped = \HostAgent\Launch\DroppedDashboardService::snapshot();

    if ($dropped !== null) {
        $result['dropped_work'] = $dropped;
    }

    return $result;
}

const SESSIONEER_WAITING_EXPIRY_SECONDS = 86400;

/**
 * Sets the waiting list of $session (the caller's own list; targets replace it).
 *
 * @return array{ok:bool, message?:string, waiting_on?:list<string>}
 */
function sessioneer_waiting_on_set(string $session, mixed $targets): array
{
    if ($session === '' || !is_array($targets) || !array_is_list($targets)) {
        return ['ok' => false, 'message' => 'A session and a list of target sessions are required'];
    }
    if (!in_array($session, SidecarStore::all_names(), true)) {
        return ['ok' => false, 'message' => 'Unknown session; pass a session name, not a conversation id'];
    }
    $now = time();
    $entries = [];
    foreach ($targets as $name) {
        if (!is_string($name)) {
            return ['ok' => false, 'message' => 'Target names must be strings'];
        }
        $entries[] = ['name' => $name, 'since' => $now];
    }
    try {
        SidecarStore::set_waiting_on($session, $entries);
    } catch (\InvalidArgumentException $e) {
        return ['ok' => false, 'message' => $e->getMessage()];
    }

    return ['ok' => true, 'waiting_on' => array_column($entries, 'name')];
}

/**
 * Waiting entries with their target's state. A target that is not live is kept, greyed, for 24 hours
 * after `since`; a live target never expires.
 *
 * @param list<array{name:string, since:int}> $stored
 * @param array<string, mixed> $live
 * @param array<string, mixed> $known
 * @return list<array{name:string, state:string, since:int}>
 */
function sessioneer_waiting_view(array $stored, array $live, array $known): array
{
    $out = [];
    foreach ($stored as $entry) {
        $state = isset($live[$entry['name']]) ? 'live' : (isset($known[$entry['name']]) ? 'ended' : 'unknown');
        if ($state !== 'live' && $entry['since'] < time() - SESSIONEER_WAITING_EXPIRY_SECONDS) {
            continue;
        }
        $out[] = ['name' => $entry['name'], 'state' => $state, 'since' => $entry['since']];
    }

    return $out;
}

/**
 * Adds launched_by (only while the launcher's sidecar still exists) and waiting_on to every list row.
 *
 * @param array<string, mixed> $result
 * @return array<string, mixed>
 */
function sessioneer_with_hierarchy(array $result): array
{
    if (($result['ok'] ?? false) !== true || !is_array($result['sessions'] ?? null)) {
        return $result;
    }
    $hierarchy = SidecarStore::hierarchy();
    $live = array_flip(array_column($result['sessions'], 'name'));
    foreach ($result['sessions'] as &$row) {
        $info = $hierarchy[$row['name'] ?? ''] ?? null;
        $parent = $info['parent'] ?? null;
        $row['launched_by'] = $parent !== null && isset($hierarchy[$parent]) ? $parent : null;
        $row['waiting_on'] = sessioneer_waiting_view($info === null ? [] : $info['waiting_on'], $live, $hierarchy);
    }
    unset($row);

    return $result;
}

/**
 * Adds launched_by, launched (the sessions this one launched) and waiting_on to the detail of a tracked
 * session, even when the runtime could not answer.
 *
 * @param array<string, mixed> $detail
 * @return array<string, mixed>
 */
function sessioneer_with_detail_hierarchy(array $detail, string $session): array
{
    $hierarchy = SidecarStore::hierarchy();
    $own = $hierarchy[$session] ?? null;
    if ($own === null) {
        return $detail;
    }
    $parent = $own['parent'];
    $detail['launched_by'] = $parent !== null && isset($hierarchy[$parent]) ? $parent : null;
    $detail['launched'] = array_map('strval', array_keys(array_filter($hierarchy, static fn (array $h): bool => $h['parent'] === $session)));
    // The live set is the runtime's current list rows, the same source as the `list` action; it is only built
    // when this session waits on someone.
    $live = [];
    if ($own['waiting_on'] !== []) {
        $rows = sessioneer_dispatch_action(['action' => 'list'])['sessions'] ?? [];
        $live = array_flip(array_map('strval', array_column(is_array($rows) ? $rows : [], 'name')));
    }
    $detail['waiting_on'] = sessioneer_waiting_view($own['waiting_on'], $live, $hierarchy);

    return $detail;
}

/**
 * Marks starred and pinned rows and orders the list: pinned first, then starred, then blocked,
 * working, idle, each newest activity first. usort is stable, so equal rows keep the incoming order.
 *
 * @param array<string, mixed> $result
 * @return array<string, mixed>
 */
function sessioneer_with_stars(array $result): array
{
    if (($result['ok'] ?? false) !== true || !is_array($result['sessions'] ?? null)) {
        return $result;
    }

    $stars = SidecarStore::starred_names();
    $pins = SidecarStore::pinned_names();
    $tier = static fn(array $r): int => (!empty($r['blocked_reason']) || ($r['status'] ?? '') === 'blocked') ? 0 : ((!empty($r['working']) || ($r['status'] ?? '') === 'working') ? 1 : 2);

    foreach ($result['sessions'] as &$row) {
        $row['starred'] = isset($stars[$row['name'] ?? '']);
        $row['pinned'] = isset($pins[$row['name'] ?? '']);
    }
    unset($row);

    usort($result['sessions'], fn(array $a, array $b) => [(int)!$a['pinned'], (int)!$a['starred'], $tier($a), -(int)($a['activity'] ?? 0)]
        <=> [(int)!$b['pinned'], (int)!$b['starred'], $tier($b), -(int)($b['activity'] ?? 0)]);

    return $result;
}

/**
 * Adds the live offer and, for a long-idle session, the flow decision (see FlowService::overlay)
 * to every list row, or to the detail itself.
 *
 * @param array<string, mixed> $result
 * @return array<string, mixed>
 */
function sessioneer_with_flow(array $result): array
{
    if (($result['ok'] ?? false) !== true) {
        return $result;
    }
    $deps = \HostAgent\SessionFlow\FlowService::live();
    if (is_array($result['sessions'] ?? null)) {
        $result['sessions'] = \HostAgent\SessionFlow\FlowService::overlay($result['sessions'], $deps);

        return $result;
    }

    return \HostAgent\SessionFlow\FlowService::overlay([$result], $deps)[0];
}

/**
 * What only the session page needs from a detail: whether the session is
 * starred, and the command that continues the conversation in a terminal.
 *
 * @param array<string, mixed> $detail
 * @return array<string, mixed>
 */
function sessioneer_with_detail_extras(array $detail, string $session): array
{
    if (($detail['ok'] ?? false) !== true) {
        return $detail;
    }

    $detail['starred'] = isset(SidecarStore::starred_names()[$session]);
    $detail['pinned'] = isset(SidecarStore::pinned_names()[$session]);
    $detail['resume_command'] = sessioneer_resume_command($detail);

    return $detail;
}

/**
 * The shell command that opens this conversation in the agent's own terminal UI, or null when the
 * agent has none (Ollama, Antigravity) or the conversation has no id yet. A Claude account kept in
 * its own config dir needs CLAUDE_CONFIG_DIR, or the terminal looks in the default account's store.
 *
 * @param array<string, mixed> $detail
 */
function sessioneer_resume_command(array $detail): ?string
{
    $id = $detail['agent_session_id'] ?? null;
    $workdir = $detail['workdir'] ?? null;

    if (!is_string($id) || $id === '' || !is_string($workdir) || $workdir === '') {
        return null;
    }

    $agent = (string)($detail['agent'] ?? 'claude');
    $cd = 'cd ' . escapeshellarg($workdir) . ' && ';

    if ($agent === 'claude') {
        $profile = is_string($detail['profile'] ?? null) && $detail['profile'] !== '' ? $detail['profile'] : null;
        $account = Config::claude_profile_config($profile);
        $configDir = $account['config_dir'] ?? null;
        $bin = is_string($account['bin'] ?? null) ? escapeshellarg($account['bin']) : 'claude';
        $env = is_string($configDir) && $configDir !== '' ? 'CLAUDE_CONFIG_DIR=' . escapeshellarg($configDir) . ' ' : '';

        return $cd . $env . $bin . ' --resume ' . escapeshellarg($id);
    }

    return match ($agent) {
        'codex' => $cd . 'codex resume ' . escapeshellarg($id),
        'opencode' => $cd . 'opencode --session ' . escapeshellarg($id),
        default => null,
    };
}

const SESSIONEER_CUSTOM_TITLE_MAX = 120;

/** @return array{ok:bool, message?:string, title?:?string} */
function sessioneer_rename_session(string $session, string $title): array
{
    $title = trim(preg_replace('/[\x00-\x1F\x7F\s]+/u', ' ', $title) ?? '');

    if (mb_strlen($title) > SESSIONEER_CUSTOM_TITLE_MAX) {
        return ['ok' => false, 'message' => 'Name is too long (max ' . SESSIONEER_CUSTOM_TITLE_MAX . ' characters)'];
    }

    if ($session === '' || !SidecarStore::set_custom_title($session, $title)) {
        return ['ok' => false, 'message' => 'Session not found'];
    }

    return ['ok' => true, 'title' => $title === '' ? null : $title];
}

/**
 * The user's own session names win over every agent-supplied title, in the
 * list (tracked and headless rows) and in the detail of $detailSession.
 *
 * @param array<string, mixed> $result
 * @return array<string, mixed>
 */
function sessioneer_with_custom_titles(array $result, string $detailSession = ''): array
{
    if (($result['ok'] ?? false) !== true) {
        return $result;
    }

    $titles = SidecarStore::custom_titles();

    if ($titles === []) {
        return $result;
    }

    if ($detailSession !== '' && isset($titles[$detailSession])) {
        $result['title'] = $titles[$detailSession];
        $result['custom_title'] = $titles[$detailSession];
    }

    foreach (['sessions' => 'name', 'headless' => 'id'] as $key => $idKey) {
        foreach (is_array($result[$key] ?? null) ? $result[$key] : [] as $i => $row) {
            $id = is_array($row) && is_string($row[$idKey] ?? null) ? $row[$idKey] : null;

            if ($id !== null && isset($titles[$id])) {
                $result[$key][$i]['title'] = $titles[$id];
            }
        }
    }

    return $result;
}

/** Stamps a session the dashboard created or resumed; a ledger failure never fails the launch. */
function sessioneer_record_dashboard_launch(string $name): void
{
    try {
        SidecarStore::set_launcher($name, 'dashboard', null);
    } catch (\Throwable $e) {
        error_log('Sessioneer could not record the launcher: ' . $e->getMessage());
        if (Config::debug()) {
            throw $e;
        }
    }
}

/**
 * @param array<string, mixed> $request
 * @return array<string, mixed>
 */
function sessioneer_dispatch_action(array $request): array
{
    switch ($request['action'] ?? '') {
        case 'quick_prompt_start':
            return (new \HostAgent\Services\QuickPromptService())->start($request);

        case 'quick_prompt_status':
            return (new \HostAgent\Services\QuickPromptService())->status($request);

        case 'quick_prompt_dispose':
            return (new \HostAgent\Services\QuickPromptService())->dispose($request);

        case 'project_status':
            return (new \HostAgent\Services\ProjectStatus\ProjectStatusService())->status();

        case 'project_timeline':
            return is_string($request['project'] ?? null)
                ? (new \HostAgent\Services\ProjectStatus\ProjectStatusService())->timeline($request['project'])
                : ['ok' => false, 'message' => 'Unknown project'];

        case 'away_set':
            return \HostAgent\Services\AwayActionService::away_set($request);

        case 'away_clear':
            return \HostAgent\Services\AwayActionService::away_clear();

        case 'away_status':
            return \HostAgent\Services\AwayActionService::away_status();

        case 'digest':
            return \HostAgent\Services\AwayActionService::digest($request);

        case 'mark_seen':
            return \HostAgent\Services\InboxActionService::mark_seen($request);

        case 'ask_dismiss':
            return \HostAgent\Services\InboxActionService::ask_dismiss($request);

        case 'mark_all_seen':
            return \HostAgent\Services\InboxActionService::mark_all_seen();

        case 'ask_context':
            return \HostAgent\Services\InboxActionService::ask_context($request);

        case 'session_summary':
            return \HostAgent\Services\InboxActionService::session_summary($request);

        case 'bulk_check':
            return \HostAgent\Services\BulkSendService::check($request);

        case 'bulk_send':
            return \HostAgent\Services\BulkSendService::send($request);

        case 'bulk_wake_check':
            return \HostAgent\Services\BulkWakeService::check($request);

        case 'bulk_wake_schedule':
            return \HostAgent\Services\BulkWakeService::schedule($request);

        case 'canned_list':
            return \HostAgent\Stores\CannedMessageStore::list_items();

        case 'canned_save':
            return \HostAgent\Stores\CannedMessageStore::save($request);

        case 'canned_move':
            return \HostAgent\Stores\CannedMessageStore::move($request);

        case 'canned_delete':
            return \HostAgent\Stores\CannedMessageStore::delete($request);

        case 'list':
            $list = ['ok' => true] + SessionService::list_all_sessions();
            $list['sessions'] = sessioneer_merge_headless_sessions($list['sessions']);
            $pendingWakes = SessionWakeService::pending_by_conversation();

            foreach ($list['sessions'] as &$entry) {
                $id = $entry['agent_session_id'] ?? null;

                if (is_string($id) && isset($pendingWakes[$id])) {
                    $entry['pending_wake'] = $pendingWakes[$id];
                }
            }

            unset($entry);
            $list['bare'] = BareProcessService::declutter_bare_list(BareProcessService::enrich_bare_with_confirmed_ids($list['bare']));

            return $list;

        case 'list_archived':
            return ['ok' => true] + ArchivedSessionService::list_archived_dashboard([
                'limit' => is_numeric($request['limit'] ?? null) ? (int)$request['limit'] : null,
                'offset' => is_numeric($request['offset'] ?? null) ? (int)$request['offset'] : 0,
                'agent' => is_string($request['agent'] ?? null) ? $request['agent'] : null,
                'profile' => is_string($request['profile'] ?? null) ? $request['profile'] : null,
                'q' => is_string($request['q'] ?? null) ? $request['q'] : null,
            ]);

        case 'session_detail':
            $session = (string)($request['session'] ?? '');
            if (sessioneer_is_headless_session($session)) {
                $agent = sessioneer_headless_agent($session);
                $headless = $agent !== null ? RuntimeRegistry::runtime_for($agent, RuntimeType::HEADLESS) : null;
                $serveDetail = $headless?->detail($session) ?? ['ok' => false, 'message' => 'Headless runtime unavailable'];

                // A headless Claude or Ollama session's detail is already a full
                // session entry (same shape a tmux session's detail has), not a
                // server object that needs reshaping.
                if (($agent === 'claude' || $agent === 'ollama') && $serveDetail['ok'] === true && is_array($serveDetail['session'] ?? null)) {
                    return sessioneer_with_git_branch(['ok' => true] + $serveDetail['session']);
                }

                if (($serveDetail['ok'] === true) && is_array($serveDetail['session'] ?? null)) {
                    return sessioneer_with_git_branch(sessioneer_headless_detail_shape($serveDetail['session'], $agent ?? 'opencode'));
                }

                return $serveDetail;
            }
            return sessioneer_with_git_branch(SessionDetailService::session_detail($session));

        case 'archived_session_detail':
            $archived = SessionDetailService::archived_session_detail(
                (string)($request['agent_session_id'] ?? ''),
                is_string($request['profile'] ?? null) && $request['profile'] !== '' ? $request['profile'] : null
            );

            if ($archived['ok']) {
                $project = InboxService::project_of(['workdir' => $archived['cwd'] ?? null]);
                $archived['project'] = $project;
                $archived['project_color'] = InboxService::project_color($project['key']);
            }

            return $archived;

        case 'resolve_session_link':
            $oldName = (string)($request['session'] ?? '');
            $id = (string)($request['agent_session_id'] ?? '');
            if ($id === '' && $oldName !== '') {
                $id = SessionLinkStore::find($oldName) ?? $oldName;
            }

            $name = SidecarStore::find_by_agent_session_id($id);
            if ($name !== null && $name !== $oldName) {
                $detail = sessioneer_dispatch_action(['action' => 'session_detail', 'session' => $name]);
                if (($detail['ok'] ?? false) === true && ($detail['agent_session_id'] ?? null) === $id) {
                    return ['ok' => true, 'session' => $name];
                }
            }

            return $id !== '' && TranscriptRouter::find_transcript_path_any_profile($id) !== null
                ? ['ok' => true, 'agent_session_id' => $id]
                : ['ok' => false, 'message' => 'Session not found'];

        case 'session_history':
            $historySession = (string)($request['session'] ?? '');
            // OpenCode/Codex refs ARE their conversation ids; a headless Claude
            // ref is not (it is resolved through the sidecar, exactly like a
            // tmux session's), so it takes the tracked-session path below.
            // Ollama's ref is its own tracked session name, same as Claude's.
            if (sessioneer_is_headless_session($historySession) && !in_array(sessioneer_headless_agent($historySession), ['claude', 'ollama'], true)) {
                return SessionDetailService::archived_session_history(
                    $historySession,
                    isset($request['before']) ? (int)$request['before'] : null,
                    isset($request['limit']) ? (int)$request['limit'] : 30,
                    isset($request['after']) ? (int)$request['after'] : null
                );
            }
            return SessionDetailService::session_history(
                $historySession,
                isset($request['before']) ? (int)$request['before'] : null,
                isset($request['limit']) ? (int)$request['limit'] : 30,
                isset($request['after']) ? (int)$request['after'] : null,
                ($request['until_user'] ?? false) === true,
                ($request['include_thinking'] ?? false) === true
            );

        case 'archived_session_history':
            return SessionDetailService::archived_session_history(
                (string)($request['agent_session_id'] ?? ''),
                isset($request['before']) ? (int)$request['before'] : null,
                isset($request['limit']) ? (int)$request['limit'] : 30,
                isset($request['after']) ? (int)$request['after'] : null,
                is_string($request['profile'] ?? null) && $request['profile'] !== '' ? $request['profile'] : null
            );

        case 'search_transcripts':
            return ArchivedSessionService::search_transcripts(
                (string)($request['query'] ?? ''),
                isset($request['max_sessions']) ? (int)$request['max_sessions'] : 30,
                isset($request['max_matches_per_session']) ? (int)$request['max_matches_per_session'] : 3
            );

        case 'session_transcript_search':
            return ArchivedSessionService::session_transcript_search(
                (string)($request['session'] ?? ''),
                (string)($request['query'] ?? ''),
                isset($request['max_matches']) ? (int)$request['max_matches'] : 20
            );

        case 'archived_session_transcript_search':
            return ArchivedSessionService::archived_session_transcript_search(
                (string)($request['agent_session_id'] ?? ''),
                (string)($request['query'] ?? ''),
                isset($request['max_matches']) ? (int)$request['max_matches'] : 20,
                is_string($request['profile'] ?? null) && $request['profile'] !== '' ? $request['profile'] : null
            );

        case 'session_attachment':
            return SessionDetailService::session_attachment(
                (string)($request['session'] ?? ''),
                (int)($request['line'] ?? 0),
                (string)($request['file_uuid'] ?? '')
            );

        case 'archived_session_attachment':
            return SessionDetailService::archived_session_attachment(
                (string)($request['agent_session_id'] ?? ''),
                (int)($request['line'] ?? 0),
                (string)($request['file_uuid'] ?? ''),
                is_string($request['profile'] ?? null) && $request['profile'] !== '' ? $request['profile'] : null
            );

        case 'create':
            $startingMode = $request['starting_mode'] ?? null;
            $agentId = is_string($request['agent'] ?? null) ? $request['agent'] : null;
            $workdir = (string)($request['workdir'] ?? '');
            $modelId = is_string($request['model'] ?? null) ? $request['model'] : null;
            $modelProvider = is_string($request['model_provider'] ?? null) ? $request['model_provider'] : null;
            // Which Claude Code account to spawn under -
            // ignored by every agent but 'claude' (AgentAdapter's own "reads
            // only what it understands" contract). Not surfaced in the New
            // Session UI yet, but wired through the protocol so it's ready
            // once it is.
            $profile = is_string($request['profile'] ?? null) && $request['profile'] !== '' ? $request['profile'] : null;

            // OpenCode's default runtime is headless (no tmux) - a New
            // Session for opencode goes through `opencode serve`, so it
            // lands in the headless pool the dashboard already merges in.
            // Antigravity has no headless session mode and stays on the tmux
            // path; Claude chooses its runtime below.
            if ($agentId === 'opencode' || $agentId === 'codex' || $agentId === 'ollama') {
                $headless = RuntimeRegistry::runtime_for($agentId, RuntimeType::HEADLESS);

                if ($headless === null) {
                    return ['ok' => false, 'message' => "Headless runtime unavailable for {$agentId}"];
                }

                $invalid = LaunchService::task_error($request, $agentId) ?? LaunchService::no_task_reason_error($request);

                if ($invalid !== null) {
                    return ['ok' => false, 'message' => $invalid];
                }

                $result = $headless->create(['workdir' => $workdir, 'model' => $modelId]);
                $createdId = ($result['ok'] === true) && is_string($result['id'] ?? null) ? $result['id'] : null;

                if ($createdId !== null) {
                    $createdSession = is_array($result['session'] ?? null) ? $result['session'] : [];

                    // Adopt the brand-new headless session into a sidecar
                    // IMMEDIATELY, so the New Session redirect to
                    // session.php?session=<id> resolves right away and the
                    // session shows in the merged list - rather than waiting
                    // up to HEADLESS_SYNC_SECONDS for the throttled sync to
                    // pick it up (which otherwise left the redirect hitting
                    // the tmux detail path and reporting "Session not
                    // found"). Same fields the sync would write.
                    SidecarStore::write_sidecar($createdId, [
                        'workdir' => $workdir,
                        'spawned_at' => time(),
                        'agent_session_id' => $createdId,
                        'spawned_by_app' => true,
                        'agent' => $agentId,
                        'runtime' => RuntimeType::HEADLESS,
                        'title' => is_string($createdSession['title'] ?? null) && $createdSession['title'] !== '' ? $createdSession['title'] : null,
                    ]);

                    LaunchService::record_no_task_reason($createdId, $request);

                    // Apply model selection if specified - the serve creates
                    // sessions with no model by default; set_model POSTs to
                    // /api/session/{id}/model so the first turn uses it.
                    if ($agentId === 'opencode' && $modelId !== null && $modelId !== '' && $modelProvider !== null && $modelProvider !== '') {
                        (new OpenCodeServeClient())->set_model($createdId, $modelProvider, $modelId);
                    }

                    // Normalize to the create_agent_session() shape callers expect
                    // (a `name` for the redirect to session.php?session=name).
                    $result['name'] = $createdId;
                    $result['session'] = $createdId;
                }

                return $result;
            }

            // Claude Code's runtime is the caller's choice (headless: a
            // `claude -p` process owned by the headless manager, no pane; or
            // tmux), defaulting to the adapter's first supported runtime.
            $claudeRuntime = null;

            if (($agentId ?? 'claude') === 'claude') {
                $requestedRuntime = $request['runtime'] ?? null;
                $claudeRuntime = is_string($requestedRuntime) && $requestedRuntime !== ''
                    ? $requestedRuntime
                    : (RuntimeRegistry::supported('claude')[0] ?? RuntimeType::TMUX);

                if (!in_array($claudeRuntime, RuntimeRegistry::supported('claude'), true)) {
                    return ['ok' => false, 'message' => "Unknown runtime '{$claudeRuntime}' for Claude Code"];
                }
            }

            if ($claudeRuntime === RuntimeType::HEADLESS) {
                $headless = RuntimeRegistry::runtime_for('claude', RuntimeType::HEADLESS);

                if ($headless === null) {
                    return ['ok' => false, 'message' => 'Headless runtime unavailable for claude'];
                }

                $invalid = LaunchService::task_error($request, 'claude') ?? LaunchService::no_task_reason_error($request);

                if ($invalid !== null) {
                    return ['ok' => false, 'message' => $invalid];
                }

                $result = $headless->create([
                    'workdir' => $workdir,
                    'model' => $modelId,
                    'starting_mode' => is_string($startingMode) && $startingMode !== '' ? $startingMode : null,
                    'enable_task_tools' => (bool)($request['enable_task_tools'] ?? false),
                    'profile' => $profile,
                    'task_id' => isset($request['task_id']) ? (int)$request['task_id'] : null,
                ]);

                // Same create_agent_session() shape callers expect: a `name`
                // for the redirect to session.php?session=name.
                if ($result['ok'] === true && is_string($result['name'] ?? null)) {
                    $result['session'] = $result['name'];
                    LaunchService::record_no_task_reason($result['name'], $request);
                    $warning = LaunchService::task_warning('claude', $request);

                    if ($warning !== null) {
                        $result['warning'] = $warning;
                    }
                }

                return $result;
            }

            return SessionLifecycleService::create_agent_session(
                $workdir,
                (bool)($request['enable_task_tools'] ?? false),
                is_string($startingMode) && $startingMode !== '' ? $startingMode : null,
                $agentId,
                $modelId,
                $profile
            );

        // Start/resume/reuse a session from outside the web UI (bin/sessioneer);
        // HostAgent\Launch\SessionLauncher documents the request/reply contract.
        case 'launch':
            return LaunchService::launch($request);

        case 'launch_spawned':
            return LaunchService::spawned($request);

        case 'launch_reap':
            return LaunchService::reap($request);

        case 'lifecycle_finish':
            return \HostAgent\Lifecycle\ArchiveLifecycle::finish($request);

        case 'launch_dropped':
            return \HostAgent\Launch\DroppedService::list($request);

        case 'dropped_resume':
            return \HostAgent\Launch\DroppedResumeService::resume($request);

        case 'launch_resume_packet':
            return \HostAgent\Launch\ResumePacketService::packet($request);

        case 'launch_adopt':
            return \HostAgent\Launch\AdoptService::adopt($request);

        case 'launch_kill':
            return LaunchService::kill($request);

        case 'launch_list':
            return LaunchService::list_sessions($request);

        case 'launch_send':
            // launch_send never names an external sender; the connector's stamp comes only from mcp_write.
            unset($request['external_sender']);
            $r = LaunchService::send($request);
            ParentNotifyService::note_send($request, $r);

            return $r;

        case 'child_report':
            return ParentNotifyService::report($request);

        case 'launch_peers':
            return LaunchService::peers($request);

        case 'launch_show':
            return SessionControl::show($request);

        case 'ledger_list':
            return \HostAgent\Launch\LedgerService::list($request);

        case 'retention_list':
            return \HostAgent\History\RetentionService::list();

        case 'retention_approve':
        case 'retention_revoke':
        case 'retention_pin':
            return \HostAgent\History\RetentionService::mutate((string)$request['action'], $request);

        case 'loose_ends':
            return \HostAgent\Ledger\LooseEndsService::list($request);

        case 'attention':
            return (new \HostAgent\Attention\AttentionService())->status();

        case 'attention_count':
            return (new \HostAgent\Attention\AttentionService())->count();

        case 'attention_continue':
            return \HostAgent\Attention\AttentionContinueService::continue($request);

        case 'attention_prefill':
            return \HostAgent\Attention\AttentionPrefillService::prefill($request);

        case 'history_search':
            return \HostAgent\History\HistorySearchService::search($request);

        case 'ledger_show':
            return \HostAgent\Launch\LedgerService::show($request);

        case 'launch_answer':
            return SessionControl::answer($request);

        case 'launch_interrupt':
            return SessionControl::interrupt($request);

        case 'launch_wake':
            return SessionControl::wake($request);

        case 'launch_wake_list':
            return SessionControl::wake_list($request);

        case 'launch_wake_show':
            return SessionControl::wake_show($request);

        case 'launch_wake_edit':
            return SessionControl::wake_edit($request);

        case 'launch_wake_cancel':
            return SessionControl::wake_cancel($request);

        case 'launch_bare':
            return SessionControl::bare();

        case 'launch_take_over':
            return SessionControl::take_over($request);

        case 'launch_set_name':
            return \HostAgent\Launch\LaunchService::set_name($request);

        case 'flow_continuation':
            return \HostAgent\SessionFlow\FlowService::continuation($request, \HostAgent\SessionFlow\FlowService::live());

        case 'flow_continue_rotate':
            return \HostAgent\SessionFlow\FlowService::continue_rotation($request, \HostAgent\SessionFlow\FlowService::live());

        case 'flow_next':
            return \HostAgent\SessionFlow\FlowService::next($request, \HostAgent\SessionFlow\FlowService::live());

        case 'flow_offer':
            return \HostAgent\SessionFlow\FlowService::offer($request, \HostAgent\SessionFlow\FlowService::live());

        case 'flow_rotate':
            return \HostAgent\SessionFlow\FlowService::rotate($request, \HostAgent\SessionFlow\FlowService::live());

        case 'flow_rotate_request':
            return \HostAgent\SessionFlow\FlowService::rotate_request($request, \HostAgent\SessionFlow\FlowService::live());

        case 'flow_judge':
            return \HostAgent\SessionFlow\FlowService::judge($request, \HostAgent\SessionFlow\FlowService::live());

        case 'flow_resets':
            return \HostAgent\SessionFlow\ResetSchedule::resets();

        case 'mcp_read':
            return \HostAgent\Mcp\McpReadService::handle($request);

        case 'mcp_write':
            return \HostAgent\Mcp\McpWriteService::handle($request);

        case 'flow_auto_wake':
            return \HostAgent\SessionFlow\AutoWake::ensure(is_string($request['session'] ?? null) ? $request['session'] : '');

        case 'flow_schedule':
            return \HostAgent\SessionFlow\ResetSchedule::schedule($request);

        case 'flow_replaces':
            return \HostAgent\SessionFlow\FlowService::replaces($request, \HostAgent\SessionFlow\FlowService::live());

        case 'flow_offer_dismiss':
            return \HostAgent\SessionFlow\FlowService::offer_dismiss($request, \HostAgent\SessionFlow\FlowService::live());

        case 'resume':
            $resumeWorkdir = (string)($request['workdir'] ?? '');
            $resumeId = (string)($request['agent_session_id'] ?? '');
            // Same meaning as 'create' above - the archived-list row and the
            // archived-session viewer's own Resume/Unarchive forms both send
            // this as a hidden field (without it, resuming a work-profile archived session silently
            // resumes under the default account, or fails to resolve at all
            // - see archived-row.php's own comment).
            $resumeProfile = is_string($request['profile'] ?? null) && $request['profile'] !== '' ? $request['profile'] : null;

            // Headless sessions (opencode/codex) resume via their respective
            // runtimes - no tmux pane spawned. claude/antigravity keep the
            // tmux resume path.
            if (OpenCodeTranscriptService::is_opencode_id($resumeId)) {
                return sessioneer_headless_resume($resumeWorkdir, $resumeId);
            }

            $transcriptPath = TranscriptRouter::find_transcript_path($resumeId, $resumeProfile);
            if ($transcriptPath !== null && TranscriptRouter::is_codex_path($transcriptPath)) {
                return sessioneer_codex_resume($resumeWorkdir, $resumeId);
            }

            // A Claude conversation resumes headless (no pane) through the same
            // path as `sessioneer --resume`; a pane is opt-in (runtime=tmux), and
            // Antigravity has no headless mode.
            if (($request['runtime'] ?? null) === RuntimeType::TMUX || ($transcriptPath !== null && TranscriptRouter::is_antigravity_path($transcriptPath))) {
                return SessionLifecycleService::resume_agent_session($resumeWorkdir, $resumeId, $resumeProfile);
            }

            if ($resumeId === '') {
                return ['ok' => false, 'message' => 'Missing agent_session_id'];
            }

            return LaunchService::launch(array_filter([
                'agent' => 'claude',
                'agent_session_id' => $resumeId,
                'workdir' => $resumeWorkdir,
                'profile' => $resumeProfile,
                'launcher' => 'dashboard',
            ], static fn ($v): bool => $v !== null && $v !== ''));

        case 'switch_runtime':
            return SessionRuntimeSwitchService::switch_runtime((string)($request['session'] ?? ''), (string)($request['runtime'] ?? ''));

        // The dashboard's Kill button: the CLI's `--kill --force`, same code.
        case 'kill':
            return LaunchService::kill(['target' => (string)($request['session'] ?? ''), 'force' => true]);

        case 'kill_bare':
            return BareProcessService::kill_bare_process((int)($request['pid'] ?? 0));

        case 'bare_process_detail':
            return BareProcessService::resolve_bare_process_detail((int)($request['pid'] ?? 0));

        case 'answer_prompt':
            $answerSession = (string)($request['session'] ?? '');
            if (sessioneer_is_headless_session($answerSession)) {
                return sessioneer_headless_answer_prompt($answerSession, ['option' => (int)($request['option'] ?? 0)] + sessioneer_expected_request_id($request));
            }
            return PromptInteractionService::answer_prompt(
                $answerSession,
                (int)($request['option'] ?? 0),
                is_string($request['expected_label'] ?? null) ? $request['expected_label'] : null
            );

        case 'answer_prompt_with_text':
            $answerTextSession = (string)($request['session'] ?? '');
            if (sessioneer_is_headless_session($answerTextSession)) {
                return sessioneer_headless_answer_prompt($answerTextSession, [
                    'option' => (int)($request['option'] ?? 0),
                    'text' => (string)($request['text'] ?? ''),
                ] + sessioneer_expected_request_id($request));
            }
            return PromptInteractionService::answer_prompt_with_text($answerTextSession, (int)($request['option'] ?? 0), (string)($request['text'] ?? ''));

        case 'answer_multi_question':
            $answerMultiSession = (string)($request['session'] ?? '');
            if (sessioneer_is_headless_session($answerMultiSession)) {
                return sessioneer_headless_answer_prompt($answerMultiSession, [
                    'answers' => is_array($request['answers'] ?? null) ? $request['answers'] : [],
                ] + sessioneer_expected_request_id($request));
            }
            return PromptInteractionService::answer_multi_question($answerMultiSession, is_array($request['answers'] ?? null) ? $request['answers'] : []);

        case 'send_escape':
            $escapeSession = (string)($request['session'] ?? '');

            if (sessioneer_is_headless_session($escapeSession)) {
                return sessioneer_headless_runtime($escapeSession)?->interrupt($escapeSession)
                    ?? ['ok' => false, 'message' => 'Headless runtime unavailable'];
            }
            return PromptInteractionService::send_escape($escapeSession);

        case 'send_message':
            $sendSession = (string)($request['session'] ?? '');
            $sendText = (string)($request['text'] ?? '');
            $sendAttachments = is_array($request['attachment_paths'] ?? null) ? array_map('strval', $request['attachment_paths']) : [];

            if (sessioneer_is_headless_session($sendSession)) {
                $agent = sessioneer_headless_agent($sendSession);
                $headless = $agent !== null ? RuntimeRegistry::runtime_for($agent, RuntimeType::HEADLESS) : null;
                return $headless?->send_message($sendSession, $sendText, $sendAttachments)
                    ?? ['ok' => false, 'message' => 'Headless runtime unavailable'];
            }
            return PromptInteractionService::send_message($sendSession, $sendText, $sendAttachments);

        case 'set_mode':
            $modeSession = (string)($request['session'] ?? '');

            if (sessioneer_is_headless_session($modeSession)) {
                return sessioneer_headless_runtime($modeSession)?->set_mode($modeSession, (string)($request['mode'] ?? ''))
                    ?? ['ok' => false, 'message' => 'Headless runtime unavailable'];
            }
            return PromptInteractionService::set_mode($modeSession, (string)($request['mode'] ?? ''));

        case 'set_effort':
            $effortSession = (string)($request['session'] ?? '');
            if (!is_string($request['effort'] ?? null)) {
                return ['ok' => false, 'message' => 'Rejected: effort must be supplied as a string'];
            }
            if (!sessioneer_is_headless_session($effortSession)) {
                return ['ok' => false, 'message' => 'Live effort control is available for headless sessions'];
            }
            return sessioneer_headless_runtime($effortSession)?->update_settings($effortSession, null, $request['effort'])
                ?? ['ok' => false, 'message' => 'Headless runtime unavailable'];

        case 'set_model':
            $modelSession = (string)($request['session'] ?? '');
            if (sessioneer_is_headless_session($modelSession)) {
                return sessioneer_headless_runtime($modelSession)?->update_settings(
                    $modelSession,
                    (string)($request['model'] ?? ''),
                    (string)($request['effort'] ?? ''),
                    (string)($request['model_provider'] ?? '')
                ) ?? ['ok' => false, 'message' => 'Headless runtime unavailable'];
            }
            return PromptInteractionService::set_model($modelSession, (string)($request['model'] ?? ''));

        case 'list_models':
            return sessioneer_list_models(is_string($request['agent'] ?? null) ? $request['agent'] : 'opencode');

        // Backs the New Session form's Claude account picker -
        // profile NAMES only, live off agents.php
        // (Config::claude_profile_names()), never a static/cached list, so
        // an edit to that file is picked up on the very next page load
        // with no app restart needed.
        case 'list_claude_profiles':
            return ['ok' => true, 'profiles' => Config::claude_profile_names()];

        case 'set_antigravity_model':
            return PromptInteractionService::set_antigravity_model((string)($request['session'] ?? ''), (string)($request['model'] ?? ''));

        case 'cleanup':
            return SessionLifecycleService::cleanup_inactive_sessions();

        case 'browse_dir':
            return SessionService::browse_dir((string)($request['path'] ?? ''));

        case 'create_dir':
            return SessionService::create_dir((string)($request['path'] ?? ''), (string)($request['name'] ?? ''));

        case 'list_plan_files':
            return PlanFileService::list_plan_files((string)($request['session'] ?? ''));

        case 'read_plan_file':
            return PlanFileService::read_plan_file((string)($request['session'] ?? ''), (string)($request['filename'] ?? ''));

        case 'read_todo_file':
            return PlanFileService::read_todo_file((string)($request['session'] ?? ''));

        case 'read_local_file':
            return LocalFileService::read_local_file((string)($request['path'] ?? ''), (bool)($request['raw'] ?? false));

        case 'quota':
            $quotaSession = trim((string)($request['session'] ?? ''));

            return QuotaService::get_quota($quotaSession !== '' ? $quotaSession : null);

        case 'check_session_hook':
            // Every configured Claude Code profile (not just the default
            // account) - see HookService::check_all_claude_profiles()'s
            // own docblock for why a work profile needs this too.
            $claudeHooks = HookService::check_all_claude_profiles();
            $codexHooks = CodexHookService::check_session_hook();

            return [
                'ok' => $claudeHooks['ok'] && $codexHooks['ok'],
                'installed' => $claudeHooks['installed'] && $codexHooks['installed'],
                'message' => $claudeHooks['message'] ?? $codexHooks['message'] ?? null,
                'claude_by_profile' => $claudeHooks['by_profile'],
            ];

        case 'install_session_hook':
            $claudeHooks = HookService::install_all_claude_profiles();
            $codexHooks = CodexHookService::install_session_hook();

            return [
                'ok' => $claudeHooks['ok'] && $codexHooks['ok'],
                'installed' => $claudeHooks['installed'] && $codexHooks['installed'],
                'message' => $claudeHooks['message'] ?? $codexHooks['message'] ?? null,
                'claude_by_profile' => $claudeHooks['by_profile'],
            ];

        case 'save_uploaded_file':
            return UploadService::save_uploaded_file(
                (string)($request['session'] ?? ''),
                (string)($request['filename'] ?? ''),
                (string)($request['content_base64'] ?? '')
            );

        case 'list_uploaded_files':
            return UploadService::list_uploaded_files((string)($request['session'] ?? ''));

        case 'read_uploaded_file':
            return UploadService::read_uploaded_file((string)($request['session'] ?? ''), (string)($request['filename'] ?? ''));

        case 'delete_uploaded_file':
            return UploadService::delete_uploaded_file((string)($request['session'] ?? ''), (string)($request['filename'] ?? ''));

        case 'delete_all_uploaded_files':
            return UploadService::delete_all_uploaded_files((string)($request['session'] ?? ''));

        default:
            return ['ok' => false, 'message' => 'Unknown action'];
    }
}

/**
 * Merges headless (serve-hosted) OpenCode sessions into the dashboard's one
 * active-sessions list: normalizes every tmux entry to add a `runtime` and a
 * `status` field, then appends each headless session reshaped into the same
 * session-entry shape the row renderer already understands. Both tmux and
 * headless rows then flow through the SAME `sessions` list (dashboard card,
 * poll fragment, and session-page sidebar) - the "one list card with pills"
 * from the headless-runtime plan's Phase 3. `bare` processes stay separate
 * (they're "not managed by this tool").
 *
 * @param array<int, array<string, mixed>> $sessions
 * @return array<int, array<string, mixed>>
 */
function sessioneer_merge_headless_sessions(array $sessions): array
{
    foreach ($sessions as &$s) {
        $s['runtime'] = RuntimeType::TMUX;
        $s['status'] = !empty($s['blocked_reason']) ? 'blocked' : (!empty($s['working']) ? 'working' : 'idle');
        // build_session_entry() already sets these ('user'/null, fixed - see
        // its own comment on why a tmux session can never carry the worker
        // tag today), so this is just making the key's presence explicit
        // here too rather than relying on it having come from upstream.
        $s['kind'] = $s['kind'] ?? 'user';
        $s['parent_session_id'] = $s['parent_session_id'] ?? null;
    }
    unset($s);

    foreach (sessioneer_headless_sessions()['headless'] as $h) {        $blocked = is_array($h['blocked'] ?? null) ? $h['blocked'] : null;
        $agentId = is_string($h['agent'] ?? null) ? $h['agent'] : 'opencode';

        // A headless Claude session already knows how to describe itself in
        // full (mode, model, last message, structured prompts), unlike the
        // server-hosted agents' thin rows below (which have no mode/model
        // concept here and only borrow a last-message preview from the
        // transcript). An Ollama session does too,
        // from its own sidecar/status/transcript.
        if ($agentId === 'claude' || $agentId === 'ollama') {
            $runtime = RuntimeRegistry::runtime_for($agentId, RuntimeType::HEADLESS);
            $entry = $agentId === 'claude'
                ? ($runtime instanceof ClaudeHeadlessRuntime ? $runtime->session_entry((string)$h['id']) : null)
                : ($runtime instanceof OllamaHeadlessRuntime ? $runtime->session_entry((string)$h['id']) : null);

            if ($entry !== null) {
                $sessions[] = $entry;
            }

            continue;
        }

        $agentLabel = AgentRegistry::get($agentId)->label();

        $sessions[] = [
            'name' => $h['id'],
            'activity' => (int)($h['activity'] ?? 0),
            'attached' => false,
            'pid' => null,
            'workdir' => $h['workdir'],
            'spawned_by_app' => true,
            'kind' => $h['kind'] ?? 'user',
            'parent_session_id' => $h['parent_session_id'] ?? null,
            'agent' => $agentId,
            'agent_label' => $agentLabel,
            'title' => $h['title'],
            'runtime' => RuntimeType::HEADLESS,
            'status' => $h['status'],
            'working' => $h['status'] === 'working',
            // Blocked-prompt fields come from the canonical shape the sync
            // wrote (sessioneer_headless_permission_prompt/question_prompt), so the
            // shared row renderer surfaces the blocked panel + the answer
            // actions just like a tmux session's blocked prompt.
            'blocked_reason' => is_string($blocked['question'] ?? null) ? $blocked['question'] : null,
            'prompt_context' => is_string($blocked['context'] ?? null) ? $blocked['context'] : null,
            'prompt_request_id' => is_string($blocked['request_id'] ?? null) ? $blocked['request_id'] : null,
            'prompt_options' => is_array($blocked['options'] ?? null) ? $blocked['options'] : [],
            'prompt_multi_question' => (bool)($blocked['multi_question'] ?? false),
            'prompt_is_folder_trust' => (bool)($blocked['is_folder_trust'] ?? false),
            'prompt_tool_name' => is_string($blocked['tool_name'] ?? null) ? $blocked['tool_name'] : null,
            'prompt_tool_input' => is_array($blocked['tool_input'] ?? null) ? $blocked['tool_input'] : null,
            // Remote-owned Codex prompts are observable through hooks, but
            // their response IDs belong to the Remote app's app-server
            // connection. Surface that distinction so the UI does not
            // offer controls that cannot answer the prompt.
            'prompt_external' => (bool)($blocked['external'] ?? false),
            // Codex's question-type prompt (item/tool/requestUserInput) has
            // no working pane-based single-question fallback - it's
            // headless - so the structured multi-question form is the only
            // correct rendering here regardless of question count, unlike
            // Claude Code's own count>=2 threshold (a live tmux pane still
            // covers Claude's single-question case).
            'prompt_questions' => ($blocked['tool_name'] ?? null) === 'question'
                ? (is_array($blocked['tool_input']['questions'] ?? null) ? $blocked['tool_input']['questions'] : null)
                : null,
            'current_mode' => null,
            'current_model' => is_string($h['model'] ?? null) ? $h['model'] : null,
            'model_labels' => [],
            'current_effort' => is_string($h['effort'] ?? null) ? $h['effort'] : null,
            'current_antigravity_model' => null,
            'last_turn_error' => null,
            'agent_session_id' => $h['id'],
            // Same cheap per-row transcript read a tracked tmux row already
            // gets (build_session_entry()), so an opencode/codex row shows
            // what it last said instead of a permanently blank preview.
            'last_message' => SessionService::session_last_message((string)$h['id']),
            'context_used_percentage' => null,
            'git_worktree' => null,
            'resume_hint' => null,
        ];
    }

    return $sessions;
}

/**
 * Every live session (tmux and headless, all agents) in the shape the
 * dashboard's `list` action shows, for callers that only need the rows (the
 * push-check timer). One function on purpose: push_trigger.php used to carry
 * its own copy of the headless merge, which lacked the Claude case, so a
 * blocked headless Claude session read as idle there and sent a "finished"
 * notification instead of the prompt.
 *
 * $listingOk reports whether tmux listed its sessions; false means the rows are incomplete.
 *
 * @return array<int, array<string, mixed>>
 */
function sessioneer_sessions_for_push(bool &$listingOk = true): array
{
    $all = SessionService::list_all_sessions();
    $listingOk = ($all['listing_ok'] ?? true) === true;

    return sessioneer_with_custom_titles(['ok' => true, 'sessions' => sessioneer_merge_headless_sessions($all['sessions'])])['sessions'];
}

/**
 * The headless OpenCode sessions (those hosted by `opencode serve`, not a
 * tmux pane), as a `headless` key on the `list` action's payload - the
 * runtime-parallel counterpart to the tracked tmux `sessions` and the bare
 * claude `bare` groups. Reads Sessioneer's own headless sidecars (metadata) plus
 * SessionStatusStore (status), so the per-poll listing never hits `opencode
 * serve`; the serve-backed refresh is throttled inside sessioneer_headless_sync().
 * Fails soft: no headless sidecars (serve unreachable, or none adopted yet)
 * contributes an empty list, never a broken dashboard.
 *
 * @return array{headless: array<int, array<string, mixed>>}
 */
function sessioneer_headless_sessions(): array
{
    sessioneer_headless_sync();

    $rows = [];

    foreach (SidecarStore::list_runtime_sidecars(RuntimeType::HEADLESS) as $sidecar) {
        $id = $sidecar['session_name'];
        $workdir = is_string($sidecar['workdir'] ?? null) ? $sidecar['workdir'] : null;
        $status = SessionStatusStore::read_status($id);

        // Title from the sidecar (the serve sync populates it), falling back
        // to a workdir basename so a not-yet-synced session still has
        // something readable - rather than ever showing the bare basename as
        // if it were the real title.
        $rawTitle = is_string($sidecar['title'] ?? null) && $sidecar['title'] !== ''
            ? $sidecar['title']
            : ($workdir !== null && $workdir !== '' ? basename($workdir) : $id);
        // Every headless (opencode/codex) session's title is checked for the
        // worker-session [WORKER ...] tag (docs/features.md) - see
        // SessionService::parse_worker_tag() - since a bare cross-tool CLI
        // worker launch is the one path that bypasses this app's own spawn
        // API entirely and only ever surfaces here via this sync.
        $tag = SessionService::parse_worker_tag($rawTitle);

        $rows[] = [
            'id' => $id,
            'session' => $id,
            'name' => $id,
            'title' => $tag['clean_title'],
            'kind' => $tag['is_worker'] ? 'worker' : 'user',
            'parent_session_id' => $tag['parent_session_id'],
            'directory' => $workdir,
            'workdir' => $workdir,
            'agent' => is_string($sidecar['agent'] ?? null) ? $sidecar['agent'] : 'opencode',
            'runtime' => RuntimeType::HEADLESS,
            'status' => is_string($status['status'] ?? null) ? $status['status'] : 'idle',
            'blocked' => is_array($status['blocked'] ?? null) ? $status['blocked'] : null,
            // Written by the agent's own sync (sessioneer_codex_sync() /
            // sessioneer_headless_sync()); the per-poll listing reads them
            // here instead of asking the agent again.
            'model' => is_string($status['model'] ?? null) ? $status['model'] : null,
            'effort' => is_string($status['effort'] ?? null) ? $status['effort'] : null,
            'activity' => $status['updated_at'] ?? $sidecar['spawned_at'] ?? null,
        ];
    }

    return ['headless' => $rows];
}

/**
 * Throttled reflection of `opencode serve` into Sessioneer's own per-session
 * stores, so the dashboard's frequent `list` poll never makes an HTTP call
 * to serve.
 *
 * On each tick where the throttle interval has elapsed (HEADLESS_SYNC_SECONDS,
 * default 15), ONE serve round-trip adopts every live serve session into a
 * headless sidecar (keyed by its ses_* id, runtime=headless), batches the
 * serve `/api/session/active` map into SessionStatusStore, and prunes headless
 * rows for sessions serve no longer has. Between ticks `list` reads the
 * sidecars/status locally. Serve unreachable: leaves the last-known
 * sidecars/status untouched (keeps the dashboard stable, not empty).
 */
function sessioneer_headless_sync(): void
{
    sessioneer_codex_sync();

    $rawInterval = getenv('HEADLESS_SYNC_SECONDS');
    $interval = $rawInterval === false || $rawInterval === '' ? 15 : max(0, (int)$rawInterval);
    $meta = GlobalStateStore::read('headless_sessions_sync');
    $lastSync = is_array($meta) ? (int)($meta['last_sync'] ?? 0) : 0;

    if (time() - $lastSync < $interval) {
        return;
    }

    $client = new OpenCodeServeClient();

    $list = $client->list_sessions();

    if ($list['ok'] !== true) {
        // Serve unreachable - keep whatever we last knew rather than
        // blanking the section or pruning rows based on stale data.
        return;
    }

    $liveIds = [];
    $dirById = [];
    $modelById = [];
    $sessions = $list['sessions'] ?? [];

    // A session is "active" (show it, adopt a sidecar) only if it's had
    // activity within HEADLESS_ACTIVE_WINDOW_SECONDS (default 1h). liveIds
    // doubles as the prune set: dormant sessions (>window) fall out of the
    // active list and back to the archived pool (which reads opencode.db),
    // so a big historical session set doesn't flood the active list and a
    // just-resumed session isn't pruned the way the old v1 /session (which
    // returns only the tiny "currently live" set) caused.
    $rawWindow = getenv('HEADLESS_ACTIVE_WINDOW_SECONDS');
    $window = $rawWindow === false || $rawWindow === '' ? 3600 : max(1, (int)$rawWindow);
    $now = time();

    foreach ($sessions as $s) {
        $id = is_string($s['id'] ?? null) ? $s['id'] : null;

        if ($id === null || $id === '') {
            continue;
        }

        $timeArr = is_array($s['time'] ?? null) ? $s['time'] : [];
        $updatedMs = (int)($timeArr['updated'] ?? $timeArr['created'] ?? 0);
        $updated = $updatedMs > 0 ? (int)round($updatedMs / 1000) : 0;

        // Dormant / not recently active - don't adopt and don't keep a stale
        // sidecar around for it. A live question can wait longer than this window.
        if ($updated > 0 && ($now - $updated) > $window) {
            $existing = SessionStatusStore::read_status($id);
            if (($existing['blocked']['source'] ?? null) !== 'opencode_sse') {
                continue;
            }
        }

        $liveIds[$id] = true;
        $createdMs = (int)($timeArr['created'] ?? 0);
        // v2 /api/session items carry the dir under location.directory (v1
        // used a top-level directory); accept both so workdir is captured.
        $workdir = is_string($s['directory'] ?? null)
            ? $s['directory']
            : (is_array($s['location'] ?? null) && is_string($s['location']['directory'] ?? null) ? $s['location']['directory'] : null);
        $title = is_string($s['title'] ?? null) ? $s['title'] : null;

        if ($workdir !== null) {
            $dirById[$id] = $workdir;
        }

        // The dashboard pill's model and effort, kept on the status row so
        // the per-poll listing never asks serve per session. OpenCode's
        // reasoning level is the model variant; `default` means none chosen.
        $model = is_array($s['model'] ?? null) ? $s['model'] : [];
        $modelId = is_string($model['id'] ?? null) ? $model['id'] : (is_string($model['modelID'] ?? null) ? $model['modelID'] : null);
        $variant = is_string($model['variant'] ?? null) ? $model['variant'] : null;
        $modelById[$id] = [
            'model' => $modelId,
            'effort' => $variant !== null && $variant !== '' && $variant !== 'default' ? $variant : null,
        ];

        SidecarStore::write_sidecar($id, [
            'workdir' => $workdir,
            'spawned_at' => $createdMs > 0 ? (int)round($createdMs / 1000) : time(),
            'agent_session_id' => $id,
            'spawned_by_app' => true,
            'agent' => 'opencode',
            'runtime' => RuntimeType::HEADLESS,
            'title' => $title,
        ]);
    }

    foreach (SidecarStore::list_runtime_sidecars(RuntimeType::HEADLESS) as $row) {
        if (($row['agent'] ?? 'opencode') !== 'opencode') {
            continue;
        }
        if (!isset($liveIds[$row['session_name']])) {
            SidecarStore::delete_sidecar($row['session_name'], 'session gone');
            SessionStatusStore::delete_status($row['session_name']);
        }
    }

    // Populate a status row for EVERY adopted session - GET /api/session/active
    // only lists sessions that are doing work, silently omitting idle ones, so
    // relying on it alone left sessions with no status row at
    // all (sidecars populated, session_status
    // empty). Default to 'idle' for anything it didn't report, so status is
    // deterministic across every headless session. Clearing `blocked` here
    // (then re-set below for genuinely-blocked ones) prevents a stale prompt
    // from lingering once it's been resolved. Event-fed questions are preserved
    // atomically: these list endpoints can omit a still-pending SSE request.
    $statuses = $client->status_map()['statuses'] ?? [];

    foreach ($liveIds as $id => $_) {
        SessionStatusStore::update_status($id, [
            'status' => $statuses[$id] ?? 'idle',
            'blocked' => null,
            'model' => $modelById[$id]['model'] ?? null,
            'effort' => $modelById[$id]['effort'] ?? null,
        ], true);
    }

    // Blocked-prompt detection: one permission list read per live session
    // directory (the v2 list is directory-scoped) plus one per-session form
    // read, then a headless session with a pending permission/question gets
    // status 'blocked' + its normalized prompt shape (what the merged list's
    // blocked panel + answer_prompt use).
    //
    // The Sessioneer plugin (sessioneer-permissions.js) mirrors the same
    // permission into a JSON store the host-agent reads here as a fallback for
    // a request the API list does not expose.
    $permBySession = [];
    foreach ($client->pending_permissions(array_values($dirById)) as $perm) {
        $sid = is_string($perm['sessionID'] ?? null) ? $perm['sessionID'] : null;
        if ($sid !== null) {
            $permBySession[$sid] = $perm;
        }
    }

    $questionBySession = [];
    foreach ($client->pending_questions(array_keys($liveIds)) as $q) {
        $sid = is_string($q['sessionID'] ?? null) ? $q['sessionID'] : null;
        if ($sid !== null) {
            $questionBySession[$sid] = $q;
        }
    }

    foreach ($liveIds as $id => $_) {
        if (isset($permBySession[$id])) {
            SessionStatusStore::update_status($id, ['status' => 'blocked', 'blocked' => sessioneer_headless_permission_prompt($permBySession[$id])], true);
        } elseif (isset($questionBySession[$id])) {
            SessionStatusStore::update_status($id, ['status' => 'blocked', 'blocked' => sessioneer_headless_question_prompt($questionBySession[$id])], true);
        } else {
            // Plugin store fallback: the Sessioneer plugin records a permission
            // the serve's own request list does not expose for this directory.
            $pluginPerm = \HostAgent\Services\PermissionStore::read_pending_permission($id);

            if ($pluginPerm !== null) {
                SessionStatusStore::update_status($id, ['status' => 'blocked', 'blocked' => sessioneer_headless_permission_prompt($pluginPerm)], true);
            }
        }
    }

    GlobalStateStore::write('headless_sessions_sync', ['last_sync' => time()]);

    // Cache the serve's available models (they rarely change) so the session
    // page's model dropdown can be populated without a live serve call on
    // every render. Refresh at most hourly.
    $cachedModels = GlobalStateStore::read('opencode_models');
    $modelsFresh = is_array($cachedModels) && is_int($cachedModels['updated_at'] ?? null) && (time() - $cachedModels['updated_at']) < 3600;

    if (!$modelsFresh) {
        GlobalStateStore::write('opencode_models', [
            'models' => $client->available_models(),
            'updated_at' => time(),
        ]);
    }
}

/**
 * A Codex thread is not listed until its first message materializes it, so a
 * sidecar written at create time must survive a sync that runs before then.
 *
 * @param array{session_name: string, spawned_at: ?int} $row
 * @param array<string, true> $live
 */
function sessioneer_codex_sidecar_is_stale(array $row, array $live, int $now): bool
{
    return !isset($live[$row['session_name']]) && $now - (int)($row['spawned_at'] ?? 0) > 300;
}

/** Reconciles recent native Codex app-server threads into headless sidecars. */
function sessioneer_codex_sync(): void
{
    $meta = GlobalStateStore::read('codex_headless_sessions_sync');
    $lastSync = is_array($meta) ? (int)($meta['last_sync'] ?? 0) : 0;
    $rawInterval = getenv('HEADLESS_SYNC_SECONDS');
    $interval = $rawInterval === false || $rawInterval === '' ? 15 : max(0, (int)$rawInterval);
    if (time() - $lastSync < $interval) return;

    $runtime = RuntimeRegistry::runtime_for('codex', RuntimeType::HEADLESS);
    $list = $runtime?->list() ?? ['ok' => false];
    if ($list['ok'] !== true) return;

    $rawWindow = getenv('HEADLESS_ACTIVE_WINDOW_SECONDS');
    $window = $rawWindow === false || $rawWindow === '' ? 3600 : max(1, (int)$rawWindow);
    $now = time();
    $live = [];

    foreach (($list['sessions'] ?? []) as $thread) {
        if (!is_string($thread['id'] ?? null)) continue;
        $updated = (int)($thread['updatedAt'] ?? $thread['createdAt'] ?? 0);
        if ($updated > 0 && $now - $updated > $window) continue;
        $id = $thread['id'];
        $live[$id] = true;
        $statusType = $thread['status']['type'] ?? 'idle';
        SidecarStore::write_sidecar($id, [
            'workdir' => is_string($thread['cwd'] ?? null) ? $thread['cwd'] : null,
            'spawned_at' => (int)($thread['createdAt'] ?? time()),
            'agent_session_id' => $id,
            'spawned_by_app' => true,
            'agent' => 'codex',
            'runtime' => RuntimeType::HEADLESS,
            'title' => is_string($thread['name'] ?? null) && $thread['name'] !== ''
                ? $thread['name']
                : (is_string($thread['preview'] ?? null) ? $thread['preview'] : null),
        ]);
        $existing = SessionStatusStore::read_status($id);
        if (($existing['status'] ?? null) !== 'blocked') {
            SessionStatusStore::update_status($id, [
                'status' => $statusType === 'active' ? 'working' : 'idle',
                'model' => is_string($thread['model'] ?? null) ? $thread['model'] : null,
                'effort' => is_string($thread['reasoningEffort'] ?? null) ? $thread['reasoningEffort'] : null,
            ]);
        }
    }

    foreach (SidecarStore::list_runtime_sidecars(RuntimeType::HEADLESS) as $row) {
        if (($row['agent'] ?? null) !== 'codex') continue;
        if (sessioneer_codex_sidecar_is_stale($row, $live, $now)) {
            SidecarStore::delete_sidecar($row['session_name'], 'session gone');
            SessionStatusStore::delete_status($row['session_name']);
        }
    }

    GlobalStateStore::write('codex_headless_sessions_sync', ['last_sync' => time()]);
}

/**
 * True when $ref is a headless (serve-hosted) OpenCode session - read from
 * that session's own sidecar's `runtime` column, not from a session-id
 * shape heuristic. A tmux-TUI opencode session has a sidecar with
 * runtime tmux (or NULL for a pre-headless row); a headless session's
 * sidecar is keyed by its ses_* id with runtime=headless.
 */
function sessioneer_is_headless_session(string $ref): bool
{
    $sidecar = SidecarStore::read_sidecar($ref);

    return $sidecar !== null && ($sidecar['runtime'] ?? 'tmux') === RuntimeType::HEADLESS;
}

function sessioneer_headless_agent(string $ref): ?string
{
    $sidecar = SidecarStore::read_sidecar($ref);
    return is_string($sidecar['agent'] ?? null) ? $sidecar['agent'] : null;
}

/**
 * The headless RuntimeProvider a session's own sidecar says it belongs to,
 * or null when the agent has none. Callers reply "Headless runtime
 * unavailable" for null rather than guessing a fallback.
 */
function sessioneer_headless_runtime(string $ref): ?\HostAgent\Runtimes\RuntimeProvider
{
    $agent = sessioneer_headless_agent($ref);

    return $agent !== null ? RuntimeRegistry::runtime_for($agent, RuntimeType::HEADLESS) : null;
}

/**
 * Builds Sessioneer's canonical blocked-prompt shape for a pending opencode
 * PERMISSION request (GET /permission item: id ^per, sessionID, permission,
 * patterns, tool). Options map to the serve reply verbs 1=once, 2=always,
 * 3=reject; request_id lets answer_prompt route to the permission reply.
 *
 * @param array<string, mixed> $perm
 * @return array<string, mixed>
 */
function sessioneer_headless_permission_prompt(array $perm): array
{
    // GET /permission shape: {permission: string, patterns: [...], id: ...}
    // Plugin store shape:    {type: string, pattern: string, metadata.patterns: [...], id: ...}
    $permission = is_string($perm['permission'] ?? null)
        ? $perm['permission']
        : (is_string($perm['type'] ?? null) ? $perm['type'] : 'permission');
    $patterns = is_array($perm['patterns'] ?? null)
        ? array_values(array_filter($perm['patterns'], 'is_string'))
        : (is_array($perm['metadata']['patterns'] ?? null) ? array_values(array_filter($perm['metadata']['patterns'], 'is_string')) : []);
    $context = $permission;

    if ($patterns !== []) {
        $context .= ': ' . implode(', ', $patterns);
    }

    return [
        'tool_name' => 'permission',
        'question' => 'Do you want to proceed?',
        'context' => $context,
        'options' => [
            ['number' => 1, 'label' => 'Allow'],
            ['number' => 2, 'label' => 'Always allow'],
            ['number' => 3, 'label' => 'Deny'],
        ],
        'multi_question' => false,
        'is_folder_trust' => false,
        'request_id' => is_string($perm['id'] ?? null) ? $perm['id'] : null,
        'tool_input' => ['permission' => $permission, 'patterns' => $patterns],
    ];
}

/**
 * Builds Sessioneer's canonical blocked-prompt shape for a pending opencode QUESTION
 * request (GET /question item) - reuses OpenCodeQuestionService::to_prompt()
 * and threads the request id through so answer_prompt can answer by label.
 *
 * @param array<string, mixed> $q
 * @return array<string, mixed>
 */
function sessioneer_headless_question_prompt(array $q): array
{
    $requestId = is_string($q['id'] ?? null) ? $q['id'] : null;
    $questions = is_array($q['questions'] ?? null) ? $q['questions'] : [];
    $prompt = \HostAgent\Services\OpenCodeQuestionService::to_prompt(['requestID' => $requestId, 'questions' => $questions]);
    $prompt['request_id'] = $requestId;

    return $prompt;
}

/**
 * Adds `git_branch` to a session_detail result: the workdir's
 * current branch, agent-agnostic (any session has a workdir, regardless of
 * which agent runs it) - see GitBranchService's own docblock for why this is
 * a separate concern from Claude's tmux-only, statusline-derived
 * git_worktree. A no-op on a failed detail (no 'ok' => true, or no workdir).
 *
 * @param array{ok:bool, workdir?:?string} $detail
 * @return array<string, mixed>
 */
function sessioneer_with_git_branch(array $detail): array
{
    if ($detail['ok'] !== true) {
        return $detail;
    }

    $detail['git_branch'] = GitBranchService::current_branch(is_string($detail['workdir'] ?? null) ? $detail['workdir'] : null);

    return $detail;
}

/**
 * The agent's own model catalog (AgentAdapter::model_catalog()), so the model
 * dropdowns can be populated client-side. Unknown agent ids are a handled
 * failure, not an exception.
 *
 * @return array{ok:bool, models?:array<int, array<string, mixed>>, message?:string}
 */
function sessioneer_list_models(string $agent = 'opencode'): array
{
    if (!in_array($agent, AgentRegistry::known_agent_ids(), true)) {
        return ['ok' => false, 'message' => 'Unknown agent'];
    }

    return AgentRegistry::get($agent)->model_catalog();
}

/**
 * The prompt id a caller read before answering; a headless runtime refuses the
 * answer when the pending prompt is no longer that one.
 *
 * @param array<string, mixed> $request
 * @return array{expected_request_id?: string}
 */
function sessioneer_expected_request_id(array $request): array
{
    return is_string($request['expected_request_id'] ?? null) && $request['expected_request_id'] !== ''
        ? ['expected_request_id' => $request['expected_request_id']]
        : [];
}

/**
 * Answers a headless session's pending prompt via the headless runtime
 * (question by option number or label). Wrap so the dispatch action can stay
 * a thin switch; returns a handled failure if the runtime isn't available.
 *
 * @param array<string, mixed> $answers
 * @return array{ok:bool, message?:string}
 */
function sessioneer_headless_answer_prompt(string $ref, array $answers): array
{
    $agent = sessioneer_headless_agent($ref);
    $headless = $agent !== null ? RuntimeRegistry::runtime_for($agent, RuntimeType::HEADLESS) : null;

    return $headless !== null
        ? $headless->answer_prompt($ref, $answers)
        : ['ok' => false, 'message' => 'Headless runtime unavailable'];
}

/**
 * Resumes an opencode session (by its ses_* id) as a serve-hosted (headless)
 * session - the archived opencode session's "Resume" action, routed through
 * the server rather than spawning a tmux `opencode --session` pane. Adopts a
 * headless sidecar immediately so the redirect to session.php?session=<id>
 * resolves right away. Returns the create_agent_session()-shape `name` (=id)
 * the resume controller redirects on.
 *
 * @return array{ok:bool, name?:string, session?:string, id?:string, message?:string}
 */
function sessioneer_headless_resume(string $workdir, string $agentSessionId): array
{
    if ($workdir === '' || $workdir[0] !== '/') {
        return ['ok' => false, 'message' => 'Working directory must be an absolute path'];
    }

    $client = new OpenCodeServeClient();

    if (!is_dir($workdir)) {
        return ['ok' => false, 'message' => 'Working directory does not exist'];
    }

    $result = $client->resume_session($agentSessionId, $workdir);

    if ($result['ok'] !== true || !is_string($result['id'] ?? null)) {
        return ['ok' => false, 'message' => $result['message'] ?? 'Resume failed'];
    }

    $id = $result['id'];
    $createdSession = is_array($result['session'] ?? null) ? $result['session'] : [];

    SidecarStore::write_sidecar($id, [
        'workdir' => $workdir,
        'spawned_at' => time(),
        'agent_session_id' => $id,
        'spawned_by_app' => true,
        'agent' => 'opencode',
        'runtime' => RuntimeType::HEADLESS,
        'title' => is_string($createdSession['title'] ?? null) && $createdSession['title'] !== '' ? $createdSession['title'] : null,
    ]);

    return ['ok' => true, 'name' => $id, 'session' => $id, 'id' => $id];
}

/**
 * Resumes a codex session (by its thread id) as a headless session - the
 * archived codex session's "Resume" action. Unlike OpenCode, Codex threads
 * need no separate proactive "adopt" RPC call - CodexHeadlessRuntime::detail()
 * and send_message() already call thread/resume lazily/idempotently on every
 * access (see that class's own comments). Simply validates the workdir and
 * writes a sidecar with agent=codex/runtime=headless; the next sessioneer_codex_sync()
 * will populate the title from the thread's metadata. Returns the same shape
 * sessioneer_headless_resume() does so the resume controller can redirect on `name`.
 *
 * @return array{ok:bool, name?:string, session?:string, id?:string, message?:string}
 */
function sessioneer_codex_resume(string $workdir, string $threadId): array
{
    if ($workdir === '' || $workdir[0] !== '/') {
        return ['ok' => false, 'message' => 'Working directory must be an absolute path'];
    }

    if (!is_dir($workdir)) {
        return ['ok' => false, 'message' => 'Working directory does not exist'];
    }

    SidecarStore::write_sidecar($threadId, [
        'workdir' => $workdir,
        'spawned_at' => time(),
        'agent_session_id' => $threadId,
        'spawned_by_app' => true,
        'agent' => 'codex',
        'runtime' => RuntimeType::HEADLESS,
    ]);

    return ['ok' => true, 'name' => $threadId, 'session' => $threadId, 'id' => $threadId];
}

/**
 * Normalizes a headless session's serve detail object into the same
 * session-entry shape the session.php page + sidebar expect (title/name/
 * workdir/agent/agent_label/agent_session_id/status). The raw serve GET
 * /session/{id} object carries id/title/directory but none of those keys,
 * which is why a headless session page used to render broken/blank instead
 * of loading. Status comes from
 * the same SessionStatusStore the sync writes (default 'idle'); rich
 * blocked-prompt detail is Phase 3.
 *
 * @param array<string, mixed> $serve the GET /session/{id} object
 * @return array<string, mixed>
 */
function sessioneer_headless_detail_shape(array $serve, string $agentId = 'opencode'): array
{
    $id = is_string($serve['id'] ?? null) ? $serve['id'] : '';
    $workdir = is_string($serve['directory'] ?? null) ? $serve['directory'] : (is_string($serve['cwd'] ?? null) ? $serve['cwd'] : null);
    $status = SessionStatusStore::read_status($id);
    $model = is_array($serve['model'] ?? null) ? $serve['model'] : [];
    $blocked = is_array($status['blocked'] ?? null) ? $status['blocked'] : null;

    if ($agentId === 'codex' && is_string($serve['status']['type'] ?? null) && ($status['status'] ?? null) !== 'blocked') {
        $status['status'] = $serve['status']['type'] === 'active' ? 'working' : 'idle';
    }

    // OpenCode's working/idle signal lives only in the serve's active map;
    // the status store is written by the throttled headless sync, so a detail
    // poll (and `sessioneer --wait`) would otherwise read a stale idle.
    if ($agentId === 'opencode' && ($status['status'] ?? null) !== 'blocked') {
        $liveStatus = (new OpenCodeServeClient())->status_map();

        if ($liveStatus['ok'] === true) {
            $status['status'] = $liveStatus['statuses'][$id] ?? 'idle';
        }
    }

    // OpenCode: 'blocked' is normally written by the throttled headless sync
    // (sessioneer_headless_sync(), which only runs off the dashboard `list`
    // action). A question that just appeared - or a session whose sync is
    // stale - wouldn't be reflected here, leaving the session page with no
    // prompt while the opencode webui/TUI shows it. Fall back to the live
    // serve question, the same authoritative source the answer path
    // (OpenCodeServeClient::pending_blocked()) already uses.
    if ($agentId === 'opencode') {
        $liveBlocked = (new OpenCodeServeClient())->pending_blocked($id);
        if ($liveBlocked !== null) {
            $blocked = $liveBlocked;
            $status['status'] = 'blocked';
        }
    }

    // Fetch the todo/task list for the session. OpenCode v2 exposes no todo
    // endpoint, so this stays null there; other agents keep their own source.
    // Each item is mapped to the Sessioneer sidebar shape
    // {content, activeForm, status} — opencode has no activeForm, so
    // content is used for both.
    $todos = null;
    $todoResult = $agentId === 'opencode' ? (new OpenCodeServeClient())->get_todo($id) : ['ok' => false];

    if ($todoResult['ok'] === true && is_array($todoResult['todos'] ?? null)) {
        $mapped = [];

        foreach ($todoResult['todos'] as $item) {
            if (!is_array($item) || !is_string($item['content'] ?? null) || !is_string($item['status'] ?? null)) {
                continue;
            }

            $mapped[] = [
                'content' => $item['content'],
                'activeForm' => $item['content'],
                'status' => $item['status'],
            ];
        }

        $todos = $mapped !== [] ? $mapped : null;
    }

    return [
        'ok' => true,
        'id' => $id,
        'session' => $id,
        'name' => $id,
        'title' => is_string($serve['title'] ?? null) && $serve['title'] !== ''
            ? $serve['title']
            : (is_string($serve['name'] ?? null) && $serve['name'] !== ''
                ? $serve['name']
                : (is_string($serve['preview'] ?? null)
                    ? $serve['preview']
                    : ($workdir !== null && $workdir !== '' ? basename($workdir) : $id))),
        'workdir' => $workdir,
        'directory' => $workdir,
        'agent' => $agentId,
        'agent_label' => AgentRegistry::get($agentId)->label(),
        'agent_session_id' => $id,
        'runtime' => RuntimeType::HEADLESS,
        'status' => is_string($status['status'] ?? null) ? $status['status'] : 'idle',
        'working' => ($status['status'] ?? null) === 'working',
        'blocked_reason' => is_string($blocked['question'] ?? null) ? $blocked['question'] : null,
        'prompt_context' => is_string($blocked['context'] ?? null) ? $blocked['context'] : null,
        'prompt_request_id' => is_string($blocked['request_id'] ?? null) ? $blocked['request_id'] : null,
        'prompt_options' => is_array($blocked['options'] ?? null) ? $blocked['options'] : [],
        'prompt_multi_question' => (bool)($blocked['multi_question'] ?? false),
        'prompt_is_folder_trust' => (bool)($blocked['is_folder_trust'] ?? false),
        'prompt_tool_name' => is_string($blocked['tool_name'] ?? null) ? $blocked['tool_name'] : null,
        'prompt_tool_input' => is_array($blocked['tool_input'] ?? null) ? $blocked['tool_input'] : null,
        'prompt_external' => (bool)($blocked['external'] ?? false),
        // See sessioneer_merge_headless_sessions()'s own comment on this same
        // field - Codex has no pane fallback, so every question count needs
        // the structured form, not just 2+.
        'prompt_questions' => ($blocked['tool_name'] ?? null) === 'question'
            ? (is_array($blocked['tool_input']['questions'] ?? null) ? $blocked['tool_input']['questions'] : null)
            : null,
        'attached' => false,
        'pid' => null,
        'current_mode' => null,
        'current_model' => is_string($model['id'] ?? null) ? $model['id'] : (is_string($serve['model'] ?? null) ? $serve['model'] : null),
        'writable' => $agentId !== 'codex' || ($serve['writable'] ?? true) === true,
        'read_only_reason' => is_string($serve['readOnlyReason'] ?? null) ? $serve['readOnlyReason'] : null,
        'current_provider' => is_string($model['providerID'] ?? null) ? $model['providerID'] : (is_string($serve['modelProvider'] ?? null) ? $serve['modelProvider'] : null),
        'current_effort' => is_string($serve['reasoningEffort'] ?? null) ? $serve['reasoningEffort'] : (is_string($serve['effort'] ?? null) ? $serve['effort'] : null),
        'last_turn_error' => $agentId === 'codex'
            ? (array_key_exists('lastTurnError', $serve)
                ? CodexTranscriptService::turn_error_message($serve['lastTurnError'])
                : CodexTranscriptService::turn_error_message($status['last_turn_error'] ?? null))
            : null,
        'context_used_percentage' => $agentId === 'codex' ? \HostAgent\Services\ContextUsage::codex_percentage($status['token_usage'] ?? null) : null,
        'git_worktree' => null,
        // Read by `sessioneer --wait` to print the final answer.
        'last_message' => $id !== '' ? SessionService::session_last_message($id) : null,
        'has_transcript' => true,
        'todos' => $todos,
    ];
}
