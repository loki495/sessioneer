<?php

declare(strict_types=1);

namespace HostAgent\Mcp;

use HostAgent\Launch\DroppedService;
use HostAgent\Launch\LaunchService;
use HostAgent\Launch\SessionControl;
use HostAgent\Services\AwayActionService;
use HostAgent\Services\EndStateService;
use HostAgent\Services\TranscriptRedactor;
use HostAgent\SessionFlow\FlowService;
use HostAgent\SessionFlow\ResetSchedule;
use HostAgent\Stores\SessionStateStore;
use HostAgent\Stores\SidecarStore;

/**
 * The host half of the read-only MCP server: one entry point, a hard allowlist of read tools, and every reply
 * passed through TranscriptRedactor. A tool not on TOOLS is refused before anything runs, so a write action
 * cannot be reached through this door whatever the web layer sends. No model is called.
 *
 * Request: `tool` (a TOOLS key) and `args` (that tool's arguments).
 */
final class McpReadService
{
    public const TOOLS = ['list_sessions', 'get_session', 'digest', 'quota_resets', 'list_ai_docs', 'get_ai_doc', 'get_cli_usage', 'get_usage', 'get_next', 'list_wakes', 'list_dropped', 'list_peers'];
    public const MAX_HISTORY = 50;
    public const MESSAGE_LIMIT = 600;
    private const PREVIEW_LIMIT = 160;

    /**
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public static function handle(array $request): array
    {
        $tool = $request['tool'] ?? null;
        $args = is_array($request['args'] ?? null) ? $request['args'] : [];

        if (!is_string($tool) || !in_array($tool, self::TOOLS, true)) {
            return ['ok' => false, 'message' => 'Unknown or refused tool'];
        }

        try {
            $result = match ($tool) {
                'list_sessions' => self::list_sessions($args),
                'get_session' => self::get_session($args),
                'digest' => self::digest($args),
                'quota_resets' => ResetSchedule::resets(),
                'list_ai_docs' => self::list_ai_docs(),
                'get_ai_doc' => self::get_ai_doc($args),
                'get_cli_usage' => McpCliReference::read(is_string($args['section'] ?? null) ? $args['section'] : null),
                'get_usage' => self::get_usage(),
                'get_next' => self::get_next($args),
                'list_wakes' => self::list_wakes($args),
                'list_dropped' => DroppedService::list([]),
                'list_peers' => self::list_peers($args),
            };
        } catch (\Throwable $e) {
            error_log('McpReadService ' . $tool . ': ' . $e::class . ': ' . $e->getMessage());

            return ['ok' => false, 'message' => 'The read failed on the host'];
        }

        return TranscriptRedactor::redact_entries($result);
    }

    /**
     * @param array<string, mixed> $args filter (an end state), since (unix time)
     * @return array<string, mixed>
     */
    private static function list_sessions(array $args): array
    {
        $listed = \sessioneer_dispatch_action(['action' => 'list']);

        if (($listed['ok'] ?? false) !== true) {
            return ['ok' => false, 'message' => 'The session list is unavailable'];
        }

        $filter = is_string($args['filter'] ?? null) ? $args['filter'] : null;
        $since = is_int($args['since'] ?? null) ? $args['since'] : null;
        $resets = self::resets();
        $sessions = [];

        foreach ($listed['sessions'] ?? [] as $row) {
            $end = self::end_state($row, $resets);

            if (($filter !== null && $end['state'] !== $filter) || ($since !== null && (int)($row['activity'] ?? 0) < $since)) {
                continue;
            }

            $sessions[] = [
                'name' => $row['name'] ?? null,
                'conversation_id' => $row['agent_session_id'] ?? null,
                'agent' => $row['agent'] ?? null,
                'runtime' => $row['runtime'] ?? null,
                'profile' => $row['profile'] ?? null,
                'title' => $row['title'] ?? null,
                'workdir' => $row['workdir'] ?? null,
                'activity' => $row['activity'] ?? null,
                'end_state' => $end,
                'last_message' => self::message_text($row['last_message'] ?? null),
            ];
        }

        $bare = [];

        if ($filter === null || $filter === 'unknown') {
            foreach (SessionControl::bare()['bare'] ?? [] as $row) {
                $bare[] = [
                    'pid' => $row['pid'] ?? null,
                    'conversation_id' => $row['resolved_agent_session_id'] ?? null,
                    'title' => $row['resolved_title'] ?? null,
                    'workdir' => $row['cwd'] ?? null,
                ];
            }
        }

        return ['ok' => true, 'sessions' => $sessions, 'bare' => $bare];
    }

    /**
     * @param array<string, mixed> $args target, history (at most MAX_HISTORY)
     * @return array<string, mixed>
     */
    private static function get_session(array $args): array
    {
        $target = is_string($args['target'] ?? null) ? $args['target'] : '';
        $history = is_int($args['history'] ?? null) ? max(0, min($args['history'], self::MAX_HISTORY)) : 0;
        $shown = SessionControl::show(['target' => $target, 'history' => $history]);

        if (($shown['ok'] ?? false) !== true) {
            return ['ok' => false, 'message' => (string)($shown['message'] ?? 'Session not found')];
        }

        if (McpSessionView::shape($shown) === null) {
            return ['ok' => false, 'message' => 'Session not found'];
        }

        $shown['end_state'] = self::end_state($shown + ['working' => ($shown['status'] ?? null) === 'working'], self::resets());
        $shown['last_message'] = self::message_text($shown['last_message'] ?? null);

        if (PromptFingerprint::is_blocked($shown)) {
            $shown['prompt_fingerprint'] = PromptFingerprint::of($shown);
        }

        unset($shown['prompt_tool_input']);

        $id = (string)($shown['agent_session_id'] ?? '');
        $workdir = (string)($shown['workdir'] ?? '');

        if ($id !== '' && $workdir !== '' && is_string($shown['agent'] ?? null)) {
            $shown['resume_command'] = 'sessioneer --agent ' . escapeshellarg($shown['agent']) . ' --resume ' . escapeshellarg($id) . ' --workdir ' . escapeshellarg($workdir);
        }

        return McpSessionView::shape($shown) ?? ['ok' => false, 'message' => 'Session not found'];
    }

    /**
     * @param array<string, mixed> $args since (unix time)
     * @return array<string, mixed>
     */
    private static function digest(array $args): array
    {
        return AwayActionService::digest(is_int($args['since'] ?? null) ? ['since' => $args['since']] : []);
    }

    /** @return array<string, mixed> */
    private static function list_ai_docs(): array
    {
        $files = McpAiDocs::files();

        return $files === null ? ['ok' => false, 'message' => McpAiDocs::NOT_CONFIGURED] : ['ok' => true, 'files' => $files];
    }

    /**
     * @param array<string, mixed> $args path
     * @return array<string, mixed>
     */
    private static function get_ai_doc(array $args): array
    {
        return McpAiDocs::read(is_string($args['path'] ?? null) ? $args['path'] : '');
    }

    /** @return array<string, mixed> */
    private static function get_usage(): array
    {
        $quota = \sessioneer_dispatch_action(['action' => 'quota']);

        return is_array($quota['agents'] ?? null) ? ['ok' => true] + $quota : ['ok' => false, 'message' => 'Usage is unavailable'];
    }

    /**
     * Only a session or all reaches the flow service: nothing is posted and no prompt is built.
     *
     * @param array<string, mixed> $args target or all
     * @return array<string, mixed>
     */
    private static function get_next(array $args): array
    {
        $hasTarget = array_key_exists('target', $args);

        if ($hasTarget === array_key_exists('all', $args) || (!$hasTarget && ($args['all'] ?? null) !== true)) {
            return ['ok' => false, 'message' => 'give exactly one of target or all (true)'];
        }

        if (!$hasTarget) {
            return FlowService::next(['all' => true], FlowService::live());
        }

        $target = self::valid_target($args);

        if ($target === null) {
            return ['ok' => false, 'message' => 'target is invalid'];
        }

        $name = SessionControl::resolve($target);

        return $name === null ? ['ok' => false, 'message' => "No tracked session found for '{$target}'"] : FlowService::next(['session' => $name], FlowService::live());
    }

    /**
     * @param array<string, mixed> $args target
     * @return array<string, mixed>
     */
    private static function list_wakes(array $args): array
    {
        $target = null;

        if (array_key_exists('target', $args)) {
            $target = self::valid_target($args);

            if ($target === null) {
                return ['ok' => false, 'message' => 'target is invalid'];
            }
        }

        $reply = SessionControl::wake_list(['include_prompt' => true] + ($target !== null ? ['target' => $target] : []));

        foreach ($reply['wakes'] ?? [] as $i => $wake) {
            if (is_string($wake['prompt'] ?? null)) {
                // Redacted before the cut so the cut cannot leave the start of a secret behind.
                $redacted = TranscriptRedactor::redact($wake['prompt']);
                $preview = trim((string)preg_replace('/\s+/u', ' ', $redacted));
                $reply['wakes'][$i]['prompt'] = mb_substr($redacted, 0, self::MESSAGE_LIMIT);
                $reply['wakes'][$i]['prompt_preview'] = mb_strlen($preview) > self::PREVIEW_LIMIT ? mb_substr($preview, 0, self::PREVIEW_LIMIT) . '…' : $preview;
            }
        }

        return $reply;
    }

    /**
     * @param array<string, mixed> $args target
     * @return array<string, mixed>
     */
    private static function list_peers(array $args): array
    {
        $target = self::valid_target($args);
        $name = $target === null ? null : SessionControl::resolve($target);

        if ($target === null) {
            return ['ok' => false, 'message' => 'target is invalid'];
        }

        if ($name === null) {
            return ['ok' => false, 'message' => "No tracked session found for '{$target}'"];
        }

        $agent = SidecarStore::read_sidecar($name)['agent'] ?? null;

        return LaunchService::peers(['from' => $name, 'agent' => is_string($agent) && $agent !== '' ? $agent : 'claude']);
    }

    /** @param array<string, mixed> $args */
    private static function valid_target(array $args): ?string
    {
        $target = $args['target'] ?? null;

        return is_string($target) && preg_match('/^[A-Za-z0-9._:-]{1,200}$/D', $target) === 1 ? $target : null;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, int|null> $resets reset time by "agent/profile"
     * @return array{state: string, reason: ?string, reset_at: ?int}
     */
    private static function end_state(array $row, array $resets): array
    {
        $conversation = (string)($row['agent_session_id'] ?? '');
        $record = $conversation === '' ? [] : SessionStateStore::read($conversation);
        $agent = is_string($row['agent'] ?? null) && $row['agent'] !== '' ? $row['agent'] : 'claude';
        $profile = is_string($row['profile'] ?? null) && $row['profile'] !== '' ? $row['profile'] : ($agent === 'claude' ? 'personal' : 'default');

        return EndStateService::classify($row, $record, $resets["{$agent}/{$profile}"] ?? null);
    }

    /** @return array<string, int|null> */
    private static function resets(): array
    {
        $out = [];

        foreach (ResetSchedule::resets()['agents'] as $agent => $entry) {
            foreach ($entry['profiles'] as $profile => $reading) {
                $out["{$agent}/{$profile}"] = is_int($reading['reset_at'] ?? null) ? $reading['reset_at'] : null;
            }
        }

        return $out;
    }

    private static function message_text(mixed $message): ?string
    {
        $text = is_array($message) ? ($message['text'] ?? null) : $message;

        return is_string($text) ? mb_strimwidth(TranscriptRedactor::redact($text), 0, self::MESSAGE_LIMIT, '…', 'UTF-8') : null;
    }
}
