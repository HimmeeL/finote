<?php
require __DIR__ . '/../app/bootstrap.php';
$user = require_login();
$uid = (int) $user['id'];

$view = input('view') === 'year' ? 'year' : 'month';
[$year, $month] = parse_ym(input('month'));
if ($view === 'year') {
    $year = (int) (preg_match('/^\d{4}$/', (string) input('year')) ? input('year') : date('Y'));
    $from = "$year-01-01";
    $to = "$year-12-31";
    $pFrom = ($year - 1) . '-01-01';
    $pTo = ($year - 1) . '-12-31';
    $periodLabel = (string) $year;
    $prevLabel = (string) ($year - 1);
} else {
    [$from, $to] = month_bounds($year, $month);
    [$py, $pm] = shift_month($year, $month, -1);
    [$pFrom, $pTo] = month_bounds($py, $pm);
    $periodLabel = month_name($month) . ' ' . $year;
    $prevLabel = month_name($pm);
}

// Only what has happened counts; scheduled (future-dated) entries wait for their day.
$until = min($to, today());
$totals = period_totals($uid, $from, $until);
$prev = period_totals($uid, $pFrom, min($pTo, today()));
$expCats = category_breakdown($uid, 'expense', $from, $until);
$incCats = category_breakdown($uid, 'income', $from, $until);
$prevCats = [];
foreach (category_breakdown($uid, 'expense', $pFrom, $pTo) as $c) {
    $prevCats[$c['name']] = $c['total'];
}
$elapsedTo = min($to, today());
$days = max(1, (int) ((strtotime($elapsedTo) - strtotime($from)) / 86400) + 1);
$avgDaily = $from <= today() ? $totals['expense'] / $days : 0;

$top = rows("SELECT t.amount, t.date, COALESCE(NULLIF(t.description,''), c.name, 'Uncategorized') AS title, c.name AS category,
                    COALESCE(c.color,'slate') AS color, COALESCE(c.icon,'tag') AS icon, a.name AS account
               FROM transactions t JOIN accounts a ON a.id = t.account_id LEFT JOIN categories c ON c.id = t.category_id
              WHERE t.user_id = ? AND t.type = 'expense' AND t.date BETWEEN ? AND ?
              ORDER BY t.amount DESC LIMIT 8", [$uid, $from, $until]);

$chartJs = '';
if ($view === 'year') {
    $series = monthly_series($uid, 12, $year, 12);
    $chartJs = 'Finote.charts.bar("chart-main", { labels: ' . json_encode(array_map(fn($s) => month_name($s['month'], true), $series))
        . ', datasets: [{ label: "Income", data: ' . json_encode(array_column($series, 'income')) . ', color: "income" },'
        . '{ label: "Spending", data: ' . json_encode(array_column($series, 'expense')) . ', color: "expense" }] });';
} else {
    // Cumulative spending this month vs last month, day by day
    $cur = daily_expense($uid, $from, $to);
    $old = daily_expense($uid, $pFrom, $pTo);
    $n = (int) date('t', strtotime($from));
    $pn = (int) date('t', strtotime($pFrom));
    $labels = $a = $b = [];
    $sa = $sb = 0;
    for ($d = 1; $d <= max($n, $pn); $d++) {
        $labels[] = (string) $d;
        $k = sprintf('%04d-%02d-%02d', $year, $month, $d);
        $pk = sprintf('%s-%02d', substr($pFrom, 0, 7), $d);
        if ($d <= $n && $k <= today()) {
            $sa += $cur[$k] ?? 0;
            $a[] = $sa;
        } else {
            $a[] = null;
        }
        $sb += $d <= $pn ? ($old[$pk] ?? 0) : 0;
        $b[] = $d <= $pn ? $sb : null;
    }
    $chartJs = 'Finote.charts.line("chart-main", { labels: ' . json_encode($labels) . ', datasets: ['
        . '{ label: "' . month_name($month) . '", data: ' . json_encode($a) . ', color: "primary", fill: true },'
        . '{ label: "' . $prevLabel . '", data: ' . json_encode($b) . ', color: "' . palette_hex('slate') . '", dashed: true }] });';
    $hm = month_heatmap($uid, $year, $month);
}
if ($expCats) {
    $chartJs .= 'Finote.charts.doughnut("chart-cats", ' . json_encode(array_column($expCats, 'name')) . ', ' . json_encode(array_column($expCats, 'total'))
        . ', ' . json_encode(array_map(fn($c) => palette_hex($c['color']), $expCats)) . ');';
}

$change = fn(float $now, float $before) => $before > 0 ? ($now - $before) / $before * 100 : null;
$trend = function (?float $chg, bool $upIsGood) {
    if ($chg === null) {
        return '<span class="text-3">new</span>';
    }
    $good = $upIsGood ? $chg >= 0 : $chg <= 0;
    return '<span class="trend ' . ($good ? 'trend--good' : 'trend--bad') . '">' . icon($chg >= 0 ? 'trending-up' : 'trending-down') . e(pct(abs($chg))) . '</span>';
};

$switch = $view === 'year'
    ? '<div class="month-switch"><a class="btn btn-ghost btn-icon btn-sm" href="?view=year&year=' . ($year - 1) . '" aria-label="Previous year">' . icon('chevron-left') . '</a><span class="month-switch__label">' . $year . '</span><a class="btn btn-ghost btn-icon btn-sm" href="?view=year&year=' . ($year + 1) . '" aria-label="Next year">' . icon('chevron-right') . '</a></div>'
    : month_switcher($year, $month);
$exportQ = $view === 'year' ? ['year' => $year] : ['month' => ym($year, $month)];

page_start('Reports', 'reports', [
    'subtitle' => 'How your money moved in ' . $periodLabel,
    'actions'  => '<a class="btn btn-secondary" href="' . e(url('api/export.php', $exportQ)) . '">' . icon('download') . ' Export CSV</a>'
        . '<button type="button" class="btn btn-ghost btn-icon" onclick="window.print()" aria-label="Print" title="Print">' . icon('printer') . '</button>',
]);
?>
<div class="row-between wrap">
    <nav class="tabs" aria-label="Period">
        <a class="tab<?= $view === 'month' ? ' is-active' : '' ?>" href="?view=month"><?= icon('calendar') ?> Monthly</a>
        <a class="tab<?= $view === 'year' ? ' is-active' : '' ?>" href="?view=year"><?= icon('calendar-stats') ?> Yearly</a>
    </nav>
    <?= $switch ?>
</div>

<div class="grid grid-4">
    <div class="card stat">
        <span class="stat__label">Income</span>
        <span class="stat__value text-income"><?= e(money($totals['income'])) ?></span>
        <span class="stat__meta"><?= $trend($change($totals['income'], $prev['income']), true) ?> vs <?= e($prevLabel) ?></span>
    </div>
    <div class="card stat">
        <span class="stat__label">Spending</span>
        <span class="stat__value text-expense"><?= e(money($totals['expense'])) ?></span>
        <span class="stat__meta"><?= $trend($change($totals['expense'], $prev['expense']), false) ?> vs <?= e($prevLabel) ?></span>
    </div>
    <div class="card stat">
        <span class="stat__label">Kept (net)</span>
        <span class="stat__value"><?= amount_html($totals['net'], 'auto') ?></span>
        <span class="stat__meta"><?= $totals['savings_rate'] === null ? 'No income' : e(pct($totals['savings_rate'])) . ' of income' ?></span>
    </div>
    <div class="card stat">
        <span class="stat__label">Average per day</span>
        <span class="stat__value"><?= e(money($avgDaily)) ?></span>
        <span class="stat__meta"><?= $totals['count'] ?> transaction<?= $totals['count'] === 1 ? '' : 's' ?></span>
    </div>
</div>

<div class="grid grid-main">
    <div class="card">
        <div class="card__head">
            <div>
                <h2 class="card__title"><?= icon($view === 'year' ? 'chart-bar' : 'chart-line') ?> <?= $view === 'year' ? 'Income vs spending by month' : 'Spending pace' ?></h2>
                <p class="card__sub"><?= $view === 'year' ? 'All of ' . $year : 'Running total this month compared with ' . e($prevLabel) ?></p>
            </div>
            <span class="legend">
                <?php if ($view === 'year'): ?><span><i class="key key--income"></i>Income</span><span><i class="key key--expense"></i>Spending</span>
                <?php else: ?><span><i class="key key--primary"></i><?= e(month_name($month)) ?></span><span><i class="key c-slate"></i><?= e($prevLabel) ?></span><?php endif; ?>
            </span>
        </div>
        <div class="card__body"><div class="chart-box"><canvas id="chart-main" role="img" aria-label="Chart"></canvas></div></div>
    </div>
    <?php if ($view === 'month'): ?>
        <div class="card">
            <div class="card__head">
                <div>
                    <h2 class="card__title"><?= icon('calendar-heart') ?> Spending calendar</h2>
                    <p class="card__sub"><?= $hm['no_spend_days'] ?> no-spend day<?= $hm['no_spend_days'] === 1 ? '' : 's' ?> so far</p>
                </div>
            </div>
            <div class="card__body stack">
                <?= heatmap_html($hm) ?>
                <div class="heatmap-legend">Less <i></i><i></i><i></i><i></i><i></i> More</div>
            </div>
        </div>
    <?php else: ?>
        <div class="card">
            <div class="card__head"><h2 class="card__title"><?= icon('coin') ?> Income sources</h2></div>
            <div class="card__body stack">
                <?php if (!$incCats): ?><?= empty_state('coin', 'No income recorded') ?><?php endif; ?>
                <?php foreach ($incCats as $c): ?>
                    <div class="stack-sm c-<?= e(palette_key($c['color'])) ?>">
                        <div class="row-between text-sm"><span class="row-sm"><span class="dot"></span><?= e($c['name']) ?></span><span class="fw-700"><?= e(money_short($c['total'])) ?></span></div>
                        <?= progress_bar($c['share'], 'color') ?>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endif; ?>
</div>

<div class="grid grid-main">
    <div class="card">
        <div class="card__head">
            <div>
                <h2 class="card__title"><?= icon('category') ?> Spending by category</h2>
                <p class="card__sub">Compared with <?= e($prevLabel) ?></p>
            </div>
        </div>
        <div class="card__body--flush">
            <?php if (!$expCats): ?>
                <?= empty_state('chart-pie', 'No spending in ' . $periodLabel) ?>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="table">
                        <thead><tr><th>Category</th><th class="num">Amount</th><th class="num hide-sm">Share</th><th class="num">vs <?= e($prevLabel) ?></th></tr></thead>
                        <tbody>
                        <?php foreach ($expCats as $c): ?>
                            <tr>
                                <td><div class="row"><?= icon_tile($c['icon'], $c['color'], 'sm') ?><div><strong><?= e($c['name']) ?></strong><div class="text-xs text-3"><?= (int) $c['cnt'] ?> transaction<?= (int) $c['cnt'] === 1 ? '' : 's' ?></div></div></div></td>
                                <td class="num fw-700"><?= e(money($c['total'])) ?></td>
                                <td class="num hide-sm" style="min-width:120px"><div class="c-<?= e(palette_key($c['color'])) ?>"><?= progress_bar($c['share'], 'color') ?></div><span class="text-xs text-3"><?= e(pct($c['share'], 1)) ?></span></td>
                                <td class="num"><?= $trend($change($c['total'], $prevCats[$c['name']] ?? 0), false) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                        <tfoot><tr><td>Total</td><td class="num"><?= e(money($totals['expense'])) ?></td><td class="num hide-sm">100%</td><td class="num"><?= $trend($change($totals['expense'], $prev['expense']), false) ?></td></tr></tfoot>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>
    <div class="stack">
        <?php if ($expCats): ?>
            <div class="card">
                <div class="card__head"><h2 class="card__title"><?= icon('chart-pie') ?> Share</h2></div>
                <div class="card__body"><div class="donut-wrap chart-box--sm"><canvas id="chart-cats" role="img" aria-label="Spending share by category"></canvas>
                    <div class="donut-center"><div><strong><?= count($expCats) ?></strong><small>categories</small></div></div></div></div>
            </div>
        <?php endif; ?>
        <div class="card">
            <div class="card__head"><h2 class="card__title"><?= icon('receipt') ?> Biggest expenses</h2></div>
            <div class="card__body--flush">
                <?php if (!$top): ?><?= empty_state('receipt', 'Nothing yet') ?><?php endif; ?>
                <div class="list">
                    <?php foreach ($top as $t): ?>
                        <div class="list-row">
                            <?= icon_tile($t['icon'], $t['color'], 'sm') ?>
                            <div class="list-row__main"><span class="list-row__title"><?= e($t['title']) ?></span><span class="list-row__meta"><?= e(fmt_date($t['date'])) ?><span class="sep"></span><?= e($t['account']) ?></span></div>
                            <?= amount_html($t['amount'], 'expense') ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    </div>
</div>
<?php page_end(['charts' => true, 'inline' => $chartJs]); ?>
