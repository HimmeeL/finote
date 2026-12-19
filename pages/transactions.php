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
        $id = input_id('id');
        $tid = input_id('transfer_id');
        if ($tid && owned('transfers', $tid, $uid)) {
            q('DELETE FROM transfers WHERE id = ? AND user_id = ?', [$tid, $uid]); // fee row cascades
            flash('success', t('Transfer deleted.'));
        } elseif ($id && ($tx = owned('transactions', $id, $uid))) {
            if ($tx['transfer_id']) {
                flash('error', t('This is a transfer fee. Edit or delete the transfer instead.'));
            } else {
                q('DELETE FROM transactions WHERE id = ? AND user_id = ?', [$id, $uid]);
                flash('success', t('Transaction deleted.'));
            }
        } else {
            flash('error', t('That entry no longer exists.'));
        }
        redirect_back('pages/transactions.php');
    }

    if ($action === 'save') {
        $kind = input('kind');
        $amount = parse_money(input('amount'));
        $date = input('date');
        $desc = mb_substr((string) input('description'), 0, 255);
        $accountId = input_id('account_id');
        $id = input_id('id');
        $tid = input_id('transfer_id');
        $err = null;

        if (!in_array($kind, ['expense', 'income', 'transfer'], true)) {
            $err = t('Choose expense, income or transfer.');
        } elseif (!$amount || $amount <= 0) {
            $err = money_error(input('amount'));
        } elseif (!valid_date($date)) {
            $err = t('Pick a valid date.');
        } elseif (!owned('accounts', $accountId, $uid)) {
            $err = t('Choose an account.');
        }

        $catId = null;
        $toId = 0;
        $fee = 0;
        if (!$err && $kind === 'transfer') {
            $toId = input_id('to_account_id');
            $fee = parse_money(input('fee'));
            if ($fee === null && trim((string) input('fee')) !== '') {
                $err = money_error(input('fee'), 'a fee');
            } elseif (($fee ?? 0) >= $amount) {
                $err = t('The fee must be smaller than the amount transferred.');
            } elseif (!owned('accounts', $toId, $uid)) {
                $err = t('Choose the account the money goes to.');
            } elseif ($toId === $accountId) {
                $err = t('Pick two different accounts for a transfer.');
            }
        } elseif (!$err) {
            $catId = input_id('category_id') ?: null;
            if ($catId) {
                $cat = owned('categories', $catId, $uid);
                if (!$cat || $cat['type'] !== $kind) {
                    $err = t('That category does not match the type.');
                }
            }
        }
        // The record being edited must be ours
        if (!$err && $id) {
            $old = owned('transactions', $id, $uid);
            if (!$old || $old['transfer_id'] || $old['type'] === 'adjustment') {
                $err = t('That transaction cannot be edited here.');
            }
        }
        if (!$err && $tid && !owned('transfers', $tid, $uid)) {
            $err = t('That transfer no longer exists.');
        }
        if ($err) {
            flash('error', $err);
            redirect_back('pages/transactions.php');
        }

        db_transaction(function () use ($uid, $kind, $amount, $date, $desc, $accountId, $catId, $toId, $fee, $id, $tid) {
            if ($kind === 'transfer') {
                if ($id) {
                    q('DELETE FROM transactions WHERE id = ? AND user_id = ?', [$id, $uid]);
                }
                if ($tid) {
                    q('UPDATE transfers SET from_account_id = ?, to_account_id = ?, amount = ?, description = ?, date = ? WHERE id = ? AND user_id = ?',
                        [$accountId, $toId, $amount, $desc ?: null, $date, $tid, $uid]);
                    q('DELETE FROM transactions WHERE transfer_id = ? AND user_id = ?', [$tid, $uid]);
                } else {
                    $tid = insert_id('INSERT INTO transfers (user_id, from_account_id, to_account_id, amount, description, date) VALUES (?, ?, ?, ?, ?, ?)',
                        [$uid, $accountId, $toId, $amount, $desc ?: null, $date]);
                }
                if (($fee ?? 0) > 0) {
                    q("INSERT INTO transactions (user_id, account_id, category_id, transfer_id, type, amount, description, date) VALUES (?, ?, ?, ?, 'expense', ?, 'Transfer fee', ?)",
                        [$uid, $accountId, system_category($uid), $tid, $fee, $date]);
                }
                return;
            }
            if ($tid) {
                q('DELETE FROM transfers WHERE id = ? AND user_id = ?', [$tid, $uid]);
            }
            if ($id) {
                q('UPDATE transactions SET account_id = ?, category_id = ?, type = ?, amount = ?, description = ?, date = ? WHERE id = ? AND user_id = ?',
                    [$accountId, $catId, $kind, $amount, $desc ?: null, $date, $id, $uid]);
            } else {
                q('INSERT INTO transactions (user_id, account_id, category_id, type, amount, description, date) VALUES (?, ?, ?, ?, ?, ?, ?)',
                    [$uid, $accountId, $catId, $kind, $amount, $desc ?: null, $date]);
            }
        });

        $label = ['expense' => 'Expense', 'income' => 'Income', 'transfer' => 'Transfer'][$kind];
        $msg = t($label . ' of {amount} ' . (($id || $tid) ? 'updated.' : 'saved.'), ['amount' => money($amount)]);
        if ($date > today()) {
            $msg .= ' ' . t('It is scheduled for {date}.', ['date' => fmt_date($date)]);
        }
        flash('success', $msg);

        // Budget warning right after spending
        if ($kind === 'expense' && $catId) {
            [$y, $m] = [(int) date('Y', strtotime($date)), (int) date('n', strtotime($date))];
            foreach (budget_status($uid, $y, $m) as $b) {
                if ((int) $b['category_id'] === $catId && $b['state'] !== 'ok') {
                    flash('warning', $b['state'] === 'over'
                        ? t('{category} budget is over by {amount}.', ['category' => dn($b['name']), 'amount' => money(-$b['remaining'])])
                        : t('{category} budget is {pct} used. {amount} left.', ['category' => dn($b['name']), 'pct' => pct($b['pct']), 'amount' => money($b['remaining'])]));
                }
            }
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
foreach (rows('SELECT id, transfer_id, amount FROM transactions WHERE user_id = ? AND transfer_id IS NOT NULL', [$uid]) as $f) {
    $fees[(int) $f['transfer_id']] = (float) $f['amount'];
    $feeTx[(int) $f['id']] = (int) $f['transfer_id'];
}

$groups = [];
foreach ($list as $r) {
    $groups[$r['date']][] = $r;
}
$totals = period_totals($uid, $from, $to);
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
        <span class="stat__value text-income"><?= e(money($totals['income'])) ?></span>
    </div>
    <div class="card stat">
        <span class="stat__label"><span class="icon-tile icon-tile--sm is-expense"><?= icon('arrow-up-right') ?></span><?= te('Spending') ?></span>
        <span class="stat__value text-expense"><?= e(money($totals['expense'])) ?></span>
    </div>
    <div class="card stat">
        <span class="stat__label"><span class="icon-tile icon-tile--sm is-primary"><?= icon('scale') ?></span><?= te('Net') ?></span>
        <span class="stat__value"><?= amount_html($totals['net'], 'auto') ?></span>
    </div>
    <div class="card stat">
        <span class="stat__label"><span class="icon-tile icon-tile--sm is-warning"><?= icon('percentage') ?></span><?= te('Kept') ?></span>
        <span class="stat__value"><?= $totals['savings_rate'] === null ? '-' : e(pct($totals['savings_rate'])) ?></span>
        <span class="stat__meta"><?= te('of income this month') ?></span>
    </div>
</div>

<div class="card">
    <form class="card__body toolbar" method="get">
        <input type="hidden" name="month" value="<?= e(ym($year, $month)) ?>">
        <div class="input-icon">
            <i class="ti ti-search"></i>
            <input class="input" type="search" name="q" value="<?= e($search) ?>" placeholder="<?= te('Search note or category') ?>">
        </div>
        <select class="select" name="type" data-autosubmit aria-label="<?= te('Type') ?>">
            <?= options(['' => t('All types'), 'expense' => t('Expenses'), 'income' => t('Income'), 'transfer' => t('Transfers'), 'other' => t('Savings, debts, adjustments')], $type) ?>
        </select>
        <select class="select" name="account" data-autosubmit aria-label="<?= te('Account') ?>">
            <?= options(array_map(fn($n) => dn((string) $n), $accountNames), $accountF ?: '', t('All accounts')) ?>
        </select>
        <select class="select" name="category" data-autosubmit aria-label="<?= te('Category') ?>">
            <option value=""><?= te('All categories') ?></option>
            <?php foreach ($cats as $c): ?>
                <option value="<?= (int) $c['id'] ?>"<?= (int) $c['id'] === $categoryF ? ' selected' : '' ?>><?= e(dn($c['name'])) ?> (<?= te($c['type'] === 'income' ? 'income' : 'expense') ?>)</option>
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
        <div class="list">
        <?php foreach ($groups as $date => $items):
            $dayNet = 0;
            foreach ($items as $r) {
                if (in_array($r['kind'], ['income', 'expense'], true)) {
                    $dayNet += (float) $r['delta'];
                }
            } ?>
            <div class="list-group">
                <div class="list-group__head">
                    <span><?= e(fmt_day($date)) ?><?= $date > $today ? ' · ' . te('scheduled') : '' ?></span>
                    <span><?= $dayNet != 0 ? amount_html($dayNet, 'auto') : '' ?></span>
                </div>
                <?php foreach ($items as $r):
                    $delta = (float) $r['delta'];
                    $scheduled = $r['date'] > $today;
                    $isTransfer = $r['kind'] === 'transfer_out';
                    $isFee = $r['src'] === 'tx' && isset($feeTx[(int) $r['ref_id']]);
                    $fill = null;
                    $deleteFields = null;
                    if ($isTransfer) {
                        $fill = ['transfer_id' => $r['ref_id'], 'kind' => 'transfer', 'amount' => -$delta, 'account_id' => $r['account_id'],
                                 'to_account_id' => $r['other_account_id'], 'fee' => $fees[(int) $r['ref_id']] ?? '', 'description' => $r['title'] === 'Transfer' ? '' : $r['title'], 'date' => $r['date']];
                        $deleteFields = ['transfer_id' => $r['ref_id']];
                    } elseif ($r['src'] === 'tx' && in_array($r['kind'], ['income', 'expense'], true) && !$isFee) {
                        $desc = (string) scalar('SELECT description FROM transactions WHERE id = ?', [$r['ref_id']]);
                        $fill = ['id' => $r['ref_id'], 'kind' => $r['kind'], 'amount' => abs($delta), 'account_id' => $r['account_id'],
                                 'category_id' => $r['category_id'] ?? '', 'description' => $desc, 'date' => $r['date']];
                        $deleteFields = ['id' => $r['ref_id']];
                    }
                    if ($isTransfer) {
                        $tile = '<span class="icon-tile icon-tile--md is-primary">' . icon('arrows-exchange') . '</span>';
                        $meta = e(dn($r['account_name']) . ' → ' . dn($r['other_account_name'] ?? '?'));
                        $amountHtml = amount_html(-$delta, 'transfer', false);
                    } elseif ($r['src'] === 'tx') {
                        $tile = $r['kind'] === 'adjustment' ? '<span class="icon-tile icon-tile--md is-neutral">' . icon('adjustments') . '</span>'
                            : icon_tile($r['icon'] ?: 'tag', $r['color'] ?: 'slate');
                        $meta = e($r['category'] !== null ? dn($r['category']) : t($r['kind'] === 'adjustment' ? 'Adjustment' : 'Uncategorized')) . '<span class="sep"></span>' . e(dn($r['account_name']));
                        $amountHtml = amount_html($delta, $r['kind'] === 'adjustment' ? 'neutral' : $r['kind']);
                    } else {
                        $tile = $r['src'] === 'saving' ? icon_tile($r['icon'] ?: 'pig-money', $r['color'] ?: 'teal') : '<span class="icon-tile icon-tile--md is-warning">' . icon('file-invoice') . '</span>';
                        $meta = e(ledger_kind_label($r['kind'])) . '<span class="sep"></span>' . e(dn($r['account_name']));
                        $amountHtml = amount_html($delta, 'neutral');
                    } ?>
                    <div class="list-row<?= $scheduled ? ' is-scheduled' : '' ?>">
                        <?= $tile ?>
                        <div class="list-row__main">
                            <span class="list-row__title"><?= e(dn($r['title'])) ?></span>
                            <span class="list-row__meta"><?= $meta ?><?= $isFee ? '<span class="sep"></span>' . te('transfer fee') : '' ?></span>
                        </div>
                        <div class="list-row__actions">
                            <?php if ($fill): ?>
                                <button type="button" class="btn btn-ghost btn-icon btn-sm" data-open="tx-modal" data-title="<?= te($isTransfer ? 'Edit transfer' : 'Edit transaction') ?>" data-fill='<?= attr_json($fill) ?>' aria-label="<?= te('Edit') ?>"><?= icon('pencil') ?></button>
                                <form method="post" class="inline-form" data-confirm="<?= te($isTransfer ? 'Delete this transfer? Balances will be recalculated.' : 'Delete this transaction? Balances will be recalculated.') ?>">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="delete">
                                    <?php foreach ($deleteFields as $k => $v): ?><input type="hidden" name="<?= e($k) ?>" value="<?= (int) $v ?>"><?php endforeach; ?>
                                    <button type="submit" class="btn btn-danger-ghost btn-icon btn-sm" aria-label="<?= te('Delete') ?>"><?= icon('trash') ?></button>
                                </form>
                            <?php elseif ($r['src'] === 'saving'): ?>
                                <a class="btn btn-ghost btn-sm" href="<?= url('pages/savings.php', ['goal' => $r['goal_id']]) ?>"><?= te('Open goal') ?></a>
                            <?php elseif ($r['src'] === 'debt'): ?>
                                <a class="btn btn-ghost btn-sm" href="<?= url('pages/debt-detail.php', ['id' => $r['debt_id']]) ?>"><?= te('Open') ?></a>
                            <?php endif; ?>
                        </div>
                        <div class="list-row__end">
                            <?= $amountHtml ?>
                            <?php if ($scheduled): ?><?= badge(t('Scheduled'), 'neutral', 'clock') ?><?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>
<?php page_end(); ?>
