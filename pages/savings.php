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
            flash('error', t('Give the goal a name.'));
        } elseif ($target === null && trim((string) input('target_amount')) !== '') {
            flash('error', money_error(input('target_amount'), 'a target'));
        } elseif ($id && !$goal) {
            flash('error', t('That goal no longer exists.'));
        } elseif ($goal) {
            save_once(function () use ($fields, $id, $uid): void {
                q('UPDATE savings_goals SET name = ?, target_amount = ?, target_date = ?, kept_in = ?, icon = ?, color = ?, note = ? WHERE id = ? AND user_id = ?',
                    array_merge($fields, [$id, $uid]));
                refresh_goal_status($uid, $id);
            });
            flash('success', t('Goal updated.'));
        } else {
            save_once(fn () => q('INSERT INTO savings_goals (name, target_amount, target_date, kept_in, icon, color, note, user_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                array_merge($fields, [$uid])));
            flash('success', t('Goal "{name}" created. Time to make the first deposit!', ['name' => $name]));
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
            flash('error', t('Choose a valid account.'));
        } elseif ($accId && account_currency($uid, $accId) !== 'IDR') {
            flash('error', t('Savings and debts are in rupiah, so choose a rupiah account.'));
        } elseif ($type === 'withdraw' && $amount > $spare) {
            flash('error', t('This goal can only spare {amount} on that date.', ['amount' => money($spare)]));
        } elseif ($type === 'deposit' && $acc && $amount > account_balance($uid, $accId, $date)) {
            flash('error', t('{account} only has {amount} on that date.', ['account' => dn($acc['name']), 'amount' => money(account_balance($uid, $accId, $date))]));
        } else {
            save_once(function () use ($id, $uid, $acc, $accId, $type, $amount, $date): void {
                q('INSERT INTO savings_entries (goal_id, user_id, account_id, type, amount, note, date) VALUES (?, ?, ?, ?, ?, ?, ?)',
                    [$id, $uid, $acc ? $accId : null, $type, $amount, mb_substr((string) input('note'), 0, 255) ?: null, $date]);
                refresh_goal_status($uid, $id);
            });
            $g = goals_with_progress($uid);
            $g = array_values(array_filter($g, fn($x) => (int) $x['id'] === $id))[0] ?? null;
            if ($g && $g['status'] === 'completed' && $type === 'deposit') {
                flash('success', t('🎉 Goal reached! "{name}" is fully funded.', ['name' => $g['name']]));
            } else {
                flash('success', t($type === 'deposit' ? '{amount} added to {goal}.' : '{amount} taken from {goal}.', ['amount' => money($amount), 'goal' => $goal['name']]));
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
            flash('error', t('Part of this deposit was already withdrawn. Delete the withdrawal first.'));
            $back = ['goal' => $en['goal_id']];
        } elseif ($en) {
            save_once(function () use ($eid, $uid, $en): void {
                q('DELETE FROM savings_entries WHERE id = ? AND user_id = ?', [$eid, $uid]);
                refresh_goal_status($uid, (int) $en['goal_id']);
            });
            flash('success', t('Entry deleted.'));
            $back = ['goal' => $en['goal_id']];
        }
    } elseif ($action === 'archive' && $goal) {
        $to = $goal['status'] === 'archived' ? 'active' : 'archived';
        save_once(function () use ($to, $id, $uid): void {
            q('UPDATE savings_goals SET status = ? WHERE id = ? AND user_id = ?', [$to, $id, $uid]);
            if ($to === 'active') {
                refresh_goal_status($uid, $id);
            }
        });
        flash('success', t($to === 'archived' ? 'Goal archived.' : 'Goal restored.'));
    } elseif ($action === 'delete' && $goal) {
        $saved = goal_balances($uid)[$id] ?? 0;
        if ($saved > 0) {
            flash('error', t('Withdraw the {amount} in this goal before deleting it, or archive it instead.', ['amount' => money($saved)]));
        } else {
            save_once(fn () => q('DELETE FROM savings_goals WHERE id = ? AND user_id = ?', [$id, $uid]));
            flash('success', t('Goal deleted.'));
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
$accounts = rupiah_accounts(accounts_with_balance($uid));   // goals are in rupiah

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

page_start(t('Savings goals'), 'savings', [
    'subtitle' => t('Money put aside for the things that matter'),
    'actions'  => '<button type="button" class="btn btn-primary" data-open="goal-modal" data-title="' . te('New goal') . '" data-fill=\'' . attr_json(['icon' => 'pig-money', 'color' => 'teal']) . '\'>' . icon('plus') . ' ' . te('New goal') . '</button>',
]);
?>
<div class="grid grid-3">
    <div class="card card-hero stat">
        <span class="stat__label"><?= icon('pig-money') ?> <?= te('Total saved') ?></span>
        <?= figure(e(money($totalSaved)), 'stat__value--lg') ?>
        <span class="stat__meta"><?= e(tn(count($goals), 'across {n} goal', 'across {n} goals')) ?></span>
    </div>
    <div class="card stat">
        <span class="stat__label"><span class="icon-tile icon-tile--sm is-primary"><?= icon('target') ?></span><?= te('Active targets') ?></span>
        <?= figure(e(money($totalTarget))) ?>
        <span class="stat__meta"><?= e(tn(count($activeGoals), '{n} active goal', '{n} active goals')) ?></span>
    </div>
    <div class="card stat">
        <span class="stat__label"><span class="icon-tile icon-tile--sm is-warning"><?= icon('calendar-repeat') ?></span><?= te('Needed each month') ?></span>
        <?= figure(e(money($monthlyNeed))) ?>
        <span class="stat__meta"><?= te('to hit every dated goal on time') ?></span>
    </div>
</div>

<?php if ($focus): ?>
    <div class="card c-<?= e(palette_key($focus['color'])) ?>">
        <div class="card__head">
            <div class="row">
                <?= icon_tile($focus['icon'], $focus['color'], 'lg') ?>
                <div>
                    <h2 class="card__title" style="font-size:1.125rem"><?= e($focus['name']) ?></h2>
                    <p class="card__sub"><?= $focus['target'] ? te('{saved} of {target}', ['saved' => money($focus['saved']), 'target' => money($focus['target'])]) : e(money($focus['saved'])) ?><?= $focus['kept_in'] ? ' · ' . te('kept in {place}', ['place' => $focus['kept_in']]) : '' ?></p>
                </div>
            </div>
            <div class="row wrap goal-focus__actions">
                <button type="button" class="btn btn-income btn-sm" data-open="entry-modal" data-fill='<?= attr_json(['id' => $focus['id'], 'type' => 'deposit', 'goal_name' => $focus['name']]) ?>'><?= icon('plus') ?> <?= te('Deposit') ?></button>
                <button type="button" class="btn btn-secondary btn-sm" data-open="entry-modal" data-fill='<?= attr_json(['id' => $focus['id'], 'type' => 'withdraw', 'goal_name' => $focus['name']]) ?>'><?= icon('minus') ?> <?= te('Withdraw') ?></button>
                <a class="btn btn-ghost btn-sm" href="<?= url('pages/savings.php') ?>"><?= icon('x') ?> <?= te('Close') ?></a>
            </div>
        </div>
        <div class="card__body--flush">
            <?php if (!$entries): ?>
                <?= empty_state('coins', t('No deposits yet'), t('Add the first amount to this goal.')) ?>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="table">
                        <thead><tr><th><?= te('Date') ?></th><th><?= te('Type') ?></th><th class="hide-sm"><?= te('Account') ?></th><th class="hide-sm"><?= te('Note') ?></th><th class="num"><?= te('Amount') ?></th><th></th></tr></thead>
                        <tbody>
                        <?php foreach ($entries as $en): ?>
                            <tr>
                                <td class="text-2"><?= e(fmt_date($en['date'])) ?></td>
                                <td><?= $en['type'] === 'deposit' ? badge(t('Deposit'), 'income', 'arrow-down-left') : badge(t('Withdraw'), 'expense', 'arrow-up-right') ?></td>
                                <td class="hide-sm"><?= e($en['account_name'] !== null ? dn($en['account_name']) : t('Outside Finote')) ?></td>
                                <td class="text-2 hide-sm"><?= e($en['note'] ?? '') ?></td>
                                <td class="num"><?= amount_html($en['type'] === 'deposit' ? $en['amount'] : -$en['amount'], 'auto') ?></td>
                                <td class="num">
                                    <form method="post" class="inline-form" data-confirm="<?= te('Delete this entry? The account balance will be recalculated.') ?>">
                                        <?= csrf_field() ?><input type="hidden" name="action" value="delete_entry"><input type="hidden" name="entry_id" value="<?= (int) $en['id'] ?>">
                                        <button class="btn btn-danger-ghost btn-icon btn-sm" type="submit" aria-label="<?= te('Delete') ?>"><?= icon('trash') ?></button>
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
    <nav class="tabs" aria-label="<?= te('Goal status') ?>">
        <?php foreach (['active' => t('Active'), 'completed' => t('Reached'), 'archived' => t('Archived')] as $k => $label): ?>
            <a class="tab<?= $tab === $k ? ' is-active' : '' ?>" href="?tab=<?= $k ?>"><?= e($label) ?> <span class="count"><?= (int) ($counts[$k] ?? 0) ?></span></a>
        <?php endforeach; ?>
    </nav>
</div>

<?php if (!$shown): ?>
    <div class="card"><?= empty_state($tab === 'completed' ? 'trophy' : 'target', t($tab === 'active' ? 'No active goals' : ($tab === 'completed' ? 'No goals reached yet' : 'Nothing archived')),
        $tab === 'active' ? t('What are you saving for? A laptop, a trip, an emergency fund?') : '',
        $tab === 'active' ? '<button type="button" class="btn btn-primary" data-open="goal-modal" data-title="' . te('New goal') . '">' . icon('plus') . ' ' . te('New goal') . '</button>' : '') ?></div>
<?php endif; ?>

<div class="cards-box"><div class="cards">
    <?php foreach ($shown as $g):
        $fill = ['id' => $g['id'], 'name' => $g['name'], 'target_amount' => $g['target'] ?? '', 'target_date' => $g['target_date'] ?? '',
                 'kept_in' => $g['kept_in'] ?? '', 'icon' => $g['icon'], 'color' => palette_key($g['color']), 'note' => $g['note'] ?? '']; ?>
        <article class="card acc-card acc-card--link c-<?= e(palette_key($g['color'])) ?>">
            <div class="row">
                <?php if ($g['pct'] !== null): ?>
                    <div class="ring ring--sm" style="--p:<?= number_format($g['pct'], 1, '.', '') ?>"><div><strong><?= (int) round($g['pct']) ?>%</strong></div></div>
                <?php else: ?>
                    <?= icon_tile($g['icon'], $g['color'], 'lg') ?>
                <?php endif; ?>
                <div class="grow">
                    <a class="acc-card__open fw-800 text-lg two-lines" href="?goal=<?= (int) $g['id'] ?>"><?= icon($g['icon']) ?> <?= e($g['name']) ?></a>
                    <span class="text-xs text-3"><?= $g['target_date'] ? te('Target {date}', ['date' => fmt_date($g['target_date'])]) : te('No deadline') ?><?= $g['kept_in'] ? ' · ' . e($g['kept_in']) : '' ?></span>
                </div>
                <div class="dropdown">
                    <button type="button" class="btn btn-ghost btn-icon btn-sm" data-dropdown aria-label="<?= te('More options') ?>"><?= icon('dots-vertical') ?></button>
                    <div class="dropdown__menu">
                        <a class="dropdown__item" href="?goal=<?= (int) $g['id'] ?>"><?= icon('history') ?> <?= te('History') ?></a>
                        <button type="button" class="dropdown__item" data-open="goal-modal" data-title="<?= te('Edit goal') ?>" data-fill='<?= attr_json($fill) ?>'><?= icon('pencil') ?> <?= te('Edit') ?></button>
                        <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="archive"><input type="hidden" name="id" value="<?= (int) $g['id'] ?>">
                            <button type="submit" class="dropdown__item"><?= icon($g['status'] === 'archived' ? 'archive-off' : 'archive') ?> <?= te($g['status'] === 'archived' ? 'Restore' : 'Archive') ?></button></form>
                        <form method="post" data-confirm="<?= te('Delete the goal {name}?', ['name' => $g['name']]) ?>"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int) $g['id'] ?>">
                            <button type="submit" class="dropdown__item is-danger"><?= icon('trash') ?> <?= te('Delete') ?></button></form>
                    </div>
                </div>
            </div>
            <div>
                <div class="acc-card__balance num"<?= figure_ems(money($g['saved'])) ?>><?= small_rp(e(money($g['saved']))) ?></div>
                <span class="text-sm text-3"><?= $g['target'] ? te('of {target} · {remaining} to go', ['target' => money($g['target']), 'remaining' => money($g['remaining'])]) : te('Open-ended savings') ?></span>
            </div>
            <?php if ($g['pct'] !== null): ?><?= progress_bar($g['pct'], $g['status'] === 'completed' ? 'done' : 'color') ?><?php endif; ?>
            <?php if ($g['status'] === 'completed'): ?>
                <div class="callout callout--income"><?= icon('trophy') ?><span><?= $g['completed_at'] ? te('Goal reached on {date}. Well done!', ['date' => fmt_date($g['completed_at'])]) : te('Goal reached. Well done!') ?></span></div>
            <?php elseif ($g['overdue']): ?>
                <div class="callout callout--expense"><?= icon('alert-circle') ?><span><?= te('The target date has passed. Extend it or add a final deposit.') ?></span></div>
            <?php elseif ($g['monthly_needed']): ?>
                <div class="callout"><?= icon('calendar-repeat') ?><span><?= t('Put aside {amount} a month for {months}.', ['amount' => '<strong>' . e(money($g['monthly_needed'])) . '</strong>', 'months' => e(tn((int) $g['months_left'], '{n} month', '{n} months'))]) ?></span></div>
            <?php endif; ?>
            <?php if ($g['status'] !== 'archived'): ?>
                <div class="row">
                    <button type="button" class="btn btn-income btn-sm grow" data-open="entry-modal" data-fill='<?= attr_json(['id' => $g['id'], 'type' => 'deposit', 'goal_name' => $g['name']]) ?>'><?= icon('plus') ?> <?= te('Deposit') ?></button>
                    <button type="button" class="btn btn-secondary btn-sm grow" data-open="entry-modal" data-fill='<?= attr_json(['id' => $g['id'], 'type' => 'withdraw', 'goal_name' => $g['name']]) ?>'><?= icon('minus') ?> <?= te('Withdraw') ?></button>
                </div>
            <?php endif; ?>
        </article>
    <?php endforeach; ?>
    <?= $shown && $tab === 'active' ? add_card(t('New goal'), t('What will you save for next?'), 'goal-modal') : '' ?>
</div></div>

<div class="modal" id="goal-modal" role="dialog" aria-modal="true" aria-labelledby="goal-title" hidden>
    <div class="modal__dialog">
        <form method="post" class="form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="id" value="" data-clear>
            <div class="modal__head">
                <h2 class="modal__title" id="goal-title" data-modal-title><?= te('New goal') ?></h2>
                <button type="button" class="btn btn-ghost btn-icon btn-sm" data-close aria-label="<?= te('Close') ?>"><?= icon('x') ?></button>
            </div>
            <div class="modal__body form">
                <div class="field">
                    <label class="label" for="g-name"><?= te('Name') ?></label>
                    <input class="input" id="g-name" name="name" maxlength="80" placeholder="<?= te('e.g. New laptop') ?>" required>
                </div>
                <div class="form-row">
                    <div class="field">
                        <label class="label" for="g-target"><?= te('Target') ?> <small><?= te('(optional)') ?></small></label>
                        <?= money_input('target_amount', '', 'id="g-target"') ?>
                    </div>
                    <div class="field">
                        <label class="label" for="g-date"><?= te('Target date') ?> <small><?= te('(optional)') ?></small></label>
                        <input class="input" type="date" id="g-date" name="target_date" min="<?= e(today()) ?>">
                    </div>
                </div>
                <div class="field">
                    <label class="label" for="g-kept"><?= te('Kept in') ?> <small><?= te('(optional)') ?></small></label>
                    <input class="input" id="g-kept" name="kept_in" maxlength="80" placeholder="<?= te('e.g. Deposito, Reksa dana, piggy bank') ?>">
                </div>
                <div class="field"><span class="label"><?= te('Icon') ?></span><?= icon_picker('icon', GOAL_ICONS, 'pig-money') ?></div>
                <div class="field"><span class="label"><?= te('Colour') ?></span><?= color_picker('color', 'teal') ?></div>
                <div class="field">
                    <label class="label" for="g-note"><?= te('Note') ?> <small><?= te('(optional)') ?></small></label>
                    <input class="input" id="g-note" name="note" maxlength="255">
                </div>
            </div>
            <div class="modal__foot">
                <button type="button" class="btn btn-secondary" data-close><?= te('Cancel') ?></button>
                <button type="submit" class="btn btn-primary"><?= icon('check') ?> <?= te('Save') ?></button>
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
                    <h2 class="modal__title" id="entry-title"><?= te('Move money') ?></h2>
                    <p class="modal__sub" data-text="goal_name"></p>
                </div>
                <button type="button" class="btn btn-ghost btn-icon btn-sm" data-close aria-label="<?= te('Close') ?>"><?= icon('x') ?></button>
            </div>
            <div class="modal__body form">
                <div class="seg" role="radiogroup" aria-label="<?= te('Direction') ?>">
                    <label class="seg--income"><input type="radio" name="type" value="deposit" checked><span><?= icon('arrow-down-left') ?> <?= te('Deposit') ?></span></label>
                    <label class="seg--expense"><input type="radio" name="type" value="withdraw"><span><?= icon('arrow-up-right') ?> <?= te('Withdraw') ?></span></label>
                </div>
                <div class="field">
                    <label class="label" for="e-amount"><?= te('Amount') ?></label>
                    <div class="input-money input-money--lg"><span>Rp</span><input class="input" id="e-amount" type="text" inputmode="numeric" name="amount" data-money required></div>
                </div>
                <div class="field">
                    <label class="label" for="e-acc"><?= te('Account') ?></label>
                    <select class="select" id="e-acc" name="account_id">
                        <?= account_options($accounts, null, null) ?>
                        <option value=""><?= te('Outside Finote (cash already set aside)') ?></option>
                    </select>
                    <span class="hint"><?= te('Deposits leave this account; withdrawals go back into it. Not counted as spending.') ?></span>
                </div>
                <div class="form-row">
                    <div class="field"><label class="label" for="e-date"><?= te('Date') ?></label><input class="input" type="date" id="e-date" name="date" value="<?= e(today()) ?>" data-default-today></div>
                    <div class="field"><label class="label" for="e-note"><?= te('Note') ?></label><input class="input" id="e-note" name="note" maxlength="255" placeholder="<?= te('Optional') ?>"></div>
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
