/* =============================================================================
   Finote's charts (Chart.js 4). Loaded only on pages that call page_end(['charts' => true]).

   A chart is a <canvas data-chart='{"type": "line" | "bar" | "doughnut", ...}'>, see chart_html() in
   app/visuals.php; what else each type takes stands at line(), bar() and doughnut() below. When the page
   changes in place (live.js) and other figures stand there, the chart moves on to them.
   Finote.charts.redraw(): all of them again, in the colours of now.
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
            primary: css('--primary'), income: css('--income'), expense: css('--expense'), balance: css('--balance'), warning: css('--warning'),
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
        Chart.defaults.plugins.tooltip.footerColor = c.text3;
        Chart.defaults.plugins.tooltip.footerFont = { weight: 500 };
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

    /** Without any amount yet the axis still shows sensible steps (0, 50 rb, 100 rb) instead of 0, 1, 1. */
    const empty = (datasets) => (datasets.every((d) => d.data.every((v) => !v)) ? { suggestedMax: 100000 } : {});
    const rpTick = (v) => window.Finote.rpShort(v).replace(/Rp\s/, '');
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

    // Each of these returns what Chart.js needs, for the colours c and the layout unit u of now.
    /** cfg: { labels, datasets: [{label, data, color: 'income'|'expense'|'primary'|hex}] , stacked } */
    function bar(cfg) {
        return (c, u) => ({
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
                    y: { grid: { color: c.grid }, border: { display: false }, ticks: { callback: rpTick, maxTicksLimit: 5 }, beginAtZero: true, stacked: !!cfg.stacked, ...empty(cfg.datasets) },
                },
                plugins: { tooltip: { callbacks: { label: rpLabel } } },
            },
        });
    }

    /** cfg: { labels, data, colors } */
    function doughnut(cfg) {
        return (c, u) => ({
            type: 'doughnut',
            data: { labels: cfg.labels, datasets: [{ data: cfg.data, backgroundColor: cfg.colors, borderWidth: 0, spacing: 4 * u, borderRadius: 8 * u, hoverOffset: 6 * u }] },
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
        });
    }

    /** Axis limits for a line that moves around a big number: near its lowest value instead of at zero, but
        never so tight that a small change looks like a big one. */
    function fitted(values) {
        const lo = Math.min(...values), hi = Math.max(...values);
        const span = Math.max(hi - lo, Math.max(Math.abs(lo), Math.abs(hi)) * 0.25) || 1;
        const room = (span - (hi - lo)) / 2 + span * 0.2;
        return { suggestedMin: lo >= 0 ? Math.max(0, lo - room) : lo - room, suggestedMax: hi <= 0 ? Math.min(0, hi + room) : hi + room };
    }

    /** Writes the newest value beside the last point: under it when the line comes from above, else over it. */
    const endLabel = {
        id: 'endLabel',
        afterDatasetsDraw(chart) {
            const { ctx, chartArea: area } = chart, points = chart.getDatasetMeta(0).data, c = colors(), u = unit();
            const last = points[points.length - 1], before = points[points.length - 2];
            if (!last) return;
            const under = before && before.y < last.y - 1 && last.y + 28 * u < area.bottom;
            const text = window.Finote.rpShort(chart.data.datasets[0].data[points.length - 1]);
            ctx.save();
            ctx.font = '800 ' + 13 * u + 'px ' + Chart.defaults.font.family;
            ctx.textAlign = 'right';
            ctx.textBaseline = under ? 'top' : 'bottom';
            ctx.lineJoin = 'round';
            ctx.lineWidth = 4 * u;
            ctx.strokeStyle = c.surface;
            ctx.fillStyle = c.text;
            const x = last.x + 5 * u, y = last.y + (under ? 10 : -10) * u;
            ctx.strokeText(text, x, y);
            ctx.fillText(text, x, y);
            ctx.restore();
        },
    };

    /** cfg: { labels, datasets: [{label, data, color, fill, dashed}], cur, titles, notes, fit }
        titles, notes: the tooltip's title and extra line for each point.
        fit: for one total over time: axis around the values (fitted), the last point marked with its value. */
    function line(cfg) {
        const foreign = cfg.cur && cfg.cur !== 'IDR';
        return (c, u) => ({
            type: 'line',
            plugins: cfg.fit ? [endLabel] : [],
            data: {
                labels: cfg.labels,
                datasets: cfg.datasets.map((d) => {
                    const col = c[d.color] || d.color;
                    return {
                        label: d.label, data: d.data, borderColor: col, borderWidth: 2.5 * u, tension: 0.35,
                        pointRadius: 0, pointHoverRadius: 5 * u, pointBackgroundColor: col, spanGaps: true,
                        borderDash: d.dashed ? [6 * u, 6 * u] : [],
                        fill: d.fill ? 'origin' : false, backgroundColor: d.fill ? fade(col, 0, 0.35) : col,
                        ...(cfg.fit ? {
                            cubicInterpolationMode: 'monotone', clip: false,
                            pointRadius: (ctx) => (ctx.dataIndex === d.data.length - 1 ? 5 * u : 0), pointBorderColor: c.surface, pointBorderWidth: 2 * u,
                        } : {}),
                    };
                }),
            },
            options: {
                interaction: { mode: 'index', intersect: false },
                layout: cfg.fit ? { padding: { right: 8 * u, top: 4 * u } } : {},
                scales: {
                    // flat labels; a phone shows fewer of them instead of tilting them
                    x: { grid: { display: false }, border: { display: false }, ticks: { maxTicksLimit: matchMedia('(max-width: 45em)').matches ? 5 : 8, maxRotation: 0, autoSkipPadding: 14 * u } },
                    y: { grid: { color: c.grid }, border: { display: false }, ticks: { callback: foreign ? curTick(cfg.cur) : rpTick, maxTicksLimit: 5 },
                        ...(cfg.fit ? fitted(cfg.datasets[0].data) : { beginAtZero: true }) },
                },
                plugins: { tooltip: { callbacks: {
                    label: foreign ? curLabel(cfg.cur) : rpLabel,
                    ...(cfg.titles ? { title: (items) => cfg.titles[items[0].dataIndex] } : {}),
                    ...(cfg.notes ? { footer: (items) => cfg.notes[items[0].dataIndex] } : {}),
                } } },
            },
        });
    }

    /** Draws what stands in the page now: new charts, those with other figures (they move there), and none for a canvas that is gone. */
    function sync() {
        registry.filter((r) => !r.canvas.isConnected).forEach((r) => { r.chart.destroy(); registry.splice(registry.indexOf(r), 1); });
        document.querySelectorAll('canvas[data-chart]').forEach((canvas) => {
            const said = canvas.dataset.chart;
            let r = registry.find((x) => x.canvas === canvas);
            if (r?.said === said) return;
            const cfg = JSON.parse(said), build = { bar, line, doughnut }[cfg.type](cfg), next = build(colors(), unit());
            const had = r?.chart;
            if (!r) registry.push(r = { canvas });
            Object.assign(r, { said, build });
            if (had && had.config.type === next.type && had.data.datasets.length === next.data.datasets.length) {
                had.data.labels = next.data.labels;
                next.data.datasets.forEach((d, i) => Object.assign(had.data.datasets[i], d));
                had.options = next.options;
                had.update();
            } else {
                had?.destroy();
                r.chart = new Chart(canvas, next);
            }
        });
    }

    /** Every chart again with the colours and the text size of now, all at once (without growing in). */
    function redraw() {
        drawnAt = unit();
        applyDefaults();
        const { animation } = Chart.defaults;
        Chart.defaults.animation = false;
        registry.forEach((r) => { r.chart.destroy(); r.chart = new Chart(r.canvas, r.build(colors(), drawnAt)); });
        Chart.defaults.animation = animation;
    }

    // The window moved to another monitor or was resized across sizes: draw again with the new text size.
    let drawnAt = unit(), waiting = 0;
    window.addEventListener('resize', () => {
        clearTimeout(waiting);
        waiting = setTimeout(() => { if (Math.abs(unit() - drawnAt) >= 0.01) redraw(); }, 200);
    });

    sync();
    document.addEventListener('page:renewed', (e) => { sync(); if (e.detail.theme) redraw(); });
    window.Finote.charts = { redraw };
})();
