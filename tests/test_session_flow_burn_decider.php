<?php

declare(strict_types=1);
require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/lib/assert.php';
use HostAgent\SessionFlow\FlowDecider;
use HostAgent\SessionFlow\Thresholds;

$now = 1000000;
$t = Thresholds::fromFile('/nonexistent/burn-thresholds');
$facts = ['source' => ['session' => 'cc-a', 'agent' => 'claude', 'profile' => 'personal', 'status' => 'idle'], 'context_tokens' => 1000, 'idle_seconds' => 10, 'quota' => ['session_pct' => 10, 'week_pct' => 10, 'resets_at' => null]];
$burn = static fn (float $steps): array => ['basis' => 'account snapshots', 'model' => 'opus', 'effort' => 'high', 'per_minute' => 1.0, 'per_step' => 15.0, 'samples' => 3, 'window' => 'session', 'headroom_steps' => $steps, 'windows' => ['session' => ['per_minute' => 1.0, 'per_step' => 15.0, 'samples' => 3, 'headroom_steps' => $steps, 'remaining' => 10, 'resets_at' => 1007200]]];
$decide = static fn (array $f, array $receivers = [], ?string $intent = null): array => FlowDecider::decide($f, $receivers, $t, $intent, $now);
$r = $decide($facts);
assert_true(array_key_exists('burn', $r) && $r['burn'] === null, 'absent burn explicitly null');
foreach ([[2.0, 'GO'], [1.999999, 'WARM_TIGHT'], [1.0, 'WARM_TIGHT'], [0.999999, 'PARK']] as [$steps, $state]) {
    $f = $facts; $f['burn'] = $burn($steps);
    $r = $decide($f);
    assert_equal($state, $r['state'], "headroom $steps boundary");
    assert_equal($f['burn'], $r['burn'], 'decision exposes burn');
    if ($steps < 2) assert_equal('quota', $r['trigger'], 'burn trigger is quota');
}
$f = $facts; $f['burn'] = $burn(0.5);
$r = $decide($f);
assert_equal(1007200, $r['reset_at'], 'burn uses limiting window reset');
assert_contains('burn', strtolower($r['why']), 'explanation names burn');
assert_equal('ROTATE', $decide($f, ['codex/default' => ['session_pct' => 1, 'week_pct' => 1]])['state'], 'burn high rotates to available receiver');
assert_equal('DONE', $decide($f, [], 'done')['state'], 'done wins over burn');
assert_equal('PARK', $decide($f, [], 'wait')['state'], 'park wins over wait');
$f['burn'] = $burn(1.5);
assert_equal('CHECKPOINT', $decide($f, [], 'step-end')['state'], 'step end checkpoints tight burn');
assert_equal('WAIT', $decide($f, [], 'wait')['state'], 'wait wins over tight burn');
$f['quota']['session_pct'] = 90; $f['burn'] = $burn(4.0);
assert_equal('PARK', $decide($f)['state'], 'fixed quota floor remains enforced');
$f['quota']['session_pct'] = 80;
assert_equal('WARM_TIGHT', $decide($f)['state'], 'fixed warning floor remains enforced');
foreach ([NAN, INF, -INF] as $invalid) {
    $f = $facts; $f['burn'] = $burn($invalid);
    assert_equal('GO', $decide($f)['state'], 'nonfinite headroom cannot force state');
}
$path = tempnam(sys_get_temp_dir(), 'burn-thresholds-');
file_put_contents($path, "BURN_HEADROOM_MULTIPLIER=4\nBURN_PARK_MULTIPLIER=2\n");
$custom = Thresholds::fromFile($path);
$f = $facts; $f['burn'] = $burn(3.0);
assert_equal('WARM_TIGHT', FlowDecider::decide($f, [], $custom, null, $now)['state'], 'custom warning multiplier');
$f['burn'] = $burn(1.5);
assert_equal('PARK', FlowDecider::decide($f, [], $custom, null, $now)['state'], 'custom park multiplier');
file_put_contents($path, "BURN_STEP_MINUTES=0\nBURN_MIN_SAMPLES=-1\nBURN_MAX_AGE_SECONDS=bad\nBURN_HEADROOM_MULTIPLIER=1\nBURN_PARK_MULTIPLIER=2\n");
$invalid = Thresholds::fromFile($path);
foreach (['BURN_STEP_MINUTES' => 15, 'BURN_MIN_SAMPLES' => 3, 'BURN_MAX_AGE_SECONDS' => 300, 'BURN_HEADROOM_MULTIPLIER' => 2, 'BURN_PARK_MULTIPLIER' => 1] as $key => $default) {
    assert_equal($default, $invalid->get($key), "invalid $key defaults");
}
assert_true(count($invalid->warnings()) >= 4, 'invalid and inverted settings warn');
@unlink($path);
test_exit();
