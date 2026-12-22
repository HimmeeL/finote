/* =============================================================================
   Finote chart defaults (Chart.js 4). Loaded only on pages that call
   page_end(['charts' => true]).

   Finote.charts.colors()      -> current theme colors read from CSS tokens
   Finote.charts.bar(el, cfg)  -> income vs expense style bar chart
   Finote.charts.doughnut(el, labels, values, colors)
   Finote.charts.line(el, cfg)
   ============================================================================= */
(function () {
    'use strict';
    if (!window.Chart) return;
    const css = (name) => getComputedStyle(document.documentElement).getPropertyValue(name).trim();
    const registry = [];
    /** Layout unit: 1 on phones and laptops, more on big screens (the root text size in app.css). Sizes below are × u. */
    const unit = () => (parseFloat(getComputedStyle(document.documentElement).fontSize) || 16) / 16;

    function colors() {
        return {
            text: css('--text'), text2: css('--text-2'), text3: css('--text-3'),
            grid: css('--chart-grid'), surface: css('--surface'), border: css('--border'),
            primary: css('--primary'), income: css('--income'), expense: css('--expense'), warning: css('--warning'),
        };
    }

    function applyDefaults() {
        const c = colors(), u = unit();
        Chart.defaults.font.family = "'Plus Jakarta Sans', system-ui, sans-serif";
        Chart.defaults.font.size = 12 * u;
        Chart.defaults.color = c.text3;
        Chart.defaults.borderColor = c.grid;
        Chart.defaults.plugins.legend.display = false;
        Chart.defaults.plugins.tooltip.backgroundColor = c.surface;
        Chart.defaults.plugins.tooltip.titleColor = c.text;
        Chart.defaults.plugins.tooltip.bodyColor = c.text2;
        Chart.defaults.plugins.tooltip.borderColor = c.border;
        Chart.defaults.plugins.tooltip.borderWidth = 1;
        Chart.defaults.plugins.tooltip.padding = 12 * u;
        Chart.defaults.plugins.tooltip.cornerRadius = 10 * u;
        Chart.defaults.plugins.tooltip.boxPadding = 4 * u;
        Chart.defaults.plugins.tooltip.usePointStyle = true;
        Chart.defaults.maintainAspectRatio = false;
        Chart.defaults.animation.duration = 500;
    }
    applyDefaults();

    const rpTick = (v) => window.Finote.rpShort(v).replace('Rp ', '');
    /** Axis and tooltip texts for amounts in another currency (cfg.cur, e.g. "USDC"). */
    const curTick = (cur) => (v) => window.Finote.money(v, cur).replace(cur, '').replace('US$', '').trim();
    const curLabel = (cur) => (ctx) => ' ' + (ctx.dataset.label ? ctx.dataset.label + ': ' : '') + window.Finote.money(ctx.parsed.y, cur);
    const rpLabel = (ctx) => ' ' + (ctx.dataset.label ? ctx.dataset.label + ': ' : '') + window.Finote.rp(ctx.parsed.y ?? ctx.parsed);

    /** Vertical gradient: full colour at the top, faded (and lightened) at the bottom. */
    function fade(hex, bottom, top = 1) {
        const rgba = (a) => hex + Math.round(a * 255).toString(16).padStart(2, '0');
        return (ctx) => {
            const area = ctx.chart.chartArea;
            if (!area) return hex;
            const g = ctx.chart.ctx.createLinearGradient(0, area.top, 0, area.bottom);
            g.addColorStop(0, rgba(top));
            g.addColorStop(1, rgba(bottom));
            return g;
        };
    }

    function make(el, build) {
        const canvas = typeof el === 'string' ? document.getElementById(el) : el;
        if (!canvas) return null;
        const entry = { canvas, build, chart: null };
        entry.chart = new Chart(canvas, build(colors(), unit()));
        registry.push(entry);
        return entry.chart;
    }

    /** cfg: { labels, datasets: [{label, data, color: 'income'|'expense'|'primary'|hex}] , stacked } */
    function bar(el, cfg) {
        return make(el, (c, u) => ({
            type: 'bar',
            data: {
                labels: cfg.labels,
                datasets: cfg.datasets.map((d) => ({
                    label: d.label, data: d.data,
                    backgroundColor: fade(c[d.color] || d.color, 0.45), borderRadius: 9 * u, borderSkipped: false,
                    maxBarThickness: 24 * u, categoryPercentage: 0.62, barPercentage: 0.9,
                })),
            },
            options: {
                interaction: { mode: 'index', intersect: false },
                scales: {
                    x: { grid: { display: false }, border: { display: false }, stacked: !!cfg.stacked, ticks: { maxRotation: 0, autoSkipPadding: 10 * u } },
                    y: { grid: { color: c.grid }, border: { display: false }, ticks: { callback: rpTick, maxTicksLimit: 5 }, beginAtZero: true, stacked: !!cfg.stacked },
                },
                plugins: { tooltip: { callbacks: { label: rpLabel } } },
            },
        }));
    }

    function doughnut(el, labels, values, colorList) {
        return make(el, (c, u) => ({
            type: 'doughnut',
            data: { labels, datasets: [{ data: values, backgroundColor: colorList, borderWidth: 0, spacing: 4 * u, borderRadius: 8 * u, hoverOffset: 6 * u }] },
            options: {
                cutout: '72%',
                plugins: {
                    tooltip: {
                        callbacks: {
                            label: (ctx) => {
                                const total = ctx.dataset.data.reduce((a, b) => a + b, 0) || 1;
                                return ' ' + window.Finote.rp(ctx.parsed) + ' (' + (ctx.parsed / total * 100).toFixed(1).replace('.', ',') + '%)';
                            },
                        },
                    },
                },
            },
        }));
    }

    /** cfg: { labels, datasets: [{label, data, color, fill, dashed}], cur } */
    function line(el, cfg) {
        const foreign = cfg.cur && cfg.cur !== 'IDR';
        return make(el, (c, u) => ({
            type: 'line',
            data: {
                labels: cfg.labels,
                datasets: cfg.datasets.map((d) => {
                    const col = c[d.color] || d.color;
                    return {
                        label: d.label, data: d.data, borderColor: col, borderWidth: 2.5 * u, tension: 0.35,
                        pointRadius: 0, pointHoverRadius: 5 * u, pointBackgroundColor: col, spanGaps: true,
                        borderDash: d.dashed ? [6 * u, 6 * u] : [],
                        fill: d.fill ? 'origin' : false, backgroundColor: d.fill ? fade(col, 0, 0.35) : col,
                    };
                }),
            },
            options: {
                interaction: { mode: 'index', intersect: false },
                scales: {
                    // flat labels; a phone shows fewer of them instead of tilting them
                    x: { grid: { display: false }, border: { display: false }, ticks: { maxTicksLimit: matchMedia('(max-width: 45em)').matches ? 5 : 8, maxRotation: 0, autoSkipPadding: 14 * u } },
                    y: { grid: { color: c.grid }, border: { display: false }, ticks: { callback: foreign ? curTick(cfg.cur) : rpTick, maxTicksLimit: 5 }, beginAtZero: true },
                },
                plugins: { tooltip: { callbacks: { label: foreign ? curLabel(cfg.cur) : rpLabel } } },
            },
        }));
    }

    // The window moved to another monitor or was resized across sizes: draw again with the new text size.
    let drawnAt = unit(), waiting = 0;
    window.addEventListener('resize', () => {
        clearTimeout(waiting);
        waiting = setTimeout(() => {
            if (Math.abs(unit() - drawnAt) < 0.01) return;
            drawnAt = unit();
            applyDefaults();
            registry.forEach((r) => { r.chart.destroy(); r.chart = new Chart(r.canvas, r.build(colors(), drawnAt)); });
        }, 200);
    });

    window.Finote = window.Finote || {};
    window.Finote.charts = { colors, bar, doughnut, line };
})();
