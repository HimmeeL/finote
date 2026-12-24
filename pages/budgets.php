<?php
require __DIR__ . '/../app/bootstrap.php';
$user = require_login();
$uid = (int) $user['id'];
[$year, $month] = parse_ym(input('month'));

if (is_post()) {
    verify_csrf();
    $action = input('action');
    $back = ['month' => ym($year, $month)];

    if ($action === 'save') {
        $id = input_id('id');
        $catId = input_id('category_id');
        $amount = parse_money(input('amount'));
        $cat = owned('categories', $catId, $uid);
        if (!$cat || $cat['type'] !== 'expense') {
            flash('error', t('Choose a spending category.'));
        } elseif (!$amount) {
            flash('error', money_error(input('amount'), 'a budget amount'));
        } elseif ($id) {
            $old = owned('budgets', $id, $uid);
            if (!$old) {
                flash('error', t('That budget no longer exists.'));
            } elseif (scalar('SELECT COUNT(*) FROM budgets WHERE user_id = ? AND category_id = ? AND year = ? AND month = ? AND id <> ?',
                [$uid, $catId, $old['year'], $old['month'], $id])) {
                flash('error', t('{category} already has a budget this month.', ['category' => dn($cat['name'])]));
            } else {
                save_once(fn () => q('UPDATE budgets SET category_id = ?, amount = ? WHERE id = ? AND user_id = ?', [$catId, $amount, $id, $uid]));
                flash('success', t('{category} budget set to {amount}.', ['category' => dn($cat['name']), 'amount' => money($amount)]));
            }
        } else {
            $have = scalar('SELECT id FROM budgets WHERE user_id = ? AND category_id = ? AND year = ? AND month = ?', [$uid, $catId, $year, $month]);
            save_once(fn () => $have
                ? q('UPDATE budgets SET amount = ? WHERE id = ? AND user_id = ?', [$amount, $have, $uid])
                : q('INSERT INTO budgets (user_id, category_id, amount, year, month) VALUES (?, ?, ?, ?, ?)', [$uid, $catId, $amount, $year, $month]));
            flash('success', t('{category} budget set to {amount}.', ['category' => dn($cat['name']), 'amount' => money($amount)]));
        }
    } elseif ($action === 'delete') {
        $id = input_id('id');
        if (owned('budgets', $id, $uid)) {
            save_once(fn () => q('DELETE FROM budgets WHERE id = ? AND user_id = ?', [$id, $uid]));
            flash('success', t('Budget removed.'));
        }
    } elseif ($action === 'copy') {
        [$py, $pm] = shift_month($year, $month, -1);
        $n = save_once(fn () => q(sql_insert_ignore('INSERT INTO budgets (user_id, category_id, amount, year, month)
                SELECT user_id, category_id, amount, ' . sql_int('?') . ', ' . sql_int('?') . ' FROM budgets WHERE user_id = ? AND year = ? AND month = ?'),
            [$year, $month, $uid, $py, $pm])->rowCount());
        flash($n ? 'success' : 'info', $n ? tn($n, 'Copied {n} budget from {month}.', 'Copied {n} budgets from {month}.', ['month' => month_name($pm)])
            : t('Nothing new to copy from {month}.', ['month' => month_name($pm)]));
    }
    redirect('pages/budgets.php', $back);
}

$budgets = budget_status($uid, $year, $month);
$bt = budget_totals($budgets);
$daysLeft = budget_days_left($year, $month);
[$from, $to] = month_bounds($year, $month);
$isCurrent = ym($year, $month) === date('Y-m');
$monthTotals = period_totals($uid, $from, $to);

// Average spending of the 3 months before this one, per category (for suggestions)
[$sy, $sm] = shift_month($year, $month, -3);
[$aFrom] = month_bounds($sy, $sm);
[, $aTo] = month_bounds(...shift_month($year, $month, -1));
$avg = [];
foreach (category_breakdown($uid, 'expense', $aFrom, $aTo) as $c) {
    if ($c['category_id']) {
        $avg[(int) $c['category_id']] = ceil($c['total'] / 3 / 10000) * 10000;
    }
}
$budgeted = array_map('intval', array_column($budgets, 'category_id'));
$expenseCats = categories_for($uid, 'expense');
$suggest = array_values(array_filter($expenseCats, fn($c) => !in_array((int) $c['id'], $budgeted, true) && ($avg[(int) $c['id']] ?? 0) > 0));
$unbudgetedSpend = $monthTotals['expense'] - $bt['spent'];

$mark = $isCurrent && $budgets ? date('j') / date('t') * 100 : null;   // how much of the month is over

$here = e(url('pages/budgets.php', ['month' => ym($year, $month)]));   // the month goes along with every form
$actions = '<form method="post" action="' . $here . '" class="inline-form">' . csrf_field() . '<input type="hidden" name="action" value="copy">'
    . '<button class="btn btn-secondary" type="submit">' . icon('copy') . ' ' . te('Copy last month') . '</button></form>'
    . '<button type="button" class="btn btn-primary" data-open="budget-modal" data-title="' . te('New budget') . '">' . icon('plus') . ' ' . te('New budget') . '</button>';
page_start(t('Budgets'), 'budgets', ['subtitle' => t('Spending limits per category, every month'), 'actions' => $actions]);
?>
<div class="row-between wrap"><?= month_switcher($year, $month) ?></div>

<section class="card card-hero">
    <div class="hero-grid">
        <div class="stack-sm">
            <span class="badge badge-glass"><?= icon('chart-donut') ?> <?= e(month_name($month) . ' ' . $year) ?></span>
            <?= figure(e(money(max(0, $bt['remaining']))), 'stat__value--lg num', 'div') ?>
            <p class="text-2"><?= $bt['remaining'] >= 0 ? te('left to spend') : te('over budget by {amount}', ['amount' => money(-$bt['remaining'])]) ?> · <?= te('{spent} of {total} used', ['spent' => money($bt['spent']), 'total' => money($bt['amount'])]) ?></p>
            <?= progress_bar($bt['pct'], 'primary', '', $mark) ?>
            <?php if ($mark !== null): ?><p class="text-xs text-2"><?= te('The thin line is today. Past it, you spend faster than the month goes by.') ?></p><?php endif; ?>
        </div>
        <div class="hero-split">
            <div><span><?= te('Per day left') ?></span><strong class="num"><?= $isCurrent && $daysLeft > 0 ? e(money_short(max(0, $bt['remaining']) / $daysLeft)) : '-' ?></strong></div>
            <div><span><?= te('Days left') ?></span><strong><?= $daysLeft ?></strong></div>
            <div><span><?= te('Near the limit') ?></span><strong><?= $bt['warning'] ?></strong></div>
            <div><span><?= te('Over the limit') ?></span><strong><?= $bt['over'] ?></strong></div>
        </div>
    </div>
</section>

<?php if ($unbudgetedSpend > 0 && $budgets): ?>
    <div class="callout callout--warning"><?= icon('info-circle') ?><span><?= te('{amount} of this month\'s spending is in categories without a budget.', ['amount' => money($unbudgetedSpend)]) ?></span></div>
<?php endif; ?>

<?php if (!$budgets): ?>
    <div class="card"><?= empty_state('chart-donut', t('No budgets for {month}', ['month' => month_name($month)]), t('Pick a category and a monthly limit. Finote tracks the rest as you spend.'),
        '<button type="button" class="btn btn-primary" data-open="budget-modal" data-title="' . te('New budget') . '">' . icon('plus') . ' ' . te('New budget') . '</button>') ?></div>
<?php endif; ?>

<div class="cards-box"><div class="cards">
    <?php foreach ($budgets as $b):
        $state = $b['state']; ?>
        <article class="card card__body stack budget-card c-<?= e(palette_key($b['color'])) ?>" data-key="b<?= (int) $b['id'] ?>">
            <div class="row">
                <?= icon_tile($b['icon'], $b['color'], 'md') ?>
                <div class="grow">
                    <strong class="two-lines"><?= e(dn($b['name'])) ?></strong>
                    <span class="text-xs text-3"><?= e(tn((int) $b['tx_count'], '{n} transaction', '{n} transactions')) ?></span>
                </div>
                <?= $state === 'over' ? badge(t('Over'), 'expense', 'alert-circle') : ($state === 'warning' ? badge(t('Careful'), 'warning', 'alert-triangle') : badge(t('On track'), 'income', 'check')) ?>
            </div>
            <div>
                <div class="row-between"><span class="fw-800 num"><?= e(money($b['spent'])) ?></span><span class="text-sm text-3"><?= te('of {amount}', ['amount' => money($b['amount'])]) ?></span></div>
                <?= progress_bar($b['pct'], $state, dn($b['name']), $mark) ?>
            </div>
            <div class="row-between text-sm">
                <span class="<?= $b['remaining'] < 0 ? 'text-expense fw-700' : 'text-2' ?>"><?= $b['remaining'] < 0 ? te('{amount} over', ['amount' => money(-$b['remaining'])]) : te('{amount} left', ['amount' => money($b['remaining'])]) ?></span>
                <span class="text-3"><?= $b['per_day'] > 0 && $isCurrent ? '≈ ' . te('{amount}/day', ['amount' => money_short($b['per_day'])]) : e(pct($b['pct'])) ?></span>
            </div>
            <div class="row" style="justify-content:flex-end;gap:.25rem">
                <a class="btn btn-ghost btn-sm" href="<?= url('pages/transactions.php', ['month' => ym($year, $month), 'category' => $b['category_id']]) ?>"><?= icon('list') ?> <?= te('Details') ?></a>
                <button type="button" class="btn btn-ghost btn-sm" data-open="budget-modal" data-title="<?= te('Edit budget') ?>" data-fill='<?= attr_json(['id' => $b['id'], 'category_id' => $b['category_id'], 'amount' => $b['amount']]) ?>'><?= icon('pencil') ?> <?= te('Edit') ?></button>
                <form method="post" action="<?= $here ?>" class="inline-form" data-confirm="<?= te('Remove the {name} budget? Your transactions stay.', ['name' => dn($b['name'])]) ?>">
                    <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int) $b['id'] ?>">
                    <button type="submit" class="btn btn-danger-ghost btn-icon btn-sm" aria-label="<?= te('Remove') ?>"><?= icon('trash') ?></button>
                </form>
            </div>
        </article>
    <?php endforeach; ?>
    <?= $budgets ? add_card(t('New budget'), t('A limit for one more category'), 'budget-modal') : '' ?>
</div></div>

<?php if ($suggest): ?>
    <div class="card card--warm">
        <div class="card__head">
            <div>
                <h2 class="card__title"><?= icon('sparkles') ?> <?= te('Suggested budgets') ?></h2>
                <p class="card__sub"><?= te('Based on your average spending over the previous 3 months') ?></p>
            </div>
        </div>
        <div class="card__body">
            <div class="grid grid-auto" style="gap:.625rem">
                <?php foreach (array_slice($suggest, 0, 6) as $c): ?>
                    <div class="row card card__body suggest" data-key="c<?= (int) $c['id'] ?>">
                        <?= icon_tile($c['icon'], $c['color'], 'sm') ?>
                        <div class="grow"><strong class="two-lines"><?= e(dn($c['name'])) ?></strong><span class="text-xs text-3"><?= te('avg {amount}/month', ['amount' => money($avg[(int) $c['id']])]) ?></span></div>
                        <button type="button" class="btn btn-soft btn-sm" data-open="budget-modal" data-title="<?= te('New budget') ?>" data-fill='<?= attr_json(['category_id' => $c['id'], 'amount' => $avg[(int) $c['id']]]) ?>'><?= icon('plus') ?> <?= te('Use') ?></button>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
<?php endif; ?>

<div class="modal" id="budget-modal" role="dialog" aria-modal="true" aria-labelledby="budget-title" hidden>
    <div class="modal__dialog modal__dialog--sm">
        <form method="post" action="<?= $here ?>" class="form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="id" value="" data-clear>
            <div class="modal__head">
                <div>
                    <h2 class="modal__title" id="budget-title" data-modal-title><?= te('New budget') ?></h2>
                    <p class="modal__sub"><?= te('For {month}', ['month' => month_name($month) . ' ' . $year]) ?></p>
                </div>
                <button type="button" class="btn btn-ghost btn-icon btn-sm" data-close aria-label="<?= te('Close') ?>"><?= icon('x') ?></button>
            </div>
            <div class="modal__body form">
                <div class="field">
                    <label class="label" for="b-cat"><?= te('Category') ?></label>
                    <select class="select" id="b-cat" name="category_id" required>
                        <option value=""><?= te('Choose a category') ?></option>
                        <?php foreach ($expenseCats as $c): ?>
                            <option value="<?= (int) $c['id'] ?>"><?= e(dn($c['name'])) ?><?= isset($avg[(int) $c['id']]) ? ' · ' . te('avg {amount}', ['amount' => money_short($avg[(int) $c['id']])]) : '' ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="field">
                    <label class="label" for="b-amount"><?= te('Monthly limit') ?></label>
                    <div class="input-money input-money--lg"><span>Rp</span><input class="input" id="b-amount" type="text" inputmode="numeric" name="amount" data-money required></div>
                </div>
            </div>
            <div class="modal__foot">
                <button type="button" class="btn btn-secondary" data-close><?= te('Cancel') ?></button>
                <button type="submit" class="btn btn-primary"><?= icon('check') ?> <?= te('Save') ?></button>
            </div>
        </form>
    </div>
</div>
<?php page_end(); ?>
