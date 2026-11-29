<?php

declare(strict_types=1);

namespace HostAgent\Services;

use HostAgent\Launch\LaunchService;
use HostAgent\SessionFlow\FlowService;
use HostAgent\SessionFlow\Thresholds;
use HostAgent\Stores\ParentNotifyStore;
use HostAgent\Stores\SidecarStore;

/**
 * Tells the session that launched a child when the child blocks on a prompt, ends its turn, stops or rotates.
 *
 * Claude Code children file reports through their hooks (`sessioneer --child-report`, host action child_report);
 * report() only stores them. The push timer calls tick() with the dashboard rows: it turns due reports and row
 * changes into notices, resolves the receiving parent through its rotation chain, holds notices while an idle parent
 * is out of quota, and sends one message per parent and child. The tick sends through the injected `send`, never the
 * launch_send action, so its notices are not recorded as the child's own messages.
 *
 * $deps: clock (): int, sidecar (name): ?array, parent_of (child): ?string, successor_of (name): ?string,
 * quota (key): ?array{session_pct: ?int, week_pct: ?int}, quota_park: int, send (request): array, log (line): void.
 */
class ParentNotifyService
{
    private const KINDS = ['blocked', 'turn_end'];
    private const MAX_AGE = 86400;
    private const MAX_HOPS = 10;
    private const MAX_DETAIL = 300;
    private const PREFIX = 'Automatic notice from Sessioneer (not written by the child): ';
    private const STATUS_LINE = '/Safe to archive this session\.|Continue in this session:|Continue in a different session:|Waiting on (Andres|other work):|All planned work is done\./';

    public static function enabled(): bool
    {
        return getenv('PARENT_NOTIFY_ENABLED') !== '0';
    }

    /**
     * @param array<string, mixed> $request from, kind, detail
     * @param array<string, mixed>|null $deps
     * @return array<string, mixed>
     */
    public static function report(array $request, ?array $deps = null): array
    {
        $deps ??= self::live();
        $from = $request['from'] ?? null;
        $kind = $request['kind'] ?? null;
        if (!is_string($from) || $from === '' || $deps['sidecar']($from) === null) {
            return ['ok' => false, 'message' => 'Unknown session ' . (is_string($from) ? $from : '')];
        }
        if (!is_string($kind) || !in_array($kind, self::KINDS, true)) {
            return ['ok' => false, 'message' => 'Kind must be blocked or turn_end'];
        }
        if ($deps['parent_of']($from) === null) {
            return ['ok' => true, 'queued' => false];
        }
        $detail = is_string($request['detail'] ?? null) ? self::clean($request['detail']) : '';
        ParentNotifyStore::save_report($from, $kind, $detail, $deps['clock']());

        return ['ok' => true, 'queued' => true];
    }

    /**
     * Records a successful message from one session to another, so a later turn end that says the same is not repeated.
     *
     * @param array<string, mixed> $request
     * @param array<string, mixed> $result
     */
    public static function note_send(array $request, array $result, ?int $at = null): void
    {
        $from = $request['from'] ?? null;
        $target = $result['name'] ?? null;
        if (($result['ok'] ?? null) !== true || !empty($request['as_user']) || !is_string($from) || $from === '' || !is_string($target) || $target === '') {
            return;
        }
        try {
            ParentNotifyStore::record_send($from, $target, $at ?? time());
        } catch (\Throwable $e) {
            error_log('ParentNotifyService: send not recorded - ' . $e->getMessage());
        }
    }

    /** @return array<string, mixed> */
    public static function live(): array
    {
        $quota = null;

        return [
            'clock' => static fn (): int => time(),
            'sidecar' => [SidecarStore::class, 'read_sidecar'],
            'parent_of' => static fn (string $child): ?string => SidecarStore::read_sidecar($child)['spawned_by']['name'] ?? SidecarStore::hierarchy()[$child]['parent'] ?? null,
            'successor_of' => static function (string $name): ?string {
                $to = SidecarStore::read_sidecar($name)['rotated_to'] ?? null;

                return is_string($to) && $to !== '' ? $to : SidecarStore::rotation_successor($name);
            },
            'quota' => static function (string $key) use (&$quota): ?array {
                $quota ??= FlowService::live()['quota'];

                return $quota($key);
            },
            'quota_park' => Thresholds::fromFile(Config::session_flow_thresholds_path())->get('QUOTA_PARK'),
            'send' => [LaunchService::class, 'send'],
            'log' => static function (string $line): void {
                error_log($line);
            },
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $sessions dashboard rows
     * @param array<string, mixed> $deps
     * @return array{delivered: list<array<string, mixed>>, held: list<array<string, mixed>>, suppressed: list<array<string, mixed>>, dropped: list<array<string, mixed>>}
     */
    public static function tick(array $sessions, array $deps): array
    {
        $out = ['delivered' => [], 'held' => [], 'suppressed' => [], 'dropped' => []];
        $rows = [];
        foreach ($sessions as $session) {
            if (is_string($session['name'] ?? null)) {
                $rows[$session['name']] = $session;
            }
        }
        $stored = array_flip(ParentNotifyStore::children());
        foreach (array_unique([...array_map('strval', array_keys($rows)), ...array_keys($stored)]) as $child) {
            try {
                self::tick_child((string)$child, $rows, isset($stored[$child]), $deps, $out);
            } catch (\Throwable $e) {
                $deps['log']("ParentNotifyService: child {$child} skipped - " . $e->getMessage());
            }
        }

        return $out;
    }

    /**
     * @param array<string, array<string, mixed>> $rows
     * @param array<string, mixed> $deps
     * @param array<string, list<array<string, mixed>>> $out
     */
    private static function tick_child(string $child, array $rows, bool $stored, array $deps, array &$out): void
    {
        $sidecar = $deps['sidecar']($child);
        $parent = $sidecar === null ? null : $deps['parent_of']($child);
        if ($parent === null) {
            if ($stored) {
                self::forget($child, $sidecar === null ? 'session is gone' : 'session has no launch parent', $deps, $out);
            }

            return;
        }

        $now = $deps['clock']();
        $row = $rows[$child] ?? null;
        $status = is_string($row['status'] ?? null) ? $row['status'] : 'gone';
        $prev = ParentNotifyStore::state($child);
        $error = is_string($row['last_turn_error'] ?? null) ? $row['last_turn_error'] : ($prev['last_turn_error'] ?? '');
        $rotated = is_string($sidecar['rotated_to'] ?? null) ? $sidecar['rotated_to'] : '';
        $agent = is_string($row['agent'] ?? null) ? $row['agent'] : 'claude';
        $lastEnd = $prev['last_turn_end_at'] ?? null;

        $due = [];
        $reported = [];
        foreach (ParentNotifyStore::reports($child) as $report) {
            $kind = $report['kind'];
            if ($now - $report['reported_at'] > self::MAX_AGE) {
                ParentNotifyStore::delete_report($child, $kind, $report['reported_at']);
                $out['dropped'][] = ['child' => $child, 'kind' => $kind, 'reason' => 'report is older than 24 hours'];
                continue;
            }
            $reported[$kind] = true;
            $busy = $status === 'working' || $status === 'blocked';
            if ($kind === 'blocked' && $status === 'blocked' || $kind === 'turn_end' && !$busy) {
                $due[] = [$kind, $report['detail'], $report['reported_at']];
            } elseif ($kind === 'blocked' && !$busy) {
                ParentNotifyStore::delete_report($child, $kind, $report['reported_at']);
                $out['dropped'][] = ['child' => $child, 'kind' => $kind, 'reason' => 'child is no longer blocked'];
            }
        }

        if ($prev !== null) {
            if (!isset($reported['turn_end'])) {
                if ($status === 'gone' && in_array($prev['status'], ['working', 'blocked'], true)) {
                    $due[] = ['stopped', 'session ended while working', null];
                } elseif ($status === 'idle' && $error !== '' && $error !== $prev['last_turn_error']) {
                    $due[] = ['stopped', self::clean($error), null];
                }
            }
            if ($rotated !== '' && $rotated !== $prev['rotated_to']) {
                $due[] = ['rotated', self::clean($rotated), null];
            }
            if ($agent !== 'claude' && $row !== null) {
                if ($status === 'blocked' && $prev['status'] !== 'blocked' && !isset($reported['blocked'])) {
                    $due[] = ['blocked', is_string($row['blocked_reason'] ?? null) ? self::clean($row['blocked_reason']) : '', null];
                }
                if ($status === 'idle' && $prev['status'] === 'working' && $error === '' && !isset($reported['turn_end'])) {
                    $due[] = ['turn_end', self::clean(self::status_line($row['last_message'] ?? null)), null];
                }
            }
        }

        self::queue($child, $parent, $sidecar, $due, $rows, $lastEnd, $now, $deps, $out);
        ParentNotifyStore::save_state($child, $status, $error, $rotated, $lastEnd, $now);
    }

    /**
     * Moves due notices into the held list (turn ends already covered by a message are suppressed instead) and
     * delivers everything held for the child when its parent can take it.
     *
     * @param array<string, mixed> $sidecar
     * @param list<array{0: string, 1: string, 2: ?int}> $due kind, detail, reported_at of the stored report it came from
     * @param array<string, array<string, mixed>> $rows
     * @param array<string, mixed> $deps
     * @param array<string, list<array<string, mixed>>> $out
     */
    private static function queue(string $child, string $parent, array $sidecar, array $due, array $rows, ?int &$lastEnd, int $now, array $deps, array &$out): void
    {
        $held = [];
        foreach (ParentNotifyStore::held($child) as $h) {
            if ($now - $h['created_at'] > self::MAX_AGE) {
                ParentNotifyStore::delete_held([$h['id']]);
                $out['dropped'][] = ['child' => $child, 'kind' => $h['kind'], 'reason' => 'notice is older than 24 hours'];
            } else {
                $held[] = $h;
            }
        }
        if ($due === [] && $held === []) {
            return;
        }

        $chain = [$parent];
        for ($hops = 0; $hops < self::MAX_HOPS; $hops++) {
            $next = $deps['successor_of'](end($chain));
            if (!is_string($next) || $next === '' || in_array($next, $chain, true)) {
                break;
            }
            $chain[] = $next;
        }
        $target = end($chain);
        $targetSidecar = $deps['sidecar']($target);
        if ($targetSidecar === null) {
            foreach ($due as [$kind, , $reportedAt]) {
                if ($reportedAt !== null) {
                    ParentNotifyStore::delete_report($child, $kind, $reportedAt);
                }
            }
            $deps['log']("ParentNotifyService: dropped notices from {$child}, parent {$target} has no sidecar");
            $kinds = [...array_map(static fn (array $d): string => $d[0], $due), ...array_column($held, 'kind')];
            foreach ($kinds as $kind) {
                $out['dropped'][] = ['child' => $child, 'kind' => $kind, 'reason' => "parent {$target} is unknown"];
            }
            ParentNotifyStore::delete_held(array_column($held, 'id'));

            return;
        }

        $since = $lastEnd ?? (is_int($sidecar['spawned_at'] ?? null) ? $sidecar['spawned_at'] : 0);
        foreach ($due as [$kind, $detail, $reportedAt]) {
            if ($reportedAt !== null) {
                ParentNotifyStore::delete_report($child, $kind, $reportedAt);
            }
            if ($kind === 'turn_end') {
                $lastEnd = $now;
                if (ParentNotifyStore::sent_after($child, $chain, $since)) {
                    $out['suppressed'][] = ['child' => $child, 'kind' => $kind];
                    continue;
                }
            }
            ParentNotifyStore::add_held($child, $kind, $detail, $now);
        }

        $held = ParentNotifyStore::held($child);
        if ($held === []) {
            return;
        }
        $heldEntries = array_map(static fn (array $h): array => ['parent' => $target, 'child' => $child, 'kind' => $h['kind']], $held);
        $parentStatus = $rows[$target]['status'] ?? 'gone';
        if (!in_array($parentStatus, ['working', 'blocked'], true) && self::out_of_quota($targetSidecar, $deps)) {
            array_push($out['held'], ...$heldEntries);

            return;
        }

        $message = self::PREFIX . implode('; ', array_map(static fn (array $h): string => self::phrase($child, $h['kind'], $h['detail']), $held));
        $reply = $deps['send'](['agent' => $targetSidecar['agent'] ?? 'claude', 'target' => $target, 'from' => $child, 'message' => $message]);
        if (($reply['ok'] ?? null) !== true) {
            $deps['log']("ParentNotifyService: notice from {$child} to {$target} not sent, will retry");
            array_push($out['held'], ...$heldEntries);

            return;
        }
        ParentNotifyStore::delete_held(array_column($held, 'id'));
        $out['delivered'][] = ['parent' => $target, 'child' => $child, 'message' => $message];
    }

    /**
     * Drops everything stored for a child that is gone or no longer has a launch parent.
     *
     * @param array<string, mixed> $deps
     * @param array<string, list<array<string, mixed>>> $out
     */
    private static function forget(string $child, string $reason, array $deps, array &$out): void
    {
        $kinds = [...array_column(ParentNotifyStore::held($child), 'kind'), ...array_column(ParentNotifyStore::reports($child), 'kind')];
        if ($kinds !== []) {
            $deps['log']("ParentNotifyService: dropped notices from {$child}, {$reason}");
        }
        foreach ($kinds as $kind) {
            $out['dropped'][] = ['child' => $child, 'kind' => $kind, 'reason' => $reason];
        }
        ParentNotifyStore::forget($child);
    }

    /**
     * @param array<string, mixed> $sidecar
     * @param array<string, mixed> $deps
     */
    private static function out_of_quota(array $sidecar, array $deps): bool
    {
        $agent = is_string($sidecar['agent'] ?? null) ? $sidecar['agent'] : 'claude';
        $key = match ($agent) {
            'claude' => 'claude/' . (is_string($sidecar['profile'] ?? null) && $sidecar['profile'] !== '' ? $sidecar['profile'] : 'personal'),
            'codex' => 'codex/default',
            default => $agent,
        };
        try {
            $reading = $deps['quota']($key);
        } catch (\Throwable) {
            return false;
        }
        foreach (is_array($reading) ? [$reading['session_pct'] ?? null, $reading['week_pct'] ?? null] : [] as $pct) {
            if (is_int($pct) && $pct >= $deps['quota_park']) {
                return true;
            }
        }

        return false;
    }

    private static function clean(string $text): string
    {
        return mb_substr(preg_replace('/[\p{Cc}\x{2028}\x{2029}]/u', ' ', $text) ?? '', 0, self::MAX_DETAIL);
    }

    private static function phrase(string $child, string $kind, string $detail): string
    {
        return match ($kind) {
            'blocked' => "{$child} is blocked on a prompt" . ($detail !== '' ? ": {$detail}" : ''),
            'turn_end' => "{$child} ended its turn: " . ($detail !== '' ? $detail : 'no status line'),
            'stopped' => "{$child} stopped: {$detail}",
            default => "{$child} rotated to {$detail}",
        };
    }

    /** The rule-1226 status line among the last three non-empty lines of an assistant message's text blocks. */
    private static function status_line(mixed $message): string
    {
        if (!is_array($message) || ($message['role'] ?? null) !== 'assistant' || !is_array($message['blocks'] ?? null)) {
            return '';
        }
        $texts = [];
        foreach ($message['blocks'] as $block) {
            if (is_array($block) && ($block['kind'] ?? null) === 'text' && is_string($block['text'] ?? null)) {
                $texts[] = $block['text'];
            }
        }
        $lines = array_values(array_filter(preg_split('/\r?\n/', implode("\n", $texts)) ?: [], static fn (string $l): bool => trim($l) !== ''));
        foreach (array_reverse(array_slice($lines, -3)) as $line) {
            if (preg_match(self::STATUS_LINE, $line) === 1) {
                return trim($line);
            }
        }

        return '';
    }
}
