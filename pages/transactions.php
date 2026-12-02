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
        $id = (int) input('id');
        $tid = (int) input('transfer_id');
        if ($tid && owned('transfers', $tid, $uid)) {
            q('DELETE FROM transfers WHERE id = ? AND user_id = ?', [$tid, $uid]); // fee row cascades
            flash('success', 'Transfer deleted.');
        } elseif ($id && ($tx = owned('transactions', $id, $uid))) {
            if ($tx['transfer_id']) {
                flash('error', 'This is a transfer fee. Edit or delete the transfer instead.');
            } else {
                q('DELETE FROM transactions WHERE id = ? AND user_id = ?', [$id, $uid]);
                flash('success', 'Transaction deleted.');
            }
        } else {
            flash('error', 'That entry no longer exists.');
        }
        redirect_back('pages/transactions.php');
    }

    if ($action === 'save') {
        $kind = input('kind');
        $amount = parse_money(input('amount'));
        $date = input('date');
        $desc = mb_substr((string) input('description'), 0, 255);
        $accountId = (int) input('account_id');
        $id = (int) input('id');
        $tid = (int) input('transfer_id');
        $err = null;

        if (!in_array($kind, ['expense', 'income', 'transfer'], true)) {
            $err = 'Choose expense, income or transfer.';
        } elseif (!$amount || $amount <= 0) {
            $err = money_error(input('amount'));
        } elseif (!valid_date($date)) {
            $err = 'Pick a valid date.';
        } elseif (!owned('accounts', $accountId, $uid)) {
            $err = 'Choose an account.';
        }

        $catId = null;
        $toId = 0;
        $fee = 0;
        if (!$err && $kind === 'transfer') {
            $toId = (int) input('to_account_id');
            $fee = parse_money(input('fee'));
            if ($fee === null && trim((string) input('fee')) !== '') {
                $err = money_error(input('fee'), 'a fee');
            } elseif (($fee ?? 0) >= $amount) {
                $err = 'The fee must be smaller than the amount transferred.';
            } elseif (!owned('accounts', $toId, $uid)) {
                $err = 'Choose the account the money goes to.';
            } elseif ($toId === $accountId) {
                $err = 'Pick two different accounts for a transfer.';
            }
        } elseif (!$err) {
            $catId = (int) input('category_id') ?: null;
            if ($catId) {
                $cat = owned('categories', $catId, $uid);
                if (!$cat || $cat['type'] !== $kind) {
                    $err = 'That category does not match the type.';
                }
            }
        }
        // The record being edited must be ours
        if (!$err && $id) {
            $old = owned('transactions', $id, $uid);
            if (!$old || $old['transfer_id'] || $old['type'] === 'adjustment') {
                $err = 'That transaction cannot be edited here.';
            }
        }
        if (!$err && $tid && !owned('transfers', $tid, $uid)) {
            $err = 'That transfer no longer exists.';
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
        $msg = $label . ' of ' . money($amount) . (($id || $tid) ? ' updated.' : ' saved.');
        if ($date > today()) {
            $msg .= ' It is scheduled for ' . fmt_date($date) . '.';
        }
        flash('success', $msg);

        // Budget warning right after spending
        if ($kind === 'expense' && $catId) {
            [$y, $m] = [(int) date('Y', strtotime($date)), (int) date('n', strtotime($date))];
            foreach (budget_status($uid, $y, $m) as $b) {
                if ((int) $b['category_id'] === $catId && $b['state'] !== 'ok') {
                    flash('warning', $b['state'] === 'over'
                        ? $b['name'] . ' budget is over by ' . money(-$b['remaining']) . '.'
                        : $b['name'] . ' budget is ' . pct($b['pct']) . ' used. ' . money($b['remaining']) . ' left.');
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
$accountF = (int) input('account');
$categoryF = (int) input('category');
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
    $sql .= " AND (LOWER(l.title) LIKE ? ESCAPE '!' OR LOWER(l.category) LIKE ? ESCAPE '!')";
    $params[] = like_param($search);
    $params[] = like_param($search);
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

$exportUrl = url('api/export.php', ['month' => ym($year, $month)]);
page_start('Transactions', 'transactions', [
    'subtitle' => 'Every rupiah in and out',
    'actions'  => '<a class="btn btn-secondary" href="' . e($exportUrl) . '">' . icon('download') . ' Export CSV</a>'
        . '<button type="button" class="btn btn-primary" data-open="tx-modal" data-title="New transaction">' . icon('plus') . ' New</button>',
]);
?>
<div class="row-between wrap">
    <?= month_switcher($year, $month) ?>
    <span class="text-sm text-3"><?= count($list) ?> entr<?= count($list) === 1 ? 'y' : 'ies' ?> shown<span class="hide-sm"> · press <kbd class="badge badge-outline">N</kbd> to add</span></span>
</div>

<div class="grid grid-4">
    <div class="card stat">
        <span class="stat__label"><span class="icon-tile icon-tile--sm is-income"><?= icon('arrow-down-left') ?></span>Income</span>
        <span class="stat__value text-income"><?= e(money($totals['income'])) ?></span>
    </div>
    <div class="card stat">
        <span class="stat__label"><span class="icon-tile icon-tile--sm is-expense"><?= icon('arrow-up-right') ?></span>Spending</span>
        <span class="stat__value text-expense"><?= e(money($totals['expense'])) ?></span>
    </div>
    <div class="card stat">
        <span class="stat__label"><span class="icon-tile icon-tile--sm is-primary"><?= icon('scale') ?></span>Net</span>
        <span class="stat__value"><?= amount_html($totals['net'], 'auto') ?></span>
    </div>
    <div class="card stat">
        <span class="stat__label"><span class="icon-tile icon-tile--sm is-warning"><?= icon('percentage') ?></span>Kept</span>
        <span class="stat__value"><?= $totals['savings_rate'] === null ? '-' : e(pct($totals['savings_rate'])) ?></span>
        <span class="stat__meta">of income this month</span>
    </div>
</div>

<div class="card">
    <form class="card__body toolbar" method="get">
        <input type="hidden" name="month" value="<?= e(ym($year, $month)) ?>">
        <div class="input-icon">
            <i class="ti ti-search"></i>
            <input class="input" type="search" name="q" value="<?= e($search) ?>" placeholder="Search note or category">
        </div>
        <select class="select" name="type" data-autosubmit aria-label="Type">
            <?= options(['' => 'All types', 'expense' => 'Expenses', 'income' => 'Income', 'transfer' => 'Transfers', 'other' => 'Savings, debts, adjustments'], $type) ?>
        </select>
        <select class="select" name="account" data-autosubmit aria-label="Account">
            <?= options(array_map('strval', $accountNames), $accountF ?: '', 'All accounts') ?>
        </select>
        <select class="select" name="category" data-autosubmit aria-label="Category">
            <option value="">All categories</option>
            <?php foreach ($cats as $c): ?>
                <option value="<?= (int) $c['id'] ?>"<?= (int) $c['id'] === $categoryF ? ' selected' : '' ?>><?= e($c['name']) ?> (<?= e($c['type']) ?>)</option>
            <?php endforeach; ?>
        </select>
        <button class="btn btn-secondary" type="submit"><?= icon('filter') ?> Apply</button>
        <?php if ($filtered): ?><a class="btn btn-ghost" href="?month=<?= e(ym($year, $month)) ?>">Clear</a><?php endif; ?>
    </form>
</div>

<div class="card">
    <?php if (!$list): ?>
        <?= empty_state('receipt-off', $filtered ? 'Nothing matches these filters' : 'No transactions this month',
            $filtered ? 'Try another filter or clear the search.' : 'Add your first expense or income for ' . month_name($month) . '.',
            '<button type="button" class="btn btn-primary" data-open="tx-modal" data-title="New transaction">' . icon('plus') . ' Add transaction</button>') ?>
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
                    <span><?= e(fmt_day($date)) ?><?= $date > $today ? ' · scheduled' : '' ?></span>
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
                        $meta = e($r['account_name'] . ' → ' . ($r['other_account_name'] ?? '?'));
                        $amountHtml = amount_html(-$delta, 'transfer', false);
                    } elseif ($r['src'] === 'tx') {
                        $tile = $r['kind'] === 'adjustment' ? '<span class="icon-tile icon-tile--md is-neutral">' . icon('adjustments') . '</span>'
                            : icon_tile($r['icon'] ?: 'tag', $r['color'] ?: 'slate');
                        $meta = e($r['category'] ?? ($r['kind'] === 'adjustment' ? 'Adjustment' : 'Uncategorized')) . '<span class="sep"></span>' . e($r['account_name']);
                        $amountHtml = amount_html($delta, $r['kind'] === 'adjustment' ? 'neutral' : $r['kind']);
                    } else {
                        $tile = $r['src'] === 'saving' ? icon_tile($r['icon'] ?: 'pig-money', $r['color'] ?: 'teal') : '<span class="icon-tile icon-tile--md is-warning">' . icon('file-invoice') . '</span>';
                        $meta = e(ledger_kind_label($r['kind'])) . '<span class="sep"></span>' . e($r['account_name']);
                        $amountHtml = amount_html($delta, 'neutral');
                    } ?>
                    <div class="list-row<?= $scheduled ? ' is-scheduled' : '' ?>">
                        <?= $tile ?>
                        <div class="list-row__main">
                            <span class="list-row__title"><?= e($r['title']) ?></span>
                            <span class="list-row__meta"><?= $meta ?><?= $isFee ? '<span class="sep"></span>transfer fee' : '' ?></span>
                        </div>
                        <div class="list-row__actions">
                            <?php if ($fill): ?>
                                <button type="button" class="btn btn-ghost btn-icon btn-sm" data-open="tx-modal" data-title="Edit <?= $isTransfer ? 'transfer' : 'transaction' ?>" data-fill='<?= attr_json($fill) ?>' aria-label="Edit"><?= icon('pencil') ?></button>
                                <form method="post" class="inline-form" data-confirm="Delete this <?= $isTransfer ? 'transfer' : 'transaction' ?>? Balances will be recalculated.">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="delete">
                                    <?php foreach ($deleteFields as $k => $v): ?><input type="hidden" name="<?= e($k) ?>" value="<?= (int) $v ?>"><?php endforeach; ?>
                                    <button type="submit" class="btn btn-danger-ghost btn-icon btn-sm" aria-label="Delete"><?= icon('trash') ?></button>
                                </form>
                            <?php elseif ($r['src'] === 'saving'): ?>
                                <a class="btn btn-ghost btn-sm" href="<?= url('pages/savings.php', ['goal' => $r['goal_id']]) ?>">Open goal</a>
                            <?php elseif ($r['src'] === 'debt'): ?>
                                <a class="btn btn-ghost btn-sm" href="<?= url('pages/debt-detail.php', ['id' => $r['debt_id']]) ?>">Open</a>
                            <?php endif; ?>
                        </div>
                        <div class="list-row__end">
                            <?= $amountHtml ?>
                            <?php if ($scheduled): ?><?= badge('Scheduled', 'neutral', 'clock') ?><?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>
<?php page_end(); ?>
