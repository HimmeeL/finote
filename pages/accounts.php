<?php
require __DIR__ . '/../app/bootstrap.php';
$user = require_login();
$uid = (int) $user['id'];

if (is_post()) {
    verify_csrf();
    $action = input('action');
    $id = input_id('id');
    $acc = $id ? owned('accounts', $id, $uid) : null;

    if ($action === 'save') {
        $name = data_name_in(mb_substr(trim((string) input('name')), 0, 80));   // "Tunai" is stored as Cash
        $type = array_key_exists(input('type'), ACCOUNT_TYPES) ? input('type') : 'other';
        $color = palette_key(input('color'), 'green');
        $note = mb_substr((string) input('note'), 0, 255) ?: null;
        $initialRaw = input('initial_balance');
        $initial = parse_money($initialRaw) ?? 0;
        if (input('initial_negative') === '1') {
            $initial = -$initial;
        }
        if ($name === '') {
            flash('error', t('Give the account a name.'));
        } elseif (parse_money($initialRaw) === null && trim((string) $initialRaw) !== '') {
            flash('error', money_error($initialRaw));
        } elseif ($id && !$acc) {
            flash('error', t('That account no longer exists.'));
        } elseif (scalar('SELECT COUNT(*) FROM accounts WHERE user_id = ? AND name = ? AND id <> ?', [$uid, $name, $id])) {
            flash('error', t('You already have an account called "{name}".', ['name' => dn($name)]));
        } elseif ($id) {
            q('UPDATE accounts SET name = ?, type = ?, color = ?, note = ?, initial_balance = ? WHERE id = ? AND user_id = ?',
                [$name, $type, $color, $note, $initial, $id, $uid]);
            flash('success', t('Account updated.'));
        } else {
            q('INSERT INTO accounts (user_id, name, type, initial_balance, color, note) VALUES (?, ?, ?, ?, ?, ?)',
                [$uid, $name, $type, $initial, $color, $note]);
            flash('success', t('{name} added with {amount}.', ['name' => dn($name), 'amount' => money($initial)]));
        }
    } elseif ($action === 'adjust' && $acc) {
        $actual = parse_money(input('actual'));
        $date = valid_date(input('date')) ? input('date') : today();
        if ($actual === null) {
            flash('error', trim((string) input('actual')) === '' ? t('Enter the balance you actually have.') : money_error(input('actual')));
        } else {
            $current = account_balance($uid, $id, $date);
            $delta = $actual - $current;
            if (abs($delta) > 9999999999999) {
                flash('error', t('That change is too large to record in one adjustment.'));
            } elseif (abs($delta) < 1) {
                flash('info', t('The balance already matches. Nothing to change.'));
            } else {
                q("INSERT INTO transactions (user_id, account_id, type, amount, description, date) VALUES (?, ?, 'adjustment', ?, ?, ?)",
                    [$uid, $id, $delta, mb_substr((string) input('note'), 0, 255) ?: 'Balance adjustment', $date]);
                flash('success', t('{name} set to {amount} ({change}).', ['name' => dn($acc['name']), 'amount' => money($actual), 'change' => money($delta, true)]));
            }
        }
    } elseif ($action === 'archive' && $acc) {
        $to = $acc['is_archived'] ? 0 : 1;
        q('UPDATE accounts SET is_archived = ? WHERE id = ? AND user_id = ?', [$to, $id, $uid]);
        flash('success', t($to ? '{name} archived. Its history is kept.' : '{name} is active again.', ['name' => dn($acc['name'])]));
    } elseif ($action === 'delete' && $acc) {
        if (account_has_history($id)) {
            flash('error', t('{name} has history, so it can only be archived.', ['name' => dn($acc['name'])]));
        } else {
            q('DELETE FROM accounts WHERE id = ? AND user_id = ?', [$id, $uid]);
            flash('success', t('{name} deleted.', ['name' => dn($acc['name'])]));
        }
    }
    redirect('pages/accounts.php');
}

$all = accounts_with_balance($uid, true);
$active = array_values(array_filter($all, fn($a) => !$a['is_archived']));
$archived = array_values(array_filter($all, fn($a) => $a['is_archived']));
$total = array_sum(array_column($active, 'balance'));
$byType = [];
foreach ($active as $a) {
    $byType[$a['type']] = ($byType[$a['type']] ?? 0) + $a['balance'];
}
[$from, $to] = month_bounds((int) date('Y'), (int) date('n'));

page_start(t('Accounts'), 'accounts', [
    'subtitle' => t('Where your money lives'),
    'actions'  => '<button type="button" class="btn btn-primary" data-open="account-modal" data-title="' . te('New account') . '" data-fill=\'' . attr_json(['color' => 'green', 'type' => 'bank']) . '\'>' . icon('plus') . ' ' . te('New account') . '</button>',
]);
?>
<section class="card card-hero">
    <div class="hero-grid">
        <div class="stack-sm">
            <span class="badge badge-glass"><?= icon('wallet') ?> <?= e(tn(count($active), 'Across {n} active account', 'Across {n} active accounts')) ?></span>
            <div class="stat__value stat__value--lg num"><?= e(money($total)) ?></div>
            <p class="text-2"><?= te('Every balance is worked out from its own history, so it always matches your transactions.') ?></p>
        </div>
        <div class="hero-split">
            <?php foreach (ACCOUNT_TYPES as $k => $t): if (!isset($byType[$k])) continue; ?>
                <div><span><?= icon($t['icon']) ?> <?= te($t['label']) ?></span><strong class="num"><?= e(money_short($byType[$k])) ?></strong></div>
            <?php endforeach; ?>
        </div>
    </div>
</section>

<?php if (!$all): ?>
    <div class="card"><?= empty_state('wallet', t('No accounts yet'), t('Add your bank, e-wallet and cash with their current balance.'),
        '<button type="button" class="btn btn-primary" data-open="account-modal" data-title="' . te('New account') . '">' . icon('plus') . ' ' . te('Add account') . '</button>') ?></div>
<?php endif; ?>

<div class="grid grid-auto">
    <?php foreach ($active as $a):
        $flow = account_flow($uid, (int) $a['id'], $from, $to);
        $fill = ['id' => $a['id'], 'name' => dn($a['name']), 'type' => $a['type'], 'color' => palette_key($a['color']), 'note' => $a['note'] ?? '',
                 'initial_balance' => abs((float) $a['initial_balance']), 'initial_negative' => (float) $a['initial_balance'] < 0 ? '1' : '']; ?>
        <article class="card acc-card c-<?= e(palette_key($a['color'])) ?>">
            <div class="row">
                <?= icon_tile($a['type_icon'], $a['color'], 'lg') ?>
                <div class="grow">
                    <a class="fw-800 text-lg truncate" style="color:var(--text);display:block" href="<?= url('pages/account-detail.php', ['id' => $a['id']]) ?>"><?= e(dn($a['name'])) ?></a>
                    <span class="text-xs text-3"><?= e($a['type_label']) ?><?= $a['note'] ? ' · ' . e($a['note']) : '' ?></span>
                </div>
                <div class="dropdown">
                    <button type="button" class="btn btn-ghost btn-icon btn-sm" data-dropdown aria-label="<?= te('More options') ?>"><?= icon('dots-vertical') ?></button>
                    <div class="dropdown__menu">
                        <button type="button" class="dropdown__item" data-open="account-modal" data-title="<?= te('Edit account') ?>" data-fill='<?= attr_json($fill) ?>'><?= icon('pencil') ?> <?= te('Edit') ?></button>
                        <button type="button" class="dropdown__item" data-open="adjust-modal" data-fill='<?= attr_json(['id' => $a['id'], 'acc_name' => dn($a['name']), 'acc_balance' => money($a['balance'])]) ?>'><?= icon('adjustments') ?> <?= te('Adjust balance') ?></button>
                        <a class="dropdown__item" href="<?= url('pages/account-detail.php', ['id' => $a['id']]) ?>"><?= icon('history') ?> <?= te('History') ?></a>
                        <div class="dropdown__sep"></div>
                        <form method="post" data-confirm="<?= te('Archive {name}? It disappears from forms but its history stays.', ['name' => dn($a['name'])]) ?>" data-confirm-label="<?= te('Archive') ?>" data-confirm-tone="primary">
                            <?= csrf_field() ?><input type="hidden" name="action" value="archive"><input type="hidden" name="id" value="<?= (int) $a['id'] ?>">
                            <button type="submit" class="dropdown__item"><?= icon('archive') ?> <?= te('Archive') ?></button>
                        </form>
                        <?php if (!account_has_history((int) $a['id'])): ?>
                            <form method="post" data-confirm="<?= te('Delete {name} permanently?', ['name' => dn($a['name'])]) ?>">
                                <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int) $a['id'] ?>">
                                <button type="submit" class="dropdown__item is-danger"><?= icon('trash') ?> <?= te('Delete') ?></button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            <div>
                <span class="text-xs text-3 fw-600"><?= te('Balance') ?></span>
                <div class="acc-card__balance num <?= $a['balance'] < 0 ? 'text-expense' : '' ?>"><?= e(money($a['balance'])) ?></div>
            </div>
            <div class="row-between text-sm">
                <span class="text-income fw-700"><?= icon('arrow-down-left') ?> <?= e(money_short($flow['in'])) ?></span>
                <span class="text-expense fw-700"><?= icon('arrow-up-right') ?> <?= e(money_short($flow['out'])) ?></span>
                <span class="text-3 text-xs"><?= te('this month') ?></span>
            </div>
            <div class="progress progress--sm progress--color"><div class="progress__bar" style="width:<?= $total > 0 ? number_format(max(0, $a['balance']) / $total * 100, 1, '.', '') : 0 ?>%"></div></div>
            <span class="text-xs text-3"><?= te('{pct} of your money', ['pct' => $total > 0 ? pct(max(0, $a['balance']) / $total * 100) : '0%']) ?></span>
        </article>
    <?php endforeach; ?>
</div>

<?php if ($archived): ?>
    <div class="section-head"><h2><?= te('Archived') ?></h2><p><?= te('Kept for history, hidden from forms.') ?></p></div>
    <div class="card">
        <div class="list">
            <?php foreach ($archived as $a): ?>
                <div class="list-row">
                    <?= icon_tile($a['type_icon'], $a['color']) ?>
                    <div class="list-row__main">
                        <a class="list-row__title" style="color:var(--text)" href="<?= url('pages/account-detail.php', ['id' => $a['id']]) ?>"><?= e(dn($a['name'])) ?></a>
                        <span class="list-row__meta"><?= e($a['type_label']) ?></span>
                    </div>
                    <span class="amount num"><?= e(money($a['balance'])) ?></span>
                    <form method="post">
                        <?= csrf_field() ?><input type="hidden" name="action" value="archive"><input type="hidden" name="id" value="<?= (int) $a['id'] ?>">
                        <button type="submit" class="btn btn-secondary btn-sm"><?= icon('archive-off') ?> <?= te('Restore') ?></button>
                    </form>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
<?php endif; ?>

<div class="modal" id="account-modal" role="dialog" aria-modal="true" aria-labelledby="account-title" hidden>
    <div class="modal__dialog">
        <form method="post" class="form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="id" value="" data-clear>
            <div class="modal__head">
                <h2 class="modal__title" id="account-title" data-modal-title><?= te('New account') ?></h2>
                <button type="button" class="btn btn-ghost btn-icon btn-sm" data-close aria-label="<?= te('Close') ?>"><?= icon('x') ?></button>
            </div>
            <div class="modal__body form">
                <div class="form-row">
                    <div class="field">
                        <label class="label" for="acc-name"><?= te('Name') ?></label>
                        <input class="input" id="acc-name" name="name" maxlength="80" placeholder="<?= te('e.g. BCA, GoPay, Wallet') ?>" required>
                    </div>
                    <div class="field">
                        <label class="label" for="acc-type"><?= te('Type') ?></label>
                        <select class="select" id="acc-type" name="type"><?= options(array_map(fn($type) => t($type['label']), ACCOUNT_TYPES), 'bank') ?></select>
                    </div>
                </div>
                <div class="field">
                    <label class="label" for="acc-initial"><?= te('Starting balance') ?></label>
                    <?= money_input('initial_balance', '', 'id="acc-initial"') ?>
                    <label class="checkbox text-sm"><input type="checkbox" name="initial_negative" value="1"> <?= te('This balance is negative (e.g. overdraft)') ?></label>
                    <span class="hint"><?= te('The balance on the day you start using Finote. Later changes come from transactions.') ?></span>
                </div>
                <div class="field"><span class="label"><?= te('Colour') ?></span><?= color_picker('color', 'green') ?></div>
                <div class="field">
                    <label class="label" for="acc-note"><?= te('Note') ?> <small><?= te('(optional)') ?></small></label>
                    <input class="input" id="acc-note" name="note" maxlength="255" placeholder="<?= te('e.g. Main account for salary') ?>">
                </div>
            </div>
            <div class="modal__foot">
                <button type="button" class="btn btn-secondary" data-close><?= te('Cancel') ?></button>
                <button type="submit" class="btn btn-primary"><?= icon('check') ?> <?= te('Save') ?></button>
            </div>
        </form>
    </div>
</div>

<div class="modal" id="adjust-modal" role="dialog" aria-modal="true" aria-labelledby="adjust-title" hidden>
    <div class="modal__dialog modal__dialog--sm">
        <form method="post" class="form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="adjust">
            <input type="hidden" name="id" value="" data-clear>
            <div class="modal__head">
                <div>
                    <h2 class="modal__title" id="adjust-title"><?= te('Adjust balance') ?></h2>
                    <p class="modal__sub"><?= t('{name} shows {balance} in Finote.', ['name' => '<span data-text="acc_name"></span>', 'balance' => '<strong data-text="acc_balance"></strong>']) ?></p>
                </div>
                <button type="button" class="btn btn-ghost btn-icon btn-sm" data-close aria-label="<?= te('Close') ?>"><?= icon('x') ?></button>
            </div>
            <div class="modal__body form">
                <div class="field">
                    <label class="label" for="adj-actual"><?= te('Balance you actually have') ?></label>
                    <div class="input-money input-money--lg"><span>Rp</span><input class="input" id="adj-actual" type="text" inputmode="numeric" name="actual" data-money required></div>
                    <span class="hint"><?= te('The difference is saved as an adjustment. It is not counted as income or spending.') ?></span>
                </div>
                <div class="form-row">
                    <div class="field"><label class="label" for="adj-date"><?= te('Date') ?></label><input class="input" type="date" id="adj-date" name="date" value="<?= e(today()) ?>" data-default-today></div>
                    <div class="field"><label class="label" for="adj-note"><?= te('Note') ?></label><input class="input" id="adj-note" name="note" placeholder="<?= te('Optional') ?>"></div>
                </div>
            </div>
            <div class="modal__foot">
                <button type="button" class="btn btn-secondary" data-close><?= te('Cancel') ?></button>
                <button type="submit" class="btn btn-primary"><?= te('Adjust') ?></button>
            </div>
        </form>
    </div>
</div>
<?php page_end(); ?>
