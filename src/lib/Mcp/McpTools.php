<?php

declare(strict_types=1);

namespace App\Mcp;

/** The fixed read-only tool allowlist the MCP gateway exposes, and its JSON-Schema-backed validator. */
final class McpTools
{
    /** @var list<string> */
    public const NAMES = ['list_sessions', 'get_session', 'digest', 'quota_resets'];

    /** @var list<string> */
    public const WRITE_NAMES = ['send_message', 'answer_prompt'];

    private const TARGET = ['type' => 'string', 'minLength' => 1, 'maxLength' => 200, 'pattern' => '^[A-Za-z0-9._:-]+$'];

    /** @return list<array<string, mixed>> */
    public static function definitions(bool $write = false): array
    {
        $read = self::read_definitions();
        return $write ? array_merge($read, self::write_definitions()) : $read;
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
            self::definition(
                'send_message',
                'Send message',
                'Send a message to a tracked session. It arrives as a peer message from the MCP connector, never as the user\'s own input, so the session will not treat it as approval.',
                ['target' => self::TARGET, 'message' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 4000]],
                ['target', 'message'],
                true
            ),
            self::definition(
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
            self::definition(
                'list_sessions',
                'List sessions',
                'List tracked agent sessions, optionally filtered by status and recent activity.',
                [
                    'filter' => ['type' => 'string', 'enum' => ['working', 'blocked_permission', 'blocked_question', 'quota', 'errored', 'finished', 'unknown']],
                    'since' => ['type' => 'integer', 'minimum' => 0],
                ]
            ),
            self::definition(
                'get_session',
                'Get session',
                'Return one tracked session and its recent transcript, optionally with extra history.',
                [
                    'target' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 200, 'pattern' => '^[A-Za-z0-9._:-]+$'],
                    'history' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 50],
                ],
                ['target']
            ),
            self::definition(
                'digest',
                'Digest',
                'A digest of recent session activity since an optional timestamp.',
                ['since' => ['type' => 'integer', 'minimum' => 0]]
            ),
            self::definition(
                'quota_resets',
                'Quota resets',
                'When each account quota next resets.',
                []
            ),
        ];
    }

    /** @param array<string, mixed> $properties
     * @param list<string> $required
     * @return array<string, mixed>
     */
    private static function definition(string $name, string $title, string $description, array $properties, array $required = [], bool $write = false): array
    {
        $schema = [
            'type' => 'object',
            'properties' => $properties,
            'additionalProperties' => false,
        ];
        if ($required !== []) $schema['required'] = $required;
        return [
            'name' => $name,
            'title' => $title,
            'description' => $description,
            'inputSchema' => $schema,
            'annotations' => ['readOnlyHint' => !$write, 'destructiveHint' => $write, 'idempotentHint' => !$write, 'openWorldHint' => false],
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
        return self::validate_quota_resets($args);
    }

    /** @param array<string, mixed> $args */
    private static function validate_list_sessions(array $args): ?string
    {
        $unknown = self::unknown_property($args, ['filter', 'since']);
        if ($unknown !== null) return $unknown;
        if (array_key_exists('filter', $args)) {
            $filter = $args['filter'];
            if (!is_string($filter) || !in_array($filter, ['working', 'blocked_permission', 'blocked_question', 'quota', 'errored', 'finished', 'unknown'], true)) {
                return 'filter is invalid';
            }
        }
        return self::check_integer($args, 'since', 0, null);
    }

    /** @param array<string, mixed> $args */
    private static function validate_get_session(array $args): ?string
    {
        $unknown = self::unknown_property($args, ['target', 'history']);
        if ($unknown !== null) return $unknown;
        if (!array_key_exists('target', $args)) return 'target is required';
        $target = $args['target'];
        if (!is_string($target)) return 'target must be a string';
        if (strlen($target) < 1 || strlen($target) > 200) return 'target length is invalid';
        if (preg_match('/^[A-Za-z0-9._:-]+$/D', $target) !== 1) return 'target is invalid';
        return self::check_integer($args, 'history', 0, 50);
    }

    /** @param array<string, mixed> $args */
    private static function validate_send_message(array $args): ?string
    {
        return self::unknown_property($args, ['target', 'message'])
            ?? self::check_target($args)
            ?? self::check_string($args, 'message', 4000, true)
            ?? self::check_text($args, 'message');
    }

    /** @param array<string, mixed> $args */
    private static function validate_answer_prompt(array $args): ?string
    {
        $error = self::unknown_property($args, ['target', 'option', 'expected_label', 'text', 'answers', 'expected_request_id', 'expected_fingerprint'])
            ?? self::check_target($args)
            ?? self::check_string($args, 'expected_label', 200)
            ?? self::check_string($args, 'text', 2000)
            ?? self::check_string($args, 'expected_request_id', 200)
            ?? self::check_string($args, 'expected_fingerprint', 64)
            ?? self::check_text($args, 'expected_label')
            ?? self::check_text($args, 'text')
            ?? self::check_integer($args, 'option', 1, 20);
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
                if (self::has_control($answer['text'])) return 'an answer holds a control character';
            } elseif (is_array($answer)) {
                if ($answer === [] || count($answer) > 20 || !array_is_list($answer)) return 'a multi-select answer must be a list of 1 to 20 items';
                foreach ($answer as $choice) {
                    if (!self::is_choice($choice)) return 'a multi-select answer holds option numbers or labels only';
                    if (is_string($choice) && self::has_control($choice)) return 'an answer holds a control character';
                }
            } elseif (!self::is_choice($answer)) {
                return 'an answer must be an option number, a label, {"text": ...} or a list of choices';
            } elseif (is_string($answer) && self::has_control($answer)) {
                return 'an answer holds a control character';
            }
        }
        return null;
    }

    private static function is_choice(mixed $value): bool
    {
        return (is_int($value) && $value >= 1) || (is_string($value) && mb_strlen($value) >= 1 && mb_strlen($value) <= 200);
    }

    /** A C0 control other than newline and tab, DEL or a C1 control would act as terminal input in a tmux pane; invalid UTF-8 counts too. */
    private static function has_control(string $value): bool
    {
        return preg_match('/[\x00-\x08\x0B-\x1F\x7F\x{80}-\x{9F}]/u', $value) !== 0;
    }

    /** @param array<string, mixed> $args */
    private static function check_text(array $args, string $key): ?string
    {
        if (!array_key_exists($key, $args)) return null;
        $value = (string)$args[$key];
        if (trim($value) === '') return $key . ' must not be blank';
        return self::has_control($value) ? $key . ' holds a control character' : null;
    }

    /** @param array<string, mixed> $args */
    private static function check_target(array $args): ?string
    {
        if (!array_key_exists('target', $args)) return 'target is required';
        $target = $args['target'];
        if (!is_string($target)) return 'target must be a string';
        if (strlen($target) < 1 || strlen($target) > 200) return 'target length is invalid';
        return preg_match('/^[A-Za-z0-9._:-]+$/D', $target) === 1 ? null : 'target is invalid';
    }

    /** @param array<string, mixed> $args */
    private static function check_string(array $args, string $key, int $max, bool $required = false): ?string
    {
        if (!array_key_exists($key, $args)) return $required ? $key . ' is required' : null;
        $value = $args[$key];
        if (!is_string($value)) return $key . ' must be a string';
        $length = mb_strlen($value);
        return $length < 1 || $length > $max ? $key . ' length is invalid' : null;
    }

    /** @param array<string, mixed> $args */
    private static function validate_digest(array $args): ?string
    {
        $unknown = self::unknown_property($args, ['since']);
        if ($unknown !== null) return $unknown;
        return self::check_integer($args, 'since', 0, null);
    }

    /** @param array<string, mixed> $args */
    private static function validate_quota_resets(array $args): ?string
    {
        return self::unknown_property($args, []);
    }

    /** @param array<string, mixed> $args
     * @param list<string> $allowed
     */
    private static function unknown_property(array $args, array $allowed): ?string
    {
        foreach (array_keys($args) as $key) {
            if (!in_array($key, $allowed, true)) return 'unknown property ' . $key;
        }
        return null;
    }

    /** @param array<string, mixed> $args */
    private static function check_integer(array $args, string $key, int $min, ?int $max): ?string
    {
        if (!array_key_exists($key, $args)) return null;
        $value = $args[$key];
        if (!is_int($value)) return $key . ' must be an integer';
        if ($value < $min || ($max !== null && $value > $max)) return $key . ' is out of range';
        return null;
    }
}
