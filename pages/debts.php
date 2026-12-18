<?php
require __DIR__ . '/../app/bootstrap.php';
$user = require_login();
$uid = (int) $user['id'];

if (is_post()) {
    verify_csrf();
    $type = input('type') === 'receivable' ? 'receivable' : 'debt';
    $person = mb_substr(trim((string) input('person_name')), 0, 100);
    $amount = parse_money(input('amount'));
    $date = valid_date(input('date')) ? input('date') : today();
    $due = valid_date(input('due_date')) ? input('due_date') : null;
    $accId = input_id('account_id');
    $acc = $accId ? owned('accounts', $accId, $uid) : null;
    if ($person === '') {
        flash('error', 'Who is it with? Enter a name.');
    } elseif (!$amount) {
        flash('error', money_error(input('amount')));
    } elseif ($accId && !$acc) {
        flash('error', 'Choose a valid account.');
    } else {
        $newId = db_transaction(function () use ($uid, $type, $person, $amount, $date, $due, $acc, $accId) {
            $id = insert_id('INSERT INTO debts (user_id, type, person_name, description, due_date) VALUES (?, ?, ?, ?, ?)',
                [$uid, $type, $person, mb_substr((string) input('description'), 0, 255) ?: null, $due]);
            q("INSERT INTO debt_entries (debt_id, user_id, kind, amount, account_id, date) VALUES (?, ?, 'principal', ?, ?, ?)",
                [$id, $uid, $amount, $acc ? $accId : null, $date]);
            return $id;
        });
        flash('success', $type === 'debt' ? 'Saved: you owe ' . $person . ' ' . money($amount) . '.' : 'Saved: ' . $person . ' owes you ' . money($amount) . '.');
        redirect('pages/debt-detail.php', ['id' => $newId]);
    }
    redirect('pages/debts.php', ['tab' => $type]);
}

$tab = input('tab') === 'receivable' ? 'receivable' : 'debt';
$status = in_array(input('status'), ['active', 'settled', 'cancelled'], true) ? input('status') : 'active';
$list = debts_with_balance($uid, $tab, $status);
$totals = debt_totals($uid);
$counts = [];
foreach (rows('SELECT type, status, COUNT(*) n FROM debts WHERE user_id = ? GROUP BY type, status', [$uid]) as $r) {
    $counts[$r['type']][$r['status']] = (int) $r['n'];
}
$accounts = accounts_with_balance($uid);

page_start('Debts & receivables', 'debts', [
    'subtitle' => 'What you owe and what others owe you',
    'actions'  => '<button type="button" class="btn btn-primary" data-open="debt-modal" data-fill=\'' . attr_json(['type' => $tab]) . '\'>' . icon('plus') . ' New record</button>',
]);
?>
<div class="grid grid-3">
    <div class="card stat">
        <span class="stat__label"><span class="icon-tile icon-tile--sm is-expense"><?= icon('arrow-up-right') ?></span>I owe</span>
        <span class="stat__value text-expense"><?= e(money($totals['debt'])) ?></span>
        <span class="stat__meta"><?= $totals['debt_count'] ?> active debt<?= $totals['debt_count'] === 1 ? '' : 's' ?></span>
    </div>
    <div class="card stat">
        <span class="stat__label"><span class="icon-tile icon-tile--sm is-income"><?= icon('arrow-down-left') ?></span>Owed to me</span>
        <span class="stat__value text-income"><?= e(money($totals['receivable'])) ?></span>
        <span class="stat__meta"><?= $totals['receivable_count'] ?> active receivable<?= $totals['receivable_count'] === 1 ? '' : 's' ?></span>
    </div>
    <div class="card stat">
        <span class="stat__label"><span class="icon-tile icon-tile--sm <?= $totals['overdue'] ? 'is-expense' : 'is-neutral' ?>"><?= icon('alarm') ?></span>Overdue</span>
        <span class="stat__value"><?= $totals['overdue'] ?></span>
        <span class="stat__meta">Net position <?= amount_html($totals['receivable'] - $totals['debt'], 'auto') ?></span>
    </div>
</div>

<div class="row-between wrap">
    <nav class="tabs" aria-label="Type">
        <a class="tab<?= $tab === 'debt' ? ' is-active' : '' ?>" href="?tab=debt"><?= icon('arrow-up-right') ?> I owe <span class="count"><?= (int) ($counts['debt']['active'] ?? 0) ?></span></a>
        <a class="tab<?= $tab === 'receivable' ? ' is-active' : '' ?>" href="?tab=receivable"><?= icon('arrow-down-left') ?> Owed to me <span class="count"><?= (int) ($counts['receivable']['active'] ?? 0) ?></span></a>
    </nav>
    <nav class="tabs" aria-label="Status">
        <?php foreach (['active' => 'Active', 'settled' => 'Settled', 'cancelled' => 'Cancelled'] as $k => $label): ?>
            <a class="tab<?= $status === $k ? ' is-active' : '' ?>" href="?tab=<?= $tab ?>&status=<?= $k ?>"><?= e($label) ?></a>
        <?php endforeach; ?>
    </nav>
</div>

<div class="card">
    <?php if (!$list): ?>
        <?= empty_state($tab === 'debt' ? 'mood-smile' : 'users', $status === 'active' ? ($tab === 'debt' ? 'You don\'t owe anyone' : 'Nobody owes you money') : 'Nothing here',
            $status === 'active' ? 'Record a loan to track partial payments, due dates and what is left.' : '',
            $status === 'active' ? '<button type="button" class="btn btn-primary" data-open="debt-modal" data-fill=\'' . attr_json(['type' => $tab]) . '\'>' . icon('plus') . ' New record</button>' : '') ?>
    <?php else: ?>
        <div class="list">
            <?php foreach ($list as $d):
                $days = $d['days_to_due']; ?>
                <a class="list-row" href="<?= url('pages/debt-detail.php', ['id' => $d['id']]) ?>">
                    <span class="avatar" style="<?= $tab === 'receivable' ? 'background:linear-gradient(135deg,#7BD389,#2FA35A)' : '' ?>"><?= e(initials($d['person_name'])) ?></span>
                    <div class="list-row__main">
                        <span class="list-row__title"><?= e($d['person_name']) ?></span>
                        <span class="list-row__meta">
                            <?= e($d['description'] ?: ($tab === 'debt' ? 'Debt' : 'Receivable')) ?>
                            <?php if ($d['status'] === 'active' && $days !== null): ?>
                                <span class="sep"></span><span class="list-row__due"><?= $days < 0 ? '<span class="text-expense fw-700">' . abs($days) . ' days overdue</span>' : ($days === 0 ? '<span class="text-warning fw-700">Due today</span>' : 'Due in ' . $days . ' days') ?></span>
                            <?php endif; ?>
                        </span>
                        <div style="max-width:320px;margin-top:6px"><?= progress_bar($d['pct_paid'], $d['status'] === 'settled' ? 'done' : 'primary') ?></div>
                    </div>
                    <div class="list-row__end">
                        <span class="amount <?= $tab === 'debt' ? 'amount--expense' : 'amount--income' ?>"><?= e(money($d['remaining'])) ?></span>
                        <span class="text-xs text-3"><?= e(pct($d['pct_paid'])) ?> paid of <?= e(money_short($d['total'])) ?></span>
                    </div>
                </a>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>

<div class="modal" id="debt-modal" role="dialog" aria-modal="true" aria-labelledby="debt-title" hidden>
    <div class="modal__dialog">
        <form method="post" class="form">
            <?= csrf_field() ?>
            <div class="modal__head">
                <h2 class="modal__title" id="debt-title">New debt or receivable</h2>
                <button type="button" class="btn btn-ghost btn-icon btn-sm" data-close aria-label="Close"><?= icon('x') ?></button>
            </div>
            <div class="modal__body form">
                <div class="seg" role="radiogroup" aria-label="Type">
                    <label class="seg--expense"><input type="radio" name="type" value="debt" checked><span><?= icon('arrow-up-right') ?> I borrowed</span></label>
                    <label class="seg--income"><input type="radio" name="type" value="receivable"><span><?= icon('arrow-down-left') ?> I lent</span></label>
                </div>
                <div class="form-row">
                    <div class="field"><label class="label" for="d-person">Person</label><input class="input" id="d-person" name="person_name" maxlength="100" placeholder="e.g. Budi" required></div>
                    <div class="field"><label class="label" for="d-amount">Amount</label><?= money_input('amount', '', 'id="d-amount" required') ?></div>
                </div>
                <div class="field"><label class="label" for="d-desc">What for <small>(optional)</small></label><input class="input" id="d-desc" name="description" maxlength="255" placeholder="e.g. Concert ticket"></div>
                <div class="form-row">
                    <div class="field"><label class="label" for="d-date">Date</label><input class="input" type="date" id="d-date" name="date" value="<?= e(today()) ?>" data-default-today></div>
                    <div class="field"><label class="label" for="d-due">Due date <small>(optional)</small></label><input class="input" type="date" id="d-due" name="due_date"></div>
                </div>
                <div class="field">
                    <label class="label" for="d-acc">Account</label>
                    <select class="select" id="d-acc" name="account_id">
                        <?= account_options($accounts, null, null) ?>
                        <option value="">No account (not cash, e.g. paid for something)</option>
                    </select>
                    <span class="hint">Borrowed money goes into this account; lent money leaves it. It is never counted as income or spending.</span>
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
