<?php

declare(strict_types=1);

namespace HostAgent\Services;

use HostAgent\Stores\InboxWaitStore;
use HostAgent\Stores\LaunchLedgerStore;
use HostAgent\Stores\WebhookStore;

/**
 * Posts a signed JSON event to one configured URL when a session newly needs Andres, errors or finishes. The
 * detection runs on the push tick's annotated rows; deliveries go through a small outbox with bounded retries.
 * The URL, secret, body and signature are never logged.
 */
final class WebhookService
{
    private const OUTBOX_CAP = 100;
    private const MAX_PER_TICK = 10;
    private const MAX_SEND_SECONDS = 6.0;
    private const MAX_ATTEMPTS = 3;

    /** @return array{ok: bool, url?: string, secret?: string, reason?: string} */
    public static function config(): array
    {
        $url = Config::sessioneer_config('SESSIONEER_WEBHOOK_URL', '');
        $secret = Config::sessioneer_config('SESSIONEER_WEBHOOK_SECRET', '');

        if ($url === '' || $secret === '') {
            return ['ok' => false, 'reason' => 'unconfigured'];
        }

        if (strlen($url) > 2048 || preg_match('/[\s\x00-\x1f\x7f]/', $url) === 1) {
            return ['ok' => false, 'reason' => 'invalid url'];
        }

        $parts = parse_url($url);
        $host = is_array($parts) && is_string($parts['host'] ?? null) ? strtolower($parts['host']) : '';

        if (str_contains($host, '[') || str_contains($host, ']')) {
            $inner = preg_match('/^\[([^\[\]]+)\]$/', $host, $m) === 1 ? $m[1] : '';
            $host = filter_var($inner, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? $inner : '';
        }
        $scheme = is_array($parts) && is_string($parts['scheme'] ?? null) ? strtolower($parts['scheme']) : '';

        if (!is_array($parts) || $host === '' || isset($parts['user']) || isset($parts['pass']) || str_contains($url, '#') || !in_array($scheme, ['http', 'https'], true)) {
            return ['ok' => false, 'reason' => 'invalid url'];
        }

        if ($scheme === 'http' && !in_array($host, ['127.0.0.1', '::1', 'localhost'], true)) {
            return ['ok' => false, 'reason' => 'url must use https'];
        }

        if (strlen($secret) < 32) {
            return ['ok' => false, 'reason' => 'secret too short'];
        }

        return ['ok' => true, 'url' => $url, 'secret' => $secret];
    }

    /** Forgets the stored webhook state once the webhook stops being usable, so re-enabling it seeds afresh. */
    public static function reset_if_seeded(): void
    {
        if (WebhookStore::seed() !== null) {
            WebhookStore::reset();
        }
    }

    public static function enabled(): bool
    {
        return self::config()['ok'];
    }

    public static function sign(#[\SensitiveParameter] string $secret, int $timestamp, string $body): string
    {
        return 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret);
    }

    /**
     * @return array{clock: callable(): int, ledger: callable(string, string): ?array<string, mixed>, log: callable(string): void, send: callable(string, list<string>, string): array{status: ?int, error: ?string}}
     */
    public static function live(): array
    {
        return [
            'clock' => static fn (): int => time(),
            'ledger' => static function (string $agent, string $conversation): ?array {
                try {
                    return LaunchLedgerStore::read($agent, $conversation);
                } catch (\Throwable) {
                    return null;
                }
            },
            'log' => static function (string $line): void {
                error_log($line);
            },
            'send' => self::post(...),
        ];
    }

    /**
     * @param list<string> $headers
     * @return array{status: ?int, error: ?string}
     */
    public static function post(#[\SensitiveParameter] string $url, array $headers, string $body): array
    {
        $ch = curl_init($url);

        if ($ch === false) {
            return ['status' => null, 'error' => 'connect failed'];
        }

        $kept = '';
        $protocols = defined('CURLOPT_PROTOCOLS_STR')
            ? [CURLOPT_PROTOCOLS_STR => 'http,https', CURLOPT_REDIR_PROTOCOLS_STR => 'http,https']
            : [CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS];

        $headers[] = 'Expect:';

        $configured = curl_setopt_array($ch, $protocols + [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT => 4,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_PROXY => '',
            CURLOPT_HEADER => false,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$kept): int {
                if (strlen($kept) < 4096) {
                    $kept .= substr($chunk, 0, 4096 - strlen($kept));
                }

                return strlen($chunk);
            },
        ]);

        if ($configured === false) {
            return ['status' => null, 'error' => 'setup failed'];
        }

        $ok = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $errno = curl_errno($ch);

        if ($ok === false && $status === 0) {
            return ['status' => null, 'error' => $errno === CURLE_OPERATION_TIMEDOUT ? 'timeout' : 'connect failed'];
        }

        return ['status' => $status > 0 ? $status : null, 'error' => null];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param array<string, mixed>|null $deps
     * @return array{queued: int, delivered: int, retried: int, dropped: int}
     */
    public static function tick(array $rows, bool $complete, ?array $deps = null): array
    {
        $out = ['queued' => 0, 'delivered' => 0, 'retried' => 0, 'dropped' => 0];
        $config = self::config();

        if (!$config['ok']) {
            return $out;
        }

        /** @var array{clock: callable(): int, ledger: callable(string, string): ?array<string, mixed>, log: callable(string): void, send: callable(string, list<string>, string): array{status: ?int, error: ?string}} $d */
        $d = array_merge(self::live(), $deps ?? []);
        $url = (string)$config['url'];
        $secret = (string)$config['secret'];
        $now = $d['clock']();
        $fingerprint = hash_hmac('sha256', $url, $secret);

        if (WebhookStore::seed() !== $fingerprint) {
            if (!$complete) {
                return $out;
            }

            WebhookStore::clear_outbox();
            WebhookStore::replace_states(self::observe($rows, WebhookStore::states(), true)['states'], $now);
            WebhookStore::set_seed($fingerprint, $now);

            return $out;
        }

        if ($complete) {
            $seen = self::observe($rows, WebhookStore::states(), false);
            $deliveries = [];

            foreach ($seen['fired'] as $fired) {
                $deliveryId = bin2hex(random_bytes(16));
                $body = json_encode(self::payload($fired['row'], $fired['event'], $fired['state'], $now, $d['ledger'], $deliveryId), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                $deliveries[] = ['delivery_id' => $deliveryId, 'session_name' => $fired['name'], 'event' => $fired['event'], 'body' => $body];
            }

            foreach (WebhookStore::commit_tick($deliveries, $seen['states'], $now, self::OUTBOX_CAP) as $gone) {
                $d['log']('sessioneer-push-check: webhook outbox full, dropped ' . $gone['session_name'] . ' ' . $gone['event']);
                $out['dropped']++;
            }

            $out['queued'] = count($deliveries);
        }

        self::flush($url, $secret, $d, $out);

        return $out;
    }

    /**
     * Event, state and stored-key bookkeeping for every row. With $seed nothing fires.
     *
     * @param list<array<string, mixed>> $rows
     * @param array<string, string> $stored
     * @return array{states: array<string, string>, fired: list<array{name: string, event: string, state: string, row: array<string, mixed>}>}
     */
    private static function observe(array $rows, array $stored, bool $seed): array
    {
        $states = [];
        $fired = [];

        foreach ($rows as $row) {
            $name = $row['name'] ?? null;

            if (!is_string($name) || $name === '') {
                continue;
            }

            $record = is_array($row['record'] ?? null) ? $row['record'] : [];
            $class = EndStateService::classify($row, $record);
            $state = $class['state'];
            $stateValue = is_string($record['state']['value'] ?? null) ? $record['state']['value'] : '';
            $stateAt = $record['state']['at'] ?? '';
            $stateAt = is_int($stateAt) || is_string($stateAt) ? (string)$stateAt : '';

            if ($state === 'unknown') {
                if (isset($stored[$name])) {
                    $states[$name] = $stored[$name];
                }

                continue;
            }

            if ($state === 'quota' && (!is_string($row['last_turn_error'] ?? null) || $row['last_turn_error'] === '')) {
                if (isset($stored[$name])) {
                    $states[$name] = $stored[$name];
                }

                continue;
            }

            if ($state === 'working') {
                $event = null;
                $key = 'working';
            } elseif ($state === 'blocked_permission' || $state === 'blocked_question') {
                $event = 'blocked';
                $key = 'blocked:' . (InboxWaitStore::key_for($row) ?? sha1($stateValue . $stateAt));
            } elseif ($state === 'errored' || $state === 'quota') {
                $event = 'errored';
                $error = is_string($row['last_turn_error'] ?? null) ? $row['last_turn_error'] : '';
                $key = 'errored:' . sha1($error);
            } else {
                $event = 'finished';
                $key = 'finished:' . $stateAt;
            }

            $states[$name] = $key;

            if ($seed || $event === null || ($stored[$name] ?? null) === $key) {
                continue;
            }

            if (!isset($stored[$name]) && $event === 'finished') {
                continue;
            }

            $fired[] = ['name' => $name, 'event' => $event, 'state' => $state, 'row' => $row];
        }

        return ['states' => $states, 'fired' => $fired];
    }

    /**
     * @param array<string, mixed> $row
     * @param callable(string, string): ?array<string, mixed> $ledger
     * @return array<string, mixed>
     */
    private static function payload(array $row, string $event, string $state, int $now, callable $ledger, string $deliveryId): array
    {
        $record = is_array($row['record'] ?? null) ? $row['record'] : [];
        $stateValue = is_string($record['state']['value'] ?? null) ? $record['state']['value'] : '';
        $blockedReason = is_string($row['blocked_reason'] ?? null) ? $row['blocked_reason'] : '';
        $error = is_string($row['last_turn_error'] ?? null) ? $row['last_turn_error'] : '';

        $source = match ($state) {
            'blocked_permission' => $blockedReason,
            'blocked_question' => $blockedReason !== '' ? $blockedReason : $stateValue,
            'errored', 'quota' => $error,
            default => $stateValue,
        };
        $line = TextScrubber::scrub($source, 300);

        $agent = is_string($row['agent'] ?? null) && $row['agent'] !== '' ? $row['agent'] : 'claude';
        $conversation = is_string($row['agent_session_id'] ?? null) && $row['agent_session_id'] !== '' ? $row['agent_session_id'] : null;
        $entry = null;

        if ($conversation !== null) {
            try {
                $entry = $ledger($agent, $conversation);
            } catch (\Throwable) {
                $entry = null;
            }
        }

        return [
            'version' => 1,
            'delivery_id' => $deliveryId,
            'event' => $event,
            'state' => $state,
            'occurred_at' => $now,
            'session' => (string)$row['name'],
            'agent' => $agent,
            'conversation_id' => $conversation,
            'task_id' => isset($entry['task_id']) && is_numeric($entry['task_id']) ? (int)$entry['task_id'] : null,
            'launcher' => [
                'kind' => is_string($entry['launcher'] ?? null) ? $entry['launcher'] : null,
                'id' => is_string($entry['launcher_id'] ?? null) ? $entry['launcher_id'] : null,
            ],
            'status_line' => $line !== '' ? $line : null,
        ];
    }

    /**
     * @param array<string, mixed> $d
     * @param array{queued: int, delivered: int, retried: int, dropped: int} $out
     */
    private static function flush(#[\SensitiveParameter] string $url, #[\SensitiveParameter] string $secret, array $d, array &$out): void
    {
        $started = microtime(true);
        $now = $d['clock']();
        $firstFailure = null;

        $write = static function (callable $op, array $row) use (&$firstFailure, $d): void {
            try {
                $op();
            } catch (\Throwable $e) {
                $d['log']('sessioneer-push-check: webhook outbox write failed ' . $row['session_name'] . ' ' . $row['event']);
                $firstFailure ??= $e;
            }
        };

        foreach (WebhookStore::due($now, self::MAX_PER_TICK) as $row) {
            if (microtime(true) - $started > self::MAX_SEND_SECONDS) {
                break;
            }

            $deliveryId = $row['delivery_id'];

            if ($row['body'] !== '' && json_decode($row['body'], true) === null) {
                $d['log']('sessioneer-push-check: webhook dropped ' . $row['session_name'] . ' ' . $row['event'] . ' (bad body)');
                $write(static fn () => WebhookStore::delete($row['id']), $row);
                $out['dropped']++;
                continue;
            }

            $timestamp = $d['clock']();
            $headers = [
                'Content-Type: application/json',
                'User-Agent: Sessioneer-Webhook/1',
                'X-Sessioneer-Event: ' . $row['event'],
                'X-Sessioneer-Delivery: ' . $deliveryId,
                'X-Sessioneer-Timestamp: ' . $timestamp,
                'X-Sessioneer-Signature: ' . self::sign($secret, $timestamp, $row['body']),
            ];

            try {
                $result = $d['send']($url, $headers, $row['body']);
            } catch (\Throwable $e) {
                $result = ['status' => null, 'error' => 'send failed'];
            }

            $status = $result['status'] ?? null;
            $label = $status !== null ? 'HTTP ' . $status : (string)($result['error'] ?? 'failed');

            if ($status !== null && $status >= 200 && $status < 300) {
                $write(static fn () => WebhookStore::delete($row['id']), $row);
                $out['delivered']++;
                continue;
            }

            $permanent = $status !== null && $status >= 300 && $status < 500 && $status !== 408 && $status !== 429;
            $attempts = $row['attempts'] + 1;

            if ($permanent || $attempts >= self::MAX_ATTEMPTS) {
                $write(static fn () => WebhookStore::delete($row['id']), $row);
                $out['dropped']++;
                $d['log']('sessioneer-push-check: webhook dropped ' . $row['session_name'] . ' ' . $row['event'] . ' (' . $label . ')');
            } else {
                $nextAt = $d['clock']() + ($attempts === 1 ? 30 : 60);
                $write(static fn () => WebhookStore::fail($row['id'], $attempts, $nextAt), $row);
                $out['retried']++;
            }

            if ($status === null) {
                break;
            }
        }

        if ($firstFailure !== null && Config::debug()) {
            throw $firstFailure;
        }
    }
}
