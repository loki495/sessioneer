<?php

declare(strict_types=1);

namespace HostAgent\Services;

/**
 * A question written as a decision brief: `Decide:`, `Context:`, `Why:`, `Risk:` (low, high or irreversible) and
 * an optional `If no answer:`, one per line; a repeated marker adds to its part. The older `Where:`, `Reversible:` and `No answer:` markers read as
 * Context, Risk and If no answer. public/js/ui-prompt.js parses the same format for the browser; keep them in step.
 */
final class PromptBrief
{
    private const MARKERS = [
        'decide' => 'decide', 'context' => 'context', 'where' => 'context', 'why' => 'why',
        'risk' => 'risk', 'reversible' => 'risk', 'if no answer' => 'default', 'no answer' => 'default',
    ];

    /** @return array{decide: string, context: string, why: string, risk: string, riskLevel: string, default: string}|null null when the text has no Decide line */
    public static function parse(string $text): ?array
    {
        $parts = ['decide' => '', 'context' => '', 'why' => '', 'risk' => '', 'default' => ''];
        $current = null;
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            if (preg_match('/^\s*(decide|context|where|why|risk|reversible|if no answer|no answer)\s*:\s*(.*)$/i', $line, $m) === 1) {
                $current = self::MARKERS[strtolower($m[1])];
                $parts[$current] = trim($parts[$current] . ' ' . trim($m[2]));
            } elseif ($current !== null && trim($line) !== '') {
                $parts[$current] = trim($parts[$current] . ' ' . trim($line));
            }
        }

        if ($parts['decide'] === '') {
            return null;
        }

        return $parts + ['riskLevel' => self::riskLevel($parts['risk'])];
    }

    /** The Decide line of a brief, else the text unchanged: what a list row or a notification shows. */
    public static function headline(string $text): string
    {
        return self::parse($text)['decide'] ?? $text;
    }

    /** low, high or irreversible; '' when the risk line is empty or not understood. */
    private static function riskLevel(string $risk): string
    {
        $risk = strtolower(trim($risk));

        return match (true) {
            $risk === '' => '',
            (bool)preg_match('/^(low|yes, low[ -]stakes)\b/', $risk) => 'low',
            (bool)preg_match('/^(high|yes, high[ -]stakes)\b/', $risk) => 'high',
            (bool)preg_match('/^(irreversible|no)\b/', $risk) => 'irreversible',
            default => '',
        };
    }
}
