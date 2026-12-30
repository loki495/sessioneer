<?php

declare(strict_types=1);

namespace HostAgent\Launch;

use HostAgent\Services\{Config, ProcessRunner};

/**
 * Asks SESSIONEER_CLAIMS_CMD whether a conversation still holds Dibs claims.
 */
final class ClaimsCheck
{
    /** True when the conversation holds no claim, false when it holds one, null when that could not be read. */
    public static function clear(string $conversationId): ?bool
    {
        $command = trim(Config::sessioneer_config('SESSIONEER_CLAIMS_CMD', ''));
        if ($command === '' || $conversationId === '') {
            return null;
        }
        $result = ProcessRunner::run_process(['timeout', '-k', '5', '15', 'sh', '-c', $command . ' "$1"', 'sh', $conversationId]);
        if ($result['exit'] !== 0) {
            return null;
        }
        $decoded = json_decode($result['stdout']);
        if (is_array($decoded)) {
            return $decoded === [];
        }
        if (is_object($decoded) && array_keys(get_object_vars($decoded)) === ['claims'] && is_array($decoded->claims)) {
            return $decoded->claims === [];
        }

        return null;
    }
}
