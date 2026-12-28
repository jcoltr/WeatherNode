<?php

namespace App\Services\River;

use App\Models\RiverGauge;
use App\Models\Setting;
use App\Support\MenuFeatureMap;
use App\Support\WaterSections;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/** River charts on the main History page use its existing month selector. */
class RiverHistoryPanels
{
    public function __construct(private RiverDataService $rivers, private RiverHistoryService $history, private RiverChartData $charts) {}

    private function gauges(): Collection
    {
        if (! MenuFeatureMap::enabled('sky_water') || ! WaterSections::isEnabled('rivers')) {
            return collect();
        }
        $configured = $this->rivers->stations(false, 0, 6);
        $selected = Setting::getValue('charts.river_gauges', []);
        $selected = is_array($selected) ? $selected : (json_decode($selected, true) ?? []);

        return RiverGauge::orderBy('provider')->orderBy('station_code')->get()->filter(function ($gauge) use ($configured, $selected) {
            $id = "{$gauge->provider}:{$gauge->station_code}";
            if (! isset($configured[$id]) || ($selected !== [] && ! in_array($id, $selected, true))) {
                return false;
            }
            $gauge->name = $configured[$id]['name'];

            return true;
        })->values();
    }

    public function availableYears(): array
    {
        $years = [];
        foreach ($this->gauges() as $gauge) {
            $bounds = $gauge->observations()->selectRaw('MIN(observed_at) AS first_at, MAX(observed_at) AS last_at')->first();
            if ($bounds?->first_at && $bounds?->last_at) {
                $first = Carbon::parse($bounds->first_at, 'UTC')->timezone(Setting::timezone())->year;
                $last = Carbon::parse($bounds->last_at, 'UTC')->timezone(Setting::timezone())->year;
                $years = array_merge($years, range($first, $last));
            }
        }

        return array_values(array_unique($years));
    }

    public function month(int $year, int $month, bool $imperial): array
    {
        $from = Carbon::create($year, $month, 1, 0, 0, 0, Setting::timezone());
        $to = $from->copy()->endOfMonth()->endOfDay();
        $panels = [];
        foreach ($this->gauges() as $gauge) {
            $references = $gauge->observations()->whereBetween('observed_at', [$from->copy()->utc(), $to->copy()->utc()])
                ->select('level_kind', 'datum')->distinct()->orderBy('level_kind')->orderBy('datum')->get();
            foreach ($references as $reference) {
                $context = clone $gauge;
                $snapshot = $gauge->snapshot ?? [];
                if (($snapshot['level_kind'] ?? 'stage') !== $reference->level_kind || ($snapshot['datum'] ?? '') !== $reference->datum) {
                    unset($snapshot['flood_thresholds_cm']);
                }
                $snapshot['level_kind'] = $reference->level_kind;
                $snapshot['datum'] = $reference->datum;
                $context->snapshot = $snapshot;
                $station = array_merge($snapshot, [
                    'series' => $this->history->series($context, $from->copy(), $to->copy(), 1800, true),
                    'forecast_series' => [],
                ]);
                $chart = $this->charts->make($station, $imperial, now()->getTimestampMs(), $from->getTimestampMs(), $to->getTimestampMs());
                if ($chart['series'] === []) {
                    continue;
                }
                $panels[] = [
                    'name' => $gauge->name,
                    'id' => "{$gauge->provider}:{$gauge->station_code}",
                    'measurementLabel' => in_array('level', array_column($chart['series'], 'kind'), true) ? $chart['labels']['level'] : $chart['labels']['flow'],
                    'chart' => $chart,
                    'parameters' => [
                        'gauge' => "{$gauge->provider}:{$gauge->station_code}",
                        'from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d'),
                        'units' => $imperial ? 'imperial' : 'metric',
                        'reference' => $reference->level_kind.'|'.$reference->datum,
                    ],
                ];
            }
        }

        return $panels;
    }
}
