<?php

declare(strict_types=1);

namespace HostAgent\Services;

/**
 * What changed while Andres was away (or since any time): the annotated listing, the conversations that are no
 * longer listed and the away snapshot, sorted into five groups. Pure: callers supply the rows and the clock.
 *
 * @phpstan-type Item array<string, mixed>
 */
final class DigestService
{
    public const GROUPS = ['needs_prompt', 'needs_run', 'needs_review', 'needs_decide', 'done', 'running', 'problems', 'waiting'];
    public const LABELS = ['needs_prompt' => 'Needs permission', 'needs_run' => 'Waiting on you to run', 'needs_review' => 'Waiting on you to review', 'needs_decide' => 'Waiting on you to decide', 'done' => 'Done', 'running' => 'Still running', 'problems' => 'Failed or ended', 'waiting' => 'Waiting on other work'];
    private const GROUP_LIMIT = 50;
    private const QUESTION_LIMIT = 300;
    private const OPTION_LIMIT = 80;
    private const OPTION_COUNT = 8;
    private const NEEDS_GROUPS = ['needs_prompt', 'needs_run', 'needs_review', 'needs_decide'];
    private const BUCKET_GROUP = ['needs_prompt' => 'needs_prompt', 'needs_run' => 'needs_run', 'needs_review' => 'needs_review', 'needs_decide' => 'needs_decide', 'running' => 'running', 'problem' => 'problems', 'waiting' => 'waiting'];

    /**
     * The request's since, else the current away's, else the last away's, else 24 hours ago.
     *
     * @param array<string, mixed>|null $away
     * @param array<string, mixed>|null $lastAway
     */
    public static function resolve_since(?int $requested, ?array $away, ?array $lastAway, int $now): int
    {
        return $requested ?? (is_int($away['since'] ?? null) ? $away['since'] : (is_int($lastAway['since'] ?? null) ? $lastAway['since'] : $now - 86400));
    }

    /**
     * @param list<array<string, mixed>> $annotatedRows `list` rows with record and inbox
     * @param array<string, array<string, array{value: mixed, at: int}>> $unlistedRecords conversation id => session_state record
     * @param array<string, mixed>|null $away the away this digest belongs to (with its snapshot), or null
     * @param list<string> $snapshotIdsWithState snapshot conversation ids that have any session_state row, changed or not
     * @return array<string, mixed>
     */
    public static function build(array $annotatedRows, array $unlistedRecords, ?array $away, int $since, int $now, array $snapshotIdsWithState = []): array
    {
        $groups = array_fill_keys(self::GROUPS, []);
        $idle = 0;
        $listedIds = [];

        foreach ($annotatedRows as $row) {
            $record = is_array($row['record'] ?? null) ? $row['record'] : [];
            $bucket = $row['inbox']['bucket'] ?? null;
            $group = self::BUCKET_GROUP[$bucket] ?? null;

            if ($group === null && $bucket === 'your_move' && ($record['state']['at'] ?? -1) >= $since) {
                $group = 'done';
            }

            if (is_string($row['agent_session_id'] ?? null) && $row['agent_session_id'] !== '') {
                $listedIds[$row['agent_session_id']] = true;
            }

            if ($group === null) {
                $idle++;
            } else {
                $item = self::listed_item($row, $record, $since, in_array($group, self::NEEDS_GROUPS, true));
                $lines = in_array($group, [...self::NEEDS_GROUPS, 'waiting'], true) ? self::value($record, 'waiting_items') : null;

                foreach (is_array($lines) && $lines !== [] ? $lines : [null] as $line) {
                    $groups[$group][] = array_merge($item, ['waiting_item' => $line]);
                }
            }
        }

        foreach ($unlistedRecords as $id => $record) {
            if (isset($listedIds[(string)$id]) || max(array_column($record, 'at') ?: [-1]) < $since) {
                continue;
            }

            $state = $record['state']['value'] ?? null;
            $done = is_string($state) && (in_array($state, StatusLine::READY_EXACT, true) || str_starts_with($state, 'Continue in'));
            $groups[$done ? 'done' : 'problems'][] = self::unlisted_item((string)$id, null, $record, $since, !$done);
        }

        foreach ($away === null ? [] : self::vanished($away['snapshot'] ?? [], $annotatedRows, $unlistedRecords, array_flip($snapshotIdsWithState)) as $entry) {
            $groups['problems'][] = self::unlisted_item($entry['conversation_id'], $entry['name'], [], $since, true);
        }

        $truncated = [];

        foreach ($groups as $key => $items) {
            usort($items, in_array($key, self::NEEDS_GROUPS, true)
                ? static fn (array $a, array $b): int => ($a['waiting_since'] ?? PHP_INT_MAX) <=> ($b['waiting_since'] ?? PHP_INT_MAX)
                : static fn (array $a, array $b): int => ($b['sort_at'] ?? 0) <=> ($a['sort_at'] ?? 0));

            if (count($items) > self::GROUP_LIMIT) {
                $truncated[$key] = count($items) - self::GROUP_LIMIT;
                $items = array_slice($items, 0, self::GROUP_LIMIT);
            }

            $groups[$key] = array_map(static function (array $item): array {
                unset($item['sort_at']);

                return $item;
            }, $items);
        }

        return [
            'since' => $since,
            'now' => $now,
            'away' => $away === null ? null : ['since' => $away['since'] ?? $since, 'until' => $away['until'] ?? null, 'note' => $away['note'] ?? null, 'back_at' => $away['back_at'] ?? null],
            'groups' => $groups,
            'idle_count' => $idle,
        ] + ($truncated === [] ? [] : ['truncated' => $truncated]);
    }

    /**
     * The digest as the CLI prints it.
     *
     * @param array<string, mixed> $digest
     */
    public static function render_text(array $digest, ?\DateTimeZone $tz = null): string
    {
        $tz ??= new \DateTimeZone(date_default_timezone_get());
        $clock = static fn (int $t): string => (new \DateTimeImmutable('@' . $t))->setTimezone($tz)->format('H:i');
        $now = (int)$digest['now'];
        $away = is_array($digest['away'] ?? null) ? $digest['away'] : null;
        $note = is_string($away['note'] ?? null) && $away['note'] !== '' ? ' Note: ' . $away['note'] : '';

        if ($away === null) {
            $lines = ['Since ' . $clock((int)$digest['since']) . ' (' . self::duration($now - (int)$digest['since']) . ').'];
        } elseif (is_int($away['back_at'] ?? null)) {
            $lines = ['Away ' . $clock((int)$away['since']) . ' to ' . $clock($away['back_at']) . ' (' . self::duration($away['back_at'] - (int)$away['since']) . ').' . $note];
        } else {
            $back = is_int($away['until'] ?? null) ? ' Back around ' . $clock($away['until']) . '.' : '';
            $lines = ['Away since ' . $clock((int)$away['since']) . ' (' . self::duration($now - (int)$away['since']) . ' so far).' . $note . $back];
        }

        $empty = true;

        foreach (self::GROUPS as $key) {
            $items = $digest['groups'][$key] ?? [];
            $more = (int)($digest['truncated'][$key] ?? 0);

            if ($items === []) {
                continue;
            }

            $empty = false;
            $lines[] = self::LABELS[$key] . ' (' . (count($items) + $more) . ')';

            foreach ($items as $item) {
                $lines[] = '- ' . self::line($key, $item, $now);
            }

            if ($more > 0) {
                $lines[] = "- and {$more} more";
            }
        }

        if ($empty) {
            $lines[] = 'Nothing changed.';
        }

        if ((int)($digest['idle_count'] ?? 0) > 0) {
            $lines[] = 'Idle: ' . (int)$digest['idle_count'];
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, array{value: mixed, at: int}> $record
     * @return Item
     */
    private static function listed_item(array $row, array $record, int $since, bool $waiting): array
    {
        $id = is_string($row['agent_session_id'] ?? null) && $row['agent_session_id'] !== '' ? $row['agent_session_id'] : null;
        $name = (string)($row['name'] ?? '');
        $goal = self::value($record, 'goal');
        $title = $row['title'] ?? null;
        $question = null;
        $options = [];

        if ($waiting) {
            [$question, $options] = self::question($row, $record);
        }

        return [
            'name' => $name,
            'conversation_id' => $id,
            'headline' => is_string($title) && $title !== '' ? $title : (is_string($goal) && $goal !== '' ? $goal : self::fallback_headline($id, $name)),
            'project' => $row['inbox']['project'] ?? InboxService::project_of($row),
            'agent' => is_string($row['agent'] ?? null) ? $row['agent'] : null,
            'listed' => true,
            'ended' => false,
            'state' => isset($record['state']) ? ['value' => $record['state']['value'], 'at' => $record['state']['at']] : null,
            'now' => self::value($record, 'now'),
            'goal' => $goal,
            'task' => self::value($record, 'task'),
            'last_commit' => self::since_field($record, 'last_commit', $since),
            'last_test' => self::since_field($record, 'last_test', $since),
            'waiting_since' => $waiting ? ($row['inbox']['since'] ?? null) : null,
            'blocks' => (int)($row['inbox']['blocks'] ?? 0),
            'question' => $question,
            'options' => $options,
            'url' => self::url($id, $name),
            'waiting_item' => null,
            'sort_at' => $record['state']['at'] ?? (is_int($row['activity'] ?? null) ? $row['activity'] : 0),
        ];
    }

    private static function url(?string $id, ?string $name): string
    {
        return $id !== null ? '/session?agent_session_id=' . rawurlencode($id) : '/session?session=' . rawurlencode((string)$name);
    }

    /**
     * A conversation that is not listed any more, or a snapshot session that vanished without a trace.
     *
     * @param array<string, array{value: mixed, at: int}> $record
     * @return Item
     */
    private static function unlisted_item(?string $id, ?string $snapshotName, array $record, int $since, bool $ended): array
    {
        $goal = self::value($record, 'goal');
        $name = $id === null ? $snapshotName : null;

        return [
            'name' => $name,
            'conversation_id' => $id,
            'headline' => is_string($goal) && $goal !== '' ? $goal : self::fallback_headline($id, (string)$snapshotName),
            'project' => null,
            'agent' => null,
            'listed' => false,
            'ended' => $ended,
            'state' => isset($record['state']) ? ['value' => $record['state']['value'], 'at' => $record['state']['at']] : null,
            'now' => self::value($record, 'now'),
            'goal' => $goal,
            'task' => self::value($record, 'task'),
            'last_commit' => self::since_field($record, 'last_commit', $since),
            'last_test' => self::since_field($record, 'last_test', $since),
            'waiting_since' => null,
            'blocks' => 0,
            'question' => null,
            'options' => [],
            'url' => self::url($id, $name),
            'waiting_item' => null,
            'sort_at' => $record === [] ? 0 : max(array_column($record, 'at')),
        ];
    }

    /**
     * Snapshot entries whose session is gone and left no session_state row, unless they were idle. An entry
     * matches a listed row by conversation id when both have one, else by name.
     *
     * @param list<array<string, mixed>> $snapshot
     * @param list<array<string, mixed>> $rows
     * @param array<string, mixed> $unlistedRecords
     * @param array<string, mixed> $withState conversation ids that have any session_state row, as keys
     * @return list<array{name: string, conversation_id: ?string}>
     */
    private static function vanished(array $snapshot, array $rows, array $unlistedRecords, array $withState): array
    {
        $ids = [];
        $namesWithoutId = [];
        $names = [];

        foreach ($rows as $row) {
            $id = is_string($row['agent_session_id'] ?? null) ? $row['agent_session_id'] : '';
            $name = (string)($row['name'] ?? '');
            $names[$name] = true;

            if ($id === '') {
                $namesWithoutId[$name] = true;
            } else {
                $ids[$id] = true;
            }
        }

        $out = [];

        foreach ($snapshot as $entry) {
            $id = is_string($entry['conversation_id'] ?? null) && $entry['conversation_id'] !== '' ? $entry['conversation_id'] : null;
            $name = (string)($entry['name'] ?? '');

            if (($entry['bucket'] ?? null) === 'idle' || ($id !== null && (isset($unlistedRecords[$id]) || isset($withState[$id])))) {
                continue;
            }

            if ($id === null ? isset($names[$name]) : (isset($ids[$id]) || isset($namesWithoutId[$name]))) {
                continue;
            }

            $out[] = ['name' => $name, 'conversation_id' => $id];
        }

        return $out;
    }

    /**
     * What the session asks: the prompt text and option labels (the first question of a multi-question prompt),
     * else the text of its status-line wait.
     *
     * @param array<string, mixed> $row
     * @param array<string, array{value: mixed, at: int}> $record
     * @return array{0: ?string, 1: list<string>}
     */
    private static function question(array $row, array $record): array
    {
        $questions = $row['prompt_questions'] ?? null;

        if (($row['prompt_multi_question'] ?? false) === true && is_array($questions) && is_array($questions[0] ?? null)) {
            $text = (string)($questions[0]['question'] ?? '');
            $labels = array_column(is_array($questions[0]['options'] ?? null) ? $questions[0]['options'] : [], 'label');
        } else {
            $text = (string)($row['blocked_reason'] ?? '');
            $labels = array_column(is_array($row['prompt_options'] ?? null) ? $row['prompt_options'] : [], 'label');
        }

        if ($text === '') {
            $state = $record['state']['value'] ?? '';
            $text = is_string($state) ? StatusLine::wait_text($state) : '';
        }

        $options = array_map(static fn (mixed $l): string => self::cut((string)$l, self::OPTION_LIMIT), array_slice(array_values(array_filter($labels, 'is_string')), 0, self::OPTION_COUNT));

        return [$text === '' ? null : self::cut(PromptBrief::headline($text), self::QUESTION_LIMIT), $options];
    }

    private static function cut(string $text, int $limit): string
    {
        return mb_strlen($text) > $limit ? mb_substr($text, 0, $limit - 1) . '…' : $text;
    }

    private static function fallback_headline(?string $id, string $name): string
    {
        return $id !== null && $id !== '' ? 'conversation ' . mb_substr($id, 0, 8) : $name;
    }

    /** @param array<string, array{value: mixed, at: int}> $record */
    private static function value(array $record, string $field): mixed
    {
        return $record[$field]['value'] ?? null;
    }

    /**
     * @param array<string, array{value: mixed, at: int}> $record
     * @return array<string, mixed>|null the field's value with its time, only when it is not older than $since
     */
    private static function since_field(array $record, string $field, int $since): ?array
    {
        $entry = $record[$field] ?? null;

        return is_array($entry) && is_array($entry['value']) && $entry['at'] >= $since ? $entry['value'] + ['at' => $entry['at']] : null;
    }

    /** @param Item $item */
    private static function line(string $group, array $item, int $now): string
    {
        $project = is_array($item['project'] ?? null) ? ' [' . $item['project']['label'] . ']' : '';
        $state = is_array($item['state'] ?? null) ? (string)$item['state']['value'] : '';
        $head = $item['headline'] . $project . (is_string($item['waiting_item'] ?? null) ? ': ' . $item['waiting_item'] : '');

        if (in_array($group, self::NEEDS_GROUPS, true)) {
            $waiting = is_int($item['waiting_since'] ?? null) ? ' waiting ' . self::duration($now - $item['waiting_since']) : '';
            $question = is_string($item['question'] ?? null) ? ': ' . $item['question'] : '';
            $options = ($item['options'] ?? []) === [] ? '' : ' Options: ' . implode(' / ', $item['options']);

            return $head . $waiting . $question . $options;
        }

        if ($group === 'problems') {
            return $head . ($item['ended'] === true ? ' ended' : ' stopped') . ($state === '' ? '' : '. Last state: ' . $state);
        }

        $parts = [$head];

        if ($group === 'running' && is_string($item['now'] ?? null) && $item['now'] !== '') {
            $parts[] = 'Now: ' . $item['now'];
        } elseif ($state !== '') {
            $parts[] = $state;
        }

        if (is_array($item['last_commit'] ?? null)) {
            $subject = rtrim((string)$item['last_commit']['subject'], '.');
            $parts[] = 'Commit ' . substr((string)$item['last_commit']['sha'], 0, 7) . ' ' . $subject . '.';
        }

        if (is_array($item['last_test'] ?? null)) {
            $parts[] = ($item['last_test']['ok'] ?? false) === true ? 'Tests passed.' : 'Tests failed.';
        }

        return implode(' ', $parts);
    }

    private static function duration(int $seconds): string
    {
        $minutes = intdiv(max(0, $seconds), 60);
        $days = intdiv($minutes, 1440);
        $hours = intdiv($minutes % 1440, 60);
        $parts = array_filter([$days > 0 ? "{$days} d" : null, $hours > 0 ? "{$hours} h" : null, $minutes % 60 > 0 ? ($minutes % 60) . ' m' : null]);

        return $parts === [] ? '0 m' : implode(' ', $parts);
    }
}
