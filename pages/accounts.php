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
        // The currency is chosen once, when the account is made: its history is written in it.
        $cur = $acc ? account_currency($uid, $id) : (isset(CURRENCIES[input('currency')]) ? input('currency') : 'IDR');
        $initialRaw = input('initial_balance');
        $initial = parse_amount($initialRaw, $cur) ?? 0;
        if (input('initial_negative') === '1') {
            $initial = -$initial;
        }
        $initialRp = $cur === 'IDR' ? $initial : round(to_rupiah($initial, $cur) ?? 0);
        if ($name === '') {
            flash('error', t('Give the account a name.'));
        } elseif (parse_amount($initialRaw, $cur) === null && trim((string) $initialRaw) !== '') {
            flash('error', money_error($initialRaw, 'an amount', $cur));
        } elseif (abs($initialRp) > MONEY_MAX) {
            flash('error', t('That number is too large. The most Finote can store is {max}.', ['max' => money(MONEY_MAX)]));
        } elseif ($id && !$acc) {
            flash('error', t('That account no longer exists.'));
        } elseif (scalar('SELECT COUNT(*) FROM accounts WHERE user_id = ? AND name = ? AND id <> ?', [$uid, $name, $id])) {
            flash('error', t('You already have an account called "{name}".', ['name' => dn($name)]));
        } elseif ($id) {
            save_money(function () use ($name, $type, $color, $note, $initial, $initialRp, $cur, $id, $uid): void {
                q('UPDATE accounts SET name = ?, type = ?, color = ?, note = ?, initial_balance = ? WHERE id = ? AND user_id = ?',
                    [$name, $type, $color, $note, $initialRp, $id, $uid]);
                if ($cur !== 'IDR') {
                    q('UPDATE account_currency SET opening = ? WHERE account_id = ? AND user_id = ?', [number_format($initial, 8, '.', ''), $id, $uid]);
                }
            });
            account_currencies_changed($uid);
            flash('success', t('Account updated.'));
        } else {
            if ($cur !== 'IDR') {
                fx_tables_ready();
            }
            save_once(function () use ($uid, $name, $type, $initial, $initialRp, $color, $note, $cur): void {
                $newId = insert_id('INSERT INTO accounts (user_id, name, type, initial_balance, color, note) VALUES (?, ?, ?, ?, ?, ?)',
                    [$uid, $name, $type, $initialRp, $color, $note]);
                if ($cur !== 'IDR') {
                    q('INSERT INTO account_currency (account_id, user_id, currency, opening, created_at) VALUES (?, ?, ?, ?, ?)',
                        [$newId, $uid, $cur, number_format($initial, 8, '.', ''), now_dt()]);
                }
            });
            account_currencies_changed($uid);
            flash('success', t('{name} added with {amount}.', ['name' => dn($name), 'amount' => cur_money($initial, $cur)]));
        }
    } elseif ($action === 'adjust' && $acc) {
        $cur = account_currency($uid, $id);
        $actual = parse_amount(input('actual'), $cur);
        $date = valid_date(input('date')) ? input('date') : today();
        if ($actual === null) {
            flash('error', trim((string) input('actual')) === '' ? t('Enter the balance you actually have.') : money_error(input('actual'), 'an amount', $cur));
        } else {
            $current = account_balance($uid, $id, $date);
            $delta = $cur === 'IDR' ? $actual - $current : round($actual - $current, 8);
            $deltaRp = to_rupiah($delta, $cur, $date);
            if ($deltaRp === null) {
                flash('error', fx_missing_error($cur));
            } elseif (abs($deltaRp) > 9999999999999) {
                flash('error', t('That change is too large to record in one adjustment.'));
            } elseif (abs($delta) < ($cur === 'IDR' ? 1 : 0.00000001)) {
                flash('info', t('The balance already matches. Nothing to change.'));
            } else {
                save_money(function () use ($uid, $id, $delta, $deltaRp, $cur, $date): void {
                    $txId = insert_id("INSERT INTO transactions (user_id, account_id, type, amount, description, date) VALUES (?, ?, 'adjustment', ?, ?, ?)",
                        [$uid, $id, $cur === 'IDR' ? $delta : round($deltaRp), mb_substr((string) input('note'), 0, 255) ?: 'Balance adjustment', $date]);
                    foreign_amounts_put($uid, 'transaction_id', $txId, [$id => $delta]);
                });
                flash('success', t('{name} set to {amount} ({change}).', ['name' => dn($acc['name']), 'amount' => cur_money($actual, $cur), 'change' => cur_money($delta, $cur, true)]));
            }
        }
    } elseif ($action === 'archive' && $acc) {
        $to = $acc['is_archived'] ? 0 : 1;
        save_once(fn () => q('UPDATE accounts SET is_archived = ? WHERE id = ? AND user_id = ?', [$to, $id, $uid]));
        flash('success', t($to ? '{name} archived. Its history is kept.' : '{name} is active again.', ['name' => dn($acc['name'])]));
    } elseif ($action === 'delete' && $acc) {
        if (account_has_history($id)) {
            flash('error', t('{name} has history, so it can only be archived.', ['name' => dn($acc['name'])]));
        } else {
            save_once(fn () => q('DELETE FROM accounts WHERE id = ? AND user_id = ?', [$id, $uid]));
            flash('success', t('{name} deleted.', ['name' => dn($acc['name'])]));
        }
    }
    redirect('pages/accounts.php');
}

$all = accounts_with_balance($uid, true);
$active = array_values(array_filter($all, fn($a) => !$a['is_archived']));
$archived = array_values(array_filter($all, fn($a) => $a['is_archived']));
$byType = money_by_type($uid);
$total = array_sum(array_column($byType, 'total'));   // in rupiah, whatever currency each account is in
$hl = hyperliquid_balance($uid);                      // null for everybody but the owner
$inUse = array_values(array_unique(array_merge(array_diff(array_column($active, 'currency'), ['IDR']), $hl ? ['USDC'] : [])));
$noRate = unvalued_currencies($uid);
$lately = accounts_lately($uid, $active);

page_start(t('Accounts'), 'accounts', [
    'subtitle' => t('Where your money lives'),
    'actions'  => '<button type="button" class="btn btn-primary" data-open="account-modal" data-title="' . te('New account') . '" data-fill=\'' . attr_json(['color' => 'blue', 'type' => 'bank']) . '\'>' . icon('plus') . ' ' . te('New account') . '</button>',
]);
?>
<section class="card card-hero">
    <div class="hero-grid">
        <div class="stack-sm">
            <span class="badge badge-glass"><?= icon('wallet') ?> <?= e(tn(count($active), 'Across {n} active account', 'Across {n} active accounts')) ?></span>
            <?= figure(e(money($total)), 'stat__value--lg num', 'div') ?>
            <p class="text-2 hide-sm"><?= te('Every balance is worked out from its own history, so it always matches your transactions.') ?></p>
            <?php if ($inUse): ?>
                <p class="rates num"><?php foreach ($inUse as $c): if ($rt = fx_rate_text($c)): ?><span title="<?= e($rt[1]) ?>"><?= e($rt[0]) ?></span><?php endif; endforeach; ?></p>
            <?php endif; ?>
        </div>
        <div class="hero-split">
            <?php foreach ($byType as $t): ?>
                <div data-key="<?= e($t['label']) ?>"><span><?= icon($t['icon']) ?> <?= e($t['label']) ?></span><strong class="num"><?= e(money_short($t['total'])) ?></strong></div>
            <?php endforeach; ?>
        </div>
    </div>
</section>

<?php if ($noRate): ?>
    <div class="callout callout--warning"><?= icon('info-circle') ?><span><?= te('Finote can\'t get the {currency} rate right now, so that money is not in the total yet.', ['currency' => implode(', ', $noRate)]) ?></span></div>
<?php endif; ?>
<?php if (!$all): ?>
    <div class="card"><?= empty_state('wallet', t('No accounts yet'), t('Add your bank, e-wallet and cash with their current balance.'),
        '<button type="button" class="btn btn-primary" data-open="account-modal" data-title="' . te('New account') . '">' . icon('plus') . ' ' . te('Add account') . '</button>') ?></div>
<?php endif; ?>

<div class="cards-box"><div class="cards">
    <?php foreach ($active as $a):
        $flow = $lately[(int) $a['id']];
        $cur = $a['currency'];
        $share = $total > 0 ? max(0, $a['balance_rp'] ?? 0) / $total * 100 : 0;
        $fill = ['id' => $a['id'], 'name' => dn($a['name']), 'type' => $a['type'], 'currency' => $cur, 'color' => palette_key($a['color']), 'note' => $a['note'] ?? '',
                 'initial_balance' => abs($a['opening']), 'initial_negative' => $a['opening'] < 0 ? '1' : '']; ?>
        <article class="card acc-card acc-card--link c-<?= e(palette_key($a['color'])) ?>" data-key="a<?= (int) $a['id'] ?>">
            <div class="row">
                <?= icon_tile($a['type_icon'], $a['color'], 'lg') ?>
                <div class="grow">
                    <a class="acc-card__open fw-800 text-lg two-lines" href="<?= url('pages/account-detail.php', ['id' => $a['id']]) ?>"><?= e(dn($a['name'])) ?></a>
                    <span class="text-xs text-3"><?= e($a['type_label']) ?><?= $a['note'] ? ' · ' . e($a['note']) : '' ?></span>
                </div>
                <div class="dropdown">
                    <button type="button" class="btn btn-ghost btn-icon btn-sm" data-dropdown aria-label="<?= te('More options') ?>"><?= icon('dots-vertical') ?></button>
                    <div class="dropdown__menu">
                        <button type="button" class="dropdown__item" data-open="account-modal" data-title="<?= te('Edit account') ?>" data-fill='<?= attr_json($fill) ?>'><?= icon('pencil') ?> <?= te('Edit') ?></button>
                        <button type="button" class="dropdown__item" id="adjust-<?= (int) $a['id'] ?>" data-open="adjust-modal" data-fill='<?= attr_json(['cur' => $cur, 'id' => $a['id'], 'acc_name' => dn($a['name']), 'acc_balance' => cur_money($a['balance'], $cur)]) ?>'><?= icon('adjustments') ?> <?= te('Adjust balance') ?></button>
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
            <div class="acc-card__main">
                <div class="row-between text-xs text-3 fw-600"><span><?= te('Balance') ?></span><span><?= te('{pct} of your money', ['pct' => pct($share)]) ?></span></div>
                <div class="acc-card__balance num <?= $a['balance'] < 0 ? 'text-expense' : '' ?>"<?= figure_ems(cur_money($a['balance'], $cur)) ?>><?= small_rp(e(cur_money($a['balance'], $cur))) ?></div>
                <?php if ($cur !== 'IDR'): ?>
                    <span class="text-sm text-2 fw-600 num"><?= $a['balance_rp'] === null ? te('No {currency} rate yet, so it is not in your total.', ['currency' => $cur]) : '≈ ' . e(money($a['balance_rp'])) ?></span>
                <?php endif; ?>
            </div>
            <div class="row-between wrap text-sm">
                <span class="text-income fw-700"><?= icon('arrow-down-left') ?> <?= e($cur === 'IDR' ? money_short($flow['in']) : cur_money($flow['in'], $cur)) ?></span>
                <span class="text-expense fw-700"><?= icon('arrow-up-right') ?> <?= e($cur === 'IDR' ? money_short($flow['out']) : cur_money($flow['out'], $cur)) ?></span>
                <span class="text-3 text-xs"><?= te('this month') ?></span>
            </div>
            <div class="acc-card__days"><?= spark_line(array_values($flow['days']), '', true) ?></div>
        </article>
    <?php endforeach; ?>
    <?= $active ? add_card(t('New account'), t('Bank, e-wallet, cash or investment'), 'account-modal', ['color' => 'blue', 'type' => 'bank']) : '' ?>
    <?php if ($hl): $share = $total > 0 ? max(0, $hl['idr'] ?? 0) / $total * 100 : 0; ?>
        <article class="card acc-card acc-card--wide c-teal" id="hyperliquid">
            <div class="row">
                <?= icon_tile('chart-candle', 'teal', 'lg') ?>
                <div class="grow">
                    <strong class="fw-800 text-lg truncate" style="display:block">Hyperliquid</strong>
                    <span class="text-xs text-3"><?= te('Read-only · updated {time}', ['time' => fmt_clock($hl['at'])]) ?></span>
                </div>
                <a class="btn btn-ghost btn-icon btn-sm" href="<?= url('pages/profile.php', ['tab' => 'hyperliquid']) ?>" aria-label="<?= te('Settings') ?>"><?= icon('settings') ?></a>
            </div>
            <div class="acc-card__wide"><?php hyperliquid_figures($hl); ?></div>
            <div class="progress progress--sm progress--color"><div class="progress__bar" style="width:<?= number_format(min(100, $share), 1, '.', '') ?>%"></div></div>
            <span class="text-xs text-3"><?= te('{pct} of your money', ['pct' => pct($share)]) ?></span>
        </article>
    <?php endif; ?>
</div></div>

<?php if ($archived): ?>
    <div class="section-head"><h2><?= te('Archived') ?></h2><p><?= te('Kept for history, hidden from forms.') ?></p></div>
    <div class="card">
        <div class="list">
            <?php foreach ($archived as $a): ?>
                <div class="list-row" data-key="a<?= (int) $a['id'] ?>">
                    <?= icon_tile($a['type_icon'], $a['color']) ?>
                    <div class="list-row__main">
                        <a class="list-row__title" style="color:var(--text)" href="<?= url('pages/account-detail.php', ['id' => $a['id']]) ?>"><?= e(dn($a['name'])) ?></a>
                        <span class="list-row__meta"><?= e($a['type_label']) ?></span>
                    </div>
                    <span class="amount num"><?= e(cur_money($a['balance'], $a['currency'])) ?></span>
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
        <form method="post" class="form" autocomplete="off">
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
                        <select class="select" id="acc-type" name="type"><?= options(array_map(fn($type) => t($type['label']), ACCOUNT_TYPES), 'bank', null, ACCOUNT_TYPES) ?></select>
                    </div>
                </div>
                <div class="field">
                    <label class="label" for="acc-currency"><?= te('Currency') ?></label>
                    <select class="select" id="acc-currency" name="currency" data-currency-for="initial_balance" data-pick="code" data-new-only><?= currency_options() ?></select>
                    <span class="hint" data-when-new><?= te('Kept in this currency and also counted in rupiah at today\'s rate. It can\'t be changed later.') ?></span>
                </div>
                <div class="field">
                    <label class="label" for="acc-initial"><?= te('Starting balance') ?></label>
                    <?= money_input('initial_balance', '', 'id="acc-initial"') ?>
                    <label class="checkbox text-sm"><input type="checkbox" name="initial_negative" value="1"> <?= te('This balance is below zero (credit card, overdraft)') ?></label>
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
        <form method="post" class="form" autocomplete="off">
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
