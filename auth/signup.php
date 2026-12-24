<?php
require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/google.php';
guest_only();

$errors = [];
$name = '';
$username = '';
$email = '';

if (is_post()) {
    verify_csrf();
    if (!empty($_POST['google'])) {   // "Sign up with Google"
        google_start('signup');
    }
    // Every attempt counts (also the ones that fail), so nobody can test thousands of
    // emails here; 50 an hour per network still leaves room for a whole class signing up.
    $ip = client_ip();
    $tries = (int) scalar("SELECT COUNT(*) FROM login_attempts WHERE email = '#signup' AND ip = ? AND attempted_at > ?",
        [$ip, date('Y-m-d H:i:s', time() - 3600)]);
    q("INSERT INTO login_attempts (email, ip, attempted_at) VALUES ('#signup', ?, ?)", [$ip, now_dt()]);
    q("DELETE FROM login_attempts WHERE email = '#signup' AND attempted_at < ?", [date('Y-m-d H:i:s', time() - 86400)]);
    $name = mb_substr(trim((string) ($_POST['fullname'] ?? '')), 0, 100);
    $username = username_clean($_POST['username'] ?? '');
    $email = mb_strtolower(trim((string) ($_POST['email'] ?? '')));
    $password = (string) ($_POST['password'] ?? '');

    if ($tries >= 50) {
        $errors['email'] = t('Too many sign-up attempts from this network. Try again in an hour.');
    } else {
        if ($name === '') {
            $errors['fullname'] = t('Enter your name.');
        }
        if ($problem = username_error($username)) {
            $errors['username'] = $problem;
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 150) {
            $errors['email'] = t('Enter a valid email address.');
        } elseif (scalar('SELECT COUNT(*) FROM users WHERE email = ?', [$email])) {
            $errors['email'] = t('An account with this email already exists. Sign in instead.');
        }
        if (mb_strlen($password) < 8) {
            $errors['password'] = t('Use at least 8 characters.');
        } elseif (strlen($password) > 72) {
            $errors['password'] = t('Use 72 characters or fewer.');
        }
    }

    if (!$errors) {
        try {
            $uid = db_transaction(function () use ($name, $username, $email, $password) {
                $id = insert_id('INSERT INTO users (fullname, email, password) VALUES (?, ?, ?)', [$name, $email, password_hash($password, PASSWORD_DEFAULT)]);
                username_save($id, $username);
                seed_user_defaults($id);
                return $id;
            });
        } catch (PDOException $e) {
            if (!already_there($e)) {
                throw $e;
            }
            $uid = 0;   // someone else took the username or the email in the same moment
            $errors[scalar('SELECT COUNT(*) FROM users WHERE email = ?', [$email]) ? 'email' : 'username'] = t('That was taken just now. Try another one.');
        }
        if ($uid) {
            login_user(['id' => $uid]);
            flash('success', t('Welcome to Finote, {name}! Your Cash account and categories are ready.', ['name' => explode(' ', $name)[0]]));
            redirect_after_login();
        }
    }
}

$google = google_ready();
auth_start(t('Create account'), ['google_font' => $google]);
?>
        <div>
            <h1 class="auth__title"><?= te('Create your account') ?></h1>
            <p class="auth__sub"><?= te('Start tracking your money in a minute.') ?></p>
        </div>

        <form method="post" class="form" novalidate>
            <?= csrf_field() ?>
            <div class="field">
                <label class="label" for="fullname"><?= te('Full name') ?></label>
                <div>
                    <input class="input<?= isset($errors['fullname']) ? ' is-invalid' : '' ?>" id="fullname" name="fullname" value="<?= e($name) ?>" placeholder="<?= te('Your name') ?>" autocomplete="name" required autofocus></div>
                <?php if (isset($errors['fullname'])): ?><span class="error-text"><?= e($errors['fullname']) ?></span><?php endif; ?>
            </div>
            <div class="field">
                <label class="label" for="username"><?= te('Username') ?></label>
                <div>
                    <input class="input<?= isset($errors['username']) ? ' is-invalid' : '' ?>" id="username" name="username" value="<?= e($username) ?>" maxlength="20" placeholder="<?= te('e.g. budi23') ?>" autocomplete="username" autocapitalize="none" spellcheck="false" required></div>
                <?php if (isset($errors['username'])): ?><span class="error-text"><?= e($errors['username']) ?></span>
                <?php else: ?><span class="hint"><?= te('Short and easy to type. Sign in with it instead of your email.') ?></span><?php endif; ?>
            </div>
            <div class="field">
                <label class="label" for="email"><?= te('Email') ?></label>
                <div>
                    <input class="input<?= isset($errors['email']) ? ' is-invalid' : '' ?>" type="email" id="email" name="email" value="<?= e($email) ?>" placeholder="<?= te('you@email.com') ?>" autocomplete="email" required></div>
                <?php if (isset($errors['email'])): ?><span class="error-text"><?= e($errors['email']) ?></span><?php endif; ?>
            </div>
            <div class="field">
                    <label class="label" for="password"><?= te('Password') ?></label>
                    <div class="password-field">
                        <input class="input<?= isset($errors['password']) ? ' is-invalid' : '' ?>" type="password" id="password" name="password" placeholder="<?= te('8+ characters') ?>" autocomplete="new-password" data-strength="meter" required>
                        <button type="button" class="btn btn-ghost btn-icon btn-sm" data-toggle-password aria-label="<?= te('Show password') ?>"><i class="ti ti-eye"></i></button>
                    </div>
                    <div class="strength" id="meter"><i></i><i></i><i></i><i></i></div>
                    <span class="hint" data-strength-label></span>
                    <?php if (isset($errors['password'])): ?><span class="error-text"><?= e($errors['password']) ?></span><?php endif; ?>
                </div>
            <button type="submit" class="btn btn-primary btn-lg btn-block"><?= te('Create account') ?></button>
            <?php if ($google): ?>
                <div class="auth__or"><?= te('or') ?></div>
                <?= google_button(t('Sign up with Google')) ?>
            <?php endif; ?>
        </form>

        <p class="auth__switch"><?= te('Already have an account?') ?> <a class="fw-700" href="<?= url('auth/login.php') ?>"><?= te('Sign in') ?></a></p>
<?php auth_end(true, true); ?>
