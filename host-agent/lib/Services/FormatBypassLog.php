<?php

declare(strict_types=1);

namespace HostAgent\Services;

/** Reads the stop gate's log of replies that skipped the section format (rule 1226); never writes. */
final class FormatBypassLog
{
    private readonly string $path;

    public function __construct(?string $path = null)
    {
        $env = getenv('FORMAT_BYPASS_LOG');
        $this->path = $path ?? ($env !== false && $env !== '' ? $env : self::default_path());
    }

    public static function default_path(): string
    {
        return getenv('HOME') . '/.local/state/stop-gate/format-bypass.jsonl';
    }

    /** @return list<array<string, mixed>> the newest entries first */
    public function recent(int $limit = 50): array
    {
        $content = is_file($this->path) ? @file_get_contents($this->path) : false;
        $entries = [];

        foreach ($content === false ? [] : array_reverse(preg_split('/\r?\n/', $content) ?: []) as $line) {
            if (count($entries) >= $limit) {
                break;
            }

            $entry = json_decode($line, true);

            if (is_array($entry) && ($entry === [] || !array_is_list($entry))) {
                $entries[] = $entry;
            }
        }

        return $entries;
    }
}
