<?php
require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/google.php';
guest_only();

$error = null;
$login = '';   // an email address or a username (the field is called "email")
$remember = false;

if (is_post()) {
    verify_csrf();
    if (!empty($_POST['google'])) {   // "Continue with Google" (Remember me counts for it too)
        google_start('login', !empty($_POST['remember']));
    }
    $login = mb_strtolower(trim((string) ($_POST['email'] ?? '')));
    $password = (string) ($_POST['password'] ?? '');
    $remember = !empty($_POST['remember']);

    $ip = client_ip();
    $since = date('Y-m-d H:i:s', time() - 900);
    // Counted for what was typed. One count for an account's email and username together would tell
    // a stranger that the two belong to each other.
    $byLogin = (int) scalar('SELECT COUNT(*) FROM login_attempts WHERE email = ? AND attempted_at > ?', [$login, $since]);
    $byIp = (int) scalar("SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND email NOT IN ('#signup', '#reset', '#code') AND attempted_at > ?", [$ip, $since]);
    if ($byLogin >= 8 || $byIp >= 30) {
        $error = t('Too many attempts. Wait 15 minutes and try again.');
    } elseif ($login === '' || $password === '') {
        $error = t('Enter your email or username, and your password.');
    } elseif (!login_looks_right($login)) {
        $error = t('That email or username doesn\'t look right.');
    } else {
        $user = user_by_login($login);
        // Same work whether or not the account exists (or has a password: accounts made with Google
        // may not), so timing doesn't reveal accounts.
        $real = $user && has_password((string) $user['password']);
        $ok = password_verify($password, $real ? (string) $user['password'] : '$2y$10$usesomesillystringforsaltOh7l7bW1vRgAhT0cVnXVYwB8DpxhkAm') && $real;
        if ($ok) {
            q('DELETE FROM login_attempts WHERE email = ?', [$login]);
            if (password_needs_rehash($user['password'], PASSWORD_DEFAULT)) {
                q('UPDATE users SET password = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $user['id']]);
            }
            login_user($user, $remember);   // Remember me: signed in on this device until Sign out
            flash('success', t('Welcome back, {name}.', ['name' => explode(' ', $user['fullname'])[0]]));
            google_link_pending((int) $user['id'], (string) $user['email']);   // Google was waiting for this password sign-in
            redirect_after_login();   // the Dashboard, or back to an AI app's "Allow access" page
        }
        // Same message for an unknown account and a wrong password (don't reveal who has an account).
        $error = t('Email, username, or password is incorrect.') . (google_ready() ? ' ' . t('Signed up with Google? Use the Google button.') : '');
        q('INSERT INTO login_attempts (email, ip, attempted_at) VALUES (?, ?, ?)', [$login, $ip, now_dt()]);
        q("DELETE FROM login_attempts WHERE attempted_at < ? AND email <> '#signup' AND (email NOT LIKE '#app %' OR attempted_at < ?)",
            [date('Y-m-d H:i:s', time() - 86400), date('Y-m-01 00:00:00')]);   // '#app': the month's downloads (download.php)
    }
}

$pending = google_pending();   // Google found a Finote account with this email: sign in with its password once
if ($pending && $login === '') {
    $login = $pending['email'];
}
$google = google_ready();
auth_start(t('Sign in'), ['google_font' => $google]);
?>
        <div>
            <h1 class="auth__title"><?= te('Welcome back') ?></h1>
            <p class="auth__sub"><?= te('Sign in to continue to Finote.') ?></p>
        </div>

        <div class="callout callout--income" role="status" data-notes-wait hidden><i class="ti ti-shield-check"></i><span><?= te('What you typed is safe on this device. Sign in and Finote goes on with it.') ?></span></div>
        <?php if ($error): ?>
            <div class="callout callout--expense" role="alert"><i class="ti ti-alert-circle"></i><span><?= e($error) ?></span></div>
        <?php elseif ($pending): ?>
            <div class="callout" role="status"><i class="ti ti-link"></i><span><?= t('{email} already has a Finote account. Sign in with its password once, and your Google account will be connected to it.', ['email' => '<strong>' . e($pending['email']) . '</strong>']) ?></span></div>
        <?php endif; ?>

        <form method="post" class="form" novalidate>
            <?= csrf_field() ?>
            <div class="field">
                <label class="label" for="email"><?= te('Email or username') ?></label>
                <div>
                    <input class="input" type="text" inputmode="email" id="email" name="email" value="<?= e($login) ?>" maxlength="150" placeholder="<?= te('Your email or username') ?>" autocomplete="username" autocapitalize="none" spellcheck="false" required<?= $pending ? '' : ' autofocus' ?>>
                </div>
            </div>
            <div class="field">
                <label class="label" for="password"><?= te('Password') ?></label>
                <div class="password-field">
                    <input class="input" type="password" id="password" name="password" placeholder="<?= te('Your password') ?>" autocomplete="current-password" required<?= $pending ? ' autofocus' : '' ?>>
                    <button type="button" class="btn btn-ghost btn-icon btn-sm" data-toggle-password aria-label="<?= te('Show password') ?>"><i class="ti ti-eye"></i></button>
                </div>
                <?php /* below the box, so Tab goes straight from there to Password */ ?>
                <div class="auth__row">
                    <label class="checkbox text-sm"><input type="checkbox" name="remember" value="1"<?= $remember ? ' checked' : '' ?><?= is_post() ? '' : ' data-on-in-app' ?>> <?= te('Keep me signed in') ?></label>
                    <a class="text-sm fw-600" href="<?= url('auth/forgot-password.php') ?>"><?= te('Forgot password?') ?></a>
                </div>
            </div>
            <button type="submit" class="btn btn-primary btn-lg btn-block"><?= te('Sign in') ?></button>
            <?php if ($google): ?>
                <div class="auth__or"><?= te('or') ?></div>
                <?= google_button() ?>
            <?php endif; ?>
        </form>
        <p class="auth__switch"><?= te('New to Finote?') ?> <a class="fw-700" href="<?= url('auth/signup.php') ?>"><?= te('Create an account') ?></a></p>
<?php auth_end(true, true); ?>
