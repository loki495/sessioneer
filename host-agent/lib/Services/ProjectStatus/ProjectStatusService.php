<?php

declare(strict_types=1);

namespace HostAgent\Services\ProjectStatus;

use HostAgent\Services\Config;
use HostAgent\Stores\ProjectStatusCacheStore;

/**
 * Assembles the project status page from the Dibs, git and session readers and serves it from a cache.
 *
 * status() never waits on Dibs when a page is cached: a stale page is returned at once and a background refresh is
 * scheduled (stale-while-revalidate); only a cold cache computes inline. A failed computation is never cached and
 * never replaces a good cached page. A Dibs list that cannot be read fails the whole page, since a partial count
 * would pass for a real one; a plan, claim-join, summary or git failure degrades only its own card.
 *
 * @phpstan-type Card array<string, mixed>
 */
class ProjectStatusService
{
    public const CACHE_KEY = 'project_status';

    private const WINDOW_DAYS = 7;
    private const CARD_COMMITS = 5;
    private const TIMELINE_COMMITS = 300;
    private const SECONDS_PER_DAY = 86400;

    /** @var callable(): ?list<array{area: int, group: int, title: string}> */
    private $groups;

    /** @var (callable(int): ?array<string, mixed>)|null */
    private $showPlan;

    /** @var callable(array<string, mixed>, int): list<array{session: string, at: string}> */
    private $activity;

    /** @var callable(): void */
    private $scheduleRefresh;

    /** @var callable(): int */
    private $clock;

    private ProjectSessionJoin $join;

    /** @var array<int, array<string, mixed>|null> */
    private array $planReads = [];

    /**
     * @param (callable(): ?list<array{area: int, group: int, title: string}>)|null $groups every Dibs group that exists, null for "cannot say"
     * @param (callable(int): ?array<string, mixed>)|null $showPlan a todo:agent:show payload; null or a throw means unavailable. Unset reads
     *        SESSIONEER_PROJECTS_SHOW_CMD, and with that unset too the page carries no plan progress or next up
     * @param (callable(array<string, mixed>, int): list<array{session: string, at: string}>)|null $activity
     * @param (callable(): void)|null $scheduleRefresh
     * @param (callable(): int)|null $clock
     */
    public function __construct(
        ?callable $groups = null,
        ?callable $showPlan = null,
        ?ProjectSessionJoin $join = null,
        ?callable $activity = null,
        ?callable $scheduleRefresh = null,
        ?callable $clock = null,
    ) {
        $this->groups = $groups ?? static function (): ?array {
            $result = DibsReader::groups();

            return $result['ok'] === true ? $result['groups'] : null;
        };
        $this->showPlan = $showPlan;
        $this->join = $join ?? new ProjectSessionJoin();
        $this->activity = $activity ?? static fn (array $project, int $since): array => ProjectSessionActivity::since($project, $since);
        $this->scheduleRefresh = $scheduleRefresh ?? static function (): void {
            self::spawn_refresh();
        };
        $this->clock = $clock ?? static fn (): int => time();
    }

    /** @return array<string, mixed> */
    public function status(): array
    {
        $cached = $this->cached();

        if ($cached !== null) {
            $stale = microtime(true) - $cached['fetched_at'] > Config::project_status_cache_ttl_seconds();

            if ($stale) {
                ($this->scheduleRefresh)();
            }

            return ['cache' => ['hit' => true, 'stale' => $stale]] + $cached['value'];
        }

        $page = $this->refresh();

        return $page['ok'] === true ? $page + ['cache' => ['hit' => false, 'stale' => false]] : $page;
    }

    /**
     * Computes the page now and, when it is good, replaces the cache with it.
     *
     * @return array<string, mixed>
     */
    public function refresh(): array
    {
        $page = $this->compute();

        if ($page['ok'] === true) {
            try {
                ProjectStatusCacheStore::write(self::CACHE_KEY, $page);
            } catch (\Throwable $e) {
                $this->degrade($e, 'the page could not be cached');
            }
        }

        return $page;
    }

    /**
     * Seven UTC day buckets, today last, merging closed tasks, commits and session activity of one mapped project.
     * A source that cannot be read leaves its lists empty and names itself in degraded.
     *
     * @return array<string, mixed>
     */
    public function timeline(string $projectKey): array
    {
        $map = ProjectMap::load();
        $project = $map['errors'] === [] && $projectKey !== '' ? ($map['projects'][$projectKey] ?? null) : null;

        if ($project === null) {
            return ['ok' => false, 'message' => $map['errors'] !== [] ? implode('; ', $map['errors']) : 'Unknown project'];
        }

        $now = ($this->clock)();
        $days = [];

        for ($i = self::WINDOW_DAYS - 1; $i >= 0; $i--) {
            $date = gmdate('Y-m-d', $now - $i * self::SECONDS_PER_DAY);
            $days[$date] = ['date' => $date, 'completions' => [], 'commits' => [], 'sessions' => []];
        }

        $since = (new \DateTimeImmutable(array_key_first($days) . ' 00:00:00', new \DateTimeZone('UTC')))->getTimestamp();
        $degraded = [];

        $this->fill_completions($project, $days, $degraded);
        $this->fill_commits($project, $days, $degraded);
        $this->fill_sessions($project, $since, $days, $degraded);

        return ['ok' => true, 'project' => $projectKey, 'days' => array_values($days), 'degraded' => $degraded];
    }

    /**
     * Starts a detached host process that runs refresh(). fork + exec like the Ollama worker: proc_close would
     * wait for the child, and the child must drop the agent socket it inherited or the caller would hang on it.
     * Does nothing while a refresh already holds the lock, so a polling page cannot pile up processes.
     */
    public static function spawn_refresh(): void
    {
        $script = Config::sessioneer_repo_root() . '/host-agent/project_status_refresh.php';

        if (!function_exists('pcntl_fork') || !function_exists('pcntl_exec') || !is_file($script)) {
            error_log('ProjectStatusService: the background refresh needs PHP\'s pcntl extension and ' . $script);

            return;
        }

        $probe = self::lock();

        if ($probe === null) {
            return;
        }

        flock($probe, LOCK_UN);
        fclose($probe);

        $pid = pcntl_fork();

        if ($pid !== 0) {
            return;
        }

        foreach (get_resources() as $resource) {
            if (get_resource_type($resource) === 'stream') {
                @fclose($resource);
            }
        }

        // Opened in order so they become descriptors 0, 1 and 2 (fopen takes the lowest free one).
        $null = @fopen('/dev/null', 'r');
        $out = @fopen('/dev/null', 'a');
        $err = @fopen('/dev/null', 'a');

        pcntl_exec(PHP_BINARY, [$script]);

        exit(1);
    }

    /**
     * The exclusive refresh lock, or null when another process holds it. The caller closes the handle to release it.
     *
     * @return resource|null
     */
    public static function lock()
    {
        $dir = Config::cache_dir();

        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }

        $handle = @fopen($dir . '/project-status-refresh.lock', 'c');

        if ($handle === false) {
            return null;
        }

        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return null;
        }

        return $handle;
    }

    /** @return array{value: array<string, mixed>, fetched_at: float}|null */
    private function cached(): ?array
    {
        try {
            return ProjectStatusCacheStore::read(self::CACHE_KEY);
        } catch (\Throwable $e) {
            $this->degrade($e, 'the cached page could not be read');

            return null;
        }
    }

    /** A failure of the cache or a card source that must not stop the page: logged, and rethrown in debug. */
    private function degrade(\Throwable $e, string $what): void
    {
        error_log('ProjectStatusService: ' . $what . ' - ' . $e::class . ': ' . $e->getMessage());

        if (Config::debug()) {
            throw $e;
        }
    }

    /** @return array<string, mixed> */
    private function compute(): array
    {
        try {
            return $this->build();
        } catch (\Throwable $e) {
            error_log('ProjectStatusService: ' . $e::class . ': ' . $e->getMessage());

            return $this->fail($e instanceof \DomainException ? $e->getMessage() : 'Project status failed: ' . $e->getMessage());
        }
    }

    /** @return array<string, mixed> */
    private function build(): array
    {
        $this->planReads = [];
        $groups = $this->list_groups();
        $map = ProjectMap::load($groups);

        if ($map['errors'] !== []) {
            throw new \DomainException(implode('; ', $map['errors']));
        }

        $targets = [];
        $mappedPairs = [];

        foreach ($map['projects'] as $key => $project) {
            $targets[] = ['key' => (string)$key, 'label' => $project['label'], 'area' => $project['area'], 'group' => $project['group'], 'project' => $project];
            $mappedPairs[$project['area'] . ':' . $project['group']] = true;
        }

        foreach ($groups ?? [] as $group) {
            if (!isset($mappedPairs[$group['area'] . ':' . $group['group']])) {
                $targets[] = ['key' => 'group-' . $group['group'], 'label' => $group['title'], 'area' => $group['area'], 'group' => $group['group'], 'project' => null];
            }
        }

        if ($targets === []) {
            throw new \DomainException('No project is configured: add host-agent/config/projects.php, and check that the Dibs list command can list groups');
        }

        $now = ($this->clock)();
        $cards = [];
        $staleInput = [];
        $failures = [];
        $attempted = 0;

        foreach ($targets as $target) {
            [$cards[], $staleInput[$target['key']], $failure, $read] = $this->card($target, $groups !== null);
            $attempted += $read ? 1 : 0;

            if ($failure !== null) {
                $failures[] = $failure;
            }
        }

        if ($failures !== [] && count($failures) === $attempted) {
            throw new \DomainException(implode('; ', $failures));
        }

        return [
            'ok' => true,
            'generated_at' => gmdate('c', $now),
            'projects' => $cards,
            'stale_items' => (new StaleService(StaleService::days(), $this->clock))->items($staleInput),
        ];
    }

    /** @return list<array{area: int, group: int, title: string}>|null */
    private function list_groups(): ?array
    {
        try {
            return ($this->groups)();
        } catch (\Throwable $e) {
            $this->degrade($e, 'the Dibs group list could not be read');

            return null;
        }
    }

    /**
     * A group that exists but cannot be read fails the page. When the group list is unavailable, a group that
     * cannot be read may simply not exist, so only its own card is degraded; the page then fails when no card at all
     * could be read, which is an outage and not a bad map entry.
     *
     * @param array{key: string, label: string, area: int, group: int, project: array<string, mixed>|null} $target
     * @return array{0: Card, 1: array{tasks: list<array<string, mixed>>, repos: list<array<string, mixed>>}, 2: ?string, 3: bool} the card, its stale input, the read failure, whether a read was tried
     */
    private function card(array $target, bool $groupsKnown): array
    {
        $project = $target['project'];
        $notes = $project['errors'] ?? [];
        $repos = $project === null ? null : ProjectGitService::repos($project['repos'], self::CARD_COMMITS);
        $unreadable = $project !== null && ($target['area'] <= 0 || $target['group'] <= 0 || $this->has_unknown_group($notes));
        $card = [
            'key' => $target['key'], 'label' => $target['label'], 'area' => $target['area'], 'group' => $target['group'], 'mapped' => $project !== null,
            'degraded' => false, 'message' => null,
            'counts' => ['done' => null, 'in_progress' => null, 'planned' => null, 'bugs' => null, 'requests' => null],
            'plan' => null, 'plans' => [], 'next_up' => null, 'inflight' => [], 'bugs' => [], 'requests' => [], 'repos' => $repos,
        ];
        $tasks = [];
        $failure = null;

        $read = $unreadable ? null : DibsReader::read($target['area'], $target['group'], self::WINDOW_DAYS);

        if ($read !== null && $read['ok'] !== true) {
            if ($groupsKnown) {
                throw new \DomainException($target['label'] . ': ' . $read['message']);
            }

            $failure = $target['label'] . ': ' . $read['message'];
            $notes[] = (string)$read['message'];
        } elseif ($read !== null) {
            if ($read['closed']['available'] !== true) {
                $notes[] = (string)$read['closed']['message'];
            }

            $tasks = $this->joined($read['tasks'], $notes);
            $classified = ProjectClassifier::classify($tasks, $read['closed']);
            $card['counts'] = [
                'done' => $classified['counts']['done'], 'in_progress' => $classified['counts']['in_progress'], 'planned' => $classified['counts']['planned'],
                'bugs' => count($classified['bugs']), 'requests' => $classified['counts']['request'],
            ];
            $card['bugs'] = $classified['bugs'];
            $card['requests'] = $classified['requests'];
            $card['inflight'] = $this->inflight($tasks);
            [$card['plan'], $card['next_up']] = $this->plan($tasks, $notes);
            $card['plans'] = $this->plans($tasks);
        }

        $card['degraded'] = $notes !== [];
        $card['message'] = $notes === [] ? null : implode('; ', $notes);

        return [$card, ['tasks' => $tasks, 'repos' => $repos ?? []], $failure, $read !== null];
    }

    /** @param list<string> $notes */
    private function has_unknown_group(array $notes): bool
    {
        foreach ($notes as $note) {
            if (str_starts_with($note, 'Unknown Dibs group')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<array<string, mixed>> $tasks
     * @param list<string> $notes
     * @return list<array<string, mixed>> the tasks with session and dropped; a failed lookup marks none dropped
     */
    private function joined(array $tasks, array &$notes): array
    {
        try {
            return array_values($this->join->join($tasks));
        } catch (\Throwable $e) {
            $this->degrade($e, 'the session lookup failed');
            $notes[] = 'Sessions could not be matched to claims: ' . $e->getMessage();

            return array_map(static fn (array $task): array => $task + ['session' => null, 'dropped' => false], $tasks);
        }
    }

    /**
     * @param list<array<string, mixed>> $tasks
     * @return list<array<string, mixed>>
     */
    private function inflight(array $tasks): array
    {
        $rows = [];

        foreach ($tasks as $task) {
            if ($task['state'] === 'OPEN' && $task['claim'] !== null) {
                $rows[] = ['id' => $task['id'], 'title' => $task['title'], 'claim' => $task['claim'], 'session' => $task['session'], 'dropped' => $task['dropped']];
            }
        }

        return $rows;
    }

    /**
     * @param list<array<string, mixed>> $tasks
     * @param list<string> $notes
     * @return array{0: array{plan_id: int, total: int, open: int, closed: int}|null, 1: array{id: int, title: string, handoff: string|null}|null}
     */
    private function plan(array $tasks, array &$notes): array
    {
        $plan = ProjectClassifier::newest_plan($tasks);

        if ($plan === null || ($this->showPlan === null && trim(Config::sessioneer_config('SESSIONEER_PROJECTS_SHOW_CMD', '')) === '')) {
            return [null, null];
        }

        try {
            $show = $this->read_plan($plan['id']);
        } catch (\Throwable $e) {
            $this->degrade($e, 'the plan could not be read');
            $show = null;
        }

        if ($show === null) {
            $notes[] = 'Plan ' . $plan['id'] . ' could not be read, so progress and next up are unavailable';

            return [null, null];
        }

        $byId = [];

        foreach ($tasks as $task) {
            $byId[$task['id']] = $task;
        }

        $progress = ProjectClassifier::plan_progress($show, $byId);

        return [['plan_id' => $progress['plan_id'], 'total' => $progress['total'], 'open' => $progress['open'], 'closed' => $progress['closed']], $progress['next_up']];
    }

    /** @return array<string, mixed>|null */
    private function plan_from_dibs(int $planId): ?array
    {
        $result = DibsReader::plan($planId);

        return $result['ok'] === true ? $result['plan'] : null;
    }

    /** @return array<string, mixed>|null */
    private function read_plan(int $id): ?array
    {
        if (!array_key_exists($id, $this->planReads)) {
            $this->planReads[$id] = null;
            if ($this->showPlan !== null || trim(Config::sessioneer_config('SESSIONEER_PROJECTS_SHOW_CMD', '')) !== '') {
                $this->planReads[$id] = $this->showPlan !== null ? ($this->showPlan)($id) : $this->plan_from_dibs($id);
            }
        }

        return $this->planReads[$id];
    }

    /** @param list<array<string, mixed>> $tasks
     * @return list<array<string, mixed>>
     */
    private function plans(array $tasks): array
    {
        $entries = [];
        $byId = array_column($tasks, null, 'id');
        foreach (ProjectClassifier::open_plans($tasks) as $plan) {
            try {
                $show = $this->read_plan($plan['id']);
            } catch (\Throwable $e) {
                $this->degrade($e, 'the plan could not be read');
                $show = null;
            }
            $entry = ['plan_id' => $plan['id'], 'title' => $plan['title'], 'read' => $show !== null,
                'total' => null, 'open' => null, 'closed' => null, 'next_up' => null, 'next_line' => null,
                'step_ids' => array_column(array_filter($tasks, static fn (array $t): bool => ($t['parent'] ?? null) === $plan['id']), 'id')];
            if ($show !== null) {
                $progress = ProjectClassifier::plan_progress($show, $byId);
                foreach (['total', 'open', 'closed', 'next_up'] as $key) {
                    $entry[$key] = $progress[$key];
                }
                $entry['next_line'] = ProjectClassifier::next_line($show);
                $entry['step_ids'] = array_column($show['children'] ?? [], 'id');
            }
            $entries[] = $entry;
        }

        return $entries;
    }

    /**
     * @param array<string, mixed> $project
     * @param array<string, array<string, mixed>> $days
     * @param array<string, string> $degraded
     */
    private function fill_completions(array $project, array &$days, array &$degraded): void
    {
        $summary = DibsReader::summary($project['area'], $project['group'], self::WINDOW_DAYS);

        if ($summary['ok'] !== true) {
            $degraded['completions'] = (string)$summary['message'];

            return;
        }

        foreach ($summary['closed_recent'] as $closed) {
            $date = $this->utc_date($closed['closed_at']);

            if ($date !== null && isset($days[$date])) {
                $days[$date]['completions'][] = $closed;
            }
        }

        foreach ($days as $date => $day) {
            usort($days[$date]['completions'], static fn (array $a, array $b): int => strcmp($a['closed_at'], $b['closed_at']));
        }
    }

    /**
     * @param array<string, mixed> $project
     * @param array<string, array<string, mixed>> $days
     * @param array<string, string> $degraded
     */
    private function fill_commits(array $project, array &$days, array &$degraded): void
    {
        $failed = [];
        $seen = [];

        foreach (ProjectGitService::repos($project['repos'], self::TIMELINE_COMMITS) as $repo) {
            if ($repo['ok'] !== true) {
                $failed[] = $repo['path'] . ': ' . $repo['message'];
                continue;
            }

            foreach ($repo['commits'] as $commit) {
                $date = $this->utc_date($commit['date']);

                if ($date !== null && isset($days[$date]) && !isset($seen[$commit['sha']])) {
                    $seen[$commit['sha']] = true;
                    $days[$date]['commits'][] = $commit;
                }
            }
        }

        foreach ($days as $date => $day) {
            usort($days[$date]['commits'], static fn (array $a, array $b): int => strcmp($a['date'], $b['date']));
        }

        if ($failed !== []) {
            $degraded['commits'] = implode('; ', $failed);
        }
    }

    /**
     * @param array<string, mixed> $project
     * @param array<string, array<string, mixed>> $days
     * @param array<string, string> $degraded
     */
    private function fill_sessions(array $project, int $since, array &$days, array &$degraded): void
    {
        try {
            $activity = ($this->activity)($project, $since);
        } catch (\Throwable $e) {
            $this->degrade($e, 'session activity could not be read');
            $degraded['sessions'] = 'Session activity could not be read: ' . $e->getMessage();

            return;
        }

        foreach ($activity as $entry) {
            $date = $this->utc_date($entry['at']);

            if ($date !== null && isset($days[$date])) {
                $days[$date]['sessions'][] = ['session' => $entry['session'], 'at' => $entry['at']];
            }
        }

        foreach ($days as $date => $day) {
            usort($days[$date]['sessions'], static fn (array $a, array $b): int => strcmp($a['at'], $b['at']));
        }
    }

    private function utc_date(string $time): ?string
    {
        try {
            return (new \DateTimeImmutable($time))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d');
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return array{ok: false, message: string} */
    private function fail(string $message): array
    {
        return ['ok' => false, 'message' => $message];
    }
}
