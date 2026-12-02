<?php
require __DIR__ . '/../app/bootstrap.php';
$user = require_login();
$uid = (int) $user['id'];

$y = (int) date('Y');
$m = (int) date('n');
[$from, $to] = month_bounds($y, $m);
$today = today();

$accounts = accounts_with_balance($uid);
$nw = net_worth($uid);
$month = period_totals($uid, $from, $today);
[$py, $pm] = shift_month($y, $m, -1);
[$pFrom] = month_bounds($py, $pm);
$prevSameDay = sprintf('%04d-%02d-%02d', $py, $pm, min((int) date('j'), (int) date('t', strtotime($pFrom))));
$prev = period_totals($uid, $pFrom, $prevSameDay);
$series = monthly_series($uid, 6, $y, $m);
$budgets = budget_status($uid, $y, $m);
$bt = budget_totals($budgets);
$daysLeft = budget_days_left($y, $m);
$goals = array_slice(goals_with_progress($uid, 'active'), 0, 3);
$upcoming = array_slice(upcoming_items($uid, 30), 0, 5);
$recent = recent_activity($uid, 7);
$health = financial_health($uid);
$insights = array_slice(spending_insights($uid), 0, 4);

$firstName = explode(' ', trim($user['fullname']))[0];
$spendChange = $prev['expense'] > 0 ? ($month['expense'] - $prev['expense']) / $prev['expense'] * 100 : null;
$safePerDay = $budgets && $daysLeft > 0 ? max(0, $bt['remaining']) / $daysLeft : null;

// Money flow: biggest categories of the month so far, the rest, and what is kept.
$spentNow = category_breakdown($uid, 'expense', $from, $today);
$flows = array_map(fn($c) => [$c['name'], $c['total'], palette_hex($c['color'])], array_slice($spentNow, 0, 5));
$flows[] = ['Everything else', array_sum(array_column(array_slice($spentNow, 5), 'total')), '#8A7F76'];
if ($month['net'] > 0) {
    $flows[] = ['You keep', $month['net'], '#1E7F5C'];
}
$flowSource = $month['net'] >= 0 ? 'Income' : 'Spending';
$topAccounts = $accounts;
usort($topAccounts, fn($a, $b) => $b['balance'] <=> $a['balance']);
$topAccounts = array_reverse(array_slice($topAccounts, 0, 3));

page_start('Dashboard', 'dashboard', ['subtitle' => greeting() . ', ' . $firstName . '. Here is your money today.']);
?>

<?php if (!$accounts): ?>
    <div class="card card--warm">
        <?= empty_state('wallet', 'Let\'s set up your first account', 'Add the bank, e-wallet or cash you use with its current balance. Everything else builds on that.',
            '<a class="btn btn-primary" href="' . url('pages/accounts.php') . '">' . icon('plus') . ' Add account</a>') ?>
    </div>
<?php endif; ?>

<section class="dash-top">
    <div class="card card-hero dash-hero">
        <div class="stack">
            <span class="text-2 fw-600">Total balance</span>
            <div class="dash-hero__balance"><?= e(money($nw['accounts'])) ?></div>
            <p class="text-2">Net worth <strong class="num"><?= e(money($nw['net'])) ?></strong>, with savings and debts</p>
            <div class="row wrap">
                <span class="hero-chip"><?= icon('arrow-down-left') ?> <?= e(money_short($month['income'])) ?> in</span>
                <span class="hero-chip"><?= icon('arrow-up-right') ?> <?= e(money_short($month['expense'])) ?> out</span>
            </div>
        </div>
        <?php if ($topAccounts): ?>
            <div class="dash-cards">
                <?php foreach ($topAccounts as $a): ?>
                    <a href="<?= url('pages/account-detail.php', ['id' => $a['id']]) ?>"><span class="truncate"><?= e($a['name']) ?></span><b><?= e(money($a['balance'])) ?></b><?= icon($a['type_icon']) ?></a>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
    <a class="card dash-health card--interactive" href="<?= url('pages/health.php') ?>">
        <?= gauge_html($health['score']) ?>
        <div>
            <h2 class="card__title" style="font-size:20px">Money health <?= badge($health['grade'], $health['tone']) ?></h2>
            <p class="text-2" style="margin-top:6px">Saving, budgets, cushion and debts in one number. See what would raise it.</p>
        </div>
    </a>
</section>

<div class="grid grid-3">
    <div class="card stat">
        <span class="stat__label"><span class="icon-tile icon-tile--sm is-income"><?= icon('arrow-down-left') ?></span>Income this month</span>
        <span class="stat__value text-income"><?= e(money($month['income'])) ?></span>
        <span class="stat__meta"><?= $month['count'] ?> transactions so far</span>
    </div>
    <div class="card stat">
        <span class="stat__label"><span class="icon-tile icon-tile--sm is-expense"><?= icon('arrow-up-right') ?></span>Spending this month</span>
        <span class="stat__value text-expense"><?= e(money($month['expense'])) ?></span>
        <span class="stat__meta">
            <?php if ($spendChange !== null): ?>
                <span class="trend <?= $spendChange > 0 ? 'trend--bad' : 'trend--good' ?>"><?= icon($spendChange > 0 ? 'trending-up' : 'trending-down') ?><?= e(pct(abs($spendChange))) ?></span> vs same day last month
            <?php else: ?>Nothing to compare yet<?php endif; ?>
        </span>
    </div>
    <div class="card stat">
        <span class="stat__label"><span class="icon-tile icon-tile--sm is-warning"><?= icon('coin') ?></span>Safe to spend per day</span>
        <span class="stat__value"><?= $safePerDay === null ? '-' : e(money($safePerDay)) ?></span>
        <span class="stat__meta"><?= $safePerDay === null ? '<a href="' . url('pages/budgets.php') . '">Set budgets</a> to see this' : 'from budgets · ' . $daysLeft . ' day' . ($daysLeft === 1 ? '' : 's') . ' left' ?></span>
    </div>
</div>

<section class="card">
    <div class="card__head">
        <div>
            <h2 class="card__title">Where your rupiah goes</h2>
            <p class="card__sub"><?= e(month_name($m) . ' ' . $y) ?> so far<?= $month['net'] < 0 ? ', you spent ' . e(money(-$month['net'])) . ' more than you earned' : '' ?></p>
        </div>
        <a class="btn btn-ghost btn-sm" href="<?= url('pages/reports.php') ?>">Full report <?= icon('chevron-right') ?></a>
    </div>
    <div class="card__body">
        <?= flow_html($flows, $flowSource) ?: empty_state('chart-arcs', 'Nothing to show yet this month', 'Record income or spending and watch it split into categories here.') ?>
    </div>
</section>

<div class="grid grid-main">
    <div class="card">
        <div class="card__head">
            <div>
                <h2 class="card__title"><?= icon('chart-bar') ?> Income vs spending</h2>
                <p class="card__sub">Last 6 months</p>
            </div>
            <span class="legend"><span><i class="key key--income"></i>Income</span><span><i class="key key--expense"></i>Spending</span></span>
        </div>
        <div class="card__body"><div class="chart-box"><canvas id="chart-flow" aria-label="Income and spending for the last six months" role="img"></canvas></div></div>
    </div>
    <div class="card">
        <div class="card__head">
            <h2 class="card__title"><?= icon('chart-donut') ?> Budgets</h2>
            <a class="btn btn-ghost btn-sm" href="<?= url('pages/budgets.php') ?>">All <?= icon('chevron-right') ?></a>
        </div>
        <div class="card__body stack">
            <?php if (!$budgets): ?>
                <?= empty_state('chart-donut', 'No budgets this month', 'Give your main categories a monthly limit.', '<a class="btn btn-soft btn-sm" href="' . url('pages/budgets.php') . '">Set budgets</a>') ?>
            <?php else: ?>
                <div>
                    <div class="row-between text-sm"><span class="fw-700"><?= e(money($bt['spent'])) ?> of <?= e(money($bt['amount'])) ?></span><span class="text-3"><?= e(pct($bt['pct'])) ?></span></div>
                    <?= progress_bar($bt['pct'], $bt['pct'] > 100 ? 'over' : ($bt['pct'] >= 75 ? 'warning' : 'ok')) ?>
                </div>
                <?php usort($budgets, fn($a, $b) => $b['pct'] <=> $a['pct']);
                foreach (array_slice($budgets, 0, 4) as $b): ?>
                    <div class="row">
                        <?= icon_tile($b['icon'], $b['color'], 'sm') ?>
                        <div class="grow stack-sm" style="gap:4px">
                            <div class="row-between text-sm"><strong class="truncate"><?= e($b['name']) ?></strong><span class="text-xs fw-700 <?= $b['state'] === 'over' ? 'text-expense' : ($b['state'] === 'warning' ? 'text-warning' : 'text-3') ?>"><?= e(pct($b['pct'])) ?></span></div>
                            <?= progress_bar($b['pct'], $b['state']) ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>
</div>

<div class="grid grid-3">
    <div class="card">
        <div class="card__head">
            <h2 class="card__title"><?= icon('bulb') ?> Insights</h2>
            <a class="btn btn-ghost btn-sm" href="<?= url('pages/reports.php') ?>">Reports <?= icon('chevron-right') ?></a>
        </div>
        <div class="card__body--flush">
            <?php foreach ($insights as [$ico, $tone, $html]): ?>
                <div class="insight">
                    <span class="icon-tile icon-tile--sm is-<?= e($tone) ?>"><?= icon($ico) ?></span>
                    <p><?= $html ?></p>
                </div>
            <?php endforeach; ?>
        </div>
    </div>

    <div class="card">
        <div class="card__head">
            <h2 class="card__title"><?= icon('calendar-event') ?> Coming up</h2>
            <span class="badge badge-neutral">30 days</span>
        </div>
        <div class="card__body--flush">
            <?php if (!$upcoming): ?>
                <?= empty_state('calendar-check', 'Nothing scheduled', 'Future-dated transactions and debt due dates show up here.') ?>
            <?php else: ?>
                <div class="list">
                    <?php foreach ($upcoming as $it):
                        $isDebt = str_contains($it['kind'], 'due');
                        $days = days_until($it['date']); ?>
                        <a class="list-row" href="<?= url($it['link']) ?>">
                            <span class="icon-tile icon-tile--sm <?= $isDebt ? ($days < 0 ? 'is-expense' : 'is-warning') : 'is-primary' ?>"><?= icon($isDebt ? 'calendar-due' : 'clock') ?></span>
                            <div class="list-row__main">
                                <span class="list-row__title"><?= e($it['kind'] === 'receivable_due' ? $it['title'] . ' owes you' : ($it['kind'] === 'debt_due' ? 'Pay ' . $it['title'] : $it['title'])) ?></span>
                                <span class="list-row__meta"><?= $days < 0 ? '<span class="text-expense fw-700">' . abs($days) . ' days overdue</span>' : ($days === 0 ? 'Today' : 'In ' . $days . ' day' . ($days === 1 ? '' : 's')) ?><?= $days < 0 ? '' : '<span class="sep"></span>' . e($it['meta']) ?></span>
                            </div>
                            <?= amount_html($it['amount'], $it['kind'] === 'scheduled_income' || $it['kind'] === 'receivable_due' ? 'income' : 'expense') ?>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <div class="card">
        <div class="card__head">
            <h2 class="card__title"><?= icon('pig-money') ?> Savings goals</h2>
            <a class="btn btn-ghost btn-sm" href="<?= url('pages/savings.php') ?>">All <?= icon('chevron-right') ?></a>
        </div>
        <div class="card__body stack">
            <?php if (!$goals): ?>
                <?= empty_state('target', 'No goals yet', 'A laptop, a trip, an emergency fund: give it a name and a target.', '<a class="btn btn-soft btn-sm" href="' . url('pages/savings.php') . '">Create a goal</a>') ?>
            <?php endif; ?>
            <?php foreach ($goals as $g): ?>
                <div class="stack-sm c-<?= e(palette_key($g['color'])) ?>">
                    <div class="row">
                        <?= icon_tile($g['icon'], $g['color'], 'sm') ?>
                        <div class="grow">
                            <strong class="truncate"><?= e($g['name']) ?></strong>
                            <div class="text-xs text-3 num"><?= e(money($g['saved'])) ?><?= $g['target'] ? ' of ' . e(money($g['target'])) : '' ?></div>
                        </div>
                        <?php if ($g['pct'] !== null): ?><span class="text-sm fw-800"><?= e(pct($g['pct'])) ?></span><?php endif; ?>
                    </div>
                    <?php if ($g['pct'] !== null): ?><?= progress_bar($g['pct'], 'color') ?><?php endif; ?>
                    <?php if ($g['monthly_needed']): ?><span class="text-xs text-2">Put aside <?= e(money($g['monthly_needed'])) ?> a month to reach it on time</span><?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
</div>

    <div class="card">
        <div class="card__head">
            <h2 class="card__title"><?= icon('history') ?> Recent activity</h2>
            <a class="btn btn-ghost btn-sm" href="<?= url('pages/transactions.php') ?>">All transactions <?= icon('chevron-right') ?></a>
        </div>
        <div class="card__body--flush">
            <?php if (!$recent): ?>
                <?= empty_state('receipt', 'No activity yet', 'Press the Add button to record your first transaction.') ?>
            <?php else: ?>
                <div class="list">
                    <?php foreach ($recent as $r):
                        $isTransfer = $r['kind'] === 'transfer_out'; ?>
                        <div class="list-row">
                            <?php if ($isTransfer): ?>
                                <span class="icon-tile icon-tile--md is-primary"><?= icon('arrows-exchange') ?></span>
                            <?php else: ?>
                                <?= icon_tile($r['icon'] ?: ($r['src'] === 'debt' ? 'file-invoice' : 'tag'), $r['color'] ?: 'slate') ?>
                            <?php endif; ?>
                            <div class="list-row__main">
                                <span class="list-row__title"><?= e($r['title']) ?></span>
                                <span class="list-row__meta"><?= e($isTransfer ? $r['account_name'] . ' → ' . $r['other_account_name'] : ($r['category'] ?? $r['kind_label'])) ?><?php if (!$isTransfer): ?><span class="sep"></span><?= e($r['account_name']) ?><?php endif; ?></span>
                            </div>
                            <div class="list-row__end">
                                <?= $isTransfer ? amount_html(-$r['delta'], 'transfer', false) : amount_html($r['delta'], in_array($r['kind'], ['income', 'expense'], true) ? $r['kind'] : 'neutral') ?>
                                <span class="text-xs text-3"><?= e(fmt_day($r['date'])) ?></span>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>

<?php
page_end(['charts' => true, 'inline' => '
Finote.charts.bar("chart-flow", { labels: ' . json_encode(array_column($series, 'label')) . ', datasets: [
    { label: "Income", data: ' . json_encode(array_column($series, 'income')) . ', color: "income" },
    { label: "Spending", data: ' . json_encode(array_column($series, 'expense')) . ', color: "expense" } ] });']);
