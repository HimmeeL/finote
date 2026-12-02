<?php
/**
 * Forgot password. Finote has no mail server, so it cannot email a reset link, and showing
 * the link on screen would let anyone who knows an email take over that account.
 * The page explains how to get a link; an admin makes one with database/reset-link.php.
 * (Set 'reset_link_on_screen' => true in config.php only for a private single-user demo.)
 */
require __DIR__ . '/../app/bootstrap.php';
guest_only();

$email = '';
$link = null;
$sent = false;

if (is_post()) {
    verify_csrf();
    $email = mb_strtolower(trim((string) ($_POST['email'] ?? '')));
    if (config('reset_link_on_screen') === true) {
        $user = filter_var($email, FILTER_VALIDATE_EMAIL) ? row('SELECT id FROM users WHERE email = ?', [$email]) : null;
        if ($user) {
            $token = bin2hex(random_bytes(32));
            q('DELETE FROM password_resets WHERE user_id = ? AND used_at IS NULL', [$user['id']]);
            q('INSERT INTO password_resets (user_id, token_hash, expires_at) VALUES (?, ?, ?)',
                [$user['id'], hash('sha256', $token), date('Y-m-d H:i:s', time() + 1800)]);
            $link = 'http://' . ($_SERVER['HTTP_HOST'] ?? '127.0.0.1:8090') . url('auth/reset-password.php', ['token' => $token]);
        }
    }
    $sent = true;
}

auth_start('Forgot password');
?>
        <div>
            <h1 class="auth__title">Forgot your password?</h1>
            <p class="auth__sub">Enter your email and we'll make a reset link for you.</p>
        </div>

        <?php if ($sent): ?>
            <?php if ($link): ?>
                <div class="callout callout--income"><i class="ti ti-link"></i>
                    <span>Here is your reset link (valid for 30 minutes):<br><a href="<?= e($link) ?>"><?= e($link) ?></a>
</span></div>
            <?php else: ?>
                <div class="callout"><i class="ti ti-info-circle"></i><span>Finote can't send email yet. Ask the person who runs this Finote to make a reset link for you (<code>php database/reset-link.php your@email</code>).</span></div>
            <?php endif; ?>
        <?php endif; ?>

        <form method="post" class="form" novalidate>
            <?= csrf_field() ?>
            <div class="field">
                <label class="label" for="email">Email</label>
                <div>
                    <input class="input" type="email" id="email" name="email" value="<?= e($email) ?>" placeholder="you@email.com" required autofocus></div>
            </div>
            <button type="submit" class="btn btn-primary btn-lg btn-block">Create reset link</button>
        </form>
        <p class="auth__switch"><a class="fw-700" href="<?= url('auth/login.php') ?>"><i class="ti ti-arrow-left"></i> Back to sign in</a></p>
<?php auth_end(); ?>
