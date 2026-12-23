<?php
require __DIR__ . '/../app/bootstrap.php';
guest_only();

$token = (string) ($_GET['token'] ?? $_POST['token'] ?? '');
$reset = preg_match('/^[a-f0-9]{64}$/', $token)
    ? row('SELECT * FROM password_resets WHERE token_hash = ? AND used_at IS NULL AND expires_at > ?', [hash('sha256', $token), now_dt()])
    : null;
$error = null;

if ($reset && is_post()) {
    verify_csrf();
    $pw = (string) ($_POST['password'] ?? '');
    if (mb_strlen($pw) < 8) {
        $error = t('Use at least 8 characters.');
    } elseif (strlen($pw) > 72) {
        $error = t('Use 72 characters or fewer.');
    } elseif ($pw !== ($_POST['confirm'] ?? '')) {
        $error = t('The passwords don\'t match.');
    } else {
        // Claim the link first: of several requests sent at once, only one can turn used_at
        // from empty into a time, so a link really works once.
        $done = db_transaction(function () use ($reset, $pw) {
            $now = now_dt();
            $claim = q('UPDATE password_resets SET used_at = ? WHERE id = ? AND used_at IS NULL AND expires_at > ?', [$now, $reset['id'], $now]);
            if ($claim->rowCount() !== 1) {
                return false;
            }
            q('UPDATE users SET password = ? WHERE id = ?', [password_hash($pw, PASSWORD_DEFAULT), $reset['user_id']]);
            return true;
        });
        if ($done) {
            remember_try(fn () => remember_forget_all((int) $reset['user_id']));   // "Remember me" ends on every device
            remember_try(fn () => ai_forget_all((int) $reset['user_id']));         // and AI apps connect again
            flash('success', t('Password changed. Sign in with your new password.'));
            redirect('auth/login.php');
        }
        $reset = null;   // already used a moment ago: show "invalid or expired"
    }
}

auth_start(t('Reset password'));
?>
        <div>
            <h1 class="auth__title"><?= te('Choose a new password') ?></h1>
            <p class="auth__sub"><?= te('Make it something you haven\'t used before.') ?></p>
        </div>
        <?php if (!$reset): ?>
            <div class="callout callout--expense"><i class="ti ti-alert-circle"></i><span><?= te('This reset link is invalid or has expired.') ?></span></div>
            <a class="btn btn-primary btn-lg btn-block" href="<?= url('auth/forgot-password.php') ?>"><?= te('Get a new link') ?></a>
        <?php else: ?>
            <?php if ($error): ?><div class="callout callout--expense" role="alert"><i class="ti ti-alert-circle"></i><span><?= e($error) ?></span></div><?php endif; ?>
            <form method="post" class="form" novalidate>
                <?= csrf_field() ?>
                <input type="hidden" name="token" value="<?= e($token) ?>">
                <div class="field">
                    <label class="label" for="password"><?= te('New password') ?></label>
                    <div class="password-field">
                        <input class="input" type="password" id="password" name="password" placeholder="<?= te('8+ characters') ?>" autocomplete="new-password" data-strength="meter" required autofocus>
                        <button type="button" class="btn btn-ghost btn-icon btn-sm" data-toggle-password aria-label="<?= te('Show password') ?>"><i class="ti ti-eye"></i></button>
                    </div>
                    <div class="strength" id="meter"><i></i><i></i><i></i><i></i></div><span class="hint" data-strength-label></span>
                </div>
                <div class="field"><label class="label" for="confirm"><?= te('Repeat password') ?></label><input class="input" type="password" id="confirm" name="confirm" placeholder="<?= te('Type it again') ?>" autocomplete="new-password" required></div>
                <button type="submit" class="btn btn-primary btn-lg btn-block"><?= te('Save new password') ?></button>
            </form>
        <?php endif; ?>
        <p class="auth__switch"><a class="fw-700" href="<?= url('auth/login.php') ?>"><i class="ti ti-arrow-left"></i> <?= te('Back to sign in') ?></a></p>
<?php auth_end(); ?>
