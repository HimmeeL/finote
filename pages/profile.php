<?php
require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/google.php';
$user = require_login();
$uid = (int) $user['id'];
// An account made with "Sign in with Google" has no password until one is set. Where a password
// is asked for (new email, set a password, delete the account), it confirms with Google instead:
// a Google sign-in in this session in the last 10 minutes (google_recent()).
$hasPw = has_password((string) scalar('SELECT password FROM users WHERE id = ?', [$uid]));

if (is_post()) {
    verify_csrf();
    $action = input('action');

    if ($action === 'profile') {
        $name = mb_substr(trim((string) input('fullname')), 0, 100);
        $email = mb_strtolower(trim((string) input('email')));
        if ($name === '') {
            flash('error', 'Enter your name.');
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 150) {
            flash('error', 'That email address doesn\'t look right.');
        } elseif ($email !== mb_strtolower((string) $user['email'])
            && !($hasPw ? password_verify((string) ($_POST['current_password'] ?? ''), (string) scalar('SELECT password FROM users WHERE id = ?', [$uid])) : google_recent())) {
            // Your email is how you sign in, so changing it needs your password (like a password change).
            flash('error', $hasPw ? 'Enter your current password to change your email.' : 'Confirm with Google first, then change your email.');
        } elseif (scalar('SELECT COUNT(*) FROM users WHERE email = ? AND id <> ?', [$email, $uid])) {
            flash('error', 'Another account already uses that email.');
        } else {
            q('UPDATE users SET fullname = ?, email = ? WHERE id = ?', [$name, $email, $uid]);
            flash('success', 'Profile saved.');
        }
    } elseif ($action === 'theme') {
        $theme = input('theme') === 'dark' ? 'dark' : 'light';
        q('UPDATE users SET theme = ? WHERE id = ?', [$theme, $uid]);
        flash('success', $theme === 'dark' ? 'Dark mode is on.' : 'Light mode is on.');
    } elseif ($action === 'password') {
        $hash = (string) scalar('SELECT password FROM users WHERE id = ?', [$uid]);
        $new = (string) ($_POST['new_password'] ?? '');
        if ($hasPw ? !password_verify((string) ($_POST['current_password'] ?? ''), $hash) : !google_recent()) {
            flash('error', $hasPw ? 'Your current password is not correct.' : 'Confirm with Google first, then set your password.');
        } elseif (mb_strlen($new) < 8 || strlen($new) > 72) {
            flash('error', 'The new password needs 8 to 72 characters.');
        } elseif ($new !== ($_POST['confirm_password'] ?? '')) {
            flash('error', 'The two new passwords don\'t match.');
        } else {
            q('UPDATE users SET password = ? WHERE id = ?', [password_hash($new, PASSWORD_DEFAULT), $uid]);
            refresh_session_auth($uid); // this device stays signed in, every other one is signed out
            flash('success', $hasPw ? 'Password changed. Other devices were signed out.' : 'Password set. You can now also sign in with your email and password.');
        }
    } elseif ($action === 'category') {
        $id = input_id('id');
        $name = mb_substr(trim((string) input('name')), 0, 50);
        $type = input('type') === 'income' ? 'income' : 'expense';
        $icon = in_array(input('icon'), CATEGORY_ICONS, true) ? input('icon') : 'tag';
        $color = palette_key(input('color'), 'green');
        $cat = $id ? owned('categories', $id, $uid) : null;
        if ($name === '') {
            flash('error', 'Give the category a name.');
        } elseif ($id && !$cat) {
            flash('error', 'That category no longer exists.');
        } elseif (scalar('SELECT COUNT(*) FROM categories WHERE user_id = ? AND type = ? AND name = ? AND id <> ?', [$uid, $cat['type'] ?? $type, $name, $id])) {
            flash('error', 'You already have a category called "' . $name . '".');
        } elseif ($cat) {
            // the type of an existing category is kept so old transactions stay consistent
            q('UPDATE categories SET name = ?, icon = ?, color = ? WHERE id = ? AND user_id = ?', [$name, $icon, $color, $id, $uid]);
            flash('success', 'Category updated.');
        } else {
            q('INSERT INTO categories (user_id, name, type, icon, color) VALUES (?, ?, ?, ?, ?)', [$uid, $name, $type, $icon, $color]);
            flash('success', 'Category "' . $name . '" added.');
        }
    } elseif ($action === 'delete_category') {
        $cat = owned('categories', input_id('id'), $uid);
        if ($cat && $cat['is_system']) {
            flash('error', 'This category is used by transfer fees and cannot be deleted.');
        } elseif ($cat) {
            $n = (int) scalar('SELECT COUNT(*) FROM transactions WHERE category_id = ?', [$cat['id']]);
            q('DELETE FROM categories WHERE id = ? AND user_id = ?', [$cat['id'], $uid]);
            flash('success', 'Category deleted' . ($n ? '. ' . $n . ' transaction' . ($n > 1 ? 's are' : ' is') . ' now uncategorized.' : '.'));
        }
    } elseif ($action === 'delete_account') {
        $hash = (string) scalar('SELECT password FROM users WHERE id = ?', [$uid]);
        if ($hasPw ? !password_verify((string) ($_POST['password'] ?? ''), $hash) : !google_recent()) {
            flash('error', $hasPw ? 'Password is not correct. Your account was not deleted.' : 'Confirm with Google first. Your account was not deleted.');
        } else {
            q('DELETE FROM users WHERE id = ?', [$uid]);
            logout_user();
            session_start();
            session_regenerate_id(true);
            flash('success', 'Your account and all its data were deleted.');
            redirect('index.php');
        }
    } elseif ($action === 'google') {   // connect Google, or confirm with it
        google_start('settings', false, input('tab') === 'profile' ? 'profile' : 'security');
    } elseif ($action === 'google_disconnect') {
        if (!$hasPw) {
            flash('error', 'Set a password first: Google is how you sign in now.');
        } else {
            try {
                q('DELETE FROM google_accounts WHERE user_id = ?', [$uid]);
            } catch (PDOException $e) {
                if (!missing_table($e)) {
                    throw $e;
                }
            }
            unset($_SESSION['google_ok']);
            flash('success', 'Google is disconnected. Sign in with your email and password.');
        }
    }
    redirect('pages/profile.php', input('tab') ? ['tab' => input('tab')] : []);
}

$tab = in_array(input('tab'), ['profile', 'categories', 'security'], true) ? input('tab') : 'profile';
$cats = categories_for($uid);
$usage = [];
foreach (rows('SELECT category_id, COUNT(*) n FROM transactions WHERE user_id = ? AND category_id IS NOT NULL GROUP BY category_id', [$uid]) as $r) {
    $usage[(int) $r['category_id']] = (int) $r['n'];
}
$stats = row('SELECT (SELECT COUNT(*) FROM transactions WHERE user_id = ?) tx, (SELECT COUNT(*) FROM accounts WHERE user_id = ?) acc,
                     (SELECT COUNT(*) FROM savings_goals WHERE user_id = ?) goals', [$uid, $uid, $uid]);

$gReady = google_ready();
$gLink = google_link_of($uid);
$gFresh = google_recent();

page_start('Settings', 'profile', ['subtitle' => 'Your profile, categories and security', 'google_font' => $gReady]);
?>
<?php if ($gReady): /* the Google buttons below submit this form */ ?>
<form method="post" id="google-form" hidden><?= csrf_field() ?><input type="hidden" name="action" value="google"><input type="hidden" name="tab" value="<?= e($tab) ?>"></form>
<?php endif; ?>
<nav class="tabs" aria-label="Settings sections">
    <a class="tab<?= $tab === 'profile' ? ' is-active' : '' ?>" href="?tab=profile"><?= icon('user') ?> Profile</a>
    <a class="tab<?= $tab === 'categories' ? ' is-active' : '' ?>" href="?tab=categories"><?= icon('category') ?> Categories <span class="count"><?= count($cats) ?></span></a>
    <a class="tab<?= $tab === 'security' ? ' is-active' : '' ?>" href="?tab=security"><?= icon('lock') ?> Security</a>
</nav>

<?php if ($tab === 'profile'): ?>
    <div class="grid grid-main">
        <div class="card">
            <div class="card__head"><h2 class="card__title"><?= icon('user') ?> Profile</h2></div>
            <form method="post" class="card__body form">
                <?= csrf_field() ?><input type="hidden" name="action" value="profile">
                <div class="row"><span class="avatar avatar--lg"><?= e(initials($user['fullname'])) ?></span>
                    <div><strong class="text-lg"><?= e($user['fullname']) ?></strong><div class="text-sm text-3">Member since <?= e(fmt_date($user['created_at'])) ?></div></div></div>
                <div class="form-row">
                    <div class="field"><label class="label" for="p-name">Full name</label><input class="input" id="p-name" name="fullname" value="<?= e($user['fullname']) ?>" maxlength="100" required></div>
                    <div class="field"><label class="label" for="p-email">Email</label><input class="input" type="email" id="p-email" name="email" value="<?= e($user['email']) ?>" required></div>
                </div>
                <div class="field" data-reveal-for="p-email" hidden>
                    <?php if ($hasPw): ?>
                        <label class="label" for="p-cur">Current password</label>
                        <input class="input" type="password" id="p-cur" name="current_password" autocomplete="current-password">
                        <span class="hint">Needed because your email is how you sign in.</span>
                    <?php elseif ($gFresh): ?>
                        <span class="hint text-income"><?= icon('circle-check') ?> Confirmed with Google. You can change your email now.</span>
                    <?php else: ?>
                        <span class="hint">Your email is how you sign in, so confirm it's you with Google first.</span>
                        <?php if ($gReady): ?><div><?= google_button('Continue with Google', 'google-form', false) ?></div><?php endif; ?>
                    <?php endif; ?>
                </div>
                <div><button class="btn btn-primary" type="submit"><?= icon('check') ?> Save profile</button></div>
            </form>
        </div>
        <div class="card card--warm">
            <div class="card__head"><h2 class="card__title"><?= icon('chart-dots') ?> Your Finote</h2></div>
            <div class="card__body stack">
                <div class="row-between"><span class="text-2">Transactions recorded</span><strong><?= (int) $stats['tx'] ?></strong></div>
                <div class="row-between"><span class="text-2">Accounts</span><strong><?= (int) $stats['acc'] ?></strong></div>
                <div class="row-between"><span class="text-2">Savings goals</span><strong><?= (int) $stats['goals'] ?></strong></div>
                <div class="row-between"><span class="text-2">Last sign in</span><strong><?= e(fmt_date($user['last_login_at'])) ?></strong></div>
                <a class="btn btn-secondary" href="<?= url('api/export.php', ['all' => 1]) ?>"><?= icon('download') ?> Export all transactions (CSV)</a>
            </div>
        </div>
    </div>

    <div class="card">
        <div class="card__head">
            <div>
                <h2 class="card__title"><?= icon('palette') ?> Appearance</h2>
                <p class="card__sub">Choose how Finote looks for you. It is saved to your account.</p>
            </div>
        </div>
        <form method="post" class="card__body">
            <?= csrf_field() ?><input type="hidden" name="action" value="theme">
            <div class="theme-pick" role="radiogroup" aria-label="Theme">
                <?php foreach (['light' => ['Light', 'sun'], 'dark' => ['Dark', 'moon']] as $key => [$label, $ico]): ?>
                    <label class="theme-pick__opt">
                        <input type="radio" name="theme" value="<?= $key ?>"<?= ($user['theme'] ?? 'light') === $key ? ' checked' : '' ?> data-autosubmit>
                        <span class="theme-pick__card">
                            <span class="theme-pick__preview theme-pick__preview--<?= $key ?>" aria-hidden="true"><i></i><i></i><i></i></span>
                            <span class="theme-pick__label"><?= e($label) ?> <?= icon($ico) ?></span>
                        </span>
                    </label>
                <?php endforeach; ?>
            </div>
            <noscript><button class="btn btn-primary" type="submit" style="margin-top:14px">Save</button></noscript>
        </form>
    </div>

<?php elseif ($tab === 'categories'): ?>
    <div class="row-between wrap">
        <p class="text-2">Categories group your income and spending in budgets and reports.</p>
        <button type="button" class="btn btn-primary" data-open="cat-modal" data-title="New category" data-fill='<?= attr_json(['type' => 'expense', 'icon' => 'tag', 'color' => 'green']) ?>'><?= icon('plus') ?> New category</button>
    </div>
    <div class="grid grid-2">
        <?php foreach (['expense' => 'Spending', 'income' => 'Income'] as $type => $label): ?>
            <div class="card">
                <div class="card__head"><h2 class="card__title"><?= icon($type === 'expense' ? 'arrow-up-right' : 'arrow-down-left') ?> <?= $label ?></h2></div>
                <div class="card__body--flush">
                    <div class="list">
                        <?php foreach ($cats as $c): if ($c['type'] !== $type) continue; ?>
                            <div class="list-row">
                                <?= icon_tile($c['icon'], $c['color']) ?>
                                <div class="list-row__main">
                                    <span class="list-row__title"><?= e($c['name']) ?></span>
                                    <span class="list-row__meta"><?= (int) ($usage[(int) $c['id']] ?? 0) ?> transaction<?= ($usage[(int) $c['id']] ?? 0) === 1 ? '' : 's' ?><?= $c['is_system'] ? '<span class="sep"></span>system' : '' ?></span>
                                </div>
                                <div class="list-row__actions">
                                    <button type="button" class="btn btn-ghost btn-icon btn-sm" data-open="cat-modal" data-title="Edit category" data-fill='<?= attr_json(['id' => $c['id'], 'name' => $c['name'], 'type' => $c['type'], 'icon' => $c['icon'], 'color' => palette_key($c['color'])]) ?>' aria-label="Edit"><?= icon('pencil') ?></button>
                                    <?php if (!$c['is_system']): ?>
                                        <form method="post" class="inline-form" data-confirm="Delete <?= e($c['name']) ?>? Its transactions become uncategorized and its budgets are removed.">
                                            <?= csrf_field() ?><input type="hidden" name="action" value="delete_category"><input type="hidden" name="tab" value="categories"><input type="hidden" name="id" value="<?= (int) $c['id'] ?>">
                                            <button type="submit" class="btn btn-danger-ghost btn-icon btn-sm" aria-label="Delete"><?= icon('trash') ?></button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>

    <div class="modal" id="cat-modal" role="dialog" aria-modal="true" aria-labelledby="cat-title" hidden>
        <div class="modal__dialog">
            <form method="post" class="form">
                <?= csrf_field() ?><input type="hidden" name="action" value="category"><input type="hidden" name="tab" value="categories">
                <input type="hidden" name="id" value="" data-clear>
                <div class="modal__head">
                    <h2 class="modal__title" id="cat-title" data-modal-title>New category</h2>
                    <button type="button" class="btn btn-ghost btn-icon btn-sm" data-close aria-label="Close"><?= icon('x') ?></button>
                </div>
                <div class="modal__body form">
                    <div class="seg" role="radiogroup">
                        <label class="seg--expense"><input type="radio" name="type" value="expense" checked><span>Spending</span></label>
                        <label class="seg--income"><input type="radio" name="type" value="income"><span>Income</span></label>
                    </div>
                    <div class="field"><label class="label" for="c-name">Name</label><input class="input" id="c-name" name="name" maxlength="50" required></div>
                    <div class="field"><span class="label">Icon</span><?= icon_picker('icon', CATEGORY_ICONS, 'tag') ?></div>
                    <div class="field"><span class="label">Colour</span><?= color_picker('color', 'green') ?></div>
                    <span class="hint">The type of an existing category can't be changed.</span>
                </div>
                <div class="modal__foot">
                    <button type="button" class="btn btn-secondary" data-close>Cancel</button>
                    <button type="submit" class="btn btn-primary"><?= icon('check') ?> Save</button>
                </div>
            </form>
        </div>
    </div>

<?php else: ?>
    <?php if ($gReady || $gLink): ?>
    <div class="card">
        <div class="card__head">
            <div>
                <h2 class="card__title"><span class="google-g"><?= GOOGLE_G_SVG ?></span> Sign in with Google</h2>
                <p class="card__sub"><?php if ($gLink): ?>Connected to <strong><?= e($gLink['email']) ?></strong>. You can sign in with Google.<?php else: ?>Sign in to Finote with one click, using your Google account.<?php endif; ?></p>
            </div>
        </div>
        <div class="card__body">
            <?php if (!$gLink): ?>
                <?= google_button('Continue with Google', 'google-form', false) ?>
            <?php elseif ($hasPw): ?>
                <form method="post" data-confirm="Disconnect Google? You will then sign in with your email and password.">
                    <?= csrf_field() ?><input type="hidden" name="action" value="google_disconnect"><input type="hidden" name="tab" value="security">
                    <button class="btn btn-secondary" type="submit"><?= icon('unlink') ?> Disconnect Google</button>
                </form>
            <?php else: ?>
                <p class="text-2 text-sm">Google is how you sign in now. To disconnect it, set a password first.</p>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>
    <div class="grid grid-2">
        <div class="card">
            <div class="card__head"><h2 class="card__title"><?= icon('key') ?> <?= $hasPw ? 'Change password' : 'Set a password' ?></h2></div>
            <?php if (!$hasPw && !$gFresh): ?>
            <div class="card__body stack">
                <p class="text-2">Your account signs in with Google. Add a password to also sign in with your email. First, confirm it's you with Google.</p>
                <?php if ($gReady): ?><div><?= google_button('Continue with Google', 'google-form', false) ?></div>
                <?php else: ?><p class="hint">Or sign out and use "Forgot password?" on the sign-in page.</p><?php endif; ?>
            </div>
            <?php else: ?>
            <form method="post" class="card__body form">
                <?= csrf_field() ?><input type="hidden" name="action" value="password"><input type="hidden" name="tab" value="security">
                <?php if ($hasPw): ?>
                <div class="field"><label class="label" for="pw-cur">Current password</label><input class="input" type="password" id="pw-cur" name="current_password" autocomplete="current-password" required></div>
                <?php else: ?>
                <p class="hint text-income"><?= icon('circle-check') ?> Confirmed with Google. Choose your password.</p>
                <?php endif; ?>
                <div class="field"><label class="label" for="pw-new">New password</label>
                    <div class="password-field"><input class="input" type="password" id="pw-new" name="new_password" minlength="8" autocomplete="new-password" data-strength="pw-meter" required>
                    <button type="button" class="btn btn-ghost btn-icon btn-sm" data-toggle-password aria-label="Show password"><?= icon('eye') ?></button></div>
                    <div class="strength" id="pw-meter"><i></i><i></i><i></i><i></i></div><span class="hint" data-strength-label></span></div>
                <div class="field"><label class="label" for="pw-conf">Repeat new password</label><input class="input" type="password" id="pw-conf" name="confirm_password" autocomplete="new-password" required></div>
                <div><button class="btn btn-primary" type="submit"><?= $hasPw ? 'Change password' : 'Set password' ?></button></div>
            </form>
            <?php endif; ?>
        </div>
        <div class="card" style="border-color:#F6C9C9">
            <div class="card__head"><h2 class="card__title"><span class="text-expense"><?= icon('alert-triangle') ?></span> Delete account</h2></div>
            <form method="post" class="card__body form" data-confirm="This permanently deletes your account, accounts, transactions, budgets, goals and debts. This cannot be undone.">
                <?= csrf_field() ?><input type="hidden" name="action" value="delete_account">
                <p class="text-2">Everything you recorded in Finote will be removed. Export your data first if you want to keep it.</p>
                <?php if ($hasPw): ?>
                <div class="field"><label class="label" for="del-pw">Your password</label><input class="input" type="password" id="del-pw" name="password" required></div>
                <?php elseif ($gFresh): ?>
                <p class="hint text-income"><?= icon('circle-check') ?> Confirmed with Google.</p>
                <?php else: ?>
                <p class="text-2 text-sm">First, confirm it's you with Google.</p>
                <?php if ($gReady): ?><div><?= google_button('Continue with Google', 'google-form', false) ?></div><?php endif; ?>
                <?php endif; ?>
                <div><button class="btn btn-danger" type="submit"<?= !$hasPw && !$gFresh ? ' disabled' : '' ?>><?= icon('trash') ?> Delete my account</button></div>
            </form>
        </div>
    </div>
<?php endif; ?>
<?php page_end(); ?>
