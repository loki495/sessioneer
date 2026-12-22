#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Registered as Claude Code's Stop hook (see HookService::
 * install_session_hook() in ../lib/Sessions.php, and the README) - fires
 * once Claude finishes responding (not while blocked on a permission
 * prompt, which stays "in progress" from Claude Code's own perspective
 * until answered). Marks the session idle and clears any blocked state -
 * the third leg of the working/blocked/idle inference described in
 * user_prompt_submit.php's own docblock.
 *
 * Clears the optimistic model override once the transcript is current, then
 * records session state from the transcript and final assistant message.
 *
 * Writes nothing to stdout and always exits 0 - same "no opinion"
 * convention as every other hook this app installs.
 *
 * It also records session_state (SessionStateService) for any session with
 * SESSIONEER_SELF, and last, as a lifecycle marker, asks for this
 * conversation's history import and transcript snapshot
 * (HostAgent\History\LifecycleMarker; never throws, bounded wait).
 *
 * SESSIONEER_SESSION_NAME gate for the status write: same as the other hooks - a plain claude session
 * started by hand is a deliberate no-op.
 */

require __DIR__ . '/../lib/Sessions.php';

use HostAgent\History\LifecycleMarker;
use HostAgent\Services\PermissionMode;
use HostAgent\Services\SessionStateService;
use HostAgent\Stores\SessionStatusStore;

$input = stream_get_contents(STDIN);
$payload = json_decode((string)$input, true);

$sessionName = getenv('SESSIONEER_SESSION_NAME');

if (!is_array($payload)) {
    exit(0);
}

if ($sessionName !== false && $sessionName !== '') {
    $fields = ['status' => 'idle', 'blocked' => null, 'model' => null];

    $lastMessage = is_string($payload['last_assistant_message'] ?? null) ? $payload['last_assistant_message'] : null;

    if ($lastMessage !== null) {
        $fields['last_message'] = $lastMessage;
    }

    $mode = PermissionMode::normalize_hook_permission_mode($payload['permission_mode'] ?? null);

    if ($mode !== null) {
        $fields['mode'] = $mode;
    }

    SessionStatusStore::update_status($sessionName, $fields);
}

// Headless sessions carry only SESSIONEER_SELF; their manager owns status.
if ((string)getenv('SESSIONEER_SELF') !== '') {
    SessionStateService::record_claude_stop($payload);
}

LifecycleMarker::trigger($payload);
