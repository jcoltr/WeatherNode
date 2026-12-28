<?php

namespace App\Services\River;

use Carbon\Carbon;

/** Convert provider time series for display without changing their datum. */
class RiverChartData
{
    /** Compare recent observations only; forecasts and long gaps cannot establish a flow trend. */
    public function flowTrend(array $station, ?int $nowMs = null): string
    {
        $nowMs ??= now()->getTimestampMs();
        $points = [];
        foreach ($station['series'] ?? [] as $point) {
            $time = $this->timestamp($point);
            if ($time !== null && $time <= $nowMs) {
                $points[$time] = $point['flow_cms'] ?? null;
            }
        }
        ksort($points);
        $times = array_keys($points);
        if (count($times) < 2) {
            return 'unknown';
        }
        $last = array_pop($times);
        $previous = array_pop($times);
        foreach ([$points[$last], $points[$previous]] as $value) {
            if (! is_numeric($value) || ! is_finite((float) $value) || (float) $value < 0) {
                return 'unknown';
            }
        }
        if ($last - $previous > 3_600_000 || $nowMs - $last > 7_200_000) {
            return 'unknown';
        }
        $change = (float) $points[$last] - (float) $points[$previous];

        return abs($change) < 0.000001 ? 'steady' : ($change > 0 ? 'rising' : 'falling');
    }

    public function make(array $station, bool $imperial, ?int $nowMs = null, ?int $fromMs = null, ?int $toMs = null): array
    {
        $nowMs ??= now()->getTimestampMs();
        $series = [];
        foreach ([false => 'series', true => 'forecast_series'] as $forecast => $field) {
            $points = [];
            foreach ($station[$field] ?? [] as $point) {
                $timestamp = $this->timestamp($point);
                if ($timestamp === null || ($forecast ? $timestamp <= $nowMs : ($timestamp > ($toMs ?? $nowMs) || $timestamp < ($fromMs ?? $nowMs - 30 * 86_400_000)))) {
                    continue;
                }
                $points[$timestamp] = $point;
            }
            ksort($points);

            foreach (['level', 'flow'] as $kind) {
                $values = [];
                foreach ($points as $timestamp => $point) {
                    $value = $point[$kind === 'level' ? 'value' : 'flow_cms'] ?? null;
                    $valid = is_numeric($value) && is_finite((float) $value);
                    $values[] = [
                        'x' => $timestamp,
                        'y' => $valid ? (float) $value * ($kind === 'level' ? ($imperial ? 1 / 30.48 : 1) : ($imperial ? 1 / 0.028316846592 : 1)) : null,
                    ];
                }
                if (count(array_filter($values, fn ($point) => $point['y'] !== null)) === 0) {
                    continue;
                }
                $series[] = [
                    'name' => match (true) {
                        $kind === 'level' && ! $forecast => __('Observed level'),
                        $kind === 'level' => __('Forecast level'),
                        ! $forecast => __('Observed flow'),
                        default => __('Forecast flow'),
                    },
                    'kind' => $kind,
                    'forecast' => (bool) $forecast,
                    'data' => $values,
                ];
            }
        }

        $issuedAt = null;
        if (! empty($station['forecast_issued_at'])) {
            try {
                $time = Carbon::parse($station['forecast_issued_at']);
                $issuedAt = $time->year >= 1900 ? $time->toIso8601String() : null;
            } catch (\Exception) {
                // An unknown issue time does not invalidate otherwise usable points.
            }
        }

        $thresholds = [];
        foreach (['action' => __('Action stage'), 'minor' => __('Minor flood stage'), 'moderate' => __('Moderate flood stage'), 'major' => __('Major flood stage')] as $category => $label) {
            $value = $station['flood_thresholds_cm'][$category] ?? null;
            if (is_numeric($value) && is_finite((float) $value) && ! in_array((float) $value, [-999.0, -9999.0], true)) {
                $thresholds[] = ['category' => $category, 'label' => $label, 'value' => (float) $value * ($imperial ? 1 / 30.48 : 1)];
            }
        }

        return [
            'series' => $series,
            'floodThresholds' => $thresholds,
            'nowMs' => $nowMs,
            'rangeStartMs' => $fromMs,
            'rangeEndMs' => $toMs,
            'levelUnit' => $imperial ? 'ft' : 'cm',
            'flowUnit' => $imperial ? 'cfs' : 'm³/s',
            'levelDecimals' => $imperial ? 2 : 0,
            'flowDecimals' => $imperial ? 0 : 2,
            'datum' => $station['datum'] ?? 'NAP',
            'hasForecast' => count(array_filter($series, fn ($item) => $item['forecast'])) > 0,
            'forecastIssuedAt' => $issuedAt,
            'labels' => [
                'level' => ($station['level_kind'] ?? '') === 'pool' ? __('Pool elevation') : __('Water level'),
                'flow' => __('Flow'),
                'now' => __('Now'),
                'empty' => __('No data in the selected time range.'),
                'error' => __('The chart could not be loaded.'),
            ],
        ];
    }

    private function timestamp(array $point): ?int
    {
        if (is_numeric($point['timestamp_unix'] ?? null)) {
            return (int) $point['timestamp_unix'] > 0 ? (int) $point['timestamp_unix'] : null;
        }
        if (empty($point['timestamp'])) {
            return null;
        }
        try {
            $time = Carbon::parse($point['timestamp']);

            return $time->year >= 1900 ? $time->getTimestampMs() : null;
        } catch (\Exception) {
            return null;
        }
    }
}
