<?php

namespace Tests\Feature\Water;

use App\Models\RiverGauge;
use App\Models\RiverObservation;
use App\Models\Setting;
use App\Models\User;
use App\Services\Dashboard\DashboardPayloadService;
use App\Services\River\RiverDataService;
use App\Services\River\RiverHistoryService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class RiverArchiveTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(Carbon::parse('2026-12-28T12:00:00Z'));
        Setting::setValue('station.timezone', 'America/New_York');
        Setting::setValue('waves.enabled', false, 'boolean');
        Setting::setValue('rivers.noaa.enabled', true, 'boolean', 'rivers');
        Setting::setValue('rivers.noaa.custom_stations', '[{"code":"CPHT1"}]', 'string', 'rivers');
        Http::preventStrayRequests();
    }

    private function station(array $changes = []): array
    {
        return array_replace([
            'name' => 'Copperhill', 'river' => 'Toccoa', 'provider' => 'noaa', 'station_code' => 'CPHT1',
            'level_cm' => 91.44, 'flow_cms' => 28.316846592,
            'datum' => 'gauge zero', 'level_kind' => 'stage', 'trend' => 'rising', 'flood_category' => 'no_flooding',
            'updated_at' => '2026-12-28T11:45:00Z', 'source_url' => 'https://water.noaa.gov/gauges/CPHT1',
            'series' => [
                ['timestamp' => '2026-12-28T11:30:00Z', 'value' => 60.96, 'flow_cms' => 14.158423296],
                ['timestamp' => '2026-12-28T11:45:00Z', 'value' => 91.44, 'flow_cms' => 28.316846592],
            ],
            'forecast_series' => [['timestamp' => '2026-12-28T18:00:00Z', 'timestamp_unix' => Carbon::parse('2026-12-28T18:00:00Z')->getTimestampMs(), 'value' => 121.92, 'flow_cms' => 56.633693184]],
        ], $changes);
    }

    private function archive(array $changes = []): RiverGauge
    {
        app(RiverHistoryService::class)->ingest('noaa', ['CPHT1' => $this->station($changes)]);

        return RiverGauge::firstOrFail();
    }

    public function test_repeated_polls_upsert_corrections_without_archiving_forecasts(): void
    {
        $this->archive();
        $station = $this->station();
        $station['series'][0]['value'] = 61;
        app(RiverHistoryService::class)->ingest('noaa', ['CPHT1' => $station]);
        $this->assertSame(2, RiverObservation::count());
        $this->assertSame(61.0, RiverObservation::orderBy('observed_at')->first()->level_cm);
        $this->assertSame(0, RiverObservation::where('observed_at', '>', now())->count());
    }

    public function test_cache_clear_preserves_observations_and_read_only_apis_do_not_fetch(): void
    {
        $this->archive();
        Cache::flush();
        $stations = app(RiverDataService::class)->stations();
        $this->assertSame(91.44, $stations['noaa:CPHT1']['level_cm']);
        $this->assertCount(2, $stations['noaa:CPHT1']['series']);
        $this->get(route('water.rivers.panels', ['units' => 'imperial']))->assertOk()->assertSee('3.00')->assertSee('data-river-forecast-hours', false);
        Http::assertNothingSent();
    }

    public function test_a_failed_refresh_keeps_the_last_observation_and_success_time(): void
    {
        $gauge = $this->archive();
        $success = $gauge->last_success_at->toIso8601String();
        $this->travel(3)->hours();
        $result = app(RiverHistoryService::class)->ingest('noaa', ['CPHT1' => $this->station(['fetch_failed' => true])]);
        $this->assertFalse($result['CPHT1']);
        $gauge->refresh();
        $this->assertSame($success, $gauge->last_success_at->toIso8601String());
        $this->assertSame('2026-12-28T11:45:00+00:00', $gauge->last_observed_at->toIso8601String());
        $this->assertNotNull($gauge->last_error);
        $station = app(RiverDataService::class)->stations()['noaa:CPHT1'];
        $this->assertTrue($station['fetch_failed']);
        $this->assertTrue($station['stale']);
        $this->assertSame(2, RiverObservation::count());
    }

    public function test_a_late_old_batch_does_not_replace_the_current_snapshot(): void
    {
        $this->archive();
        $old = $this->station(['level_cm' => 1, 'series' => [['timestamp' => '2026-12-27T00:00:00Z', 'value' => 1]]]);
        app(RiverHistoryService::class)->ingest('noaa', ['CPHT1' => $old]);
        $this->assertSame(91.44, app(RiverDataService::class)->stations()['noaa:CPHT1']['level_cm']);
        $this->assertSame(3, RiverObservation::count());
    }

    public function test_invalid_and_future_points_are_not_stored_but_zero_and_negative_stage_are(): void
    {
        $this->archive(['series' => [
            ['timestamp' => '2026-12-28T10:00:00Z', 'value' => 0, 'flow_cms' => 0],
            ['timestamp' => '2026-12-28T11:00:00Z', 'value' => -10],
            ['timestamp' => '2026-12-29T00:00:00Z', 'value' => 999],
            ['timestamp' => 'invalid', 'value' => 999],
            ['timestamp' => '2026-12-28T11:30:00Z', 'value' => -9999],
        ]]);
        $this->assertSame([0.0, -10.0], RiverObservation::orderBy('observed_at')->pluck('level_cm')->map(fn ($v) => (float) $v)->all());
    }

    public function test_history_browsing_and_export_work_beyond_the_provider_window(): void
    {
        $this->archive(['series' => [['timestamp' => '2026-06-01T12:00:00Z', 'value' => -30.48, 'flow_cms' => null]]]);
        Cache::flush();
        $query = ['gauge' => 'noaa:CPHT1', 'from' => '2026-06-01', 'to' => '2026-06-02', 'units' => 'imperial'];
        $response = $this->get(route('water.rivers.history', $query))->assertOk()->assertSee('Download CSV');
        $this->assertStringContainsString('"y":-1', $response->getContent());
        $csv = $this->get(route('water.rivers.export', $query))->assertOk()->streamedContent();
        $this->assertStringContainsString('2026-06-01T12:00:00+00:00', $csv);
        $this->assertStringContainsString('gauge zero', $csv);
        $this->assertStringContainsString(',-1,ft,,cfs', $csv);
        Http::assertNothingSent();
    }

    public function test_history_dates_use_station_timezone_and_exports_are_complete(): void
    {
        $this->archive(['series' => [
            ['timestamp' => '2026-12-27T04:59:00Z', 'value' => 1],
            ['timestamp' => '2026-12-27T05:00:00Z', 'value' => 2],
            ['timestamp' => '2026-12-28T04:59:00Z', 'value' => 3],
            ['timestamp' => '2026-12-28T05:00:00Z', 'value' => 4],
        ]]);
        $csv = $this->get(route('water.rivers.export', ['gauge' => 'noaa:CPHT1', 'from' => '2026-12-27', 'to' => '2026-12-27']))->assertOk()->streamedContent();
        $this->assertStringContainsString('2026-12-27T05:00:00+00:00', $csv);
        $this->assertStringContainsString('2026-12-28T04:59:00+00:00', $csv);
        $this->assertStringNotContainsString('2026-12-27T04:59:00+00:00', $csv);
        $this->assertStringNotContainsString('2026-12-28T05:00:00+00:00', $csv);
    }

    public function test_invalid_history_ranges_and_unselected_gauges_are_rejected(): void
    {
        $this->archive();
        $this->getJson(route('water.rivers.export', ['gauge' => 'noaa:OTHER']))->assertUnprocessable();
        $this->getJson(route('water.rivers.history', ['from' => '2020-01-01', 'to' => '2026-01-01']))->assertUnprocessable();
        $this->getJson(route('water.rivers.history', ['from' => 'invalid']))->assertUnprocessable();
    }

    public function test_history_ranges_count_calendar_days_across_dst_and_normalize_other_unit_presets(): void
    {
        $this->archive();
        Setting::setValue('display.unit_system', 'uk');
        $this->get(route('water.rivers.history'))->assertOk()->assertSee('units=metric', false);
        $this->get(route('water.rivers.history', ['from' => '2025-11-02', 'to' => '2026-11-02']))->assertOk();
        $this->getJson(route('water.rivers.history', ['from' => '2025-11-01', 'to' => '2026-11-02']))->assertUnprocessable();
    }

    public function test_reference_changes_are_preserved_and_never_connected_as_one_level_series(): void
    {
        $gauge = $this->archive();
        $this->archive(['datum' => 'new datum', 'series' => [['timestamp' => '2026-12-28T11:59:00Z', 'value' => 100]]]);
        $gauge->refresh();
        $points = app(RiverHistoryService::class)->series($gauge, now()->subDay(), now());
        $this->assertSame([null, null, 100.0], array_column($points, 'value'));
        $response = $this->get(route('water.rivers.history', ['reference' => 'stage|gauge zero']))->assertOk();
        $this->assertStringContainsString('gauge zero', $response->getContent());
        $csv = $this->get(route('water.rivers.export'))->assertOk()->streamedContent();
        $this->assertStringContainsString('new datum', $csv);
        $this->assertStringContainsString('gauge zero', $csv);
    }

    public function test_provider_is_part_of_gauge_identity_and_removed_selections_keep_their_archive(): void
    {
        $this->archive();
        app(RiverHistoryService::class)->ingest('rws', ['CPHT1' => $this->station()]);
        $this->assertSame(2, RiverGauge::count());
        Cache::put('rivers_noaa', ['CPHT1' => $this->station()], now()->addMinutes(45));
        Setting::setValue('rivers.noaa.custom_stations', '[]', 'string', 'rivers');
        $this->assertSame([], app(RiverDataService::class)->stations());
        $this->assertSame(4, RiverObservation::count());
    }

    public function test_all_failed_gauges_make_the_poll_fail_instead_of_reporting_success(): void
    {
        $this->archive();
        Http::fake(['*' => Http::response([], 503)]);
        $this->artisan('weather:poll-external', ['--source' => 'rivers', '--force' => true])->assertFailed();
        $this->assertNotNull(RiverGauge::first()->last_error);
        $this->assertSame(2, RiverObservation::count());
    }

    public function test_dashboard_widget_is_opt_in_small_and_does_not_fetch(): void
    {
        $this->archive();
        Setting::setValue('widgets.enabled', ['rivers'], 'json', 'widgets');
        $payload = app(DashboardPayloadService::class)->getDashboardPayload(Request::create('/'));
        $this->assertCount(1, $payload['rivers']);
        $this->assertSame('noaa:CPHT1', $payload['rivers'][0]['id']);
        $this->assertArrayNotHasKey('forecast_series', $payload['rivers'][0]);
        $this->assertLessThanOrEqual(48, count($payload['rivers'][0]['sparkline']));
        Setting::setValue('dashboard.hybrid_ssr_enabled', true, 'boolean', 'advanced');
        $this->get('/')->assertOk()->assertSee('Copperhill')->assertSee('noaa:CPHT1');
        Http::assertNothingSent();
        Setting::setValue('widgets.enabled', [], 'json', 'widgets');
        app(DashboardPayloadService::class)->forgetDashboardPayloadCaches();
        $this->assertSame([], app(DashboardPayloadService::class)->getDashboardPayload(Request::create('/'))['rivers']);
    }

    public function test_admin_widget_selection_and_poll_health_are_available(): void
    {
        $this->archive();
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin)->get(route('admin.settings.widgets'))->assertOk()->assertSee('River Levels widget')->assertSee('noaa:CPHT1');
        $this->get(route('admin.settings.group', 'rivers'))->assertOk()->assertSee('Gauge polling and archive status')->assertSee('Stored readings');
        $this->post(route('admin.settings.widgets.update'), ['enabled_widgets' => ['rivers'], 'river_gauges_submitted' => '1', 'river_gauges' => ['noaa:CPHT1']])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(['noaa:CPHT1'], Setting::getValue('widgets.rivers.gauges'));
        $this->post(route('admin.settings.widgets.update'), ['river_gauges_submitted' => '1', 'river_gauges' => ['noaa:OTHER']])->assertSessionHasErrors('river_gauges.0');
    }

    public function test_disabled_sky_water_feature_blocks_refresh_history_and_widget_data(): void
    {
        $this->archive();
        Setting::setValue('navigation.sky_water_enabled', false, 'boolean');
        $this->get(route('water.rivers.panels'))->assertRedirect();
        $this->get(route('water.rivers.history'))->assertRedirect();
        Setting::setValue('widgets.enabled', ['rivers'], 'json', 'widgets');
        $this->assertSame([], app(DashboardPayloadService::class)->getDashboardPayload(Request::create('/'))['rivers']);
    }

    public function test_chart_downsampling_preserves_level_and_flow_extremes(): void
    {
        $series = [];
        for ($i = 0; $i < 1000; $i++) {
            $series[] = ['timestamp_unix' => now()->subMinutes(1000 - $i)->getTimestampMs(), 'value' => $i === 421 ? 999 : 10, 'flow_cms' => $i === 789 ? 555 : 2];
        }
        $gauge = $this->archive(['series' => $series]);
        $points = app(RiverHistoryService::class)->series($gauge, now()->subDay(), now(), 60);
        $this->assertLessThanOrEqual(60, count($points));
        $this->assertContains(999.0, array_column($points, 'value'));
        $this->assertContains(555.0, array_column($points, 'flow_cms'));
        $csv = $this->get(route('water.rivers.export'))->assertOk()->streamedContent();
        $this->assertCount(1001, array_filter(explode("\n", $csv)));
    }
}
