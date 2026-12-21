<?php

declare(strict_types=1);
require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/lib/assert.php';
use HostAgent\SessionFlow\FlowService;
use HostAgent\SessionFlow\Thresholds;
$now = 1000000;
$t = Thresholds::fromFile('/nonexistent/burn-thresholds');
$reading = ['captured_at' => $now, 'session_pct' => 60, 'week_pct' => 20, 'session_resets_at' => $now + 7200, 'week_resets_at' => $now + 20000];
$facts = ['context_tokens' => 1000, 'idle_seconds' => 10, 'source' => ['agent' => 'claude', 'profile' => 'work', 'status' => 'idle']];
$burn = ['basis' => 'account snapshots', 'model' => 'opus', 'effort' => 'high', 'per_minute' => 10.0, 'per_step' => 150.0, 'samples' => 3, 'window' => 'session', 'headroom_steps' => 0.25, 'windows' => ['session' => ['per_minute' => 10.0, 'per_step' => 150.0, 'samples' => 3, 'headroom_steps' => 0.25, 'remaining' => 40, 'resets_at' => $now + 7200]]];
$seen = [];
$deps = ['clock' => static fn (): int => $now, 'facts' => static fn (): array => $facts, 'quota' => static fn (): array => $reading, 'receivers' => [], 'thresholds' => $t,
    'burn' => static function (string $account, array $readingArg, array $factsArg, Thresholds $thresholdsArg, int $nowArg) use (&$seen, $burn): array {
        $seen = [$account, $readingArg, $factsArg, $thresholdsArg, $nowArg]; return $burn;
    }];
$r = FlowService::next(['session' => 'test'], $deps);
assert_equal('claude/work', $seen[0] ?? null, 'burn receives source account');
assert_equal($reading, $seen[1] ?? null, 'burn receives provider reading');
assert_equal($now, $seen[4] ?? null, 'burn receives injected clock');
assert_equal($burn, $r['burn'] ?? null, 'next exposes injected burn');
assert_equal('PARK', $r['state'] ?? null, 'injected burn drives next decision');
unset($deps['burn']);
$r = FlowService::next(['session' => 'test'], $deps);
assert_equal('GO', $r['state'], 'missing burn dependency retains old behavior');
test_exit();
