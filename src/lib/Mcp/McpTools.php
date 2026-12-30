<?php

declare(strict_types=1);

namespace App\Mcp;

/** The fixed read-only tool allowlist the MCP gateway exposes, and its JSON-Schema-backed validator. */
final class McpTools
{
    /** @var list<string> */
    public const NAMES = ['list_sessions', 'get_session', 'digest', 'quota_resets', ...McpReadTools::NAMES];

    /** @var list<string> */
    public const WRITE_NAMES = ['send_message', 'answer_prompt', ...McpRunTools::NAMES];

    private const TARGET = McpArgs::ID;

    /** @return list<array<string, mixed>> */
    public static function definitions(bool $write = false): array
    {
        $read = array_merge(self::read_definitions(), McpReadTools::definitions());
        return $write ? array_merge($read, self::write_definitions(), McpRunTools::definitions()) : $read;
    }

    /** @return list<array<string, mixed>> */
    private static function write_definitions(): array
    {
        $answer = [
            'oneOf' => [
                ['type' => 'integer', 'minimum' => 1],
                ['type' => 'string', 'minLength' => 1, 'maxLength' => 200],
                ['type' => 'object', 'properties' => ['text' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 2000]], 'required' => ['text'], 'additionalProperties' => false],
                ['type' => 'array', 'minItems' => 1, 'maxItems' => 20, 'items' => ['oneOf' => [['type' => 'integer', 'minimum' => 1], ['type' => 'string', 'minLength' => 1, 'maxLength' => 200]]]],
            ],
        ];
        return [
            McpArgs::definition(
                'send_message',
                'Send message',
                'Send a message to a tracked session. It arrives as a peer message from the MCP connector, never as the user\'s own input, so the session will not treat it as approval.',
                ['target' => self::TARGET, 'message' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 4000]],
                ['target', 'message'],
                true
            ),
            McpArgs::definition(
                'answer_prompt',
                'Answer prompt',
                'Answer a session\'s blocked prompt (a permission request or a question). Read the prompt with get_session first; give the option number with its exact label, or the answers to a multi-question prompt.',
                [
                    'target' => self::TARGET,
                    'option' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 20],
                    'expected_label' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 200],
                    'text' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 2000],
                    'answers' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 10, 'items' => $answer],
                    'expected_request_id' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 200, 'pattern' => '^[A-Za-z0-9._:-]+$'],
                    'expected_fingerprint' => ['type' => 'string', 'pattern' => '^[0-9a-f]{64}$'],
                ],
                ['target'],
                true
            ),
        ];
    }

    /** @return list<array<string, mixed>> */
    private static function read_definitions(): array
    {
        return [
            McpArgs::definition(
                'list_sessions',
                'List sessions',
                'List tracked agent sessions, optionally filtered by status and recent activity.',
                [
                    'filter' => ['type' => 'string', 'enum' => ['working', 'blocked_permission', 'blocked_question', 'quota', 'errored', 'finished', 'unknown']],
                    'since' => ['type' => 'integer', 'minimum' => 0],
                ]
            ),
            McpArgs::definition(
                'get_session',
                'Get session',
                'Return one tracked session and its recent transcript, optionally with extra history.',
                [
                    'target' => self::TARGET,
                    'history' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 50],
                ],
                ['target']
            ),
            McpArgs::definition(
                'digest',
                'Digest',
                'A digest of recent session activity since an optional timestamp.',
                ['since' => ['type' => 'integer', 'minimum' => 0]]
            ),
            McpArgs::definition(
                'quota_resets',
                'Quota resets',
                'When each account quota next resets.',
                []
            ),
        ];
    }

    public static function validate(string $name, mixed $args): ?string
    {
        if (!in_array($name, self::NAMES, true) && !in_array($name, self::WRITE_NAMES, true)) return 'unknown tool';
        $args = $args === null ? [] : $args;
        if (!is_array($args) || ($args !== [] && array_is_list($args))) return 'arguments must be an object';
        if ($name === 'list_sessions') return self::validate_list_sessions($args);
        if ($name === 'get_session') return self::validate_get_session($args);
        if ($name === 'digest') return self::validate_digest($args);
        if ($name === 'send_message') return self::validate_send_message($args);
        if ($name === 'answer_prompt') return self::validate_answer_prompt($args);
        if ($name === 'quota_resets') return self::validate_quota_resets($args);
        return in_array($name, McpRunTools::NAMES, true) ? McpRunTools::validate($name, $args) : McpReadTools::validate($name, $args);
    }

    /** @param array<string, mixed> $args */
    private static function validate_list_sessions(array $args): ?string
    {
        $unknown = McpArgs::unknown_property($args, ['filter', 'since']);
        if ($unknown !== null) return $unknown;
        if (array_key_exists('filter', $args)) {
            $filter = $args['filter'];
            if (!is_string($filter) || !in_array($filter, ['working', 'blocked_permission', 'blocked_question', 'quota', 'errored', 'finished', 'unknown'], true)) {
                return 'filter is invalid';
            }
        }
        return McpArgs::check_integer($args, 'since', 0, null);
    }

    /** @param array<string, mixed> $args */
    private static function validate_get_session(array $args): ?string
    {
        $error = McpArgs::unknown_property($args, ['target', 'history']) ?? McpArgs::check_id($args, 'target');
        if ($error !== null) return $error;
        return McpArgs::check_integer($args, 'history', 0, 50);
    }

    /** @param array<string, mixed> $args */
    private static function validate_send_message(array $args): ?string
    {
        return McpArgs::unknown_property($args, ['target', 'message'])
            ?? McpArgs::check_id($args, 'target')
            ?? McpArgs::check_string($args, 'message', 4000, true)
            ?? McpArgs::check_text($args, 'message');
    }

    /** @param array<string, mixed> $args */
    private static function validate_answer_prompt(array $args): ?string
    {
        $error = McpArgs::unknown_property($args, ['target', 'option', 'expected_label', 'text', 'answers', 'expected_request_id', 'expected_fingerprint'])
            ?? McpArgs::check_id($args, 'target')
            ?? McpArgs::check_string($args, 'expected_label', 200)
            ?? McpArgs::check_string($args, 'text', 2000)
            ?? McpArgs::check_string($args, 'expected_request_id', 200)
            ?? McpArgs::check_string($args, 'expected_fingerprint', 64)
            ?? McpArgs::check_text($args, 'expected_label')
            ?? McpArgs::check_text($args, 'text')
            ?? McpArgs::check_integer($args, 'option', 1, 20);
        if ($error !== null) return $error;
        if (array_key_exists('expected_request_id', $args) && preg_match('/^[A-Za-z0-9._:-]+$/D', $args['expected_request_id']) !== 1) return 'expected_request_id is invalid';
        if (array_key_exists('expected_fingerprint', $args) && preg_match('/^[0-9a-f]{64}$/D', $args['expected_fingerprint']) !== 1) return 'expected_fingerprint is invalid';
        if (array_key_exists('option', $args) === array_key_exists('answers', $args)) return 'give exactly one of option or answers';
        if (array_key_exists('answers', $args)) {
            if (array_key_exists('expected_label', $args) || array_key_exists('text', $args)) return 'expected_label and text go with option, not answers';
            return self::check_answers($args['answers']);
        }
        return array_key_exists('expected_label', $args) ? null : 'expected_label is required with option';
    }

    private static function check_answers(mixed $answers): ?string
    {
        if (!is_array($answers) || !array_is_list($answers) || $answers === [] || count($answers) > 10) return 'answers must be a list of 1 to 10 items';
        foreach ($answers as $answer) {
            if (is_array($answer) && $answer !== [] && !array_is_list($answer)) {
                if (array_keys($answer) !== ['text'] || !is_string($answer['text']) || mb_strlen($answer['text']) < 1 || mb_strlen($answer['text']) > 2000) return 'an answer object must be {"text": 1 to 2000 characters}';
                if (McpArgs::has_control($answer['text'])) return 'an answer holds a control character';
            } elseif (is_array($answer)) {
                if ($answer === [] || count($answer) > 20 || !array_is_list($answer)) return 'a multi-select answer must be a list of 1 to 20 items';
                foreach ($answer as $choice) {
                    if (!self::is_choice($choice)) return 'a multi-select answer holds option numbers or labels only';
                    if (is_string($choice) && McpArgs::has_control($choice)) return 'an answer holds a control character';
                }
            } elseif (!self::is_choice($answer)) {
                return 'an answer must be an option number, a label, {"text": ...} or a list of choices';
            } elseif (is_string($answer) && McpArgs::has_control($answer)) {
                return 'an answer holds a control character';
            }
        }
        return null;
    }

    private static function is_choice(mixed $value): bool
    {
        return (is_int($value) && $value >= 1) || (is_string($value) && mb_strlen($value) >= 1 && mb_strlen($value) <= 200);
    }

    /** @param array<string, mixed> $args */
    private static function validate_digest(array $args): ?string
    {
        $unknown = McpArgs::unknown_property($args, ['since']);
        if ($unknown !== null) return $unknown;
        return McpArgs::check_integer($args, 'since', 0, null);
    }

    /** @param array<string, mixed> $args */
    private static function validate_quota_resets(array $args): ?string
    {
        return McpArgs::unknown_property($args, []);
    }
}
