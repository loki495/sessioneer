<?php

declare(strict_types=1);

namespace HostAgent\Services;

use HostAgent\Stores\AwayStore;
use HostAgent\Stores\InboxWaitStore;
use HostAgent\Stores\ProjectStatusCacheStore;
use HostAgent\Stores\SessionSeenStore;
use HostAgent\Stores\SessionStateStore;
use HostAgent\Stores\SidecarStore;

/**
 * Sorts each listed session into the Inbox bucket that says what Andres has to do with it. Pure signal rules, no model call.
 *
 * @phpstan-type Record array<string, array{value: mixed, at: int}>
 */
final class InboxService
{
    private const INTERACTIVE_BUCKETS = ['needs_prompt', 'needs_run', 'needs_review', 'needs_decide', 'running', 'your_move', 'problem'];
    private const CHANGE_FIELDS = ['goal', 'state', 'now', 'decided', 'last_commit', 'last_test', 'asks'];

    /**
     * @param array<string, mixed> $row a `list` row
     * @param array<string, array{value: mixed, at: int}> $record
     * @param array{at: int, line: ?int}|null $seen
     * @return array{bucket: string, since: ?int, blocks: int, project: array{key: string, label: string}, unread: bool, changes: list<string>, waits: list<array{kind: string, text: string}>, other_kinds: list<string>}
     */
    public static function classify(array $row, array $record, ?array $seen, ?int $waitSince, int $blocks, bool $planReview = false): array
    {
        $state = is_string($record['state']['value'] ?? null) ? $record['state']['value'] : '';
        $activity = is_int($row['activity'] ?? null) ? $row['activity'] : null;
        $pending = is_string($row['blocked_reason'] ?? null) && $row['blocked_reason'] !== '';
        $working = ($row['working'] ?? false) === true;
        $decision = $row['flow'] ?? $row['offer']['decision'] ?? null;
        $flow = is_array($decision) ? ($decision['state'] ?? null) : $decision;
        $since = $activity;

        $asks = self::open_asks($record);

        $items = is_array($record['waiting_items']['value'] ?? null) ? array_values(array_filter($record['waiting_items']['value'], 'is_string')) : [];
        $waits = StatusLine::is_waiting_on_andres($state) ? StatusLine::waiting_kinds($items) : [];
        $open = [];

        if (StatusLine::is_waiting_on_andres($state)) {
            $open[] = StatusLine::wait_kind($state);
        }

        foreach ($waits as $wait) {
            $open[] = $wait['kind'];
        }

        if ($planReview) {
            $open[] = 'review';
        }

        $kinds = array_values(array_filter(['run', 'review', 'decide'], static fn (string $k): bool => in_array($k, $open, true)));
        $statusWait = !$working && StatusLine::is_waiting_on_andres($state);
        $otherKinds = [];

        if ($pending || $asks !== [] || $statusWait || ($planReview && !$working)) {
            $bucket = ($pending || $asks !== []) ? 'needs_prompt' : 'needs_' . $kinds[0];
            $otherKinds = array_values(array_filter($kinds, static fn (string $k): bool => 'needs_' . $k !== $bucket));

            if ($pending) {
                $since = $waitSince ?? $activity;
            } else {
                $since = $asks !== [] ? $asks[0]['asked_at'] : ($statusWait ? ($record['state']['at'] ?? $activity) : $activity);
            }
        } elseif ($working) {
            $bucket = 'running';
        } elseif ((is_string($row['last_turn_error'] ?? null) && $row['last_turn_error'] !== '') || ($row['quota_exhausted'] ?? null) === true) {
            $bucket = 'problem';
        } elseif (StatusLine::is_waiting_on_other($state) || self::has_live_wait($row) || !empty($row['pending_wake']) || in_array($flow, ['PARK', 'WAIT'], true)) {
            $bucket = 'waiting';
        } elseif (StatusLine::is_ready($state) || $flow === 'ROTATE') {
            $bucket = 'your_move';
        } else {
            $bucket = 'idle';
        }

        return [
            'bucket' => $bucket,
            'since' => $since,
            'blocks' => $blocks,
            'project' => self::project_of($row),
            'unread' => self::is_unread($row, $seen, $activity),
            'changes' => self::changes($record, $seen),
            'waits' => $waits,
            'other_kinds' => $otherKinds,
        ];
    }

    /**
     * The open ask entries Codex agents left as markers (SessionStateService::asks_from_text), newest asked first.
     *
     * @param array<string, array{value: mixed, at: int}> $record
     * @return list<array{id: string, question: string, options: list<string>, state: string, asked_at: int, updated_at: int, closed_at: ?int}>
     */
    public static function open_asks(array $record): array
    {
        $asks = is_array($record['asks']['value'] ?? null) ? $record['asks']['value'] : [];
        $open = array_values(array_filter($asks, static fn (mixed $ask): bool => is_array($ask) && ($ask['state'] ?? null) === 'open'));
        usort($open, static fn (array $a, array $b): int => $b['asked_at'] <=> $a['asked_at']);

        return $open;
    }

    /**
     * The session's `project <name>` tag, else the main repository of its work directory, else the folder.
     *
     * @param array<string, mixed> $row
     * @return array{key: string, label: string}
     */
    public static function project_of(array $row): array
    {
        foreach (is_array($row['tags'] ?? null) ? $row['tags'] : [] as $tag) {
            if (is_string($tag) && str_starts_with($tag, 'project ') && trim(substr($tag, 8)) !== '') {
                $label = trim(substr($tag, 8));

                return ['key' => self::project_key($label), 'label' => $label];
            }
        }

        $workdir = is_string($row['workdir'] ?? null) ? rtrim($row['workdir'], '/') : '';
        $repo = $workdir === '' ? null : self::repo_root($workdir);
        $label = basename($repo ?? $workdir);
        $label = $label === '' ? 'other' : $label;

        // A repository groups with the tag the session-tags hook writes from its name; a plain folder keeps its own.
        return ['key' => $repo === null ? mb_strtolower($label) : self::project_key($label), 'label' => $label];
    }

    /** The colour slot cards and the session header share for a project. */
    public static function project_color(string $key): int
    {
        return crc32($key) % 8;
    }

    /** Tags cannot hold `-` or `_`, so a folder name and its tag must give one key. */
    public static function project_key(string $name): string
    {
        return trim((string)preg_replace('/[\s_-]+/', ' ', mb_strtolower($name)));
    }

    /**
     * The main checkout for a directory inside a repository or one of its worktrees, else null.
     * Reads the filesystem only: this runs for every row on every poll. The home directory is never taken as the
     * repository of a folder below it.
     */
    private static function repo_root(string $workdir): ?string
    {
        $home = rtrim((string)getenv('HOME'), '/');

        for ($dir = $workdir; $dir !== '' && $dir !== '/' && $dir !== '.'; $dir = dirname($dir)) {
            if ($dir === $home && $dir !== $workdir) {
                break;
            }

            if (is_dir($dir . '/.git')) {
                return $dir;
            }

            if (is_file($dir . '/.git')) {
                $link = (string)@file_get_contents($dir . '/.git');

                return preg_match('#^gitdir:\s*(.+)/\.git/worktrees/[^/\s]+\s*$#', $link, $m) === 1 && str_starts_with($m[1], '/') ? $m[1] : $dir;
            }
        }

        return null;
    }

    /**
     * Adds `record`, `seen` and `inbox` to every row, reading each table once. $observe false leaves the stored
     * wait times alone (a narrowed listing must not delete the other sessions' entries).
     *
     * A failed record, seen, wait-time or Attention cache read degrades to "nothing stored" and sets $degraded:
     * the rows are then incomplete, which a caller that acts on absence (the push alert pass,
     * which clears the alerts of rows that left needs_you) must not trust. The rows themselves are unchanged.
     *
     * @param list<array<string, mixed>> $rows
     * @param bool|null $degraded set to whether any read failed; callers that ignore it pass nothing
     * @return list<array<string, mixed>>
     */
    public static function annotate(array $rows, int $now, bool $observe = true, ?bool &$degraded = null): array
    {
        $degraded = false;
        $ids = [];

        foreach ($rows as $row) {
            if (is_string($row['agent_session_id'] ?? null) && $row['agent_session_id'] !== '') {
                $ids[] = $row['agent_session_id'];
            }
        }

        $records = self::guarded(static fn (): array => SessionStateStore::read_many($ids), $degraded);
        $seen = self::guarded(static fn (): array => SessionSeenStore::read_many($ids), $degraded);
        $waits = self::guarded(static fn (): array => $observe ? InboxWaitStore::observe($rows, $now) : InboxWaitStore::peek_many($rows), $degraded);
        // Read the assembled snapshot directly: AttentionService::status() can schedule a refresh.
        $attention = self::guarded(static fn (): array => ProjectStatusCacheStore::read('attention')['value'] ?? [], $degraded);
        $plans = ($attention['ok'] ?? false) === true && is_array($attention['plans'] ?? null) ? $attention['plans'] : [];
        $blocks = [];

        foreach ($rows as $row) {
            foreach (is_array($row['waiting_on'] ?? null) ? $row['waiting_on'] : [] as $entry) {
                if (is_array($entry) && ($entry['state'] ?? null) === 'live' && is_string($entry['name'] ?? null)) {
                    $blocks[$entry['name']] = ($blocks[$entry['name']] ?? 0) + 1;
                }
            }
        }

        foreach ($rows as &$row) {
            $id = is_string($row['agent_session_id'] ?? null) ? $row['agent_session_id'] : '';
            $name = is_string($row['name'] ?? null) ? $row['name'] : '';
            $row['record'] = $records[$id] ?? [];
            $row['seen'] = $seen[$id] ?? null;
            $row['inbox'] = self::classify($row, $row['record'], $row['seen'], $waits[$name] ?? null, $blocks[$name] ?? 0, self::has_plan_review($plans, $row, $row['record']));
        }

        return $rows;
    }

    /** @param array<mixed> $plans
     * @param array<string, mixed> $row
     * @param array<string, array{value: mixed, at: int}> $record
     */
    private static function has_plan_review(array $plans, array $row, array $record): bool
    {
        $task = $record['task']['value'] ?? null;
        foreach ($plans as $plan) {
            if (!is_array($plan) || ($plan['state'] ?? null) !== 'ready_to_merge' || !is_int($plan['plan_id'] ?? null) || $plan['plan_id'] <= 0) {
                continue;
            }
            $owner = is_array($plan['owner'] ?? null) ? $plan['owner'] : [];
            $id = $row['agent_session_id'] ?? null;
            $name = $row['name'] ?? null;
            if ((is_numeric($task) && (int)$task === $plan['plan_id'])
                || (($owner['kind'] ?? null) === 'session' && ((is_string($id) && $id !== '' && $id === ($owner['conversation_id'] ?? null))
                    || (is_string($name) && $name !== '' && $name === ($owner['session_name'] ?? null))))) {
                return true;
            }
        }
        return false;
    }

    /**
     * Adds record, seen and inbox to a session detail. Read-only: it never writes or deletes a wait time.
     *
     * @param array<string, mixed> $detail
     * @return array<string, mixed>
     */
    public static function annotate_detail(array $detail, string $session): array
    {
        if (($detail['ok'] ?? false) !== true) {
            return $detail;
        }

        $row = self::annotate([$detail + ['name' => $session]], time(), false)[0];
        $waiters = 0;

        foreach (SidecarStore::hierarchy() as $name => $info) {
            if ($name !== $session && in_array($session, array_column($info['waiting_on'], 'name'), true)) {
                $waiters++;
            }
        }

        $row['inbox']['blocks'] = $waiters;

        $task = $row['record']['task']['value'] ?? null;
        $taskId = is_numeric($task) && (int)$task > 0 ? (int)$task : null;
        return $detail + ['record' => $row['record'], 'seen' => $row['seen'], 'inbox' => $row['inbox'],
            'project_color' => self::project_color($row['inbox']['project']['key']),
            'dibs' => DibsLookupService::detail(is_string($detail['agent_session_id'] ?? null) ? $detail['agent_session_id'] : null, $taskId)];
    }

    /**
     * @param list<array<string, mixed>> $annotatedRows
     */
    public static function interactive_count(array $annotatedRows): int
    {
        return count(array_filter($annotatedRows, static fn (array $row): bool => ($row['kind'] ?? null) !== 'worker' && in_array($row['inbox']['bucket'] ?? null, self::INTERACTIVE_BUCKETS, true)));
    }

    public static function interactive_limit(): int
    {
        $limit = (int)Config::sessioneer_config('INBOX_INTERACTIVE_LIMIT', '3');

        return $limit > 0 ? $limit : 3;
    }

    /**
     * What the dashboard needs from host config.
     *
     * @return array<string, mixed>
     */
    public static function config(): array
    {
        $template = Config::sessioneer_config('TASK_URL_TEMPLATE', '');
        $away = self::guarded(static fn (): array => AwayStore::get() ?? []);

        return [
            'interactive_limit' => self::interactive_limit(),
            'summary_enabled' => SessionSummaryService::enabled(),
            'task_url_template' => $template === '' ? null : $template,
            'away' => $away === [] ? null : ['since' => $away['since'], 'until' => $away['until'], 'note' => $away['note']],
        ];
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function has_live_wait(array $row): bool
    {
        foreach (is_array($row['waiting_on'] ?? null) ? $row['waiting_on'] : [] as $entry) {
            if (is_array($entry) && ($entry['state'] ?? null) === 'live') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $row
     * @param array{at: int, line: ?int}|null $seen
     */
    private static function is_unread(array $row, ?array $seen, ?int $activity): bool
    {
        $message = $row['last_message'] ?? null;

        if (!is_string($row['agent_session_id'] ?? null) || $row['agent_session_id'] === '' || !is_array($message) || ($message['role'] ?? null) === 'user') {
            return false;
        }

        return $seen === null || ($activity !== null && $activity > $seen['at']);
    }

    /**
     * @param array<string, array{value: mixed, at: int}> $record
     * @param array{at: int, line: ?int}|null $seen
     * @return list<string>
     */
    private static function changes(array $record, ?array $seen): array
    {
        if ($seen === null) {
            return [];
        }

        return array_values(array_filter(self::CHANGE_FIELDS, static fn (string $field): bool => ($record[$field]['at'] ?? 0) > $seen['at']));
    }

    /**
     * A read failure degrades to "nothing stored" and is logged; debug mode rethrows it. $degraded is set when it
     * degraded.
     *
     * @return array<string, mixed>
     */
    private static function guarded(callable $read, ?bool &$degraded = null): array
    {
        try {
            return $read();
        } catch (\Throwable $e) {
            $degraded = true;
            error_log('Inbox: ' . $e::class . ': ' . $e->getMessage());

            if (Config::debug()) {
                throw $e;
            }

            return [];
        }
    }
}
