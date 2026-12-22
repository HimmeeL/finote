<?php
require __DIR__ . '/../app/bootstrap.php';
$user = require_login();
$uid = (int) $user['id'];

$h = financial_health($uid);
$nw = net_worth($uid);
$avg = $h['avg'];

// 50/30/20 over the last 3 months: needs / wants / kept (category names as stored, in English)
const NEEDS = ['Housing', 'Bills & utilities', 'Transport', 'Health', 'Education', 'Food & drinks', 'Family', 'Fees & charges'];
[$fy, $fm] = shift_month((int) date('Y'), (int) date('n'), -2);
[$from3] = month_bounds($fy, $fm);
$needs = $wants = 0;
foreach (category_breakdown($uid, 'expense', $from3, today()) as $c) {
    in_array($c['name'], NEEDS, true) ? $needs += $c['total'] : $wants += $c['total'];
}
$inc3 = $avg['income_total'];
$kept = max(0, $inc3 - $needs - $wants);
$split = $inc3 > 0 ? [
    ['Needs', $needs / $inc3 * 100, 50, 'orange', 'Rent, bills, food, transport, health, education'],
    ['Wants', $wants / $inc3 * 100, 30, 'pink', 'Shopping, entertainment and everything else'],
    ['Saved', $kept / $inc3 * 100, 20, 'green', 'What was left of your income'],
] : [];

$emergencyTarget = $avg['expense'] * 6;
$liquid = max(0, $nw['accounts'] + $nw['savings']);

page_start(t('Money health'), 'health', ['subtitle' => t('A quick check-up of your finances, with tips to improve')]);
?>
<section class="card health-top">
    <div class="hero-grid health-hero">
        <?= gauge_html($h['score']) ?>
        <div class="stack-sm">
            <span class="badge badge-color c-<?= e($h['tone']) ?>" style="align-self:flex-start"><?= icon('heart-rate-monitor') ?> <?= e($h['grade']) ?></span>
            <h2 style="font-size:1.5rem;font-weight:800;letter-spacing:-0.03em">
                <?= te($h['score'] >= 80 ? 'Your finances are in great shape.' : ($h['score'] >= 60 ? 'You are doing well, with room to grow.' : ($h['score'] >= 40 ? 'A fair start. A few habits will lift this.' : 'Let\'s get things back on track.'))) ?>
            </h2>
            <p class="text-2"><?= te('The score combines how much you save, how well you keep to budgets, how long your savings would last, and how much you owe. It updates every time you record something.') ?></p>
        </div>
    </div>
</section>

<div class="grid grid-2">
    <?php foreach ($h['parts'] as $p):
        $state = $p['pct'] >= 75 ? 'ok' : ($p['pct'] >= 40 ? 'warning' : 'over'); ?>
        <div class="card card__body stack">
            <div class="row">
                <span class="icon-tile icon-tile--md is-<?= $state === 'ok' ? 'income' : ($state === 'warning' ? 'warning' : 'expense') ?>"><?= icon($p['icon']) ?></span>
                <div class="grow">
                    <strong style="display:block"><?= e($p['label']) ?></strong>
                    <span class="text-sm text-2"><?= e($p['value']) ?></span>
                </div>
                <span class="fw-800 text-lg"><?= number_format($p['points'], 0) ?><span class="text-3 text-sm">/<?= $p['max'] ?></span></span>
            </div>
            <?= progress_bar($p['pct'], $state) ?>
            <p class="text-sm text-2"><?= icon('bulb') ?> <?= e($p['tip']) ?></p>
        </div>
    <?php endforeach; ?>
</div>

<div class="grid grid-main">
    <div class="card">
        <div class="card__head">
            <div>
                <h2 class="card__title"><?= icon('chart-arrows') ?> <?= te('The 50/30/20 check') ?></h2>
                <p class="card__sub"><?= te('Last 3 months · income {amount}', ['amount' => money($inc3)]) ?></p>
            </div>
        </div>
        <div class="card__body stack">
            <?php if (!$split): ?>
                <?= empty_state('coin', t('No income recorded yet'), t('Add your income to compare your spending with the 50/30/20 rule.')) ?>
            <?php endif; ?>
            <?php foreach ($split as [$label, $actual, $ideal, $color, $hint]):
                $ok = $label === 'Saved' ? $actual >= $ideal : $actual <= $ideal; ?>
                <div class="stack-sm c-<?= $color ?>">
                    <div class="row-between">
                        <span class="row-sm fw-700"><span class="dot"></span><?= te($label) ?></span>
                        <span class="text-sm"><strong><?= e(pct($actual)) ?></strong> <span class="text-3"><?= te($label === 'Saved' ? '· ideal at least {pct}%' : '· ideal at most {pct}%', ['pct' => $ideal]) ?></span> <?= $ok ? badge(t('OK'), 'income', 'check') : badge(t('Off'), 'warning') ?></span>
                    </div>
                    <div class="progress progress--lg progress--color" style="position:relative">
                        <div class="progress__bar" style="width:<?= number_format(min(100, $actual), 1, '.', '') ?>%"></div>
                    </div>
                    <span class="text-xs text-3"><?= te($hint) ?></span>
                </div>
            <?php endforeach; ?>
        </div>
    </div>

    <div class="card">
        <div class="card__head"><h2 class="card__title"><?= icon('shield-check') ?> <?= te('Emergency fund') ?></h2></div>
        <div class="card__body stack">
            <div>
                <span class="text-xs text-3 fw-600"><?= te('Recommended (6 months of spending)') ?></span>
                <div class="stat__value"><?= e(money($emergencyTarget)) ?></div>
            </div>
            <?= progress_bar($emergencyTarget > 0 ? $liquid / $emergencyTarget * 100 : 0, $liquid >= $emergencyTarget ? 'ok' : 'primary') ?>
            <div class="row-between text-sm"><span class="text-2"><?= te('You have {amount}', ['amount' => money($liquid)]) ?></span><span class="fw-700"><?= te('{n} months', ['n' => number_format($h['cushion_months'], 1, ',', '.')]) ?></span></div>
            <p class="text-sm text-2"><?= t('Average spending is about {expense} a month and income about {income}.', ['expense' => '<strong>' . e(money($avg['expense'])) . '</strong>', 'income' => '<strong>' . e(money($avg['income'])) . '</strong>']) ?></p>
        </div>
    </div>
</div>

<div class="card card--warm">
    <div class="card__head">
        <div>
            <h2 class="card__title"><?= icon('calculator') ?> <?= te('Savings simulator') ?></h2>
            <p class="card__sub"><?= te('See what a monthly habit grows into') ?></p>
        </div>
    </div>
    <div class="card__body">
        <div class="grid grid-4" data-sim>
            <div class="field"><label class="label" for="sim-start"><?= te('Starting amount') ?></label><?= money_input('sim_start', 0, 'id="sim-start"') ?></div>
            <div class="field"><label class="label" for="sim-monthly"><?= te('Each month') ?></label><?= money_input('sim_monthly', max(100000, round(max(0, $avg['income'] - $avg['expense']) / 2, -4)), 'id="sim-monthly"') ?></div>
            <div class="field"><label class="label" for="sim-years"><?= te('Years') ?></label><input class="input" type="number" id="sim-years" min="1" max="40" value="3"></div>
            <div class="field"><label class="label" for="sim-rate"><?= te('Return per year') ?> <small>(%)</small></label><input class="input" type="number" id="sim-rate" min="0" max="30" step="0.5" value="5"></div>
        </div>
        <div class="grid grid-3" style="margin-top:1.125rem">
            <div class="card stat"><span class="stat__label"><?= te('You put in') ?></span><span class="stat__value" data-sim-in>-</span></div>
            <div class="card stat"><span class="stat__label"><?= te('Growth') ?></span><span class="stat__value text-income" data-sim-growth>-</span></div>
            <div class="card stat card-hero"><span class="stat__label"><?= te('Total at the end') ?></span><span class="stat__value" data-sim-total>-</span></div>
        </div>
        <p class="hint" style="margin-top:.625rem"><?= te('Illustration only. Returns are compounded monthly and are not guaranteed (e.g. deposito about 3-5%, reksa dana pasar uang about 4-6% a year).') ?></p>
    </div>
</div>
<?php page_end(['inline' => <<<'JS'
(function () {
    const $ = (id) => document.getElementById(id);
    function run() {
        const start = Finote.parseRp($('sim-start').value), monthly = Finote.parseRp($('sim-monthly').value);
        const years = Math.max(1, Math.min(40, parseInt($('sim-years').value, 10) || 1));
        const r = Math.max(0, parseFloat($('sim-rate').value) || 0) / 100 / 12;
        let total = start;
        for (let i = 0; i < years * 12; i++) total = total * (1 + r) + monthly;
        const put = start + monthly * years * 12;
        document.querySelector('[data-sim-in]').textContent = Finote.rp(put);
        document.querySelector('[data-sim-growth]').textContent = '+' + Finote.rp(total - put);
        document.querySelector('[data-sim-total]').textContent = Finote.rp(total);
    }
    document.querySelector('[data-sim]').addEventListener('input', () => setTimeout(run, 0));
    run();
})();
JS]); ?>
