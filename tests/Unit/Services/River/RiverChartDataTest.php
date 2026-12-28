<?php

namespace Tests\Unit\Services\River;

use App\Services\River\RiverChartData;
use Carbon\Carbon;
use Tests\TestCase;

class RiverChartDataTest extends TestCase
{
    private function nowMs(): int
    {
        return Carbon::parse('2026-12-27T23:30:00Z')->getTimestampMs();
    }

    public function test_flow_trends_use_only_recent_observations_and_handle_missing_values(): void
    {
        $now = $this->nowMs();
        $station = ['series' => [['timestamp_unix' => $now - 900_000, 'flow_cms' => 2], ['timestamp_unix' => $now, 'flow_cms' => 3]],
            'forecast_series' => [['timestamp_unix' => $now + 1000, 'flow_cms' => 0]]];
        $service = new RiverChartData;
        $this->assertSame('rising', $service->flowTrend($station, $now));
        $station['series'][1]['flow_cms'] = 1;
        $this->assertSame('falling', $service->flowTrend($station, $now));
        $station['series'][0]['flow_cms'] = 0;
        $station['series'][1]['flow_cms'] = 0;
        $this->assertSame('steady', $service->flowTrend($station, $now));
        foreach ([null, -9999, INF] as $value) {
            $station['series'][1]['flow_cms'] = $value;
            $this->assertSame('unknown', $service->flowTrend($station, $now));
        }
        $station['series'][1]['flow_cms'] = 1;
        $this->assertSame('unknown', $service->flowTrend($station, $now + 7_200_001));
        $station['series'][0]['timestamp_unix'] = $now - 3_600_001;
        $this->assertSame('unknown', $service->flowTrend($station, $now));
        $this->assertSame('unknown', $service->flowTrend($station, $now - 1000));
        $this->assertSame('unknown', $service->flowTrend([], $now));
    }

    public function test_level_and_flow_are_converted_without_changing_the_pool_reference(): void
    {
        $data = (new RiverChartData)->make([
            'level_kind' => 'pool',
            'datum' => 'NOAA reference (datum unspecified)',
            'series' => [['timestamp_unix' => $this->nowMs() - 900_000, 'value' => 1669.31 * 30.48, 'flow_cms' => 0.028316846592 * 1160]],
        ], true, $this->nowMs());
        $this->assertSame('ft', $data['levelUnit']);
        $this->assertSame('cfs', $data['flowUnit']);
        $this->assertSame('Pool elevation', $data['labels']['level']);
        $this->assertSame('NOAA reference (datum unspecified)', $data['datum']);
        $this->assertEqualsWithDelta(1669.31, $data['series'][0]['data'][0]['y'], 0.00001);
        $this->assertEqualsWithDelta(1160, $data['series'][1]['data'][0]['y'], 0.00001);
    }

    public function test_zero_and_missing_values_are_preserved_and_empty_flow_is_omitted(): void
    {
        $station = ['series' => [
            ['timestamp_unix' => $this->nowMs() - 1800_000, 'value' => 0, 'flow_cms' => null],
            ['timestamp_unix' => $this->nowMs() - 900_000, 'value' => null, 'flow_cms' => null],
            ['timestamp_unix' => $this->nowMs(), 'value' => -30.48, 'flow_cms' => null],
        ]];
        $data = (new RiverChartData)->make($station, false, $this->nowMs());
        $this->assertCount(1, $data['series']);
        $this->assertSame([0.0, null, -30.48], array_column($data['series'][0]['data'], 'y'));
        $this->assertSame('cm', $data['levelUnit']);
    }

    public function test_observations_and_forecasts_are_separate_and_expired_forecasts_are_removed(): void
    {
        $data = (new RiverChartData)->make([
            'series' => [
                ['timestamp_unix' => $this->nowMs(), 'value' => 90],
                ['timestamp_unix' => $this->nowMs() + 1000, 'value' => 999],
            ],
            'forecast_series' => [
                ['timestamp_unix' => $this->nowMs() - 1000, 'value' => 999],
                ['timestamp_unix' => $this->nowMs() + 1000, 'value' => 100, 'flow_cms' => 2],
            ],
        ], false, $this->nowMs());
        $this->assertCount(3, $data['series']);
        $this->assertSame([false, true, true], array_column($data['series'], 'forecast'));
        $this->assertSame([90.0], array_column($data['series'][0]['data'], 'y'));
        $this->assertSame([100.0], array_column($data['series'][1]['data'], 'y'));
        $this->assertTrue($data['hasForecast']);
    }

    public function test_old_or_invalid_points_are_removed_and_the_history_is_sorted(): void
    {
        $data = (new RiverChartData)->make(['series' => [
            ['timestamp_unix' => $this->nowMs(), 'value' => 2],
            ['timestamp_unix' => $this->nowMs() - 31 * 86_400_000, 'value' => 999],
            ['timestamp' => 'invalid date', 'value' => 999],
            ['timestamp' => '2026-12-27T20:00:00Z', 'value' => 1],
        ]], false, $this->nowMs());
        $this->assertSame([1.0, 2.0], array_column($data['series'][0]['data'], 'y'));
    }

    public function test_flow_only_data_has_no_level_series_and_empty_data_has_no_chart(): void
    {
        $data = (new RiverChartData)->make(['series' => [['timestamp_unix' => $this->nowMs(), 'value' => null, 'flow_cms' => 0]]], false, $this->nowMs());
        $this->assertCount(1, $data['series']);
        $this->assertSame('flow', $data['series'][0]['kind']);
        $this->assertSame(0.0, $data['series'][0]['data'][0]['y']);
        $empty = (new RiverChartData)->make([], false, $this->nowMs());
        $this->assertSame([], $empty['series']);
        $this->assertFalse($empty['hasForecast']);
    }

    public function test_flood_thresholds_use_display_units_and_ignore_missing_or_sentinel_values(): void
    {
        $station = ['flood_thresholds_cm' => ['action' => 182.88, 'minor' => 243.84, 'moderate' => -9999, 'major' => null]];
        $imperial = (new RiverChartData)->make($station, true, $this->nowMs());
        $this->assertSame(['action', 'minor'], array_column($imperial['floodThresholds'], 'category'));
        $this->assertSame('Minor flood stage', $imperial['floodThresholds'][1]['label']);
        $this->assertEqualsWithDelta(6, $imperial['floodThresholds'][0]['value'], 0.00001);
        $this->assertEqualsWithDelta(8, $imperial['floodThresholds'][1]['value'], 0.00001);
        $metric = (new RiverChartData)->make($station, false, $this->nowMs());
        $this->assertSame(243.84, $metric['floodThresholds'][1]['value']);
        $this->assertSame([], (new RiverChartData)->make([], false, $this->nowMs())['floodThresholds']);
        $station['flood_thresholds_cm'] = ['action' => 0, 'minor' => INF, 'moderate' => 'bad', 'major' => -999];
        $this->assertSame([0.0], array_column((new RiverChartData)->make($station, false, $this->nowMs())['floodThresholds'], 'value'));
    }
}
