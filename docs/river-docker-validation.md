# Isolated river integration validation

These commands validate a custom image using a separate Compose project, new volumes and localhost port 8098. They do not use the running deployment's database, application key, container names or ports. Docker validation has not been run in the development workspace because it has no Docker runtime.

Run from a checkout containing these changes on the Docker host. Use the same project name and Compose file on every command below.

## Build and start the isolated app

```bash
docker compose -p weathernode-river-test -f docker-compose.river-test.yml config --quiet
docker compose -p weathernode-river-test -f docker-compose.river-test.yml build app
docker compose -p weathernode-river-test -f docker-compose.river-test.yml up -d app
docker compose -p weathernode-river-test -f docker-compose.river-test.yml ps
docker compose -p weathernode-river-test -f docker-compose.river-test.yml logs --tail=80 app
```

Wait for the app to become healthy. Startup should report the river-history migration. The app generates its own key in the isolated storage volume.

For Waffle, open an SSH tunnel from your workstation:

```bash
ssh -L 8098:127.0.0.1:8098 josh@waffle
```

Leave that connection open and visit <http://localhost:8098/setup/admin>. Create a test admin, log in, finish or skip the station wizard, and configure River Settings. Use `HURG1`, `CPHT1`, `BRDG1`, and `OCCT1`; disable other river providers if they are not wanted. Enable the River Levels widget under Widgets. This stack deliberately binds only to the host's loopback interface; APP_URL matches the tunnel address.

## Check the production image's archive implementation

```bash
docker compose -p weathernode-river-test -f docker-compose.river-test.yml exec -T app php tests/docker/river-smoke.php
```

Expected: `ok: true`, `stored_observations: 2`, and no forecasts in the observation table. The script uses a clearly named synthetic `test:SMOKE` gauge, not your NOAA selections. It refuses to run without both the test flag and the isolated database path. PHPUnit is not required in the production image.

## Poll live gauges and run the scheduler

```bash
docker compose -p weathernode-river-test -f docker-compose.river-test.yml exec -T app php artisan weather:poll-external --source=rivers --force
docker compose -p weathernode-river-test -f docker-compose.river-test.yml up -d scheduler
docker compose -p weathernode-river-test -f docker-compose.river-test.yml exec -T scheduler php artisan weather:poll-external --source=rivers --force
docker compose -p weathernode-river-test -f docker-compose.river-test.yml exec -T scheduler php artisan schedule:list
```

Both containers should see the same selected gauges and archive. `poll-rivers` should be scheduled every 15 minutes. A failed gauge must be identified individually and cause a nonzero poll exit status, without losing successful gauges' observations.

In the browser, verify:

- Four full-width cards, correct stage/pool labels and feet/cfs versus centimetres/m³/s.
- History defaults to 12 hours; forecast controls can hide or cap future lines independently.
- Refresh display updates source ages/readings while preserving chart selections. It does not request new NOAA data.
- The dashboard widget shows the selected gauges and survives reordering.
- History date ranges and CSV export work; pool levels retain their reference and forecasts never become historical observations.
- River Settings shows per-gauge observation, attempt, success and archive counts.

## Verify persistence through cache clear and container recreation

Record the archive counts in River Settings. Then run:

```bash
docker compose -p weathernode-river-test -f docker-compose.river-test.yml exec -T app php artisan cache:clear
docker compose -p weathernode-river-test -f docker-compose.river-test.yml up -d --force-recreate app scheduler
docker compose -p weathernode-river-test -f docker-compose.river-test.yml exec -T app php tests/docker/river-smoke.php
```

Expected: the smoke test reports `previously_stored: 2`; your NOAA archive and admin login remain present. Reload History and compare the stored counts. Source corrections replace existing timestamps, so repeated polls must not duplicate the same observations.

For an upgrade test, rebuild the candidate image and recreate this same isolated project using its existing test volumes. Re-run the checks. For an image rollback, select the previous custom tag; if a future release changes the database incompatibly, restore the matching database backup as well.

## Stop the test instance

```bash
docker compose -p weathernode-river-test -f docker-compose.river-test.yml down
```

This stops/removes the test containers while preserving their test volumes for later checks. Do not add `-v` when you intend to verify persistence.

For the production deployment, first back up its database and saved application key. Select the tested custom image for both app and scheduler, preserve the existing production volumes and settings, and apply the additive migration through the normal entrypoint (or manually if automatic migrations are disabled). This document does not change the production Compose file.
