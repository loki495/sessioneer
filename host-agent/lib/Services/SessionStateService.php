<?php

declare(strict_types=1);

namespace HostAgent\Services;

use HostAgent\SessionFlow\AutoWake;
use HostAgent\Stores\SessionStateStore;

/**
 * Extracts a conversation's session_state fields from what the agents' hooks
 * see. The record_* methods are called from inside hooks, so they never throw
 * and never print.
 */
class SessionStateService
{
    private const TAIL_BYTES = 2 * 1024 * 1024;
    private const MAX_DECIDED = 10;
    private const MAX_COMMAND = 200;
    private const MAX_ID = 200;
    private const ASK_TAIL_BYTES = 1024 * 1024;
    private const MAX_ASKS = 20;
    private const MAX_ASK_QUESTION = 300;
    private const MAX_ASK_OPTIONS = 6;
    private const MAX_ASK_OPTION = 80;
    /** The ask id grammar, shared by the marker lines and the dismiss action. */
    public const ASK_ID = '[A-Za-z0-9][A-Za-z0-9_-]{0,39}';
    private const ASK_LINE = '/^\[ask\s+(' . self::ASK_ID . ')\s*\|\s*([^|\s][^|]*?)\s*(?:\|\s*([^|]*?)\s*)?\]$/u';
    private const ASK_DONE_LINE = '/^\[ask-done\s+(' . self::ASK_ID . ')\s*\]$/';
    private const WORK_LINE = '/^\[work (\d+|new|none) \| ([^|]+) \| [^|]+\]$/';
    private const COMMAND_START = '^\s*(?:env\s+)?(?:\w+=\S*\s+)*(?:rtk\s+)?(?:docker\s+(?:exec|run)\s+(?:(?:-e|--env)\s+\S+\s+)*(?!-)\S+\s+)?';
    private const COMMIT_COMMAND = '~' . self::COMMAND_START . 'git(?:\s+-[Cc]\s+\S+)*\s+commit(?![\w-])~';
    private const TEST_COMMAND = '~' . self::COMMAND_START . '(?<invocation>'
        . '(?:(?:bash|sh)\s+)?(?:\S*/)?tests/run\.sh'
        . '|php\s+(?:\S*/)?tests/test_\S+\.php'
        . '|php\s+artisan\s+test'
        . '|composer\s+(?:run\s+)?(?:test|phpstan)'
        . '|(?:php\s+)?(?:\./)?vendor/bin/(?:pest|phpunit|phpstan)'
        . '|npm\s+(?:run\s+)?(?:test|typecheck)'
        . '|pytest'
        . '|python3?\s+-m\s+(?:pytest|unittest)'
        . ')(?![\w-])~';
    private const COMMIT_OUTPUT = '~^\[(?:detached HEAD|[^\]\s]+)(?: \(root-commit\))? ([0-9a-f]{7,40})\] (.*)$~m';

    private const RTK_COMMIT_OUTPUT = '~^ok ([0-9a-f]{7,40})\s*$~m';

    /** @param array<mixed> $payload */
    public static function record_claude_stop(array $payload): void
    {
        self::quietly(static function () use ($payload): void {
            $id = $payload['session_id'] ?? null;

            if (!is_string($id)) {
                return;
            }

            [$texts, $calls] = self::read_transcript($payload['transcript_path'] ?? null);
            $final = $payload['last_assistant_message'] ?? null;

            if (is_string($final)) {
                $texts[] = $final;
            } else {
                $final = $texts === [] ? '' : $texts[count($texts) - 1];
            }

            self::record($id, self::turn_end_fields($id, $texts, $final) + self::tool_fields($id, $calls, $payload['cwd'] ?? null));
            self::release_auto_wake($id, $final);
        });
    }

    /** @param array<mixed> $payload */
    public static function record_codex_stop(string $id, array $payload): void
    {
        self::quietly(static function () use ($id, $payload): void {
            $final = is_string($payload['last_assistant_message'] ?? null) ? $payload['last_assistant_message'] : '';
            self::record($id, self::turn_end_fields($id, [$final], $final));
            self::release_auto_wake($id, $final);
        });
    }

    /** A turn that ended with a Status other than "Waiting on other work:" no longer needs its reset wake; a cut-off turn has none. */
    private static function release_auto_wake(string $id, string $final): void
    {
        $status = StatusLine::extract($final);

        if ($status !== '' && !str_starts_with($status, StatusLine::WAITING_OTHER)) {
            AutoWake::cancel($id, 'turn ended');
        }
    }

    /**
     * Codex sends a shell tool's response either as an object with `output` and
     * `exit_code` or as the bare output string, which says nothing about failure:
     * a commit line still proves a commit, but a test run has no known result.
     *
     * @param array<mixed> $payload
     */
    public static function record_codex_tool(string $id, array $payload): void
    {
        self::quietly(static function () use ($id, $payload): void {
            $command = is_array($payload['tool_input'] ?? null) ? ($payload['tool_input']['command'] ?? null) : null;
            $response = $payload['tool_response'] ?? null;
            $output = is_array($response) ? ($response['output'] ?? null) : $response;
            $exit = is_array($response) ? ($response['exit_code'] ?? null) : null;

            if (!is_string($command) || !is_string($output)) {
                return;
            }

            self::record($id, self::tool_fields($id, [[
                'command' => $command,
                'output' => $output,
                'ok' => is_int($exit) ? $exit === 0 : null,
            ]], $payload['cwd'] ?? null));
        });
    }

    /**
     * A hook payload carries only the last message, so open asks come from the assistant lines of the thread's
     * rollout file. Only the tail is read, and a tail with no `[ask` costs no JSON decoding and no database access.
     *
     * @param array<mixed> $payload
     */
    public static function record_codex_asks(string $id, array $payload): void
    {
        self::quietly(static function () use ($id, $payload): void {
            if ($id === '' || strlen($id) > self::MAX_ID) {
                return;
            }

            $path = self::codex_rollout_file($payload['transcript_path'] ?? null) ?? CodexTranscriptService::rollout_path($id);
            $tail = $path === null ? false : file_get_contents($path, false, null, max(0, (int)filesize($path) - self::ASK_TAIL_BYTES));

            if ($tail === false || !str_contains($tail, '[ask')) {
                return;
            }

            $events = [];

            // A line cut by the seek fails to decode and is skipped like any malformed one.
            foreach (explode("\n", $tail) as $line) {
                $entry = str_contains($line, '[ask') ? json_decode($line, true) : null;
                $item = is_array($entry) && ($entry['type'] ?? null) === 'response_item' && is_array($entry['payload'] ?? null) ? $entry['payload'] : [];

                if (($item['type'] ?? null) !== 'message' || ($item['role'] ?? null) !== 'assistant' || !is_array($item['content'] ?? null)) {
                    continue;
                }

                $at = is_string($entry['timestamp'] ?? null) ? (int)strtotime($entry['timestamp']) : 0;

                foreach ($item['content'] as $block) {
                    if (is_array($block) && ($block['type'] ?? null) === 'output_text' && is_string($block['text'] ?? null)) {
                        array_push($events, ...self::asks_from_text($block['text'], $at));
                    }
                }
            }

            if ($events === []) {
                return;
            }

            try {
                SessionStateStore::update($id, 'asks', static function (mixed $stored) use ($events): mixed {
                    $asks = self::apply_asks(is_array($stored) ? $stored : [], $events, time());

                    return $asks === [] ? null : $asks;
                });
            } catch (\Throwable) {
                // Unlike quietly()'s own catch this logs nothing: the hook's stderr stays empty, and the record_*
                // call before it already logged the same failing database.
            }
        });
    }

    /** The payload's transcript path when it is a file inside the Codex home, else null. */
    private static function codex_rollout_file(mixed $path): ?string
    {
        $real = is_string($path) ? realpath($path) : false;
        $home = realpath(Config::home_root() . '/.codex');

        return $real !== false && $home !== false && is_file($real) && str_starts_with($real, $home . '/') ? $real : null;
    }

    /**
     * Ask and ask-done markers on whole lines outside code fences: `[ask <id> | <question> | <optA;optB>]`
     * (options optional) and `[ask-done <id>]`. A marker quoted, bulleted or inside a sentence is prose.
     *
     * @return list<array{type: string, id: string, at: int, question?: string, options?: list<string>}>
     */
    public static function asks_from_text(string $text, int $at): array
    {
        $events = [];

        foreach (self::unfenced_lines($text) as $line) {
            if (preg_match(self::ASK_LINE, $line, $m) === 1) {
                $options = array_slice(array_values(array_filter(array_map('trim', explode(';', $m[3] ?? '')), static fn (string $o): bool => $o !== '')), 0, self::MAX_ASK_OPTIONS);
                $events[] = [
                    'type' => 'ask',
                    'id' => strtolower($m[1]),
                    'question' => mb_substr($m[2], 0, self::MAX_ASK_QUESTION),
                    'options' => array_map(static fn (string $o): string => mb_substr($o, 0, self::MAX_ASK_OPTION), $options),
                    'at' => $at,
                ];
            } elseif (preg_match(self::ASK_DONE_LINE, $line, $m) === 1) {
                $events[] = ['type' => 'done', 'id' => strtolower($m[1]), 'at' => $at];
            }
        }

        return $events;
    }

    /**
     * Folds marker events into the stored ask entries, in order. A closed ask reopens only on an event after
     * its closed_at, so replaying the same rollout tail never revives it. At most MAX_ASKS entries stay:
     * closed ones go first (oldest closed_at), then the oldest open ones.
     *
     * @param list<array<string, mixed>> $stored
     * @param list<array<string, mixed>> $events
     * @return list<array<string, mixed>>
     */
    public static function apply_asks(array $stored, array $events, int $now): array
    {
        $asks = $stored;

        foreach ($events as $event) {
            $at = $event['at'] > 0 ? $event['at'] : $now;
            $index = array_search($event['id'], array_column($asks, 'id'), true);

            if ($event['type'] === 'done') {
                if ($index !== false && $asks[$index]['state'] === 'open') {
                    $asks[$index] = array_merge($asks[$index], ['state' => 'done', 'updated_at' => $at, 'closed_at' => $at]);
                }
            } elseif ($index === false) {
                $asks[] = ['id' => $event['id'], 'question' => $event['question'], 'options' => $event['options'], 'state' => 'open', 'asked_at' => $at, 'updated_at' => $at, 'closed_at' => null];
            } elseif ($asks[$index]['state'] === 'open') {
                if ($asks[$index]['question'] !== $event['question'] || $asks[$index]['options'] !== $event['options']) {
                    $asks[$index] = array_merge($asks[$index], ['question' => $event['question'], 'options' => $event['options'], 'updated_at' => $at]);
                }
            } elseif ($at > ($asks[$index]['closed_at'] ?? 0)) {
                $asks[$index] = array_merge($asks[$index], ['question' => $event['question'], 'options' => $event['options'], 'state' => 'open', 'asked_at' => $at, 'updated_at' => $at, 'closed_at' => null]);
            }
        }

        while (count($asks) > self::MAX_ASKS) {
            $drop = 0;
            $dropRank = null;

            foreach ($asks as $i => $ask) {
                $rank = $ask['state'] === 'open' ? [1, $ask['asked_at']] : [0, $ask['closed_at'] ?? 0];

                if ($dropRank === null || $rank < $dropRank) {
                    $drop = $i;
                    $dropRank = $rank;
                }
            }

            unset($asks[$drop]);
            $asks = array_values($asks);
        }

        return $asks;
    }

    /** @return list<string> the trimmed lines of $text that are neither inside a code fence nor a fence line */
    private static function unfenced_lines(string $text): array
    {
        $lines = [];
        $fenceChar = null;
        $fenceLength = 0;

        foreach (preg_split('/\r?\n/', $text) ?: [] as $line) {
            $line = trim($line);

            if ($fenceChar === null && preg_match('/^(`{3,}|~{3,})/', $line, $fence) === 1) {
                $fenceChar = $fence[1][0];
                $fenceLength = strlen($fence[1]);
            } elseif ($fenceChar !== null && preg_match('/^' . preg_quote($fenceChar, '/') . '{' . $fenceLength . ',}\s*$/', $line) === 1) {
                $fenceChar = null;
            } elseif ($fenceChar === null) {
                $lines[] = $line;
            }
        }

        return $lines;
    }

    private static function quietly(callable $work): void
    {
        ob_start();

        try {
            // A PHP warning would otherwise reach the hook's stdout.
            set_error_handler(static fn (): bool => true);

            try {
                $work();
            } finally {
                restore_error_handler();
            }
        } catch (\Throwable $e) {
            error_log('sessioneer session_state: ' . $e::class);
        } finally {
            ob_end_clean();
        }
    }

    /** @param array<string, mixed> $fields */
    private static function record(string $id, array $fields): void
    {
        if ($id === '' || strlen($id) > self::MAX_ID || $fields === []) {
            return;
        }

        SessionStateStore::merge($id, $fields);
    }

    /**
     * @param list<string> $texts assistant messages, oldest first
     * @return array<string, mixed>
     */
    private static function turn_end_fields(string $id, array $texts, string $final): array
    {
        $inventory = StatusLine::inventory($final);
        $fields = ['state' => null, 'now' => $inventory['now'], 'session_line' => $inventory['session'], 'plan_lines' => $inventory['plans']];
        $decided = [];

        foreach ($texts as $text) {
            foreach (self::unfenced_lines($text) as $line) {
                if (preg_match(self::WORK_LINE, $line, $m) === 1) {
                    $fields['goal'] = trim($m[2]);

                    if (ctype_digit($m[1])) {
                        $fields['task'] = (int)$m[1];
                    }
                } elseif (str_starts_with($line, 'Decided by default:')) {
                    unset($decided[$line]);
                    $decided[$line] = $line;
                }
            }
        }

        $fields['state'] = StatusLine::extract($final) ?: null;
        $fields['waiting_items'] = StatusLine::waiting_items($final);

        foreach (array_slice(StatusLine::lines($final), -3) as $line) {
            if (str_starts_with($line, 'Now:') && trim(substr($line, 4)) !== '') {
                $fields['now'] = trim(substr($line, 4));
            }
        }

        if ($decided !== [] && $id !== '' && strlen($id) <= self::MAX_ID) {
            // The transcript tail repeats earlier turns, so its order replaces theirs
            // instead of appending them again as newer than they are.
            $stored = SessionStateStore::read($id, 500)['decided']['value'] ?? [];
            $decided = array_values($decided);
            $fields['decided'] = array_slice(array_merge(array_values(array_diff($stored, $decided)), $decided), -self::MAX_DECIDED);
        }

        return $fields;
    }

    /**
     * @param list<array{command: string, output: string, ok: ?bool}> $calls oldest first; ok is null when unknown
     * @return array<string, mixed>
     */
    private static function tool_fields(string $id, array $calls, mixed $cwd): array
    {
        $fields = [];
        $scan = self::scan_calls($calls);

        if ($scan['commits'] !== []) {
            $fields['last_commit'] = $scan['commits'][count($scan['commits']) - 1];
        }

        if ($scan['tests'] !== []) {
            $fields['last_test'] = $scan['tests'][count($scan['tests']) - 1];
        }

        if (isset($fields['last_commit']) && $fields['last_commit']['subject'] === null) {
            $stored = SessionStateStore::read($id, 500)['last_commit']['value'] ?? null;
            $fields['last_commit']['subject'] = is_array($stored) && ($stored['sha'] ?? null) === $fields['last_commit']['sha'] && !empty($stored['subject'])
                ? $stored['subject'] : self::commit_subject($cwd, $fields['last_commit']['sha']);
        }

        return $fields;
    }

    /**
     * Every commit and recognised test run in a list of finished shell calls,
     * in call order. A commit's subject is null when only the sha was printed.
     * A call of unknown outcome counts as a test run (ok null) only with
     * $keepUnknown, and only when the test is the whole command.
     *
     * @param list<array{command: string, output: string, ok: ?bool}> $calls oldest first; ok is null when unknown
     * @return array{commits: list<array{sha: string, subject: ?string}>, tests: list<array{command: string, ok: ?bool}>}
     */
    public static function scan_calls(array $calls, bool $keepUnknown = false): array
    {
        $commits = [];
        $tests = [];

        foreach ($calls as $call) {
            $segments = self::shell_segments($call['command']);
            $onlyAnd = !array_filter($segments, static fn (array $segment): bool => trim($segment['masked']) === '' || ($segment['after'] !== '' && $segment['after'] !== '&&'));
            foreach ($segments as $segment) {
                if (preg_match(self::COMMIT_COMMAND, $segment['masked']) === 1) {
                    if (preg_match_all(self::COMMIT_OUTPUT, $call['output'], $m, PREG_SET_ORDER) > 0) {
                        $last = $m[count($m) - 1];
                        $commits[] = ['sha' => $last[1], 'subject' => trim($last[2])];
                    } elseif ($call['ok'] !== false && preg_match_all(self::RTK_COMMIT_OUTPUT, $call['output'], $m) > 0) {
                        $sha = $m[1][count($m[1]) - 1];
                        if (($commits[count($commits) - 1]['sha'] ?? null) !== $sha) {
                            $commits[] = ['sha' => $sha, 'subject' => null];
                        }
                    }
                }

                // Only the final simple command controls the observed status. A
                // failed && chain may have stopped before it reached the test.
                if (($call['ok'] !== null || ($keepUnknown && count($segments) === 1)) && (count($segments) === 1 || ($call['ok'] && $onlyAnd))
                    && ($call['ok'] || count($segments) === 1)
                    && preg_match(self::TEST_COMMAND, $segment['masked'], $m, PREG_OFFSET_CAPTURE) === 1) {
                    $offset = $m['invocation'][1];
                    $tests[] = ['command' => substr(trim(substr($segment['original'], $offset)), 0, self::MAX_COMMAND), 'ok' => $call['ok']];
                }
            }
        }

        return ['commits' => $commits, 'tests' => $tests];
    }

    /**
     * Split only unquoted shell separators, masking quoted text while retaining
     * offsets into the original command. Heredocs are deliberately unsupported.
     * @return list<array{original: string, masked: string, after: string}>
     */
    private static function shell_segments(string $command): array
    {
        $masked = $command;
        $quote = null;
        $escaped = false;
        $length = strlen($command);
        for ($i = 0; $i < $length; $i++) {
            $char = $command[$i];
            if ($escaped) {
                $masked[$i] = ' ';
                $escaped = false;
            } elseif ($char === "\\" && $quote !== "'") {
                $masked[$i] = ' ';
                $escaped = true;
            } elseif ($quote !== null) {
                $masked[$i] = ' ';
                if ($char === $quote) {
                    $quote = null;
                }
            } elseif ($char === "'" || $char === '"') {
                $masked[$i] = ' ';
                $quote = $char;
            }
        }
        if ($quote !== null || str_contains($masked, '<<') || str_contains($masked, '$(') || str_contains($masked, '`')) {
            return [];
        }
        preg_match_all('/&&|\|\||[;&|\n]/', $masked, $separators, PREG_OFFSET_CAPTURE);
        $segments = [];
        $start = 0;
        foreach ($separators[0] as [$separator, $offset]) {
            $segments[] = ['original' => substr($command, $start, $offset - $start), 'masked' => substr($masked, $start, $offset - $start), 'after' => $separator];
            $start = $offset + strlen($separator);
        }
        $segments[] = ['original' => substr($command, $start), 'masked' => substr($masked, $start), 'after' => ''];
        return $segments;
    }

    private static function commit_subject(mixed $cwd, string $sha): string
    {
        if (!is_string($cwd) || !is_dir($cwd)) {
            return '';
        }

        $process = proc_open(['git', '-C', $cwd, 'log', '-1', '--format=%s', $sha], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);

        if ($process === false) {
            return '';
        }

        $output = (string)stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return proc_close($process) === 0 ? trim($output) : '';
    }

    /**
     * Main-thread assistant texts and finished Bash calls from the last
     * TAIL_BYTES of a Claude transcript.
     *
     * @return array{0: list<string>, 1: list<array{command: string, output: string, ok: ?bool}>}
     */
    private static function read_transcript(mixed $path): array
    {
        $texts = [];
        $calls = [];
        $pending = [];

        if (!is_string($path) || !is_file($path)) {
            return [$texts, $calls];
        }

        $tail = (string)file_get_contents($path, false, null, max(0, (int)filesize($path) - self::TAIL_BYTES));

        // A line cut by the seek fails to decode and is skipped like any malformed one.
        foreach (explode("\n", $tail) as $line) {
            $entry = json_decode($line, true);

            if (!is_array($entry) || !empty($entry['isSidechain'])) {
                continue;
            }

            $type = $entry['type'] ?? null;
            $content = is_array($entry['message'] ?? null) ? ($entry['message']['content'] ?? null) : null;

            if ($type === 'assistant' && is_string($content)) {
                $texts[] = $content;
            }

            foreach (is_array($content) ? $content : [] as $block) {
                if (!is_array($block)) {
                    continue;
                }

                $kind = $block['type'] ?? null;

                if ($type === 'assistant' && $kind === 'text' && is_string($block['text'] ?? null)) {
                    $texts[] = $block['text'];
                } elseif ($type === 'assistant' && $kind === 'tool_use' && ($block['name'] ?? null) === 'Bash'
                    && is_string($block['id'] ?? null) && is_string($block['input']['command'] ?? null)) {
                    // A background call's result only says it started.
                    if (empty($block['input']['run_in_background'])) {
                        $pending[$block['id']] = $block['input']['command'];
                    }
                } elseif ($type === 'user' && $kind === 'tool_result' && is_string($block['tool_use_id'] ?? null)
                    && isset($pending[$block['tool_use_id']])) {
                    $output = $block['content'] ?? '';

                    if (is_array($output)) {
                        $output = implode("\n", array_filter(array_column($output, 'text'), 'is_string'));
                    }

                    $calls[] = [
                        'command' => $pending[$block['tool_use_id']],
                        'output' => is_string($output) ? $output : '',
                        'ok' => empty($block['is_error']),
                    ];
                    unset($pending[$block['tool_use_id']]);
                }
            }
        }

        return [$texts, $calls];
    }
}
