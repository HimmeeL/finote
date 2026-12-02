<?php
require __DIR__ . '/../app/bootstrap.php';
$user = require_login();
$uid = (int) $user['id'];

$id = (int) input('id');
$acc = owned('accounts', $id, $uid);
if (!$acc) {
    flash('error', 'That account does not exist.');
    redirect('pages/accounts.php');
}
$type = ACCOUNT_TYPES[$acc['type']] ?? ACCOUNT_TYPES['other'];
$balance = account_balance($uid, $id);
$activity = account_activity($uid, $id, 300);
[$from, $to] = month_bounds((int) date('Y'), (int) date('n'));
$flow = account_flow($uid, $id, $from, $to);

// Balance over the last 90 days for the line chart
$points = [];
$start = date('Y-m-d', strtotime('-89 days'));
$run = account_balance($uid, $id, date('Y-m-d', strtotime($start . ' -1 day')));
$deltas = [];
foreach ($activity as $r) {
    if ($r['date'] >= $start && !$r['scheduled']) {
        $deltas[$r['date']] = ($deltas[$r['date']] ?? 0) + $r['delta'];
    }
}
for ($i = 0; $i < 90; $i++) {
    $d = date('Y-m-d', strtotime($start . " +$i days"));
    $run += $deltas[$d] ?? 0;
    $points[] = ['label' => date('j M', strtotime($d)), 'value' => round($run)];
}

page_start($acc['name'], 'accounts', [
    'subtitle' => $type['label'] . ' account' . ($acc['is_archived'] ? ' · archived' : ''),
    'actions'  => '<a class="btn btn-secondary" href="' . url('pages/accounts.php') . '">' . icon('arrow-left') . ' Accounts</a>',
]);
?>
<div class="grid grid-3">
    <div class="card card-hero stat">
        <span class="stat__label"><?= icon($type['icon']) ?> Current balance</span>
        <span class="stat__value stat__value--lg"><?= e(money($balance)) ?></span>
        <span class="stat__meta">Started with <?= e(money($acc['initial_balance'])) ?></span>
    </div>
    <div class="card stat">
        <span class="stat__label"><span class="icon-tile icon-tile--sm is-income"><?= icon('arrow-down-left') ?></span>Money in this month</span>
        <span class="stat__value text-income"><?= e(money($flow['in'])) ?></span>
        <span class="stat__meta">Income, transfers in and other moves</span>
    </div>
    <div class="card stat">
        <span class="stat__label"><span class="icon-tile icon-tile--sm is-expense"><?= icon('arrow-up-right') ?></span>Money out this month</span>
        <span class="stat__value text-expense"><?= e(money($flow['out'])) ?></span>
        <span class="stat__meta">Spending, transfers out and other moves</span>
    </div>
</div>

<div class="card">
    <div class="card__head"><h2 class="card__title"><?= icon('chart-line') ?> Balance, last 90 days</h2></div>
    <div class="card__body"><div class="chart-box chart-box--sm"><canvas id="chart-balance" role="img" aria-label="Balance over the last 90 days"></canvas></div></div>
</div>

<div class="card">
    <div class="card__head"><h2 class="card__title"><?= icon('history') ?> History</h2><span class="text-xs text-3">Running balance after each entry</span></div>
    <div class="card__body--flush">
        <?php if (!$activity): ?>
            <?= empty_state('receipt', 'No history yet', 'Transactions on this account appear here.') ?>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th class="hide-sm">Date</th><th>Description</th><th class="hide-sm">Type</th><th class="num">Amount</th><th class="num">Balance</th></tr></thead>
                    <tbody>
                    <?php foreach ($activity as $r): ?>
                        <tr<?= $r['scheduled'] ? ' style="opacity:.65"' : '' ?>>
                            <td class="text-2 hide-sm" style="white-space:nowrap"><?= e(fmt_date($r['date'])) ?></td>
                            <td><strong><?= e($r['title']) ?></strong><div class="text-xs text-3 show-sm"><?= e(fmt_date($r['date'])) ?></div><?= $r['category'] ? '<div class="text-xs text-3">' . e($r['category']) . '</div>' : '' ?></td>
                            <td class="hide-sm"><?= $r['scheduled'] ? badge('Scheduled', 'neutral', 'clock') : badge($r['kind_label'], $r['delta'] >= 0 ? 'income' : 'expense') ?></td>
                            <td class="num"><?= amount_html($r['delta'], 'auto') ?></td>
                            <td class="num fw-700"><?= e(money($r['running'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>
<?php page_end(['charts' => true, 'inline' => 'Finote.charts.line("chart-balance", { labels: ' . json_encode(array_column($points, 'label')) . ', datasets: [{ label: "Balance", data: ' . json_encode(array_column($points, 'value')) . ', color: "primary", fill: true }] });']); ?>
