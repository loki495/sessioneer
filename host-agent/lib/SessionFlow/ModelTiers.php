<?php

declare(strict_types=1);

namespace HostAgent\SessionFlow;

/**
 * The model tiers of model-routing.md, read-only. Every failure is a value (no tiers plus a
 * warning), never an exception, so a flow decision never depends on the file being there.
 *
 * @phpstan-type Entry array{agent: string, model: string, effort: ?string}
 * @phpstan-type Tier array{name: string, entries: list<Entry>}
 */
final class ModelTiers
{
    private const SECTION = '### Model routing by work type';
    private const CLAUDE_ALIASES = ['opus', 'sonnet', 'haiku', 'fable'];

    /**
     * @return array{tiers: list<Tier>, warnings: list<string>}
     */
    public static function parse(string $markdown): array
    {
        $tiers = [];
        $inSection = false;
        foreach (preg_split('/\r?\n/', $markdown) ?: [] as $line) {
            if (!$inSection) {
                $inSection = rtrim($line) === self::SECTION;
                continue;
            }
            if (preg_match('/^#{1,3}\s/', $line) === 1) {
                break;
            }
            if (preg_match('/^\*\*([^*]+)\*\*:/', $line, $m) === 1) {
                $tiers[] = ['name' => strtolower(trim($m[1])), 'entries' => []];
            } elseif ($tiers !== [] && preg_match('/^\d+\.\s+(\S+)\s+`([^`]+)`(?:,\s*(\w+))?/', $line, $m) === 1) {
                $tiers[array_key_last($tiers)]['entries'][] = ['agent' => $m[1], 'model' => $m[2], 'effort' => isset($m[3]) ? strtolower($m[3]) : null];
            }
        }

        return $tiers === []
            ? ['tiers' => [], 'warnings' => ['model routing: no tiers found under "' . self::SECTION . '"']]
            : ['tiers' => $tiers, 'warnings' => []];
    }

    /**
     * @return array{tiers: list<Tier>, warnings: list<string>}
     */
    public static function fromFile(string $path): array
    {
        $markdown = is_file($path) ? @file_get_contents($path) : false;

        return is_string($markdown)
            ? self::parse($markdown)
            : ['tiers' => [], 'warnings' => ["model routing: cannot read {$path}"]];
    }

    public static function modelMatches(string $agent, string $sourceModel, string $entryModel): bool
    {
        $source = self::normalize($sourceModel);
        $entry = self::normalize($entryModel);

        return $source === $entry
            || ($agent === 'claude' && in_array($source, self::CLAUDE_ALIASES, true) && str_starts_with($entry, "claude-{$source}-"));
    }

    /**
     * @param list<Tier> $tiers
     */
    public static function sourceTier(array $tiers, string $agent, ?string $model, ?string $effort): ?string
    {
        if ($model === null || $model === '') {
            return null;
        }
        $effort = $effort === null ? null : strtolower($effort);
        $matching = [];
        $withEffort = [];
        foreach ($tiers as $tier) {
            foreach ($tier['entries'] as $entry) {
                if ($entry['agent'] === $agent && self::modelMatches($agent, $model, $entry['model'])) {
                    $matching[] = $tier['name'];
                    if ($effort !== null && $entry['effort'] === $effort) {
                        $withEffort[] = $tier['name'];
                    }
                    break;
                }
            }
        }
        $pool = $withEffort !== [] ? $withEffort : $matching;

        return $pool === [] ? null : $pool[array_key_last($pool)];
    }

    /**
     * @param list<Tier> $tiers
     */
    public static function hasEntry(array $tiers, string $agent, string $model): bool
    {
        $wanted = self::normalize($model);
        foreach ($tiers as $tier) {
            foreach ($tier['entries'] as $entry) {
                if ($entry['agent'] === $agent && self::normalize($entry['model']) === $wanted) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function normalize(string $model): string
    {
        return strtolower(preg_replace('/\[[^\]]*\]$/', '', $model) ?? $model);
    }
}
