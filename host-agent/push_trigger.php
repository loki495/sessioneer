#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Standalone entry point run periodically by the sessioneer-push-check systemd
 * timer (see host-agent/systemd/) - three independent passes every tick, in
 * this order: every live session checked for a long working-to-idle
 * transition (PushDeliveryService::check_and_send_pushes()), every session
 * that needs Andres or stopped on an error
 * (PushDeliveryService::check_and_send_alerts(), levels and the away state
 * in PushAlertService), and account-wide quota checked for a bucket crossing near/over a
 * threshold or its window resetting (PushDeliveryService::
 * check_and_send_quota_pushes()). See those methods for the actual logic;
 * this script is just the timer's entry point. Before them, independent of push, the end-state webhook pass
 * (WebhookService::tick()) posts a signed event for each session that newly needs Andres, errors or finishes.
 *
 * The quota
 * pass used to feed check_and_send_quota_pushes() only
 * QuotaService::get_quota()['quota'] - the DASHBOARD-WIDE variant of that
 * key is Claude Code's buckets whenever ANY Claude quota data exists at
 * all ('quota' => $claudeLive['quota'] ?? $agLive['quota'] ?? null, see
 * QuotaService::get_quota()'s own dashboard branch), so Antigravity's own
 * buckets - already captured correctly by the antigravity_quota_poll.php
 * timer this whole time - were structurally invisible to this pass
 * whenever a Claude session had ever reported statusline quota, which is
 * effectively always. Fixed by merging BOTH agents' buckets from the same
 * call's 'agents' map before handing them to check_and_send_quota_pushes()
 * - its own bucket-keying is already agent-agnostic (a flat key => bucket
 * map, no special-casing which agent a key came from), and the two agents'
 * real bucket keys never collide ('session'/'week_all' for Claude vs
 * 'gemini-weekly'/'3p-weekly' for Antigravity), so a plain array merge is
 * enough - no dedicated per-agent pass needed.
 *
 * The quota pass has its own kill switch, PUSH_QUOTA_NOTIFICATIONS_ENABLED
 * (see .env.example) - deliberately separate from unsetting VAPID
 * entirely, which would also silence the session-transition pass. Since
 * this is a Type=oneshot service re-spawned fresh by the timer every
 * tick, systemd re-reads EnvironmentFile= (host-agent/.env) on every
 * single run - flipping this to 0 takes effect on the NEXT tick, no
 * restart of anything needed.
 *
 * A no-op (exits 0 immediately) if VAPID keys aren't configured yet, so
 * installing the timer unit before generating keys is harmless.
 */

require __DIR__ . '/lib/Push.php';
require __DIR__ . '/lib/Sessions.php';

use HostAgent\Services\Config;
use HostAgent\Services\InboxService;
use HostAgent\Lifecycle\ArchiveLifecycle;
use HostAgent\Services\ParentNotifyService;
use HostAgent\Services\PushDeliveryService;
use HostAgent\Services\QuotaService;
use HostAgent\Services\WebhookService;
use HostAgent\SessionFlow\CutoffWake;

$sessions = null;
$annotated = false;
$degraded = false;
$listingOk = true;
$failure = null;

// A pass that throws is logged at once and the next pass still runs; in debug the first failure is rethrown after the
// last pass, so one broken pass hides nothing and still stops the tick loudly.
$crashed = static function (string $pass, \Throwable $e) use (&$failure): void {
    error_log('sessioneer-push-check: ' . $pass . ' pass crashed - ' . $e->getMessage());
    $failure ??= $e;
};

// Independent of push and parent notices: the Inbox times pending prompts by when a tick or a list first saw them.
// The rows go through the dashboard list's own overlay (custom titles, then flow, which sets quota_exhausted) and are
// annotated once, observing wait times; every later pass reads that one list.
// A tmux listing that failed leaves terminal sessions out of the rows: wait times are then only read, never
// observed (observing deletes the wait of every session not listed), and the alert pass skips the tick.
try {
    $sessions = sessioneer_with_flow(['ok' => true, 'sessions' => sessioneer_sessions_for_push($listingOk)])['sessions'];
    $sessions = InboxService::annotate($sessions, time(), $listingOk, $degraded);
    $annotated = true;

    if (!$listingOk) {
        $degraded = true;
        error_log('sessioneer-push-check: the tmux listing failed, so this tick observes no wait times and runs no parent-notice, finish or alert pass');
    }
} catch (\Throwable $e) {
    $crashed('inbox wait', $e);
}

// Independent of push: the notices go to parent sessions, not to a phone. A failed listing skips them: a session
// missing from it would read as gone and its stored notice state would be lost.
if (!$listingOk) {
    error_log('sessioneer-push-check: parent notice pass skipped - the tmux listing failed');
} elseif (ParentNotifyService::enabled()) {
    try {
        $sessions ??= sessioneer_sessions_for_push();

        ParentNotifyService::tick($sessions, ParentNotifyService::live());
    } catch (\Throwable $e) {
        error_log('sessioneer-push-check: parent notice pass crashed - ' . $e->getMessage());
    }
}

// Independent of push: a cutoff wake is queued for the session, not sent to a phone. A failed listing skips it for the
// same reason as the parent notices.
if (!$listingOk) {
    error_log('sessioneer-push-check: cutoff wake pass skipped - the tmux listing failed');
} elseif (CutoffWake::enabled()) {
    try {
        $sessions ??= sessioneer_sessions_for_push();

        CutoffWake::tick($sessions, CutoffWake::live());
    } catch (\Throwable $e) {
        $crashed('cutoff wake', $e);
    }
}

// Independent of push: archives the sessions that finished (`sessioneer --finish`) once idle, and marks an open plan
// stalled when an archived session leaves it with no next owner. It reads sidecars and Dibs, not the listing.
if (ArchiveLifecycle::enabled()) {
    try {
        ArchiveLifecycle::tick();
    } catch (\Throwable $e) {
        $crashed('archive lifecycle', $e);
    }
}

$webhook = WebhookService::config();

if ($webhook['ok']) {
    try {
        WebhookService::tick($sessions ?? [], $annotated && !$degraded && $listingOk);
    } catch (\Throwable $e) {
        $crashed('webhook', $e);
    }
} else {
    try {
        WebhookService::reset_if_seeded();
    } catch (\Throwable $e) {
        $crashed('webhook', $e);
    }

    if ($webhook['reason'] !== 'unconfigured') {
        error_log('sessioneer-push-check: webhook disabled - ' . $webhook['reason']);
    }
}

if (!PushDeliveryService::push_configured()) {
    exit(0);
}

// Each pass wrapped independently - an
// uncaught error partway through list_all_sessions()/check_and_send_pushes()
// (a real incident: methods referenced mid-edit during unrelated live
// development elsewhere in this same unsandboxed codebase - see this
// project's own CLAUDE.md on that risk) took the ENTIRE script down
// before it ever reached the quota pass below, silently disabling BOTH
// for as long as the crash persisted. \Throwable, not \Exception - the
// actual incident was a \Error ("Call to undefined method ..."), which
// \Exception alone would not have caught.
if (!$listingOk) {
    error_log('sessioneer-push-check: session-transition pass skipped - the tmux listing failed');
} else {
    try {
        $sessions ??= sessioneer_sessions_for_push();

        PushDeliveryService::check_and_send_pushes($sessions);
    } catch (\Throwable $e) {
        $crashed('session-transition', $e);
    }
}

// The alert pass runs after the session pass so that, when it attempts a send, its result is the last word on the
// delivery status and its failures stay visible. It needs a complete annotated list: handed an unannotated or
// degraded one (a record, seen or wait-time read failed) it would see no waiting session and clear every stored
// alert, and the next healthy tick would push them all again, so it does nothing that tick.
if ($annotated && !$degraded) {
    try {
        PushDeliveryService::check_and_send_alerts($sessions);
    } catch (\Throwable $e) {
        $crashed('alert', $e);
    }
} else {
    error_log('sessioneer-push-check: alert pass skipped - the Inbox annotation was ' . ($annotated ? 'degraded or the listing incomplete' : 'unavailable'));
}

if (Config::sessioneer_config('PUSH_QUOTA_NOTIFICATIONS_ENABLED', '1') === '1') {
    try {
        $agents = QuotaService::get_quota()['agents'] ?? [];
        $claudeQuota = is_array($agents['claude']['quota'] ?? null) ? $agents['claude']['quota'] : [];
        $antigravityQuota = is_array($agents['antigravity']['quota'] ?? null) ? $agents['antigravity']['quota'] : [];
        $mergedQuota = $claudeQuota + $antigravityQuota;

        PushDeliveryService::check_and_send_quota_pushes($mergedQuota !== [] ? $mergedQuota : null);
    } catch (\Throwable $e) {
        $crashed('quota', $e);
    }
}

if ($failure !== null && Config::debug()) {
    throw $failure;
}
