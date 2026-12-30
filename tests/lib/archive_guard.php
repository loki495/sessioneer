<?php

declare(strict_types=1);

use HostAgent\Stores\LaunchLedgerStore;
use HostAgent\Stores\SessionStateStore;
use HostAgent\Stores\SessionStatusStore;
use HostAgent\Stores\SidecarStore;

/**
 * Marks a tracked session's conversation finished (current state line "All planned work is done.", which the guard
 * reads, and the ledger end state "done"), so a test whose subject is not the archive guard can still stop it without
 * --force-archive. The guard also needs the stored status to be idle:
 * a session with no recorded status (a fixture pane fires no hooks, a new session has had no turn) is recorded idle, as
 * its Stop hook would, while a working or blocked one is left as it is and stays unfinished. A session with no
 * conversation id yet is exempt from the guard and is left alone.
 */
function archive_guard_mark_finished(string $sessionName): void
{
    $row = SidecarStore::read_sidecar($sessionName);
    $conversationId = is_string($row['agent_session_id'] ?? null) ? $row['agent_session_id'] : '';
    if ($row === null || $conversationId === '') {
        return;
    }
    $agent = is_string($row['agent'] ?? null) && $row['agent'] !== '' ? $row['agent'] : 'claude';
    LaunchLedgerStore::upsert($agent, $conversationId, ['session_name' => $sessionName]);
    LaunchLedgerStore::set_end_state($agent, $conversationId, 'done');
    SessionStateStore::merge($conversationId, ['state' => 'All planned work is done.']);
    if ((SessionStatusStore::read_status($sessionName)['status'] ?? null) === null) {
        SessionStatusStore::update_status($sessionName, ['status' => 'idle']);
    }
}
