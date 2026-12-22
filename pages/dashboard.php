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
$flows = array_map(fn($c) => [dn($c['name']), $c['total'], palette_hex($c['color'])], array_slice($spentNow, 0, 5));
$flows[] = [t('Everything else'), array_sum(array_column(array_slice($spentNow, 5), 'total')), '#8A7F76'];
if ($month['net'] > 0) {
    $flows[] = [t('You keep'), $month['net'], '#1E7F5C'];
}
$flowSource = t($month['net'] >= 0 ? 'Income' : 'Spending');
$topAccounts = $accounts;
if ($hl = hyperliquid_balance($uid)) {   // the owner's only
    $topAccounts[] = ['id' => 0, 'name' => 'Hyperliquid', 'balance' => $hl['total'], 'currency' => 'USDC', 'balance_rp' => $hl['idr'], 'type_icon' => 'chart-candle'];
}
usort($topAccounts, fn($a, $b) => $b['balance_rp'] <=> $a['balance_rp']);
$topAccounts = array_reverse(array_slice($topAccounts, 0, 3));

page_start(t('Dashboard'), 'dashboard', ['subtitle' => t('{greeting}, {name}. Here is your money today.', ['greeting' => greeting(), 'name' => $firstName])]);
?>

<?php if (!$accounts): ?>
    <div class="card card--warm">
        <?= empty_state('wallet', t('Let\'s set up your first account'), t('Add the bank, e-wallet or cash you use with its current balance. Everything else builds on that.'),
            '<a class="btn btn-primary" href="' . url('pages/accounts.php') . '">' . icon('plus') . ' ' . te('Add account') . '</a>') ?>
    </div>
<?php endif; ?>

<section class="dash-top">
    <div class="card card-hero dash-hero">
        <div class="stack">
            <span class="text-2 fw-600"><?= te('Total balance') ?></span>
            <div class="dash-hero__balance"><?= e(money($nw['money'])) ?></div>
            <p class="text-2"><?= t('Net worth {amount}, with savings and debts', ['amount' => '<strong class="num">' . e(money($nw['net'])) . '</strong>']) ?></p>
            <div class="row wrap">
                <span class="hero-chip"><?= icon('arrow-down-left') ?> <?= te('{amount} in', ['amount' => money_short($month['income'])]) ?></span>
                <span class="hero-chip"><?= icon('arrow-up-right') ?> <?= te('{amount} out', ['amount' => money_short($month['expense'])]) ?></span>
            </div>
        </div>
        <?php if ($topAccounts): ?>
            <div class="dash-cards">
                <?php foreach ($topAccounts as $a): ?>
                    <a href="<?= $a['id'] ? url('pages/account-detail.php', ['id' => $a['id']]) : url('pages/accounts.php') . '#hyperliquid' ?>"><span class="truncate"><?= e(dn($a['name'])) ?></span><b><?= e(cur_money($a['balance'], $a['currency'])) ?><?php if ($a['currency'] !== 'IDR' && $a['balance_rp'] !== null): ?><small>≈ <?= e(money($a['balance_rp'])) ?></small><?php endif; ?></b><?= icon($a['type_icon']) ?></a>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
    <a class="card dash-health card--interactive" href="<?= url('pages/health.php') ?>">
        <?= gauge_html($health['score']) ?>
        <div>
            <h2 class="card__title" style="font-size:1.25rem"><?= te('Money health') ?> <?= badge($health['grade'], $health['tone']) ?></h2>
            <p class="text-2" style="margin-top:.375rem"><?= te('Saving, budgets, cushion and debts in one number. See what would raise it.') ?></p>
        </div>
    </a>
</section>

<div class="grid grid-3">
    <div class="card stat">
        <span class="stat__label"><span class="icon-tile icon-tile--sm is-income"><?= icon('arrow-down-left') ?></span><?= te('Income this month') ?></span>
        <span class="stat__value text-income"><?= e(money($month['income'])) ?></span>
        <span class="stat__meta"><?= e(tn($month['count'], '{n} transaction so far', '{n} transactions so far')) ?></span>
    </div>
    <div class="card stat">
        <span class="stat__label"><span class="icon-tile icon-tile--sm is-expense"><?= icon('arrow-up-right') ?></span><?= te('Spending this month') ?></span>
        <span class="stat__value text-expense"><?= e(money($month['expense'])) ?></span>
        <span class="stat__meta">
            <?php if ($spendChange !== null): ?>
                <span class="trend <?= $spendChange > 0 ? 'trend--bad' : 'trend--good' ?>"><?= icon($spendChange > 0 ? 'trending-up' : 'trending-down') ?><?= e(pct(abs($spendChange))) ?></span> <?= te('vs same day last month') ?>
            <?php else: ?><?= te('Nothing to compare yet') ?><?php endif; ?>
        </span>
    </div>
    <div class="card stat">
        <span class="stat__label"><span class="icon-tile icon-tile--sm is-warning"><?= icon('coin') ?></span><?= te('Safe to spend per day') ?></span>
        <span class="stat__value"><?= $safePerDay === null ? '-' : e(money($safePerDay)) ?></span>
        <span class="stat__meta"><?= $safePerDay === null ? t('{link} to see this', ['link' => '<a href="' . url('pages/budgets.php') . '">' . te('Set budgets') . '</a>']) : e(tn($daysLeft, 'from budgets · {n} day left', 'from budgets · {n} days left')) ?></span>
    </div>
</div>

<section class="card">
    <div class="card__head">
        <div>
            <h2 class="card__title"><?= te('Where your rupiah goes') ?></h2>
            <p class="card__sub"><?= $month['net'] < 0
                ? te('{month} so far, you spent {amount} more than you earned', ['month' => month_name($m) . ' ' . $y, 'amount' => money(-$month['net'])])
                : te('{month} so far', ['month' => month_name($m) . ' ' . $y]) ?></p>
        </div>
        <a class="btn btn-ghost btn-sm" href="<?= url('pages/reports.php') ?>"><?= te('Full report') ?> <?= icon('chevron-right') ?></a>
    </div>
    <div class="card__body">
        <?= flow_html($flows, $flowSource) ?: empty_state('chart-arcs', t('Nothing to show yet this month'), t('Record income or spending and watch it split into categories here.')) ?>
    </div>
</section>

<div class="grid grid-main">
    <div class="card">
        <div class="card__head">
            <div>
                <h2 class="card__title"><?= icon('chart-bar') ?> <?= te('Income vs spending') ?></h2>
                <p class="card__sub"><?= te('Last 6 months') ?></p>
            </div>
            <span class="legend"><span><i class="key key--income"></i><?= te('Income') ?></span><span><i class="key key--expense"></i><?= te('Spending') ?></span></span>
        </div>
        <div class="card__body"><div class="chart-box"><canvas id="chart-flow" aria-label="<?= te('Income and spending for the last six months') ?>" role="img"></canvas></div></div>
    </div>
    <div class="card">
        <div class="card__head">
            <h2 class="card__title"><?= icon('chart-donut') ?> <?= te('Budgets') ?></h2>
            <a class="btn btn-ghost btn-sm" href="<?= url('pages/budgets.php') ?>"><?= te('All') ?> <?= icon('chevron-right') ?></a>
        </div>
        <div class="card__body stack">
            <?php if (!$budgets): ?>
                <?= empty_state('chart-donut', t('No budgets this month'), t('Give your main categories a monthly limit.'), '<a class="btn btn-soft btn-sm" href="' . url('pages/budgets.php') . '">' . te('Set budgets') . '</a>') ?>
            <?php else: ?>
                <div>
                    <div class="row-between text-sm"><span class="fw-700"><?= te('{spent} of {total}', ['spent' => money($bt['spent']), 'total' => money($bt['amount'])]) ?></span><span class="text-3"><?= e(pct($bt['pct'])) ?></span></div>
                    <?= progress_bar($bt['pct'], $bt['pct'] > 100 ? 'over' : ($bt['pct'] >= 75 ? 'warning' : 'ok')) ?>
                </div>
                <?php usort($budgets, fn($a, $b) => $b['pct'] <=> $a['pct']);
                foreach (array_slice($budgets, 0, 4) as $b): ?>
                    <div class="row">
                        <?= icon_tile($b['icon'], $b['color'], 'sm') ?>
                        <div class="grow stack-sm" style="gap:.25rem">
                            <div class="row-between text-sm"><strong class="truncate"><?= e(dn($b['name'])) ?></strong><span class="text-xs fw-700 <?= $b['state'] === 'over' ? 'text-expense' : ($b['state'] === 'warning' ? 'text-warning' : 'text-3') ?>"><?= e(pct($b['pct'])) ?></span></div>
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
            <h2 class="card__title"><?= icon('bulb') ?> <?= te('Insights') ?></h2>
            <a class="btn btn-ghost btn-sm" href="<?= url('pages/reports.php') ?>"><?= te('Reports') ?> <?= icon('chevron-right') ?></a>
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
            <h2 class="card__title"><?= icon('calendar-event') ?> <?= te('Coming up') ?></h2>
            <span class="badge badge-neutral"><?= te('30 days') ?></span>
        </div>
        <div class="card__body--flush">
            <?php if (!$upcoming): ?>
                <?= empty_state('calendar-check', t('Nothing scheduled'), t('Future-dated transactions and debt due dates show up here.')) ?>
            <?php else: ?>
                <div class="list">
                    <?php foreach ($upcoming as $it):
                        $isDebt = str_contains($it['kind'], 'due');
                        $days = days_until($it['date']); ?>
                        <a class="list-row" href="<?= url($it['link']) ?>">
                            <span class="icon-tile icon-tile--sm <?= $isDebt ? ($days < 0 ? 'is-expense' : 'is-warning') : 'is-primary' ?>"><?= icon($isDebt ? 'calendar-due' : 'clock') ?></span>
                            <div class="list-row__main">
                                <span class="list-row__title"><?= e($it['kind'] === 'receivable_due' ? t('{name} owes you', ['name' => $it['title']]) : ($it['kind'] === 'debt_due' ? t('Pay {name}', ['name' => $it['title']]) : dn($it['title']))) ?></span>
                                <span class="list-row__meta"><?= $days < 0 ? '<span class="text-expense fw-700">' . e(tn(abs($days), '{n} day overdue', '{n} days overdue')) . '</span>' : ($days === 0 ? te('Today') : e(tn($days, 'In {n} day', 'In {n} days'))) ?><?= $days < 0 ? '' : '<span class="sep"></span>' . e(dn($it['meta'])) ?></span>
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
            <h2 class="card__title"><?= icon('pig-money') ?> <?= te('Savings goals') ?></h2>
            <a class="btn btn-ghost btn-sm" href="<?= url('pages/savings.php') ?>"><?= te('All') ?> <?= icon('chevron-right') ?></a>
        </div>
        <div class="card__body stack">
            <?php if (!$goals): ?>
                <?= empty_state('target', t('No goals yet'), t('A laptop, a trip, an emergency fund: give it a name and a target.'), '<a class="btn btn-soft btn-sm" href="' . url('pages/savings.php') . '">' . te('Create a goal') . '</a>') ?>
            <?php endif; ?>
            <?php foreach ($goals as $g): ?>
                <div class="stack-sm c-<?= e(palette_key($g['color'])) ?>">
                    <div class="row">
                        <?= icon_tile($g['icon'], $g['color'], 'sm') ?>
                        <div class="grow">
                            <strong class="truncate"><?= e($g['name']) ?></strong>
                            <div class="text-xs text-3 num"><?= $g['target'] ? te('{saved} of {target}', ['saved' => money($g['saved']), 'target' => money($g['target'])]) : e(money($g['saved'])) ?></div>
                        </div>
                        <?php if ($g['pct'] !== null): ?><span class="text-sm fw-800"><?= e(pct($g['pct'])) ?></span><?php endif; ?>
                    </div>
                    <?php if ($g['pct'] !== null): ?><?= progress_bar($g['pct'], 'color') ?><?php endif; ?>
                    <?php if ($g['monthly_needed']): ?><span class="text-xs text-2"><?= te('Put aside {amount} a month to reach it on time', ['amount' => money($g['monthly_needed'])]) ?></span><?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
</div>

    <div class="card">
        <div class="card__head">
            <h2 class="card__title"><?= icon('history') ?> <?= te('Recent activity') ?></h2>
            <a class="btn btn-ghost btn-sm" href="<?= url('pages/transactions.php') ?>"><?= te('All transactions') ?> <?= icon('chevron-right') ?></a>
        </div>
        <div class="card__body--flush">
            <?php if (!$recent): ?>
                <?= empty_state('receipt', t('No activity yet'), t('Press the Add button to record your first transaction.')) ?>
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
                                <span class="list-row__title"><?= e(dn($r['title'])) ?></span>
                                <span class="list-row__meta"><?= e($isTransfer ? dn($r['account_name']) . ' → ' . dn($r['other_account_name']) : dn($r['category'] ?? $r['kind_label'])) ?><?php if (!$isTransfer): ?><span class="sep"></span><?= e(dn($r['account_name'])) ?><?php endif; ?></span>
                            </div>
                            <div class="list-row__end">
                                <?= $isTransfer ? amount_html(-$r['delta'], 'transfer', false, $r['currency']) : amount_html($r['delta'], in_array($r['kind'], ['income', 'expense'], true) ? $r['kind'] : 'neutral', true, $r['currency']) ?>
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
Finote.charts.bar("chart-flow", { labels: ' . js_json(array_column($series, 'label')) . ', datasets: [
    { label: ' . js_json(t('Income')) . ', data: ' . js_json(array_column($series, 'income')) . ', color: "income" },
    { label: ' . js_json(t('Spending')) . ', data: ' . js_json(array_column($series, 'expense')) . ', color: "expense" } ] });']);
