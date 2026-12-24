<?php
require __DIR__ . '/../app/bootstrap.php';
$user = require_login();
$uid = (int) $user['id'];

$id = input_id('id');
$acc = owned('accounts', $id, $uid);
if (!$acc) {
    flash('error', t('That account does not exist.'));
    redirect('pages/accounts.php');
}
$type = ACCOUNT_TYPES[$acc['type']] ?? ACCOUNT_TYPES['other'];
$cur = account_currency($uid, $id);
$opening = account_currencies($uid)[$id]['opening'] ?? (float) $acc['initial_balance'];
$balance = account_balance($uid, $id);
$balanceRp = to_rupiah($balance, $cur);
$activity = account_activity($uid, $id, 300);
[$from, $to] = month_bounds((int) date('Y'), (int) date('n'));
$flow = account_flow($uid, $id, $from, $to);

// Balance over the last 90 days for the line chart
$points = [];
foreach (account_days($uid, $id, $balance, 90) as $d => $v) {
    $points[] = ['label' => fmt_day_month($d), 'value' => $cur === 'IDR' ? round($v) : round($v, 8)];
}

page_start(dn($acc['name']), 'accounts', [
    'subtitle' => t('{type} account', ['type' => t($type['label'])]) . ($acc['is_archived'] ? ' · ' . t('archived') : ''),
    'actions'  => '<a class="btn btn-secondary" href="' . url('pages/accounts.php') . '">' . icon('arrow-left') . ' ' . te('Accounts') . '</a>',
]);
?>
<div class="grid grid-3">
    <div class="card card-hero stat">
        <span class="stat__label"><?= icon($type['icon']) ?> <?= te('Current balance') ?></span>
        <?= figure(e(cur_money($balance, $cur)), 'stat__value--lg') ?>
        <?php if ($cur !== 'IDR'): ?>
            <span class="stat__meta num"><strong><?= $balanceRp === null ? te('No {currency} rate yet, so it is not in your total.', ['currency' => $cur]) : '≈ ' . e(money($balanceRp)) ?></strong><?php if ($rt = fx_rate_text($cur)): ?><span><?= e($rt[0] . ' (' . $rt[1] . ')') ?></span><?php endif; ?></span>
        <?php endif; ?>
        <span class="stat__meta"><?= te('Started with {amount}', ['amount' => cur_money($opening, $cur)]) ?></span>
    </div>
    <div class="card stat">
        <span class="stat__label"><span class="icon-tile icon-tile--sm is-income"><?= icon('arrow-down-left') ?></span><?= te('Money in this month') ?></span>
        <?= figure(e(cur_money($flow['in'], $cur)), 'text-income') ?>
        <span class="stat__meta"><?= te('Income, transfers in and other moves') ?></span>
    </div>
    <div class="card stat">
        <span class="stat__label"><span class="icon-tile icon-tile--sm is-expense"><?= icon('arrow-up-right') ?></span><?= te('Money out this month') ?></span>
        <?= figure(e(cur_money($flow['out'], $cur)), 'text-expense') ?>
        <span class="stat__meta"><?= te('Spending, transfers out and other moves') ?></span>
    </div>
</div>

<div class="card">
    <div class="card__head"><h2 class="card__title"><?= icon('chart-line') ?> <?= te('Balance, last 90 days') ?></h2></div>
    <div class="card__body"><div class="chart-box chart-box--sm"><canvas id="chart-balance" role="img" aria-label="<?= te('Balance over the last 90 days') ?>"></canvas></div></div>
</div>

<div class="card">
    <div class="card__head"><h2 class="card__title"><?= icon('history') ?> <?= te('History') ?></h2><span class="text-xs text-3"><?= te('Running balance after each entry') ?></span></div>
    <div class="card__body--flush">
        <?php if (!$activity): ?>
            <?= empty_state('receipt', t('No history yet'), t('Transactions on this account appear here.')) ?>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th class="hide-sm"><?= te('Date') ?></th><th><?= te('Description') ?></th><th class="hide-sm"><?= te('Type') ?></th><th class="num"><?= te('Amount') ?></th><th class="num"><?= te('Balance') ?></th></tr></thead>
                    <tbody>
                    <?php foreach ($activity as $r): ?>
                        <tr<?= $r['scheduled'] ? ' class="is-scheduled"' : '' ?>>
                            <td class="text-2 hide-sm" style="white-space:nowrap"><?= e(fmt_date($r['date'])) ?></td>
                            <td class="has-link"><a class="fw-700" href="<?= e(entry_url($r)) ?>"><?= e(dn($r['title'])) ?></a><div class="text-xs text-3 show-sm"><?= e(fmt_date($r['date'])) ?></div><?= $r['category'] ? '<div class="text-xs text-3">' . e(dn($r['category'])) . '</div>' : '' ?></td>
                            <td class="hide-sm"><?= $r['scheduled'] ? badge(t('Scheduled'), 'neutral', 'clock') : badge($r['kind_label'], $r['delta'] >= 0 ? 'income' : 'expense') ?></td>
                            <td class="num"><?= amount_html($r['delta'], 'auto', true, $cur) ?><?= amount_note_html($uid, $r) ?></td>
                            <td class="num fw-700"><?= e(cur_money($r['running'], $cur)) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>
<?php page_end(['charts' => true, 'inline' => 'Finote.charts.line("chart-balance", { labels: ' . js_json(array_column($points, 'label')) . ', datasets: [{ label: ' . js_json(t('Balance')) . ', data: ' . js_json(array_column($points, 'value')) . ', color: "balance", fill: true }], cur: ' . js_json($cur) . ' });']); ?>
