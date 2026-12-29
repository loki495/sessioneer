<?php

declare(strict_types=1);

/**
 * Shared by the test_inbox_*.php, test_session_summary.php and test_ui_inbox*_browser.php files (Phase 3, dashboard Inbox).
 */

require_once __DIR__ . '/assert.php';

/**
 * Runs one test group; a thrown Error or Exception (a class or method that does not exist yet, a refused call)
 * is one failure for the group instead of ending the whole file, so every other group still reports.
 */
function inbox_group(string $title, callable $body): void
{
    echo $title . "\n";

    try {
        $body();
    } catch (\Throwable $e) {
        assert_true(false, "{$title}: group stopped by " . get_class($e) . ': ' . substr($e->getMessage(), 0, 160));
    }
}

/** Sorted copy, for comparing lists whose order the Contract does not pin. @param array<int, mixed> $list @return array<int, mixed> */
function inbox_sorted(array $list): array
{
    sort($list);

    return $list;
}

/**
 * A headless Claude session the host agent lists for real: a sidecar, a status row and, when $turns is given, a
 * transcript under the isolated HOME_ROOT. No process is started; the manager socket does not exist.
 * $turns is a list of [role, text] with role user or assistant; the newest turn is the row's last_message.
 *
 * @param list<array{0:string,1:string}> $turns
 * @param array<string, mixed> $status fields for SessionStatusStore::update_status()
 * @param array<string, mixed> $sidecar extra sidecar keys
 */
function inbox_make_session(string $root, string $name, ?string $conversation, array $turns = [['user', 'Fix the bug'], ['assistant', 'Sure, on it.']], array $status = ['status' => 'idle'], array $sidecar = []): void
{
    $workdir = $root . '/work/' . ($sidecar['dir'] ?? 'alpha');
    unset($sidecar['dir']);
    @mkdir($workdir, 0700, true);

    if ($conversation !== null && $turns !== []) {
        $dir = $root . '/home/.claude/projects/-inbox-' . substr(md5($workdir), 0, 8);
        @mkdir($dir, 0700, true);
        $lines = [];

        foreach ($turns as $i => [$role, $text]) {
            $content = $role === 'user' ? $text : [['type' => 'text', 'text' => $text]];
            $lines[] = json_encode(['type' => $role, 'uuid' => "u{$i}", 'timestamp' => sprintf('2026-01-01T00:%02d:00Z', $i % 60), 'cwd' => $workdir, 'message' => ['role' => $role, 'content' => $content]]);
        }

        file_put_contents("{$dir}/{$conversation}.jsonl", implode("\n", $lines) . "\n");
    }

    \HostAgent\Stores\SidecarStore::write_sidecar($name, $sidecar + [
        'workdir' => $workdir, 'spawned_at' => time(), 'agent_session_id' => $conversation, 'spawned_by_app' => true,
        'agent' => 'claude', 'runtime' => 'headless', 'title' => null, 'profile' => null,
    ]);
    \HostAgent\Stores\SessionStatusStore::update_status($name, $status);
}

/** The `blocked` status payload of a pending permission prompt, as the hooks and the manager write it. @return array<string, mixed> */
function inbox_prompt(string $requestId = 'req-1', string $question = 'Do you want to proceed?', array $labels = ['Yes', 'No']): array
{
    $options = [];

    foreach ($labels as $i => $label) {
        $options[] = ['number' => $i + 1, 'label' => $label];
    }

    return [
        'tool_name' => 'Bash', 'question' => $question, 'context' => 'rm /tmp/x', 'options' => $options, 'multi_question' => false,
        'is_folder_trust' => false, 'tool_input' => ['command' => 'rm /tmp/x'], 'request_id' => $requestId,
    ];
}

/** The host `list` rows by session name. @return array<string, array<string, mixed>> */
function inbox_listed(): array
{
    $by = [];

    foreach (dispatch_action(['action' => 'list'])['sessions'] ?? [] as $row) {
        $by[(string)$row['name']] = $row;
    }

    return $by;
}

/**
 * A complete `list` row for the web and browser tests, shaped as the host's list reply is after Phase 3 (Contract 1):
 * the old keys plus `record`, `seen` and `inbox`. $bucket is one of needs_prompt (a pending permission prompt),
 * needs_run, needs_review, needs_decide (a "Waiting on Andres to run:/to review:/to decide:" status line), running,
 * problem, waiting, your_move, idle. The old needs_you (= needs_prompt) and needs_you_status (= needs_decide through the
 * legacy "Waiting on Andres:" phrase) stay as aliases for the UI tests. $over may hold:
 * project (label, default alpha), since, activity, and any row key (replaced as given; `record` and `inbox` are merged).
 *
 * @param array<string, mixed> $over
 * @return array<string, mixed>
 */
function inbox_ui_row(string $name, string $bucket, array $over = []): array
{
    $now = time();
    $label = (string)($over['project'] ?? 'alpha');
    $activity = (int)($over['activity'] ?? $now - 300);
    $since = $over['since'] ?? null;
    $inbox = (array)($over['inbox'] ?? []);
    $record = (array)($over['record'] ?? []);
    unset($over['project'], $over['since'], $over['inbox'], $over['record']);

    $row = [
        'name' => $name, 'agent' => 'claude', 'agent_label' => 'Claude Code', 'agent_session_id' => "conv-{$name}", 'profile' => null,
        'runtime' => 'headless', 'activity' => $activity, 'attached' => false, 'pid' => null, 'workdir' => '/home/user/www/' . $label,
        'spawned_by_app' => true, 'kind' => 'user', 'parent_session_id' => null, 'title' => "Title {$name}", 'status' => 'idle',
        'working' => false, 'blocked_reason' => null, 'resume_hint' => null, 'prompt_context' => null, 'prompt_options' => [],
        'prompt_request_id' => null, 'prompt_is_folder_trust' => false, 'prompt_multi_question' => false, 'prompt_questions' => null,
        'current_mode' => 'manual', 'current_model' => 'sonnet', 'model_labels' => ['sonnet' => 'Sonnet 5.5'], 'current_effort' => 'high',
        'last_turn_error' => null, 'quota_exhausted' => null, 'pending_wake' => null, 'launched_by' => null, 'waiting_on' => [],
        'starred' => false, 'writable' => true, 'tags' => [], 'offer' => null,
        'last_message' => ['role' => 'assistant', 'timestamp' => '2026-01-01T12:05:00Z', 'blocks' => [['kind' => 'text', 'text' => "Preview text of {$name}."]], 'line' => 7],
    ];
    $waitPhrases = ['needs_run' => 'Waiting on Andres to run: pick a name', 'needs_review' => 'Waiting on Andres to review: pick a name', 'needs_decide' => 'Waiting on Andres to decide: pick a name', 'needs_you_status' => 'Waiting on Andres: pick a name'];
    $bucketKey = ['needs_you' => 'needs_prompt', 'needs_you_status' => 'needs_decide'][$bucket] ?? $bucket;
    $isWait = isset($waitPhrases[$bucket]);
    $stateAt = $since ?? $now - 600;

    switch ($bucket) {
        case 'needs_you':
        case 'needs_prompt':
            $row['status'] = 'blocked';
            $row['blocked_reason'] = 'Do you want to proceed?';
            $row['prompt_context'] = "Bash command\n\n  ls /tmp";
            $row['prompt_options'] = [['number' => 1, 'label' => 'Yes'], ['number' => 2, 'label' => 'No']];
            $row['prompt_request_id'] = "req-{$name}";
            break;
        case 'needs_run':
        case 'needs_review':
        case 'needs_decide':
        case 'needs_you_status':
            $record['state'] = $record['state'] ?? ['value' => $waitPhrases[$bucket], 'at' => $stateAt];
            break;
        case 'running':
            $row['status'] = 'working';
            $row['working'] = true;
            break;
        case 'problem':
            $row['last_turn_error'] = 'Prompt not sent: held by a hook';
            break;
        case 'waiting':
            $row['pending_wake'] = ['count' => 1, 'next_at' => $now + 3600, 'next_at_local' => '2026-01-01 13:00'];
            break;
        case 'your_move':
            $record['state'] = $record['state'] ?? ['value' => 'All planned work is done.', 'at' => $activity - 100];
            break;
    }

    $row = $over + $row;
    $row['record'] = $record;
    $row['seen'] = $over['seen'] ?? null;
    $row['inbox'] = $inbox + [
        'bucket' => $bucketKey, 'since' => $since ?? ($isWait ? ($record['state']['at'] ?? $stateAt) : ($bucketKey === 'needs_prompt' ? $now - 600 : $activity)),
        'blocks' => 0, 'project' => ['key' => strtolower($label), 'label' => $label], 'unread' => false, 'changes' => [],
    ];

    return $row;
}

/**
 * The web server and the fake host agent the web and browser tests run against. Returns the handles plus `state()`, `log()`
 * and `stop()` closures. State is written to $scratch/state.json; the agent logs every request to $scratch/agent.log.
 *
 * @param array<string, mixed> $state initial state, see tests/fixtures/inbox_agent.php
 * @param bool $withAgent false: the web server's agent socket has nobody listening (the host agent is down)
 * @return array<string, mixed>
 */
function inbox_start_stack(string $scratch, array $state = [], bool $withAgent = true): array
{
    require_once __DIR__ . '/harness.php';
    require_once __DIR__ . '/free_port.php';

    @mkdir($scratch, 0700, true);
    $statePath = $scratch . '/state.json';
    $logPath = $scratch . '/agent.log';
    $write = static function (array $new) use ($statePath, $logPath): void {
        $temporary = $statePath . '.tmp';
        file_put_contents($temporary, json_encode($new + ['log' => $logPath]));
        rename($temporary, $statePath);
        @unlink($statePath . '.counters');
        @unlink($statePath . '.away');
        @unlink($statePath . '.dismissed');
    };
    $write($state);
    putenv('INBOX_AGENT_STATE=' . $statePath);
    $socket = $scratch . '/agent.sock';
    $harness = $withAgent ? start_harness(['php', dirname(__DIR__) . '/fixtures/inbox_agent.php'], $socket) : null;
    $port = test_free_port();
    $server = proc_open(
        ['php', '-d', 'session.save_path=' . $scratch, '-S', "127.0.0.1:{$port}", '-t', dirname(__DIR__, 2) . '/public', dirname(__DIR__, 2) . '/public/index.php'],
        [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', $scratch . '/server.log', 'w']],
        $pipes,
        null,
        array_merge(getenv(), ['SESSIONEER_AGENT_SOCKET' => $socket])
    );

    if (!is_resource($server)) {
        fwrite(STDERR, "inbox stack: cannot start php -S\n");
        exit(1);
    }

    fclose($pipes[0]);
    $deadline = microtime(true) + 3.0;

    do {
        $c = @fsockopen('127.0.0.1', $port, $errno, $error, 0.2);

        if (is_resource($c)) {
            fclose($c);
            break;
        }

        usleep(50000);
    } while (microtime(true) < $deadline);

    return [
        'base' => "http://127.0.0.1:{$port}", 'port' => $port, 'socket' => $socket, 'scratch' => $scratch, 'log_path' => $logPath,
        'state' => static function (array $new) use ($write): void {
            $write($new);
        },
        'log' => static fn (): array => inbox_requests($logPath),
        'clear_log' => static function () use ($logPath): void {
            @unlink($logPath);
        },
        'stop' => static function () use ($server, $harness, $socket, $scratch): void {
            if (is_resource($server)) {
                proc_terminate($server);
                proc_close($server);
            }

            if ($harness !== null) {
                stop_harness($harness, $socket);
            }

            exec('rm -rf ' . escapeshellarg($scratch));
        },
    ];
}

/**
 * Every request the fake agent logged, oldest first, optionally only one action (and one session).
 *
 * @return list<array<string, mixed>> the decoded `request` objects, each with a `_t` time key
 */
function inbox_requests(string $logPath, ?string $action = null, ?string $session = null): array
{
    $out = [];

    foreach (@file($logPath, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        $entry = json_decode($line, true);
        $request = is_array($entry['request'] ?? null) ? $entry['request'] : null;

        if ($request === null || ($action !== null && ($request['action'] ?? null) !== $action) || ($session !== null && ($request['session'] ?? null) !== $session)) {
            continue;
        }

        $out[] = $request + ['_t' => $entry['t'] ?? 0];
    }

    return $out;
}

/**
 * A `file://` stream wrapper that only counts how often a transcript (`*.jsonl`) is opened and passes everything else to
 * the real file wrapper. In-process only: it sees PHP file functions, not SQLite and not child processes.
 */
final class InboxOpenLog
{
    /** @var list<string> */
    public static array $opens = [];
    /** @var resource|null */
    public $context;
    /** @var resource|false|null */
    private $handle;
    /** @var resource|false|null */
    private $dir;

    /** Runs $native against the real wrapper, then puts this one back. */
    private static function native(callable $native): mixed
    {
        stream_wrapper_restore('file');

        try {
            return $native();
        } finally {
            stream_wrapper_unregister('file');
            stream_wrapper_register('file', self::class);
        }
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool
    {
        if (str_ends_with($path, '.jsonl')) {
            self::$opens[] = $mode . ' ' . basename($path);
        }

        $this->handle = self::native(static fn (): mixed => @fopen($path, $mode));

        return $this->handle !== false;
    }

    public function stream_read(int $count): string|false { return fread($this->handle, $count); }
    public function stream_write(string $data): int|false { return fwrite($this->handle, $data); }
    public function stream_eof(): bool { return feof($this->handle); }
    public function stream_tell(): int|false { return ftell($this->handle); }
    public function stream_seek(int $offset, int $whence): bool { return fseek($this->handle, $offset, $whence) === 0; }
    public function stream_close(): void { fclose($this->handle); }
    public function stream_flush(): bool { return fflush($this->handle); }
    public function stream_stat(): array|false { return fstat($this->handle); }
    public function stream_lock(int $operation): bool { return flock($this->handle, $operation); }
    public function stream_truncate(int $size): bool { return ftruncate($this->handle, $size); }
    public function stream_set_option(int $option, int $arg1, ?int $arg2): bool { return false; }

    public function url_stat(string $path, int $flags): array|false
    {
        return self::native(static fn (): mixed => ($flags & STREAM_URL_STAT_QUIET) !== 0 ? @stat($path) : stat($path));
    }

    public function unlink(string $path): bool { return self::native(static fn (): bool => unlink($path)); }
    public function mkdir(string $path, int $mode, int $options): bool { return self::native(static fn (): bool => mkdir($path, $mode, ($options & STREAM_MKDIR_RECURSIVE) !== 0)); }
    public function rmdir(string $path, int $options): bool { return self::native(static fn (): bool => rmdir($path)); }
    public function rename(string $from, string $to): bool { return self::native(static fn (): bool => rename($from, $to)); }

    public function dir_opendir(string $path, int $options): bool
    {
        $this->dir = self::native(static fn (): mixed => opendir($path));

        return $this->dir !== false;
    }

    public function dir_readdir(): string|false { return readdir($this->dir); }
    public function dir_closedir(): bool { closedir($this->dir); return true; }
    public function dir_rewinddir(): bool { rewinddir($this->dir); return true; }
}

/**
 * How many times a transcript file was opened while $body ran. Run the code once before measuring it, so classes it
 * autoloads are not loaded through the wrapper.
 */
function inbox_transcript_opens(callable $body): int
{
    InboxOpenLog::$opens = [];
    stream_wrapper_unregister('file');
    stream_wrapper_register('file', InboxOpenLog::class);

    try {
        $body();
    } finally {
        stream_wrapper_restore('file');
    }

    return count(InboxOpenLog::$opens);
}
