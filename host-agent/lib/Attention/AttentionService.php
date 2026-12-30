<?php
declare(strict_types=1);

namespace HostAgent\Attention;

use HostAgent\Ledger\LooseEndsService;
use HostAgent\Services\Config;
use HostAgent\Services\ProjectStatus\ProjectStatusService;
use HostAgent\Services\SessionWakeService;
use HostAgent\Stores\LaunchLedgerStore;
use HostAgent\Stores\PlanStallStore;
use HostAgent\Stores\ProjectStatusCacheStore;
use HostAgent\Stores\SidecarStore;

final class AttentionService
{
    private const CACHE_KEY = 'attention';
    private const ORDER = ['stalled' => 0, 'ready_to_merge' => 1, 'waiting_on_andres' => 2, 'active' => 3, 'unknown' => 4, 'finished' => 5];

    /** @var array<string, callable> */
    private array $sources;

    /** @param array<string, callable> $sources */
    public function __construct(array $sources = [])
    {
        $this->sources = $sources + [
            'projects' => static fn (): array => (new ProjectStatusService())->status(),
            'loose_ends' => static fn (): array => LooseEndsService::list([]),
            'ledger' => static fn (): array => LaunchLedgerStore::all(),
            'events' => static fn (): array => LaunchLedgerStore::event_summary(),
            'live_tasks' => static fn (): array => SidecarStore::tasks_by_session(),
            'wakes' => static function (): ?array {
                $r = SessionWakeService::list(null, true);
                return $r['ok'] ? ($r['wakes'] ?? []) : null;
            },
            'stalls' => static fn (): array => PlanStallStore::all(),
            'schedule' => static fn () => ProjectStatusService::spawn_refresh(),
            'clock' => static fn (): int => time(),
        ];
    }

    /** @return array<string, mixed> */
    public function status(): array
    {
        $cached = ProjectStatusCacheStore::read(self::CACHE_KEY);
        if ($cached !== null) {
            $stale = $this->stale($cached['fetched_at']);
            if ($stale) {
                ($this->sources['schedule'])();
            }
            return ['cache' => ['hit' => true, 'stale' => $stale]] + $cached['value'];
        }
        return $this->refresh() + ['cache' => ['hit' => false, 'stale' => false]];
    }

    /** @return array{ok: true, count: ?int, stale: bool} */
    public function count(): array
    {
        $cached = ProjectStatusCacheStore::read(self::CACHE_KEY);
        $stale = $cached === null || $this->stale($cached['fetched_at']);
        if ($stale) {
            ($this->sources['schedule'])();
        }
        return ['ok' => true, 'count' => $cached === null ? null : (int)($cached['value']['count'] ?? 0), 'stale' => $stale];
    }

    private function stale(float $at): bool
    {
        return microtime(true) - $at > Config::project_status_cache_ttl_seconds();
    }

    /** @return array<string, mixed> */
    public function refresh(): array
    {
        $page = $this->build();
        if ($page['ok'] === true) {
            ProjectStatusCacheStore::write(self::CACHE_KEY, $page);
        }
        return $page;
    }

    public static function forget(): void
    {
        $cached = ProjectStatusCacheStore::read(self::CACHE_KEY);
        if ($cached !== null) {
            ProjectStatusCacheStore::write(self::CACHE_KEY, $cached['value'], 0);
        }
    }

    /** @return array<string, mixed> */
    private function assemble(): array
    {
        $messages = [];
        $data = [];
        foreach (['projects', 'loose_ends', 'ledger', 'events', 'live_tasks', 'wakes', 'stalls'] as $source) {
            try {
                $data[$source] = ($this->sources[$source])();
            } catch (\Throwable $e) {
                error_log('AttentionService ' . $source . ': ' . $e::class . ': ' . $e->getMessage());
                $data[$source] = null;
            }
            if (!is_array($data[$source]) || (in_array($source, ['projects', 'loose_ends'], true) && ($data[$source]['ok'] ?? false) !== true)) {
                $messages[] = str_replace('_', ' ', $source) . ' source could not be read';
            }
            if (!is_array($data[$source])) {
                $data[$source] = null;
            }
        }
        $projectsOk = ($data['projects']['ok'] ?? false) === true;
        $looseOk = ($data['loose_ends']['ok'] ?? false) === true;
        $sources = ['projects' => $projectsOk ? 'ok' : 'failed', 'loose_ends' => $looseOk ? 'ok' : 'failed',
            'wakes' => is_array($data['wakes']) ? 'ok' : 'failed', 'dibs' => $looseOk ? ($data['loose_ends']['dibs'] ?? 'failed') : 'failed'];
        $rows = $data['ledger'] ?? [];
        usort($rows, static fn (array $a, array $b): int => $b['last_seen_at'] <=> $a['last_seen_at']);
        $events = $data['events'] ?? [];
        $live = $data['live_tasks'] ?? [];
        $wakes = array_values(array_filter($data['wakes'] ?? [], static fn (array $w): bool => in_array($w['state'] ?? 'scheduled', ['scheduled', 'running'], true)));
        $marks = array_column($data['stalls'] ?? [], null, 'plan_id');
        $plans = [];
        $scope = [];
        foreach ($projectsOk ? ($data['projects']['projects'] ?? []) : [] as $card) {
            foreach ($card['plans'] ?? [] as $p) {
                $id = $p['plan_id'];
                if (isset($plans[$id])) {
                    continue;
                }
                $ids = array_merge([$id], $p['step_ids'] ?? []);
                $scope[$id] = $ids;
                $attached = array_values(array_filter($looseOk ? ($data['loose_ends']['items'] ?? []) : [], static fn (array $i): bool =>
                    in_array($i['plan_id'] ?? null, $ids, true) || in_array($i['task_id'] ?? null, $ids, true)));
                $mark = $marks[$id] ?? null;
                $reason = $mark['reason'] ?? $attached[0]['detail'] ?? 'No live session, claim or wake owns the next step';
                [$state, $owner, $why] = $this->classify($p, $ids, $card['inflight'] ?? [], $rows, $events, $live, $wakes);
                $next = $p['next_up'] ?? null;
                $plans[$id] = ['plan_id' => $id, 'title' => $p['title'], 'project' => ['key' => $card['key'], 'label' => $card['label']],
                    'state' => $state, 'needs_action' => in_array($state, ['stalled', 'ready_to_merge', 'waiting_on_andres'], true),
                    'reason' => $why ?? $reason, 'next_step' => $next === null ? null : ['id' => $next['id'], 'title' => $next['title']],
                    'owner' => $owner, 'progress' => !$p['read'] ? null : ['total' => $p['total'], 'open' => $p['open'], 'closed' => $p['closed']],
                    'next_line' => $p['next_line'] ?? null, 'handoff' => $next['handoff'] ?? null, 'stall_mark' => $mark,
                    'loose_ends' => $attached, 'can_continue' => $state === 'stalled' && $next !== null,
                    'launch' => self::launch_hint($rows, $events, $ids, $card['repos'] ?? null)];
            }
        }
        $unattached = array_values(array_filter($looseOk ? ($data['loose_ends']['items'] ?? []) : [], static function (array $i) use ($scope): bool {
            foreach ($scope as $ids) {
                if (in_array($i['plan_id'] ?? null, $ids, true) || in_array($i['task_id'] ?? null, $ids, true)) {
                    return false;
                }
            }
            return true;
        }));
        $plans = array_values($plans);
        usort($plans, static fn (array $a, array $b): int => [self::ORDER[$a['state']], -$a['plan_id']] <=> [self::ORDER[$b['state']], -$b['plan_id']]);
        return ['ok' => true, 'generated_at' => gmdate('c', ($this->sources['clock'])()),
            'count' => count(array_filter($plans, static fn (array $p): bool => $p['needs_action'])), 'plans' => $plans,
            'loose_ends' => $unattached, 'stale_items' => $projectsOk ? ($data['projects']['stale_items'] ?? []) : [], 'sources' => $sources, 'messages' => $messages];
    }

    /** @param array<string, mixed> $p
     * @param list<int> $ids
     * @param list<array<string, mixed>> $inflight
     * @param list<array<string, mixed>> $rows
     * @param array<string, mixed> $events
     * @param array<string, ?int> $live
     * @param list<array<string, mixed>> $wakes
     * @return array{string, array<string, mixed>, ?string}
     */
    private function classify(array $p, array $ids, array $inflight, array $rows, array $events, array $live, array $wakes): array
    {
        $none = self::owner('none', 'No owner');
        if ($p['read'] && $p['open'] === 0) {
            return ['finished', $none, 'All steps are closed'];
        }
        if (!$p['read']) {
            return ['unknown', $none, 'Plan progress could not be read'];
        }
        $bound = array_values(array_filter($rows, static fn (array $r): bool => in_array(self::task($r, $events), $ids, true)));
        foreach ($bound as $row) {
            if ($row['archived_at'] === null && array_key_exists($row['session_name'] ?? '', $live)) {
                $state = self::row_state($row, $events) ?? 'active';
                return [$state, self::owner('session', $row['title'] ?: $row['session_name'], $row['conversation_id'], $row['session_name']),
                    $state === 'active' ? 'A live session owns this plan' : ($events[$row['agent'] . "\0" . $row['conversation_id']]['state'] ?? 'Waiting on Andres')];
            }
        }
        $known = array_column($rows, 'session_name');
        foreach ($live as $name => $task) {
            if (in_array($task, $ids, true) && !in_array($name, $known, true)) {
                return ['active', self::owner('session', $name, null, $name), 'A live session owns this plan'];
            }
        }
        foreach ($inflight as $claim) {
            if (in_array($claim['id'], $ids, true) && !($claim['dropped'] ?? false) && (($claim['claim']['alive'] ?? false) || ($claim['session'] ?? null) !== null)) {
                return ['active', self::owner('claim', $claim['session']['session_name'] ?? $claim['claim']['agent'] ?? 'Live claim',
                    $claim['session']['conversation_id'] ?? $claim['claim']['conversation_id'] ?? null, $claim['session']['session_name'] ?? null), 'A live claim owns this plan'];
            }
        }
        foreach ($wakes as $wake) {
            $owns = array_intersect($ids, LooseEndsService::wake_task_ids($wake)) !== [];
            foreach ($bound as $row) {
                $owns = $owns || (($wake['agent_session_id'] ?? null) === $row['conversation_id']);
            }
            if ($owns) {
                return ['active', self::owner('wake', 'Scheduled wake ' . ($wake['id'] ?? ''), $wake['agent_session_id'] ?? null), 'A scheduled wake owns this plan'];
            }
        }
        $next = $p['next_line'] ?? '';
        if (preg_match('/\bAndres\b/i', explode('|', $next, 2)[0]) === 1) {
            return [self::waiting_state($next), self::owner('andres', 'Andres'), $next];
        }
        if ($bound !== [] && ($state = self::row_state($bound[0], $events)) !== null) {
            $row = $bound[0];
            return [$state, self::owner('andres', 'Andres', $row['conversation_id'], $row['session_name']),
                $events[$row['agent'] . "\0" . $row['conversation_id']]['state'] ?? 'Waiting on Andres'];
        }
        return ['stalled', $none, null];
    }

    /**
     * Where a new session for the plan most likely belongs, for the New Session form: the newest ledger row bound to
     * the plan or one of its steps (its agent, profile and model, and its workdir when that still exists), with the
     * project's first existing repository as the workdir otherwise. Each value is null when unknown; the form keeps its
     * own default for those.
     *
     * @param list<array<string, mixed>> $rows newest first
     * @param array<string, mixed> $events
     * @param list<int> $ids
     * @param mixed $repos
     * @return array{workdir: ?string, agent: ?string, profile: ?string, model: ?string}
     */
    private static function launch_hint(array $rows, array $events, array $ids, mixed $repos): array
    {
        $text = static fn (mixed $v): ?string => is_string($v) && trim($v) !== '' ? trim($v) : null;
        // A folder that no longer exists (a removed worktree) would leave the form with no folder and Start disabled.
        $dir = static fn (mixed $v): ?string => ($v = $text($v)) !== null && $v[0] === '/' && is_dir($v) ? $v : null;
        $hint = ['workdir' => null, 'agent' => null, 'profile' => null, 'model' => null];
        foreach ($rows as $row) {
            if (in_array(self::task($row, $events), $ids, true)) {
                $hint = ['workdir' => $dir($row['workdir'] ?? null), 'agent' => $text($row['agent'] ?? null),
                    'profile' => $text($row['profile'] ?? null), 'model' => $text($row['model'] ?? null)];
                break;
            }
        }
        foreach ($hint['workdir'] === null && is_array($repos) ? $repos : [] as $repo) {
            if (is_array($repo) && ($hint['workdir'] = $dir($repo['path'] ?? null)) !== null) {
                break;
            }
        }
        return $hint;
    }

    /** @param array<string, mixed> $row
     * @param array<string, mixed> $events
     */
    private static function task(array $row, array $events): ?int
    {
        $task = $row['task_id'] ?? $events[$row['agent'] . "\0" . $row['conversation_id']]['task'] ?? null;
        return (is_int($task) || (is_string($task) && ctype_digit($task))) && (int)$task > 0 ? (int)$task : null;
    }

    /** @param array<string, mixed> $row
     * @param array<string, mixed> $events
     */
    private static function row_state(array $row, array $events): ?string
    {
        return ($row['end_state'] ?? null) === 'waiting on andres'
            ? self::waiting_state($events[$row['agent'] . "\0" . $row['conversation_id']]['state'] ?? '') : null;
    }

    private static function waiting_state(string $text): string
    {
        return preg_match('/\b(push|merge|PR|pull request)\b/i', $text) === 1 ? 'ready_to_merge' : 'waiting_on_andres';
    }

    /** @return array{kind: string, label: string, conversation_id: ?string, session_name: ?string} */
    private static function owner(string $kind, string $label, ?string $conversation = null, ?string $session = null): array
    {
        return ['kind' => $kind, 'label' => $label, 'conversation_id' => $conversation, 'session_name' => $session];
    }

    /** @return array<string, mixed> */
    public function build(): array
    {
        try {
            return $this->assemble();
        } catch (\Throwable $e) {
            error_log('AttentionService: ' . $e::class . ': ' . $e->getMessage());
            return ['ok' => false, 'message' => 'Attention failed: ' . $e->getMessage()];
        }
    }
}
