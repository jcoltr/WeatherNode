<?php

namespace App\Services\River;

use App\Models\RiverGauge;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class RiverHistoryService
{
    /** Archive observations only. Repeated polls upsert source corrections. */
    public function ingest(string $provider, array $stations, bool $polled = true): array
    {
        $health = [];
        foreach ($stations as $code => $station) {
            $identity = RiverGauge::firstOrCreate(['provider' => $provider, 'station_code' => (string) $code], [
                'name' => mb_substr($station['name'] ?? (string) $code, 0, 255),
                'river' => mb_substr($station['river'] ?? '', 0, 255),
            ]);
            $health[$code] = DB::transaction(function () use ($identity, $provider, $code, $station, $polled) {
                // App cache-miss fetches and the scheduler can overlap.
                $gauge = RiverGauge::whereKey($identity->id)->lockForUpdate()->firstOrFail();
                if (! $gauge->exists || empty($station['fetch_failed'])) {
                    $gauge->name = mb_substr($station['name'] ?? (string) $code, 0, 255);
                    $gauge->river = mb_substr($station['river'] ?? '', 0, 255);
                }
                if ($polled) {
                    $gauge->last_attempt_at = now();
                }
                $datum = $station['datum'] ?? ($provider === 'rws' ? 'NAP' : 'unspecified');
                $kind = $station['level_kind'] ?? 'stage';
                $points = [];
                if (empty($station['fetch_failed'])) {
                    foreach ($station['series'] ?? [] as $point) {
                        $time = $this->time($point);
                        $level = $this->number($point['value'] ?? null);
                        $flow = $this->number($point['flow_cms'] ?? null);
                        if ($time === null || $time->isFuture() || ($level === null && $flow === null)) {
                            continue;
                        }
                        $points[$time->format('Y-m-d H:i:s')] = ['level_cm' => $level, 'flow_cms' => $flow];
                    }
                }

                $success = $points !== [];
                if ($success) {
                    ksort($points);
                    $snapshot = $station;
                    unset($snapshot['series'], $snapshot['fetch_failed']);
                    $snapshot['provider'] = $provider;
                    $snapshot['station_code'] = (string) $code;
                    $snapshot['datum'] = $datum;
                    $snapshot['level_kind'] = $kind;
                    $snapshot['updated_at'] = Carbon::parse(array_key_last($points), 'UTC')->toIso8601String();
                    $snapshot['level_cm'] = $points[array_key_last($points)]['level_cm'];
                    $snapshot['flow_cms'] = $points[array_key_last($points)]['flow_cms'];
                    if ($gauge->last_observed_at === null || $gauge->last_observed_at->lte(Carbon::parse(array_key_last($points), 'UTC'))) {
                        $gauge->snapshot = $snapshot;
                        $gauge->last_observed_at = array_key_last($points);
                    }
                    if ($polled) {
                        $gauge->last_success_at = now();
                    }
                    $gauge->last_error = null;
                } else {
                    $gauge->last_error = 'Provider refresh failed or supplied no usable observations.';
                }
                $gauge->save();

                if ($success) {
                    $rows = [];
                    foreach ($points as $time => $values) {
                        $rows[] = array_merge($values, [
                            'river_gauge_id' => $gauge->id,
                            'observed_at' => $time,
                            'datum' => $datum,
                            'level_kind' => $kind,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                    }
                    foreach (array_chunk($rows, 50) as $chunk) {
                        DB::table('river_observations')->upsert($chunk, ['river_gauge_id', 'observed_at'], ['level_cm', 'flow_cms', 'datum', 'level_kind', 'updated_at']);
                    }
                }

                return $success;
            }, 3);
        }

        return $health;
    }

    public function time(array $point): ?Carbon
    {
        try {
            $time = is_numeric($point['timestamp_unix'] ?? null)
                ? Carbon::createFromTimestampMs($point['timestamp_unix'], 'UTC')
                : (! empty($point['timestamp']) ? Carbon::parse($point['timestamp'])->utc() : null);

            return $time !== null && $time->year >= 1900 ? $time : null;
        } catch (\Exception) {
            return null;
        }
    }

    private function number(mixed $value): ?float
    {
        return is_numeric($value) && is_finite((float) $value) && ! in_array((float) $value, [-999.0, -9999.0], true) ? (float) $value : null;
    }

    /** Keep plot size bounded while retaining each bucket's extrema. */
    public function series(RiverGauge $gauge, Carbon $from, Carbon $to, int $limit = 1800, bool $maskFlowToReference = false): array
    {
        $rows = $gauge->observations()->whereBetween('observed_at', [$from->utc(), $to->utc()])->orderBy('observed_at')->get();
        $points = $rows->map(fn ($row) => [
            'timestamp' => $row->observed_at->toIso8601String(),
            'timestamp_unix' => $row->observed_at->getTimestampMs(),
            'value' => $row->datum === ($gauge->snapshot['datum'] ?? '') && $row->level_kind === ($gauge->snapshot['level_kind'] ?? 'stage') ? $row->level_cm : null,
            'flow_cms' => ! $maskFlowToReference || ($row->datum === ($gauge->snapshot['datum'] ?? '') && $row->level_kind === ($gauge->snapshot['level_kind'] ?? 'stage')) ? $row->flow_cms : null,
        ])->all();
        if (count($points) <= $limit) {
            return $points;
        }
        $result = [];
        foreach (array_chunk($points, (int) ceil(count($points) / max(1, intdiv($limit, 6)))) as $bucket) {
            $selected = [$bucket[0], $bucket[array_key_last($bucket)]];
            foreach (['value', 'flow_cms'] as $field) {
                $usable = array_values(array_filter($bucket, fn ($point) => $point[$field] !== null));
                if ($usable === []) {
                    continue;
                }
                usort($usable, fn ($a, $b) => $a[$field] <=> $b[$field]);
                $selected[] = $usable[0];
                $selected[] = $usable[array_key_last($usable)];
            }
            foreach ($selected as $point) {
                $result[$point['timestamp_unix']] = $point;
            }
        }
        ksort($result);

        return array_values($result);
    }
}
