<?php

declare(strict_types=1);

namespace HostAgent\Launch;

use HostAgent\Services\Config;
use HostAgent\Services\GitFactsService;
use HostAgent\Services\ProcessRunner;
use HostAgent\Stores\SidecarStore;

/**
 * `sessioneer --resume-packet ID [--launch]`: the one prompt that picks up a dropped Dibs task. It joins the
 * step's contract (the task body for a task that is not a plan step) and latest checkpoint (read through SESSIONEER_STEP_CMD) with live git facts and, as a
 * best effort, the session that left it. Read-only unless the request says `launch` === true, which starts
 * a headless Claude session bound to the step with the packet as its first prompt.
 *
 * It fails closed: an unset or failing step command, output of the wrong shape, a task that is not open or
 * a bad id returns ok:false with no packet.
 */
class ResumePacketService
{
    private const DEFAULT_TIMEOUT_SECONDS = 30;
    private const MAX_PACKET_BYTES = 8000;
    private const MAX_TITLE_BYTES = 200;
    private const MAX_CONTRACT_BYTES = 3000;
    private const CUT_MARKER = "\n[cut: too long]";
    private const LAUNCH_KEYS = ['model', 'effort', 'profile', 'starting_mode', 'from'];

    /**
     * @param array<string, mixed> $request step_id and launch, plus model, effort, profile, starting_mode,
     *                                      workdir and from when launching
     * @return array<string, mixed>
     */
    public static function packet(array $request, ?int $readTimeoutSeconds = null): array
    {
        $stepId = $request['step_id'] ?? null;

        if ((!is_string($stepId) && !is_int($stepId)) || preg_match('/\A[1-9][0-9]{0,9}\z/', (string)$stepId) !== 1) {
            return self::refuse('step_id must be a Dibs id, digits only');
        }

        $stepId = (string)$stepId;
        $step = self::read_step($stepId, $readTimeoutSeconds);

        if (is_string($step)) {
            return self::refuse($step);
        }

        $launch = ($request['launch'] ?? false) === true;
        $checkpoint = self::latest_checkpoint($step['comments']);
        $workdir = $launch && isset($request['workdir']) ? $request['workdir'] : self::state_workdir($checkpoint);

        if ($launch && (!is_string($workdir) || $workdir === '' || $workdir[0] !== '/' || !is_dir($workdir))) {
            return self::refuse('No usable workdir: the request or the checkpoint State must name an existing absolute directory (--workdir)');
        }

        $packet = self::build($stepId, $step, $checkpoint, is_string($workdir) ? $workdir : null);

        if (!$launch) {
            return ['ok' => true, 'packet' => $packet];
        }

        $launchRequest = ['action' => 'launch', 'agent' => 'claude', 'prompt' => $packet, 'workdir' => $workdir, 'task_id' => (int)$stepId, 'launcher' => 'resume packet'];

        foreach (self::LAUNCH_KEYS as $key) {
            if (isset($request[$key])) {
                $launchRequest[$key] = $request[$key];
            }
        }

        $reply = LaunchService::launch($launchRequest);

        return ($reply['ok'] ?? false) === true ? $reply + ['packet' => $packet] : $reply;
    }

    /** @return array<string, mixed> */
    private static function refuse(string $message): array
    {
        return ['ok' => false, 'message' => $message];
    }

    /**
     * @return array{title: string, contract: string, comments: list<array<string, mixed>>}|string the open task, or why it cannot be read
     */
    private static function read_step(string $stepId, ?int $readTimeoutSeconds = null): array|string
    {
        $command = trim(Config::sessioneer_config('SESSIONEER_STEP_CMD', ''));

        if ($command === '') {
            return '--resume-packet is off: SESSIONEER_STEP_CMD is not set';
        }

        $doc = self::read_document((int)$stepId, $readTimeoutSeconds);
        $failed = 'The step command (SESSIONEER_STEP_CMD) failed or printed output that is not the step document';

        $plain = $doc !== null && !array_key_exists('step', $doc) && is_string($doc['body'] ?? null);

        if ($doc === null || (!$plain && !is_array($doc['step'] ?? null)) || !is_string($doc['title'] ?? null)) {
            return $failed;
        }

        if (($doc['state'] ?? null) !== 'OPEN') {
            return "Dibs task {$stepId} is not open, so there is nothing to resume";
        }

        $items = is_array($doc['comments']['items'] ?? null) ? $doc['comments']['items'] : [];

        return [
            'title' => self::oneline($doc['title']),
            'contract' => $plain ? self::body_contract($doc) : self::step_contract($doc['step']),
            'comments' => array_values(array_filter($items, 'is_array')),
        ];
    }

    /** @param array<string, mixed> $step */
    private static function step_contract(array $step): string
    {
        $files = is_array($step['filesLikely'] ?? null) ? array_filter($step['filesLikely'], 'is_string') : [];

        return "Step contract:\nDone when: " . self::clean((string)($step['doneWhen'] ?? ''))
            . "\nEvidence: " . self::clean((string)($step['evidence'] ?? ''))
            . "\nFiles likely: " . implode(', ', array_map([self::class, 'oneline'], $files));
    }

    /** @param array<string, mixed> $doc */
    private static function body_contract(array $doc): string
    {
        $body = self::clean($doc['body']);

        return "Task body:\n" . ($doc['bodyTruncated'] ?? false ? $body . self::CUT_MARKER : $body);
    }

    /** Drops control characters (C0, DEL, C1) other than newline and tab, and invalid UTF-8. */
    private static function clean(string $text): string
    {
        return preg_replace('/[\x00-\x08\x0b-\x1f\x7f\x{80}-\x{9f}]/u', '', mb_scrub($text, 'UTF-8')) ?? '';
    }

    private static function oneline(string $text): string
    {
        return trim((string)preg_replace('/\s+/', ' ', self::clean($text)));
    }

    /** @return array<string, mixed>|null */
    public static function read_document(int $id, ?int $maxTimeoutSeconds = null): ?array
    {
        $command = trim(Config::sessioneer_config('SESSIONEER_STEP_CMD', ''));
        if ($command === '' || $id < 1) {
            return null;
        }
        $timeout = (int)Config::sessioneer_config('SESSIONEER_STEP_CMD_TIMEOUT_SECONDS', (string)self::DEFAULT_TIMEOUT_SECONDS);
        if ($maxTimeoutSeconds !== null) {
            $timeout = min($timeout, max(1, $maxTimeoutSeconds));
        }
        $result = ProcessRunner::run_process(['timeout', '-k', '5', (string)max(1, $timeout), 'sh', '-c', $command . ' "$1"', 'sh', (string)$id]);
        $doc = $result['exit'] === 0 ? json_decode($result['stdout'], true) : null;

        return is_array($doc) && !array_is_list($doc) && (string)($doc['id'] ?? '') === (string)$id && !($doc['withheld'] ?? false) ? $doc : null;
    }

    /**
     * The newest comment that has a "State:" line of its own (the checkpoint), whole.
     *
     * @param list<array<string, mixed>> $comments
     */
    public static function latest_checkpoint(array $comments): ?string
    {
        $best = null;

        foreach ($comments as $comment) {
            $body = is_string($comment['body'] ?? null) ? self::clean($comment['body']) : '';

            if (($comment['withheld'] ?? false) || preg_match('/^State:[ \t]*$/m', $body) !== 1) {
                continue;
            }

            $order = [strtotime((string)($comment['createdAt'] ?? '')) ?: 0, (int)($comment['id'] ?? 0)];

            if ($best === null || $order > $best[0]) {
                $best = [$order, trim($body)];
            }
        }

        return $best[1] ?? null;
    }

    public static function state_workdir(?string $state): ?string
    {
        return $state !== null && preg_match('/^[ \t]*workdir:[ \t]*(\S.*?)[ \t]*$/m', $state, $m) === 1 ? $m[1] : null;
    }

    /**
     * @param array{title: string, contract: string, comments: list<array<string, mixed>>} $step
     */
    private static function build(string $stepId, array $step, ?string $state, ?string $workdir): string
    {
        $opening = "Continue from the handoff in Dibs task {$stepId}. " . self::cut($step['title'], self::MAX_TITLE_BYTES);
        $contract = trim(self::cut($step['contract'], self::MAX_CONTRACT_BYTES));
        $tail = implode("\n\n", array_filter([self::git_line($workdir), self::previous_session($stepId)])) . "\n\n"
            . "Instructions: verify your model and effort suit this step, then claim it with --task {$stepId} and re-verify the state above before you continue.";

        $room = self::MAX_PACKET_BYTES - strlen($opening . $contract . $tail) - 6;
        $stateText = $state === null ? 'No checkpoint with a State: block was found.' : self::cut($state, $room);

        return implode("\n\n", [$opening, $contract, $stateText, $tail]);
    }

    private static function cut(string $text, int $limit): string
    {
        return strlen($text) <= $limit ? $text : mb_strcut($text, 0, max(0, $limit - strlen(self::CUT_MARKER)), 'UTF-8') . self::CUT_MARKER;
    }

    private static function git_line(?string $workdir): string
    {
        $facts = GitFactsService::facts($workdir);

        if ($facts === null) {
            return 'Git: ' . ($workdir === null ? 'no workdir known' : "{$workdir} is not a git work tree or does not exist");
        }

        return "Git (live, {$workdir}): branch " . self::clean($facts['branch'] ?? '(detached)') . ', upstream ' . self::clean($facts['upstream'] ?? 'none')
            . ", ahead {$facts['ahead']}, behind {$facts['behind']}, {$facts['dirty']} dirty, {$facts['untracked']} untracked, {$facts['unpushed']} unpushed";
    }

    /** Best effort: any failure here only leaves the line out. */
    private static function previous_session(string $stepId): ?string
    {
        try {
            $found = self::dropped_session($stepId) ?? self::bound_session($stepId);
        } catch (\Throwable) {
            return null;
        }

        return $found === null ? null : "Previous session on this step: {$found}";
    }

    private static function dropped_session(string $stepId): ?string
    {
        $command = trim(Config::sessioneer_config('SESSIONEER_DROPPED_CMD', ''));
        $rows = $command === '' ? null : DroppedService::dropped_items($command);

        foreach ($rows ?? [] as $row) {
            $parsed = DroppedService::parse($row);

            if ((string)$parsed['task_id'] === $stepId && $parsed['conversation_id'] !== null) {
                return "{$parsed['agent']} conversation {$parsed['conversation_id']}";
            }
        }

        return null;
    }

    private static function bound_session(string $stepId): ?string
    {
        foreach (SidecarStore::tasks_by_session() as $name => $taskId) {
            $sidecar = $taskId !== null && (string)$taskId === $stepId ? SidecarStore::read_sidecar((string)$name) : null;
            $conversation = $sidecar['agent_session_id'] ?? null;

            if (is_string($conversation) && $conversation !== '') {
                return self::clean((string)($sidecar['agent'] ?? 'claude')) . ' conversation ' . self::clean($conversation);
            }
        }

        return null;
    }
}
