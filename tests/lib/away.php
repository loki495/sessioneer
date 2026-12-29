<?php

declare(strict_types=1);

/**
 * Shared by the Phase 4 (away, back and digest) test files: digest fixtures in the shape of Contract 2, and the
 * five group keys in their Contract order.
 */

require_once __DIR__ . '/assert.php';
require_once __DIR__ . '/inbox.php';

/** The digest group keys in Contract order. @return list<string> */
function away_group_keys(): array
{
    return ['needs_prompt', 'needs_run', 'needs_review', 'needs_decide', 'done', 'running', 'problems', 'waiting'];
}

/**
 * One digest item with every key of Contract 2 and neutral values; $over replaces keys.
 *
 * @param array<string, mixed> $over
 * @return array<string, mixed>
 */
function away_item(string $name, array $over = []): array
{
    return $over + [
        'name' => $name, 'conversation_id' => "conv-{$name}", 'headline' => "Headline {$name}", 'project' => ['key' => 'alpha', 'label' => 'alpha'],
        'agent' => 'claude', 'listed' => true, 'ended' => false, 'state' => null, 'now' => null, 'goal' => null, 'task' => null,
        'last_commit' => null, 'last_test' => null, 'waiting_since' => null, 'blocks' => 0, 'question' => null, 'options' => [],
        'url' => "/session?agent_session_id=conv-{$name}",
    ];
}

/**
 * A digest object (Contract 2). $groups maps a group key to a list of items; the other groups are empty.
 *
 * @param array<string, list<array<string, mixed>>> $groups
 * @param array<string, mixed> $over replaces top-level keys (since, now, away, idle_count, truncated)
 * @return array<string, mixed>
 */
function away_digest(array $groups = [], array $over = []): array
{
    $all = [];

    foreach (away_group_keys() as $key) {
        $all[$key] = $groups[$key] ?? [];
    }

    return $over + ['since' => time() - 3600, 'now' => time(), 'away' => null, 'groups' => $all, 'idle_count' => 0];
}
