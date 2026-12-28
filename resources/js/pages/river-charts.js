import { riverChartOptions } from '../river-chart-options';

async function renderRiverChart(panel) {
    const raw = JSON.parse(panel.querySelector('.river-chart-data').textContent);
    const target = panel.querySelector('[data-river-chart-canvas]');
    const status = panel.querySelector('[data-river-chart-status]');
    const select = panel.querySelector('select');
    const timeZone = window.Meteo?.stationTimezone || 'UTC';
    const locale = window.Meteo?.jsLocale || 'en-US';
    let chart;
    select.disabled = true;
    try {
        const { default: ApexCharts } = await import('../themed-apexcharts');
        const draw = async () => {
            if (chart) {
                chart.destroy();
                chart = null;
            }
            const options = riverChartOptions(raw, { hours: Number(select.value), timeZone, locale, dark: document.documentElement.classList.contains('dark') });
            status.textContent = options ? '' : raw.labels.empty;
            target.hidden = !options;
            if (options) {
                chart = new ApexCharts(target, options);
                await chart.render();
            }
        };
        let pending = false;
        select.addEventListener('change', async () => {
            if (pending) return;
            pending = true;
            select.disabled = true;
            try { await draw(); } catch (error) {
                status.textContent = raw.labels.error;
                console.error('Failed to update river chart:', error);
            } finally { pending = false; select.disabled = false; }
        });
        await draw();
    } catch (error) {
        status.textContent = raw.labels.error;
        console.error('Failed to load river chart:', error);
    } finally {
        select.disabled = false;
    }
}

function initRiverCharts() {
    const panels = document.querySelectorAll('[data-river-chart]');
    if ('IntersectionObserver' in window) {
        const observer = new IntersectionObserver(entries => {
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

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initRiverCharts, { once: true });
} else {
    initRiverCharts();
}
