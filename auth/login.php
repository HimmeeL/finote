<?php
require __DIR__ . '/../app/bootstrap.php';
guest_only();

$error = null;
$email = '';
$remember = false;

if (is_post()) {
    verify_csrf();
    $email = mb_strtolower(trim((string) ($_POST['email'] ?? '')));
    $password = (string) ($_POST['password'] ?? '');
    $remember = !empty($_POST['remember']);

    $ip = client_ip();
    $since = date('Y-m-d H:i:s', time() - 900);
    $byEmail = (int) scalar('SELECT COUNT(*) FROM login_attempts WHERE email = ? AND attempted_at > ?', [$email, $since]);
    $byIp = (int) scalar("SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND email NOT IN ('#signup', '#reset', '#code') AND attempted_at > ?", [$ip, $since]);
    if ($byEmail >= 8 || $byIp >= 30) {
        $error = 'Too many attempts. Wait 15 minutes and try again.';
    } elseif ($email === '' || $password === '') {
        $error = 'Enter your email and password.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'That email address doesn\'t look right.';
    } else {
        $user = row('SELECT * FROM users WHERE email = ?', [$email]);
        // Same work whether or not the email exists, so timing doesn't reveal accounts.
        $ok = password_verify($password, $user['password'] ?? '$2y$10$usesomesillystringforsaltOh7l7bW1vRgAhT0cVnXVYwB8DpxhkAm');
        if ($user && $ok) {
            q('DELETE FROM login_attempts WHERE email = ?', [$email]);
            if (password_needs_rehash($user['password'], PASSWORD_DEFAULT)) {
                q('UPDATE users SET password = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $user['id']]);
            }
            login_user($user, $remember);   // Remember me: signed in on this device until Sign out
            flash('success', 'Welcome back, ' . explode(' ', $user['fullname'])[0] . '.');
            redirect('pages/dashboard.php');
        }
        // Same message for unknown email and wrong password (don't reveal who has an account).
        $error = 'Email or password is incorrect.';
        q('INSERT INTO login_attempts (email, ip, attempted_at) VALUES (?, ?, ?)', [mb_substr($email, 0, 150), $ip, now_dt()]);
        q("DELETE FROM login_attempts WHERE attempted_at < ? AND email <> '#signup'", [date('Y-m-d H:i:s', time() - 86400)]);
    }
}

auth_start('Sign in');
?>
        <div>
            <h1 class="auth__title">Welcome back</h1>
            <p class="auth__sub">Sign in to continue to Finote.</p>
        </div>

        <?php if ($error): ?>
            <div class="callout callout--expense" role="alert"><i class="ti ti-alert-circle"></i><span><?= e($error) ?></span></div>
        <?php endif; ?>

        <form method="post" class="form" novalidate>
            <?= csrf_field() ?>
            <div class="field">
                <label class="label" for="email">Email</label>
                <div>
                    <input class="input" type="email" id="email" name="email" value="<?= e($email) ?>" placeholder="you@email.com" autocomplete="email" required autofocus>
                </div>
            </div>
            <div class="field">
                <label class="label" for="password">Password</label>
                <div class="password-field">
                    <input class="input" type="password" id="password" name="password" placeholder="Your password" autocomplete="current-password" required>
                    <button type="button" class="btn btn-ghost btn-icon btn-sm" data-toggle-password aria-label="Show password"><i class="ti ti-eye"></i></button>
                </div>
                <?php /* below the box, so Tab goes from Email straight to Password */ ?>
                <div class="auth__row">
                    <label class="checkbox text-sm"><input type="checkbox" name="remember" value="1"<?= $remember ? ' checked' : '' ?>> Remember me</label>
                    <a class="text-sm fw-600" href="<?= url('auth/forgot-password.php') ?>">Forgot password?</a>
                </div>
            </div>
            <button type="submit" class="btn btn-primary btn-lg btn-block">Sign in</button>
        </form>
        <p class="auth__switch">New to Finote? <a class="fw-700" href="<?= url('auth/signup.php') ?>">Create an account</a></p>
<?php auth_end(); ?>
