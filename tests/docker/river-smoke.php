<?php

use App\Models\RiverGauge;
use App\Services\River\RiverChartData;
use App\Services\River\RiverHistoryService;
use Illuminate\Contracts\Console\Kernel;

// Refuse ordinary deployments before booting the application.
if (getenv('RIVER_SMOKE_TEST') !== '1' || getenv('DB_DATABASE') !== '/var/lib/weathernode-test/database.sqlite') {
    fwrite(STDERR, "This test requires docker-compose.river-test.yml and its isolated database.\n");
    exit(1);
}

// Framework-only smoke test: the production image deliberately has no PHPUnit.
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (getenv('RIVER_SMOKE_TEST') !== '1' || config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== '/var/lib/weathernode-test/database.sqlite') {
    fwrite(STDERR, "This test requires docker-compose.river-test.yml and its isolated database.\n");
    exit(1);
}

$history = app(RiverHistoryService::class);
$station = [
    'name' => 'Isolated archive self-test', 'river' => 'Self-test fixture', 'level_kind' => 'stage', 'datum' => 'test datum',
    'level_cm' => 91.44, 'flow_cms' => 28.316846592,
    'series' => [
        ['timestamp' => '2020-01-01T00:00:00Z', 'value' => 60.96, 'flow_cms' => 14.158423296],
        ['timestamp' => '2020-01-01T00:15:00Z', 'value' => 91.44, 'flow_cms' => 28.316846592],
    ],
    'forecast_series' => [['timestamp' => now()->addHour()->toIso8601String(), 'value' => 999]],
];
$identity = ['provider' => 'test', 'station_code' => 'SMOKE'];
$before = RiverGauge::where($identity)->first()?->observations()->count() ?? 0;
$history->ingest('test', ['SMOKE' => $station]);
$history->ingest('test', ['SMOKE' => $station]);
$gauge = RiverGauge::where($identity)->firstOrFail();
if ($gauge->observations()->count() !== 2 || $gauge->observations()->where('observed_at', '>', now())->exists()) {
    throw new RuntimeException('Archive deduplication or forecast separation failed.');
}
$chart = app(RiverChartData::class)->make(
    array_merge($gauge->snapshot, ['series' => $history->series($gauge, Carbon\Carbon::parse('2020-01-01'), Carbon\Carbon::parse('2020-01-02')), 'forecast_series' => []]),
    true, now()->getTimestampMs(), Carbon\Carbon::parse('2020-01-01')->getTimestampMs(), Carbon\Carbon::parse('2020-01-02')->getTimestampMs()
);
if (abs($chart['series'][0]['data'][1]['y'] - 3) > 0.00001) {
    throw new RuntimeException('Historical chart unit conversion failed.');
}
echo json_encode(['ok' => true, 'previously_stored' => $before, 'stored_observations' => 2, 'forecast_rows_in_observation_table' => 0], JSON_PRETTY_PRINT).PHP_EOL;
