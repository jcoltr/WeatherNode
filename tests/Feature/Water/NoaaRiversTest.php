<?php

namespace Tests\Feature\Water;

use App\Models\Setting;
use App\Models\User;
use App\Services\River\NoaaRiverService;
use App\Services\River\RiverProviderRegistry;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class NoaaRiversTest extends TestCase
{
    use RefreshDatabase;

    private array $metadata;

    private array $stageflow;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(Carbon::parse('2026-12-27T21:00:00Z'));
        $this->metadata = json_decode(file_get_contents(base_path('tests/Fixtures/noaa/cpht1-metadata.json')), true);
        $this->stageflow = json_decode(file_get_contents(base_path('tests/Fixtures/noaa/cpht1-stageflow.json')), true);
        Http::preventStrayRequests();
    }

    private function fakeNoaa(int $status = 200): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([
            'api.water.noaa.gov/nwps/v1/gauges/CPHT1' => Http::response($this->metadata),
            'api.water.noaa.gov/nwps/v1/gauges/CPHT1/stageflow' => Http::response($this->stageflow, $status),
            '*' => Http::response([], 404),
        ]);
    }

    private function enable(): void
    {
        Setting::setValue('rivers.noaa.enabled', true, 'boolean', 'rivers');
        Setting::setValue('rivers.noaa.custom_stations', json_encode([['code' => 'CPHT1']]), 'string', 'rivers');
    }

    public function test_cpht1_observations_are_converted_using_the_response_units(): void
    {
        $this->fakeNoaa();
        $data = app(NoaaRiverService::class)->fetch([' cpht1 ', 'CPHT1']);
        $this->assertSame(['CPHT1'], array_keys($data));
        $station = $data['CPHT1'];
        $this->assertEqualsWithDelta(110.9472, $station['level_cm'], 0.00001);
        $this->assertEqualsWithDelta(32.84754204672, $station['flow_cms'], 0.00001);
        $this->assertSame('falling', $station['trend']);
        $this->assertSame('no_flooding', $station['flood_category']);
        $this->assertSame('2026-12-27T20:30:00+00:00', $station['updated_at']);
        $this->assertCount(4, $station['series']);
        $this->assertSame([], $station['forecast_series']);
        $this->assertEqualsWithDelta(243.84, $station['flood_thresholds_cm']['minor'], 0.00001);
        Http::assertSentCount(2);
    }

    public function test_missing_values_do_not_become_negative_levels_or_zero_flow(): void
    {
        $this->stageflow['observed']['data'] = [
            ['validTime' => '2026-12-27T20:00:00Z', 'primary' => -9999, 'secondary' => -999],
            ['validTime' => '2026-12-27T20:30:00Z', 'primary' => -1, 'secondary' => 0],
        ];
        $this->fakeNoaa();
        $station = app(NoaaRiverService::class)->fetch(['CPHT1'])['CPHT1'];
        $this->assertCount(1, $station['series']);
        $this->assertSame(-30.48, $station['level_cm']);
        $this->assertSame(0.0, $station['flow_cms']);
        $this->assertSame('unknown', $station['trend']);
    }

    public function test_real_pool_gauges_keep_their_elevation_reference_and_missing_flow(): void
    {
        $this->travelTo(Carbon::parse('2026-12-27T23:30:00Z'));
        foreach (['BRDG1' => 1669.31, 'OCCT1' => 1430.75] as $code => $feet) {
            $metadata = json_decode(file_get_contents(base_path('tests/Fixtures/noaa/'.strtolower($code).'-metadata.json')), true);
            $stageflow = json_decode(file_get_contents(base_path('tests/Fixtures/noaa/'.strtolower($code).'-stageflow.json')), true);
            Http::swap(new Factory);
            Http::preventStrayRequests();
            Http::fake([
                "api.water.noaa.gov/nwps/v1/gauges/{$code}" => Http::response($metadata),
                "api.water.noaa.gov/nwps/v1/gauges/{$code}/stageflow" => Http::response($stageflow),
                '*' => Http::response([], 404),
            ]);
            $station = app(NoaaRiverService::class)->fetch([$code])[$code];
            $this->assertEqualsWithDelta($feet * 30.48, $station['level_cm'], 0.00001);
            $this->assertSame('pool', $station['level_kind']);
            $this->assertSame('NOAA reference (datum unspecified)', $station['datum']);
            $this->assertNull($station['flow_cms']);
            $this->assertArrayNotHasKey('fetch_failed', $station);
            $this->assertNotEmpty($station['forecast_series']);
            $this->assertSame('2026-12-27T23:00:00+00:00', $station['updated_at']);
            $this->assertSame($code === 'BRDG1' ? 'below_action' : 'unknown', $station['flood_category']);
            $this->assertNull($station['flood_thresholds_cm']['minor']);

            Setting::setValue('rivers.noaa.enabled', true, 'boolean', 'rivers');
            Setting::setValue('rivers.noaa.custom_stations', json_encode([['code' => $code]]), 'string', 'rivers');
            Cache::put('rivers_noaa', [$code => $station], now()->addMinutes(45));
            $this->get(route('water.rivers', ['units' => 'imperial']))->assertOk()
                ->assertSee('Pool elevation')->assertSee(number_format($feet, 2))->assertSee('NOAA reference (datum unspecified)')
                ->assertDontSee('ft gauge zero')->assertSee($code === 'BRDG1' ? 'Below action level' : 'Flood category unavailable');
        }
    }

    public function test_series_are_sorted_and_deduplicated_and_bad_timestamps_are_ignored(): void
    {
        $this->stageflow['observed']['data'] = array_reverse($this->stageflow['observed']['data']);
        $this->stageflow['observed']['data'][] = $this->stageflow['observed']['data'][0];
        $this->stageflow['observed']['data'][] = ['validTime' => 'invalid date', 'primary' => 999];
        $this->stageflow['observed']['data'][] = ['validTime' => '0001-01-01T00:00:00Z', 'primary' => 999];
        $this->fakeNoaa();
        $station = app(NoaaRiverService::class)->fetch(['CPHT1'])['CPHT1'];
        $this->assertCount(4, $station['series']);
        $this->assertEqualsWithDelta(110.9472, $station['level_cm'], 0.00001);
    }

    public function test_flow_only_gauges_do_not_treat_discharge_as_stage(): void
    {
        $this->stageflow['observed']['primaryName'] = 'Flow';
        $this->stageflow['observed']['primaryUnits'] = 'cfs';
        $this->stageflow['observed']['secondaryName'] = '';
        $this->fakeNoaa();
        $station = app(NoaaRiverService::class)->fetch(['CPHT1'])['CPHT1'];
        $this->assertNull($station['level_cm']);
        $this->assertEqualsWithDelta(3.64 * 0.028316846592, $station['flow_cms'], 0.00001);
        $this->assertSame('unknown', $station['flood_category']);
    }

    public function test_unknown_units_and_missing_thresholds_are_not_classified_as_normal(): void
    {
        $this->stageflow['observed']['primaryUnits'] = 'unknown';
        $this->metadata['flood']['categories'] = [];
        $this->fakeNoaa();
        $station = app(NoaaRiverService::class)->fetch(['CPHT1'])['CPHT1'];
        $this->assertNull($station['level_cm']);
        $this->assertSame('unknown', $station['flood_category']);
    }

    public function test_official_forecasts_are_separate_and_expired_points_are_not_returned(): void
    {
        $this->stageflow['forecast']['data'] = [
            ['validTime' => '2026-12-27T20:00:00Z', 'primary' => 14, 'secondary' => 9],
            ['validTime' => '2026-12-28T00:00:00Z', 'primary' => 15, 'secondary' => 10],
        ];
        $this->fakeNoaa();
        $station = app(NoaaRiverService::class)->fetch(['CPHT1'])['CPHT1'];
        $this->assertCount(1, $station['forecast_series']);
        $this->assertCount(4, $station['series']);
        $this->assertEqualsWithDelta(110.9472, $station['level_cm'], 0.00001);
        $this->assertSame('no_flooding', $station['flood_category']);
    }

    public function test_future_observations_and_long_gaps_do_not_create_a_current_trend(): void
    {
        $this->stageflow['observed']['data'] = [
            ['validTime' => '2026-12-27T16:00:00Z', 'primary' => 3, 'secondary' => 1],
            ['validTime' => '2026-12-27T20:30:00Z', 'primary' => 4, 'secondary' => 2],
            ['validTime' => '2026-12-28T00:00:00Z', 'primary' => 15, 'secondary' => 10],
        ];
        $this->fakeNoaa();
        $station = app(NoaaRiverService::class)->fetch(['CPHT1'])['CPHT1'];
        $this->assertCount(2, $station['series']);
        $this->assertEqualsWithDelta(121.92, $station['level_cm'], 0.00001);
        $this->assertSame('unknown', $station['trend']);
    }

    public function test_missing_latest_stage_is_not_filled_with_an_older_measurement(): void
    {
        $this->stageflow['observed']['data'][3]['primary'] = -999;
        $this->fakeNoaa();
        $station = app(NoaaRiverService::class)->fetch(['CPHT1'])['CPHT1'];
        $this->assertNull($station['level_cm']);
        $this->assertNotNull($station['flow_cms']);
        $this->assertSame('unknown', $station['trend']);
        $this->assertSame('unknown', $station['flood_category']);
    }

    public function test_categories_use_noaa_thresholds_including_the_action_stage(): void
    {
        foreach ([6 => 'action', 8 => 'minor', 12 => 'moderate', 14 => 'major'] as $stage => $expected) {
            $this->stageflow['observed']['data'][3]['primary'] = $stage;
            $this->fakeNoaa();
            $this->assertSame($expected, app(NoaaRiverService::class)->fetch(['CPHT1'])['CPHT1']['flood_category']);
        }
    }

    public function test_one_failed_gauge_does_not_remove_the_others(): void
    {
        $this->fakeNoaa();
        $stations = app(NoaaRiverService::class)->fetch(['CPHT1', 'BAD01']);
        $this->assertNotNull($stations['CPHT1']['level_cm']);
        $this->assertNull($stations['BAD01']['level_cm']);
        $this->assertTrue($stations['BAD01']['fetch_failed']);
        $this->assertSame('unknown', $stations['BAD01']['flood_category']);
    }

    public function test_failure_keeps_the_last_observation_time_and_the_page_marks_stale_data(): void
    {
        $this->fakeNoaa();
        $this->enable();
        $original = app(NoaaRiverService::class)->fetch(['CPHT1'])['CPHT1'];
        $this->travel(3)->hours();
        $this->fakeNoaa(503);
        $station = app(NoaaRiverService::class)->fetch(['CPHT1'])['CPHT1'];
        $this->assertSame($original['updated_at'], $station['updated_at']);
        $this->assertSame($original['level_cm'], $station['level_cm']);
        $this->get(route('water.rivers'))->assertOk()->assertSee('Stale observation')->assertSee('Refresh failed');
    }

    public function test_empty_observations_keep_last_good_data_instead_of_using_forecast_values(): void
    {
        $this->fakeNoaa();
        $original = app(NoaaRiverService::class)->fetch(['CPHT1'])['CPHT1'];
        $this->stageflow['observed']['data'] = [];
        $this->stageflow['forecast']['data'] = [['validTime' => '2026-12-28T00:00:00Z', 'primary' => 15, 'secondary' => 10]];
        $this->fakeNoaa();
        $station = app(NoaaRiverService::class)->fetch(['CPHT1'])['CPHT1'];
        $this->assertSame($original['level_cm'], $station['level_cm']);
        $this->assertTrue($station['fetch_failed']);
    }

    public function test_noaa_is_opt_in_and_has_no_location_specific_default(): void
    {
        $this->assertFalse((bool) RiverProviderRegistry::getSetting('noaa', 'enabled', false));
        $this->assertSame([], RiverProviderRegistry::defaultStations('noaa'));
    }

    public function test_settings_normalize_ids_and_the_poller_uses_them(): void
    {
        $this->fakeNoaa();
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin)->post(route('admin.settings.update', 'rivers'), [
            'providers' => ['noaa' => ['enabled' => '1', 'stations_json' => '[]', 'custom_json' => '[{"code":" cpht1 ","name":"Copperhill","river":"Toccoa"}]']],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $custom = json_decode(Setting::getValue('rivers.noaa.custom_stations'), true);
        $this->assertSame('CPHT1', $custom[0]['code']);
        $this->artisan('weather:poll-external', ['--source' => 'rivers', '--force' => true])->assertSuccessful();
        $this->assertSame('Copperhill', Cache::get('rivers_noaa')['CPHT1']['name']);
        $this->get(route('water.rivers'))->assertOk()->assertSee('Copperhill')->assertSee('Toccoa');
    }

    public function test_invalid_gauge_ids_are_rejected_before_any_settings_are_written(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin)->post(route('admin.settings.update', 'rivers'), [
            'providers' => ['noaa' => ['enabled' => '1', 'custom_json' => '[{"code":"../bad"}]']],
        ])->assertSessionHasErrors('providers.noaa');
        $this->assertFalse((bool) Setting::getValue('rivers.noaa.enabled', false));
        Http::assertNothingSent();
    }

    public function test_the_settings_page_explains_noaa_ids_and_preserves_an_empty_selection(): void
    {
        $this->fakeNoaa();
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin)->get(route('admin.settings.group', 'rivers'))->assertOk()->assertSee('CPHT1')->assertSee('NOAA National Water Prediction Service');
        $this->post(route('admin.settings.update', 'rivers'), [
            'providers' => ['noaa' => ['enabled' => '1', 'stations_json' => '[]', 'custom_json' => '[]']],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('[]', Setting::getValue('rivers.noaa.custom_stations'));
        $this->assertSame([], app(NoaaRiverService::class)->fetch([]));
    }

    public function test_malformed_json_and_too_many_gauges_are_rejected(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin)->post(route('admin.settings.update', 'rivers'), [
            'providers' => ['noaa' => ['enabled' => '1', 'custom_json' => '{broken']],
        ])->assertSessionHasErrors('providers.noaa.custom_json');
        $this->post(route('admin.settings.update', 'rivers'), [
            'providers' => ['noaa' => ['enabled' => '1', 'stations_json' => json_encode(array_fill(0, 21, 'CPHT1'))]],
        ])->assertSessionHasErrors('providers.noaa');
        $this->assertFalse((bool) Setting::getValue('rivers.noaa.enabled', false));
    }

    public function test_rivers_page_shows_imperial_stage_flow_thresholds_and_attribution(): void
    {
        $this->fakeNoaa();
        $this->enable();
        $this->get(route('water.rivers', ['units' => 'imperial']))
            ->assertOk()->assertSee('3.64')->assertSee('gauge zero')->assertSee('1,160')->assertSee('cfs')
            ->assertDontSee('Minor flooding:')->assertSee('Below flood stage')->assertSee('CPHT1')
            ->assertSeeInOrder(['data-river-level-metric', 'data-river-flow-metric', 'data-river-flow-trend', 'data-river-chart-canvas', 'data-river-footer', 'View observations and official forecasts at NOAA', 'Updated'], false)
            ->assertSee('https://water.noaa.gov/gauges/CPHT1', false)->assertDontSee('cm NAP');
    }

    public function test_rivers_page_shows_metric_units_and_unknown_status_on_failure(): void
    {
        $this->fakeNoaa();
        $this->enable();
        $this->get(route('water.rivers', ['units' => 'metric']))->assertOk()->assertSee('111')->assertSee('gauge zero')->assertSee('m³/s');
        Cache::flush();
        $this->fakeNoaa(503);
        $this->get(route('water.rivers', ['units' => 'metric']))->assertOk()->assertSee('Refresh failed')->assertSee('111')
            ->assertSeeInOrder(['data-river-chart-canvas', 'data-river-footer', 'Refresh failed'], false);
    }

    public function test_each_card_embeds_converted_observation_and_forecast_chart_data(): void
    {
        $this->stageflow['forecast']['data'] = [['validTime' => '2026-12-28T00:00:00Z', 'primary' => 15, 'secondary' => 10]];
        $this->fakeNoaa();
        $this->enable();
        $response = $this->get(route('water.rivers', ['units' => 'imperial']))->assertOk()
            ->assertSee('Dashed lines show official forecasts.')->assertSee('30 days');
        preg_match('/<script type="application\/json" class="river-chart-data">(.*?)<\/script>/s', $response->getContent(), $matches);
        $this->assertArrayHasKey(1, $matches);
        $chart = json_decode($matches[1], true, flags: JSON_THROW_ON_ERROR);
        $this->assertCount(4, $chart['series']);
        $this->assertSame([false, false, true, true], array_column($chart['series'], 'forecast'));
        $this->assertEqualsWithDelta(3.95, $chart['series'][0]['data'][0]['y'], 0.00001);
        $this->assertEqualsWithDelta(1530, $chart['series'][1]['data'][0]['y'], 0.00001);
        $this->assertEqualsWithDelta(15, $chart['series'][2]['data'][0]['y'], 0.00001);
        $this->assertEqualsWithDelta(10000, $chart['series'][3]['data'][0]['y'], 0.00001);
        $this->assertSame('ft', $chart['levelUnit']);
        $this->assertTrue($chart['hasForecast']);
    }

    public function test_chart_json_cannot_turn_provider_metadata_into_executable_markup(): void
    {
        $this->fakeNoaa();
        $this->enable();
        $station = app(NoaaRiverService::class)->fetch(['CPHT1'])['CPHT1'];
        $station['datum'] = '</script><script>window.untrusted = true</script>';
        Cache::put('rivers_noaa', ['CPHT1' => $station], now()->addMinutes(45));
        $this->get(route('water.rivers'))->assertOk()->assertDontSee('<script>window.untrusted', false);
    }
}
