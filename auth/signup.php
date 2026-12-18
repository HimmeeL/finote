<?php
require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/google.php';
guest_only();

$errors = [];
$name = '';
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
    $email = mb_strtolower(trim((string) ($_POST['email'] ?? '')));
    $password = (string) ($_POST['password'] ?? '');

    if ($tries >= 50) {
        $errors['email'] = 'Too many sign-up attempts from this network. Try again in an hour.';
    } else {
        if ($name === '') {
            $errors['fullname'] = 'Enter your name.';
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 150) {
            $errors['email'] = 'Enter a valid email address.';
        } elseif (scalar('SELECT COUNT(*) FROM users WHERE email = ?', [$email])) {
            $errors['email'] = 'An account with this email already exists. Sign in instead.';
        }
        if (mb_strlen($password) < 8) {
            $errors['password'] = 'Use at least 8 characters.';
        } elseif (strlen($password) > 72) {
            $errors['password'] = 'Use 72 characters or fewer.';
        }
    }

    if (!$errors) {
        $uid = db_transaction(function () use ($name, $email, $password) {
            $id = insert_id('INSERT INTO users (fullname, email, password) VALUES (?, ?, ?)', [$name, $email, password_hash($password, PASSWORD_DEFAULT)]);
            seed_user_defaults($id);
            return $id;
        });
        login_user(['id' => $uid]);
        flash('success', 'Welcome to Finote, ' . explode(' ', $name)[0] . '! Your Cash account and categories are ready.');
        redirect('pages/accounts.php');
    }
}

$google = google_ready();
auth_start('Create account', ['google_font' => $google]);
?>
        <div>
            <h1 class="auth__title">Create your account</h1>
            <p class="auth__sub">Start tracking your money in a minute.</p>
        </div>

        <form method="post" class="form" novalidate>
            <?= csrf_field() ?>
            <div class="field">
                <label class="label" for="fullname">Full name</label>
                <div>
                    <input class="input<?= isset($errors['fullname']) ? ' is-invalid' : '' ?>" id="fullname" name="fullname" value="<?= e($name) ?>" placeholder="Your name" autocomplete="name" required autofocus></div>
                <?php if (isset($errors['fullname'])): ?><span class="error-text"><?= e($errors['fullname']) ?></span><?php endif; ?>
            </div>
            <div class="field">
                <label class="label" for="email">Email</label>
                <div>
                    <input class="input<?= isset($errors['email']) ? ' is-invalid' : '' ?>" type="email" id="email" name="email" value="<?= e($email) ?>" placeholder="you@email.com" autocomplete="email" required></div>
                <?php if (isset($errors['email'])): ?><span class="error-text"><?= e($errors['email']) ?></span><?php endif; ?>
            </div>
            <div class="field">
                    <label class="label" for="password">Password</label>
                    <div class="password-field">
                        <input class="input<?= isset($errors['password']) ? ' is-invalid' : '' ?>" type="password" id="password" name="password" placeholder="8+ characters" autocomplete="new-password" data-strength="meter" required>
                        <button type="button" class="btn btn-ghost btn-icon btn-sm" data-toggle-password aria-label="Show password"><i class="ti ti-eye"></i></button>
                    </div>
                    <div class="strength" id="meter"><i></i><i></i><i></i><i></i></div>
                    <span class="hint" data-strength-label></span>
                    <?php if (isset($errors['password'])): ?><span class="error-text"><?= e($errors['password']) ?></span><?php endif; ?>
                </div>
            <button type="submit" class="btn btn-primary btn-lg btn-block">Create account</button>
            <?php if ($google): ?>
                <div class="auth__or">or</div>
                <?= google_button('Sign up with Google') ?>
            <?php endif; ?>
        </form>

        <p class="auth__switch">Already have an account? <a class="fw-700" href="<?= url('auth/login.php') ?>">Sign in</a></p>
<?php auth_end(); ?>
