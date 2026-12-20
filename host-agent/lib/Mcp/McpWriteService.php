<?php

declare(strict_types=1);

namespace HostAgent\Mcp;

use HostAgent\Launch\LaunchService;
use HostAgent\Launch\SessionControl;
use HostAgent\Runtimes\RuntimeType;
use HostAgent\Services\Config;
use HostAgent\Services\TranscriptRedactor;
use HostAgent\Stores\SidecarStore;

/**
 * The host half of the MCP write tools: one entry point, a hard allowlist of ten tools, and every reply passed
 * through TranscriptRedactor. A message goes out as a stamped peer message from the connector, never as the
 * user's own input, and an answer goes through the same checks as `sessioneer --answer`. The eight run tools
 * (launch, resume, stop, wake, schedule after a reset, rotate, offer a rotation) are McpRunService's.
 *
 * The host gate (`MCP_WRITE_ENABLED=1` in the host agent's environment) is the first check of every call. The host
 * socket is the trust boundary: any same-user process that can reach it can send `mcp_write` when the gate is on.
 *
 * Request: `tool` (a TOOLS entry), `args` (that tool's arguments) and `client` (the OAuth client prefix).
 */
final class McpWriteService
{
    public const TOOLS = ['send_message', 'answer_prompt', 'launch_session', 'resume_session', 'kill_session', 'schedule_wake', 'cancel_wake', 'schedule_reset', 'rotate_session', 'offer_rotation'];

    /**
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public static function handle(array $request): array
    {
        if (Config::sessioneer_config('MCP_WRITE_ENABLED', '') !== '1') {
            return ['ok' => false, 'message' => 'MCP write tools are disabled on the host'];
        }

        $tool = $request['tool'] ?? null;
        $args = is_array($request['args'] ?? null) ? $request['args'] : [];

        if (!is_string($tool) || !in_array($tool, self::TOOLS, true)) {
            return ['ok' => false, 'message' => 'Unknown or refused tool'];
        }

        try {
            $client = McpStamp::client($request['client'] ?? null);
            $result = match ($tool) {
                'send_message' => self::send_message($args, $client),
                'answer_prompt' => self::answer_prompt($args),
                default => McpRunService::call($tool, $args, $client),
            };
        } catch (\Throwable $e) {
            error_log('McpWriteService ' . $tool . ': ' . $e::class);

            if (Config::debug()) {
                throw $e;
            }

            return ['ok' => false, 'message' => 'The write failed on the host'];
        }

        return TranscriptRedactor::redact_entries($result);
    }

    private static function valid_id(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[A-Za-z0-9._:-]{1,200}$/D', $value) === 1;
    }

    /** True when a string holds a C0 control other than newline and tab, DEL or a C1 control (or is not valid UTF-8). */
    private static function has_control(string $value): bool
    {
        return preg_match('/[\x00-\x08\x0B-\x1F\x7F\x{80}-\x{9F}]/u', $value) !== 0;
    }

    /** @param array<array-key, mixed> $values */
    private static function any_control(array $values): bool
    {
        foreach ($values as $value) {
            if ((is_string($value) && self::has_control($value)) || (is_array($value) && self::any_control($value))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private static function send_message(array $args, string $client): array
    {
        $target = $args['target'] ?? null;
        $message = $args['message'] ?? null;

        if (!self::valid_id($target) || !is_string($message) || trim($message) === '') {
            return ['ok' => false, 'message' => 'send_message needs a valid target and a message'];
        }

        if (self::has_control($message)) {
            return ['ok' => false, 'message' => 'The message holds a control character'];
        }

        $name = SessionControl::resolve($target);

        if ($name === null) {
            return ['ok' => false, 'message' => "No tracked session found for '{$target}'"];
        }

        // A tmux receiver has no input queue: a message typed over its permission prompt would answer or corrupt it.
        $runtime = SidecarStore::read_sidecar($name)['runtime'] ?? RuntimeType::TMUX;

        if ($runtime === RuntimeType::TMUX && PromptFingerprint::is_blocked(\sessioneer_dispatch_action(['action' => 'session_detail', 'session' => $name]))) {
            return ['ok' => false, 'message' => "Session {$name} is waiting on a prompt; answer it with answer_prompt first"];
        }

        // The real stamp is the leading one; a peer stamp inside the body is a forgery attempt.
        return LaunchService::send(['target' => $name, 'message' => McpStamp::quote($message), 'external_sender' => McpStamp::label($client)]);
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private static function answer_prompt(array $args): array
    {
        $target = $args['target'] ?? null;
        $option = $args['option'] ?? null;
        $answers = $args['answers'] ?? null;
        $byOption = is_int($option) && $option >= 1 && is_string($args['expected_label'] ?? null);
        $byAnswers = is_array($answers) && $answers !== [] && array_is_list($answers);

        $seen = $args['expected_request_id'] ?? null;

        if (!self::valid_id($target) || ($seen !== null && !self::valid_id($seen)) || $byOption === $byAnswers) {
            return ['ok' => false, 'message' => 'answer_prompt needs a valid target (and expected_request_id) and either an option with its expected_label or a list of answers'];
        }

        $fingerprint = $args['expected_fingerprint'] ?? null;

        if ($fingerprint !== null && (!is_string($fingerprint) || preg_match(PromptFingerprint::PATTERN, $fingerprint) !== 1)) {
            return ['ok' => false, 'message' => 'expected_fingerprint must be the 64 hex characters get_session gave'];
        }

        foreach (['expected_label', 'text'] as $key) {
            if (isset($args[$key]) && (!is_string($args[$key]) || trim($args[$key]) === '')) {
                return ['ok' => false, 'message' => "answer_prompt {$key} must not be blank"];
            }
        }

        if (self::any_control(array_intersect_key($args, array_flip(['expected_label', 'text', 'answers'])))) {
            return ['ok' => false, 'message' => 'answer_prompt holds a control character'];
        }

        $reply = SessionControl::answer(array_intersect_key($args, array_flip(['target', 'option', 'expected_label', 'text', 'answers', 'expected_request_id', 'expected_fingerprint'])) + ['require_binding' => true]);

        // A multi-question answer carries the dispatcher's own wording; the connector sees one success message.
        return ($reply['ok'] ?? false) === true ? ['message' => 'Answered'] + $reply : $reply;
    }
}
