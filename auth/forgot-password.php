<?php
/**
 * Forgot password. Finote emails a 6-digit code (app/reset_codes.php, app/mail.php); the code and
 * a new password are then entered on this same page. The page never tells whether an email or
 * username has an account, nor the email behind a username: it answers the same way, it just
 * doesn't send anything.
 *
 * Without mail settings (config.php 'mail') the page explains how an admin makes a reset link
 * instead (php database/reset-link.php someone@email.com). 'reset_link_on_screen' => true shows
 * that link on screen, only for a private single-user demo.
 */
require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/google.php';
require __DIR__ . '/../app/mail.php';
require __DIR__ . '/../app/reset_codes.php';
guest_only();

const RESET_WAIT = 60;   // seconds between two codes asked for from the same browser

$canMail = mail_ready();
$login = (string) ($_SESSION['reset_email'] ?? '');   // what was typed: an email address or a username
$step = $canMail && $login !== '' ? 'code' : 'email';
$error = null;
$noMail = false;
$link = null;
$ip = client_ip();
$tries = static fn (string $kind): int => (int) scalar('SELECT COUNT(*) FROM login_attempts WHERE email = ? AND ip = ? AND attempted_at > ?',
    [$kind, $ip, date('Y-m-d H:i:s', time() - 3600)]);
$note = static function (string $kind) use ($ip): void {   // counts toward this network's hourly limit
    q('INSERT INTO login_attempts (email, ip, attempted_at) VALUES (?, ?, ?)', [$kind, $ip, now_dt()]);
    q("DELETE FROM login_attempts WHERE email IN ('#reset', '#code') AND attempted_at < ?", [date('Y-m-d H:i:s', time() - 86400)]);
};

if (is_post()) {
    verify_csrf();
    $action = (string) ($_POST['action'] ?? 'send');
    if ($canMail && $login === '' && ($action === 'reset' || $action === 'resend')) {
        // The server restarted while the email was on its way; the form still knows for whom it was.
        $login = mb_strtolower(trim((string) ($_POST['login'] ?? '')));
        $step = $login !== '' ? 'code' : 'email';
    }

    if ($action === 'other') {   // "Use another account"
        unset($_SESSION['reset_email'], $_SESSION['reset_sent_at']);
        redirect('auth/forgot-password.php');
    }

    if (!$canMail) {
        $login = mb_strtolower(trim((string) ($_POST['email'] ?? '')));
        if (config('reset_link_on_screen') === true) {
            $user = login_looks_right($login) ? user_by_login($login) : null;
            if ($user) {
                $token = bin2hex(random_bytes(32));
                q('DELETE FROM password_resets WHERE user_id = ? AND used_at IS NULL', [$user['id']]);
                q('INSERT INTO password_resets (user_id, token_hash, expires_at) VALUES (?, ?, ?)',
                    [$user['id'], hash('sha256', $token), date('Y-m-d H:i:s', time() + 1800)]);
                $link = 'http://' . ($_SERVER['HTTP_HOST'] ?? '127.0.0.1:8090') . url('auth/reset-password.php', ['token' => $token]);
            }
        }
        $noMail = true;
    } elseif ($action === 'send' || $action === 'resend') {
        if ($action === 'send') {
            $login = mb_strtolower(trim((string) ($_POST['email'] ?? '')));
        }
        $wait = RESET_WAIT - (time() - (int) ($_SESSION['reset_sent_at'] ?? 0));
        if (!login_looks_right($login)) {
            $error = t('Enter the email or username of your Finote account.');
            $step = 'email';
        } elseif ($wait > 0) {
            $error = t('Wait {n} seconds before asking for another code.', ['n' => $wait]);
        } elseif ($tries('#reset') >= 10) {
            $error = t('Too many codes were asked for from this network. Try again in an hour.');
        } elseif (reset_codes_today() >= RESET_CODES_PER_DAY) {
            $error = t('Finote can\'t send more emails today. Try again tomorrow.');
        } else {
            $note('#reset');
            $user = user_by_login($login);
            $sent = true;
            if ($user) {
                $issued = reset_code_issue((int) $user['id']);   // null: this account asked too often, say nothing
                if ($issued) {
                    $sent = mail_reset_code((string) $user['email'], $issued[1], RESET_CODE_MINUTES);
                    if (!$sent) {
                        q('DELETE FROM reset_codes WHERE id = ?', [$issued[0]]);
                    }
                }
            }
            if ($sent) {
                $_SESSION['reset_email'] = $login;
                $_SESSION['reset_sent_at'] = time();
                redirect('auth/forgot-password.php');
            }
            $error = t('The email couldn\'t be sent just now. Try again in a few minutes.');
        }
    } elseif ($action === 'reset') {
        $code = (string) preg_replace('/\D+/', '', (string) ($_POST['code'] ?? ''));   // "123 456" is fine too
        $pw = (string) ($_POST['password'] ?? '');
        if ($login === '') {
            $error = t('Enter your email or username again to get a new code.');
        } elseif ($tries('#code') >= 30) {
            $error = t('Too many wrong codes from this network. Try again in an hour.');
        } elseif (strlen($code) !== 6) {
            $error = t('Enter the 6-digit code from the email.');
        } elseif (mb_strlen($pw) < 8) {
            $error = t('Use at least 8 characters for the new password.');
        } elseif (strlen($pw) > 72) {
            $error = t('Use 72 characters or fewer for the new password.');
        } elseif ($pw !== ($_POST['confirm'] ?? '')) {
            $error = t('The two passwords don\'t match.');
        } else {
            $user = user_by_login($login);
            if ($user ? reset_code_use((int) $user['id'], $code, $pw) : reset_code_dummy()) {
                unset($_SESSION['reset_email'], $_SESSION['reset_sent_at']);
                flash('success', t('Password changed. Sign in with your new password.'));
                redirect('auth/login.php');
            }
            $note('#code');
            $error = t('That code is wrong or has expired. Use the code from the newest email, or send a new one.');
        }
    }
}

auth_start(t('Forgot password'));
?>
<?php if ($step === 'code'): ?>
        <div>
            <h1 class="auth__title"><?= te('Check your email') ?></h1>
            <p class="auth__sub"><?= t('If {login} has a Finote account, a {code} code is on its way to its email. It works for {n} minutes.', ['login' => '<strong>' . e($login) . '</strong>', 'code' => '<span class="nowrap">' . te('6-digit') . '</span>', 'n' => RESET_CODE_MINUTES]) ?></p>
        </div>

        <?php if ($error): ?>
            <div class="callout callout--expense" role="alert"><i class="ti ti-alert-circle"></i><span><?= e($error) ?></span></div>
        <?php endif; ?>

        <form method="post" class="form" novalidate>
            <?= csrf_field() ?><input type="hidden" name="action" value="reset"><input type="hidden" name="login" value="<?= e($login) ?>">
            <div class="field">
                <label class="label" for="code"><?= te('Code from the email') ?></label>
                <input class="input input--code" type="text" id="code" name="code" value="<?= e($code ?? '') ?>" inputmode="numeric" autocomplete="one-time-code" maxlength="7" placeholder="000000" required autofocus>
            </div>
            <div class="field">
                <label class="label" for="password"><?= te('New password') ?></label>
                <div class="password-field">
                    <input class="input" type="password" id="password" name="password" placeholder="<?= te('8+ characters') ?>" autocomplete="new-password" data-strength="meter" required>
                    <button type="button" class="btn btn-ghost btn-icon btn-sm" data-toggle-password aria-label="<?= te('Show password') ?>"><i class="ti ti-eye"></i></button>
                </div>
                <div class="strength" id="meter"><i></i><i></i><i></i><i></i></div><span class="hint" data-strength-label></span>
            </div>
            <div class="field">
                <label class="label" for="confirm"><?= te('Repeat new password') ?></label>
                <input class="input" type="password" id="confirm" name="confirm" placeholder="<?= te('Type it again') ?>" autocomplete="new-password" required>
            </div>
            <button type="submit" class="btn btn-primary btn-lg btn-block"><?= te('Change password') ?></button>
        </form>
        <div class="auth__row">
            <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="resend"><input type="hidden" name="login" value="<?= e($login) ?>"><button type="submit" class="link-btn"><?= te('Send a new code') ?></button></form>
            <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="other"><button type="submit" class="link-btn"><?= te('Use another account') ?></button></form>
        </div>
        <p class="auth__note"><?= te('No email after a minute? Look in Spam or Promotions.') ?></p>
<?php else: ?>
        <div>
            <h1 class="auth__title"><?= te('Forgot your password?') ?></h1>
            <p class="auth__sub"><?= $canMail ? t('Enter your email or username and we\'ll send a {code} code to your email.', ['code' => '<span class="nowrap">' . te('6-digit') . '</span>']) : te('Enter your email or username and we\'ll make a reset link for you.') ?></p>
        </div>

        <?php if ($error): ?>
            <div class="callout callout--expense" role="alert"><i class="ti ti-alert-circle"></i><span><?= e($error) ?></span></div>
        <?php elseif ($link): ?>
            <div class="callout callout--income"><i class="ti ti-link"></i>
                <span><?= te('Here is your reset link (valid for 30 minutes):') ?><br><a href="<?= e($link) ?>"><?= e($link) ?></a></span></div>
        <?php elseif ($noMail): ?>
            <div class="callout"><i class="ti ti-info-circle"></i><span><?= t('Finote can\'t send email yet. Ask the person who runs this Finote to make a reset link for you ({command}).', ['command' => '<code>php database/reset-link.php your@email</code>']) ?></span></div>
        <?php endif; ?>

        <form method="post" class="form" novalidate>
            <?= csrf_field() ?><input type="hidden" name="action" value="send">
            <div class="field">
                <label class="label" for="email"><?= te('Email or username') ?></label>
                <div>
                    <input class="input" type="text" inputmode="email" id="email" name="email" value="<?= e($login) ?>" maxlength="150" placeholder="<?= te('Your email or username') ?>" autocomplete="username" autocapitalize="none" spellcheck="false" required autofocus></div>
            </div>
            <button type="submit" class="btn btn-primary btn-lg btn-block"><?= te($canMail ? 'Send code' : 'Create reset link') ?></button>
        </form>
        <?php if (google_ready()): ?><p class="auth__note auth__note--after"><?= te('Is your account connected to Google? Sign in with Google, then choose a new password in Settings, Security.') ?></p><?php endif; ?>
<?php endif; ?>
        <p class="auth__switch"><a class="fw-700" href="<?= url('auth/login.php') ?>"><i class="ti ti-arrow-left"></i> <?= te('Back to sign in') ?></a></p>
<?php auth_end(); ?>
