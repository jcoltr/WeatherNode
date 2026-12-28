import test from 'node:test';
import assert from 'node:assert/strict';
import { formatRiverValue, riverSparkline } from '../../resources/js/river-widget.js';

test('widget formats stage, flow, zero and missing data using the active units', () => {
    const gauge = { level_cm: 91.44, flow_cms: 28.316846592 };
    assert.equal(formatRiverValue(gauge, 'imperial'), '3.00 ft');
    assert.equal(formatRiverValue(gauge, 'imperial', 'flow'), '1,000 cfs');
    assert.equal(formatRiverValue({ level_cm: 0 }, 'metric'), '0 cm');
    assert.equal(formatRiverValue({ flow_cms: null }, 'metric', 'flow'), '—');
});

test('sparklines retain missing-value gaps and handle constant or absent levels', () => {
    assert.equal(riverSparkline([]), '');
    const path = riverSparkline([{ x: 1, y: 0 }, { x: 2, y: 0 }, { x: 3, y: null }, { x: 4, y: 0 }]);
    assert.match(path, /^M0.00,14.00 L40.00,14.00/);
    assert.match(path, /M120.00,14.00$/);
    assert.ok(!path.includes('NaN'));
});
