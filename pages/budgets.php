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
            flash('error', 'Choose a spending category.');
        } elseif (!$amount) {
            flash('error', money_error(input('amount'), 'a budget amount'));
        } elseif ($id) {
            $old = owned('budgets', $id, $uid);
            if (!$old) {
                flash('error', 'That budget no longer exists.');
            } elseif (scalar('SELECT COUNT(*) FROM budgets WHERE user_id = ? AND category_id = ? AND year = ? AND month = ? AND id <> ?',
                [$uid, $catId, $old['year'], $old['month'], $id])) {
                flash('error', $cat['name'] . ' already has a budget this month.');
            } else {
                q('UPDATE budgets SET category_id = ?, amount = ? WHERE id = ? AND user_id = ?', [$catId, $amount, $id, $uid]);
                flash('success', $cat['name'] . ' budget set to ' . money($amount) . '.');
            }
        } else {
            $have = scalar('SELECT id FROM budgets WHERE user_id = ? AND category_id = ? AND year = ? AND month = ?', [$uid, $catId, $year, $month]);
            if ($have) {
                q('UPDATE budgets SET amount = ? WHERE id = ? AND user_id = ?', [$amount, $have, $uid]);
            } else {
                q('INSERT INTO budgets (user_id, category_id, amount, year, month) VALUES (?, ?, ?, ?, ?)', [$uid, $catId, $amount, $year, $month]);
            }
            flash('success', $cat['name'] . ' budget set to ' . money($amount) . '.');
        }
    } elseif ($action === 'delete') {
        $id = input_id('id');
        if (owned('budgets', $id, $uid)) {
            q('DELETE FROM budgets WHERE id = ? AND user_id = ?', [$id, $uid]);
            flash('success', 'Budget removed.');
        }
    } elseif ($action === 'copy') {
        [$py, $pm] = shift_month($year, $month, -1);
        $n = q(sql_insert_ignore('INSERT INTO budgets (user_id, category_id, amount, year, month)
                SELECT user_id, category_id, amount, ' . sql_int('?') . ', ' . sql_int('?') . ' FROM budgets WHERE user_id = ? AND year = ? AND month = ?'),
            [$year, $month, $uid, $py, $pm])->rowCount();
        flash($n ? 'success' : 'info', $n ? "Copied $n budget" . ($n > 1 ? 's' : '') . ' from ' . month_name($pm) . '.' : 'Nothing new to copy from ' . month_name($pm) . '.');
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

$actions = '<form method="post" class="inline-form">' . csrf_field() . '<input type="hidden" name="action" value="copy">'
    . '<button class="btn btn-secondary" type="submit">' . icon('copy') . ' Copy last month</button></form>'
    . '<button type="button" class="btn btn-primary" data-open="budget-modal" data-title="New budget">' . icon('plus') . ' New budget</button>';
page_start('Budgets', 'budgets', ['subtitle' => 'Spending limits per category, every month', 'actions' => $actions]);
?>
<div class="row-between wrap"><?= month_switcher($year, $month) ?></div>

<section class="card card-hero">
    <div class="hero-grid">
        <div class="stack-sm">
            <span class="badge badge-glass"><?= icon('chart-donut') ?> <?= e(month_name($month) . ' ' . $year) ?></span>
            <div class="stat__value stat__value--lg num"><?= e(money(max(0, $bt['remaining']))) ?></div>
            <p class="text-2"><?= $bt['remaining'] >= 0 ? 'left to spend' : 'over budget by ' . e(money(-$bt['remaining'])) ?> · <?= e(money($bt['spent'])) ?> of <?= e(money($bt['amount'])) ?> used</p>
            <?= progress_bar($bt['pct'], 'primary') ?>
        </div>
        <div class="hero-split">
            <div><span>Per day left</span><strong class="num"><?= $isCurrent && $daysLeft > 0 ? e(money_short(max(0, $bt['remaining']) / $daysLeft)) : '-' ?></strong></div>
            <div><span>Days left</span><strong><?= $daysLeft ?></strong></div>
            <div><span>Near the limit</span><strong><?= $bt['warning'] ?></strong></div>
            <div><span>Over the limit</span><strong><?= $bt['over'] ?></strong></div>
        </div>
    </div>
</section>

<?php if ($unbudgetedSpend > 0 && $budgets): ?>
    <div class="callout callout--warning"><?= icon('info-circle') ?><span><?= e(money($unbudgetedSpend)) ?> of this month's spending is in categories without a budget.</span></div>
<?php endif; ?>

<?php if (!$budgets): ?>
    <div class="card"><?= empty_state('chart-donut', 'No budgets for ' . month_name($month), 'Pick a category and a monthly limit. Finote tracks the rest as you spend.',
        '<button type="button" class="btn btn-primary" data-open="budget-modal" data-title="New budget">' . icon('plus') . ' New budget</button>') ?></div>
<?php endif; ?>

<div class="grid grid-auto">
    <?php foreach ($budgets as $b):
        $state = $b['state']; ?>
        <article class="card card__body stack c-<?= e(palette_key($b['color'])) ?>">
            <div class="row">
                <?= icon_tile($b['icon'], $b['color'], 'md') ?>
                <div class="grow">
                    <strong class="truncate" style="display:block"><?= e($b['name']) ?></strong>
                    <span class="text-xs text-3"><?= (int) $b['tx_count'] ?> transaction<?= (int) $b['tx_count'] === 1 ? '' : 's' ?></span>
                </div>
                <?= $state === 'over' ? badge('Over', 'expense', 'alert-circle') : ($state === 'warning' ? badge('Careful', 'warning', 'alert-triangle') : badge('On track', 'income', 'check')) ?>
            </div>
            <div>
                <div class="row-between"><span class="fw-800 num"><?= e(money($b['spent'])) ?></span><span class="text-sm text-3">of <?= e(money($b['amount'])) ?></span></div>
                <?= progress_bar($b['pct'], $state, $b['name']) ?>
            </div>
            <div class="row-between text-sm">
                <span class="<?= $b['remaining'] < 0 ? 'text-expense fw-700' : 'text-2' ?>"><?= $b['remaining'] < 0 ? e(money(-$b['remaining'])) . ' over' : e(money($b['remaining'])) . ' left' ?></span>
                <span class="text-3"><?= $b['per_day'] > 0 && $isCurrent ? '≈ ' . e(money_short($b['per_day'])) . '/day' : e(pct($b['pct'])) ?></span>
            </div>
            <div class="row" style="justify-content:flex-end;gap:4px">
                <a class="btn btn-ghost btn-sm" href="<?= url('pages/transactions.php', ['month' => ym($year, $month), 'category' => $b['category_id']]) ?>"><?= icon('list') ?> Details</a>
                <button type="button" class="btn btn-ghost btn-sm" data-open="budget-modal" data-title="Edit budget" data-fill='<?= attr_json(['id' => $b['id'], 'category_id' => $b['category_id'], 'amount' => $b['amount']]) ?>'><?= icon('pencil') ?> Edit</button>
                <form method="post" class="inline-form" data-confirm="Remove the <?= e($b['name']) ?> budget? Your transactions stay.">
                    <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int) $b['id'] ?>">
                    <button type="submit" class="btn btn-danger-ghost btn-icon btn-sm" aria-label="Remove"><?= icon('trash') ?></button>
                </form>
            </div>
        </article>
    <?php endforeach; ?>
</div>

<?php if ($suggest): ?>
    <div class="card card--warm">
        <div class="card__head">
            <div>
                <h2 class="card__title"><?= icon('sparkles') ?> Suggested budgets</h2>
                <p class="card__sub">Based on your average spending over the previous 3 months</p>
            </div>
        </div>
        <div class="card__body">
            <div class="grid grid-auto" style="gap:10px">
                <?php foreach (array_slice($suggest, 0, 6) as $c): ?>
                    <div class="row card card__body" style="padding:12px 14px">
                        <?= icon_tile($c['icon'], $c['color'], 'sm') ?>
                        <div class="grow"><strong class="truncate" style="display:block"><?= e($c['name']) ?></strong><span class="text-xs text-3">avg <?= e(money($avg[(int) $c['id']])) ?>/month</span></div>
                        <button type="button" class="btn btn-soft btn-sm" data-open="budget-modal" data-title="New budget" data-fill='<?= attr_json(['category_id' => $c['id'], 'amount' => $avg[(int) $c['id']]]) ?>'><?= icon('plus') ?> Use</button>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
<?php endif; ?>

<div class="modal" id="budget-modal" role="dialog" aria-modal="true" aria-labelledby="budget-title" hidden>
    <div class="modal__dialog modal__dialog--sm">
        <form method="post" class="form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="id" value="" data-clear>
            <div class="modal__head">
                <div>
                    <h2 class="modal__title" id="budget-title" data-modal-title>New budget</h2>
                    <p class="modal__sub">For <?= e(month_name($month) . ' ' . $year) ?></p>
                </div>
                <button type="button" class="btn btn-ghost btn-icon btn-sm" data-close aria-label="Close"><?= icon('x') ?></button>
            </div>
            <div class="modal__body form">
                <div class="field">
                    <label class="label" for="b-cat">Category</label>
                    <select class="select" id="b-cat" name="category_id" required>
                        <option value="">Choose a category</option>
                        <?php foreach ($expenseCats as $c): ?>
                            <option value="<?= (int) $c['id'] ?>"><?= e($c['name']) ?><?= isset($avg[(int) $c['id']]) ? ' · avg ' . e(money_short($avg[(int) $c['id']])) : '' ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="field">
                    <label class="label" for="b-amount">Monthly limit</label>
                    <div class="input-money input-money--lg"><span>Rp</span><input class="input" id="b-amount" type="text" inputmode="numeric" name="amount" data-money required></div>
                </div>
            </div>
            <div class="modal__foot">
                <button type="button" class="btn btn-secondary" data-close>Cancel</button>
                <button type="submit" class="btn btn-primary"><?= icon('check') ?> Save</button>
            </div>
        </form>
    </div>
</div>
<?php page_end(); ?>
