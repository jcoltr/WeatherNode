<?php

namespace App\Services\River;

use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * NOAA National Water Prediction Service gauge observations and official forecasts.
 * Stage is relative to gauge zero. Pool levels retain NOAA's reported reference;
 * an unspecified pool datum must never be labelled as gauge zero or sea level.
 * API: https://api.water.noaa.gov/nwps/v1/docs/
 */
class NoaaRiverService
{
    private const API = 'https://api.water.noaa.gov/nwps/v1/gauges';

    public static function normalizeCode(string $code): ?string
    {
        $code = strtoupper(trim($code));

        return preg_match('/^[A-Z0-9]{5}$/D', $code) ? $code : null;
    }

    /** @return array<string, array> One station per NOAA location ID; no API key required. */
    public function fetch(array $stationCodes, array $extraMeta = []): array
    {
        $results = [];
        foreach (array_unique($stationCodes) as $rawCode) {
            $code = is_string($rawCode) ? self::normalizeCode($rawCode) : null;
            if ($code === null || isset($results[$code])) {
                continue;
            }

            $cacheKey = "noaa_river_last_good_{$code}";
            try {
                $metadata = Cache::remember("noaa_river_metadata_{$code}", now()->addDay(), function () use ($code) {
                    $data = Http::acceptJson()->connectTimeout(5)->timeout(15)->get(self::API."/{$code}")->throw()->json();
                    if (! is_array($data) || strtoupper($data['lid'] ?? '') !== $code) {
                        throw new \UnexpectedValueException('Invalid NOAA gauge metadata');
                    }

                    return $data;
                });
                $data = Http::acceptJson()->connectTimeout(5)->timeout(15)->get(self::API."/{$code}/stageflow")->throw()->json();
                if (! is_array($data) || ! is_array($data['observed'] ?? null)) {
                    throw new \UnexpectedValueException('Invalid NOAA stage/flow response');
                }

                $station = $this->parse($code, $metadata, $data);
                if ($station['updated_at'] === null) {
                    throw new \UnexpectedValueException('No usable NOAA observations');
                }
                Cache::put($cacheKey, $station, now()->addDay());
                $results[$code] = $station;
            } catch (\Exception $e) {
                Log::warning('NOAA river gauge fetch failed', ['gauge' => $code, 'error' => $e->getMessage()]);
                // A single failed gauge must not remove the other gauges, or make
                // an old observation appear new by changing its observation time.
                $results[$code] = Cache::get($cacheKey) ?? [
                    'station_code' => $code,
                    'name' => $code,
                    'river' => 'NOAA NWPS',
                    'provider' => 'noaa',
                    'datum' => 'NOAA reference (datum unspecified)',
                    'level_kind' => 'unknown',
                    'level_cm' => null,
                    'flow_cms' => null,
                    'trend' => 'unknown',
                    'flood_category' => 'unknown',
                    'series' => [],
                    'forecast_series' => [],
                    'flood_thresholds_cm' => [],
                    'updated_at' => null,
                    'source_url' => "https://water.noaa.gov/gauges/{$code}",
                ];
                $results[$code]['fetch_failed'] = true;
            }

            $overrides = $extraMeta[$code] ?? $extraMeta[$rawCode] ?? [];
            foreach (['name', 'river'] as $field) {
                $override = trim($overrides[$field] ?? '');
                if ($override !== '' && $override !== '—' && strtoupper($override) !== $code) {
                    $results[$code][$field] = $override;
                }
            }
        }

        return $results;
    }

    private function parse(string $code, array $metadata, array $data): array
    {
        $levelKind = $this->heightKind($data['observed']);
        $observed = array_values(array_filter($this->series($data['observed']), fn ($point) => $point['timestamp_unix'] <= now()->getTimestampMs()));
        $latest = $observed === [] ? null : $observed[array_key_last($observed)];
        $stagePoints = array_values(array_filter($observed, fn ($point) => $point['value'] !== null));
        $trend = 'unknown';
        if (count($stagePoints) >= 2 && $latest['value'] !== null) {
            $last = $stagePoints[array_key_last($stagePoints)];
            $previous = $stagePoints[count($stagePoints) - 2];
            // Do not infer a trend across a long outage or missing interval.
            if ($last['timestamp_unix'] - $previous['timestamp_unix'] <= 3_600_000) {
                $change = $last['value'] - $previous['value'];
                $trend = abs($change) < 0.3048 ? 'steady' : ($change > 0 ? 'rising' : 'falling');
            }
        }

        $thresholds = [];
        foreach (['action', 'minor', 'moderate', 'major'] as $category) {
            $thresholds[$category] = $this->height($metadata['flood']['categories'][$category]['stage'] ?? null, $metadata['flood']['stageUnits'] ?? '');
        }
        $category = 'unknown';
        if (($latest['value'] ?? null) !== null && count(array_filter($thresholds, fn ($v) => $v !== null)) > 0) {
            // An action-only gauge does not define a flood stage. Do not label
            // its reading "below flood stage" when that threshold is unknown.
            $category = $thresholds['minor'] !== null ? 'no_flooding' : ($thresholds['action'] !== null ? 'below_action' : 'unknown');
            foreach ($thresholds as $name => $height) {
                if ($height !== null && $latest['value'] >= $height) {
                    $category = $name;
                }
            }
        }

        // Keep official forecasts separate: they are never observations.
        $forecast = array_values(array_filter($this->series($data['forecast'] ?? []), fn ($point) => $point['timestamp_unix'] > now()->getTimestampMs()));

        return [
            'station_code' => $code,
            'name' => $metadata['name'] ?? $code,
            'river' => explode(' at ', $metadata['name'] ?? $code)[0],
            'provider' => 'noaa',
            'datum' => $levelKind === 'pool' ? 'NOAA reference (datum unspecified)' : 'gauge zero',
            'level_kind' => $levelKind,
            'level_cm' => $latest['value'] ?? null,
            'flow_cms' => $latest['flow_cms'] ?? null,
            'trend' => $trend,
            'flood_category' => $category,
            'flood_thresholds_cm' => $thresholds,
            'series' => $observed,
            'forecast_series' => $forecast,
            'forecast_issued_at' => $data['forecast']['issuedTime'] ?? null,
            'updated_at' => $latest['timestamp'] ?? null,
            'source_url' => "https://water.noaa.gov/gauges/{$code}",
        ];
    }

    private function series(array $product): array
    {
        $heightKind = $this->heightKind($product);
        $points = [];
        foreach (is_array($product['data'] ?? null) ? $product['data'] : [] as $row) {
            if (! is_array($row) || ! is_string($row['validTime'] ?? null) || $row['validTime'] === '') {
                continue;
            }
            try {
                $time = Carbon::parse($row['validTime'])->utc();
            } catch (\Exception) {
                continue;
            }
            if ($time->year < 1900) {
                continue;
            }
            $stage = null;
            $flow = null;
            foreach (['primary', 'secondary'] as $field) {
                $name = strtolower($product[$field.'Name'] ?? '');
                $unit = strtolower($product[$field.'Units'] ?? '');
                if ($heightKind !== 'unknown' && $name === $heightKind) {
                    $stage = $this->height($row[$field] ?? null, $unit);
                } elseif ($name === 'flow') {
                    $flow = $this->flow($row[$field] ?? null, $unit);
                }
            }
            if ($stage === null && $flow === null) {
                continue;
            }
            $points[$time->getTimestampMs()] = [
                'timestamp' => $time->toIso8601String(),
                'timestamp_unix' => $time->getTimestampMs(),
                'value' => $stage,
                'flow_cms' => $flow,
            ];
        }
        ksort($points);

        return array_values($points);
    }

    private function heightKind(array $product): string
    {
        foreach (['primary', 'secondary'] as $field) {
            $name = strtolower($product[$field.'Name'] ?? '');
            if (in_array($name, ['stage', 'pool'], true)) {
                return $name;
            }
        }

        return 'unknown';
    }

    private function number(mixed $value): ?float
    {
        if (! is_numeric($value) || ! is_finite((float) $value) || in_array((float) $value, [-999.0, -9999.0], true)) {
            return null;
        }

        return (float) $value;
    }

    private function height(mixed $value, string $unit): ?float
    {
        $value = $this->number($value);
        $factor = match (strtolower($unit)) {
            'ft' => 30.48,
            'm' => 100,
            'cm' => 1,
            default => null,
        };

        return $value !== null && $factor !== null ? $value * $factor : null;
    }

    private function flow(mixed $value, string $unit): ?float
    {
        $value = $this->number($value);
        $factor = match ($unit) {
            'kcfs' => 28.316846592,
            'cfs' => 0.028316846592,
            'cms', 'm3/s', 'm^3/s' => 1,
            default => null,
        };

        return $value !== null && $value >= 0 && $factor !== null ? $value * $factor : null;
    }
}
