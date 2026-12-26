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
        flash('error', t('Who is it with? Enter a name.'));
    } elseif (!$amount) {
        flash('error', money_error(input('amount')));
    } elseif ($accId && !$acc) {
        flash('error', t('Choose a valid account.'));
    } elseif ($accId && account_currency($uid, $accId) !== 'IDR') {
        flash('error', t('Savings and debts are in rupiah, so choose a rupiah account.'));
    } else {
        $newId = save_money(function () use ($uid, $type, $person, $amount, $date, $due, $acc, $accId) {
            $id = insert_id('INSERT INTO debts (user_id, type, person_name, description, due_date) VALUES (?, ?, ?, ?, ?)',
                [$uid, $type, $person, mb_substr((string) input('description'), 0, 255) ?: null, $due]);
            q("INSERT INTO debt_entries (debt_id, user_id, kind, amount, account_id, date) VALUES (?, ?, 'principal', ?, ?, ?)",
                [$id, $uid, $amount, $acc ? $accId : null, $date]);
            return $id;
        });
        flash('success', t($type === 'debt' ? 'Saved: you owe {name} {amount}.' : 'Saved: {name} owes you {amount}.', ['name' => $person, 'amount' => money($amount)]));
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
$accounts = rupiah_accounts(accounts_with_balance($uid));   // debts are in rupiah

page_start(t('Debts & receivables'), 'debts', [
    'subtitle' => t('What you owe and what others owe you'),
    'actions'  => '<button type="button" class="btn btn-primary" data-open="debt-modal" data-fill=\'' . attr_json(['type' => $tab]) . '\'>' . icon('plus') . ' ' . te('New record') . '</button>',
]);
?>
<div class="grid grid-3">
    <div class="card stat">
        <span class="stat__label"><span class="icon-tile icon-tile--sm is-expense"><?= icon('arrow-up-right') ?></span><?= te('I owe') ?></span>
        <?= figure(e(money($totals['debt'])), 'text-expense') ?>
        <span class="stat__meta"><?= e(tn($totals['debt_count'], '{n} active debt', '{n} active debts')) ?></span>
    </div>
    <div class="card stat">
        <span class="stat__label"><span class="icon-tile icon-tile--sm is-income"><?= icon('arrow-down-left') ?></span><?= te('Owed to me') ?></span>
        <?= figure(e(money($totals['receivable'])), 'text-income') ?>
        <span class="stat__meta"><?= e(tn($totals['receivable_count'], '{n} active receivable', '{n} active receivables')) ?></span>
    </div>
    <div class="card stat">
        <span class="stat__label"><span class="icon-tile icon-tile--sm <?= $totals['overdue'] ? 'is-expense' : 'is-neutral' ?>"><?= icon('alarm') ?></span><?= te('Overdue') ?></span>
        <?= figure($totals['overdue']) ?>
        <span class="stat__meta"><?= te('Net position') ?> <?= amount_html($totals['receivable'] - $totals['debt'], 'auto') ?></span>
    </div>
</div>

<div class="row-between wrap">
    <nav class="tabs" aria-label="<?= te('Type') ?>">
        <a class="tab<?= $tab === 'debt' ? ' is-active' : '' ?>" href="?tab=debt"><?= icon('arrow-up-right') ?> <?= te('I owe') ?> <span class="count"><?= (int) ($counts['debt']['active'] ?? 0) ?></span></a>
        <a class="tab<?= $tab === 'receivable' ? ' is-active' : '' ?>" href="?tab=receivable"><?= icon('arrow-down-left') ?> <?= te('Owed to me') ?> <span class="count"><?= (int) ($counts['receivable']['active'] ?? 0) ?></span></a>
    </nav>
    <nav class="tabs" aria-label="<?= te('Status') ?>">
        <?php foreach (['active' => t('Active'), 'settled' => t('Settled'), 'cancelled' => t('Cancelled')] as $k => $label): ?>
            <a class="tab<?= $status === $k ? ' is-active' : '' ?>" href="?tab=<?= $tab ?>&status=<?= $k ?>"><?= e($label) ?></a>
        <?php endforeach; ?>
    </nav>
</div>

<?php if (!$list): ?>
<div class="card">
    <?= empty_state($tab === 'debt' ? 'mood-smile' : 'users', t($status === 'active' ? ($tab === 'debt' ? 'You don\'t owe anyone' : 'Nobody owes you money') : 'Nothing here'),
        $status === 'active' ? t('Record a loan to track partial payments, due dates and what is left.') : '',
        $status === 'active' ? '<button type="button" class="btn btn-primary" data-open="debt-modal" data-fill=\'' . attr_json(['type' => $tab]) . '\'>' . icon('plus') . ' ' . te('New record') . '</button>' : '') ?>
</div>
<?php else: ?>
<div class="cards-box"><div class="cards">
    <?php foreach ($list as $d):
        $days = $d['days_to_due'];
        $due = $d['status'] === 'active' && $days !== null; ?>
        <article class="card acc-card acc-card--link c-<?= $d['overdue'] ? 'rose' : ($tab === 'debt' ? 'pink' : 'green') ?><?= $d['status'] === 'cancelled' ? ' is-archived' : '' ?>" data-key="d<?= (int) $d['id'] ?>">
            <div class="row">
                <div class="ring ring--sm" style="--p:<?= number_format($d['pct_paid'], 1, '.', '') ?>" aria-hidden="true"><strong><?= e(initials($d['person_name'])) ?></strong></div>
                <div class="grow">
                    <a class="acc-card__open fw-800 text-lg two-lines" href="<?= url('pages/debt-detail.php', ['id' => $d['id']]) ?>"><?= e($d['person_name']) ?></a>
                    <span class="text-xs text-3 two-lines"><?= e($d['description'] ?: t($tab === 'debt' ? 'Debt' : 'Receivable')) ?></span>
                </div>
                <?= $due ? date_tile($d['due_date'], $days < 0 ? 'expense' : ($days <= 7 ? 'warning' : 'income')) : '' ?>
            </div>
            <div class="acc-card__main">
                <div class="acc-card__balance num"<?= figure_ems(money($d['remaining'])) ?>><?= small_rp(e(money($d['remaining']))) ?></div>
                <span class="text-sm text-3"><?= te('{pct} paid of {total}', ['pct' => pct($d['pct_paid']), 'total' => money_short($d['total'])]) ?></span>
            </div>
            <?php if ($due): ?>
                <div class="text-sm"><?= $days < 0 ? '<span class="text-expense fw-700">' . e(tn(abs($days), '{n} day overdue', '{n} days overdue')) . '</span>' : ($days === 0 ? '<span class="text-warning fw-700">' . te('Due today') . '</span>' : e(tn($days, 'Due in {n} day', 'Due in {n} days'))) ?></div>
            <?php elseif ($d['status'] === 'active'): ?>
                <div class="text-sm text-3"><?= te('No deadline') ?></div>
            <?php endif; ?>
        </article>
    <?php endforeach; ?>
    <?= $status === 'active' ? add_card(t('New record'), t('Record a loan to track partial payments, due dates and what is left.'), 'debt-modal', ['type' => $tab]) : '' ?>
</div></div>
<?php endif; ?>

<div class="modal" id="debt-modal" role="dialog" aria-modal="true" aria-labelledby="debt-title" hidden>
    <div class="modal__dialog">
        <form method="post" class="form" autocomplete="off">
            <?= csrf_field() ?>
            <div class="modal__head">
                <h2 class="modal__title" id="debt-title"><?= te('New debt or receivable') ?></h2>
                <button type="button" class="btn btn-ghost btn-icon btn-sm" data-close aria-label="<?= te('Close') ?>"><?= icon('x') ?></button>
            </div>
            <div class="modal__body form">
                <div class="seg" role="radiogroup" aria-label="<?= te('Type') ?>">
                    <label class="seg--expense"><input type="radio" name="type" value="debt" checked><span><?= icon('arrow-up-right') ?> <?= te('I borrowed') ?></span></label>
                    <label class="seg--income"><input type="radio" name="type" value="receivable"><span><?= icon('arrow-down-left') ?> <?= te('I lent') ?></span></label>
                </div>
                <div class="form-row">
                    <div class="field"><label class="label" for="d-person"><?= te('Person') ?></label><input class="input" id="d-person" name="person_name" maxlength="100" placeholder="<?= te('e.g. Budi') ?>" required></div>
                    <div class="field"><label class="label" for="d-amount"><?= te('Amount') ?></label><?= money_input('amount', '', 'id="d-amount" required') ?></div>
                </div>
                <div class="field"><label class="label" for="d-desc"><?= te('What for') ?> <small><?= te('(optional)') ?></small></label><input class="input" id="d-desc" name="description" maxlength="255" placeholder="<?= te('e.g. Concert ticket') ?>"></div>
                <div class="form-row">
                    <div class="field"><label class="label" for="d-date"><?= te('Date') ?></label><input class="input" type="date" id="d-date" name="date" value="<?= e(today()) ?>" data-default-today></div>
                    <div class="field"><label class="label" for="d-due"><?= te('Due date') ?> <small><?= te('(optional)') ?></small></label><input class="input" type="date" id="d-due" name="due_date"></div>
                </div>
                <div class="field">
                    <label class="label" for="d-acc"><?= te('Account') ?></label>
                    <select class="select" id="d-acc" name="account_id">
                        <?= account_options($accounts, null, null) ?>
                        <option value=""><?= te('No account (not cash, e.g. paid for something)') ?></option>
                    </select>
                    <span class="hint"><?= te('Borrowed money goes into this account; lent money leaves it. It is never counted as income or spending.') ?></span>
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
