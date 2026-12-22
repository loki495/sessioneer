<?php

declare(strict_types=1);

namespace HostAgent\Launch;

use HostAgent\SessionFlow\PromptBuilder;
use HostAgent\Services\Config;
use HostAgent\Services\ProcessRunner;
use HostAgent\Services\TagService;
use HostAgent\Stores\SidecarStore;

/**
 * `sessioneer --adopt ID`: starts a manager session for a Dibs plan, or with `dry_run` prints what it would
 * start. The prompt is the plan continuation sentence, a board of the plan's steps (done, live, lapsed,
 * blocked, unclaimed, each with its worker session when one can be named) and the manager rules.
 *
 * Dibs is reached only through four environment commands, all required: SESSIONEER_STEP_CMD (one step as
 * JSON), SESSIONEER_LIVE_CLAIMS_CMD (every live claim), SESSIONEER_DROPPED_CMD and SESSIONEER_CLAIMS_CMD
 * (as for --dropped). It fails closed: an unset or failing command, output of the wrong shape, a plan that
 * is not open, has no children or more than 40 open ones, or a plan that already has a live claim (unless
 * `force` is true) returns ok:false with nothing launched, dry run or not.
 */
class AdoptService
{
    private const COMMAND_TIMEOUT_SECONDS = 30;
    private const MAX_PROMPT_BYTES = 8000;
    private const MAX_OPEN_STEPS = 40;
    private const MAX_TITLE_BYTES = 120;
    private const MAX_DONE_IDS = 40;
    private const COMMANDS = [
        'step' => 'SESSIONEER_STEP_CMD',
        'live' => 'SESSIONEER_LIVE_CLAIMS_CMD',
        'dropped' => 'SESSIONEER_DROPPED_CMD',
        'claims' => 'SESSIONEER_CLAIMS_CMD',
    ];
    private const LAUNCH_KEYS = ['model', 'effort', 'profile', 'starting_mode', 'from'];
    private const RULES = [
        'You are the manager of this plan. Do not write code beyond small edits; hand each step to a worker.',
        'Start one worker per step with `sessioneer --task <step> ...`, which binds it to the step. Never run two workers on one step.',
        'Resume a lapsed step with `sessioneer --resume-packet <step> --launch`, not with a fresh worker.',
        'Each step needs a Contract in its task and a State checkpoint comment. Check both before you trust a step as handed over.',
        'Ask Andres through the question tool whenever a decision is his; do not guess.',
        'Do not push, open a pull request or merge without his approval.',
        'Release your claims before you finish.',
    ];

    /**
     * @param array<string, mixed> $request plan_id and dry_run, force, workdir, model, effort, profile,
     *                                      starting_mode and from
     * @return array<string, mixed>
     */
    public static function adopt(array $request): array
    {
        $planId = $request['plan_id'] ?? null;

        if ((!is_string($planId) && !is_int($planId)) || preg_match('/\A[1-9][0-9]{0,9}\z/', (string)$planId) !== 1) {
            return self::refuse('plan_id must be a Dibs id, digits only');
        }

        $planId = (string)$planId;
        $commands = [];

        foreach (self::COMMANDS as $kind => $variable) {
            $commands[$kind] = trim(Config::sessioneer_config($variable, ''));

            if ($commands[$kind] === '') {
                return self::refuse("--adopt is off: {$variable} is not set");
            }
        }

        $dryRun = ($request['dry_run'] ?? false) === true;
        $workdir = $request['workdir'] ?? null;

        if (!$dryRun && (!is_string($workdir) || $workdir === '' || $workdir[0] !== '/' || !is_dir($workdir))) {
            return self::refuse('No usable workdir: --workdir must be an existing absolute directory');
        }

        $plan = self::read_plan($commands['step'], $planId);

        if (is_string($plan)) {
            return self::refuse($plan);
        }

        $steps = self::read_open_steps($commands['step'], $plan['children']);

        if (is_string($steps)) {
            return self::refuse($steps);
        }

        $live = self::live_claims($commands['live']);
        $dropped = DroppedService::dropped_items($commands['dropped']);

        if ($live === null) {
            return self::refuse('The live-claims command (SESSIONEER_LIVE_CLAIMS_CMD) failed or printed output that is not a list of claims');
        }

        if ($dropped === null) {
            return self::refuse('The dropped-work command (SESSIONEER_DROPPED_CMD) failed or printed output that is not a list of tasks');
        }

        if (($request['force'] ?? false) !== true) {
            foreach ($live as $row) {
                if ((string)$row['issueId'] === $planId && $row['alive']) {
                    return self::refuse('Plan ' . $planId . ' already has a live claim by ' . self::oneline($row['agentName']) . '. Use --force to adopt it anyway');
                }
            }
        }

        $board = self::build_board($plan['children'], $steps, $live, $dropped, $commands['claims']);

        if (is_string($board)) {
            return self::refuse($board);
        }

        $prompt = self::prompt($planId, $board);

        if ($dryRun) {
            return ['ok' => true, 'dry_run' => true, 'prompt' => $prompt, 'board' => $board];
        }

        $launchRequest = ['action' => 'launch', 'agent' => 'claude', 'prompt' => $prompt, 'workdir' => $workdir, 'task_id' => (int)$planId, 'launcher' => 'adopt'];

        foreach (self::LAUNCH_KEYS as $key) {
            if (isset($request[$key])) {
                $launchRequest[$key] = $request[$key];
            }
        }

        $reply = LaunchService::launch($launchRequest);

        if (($reply['ok'] ?? false) !== true || !is_string($reply['name'] ?? null)) {
            return $reply;
        }

        $result = ['ok' => true, 'name' => $reply['name'], 'plan_id' => (int)$planId, 'prompt' => $prompt, 'board' => $board];

        return $result + self::tag(
            $reply['name'],
            (string)$workdir
        );
    }

    /** @return array<string, mixed> */
    private static function refuse(string $message): array
    {
        return ['ok' => false, 'message' => $message];
    }

    /** Replaces control characters (C0, DEL, C1, line and paragraph separators) and collapses whitespace, so a text stays on one line. */
    private static function oneline(string $text): string
    {
        $text = (string)preg_replace('/[\x00-\x1f\x7f\x{80}-\x{9f}\x{2028}\x{2029}]/u', ' ', mb_scrub($text, 'UTF-8'));

        return trim((string)preg_replace('/\s+/u', ' ', $text));
    }

    private static function title(string $text): string
    {
        return trim(mb_strcut(self::oneline($text), 0, self::MAX_TITLE_BYTES, 'UTF-8'));
    }

    /**
     * Runs a Dibs command and decodes its JSON, or null when it fails, times out or prints something else.
     */
    private static function run_json(string $command, ?string $argument = null): mixed
    {
        $argv = ['timeout', '-k', '5', (string)self::step_timeout(), 'sh', '-c', $argument === null ? $command : $command . ' "$1"', 'sh'];

        if ($argument !== null) {
            $argv[] = $argument;
        }

        $result = ProcessRunner::run_process($argv);

        return $result['exit'] === 0 ? json_decode($result['stdout'], true) : null;
    }

    private static function step_timeout(): int
    {
        return max(1, (int)Config::sessioneer_config('SESSIONEER_STEP_CMD_TIMEOUT_SECONDS', (string)self::COMMAND_TIMEOUT_SECONDS));
    }

    /**
     * @return array<string, mixed>|null the step document when it names the step and has the given shape
     */
    private static function read_step(string $command, string $id): ?array
    {
        $doc = self::run_json($command, $id);

        if (!is_array($doc) || array_is_list($doc) || (string)($doc['id'] ?? '') !== $id || !is_string($doc['title'] ?? null) || !is_string($doc['state'] ?? null)) {
            return null;
        }

        return $doc;
    }

    /**
     * @return array{children: list<array{id: int, title: string, state: string}>}|string the open plan, or why it cannot be adopted
     */
    private static function read_plan(string $command, string $planId): array|string
    {
        $failed = 'The step command (SESSIONEER_STEP_CMD) failed or printed output that is not the plan document';
        $doc = self::read_step($command, $planId);

        if ($doc === null || !is_array($doc['children'] ?? null) || !array_is_list($doc['children'])) {
            return $failed;
        }

        $children = [];

        foreach ($doc['children'] as $child) {
            if (!is_array($child) || !is_int($child['id'] ?? null) || !is_string($child['state'] ?? null)) {
                return $failed;
            }

            $children[] = ['id' => $child['id'], 'title' => is_string($child['title'] ?? null) ? $child['title'] : '', 'state' => $child['state']];
        }

        if ($doc['state'] !== 'OPEN') {
            return "Dibs plan {$planId} is not open, so there is nothing to adopt";
        }

        if ($children === []) {
            return "Dibs plan {$planId} has no steps to manage";
        }

        $open = count(array_filter($children, static fn (array $c): bool => $c['state'] !== 'CLOSED'));

        if ($open > self::MAX_OPEN_STEPS) {
            return "Dibs plan {$planId} has {$open} open steps; --adopt manages at most " . self::MAX_OPEN_STEPS;
        }

        return ['children' => $children];
    }

    /**
     * @param list<array{id: int, title: string, state: string}> $children
     * @return array<int, list<int>>|string the open blockers of every open child by id, or why one cannot be read
     */
    private static function read_open_steps(string $command, array $children): array|string
    {
        $blockers = [];

        foreach ($children as $child) {
            if ($child['state'] === 'CLOSED') {
                continue;
            }

            $doc = self::read_step($command, (string)$child['id']);
            $step = $doc['step'] ?? null;
            $blockedBy = is_array($step) ? ($step['blockedBy'] ?? []) : null;

            if ($doc === null || !is_array($blockedBy) || !array_is_list($blockedBy)) {
                return "The step command (SESSIONEER_STEP_CMD) failed or printed output that is not the document of step {$child['id']}";
            }

            $blockers[$child['id']] = [];

            foreach ($blockedBy as $blocker) {
                if (!is_array($blocker) || !is_int($blocker['id'] ?? null) || !is_string($blocker['state'] ?? null)) {
                    return "The step command (SESSIONEER_STEP_CMD) printed a blocker of step {$child['id']} that is not an id and a state";
                }

                if ($blocker['state'] !== 'CLOSED') {
                    $blockers[$child['id']][] = $blocker['id'];
                }
            }
        }

        return $blockers;
    }

    /**
     * @return list<array{issueId: int, agentName: string, alive: bool}>|null
     */
    private static function live_claims(string $command): ?array
    {
        $rows = self::run_json($command);

        if (!is_array($rows) || !array_is_list($rows)) {
            return null;
        }

        $claims = [];

        foreach ($rows as $row) {
            if (!is_array($row) || !is_int($row['issueId'] ?? null) || !is_string($row['agentName'] ?? null)) {
                return null;
            }

            $claims[] = ['issueId' => $row['issueId'], 'agentName' => $row['agentName'], 'alive' => ($row['isCurrentlyAlive'] ?? true) !== false];
        }

        return $claims;
    }

    /**
     * @param list<array{id: int, title: string, state: string}> $children
     * @param array<int, list<int>> $blockers
     * @param list<array{issueId: int, agentName: string, alive: bool}> $live
     * @param list<array<string, mixed>> $dropped
     * @return list<array{id: int, title: string, state: string, worker: ?string, blocked_by: list<int>, note: ?string}>|string
     */
    private static function build_board(array $children, array $blockers, array $live, array $dropped, string $claimsCommand): array|string
    {
        $liveBy = [];

        foreach ($live as $row) {
            if ($row['alive'] && !isset($liveBy[$row['issueId']])) {
                $liveBy[$row['issueId']] = $row['agentName'];
            }
        }

        $droppedBy = [];

        foreach ($dropped as $row) {
            $parsed = DroppedService::parse($row);
            $droppedBy[$parsed['task_id']] ??= $row;
        }

        $held = [];
        $board = [];

        foreach ($children as $child) {
            $id = $child['id'];
            $entry = ['id' => $id, 'title' => self::title($child['title']), 'state' => 'unclaimed', 'worker' => null, 'blocked_by' => [], 'note' => null];

            if ($child['state'] === 'CLOSED') {
                $entry['state'] = 'done';
            } elseif (isset($liveBy[$id])) {
                $entry['state'] = 'live';
                $entry['worker'] = self::worker($liveBy[$id], self::conversation_of($liveBy[$id]));
            } elseif (isset($droppedBy[$id])) {
                $parsed = DroppedService::parse($droppedBy[$id]);
                $conversation = $parsed['conversation_id'];
                $worker = self::worker((string)$droppedBy[$id]['agentName'], $conversation);
                $holds = false;

                if ($conversation !== null) {
                    $held[$conversation] ??= ClaimIdentity::claims_held($claimsCommand, $conversation);

                    if ($held[$conversation] === null) {
                        return 'The claims check (SESSIONEER_CLAIMS_CMD) failed, so the board cannot be built';
                    }

                    $holds = $held[$conversation];
                }

                if ($holds) {
                    $entry['note'] = "left by {$worker}, which still holds a claim";
                } else {
                    $entry['state'] = 'lapsed';
                    $entry['worker'] = $worker;
                }
            } elseif (($blockers[$id] ?? []) !== []) {
                $entry['state'] = 'blocked';
                $entry['blocked_by'] = $blockers[$id];
            }

            $board[] = $entry;
        }

        return $board;
    }

    private static function conversation_of(string $agentName): ?string
    {
        $parts = explode(':', $agentName);
        $id = count($parts) >= 3 ? end($parts) : '';

        return preg_match('/^[A-Za-z0-9_.-]+$/', $id) === 1 ? $id : null;
    }

    /** "<session name> (<agent> conversation <id>)" when the conversation is a tracked session, else the agent name. */
    private static function worker(string $agentName, ?string $conversation): string
    {
        if ($conversation !== null) {
            try {
                $session = SidecarStore::find_by_agent_session_id($conversation);
            } catch (\Throwable) {
                $session = null;
            }

            if ($session !== null) {
                return self::oneline($session . ' (' . explode(':', $agentName)[0] . ' conversation ' . $conversation . ')');
            }
        }

        return self::oneline($agentName);
    }

    /**
     * @param list<array{id: int, title: string, state: string, worker: ?string, blocked_by: list<int>, note: ?string}> $board
     */
    private static function prompt(string $planId, array $board): string
    {
        $done = array_values(array_map(static fn (array $row): int => $row['id'], array_filter($board, static fn (array $row): bool => $row['state'] === 'done')));
        $rows = [];

        foreach ($board as $row) {
            if ($row['state'] === 'done') {
                continue;
            }

            $line = "- {$row['id']} [{$row['state']}] {$row['title']}";
            $line .= $row['blocked_by'] === [] ? '' : ' | blocked by ' . implode(', ', $row['blocked_by']);
            $line .= $row['worker'] === null ? '' : " | worker: {$row['worker']}";
            $line .= $row['note'] === null ? '' : " | note: {$row['note']}";
            $rows[] = $line;
        }

        $shown = array_slice($done, 0, self::MAX_DONE_IDS);
        $doneLine = $done === [] ? 'Done: none.' : 'Done: ' . count($done) . ' steps (ids ' . implode(', ', $shown) . (count($done) > count($shown) ? ', and ' . (count($done) - count($shown)) . ' more' : '') . ').';
        $head = PromptBuilder::plan($planId) . "\n\nBoard of plan {$planId}, " . count($rows) . ' open steps, one line each:';
        $tail = "\n" . $doneLine . "\n\nManager rules:\n- " . implode("\n- ", self::RULES);

        for ($keep = count($rows); $keep > 0; $keep--) {
            $cut = count($rows) - $keep;
            $text = $head . "\n" . implode("\n", array_slice($rows, 0, $keep)) . ($cut > 0 ? "\n[cut: {$cut} more open steps]" : '') . $tail;

            if (strlen($text) <= self::MAX_PROMPT_BYTES) {
                return $text;
            }
        }

        return $head . ($rows === [] ? '' : "\n[cut: " . count($rows) . ' more open steps]') . $tail;
    }

    /**
     * Adds `orchestrator` and `project <name>`; a tag that cannot be added is reported, never fatal.
     *
     * @return array{tags: list<string>, tags_error?: string}
     */
    private static function tag(string $session, string $workdir): array
    {
        $tags = ['orchestrator'];
        $error = null;

        try {
            $tags[] = TagService::parse(['project ' . self::project_name($workdir)])[0];
        } catch (\InvalidArgumentException $e) {
            $error = $e->getMessage();
        }

        try {
            $applied = SidecarStore::edit_tags($session, 'add', $tags);
        } catch (\InvalidArgumentException $e) {
            $applied = SidecarStore::read_sidecar($session)['tags'] ?? [];
            $error = $e->getMessage();
        }

        return ['tags' => $applied] + ($error === null ? [] : ['tags_error' => $error]);
    }

    /** The directory name of the git main work tree when the workdir is in a repository (linked work trees included), else of the workdir. */
    private static function project_name(string $workdir): string
    {
        $result = ProcessRunner::run_process(['git', '-C', $workdir, 'rev-parse', '--path-format=absolute', '--git-common-dir']);
        $common = $result['exit'] === 0 ? rtrim(trim($result['stdout']), '/') : '';

        if ($common === '') {
            return basename($workdir);
        }

        return basename($common) === '.git' ? basename(dirname($common)) : (string)preg_replace('/\.git\z/', '', basename($common));
    }
}
