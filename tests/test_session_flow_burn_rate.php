<?php

declare(strict_types=1);

spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'HostAgent\\')) {
        $file = __DIR__ . '/../host-agent/lib/' . str_replace('\\', '/', substr($class, 10)) . '.php';
        if (is_file($file)) require $file;
    }
});
require __DIR__ . '/lib/assert.php';

use HostAgent\SessionFlow\BurnRate;
use HostAgent\SessionFlow\Thresholds;

$now = 1000000;
$t = Thresholds::fromFile('/nonexistent/burn-thresholds');
$sample = static fn (int $time, ?int $s, ?int $w, ?int $sr = 1007200, ?int $wr = 1060000): array => [
    'captured_at' => $time, 'session_pct' => $s, 'week_pct' => $w,
    'session_resets_at' => $sr, 'week_resets_at' => $wr,
];
$a = $sample($now - 120, 50, 20);
$b = $sample($now - 60, 60, 21);
$c = $sample($now, 70, 22);
$estimate = static fn (array $history, array $current, ?string $model = null, ?string $effort = null): array => BurnRate::estimate($history, $current, $t, $now, $model, $effort);
$r = $estimate([$a, $b, $c], $c, 'opus', 'high');
assert_equal('account snapshots', $r['basis'], 'basis identifies account-wide data');
assert_equal('opus', $r['model'], 'model is metadata');
assert_equal('high', $r['effort'], 'effort is metadata');
assert_equal('session', $r['window'], 'smallest finite headroom wins');
assert_equal(3, $r['samples'], 'current timestamp deduplicated');
assert_true(abs($r['per_minute'] - 10.0) < 0.000001, 'measured rate in percentage points per minute');
assert_true(abs($r['headroom_steps'] - 0.2) < 0.000001, 'headroom uses unrounded measured rate');
$r2 = $estimate([$a, $b], $c, 'haiku', 'low');
assert_equal($r['headroom_steps'], $r2['headroom_steps'], 'metadata does not multiply cost');
$zero = $sample($now, 50, 20);
$z = $estimate([$a, $sample($now - 60, 50, 20)], $zero);
assert_equal('session', $z['window'], 'first zero burn window selected');
assert_equal(null, $z['headroom_steps'], 'zero burn has unlimited headroom');
assert_true($z['per_step'] == 0.0, 'zero burn remains a valid estimate');
foreach ([
    'few samples' => [[$a], $c],
    'future current' => [[$a, $b], $sample($now + 1, 70, 22)],
    'stale current' => [[$sample($now - 600, 50, 20), $sample($now - 500, 60, 21)], $sample($now - 400, 70, 22)],
    'reset changed' => [[$a, $b], $sample($now, 70, 22, 1007300, 1060100)],
    'decrease' => [[$a, $b], $sample($now, 10, 10)],
    'gap' => [[$sample($now - 500, 40, 10), $a], $c],
    'missing resets' => [[$a, $b], $sample($now, 70, 22, null, null)],
] as $label => [$history, $current]) {
    $bad = $estimate($history, $current);
    assert_equal([], $bad['windows'], "$label: no valid window");
    assert_equal(0, $bad['samples'], "$label: no summary samples");
}
$independent = $estimate([$a, $b], $sample($now, 10, 22));
assert_equal('week_all', $independent['window'], 'decreasing session does not discard valid week');
assert_true(!isset($independent['windows']['session']), 'broken window excluded');
$duplicate = $estimate([$a, $b, $sample($now, 99, 99), $sample($now + 1, 100, 100)], $c);
assert_true(abs($duplicate['per_minute'] - 10.0) < 0.000001, 'current wins duplicate and later history ignored');

$short = $estimate([$sample($now - 60, 50, 20), $sample($now - 30, 60, 21)], $c);
assert_equal([], $short['windows'], 'minimum span required even with three samples');
$outside = $estimate([$sample($now - 1900, 1, 1), $sample($now - 1850, 2, 2)], $c);
assert_equal([], $outside['windows'], 'history outside cutoff excluded');
foreach (['captured_at' => 'bad', 'session_pct' => 101, 'session_resets_at' => null] as $field => $value) {
    $bad = $c; $bad[$field] = $value;
    if ($field !== 'captured_at') { $bad['week_pct'] = null; }
    assert_equal([], $estimate([$a, $b], $bad)['windows'], "malformed current $field rejected");
}
$path = tempnam(sys_get_temp_dir(), 'burn-config-');
file_put_contents($path, "BURN_STEP_MINUTES=30\nBURN_MIN_SAMPLES=2\nBURN_MIN_SPAN_SECONDS=60\n");
$custom = Thresholds::fromFile($path);
$customResult = BurnRate::estimate([$b], $c, $custom, $now);
assert_true(abs($customResult['per_step'] - 300.0) < 0.000001, 'configured step minutes and minimum samples applied');
@unlink($path);
test_exit();
