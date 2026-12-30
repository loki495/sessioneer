<?php

declare(strict_types=1);

namespace App\Controllers;

use App\AgentClient;
use App\Services\AuthService;
use App\Views\UiView;

/**
 * The UI: a redesigned shell and dashboard served beside the classic
 * one. It reads the same host-agent data and reuses the classic JSON
 * endpoints for per-session actions (star, rename, answer_prompt, browse,
 * search, quota); only the page, its card/list fragments and a JSON twin of
 * DashboardController::handleAction() live here, because the classic action
 * handler answers with a redirect + flash that a fetch() cannot use.
 */
class UiController extends Controller
{
    /** The redesign's former page URLs (/v2, /v2/session, /v2/archived-session) now live at the plain ones. */
    public function redirectPage(): void
    {
        $path = rtrim((string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH), '/');
        $plain = ['/v2' => '/', '/v2/session' => '/session', '/v2/archived-session' => '/archived-session'][$path] ?? '/';
        $query = (string)($_SERVER['QUERY_STRING'] ?? '');

        header('Location: ' . $plain . ($query !== '' ? '?' . $query : ''), true, 302);
    }

    public function index(): void
    {
        AuthService::start_app_session();
        // The page embeds the live session list: a plain navigation must not be served the copy from a minute ago
        // (the session cookie's private, max-age=60). no-cache, unlike no-store, still lets the browser keep the page for back navigation.
        header('Cache-Control: private, no-cache');

        $listResult = AgentClient::agent_call(['action' => 'list']);
        $agentReachable = (bool)($listResult['ok'] ?? false);

        $hookResult = $agentReachable ? AgentClient::agent_call(['action' => 'check_session_hook']) : ['ok' => false];
        $pushTimerResult = $agentReachable ? AgentClient::agent_call(['action' => 'get_push_timer_interval']) : ['ok' => false];

        $csrfToken = AuthService::csrf_token();
        $sessions = $agentReachable ? ($listResult['sessions'] ?? []) : [];
        $bare = $agentReachable ? ($listResult['bare'] ?? []) : [];
        $inboxConfig = UiView::inbox_config($listResult);

        echo UiView::dashboard_page([
            'agentReachable' => $agentReachable,
            'agentMessage' => (string)($listResult['message'] ?? 'Unknown error'),
            'csrfToken' => $csrfToken,
            'counts' => UiView::counts($sessions, $inboxConfig['interactive_limit']),
            'inboxConfig' => $inboxConfig,
            'sessions' => $sessions,
            'sessionsHtml' => UiView::sessions_html($sessions, $csrfToken, $this->flow_resets($sessions), $inboxConfig['task_url_template'], $listResult['dibs_cards'] ?? []),
            'bareHtml' => UiView::bare_html($bare, $csrfToken),
            'droppedHtml' => $agentReachable ? UiView::dropped_html($listResult) : '',
            'hooksMissing' => $agentReachable && (bool)($hookResult['ok'] ?? false) && !($hookResult['installed'] ?? false),
            'pushTimerSeconds' => (bool)($pushTimerResult['ok'] ?? false) ? (int)($pushTimerResult['interval_seconds'] ?? 0) : null,
            'vapidPublicKey' => $agentReachable ? (string)(AgentClient::agent_call(['action' => 'push_public_key'])['public_key'] ?? '') : '',
            'agentOptions' => array_diff_key(\App\Views\UiView::AGENT_OPTIONS, ['antigravity' => true]),
        ]);
    }

    /**
     * The Status tab's health checks, fetched after the dashboard has painted:
     * health_check is the slowest host-agent call (~0.5 s) and its answer is
     * only visible in a collapsed fold that most visits never open.
     */
    public function statusPanel(): void
    {
        $this->start_readonly_json();

        $health = AgentClient::agent_call(['action' => 'health_check']);
        $checks = ($health['ok'] ?? false) ? (array)($health['checks'] ?? []) : [];
        $allOk = $checks !== [];

        foreach ($checks as $check) {
            if (!($check['ok'] ?? false)) {
                $allOk = false;
                break;
            }
        }

        echo json_encode([
            'ok' => true,
            'health_html' => UiView::health_html($checks),
            'all_ok' => $allOk,
            'has_checks' => $checks !== [],
        ]);
    }

    /**
     * The session page. Only the detail is rendered into the page (header,
     * controls, prompt); the transcript is fetched by ui-session.js from the
     * /history, so there is one renderer for the first
     * page, load-earlier and live polling alike.
     */
    public function session(): void
    {
        AuthService::start_app_session();

        $sessionName = is_string($_GET['session'] ?? null) ? trim($_GET['session']) : '';
        $conversationId = is_string($_GET['agent_session_id'] ?? null) ? trim($_GET['agent_session_id']) : '';

        if ($sessionName === '' && $conversationId === '') {
            header('Location: /', true, 303);

            return;
        }

        $csrfToken = AuthService::csrf_token();
        AuthService::close_app_session();
        // The page embeds the flow band and its reset times; PHP's session default (private, max-age=60) would let a
        // browser show a minute-old band and a stale reset time for a button that then posts.
        header('Cache-Control: no-store');

        $jumpLine = isset($_GET['jump_line']) ? (int)$_GET['jump_line'] : 0;
        $detail = $conversationId === ''
            ? AgentClient::agent_call(['action' => 'session_detail', 'session' => $sessionName])
            : ['ok' => false, 'message' => 'Session not found'];

        if (($detail['ok'] ?? false) !== true) {
            $target = AgentClient::agent_call([
                'action' => 'resolve_session_link',
                'session' => $sessionName,
                'agent_session_id' => $conversationId,
            ]);
            $destination = is_string($target['session'] ?? null)
                ? '/session?session=' . rawurlencode($target['session'])
                : (is_string($target['agent_session_id'] ?? null)
                    ? '/archived-session?agent_session_id=' . rawurlencode($target['agent_session_id'])
                    : null);

            if (($target['ok'] ?? false) === true && $destination !== null) {
                header('Location: ' . $destination . ($jumpLine > 0 ? '&jump_line=' . $jumpLine : ''), true, 302);

                return;
            }
        }

        echo UiView::session_page([
            'sessionName' => $conversationId !== '' ? $conversationId : $sessionName,
            'csrfToken' => $csrfToken,
            'found' => (bool)($detail['ok'] ?? false),
            'detail' => $detail,
            'resets' => $this->flow_resets([$detail]),
            'jumpLine' => $jumpLine > 0 ? $jumpLine : null,
            'embed' => ($_GET['embed'] ?? '') === '1',
        ]);
    }

    /**
     * The host agent's `session_history`, plus `include_thinking` (reasoning blocks).
     */
    public function history(): void
    {
        $this->start_readonly_json();

        echo json_encode(AgentClient::agent_call([
            'action' => 'session_history',
            'session' => (string)($_GET['session'] ?? ''),
            'before' => isset($_GET['before']) ? (int)$_GET['before'] : null,
            'limit' => isset($_GET['limit']) ? (int)$_GET['limit'] : 30,
            'after' => isset($_GET['after']) ? (int)$_GET['after'] : null,
            'until_user' => ($_GET['until_user'] ?? '') === '1',
            'include_thinking' => ($_GET['include_thinking'] ?? '') === '1',
        ]));
    }

    /**
     * A dormant conversation: the same page shell as the live session page,
     * booted read only. Its transcript comes from archivedHistory().
     */
    public function archivedSession(): void
    {
        AuthService::start_app_session();

        $agentSessionId = trim((string)($_GET['agent_session_id'] ?? ''));

        if ($agentSessionId === '') {
            header('Location: /', true, 303);

            return;
        }

        $csrfToken = AuthService::csrf_token();
        AuthService::close_app_session();

        $detail = AgentClient::agent_call(['action' => 'archived_session_detail', 'agent_session_id' => $agentSessionId]);
        $jumpLine = isset($_GET['jump_line']) ? (int)$_GET['jump_line'] : 0;

        echo UiView::session_page([
            'sessionName' => $agentSessionId,
            'archived' => true,
            'csrfToken' => $csrfToken,
            'found' => (bool)($detail['ok'] ?? false),
            'detail' => $detail,
            'jumpLine' => $jumpLine > 0 ? $jumpLine : null,
            'embed' => ($_GET['embed'] ?? '') === '1',
        ]);
    }

    /** The classic archived_session_history call as JSON entries, the shape /history returns. */
    public function archivedHistory(): void
    {
        $this->start_readonly_json();

        echo json_encode(AgentClient::agent_call([
            'action' => 'archived_session_history',
            'agent_session_id' => (string)($_GET['agent_session_id'] ?? ''),
            'before' => isset($_GET['before']) ? (int)$_GET['before'] : null,
            'limit' => isset($_GET['limit']) ? (int)$_GET['limit'] : 30,
            'after' => isset($_GET['after']) ? (int)$_GET['after'] : null,
        ]));
    }

    /** Polled by ui.js: the same `list` call as the classic fragment, rendered as cards. */
    public function fragment(): void
    {
        $this->start_readonly_json();

        $csrfToken = AuthService::csrf_token();
        $listResult = AgentClient::agent_call(['action' => 'list']);

        if (!($listResult['ok'] ?? false)) {
            echo json_encode(['ok' => false, 'message' => (string)($listResult['message'] ?? 'Unknown error')]);

            return;
        }

        $sessions = $listResult['sessions'] ?? [];
        $inboxConfig = UiView::inbox_config($listResult);

        echo json_encode([
            'ok' => true,
            'counts' => UiView::counts($sessions, $inboxConfig['interactive_limit']),
            'sessions_html' => UiView::sessions_html($sessions, $csrfToken, $this->flow_resets($sessions), $inboxConfig['task_url_template'], $listResult['dibs_cards'] ?? []),
            'bare_html' => UiView::bare_html($listResult['bare'] ?? [], $csrfToken),
            'away_html' => UiView::away_banner_html($inboxConfig['away']),
        ]);
    }

    /** Wake-up list as rendered rows, or with ?job=N one wake-up's full prompt (the rows only carry a preview). */
    public function wakes(): void
    {
        $this->start_readonly_json();

        if (isset($_GET['job'])) {
            $job = self::wake_job($_GET['job']);
            $result = $job === null ? ['ok' => false, 'message' => 'Needs an at job number'] : AgentClient::agent_call(['action' => 'launch_wake_show', 'job' => $job]);

            echo json_encode(($result['ok'] ?? false)
                ? ['ok' => true, 'prompt' => (string)($result['wake']['prompt'] ?? '')]
                : ['ok' => false, 'message' => (string)($result['message'] ?? 'Unknown error')]);

            return;
        }

        $request = ['action' => 'launch_wake_list'];
        $session = trim((string)($_GET['session'] ?? ''));

        if ($session !== '') {
            $request['target'] = $session;
        }

        $result = AgentClient::agent_call($request);

        if (!($result['ok'] ?? false)) {
            echo json_encode(['ok' => false, 'message' => (string)($result['message'] ?? 'Unknown error')]);

            return;
        }

        $wakes = is_array($result['wakes'] ?? null) ? $result['wakes'] : [];
        $truncated = !empty($result['truncated']);
        $nextAt = null;

        foreach ($wakes as $wake) {
            $at = is_array($wake) && is_numeric($wake['at'] ?? null) ? (int)$wake['at'] : 0;

            if ($at > 0 && ($nextAt === null || $at < $nextAt)) {
                $nextAt = $at;
            }
        }

        $out = ['ok' => true, 'count' => count($wakes), 'next_at' => $nextAt, 'wakes_html' => UiView::wakes_html($wakes, ($_GET['compact'] ?? '') === '1', $truncated)];

        if ($truncated) {
            $out['truncated'] = true;
        }

        echo json_encode($out);
    }

    public function historyRetention(): void
    {
        $this->renderRetention();
    }

    public function historyRetentionPost(): void
    {
        AuthService::start_app_session();
        if (!AuthService::same_origin_or_no_origin()) {
            http_response_code(403);
            echo 'Rejected: cross-origin request.';
            return;
        }
        AuthService::require_csrf();
        AuthService::close_app_session();
        $op = is_string($_POST['op'] ?? null) ? $_POST['op'] : '';
        $request = match ($op) {
            'approve' => ['action' => 'retention_approve'],
            'revoke' => ['action' => 'retention_revoke'],
            'keep' => ['action' => 'retention_pin', 'pinned' => true],
            'unkeep' => ['action' => 'retention_pin', 'pinned' => false],
            default => null,
        };
        $banner = $request === null ? ['ok' => false, 'message' => 'Unknown retention operation'] : AgentClient::agent_call($request + [
            'agent' => is_string($_POST['agent'] ?? null) ? $_POST['agent'] : '',
            'conversation_id' => is_string($_POST['conversation_id'] ?? null) ? $_POST['conversation_id'] : '',
        ]);
        $this->renderRetention($banner);
    }

    /** @param array<string, mixed>|null $banner */
    private function renderRetention(?array $banner = null): void
    {
        AuthService::start_app_session();
        $token = AuthService::csrf_token();
        AuthService::close_app_session();
        header('Cache-Control: private, no-store');
        echo UiView::history_retention_page([
            'result' => AgentClient::agent_call(['action' => 'retention_list']),
            'banner' => $banner, 'csrfToken' => $token,
            'embed' => ($_GET['embed'] ?? $_POST['embed'] ?? '') === '1',
        ]);
    }

    /** The History search page: a GET form, one host `history_search` call when a query is given, results rendered on the server. */
    public function historySearch(): void
    {
        AuthService::start_app_session();
        AuthService::close_app_session();
        header('Cache-Control: private, no-cache');

        $field = static fn (string $key): string => is_string($_GET[$key] ?? null) ? trim($_GET[$key]) : '';
        $form = ['q' => $field('q'), 'agent' => $field('agent'), 'workdir' => $field('workdir'), 'task' => $field('task'), 'since' => $field('since'), 'until' => $field('until')];
        $request = ['action' => 'history_search', 'q' => $form['q']];
        $error = null;

        foreach (['agent', 'workdir'] as $key) {
            if ($form[$key] !== '') {
                $request[$key] = $form[$key];
            }
        }
        if ($form['task'] !== '') {
            if (preg_match('/\A[1-9][0-9]{0,9}\z/', $form['task']) === 1) {
                $request['task_id'] = (int)$form['task'];
            } else {
                $error = 'Task must be a whole number of 1 or more.';
            }
        }
        foreach (['since' => 0, 'until' => 86399] as $key => $offset) {
            if ($form[$key] === '') {
                continue;
            }
            $day = preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $form[$key], $m) === 1 && checkdate((int)$m[2], (int)$m[3], (int)$m[1])
                ? gmmktime(0, 0, 0, (int)$m[2], (int)$m[3], (int)$m[1]) : false;
            if ($day === false) {
                $error = ucfirst($key) . ' must be a date as YYYY-MM-DD.';
            } else {
                $request[$key] = $day + $offset;
            }
        }
        if (mb_strlen($form['q']) > 200) {
            $error = 'The query is limited to 200 characters.';
        }

        $result = null;
        if ($form['q'] !== '' && $error === null) {
            $result = AgentClient::agent_call($request);
        }

        echo UiView::history_search_page(['form' => $form, 'result' => $result, 'error' => $error, 'embed' => ($_GET['embed'] ?? '') === '1']);
    }

    public function attention(): void
    {
        AuthService::start_app_session();
        $csrfToken = AuthService::csrf_token();
        AuthService::close_app_session();
        header('Cache-Control: private, no-cache');

        $all = ($_GET['all'] ?? '') === '1';
        echo UiView::attention_page([
            'result' => AgentClient::agent_call(['action' => 'attention']),
            'projects' => $all ? AgentClient::agent_call(['action' => 'project_status']) : null,
            'all' => $all,
            'embed' => ($_GET['embed'] ?? '') === '1',
            'csrfToken' => $csrfToken,
        ]);
    }

    public function attentionCount(): void
    {
        $this->start_readonly_json();
        $result = AgentClient::agent_call(['action' => 'attention_count']);
        $ok = ($result['ok'] ?? false) === true;
        echo json_encode(['ok' => $ok, 'count' => $ok && is_int($result['count'] ?? null) ? $result['count'] : null]);
    }

    /** The Loose ends page: one host `loose_ends` call, grouped by case and rendered on the server. */
    public function looseEnds(): void
    {
        AuthService::start_app_session();
        AuthService::close_app_session();
        header('Cache-Control: private, no-cache');

        $given = $_GET['days'] ?? null;
        $days = is_string($given) ? trim($given) : '';
        $request = ['action' => 'loose_ends'];
        $error = null;
        if ($given !== null && !is_string($given)) {
            $error = 'Days must be a whole number from 1 to 365.';
        } elseif ($days !== '') {
            if (preg_match('/\A[0-9]{1,3}\z/', $days) === 1 && (int)$days >= 1 && (int)$days <= 365) {
                $request['days'] = (int)$days;
            } else {
                $error = 'Days must be a whole number from 1 to 365.';
            }
        }

        echo UiView::loose_ends_page([
            'days' => $days,
            'result' => $error === null ? AgentClient::agent_call($request) : null,
            'error' => $error,
            'embed' => ($_GET['embed'] ?? '') === '1',
        ]);
    }

    /** The Project status page: one card per project plus the cross-project stale list, from the host agent's cached page. */
    public function projectStatus(): void
    {
        AuthService::start_app_session();
        AuthService::close_app_session();
        // The page is a cached snapshot with its own "as of" line; a browser copy older than that would contradict it.
        header('Cache-Control: private, no-cache');

        echo UiView::project_status_page([
            'result' => AgentClient::agent_call(['action' => 'project_status']),
            'embed' => ($_GET['embed'] ?? '') === '1',
        ]);
    }

    /** The same body as the page, as JSON: the page replaces itself with it while the host agent refreshes a stale cache. */
    public function projectStatusData(): void
    {
        $this->start_readonly_json();

        $result = AgentClient::agent_call(['action' => 'project_status']);

        echo json_encode([
            'ok' => ($result['ok'] ?? false) === true,
            'stale' => ($result['cache']['stale'] ?? false) === true,
            'html' => UiView::project_status_html($result),
        ]);
    }

    /** One project's 7-day timeline as rendered markup; the key is only a lookup, the host agent decides what it names. */
    public function projectTimeline(): void
    {
        $this->start_readonly_json();

        $project = substr(trim((string)($_GET['project'] ?? '')), 0, 100);
        $result = AgentClient::agent_call(['action' => 'project_timeline', 'project' => $project]);

        echo json_encode(($result['ok'] ?? false) === true
            ? ['ok' => true, 'html' => UiView::project_timeline_html($result)]
            : ['ok' => false, 'message' => (string)($result['message'] ?? 'Unknown error')]);
    }

    /** A valid at job number: ASCII digits, no leading zero. */
    private static function wake_job(mixed $value): ?int
    {
        return is_string($value) && preg_match('/^[1-9][0-9]*$/', $value) === 1 && (string)(int)$value === $value ? (int)$value : null;
    }

    /** @return array<string, mixed> */
    private function wake_cancel(): array
    {
        $job = self::wake_job($_POST['job'] ?? null);

        return $job === null
            ? ['ok' => false, 'message' => 'Needs an at job number']
            : $this->agent_plain(['action' => 'launch_wake_cancel', 'job' => $job]);
    }

    /** @return array<string, mixed> */
    private function wake_edit(): array
    {
        $job = self::wake_job($_POST['job'] ?? null);

        return $job === null
            ? ['ok' => false, 'message' => 'Needs an at job number']
            : $this->agent_plain([
                'action' => 'launch_wake_edit',
                'job' => $job,
                'at' => (int)($_POST['at'] ?? 0),
                'message' => (string)($_POST['text'] ?? ''),
            ]);
    }

    /**
     * Lazy, like the classic one: a full transcript-directory scan is not
     * worth doing on every poll. A page at a time (100 rows) with the agent,
     * account and text filters applied by the host, so the browser never
     * receives thousands of rows it will not show.
     */
    public function archived(): void
    {
        $this->start_readonly_json();

        $limit = is_numeric($_GET['limit'] ?? null) ? max(1, min(500, (int)$_GET['limit'])) : 100;
        $offset = is_numeric($_GET['offset'] ?? null) ? max(0, (int)$_GET['offset']) : 0;
        $agent = is_string($_GET['agent'] ?? null) ? trim($_GET['agent']) : '';
        $profile = is_string($_GET['profile'] ?? null) ? trim($_GET['profile']) : '';
        $query = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';

        $result = AgentClient::agent_call([
            'action' => 'list_archived',
            'limit' => $limit,
            'offset' => $offset,
            'agent' => $agent,
            'profile' => $profile,
            'q' => $query,
        ]);

        if (!($result['ok'] ?? false)) {
            echo json_encode(['ok' => false, 'message' => (string)($result['message'] ?? 'Unknown error')]);

            return;
        }

        $rows = is_array($result['archived'] ?? null) ? $result['archived'] : [];
        $filtered = $agent !== '' || $profile !== '' || $query !== '';
        $html = $filtered && $rows === []
            ? '<p class="ui-muted ui-center">Nothing matches these filters.</p>'
            : UiView::archived_html($rows, AuthService::csrf_token());

        echo json_encode([
            'ok' => true,
            'archived_html' => $html,
            'offset' => (int)($result['offset'] ?? $offset),
            'count' => count($rows),
            'total' => (int)($result['total'] ?? count($rows)),
            'has_more' => (bool)($result['has_more'] ?? false),
            'facets' => is_array($result['facets'] ?? null) ? $result['facets'] : ['agents' => [], 'profiles' => []],
        ]);
    }

    /**
     * JSON twin of DashboardController::handleAction() for the actions the UI
     * dashboard offers. Same parameters, same host-agent calls; `redirect` is
     * set where the classic one answers with a Location header.
     */
    public function action(): void
    {
        $this->require_post_json();

        $result = match ((string)($_POST['action'] ?? '')) {
            'new' => $this->create_session(),
            'reviewer_new' => $this->create_reviewer(),
            'reviewer_status' => $this->reviewer_status(),
            'reviewer_reset' => $this->reviewer_reset(),
            'tags' => AgentClient::agent_call(['action' => 'tags_set', 'session' => (string)($_POST['session'] ?? ''), 'mode' => (string)($_POST['mode'] ?? ''), 'tags' => $_POST['tags'] ?? []]),
            'resume' => $this->resume_session(),
            'switch_runtime' => $this->agent_with_redirect([
                'action' => 'switch_runtime',
                'session' => (string)($_POST['session'] ?? ''),
                'runtime' => (string)($_POST['runtime'] ?? ''),
            ]),
            'mark_all_seen' => AgentClient::agent_call(['action' => 'mark_all_seen']),
            'dropped_resume' => $this->dropped_resume(),
            'attention_continue' => $this->attention_continue(),
            'attention_prefill' => $this->attention_prefill(),
            'ask_context' => AgentClient::agent_call(['action' => 'ask_context', 'session' => is_string($_POST['session'] ?? null) ? trim($_POST['session']) : '']),
            'bulk_check' => $this->bulk_check(),
            'bulk_send' => $this->bulk_send(),
            'bulk_wake_check' => $this->bulk_wake_check(),
            'bulk_wake_schedule' => $this->bulk_wake_schedule(),
            'canned_list' => AgentClient::agent_call(['action' => 'canned_list']),
            'canned_save' => $this->canned_save(),
            'canned_move' => $this->canned_move(),
            'canned_delete' => $this->canned_delete(),
            'wake' => $this->agent_plain([
                'action' => 'launch_wake',
                'target' => (string)($_POST['session'] ?? ''),
                'at' => (int)($_POST['at'] ?? 0),
                'message' => (string)($_POST['text'] ?? ''),
            ]),
            'wake_cancel' => $this->wake_cancel(),
            'wake_edit' => $this->wake_edit(),
            'away_set' => $this->away_set(),
            'away_clear' => $this->away_reply(AgentClient::agent_call(['action' => 'away_clear'])),
            'digest' => AgentClient::agent_call(['action' => 'digest']),
            'flow_continuation' => AgentClient::agent_call(['action' => 'flow_continuation', 'session' => $_POST['session'] ?? null]),
            'flow_continue_rotate' => $this->flow_continue_rotate(),
            'flow_rotate' => $this->flow_rotate(),
            'flow_rotate_request' => $this->flow_rotate_request(),
            'flow_offer_dismiss' => $this->flow_offer_dismiss(),
            'flow_judge' => $this->flow_judge(),
            'flow_schedule' => $this->flow_schedule(),
            'kill' => $this->archive(['action' => 'launch_kill', 'target' => (string)($_POST['session'] ?? ''), 'force' => true]),
            'archive_idle' => $this->archive(['action' => 'launch_kill', 'target' => (string)($_POST['session'] ?? '')]),
            'take_over' => $this->take_over(),
            'take_over_confirm' => trim((string)($_POST['agent_session_id'] ?? '')) === ''
                ? ['ok' => false, 'message' => 'Pick a conversation to resume']
                : $this->agent_with_redirect([
                    'action' => 'launch_take_over',
                    'target' => (string)(int)($_POST['pid'] ?? 0),
                    'agent_session_id' => trim((string)($_POST['agent_session_id'] ?? '')),
                    'runtime' => 'headless',
                ]),
            'kill_bare' => $this->agent_plain(['action' => 'kill_bare', 'pid' => (int)($_POST['pid'] ?? 0)]),
            'cleanup' => $this->cleanup(),
            'install_hook' => $this->agent_plain(['action' => 'install_session_hook'], 'App hooks installed for Claude Code and Codex.'),
            'set_push_timer_interval' => $this->agent_plain(
                ['action' => 'set_push_timer_interval', 'seconds' => (int)($_POST['seconds'] ?? 0)],
                'Push-check interval set to ' . (int)($_POST['seconds'] ?? 0) . 's.'
            ),
            default => ['ok' => false, 'message' => 'Unknown action'],
        };

        echo json_encode($result);
    }

    /**
     * Read-only: the prompt and task the New Session form is prefilled with; the host re-validates both values.
     *
     * @return array<string, mixed>
     */
    private function attention_prefill(): array
    {
        $id = $_POST['plan_id'] ?? null;
        if (!is_string($id) || preg_match('/\A[1-9][0-9]{0,9}\z/', $id) !== 1) {
            return ['ok' => false, 'message' => 'A numeric plan id is required'];
        }
        $mode = $_POST['mode'] ?? null;
        if ($mode !== 'continue' && $mode !== 'manager') {
            return ['ok' => false, 'message' => 'The mode must be continue or manager'];
        }

        return AgentClient::agent_call(['action' => 'attention_prefill', 'plan_id' => $id, 'mode' => $mode]);
    }

    /** @return array<string, mixed> */
    private function attention_continue(): array
    {
        $id = $_POST['plan_id'] ?? null;
        if (!is_string($id) || preg_match('/\A[1-9][0-9]{0,9}\z/', $id) !== 1) {
            return ['ok' => false, 'message' => 'A numeric plan id is required'];
        }

        return AgentClient::agent_call_attention_continue(['action' => 'attention_continue', 'plan_id' => $id]);
    }

    /**
     * The id is checked here only to keep junk off the socket; the host re-validates it and reads the workdir itself.
     *
     * @return array<string, mixed>
     */
    private function dropped_resume(): array
    {
        $id = $_POST['task_id'] ?? null;

        if (!is_string($id) || preg_match('/\A[1-9][0-9]{0,9}\z/', $id) !== 1) {
            return ['ok' => false, 'message' => 'A numeric task id is required'];
        }

        return AgentClient::agent_call(['action' => 'dropped_resume', 'task_id' => $id]);
    }

    /** @return array<string, mixed> */
    private function bulk_check(): array
    {
        $sessions = $_POST['sessions'] ?? null;

        return is_array($sessions)
            ? AgentClient::agent_call(['action' => 'bulk_check', 'sessions' => array_values($sessions)])
            : ['ok' => false, 'message' => 'Select at least one session'];
    }

    /** @return array<string, mixed> */
    private function bulk_send(): array
    {
        $session = $_POST['session'] ?? null;
        $text = $_POST['text'] ?? null;
        $roster = $_POST['roster'] ?? [];
        $includeWorking = self::posted_flag('include_working');

        if (!is_string($session) || !is_string($text) || !is_array($roster) || $includeWorking === null) {
            return ['ok' => false, 'message' => 'Malformed send request'];
        }

        return AgentClient::agent_call(['action' => 'bulk_send', 'session' => $session, 'text' => $text, 'roster' => array_values($roster), 'include_working' => $includeWorking]);
    }

    /** @return array<string, mixed> */
    private function bulk_wake_check(): array
    {
        $sessions = $_POST['sessions'] ?? null;
        return is_array($sessions)
            ? AgentClient::agent_call(['action' => 'bulk_wake_check', 'sessions' => array_values($sessions)])
            : ['ok' => false, 'message' => 'Select at least one session'];
    }

    /** @return array<string, mixed> */
    private function bulk_wake_schedule(): array
    {
        $session = $_POST['session'] ?? null;
        $conversation = $_POST['conversation'] ?? null;
        $at = $_POST['at'] ?? null;
        $text = $_POST['text'] ?? null;
        if (!is_string($session) || !is_string($conversation) || !is_string($at) || !is_string($text)) {
            return ['ok' => false, 'message' => 'Malformed schedule request'];
        }
        $mode = $_POST['mode'] ?? 'custom';
        if (!is_string($mode) || !in_array($mode, ['custom', 'reset'], true)) {
            return ['ok' => false, 'message' => 'Malformed schedule request'];
        }
        $request = ['action' => 'bulk_wake_schedule', 'session' => $session, 'conversation' => $conversation, 'at' => $at, 'text' => $text, 'mode' => $mode];
        if ($mode === 'reset') {
            foreach (['expected_agent', 'expected_profile', 'expected_reset'] as $field) {
                if (!is_string($_POST[$field] ?? null)) {
                    return ['ok' => false, 'message' => 'Malformed schedule request'];
                }
                $request[$field] = $_POST[$field];
            }
        }
        return AgentClient::agent_call_wake_schedule($request);
    }

    /** @return array<string, mixed> */
    private function canned_save(): array
    {
        $text = $_POST['text'] ?? null;
        $name = $_POST['name'] ?? null;
        $flag = self::posted_flag('include_recipients');
        $id = self::posted_id();

        if (!is_string($text) || ($name !== null && !is_string($name)) || $flag === null || (isset($_POST['id']) && $id === null)) {
            return ['ok' => false, 'message' => 'Malformed saved message'];
        }

        return AgentClient::agent_call(['action' => 'canned_save', 'text' => $text, 'include_recipients' => $flag, 'id' => $id] + ($name === null ? [] : ['name' => $name]));
    }

    /** @return array<string, mixed> */
    private function canned_move(): array
    {
        $id = self::posted_id();
        $direction = $_POST['direction'] ?? null;

        return $id !== null && is_string($direction)
            ? AgentClient::agent_call(['action' => 'canned_move', 'id' => $id, 'direction' => $direction])
            : ['ok' => false, 'message' => 'Malformed move request'];
    }

    /** @return array<string, mixed> */
    private function canned_delete(): array
    {
        $id = self::posted_id();

        return $id !== null
            ? AgentClient::agent_call(['action' => 'canned_delete', 'id' => $id])
            : ['ok' => false, 'message' => 'Unknown saved message'];
    }

    /** A checkbox field: absent is false, `1` is true, anything else is null (malformed). */
    private static function posted_flag(string $field): ?bool
    {
        if (!isset($_POST[$field])) {
            return false;
        }

        return $_POST[$field] === '1' ? true : null;
    }

    private static function posted_id(): ?int
    {
        $id = $_POST['id'] ?? null;

        return is_string($id) && preg_match('/^[1-9][0-9]{0,17}$/D', $id) === 1 ? (int)$id : null;
    }

    /**
     * Start or update away. The browser worked the return time out in its own zone and posts it as unix seconds (empty for
     * none); a value the host would refuse is refused here without a call, and the host checks it again.
     *
     * @return array<string, mixed>
     */
    private function away_set(): array
    {
        $posted = $_POST['until'] ?? '';
        $now = time();
        $until = null;

        if ($posted !== '') {
            $until = is_string($posted) && preg_match('/^[0-9]{1,12}$/D', $posted) === 1 ? (int)$posted : 0;

            if ($until <= $now || $until > $now + 30 * 86400) {
                return ['ok' => false, 'message' => 'The return time must be later than now and at most 30 days ahead'];
            }
        }

        $note = is_string($_POST['note'] ?? null) ? trim($_POST['note']) : '';

        return $this->away_reply(AgentClient::agent_call(['action' => 'away_set', 'until' => $until, 'note' => $note === '' ? null : $note]));
    }

    /**
     * The host's away reply without its session snapshot, which the page never reads.
     *
     * @param array<string, mixed> $reply
     * @return array<string, mixed>
     */
    private function away_reply(array $reply): array
    {
        if (is_array($reply['away'] ?? null)) {
            unset($reply['away']['snapshot']);
        }

        return $reply;
    }

    /**
     * The source asks for its own handoff and rotates itself; the page stays on the source, which is the
     * one running that turn.
     *
     * @return array<string, mixed>
     */
    private function flow_continue_rotate(): array
    {
        $params = ['action' => 'flow_continue_rotate', 'session' => $_POST['session'] ?? null];
        foreach (['agent', 'profile'] as $key) {
            if (is_string($_POST[$key] ?? null) && trim($_POST[$key]) !== '') { $params[$key] = trim($_POST[$key]); }
        }
        $result = AgentClient::agent_call($params);
        if (($result['ok'] ?? false) === true && is_string($result['session'] ?? null) && $result['session'] !== '') {
            $result['redirect'] = '/session?session=' . urlencode($result['session']);
        }
        return $result;
    }

    /** @return array<string, mixed> */
    private function flow_rotate_request(): array
    {
        return $this->agent_plain(['action' => 'flow_rotate_request', 'session' => (string)($_POST['session'] ?? '')]);
    }

    /**
     * Start the receiver of the offer's handoff. The host reports the new session in its `session` key,
     * so the page opens that session rather than staying on the source.
     *
     * @return array<string, mixed>
     */
    private function flow_rotate(): array
    {
        $handoff = trim((string)($_POST['handoff_id'] ?? ''));

        if (preg_match('/^[0-9]+$/D', $handoff) !== 1) {
            return ['ok' => false, 'message' => 'A handoff id of digits is required to start the receiver'];
        }

        $params = [
            'action' => 'flow_rotate',
            'session' => (string)($_POST['session'] ?? ''),
            'handoff_id' => $handoff,
        ];

        foreach (['agent', 'profile'] as $key) {
            $value = trim((string)($_POST[$key] ?? ''));

            if ($value !== '') {
                $params[$key] = $value;
            }
        }

        $result = AgentClient::agent_call($params);
        $ok = (bool)($result['ok'] ?? false);
        $out = ['ok' => $ok, 'message' => (string)($result['message'] ?? ($ok ? 'Receiver started' : 'Unknown error'))];

        if ($ok && is_string($result['session'] ?? null) && $result['session'] !== '') {
            $out['redirect'] = '/session?session=' . urlencode($result['session']);
        }

        return $out;
    }

    /**
     * Dismiss the source's live offer, so the band stops asking (Continue here, Wait for reset).
     *
     * @return array<string, mixed>
     */
    private function flow_offer_dismiss(): array
    {
        $result = AgentClient::agent_call([
            'action' => 'flow_offer_dismiss',
            'self' => (string)($_POST['session'] ?? ''),
        ]);

        return ['ok' => (bool)($result['ok'] ?? false), 'message' => (string)($result['message'] ?? '')];
    }

    /**
     * Each profile's stored quota reset time, asked of the host only when a rendered row draws a PARK or
     * WAIT band. A host that cannot answer leaves the band without reset buttons.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<string, mixed>
     */
    private function flow_resets(array $rows): array
    {
        if (!UiView::wants_resets($rows)) {
            return [];
        }

        $reply = AgentClient::agent_call(['action' => 'flow_resets']);

        return ($reply['ok'] ?? false) === true ? $reply : [];
    }

    /**
     * The tap on a Wait for reset button: the one place the UI asks for a job, and `approved` is set here,
     * never taken from the page. The host re-checks the reset time, so a stale button is refused.
     *
     * @return array<string, mixed>
     */
    private function flow_schedule(): array
    {
        $reset = $_POST['expected_reset_at'] ?? null;
        $params = [
            'action' => 'flow_schedule',
            'approved' => true,
            'agent' => (string)($_POST['agent'] ?? ''),
            'profile' => (string)($_POST['profile'] ?? ''),
            'expected_reset_at' => is_string($reset) && preg_match('/^[0-9]+$/D', $reset) === 1 ? (int)$reset : null,
        ];

        foreach (['session', 'handoff_id', 'plan_id', 'workdir'] as $key) {
            if (is_string($_POST[$key] ?? null) && $_POST[$key] !== '') {
                $params[$key] = $_POST[$key];
            }
        }

        $result = AgentClient::agent_call($params);
        $ok = (bool)($result['ok'] ?? false);

        return ['ok' => $ok, 'message' => (string)($result['message'] ?? ($ok ? 'Scheduled' : 'Unknown error'))]
            + ($ok ? ['job' => $result['job'] ?? null, 'at' => $result['at'] ?? null, 'existing' => (bool)($result['existing'] ?? false)] : []);
    }

    /**
     * The one small model call for a close call; its decision comes back under its own `flow` key.
     *
     * @return array<string, mixed>
     */
    private function flow_judge(): array
    {
        $result = AgentClient::agent_call(['action' => 'flow_judge', 'session' => (string)($_POST['session'] ?? '')]);

        if (!($result['ok'] ?? false)) {
            return ['ok' => false, 'message' => (string)($result['message'] ?? 'Unknown error')];
        }

        unset($result['ok']);

        return ['ok' => true, 'flow' => $result];
    }

    /** @return array<string, mixed> */
    private function create_session(): array
    {
        $params = [
            'action' => 'create',
            'tags' => $_POST['tags'] ?? '',
            'workdir' => trim((string)($_POST['workdir'] ?? '')),
            'enable_task_tools' => ($_POST['enable_task_tools'] ?? '') === '1',
            'starting_mode' => trim((string)($_POST['starting_mode'] ?? '')),
            'agent' => trim((string)($_POST['agent'] ?? '')),
        ];

        $model = trim((string)($_POST['model'] ?? ''));

        if ($model !== '') {
            $params['model'] = $model;
            $params['model_provider'] = trim((string)($_POST['model_provider'] ?? ''));
        }

        $profile = trim((string)($_POST['profile'] ?? ''));

        if ($profile !== '') {
            $params['profile'] = $profile;
        }

        $task = is_string($_POST['task_id'] ?? null) ? trim($_POST['task_id']) : (isset($_POST['task_id']) ? 'invalid' : '');

        if ($task !== '') {
            if (preg_match('/\A[1-9][0-9]{0,9}\z/', $task) !== 1) {
                return ['ok' => false, 'message' => 'Dibs task must be a Dibs id, digits only'];
            }

            $params['task_id'] = (int)$task;
        }

        $noTask = is_string($_POST['no_task_reason'] ?? null) ? trim($_POST['no_task_reason']) : '';

        if ($noTask !== '') {
            $params['no_task_reason'] = $noTask;
        }

        // The UI runs everything headless; Antigravity is tmux-only, so it cannot be created here.
        if ($params['agent'] === 'antigravity') {
            return ['ok' => false, 'message' => 'Antigravity needs a terminal and is not available in this UI.'];
        }

        if ($params['agent'] === 'claude') {
            $params['runtime'] = 'headless';
        }

        $prompt = trim((string)($_POST['prompt'] ?? ''));

        if ($prompt === '') {
            return $this->agent_with_redirect($params, 'Created session');
        }

        $created = $this->agent_with_redirect($params, 'Created session');
        $name = (string)(parse_url((string)($created['redirect'] ?? ''), PHP_URL_QUERY) ?? '');
        parse_str($name, $query);

        if (!($created['ok'] ?? false) || !is_string($query['session'] ?? null)) {
            return $created;
        }

        $sent = AgentClient::agent_call(['action' => 'send_message', 'session' => $query['session'], 'text' => $prompt, 'attachment_paths' => []]);

        if (!($sent['ok'] ?? false)) {
            $created['notice'] = trim('Session created, but the first message was not sent: ' . (string)($sent['message'] ?? 'unknown error') . ' ' . (string)($created['notice'] ?? ''));
        }

        return $created;
    }

    /** @return array<string,mixed> */
    private function create_reviewer(): array
    {
        $workdir = $_POST['workdir'] ?? null;
        $agent = $_POST['agent'] ?? null;
        $prompt = $_POST['prompt'] ?? null;
        if (!is_string($workdir) || trim($workdir) === '' || !str_starts_with(trim($workdir), '/') || str_contains($workdir, "\0")
            || !is_string($agent) || !isset(UiView::AGENT_OPTIONS[$agent]) || $agent === 'antigravity'
            || !is_string($prompt) || trim($prompt) === '' || !mb_check_encoding($prompt, 'UTF-8')) {
            return ['ok' => false, 'unknown' => false, 'message' => 'Choose a valid agent and working directory and write a review prompt'];
        }
        foreach (['profile', 'model', 'model_provider', 'starting_mode', 'tags'] as $field) {
            if (isset($_POST[$field]) && !is_string($_POST[$field])) {
                return ['ok' => false, 'unknown' => false, 'message' => 'Malformed reviewer settings'];
            }
        }
        $tools = self::posted_flag('enable_task_tools');
        if ($tools === null) {
            return ['ok' => false, 'unknown' => false, 'message' => 'Malformed reviewer settings'];
        }
        $params = [
            'action' => 'create', 'workdir' => trim($workdir), 'agent' => $agent,
            'tags' => $_POST['tags'] ?? '', 'starting_mode' => trim((string)($_POST['starting_mode'] ?? '')),
            'enable_task_tools' => $tools,
        ];
        if ($agent === 'claude') { $params['runtime'] = 'headless'; }
        foreach (['profile', 'model', 'model_provider'] as $field) {
            $value = trim((string)($_POST[$field] ?? ''));
            if ($value !== '') { $params[$field] = $value; }
        }

        // Reserve under the browser session lock, then release it before any
        // host call so other requests can inspect the in-flight launch.
        $reserved = self::reviewer_reserve();
        if (!is_string($reserved['token'] ?? null)) {
            return $reserved;
        }
        $token = $reserved['token'];
        // A disconnected browser must not prevent final state from being saved.
        ignore_user_abort(true);
        $created = AgentClient::agent_call_reviewer($params);
        if (($created['ok'] ?? null) !== true) {
            $failedLink = self::reviewer_session_link($created['name'] ?? null);
            $out = [
                'ok' => false, 'unknown' => (bool)($created['unknown'] ?? false),
                'message' => (string)($created['message'] ?? 'Could not create the reviewer'),
            ];
            if ($failedLink !== null) {
                $out['redirect'] = $failedLink;
                $out['message'] = 'The reviewer may have been created. Open the session and check before trying again.';
            }
            if ($out['unknown'] === true || $failedLink !== null) {
                self::reviewer_save($token, ['state' => 'unknown', 'unknown' => true, 'message' => $out['message']] + ($failedLink !== null ? ['redirect' => $failedLink] : []));
            } else {
                self::reviewer_clear($token);
            }
            return $out;
        }
        $name = $created['name'] ?? null;
        $redirect = self::reviewer_session_link($name);
        if ($redirect === null || !is_string($name)) {
            $message = 'A reviewer may have started, but its session name was not returned. Check sessions before trying again.';
            self::reviewer_save($token, ['state' => 'unknown', 'unknown' => true, 'message' => $message]);
            return ['ok' => false, 'unknown' => true, 'message' => $message];
        }

        $pendingMessage = 'The reviewer was created; its first message may still be sending. Open the session and check before retrying.';
        if (!self::reviewer_save($token, ['state' => 'created', 'unknown' => true, 'redirect' => $redirect, 'message' => $pendingMessage])) {
            // A reset fences this worker, and an unpersisted link must never be
            // followed by a first-message dispatch.
            return ['ok' => false, 'unknown' => true, 'redirect' => $redirect, 'message' => 'The reviewer was created, but its launch record changed or could not be saved. Open the session and check it.'];
        }
        $sent = AgentClient::agent_call_reviewer(['action' => 'send_message', 'session' => $name, 'text' => $prompt, 'attachment_paths' => []]);
        if (($sent['ok'] ?? null) !== true) {
            $out = [
                'ok' => false, 'unknown' => (bool)($sent['unknown'] ?? false), 'redirect' => $redirect,
                'message' => ($sent['unknown'] ?? false)
                    ? 'The reviewer was created, but its first message may not have been delivered. Open the session and check before retrying.'
                    : 'The reviewer was created, but its first message was not sent. Open the session to continue.',
            ];
            self::reviewer_save($token, ['state' => ($out['unknown'] ? 'unknown' : 'failed'), 'unknown' => $out['unknown'], 'redirect' => $redirect, 'message' => $out['message']]);
            return $out;
        }
        if (!self::reviewer_save($token, ['state' => 'sent', 'unknown' => false, 'redirect' => $redirect, 'message' => 'Created reviewer'])) {
            return ['ok' => false, 'unknown' => true, 'redirect' => $redirect, 'message' => 'The reviewer was created; open the session to check its first message.'];
        }
        return ['ok' => true, 'redirect' => $redirect, 'message' => 'Created reviewer'];
    }

    /** @return array<string,mixed> */
    private static function reviewer_reserve(): array
    {
        @AuthService::start_app_session();
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return ['ok' => false, 'unknown' => false, 'message' => 'Could not save a reviewer launch record; nothing was sent'];
        }
        $current = $_SESSION['reviewer_launch'] ?? null;
        if (is_array($current)) {
            $out = ['ok' => false, 'unknown' => true, 'message' => 'A reviewer launch is already recorded. Check it before starting another.'];
            if (is_string($current['redirect'] ?? null)) { $out['redirect'] = $current['redirect']; }
            session_write_close();
            return $out;
        }
        try {
            $token = bin2hex(random_bytes(16));
        } catch (\Throwable) {
            session_write_close();
            return ['ok' => false, 'unknown' => false, 'message' => 'Could not reserve the reviewer launch; nothing was sent'];
        }
        $_SESSION['reviewer_launch'] = ['token' => $token, 'state' => 'pending', 'unknown' => true, 'message' => 'A reviewer may be starting. Check sessions before trying again.'];
        if (!session_write_close()) {
            return ['ok' => false, 'unknown' => false, 'message' => 'Could not save a reviewer launch record; nothing was sent'];
        }
        return ['token' => $token];
    }

    /** @param array<string,mixed> $state */
    private static function reviewer_save(string $token, array $state): bool
    {
        @AuthService::start_app_session();
        if (session_status() !== PHP_SESSION_ACTIVE) { return false; }
        $current = $_SESSION['reviewer_launch'] ?? null;
        if (!is_array($current) || ($current['token'] ?? null) !== $token) {
            session_write_close();
            return false;
        }
        $_SESSION['reviewer_launch'] = ['token' => $token] + $state;
        return session_write_close();
    }

    private static function reviewer_clear(string $token): bool
    {
        @AuthService::start_app_session();
        if (session_status() !== PHP_SESSION_ACTIVE) { return false; }
        $current = $_SESSION['reviewer_launch'] ?? null;
        if (!is_array($current) || ($current['token'] ?? null) !== $token) {
            session_write_close();
            return false;
        }
        unset($_SESSION['reviewer_launch']);
        return session_write_close();
    }

    /** @return array<string,mixed> */
    private function reviewer_status(): array
    {
        header('Cache-Control: no-store');
        @AuthService::start_app_session();
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return ['ok' => false, 'message' => 'Could not read the reviewer launch record'];
        }
        $current = $_SESSION['reviewer_launch'] ?? null;
        if (is_array($current)) { unset($current['token']); }
        if (!session_write_close()) {
            return ['ok' => false, 'message' => 'Could not read the reviewer launch record'];
        }
        return ['ok' => true, 'launch' => is_array($current) ? $current : null];
    }

    /** @return array<string,mixed> */
    private function reviewer_reset(): array
    {
        if (($_POST['confirmed'] ?? null) !== '1') {
            return ['ok' => false, 'message' => 'Confirm that you checked the previous reviewer launch'];
        }
        @AuthService::start_app_session();
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return ['ok' => false, 'message' => 'Could not reset the reviewer launch record'];
        }
        unset($_SESSION['reviewer_launch']);
        return session_write_close()
            ? ['ok' => true, 'message' => 'Reviewer launch record cleared']
            : ['ok' => false, 'message' => 'Could not reset the reviewer launch record'];
    }

    private static function reviewer_session_link(mixed $name): ?string
    {
        if (!is_string($name) || trim($name) === '' || strlen($name) > 200
            || !mb_check_encoding($name, 'UTF-8') || preg_match('/[\x00-\x1f\x7f]/', $name)) {
            return null;
        }
        return '/session?session=' . urlencode($name);
    }

    /** @return array<string, mixed> */
    private function resume_session(): array
    {
        $params = [
            'action' => 'resume',
            'workdir' => trim((string)($_POST['workdir'] ?? '')),
            'agent_session_id' => trim((string)($_POST['agent_session_id'] ?? '')),
        ];

        $profile = trim((string)($_POST['profile'] ?? ''));

        if ($profile !== '') {
            $params['profile'] = $profile;
        }

        $params['runtime'] = 'headless';

        return $this->agent_with_redirect($params);
    }

    /**
     * A bare Claude process becomes a headless session. A confident match is
     * already stopped and resumed (redirect); otherwise nothing was killed and
     * the candidates come back for the page to let a human pick.
     *
     * @return array<string, mixed>
     */
    private function take_over(): array
    {
        $result = AgentClient::agent_call(['action' => 'launch_take_over', 'target' => (string)(int)($_POST['pid'] ?? 0), 'runtime' => 'headless']);

        if (!($result['ok'] ?? false) || !($result['needs_choice'] ?? false)) {
            $out = ['ok' => (bool)($result['ok'] ?? false), 'message' => (string)($result['message'] ?? 'Taken over')];

            if (($out['ok']) && is_string($result['name'] ?? null) && $result['name'] !== '') {
                $out['redirect'] = '/session?session=' . urlencode($result['name']);
            }

            return $out;
        }

        return [
            'ok' => true,
            'needs_choice' => true,
            'pid' => (int)$result['pid'],
            'workdir' => (string)$result['workdir'],
            'candidates' => $result['candidates'] ?? [],
            'suggested_agent_session_id' => $result['suggested_agent_session_id'] ?? null,
        ];
    }

    /** @return array<string, mixed> */
    private function cleanup(): array
    {
        $result = AgentClient::agent_call(['action' => 'cleanup']);
        $killed = $result['killed'] ?? [];
        $failed = $result['failed'] ?? [];
        $kept = $result['kept'] ?? [];
        $unfinished = $result['unfinished'] ?? [];
        $message = count($killed) > 0 ? 'Killed: ' . implode(', ', $killed) : 'No sessions inactive for more than 12h';

        if (!empty($kept)) {
            $message .= ' (kept pinned: ' . implode(', ', $kept) . ')';
        }

        if (!empty($unfinished)) {
            $message .= ' (kept unfinished: ' . implode(', ', $unfinished) . ')';
        }

        if (!empty($failed)) {
            $message .= ' (failed to kill: ' . implode(', ', $failed) . ')';
        }

        return ['ok' => (bool)($result['ok'] ?? false), 'message' => $message];
    }

    /**
     * The host validates force_archive; an empty one is left off so the archive guard still runs. A guard refusal keeps
     * needs_archive_confirm and archive_guard so the page can ask for a confirmation and resend.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function archive(array $params): array
    {
        $reason = $_POST['force_archive'] ?? null;
        if (is_string($reason) && $reason !== '') {
            $params['force_archive'] = $reason;
        }
        $result = AgentClient::agent_call($params);
        $ok = (bool)($result['ok'] ?? false);
        $out = ['ok' => $ok, 'message' => (string)($result['message'] ?? 'Unknown error')];
        if (!$ok && ($result['needs_archive_confirm'] ?? null) === true) {
            $out['needs_archive_confirm'] = true;
            $out['archive_guard'] = is_array($result['archive_guard'] ?? null) ? $result['archive_guard'] : null;
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function agent_plain(array $params, ?string $okMessage = null): array
    {
        $result = AgentClient::agent_call($params);
        $ok = (bool)($result['ok'] ?? false);

        return ['ok' => $ok, 'message' => $ok && $okMessage !== null ? $okMessage : (string)($result['message'] ?? 'Unknown error')];
    }

    /**
     * A call that lands on a live session: the page opens it ((in the UI)
     * session page) instead of just showing a message.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function agent_with_redirect(array $params, ?string $okMessage = null): array
    {
        $result = AgentClient::agent_call($params);
        $ok = (bool)($result['ok'] ?? false);
        $out = ['ok' => $ok, 'message' => $ok && $okMessage !== null ? $okMessage : (string)($result['message'] ?? 'Unknown error')];

        if ($ok && is_string($result['name'] ?? null) && $result['name'] !== '') {
            $out['redirect'] = '/session?session=' . urlencode($result['name']);
        }

        if ($ok && is_string($result['warning'] ?? null) && $result['warning'] !== '') {
            $out['notice'] = $result['warning'];
        }

        return $out;
    }
}
