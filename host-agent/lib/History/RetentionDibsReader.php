<?php
declare(strict_types=1);
namespace HostAgent\History;

use HostAgent\Services\{Config, ProcessRunner};

final class RetentionDibsReader
{
    public static function configured(): bool
    {
        return trim(Config::sessioneer_config('SESSIONEER_STEP_CMD', '')) !== '';
    }

    /** @return array{state: string, closed_at: ?int, parent_state: ?string}|null */
    public static function read(int $taskId): ?array
    {
        if (!self::configured() || $taskId < 1) return null;
        $command = trim(Config::sessioneer_config('SESSIONEER_STEP_CMD', ''));
        $timeout = max(1, (int)Config::sessioneer_config('SESSIONEER_STEP_CMD_TIMEOUT_SECONDS', '30'));
        $result = ProcessRunner::run_process(['timeout', '-k', '5', (string)$timeout, 'sh', '-c', $command . ' "$1"', 'sh', (string)$taskId]);
        $doc = $result['exit'] === 0 ? json_decode($result['stdout'], true) : null;
        if (!is_array($doc) || ($doc['id'] ?? null) !== $taskId || !in_array($doc['state'] ?? null, ['OPEN', 'CLOSED'], true)) return null;
        $closed = null;
        if ($doc['state'] === 'CLOSED') {
            $value = $doc['closing']['closedAt'] ?? null;
            $closed = is_string($value) ? strtotime($value) : false;
            if ($closed === false) return null;
        }
        $parent = null;
        if (array_key_exists('parent', $doc)) {
            if (!is_array($doc['parent']) || !is_string($doc['parent']['state'] ?? null)) return null;
            $parent = $doc['parent']['state'];
        }
        return ['state' => $doc['state'], 'closed_at' => $closed, 'parent_state' => $parent];
    }
}
