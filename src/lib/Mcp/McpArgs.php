<?php

declare(strict_types=1);

namespace App\Mcp;

/** Argument checks and the tool-definition shape shared by every MCP tool class. */
final class McpArgs
{
    public const ID = ['type' => 'string', 'minLength' => 1, 'maxLength' => 200, 'pattern' => '^[A-Za-z0-9._:-]+$'];
    public const ID_PATTERN = '/^[A-Za-z0-9._:-]+$/D';

    /** @param array<string, mixed> $properties
     * @param list<string> $required
     * @return array<string, mixed>
     */
    public static function definition(string $name, string $title, string $description, array $properties, array $required = [], bool $write = false, ?bool $destructive = null): array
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
            'annotations' => ['readOnlyHint' => !$write, 'destructiveHint' => $destructive ?? $write, 'idempotentHint' => !$write, 'openWorldHint' => false],
        ];
    }

    /** A C0 control other than newline and tab, DEL or a C1 control would act as terminal input in a tmux pane; invalid UTF-8 counts too. */
    public static function has_control(string $value): bool
    {
        return preg_match('/[\x00-\x08\x0B-\x1F\x7F\x{80}-\x{9F}]/u', $value) !== 0;
    }

    /** @param array<string, mixed> $args
     * @param list<string> $allowed
     */
    public static function unknown_property(array $args, array $allowed): ?string
    {
        foreach (array_keys($args) as $key) {
            if (!in_array($key, $allowed, true)) return 'unknown property ' . $key;
        }
        return null;
    }

    /**
     * 
     *
     * @param array<string, mixed> $args
     */
    public static function check_integer(array $args, string $key, int $min, ?int $max, bool $required = false): ?string
    {
        if (!array_key_exists($key, $args)) return $required ? $key . ' is required' : null;
        $value = $args[$key];
        if (!is_int($value)) return $key . ' must be an integer';
        if ($value < $min || ($max !== null && $value > $max)) return $key . ' is out of range';
        return null;
    }

    /**
     * 
     *
     * @param array<string, mixed> $args
     */
    public static function check_string(array $args, string $key, int $max, bool $required = false): ?string
    {
        if (!array_key_exists($key, $args)) return $required ? $key . ' is required' : null;
        $value = $args[$key];
        if (!is_string($value)) return $key . ' must be a string';
        $length = mb_strlen($value);
        return $length < 1 || $length > $max ? $key . ' length is invalid' : null;
    }

    /**
     * Not blank after trim and free of control characters.
     *
     * @param array<string, mixed> $args
     */
    public static function check_text(array $args, string $key): ?string
    {
        if (!array_key_exists($key, $args)) return null;
        $value = (string)$args[$key];
        if (trim($value) === '') return $key . ' must not be blank';
        return self::has_control($value) ? $key . ' holds a control character' : null;
    }

    /**
     * 
     *
     * @param array<string, mixed> $args
     */
    public static function check_free_text(array $args, string $key, int $max, bool $required = false): ?string
    {
        return self::check_string($args, $key, $max, $required) ?? self::check_text($args, $key);
    }

    /**
     * A string of 1 to 200 characters of A-Z a-z 0-9 . _ : - (a session name or conversation id).
     *
     * @param array<string, mixed> $args
     */
    public static function check_id(array $args, string $key, bool $required = true): ?string
    {
        return self::check_pattern($args, $key, self::ID_PATTERN, 200, $required);
    }

    /**
     * 
     *
     * @param array<string, mixed> $args
     */
    public static function check_pattern(array $args, string $key, string $pattern, int $max, bool $required = false): ?string
    {
        if (!array_key_exists($key, $args)) return $required ? $key . ' is required' : null;
        $value = $args[$key];
        if (!is_string($value)) return $key . ' must be a string';
        if (strlen($value) < 1 || strlen($value) > $max) return $key . ' length is invalid';
        return preg_match($pattern, $value) === 1 ? null : $key . ' is invalid';
    }

    /** @param array<string, mixed> $args
     * @param list<string> $values
     */
    public static function check_enum(array $args, string $key, array $values, bool $required = false): ?string
    {
        if (!array_key_exists($key, $args)) return $required ? $key . ' is required' : null;
        return is_string($args[$key]) && in_array($args[$key], $values, true) ? null : $key . ' is invalid';
    }

    /**
     * A flag that exists only to be true.
     *
     * @param array<string, mixed> $args
     */
    public static function check_true(array $args, string $key): ?string
    {
        return !array_key_exists($key, $args) || $args[$key] === true ? null : $key . ' must be true';
    }

    /** @param array<string, mixed> $args
     * @param list<string> $keys
     */
    public static function exactly_one(array $args, array $keys): ?string
    {
        return count(array_intersect($keys, array_keys($args))) === 1 ? null : 'give exactly one of ' . implode(', ', $keys);
    }
}
