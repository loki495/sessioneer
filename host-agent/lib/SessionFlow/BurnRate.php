<?php

declare(strict_types=1);

namespace HostAgent\SessionFlow;

final class BurnRate
{
    /**
     * @param array<mixed> $samples
     * @param array<string, mixed> $current
     * @return array<string, mixed>
     */
    public static function estimate(array $samples, array $current, Thresholds $t, int $now, ?string $model = null, ?string $effort = null): array
    {
        $result = ['basis' => 'account snapshots', 'model' => $model, 'effort' => $effort, 'per_minute' => null, 'per_step' => null, 'samples' => 0, 'window' => null, 'headroom_steps' => null, 'windows' => []];
        $capture = $current['captured_at'] ?? null;
        if (!is_int($capture) || $capture <= 0 || $capture > $now || $capture < $now - $t->get('BURN_MAX_AGE_SECONDS') || $capture < $now - $t->get('BURN_HISTORY_SECONDS')) {
            return $result;
        }
        $rows = [];
        foreach ($samples as $sample) {
            if (!is_array($sample) || !is_int($sample['captured_at'] ?? null) || $sample['captured_at'] <= 0) {
                return $result;
            }
            if ($sample['captured_at'] <= $capture && $sample['captured_at'] >= $now - $t->get('BURN_HISTORY_SECONDS')) {
                $rows[$sample['captured_at']] = $sample;
            }
        }
        $rows[$capture] = $current;
        krsort($rows);
        foreach (['session' => 'session', 'week_all' => 'week'] as $window => $prefix) {
            $suffix = [];
            $previous = null;
            foreach ($rows as $row) {
                $pct = $row[$prefix . '_pct'] ?? null;
                $reset = $row[$prefix . '_resets_at'] ?? null;
                if (!is_int($pct) || $pct < 0 || $pct > 100 || !is_int($reset) || $reset <= $now || ($previous !== null && ($reset !== $previous[$prefix . '_resets_at'] || $pct > $previous[$prefix . '_pct'] || $previous['captured_at'] - $row['captured_at'] > $t->get('BURN_MAX_AGE_SECONDS')))) {
                    break;
                }
                $suffix[] = $row;
                $previous = $row;
            }
            $count = count($suffix);
            if ($count < $t->get('BURN_MIN_SAMPLES')) {
                continue;
            }
            $first = $suffix[$count - 1];
            $span = $capture - $first['captured_at'];
            if ($span < $t->get('BURN_MIN_SPAN_SECONDS')) {
                continue;
            }
            $rate = ($current[$prefix . '_pct'] - $first[$prefix . '_pct']) * 60.0 / $span;
            $step = $rate * $t->get('BURN_STEP_MINUTES');
            $remaining = 100 - $current[$prefix . '_pct'];
            $entry = ['per_minute' => $rate, 'per_step' => $step, 'samples' => $count, 'headroom_steps' => $step > 0 ? $remaining / $step : null, 'remaining' => $remaining, 'resets_at' => $current[$prefix . '_resets_at']];
            $result['windows'][$window] = $entry;
            if ($result['window'] === null || ($entry['headroom_steps'] !== null && ($result['headroom_steps'] === null || $entry['headroom_steps'] < $result['headroom_steps']))) {
                foreach (['per_minute', 'per_step', 'samples', 'headroom_steps'] as $key) {
                    $result[$key] = $entry[$key];
                }
                $result['window'] = $window;
            }
        }
        return $result;
    }
}
