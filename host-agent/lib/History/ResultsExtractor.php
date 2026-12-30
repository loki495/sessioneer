<?php

declare(strict_types=1);

namespace HostAgent\History;

use HostAgent\Services\SessionStateService;
use HostAgent\Stores\LaunchLedgerStore;

/**
 * What a conversation produced, read from its imported history: the final
 * reply, commits, pull request URLs, test outcomes and the Dibs comments,
 * completions and releases it wrote. The history is append-only and already
 * redacted and trimmed, so each pass recomputes everything from it; the
 * result is stored in the ledger, which outlives the history.
 */
final class ResultsExtractor
{
    private const MAX_COMMITS = 50;
    private const MAX_TESTS = 20;
    private const MAX_PRS = 20;
    private const MAX_DIBS = 100;
    private const PAGE = 500;

    private const PR_COMMAND = '~\bgh\s+pr\s+(?:create|merge|edit|ready|close|reopen)\b~';
    private const PR_URL = '~https://github\.com/[\w.-]+/[\w.-]+/pull/\d+~';
    private const DIBS_TOOL = '~dibs[_.:-]+todo_(comment|complete|release)$~';

    /**
     * @return array{final_message: ?string, commits: list<array{sha: string, subject: ?string}>, prs: list<string>, tests: list<array{command: string, ok: ?bool}>, dibs: list<array{action: string, issue_id: int, at: ?int}>, source_entries: int}|null
     */
    public static function extract(string $agent, string $conversationId): ?array
    {
        $final = null;
        $calls = [];
        $outputs = [];
        $count = 0;
        $afterId = 0;

        do {
            $page = HistoryStore::entries($agent, $conversationId, self::PAGE, $afterId);
            foreach ($page as $entry) {
                $afterId = $entry['id'];
                $count++;
                if ($entry['kind'] === 'reply' && $entry['role'] === 'assistant') {
                    $final = $entry['text'];
                } elseif ($entry['kind'] === 'tool_call') {
                    $calls[] = $entry;
                } elseif ($entry['kind'] === 'tool_output' && $entry['tool_use_id'] !== null) {
                    $outputs[$entry['tool_use_id']] = $entry['text'];
                }
            }
        } while (count($page) === self::PAGE);

        if ($count === 0) {
            return null;
        }

        $shell = [];
        $prs = [];
        $dibs = [];
        foreach ($calls as $call) {
            $id = $call['tool_use_id'];
            if ($id === null || !isset($outputs[$id])) {
                continue;
            }
            $output = $outputs[$id];
            $input = json_decode($call['text'], true);
            $input = is_array($input) ? $input : [];

            $command = is_string($input['command'] ?? null) ? $input['command'] : (is_string($input['cmd'] ?? null) ? $input['cmd'] : null);
            if ($command !== null) {
                $shell[] = ['command' => $command, 'output' => $output, 'ok' => self::succeeded($agent, $output)];
                if (preg_match(self::PR_COMMAND, $command) === 1 && preg_match_all(self::PR_URL, $output, $m) > 0) {
                    foreach ($m[0] as $url) {
                        $prs[$url] = $url;
                    }
                }
            } elseif (is_string($call['tool_name']) && preg_match(self::DIBS_TOOL, $call['tool_name'], $m) === 1
                && is_numeric($input['issueId'] ?? null) && !self::is_error_object($output)) {
                $dibs[] = ['action' => $m[1], 'issue_id' => (int)$input['issueId'], 'at' => $call['at']];
            }
        }

        $scan = SessionStateService::scan_calls($shell, true);
        $commits = [];
        foreach ($scan['commits'] as $commit) {
            unset($commits[$commit['sha']]);
            $commits[$commit['sha']] = $commit;
        }

        return [
            'final_message' => $final,
            'commits' => array_slice(array_values($commits), -self::MAX_COMMITS),
            'prs' => array_slice(array_values($prs), -self::MAX_PRS),
            'tests' => array_slice($scan['tests'], -self::MAX_TESTS),
            'dibs' => array_slice($dibs, -self::MAX_DIBS),
            'source_entries' => $count,
        ];
    }

    /** False when the conversation has no history or no ledger row. */
    public static function refresh(string $agent, string $conversationId): bool
    {
        $results = self::extract($agent, $conversationId);
        if ($results === null) return false;
        $previous = LaunchLedgerStore::results($agent, $conversationId);
        if ($previous !== null && RetentionStore::was_cleaned($agent, $conversationId)) {
            // History no longer holds the earlier evidence after retention.
            $results['final_message'] ??= $previous['final_message'];
            foreach (['commits', 'prs', 'tests', 'dibs'] as $field) {
                $merged = [];
                foreach (array_merge($previous[$field], $results[$field]) as $value) {
                    $key = $field === 'commits' ? (string)$value['sha'] : json_encode($value, JSON_THROW_ON_ERROR);
                    $merged[$key] = $value;
                }
                $results[$field] = array_values($merged);
            }
        }

        return LaunchLedgerStore::write_results($agent, $conversationId, $results);
    }

    /**
     * Whether a pass over a conversation should refresh its results: it
     * imported entries, or none are stored yet.
     */
    public static function refresh_if_needed(string $agent, string $conversationId, int $imported): bool
    {
        if ($imported === 0 && LaunchLedgerStore::results($agent, $conversationId) !== null) {
            return false;
        }

        return self::refresh($agent, $conversationId);
    }

    /** A shell call's exit status from its output; unknown is success only for Claude, which marks failures itself. */
    private static function succeeded(string $agent, string $output): ?bool
    {
        if (preg_match('~\A\s*Exit code:? (\d+)~', $output, $m) === 1 || preg_match('~"exit_code"\s*:\s*(\d+)~', $output, $m) === 1) {
            return (int)$m[1] === 0;
        }

        return $agent === 'claude' ? true : null;
    }

    private static function is_error_object(string $output): bool
    {
        $decoded = json_decode($output, true);

        return is_array($decoded) && array_key_exists('error', $decoded);
    }
}
