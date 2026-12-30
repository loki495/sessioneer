<?php
declare(strict_types=1);

namespace HostAgent\Attention;

use HostAgent\Launch\DroppedResumeService;
use HostAgent\Launch\ResumePacketService;
use HostAgent\Services\Config;
use HostAgent\SessionFlow\Thresholds;
use HostAgent\Stores\SidecarStore;

final class AttentionContinueService
{
    private const READ_BUDGET_SECONDS = 20;
    private const READ_TIMEOUT_SECONDS = 3;
    /** @param array<string, mixed> $request
     * @param array<string, mixed> $deps
     * @return array<string, mixed>
     */
    public static function continue(array $request, array $deps = []): array
    {
        $id = $request['plan_id'] ?? null;
        if ((!is_string($id) && !is_int($id)) || preg_match('/\A[1-9][0-9]{0,9}\z/', (string)$id) !== 1) {
            return self::refuse('plan_id must be a Dibs id, digits only');
        }
        if (!isset($deps['read']) && trim(Config::sessioneer_config('SESSIONEER_STEP_CMD', '')) === '') {
            return self::refuse('Continue is off: SESSIONEER_STEP_CMD is not set');
        }
        $id = (int)$id;
        $dir = Config::cache_dir();
        is_dir($dir) || @mkdir($dir, 0700, true);
        $lock = @fopen($dir . "/attention-continue-{$id}.lock", 'c');
        if ($lock === false) {
            return self::refuse('The continue lock could not be opened, so nothing was started');
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            return self::refuse("Plan {$id} is already being continued");
        }
        try {
            return self::start($id, $deps);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @param array<string, mixed> $deps
     * @return array<string, mixed>
     */
    private static function start(int $id, array $deps): array
    {
        $deadline = microtime(true) + self::READ_BUDGET_SECONDS;
        $read = $deps['read'] ?? static fn (int $n): ?array => ResumePacketService::read_document($n, self::READ_TIMEOUT_SECONDS);
        $plan = $read($id);
        if (!is_array($plan) || ($plan['withheld'] ?? false) || ($plan['id'] ?? null) !== $id) {
            return self::refuse("Plan {$id} could not be read from Dibs");
        }
        if (($plan['state'] ?? null) !== 'OPEN') {
            return self::refuse("Plan {$id} is not open");
        }
        $children = $plan['children'] ?? [];
        $ids = array_merge([$id], array_column($children, 'id'));
        $live = isset($deps['live_tasks']) ? $deps['live_tasks']() : SidecarStore::tasks_by_session();
        foreach ($live as $name => $task) {
            if (in_array($task, $ids, true)) {
                return self::refuse("Plan {$id} already has a live session: {$name}");
            }
        }
        $step = self::ready_step($plan, $read, $deadline);
        if ($step === 'timeout') {
            return self::refuse('Dibs took too long to read, so nothing was started');
        }
        if ($step === 'none') {
            return self::refuse("Plan {$id} has no open step that is ready to start");
        }
        $reading = DroppedResumeService::quota_reading($deps);
        $park = $deps['park'] ?? Thresholds::fromFile(Config::session_flow_thresholds_path())->get('QUOTA_PARK');
        $values = array_filter([$reading['session_pct'] ?? null, $reading['week_pct'] ?? null], 'is_numeric');
        $used = $values === [] ? null : (int)max($values);
        if ($used !== null && $used >= $park) {
            return self::refuse("The Claude quota is at {$used}% (park line {$park}%), so nothing was started");
        }
        $workdir = self::known_workdir($plan, $step);
        if ($workdir === null) {
            return self::refuse("No workdir is known for plan {$id}: add a workdir: line to its handoff or the step's checkpoint");
        }
        $request = ['step_id' => (string)$step['id'], 'launch' => true, 'workdir' => $workdir];
        foreach (['model', 'effort'] as $key) {
            $v = $step['step'][$key] ?? null;
            if (is_string($v) && preg_match('/\A[A-Za-z0-9._\[\]-]{1,64}\z/', $v) === 1) {
                $request[$key] = $v;
            }
        }
        if (microtime(true) >= $deadline) {
            return self::refuse('Dibs took too long to read, so nothing was started');
        }
        $reply = isset($deps['launch']) ? $deps['launch']($request) : ResumePacketService::packet($request, self::READ_TIMEOUT_SECONDS);
        if (($reply['ok'] ?? false) === true) {
            isset($deps['forget']) ? $deps['forget']() : AttentionService::forget();
            $reply['step_id'] = $step['id'];
        }
        return $reply;
    }

    /**
     * The first open child whose blockers are all closed, read in full; 'timeout' when the read budget ran out first,
     * 'none' when no open child is ready (only the first ten open children are read).
     *
     * @param array<string, mixed> $plan
     * @param callable(int): ?array<string, mixed> $read
     * @return array<string, mixed>|'timeout'|'none'
     */
    public static function ready_step(array $plan, callable $read, float $deadline): array|string
    {
        $reads = 0;
        foreach ($plan['children'] ?? [] as $child) {
            if (microtime(true) + self::READ_TIMEOUT_SECONDS >= $deadline) {
                return 'timeout';
            }
            if (($child['state'] ?? null) !== 'OPEN') {
                continue;
            }
            if (++$reads > 10) {
                break;
            }
            $doc = $read($child['id']);
            if (!is_array($doc) || ($doc['withheld'] ?? false) || ($doc['id'] ?? null) !== $child['id'] || ($doc['state'] ?? null) !== 'OPEN') {
                continue;
            }
            $blocked = array_filter($doc['step']['blockedBy'] ?? [], static fn (array $b): bool => ($b['state'] ?? null) === 'OPEN');
            if ($blocked === []) {
                return $doc;
            }
        }
        return 'none';
    }

    /**
     * The workdir: line of the step's latest checkpoint, else of the plan's newest comment that has one; null unless it
     * names an existing absolute directory.
     *
     * @param array<string, mixed> $plan
     * @param array<string, mixed> $step
     */
    public static function known_workdir(array $plan, array $step): ?string
    {
        $workdir = ResumePacketService::state_workdir(ResumePacketService::latest_checkpoint($step['comments']['items'] ?? []));
        if ($workdir === null) {
            $comments = array_filter($plan['comments']['items'] ?? [], static fn (array $c): bool => !($c['withheld'] ?? false));
            usort($comments, static fn (array $a, array $b): int =>
                [strtotime($b['createdAt'] ?? '') ?: 0, $b['id'] ?? 0] <=> [strtotime($a['createdAt'] ?? '') ?: 0, $a['id'] ?? 0]);
            foreach ($comments as $comment) {
                $workdir = ResumePacketService::state_workdir($comment['body'] ?? null);
                if ($workdir !== null) {
                    break;
                }
            }
        }
        return $workdir === null || $workdir === '' || $workdir[0] !== '/' || !is_dir($workdir) ? null : $workdir;
    }

    /** @return array{ok: false, message: string} */
    private static function refuse(string $message): array
    {
        return ['ok' => false, 'message' => $message];
    }
}
