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
}
