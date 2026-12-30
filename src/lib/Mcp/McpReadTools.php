<?php

declare(strict_types=1);

namespace App\Mcp;

/** Definitions and argument checks of the reference and control read tools added after the first four. */
final class McpReadTools
{
    /** @var list<string> */
    public const NAMES = ['list_ai_docs', 'get_ai_doc', 'get_cli_usage', 'get_usage', 'get_next', 'list_wakes', 'list_dropped', 'list_peers'];

    private const PATH = '^[A-Za-z0-9._/-]+$';

    /** @return list<array<string, mixed>> */
    public static function definitions(): array
    {
        return [
            McpArgs::definition('list_ai_docs', 'List AI workflow docs', 'List the AI workflow docs the host serves: tracked files with their size in bytes.', []),
            McpArgs::definition(
                'get_ai_doc',
                'Read an AI workflow doc',
                'Read one AI workflow doc by the relative path list_ai_docs gave.',
                ['path' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 300, 'pattern' => self::PATH]],
                ['path']
            ),
            McpArgs::definition(
                'get_cli_usage',
                'Read the sessioneer CLI reference',
                'Read the sessioneer CLI reference: the list of sections, or one section by heading.',
                ['section' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 200]]
            ),
            McpArgs::definition('get_usage', 'Usage and quota', 'Usage and quota readings per agent and account.', []),
            McpArgs::definition(
                'get_next',
                'What a session should do next',
                'What the session flow advises for one session (target), or for every session (all: true). Reads only; nothing is posted.',
                ['target' => McpArgs::ID, 'all' => ['type' => 'boolean', 'const' => true]]
            ),
            McpArgs::definition(
                'list_wakes',
                'Scheduled wake-ups',
                'The scheduled wake-ups, all or those of one session, with each prompt cut short.',
                ['target' => McpArgs::ID]
            ),
            McpArgs::definition('list_dropped', 'Dropped work', 'Work that was dropped and may need resuming.', []),
            McpArgs::definition('list_peers', 'Peers of a session', 'The other sessions in the same git repository as a session.', ['target' => McpArgs::ID], ['target']),
        ];
    }

    /** @param array<string, mixed> $args */
    public static function validate(string $tool, array $args): ?string
    {
        return match ($tool) {
            'list_ai_docs', 'get_usage', 'list_dropped' => McpArgs::unknown_property($args, []),
            'get_ai_doc' => McpArgs::unknown_property($args, ['path']) ?? self::check_path($args),
            'get_cli_usage' => McpArgs::unknown_property($args, ['section']) ?? McpArgs::check_string($args, 'section', 200),
            'get_next' => McpArgs::unknown_property($args, ['target', 'all'])
                ?? McpArgs::exactly_one($args, ['target', 'all'])
                ?? McpArgs::check_id($args, 'target', false)
                ?? McpArgs::check_true($args, 'all'),
            'list_wakes' => McpArgs::unknown_property($args, ['target']) ?? McpArgs::check_id($args, 'target', false),
            'list_peers' => McpArgs::unknown_property($args, ['target']) ?? McpArgs::check_id($args, 'target'),
            default => 'unknown tool',
        };
    }

    /** @param array<string, mixed> $args */
    private static function check_path(array $args): ?string
    {
        $error = McpArgs::check_pattern($args, 'path', '~' . self::PATH . '~D', 300, true);
        if ($error !== null) return $error;
        foreach (explode('/', (string)$args['path']) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') return 'path is invalid';
        }
        return null;
    }
}
