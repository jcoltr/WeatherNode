# NOAA NWPS river gauges

WeatherNode supports multiple US river gauges through NOAA's National Water Prediction Service (NWPS). No API key is required. NOAA is disabled by default and has no preselected gauges.

## Configuration

1. Open **Admin → Settings → River Levels** and enable **NOAA National Water Prediction Service**.
2. Under **Custom station codes**, enter a five-character NOAA gauge ID and click **Add**. For the Toccoa / Ocoee River at Copperhill, use **CPHT1**. Find other IDs at <https://water.noaa.gov>.
3. Display name and river overrides are optional; NOAA provides a name automatically. Add more gauges as needed (at most 20), then save.
4. Open `/water/rivers`. The normal river polling task refreshes data every 15 minutes. For an immediate refresh in Docker, run:

   ```bash
   docker exec --user www-data --workdir /var/www/html weathernode \
     php artisan weather:poll-external --source=rivers --force
   ```

Replace `weathernode` with your application container name. If you use a separate scheduler container, it must run the same NOAA-enabled image and share the existing database and cache configuration. See [DOCKER.md](../DOCKER.md) for image builds and deployment. An unmodified upstream image will not acquire this integration merely by changing settings.

Settings use the existing provider namespace: `rivers.noaa.enabled`, `rivers.noaa.stations`, and `rivers.noaa.custom_stations`. No database migration is needed. The shared polling cache is `rivers_noaa`.

## Building a custom Docker image

Build from the branch containing this integration using the repository's existing Dockerfile:

```bash
docker build -t weathernode-local:noaa-rivers .
```

In your deployment's Compose configuration, select `image: weathernode-local:noaa-rivers` for the app and, if present, the scheduler. For a locally built image, use `pull_policy: never`. Preserve the existing environment and volume mounts, then recreate those services with `docker compose up -d`. Use a new versioned custom tag for each tested build and retain the previous image for rollback. Back up persistent data before upstream upgrades that may run migrations.

Rebuild and test after merging upstream changes; a custom provider is application code, not a runtime-installed plugin. Once the integration is included in an official release, the deployment can return to the official image.

## Measurements and availability

- Stage is height above the individual gauge zero. It is neither river depth nor elevation above sea level. It is stored internally in centimetres and displayed in centimetres or feet according to the site's/browser's unit selection.
- NOAA `Pool` measurements (for example BRDG1 and OCCT1) are supported as pool elevations. These are displayed separately from river stage and retain the reported height without adding or subtracting a gauge offset. The API currently supplies no vertical datum for these two gauges, so the cards explicitly label the datum unspecified. A value around 1,400 or 1,600 feet at these locations is a pool elevation, not that many feet of river depth or stage above gauge zero.
- Flow is stored in cubic metres per second and displayed as m³/s or cfs. NOAA's `kcfs` means **thousands** of cubic feet per second.
- Action, minor, moderate and major thresholds come from each gauge's metadata. The badge describes measured stage relative to these thresholds; it is not an issued flood warning. Flow-only gauges do not receive a stage-based flood category.
- An action-only gauge is labelled below its action level when appropriate, without implying that a flood stage is defined. Missing flood thresholds remain unavailable.
- Trend compares the last two usable stage or pool-level observations, with a maximum one-hour gap and a 0.01 ft steady tolerance. It is a recent direction, not a forecast.
- Observation times come from NOAA's `validTime`, not the fetch time. Observations older than two hours are marked stale. A failed refresh preserves the last good reading for up to 24 hours without changing its time; a gauge with no usable reading displays unavailable values. Each gauge is fetched independently.
- Metadata is cached for a day; normal provider results are cached for 45 minutes. NOAA missing-value markers and unsupported units are not treated as measurements.
- Each gauge card includes a level graph and, when supplied, flow on a separate axis. Solid lines show observations and dashed lines show official forecasts. Both observed and forecast values for the same quantity share one scale. Pool elevations retain their reported reference and do not receive a zero-elevation baseline.
- The history selector offers 6, 12, 24 or 48 hours, 7 days or 30 days of observations, plus the available forecast horizon. The default is 12 hours. Actual history depends on what the provider publishes; selecting 30 days does not create a historical archive. Hover for values and timestamps in the configured station timezone. Missing flow is omitted rather than plotted as zero.
- Observed and official forecast time series are parsed separately. Forecast data is optional and may be empty, including for CPHT1 in quiet conditions. Cards show the issue time when available and link to NOAA for the original hydrograph. There is no long-term historical storage.

## API and tests

The integration uses:

```text
https://api.water.noaa.gov/nwps/v1/gauges/{ID}
https://api.water.noaa.gov/nwps/v1/gauges/{ID}/stageflow
```

See the [NWPS API documentation](https://api.water.noaa.gov/nwps/v1/docs/) and [NOAA data-service overview](https://water.noaa.gov/about/api). Requests have bounded connection and total timeouts and are limited to the selected gauges.

Run the relevant tests after installing the locked Composer dependencies:

```bash
php artisan test tests/Feature/Water/NoaaRiversTest.php
php artisan test tests/Feature/Water/KaurRiversTest.php
php artisan test tests/Unit/Services/River/RiverChartDataTest.php
node --test tests/Js/river-charts.test.js
```

The NOAA JSON fixtures under `tests/Fixtures/noaa/` are reduced from the public CPHT1 responses retrieved on 2026-12-27. Tests use HTTP fakes; they do not depend on live NOAA availability. Other scenarios modify those fixtures explicitly in the tests.
