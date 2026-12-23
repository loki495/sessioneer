<?php

declare(strict_types=1);

namespace HostAgent\Mcp;

use HostAgent\Launch\LaunchService;
use HostAgent\Launch\SessionControl;
use HostAgent\Runtimes\RuntimeType;
use HostAgent\SessionFlow\FlowService;
use HostAgent\SessionFlow\ResetSchedule;
use HostAgent\Stores\SidecarStore;

/**
 * The host half of the MCP run tools: launch, resume, stop, wake, schedule after a reset, rotate and offer a
 * rotation. McpWriteService has already checked the host gate and the allowlist. Each tool re-checks its own
 * arguments, builds the request to the existing launcher or flow service from whitelisted keys only (so `from`,
 * `force`, `as_user`, `allowed_tools`, `runtime`, `post`, `dry_run`, `tags` and the like are never forwarded), and
 * stamps every caller-supplied free text as a peer message from the connector.
 */
final class McpRunService
{
    private const AGENTS = ['claude', 'codex', 'ollama', 'opencode'];
    private const MODES = ['default', 'plan', 'acceptEdits', 'auto', 'dontAsk'];
    private const TEXT_LIMIT = 4000;
    private const TITLE_LIMIT = 200;
    private const TASK_MAX = 9999999999;
    private const ID = '/^[A-Za-z0-9._:-]{1,200}$/D';
    private const PROFILE = '/^[A-Za-z0-9._-]{1,64}$/D';
    private const MODEL = '/^[A-Za-z0-9._:\/\[\]-]{1,100}$/D';
    private const EFFORT = '/^[a-z]{1,20}$/D';
    private const RESET_AGENT = '/^[a-z]{1,40}$/D';

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public static function call(string $tool, array $args, string $client): array
    {
        return match ($tool) {
            'launch_session' => self::launch($args, $client),
            'resume_session' => self::resume($args, $client),
            'kill_session' => self::kill($args),
            'schedule_wake' => self::schedule_wake($args, $client),
            'cancel_wake' => self::cancel_wake($args),
            'schedule_reset' => self::schedule_reset($args),
            'rotate_session' => self::rotate($args, $client),
            'offer_rotation' => self::offer($args, $client),
            default => ['ok' => false, 'message' => 'Unknown or refused tool'],
        };
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private static function launch(array $args, string $client): array
    {
        $bad = self::problem($args, ['agent' => ['agent', true], 'workdir' => ['string', true], 'prompt' => ['text', true], 'mode' => ['mode', false], 'title' => ['title', false], 'profile' => ['profile', false], 'model' => ['model', false], 'effort' => ['effort', false], 'task_id' => ['task', false], 'no_task_reason' => ['title', false]]);

        if ($bad !== null) {
            return self::refuse($bad);
        }

        $dir = McpLaunchRoots::check((string)$args['workdir']);

        if (!$dir['ok']) {
            return self::refuse($dir['message']);
        }

        return LaunchService::launch(self::compact([
            'agent' => $args['agent'],
            'workdir' => $dir['path'],
            'prompt' => McpStamp::stamp($client, (string)$args['prompt']),
            'model' => $args['model'] ?? null,
            'effort' => $args['effort'] ?? null,
            'starting_mode' => ($args['mode'] ?? 'default') === 'default' ? null : $args['mode'],
            'profile' => $args['profile'] ?? null,
            'set_name' => $args['title'] ?? null,
            'task_id' => $args['task_id'] ?? null,
            'no_task_reason' => $args['no_task_reason'] ?? null,
            'launcher' => 'mcp',
            'launcher_id' => $client,
        ]));
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private static function resume(array $args, string $client): array
    {
        $bad = self::problem($args, ['agent' => ['agent', true], 'conversation_id' => ['id', true], 'prompt' => ['text', false], 'profile' => ['profile', false], 'model' => ['model', false], 'effort' => ['effort', false], 'workdir' => ['string', false]]);

        if ($bad !== null) {
            return self::refuse($bad);
        }

        $workdir = self::checked_workdir($args, false);

        if (is_array($workdir)) {
            return $workdir;
        }

        $holder = SessionControl::resolve((string)$args['conversation_id']);

        if ($holder === null && $workdir === null) {
            return self::refuse('workdir is required to resume an untracked conversation');
        }

        if ($holder !== null) {
            // The launch reuses or resumes the holder in its own cwd, so that cwd must pass whatever workdir is given.
            $own = self::session_workdir([], $holder);

            if (is_array($own)) {
                return $own;
            }

            $workdir = self::session_workdir($args, $holder);

            if (is_array($workdir)) {
                return $workdir;
            }
        }

        // A tmux session has no input queue: a prompt typed over its permission prompt would answer or corrupt it.
        if ($holder !== null && isset($args['prompt']) && (SidecarStore::read_sidecar($holder)['runtime'] ?? RuntimeType::TMUX) === RuntimeType::TMUX
            && PromptFingerprint::is_blocked(\sessioneer_dispatch_action(['action' => 'session_detail', 'session' => $holder]))) {
            return self::refuse("Session {$holder} is waiting on a prompt; answer it with answer_prompt first");
        }

        return LaunchService::launch(self::compact([
            'agent' => $args['agent'],
            'agent_session_id' => $args['conversation_id'],
            'prompt' => isset($args['prompt']) ? McpStamp::stamp($client, (string)$args['prompt']) : null,
            'model' => $args['model'] ?? null,
            'effort' => $args['effort'] ?? null,
            'profile' => $args['profile'] ?? null,
            'workdir' => $workdir,
            'launcher' => 'mcp',
            'launcher_id' => $client,
        ]));
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private static function kill(array $args): array
    {
        $bad = self::problem($args, ['target' => ['id', true]]);

        if ($bad !== null) {
            return self::refuse($bad);
        }

        $name = self::session((string)$args['target']);

        if (is_array($name)) {
            return $name;
        }

        return LaunchService::kill(['target' => $name, 'agent' => self::agent_of($name)]);
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private static function schedule_wake(array $args, string $client): array
    {
        $bad = self::problem($args, ['target' => ['id', true], 'at' => ['int', true], 'message' => ['text', true]]);

        if ($bad !== null) {
            return self::refuse($bad);
        }

        return SessionControl::wake(['target' => $args['target'], 'at' => $args['at'], 'message' => McpStamp::stamp($client, (string)$args['message'])]);
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private static function cancel_wake(array $args): array
    {
        $bad = self::problem($args, ['job' => ['number', true]]);

        return $bad !== null ? self::refuse($bad) : SessionControl::wake_cancel(['job' => $args['job']]);
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private static function schedule_reset(array $args): array
    {
        $bad = self::problem($args, ['agent' => ['reset_agent', true], 'expected_reset_at' => ['int', true], 'profile' => ['profile', false], 'wake_target' => ['id', false], 'handoff_id' => ['number', false], 'plan_id' => ['number', false], 'workdir' => ['string', false]])
            ?? self::exactly_one($args, ['wake_target', 'handoff_id', 'plan_id']);

        if ($bad === null && isset($args['workdir']) && isset($args['wake_target'])) {
            $bad = 'workdir applies only with handoff_id or plan_id';
        }

        if ($bad !== null) {
            return self::refuse($bad);
        }

        $workdir = null;

        // Only a fresh start launches a session; waking a tracked one is not gated.
        if (!isset($args['wake_target'])) {
            $workdir = self::checked_workdir($args, true);

            if (is_array($workdir)) {
                return $workdir;
            }
        }

        $agent = (string)$args['agent'];
        $profiles = ResetSchedule::resets()['agents'][$agent]['profiles'] ?? null;

        if (!is_array($profiles)) {
            return self::refuse("Unknown agent {$agent}");
        }

        $profile = $args['profile'] ?? null;

        // Same resolution as `sessioneer --schedule-reset`: a lone profile needs no name.
        if ($profile === null && count($profiles) === 1) {
            $profile = (string)array_key_first($profiles);
        }

        if ($profile === null) {
            return self::refuse("{$agent} needs a profile: " . implode(', ', array_map('strval', array_keys($profiles))));
        }

        return ResetSchedule::schedule(self::compact([
            'approved' => true,
            'agent' => $agent,
            'profile' => $profile,
            'expected_reset_at' => $args['expected_reset_at'],
            'session' => $args['wake_target'] ?? null,
            'handoff_id' => isset($args['handoff_id']) ? (string)$args['handoff_id'] : null,
            'plan_id' => isset($args['plan_id']) ? (string)$args['plan_id'] : null,
            'workdir' => $workdir,
        ]));
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private static function rotate(array $args, string $client): array
    {
        $bad = self::problem($args, ['target' => ['id', true], 'handoff_id' => ['number', false], 'plan_id' => ['number', false], 'prompt' => ['text', false], 'agent' => ['agent', false], 'model' => ['model', false], 'effort' => ['effort', false], 'profile' => ['profile', false], 'workdir' => ['string', false], 'title' => ['title', false]])
            ?? self::exactly_one($args, ['handoff_id', 'plan_id', 'prompt']);

        if ($bad !== null) {
            return self::refuse($bad);
        }

        $workdir = self::checked_workdir($args, false);

        if (is_array($workdir)) {
            return $workdir;
        }

        $name = self::session((string)$args['target']);

        if (is_array($name)) {
            return $name;
        }

        $workdir = self::session_workdir($args, $name);

        if (is_array($workdir)) {
            return $workdir;
        }

        // A handoff or plan builds its own template prompt; only the caller's own text is stamped, and the stamp
        // leads the whole built prompt so no unstamped wrapper text precedes it.
        $text = isset($args['prompt']);
        return FlowService::rotate(self::compact([
            'session' => $name,
            'handoff_id' => isset($args['handoff_id']) ? (string)$args['handoff_id'] : null,
            'plan_id' => isset($args['plan_id']) ? (string)$args['plan_id'] : null,
            'prompt' => $text ? McpStamp::quote((string)$args['prompt']) : null,
            'stamp_prefix' => $text ? McpStamp::prefix(McpStamp::label($client)) : null,
            'agent' => $args['agent'] ?? null,
            'model' => $args['model'] ?? null,
            'effort' => $args['effort'] ?? null,
            'profile' => $args['profile'] ?? null,
            'workdir' => $workdir,
            'set_name' => $args['title'] ?? null,
        ]), FlowService::live());
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private static function offer(array $args, string $client): array
    {
        $bad = self::problem($args, ['target' => ['id', true], 'handoff_id' => ['number', false], 'plan_id' => ['number', false], 'prompt' => ['text', false], 'clear' => ['true', false]])
            ?? self::exactly_one($args, ['handoff_id', 'plan_id', 'prompt', 'clear']);

        if ($bad !== null) {
            return self::refuse($bad);
        }

        $name = self::session((string)$args['target']);

        if (is_array($name)) {
            return $name;
        }

        if (isset($args['clear'])) {
            return FlowService::offer_dismiss(['self' => $name], FlowService::live());
        }

        return FlowService::offer(self::compact([
            'self' => $name,
            'handoff_id' => isset($args['handoff_id']) ? (string)$args['handoff_id'] : null,
            'plan_id' => isset($args['plan_id']) ? (string)$args['plan_id'] : null,
            'prompt' => isset($args['prompt']) ? McpStamp::stamp($client, (string)$args['prompt']) : null,
        ]), FlowService::live());
    }

    /**
     * The launch roots gate shared by every tool that starts a process: refused when no root is configured, and a
     * given workdir must lie inside one. Null means no workdir, so the session keeps its own cwd.
     *
     * @param array<string, mixed> $args
     * @return string|array{ok: false, message: string}|null the workdir's realpath, the refusal, or null
     */
    private static function checked_workdir(array $args, bool $required): string|array|null
    {
        if (McpLaunchRoots::roots() === []) {
            return self::refuse(McpLaunchRoots::NOT_CONFIGURED);
        }

        if (!isset($args['workdir'])) {
            return $required ? self::refuse('workdir is required with handoff_id or plan_id') : null;
        }

        $dir = McpLaunchRoots::check((string)$args['workdir']);

        return $dir['ok'] ? $dir['path'] : self::refuse($dir['message']);
    }

    /**
     * The checked realpath of the given workdir, else of the tracked session's own; a missing or empty sidecar
     * workdir fails closed, so a resume or rotate never runs outside the launch roots.
     *
     * @param array<string, mixed> $args
     * @return string|array{ok: false, message: string}
     */
    private static function session_workdir(array $args, string $name): string|array
    {
        $dir = McpLaunchRoots::check((string)($args['workdir'] ?? SidecarStore::read_sidecar($name)['workdir'] ?? ''));

        return $dir['ok'] ? $dir['path'] : self::refuse($dir['message']);
    }

    /** @return string|array{ok: false, message: string} the tracked session's name, or the refusal */
    private static function session(string $target): string|array
    {
        return SessionControl::resolve($target) ?? self::refuse("No tracked session found for '{$target}'");
    }

    private static function agent_of(string $name): string
    {
        $agent = SidecarStore::read_sidecar($name)['agent'] ?? null;

        return is_string($agent) && $agent !== '' ? $agent : 'claude';
    }

    /**
     * The first problem in the args, or null. Each rule is [kind, required]; a key not in $rules is not looked at,
     * because the request is built from whitelisted keys only.
     *
     * @param array<string, mixed> $args
     * @param array<string, array{0: string, 1: bool}> $rules
     */
    private static function problem(array $args, array $rules): ?string
    {
        foreach ($rules as $key => [$kind, $required]) {
            if (!array_key_exists($key, $args) || $args[$key] === null) {
                if ($required) {
                    return "{$key} is required";
                }

                continue;
            }

            if (!self::valid($kind, $args[$key])) {
                return "{$key} is invalid";
            }
        }

        return null;
    }

    private static function valid(string $kind, mixed $value): bool
    {
        return match ($kind) {
            'agent' => is_string($value) && in_array($value, self::AGENTS, true),
            'mode' => is_string($value) && in_array($value, self::MODES, true),
            'id' => is_string($value) && preg_match(self::ID, $value) === 1,
            'profile' => is_string($value) && preg_match(self::PROFILE, $value) === 1,
            'model' => is_string($value) && preg_match(self::MODEL, $value) === 1,
            'effort' => is_string($value) && preg_match(self::EFFORT, $value) === 1,
            'reset_agent' => is_string($value) && preg_match(self::RESET_AGENT, $value) === 1,
            'text' => self::free_text($value, self::TEXT_LIMIT),
            'title' => self::free_text($value, self::TITLE_LIMIT),
            'string' => is_string($value) && $value !== '',
            'int' => is_int($value),
            'number' => is_int($value) && $value >= 1,
            'task' => is_int($value) && $value >= 1 && $value <= self::TASK_MAX,
            'true' => $value === true,
            default => false,
        };
    }

    /** Not blank, within the limit and free of control characters (a C0 other than newline and tab, DEL, a C1, invalid UTF-8). */
    private static function free_text(mixed $value, int $limit): bool
    {
        return is_string($value) && trim($value) !== '' && mb_strlen($value) <= $limit && preg_match('/[\x00-\x08\x0B-\x1F\x7F\x{80}-\x{9F}]/u', $value) === 0;
    }

    /**
     * @param array<string, mixed> $args
     * @param list<string> $keys
     */
    private static function exactly_one(array $args, array $keys): ?string
    {
        $given = array_filter($keys, static fn (string $key): bool => array_key_exists($key, $args) && $args[$key] !== null);

        return count($given) === 1 ? null : 'give exactly one of ' . implode(', ', $keys);
    }

    /**
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    private static function compact(array $request): array
    {
        return array_filter($request, static fn (mixed $value): bool => $value !== null);
    }

    /** @return array{ok: false, message: string} */
    private static function refuse(string $message): array
    {
        return ['ok' => false, 'message' => $message];
    }
}
