// Pure chart preparation, shared by the page module and the existing Node tests.
export function riverThresholdLegend(raw, locale = 'en-US') {
    const colors = { action: '#ca8a04', minor: '#ea580c', moderate: '#dc2626', major: '#9333ea' };
    return (raw.floodThresholds || []).filter(item => Number.isFinite(item.value) && colors[item.category]).map(item => ({
        ...item,
        color: colors[item.category],
        text: `${item.label} · ${item.value.toLocaleString(locale, { minimumFractionDigits: raw.levelDecimals ?? 0, maximumFractionDigits: raw.levelDecimals ?? 0 })} ${raw.levelUnit}`,
    }));
}

// Each quantity gets its own graph, with matching time bounds for comparison.
export function riverChartPanels(raw, settings = {}) {
    const combined = riverChartOptions(raw, settings);
    if (!combined) return [];
    return ['level', 'flow'].flatMap(kind => {
        const options = riverChartOptions({ ...raw, series: (raw.series || []).filter(item => item.kind === kind) }, settings);
        if (!options) return [];
        options.xaxis.min = combined.xaxis.min;
        options.xaxis.max = combined.xaxis.max;
        return [{ kind, title: raw.labels[kind], options, thresholds: kind === 'level' ? riverThresholdLegend(raw, settings.locale) : [] }];
    });
}

export function riverChartOptions(raw, { hours = 12, forecastHours = 12, timeZone = 'UTC', locale = 'en-US', dark = true } = {}) {
    const now = Number(raw.nowMs);
    const start = raw.rangeStartMs ?? now - hours * 3_600_000;
    const end = raw.rangeEndMs ?? Infinity;
    const forecastEnd = forecastHours === 'all' ? Infinity : now + Number(forecastHours) * 3_600_000;
    const series = (raw.series || []).map(item => ({
        ...item,
        data: item.data.filter(point => Number.isFinite(point.x) && point.x >= start && point.x <= end
            && (item.forecast ? point.x > now && point.x <= forecastEnd : point.x <= now)),
    })).filter(item => item.data.some(point => Number.isFinite(point.y)));
    if (!series.length) return null;

    const number = (value, decimals) => Number.isFinite(value)
        ? value.toLocaleString(locale, { minimumFractionDigits: decimals, maximumFractionDigits: decimals }) : '—';
    const level = value => number(value, raw.levelDecimals ?? 0);
    const flow = value => number(value, raw.flowDecimals ?? 2);
    let date;
    let tick;
    try {
        date = new Intl.DateTimeFormat(locale, { timeZone, month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit', timeZoneName: 'short' });
        tick = new Intl.DateTimeFormat(locale, { timeZone, month: 'short', day: 'numeric', hour: '2-digit' });
    } catch {
        date = new Intl.DateTimeFormat('en-US', { timeZone: 'UTC', dateStyle: 'medium', timeStyle: 'short' });
        tick = new Intl.DateTimeFormat('en-US', { timeZone: 'UTC', month: 'short', day: 'numeric', hour: '2-digit' });
    }
    const kinds = ['level', 'flow'].filter(kind => series.some(item => item.kind === kind));
    const thresholds = kinds.includes('level') ? riverThresholdLegend(raw, locale) : [];
    const thresholdValues = thresholds.map(item => item.value);

    return {
        chart: { type: 'line', height: 280, width: '100%', toolbar: { show: false }, zoom: { enabled: false }, background: 'transparent', animations: { enabled: false } },
        series: series.map(({ name, data }) => ({ name, data })),
        colors: series.map(item => item.kind === 'level' ? (item.forecast ? '#c084fc' : '#22d3ee') : (item.forecast ? '#fbbf24' : '#34d399')),
        stroke: { curve: 'straight', width: 2, dashArray: series.map(item => item.forecast ? 6 : 0) },
        markers: { size: series.map(item => item.data.filter(point => Number.isFinite(point.y)).length === 1 ? 3 : 0) },
        dataLabels: { enabled: false },
        legend: { showForSingleSeries: true, position: 'bottom', fontSize: '11px', onItemClick: { toggleDataSeries: false } },
        grid: { borderColor: '#1f2937', strokeDashArray: 3 },
        xaxis: {
            type: 'datetime', min: start,
            max: raw.rangeEndMs ?? Math.max(now, ...series.flatMap(item => item.data.map(point => point.x))),
            tickAmount: 3,
            labels: { style: { colors: '#cbd5e1', fontSize: '10px' }, formatter: (value, timestamp) => tick.format(new Date(timestamp ?? Number(value))) },
            axisBorder: { show: false }, axisTicks: { show: false },
        },
        // ApexCharts supports grouping several named series on one scale.
        // Observations and forecasts of the same quantity always share an axis.
        yaxis: kinds.map(kind => ({
            seriesName: series.filter(item => item.kind === kind).map(item => item.name),
            opposite: kind === 'flow' && kinds.includes('level'),
            ...(kind === 'flow' ? { min: 0 } : {}),
            ...(kind === 'level' && thresholds.length ? {
                min: value => {
                    const min = Math.min(value, ...thresholdValues);
                    const max = Math.max(...series.filter(item => item.kind === 'level').flatMap(item => item.data.filter(point => Number.isFinite(point.y)).map(point => point.y)), ...thresholdValues);
                    return min - Math.max((max - min) * 0.05, 0.01);
                },
                max: value => {
                    const max = Math.max(value, ...thresholdValues);
                    const min = Math.min(...series.filter(item => item.kind === 'level').flatMap(item => item.data.filter(point => Number.isFinite(point.y)).map(point => point.y)), ...thresholdValues);
                    return max + Math.max((max - min) * 0.05, 0.01);
                },
            } : {}),
            tickAmount: 4,
            title: { text: `${raw.labels[kind]} (${kind === 'level' ? raw.levelUnit : raw.flowUnit})`, style: { color: '#cbd5e1', fontSize: '11px' } },
            labels: { style: { colors: '#cbd5e1', fontSize: '10px' }, formatter: kind === 'level' ? level : flow },
        })),
        tooltip: {
            theme: dark ? 'dark' : 'light', shared: false, intersect: false,
            x: { formatter: timestamp => date.format(new Date(timestamp)) },
            y: { formatter: (value, { seriesIndex }) => series[seriesIndex].kind === 'level'
                ? `${level(value)} ${raw.levelUnit} ${raw.datum}` : `${flow(value)} ${raw.flowUnit}` },
        },
        annotations: {
            xaxis: now >= start && now <= end ? [{ x: now, borderColor: '#94a3b8', strokeDashArray: 4, label: { text: raw.labels.now, style: { background: '#334155', color: '#ffffff', fontSize: '10px' } } }] : [],
            yaxis: thresholds.map(item => ({
                y: item.value, yAxisIndex: kinds.indexOf('level'), borderColor: item.color, strokeDashArray: 5,
            })),
        },
        theme: { mode: dark ? 'dark' : 'light' },
    };
}
