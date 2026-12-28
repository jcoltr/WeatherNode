<?php

namespace App\Services\River;

use Carbon\Carbon;

/** Convert provider time series for display without changing their datum. */
class RiverChartData
{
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

        return [
            'series' => $series,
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
