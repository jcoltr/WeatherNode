<?php

namespace App\Http\Controllers;

use App\Models\RiverGauge;
use App\Models\Setting;
use App\Services\River\RiverChartData;
use App\Services\River\RiverDataService;
use App\Services\River\RiverHistoryService;
use App\Support\WaterSections;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class RiverController extends Controller
{
    /** Same public access as the Rivers page; refresh reads cache/database only. */
    public function panels(Request $request, RiverDataService $rivers)
    {
        abort_unless(WaterSections::isEnabled('rivers'), 404);
        $request->validate(['units' => ['sometimes', Rule::in(['metric', 'imperial'])]]);

        return response()->view('weather.partials.river-cards', $this->viewData($request, $rivers->stations()))->header('Cache-Control', 'private, no-store');
    }

    public function history(Request $request, RiverDataService $rivers, RiverHistoryService $history)
    {
        [$stations, $gauge, $from, $to] = $this->selection($request, $rivers);
        $chart = null;
        $references = [];
        $reference = '';
        if ($gauge) {
            $references = $gauge->observations()->select('level_kind', 'datum')->distinct()->orderBy('level_kind')->orderBy('datum')->get()
                ->mapWithKeys(fn ($row) => [$row->level_kind.'|'.$row->datum => $row->level_kind.' — '.$row->datum])->all();
            $reference = $request->query('reference', ($gauge->snapshot['level_kind'] ?? 'stage').'|'.($gauge->snapshot['datum'] ?? 'unspecified'));
            if (! isset($references[$reference]) && $references !== []) {
                $reference = array_key_first($references);
            }
            [$kind, $datum] = array_pad(explode('|', $reference, 2), 2, 'unspecified');
            $snapshot = $gauge->snapshot ?? [];
            if (($snapshot['level_kind'] ?? 'stage') !== $kind || ($snapshot['datum'] ?? '') !== $datum) {
                unset($snapshot['flood_thresholds_cm']);
            }
            $snapshot['level_kind'] = $kind;
            $snapshot['datum'] = $datum;
            $gauge->snapshot = $snapshot;
            $station = array_merge($snapshot, [
                'series' => $history->series($gauge, $from->copy(), $to->copy()),
                'forecast_series' => [],
            ]);
            $chart = app(RiverChartData::class)->make($station, $this->units($request) === 'imperial', now()->getTimestampMs(), $from->getTimestampMs(), $to->getTimestampMs());
        }

        return view('weather.river-history', [
            'stations' => $stations,
            'gauge' => $gauge,
            'selectedGauge' => $gauge ? "{$gauge->provider}:{$gauge->station_code}" : '',
            'fromDate' => $request->query('from', now()->timezone(Setting::timezone())->subDays(7)->format('Y-m-d')),
            'toDate' => $request->query('to', now()->timezone(Setting::timezone())->format('Y-m-d')),
            'chart' => $chart,
            'references' => $references,
            'reference' => $reference,
            'units' => $this->units($request),
        ]);
    }

    public function export(Request $request, RiverDataService $rivers)
    {
        [, $gauge, $from, $to] = $this->selection($request, $rivers);
        abort_unless($gauge, 404);
        $imperial = $this->units($request) === 'imperial';

        return response()->streamDownload(function () use ($gauge, $from, $to, $imperial) {
            $output = fopen('php://output', 'w');
            fputcsv($output, ['observed_at_utc', 'provider', 'station_code', 'level_kind', 'datum', 'level', 'level_unit', 'flow', 'flow_unit'], ',', '"', '');
            foreach ($gauge->observations()->whereBetween('observed_at', [$from, $to])->orderBy('observed_at')->cursor() as $row) {
                $text = fn ($value) => preg_match('/^[=+@\-\t\r]/', (string) $value) ? "'".$value : $value;
                fputcsv($output, [
                    $row->observed_at->toIso8601String(), $text($gauge->provider), $text($gauge->station_code), $text($row->level_kind), $text($row->datum),
                    $row->level_cm === null ? '' : round($row->level_cm * ($imperial ? 1 / 30.48 : 1), 6), $imperial ? 'ft' : 'cm',
                    $row->flow_cms === null ? '' : round($row->flow_cms * ($imperial ? 1 / 0.028316846592 : 1), 6), $imperial ? 'cfs' : 'm³/s',
                ], ',', '"', '');
            }
            fclose($output);
        }, 'river-history.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }

    private function selection(Request $request, RiverDataService $rivers): array
    {
        abort_unless(WaterSections::isEnabled('rivers'), 404);
        $stations = $rivers->stations(false, 12, 48);
        $request->validate([
            'gauge' => ['sometimes', 'string', Rule::in(array_keys($stations))],
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d'],
            'units' => ['sometimes', Rule::in(['metric', 'imperial'])],
            'reference' => ['sometimes', 'string', 'max:300'],
        ]);
        $fromDate = $request->query('from', now()->timezone(Setting::timezone())->subDays(7)->format('Y-m-d'));
        $toDate = $request->query('to', now()->timezone(Setting::timezone())->format('Y-m-d'));
        $from = Carbon::createFromFormat('!Y-m-d', $fromDate, Setting::timezone())->utc();
        $to = Carbon::createFromFormat('!Y-m-d', $toDate, Setting::timezone())->endOfDay()->utc();
        $calendarDays = Carbon::parse($fromDate, 'UTC')->diffInDays(Carbon::parse($toDate, 'UTC'));
        if ($from->gt($to) || $calendarDays >= 366) {
            throw ValidationException::withMessages(['from' => 'Choose a range of at most 366 days.']);
        }
        $id = $request->query('gauge', array_key_first($stations));
        $gauge = null;
        if ($id !== null) {
            [$provider, $code] = explode(':', $id, 2);
            $gauge = RiverGauge::where('provider', $provider)->where('station_code', $code)->first();
        }

        return [$stations, $gauge, $from, $to];
    }

    private function viewData(Request $request, array $stations): array
    {
        $imperial = $this->units($request) === 'imperial';

        return [
            'riverData' => $stations,
            'isImperial' => $imperial,
            'nowMs' => now()->getTimestampMs(),
            'unitLabel' => $imperial ? 'ft' : 'cm',
            'levelDecimals' => $imperial ? 2 : 0,
            'toUnit' => fn ($cm) => $cm === null ? null : $cm * ($imperial ? 1 / 30.48 : 1),
            'sstDecimals' => 1,
            'sstUnit' => $imperial ? '°F' : '°C',
            'toSstUnit' => fn ($c) => $c === null ? null : ($imperial ? $c * 9 / 5 + 32 : $c),
            'stationTimezone' => Setting::timezone(),
        ];
    }

    private function units(Request $request): string
    {
        return $request->query('units', Setting::defaultUnit()) === 'imperial' ? 'imperial' : 'metric';
    }
}
