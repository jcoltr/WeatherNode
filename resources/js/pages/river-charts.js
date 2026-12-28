import { riverChartPanels } from '../river-chart-options';

const controllers = new Map();
let observer;

async function renderRiverChart(panel) {
    const raw = JSON.parse(panel.querySelector('.river-chart-data').textContent);
    const target = panel.querySelector('[data-river-chart-canvas]');
    const status = panel.querySelector('[data-river-chart-status]');
    const select = panel.querySelector('[data-river-history-hours]');
    const forecast = panel.querySelector('[data-river-forecast-hours]');
    const controls = [select, forecast].filter(Boolean);
    const timeZone = window.Meteo?.stationTimezone || 'UTC';
    const locale = window.Meteo?.jsLocale || 'en-US';
    let charts = [];
    const destroyCharts = () => { charts.forEach(chart => chart.destroy()); charts = []; };
    controls.forEach(control => control.disabled = true);
    controllers.set(panel, destroyCharts);
    try {
        const { default: ApexCharts } = await import('../themed-apexcharts');
        const draw = async () => {
            if (!panel.isConnected) return;
            destroyCharts();
            target.replaceChildren();
            target.classList.add('space-y-5');
            const panels = riverChartPanels(raw, { hours: Number(select?.value || 12), forecastHours: forecast?.value ?? 12, timeZone, locale, dark: document.documentElement.classList.contains('dark') });
            status.textContent = panels.length ? '' : raw.labels.empty;
            target.hidden = !panels.length;
            for (const graph of panels) {
                const section = document.createElement('section');
                section.dataset.riverQuantity = graph.kind;
                const heading = document.createElement('h4');
                heading.className = 'text-sm font-medium text-ui-secondary';
                heading.textContent = graph.title;
                const canvas = document.createElement('div');
                section.append(heading, canvas);
                target.append(section);
                const chart = new ApexCharts(canvas, graph.options);
                charts.push(chart);
                await chart.render();
                const thresholdLegend = document.createElement('ul');
                thresholdLegend.className = 'flex flex-wrap justify-center gap-x-4 gap-y-2 pb-3 text-xs text-ui-muted';
                for (const item of graph.thresholds) {
                    const entry = document.createElement('li');
                    entry.className = 'flex items-center gap-2';
                    const swatch = document.createElement('span');
                    swatch.style.cssText = `display:inline-block;width:24px;border-top:2px dashed ${item.color}`;
                    swatch.setAttribute('aria-hidden', 'true');
                    entry.append(swatch, document.createTextNode(item.text));
                    thresholdLegend.append(entry);
                }
                if (graph.thresholds.length) section.append(thresholdLegend);
            }
        };
        let pending = false;
        controls.forEach(control => control.addEventListener('change', async () => {
            if (pending) return;
            pending = true;
            controls.forEach(control => control.disabled = true);
            try { await draw(); } catch (error) {
                status.textContent = raw.labels.error;
                console.error('Failed to update river chart:', error);
            } finally { pending = false; controls.forEach(control => control.disabled = false); }
        }));
        await draw();
    } catch (error) {
        status.textContent = raw.labels.error;
        console.error('Failed to load river chart:', error);
    } finally {
        controls.forEach(control => control.disabled = false);
    }
}

function initRiverCharts(root = document) {
    const panels = root.querySelectorAll('[data-river-chart]');
    if ('IntersectionObserver' in window) {
        observer = new IntersectionObserver(entries => {
            for (const entry of entries) {
                if (!entry.isIntersecting) continue;
                observer.unobserve(entry.target);
                void renderRiverChart(entry.target);
            }
        }, { rootMargin: '200px' });
        panels.forEach(panel => observer.observe(panel));
    } else {
        panels.forEach(panel => void renderRiverChart(panel));
    }
}

function initRefresh() {
    const root = document.querySelector('[data-river-panels]');
    if (!root) return;
    const button = document.querySelector('[data-river-refresh]');
    const status = document.querySelector('[data-river-refresh-status]');
    let pending = false;
    let lastChecked = Date.now();
    const refresh = async () => {
        if (pending || document.hidden) return;
        pending = true;
        if (button) button.disabled = true;
        try {
            const url = new URL(root.dataset.refreshUrl, window.location.href);
            url.searchParams.set('units', window.Meteo?.activeUnits === 'imperial' ? 'imperial' : 'metric');
            const response = await fetch(url, { credentials: 'same-origin', headers: { Accept: 'text/html' } });
            if (!response.ok) throw new Error(`River refresh returned ${response.status}`);
            const html = await response.text();
            const saved = new Map([...root.querySelectorAll('[data-gauge-key]')].map(panel => [panel.dataset.gaugeKey, {
                history: panel.querySelector('[data-river-history-hours]')?.value,
                forecast: panel.querySelector('[data-river-forecast-hours]')?.value,
            }]));
            observer?.disconnect();
            for (const [panel, destroy] of controllers) {
                if (root.contains(panel)) { destroy(); controllers.delete(panel); }
            }
            root.innerHTML = html;
            for (const panel of root.querySelectorAll('[data-gauge-key]')) {
                const state = saved.get(panel.dataset.gaugeKey);
                for (const [key, selector] of [['history', '[data-river-history-hours]'], ['forecast', '[data-river-forecast-hours]']]) {
                    const control = panel.querySelector(selector);
                    if (control && state?.[key] && [...control.options].some(option => option.value === state[key])) control.value = state[key];
                }
            }
            initRiverCharts(root);
            lastChecked = Date.now();
            if (status) status.textContent = `${root.dataset.refreshOk} · ${new Date().toLocaleTimeString(window.Meteo?.jsLocale || 'en-US')}`;
        } catch (error) {
            if (status) status.textContent = root.dataset.refreshError;
            console.error('River refresh failed:', error);
        } finally {
            pending = false;
            if (button) button.disabled = false;
        }
    };
    button?.addEventListener('click', () => void refresh());
    window.setInterval(() => void refresh(), 5 * 60_000);
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden && Date.now() - lastChecked >= 5 * 60_000) void refresh();
    });
}

function init() { initRiverCharts(); initRefresh(); }

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init, { once: true });
} else {
    init();
}
