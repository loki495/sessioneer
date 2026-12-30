<?php

declare(strict_types=1);

use App\Controllers\BrowseController;
use App\Controllers\DashboardController;
use App\Controllers\McpController;
use App\Controllers\OAuthController;
use App\Controllers\PushController;
use App\Controllers\QuotaController;
use App\Controllers\SessionController;
use App\Controllers\UploadController;
use App\Controllers\UiController;
use App\Http\Router;

$router = new Router();

$router->post('/api/quick-prompt', [\App\Controllers\QuickPromptController::class, 'submit']);
$router->get('/api/quick-prompt', [\App\Controllers\QuickPromptController::class, 'submit']);

// Shortcuts API: ids travel in the query string or JSON body because the router matches exact paths only.
// Each path registers both verbs so a wrong verb gets the controller's JSON 405, not a bare 404.
// Closure scope: this file is included into public/index.php, whose own $path must not be overwritten.
(static function (Router $router): void {
    foreach (['sessions' => 'sessions', 'session' => 'session', 'messages' => 'message', 'answers' => 'answer', 'rename' => 'rename'] as $segment => $action) {
        foreach (['get', 'post'] as $verb) {
            $router->$verb('/api/shortcuts/v1/' . $segment, [\App\Controllers\ShortcutsController::class, $action]);
        }
    }
})($router);

// MCP gateway + OAuth: all bypass the cookie session and CSRF. /mcp registers both verbs so a
// wrong verb reaches the controller's 405 (not a bare 404); public/index.php also falls back to
// the GET handler for any other verb on /mcp.
$router->get('/.well-known/oauth-protected-resource', [OAuthController::class, 'protectedResource']);
$router->get('/.well-known/oauth-protected-resource/mcp', [OAuthController::class, 'protectedResource']);
$router->get('/.well-known/oauth-authorization-server', [OAuthController::class, 'authorizationServer']);
$router->post('/oauth/register', [OAuthController::class, 'register']);
$router->get('/oauth/authorize', [OAuthController::class, 'authorize']);
$router->post('/oauth/authorize', [OAuthController::class, 'authorize']);
$router->post('/oauth/token', [OAuthController::class, 'token']);
$router->post('/mcp', [McpController::class, 'handle']);
$router->get('/mcp', [McpController::class, 'handle']);

// Every endpoint that's POST-only in behavior also registers a GET route
// to the same method - the method's own require_post_json() call is what
// actually produces the 405, not the router. Keeps that 405 (rather than
// public/index.php's 404 for a route with no match at all) for a GET to
// one of these paths.

$router->get('/', [UiController::class, 'index']);


$router->get('/session', [UiController::class, 'session']);
$router->get('/archived-session', [UiController::class, 'archivedSession']);

$router->get('/history', [UiController::class, 'history']);
$router->get('/archived-history', [UiController::class, 'archivedHistory']);
$router->get('/fragment', [UiController::class, 'fragment']);
$router->get('/archived', [UiController::class, 'archived']);
$router->get('/wakes', [UiController::class, 'wakes']);
$router->get('/history-retention', [UiController::class, 'historyRetention']);
$router->post('/history-retention', [UiController::class, 'historyRetentionPost']);
$router->get('/history-search', [UiController::class, 'historySearch']);
$router->get('/attention', [UiController::class, 'attention']);
$router->get('/attention-count', [UiController::class, 'attentionCount']);
$router->get('/loose-ends', [UiController::class, 'looseEnds']);
$router->get('/project-status', [UiController::class, 'projectStatus']);
$router->get('/project-status-data', [UiController::class, 'projectStatusData']);
$router->get('/project-timeline', [UiController::class, 'projectTimeline']);
$router->get('/action', [UiController::class, 'action']);
$router->post('/action', [UiController::class, 'action']);

// Former /v2 URLs: pages redirect to the plain ones; the JSON endpoints stay as aliases because an
// already-open page or a cached script still calls them.
$router->get('/v2', [UiController::class, 'redirectPage']);
$router->get('/v2/', [UiController::class, 'redirectPage']);
$router->get('/v2/session', [UiController::class, 'redirectPage']);
$router->get('/v2/archived-session', [UiController::class, 'redirectPage']);
$router->get('/v2/history', [UiController::class, 'history']);
$router->get('/v2/archived-history', [UiController::class, 'archivedHistory']);
$router->get('/v2/fragment', [UiController::class, 'fragment']);
$router->get('/v2/archived', [UiController::class, 'archived']);
$router->get('/v2/action', [UiController::class, 'action']);
$router->post('/v2/action', [UiController::class, 'action']);

$router->get('/sessions_list.php', [DashboardController::class, 'list']);
$router->get('/search_sessions.php', [DashboardController::class, 'search']);


$router->get('/session_detail.php', [SessionController::class, 'detail']);
$router->get('/session_plan_files.php', [SessionController::class, 'planFiles']);
$router->get('/session_plan_file.php', [SessionController::class, 'planFileContent']);
$router->get('/session_todo_file.php', [SessionController::class, 'todoFile']);
$router->get('/session_file.php', [SessionController::class, 'localFile']);
$router->get('/session_file_raw.php', [SessionController::class, 'localFileRaw']);
$router->get('/session_attachment.php', [SessionController::class, 'attachment']);
$router->get('/session_search.php', [SessionController::class, 'search']);

$router->get('/archived_session_attachment.php', [SessionController::class, 'archivedAttachment']);
$router->get('/archived_session_search.php', [SessionController::class, 'archivedSearch']);

$router->get('/session_send.php', [SessionController::class, 'send']);
$router->post('/session_send.php', [SessionController::class, 'send']);
$router->post('/session_rename.php', [SessionController::class, 'rename']);
$router->post('/session_tags.php', [SessionController::class, 'tags']);
$router->post('/session_star.php', [SessionController::class, 'star']);
$router->post('/session_pin.php', [SessionController::class, 'pin']);
$router->get('/session_mode.php', [SessionController::class, 'setMode']);
$router->post('/session_mode.php', [SessionController::class, 'setMode']);
$router->get('/session_effort.php', [SessionController::class, 'setEffort']);
$router->post('/session_effort.php', [SessionController::class, 'setEffort']);
$router->get('/session_model.php', [SessionController::class, 'setModel']);
$router->post('/session_model.php', [SessionController::class, 'setModel']);
$router->get('/session_antigravity_model.php', [SessionController::class, 'setAntigravityModel']);
$router->post('/session_antigravity_model.php', [SessionController::class, 'setAntigravityModel']);
$router->get('/session_list_models.php', [SessionController::class, 'listModels']);
$router->get('/session_list_claude_profiles.php', [SessionController::class, 'listClaudeProfiles']);
$router->get('/session_escape.php', [SessionController::class, 'escape']);
$router->post('/session_escape.php', [SessionController::class, 'escape']);
$router->get('/answer_prompt.php', [SessionController::class, 'answerPrompt']);
$router->post('/answer_prompt.php', [SessionController::class, 'answerPrompt']);
$router->get('/answer_multi_question.php', [SessionController::class, 'answerMultiQuestion']);
$router->post('/answer_multi_question.php', [SessionController::class, 'answerMultiQuestion']);

$router->get('/session_seen.php', [SessionController::class, 'seen']);
$router->post('/session_seen.php', [SessionController::class, 'seen']);
$router->get('/session_ask_dismiss.php', [SessionController::class, 'ask_dismiss']);
$router->post('/session_ask_dismiss.php', [SessionController::class, 'ask_dismiss']);
$router->get('/session_summary.php', [SessionController::class, 'summary']);
$router->post('/session_summary.php', [SessionController::class, 'summary']);

$router->get('/browse.php', [BrowseController::class, 'browse']);
$router->get('/create_folder.php', [BrowseController::class, 'mkdir']);
$router->post('/create_folder.php', [BrowseController::class, 'mkdir']);

$router->get('/uploaded_files.php', [UploadController::class, 'list']);
$router->get('/uploaded_file_view.php', [UploadController::class, 'view']);
$router->get('/upload_file.php', [UploadController::class, 'upload']);
$router->post('/upload_file.php', [UploadController::class, 'upload']);
$router->get('/delete_uploaded_file.php', [UploadController::class, 'deleteOne']);
$router->post('/delete_uploaded_file.php', [UploadController::class, 'deleteOne']);
$router->get('/delete_all_uploaded_files.php', [UploadController::class, 'deleteAll']);
$router->post('/delete_all_uploaded_files.php', [UploadController::class, 'deleteAll']);

$router->get('/push_subscribe.php', [PushController::class, 'subscribe']);
$router->post('/push_subscribe.php', [PushController::class, 'subscribe']);
$router->get('/push_unsubscribe.php', [PushController::class, 'unsubscribe']);
$router->post('/push_unsubscribe.php', [PushController::class, 'unsubscribe']);

$router->get('/quota.php', [QuotaController::class, 'show']);
$router->get('/status.php', [UiController::class, 'statusPanel']);

return $router;
