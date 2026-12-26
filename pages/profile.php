<?php
require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/google.php';
require __DIR__ . '/../app/ai.php';
$user = require_login();
$uid = (int) $user['id'];
// Where a password is asked for (new email, new password, clear the data, delete the account), a check with
// the connected Google account counts as well: is_you() in app/google.php. An account made with "Sign in
// with Google" has no password until one is set, and whoever always comes in with Google may have forgotten it.
$hasPw = has_password((string) scalar('SELECT password FROM users WHERE id = ?', [$uid]));
/** Which of the two a form asked for, for the message when it wasn't right: the password, or only the check with Google. */
$byPassword = fn(string $field): bool => isset($_POST[$field]) || ($hasPw && !google_link_of($uid));

if (is_post()) {
    verify_csrf();
    $action = input('action');

    if ($action === 'profile') {
        $name = mb_substr(trim((string) input('fullname')), 0, 100);
        $email = mb_strtolower(trim((string) input('email')));
        $had = username_of($uid);
        $username = isset($_POST['username']) ? username_clean($_POST['username']) : $had;   // '' removes it
        if ($name === '') {
            flash('error', t('Enter your name.'));
        } elseif ($username !== $had && $username !== '' && ($problem = username_error($username, $uid))) {
            flash('error', $problem);
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 150) {
            flash('error', t('That email address doesn\'t look right.'));
        } elseif ($email !== mb_strtolower((string) $user['email'])
            && !is_you($uid, $_POST['current_password'] ?? null)) {
            // Your email is how you sign in, so changing it needs your password (like a password change).
            flash('error', t($byPassword('current_password') ? 'Enter your current password to change your email.' : 'Confirm with Google first, then change your email.'));
        } elseif (scalar('SELECT COUNT(*) FROM users WHERE email = ? AND id <> ?', [$email, $uid])) {
            flash('error', t('Another account already uses that email.'));
        } else {
            try {
                save_once(function () use ($name, $username, $had, $email, $uid): void {
                    q('UPDATE users SET fullname = ?, email = ? WHERE id = ?', [$name, $email, $uid]);
                    if ($username !== $had) {
                        username_save($uid, $username);
                    }
                });
                flash('success', t('Profile saved.'));
            } catch (PDOException $e) {
                if (!already_there($e)) {
                    throw $e;
                }
                flash('error', t('That was taken just now. Try another one.'));
            }
        }
    } elseif ($action === 'theme') {
        $theme = input('theme') === 'dark' ? 'dark' : 'light';
        q('UPDATE users SET theme = ? WHERE id = ?', [$theme, $uid]);
        flash('success', t($theme === 'dark' ? 'Dark mode is on.' : 'Light mode is on.'));
    } elseif ($action === 'password') {
        $new = (string) ($_POST['new_password'] ?? '');
        if (!is_you($uid, $_POST['current_password'] ?? null)) {
            flash('error', t($byPassword('current_password') ? 'Your current password is not correct.' : 'Confirm with Google first, then set your password.'));
        } elseif (mb_strlen($new) < 8 || strlen($new) > 72) {
            flash('error', t('The new password needs 8 to 72 characters.'));
        } elseif ($new !== ($_POST['confirm_password'] ?? '')) {
            flash('error', t('The two new passwords don\'t match.'));
        } else {
            q('UPDATE users SET password = ? WHERE id = ?', [password_hash($new, PASSWORD_DEFAULT), $uid]);
            refresh_session_auth($uid); // this device stays signed in, every other one is signed out
            flash('success', t($hasPw ? 'Password changed. Other devices were signed out.' : 'Password set. You can now also sign in with your email and password.'));
        }
    } elseif ($action === 'category') {
        $id = input_id('id');
        $name = data_name_in(mb_substr(trim((string) input('name')), 0, 50));   // "Gaji" is stored as Salary
        $type = input('type') === 'income' ? 'income' : 'expense';
        $icon = in_array(input('icon'), CATEGORY_ICONS, true) ? input('icon') : 'tag';
        $color = palette_key(input('color'), 'green');
        $cat = $id ? owned('categories', $id, $uid) : null;
        if ($name === '') {
            flash('error', t('Give the category a name.'));
        } elseif ($id && !$cat) {
            flash('error', t('That category no longer exists.'));
        } elseif (scalar('SELECT COUNT(*) FROM categories WHERE user_id = ? AND type = ? AND name = ? AND id <> ?', [$uid, $cat['type'] ?? $type, $name, $id])) {
            flash('error', t('You already have a category called "{name}".', ['name' => dn($name)]));
        } elseif ($cat) {
            // the type of an existing category is kept so old transactions stay consistent
            save_once(fn () => q('UPDATE categories SET name = ?, icon = ?, color = ? WHERE id = ? AND user_id = ?', [$name, $icon, $color, $id, $uid]));
            flash('success', t('Category updated.'));
        } else {
            save_once(fn () => q('INSERT INTO categories (user_id, name, type, icon, color) VALUES (?, ?, ?, ?, ?)', [$uid, $name, $type, $icon, $color]));
            flash('success', t('Category "{name}" added.', ['name' => dn($name)]));
        }
    } elseif ($action === 'delete_category') {
        $cat = owned('categories', input_id('id'), $uid);
        if ($cat && $cat['is_system']) {
            flash('error', t('This category is used by transfer fees and cannot be deleted.'));
        } elseif ($cat) {
            $n = (int) scalar('SELECT COUNT(*) FROM transactions WHERE category_id = ?', [$cat['id']]);
            save_once(fn () => q('DELETE FROM categories WHERE id = ? AND user_id = ?', [$cat['id'], $uid]));
            flash('success', $n ? tn($n, 'Category deleted. {n} transaction is now uncategorized.', 'Category deleted. {n} transactions are now uncategorized.') : t('Category deleted.'));
        }
    } elseif ($action === 'delete_account') {
        if (!is_you($uid, $_POST['password'] ?? null)) {
            flash('error', t($byPassword('password') ? 'Password is not correct. Your account was not deleted.' : 'Confirm with Google first. Your account was not deleted.'));
        } else {
            q('DELETE FROM users WHERE id = ?', [$uid]);
            logout_user();
            session_start();
            session_regenerate_id(true);
            flash('success', t('Your account and all its data were deleted.'));
            redirect('index.php');
        }
    } elseif ($action === 'clear_data') {   // start over like a new account; the sign-in stays
        if (!is_you($uid, $_POST['password'] ?? null)) {
            flash('error', t($byPassword('password') ? 'Password is not correct. Nothing was deleted.' : 'Confirm with Google first. Nothing was deleted.'));
        } else {
            clear_user_data($uid);
            flash('success', t('All your data is cleared. You start again with the starting categories and an empty Cash account.'));
            redirect('pages/dashboard.php');
        }
    } elseif ($action === 'google') {   // connect Google, or confirm with it
        google_start('settings', false, (string) input('tab'), (string) input('google'));
    } elseif ($action === 'google_connect') {   // the Google account has another email than this one: the password first
        $waits = google_pending($uid);
        if (!$waits) {
            flash('error', t('That Google sign-in expired. Please try again.'));
        } elseif (!is_you($uid, $_POST['password'] ?? null)) {
            flash('error', t('Password is not correct. Google was not connected.'));
        } elseif (!google_connect($uid, $waits)) {
            flash('error', t('Google couldn\'t be connected. Please try again.'));
        } else {
            unset($_SESSION['google_link']);
            $_SESSION['google_ok'] = ['uid' => $uid, 'at' => time()];
            flash('success', t('Google is connected. Next time you can sign in with Google.'));
        }
    } elseif ($action === 'google_disconnect') {
        if (!$hasPw) {
            flash('error', t('Set a password first: Google is how you sign in now.'));
        } else {
            try {
                q('DELETE FROM google_accounts WHERE user_id = ?', [$uid]);
            } catch (PDOException $e) {
                if (!missing_table($e)) {
                    throw $e;
                }
            }
            unset($_SESSION['google_ok']);
            flash('success', t('Google is disconnected. Sign in with your email and password.'));
        }
    } elseif ($action === 'hyperliquid_connect' && hyperliquid_allowed($uid)) {   // the owner's own wallet address, to read its balance
        if (!is_you($uid, $_POST['password'] ?? null)) {
            flash('error', t($byPassword('password') ? 'Password is not correct. Nothing was connected.' : 'Confirm with Google first. Nothing was connected.'));
        } elseif ($problem = hyperliquid_connect($uid, (string) ($_POST['address'] ?? ''))) {
            flash('error', $problem);
        } else {
            flash('success', t('Hyperliquid is connected. Its balance now counts in your total.'));
        }
    } elseif ($action === 'hyperliquid_disconnect' && hyperliquid_allowed($uid)) {
        hyperliquid_disconnect($uid);
        flash('success', t('Hyperliquid is disconnected. Its address and balance were removed from Finote.'));
    } elseif ($action === 'ai_disconnect') {   // Settings -> AI: that app's tokens stop working
        if (ai_disconnect($uid, input_id('id'))) {
            flash('success', t('Disconnected. That app can no longer use your Finote.'));
        } else {
            flash('info', t('That app was already disconnected.'));
        }
    }
    redirect('pages/profile.php', input('tab') ? ['tab' => input('tab')] : []);
}

$hlMine = hyperliquid_allowed($uid);   // only the owner has this tab (app/hyperliquid.php)
$tab = in_array(input('tab'), ['profile', 'categories', 'security', 'app', 'ai', ...($hlMine ? ['hyperliquid'] : [])], true) ? input('tab') : 'profile';
$cats = categories_for($uid);
$usage = [];
foreach (rows('SELECT category_id, COUNT(*) n FROM transactions WHERE user_id = ? AND category_id IS NOT NULL GROUP BY category_id', [$uid]) as $r) {
    $usage[(int) $r['category_id']] = (int) $r['n'];
}
$stats = row('SELECT (SELECT COUNT(*) FROM transactions WHERE user_id = ?) tx, (SELECT COUNT(*) FROM accounts WHERE user_id = ?) acc,
                     (SELECT COUNT(*) FROM savings_goals WHERE user_id = ?) goals', [$uid, $uid, $uid]);

$username = username_of($uid);
$gReady = google_ready();
$gLink = google_link_of($uid);
$gFresh = google_recent();
$gWaits = $gLink ? null : google_pending($uid);

/**
 * The part of a form that asks "is it you?": the password, or the connected Google account instead. After a Google
 * check neither is asked. $card: the card it is in, where the way back from Google ends. $texts: the password's
 * 'label', a 'hint' under it, and what to say after the check ('ok').
 */
$askWho = static function (string $id, string $card, string $name = 'password', array $texts = []) use ($hasPw, $gFresh, $gLink, $gReady): void {
    $texts += ['label' => t('Your Finote password'), 'hint' => '', 'ok' => t('Confirmed with Google.')];
    if ($gFresh) {
        echo '<p class="hint text-income">' . icon('circle-check') . ' ' . e($texts['ok']) . '</p>';
        return;
    }
    if ($hasPw) {
        echo '<div class="field"><label class="label" for="' . $id . '">' . e($texts['label']) . '</label>'
            . '<input class="input" type="password" id="' . $id . '" name="' . $name . '" placeholder="' . te('The one you sign in with') . '" autocomplete="current-password" required>'
            . ($texts['hint'] !== '' ? '<span class="hint">' . e($texts['hint']) . '</span>' : '') . '</div>';
        if (!$gLink || !$gReady) {
            return;
        }
    }
    echo '<div class="or-google"><p class="hint">' . te($hasPw ? 'Forgot your password? Confirm with Google instead.' : 'First, confirm it\'s you with Google.') . '</p>'
        . ($gReady ? google_button(null, 'google-form', false, $card) : '') . '</div>';
};

$aiApps = $tab === 'ai' ? ai_connections($uid) : [];
$mcpUrl = ai_connect_url();
$sharedSite = $mcpUrl !== ai_mcp_url();   // a copy on a laptop, showing the website's address (same data)

page_start(t('Settings'), 'profile', ['subtitle' => t('Your profile, categories, security and apps'), 'google_font' => $gReady]);
?>
<?php if ($gReady): /* the Google buttons below submit this form */ ?>
<form method="post" id="google-form" data-native hidden><?= csrf_field() ?><input type="hidden" name="action" value="google"><input type="hidden" name="tab" value="<?= e($tab) ?>"></form>
<?php endif; ?>
<nav class="tabs" aria-label="<?= te('Settings sections') ?>">
    <a class="tab<?= $tab === 'profile' ? ' is-active' : '' ?>" href="?tab=profile"><?= icon('user') ?> <?= te('Profile') ?></a>
    <a class="tab<?= $tab === 'categories' ? ' is-active' : '' ?>" href="?tab=categories"><?= icon('category') ?> <?= te('Categories') ?> <span class="count"><?= count($cats) ?></span></a>
    <a class="tab<?= $tab === 'security' ? ' is-active' : '' ?>" href="?tab=security"><?= icon('lock') ?> <?= te('Security') ?></a>
    <a class="tab<?= $tab === 'app' ? ' is-active' : '' ?>" href="?tab=app"><?= icon('device-mobile') ?> <?= te('App') ?></a>
    <a class="tab<?= $tab === 'ai' ? ' is-active' : '' ?>" href="?tab=ai"><?= icon('sparkles') ?> <?= te('AI') ?></a>
    <?php if ($hlMine): ?><a class="tab<?= $tab === 'hyperliquid' ? ' is-active' : '' ?>" href="?tab=hyperliquid"><?= icon('chart-candle') ?> Hyperliquid</a><?php endif; ?>
</nav>

<?php if ($tab === 'profile'): ?>
    <div class="grid grid-main">
        <div class="card">
            <div class="card__head"><h2 class="card__title"><?= icon('user') ?> <?= te('Profile') ?></h2></div>
            <form method="post" class="card__body form" data-note="profile" data-title="<?= te('Profile') ?>">
                <?= csrf_field() ?><input type="hidden" name="action" value="profile">
                <div class="row"><span class="avatar avatar--lg"><?= e(initials($user['fullname'])) ?></span>
                    <div><strong class="text-lg"><?= e($user['fullname']) ?></strong><div class="text-sm text-3"><?= te('Member since {date}', ['date' => fmt_date($user['created_at'])]) ?></div></div></div>
                <div class="form-row">
                    <div class="field"><label class="label" for="p-name"><?= te('Full name') ?></label><input class="input" id="p-name" name="fullname" value="<?= e($user['fullname']) ?>" maxlength="100" required></div>
                    <div class="field">
                        <label class="label" for="p-username"><?= te('Username') ?> <small><?= te('(optional)') ?></small></label>
                        <input class="input" id="p-username" name="username" value="<?= e($username) ?>" maxlength="20" pattern="[A-Za-z0-9._]{3,20}" data-invalid="<?= te('Use 3 to 20 letters, numbers, dots, or underscores.') ?>" placeholder="<?= te('e.g. budi23') ?>" autocomplete="off" autocapitalize="none" spellcheck="false">
                        <span class="hint"><?= te($hasPw ? 'Sign in with this instead of your email.' : 'To sign in with it you also need a password (Security).') ?></span>
                    </div>
                </div>
                <div class="field"><label class="label" for="p-email"><?= te('Email') ?></label><input class="input" type="email" id="p-email" name="email" value="<?= e($user['email']) ?>" required></div>
                <div class="field" data-reveal-for="p-email" hidden>
                    <?php if ($hasPw && !$gFresh): ?>
                        <label class="label" for="p-cur"><?= te('Current password') ?></label>
                        <input class="input" type="password" id="p-cur" name="current_password" placeholder="<?= te('The one you sign in with') ?>" autocomplete="current-password">
                        <span class="hint"><?= te('Needed because your email is how you sign in.') ?></span>
                        <?php if ($gLink && $gReady): ?><div class="or-google"><p class="hint"><?= te('Forgot your password? Confirm with Google instead.') ?></p><?= google_button(null, 'google-form', false) ?></div><?php endif; ?>
                    <?php elseif ($gFresh): ?>
                        <span class="hint text-income"><?= icon('circle-check') ?> <?= te('Confirmed with Google. You can change your email now.') ?></span>
                    <?php else: ?>
                        <span class="hint"><?= te('Your email is how you sign in, so confirm it\'s you with Google first.') ?></span>
                        <?php if ($gReady): ?><div><?= google_button(null, 'google-form', false) ?></div><?php endif; ?>
                    <?php endif; ?>
                </div>
                <div><button class="btn btn-primary" type="submit"><?= icon('check') ?> <?= te('Save profile') ?></button></div>
            </form>
        </div>
        <div class="card card--warm">
            <div class="card__head"><h2 class="card__title"><?= icon('chart-dots') ?> <?= te('Your Finote') ?></h2></div>
            <div class="card__body stack">
                <div class="row-between"><span class="text-2"><?= te('Transactions recorded') ?></span><strong><?= (int) $stats['tx'] ?></strong></div>
                <div class="row-between"><span class="text-2"><?= te('Accounts') ?></span><strong><?= (int) $stats['acc'] ?></strong></div>
                <div class="row-between"><span class="text-2"><?= te('Savings goals') ?></span><strong><?= (int) $stats['goals'] ?></strong></div>
                <div class="row-between"><span class="text-2"><?= te('Last sign in') ?></span><strong><?= e(fmt_date($user['last_login_at'])) ?></strong></div>
            </div>
        </div>
    </div>

    <div class="wide-2">
    <div class="card">
        <div class="card__head">
            <div>
                <h2 class="card__title"><?= icon('palette') ?> <?= te('Appearance') ?></h2>
                <p class="card__sub"><?= te('Choose how Finote looks for you. It is saved to your account.') ?></p>
            </div>
        </div>
        <form method="post" class="card__body">
            <?= csrf_field() ?><input type="hidden" name="action" value="theme">
            <div class="theme-pick" role="radiogroup" aria-label="<?= te('Theme') ?>">
                <?php foreach (['light' => [t('Light'), 'sun'], 'dark' => [t('Dark'), 'moon']] as $key => [$label, $ico]): ?>
                    <label class="theme-pick__opt">
                        <input type="radio" name="theme" value="<?= $key ?>"<?= ($user['theme'] ?? 'light') === $key ? ' checked' : '' ?> data-autosubmit>
                        <span class="theme-pick__card">
                            <span class="theme-pick__preview theme-pick__preview--<?= $key ?>" aria-hidden="true"><i></i><i></i><i></i></span>
                            <span class="theme-pick__label"><?= e($label) ?> <?= icon($ico) ?></span>
                        </span>
                    </label>
                <?php endforeach; ?>
            </div>
            <noscript><button class="btn btn-primary" type="submit" style="margin-top:.875rem"><?= te('Save') ?></button></noscript>
        </form>
    </div>

    <div class="card">
        <div class="card__head">
            <div>
                <h2 class="card__title"><?= icon('language') ?> <?= te('Language') ?></h2>
                <p class="card__sub"><?= te('Choose the language Finote uses. It is saved on this device.') ?></p>
            </div>
        </div>
        <div class="card__body">
            <nav class="lang-pick" aria-label="<?= te('Language') ?>">
                <?php foreach (LANGS as $code => $langName): $on = lang() === $code; ?>
                    <a class="lang-pick__opt<?= $on ? ' is-active' : '' ?>" href="<?= e(lang_url($code)) ?>" hreflang="<?= $code ?>" lang="<?= $code ?>"<?= $on ? ' aria-current="true"' : '' ?>>
                        <span class="lang-pick__code"><?= strtoupper($code) ?></span>
                        <span class="lang-pick__name"><?= e($langName) ?></span>
                        <?= $on ? icon('circle-check', 'lang-pick__check') : '' ?>
                    </a>
                <?php endforeach; ?>
            </nav>
        </div>
    </div>
    </div>

<?php elseif ($tab === 'categories'): ?>
    <div class="row-between wrap">
        <p class="text-2"><?= te('Categories group your income and spending in budgets and reports.') ?></p>
        <button type="button" class="btn btn-primary" data-open="cat-modal" data-title="<?= te('New category') ?>" data-fill='<?= attr_json(['type' => 'expense', 'icon' => 'tag', 'color' => 'green']) ?>'><?= icon('plus') ?> <?= te('New category') ?></button>
    </div>
    <div class="grid grid-2">
        <?php foreach (['expense' => t('Spending'), 'income' => t('Income')] as $type => $label): ?>
            <div class="card">
                <div class="card__head"><h2 class="card__title"><?= icon($type === 'expense' ? 'arrow-up-right' : 'arrow-down-left') ?> <?= e($label) ?></h2></div>
                <div class="card__body--flush">
                    <div class="list">
                        <?php foreach ($cats as $c): if ($c['type'] !== $type) continue; ?>
                            <div class="list-row" data-key="c<?= (int) $c['id'] ?>">
                                <?= icon_tile($c['icon'], $c['color']) ?>
                                <div class="list-row__main">
                                    <span class="list-row__title"><?= e(dn($c['name'])) ?></span>
                                    <span class="list-row__meta"><?= e(tn($usage[(int) $c['id']] ?? 0, '{n} transaction', '{n} transactions')) ?><?= $c['is_system'] ? '<span class="sep"></span>' . te('system') : '' ?></span>
                                </div>
                                <div class="list-row__actions">
                                    <button type="button" class="btn btn-ghost btn-icon btn-sm" data-open="cat-modal" data-title="<?= te('Edit category') ?>" data-fill='<?= attr_json(['id' => $c['id'], 'name' => dn($c['name']), 'type' => $c['type'], 'icon' => $c['icon'], 'color' => palette_key($c['color'])]) ?>' aria-label="<?= te('Edit') ?>"><?= icon('pencil') ?></button>
                                    <?php if (!$c['is_system']): ?>
                                        <form method="post" class="inline-form" data-confirm="<?= te('Delete {name}? Its transactions become uncategorized and its budgets are removed.', ['name' => dn($c['name'])]) ?>">
                                            <?= csrf_field() ?><input type="hidden" name="action" value="delete_category"><input type="hidden" name="tab" value="categories"><input type="hidden" name="id" value="<?= (int) $c['id'] ?>">
                                            <button type="submit" class="btn btn-danger-ghost btn-icon btn-sm" aria-label="<?= te('Delete') ?>"><?= icon('trash') ?></button>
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
            <form method="post" class="form" autocomplete="off">
                <?= csrf_field() ?><input type="hidden" name="action" value="category"><input type="hidden" name="tab" value="categories">
                <input type="hidden" name="id" value="" data-clear>
                <div class="modal__head">
                    <h2 class="modal__title" id="cat-title" data-modal-title><?= te('New category') ?></h2>
                    <button type="button" class="btn btn-ghost btn-icon btn-sm" data-close aria-label="<?= te('Close') ?>"><?= icon('x') ?></button>
                </div>
                <div class="modal__body form">
                    <div class="seg" role="radiogroup">
                        <label class="seg--expense"><input type="radio" name="type" value="expense" checked><span><?= te('Spending') ?></span></label>
                        <label class="seg--income"><input type="radio" name="type" value="income"><span><?= te('Income') ?></span></label>
                    </div>
                    <div class="field"><label class="label" for="c-name"><?= te('Name') ?></label><input class="input" id="c-name" name="name" maxlength="50" required></div>
                    <div class="field"><span class="label"><?= te('Icon') ?></span><?= icon_picker('icon', CATEGORY_ICONS, 'tag') ?></div>
                    <div class="field"><span class="label"><?= te('Colour') ?></span><?= color_picker('color', 'green') ?></div>
                    <span class="hint"><?= te('The type of an existing category can\'t be changed.') ?></span>
                </div>
                <div class="modal__foot">
                    <button type="button" class="btn btn-secondary" data-close><?= te('Cancel') ?></button>
                    <button type="submit" class="btn btn-primary"><?= icon('check') ?> <?= te('Save') ?></button>
                </div>
            </form>
        </div>
    </div>

<?php elseif ($tab === 'app'): $onPhone = on_phone(); $windows = visitor_device() === 'windows' && windows_app(); ?>
    <?php /* Finote as an app: desktop/ and download.php (Windows); manifest.webmanifest, sw.js and "Finote as an app" in assets/js/app.js (phones) */ ?>
    <div class="grid grid-main">
        <div class="grid app-side">
        <?php if (!$onPhone): ?>
        <div class="card">
            <div class="card__head">
                <div>
                    <h2 class="card__title"><?= icon($windows ? 'brand-windows' : 'device-laptop') ?> <?= $windows ? te('Finote for Windows') : te('Finote on this computer') ?></h2>
                    <?php if ($windows): ?><p class="card__sub"><?= te('A program of its own: it opens from the Start menu, stays signed in, and always shows the newest Finote.') ?></p><?php endif; ?>
                </div>
            </div>
            <div class="card__body stack-lg">
                <?php if ($windows && !in_windows_app()): /* also in a window that Edge or Chrome made of the website */ ?>
                <?= windows_app_html('btn btn-primary btn-lg') ?>
                <?php else: ?>
                <div class="callout callout--income only-app" role="status"><?= icon('circle-check') ?><span><?= te('This is the app. It updates by itself.') ?></span></div>
                <p class="only-browser text-2"><?= te('Chrome and Edge can give Finote its own window and icon too: use the install icon at the right end of the address bar.') ?></p>
                <div class="only-browser" data-install hidden><button type="button" class="btn btn-secondary"><?= icon('download') ?> <?= te('Install on this computer') ?></button></div>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>
        <div class="card">
            <div class="card__head">
                <div>
                    <h2 class="card__title"><?= icon('device-mobile') ?> <?= te('Finote on your phone') ?></h2>
                    <p class="card__sub"><?= te('The same Finote with its own icon, full screen, and always the newest version. No app store needed.') ?></p>
                </div>
            </div>
            <div class="card__body stack-lg">
                <?php if ($onPhone): ?>
                <div class="callout callout--income only-app" role="status"><?= icon('circle-check') ?><span><?= te('This is the app. It updates by itself.') ?></span></div>
                <div class="only-browser" data-install hidden><button type="button" class="btn btn-primary btn-lg btn-block"><?= icon('download') ?> <?= te('Install Finote') ?></button></div>
                <?php else: ?>
                <div class="scan">
                    <img src="<?= asset('images/app/qr.svg') ?>" width="132" height="132" alt="<?= te('QR code for {site}', ['site' => FINOTE_LINK]) ?>">
                    <p><strong><?= te('Point your phone\'s camera at this code') ?></strong><br><?= t('or type {site} in your phone\'s browser.', ['site' => '<strong>' . FINOTE_LINK . '</strong>']) ?></p>
                </div>
                <?php endif; ?>
                <div<?= $onPhone ? ' class="only-browser"' : '' ?>><?= install_steps_html() ?></div>
            </div>
        </div>
        </div>
        <div class="grid app-side">
            <div class="card">
                <div class="card__head"><h2 class="card__title"><?= icon('info-circle') ?> <?= te('Good to know') ?></h2></div>
                <ul class="card__body consent__list">
                    <li><?= icon('login-2') ?><span><?= te('Sign in once. The app stays signed in until you sign out.') ?></span></li>
                    <li><?= icon('cloud-lock') ?><span><?= te('Your notes are on the server, not on the device, so a lost phone or laptop loses nothing.') ?></span></li>
                    <li><?= icon('cloud-up') ?><span><?= te('No connection? Write it down anyway: it is kept on this device and saved by itself once you are connected again.') ?></span></li>
                    <li><?= icon('moon') ?><span><?= te('After a quiet while the server needs up to a minute to wake up. The app waits for it and then goes on by itself.') ?></span></li>
                </ul>
            </div>
        </div>
    </div>

<?php elseif ($tab === 'ai'): ?>
    <?php /* AI apps (MCP): app/ai.php, app/mcp.php */ ?>
    <div class="grid grid-main">
        <div class="card">
            <div class="card__head">
                <div>
                    <h2 class="card__title"><?= icon('sparkles') ?> <?= te('Use Finote from an AI app') ?></h2>
                    <p class="card__sub"><?= te('Ask Claude to record your income and expenses, or to answer questions about your money. It works only after you allow it, and only on your Finote.') ?></p>
                </div>
            </div>
            <div class="card__body stack-lg">
                <div class="field">
                    <label class="label" for="mcp-url"><?= te('Connector address') ?></label>
                    <div class="copy-field">
                        <input class="input" id="mcp-url" value="<?= e($mcpUrl) ?>" readonly spellcheck="false">
                        <button type="button" class="btn btn-secondary" data-copy="mcp-url"><?= icon('copy') ?> <?= te('Copy') ?></button>
                    </div>
                    <?php if ($sharedSite): ?>
                    <span class="hint"><?= te('This is the website\'s address. This copy of Finote uses the same data, so what Claude records shows up here too.') ?></span>
                    <?php elseif (ai_is_loopback($mcpUrl)): ?>
                    <span class="hint"><?= te('This Finote runs on your computer, so only apps on this computer, such as Claude Code, can reach it.') ?></span>
                    <?php endif; ?>
                </div>
                <div class="stack-sm">
                    <h3 class="ai-steps__title"><?= te('Claude on the web, desktop or phone') ?></h3>
                    <ol class="ai-steps">
                        <li><?= t('Open <strong>Settings → Connectors</strong> and choose <strong>Add custom connector</strong>.') ?></li>
                        <li><?= te('Name it Finote, paste the address above and add it.') ?></li>
                        <li><?= te('Press Connect, sign in to Finote if asked, then press Allow.') ?></li>
                        <li><?= te('In a chat, turn on Finote and ask, for example:') ?> <q><?= te('Record lunch, 35,000 from Cash.') ?></q></li>
                    </ol>
                </div>
                <div class="stack-sm">
                    <h3 class="ai-steps__title"><?= te('Claude Code') ?></h3>
                    <div class="copy-field">
                        <code class="code-line" id="mcp-command">claude mcp add --transport http finote <?= e($mcpUrl) ?></code>
                        <button type="button" class="btn btn-secondary" data-copy="mcp-command" aria-label="<?= te('Copy the command') ?>"><?= icon('copy') ?> <?= te('Copy') ?></button>
                    </div>
                    <span class="hint"><?= te('Then type /mcp in Claude Code and choose Authenticate.') ?></span>
                </div>
                <?php if (str_ends_with((string) parse_url($mcpUrl, PHP_URL_HOST), '.onrender.com')): /* Render's free plan */ ?>
                <div class="callout" role="note"><?= icon('moon') ?><span><?= te('Finote\'s free server sleeps after 15 minutes without visitors. If the AI app can\'t reach Finote, open the Finote website in your browser, wait a minute, and try again.') ?></span></div>
                <?php endif; ?>
            </div>
        </div>
        <div class="card">
            <div class="card__head">
                <div>
                    <h2 class="card__title"><?= icon('plug-connected') ?> <?= te('Connected apps') ?></h2>
                    <p class="card__sub"><?= te('They can see your accounts, transactions, budgets, goals and debts, and add, change or delete income, expenses and transfers. Changing your password disconnects them all.') ?></p>
                </div>
            </div>
            <?php if (!$aiApps): ?>
                <?= empty_state('plug-connected-x', t('No AI app is connected yet'), t('Follow the steps to connect Claude.')) ?>
            <?php else: ?>
            <div class="list">
                <?php foreach ($aiApps as $app): $to = ai_redirect_label((string) $app['redirect_uri']); ?>
                <div class="list-row ai-app" data-key="ai<?= (int) $app['id'] ?>">
                    <?= icon_tile($to['local'] ? 'terminal-2' : 'sparkles', $to['local'] ? 'slate' : 'teal') ?>
                    <div class="list-row__main">
                        <span class="list-row__title"><?= e($app['client_name']) ?></span>
                        <span class="ai-app__where"><?= $to['local'] ? te('On your computer') : e($to['host']) ?></span>
                        <span class="list-row__meta"><?= te('Connected {date}', ['date' => fmt_date(substr((string) $app['connected_at'], 0, 10))]) ?></span>
                        <?php if ($app['last_used_at']): ?>
                        <span class="list-row__meta"><?= te('Last used {date}', ['date' => fmt_date(substr((string) $app['last_used_at'], 0, 10))]) ?></span>
                        <?php endif; ?>
                        <form method="post" class="ai-app__action" data-confirm="<?= te('Disconnect {app}? It will no longer be able to use your Finote.', ['app' => $app['client_name']]) ?>" data-confirm-label="<?= te('Disconnect') ?>">
                            <?= csrf_field() ?><input type="hidden" name="action" value="ai_disconnect"><input type="hidden" name="tab" value="ai"><input type="hidden" name="id" value="<?= (int) $app['id'] ?>">
                            <button class="btn btn-secondary btn-sm" type="submit"><?= icon('unlink') ?> <?= te('Disconnect') ?></button>
                        </form>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>
    </div>

<?php elseif ($tab === 'hyperliquid'): /* only the owner gets here: $tab above */
    $link = hyperliquid_link($uid);
    $hl = hyperliquid_balance($uid); ?>
    <div class="grid grid-main plain-x">
        <?php if ($link): ?>
        <div class="card">
            <div class="card__head">
                <div>
                    <h2 class="card__title"><?= icon('chart-candle') ?> <?= te('Your Hyperliquid balance') ?></h2>
                    <p class="card__sub"><?= te('Wallet {address}, connected {date}', ['address' => hyperliquid_short_address($link['address']), 'date' => fmt_date(substr((string) $link['created_at'], 0, 10))]) ?></p>
                </div>
                <?= badge(t('Read-only'), 'income', 'eye') ?>
            </div>
            <div class="card__body stack-lg">
                <?php if ($hl): ?>
                <?php hyperliquid_figures($hl); ?>
                <span class="hint"><?= te('Updated {time}. Finote reads it again when you open a page, at most every two minutes. It counts in your total balance and net worth, not in your emergency cushion.', ['time' => fmt_clock($hl['at'])]) ?></span>
                <?php else: ?>
                <div class="callout callout--warning"><?= icon('cloud-off') ?><span><?= te('Hyperliquid isn\'t answering right now. Try again in a few minutes.') ?></span></div>
                <?php endif; ?>
                <form method="post" data-confirm="<?= te('Disconnect Hyperliquid? Finote forgets the address and its balance leaves your total. Your money on Hyperliquid is not touched.') ?>" data-confirm-label="<?= te('Disconnect') ?>">
                    <?= csrf_field() ?><input type="hidden" name="action" value="hyperliquid_disconnect"><input type="hidden" name="tab" value="hyperliquid">
                    <button class="btn btn-secondary" type="submit"><?= icon('unlink') ?> <?= te('Disconnect') ?></button>
                </form>
            </div>
        </div>
        <?php else: ?>
        <div class="card">
            <div class="card__head">
                <div>
                    <h2 class="card__title"><?= icon('chart-candle') ?> <?= te('Connect your Hyperliquid balance') ?></h2>
                    <p class="card__sub"><?= te('See it here in USDC and in rupiah, counted in your total balance and net worth.') ?></p>
                </div>
            </div>
            <form method="post" class="card__body form" autocomplete="off" id="wallet-form">
                <?= csrf_field() ?><input type="hidden" name="action" value="hyperliquid_connect"><input type="hidden" name="tab" value="hyperliquid">
                <div class="field">
                    <label class="label" for="hl-address"><?= te('Wallet address') ?></label>
                    <input class="input input--mono" id="hl-address" name="address" placeholder="0x…" autocomplete="off" autocapitalize="off" spellcheck="false" required>
                    <span class="hint"><?= te('The address of your main account: 0x and 40 characters. Sub-accounts are added by themselves.') ?></span>
                </div>
                <?php $askWho('hl-pw', '', 'password', ['hint' => t('Only to make sure it\'s you. It is not a Hyperliquid password, and never a private key.')]); ?>
                <div><button class="btn btn-primary" type="submit"<?= !$hasPw && !$gFresh ? ' disabled' : '' ?>><?= icon('plug-connected') ?> <?= te('Connect') ?></button></div>
            </form>
        </div>
        <?php endif; ?>
        <div class="card card--warm">
            <div class="card__head"><h2 class="card__title"><?= icon('shield-lock') ?> <?= te('What Finote can do with it') ?></h2></div>
            <ul class="card__body consent__list">
                <li><?= icon('eye') ?><span><?= te('It only reads the balance. A wallet address can\'t be used for anything else.') ?></span></li>
                <li><?= icon('ban') ?><span><?= te('It can\'t trade, transfer or withdraw.') ?></span></li>
                <li><?= icon('key-off') ?><span><?= te('It never asks for a private key or seed phrase. Never type those here or on any other website.') ?></span></li>
                <li><?= icon('user-shield') ?><span><?= te('Only your Finote account has this page. Other users can\'t see it and can\'t connect Hyperliquid.') ?></span></li>
                <li><?= icon('sparkles') ?><span><?= te('AI apps connected to your Finote don\'t get this balance.') ?></span></li>
                <li><?= icon('info-circle') ?><span><?= te('Not counted: money on HyperEVM or in another wallet.') ?></span></li>
            </ul>
        </div>
    </div>

<?php else: ?>
    <?php if ($gReady || $gLink): ?>
    <div class="card">
        <div class="card__head">
            <div>
                <h2 class="card__title"><span class="google-g"><?= GOOGLE_G_SVG ?></span> <?= te('Sign in with Google') ?></h2>
                <p class="card__sub"><?= $gLink ? t('Connected to {email}. You can sign in with Google.', ['email' => '<strong>' . e($gLink['email']) . '</strong>']) : te('Sign in to Finote with one click, using your Google account.') ?></p>
            </div>
        </div>
        <div class="card__body">
            <?php if ($gWaits): /* another email than this account's: the password first */ ?>
                <form method="post" class="form">
                    <?= csrf_field() ?><input type="hidden" name="action" value="google_connect"><input type="hidden" name="tab" value="security">
                    <p><?= t('To connect {email}, type your Finote password once.', ['email' => '<strong>' . e($gWaits['email']) . '</strong>']) ?></p>
                    <div class="field"><label class="label" for="g-pw"><?= te('Your Finote password') ?></label><input class="input" type="password" id="g-pw" name="password" placeholder="<?= te('The one you sign in with') ?>" autocomplete="current-password" required>
                        <span class="hint"><?= te('It is another address than your Finote email, so this makes sure nobody else connects their Google account.') ?></span></div>
                    <div class="or-google"><button class="btn btn-primary" type="submit"><?= icon('plug-connected') ?> <?= te('Connect Google') ?></button>
                        <button class="btn btn-ghost" type="submit" form="google-form" name="google" value="1" formnovalidate><?= te('Use another Google account') ?></button></div>
                </form>
            <?php elseif (!$gLink): ?>
                <?= google_button(null, 'google-form', false) ?>
            <?php elseif ($hasPw): ?>
                <form method="post" data-confirm="<?= te('Disconnect Google? You will then sign in with your email and password.') ?>">
                    <?= csrf_field() ?><input type="hidden" name="action" value="google_disconnect"><input type="hidden" name="tab" value="security">
                    <button class="btn btn-secondary" type="submit"><?= icon('unlink') ?> <?= te('Disconnect Google') ?></button>
                </form>
            <?php else: ?>
                <p class="text-2 text-sm"><?= te('Google is how you sign in now. To disconnect it, set a password first.') ?></p>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>
    <div class="grid grid-2">
        <div class="card" id="set-password">
            <div class="card__head"><h2 class="card__title"><?= icon('key') ?> <?= te($hasPw ? 'Change password' : 'Set a password') ?></h2></div>
            <?php if (!$hasPw && !$gFresh): ?>
            <div class="card__body stack">
                <p class="text-2"><?= te('Your account signs in with Google. Add a password to also sign in with your email. First, confirm it\'s you with Google.') ?></p>
                <?php if ($gReady): ?><div><?= google_button(null, 'google-form', false, 'set-password') ?></div>
                <?php else: ?><p class="hint"><?= te('Or sign out and use "Forgot password?" on the sign-in page.') ?></p><?php endif; ?>
            </div>
            <?php else: ?>
            <form method="post" class="card__body form">
                <?= csrf_field() ?><input type="hidden" name="action" value="password"><input type="hidden" name="tab" value="security">
                <?php $askWho('pw-cur', 'set-password', 'current_password', ['label' => t('Current password'), 'ok' => t('Confirmed with Google. Choose your password.'),
                    'hint' => !$gLink && $gReady ? t('Forgot your password? First connect the Google account for {email} above.', ['email' => $user['email']]) : '']); ?>
                <div class="field"><label class="label" for="pw-new"><?= te('New password') ?></label>
                    <div class="password-field"><input class="input" type="password" id="pw-new" name="new_password" placeholder="<?= te('8+ characters') ?>" minlength="8" autocomplete="new-password" data-strength="pw-meter" required>
                    <button type="button" class="btn btn-ghost btn-icon btn-sm" data-toggle-password aria-label="<?= te('Show password') ?>"><?= icon('eye') ?></button></div>
                    <div class="strength" id="pw-meter"><i></i><i></i><i></i><i></i></div><span class="hint" data-strength-label></span></div>
                <div class="field"><label class="label" for="pw-conf"><?= te('Repeat new password') ?></label><input class="input" type="password" id="pw-conf" name="confirm_password" placeholder="<?= te('Type it again') ?>" autocomplete="new-password" required></div>
                <div><button class="btn btn-primary" type="submit"><?= te($hasPw ? 'Change password' : 'Set password') ?></button></div>
            </form>
            <?php endif; ?>
        </div>
        <div class="stack">
        <div class="card card--danger" id="clear-data">
            <div class="card__head"><h2 class="card__title"><span class="text-expense"><?= icon('eraser') ?></span> <?= te('Clear all data') ?></h2></div>
            <form method="post" class="card__body form" data-confirm="<?= te('This permanently deletes all your accounts, transactions, transfers, budgets, savings goals, debts and the categories you added. This cannot be undone.') ?>" data-confirm-label="<?= te('Clear all data') ?>">
                <?= csrf_field() ?><input type="hidden" name="action" value="clear_data"><input type="hidden" name="tab" value="security">
                <p class="text-2"><?= te('Start fresh, like a new account: everything you recorded is removed, and you get the starting categories and an empty Cash account again.') ?></p>
                <p class="hint"><?= te('Your sign-in, profile, Google link, AI apps and settings stay.') ?></p>
                <?php $askWho('clear-pw', 'clear-data'); ?>
                <div><button class="btn btn-danger" type="submit"<?= !$hasPw && !$gFresh ? ' disabled' : '' ?>><?= icon('eraser') ?> <?= te('Clear all my data') ?></button></div>
            </form>
        </div>
        <div class="card card--danger" id="delete-account">
            <div class="card__head"><h2 class="card__title"><span class="text-expense"><?= icon('alert-triangle') ?></span> <?= te('Delete account') ?></h2></div>
            <form method="post" class="card__body form" data-confirm="<?= te('This permanently deletes your account, accounts, transactions, budgets, goals and debts. This cannot be undone.') ?>">
                <?= csrf_field() ?><input type="hidden" name="action" value="delete_account"><input type="hidden" name="tab" value="security">
                <p class="text-2"><?= te('Everything you recorded in Finote will be removed.') ?></p>
                <?php if ($hlMine): ?><p class="text-2"><?= te('To start over, clear your data instead: Hyperliquid belongs to this account, a new one won\'t have it.') ?></p><?php endif; ?>
                <?php $askWho('del-pw', 'delete-account'); ?>
                <div><button class="btn btn-danger" type="submit"<?= !$hasPw && !$gFresh ? ' disabled' : '' ?>><?= icon('trash') ?> <?= te('Delete my account') ?></button></div>
            </form>
        </div>
        </div>
    </div>
<?php endif; ?>

<?php $build = finote_build(); /* the same line on the website and on a laptop means the same code */ ?>
<p class="app-version">
    <span><?= icon('info-circle') ?> <?= te('Version {version}', ['version' => FINOTE_VERSION]) ?> <i class="sep"></i> <?= te('Released {date}', ['date' => fmt_date(FINOTE_RELEASED)]) ?></span>
    <span><?php if (finote_on_this_computer()): ?><?= te('On this computer') ?><?php else: ?><span class="only-browser"><?= te('Website') ?></span><span class="only-app"><?= te('App') ?></span><?php endif; ?><?php if ($build !== ''): ?> <i class="sep"></i> <?= te('build {code}', ['code' => $build]) ?><?php endif; ?></span>
</p>
<?php
// Only on the owner's Hyperliquid tab: a private key pasted by mistake must not even leave the browser.
page_end($tab === 'hyperliquid' ? ['inline' => '
window.addEventListener("submit", function (e) {
    if (e.target.id !== "wallet-form") return;
    const field = e.target.elements.address, v = field.value.trim();
    if (/^0x[0-9a-f]{40}$/i.test(v)) return;
    e.preventDefault();
    const secret = /^(0x)?[0-9a-f]{64}$/i.test(v) || v.split(/\s+/).length > 11;
    if (secret) field.value = "";
    Finote.toast("error", secret ? ' . js_json(hl_text_secret()) . ' : ' . js_json(hl_text_address()) . ');
    field.focus();
}, true);'] : []); ?>
