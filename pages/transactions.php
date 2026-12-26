<?php
require __DIR__ . '/../app/bootstrap.php';
$user = require_login();
$uid = (int) $user['id'];

// ---------------------------------------------------------------------------
// POST: save / delete (also receives the quick-add form from every page)
// ---------------------------------------------------------------------------
if (is_post()) {
    verify_csrf();
    $action = input('action');

    if ($action === 'delete') {
        // (app/forms.php, app/finance.php)
        if (($plan = input_id('saving_id') ? 'saving' : (input_id('debt_entry_id') ? 'debt' : null))) {
            $why = save_money(fn () => delete_plan_entry($uid, $plan, input_id('saving_id') ?: input_id('debt_entry_id')), true);
            flash($why ? 'error' : 'success', $why ?? t('Entry deleted.'));
            redirect_back('pages/transactions.php');
        }
        $done = save_money(fn () => delete_money_entry($uid, input_id('id'), input_id('transfer_id')), true);
        match ($done) {
            'transfer'    => flash('success', t('Transfer deleted.')),
            'transaction' => flash('success', t('Transaction deleted.')),
            'fee'         => flash('error', t('This is a transfer fee. Edit or delete the transfer instead.')),
            default       => flash('error', t('That entry no longer exists.')),
        };
        redirect_back('pages/transactions.php');
    }

    if ($action === 'change') {   // render_plan_modal()
        $amount = parse_money(input('amount'));
        $accId = input_id('account_id');
        $date = (string) input('date');
        if (!$amount) {
            flash('error', money_error(input('amount')));
        } elseif (!valid_date($date)) {
            flash('error', t('Pick a valid date.'));
        } elseif ($accId && !owned('accounts', $accId, $uid)) {
            flash('error', t('Choose a valid account.'));
        } elseif ($accId && account_currency($uid, $accId) !== 'IDR') {
            flash('error', t('Savings and debts are in rupiah, so choose a rupiah account.'));
        } else {
            save_money(fn () => change_plan_entry($uid, input_id('saving_id') ? 'saving' : 'debt', input_id('saving_id') ?: input_id('debt_entry_id'),
                $amount, $accId ?: null, $date, mb_substr(trim((string) input('note')), 0, 255) ?: null));
            flash('success', t('Entry updated.'));
        }
        redirect_back('pages/transactions.php');
    }

    if ($action === 'save') {
        // The same checks and saving as for AI apps (app/finance.php). Amounts are in their account's currency.
        $cur = account_currency($uid, input_id('account_id'));
        $toCur = account_currency($uid, input_id('to_account_id'));
        $entry = check_money_entry($uid, [
            'kind' => input('kind'), 'amount' => parse_amount(input('amount'), $cur), 'amount_input' => input('amount'),
            'date' => input('date'), 'description' => (string) input('description'), 'account_id' => input_id('account_id'),
            'category_id' => input_id('category_id'), 'to_account_id' => input_id('to_account_id'),
            'fee' => parse_amount(input('fee'), $cur), 'fee_input' => input('fee'),
            'received' => parse_amount(input('received'), $toCur), 'received_input' => input('received'),
            'id' => input_id('id'), 'transfer_id' => input_id('transfer_id'),
        ]);
        if (isset($entry['error'])) {
            flash('error', $entry['error']);
            redirect_back('pages/transactions.php');
        }
        $saved = save_money(fn () => write_money_entry($uid, $entry));
        ['kind' => $kind, 'amount' => $amount, 'date' => $date, 'category_id' => $catId] = $entry;

        $label = ['expense' => 'Expense', 'income' => 'Income', 'transfer' => 'Transfer'][$kind];
        $msg = t($label . ' of {amount} ' . ($saved['updated'] ? 'updated.' : 'saved.'), ['amount' => cur_money($amount, $cur)]);
        if ($date > today()) {
            $msg .= ' ' . t('It is scheduled for {date}.', ['date' => fmt_date($date)]);
        }
        flash('success', $msg);

        if ($kind !== 'income' && ($short = scheduled_shortage($uid, $entry['account_id'], $date))) {
            flash('warning', t('So far {account} is {amount} short for that day.',
                ['account' => dn(owned('accounts', $entry['account_id'], $uid)['name']), 'amount' => cur_money($short, $cur)]));
        }
        // Budget warning right after spending
        if ($kind === 'expense' && ($alert = budget_alert($uid, $catId, $date))) {
            flash('warning', $alert);
        }
        redirect_back('pages/transactions.php');
    }
    redirect('pages/transactions.php');
}

// ---------------------------------------------------------------------------
// GET: list with filters
// ---------------------------------------------------------------------------
[$year, $month] = parse_ym(input('month'));
[$from, $to] = month_bounds($year, $month);
$type = input('type');
$type = in_array($type, ['income', 'expense', 'transfer', 'other'], true) ? $type : '';
$accountF = input_id('account');
$categoryF = input_id('category');
$search = mb_substr((string) input('q'), 0, 80);

$accounts = accounts_with_balance($uid, true);
$accountNames = array_column($accounts, 'name', 'id');
$cats = categories_for($uid);

[$ledger, $params] = ledger_sql($uid);
$sql = "SELECT l.*, a.name AS account_name, oa.name AS other_account_name
          FROM ($ledger) l
          JOIN accounts a ON a.id = l.account_id
          LEFT JOIN accounts oa ON oa.id = l.other_account_id
         WHERE l.kind <> 'transfer_in' AND l.date BETWEEN ? AND ?";
$params[] = $from;
$params[] = $to;
if ($type === 'income' || $type === 'expense') {
    $sql .= ' AND l.kind = ?';
    $params[] = $type;
} elseif ($type === 'transfer') {
    $sql .= " AND l.kind = 'transfer_out'";
} elseif ($type === 'other') {
    $sql .= " AND (l.src IN ('saving', 'debt') OR l.kind = 'adjustment')";
}
if ($accountF) {
    $sql .= ' AND (l.account_id = ? OR l.other_account_id = ?)';
    $params[] = $accountF;
    $params[] = $accountF;
}
if ($categoryF) {
    $sql .= ' AND l.category_id = ?';
    $params[] = $categoryF;
}
if ($search !== '') {
    // Finote's own names are stored in English: also find them by the name shown (e.g. "makan").
    $names = data_names_matching($search);
    $in = implode(', ', array_fill(0, count($names), '?'));
    $sql .= " AND (LOWER(l.title) LIKE ? ESCAPE '!' OR LOWER(l.category) LIKE ? ESCAPE '!'"
        . ($names ? " OR l.title IN ($in) OR l.category IN ($in)" : '') . ')';
    $params[] = like_param($search);
    $params[] = like_param($search);
    array_push($params, ...$names, ...$names);
}
$sql .= ' ORDER BY l.date DESC, l.created_at DESC, l.ref_id DESC LIMIT 600';
$list = rows($sql, $params);

// Transfer fees: map transfer -> fee and the set of fee transaction ids
$fees = [];
$feeTx = [];
$feeSql = account_currencies($uid)   // in the paying account's currency
    ? 'SELECT t.id, t.transfer_id, COALESCE(f.amount, t.amount) AS amount FROM transactions t LEFT JOIN foreign_amounts f ON f.transaction_id = t.id WHERE t.user_id = ? AND t.transfer_id IS NOT NULL'
    : 'SELECT id, transfer_id, amount FROM transactions WHERE user_id = ? AND transfer_id IS NOT NULL';
foreach (rows($feeSql, [$uid]) as $f) {
    $fees[(int) $f['transfer_id']] = (float) $f['amount'];
    $feeTx[(int) $f['id']] = (int) $f['transfer_id'];
}

// What the user wrote: for the edit form (a title falls back to the category's name) and the details of a savings or debt entry
$written = [];
foreach (rows("SELECT 'tx' AS src, id, description AS said FROM transactions WHERE user_id = ? AND date BETWEEN ? AND ? AND description <> ''
     UNION ALL SELECT 'saving', id, note FROM savings_entries WHERE user_id = ? AND date BETWEEN ? AND ? AND note <> ''
     UNION ALL SELECT 'debt', id, note FROM debt_entries WHERE user_id = ? AND date BETWEEN ? AND ? AND note <> ''",
    [$uid, $from, $to, $uid, $from, $to, $uid, $from, $to]) as $w) {
    $written[$w['src']][(int) $w['id']] = $w['said'];
}

$groups = [];
foreach ($list as $r) {
    $groups[$r['date']][] = $r;
}
$totals = period_totals($uid, $from, $to);
$perDay = daily_sums($uid, $from, $to);
$kept = [0.0];   // what is left over of the month, day after day until today
foreach ($perDay['income'] as $day => $in) {
    if ($day <= today()) {
        $kept[] = end($kept) + $in - $perDay['expense'][$day];
    }
}
$today = today();
$filtered = $type || $accountF || $categoryF || $search !== '';

page_start(t('Transactions'), 'transactions', [
    'subtitle' => t('Every rupiah in and out'),
    'actions'  => '<button type="button" class="btn btn-primary" data-open="tx-modal" data-title="' . te('New transaction') . '">' . icon('plus') . ' ' . te('New') . '</button>',
]);
?>
<div class="row-between wrap">
    <?= month_switcher($year, $month) ?>
    <span class="text-sm text-3"><?= e(tn(count($list), '{n} entry shown', '{n} entries shown')) ?><span class="hide-sm"> · <?= t('press {key} to add', ['key' => '<kbd class="badge badge-outline">N</kbd>']) ?></span></span>
</div>

<div class="grid grid-4">
    <div class="card stat">
        <span class="stat__label"><span class="icon-tile icon-tile--sm is-income"><?= icon('arrow-down-left') ?></span><?= te('Income') ?></span>
        <?= figure(e(money($totals['income'])), 'text-income') ?>
        <?= day_strip($perDay['income'], 'income') ?>
    </div>
    <div class="card stat">
        <span class="stat__label"><span class="icon-tile icon-tile--sm is-expense"><?= icon('arrow-up-right') ?></span><?= te('Spending') ?></span>
        <?= figure(e(money($totals['expense'])), 'text-expense') ?>
        <?= day_strip($perDay['expense'], 'expense') ?>
    </div>
    <div class="card stat">
        <span class="stat__label"><span class="icon-tile icon-tile--sm is-primary"><?= icon('scale') ?></span><?= te('Net') ?></span>
        <?= figure(amount_html($totals['net'], 'auto')) ?>
        <?php if ($line = spark_line($kept)): ?><span class="day-line"><?= $line ?></span><?php endif; ?>
    </div>
    <div class="card stat">
        <span class="stat__label"><span class="icon-tile icon-tile--sm is-warning"><?= icon('percentage') ?></span><?= te('Kept') ?></span>
        <?= figure($totals['savings_rate'] === null ? '-' : e(pct($totals['savings_rate']))) ?>
        <span class="stat__meta"><?= te('of income this month') ?></span>
        <?php if ($totals['savings_rate'] !== null): ?><span class="ring ring--share c-blue" style="--p:<?= number_format(max(0, min(100, $totals['savings_rate'])), 1, '.', '') ?>" aria-hidden="true"></span><?php endif; ?>
    </div>
</div>

<?php $chosen = count(array_filter([$type, $accountF, $categoryF])); ?>
<div class="card tx-filter">
    <form class="card__body toolbar" method="get" autocomplete="off">
        <input type="hidden" name="month" value="<?= e(ym($year, $month)) ?>">
        <div class="input-icon">
            <i class="ti ti-search"></i>
            <input class="input" type="search" name="q" value="<?= e($search) ?>" placeholder="<?= te('Search transactions') ?>" enterkeyhint="search">
        </div>
        <button type="button" class="btn btn-secondary toolbar__more<?= $chosen ? ' is-on' : '' ?>" data-toggle-filters aria-expanded="false"><?= icon('adjustments-horizontal') ?> <?= te('Filter') ?><?php if ($chosen): ?> <span class="count"><?= $chosen ?></span><?php endif; ?></button>
        <select class="select" name="type" data-autosubmit aria-label="<?= te('Type') ?>">
            <?= options(['' => t('All types'), 'expense' => t('Expenses'), 'income' => t('Income'), 'transfer' => t('Transfers'), 'other' => t('Savings, debts, adjustments')], $type, null,
                ['expense' => ['icon' => 'arrow-up-right', 'color' => 'pink'], 'income' => ['icon' => 'arrow-down-left', 'color' => 'green'], 'transfer' => ['icon' => 'arrows-exchange', 'color' => 'blue'],
                 'other' => ['icon' => 'pig-money', 'color' => 'teal']]) ?>
        </select>
        <select class="select" name="account" data-autosubmit aria-label="<?= te('Account') ?>">
            <?= options(array_map(fn($n) => dn((string) $n), $accountNames), $accountF ?: '', t('All accounts'),
                array_map(fn($a) => ['icon' => $a['type_icon'], 'color' => $a['color']], array_column($accounts, null, 'id'))) ?>
        </select>
        <select class="select" name="category" data-autosubmit aria-label="<?= te('Category') ?>">
            <option value=""><?= te('All categories') ?></option>
            <?php foreach (['expense' => t('Expenses'), 'income' => t('Income')] as $kind => $group): ?>
                <optgroup label="<?= e($group) ?>">
                    <?php foreach (array_filter($cats, fn($c) => $c['type'] === $kind) as $c): ?>
                        <option value="<?= (int) $c['id'] ?>"<?= option_look($c['icon'], $c['color']) ?><?= (int) $c['id'] === $categoryF ? ' selected' : '' ?>><?= e(dn($c['name'])) ?></option>
                    <?php endforeach; ?>
                </optgroup>
            <?php endforeach; ?>
        </select>
        <button class="btn btn-secondary" type="submit"><?= icon('filter') ?> <?= te('Apply') ?></button>
        <?php if ($filtered): ?><a class="btn btn-ghost" href="?month=<?= e(ym($year, $month)) ?>"><?= te('Clear') ?></a><?php endif; ?>
    </form>
</div>

<div class="card">
    <?php if (!$list): ?>
        <?= empty_state('receipt-off', t($filtered ? 'Nothing matches these filters' : 'No transactions this month'),
            $filtered ? t('Try another filter or clear the search.') : t('Add your first expense or income for {month}.', ['month' => month_name($month)]),
            '<button type="button" class="btn btn-primary" data-open="tx-modal" data-title="' . te('New transaction') . '">' . icon('plus') . ' ' . te('Add transaction') . '</button>') ?>
    <?php else: ?>
        <div class="list tx-list">
        <?php foreach ($groups as $date => $items):
            $dayNet = 0;
            foreach ($items as $r) {
                if (in_array($r['kind'], ['income', 'expense'], true)) {
                    $dayNet += (float) ($r['rp'] ?? $r['delta']);   // rupiah, whatever the account's currency
                }
            } ?>
            <div class="list-group" data-key="<?= e($date) ?>" data-date="<?= e(fmt_weekday_date($date)) ?>">
                <div class="list-group__head">
                    <span><?= e(fmt_day($date)) ?><?= $date > $today ? ' · ' . te('scheduled') : '' ?></span>
                    <span><?= $dayNet != 0 ? amount_html($dayNet, 'auto') : '' ?></span>
                </div>
                <?php foreach ($items as $r):
                    $id = (int) $r['ref_id'];
                    $delta = (float) $r['delta'];
                    $cur = account_currency($uid, (int) $r['account_id']);
                    $account = dn($r['account_name']);
                    $scheduled = $r['date'] > $today;
                    $isTransfer = $r['kind'] === 'transfer_out';
                    $isFee = $r['src'] === 'tx' && isset($feeTx[$id]);
                    $facts = ['kind' => $isFee ? t('Transfer fee') : ($isTransfer ? t('Transfer') : ledger_kind_label($r['kind'])), 'account' => $account];
                    $edit = null;      // what the form is filled with
                    $change = '';      // or the pencil of a savings or debt entry
                    $delete = 'id';    // the name its number is sent under; null: it can't go on its own
                    $more = null;      // [text, icon, address] of what it belongs to
                    if ($isTransfer) {
                        $to = dn($r['other_account_name'] ?? '?');
                        $tile = '<span class="icon-tile icon-tile--md is-primary">' . icon('arrows-exchange') . '</span>';
                        $meta = '<span>' . e($account . ' → ' . $to) . '</span>';
                        $amountHtml = amount_html(-$delta, 'transfer', false, $cur);
                        $facts = ['account' => '', 'from' => $account, 'to' => $to, 'fee' => isset($fees[$id]) ? cur_money($fees[$id], $cur) : ''] + $facts;
                        // the accounts first: they set the currency of the amounts after them (app.js)
                        $edit = ['transfer_id' => $id, 'kind' => 'transfer', 'account_id' => $r['account_id'],
                                 'to_account_id' => $r['other_account_id'], 'amount' => -$delta, 'received' => $r['other_amount'] ?? '', 'fee' => $fees[$id] ?? '', 'description' => $r['title'] === 'Transfer' ? '' : $r['title'], 'date' => $r['date']];
                        $delete = 'transfer_id';
                    } elseif ($r['src'] === 'tx') {
                        $isAdjustment = $r['kind'] === 'adjustment';
                        $category = $r['category'] !== null ? dn($r['category']) : t($isAdjustment ? 'Adjustment' : 'Uncategorized');
                        $tile = $isAdjustment ? '<span class="icon-tile icon-tile--md is-neutral">' . icon('adjustments') . '</span>' : icon_tile($r['icon'] ?: 'tag', $r['color'] ?: 'slate');
                        $meta = '<span>' . e($category) . '</span><span class="sep"></span><span>' . e($account) . '</span>' . ($isFee ? '<span class="sep"></span><span>' . te('transfer fee') . '</span>' : '');
                        $amountHtml = amount_html($delta, $isAdjustment ? 'neutral' : $r['kind'], true, $cur);
                        if ($isAdjustment) {
                            $more = [t('Open account'), 'wallet', url('pages/account-detail.php', ['id' => $r['account_id']])];
                        } else {
                            $facts['category'] = $category;
                        }
                        if ($isFee) {
                            $more = [t('Open the transfer'), 'arrows-exchange', entry_url(['src' => 'transfer', 'ref_id' => $feeTx[$id]] + $r)];
                            $delete = null;
                        } elseif (!$isAdjustment) {
                            $edit = ['id' => $id, 'kind' => $r['kind'], 'account_id' => $r['account_id'], 'amount' => abs($delta),
                                     'category_id' => $r['category_id'] ?? '', 'description' => (string) ($written['tx'][$id] ?? ''), 'date' => $r['date']];
                        }
                    } else {
                        $isGoal = $r['src'] === 'saving';
                        $tile = $isGoal ? icon_tile($r['icon'] ?: 'pig-money', $r['color'] ?: 'teal') : '<span class="icon-tile icon-tile--md is-warning">' . icon('file-invoice') . '</span>';
                        $meta = '<span>' . e($facts['kind']) . '</span><span class="sep"></span><span>' . e($account) . '</span>';
                        $amountHtml = amount_html($delta, 'neutral');
                        $facts['note'] = $written[$r['src']][$id] ?? '';
                        $more = $isGoal ? [t('Open goal'), $r['icon'] ?: 'pig-money', url('pages/savings.php', ['goal' => $r['goal_id']])]
                                        : [t('Open record'), 'file-invoice', url('pages/debt-detail.php', ['id' => $r['debt_id']])];
                        $change = plan_edit_button($r['src'], ['id' => $id, 'account_id' => $r['account_id'], 'amount' => abs($delta), 'date' => $r['date'], 'note' => $facts['note']],
                            $facts['kind'] . ' · ' . $r['title'], ' tabindex="-1"');
                        $delete = $isGoal ? 'saving_id' : (str_ends_with($r['kind'], '_principal') ? null : 'debt_entry_id');
                    }
                    $facts['added'] = fmt_date($r['created_at']) . ', ' . date('H:i', (int) strtotime($r['created_at'])); ?>
                    <div class="list-row<?= $scheduled ? ' is-scheduled' : '' ?>" id="<?= entry_id($r) ?>">
                        <button type="button" class="list-row__open" data-facts='<?= attr_json(array_filter($facts)) ?>' aria-label="<?= te('Details of {what}', ['what' => dn($r['title'])]) ?>"></button>
                        <?= $tile ?>
                        <div class="list-row__main">
                            <span class="list-row__title"><?= e(dn($r['title'])) ?></span>
                            <span class="list-row__meta"><?= $meta ?></span>
                        </div>
                        <div class="list-row__actions">
                            <?php if ($more): ?><a href="<?= e($more[2]) ?>" hidden><?= icon($more[1]) ?> <?= e($more[0]) ?></a><?php endif; ?>
                            <?php if ($edit): ?><button type="button" class="btn btn-ghost btn-icon btn-sm" tabindex="-1" data-open="tx-modal" data-title="<?= te($isTransfer ? 'Edit transfer' : 'Edit transaction') ?>" data-fill='<?= attr_json($edit) ?>' aria-label="<?= te('Edit') ?>"><?= icon('pencil') ?></button><?php endif; ?><?= $change ?>

                            <?php if ($delete): ?><button type="submit" class="btn btn-danger-ghost btn-icon btn-sm" tabindex="-1" form="entry-delete" name="<?= $delete ?>" value="<?= $id ?>" data-confirm="<?= te($isTransfer ? 'Delete this transfer? Balances will be recalculated.' : ($edit ? 'Delete this transaction? Balances will be recalculated.' : 'Delete this entry? The account balance will be recalculated.')) ?>" aria-label="<?= te('Delete') ?>"><?= icon('trash') ?></button><?php endif; ?>
                        </div>
                        <div class="list-row__end">
                            <?= $amountHtml ?><?= amount_note_html($uid, $r) ?>
                            <?php if ($scheduled): ?><?= badge(t('Scheduled'), 'neutral', 'clock') ?><?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>

<?php render_plan_modal($uid); ?>
<form method="post" id="entry-delete"><?= csrf_field() ?><input type="hidden" name="action" value="delete"></form>
<?php /* One entry in full. app.js fills it in from the row that was clicked; at the bottom come the row's own buttons. */ ?>
<div class="modal" id="entry-detail" role="dialog" aria-modal="true" aria-labelledby="entry-title" hidden>
    <div class="modal__dialog modal__dialog--sm detail">
        <button type="button" class="btn btn-ghost btn-icon btn-sm detail__close" data-close aria-label="<?= te('Close') ?>"><?= icon('x') ?></button>
        <div class="modal__body">
            <div>
                <span class="detail__tile"></span>
                <h2 class="detail__title" id="entry-title"></h2>
                <span class="stat__value detail__amount"></span>
                <span class="amount-note num"></span>
                <div class="detail__badges"><span class="badge" data-fact="kind"></span><span class="badge badge-neutral" data-when-scheduled><?= icon('clock') ?> <?= te('Scheduled') ?></span></div>
            </div>
            <dl class="figures">
                <?php foreach (['category' => 'Category', 'account' => 'Account', 'from' => 'From account', 'to' => 'To account', 'fee' => 'Transfer fee', 'date' => 'Date', 'note' => 'Note', 'added' => 'Written down'] as $fact => $label): ?>
                    <div data-fact="<?= $fact ?>"><dt><?= te($label) ?></dt><dd></dd></div>
                <?php endforeach; ?>
            </dl>
        </div>
        <div class="modal__foot"></div>
    </div>
</div>
<?php page_end(); ?>
