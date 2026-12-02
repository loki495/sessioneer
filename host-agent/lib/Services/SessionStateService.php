<?php

declare(strict_types=1);

namespace HostAgent\Services;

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
        });
    }

    /** @param array<mixed> $payload */
    public static function record_codex_stop(string $id, array $payload): void
    {
        self::quietly(static function () use ($id, $payload): void {
            $final = is_string($payload['last_assistant_message'] ?? null) ? $payload['last_assistant_message'] : '';
            self::record($id, self::turn_end_fields($id, [$final], $final));
        });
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
        $fields = ['state' => null, 'now' => null];
        $decided = [];

        foreach ($texts as $text) {
            $fenceChar = null;
            $fenceLength = 0;

            foreach (preg_split('/\r?\n/', $text) ?: [] as $line) {
                $line = trim($line);

                if ($fenceChar === null && preg_match('/^(`{3,}|~{3,})/', $line, $fence) === 1) {
                    $fenceChar = $fence[1][0];
                    $fenceLength = strlen($fence[1]);
                } elseif ($fenceChar !== null && preg_match('/^' . preg_quote($fenceChar, '/') . '{' . $fenceLength . ',}\s*$/', $line) === 1) {
                    $fenceChar = null;
                } elseif ($fenceChar === null && preg_match(self::WORK_LINE, $line, $m) === 1) {
                    $fields['goal'] = trim($m[2]);

                    if (ctype_digit($m[1])) {
                        $fields['task'] = (int)$m[1];
                    }
                } elseif ($fenceChar === null && str_starts_with($line, 'Decided by default:')) {
                    unset($decided[$line]);
                    $decided[$line] = $line;
                }
            }
        }

        $lines = array_values(array_filter(array_map('trim', preg_split('/\r?\n/', $final) ?: []), static fn (string $l): bool => $l !== ''));

        foreach (array_slice($lines, -3) as $line) {
            if (preg_match(ParentNotifyService::STATUS_LINE, $line) === 1) {
                $fields['state'] = $line;
            }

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

        foreach ($calls as $call) {
            $segments = self::shell_segments($call['command']);
            $onlyAnd = !array_filter($segments, static fn (array $segment): bool => trim($segment['masked']) === '' || ($segment['after'] !== '' && $segment['after'] !== '&&'));
            foreach ($segments as $segment) {
                if (preg_match(self::COMMIT_COMMAND, $segment['masked']) === 1) {
                    if (preg_match_all(self::COMMIT_OUTPUT, $call['output'], $m, PREG_SET_ORDER) > 0) {
                        $last = $m[count($m) - 1];
                        $fields['last_commit'] = ['sha' => $last[1], 'subject' => trim($last[2])];
                    } elseif ($call['ok'] !== false && preg_match_all(self::RTK_COMMIT_OUTPUT, $call['output'], $m) > 0) {
                        $sha = $m[1][count($m[1]) - 1];
                        if (($fields['last_commit']['sha'] ?? null) !== $sha) {
                            $fields['last_commit'] = ['sha' => $sha, 'subject' => null];
                        }
                    }
                }

                // Only the final simple command controls the observed status. A
                // failed && chain may have stopped before it reached the test.
                if ($call['ok'] !== null && (count($segments) === 1 || ($call['ok'] && $onlyAnd))
                    && ($call['ok'] || count($segments) === 1)
                    && preg_match(self::TEST_COMMAND, $segment['masked'], $m, PREG_OFFSET_CAPTURE) === 1) {
                    $offset = $m['invocation'][1];
                    $fields['last_test'] = ['command' => substr(trim(substr($segment['original'], $offset)), 0, self::MAX_COMMAND), 'ok' => $call['ok']];
                }
            }
        }

        if (isset($fields['last_commit']) && $fields['last_commit']['subject'] === null) {
            $stored = SessionStateStore::read($id, 500)['last_commit']['value'] ?? null;
            $fields['last_commit']['subject'] = is_array($stored) && ($stored['sha'] ?? null) === $fields['last_commit']['sha'] && !empty($stored['subject'])
                ? $stored['subject'] : self::commit_subject($cwd, $fields['last_commit']['sha']);
        }

        return $fields;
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
