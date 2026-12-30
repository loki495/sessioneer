<?php

declare(strict_types=1);

namespace HostAgent\SessionFlow;

final class FlowDecider
{
    /**
     * @param array<string, mixed> $source
     * @param ?array<string, mixed> $offer
     * @param ?array<mixed> $claims
     * @return array{action: string, why: string, can_rotate: bool}
     */
    public static function continuation(array $source, ?array $offer, ?array $claims, int $now): array
    {
        $reason = null;
        if (($source['live'] ?? false) !== true) {
            $reason = 'The source session has ended or is unavailable.';
        } elseif (($source['status'] ?? null) !== 'idle') {
            $reason = 'The source session is working, blocked, or its status is unknown.';
        } elseif ($claims === null || !array_is_list($claims)) {
            $reason = 'The source claims could not be read.';
        } else {
            foreach ($claims as $claim) {
                if (!is_array($claim)) {
                    $reason = 'The source claims could not be read.';
                    break;
                }
            }
            if ($reason === null && $claims !== []) {
                $stale = false;
                foreach ($claims as $claim) {
                    $expiry = $claim['expiresAt'] ?? $claim['expires_at'] ?? null;
                    $timestamp = is_numeric($expiry) ? (int) $expiry : (is_string($expiry) ? strtotime($expiry) : false);
                    if (($claim['isCurrentlyAlive'] ?? null) === false || ($claim['isExpired'] ?? null) === true || ($timestamp !== false && $timestamp <= $now)) {
                        $stale = true;
                    }
                }
                $reason = $stale ? 'The source has stale claims that need attention.' : 'The source still holds claims.';
            }
        }
        if ($reason === null && self::continuationIds($offer, $now) === [null, null]) {
            $reason = 'No prepared handoff or plan is available.';
        }
        return $reason === null
            ? ['action' => 'rotate', 'why' => 'The source is idle, claim-free, and has prepared context.', 'can_rotate' => true]
            : ['action' => 'takeover', 'why' => $reason, 'can_rotate' => false];
    }

    /**
     * @param ?array<string, mixed> $offer
     * @return array{?string, ?string}
     */
    public static function continuationIds(?array $offer, int $now): array
    {
        $expires = $offer['expires_at'] ?? null;
        if ((!is_int($expires) && !(is_string($expires) && ctype_digit($expires))) || (int) $expires <= $now || ($offer['dismissed_at'] ?? null) !== null || ($offer['launched_at'] ?? null) !== null) {
            return [null, null];
        }
        $valid = static fn ($id): ?string => is_string($id) && preg_match('/^[0-9]+$/D', $id) === 1 ? $id : null;
        return [$valid($offer['handoff_id'] ?? null), $valid($offer['plan_id'] ?? null)];
    }

    private const INTENTS = ['step-end', 'wait', 'done'];
    private const CLOSE_CALL_SECONDS = 3600;

    /**
     * @param array<string, mixed> $facts
     * @param array<string, array{session_pct: ?int, week_pct: ?int}> $quotaMap
     * @param list<array{name: string, entries: list<array{agent: string, model: string, effort: ?string}>}> $tiers
     * @return array<string, mixed>
     */
    public static function decide(array $facts, array $quotaMap, Thresholds $t, ?string $intent, int $now, array $tiers = []): array
    {
        $warnings = [];
        if ($intent !== null && !in_array($intent, self::INTENTS, true)) {
            $warnings[] = "unknown intent '$intent' ignored";
            $intent = null;
        }

        $ctx = $facts['context_tokens'] ?? null;
        $idle = $facts['idle_seconds'] ?? null;
        $session = $facts['quota']['session_pct'] ?? null;
        $week = $facts['quota']['week_pct'] ?? null;
        $resetAt = $facts['quota']['resets_at'] ?? null;
        $readings = array_filter([$session, $week], static fn ($v) => $v !== null);
        $quota = $readings === [] ? null : max($readings);
        $cold = $idle !== null && $idle >= $t->get('IDLE_MIN') * 60;

        $burn = is_array($facts['burn'] ?? null) ? $facts['burn'] : null;
        $headroom = $burn['headroom_steps'] ?? null;
        $window = $burn['window'] ?? null;
        $windows = $burn['windows'] ?? null;
        $entry = is_array($windows) && is_string($window) ? ($windows[$window] ?? null) : null;
        $rate = $burn['per_step'] ?? null;
        $minute = $burn['per_minute'] ?? null;
        $windowHeadroom = is_array($entry) ? ($entry['headroom_steps'] ?? null) : null;
        $validBurn = ($burn['basis'] ?? null) === 'account snapshots' && in_array($window, ['session', 'week_all'], true) && is_array($entry)
            && is_int($entry['resets_at'] ?? null) && $entry['resets_at'] > $now
            && is_int($burn['samples'] ?? null) && $burn['samples'] >= $t->get('BURN_MIN_SAMPLES')
            && (is_int($minute) || is_float($minute)) && is_finite((float) $minute) && $minute > 0
            && (is_int($rate) || is_float($rate)) && is_finite((float) $rate) && $rate > 0
            && (is_int($windowHeadroom) || is_float($windowHeadroom)) && is_finite((float) $windowHeadroom) && $windowHeadroom === $headroom
            && is_int($entry['samples'] ?? null) && $entry['samples'] === $burn['samples']
            && (is_int($entry['per_minute'] ?? null) || is_float($entry['per_minute'] ?? null)) && $entry['per_minute'] === $minute
            && (is_int($entry['per_step'] ?? null) || is_float($entry['per_step'] ?? null)) && $entry['per_step'] === $rate
            && (is_int($entry['remaining'] ?? null) || is_float($entry['remaining'] ?? null)) && is_finite((float) $entry['remaining']) && $entry['remaining'] >= 0 && $entry['remaining'] <= 100
            && $windowHeadroom >= 0;
        $burnHigh = $validBurn && $headroom < $t->get('BURN_PARK_MULTIPLIER');
        $burnTight = $validBurn && $headroom < $t->get('BURN_HEADROOM_MULTIPLIER');
        $result = static fn (string $state, string $why, string $trigger = 'none', bool $close = false, ?array $receiver = null, ?int $reset = null, bool $approval = false): array => [
            'burn' => $burn,
            'state' => $state,
            'why' => $why,
            'trigger' => $trigger,
            'close_call' => $close,
            'receiver' => $receiver,
            'reset_at' => $reset,
            'needs_approval' => $approval,
            'warnings' => $warnings,
        ];

        if ($intent === 'done') {
            return $result('DONE', 'work is finished');
        }
        if ($ctx === null && $idle === null && $quota === null) {
            return $result('UNKNOWN', 'no readable facts');
        }

        $fixedHigh = $quota !== null && $quota >= $t->get('QUOTA_PARK');
        $quotaHigh = $fixedHigh || $burnHigh;
        if ($burnHigh && !$fixedHigh) {
            $window = $burn['window'] ?? null;
            $burnReset = is_string($window) ? ($burn['windows'][$window]['resets_at'] ?? null) : null;
            $resetAt = is_int($burnReset) ? $burnReset : null;
        }
        $quotaWhy = $burnHigh && !$fixedHigh ? 'account-burn headroom is low' : "quota at $quota%";
        $source = is_array($facts['source'] ?? null) ? $facts['source'] : [];
        $tier = $quotaHigh ? ModelTiers::sourceTier($tiers, (string) ($source['agent'] ?? ''), self::text($source['model'] ?? null), self::text($source['effort'] ?? null)) : null;
        $receiver = !$quotaHigh ? null : ($tier === null
            ? self::receiver($quotaMap, $t->get('QUOTA_GO_MAX'))
            : self::sameTierReceiver($tiers, $tier, $quotaMap, $t->get('QUOTA_GO_MAX')));
        $closeCall = $quotaHigh && $resetAt !== null && $resetAt - $now < self::CLOSE_CALL_SECONDS;

        if ($quotaHigh && $receiver === null) {
            return $result('PARK', $quotaWhy . ($tier === null ? ' and no receiver has room' : ' and no same-tier receiver has room'), 'quota', $closeCall, null, $resetAt);
        }
        if ($intent === 'wait' || ($facts['source']['status'] ?? null) === 'blocked') {
            return $result('WAIT', 'waiting on an answer or an external event');
        }
        if ($ctx !== null && $ctx >= $t->get('CTX_ROTATE')) {
            return $result('ROTATE', "context at $ctx tokens", 'context');
        }
        if ($quotaHigh) {
            return $result('ROTATE', "$quotaWhy; carry the work to {$receiver['key']}", 'quota', $closeCall, $receiver, $resetAt, true);
        }
        if ($cold && $ctx !== null && $ctx >= $t->get('IDLE_FLOOR')) {
            return $result('ROTATE', "cache is cold and context is $ctx tokens", 'cold_cache', true);
        }

        $tightCtx = $ctx !== null && $ctx >= $t->get('CTX_GO_MAX');
        $tightQuota = ($quota !== null && $quota >= $t->get('QUOTA_GO_MAX')) || $burnTight;
        if ($tightCtx || $tightQuota) {
            $trigger = $tightCtx ? 'context' : 'quota';
            if ($intent === 'step-end') {
                return $result('CHECKPOINT', 'checkpoint at the step end', $trigger);
            }

            return $result('WARM_TIGHT', $burnTight && !$tightCtx ? 'account-burn headroom is low' : 'running tight on ' . $trigger, $trigger);
        }

        return $result('GO', 'plenty of room');
    }

    /**
     * @param array<string, array{session_pct: ?int, week_pct: ?int}> $quotaMap
     * @return array{key: string, agent: string, profile: string, model: null, effort: null, tier: null, auto_start: false}|null
     */
    private static function receiver(array $quotaMap, int $max): ?array
    {
        foreach ($quotaMap as $key => $pct) {
            if (self::hasRoom($pct, $max)) {
                [$agent, $profile] = explode('/', (string) $key, 2) + [1 => ''];

                return ['key' => (string) $key, 'agent' => $agent, 'profile' => $profile, 'model' => null, 'effort' => null, 'tier' => null, 'auto_start' => false];
            }
        }

        return null;
    }

    /**
     * @param list<array{name: string, entries: list<array{agent: string, model: string, effort: ?string}>}> $tiers
     * @param array<string, array{session_pct: ?int, week_pct: ?int}> $quotaMap
     * @return array{key: string, agent: string, profile: string, model: string, effort: ?string, tier: string, auto_start: bool}|null
     */
    private static function sameTierReceiver(array $tiers, string $tier, array $quotaMap, int $max): ?array
    {
        foreach ($tiers as $candidate) {
            if ($candidate['name'] !== $tier) {
                continue;
            }
            foreach ($candidate['entries'] as $entry) {
                if (!in_array($entry['agent'], ['claude', 'codex'], true)) {
                    continue;
                }
                foreach ($quotaMap as $key => $pct) {
                    [$agent, $profile] = explode('/', (string) $key, 2) + [1 => ''];
                    if ($agent === $entry['agent'] && self::hasRoom($pct, $max)) {
                        return ['key' => (string) $key, 'agent' => $agent, 'profile' => $profile, 'model' => $entry['model'], 'effort' => $entry['effort'], 'tier' => $tier, 'auto_start' => $tier !== 'frontier'];
                    }
                }
            }
        }

        return null;
    }

    /**
     * @param array{session_pct: ?int, week_pct: ?int} $pct
     */
    private static function hasRoom(array $pct, int $max): bool
    {
        $s = $pct['session_pct'] ?? null;
        $w = $pct['week_pct'] ?? null;

        return is_int($s) && is_int($w) && $s >= 0 && $w >= 0 && $s <= 100 && $w <= 100 && $s < $max && $w < $max;
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
