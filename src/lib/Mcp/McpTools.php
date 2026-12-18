<?php

declare(strict_types=1);

namespace App\Mcp;

/** The fixed read-only tool allowlist the MCP gateway exposes, and its JSON-Schema-backed validator. */
final class McpTools
{
    /** @var list<string> */
    public const NAMES = ['list_sessions', 'get_session', 'digest', 'quota_resets'];

    /** @return list<array<string, mixed>> */
    public static function definitions(): array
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
    private static function definition(string $name, string $title, string $description, array $properties, array $required = []): array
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
            'annotations' => ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
        ];
    }

    public static function validate(string $name, mixed $args): ?string
    {
        if (!in_array($name, self::NAMES, true)) return 'unknown tool';
        $args = $args === null ? [] : $args;
        if (!is_array($args) || ($args !== [] && array_is_list($args))) return 'arguments must be an object';
        if ($name === 'list_sessions') return self::validate_list_sessions($args);
        if ($name === 'get_session') return self::validate_get_session($args);
        if ($name === 'digest') return self::validate_digest($args);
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
