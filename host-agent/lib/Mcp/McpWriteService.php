<?php

declare(strict_types=1);

namespace HostAgent\Mcp;

use HostAgent\Launch\LaunchService;
use HostAgent\Launch\SessionControl;
use HostAgent\Services\Config;
use HostAgent\Services\TranscriptRedactor;

/**
 * The host half of the MCP write tools: one entry point, a hard allowlist of two tools, and every reply passed
 * through TranscriptRedactor. A message goes out as a stamped peer message from the connector, never as the
 * user's own input, and an answer goes through the same checks as `sessioneer --answer`.
 *
 * Request: `tool` (a TOOLS entry), `args` (that tool's arguments) and `client` (the OAuth client prefix).
 */
final class McpWriteService
{
    public const TOOLS = ['send_message', 'answer_prompt'];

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
            $result = $tool === 'send_message' ? self::send_message($args, self::client($request['client'] ?? null)) : self::answer_prompt($args);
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

    private static function client(mixed $client): string
    {
        $clean = is_string($client) ? substr((string)preg_replace('/[^A-Za-z0-9_-]/', '', $client), 0, 8) : '';

        return $clean === '' ? 'unknown' : $clean;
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

        $name = SessionControl::resolve($target);

        if ($name === null) {
            return ['ok' => false, 'message' => "No tracked session found for '{$target}'"];
        }

        return LaunchService::send(['target' => $name, 'message' => $message, 'external_sender' => 'MCP connector ' . $client]);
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

        $reply = SessionControl::answer(array_intersect_key($args, array_flip(['target', 'option', 'expected_label', 'text', 'answers', 'expected_request_id'])));

        // A multi-question answer carries the dispatcher's own wording; the connector sees one success message.
        return ($reply['ok'] ?? false) === true ? ['message' => 'Answered'] + $reply : $reply;
    }
}
