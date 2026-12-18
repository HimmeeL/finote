<?php
require __DIR__ . '/../app/bootstrap.php';
$user = require_login();
$uid = (int) $user['id'];
$id = input_id('id');
$d = debt_with_balance($uid, $id);
if (!$d) {
    flash('error', 'That record does not exist.');
    redirect('pages/debts.php');
}
$isDebt = $d['type'] === 'debt';

if (is_post()) {
    verify_csrf();
    $action = input('action');
    if ($action === 'entry') {
        $kind = input('kind') === 'addition' ? 'addition' : 'payment';
        $amount = parse_money(input('amount'));
        $date = valid_date(input('date')) ? input('date') : today();
        $accId = input_id('account_id');
        $acc = $accId ? owned('accounts', $accId, $uid) : null;
        if ($d['status'] !== 'active') {
            flash('error', 'Only an active record can get new entries. Reactivate it first.');
        } elseif (!$amount) {
            flash('error', money_error(input('amount')));
        } elseif ($accId && !$acc) {
            flash('error', 'Choose a valid account.');
        } elseif ($kind === 'payment' && $amount > $d['remaining']) {
            flash('error', 'Only ' . money($d['remaining']) . ' is left. Enter that amount or less.');
        } else {
            q('INSERT INTO debt_entries (debt_id, user_id, kind, amount, account_id, note, date) VALUES (?, ?, ?, ?, ?, ?, ?)',
                [$id, $uid, $kind, $amount, $acc ? $accId : null, mb_substr((string) input('note'), 0, 255) ?: null, $date]);
            refresh_debt_status($uid, $id);
            $after = debt_with_balance($uid, $id);
            flash('success', $after['status'] === 'settled' ? 'All settled! 🎉' : money($amount) . ' recorded. ' . money($after['remaining']) . ' left.');
        }
    } elseif ($action === 'delete_entry') {
        $en = owned('debt_entries', input_id('entry_id'), $uid);
        if ($en && (int) $en['debt_id'] === $id) {
            if ($en['kind'] === 'principal' && (int) scalar("SELECT COUNT(*) FROM debt_entries WHERE debt_id = ? AND user_id = ? AND kind = 'principal'", [$id, $uid]) <= 1) {
                flash('error', 'The original amount cannot be deleted. Delete the whole record instead.');
            } elseif ($en['kind'] !== 'payment' && $d['total'] - (float) $en['amount'] < $d['paid']) {
                flash('error', 'More than that has already been paid. Delete the payment first.');
            } else {
                q('DELETE FROM debt_entries WHERE id = ? AND user_id = ?', [$en['id'], $uid]);
                refresh_debt_status($uid, $id);
                flash('success', 'Entry deleted.');
            }
        }
    } elseif ($action === 'edit') {
        $person = mb_substr(trim((string) input('person_name')), 0, 100);
        if ($person === '') {
            flash('error', 'Enter a name.');
        } else {
            q('UPDATE debts SET person_name = ?, description = ?, due_date = ? WHERE id = ? AND user_id = ?',
                [$person, mb_substr((string) input('description'), 0, 255) ?: null, valid_date(input('due_date')) ? input('due_date') : null, $id, $uid]);
            flash('success', 'Details updated.');
        }
    } elseif ($action === 'cancel') {
        $to = $d['status'] === 'cancelled' ? 'active' : 'cancelled';
        q('UPDATE debts SET status = ? WHERE id = ? AND user_id = ?', [$to, $id, $uid]);
        if ($to === 'active') {
            refresh_debt_status($uid, $id);
        }
        flash('success', $to === 'cancelled' ? 'Marked as cancelled (forgiven). It no longer counts as outstanding.' : 'Record is active again.');
    } elseif ($action === 'delete') {
        q('DELETE FROM debts WHERE id = ? AND user_id = ?', [$id, $uid]);
        flash('success', 'Record deleted. Account balances were recalculated.');
        redirect('pages/debts.php', ['tab' => $d['type']]);
    }
    redirect('pages/debt-detail.php', ['id' => $id]);
}

$entries = rows('SELECT e.*, a.name AS account_name FROM debt_entries e LEFT JOIN accounts a ON a.id = e.account_id AND a.user_id = e.user_id
                  WHERE e.debt_id = ? AND e.user_id = ? ORDER BY e.date DESC, e.id DESC', [$id, $uid]);
$accounts = accounts_with_balance($uid);
$days = $d['days_to_due'];
$statusBadge = $d['status'] === 'settled' ? badge('Settled', 'income', 'check') : ($d['status'] === 'cancelled' ? badge('Cancelled', 'neutral') : ($d['overdue'] ? badge(abs($days) . ' days overdue', 'expense', 'alarm') : badge('Active', 'primary')));

page_start($d['person_name'], 'debts', [
    'subtitle' => $isDebt ? 'Money you owe' : 'Money owed to you',
    'actions'  => '<a class="btn btn-secondary" href="' . url('pages/debts.php', ['tab' => $d['type']]) . '">' . icon('arrow-left') . ' Back</a>',
]);
?>
<section class="card card-hero">
    <div class="hero-grid">
        <div class="stack-sm">
            <div class="row wrap"><span class="badge badge-glass"><?= icon($isDebt ? 'arrow-up-right' : 'arrow-down-left') ?> <?= $isDebt ? 'You owe' : 'Owes you' ?></span><?= $statusBadge ?></div>
            <div class="stat__value stat__value--lg num"><?= e(money($d['remaining'])) ?></div>
            <p class="text-2"><?= e($d['description'] ?: 'No description') ?> · <?= e(money($d['paid'])) ?> of <?= e(money($d['total'])) ?> paid</p>
            <?= progress_bar($d['pct_paid'], 'primary') ?>
        </div>
        <div class="hero-split">
            <div><span>Started</span><strong><?= e(fmt_date($d['start_date'])) ?></strong></div>
            <div><span>Due</span><strong><?= e($d['due_date'] ? fmt_date($d['due_date']) : 'No date') ?></strong></div>
            <div><span>Last payment</span><strong><?= e($d['last_payment'] ? fmt_date($d['last_payment']) : '-') ?></strong></div>
            <div><span>Paid</span><strong><?= e(pct($d['pct_paid'])) ?></strong></div>
        </div>
    </div>
</section>

<div class="row wrap detail-actions">
    <?php if ($d['status'] === 'active'): ?>
        <button type="button" class="btn btn-primary" data-open="entry-modal" data-fill='<?= attr_json(['kind' => 'payment', 'amount' => $d['remaining']]) ?>'><?= icon('cash') ?> <?= $isDebt ? 'Record a repayment' : 'Record money received' ?></button>
        <button type="button" class="btn btn-secondary" data-open="entry-modal" data-fill='<?= attr_json(['kind' => 'addition']) ?>'><?= icon('plus') ?> <?= $isDebt ? 'Borrowed more' : 'Lent more' ?></button>
    <?php endif; ?>
    <button type="button" class="btn btn-ghost" data-open="edit-modal" data-fill='<?= attr_json(['person_name' => $d['person_name'], 'description' => $d['description'] ?? '', 'due_date' => $d['due_date'] ?? '']) ?>'><?= icon('pencil') ?> Edit details</button>
    <?php if ($d['status'] !== 'settled'): ?>
        <form method="post" class="inline-form" data-confirm="<?= $d['status'] === 'cancelled' ? 'Make this record active again?' : 'Mark as cancelled? Use this when the rest is forgiven.' ?>" data-confirm-label="Confirm" data-confirm-tone="primary">
            <?= csrf_field() ?><input type="hidden" name="action" value="cancel">
            <button class="btn btn-ghost" type="submit"><?= icon($d['status'] === 'cancelled' ? 'restore' : 'ban') ?> <?= $d['status'] === 'cancelled' ? 'Reactivate' : 'Cancel / forgive' ?></button>
        </form>
    <?php endif; ?>
    <form method="post" class="inline-form" data-confirm="Delete this whole record and all its entries?">
        <?= csrf_field() ?><input type="hidden" name="action" value="delete">
        <button class="btn btn-danger-ghost" type="submit"><?= icon('trash') ?> Delete</button>
    </form>
</div>

<div class="card">
    <div class="card__head"><h2 class="card__title"><?= icon('history') ?> History</h2></div>
    <div class="card__body--flush">
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Date</th><th>Entry</th><th class="hide-sm">Account</th><th class="hide-sm">Note</th><th class="num">Amount</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($entries as $en):
                    $label = ['principal' => $isDebt ? 'Borrowed' : 'Lent', 'addition' => $isDebt ? 'Borrowed more' : 'Lent more', 'payment' => $isDebt ? 'Repaid' : 'Received'][$en['kind']]; ?>
                    <tr>
                        <td class="text-2"><?= e(fmt_date($en['date'])) ?></td>
                        <td><?= badge($label, $en['kind'] === 'payment' ? 'income' : 'warning') ?></td>
                        <td class="hide-sm"><?= e($en['account_name'] ?? '-') ?></td>
                        <td class="text-2 hide-sm"><?= e($en['note'] ?? '') ?></td>
                        <td class="num fw-700"><?= e(($en['kind'] === 'payment' ? '-' : '+') . money($en['amount'])) ?></td>
                        <td class="num">
                            <form method="post" class="inline-form" data-confirm="Delete this entry?">
                                <?= csrf_field() ?><input type="hidden" name="action" value="delete_entry"><input type="hidden" name="entry_id" value="<?= (int) $en['id'] ?>">
                                <button class="btn btn-danger-ghost btn-icon btn-sm" type="submit" aria-label="Delete"><?= icon('trash') ?></button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<div class="modal" id="entry-modal" role="dialog" aria-modal="true" aria-labelledby="entry-title" hidden>
    <div class="modal__dialog modal__dialog--sm">
        <form method="post" class="form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="entry">
            <div class="modal__head">
                <div><h2 class="modal__title" id="entry-title">New entry</h2><p class="modal__sub"><?= e(money($d['remaining'])) ?> left</p></div>
                <button type="button" class="btn btn-ghost btn-icon btn-sm" data-close aria-label="Close"><?= icon('x') ?></button>
            </div>
            <div class="modal__body form">
                <div class="seg" role="radiogroup">
                    <label class="seg--income"><input type="radio" name="kind" value="payment" checked><span><?= $isDebt ? 'Repayment' : 'Received' ?></span></label>
                    <label class="seg--expense"><input type="radio" name="kind" value="addition"><span><?= $isDebt ? 'Borrowed more' : 'Lent more' ?></span></label>
                </div>
                <div class="field"><label class="label" for="en-amount">Amount</label>
                    <div class="input-money input-money--lg"><span>Rp</span><input class="input" id="en-amount" type="text" inputmode="numeric" name="amount" data-money required></div></div>
                <div class="field"><label class="label" for="en-acc">Account</label>
                    <select class="select" id="en-acc" name="account_id"><?= account_options($accounts, null, null) ?><option value="">No account</option></select></div>
                <div class="form-row">
                    <div class="field"><label class="label" for="en-date">Date</label><input class="input" type="date" id="en-date" name="date" value="<?= e(today()) ?>" data-default-today></div>
                    <div class="field"><label class="label" for="en-note">Note</label><input class="input" id="en-note" name="note" maxlength="255" placeholder="Optional"></div>
                </div>
            </div>
            <div class="modal__foot">
                <button type="button" class="btn btn-secondary" data-close>Cancel</button>
                <button type="submit" class="btn btn-primary"><?= icon('check') ?> Save</button>
            </div>
        </form>
    </div>
</div>

<div class="modal" id="edit-modal" role="dialog" aria-modal="true" aria-labelledby="edit-title" hidden>
    <div class="modal__dialog modal__dialog--sm">
        <form method="post" class="form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="edit">
            <div class="modal__head">
                <h2 class="modal__title" id="edit-title">Edit details</h2>
                <button type="button" class="btn btn-ghost btn-icon btn-sm" data-close aria-label="Close"><?= icon('x') ?></button>
            </div>
            <div class="modal__body form">
                <div class="field"><label class="label" for="ed-person">Person</label><input class="input" id="ed-person" name="person_name" maxlength="100" required></div>
                <div class="field"><label class="label" for="ed-desc">Description</label><input class="input" id="ed-desc" name="description" maxlength="255"></div>
                <div class="field"><label class="label" for="ed-due">Due date</label><input class="input" type="date" id="ed-due" name="due_date"></div>
            </div>
            <div class="modal__foot">
                <button type="button" class="btn btn-secondary" data-close>Cancel</button>
                <button type="submit" class="btn btn-primary">Save</button>
            </div>
        </form>
    </div>
</div>
<?php page_end(); ?>
