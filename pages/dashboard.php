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
$goals = array_slice(goals_with_progress($uid, 'active'), 0, 4);         // the 4th, the 6th coming up and insights 5-6 only show on wide
$planned = upcoming_items($uid, 30);
$upcoming = array_slice($planned, 0, 6);                                 // screens (.only-wide), where four lists stand side by side
$recent = recent_activity($uid, 7);
$health = financial_health($uid);
$insights = array_slice(spending_insights($uid), 0, 6);

// All the money: net worth month by month, what it consists of, and how the month will probably end.
$worth = net_worth_series($uid);
$places = array_filter(money_by_type($uid), static fn (array $p): bool => abs($p['total']) >= 1);
uasort($places, static fn (array $a, array $b): int => $b['total'] <=> $a['total']);
$whole = array_sum(array_map(static fn (array $p): float => max(0, $p['total']), $places));
$end = month_outlook($uid);
$lastMonth = month_totals($uid, $py, $pm)['expense'];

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
$front = end($topAccounts) ?: null;   // the card on top of the others also shows its last 30 days
$frontDays = $front && $front['id'] ? spark_line(account_days($uid, (int) $front['id'], (float) $front['balance'], 30)) : '';

// The balance rolls on from what it was when this page last showed it (app.js).
$rollFrom = (float) ($_SESSION['shown_balance'][$uid] ?? 0);
$_SESSION['shown_balance'] = [$uid => round($nw['money'])];

page_start(t('Dashboard'), 'dashboard', ['subtitle' => t('{greeting}, {name}. Here is your money today.', ['greeting' => greeting(), 'name' => $firstName])]);
?>

<?php if (!$accounts): ?>
    <div class="card card--warm">
        <?= empty_state('wallet', t('Let\'s set up your first account'), t('Add the bank, e-wallet or cash you use with its current balance. Everything else builds on that.'),
            '<a class="btn btn-primary" href="' . url('pages/accounts.php') . '">' . icon('plus') . ' ' . te('Add account') . '</a>') ?>
    </div>
<?php endif; ?>

<?php if ($accounts && !$recent && !array_filter(array_column($accounts, 'balance'))): /* just signed up; spending needs money in the account */
    $firstOne = dn($accounts[0]['name']); ?>
    <div class="card card--warm first-step">
        <span class="icon-tile icon-tile--lg is-primary"><?= icon('wallet') ?></span>
        <div><strong><?= te('Start with the money you have') ?></strong><span><?= te('Fill in how much is in {account} now, and add your bank or e-wallet. Then you can write down what you spend.', ['account' => $firstOne]) ?></span></div>
        <a class="btn btn-primary" href="<?= url('pages/accounts.php') ?>#adjust-<?= (int) $accounts[0]['id'] ?>"><?= te('Set the balance of {account}', ['account' => $firstOne]) ?></a>
    </div>
<?php endif; ?>

<?php if (on_phone()): /* app.js shows it until it is closed; never in the app itself */ ?>
    <div class="card card--warm install-hint only-browser" id="install-hint" hidden>
        <img src="<?= asset('images/app/icon-192.png') ?>" width="44" height="44" alt="">
        <div><strong><?= te('Finote as an app') ?></strong><span><?= te('Its own icon, full screen.') ?></span></div>
        <a class="btn btn-primary btn-sm" href="<?= url('pages/profile.php', ['tab' => 'app']) ?>" data-install-link><?= te('Install') ?></a>
        <button type="button" class="btn btn-ghost btn-icon btn-sm" data-hint-close aria-label="<?= te('Close') ?>"><?= icon('x') ?></button>
    </div>
<?php endif; ?>

<section class="dash-top">
    <div class="card card-hero dash-hero">
        <?= spark_line(array_column($worth, 'net'), 'hero-line') ?>
        <div class="stack">
            <span class="text-2 fw-600"><?= te('Total balance') ?></span>
            <div class="dash-hero__balance" data-roll="<?= (int) $rollFrom ?>"<?= figure_ems(money($nw['money'])) ?>><?= small_rp(e(money($nw['money']))) ?></div>
            <p class="text-2"><?= t('Net worth {amount}, with savings and debts', ['amount' => '<strong class="num">' . e(money($nw['net'])) . '</strong>']) ?></p>
            <div class="row wrap">
                <span class="hero-chip"><?= icon('arrow-down-left') ?> <?= te('{amount} in', ['amount' => money_short($month['income'])]) ?></span>
                <span class="hero-chip"><?= icon('arrow-up-right') ?> <?= te('{amount} out', ['amount' => money_short($month['expense'])]) ?></span>
            </div>
        </div>
        <?php if ($topAccounts): ?>
            <div class="dash-cards">
                <?php foreach ($topAccounts as $a): ?>
                    <a href="<?= $a['id'] ? url('pages/account-detail.php', ['id' => $a['id']]) : url('pages/accounts.php') . '#hyperliquid' ?>">
                        <span class="dash-cards__icon"><?= icon($a['type_icon']) ?></span>
                        <span class="truncate"><?= e(dn($a['name'])) ?></span>
                        <b><?= e($a['currency'] === 'IDR' && abs($a['balance']) >= 1e9 ? money_short($a['balance']) : cur_money($a['balance'], $a['currency'])) ?><?php if ($a['currency'] !== 'IDR' && $a['balance_rp'] !== null): ?><small>≈ <?= e(money($a['balance_rp'])) ?></small><?php endif; ?></b>
                        <?php if ($a === $front): ?>
                            <?php if ($whole > 0): ?><small class="dash-cards__share"><?= te('{pct} of your money', ['pct' => pct(max(0, $a['balance_rp'] ?? 0) / $whole * 100)]) ?></small><?php endif; ?>
                            <?= $frontDays ?>
                        <?php endif; ?>
                    </a>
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
        <?= spark_bars(array_column($series, 'income'), array_map(fn($s) => month_name($s['month'], true), $series), 'income') ?>
        <?= figure(e(money($month['income'])), 'text-income') ?>
        <span class="stat__meta"><?= e(tn($month['count'], '{n} transaction so far', '{n} transactions so far')) ?></span>
    </div>
    <div class="card stat">
        <span class="stat__label"><span class="icon-tile icon-tile--sm is-expense"><?= icon('arrow-up-right') ?></span><?= te('Spending this month') ?></span>
        <?= spark_bars(array_column($series, 'expense'), array_map(fn($s) => month_name($s['month'], true), $series), 'expense') ?>
        <?= figure(e(money($month['expense'])), 'text-expense') ?>
        <span class="stat__meta">
            <?php if ($spendChange !== null): ?>
                <span class="trend <?= $spendChange > 0 ? 'trend--bad' : 'trend--good' ?>"><?= icon($spendChange > 0 ? 'trending-up' : 'trending-down') ?><?= e(pct(abs($spendChange))) ?></span> <?= te('vs same day last month') ?>
            <?php else: ?><?= te('Nothing to compare yet') ?><?php endif; ?>
        </span>
    </div>
    <div class="card stat">
        <span class="stat__label"><span class="icon-tile icon-tile--sm is-warning"><?= icon('coin') ?></span><?= te('Safe to spend per day') ?></span>
        <?= spark_days((int) date('j'), (int) date('t')) ?>
        <?= figure($safePerDay === null ? '-' : e(money($safePerDay))) ?>
        <span class="stat__meta"><?= $safePerDay === null ? t('{link} to see this', ['link' => '<a href="' . url('pages/budgets.php') . '">' . te('Set budgets') . '</a>']) : e(tn($daysLeft, 'from budgets · {n} day left', 'from budgets · {n} days left')) ?></span>
    </div>
</div>

<div class="grid grid-3">
    <div class="card card--chart dash-worth">
        <div class="card__head">
            <div>
                <h2 class="card__title"><?= icon('chart-line') ?> <?= te('Net worth by month') ?></h2>
                <?php if (count($worth) > 1):
                    $since = $worth[count($worth) - 1]['net'] - $worth[count($worth) - 2]['net']; ?>
                    <p class="card__sub"><?= te(abs($since) < 1000 ? 'About the same as at the end of {month}' : ($since > 0 ? '{amount} more than at the end of {month}' : '{amount} less than at the end of {month}'),
                        ['amount' => money_short(abs($since)), 'month' => month_name($pm)]) ?></p>
                <?php endif; ?>
            </div>
        </div>
        <div class="card__body">
            <?php if (count($worth) > 1): ?>
                <div class="chart-box"><canvas id="chart-worth" role="img" aria-label="<?= te('Net worth by month') ?>"></canvas></div>
                <table class="sr-only"><tbody><?php foreach ($worth as $p): ?><tr><th scope="row"><?= e(fmt_date($p['date'])) ?></th><td><?= e(money($p['net'])) ?></td></tr><?php endforeach; ?></tbody></table>
            <?php else: ?>
                <?= empty_state('chart-line', t('Your line starts this month'), t('Every month adds a point: what you have, minus what you owe.')) ?>
            <?php endif; ?>
        </div>
    </div>

    <div class="card dash-places">
        <div class="card__head">
            <h2 class="card__title"><?= icon('wallet') ?> <?= te('Where your money is') ?></h2>
            <a class="btn btn-ghost btn-sm" href="<?= url('pages/accounts.php') ?>"><?= te('All') ?> <?= icon('chevron-right') ?></a>
        </div>
        <div class="card__body">
            <?php if (!$places): ?>
                <?= empty_state('wallet', t('No money recorded yet'), t('Give your accounts a balance and see here how it is spread.')) ?>
            <?php endif; ?>
            <?= split_bar(array_map(fn($p) => [$p['color'], $p['total']], array_values($places))) ?>
            <?php foreach ($places as $p):
                $share = $whole > 0 ? $p['total'] / $whole * 100 : 0; ?>
                <a class="row dash-places__row" href="<?= url('pages/accounts.php') ?>">
                    <?= icon_tile($p['icon'], $p['color'], 'sm') ?>
                    <div class="grow row-between wrap" style="row-gap:0">
                        <span class="truncate"><strong><?= e($p['label']) ?></strong><?php if ($share > 0): ?> <span class="text-xs text-3"><?= $share < 1 ? '&lt;1%' : e(pct($share)) ?></span><?php endif; ?></span>
                        <strong class="num <?= $p['total'] < 0 ? 'text-expense' : '' ?>" style="margin-left:auto"><?= e(money($p['total'])) ?></strong>
                    </div>
                </a>
            <?php endforeach; ?>
        </div>
    </div>

    <div class="card dash-end">
        <div class="card__head">
            <div>
                <h2 class="card__title"><?= icon('calendar-stats') ?> <?= te('End of the month') ?></h2>
                <p class="card__sub"><?= te('Estimate for {date}', ['date' => fmt_day_month($end['to'])]) ?> · <span class="nowrap"><?= $end['days'] ? e(tn($end['days'], '{n} day left', '{n} days left')) : te('Last day') ?></span></p>
            </div>
        </div>
        <?php
        $diff = $end['end'] - $end['now'];
        $usual = $end['income']['usual'] + $end['spending']['usual'];
        $lines = array_filter([
            [t('Scheduled income'), $end['income']['planned']],
            [t($end['income']['planned'] > 0 ? 'Other usual income' : 'Usual income'), $end['income']['usual']],
            [t('Scheduled spending'), -$end['spending']['planned']],
            [$end['spending']['planned'] > 0 ? tn($end['days'], 'Other usual spending, {n} day', 'Other usual spending, {n} days')
                                             : tn($end['days'], 'Usual spending, {n} day', 'Usual spending, {n} days'), -$end['spending']['usual']],
            [t('Debts due'), -$end['debts']],
            [t($end['savings'] >= 0 ? 'Into savings' : 'Out of savings'), -$end['savings']],
            [t('Other scheduled changes'), $end['other']],
        ], static fn (array $l): bool => abs($l[1]) >= 1);
        $notes = array_filter([
            $end['end'] < 0 ? t('That is below zero: spend less, or move a payment to next month.') : '',
            $usual > 0 ? ($end['basis'] === 'months' ? tn($end['months'], '"Usual" is what happened on the same days last month.', '"Usual" is the average of the same days in the last {n} months.')
                                                     : t('"Usual" is your daily average this month, without your largest expense.')) : '',
            $end['days'] && !$end['basis'] ? t('Finote knows your usual spending after a week of notes. Until then it isn\'t counted.') : '',
            $end['owed'] >= 1 ? t('Not counted: {amount} others still owe you.', ['amount' => money($end['owed'])]) : '',
            account_currencies($uid) || $hl ? t('Money in other currencies keeps today\'s value.') : '',
        ]);
        ?>
        <div class="card__body dash-end__body">
            <?= month_line(array_map(fn($it) => [$it['date'], in_array($it['kind'], ['scheduled_income', 'receivable_due'], true)],
                array_filter($planned, fn($it) => $it['date'] > $today && $it['date'] <= $end['to']))) ?>
            <div class="stack-sm">
                <span class="stat__value <?= $end['end'] < 0 ? 'text-expense' : '' ?>">≈ <?= small_rp(e(money_short($end['end']))) ?></span>
                <span class="text-sm text-2"><?php if (abs($diff) >= 1000): ?><span class="trend <?= $diff > 0 ? 'trend--good' : 'trend--bad' ?>"><?= icon($diff > 0 ? 'trending-up' : 'trending-down') ?></span> <?= te($diff > 0 ? '{amount} more than now' : '{amount} less than now', ['amount' => money_short(abs($diff))]) ?><?php else: ?><?= te('About the same as now') ?><?php endif; ?></span>
                <?php if ($end['spent'] > 0): ?>
                    <p class="text-sm text-2"><?= t($lastMonth > 0 ? 'Spending this month: about {amount} (last month {last}).' : 'Spending this month: about {amount}.', ['amount' => '<strong class="nowrap">' . e(money_short($end['spent'])) . '</strong>', 'last' => '<span class="nowrap">' . e(money_short($lastMonth)) . '</span>']) ?></p>
                <?php endif; ?>
            </div>
            <dl class="figures num">
                <div><dt><?= te('Balance now') ?></dt><dd><?= e(money($end['now'])) ?></dd></div>
                <?php foreach ($lines as [$label, $amount]): ?>
                    <div><dt><?= e($label) ?></dt><dd><?= e(money($amount, true)) ?></dd></div>
                <?php endforeach; ?>
            </dl>
            <?php if ($notes): ?>
                <details class="fold dash-end__notes">
                    <summary><?= icon('info-circle') ?> <?= te('How this is worked out') ?><?= icon('chevron-down') ?></summary>
                    <p class="text-xs text-2"><?= e(implode(' ', $notes)) ?></p>
                </details>
            <?php endif; ?>
        </div>
    </div>
</div>

<div class="wide-split">
<section class="card dash-flow">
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
    <div class="card dash-months">
        <div class="card__head">
            <div>
                <h2 class="card__title"><?= icon('chart-bar') ?> <?= te('Income vs spending') ?></h2>
                <p class="card__sub"><?= te('Last 6 months') ?></p>
            </div>
            <span class="legend"><span><i class="key key--income"></i><?= te('Income') ?></span><span><i class="key key--expense"></i><?= te('Spending') ?></span></span>
        </div>
        <div class="card__body"><div class="chart-box"><canvas id="chart-flow" aria-label="<?= te('Income and spending for the last six months') ?>" role="img"></canvas></div></div>
    </div>
    <div class="card dash-budgets">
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
                    <a class="row row-link" href="<?= url('pages/budgets.php') ?>">
                        <?= icon_tile($b['icon'], $b['color'], 'sm') ?>
                        <div class="grow stack-sm" style="gap:.25rem">
                            <div class="row-between text-sm"><strong class="truncate"><?= e(dn($b['name'])) ?></strong><span class="text-xs fw-700 <?= $b['state'] === 'over' ? 'text-expense' : ($b['state'] === 'warning' ? 'text-warning' : 'text-3') ?>"><?= e(pct($b['pct'])) ?></span></div>
                            <?= progress_bar($b['pct'], $b['state']) ?>
                        </div>
                    </a>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>
</div>
</div>

<div class="wide-4">
<div class="grid grid-3">
    <div class="card dash-insights">
        <div class="card__head">
            <h2 class="card__title"><?= icon('bulb') ?> <?= te('Insights') ?></h2>
            <a class="btn btn-ghost btn-sm" href="<?= url('pages/reports.php') ?>"><?= te('Reports') ?> <?= icon('chevron-right') ?></a>
        </div>
        <div class="card__body--flush">
            <?php foreach ($insights as $i => [$ico, $tone, $html]): ?>
                <div class="insight<?= $i > 3 ? ' only-wide' : ($i > 2 ? ' hide-sm' : '') ?>">
                    <span class="icon-tile icon-tile--sm is-<?= e($tone) ?>"><?= icon($ico) ?></span>
                    <p><?= $html ?></p>
                </div>
            <?php endforeach; ?>
        </div>
    </div>

    <div class="card dash-coming">
        <div class="card__head">
            <h2 class="card__title"><?= icon('calendar-event') ?> <?= te('Coming up') ?></h2>
            <span class="badge badge-neutral"><?= te('30 days') ?></span>
        </div>
        <div class="card__body--flush">
            <?php if (!$upcoming): ?>
                <?= empty_state('calendar-check', t('Nothing scheduled'), t('Future-dated transactions and debt due dates show up here.')) ?>
            <?php else: ?>
                <div class="list">
                    <?php foreach ($upcoming as $i => $it):
                        $isDebt = str_contains($it['kind'], 'due');
                        $days = days_until($it['date']); ?>
                        <a class="list-row<?= $i > 4 ? ' only-wide' : ($i > 3 ? ' hide-sm' : '') ?>" href="<?= e($it['link']) ?>">
                            <?= date_tile($it['date'], $isDebt ? ($days < 0 ? 'expense' : 'warning') : 'primary') ?>
                            <div class="list-row__main">
                                <span class="list-row__title"><?= e($it['kind'] === 'receivable_due' ? t('{name} owes you', ['name' => $it['title']]) : ($it['kind'] === 'debt_due' ? t('Pay {name}', ['name' => $it['title']]) : dn($it['title']))) ?></span>
                                <span class="list-row__meta"><?= $days < 0 ? '<span class="text-expense fw-700">' . e(tn(abs($days), '{n} day overdue', '{n} days overdue')) . '</span>' : ($days === 0 ? te('Today') : e(tn($days, 'In {n} day', 'In {n} days'))) ?><?= $isDebt ? '' : '<span class="sep"></span>' . e(dn($it['meta'])) ?></span>
                            </div>
                            <?= amount_html($it['amount'], $it['kind'] === 'scheduled_income' || $it['kind'] === 'receivable_due' ? 'income' : 'expense') ?>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <div class="card dash-goals">
        <div class="card__head">
            <h2 class="card__title"><?= icon('pig-money') ?> <?= te('Savings goals') ?></h2>
            <a class="btn btn-ghost btn-sm" href="<?= url('pages/savings.php') ?>"><?= te('All') ?> <?= icon('chevron-right') ?></a>
        </div>
        <div class="card__body stack">
            <?php if (!$goals): ?>
                <?= empty_state('target', t('No goals yet'), t('A laptop, a trip, an emergency fund: give it a name and a target.'), '<a class="btn btn-soft btn-sm" href="' . url('pages/savings.php') . '">' . te('Create a goal') . '</a>') ?>
            <?php endif; ?>
            <?php foreach ($goals as $i => $g): ?>
                <a class="row row-link c-<?= e(palette_key($g['color'])) ?><?= $i > 2 ? ' only-wide' : '' ?>" href="<?= url('pages/savings.php', ['goal' => $g['id']]) ?>">
                    <?php if ($g['pct'] !== null): ?>
                        <span class="ring ring--icon" style="--p:<?= number_format($g['pct'], 1, '.', '') ?>"><?= icon($g['icon']) ?></span>
                    <?php else: ?>
                        <?= icon_tile($g['icon'], $g['color'], 'md') ?>
                    <?php endif; ?>
                    <div class="grow">
                        <div class="row-between"><strong class="truncate"><?= e($g['name']) ?></strong><?php if ($g['pct'] !== null): ?><span class="text-sm fw-800"><?= e(pct($g['pct'])) ?></span><?php endif; ?></div>
                        <div class="text-xs text-3 num"><?= $g['target'] ? te('{saved} of {target}', ['saved' => money($g['saved']), 'target' => money($g['target'])]) : e(money($g['saved'])) ?></div>
                        <?php if ($g['monthly_needed']): ?><div class="text-xs text-2"><?= te('Put aside {amount} a month to reach it on time', ['amount' => money($g['monthly_needed'])]) ?></div><?php endif; ?>
                    </div>
                </a>
            <?php endforeach; ?>
        </div>
    </div>
</div>

    <div class="card dash-recent">
        <div class="card__head">
            <h2 class="card__title"><?= icon('history') ?> <?= te('Recent activity') ?></h2>
            <a class="btn btn-ghost btn-sm" href="<?= url('pages/transactions.php') ?>"><?= te('All') ?> <?= icon('chevron-right') ?></a>
        </div>
        <div class="card__body--flush">
            <?php if (!$recent): ?>
                <?= empty_state('receipt', t('No activity yet'), t('Press the Add button to record your first transaction.')) ?>
            <?php else: ?>
                <div class="list">
                    <?php foreach ($recent as $i => $r):
                        $isTransfer = $r['kind'] === 'transfer_out'; ?>
                        <a class="list-row<?= $i > 5 ? ' not-wide hide-sm' : ($i > 4 ? ' hide-sm' : '') ?>" href="<?= e(entry_url($r)) ?>">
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
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php
$worthNotes = [];
foreach ($worth as $i => $p) {
    $step = $i ? $p['net'] - $worth[$i - 1]['net'] : 0;
    $worthNotes[] = $i ? t($step >= 0 ? '{amount} more than a month earlier' : '{amount} less than a month earlier', ['amount' => money_short(abs($step))]) : '';
}
page_end(['charts' => true, 'inline' => '
Finote.charts.line("chart-worth", { fit: true, labels: ' . js_json(array_column($worth, 'label')) . ',
    titles: ' . js_json(array_map(fmt_date(...), array_column($worth, 'date'))) . ', notes: ' . js_json($worthNotes) . ',
    datasets: [{ label: ' . js_json(t('Net worth')) . ', data: ' . js_json(array_map(round(...), array_column($worth, 'net'))) . ', color: "balance", fill: true }] });
Finote.charts.bar("chart-flow", { labels: ' . js_json(array_column($series, 'label')) . ', datasets: [
    { label: ' . js_json(t('Income')) . ', data: ' . js_json(array_column($series, 'income')) . ', color: "income" },
    { label: ' . js_json(t('Spending')) . ', data: ' . js_json(array_column($series, 'expense')) . ', color: "expense" } ] });']);
