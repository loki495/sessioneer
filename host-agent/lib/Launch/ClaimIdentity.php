<?php

declare(strict_types=1);

namespace HostAgent\Launch;

use HostAgent\Services\ProcessRunner;

/**
 * What a Dibs claim's agent name ('<agent>:<session name>:<conversation id>') says, and whether a
 * conversation still holds a live claim. Shared by `--dropped` and the project status session join.
 */
class ClaimIdentity
{
    private const CLAIMS_TIMEOUT_SECONDS = '15';

    /** @return array{agent: string, conversation_id: ?string} */
    public static function parse(string $agentName): array
    {
        $parts = explode(':', $agentName);
        $id = count($parts) >= 3 ? end($parts) : '';

        return [
            'agent' => $parts[0],
            'conversation_id' => preg_match('/^[A-Za-z0-9_.-]+$/', $id) === 1 ? $id : null,
        ];
    }

    /** True when the conversation holds a live claim, false when it holds none, null when the check cannot say. */
    public static function claims_held(string $command, string $conversationId): ?bool
    {
        if (trim($command) === '') {
            return null;
        }

        $result = ProcessRunner::run_process(['timeout', '-k', '5', self::CLAIMS_TIMEOUT_SECONDS, 'sh', '-c', $command . ' "$1"', 'sh', $conversationId]);
        $shape = json_decode($result['stdout']);
        $decoded = json_decode($result['stdout'], true);

        if ($result['exit'] !== 0 || !is_array($decoded)) {
            return null;
        }

        $claims = is_array($shape) ? $decoded : (is_object($shape) && is_array($shape->claims ?? null) ? $decoded['claims'] : null);

        return is_array($claims) ? $claims !== [] : null;
    }
}
