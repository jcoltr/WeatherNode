<?php

namespace Tests\Feature\Water;

use App\Models\Setting;
use App\Models\User;
use App\Services\River\RiverHistoryService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class RiverMainHistoryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(Carbon::parse('2027-01-02T12:00:00Z'));
        Setting::setValue('station.timezone', 'America/New_York');
        Setting::setValue('rivers.noaa.enabled', true, 'boolean', 'rivers');
        Setting::setValue('rivers.noaa.custom_stations', '[{"code":"CPHT1"},{"code":"BRDG1"}]', 'string', 'rivers');
        Setting::setValue('charts.day_visible', ['rivers'], 'json', 'display');
        Http::preventStrayRequests();
    }

    private function archive(string $code = 'CPHT1', array $changes = []): void
    {
        $pool = $code === 'BRDG1';
        app(RiverHistoryService::class)->ingest('noaa', [$code => array_replace([
            'name' => $pool ? 'Blue Ridge' : 'Copperhill', 'river' => 'Toccoa',
            'level_kind' => $pool ? 'pool' : 'stage', 'datum' => $pool ? 'NOAA reference (datum unspecified)' : 'gauge zero',
            'flood_thresholds_cm' => ['minor' => 243.84],
            'series' => [['timestamp' => '2026-12-27T12:00:00Z', 'value' => $pool ? 1669.31 * 30.48 : 91.44, 'flow_cms' => $pool ? null : 28.316846592]],
            'forecast_series' => [['timestamp_unix' => now()->addDay()->getTimestampMs(), 'value' => 999]],
        ], $changes)]);
    }

    public function test_main_history_shows_archived_gauges_in_the_selected_month_without_fetching(): void
    {
        $this->archive();
        $this->archive('BRDG1');
        $response = $this->get(route('history', ['year' => 2026, 'month' => 12, 'units' => 'imperial']))
            ->assertOk()->assertSee('id="river-history"', false)->assertSee('Copperhill')->assertSee('Blue Ridge');
        $panels = collect($response->viewData('riverHistoryPanels'))->keyBy('id');
        $stage = $panels['noaa:CPHT1']['chart'];
        $pool = $panels['noaa:BRDG1']['chart'];
        $this->assertSame('ft', $stage['levelUnit']);
        $this->assertEqualsWithDelta(3, $stage['series'][0]['data'][0]['y'], 0.00001);
        $this->assertEqualsWithDelta(1000, $stage['series'][1]['data'][0]['y'], 0.00001);
        $this->assertEqualsWithDelta(1669.31, $pool['series'][0]['data'][0]['y'], 0.00001);
        $this->assertFalse($stage['hasForecast']);
        $this->assertEqualsWithDelta(8, $stage['floodThresholds'][0]['value'], 0.00001);
        $this->assertCount(1, $pool['series']);
        Http::assertNothingSent();
    }

    public function test_main_history_month_bounds_use_the_station_timezone(): void
    {
        $this->archive('CPHT1', ['series' => [
            ['timestamp' => '2026-12-01T04:59:00Z', 'value' => 1],
            ['timestamp' => '2026-12-01T05:00:00Z', 'value' => 2],
            ['timestamp' => '2027-01-01T04:59:00Z', 'value' => 3],
            ['timestamp' => '2027-01-01T05:00:00Z', 'value' => 4],
        ]]);
        $response = $this->get(route('history', ['year' => 2026, 'month' => 12, 'units' => 'metric']))->assertOk();
        $chart = $response->viewData('riverHistoryPanels')[0]['chart'];
        $this->assertSame([2.0, 3.0], array_column($chart['series'][0]['data'], 'y'));
        $this->assertSame(Carbon::parse('2026-12-01T05:00:00Z')->getTimestampMs(), $chart['rangeStartMs']);
    }

    public function test_flow_only_history_has_no_level_series(): void
    {
        $this->archive('CPHT1', ['level_kind' => 'unknown', 'series' => [['timestamp' => '2026-12-27T12:00:00Z', 'flow_cms' => 28.316846592]]]);
        $response = $this->get(route('history', ['year' => 2026, 'month' => 12, 'units' => 'imperial']))->assertOk();
        $panel = $response->viewData('riverHistoryPanels')[0];
        $this->assertSame('Flow', $panel['measurementLabel']);
        $this->assertCount(1, $panel['chart']['series']);
        $this->assertSame('flow', $panel['chart']['series'][0]['kind']);
        $this->assertEqualsWithDelta(1000, $panel['chart']['series'][0]['data'][0]['y'], 0.00001);
    }

    public function test_chart_toggle_and_gauge_selection_are_independent_of_the_dashboard_widget(): void
    {
        $this->archive();
        $this->archive('BRDG1');
        Setting::setValue('charts.river_gauges', ['noaa:CPHT1'], 'json', 'display');
        Setting::setValue('widgets.rivers.gauges', ['noaa:BRDG1'], 'json', 'widgets');
        $this->get(route('history', ['year' => 2026, 'month' => 12]))->assertOk()->assertSee('Copperhill')->assertDontSee('Blue Ridge');
        Setting::setValue('charts.day_visible', ['temperature'], 'json', 'display');
        $this->get(route('history'))->assertOk()->assertDontSee('id="river-history"', false);
    }

    public function test_admin_chart_settings_offer_the_river_toggle_and_gauge_picker(): void
    {
        $this->archive();
        $this->archive('BRDG1');
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $this->get(route('admin.settings.charts'))->assertOk()->assertSee('River Levels &amp; Flow', false)->assertSee('Gauges to show on History')->assertSee('noaa:CPHT1');
        $this->post(route('admin.settings.charts.update'), [
            'enabled_charts' => ['temperature', 'rivers'], 'river_chart_gauges_submitted' => '1', 'river_gauges' => ['noaa:BRDG1'],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(['temperature', 'rivers'], Setting::getValue('charts.day_visible'));
        $this->assertSame(['noaa:BRDG1'], Setting::getValue('charts.river_gauges'));
        $this->get(route('history', ['year' => 2026, 'month' => 12]))->assertOk()->assertSee('Blue Ridge')->assertDontSee('Copperhill');
    }

    public function test_invalid_gauge_selection_is_rejected_and_old_form_submissions_preserve_it(): void
    {
        $this->archive();
        Setting::setValue('charts.river_gauges', ['noaa:CPHT1'], 'json', 'display');
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $this->post(route('admin.settings.charts.update'), [
            'enabled_charts' => ['rivers'], 'river_chart_gauges_submitted' => '1', 'river_gauges' => ['noaa:BAD01'],
        ])->assertSessionHasErrors('river_gauges.0');
        $this->assertSame(['noaa:CPHT1'], Setting::getValue('charts.river_gauges'));
        $this->post(route('admin.settings.charts.update'), ['enabled_charts' => []])->assertRedirect();
        $this->assertSame(['noaa:CPHT1'], Setting::getValue('charts.river_gauges'));
    }

    public function test_archive_only_years_are_available_when_weather_summaries_are_empty(): void
    {
        $this->archive('CPHT1', ['series' => [['timestamp' => '2023-03-15T12:00:00Z', 'value' => 30.48]]]);
        $response = $this->get(route('history', ['year' => 2023, 'month' => 3]))->assertOk()->assertSee('Copperhill');
        $this->assertContains(2023, array_map('intval', $response->viewData('availableYears')));
        $this->get(route('history', ['year' => 2023, 'month' => 4]))->assertOk()->assertSee('No stored river observations for the selected month and gauges.');
    }

    public function test_different_level_references_get_separate_monthly_panels(): void
    {
        $this->archive();
        $this->archive('CPHT1', ['datum' => 'revised gauge zero', 'series' => [['timestamp' => '2026-12-28T12:00:00Z', 'value' => 100]]]);
        $response = $this->get(route('history', ['year' => 2026, 'month' => 12]))->assertOk();
        $panels = $response->viewData('riverHistoryPanels');
        $this->assertCount(2, $panels);
        foreach ($panels as $panel) {
            $heights = array_filter($panel['chart']['series'][0]['data'], fn ($point) => $point['y'] !== null);
            $this->assertCount(1, $heights);
            $this->assertCount(str_ends_with($panel['parameters']['reference'], 'revised gauge zero') ? 1 : 0, $panel['chart']['floodThresholds']);
        }
        $this->get(route('water.rivers.history', ['gauge' => 'noaa:CPHT1', 'from' => '2026-12-01', 'to' => '2026-12-31', 'reference' => 'stage|gauge zero']))
            ->assertOk()->assertViewHas('chart', fn ($chart) => $chart['floodThresholds'] === []);
    }

    public function test_disabled_water_feature_and_invalid_month_are_handled(): void
    {
        $this->archive();
        Setting::setValue('navigation.sky_water_enabled', false, 'boolean');
        $this->get(route('history'))->assertOk()->assertDontSee('id="river-history"', false);
        $this->getJson(route('history', ['month' => 13]))->assertUnprocessable();
        Http::assertNothingSent();
    }
}
