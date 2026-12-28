export function formatRiverValue(gauge, units, kind = 'level', locale = 'en-US') {
    const raw = gauge[kind === 'level' ? 'level_cm' : 'flow_cms'];
    if (!Number.isFinite(raw)) return '—';
    const imperial = units === 'imperial';
    const factor = kind === 'level' ? (imperial ? 1 / 30.48 : 1) : (imperial ? 1 / 0.028316846592 : 1);
    const decimals = kind === 'level' ? (imperial ? 2 : 0) : (imperial ? 0 : 2);
    const unit = kind === 'level' ? (imperial ? 'ft' : 'cm') : (imperial ? 'cfs' : 'm³/s');
    return `${(raw * factor).toLocaleString(locale, { minimumFractionDigits: decimals, maximumFractionDigits: decimals })} ${unit}`;
}

export function riverSparkline(points) {
    const usable = points.filter(point => Number.isFinite(point.x) && Number.isFinite(point.y));
    if (usable.length < 2) return '';
    const min = Math.min(...usable.map(point => point.y));
    const max = Math.max(...usable.map(point => point.y));
    const first = usable[0].x;
    const span = usable[usable.length - 1].x - first || 1;
    let segment = false;
    return points.map(point => {
        if (!Number.isFinite(point.y) || !Number.isFinite(point.x)) { segment = false; return ''; }
        const x = ((point.x - first) / span * 120).toFixed(2);
        const y = (max === min ? 14 : 26 - (point.y - min) / (max - min) * 24).toFixed(2);
        const command = segment ? 'L' : 'M';
        segment = true;
        return `${command}${x},${y}`;
    }).join(' ');
}
