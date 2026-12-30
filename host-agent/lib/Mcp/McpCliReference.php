<?php

declare(strict_types=1);

namespace HostAgent\Mcp;

use HostAgent\Services\Config;

/**
 * The sessioneer CLI reference: the repo's own docs/cli.md, split on its `##` and `###` headings. A heading-like
 * line inside a code fence is text, not a heading. The file is never named by the caller.
 */
final class McpCliReference
{
    /**
     * @return array<string, mixed>
     */
    public static function read(?string $section): array
    {
        $text = @file_get_contents(Config::sessioneer_repo_root() . '/docs/cli.md');

        if ($text === false) {
            return ['ok' => false, 'message' => 'The CLI reference is unavailable'];
        }

        $lines = preg_split('/\r?\n/', $text) ?: [];
        $headings = self::headings($lines);
        $names = array_column($headings, 'text');

        if ($section === null) {
            $end = $headings === [] ? count($lines) : $headings[0]['line'];

            return ['ok' => true, 'sections' => $names, 'content' => rtrim(implode("\n", array_slice($lines, 0, $end)))];
        }

        foreach ($headings as $i => $heading) {
            if (mb_strtolower($heading['text']) !== mb_strtolower(trim($section))) {
                continue;
            }

            $end = count($lines);

            foreach (array_slice($headings, $i + 1) as $next) {
                if ($next['level'] <= $heading['level']) {
                    $end = $next['line'];
                    break;
                }
            }

            return ['ok' => true, 'section' => $heading['text'], 'content' => rtrim(implode("\n", array_slice($lines, $heading['line'], $end - $heading['line'])))];
        }

        return ['ok' => false, 'message' => "No section '{$section}' in the CLI reference", 'sections' => $names];
    }

    /**
     * @param list<string> $lines
     * @return list<array{line: int, level: int, text: string}>
     */
    private static function headings(array $lines): array
    {
        $headings = [];
        $fence = null;

        foreach ($lines as $i => $line) {
            if (preg_match('/^\s*(```+|~~~+)/', $line, $m) === 1) {
                $marker = $m[1][0];
                $fence = $fence === null ? $marker : ($fence === $marker ? null : $fence);
                continue;
            }

            if ($fence === null && preg_match('/^(#{2,3})[ \t]+(.+?)\s*$/', $line, $m) === 1) {
                $headings[] = ['line' => $i, 'level' => strlen($m[1]), 'text' => $m[2]];
            }
        }

        return $headings;
    }
}
