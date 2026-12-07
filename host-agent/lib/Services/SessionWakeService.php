<?php

declare(strict_types=1);

namespace HostAgent\Services;

use HostAgent\Agents\AgentRegistry;
use HostAgent\Stores\SessionStatusStore;
use HostAgent\Stores\SidecarStore;

/**
 * Schedules a one-shot "wake this session with a prompt" as an `at` job.
 *
 * The job runs `bin/sessioneer --resume <conversation id> "<prompt>"`, which sends the prompt to the
 * session when it is live and resumes it when it is archived. `at` copies the scheduling shell's whole
 * environment, and a session-spawned variable would make Sessioneer treat the job as that session, so
 * the command starts under `env -i` with only HOME, PATH and the agent socket override.
 */
final class SessionWakeService
{
    public const MAX_AHEAD_SECONDS = 30 * 86400;
    public const MAX_PROMPT_CHARS = 30000;
    private const MAX_INSPECTED = 200;
    private const OVERDUE_AFTER_SECONDS = 60;
    private const PREVIEW_CHARS = 160;
    // The continuation prompts PromptBuilder writes; the only ones a fresh-start job is recognised by.
    private const START_PROMPT = '/^Continue (?:from the handoff in Dibs task|Dibs plan) [0-9]+[ .]/';
    private const CHIP_CACHE_TTL_DEFAULT = 15;
    private static bool $scheduleLockHeld = false;
    // One single-quoted shell word, the exact inverse of escapeshellarg().
    private const QUOTED = "/\\G'([^']*(?:'\\\\''[^']*)*)'/";

    /**
     * @return array{ok:bool, message:string, job?:int, at?:int}
     */
    public static function schedule(string $name, int $when, string $prompt, ?int $now = null): array
    {
        $now ??= time();
        $prompt = trim($prompt);
        $refusal = self::refuse_prompt_or_time($prompt, $when, $now);

        if ($refusal !== null) {
            return ['ok' => false, 'message' => $refusal];
        }

        return self::with_schedule_lock(static fn (): array => self::schedule_unlocked($name, $when, $prompt));
    }

    /** @return array{ok:bool, message:string, job?:int, at?:int} */
    private static function schedule_unlocked(string $name, int $when, string $prompt): array
    {

        $sidecar = SidecarStore::read_sidecar($name);
        $agentSessionId = is_string($sidecar['agent_session_id'] ?? null) ? $sidecar['agent_session_id'] : '';

        if ($sidecar === null || $agentSessionId === '') {
            return ['ok' => false, 'message' => 'This session has no conversation yet, so there is nothing to wake'];
        }

        $script = self::script(
            (string)($sidecar['agent'] ?? 'claude'),
            $agentSessionId,
            is_string($sidecar['workdir'] ?? null) ? $sidecar['workdir'] : '',
            is_string($sidecar['profile'] ?? null) ? $sidecar['profile'] : '',
            $prompt
        );

        return self::create_job($when, $script);
    }

    /**
     * Idempotently schedule a message for the conversation that was checked by the caller.
     *
     * @return array{ok:bool, message:string, job?:int, at?:int, existing?:bool}
     */
    public static function schedule_once(string $name, string $expectedConversation, int $when, string $prompt, ?int $now = null, ?string $expectedAgent = null, ?string $expectedProfile = null): array
    {
        $usesRealClock = $now === null;
        $now ??= time();
        $prompt = trim($prompt);
        $refusal = self::refuse_prompt_or_time($prompt, $when, $now);
        if ($refusal !== null) {
            return ['ok' => false, 'message' => $refusal];
        }
        if ($expectedConversation === '') {
            return ['ok' => false, 'message' => 'A checked conversation is required'];
        }
        if (($expectedAgent === null) !== ($expectedProfile === null) || $expectedAgent === '' || $expectedProfile === '') {
            return ['ok' => false, 'message' => 'Both checked account fields are required'];
        }

        $at = intdiv($when, 60) * 60;
        if (self::ambiguous_local_minute($at)) {
            return ['ok' => false, 'message' => 'This local time occurs twice during a clock change; choose another minute'];
        }
        return self::with_schedule_lock(static function () use ($name, $expectedConversation, $at, $when, $prompt, $now, $usesRealClock, $expectedAgent, $expectedProfile): array {
            // A long wait for the lock can put a previously future minute in the past.
            $refusal = self::refuse_prompt_or_time($prompt, $when, $usesRealClock ? time() : $now);
            if ($refusal !== null) {
                return ['ok' => false, 'message' => $refusal];
            }
            $sidecar = SidecarStore::read_sidecar($name);
            if (!is_array($sidecar) || ($sidecar['agent_session_id'] ?? null) !== $expectedConversation) {
                return ['ok' => false, 'message' => 'The session conversation changed or is no longer available'];
            }

            $agent = is_string($sidecar['agent'] ?? null) && $sidecar['agent'] !== '' ? $sidecar['agent'] : 'claude';
            $profile = $agent === 'claude'
                ? (is_string($sidecar['profile'] ?? null) && $sidecar['profile'] !== '' ? $sidecar['profile'] : 'personal')
                : 'default';
            if ($expectedAgent !== null && ($agent !== $expectedAgent || $profile !== $expectedProfile)) {
                return ['ok' => false, 'message' => 'The session account changed; check its quota reset again'];
            }
            $pending = self::find_pending(['agent' => $agent, 'agent_session_id' => $expectedConversation, 'prompt' => $prompt], $at, true, $profile);
            if (!$pending['ok']) {
                return ['ok' => false, 'message' => $pending['message'] ?? 'Could not inspect the at queue'];
            }
            if (isset($pending['job'])) {
                return ['ok' => true, 'message' => 'Wake-up already scheduled', 'job' => $pending['job'], 'at' => $at, 'existing' => true];
            }

            $refusal = self::refuse_prompt_or_time($prompt, $when, $usesRealClock ? time() : $now);
            if ($refusal !== null) {
                return ['ok' => false, 'message' => $refusal];
            }

            // Use the identity already checked above, not a second sidecar read:
            // a concurrent session replacement must never redirect this wake.
            $script = self::script(
                $agent,
                $expectedConversation,
                is_string($sidecar['workdir'] ?? null) ? $sidecar['workdir'] : '',
                is_string($sidecar['profile'] ?? null) ? $sidecar['profile'] : '',
                $prompt
            );
            return self::create_job($at, $script, true) + ['existing' => false];
        });
    }

    /**
     * Serialize all Sessioneer wake and reset scheduling. Nested calls in the same
     * request reuse the held lock so reset scheduling can call schedule safely.
     *
     * @param callable():array<string,mixed> $step
     * @return array<string,mixed>
     */
    public static function with_schedule_lock(callable $step): array
    {
        if (self::$scheduleLockHeld) {
            return $step();
        }
        $dir = Config::cache_dir();
        is_dir($dir) || @mkdir($dir, 0700, true);
        $handle = @fopen($dir . '/reset-schedule.lock', 'c');
        if ($handle === false) {
            return ['ok' => false, 'message' => 'Could not take the scheduling lock in ' . $dir];
        }
        if (!flock($handle, LOCK_EX)) {
            fclose($handle);
            return ['ok' => false, 'message' => 'Could not take the scheduling lock in ' . $dir];
        }
        self::$scheduleLockHeld = true;
        try {
            return $step();
        } finally {
            self::$scheduleLockHeld = false;
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /** `at -t` accepts wall time without an offset, so repeated clock minutes are ambiguous. */
    private static function ambiguous_local_minute(int $at): bool
    {
        $zone = new \DateTimeZone(self::system_timezone());
        $transitions = $zone->getTransitions($at - 172800, $at + 172800);
        if (!$transitions || count($transitions) < 2) {
            return false;
        }
        $previousOffset = $transitions[0]['offset'];
        foreach (array_slice($transitions, 1) as $transition) {
            $offset = $transition['offset'];
            $repeated = $previousOffset - $offset;
            $changeAt = $transition['ts'];
            if ($repeated > 0 && $at >= $changeAt - $repeated && $at < $changeAt + $repeated) {
                return true;
            }
            $previousOffset = $offset;
        }
        return false;
    }

    /**
     * A one-shot fresh session of `$agent` (under `$profile` when given) that starts with `$prompt`, for a
     * continuation that has no live conversation to wake. The job is the `--agent A [--workdir W] [--profile P]
     * PROMPT` command start_script() emits; list() and cancel() recognise it by that shape.
     *
     * @return array{ok:bool, message:string, job?:int, at?:int}
     */
    public static function schedule_start(string $agent, string $profile, string $workdir, string $prompt, int $when, ?int $now = null): array
    {
        $now ??= time();
        $prompt = trim($prompt);
        $refusal = self::refuse_prompt_or_time($prompt, $when, $now);

        if ($refusal !== null) {
            return ['ok' => false, 'message' => $refusal];
        }

        return self::with_schedule_lock(static fn (): array => self::create_job($when, self::start_script($agent, $workdir, $profile, $prompt)));
    }

    private static function refuse_prompt_or_time(string $prompt, int $when, int $now): ?string
    {
        if ($prompt === '') {
            return 'Write the prompt to send';
        }

        if (mb_strlen($prompt) > self::MAX_PROMPT_CHARS) {
            return 'The prompt is longer than ' . self::MAX_PROMPT_CHARS . ' characters';
        }

        // `at` has one-minute resolution, so any later minute is schedulable, seconds included.
        if (intdiv($when, 60) <= intdiv($now, 60)) {
            return 'Pick a time in a later minute than now';
        }

        return $when > $now + self::MAX_AHEAD_SECONDS ? 'Pick a time within the next 30 days' : null;
    }

    /** @return array{ok:bool, message:string, job?:int, at?:int} */
    private static function create_job(int $when, string $script, bool $conservative = false): array
    {
        $local = (new \DateTimeImmutable('@' . $when))->setTimezone(new \DateTimeZone(self::system_timezone()));
        $result = self::at(['-t', $local->format('YmdHi')], $script . "\n");
        $output = $result['stdout'] . "\n" . $result['stderr'];

        if ($result['exit'] !== 0) {
            if ($conservative) {
                // A program can create a job before failing; its exit code alone
                // does not prove that the request had no effect.
                self::forget_chip_cache();
                return ['ok' => false, 'unknown' => true, 'noReply' => true, 'message' => 'The job may have been scheduled. Check scheduled wake-ups before retrying.'];
            }
            return ['ok' => false, 'message' => 'Could not schedule the job: ' . (trim($result['stderr']) !== '' ? trim($result['stderr']) : 'at failed')];
        }

        if (!preg_match('/^job (\d+) at /m', $output, $m)) {
            self::forget_chip_cache();
            return ['ok' => false, 'unknown' => true, 'noReply' => true, 'message' => 'The job may have been scheduled, but its ID was not returned. Check scheduled wake-ups.'];
        }

        self::forget_chip_cache();

        return [
            'ok' => true,
            'job' => (int)$m[1],
            'at' => $when,
            'message' => 'Wake-up scheduled for ' . $local->format('Y-m-d H:i T') . ' (at job ' . $m[1] . ')',
        ];
    }

    /**
     * Whether `at` can take a job: `at -l` answers and the check command (config SESSIONEER_ATD_CHECK_CMD,
     * default `systemctl is-active --quiet atd`) exits 0. `at -l` succeeds without the atd daemon running, so
     * it alone would let a job sit in the queue forever.
     *
     * @return array{ok:bool, message:string}
     */
    public static function atd_health(): array
    {
        $queue = self::at(['-l']);

        if ($queue['exit'] !== 0) {
            return ['ok' => false, 'message' => 'The at queue (atq) cannot be read: ' . ($queue['exit'] === -1 ? 'the at command is not available' : self::first_line($queue['stderr']))];
        }

        $command = Config::sessioneer_config('SESSIONEER_ATD_CHECK_CMD', 'systemctl is-active --quiet atd');
        set_error_handler(static fn (): bool => true);

        try {
            $check = ProcessRunner::run_process(['sh', '-c', $command]);
        } finally {
            restore_error_handler();
        }

        if ($check['exit'] !== 0) {
            return ['ok' => false, 'message' => "The atd service is not running (check command: {$command})"];
        }

        return ['ok' => true, 'message' => 'atd is running'];
    }

    /**
     * The pending (not running) job at exactly `$at` whose parsed fields equal every key of `$expect`, or null.
     * Only this checkout's wake and fresh-start jobs can match. When an account
     * profile is supplied, compare normalized account names (a blank Claude
     * profile is personal; non-Claude agents use default).
     *
     * @param array<string, string|null> $expect keys of a parsed job: agent, agent_session_id, workdir, profile, prompt
     * @return array{ok:bool, message?:string, job?:int|null}
     */
    public static function find_pending(array $expect, int $at, bool $strict = false, ?string $accountProfile = null): array
    {
        $queue = self::read_queue($strict);

        if (!isset($queue['rows'])) {
            return $queue;
        }

        foreach ($queue['rows'] as $row) {
            if ($row['at'] !== $at || $row['queue'] === '=') {
                continue;
            }

            $body = self::at(['-c', (string)$row['job']]);
            if ($strict && $body['exit'] !== 0) {
                return ['ok' => false, 'message' => 'Could not inspect at job ' . $row['job']];
            }
            $parsed = $body['exit'] === 0 ? self::parse_any($body['stdout']) : null;

            if ($parsed !== null && array_intersect_key($parsed, $expect) === $expect) {
                $profile = $parsed['agent'] === 'claude' ? ($parsed['profile'] ?: 'personal') : 'default';
                if ($accountProfile === null || $profile === $accountProfile) {
                    return ['ok' => true, 'job' => $row['job']];
                }
            }
        }

        return ['ok' => true, 'job' => null];
    }

    /**
     * The machine's own time zone, which is the one `at` reads its time in. PHP's default is UTC unless
     * php.ini says otherwise, so `date()` would be hours off.
     */
    public static function system_timezone(): string
    {
        $tz = getenv('TZ');

        if ($tz !== false && $tz !== '' && @timezone_open(ltrim($tz, ':')) !== false) {
            return ltrim($tz, ':');
        }

        $link = @readlink('/etc/localtime');

        if ($link !== false && preg_match('#zoneinfo/(.+)$#', $link, $m) && @timezone_open($m[1]) !== false) {
            return $m[1];
        }

        return 'UTC';
    }

    /** The path script() embeds as the command, so a job is recognised as this checkout's. */
    public static function bin_path(): string
    {
        return dirname(__DIR__, 3) . '/bin/sessioneer';
    }

    /**
     * Sessioneer wake jobs in the `at` queue, soonest first. Only the 200 earliest queue rows are
     * inspected; `truncated` is set (and absent otherwise) when there were more.
     *
     * @return array{ok:bool, message?:string, wakes?:list<array<string,mixed>>, truncated?:bool}
     */
    public static function list(?string $agentSessionId = null, bool $includePrompt = false, ?int $now = null): array
    {
        $now ??= time();
        $queue = self::read_queue();

        if (!isset($queue['rows'])) {
            return $queue;
        }

        $rows = $queue['rows'];
        usort($rows, static fn (array $a, array $b): int => [$a['at'], $a['job']] <=> [$b['at'], $b['job']]);
        $truncated = count($rows) > self::MAX_INSPECTED;
        $wakes = [];

        foreach (array_slice($rows, 0, self::MAX_INSPECTED) as $row) {
            $body = self::at(['-c', (string)$row['job']]);
            $parsed = $body['exit'] === 0 ? self::parse_any($body['stdout']) : null;

            if ($parsed === null || ($agentSessionId !== null && $parsed['agent_session_id'] !== $agentSessionId)) {
                continue;
            }

            $wakes[] = self::wake_from($row, $parsed, $now, $includePrompt);
        }

        return ['ok' => true, 'wakes' => $wakes] + ($truncated ? ['truncated' => true] : []);
    }

    /** @return array{ok:bool, message?:string, gone?:bool, wake?:array<string,mixed>} */
    public static function show(int $job): array
    {
        $found = self::find($job);

        return isset($found['wake']) ? ['ok' => true, 'wake' => $found['wake']] : $found;
    }

    /** @return array{ok:bool, message:string, job?:int, name?:string, gone?:bool} */
    public static function cancel(int $job): array
    {
        $found = self::find($job);

        if (!isset($found['wake'])) {
            return $found;
        }

        $wake = $found['wake'];

        if ($wake['state'] === 'running') {
            return ['ok' => false, 'message' => "Wake-up {$job} is already running"];
        }

        $removed = self::at(['-r', (string)$job]);

        if ($removed['exit'] !== 0) {
            return ['ok' => false, 'message' => "Could not cancel wake-up {$job}: " . self::first_line($removed['stderr'])];
        }

        self::forget_chip_cache();

        return ['ok' => true, 'job' => $job, 'name' => (string)($wake['session'] ?? ''), 'message' => "Cancelled wake-up {$job} ({$wake['at_local']})"];
    }

    /**
     * Changes a pending wake-up's time and prompt, keeping its agent, conversation, folder and account. `at`
     * cannot change a job, so the replacement is queued first and the old job removed second: a failure never
     * leaves the wake-up lost. When the old one cannot be removed (it just ran), the replacement is withdrawn.
     *
     * @return array{ok:bool, message:string, job?:int, at?:int, name?:string, gone?:bool}
     */
    public static function edit(int $job, int $when, string $prompt, ?int $now = null): array
    {
        $found = self::find($job);

        if (!isset($found['wake'])) {
            return ['ok' => false, 'message' => (string)($found['message'] ?? '')] + (isset($found['gone']) ? ['gone' => true] : []);
        }

        $wake = $found['wake'];
        $prompt = trim($prompt);

        if ($wake['state'] === 'running') {
            return ['ok' => false, 'message' => "Wake-up {$job} is already running"];
        }

        $refusal = self::refuse_prompt_or_time($prompt, $when, $now ?? time());
        $isStart = $wake['agent_session_id'] === '';

        if ($refusal === null && $isStart && preg_match(self::START_PROMPT, $prompt) !== 1) {
            $refusal = 'This wake-up starts a new session: keep the opening "Continue from the handoff in Dibs task N" or "Continue Dibs plan N"';
        }

        if ($refusal !== null) {
            return ['ok' => false, 'message' => $refusal];
        }

        $workdir = (string)($wake['workdir'] ?? '');
        $profile = (string)($wake['profile'] ?? '');
        $created = self::create_job($when, $isStart
            ? self::start_script($wake['agent'], $workdir, $profile, $prompt)
            : self::script($wake['agent'], $wake['agent_session_id'], $workdir, $profile, $prompt));

        if (!$created['ok']) {
            return $created;
        }

        $removed = self::at(['-r', (string)$job]);

        if ($removed['exit'] !== 0) {
            $undone = self::at(['-r', (string)$created['job']]);
            $reason = self::first_line($removed['stderr']);

            return ['ok' => false, 'message' => $undone['exit'] === 0
                ? "Could not replace wake-up {$job}, so nothing changed: {$reason}"
                : "Could not replace wake-up {$job} ({$reason}), and the new job {$created['job']} is also still queued: cancel one of them"];
        }

        return ['name' => (string)($wake['session'] ?? ''), 'message' => str_replace('scheduled for', 'moved to', $created['message'])] + $created;
    }

    /**
     * The `at -l` rows as job, unix time and queue letter. `$timezone` is the zone `at` printed them in.
     *
     * @return list<array{job:int, at:int, queue:string}>
     */
    public static function parse_queue(string $atList, string $timezone): array
    {
        $zone = new \DateTimeZone($timezone);
        $rows = [];

        foreach (explode("\n", $atList) as $line) {
            if (!preg_match('/^(\d+)\s+(\w{3} \w{3}\s+\d{1,2} \d{2}:\d{2}:\d{2} \d{4})\s+(\S)\s+\S+$/', trim($line), $m)) {
                continue;
            }

            $date = \DateTimeImmutable::createFromFormat('D M j H:i:s Y', (string)preg_replace('/\s+/', ' ', $m[2]), $zone);

            if ($date !== false) {
                $rows[] = ['job' => (int)$m[1], 'at' => $date->getTimestamp(), 'queue' => $m[3]];
            }
        }

        return $rows;
    }

    /**
     * Reads `at -c` output back into the fields script() was given, or null when the job is not exactly
     * the command script() emits for this checkout. Parsed by a strict grammar of single-quoted words,
     * never by a shell, so a hand-made or tampered job is never mistaken for a wake-up.
     *
     * @return array{agent:string, agent_session_id:string, workdir:?string, profile:?string, prompt:string}|null
     */
    public static function parse_job_script(string $atC, string $binPath): ?array
    {
        $rest = self::job_arguments($atC, $binPath);

        if ($rest === null || count($rest) < 5 || $rest[0] !== '--agent' || $rest[2] !== '--resume'
            || preg_match('/^[a-z][a-z0-9_-]*$/', $rest[1]) !== 1 || $rest[3] === '') {
            return null;
        }

        $parsed = ['agent' => $rest[1], 'agent_session_id' => $rest[3], 'workdir' => null, 'profile' => null];
        $rest = self::take_options(array_slice($rest, 4), $parsed);

        return count($rest) === 1 ? $parsed + ['prompt' => $rest[0]] : null;
    }

    /**
     * The same strict reading for a job start_script() emitted: a fresh session, so `agent_session_id` is ''.
     * Its prompt must be one of the continuation prompts PromptBuilder writes, which keeps a hand-made
     * `sessioneer --agent X "..."` job from being listed as, or cancelled like, a quota-reset start.
     *
     * @return array{agent:string, agent_session_id:string, workdir:?string, profile:?string, prompt:string}|null
     */
    public static function parse_start_script(string $atC, string $binPath): ?array
    {
        $rest = self::job_arguments($atC, $binPath);

        if ($rest === null || count($rest) < 3 || $rest[0] !== '--agent' || preg_match('/^[a-z][a-z0-9_-]*$/', $rest[1]) !== 1) {
            return null;
        }

        $parsed = ['agent' => $rest[1], 'agent_session_id' => '', 'workdir' => null, 'profile' => null];
        $rest = self::take_options(array_slice($rest, 2), $parsed);

        if (count($rest) !== 1 || preg_match(self::START_PROMPT, $rest[0]) !== 1) {
            return null;
        }

        return $parsed + ['prompt' => $rest[0]];
    }

    /**
     * A wake job or a fresh-start job of this checkout, whichever the body is.
     *
     * @return array{agent:string, agent_session_id:string, workdir:?string, profile:?string, prompt:string}|null
     */
    private static function parse_any(string $atC): ?array
    {
        return self::parse_job_script($atC, self::bin_path()) ?? self::parse_start_script($atC, self::bin_path());
    }

    /**
     * Consumes the optional `--workdir X` and `--profile Y` pairs ahead of the prompt.
     *
     * @param list<string> $rest
     * @param array<string, mixed> $parsed
     * @return list<string>
     */
    private static function take_options(array $rest, array &$parsed): array
    {
        // A pair counts only with the prompt behind it, so a prompt that is itself `--workdir` survives.
        foreach (['workdir', 'profile'] as $key) {
            if (count($rest) >= 3 && $rest[0] === '--' . $key) {
                $parsed[$key] = $rest[1];
                $rest = array_slice($rest, 2);
            }
        }

        return $rest;
    }

    /**
     * The words after this checkout's `bin/sessioneer` in the `env -i ... >> LOG 2>&1` command of an `at -c`
     * body, or null when the command is anything else.
     *
     * @return list<string>|null
     */
    private static function job_arguments(string $atC, string $binPath): ?array
    {
        $start = preg_match('/^env -i \'/m', $atC, $m, PREG_OFFSET_CAPTURE);

        if ($start !== 1 || $binPath === '') {
            return null;
        }

        $text = rtrim(substr($atC, $m[0][1]), "\r\n");
        $pos = strlen('env -i ');
        $tokens = [];

        while (true) {
            $token = self::read_quoted($text, $pos);

            if ($token === null) {
                return null;
            }

            $tokens[] = $token;

            if (substr($text, $pos, 4) === ' >> ') {
                $pos += 4;
                break;
            }

            if (($text[$pos] ?? '') !== ' ') {
                return null;
            }

            $pos++;
        }

        if (self::read_quoted($text, $pos) === null || substr($text, $pos) !== ' 2>&1') {
            return null;
        }

        if (!str_starts_with($tokens[0], 'HOME=') || !str_starts_with($tokens[1] ?? '', 'PATH=')) {
            return null;
        }

        $rest = array_slice($tokens, 2);

        if (str_starts_with($rest[0] ?? '', 'SESSIONEER_AGENT_SOCKET=')) {
            array_shift($rest);
        }

        return array_shift($rest) === $binPath ? $rest : null;
    }

    /**
     * Wake-up counts per conversation id for the session cards: `[id => [count, next_at, next_at_local]]`.
     * Running wakes are not counted. Served from a short-lived cache so the dashboard poll never spawns
     * `at` per card; a failed read is cached as "no wakes" so a broken `at` costs one spawn per TTL.
     *
     * @return array<string, array{count:int, next_at:int, next_at_local:string}>
     */
    public static function pending_by_conversation(?int $now = null): array
    {
        $now ??= time();
        $ttl = (int)Config::sessioneer_config('WAKE_CHIP_CACHE_TTL_SECONDS', (string)self::CHIP_CACHE_TTL_DEFAULT);
        $file = self::chip_cache_file();
        $cached = $ttl > 0 && is_file($file) ? json_decode((string)@file_get_contents($file), true) : null;

        if (is_array($cached) && is_int($cached['time'] ?? null) && is_array($cached['pending'] ?? null) && $now - $cached['time'] < $ttl) {
            $pending = $cached['pending'];
        } else {
            $pending = [];

            foreach (self::list(null, false, $now)['wakes'] ?? [] as $wake) {
                if ($wake['state'] !== 'running' && $wake['agent_session_id'] !== '') {
                    $pending[] = ['id' => $wake['agent_session_id'], 'at' => $wake['at']];
                }
            }

            if ($ttl > 0) {
                $dir = dirname($file);
                is_dir($dir) || @mkdir($dir, 0700, true);
                $tmp = $file . '.' . getmypid();
                @file_put_contents($tmp, json_encode(['time' => $now, 'pending' => $pending]));
                @rename($tmp, $file);
            }
        }

        $zone = new \DateTimeZone(self::system_timezone());
        $chips = [];

        foreach ($pending as $p) {
            $next = min($p['at'], $chips[$p['id']]['next_at'] ?? $p['at']);
            $chips[$p['id']] = [
                'count' => ($chips[$p['id']]['count'] ?? 0) + 1,
                'next_at' => $next,
                'next_at_local' => (new \DateTimeImmutable('@' . $next))->setTimezone($zone)->format('Y-m-d H:i T'),
            ];
        }

        return $chips;
    }

    private static function chip_cache_file(): string
    {
        return Config::cache_dir() . '/wake-chip.json';
    }

    private static function forget_chip_cache(): void
    {
        @unlink(self::chip_cache_file());
    }

    /**
     * Runs the configured `at` with flags only. proc_open() warns when the binary is missing, and the
     * host agent's stdout carries the JSON reply, so the warning is swallowed and the -1 exit reported.
     *
     * @param list<string> $args
     * @return array{exit:int, stdout:string, stderr:string}
     */
    private static function at(array $args, ?string $stdin = null): array
    {
        set_error_handler(static fn (): bool => true);

        try {
            return ProcessRunner::run_process([Config::sessioneer_config('AT_BIN', 'at'), ...$args], $stdin);
        } finally {
            restore_error_handler();
        }
    }

    /** @return array{ok:bool, message?:string, rows?:list<array{job:int, at:int, queue:string}>} */
    private static function read_queue(bool $strict = false): array
    {
        $result = self::at(['-l']);

        if ($result['exit'] === -1) {
            return self::unavailable();
        }

        if ($result['exit'] !== 0) {
            return ['ok' => false, 'message' => 'Could not read the at queue: ' . self::first_line($result['stderr'])];
        }

        $rows = self::parse_queue($result['stdout'], self::system_timezone());
        if ($strict) {
            $lines = array_filter(explode("\n", $result['stdout']), static fn (string $line): bool => trim($line) !== '');
            if (count($lines) !== count($rows)) {
                return ['ok' => false, 'message' => 'Could not interpret the at queue'];
            }
        }
        return ['ok' => true, 'rows' => $rows];
    }

    /**
     * Re-validates one job fresh: it must still exist, be a wake job, and be in the queue.
     *
     * @return array{ok:bool, message?:string, gone?:bool, wake?:array<string,mixed>}
     */
    private static function find(int $job): array
    {
        if ($job < 1) {
            return ['ok' => false, 'message' => 'Needs an at job number'];
        }

        $gone = ['ok' => false, 'gone' => true, 'message' => "Wake-up {$job} no longer exists: it already ran or was cancelled"];
        $body = self::at(['-c', (string)$job]);

        if ($body['exit'] === -1) {
            return self::unavailable();
        }

        if ($body['exit'] !== 0) {
            self::forget_chip_cache();

            return $gone;
        }

        $parsed = self::parse_any($body['stdout']);

        if ($parsed === null) {
            return ['ok' => false, 'message' => "Job {$job} is not a Sessioneer wake-up"];
        }

        $queue = self::read_queue();

        if (!isset($queue['rows'])) {
            return $queue;
        }

        foreach ($queue['rows'] as $row) {
            if ($row['job'] === $job) {
                return ['ok' => true, 'wake' => self::wake_from($row, $parsed, time(), true)];
            }
        }

        self::forget_chip_cache();

        return $gone;
    }

    /**
     * @param array{job:int, at:int, queue:string} $row
     * @param array{agent:string, agent_session_id:string, workdir:?string, profile:?string, prompt:string} $parsed
     * @return array<string, mixed>
     */
    private static function wake_from(array $row, array $parsed, int $now, bool $includePrompt): array
    {
        $prompt = $parsed['prompt'];
        $preview = trim((string)preg_replace('/\s+/u', ' ', $prompt));

        if (mb_strlen($preview) > self::PREVIEW_CHARS) {
            $preview = mb_substr($preview, 0, self::PREVIEW_CHARS) . '…';
        }

        $isStart = $parsed['agent_session_id'] === '';
        $name = $isStart ? null : SidecarStore::find_by_agent_session_id($parsed['agent_session_id']);
        $title = $isStart ? '' : SessionService::session_title($parsed['agent_session_id'], null, $parsed['workdir'], $name ?? '', $parsed['profile']);

        $state = $row['queue'] === '=' ? 'running' : ($row['at'] < $now - self::OVERDUE_AFTER_SECONDS ? 'overdue' : 'scheduled');

        return [
            'job' => $row['job'],
            'at' => $row['at'],
            'at_local' => (new \DateTimeImmutable('@' . $row['at']))->setTimezone(new \DateTimeZone(self::system_timezone()))->format('Y-m-d H:i T'),
            'state' => $state,
            'agent' => $parsed['agent'],
            'agent_label' => in_array($parsed['agent'], AgentRegistry::known_agent_ids(), true) ? AgentRegistry::get($parsed['agent'])->label() : $parsed['agent'],
            'model' => self::model_label($parsed, $name),
            'agent_session_id' => $parsed['agent_session_id'],
            'workdir' => $parsed['workdir'],
            'profile' => $parsed['profile'],
            'session' => $name,
            'title' => $title !== '' ? $title : null,
            'prompt_preview' => $preview,
            'prompt_length' => mb_strlen($prompt),
        ] + ($isStart ? ['kind' => 'start'] : []) + ($includePrompt ? ['prompt' => $prompt] : []);
    }

    /**
     * The model the woken conversation is on: a switch not yet in the transcript, then what the transcript
     * or database records, then the launch choice. A fresh-start job passes no model, so it gets the default.
     *
     * @param array{agent:string, agent_session_id:string, profile:?string} $parsed
     */
    private static function model_label(array $parsed, ?string $name): ?string
    {
        $id = $parsed['agent_session_id'];

        if ($id === '') {
            return 'default model';
        }

        // Codex and OpenCode headless sessions are tracked under the conversation id itself.
        $status = SessionStatusStore::read_status($name ?? $id);
        $model = is_string($status['model'] ?? null) ? $status['model'] : null;

        if ($model === null && $parsed['agent'] === 'claude') {
            $path = TranscriptService::find_transcript_path($id, $parsed['profile']);
            $model = $path !== null ? TranscriptService::find_latest_model($path) : null;
        } elseif ($model === null && $parsed['agent'] === 'codex') {
            $model = CodexTranscriptService::find_latest_model($id);
        } elseif ($model === null && $parsed['agent'] === 'opencode') {
            $model = OpenCodeTranscriptService::find_latest_model($id)['model'] ?? null;
        }

        $model ??= $name !== null ? (SidecarStore::read_sidecar($name)['model'] ?? null) : null;

        if (!is_string($model) || $model === '') {
            return null;
        }

        if ($model === 'default') {
            return 'default model';
        }

        if ($parsed['agent'] !== 'claude') {
            return $model;
        }

        $key = SelectableModel::family_from_raw_model($model) ?? $model;

        return ClaudeModelCatalog::labels()[$key] ?? ucfirst($key);
    }

    /** The decoded word at `$pos` (which moves past it), or null when none starts there or it is not UTF-8. */
    private static function read_quoted(string $text, int &$pos): ?string
    {
        if (preg_match(self::QUOTED, $text, $m, 0, $pos) !== 1) {
            return null;
        }

        $pos += strlen($m[0]);
        $word = str_replace("'\\''", "'", $m[1]);

        return mb_check_encoding($word, 'UTF-8') ? $word : null;
    }

    /** @return array{ok:false, message:string} */
    private static function unavailable(): array
    {
        return ['ok' => false, 'message' => 'The at command is not available (AT_BIN=' . Config::sessioneer_config('AT_BIN', 'at') . ')'];
    }

    private static function first_line(string $stderr): string
    {
        $line = strtok(trim($stderr), "\n");

        return $line === false ? 'at failed' : $line;
    }

    /** The shell command the job runs. */
    public static function script(string $agent, string $agentSessionId, string $workdir, string $profile, string $prompt): string
    {
        return self::command(['--agent', $agent, '--resume', $agentSessionId], $agent, $workdir, $profile, $prompt);
    }

    /** The shell command of a fresh-start job: the same clean environment, no `--resume`. */
    public static function start_script(string $agent, string $workdir, string $profile, string $prompt): string
    {
        return self::command(['--agent', $agent], $agent, $workdir, $profile, $prompt);
    }

    /** @param list<string> $args */
    private static function command(array $args, string $agent, string $workdir, string $profile, string $prompt): string
    {
        $home = (string)getenv('HOME');
        $env = ['HOME=' . $home, 'PATH=' . $home . '/.local/bin:/usr/local/bin:/usr/bin'];
        $socket = getenv('SESSIONEER_AGENT_SOCKET');

        if ($socket !== false && $socket !== '') {
            $env[] = 'SESSIONEER_AGENT_SOCKET=' . $socket;
        }

        if ($workdir !== '') {
            array_push($args, '--workdir', $workdir);
        }

        // Only Claude has account profiles; the CLI rejects --profile for the other agents.
        if ($agent === 'claude' && $profile !== '') {
            array_push($args, '--profile', $profile);
        }

        $args[] = $prompt;
        // The per-user runtime directory, never a shared /tmp path another user could pre-create as a symlink.
        $logDir = Config::cache_dir();

        if (!is_dir($logDir)) {
            @mkdir($logDir, 0700, true);
        }

        $log = $logDir . '/wake.log';

        return 'env -i ' . implode(' ', array_map('escapeshellarg', $env)) . ' '
            . escapeshellarg(self::bin_path()) . ' '
            . implode(' ', array_map('escapeshellarg', $args))
            . ' >> ' . escapeshellarg($log) . ' 2>&1';
    }
}
