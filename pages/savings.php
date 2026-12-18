<?php
require __DIR__ . '/../app/bootstrap.php';
$user = require_login();
$uid = (int) $user['id'];

if (is_post()) {
    verify_csrf();
    $action = input('action');
    $id = input_id('id');
    $goal = $id ? owned('savings_goals', $id, $uid) : null;
    $back = [];

    if ($action === 'save') {
        $name = mb_substr(trim((string) input('name')), 0, 80);
        $target = parse_money(input('target_amount'));
        $date = input('target_date');
        $date = valid_date($date) ? $date : null;
        $fields = [$name, $target ?: null, $date, mb_substr((string) input('kept_in'), 0, 80) ?: null,
                   in_array(input('icon'), GOAL_ICONS, true) ? input('icon') : 'pig-money', palette_key(input('color'), 'teal'),
                   mb_substr((string) input('note'), 0, 255) ?: null];
        if ($name === '') {
            flash('error', 'Give the goal a name.');
        } elseif ($target === null && trim((string) input('target_amount')) !== '') {
            flash('error', money_error(input('target_amount'), 'a target'));
        } elseif ($id && !$goal) {
            flash('error', 'That goal no longer exists.');
        } elseif ($goal) {
            q('UPDATE savings_goals SET name = ?, target_amount = ?, target_date = ?, kept_in = ?, icon = ?, color = ?, note = ? WHERE id = ? AND user_id = ?',
                array_merge($fields, [$id, $uid]));
            refresh_goal_status($uid, $id);
            flash('success', 'Goal updated.');
        } else {
            q('INSERT INTO savings_goals (name, target_amount, target_date, kept_in, icon, color, note, user_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                array_merge($fields, [$uid]));
            flash('success', 'Goal "' . $name . '" created. Time to make the first deposit!');
        }
    } elseif ($action === 'entry' && $goal) {
        $type = input('type') === 'withdraw' ? 'withdraw' : 'deposit';
        $amount = parse_money(input('amount'));
        $date = valid_date(input('date')) ? input('date') : today();
        $accId = input_id('account_id');
        $acc = $accId ? owned('accounts', $accId, $uid) : null;
        // What can leave the goal on that date without it going below zero then or later
        // (withdrawals already scheduled for later dates count too).
        $spare = max(0.0, goal_low_point($uid, $id, $date));
        if (!$amount) {
            flash('error', money_error(input('amount')));
        } elseif ($accId && !$acc) {
            flash('error', 'Choose a valid account.');
        } elseif ($type === 'withdraw' && $amount > $spare) {
            flash('error', 'This goal can only spare ' . money($spare) . ' on that date.');
        } elseif ($type === 'deposit' && $acc && $amount > account_balance($uid, $accId, $date)) {
            flash('error', $acc['name'] . ' only has ' . money(account_balance($uid, $accId, $date)) . ' on that date.');
        } else {
            q('INSERT INTO savings_entries (goal_id, user_id, account_id, type, amount, note, date) VALUES (?, ?, ?, ?, ?, ?, ?)',
                [$id, $uid, $acc ? $accId : null, $type, $amount, mb_substr((string) input('note'), 0, 255) ?: null, $date]);
            refresh_goal_status($uid, $id);
            $g = goals_with_progress($uid);
            $g = array_values(array_filter($g, fn($x) => (int) $x['id'] === $id))[0] ?? null;
            if ($g && $g['status'] === 'completed' && $type === 'deposit') {
                flash('success', '🎉 Goal reached! "' . $g['name'] . '" is fully funded.');
            } else {
                flash('success', money($amount) . ($type === 'deposit' ? ' added to ' : ' taken from ') . $goal['name'] . '.');
            }
        }
        $back = ['goal' => $id];
    } elseif ($action === 'delete_entry') {
        $eid = input_id('entry_id');
        $en = owned('savings_entries', $eid, $uid);
        // A deposit can only go if the goal never drops below zero without it (on its date or later).
        $tooMuch = $en && $en['type'] === 'deposit'
            && round((float) $en['amount'], 2) > goal_low_point($uid, (int) $en['goal_id'], substr((string) $en['date'], 0, 10));
        if ($tooMuch) {
            flash('error', 'Part of this deposit was already withdrawn. Delete the withdrawal first.');
            $back = ['goal' => $en['goal_id']];
        } elseif ($en) {
            q('DELETE FROM savings_entries WHERE id = ? AND user_id = ?', [$eid, $uid]);
            refresh_goal_status($uid, (int) $en['goal_id']);
            flash('success', 'Entry deleted.');
            $back = ['goal' => $en['goal_id']];
        }
    } elseif ($action === 'archive' && $goal) {
        $to = $goal['status'] === 'archived' ? 'active' : 'archived';
        q('UPDATE savings_goals SET status = ? WHERE id = ? AND user_id = ?', [$to, $id, $uid]);
        if ($to === 'active') {
            refresh_goal_status($uid, $id);
        }
        flash('success', $to === 'archived' ? 'Goal archived.' : 'Goal restored.');
    } elseif ($action === 'delete' && $goal) {
        $saved = goal_balances($uid)[$id] ?? 0;
        if ($saved > 0) {
            flash('error', 'Withdraw the ' . money($saved) . ' in this goal before deleting it, or archive it instead.');
        } else {
            q('DELETE FROM savings_goals WHERE id = ? AND user_id = ?', [$id, $uid]);
            flash('success', 'Goal deleted.');
        }
    }
    redirect('pages/savings.php', $back);
}

$goals = goals_with_progress($uid);
$tab = in_array(input('tab'), ['active', 'completed', 'archived'], true) ? input('tab') : 'active';
$counts = array_count_values(array_column($goals, 'status'));
$shown = array_values(array_filter($goals, fn($g) => $g['status'] === $tab));
$totalSaved = savings_total($uid);
$activeGoals = array_filter($goals, fn($g) => $g['status'] === 'active');
$monthlyNeed = array_sum(array_map(fn($g) => $g['monthly_needed'] ?? 0, $activeGoals));
$totalTarget = array_sum(array_map(fn($g) => $g['target'] ?? 0, $activeGoals));
$accounts = accounts_with_balance($uid);

$focus = null;
$entries = [];
if ($gid = input_id('goal')) {
    foreach ($goals as $g) {
        if ((int) $g['id'] === $gid) {
            $focus = $g;
        }
    }
    if ($focus) {
        $entries = rows('SELECT e.*, a.name AS account_name FROM savings_entries e LEFT JOIN accounts a ON a.id = e.account_id
                          WHERE e.goal_id = ? AND e.user_id = ? ORDER BY e.date DESC, e.id DESC', [$gid, $uid]);
    }
}

page_start('Savings goals', 'savings', [
    'subtitle' => 'Money put aside for the things that matter',
    'actions'  => '<button type="button" class="btn btn-primary" data-open="goal-modal" data-title="New goal" data-fill=\'' . attr_json(['icon' => 'pig-money', 'color' => 'teal']) . '\'>' . icon('plus') . ' New goal</button>',
]);
?>
<div class="grid grid-3">
    <div class="card card-hero stat">
        <span class="stat__label"><?= icon('pig-money') ?> Total saved</span>
        <span class="stat__value stat__value--lg"><?= e(money($totalSaved)) ?></span>
        <span class="stat__meta">across <?= count($goals) ?> goal<?= count($goals) === 1 ? '' : 's' ?></span>
    </div>
    <div class="card stat">
        <span class="stat__label"><span class="icon-tile icon-tile--sm is-primary"><?= icon('target') ?></span>Active targets</span>
        <span class="stat__value"><?= e(money($totalTarget)) ?></span>
        <span class="stat__meta"><?= count($activeGoals) ?> active goal<?= count($activeGoals) === 1 ? '' : 's' ?></span>
    </div>
    <div class="card stat">
        <span class="stat__label"><span class="icon-tile icon-tile--sm is-warning"><?= icon('calendar-repeat') ?></span>Needed each month</span>
        <span class="stat__value"><?= e(money($monthlyNeed)) ?></span>
        <span class="stat__meta">to hit every dated goal on time</span>
    </div>
</div>

<?php if ($focus): ?>
    <div class="card c-<?= e(palette_key($focus['color'])) ?>">
        <div class="card__head">
            <div class="row">
                <?= icon_tile($focus['icon'], $focus['color'], 'lg') ?>
                <div>
                    <h2 class="card__title" style="font-size:18px"><?= e($focus['name']) ?></h2>
                    <p class="card__sub"><?= e(money($focus['saved'])) ?><?= $focus['target'] ? ' of ' . e(money($focus['target'])) : '' ?><?= $focus['kept_in'] ? ' · kept in ' . e($focus['kept_in']) : '' ?></p>
                </div>
            </div>
            <div class="row wrap goal-focus__actions">
                <button type="button" class="btn btn-income btn-sm" data-open="entry-modal" data-fill='<?= attr_json(['id' => $focus['id'], 'type' => 'deposit', 'goal_name' => $focus['name']]) ?>'><?= icon('plus') ?> Deposit</button>
                <button type="button" class="btn btn-secondary btn-sm" data-open="entry-modal" data-fill='<?= attr_json(['id' => $focus['id'], 'type' => 'withdraw', 'goal_name' => $focus['name']]) ?>'><?= icon('minus') ?> Withdraw</button>
                <a class="btn btn-ghost btn-sm" href="<?= url('pages/savings.php') ?>"><?= icon('x') ?> Close</a>
            </div>
        </div>
        <div class="card__body--flush">
            <?php if (!$entries): ?>
                <?= empty_state('coins', 'No deposits yet', 'Add the first amount to this goal.') ?>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="table">
                        <thead><tr><th>Date</th><th>Type</th><th class="hide-sm">Account</th><th class="hide-sm">Note</th><th class="num">Amount</th><th></th></tr></thead>
                        <tbody>
                        <?php foreach ($entries as $en): ?>
                            <tr>
                                <td class="text-2"><?= e(fmt_date($en['date'])) ?></td>
                                <td><?= $en['type'] === 'deposit' ? badge('Deposit', 'income', 'arrow-down-left') : badge('Withdraw', 'expense', 'arrow-up-right') ?></td>
                                <td class="hide-sm"><?= e($en['account_name'] ?? 'Outside Finote') ?></td>
                                <td class="text-2 hide-sm"><?= e($en['note'] ?? '') ?></td>
                                <td class="num"><?= amount_html($en['type'] === 'deposit' ? $en['amount'] : -$en['amount'], 'auto') ?></td>
                                <td class="num">
                                    <form method="post" class="inline-form" data-confirm="Delete this entry? The account balance will be recalculated.">
                                        <?= csrf_field() ?><input type="hidden" name="action" value="delete_entry"><input type="hidden" name="entry_id" value="<?= (int) $en['id'] ?>">
                                        <button class="btn btn-danger-ghost btn-icon btn-sm" type="submit" aria-label="Delete"><?= icon('trash') ?></button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>
<?php endif; ?>

<div class="row-between wrap">
    <nav class="tabs" aria-label="Goal status">
        <?php foreach (['active' => 'Active', 'completed' => 'Reached', 'archived' => 'Archived'] as $k => $label): ?>
            <a class="tab<?= $tab === $k ? ' is-active' : '' ?>" href="?tab=<?= $k ?>"><?= e($label) ?> <span class="count"><?= (int) ($counts[$k] ?? 0) ?></span></a>
        <?php endforeach; ?>
    </nav>
</div>

<?php if (!$shown): ?>
    <div class="card"><?= empty_state($tab === 'completed' ? 'trophy' : 'target', $tab === 'active' ? 'No active goals' : ($tab === 'completed' ? 'No goals reached yet' : 'Nothing archived'),
        $tab === 'active' ? 'What are you saving for? A laptop, a trip, an emergency fund?' : '',
        $tab === 'active' ? '<button type="button" class="btn btn-primary" data-open="goal-modal" data-title="New goal">' . icon('plus') . ' New goal</button>' : '') ?></div>
<?php endif; ?>

<div class="grid grid-auto">
    <?php foreach ($shown as $g):
        $fill = ['id' => $g['id'], 'name' => $g['name'], 'target_amount' => $g['target'] ?? '', 'target_date' => $g['target_date'] ?? '',
                 'kept_in' => $g['kept_in'] ?? '', 'icon' => $g['icon'], 'color' => palette_key($g['color']), 'note' => $g['note'] ?? '']; ?>
        <article class="card acc-card c-<?= e(palette_key($g['color'])) ?>">
            <div class="row">
                <?php if ($g['pct'] !== null): ?>
                    <div class="ring ring--sm" style="--p:<?= number_format($g['pct'], 1, '.', '') ?>"><div><strong><?= (int) round($g['pct']) ?>%</strong></div></div>
                <?php else: ?>
                    <?= icon_tile($g['icon'], $g['color'], 'lg') ?>
                <?php endif; ?>
                <div class="grow">
                    <a class="fw-800 text-lg truncate" style="color:var(--text);display:block" href="?goal=<?= (int) $g['id'] ?>"><?= icon($g['icon']) ?> <?= e($g['name']) ?></a>
                    <span class="text-xs text-3"><?= $g['target_date'] ? 'Target ' . e(fmt_date($g['target_date'])) : 'No deadline' ?><?= $g['kept_in'] ? ' · ' . e($g['kept_in']) : '' ?></span>
                </div>
                <div class="dropdown">
                    <button type="button" class="btn btn-ghost btn-icon btn-sm" data-dropdown aria-label="More"><?= icon('dots-vertical') ?></button>
                    <div class="dropdown__menu">
                        <a class="dropdown__item" href="?goal=<?= (int) $g['id'] ?>"><?= icon('history') ?> History</a>
                        <button type="button" class="dropdown__item" data-open="goal-modal" data-title="Edit goal" data-fill='<?= attr_json($fill) ?>'><?= icon('pencil') ?> Edit</button>
                        <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="archive"><input type="hidden" name="id" value="<?= (int) $g['id'] ?>">
                            <button type="submit" class="dropdown__item"><?= icon($g['status'] === 'archived' ? 'archive-off' : 'archive') ?> <?= $g['status'] === 'archived' ? 'Restore' : 'Archive' ?></button></form>
                        <form method="post" data-confirm="Delete the goal <?= e($g['name']) ?>?"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int) $g['id'] ?>">
                            <button type="submit" class="dropdown__item is-danger"><?= icon('trash') ?> Delete</button></form>
                    </div>
                </div>
            </div>
            <div>
                <div class="acc-card__balance num"><?= e(money($g['saved'])) ?></div>
                <span class="text-sm text-3"><?= $g['target'] ? 'of ' . e(money($g['target'])) . ' · ' . e(money($g['remaining'])) . ' to go' : 'Open-ended savings' ?></span>
            </div>
            <?php if ($g['pct'] !== null): ?><?= progress_bar($g['pct'], $g['status'] === 'completed' ? 'done' : 'color') ?><?php endif; ?>
            <?php if ($g['status'] === 'completed'): ?>
                <div class="callout callout--income"><?= icon('trophy') ?><span>Goal reached<?= $g['completed_at'] ? ' on ' . e(fmt_date($g['completed_at'])) : '' ?>. Well done!</span></div>
            <?php elseif ($g['overdue']): ?>
                <div class="callout callout--expense"><?= icon('alert-circle') ?><span>The target date has passed. Extend it or add a final deposit.</span></div>
            <?php elseif ($g['monthly_needed']): ?>
                <div class="callout"><?= icon('calendar-repeat') ?><span>Put aside <strong><?= e(money($g['monthly_needed'])) ?></strong> a month for <?= (int) $g['months_left'] ?> month<?= $g['months_left'] == 1 ? '' : 's' ?>.</span></div>
            <?php endif; ?>
            <?php if ($g['status'] !== 'archived'): ?>
                <div class="row">
                    <button type="button" class="btn btn-income btn-sm grow" data-open="entry-modal" data-fill='<?= attr_json(['id' => $g['id'], 'type' => 'deposit', 'goal_name' => $g['name']]) ?>'><?= icon('plus') ?> Deposit</button>
                    <button type="button" class="btn btn-secondary btn-sm grow" data-open="entry-modal" data-fill='<?= attr_json(['id' => $g['id'], 'type' => 'withdraw', 'goal_name' => $g['name']]) ?>'><?= icon('minus') ?> Withdraw</button>
                </div>
            <?php endif; ?>
        </article>
    <?php endforeach; ?>
</div>

<div class="modal" id="goal-modal" role="dialog" aria-modal="true" aria-labelledby="goal-title" hidden>
    <div class="modal__dialog">
        <form method="post" class="form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="id" value="" data-clear>
            <div class="modal__head">
                <h2 class="modal__title" id="goal-title" data-modal-title>New goal</h2>
                <button type="button" class="btn btn-ghost btn-icon btn-sm" data-close aria-label="Close"><?= icon('x') ?></button>
            </div>
            <div class="modal__body form">
                <div class="field">
                    <label class="label" for="g-name">Name</label>
                    <input class="input" id="g-name" name="name" maxlength="80" placeholder="e.g. New laptop" required>
                </div>
                <div class="form-row">
                    <div class="field">
                        <label class="label" for="g-target">Target <small>(optional)</small></label>
                        <?= money_input('target_amount', '', 'id="g-target"') ?>
                    </div>
                    <div class="field">
                        <label class="label" for="g-date">Target date <small>(optional)</small></label>
                        <input class="input" type="date" id="g-date" name="target_date" min="<?= e(today()) ?>">
                    </div>
                </div>
                <div class="field">
                    <label class="label" for="g-kept">Kept in <small>(optional)</small></label>
                    <input class="input" id="g-kept" name="kept_in" maxlength="80" placeholder="e.g. Deposito, Reksa dana, piggy bank">
                </div>
                <div class="field"><span class="label">Icon</span><?= icon_picker('icon', GOAL_ICONS, 'pig-money') ?></div>
                <div class="field"><span class="label">Colour</span><?= color_picker('color', 'teal') ?></div>
                <div class="field">
                    <label class="label" for="g-note">Note <small>(optional)</small></label>
                    <input class="input" id="g-note" name="note" maxlength="255">
                </div>
            </div>
            <div class="modal__foot">
                <button type="button" class="btn btn-secondary" data-close>Cancel</button>
                <button type="submit" class="btn btn-primary"><?= icon('check') ?> Save</button>
            </div>
        </form>
    </div>
</div>

<div class="modal" id="entry-modal" role="dialog" aria-modal="true" aria-labelledby="entry-title" hidden>
    <div class="modal__dialog modal__dialog--sm">
        <form method="post" class="form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="entry">
            <input type="hidden" name="id" value="" data-clear>
            <div class="modal__head">
                <div>
                    <h2 class="modal__title" id="entry-title">Move money</h2>
                    <p class="modal__sub" data-text="goal_name"></p>
                </div>
                <button type="button" class="btn btn-ghost btn-icon btn-sm" data-close aria-label="Close"><?= icon('x') ?></button>
            </div>
            <div class="modal__body form">
                <div class="seg" role="radiogroup" aria-label="Direction">
                    <label class="seg--income"><input type="radio" name="type" value="deposit" checked><span><?= icon('arrow-down-left') ?> Deposit</span></label>
                    <label class="seg--expense"><input type="radio" name="type" value="withdraw"><span><?= icon('arrow-up-right') ?> Withdraw</span></label>
                </div>
                <div class="field">
                    <label class="label" for="e-amount">Amount</label>
                    <div class="input-money input-money--lg"><span>Rp</span><input class="input" id="e-amount" type="text" inputmode="numeric" name="amount" data-money required></div>
                </div>
                <div class="field">
                    <label class="label" for="e-acc">Account</label>
                    <select class="select" id="e-acc" name="account_id">
                        <?= account_options($accounts, null, null) ?>
                        <option value="">Outside Finote (cash already set aside)</option>
                    </select>
                    <span class="hint">Deposits leave this account; withdrawals go back into it. Not counted as spending.</span>
                </div>
                <div class="form-row">
                    <div class="field"><label class="label" for="e-date">Date</label><input class="input" type="date" id="e-date" name="date" value="<?= e(today()) ?>" data-default-today></div>
                    <div class="field"><label class="label" for="e-note">Note</label><input class="input" id="e-note" name="note" maxlength="255" placeholder="Optional"></div>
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
