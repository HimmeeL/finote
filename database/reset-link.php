<?php
/**
 * Make a one-time password reset link for a user (admin tool, command line only).
 *
 *   php database/reset-link.php someone@email.com      (or their username)
 *
 * Finote has no mail server, so the "Forgot password" page cannot email the link.
 * Showing it on screen would let anyone who knows an email take over that account,
 * so the link is made here instead and handed to the owner in person.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    exit("Run this from the command line.\n");
}
$_SERVER['DOCUMENT_ROOT'] = dirname(__DIR__);
require __DIR__ . '/../app/bootstrap.php';

$login = mb_strtolower(trim($argv[1] ?? ''));
$user = login_looks_right($login) ? user_by_login($login) : null;
if (!$user) {
    exit("No account with that email or username.\n");
}
$token = bin2hex(random_bytes(32));
q('DELETE FROM password_resets WHERE user_id = ? AND used_at IS NULL', [$user['id']]);
q('INSERT INTO password_resets (user_id, token_hash, expires_at) VALUES (?, ?, ?)',
    [$user['id'], hash('sha256', $token), date('Y-m-d H:i:s', time() + 1800)]);
echo "Reset link for {$user['fullname']} (valid 30 minutes):\n";
echo rtrim((string) config('app_url'), '/') . "/auth/reset-password.php?token=$token\n";
