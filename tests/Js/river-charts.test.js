import test from 'node:test';
import assert from 'node:assert/strict';
import { riverChartOptions, riverChartPanels, riverThresholdLegend } from '../../resources/js/river-chart-options.js';

const now = Date.parse('2026-12-27T23:30:00Z');
const payload = () => ({
    nowMs: now, levelUnit: 'ft', flowUnit: 'cfs', levelDecimals: 2, flowDecimals: 0, datum: 'gauge zero',
    labels: { level: 'Water level', flow: 'Flow', now: 'Now' },
    series: [
        { name: 'Observed level', kind: 'level', forecast: false, data: [{ x: now - 3600_000, y: 3 }, { x: now, y: 4 }] },
        { name: 'Observed flow', kind: 'flow', forecast: false, data: [{ x: now, y: 1000 }] },
        { name: 'Forecast level', kind: 'level', forecast: true, data: [{ x: now + 3600_000, y: 5 }] },
        { name: 'Forecast flow', kind: 'flow', forecast: true, data: [{ x: now + 3600_000, y: 2000 }] },
    ],
});

test('level and flow render as separate stacked graphs with matching time bounds', () => {
    const raw = payload();
    raw.floodThresholds = [{ category: 'minor', label: 'Minor flood stage', value: 8 }];
    raw.series[3].data.push({ x: now + 7200_000, y: 2100 });
    const panels = riverChartPanels(raw);
    assert.deepEqual(panels.map(item => item.kind), ['level', 'flow']);
    assert.deepEqual(panels[0].options.series.map(item => item.name), ['Observed level', 'Forecast level']);
    assert.deepEqual(panels[1].options.series.map(item => item.name), ['Observed flow', 'Forecast flow']);
    assert.ok(panels.every(item => item.options.yaxis.length === 1));
    assert.equal(panels[0].options.xaxis.max, panels[1].options.xaxis.max);
    assert.equal(panels[0].options.xaxis.max, now + 7200_000);
    assert.equal(panels[0].thresholds.length, 1);
    assert.deepEqual(panels[1].thresholds, []);
    assert.deepEqual(panels[1].options.annotations.yaxis, []);
    assert.deepEqual(panels[1].options.stroke.dashArray, [0, 6]);
    assert.match(panels[1].options.tooltip.y.formatter(1000, { seriesIndex: 0 }), /1,000 cfs/);
    raw.series = raw.series.filter(item => item.kind === 'flow');
    assert.deepEqual(riverChartPanels(raw).map(item => item.kind), ['flow']);
    assert.deepEqual(riverChartPanels({ ...raw, series: [] }), []);
});

test('observations and forecasts share quantity-specific axes and forecasts are dashed', () => {
    const options = riverChartOptions(payload());
    assert.equal(options.yaxis.length, 2);
    assert.deepEqual(options.yaxis[0].seriesName, ['Observed level', 'Forecast level']);
    assert.deepEqual(options.yaxis[1].seriesName, ['Observed flow', 'Forecast flow']);
    assert.equal(options.yaxis[1].opposite, true);
    assert.deepEqual(options.stroke.dashArray, [0, 0, 6, 6]);
    assert.match(options.tooltip.y.formatter(1234, { seriesIndex: 1 }), /1,234 cfs/);
    assert.match(options.tooltip.y.formatter(3, { seriesIndex: 0 }), /3.00 ft gauge zero/);
});

test('history controls filter observations while keeping future forecasts only', () => {
    const raw = payload();
    raw.series[0].data.unshift({ x: now - 72 * 3600_000, y: 2 });
    raw.series[2].data.unshift({ x: now - 1000, y: 99 });
    assert.equal(riverChartOptions(raw).series[0].data.length, 2);
    const week = riverChartOptions(raw, { hours: 168 });
    assert.equal(week.series[0].data.length, 3);
    assert.deepEqual(week.series[2].data, [{ x: now + 3600_000, y: 5 }]);
    assert.equal(week.xaxis.max, now + 3600_000);
});

test('pool-only gauges do not get a flow axis or a zero-height reference', () => {
    const raw = payload();
    raw.labels.level = 'Pool elevation';
    raw.datum = 'NOAA reference (datum unspecified)';
    raw.series = raw.series.filter(item => item.kind === 'level');
    const options = riverChartOptions(raw);
    assert.equal(options.yaxis.length, 1);
    assert.equal(options.yaxis[0].title.text, 'Pool elevation (ft)');
    assert.deepEqual(options.annotations.yaxis, []);
    assert.match(options.tooltip.y.formatter(1669, { seriesIndex: 0 }), /datum unspecified/);
});

test('missing measurements are not zeroes and flow-only charts use their own scale', () => {
    const raw = payload();
    raw.series = [{ name: 'Flow', kind: 'flow', forecast: false, data: [{ x: now - 1000, y: null }, { x: now, y: 0 }] }];
    const options = riverChartOptions(raw);
    assert.equal(options.series[0].data[0].y, null);
    assert.equal(options.yaxis.length, 1);
    assert.equal(options.yaxis[0].opposite, false);
    raw.series[0].data[1].y = null;
    assert.equal(riverChartOptions(raw), null);
});

test('times use the station timezone, including the tooltip timezone label', () => {
    const options = riverChartOptions(payload(), { timeZone: 'America/New_York', locale: 'en-US' });
    const tooltip = options.tooltip.x.formatter(now);
    assert.match(tooltip, /06:30 PM/);
    assert.match(tooltip, /EST/);
    assert.doesNotThrow(() => riverChartOptions(payload(), { timeZone: 'invalid/zone' }).tooltip.x.formatter(now));
});

test('forecast horizon can be shortened, hidden, or expanded independently of history', () => {
    const raw = payload();
    raw.series[2].data.push({ x: now + 24 * 3600_000, y: 8 });
    const short = riverChartOptions(raw, { hours: 6, forecastHours: 6 });
    assert.equal(short.series.find(item => item.name === 'Forecast level').data.length, 1);
    assert.equal(short.xaxis.min, now - 6 * 3600_000);
    assert.equal(short.xaxis.max, now + 3600_000);
    const hidden = riverChartOptions(raw, { forecastHours: 0 });
    assert.ok(hidden.series.every(item => !item.name.startsWith('Forecast')));
    assert.equal(hidden.xaxis.max, now);
    assert.equal(riverChartOptions(raw, { forecastHours: 'all' }).xaxis.max, now + 24 * 3600_000);
});

test('historical date ranges plot older archives and omit the current-time marker', () => {
    const raw = payload();
    raw.rangeStartMs = now - 200 * 86400_000;
    raw.rangeEndMs = now - 199 * 86400_000;
    raw.series = [{ name: 'Observed level', kind: 'level', forecast: false, data: [{ x: raw.rangeStartMs + 1000, y: 3 }] }];
    const options = riverChartOptions(raw);
    assert.equal(options.xaxis.min, raw.rangeStartMs);
    assert.equal(options.xaxis.max, raw.rangeEndMs);
    assert.deepEqual(options.annotations.xaxis, []);
    assert.equal(options.series[0].data.length, 1);
});

test('flood thresholds use a bottom legend without plot labels and remain included in the level scale', () => {
    const raw = payload();
    raw.floodThresholds = [
        { category: 'action', label: 'Action stage', value: 6 },
        { category: 'minor', label: 'Minor flood stage', value: 8 },
        { category: 'moderate', label: 'Moderate flood stage', value: 12 },
        { category: 'major', label: 'Major flood stage', value: 14 },
        { category: 'minor', label: 'Invalid', value: null },
    ];
    const options = riverChartOptions(raw);
    assert.deepEqual(options.annotations.yaxis.map(item => item.y), [6, 8, 12, 14]);
    assert.ok(options.annotations.yaxis.every(item => item.yAxisIndex === 0 && item.strokeDashArray > 0));
    assert.ok(options.annotations.yaxis.every(item => item.label === undefined));
    const legend = riverThresholdLegend(raw);
    assert.equal(legend[1].text, 'Minor flood stage · 8.00 ft');
    assert.deepEqual(legend.map(item => item.color), options.annotations.yaxis.map(item => item.borderColor));
    assert.ok(options.yaxis[0].max(5) > 14);
    assert.ok(options.yaxis[0].min(3) < 3);
    assert.equal(options.yaxis[1].max, undefined);
    // A threshold below all readings must also stay visible.
    raw.floodThresholds = [{ category: 'action', label: 'Action stage', value: 0 }];
    assert.ok(riverChartOptions(raw).yaxis[0].min(3) < 0);
    raw.series = raw.series.filter(item => item.kind === 'flow');
    assert.deepEqual(riverChartOptions(raw).annotations.yaxis, []);
});

test('metric and action-only thresholds retain their supplied units and values', () => {
    const raw = payload();
    raw.levelUnit = 'cm';
    raw.levelDecimals = 0;
    raw.floodThresholds = [{ category: 'action', label: 'Action stage', value: 182.88 }];
    const options = riverChartOptions(raw);
    assert.equal(options.annotations.yaxis.length, 1);
    assert.equal(options.annotations.yaxis[0].y, 182.88);
    assert.equal(riverThresholdLegend(raw)[0].text, 'Action stage · 183 cm');
});
