<?php

declare(strict_types=1);

namespace HostAgent\Launch;

use HostAgent\Services\Config;
use HostAgent\SessionFlow\FlowService;
use HostAgent\SessionFlow\Thresholds;
use HostAgent\Stores\SidecarStore;
use Throwable;

/**
 * `dropped_resume`: the dashboard's one-tap "Resume in new worker" for a dropped Dibs task. The browser names only the task
 * id; the workdir comes from a fresh DroppedService::list(), never from the request, and the worker is started by the same
 * ResumePacketService launch as `sessioneer --resume-packet --launch`.
 */
final class DroppedResumeService
{
    private const QUOTA_KEY = 'claude/personal';

    /**
     * @param array<string, mixed> $request
     * @param array<string, mixed> $deps launch, quota, park, dropped (see the defaults below)
     * @return array<string, mixed>
     */
    public static function resume(array $request, array $deps = []): array
    {
        $id = $request['task_id'] ?? null;

        if (is_int($id)) {
            $id = (string)$id;
        }

        if (!is_string($id) || preg_match('/\A[1-9][0-9]{0,9}\z/', $id) !== 1) {
            return self::refuse('task_id must be a Dibs id, digits only');
        }

        if (trim(Config::sessioneer_config('SESSIONEER_DROPPED_CMD', '')) === '') {
            return self::refuse('Dropped-work resume is off: SESSIONEER_DROPPED_CMD is not set');
        }

        $dir = Config::cache_dir();
        is_dir($dir) || @mkdir($dir, 0700, true);
        $lock = @fopen($dir . "/dropped-resume-{$id}.lock", 'c');

        if ($lock === false) {
            return self::refuse('The resume lock could not be opened, so nothing was started');
        }

        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);

            return self::refuse("Task {$id} is already being started");
        }

        try {
            return self::start($id, $deps);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * @param array<string, mixed> $deps
     * @return array<string, mixed>
     */
    private static function start(string $id, array $deps): array
    {
        if (in_array((int)$id, SidecarStore::tasks_by_session(), true)) {
            return self::refuse("Task {$id} already has a worker");
        }

        $list = isset($deps['dropped']) ? $deps['dropped']() : DroppedService::list([]);

        if (($list['ok'] ?? false) !== true) {
            return self::refuse(is_string($list['message'] ?? null) ? $list['message'] : 'The dropped-work list could not be read');
        }

        $item = null;

        foreach (is_array($list['items'] ?? null) ? $list['items'] : [] as $row) {
            if (is_array($row) && (string)($row['task_id'] ?? '') === $id) {
                $item = $row;
                break;
            }
        }

        if ($item === null) {
            return self::refuse("Task {$id} is no longer dropped");
        }

        $reading = self::quota_reading($deps);
        $park = $deps['park'] ?? Thresholds::fromFile(Config::session_flow_thresholds_path())->get('QUOTA_PARK');
        $values = $reading === null ? [] : array_filter([$reading['session_pct'] ?? null, $reading['week_pct'] ?? null], static fn ($v): bool => $v !== null);
        $used = $values === [] ? null : (int)max($values);

        if ($used !== null && $used >= $park) {
            return self::refuse("The Claude quota is at {$used}% (park line {$park}%), so no new worker was started");
        }

        $launch = ['step_id' => $id, 'launch' => true];
        $workdir = $item['workdir'] ?? null;

        if (is_string($workdir) && $workdir !== '' && $workdir[0] === '/' && is_dir($workdir)) {
            $launch['workdir'] = $workdir;
        }

        $reply = isset($deps['launch']) ? $deps['launch']($launch) : ResumePacketService::packet($launch);

        if (($reply['ok'] ?? false) === true) {
            DroppedDashboardService::forget();
        }

        return $reply;
    }

    /**
     * @param array<string, mixed> $deps
     * @return array<string, mixed>|null null when the reading is missing or cannot be read: never a reason to refuse
     */
    private static function quota_reading(array $deps): ?array
    {
        try {
            $reader = $deps['quota'] ?? FlowService::live()['quota'];

            return $reader(self::QUOTA_KEY);
        } catch (Throwable $e) {
            error_log('DroppedResumeService quota read failed: ' . $e::class . ': ' . $e->getMessage());

            return null;
        }
    }

    /** @return array<string, mixed> */
    private static function refuse(string $message): array
    {
        return ['ok' => false, 'message' => $message];
    }
}
