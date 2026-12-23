<?php

declare(strict_types=1);

namespace App\Mcp;

/** Definitions, argument checks and audit fields of the write tools that start, resume, wake, rotate and stop sessions. */
final class McpRunTools
{
    /** @var list<string> */
    public const NAMES = ['launch_session', 'resume_session', 'kill_session', 'schedule_wake', 'cancel_wake', 'schedule_reset', 'rotate_session', 'offer_rotation'];

    private const AGENTS = ['claude', 'codex', 'ollama', 'opencode'];
    private const MODES = ['default', 'plan', 'acceptEdits', 'auto', 'dontAsk'];
    private const PROFILE = '^[A-Za-z0-9._-]{1,64}$';
    private const MODEL = '^[A-Za-z0-9._:/\[\]-]{1,100}$';
    private const EFFORT = '^[a-z]{1,20}$';
    private const RESET_AGENT = '^[a-z]{1,40}$';
    private const TEXT_LIMIT = 4000;
    private const TASK_MAX = 9999999999;

    /** Keys the audit row's params may hold: never free text. */
    private const PARAM_KEYS = ['agent', 'model', 'effort', 'mode', 'profile', 'workdir', 'task_id', 'at', 'job', 'handoff_id', 'plan_id', 'wake_target', 'conversation_id', 'expected_reset_at', 'clear'];

    /** @return list<array<string, mixed>> */
    public static function definitions(): array
    {
        $agent = ['type' => 'string', 'enum' => self::AGENTS];
        $text = ['type' => 'string', 'minLength' => 1, 'maxLength' => self::TEXT_LIMIT];
        $workdir = ['type' => 'string', 'minLength' => 1, 'maxLength' => 4096, 'pattern' => '^/'];
        $profile = ['type' => 'string', 'pattern' => self::PROFILE];
        $model = ['type' => 'string', 'pattern' => self::MODEL];
        $effort = ['type' => 'string', 'pattern' => self::EFFORT];
        $title = ['type' => 'string', 'minLength' => 1, 'maxLength' => 200];
        $number = ['type' => 'integer', 'minimum' => 1];

        return [
            McpArgs::definition(
                'launch_session',
                'Launch a session',
                'Start a session of an agent in a directory under the host\'s launch roots. The prompt arrives as a peer message from the MCP connector, never as the user\'s own input.',
                ['agent' => $agent, 'workdir' => $workdir, 'prompt' => $text, 'model' => $model, 'effort' => $effort, 'mode' => ['type' => 'string', 'enum' => self::MODES], 'profile' => $profile, 'title' => $title, 'task_id' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::TASK_MAX], 'no_task_reason' => $title + ['description' => 'Why this session has no Dibs task or plan; give it when task_id is absent. Cannot be combined with task_id.']],
                ['agent', 'workdir', 'prompt'],
                true,
                false
            ),
            McpArgs::definition(
                'resume_session',
                'Resume a session',
                'Resume a conversation, optionally sending it a prompt (a peer message from the MCP connector). A session waiting on a prompt is refused: answer it first.',
                ['agent' => $agent, 'conversation_id' => McpArgs::ID, 'prompt' => $text, 'model' => $model, 'effort' => $effort, 'profile' => $profile, 'workdir' => $workdir],
                ['agent', 'conversation_id'],
                true,
                false
            ),
            McpArgs::definition(
                'kill_session',
                'Stop a session',
                'Stop an idle session; its conversation can be resumed. A working or blocked session is refused.',
                ['target' => McpArgs::ID],
                ['target'],
                true,
                true
            ),
            McpArgs::definition(
                'schedule_wake',
                'Schedule a wake-up',
                'Send a session a message at a unix time (a peer message from the MCP connector).',
                ['target' => McpArgs::ID, 'at' => ['type' => 'integer'], 'message' => $text],
                ['target', 'at', 'message'],
                true,
                false
            ),
            McpArgs::definition(
                'cancel_wake',
                'Cancel a wake-up',
                'Cancel a scheduled wake-up by its job number (list_wakes).',
                ['job' => $number],
                ['job'],
                true,
                true
            ),
            McpArgs::definition(
                'schedule_reset',
                'Act after a quota reset',
                'Queue one job a minute after an account\'s quota resets: wake a session (wake_target) or start a fresh one from a Dibs handoff or plan. Pass the reset time quota_resets showed as expected_reset_at.',
                ['agent' => ['type' => 'string', 'pattern' => self::RESET_AGENT], 'expected_reset_at' => ['type' => 'integer'], 'profile' => $profile, 'wake_target' => McpArgs::ID, 'handoff_id' => $number, 'plan_id' => $number, 'workdir' => $workdir],
                ['agent', 'expected_reset_at'],
                true,
                false
            ),
            McpArgs::definition(
                'rotate_session',
                'Rotate a session',
                'Start a fresh receiver for a session from a Dibs handoff, a plan or a prompt (a peer message from the MCP connector), then archive the source when it is idle and holds no claims.',
                ['target' => McpArgs::ID, 'handoff_id' => $number, 'plan_id' => $number, 'prompt' => $text, 'agent' => $agent, 'model' => $model, 'effort' => $effort, 'profile' => $profile, 'workdir' => $workdir, 'title' => $title],
                ['target'],
                true,
                true
            ),
            McpArgs::definition(
                'offer_rotation',
                'Offer a rotation',
                'Post or clear an offer to rotate a session, for its owner to accept in the dashboard.',
                ['target' => McpArgs::ID, 'handoff_id' => $number, 'plan_id' => $number, 'prompt' => $text, 'clear' => ['type' => 'boolean', 'const' => true]],
                ['target'],
                true,
                false
            ),
        ];
    }

    /**
     * 
     *
     * @param array<string, mixed> $args
     */
    public static function validate(string $tool, array $args): ?string
    {
        return match ($tool) {
            'launch_session' => McpArgs::unknown_property($args, ['agent', 'workdir', 'prompt', 'model', 'effort', 'mode', 'profile', 'title', 'task_id', 'no_task_reason'])
                ?? McpArgs::check_enum($args, 'agent', self::AGENTS, true)
                ?? self::check_workdir($args, true)
                ?? McpArgs::check_free_text($args, 'prompt', self::TEXT_LIMIT, true)
                ?? McpArgs::check_enum($args, 'mode', self::MODES)
                ?? McpArgs::check_free_text($args, 'title', 200)
                ?? self::check_launch_options($args)
                ?? McpArgs::check_integer($args, 'task_id', 1, self::TASK_MAX)
                ?? McpArgs::check_free_text($args, 'no_task_reason', 200),
            'resume_session' => McpArgs::unknown_property($args, ['agent', 'conversation_id', 'prompt', 'model', 'effort', 'profile', 'workdir'])
                ?? McpArgs::check_enum($args, 'agent', self::AGENTS, true)
                ?? McpArgs::check_id($args, 'conversation_id')
                ?? McpArgs::check_free_text($args, 'prompt', self::TEXT_LIMIT)
                ?? self::check_workdir($args, false)
                ?? self::check_launch_options($args),
            'kill_session' => McpArgs::unknown_property($args, ['target']) ?? McpArgs::check_id($args, 'target'),
            'schedule_wake' => McpArgs::unknown_property($args, ['target', 'at', 'message'])
                ?? McpArgs::check_id($args, 'target')
                ?? McpArgs::check_integer($args, 'at', 0, null, true)
                ?? McpArgs::check_free_text($args, 'message', self::TEXT_LIMIT, true),
            'cancel_wake' => McpArgs::unknown_property($args, ['job']) ?? McpArgs::check_integer($args, 'job', 1, null, true),
            'schedule_reset' => self::validate_schedule_reset($args),
            'rotate_session' => self::validate_rotate($args),
            'offer_rotation' => self::validate_offer($args),
            default => 'unknown tool',
        };
    }

    /**
     * 
     *
     * @param array<string, mixed> $args
     */
    private static function check_launch_options(array $args): ?string
    {
        return McpArgs::check_pattern($args, 'profile', '~' . self::PROFILE . '~D', 64)
            ?? McpArgs::check_pattern($args, 'model', '~' . self::MODEL . '~D', 100)
            ?? McpArgs::check_pattern($args, 'effort', '~' . self::EFFORT . '~D', 20);
    }

    /**
     * An absolute path; whether it lies under the host's launch roots is the host's decision.
     *
     * @param array<string, mixed> $args
     */
    private static function check_workdir(array $args, bool $required): ?string
    {
        if (!array_key_exists('workdir', $args)) return $required ? 'workdir is required' : null;
        $workdir = $args['workdir'];
        if (!is_string($workdir)) return 'workdir must be a string';
        if (strlen($workdir) < 1 || strlen($workdir) > 4096) return 'workdir length is invalid';
        if ($workdir[0] !== '/') return 'workdir must be an absolute path';
        return McpArgs::has_control($workdir) ? 'workdir holds a control character' : null;
    }

    /**
     * 
     *
     * @param array<string, mixed> $args
     */
    private static function validate_schedule_reset(array $args): ?string
    {
        $error = McpArgs::unknown_property($args, ['agent', 'expected_reset_at', 'profile', 'wake_target', 'handoff_id', 'plan_id', 'workdir'])
            ?? McpArgs::check_pattern($args, 'agent', '~' . self::RESET_AGENT . '~D', 40, true)
            ?? McpArgs::check_integer($args, 'expected_reset_at', 0, null, true)
            ?? McpArgs::check_pattern($args, 'profile', '~' . self::PROFILE . '~D', 64)
            ?? McpArgs::check_id($args, 'wake_target', false)
            ?? McpArgs::check_integer($args, 'handoff_id', 1, null)
            ?? McpArgs::check_integer($args, 'plan_id', 1, null)
            ?? McpArgs::exactly_one($args, ['wake_target', 'handoff_id', 'plan_id'])
            ?? self::check_workdir($args, false);
        if ($error !== null) return $error;
        return array_key_exists('workdir', $args) && array_key_exists('wake_target', $args) ? 'workdir applies only with handoff_id or plan_id' : null;
    }

    /**
     * 
     *
     * @param array<string, mixed> $args
     */
    private static function validate_rotate(array $args): ?string
    {
        return McpArgs::unknown_property($args, ['target', 'handoff_id', 'plan_id', 'prompt', 'agent', 'model', 'effort', 'profile', 'workdir', 'title'])
            ?? McpArgs::check_id($args, 'target')
            ?? McpArgs::check_integer($args, 'handoff_id', 1, null)
            ?? McpArgs::check_integer($args, 'plan_id', 1, null)
            ?? McpArgs::check_free_text($args, 'prompt', self::TEXT_LIMIT)
            ?? McpArgs::exactly_one($args, ['handoff_id', 'plan_id', 'prompt'])
            ?? McpArgs::check_enum($args, 'agent', self::AGENTS)
            ?? self::check_launch_options($args)
            ?? self::check_workdir($args, false)
            ?? McpArgs::check_free_text($args, 'title', 200);
    }

    /**
     * 
     *
     * @param array<string, mixed> $args
     */
    private static function validate_offer(array $args): ?string
    {
        return McpArgs::unknown_property($args, ['target', 'handoff_id', 'plan_id', 'prompt', 'clear'])
            ?? McpArgs::check_id($args, 'target')
            ?? McpArgs::check_integer($args, 'handoff_id', 1, null)
            ?? McpArgs::check_integer($args, 'plan_id', 1, null)
            ?? McpArgs::check_free_text($args, 'prompt', self::TEXT_LIMIT)
            ?? McpArgs::check_true($args, 'clear')
            ?? McpArgs::exactly_one($args, ['handoff_id', 'plan_id', 'prompt', 'clear']);
    }

    /**
     * The audit row's non-free-text args: an explicit whitelist, so a new free-text field can never leak into it.
     *
     * @param array<string, mixed> $args
     */
    public static function audit_params(array $args): ?string
    {
        $params = array_intersect_key($args, array_flip(self::PARAM_KEYS));
        return $params === [] ? null : (string)json_encode($params, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * The audit target: the target, else the conversation, the launch workdir, `job:<n>` or the agent (with its profile).
     *
     * @param array<string, mixed> $args
     */
    public static function audit_target(string $tool, array $args): string
    {
        $keys = $tool === 'launch_session' ? ['target', 'conversation_id', 'workdir'] : ['target', 'conversation_id'];
        foreach ($keys as $key) {
            if (is_string($args[$key] ?? null)) return $args[$key];
        }
        if (is_int($args['job'] ?? null)) return 'job:' . $args['job'];
        $agent = is_string($args['agent'] ?? null) ? $args['agent'] : '';
        return is_string($args['profile'] ?? null) ? $agent . ':' . $args['profile'] : $agent;
    }
}
