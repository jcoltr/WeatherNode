<?php

namespace App\Services\River;

use App\Models\RiverGauge;
use App\Models\Setting;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class RiverDataService
{
    public function __construct(private RiverHistoryService $history) {}

    /** Resolve selections without doing catalog/network lookups on API reads. */
    public function configuration(string $provider, bool $discover = false): array
    {
        $meta = RiverProviderRegistry::active()[$provider];
        $selected = RiverProviderRegistry::getSetting($provider, 'stations', null);
        $selected = is_string($selected) ? json_decode($selected, true) : $selected;
        if (! is_array($selected) || $selected === []) {
            $selected = $discover ? RiverProviderRegistry::defaultStations($provider)
                : ($meta['default_stations'] ?? (isset($meta['catalog_service']) ? array_keys(Cache::get(RiverProviderRegistry::cacheKey($provider), [])) : []));
            if (! $discover && $selected === [] && isset($meta['catalog_service']) && ! isset($meta['default_stations'])) {
                $selected = RiverGauge::where('provider', $provider)->pluck('station_code')->all();
            }
        }
        $custom = RiverProviderRegistry::getSetting($provider, 'custom_stations', []);
        $custom = is_string($custom) ? (json_decode($custom, true) ?? []) : $custom;
        $extra = [];
        foreach ($custom as $entry) {
            $code = $entry['code'] ?? '';
            if (is_string($code) && $code !== '') {
                $selected[] = $code;
                $extra[$code] = ['name' => $entry['name'] ?? $code, 'river' => $entry['river'] ?? '—'];
            }
        }
        $codes = array_values(array_unique(array_filter($selected, fn ($code) => is_string($code) && $code !== '' && ! is_numeric($code))));

        return [$codes, $extra];
    }

    public function pollProvider(string $provider, int $ttl = 45): array
    {
        [$codes, $extra] = $this->configuration($provider, true);
        $meta = RiverProviderRegistry::active()[$provider];
        try {
            if (isset($meta['catalog_service'])) {
                $extra = array_merge(app($meta['catalog_service'])->getRiverStations(), $extra);
            }
            $data = $codes === [] ? [] : app($meta['service'])->fetch($codes, $extra);
        } catch (\Throwable $error) {
            Log::warning('River provider refresh failed', ['provider' => $provider, 'error' => $error->getMessage()]);
            $data = [];
        }
        foreach ($codes as $code) {
            if (! isset($data[$code])) {
                $data[$code] = ['name' => $extra[$code]['name'] ?? $code, 'river' => $extra[$code]['river'] ?? '', 'fetch_failed' => true];
            }
        }
        $health = $this->history->ingest($provider, $data);
        Cache::put(RiverProviderRegistry::cacheKey($provider), $data, now()->addMinutes($ttl));

        return ['data' => $data, 'health' => $health];
    }

    /** Read cached/persisted data; only full page loads may fetch on cache miss. */
    public function stations(bool $fetchOnMiss = false, int $hours = 720, int $limit = 1800): array
    {
        $result = [];
        foreach (RiverProviderRegistry::active() as $provider => $meta) {
            if (! RiverProviderRegistry::getSetting($provider, 'enabled', false)) {
                continue;
            }
            $cached = Cache::get(RiverProviderRegistry::cacheKey($provider));
            if ($fetchOnMiss && ! $cached) {
                $cached = $this->pollProvider($provider, 30)['data'];
            }
            [$codes, $extra] = $this->configuration($provider, $fetchOnMiss);
            $gauges = RiverGauge::where('provider', $provider)->whereIn('station_code', $codes)->get()->keyBy('station_code');
            // Import a pre-upgrade warm cache once; API/widget reads never write.
            if ($fetchOnMiss && $cached && $gauges->count() < count($codes)) {
                $this->history->ingest($provider, array_diff_key(array_intersect_key($cached, array_flip($codes)), $gauges->all()), false);
                $gauges = RiverGauge::where('provider', $provider)->whereIn('station_code', $codes)->get()->keyBy('station_code');
            }
            foreach ($codes as $code) {
                $gauge = $gauges[$code] ?? null;
                $station = $gauge?->snapshot ?? ($cached[$code] ?? []);
                $station = array_merge([
                    'name' => $gauge?->name ?? $code, 'river' => $gauge?->river ?? '',
                    'level_cm' => null, 'flow_cms' => null, 'trend' => 'unknown', 'flood_category' => 'unknown',
                    'datum' => $provider === 'rws' ? 'NAP' : 'unspecified', 'level_kind' => 'unknown',
                    'series' => [], 'forecast_series' => [], 'updated_at' => null,
                    'source_url' => $provider === 'noaa' ? "https://water.noaa.gov/gauges/{$code}" : $meta['source_url'],
                ], $station);
                $station['provider'] = $provider;
                $station['station_code'] = $code;
                $station['fetch_failed'] = $gauge ? $gauge->last_error !== null : ! empty($cached[$code]['fetch_failed']);
                if ($gauge) {
                    $station['name'] = $gauge->name;
                    $station['river'] = $gauge->river;
                    $station['series'] = $this->history->series($gauge, now()->subHours($hours), now(), $limit);
                }
                foreach (['name', 'river'] as $field) {
                    $value = trim($extra[$code][$field] ?? '');
                    if ($value !== '' && $value !== '—' && $value !== $code) {
                        $station[$field] = $value;
                    }
                }
                $station['stale'] = ! $station['updated_at'] || Carbon::parse($station['updated_at'])->lt(now()->subHours(2));
                $result["{$provider}:{$code}"] = $station;
            }
        }

        return $result;
    }

    public function widget(): array
    {
        $selected = Setting::getValue('widgets.rivers.gauges', []);
        $selected = is_string($selected) ? (json_decode($selected, true) ?? []) : $selected;
        $stations = $this->stations(false, 12, 48);
        if ($selected !== []) {
            $stations = array_intersect_key($stations, array_flip($selected));
        }
        $result = [];
        foreach (array_slice($stations, 0, 8, true) as $id => $station) {
            $summary = array_intersect_key($station, array_flip(['provider', 'station_code', 'name', 'river', 'level_cm', 'flow_cms', 'datum', 'level_kind', 'trend', 'flood_category', 'updated_at', 'fetch_failed', 'stale']));
            $summary['id'] = $id;
            $summary['sparkline'] = array_map(fn ($point) => ['x' => $point['timestamp_unix'], 'y' => $point['value']], $station['series']);
            $result[] = $summary;
        }

        return $result;
    }

    public function health(): array
    {
        return RiverGauge::orderBy('provider')->orderBy('station_code')->get()->map(fn ($gauge) => [
            'id' => "{$gauge->provider}:{$gauge->station_code}",
            'name' => $gauge->name,
            'observed_at' => $gauge->last_observed_at?->toIso8601String(),
            'attempted_at' => $gauge->last_attempt_at?->toIso8601String(),
            'succeeded_at' => $gauge->last_success_at?->toIso8601String(),
            'error' => $gauge->last_error,
            'stale' => $gauge->last_observed_at === null || $gauge->last_observed_at->lt(now()->subHours(2)),
            'observations' => $gauge->observations()->count(),
        ])->all();
    }
}
