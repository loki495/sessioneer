<?php

declare(strict_types=1);

namespace HostAgent\Services\ProjectStatus;

use HostAgent\Launch\ClaimIdentity;
use HostAgent\Services\Config;
use HostAgent\Stores\SidecarStore;

/**
 * Attaches the tracked session to each claimed task and marks the dropped ones: a claim whose conversation
 * has no tracked session and no live claim. Fails closed as `--dropped` does: a claims check that cannot
 * say never marks a task dropped, and a failing session lookup propagates instead of returning a partial list.
 */
class ProjectSessionJoin
{
    /** @var callable(string): ?string */
    private $findSession;

    /** @var callable(string): ?bool */
    private $claimsHeld;

    public function __construct(?callable $findSession = null, ?callable $claimsHeld = null)
    {
        $this->findSession = $findSession ?? static fn (string $id): ?string => SidecarStore::find_by_agent_session_id($id);
        $this->claimsHeld = $claimsHeld ?? static fn (string $id): ?bool => ClaimIdentity::claims_held(Config::sessioneer_config('SESSIONEER_CLAIMS_CMD', ''), $id);
    }

    /**
     * @param array<array-key, array<string, mixed>> $tasks DibsReader::tasks() rows
     * @return array<array-key, array<string, mixed>>
     */
    public function join(array $tasks): array
    {
        $out = [];

        foreach ($tasks as $key => $task) {
            [$session, $dropped] = $this->resolve($task['claim'] ?? null);
            $out[$key] = $task + ['session' => $session, 'dropped' => $dropped];
        }

        return $out;
    }

    /** @return array{0: ?array{session_name: string, conversation_id: string}, 1: bool} */
    private function resolve(mixed $claim): array
    {
        $id = is_array($claim) ? ($claim['conversation_id'] ?? null) : null;

        if (!is_string($id)) {
            return [null, false];
        }

        $name = ($this->findSession)($id);

        if ($name !== null) {
            return [['session_name' => $name, 'conversation_id' => $id], false];
        }

        if (($claim['alive'] ?? false) === true && ($claim['expired'] ?? false) === false) {
            return [null, false];
        }

        return [null, ($this->claimsHeld)($id) === false];
    }
}
